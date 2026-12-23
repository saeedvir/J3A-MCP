#!/usr/bin/env node
/**
 * P3A - Node AI Assistant MCP — CLI utility.
 *
 *   assistant.js help
 *   assistant.js serve [--config=<path>] [--port=<n>] [--host=<addr>]
 *   assistant.js token:generate [--id=<id>] [--scopes=read,write,...] [--json]
 *   assistant.js password:hash [--password=<pw>]
 *   assistant.js doctor [--config=<path>] [--json]
 *   assistant.js tools:list [--config=<path>] [--json]
 *   assistant.js logs:prune [--config=<path>]
 *
 * Token generation uses crypto.randomBytes (CSPRNG); only the SHA-256 hash
 * belongs in the configuration file.
 */
import crypto from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import process from 'node:process';
import { fileURLToPath } from 'node:url';

const projectRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');

function parseArgs(argv) {
  const args = {};
  for (const arg of argv) {
    if (arg.startsWith('--')) {
      const eq = arg.indexOf('=');
      if (eq === -1) args[arg.slice(2)] = true;
      else args[arg.slice(2, eq)] = arg.slice(eq + 1);
    }
  }
  return args;
}

function resolveConfigPath(cliPath) {
  if (cliPath && typeof cliPath === 'string') return path.resolve(cliPath);
  const envPath = process.env.ASSISTANT_CONFIG_PATH;
  if (envPath && envPath.trim() !== '') return path.resolve(envPath.trim());
  return path.join(projectRoot, '.assistant-config');
}

function printHelp() {
  console.log(`P3A - Node AI Assistant MCP — CLI

Usage:
  node bin/assistant.js <command> [options]

Commands:
  help                                  Show this help.
  serve [--config=<path>] [--port=<n>] [--host=<addr>]
                                        Start the MCP server (default port 8080).
  token:generate [--id=<id>] [--scopes=read,write,delete,archive,db_read,db_write,
                  db_delete,db_schema,db_export,db_drop,server_info] [--json]
                                        Generate a bearer token; prints the token once
                                        and a ready-to-paste auth.tokens entry (hash only).
  password:hash [--password=<pw>]       Print a scrypt digest for admin.password_hash.
  doctor [--config=<path>] [--json]     Check the installation and configuration.
  tools:list [--config=<path>] [--json] Print registered tools with required scopes.
  logs:prune [--config=<path>]          Remove rotated log files older than
                                        logging.retention_days.

Configuration: --config flag, ASSISTANT_CONFIG_PATH env var, or <projectRoot>/.assistant-config.
`);
}

function tokenGenerate(args) {
  const id = typeof args.id === 'string' && args.id !== '' ? args.id : 'agent';
  if (!/^[A-Za-z0-9_-]{1,64}$/.test(id)) {
    console.error('Invalid --id: must match [A-Za-z0-9_-]{1,64}.');
    process.exit(1);
  }
  const validScopes = ['read', 'write', 'delete', 'archive', 'db_read', 'db_write', 'db_delete', 'db_schema', 'db_export', 'db_drop', 'server_info'];
  const scopes = typeof args.scopes === 'string' && args.scopes.trim() !== ''
    ? args.scopes.split(',').map((s) => s.trim()).filter(Boolean)
    : ['read', 'write'];
  for (const scope of scopes) {
    if (!validScopes.includes(scope)) {
      console.error(`Invalid scope "${scope}". Valid scopes: ${validScopes.join(', ')}.`);
      process.exit(1);
    }
  }
  const token = `mcp_${crypto.randomBytes(32).toString('base64url')}`;
  const tokenSha256 = crypto.createHash('sha256').update(token).digest('hex');
  const configEntry = { id, token_sha256: tokenSha256, scopes: [...new Set(scopes)] };
  if (args.json) {
    console.log(JSON.stringify({
      token,
      id,
      scopes: configEntry.scopes,
      token_sha256: tokenSha256,
      config_entry: configEntry,
    }, null, 2));
  } else {
    console.log('Token (copy it now; it is never stored by the server):');
    console.log('');
    console.log(`  ${token}`);
    console.log('');
    console.log(`id: ${id}`);
    console.log(`scopes: ${configEntry.scopes.join(', ')}`);
    console.log(`token_sha256: ${tokenSha256}`);
    console.log('');
    console.log('Paste this entry into auth.tokens in .assistant-config:');
    console.log(JSON.stringify(configEntry, null, 2));
  }
}

