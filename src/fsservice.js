/**
 * Filesystem services: text validation, bounded reads/writes, directory
 * scanning, search. All paths are pre-resolved through PathGuard.
 */
import fs from 'node:fs';
import path from 'node:path';
import crypto from 'node:crypto';
import {
  NotFoundException, ConflictException, LimitException, ValidationException, ToolException, SecurityException,
} from './errors.js';

const MIME_BY_EXT = {
  '.txt': 'text/plain', '.md': 'text/markdown', '.html': 'text/html', '.htm': 'text/html',
  '.css': 'text/css', '.csv': 'text/csv', '.json': 'application/json', '.js': 'text/javascript',
  '.mjs': 'text/javascript', '.cjs': 'text/javascript', '.ts': 'text/typescript',
  '.php': 'application/x-httpd-php', '.py': 'text/x-python', '.rb': 'text/x-ruby',
  '.xml': 'application/xml', '.yaml': 'application/yaml', '.yml': 'application/yaml',
  '.pdf': 'application/pdf', '.zip': 'application/zip', '.png': 'image/png',
  '.jpg': 'image/jpeg', '.jpeg': 'image/jpeg', '.gif': 'image/gif', '.svg': 'image/svg+xml',
  '.ico': 'image/x-icon', '.webp': 'image/webp', '.mp3': 'audio/mpeg', '.mp4': 'video/mp4',
  '.sql': 'application/sql', '.ini': 'text/plain', '.log': 'text/plain', '.env': 'text/plain',
  '.sh': 'application/x-sh', '.bat': 'application/x-bat', '.woff': 'font/woff',
  '.woff2': 'font/woff2', '.ttf': 'font/ttf', '.otf': 'font/otf',
};

export function mimeFor(name) {
  return MIME_BY_EXT[path.extname(name).toLowerCase()] ?? 'application/octet-stream';
}

export function sha256File(file, maxBytes = null) {
  const st = fs.statSync(file);
  if (st.size > 2147483647) return null;
  if (maxBytes !== null && st.size > maxBytes) return null;
  return crypto.createHash('sha256').update(fs.readFileSync(file)).digest('hex');
}

export function sha256Buffer(buffer) {
  return crypto.createHash('sha256').update(buffer).digest('hex');
}

/** Decode bytes as strict UTF-8; null when invalid. */
export function decodeUtf8(buffer) {
  try {
    return new TextDecoder('utf-8', { fatal: true }).decode(buffer);
  } catch {
    return null;
  }
}

export function looksBinary(buffer) {
  const sample = buffer.subarray(0, Math.min(buffer.length, 8192));
  if (sample.includes(0)) return true;
  return decodeUtf8(sample) === null && sample.length > 0;
}

export function isoTime(ms) {
  return new Date(ms).toISOString().replace(/\.\d{3}Z$/, '+00:00');
}

/** Detect the dominant line-ending style of a text buffer. */
function detectEol(text) {
  const crlf = (text.match(/\r\n/g) || []).length;
  const lf = (text.match(/(?<!\r)\n/g) || []).length;
  const cr = (text.match(/\r(?!\n)/g) || []).length;
  if (crlf >= lf && crlf >= cr && crlf > 0) return '\r\n';
  if (cr > lf && cr > crlf) return '\r';
  return '\n';
}

export function assertValidContent(content, maxWriteBytes, label = 'content') {
  if (typeof content !== 'string') throw new ValidationException(`${label} must be a string.`);
  const bytes = Buffer.byteLength(content, 'utf8');
  if (bytes > maxWriteBytes) {
    throw new LimitException(`The ${label} is ${bytes} bytes, exceeding limits.max_write_bytes (${maxWriteBytes}).`);
  }
  if (content.includes('\0')) throw new ValidationException(`${label} must not contain NUL bytes.`);
  return bytes;
}

/** Validate optimistic-concurrency guards against the current file state. */
function assertConcurrency(stat, args, filePath) {
  const { expected_sha256, expected_mtime_ms } = args;
  if (expected_sha256 !== undefined && expected_sha256 !== null) {
    const current = sha256File(filePath, null);
    if (current !== expected_sha256) {
      throw new ConflictException(`SHA-256 mismatch: the file changed since it was read (expected ${String(expected_sha256).slice(0, 12)}\u2026, current ${(current ?? '').slice(0, 12)}\u2026). File left untouched.`);
    }
  }
  if (expected_mtime_ms !== undefined && expected_mtime_ms !== null) {
    if (Math.floor(stat.mtimeMs) !== Math.floor(Number(expected_mtime_ms))) {
      throw new ConflictException('mtime mismatch: the file changed since it was read. File left untouched.');
    }
  }
}

function statOrThrow(absolute, existsCheck) {
  let st;
  try { st = fs.lstatSync(absolute); } catch {
    throw new NotFoundException(`File not found: ${existsCheck}`);
  }
  return st;
}

function ensureParentDirs(absolute, createDirs) {
  const parent = path.dirname(absolute);
  if (fs.existsSync(parent)) return;
  if (createDirs === false) {
    throw new NotFoundException(`Parent directory does not exist: ${path.basename(parent)}/`);
  }
  fs.mkdirSync(parent, { recursive: true });
}

function revalidateWritable(guard, resolved) {
  return guard.assertWritable(resolved.relative, { allowRoot: resolved.relative === '.' });
}

function atomicWrite(absolute, buffer) {
  const dir = path.dirname(absolute);
  const tmp = path.join(dir, `.${path.basename(absolute)}.tmp-${process.pid}-${crypto.randomBytes(3).toString('hex')}`);
  try {
    fs.writeFileSync(tmp, buffer);
    fs.renameSync(tmp, absolute);
  } finally {
    try { fs.unlinkSync(tmp); } catch { /* already renamed */ }
  }
}

export class FileReader {
  constructor(config, guard) {
    this.config = config;
    this.guard = guard;
  }

