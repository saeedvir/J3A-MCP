/**
 * Safe ZIP manager: create/add/list/inspect/extract/delete implemented directly
 * on node:zlib (store + deflate). Includes Zip Slip, symlink-entry, encrypted-
 * entry, zip-bomb (entry/size/ratio) defenses, no-overwrite defaults and
 * rollback of partial extraction.
 */
import fs from 'node:fs';
import path from 'node:path';
import zlib from 'node:zlib';
import { PassThrough } from 'node:stream';
import {
  NotFoundException, ConflictException, LimitException, ValidationException, SecurityException,
} from './errors.js';

const EOCD_SIG = 0x06054b50;
const CDH_SIG = 0x02014b50;
const LFH_SIG = 0x04034b50;
const S_IFLNK = 0o120000;
const S_IFDIR = 0o040000;

/* ---------------------------------- CRC32 --------------------------------- */
const CRC_TABLE = (() => {
  const table = new Int32Array(256);
  for (let n = 0; n < 256; n++) {
    let c = n;
    for (let k = 0; k < 8; k++) c = (c & 1) ? (0xEDB88320 ^ (c >>> 1)) : (c >>> 1);
    table[n] = c;
  }
  return table;
})();

function crc32(buffer) {
  let crc = -1;
  for (let i = 0; i < buffer.length; i++) {
    crc = (crc >>> 8) ^ CRC_TABLE[(crc ^ buffer[i]) & 0xFF];
  }
  return (crc ^ -1) >>> 0;
}

/* ------------------------------- ZIP parsing ------------------------------ */

export class ZipEntry {
  constructor(fields) {
    Object.assign(this, fields);
  }
  get isDirectory() {
    return this.name.endsWith('/') || (this.externalAttrs >>> 16 & 0o170000) === S_IFDIR;
  }
  get isSymlink() {
    return (this.externalAttrs >>> 16 & 0o170000) === S_IFLNK;
  }
  get isEncrypted() {
    return (this.flags & 0x1) !== 0;
  }
  get compressionRatio() {
    if (this.compressedSize === 0) return this.uncompressedSize === 0 ? 1 : Infinity;
    return this.uncompressedSize / this.compressedSize;
  }
}

function readZipEntries(buffer) {
  // Find EOCD scanning backwards (max comment 65535 + 22).
  let eocdOffset = -1;
  const minOffset = Math.max(0, buffer.length - 22 - 65535);
  for (let i = buffer.length - 22; i >= minOffset; i--) {
    if (buffer.readUInt32LE(i) === EOCD_SIG) { eocdOffset = i; break; }
  }
  if (eocdOffset === -1) throw new ValidationException('Not a valid ZIP archive (no End of Central Directory record).');
  const entryCount = buffer.readUInt16LE(eocdOffset + 10);
  const cdOffset = buffer.readUInt32LE(eocdOffset + 16);
  if (cdOffset > buffer.length) throw new ValidationException('ZIP archive is malformed (central directory out of bounds).');

  const entries = [];
  let ptr = cdOffset;
  for (let i = 0; i < entryCount; i++) {
    if (ptr + 46 > buffer.length || buffer.readUInt32LE(ptr) !== CDH_SIG) {
      throw new ValidationException('ZIP archive is malformed (central directory record).');
    }
    const flags = buffer.readUInt16LE(ptr + 8);
    const method = buffer.readUInt16LE(ptr + 10);
    const crc = buffer.readUInt32LE(ptr + 16);
    const compressedSize = buffer.readUInt32LE(ptr + 20);
    const uncompressedSize = buffer.readUInt32LE(ptr + 32);
    const nameLength = buffer.readUInt16LE(ptr + 28);
    const extraLength = buffer.readUInt16LE(ptr + 30);
    const commentLength = buffer.readUInt16LE(ptr + 32);
    const externalAttrs = buffer.readUInt32LE(ptr + 38);
    const localHeaderOffset = buffer.readUInt32LE(ptr + 42);
    const rawName = buffer.subarray(ptr + 46, ptr + 46 + nameLength);
    const name = decodeName(rawName);
    ptr += 46 + nameLength + extraLength + commentLength;
    if (name === null) throw new ValidationException('ZIP entry name is not valid UTF-8/CP437.');
    entries.push(new ZipEntry({
      name, flags, method, crc, compressedSize, uncompressedSize,
      externalAttrs, localHeaderOffset,
    }));
  }
  return entries;
}

