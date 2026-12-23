/** Suite: filesystem tools via direct service calls. */
import fs from 'node:fs';
import path from 'node:path';
import { Assert, createTestEnvironment } from '../run.js';

export function register(suite) {
  suite('filesystem', (test) => {
    test('create_file, read_file round-trip', () => {
      const env = createTestEnvironment();
      const created = env.services.writer.createFile({ path: 'docs/example.txt', content: 'alpha\nbeta\ngamma\n' });
      Assert.ok(created.created);
      const read = env.services.reader.readFile({ path: 'docs/example.txt' });
      Assert.equal(read.content, 'alpha\nbeta\ngamma\n');
      Assert.equal(read.lines, 3);
      Assert.equal(read.sha256, created.sha256);
    });

    test('create_file refuses overwrite without flag', () => {
      const env = createTestEnvironment();
      env.services.writer.createFile({ path: 'a.txt', content: 'one' });
      Assert.throws(() => env.services.writer.createFile({ path: 'a.txt', content: 'two' }), 'already exists');
      const result = env.services.writer.createFile({ path: 'a.txt', content: 'two', overwrite: true });
      Assert.ok(result.already_existed);
    });

    test('read_file refuses binary content', () => {
      const env = createTestEnvironment();
      fs.writeFileSync(env.workspacePath('blob.bin'), Buffer.from([0x50, 0x4b, 0x00, 0x01, 0x02]));
      Assert.throws(() => env.services.reader.readFile({ path: 'blob.bin' }), 'binary');
    });

    test('read_file_lines returns inclusive ranges', () => {
      const env = createTestEnvironment();
      env.services.writer.createFile({ path: 'lines.txt', content: 'one\ntwo\nthree\nfour\n' });
      const result = env.services.reader.readFileLines({ path: 'lines.txt', start_line: 2, end_line: 3 });
      Assert.deepEqual(result.lines.map((l) => l.text), ['two', 'three']);
      Assert.equal(result.total_lines, 4);
    });

    test('read_file_chunk respects UTF-8 boundaries', () => {
      const env = createTestEnvironment();
      env.services.writer.createFile({ path: 'utf.txt', content: 'héllo wörld' });
      const first = env.services.reader.readFileChunk({ path: 'utf.txt', offset_bytes: 0, length_bytes: 2 });
      Assert.equal(first.content, 'hé');
      Assert.equal(first.eof, false);
      const last = env.services.reader.readFileChunk({ path: 'utf.txt', offset_bytes: first.next_offset });
      Assert.equal(last.eof, true);
    });

    test('write_file with expected_sha256 concurrency guard', () => {
      const env = createTestEnvironment();
      const created = env.services.writer.createFile({ path: 'g.txt', content: 'v1' });
      Assert.throws(() => env.services.writer.writeFile({
        path: 'g.txt', content: 'v2', expected_sha256: 'deadbeef'.repeat(8),
      }), 'mismatch');
      const ok = env.services.writer.writeFile({ path: 'g.txt', content: 'v2', expected_sha256: created.sha256 });
      Assert.ok(ok);
    });

    test('replace_in_file literal and regex modes', () => {
      const env = createTestEnvironment();
      env.services.writer.createFile({ path: 'r.txt', content: 'foo bar foo' });
      const literal = env.services.writer.replaceInFile({ path: 'r.txt', search: 'foo', replace: 'baz' });
      Assert.equal(literal.replacements, 1);
      const all = env.services.writer.replaceInFile({ path: 'r.txt', search: 'bar', replace: '$1x', use_regex: true });
      Assert.ok(all);
      Assert.throws(() => env.services.writer.replaceInFile({ path: 'r.txt', search: 'missing-text', replace: 'y' }), 'not found');
    });

    test('replace_lines and insert_content preserve line endings', () => {
      const env = createTestEnvironment();
      env.services.writer.createFile({ path: 'crlf.txt', content: 'a\r\nb\r\nc\r\n' });
      env.services.writer.replaceLines({ path: 'crlf.txt', start_line: 2, end_line: 2, content: 'B1\nB2' });
      const text = fs.readFileSync(env.workspacePath('crlf.txt'), 'utf8');
      Assert.ok(text.includes('B1\r\nB2'));
      env.services.writer.insertContent({ path: 'crlf.txt', line: 1, content: 'start' });
      const after = fs.readFileSync(env.workspacePath('crlf.txt'), 'utf8');
      Assert.ok(after.startsWith('start\r\n'));
    });

    test('append_file creates or extends', () => {
      const env = createTestEnvironment();
      env.services.writer.appendFile({ path: 'new.log', content: 'line1\n' });
      env.services.writer.appendFile({ path: 'new.log', content: 'line2\n' });
      Assert.equal(fs.readFileSync(env.workspacePath('new.log'), 'utf8'), 'line1\nline2\n');
    });

    test('list_directory paginates and excludes', () => {
      const env = createTestEnvironment();
      env.writeFile('z1.txt', 'a');
      env.writeFile('z2.txt', 'b');
      env.writeFile('skip.log', 'c');
      fs.mkdirSync(env.workspacePath('node_modules'));
      const result = env.services.dirs.listDirectory({ path: '.', page: 1, limit: 1 }, matchAll());
      Assert.equal(result.total, 2);
      Assert.equal(result.items[0].name, 'z1.txt');
      Assert.equal(result.has_more, true);
      Assert.throws(() => env.services.dirs.listDirectory({ path: 'node_modules', page: 1, limit: 10 }, matchAll()), 'excluded');
      function matchAll() { return { match: () => true, keepAncestor: () => true }; }
    });

    test('get_directory_tree structure and depth', () => {
      const env = createTestEnvironment();
      env.writeFile('a/b/c.txt', 'x');
      const tree = env.services.dirs.tree({ path: '.', max_depth: 5 }, matchAll());
      const aNode = tree.root.children.find((n) => n.name === 'a');
      Assert.ok(aNode);
      const bNode = aNode.children.find((n) => n.name === 'b');
      Assert.ok(bNode.children.some((n) => n.name === 'c.txt'));
      function matchAll() { return { match: () => true, keepAncestor: () => true }; }
    });

    test('get_directory_stats counts files, bytes, extensions', () => {
      const env = createTestEnvironment();
      env.writeFile('one.txt', '12345');
      env.writeFile('two.md', '12345');
      const stats = env.services.dirs.stats({ path: '.', max_depth: 5 });
      Assert.equal(stats.files, 2);
      Assert.equal(stats.total_bytes, 10);
      Assert.ok(stats.by_extension['.txt'] === 1 && stats.by_extension['.md'] === 1);
    });

    test('find_files by extension and name pattern', () => {
      const env = createTestEnvironment();
      env.writeFile('x/a.js', 'x');
      env.writeFile('x/b.ts', 'x');
      const found = env.services.dirs.findFiles({ path: '.', extensions: ['js'], max_depth: 5, page: 1, limit: 10 }, matchAll());
      Assert.equal(found.total, 1);
      Assert.equal(found.items[0].name, 'a.js');
      function matchAll() { return { match: () => true, keepAncestor: () => true }; }
    });

    test('search_text finds literal matches with snippets', () => {
      const env = createTestEnvironment();
      env.writeFile('hay.txt', 'first line\nneedle here\nthird\n');
      const result = env.services.searcher.search({
        query: 'needle', paths: ['.'], max_depth: 5,
        filters: { match: () => true, keepAncestor: () => true },
      }, { regex: false });
      Assert.equal(result.total, 1);
      Assert.equal(result.matches[0].line, 2);
      Assert.ok(result.matches[0].column >= 1);
    });

    test('search_regex works line-by-line', () => {
      const env = createTestEnvironment();
      env.writeFile('re.txt', 'code: 42\nnothing\nmore code: 7\n');
      const result = env.services.searcher.search({
        query: 'code: \\d+', paths: ['.'], max_depth: 5,
        filters: { match: () => true, keepAncestor: () => true },
      }, { regex: true });
      Assert.equal(result.total, 2);
    });

    test('rename/move/copy with overwrite rules', () => {
      const env = createTestEnvironment();
      env.writeFile('src.txt', 'content');
      env.services.files.rename({ path: 'src.txt', new_path: 'dst.txt' });
      Assert.ok(!fs.existsSync(env.workspacePath('src.txt')));
      Assert.ok(fs.existsSync(env.workspacePath('dst.txt')));
      env.services.files.copy({ source: 'dst.txt', destination: 'copy.txt' });
      Assert.equal(fs.readFileSync(env.workspacePath('copy.txt'), 'utf8'), 'content');
      Assert.throws(() => env.services.files.copy({ source: 'dst.txt', destination: 'copy.txt' }), 'already exists');
    });

    test('copy_path refuses trees containing denied paths', () => {
      const env = createTestEnvironment();
      fs.mkdirSync(env.workspacePath('project'), { recursive: true });
      fs.writeFileSync(env.workspacePath('project/a.txt'), 'ok');
      fs.writeFileSync(env.workspacePath('project/.env'), 'SECRET=1');
      Assert.throws(() => env.services.files.copy({ source: 'project', destination: 'backup' }), 'denied');
    });

    test('delete_file and delete_directory rules', () => {
      const env = createTestEnvironment();
      env.writeFile('gone.txt', 'x');
      const deleted = env.services.files.deleteFile({ path: 'gone.txt' });
      Assert.ok(deleted.deleted);
      fs.mkdirSync(env.workspacePath('tree/sub'), { recursive: true });
      env.writeFile('tree/sub/f.txt', 'x');
      Assert.throws(() => env.services.dirs.deleteDirectory({ path: 'tree' }, true), 'not empty');
      const recursive = env.services.dirs.deleteDirectory({ path: 'tree', recursive: true }, true);
      Assert.ok(recursive.deleted);
      Assert.ok(!fs.existsSync(env.workspacePath('tree')));
    });

    test('set_permissions validates octal and applies', () => {
      const env = createTestEnvironment();
      env.writeFile('perm.txt', 'x');
      const result = env.services.files.setPermissions({ path: 'perm.txt', mode: '0600' });
      Assert.ok(result.changed === 1);
      Assert.throws(() => env.services.files.setPermissions({ path: 'perm.txt', mode: '4755' }), 'Special bits');
    });

    test('unknown tool arguments are rejected', () => {
      const env = createTestEnvironment();
      Assert.throws(() => env.services.reader.readFile({ path: 'x', bogus: true }), 'Unknown argument');
    });

    test('read_file on missing file reports clean error', () => {
      const env = createTestEnvironment();
      Assert.throws(() => env.services.reader.readFile({ path: 'missing.txt' }), 'File not found');
    });
  });
}
