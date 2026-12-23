/** Suite: configuration loading and validation. */
import { Assert, createTestEnvironment } from '../run.js';

export function register(suite) {
  suite('config', (test) => {
    test('valid minimal config loads with defaults', () => {
      const env = createTestEnvironment();
      Assert.equal(env.config.get('mcp.endpoint'), '/mcp');
      Assert.equal(env.config.get('app.name'), 'P3A Test MCP');
      Assert.ok(env.config.get('workspace.rootResolved'));
    });

    test('workspace.root is required and must exist', async () => {
      await Assert.throws(() => createTestEnvironment({
        config: { workspace: { root: '/nonexistent-path-for-tests-12345' } },
      }), 'must be an existing directory');
    });

    test('plaintext token key is rejected', () => {
      Assert.throws(() => createTestEnvironment({
        config: { auth: { tokens: [{ id: 'x', token: 'plaintext', token_sha256: 'a'.repeat(64), scopes: ['read'] }] } },
      }), 'forbidden');
    });

    test('invalid sha256 format is rejected', () => {
      Assert.throws(() => createTestEnvironment({
        config: { auth: { tokens: [{ id: 'x', token_sha256: 'NOTHEX', scopes: ['read'] }] } },
      }), '64 lowercase hex');
    });

    test('permissions.read cannot be false', () => {
      Assert.throws(() => createTestEnvironment({
        config: { permissions: { read: false } },
      }), 'permissions.read must be true');
    });

    test('mcp endpoint cannot be /config-mcp', () => {
      Assert.throws(() => createTestEnvironment({
        config: { mcp: { endpoint: '/config-mcp' } },
      }), 'reserved');
    });

    test('denied path patterns are applied', () => {
      const env = createTestEnvironment();
      Assert.ok(env.services.guard.isDeniedPath('.env'));
      Assert.ok(env.services.guard.isDeniedPath('sub/.env.local'));
      Assert.ok(env.services.guard.isDeniedPath('server.key'));
      Assert.ok(!env.services.guard.isDeniedPath('normal.txt'));
    });

    test('environment interpolation resolves ${ENV:NAME}', () => {
      process.env.__P3A_TEST_WORKSPACE__ = undefined;
      Assert.throws(() => createTestEnvironment({
        config: { workspace: { root: '${ENV:P3A_MISSING_ENV_VAR_42}' } },
      }), 'P3A_MISSING_ENV_VAR_42');
    });

    test('safeSummary never exposes hashes', () => {
      const env = createTestEnvironment();
      const summary = JSON.stringify(env.config.safeSummary());
      Assert.ok(!summary.includes(env.tokenHash));
      Assert.ok(!summary.includes(env.token));
    });

    test('archive limits validate consistency', () => {
      Assert.throws(() => createTestEnvironment({
        config: { archive: { max_extract_file_bytes: 999999999999, max_extract_bytes: 1024 } },
      }), 'max_extract_file_bytes must not exceed');
    });

    test('default_connection must exist in connections', () => {
      Assert.throws(() => createTestEnvironment({
        config: { database: { enabled: true, default_connection: 'missing', connections: { a: { driver: 'sqlite', database: ':memory:' } } } },
      }), 'does not exist');
    });

    test('duplicate protocol versions rejected', () => {
      Assert.throws(() => createTestEnvironment({
        config: { mcp: { supported_versions: ['2026-07-28', '2025-11-25', '2025-11-25'] } },
      }), 'duplicate');
    });
  });
}
