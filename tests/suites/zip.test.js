/** Suite: ZIP manager safety (create/list/inspect/extract + defenses). */
import fs from 'node:fs';
import path from 'node:path';
import crypto from 'node:crypto';
import { Assert, createTestEnvironment } from '../run.js';

export function register(suite) {
  suite('zip', (test) => {
    test('zip create, list, inspect round-trip', () => {
      const env = createTestEnvironment();
      env.writeFile('docs/a.txt', 'AAA');
      env.writeFile('docs/sub/b.txt', 'BBB');
      const created = env.services.zip.create({
        archive: 'arch.zip', sources: ['docs'], overwrite: false,
      });
      Assert.ok(created.files_added >= 2);
      Assert.ok(fs.existsSync(env.workspacePath('arch.zip')));
      const listing = env.services.zip.list({ archive: 'arch.zip', page: 1, limit: 50 });
      Assert.ok(listing.total >= 3); // dir entry + 2 files
      const inspect = env.services.zip.inspect({ archive: 'arch.zip' });
      Assert.equal(inspect.unsafe_paths, 0);
      Assert.equal(inspect.encrypted_entries, 0);
      Assert.equal(inspect.symlink_entries, 0);
      Assert.equal(inspect.safe_to_extract, true);
    });

    test('zip create refuses overwrite without flag', () => {
      const env = createTestEnvironment();
      env.writeFile('x.txt', 'x');
      env.services.zip.create({ archive: 'a.zip', sources: ['x.txt'] });
      Assert.throws(() => env.services.zip.create({ archive: 'a.zip', sources: ['x.txt'] }), 'already exists');
    });

    test('zip add appends entries', () => {
      const env = createTestEnvironment();
      env.writeFile('one.txt', '1');
      env.writeFile('two.txt', '2');
      env.services.zip.create({ archive: 'a.zip', sources: ['one.txt'] });
      const added = env.services.zip.add({ archive: 'a.zip', sources: ['two.txt'] });
      Assert.equal(added.entries_added, 1);
      const listing = env.services.zip.list({ archive: 'a.zip', page: 1, limit: 50 });
      Assert.equal(listing.total, 2);
    });

    test('zip_extract restores files', () => {
      const env = createTestEnvironment();
      env.writeFile('deep/nested/leaf.txt', 'leaf-data');
      env.services.zip.create({ archive: 'a.zip', sources: ['deep'] });
      fs.rmSync(env.workspacePath('deep'), { recursive: true });
      const result = env.services.zip.extract({ archive: 'a.zip', destination: '.', overwrite: false });
      Assert.equal(result.files_extracted, 1);
      Assert.equal(fs.readFileSync(env.workspacePath('deep/nested/leaf.txt'), 'utf8'), 'leaf-data');
    });

    test('zip_extract never overwrites without overwrite=true', () => {
      const env = createTestEnvironment();
      env.writeFile('in.txt', 'old');
      env.services.zip.create({ archive: 'a.zip', sources: ['in.txt'] });
      const result = env.services.zip.extract({ archive: 'a.zip', destination: '.', overwrite: false });
      Assert.equal(result.skipped_entries, 1);
      Assert.equal(fs.readFileSync(env.workspacePath('in.txt'), 'utf8'), 'old');
      const forced = env.services.zip.extract({ archive: 'a.zip', destination: '.', overwrite: true });
      Assert.equal(forced.files_extracted, 1);
      Assert.equal(fs.readFileSync(env.workspacePath('in.txt'), 'utf8'), 'old'); // same content from archive
    });

    test('zip slip entries are rejected', () => {
      const env = createTestEnvironment();
      const evil = buildZip([{ name: '../evil.txt', isDir: false, data: Buffer.from('bad') }]);
      fs.writeFileSync(env.workspacePath('evil.zip'), evil);
      Assert.throws(() => env.services.zip.extract({ archive: 'evil.zip', destination: '.' }), 'Unsafe ZIP entry');
    });

    test('absolute and backslash entry names are rejected', () => {
      const env = createTestEnvironment();
      fs.writeFileSync(env.workspacePath('abs.zip'), buildZip([{ name: '/etc/abs.txt', isDir: false, data: Buffer.from('x') }]));
      Assert.throws(() => env.services.zip.extract({ archive: 'abs.zip', destination: '.' }), 'Unsafe ZIP entry');
      fs.writeFileSync(env.workspacePath('bs.zip'), buildZip([{ name: 'a\\b.txt', isDir: false, data: Buffer.from('x') }]));
      Assert.throws(() => env.services.zip.extract({ archive: 'bs.zip', destination: '.' }), 'Unsafe ZIP entry');
    });

    test('symlink entries are rejected', () => {
      const env = createTestEnvironment();
      const payload = Buffer.from('/etc/passwd');
      const zip = buildZip([
        { name: 'link', isDir: false, data: payload, externalAttrs: (0o120777 * 0x10000) },
      ]);
      fs.writeFileSync(env.workspacePath('sl.zip'), zip);
      Assert.throws(() => env.services.zip.extract({ archive: 'sl.zip', destination: '.' }), 'symlink');
    });

    test('encrypted entries are rejected', () => {
      const env = createTestEnvironment();
      const zip = buildZip([{ name: 'secret.txt', isDir: false, data: Buffer.from('x'), flags: 0x1 }]);
      fs.writeFileSync(env.workspacePath('enc.zip'), zip);
      Assert.throws(() => env.services.zip.extract({ archive: 'enc.zip', destination: '.' }), 'encrypted');
    });

    test('zip bomb ratio is rejected', () => {
      const env = createTestEnvironment();
      const env2 = createTestEnvironment({
        config: { archive: { max_compression_ratio: 2, ratio_check_min_bytes: 0 } },
      });
      const big = Buffer.alloc(100000, 0x41); // compresses ~1000:1
      env2.services.writer.createFile({ path: 'big.txt', content: big.toString('latin1') });
      // Save with default limits? No: create uses env2's ratio config only at extract; create is fine.
      env2.services.zip.create({ archive: 'bomb.zip', sources: ['big.txt'] });
      Assert.throws(() => env2.services.zip.extract({ archive: 'bomb.zip', destination: '.' }), 'ratio');
    });

    test('delete_archive removes only .zip files', () => {
      const env = createTestEnvironment();
      env.writeFile('a.txt', 'x');
      env.services.zip.create({ archive: 'a.zip', sources: ['a.txt'] });
      const result = env.services.zip.deleteArchive({ archive: 'a.zip' });
      Assert.ok(result.deleted);
      Assert.throws(() => env.services.zip.deleteArchive({ archive: 'a.txt' }), '.zip');
    });

    test('excluded directories are skipped when archiving', () => {
      const env = createTestEnvironment();
      fs.mkdirSync(env.workspacePath('proj/node_modules/pkg'), { recursive: true });
      env.writeFile('proj/index.js', 'x');
      env.writeFile('proj/node_modules/pkg/index.js', 'y');
      const created = env.services.zip.create({ archive: 'proj.zip', sources: ['proj'] });
      Assert.equal(created.files_added, 1);
    });
  });
}

