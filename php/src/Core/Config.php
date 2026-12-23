<?php

declare(strict_types=1);

namespace Assistant\Core;

use Assistant\Exception\ConfigException;

/**
 * Loads, interpolates, normalizes and validates .assistant-config (strict JSON).
 * Configuration is never executed as PHP and secrets are never exposed in errors.
 */
final class Config
{
    private const KNOWN_VERSIONS = ['2026-07-28', '2025-11-25', '2025-06-18', '2025-03-26'];
    private const SCOPES = ['read', 'write', 'delete', 'archive', 'db_read', 'db_write', 'db_delete', 'db_schema', 'db_export', 'db_drop', 'server_info'];
    private const LOG_LEVELS = ['debug', 'info', 'warning', 'error'];
    private const DB_DRIVERS = ['mysql', 'maria', 'sqlite'];
    private const DB_CONNECTION_PERMISSIONS = ['connect', 'read', 'write', 'insert', 'update', 'delete', 'schema', 'drop', 'export'];

    /** @var array<string, mixed> */
    private array $data;

    private function __construct(
        array $data,
        private readonly string $configPath,
        private readonly string $projectRoot,
    ) {
        $this->data = $data;
    }

    public static function load(?string $path, string $projectRoot): self
    {
        $projectRoot = rtrim(str_replace('\\', '/', $projectRoot), '/');
        if ($projectRoot === '') {
            throw new ConfigException('Invalid application root.');
        }

        if ($path === null || $path === '') {
            $envPath = getenv('ASSISTANT_CONFIG_PATH');
            $path = is_string($envPath) && $envPath !== ''
                ? $envPath
                : $projectRoot . '/.assistant-config';
        }

        $configPath = realpath($path);
        if ($configPath === false || !is_file($configPath)) {
            throw new ConfigException(
                'Configuration file not found. Copy .assistant-config.example to .assistant-config '
                . 'or set ASSISTANT_CONFIG_PATH.'
            );
        }
        if (!is_readable($configPath)) {
            throw new ConfigException('Configuration file is not readable.');
        }

        $raw = file_get_contents($configPath);
        if ($raw === false || trim($raw) === '') {
            throw new ConfigException('Configuration file is empty or unreadable.');
        }

        try {
            $decoded = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new ConfigException('Configuration file is not valid JSON.');
        }
        if (!is_array($decoded) || array_is_list($decoded)) {
            throw new ConfigException('Configuration root must be a JSON object.');
        }

        $decoded = self::interpolateEnv($decoded);
        $normalized = self::normalizeAndValidate($decoded, dirname($configPath), $projectRoot, str_replace('\\', '/', (string) $configPath));

        return new self($normalized, $configPath, $projectRoot);
    }

