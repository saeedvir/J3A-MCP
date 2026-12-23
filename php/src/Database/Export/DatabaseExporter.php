<?php

declare(strict_types=1);

namespace Assistant\Database\Export;

use Assistant\Core\Config;
use Assistant\Database\DatabaseManager;
use Assistant\Database\Drivers\DatabaseDriverInterface;
use Assistant\Exception\DatabaseException;
use PDO;
use PDOStatement;

/**
 * PDO-based table/database export to CSV or SQL. No shell tools: everything is
 * streamed through PHP in bounded chunks, capped at max_export_size, and written
 * to a protected directory (storage/exports by default) that is never served.
 */
final class DatabaseExporter
{
    private const CHUNK_ROWS = 500;

    public function __construct(
        private readonly Config $config,
        private readonly DatabaseManager $manager,
        private readonly \Assistant\Logging\AuditLogger $audit,
    ) {
    }

    /**
     * Export one table (optionally filtered) to CSV or SQL.
     *
     * @return array<string, mixed>
     */
    public function exportTable(string $connection, ?string $database, string $table, string $format, string $where, array $params, ?int $limit, string $order): array
    {
        $driver = $this->manager->driverFor($connection);
        $quotedTable = $this->tableRef($driver, $connection, $database, $table);
        $pdo = $this->manager->pdo($connection);

        $select = 'SELECT * FROM ' . $quotedTable;
        if ($where !== '') {
            $select .= ' WHERE ' . $where;
        }
        if ($order !== '') {
            $select .= ' ORDER BY ' . $order;
        }
        if ($limit !== null) {
            $select .= ' LIMIT ' . (int) $limit;
        }

        // Statement preparation and the first chunk are inside the error wrapper so
        // a driver error never escapes with raw DSN/credential text.
        try {
            $stmt = $this->prepare($pdo, $select, $params);
            // The first chunk is fetched before the file header is written because it
            // carries the column names; chunked fetch() calls keep memory bounded.
            $queue = $this->fetchChunk($stmt);
        } catch (\Throwable $e) {
            throw new DatabaseException('Export failed: ' . $this->sanitize($e), 0, $e);
        }
        $columns = $queue === [] ? [] : array_keys($queue[0]);

        $file = $this->prepareFile($table, $format);
        $fh = fopen($file, 'wb');
        if ($fh === false) {
            throw new DatabaseException('The export directory is not writable.');
        }

        $bytes = 0;
        $rows = 0;
        $start = hrtime(true);
        $maxExport = (int) $this->config->get('database.max_export_size', 52_428_800);
        try {
            if ($format === 'csv') {
                $bytes += $this->writeCsvHeader($fh, $columns);
            } else {
                $bytes += $this->writeSqlHeader($driver, $pdo, $database, $table, $columns, $fh);
            }
            while ($queue !== []) {
                foreach ($queue as $row) {
                    $rows++;
                    $line = $format === 'csv'
                        ? $this->csvLine($row, $columns)
                        : $this->sqlInsertLine($row, $columns, $driver, $table);
                    $bytes += strlen($line);
                    if ($bytes > $maxExport) {
                        throw new DatabaseException(sprintf(
                            'Export exceeded the %d byte limit. Raise database.max_export_size or narrow the query.',
                            $maxExport,
                        ));
                    }
                    fwrite($fh, $line);
                }
                $queue = $this->fetchChunk($stmt);
            }
            if ($format === 'sql') {
                $tail = 'COMMIT;' . "\n";
                $bytes += strlen($tail);
                if ($bytes > $maxExport) {
                    throw new DatabaseException(sprintf(
                        'Export exceeded the %d byte limit. Raise database.max_export_size or narrow the query.',
                        $maxExport,
                    ));
                }
                fwrite($fh, $tail);
            }
        } catch (\Throwable $e) {
            @fclose($fh);
            @unlink($file);
            if ($e instanceof DatabaseException) {
                throw $e;
            }
            throw new DatabaseException('Export failed: ' . $this->sanitize($e), 0, $e);
        }
        fclose($fh);

        $size = (int) @filesize($file);
        $result = [
            'connection' => $connection,
            'table' => $table,
            'format' => $format,
            'file' => basename($file),
            'rows' => $rows,
            'columns' => $columns,
            'size_bytes' => $size,
            'duration_ms' => (int) round((hrtime(true) - $start) / 1_000_000),
        ];
        $this->audit->record('db.export', ['connection' => $connection, 'table' => $table, 'format' => $format, 'rows' => $rows, 'size_bytes' => $size]);
        return $result;
    }

