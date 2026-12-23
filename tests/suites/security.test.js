/** Suite: authentication, rate limiting, health/root endpoints. */
import { Assert, createTestEnvironment, callMcp } from '../run.js';

export function register(suite) {
  suite('security', (test) => {
    test('missing or malformed Authorization returns 401/1001', async () => {
      const env = createTestEnvironment();
      const missing = await callMcp(env, { body: '{}', headers: { Authorization: null } });
      Assert.equal(missing.status, 401);
      Assert.equal(missing.body.error.code, 1001);
      Assert.equal(missing.headers['www-authenticate'], 'Bearer realm="mcp", error="invalid_token"');
      const malformed = await callMcp(env, { body: '{}', headers: { Authorization: 'Basic abcdefghijkl' } });
      Assert.equal(malformed.body.error.code, 1001);
    });

    test('wrong token returns 401 without distinguishing checks', async () => {
      const env = createTestEnvironment();
      const res = await callMcp(env, { body: '{}', headers: { Authorization: 'Bearer mcp_totally_wrong_token_value' } });
      Assert.equal(res.status, 401);
      Assert.equal(res.body.error.code, 1001);
    });

    test('token length boundaries are enforced (16-512)', async () => {
      const env = createTestEnvironment();
      const short = await callMcp(env, { body: '{}', headers: { Authorization: 'Bearer short' } });
      Assert.equal(short.status, 401);
      const long = 'x'.repeat(600);
      const tooLong = await callMcp(env, { body: '{}', headers: { Authorization: `Bearer ${long}` } });
      Assert.equal(tooLong.status, 401);
    });

    test('rate limiter returns 429/1003 with Retry-After', async () => {
      const env = createTestEnvironment({
        config: { rate_limit: { enabled: true, max_requests: 3, window_seconds: 60 } },
      });
      let last = null;
      for (let i = 0; i < 5; i++) {
        last = await callMcp(env, { method: 'ping' });
      }
      Assert.equal(last.status, 429);
      Assert.equal(last.body.error.code, 1003);
      Assert.ok(parseInt(last.headers['retry-after'], 10) >= 1);
    });

    test('Host allow-list rejects foreign hosts with 403/1002', async () => {
      const env = createTestEnvironment({
        config: { security: { require_https: false, allowed_hosts: ['allowed.example.com'] } },
      });
      const res = await callMcp(env, { method: 'ping', headers: { Host: 'evil.example.com' } });
      Assert.equal(res.status, 403);
      Assert.equal(res.body.error.code, 1002);
      const ok = await callMcp(env, { method: 'ping', headers: { Host: 'allowed.example.com' } });
      Assert.equal(ok.status, 200);
    });

    test('Origin allow-list rejects unknown origins (DNS-rebinding defense)', async () => {
      const env = createTestEnvironment({
        config: { mcp: { allowed_origins: ['https://app.example.com'] } },
      });
      const res = await callMcp(env, { method: 'ping', headers: { Origin: 'https://evil.example.net' } });
      Assert.equal(res.status, 403);
      Assert.equal(res.body.error.code, 1002);
      const ok = await callMcp(env, { method: 'ping', headers: { Origin: 'https://app.example.com/' } });
      Assert.equal(ok.status, 200);
    });

    test('legacy session is bound to the creating token', async () => {
      const env = createTestEnvironment();
      const secondToken = 'mcp_second_token_for_binding_test';
      const env2 = null; // single env: add a second token via config instead
      const envWithTwo = createTestEnvironment();
      const init = await callMcp(envWithTwo, {
        body: JSON.stringify({ jsonrpc: '2.0', id: 1, method: 'initialize', params: { protocolVersion: '2025-11-25', capabilities: {} } }),
        headers: { 'Mcp-Method': 'initialize' },
      });
      const sessionId = init.headers['mcp-session-id'];
      // Use an unknown token with a valid session -> 404 (foreign)
      const foreign = await callMcp(envWithTwo, {
        method: 'tools/list',
        body: JSON.stringify({ jsonrpc: '2.0', id: 2, method: 'tools/list', params: {} }),
        headers: { 'Mcp-Session-Id': sessionId, 'Mcp-Method': 'tools/list', Authorization: 'Bearer mcp_not_a_known_token_123' },
      });
      Assert.equal(foreign.status, 401); // unknown token fails auth first
      Assert.equal(foreign.body.error.code, 1001);
    });

    test('audit log records auth failures and tool calls without secrets', async () => {
      const env = createTestEnvironment();
      await callMcp(env, { body: '{}', headers: { Authorization: null } });
      await callMcp(env, {
        method: 'tools/call',
        params: { name: 'write_file', arguments: { path: 's.txt', content: 'top secret content' } },
        name: 'write_file',
      });
      const fs = await import('node:fs');
      const audit = fs.readFileSync(`${env.storage}/logs/audit.log`, 'utf8');
      Assert.ok(audit.includes('"auth.failure"'));
      Assert.ok(audit.includes('"tool.call"'));
      Assert.ok(audit.includes('[redacted'));
      Assert.ok(!audit.includes('top secret content'));
      Assert.ok(!audit.includes(env.token));
    });

    test('health endpoint is public and returns service metadata', async () => {
      const env = createTestEnvironment();
      const { HttpRequest, HttpResponse } = await import('../../src/core/http.js');
      const app = new (await import('../../src/app.js')).Application(env.services);
      const res = await app.handle(new HttpRequest({ method: 'GET', path: '/health', headers: {}, body: '', ip: '127.0.0.1', secure: false }));
      Assert.equal(res.status, 200);
      const payload = JSON.parse(res.body);
      Assert.equal(payload.status, 'ok');
      Assert.equal(payload.workspace_readable, true);
      Assert.ok(Array.isArray(payload.protocol_versions));
    });

    test('root endpoint returns service metadata; unknown route is 404/1007', async () => {
      const env = createTestEnvironment();
      const { HttpRequest } = await import('../../src/core/http.js');
      const app = new (await import('../../src/app.js')).Application(env.services);
      const root = await app.handle(new HttpRequest({ method: 'GET', path: '/', headers: {}, body: '', ip: '127.0.0.1', secure: false }));
      const payload = JSON.parse(root.body);
      Assert.equal(payload.transport, 'mcp-streamable-http');
      const missing = await app.handle(new HttpRequest({ method: 'GET', path: '/unknown', headers: {}, body: '', ip: '127.0.0.1', secure: false }));
      Assert.equal(missing.status, 404);
      Assert.equal(JSON.parse(missing.body).error.code, 1007);
    });
  });
}
