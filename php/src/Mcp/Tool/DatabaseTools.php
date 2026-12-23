<?php

declare(strict_types=1);

namespace Assistant\Mcp\Tool;

use Assistant\Core\Config;
use Assistant\Database\DatabaseManager;
use Assistant\Database\Export\DatabaseExporter;
use Assistant\Database\Query\QueryClassifier;
use Assistant\Database\Query\SqlBuilder;
use Assistant\Database\Schema\SchemaInspector;
use Assistant\Exception\ToolException;
use Assistant\Logging\AuditLogger;

/**
 * Database management tools (30). Every tool operates on explicitly configured
 * connections only, enforces layered permissions (token scope -> global switch ->
 * connection grant -> read-only overrides), and routes destructive operations
 * through the two-phase confirmation workflow.
 *
 * Scopes:
 *   db_read   — discovery, read-only queries, record reads, explain, connection tests
 *   db_write  — insert, update, create/alter tables (schema)
 *   db_delete — delete/truncate (confirmation-gated)
 *   db_drop   — drop table (confirmation-gated, off by default)
 *   db_export — controlled export to protected files
 *   db_schema — DDL: create/alter table
 */
final class DatabaseTools
{
    /** @return array<string, bool> */
    private static function readOnly(): array
    {
        return ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false];
    }

    /** @return array<string, bool> */
    private static function write(bool $destructive): array
    {
        return ['readOnlyHint' => false, 'destructiveHint' => $destructive, 'idempotentHint' => false, 'openWorldHint' => false];
    }

    public function __construct(
        private readonly DatabaseManager $manager,
        private readonly SchemaInspector $inspector,
        private readonly DatabaseExporter $exporter,
        private readonly Config $config,
        private readonly AuditLogger $audit,
    ) {
    }

    public function register(ToolRegistry $registry): void
    {
        $this->registerDiscovery($registry);
        $this->registerQueries($registry);
        $this->registerMutations($registry);
        $this->registerConfirmation($registry);
        $this->registerExport($registry);
    }

    // ------------------------------------------------------------------
    // Argument helpers
    // ------------------------------------------------------------------

    /**
     * @param array<string, mixed> $a
     */
    private function conn(array $a): string
    {
        $name = Input::optionalString($a, 'connection', '', 64, 1);
        return $name === '' ? $this->manager->defaultConnection() : $name;
    }

    /**
     * @param array<string, mixed> $a
     */
    private function db(array $a): ?string
    {
        $name = Input::nullableString($a, 'database', 128);
        return $name === '' ? null : $name;
    }

    /**
     * The effective target database for information_schema and SHOW-based lookups:
     * the explicit "database" argument when given, otherwise the database configured
     * for the connection. MySQL requires a schema name for these queries; SQLite
     * ignores the value (its schema is "main" on the connected file).
     *
     * @param array<string, mixed> $a
     */
    private function targetDatabase(array $a, string $conn): ?string
    {
        $name = $this->db($a);
        if ($name !== null) {
            return $name;
        }
        // SQLite has no server-side schema selection: the connected file is the database,
        // and its drivers report the active schema as "main".
        if ($this->manager->driverFor($conn)->driverName() === 'sqlite') {
            return null;
        }
        $configured = (string) ($this->manager->connection($conn)['database'] ?? '');
        return $configured === '' ? null : $configured;
    }

    /**
     * Quote a table, qualifying it with an explicitly requested schema when it
     * differs from the connection's configured database. SQLite ignores schemas.
     *
     * @param array<string, mixed> $a
     */
    private function tableRef(string $conn, array $a, string $table): string
    {
        $driver = $this->manager->driverFor($conn);
        $quoted = $driver->quoteIdentifier($table);
        if ($driver->driverName() === 'sqlite') {
            return $quoted;
        }
        $explicit = $this->db($a);
        if ($explicit === null) {
            return $quoted;
        }
        $configured = (string) ($this->manager->connection($conn)['database'] ?? '');
        if ($explicit === $configured) {
            return $quoted;
        }
        return $driver->quoteIdentifier($explicit) . '.' . $quoted;
    }

    /**
     * @param array<string, mixed> $ctx
     * @return list<string>
     */
    private function scopes(array $ctx): array
    {
        return array_values((array) ($ctx['token_scopes'] ?? []));
    }

    /**
     * @param array<string, mixed> $ctx
     */
    private function tokenId(array $ctx): string
    {
        return (string) ($ctx['token_id'] ?? '');
    }

    /**
     * @param array<string, mixed> $a
     * @return list<mixed>
     */
    private function params(array $a): array
    {
        $raw = $a['params'] ?? [];
        if (!is_array($raw) || !array_is_list($raw)) {
            throw new ToolException('Argument "params" must be a flat array of values bound in order to ? placeholders.');
        }
        if (count($raw) > 100) {
            throw new ToolException('At most 100 bind parameters are allowed per query.');
        }
        foreach (array_values($raw) as $value) {
            if (!is_scalar($value) && $value !== null) {
                throw new ToolException('Bind parameters must be scalar values or null.');
            }
        }
        return array_values($raw);
    }

    /**
     * The mandatory WHERE filter for the update/delete tools. A missing or empty
     * filter is refused with a clean tool error instead of a PHP notice.
     *
     * @param array<string, mixed> $a
     * @return array<string, mixed>
     */
    private function whereFilters(array $a): array
    {
        $filters = array_key_exists('where', $a) ? (array) $a['where'] : [];
        if ($filters === []) {
            throw new ToolException('Argument "where" must contain at least one filter; unfiltered updates and deletes are refused.');
        }
        return $filters;
    }

    /**
     * Shared WHERE-filter schema: column => scalar or {operator, value}.
     */
    private function whereSchema(bool $required = false): array
    {
        $schema = [
            'type' => 'object',
            'description' => 'WHERE filters. Map a column name to a scalar value (equality), or to {"operator": "<op>", "value": <v>} where <op> is one of: =, <>, !=, <, <=, >, >=, LIKE, NOT LIKE, IN, NOT IN, IS NULL, IS NOT NULL. IN/NOT IN values must be arrays (max 200). Column names are validated; values are bound as parameters, never interpolated. Never put raw SQL here.',
        ];
        if ($required) {
            $schema['minProperties'] = 1;
        }
        return $schema;
    }

    /**
     * Shared "order by" schema: entries are "col" or "col DESC".
     *
     * @return array<string, mixed>
     */
    private function orderBySchema(): array
    {
        return [
            'type' => 'array',
            'description' => 'Ordering entries: "column" or "column DESC"/"column ASC" (max 20).',
            'maxItems' => 20,
            'items' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 128],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function columnDefSchema(): array
    {
        return [
            'type' => 'array',
            'description' => 'Column definitions: {"name", "type", "nullable"?, "default"?, "primary_key"?, "auto_increment"?, "unique"?}.',
            'minItems' => 1,
            'maxItems' => 50,
            'items' => [
                'type' => 'object',
                'properties' => [
                    'name' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 128],
                    'type' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 128],
                    'nullable' => ['type' => 'boolean'],
                    'default' => ['type' => ['string', 'number', 'null']],
                    'primary_key' => ['type' => 'boolean'],
                    'auto_increment' => ['type' => 'boolean'],
                    'unique' => ['type' => 'boolean'],
                ],
                'required' => ['name', 'type'],
                'additionalProperties' => false,
            ],
        ];
    }

    /**
     * Normalize + validate a column-definition list coming from a tool argument.
     *
     * @param array<string, mixed> $a
     * @param list<array<string, mixed>>
     */
    private function columnDefs(array $a, string $key): array
    {
        $raw = $a[$key];
        if (!is_array($raw) || !array_is_list($raw) || $raw === []) {
            throw new ToolException(sprintf('Argument "%s" must be a non-empty array of column definitions.', $key));
        }
        if (count($raw) > 50) {
            throw new ToolException(sprintf('Argument "%s" may contain at most 50 column definitions.', $key));
        }
        $out = [];
        foreach ($raw as $i => $c) {
            if (!is_array($c)) {
                throw new ToolException(sprintf('Column definition %d in "%s" must be an object.', $i, $key));
            }
            $name = (string) ($c['name'] ?? '');
            $type = (string) ($c['type'] ?? '');
            if ($name === '' || $type === '') {
                throw new ToolException(sprintf('Column definition %d in "%s" requires "name" and "type".', $i, $key));
            }
            $out[] = [
                'name' => $name,
                'type' => $type,
                'nullable' => (bool) ($c['nullable'] ?? true),
                'default' => $c['default'] ?? null,
                'has_default' => array_key_exists('default', $c),
                'primary_key' => (bool) ($c['primary_key'] ?? false),
                'auto_increment' => (bool) ($c['auto_increment'] ?? false),
                'unique' => (bool) ($c['unique'] ?? false),
            ];
        }
        return $out;
    }

    /**
     * Build a CREATE TABLE statement for a driver from validated column defs.
     *
     * @param list<array<string, mixed>> $cols
     */
    private function createTableSql(string $conn, string $table, array $cols, bool $ifNotExists, ?string $tableRef = null): string
    {
        $driver = $this->manager->driverFor($conn);
        $isSqlite = $driver->driverName() === 'sqlite';
        $q = static fn (string $id): string => $driver->quoteIdentifier($id);
        $lines = [];
        $pkColumns = [];
        foreach ($cols as $c) {
            $driver->validateColumnType((string) $c['type']);
            $line = $q((string) $c['name']) . ' ' . (string) $c['type'];
            if (!$c['nullable']) {
                $line .= ' NOT NULL';
            }
            if ($c['has_default'] && $c['default'] !== null) {
                $line .= ' DEFAULT ' . $this->ddlLiteral($c['default']);
            } elseif ($c['has_default'] && $c['default'] === null) {
                $line .= ' DEFAULT NULL';
            }
            if ($c['auto_increment'] && !$isSqlite) {
                $line .= ' AUTO_INCREMENT';
            }
            if ($c['primary_key'] && $isSqlite) {
                $line .= ' PRIMARY KEY';
            }
            if ($c['unique']) {
                $line .= ' UNIQUE';
            }
            $lines[] = $line;
            if ($c['primary_key'] && !$isSqlite) {
                $pkColumns[] = (string) $c['name'];
            }
        }
        if ($pkColumns !== [] && !$isSqlite) {
            $lines[] = 'PRIMARY KEY (' . implode(', ', array_map($q, $pkColumns)) . ')';
        }
        return sprintf(
            'CREATE TABLE %s%s (%s)',
            $ifNotExists ? 'IF NOT EXISTS ' : '',
            $tableRef ?? $q($table),
            implode(', ', $lines),
        );
    }

    /**
     * Build ALTER TABLE statement(s) for a driver (SQLite needs one statement per change).
     *
     * @param list<array<string, mixed>> $add
     * @param list<string> $drop
     * @return list<string>
     */
    private function alterTableStatements(string $conn, string $table, array $add, array $drop, ?string $rename, ?string $tableRef = null): array
    {
        $driver = $this->manager->driverFor($conn);
        $q = static fn (string $id): string => $driver->quoteIdentifier($id);
        $qTable = $tableRef ?? $q($table);
        $isSqlite = $driver->driverName() === 'sqlite';
        // Preserve an explicit schema prefix when renaming (MySQL).
        $prefix = '';
        if ($tableRef !== null && ($dot = strpos($tableRef, '.')) !== false) {
            $prefix = substr($tableRef, 0, $dot + 1);
        }

        if ($isSqlite) {
            $statements = [];
            foreach ($add as $c) {
                $driver->validateColumnType((string) $c['type']);
                $line = 'ALTER TABLE ' . $qTable . ' ADD COLUMN ' . $q((string) $c['name']) . ' ' . (string) $c['type'];
                if (!$c['nullable']) {
                    $line .= ' NOT NULL';
                }
                if ($c['has_default'] && $c['default'] !== null) {
                    $line .= ' DEFAULT ' . $this->ddlLiteral($c['default']);
                }
                $statements[] = $line;
            }
            foreach ($drop as $col) {
                $statements[] = 'ALTER TABLE ' . $qTable . ' DROP COLUMN ' . $q((string) $col);
            }
            if ($rename !== null) {
                $statements[] = 'ALTER TABLE ' . $qTable . ' RENAME TO ' . $prefix . $q($rename);
            }
            return $statements;
        }

        $parts = [];
        foreach ($add as $c) {
            $driver->validateColumnType((string) $c['type']);
            $line = $q((string) $c['name']) . ' ' . (string) $c['type'];
            if (!$c['nullable']) {
                $line .= ' NOT NULL';
            }
            if ($c['has_default'] && $c['default'] !== null) {
                $line .= ' DEFAULT ' . $this->ddlLiteral($c['default']);
            }
            $parts[] = 'ADD COLUMN ' . $line;
        }
        foreach ($drop as $col) {
            $parts[] = 'DROP COLUMN ' . $q((string) $col);
        }
        if ($rename !== null) {
            $parts[] = 'RENAME TO ' . $prefix . $q($rename);
        }
        return ['ALTER TABLE ' . $qTable . ' ' . implode(', ', $parts)];
    }

    /**
     * Quote a literal for DDL (column defaults): numbers/bools pass through,
     * strings are single-quoted with doubled quotes.
     */
    private function ddlLiteral(mixed $value): string
    {
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        return "'" . str_replace("'", "''", (string) $value) . "'";
    }

    /**
     * @return array<string, mixed>
     */
    private function confirmationResponse(array $prepared, array $preview): array
    {
        return [
            'confirmation_required' => true,
            'operation_id' => $prepared['operation_id'],
            'challenge' => $prepared['challenge'],
            'expires_at' => $prepared['expires_at_iso'],
            'expires_in_seconds' => $prepared['expires_at'] - time(),
            'preview' => $preview,
            'instruction' => 'Present this preview to the user and ask for explicit approval. Only after approval may db_confirm_operation be called with the operation_id and challenge. The server never executes the operation automatically and cannot re-run an expired or replayed confirmation.',
        ];
    }

    /**
     * Prepare a frozen destructive operation and return the confirmation response.
     * @param array<string, mixed> $operation
     * @param array<string, mixed> $preview
     * @return array<string, mixed>
     */
    private function prepare(array $ctx, string $conn, ?string $db, ?string $table, string $action, array $operation, array $preview, ?string $consequence): array
    {
        $prepared = $this->manager->confirmations()->prepare($this->tokenId($ctx), $operation + [
            'action' => $action,
            'connection' => $conn,
            'database' => $db,
            'table' => $table,
        ]);
        if ($consequence !== null) {
            $preview['consequence'] = $consequence;
        }
        return $this->confirmationResponse($prepared, $preview + ['operation' => $action]);
    }

    // ------------------------------------------------------------------
    // Discovery (13 tools, db_read)
    // ------------------------------------------------------------------

    private function registerDiscovery(ToolRegistry $registry): void
    {
        $connArg = ['connection' => Schema::string('A configured database connection name. Omit to use the default connection.', null, 64)];
        $dbArg = ['database' => Schema::nullableString('Target database name for the connection. Omit to use the connection\'s configured database.', 128)];

        $registry->register(new ClosureTool(
            'db_list_connections',
            'List database connections',
            'List the explicitly configured database connections (names, drivers, enabled/readonly flags and the default connection). No credentials are ever returned.',
            Schema::object([], []),
            ['db_read'],
            function (): array {
                return [
                    'default_connection' => $this->manager->defaultConnection(),
                    'connections' => $this->manager->describeConnections(),
                    'note' => 'Only these configured connections can be used; agents cannot add or override database hosts or credentials.',
                ];
            },
            self::readOnly()
        ));

        $registry->register(new ClosureTool(
            'db_test_connection',
            'Test database connection',
            'Open a connection to a configured database and report engine, version, detected driver and duration. Failure messages are sanitized: credentials are never echoed.',
            Schema::object($connArg + $dbArg),
            ['db_read'],
            function (array $a, array $ctx): array {
                Input::assertKnown($a, ['connection', 'database']);
                $conn = $this->conn($a);
                $this->manager->requireCapability($conn, 'connect', $this->scopes($ctx), 'test a database connection');
                $driver = $this->manager->driverFor($conn);
                $start = hrtime(true);
                $pdo = $this->manager->pdo($conn);
                $engine = $driver->engineInfo($pdo);
                $durationMs = (int) round((hrtime(true) - $start) / 1_000_000);
                return [
                    'connection' => $conn,
                    'driver' => $driver->driverName(),
                    'pdo_driver' => $driver->pdoDriver(),
                    'status' => 'ok',
                    'engine' => $engine['engine'],
                    'version' => $engine['version'],
                    'detected' => $engine['detected'],
                    'note' => $engine['note'] ?? null,
                    'duration_ms' => $durationMs,
                ];
            },
            self::readOnly()
        ));

        $registry->register(new ClosureTool(
            'db_get_server_info',
            'Database server info',
            'Report engine, server version, active database, character set, collation and server timezone for a configured connection.',
            Schema::object($connArg + $dbArg),
            ['db_read'],
            function (array $a, array $ctx): array {
                Input::assertKnown($a, ['connection', 'database']);
                $conn = $this->conn($a);
                $this->manager->requireCapability($conn, 'read', $this->scopes($ctx), 'inspect the database server');
                $driver = $this->manager->driverFor($conn);
                $pdo = $this->manager->pdo($conn);
                $info = $driver->serverInfo($pdo, $this->targetDatabase($a, $conn));
                return $info + ['connection' => $conn, 'driver' => $driver->driverName()];
            },
            self::readOnly()
        ));

        $registry->register(new ClosureTool(
            'db_list_databases',
            'List databases',
            'List the databases the configured account can see (system databases are hidden).',
            Schema::object($connArg + $dbArg),
            ['db_read'],
            function (array $a, array $ctx): array {
                Input::assertKnown($a, ['connection', 'database']);
                $conn = $this->conn($a);
                $this->manager->requireCapability($conn, 'read', $this->scopes($ctx), 'list databases');
                return ['connection' => $conn, 'databases' => $this->inspector->databases($conn)];
            },
            self::readOnly()
        ));

        $registry->register(new ClosureTool(
            'db_list_tables',
            'List tables',
            'List base tables of a database with engine, type and row estimates. Paginated.',
            Schema::object($connArg + $dbArg + [
                'page' => Schema::integer('1-based page number.', 1, 100000, 1),
                'limit' => Schema::integer('Items per page.', 1, 5000, 100),
            ]),
            ['db_read'],
            function (array $a, array $ctx): array {
                Input::assertKnown($a, ['connection', 'database', 'page', 'limit']);
                $conn = $this->conn($a);
                $this->manager->requireCapability($conn, 'read', $this->scopes($ctx), 'list tables');
                $page = Input::optionalInt($a, 'page', 1, 1, 100000);
                $limit = Input::optionalInt($a, 'limit', 100, 1, 5000);
                $result = $this->inspector->tables($conn, $this->targetDatabase($a, $conn), $page, $limit);
                return [
                    'connection' => $conn,
                    'items' => $result['items'],
                    'total' => $result['total'],
                    'page' => $page,
                    'limit' => $limit,
                    'has_more' => $page * $limit < $result['total'],
                ];
            },
            self::readOnly()
        ));

        $registry->register(new ClosureTool(
            'db_list_views',
            'List views',
            'List views of a database (MySQL: definitions included; SQLite: names).',
            Schema::object($connArg + $dbArg),
            ['db_read'],
            function (array $a, array $ctx): array {
                Input::assertKnown($a, ['connection', 'database']);
                $conn = $this->conn($a);
                $this->manager->requireCapability($conn, 'read', $this->scopes($ctx), 'list views');
                return ['connection' => $conn, 'views' => $this->inspector->views($conn, $this->targetDatabase($a, $conn))];
            },
            self::readOnly()
        ));

        $registry->register(new ClosureTool(
            'db_describe_table',
            'Describe table',
            'Full description of a table: columns, primary keys, indexes and status information.',
            Schema::object($connArg + $dbArg + ['table' => Schema::string('Table name.', 1, 128)]),
            ['db_read'],
            function (array $a, array $ctx): array {
                Input::assertKnown($a, ['connection', 'database', 'table']);
                $conn = $this->conn($a);
                $table = Input::requiredString($a, 'table', 128, 1);
                $this->manager->requireCapability($conn, 'read', $this->scopes($ctx), 'describe a table');
                $db = $this->targetDatabase($a, $conn);
                return [
                    'connection' => $conn,
                    'table' => $table,
                    'columns' => $this->inspector->columns($conn, $db, $table),
                    'indexes' => $this->inspector->indexes($conn, $db, $table),
                    'constraints' => $this->inspector->constraints($conn, $db, $table),
                    'status' => $this->inspector->tableStatus($conn, $db, $table),
                ];
            },
            self::readOnly()
        ));

        $registry->register(new ClosureTool(
            'db_get_columns',
            'Get table columns',
            'Column metadata (name, ordinal, type, nullability, default, key, extra) for a table.',
            Schema::object($connArg + $dbArg + ['table' => Schema::string('Table name.', 1, 128)]),
            ['db_read'],
            function (array $a, array $ctx): array {
                Input::assertKnown($a, ['connection', 'database', 'table']);
                $conn = $this->conn($a);
                $table = Input::requiredString($a, 'table', 128, 1);
                $this->manager->requireCapability($conn, 'read', $this->scopes($ctx), 'inspect table columns');
                $db = $this->targetDatabase($a, $conn);
                return ['connection' => $conn, 'table' => $table, 'columns' => $this->inspector->columns($conn, $db, $table)];
            },
            self::readOnly()
        ));

        $registry->register(new ClosureTool(
            'db_get_indexes',
            'Get table indexes',
            'Index metadata (name, columns, uniqueness) for a table.',
            Schema::object($connArg + $dbArg + ['table' => Schema::string('Table name.', 1, 128)]),
            ['db_read'],
            function (array $a, array $ctx): array {
                Input::assertKnown($a, ['connection', 'database', 'table']);
                $conn = $this->conn($a);
                $table = Input::requiredString($a, 'table', 128, 1);
                $this->manager->requireCapability($conn, 'read', $this->scopes($ctx), 'inspect table indexes');
                $db = $this->targetDatabase($a, $conn);
                return ['connection' => $conn, 'table' => $table, 'indexes' => $this->inspector->indexes($conn, $db, $table)];
            },
            self::readOnly()
        ));

        $registry->register(new ClosureTool(
            'db_get_foreign_keys',
            'Get foreign keys',
            'Foreign key constraints of a table: local column, referenced table/column, and update/delete rules.',
            Schema::object($connArg + $dbArg + ['table' => Schema::string('Table name.', 1, 128)]),
            ['db_read'],
            function (array $a, array $ctx): array {
                Input::assertKnown($a, ['connection', 'database', 'table']);
                $conn = $this->conn($a);
                $table = Input::requiredString($a, 'table', 128, 1);
                $this->manager->requireCapability($conn, 'read', $this->scopes($ctx), 'inspect foreign keys');
                $db = $this->targetDatabase($a, $conn);
                return ['connection' => $conn, 'table' => $table, 'foreign_keys' => $this->inspector->foreignKeys($conn, $db, $table)];
            },
            self::readOnly()
        ));

        $registry->register(new ClosureTool(
            'db_get_constraints',
            'Get table constraints',
            'Primary key, foreign key and uniqueness constraints of a table.',
            Schema::object($connArg + $dbArg + ['table' => Schema::string('Table name.', 1, 128)]),
            ['db_read'],
            function (array $a, array $ctx): array {
                Input::assertKnown($a, ['connection', 'database', 'table']);
                $conn = $this->conn($a);
                $table = Input::requiredString($a, 'table', 128, 1);
                $this->manager->requireCapability($conn, 'read', $this->scopes($ctx), 'inspect constraints');
                $db = $this->targetDatabase($a, $conn);
                return ['connection' => $conn, 'table' => $table, 'constraints' => $this->inspector->constraints($conn, $db, $table)];
            },
            self::readOnly()
        ));

        $registry->register(new ClosureTool(
            'db_get_table_status',
            'Get table status',
            'Storage status of a table: engine, row estimate, data/index sizes, timestamps.',
            Schema::object($connArg + $dbArg + ['table' => Schema::string('Table name.', 1, 128)]),
            ['db_read'],
            function (array $a, array $ctx): array {
                Input::assertKnown($a, ['connection', 'database', 'table']);
                $conn = $this->conn($a);
                $table = Input::requiredString($a, 'table', 128, 1);
                $this->manager->requireCapability($conn, 'read', $this->scopes($ctx), 'inspect table status');
                $db = $this->targetDatabase($a, $conn);
                return ['connection' => $conn, 'table' => $table, 'status' => $this->inspector->tableStatus($conn, $db, $table)];
            },
            self::readOnly()
        ));

        $registry->register(new ClosureTool(
            'db_get_table_relationships',
            'Get table relationships',
            'Outgoing and incoming foreign-key relationships of a table.',
            Schema::object($connArg + $dbArg + ['table' => Schema::string('Table name.', 1, 128)]),
            ['db_read'],
            function (array $a, array $ctx): array {
                Input::assertKnown($a, ['connection', 'database', 'table']);
                $conn = $this->conn($a);
                $table = Input::requiredString($a, 'table', 128, 1);
                $this->manager->requireCapability($conn, 'read', $this->scopes($ctx), 'inspect relationships');
                $db = $this->targetDatabase($a, $conn);
                return ['connection' => $conn, 'table' => $table, 'relationships' => $this->inspector->relationships($conn, $db, $table)];
            },
            self::readOnly()
        ));
    }

    // ------------------------------------------------------------------
    // Queries (db_read; write SQL is confirmation-gated)
    // ------------------------------------------------------------------

    private function registerQueries(ToolRegistry $registry): void
    {
        $connArg = ['connection' => Schema::string('A configured database connection name. Omit to use the default connection.', null, 64)];

        $registry->register(new ClosureTool(
            'db_execute_query',
            'Execute a single SQL statement',
            'Execute exactly one SQL statement with positional parameters. Read-only kinds (SELECT, SHOW, DESCRIBE, EXPLAIN) run immediately under db_read. Write kinds (INSERT/UPDATE/CREATE/ALTER/REPLACE) run directly when the server has disabled destructive confirmation, otherwise they are frozen into a two-phase confirmation preview. Destructive kinds (DELETE/TRUNCATE/DROP and anything unrecognized) ALWAYS require db_confirm_operation after human approval. Multiple statements are rejected.',
            Schema::object($connArg + [
                'sql' => Schema::string('The single SQL statement (no trailing semicolon required, only one statement).', 1, 8000),
                'params' => [
                    'type' => 'array',
                    'description' => 'Positional bind values for ? placeholders, in order (scalars or null, at most 100).',
                    'maxItems' => 100,
                    'items' => ['type' => ['string', 'number', 'boolean', 'null']],
                ],
                'limit' => Schema::integer('Maximum rows to return for read queries (appends LIMIT to plain SELECTs without one).', 1),
                'offset' => Schema::integer('Rows to skip for read queries.', 0),
            ], ['sql']),
            ['db_read'],
            function (array $a, array $ctx): array {
                Input::assertKnown($a, ['connection', 'sql', 'params', 'limit', 'offset']);
                $conn = $this->conn($a);
                $sql = Input::requiredString($a, 'sql', 8000, 1);
                $params = $this->params($a);
                $limit = Input::optionalInt($a, 'limit', 0, 0);
                $offset = Input::optionalInt($a, 'offset', 0, 0);
                $kind = (new QueryClassifier())->classify($sql)['kind'];

                if (in_array($kind, ['select', 'show', 'describe', 'explain'], true)) {
                    $this->manager->requireCapability($conn, 'read', $this->scopes($ctx), 'execute a read-only query');
                    $result = $this->manager->executeRead($conn, $sql, $params, $limit > 0 ? $limit : null, $offset > 0 ? $offset : null);
                    $this->audit->record('db.query', ['connection' => $conn, 'kind' => $kind, 'returned' => $result->returned, 'truncated' => $result->truncated, 'duration_ms' => $result->durationMs]);
                    return ['connection' => $conn] + $result->toArray();
                }

                // Write / destructive SQL through the single-statement tool.
                $capability = match ($kind) {
                    'delete', 'truncate' => 'delete',
                    'drop' => 'drop',
                    'create', 'alter' => 'schema',
                    default => 'write',
                };
                $this->manager->requireCapability($conn, $capability, $this->scopes($ctx), 'execute a write query');
                $alwaysConfirm = in_array($kind, ['delete', 'truncate', 'drop', 'grant', 'other', 'call', 'set', 'transaction', 'use', 'lock'], true);
                $confirmWhenFlagged = in_array($kind, ['insert', 'update', 'create', 'alter', 'replace'], true)
                    && $this->config->get('database.require_confirmation_for_destructive', true) === true;

                if ($alwaysConfirm || $confirmWhenFlagged) {
                    $operation = [
                        'action' => 'execute_sql_' . $kind,
                        'connection' => $conn,
                        'database' => null,
                        'table' => null,
                        'statements' => [['sql' => $sql, 'params' => $params]],
                        'destructive' => $alwaysConfirm,
                    ];
                    return $this->prepare($ctx, $conn, null, null, 'execute_sql_' . $kind, $operation, [
                        'sql' => $sql,
                        'kind' => $kind,
                        'consequences' => $alwaysConfirm ? ['This statement destroys or modifies data and cannot be undone by the server.'] : [],
                    ], $alwaysConfirm ? 'Destructive SQL statement; execution only happens after db_confirm_operation.' : 'Write SQL statement; execution only happens after db_confirm_operation.');
                }

                $result = $this->manager->executeWrite($conn, $sql, $params, null, null);
                $this->audit->record('db.mutation', ['action' => $kind, 'connection' => $conn, 'affected' => $result->affected]);
                return ['connection' => $conn, 'executed' => true] + $result->toArray();
            },
            self::write(false)
        ));

        $registry->register(new ClosureTool(
            'db_get_records',
            'Get table records',
            'Read rows from a table with optional filters, column selection, ordering and pagination. Values are bound as parameters; identifiers are validated.',
            Schema::object($connArg + [
                'database' => Schema::nullableString('Target database name.', 128),
                'table' => Schema::string('Table name.', 1, 128),
                'columns' => Schema::stringList('Columns to return (omit for all).', 100),
                'where' => $this->whereSchema(),
                'order_by' => $this->orderBySchema(),
                'limit' => Schema::integer('Rows per page.', 1, 5000),
                'offset' => Schema::integer('Rows to skip.', 0),
            ], ['table']),
            ['db_read'],
            function (array $a, array $ctx): array {
                Input::assertKnown($a, ['connection', 'database', 'table', 'columns', 'where', 'order_by', 'limit', 'offset']);
                $conn = $this->conn($a);
                $this->manager->requireCapability($conn, 'read', $this->scopes($ctx), 'read table records');
                $table = Input::requiredString($a, 'table', 128, 1);
                $driver = $this->manager->driverFor($conn);
                $db = $this->targetDatabase($a, $conn);

                $cols = Input::optionalStringList($a, 'columns', [], 100);
                $colsSql = SqlBuilder::columns($cols, static fn (string $c): string => $driver->quoteIdentifier($c));

                $where = array_key_exists('where', $a) ? (array) $a['where'] : [];
                $whereBuilt = $where === [] ? ['clause' => '', 'params' => []] : $this->manager->buildWhere($conn, $where);
                $whereSql = $whereBuilt['clause'];
                $whereParams = $whereBuilt['params'];

                $orderBy = Input::optionalStringList($a, 'order_by', [], 20);
                $orderSql = $orderBy === [] ? '' : $this->manager->buildOrderBy($conn, [], $orderBy)['clause'];

                $maxRows = (int) $this->config->get('database.max_result_rows', 500);
                $limit = min(Input::optionalInt($a, 'limit', $maxRows, 1), $maxRows);
                $offset = Input::optionalInt($a, 'offset', 0, 0);

                $sql = 'SELECT ' . $colsSql . ' FROM ' . $this->tableRef($conn, $a, $table);
                if ($whereSql !== '') {
                    $sql .= ' WHERE ' . $whereSql;
                }
                if ($orderSql !== '') {
                    $sql .= ' ORDER BY ' . $orderSql;
                }

                $result = $this->manager->executeRead($conn, $sql, $whereParams, $limit, $offset);
                $this->audit->record('db.query', ['connection' => $conn, 'kind' => 'records', 'table' => $table, 'returned' => $result->returned, 'truncated' => $result->truncated]);
                return ['connection' => $conn, 'table' => $table] + $result->toArray();
            },
            self::readOnly()
        ));

        $registry->register(new ClosureTool(
            'db_count_records',
            'Count table records',
            'COUNT(*) of a table, optionally filtered.',
            Schema::object($connArg + [
                'database' => Schema::nullableString('Target database name.', 128),
                'table' => Schema::string('Table name.', 1, 128),
                'where' => $this->whereSchema(),
            ], ['table']),
            ['db_read'],
            function (array $a, array $ctx): array {
                Input::assertKnown($a, ['connection', 'database', 'table', 'where']);
                $conn = $this->conn($a);
                $this->manager->requireCapability($conn, 'read', $this->scopes($ctx), 'count table records');
                $table = Input::requiredString($a, 'table', 128, 1);
                $driver = $this->manager->driverFor($conn);
                $db = $this->targetDatabase($a, $conn);
                $where = array_key_exists('where', $a) ? (array) $a['where'] : [];
                $whereBuilt = $where === [] ? ['clause' => '', 'params' => []] : $this->manager->buildWhere($conn, $where);
                $sql = 'SELECT COUNT(*) AS n FROM ' . $this->tableRef($conn, $a, $table);
                if ($whereBuilt['clause'] !== '') {
                    $sql .= ' WHERE ' . $whereBuilt['clause'];
                }
                $result = $this->manager->executeRead($conn, $sql, $whereBuilt['params'], 1, 0);
                $count = $result->rows[0]['n'] ?? null;
                return ['connection' => $conn, 'table' => $table, 'count' => is_int($count) ? $count : (is_numeric($count) ? (int) $count : null)];
            },
            self::readOnly()
        ));

        $registry->register(new ClosureTool(
            'db_search_records',
            'Search table records',
            'Find rows whose listed columns (or all columns, when omitted) contain a search term (LIKE match). Paginated.',
            Schema::object($connArg + [
                'database' => Schema::nullableString('Target database name.', 128),
                'table' => Schema::string('Table name.', 1, 128),
                'term' => Schema::string('Search term (surrounded with %...% automatically).', 1, 500),
                'columns' => Schema::stringList('Columns to search. Omit to search all columns of the table (capped at 100).', 100),
                'limit' => Schema::integer('Rows per page.', 1, 5000),
                'offset' => Schema::integer('Rows to skip.', 0),
            ], ['table', 'term']),
            ['db_read'],
            function (array $a, array $ctx): array {
                Input::assertKnown($a, ['connection', 'database', 'table', 'term', 'columns', 'limit', 'offset']);
                $conn = $this->conn($a);
                $this->manager->requireCapability($conn, 'read', $this->scopes($ctx), 'search table records');
                $table = Input::requiredString($a, 'table', 128, 1);
                $term = Input::requiredString($a, 'term', 500, 1);
                $driver = $this->manager->driverFor($conn);
                $db = $this->targetDatabase($a, $conn);

                $columns = Input::optionalStringList($a, 'columns', [], 100);
                if ($columns === []) {
                    $allCols = $this->inspector->columns($conn, $db, $table);
                    $columns = array_map(
                        static fn (array $c): string => (string) ($c['column_name'] ?? $c['name'] ?? ''),
                        array_slice($allCols, 0, 100)
                    );
                    $columns = array_values(array_filter($columns));
                }
                if ($columns === []) {
                    throw new ToolException('No searchable columns found for table "' . $table . '".');
                }

                $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term) . '%';
                $parts = [];
                $params = [];
                foreach ($columns as $col) {
                    $driver->quoteIdentifier($col); // validates
                    $parts[] = $driver->quoteIdentifier($col) . " LIKE ? ESCAPE '!'";
                    $params[] = $like;
                }
                $sql = 'SELECT * FROM ' . $this->tableRef($conn, $a, $table) . ' WHERE (' . implode(' OR ', $parts) . ')';
                $maxRows = (int) $this->config->get('database.max_result_rows', 500);
                $limit = min(Input::optionalInt($a, 'limit', $maxRows, 1), $maxRows);
                $offset = Input::optionalInt($a, 'offset', 0, 0);
                $sql .= ' LIMIT ' . $limit . ' OFFSET ' . $offset;
                $result = $this->manager->executeRead($conn, $sql, $params, null, null);
                return ['connection' => $conn, 'table' => $table, 'term' => $term, 'searched_columns' => $columns] + $result->toArray();
            },
            self::readOnly()
        ));

        $registry->register(new ClosureTool(
            'db_explain_query',
            'Explain a query',
            'Run EXPLAIN (or EXPLAIN QUERY PLAN on SQLite) for a SELECT statement and return the execution plan.',
            Schema::object($connArg + [
                'sql' => Schema::string('The SELECT statement to explain.', 1, 8000),
            ], ['sql']),
            ['db_read'],
            function (array $a, array $ctx): array {
                Input::assertKnown($a, ['connection', 'sql']);
                $conn = $this->conn($a);
                $this->manager->requireCapability($conn, 'read', $this->scopes($ctx), 'explain a query');
                $sql = Input::requiredString($a, 'sql', 8000, 1);
                $classified = (new QueryClassifier())->classify($sql);
                if ($classified['kind'] !== 'select') {
                    throw new ToolException('db_explain_query only accepts SELECT statements (including WITH ... SELECT).');
                }
                $driver = $this->manager->driverFor($conn);
                $prefix = $driver->driverName() === 'sqlite' ? 'EXPLAIN QUERY PLAN ' : 'EXPLAIN ';
                $result = $this->manager->executeRead($conn, $prefix . $classified['statement'], [], null, null);
                return ['connection' => $conn] + $result->toArray();
            },
            self::readOnly()
        ));
    }

    // ------------------------------------------------------------------
    // Mutations (db_write / db_delete / db_drop / db_schema)
    // ------------------------------------------------------------------

    private function registerMutations(ToolRegistry $registry): void
    {
        $connArg = ['connection' => Schema::string('A configured database connection name. Omit to use the default connection.', null, 64)];
        $dbArg = ['database' => Schema::nullableString('Target database name.', 128)];

        $registry->register(new ClosureTool(
            'db_insert_record',
            'Insert record',
            'Insert one row into a table using prepared-statement values. Requires write permission on the connection.',
            Schema::object($connArg + $dbArg + [
                'table' => Schema::string('Table name.', 1, 128),
                'values' => [
                    'type' => 'object',
                    'description' => 'Column => value pairs to insert (column names are validated; values are bound as parameters).',
                    'minProperties' => 1,
                ],
            ], ['table', 'values']),
            ['db_write'],
            function (array $a, array $ctx): array {
                Input::assertKnown($a, ['connection', 'database', 'table', 'values']);
                $conn = $this->conn($a);
                $this->manager->requireCapability($conn, 'insert', $this->scopes($ctx), 'insert a record');
                $table = Input::requiredString($a, 'table', 128, 1);
                $values = $a['values'] ?? [];
                if (!is_array($values) || $values === []) {
                    throw new ToolException('Argument "values" must be a non-empty object of column => value.');
                }
                $driver = $this->manager->driverFor($conn);
                $cols = [];
                $marks = [];
                $params = [];
                foreach ($values as $column => $value) {
                    $cols[] = $driver->quoteIdentifier((string) $column);
                    $marks[] = '?';
                    if (!is_scalar($value) && $value !== null) {
                        throw new ToolException(sprintf('Value for column "%s" must be a scalar or null.', $column));
                    }
                    $params[] = $value;
                }
                $sql = sprintf('INSERT INTO %s (%s) VALUES (%s)', $this->tableRef($conn, $a, $table), implode(', ', $cols), implode(', ', $marks));
                $result = $this->manager->executeWrite($conn, $sql, $params);
                $this->audit->record('db.mutation', ['action' => 'insert_record', 'connection' => $conn, 'table' => $table, 'affected' => $result->affected]);
                return ['connection' => $conn, 'table' => $table, 'inserted' => $result->affected, 'last_insert_id' => $result->lastInsertId, 'duration_ms' => $result->durationMs];
            },
            self::write(false)
        ));

        $registry->register(new ClosureTool(
            'db_update_record',
            'Update records',
            'Update rows matching a WHERE filter with prepared-statement values. A filter is required; an unfiltered update is refused.',
            Schema::object($connArg + $dbArg + [
                'table' => Schema::string('Table name.', 1, 128),
                'values' => ['type' => 'object', 'description' => 'Column => value pairs to set.', 'minProperties' => 1],
                'where' => $this->whereSchema(true),
            ], ['table', 'values', 'where']),
            ['db_write'],
            function (array $a, array $ctx): array {
                Input::assertKnown($a, ['connection', 'database', 'table', 'values', 'where']);
                $conn = $this->conn($a);
                $this->manager->requireCapability($conn, 'update', $this->scopes($ctx), 'update records');
                $table = Input::requiredString($a, 'table', 128, 1);
                $values = $a['values'] ?? [];
                if (!is_array($values) || $values === []) {
                    throw new ToolException('Argument "values" must be a non-empty object of column => value.');
                }
                $driver = $this->manager->driverFor($conn);
                $sets = [];
                $params = [];
                foreach ($values as $column => $value) {
                    $sets[] = $driver->quoteIdentifier((string) $column) . ' = ?';
                    if (!is_scalar($value) && $value !== null) {
                        throw new ToolException(sprintf('Value for column "%s" must be a scalar or null.', $column));
                    }
                    $params[] = $value;
                }
                $where = $this->manager->buildWhere($conn, $this->whereFilters($a));
                $sql = 'UPDATE ' . $this->tableRef($conn, $a, $table) . ' SET ' . implode(', ', $sets) . ' WHERE ' . $where['clause'];
                $result = $this->manager->executeWrite($conn, $sql, array_merge($params, $where['params']));
                $this->audit->record('db.mutation', ['action' => 'update_record', 'connection' => $conn, 'table' => $table, 'affected' => $result->affected]);
                return ['connection' => $conn, 'table' => $table, 'updated' => $result->affected, 'duration_ms' => $result->durationMs];
            },
            self::write(false)
        ));

        $registry->register(new ClosureTool(
            'db_delete_record',
            'Prepare record deletion',
            'Prepare (but do not execute) a DELETE for a table filtered by WHERE. Returns a confirmation preview with an operation id and challenge. The deletion only runs after db_confirm_operation with a human-approved challenge.',
            Schema::object($connArg + $dbArg + [
                'table' => Schema::string('Table name.', 1, 128),
                'where' => $this->whereSchema(true),
            ], ['table', 'where']),
            ['db_delete'],
            function (array $a, array $ctx): array {
                Input::assertKnown($a, ['connection', 'database', 'table', 'where']);
                $conn = $this->conn($a);
                $this->manager->requireCapability($conn, 'delete', $this->scopes($ctx), 'delete records');
                $table = Input::requiredString($a, 'table', 128, 1);
                $driver = $this->manager->driverFor($conn);
                $db = $this->targetDatabase($a, $conn);
                $where = $this->manager->buildWhere($conn, $this->whereFilters($a));
                $quotedTable = $this->tableRef($conn, $a, $table);
                $sql = 'DELETE FROM ' . $quotedTable . ' WHERE ' . $where['clause'];
                $estimate = $this->manager->estimateRows($this->manager->pdo($conn), $quotedTable, $where['clause'], $where['params']);

                $operation = [
                    'action' => 'delete_records',
                    'connection' => $conn,
                    'database' => $db,
                    'table' => $table,
                    'statements' => [['sql' => $sql, 'params' => $where['params']]],
                    'destructive' => true,
                ];
                return $this->prepare($ctx, $conn, $db, $table, 'delete_records', $operation, [
                    'database' => $db,
                    'table' => $table,
                    'operation' => 'DELETE',
                    'sql' => $sql,
                    'where' => $where['clause'],
                    'affected_estimate' => $estimate,
                    'consequences' => ['Matching rows are permanently removed; the server performs no backup and cannot undo them.'],
                ], 'Delete of matching rows; permanent and irreversible.');
            },
            self::write(true)
        ));

        $registry->register(new ClosureTool(
            'db_create_table',
            'Create table',
            'Create a table from validated column definitions. When drop_if_exists=true (or the table already exists and blocks creation) the operation becomes destructive and requires confirmation before execution.',
            Schema::object($connArg + $dbArg + [
                'table' => Schema::string('Table name.', 1, 128),
                'columns' => $this->columnDefSchema(),
                'if_not_exists' => Schema::boolean('Use IF NOT EXISTS.', false),
                'drop_if_exists' => Schema::boolean('Drop an existing table first (requires confirmation).', false),
            ], ['table', 'columns']),
            ['db_schema'],
            function (array $a, array $ctx): array {
                Input::assertKnown($a, ['connection', 'database', 'table', 'columns', 'if_not_exists', 'drop_if_exists']);
                $conn = $this->conn($a);
                $this->manager->requireCapability($conn, 'schema', $this->scopes($ctx), 'create a table');
                $table = Input::requiredString($a, 'table', 128, 1);
                $cols = $this->columnDefs($a, 'columns');
                $db = $this->targetDatabase($a, $conn);
                $ifNotExists = Input::optionalBool($a, 'if_not_exists', false);
                $dropIfExists = Input::optionalBool($a, 'drop_if_exists', false);

                $tableRef = $this->tableRef($conn, $a, $table);
                $createSql = $this->createTableSql($conn, $table, $cols, $ifNotExists, $tableRef);
                $statements = $dropIfExists
                    ? ['DROP TABLE IF EXISTS ' . $tableRef, $createSql]
                    : [$createSql];

                if ($dropIfExists) {
                    $operation = [
                        'action' => 'create_table',
                        'connection' => $conn,
                        'database' => $db,
                        'table' => $table,
                        'statements' => array_map(static fn (string $s): array => ['sql' => $s, 'params' => []], $statements),
                        'destructive' => true,
                    ];
                    return $this->prepare($ctx, $conn, $db, $table, 'create_table', $operation, [
                        'database' => $db,
                        'table' => $table,
                        'operation' => 'DROP TABLE IF EXISTS + CREATE TABLE',
                        'sql' => $statements,
                        'consequences' => ['Any existing table with this name and all of its data will be dropped.'],
                    ], 'Existing table and data are dropped first.');
                }

                $result = $this->manager->executeWrite($conn, $createSql, []);
                $this->audit->record('db.mutation', ['action' => 'create_table', 'connection' => $conn, 'table' => $table]);
                return ['connection' => $conn, 'table' => $table, 'created' => true, 'sql' => $createSql, 'duration_ms' => $result->durationMs];
            },
            self::write(false)
        ));

        $registry->register(new ClosureTool(
            'db_alter_table',
            'Alter table',
            'Add columns, drop columns and/or rename a table. Dropping columns is destructive (data loss) and therefore requires confirmation; plain adds/renames execute directly.',
            Schema::object($connArg + $dbArg + [
                'table' => Schema::string('Table name.', 1, 128),
                'add_columns' => $this->columnDefSchema(),
                'drop_columns' => Schema::stringList('Column names to drop.', 50),
                'rename_table' => Schema::nullableString('New table name.', 128),
            ], ['table']),
            ['db_schema'],
            function (array $a, array $ctx): array {
                Input::assertKnown($a, ['connection', 'database', 'table', 'add_columns', 'drop_columns', 'rename_table']);
                $conn = $this->conn($a);
                $this->manager->requireCapability($conn, 'schema', $this->scopes($ctx), 'alter a table');
                $table = Input::requiredString($a, 'table', 128, 1);
                $db = $this->targetDatabase($a, $conn);
                $add = array_key_exists('add_columns', $a) ? $this->columnDefs($a, 'add_columns') : [];
                $drop = Input::optionalStringList($a, 'drop_columns', [], 50);
                $rename = Input::nullableString($a, 'rename_table', 128);
                if ($add === [] && $drop === [] && $rename === null) {
                    throw new ToolException('Provide at least one of add_columns, drop_columns or rename_table.');
                }

                $tableRef = $this->tableRef($conn, $a, $table);
                $statements = $this->alterTableStatements($conn, $table, $add, $drop, $rename, $tableRef);
                $destructive = $drop !== [];

                if ($destructive) {
                    $operation = [
                        'action' => 'alter_table',
                        'connection' => $conn,
                        'database' => $db,
                        'table' => $table,
                        'statements' => array_map(static fn (string $s): array => ['sql' => $s, 'params' => []], $statements),
                        'destructive' => true,
                    ];
                    return $this->prepare($ctx, $conn, $db, $table, 'alter_table', $operation, [
                        'database' => $db,
                        'table' => $table,
                        'operation' => 'ALTER TABLE (drop columns)',
                        'sql' => $statements,
                        'dropped_columns' => $drop,
                        'consequences' => ['Data stored in the dropped columns is permanently lost.'],
                    ], 'Data in dropped columns is permanently lost.');
                }

                $last = $this->manager->executeStatements(
                    $conn,
                    array_map(static fn (string $sql): array => ['sql' => $sql, 'params' => []], $statements),
                    $this->manager->driverFor($conn)->driverName() === 'sqlite',
                );
                $this->audit->record('db.mutation', ['action' => 'alter_table', 'connection' => $conn, 'table' => $table]);
                return ['connection' => $conn, 'table' => $table, 'altered' => true, 'sql' => $statements, 'duration_ms' => $last?->durationMs];
            },
            self::write(false)
        ));

        $registry->register(new ClosureTool(
            'db_truncate_table',
            'Prepare table truncation',
            'Prepare (but do not execute) truncation of a table. Returns a confirmation preview; execution requires db_confirm_operation.',
            Schema::object($connArg + $dbArg + [
                'table' => Schema::string('Table name.', 1, 128),
            ], ['table']),
            ['db_delete'],
            function (array $a, array $ctx): array {
                Input::assertKnown($a, ['connection', 'database', 'table']);
                $conn = $this->conn($a);
                $this->manager->requireCapability($conn, 'delete', $this->scopes($ctx), 'truncate a table');
                $table = Input::requiredString($a, 'table', 128, 1);
                $driver = $this->manager->driverFor($conn);
                $db = $this->targetDatabase($a, $conn);
                $quotedTable = $this->tableRef($conn, $a, $table);
                $sql = $driver->driverName() === 'sqlite' ? 'DELETE FROM ' . $quotedTable : 'TRUNCATE TABLE ' . $quotedTable;
                $estimate = $this->manager->estimateRows($this->manager->pdo($conn), $quotedTable, '', []);

                $operation = [
                    'action' => 'truncate_table',
                    'connection' => $conn,
                    'database' => $db,
                    'table' => $table,
                    'statements' => [['sql' => $sql, 'params' => []]],
                    'destructive' => true,
                ];
                return $this->prepare($ctx, $conn, $db, $table, 'truncate_table', $operation, [
                    'database' => $db,
                    'table' => $table,
                    'operation' => 'TRUNCATE',
                    'sql' => $sql,
                    'affected_estimate' => $estimate,
                    'consequences' => ['All rows are removed and auto-increment counters reset (where supported). This is irreversible.'],
                ], 'All rows of the table are removed; irreversible.');
            },
            self::write(true)
        ));

        $registry->register(new ClosureTool(
            'db_drop_table',
            'Prepare table drop',
            'Prepare (but do not execute) dropping a table. Requires the drop capability (off by default). Returns a confirmation preview; execution requires db_confirm_operation.',
            Schema::object($connArg + $dbArg + [
                'table' => Schema::string('Table name.', 1, 128),
                'if_exists' => Schema::boolean('Use IF EXISTS.', false),
            ], ['table']),
            ['db_drop'],
            function (array $a, array $ctx): array {
                Input::assertKnown($a, ['connection', 'database', 'table', 'if_exists']);
                $conn = $this->conn($a);
                $this->manager->requireCapability($conn, 'drop', $this->scopes($ctx), 'drop a table');
                $table = Input::requiredString($a, 'table', 128, 1);
                $driver = $this->manager->driverFor($conn);
                $db = $this->targetDatabase($a, $conn);
                $ifExists = Input::optionalBool($a, 'if_exists', false);
                $sql = 'DROP TABLE ' . ($ifExists ? 'IF EXISTS ' : '') . $this->tableRef($conn, $a, $table);

                $operation = [
                    'action' => 'drop_table',
                    'connection' => $conn,
                    'database' => $db,
                    'table' => $table,
                    'statements' => [['sql' => $sql, 'params' => []]],
                    'destructive' => true,
                ];
                return $this->prepare($ctx, $conn, $db, $table, 'drop_table', $operation, [
                    'database' => $db,
                    'table' => $table,
                    'operation' => 'DROP TABLE',
                    'sql' => $sql,
                    'consequences' => ['The table structure and all of its data are permanently removed, including dependent views.'],
                ], 'Table and data are permanently removed.');
            },
            self::write(true)
        ));
    }

    // ------------------------------------------------------------------
    // Confirmation
    // ------------------------------------------------------------------

    private function registerConfirmation(ToolRegistry $registry): void
    {
        $registry->register(new ClosureTool(
            'db_confirm_operation',
            'Confirm pending database operation',
            'Execute a previously prepared destructive database operation. Requires the operation_id and challenge returned by the preparation tool, and an explicit human approval. The server revalidates permissions immediately before execution; the operation cannot be modified after confirmation.',
            Schema::object([
                'operation_id' => ['type' => 'string', 'description' => 'The operation id from the confirmation preview.', 'minLength' => 32, 'maxLength' => 32],
                'challenge' => ['type' => 'string', 'description' => 'The confirmation challenge from the preview.', 'minLength' => 32, 'maxLength' => 96],
            ], ['operation_id', 'challenge']),
            ['db_read'],
            function (array $a, array $ctx): array {
                Input::assertKnown($a, ['operation_id', 'challenge']);
                $opId = Input::requiredString($a, 'operation_id', 32, 32);
                $challenge = Input::requiredString($a, 'challenge', 96, 32);

                $record = $this->manager->confirmations()->confirm(
                    $opId,
                    $challenge,
                    $this->tokenId($ctx),
                    function (array $op) use ($ctx): void {
                        $this->manager->revalidateOperation($op, $this->scopes($ctx));
                    },
                );
                $op = $record['operation'];

                $conn = (string) $op['connection'];
                $start = hrtime(true);
                $lastResult = $this->manager->executeStatements(
                    $conn,
                    array_values(array_filter((array) ($op['statements'] ?? []), 'is_array')),
                    $this->manager->driverFor($conn)->driverName() === 'sqlite',
                );

                $this->audit->record('db.mutation', [
                    'action' => (string) ($op['action'] ?? 'confirmed'),
                    'connection' => $conn,
                    'table' => $op['table'] ?? null,
                    'affected' => $lastResult?->affected,
                    'confirmed_operation' => $opId,
                ]);

                return [
                    'operation_id' => $opId,
                    'executed' => true,
                    'action' => $op['action'] ?? null,
                    'connection' => $conn,
                    'table' => $op['table'] ?? null,
                    'affected' => $lastResult?->affected,
                    'duration_ms' => (int) round((hrtime(true) - $start) / 1_000_000),
                ];
            },
            self::write(true)
        ));

        $registry->register(new ClosureTool(
            'db_cancel_operation',
            'Cancel pending database operation',
            'Discard a pending destructive operation without executing it (for example when the user declines the preview).',
            Schema::object([
                'operation_id' => ['type' => 'string', 'description' => 'The operation id from the confirmation preview.', 'minLength' => 32, 'maxLength' => 32],
            ], ['operation_id']),
            ['db_read'],
            function (array $a, array $ctx): array {
                Input::assertKnown($a, ['operation_id']);
                $opId = Input::requiredString($a, 'operation_id', 32, 32);
                $cancelled = $this->manager->confirmations()->cancel($opId, $this->tokenId($ctx));
                return ['operation_id' => $opId, 'cancelled' => $cancelled];
            },
            self::write(false)
        ));
    }

    // ------------------------------------------------------------------
    // Export
    // ------------------------------------------------------------------

    private function registerExport(ToolRegistry $registry): void
    {
        $connArg = ['connection' => Schema::string('A configured database connection name. Omit to use the default connection.', null, 64)];

        $registry->register(new ClosureTool(
            'db_export_table',
            'Export table to file',
            'Export a table (optionally filtered) to CSV or SQL in the protected export directory. Streamed in bounded chunks, capped by database.max_export_size; the file is removed if the cap is exceeded. Exports never contain credentials.',
            Schema::object($connArg + [
                'database' => Schema::nullableString('Target database name.', 128),
                'table' => Schema::string('Table name.', 1, 128),
                'format' => Schema::string('Export format.', null, 3, ['csv', 'sql'], 'csv'),
                'where' => $this->whereSchema(),
                'order_by' => $this->orderBySchema(),
                'limit' => Schema::integer('Maximum rows to export.', 1),
            ], ['table']),
            ['db_export'],
            function (array $a, array $ctx): array {
                Input::assertKnown($a, ['connection', 'database', 'table', 'format', 'where', 'order_by', 'limit']);
                $conn = $this->conn($a);
                $this->manager->requireCapability($conn, 'export', $this->scopes($ctx), 'export a table');
                $table = Input::requiredString($a, 'table', 128, 1);
                $format = Input::optionalString($a, 'format', 'csv', 3);
                $driver = $this->manager->driverFor($conn);
                $where = array_key_exists('where', $a) ? (array) $a['where'] : [];
                $whereBuilt = $where === [] ? ['clause' => '', 'params' => []] : $this->manager->buildWhere($conn, $where);
                $orderBy = Input::optionalStringList($a, 'order_by', [], 20);
                $orderBuilt = $orderBy === [] ? ['clause' => ''] : $this->manager->buildOrderBy($conn, [], $orderBy);
                $limit = Input::nullableInt($a, 'limit', 1);

                $result = $this->exporter->exportTable(
                    $conn,
                    $this->targetDatabase($a, $conn),
                    $table,
                    $format,
                    $whereBuilt['clause'],
                    $whereBuilt['params'],
                    $limit,
                    (string) $orderBuilt['clause'],
                );
                return $result;
            },
            self::write(false)
        ));

        $registry->register(new ClosureTool(
            'db_export_database',
            'Export database to files',
            'Export every table of a database (up to a per-call table cap) to the protected export directory.',
            Schema::object($connArg + [
                'database' => Schema::nullableString('Database name to export.', 128),
                'format' => Schema::string('Export format.', null, 3, ['csv', 'sql'], 'csv'),
                'max_tables' => Schema::integer('Maximum number of tables to export in one call.', 1, 50, 50),
            ], []),
            ['db_export'],
            function (array $a, array $ctx): array {
                Input::assertKnown($a, ['connection', 'database', 'format', 'max_tables']);
                $conn = $this->conn($a);
                $this->manager->requireCapability($conn, 'export', $this->scopes($ctx), 'export a database');
                $format = Input::optionalString($a, 'format', 'csv', 3);
                $maxTables = Input::optionalInt($a, 'max_tables', 50, 1, 50);
                return $this->exporter->exportDatabase($conn, (string) ($this->targetDatabase($a, $conn) ?? ''), $format, $maxTables);
            },
            self::write(false)
        ));

        $registry->register(new ClosureTool(
            'db_get_export_status',
            'List export files',
            'List files in the protected export directory with sizes and modification times.',
            Schema::object([], []),
            ['db_export'],
            function (): array {
                return $this->exporter->status();
            },
            self::readOnly()
        ));
    }
}