    /**
     * Export every table of a database.
     *
     * @return array<string, mixed>
     */
    public function exportDatabase(string $connection, string $database, string $format, int $maxTables): array
    {
        $driver = $this->manager->driverFor($connection);
        $pdo = $this->manager->pdo($connection);
        $tables = $driver->listTables($pdo, $database === '' ? null : $database);
        if (count($tables) > $maxTables) {
            throw new DatabaseException(sprintf('Database has %d tables; at most %d may be exported per call.', count($tables), $maxTables));
        }

        $files = [];
        $totalRows = 0;
        $totalBytes = 0;
        $maxExport = (int) $this->config->get('database.max_export_size', 52_428_800);
        foreach ($tables as $table) {
            $name = (string) ($table['table_name'] ?? $table['name'] ?? '');
            if ($name === '') {
                continue;
            }
            $result = $this->exportTable($connection, $database === '' ? null : $database, $name, $format, '', [], null, '');
            $files[] = $result['file'];
            $totalRows += (int) $result['rows'];
            $totalBytes += (int) $result['size_bytes'];
            if ($totalBytes > $maxExport) {
                // The per-table cap is not enough for a whole-database export: keep the
                // protected directory clean rather than leaving a partial snapshot.
                $dir = $this->exportDir();
                foreach ($files as $file) {
                    @unlink($dir . '/' . $file);
                }
                throw new DatabaseException(sprintf(
                    'Database export exceeded the %d byte limit. Raise database.max_export_size or export tables individually.',
                    $maxExport,
                ));
            }
        }

        return [
            'connection' => $connection,
            'database' => $database === '' ? 'default' : $database,
            'format' => $format,
            'tables' => count($files),
            'rows' => $totalRows,
            'files' => $files,
        ];
    }

    /**
     * @return array{exports: list<array<string, mixed>>, total: int}
     */
    public function status(): array
    {
        $dir = $this->exportDir();
        $files = array_merge(
            glob($dir . '/*.csv', GLOB_NOCHECK) ?: [],
            glob($dir . '/*.sql', GLOB_NOCHECK) ?: [],
        );
        $exports = [];
        foreach (array_values(array_unique($files)) as $file) {
            if (!is_file($file)) {
                continue;
            }
            $exports[] = [
                'file' => basename($file),
                'size_bytes' => (int) @filesize($file),
                'modified' => gmdate('Y-m-d\TH:i:s\Z', (int) @filemtime($file)),
            ];
        }
        usort($exports, static fn (array $a, array $b): int => strcmp($a['file'], $b['file']));
        return ['exports' => $exports, 'total' => count($exports)];
    }

