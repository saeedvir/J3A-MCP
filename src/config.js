/**
 * Strict JSON configuration loader: ${ENV:...} interpolation, per-section
 * validation, defaults, path resolution and write probes. Fails closed.
 *
 * Config path resolution order: explicit path -> ASSISTANT_CONFIG_PATH ->
 * <projectRoot>/.assistant-config
 */
import fs from 'node:fs';
import path from 'node:path';
import crypto from 'node:crypto';
import { ConfigError } from './errors.js';

export const SCOPES = [
  'read', 'write', 'delete', 'archive',
  'db_read', 'db_write', 'db_delete', 'db_schema', 'db_export', 'db_drop',
  'server_info',
];

export const KNOWN_VERSIONS = ['2026-07-28', '2025-11-25', '2025-06-18', '2025-03-26'];
export const MODERN_VERSION = '2026-07-28';

const ORIGIN_RE = /^https?:\/\/[A-Za-z0-9.\-[\]:]+$/;
const TOKEN_ID_RE = /^[A-Za-z0-9_-]{1,64}$/;
const SHA256_RE = /^[0-9a-f]{64}$/;
const ENDPOINT_RE = /^\/[A-Za-z0-9_\-./]*$/;

function fail(message) { throw new ConfigError(message); }

function getType(value) {
  if (value === null) return 'null';
  if (Array.isArray(value)) return 'array';
  return typeof value;
}

function assertType(value, expected, where, nullable = false) {
  const t = getType(value);
  if (t === expected || (nullable && t === 'null')) return;
  fail(`${where} must be ${nullable ? expected + ' or null' : expected} (${t} given).`);
}

function assertBool(value, where) { assertType(value, 'boolean', where); }

function assertInt(value, where, min = null, max = null) {
  if (!Number.isInteger(value) || Object.is(value, -0)) fail(`${where} must be an integer.`);
  if (min !== null && value < min) fail(`${where} must be >= ${min}.`);
  if (max !== null && value > max) fail(`${where} must be <= ${max}.`);
}

function assertString(value, where, minBytes = null, maxBytes = null) {
  assertType(value, 'string', where);
  const len = Buffer.byteLength(value, 'utf8');
  if (minBytes !== null && len < minBytes) fail(`${where} must be at least ${minBytes} bytes.`);
  if (maxBytes !== null && len > maxBytes) fail(`${where} must be at most ${maxBytes} bytes.`);
}

function assertStringArray(value, where, maxItems = null, maxItemBytes = 255) {
  assertType(value, 'array', where);
  if (maxItems !== null && value.length > maxItems) fail(`${where} accepts at most ${maxItems} items.`);
  for (const [i, item] of value.entries()) {
    assertString(item, `${where}[${i}]`, 1, maxItemBytes);
  }
}

function rejectUnknownKeys(obj, allowed, where) {
  for (const key of Object.keys(obj)) {
    if (!allowed.includes(key)) fail(`Unknown key "${key}" in ${where}.`);
  }
}

/** Interpolate ${ENV:NAME} placeholders in every string value. */
function interpolate(value, where) {
  if (typeof value === 'string') {
    return value.replace(/\$\{ENV:([A-Z_][A-Z0-9_]*)\}/g, (_, name) => {
      const resolved = process.env[name];
      if (resolved === undefined || resolved === '') {
        fail(`Required environment variable "${name}" is not set (referenced at ${where}).`);
      }
      return resolved;
    });
  }
  if (Array.isArray(value)) return value.map((item, i) => interpolate(item, `${where}[${i}]`));
  if (value && typeof value === 'object') {
    const out = {};
    for (const [key, item] of Object.entries(value)) out[key] = interpolate(item, `${where}.${key}`);
    return out;
  }
  return value;
}

function resolvePath(value, base) {
  return path.isAbsolute(value) ? value : path.resolve(base, value);
}

function validTimezone(name) {
  try {
    new Intl.DateTimeFormat('en-u-ca-gregory', { timeZone: name });
    return true;
  } catch {
    return false;
  }
}

