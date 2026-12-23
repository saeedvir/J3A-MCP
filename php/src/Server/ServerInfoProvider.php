<?php

declare(strict_types=1);

namespace Assistant\Server;

use Assistant\Core\Config;
use Assistant\Database\DatabaseManager;

/**
 * Aggregates the individual detectors into the server_get_info / php_info /
 * web_server_info / capabilities / database_info payloads. Distinguishes
 * detected values from unknown ones rather than guessing.
 */
final class ServerInfoProvider
{
    public function __construct(
        private readonly Config $config,
        private readonly OperatingSystemDetector $os,
        private readonly WebServerDetector $webServer,
        private readonly CapabilityDetector $capabilities,
        private readonly PhpConfigInspector $phpConfig,
        private readonly DatabaseManager $db,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function generalInfo(): array
    {
        $os = $this->os->detect();
        $hostname = null;
        $hostnameNote = 'hostname reporting is disabled by permissions.server_info.hostname.';
        if ($this->config->get('permissions.server_info.hostname', false) === true) {
            $hostname = function_exists('gethostname') ? gethostname() : null;
            $hostnameNote = $hostname === null ? 'hostname could not be resolved.' : null;
        }

        return [
            'operating_system' => [
                'family' => $os['os_family'],
                'name' => $os['os_name'],
                'release' => $os['kernel_release'],
                'architecture' => $os['machine_architecture'],
                'detected' => $os['detected'],
                'note' => $os['note'],
            ],
            'php' => [
                'version' => PHP_VERSION,
                'version_id' => PHP_VERSION_ID,
                'sapi' => php_sapi_name(),
            ],
            'web_server' => [
                'identification' => $this->webServer->detect()['identification'],
            ],
            'hostname' => $hostname,
            'hostname_note' => $hostnameNote,
            'timezone' => date_default_timezone_get(),
            'server_time' => gmdate('Y-m-d\TH:i:s\Z'),
            'execution_environment' => $this->webServer->detect()['execution_mode'],
            'capabilities' => [
                'pdo' => extension_loaded('pdo'),
                'zip' => extension_loaded('zip'),
                'openssl' => extension_loaded('openssl'),
                'mbstring' => extension_loaded('mbstring'),
            ],
            'distinguished' => 'Values come from PHP runtime constants; anything not observable is reported null, not guessed.',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function phpInfo(): array
    {
        $cap = $this->capabilities->detect();
        $extensions = get_loaded_extensions();
        sort($extensions);

        $wanted = ['pdo', 'pdo_mysql', 'pdo_mariadb', 'pdo_sqlite', 'mysqli', 'sqlite3', 'openssl', 'mbstring', 'zip', 'fileinfo', 'gd', 'curl', 'dom', 'SimpleXML', 'sodium'];
        $available = [];
        $unavailable = [];
        foreach ($wanted as $ext) {
            $loaded = extension_loaded(strtolower($ext));
            if ($loaded) {
                $available[] = $ext;
            } else {
                $unavailable[] = $ext;
            }
        }

        return [
            'php' => [
                'version' => PHP_VERSION,
                'version_id' => PHP_VERSION_ID,
                'sapi' => php_sapi_name(),
                'int_size' => PHP_INT_SIZE,
                'zend_version' => (string) zend_version(),
            ],
            'loaded_extension_count' => count($extensions),
            'extensions' => $extensions,
            'pdo_drivers' => $cap['capabilities']['pdo_drivers'] ?? [],
            'zend_extensions' => $this->zendExtensions(),
            'limits' => [
                'max_execution_time' => (int) ini_get('max_execution_time'),
                'memory_limit' => (string) ini_get('memory_limit'),
                'upload_max_filesize' => (string) ini_get('upload_max_filesize'),
                'post_max_size' => (string) ini_get('post_max_size'),
                'max_input_vars' => (int) ini_get('max_input_vars'),
            ],
            'capabilities' => $cap,
            'extension_status' => [
                'available' => $available,
                'unavailable' => $unavailable,
            ],
        ];
    }

    /** @return list<string> */
    private function zendExtensions(): array
    {
        if (!function_exists('zend_extension') || !defined('ZEND_ENABLED')) {
            return [];
        }
        $out = [];
        foreach (['ioncube', 'ioncube_loader'] as $name) {
            if (extension_loaded($name)) {
                $out[] = $name;
            }
        }
        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    public function webServerInfo(): array
    {
        return $this->webServer->detect();
    }

    /**
     * @return array<string, mixed>
     */
    public function capabilities(): array
    {
        $cap = $this->capabilities->detect();
        $os = $this->os->detect();
        return [
            'php_version' => PHP_VERSION,
            'operating_system' => $os['os_family'],
            'web_server' => $this->webServer->detect()['identification'],
            'capabilities' => $cap['capabilities'],
            'functions' => $cap['functions'],
            'limitations' => $cap['limitations'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function databaseInfo(): array
    {
        $moduleOn = $this->config->get('modules.database', false) === true
            && $this->config->get('database.enabled', false) === true
            && $this->config->get('permissions.database.enabled', true) === true;
        $entries = [];
        try {
            $names = $this->db->connectionNames();
        } catch (\Throwable) {
            $names = [];
        }
        foreach ($names as $name) {
            $entry = ['name' => (string) $name];
            if (!$moduleOn) {
                $entry['status'] = 'skipped';
                $entry['note'] = 'The database module is disabled; no live connection is attempted.';
                $entries[] = $entry;
                continue;
            }
            try {
                $info = $this->driverServerInfo((string) $name);
                $entry += $info;
                $entry['status'] = 'connected';
            } catch (\Throwable $e) {
                $entry['status'] = 'failed';
                $entry['error'] = $this->safeError((string) $e->getMessage());
            }
            $entries[] = $entry;
        }
        return [
            'module_enabled' => $moduleOn,
            'databases' => $entries,
        ];
    }

    private function driverServerInfo(string $connection): array
    {
        $driver = $this->db->driverFor($connection);
        $conn = $this->db->connection($connection);
        $activeDb = (string) ($conn['database'] ?? '');
        $pdo = $this->db->pdo($connection);
        $info = $driver->serverInfo($pdo, $activeDb !== '' ? $activeDb : null);
        // Strip anything that could carry credentials; only curated fields are returned.
        $safe = [
            'driver' => $driver->driverName(),
            'engine' => $info['engine'] ?? null,
            'version' => $info['version'] ?? null,
            'active_database' => $info['active_database'] ?? null,
            'charset' => $info['charset'] ?? null,
            'collation' => $info['collation'] ?? null,
            'server_timezone' => $info['server_timezone'] ?? null,
            'connection_status' => 'connected',
        ];
        return $safe;
    }

    private function safeError(string $message): string
    {
        $message = preg_replace("/user '[^']*'/i", "user '[redacted]'", $message) ?? $message;
        $message = preg_replace('/password=[^&;\s]+/i', 'password=[redacted]', $message) ?? $message;
        return substr($message, 0, 200);
    }
}