function decodeName(raw) {
  const utf8 = (raw && Buffer.isBuffer(raw)) ? null : null;
  // UTF-8 flag (bit 11) is not tracked per-entry here; Node decodes as UTF-8
  // and we additionally accept ASCII (CP437 ASCII range is identical).
  let text = raw.toString('utf8');
  if (/[^\x00-\x7f]/.test(text)) {
    // If the name is actually CP437 with high bytes this is approximate; the
    // PHP implementation also normalizes to UTF-8.
    return text;
  }
  return text;
}

function readEntryData(buffer, entry) {
  if (entry.isEncrypted) throw new ValidationException(`Encrypted ZIP entry: ${entry.name}`);
  if (entry.localHeaderOffset + 30 > buffer.length) throw new ValidationException('ZIP archive is malformed (local header out of bounds).');
  const sig = buffer.readUInt32LE(entry.localHeaderOffset);
  if (sig !== LFH_SIG) throw new ValidationException('ZIP archive is malformed (local header signature).');
  const nameLength = buffer.readUInt16LE(entry.localHeaderOffset + 26);
  const extraLength = buffer.readUInt16LE(entry.localHeaderOffset + 28);
  const dataStart = entry.localHeaderOffset + 30 + nameLength + extraLength;
  const raw = buffer.subarray(dataStart, dataStart + entry.compressedSize);
  if (raw.length !== entry.compressedSize) throw new ValidationException('ZIP archive is truncated.');
  if (entry.method === 0) return Buffer.from(raw);
  if (entry.method === 8) {
    try {
      return zlib.inflateRawSync(raw);
    } catch (e) {
      throw new ValidationException(`ZIP entry "${entry.name}" failed to decompress.`);
    }
  }
  throw new ValidationException(`Unsupported ZIP compression method ${entry.method} in entry "${entry.name}".`);
}

function validateEntryName(entry) {
  const name = entry.name;
  if (name === '' || name.includes('\0')) throw new ValidationException(`Unsafe ZIP entry name: ${JSON.stringify(name.slice(0, 80))}`);
  if (name.startsWith('/') || /^[a-zA-Z]:/.test(name) || name.includes('\\') || name.startsWith('//')) {
    throw new ValidationException(`Unsafe ZIP entry path (absolute/backslash): ${name.slice(0, 80)}`);
  }
  for (const segment of name.split('/')) {
    if (segment === '..') throw new ValidationException(`Unsafe ZIP entry path (traversal): ${name.slice(0, 80)}`);
    if (/^(CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])(\..*)?$/i.test(segment)) {
      throw new ValidationException(`Unsafe ZIP entry path (device name): ${name.slice(0, 80)}`);
    }
  }
}

/* ------------------------------- ZIP writing ------------------------------ */

function dosDateTime(ms) {
  const d = new Date(ms);
  const time = ((d.getHours() & 0x1f) << 11) | ((d.getMinutes() & 0x3f) << 5) | ((Math.floor(d.getSeconds() / 2)) & 0x1f);
  const date = (((d.getFullYear() - 1980) & 0x7f) << 9) | (((d.getMonth() + 1) & 0xf) << 5) | (d.getDate() & 0x1f);
  return { time, date };
}