async function loadValidConfig(cliPath) {
  const { loadConfig } = await import('../src/config.js');
  const configPath = resolveConfigPath(cliPath);
  try {
    return { configPath, config: loadConfig(configPath, projectRoot) };
  } catch (err) {
    console.error(`Configuration error: ${err.message}`);
    process.exit(1);
  }
}

async function doctor(args) {
  const { loadConfig } = await import('../src/config.js');
  const { driverAvailable } = await import('../src/db/drivers.js');
  const configPath = resolveConfigPath(args.config);
  const checks = [];
  const warn = (id, message) => checks.push({ id, status: 'warn', message });
  const ok = (id, message) => checks.push({ id, status: 'ok', message });
  const fail = (id, message) => checks.push({ id, status: 'fail', message });

  // Node version
  const major = parseInt(process.versions.node.split('.')[0], 10);
  const minor = parseInt(process.versions.node.split('.')[1], 10);
  if (major > 22 || (major === 22 && minor >= 5)) ok('node.version', `Node ${process.versions.node}`);
  else fail('node.version', `Node >= 22.5 required (found ${process.versions.node}).`);

  // Runtime capabilities
  const sqliteOk = !!process.versions.sqlite;
  ok('runtime.zlib', 'node:zlib available (ZIP tools).');
  if (sqliteOk) ok('runtime.sqlite', 'node:sqlite available (database module: sqlite driver).');
  else warn('runtime.sqlite', 'node:sqlite unavailable; SQLite connections will fail.');
  if (await driverAvailable('mysql')) ok('runtime.mysql2', 'Optional mysql2 package found.');
  else warn('runtime.mysql2', 'mysql2 not installed; mysql/maria connections unavailable (npm install mysql2 to enable).');

  // Config
  let config = null;
  try {
    config = loadConfig(configPath, projectRoot);
    ok('config.valid', `Configuration valid: ${configPath}`);
  } catch (err) {
    fail('config.valid', err.message);
    finish(args, checks);
    return;
  }

  // Workspace
  try {
    fs.accessSync(config.get('workspace.rootResolved'), fs.constants.W_OK);
    ok('workspace.writable', `Workspace writable: ${config.get('workspace.rootResolved')}`);
  } catch {
    warn('workspace.writable', `Workspace is NOT writable by this process: ${config.get('workspace.rootResolved')}`);
  }

  // Tokens
  const tokens = config.get('auth.tokens', []);
  ok('auth.tokens', `${tokens.length} token(s) configured (hashes only).`);
  if (tokens.some((t) => !t.token_sha256 || t.token_sha256 === '0000000000000000000000000000000000000000000000000000000000000000')) {
    warn('auth.placeholder', 'A token_sha256 looks like a placeholder; generate real tokens with token:generate.');
  }

  // HTTPS
  if (config.get('security.require_https') === true) ok('security.https', 'HTTPS required.');
  else warn('security.https', 'security.require_https=false: allowed only for local development.');

  // Admin password
  if (config.get('admin.password_hash', '') === '') {
    warn('admin.password', 'The /config-mcp administrator password is the default admin/admin. Change it at /config-mcp.');
  } else ok('admin.password', 'Administrator password digest configured.');

  // Protocol versions
  const versions = config.get('mcp.supported_versions', []);
  if (!versions.includes('2026-07-28')) fail('mcp.versions', 'mcp.supported_versions must include 2026-07-28.');
  else if (!versions.some((v) => v !== '2026-07-28')) fail('mcp.versions', 'mcp.supported_versions must include at least one legacy version.');
  else ok('mcp.versions', `Protocol versions: ${versions.join(', ')}`);

  // Permission/scope coverage
  const permissionScopes = ['write', 'delete', 'archive', 'db_read', 'db_write', 'db_delete', 'db_schema', 'db_export', 'db_drop', 'server_info'];
  const grantedScopes = new Set(tokens.flatMap((t) => t.scopes));
  for (const scope of permissionScopes) {
    const enabled = scope.startsWith('db_')
      ? config.get('modules.database') === true && config.get('database.enabled') === true && config.get(`permissions.database.${{ db_read: 'read', db_write: 'write', db_delete: 'delete', db_schema: 'schema', db_export: 'export', db_drop: 'drop' }[scope]}`) === true
      : scope === 'server_info'
        ? config.get('modules.server_info') !== false && config.get('permissions.server_info.enabled') !== false
        : config.get(`permissions.${scope}`) === true;
    if (enabled && !grantedScopes.has(scope)) {
      warn('permissions.coverage', `Capability ${scope} is enabled server-wide but no token grants its scope.`);
    }
  }

  // Database module
  if (config.get('modules.database') === true && config.get('database.enabled') === true) {
    const connections = config.get('database.connections', {});
    if (Object.keys(connections).length === 0) warn('database.connections', 'Database module enabled but database.connections is empty.');
    for (const [name, conn] of Object.entries(connections)) {
      if (conn.driver === 'sqlite') {
        if (sqliteOk) ok(`database.${name}`, `SQLite connection "${name}" usable.`);
        else fail(`database.${name}`, 'node:sqlite unavailable.');
      } else if (await driverAvailable(conn.driver)) ok(`database.${name}`, `Driver ${conn.driver} available for "${name}".`);
      else fail(`database.${name}`, `Driver ${conn.driver} requires the optional mysql2 package.`);
    }
    if (config.get('database.secret', '') === '') {
      warn('database.secret', 'database.secret is empty: confirmation HMAC uses a derived fallback key. Set it explicitly in production.');
    }
  }

  finish(args, checks);

  function finish(args, checks) {
    const hasFail = checks.some((c) => c.status === 'fail');
    const hasWarn = checks.some((c) => c.status === 'warn');
    if (args.json) {
      console.log(JSON.stringify({ ok: !hasFail, checks }, null, 2));
    } else {
      for (const check of checks) {
        const prefix = check.status === 'ok' ? '[OK]  ' : check.status === 'warn' ? '[WARN]' : '[FAIL]';
        console.log(`${prefix} ${check.id}: ${check.message}`);
      }
      console.log('');
      console.log(hasFail ? 'doctor: FAILED (required checks failed).' : hasWarn ? 'doctor: PASSED with warnings.' : 'doctor: PASSED.');
    }
    process.exit(hasFail ? 1 : 0);
  }
}

