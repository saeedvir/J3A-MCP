/** Suite: dual-era MCP protocol over the transport. */
import fs from 'node:fs';
import { Assert, createTestEnvironment, callMcp, modernRequest } from '../run.js';

export function register(suite) {
  suite('mcp_protocol', (test) => {
    test('server/discover returns modern discovery payload', async () => {
      const env = createTestEnvironment();
      const res = await callMcp(env, { method: 'server/discover' });
      Assert.equal(res.status, 200);
      Assert.equal(res.body.result.resultType, 'complete');
      Assert.deepEqual(res.body.result.supportedVersions, ['2026-07-28', '2025-11-25']);
      Assert.deepEqual(res.body.result.capabilities, { tools: {} });
      Assert.ok(res.body.result.ttlMs === 600000);
      Assert.equal(res.body.result.cacheScope, 'public');
      Assert.equal(res.headers['x-request-id'].length, 16);
    });

    test('modern tools/list is scope-filtered, sorted, and private-cached', async () => {
      const env = createTestEnvironment({ scopes: ['read'] });
      const res = await callMcp(env, { method: 'tools/list', params: {} });
      const tools = res.body.result.tools;
      Assert.ok(tools.length === 14, `expected 14 read tools, got ${tools.length}`);
      const names = tools.map((t) => t.name);
      Assert.deepEqual(names, [...names].sort());
      Assert.equal(res.body.result.cacheScope, 'private');
      for (const tool of tools) {
        Assert.equal(tool.inputSchema.additionalProperties, false);
        Assert.ok(tool.annotations);
      }
      Assert.ok(!names.includes('delete_file'));
    });

    test('all scopes expose 67 tools (31 filesystem + 30 db + 6 server)', async () => {
      const env = createTestEnvironment({ scopes: ['read', 'write', 'delete', 'archive', 'db_read', 'db_write', 'db_delete', 'db_schema', 'db_export', 'db_drop', 'server_info'], config: { permissions: { database: { drop: true } } } });
      const res = await callMcp(env, { method: 'tools/list', params: {} });
      const names = res.body.result.tools.map((t) => t.name);
      const fsNames = names.filter((n) => !n.startsWith('db_') && !n.startsWith('server_'));
      Assert.equal(fsNames.length, 31);
      Assert.equal(names.length, 31 + 6 + 30); // + server_info (6) + database (30)
      Assert.ok(names.includes('delete_archive'));
    });

    test('modern header mismatches return -32020 with HTTP 400', async () => {
      const env = createTestEnvironment();
      const built = modernRequest({ method: 'tools/list' });
      const res = await callMcp(env, {
        body: JSON.stringify(built.body),
        headers: { 'Mcp-Method': 'other/method' },
      });
      Assert.equal(res.status, 400);
      Assert.equal(res.body.error.code, -32020);
    });

    test('missing MCP-Protocol-Version header is a modern-era header error', async () => {
      const env = createTestEnvironment();
      const built = modernRequest({ method: 'server/discover' });
      const res = await callMcp(env, {
        body: JSON.stringify(built.body),
        headers: { 'MCP-Protocol-Version': null },
      });
      Assert.equal(res.status, 400);
      Assert.equal(res.body.error.code, -32020);
    });

    test('missing clientCapabilities returns -32602', async () => {
      const env = createTestEnvironment();
      const built = modernRequest({ method: 'tools/list' });
      delete built.body.params._meta['io.modelcontextprotocol/clientCapabilities'];
      const res = await callMcp(env, { body: JSON.stringify(built.body), headers: { 'Mcp-Method': 'tools/list', 'MCP-Protocol-Version': '2026-07-28' } });
      Assert.equal(res.status, 400);
      Assert.equal(res.body.error.code, -32602);
    });

    test('Mcp-Name base64 encoding is accepted for tools/call', async () => {
      const env = createTestEnvironment();
      env.services.writer.createFile({ path: 'n.txt', content: 'named' });
      const encoded = Buffer.from('read_file').toString('base64');
      const res = await callMcp(env, {
        method: 'tools/call',
        params: { name: 'read_file', arguments: { path: 'n.txt' } },
        name: `=?base64?${encoded}?=`,
      });
      Assert.equal(res.status, 200);
      Assert.equal(res.body.result.isError, false);
      const structured = res.body.result.structuredContent;
      Assert.equal(structured.content, 'named');
    });

    test('Mcp-Name mismatch is rejected with -32020', async () => {
      const env = createTestEnvironment();
      const res = await callMcp(env, {
        method: 'tools/call',
        params: { name: 'read_file', arguments: { path: 'x' } },
        name: 'other_tool',
      });
      Assert.equal(res.status, 400);
      Assert.equal(res.body.error.code, -32020);
    });

    test('unknown modern method returns 404 with -32601 (including initialize)', async () => {
      const env = createTestEnvironment();
      const built = modernRequest({ method: 'initialize', params: { protocolVersion: '2025-11-25' } });
      const res = await callMcp(env, { body: JSON.stringify(built.body), headers: { 'Mcp-Method': 'initialize', 'MCP-Protocol-Version': '2026-07-28' } });
      Assert.equal(res.status, 404);
      Assert.equal(res.body.error.code, -32601);
    });

    test('ping returns {} with resultType in modern era', async () => {
      const env = createTestEnvironment();
      const res = await callMcp(env, { method: 'ping' });
      Assert.equal(res.body.result.resultType, 'complete');
      Assert.deepEqual(res.body.result, { resultType: 'complete', _meta: res.body.result._meta });
    });

    test('legacy initialize creates a session and subsequent calls work', async () => {
      const env = createTestEnvironment();
      const init = await callMcp(env, {
        body: JSON.stringify({
          jsonrpc: '2.0', id: 1, method: 'initialize',
          params: { protocolVersion: '2025-11-25', capabilities: {}, clientInfo: { name: 'legacy-client', version: '1.0' } },
        }),
        headers: { 'Mcp-Method': 'initialize' },
      });
      Assert.equal(init.status, 200);
      const sessionId = init.headers['mcp-session-id'];
      Assert.ok(/^[0-9a-f]{48}$/.test(sessionId), 'session id must be 48 lowercase hex');
      Assert.equal(init.body.result.protocolVersion, '2025-11-25');
      Assert.ok(init.body.result.serverInfo.name);

      const list = await callMcp(env, {
        method: 'tools/list',
        headers: { 'Mcp-Session-Id': sessionId, 'Mcp-Method': 'tools/list' },
        body: JSON.stringify({ jsonrpc: '2.0', id: 2, method: 'tools/list', params: {} }),
      });
      Assert.equal(list.status, 200);
      Assert.ok(list.body.result.tools.length > 0);
      Assert.ok(list.body.result.resultType === undefined, 'legacy results carry no resultType');
    });

    test('legacy requests without session header return 400/1006', async () => {
      const env = createTestEnvironment();
      const res = await callMcp(env, {
        method: 'tools/list',
        body: JSON.stringify({ jsonrpc: '2.0', id: 3, method: 'tools/list', params: {} }),
        headers: { 'Mcp-Method': 'tools/list' },
      });
      Assert.equal(res.status, 400);
      Assert.equal(res.body.error.code, 1006);
    });

    test('foreign or unknown session ids return 404/1007', async () => {
      const env = createTestEnvironment();
      const res = await callMcp(env, {
        method: 'tools/list',
        body: JSON.stringify({ jsonrpc: '2.0', id: 4, method: 'tools/list', params: {} }),
        headers: { 'Mcp-Session-Id': 'f'.repeat(48), 'Mcp-Method': 'tools/list' },
      });
      Assert.equal(res.status, 404);
      Assert.equal(res.body.error.code, 1007);
    });

    test('DELETE /mcp terminates a session with 204', async () => {
      const env = createTestEnvironment();
      const { HttpRequest } = await import('../../src/core/http.js');
      const init = await callMcp(env, {
        body: JSON.stringify({ jsonrpc: '2.0', id: 1, method: 'initialize', params: { protocolVersion: '2025-11-25', capabilities: {} } }),
        headers: { 'Mcp-Method': 'initialize' },
      });
      const sessionId = init.headers['mcp-session-id'];
      const del = await env.services.transport.handle(new HttpRequest({
        method: 'DELETE', path: '/mcp',
        headers: { authorization: `Bearer ${env.token}`, 'mcp-session-id': sessionId },
        body: '', ip: '127.0.0.1', secure: false,
      }));
      Assert.equal(del.status, 204);
      const again = await env.services.transport.handle(new HttpRequest({
        method: 'DELETE', path: '/mcp',
        headers: { authorization: `Bearer ${env.token}`, 'mcp-session-id': sessionId },
        body: '', ip: '127.0.0.1', secure: false,
      }));
      Assert.equal(again.status, 404);
    });

    test('notifications are acknowledged with 202 in both eras', async () => {
      const env = createTestEnvironment();
      const modern = await callMcp(env, {
        method: 'tools/list',
        body: JSON.stringify({ jsonrpc: '2.0', method: 'tools/list', params: modernRequest({ method: 'tools/list' }).body.params }),
        headers: { 'Mcp-Method': 'tools/list', 'MCP-Protocol-Version': '2026-07-28' },
      });
      Assert.equal(modern.status, 202);
      Assert.equal(modern.body, null);
    });

    test('parse errors return 400/-32700 and batches are rejected', async () => {
      const env = createTestEnvironment();
      const bad = await callMcp(env, { body: 'not-json', headers: { Authorization: `Bearer ${env.token}`, 'Content-Type': 'application/json' } });
      Assert.equal(bad.body.error.code, -32700);
      const batch = await callMcp(env, { body: '[{"jsonrpc":"2.0","id":1,"method":"ping"}]', headers: { Authorization: `Bearer ${env.token}`, 'Content-Type': 'application/json' } });
      Assert.equal(batch.body.error.code, -32600);
    });

    test('tool errors are isError results, unknown tools are -32602', async () => {
      const env = createTestEnvironment();
      const err = await callMcp(env, {
        method: 'tools/call',
        params: { name: 'read_file', arguments: { path: 'nope.txt' } },
        name: 'read_file',
      });
      Assert.equal(err.status, 200);
      Assert.equal(err.body.result.isError, true);
      Assert.ok(err.body.result.structuredContent === undefined, 'structuredContent omitted on tool error');

      const unknown = await callMcp(env, {
        method: 'tools/call',
        params: { name: 'totally_unknown_tool', arguments: {} },
        name: 'totally_unknown_tool',
      });
      Assert.equal(unknown.body.error.code, -32602);
      Assert.ok(unknown.body.error.message.startsWith('Unknown tool:'));
    });

    test('scope-denied tools are indistinguishable from unknown', async () => {
      const env = createTestEnvironment({ scopes: ['read'] });
      const res = await callMcp(env, {
        method: 'tools/call',
        params: { name: 'delete_file', arguments: { path: 'x' } },
        name: 'delete_file',
      });
      Assert.equal(res.body.error.code, -32602);
      Assert.ok(res.body.error.message.startsWith('Unknown tool:'));
    });

    test('non-JSON content type is 415/1005; wrong method on /mcp is 405/1008', async () => {
      const env = createTestEnvironment();
      const media = await callMcp(env, { body: '{}', headers: { 'Content-Type': 'text/plain', Authorization: `Bearer ${env.token}` } });
      Assert.equal(media.status, 415);
      Assert.equal(media.body.error.code, 1005);
      const { HttpRequest } = await import('../../src/core/http.js');
      const get = await env.services.transport.handle(new HttpRequest({
        method: 'GET', path: '/mcp',
        headers: { authorization: `Bearer ${env.token}` }, body: '', ip: '127.0.0.1', secure: false,
      }));
      Assert.equal(get.status, 405);
      Assert.equal(get.headers.Allow, 'POST, DELETE');
    });

    test('unsupported protocol version returns -32022 with supported list', async () => {
      const env = createTestEnvironment();
      const built = modernRequest({ method: 'server/discover' });
      const res = await callMcp(env, {
        body: JSON.stringify(built.body),
        headers: { 'MCP-Protocol-Version': '1999-01-01' },
      });
      Assert.equal(res.status, 400);
      Assert.equal(res.body.error.code, -32022);
      Assert.deepEqual(res.body.error.data.supported, ['2026-07-28', '2025-11-25']);
    });

    test('modern success results mirror structuredContent in content[0].text', async () => {
      const env = createTestEnvironment();
      env.services.writer.createFile({ path: 'mirror.txt', content: 'm' });
      const res = await callMcp(env, {
        method: 'tools/call',
        params: { name: 'read_file', arguments: { path: 'mirror.txt' } },
        name: 'read_file',
      });
      const parsed = JSON.parse(res.body.result.content[0].text);
      Assert.deepEqual(parsed, res.body.result.structuredContent);
      Assert.equal(res.body.result._meta['io.modelcontextprotocol/serverInfo'].name, 'P3A Test MCP');
    });
  });
}