  readFile(args) {
    const resolved = this.guard.assertReadable(args.path);
    const st = statOrThrow(resolved.absolute, resolved.relative);
    if (st.isDirectory()) throw new ValidationException(`Path is a directory, not a file: ${resolved.relative}`);
    if (st.isSymbolicLink()) throw new ValidationException('Refusing to read a symbolic link.');
    if (st.size > this.config.get('limits.max_read_bytes')) {
      throw new LimitException(`File is ${st.size} bytes, exceeding limits.max_read_bytes (${this.config.get('limits.max_read_bytes')}). Use read_file_chunk.`);
    }
    const buffer = fs.readFileSync(resolved.absolute);
    if (looksBinary(buffer)) throw new ValidationException('File appears to be binary; text tools refuse binary files.');
    const text = decodeUtf8(buffer);
    if (text === null) throw new ValidationException('File is not valid UTF-8.');
    const lines = text.split(/\r\n|\r|\n/);
    if (lines.length > 0 && lines[lines.length - 1] === '' && text.length > 0) lines.pop();
    return {
      content: text,
      lines: lines.length,
      size: st.size,
      sha256: sha256Buffer(buffer),
      mtime: isoTime(st.mtimeMs),
      is_binary: false,
    };
  }

  readFileLines(args) {
    const resolved = this.guard.assertReadable(args.path);
    const st = statOrThrow(resolved.absolute, resolved.relative);
    if (st.isDirectory()) throw new ValidationException(`Path is a directory, not a file: ${resolved.relative}`);
    if (st.size > this.config.get('limits.max_read_bytes')) {
      throw new LimitException(`File is ${st.size} bytes, exceeding limits.max_read_bytes (${this.config.get('limits.max_read_bytes')}). Use read_file_chunk.`);
    }
    const buffer = fs.readFileSync(resolved.absolute);
    if (looksBinary(buffer)) throw new ValidationException('File appears to be binary; text tools refuse binary files.');
    const text = decodeUtf8(buffer);
    if (text === null) throw new ValidationException('File is not valid UTF-8.');
    const all = text.split(/\r\n|\r|\n/);
    if (all.length > 0 && all[all.length - 1] === '' && text.length > 0) all.pop();
    const total = all.length;
    let start = Math.max(1, Math.floor(Number(args.start_line)));
    if (!Number.isFinite(start) || start < 1) throw new ValidationException('start_line must be an integer >= 1.');
    let end = args.end_line === undefined || args.end_line === null ? total : Math.floor(Number(args.end_line));
    if (!Number.isFinite(end) || end < 1) throw new ValidationException('end_line must be an integer >= 1.');
    if (start > end) throw new ValidationException('start_line must not exceed end_line.');
    if (start > total) start = total + 1;
    if (end > total) end = total;
    const lines = [];
    for (let n = start; n <= Math.max(end, start - 1); n++) lines.push({ number: n, text: all[n - 1] ?? '' });
    return {
      lines,
      total_lines: total,
      size: st.size,
      sha256: sha256Buffer(buffer),
      mtime: isoTime(st.mtimeMs),
    };
  }

  readFileChunk(args) {
    const resolved = this.guard.assertReadable(args.path);
    const st = statOrThrow(resolved.absolute, resolved.relative);
    if (st.isDirectory()) throw new ValidationException(`Path is a directory, not a file: ${resolved.relative}`);
    if (st.size > this.config.get('limits.max_chunked_file_bytes')) {
      throw new LimitException(`File is ${st.size} bytes, exceeding limits.max_chunked_file_bytes.`);
    }
    const maxChunk = this.config.get('limits.max_chunk_bytes');
    const offset = Math.floor(Number(args.offset_bytes));
    if (!Number.isFinite(offset) || offset < 0) throw new ValidationException('offset_bytes must be an integer >= 0.');
    let length = args.length_bytes === undefined || args.length_bytes === null ? Math.min(65536, maxChunk) : Math.floor(Number(args.length_bytes));
    if (!Number.isFinite(length) || length < 1) throw new ValidationException('length_bytes must be an integer >= 1.');
    if (length > maxChunk) length = maxChunk;
    if (offset >= st.size) {
      return { content: '', offset, next_offset: null, eof: true, size: st.size };
    }
    // Pull a little extra context to repair a split multi-byte sequence.
    const handle = fs.openSync(resolved.absolute, 'r');
    let buffer;
    try {
      buffer = Buffer.alloc(Math.min(length + 4, st.size - offset));
      const read = fs.readSync(handle, buffer, 0, buffer.length, offset);
      buffer = buffer.subarray(0, read);
    } finally {
      fs.closeSync(handle);
    }
    let chunk = buffer.subarray(0, Math.min(length, buffer.length));
    // Do not cut a multi-byte UTF-8 character: extend the window until the
    // chunk ends on a character boundary (or the file ends).
    while (chunk.length > 0) {
      const probe = buffer.subarray(0, chunk.length);
      if (decodeUtf8(probe) !== null || offset + chunk.length >= st.size) break;
      // Cut is mid-character: try consuming up to 3 extra bytes to complete it.
      if (chunk.length < length + 3 && chunk.length < buffer.length) {
        chunk = buffer.subarray(0, chunk.length + 1);
        continue;
      }
      chunk = buffer.subarray(0, chunk.length - 1);
      break;
    }
    let content = decodeUtf8(chunk.subarray(0, chunk.length)) ?? '';
    const byteLength = Buffer.byteLength(content, 'utf8');
    const nextOffset = offset + byteLength;
    return {
      content,
      offset,
      next_offset: nextOffset >= st.size ? null : nextOffset,
      eof: nextOffset >= st.size,
      size: st.size,
    };
  }
}

export class FileWriter {
  constructor(config, guard) {
    this.config = config;
    this.guard = guard;
  }

  createFile(args) {
    const resolved = this.guard.assertWritable(args.path);
    const bytes = assertValidContent(args.content, this.config.get('limits.max_write_bytes'), 'content');
    const exists = fs.existsSync(resolved.absolute);
    if (exists && !args.overwrite) {
      throw new ConflictException(`File already exists: ${resolved.relative}. Set overwrite=true to replace it.`);
    }
    ensureParentDirs(resolved.absolute, args.create_dirs);
    revalidateWritable(this.guard, resolved);
    const buffer = Buffer.from(args.content, 'utf8');
    atomicWrite(resolved.absolute, buffer);
    const st = fs.statSync(resolved.absolute);
    return {
      path: resolved.relative,
      bytes,
      sha256: sha256Buffer(buffer),
      mtime: isoTime(st.mtimeMs),
      created: !exists,
      already_existed: exists,
    };
  }

