<?php

declare(strict_types=1);

namespace Assistant\Database\Drivers;

use Assistant\Exception\DatabaseException;
use PDO;
use PDOStatement;

/**
 * MySQL / MariaDB adapter (both use the pdo_mysql driver). MariaDB is distinguished from
 * MySQL by inspecting the reported server version at runtime.
 */
final class MysqlDriver implements DatabaseDriverInterface
{
    public function __construct(private readonly bool $maria = false)
    {
    }

    public function driverName(): string
    {
        return $this->maria ? 'maria' : 'mysql';
    }

    public function pdoDriver(): string
    {
        return 'mysql';
    }

    public function defaultPort(): int
    {
        return 3306;
    }

    public function buildDsn(array $conn): string
    {
        if ($conn['dsn'] !== '') {
            // A raw DSN override is validated to start with the mysql driver.
            if (!str_starts_with($conn['dsn'], 'mysql:')) {
                throw new DatabaseException('Custom DSN must target the mysql driver.');
            }
            return $conn['dsn'];
        }
        $host = $conn['host'] === '' ? 'localhost' : $conn['host'];
        $port = (int) $conn['port'];
        $db = (string) $conn['database'];
        $dsn = sprintf('mysql:host=%s;port=%d', $host, $port);
        if ($db !== '') {
            $dsn .= ';dbname=' . $db;
        }
        $dsn .= ';' . (string) $conn['charset'];
        return $dsn;
    }

    public function pdoAttributes(array $conn): array
    {
        $timeout = (int) ($conn['timeout_seconds'] ?? 0);
        return [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            // PDO::ATTR_TIMEOUT only works before the connection is opened.
            PDO::ATTR_TIMEOUT => $timeout > 0 ? $timeout : 5,
        ];
    }

    public function engineInfo(PDO $pdo): array
    {
        $version = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
        $engine = str_contains($version, 'MariaDB') ? 'MariaDB' : 'MySQL';
        $detected = $this->maria
            ? str_contains($version, 'MariaDB')
            : !str_contains($version, 'MariaDB');
        $note = $this->maria && !$detected ? 'Configured as MariaDB but the server reports plain MySQL.' : '';
        return ['engine' => $engine, 'version' => $version, 'detected' => $detected, 'note' => $note];
    }

    public function listDatabases(PDO $pdo): array
    {
        $rows = $pdo->query('SHOW DATABASES')->fetchAll(PDO::FETCH_ASSOC);
        $out = [];
        foreach ($rows as $row) {
            $name = strval(reset($row));
            // System databases are not useful to an agent and are not user data.
            // Match exact names only, so a user database like "systems_app" is kept.
            if (in_array(strtolower($name), ['information_schema', 'mysql', 'performance_schema', 'sys'], true)) {
                continue;
            }
            $out[] = ['name' => $name];
        }
        return $out;
    }

    private function dbParam(?string $database): array
    {
        return [$database ?? null];
    }

    public function listTables(PDO $pdo, ?string $database): array
    {
        $sql = 'SELECT table_name, engine, table_type, table_rows, data_length, index_length,
                       table_comment, create_time, update_time
                FROM information_schema.tables
                WHERE table_schema = ? AND table_type = \'BASE TABLE\'
                ORDER BY table_name';
        return $this->fetch($pdo, $sql, (string) $database);
    }

    public function listViews(PDO $pdo, ?string $database): array
    {
        $sql = 'SELECT table_name, view_definition, table_comment
                FROM information_schema.views
                WHERE table_schema = ?
                ORDER BY table_name';
        $rows = $this->fetch($pdo, $sql, (string) $database);
        foreach ($rows as &$row) {
            $row['type'] = 'VIEW';
        }
        return $rows;
    }

