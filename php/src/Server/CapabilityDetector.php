<?php

declare(strict_types=1);

namespace Assistant\Server;

/**
 * Detects PHP extension and function capabilities. Detection is reflection
 * only (extension_loaded / function_exists) — no command execution is used,
 * so a disabled function never implies the host OS lacks the capability.
 */
final class CapabilityDetector
{
    /** @return list<string> */
    private const REQUIRED = ['pdo', 'json', 'openssl', 'zip'];

    /** @return list<string> */
    private const OPTIONAL = [
        'pdo_mysql', 'pdo_mariadb', 'pdo_sqlite', 'mysqli', 'sqlite3',
        'mbstring', 'fileinfo', 'zlib', 'curl', 'sodium', 'gd',
        'dom', 'SimpleXML', 'xml', 'intl', 'bcmath', 'iconv', 'exif',
    ];

    /** @return list<string> */
    private const SHELL_FUNCTIONS = ['shell_exec', 'exec', 'system', 'passthru', 'proc_open', 'popen', 'proc_get_pipes'];

    /**
     * @return array<string, mixed>
     */
    public function detect(): array
    {
        $capabilities = [];

        foreach (self::REQUIRED as $ext) {
            $capabilities[$ext] = extension_loaded($ext);
        }
        foreach (self::OPTIONAL as $ext) {
            $capabilities[$ext] = extension_loaded($ext);
        }

        // PDO drivers available at runtime (subset the host actually compiled in).
        $pdoDrivers = class_exists(\PDO::class) ? array_map('strtolower', \PDO::getAvailableDrivers()) : [];
        $capabilities['pdo_drivers'] = $pdoDrivers;

        // Shell / process functions: report availability without executing anything.
        $functions = [];
        foreach (self::SHELL_FUNCTIONS as $fn) {
            $functions[$fn] = function_exists($fn);
        }

        $limitations = [];
        if (!function_exists('shell_exec')) {
            $limitations[] = 'shell_exec is disabled or unavailable.';
        }
        if (!function_exists('proc_open')) {
            $limitations[] = 'proc_open is unavailable.';
        }
        if (!function_exists('posix_kill') && !extension_loaded('posix')) {
            $limitations[] = 'POSIX extension is unavailable (no process signal control).';
        }
        if (!in_array('mysql', $pdoDrivers, true) && !in_array('sqlite', $pdoDrivers, true)) {
            $limitations[] = 'No usable PDO driver (mysql/sqlite) is compiled in.';
        }

        return [
            'capabilities' => $capabilities,
            'functions' => $functions,
            'limitations' => $limitations,
        ];
    }
}
