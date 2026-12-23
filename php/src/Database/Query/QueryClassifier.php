<?php

declare(strict_types=1);

namespace Assistant\Database\Query;

use Assistant\Exception\DatabaseException;

/**
 * Classifies SQL statements and enforces single-statement execution.
 *
 * This is a lexical pre-filter (leading keyword detection + top-level semicolon
 * counting outside quotes and comments). It is NOT the security boundary: the
 * executor additionally refuses multi-statement execution at the PDO driver
 * level and the database account's own grants limit what any statement can do.
 */
final class QueryClassifier
{
    public const KINDS = [
        'select', 'show', 'describe', 'explain',
        'insert', 'update', 'delete', 'replace',
        'create', 'alter', 'drop', 'truncate',
        'call', 'grant', 'set', 'use', 'lock', 'transaction', 'other',
    ];

    /** Modifier keywords allowed between EXPLAIN and the explained statement. */
    private const EXPLAIN_MODIFIERS = [
        'ANALYZE', 'EXTENDED', 'PARTITIONS', 'FORMAT', 'TRADITIONAL',
        'JSON', 'TREE', 'QUERY', 'PLAN', 'VERBOSE', 'FOR', 'CONNECTION',
    ];

    /**
     * @return array{kind: string, statement: string}
     *
     * @throws DatabaseException when the input contains more than one statement
     */
    public function classify(string $sql): array
    {
        $trimmed = trim($sql);
        if ($trimmed === '') {
            throw new DatabaseException('An SQL statement is required.');
        }
        $this->assertSingleStatement($trimmed);
        if ($this->containsIntoOutfile($trimmed)) {
            throw new DatabaseException('SELECT ... INTO OUTFILE/DUMPFILE is not permitted.');
        }
        return ['kind' => $this->kindOf($trimmed), 'statement' => $trimmed];
    }

    /**
     * @throws DatabaseException
     */
    public function assertSingleStatement(string $sql): void
    {
        $depth = 0;
        $inSingle = $inDouble = $inBacktick = $inLine = false;
        $inBlock = false;
        $length = strlen($sql);
        for ($i = 0; $i < $length; $i++) {
            $ch = $sql[$i];
            $next = $i + 1 < $length ? $sql[$i + 1] : '';
            if ($inLine) {
                if ($ch === "\n") {
                    $inLine = false;
                }
                continue;
            }
            if ($inBlock) {
                if ($ch === '*' && $next === '/') {
                    $inBlock = false;
                    $i++;
                }
                continue;
            }
            if ($inSingle) {
                if ($ch === '\\' && $next !== '') {
                    $i++; // escaped character (\' \\ \" ...) — skip both.
                } elseif ($ch === "'") {
                    if ($next === "'") {
                        $i++; // doubled quote ("''") stays inside the string.
                    } else {
                        $inSingle = false;
                    }
                }
                continue;
            }
            if ($inDouble) {
                if ($ch === '\\' && $next !== '') {
                    $i++;
                } elseif ($ch === '"') {
                    if ($next === '"') {
                        $i++;
                    } else {
                        $inDouble = false;
                    }
                }
                continue;
            }
            if ($inBacktick) {
                if ($ch === '`') {
                    if ($next === '`') {
                        $i++; // doubled backtick inside a quoted identifier.
                    } else {
                        $inBacktick = false;
                    }
                }
                continue;
            }
            switch (true) {
                case $ch === '#' || ($ch === '-' && $next === '-'):
                    $inLine = true;
                    break;
                case $ch === '/' && $next === '*':
                    $inBlock = true;
                    $i++;
                    break;
                case $ch === "'":
                    $inSingle = true;
                    break;
                case $ch === '"':
                    $inDouble = true;
                    break;
                case $ch === '`':
                    $inBacktick = true;
                    break;
                case $ch === '(':
                    $depth++;
                    break;
                case $ch === ')':
                    $depth--;
                    break;
                case $ch === ';' && $depth === 0:
                    $rest = $this->stripTrailingComments(substr($sql, $i + 1));
                    if (trim($rest) !== '') {
                        throw new DatabaseException('Only a single SQL statement is allowed.');
                    }
                    break;
            }
        }
        if ($inBlock || $inSingle || $inDouble || $inBacktick) {
            throw new DatabaseException('Unbalanced quotes or comments in the SQL statement.');
        }
        if ($depth !== 0) {
            throw new DatabaseException('Unbalanced parentheses in the SQL statement.');
        }
    }

