/**
 * PathGuard: central workspace confinement. Every tool path resolves through
 * this module: lexical normalization, traversal/absolute/UNC/control-character
 * rejection, symlink escape prevention, denied-path globs and protected-path
 * refusal (server config, logs, cache, exports).
 */
import fs from 'node:fs';
import path from 'node:path';
import { PathException, SecurityException } from './errors.js';

const WINDOWS_DEVICE_RE = /^(CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])(\..*)?$/i;
const CONTROL_CHAR_RE = /[\x00-\x1f\x7f]/;

export function isAbsoluteLike(rawPath) {
  return rawPath.startsWith('/')
    || rawPath.startsWith('\\')
    || /^[a-zA-Z]:/.test(rawPath)
    || /^\\\\/.test(rawPath);
}

export function lexicalNormalize(rawPath) {
  const segments = rawPath.split('/');
  const out = [];
  for (const segment of segments) {
    if (segment === '' || segment === '.') continue;
    if (segment === '..') {
      if (out.length === 0) throw new PathException('Path traversal is not allowed.');
      out.pop();
      continue;
    }
    out.push(segment);
  }
  return out;
}

export class PathGuard {
  constructor(config) {
    this.root = config.get('workspace.rootResolved');
    this.deniedPatterns = [...(config.get('security.denied_paths', []) || [])];
    this.configPath = config.configPath;
    this.cacheDir = path.resolve(config.get('storage.cache_directoryResolved'));
    this.logDir = path.resolve(config.get('logging.directoryResolved'));
    this.exportDir = path.resolve(config.get('database.export_directoryResolved')
      ?? path.join(config.projectRoot, 'storage/exports'));
    this.projectRoot = path.resolve(config.projectRoot);
  }

  /**
   * Validate a raw workspace-relative path and resolve it to an absolute path
   * inside the workspace. Returns {absolute, relative, segments}.
   */
  resolve(rawPath, { allowRoot = true } = {}) {
    if (typeof rawPath !== 'string' || rawPath.length === 0) {
      throw new PathException('Path must be a non-empty string.');
    }
    if (rawPath.length > 4096) throw new PathException('Path exceeds the 4096 character limit.');
    if (rawPath.includes('\0')) throw new PathException('Path must not contain NUL bytes.');
    if (CONTROL_CHAR_RE.test(rawPath)) throw new PathException('Path must not contain control characters.');
    if (rawPath.includes('\\')) throw new PathException('Backslashes are not allowed in paths.');
    if (isAbsoluteLike(rawPath)) throw new PathException('Absolute paths are not allowed; use workspace-relative paths.');
    if (/^[a-zA-Z]:[^/]/.test(rawPath)) throw new PathException('Drive-relative paths are not allowed.');
    if (WINDOWS_DEVICE_RE.test(path.posix.basename(rawPath))) {
      throw new PathException('Windows reserved device names are not allowed.');
    }
    const lastSegment = rawPath.split('/').filter((s) => s !== '').pop() ?? '';
    if (lastSegment !== '.' && lastSegment !== '..' && lastSegment !== ''
      && (lastSegment.endsWith('.') || (lastSegment.endsWith(' ') && lastSegment.trim() !== lastSegment))) {
      throw new PathException('Trailing dots or spaces in path segments are not allowed.');
    }

    const segments = lexicalNormalize(rawPath);
    const relative = segments.join('/');
    if (relative === '') {
      if (!allowRoot) throw new PathException('A path below the workspace root is required.');
      return { absolute: this.root, relative: '.', segments: [] };
    }

    const absolute = path.join(this.root, ...segments);
    // Lexical containment: the prefix must match with a separator boundary.
    if (absolute !== this.root && !absolute.startsWith(this.root + path.sep)) {
      throw new PathException('Path escapes the workspace boundary.');
    }

    // Symlink escape prevention: resolve the real path of every existing
    // ancestor and the final target; all must stay inside the workspace.
    let real;
    try { real = fs.realpathSync(absolute); } catch {
      real = this.resolveExistingAncestor(absolute);
    }
    if (real !== this.root && !real.startsWith(this.root + path.sep)) {
      throw new PathException('Path resolves outside the workspace (symlink).');
    }

    return { absolute, relative, segments };
  }

