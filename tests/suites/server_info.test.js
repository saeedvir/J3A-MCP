/** Suite: server diagnostics tools (Node-adapted) + permission gating. */
import { Assert, createTestEnvironment, callMcp } from '../run.js';

async function tool(env, name, args = {}) {
  const res = await callMcp(env, {
    method: 'tools/call',
    params: { name, arguments: args },
    name,
  });
  Assert.ok(res.body.result, `${name} failed: ${JSON.stringify(res.body).slice(0, 300)}`);
  return res.body.result.structuredContent;
}

export function register(suite) {
  suite('server_info', (test) => {
    test('server_get_info reports OS/runtime with hostname gated', async () => {
      const env = createTestEnvironment({ scopes: ['read', 'write', 'delete', 'archive', 'db_read', 'db_write', 'db_delete', 'db_schema', 'db_export', 'db_drop', 'server_info'] });
      const info = await tool(env, 'server_get_info');
      Assert.ok(info.operating_system.family);
      Assert.ok(info.runtime.node_version);
      Assert.equal(info.hostname, null);
      Assert.ok(info.hostname_note.includes('hostname'));
      Assert.ok(info.server_time.endsWith('+00:00') || info.server_time.endsWith('Z'));
    });

    test('hostname shown when permission enabled', async () => {
      const env = createTestEnvironment({
        scopes: ['read', 'write', 'delete', 'archive', 'server_info'],
        config: { permissions: { read: true, write: true, delete: true, archive: true, server_info: { enabled: true, general: true, hostname: true } } },
      });
      const info = await tool(env, 'server_get_info');
      Assert.ok(info.hostname && info.hostname.length > 0);
    });

    test('disabled permission switch produces a tool error naming the switch', async () => {
      const env = createTestEnvironment({
        scopes: ['read', 'write', 'delete', 'archive', 'server_info'],
        config: { permissions: { read: true, write: true, delete: true, archive: true, server_info: { enabled: true, general: true, web_server_info: false } } },
      });
      const res = await callMcp(env, {
        method: 'tools/call',
        params: { name: 'server_get_web_server_info', arguments: {} },
        name: 'server_get_web_server_info',
      });
      Assert.equal(res.body.result.isError, true);
      Assert.ok(res.body.result.content[0].text.includes('permissions.server_info.web_server_info'));
    });

    test('web server identification degrades to unknown without SERVER_SOFTWARE', async () => {
      const env = createTestEnvironment({ scopes: ['read', 'write', 'delete', 'archive', 'db_read', 'db_write', 'db_delete', 'db_schema', 'db_export', 'db_drop', 'server_info'] });
      const info = await tool(env, 'server_get_web_server_info');
      Assert.equal(info.identification, 'unknown');
      Assert.equal(info.confidence, 'none');
    });

    test('server_get_node_info reports runtime capabilities', async () => {
      const env = createTestEnvironment({ scopes: ['read', 'write', 'delete', 'archive', 'db_read', 'db_write', 'db_delete', 'db_schema', 'db_export', 'db_drop', 'server_info'] });
      const info = await tool(env, 'server_get_node_info');
      Assert.ok(info.runtime.versions.node);
      Assert.ok(info.capabilities.zlib === true);
      Assert.ok(Array.isArray(info.module_status.available));
    });

    test('server_get_node_config returns directives and redacts env secrets', async () => {
      const env = createTestEnvironment({ scopes: ['read', 'write', 'delete', 'archive', 'db_read', 'db_write', 'db_delete', 'db_schema', 'db_export', 'db_drop', 'server_info'] });
      process.env.__P3A_TEST_DB_PASSWORD__ = 'super-secret-value';
      const config = await tool(env, 'server_get_node_config', { include_env_file: true });
      Assert.ok(config.node_config.directives.node_memory_limit_bytes);
      Assert.ok(config.env_file.line_count > 0);
      Assert.ok(config.env_file.content.includes('__P3A_TEST_DB_PASSWORD__ = [redacted]'));
      Assert.ok(!config.env_file.content.includes('super-secret-value'));
      delete process.env.__P3A_TEST_DB_PASSWORD__;
    });

    test('env file read requires the dedicated permission', async () => {
      const env = createTestEnvironment({
        scopes: ['read', 'write', 'delete', 'archive', 'server_info'],
        config: { permissions: { read: true, write: true, delete: true, archive: true, server_info: { enabled: true, node_config: true, env_file_read: false } } },
      });
      const res = await callMcp(env, {
        method: 'tools/call',
        params: { name: 'server_get_node_config', arguments: { include_env_file: true } },
        name: 'server_get_node_config',
      });
      Assert.equal(res.body.result.isError, true);
      Assert.ok(res.body.result.content[0].text.includes('env_file_read'));
    });

    test('server_check_capabilities reports no shell usage', async () => {
      const env = createTestEnvironment({ scopes: ['read', 'write', 'delete', 'archive', 'db_read', 'db_write', 'db_delete', 'db_schema', 'db_export', 'db_drop', 'server_info'] });
      const caps = await tool(env, 'server_check_capabilities');
      Assert.equal(caps.functions.shell_execution_used_by_server, false);
      Assert.ok(Array.isArray(caps.limitations));
    });

    test('server_get_database_info skips when module disabled', async () => {
      const env = createTestEnvironment({
        scopes: ['read', 'write', 'delete', 'archive', 'server_info'],
        config: { modules: { database: false, server_info: true } },
      });
      const info = await tool(env, 'server_get_database_info');
      Assert.equal(info.module_enabled, false);
      Assert.ok(info.databases.some((d) => d.status === 'skipped'));
    });

    test('server_info scope required: filesystem-only token cannot call', async () => {
      const env = createTestEnvironment({ scopes: ['read', 'write'] });
      const res = await callMcp(env, {
        method: 'tools/call',
        params: { name: 'server_get_info', arguments: {} },
        name: 'server_get_info',
      });
      Assert.equal(res.body.error.code, -32602);
    });
  });
}