function isFilesystemRoot(resolved) {
  const parsed = path.parse(resolved);
  return parsed.root === resolved || path.dirname(resolved) === resolved;
}

function writableProbe(dir) {
  const probe = path.join(dir, `.writeprobe-${process.pid}-${crypto.randomBytes(4).toString('hex')}`);
  try {
    fs.writeFileSync(probe, 'probe');
    fs.unlinkSync(probe);
    return true;
  } catch {
    return false;
  }
}

function ensureWritableDir(dir, what, create = true) {
  let st = null;
  try { st = fs.statSync(dir); } catch { /* missing */ }
  if (!st) {
    if (!create) fail(`${what} does not exist: ${dir}`);
    try { fs.mkdirSync(dir, { recursive: true }); } catch (e) {
      fail(`${what} cannot be created: ${dir} (${e.message}).`);
    }
    try { st = fs.statSync(dir); } catch { fail(`${what} cannot be created: ${dir}.`); }
  }
  if (!st.isDirectory()) fail(`${what} is not a directory: ${dir}`);
  if (!writableProbe(dir)) fail(`${what} is not writable: ${dir}`);
}

const DEFAULTS = {
  app: {
    name: 'P3A - Node AI Assistant MCP',
    version: '1.0.0',
    environment: 'production',
    debug: false,
    timezone: 'UTC',
  },
  mcp: {
    transport: 'streamable-http',
    endpoint: '/mcp',
    supported_versions: [...KNOWN_VERSIONS],
    instructions:
      'File-management MCP server for a single isolated workspace. All paths are relative to the workspace root. Prefer read/search before writing, use expected_sha256 for safe edits, and never attempt to escape the workspace.',
    max_request_bytes: 2097152,
    legacy_sessions: true,
    session_ttl_seconds: 3600,
    allowed_origins: [],
  },
  auth: { tokens: [] },
  admin: { password_hash: '' },
  modules: { database: false, server_info: true },
  permissions: {
    read: true,
    write: true,
    delete: true,
    archive: true,
    database: {
      enabled: true,
      readonly: false,
      read: true,
      write: true,
      delete: true,
      schema: true,
      drop: false,
      export: true,
      require_confirmation_for_destructive: true,
    },
    server_info: {
      enabled: true,
      general: true,
      web_server_info: true,
      node_info: true,
      node_config: true,
      env_file_read: false,
      database_info: true,
      hostname: false,
    },
  },
  storage: { cache_directory: 'storage/cache' },
  logging: {
    enabled: true,
    level: 'info',
    directory: 'storage/logs',
    max_file_bytes: 5242880,
    max_files: 5,
    retention_days: 30,
  },
  limits: {
    max_read_bytes: 1048576,
    max_write_bytes: 2097152,
    max_chunk_bytes: 262144,
    max_chunked_file_bytes: 67108864,
    max_search_file_bytes: 2097152,
    max_search_files: 5000,
    max_search_results: 200,
    max_tree_depth: 10,
    max_walk_entries: 20000,
    pagination: { default_limit: 100, max_limit: 500 },
    regex_max_pattern_length: 500,
    regex_backtrack_limit: 100000,
    search_snippet_bytes: 300,
    max_execution_seconds: 30,
  },
  exclude: {
    directories: ['.git', '.svn', '.hg', 'node_modules', 'vendor', '.cache', 'cache'],
    files: ['*.log', '*.tmp', '*.cache'],
  },
  security: {
    require_https: true,
    trust_proxy_headers: false,
    allowed_hosts: [],
    denied_paths: ['.env', '.env.*', '*.pem', '*.key', '.assistant-config', '.assistant-config.*'],
    allow_recursive_delete: true,
  },
  archive: {
    max_archive_bytes: 268435456,
    max_archive_entries: 10000,
    max_extract_bytes: 134217728,
    max_extract_entries: 5000,
    max_extract_file_bytes: 67108864,
    max_compression_ratio: 200,
    ratio_check_min_bytes: 1048576,
    compression_level: 6,
  },
  rate_limit: { enabled: true, max_requests: 120, window_seconds: 60 },
  diagnostics: { public_health: true, health_endpoint: '/health' },
  database: {
    enabled: false,
    default_connection: 'default',
    require_confirmation_for_destructive: true,
    max_query_execution_time: 15,
    max_result_rows: 500,
    max_result_bytes: 1048576,
    max_export_size: 52428800,
    confirmation_ttl_seconds: 300,
    secret: '',
    export_directory: 'storage/exports',
    connections: {},
  },
};