  writeFile(args) {
    const resolved = this.guard.assertWritable(args.path);
    const bytes = assertValidContent(args.content, this.config.get('limits.max_write_bytes'), 'content');
    if (fs.existsSync(resolved.absolute)) {
      const st = fs.lstatSync(resolved.absolute);
      if (st.isDirectory()) throw new ValidationException(`Path is a directory, not a file: ${resolved.relative}`);
      if (st.isSymbolicLink()) throw new ValidationException('Refusing to write through a symbolic link.');
      assertConcurrency(st, args, resolved.absolute);
      const existing = fs.readFileSync(resolved.absolute);
      if (looksBinary(existing)) throw new ValidationException('File appears to be binary; text tools refuse binary files.');
    }
    ensureParentDirs(resolved.absolute, args.create_dirs);
    const buffer = Buffer.from(args.content, 'utf8');
    atomicWrite(resolved.absolute, buffer);
    const st = fs.statSync(resolved.absolute);
    return {
      path: resolved.relative,
      bytes,
      size: st.size,
      sha256: sha256Buffer(buffer),
      mtime: isoTime(st.mtimeMs),
    };
  }

  appendFile(args) {
    const resolved = this.guard.assertWritable(args.path);
    const createIfMissing = args.create_if_missing !== false;
    if (!fs.existsSync(resolved.absolute) && !createIfMissing) {
      throw new NotFoundException(`File not found: ${resolved.relative}`);
    }
    if (fs.existsSync(resolved.absolute)) {
      const st = fs.lstatSync(resolved.absolute);
      if (st.isDirectory()) throw new ValidationException(`Path is a directory, not a file: ${resolved.relative}`);
      if (st.isSymbolicLink()) throw new ValidationException('Refusing to write through a symbolic link.');
      assertConcurrency(st, args, resolved.absolute);
      const existing = fs.readFileSync(resolved.absolute);
      if (looksBinary(existing)) throw new ValidationException('File appears to be binary; text tools refuse binary files.');
    }
    assertValidContent(args.content, this.config.get('limits.max_write_bytes'), 'content');
    const existingBuffer = fs.existsSync(resolved.absolute) ? fs.readFileSync(resolved.absolute) : Buffer.alloc(0);
    const merged = Buffer.concat([existingBuffer, Buffer.from(args.content, 'utf8')]);
    if (merged.length > this.config.get('limits.max_write_bytes')) {
      throw new LimitException(`Resulting file would be ${merged.length} bytes, exceeding limits.max_write_bytes.`);
    }
    ensureParentDirs(resolved.absolute, true);
    revalidateWritable(this.guard, resolved);
    atomicWrite(resolved.absolute, merged);
    const st = fs.statSync(resolved.absolute);
    return {
      path: resolved.relative,
      bytes: Buffer.byteLength(args.content, 'utf8'),
      size: st.size,
      sha256: sha256Buffer(merged),
      mtime: isoTime(st.mtimeMs),
    };
  }

  replaceInFile(args) {
    const resolved = this.guard.assertWritable(args.path);
    const st = statOrThrow(resolved.absolute, resolved.relative);
    if (st.isDirectory()) throw new ValidationException(`Path is a directory, not a file: ${resolved.relative}`);
    if (st.isSymbolicLink()) throw new ValidationException('Refusing to write through a symbolic link.');
    assertConcurrency(st, args, resolved.absolute);
    if (st.size > this.config.get('limits.max_read_bytes')) {
      throw new LimitException(`File is ${st.size} bytes, exceeding limits.max_read_bytes.`);
    }
    const buffer = fs.readFileSync(resolved.absolute);
    if (looksBinary(buffer)) throw new ValidationException('File appears to be binary; text tools refuse binary files.');
    const text = decodeUtf8(buffer);
    if (text === null) throw new ValidationException('File is not valid UTF-8.');

    const search = String(args.search);
    const replace = String(args.replace);
    let newText;
    let replacements = 0;
    if (args.use_regex) {
      const pattern = search;
      if (Buffer.byteLength(pattern, 'utf8') > this.config.get('limits.regex_max_pattern_length')) {
        throw new LimitException(`Regex pattern exceeds limits.regex_max_pattern_length (${this.config.get('limits.regex_max_pattern_length')}).`);
      }
      const flags = args.replace_all ? 'g' : '';
      let regex;
      try { regex = new RegExp(pattern, flags); } catch (e) {
        throw new ValidationException(`Invalid regular expression: ${e.message}`);
      }
      newText = text.replace(regex, (...groups) => {
        replacements++;
        // Expand $1-style backreferences manually (JS replace handles them when
        // replacement is a string passed directly; with a function we lose that).
        return replace.replace(/\$(\d{1,2})|\$\$/g, (m, d) => {
          if (m === '$$') return '$';
          const idx = parseInt(d, 10);
          return idx < groups.length - 2 && groups[idx] !== undefined ? String(groups[idx]) : '';
        });
      });
    } else {
      if (search.length === 0) throw new ValidationException('search must be a non-empty string when use_regex is false.');
      if (args.replace_all) {
        replacements = text.split(search).length - 1;
        newText = text.split(search).join(replace);
      } else {
        const index = text.indexOf(search);
        replacements = index === -1 ? 0 : 1;
        newText = index === -1 ? text : text.slice(0, index) + replace + text.slice(index + search.length);
      }
    }
    if (replacements === 0) throw new NotFoundException('Search text was not found.');
    assertValidContent(newText, this.config.get('limits.max_write_bytes'), 'resulting file');
    revalidateWritable(this.guard, resolved);
    atomicWrite(resolved.absolute, Buffer.from(newText, 'utf8'));
    const newStat = fs.statSync(resolved.absolute);
    return {
      path: resolved.relative,
      replacements,
      size: newStat.size,
      sha256: sha256Buffer(Buffer.from(newText, 'utf8')),
      mtime: isoTime(newStat.mtimeMs),
    };
  }