async function toolsList(args) {
  const { loadConfig } = await import('../src/config.js');
  const { bootstrap } = await import('../src/app.js');
  const configPath = resolveConfigPath(args.config);
  let config;
  try {
    config = loadConfig(configPath, projectRoot);
  } catch (err) {
    console.error(`Configuration error: ${err.message}`);
    process.exit(1);
  }
  const services = bootstrap(config);
  // Server-level view: the union of every configured token's effective scopes.
  const allScopes = ['read', 'write', 'delete', 'archive', 'db_read', 'db_write', 'db_delete', 'db_schema', 'db_export', 'db_drop', 'server_info'];
  const tokenScopes = [...new Set((config.get('auth.tokens', []) ?? []).flatMap((t) => t.scopes ?? []))];
  const effective = services.authorization.effectiveScopes(tokenScopes.length > 0 ? tokenScopes : allScopes);
  const tools = services.registry.visibleFor(effective);
  if (args.json) {
    console.log(JSON.stringify({
      count: tools.length,
      tools: tools.map((t) => ({ name: t.name, required_scopes: t.requiredScopes() })),
    }, null, 2));
  } else {
    for (const tool of tools) {
      console.log(`${tool.name.padEnd(28)} ${tool.requiredScopes().join('+')}`);
    }
    console.log('');
    console.log(`${tools.length} tool(s) visible with all effective scopes.`);
  }
  process.exit(0);
}