export class Config {
  constructor(data, configPath, projectRoot) {
    this.data = data;
    this.configPath = configPath;
    this.configDir = path.dirname(configPath);
    this.projectRoot = projectRoot;
  }

  /** Dotted-path getter with default. */
  get(dotted, fallback = undefined) {
    let current = this.data;
    for (const part of dotted.split('.')) {
      if (current === null || current === undefined || typeof current !== 'object') return fallback;
      current = current[part];
      if (current === undefined) return fallback;
    }
    return current === undefined ? fallback : current;
  }

  serverInfo() {
    return { name: this.get('app.name'), version: this.get('app.version') };
  }

  safeSummary() {
    return {
      name: this.get('app.name'),
      version: this.get('app.version'),
      environment: this.get('app.environment'),
      workspace_root: this.get('workspace.root'),
      tokens: (this.get('auth.tokens', []) || []).map((t) => ({ id: t.id, scopes: t.scopes })),
      modules: {
        database: this.get('modules.database') === true,
        server_info: this.get('modules.server_info') !== false,
      },
      database_connections: Object.keys(this.get('database.connections', {}) || {}),
      require_https: this.get('security.require_https') === true,
      mcp_endpoint: this.get('mcp.endpoint'),
      health_endpoint: this.get('diagnostics.health_endpoint'),
    };
  }
}

function normalizeEndpoint(value, where) {
  assertString(value, where, 1, 100);
  if (!ENDPOINT_RE.test(value)) fail(`${where} must match ^/[A-Za-z0-9_\\-./]*$.`);
  if (value.includes('..') || value.includes('//')) fail(`${where} must not contain ".." or "//".`);
  return value;
}

function normalizeScopes(value, where) {
  assertStringArray(value, where, SCOPES.length, 32);
  const seen = new Set();
  for (const scope of value) {
    if (!SCOPES.includes(scope)) fail(`${where}: unknown scope "${scope}".`);
    seen.add(scope);
  }
  return [...seen];
}

function normalizePasswordHash(value, where) {
  assertString(value, where, 0, 4096);
  if (value === '') return '';
  // Node digest format: scrypt$N$r$p$saltHex$hashHex
  if (/^scrypt\$\d+\$\d+\$\d+\$[0-9a-f]{32}\$[0-9a-f]{64}$/.test(value)) return value;
  fail(`${where} must be empty or an assistant.js password:hash digest (scrypt$N$r$p$salt$hash). Plaintext passwords are rejected.`);
}

function normalizeConnectionPermissions(value, where) {
  const out = { connect: true, read: true, write: true, insert: true, update: true, delete: true, schema: true, drop: false, export: true };
  assertType(value, 'object', where);
  rejectUnknownKeys(value, Object.keys(out), where);
  for (const key of Object.keys(value)) assertBool(value[key], `${where}.${key}`);
  return { ...out, ...value };
}