  replaceLines(args) {
    const resolved = this.guard.assertWritable(args.path);
    const st = statOrThrow(resolved.absolute, resolved.relative);
    if (st.isDirectory()) throw new ValidationException(`Path is a directory, not a file: ${resolved.relative}`);
    if (st.isSymbolicLink()) throw new ValidationException('Refusing to write through a symbolic link.');
    assertConcurrency(st, args, resolved.absolute);
    if (st.size > this.config.get('limits.max_read_bytes')) throw new LimitException(`File is ${st.size} bytes, exceeding limits.max_read_bytes.`);
    const buffer = fs.readFileSync(resolved.absolute);
    if (looksBinary(buffer)) throw new ValidationException('File appears to be binary; text tools refuse binary files.');
    const text = decodeUtf8(buffer);
    if (text === null) throw new ValidationException('File is not valid UTF-8.');
    const eol = detectEol(text);
    const hadTrailingNewline = /\r\n|\r|\n$/.test(text);
    const all = text.split(/\r\n|\r|\n/);
    if (all.length > 0 && all[all.length - 1] === '' && text.length > 0) all.pop();
    const start = Math.floor(Number(args.start_line));
    const end = Math.floor(Number(args.end_line));
    if (!Number.isFinite(start) || start < 1 || !Number.isFinite(end) || end < 1) {
      throw new ValidationException('start_line and end_line must be integers >= 1.');
    }
    if (start > end) throw new ValidationException('start_line must not exceed end_line.');
    if (start > all.length) throw new ValidationException(`start_line (${start}) exceeds the file's line count (${all.length}).`);
    assertValidContent(args.content, this.config.get('limits.max_write_bytes'), 'content');
    const replacementLines = args.content === '' ? [] : String(args.content).split(/\r\n|\r|\n/);
    const updated = [...all.slice(0, start - 1), ...replacementLines, ...all.slice(end)];
    let newText = updated.join(eol);
    if (hadTrailingNewline && newText !== '') newText += eol;
    revalidateWritable(this.guard, resolved);
    atomicWrite(resolved.absolute, Buffer.from(newText, 'utf8'));
    const newStat = fs.statSync(resolved.absolute);
    return {
      path: resolved.relative,
      lines_before: end - start + 1,
      lines_after: replacementLines.length,
      size: newStat.size,
      sha256: sha256Buffer(Buffer.from(newText, 'utf8')),
      mtime: isoTime(newStat.mtimeMs),
    };
  }

  insertContent(args) {
    const resolved = this.guard.assertWritable(args.path);
    const st = statOrThrow(resolved.absolute, resolved.relative);
    if (st.isDirectory()) throw new ValidationException(`Path is a directory, not a file: ${resolved.relative}`);
    if (st.isSymbolicLink()) throw new ValidationException('Refusing to write through a symbolic link.');
    assertConcurrency(st, args, resolved.absolute);
    if (st.size > this.config.get('limits.max_read_bytes')) throw new LimitException(`File is ${st.size} bytes, exceeding limits.max_read_bytes.`);
    const buffer = fs.readFileSync(resolved.absolute);
    if (looksBinary(buffer)) throw new ValidationException('File appears to be binary; text tools refuse binary files.');
    const text = decodeUtf8(buffer);
    if (text === null) throw new ValidationException('File is not valid UTF-8.');
    const eol = detectEol(text);
    const hadTrailingNewline = /\r\n|\r|\n$/.test(text);
    const all = text.split(/\r\n|\r|\n/);
    if (all.length > 0 && all[all.length - 1] === '' && text.length > 0) all.pop();
    const line = Math.floor(Number(args.line));
    if (!Number.isFinite(line) || line < 1) throw new ValidationException('line must be an integer >= 1.');
    if (args.content === '' || typeof args.content !== 'string') throw new ValidationException('content must be a non-empty string.');
    if (line > all.length + 1) throw new ValidationException(`line (${line}) exceeds the file's line count + 1 (${all.length + 1}).`);
    assertValidContent(args.content, this.config.get('limits.max_write_bytes'), 'content');
    const insertLines = String(args.content).split(/\r\n|\r|\n/);
    const updated = [...all.slice(0, line - 1), ...insertLines, ...all.slice(line - 1)];
    let newText = updated.join(eol);
    if (hadTrailingNewline && newText !== '') newText += eol;
    revalidateWritable(this.guard, resolved);
    atomicWrite(resolved.absolute, Buffer.from(newText, 'utf8'));
    const newStat = fs.statSync(resolved.absolute);
    return {
      path: resolved.relative,
      inserted_at: line,
      inserted_lines: insertLines.length,
      size: newStat.size,
      sha256: sha256Buffer(Buffer.from(newText, 'utf8')),
      mtime: isoTime(newStat.mtimeMs),
    };
  }
}

export class DirectoryScanner {
  constructor(config, guard) {
    this.config = config;
    this.guard = guard;
    this.excludedDirs = new Set(config.get('exclude.directories', []));
    this.excludedFiles = (config.get('exclude.files', []) || []).map((p) => this.guard.globToRegExp(p));
    this.maxWalkEntries = config.get('limits.max_walk_entries');
  }

  isExcludedName(name, isDir) {
    if (isDir && this.excludedDirs.has(name)) return true;
    if (!isDir && this.excludedFiles.some((re) => re.test(name))) return true;
    return false;
  }

  /** Bounded iterative walk yielding {path, relative, name, stat} entries. */
  walk(rootAbsolute, rootRelative, { maxDepth = 10, followSymlinks = false, onEntry = null } = {}) {
    const results = [];
    let visited = 0;
    let truncated = false;
    let skippedSymlinks = 0;
    const queue = [{ absolute: rootAbsolute, relative: rootRelative, depth: 0 }];
    while (queue.length > 0) {
      const item = queue.shift();
      let entries;
      try { entries = fs.readdirSync(item.absolute, { withFileTypes: true }); } catch { continue; }
      for (const entry of entries) {
        if (visited >= this.maxWalkEntries) { truncated = true; return { results, truncated, skippedSymlinks }; }
        visited++;
        const childAbs = path.join(item.absolute, entry.name);
        const childRel = item.relative === '.' || item.relative === '' ? entry.name : `${item.relative}/${entry.name}`;
        const isSymlink = entry.isSymbolicLink();
        let st = null;
        try { st = isSymlink ? fs.statSync(childAbs) : fs.lstatSync(childAbs); } catch { continue; }
        const isDir = st.isDirectory() && !(isSymlink && !followSymlinks);
        if (isSymlink) {
          if (!followSymlinks) { skippedSymlinks++; continue; }
        }
        const info = { name: entry.name, path: childRel, absolute: childAbs, stat: st, depth: item.depth + 1, is_dir: isDir };
        if (onEntry) onEntry(info);
        results.push(info);
        if (isDir && item.depth + 1 < maxDepth) {
          queue.push({ absolute: childAbs, relative: childRel, depth: item.depth + 1 });
        }
      }
    }
    return { results, truncated, skippedSymlinks };
  }

  /** Check a directory tree for protected/denied entries (used by copy/delete). */
  treeContainsForbidden(rootAbsolute, rootRelative) {
    const { results } = this.walk(rootAbsolute, rootRelative, { maxDepth: 64 });
    for (const entry of results) {
      if (this.isExcludedName(entry.name, entry.is_dir)) continue;
      if (this.guard.isDeniedPath(entry.path)) return true;
      try {
        if (this.guard.isProtectedPath(entry.absolute)) return true;
      } catch { return true; }
    }
    return false;
  }
}

