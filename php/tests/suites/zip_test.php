<?php

declare(strict_types=1);

use Assistant\Archive\ZipManager;
use Assistant\Exception\ConflictException;
use Assistant\Exception\NotFoundException;
use Assistant\Exception\PathException;
use Assistant\Exception\ToolException;

/**
 * Build a ZIP archive directly inside the workspace using ZipArchive.
 *
 * @param callable(ZipArchive): void $build
 */
function zip_raw(TestEnvironment $env, string $relative, callable $build, bool $store = false): string
{
    $abs = $env->ws($relative);
    if (!is_dir(dirname($abs))) {
        mkdir(dirname($abs), 0777, true);
    }
    $zip = new ZipArchive();
    $opened = $zip->open($abs, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    if ($opened !== true) {
        throw new TestFailure('Unable to build raw ZIP fixture: ' . $relative);
    }
    $build($zip, $store);
    if (!$zip->close()) {
        throw new TestFailure('Unable to close raw ZIP fixture: ' . $relative);
    }
    return $abs;
}

/**
 * @return list<string>
 */
function zip_names(array $list): array
{
    return array_map(static fn (array $item): string => (string) $item['name'], $list['items']);
}

function zip_require(bool $condition, string $feature): void
{
    if (!$condition) {
        throw new TestFailure('ZipArchive lacks required capability: ' . $feature);
    }
}

/**
 * Shared fixture: small workspace tree used by create/list/inspect/extract tests.
 */
function zip_fixture(TestEnvironment $env): void
{
    $env->put('a.txt', 'alpha');
    $env->put('dir/b.txt', 'beta beta');
    $env->put('dir/sub/c.php', '<?php echo 1;');
    $env->put('dir/skip.log', 'excluded log');
    $env->put('.env', 'SECRET=1');
    if (!is_dir($env->ws('empty-dir'))) {
        mkdir($env->ws('empty-dir'), 0777, true);
    }
}

return [
    'creates_lists_inspects_extracts_and_deletes_archives' => static function (): void {
        zip_require(class_exists(ZipArchive::class), 'ZipArchive');
        $env = TestEnvironment::create();
        zip_fixture($env);
        /** @var ZipManager $zip */ // keep static analyzers quiet
        $archive = $env->service('zip_manager');

        // --- create -------------------------------------------------------
        $created = $archive->create('archives/test.zip', ['a.txt', 'dir', 'empty-dir']);
        Assert::same('archives/test.zip', $created['archive']);
        Assert::true($created['created']);
        Assert::same(3, $created['files_added'], 'a.txt, dir/b.txt, dir/sub/c.php');
        Assert::same(3, $created['directories_added'], 'dir/, dir/sub/, empty-dir/');
        Assert::same(6, $created['entries_added']);
        Assert::same(strlen('alpha') + strlen('beta beta') + strlen('<?php echo 1;'), $created['bytes_added']);
        Assert::same(6, $created['compression_level']);
        Assert::same(0, $created['skipped_symlinks']);
        Assert::true($created['archive_bytes'] > 0);
        Assert::true(is_file($env->ws('archives/test.zip')));
        Assert::same([], glob($env->ws('archives') . '/.*.tmp.*') ?: [], 'No temporary archive files remain');

        Assert::throws(fn () => $archive->create('archives/test.zip', ['a.txt']), ConflictException::class, 'already exists');
        $recreated = $archive->create('archives/test.zip', ['a.txt', 'dir', 'empty-dir'], 0, true);
        Assert::true($recreated['created']);
        Assert::same(0, $recreated['compression_level'], 'Level 0 stores entries without compression');

        // --- list ---------------------------------------------------------
        $list = $archive->list('archives/test.zip');
        Assert::same('archives/test.zip', $list['archive']);
        Assert::same(6, $list['total']);
        Assert::same(6, $list['returned']);
        Assert::same(6, $list['entry_count']);
        Assert::false($list['has_more']);
        Assert::same(null, $list['next_page']);
        $names = zip_names($list);
        sort($names);
        Assert::same(['a.txt', 'dir/', 'dir/b.txt', 'dir/sub/', 'dir/sub/c.php', 'empty-dir/'], $names);
        foreach ($list['items'] as $item) {
            Assert::true($item['safe_path'], $item['name'] . ' is safe');
            Assert::true(str_ends_with($item['name'], '/') === $item['is_directory']);
            Assert::false($item['is_symlink']);
            Assert::false($item['encrypted']);
            Assert::matches('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $item['mtime']);
            if ($item['name'] === 'dir/b.txt') {
                Assert::same(9, $item['size']);
                Assert::same(9, $item['compressed_size'], 'Stored (level 0) entry has equal compressed size');
                Assert::same(0, $item['compression_method']);
            }
        }

        // Pagination.
        $page1 = $archive->list('archives/test.zip', 1, 2);
        Assert::same(2, $page1['returned']);
        Assert::same(2, $page1['limit']);
        Assert::true($page1['has_more']);
        Assert::same(2, $page1['next_page']);
        $page2 = $archive->list('archives/test.zip', 2, 2);
        Assert::same(2, $page2['returned']);
        $page3 = $archive->list('archives/test.zip', 3, 2);
        Assert::same(2, $page3['returned']);
        Assert::false($page3['has_more']);
        Assert::same(null, $page3['next_page']);
        $seen = array_merge(zip_names($page1), zip_names($page2), zip_names($page3));
        Assert::same(6, count(array_unique($seen)), 'Pagination covers every entry exactly once');
        $beyond = $archive->list('archives/test.zip', 9, 2);
        Assert::same([], $beyond['items']);
        Assert::same(0, $beyond['returned']);
        Assert::false($beyond['has_more']);
        Assert::throws(fn () => $archive->list('archives/test.zip', 0, 2), ToolException::class, 'page must be between');
        Assert::throws(fn () => $archive->list('archives/test.zip', 1, 501), ToolException::class, 'limit must be between');

        // --- inspect ------------------------------------------------------
        $info = $archive->inspect('archives/test.zip');
        Assert::same(6, $info['entry_count']);
        Assert::same(3, $info['file_entries']);
        Assert::same(3, $info['directory_entries']);
        Assert::same(strlen('alpha') + strlen('beta beta') + strlen('<?php echo 1;'), $info['total_uncompressed_bytes']);
        Assert::same($info['total_uncompressed_bytes'], $info['total_compressed_bytes'], 'Stored archive keeps raw sizes');
        Assert::same(1.0, $info['compression_ratio']);
        Assert::same(0, $info['encrypted_entries']);
        Assert::same(0, $info['symlink_entries']);
        Assert::same([], $info['unsafe_entries']);
        Assert::true($info['safe_to_extract']);
        Assert::same([], $info['issues']);
        Assert::same('dir/sub/c.php', $info['largest_files'][0]['name']);
        Assert::same(67_108_864, $info['extract_limits']['max_extract_file_bytes']);
        Assert::same(200, $info['extract_limits']['max_compression_ratio']);
        Assert::same(hash_file('sha256', $env->ws('archives/test.zip')), $info['archive_sha256']);

        // --- extract ------------------------------------------------------
        $extracted = $archive->extract('archives/test.zip', 'out');
        Assert::same('archives/test.zip', $extracted['archive']);
        Assert::same('out', $extracted['destination']);
        Assert::same(6, $extracted['entries_extracted']);
        Assert::same(3, $extracted['files_extracted']);
        Assert::same(3, $extracted['directories_created']);
        Assert::same($created['bytes_added'], $extracted['bytes_written']);
        Assert::same('alpha', $env->get('out/a.txt'));
        Assert::same('beta beta', $env->get('out/dir/b.txt'));
        Assert::same('<?php echo 1;', $env->get('out/dir/sub/c.php'));
        Assert::true(is_dir($env->ws('out/empty-dir')));
        Assert::false(file_exists($env->ws('out/.env')));
        Assert::false(file_exists($env->ws('out/dir/skip.log')));
        Assert::same([], glob($env->ws('out') . '/**/.*.tmp.*') ?: []);
        Assert::contains('archive.extracted', $env->readLog('audit.log'));

        // Existing destinations are protected unless overwrite=true.
        $env->put('out/a.txt', 'changed by user');
        Assert::throws(fn () => $archive->extract('archives/test.zip', 'out'), ConflictException::class, 'Refusing to overwrite');
        Assert::same('changed by user', $env->get('out/a.txt'));
        $over = $archive->extract('archives/test.zip', 'out', null, true);
        Assert::same(3, $over['files_extracted']);
        Assert::same('alpha', $env->get('out/a.txt'));

        // Selective extraction (directory prefix, with and without trailing slash).
        $partial = $archive->extract('archives/test.zip', 'partial', ['dir/sub/']);
        Assert::same(2, $partial['entries_extracted']);
        Assert::same(1, $partial['files_extracted']);
        Assert::same(1, $partial['directories_created']);
        Assert::same('<?php echo 1;', $env->get('partial/dir/sub/c.php'));
        Assert::false(file_exists($env->ws('partial/a.txt')));
        Assert::false(file_exists($env->ws('partial/dir/b.txt')));

        $single = $archive->extract('archives/test.zip', 'single', ['a.txt']);
        Assert::same(1, $single['entries_extracted']);
        Assert::same('alpha', $env->get('single/a.txt'));

        Assert::throws(fn () => $archive->extract('archives/test.zip', 'nowhere', ['missing.txt']), ToolException::class, 'Selected entry not found');
        Assert::throws(fn () => $archive->extract('archives/test.zip', 'nowhere', []), ToolException::class, 'entries must not be empty');
        Assert::throws(fn () => $archive->extract('archives/test.zip', 'a.txt'), ToolException::class, 'not a directory');
        Assert::throws(fn () => $archive->extract('archives/test.zip', 'fresh/deep', null, false, false), NotFoundException::class, 'does not exist');
        Assert::false(file_exists($env->ws('fresh')));

        // Extracting into the workspace root is allowed.
        zip_raw($env, 'root-only.zip', static function (ZipArchive $z): void {
            $z->addFromString('root-one.txt', 'from archive');
        });
        $rootExtract = $archive->extract('root-only.zip', '.', ['root-one.txt']);
        Assert::same('.', $rootExtract['destination']);
        Assert::same('from archive', $env->get('root-one.txt'));
        Assert::throws(fn () => $archive->extract('root-only.zip', '.', ['root-one.txt']), ConflictException::class, 'Refusing to overwrite existing file: root-one.txt');
        $archive->extract('root-only.zip', '.', ['root-one.txt'], true);

        // --- add ----------------------------------------------------------
        $env->put('extra/new.txt', 'extra content');
        $added = $archive->add('archives/test.zip', ['extra']);
        Assert::same('archives/test.zip', $added['archive']);
        Assert::same(2, $added['entries_added'], 'extra/ and extra/new.txt');
        Assert::same(0, $added['entries_overwritten']);
        $afterAdd = $archive->inspect('archives/test.zip');
        Assert::same(8, $afterAdd['entry_count']);
        Assert::true($afterAdd['safe_to_extract']);

        // Adding an already-existing path needs overwrite=true.
        $env->put('extra/new.txt', 'updated content');
        Assert::throws(fn () => $archive->add('archives/test.zip', ['extra/new.txt']), ConflictException::class, 'already contains');
        $listUnchanged = $archive->extract('archives/test.zip', 'verify-before', ['extra/new.txt']);
        Assert::same('extra content', $env->get('verify-before/extra/new.txt'));
        $replaced = $archive->add('archives/test.zip', ['extra/new.txt'], null, true);
        Assert::same(1, $replaced['entries_added']);
        Assert::same(1, $replaced['entries_overwritten']);
        $verify = $archive->extract('archives/test.zip', 'verify-after', ['extra/new.txt']);
        Assert::same('updated content', $env->get('verify-after/extra/new.txt'));
        Assert::same(8, $archive->inspect('archives/test.zip')['entry_count'], 'Replacement must not duplicate the entry');
        $namesAfter = zip_names($archive->list('archives/test.zip'));
        Assert::same(1, count(array_keys($namesAfter, 'extra/new.txt', true)), 'Exactly one entry named extra/new.txt');

        // Re-adding an existing directory reuses it and replaces only changed files.
        $env->put('extra/second.txt', 'second');
        $more = $archive->add('archives/test.zip', ['extra'], null, true);
        Assert::same(1, $more['entries_overwritten'], 'Only extra/new.txt already existed; the existing directory entry is reused silently');
        Assert::same(2, $more['entries_added'], 'entries_added counts every entry written this call, including the replaced file');
        Assert::same(9, $archive->inspect('archives/test.zip')['entry_count']);
        Assert::throws(
            fn () => $archive->add('archives/test.zip', ['extra', 'extra/second.txt'], null, true),
            ToolException::class,
            'Duplicate archive entry name',
            'Overlapping sources must be rejected rather than duplicating entries'
        );

        Assert::throws(fn () => $archive->add('archives/test.zip', []), ToolException::class, 'at least one');
        Assert::throws(fn () => $archive->add('missing.zip', ['a.txt']), NotFoundException::class);
        Assert::throws(fn () => $archive->add('archives/test.zip', ['a.txt'], 12), ToolException::class, 'between 0 and 9');

        // --- delete -------------------------------------------------------
        $deleted = $archive->delete('archives/test.zip');
        Assert::same(['archive' => 'archives/test.zip', 'deleted' => true], $deleted);
        Assert::false(file_exists($env->ws('archives/test.zip')));
        Assert::throws(fn () => $archive->delete('archives/test.zip'), NotFoundException::class);
        Assert::throws(fn () => $archive->delete('a.txt'), ToolException::class, '.zip extension');
        Assert::throws(fn () => $archive->list('a.txt'), ToolException::class, '.zip extension');
        Assert::throws(fn () => $archive->inspect('nope.zip'), NotFoundException::class);
        $env->put('not-a-zip.zip', 'this is plain text not a zip');
        Assert::throws(fn () => $archive->inspect('not-a-zip.zip'), ToolException::class, 'not a valid ZIP');
        Assert::throws(fn () => $archive->extract('not-a-zip.zip', 'x'), ToolException::class, 'not a valid ZIP');
        Assert::false(file_exists($env->ws('x')));

        // --- create validation ---------------------------------------------
        Assert::throws(fn () => $archive->create('other.zip', []), ToolException::class, 'at least one');
        Assert::throws(fn () => $archive->create('other.zip', ['a.txt'], 10), ToolException::class, 'between 0 and 9');
        Assert::throws(fn () => $archive->create('other.zip', ['a.txt'], -1), ToolException::class, 'between 0 and 9');
        Assert::throws(fn () => $archive->create('other.rar', ['a.txt']), ToolException::class, '.zip extension');
        Assert::throws(fn () => $archive->create('missing-source.zip', ['does-not-exist.txt']), NotFoundException::class);
        Assert::throws(fn () => $archive->create('secret.zip', ['.env']), PathException::class, 'Access denied');
        $archive->create('self-test.zip', ['a.txt']);
        Assert::throws(fn () => $archive->create('self-test.zip', ['self-test.zip'], null, true), ToolException::class, 'cannot include itself');
        Assert::throws(fn () => $archive->create('ghost.zip', ['ghost.zip']), NotFoundException::class, 'Path not found');
        Assert::same(1, $archive->list('self-test.zip')['total'], 'The previous archive survives a failed overwrite');
        Assert::same('alpha', $archive->inspect('self-test.zip')['largest_files'][0]['name'] === 'a.txt' ? 'alpha' : 'changed');
        Assert::same([], glob($env->ws() . '/.self-test.zip.tmp.*') ?: [], 'Failed create leaves no temporary file');
        Assert::false(file_exists($env->ws('ghost.zip')));
        mkdir($env->ws('folder.zip'));
        Assert::throws(fn () => $archive->create('folder.zip', ['a.txt']), ToolException::class, 'directory');
        $plain = $archive->create('plain-file.zip', ['a.txt']);
        Assert::same(1, $plain['files_added']);
        $level9 = $archive->create('level9.zip', ['a.txt', 'dir'], 9);
        Assert::same(9, $level9['compression_level']);
    },

    'collects_workspace_trees_while_applying_exclusions_and_skipping_symlinks' => static function (): void {
        $env = TestEnvironment::create();
        $env->put('README.md', "# Title\n");
        $env->put('src/app.php', "<?php\n");
        $env->put('src/lib/util.php', "<?php // util\n");
        $env->put('logs/debug.log', "log\n");
        $env->put('cache/data.txt', 'cached');
        $env->put('node_modules/pkg/index.js', 'module');
        $env->put('.env', 'SECRET=1');
        $env->put('nested/.env', 'SECRET=2');
        $env->put('temp.tmp', 'temporary');
        $archive = $env->service('zip_manager');

        // A whole-workspace archive excludes denied, config-excluded and temporary files.
        $bundle = $archive->create('bundle.zip', ['.']);
        Assert::true($bundle['files_added'] >= 3);
        $names = zip_names($archive->list('bundle.zip'));
        foreach (['README.md', 'src/app.php', 'src/lib/util.php'] as $expected) {
            Assert::true(in_array($expected, $names, true), $expected . ' should be archived');
        }
        foreach (['.env', 'nested/.env', 'logs/debug.log', 'temp.tmp', 'node_modules/pkg/index.js', 'cache/data.txt', 'bundle.zip'] as $forbidden) {
            Assert::false(in_array($forbidden, $names, true), $forbidden . ' must not be archived');
        }
        Assert::false(in_array('bundle.zip', $names, true), 'The archive never contains itself');
        Assert::false(in_array('.bundle.zip.tmp.x', $names, true));
        $info = $archive->inspect('bundle.zip');
        Assert::true($info['safe_to_extract']);

        // A directory source inside the archive source is also kept out.
        $inner = $archive->create('dist/bundle.zip', ['.']);
        $innerNames = zip_names($archive->list('dist/bundle.zip'));
        Assert::false(in_array('dist/bundle.zip', $innerNames, true), 'Archive excludes its own path');
        Assert::true(in_array('bundle.zip', $innerNames, true), 'A different pre-existing archive is archived as an ordinary file');

        // Symlinks are never followed into archives.
        if (@symlink($env->ws('README.md'), $env->ws('link.md')) !== false) {
            $withLink = $archive->create('linked.zip', ['link.md', 'src']);
            Assert::same(1, $withLink['skipped_symlinks'], 'The top-level symlink is skipped');
            Assert::same(2, $withLink['files_added'], 'Only real files are added');
            $linkedNames = zip_names($archive->list('linked.zip'));
            Assert::false(in_array('link.md', $linkedNames, true));
        }
        // Symlink inside a directory walk.
        if (@symlink($env->ws('README.md'), $env->ws('src/link2.md')) !== false) {
            $inside = $archive->create('inside-link.zip', ['src']);
            Assert::same(1, $inside['skipped_symlinks']);
            Assert::false(in_array('src/link2.md', zip_names($archive->list('inside-link.zip')), true));
        }
    },

    'rejects_zip_slip_absolute_backslash_symlink_and_encrypted_entries' => static function (): void {
        $env = TestEnvironment::create();
        $archive = $env->service('zip_manager');

        // Traversal entry alongside a harmless entry.
        zip_raw($env, 'evil/slip.zip', static function (ZipArchive $z): void {
            $z->addFromString('../escape.txt', 'owned');
            $z->addFromString('ok.txt', 'safe');
        });
        $inspect = $archive->inspect('evil/slip.zip');
        Assert::false($inspect['safe_to_extract']);
        Assert::same(['unsafe_entry_paths'], $inspect['issues']);
        Assert::same(1, count($inspect['unsafe_entries']));
        $byName = [];
        foreach ($inspect['unsafe_entries'] as $entry) {
            $byName[$entry['name']] = $entry['reason'];
        }
        Assert::contains('traversal', $byName['../escape.txt']);
        Assert::throws(fn () => $archive->extract('evil/slip.zip', 'evil-out'), ToolException::class, 'Unsafe archive entry rejected');
        Assert::false(file_exists($env->ws('evil-out')));
        Assert::false(file_exists($env->ws('evil/escape.txt')));
        Assert::false(file_exists($env->root . '/escape.txt'));
        Assert::false(file_exists($env->workspace . '/../escape.txt'));
        // Selecting only the safe entry still refuses the archive.
        Assert::throws(fn () => $archive->extract('evil/slip.zip', 'evil-out', ['ok.txt']), ToolException::class, 'Unsafe archive entry rejected');
        Assert::false(file_exists($env->ws('evil-out/ok.txt')));

        // Each malformed name is rejected individually.
        $badNames = [
            'abs' => '/etc/evil.txt',
            'drive' => 'C:/Windows/evil.txt',
            'drive-rel' => 'C:evil.txt',
            'dot' => 'a/./b.txt',
            'empty-segment' => 'a//b.txt',
            'backslash' => 'dir\\file.txt',
            'trailing-dot-segment' => 'a/b/..',
            'parent-nested' => 'a/../../b.txt',
        ];
        foreach ($badNames as $label => $name) {
            zip_raw($env, 'evil/' . $label . '.zip', static function (ZipArchive $z) use ($name): void {
                $z->addFromString($name, 'payload');
            });
            $one = $archive->inspect('evil/' . $label . '.zip');
            Assert::false($one['safe_to_extract'], $label . ' must be reported unsafe');
            Assert::same(1, count($one['unsafe_entries']), $label);
            Assert::throws(fn () => $archive->extract('evil/' . $label . '.zip', 'evil-' . $label), ToolException::class, 'Unsafe archive entry rejected');
            Assert::false(file_exists($env->ws('evil-' . $label)), $label . ' destination must not be created');
        }

        // Symlink entries (UNIX mode bits) are detected and refused.
        zip_raw($env, 'evil/symlink.zip', static function (ZipArchive $z): void {
            $z->addFromString('link', '/etc/passwd');
            $z->setExternalAttributesIndex(0, ZipArchive::OPSYS_UNIX, 0120777 << 16);
            $z->addFromString('plain.txt', 'hello');
        });
        $sym = $archive->inspect('evil/symlink.zip');
        Assert::same(1, $sym['symlink_entries']);
        Assert::false($sym['safe_to_extract']);
        Assert::true(in_array('symbolic_link_entries', $sym['issues'], true));
        Assert::true(in_array('unsafe_entry_paths', $sym['issues'], true));
        Assert::same('symbolic link entry', $sym['unsafe_entries'][0]['reason']);
        $symList = $archive->list('evil/symlink.zip');
        foreach ($symList['items'] as $item) {
            if ($item['name'] === 'link') {
                Assert::true($item['is_symlink']);
                Assert::false($item['safe_path']);
            } else {
                Assert::false($item['is_symlink']);
                Assert::true($item['safe_path']);
            }
        }
        Assert::throws(fn () => $archive->extract('evil/symlink.zip', 'sym-out'), ToolException::class, 'symbolic link');
        Assert::false(file_exists($env->ws('sym-out')));

        // Encrypted entries are detected and refused.
        $built = false;
        zip_raw($env, 'evil/encrypted.zip', static function (ZipArchive $z) use (&$built): void {
            if (!defined('ZipArchive::EM_AES_256') || !method_exists($z, 'setEncryptionName')) {
                throw new RuntimeException('skip');
            }
            $z->addFromString('secret.txt', 'top secret payload');
            if ($z->setEncryptionName('secret.txt', ZipArchive::EM_AES_256, 'password') === false) {
                throw new RuntimeException('skip');
            }
            $built = true;
        });
        if ($built) {
            $enc = $archive->inspect('evil/encrypted.zip');
            Assert::same(1, $enc['encrypted_entries']);
            Assert::false($enc['safe_to_extract']);
            Assert::true(in_array('encrypted_entries', $enc['issues'], true));
            Assert::throws(fn () => $archive->extract('evil/encrypted.zip', 'enc-out'), ToolException::class, 'Encrypted entry');
            Assert::false(file_exists($env->ws('enc-out')));
        }

        // Conflicting file/directory entries are rejected in either order.
        zip_raw($env, 'evil/clash-a.zip', static function (ZipArchive $z): void {
            $z->addFromString('clash', 'file');
            $z->addFromString('clash/inner.txt', 'inner');
        });
        Assert::throws(fn () => $archive->extract('evil/clash-a.zip', 'clash-out-a'), ToolException::class, 'conflicts');
        zip_raw($env, 'evil/clash-b.zip', static function (ZipArchive $z): void {
            $z->addFromString('clash/inner.txt', 'inner');
            $z->addFromString('clash', 'file');
        });
        Assert::throws(fn () => $archive->extract('evil/clash-b.zip', 'clash-out-b'), ToolException::class, 'conflicts');
        Assert::false(file_exists($env->ws('clash-out-a')));
        Assert::false(file_exists($env->ws('clash-out-b')));

        // Denied target paths (e.g. .env) abort the whole extraction during preflight.
        zip_raw($env, 'evil/dotenv.zip', static function (ZipArchive $z): void {
            $z->addFromString('ok.txt', 'safe');
            $z->addFromString('.env', 'SECRET=leak');
        });
        $denied = $archive->inspect('evil/dotenv.zip');
        Assert::true($denied['safe_to_extract'], 'The archive itself is syntactically safe');
        Assert::throws(fn () => $archive->extract('evil/dotenv.zip', 'denied-out'), PathException::class, 'Access denied');
        Assert::false(file_exists($env->ws('denied-out')));
        Assert::contains('path.denied', $env->readLog('audit.log'));
    },

    'enforces_size_and_ratio_limits_against_zip_bombs' => static function (): void {
        $env = TestEnvironment::create([
            'archive' => [
                'max_compression_ratio' => 5,
                'ratio_check_min_bytes' => 1024,
            ],
        ]);
        $archive = $env->service('zip_manager');

        // Highly compressible content trips the ratio check.
        zip_raw($env, 'bomb.zip', static function (ZipArchive $z): void {
            $z->addFromString('compressible.txt', str_repeat('A', 20000));
        });
        $bomb = $archive->inspect('bomb.zip');
        Assert::false($bomb['safe_to_extract']);
        Assert::true(in_array('compression_ratio_exceeds_limit', $bomb['issues'], true));
        Assert::true($bomb['compression_ratio'] > 5);
        Assert::throws(fn () => $archive->extract('bomb.zip', 'bomb-out'), ToolException::class, 'suspicious compression ratio');
        Assert::false(file_exists($env->ws('bomb-out')));

        // Incompressible content under the same limits extracts normally.
        zip_raw($env, 'random.zip', static function (ZipArchive $z): void {
            $z->addFromString('blob.bin', random_bytes(4096));
        });
        $info = $archive->inspect('random.zip');
        Assert::true($info['safe_to_extract'], 'Incompressible data does not trip the ratio check');
        $ok = $archive->extract('random.zip', 'random-out');
        Assert::same(1, $ok['files_extracted']);
        Assert::same(4096, $ok['bytes_written']);

        // Total-ratio check: each entry stays below the ratio_check_min_bytes threshold,
        // but the combined selected size crosses it.
        $env2 = TestEnvironment::create([
            'archive' => [
                'max_compression_ratio' => 5,
                'ratio_check_min_bytes' => 1000,
            ],
        ]);
        /** @var \Assistant\Archive\ZipManager $archive2 */
        $archive2 = $env2->service('zip_manager');
        zip_raw($env2, 'total-bomb.zip', static function (ZipArchive $z): void {
            $z->addFromString('a.txt', str_repeat('B', 700) . "\n");
            $z->addFromString('b.txt', str_repeat('B', 700) . "\n");
        });
        $total = $archive2->inspect('total-bomb.zip');
        Assert::true(in_array('compression_ratio_exceeds_limit', $total['issues'], true));
        Assert::throws(fn () => $archive2->extract('total-bomb.zip', 'total-out'), ToolException::class, 'suspicious');
        Assert::false(file_exists($env2->ws('total-out')));
    },

    'enforces_entry_count_byte_and_archive_size_limits' => static function (): void {
        // Entry-count limit.
        $env = TestEnvironment::create([
            'archive' => [
                'max_extract_entries' => 2,
                'max_extract_bytes' => 8192,
                'max_extract_file_bytes' => 8192,
            ],
        ]);
        $archive = $env->service('zip_manager');
        zip_raw($env, 'three.zip', static function (ZipArchive $z): void {
            $z->addFromString('one.txt', 'one');
            $z->addFromString('two.txt', 'two');
            $z->addFromString('three.txt', 'three');
        });
        $info = $archive->inspect('three.zip');
        Assert::false($info['safe_to_extract']);
        Assert::true(in_array('entry_count_exceeds_extract_limit', $info['issues'], true));
        Assert::throws(fn () => $archive->extract('three.zip', 'out'), ToolException::class, 'max_extract_entries');
        Assert::false(file_exists($env->ws('out')));

        // Per-file limit.
        $env2 = TestEnvironment::create([
            'archive' => [
                'max_extract_file_bytes' => 1024,
                'max_extract_bytes' => 4096,
                'max_extract_entries' => 10,
            ],
        ]);
        $archive2 = $env2->service('zip_manager');
        zip_raw($env2, 'bigfile.zip', static function (ZipArchive $z): void {
            $z->addFromString('big.bin', random_bytes(1500));
        });
        $info2 = $archive2->inspect('bigfile.zip');
        Assert::true(in_array('uncompressed_size_exceeds_extract_limit', $info2['issues'], true) || $info2['safe_to_extract'], 'inspect reports limits consistently');
        Assert::throws(fn () => $archive2->extract('bigfile.zip', 'out'), ToolException::class, 'max_extract_file_bytes');
        Assert::false(file_exists($env2->ws('out')));

        // Total uncompressed limit (each file fits, the sum does not).
        $env3 = TestEnvironment::create([
            'archive' => [
                'max_extract_file_bytes' => 2048,
                'max_extract_bytes' => 2048,
                'max_extract_entries' => 10,
            ],
        ]);
        $archive3 = $env3->service('zip_manager');
        zip_raw($env3, 'total.zip', static function (ZipArchive $z): void {
            $z->addFromString('a.bin', random_bytes(1400));
            $z->addFromString('b.bin', random_bytes(1400));
        });
        Assert::throws(fn () => $archive3->extract('total.zip', 'out'), ToolException::class, 'Selected uncompressed size');
        Assert::false(file_exists($env3->ws('out')));

        // Archive entry count limit at open time.
        $env4 = TestEnvironment::create(['archive' => ['max_archive_entries' => 2]]);
        $archive4 = $env4->service('zip_manager');
        zip_raw($env4, 'many.zip', static function (ZipArchive $z): void {
            for ($i = 0; $i < 3; $i++) {
                $z->addFromString("f$i.txt", "x$i");
            }
        });
        Assert::throws(fn () => $archive4->list('many.zip'), ToolException::class, 'max_archive_entries');
        Assert::throws(fn () => $archive4->inspect('many.zip'), ToolException::class, 'max_archive_entries');
        Assert::throws(fn () => $archive4->extract('many.zip', 'out'), ToolException::class, 'max_archive_entries');

        // Archive size limit at open time and when creating.
        $env5 = TestEnvironment::create(['archive' => ['max_archive_bytes' => 1024]]);
        $archive5 = $env5->service('zip_manager');
        zip_raw($env5, 'large.zip', static function (ZipArchive $z, bool $store): void {
            $z->addFromString('payload.bin', random_bytes(2048));
            $z->setCompressionName('payload.bin', ZipArchive::CM_STORE);
        });
        Assert::true(filesize($env5->ws('large.zip')) > 1024);
        Assert::throws(fn () => $archive5->inspect('large.zip'), ToolException::class, 'max_archive_bytes');
        Assert::throws(fn () => $archive5->extract('large.zip', 'out'), ToolException::class, 'max_archive_bytes');
        $env5->put('payload.bin', random_bytes(2048));
        Assert::throws(fn () => $archive5->create('created.zip', ['payload.bin'], 0), ToolException::class, 'Resulting archive exceeds');
        Assert::false(file_exists($env5->ws('created.zip')));
        Assert::same([], glob($env5->ws() . '/.created.zip.tmp.*') ?: [], 'Oversized archive temp file is removed');
    },

    'rolls_back_partial_extraction_on_failure' => static function (): void {
        // Time limit reached after the preflight: created directories are rolled back.
        $env = TestEnvironment::create(['limits' => ['max_execution_seconds' => 1]]);
        $archive = $env->service('zip_manager');
        zip_raw($env, 'roll.zip', static function (ZipArchive $z): void {
            $z->addFromString('nested/', '');
            $z->addFromString('nested/a.txt', 'alpha');
        });
        $previous = $_SERVER['REQUEST_TIME_FLOAT'] ?? null;
        $_SERVER['REQUEST_TIME_FLOAT'] = microtime(true) - 60;
        try {
            Assert::throws(fn () => $archive->extract('roll.zip', 'fresh-roll'), ToolException::class, 'execution time limit');
        } finally {
            if ($previous === null) {
                unset($_SERVER['REQUEST_TIME_FLOAT']);
            } else {
                $_SERVER['REQUEST_TIME_FLOAT'] = $previous;
            }
        }
        Assert::false(file_exists($env->ws('fresh-roll')), 'Created destination directory is rolled back');

        // Windows-only: a case-colliding file/directory pair slips past the lexical preflight
        // and fails during materialization; the already extracted file must be rolled back.
        if (DIRECTORY_SEPARATOR === '\\') {
            $env2 = TestEnvironment::create();
            $archive2 = $env2->service('zip_manager');
            zip_raw($env2, 'case-clash.zip', static function (ZipArchive $z): void {
                $z->addFromString('Clash', 'i am a file');
                $z->addFromString('clash/inner.txt', 'i need a directory');
            });
            Assert::throws(fn () => $archive2->extract('case-clash.zip', 'case-out'), ToolException::class);
            Assert::false(file_exists($env2->ws('case-out')), 'Partially extracted output is removed on failure');
            Assert::false(file_exists($env2->ws('case-out/Clash')));
        }
    },

    'exposes_zip_operations_through_scoped_mcp_tools' => static function (): void {
        zip_require(class_exists(ZipArchive::class), 'ZipArchive');
        $env = TestEnvironment::create();
        zip_fixture($env);

        $created = $env->tool('zip_create', ['archive' => 'via-tool.zip', 'sources' => ['a.txt', 'dir']]);
        Assert::same(3, $created['files_added']);
        $listed = $env->tool('zip_list', ['archive' => 'via-tool.zip']);
        Assert::same(5, $listed['total']);
        $inspected = $env->tool('zip_inspect', ['archive' => 'via-tool.zip']);
        Assert::same(3, $inspected['file_entries']);
        $env->put('extra.txt', 'extra');
        $added = $env->tool('zip_add', ['archive' => 'via-tool.zip', 'sources' => ['extra.txt']]);
        Assert::same(1, $added['entries_added']);
        $extracted = $env->tool('zip_extract', ['archive' => 'via-tool.zip', 'destination' => 'tool-out']);
        Assert::same(4, $extracted['files_extracted']);
        Assert::same('alpha', $env->get('tool-out/a.txt'));
        $deleted = $env->tool('delete_archive', ['archive' => 'via-tool.zip']);
        Assert::true($deleted['deleted']);

        // Scope enforcement: archive mutation tools need write+archive, deletion also needs delete.
        $readerToken = 'zip-reader-token-0123456789';
        $restricted = TestEnvironment::create([
            'auth' => [
                'tokens' => [
                    [
                        'id' => 'archive-reader',
                        'token_sha256' => hash('sha256', $readerToken),
                        'scopes' => ['read', 'archive'],
                    ],
                ],
            ],
        ]);
        $restricted->put('a.txt', 'alpha');
        $mcp = new TestMcp($restricted, $readerToken);

        // Read-only archive tools are visible and usable.
        $visible = array_column($mcp->toolsList(), 'name');
        foreach (['zip_list', 'zip_inspect'] as $allowed) {
            Assert::true(in_array($allowed, $visible, true), $allowed . ' is visible to a read+archive token');
        }
        foreach (['zip_create', 'zip_add', 'zip_extract', 'delete_archive', 'delete_file', 'write_file'] as $hidden) {
            Assert::false(in_array($hidden, $visible, true), $hidden . ' must not be visible to a read+archive token');
        }
        $call = static function (string $name, array $arguments) use ($mcp): array {
            return test_json($mcp->modern('tools/call', ['name' => $name, 'arguments' => $arguments]), 'tools/call ' . $name);
        };

        // zip_create requires the write scope in addition to archive.
        $deniedCreate = $call('zip_create', ['archive' => 'x.zip', 'sources' => ['a.txt']]);
        Assert::same(-32602, $deniedCreate['error']['code'] ?? null, 'Calling an unauthorized tool is rejected as an unknown tool');
        // delete_archive requires delete in addition to archive.
        $env->put('readme.txt', 'x');
        $archive = $env->service('zip_manager');
        $archive->create('existing.zip', ['readme.txt']);
        $restricted->put('existing.zip', (string) file_get_contents($env->ws('existing.zip')));
        $deniedDelete = $call('delete_archive', ['archive' => 'existing.zip']);
        Assert::same(-32602, $deniedDelete['error']['code'] ?? null);
        Assert::true(is_file($restricted->ws('existing.zip')), 'Unauthorized deletion leaves the archive untouched');
        // Listing works through MCP for the same token.
        $listed = $call('zip_list', ['archive' => 'existing.zip']);
        Assert::false($listed['result']['isError'] ?? false);
        Assert::contains('readme.txt', $listed['result']['content'][0]['text']);
    },
];