function normalizeConnection(name, value) {
  if (!/^[A-Za-z0-9_-]{1,64}$/.test(name)) fail(`database.connections name "${name}" must match [A-Za-z0-9_-]{1,64}.`);
  const where = `database.connections.${name}`;
  assertType(value, 'object', where);
  rejectUnknownKeys(value, ['driver', 'host', 'port', 'database', 'username', 'password', 'charset', 'dsn', 'enabled', 'readonly', 'timeout_seconds', 'permissions'], where);
  if (!['mysql', 'maria', 'sqlite'].includes(value.driver)) fail(`${where}.driver must be one of mysql, maria, sqlite.`);
  const out = {
    driver: value.driver,
    host: value.host ?? 'localhost',
    port: value.port ?? 3306,
    database: value.database ?? '',
    username: value.username ?? '',
    password: value.password ?? '',
    charset: value.charset ?? 'utf8mb4',
    dsn: value.dsn ?? '',
    enabled: value.enabled ?? true,
    readonly: value.readonly ?? false,
    timeout_seconds: value.timeout_seconds ?? 0,
    permissions: normalizeConnectionPermissions(value.permissions ?? {}, `${where}.permissions`),
  };
  assertString(out.host, `${where}.host`, 1, 255);
  assertInt(out.port, `${where}.port`, 0, 65535);
  assertString(out.database, `${where}.database`, 0, 255);
  assertString(out.username, `${where}.username`, 0, 255);
  assertString(out.password, `${where}.password`, 0, 4096);
  assertString(out.charset, `${where}.charset`, 1, 64);
  assertString(out.dsn, `${where}.dsn`, 0, 1024);
  assertBool(out.enabled, `${where}.enabled`);
  assertBool(out.readonly, `${where}.readonly`);
  assertInt(out.timeout_seconds, `${where}.timeout_seconds`, 0, 600);
  if (out.driver === 'sqlite' && out.dsn === '' && out.database === '') {
    fail(`${where}.database (SQLite file path) is required unless ${where}.dsn is set.`);
  }
  return out;
}

function normalizeSection(input, defaults, allowed, where, validate = null) {
  assertType(input, 'object', where);
  rejectUnknownKeys(input, allowed, where);
  const out = { ...defaults };
  for (const key of Object.keys(input)) out[key] = input[key];
  if (validate) validate(out, where);
  return out;
}

function normalizeLimits(input, where) {
  const base = normalizeSection(input, DEFAULTS.limits, Object.keys(DEFAULTS.limits), where);
  for (const key of ['max_read_bytes', 'max_write_bytes', 'max_chunk_bytes', 'max_chunked_file_bytes', 'max_search_file_bytes', 'max_search_files', 'max_search_results', 'max_tree_depth', 'max_walk_entries', 'regex_max_pattern_length', 'regex_backtrack_limit', 'search_snippet_bytes', 'max_execution_seconds']) {
    assertInt(base[key], `limits.${key}`, key === 'max_execution_seconds' ? 0 : 1, key === 'max_chunked_file_bytes' || key === 'max_search_files' ? 1073741824 : 104857600);
  }
  if (base.max_read_bytes < 1024) fail('limits.max_read_bytes must be >= 1024.');
  if (base.max_write_bytes < 1024) fail('limits.max_write_bytes must be >= 1024.');
  if (base.max_chunk_bytes < 1024) fail('limits.max_chunk_bytes must be >= 1024.');
  if (base.max_chunk_bytes > 16777216) fail('limits.max_chunk_bytes must be <= 16777216.');
  if (base.max_search_results > 5000) fail('limits.max_search_results must be <= 5000.');
  if (base.max_tree_depth > 64) fail('limits.max_tree_depth must be <= 64.');
  if (base.max_walk_entries > 1000000) fail('limits.max_walk_entries must be <= 1000000.');
  if (base.regex_max_pattern_length > 4000) fail('limits.regex_max_pattern_length must be <= 4000.');
  if (base.regex_backtrack_limit < 100 || base.regex_backtrack_limit > 10000000) fail('limits.regex_backtrack_limit must be between 100 and 10000000.');
  if (base.search_snippet_bytes < 40 || base.search_snippet_bytes > 2000) fail('limits.search_snippet_bytes must be between 40 and 2000.');
  if (base.max_execution_seconds > 600) fail('limits.max_execution_seconds must be <= 600.');
  assertType(base.pagination, 'object', 'limits.pagination');
  rejectUnknownKeys(base.pagination, ['default_limit', 'max_limit'], 'limits.pagination');
  assertInt(base.pagination.default_limit, 'limits.pagination.default_limit', 1, 1000);
  assertInt(base.pagination.max_limit, 'limits.pagination.max_limit', 1, 5000);
  if (base.pagination.default_limit > base.pagination.max_limit) fail('limits.pagination.default_limit must not exceed limits.pagination.max_limit.');
  if (base.max_chunked_file_bytes < base.max_chunk_bytes) fail('limits.max_chunked_file_bytes must be >= limits.max_chunk_bytes.');
  return base;
}