export class DirectoryManager {
  constructor(config, guard, scanner) {
    this.config = config;
    this.guard = guard;
    this.scanner = scanner;
  }

  entryPayload(entry) {
    return {
      name: entry.name,
      path: entry.path,
      type: entry.is_dir ? 'directory' : 'file',
      size: entry.is_dir ? null : entry.stat.size,
      mtime: isoTime(entry.stat.mtimeMs),
    };
  }

  paginate(items, page, limit) {
    const total = items.length;
    const pages = Math.max(1, Math.ceil(total / limit));
    const safePage = Math.min(Math.max(1, page), pages);
    const slice = items.slice((safePage - 1) * limit, safePage * limit);
    return {
      items: slice,
      total,
      returned: slice.length,
      page: safePage,
      limit,
      has_more: safePage * limit < total,
      truncated: false,
    };
  }

  listDirectory(args, filters) {
    const resolved = this.guard.assertReadable(args.path ?? '.');
    let st;
    try { st = fs.statSync(resolved.absolute); } catch {
      throw new NotFoundException(`Directory not found: ${resolved.relative}`);
    }
    if (!st.isDirectory()) throw new ValidationException(`Path is not a directory: ${resolved.relative}`);
    const { page, limit } = args;
    let entries;
    try { entries = fs.readdirSync(resolved.absolute, { withFileTypes: true }); } catch {
      throw new NotFoundException(`Directory not found: ${resolved.relative}`);
    }
    const items = [];
    for (const entry of entries) {
      const rel = resolved.relative === '.' ? entry.name : `${resolved.relative}/${entry.name}`;
      if (this.scanner.isExcludedName(entry.name, entry.isDirectory())) continue;
      if (this.guard.isDeniedPath(rel)) continue;
      let st;
      try { st = entry.isDirectory() ? fs.statSync(path.join(resolved.absolute, entry.name)) : fs.lstatSync(path.join(resolved.absolute, entry.name)); } catch { continue; }
      const item = this.entryPayload({ name: entry.name, path: rel, stat: st, is_dir: entry.isDirectory() });
      if (filters.match(item.path, entry.name)) items.push(item);
    }
    items.sort((a, b) => (a.type === b.type ? a.name.localeCompare(b.name) : a.type === 'directory' ? -1 : 1));
    return this.paginate(items, page, limit);
  }

  listRecursive(args, filters) {
    const resolved = this.guard.assertReadable(args.path ?? '.');
    let st;
    try { st = fs.statSync(resolved.absolute); } catch {
      throw new NotFoundException(`Directory not found: ${resolved.relative}`);
    }
    if (!st.isDirectory()) throw new ValidationException(`Path is not a directory: ${resolved.relative}`);
    const walk = this.scanner.walk(resolved.absolute, resolved.relative, { maxDepth: args.max_depth, followSymlinks: false });
    const items = [];
    for (const entry of walk.results) {
      if (this.scanner.isExcludedName(entry.name, entry.is_dir)) continue;
      if (this.guard.isDeniedPath(entry.path)) continue;
      if (!filters.match(entry.path, entry.name)) continue;
      items.push(this.entryPayload(entry));
    }
    items.sort((a, b) => a.path.localeCompare(b.path));
    return { ...this.paginate(items, args.page, args.limit), truncated: walk.truncated, skipped_symlinks: walk.skippedSymlinks };
  }

  tree(args, filters) {
    const resolved = this.guard.assertReadable(args.path ?? '.');
    let st;
    try { st = fs.statSync(resolved.absolute); } catch {
      throw new NotFoundException(`Directory not found: ${resolved.relative}`);
    }
    if (!st.isDirectory()) throw new ValidationException(`Path is not a directory: ${resolved.relative}`);

    const rootNode = {
      name: resolved.relative === '.' ? '.' : path.posix.basename(resolved.relative),
      path: resolved.relative,
      type: 'directory',
      children: [],
    };
    let truncated = false;
    let skippedSymlinks = 0;
    const build = (absolute, relative, depth, container) => {
      if (depth >= args.max_depth) { truncated = true; return; }
      let entries;
      try { entries = fs.readdirSync(absolute, { withFileTypes: true }); } catch { return; }
      const dirNodes = [];
      for (const entry of entries) {
        const childAbs = path.join(absolute, entry.name);
        const childRel = relative === '.' ? entry.name : `${relative}/${entry.name}`;
        if (entry.isSymbolicLink()) { skippedSymlinks++; continue; }
        if (this.scanner.isExcludedName(entry.name, entry.isDirectory())) continue;
        if (this.guard.isDeniedPath(childRel)) continue;
        let childSt;
        try { childSt = entry.isDirectory() ? fs.statSync(childAbs) : fs.lstatSync(childAbs); } catch { continue; }
        const keepAncestor = filters.keepAncestor(childRel, entry.isDirectory(), depth + 1);
        if (entry.isDirectory()) {
          const node = { name: entry.name, path: childRel, type: 'directory', children: [] };
          build(childAbs, childRel, depth + 1, node.children);
          if (keepAncestor || node.children.length > 0) {
            if (filters.match(childRel, entry.name) || node.children.length > 0) dirNodes.push(node);
          }
        } else {
          if (!filters.match(childRel, entry.name)) continue;
          container.push({
            name: entry.name,
            path: childRel,
            type: 'file',
            size: childSt.size,
            mtime: isoTime(childSt.mtimeMs),
          });
        }
      }
      dirNodes.sort((a, b) => a.name.localeCompare(b.name));
      container.push(...dirNodes);
      container.sort((a, b) => (a.type === b.type ? a.name.localeCompare(b.name) : a.type === 'directory' ? -1 : 1));
    };
    build(resolved.absolute, resolved.relative, 0, rootNode.children);
    return { root: rootNode, max_depth: args.max_depth, truncated, skipped_symlinks: skippedSymlinks };
  }