function buildZip(parts, level) {
  // parts: [{name, isDir, data(Buffer|null), mtimeMs}]
  const chunks = [];
  const central = [];
  let offset = 0;
  for (const part of parts) {
    const nameBytes = Buffer.from(part.name, 'utf8');
    let data = part.isDir ? Buffer.alloc(0) : (part.data ?? Buffer.alloc(0));
    let method = 0;
    let crc = 0;
    let stored = data;
    if (!part.isDir) {
      crc = crc32(data);
      if (level > 0 && data.length > 0) {
        const deflated = zlib.deflateRawSync(data, { level });
        if (deflated.length < data.length) { method = 8; stored = deflated; }
      }
    }
    const { time, date } = dosDateTime(part.mtimeMs ?? Date.now());
    const localHeader = Buffer.alloc(30);
    localHeader.writeUInt32LE(LFH_SIG, 0);
    localHeader.writeUInt16LE(20, 4);      // version needed to extract
    localHeader.writeUInt16LE(0x0800, 6);  // UTF-8 names flag
    localHeader.writeUInt16LE(method, 8);
    localHeader.writeUInt16LE(time, 10);
    localHeader.writeUInt16LE(date, 12);
    localHeader.writeUInt32LE(crc, 14);
    localHeader.writeUInt32LE(stored.length, 18);
    localHeader.writeUInt32LE(data.length, 22);
    localHeader.writeUInt16LE(nameBytes.length, 26);
    localHeader.writeUInt16LE(0, 28);      // extra length
    chunks.push(localHeader, nameBytes, stored);

    const externalAttrs = part.isDir ? ((S_IFDIR | 0o755) * 0x10000) : (0o100644 * 0x10000);
    const cd = Buffer.alloc(46);
    cd.writeUInt32LE(CDH_SIG, 0);
    cd.writeUInt16LE(0x0014, 4); // version made by (3.0 unix)
    cd.writeUInt16LE(0x0014, 6); // version needed
    cd.writeUInt16LE(0x0800, 8);
    cd.writeUInt16LE(method, 10);
    cd.writeUInt16LE(time, 12);
    cd.writeUInt16LE(date, 14);
    cd.writeUInt32LE(crc, 16);
    cd.writeUInt32LE(stored.length, 20);
    cd.writeUInt32LE(data.length, 24);
    cd.writeUInt16LE(nameBytes.length, 28);
    cd.writeUInt16LE(0, 30);
    cd.writeUInt16LE(0, 32);
    cd.writeUInt16LE(0, 34); // disk number
    cd.writeUInt16LE(0, 36); // internal attrs
    cd.writeUInt32LE(externalAttrs, 38);
    cd.writeUInt32LE(offset, 42);
    central.push(cd, nameBytes);
    offset += localHeader.length + nameBytes.length + stored.length;
  }
  const centralStart = offset;
  let centralSize = 0;
  for (const chunk of central) centralSize += chunk.length;
  const eocd = Buffer.alloc(22);
  eocd.writeUInt32LE(EOCD_SIG, 0);
  eocd.writeUInt16LE(parts.length, 8);
  eocd.writeUInt16LE(parts.length, 10);
  eocd.writeUInt32LE(centralSize, 12);
  eocd.writeUInt32LE(centralStart, 16);
  eocd.writeUInt16LE(0, 20);
  return Buffer.concat([...chunks, ...central, eocd]);
}

/* ------------------------------- ZipManager ------------------------------- */

export class ZipManager {
  constructor(config, guard, scanner) {
    this.config = config;
    this.guard = guard;
    this.scanner = scanner;
  }

  loadArchive(archiveRaw) {
    const resolved = this.guard.assertReadable(archiveRaw);
    let st;
    try { st = fs.lstatSync(resolved.absolute); } catch {
      throw new NotFoundException(`Archive not found: ${resolved.relative}`);
    }
    if (st.isDirectory()) throw new ValidationException(`Archive path is a directory: ${resolved.relative}`);
    if (!resolved.relative.toLowerCase().endsWith('.zip')) {
      throw new ValidationException('Archive must be a .zip file.');
    }
    let buffer;
    try { buffer = fs.readFileSync(resolved.absolute); } catch (e) {
      throw new ValidationException(`Archive could not be read: ${resolved.relative}`);
    }
    return { resolved, buffer, entries: readZipEntries(buffer) };
  }

  assertArchiveWritable(archiveRaw) {
    const resolved = this.guard.assertWritable(archiveRaw);
    if (!resolved.relative.toLowerCase().endsWith('.zip')) {
      throw new ValidationException('Archive must be a .zip file.');
    }
    return resolved;
  }