function normalizeDatabase(input, projectRoot, configDir) {
  const where = 'database';
  const base = normalizeSection(input, DEFAULTS.database, Object.keys(DEFAULTS.database), where);
  assertBool(base.enabled, 'database.enabled');
  assertString(base.default_connection, 'database.default_connection', 1, 64);
  assertBool(base.require_confirmation_for_destructive, 'database.require_confirmation_for_destructive');
  assertInt(base.max_query_execution_time, 'database.max_query_execution_time', 1, 600);
  assertInt(base.max_result_rows, 'database.max_result_rows', 1, 100000);
  assertInt(base.max_result_bytes, 'database.max_result_bytes', 1024, 10485760);
  assertInt(base.max_export_size, 'database.max_export_size', 1024, 4294967296);
  assertInt(base.confirmation_ttl_seconds, 'database.confirmation_ttl_seconds', 30, 86400);
  assertString(base.secret, 'database.secret', 0, 4096);
  assertString(base.export_directory, 'database.export_directory', 1, 255);
  base.export_directoryResolved = resolvePath(base.export_directory, projectRoot ?? configDir);
  assertType(base.connections, 'object', 'database.connections');
  const connections = {};
  for (const [name, conn] of Object.entries(base.connections)) {
    connections[name] = normalizeConnection(name, conn);
  }
  base.connections = connections;
  if (Object.keys(connections).length > 0 && !connections[base.default_connection]) {
    fail(`database.default_connection "${base.default_connection}" does not exist in database.connections.`);
  }
  return base;
}

/**
 * Load and validate configuration.
 * @param {string|null} configPath explicit path (CLI --config)
 * @param {string} projectRoot directory containing src/ and public-like layout
 */