  stats(args) {
    const resolved = this.guard.assertReadable(args.path ?? '.');
    let st;
    try { st = fs.statSync(resolved.absolute); } catch {
      throw new NotFoundException(`Directory not found: ${resolved.relative}`);
    }
    if (!st.isDirectory()) throw new ValidationException(`Path is not a directory: ${resolved.relative}`);
    const walk = this.scanner.walk(resolved.absolute, resolved.relative, { maxDepth: args.max_depth, followSymlinks: false });
    let files = 0;
    let directories = 0;
    let totalBytes = 0;
    const byExtension = {};
    const emptyDirectories = [];
    const dirsSeen = new Set();
    const childCount = new Map();
    for (const entry of walk.results) {
      if (this.scanner.isExcludedName(entry.name, entry.is_dir)) continue;
      if (this.guard.isDeniedPath(entry.path)) continue;
      if (entry.is_dir) {
        directories++;
        dirsSeen.add(entry.path);
        childCount.set(entry.path, 0);
        const parentRel = entry.path.includes('/') ? entry.path.slice(0, entry.path.lastIndexOf('/')) : '.';
        if (childCount.has(parentRel)) childCount.set(parentRel, childCount.get(parentRel) + 1);
        else if (parentRel !== '.' && parentRel !== resolved.relative) { /* parent outside scanned depth */ }
        else if (parentRel === resolved.relative || (parentRel === '.' && resolved.relative === '.')) { /* direct child of root: counted at root level */ }
      } else {
        files++;
        totalBytes += entry.stat.size;
        const ext = path.extname(entry.name).toLowerCase();
        byExtension[ext === '' ? '(none)' : ext] = (byExtension[ext === '' ? '(none)' : ext] ?? 0) + 1;
        const parentRel = entry.path.includes('/') ? entry.path.slice(0, entry.path.lastIndexOf('/')) : (resolved.relative === '.' ? '.' : resolved.relative);
        if (childCount.has(parentRel)) childCount.set(parentRel, childCount.get(parentRel) + 1);
        else if (parentRel === '.' || parentRel === resolved.relative) { /* direct child of scan root */ rootHasChildren = true; }
      }
    }
    var rootHasChildren = false;
    for (const dir of dirsSeen) {
      if ((childCount.get(dir) ?? 0) === 0) emptyDirectories.push(dir);
    }
    const byExtensionSorted = {};
    for (const key of Object.keys(byExtension).sort()) byExtensionSorted[key] = byExtension[key];
    return {
      path: resolved.relative,
      max_depth: args.max_depth,
      files,
      directories,
      total_bytes: totalBytes,
      by_extension: byExtensionSorted,
      empty_directories_count: emptyDirectories.length,
      empty_directories: emptyDirectories.sort(),
      truncated: walk.truncated,
      skipped_symlinks: walk.skippedSymlinks,
    };
  }

  findFiles(args, filters) {
    const resolved = this.guard.assertReadable(args.path ?? '.');
    let st;
    try { st = fs.statSync(resolved.absolute); } catch {
      throw new NotFoundException(`Directory not found: ${resolved.relative}`);
    }
    if (!st.isDirectory()) throw new ValidationException(`Path is not a directory: ${resolved.relative}`);
    const extensions = (args.extensions ?? []).map((e) => (e.startsWith('.') ? e.toLowerCase() : `.${e.toLowerCase()}`));
    let nameRe = null;
    if (args.name_pattern !== undefined && args.name_pattern !== null) {
      nameRe = this.guard.globToRegExp(args.name_pattern);
    }
    const walk = this.scanner.walk(resolved.absolute, resolved.relative, { maxDepth: args.max_depth, followSymlinks: false });
    const items = [];
    for (const entry of walk.results) {
      if (entry.is_dir) continue;
      if (this.scanner.isExcludedName(entry.name, false)) continue;
      if (this.guard.isDeniedPath(entry.path)) continue;
      if (!filters.match(entry.path, entry.name)) continue;
      if (nameRe && !nameRe.test(entry.name)) continue;
      if (extensions.length > 0 && !extensions.includes(path.extname(entry.name).toLowerCase())) continue;
      items.push(this.entryPayload(entry));
    }
    items.sort((a, b) => a.path.localeCompare(b.path));
    return { ...this.paginate(items, args.page, args.limit), truncated: walk.truncated, skipped_symlinks: walk.skippedSymlinks };
  }

  findEmptyDirectories(args, filters) {
    const resolved = this.guard.assertReadable(args.path ?? '.');
    let st;
    try { st = fs.statSync(resolved.absolute); } catch {
      throw new NotFoundException(`Directory not found: ${resolved.relative}`);
    }
    if (!st.isDirectory()) throw new ValidationException(`Path is not a directory: ${resolved.relative}`);
    const walk = this.scanner.walk(resolved.absolute, resolved.relative, { maxDepth: args.max_depth, followSymlinks: false });
    const hasChildren = new Set();
    for (const entry of walk.results) {
      const parentRel = entry.path.includes('/') ? entry.path.slice(0, entry.path.lastIndexOf('/')) : null;
      if (parentRel !== null) hasChildren.add(parentRel);
    }
    const items = [];
    for (const entry of walk.results) {
      if (!entry.is_dir) continue;
      if (this.scanner.isExcludedName(entry.name, true)) continue;
      if (this.guard.isDeniedPath(entry.path)) continue;
      if (!filters.match(entry.path, entry.name)) continue;
      if (!hasChildren.has(entry.path)) items.push({ path: entry.path, mtime: isoTime(entry.stat.mtimeMs) });
    }
    items.sort((a, b) => a.path.localeCompare(b.path));
    return { ...this.paginate(items, args.page, args.limit), truncated: walk.truncated, skipped_symlinks: walk.skippedSymlinks };
  }

  createDirectory(args) {
    const resolved = this.guard.assertWritable(args.path);
    if (fs.existsSync(resolved.absolute)) {
      const st = fs.lstatSync(resolved.absolute);
      if (st.isDirectory()) return { path: resolved.relative, created: false, already_existed: true };
      throw new ConflictException(`A file already exists at this path: ${resolved.relative}`);
    }
    if (args.recursive === false) {
      const parent = path.dirname(resolved.absolute);
      if (!fs.existsSync(parent)) throw new NotFoundException(`Parent directory does not exist: ${path.basename(parent)}/`);
    }
    revalidateWritable(this.guard, resolved);
    fs.mkdirSync(resolved.absolute, { recursive: args.recursive !== false });
    return { path: resolved.relative, created: true, already_existed: false };
  }

