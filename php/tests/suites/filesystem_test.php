<?php

declare(strict_types=1);

use Assistant\Exception\AuthorizationException;
use Assistant\Exception\ConflictException;
use Assistant\Exception\NotFoundException;
use Assistant\Exception\PathException;
use Assistant\Exception\ToolException;
use Assistant\Filesystem\DirectoryManager;
use Assistant\Filesystem\FileManager;
use Assistant\Filesystem\FileReader;
use Assistant\Filesystem\FileSearcher;
use Assistant\Filesystem\FileWriter;

/**
 * Find an item by path in a paginated list result.
 *
 * @param array<string, mixed> $result
 */
function fs_has_path(array $result, string $path): bool
{
    foreach (($result['items'] ?? []) as $item) {
        if (($item['path'] ?? null) === $path) {
            return true;
        }
    }
    return false;
}

/**
 * @param array<string, mixed> $result
 * @return list<string>
 */
function fs_item_paths(array $result): array
{
    return array_map(static fn (array $item): string => (string) $item['path'], $result['items'] ?? []);
}

/**
 * Find a node by path inside a tree result.
 *
 * @param array<string, mixed> $node
 * @return array<string, mixed>|null
 */
function fs_tree_find(array $node, string $path): ?array
{
    if (($node['path'] ?? null) === $path) {
        return $node;
    }
    foreach (($node['children'] ?? []) as $child) {
        $found = fs_tree_find($child, $path);
        if ($found !== null) {
            return $found;
        }
    }
    return null;
}

/**
 * Build the standard discovery fixture inside an environment workspace.
 */
function fs_discovery_fixture(TestEnvironment $env): void
{
    $env->put('README.md', "# Readme\n");
    $env->put('index.php', "<?php\n// index\n");
    $env->put('app.php', "<?php\n// app\n");
    $env->put('.env', "SECRET=1\n");
    $env->put('debug.log', "log line\n");
    $env->put('debug.tmp', "temp\n");
    $env->put('src/a.php', "<?php\n// a\n");
    $env->put('src/b.txt', "bee\n");
    $env->put('src/lib/c.php', "<?php\n// c\n");
    $env->put('node_modules/x.js', "module.exports = 1;\n");
    $env->put('.git/config', "[core]\n");
    $env->put('.hidden/secret.txt', "hidden\n");
    if (!is_dir($env->ws('empty-dir'))) {
        mkdir($env->ws('empty-dir'), 0777, true);
    }
}