  list(args) {
    const { resolved, entries } = this.loadArchive(args.archive);
    const { page, limit } = args;
    const sorted = [...entries].sort((a, b) => a.name.localeCompare(b.name));
    const total = sorted.length;
    const pages = Math.max(1, Math.ceil(total / limit));
    const safePage = Math.min(Math.max(1, page), pages);
    const slice = sorted.slice((safePage - 1) * limit, safePage * limit);
    const items = slice.map((entry) => ({
      name: entry.name,
      size: entry.uncompressedSize,
      compressed_size: entry.compressedSize,
      method: entry.method === 0 ? 'store' : entry.method === 8 ? 'deflate' : String(entry.method),
      crc32: entry.crc.toString(16).padStart(8, '0'),
      is_directory: entry.isDirectory,
      is_symlink: entry.isSymlink,
      is_encrypted: entry.isEncrypted,
      unsafe_path: this.unsafePathReason(entry) !== null,
    }));
    return { archive: resolved.relative, items, total, returned: items.length, page: safePage, limit, has_more: safePage * limit < total };
  }

  unsafePathReason(entry) {
    const name = entry.name;
    if (name === '' || name.includes('\0')) return 'malformed';
    if (name.startsWith('/') || /^[a-zA-Z]:/.test(name) || name.includes('\\')) return 'absolute_or_backslash';
    for (const segment of name.split('/')) if (segment === '..') return 'traversal';
    return null;
  }

  inspect(args) {
    const { resolved, buffer, entries } = this.loadArchive(args.archive);
    let fileEntries = 0;
    let dirEntries = 0;
    let totalUncompressed = 0;
    let totalCompressed = 0;
    let unsafePaths = 0;
    let symlinks = 0;
    let encrypted = 0;
    const largest = [];
    for (const entry of entries) {
      if (entry.isDirectory) dirEntries++;
      else fileEntries++;
      totalUncompressed += entry.uncompressedSize;
      totalCompressed += entry.compressedSize;
      if (this.unsafePathReason(entry) !== null) unsafePaths++;
      if (entry.isSymlink) symlinks++;
      if (entry.isEncrypted) encrypted++;
      if (!entry.isDirectory) largest.push({ name: entry.name, size: entry.uncompressedSize });
    }
    largest.sort((a, b) => b.size - a.size);
    const ratio = totalCompressed === 0 ? (totalUncompressed === 0 ? 1 : Infinity) : totalUncompressed / totalCompressed;
    const limitsOk = entries.length <= this.config.get('archive.max_extract_entries')
      && totalUncompressed <= this.config.get('archive.max_extract_bytes');
    const ratioOk = ratio <= this.config.get('archive.max_compression_ratio');
    const overLimitFiles = entries.filter((e) => !e.isDirectory && e.uncompressedSize > this.config.get('archive.max_extract_file_bytes')).length;
    return {
      archive: resolved.relative,
      archive_bytes: buffer.length,
      entry_count: entries.length,
      file_entries: fileEntries,
      directory_entries: dirEntries,
      total_compressed_bytes: totalCompressed,
      total_uncompressed_bytes: totalUncompressed,
      compression_ratio: Number.isFinite(ratio) ? Math.round(ratio * 100) / 100 : null,
      largest_files: largest.slice(0, 10),
      unsafe_paths: unsafePaths,
      symlink_entries: symlinks,
      encrypted_entries: encrypted,
      entries_over_limit: overLimitFiles,
      fits_limits: limitsOk,
      ratio_within_limit: ratioOk,
      safe_to_extract: limitsOk && ratioOk && unsafePaths === 0 && symlinks === 0 && encrypted === 0 && overLimitFiles === 0,
    };
  }

