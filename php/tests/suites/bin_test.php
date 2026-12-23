<?php

declare(strict_types=1);

/**
 * CLI doctor checks. Runs the real bin/assistant.php in a nested PHP process so
 * the JSON contract (exit codes, check names/severities) is exercised end-to-end.
 */

if (!function_exists('doctor_json')) {
    /**
     * Run `bin/assistant.php doctor --config=<path> --json` and return [exitCode, decodedJson].
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    function doctor_json(string $configPath): array
    {
        $cmd = [PHP_BINARY, str_replace('\\', '/', dirname(__DIR__, 2) . '/bin/assistant.php'), 'doctor', '--config=' . $configPath, '--json'];
        $process = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new TestFailure('Unable to start the CLI doctor process.');
        }
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);
        return [$code, json_decode($output, true)];
    }
}

if (!function_exists('doctor_check')) {
    /** @param array<string, mixed> $json */
    function doctor_check(array $json, string $name): ?array
    {
        foreach (($json['checks'] ?? []) as $check) {
            if (is_array($check) && ($check['name'] ?? null) === $name) {
                return $check;
            }
        }
        return null;
    }
}

return [
    'doctor_warns_while_config_ui_default_password_is_active' => static function (): void {
        $env = TestEnvironment::create();
        [$code, $json] = doctor_json($env->configPath);
        Assert::same(0, $code, 'Default admin password warning is recommended-level, not fatal');
        $check = doctor_check($json, 'admin.password');
        Assert::true($check !== null, 'admin.password check is present');
        Assert::false($check['ok']);
        Assert::same('recommended', $check['severity']);
        Assert::contains('/config-mcp', $check['detail']);
        Assert::contains('admin/admin', $check['detail']);

        $custom = TestEnvironment::create([
            'admin' => ['password_hash' => password_hash('long-enough-admin-pass', PASSWORD_DEFAULT)],
        ]);
        [$code2, $json2] = doctor_json($custom->configPath);
        Assert::same(0, $code2);
        $check2 = doctor_check($json2, 'admin.password');
        Assert::true($check2 !== null && $check2['ok']);
        Assert::same('info', $check2['severity']);
        Assert::notContains('long-enough-admin-pass', json_encode($json2) ?: '');
    },

    'doctor_warns_when_enabled_permission_has_no_token_scope' => static function (): void {
        // Default permissions (all four on) but a token that only grants read+write:
        // `delete` and `archive` are enabled yet unreachable -> warning, exit code still 0.
        $env = TestEnvironment::create([
            'auth' => [
                'tokens' => [
                    ['id' => 'rw-only', 'token_sha256' => hash('sha256', 'mcp_doctor_fixture'), 'scopes' => ['read', 'write']],
                ],
            ],
        ]);
        [$code, $json] = doctor_json($env->configPath);
        Assert::same(0, $code, 'A recommended-level warning must not fail doctor');
        $check = doctor_check($json, 'permissions.token-coverage');
        Assert::true($check !== null, 'permissions.token-coverage check is present');
        Assert::false($check['ok'], 'check reports the gap');
        Assert::same('recommended', $check['severity']);
        Assert::contains('permissions.archive', $check['detail']);
        Assert::contains('permissions.delete', $check['detail']);
        Assert::notContains('permissions.write', $check['detail']);
        Assert::notContains('permissions.read', $check['detail']);
    },

    'doctor_silent_when_every_enabled_permission_is_covered' => static function (): void {
        // Default environment: token `full` grants all four scopes and all permissions are on.
        $env = TestEnvironment::create();
        [$code, $json] = doctor_json($env->configPath);
        Assert::same(0, $code);
        $check = doctor_check($json, 'permissions.token-coverage');
        Assert::true($check !== null, 'permissions.token-coverage check is present');
        Assert::true($check['ok'], 'no warning when coverage is complete');
        Assert::same('info', $check['severity']);
    },

    'doctor_ok_when_uncovered_permissions_are_disabled' => static function (): void {
        // User-style config: archive/delete disabled, token only read+write -> nothing to warn about.
        $env = TestEnvironment::create([
            'permissions' => ['read' => true, 'write' => true, 'delete' => false, 'archive' => false],
        ]);
        [$code, $json] = doctor_json($env->configPath);
        Assert::same(0, $code);
        $check = doctor_check($json, 'permissions.token-coverage');
        Assert::true($check !== null);
        Assert::true($check['ok'], 'disabled permissions do not warn');
    },

    'doctor_checks_enabled_database_module_and_its_scope_coverage' => static function (): void {
        $env = DbTestEnv::create(['database' => ['secret' => '']]);
        [$code, $json] = doctor_json($env->configPath);
        Assert::same(0, $code, 'Recommended-level database warnings must not fail doctor');

        $connections = doctor_check($json, 'database.connections');
        Assert::true($connections !== null && $connections['ok'], 'configured sqlite connections have available PDO drivers');
        Assert::contains('2 enabled connection', $connections['detail']);

        $secret = doctor_check($json, 'database.secret');
        Assert::true($secret !== null);
        Assert::same('recommended', $secret['severity']);
        Assert::false($secret['ok'], 'empty database.secret produces a warning, not a failure');

        Assert::true(doctor_check($json, 'database.permissions') !== null);
        Assert::true(doctor_check($json, 'database.confirmations') !== null);
        Assert::true(doctor_check($json, 'database.export_directory') !== null);

        $coverage = doctor_check($json, 'permissions.token-coverage');
        Assert::true($coverage !== null && $coverage['ok'], 'the full token covers every enabled database scope');

        $module = doctor_check($json, 'module.server_info');
        Assert::true($module !== null && $module['ok']);
        Assert::contains('php_ini_file_read=off', $module['detail']);

        // Without any database scope on the token, the coverage check names the database permission.
        $noDbToken = DbTestEnv::create([
            'auth' => ['tokens' => [[
                'id' => 'fs-only',
                'token_sha256' => hash('sha256', 'mcp_db_doctor_fixture_tok'),
                'scopes' => ['read', 'write'],
            ]]],
        ]);
        [$code2, $json2] = doctor_json($noDbToken->configPath);
        Assert::same(0, $code2);
        $cov2 = doctor_check($json2, 'permissions.token-coverage');
        Assert::true($cov2 !== null && !$cov2['ok']);
        Assert::contains('permissions.database.read', $cov2['detail']);
        Assert::contains('db_read', $cov2['detail']);
    },
];
