<?php

declare(strict_types=1);

use Assistant\Exception\AuthorizationException;
use Assistant\Exception\ConfirmationException;
use Assistant\Exception\DatabaseException;

/**
 * Return the tool-execution failure message for a tool call that must fail.
 * Tool-level failures report "Tool <name> failed: ..."; protocol-level ones
 * (unknown tool, scope denial) report the JSON-RPC error body.
 */
function db_fail(TestEnvironment $env, string $token, string $tool, array $args): string
{
    try {
        $env->tool($tool, $args, $token);
    } catch (TestFailure $e) {
        return $e->getMessage();
    }
    throw new TestFailure('Expected tool failure for ' . $tool . ', but it succeeded.');
}

/**
 * @param array<string, mixed> $result
 * @return int
 */
function db_count(TestEnvironment $env, string $token, string $table, array $where = []): int
{
    $args = ['table' => $table];
    if ($where !== []) {
        $args['where'] = $where;
    }
    $result = $env->tool('db_count_records', $args, $token);
    return (int) $result['count'];
}

/**
 * @return list<string>
 */
function db_tool_names(TestEnvironment $env, string $token): array
{
    $client = new TestMcp($env, $token);
    $tools = $client->toolsList();
    return array_map(static fn (array $t): string => (string) $t['name'], $tools);
}

