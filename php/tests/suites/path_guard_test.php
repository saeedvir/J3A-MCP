<?php

declare(strict_types=1);

use Assistant\Core\Config;
use Assistant\Exception\NotFoundException;
use Assistant\Exception\PathException;
use Assistant\Logging\AuditLogger;
use Assistant\Security\PathGuard;

return [
    'resolves_relative_paths_and_normalizes_segments' => static function (): void {
        $env = TestEnvironment::create();
        $env->put('sub/file.txt', 'hello');
        /** @var PathGuard $guard */
        $guard = $env->service('path_guard');

        Assert::same($env->ws('sub/file.txt'), $guard->resolveExisting('sub/file.txt', false));
        Assert::same($env->ws('sub/file.txt'), $guard->resolveExisting('./sub//file.txt', false));
        Assert::same($env->ws('sub/file.txt'), $guard->resolveExisting('sub\\file.txt', false));
        Assert::same($env->workspace, $guard->resolveExisting('.', true));
        Assert::same($env->workspace, $guard->resolveExisting('', true));
        Assert::same('sub/file.txt', $guard->relative($env->ws('sub/file.txt')));
        Assert::same($env->ws('new-dir/new-file.txt'), $guard->resolveForWrite('new-dir/new-file.txt'));
        Assert::same($env->ws('sub/file.txt'), $guard->resolveForWrite('./sub/file.txt'));
    },

    'rejects_traversal_absolute_and_malformed_paths' => static function (): void {
        $env = TestEnvironment::create();
        $env->put('sub/file.txt', 'hello');
        /** @var PathGuard $guard */
        $guard = $env->service('path_guard');
        $bad = [
            '..',
            '../outside/secret.txt',
            'sub/../../outside/secret.txt',
            'sub/../sub/file.txt',
            '..\\outside\\secret.txt',
            '/etc/passwd',
            '/',
            'C:/Windows/win.ini',
            'C:relative.txt',
            '\\\\server\\share\\file.txt',
            "sub/file\0.txt",
            'sub/stream.txt:ads',
            "sub/\x01control.txt",
        ];
        if (DIRECTORY_SEPARATOR === '\\') {
            $bad[] = 'CON';
            $bad[] = 'sub/NUL.txt';
            $bad[] = 'sub/trailing-dot.';
        }
        foreach ($bad as $path) {
            Assert::throws(fn () => $guard->resolveExisting($path, true), PathException::class, '', 'resolveExisting(' . json_encode($path) . ')');
            Assert::throws(fn () => $guard->resolveForWrite($path, true), PathException::class, '', 'resolveForWrite(' . json_encode($path) . ')');
            Assert::throws(fn () => $guard->resolveEntry($path, true), PathException::class, '', 'resolveEntry(' . json_encode($path) . ')');
        }

        $audit = $env->readLog('audit.log');
        Assert::contains('path.rejected', $audit);
        $lines = array_values(array_filter(explode("\n", trim($audit))));
        Assert::true(count($lines) >= count($bad), 'Every rejected path must be audited');
        foreach ($lines as $line) {
            $record = json_decode($line, true, 64, JSON_THROW_ON_ERROR);
            Assert::same('security.violation', $record['event']);
            Assert::same('path.rejected', $record['context']['type']);
        }
    },

    'missing_paths_report_not_found_and_root_is_guarded' => static function (): void {
        $env = TestEnvironment::create();
        $env->put('sub/file.txt', 'hello');
        /** @var PathGuard $guard */
        $guard = $env->service('path_guard');

        Assert::throws(fn () => $guard->resolveExisting('nope.txt', true), NotFoundException::class, 'Path not found');
        Assert::throws(fn () => $guard->resolveExisting('missing/dir/file.txt', true), NotFoundException::class);
        Assert::throws(fn () => $guard->resolveEntry('nope.txt', true), NotFoundException::class);
        Assert::throws(fn () => $guard->resolveExisting('.', false), PathException::class, 'root is not allowed');
        Assert::throws(fn () => $guard->resolveForWrite('.', false), PathException::class);
        Assert::throws(fn () => $guard->resolveEntry('.', false), PathException::class);
        Assert::throws(fn () => $guard->resolveForWrite('sub/file.txt/child.txt'), PathException::class, 'not a directory');
    },

    'denies_sensitive_file_patterns' => static function (): void {
        $env = TestEnvironment::create();
        $guard = $env->service('path_guard');
        foreach (['.env', '.env.local', 'keys/server.pem', 'keys/private.key', '.assistant-config', 'nested/.env'] as $path) {
            Assert::true($guard->isDeniedRelative($path), $path . ' must be denied');
            if (in_array($path, ['.env', '.env.local', 'keys/server.pem'], true)) {
                $env->put($path, 'secret');
            }
        }
        Assert::false($guard->isDeniedRelative('environment.md'));
        Assert::false($guard->isDeniedRelative('keys/notes.txt'));
        Assert::false($guard->isDeniedRelative('.'));
        Assert::false($guard->isDeniedRelative('src/Env.php'));

        $env->put('environment.md', 'ok');
        $env->put('keys/notes.txt', 'ok');
        Assert::notThrows(fn () => $guard->resolveExisting('environment.md', false));
        Assert::notThrows(fn () => $guard->resolveExisting('keys/notes.txt', false));
        Assert::notThrows(fn () => $guard->resolveForWrite('keys/readme.pub'));

        Assert::throws(fn () => $guard->resolveExisting('.env', false), PathException::class, 'Access denied');
        Assert::throws(fn () => $guard->resolveExisting('keys/server.pem', false), PathException::class, 'Access denied');
        Assert::throws(fn () => $guard->resolveForWrite('nested/.env'), PathException::class, 'Access denied');
        Assert::throws(fn () => $guard->resolveForWrite('.assistant-config'), PathException::class, 'Access denied');
        Assert::true($guard->isDeniedRelative('keys/server.pem'), 'keys/server.pem must be denied');
        Assert::throws(fn () => $guard->resolveForWrite('keys/new.key'), PathException::class, 'Access denied');
        $env->put('keys/readme.pub', 'public key');
        Assert::notThrows(fn () => $guard->resolveExisting('keys/readme.pub', false));
        Assert::notThrows(fn () => $guard->resolveExisting('keys', false), null, null, 'The parent directory itself is not denied, only matching entries');
    },

    'blocks_symlink_escapes_from_the_workspace' => static function (): void {
        $env = TestEnvironment::create();
        file_put_contents($env->root . '/outside/secret.txt', 'top secret');
        $linked = @symlink($env->root . '/outside', $env->ws('link-out'));
        if ($linked === false) {
            return; // Platform without symlink permission: nothing to verify.
        }
        @symlink($env->ws('sub'), $env->ws('link-in'));
        @symlink($env->root . '/outside/secret.txt', $env->ws('secret-link.txt'));
        @symlink($env->ws('sub'), $env->ws('link-abs'));
        $env->put('sub/file.txt', 'inside');

        $guard = $env->service('path_guard');

        Assert::throws(fn () => $guard->resolveExisting('link-out', true), PathException::class, 'outside the workspace');
        Assert::throws(fn () => $guard->resolveExisting('link-out/secret.txt', true), PathException::class, 'outside the workspace');
        Assert::throws(fn () => $guard->resolveExisting('secret-link.txt', true), PathException::class, 'outside the workspace');
        Assert::throws(fn () => $guard->resolveForWrite('link-out/evil.txt'), PathException::class, 'outside the workspace');
        Assert::throws(fn () => $guard->resolveForWrite('link-out/new-dir/evil.txt'), PathException::class, 'outside the workspace');
        Assert::throws(fn () => $guard->resolveEntry('link-out/secret.txt', true), PathException::class, 'outside the workspace');

        // Symlinks that stay inside the workspace are transparent for reads.
        Assert::same($env->ws('sub/file.txt'), $guard->resolveExisting('link-in/file.txt', false));
        Assert::same($env->ws('sub/file.txt'), $guard->resolveExisting('link-abs/file.txt', false));
        Assert::same($env->ws('link-abs'), $guard->resolveEntry('link-abs', false), 'Deleting the link itself is allowed');

        $audit = $env->readLog('audit.log');
        Assert::contains('path.outside_workspace', $audit);
        Assert::false(file_exists($env->root . '/outside/evil.txt'), 'Nothing may be written outside the workspace');
    },

    'rejects_writing_through_a_final_symlink' => static function (): void {
        $env = TestEnvironment::create();
        $env->put('sub/file.txt', 'original');
        if (@symlink($env->ws('sub/file.txt'), $env->ws('alias.txt')) === false) {
            return;
        }
        $guard = $env->service('path_guard');
        Assert::same($env->ws('sub/file.txt'), $guard->resolveExisting('alias.txt', false), 'Reads follow in-workspace symlinks');
        Assert::throws(fn () => $guard->resolveForWrite('alias.txt'), PathException::class, 'symbolic link');
        Assert::same($env->ws('alias.txt'), $guard->resolveEntry('alias.txt', false), 'The link entry itself can be deleted');
        Assert::contains('path.symlink_write', $env->readLog('audit.log'));
    },

    'protects_configuration_log_and_cache_files_even_inside_the_workspace' => static function (): void {
        $env = TestEnvironment::create();
        $data = json_decode((string) file_get_contents($env->configPath), true, 64, JSON_THROW_ON_ERROR);
        $data['workspace']['root'] = $env->workspace;
        $data['storage']['cache_directory'] = $env->ws('.internal/cache');
        $data['logging']['directory'] = $env->ws('.internal/logs');
        $variantPath = $env->ws('protected-config.json');
        file_put_contents($variantPath, json_encode($data, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        $config = Config::load($variantPath, $env->root);
        $guard = new PathGuard($config, new AuditLogger($env->service('logger')));
        $env->put('.internal/logs/app.log', '{"event":"x"}');
        $env->put('.internal/cache/data.json', '{}');

        Assert::same(str_replace('\\', '/', (string) realpath($variantPath)), $guard->protectedPaths()[0] ?? null);
        Assert::throws(fn () => $guard->resolveExisting('protected-config.json', false), PathException::class, 'protected');
        Assert::throws(fn () => $guard->resolveForWrite('protected-config.json'), PathException::class, 'protected');
        Assert::throws(fn () => $guard->resolveExisting('.internal/logs/app.log', false), PathException::class, 'protected');
        Assert::throws(fn () => $guard->resolveForWrite('.internal/logs/app.log'), PathException::class, 'protected');
        Assert::throws(fn () => $guard->resolveForWrite('.internal/logs/new.log'), PathException::class, 'protected');
        Assert::throws(fn () => $guard->resolveExisting('.internal/cache/data.json', false), PathException::class, 'protected');
        Assert::throws(fn () => $guard->resolveEntry('.internal/cache/data.json', false), PathException::class, 'protected');
        Assert::throws(fn () => $guard->resolveForWrite('.internal/cache/ratelimit/x.json'), PathException::class, 'protected');
        // Normal workspace files remain accessible.
        $env->put('notes.txt', 'ok');
        Assert::notThrows(fn () => $guard->resolveExisting('notes.txt', false));
    },
];
