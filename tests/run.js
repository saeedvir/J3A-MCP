/**
 * Test harness + suites for P3A - Node AI Assistant MCP.
 * Usage: node tests/run.js [substring-filter]
 * Tests run in isolated temp directories (tests/.tmp/tests) with their own
 * workspace, storage and configuration; everything is removed at the end
 * unless TEST_KEEP=1 is set.
 */
import fs from 'node:fs';
import path from 'node:path';
import crypto from 'node:crypto';
import process from 'node:process';
import { fileURLToPath } from 'node:url';

import { loadConfig } from '../src/config.js';
import { bootstrap } from '../src/app.js';

import { register as registerConfigSuite } from './suites/config.test.js';
import { register as registerPathGuardSuite } from './suites/path_guard.test.js';
import { register as registerFilesystemSuite } from './suites/filesystem.test.js';
import { register as registerZipSuite } from './suites/zip.test.js';
import { register as registerMcpProtocolSuite } from './suites/mcp_protocol.test.js';
import { register as registerSecuritySuite } from './suites/security.test.js';
import { register as registerDatabaseSuite } from './suites/database.test.js';
import { register as registerDbConfirmationSuite } from './suites/db_confirmation.test.js';
import { register as registerServerInfoSuite } from './suites/server_info.test.js';
import { register as registerBinSuite } from './suites/bin.test.js';

const projectRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const TMP_ROOT = path.join(projectRoot, 'tests', '.tmp', 'tests');

/* --------------------------------- Assert --------------------------------- */

export const Assert = {
  ok(value, message = 'expected truthy value') {
    if (!value) throw new Error(message);
  },
  equal(actual, expected, message = null) {
    if (actual !== expected) {
      throw new Error(message ?? `expected ${JSON.stringify(expected)}, got ${JSON.stringify(actual)}`);
    }
  },
  deepEqual(actual, expected, message = null) {
    const a = JSON.stringify(actual);
    const b = JSON.stringify(expected);
    if (a !== b) throw new Error(message ?? `expected ${b}, got ${a}`);
  },
  notEqual(actual, expected, message = null) {
    if (actual === expected) {
      throw new Error(message ?? `expected values to differ, both are ${JSON.stringify(actual)}`);
    }
  },
  includes(haystack, needle, message = null) {
    if (!String(haystack).includes(needle)) {
      throw new Error(message ?? `expected to include "${needle}", got "${String(haystack).slice(0, 300)}"`);
    }
  },
  async throws(fn, match = null, message = null) {
    try {
      await fn();
    } catch (err) {
      if (match !== null && !String(err.message).includes(match)) {
        throw new Error(message ?? `expected error containing "${match}", got "${err.message}"`);
      }
      return err;
    }
    throw new Error(message ?? 'expected an error but none was thrown');
  },
};

/* ----------------------------- Test environment ---------------------------- */

function sha256(value) {
  return crypto.createHash('sha256').update(value).digest('hex');
}

let envCounter = 0;

export function createTestEnvironment({ config: configOverrides = {}, scopes = ['read', 'write', 'delete', 'archive'] } = {}) {
  const id = `${process.pid}-${++envCounter}`;
  const root = path.join(TMP_ROOT, id);
  const workspace = path.join(root, 'workspace');
  const storage = path.join(root, 'storage');
  fs.mkdirSync(workspace, { recursive: true });
  fs.mkdirSync(path.join(storage, 'cache'), { recursive: true });
  fs.mkdirSync(path.join(storage, 'logs'), { recursive: true });
  fs.mkdirSync(path.join(storage, 'exports'), { recursive: true });

  const token = `mcp_test_${sha256(id).slice(0, 40)}`;
  const config = {
    app: { name: 'P3A Test MCP', version: '1.0.0', environment: 'test', timezone: 'UTC' },
    mcp: { legacy_sessions: true, session_ttl_seconds: 3600, supported_versions: ['2026-07-28', '2025-11-25'] },
    auth: { tokens: [{ id: 'test-agent', token_sha256: sha256(token), scopes }] },
    admin: { password_hash: '' },
    modules: { database: true, server_info: true },
    permissions: {
      read: true, write: true, delete: true, archive: true,
      database: { enabled: true, readonly: false, read: true, write: true, delete: true, schema: true, drop: false, export: true, require_confirmation_for_destructive: true },
      server_info: { enabled: true, general: true, web_server_info: true, node_info: true, node_config: true, env_file_read: true, database_info: true, hostname: false },
    },
    workspace: { root: workspace },
    storage: { cache_directory: path.join(storage, 'cache') },
    logging: { enabled: true, level: 'debug', directory: path.join(storage, 'logs') },
    security: { require_https: false },
    database: {
      enabled: true,
      default_connection: 'testdb',
      secret: 'test-secret-for-hmac',
      export_directory: path.join(storage, 'exports'),
      connections: {
        testdb: { driver: 'sqlite', database: ':memory:', enabled: true },
      },
    },
    ...configOverrides,
  };
  const configPath = path.join(root, '.assistant-config');
  fs.writeFileSync(configPath, JSON.stringify(config));

  const loaded = loadConfig(configPath, projectRoot);
  const services = bootstrap(loaded);

  return {
    root,
    workspace,
    storage,
    configPath,
    token,
    tokenHash: sha256(token),
    services,
    config: loaded,
    workspacePath: (relative) => path.join(workspace, relative),
    writeFile: (relative, content) => {
      const absolute = path.join(workspace, relative);
      fs.mkdirSync(path.dirname(absolute), { recursive: true });
      fs.writeFileSync(absolute, content);
      return absolute;
    },
  };
}