    public function describeTable(PDO $pdo, ?string $database, string $table): array
    {
        $sql = 'SELECT column_name, ordinal_position, data_type, character_maximum_length,
                       numeric_precision, numeric_scale, is_nullable, column_default,
                       column_key, extra, column_comment
                FROM information_schema.columns
                WHERE table_schema = ? AND table_name = ?
                ORDER BY ordinal_position';
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$database, $table]);
        return $this->assocRows($stmt);
    }

    public function tableStatus(PDO $pdo, ?string $database, string $table): array
    {
        $sql = 'SELECT table_name, engine, table_rows, avg_row_length, data_length, index_length,
                       data_free, create_time, update_time, table_comment
                FROM information_schema.tables
                WHERE table_schema = ? AND table_name = ?';
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$database, $table]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            throw new DatabaseException("Table not found: " . $table);
        }
        $row = array_change_key_case($row, CASE_LOWER);
        $row['row_estimate'] = $row['table_rows'];
        return $row;
    }

    public function foreignKeys(PDO $pdo, ?string $database, string $table): array
    {
        $sql = 'SELECT kcu.constraint_name, kcu.column_name,
                        kcu.referenced_table_schema, kcu.referenced_table_name, kcu.referenced_column_name,
                        rc.update_rule, rc.delete_rule
                 FROM information_schema.key_column_usage kcu
                 LEFT JOIN information_schema.REFERENTIAL_CONSTRAINTS rc
                       ON rc.constraint_schema = kcu.table_schema
                      AND rc.constraint_name = kcu.constraint_name
                 WHERE kcu.table_schema = ? AND kcu.table_name = ? AND kcu.referenced_table_name IS NOT NULL
                 ORDER BY kcu.constraint_name, kcu.ordinal_position';
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$database, $table]);
        return $this->assocRows($stmt);
    }

    public function tableRelationships(PDO $pdo, ?string $database, string $table): array
    {
        $outgoing = $this->foreignKeys($pdo, $database, $table);
        // Incoming: any table whose FK points at this table.
        $sql = 'SELECT kcu.constraint_name, kcu.table_name, kcu.column_name,
                        kcu.referenced_column_name, rc.delete_rule, rc.update_rule
                 FROM information_schema.key_column_usage kcu
                 LEFT JOIN information_schema.REFERENTIAL_CONSTRAINTS rc
                       ON rc.constraint_schema = kcu.table_schema
                      AND rc.constraint_name = kcu.constraint_name
                 WHERE kcu.table_schema = ? AND kcu.referenced_table_name = ?
                 ORDER BY kcu.table_name, kcu.constraint_name';
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$database, $table]);
        $incoming = $this->assocRows($stmt);
        return ['outgoing' => $outgoing, 'incoming' => $incoming];
    }

    public function indexes(PDO $pdo, ?string $database, string $table): array
    {
        $sql = 'SELECT index_name, non_unique,
                       GROUP_CONCAT(column_name ORDER BY seq_in_index) AS columns
                FROM information_schema.statistics
                WHERE table_schema = ? AND table_name = ?
                GROUP BY index_name, non_unique
                ORDER BY index_name';
        return $this->fetch($pdo, $sql, (string) $database, $table);
    }

    public function constraints(PDO $pdo, ?string $database, string $table): array
    {
        $out = [];
        $pkSql = 'SELECT column_name, ordinal_position FROM information_schema.key_column_usage
                  WHERE table_schema = ? AND table_name = ? AND constraint_name = \'PRIMARY\'
                  ORDER BY ordinal_position';
        $stmt = $pdo->prepare($pkSql);
        $stmt->execute([$database, $table]);
        $pk = $stmt->fetchAll(PDO::FETCH_COLUMN);
        if ($pk !== []) {
            $out[] = ['type' => 'PRIMARY KEY', 'name' => 'PRIMARY', 'columns' => array_values($pk)];
        }
        $fkSql = 'SELECT DISTINCT constraint_name,
                            GROUP_CONCAT(column_name ORDER BY ordinal_position) AS columns,
                            referenced_table_name,
                            GROUP_CONCAT(referenced_column_name ORDER BY ordinal_position) AS referenced_columns
                   FROM information_schema.key_column_usage
                   WHERE table_schema = ? AND table_name = ? AND referenced_table_name IS NOT NULL
                   GROUP BY constraint_name, referenced_table_name';
        $stmt = $pdo->prepare($fkSql);
        $stmt->execute([$database, $table]);
        foreach ($this->assocRows($stmt) as $row) {
            $out[] = ['type' => 'FOREIGN KEY', 'name' => $row['constraint_name'] !== null ? (string) $row['constraint_name'] : null, 'columns' => (string) $row['columns'], 'referenced_table' => $row['referenced_table_name'], 'referenced_columns' => $row['referenced_columns']];
        }
        $ukSql = 'SELECT index_name,
                         GROUP_CONCAT(column_name ORDER BY seq_in_index) AS columns
                  FROM information_schema.statistics
                  WHERE table_schema = ? AND table_name = ? AND non_unique = 0 AND index_name <> \'PRIMARY\'
                  GROUP BY index_name
                  ORDER BY index_name';
        $stmt = $pdo->prepare($ukSql);
        $stmt->execute([$database, $table]);
        foreach ($this->assocRows($stmt) as $row) {
            $out[] = ['type' => 'UNIQUE', 'name' => (string) $row['index_name'], 'columns' => $row['columns'] !== null ? (string) $row['columns'] : null];
        }
        return $out;
    }

    public function quoteIdentifier(string $identifier): string
    {
        if (!preg_match('/^[A-Za-z0-9_$]{1,128}$/', $identifier)) {
            throw new \Assistant\Exception\DatabaseException(sprintf('Invalid identifier "%s".', $identifier));
        }
        return '`' . $identifier . '`';
    }

    public function validateColumnType(string $type): void
    {
        if ($type === '' || !preg_match('/^[A-Za-z][A-Za-z0-9_() ,.+-]{0,127}$/', $type) === 1) {
            throw new \Assistant\Exception\DatabaseException(sprintf('Invalid column type "%s".', $type));
        }
    }

    public function createStatement(PDO $pdo, ?string $database, string $table): ?string
    {
        $ref = ($database !== null && $database !== '' ? $this->quoteIdentifier($database) . '.' : '') . $this->quoteIdentifier($table);
        try {
            $stmt = $pdo->query('SHOW CREATE TABLE ' . $ref);
            $row = $stmt ? $stmt->fetch(PDO::FETCH_ASSOC) : false;
            if ($row === false || $row === []) {
                return null;
            }
            // The DDL lives in the "Create Table" column, not the leading table-name column.
            $value = $row['Create Table'] ?? $row['create table'] ?? null;
            if (!is_string($value)) {
                $values = array_values(array_filter($row, static fn (mixed $v): bool => is_string($v) && str_starts_with(ltrim($v), 'CREATE')));
                $value = $values !== [] ? reset($values) : null;
            }
            return $value;
        } catch (\Throwable) {
            return null;
        }
    }

    public function serverInfo(PDO $pdo, ?string $database): array
    {
        $engine = $this->engineInfo($pdo);
        $active = $database;
        if ($active === null || $active === '') {
            // Report the runtime active database when the caller did not pin one.
            try {
                $resolved = $pdo->query('SELECT DATABASE()')->fetchColumn();
                $active = is_string($resolved) && $resolved !== '' ? $resolved : null;
            } catch (\Throwable) {
                $active = null;
            }
        }
        $out = [
            'engine' => $engine['engine'],
            'version' => $engine['version'],
            'detected' => $engine['detected'],
            'active_database' => $active,
            'charset' => null,
            'collation' => null,
            'server_timezone' => null,
            'connection_status' => 'connected',
        ];
        foreach ([
            'charset' => 'SELECT @@character_set_server',
            'collation' => 'SELECT @@collation_server',
            'server_timezone' => 'SELECT @@time_zone',
        ] as $key => $q) {
            try {
                $v = $pdo->query($q)->fetchColumn();
                $out[$key] = is_string($v) ? $v : ($v === false ? null : (string) $v);
            } catch (\Throwable) {
                $out[$key] = null;
            }
        }
        if (isset($engine['note']) && $engine['note'] !== '') {
            $out['note'] = $engine['note'];
        }
        return $out;
    }

    private function fetch(PDO $pdo, string $sql, ...$params): array
    {
        return $this->assocRows($this->prepared($pdo, $sql, ...$params));
    }

    private function prepared(PDO $pdo, string $sql, ...$params): PDOStatement
    {
        $stmt = $pdo->prepare($sql);
        $stmt->execute(array_values($params));
        return $stmt;
    }

    /**
     * information_schema column labels are returned UPPERCASE by the server;
     * the tool layer's contract is lowercase keys, so every row is normalized.
     *
     * @return list<array<string, mixed>>
     */
    private function assocRows(PDOStatement $stmt): array
    {
        return array_map(
            static fn (array $row): array => array_change_key_case($row, CASE_LOWER),
            $stmt->fetchAll(PDO::FETCH_ASSOC)
        );
    }
}