    private function kindOf(string $sql, int $guard = 0): string
    {
        if ($guard > 3) {
            return 'other';
        }
        $stmt = $this->stripLeadingComments($sql);
        if (!preg_match('/^([A-Za-z_]+)/', $stmt, $m)) {
            return 'other';
        }
        switch (strtoupper($m[1])) {
            case 'SELECT':
                return 'select';
            case 'WITH':
                return $this->kindOfWith($stmt);
            case 'SHOW':
                return 'show';
            case 'DESCRIBE':
            case 'DESC':
                return 'describe';
            case 'EXPLAIN':
                return $this->kindOfExplain($stmt, $guard);
            case 'INSERT':
                return 'insert';
            case 'UPDATE':
                return 'update';
            case 'DELETE':
                return 'delete';
            case 'REPLACE':
                return 'replace';
            case 'CREATE':
                return 'create';
            case 'ALTER':
                return 'alter';
            case 'DROP':
                return 'drop';
            case 'TRUNCATE':
                return 'truncate';
            case 'CALL':
                return 'call';
            case 'GRANT':
            case 'REVOKE':
                return 'grant';
            case 'SET':
                return 'set';
            case 'USE':
                return 'use';
            case 'LOCK':
            case 'UNLOCK':
                return 'lock';
            case 'BEGIN':
            case 'COMMIT':
            case 'ROLLBACK':
                return 'transaction';
            default:
                return 'other';
        }
    }

    /**
     * A CTE (WITH ...) is classified by its main statement, not blindly as SELECT:
     * data-modifying CTEs / WITH ... DELETE/UPDATE/INSERT must not take the read path.
     */
    private function kindOfWith(string $stmt): string
    {
        $tokens = $this->tokens($stmt);
        for ($i = 1; $i < count($tokens); $i++) {
            $token = $tokens[$i];
            if ($token['depth'] !== 0) {
                continue;
            }
            $word = $token['word'];
            if ($word === 'SELECT') {
                return 'select';
            }
            if (in_array($word, ['INSERT', 'UPDATE', 'DELETE', 'REPLACE'], true)) {
                return strtolower($word);
            }
        }
        return 'other';
    }

    /**
     * EXPLAIN is read-only only when it explains a read statement. EXPLAIN ANALYZE
     * (or EXPLAIN of a DML statement) inherits the inner statement's kind so it
     * cannot bypass write/destructive capability checks.
     */
    private function kindOfExplain(string $stmt, int $guard): string
    {
        $tokens = $this->tokens($stmt);
        for ($i = 1; $i < count($tokens); $i++) {
            $token = $tokens[$i];
            if ($token['depth'] !== 0) {
                continue;
            }
            if (in_array($token['word'], self::EXPLAIN_MODIFIERS, true)) {
                continue;
            }
            $innerKind = $this->kindOf(substr($stmt, $token['offset']), $guard + 1);
            return in_array($innerKind, ['select', 'show', 'describe'], true) ? 'explain' : $innerKind;
        }
        return 'other';
    }

    private function containsIntoOutfile(string $sql): bool
    {
        $tokens = $this->tokens($sql);
        $count = count($tokens);
        for ($i = 0; $i < $count - 1; $i++) {
            if ($tokens[$i]['word'] !== 'INTO') {
                continue;
            }
            $next = $tokens[$i + 1]['word'];
            if ($next === 'OUTFILE' || $next === 'DUMPFILE') {
                return true;
            }
        }
        return false;
    }

