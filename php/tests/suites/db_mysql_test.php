<?php

declare(strict_types=1);

/**
 * MySQL integration suite: exercises the MysqlDriver / MysqlConnection path against
 * the local development server (127.0.0.1:3306, root / empty password, as provided
 * by the local Laragon installation). All data lives in the scratch database
 * "assistant_mcp_test" (plus temporary scratch databases created and dropped by
 * the schema-qualification test); no pre-existing database on the server is touched.
 *
 * If the server is not running, the suite fails with a clear instruction instead
 * of silently skipping: the core database suite (SQLite) remains fully hermetic.
 */

const MYSQL_TEST_HOST = '127.0.0.1';
const MYSQL_TEST_PORT = 3306;
const MYSQL_TEST_USER = 'root';
const MYSQL_TEST_PASSWORD = '';
const MYSQL_TEST_DB = 'assistant_mcp_test';

function mysql_fail(TestEnvironment $env, string $token, string $tool, array $args): string
{
    try {
        $env->tool($tool, $args, $token);
    } catch (TestFailure $e) {
        return $e->getMessage();
    }
    throw new TestFailure('Expected tool failure for ' . $tool . ', but it succeeded.');
}

function mysql_count(TestEnvironment $env, string $token, string $table, array $where = []): int
{
    $args = ['connection' => 'mysql', 'table' => $table];
    if ($where !== []) {
        $args['where'] = $where;
    }
    $result = $env->tool('db_count_records', $args, $token);
    return (int) $result['count'];
}

/**
 * Open a raw admin PDO to the local server (root/empty password) and rebuild the
 * scratch database. Fails with setup instructions when the server is unreachable.
 */