return [
    'disabled_database_module_registers_no_tools' => static function (): void {
        // Plain env: modules.database defaults to false -> no db_* tools at all,
        // even though the default token holds no db scopes.
        $env = TestEnvironment::create([
            'auth' => ['tokens' => [[
                'id' => 'probe',
                'token_sha256' => hash('sha256', 'mcp_probe_token_01'),
                'scopes' => ['db_read', 'db_write', 'db_delete', 'db_schema', 'db_export', 'db_drop', 'server_info'],
            ]]],
        ]);
        $names = db_tool_names($env, 'mcp_probe_token_01');
        foreach ($names as $name) {
            Assert::false(str_starts_with($name, 'db_'), 'db tool visible with module off: ' . $name);
        }
        // The server_info module is on by default, so exactly 6 diagnostics tools are visible.
        $serverTools = array_filter($names, static fn (string $n): bool => str_starts_with($n, 'server_'));
        Assert::count(6, array_values($serverTools));
    },

    'db_tools_visible_only_to_db_scoped_tokens' => static function (): void {
        $env = DbTestEnv::create();
        $all = db_tool_names($env, DbTestEnv::TOKEN_FULL);
        // 31 filesystem + 30 database + 6 server_info.
        Assert::count(67, $all, 'total tool count with every scope enabled');
        $ro = db_tool_names($env, DbTestEnv::TOKEN_RO);
        foreach (['db_list_connections', 'db_get_records', 'db_confirm_operation', 'db_cancel_operation'] as $t) {
            Assert::true(in_array($t, $ro, true), "db_read token should see {$t}");
        }
        foreach (['db_delete_record', 'db_insert_record', 'db_drop_table', 'db_export_table', 'server_get_info'] as $t) {
            Assert::false(in_array($t, $ro, true), "db_read token should not see {$t}");
        }
        $writer = db_tool_names($env, DbTestEnv::TOKEN_WRITER);
        Assert::true(in_array('db_insert_record', $writer, true));
        Assert::true(in_array('db_export_table', $writer, true));
        Assert::false(in_array('db_delete_record', $writer, true), 'db-writer lacks db_delete');
        Assert::false(in_array('db_drop_table', $writer, true), 'db-writer lacks db_drop');
        // Calling a scope-denied tool fails at the protocol layer without disclosing existence.
        $msg = db_fail($env, DbTestEnv::TOKEN_RO, 'db_delete_record', ['table' => 'users', 'where' => ['id' => 1]]);
        Assert::contains('Unknown tool', $msg);
    },

    'discovery_reports_connections_schema_and_server_info' => static function (): void {
        $env = DbTestEnv::create();
        DbTestEnv::fixture($env);
        $t = DbTestEnv::TOKEN_FULL;

        $list = $env->tool('db_list_connections', [], $t);
        Assert::same('test', $list['default_connection']);
        $byName = [];
        foreach ($list['connections'] as $c) {
            $byName[(string) $c['name']] = $c;
        }
        Assert::true(isset($byName['test'], $byName['readonly']));
        Assert::same(true, $byName['test']['enabled']);
        Assert::same(true, $byName['readonly']['readonly']);
        Assert::notContains('password', json_encode($list));
        Assert::notContains('database.connections', json_encode($list) . '');

        $ping = $env->tool('db_test_connection', [], $t);
        Assert::same('ok', $ping['status']);
        Assert::same('SQLite', $ping['engine']);
        Assert::same(true, $ping['detected']);
        if (isset($ping['version'])) {
            Assert::matches('/^\d+/', (string) $ping['version'], 'SQLite library version is numeric');
        }

        $info = $env->tool('db_get_server_info', [], $t);
        Assert::same('SQLite', $info['engine']);
        Assert::same('main', $info['active_database']);

        $dbs = $env->tool('db_list_databases', [], $t);
        Assert::true(in_array(['name' => 'main'], $dbs['databases'], true), 'sqlite lists the main database');

        $tables = $env->tool('db_list_tables', ['limit' => 2], $t);
        Assert::count(2, $tables['items'], 'page of 2 must not exceed the limit');
        Assert::same(true, $tables['has_more']);
        Assert::same(3, (int) $tables['total']);
        $allTables = $env->tool('db_list_tables', [], $t);
        $tableNames = array_map(static fn (array $i): string => (string) $i['table_name'], $allTables['items']);
        foreach (['users', 'orders', 'products'] as $name) {
            Assert::true(in_array($name, $tableNames, true), 'table list includes ' . $name);
        }

        $views = $env->tool('db_list_views', [], $t);
        Assert::count(0, $views['views']);

        $desc = $env->tool('db_describe_table', ['table' => 'products'], $t);
        $colNames = array_map(static fn (array $c): string => (string) $c['column_name'], $desc['columns']);
        Assert::true(in_array('user_id', $colNames, true));
        $fkTypes = array_map(static fn (array $c): string => (string) $c['type'], $desc['constraints']);
        Assert::true(in_array('FOREIGN KEY', $fkTypes, true), 'constraints report the FK');

        $fks = $env->tool('db_get_foreign_keys', ['table' => 'products'], $t);
        Assert::count(1, $fks['foreign_keys']);
        Assert::same('users', (string) $fks['foreign_keys'][0]['referenced_table_name']);
        Assert::same('user_id', (string) $fks['foreign_keys'][0]['column_name']);

        $rels = $env->tool('db_get_table_relationships', ['table' => 'users'], $t);
        Assert::count(0, $rels['relationships']['outgoing']);
        Assert::count(1, $rels['relationships']['incoming']);
        Assert::same('products', (string) $rels['relationships']['incoming'][0]['table_name']);

        $cols = $env->tool('db_get_columns', ['table' => 'users'], $t);
        Assert::count(3, $cols['columns']);
        $idx = $env->tool('db_get_indexes', ['table' => 'users'], $t);
        Assert::count(1, $idx['indexes'], 'the fixture-defined index is listed');
        $cons = $env->tool('db_get_constraints', ['table' => 'users'], $t);
        $types = array_map(static fn (array $c): string => (string) $c['type'], $cons['constraints']);
        Assert::true(in_array('PRIMARY KEY', $types, true));
        $status = $env->tool('db_get_table_status', ['table' => 'users'], $t);
        Assert::same(3, (int) $status['status']['row_estimate']);

        // Unknown connection names are rejected.
        $msg = db_fail($env, $t, 'db_test_connection', ['connection' => 'nope']);
        Assert::contains('not configured', $msg);
    },

    'records_queries_counts_search_explain_and_pagination' => static function (): void {
        $env = DbTestEnv::create();
        DbTestEnv::fixture($env);
        $t = DbTestEnv::TOKEN_FULL;

        $page = $env->tool('db_get_records', [
            'table' => 'users',
            'where' => ['age' => ['operator' => '>', 'value' => 20]],
            'order_by' => ['id DESC'],
            'limit' => 2,
            'offset' => 1,
        ], $t);
        $ids = array_map(static fn (array $r): int => (int) $r['id'], $page['rows']);
        Assert::same([2, 1], $ids, 'filtered + ordered + paginated record read');

        $all = $env->tool('db_get_records', ['table' => 'users', 'columns' => ['id', 'name'], 'limit' => 50], $t);
        Assert::count(3, $all['rows']);
        Assert::true(!isset($all['rows'][0]['age']), 'column selection honored');

        Assert::same(2, db_count($env, $t, 'users', ['age' => ['operator' => '>', 'value' => 25]]));
        Assert::same(3, db_count($env, $t, 'users'));

        $found = $env->tool('db_search_records', ['table' => 'users', 'term' => 'li'], $t);
        $names = array_map(static fn (array $r): string => (string) $r['name'], $found['rows']);
        Assert::same(['alice'], $names);
        Assert::true(in_array('name', $found['searched_columns'], true));

        $q = $env->tool('db_execute_query', ['sql' => 'SELECT name FROM users WHERE age > ?', 'params' => [30]], $t);
        Assert::same(['carol'], array_map(static fn (array $r): string => (string) $r['name'], $q['rows']));
        Assert::same('select', $q['kind']);
        Assert::same(false, $q['truncated']);

        $explain = $env->tool('db_explain_query', ['sql' => 'SELECT * FROM users'], $t);
        Assert::count(1, $explain['rows']);
        Assert::same('explain', $explain['kind']);

        // A quoted semicolon is not a multi-statement injection.
        $quoted = $env->tool('db_execute_query', ["sql" => "SELECT COUNT(*) AS n FROM users WHERE name = 'x; DROP TABLE users'"], $t);
        Assert::same(0, (int) $quoted['rows'][0]['n']);

        // Empty result sets return empty rows (and whatever column metadata the driver exposes) without failing.
        $emptyRows = $env->tool('db_get_records', ['table' => 'users', 'where' => ['id' => 999]], $t);
        Assert::same([], $emptyRows['rows']);
        Assert::true(is_array($emptyRows['columns']));
        Assert::same(0, (int) $emptyRows['returned']);
        $emptyQuery = $env->tool('db_execute_query', ['sql' => 'SELECT id, name FROM users WHERE id = ?', 'params' => [999]], $t);
        Assert::same([], $emptyQuery['rows']);
        Assert::same(0, (int) $emptyQuery['returned']);
        Assert::same(false, $emptyQuery['truncated']);
    },

    'multi_statement_sql_is_rejected' => static function (): void {
        $env = DbTestEnv::create();
        DbTestEnv::fixture($env);
        $t = DbTestEnv::TOKEN_FULL;
        $msg = db_fail($env, $t, 'db_execute_query', ['sql' => 'SELECT 1; SELECT 2']);
        Assert::contains('single SQL statement', $msg);
        $msg = db_fail($env, $t, 'db_execute_query', ['sql' => "SELECT 'a; DELETE FROM users'; SELECT 2"]);
        Assert::contains('single SQL statement', $msg);
        // The table survived both rejections.
        Assert::same(3, db_count($env, $t, 'users'));
    },

    'write_sql_via_execute_query_requires_confirmation' => static function (): void {
        $env = DbTestEnv::create();
        DbTestEnv::fixture($env);
        $t = DbTestEnv::TOKEN_FULL;

        $preview = $env->tool('db_execute_query', [
            'sql' => 'INSERT INTO users (id, name, age) VALUES (?, ?, ?)',
            'params' => [99, 'zed', 50],
        ], $t);
        Assert::same(true, $preview['confirmation_required']);
        Assert::matches('/^[a-f0-9]{32}$/', (string) $preview['operation_id']);
        Assert::matches('/^[a-f0-9]{48}$/', (string) $preview['challenge']);
        Assert::same('insert', $preview['preview']['kind']);
        // Nothing ran yet.
        Assert::same(3, db_count($env, $t, 'users'));

        $done = $env->tool('db_confirm_operation', [
            'operation_id' => $preview['operation_id'],
            'challenge' => $preview['challenge'],
        ], $t);
        Assert::same(true, $done['executed']);
        Assert::same(4, db_count($env, $t, 'users'));

        // Replay of the consumed confirmation is rejected.
        $msg = db_fail($env, $t, 'db_confirm_operation', [
            'operation_id' => $preview['operation_id'],
            'challenge' => $preview['challenge'],
        ]);
        Assert::contains('Unknown or already executed', $msg);

        // With confirmation disabled server-side, the same write executes directly.
        $env2 = DbTestEnv::create(['database' => ['require_confirmation_for_destructive' => false]]);
        DbTestEnv::fixture($env2);
        $direct = $env2->tool('db_execute_query', [
            'sql' => 'UPDATE users SET age = ? WHERE id = ?',
            'params' => [31, 1],
        ], DbTestEnv::TOKEN_FULL);
        Assert::same(true, $direct['executed']);
        $check = $env2->tool('db_execute_query', ['sql' => 'SELECT age FROM users WHERE id = 1'], DbTestEnv::TOKEN_FULL);
        Assert::same(31, (int) $check['rows'][0]['age']);
    },

    'destructive_sql_always_requires_confirmation' => static function (): void {
        $env = DbTestEnv::create();
        DbTestEnv::fixture($env);
        $t = DbTestEnv::TOKEN_FULL;

        $trunc = $env->tool('db_execute_query', ['sql' => 'TRUNCATE TABLE orders'], $t);
        Assert::same(true, $trunc['confirmation_required']);
        Assert::contains('orders', json_encode($trunc['preview']));

        $drop = $env->tool('db_execute_query', ['sql' => 'DROP TABLE orders'], $t);
        Assert::same(true, $drop['confirmation_required']);
        $cancelled = $env->tool('db_cancel_operation', ['operation_id' => $drop['operation_id']], $t);
        Assert::same(true, $cancelled['cancelled']);
        Assert::same(1, db_count($env, $t, 'orders'), 'cancelled drop left the table in place');

        $del = $env->tool('db_execute_query', ['sql' => 'DELETE FROM users WHERE id = 1'], $t);
        Assert::same(true, $del['confirmation_required']);
        $done = $env->tool('db_confirm_operation', [
            'operation_id' => $del['operation_id'],
            'challenge' => $del['challenge'],
        ], $t);
        Assert::same(1, (int) $done['affected']);
        Assert::same(2, db_count($env, $t, 'users'));

        // Privileged kinds (GRANT) also preview for confirmation instead of running:
        $grant = $env->tool('db_execute_query', ['sql' => 'GRANT SELECT ON users TO "app"'], $t);
        Assert::same(true, $grant['confirmation_required']);
        $env->tool('db_cancel_operation', ['operation_id' => $grant['operation_id']], $t);
    },

    'destructive_tools_never_execute_before_confirmation' => static function (): void {
        $env = DbTestEnv::create();
        DbTestEnv::fixture($env);
        $t = DbTestEnv::TOKEN_FULL;

        $del = $env->tool('db_delete_record', ['table' => 'users', 'where' => ['id' => 2]], $t);
        Assert::same(true, $del['confirmation_required']);
        Assert::same(1, (int) $del['preview']['affected_estimate']);
        Assert::same(3, db_count($env, $t, 'users'), 'preview must not delete');
        $env->tool('db_confirm_operation', ['operation_id' => $del['operation_id'], 'challenge' => $del['challenge']], $t);
        Assert::same(2, db_count($env, $t, 'users'));

        // A delete without a WHERE filter is refused up front.
        $msg = db_fail($env, $t, 'db_delete_record', ['table' => 'users']);
        Assert::contains('filter', strtolower($msg));

        $trunc = $env->tool('db_truncate_table', ['table' => 'orders'], $t);
        Assert::same(true, $trunc['confirmation_required']);
        Assert::same(1, db_count($env, $t, 'orders'));
        $env->tool('db_confirm_operation', ['operation_id' => $trunc['operation_id'], 'challenge' => $trunc['challenge']], $t);
        Assert::same(0, db_count($env, $t, 'orders'));

        $drop = $env->tool('db_drop_table', ['table' => 'orders', 'if_exists' => true], $t);
        Assert::same(true, $drop['confirmation_required']);
        $env->tool('db_confirm_operation', ['operation_id' => $drop['operation_id'], 'challenge' => $drop['challenge']], $t);
        $msg = db_fail($env, $t, 'db_get_table_status', ['table' => 'orders']);
        Assert::contains('not found', strtolower($msg));

        // create_table + drop_if_exists is confirmation-gated; plain create runs directly.
        $plain = $env->tool('db_create_table', [
            'table' => 'tmp',
            'columns' => [['name' => 'id', 'type' => 'INTEGER', 'nullable' => false, 'primary_key' => true]],
        ], $t);
        Assert::same(true, $plain['created']);
        $gated = $env->tool('db_create_table', [
            'table' => 'tmp',
            'drop_if_exists' => true,
            'columns' => [['name' => 'id', 'type' => 'INTEGER', 'nullable' => false, 'primary_key' => true]],
        ], $t);
        Assert::same(true, $gated['confirmation_required']);
        $env->tool('db_confirm_operation', ['operation_id' => $gated['operation_id'], 'challenge' => $gated['challenge']], $t);
        Assert::same(0, db_count($env, $t, 'tmp'));

        // alter_table: adding a column runs directly; dropping one is gated.
        $alter = $env->tool('db_alter_table', [
            'table' => 'tmp',
            'add_columns' => [['name' => 'label', 'type' => 'TEXT']],
        ], $t);
        Assert::same(true, $alter['altered']);
        $alter2 = $env->tool('db_alter_table', [
            'table' => 'tmp',
            'drop_columns' => ['label'],
        ], $t);
        Assert::same(true, $alter2['confirmation_required']);
        $env->tool('db_confirm_operation', ['operation_id' => $alter2['operation_id'], 'challenge' => $alter2['challenge']], $t);
        $desc = $env->tool('db_get_columns', ['table' => 'tmp'], $t);
        Assert::count(1, $desc['columns']);
    },

    'readonly_connection_refuses_writes' => static function (): void {
        $env = DbTestEnv::create();
        $t = DbTestEnv::TOKEN_FULL;
        // The readonly connection's file starts empty; reads work fine.
        $empty = $env->tool('db_execute_query', ['connection' => 'readonly', 'sql' => 'SELECT 1 AS one'], $t);
        Assert::same(1, (int) $empty['rows'][0]['one']);
        $msg = db_fail($env, $t, 'db_insert_record', ['connection' => 'readonly', 'table' => 'x', 'values' => ['id' => 1]]);
        Assert::contains('read-only', $msg);
        $msg = db_fail($env, $t, 'db_execute_query', ['connection' => 'readonly', 'sql' => 'CREATE TABLE x (id INTEGER)']);
        Assert::contains('read-only', $msg);
    },

    'global_readonly_mode_disables_write_tools' => static function (): void {
        $env = DbTestEnv::create(['permissions' => ['database' => ['readonly' => true]]]);
        // Write tools are hidden, so seed the table through raw PDO instead.
        $path = (string) $env->config->get('database.connections.test.database');
        $pdo = new PDO('sqlite:' . $path);
        $pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT, age INTEGER)');
        $pdo->exec('INSERT INTO users VALUES (1, \'alice\', 30)');

        $msg = db_fail($env, DbTestEnv::TOKEN_FULL, 'db_insert_record', ['table' => 'users', 'values' => ['id' => 9, 'name' => 'n', 'age' => 1]]);
        Assert::contains('Unknown tool', $msg, 'write tool is hidden in readonly mode');
        $read = $env->tool('db_count_records', ['table' => 'users'], DbTestEnv::TOKEN_FULL);
        Assert::same(1, (int) $read['count']);
    },

    'permission_switches_gate_tools_and_confirmation_revalidation' => static function (): void {
        $env = DbTestEnv::create(['permissions' => ['database' => ['delete' => false]]]);
        DbTestEnv::fixture($env);
        $names = db_tool_names($env, DbTestEnv::TOKEN_FULL);
        Assert::false(in_array('db_delete_record', $names, true), 'delete tool hidden when permissions.database.delete is off');
        Assert::true(in_array('db_get_records', $names, true));
        $msg = db_fail($env, DbTestEnv::TOKEN_FULL, 'db_execute_query', ['sql' => 'DELETE FROM users WHERE id = 1']);
        Assert::contains('requires capability: db_delete', $msg, 'delete switch off strips db_delete from effective scopes');

        // Confirmation revalidation: a frozen operation re-checks permissions right
        // before execution, so a permission switch between prepare and confirm blocks it.
        $manager = $env->service('db.manager');
        $prepared = $manager->confirmations()->prepare('db-full', [
            'action' => 'delete_records',
            'connection' => 'test',
            'database' => null,
            'table' => 'users',
            'statements' => [['sql' => 'DELETE FROM "users" WHERE "id" = ?', 'params' => [1]]],
            'destructive' => true,
        ]);
        $op = $prepared['operation'] + ['action' => 'delete_records', 'connection' => 'test', 'table' => 'users'];
        try {
            $manager->revalidateOperation($op, ['db_delete', 'db_read']);
            throw new TestFailure('revalidation should have failed with delete disabled');
        } catch (AuthorizationException $e) {
            Assert::contains('requires capability: db_delete', $e->getMessage(), 'revalidation re-checks the permission switch before execution');
        }
    },

    'export_tables_and_databases_to_bounded_files' => static function (): void {
        $env = DbTestEnv::create();
        DbTestEnv::fixture($env);
        $t = DbTestEnv::TOKEN_FULL;

        $csv = $env->tool('db_export_table', ['table' => 'users', 'format' => 'csv'], $t);
        Assert::same(3, (int) $csv['rows']);
        $dir = (string) $env->config->get('database.export_directory');
        Assert::true(is_file($dir . '/' . $csv['file']), 'csv export file exists in the protected export directory');
        $content = (string) file_get_contents($dir . '/' . $csv['file']);
        Assert::contains('alice', $content);
        Assert::notContains('password', $content);

        $sql = $env->tool('db_export_table', ['table' => 'users', 'format' => 'sql'], $t);
        $sqlContent = (string) file_get_contents($dir . '/' . $sql['file']);
        Assert::contains('CREATE TABLE', $sqlContent);
        Assert::contains('INSERT INTO', $sqlContent);

        $filtered = $env->tool('db_export_table', ['table' => 'users', 'format' => 'csv', 'where' => ['age' => ['operator' => '>', 'value' => 25]], 'limit' => 1], $t);
        Assert::same(1, (int) $filtered['rows']);

        $dbExport = $env->tool('db_export_database', ['format' => 'csv'], $t);
        Assert::same(3, (int) $dbExport['tables'], 'all fixture tables exported');

        $status = $env->tool('db_get_export_status', [], $t);
        Assert::true($status['total'] >= 4, 'export status lists the generated files');

        // The export tool is hidden without the db_export scope.
        $msg = db_fail($env, DbTestEnv::TOKEN_RO, 'db_export_table', ['table' => 'users']);
        Assert::contains('Unknown tool', $msg);
    },

    'export_size_cap_removes_partial_files' => static function (): void {
        $env = DbTestEnv::create(['database' => ['max_export_size' => 1024]]);
        DbTestEnv::fixture($env);
        $t = DbTestEnv::TOKEN_FULL;

        // Insert a row big enough to blow the 1 KiB cap.
        $env->tool('db_insert_record', [
            'table' => 'users',
            'values' => ['id' => 50, 'name' => str_repeat('x', 4000), 'age' => 1],
        ], $t);

        $before = $env->tool('db_get_export_status', [], $t);
        $msg = db_fail($env, $t, 'db_export_table', ['table' => 'users', 'format' => 'csv']);
        Assert::contains('limit', $msg);
        $after = $env->tool('db_get_export_status', [], $t);
        Assert::same((int) $before['total'], (int) $after['total'], 'partial export file was cleaned up');
    },

    'credentials_never_leak_in_errors_or_payloads' => static function (): void {
        $env = DbTestEnv::create([
            'database' => ['connections' => ['broken-mysql' => [
                'driver' => 'mysql',
                'host' => '127.0.0.1',
                'port' => 33061,
                'username' => 'dbuser',
                'password' => 'super-secret-pw',
                'database' => 'appdb',
            ]]],
        ]);
        DbTestEnv::fixture($env);
        $t = DbTestEnv::TOKEN_FULL;

        $msg = db_fail($env, $t, 'db_test_connection', ['connection' => 'broken-mysql']);
        Assert::notContains('super-secret-pw', $msg);
        Assert::notContains("user 'dbuser'", $msg);

        // Service layer: the factory sanitizes PDO errors the same way.
        try {
            $env->service('db.factory')->open('broken-mysql');
            throw new TestFailure('Expected the broken connection to fail');
        } catch (DatabaseException $e) {
            Assert::notContains('super-secret-pw', $e->getMessage());
            Assert::notContains("'dbuser'", $e->getMessage());
        }

        $info = $env->tool('server_get_database_info', [], $t);
        $json = json_encode($info);
        Assert::notContains('super-secret-pw', $json);
        $entries = [];
        foreach ($info['databases'] as $d) {
            $entries[(string) $d['name']] = $d;
        }
        Assert::same('failed', $entries['broken-mysql']['status'] ?? null);
        Assert::notContains('username', json_encode($entries['broken-mysql']));

        // Confirmation records must never contain credentials either.
        $del = $env->tool('db_execute_query', ['sql' => 'DELETE FROM users WHERE id = 1'], $t);
        $cacheDir = (string) $env->config->get('storage.cache_directory') . '/dbconfirmations';
        $record = (string) file_get_contents($cacheDir . '/' . hash('sha256', (string) $del['operation_id']) . '.json');
        Assert::notContains('super-secret-pw', $record);
        $env->tool('db_cancel_operation', ['operation_id' => $del['operation_id']], $t);
    },

    'sql_classifier_preserves_literals_handles_cte_explain_and_rejects_outfile' => static function (): void {
        $classifier = new Assistant\Database\Query\QueryClassifier();

        // Whitespace inside quoted literals must be preserved in the statement sent to PDO.
        $select = $classifier->classify("SELECT 'a   b' AS s");
        Assert::same('select', $select['kind']);
        Assert::same("SELECT 'a   b' AS s", $select['statement']);

        // CTEs inherit the kind of their main statement instead of always reading as select.
        Assert::same('delete', $classifier->classify('WITH x AS (SELECT 1) DELETE FROM users WHERE id = 1')['kind']);
        Assert::same('update', $classifier->classify('WITH x AS (SELECT 1) UPDATE users SET name = ?')['kind']);
        Assert::same('insert', $classifier->classify('WITH x AS (SELECT 1) INSERT INTO users (id) VALUES (1)')['kind']);
        Assert::same('select', $classifier->classify('WITH x AS (SELECT 1) SELECT * FROM x')['kind']);

        // EXPLAIN is read-only only when it explains a read; EXPLAIN of DML is that DML kind.
        Assert::same('explain', $classifier->classify('EXPLAIN SELECT * FROM users')['kind']);
        Assert::same('explain', $classifier->classify('EXPLAIN ANALYZE SELECT * FROM users')['kind']);
        Assert::same('delete', $classifier->classify('EXPLAIN DELETE FROM users')['kind']);
        Assert::same('delete', $classifier->classify('EXPLAIN ANALYZE DELETE FROM users')['kind']);

        // SELECT ... INTO OUTFILE/DUMPFILE is rejected outright.
        try {
            $classifier->classify("SELECT * FROM users INTO OUTFILE '/tmp/users.txt'");
            throw new TestFailure('Expected INTO OUTFILE to be rejected');
        } catch (DatabaseException $e) {
            Assert::contains('OUTFILE', $e->getMessage());
        }

        // End-to-end literal preservation on the live SQLite driver.
        $env = DbTestEnv::create();
        DbTestEnv::fixture($env);
        $q = $env->tool('db_execute_query', ['sql' => "SELECT 'a   b' AS s"], DbTestEnv::TOKEN_FULL);
        Assert::same('a   b', $q['rows'][0]['s'], 'spaces inside a SQL string literal must survive classification');
    },

    'db_explain_query_only_accepts_select_and_execute_query_capabilities_match_kind' => static function (): void {
        $env = DbTestEnv::create();
        DbTestEnv::fixture($env);
        $full = DbTestEnv::TOKEN_FULL;
        $writer = DbTestEnv::TOKEN_WRITER;

        foreach ([
            'DELETE FROM users WHERE id = 1',
            'UPDATE users SET name = x WHERE id = 1',
            'WITH x AS (SELECT 1) DELETE FROM users WHERE id = 1',
            'EXPLAIN DELETE FROM users',
        ] as $bad) {
            $msg = db_fail($env, $full, 'db_explain_query', ['sql' => $bad]);
            Assert::contains('SELECT', $msg);
        }

        // db_write alone cannot run CREATE/ALTER through db_execute_query.
        $msg = db_fail($env, $writer, 'db_execute_query', ['sql' => 'CREATE TABLE should_not_exist (id INTEGER)']);
        Assert::contains('requires capability: db_schema', $msg);
        $msg = db_fail($env, $writer, 'db_execute_query', ['sql' => 'ALTER TABLE users ADD COLUMN nope TEXT']);
        Assert::contains('requires capability: db_schema', $msg);

        // A data-modifying CTE is treated as DELETE, not as a read.
        $msg = db_fail($env, $writer, 'db_execute_query', ['sql' => 'WITH x AS (SELECT 1) DELETE FROM users WHERE id = 1']);
        Assert::contains('requires capability: db_delete', $msg);
        Assert::same(3, db_count($env, $full, 'users'), 'rejected CTE delete changed nothing');

        $preview = $env->tool('db_execute_query', ['sql' => 'WITH x AS (SELECT 1) DELETE FROM users WHERE id = 1'], $full);
        Assert::same(true, $preview['confirmation_required']);
        Assert::same('delete', $preview['preview']['kind']);
        $env->tool('db_cancel_operation', ['operation_id' => $preview['operation_id']], $full);
        Assert::same(3, db_count($env, $full, 'users'));

        // Statement control kinds such as USE/LOCK preview instead of running inline.
        $use = $env->tool('db_execute_query', ['sql' => 'USE main'], $full);
        Assert::same(true, $use['confirmation_required']);
        $env->tool('db_cancel_operation', ['operation_id' => $use['operation_id']], $full);

        // Confirmation revalidation maps execute_sql_create/alter to the schema capability.
        $manager = $env->service('db.manager');
        $op = ['action' => 'execute_sql_create', 'connection' => 'test'];
        try {
            $manager->revalidateOperation($op, ['db_write']);
            throw new TestFailure('execute_sql_create should require db_schema');
        } catch (AuthorizationException $e) {
            Assert::contains('requires capability: db_schema', $e->getMessage());
        }
        $manager->revalidateOperation($op, ['db_schema']);
    },

    'like_search_escapes_wildcards_and_column_list_validation_is_strict' => static function (): void {
        $env = DbTestEnv::create();
        DbTestEnv::fixture($env);
        $t = DbTestEnv::TOKEN_FULL;

        $env->tool('db_insert_record', [
            'table' => 'users',
            'values' => ['id' => 10, 'name' => '100%_done', 'age' => 20],
        ], $t);

        foreach (['%', '_'] as $term) {
            $found = $env->tool('db_search_records', ['table' => 'users', 'term' => $term], $t);
            Assert::same(['100%_done'], array_map(static fn (array $r): string => (string) $r['name'], $found['rows']), 'literal wildcard must not match all rows for term: ' . $term);
        }

        $msg = db_fail($env, $t, 'db_get_records', ['table' => 'users', 'columns' => ['*', 'id']]);
        Assert::contains('"*"', $msg);
        $wildcard = $env->tool('db_get_records', ['table' => 'users', 'columns' => ['*'], 'limit' => 1], $t);
        Assert::true(isset($wildcard['rows'][0]['age']), '"*" alone selects all columns');

        try {
            Assistant\Database\Query\SqlBuilder::where(['id' => new stdClass()], static fn (string $id): string => '"' . $id . '"');
            throw new TestFailure('Expected an object filter value to be rejected');
        } catch (DatabaseException $e) {
            Assert::contains('not a valid scalar', $e->getMessage());
        }
    },

    'database_argument_is_ignored_on_sqlite_and_permissions_enabled_gate_hides_module' => static function (): void {
        $env = DbTestEnv::create();
        DbTestEnv::fixture($env);
        $t = DbTestEnv::TOKEN_FULL;

        $rows = $env->tool('db_get_records', ['database' => 'any_schema_name', 'table' => 'users', 'limit' => 1], $t);
        Assert::count(1, $rows['rows'], 'SQLite ignores the optional database argument');

        $off = DbTestEnv::create(['permissions' => ['database' => ['enabled' => false]]]);
        $names = db_tool_names($off, $t);
        foreach ($names as $name) {
            Assert::false(str_starts_with($name, 'db_'), 'database tools hidden when permissions.database.enabled=false: ' . $name);
        }
        $msg = db_fail($off, $t, 'db_get_records', ['table' => 'users']);
        Assert::contains('Unknown tool', $msg);
        $info = $off->tool('server_get_database_info', [], $t);
        Assert::same(false, $info['module_enabled']);
    },

    'query_executor_strips_trailing_semicolon_for_limit_and_enforces_byte_cap' => static function (): void {
        $env = DbTestEnv::create();
        DbTestEnv::fixture($env);
        $t = DbTestEnv::TOKEN_FULL;

        $semi = $env->tool('db_execute_query', ['sql' => 'SELECT id FROM users ORDER BY id;', 'limit' => 2], $t);
        Assert::same(2, count($semi['rows']), 'LIMIT is appended after stripping a trailing semicolon');
        $comment = $env->tool('db_execute_query', ['sql' => 'SELECT id FROM users ORDER BY id -- trailing comment', 'limit' => 2], $t);
        Assert::same(2, count($comment['rows']), 'LIMIT is placed on a new line so a line comment cannot swallow it');

        $small = DbTestEnv::create(['database' => ['max_result_bytes' => 1024]]);
        DbTestEnv::fixture($small);
        $result = $small->tool('db_execute_query', [
            'sql' => 'SELECT ? AS big',
            'params' => [str_repeat('x', 4000)],
        ], $t);
        Assert::same([], $result['rows'], 'a single row that alone exceeds max_result_bytes is omitted');
        Assert::same(true, $result['truncated']);
    },

    'exports_use_unique_names_complete_sql_transactions_and_enforce_database_byte_cap' => static function (): void {
        $env = DbTestEnv::create();
        DbTestEnv::fixture($env);
        $t = DbTestEnv::TOKEN_FULL;
        $dir = (string) $env->config->get('database.export_directory');

        $a = $env->tool('db_export_table', ['table' => 'users', 'format' => 'csv'], $t);
        $b = $env->tool('db_export_table', ['table' => 'users', 'format' => 'csv'], $t);
        Assert::true($a['file'] !== $b['file'], 'same-second exports get distinct filenames');
        Assert::true(is_file($dir . '/' . $a['file']) && is_file($dir . '/' . $b['file']));

        $sql = $env->tool('db_export_table', ['table' => 'users', 'format' => 'sql'], $t);
        $sqlContent = (string) file_get_contents($dir . '/' . $sql['file']);
        Assert::contains("BEGIN;\n", $sqlContent);
        Assert::true(str_ends_with(trim($sqlContent), 'COMMIT;'), 'SQL export closes its transaction');

        $cap = DbTestEnv::create(['database' => ['max_export_size' => 1500]]);
        DbTestEnv::fixture($cap);
        foreach (['big_a', 'big_z'] as $table) {
            $cap->tool('db_create_table', [
                'table' => $table,
                'columns' => [
                    ['name' => 'id', 'type' => 'INTEGER', 'nullable' => false, 'primary_key' => true],
                    ['name' => 'name', 'type' => 'TEXT'],
                ],
            ], $t);
            $cap->tool('db_insert_record', [
                'table' => $table,
                'values' => ['id' => 1, 'name' => str_repeat('x', 1200)],
            ], $t);
        }
        $before = $cap->tool('db_get_export_status', [], $t);
        $msg = db_fail($cap, $t, 'db_export_database', ['format' => 'csv']);
        Assert::contains('limit', strtolower($msg));
        Assert::same((int) $before['total'], (int) $cap->tool('db_get_export_status', [], $t)['total'], 'whole-database cap cleans up all partial files');
    },

    'connection_factory_prefers_literal_default_named_connection' => static function (): void {
        $env = DbTestEnv::create(['database' => ['connections' => [
            'default' => [
                'driver' => 'sqlite',
                'database' => 'C:/nonexistent/default-named.sqlite',
            ],
        ]]]);
        $factory = $env->service('db.factory');
        Assert::same('C:/nonexistent/default-named.sqlite', $factory->resolve('default')['database']);
        $testPath = (string) $env->config->get('database.connections.test.database');
        Assert::same($testPath, $factory->resolve('')['database'], 'omitted connection still resolves to default_connection');
    },
];
