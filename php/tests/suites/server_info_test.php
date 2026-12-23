<?php

declare(strict_types=1);

/**
 * Server information & diagnostics module: scope/module gating, detected vs unknown
 * values, native-only detection, php.ini gating and redaction, and database_info.
 */

function si_fail(TestEnvironment $env, string $token, string $tool, array $args): string
{
    try {
        $env->tool($tool, $args, $token);
    } catch (TestFailure $e) {
        return $e->getMessage();
    }
    throw new TestFailure('Expected tool failure for ' . $tool . ', but it succeeded.');
}

function si_tool_names(TestEnvironment $env, string $token): array
{
    $client = new TestMcp($env, $token);
    return array_map(static fn (array $t): string => (string) $t['name'], $client->toolsList());
}

const SI_TOOLS = [
    'server_get_info',
    'server_get_web_server_info',
    'server_get_php_info',
    'server_get_php_config',
    'server_check_capabilities',
    'server_get_database_info',
];

return [
    'server_tools_require_server_info_scope_and_can_be_disabled' => static function (): void {
        // A token holding only server_info sees exactly the 6 diagnostics tools.
        $only = 'mcp_server_only_token';
        $env = TestEnvironment::create([
            'auth' => ['tokens' => [[
                'id' => 'server-only',
                'token_sha256' => hash('sha256', $only),
                'scopes' => ['server_info'],
            ]]],
        ]);
        $names = si_tool_names($env, $only);
        sort($names);
        $expected = SI_TOOLS;
        sort($expected);
        Assert::same($expected, $names, 'server_info token should see exactly the 6 diagnostics tools');
        Assert::same(true, $env->tool('server_check_capabilities', [], $only)['capabilities']['pdo'] ?? false);

        // Tokens without the scope never see the tools, and cannot call them.
        $dbEnv = DbTestEnv::create();
        $ro = si_tool_names($dbEnv, DbTestEnv::TOKEN_RO);
        foreach (SI_TOOLS as $t) {
            Assert::false(in_array($t, $ro, true), "db_read token must not see {$t}");
        }
        $msg = si_fail($dbEnv, DbTestEnv::TOKEN_RO, 'server_get_info', []);
        Assert::contains('Unknown tool', $msg);

        // modules.server_info=false removes the tools from the registry.
        $moduleOff = DbTestEnv::create(['modules' => ['server_info' => false]]);
        $offNames = si_tool_names($moduleOff, DbTestEnv::TOKEN_FULL);
        foreach (SI_TOOLS as $t) {
            Assert::false(in_array($t, $offNames, true), "{$t} must be hidden when modules.server_info is false");
        }
        $msg = si_fail($moduleOff, DbTestEnv::TOKEN_FULL, 'server_get_info', []);
        Assert::contains('Unknown tool', $msg);

        // permissions.server_info.enabled=false makes the scope ineffective.
        $permOff = DbTestEnv::create(['permissions' => ['server_info' => ['enabled' => false]]]);
        $permNames = si_tool_names($permOff, DbTestEnv::TOKEN_FULL);
        foreach (SI_TOOLS as $t) {
            Assert::false(in_array($t, $permNames, true), "{$t} must be hidden when permissions.server_info.enabled is false");
        }
        $msg = si_fail($permOff, DbTestEnv::TOKEN_FULL, 'server_get_info', []);
        Assert::contains('Unknown tool', $msg);

        // Fine-grained switches are enforced at execution time with a clear message.
        $generalOff = DbTestEnv::create([
            'permissions' => ['server_info' => ['general' => false, 'web_server_info' => false]],
        ]);
        $msg = si_fail($generalOff, DbTestEnv::TOKEN_FULL, 'server_get_info', []);
        Assert::contains('permissions.server_info.general', $msg);
        $msg = si_fail($generalOff, DbTestEnv::TOKEN_FULL, 'server_check_capabilities', []);
        Assert::contains('permissions.server_info.general', $msg);
        $msg = si_fail($generalOff, DbTestEnv::TOKEN_FULL, 'server_get_web_server_info', []);
        Assert::contains('permissions.server_info.web_server_info', $msg);
        // Other capabilities remain available.
        Assert::same(PHP_VERSION, $generalOff->tool('server_get_php_info', [], DbTestEnv::TOKEN_FULL)['php']['version']);
    },

    'general_and_php_info_report_detected_runtime_values' => static function (): void {
        $env = DbTestEnv::create();
        $t = DbTestEnv::TOKEN_FULL;

        $general = $env->tool('server_get_info', [], $t);
        $osFamily = defined('PHP_OS_FAMILY') ? PHP_OS_FAMILY : 'unknown';
        Assert::same($osFamily, $general['operating_system']['family']);
        Assert::same(true, $general['operating_system']['detected']);
        Assert::same(null, $general['operating_system']['note']);
        Assert::same(PHP_VERSION, $general['php']['version']);
        Assert::same(PHP_VERSION_ID, $general['php']['version_id']);
        Assert::same(php_sapi_name(), $general['php']['sapi']);
        Assert::same(date_default_timezone_get(), $general['timezone']);
        Assert::matches('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', (string) $general['server_time']);
        // Hostname is off by default and reported as null with a reason, never guessed.
        Assert::same(null, $general['hostname']);
        Assert::contains('hostname', (string) $general['hostname_note']);
        foreach (['pdo', 'zip', 'openssl', 'mbstring'] as $ext) {
            Assert::true(is_bool($general['capabilities'][$ext]), 'capabilities.' . $ext . ' must be a boolean');
        }
        // Detected values are consistent with the CLI runner; nothing is guessed.
        Assert::same('cli', $general['execution_environment']);
        Assert::same('unknown', $general['web_server']['identification']);

        // Hostname is returned only when explicitly permitted.
        $hostEnv = DbTestEnv::create(['permissions' => ['server_info' => ['hostname' => true]]]);
        $hosted = $hostEnv->tool('server_get_info', [], $t);
        if (function_exists('gethostname')) {
            Assert::true(is_string($hosted['hostname']) && $hosted['hostname'] !== '', 'hostname should be reported when permitted');
            Assert::same(null, $hosted['hostname_note']);
        } else {
            Assert::same(null, $hosted['hostname']);
        }

        $php = $env->tool('server_get_php_info', [], $t);
        Assert::same(PHP_VERSION, $php['php']['version']);
        Assert::same(PHP_VERSION_ID, $php['php']['version_id']);
        Assert::same(php_sapi_name(), $php['php']['sapi']);
        Assert::same(PHP_INT_SIZE, $php['php']['int_size']);
        Assert::same(count($php['extensions']), $php['loaded_extension_count']);
        Assert::same($php['extensions'], array_values(array_unique($php['extensions'])));
        Assert::true(in_array('json', $php['extensions'], true) || in_array('JSON', $php['extensions'], true));
        Assert::true(is_array($php['pdo_drivers']));
        Assert::true(is_array($php['zend_extensions']));
        Assert::true(is_array($php['extension_status']['available']));
        Assert::true(is_array($php['extension_status']['unavailable']));
        Assert::same(
            count($php['extension_status']['available']) + count($php['extension_status']['unavailable']),
            15,
            'every curated extension is classified as available or unavailable'
        );
        foreach (['max_execution_time', 'memory_limit', 'upload_max_filesize', 'post_max_size', 'max_input_vars'] as $limit) {
            Assert::true(array_key_exists($limit, $php['limits']), 'limits.' . $limit . ' missing');
        }
        Assert::true(is_array($php['capabilities']['functions']));
        // No phpinfo() HTML or raw configuration dump is exposed.
        $encoded = json_encode($php);
        Assert::notContains('<html', strtolower((string) $encoded));
        Assert::notContains('phpinfo', strtolower((string) $encoded));
    },

    'web_server_and_capabilities_report_unknowns_without_guessing' => static function (): void {
        $env = DbTestEnv::create();
        $t = DbTestEnv::TOKEN_FULL;

        $original = $_SERVER['SERVER_SOFTWARE'] ?? null;
        try {
            // CLI SAPI: never guessed as a web server, even when a server variable
            // claims otherwise (SERVER_SOFTWARE is not a client header, but the
            // detector must still refuse to guess under CLI).
            $_SERVER['SERVER_SOFTWARE'] = 'nginx/1.24.0';
            $web = $env->tool('server_get_web_server_info', [], $t);
            Assert::same('unknown', $web['identification']);
            Assert::same('none', $web['confidence']);
            Assert::true(is_string($web['note']) && $web['note'] !== '');
            Assert::same('nginx/1.24.0', $web['software_reported']);
            Assert::same(php_sapi_name(), $web['sapi']);
            Assert::same('cli', $web['execution_mode']);

            unset($_SERVER['SERVER_SOFTWARE']);
            $web2 = $env->tool('server_get_web_server_info', [], $t);
            Assert::same('unknown', $web2['identification']);
            Assert::same(null, $web2['software_reported']);
            Assert::same(null, $web2['gateway_interface']);
        } finally {
            if ($original === null) {
                unset($_SERVER['SERVER_SOFTWARE']);
            } else {
                $_SERVER['SERVER_SOFTWARE'] = $original;
            }
        }

        $caps = $env->tool('server_check_capabilities', [], $t);
        Assert::same(PHP_VERSION, $caps['php_version']);
        Assert::same(defined('PHP_OS_FAMILY') ? PHP_OS_FAMILY : 'unknown', $caps['operating_system']);
        Assert::same('unknown', $caps['web_server']);
        Assert::true(is_bool($caps['capabilities']['pdo']));
        Assert::true(is_array($caps['capabilities']['pdo_drivers']));
        Assert::true(is_array($caps['capabilities']['pdo_drivers']));
        foreach (['shell_exec', 'exec', 'system', 'passthru', 'proc_open', 'popen'] as $fn) {
            Assert::true(array_key_exists($fn, $caps['functions']), 'functions.' . $fn . ' missing');
            Assert::true(is_bool($caps['functions'][$fn]), 'function availability must be a boolean');
        }
        // Limitations are derived from detection only and are strings.
        Assert::true(is_array($caps['limitations']));
        foreach ($caps['limitations'] as $limitation) {
            Assert::true(is_string($limitation) && $limitation !== '');
        }
    },

    'php_config_inspects_directives_and_gates_ini_file_read_with_redaction' => static function (): void {
        $env = DbTestEnv::create();
        $t = DbTestEnv::TOKEN_FULL;

        $default = $env->tool('server_get_php_config', [], $t);
        Assert::true(array_key_exists('directives', $default['php_config']));
        Assert::true(array_key_exists('loaded_file', $default['php_config']));
        Assert::true(is_array($default['php_config']['scanned_files']));
        $dirs = $default['php_config']['directives'];
        foreach (['memory_limit', 'max_execution_time', 'date.timezone', 'allow_url_fopen', 'open_basedir'] as $name) {
            Assert::true(array_key_exists($name, $dirs), 'recommended directive missing: ' . $name);
            Assert::true(array_key_exists('value', $dirs[$name]));
            Assert::same(null, $dirs[$name]['runtime_modifiable'], 'not observable by PHP, reported null');
        }
        Assert::same(ini_get('memory_limit'), $dirs['memory_limit']['value']);
        Assert::false(array_key_exists('ini_file', $default), 'ini file must not be returned by default');

        // Explicit directive selection limits the output to those names.
        $custom = $env->tool('server_get_php_config', ['directives' => ['memory_limit', 'allow_url_fopen', 'zz_missing_directive']], $t);
        Assert::same(['memory_limit', 'allow_url_fopen', 'zz_missing_directive'], array_keys($custom['php_config']['directives']));
        Assert::same(ini_get('memory_limit'), $custom['php_config']['directives']['memory_limit']['value']);
        Assert::false($custom['php_config']['directives']['zz_missing_directive']['value'], 'unknown directive is reported as false, not guessed');

        // Unknown arguments are rejected by schema/runtime validation.
        $msg = si_fail($env, $t, 'server_get_php_config', ['path' => 'C:\\php\\php.ini']);
        Assert::true(
            str_contains($msg, 'Unknown argument') || str_contains($msg, 'unknown') || str_contains($msg, 'Additional') || str_contains($msg, 'Invalid'),
            'arbitrary paths must not be accepted: ' . $msg
        );

        // Requesting the raw ini file without the permission is refused.
        $msg = si_fail($env, $t, 'server_get_php_config', ['include_ini_file' => true]);
        Assert::contains('php_ini_file_read', $msg);

        // With the permission, the file PHP itself reports is returned, redacted.
        $allowed = DbTestEnv::create(['permissions' => ['server_info' => ['php_ini_file_read' => true]]]);
        $withIni = $allowed->tool('server_get_php_config', ['include_ini_file' => true], $t);
        Assert::true(isset($withIni['ini_file']) && is_array($withIni['ini_file']));
        $ini = $withIni['ini_file'];
        if (isset($ini['content'])) {
            Assert::true(is_int($ini['line_count']) && $ini['line_count'] > 0);
            Assert::true(isset($ini['file']) && $ini['file'] === php_ini_loaded_file());
            $sensitive = '/\b(password|passwd|secret|api[_-]?key|token|auth|credential|private[_-]?key|ssl[_-]?cert)\s*=/i';
            $lines = explode("\n", (string) $ini['content']);
            $matched = 0;
            foreach ($lines as $line) {
                if (preg_match($sensitive, $line) === 1) {
                    $matched++;
                    Assert::true(str_ends_with(trim($line), '= [redacted]'), 'sensitive ini line was not redacted: ' . $line);
                }
            }
            Assert::same($ini['redacted_lines'], $matched, 'redacted_lines must match the redacted lines in content');
        } else {
            // No loaded php.ini file in this runtime: reported with a note, not an error.
            Assert::true(isset($ini['note']) && is_string($ini['note']));
        }
    },

    'php_config_scanned_files_parses_ini_scanned_files_string_or_false' => static function (): void {
        $method = new ReflectionMethod(Assistant\Server\PhpConfigInspector::class, 'parseScannedFiles');
        $method->setAccessible(true);
        Assert::same([], $method->invoke(null, false));
        Assert::same([], $method->invoke(null, ''));
        Assert::same([], $method->invoke(null, "  \n "));
        Assert::same(['/a/php.ini'], $method->invoke(null, '/a/php.ini'));
        Assert::same(['/a/one.ini', '/b/two.ini'], $method->invoke(null, " /a/one.ini,\n/b/two.ini \n"));
    },

    'database_info_reports_connections_without_credentials_and_skips_when_disabled' => static function (): void {
        $env = DbTestEnv::create();
        $t = DbTestEnv::TOKEN_FULL;

        $info = $env->tool('server_get_database_info', [], $t);
        Assert::same(true, $info['module_enabled']);
        Assert::count(2, $info['databases']);
        $byName = [];
        foreach ($info['databases'] as $entry) {
            $byName[(string) $entry['name']] = $entry;
        }
        Assert::true(isset($byName['test'], $byName['readonly']));
        Assert::same('connected', $byName['test']['status']);
        Assert::same('sqlite', $byName['test']['driver']);
        Assert::same('SQLite', $byName['test']['engine']);
        Assert::same('connected', $byName['test']['connection_status']);
        Assert::same('UTF-8', $byName['test']['charset']);
        Assert::same('connected', $byName['readonly']['status']);
        Assert::same('sqlite', $byName['readonly']['driver']);

        // Only curated fields; credentials and secrets never appear.
        $encoded = (string) json_encode($info);
        foreach (['password', 'username', 'passwd', 'test-confirmation-secret', 'secret'] as $needle) {
            Assert::notContains($needle, strtolower($encoded), 'database info must not expose ' . $needle);
        }
        Assert::false(array_key_exists('permissions', $byName['test']));
        Assert::false(array_key_exists('password', $byName['test']));

        // Database module registration off: no live connection attempted, entries skipped.
        $moduleOff = DbTestEnv::create(['modules' => ['database' => false]]);
        $skipped = $moduleOff->tool('server_get_database_info', [], $t);
        Assert::same(false, $skipped['module_enabled']);
        Assert::count(2, $skipped['databases']);
        foreach ($skipped['databases'] as $entry) {
            Assert::same('skipped', $entry['status']);
            Assert::contains('disabled', (string) $entry['note']);
            Assert::false(array_key_exists('driver', $entry), 'disabled module must not probe the driver');
            Assert::false(array_key_exists('engine', $entry));
        }

        // database.enabled=false (module registered but disabled) behaves the same.
        $dbOff = DbTestEnv::create(['database' => ['enabled' => false]]);
        $skipped2 = $dbOff->tool('server_get_database_info', [], DbTestEnv::TOKEN_FULL);
        Assert::same(false, $skipped2['module_enabled']);
        foreach ($skipped2['databases'] as $entry) {
            Assert::same('skipped', $entry['status']);
        }

        // Fine-grained permission disables only this capability.
        $permOff = DbTestEnv::create(['permissions' => ['server_info' => ['database_info' => false]]]);
        $msg = si_fail($permOff, $t, 'server_get_database_info', []);
        Assert::contains('permissions.server_info.database_info', $msg);
        // Other diagnostics tools keep working.
        Assert::same(PHP_VERSION, $permOff->tool('server_get_php_info', [], $t)['php']['version']);
    },
];
