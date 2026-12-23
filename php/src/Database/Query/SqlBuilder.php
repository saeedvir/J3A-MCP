<?php

declare(strict_types=1);

namespace Assistant\Database\Query;

use Assistant\Exception\DatabaseException;

/**
 * Builds safe SQL fragments from validated identifiers and placeholder parameters.
 * Agents can never inject raw SQL fragments: only identifier names, column names,
 * operators from a fixed set, and bind values are accepted.
 */
final class SqlBuilder
{
    public const WHERE_OPERATORS = ['=', '<>', '!=', '<', '<=', '>', '>=', 'LIKE', 'NOT LIKE', 'IN', 'NOT IN', 'IS NULL', 'IS NOT NULL'];

    /** Identifier rules: letters, digits, underscore, dollar (SQLite); max 128. */
    public static function validateIdentifier(string $name, string $label = 'identifier'): string
    {
        if ($name === '' || !preg_match('/^[A-Za-z0-9_$]{1,128}$/', $name) === 1) {
            throw new DatabaseException(sprintf('Invalid %s "%s": only letters, digits, "_" and "$" are allowed (max 128 chars).', $label, $name));
        }
        // Reserved-word risk is neutralized by driver-level identifier quoting.
        return $name;
    }

    /**
     * Build a WHERE clause from filters.
     *
     * @param array<string, mixed> $filters column => value | array{operator: string, value: mixed}
     * @param callable(string): string $quote identifier quoter
     * @return array{clause: string, params: list<mixed>}
     */
    public static function where(array $filters, callable $quote): array
    {
        if ($filters === []) {
            throw new DatabaseException('At least one filter is required.');
        }
        $parts = [];
        $params = [];
        foreach ($filters as $column => $spec) {
            self::validateIdentifier((string) $column, 'column name');
            if (is_array($spec)) {
                $operator = strtoupper((string) ($spec['operator'] ?? ''));
                $value = $spec['value'] ?? null;
                if (!in_array($operator, self::WHERE_OPERATORS, true)) {
                    throw new DatabaseException(sprintf('Unsupported filter operator "%s". Use one of: %s.', $operator, implode(', ', self::WHERE_OPERATORS)));
                }
            } else {
                $operator = '=';
                $value = $spec;
            }

            $col = $quote((string) $column);
            switch ($operator) {
                case 'IS NULL':
                case 'IS NOT NULL':
                    $parts[] = sprintf('%s IS %s NULL', $col, $operator === 'IS NULL' ? '' : 'NOT');
                    break;
                case 'IN':
                case 'NOT IN':
                    if (!is_array($value)) {
                        throw new DatabaseException(sprintf('Filter on column "%s": operator %s requires an array of values.', $column, $operator));
                    }
                    if ($value === []) {
                        throw new DatabaseException(sprintf('Filter on column "%s": operator %s requires at least one value.', $column, $operator));
                    }
                    if (count($value) > 200) {
                        throw new DatabaseException('A filter may reference at most 200 values per IN list.');
                    }
                    $marks = [];
                    foreach (array_values($value) as $v) {
                        self::bindable($v, sprintf('column "%s"', $column));
                        $params[] = $v;
                        $marks[] = '?';
                    }
                    $parts[] = sprintf('%s %s (%s)', $col, $operator, implode(', ', $marks));
                    break;
                case 'LIKE':
                case 'NOT LIKE':
                    $parts[] = sprintf('%s %s ?', $col, $operator);
                    $params[] = self::bindable($value, sprintf('column "%s"', $column));
                    break;
                default:
                    $parts[] = $col . ' ' . $operator . ' ?';
                    $params[] = self::bindable($value, sprintf('column "%s"', $column));
            }
        }
        return ['clause' => implode(' AND ', $parts), 'params' => $params];
    }

    /**
     * @param list<string>|string $orderBy "col" | "col DESC" | ["col", "col2 DESC"]
     * @return array{clause: string, params: list<mixed>}
     */
    public static function orderBy(string|array $orderBy, callable $quote, bool $required = true): array
    {
        if ($orderBy === '' || $orderBy === []) {
            if ($required) {
                throw new DatabaseException('order_by requires at least one column.');
            }
            return ['clause' => '', 'params' => []];
        }
        $items = is_array($orderBy) ? $orderBy : [$orderBy];
        $parts = [];
        foreach ($items as $item) {
            if (is_string($item)) {
                // Accept "col", "col ASC" or "col DESC" as a single string.
                if (preg_match('/^\s*(.+?)\s+(ASC|DESC)\s*$/i', $item, $m)) {
                    $item = [trim($m[1]), strtoupper($m[2])];
                } else {
                    $item = [trim($item)];
                }
            }
            if (!is_array($item) || !array_is_list($item) || count($item) < 1 || count($item) > 2) {
                throw new DatabaseException('order_by entries must be a column name or [column, "ASC"|"DESC"].');
            }
            $col = (string) $item[0];
            $dir = count($item) === 2 ? strtoupper((string) $item[1]) : 'ASC';
            if ($dir !== 'ASC' && $dir !== 'DESC') {
                throw new DatabaseException(sprintf('Invalid sort direction "%s".', $dir));
            }
            self::validateIdentifier($col, 'order_by column');
            $parts[] = $quote($col) . ' ' . $dir;
        }
        return ['clause' => implode(', ', $parts), 'params' => []];
    }

    /**
     * @param list<string> $columns
     */
    public static function columns(string|array $columns, callable $quote): string
    {
        if ($columns === '' || $columns === []) {
            return '*';
        }
        $items = is_array($columns) ? $columns : [$columns];
        $out = [];
        $sawWildcard = false;
        foreach ($items as $col) {
            if (!is_string($col) || $col === '') {
                throw new DatabaseException('columns must contain non-empty strings.');
            }
            if ($col === '*') {
                $sawWildcard = true;
                continue;
            }
            $out[] = $col;
        }
        if ($sawWildcard) {
            if ($out !== []) {
                throw new DatabaseException('"*" must be the only column when selecting all columns.');
            }
            return '*';
        }
        $quoted = [];
        foreach ($out as $col) {
            self::validateIdentifier($col, 'column name');
            $quoted[] = $quote($col);
        }
        return implode(', ', $quoted);
    }

    /**
     * Validate a bind value: scalars and small arrays only.
     *
     * @param mixed $value
     */
    private static function bindable(mixed $value, string $label): mixed
    {
        if (is_array($value)) {
            throw new DatabaseException(sprintf('Filter value for %s must be a scalar.', $label));
        }
        if (is_string($value) && strlen($value) > 8192) {
            throw new DatabaseException(sprintf('Filter value for %s exceeds 8192 bytes.', $label));
        }
        if (is_resource($value) || is_object($value)) {
            throw new DatabaseException(sprintf('Filter value for %s is not a valid scalar.', $label));
        }
        if (is_float($value) && (is_nan($value) || is_infinite($value))) {
            throw new DatabaseException(sprintf('Filter value for %s must be a finite number.', $label));
        }
        return $value;
    }
}
