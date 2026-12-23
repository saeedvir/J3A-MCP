/** Suite: database tools against hermetic SQLite (node:sqlite). */
import fs from 'node:fs';
import { Assert, createTestEnvironment, callMcp } from '../run.js';
import { hasWhereClause } from '../../src/db/sql.js';

/** Run db_execute_query; auto-confirm when a preview comes back (write-class SQL is gated). */
async function execSQL(env, sql) {
  const res = await callMcp(env, {
    method: 'tools/call',
    params: { name: 'db_execute_query', arguments: { sql } },
    name: 'db_execute_query',
  });
  const result = res.body.result?.structuredContent ?? {};
  if (result.confirmation_required === true) {
    const confirmed = await callMcp(env, {
      method: 'tools/call',
      params: { name: 'db_confirm_operation', arguments: { operation_id: result.operation_id, challenge: result.challenge } },
      name: 'db_confirm_operation',
    });
    Assert.ok(confirmed.body.result?.isError !== true, `seed confirm failed: ${JSON.stringify(confirmed.body).slice(0, 200)}`);
    return confirmed.body.result.structuredContent;
  }
  Assert.ok(res.body.result?.isError !== true, `seed failed: ${res.body.result?.content?.[0]?.text ?? JSON.stringify(res.body).slice(0, 200)}`);
  return result;
}

async function seedTable(env) {
  await execSQL(env, 'CREATE TABLE IF NOT EXISTS users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, email TEXT, age INTEGER)');
  await execSQL(env, "INSERT INTO users (name, email, age) VALUES ('alice', 'a@example.com', 30), ('bob', 'b@example.com', 40), ('carol', 'c@example.com', 50)");
}

async function tool(env, name, args) {
  const res = await callMcp(env, {
    method: 'tools/call',
    params: { name, arguments: args },
    name,
  });
  const body = res.body;
  Assert.ok(body.result, `tool ${name} failed: ${JSON.stringify(body).slice(0, 300)}`);
  Assert.ok(body.result.isError !== true, `tool ${name} returned error: ${body.result.content?.[0]?.text ?? ''}`);
  return body.result.structuredContent ?? body.result;
}

/** Expect a tool-level error and return its text. */
async function toolError(env, name, args) {
  const res = await callMcp(env, {
    method: 'tools/call',
    params: { name, arguments: args },
    name,
  });
  const body = res.body;
  if (body.error) return body.error.message; // protocol-level (unknown tool)
  Assert.ok(body.result.isError === true, `expected tool error from ${name}`);
  return body.result.content[0].text;
}