    /**
     * @param array<string, mixed> $value
     * @return array<string, mixed>
     */
    private static function interpolateEnv(array $value): array
    {
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = self::interpolateEnv($item);
                continue;
            }
            if (!is_string($item) || !str_contains($item, '${ENV:')) {
                continue;
            }
            $resolved = preg_replace_callback(
                '/\$\{ENV:([A-Z_][A-Z0-9_]*)\}/',
                static function (array $m): string {
                    $env = getenv($m[1]);
                    if (!is_string($env) || $env === '') {
                        throw new ConfigException(sprintf('Required environment variable "%s" is not set.', $m[1]));
                    }
                    return $env;
                },
                $item
            );
            $value[$key] = $resolved ?? $item;
        }
        return $value;
    }

    /**
     * @param array<string, mixed> $raw
     * @return array<string, mixed>
     */
    private static function normalizeAndValidate(array $raw, string $configDir, string $projectRoot, string $configPath): array
    {
        // app
        $app = self::section($raw, 'app', false);
        $appOut = [
            'name' => self::string($app, 'name', 'P3A - PHP AI Assistant MCP', 1, 100, 'app.name'),
            'version' => self::string($app, 'version', '1.0.0', 1, 32, 'app.version'),
            'environment' => self::string($app, 'environment', 'production', 1, 32, 'app.environment'),
            'debug' => self::bool($app, 'debug', false, 'app.debug'),
            'timezone' => self::string($app, 'timezone', 'UTC', 1, 64, 'app.timezone'),
        ];
        if (!in_array($appOut['timezone'], timezone_identifiers_list(), true)) {
            throw new ConfigException('app.timezone must be a valid PHP timezone identifier.');
        }

        // mcp
        $mcp = self::section($raw, 'mcp', false);
        $transport = self::string($mcp, 'transport', 'streamable-http', 1, 32, 'mcp.transport');
        if ($transport !== 'streamable-http') {
            throw new ConfigException('mcp.transport must be "streamable-http".');
        }
        $versions = $mcp['supported_versions'] ?? self::KNOWN_VERSIONS;
        if (!is_array($versions) || !array_is_list($versions) || $versions === []) {
            throw new ConfigException('mcp.supported_versions must be a non-empty array.');
        }
        $seen = [];
        foreach ($versions as $version) {
            if (!is_string($version) || !in_array($version, self::KNOWN_VERSIONS, true)) {
                throw new ConfigException('mcp.supported_versions contains an unsupported protocol version.');
            }
            if (isset($seen[$version])) {
                throw new ConfigException('mcp.supported_versions contains duplicates.');
            }
            $seen[$version] = true;
        }
        if (!isset($seen['2026-07-28'])) {
            throw new ConfigException('mcp.supported_versions must include the modern version 2026-07-28.');
        }
        if (count($versions) < 2) {
            throw new ConfigException('mcp.supported_versions must include at least one legacy version for dual-era support.');
        }
        $endpoint = self::string($mcp, 'endpoint', '/mcp', 1, 100, 'mcp.endpoint');
        if (!self::validEndpoint($endpoint)) {
            throw new ConfigException('mcp.endpoint must be an absolute path beginning with "/" without query or fragment.');
        }
        if (self::isReservedAdminEndpoint($endpoint)) {
            throw new ConfigException('mcp.endpoint must not use the reserved /config-mcp administration path.');
        }
        $mcpOut = [
            'transport' => $transport,
            'endpoint' => $endpoint,
            'supported_versions' => array_values($versions),
            'instructions' => self::string($mcp, 'instructions', self::defaultInstructions(), 0, 4000, 'mcp.instructions'),
            'max_request_bytes' => self::int($mcp, 'max_request_bytes', 2_097_152, 1024, 33_554_432, 'mcp.max_request_bytes'),
            'legacy_sessions' => self::bool($mcp, 'legacy_sessions', true, 'mcp.legacy_sessions'),
            'session_ttl_seconds' => self::int($mcp, 'session_ttl_seconds', 3600, 60, 86400, 'mcp.session_ttl_seconds'),
            'allowed_origins' => self::origins($mcp['allowed_origins'] ?? []),
        ];

        // auth
        $auth = self::section($raw, 'auth', true);
        if (isset($auth['enabled']) && $auth['enabled'] !== true) {
            throw new ConfigException('auth.enabled cannot be false: bearer authentication is mandatory.');
        }
        if (!isset($auth['tokens']) || !is_array($auth['tokens']) || !array_is_list($auth['tokens']) || $auth['tokens'] === []) {
            throw new ConfigException('auth.tokens must be a non-empty list of token definitions.');
        }
        $tokens = [];
        $ids = [];
        foreach ($auth['tokens'] as $i => $token) {
            if (!is_array($token) || array_is_list($token)) {
                throw new ConfigException(sprintf('auth.tokens[%d] must be an object.', $i));
            }
            if (array_key_exists('token', $token)) {
                throw new ConfigException(sprintf(
                    'auth.tokens[%d] contains a plaintext "token". Store only token_sha256 (see bin/assistant.php token:generate).',
                    $i
                ));
            }
            $id = $token['id'] ?? null;
            if (!is_string($id) || !preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id)) {
                throw new ConfigException(sprintf('auth.tokens[%d].id is invalid.', $i));
            }
            if (isset($ids[$id])) {
                throw new ConfigException(sprintf('Duplicate token id "%s".', $id));
            }
            $ids[$id] = true;
            $hash = $token['token_sha256'] ?? null;
            if (!is_string($hash) || !preg_match('/^[a-f0-9]{64}$/', $hash)) {
                throw new ConfigException(sprintf(
                    'auth.tokens[%d].token_sha256 must be a 64-character lowercase hex SHA-256 hash.',
                    $i
                ));
            }
            // Omitted scopes default to the four filesystem scopes (v1 behavior) so a
            // token never gains database or diagnostics capabilities implicitly.
            $scopes = $token['scopes'] ?? ['read', 'write', 'delete', 'archive'];
            if (!is_array($scopes) || !array_is_list($scopes) || $scopes === []) {
                throw new ConfigException(sprintf('auth.tokens[%d].scopes must be a non-empty array.', $i));
            }
            foreach ($scopes as $scope) {
                if (!is_string($scope) || !in_array($scope, self::SCOPES, true)) {
                    throw new ConfigException(sprintf('auth.tokens[%d].scopes contains an unknown scope.', $i));
                }
            }
            $tokens[] = ['id' => $id, 'token_sha256' => $hash, 'scopes' => array_values(array_unique($scopes))];
        }
        $authOut = ['tokens' => $tokens];

        // admin (password for the /config-mcp web UI; empty = default "admin", which the UI warns about)
        $admin = self::section($raw, 'admin', false);
        $adminHash = self::string($admin, 'password_hash', '', 0, 255, 'admin.password_hash');
        if ($adminHash !== '' && !self::isValidPasswordHash($adminHash)) {
            throw new ConfigException('admin.password_hash must be a valid password_hash() value (or empty to use the default password, which must be changed).');
        }
        $adminOut = ['password_hash' => $adminHash];

        // permissions
        $perm = self::section($raw, 'permissions', false);
        $permissions = [];
        foreach (['read', 'write', 'delete', 'archive'] as $scope) {
            $permissions[$scope] = self::bool($perm, $scope, true, 'permissions.' . $scope);
        }
        if ($permissions['read'] !== true) {
            throw new ConfigException('permissions.read must remain enabled.');
        }

        // permissions.database (module-level capability switches + confirmation policy)
        $dbPerms = self::section($perm, 'database', false);
        $dbReadonly = self::bool($dbPerms, 'readonly', false, 'permissions.database.readonly');
        $permissions['database'] = [
            'enabled' => self::bool($dbPerms, 'enabled', true, 'permissions.database.enabled'),
            'read' => self::bool($dbPerms, 'read', true, 'permissions.database.read'),
            'write' => self::bool($dbPerms, 'write', true, 'permissions.database.write') && !$dbReadonly,
            'delete' => self::bool($dbPerms, 'delete', true, 'permissions.database.delete') && !$dbReadonly,
            'schema' => self::bool($dbPerms, 'schema', true, 'permissions.database.schema') && !$dbReadonly,
            'drop' => self::bool($dbPerms, 'drop', false, 'permissions.database.drop') && !$dbReadonly,
            'export' => self::bool($dbPerms, 'export', true, 'permissions.database.export') && !$dbReadonly,
            'readonly' => $dbReadonly,
            'require_confirmation_for_destructive' => self::bool($dbPerms, 'require_confirmation_for_destructive', true, 'permissions.database.require_confirmation_for_destructive'),
        ];

        // permissions.server_info (diagnostics capability switches)
        $siPerms = self::section($perm, 'server_info', false);
        $permissions['server_info'] = [
            'enabled' => self::bool($siPerms, 'enabled', true, 'permissions.server_info.enabled'),
            'general' => self::bool($siPerms, 'general', true, 'permissions.server_info.general'),
            'web_server_info' => self::bool($siPerms, 'web_server_info', true, 'permissions.server_info.web_server_info'),
            'php_info' => self::bool($siPerms, 'php_info', true, 'permissions.server_info.php_info'),
            'php_config' => self::bool($siPerms, 'php_config', true, 'permissions.server_info.php_config'),
            'php_ini_file_read' => self::bool($siPerms, 'php_ini_file_read', false, 'permissions.server_info.php_ini_file_read'),
            'database_info' => self::bool($siPerms, 'database_info', true, 'permissions.server_info.database_info'),
            'hostname' => self::bool($siPerms, 'hostname', false, 'permissions.server_info.hostname'),
        ];

        // workspace
        $workspace = self::section($raw, 'workspace', true);
        $rootRaw = $workspace['root'] ?? null;
        if (!is_string($rootRaw) || trim($rootRaw) === '') {
            throw new ConfigException('workspace.root is required.');
        }
        if (str_contains($rootRaw, "\0")) {
            throw new ConfigException('workspace.root contains invalid characters.');
        }
        if (!self::isAbsolutePath($rootRaw)) {
            $rootRaw = $configDir . '/' . $rootRaw;
        }
        $rootReal = realpath($rootRaw);
        if ($rootReal === false || !is_dir($rootReal)) {
            throw new ConfigException('workspace.root does not exist or is not a directory.');
        }
        $rootReal = rtrim(str_replace('\\', '/', $rootReal), '/');
        if ($rootReal === '' || preg_match('~^[A-Za-z]:$~', $rootReal) === 1) {
            throw new ConfigException('workspace.root must not be a filesystem root.');
        }
        if (!is_readable($rootReal) || (DIRECTORY_SEPARATOR === '/' && !is_executable($rootReal))) {
            throw new ConfigException('workspace.root is not readable.');
        }

        // storage + logging
        $storage = self::section($raw, 'storage', false);
        $cacheDirRaw = self::string($storage, 'cache_directory', 'storage/cache', 1, 255, 'storage.cache_directory');
        $cacheDir = self::resolveProjectPath($cacheDirRaw, $projectRoot);
        $logging = self::section($raw, 'logging', false);
        $loggingDirRaw = self::string($logging, 'directory', 'storage/logs', 1, 255, 'logging.directory');
        $loggingDir = self::resolveProjectPath($loggingDirRaw, $projectRoot);
        $loggingOut = [
            'enabled' => self::bool($logging, 'enabled', true, 'logging.enabled'),
            'level' => self::string($logging, 'level', 'info', 1, 16, 'logging.level'),
            'directory' => $loggingDir,
            'max_file_bytes' => self::int($logging, 'max_file_bytes', 5_242_880, 1024, 1_073_741_824, 'logging.max_file_bytes'),
            'max_files' => self::int($logging, 'max_files', 5, 1, 100, 'logging.max_files'),
            'retention_days' => self::int($logging, 'retention_days', 30, 1, 3650, 'logging.retention_days'),
        ];
        if (!in_array($loggingOut['level'], self::LOG_LEVELS, true)) {
            throw new ConfigException('logging.level must be one of: debug, info, warning, error.');
        }
        self::assertWritableDirectory($cacheDir, 'storage.cache_directory');
        if ($loggingOut['enabled']) {
            self::assertWritableDirectory($loggingDir, 'logging.directory');
        }

        // limits
        $limits = self::section($raw, 'limits', false);
        $pagination = self::section($limits, 'pagination', false);
        $defaultLimit = self::int($pagination, 'default_limit', 100, 1, 1000, 'limits.pagination.default_limit');
        $maxLimit = self::int($pagination, 'max_limit', 500, 1, 5000, 'limits.pagination.max_limit');
        if ($defaultLimit > $maxLimit) {
            throw new ConfigException('limits.pagination.default_limit must not exceed max_limit.');
        }
        $maxRead = self::int($limits, 'max_read_bytes', 1_048_576, 1024, 104_857_600, 'limits.max_read_bytes');
        $maxChunk = self::int($limits, 'max_chunk_bytes', 262_144, 1024, 16_777_216, 'limits.max_chunk_bytes');
        $maxChunkedFile = self::int($limits, 'max_chunked_file_bytes', 67_108_864, 1024, 1_073_741_824, 'limits.max_chunked_file_bytes');
        if ($maxChunkedFile < $maxChunk) {
            throw new ConfigException('limits.max_chunked_file_bytes must be at least limits.max_chunk_bytes.');
        }
        $limitsOut = [
            'max_read_bytes' => $maxRead,
            'max_write_bytes' => self::int($limits, 'max_write_bytes', 2_097_152, 1024, 104_857_600, 'limits.max_write_bytes'),
            'max_chunk_bytes' => $maxChunk,
            'max_chunked_file_bytes' => $maxChunkedFile,
            'max_search_file_bytes' => self::int($limits, 'max_search_file_bytes', 2_097_152, 1024, 104_857_600, 'limits.max_search_file_bytes'),
            'max_search_files' => self::int($limits, 'max_search_files', 5000, 1, 1_000_000, 'limits.max_search_files'),
            'max_search_results' => self::int($limits, 'max_search_results', 200, 1, 5000, 'limits.max_search_results'),
            'max_tree_depth' => self::int($limits, 'max_tree_depth', 10, 1, 64, 'limits.max_tree_depth'),
            'max_walk_entries' => self::int($limits, 'max_walk_entries', 20000, 1, 1_000_000, 'limits.max_walk_entries'),
            'pagination' => ['default_limit' => $defaultLimit, 'max_limit' => $maxLimit],
            'regex_max_pattern_length' => self::int($limits, 'regex_max_pattern_length', 500, 1, 4000, 'limits.regex_max_pattern_length'),
            'regex_backtrack_limit' => self::int($limits, 'regex_backtrack_limit', 100000, 100, 10_000_000, 'limits.regex_backtrack_limit'),
            'search_snippet_bytes' => self::int($limits, 'search_snippet_bytes', 300, 40, 2000, 'limits.search_snippet_bytes'),
            'max_execution_seconds' => self::int($limits, 'max_execution_seconds', 30, 0, 600, 'limits.max_execution_seconds'),
        ];

        // exclude
        $exclude = self::section($raw, 'exclude', false);
        $excludeOut = [
            'directories' => self::stringList($exclude['directories'] ?? ['.git', '.svn', '.hg', 'node_modules', 'vendor', '.cache', 'cache'], 'exclude.directories'),
            'files' => self::stringList($exclude['files'] ?? ['*.log', '*.tmp', '*.cache'], 'exclude.files'),
        ];

        // security
        $security = self::section($raw, 'security', false);
        $securityOut = [
            'require_https' => self::bool($security, 'require_https', true, 'security.require_https'),
            'trust_proxy_headers' => self::bool($security, 'trust_proxy_headers', false, 'security.trust_proxy_headers'),
            'allowed_hosts' => self::stringList($security['allowed_hosts'] ?? [], 'security.allowed_hosts'),
            'denied_paths' => self::stringList($security['denied_paths'] ?? ['.env', '.env.*', '*.pem', '*.key', '.assistant-config', '.assistant-config.*'], 'security.denied_paths'),
            'allow_recursive_delete' => self::bool($security, 'allow_recursive_delete', true, 'security.allow_recursive_delete'),
        ];

        // archive
        $archive = self::section($raw, 'archive', false);
        $maxExtractFile = self::int($archive, 'max_extract_file_bytes', 67_108_864, 1024, 1_073_741_824, 'archive.max_extract_file_bytes');
        $maxExtract = self::int($archive, 'max_extract_bytes', 134_217_728, 1024, 4_294_967_296, 'archive.max_extract_bytes');
        if ($maxExtractFile > $maxExtract) {
            throw new ConfigException('archive.max_extract_file_bytes must not exceed archive.max_extract_bytes.');
        }
        $archiveOut = [
            'max_archive_bytes' => self::int($archive, 'max_archive_bytes', 268_435_456, 1024, 4_294_967_296, 'archive.max_archive_bytes'),
            'max_archive_entries' => self::int($archive, 'max_archive_entries', 10000, 1, 1_000_000, 'archive.max_archive_entries'),
            'max_extract_bytes' => $maxExtract,
            'max_extract_entries' => self::int($archive, 'max_extract_entries', 5000, 1, 1_000_000, 'archive.max_extract_entries'),
            'max_extract_file_bytes' => $maxExtractFile,
            'max_compression_ratio' => self::int($archive, 'max_compression_ratio', 200, 2, 100000, 'archive.max_compression_ratio'),
            'ratio_check_min_bytes' => self::int($archive, 'ratio_check_min_bytes', 1_048_576, 0, 1_073_741_824, 'archive.ratio_check_min_bytes'),
            'compression_level' => self::int($archive, 'compression_level', 6, 0, 9, 'archive.compression_level'),
        ];

        // database
        $db = self::section($raw, 'database', false);
        $databaseOut = [
            'enabled' => self::bool($db, 'enabled', false, 'database.enabled'),
            'default_connection' => self::string($db, 'default_connection', 'default', 1, 64, 'database.default_connection'),
            'require_confirmation_for_destructive' => self::bool($db, 'require_confirmation_for_destructive', true, 'database.require_confirmation_for_destructive'),
            'max_query_execution_time' => self::int($db, 'max_query_execution_time', 15, 1, 600, 'database.max_query_execution_time'),
            'max_result_rows' => self::int($db, 'max_result_rows', 500, 1, 100_000, 'database.max_result_rows'),
            'max_result_bytes' => self::int($db, 'max_result_bytes', 1_048_576, 1024, 10_485_760, 'database.max_result_bytes'),
            'max_export_size' => self::int($db, 'max_export_size', 52_428_800, 1024, 4_294_967_296, 'database.max_export_size'),
            'confirmation_ttl_seconds' => self::int($db, 'confirmation_ttl_seconds', 300, 30, 86_400, 'database.confirmation_ttl_seconds'),
            'secret' => self::string($db, 'secret', '', 0, 4096, 'database.secret'),
            'connections' => self::databaseConnections($db['connections'] ?? [], self::string($db, 'default_connection', 'default', 1, 64, 'x')),
        ];
        $exportDirRaw = self::string($db, 'export_directory', 'storage/exports', 1, 255, 'database.export_directory');
        $databaseOut['export_directory'] = self::resolveProjectPath($exportDirRaw, $projectRoot);

        // modules (reserved; only database / server_info are acted on, the rest is passed through)
        $modules = $raw['modules'] ?? [];
        if (!is_array($modules)) {
            throw new ConfigException('modules must be a JSON object.');
        }
        $modulesOut = [];
        $modulesOut['database'] = self::bool($modules, 'database', false, 'modules.database');
        $modulesOut['server_info'] = self::bool($modules, 'server_info', true, 'modules.server_info');
        // preserve any other module entries verbatim for forward compatibility
        foreach ($modules as $k => $v) {
            if (!in_array($k, ['database', 'server_info'], true)) {
                $modulesOut[$k] = $v;
            }
        }

        // rate limit
        $rate = self::section($raw, 'rate_limit', false);
        $rateOut = [
            'enabled' => self::bool($rate, 'enabled', true, 'rate_limit.enabled'),
            'max_requests' => self::int($rate, 'max_requests', 120, 1, 1_000_000, 'rate_limit.max_requests'),
            'window_seconds' => self::int($rate, 'window_seconds', 60, 1, 3600, 'rate_limit.window_seconds'),
        ];

        // diagnostics
        $diag = self::section($raw, 'diagnostics', false);
        $healthEndpoint = self::string($diag, 'health_endpoint', '/health', 1, 100, 'diagnostics.health_endpoint');
        if (!self::validEndpoint($healthEndpoint) || $healthEndpoint === $endpoint || self::isReservedAdminEndpoint($healthEndpoint)) {
            throw new ConfigException('diagnostics.health_endpoint must be a valid path distinct from mcp.endpoint and not the reserved /config-mcp administration path.');
        }
        $diagOut = [
            'public_health' => self::bool($diag, 'public_health', true, 'diagnostics.public_health'),
            'health_endpoint' => $healthEndpoint,
        ];

        return [
            'app' => $appOut,
            'mcp' => $mcpOut,
            'auth' => $authOut,
            'admin' => $adminOut,
            'permissions' => $permissions,
            'workspace' => ['root' => $rootReal],
            'storage' => ['cache_directory' => $cacheDir],
            'logging' => $loggingOut,
            'limits' => $limitsOut,
            'exclude' => $excludeOut,
            'security' => $securityOut,
            'archive' => $archiveOut,
            'database' => $databaseOut,
            'rate_limit' => $rateOut,
            'diagnostics' => $diagOut,
            'modules' => $modulesOut,
            '_meta' => ['config_path' => $configPath, 'project_root' => $projectRoot],
        ];
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $cursor = $this->data;
        foreach (explode('.', $key) as $segment) {
            if (!is_array($cursor) || !array_key_exists($segment, $cursor)) {
                return $default;
            }
            $cursor = $cursor[$segment];
        }
        return $cursor;
    }

    public function configPath(): string
    {
        return $this->configPath;
    }

    public function projectRoot(): string
    {
        return $this->projectRoot;
    }

    /**
     * Non-secret view for diagnostics.
     *
     * @return array<string, mixed>
     */
    public function safeSummary(): array
    {
        return [
            'app' => $this->data['app'],
            'mcp' => [
                'transport' => $this->data['mcp']['transport'],
                'endpoint' => $this->data['mcp']['endpoint'],
                'supported_versions' => $this->data['mcp']['supported_versions'],
                'legacy_sessions' => $this->data['mcp']['legacy_sessions'],
            ],
            'workspace' => ['root' => $this->data['workspace']['root']],
            'permissions' => $this->data['permissions'],
            'tokens' => array_map(
                static fn (array $t): array => ['id' => $t['id'], 'scopes' => $t['scopes']],
                $this->data['auth']['tokens']
            ),
            'logging' => [
                'enabled' => $this->data['logging']['enabled'],
                'level' => $this->data['logging']['level'],
                'directory' => $this->data['logging']['directory'],
            ],
            'modules' => $this->data['modules'],
            'database' => [
                'enabled' => $this->data['database']['enabled'],
                'default_connection' => $this->data['database']['default_connection'],
                'connections' => array_map(
                    static fn (array $c): array => ['driver' => $c['driver'], 'enabled' => $c['enabled'], 'readonly' => $c['readonly']],
                    array_values($this->data['database']['connections'])
                ),
            ],
            'rate_limit' => $this->data['rate_limit'],
            'security' => [
                'require_https' => $this->data['security']['require_https'],
                'allow_recursive_delete' => $this->data['security']['allow_recursive_delete'],
                'allowed_origins_count' => count($this->data['mcp']['allowed_origins'] ?? []),
            ],
        ];
    }

    /** @param array<string, mixed> $raw @return array<string, mixed> */
    private static function section(array $raw, string $key, bool $required): array
    {
        if (!array_key_exists($key, $raw)) {
            if ($required) {
                throw new ConfigException(sprintf('Missing required configuration section "%s".', $key));
            }
            return [];
        }
        $value = $raw[$key];
        if (!is_array($value) || array_is_list($value)) {
            throw new ConfigException(sprintf('Configuration section "%s" must be an object.', $key));
        }
        return $value;
    }

    /** @param array<string, mixed> $section */
    private static function string(array $section, string $key, string $default, int $min, int $max, string $label): string
    {
        $value = $section[$key] ?? $default;
        if (!is_string($value) || strlen($value) < $min || strlen($value) > $max) {
            throw new ConfigException(sprintf('%s must be a string between %d and %d bytes.', $label, $min, $max));
        }
        return $value;
    }

    /** @param array<string, mixed> $section */
    private static function int(array $section, string $key, int $default, int $min, int $max, string $label): int
    {
        $value = $section[$key] ?? $default;
        if (!is_int($value) || $value < $min || $value > $max) {
            throw new ConfigException(sprintf('%s must be an integer between %d and %d.', $label, $min, $max));
        }
        return $value;
    }

    /** @param array<string, mixed> $section */
    private static function bool(array $section, string $key, bool $default, string $label): bool
    {
        $value = $section[$key] ?? $default;
        if (!is_bool($value)) {
            throw new ConfigException(sprintf('%s must be a boolean.', $label));
        }
        return $value;
    }

    /**
     * Accept only hashes produced by password_hash() (bcrypt / Argon2). Anything
     * else (including a plaintext password accidentally pasted into config) is
     * rejected instead of ever being treated as a usable credential.
     */
    private static function isValidPasswordHash(string $hash): bool
    {
        $info = password_get_info($hash);
        return in_array($info['algoName'] ?? '', ['bcrypt', 'argon2i', 'argon2id'], true);
    }

    /**
     * Validate the database.connections object. Connection names are the allowlist; only these
     * connections can ever be used. Values keep their raw (env-interpolated) form so that
     * credentials are read lazily at connection time and never serialized into safe summaries.
     *
     * @param array<string, mixed> $raw
     * @return array<string, array<string, mixed>>
     */
    private static function databaseConnections(array $raw, string $defaultConnection): array
    {
        if ($raw === []) {
            return [];
        }
        if (array_is_list($raw)) {
            throw new ConfigException('database.connections must be a JSON object keyed by connection name.');
        }
        $out = [];
        foreach ($raw as $name => $conn) {
            if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', (string) $name) === 1) {
                throw new ConfigException(sprintf('database.connections key "%s" is an invalid connection name.', $name));
            }
            if (!is_array($conn) || array_is_list($conn)) {
                throw new ConfigException(sprintf('database.connections.%s must be an object.', $name));
            }
            $driver = self::string($conn, 'driver', '', 1, 32, sprintf('database.connections.%s.driver', $name));
            if (!in_array($driver, self::DB_DRIVERS, true)) {
                throw new ConfigException(sprintf('database.connections.%s.driver must be one of: %s.', $name, implode(', ', self::DB_DRIVERS)));
            }
            $host = self::string($conn, 'host', 'localhost', 0, 255, sprintf('database.connections.%s.host', $name));
            $port = self::int($conn, 'port', 3306, 0, 65535, sprintf('database.connections.%s.port', $name));
            $database = self::string($conn, 'database', '', 0, 255, sprintf('database.connections.%s.database', $name));
            $username = self::string($conn, 'username', '', 0, 255, sprintf('database.connections.%s.username', $name));
            $password = self::string($conn, 'password', '', 0, 4096, sprintf('database.connections.%s.password', $name));
            $charset = self::string($conn, 'charset', 'utf8mb4', 0, 64, sprintf('database.connections.%s.charset', $name));
            $dsn = self::string($conn, 'dsn', '', 0, 1024, sprintf('database.connections.%s.dsn', $name));

            $perms = self::section($conn, 'permissions', false);
            $connPerms = ['connect' => true, 'read' => true, 'write' => true, 'insert' => true, 'update' => true, 'delete' => true, 'schema' => true, 'drop' => false, 'export' => true];
            foreach (self::DB_CONNECTION_PERMISSIONS as $p) {
                $connPerms[$p] = self::bool($perms, $p, $connPerms[$p], sprintf('database.connections.%s.permissions.%s', $name, $p));
            }

            $out[$name] = [
                'driver' => $driver,
                'host' => $host,
                'port' => $port,
                'database' => $database,
                'username' => $username,
                'password' => $password, // kept out of safeSummary / logs
                'charset' => $charset,
                'dsn' => $dsn,
                'enabled' => self::bool($conn, 'enabled', true, sprintf('database.connections.%s.enabled', $name)),
                'readonly' => self::bool($conn, 'readonly', false, sprintf('database.connections.%s.readonly', $name)),
                'timeout_seconds' => self::int($conn, 'timeout_seconds', 0, 0, 600, sprintf('database.connections.%s.timeout_seconds', $name)),
                'permissions' => $connPerms,
            ];
        }

        if ($out !== [] && !array_key_exists($defaultConnection, $out)) {
            // default_connection pointing at a non-existent connection is a configuration mistake.
            throw new ConfigException(sprintf('database.default_connection "%s" is not one of the configured connections.', $defaultConnection));
        }

        return $out;
    }

    /** @return list<string> */
    private static function stringList(mixed $value, string $label): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw new ConfigException(sprintf('%s must be an array of strings.', $label));
        }
        $out = [];
        foreach ($value as $item) {
            if (!is_string($item) || $item === '' || strlen($item) > 255 || str_contains($item, "\0")) {
                throw new ConfigException(sprintf('%s contains an invalid entry.', $label));
            }
            $out[] = $item;
        }
        return array_values(array_unique($out));
    }

    /** @return list<string> */
    private static function origins(mixed $value): array
    {
        $out = self::stringList($value, 'mcp.allowed_origins');
        foreach ($out as $origin) {
            if ($origin === '*' || preg_match('~^https?://[A-Za-z0-9.\-\[\]:]+$~', $origin) !== 1) {
                throw new ConfigException('mcp.allowed_origins entries must be exact origins like "https://app.example.com".');
            }
        }
        return $out;
    }

    private static function validEndpoint(string $endpoint): bool
    {
        return preg_match('~^/[A-Za-z0-9_\-./]*$~', $endpoint) === 1
            && !str_contains($endpoint, '..')
            && !str_contains($endpoint, '//');
    }

    private static function isReservedAdminEndpoint(string $endpoint): bool
    {
        return rtrim($endpoint, '/') === '/config-mcp';
    }

    private static function isAbsolutePath(string $path): bool
    {
        return str_starts_with($path, '/')
            || preg_match('~^[A-Za-z]:[\\\\/]~', $path) === 1
            || str_starts_with($path, '\\\\');
    }

    private static function resolveProjectPath(string $path, string $projectRoot): string
    {
        $path = str_replace('\\', '/', $path);
        if (!self::isAbsolutePath($path)) {
            $path = $projectRoot . '/' . ltrim($path, '/');
        }
        $real = realpath($path);
        if ($real === false) {
            if (!@mkdir($path, 0750, true) && !is_dir($path)) {
                throw new ConfigException(sprintf('Unable to create directory for "%s".', $path));
            }
            $real = realpath($path);
        }
        if ($real === false || !is_dir($real)) {
            throw new ConfigException('Configured storage directory is not a directory.');
        }
        return rtrim(str_replace('\\', '/', $real), '/');
    }

    private static function assertWritableDirectory(string $dir, string $label): void
    {
        if (!is_writable($dir)) {
            throw new ConfigException(sprintf('%s is not writable: %s', $label, $dir));
        }
        $probe = $dir . '/.write-test-' . bin2hex(random_bytes(4));
        if (@file_put_contents($probe, 'ok', LOCK_EX) === false) {
            throw new ConfigException(sprintf('%s is not writable: %s', $label, $dir));
        }
        @unlink($probe);
    }

    private static function defaultInstructions(): string
    {
        return 'File-management MCP server for a single isolated workspace. '
            . 'All paths are relative to the workspace root. Prefer read/search before writing, '
            . 'use expected_sha256 for safe edits, and never attempt to escape the workspace.';
    }
}