  deleteDirectory(args, allowRecursive) {
    const resolved = this.guard.assertWritable(args.path);
    let st;
    try { st = fs.lstatSync(resolved.absolute); } catch {
      throw new NotFoundException(`Directory not found: ${resolved.relative}`);
    }
    if (!st.isDirectory()) throw new ValidationException(`Path is not a directory: ${resolved.relative}`);
    const hasEntries = fs.readdirSync(resolved.absolute).length > 0;
    if (hasEntries) {
      if (!args.recursive) throw new ConflictException('Directory is not empty; pass recursive=true to delete it.');
      if (!allowRecursive) throw new SecurityException('Recursive deletion is disabled on this server.');
      if (this.scanner.treeContainsForbidden(resolved.absolute, resolved.relative)) {
        throw new SecurityException('Directory contains protected or denied paths; deletion aborted.');
      }
      revalidateWritable(this.guard, resolved);
      fs.rmSync(resolved.absolute, { recursive: true, force: false });
    } else {
      revalidateWritable(this.guard, resolved);
      fs.rmdirSync(resolved.absolute);
    }
    return { path: resolved.relative, deleted: true, recursive: hasEntries && args.recursive === true };
  }
}

export class FileManager {
  constructor(config, guard, scanner) {
    this.config = config;
    this.guard = guard;
    this.scanner = scanner;
  }

  fileInfo(args) {
    const resolved = this.guard.assertReadable(args.path);
    let st;
    try { st = fs.lstatSync(resolved.absolute); } catch {
      throw new NotFoundException(`File not found: ${resolved.relative}`);
    }
    const isDir = st.isDirectory();
    const isSymlink = st.isSymbolicLink();
    let size = isDir ? null : st.size;
    let binary = null;
    let sha = null;
    const includeSha = args.include_sha256 !== false;
    if (!isDir && !isSymlink) {
      if (st.size <= this.config.get('limits.max_read_bytes')) {
        const buffer = fs.readFileSync(resolved.absolute);
        binary = looksBinary(buffer);
        if (includeSha && !binary) sha = sha256Buffer(buffer);
      }
    }
    const mode = st.mode & 0o7777;
    return {
      path: resolved.relative,
      name: path.posix.basename(resolved.relative),
      type: isDir ? 'directory' : isSymlink ? 'symlink' : 'file',
      size,
      extension: isDir ? null : path.extname(resolved.relative) || null,
      mime: isDir ? null : mimeFor(resolved.relative),
      permissions: `0${mode.toString(8).padStart(3, '0')}`,
      created: isoTime(st.birthtimeMs || st.mtimeMs),
      modified: isoTime(st.mtimeMs),
      accessed: isoTime(st.atimeMs),
      is_binary: binary,
      sha256: sha,
    };
  }

  rename(args, { overwrite = false, createDirs = true } = {}) {
    const source = this.guard.assertWritable(args.path ?? args.source);
    const dest = this.guard.assertWritable(args.new_path ?? args.destination);
    let srcSt;
    try { srcSt = fs.lstatSync(source.absolute); } catch {
      throw new NotFoundException(`Source not found: ${source.relative}`);
    }
    if (this.guard.isDeniedPath(dest.relative) || this.guard.isProtectedPath(dest.absolute)) {
      throw new SecurityException('Access denied for protected destination path.');
    }
    if (fs.existsSync(dest.absolute)) {
      if (!overwrite) throw new ConflictException(`Destination already exists: ${dest.relative}. Set overwrite=true to replace it.`);
      const destSt = fs.lstatSync(dest.absolute);
      if (destSt.isDirectory() && fs.readdirSync(dest.absolute).length > 0) {
        throw new ConflictException('Refusing to replace a non-empty directory.');
      }
      fs.rmSync(dest.absolute, { recursive: true });
    }
    if (createDirs) {
      const parent = path.dirname(dest.absolute);
      if (!fs.existsSync(parent)) fs.mkdirSync(parent, { recursive: true });
    }
    revalidateWritable(this.guard, source);
    revalidateWritable(this.guard, dest);
    try {
      fs.renameSync(source.absolute, dest.absolute);
    } catch (e) {
      if (e.code === 'EXDEV') throw new ValidationException('Cross-device move is not supported; copy_path cannot span filesystems.');
      throw e;
    }
    return { source: source.relative, destination: dest.relative, moved: true };
  }

  move(args, { overwrite = false, createDirs = true } = {}) {
    return this.rename(args, { overwrite, createDirs });
  }

  copy(args, { overwrite = false, recursive = true, createDirs = true } = {}) {
    const source = this.guard.assertReadable(args.source);
    const dest = this.guard.assertWritable(args.destination);
    let srcSt;
    try { srcSt = fs.lstatSync(source.absolute); } catch {
      throw new NotFoundException(`Source not found: ${source.relative}`);
    }
    if (srcSt.isDirectory() && !recursive) {
      throw new ValidationException('Source is a directory; pass recursive=true to copy it.');
    }
    if (this.guard.isDeniedPath(dest.relative) || this.guard.isProtectedPath(dest.absolute)) {
      throw new SecurityException('Access denied for protected destination path.');
    }
    if (fs.existsSync(dest.absolute)) {
      if (!overwrite) throw new ConflictException(`Destination already exists: ${dest.relative}. Set overwrite=true to replace it.`);
      const destSt = fs.lstatSync(dest.absolute);
      if (destSt.isDirectory() && fs.readdirSync(dest.absolute).length > 0) {
        throw new ConflictException('Refusing to replace a non-empty directory.');
      }
      fs.rmSync(dest.absolute, { recursive: true });
    }
    if (createDirs) {
      const parent = path.dirname(dest.absolute);
      if (!fs.existsSync(parent)) fs.mkdirSync(parent, { recursive: true });
    }
    revalidateWritable(this.guard, source);
    revalidateWritable(this.guard, dest);
    if (srcSt.isDirectory()) {
      if (this.scanner.treeContainsForbidden(source.absolute, source.relative)) {
        throw new SecurityException('Source tree contains protected or denied paths; copy aborted.');
      }
      let copied = 0;
      const copyTree = (fromAbs, toAbs, fromRel) => {
        fs.mkdirSync(toAbs, { recursive: true });
        for (const entry of fs.readdirSync(fromAbs, { withFileTypes: true })) {
          if (entry.isSymbolicLink()) throw new SecurityException('Source tree contains symbolic links; copy aborted.');
          if (this.scanner.isExcludedName(entry.name, entry.isDirectory())) continue;
          const childFrom = path.join(fromAbs, entry.name);
          const childTo = path.join(toAbs, entry.name);
          const childRel = fromRel === '.' ? entry.name : `${fromRel}/${entry.name}`;
          if (this.guard.isDeniedPath(childRel)) continue;
          if (entry.isDirectory()) copyTree(childFrom, childTo, childRel);
          else { fs.copyFileSync(childFrom, childTo); copied++; }
        }
      };
      copyTree(source.absolute, dest.absolute, source.relative);
      return { source: source.relative, destination: dest.relative, copied: true, files_copied: copied };
    }
    fs.copyFileSync(source.absolute, dest.absolute);
    return { source: source.relative, destination: dest.relative, copied: true, files_copied: 1 };
  }