function mysql_fixture(TestEnvironment $env, string $token = DbTestEnv::TOKEN_FULL): PDO
{
    try {
        $pdo = new PDO(
            sprintf('mysql:host=%s;port=%d;charset=utf8mb4', MYSQL_TEST_HOST, MYSQL_TEST_PORT),
            MYSQL_TEST_USER,
            MYSQL_TEST_PASSWORD,
            [PDO::ATTR_TIMEOUT => 5, PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
    } catch (PDOException $e) {
        throw new TestFailure(
            'Local MySQL server is not reachable at ' . MYSQL_TEST_HOST . ':' . MYSQL_TEST_PORT
            . ' (expected root/empty password). Start it (e.g. Laragon: Start -> MySQL) and re-run: '
            . $e->getMessage()
        );
    }

    $pdo->exec('DROP DATABASE IF EXISTS ' . MYSQL_TEST_DB);
    $pdo->exec('CREATE DATABASE ' . MYSQL_TEST_DB . ' CHARACTER SET utf8mb4');
    $pdo->exec('USE ' . MYSQL_TEST_DB);
    $pdo->exec('CREATE TABLE users (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(64) NOT NULL,
        age INT NULL,
        INDEX idx_users_name (name)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    $pdo->exec("INSERT INTO users (id, name, age) VALUES (1, 'alice', 30), (2, 'bob', 25), (3, 'carol', 40)");
    $pdo->exec('CREATE TABLE orders (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        user_id INT UNSIGNED NULL,
        note VARCHAR(128) NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    $pdo->exec("INSERT INTO orders (id, user_id, note) VALUES (100, 1, 'first order')");
    $pdo->exec('CREATE TABLE products (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(128) NOT NULL,
        user_id INT UNSIGNED NULL,
        price DECIMAL(10,2) NULL,
        CONSTRAINT fk_products_users FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    $pdo->exec("INSERT INTO products (id, name, user_id, price) VALUES (1, 'widget', 2, 9.50)");
    return $pdo;
}

function mysql_env(array $extra = []): TestEnvironment
{
    $withMysql = ['database' => ['connections' => [
        'mysql' => [
            'driver' => 'mysql',
            'host' => MYSQL_TEST_HOST,
            'port' => MYSQL_TEST_PORT,
            'username' => MYSQL_TEST_USER,
            'password' => MYSQL_TEST_PASSWORD,
            'database' => MYSQL_TEST_DB,
            'permissions' => ['drop' => true],
        ],
        'mysql-bad' => [
            'driver' => 'mysql',
            'host' => MYSQL_TEST_HOST,
            'port' => MYSQL_TEST_PORT,
            'username' => MYSQL_TEST_USER,
            'password' => 'wrong-password-never-shown',
            'database' => MYSQL_TEST_DB,
        ],
    ]]];
    foreach ($extra as $key => $value) {
        if (is_array($value) && isset($withMysql[$key]) && is_array($withMysql[$key]) && !array_is_list($value) && !array_is_list($withMysql[$key])) {
            $withMysql[$key] = array_replace_recursive($withMysql[$key], $value);
        } else {
            $withMysql[$key] = $value;
        }
    }
    return DbTestEnv::create($withMysql);
}

return [
    'mysql_discovery_reports_engine_schema_and_server_info' => static function (): void {
        $env = mysql_env();
        mysql_fixture($env);
        $t = DbTestEnv::TOKEN_FULL;

        $list = $env->tool('db_list_connections', [], $t);
        $names = array_map(static fn (array $c): string => (string) $c['name'], $list['connections']);
        Assert::true(in_array('mysql', $names, true), 'mysql connection is configured');
        Assert::true(in_array('mysql-bad', $names, true), 'the bad-credential connection is configured');

        $ping = $env->tool('db_test_connection', ['connection' => 'mysql'], $t);
        Assert::same('ok', $ping['status']);
        Assert::same('MySQL', $ping['engine'], 'Laragon ships MySQL 8.0.30');
        Assert::matches('/^(\d+)\./', (string) $ping['version'], 'server version is reported');
        Assert::same(true, $ping['detected']);

        $info = $env->tool('db_get_server_info', ['connection' => 'mysql'], $t);
        Assert::same(MYSQL_TEST_DB, $info['active_database']);
        Assert::same('connected', $info['connection_status']);
        Assert::true(str_contains((string) $info['charset'], 'utf8'), 'charset reported, got: ' . (string) $info['charset']);

        $dbs = $env->tool('db_list_databases', ['connection' => 'mysql'], $t);
        $dbNames = array_map(static fn (array $d): string => (string) $d['name'], $dbs['databases']);
        Assert::true(in_array(MYSQL_TEST_DB, $dbNames, true), 'scratch database is visible');
        Assert::true(!in_array('mysql', $dbNames, true), 'system database is hidden');

        $tables = $env->tool('db_list_tables', ['connection' => 'mysql', 'limit' => 2], $t);
        Assert::count(2, $tables['items'], 'page of 2 must not exceed the limit');
        Assert::same(true, $tables['has_more']);
        $allTables = array_map(static fn (array $i): string => (string) $i['table_name'], $env->tool('db_list_tables', ['connection' => 'mysql'], $t)['items']);
        foreach (['users', 'orders', 'products'] as $tableName) {
            Assert::true(in_array($tableName, $allTables, true), 'table list includes ' . $tableName);
        }

        $desc = $env->tool('db_describe_table', ['connection' => 'mysql', 'table' => 'users'], $t);
        $colNames = array_map(static fn (array $c): string => (string) $c['column_name'], $desc['columns']);
        foreach (['id', 'name', 'age'] as $col) {
            Assert::true(in_array($col, $colNames, true), 'users has column ' . $col);
        }
        $fkTypes = array_map(static fn (array $c): string => (string) $c['type'], $desc['constraints']);
        Assert::true(in_array('PRIMARY KEY', $fkTypes, true), 'constraints report the PRIMARY KEY');

        $fks = $env->tool('db_get_foreign_keys', ['connection' => 'mysql', 'table' => 'products'], $t);
        Assert::count(1, $fks['foreign_keys']);
        Assert::same('users', (string) $fks['foreign_keys'][0]['referenced_table_name']);
        Assert::same('user_id', (string) $fks['foreign_keys'][0]['column_name']);

        $rels = $env->tool('db_get_table_relationships', ['connection' => 'mysql', 'table' => 'users'], $t);
        Assert::count(0, $rels['relationships']['outgoing']);
        Assert::count(1, $rels['relationships']['incoming']);
        Assert::same('products', (string) $rels['relationships']['incoming'][0]['table_name']);

        $cols = $env->tool('db_get_columns', ['connection' => 'mysql', 'table' => 'users'], $t);
        Assert::count(3, $cols['columns']);
        $idx = $env->tool('db_get_indexes', ['connection' => 'mysql', 'table' => 'users'], $t);
        $idxNames = array_map(static fn (array $i): string => (string) $i['index_name'], $idx['indexes']);
        Assert::true(in_array('PRIMARY', $idxNames, true), 'PRIMARY index is listed');
        Assert::true(in_array('idx_users_name', $idxNames, true), 'the fixture index is listed');

        $cons = $env->tool('db_get_constraints', ['connection' => 'mysql', 'table' => 'users'], $t);
        $types = array_map(static fn (array $c): string => (string) $c['type'], $cons['constraints']);
        Assert::true(in_array('PRIMARY KEY', $types, true));

        $status = $env->tool('db_get_table_status', ['connection' => 'mysql', 'table' => 'users'], $t);
        Assert::same(3, (int) $status['status']['row_estimate']);
    },

    'mysql_prepared_queries_pagination_and_classification' => static function (): void {
        $env = mysql_env();
        mysql_fixture($env);
        $t = DbTestEnv::TOKEN_FULL;

        $page = $env->tool('db_get_records', [
            'connection' => 'mysql',
            'table' => 'users',
            'where' => ['age' => ['operator' => '>', 'value' => 20]],
            'order_by' => ['id DESC'],
            'limit' => 2,
            'offset' => 1,
        ], $t);
        $ids = array_map(static fn (array $r): int => (int) $r['id'], $page['rows']);
        Assert::same([2, 1], $ids, 'filtered + ordered + paginated record read on MySQL');

        Assert::same(2, mysql_count($env, $t, 'users', ['age' => ['operator' => '>', 'value' => 25]]));
        Assert::same(3, mysql_count($env, $t, 'users'));

        $found = $env->tool('db_search_records', ['connection' => 'mysql', 'table' => 'users', 'term' => 'li'], $t);
        Assert::same(['alice'], array_map(static fn (array $r): string => (string) $r['name'], $found['rows']));

        $q = $env->tool('db_execute_query', [
            'connection' => 'mysql',
            'sql' => 'SELECT name FROM users WHERE age > ?',
            'params' => [30],
        ], $t);
        Assert::same(['carol'], array_map(static fn (array $r): string => (string) $r['name'], $q['rows']));
        Assert::same('select', $q['kind']);

        $explain = $env->tool('db_explain_query', ['connection' => 'mysql', 'sql' => 'SELECT * FROM users'], $t);
        Assert::count(1, $explain['rows']);
        Assert::same('explain', $explain['kind']);

        // The ANSI sql_mode the factory applies is visible through the server variable.
        $mode = $env->tool('db_execute_query', ['connection' => 'mysql', 'sql' => 'SELECT @@sql_mode AS mode'], $t);
        Assert::contains('ANSI', (string) $mode['rows'][0]['mode'], 'ANSI sql_mode is applied to the session');

        // A quoted semicolon is not a multi-statement injection.
        $quoted = $env->tool('db_execute_query', [
            'connection' => 'mysql',
            "sql" => "SELECT COUNT(*) AS n FROM users WHERE name = 'x; DROP TABLE users'",
        ], $t);
        Assert::same(0, (int) $quoted['rows'][0]['n']);

        // A real multi-statement payload is rejected and nothing runs.
        $msg = mysql_fail($env, $t, 'db_execute_query', ['connection' => 'mysql', 'sql' => 'SELECT 1; SELECT 2']);
        Assert::contains('single SQL statement', $msg);
        Assert::same(3, mysql_count($env, $t, 'users'), 'table survived the rejected multi-statement SQL');
    },

    'mysql_writes_run_and_destructives_require_confirmation' => static function (): void {
        $env = mysql_env();
        mysql_fixture($env);
        $t = DbTestEnv::TOKEN_FULL;

        // Structured insert runs directly and reports the MySQL auto-increment id.
        $ins = $env->tool('db_insert_record', [
            'connection' => 'mysql',
            'table' => 'users',
            'values' => ['name' => 'dave', 'age' => 45],
        ], $t);
        Assert::same(1, (int) $ins['inserted']);
        Assert::same('4', (string) $ins['last_insert_id']);
        Assert::same(4, mysql_count($env, $t, 'users'));

        // Raw INSERT SQL previews for confirmation; confirm executes it once.
        $preview = $env->tool('db_execute_query', [
            'connection' => 'mysql',
            'sql' => 'INSERT INTO users (name, age) VALUES (?, ?)',
            'params' => ['erin', 22],
        ], $t);
        Assert::same(true, $preview['confirmation_required']);
        Assert::same(4, mysql_count($env, $t, 'users'), 'preview must not insert');
        $done = $env->tool('db_confirm_operation', [
            'operation_id' => $preview['operation_id'],
            'challenge' => $preview['challenge'],
        ], $t);
        Assert::same(true, $done['executed']);
        Assert::same(5, mysql_count($env, $t, 'users'));
        $msg = mysql_fail($env, $t, 'db_confirm_operation', [
            'operation_id' => $preview['operation_id'],
            'challenge' => $preview['challenge'],
        ]);
        Assert::contains('Unknown or already executed', $msg);

        // UPDATE through the structured tool runs directly (write capability).
        $upd = $env->tool('db_update_record', [
            'connection' => 'mysql',
            'table' => 'users',
            'values' => ['age' => 31],
            'where' => ['id' => 1],
        ], $t);
        Assert::same(1, (int) $upd['updated']);

        // DELETE previews, then confirms.
        $del = $env->tool('db_delete_record', [
            'connection' => 'mysql',
            'table' => 'users',
            'where' => ['id' => 5],
        ], $t);
        Assert::same(true, $del['confirmation_required']);
        $env->tool('db_confirm_operation', ['operation_id' => $del['operation_id'], 'challenge' => $del['challenge']], $t);
        Assert::same(4, mysql_count($env, $t, 'users'));

        // Truncate previews and a cancel leaves the table intact.
        $trunc = $env->tool('db_truncate_table', ['connection' => 'mysql', 'table' => 'orders'], $t);
        Assert::same(true, $trunc['confirmation_required']);
        $cancelled = $env->tool('db_cancel_operation', ['operation_id' => $trunc['operation_id']], $t);
        Assert::same(true, $cancelled['cancelled']);
        Assert::same(1, mysql_count($env, $t, 'orders'), 'cancelled truncate left the table in place');

        // Drop previews and confirms; the table is gone.
        $drop = $env->tool('db_drop_table', ['connection' => 'mysql', 'table' => 'products'], $t);
        Assert::same(true, $drop['confirmation_required']);
        $env->tool('db_confirm_operation', ['operation_id' => $drop['operation_id'], 'challenge' => $drop['challenge']], $t);
        $msg = mysql_fail($env, $t, 'db_get_table_status', ['connection' => 'mysql', 'table' => 'products']);
        Assert::contains('not found', strtolower($msg));
    },

    'mysql_error_messages_are_sanitized_on_the_live_server' => static function (): void {
        $env = mysql_env();
        mysql_fixture($env);
        $t = DbTestEnv::TOKEN_FULL;

        // The real server answers 1045 for the wrong password; neither the password
        // nor the username may surface in the tool error.
        $msg = mysql_fail($env, $t, 'db_test_connection', ['connection' => 'mysql-bad']);
        Assert::contains('Access denied', $msg, 'the live server reported the access failure');
        Assert::notContains('wrong-password-never-shown', $msg);
        Assert::notContains("user 'root'", $msg, 'username is redacted from the sanitized error');

        // The configured (good) connection stays healthy next to the broken one.
        $ok = $env->tool('db_test_connection', ['connection' => 'mysql'], $t);
        Assert::same('ok', $ok['status']);

        // server_get_database_info reports per-connection status without credentials.
        $info = $env->tool('server_get_database_info', [], $t);
        $entries = [];
        foreach ($info['databases'] as $d) {
            $entries[(string) $d['name']] = $d;
        }
        Assert::same('connected', $entries['mysql']['status']);
        Assert::same('failed', $entries['mysql-bad']['status']);
        $json = json_encode($entries['mysql-bad']);
        Assert::notContains('wrong-password-never-shown', (string) $json);
    },

    'mysql_exports_tables_to_bounded_files' => static function (): void {
        $env = mysql_env();
        mysql_fixture($env);
        $t = DbTestEnv::TOKEN_FULL;

        $csv = $env->tool('db_export_table', ['connection' => 'mysql', 'table' => 'users', 'format' => 'csv'], $t);
        Assert::same(3, (int) $csv['rows']);
        $dir = (string) $env->config->get('database.export_directory');
        Assert::true(is_file($dir . '/' . $csv['file']), 'csv export file exists in the protected export directory');
        $content = (string) file_get_contents($dir . '/' . $csv['file']);
        Assert::contains('alice', $content);

        $csvAgain = $env->tool('db_export_table', ['connection' => 'mysql', 'table' => 'users', 'format' => 'csv'], $t);
        Assert::true($csvAgain['file'] !== $csv['file'], 'same-second MySQL exports get unique filenames');

        $sql = $env->tool('db_export_table', ['connection' => 'mysql', 'table' => 'users', 'format' => 'sql'], $t);
        $sqlContent = (string) file_get_contents($dir . '/' . $sql['file']);
        Assert::contains('CREATE TABLE', $sqlContent);
        Assert::contains('INSERT INTO', $sqlContent);
        Assert::contains("BEGIN;\n", $sqlContent);
        Assert::true(str_ends_with(trim($sqlContent), 'COMMIT;'), 'MySQL SQL export closes its transaction');

        $dbExport = $env->tool('db_export_database', ['connection' => 'mysql', 'format' => 'csv'], $t);
        Assert::same(3, (int) $dbExport['tables'], 'all fixture tables exported');
    },

    'mysql_search_escapes_wildcards_schema_argument_qualifies_and_sys_prefix_is_not_hidden' => static function (): void {
        $env = mysql_env();
        $admin = mysql_fixture($env);
        $t = DbTestEnv::TOKEN_FULL;
        $probeDb = 'sys_assistant_mcp_probe';
        $admin->exec('DROP DATABASE IF EXISTS ' . $probeDb);
        $admin->exec('CREATE DATABASE ' . $probeDb);
        $admin->exec('CREATE TABLE ' . $probeDb . '.alt_users (id INT PRIMARY KEY, name VARCHAR(64) NOT NULL)');
        $admin->exec("INSERT INTO " . $probeDb . ".alt_users (id, name) VALUES (1, 'zeta')");
        try {
            // LIKE wildcards are literal, escaped with a portable ESCAPE clause.
            $env->tool('db_insert_record', [
                'connection' => 'mysql',
                'table' => 'users',
                'values' => ['name' => '100%_done', 'age' => 20],
            ], $t);
            foreach (['%', '_'] as $term) {
                $found = $env->tool('db_search_records', [
                    'connection' => 'mysql',
                    'table' => 'users',
                    'term' => $term,
                ], $t);
                Assert::same(
                    ['100%_done'],
                    array_map(static fn (array $r): string => (string) $r['name'], $found['rows']),
                    'MySQL LIKE must treat escaped wildcard literally for term: ' . $term
                );
            }

            // A database named like a system schema is still listed (exact-match filter only).
            $dbs = $env->tool('db_list_databases', ['connection' => 'mysql'], $t);
            $names = array_map(static fn (array $d): string => (string) $d['name'], $dbs['databases']);
            Assert::true(in_array($probeDb, $names, true), 'user database with sys prefix must stay visible');
            Assert::true(!in_array('sys', $names, true), 'real sys system database stays hidden');

            // The database argument qualifies the table on MySQL instead of being ignored.
            $rows = $env->tool('db_get_records', [
                'connection' => 'mysql',
                'database' => $probeDb,
                'table' => 'alt_users',
            ], $t);
            Assert::same(['zeta'], array_map(static fn (array $r): string => (string) $r['name'], $rows['rows']));
        } finally {
            $admin->exec('DROP DATABASE IF EXISTS ' . $probeDb);
        }
    },
];
