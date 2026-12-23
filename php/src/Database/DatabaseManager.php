<?php

declare(strict_types=1);

namespace Assistant\Database;

use Assistant\Core\Config;
use Assistant\Database\Confirmation\ConfirmationManager;
use Assistant\Database\Drivers\DatabaseDriverInterface;
use Assistant\Database\Query\QueryExecutor;
use Assistant\Database\Query\QueryResult;
use Assistant\Database\Query\SqlBuilder;
use Assistant\Exception\AuthorizationException;
use Assistant\Exception\DatabaseException;
use Assistant\Logging\AuditLogger;
use Assistant\Security\Authorization;
use PDO;

/**
 * Facade over the database services: connection allowlist resolution, layered
 * permission checks (token scope -> global switch -> connection grant -> read-only
 * overrides) and structured execution of discovery, query, mutation, export and
 * confirmation workflows.
 */
final class DatabaseManager
{
    public function __construct(
        private readonly Config $config,
        private readonly ConnectionFactory $connections,
        private readonly QueryExecutor $executor,
        private readonly ConfirmationManager $confirmations,
        private readonly Authorization $authorization,
        private readonly AuditLogger $audit,
    ) {
    }

    /** @return list<string> */
    public function connectionNames(): array
    {
        return $this->connections->names();
    }

    public function defaultConnection(): string
    {
        return $this->connections->defaultName();
    }

    /**
     * @return array<string, mixed> The resolved connection config (credentials are
     * intentionally omitted from every value this class exposes to tools).
     */
    public function connection(string $name): array
    {
        $conn = $this->connections->resolve($name);
        return [
            'driver' => $conn['driver'],
            'database' => $conn['database'] ?? '',
            'host' => $conn['driver'] === 'mysql' || $conn['driver'] === 'maria' ? $conn['host'] : null,
            'port' => $conn['driver'] === 'mysql' || $conn['driver'] === 'maria' ? $conn['port'] : null,
        ];
    }

    /**
     * Credential-free description of the configured connections (for db_list_connections).
     *
     * @return list<array<string, mixed>>
     */
    public function describeConnections(): array
    {
        $out = [];
        $names = $this->connections->names();
        foreach ($names as $name) {
            try {
                $conn = $this->connections->resolve((string) $name);
                $enabled = (bool) $conn['enabled'];
                $readonly = (bool) $conn['readonly'];
            } catch (DatabaseException) {
                $enabled = false;
                $readonly = false;
            }
            $out[] = [
                'name' => $name,
                'enabled' => $enabled,
                'readonly' => $readonly,
                'default' => $name === $this->connections->defaultName(),
            ];
        }
        return $out;
    }

    public function driverFor(string $connection): DatabaseDriverInterface
    {
        return $this->connections->driverFor($connection);
    }

    public function pdo(string $connection): PDO
    {
        $pdo = $this->connections->open($connection);
        $this->audit->record('db.connection.opened', ['connection' => $connection]);
        return $pdo;
    }

    /**
     * Capability check across all layers:
     * token scope (caller), module enabled, global permission, connection grant,
     * connection read-only, global read-only.
     *
     * @param list<string> $tokenScopes
     */
    public function requireCapability(string $connection, string $capability, array $tokenScopes, string $actionLabel): void
    {
        if (!$this->authorization->moduleEnabled('database')) {
            throw new AuthorizationException('The database module is disabled on this server.');
        }
        $scope = $this->scopeForCapability($capability);
        $this->authorization->assertAllowed($tokenScopes, [$scope], $actionLabel);

        $globalKey = match ($capability) {
            'insert', 'update', 'write' => 'permissions.database.write',
            'delete' => 'permissions.database.delete',
            'schema' => 'permissions.database.schema',
            'drop' => 'permissions.database.drop',
            'export' => 'permissions.database.export',
            'connect', 'read' => 'permissions.database.read',
            default => throw new DatabaseException('Unknown database capability "' . $capability . '".'),
        };
        if ($this->config->get($globalKey, $capability === 'connect' || $capability === 'read') !== true) {
            throw new AuthorizationException(sprintf('The server has disabled database "%s" operations.', $capability));
        }

        $conn = $this->connections->resolve($connection);
        if ((bool) ($conn['permissions'][$capability] ?? false) !== true) {
            throw new AuthorizationException(sprintf('Connection "%s" does not permit "%s" operations.', $connection, $capability));
        }

        if ($capability !== 'connect' && $capability !== 'read') {
            if ($this->authorization->databaseReadonly()) {
                throw new AuthorizationException('The database module is in read-only mode.');
            }
            if ((bool) $conn['readonly']) {
                throw new AuthorizationException(sprintf('Connection "%s" is configured as read-only.', $connection));
            }
        }
    }

    /**
     * @param array<int|string, mixed> $params
     */
    public function executeRead(string $connection, string $sql, array $params, ?int $limit = null, ?int $offset = null): QueryResult
    {
        return $this->executor->execute($this->pdo($connection), $sql, $params, $limit, $offset, allowWrite: false);
    }