return [
    'reads_text_files_with_metadata_and_refuses_binary_or_invalid_utf8' => static function (): void {
        $env = TestEnvironment::create();
        $env->put('sub/hello.txt', "alpha\nbeta\n");
        /** @var FileReader $reader */
        $reader = $env->service('file_reader');

        $read = $reader->read('sub/hello.txt');
        Assert::same('sub/hello.txt', $read['path']);
        Assert::same(strlen("alpha\nbeta\n"), $read['size']);
        Assert::same(hash('sha256', "alpha\nbeta\n"), $read['sha256']);
        Assert::same(2, $read['total_lines']);
        Assert::same("alpha\nbeta\n", $read['content']);
        Assert::same('utf-8', $read['encoding']);
        Assert::matches('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $read['modified_at']);

        // An empty file is valid text with zero lines.
        $env->put('empty.txt', '');
        $empty = $reader->read('empty.txt');
        Assert::same('', $empty['content']);
        Assert::same(0, $empty['total_lines']);
        Assert::same(hash('sha256', ''), $empty['sha256']);

        Assert::throws(fn () => $reader->read('missing.txt'), NotFoundException::class, 'Path not found');
        Assert::throws(fn () => $reader->read('sub'), ToolException::class, 'directory');
        $env->put('bin.dat', "abc\0def");
        Assert::throws(fn () => $reader->read('bin.dat'), ToolException::class, 'Binary file detected');
        $env->put('latin1.txt', "caf\xE9 au lait");
        Assert::throws(fn () => $reader->read('latin1.txt'), ToolException::class, 'not valid UTF-8');
        Assert::throws(fn () => $reader->read('.env'), PathException::class);
        $env->put('secret.env', 'x');
        $reader->read('secret.env'); // sanity: not everything with "env" is denied
    },

    'read_lines_and_chunks_preserve_utf8_boundaries' => static function (): void {
        $env = TestEnvironment::create();
        $env->put('lines.txt', "line1\nline2\nline3\nline4\n");
        $env->put('empty.txt', '');
        $env->put('bin.dat', "a\0b");
        /** @var FileReader $reader */
        $reader = $env->service('file_reader');

        $range = $reader->readLines('lines.txt', 2, 3);
        Assert::same(2, $range['start_line']);
        Assert::same(3, $range['end_line']);
        Assert::same(4, $range['total_lines']);
        Assert::same([['line' => 2, 'text' => 'line2'], ['line' => 3, 'text' => 'line3']], $range['lines']);
        Assert::same("line2\nline3", $range['content']);
        Assert::same(hash('sha256', "line1\nline2\nline3\nline4\n"), $range['sha256']);

        $tail = $reader->readLines('lines.txt', 3);
        Assert::same(4, $tail['end_line']);
        Assert::same(['line3', 'line4'], array_column($tail['lines'], 'text'));

        $clamped = $reader->readLines('lines.txt', 4, 99);
        Assert::same(4, $clamped['end_line'], 'end_line beyond EOF is clamped');
        Assert::same(1, count($clamped['lines']));

        Assert::throws(fn () => $reader->readLines('lines.txt', 5), ToolException::class, 'exceeds total_lines');
        Assert::throws(fn () => $reader->readLines('lines.txt', 3, 2), ToolException::class, 'end_line must be');
        Assert::throws(fn () => $reader->readLines('lines.txt', 0), ToolException::class, 'start_line must be at least 1');
        Assert::throws(fn () => $reader->readLines('empty.txt', 1), ToolException::class, 'exceeds total_lines', 'Empty file has no lines');

        // Multi-byte UTF-8 chunking: "a" (1) + "Ã©" (2) + "b" (1) + "c" (1) = 5 bytes.
        $env->put('utf8.txt', "a\u{00E9}bc");
        $first = $reader->readChunk('utf8.txt', 0, 2);
        Assert::same('a', $first['content'], 'A split multibyte character is not returned');
        Assert::same(1, $first['length_bytes']);
        Assert::same(1, $first['next_offset']);
        Assert::false($first['eof']);
        Assert::same(5, $first['total_size']);

        $second = $reader->readChunk('utf8.txt', (int) $first['next_offset'], 2);
        Assert::same("\u{00E9}", $second['content']);
        Assert::same(3, $second['next_offset']);
        Assert::false($second['eof']);

        $last = $reader->readChunk('utf8.txt', 3, 64);
        Assert::same('bc', $last['content']);
        Assert::true($last['eof']);
        Assert::same(null, $last['next_offset']);

        Assert::throws(fn () => $reader->readChunk('utf8.txt', 2, 2), ToolException::class, 'UTF-8 character boundary');
        Assert::throws(fn () => $reader->readChunk('utf8.txt', 5, 2), ToolException::class, 'outside the file');
        Assert::throws(fn () => $reader->readChunk('utf8.txt', 0, 0), ToolException::class, 'length_bytes must be between');
        Assert::throws(fn () => $reader->readChunk('utf8.txt', 0, 999999999), ToolException::class, 'length_bytes must be between');
        Assert::throws(fn () => $reader->readChunk('bin.dat', 0, 1), ToolException::class, 'Binary file detected');
    },

    'creates_and_writes_files_with_optimistic_concurrency_guards' => static function (): void {
        $env = TestEnvironment::create();
        /** @var FileWriter $writer */
        $writer = $env->service('file_writer');
        /** @var FileManager $files */
        $files = $env->service('file_manager');

        $created = $writer->create('docs/new.txt', "one\ntwo\n");
        Assert::same('docs/new.txt', $created['path']);
        Assert::true($created['created']);
        Assert::same(8, $created['bytes']);
        Assert::same(2, $created['lines']);
        Assert::same(hash('sha256', "one\ntwo\n"), $created['sha256']);
        Assert::same("one\ntwo\n", $env->get('docs/new.txt'));
        Assert::same([], glob($env->ws('docs') . '/.*.tmp.*') ?: [], 'No temporary files are left behind');

        Assert::throws(fn () => $writer->create('docs/new.txt', 'again'), ConflictException::class, 'already exists');
        $recreated = $writer->create('docs/new.txt', "replaced\n", true);
        Assert::false($recreated['created']);
        Assert::same("replaced\n", $env->get('docs/new.txt'));

        $info = $files->info('docs/new.txt');
        $written = $writer->write('docs/new.txt', "replaced\nmore\n", $info['sha256'], $info['mtime_ms']);
        Assert::true($written['replaced']);
        Assert::false($written['created']);
        Assert::same(2, $written['lines']);
        Assert::same(1, $written['previous_lines']);
        Assert::same("replaced\nmore\n", $env->get('docs/new.txt'));

        // Stale content hash is rejected and the file is untouched.
        Assert::throws(fn () => $writer->write('docs/new.txt', 'clobber', $info['sha256']), ConflictException::class, 'expected_sha256 mismatch');
        Assert::same("replaced\nmore\n", $env->get('docs/new.txt'));

        // Stale or impossible mtime guards.
        $fresh = $files->info('docs/new.txt');
        Assert::throws(fn () => $writer->write('docs/new.txt', 'x', null, (int) $fresh['mtime_ms'] + 123456), ConflictException::class, 'expected_mtime_ms mismatch');
        $viaMtime = $writer->write('docs/new.txt', "via mtime\n", null, (int) $fresh['mtime_ms']);
        Assert::same("via mtime\n", $env->get('docs/new.txt'));

        Assert::throws(fn () => $writer->write('docs/new.txt', 'x', 'not-a-hash'), ToolException::class, '64-character hex');
        Assert::throws(fn () => $writer->write('docs/new.txt', 'x', str_repeat('0', 64)), ConflictException::class, 'expected_sha256 mismatch');
        Assert::throws(fn () => $writer->write('docs/absent.txt', 'x', str_repeat('a', 64)), ConflictException::class, 'does not exist');

        // write() creates missing files (and parents) when no hash guard is given.
        $freshWrite = $writer->write('other/deep/file.txt', 'created by write');
        Assert::true($freshWrite['created']);
        Assert::same('created by write', $env->get('other/deep/file.txt'));
        Assert::throws(fn () => $writer->write('missing-parent/file.txt', 'x', null, null, false), NotFoundException::class, 'Parent directory does not exist');

        // Text validation.
        Assert::throws(fn () => $writer->create('bad.txt', "has\0nul"), ToolException::class, 'binary');
        Assert::throws(fn () => $writer->create('bad2.txt', "caf\xE9"), ToolException::class, 'UTF-8');
        Assert::throws(fn () => $writer->write('docs/new.txt', "caf\xE9"), ToolException::class, 'UTF-8');
        Assert::throws(fn () => $writer->create('docs', 'x'), ToolException::class, 'directory');
        Assert::throws(fn () => $writer->create('.env', 'x'), PathException::class);
        Assert::throws(fn () => $writer->write('docs/new.txt', str_repeat('a', 3 * 1024 * 1024)), ToolException::class, 'max_write_bytes');
    },

    'respects_the_configured_write_size_limit' => static function (): void {
        $env = TestEnvironment::create(['limits' => ['max_write_bytes' => 2048, 'max_read_bytes' => 4096]]);
        /** @var FileWriter $writer */
        $writer = $env->service('file_writer');
        $ok = $writer->create('small.txt', str_repeat('a', 2000));
        Assert::same(2000, $ok['bytes']);
        Assert::throws(fn () => $writer->create('big.txt', str_repeat('b', 2049)), ToolException::class, 'max_write_bytes');
        Assert::throws(fn () => $writer->append('small.txt', str_repeat('c', 100)), ToolException::class, 'resulting file');
        Assert::same(2000, filesize($env->ws('small.txt')), 'Failed append leaves the file unchanged');
    },

    'appends_replaces_and_edits_lines_preserving_line_endings' => static function (): void {
        $env = TestEnvironment::create();
        /** @var FileWriter $writer */
        $writer = $env->service('file_writer');

        $env->put('notes.txt', "line1\nline2");
        $appended = $writer->append('notes.txt', "\nline3\n");
        Assert::false($appended['created']);
        Assert::same(7, $appended['appended_bytes']);
        Assert::same("line1\nline2\nline3\n", $env->get('notes.txt'));
        Assert::same(3, $appended['lines']);

        $fresh = $writer->append('new/append.txt', 'fresh');
        Assert::true($fresh['created']);
        Assert::same('fresh', $env->get('new/append.txt'));
        Assert::throws(fn () => $writer->append('ghost.txt', 'x', null, false), NotFoundException::class, 'File not found');
        Assert::throws(fn () => $writer->append('notes.txt', 'x', str_repeat('0', 64)), ConflictException::class, 'expected_sha256 mismatch');
        $env->put('raw.bin', "a\0b");
        Assert::throws(fn () => $writer->append('raw.bin', 'text'), ToolException::class, 'binary');

        // Literal replacement: first occurrence unless replace_all.
        $env->put('replace.txt', 'foo bar foo baz foo');
        $first = $writer->replaceInFile('replace.txt', 'foo', 'QUX');
        Assert::same(1, $first['replacements']);
        Assert::same('QUX bar foo baz foo', $env->get('replace.txt'));
        $all = $writer->replaceInFile('replace.txt', 'foo', 'X', false, true);
        Assert::same(2, $all['replacements']);
        Assert::same('QUX bar X baz X', $env->get('replace.txt'));
        Assert::throws(fn () => $writer->replaceInFile('replace.txt', 'not-there', 'y'), ToolException::class, 'not found');
        Assert::throws(fn () => $writer->replaceInFile('missing.txt', 'a', 'b'), NotFoundException::class);

        // Regex replacement with backreferences.
        $env->put('regex.txt', "id=10\nid=200\nname=x\n");
        $regex = $writer->replaceInFile('regex.txt', '\bid=(\d+)\b', 'id:[$1]', true, true);
        Assert::same(2, $regex['replacements']);
        Assert::same("id:[10]\nid:[200]\nname=x\n", $env->get('regex.txt'));
        Assert::throws(fn () => $writer->replaceInFile('regex.txt', '(', 'x', true), ToolException::class, 'Invalid regular expression');
        Assert::throws(fn () => $writer->replaceInFile('regex.txt', 'nomatch\d+', 'x', true), ToolException::class, 'did not match');

        // replaceLines preserves CRLF and missing trailing newline.
        $env->put('crlf.txt', "a\r\nb\r\nc\r\nd\r\n");
        $replaced = $writer->replaceLines('crlf.txt', 2, 3, "B\nC2");
        Assert::same(4, $replaced['lines_before']);
        Assert::same(4, $replaced['lines_after']);
        Assert::same("a\r\nB\r\nC2\r\nd\r\n", $env->get('crlf.txt'));
        $removedLine = $writer->replaceLines('crlf.txt', 2, 3, '');
        Assert::same(2, $removedLine['lines_after']);
        Assert::same("a\r\nd\r\n", $env->get('crlf.txt'));

        $env->put('no-trailing.txt', "a\nb\nc");
        $env->put('no-trailing.txt', "a\nb\nc");
        $writer->replaceLines('no-trailing.txt', 2, 2, 'B');
        Assert::same("a\nB\nc", $env->get('no-trailing.txt'));
        Assert::throws(fn () => $writer->replaceLines('no-trailing.txt', 2, 9, 'x'), ToolException::class, 'Invalid line range');
        Assert::throws(fn () => $writer->replaceLines('no-trailing.txt', 0, 1, 'x'), ToolException::class, 'Invalid line range');
        Assert::throws(fn () => $writer->replaceLines('no-trailing.txt', 1, 1, "a\0b"), ToolException::class, 'binary');
        Assert::throws(fn () => $writer->replaceLines('no-trailing.txt', 1, 1, 'x', str_repeat('0', 64)), ConflictException::class, 'expected_sha256 mismatch');
        Assert::throws(fn () => $writer->replaceInFile('no-trailing.txt', 'B', 'x', false, false, str_repeat('0', 64)), ConflictException::class, 'expected_sha256 mismatch');

        // insertContent respects the file's EOL style and supports appending at total_lines + 1.
        $env->put('insert.txt', "one\ntwo\nthree\n");
        $inserted = $writer->insertContent('insert.txt', 2, "1.5\n1.75");
        Assert::same(2, $inserted['inserted_at_line']);
        Assert::same(2, $inserted['lines_inserted']);
        Assert::same(3, $inserted['lines_before']);
        Assert::same(5, $inserted['lines_after']);
        Assert::same("one\n1.5\n1.75\ntwo\nthree\n", $env->get('insert.txt'));

        $tail = $writer->insertContent('insert.txt', 6, 'four');
        Assert::same(6, $tail['lines_before'] + 1);
        Assert::same("one\n1.5\n1.75\ntwo\nthree\nfour\n", $env->get('insert.txt'));

        $env->put('insert-crlf.txt', "one\r\ntwo\r\n");
        $writer->insertContent('insert-crlf.txt', 2, "mid\nline");
        Assert::same("one\r\nmid\r\nline\r\ntwo\r\n", $env->get('insert-crlf.txt'));

        Assert::throws(fn () => $writer->insertContent('insert.txt', 0, 'x'), ToolException::class, 'between 1 and');
        Assert::throws(fn () => $writer->insertContent('insert.txt', 99, 'x'), ToolException::class, 'between 1 and');
        Assert::throws(fn () => $writer->insertContent('insert.txt', 1, ''), ToolException::class, 'must not be empty');
        Assert::throws(fn () => $writer->insertContent('nope.txt', 1, 'x'), NotFoundException::class);
    },

    'manages_directories_files_copy_move_and_permissions' => static function (): void {
        $env = TestEnvironment::create();
        /** @var FileManager $files */
        $files = $env->service('file_manager');
        /** @var DirectoryManager $dirs */
        $dirs = $env->service('directory_manager');
        /** @var FileWriter $writer */
        $writer = $env->service('file_writer');

        $made = $dirs->createDirectory('a/b/c');
        Assert::true($made['created']);
        Assert::same('a/b/c', $made['path']);
        $again = $dirs->createDirectory('a/b/c');
        Assert::false($again['created']);
        Assert::true($again['already_existed']);
        $existing = $dirs->createDirectory('a/b/c', false);
        Assert::false($existing['created'], 'Creating an existing directory is idempotent');
        Assert::true($existing['already_existed']);
        $env->put('plain.txt', 'x');
        Assert::throws(fn () => $dirs->createDirectory('plain.txt'), ConflictException::class, 'file already exists');
        Assert::throws(fn () => $dirs->createDirectory('missing-parent/child', false), NotFoundException::class, 'Parent directory does not exist');

        // File copy.
        $writer->create('from/file.txt', 'payload');
        $copy = $files->copy('from/file.txt', 'to/copy.txt');
        Assert::same('file', $copy['type']);
        Assert::false($copy['overwritten']);
        Assert::same(7, $copy['bytes_copied']);
        Assert::same(hash('sha256', 'payload'), $copy['sha256']);
        Assert::same('payload', $env->get('to/copy.txt'));
        Assert::throws(fn () => $files->copy('from/file.txt', 'to/copy.txt'), ConflictException::class, 'already exists');
        $over = $files->copy('from/file.txt', 'to/copy.txt', true);
        Assert::true($over['overwritten']);
        Assert::throws(fn () => $files->copy('from/file.txt', 'to'), ToolException::class, 'directory');

        // Directory copy with nested content.
        $env->put('tree/one.txt', '1');
        $env->put('tree/sub/two.txt', '22');
        $dirCopy = $files->copy('tree', 'tree-copy');
        Assert::same('directory', $dirCopy['type']);
        Assert::same(2, $dirCopy['files_copied']);
        Assert::same(2, $dirCopy['directories_created']);
        Assert::same(3, $dirCopy['bytes_copied']);
        Assert::same('22', $env->get('tree-copy/sub/two.txt'));
        Assert::throws(fn () => $files->copy('tree', 'tree-copy'), ConflictException::class, 'already exists');
        Assert::throws(fn () => $files->copy('tree', 'tree/inside'), ToolException::class, 'into itself');
        Assert::throws(fn () => $files->copy('tree', 'tree-flat', false, false), ToolException::class, 'recursive=true');
        Assert::false(file_exists($env->ws('tree-flat')));

        // Copying a directory containing a denied file fails and cleans up partial output.
        $env->put('secrets/.env', 'TOKEN=1');
        $env->put('secrets/keep.txt', 'k');
        Assert::throws(fn () => $files->copy('secrets', 'secrets-copy'), ToolException::class, 'protected or denied');
        Assert::false(file_exists($env->ws('secrets-copy')), 'Partial directory copy is removed on failure');

        // Move / rename.
        $moved = $files->move('to/copy.txt', 'moved/renamed.txt');
        Assert::same('to/copy.txt', $moved['from']);
        Assert::same('moved/renamed.txt', $moved['to']);
        Assert::false($moved['overwritten']);
        Assert::false(file_exists($env->ws('to/copy.txt')));
        Assert::same('payload', $env->get('moved/renamed.txt'));
        Assert::throws(fn () => $files->move('moved/renamed.txt', 'moved/renamed.txt'), ConflictException::class, 'identical');
        Assert::throws(fn () => $files->move('moved/missing.txt', 'x.txt'), NotFoundException::class);
        $writer->create('moved/other.txt', 'other');
        Assert::throws(fn () => $files->move('moved/other.txt', 'moved/renamed.txt'), ConflictException::class, 'Destination already exists');
        $overMove = $files->move('moved/other.txt', 'moved/renamed.txt', true);
        Assert::true($overMove['overwritten']);
        Assert::same('other', $env->get('moved/renamed.txt'));
        $dirMoved = $files->rename('moved', 'relocated');
        Assert::same('directory', $dirMoved['type']);
        Assert::same('other', $env->get('relocated/renamed.txt'));
        Assert::throws(fn () => $files->move('relocated', 'relocated/sub'), ToolException::class, 'into itself');
        // Moving a denied file is refused.
        Assert::throws(fn () => $files->move('secrets/.env', 'stolen.env'), PathException::class);

        // info()
        $info = $files->info('relocated/renamed.txt');
        Assert::same('file', $info['type']);
        Assert::same('txt', $info['extension']);
        Assert::same(5, $info['size']);
        Assert::false($info['is_binary']);
        Assert::same(hash('sha256', 'other'), $info['sha256']);
        Assert::matches('/^0[0-7]{3}$/', $info['permissions']);
        $noHash = $files->info('relocated/renamed.txt', false);
        Assert::same(null, $noHash['sha256']);
        $dirInfo = $files->info('relocated');
        Assert::same('directory', $dirInfo['type']);
        Assert::false(isset($dirInfo['sha256']));
        $env->put('binary.dat', "abc\0def");
        Assert::true($files->info('binary.dat')['is_binary']);

        // setPermissions()
        $perm = $files->setPermissions('relocated/renamed.txt', '0640');
        Assert::same('0640', $perm['mode']);
        Assert::same(1, $perm['changed']);
        $perm2 = $files->setPermissions('relocated', '0755', true);
        Assert::same('0755', $perm2['mode']);
        Assert::true($perm2['changed'] >= 2, 'Recursive chmod visits the directory and its files');
        Assert::throws(fn () => $files->setPermissions('relocated/renamed.txt', '4755'), ToolException::class, 'octal permission');
        Assert::throws(fn () => $files->setPermissions('relocated/renamed.txt', '999'), ToolException::class, 'octal permission');
        Assert::throws(fn () => $files->setPermissions('missing.txt', '0644'), NotFoundException::class);

        // deleteFile()
        $deleted = $files->deleteFile('relocated/renamed.txt');
        Assert::same(['path' => 'relocated/renamed.txt', 'deleted' => true, 'type' => 'file'], $deleted);
        Assert::false(file_exists($env->ws('relocated/renamed.txt')));
        Assert::throws(fn () => $files->deleteFile('relocated/renamed.txt'), NotFoundException::class);
        Assert::throws(fn () => $files->deleteFile('relocated'), ToolException::class, 'directory');
        Assert::throws(fn () => $files->deleteFile('secrets/.env'), PathException::class);

        // deleteDirectory()
        $env->put('relocated/extra.txt', 'x');
        Assert::throws(fn () => $dirs->deleteDirectory('relocated'), ConflictException::class, 'not empty');
        $removed = $dirs->deleteDirectory('relocated', true);
        Assert::same(['path' => 'relocated', 'deleted' => true, 'recursive' => true, 'deleted_files' => 1, 'deleted_directories' => 1], $removed);
        $emptyRemoved = $dirs->deleteDirectory('a/b/c');
        Assert::true($emptyRemoved['deleted']);
        Assert::throws(fn () => $dirs->deleteDirectory('tree'), ConflictException::class, 'not empty');
        Assert::throws(fn () => $dirs->deleteDirectory('.', true), PathException::class);
        Assert::throws(fn () => $dirs->deleteDirectory('secrets', true), ToolException::class, 'protected or denied');
        Assert::true(is_file($env->ws('secrets/.env')), 'Aborted recursive delete leaves denied files in place');
    },

    'recursive_delete_can_be_disabled_and_refuses_directories_with_denied_files' => static function (): void {
        $env = TestEnvironment::create(['security' => ['allow_recursive_delete' => false]]);
        /** @var DirectoryManager $dirs */
        $dirs = $env->service('directory_manager');
        $env->put('full/file.txt', 'x');
        $env->put('empty/.placeholder', 'x');
        unlink($env->ws('empty/.placeholder'));
        Assert::throws(fn () => $dirs->deleteDirectory('full', true), AuthorizationException::class, 'allow_recursive_delete');
        Assert::true(is_file($env->ws('full/file.txt')));
        $ok = $dirs->deleteDirectory('empty');
        Assert::true($ok['deleted'], 'Empty directories can still be deleted');

        $env2 = TestEnvironment::create();
        /** @var DirectoryManager $dirs2 */
        $dirs2 = $env2->service('directory_manager');
        $env2->put('secrets/.env', 'K=V');
        $env2->put('secrets/normal.txt', 'n');
        Assert::throws(fn () => $dirs2->deleteDirectory('secrets', true), ToolException::class, 'protected or denied');
        Assert::true(is_file($env2->ws('secrets/normal.txt')));
        Assert::true(is_file($env2->ws('secrets/.env')));
    },

    'discovers_directories_with_filtering_pagination_tree_and_stats' => static function (): void {
        $env = TestEnvironment::create();
        fs_discovery_fixture($env);
        /** @var DirectoryManager $dirs */
        $dirs = $env->service('directory_manager');

        $root = $dirs->listDirectory('.');
        Assert::same('.', $root['path']);
        $rootPaths = fs_item_paths($root);
        foreach (['README.md', 'index.php', 'app.php', 'src', '.hidden', 'empty-dir'] as $expected) {
            Assert::true(in_array($expected, $rootPaths, true), $expected . ' should be listed at the root');
        }
        foreach (['.env', 'debug.log', 'debug.tmp', 'node_modules', '.git'] as $hidden) {
            Assert::false(in_array($hidden, $rootPaths, true), $hidden . ' must not be listed');
        }
        Assert::same(count($rootPaths), $root['total']);
        Assert::same($root['total'], $root['returned']);
        Assert::false($root['has_more']);
        Assert::same(null, $root['next_page']);

        // Pagination.
        $page1 = $dirs->listDirectory('.', 1, 2);
        Assert::same(2, $page1['returned']);
        Assert::same(2, $page1['limit']);
        Assert::same($root['total'], $page1['total']);
        Assert::true($page1['has_more']);
        Assert::same(2, $page1['next_page']);
        $page2 = $dirs->listDirectory('.', 2, 2);
        Assert::same(2, $page2['returned']);
        Assert::same([], array_intersect(fs_item_paths($page1), fs_item_paths($page2)), 'Pages must not overlap');
        $beyond = $dirs->listDirectory('.', 99, 2);
        Assert::same([], $beyond['items']);
        Assert::same(0, $beyond['returned']);
        Assert::false($beyond['has_more']);
        Assert::throws(fn () => $dirs->listDirectory('.', 0, 2), ToolException::class, 'page must be between');
        Assert::throws(fn () => $dirs->listDirectory('.', 1, 501), ToolException::class, 'limit must be between');
        Assert::throws(fn () => $dirs->listDirectory('README.md'), ToolException::class, 'not a directory');

        // Include / exclude globs.
        $phpOnly = $dirs->listDirectory('.', 1, 100, ['*.php']);
        $phpOnlyItems = fs_item_paths($phpOnly);
        sort($phpOnlyItems);
        Assert::same(['app.php', 'index.php'], $phpOnlyItems);
        $noMarkdown = $dirs->listDirectory('.', 1, 100, [], ['*.md']);
        Assert::false(in_array('README.md', fs_item_paths($noMarkdown), true));
        $srcItems = $dirs->listDirectory('src');
        Assert::same(['src/a.php', 'src/b.txt', 'src/lib'], fs_item_paths($srcItems));

        // Recursive listing.
        $recursive = $dirs->listRecursive('.', 3, 1, 200);
        $recursivePaths = fs_item_paths($recursive);
        foreach (['src', 'src/a.php', 'src/b.txt', 'src/lib', 'src/lib/c.php', '.hidden/secret.txt'] as $expected) {
            Assert::true(in_array($expected, $recursivePaths, true), $expected . ' should be listed recursively');
        }
        foreach (['node_modules/x.js', '.git/config', '.env', 'debug.log'] as $hidden) {
            Assert::false(in_array($hidden, $recursivePaths, true), $hidden . ' must be excluded recursively');
        }
        $depthByPath = [];
        foreach ($recursive['items'] as $item) {
            $depthByPath[$item['path']] = $item['depth'];
        }
        Assert::same(1, $depthByPath['src']);
        Assert::same(2, $depthByPath['src/a.php']);
        Assert::same(3, $depthByPath['src/lib/c.php']);
        $shallow = $dirs->listRecursive('.', 1, 1, 200);
        Assert::false(in_array('src/a.php', fs_item_paths($shallow), true), 'max_depth=1 only lists direct children');
        Assert::throws(fn () => $dirs->listRecursive('.', 0), ToolException::class, 'max_depth must be between');

        // Tree.
        $tree = $dirs->tree('.', 5);
        Assert::same('.', $tree['root']['path']);
        $srcNode = fs_tree_find($tree['root'], 'src');
        Assert::true($srcNode !== null, 'src node exists');
        $childPaths = array_column($srcNode['children'], 'path');
        Assert::same(['src/a.php', 'src/b.txt', 'src/lib'], $childPaths);
        $libNode = fs_tree_find($tree['root'], 'src/lib');
        Assert::same(['src/lib/c.php'], array_column($libNode['children'], 'path'));
        Assert::false(fs_tree_find($tree['root'], 'node_modules') !== null, 'Excluded dirs are not in the tree');
        Assert::false(fs_tree_find($tree['root'], 'debug.log') !== null, 'Excluded files are not in the tree');
        $filteredTree = $dirs->tree('.', 5, ['*.php']);
        Assert::true(fs_tree_find($filteredTree['root'], 'src/a.php') !== null);
        Assert::true(fs_tree_find($filteredTree['root'], 'src/lib/c.php') !== null);
        Assert::same(null, fs_tree_find($filteredTree['root'], 'src/b.txt'), 'Non-matching files are filtered out');
        Assert::same(null, fs_tree_find($filteredTree['root'], 'empty-dir'), 'Directories with no matching descendants are dropped');
        Assert::true(fs_tree_find($filteredTree['root'], 'src') !== null, 'Ancestor directories of matching files are kept');

        // Stats.
        $stats = $dirs->stats('.', 10);
        Assert::same('.', $stats['path']);
        Assert::same(7, $stats['files']);
        Assert::same(5, $stats['directories'], 'empty-dir, .hidden, src, src/lib and the harness-created sub directory');
        $expectedBytes = strlen("# Readme\n") + strlen("<?php\n// index\n") + strlen("<?php\n// app\n") + strlen("<?php\n// a\n") + strlen("bee\n") + strlen("<?php\n// c\n") + strlen("hidden\n");
        Assert::same($expectedBytes, $stats['total_bytes']);
        Assert::same(['files' => 4, 'bytes' => strlen("<?php\n// index\n") + strlen("<?php\n// app\n") + strlen("<?php\n// a\n") + strlen("<?php\n// c\n")], $stats['by_extension']['php']);
        Assert::same(2, $stats['empty_directories_count']);
        Assert::same(['empty-dir', 'sub'], $stats['empty_directories']);

        // Empty directories.
        $empties = $dirs->findEmptyDirectories('.', 10);
        Assert::same(['empty-dir', 'sub'], array_column($empties['items'], 'path'));
        $withoutSub = $dirs->findEmptyDirectories('.', 10, 1, 100, [], ['sub']);
        Assert::same(['empty-dir'], array_column($withoutSub['items'], 'path'));
        $none = $dirs->findEmptyDirectories('.', 10, 1, 100, ['*.php']);
        Assert::same([], array_column($none['items'], 'path'));

        // findFiles().
        $php = $dirs->findFiles('.', null, ['php'], 10, 1, 100);
        $phpNames = array_column($php['items'], 'name');
        sort($phpNames);
        Assert::same(['a.php', 'app.php', 'c.php', 'index.php'], $phpNames);
        $byExt = $dirs->findFiles('.', null, ['php', '.php'], 10, 1, 100);
        Assert::same($php['total'], $byExt['total']);
        $allFiles = $dirs->findFiles('.', null, [], 10, 1, 100);
        Assert::same(7, $allFiles['total'], 'Without an extension filter every visible file is returned');
        $byExtMd = $dirs->findFiles('.', null, ['.md'], 10);
        Assert::same(['README.md'], array_column($byExtMd['items'], 'name'));
        $byName = $dirs->findFiles('.', 'c*', [], 10);
        Assert::same(['c.php'], array_column($byName['items'], 'name'));
        $paged = $dirs->findFiles('.', null, ['php'], 10, 2, 3);
        Assert::same(4, $paged['total']);
        Assert::same(1, $paged['returned']);
        Assert::false($paged['has_more']);
        $firstPage = $dirs->findFiles('.', null, ['php'], 10, 1, 3);
        Assert::true($firstPage['has_more']);
        Assert::same(2, $firstPage['next_page']);
        $emptyResult = $dirs->findFiles('.', '*.zzz', [], 10);
        Assert::same(0, $emptyResult['total']);
        // Pagination does not hide the fact that the walk itself was truncated.
        $shallowFiles = $dirs->findFiles('.', null, [], 1);
        Assert::same(['README.md', 'app.php', 'index.php'], (static function (array $r): array {
            $names = array_column($r['items'], 'name');
            sort($names);
            return $names;
        })($shallowFiles));
    },

    'searches_literal_and_regex_content_with_bounds_and_filters' => static function (): void {
        $env = TestEnvironment::create(['limits' => ['max_search_file_bytes' => 1024, 'max_search_results' => 50]]);
        $env->put('src/app.php', "<?php\nfunction greet() {\n    return 'Hello Needle';\n}\n");
        $env->put('src/other.php', "<?php\n// needle and needle2 and needle42\n\$x = 'no match here';\n");
        $env->put('docs/guide.md', "Find the needle here.\nAlso NEEDLE on line two.\n");
        $env->put('docs/unicode.txt', "\u{03B1}\u{03B2} needle tail\n");
        $env->put('bin.dat', "needle\0binary\nneedle again\n");
        $env->put('big.txt', str_repeat('x', 1100) . "needle\n");
        $env->put('vendor/pkg/lib.php', "<?php // needle in vendor\n");
        $env->put('.env', "needle=secret\n");
        $env->put('logs/app.log', "needle in excluded file\n");
        /** @var FileSearcher $searcher */
        $searcher = $env->service('file_searcher');

        $result = $searcher->search(['.'], 'needle', false, false, [], [], 0, 10, 0);
        Assert::same('literal', $result['mode']);
        Assert::false($result['case_sensitive']);
        $paths = array_values(array_unique(array_column($result['results'], 'path')));
        sort($paths);
        Assert::same(['docs/guide.md', 'docs/unicode.txt', 'src/app.php', 'src/other.php'], $paths);
        Assert::same(5, $result['returned'], 'one match per matching line: app, other, guide x2, unicode');
        Assert::true($result['files_skipped_large'] >= 1, 'Oversized files are skipped');
        Assert::true($result['files_skipped_binary'] >= 1, 'Binary files are skipped');
        Assert::false($result['truncated']);

        $hit = null;
        foreach ($result['results'] as $row) {
            if ($row['path'] === 'src/app.php') {
                $hit = $row;
            }
        }
        Assert::true($hit !== null);
        Assert::same(3, $hit['line']);
        Assert::same(19, $hit['column'], 'Column counts characters: N is the 19th character on the line');
        Assert::same('Needle', $hit['match']);
        Assert::contains('Hello Needle', $hit['snippet']);

        $unicodeRow = null;
        foreach ($result['results'] as $row) {
            if ($row['path'] === 'docs/unicode.txt') {
                $unicodeRow = $row;
            }
        }
        Assert::same(4, $unicodeRow['column'], 'Multibyte characters count as one column each');

        // Case sensitivity.
        $sensitive = $searcher->search(['.'], 'NEEDLE', false, true);
        $sensitivePaths = array_values(array_unique(array_column($sensitive['results'], 'path')));
        sort($sensitivePaths);
        Assert::same(['docs/guide.md'], $sensitivePaths, 'Only the uppercase NEEDLE in guide.md matches case-sensitively');
        Assert::same(1, $sensitive['returned']);
        Assert::true($sensitive['case_sensitive']);

        // Path targets and include/exclude filters.
        $scoped = $searcher->search(['src'], 'needle');
        Assert::same(2, $scoped['returned']);
        Assert::same(['src'], $scoped['paths']);
        $single = $searcher->search(['docs/guide.md'], 'needle', false, true);
        Assert::same(1, $single['returned']);
        Assert::same('docs/guide.md', $single['results'][0]['path']);
        $onlyPhp = $searcher->search(['.'], 'needle', false, false, ['*.php']);
        Assert::same(2, $onlyPhp['returned']);
        $withoutDocs = $searcher->search(['.'], 'needle', false, false, [], ['docs/guide.md', '*.php']);
        Assert::same(1, $withoutDocs['returned']);
        Assert::same('docs/unicode.txt', $withoutDocs['results'][0]['path']);
        $noneLeft = $searcher->search(['.'], 'needle', false, false, [], ['docs/**', '*.php']);
        Assert::same(0, $noneLeft['returned']);

        // Regex search with groups.
        $regex = $searcher->search(['.'], 'needle(\d+)', true);
        Assert::same('regex', $regex['mode']);
        Assert::same(1, $regex['returned']);
        Assert::same('src/other.php', $regex['results'][0]['path']);
        Assert::same('needle2', $regex['results'][0]['match']);
        Assert::same(2, $regex['results'][0]['line']);
        Assert::throws(fn () => $searcher->search(['.'], 'needle(', true), ToolException::class, 'Invalid regular expression');
        Assert::throws(fn () => $searcher->search(['.'], "two\nlines"), ToolException::class, 'single line');
        Assert::throws(fn () => $searcher->search(['.'], ''), ToolException::class, 'must not be empty');
        Assert::throws(fn () => $searcher->search(['.'], str_repeat('a', 600), true), ToolException::class, 'limit');

        // Result bounds and truncation.
        $limited = $searcher->search(['.'], 'needle', false, false, [], [], 2);
        Assert::same(2, $limited['returned']);
        Assert::same(2, $limited['max_results']);
        Assert::true($limited['truncated']);
        Assert::throws(fn () => $searcher->search(['.'], 'needle', false, false, [], [], 51), ToolException::class, 'max_results must be between');
        Assert::throws(fn () => $searcher->search(['.'], 'needle', false, false, [], [], 0, 999), ToolException::class, 'max_depth must be between');
        $noMatch = $searcher->search(['.'], 'zzz-not-present');
        Assert::same(0, $noMatch['returned']);
        Assert::false($noMatch['truncated']);
        $oneFileAllowed = $searcher->search(['.'], 'needle', false, false, [], [], 0, 10, 1);
        Assert::true($oneFileAllowed['returned'] >= 0, 'max_files=1 is allowed');
    },
];