  deleteFile(args) {
    const resolved = this.guard.assertWritable(args.path);
    let st;
    try { st = fs.lstatSync(resolved.absolute); } catch {
      throw new NotFoundException(`File not found: ${resolved.relative}`);
    }
    if (st.isDirectory()) throw new ValidationException(`Path is a directory; use delete_directory: ${resolved.relative}`);
    revalidateWritable(this.guard, resolved);
    fs.unlinkSync(resolved.absolute);
    return { path: resolved.relative, deleted: true };
  }

  setPermissions(args) {
    const resolved = this.guard.assertWritable(args.path);
    const modeText = String(args.mode);
    if (!/^[0-7]{3,4}$/.test(modeText)) throw new ValidationException('mode must be a 3- or 4-digit octal string.');
    const mode = parseInt(modeText, 8);
    if (mode & 0o7000) throw new ValidationException('Special bits (setuid/setgid/sticky) are not allowed.');
    let st;
    try { st = fs.lstatSync(resolved.absolute); } catch {
      throw new NotFoundException(`Path not found: ${resolved.relative}`);
    }
    const changed = [];
    const apply = (target) => {
      try { fs.chmodSync(target, mode); changed.push(target); } catch { /* skip */ }
    };
    if (st.isDirectory() && args.recursive) {
      if (this.scanner.treeContainsForbidden(resolved.absolute, resolved.relative)) {
        throw new SecurityException('Directory contains protected or denied paths; operation aborted.');
      }
      revalidateWritable(this.guard, resolved);
      apply(resolved.absolute);
      const walk = this.scanner.walk(resolved.absolute, resolved.relative, { maxDepth: 64, followSymlinks: false });
      for (const entry of walk.results) {
        if (this.guard.isDeniedPath(entry.path)) continue;
        apply(entry.absolute);
      }
    } else if (st.isSymbolicLink()) {
      throw new ValidationException('Refusing to change permissions through a symbolic link.');
    } else {
      revalidateWritable(this.guard, resolved);
      apply(resolved.absolute);
    }
    return { path: resolved.relative, mode: `0${mode.toString(8).padStart(3, '0')}`, changed: changed.length };
  }
}

export class FileSearcher {
  constructor(config, guard, scanner) {
    this.config = config;
    this.guard = guard;
    this.scanner = scanner;
  }

  search(args, { regex = false } = {}) {
    const query = String(args.query);
    const maxFileBytes = this.config.get('limits.max_search_file_bytes');
    const maxFiles = args.max_files ?? this.config.get('limits.max_search_files');
    const maxResults = Math.min(args.max_results ?? this.config.get('limits.max_search_results'), this.config.get('limits.max_search_results'));
    const snippetBytes = this.config.get('limits.search_snippet_bytes');

    let regexObj = null;
    if (regex) {
      if (Buffer.byteLength(query, 'utf8') > this.config.get('limits.regex_max_pattern_length')) {
        throw new LimitException(`Regex pattern exceeds limits.regex_max_pattern_length (${this.config.get('limits.regex_max_pattern_length')}).`);
      }
      try {
        regexObj = new RegExp(query, args.case_sensitive ? '' : 'i');
      } catch (e) {
        throw new ValidationException(`Invalid regular expression: ${e.message}`);
      }
    }
    const needle = args.case_sensitive ? query : query.toLowerCase();

    // Collect search roots (files and directories).
    const roots = (args.paths && args.paths.length > 0 ? args.paths : ['.']).slice(0, 50);
    const files = [];
    for (const root of roots) {
      const resolved = this.guard.assertReadable(root);
      let st;
      try { st = fs.statSync(resolved.absolute); } catch {
        throw new NotFoundException(`Path not found: ${resolved.relative}`);
      }
      if (st.isDirectory()) {
        const walk = this.scanner.walk(resolved.absolute, resolved.relative, { maxDepth: args.max_depth, followSymlinks: false });
        for (const entry of walk.results) {
          if (entry.is_dir) continue;
          if (this.scanner.isExcludedName(entry.name, false)) continue;
          if (this.guard.isDeniedPath(entry.path)) continue;
          if (!args.filters.match(entry.path, entry.name)) continue;
          files.push({ absolute: entry.absolute, relative: entry.path, size: entry.stat.size });
        }
      } else if (st.isFile()) {
        if (this.guard.isDeniedPath(resolved.relative)) continue;
        if (!args.filters.match(resolved.relative, path.posix.basename(resolved.relative))) continue;
        files.push({ absolute: resolved.absolute, relative: resolved.relative, size: st.size });
      }
    }
    files.sort((a, b) => a.relative.localeCompare(b.relative));

    const matches = [];
    let truncated = false;
    let scanned = 0;
    for (const file of files) {
      if (matches.length >= maxResults || scanned >= maxFiles) break;
      if (file.size > maxFileBytes) continue;
      scanned++;
      let buffer;
      try { buffer = fs.readFileSync(file.absolute); } catch { continue; }
      if (looksBinary(buffer)) continue;
      const text = decodeUtf8(buffer);
      if (text === null) continue;
      const lines = text.split(/\r\n|\r|\n/);
      for (let i = 0; i < lines.length; i++) {
        const line = lines[i];
        let column = -1;
        if (regexObj) {
          const m = regexObj.exec(line);
          if (m) column = m.index + 1;
        } else {
          const haystack = args.case_sensitive ? line : line.toLowerCase();
          const idx = haystack.indexOf(needle);
          if (idx !== -1) column = idx + 1;
        }
        if (column === -1) continue;
        const startByte = Math.max(0, column - 1 - Math.floor(snippetBytes / 2));
        const snippet = line.slice(startByte, startByte + snippetBytes);
        matches.push({
          path: file.relative,
          line: i + 1,
          column,
          text: line.length > 4000 ? line.slice(0, 4000) : line,
          snippet,
        });
        if (matches.length >= maxResults) { truncated = true; break; }
      }
    }
    if (scanned < files.length) truncated = true;
    return {
      query,
      total: matches.length,
      returned: matches.length,
      matches,
      truncated,
      files_scanned: scanned,
      max_files: maxFiles,
      max_results: maxResults,
    };
  }
}