export function loadConfig(configPath = null, projectRoot = null) {
  if (!configPath) {
    const envPath = process.env.ASSISTANT_CONFIG_PATH;
    if (envPath && envPath.trim() !== '') configPath = envPath.trim();
  }
  if (!configPath) configPath = path.join(projectRoot ?? process.cwd(), '.assistant-config');

  let raw;
  try {
    raw = fs.readFileSync(configPath, 'utf8');
  } catch {
    fail(`Configuration file not found or unreadable: ${configPath}`);
  }
  let parsed;
  try {
    parsed = JSON.parse(raw, null, 64);
  } catch (e) {
    fail(`Configuration is not valid JSON: ${e.message}`);
  }
  if (parsed === null || typeof parsed !== 'object' || Array.isArray(parsed)) {
    fail('Configuration must be a JSON object.');
  }
  rejectUnknownKeys(parsed, ['app', 'mcp', 'auth', 'admin', 'modules', 'permissions', 'workspace', 'storage', 'logging', 'limits', 'exclude', 'security', 'archive', 'rate_limit', 'diagnostics', 'database'], 'configuration root');

  const data = interpolate(parsed, '$');

  // --- app ---
  const app = normalizeSection(data.app ?? {}, DEFAULTS.app, Object.keys(DEFAULTS.app), 'app');
  assertString(app.name, 'app.name', 1, 100);
  assertString(app.version, 'app.version', 1, 32);
  assertString(app.environment, 'app.environment', 1, 32);
  assertBool(app.debug, 'app.debug');
  assertString(app.timezone, 'app.timezone', 1, 64);
  if (!validTimezone(app.timezone)) fail(`app.timezone "${app.timezone}" is not a valid IANA timezone identifier.`);

  // --- mcp ---
  const mcp = normalizeSection(data.mcp ?? {}, DEFAULTS.mcp, Object.keys(DEFAULTS.mcp), 'mcp');
  if (mcp.transport !== 'streamable-http') fail('mcp.transport must be exactly "streamable-http".');
  mcp.endpoint = normalizeEndpoint(mcp.endpoint, 'mcp.endpoint');
  if (mcp.endpoint === '/config-mcp') fail('mcp.endpoint must not be "/config-mcp" (reserved for the administration UI).');
  assertStringArray(mcp.supported_versions, 'mcp.supported_versions', KNOWN_VERSIONS.length, 16);
  {
    const seen = new Set();
    for (const v of mcp.supported_versions) {
      if (!KNOWN_VERSIONS.includes(v)) fail(`mcp.supported_versions: unknown protocol version "${v}".`);
      if (seen.has(v)) fail(`mcp.supported_versions: duplicate version "${v}".`);
      seen.add(v);
    }
    if (!mcp.supported_versions.includes(MODERN_VERSION)) fail('mcp.supported_versions must include "2026-07-28".');
    if (!mcp.supported_versions.some((v) => v !== MODERN_VERSION)) fail('mcp.supported_versions must include at least one legacy version.');
  }
  assertString(mcp.instructions, 'mcp.instructions', 0, 4000);
  assertInt(mcp.max_request_bytes, 'mcp.max_request_bytes', 1024, 33554432);
  assertBool(mcp.legacy_sessions, 'mcp.legacy_sessions');
  assertInt(mcp.session_ttl_seconds, 'mcp.session_ttl_seconds', 60, 86400);
  assertStringArray(mcp.allowed_origins, 'mcp.allowed_origins', 100, 255);
  for (const [i, origin] of mcp.allowed_origins.entries()) {
    if (!ORIGIN_RE.test(origin)) fail(`mcp.allowed_origins[${i}] "${origin}" must be an exact origin (scheme + host + optional port), no wildcards, no path.`);
  }

  // --- auth (required) ---
  if (!data.auth || typeof data.auth !== 'object' || Array.isArray(data.auth)) fail('auth section is required.');
  rejectUnknownKeys(data.auth, ['tokens', 'enabled'], 'auth');
  if (data.auth.enabled === false) fail('auth.enabled cannot be false: bearer authentication is mandatory.');
  if (data.auth.enabled !== undefined) assertBool(data.auth.enabled, 'auth.enabled');
  assertType(data.auth.tokens, 'array', 'auth.tokens');
  if (data.auth.tokens.length === 0) fail('auth.tokens must contain at least one token entry.');
  const tokenIds = new Set();
  data.auth.tokens = data.auth.tokens.map((tok, i) => {
    const where = `auth.tokens[${i}]`;
    if (tok === null || typeof tok !== 'object' || Array.isArray(tok)) fail(`${where} must be an object.`);
    rejectUnknownKeys(tok, ['id', 'token_sha256', 'scopes', 'token'], where);
    if ('token' in tok) fail(`${where} contains a plaintext "token" key which is forbidden; store only "token_sha256".`);
    assertString(tok.id, `${where}.id`, 1, 64);
    if (!TOKEN_ID_RE.test(tok.id)) fail(`${where}.id must match [A-Za-z0-9_-]{1,64}.`);
    if (tokenIds.has(tok.id)) fail(`Duplicate token id "${tok.id}" in auth.tokens.`);
    tokenIds.add(tok.id);
    assertString(tok.token_sha256, `${where}.token_sha256`, 64, 64);
    if (!SHA256_RE.test(tok.token_sha256)) fail(`${where}.token_sha256 must be 64 lowercase hex characters (SHA-256 of the plaintext token).`);
    tok.scopes = tok.scopes === undefined ? ['read', 'write', 'delete', 'archive'] : normalizeScopes(tok.scopes, `${where}.scopes`);
    return tok;
  });

  // --- admin ---
  const admin = normalizeSection(data.admin ?? {}, DEFAULTS.admin, Object.keys(DEFAULTS.admin), 'admin');
  admin.password_hash = normalizePasswordHash(admin.password_hash, 'admin.password_hash');

  // --- modules ---
  const modules = normalizeSection(data.modules ?? {}, DEFAULTS.modules, Object.keys(DEFAULTS.modules), 'modules');
  assertBool(modules.database, 'modules.database');
  assertBool(modules.server_info, 'modules.server_info');

  // --- permissions ---
  const permsIn = data.permissions ?? {};
  const perms = normalizeSection(permsIn, DEFAULTS.permissions,
    ['read', 'write', 'delete', 'archive', 'database', 'server_info'], 'permissions');
  for (const key of ['read', 'write', 'delete', 'archive']) assertBool(perms[key], `permissions.${key}`);
  if (perms.read !== true) fail('permissions.read must be true.');
  const dbPerms = normalizeSection(perms.database ?? {}, DEFAULTS.permissions.database,
    Object.keys(DEFAULTS.permissions.database), 'permissions.database');
  for (const key of Object.keys(DEFAULTS.permissions.database)) assertBool(dbPerms[key], `permissions.database.${key}`);
  const siPerms = normalizeSection(perms.server_info ?? {}, DEFAULTS.permissions.server_info,
    Object.keys(DEFAULTS.permissions.server_info), 'permissions.server_info');
  for (const key of Object.keys(DEFAULTS.permissions.server_info)) assertBool(siPerms[key], `permissions.server_info.${key}`);
  perms.database = dbPerms;
  perms.server_info = siPerms;

  // --- workspace (required) ---
  if (!data.workspace || typeof data.workspace !== 'object' || Array.isArray(data.workspace)) fail('workspace section is required.');
  rejectUnknownKeys(data.workspace, ['root'], 'workspace');
  assertString(data.workspace.root, 'workspace.root', 1, 4096);
  if (data.workspace.root.includes('\0')) fail('workspace.root must not contain NUL bytes.');
  data.workspace.rootResolved = resolvePath(data.workspace.root, path.dirname(configPath));
  let rootStat = null;
  try { rootStat = fs.statSync(data.workspace.rootResolved); } catch { /* missing */ }
  if (!rootStat || !rootStat.isDirectory()) fail(`workspace.root must be an existing directory: ${data.workspace.rootResolved}`);
  try { fs.accessSync(data.workspace.rootResolved, fs.constants.R_OK | fs.constants.X_OK); } catch {
    fail(`workspace.root must be readable: ${data.workspace.rootResolved}`);
  }
  if (isFilesystemRoot(path.resolve(data.workspace.rootResolved))) fail('workspace.root must not be a filesystem root.');
  try { data.workspace.rootResolved = fs.realpathSync(data.workspace.rootResolved); } catch { /* keep lexical */ }

  // --- storage ---
  const storage = normalizeSection(data.storage ?? {}, DEFAULTS.storage, Object.keys(DEFAULTS.storage), 'storage');
  assertString(storage.cache_directory, 'storage.cache_directory', 1, 255);
  storage.cache_directoryResolved = resolvePath(storage.cache_directory, projectRoot ?? path.dirname(configPath));
  ensureWritableDir(storage.cache_directoryResolved, 'storage.cache_directory');

  // --- logging ---
  const logging = normalizeSection(data.logging ?? {}, DEFAULTS.logging, Object.keys(DEFAULTS.logging), 'logging');
  assertBool(logging.enabled, 'logging.enabled');
  if (!['debug', 'info', 'warning', 'error'].includes(logging.level)) fail('logging.level must be one of debug, info, warning, error.');
  assertString(logging.directory, 'logging.directory', 1, 255);
  assertInt(logging.max_file_bytes, 'logging.max_file_bytes', 1024, 1073741824);
  assertInt(logging.max_files, 'logging.max_files', 1, 100);
  assertInt(logging.retention_days, 'logging.retention_days', 1, 3650);
  logging.directoryResolved = resolvePath(logging.directory, projectRoot ?? path.dirname(configPath));
  if (logging.enabled) ensureWritableDir(logging.directoryResolved, 'logging.directory');

  // --- limits ---
  data.limits = normalizeLimits(data.limits ?? {}, 'limits');

  // --- exclude ---
  const exclude = normalizeSection(data.exclude ?? {}, DEFAULTS.exclude, Object.keys(DEFAULTS.exclude), 'exclude');
  assertStringArray(exclude.directories, 'exclude.directories', 200, 255);
  assertStringArray(exclude.files, 'exclude.files', 200, 255);
  data.exclude = exclude;

  // --- security ---
  const security = normalizeSection(data.security ?? {}, DEFAULTS.security, Object.keys(DEFAULTS.security), 'security');
  assertBool(security.require_https, 'security.require_https');
  assertBool(security.trust_proxy_headers, 'security.trust_proxy_headers');
  assertBool(security.allow_recursive_delete, 'security.allow_recursive_delete');
  assertStringArray(security.allowed_hosts, 'security.allowed_hosts', 100, 255);
  assertStringArray(security.denied_paths, 'security.denied_paths', 200, 255);
  data.security = security;

  // --- archive ---
  const archive = normalizeSection(data.archive ?? {}, DEFAULTS.archive, Object.keys(DEFAULTS.archive), 'archive');
  assertInt(archive.max_archive_bytes, 'archive.max_archive_bytes', 1024, 4294967296);
  assertInt(archive.max_archive_entries, 'archive.max_archive_entries', 1, 1000000);
  assertInt(archive.max_extract_bytes, 'archive.max_extract_bytes', 1024, 4294967296);
  assertInt(archive.max_extract_entries, 'archive.max_extract_entries', 1, 1000000);
  assertInt(archive.max_extract_file_bytes, 'archive.max_extract_file_bytes', 1024, 1073741824);
  assertInt(archive.max_compression_ratio, 'archive.max_compression_ratio', 2, 100000);
  assertInt(archive.ratio_check_min_bytes, 'archive.ratio_check_min_bytes', 0, 1073741824);
  assertInt(archive.compression_level, 'archive.compression_level', 0, 9);
  if (archive.max_extract_file_bytes > archive.max_extract_bytes) fail('archive.max_extract_file_bytes must not exceed archive.max_extract_bytes.');
  data.archive = archive;

  // --- rate_limit ---
  const rl = normalizeSection(data.rate_limit ?? {}, DEFAULTS.rate_limit, Object.keys(DEFAULTS.rate_limit), 'rate_limit');
  assertBool(rl.enabled, 'rate_limit.enabled');
  assertInt(rl.max_requests, 'rate_limit.max_requests', 1, 1000000);
  assertInt(rl.window_seconds, 'rate_limit.window_seconds', 1, 3600);
  data.rate_limit = rl;

  // --- diagnostics ---
  const diag = normalizeSection(data.diagnostics ?? {}, DEFAULTS.diagnostics, Object.keys(DEFAULTS.diagnostics), 'diagnostics');
  assertBool(diag.public_health, 'diagnostics.public_health');
  diag.health_endpoint = normalizeEndpoint(diag.health_endpoint, 'diagnostics.health_endpoint');
  if (diag.health_endpoint === '/config-mcp') fail('diagnostics.health_endpoint must not be "/config-mcp" (reserved for the administration UI).');
  if (diag.health_endpoint === mcp.endpoint) fail('diagnostics.health_endpoint must differ from mcp.endpoint.');
  data.diagnostics = diag;

  // --- database ---
  data.database = normalizeDatabase(data.database ?? {}, projectRoot ?? path.dirname(configPath), path.dirname(configPath));

  data.app = app;
  data.mcp = mcp;
  data.auth.tokens = data.auth.tokens;
  data.admin = admin;
  data.modules = modules;
  data.permissions = perms;
  data.storage = storage;
  data.logging = logging;

  return new Config(data, configPath, projectRoot ?? path.dirname(configPath));
}
