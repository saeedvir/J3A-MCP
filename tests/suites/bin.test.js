/** Suite: CLI commands (token:generate, password:hash, doctor, tools:list). */
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import process from 'node:process';
import crypto from 'node:crypto';
import { fileURLToPath } from 'node:url';
import { Assert, createTestEnvironment } from '../run.js';

const BIN = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..', '..', 'bin', 'assistant.js');

function runCli(args, { env = {} } = {}) {
  try {
    const stdout = execFileSync(process.execPath, [BIN, ...args], {
      encoding: 'utf8',
      timeout: 60000,
      env: { ...process.env, ...env },
      cwd: path.dirname(BIN) + '/..',
    });
    return { stdout, code: 0 };
  } catch (err) {
    return { stdout: err.stdout ?? '', stderr: err.stderr ?? '', code: err.status ?? 1 };
  }
}

export function register(suite) {
  suite('bin', (test) => {
    test('help prints usage', () => {
      const { stdout } = runCli(['help']);
      Assert.ok(stdout.includes('token:generate'));
      Assert.ok(stdout.includes('doctor'));
    });

    test('token:generate prints token once and hash-only config entry', () => {
      const { stdout } = runCli(['token:generate', '--id=cli-agent', '--scopes=read,write', '--json']);
      const parsed = JSON.parse(stdout);
      Assert.ok(parsed.token.startsWith('mcp_'));
      Assert.ok(parsed.token.length >= 40);
      Assert.equal(parsed.token_sha256, crypto.createHash('sha256').update(parsed.token).digest('hex'));
      Assert.ok(!('token' in parsed.config_entry));
      Assert.deepEqual(parsed.config_entry.scopes, ['read', 'write']);
    });

    test('password:hash produces a verifiable scrypt digest', async () => {
      const { stdout } = runCli(['password:hash', '--password=correct horse battery staple']);
      const digest = stdout.trim();
      Assert.ok(digest.startsWith('scrypt$'));
      const { verifyPassword } = await import('../../src/security.js');
      Assert.ok(verifyPassword('correct horse battery staple', digest));
      Assert.ok(!verifyPassword('wrong', digest));
    });

    test('doctor passes on a valid test config and fails on invalid', () => {
      const env = createTestEnvironment();
      const { stdout, code } = runCli(['doctor', `--config=${env.configPath}`]);
      Assert.equal(code, 0, stdout);
      Assert.ok(stdout.includes('doctor: PASSED'));
      // Invalid: missing workspace
      const broken = path.join(env.root, 'broken.json');
      const config = JSON.parse(fs.readFileSync(env.configPath, 'utf8'));
      config.workspace = { root: '/definitely-missing-dir-xyz' };
      fs.writeFileSync(broken, JSON.stringify(config));
      const bad = runCli(['doctor', `--config=${broken}`]);
      Assert.notEqual(bad.code, 0);
    });

    test('tools:list counts 67 tools with all scopes and 14 with read-only', () => {
      const allScopes = ['read', 'write', 'delete', 'archive', 'db_read', 'db_write', 'db_delete', 'db_schema', 'db_export', 'db_drop', 'server_info'];
      const env = createTestEnvironment({
        scopes: allScopes,
        config: { permissions: { database: { drop: true } } },
      });
      const all = runCli(['tools:list', `--config=${env.configPath}`, '--json']);
      const parsedAll = JSON.parse(all.stdout);
      Assert.equal(parsedAll.count, 67);
      // Read-only token config
      const roPath = path.join(env.root, 'ro.json');
      const config = JSON.parse(fs.readFileSync(env.configPath, 'utf8'));
      config.auth.tokens = [{ id: 'ro', token_sha256: 'a'.repeat(64), scopes: ['read'] }];
      fs.writeFileSync(roPath, JSON.stringify(config));
      const ro = runCli(['tools:list', `--config=${roPath}`, '--json']);
      Assert.equal(JSON.parse(ro.stdout).count, 14);
    });

    test('doctor warns while the default admin password is active', () => {
      const env = createTestEnvironment();
      const { stdout } = runCli(['doctor', `--config=${env.configPath}`]);
      Assert.ok(stdout.includes('admin.password'));
    });
  });
}
