/** Suite: two-phase confirmation workflow for destructive database operations. */
import fs from 'node:fs';
import { Assert, createTestEnvironment, callMcp } from '../run.js';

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

async function seed(env) {
  await execSQL(env, 'CREATE TABLE IF NOT EXISTS items (id INTEGER PRIMARY KEY, label TEXT)');
  for (let i = 1; i <= 5; i++) {
    await execSQL(env, `INSERT INTO items (label) VALUES ('item-${i}')`);
  }
}

async function tool(env, name, args) {
  const res = await callMcp(env, {
    method: 'tools/call',
    params: { name, arguments: args },
    name,
  });
  Assert.ok(res.body.result, `${name}: ${JSON.stringify(res.body).slice(0, 300)}`);
  Assert.ok(res.body.result.isError !== true, `${name} returned error: ${res.body.result.content?.[0]?.text ?? ''}`);
  return res.body.result.structuredContent ?? res.body.result;
}

async function toolError(env, name, args) {
  const res = await callMcp(env, {
    method: 'tools/call',
    params: { name, arguments: args },
    name,
  });
  if (res.body.error) return res.body.error.message;
  Assert.ok(res.body.result.isError === true, `expected tool error from ${name}`);
  return res.body.result.content[0].text;
}

export function register(suite) {
  suite('db_confirmation', (test) => {
    test('delete returns a preview, confirmation executes, replay fails', async () => {
      const env = createTestEnvironment({ scopes: ['read', 'write', 'delete', 'archive', 'db_read', 'db_write', 'db_delete', 'db_schema', 'db_export', 'db_drop', 'server_info'] });
      await seed(env);
      const preview = await tool(env, 'db_delete_record', { table: 'items', where: { id: { operator: '<=', value: 2 } } });
      Assert.equal(preview.confirmation_required, true);
      Assert.ok(/^[0-9a-f]{32}$/.test(preview.operation_id));
      Assert.ok(preview.challenge.length >= 32);
      Assert.ok(preview.preview.affected_estimate === 2);
      const confirmed = await tool(env, 'db_confirm_operation', {
        operation_id: preview.operation_id, challenge: preview.challenge,
      });
      Assert.equal(confirmed.executed, true);
      Assert.equal(confirmed.affected, 2);
      // Replay: record burned.
      const replay = await toolError(env, 'db_confirm_operation', { operation_id: preview.operation_id, challenge: preview.challenge });
      Assert.ok(replay.includes('Unknown or already executed'), replay);
      const count = await tool(env, 'db_count_records', { table: 'items' });
      Assert.equal(count.count, 3);
    });

    test('wrong challenge burns the record', async () => {
      const env = createTestEnvironment({ scopes: ['read', 'write', 'delete', 'archive', 'db_read', 'db_write', 'db_delete', 'db_schema', 'db_export', 'db_drop', 'server_info'] });
      await seed(env);
      const preview = await tool(env, 'db_delete_record', { table: 'items', where: { label: 'item-3' } });
      const wrong = await toolError(env, 'db_confirm_operation', { operation_id: preview.operation_id, challenge: 'f'.repeat(48) });
      Assert.ok(wrong.includes('Unknown or already executed'), wrong);
      // Record was burned; even the correct challenge fails now.
      const burned = await toolError(env, 'db_confirm_operation', { operation_id: preview.operation_id, challenge: preview.challenge });
      Assert.ok(burned.includes('Unknown or already executed'), burned);
    });

    test('db_cancel_operation cancels a pending record', async () => {
      const env = createTestEnvironment({ scopes: ['read', 'write', 'delete', 'archive', 'db_read', 'db_write', 'db_delete', 'db_schema', 'db_export', 'db_drop', 'server_info'] });
      await seed(env);
      const preview = await tool(env, 'db_truncate_table', { table: 'items' });
      const cancelled = await tool(env, 'db_cancel_operation', { operation_id: preview.operation_id });
      Assert.equal(cancelled.cancelled, true);
      const afterCancel = await toolError(env, 'db_confirm_operation', { operation_id: preview.operation_id, challenge: preview.challenge });
      Assert.ok(afterCancel.includes('Unknown or already executed'), afterCancel);
      const again = await tool(env, 'db_cancel_operation', { operation_id: preview.operation_id });
      Assert.equal(again.cancelled, false);
    });

    test('truncate prepares DELETE FROM on sqlite', async () => {
      const env = createTestEnvironment({ scopes: ['read', 'write', 'delete', 'archive', 'db_read', 'db_write', 'db_delete', 'db_schema', 'db_export', 'db_drop', 'server_info'] });
      await seed(env);
      const preview = await tool(env, 'db_truncate_table', { table: 'items' });
      Assert.equal(preview.preview.operation, 'TRUNCATE');
      Assert.ok(preview.preview.sql.startsWith('DELETE FROM'));
      Assert.equal(preview.preview.affected_estimate, 5);
    });

    test('confirmation is token-bound (foreign token cannot confirm)', async () => {
      const envA = createTestEnvironment({ scopes: ['read', 'write', 'delete', 'archive', 'db_read', 'db_write', 'db_delete', 'db_schema', 'db_export', 'db_drop', 'server_info'] });
      await seed(envA);
      const preview = await tool(envA, 'db_delete_record', { table: 'items', where: { label: 'item-1' } });
      // Same directory config but a different token identity:
      const envB = createTestEnvironment({ scopes: ['read', 'write', 'delete', 'archive', 'db_read', 'db_write', 'db_delete', 'db_schema', 'db_export', 'db_drop', 'server_info'] });
      const foreign = await toolError(envB, 'db_confirm_operation', { operation_id: preview.operation_id, challenge: preview.challenge });
      Assert.ok(foreign.includes('Unknown or already executed'), foreign);
      // envA's record is NOT burned by envB's attempt because envB looks in its own cache dir.
      const confirmed = await tool(envA, 'db_confirm_operation', { operation_id: preview.operation_id, challenge: preview.challenge });
      Assert.equal(confirmed.executed, true);
    });

    test('destructive SQL always returns a preview even for db_read tokens', async () => {
      const env = createTestEnvironment({ scopes: ['db_read'] });
      const { driver } = await env.services.dbManager.getConnection('testdb');
      await driver.execute('CREATE TABLE items (id INTEGER PRIMARY KEY, label TEXT)', []);
      for (let i = 1; i <= 5; i++) await driver.execute(`INSERT INTO items (label) VALUES ('item-${i}')`, []);
      const res = await callMcp(env, {
        method: 'tools/call',
        params: { name: 'db_execute_query', arguments: { sql: 'DELETE FROM items' } },
        name: 'db_execute_query',
      });
      Assert.ok(res.body.result);
      const result = res.body.result.structuredContent;
      Assert.equal(result.confirmation_required, true);
      Assert.equal(result.preview.operation, 'DELETE');
      // Confirming fails: the db_read token lacks db_delete capability.
      const refused = await toolError(env, 'db_confirm_operation', { operation_id: result.operation_id, challenge: result.challenge });
      Assert.ok(refused.includes('Missing database capability') || refused.includes('capability'), refused);
    });

    test('drop_if_exists create_table requires confirmation', async () => {
      const env = createTestEnvironment({ scopes: ['read', 'write', 'delete', 'archive', 'db_read', 'db_write', 'db_delete', 'db_schema', 'db_export', 'db_drop', 'server_info'] });
      await seed(env);
      const preview = await tool(env, 'db_create_table', {
        table: 'items',
        columns: [{ name: 'id', type: 'integer', primary_key: true }],
        drop_if_exists: true,
      });
      Assert.equal(preview.confirmation_required, true);
      Assert.ok(preview.preview.sql.includes('DROP TABLE IF EXISTS'));
      const confirmed = await tool(env, 'db_confirm_operation', {
        operation_id: preview.operation_id, challenge: preview.challenge,
      });
      Assert.equal(confirmed.executed, true);
    });

    test('alter_table drop_columns requires confirmation', async () => {
      const env = createTestEnvironment({ scopes: ['read', 'write', 'delete', 'archive', 'db_read', 'db_write', 'db_delete', 'db_schema', 'db_export', 'db_drop', 'server_info'] });
      await seed(env);
      const preview = await tool(env, 'db_alter_table', { table: 'items', drop_columns: ['label'] });
      Assert.equal(preview.confirmation_required, true);
      Assert.ok(preview.preview.sql.includes('DROP COLUMN'));
    });

    test('confirmation records live outside the workspace', async () => {
      const env = createTestEnvironment({ scopes: ['read', 'write', 'delete', 'archive', 'db_read', 'db_write', 'db_delete', 'db_schema', 'db_export', 'db_drop', 'server_info'] });
      await seed(env);
      const preview = await tool(env, 'db_truncate_table', { table: 'items' });
      const dir = `${env.storage}/cache/dbconfirmations`;
      Assert.ok(fs.existsSync(dir));
      const files = fs.readdirSync(dir);
      Assert.ok(files.some((f) => f.endsWith('.json')));
      // Filesystem tools cannot read it (outside workspace).
      const refusedRead = await toolError(env, 'read_file', { path: '../storage/cache/dbconfirmations/x' });
      Assert.ok(refusedRead.includes('traversal'), refusedRead);
    });
  });
}