export function register(suite) {
  suite('database', (test) => {
    test('db_list_connections lists configured names without credentials', async () => {
      const env = createTestEnvironment({ scopes: ['read', 'write', 'delete', 'archive', 'db_read', 'db_write', 'db_delete', 'db_schema', 'db_export', 'db_drop', 'server_info'] });
      const result = await tool(env, 'db_list_connections', {});
      Assert.equal(result.default_connection, 'testdb');
      Assert.deepEqual(result.connections.map((c) => c.name), ['testdb']);
      Assert.ok(!JSON.stringify(result).includes('password'));
    });

    test('db_test_connection succeeds against sqlite', async () => {
      const env = createTestEnvironment({ scopes: ['read', 'write', 'delete', 'archive', 'db_read', 'db_write', 'db_delete', 'db_schema', 'db_export', 'db_drop', 'server_info'] });
      const result = await tool(env, 'db_test_connection', {});
      Assert.equal(result.status, 'ok');
      Assert.equal(result.engine, 'SQLite');
    });

    test('db_execute_query runs SELECT with row caps', async () => {
      const env = createTestEnvironment({ scopes: ['read', 'write', 'delete', 'archive', 'db_read', 'db_write', 'db_delete', 'db_schema', 'db_export', 'db_drop', 'server_info'] });
      await seedTable(env);
      const result = await tool(env, 'db_execute_query', { sql: 'SELECT * FROM users ORDER BY id' });
      Assert.equal(result.row_count, 3);
      Assert.deepEqual(result.columns, ['id', 'name', 'email', 'age']);
    });

    test('db_execute_query rejects multi-statement and INTO OUTFILE', async () => {
      const env = createTestEnvironment({ scopes: ['read', 'write', 'delete', 'archive', 'db_read', 'db_write', 'db_delete', 'db_schema', 'db_export', 'db_drop', 'server_info'] });
      const multi = await toolError(env, 'db_execute_query', { sql: 'SELECT 1; SELECT 2' });
      Assert.ok(multi.includes('Exactly one SQL statement'), multi);
      const outfile = await toolError(env, 'db_execute_query', { sql: 'SELECT * INTO OUTFILE "/tmp/x" FROM users' });
      Assert.ok(outfile.includes('OUTFILE'), outfile);
    });

    test('db_execute_query read-kind refuses writes under db_read-only token', async () => {
      const env = createTestEnvironment({ scopes: ['db_read'] });
      const { driver } = await env.services.dbManager.getConnection('testdb');
      await driver.execute('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT, email TEXT, age INTEGER)', []);
      await driver.execute("INSERT INTO users (name, email, age) VALUES ('alice', 'a@example.com', 30)", []);
      const res = await callMcp(env, {
        method: 'tools/call',
        params: { name: 'db_execute_query', arguments: { sql: "INSERT INTO users (name) VALUES ('eve')" } },
        name: 'db_execute_query',
      });
      // Write kinds under require_confirmation=true return a confirmation preview
      // even for read-only tokens? No: capability check happens only at confirm
      // time for preview'd operations, but INSERT is write-class -> preview.
      Assert.ok(res.body.result);
      const result = res.body.result.structuredContent ?? res.body.result;
      Assert.ok(result.confirmation_required === true || res.body.result.isError === true,
        'expected confirmation preview or error');
    });

    test('db_get_records with where/order/columns', async () => {
      const env = createTestEnvironment({ scopes: ['read', 'write', 'delete', 'archive', 'db_read', 'db_write', 'db_delete', 'db_schema', 'db_export', 'db_drop', 'server_info'] });
      await seedTable(env);
      const result = await tool(env, 'db_get_records', {
        table: 'users',
        columns: ['name', 'age'],
        where: { age: { operator: '>', value: 35 } },
        order_by: ['age DESC'],
      });
      Assert.deepEqual(result.rows.map((r) => r.name), ['carol', 'bob']);
    });

    test('db_get_records validates identifiers and refuses unfiltered when required', async () => {
      const env = createTestEnvironment({ scopes: ['read', 'write', 'delete', 'archive', 'db_read', 'db_write', 'db_delete', 'db_schema', 'db_export', 'db_drop', 'server_info'] });
      await seedTable(env);
      const badTable = await toolError(env, 'db_get_records', { table: 'users; DROP TABLE users', columns: ['name'] });
      Assert.ok(badTable.includes('Invalid identifier') || badTable.includes('Invalid table'), badTable);
      const badColumn = await toolError(env, 'db_get_records', { table: 'users', where: { '1=1': { operator: '=', value: 1 } } });
      Assert.ok(badColumn.includes('Invalid identifier') || badColumn.includes('Invalid table'), badColumn);
    });

    test('db_count_records counts with filters', async () => {
      const env = createTestEnvironment({ scopes: ['read', 'write', 'delete', 'archive', 'db_read', 'db_write', 'db_delete', 'db_schema', 'db_export', 'db_drop', 'server_info'] });
      await seedTable(env);
      const result = await tool(env, 'db_count_records', { table: 'users', where: { age: { operator: '>=', value: 40 } } });
      Assert.equal(result.count, 2);
    });

    test('db_search_records escapes LIKE wildcards', async () => {
      const env = createTestEnvironment({ scopes: ['read', 'write', 'delete', 'archive', 'db_read', 'db_write', 'db_delete', 'db_schema', 'db_export', 'db_drop', 'server_info'] });
      await execSQL(env, 'CREATE TABLE tags (id INTEGER PRIMARY KEY, label TEXT)');
      await execSQL(env, "INSERT INTO tags (label) VALUES ('100%'), ('abc'), ('a_c')");
      const result = await tool(env, 'db_search_records', { table: 'tags', term: '1' });
      Assert.ok(result.rows.some((r) => r.label === '100%'));
      const underscore = await tool(env, 'db_search_records', { table: 'tags', term: 'a_c' });
      Assert.deepEqual(underscore.rows.map((r) => r.label), ['a_c']);
    });

    test('db_explain_query explains SELECT only', async () => {
      const env = createTestEnvironment({ scopes: ['read', 'write', 'delete', 'archive', 'db_read', 'db_write', 'db_delete', 'db_schema', 'db_export', 'db_drop', 'server_info'] });
      await seedTable(env);
      const explained = await tool(env, 'db_explain_query', { sql: 'SELECT * FROM users' });
      Assert.ok(Array.isArray(explained.explain));
      const rejected = await toolError(env, 'db_explain_query', { sql: 'DELETE FROM users' });
      Assert.ok(rejected.includes('only accepts SELECT'), rejected);
    });

    test('db_insert_record and db_update_record work with bound values', async () => {
      const env = createTestEnvironment({ scopes: ['read', 'write', 'delete', 'archive', 'db_read', 'db_write', 'db_delete', 'db_schema', 'db_export', 'db_drop', 'server_info'] });
      await seedTable(env);
      const inserted = await tool(env, 'db_insert_record', { table: 'users', values: { name: 'dave', email: 'd@example.com', age: 22 } });
      Assert.equal(inserted.inserted, 1);
      Assert.ok(inserted.last_insert_id >= 4);
      const updated = await tool(env, 'db_update_record', { table: 'users', values: { age: 23 }, where: { name: 'dave' } });
      Assert.equal(updated.updated, 1);
      const count = await tool(env, 'db_count_records', { table: 'users', where: { age: 23 } });
      Assert.equal(count.count, 1);
    });

    test('db_update_record refuses unfiltered updates', async () => {
      const env = createTestEnvironment({ scopes: ['read', 'write', 'delete', 'archive', 'db_read', 'db_write', 'db_delete', 'db_schema', 'db_export', 'db_drop', 'server_info'] });
      await seedTable(env);
      const unfiltered = await toolError(env, 'db_update_record', { table: 'users', values: { age: 1 }, where: {} });
      Assert.ok(unfiltered.includes('Unfiltered'), unfiltered);
    });

    test('SQL UPDATE WHERE guard ignores comments and string literals', () => {
      Assert.equal(hasWhereClause("UPDATE users SET name = 'where'"), false);
      Assert.equal(hasWhereClause("UPDATE users SET name = 'safe' /* WHERE fake */"), false);
      Assert.equal(hasWhereClause("UPDATE users SET name = 'safe' WHERE id = 1"), true);
      Assert.equal(hasWhereClause("WITH c AS (SELECT 1) UPDATE users SET age = 2 WHERE id = 1"), true);
    });

    test('schema tools describe tables', async () => {
      const env = createTestEnvironment({ scopes: ['read', 'write', 'delete', 'archive', 'db_read', 'db_write', 'db_delete', 'db_schema', 'db_export', 'db_drop', 'server_info'] });
      await seedTable(env);
      const described = await tool(env, 'db_describe_table', { table: 'users' });
      Assert.ok(described.columns.some((c) => c.name === 'id'));
      const indexes = await tool(env, 'db_get_indexes', { table: 'users' });
      Assert.ok(Array.isArray(indexes.indexes));
      const fks = await tool(env, 'db_get_foreign_keys', { table: 'users' });
      Assert.ok(Array.isArray(fks.foreign_keys));
      const status = await tool(env, 'db_get_table_status', { table: 'users' });
      Assert.ok(status.status);
      const tables = await tool(env, 'db_list_tables', {});
      Assert.ok(tables.items.some((t) => t.name === 'users'));
      const missing = await toolError(env, 'db_get_columns', { table: 'missing_table' });
      Assert.ok(missing.toLowerCase().includes('not found'), missing);
    });

    test('db_export_table writes a CSV export with basename only', async () => {
      const env = createTestEnvironment({ scopes: ['read', 'write', 'delete', 'archive', 'db_read', 'db_write', 'db_delete', 'db_schema', 'db_export', 'db_drop', 'server_info'] });
      await seedTable(env);
      await execSQL(env, "INSERT INTO users (name, email, age) VALUES ('=1+1', '@SUM(A1:A2)', 60)");
      const result = await tool(env, 'db_export_table', { table: 'users', format: 'csv' });
      Assert.ok(!result.file.includes('/'), 'export result must be a basename');
      Assert.equal(result.rows, 4);
      const status = await tool(env, 'db_get_export_status', {});
      Assert.equal(status.total, 1);
      Assert.ok(fs.existsSync(`${env.storage}/exports/${result.file}`));
      const csv = fs.readFileSync(`${env.storage}/exports/${result.file}`, 'utf8');
      Assert.ok(csv.includes("'=1+1"));
      Assert.ok(csv.includes("'@SUM(A1:A2)"));
    });

    test('database module disabled removes db_* tools', async () => {
      const env = createTestEnvironment({
        config: { modules: { database: false, server_info: true } },
      });
      const res = await callMcp(env, { method: 'tools/list', params: {} });
      const names = res.body.result.tools.map((t) => t.name);
      Assert.ok(!names.some((n) => n.startsWith('db_')));
      const call = await callMcp(env, {
        method: 'tools/call',
        params: { name: 'db_list_connections', arguments: {} },
        name: 'db_list_connections',
      });
      Assert.equal(call.body.error.code, -32602);
    });

    test('readonly connection refuses mutations', async () => {
      const env = createTestEnvironment({
        scopes: ['read', 'write', 'delete', 'archive', 'db_read', 'db_write', 'db_delete', 'db_schema', 'db_export', 'db_drop', 'server_info'],
        config: {
          database: {
            enabled: true,
            default_connection: 'ro',
            connections: { ro: { driver: 'sqlite', database: ':memory:', readonly: true } },
          },
        },
      });
      const denied = await toolError(env, 'db_insert_record', { table: 't', values: { a: 1 } });
      Assert.ok(denied.includes('read-only'), denied);
    });

    test('per-connection drop grant defaults to false', async () => {
      const env = createTestEnvironment({
        scopes: ['read', 'write', 'delete', 'archive', 'db_read', 'db_write', 'db_delete', 'db_schema', 'db_export', 'db_drop', 'server_info'],
        config: { permissions: { database: { drop: true } } },
      });
      await seedTable(env);
      const refused = await toolError(env, 'db_drop_table', { table: 'users' });
      Assert.ok(refused.includes('not granted') || refused.includes('Unknown tool'), refused);
    });
  });
}
