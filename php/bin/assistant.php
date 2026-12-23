#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * CLI utility for the P3A - PHP AI Assistant MCP server.
 * Developed by Azaran-code.ir (https://azaran-code.ir)
 * Repository: https://github.com/saeedvir/P3A-MCP
 * Commands: token:generate, doctor, tools:list, logs:prune, help
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

require dirname(__DIR__) . '/src/autoload.php';

use Assistant\Bootstrap;
use Assistant\Core\Config;
use Assistant\Logging\Logger;

$projectRoot = dirname(__DIR__);

/**
 * @param list<string> $args
 * @return array{0: list<string>, 1: array<string, string|bool>}
 */
function parseOptions(array $args): array
{
    $positional = [];
    $options = [];
    foreach ($args as $arg) {
        if (str_starts_with($arg, '--')) {
            $body = substr($arg, 2);
            if ($body === '') {
                throw new InvalidArgumentException('Invalid option "--".');
            }
            if (str_contains($body, '=')) {
                [$key, $value] = explode('=', $body, 2);
                if ($key === '') {
                    throw new InvalidArgumentException('Invalid option syntax.');
                }
                $options[$key] = $value;
            } else {
                $options[$body] = true;
            }
        } else {
            $positional[] = $arg;
        }
    }
    return [$positional, $options];
}

/**
 * @param array<string, string|bool> $options
 * @param list<string> $allowed
 */
function assertAllowedOptions(array $options, array $allowed): void
{
    foreach (array_keys($options) as $key) {
        if (!in_array($key, $allowed, true)) {
            throw new InvalidArgumentException(sprintf('Unknown option "--%s".', $key));
        }
    }
}

function printUsage(): void
{
    echo <<<'TXT'
P3A - PHP AI Assistant MCP - CLI

Usage: php bin/assistant.php <command> [options]

Commands:
  token:generate [--scopes=read,write,delete,archive] [--id=<id>] [--json]
      Generate a strong bearer token. Prints the plaintext token once (it is never stored)
      plus the token_sha256 entry to place in auth.tokens in .assistant-config.
      Available scopes: read, write, delete, archive, db_read, db_write, db_delete,
      db_schema, db_export, db_drop, server_info.

  doctor [--config=<path>] [--json]
      Check PHP version, required extensions, configuration, workspace and storage
      writability, token setup, security settings and enabled modules (database,
      server_info). Exits non-zero on failure.

  tools:list [--config=<path>] [--json]
      List registered MCP tools with their required permission scopes.

  logs:prune [--config=<path>]
      Delete rotated log files older than logging.retention_days.

  help
      Show this help.

P3A - PHP AI Assistant MCP
Developed by Azaran-code.ir (https://azaran-code.ir)
Repository: https://github.com/saeedvir/P3A-MCP

TXT;
    echo PHP_EOL;
}

/**
 * @param array<string, string|bool> $options
 */
function cmdTokenGenerate(array $options): int
{
    assertAllowedOptions($options, ['scopes', 'id', 'json', 'help']);
    if (isset($options['help'])) {
        printUsage();
        return 0;
    }

    $scopesRaw = is_string($options['scopes'] ?? null) ? $options['scopes'] : 'read,write,delete,archive';
    $validScopes = ['read', 'write', 'delete', 'archive', 'db_read', 'db_write', 'db_delete', 'db_schema', 'db_export', 'db_drop', 'server_info'];
    $scopes = [];
    foreach (explode(',', $scopesRaw) as $scope) {
        $scope = trim($scope);
        if ($scope === '') {
            continue;
        }
        if (!in_array($scope, $validScopes, true)) {
            throw new InvalidArgumentException(sprintf('Unknown scope "%s". Valid scopes: %s.', $scope, implode(', ', $validScopes)));
        }
        if (!in_array($scope, $scopes, true)) {
            $scopes[] = $scope;
        }
    }
    if ($scopes === []) {
        throw new InvalidArgumentException('At least one scope is required.');
    }

    $id = is_string($options['id'] ?? null) ? $options['id'] : 'token-' . bin2hex(random_bytes(4));
    if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id) !== 1) {
        throw new InvalidArgumentException('--id must match [A-Za-z0-9_-]{1,64}.');
    }

    $token = 'mcp_' . rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    $hash = hash('sha256', $token);
    $entry = ['id' => $id, 'token_sha256' => $hash, 'scopes' => $scopes];

    if (isset($options['json'])) {
        echo json_encode([
            'token' => $token,
            'id' => $id,
            'scopes' => $scopes,
            'token_sha256' => $hash,
            'config_entry' => $entry,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
        return 0;
    }

    echo "MCP bearer token generated. Store it now - only its SHA-256 hash is kept by the server.\n\n";
    echo "Token:     {$token}\n";
    echo "Token id:  {$id}\n";
    echo "Scopes:    " . implode(', ', $scopes) . "\n";
    echo "SHA-256:   {$hash}\n\n";
    echo "Add this object to auth.tokens in .assistant-config (plaintext \"token\" keys are rejected):\n\n";
    echo json_encode([$entry], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
    echo "\nClient header: Authorization: Bearer <token>\n";
    return 0;
}

/**
 * @param array<string, string|bool> $options
 */
function cmdDoctor(array $options, string $projectRoot): int
{
    assertAllowedOptions($options, ['config', 'json', 'help']);
    if (isset($options['help'])) {
        printUsage();
        return 0;
    }

    /** @var list<array{name: string, ok: bool, severity: string, detail: string}> $checks */
    $checks = [];
    $add = static function (string $name, bool $ok, string $detail, string $severity = 'required') use (&$checks): void {
        $checks[] = ['name' => $name, 'ok' => $ok, 'severity' => $severity, 'detail' => $detail];
    };

    $add('php.version', version_compare(PHP_VERSION, '8.3.0', '>='), 'PHP ' . PHP_VERSION . ' (requires >= 8.3)');
    foreach ([['json', 'required'], ['zip', 'required'], ['mbstring', 'recommended'], ['fileinfo', 'recommended'], ['zlib', 'recommended']] as [$ext, $severity]) {
        $label = $ext . ($severity === 'required' ? ' extension' : ' extension (recommended)');
        $add('extension.' . $ext, extension_loaded($ext), $label . ' is ' . (extension_loaded($ext) ? 'loaded' : 'missing'), $severity);
    }

    $config = null;
    $configPath = is_string($options['config'] ?? null) ? $options['config'] : null;
    try {
        $config = Config::load($configPath, $projectRoot);
        $add('config', true, 'Loaded and validated ' . $config->configPath());
    } catch (Throwable $e) {
        $add('config', false, $e->getMessage());
    }

    if ($config !== null) {
        $root = (string) $config->get('workspace.root');
        $add('workspace.readable', is_readable($root), 'Workspace root is readable');
        $add('workspace.writable', is_writable($root), 'Workspace root is writable');
        $add('storage.cache', is_writable((string) $config->get('storage.cache_directory')), 'Cache directory is writable');
        if ($config->get('logging.enabled') === true) {
            $add('storage.logs', is_writable((string) $config->get('logging.directory')), 'Log directory is writable');
        }
        $tokens = $config->get('auth.tokens', []);
        $add('auth.tokens', is_array($tokens) && count($tokens) > 0, count(is_array($tokens) ? $tokens : []) . ' bearer token hash(es) configured');

        $perms = (array) $config->get('permissions', []);
        $permText = 'read=on';
        foreach (['write', 'delete', 'archive'] as $scope) {
            $permText .= ', ' . $scope . '=' . (($perms[$scope] ?? false) === true ? 'on' : 'off');
        }
        $add('permissions', true, $permText, 'info');

        $modules = (array) $config->get('modules', []);
        $serverInfoPerms = (array) ($perms['server_info'] ?? []);
        $serverInfoOn = ($modules['server_info'] ?? true) === true;
        $add(
            'module.server_info',
            true,
            $serverInfoOn
                ? 'enabled (permissions.server_info.enabled=' . (($serverInfoPerms['enabled'] ?? true) === true ? 'on' : 'off')
                    . ', php_ini_file_read=' . (($serverInfoPerms['php_ini_file_read'] ?? false) === true ? 'on' : 'off') . ')'
                : 'disabled (modules.server_info=false)',
            'info'
        );

        $dbModuleOn = ($modules['database'] ?? false) === true;
        $dbEnabled = $config->get('database.enabled', false) === true;
        $dbOn = $dbModuleOn && $dbEnabled;
        $dbPerms = (array) ($perms['database'] ?? []);
        if ($dbOn) {
            $connections = (array) $config->get('database.connections', []);
            $pdoDrivers = class_exists(\PDO::class) ? \PDO::getAvailableDrivers() : [];
            $missing = [];
            $enabled = 0;
            $readonly = 0;
            foreach ($connections as $name => $conn) {
                if (($conn['enabled'] ?? true) !== true) {
                    continue;
                }
                $enabled++;
                if (($conn['readonly'] ?? false) === true) {
                    $readonly++;
                }
                $driver = (string) ($conn['driver'] ?? '');
                $pdoDriver = in_array($driver, ['mysql', 'maria'], true) ? 'mysql' : ($driver === 'sqlite' ? 'sqlite' : $driver);
                if (!in_array($pdoDriver, $pdoDrivers, true)) {
                    $missing[] = 'pdo_' . $pdoDriver . ' (connection ' . $name . ')';
                }
            }
            if ($enabled === 0) {
                $add('database.connections', false, 'Database module is enabled but no connection is enabled.');
            } else {
                $add(
                    'database.connections',
                    $missing === [],
                    $missing === []
                        ? $enabled . ' enabled connection(s) (' . $readonly . ' readonly) of ' . count($connections) . ' configured; default: ' . $config->get('database.default_connection')
                        : 'Missing PDO driver(s): ' . implode(', ', array_unique($missing))
                );
            }

            $exportDir = (string) $config->get('database.export_directory');
            $exportOk = is_dir($exportDir) ? is_writable($exportDir) : (is_dir(dirname($exportDir)) && is_writable(dirname($exportDir)));
            $add(
                'database.export_directory',
                $exportOk,
                $exportOk ? 'Export directory is writable/creatable: ' . $exportDir : 'Export directory is not writable and cannot be created: ' . $exportDir
            );

            $secret = (string) $config->get('database.secret');
            $add(
                'database.secret',
                $secret !== '',
                $secret !== ''
                    ? 'database.secret is configured for confirmation HMAC signing'
                    : 'database.secret is empty; confirmation HMAC keys fall back to a key derived from token hashes and the cache directory',
                'recommended'
            );

            $add(
                'database.confirmations',
                true,
                'Two-phase confirmation TTL ' . (int) $config->get('database.confirmation_ttl_seconds') . 's; pending records live under storage.cache_directory/dbconfirmations',
                'info'
            );
            $permText = 'readonly=' . (($dbPerms['readonly'] ?? false) === true ? 'on' : 'off');
            foreach (['read', 'write', 'delete', 'schema', 'drop', 'export'] as $cap) {
                $permText .= ', ' . $cap . '=' . (($dbPerms[$cap] ?? false) === true ? 'on' : 'off');
            }
            $add(
                'database.permissions',
                true,
                $permText . ', require_confirmation_for_destructive=' . ($config->get('database.require_confirmation_for_destructive', true) === true ? 'on' : 'off'),
                'info'
            );
        } else {
            $add(
                'module.database',
                true,
                'disabled (modules.database=' . ($dbModuleOn ? 'true' : 'false') . ', database.enabled=' . ($dbEnabled ? 'true' : 'false') . ')',
                'info'
            );
        }

        // Warn when a permission is enabled but no token can ever satisfy it:
        // such tools stay hidden for every token (effective scopes = token scopes ∩ permissions).
        $granted = [];
        foreach ((array) $tokens as $token) {
            foreach ((array) ($token['scopes'] ?? []) as $scope) {
                $granted[$scope] = true;
            }
        }
        $coverage = [];
        foreach (['read', 'write', 'delete', 'archive'] as $scope) {
            if (($perms[$scope] ?? false) === true && empty($granted[$scope])) {
                $coverage[] = ['permissions.' . $scope, $scope];
            }
        }
        if ($dbOn) {
            $dbCapMap = ['read' => 'db_read', 'write' => 'db_write', 'delete' => 'db_delete', 'schema' => 'db_schema', 'export' => 'db_export', 'drop' => 'db_drop'];
            foreach ($dbCapMap as $perm => $scope) {
                if (($dbPerms[$perm] ?? false) === true && empty($granted[$scope])) {
                    $coverage[] = ['permissions.database.' . $perm, $scope];
                }
            }
        }
        if ($coverage !== []) {
            $details = [];
            foreach ($coverage as [$source, $scope]) {
                $details[] = sprintf(
                    '%s is on but no token grants the "%s" scope, so tools requiring it stay hidden for every token',
                    $source,
                    $scope
                );
            }
            $add('permissions.token-coverage', false, implode('; ', $details), 'recommended');
        } else {
            $add('permissions.token-coverage', true, 'All enabled permissions are covered by at least one token scope', 'info');
        }

        $https = $config->get('security.require_https') === true;
        $add('security.https', $https, $https ? 'HTTPS is required' : 'HTTPS is NOT required (acceptable only for local development)', $https ? 'info' : 'recommended');

        $defaultAdmin = \Assistant\ConfigUi\ConfigFileManager::isDefaultPassword((string) $config->get('admin.password_hash', ''));
        $add(
            'admin.password',
            !$defaultAdmin,
            $defaultAdmin
                ? 'Default administrator password (admin/admin) is still active for /config-mcp; sign in and change it'
                : 'Custom administrator password hash is configured for /config-mcp',
            $defaultAdmin ? 'recommended' : 'info'
        );

        $add('mcp.versions', true, 'Supported protocol versions: ' . implode(', ', (array) $config->get('mcp.supported_versions')), 'info');
        $add('mcp.endpoint', true, 'MCP endpoint: ' . $config->get('mcp.endpoint') . ' | health: ' . $config->get('diagnostics.health_endpoint'), 'info');
    }

    $failed = array_filter($checks, static fn (array $c): bool => !$c['ok'] && $c['severity'] === 'required');
    $warnings = array_filter($checks, static fn (array $c): bool => !$c['ok'] && $c['severity'] === 'recommended');
    $ok = $failed === [];

    if (isset($options['json'])) {
        echo json_encode(['ok' => $ok, 'checks' => $checks], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
        return $ok ? 0 : 1;
    }

    foreach ($checks as $check) {
        if ($check['ok']) {
            $tag = '[OK]  ';
        } elseif ($check['severity'] === 'required') {
            $tag = '[FAIL]';
        } elseif ($check['severity'] === 'recommended') {
            $tag = '[WARN]';
        } else {
            $tag = '[INFO]';
        }
        echo $tag . ' ' . $check['name'] . ': ' . $check['detail'] . PHP_EOL;
    }
    echo PHP_EOL . ($ok ? 'Doctor result: OK' . ($warnings !== [] ? ' (with warnings)' : '') : 'Doctor result: FAILED') . PHP_EOL;
    return $ok ? 0 : 1;
}

/**
 * @param array<string, string|bool> $options
 */
function cmdLogsPrune(array $options, string $projectRoot): int
{
    assertAllowedOptions($options, ['config', 'help']);
    if (isset($options['help'])) {
        printUsage();
        return 0;
    }
    $configPath = is_string($options['config'] ?? null) ? $options['config'] : null;
    $config = Config::load($configPath, $projectRoot);
    $logger = new Logger(
        true,
        (string) $config->get('logging.directory'),
        (string) $config->get('logging.level'),
        (int) $config->get('logging.max_file_bytes'),
        (int) $config->get('logging.max_files'),
        (int) $config->get('logging.retention_days'),
        (string) $config->get('app.timezone'),
    );
    $removed = $logger->prune();
    echo sprintf(
        "Removed %d rotated log file(s) older than %d day(s).\n",
        $removed,
        (int) $config->get('logging.retention_days')
    );
    return 0;
}

/**
 * @param array<string, string|bool> $options
 */
function cmdToolsList(array $options, string $projectRoot): int
{
    assertAllowedOptions($options, ['config', 'json', 'help']);
    if (isset($options['help'])) {
        printUsage();
        return 0;
    }
    $configPath = is_string($options['config'] ?? null) ? $options['config'] : null;
    $container = Bootstrap::create($configPath);
    $container->get('config');
    $registry = $container->get('tool_registry');
    $rows = [];
    foreach ($registry->all() as $tool) {
        $definition = $tool->definition();
        $rows[] = [
            'name' => $tool->name(),
            'title' => (string) ($definition['title'] ?? ''),
            'scopes' => $tool->requiredScopes(),
            'description' => (string) ($definition['description'] ?? ''),
        ];
    }
    if (isset($options['json'])) {
        echo json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
        return 0;
    }
    echo sprintf("%-28s %-20s %s\n", 'TOOL', 'SCOPES', 'TITLE');
    foreach ($rows as $row) {
        echo sprintf("%-28s %-20s %s\n", $row['name'], implode('+', $row['scopes']), $row['title']);
    }
    echo PHP_EOL . count($rows) . " tool(s) registered.\n";
    return 0;
}

$argvList = array_slice($argv ?? [], 1);
$command = $argvList[0] ?? 'help';
$rest = array_slice($argvList, 1);

try {
    if ($command === '--help' || $command === '-h') {
        printUsage();
        exit(0);
    }
    [$positional, $options] = parseOptions($rest);
    if ($positional !== []) {
        throw new InvalidArgumentException(sprintf('Unexpected argument "%s".', $positional[0]));
    }
    $exitCode = match ($command) {
        'help' => (static function (): int {
            printUsage();
            return 0;
        })(),
        'token:generate' => cmdTokenGenerate($options),
        'doctor' => cmdDoctor($options, $projectRoot),
        'tools:list' => cmdToolsList($options, $projectRoot),
        'logs:prune' => cmdLogsPrune($options, $projectRoot),
        default => throw new InvalidArgumentException(sprintf('Unknown command "%s". Run "php bin/assistant.php help".', $command)),
    };
    exit($exitCode);
} catch (Throwable $e) {
    fwrite(STDERR, 'Error: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
