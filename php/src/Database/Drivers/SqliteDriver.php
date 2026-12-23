<?php

declare(strict_types=1);

namespace Assistant\Database\Drivers;

use Assistant\Exception\DatabaseException;
use PDO;

/**
 * SQLite adapter. Included because it needs no external server, is built into most PHP
 * builds, and provides a hermetic target for the automated test-suite. On shared hosting
 * the same driver backs a file-based "database" for projects that use SQLite.
 */
final class SqliteDriver implements DatabaseDriverInterface
{
    public function driverName(): string
    {
        return 'sqlite';
    }

    public function pdoDriver(): string
    {
        return 'sqlite';
    }

    public function defaultPort(): int
    {
        return 0;
    }

    public function buildDsn(array $conn): string
    {
        if ($conn['dsn'] !== '') {
            return $conn['dsn'];
        }
        $path = (string) ($conn['database'] ?? '');
        if ($path === '') {
            throw new DatabaseException('SQLite connection requires a "database" file path or a "dsn".');
        }
        // ":memory:" is allowed for isolated tests; otherwise the file must be a path.
        if ($path === ':memory:') {
            return 'sqlite::memory:';
        }
        return 'sqlite:' . str_replace('\\', '/', $path);
    }

    public function pdoAttributes(array $conn): array
    {
        $timeout = (int) ($conn['timeout_seconds'] ?? 0);
        return [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_TIMEOUT => $timeout > 0 ? $timeout : 5,
        ];
    }

    public function engineInfo(PDO $pdo): array
    {
        // The SQLite library version is only exposed through the PHP constant
        // (build-dependent); the engine itself is always known from the PDO driver.
        $version = defined('SQLITE_VERSION') ? (string) SQLITE_VERSION : null;
        return ['engine' => 'SQLite', 'version' => $version, 'detected' => true];
    }

    public function listDatabases(PDO $pdo): array
    {
        $rows = $pdo->query('PRAGMA database_list')->fetchAll(PDO::FETCH_ASSOC);
        $out = [];
        foreach ($rows as $row) {
            $out[] = ['name' => (string) $row['name']];
        }
        return $out === [] ? [['name' => 'main']] : $out;
    }

    public function listTables(PDO $pdo, ?string $database): array
    {
        $rows = $pdo->query(
            "SELECT name FROM sqlite_master
             WHERE type = 'table' AND name NOT LIKE 'sqlite_%'
             ORDER BY name"
        )->fetchAll(PDO::FETCH_ASSOC);
        $out = [];
        foreach ($rows as $row) {
            $table = (string) $row['name'];
            $count = 0;
            try {
                $count = (int) $pdo->query('SELECT COUNT(*) FROM ' . $this->quote($table))->fetchColumn();
            } catch (\Throwable) {
                $count = -1;
            }
            $out[] = [
                'table_name' => $table,
                'type' => 'BASE TABLE',
                'row_estimate' => $count,
            ];
        }
        return $out;
    }

    public function listViews(PDO $pdo, ?string $database): array
    {
        $rows = $pdo->query(
            "SELECT name FROM sqlite_master WHERE type = 'view' ORDER BY name"
        )->fetchAll(PDO::FETCH_ASSOC);
        $out = [];
        foreach ($rows as $row) {
            $out[] = ['table_name' => (string) $row['name'], 'type' => 'VIEW'];
        }
        return $out;
    }

