<?php

declare(strict_types=1);

namespace Assistant\Database\Query;

/**
 * Normalized result of a query execution. Rows are associative (column => value),
 * cells are capped and binary values are base64-encoded so responses stay JSON-safe.
 */
final class QueryResult
{
    /**
     * @param list<string> $columns
     * @param list<array<string, mixed>> $rows
     */
    public function __construct(
        public readonly string $sql,
        public readonly string $kind,
        public readonly array $columns,
        public readonly array $rows,
        public readonly int $returned,
        public readonly ?int $affected,
        public readonly float $durationMs,
        public readonly bool $truncated,
        public readonly ?string $lastInsertId = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'sql' => $this->sql,
            'kind' => $this->kind,
            'columns' => $this->columns,
            'rows' => $this->rows,
            'returned' => $this->returned,
            'affected' => $this->affected,
            'duration_ms' => $this->durationMs,
            'truncated' => $this->truncated,
            'last_insert_id' => $this->lastInsertId,
        ];
    }
}