    /**
     * Lexical word tokens outside quotes/comments, with their nesting depth and byte offset.
     *
     * @return list<array{word: string, offset: int, depth: int}>
     */
    private function tokens(string $sql): array
    {
        $tokens = [];
        $depth = 0;
        $inSingle = $inDouble = $inBacktick = $inLine = $inBlock = false;
        $length = strlen($sql);
        for ($i = 0; $i < $length; $i++) {
            $ch = $sql[$i];
            $next = $i + 1 < $length ? $sql[$i + 1] : '';
            if ($inLine) {
                if ($ch === "\n") {
                    $inLine = false;
                }
                continue;
            }
            if ($inBlock) {
                if ($ch === '*' && $next === '/') {
                    $inBlock = false;
                    $i++;
                }
                continue;
            }
            if ($inSingle) {
                if ($ch === '\\' && $next !== '') {
                    $i++;
                } elseif ($ch === "'") {
                    if ($next === "'") {
                        $i++;
                    } else {
                        $inSingle = false;
                    }
                }
                continue;
            }
            if ($inDouble) {
                if ($ch === '\\' && $next !== '') {
                    $i++;
                } elseif ($ch === '"') {
                    if ($next === '"') {
                        $i++;
                    } else {
                        $inDouble = false;
                    }
                }
                continue;
            }
            if ($inBacktick) {
                if ($ch === '`') {
                    if ($next === '`') {
                        $i++;
                    } else {
                        $inBacktick = false;
                    }
                }
                continue;
            }
            if ($ch === '#' || ($ch === '-' && $next === '-')) {
                $inLine = true;
                continue;
            }
            if ($ch === '/' && $next === '*') {
                $inBlock = true;
                $i++;
                continue;
            }
            if ($ch === "'") {
                $inSingle = true;
                continue;
            }
            if ($ch === '"') {
                $inDouble = true;
                continue;
            }
            if ($ch === '`') {
                $inBacktick = true;
                continue;
            }
            if ($ch === '(') {
                $depth++;
                continue;
            }
            if ($ch === ')') {
                $depth--;
                continue;
            }
            if (ctype_alpha($ch) || $ch === '_') {
                $start = $i;
                $i++;
                while ($i < $length && (ctype_alnum($sql[$i]) || $sql[$i] === '_' || $sql[$i] === '$')) {
                    $i++;
                }
                $tokens[] = [
                    'word' => strtoupper(substr($sql, $start, $i - $start)),
                    'offset' => $start,
                    'depth' => $depth,
                ];
                $i--;
            }
        }
        return $tokens;
    }

    private function stripLeadingComments(string $sql): string
    {
        $s = $sql;
        while (true) {
            $s = ltrim($s);
            if (str_starts_with($s, '#') || str_starts_with($s, '--')) {
                $nl = strpos($s, "\n");
                if ($nl === false) {
                    return '';
                }
                $s = substr($s, $nl + 1);
                continue;
            }
            if (str_starts_with($s, '/*')) {
                $end = strpos($s, '*/');
                if ($end === false) {
                    return '';
                }
                $s = substr($s, $end + 2);
                continue;
            }
            return $s;
        }
    }

    /**
     * Remove trailing whitespace and trailing comments (line or block) one at a time,
     * so that only a genuine second statement counts as a violation.
     */
    private function stripTrailingComments(string $sql): string
    {
        while (true) {
            $s = rtrim($sql);
            if ($s === '') {
                return '';
            }
            if (preg_match('/^(.*?)(--[^\n]*|#[^\n]*|\/\*.*?\*\/)\s*$/s', $s, $m)) {
                $sql = $m[1];
                continue;
            }
            return $s;
        }
    }
}