    public function describeTable(PDO $pdo, ?string $database, string $table): array
    {
        $this->ensureTable($pdo, $table);
        $rows = $pdo->query('PRAGMA table_info(' . $this->quote($table) . ')')->fetchAll(PDO::FETCH_ASSOC);
        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'column_name' => (string) $row['name'],
                'data_type' => strtoupper((string) $row['type']),
                'is_nullable' => (int) $row['notnull'] === 1 ? 'NO' : 'YES',
                'column_default' => $row['dflt_value'] === null ? null : (string) $row['dflt_value'],
                'extra' => (int) $row['pk'] === 1 ? 'PRI' : '',
                'column_key' => (int) $row['pk'] === 1 ? 'PRI' : '',
            ];
        }
        return $out;
    }

    public function tableStatus(PDO $pdo, ?string $database, string $table): array
    {
        $this->ensureTable($pdo, $table);
        $count = (int) $pdo->query('SELECT COUNT(*) FROM ' . $this->quote($table))->fetchColumn();
        $rawSql = '';
        foreach ($pdo->query("SELECT sql FROM sqlite_master WHERE type='table' AND name=" . $this->quoteLiteral($table))->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $rawSql = (string) $row['sql'];
            break;
        }
        return [
            'table_name' => $table,
            'engine' => 'SQLite',
            'row_estimate' => $count,
            'row_count' => $count,
            'create_statement' => $rawSql,
        ];
    }

    public function foreignKeys(PDO $pdo, ?string $database, string $table): array
    {
        $this->ensureTable($pdo, $table);
        $rows = $pdo->query('PRAGMA foreign_key_list(' . $this->quote($table) . ')')->fetchAll(PDO::FETCH_ASSOC);
        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'constraint_name' => null,
                'column_name' => (string) $row['from'],
                'referenced_table_schema' => null,
                'referenced_table_name' => (string) $row['table'],
                'referenced_column_name' => $row['to'] === null ? null : (string) $row['to'],
                'update_rule' => strtoupper((string) $row['on_update']),
                'delete_rule' => strtoupper((string) $row['on_delete']),
            ];
        }
        return $out;
    }

    public function tableRelationships(PDO $pdo, ?string $database, string $table): array
    {
        $outgoing = $this->foreignKeys($pdo, $database, $table);
        // Incoming: scan every table for FKs that reference $table.
        $incoming = [];
        $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($tables as $candidate) {
            foreach ($this->foreignKeys($pdo, $database, (string) $candidate) as $fk) {
                if (($fk['referenced_table_name'] ?? null) === $table) {
                    $incoming[] = [
                        'constraint_name' => null,
                        'table_name' => (string) $candidate,
                        'column_name' => $fk['column_name'],
                        'referenced_column_name' => $fk['referenced_column_name'],
                        'delete_rule' => $fk['delete_rule'],
                        'update_rule' => $fk['update_rule'],
                    ];
                }
            }
        }
        return ['outgoing' => $outgoing, 'incoming' => $incoming];
    }

    public function indexes(PDO $pdo, ?string $database, string $table): array
    {
        $this->ensureTable($pdo, $table);
        $rows = $pdo->query('PRAGMA index_list(' . $this->quote($table) . ')')->fetchAll(PDO::FETCH_ASSOC);
        $out = [];
        foreach ($rows as $row) {
            $indexName = (string) $row['name'];
            $cols = $pdo->query('PRAGMA index_info(' . $this->quote($indexName) . ')')->fetchAll(PDO::FETCH_ASSOC);
            $out[] = [
                'index_name' => $indexName,
                'unique' => (int) $row['unique'] === 1,
                'type' => 'BTREE',
                'origin' => isset($row['origin']) ? (string) $row['origin'] : null,
                'columns' => array_map(static fn (array $c): string => (string) $c['name'], $cols),
            ];
        }
        return $out;
    }

    public function constraints(PDO $pdo, ?string $database, string $table): array
    {
        $this->ensureTable($pdo, $table);
        $out = [];
        $cols = $pdo->query('PRAGMA table_info(' . $this->quote($table) . ')')->fetchAll(PDO::FETCH_ASSOC);
        $pk = array_values(array_filter($cols, static fn (array $c): bool => (int) $c['pk'] > 0));
        usort($pk, static fn (array $a, array $b): int => (int) $a['pk'] - (int) $b['pk']);
        if ($pk !== []) {
            $out[] = ['type' => 'PRIMARY KEY', 'name' => 'PRIMARY', 'columns' => array_map(static fn (array $c): string => (string) $c['name'], $pk)];
        }
        foreach ($this->foreignKeys($pdo, $database, $table) as $fk) {
            $out[] = ['type' => 'FOREIGN KEY', 'name' => $fk['constraint_name'], 'columns' => (string) $fk['column_name'], 'referenced_table' => (string) $fk['referenced_table_name'], 'referenced_columns' => $fk['referenced_column_name']];
        }
        foreach ($this->indexes($pdo, $database, $table) as $index) {
            if (($index['unique'] ?? false) === true && ($index['origin'] ?? '') !== 'pk') {
                $out[] = [
                    'type' => 'UNIQUE',
                    'name' => (string) $index['index_name'],
                    'columns' => implode(',', (array) ($index['columns'] ?? [])),
                ];
            }
        }
        return $out;
    }

    public function quoteIdentifier(string $identifier): string
    {
        return $this->quote($identifier);
    }

    public function validateColumnType(string $type): void
    {
        if ($type === '' || !preg_match('/^[A-Za-z][A-Za-z0-9_() ,]{0,127}$/', $type) === 1) {
            throw new \Assistant\Exception\DatabaseException(sprintf('Invalid column type "%s".', $type));
        }
    }

    public function createStatement(PDO $pdo, ?string $database, string $table): ?string
    {
        $row = $pdo->query("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = " . $this->quoteLiteral($table))->fetch(PDO::FETCH_ASSOC);
        if ($row === false || $row === []) {
            return null;
        }
        return is_string($row['sql']) ? $row['sql'] . ';' : null;
    }

    public function serverInfo(PDO $pdo, ?string $database): array
    {
        $engine = $this->engineInfo($pdo);
        $row = [];
        try {
            $row = $pdo->query('PRAGMA user_version')->fetch(PDO::FETCH_NUM) ?: [];
        } catch (\Throwable) {
        }
        return [
            'engine' => $engine['engine'],
            'version' => $engine['version'],
            'detected' => true,
            'active_database' => $database ?: 'main',
            'charset' => 'UTF-8',
            'collation' => 'BINARY',
            'server_timezone' => null,
            'user_version' => isset($row[0]) ? (int) $row[0] : 0,
            'connection_status' => 'connected',
        ];
    }

    private function ensureTable(PDO $pdo, string $table): void
    {
        $this->validateIdentifier($table);
        $row = $pdo->query(
            "SELECT COUNT(*) FROM sqlite_master WHERE type IN ('table', 'view') AND name=" . $this->quoteLiteral($table)
        )->fetchColumn();
        if ((int) $row === 0) {
            throw new DatabaseException("Table not found: " . $table);
        }
    }

    /**
     * Quote an identifier for SQLite; returns the double-quoted form.
     */
    public function quote(string $identifier): string
    {
        $this->validateIdentifier($identifier);
        return '"' . str_replace('"', '""', $identifier) . '"';
    }

    public function quoteLiteral(string $identifier): string
    {
        $this->validateIdentifier($identifier);
        return "'" . str_replace("'", "''", $identifier) . "'";
    }

    public function validateIdentifier(string $name): void
    {
        if ($name === '' || !preg_match('/^[A-Za-z0-9_$]{1,64}$/', $name) === 1) {
            throw new DatabaseException(sprintf('Invalid identifier "%s".', $name));
        }
    }

    /**
     * @param list<string> $params
     */
    private function fetch(PDO $pdo, string $sql, array $params): array
    {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}
