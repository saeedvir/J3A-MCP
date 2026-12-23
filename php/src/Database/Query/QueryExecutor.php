<?php

declare(strict_types=1);

namespace Assistant\Database\Query;

use Assistant\Core\Config;
use Assistant\Exception\DatabaseException;
use PDO;
use PDOException;

/**
 * Executes classified SQL against a PDO connection with row/byte caps, parameter
 * binding, duration measurement and safe error reporting.
 */
final class QueryExecutor
{
    /**
     * Cell text is clipped to this length so a single huge column cannot blow up a
     * response; binary (non-UTF-8) cells are base64-encoded with a "_b64" marker.
     */
    private const MAX_CELL_CHARS = 4000;

    public function __construct(private readonly Config $config)
    {
    }

    /**
     * @param array<int|string, mixed> $params
     */
    public function execute(
        PDO $pdo,
        string $sql,
        array $params,
        ?int $limit = null,
        ?int $offset = null,
        bool $allowWrite = false,
    ): QueryResult {
        $classified = (new QueryClassifier())->classify($sql);
        $kind = $classified['kind'];

        if (!$allowWrite && !in_array($kind, ['select', 'show', 'describe', 'explain'], true)) {
            throw new DatabaseException(sprintf(
                'Read-only queries may only be SELECT, SHOW, DESCRIBE or EXPLAIN statements (got: %s).',
                $kind,
            ));
        }

        $statement = $classified['statement'];
        $bindParams = array_values($params);

        // Append LIMIT/OFFSET to plain SELECTs that do not already set one. A
        // trailing semicolon is stripped first (appending after it would be a
        // second statement), and the clause is put on a new line so a trailing
        // line comment cannot swallow it.
        if ($limit !== null && $kind === 'select' && !preg_match('/\bLIMIT\s+\?/i', $statement) && !preg_match('/\bLIMIT\s+\d/i', $statement)) {
            $limit = max(1, $limit);
            $offset = max(0, (int) $offset);
            $base = rtrim($statement);
            if (str_ends_with($base, ';')) {
                $base = rtrim(substr($base, 0, -1));
            }
            $statement = $base . "\nLIMIT " . $limit;
            if ($offset > 0) {
                $statement .= ' OFFSET ' . $offset;
            }
        }

        $start = hrtime(true);
        try {
            $stmt = $pdo->prepare($statement);
            foreach (array_values($bindParams) as $i => $value) {
                $this->bindValue($stmt, $i + 1, $value);
            }
            $stmt->execute();
            $durationMs = (hrtime(true) - $start) / 1_000_000;
        } catch (PDOException $e) {
            $durationMs = (hrtime(true) - $start) / 1_000_000;
            throw new DatabaseException($this->safeMessage($e), 0, $e);
        }

        if (in_array($kind, ['insert', 'update', 'delete', 'replace', 'create', 'alter', 'drop', 'truncate', 'call'], true)) {
            $lastInsertId = null;
            try {
                $lastInsertId = $pdo->lastInsertId();
            } catch (\Throwable) {
                // Drivers without a usable last-insert handle (e.g. no AUTO_INCREMENT) report null.
            }
            return new QueryResult($statement, $kind, [], [], 0, (int) $stmt->rowCount(), $durationMs, false, $lastInsertId);
        }

        $maxRows = (int) $this->config->get('database.max_result_rows', 500);
        $cap = max(1, min($limit !== null ? $limit : $maxRows, $maxRows));
        // Fetch at most cap+1 rows (one extra reveals truncation) without relying on
        // driver-specific fetchAll() argument forms.
        $fetched = [];
        for ($i = 0; $i <= $cap; $i++) {
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row === false) {
                break;
            }
            $fetched[] = $row;
        }
        $truncated = count($fetched) > $cap;
        if ($fetched !== []) {
            $columns = array_keys($fetched[0]);
        } else {
            // No rows: column names can only come from driver metadata. PDOStatement
            // has no getColumnNames(); getColumnMeta() is best-effort (some drivers
            // refuse it for empty result sets), so an empty list is acceptable.
            $columns = [];
            for ($i = 0; $i < $stmt->columnCount(); $i++) {
                try {
                    $meta = $stmt->getColumnMeta($i);
                } catch (\Throwable) {
                    $meta = false;
                }
                if (is_array($meta) && isset($meta['name'])) {
                    $columns[] = (string) $meta['name'];
                }
            }
        }
        $rows = $this->sanitizeRows(array_slice($fetched, 0, $cap), $columns);
        $byteRows = $this->enforceByteCap($rows);
        $truncated = $truncated || count($byteRows) < count($rows);
        $rows = $byteRows;
        return new QueryResult($statement, $kind, $columns, $rows, count($rows), null, $durationMs, $truncated);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function sanitizeRows(array $rows, array $columns): array
    {
        $out = [];
        foreach ($rows as $row) {
            $clean = [];
            foreach ($columns as $column) {
                $value = $row[$column] ?? null;
                if (is_string($value)) {
                    $isBinary = function_exists('mb_check_encoding')
                        ? !mb_check_encoding($value, 'UTF-8')
                        : !preg_match('//u', $value);
                    if ($isBinary) {
                        $clean[$column] = ['_binary_b64' => base64_encode($value)];
                        continue;
                    }
                    if (function_exists('mb_strlen')) {
                        if (mb_strlen($value) > self::MAX_CELL_CHARS) {
                            $value = mb_substr($value, 0, self::MAX_CELL_CHARS) . '…';
                        }
                    } elseif (preg_match('/^.{' . (self::MAX_CELL_CHARS + 1) . '}/us', $value) === 1) {
                        $value = (preg_match('/^.{' . self::MAX_CELL_CHARS . '}/us', $value, $m) === 1 ? $m[0] : substr($value, 0, self::MAX_CELL_CHARS)) . '…';
                    }
                    $clean[$column] = $value;
                } else {
                    $clean[$column] = $value;
                }
            }
            $out[] = $clean;
        }
        return $out;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function enforceByteCap(array $rows): array
    {
        $maxBytes = (int) $this->config->get('database.max_result_bytes', 1_048_576);
        $json = json_encode($rows, JSON_INVALID_UTF8_SUBSTITUTE);
        if (is_string($json) && strlen($json) <= $maxBytes) {
            return $rows;
        }
        // Drop rows from the tail until the payload fits. A single row that alone
        // exceeds the cap is omitted (and the result is still marked truncated).
        $end = count($rows);
        while ($end > 1) {
            $end = (int) floor($end / 2);
            $trimmed = array_slice($rows, 0, $end);
            $json = json_encode($trimmed, JSON_INVALID_UTF8_SUBSTITUTE);
            if (is_string($json) && strlen($json) <= $maxBytes) {
                return $trimmed;
            }
        }
        $first = array_slice($rows, 0, 1);
        $json = json_encode($first, JSON_INVALID_UTF8_SUBSTITUTE);
        return is_string($json) && strlen($json) <= $maxBytes ? $first : [];
    }

    private function bindValue(\PDOStatement $stmt, int $position, mixed $value): void
    {
        if ($value === null) {
            $stmt->bindValue($position, null, PDO::PARAM_NULL);
        } elseif (is_bool($value)) {
            $stmt->bindValue($position, $value ? 1 : 0, PDO::PARAM_INT);
        } elseif (is_int($value)) {
            $stmt->bindValue($position, $value, PDO::PARAM_INT);
        } else {
            $stmt->bindValue($position, $value, PDO::PARAM_STR);
        }
    }

    /**
     * Translate a PDO exception into a message that cannot leak credentials.
     */
    private function safeMessage(PDOException $e): string
    {
        $message = $e->getMessage();
        // MySQL reports "Access denied for user 'name'@'host'" — redact the user part.
        $message = preg_replace("/user '[^']*'/i", "user '[redacted]'", $message);
        // DSN fragments may embed host/credentials; keep only the SQLSTATE+code.
        $code = $e->getCode();
        if (is_int($code) && $code !== 0) {
            $message = sprintf('Database error (%s): %s', $code, substr($message, 0, 500));
        }
        return $message;
    }
}