  /** Resolve the deepest existing ancestor; used for not-yet-existing paths. */
  resolveExistingAncestor(absolute) {
    let current = absolute;
    const stack = [];
    while (true) {
      try {
        const real = fs.realpathSync(current);
        let resolved = real;
        for (const part of stack) resolved = path.join(resolved, part);
        return resolved;
      } catch {
        stack.unshift(path.basename(current));
        const parent = path.dirname(current);
        if (parent === current) return absolute;
        current = parent;
      }
    }
  }

  /** Glob -> RegExp (forward-slash semantics; * does not cross /, ** does). */
  globToRegExp(pattern) {
    let re = '';
    for (let i = 0; i < pattern.length; i++) {
      const ch = pattern[i];
      if (ch === '*') {
        if (pattern[i + 1] === '*') {
          // `**` crosses directory separators; consume consecutive stars.
          while (pattern[i + 1] === '*') i++;
          if (pattern[i + 1] === '/') i++;
          re += '(?:[^/]*(?:/[^/]*)*)';
        } else {
          re += '[^/]*';
        }
      } else if (ch === '?') {
        re += '[^/]';
      } else if ('\\^$.|+()[]{}'.includes(ch)) {
        re += '\\' + ch;
      } else {
        re += ch;
      }
    }
    return new RegExp(`^${re}$`, 'i');
  }

  /** True when a relative path (or its basename) matches any denied pattern. */
  isDeniedPath(relativePath) {
    const normalized = relativePath.replace(/\\/g, '/').replace(/^\.\/+/, '');
    const basename = path.posix.basename(normalized);
    for (const pattern of this.deniedPatterns) {
      const re = this.globToRegExp(pattern);
      if (re.test(basename) || re.test(normalized)) return true;
      // A denied directory pattern must also block everything beneath it.
      if (normalized.startsWith(pattern.replace(/\/$/, '') + '/')) return true;
    }
    return false;
  }

  /** True when the absolute path is one of the server's own protected paths. */
  isProtectedPath(absolute) {
    const resolved = (() => {
      try { return fs.realpathSync(absolute); } catch { return path.resolve(absolute); }
    })();
    if (this.configPath && (resolved === this.configPath || resolved.startsWith(this.configPath + path.sep))) return true;
    for (const protectedDir of [this.cacheDir, this.logDir, this.exportDir]) {
      if (resolved === protectedDir || resolved.startsWith(protectedDir + path.sep)) return true;
    }
    // Refuse paths beneath the project root that are not the workspace
    // (covers .assistant-config next to the workspace, storage/, etc.).
    if (resolved.startsWith(this.projectRoot + path.sep)
      && !resolved.startsWith(this.root + path.sep)
      && resolved !== this.root) return true;
    if (resolved === this.projectRoot && this.root !== this.projectRoot) return true;
    return false;
  }

  /** Full guard for read access. */
  assertReadable(rawPath) {
    const resolved = this.resolve(rawPath);
    this.assertAllowed(resolved);
    return resolved;
  }

  /** Full guard for write access. */
  assertWritable(rawPath, { allowRoot = false } = {}) {
    const resolved = this.resolve(rawPath, { allowRoot });
    this.assertAllowed(resolved);
    return resolved;
  }

  assertAllowed(resolved) {
    if (this.isProtectedPath(resolved.absolute)) {
      throw new SecurityException('Access denied for protected path.');
    }
    if (this.isDeniedPath(resolved.relative) || this.isDeniedPath(resolved.segments.join('/'))) {
      throw new SecurityException(`Access denied for protected path: ${path.posix.basename(resolved.relative)}`);
    }
    // The workspace root itself is neither denied nor protected by patterns.
  }

  /** Guard for a parent directory that must exist when creating children. */
  assertWritableParent(parentRawPath) {
    const resolved = this.resolve(parentRawPath);
    this.assertAllowed(resolved);
    return resolved;
  }
}