/* Minimal ZIP builder for adversarial fixtures (store method). */
const CRC_TABLE = (() => {
  const table = new Int32Array(256);
  for (let n = 0; n < 256; n++) {
    let c = n;
    for (let k = 0; k < 8; k++) c = (c & 1) ? (0xEDB88320 ^ (c >>> 1)) : (c >>> 1);
    table[n] = c;
  }
  return table;
})();
function crc32(buf) {
  let crc = -1;
  for (let i = 0; i < buf.length; i++) crc = (crc >>> 8) ^ CRC_TABLE[(crc ^ buf[i]) & 0xFF];
  return (crc ^ -1) >>> 0;
}

function buildZip(parts) {
  const chunks = [];
  const central = [];
  let offset = 0;
  for (const part of parts) {
    const nameBytes = Buffer.from(part.name, 'utf8');
    const data = part.isDir ? Buffer.alloc(0) : part.data;
    const crc = crc32(data);
    const lfh = Buffer.alloc(30);
    lfh.writeUInt32LE(0x04034b50, 0);
    lfh.writeUInt16LE(0, 4);
    lfh.writeUInt16LE(part.flags ?? 0, 6);
    lfh.writeUInt16LE(0, 8); // method store
    lfh.writeUInt32LE(crc, 12);
    lfh.writeUInt32LE(data.length, 14);
    lfh.writeUInt32LE(data.length, 18);
    lfh.writeUInt16LE(nameBytes.length, 22);
    lfh.writeUInt16LE(0, 24);
    chunks.push(lfh, nameBytes, data);
    const cd = Buffer.alloc(46);
    cd.writeUInt32LE(0x02014b50, 0);
    cd.writeUInt16LE(20, 4);
    cd.writeUInt16LE(20, 6);
    cd.writeUInt16LE(0, 8);
    cd.writeUInt16LE(0, 10);
    cd.writeUInt32LE(crc, 16);
    cd.writeUInt32LE(data.length, 20);
    cd.writeUInt32LE(data.length, 24);
    cd.writeUInt16LE(nameBytes.length, 28);
    cd.writeUInt32LE(part.externalAttrs ?? (0o100644 * 0x10000), 38);
    cd.writeUInt32LE(offset, 42);
    central.push(cd, nameBytes);
    offset += 30 + nameBytes.length + data.length;
  }
  const centralStart = offset;
  let centralSize = 0;
  for (const c of central) centralSize += c.length;
  const eocd = Buffer.alloc(22);
  eocd.writeUInt32LE(0x06054b50, 0);
  eocd.writeUInt16LE(parts.length, 8);
  eocd.writeUInt16LE(parts.length, 10);
  eocd.writeUInt32LE(centralSize, 12);
  eocd.writeUInt32LE(centralStart, 16);
  return Buffer.concat([...chunks, ...central, eocd]);
}