    private function exportDir(): string
    {
        $dir = (string) $this->config->get('database.export_directory', 'storage/exports');
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new DatabaseException('The export directory is not available.');
        }
        return $dir;
    }

    /**
     * Fetch one bounded chunk of rows (row-by-row, no driver-specific fetchAll()
     * argument forms).
     *
     * @return list<array<string, mixed>>
     */
    private function fetchChunk(PDOStatement $stmt): array
    {
        $chunk = [];
        for ($i = 0; $i < self::CHUNK_ROWS; $i++) {
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row === false) {
                break;
            }
            $chunk[] = $row;
        }
        return $chunk;
    }

    /**
     * @param list<string> $columns
     */
    private function prepareFile(string $table, string $format): string
    {
        $dir = $this->exportDir();
        $safeTable = (string) preg_replace('/[^A-Za-z0-9_-]/', '', $table);
        if ($safeTable === '') {
            $safeTable = 'table';
        }
        $ext = $format === 'sql' ? 'sql' : 'csv';
        // A random suffix makes same-second exports distinct instead of overwriting
        // (or reusing) a previous file.
        return $dir . '/export-' . gmdate('Ymd-His') . '-' . $safeTable . '-' . bin2hex(random_bytes(4)) . '.' . $ext;
    }

    /** @param list<string> $columns */
    private function writeCsvHeader($fh, array $columns): int
    {
        $line = $this->csvLine(array_fill(0, count($columns), null), $columns);
        return fwrite($fh, $line);
    }

    /**
     * @param array<string, mixed> $row
     * @param list<string> $columns
     */
    private function csvLine(array $row, array $columns): string
    {
        $parts = [];
        foreach ($columns as $col) {
            $value = $row[$col] ?? null;
            if ($value === null) {
                $parts[] = '';
                continue;
            }
            if (is_array($value)) {
                $value = base64_encode((string) json_encode($value, JSON_THROW_ON_ERROR));
                $parts[] = 'b64:' . $value;
                continue;
            }
            if (!is_scalar($value)) {
                $parts[] = '';
                continue;
            }
            $value = (string) $value;
            if (function_exists('mb_check_encoding') && !mb_check_encoding($value, 'UTF-8')) {
                $parts[] = 'b64:' . base64_encode($value);
                continue;
            }
            if (preg_match('/[",\n\r]/', $value) === 1) {
                $value = '"' . str_replace('"', '""', $value) . '"';
            }
            $parts[] = $value;
        }
        return implode(',', $parts) . "\n";
    }

    /**
     * @param list<string> $columns
     */
    private function writeSqlHeader(DatabaseDriverInterface $driver, PDO $pdo, ?string $database, string $table, array $columns, $fh): int
    {
        $head = '-- Generated by P3A - PHP AI Assistant MCP at ' . gmdate('Y-m-d\TH:i:s\Z') . "\n";
        $create = $driver->createStatement($pdo, $database, $table);
        if (is_string($create) && $create !== '') {
            $head .= rtrim($create, ";") . ";\n\n";
        }
        $head .= 'BEGIN;' . "\n";
        return fwrite($fh, $head);
    }

    /**
     * @param array<string, mixed> $row
     * @param list<string> $columns
     */
    private function sqlInsertLine(array $row, array $columns, DatabaseDriverInterface $driver, string $table): string
    {
        $quotedTable = $driver->quoteIdentifier($table);
        $colList = implode(', ', array_map(static fn (string $c): string => $driver->quoteIdentifier($c), $columns));
        $values = [];
        foreach ($columns as $col) {
            $values[] = $this->sqlLiteral($row[$col] ?? null, $driver);
        }
        return sprintf('INSERT INTO %s (%s) VALUES (%s);' . "\n", $quotedTable, $colList, implode(', ', $values));
    }

    private function sqlLiteral(mixed $value, DatabaseDriverInterface $driver): string
    {
        if ($value === null) {
            return 'NULL';
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        if (is_array($value)) {
            $inner = json_encode($value, JSON_THROW_ON_ERROR | JSON_HEX_APOSTROPHE | JSON_HEX_QUOT);
            $value = base64_encode((string) $inner);
        }
        $value = (string) $value;
        if (function_exists('mb_check_encoding') && !mb_check_encoding($value, 'UTF-8')) {
            return 'X' . "'" . bin2hex($value) . "'";
        }
        $escaped = str_replace(['\\', "'"], ['\\\\', "''"], $value);
        return "'" . $escaped . "'";
    }

    /**
     * @param array<int|string, mixed> $params
     */
    private function prepare(PDO $pdo, string $sql, array $params): \PDOStatement
    {
        $stmt = $pdo->prepare($sql);
        foreach (array_values($params) as $i => $value) {
            if ($value === null) {
                $stmt->bindValue($i + 1, null, PDO::PARAM_NULL);
            } elseif (is_bool($value)) {
                $stmt->bindValue($i + 1, $value ? 1 : 0, PDO::PARAM_INT);
            } elseif (is_int($value)) {
                $stmt->bindValue($i + 1, $value, PDO::PARAM_INT);
            } else {
                $stmt->bindValue($i + 1, $value, PDO::PARAM_STR);
            }
        }
        $stmt->execute();
        return $stmt;
    }

    /**
     * Qualify a table with the explicitly requested schema when it differs from the
     * connection's configured database. SQLite ignores the schema (one file = one DB).
     */
    private function tableRef(DatabaseDriverInterface $driver, string $connection, ?string $database, string $table): string
    {
        $quoted = $driver->quoteIdentifier($table);
        if ($driver->driverName() === 'sqlite' || $database === null || $database === '') {
            return $quoted;
        }
        $configured = (string) ($this->manager->connection($connection)['database'] ?? '');
        if ($database === $configured) {
            return $quoted;
        }
        return $driver->quoteIdentifier($database) . '.' . $quoted;
    }

    /**
     * Reduce a driver error to a credential-safe one-liner.
     */
    private function sanitize(\Throwable $e): string
    {
        $message = $e->getMessage();
        $message = preg_replace("/user '[^']*'/i", "user '[redacted]'", $message) ?? $message;
        $message = preg_replace('/password=[^&;\s]+/i', 'password=[redacted]', $message) ?? $message;
        return substr($message, 0, 300);
    }
}