  /** Collect workspace files/dirs under sources for archiving. */
  collectSources(sources, archiveRelative) {
    const parts = [];
    const seenNames = new Set();
    const maxEntries = this.config.get('archive.max_archive_entries');
    const addPart = (name, absolute, st) => {
      const normalized = name.replace(/\\/g, '/');
      if (seenNames.has(normalized)) throw new ConflictException(`Duplicate archive entry name: ${normalized}`);
      seenNames.add(normalized);
      if (parts.length >= maxEntries) throw new LimitException(`Archive would exceed archive.max_archive_entries (${maxEntries}).`);
      if (st.isDirectory()) parts.push({ name: normalized + '/', isDir: true, data: null, mtimeMs: st.mtimeMs });
      else parts.push({ name: normalized, isDir: false, data: fs.readFileSync(absolute), mtimeMs: st.mtimeMs });
    };
    const walk = (absolute, relative, st) => {
      if (relative !== '' && (this.guard.isDeniedPath(relative) || this.guard.isProtectedPath(absolute))) return;
      if (this.scanner.isExcludedName(path.posix.basename(relative), st.isDirectory())) return;
      addPart(relative, absolute, st);
      if (st.isDirectory()) {
        let entries;
        try { entries = fs.readdirSync(absolute, { withFileTypes: true }); } catch { return; }
        for (const entry of entries) {
          if (entry.isSymbolicLink()) continue;
          const childAbs = path.join(absolute, entry.name);
          const childRel = relative === '' ? entry.name : `${relative}/${entry.name}`;
          let childSt;
          try { childSt = entry.isDirectory() ? fs.statSync(childAbs) : fs.lstatSync(childAbs); } catch { continue; }
          walk(childAbs, childRel, childSt);
        }
      }
    };
    for (const source of sources) {
      const resolved = this.guard.assertReadable(source);
      let st;
      try { st = fs.lstatSync(resolved.absolute); } catch {
        throw new NotFoundException(`Source not found: ${resolved.relative}`);
      }
      if (st.isSymbolicLink()) continue;
      if (resolved.relative === '.') throw new ValidationException('The workspace root cannot be archived as a source.');
      const archiveAbs = path.resolve(resolved.absolute);
      // Reject including the archive itself.
      if (path.basename(resolved.relative).toLowerCase().endsWith('.zip')) {
        const archiveTarget = this.lastArchiveAbsolute;
        if (archiveTarget && archiveTarget === archiveAbs) continue;
      }
      walk(resolved.absolute, resolved.relative, st);
    }
    if (parts.length === 0) throw new ValidationException('No files were selected for the archive (sources were empty, excluded, symlinks, or denied).');
    return parts;
  }

  create(args) {
    const resolved = this.assertArchiveWritable(args.archive);
    this.lastArchiveAbsolute = resolved.absolute;
    if (fs.existsSync(resolved.absolute) && !args.overwrite) {
      throw new ConflictException(`Archive already exists: ${resolved.relative}. Set overwrite=true to replace it.`);
    }
    const parts = this.collectSources(args.sources, resolved.relative);
    const level = args.compression_level ?? this.config.get('archive.compression_level');
    const archive = buildZip(parts, level);
    if (archive.length > this.config.get('archive.max_archive_bytes')) {
      throw new LimitException(`Archive exceeds archive.max_archive_bytes (${this.config.get('archive.max_archive_bytes')}).`);
    }
    ensureParentDir(resolved.absolute);
    atomicWrite(resolved.absolute, archive);
    const filesAdded = parts.filter((p) => !p.isDir).length;
    const dirsAdded = parts.length - filesAdded;
    return {
      archive: resolved.relative,
      files_added: filesAdded,
      directories_added: dirsAdded,
      entries_added: parts.length,
      bytes_written: archive.length,
      entries_overwritten: fs.existsSync(resolved.absolute) && args.overwrite ? parts.length : 0,
    };
  }

  add(args) {
    const resolved = this.assertArchiveWritable(args.archive);
    this.lastArchiveAbsolute = resolved.absolute;
    let existing;
    try {
      existing = fs.readFileSync(resolved.absolute);
    } catch {
      throw new NotFoundException(`Archive not found: ${resolved.relative}`);
    }
    const existingEntries = readZipEntries(existing);
    const newParts = this.collectSources(args.sources, resolved.relative);
    const level = args.compression_level ?? this.config.get('archive.compression_level');
    // Stage: read existing entries and rebuild the archive with additions.
    const keep = [];
    const keptNames = new Set();
    for (const entry of existingEntries) {
      const replaced = newParts.some((p) => (p.isDir ? p.name + '/' : p.name) === entry.name);
      if (replaced && !args.overwrite) {
        throw new ConflictException(`Archive already contains entry: ${entry.name}. Set overwrite=true to replace it.`);
      }
      if (replaced && args.overwrite) { keptNames.add(entry.name); continue; }
      if (keptNames.has(entry.name)) continue; // dedupe defensively
      keptNames.add(entry.name);
      keep.push({
        name: entry.name,
        isDir: entry.isDirectory,
        data: entry.isDirectory ? null : readEntryData(existing, entry),
        mtimeMs: Date.now(),
      });
    }
    const merged = [...keep];
    for (const part of newParts) {
      const name = part.isDir ? part.name + '/' : part.name;
      if (merged.some((p) => p.name === name)) continue;
      merged.push({ name, isDir: part.isDir, data: part.data, mtimeMs: part.mtimeMs });
    }
    if (merged.length > this.config.get('archive.max_archive_entries')) {
      throw new LimitException(`Archive would exceed archive.max_archive_entries.`);
    }
    const archive = buildZip(merged, level);
    if (archive.length > this.config.get('archive.max_archive_bytes')) {
      throw new LimitException(`Archive exceeds archive.max_archive_bytes.`);
    }
    const tmp = `${resolved.absolute}.tmp-${process.pid}`;
    try {
      fs.writeFileSync(tmp, archive);
      fs.renameSync(tmp, resolved.absolute);
    } finally {
      try { fs.unlinkSync(tmp); } catch { /* ok */ }
    }
    const added = merged.length - keep.length;
    return {
      archive: resolved.relative,
      files_added: merged.filter((p) => !p.isDir).length - keep.filter((p) => !p.isDir).length,
      entries_added: Math.max(0, added),
      bytes_written: archive.length,
      entries_replaced: args.overwrite ? newParts.length : 0,
    };
  }