    /**
     * @param array<int|string, mixed> $params
     */
    public function executeWrite(string $connection, string $sql, array $params, ?int $limit = null, ?int $offset = null): QueryResult
    {
        return $this->executor->execute($this->pdo($connection), $sql, $params, $limit, $offset, allowWrite: true);
    }

    /**
     * Execute a frozen list of write statements on a single connection. When
     * $atomic is true and the driver supports transactional DDL (SQLite), all
     * statements are rolled back together if a later one fails.
     *
     * @param list<array{sql: string, params?: array<int|string, mixed>}> $statements
     */
    public function executeStatements(string $connection, array $statements, bool $atomic = false): ?QueryResult
    {
        if ($statements === []) {
            return null;
        }
        $pdo = $this->pdo($connection);
        $ownTransaction = $atomic && !$pdo->inTransaction();
        if ($ownTransaction) {
            $pdo->beginTransaction();
        }
        try {
            $last = null;
            foreach ($statements as $statement) {
                $last = $this->executor->execute(
                    $pdo,
                    (string) ($statement['sql'] ?? ''),
                    (array) ($statement['params'] ?? []),
                    null,
                    null,
                    allowWrite: true,
                );
            }
            if ($ownTransaction) {
                $pdo->commit();
            }
            return $last;
        } catch (\Throwable $e) {
            if ($ownTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Estimate how many rows a WHERE clause affects, for confirmation previews.
     *
     * @param list<mixed> $params
     * @return int|null null when the estimate cannot be computed safely
     */
    public function estimateRows(PDO $pdo, string $quotedTable, string $whereClause, array $params): ?int
    {
        $sql = $whereClause === ''
            ? 'SELECT COUNT(*) AS n FROM ' . $quotedTable
            : 'SELECT COUNT(*) AS n FROM ' . $quotedTable . ' WHERE ' . $whereClause;
        try {
            $stmt = $pdo->prepare($sql);
            foreach ($params as $i => $v) {
                if ($v === null) {
                    $stmt->bindValue($i + 1, null, PDO::PARAM_NULL);
                } elseif (is_bool($v)) {
                    $stmt->bindValue($i + 1, $v ? 1 : 0, PDO::PARAM_INT);
                } elseif (is_int($v)) {
                    $stmt->bindValue($i + 1, $v, PDO::PARAM_INT);
                } else {
                    $stmt->bindValue($i + 1, $v, PDO::PARAM_STR);
                }
            }
            $stmt->execute();
            $value = $stmt->fetchColumn();
            return is_numeric($value) ? (int) $value : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Build a validated WHERE clause + params for a connection's driver.
     *
     * @param array<string, mixed> $filters
     * @return array{clause: string, params: list<mixed>}
     */
    public function buildWhere(string $connection, array $filters): array
    {
        $driver = $this->connections->driverFor($connection);
        $quote = static fn (string $id): string => $driver->quoteIdentifier($id);
        return SqlBuilder::where($filters, $quote);
    }

    /**
     * @param array<string, mixed> $filters
     * @return array{clause: string, params: list<mixed>}
     */
    public function buildOrderBy(string $connection, array $filters, array $orderBy): array
    {
        $driver = $this->connections->driverFor($connection);
        $quote = static fn (string $id): string => $driver->quoteIdentifier($id);
        return SqlBuilder::orderBy($orderBy, $quote, required: false);
    }

    public function confirmations(): ConfirmationManager
    {
        return $this->confirmations;
    }

    /**
     * Re-check every layer for a stored operation just before execution
     * (module switch, token scope, global permission, connection grant, read-only
     * overrides). Confirmation records are bound to the exact stored operation,
     * so nothing about it may change between preparation and execution.
     *
     * @param array<string, mixed> $operation
     * @param list<string> $tokenScopes
     */
    public function revalidateOperation(array $operation, array $tokenScopes): void
    {
        $capability = self::capabilityForAction((string) ($operation['action'] ?? ''));
        $this->requireCapability(
            (string) $operation['connection'],
            $capability,
            $tokenScopes,
            'execute confirmed database operation',
        );
    }

    private static function capabilityForAction(string $action): string
    {
        return match ($action) {
            'delete_records', 'truncate_table', 'execute_sql_delete', 'execute_sql_truncate' => 'delete',
            'drop_table', 'execute_sql_drop' => 'drop',
            'create_table', 'alter_table', 'execute_sql_create', 'execute_sql_alter' => 'schema',
            default => 'write',
        };
    }

    private function scopeForCapability(string $capability): string
    {
        return match ($capability) {
            'connect', 'read' => 'db_read',
            'write', 'insert', 'update' => 'db_write',
            'schema' => 'db_schema',
            'delete', 'truncate' => 'db_delete',
            'drop' => 'db_drop',
            'export' => 'db_export',
            default => throw new DatabaseException('Unknown database capability "' . $capability . '".'),
        };
    }
}
