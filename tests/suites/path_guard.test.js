/** Suite: PathGuard workspace isolation. */
import fs from 'node:fs';
import path from 'node:path';
import { Assert, createTestEnvironment } from '../run.js';

export function register(suite) {
  suite('path_guard', (test) => {
    test('relative paths resolve inside the workspace', () => {
      const env = createTestEnvironment();
      const resolved = env.services.guard.resolve('docs/readme.txt');
      Assert.equal(resolved.absolute, path.join(env.workspace, 'docs/readme.txt'));
      Assert.equal(resolved.relative, 'docs/readme.txt');
    });

    test('dot path resolves to the workspace root', () => {
      const env = createTestEnvironment();
      const resolved = env.services.guard.resolve('.');
      Assert.equal(resolved.absolute, env.workspace);
    });

    test('absolute paths are rejected', () => {
      const env = createTestEnvironment();
      Assert.throws(() => env.services.guard.resolve('/etc/passwd'), 'Absolute paths');
      Assert.throws(() => env.services.guard.resolve('C:\\Windows\\system32'), 'Backslashes');
      Assert.throws(() => env.services.guard.resolve('\\\\server\\share'), 'Backslashes');
    });

    test('traversal cannot escape the workspace', () => {
      const env = createTestEnvironment();
      Assert.throws(() => env.services.guard.resolve('../../etc/passwd'), 'traversal');
      Assert.throws(() => env.services.guard.resolve('docs/../../x'), 'traversal');
    });

    test('control characters and NUL are rejected', () => {
      const env = createTestEnvironment();
      Assert.throws(() => env.services.guard.resolve('a\x00b'), 'NUL');
      Assert.throws(() => env.services.guard.resolve('a\nb'), 'control characters');
    });

    test('windows device names are rejected', () => {
      const env = createTestEnvironment();
      Assert.throws(() => env.services.guard.resolve('CON'), 'device names');
      Assert.throws(() => env.services.guard.resolve('sub/NUL.txt'), 'device names');
    });

    test('symlink escape is refused', () => {
      const env = createTestEnvironment();
      const outside = path.join(env.root, 'outside');
      fs.mkdirSync(outside, { recursive: true });
      fs.writeFileSync(path.join(outside, 'secret.txt'), 'secret');
      fs.symlinkSync(outside, path.join(env.workspace, 'link'));
      Assert.throws(() => env.services.guard.resolve('link/secret.txt'), 'outside the workspace');
    });

    test('denied paths are refused for read and write', () => {
      const env = createTestEnvironment();
      env.writeFile('.env', 'SECRET=1');
      Assert.throws(() => env.services.guard.assertReadable('.env'), 'denied');
      Assert.throws(() => env.services.guard.assertWritable('keys/server.pem'), 'denied');
    });

    test('protected server paths inside the workspace are refused', () => {
      const env = createTestEnvironment();
      // Put the log directory inside the workspace.
      const env2 = createTestEnvironment({
        config: { logging: { enabled: true, level: 'info', directory: 'workspace-logs' } },
      });
      Assert.throws(() => env2.services.guard.assertWritable('workspace-logs/app.log'), 'protected');
    });
  });
}
