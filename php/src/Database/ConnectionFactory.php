<?php

declare(strict_types=1);

namespace Assistant\Database;

use Assistant\Core\Config;
use Assistant\Database\Drivers\DatabaseDriverInterface;
use Assistant\Database\Drivers\MysqlDriver;
use Assistant\Database\Drivers\SqliteDriver;
use Assistant\Exception\DatabaseException;
use PDO;
use PDOException;

/**
 * Opens PDO connections exclusively for named, explicitly configured connections.
 * Agent-supplied host/credential combinations can never create a connection: the
 * connection name is validated against the configured allowlist.
 */
final class ConnectionFactory
{
    public function __construct(private readonly Config $config)
    {
    }

    /** @return list<string> */
    public function names(): array
    {
        return array_keys($this->config->get('database.connections', []));
    }

    public function defaultName(): string
    {
        return (string) $this->config->get('database.default_connection');
    }

    /**
     * Resolve a connection name to a configured connection, or fail closed.
     *
     * @return array<string, mixed>
     */
    public function resolve(string $name): array
    {
        $connections = $this->config->get('database.connections', []);
        // "default" is a convenience alias only when no connection is literally
        // named "default"; otherwise the configured connection wins.
        if ($name === '' || ($name === 'default' && !is_array($connections['default'] ?? null))) {
            $name = $this->defaultName();
        }
        if (!is_array($connections[$name] ?? null)) {
            throw new DatabaseException(sprintf(
                'Database connection "%s" is not configured. Only explicitly configured connections can be used.',
                $name,
            ));
        }
        $conn = $connections[$name];
        if ($conn['enabled'] !== true) {
            throw new DatabaseException(sprintf('Database connection "%s" is disabled.', $name));
        }
        return $conn;
    }

    public function driverFor(string $name): DatabaseDriverInterface
    {
        $conn = $this->resolve($name);
        $driver = (string) $conn['driver'];
        return match ($driver) {
            'mysql' => new MysqlDriver(false),
            'maria' => new MysqlDriver(true),
            'sqlite' => new SqliteDriver(),
            default => throw new DatabaseException(sprintf('Unsupported database driver "%s".', $driver)),
        };
    }

    /**
     * Open a PDO connection. Credentials are read lazily from config and never logged.
     */
    public function open(string $name): PDO
    {
        $conn = $this->resolve($name);
        $driver = $this->driverFor($name);
        $dsn = $driver->buildDsn($conn);

        if ($driver->driverName() === 'sqlite' && !str_starts_with($dsn, 'sqlite::memory:')) {
            $this->assertSqlitePath($dsn);
        }

        try {
            $pdo = new PDO($dsn, (string) ($conn['username'] ?? ''), (string) ($conn['password'] ?? ''), $driver->pdoAttributes($conn));
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            if ($driver->driverName() === 'mysql' || $driver->driverName() === 'maria') {
                $pdo->exec('SET SESSION sql_mode = CONCAT(@@sql_mode, ",NO_ENGINE_SUBSTITUTION,ANSI")');
                // Per-query time cap (database.max_query_execution_time). MySQL exposes
                // it in milliseconds; MariaDB in seconds. Unknown/variant servers simply
                // skip the session setting (the connection timeout still applies).
                $seconds = max(1, (int) $this->config->get('database.max_query_execution_time', 15));
                $setting = $driver->driverName() === 'mysql'
                    ? 'SET SESSION MAX_EXECUTION_TIME = ' . ($seconds * 1000)
                    : 'SET SESSION max_statement_time = ' . $seconds;
                try {
                    $pdo->exec($setting);
                } catch (\Throwable) {
                    // Statement timeout not supported by this server build.
                }
            }
            return $pdo;
        } catch (PDOException $e) {
            throw new DatabaseException($this->sanitizeError($e->getMessage()), 0, $e);
        }
    }

    private function assertSqlitePath(string $dsn): void
    {
        $path = substr($dsn, strlen('sqlite:'));
        if ($path === ':memory:') {
            return;
        }
        // SQLite files may live anywhere the process can reach, but must be plain paths.
        if (str_contains($path, ';') || str_contains($path, '?')) {
            throw new DatabaseException('SQLite DSN path must not contain query options.');
        }
    }

    /**
     * Never let a PDO error message echo credentials or DSN internals.
     */
    private function sanitizeError(string $message): string
    {
        $out = preg_replace('/[Pp]assword=[^&;\s]+/', 'password=[redacted]', $message);
        $out = preg_replace('/[Pp]assword: [^&;\s]+/', 'password: [redacted]', (string) $out);
        $out = preg_replace('/user \'[^\']*\'/', "user '[redacted]'", (string) $out);
        return (string) $out;
    }
}