/** Build a modern-era MCP request. */
export function modernRequest({ method, params = {}, id = 1, name = null }) {
  const body = {
    jsonrpc: '2.0',
    id,
    method,
    params: {
      ...params,
      _meta: {
        'io.modelcontextprotocol/protocolVersion': '2026-07-28',
        'io.modelcontextprotocol/clientCapabilities': {},
        'io.modelcontextprotocol/clientInfo': { name: 'test', version: '1.0' },
        ...(params._meta ?? {}),
      },
    },
  };
  const headers = {
    'Content-Type': 'application/json',
    Authorization: 'Bearer __TOKEN__',
    'MCP-Protocol-Version': '2026-07-28',
    'Mcp-Method': method,
  };
  if (name !== null) headers['Mcp-Name'] = name;
  return { body, headers };
}

/** Invoke the transport directly (no socket needed) via the Application. */
export async function callMcp(env, { method, params = {}, id = 1, name = null, headers = {}, body: rawBody = null } = {}) {
  const { HttpRequest } = await import('../src/core/http.js');
  let body;
  let defaults;
  if (rawBody === null) {
    const built = modernRequest({ method, params, id, name });
    body = JSON.stringify(built.body);
    defaults = built.headers;
  } else {
    body = rawBody;
    defaults = {
      'Content-Type': 'application/json',
      Authorization: 'Bearer __TOKEN__',
      ...(method ? { 'Mcp-Method': method } : {}),
    };
  }
  const allHeaders = { ...defaults, ...headers };
  for (const key of Object.keys(allHeaders)) {
    const value = allHeaders[key];
    if (typeof value === 'string' && (value === '__TOKEN__' || value.startsWith('Bearer __TOKEN__'))) {
      allHeaders[key] = value === '__TOKEN__' ? `Bearer ${env.token}` : `Bearer ${env.token}`;
    }
  }
  const request = new HttpRequest({
    method: 'POST',
    path: '/mcp',
    headers: allHeaders,
    body,
    ip: '127.0.0.1',
    secure: false,
  });
  const response = await env.services.transport.handle(request);
  const lowerHeaders = {};
  for (const [key, value] of Object.entries(response.headers)) lowerHeaders[key.toLowerCase()] = value;
  return {
    status: response.status,
    headers: lowerHeaders,
    body: response.body === null || response.body === undefined || response.body === '' ? null : JSON.parse(response.body),
    raw: response,
  };
}

/* --------------------------------- Runner --------------------------------- */

const suites = [];
function suite(name, fn) { suites.push({ name, fn }); }

export async function run(filter = null) {
  fs.rmSync(TMP_ROOT, { recursive: true, force: true });
  fs.mkdirSync(TMP_ROOT, { recursive: true });
  registerConfigSuite(suite, { Assert, createTestEnvironment, callMcp });
  registerPathGuardSuite(suite, { Assert, createTestEnvironment, callMcp });
  registerFilesystemSuite(suite, { Assert, createTestEnvironment, callMcp });
  registerZipSuite(suite, { Assert, createTestEnvironment, callMcp });
  registerMcpProtocolSuite(suite, { Assert, createTestEnvironment, callMcp });
  registerSecuritySuite(suite, { Assert, createTestEnvironment, callMcp });
  registerDatabaseSuite(suite, { Assert, createTestEnvironment, callMcp });
  registerDbConfirmationSuite(suite, { Assert, createTestEnvironment, callMcp });
  registerServerInfoSuite(suite, { Assert, createTestEnvironment, callMcp });
  registerBinSuite(suite, { Assert, createTestEnvironment, callMcp });

  let passed = 0;
  let failed = 0;
  const failures = [];
  for (const { name, fn } of suites) {
    if (filter !== null && !name.includes(filter)) continue;
    const tests = [];
    const test = (testName, testFn) => tests.push({ testName, testFn });
    await fn(test);
    for (const { testName, testFn } of tests) {
      const label = `${name} :: ${testName}`;
      try {
        await testFn();
        passed++;
        console.log(`  ok  ${label}`);
      } catch (err) {
        failed++;
        failures.push({ label, message: err.message });
        console.log(`FAIL  ${label}\n      ${err.message.split('\n')[0]}`);
      }
    }
  }
  console.log('');
  console.log(`${passed} passed, ${failed} failed`);
  if (!process.env.TEST_KEEP) {
    try { fs.rmSync(TMP_ROOT, { recursive: true, force: true }); } catch { /* ok */ }
  }
  return { passed, failed, failures };
}

const filter = process.argv[2] ?? null;
run(filter).then((result) => {
  process.exit(result.failed > 0 ? 1 : 0);
}).catch((err) => {
  console.error(err);
  process.exit(1);
});