async function logsPrune(args) {
  const { loadConfig } = await import('../src/config.js');
  const { Logger } = await import('../src/logger.js');
  const configPath = resolveConfigPath(args.config);
  let config;
  try {
    config = loadConfig(configPath, projectRoot);
  } catch (err) {
    console.error(`Configuration error: ${err.message}`);
    process.exit(1);
  }
  const logger = new Logger(config);
  const directory = config.get('logging.directoryResolved');
  const cutoff = Date.now() - config.get('logging.retention_days') * 86400000;
  let removed = 0;
  let entries;
  try { entries = fs.readdirSync(directory); } catch {
    console.log('No log directory; nothing to prune.');
    return;
  }
  for (const name of entries) {
    if (!/^(app|audit)\.log\.\d+$/.test(name)) continue;
    const full = path.join(directory, name);
    try {
      if (fs.statSync(full).mtimeMs < cutoff) { fs.unlinkSync(full); removed++; }
    } catch { /* ok */ }
  }
  console.log(`Removed ${removed} rotated log file(s) older than ${config.get('logging.retention_days')} day(s).`);
}

async function serve(args) {
  const { createServer } = await import('../src/app.js');
  const port = args.port !== undefined ? parseInt(String(args.port), 10) : (parseInt(process.env.PORT ?? '', 10) || 8080);
  const host = typeof args.host === 'string' ? args.host : (process.env.HOST ?? '0.0.0.0');
  const basePath = typeof process.env.ASSISTANT_BASE_PATH === 'string' && process.env.ASSISTANT_BASE_PATH !== ''
    ? process.env.ASSISTANT_BASE_PATH : '/';
  let instance;
  try {
    instance = createServer({
      configPath: args.config ? String(args.config) : null,
      projectRoot,
      basePath,
    });
  } catch (err) {
    console.error(`Server is not configured correctly: ${err.message}`);
    console.error('Check the configuration file and server logs. Refusing to serve.');
    process.exit(1);
  }
  instance.server.listen(port, host, () => {
    const cfg = instance.config;
    console.log(`${cfg.get('app.name')} v${cfg.get('app.version')} listening on http://${host}:${port}`);
    console.log(`  MCP endpoint:   POST ${cfg.get('mcp.endpoint')}`);
    console.log(`  Health:         GET  ${cfg.get('diagnostics.health_endpoint')}`);
    console.log(`  Admin UI:       /config-mcp`);
    console.log(`  Workspace:      ${cfg.get('workspace.rootResolved')}`);
    if (cfg.get('security.require_https') === true) {
      console.log('  Note: security.require_https=true — deploy behind HTTPS (set X-Forwarded-Proto when proxied, or use security.trust_proxy_headers).');
    }
  });
  const shutdown = async (signal) => {
    console.log(`\nReceived ${signal}; shutting down.`);
    await instance.close();
    process.exit(0);
  };
  process.on('SIGINT', () => shutdown('SIGINT'));
  process.on('SIGTERM', () => shutdown('SIGTERM'));
}

async function main() {
  const [command, ...rest] = process.argv.slice(2);
  const args = parseArgs(rest);
  switch (command) {
    case undefined:
    case 'help':
    case '--help':
    case '-h':
      printHelp();
      break;
    case 'serve':
      await serve(args);
      break;
    case 'token:generate':
      tokenGenerate(args);
      break;
    case 'password:hash': {
      const mod = await import('../src/security.js');
      const password = typeof args.password === 'string' ? args.password : null;
      if (password === null) {
        console.error('Provide --password=<value>.');
        process.exit(1);
      }
      console.log(mod.hashPassword(password));
      break;
    }
    case 'doctor':
      await doctor(args);
      break;
    case 'tools:list':
      await toolsList(args);
      break;
    case 'logs:prune':
      await logsPrune(args);
      break;
    default:
      console.error(`Unknown command: ${command}. Run "node bin/assistant.js help".`);
      process.exit(1);
  }
}

main().catch((err) => {
  console.error(err?.message ?? err);
  process.exit(1);
});