  extract(args) {
    const { resolved, buffer, entries } = this.loadArchive(args.archive);
    const destRaw = args.destination ?? '.';
    const dest = this.guard.assertWritable(destRaw, { allowRoot: true });
    let destSt;
    try { destSt = fs.statSync(dest.absolute); } catch {
      if (args.create_dirs === false) throw new NotFoundException(`Destination directory does not exist: ${dest.relative}`);
      fs.mkdirSync(dest.absolute, { recursive: true });
      destSt = fs.statSync(dest.absolute);
    }
    if (!destSt.isDirectory()) throw new ValidationException(`Destination is not a directory: ${dest.relative}`);

    const maxEntries = this.config.get('archive.max_extract_entries');
    const maxFileBytes = this.config.get('archive.max_extract_file_bytes');
    const maxTotalBytes = this.config.get('archive.max_extract_bytes');
    const maxRatio = this.config.get('archive.max_compression_ratio');
    const ratioMin = this.config.get('archive.ratio_check_min_bytes');
    const deadline = this.config.get('limits.max_execution_seconds') > 0
      ? Date.now() + this.config.get('limits.max_execution_seconds') * 1000
      : null;

    if (entries.length > maxEntries) {
      throw new LimitException(`Archive has ${entries.length} entries, exceeding archive.max_extract_entries (${maxEntries}).`);
    }

    // Validate EVERY entry before extracting anything (even selective).
    let totalUncompressed = 0;
    for (const entry of entries) {
      const reason = this.unsafePathReason(entry);
      if (reason !== null) throw new SecurityException(`Unsafe ZIP entry (${reason}): ${entry.name.slice(0, 80)}`);
      if (entry.isSymlink) throw new SecurityException(`ZIP contains a symlink entry: ${entry.name.slice(0, 80)}`);
      if (entry.isEncrypted) throw new ValidationException(`ZIP contains an encrypted entry: ${entry.name.slice(0, 80)}`);
      if (!entry.isDirectory) {
        if (entry.uncompressedSize > maxFileBytes) {
          throw new LimitException(`ZIP entry "${entry.name.slice(0, 80)}" exceeds archive.max_extract_file_bytes.`);
        }
        if (entry.compressedSize > 0 && entry.uncompressedSize >= ratioMin && entry.compressionRatio > maxRatio) {
          throw new LimitException(`ZIP entry "${entry.name.slice(0, 80)}" exceeds archive.max_compression_ratio (${maxRatio}).`);
        }
        totalUncompressed += entry.uncompressedSize;
        if (totalUncompressed > maxTotalBytes) {
          throw new LimitException(`ZIP total uncompressed size exceeds archive.max_extract_bytes (${maxTotalBytes}).`);
        }
      }
    }

    const selected = args.entries && args.entries.length > 0
      ? entries.filter((entry) => args.entries.some((wanted) => entry.name === wanted || entry.name.startsWith(wanted.endsWith('/') ? wanted : wanted + '/') || (wanted.endsWith('/') && entry.name.startsWith(wanted))))
      : entries;
    if (args.entries && args.entries.length > 0 && selected.length === 0) {
      throw new NotFoundException('None of the requested entries exist in the archive.');
    }

    const overwrite = args.overwrite === true;
    const createdFiles = [];
    const createdDirs = [];
    let filesExtracted = 0;
    let dirsCreated = 0;
    let bytesWritten = 0;
    let entriesOverwritten = 0;
    const skipped = [];

    const rollback = () => {
      for (const file of createdFiles) { try { fs.unlinkSync(file); } catch { /* ok */ } }
      for (const dir of createdDirs.slice().reverse()) {
        try { if (fs.readdirSync(dir).length === 0) fs.rmdirSync(dir); } catch { /* ok */ }
      }
    };

    try {
      for (const entry of selected) {
        if (deadline !== null && Date.now() > deadline) {
          throw new LimitException(`ZIP extraction exceeded limits.max_execution_seconds.`);
        }
        const targetAbs = path.resolve(dest.absolute, entry.name);
        if (targetAbs !== dest.absolute && !targetAbs.startsWith(dest.absolute + path.sep)) {
          throw new SecurityException(`ZIP entry escapes the destination: ${entry.name.slice(0, 80)}`);
        }
        if (entry.isDirectory) {
          if (!fs.existsSync(targetAbs)) {
            fs.mkdirSync(targetAbs, { recursive: true });
            createdDirs.push(targetAbs);
            dirsCreated++;
          }
          continue;
        }
        ensureParentDir(targetAbs);
        if (fs.existsSync(targetAbs)) {
          if (!overwrite) { skipped.push(entry.name); continue; }
          entriesOverwritten++;
        }
        const data = readEntryData(buffer, entry);
        if (data.length > maxFileBytes) throw new LimitException(`ZIP entry "${entry.name.slice(0, 80)}" exceeded its declared size.`);
        bytesWritten += data.length;
        if (bytesWritten > maxTotalBytes) throw new LimitException('ZIP extraction exceeded archive.max_extract_bytes.');
        const flag = process.platform === 'win32' ? 'w' : 'wx';
        let handle;
        try {
          handle = fs.openSync(targetAbs, overwrite ? 'w' : flag);
        } catch (e) {
          if (e.code === 'EEXIST') { skipped.push(entry.name); continue; }
          throw e;
        }
        try { fs.writeSync(handle, data); } finally { fs.closeSync(handle); }
        createdFiles.push(targetAbs);
        filesExtracted++;
      }
    } catch (err) {
      rollback();
      throw err;
    }

    // Count directories that were newly created implicitly.
    return {
      archive: resolved.relative,
      destination: dest.relative === '.' ? '.' : dest.relative,
      files_extracted: filesExtracted,
      directories_created: dirsCreated,
      entries_extracted: filesExtracted + dirsCreated,
      bytes_written: bytesWritten,
      entries_overwritten: entriesOverwritten,
      skipped_entries: skipped.length,
      skipped: skipped.slice(0, 20),
    };
  }

  deleteArchive(args) {
    const resolved = this.guard.assertWritable(args.archive);
    let st;
    try { st = fs.lstatSync(resolved.absolute); } catch {
      throw new NotFoundException(`Archive not found: ${resolved.relative}`);
    }
    if (!st.isFile()) throw new ValidationException(`Archive path is not a file: ${resolved.relative}`);
    if (!resolved.relative.toLowerCase().endsWith('.zip')) {
      throw new ValidationException('delete_archive only removes .zip archives.');
    }
    fs.unlinkSync(resolved.absolute);
    return { archive: resolved.relative, deleted: true };
  }
}

function ensureParentDir(absolute) {
  const parent = path.dirname(absolute);
  if (!fs.existsSync(parent)) fs.mkdirSync(parent, { recursive: true });
}

function atomicWrite(absolute, buffer) {
  const tmp = path.join(path.dirname(absolute), `.${path.basename(absolute)}.tmp-${process.pid}`);
  fs.writeFileSync(tmp, buffer);
  try { fs.renameSync(tmp, absolute); } finally { try { fs.unlinkSync(tmp); } catch { /* ok */ } }
}
