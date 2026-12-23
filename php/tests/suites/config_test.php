<?php

declare(strict_types=1);

use Assistant\Core\Config;
use Assistant\Exception\ConfigException;

if (!function_exists('config_variant')) {
    /**
     * Load a variant of the environment config after applying a mutation callback.
     *
     * @param callable(array<string, mixed>): void $mutate
     */
    function config_variant(TestEnvironment $env, callable $mutate): Config
    {
        $data = json_decode((string) file_get_contents($env->configPath), true, 64, JSON_THROW_ON_ERROR);
        $mutate($data);
        $path = $env->root . '/variant-' . bin2hex(random_bytes(4)) . '.json';
        file_put_contents($path, json_encode($data, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        return Config::load($path, $env->root);
    }
}

return [
    'loads_valid_configuration_with_defaults' => static function (): void {
        $env = TestEnvironment::create();
        $config = $env->config;
        Assert::same('Test Assistant', $config->get('app.name'));
        Assert::same('/mcp', $config->get('mcp.endpoint'));
        Assert::same(['2026-07-28', '2025-11-25', '2025-06-18', '2025-03-26'], $config->get('mcp.supported_versions'));
        Assert::same(100, $config->get('limits.pagination.default_limit'), 'Default pagination limit comes from schema defaults');
        Assert::same(500, $config->get('limits.pagination.max_limit'));
        Assert::same(200, $config->get('archive.max_compression_ratio'));
        Assert::same(120, $config->get('rate_limit.max_requests'));
        Assert::true($config->get('security.require_https') === false, 'Test override is applied');
        Assert::true(is_dir((string) $config->get('storage.cache_directory')), 'Cache dir exists');
        Assert::true(is_dir((string) $config->get('logging.directory')), 'Log dir exists');
        Assert::same(str_replace('\\', '/', (string) realpath($env->workspace)), $config->get('workspace.root'));
        Assert::same('full', $config->get('auth.tokens')[0]['id']);
        Assert::true(str_contains((string) $config->configPath(), 'config.json'));
    },

    'rejects_missing_empty_and_invalid_json' => static function (): void {
        $env = TestEnvironment::create();
        Assert::throws(static fn () => Config::load($env->root . '/does-not-exist.json', $env->root), ConfigException::class, 'not found');

        $empty = $env->root . '/empty.json';
        file_put_contents($empty, "   \n");
        Assert::throws(static fn () => Config::load($empty, $env->root), ConfigException::class, 'empty');

        $bad = $env->root . '/bad.json';
        file_put_contents($bad, '{"app": {');
        Assert::throws(static fn () => Config::load($bad, $env->root), ConfigException::class, 'not valid JSON');

        $list = $env->root . '/list.json';
        file_put_contents($list, '[1,2,3]');
        Assert::throws(static fn () => Config::load($list, $env->root), ConfigException::class, 'JSON object');
    },

    'rejects_plaintext_tokens_in_configuration' => static function (): void {
        $env = TestEnvironment::create();
        Assert::throws(
            static fn () => config_variant($env, static function (array &$d): void {
                $d['auth']['tokens'][0]['token'] = 'plaintext-secret-token-value';
            }),
            ConfigException::class,
            'plaintext "token"'
        );
    },

    'rejects_malformed_token_hash_duplicate_ids_and_unknown_scopes' => static function (): void {
        $env = TestEnvironment::create();
        Assert::throws(
            static fn () => config_variant($env, static function (array &$d): void {
                $d['auth']['tokens'][0]['token_sha256'] = 'abc123';
            }),
            ConfigException::class,
            '64-character'
        );
        Assert::throws(
            static fn () => config_variant($env, static function (array &$d): void {
                $d['auth']['tokens'][] = $d['auth']['tokens'][0];
            }),
            ConfigException::class,
            'Duplicate token id'
        );
        Assert::throws(
            static fn () => config_variant($env, static function (array &$d): void {
                $d['auth']['tokens'][0]['scopes'] = ['read', 'admin'];
            }),
            ConfigException::class,
            'unknown scope'
        );
        Assert::throws(
            static fn () => config_variant($env, static function (array &$d): void {
                $d['auth']['tokens'] = [];
            }),
            ConfigException::class,
            'non-empty list'
        );
        Assert::throws(
            static fn () => config_variant($env, static function (array &$d): void {
                unset($d['auth']);
            }),
            ConfigException::class,
            'auth'
        );
    },

    'auth_and_read_permission_cannot_be_disabled' => static function (): void {
        $env = TestEnvironment::create();
        Assert::throws(
            static fn () => config_variant($env, static function (array &$d): void {
                $d['auth']['enabled'] = false;
            }),
            ConfigException::class,
            'mandatory'
        );
        Assert::throws(
            static fn () => config_variant($env, static function (array &$d): void {
                $d['permissions']['read'] = false;
            }),
            ConfigException::class,
            'permissions.read'
        );
        // Write/delete/archive can be disabled explicitly.
        $config = config_variant($env, static function (array &$d): void {
            $d['permissions'] = ['read' => true, 'write' => false, 'delete' => false, 'archive' => false];
        });
        Assert::false($config->get('permissions.write'));
        Assert::true($config->get('permissions.read'));
    },

    'protocol_versions_require_modern_and_legacy_versions' => static function (): void {
        $env = TestEnvironment::create();
        Assert::throws(
            static fn () => config_variant($env, static function (array &$d): void {
                $d['mcp']['supported_versions'] = ['2026-07-28'];
            }),
            ConfigException::class,
            'dual-era'
        );
        Assert::throws(
            static fn () => config_variant($env, static function (array &$d): void {
                $d['mcp']['supported_versions'] = ['2025-11-25', '2025-06-18'];
            }),
            ConfigException::class,
            '2026-07-28'
        );
        Assert::throws(
            static fn () => config_variant($env, static function (array &$d): void {
                $d['mcp']['supported_versions'] = ['2026-07-28', '2030-01-01'];
            }),
            ConfigException::class,
            'unsupported protocol version'
        );
        Assert::throws(
            static fn () => config_variant($env, static function (array &$d): void {
                $d['mcp']['supported_versions'] = ['2026-07-28', '2025-11-25', '2025-11-25'];
            }),
            ConfigException::class,
            'duplicates'
        );
    },

    'validates_endpoints_transport_and_origins' => static function (): void {
        $env = TestEnvironment::create();
        Assert::throws(
            static fn () => config_variant($env, static function (array &$d): void {
                $d['mcp']['endpoint'] = 'relative/mcp';
            }),
            ConfigException::class,
            'mcp.endpoint'
        );
        Assert::throws(
            static fn () => config_variant($env, static function (array &$d): void {
                $d['mcp']['endpoint'] = '/mcp/../admin';
            }),
            ConfigException::class,
            'mcp.endpoint'
        );
        Assert::throws(
            static fn () => config_variant($env, static function (array &$d): void {
                $d['mcp']['transport'] = 'stdio';
            }),
            ConfigException::class,
            'streamable-http'
        );
        Assert::throws(
            static fn () => config_variant($env, static function (array &$d): void {
                $d['mcp']['allowed_origins'] = ['*'];
            }),
            ConfigException::class,
            'exact origins'
        );
        $config = config_variant($env, static function (array &$d): void {
            $d['mcp']['allowed_origins'] = ['https://agent.example.com'];
            $d['mcp']['endpoint'] = '/api/mcp';
            $d['diagnostics']['health_endpoint'] = '/api/health';
        });
        Assert::same(['https://agent.example.com'], $config->get('mcp.allowed_origins'));
        Assert::same('/api/mcp', $config->get('mcp.endpoint'));
    },

    'validates_workspace_root' => static function (): void {
        $env = TestEnvironment::create();
        Assert::throws(
            static fn () => config_variant($env, static function (array &$d): void {
                $d['workspace']['root'] = $d['workspace']['root'] . '/missing-directory';
            }),
            ConfigException::class,
            'does not exist'
        );
        Assert::throws(
            static fn () => config_variant($env, static function (array &$d): void {
                $d['workspace']['root'] = '/';
            }),
            ConfigException::class,
            'filesystem root'
        );
        Assert::throws(
            static fn () => config_variant($env, static function (array &$d): void {
                unset($d['workspace']);
            }),
            ConfigException::class,
            'workspace'
        );
        // Relative workspace roots resolve against the config file directory.
        $config = config_variant($env, static function (array &$d): void {
            $d['workspace']['root'] = 'workspace';
        });
        Assert::same(str_replace('\\', '/', (string) realpath($env->workspace)), $config->get('workspace.root'));
    },

    'resolves_relative_storage_paths_against_project_root' => static function (): void {
        $env = TestEnvironment::create();
        $data = json_decode((string) file_get_contents($env->configPath), true, 64, JSON_THROW_ON_ERROR);
        $data['storage']['cache_directory'] = 'storage/relative-cache';
        $data['logging']['directory'] = 'storage/relative-logs';
        $path = $env->root . '/relative.json';
        file_put_contents($path, json_encode($data, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $config = Config::load($path, $env->root);
        Assert::same(str_replace('\\', '/', (string) realpath($env->root . '/storage/relative-cache')), $config->get('storage.cache_directory'));
        Assert::same(str_replace('\\', '/', (string) realpath($env->root . '/storage/relative-logs')), $config->get('logging.directory'));
        Assert::true(is_dir((string) $config->get('storage.cache_directory')), 'Relative cache directory is created on load');
    },

    'validates_admin_password_hash_and_reserves_config_ui_endpoint' => static function (): void {
        $env = TestEnvironment::create();
        // Empty/omitted means the built-in default password is active (UI warns).
        Assert::same('', $env->config->get('admin.password_hash'));
        $custom = config_variant($env, static function (array &$d): void {
            $d['admin'] = ['password_hash' => password_hash('LongEnoughPass123!', PASSWORD_DEFAULT)];
        });
        Assert::true(password_verify('LongEnoughPass123!', (string) $custom->get('admin.password_hash')));

        // Plaintext or malformed hashes are rejected, never treated as credentials.
        foreach (['admin', 'plaintext-password', '$2y$not-a-real-hash'] as $bad) {
            Assert::throws(
                static fn () => config_variant($env, static function (array &$d) use ($bad): void {
                    $d['admin'] = ['password_hash' => $bad];
                }),
                ConfigException::class,
                'valid password_hash'
            );
        }
        Assert::throws(
            static fn () => config_variant($env, static function (array &$d): void {
                $d['admin'] = 'admin';
            }),
            ConfigException::class,
            'section "admin" must be an object'
        );

        // The fixed administration route cannot be shadowed by MCP or health endpoints.
        Assert::throws(
            static fn () => config_variant($env, static function (array &$d): void {
                $d['mcp']['endpoint'] = '/config-mcp';
            }),
            ConfigException::class,
            '/config-mcp'
        );
        Assert::throws(
            static fn () => config_variant($env, static function (array &$d): void {
                $d['diagnostics']['health_endpoint'] = '/config-mcp/';
            }),
            ConfigException::class,
            '/config-mcp'
        );
    },

    'interpolates_environment_variables' => static function (): void {
        $env = TestEnvironment::create();
        $secret = str_repeat('a1b2c3d4', 8);
        putenv('ASSISTANT_TEST_TOKEN_SHA256=' . $secret);
        try {
            $config = config_variant($env, static function (array &$d): void {
                $d['auth']['tokens'][0]['token_sha256'] = '${ENV:ASSISTANT_TEST_TOKEN_SHA256}';
            });
            Assert::same($secret, $config->get('auth.tokens')[0]['token_sha256']);
        } finally {
            putenv('ASSISTANT_TEST_TOKEN_SHA256');
        }
        Assert::throws(
            static fn () => config_variant($env, static function (array &$d): void {
                $d['auth']['tokens'][0]['token_sha256'] = '${ENV:ASSISTANT_TEST_DEFINITELY_UNSET}';
            }),
            ConfigException::class,
            'environment variable'
        );
    },

    'safe_summary_never_exposes_token_hashes' => static function (): void {
        $env = TestEnvironment::create();
        $hash = hash('sha256', $env->token);
        $summary = $env->config->safeSummary();
        $encoded = json_encode($summary, JSON_THROW_ON_ERROR);
        Assert::notContains($hash, $encoded);
        Assert::notContains($env->token, $encoded);
        Assert::same('full', $summary['tokens'][0]['id']);
        Assert::same(['read', 'write', 'delete', 'archive'], $summary['tokens'][0]['scopes']);
        Assert::same(0, $summary['security']['allowed_origins_count']);
    },

    'example_configuration_is_valid_and_loadable_after_placeholders_are_replaced' => static function (): void {
        $root = dirname(__DIR__, 2);
        $raw = file_get_contents($root . '/.assistant-config.example');
        Assert::true(is_string($raw) && $raw !== '', 'Example config must exist');
        $example = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        Assert::true(is_array($example));
        foreach (['app', 'mcp', 'auth', 'permissions', 'workspace', 'storage', 'logging', 'limits', 'exclude', 'security', 'archive', 'rate_limit', 'diagnostics', 'modules', 'database'] as $section) {
            Assert::true(array_key_exists($section, $example), 'Example config is missing section: ' . $section);
        }
        Assert::same(false, $example['modules']['database'], 'Example keeps the database module disabled');
        Assert::same(true, $example['modules']['server_info'], 'Example enables server diagnostics');
        Assert::same(false, $example['database']['enabled'], 'Example keeps database connections disabled');
        Assert::same(false, $example['permissions']['server_info']['php_ini_file_read'], 'Example keeps raw php.ini reads off');
        Assert::same(false, $example['permissions']['database']['drop'], 'Example keeps database drop off');
        Assert::true(!array_key_exists('token', $example['auth']['tokens'][0]), 'Example must not contain a plaintext token key');
        Assert::matches('/^[a-f0-9]{64}$/', (string) $example['auth']['tokens'][0]['token_sha256']);
        Assert::same(true, $example['security']['require_https'], 'Example defaults to HTTPS enforcement');
        Assert::same(false, $example['permissions']['delete'], 'Example starts with least privilege');
        Assert::same(false, $example['permissions']['archive'], 'Example starts with least privilege');

        $env = TestEnvironment::create();
        $example['workspace']['root'] = $env->workspace;
        $example['storage']['cache_directory'] = $env->root . '/storage/cache';
        $example['logging']['directory'] = $env->root . '/storage/logs';
        $example['security']['require_https'] = false;
        $path = $env->root . '/example-copy.json';
        file_put_contents($path, json_encode($example, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $config = Config::load($path, $env->root);
        Assert::same('P3A - PHP AI Assistant MCP', $config->get('app.name'));
        Assert::same($env->workspace, $config->get('workspace.root'));
    },
];
