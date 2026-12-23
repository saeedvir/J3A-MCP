/**
 * Security services: bearer authentication, scope authorization, file-backed
 * rate limiter, file-backed legacy MCP sessions, and HTTPS/Host/Origin
 * request validation.
 */
import fs from 'node:fs';
import path from 'node:path';
import crypto from 'node:crypto';
import { AuthenticationException, RateLimitException, SecurityException, ConfigError } from './errors.js';
import { MODERN_VERSION } from './config.js';

const BEARER_RE = /^Bearer[ \t]+(\S+)$/i;

/** SHA-256 helper (lowercase hex). */
export function sha256Hex(value) {
  return crypto.createHash('sha256').update(value).digest('hex');
}

function readFileJsonSafe(file) {
  try {
    const parsed = JSON.parse(fs.readFileSync(file, 'utf8'));
    return parsed && typeof parsed === 'object' && !Array.isArray(parsed) ? parsed : null;
  } catch {
    return null;
  }
}

function writeFileJsonAtomic(file, data, mode = 0o600) {
  const dir = path.dirname(file);
  fs.mkdirSync(dir, { recursive: true });
  const tmp = path.join(dir, `.tmp-${process.pid}-${crypto.randomBytes(4).toString('hex')}`);
  fs.writeFileSync(tmp, JSON.stringify(data), { mode });
  try {
    fs.renameSync(tmp, file);
    try { fs.chmodSync(file, mode); } catch { /* best effort */ }
  } finally {
    try { fs.unlinkSync(tmp); } catch { /* already renamed */ }
  }
}

export class Authentication {
  constructor(config) {
    this.tokens = config.get('auth.tokens', []);
  }

  /** Authenticate a request via Authorization: Bearer header. Returns {id, scopes}. */
  authenticate(headerValue) {
    if (headerValue === null || headerValue === undefined || headerValue === '') {
      throw new AuthenticationException('Unauthorized: missing Authorization header.');
    }
    const match = BEARER_RE.exec(headerValue.trim());
    if (!match) throw new AuthenticationException('Unauthorized: malformed Authorization header.');
    const token = match[1];
    if (token.length < 16 || token.length > 512) {
      throw new AuthenticationException('Unauthorized: invalid token length.');
    }
    const presented = sha256Hex(token);
    let found = null;
    // Scan every entry so timing does not reveal token position.
    for (const entry of this.tokens) {
      const candidate = typeof entry.token_sha256 === 'string' ? entry.token_sha256 : '';
      const a = Buffer.from(presented, 'hex');
      const b = Buffer.from(candidate.padEnd(64, '0').slice(0, 64), 'hex');
      if (candidate.length === 64 && crypto.timingSafeEqual(a, b)) found = entry;
    }
    if (!found) throw new AuthenticationException('Unauthorized: invalid token.');
    return { id: found.id, scopes: [...found.scopes] };
  }
}

export class Authorization {
  constructor(config) {
    this.config = config;
  }

  moduleEnabled(scope) {
    if (scope.startsWith('db_')) {
      return this.config.get('modules.database') === true
        && this.config.get('database.enabled') === true
        && this.config.get('permissions.database.enabled') === true;
    }
    if (scope === 'server_info') {
      return this.config.get('modules.server_info') !== false
        && this.config.get('permissions.server_info.enabled') !== false;
    }
    return true;
  }

  /** Server-wide permission switch for a scope (db scopes map to nested keys). */
  permissionForScope(scope) {
    const DB_MAP = {
      db_read: 'database.read',
      db_write: 'database.write',
      db_delete: 'database.delete',
      db_schema: 'database.schema',
      db_export: 'database.export',
      db_drop: 'database.drop',
    };
    if (scope in DB_MAP) return this.config.get(`permissions.${DB_MAP[scope]}`) === true;
    if (scope === 'server_info') return this.config.get('permissions.server_info.enabled') !== false;
    return this.config.get(`permissions.${scope}`, scope === 'read' ? true : true) === true;
  }

  /** Effective scopes = token scopes ∩ permissions.* ∩ module availability. */
  effectiveScopes(tokenScopes) {
    const out = [];
    for (const scope of tokenScopes) {
      if (!this.permissionForScope(scope)) continue;
      if (!this.moduleEnabled(scope)) continue;
      if (!out.includes(scope)) out.push(scope);
    }
    return out;
  }

  hasScopes(effectiveScopes, required) {
    return required.every((scope) => effectiveScopes.includes(scope));
  }
}

export class RateLimiter {
  constructor(config) {
    this.enabled = config.get('rate_limit.enabled') === true;
    this.maxRequests = config.get('rate_limit.max_requests');
    this.windowSeconds = config.get('rate_limit.window_seconds');
    this.directory = path.join(config.get('storage.cache_directoryResolved'), 'ratelimit');
  }

  /** Fixed-window consume. Throws RateLimitException when over the limit. */
  consume(key) {
    if (!this.enabled) return;
    const file = path.join(this.directory, `${sha256Hex(key)}.json`);
    const now = Math.floor(Date.now() / 1000);
    const windowStart = Math.floor(now / this.windowSeconds) * this.windowSeconds;
    let record = readFileJsonSafe(file);
    if (!record || typeof record.window_start !== 'number' || typeof record.count !== 'number' || record.window_start !== windowStart) {
      record = { window_start: windowStart, count: 0 };
    }
    if (record.count >= this.maxRequests) {
      const retryAfter = windowStart + this.windowSeconds - now;
      throw new RateLimitException('Rate limit exceeded. Retry later.', Math.max(1, retryAfter));
    }
    record.count += 1;
    try { writeFileJsonAtomic(file, record, 0o600); } catch { /* best effort */ }
  }
}

const SESSION_ID_RE = /^[0-9a-f]{32,96}$/;

export class SessionStore {
  constructor(config) {
    this.directory = path.join(config.get('storage.cache_directoryResolved'), 'sessions');
    this.ttlSeconds = config.get('mcp.session_ttl_seconds');
    try { fs.mkdirSync(this.directory, { recursive: true }); } catch { /* created lazily */ }
  }

  static validId(id) {
    return typeof id === 'string' && SESSION_ID_RE.test(id);
  }

  create(tokenId, protocolVersion, clientInfo) {
    const id = crypto.randomBytes(24).toString('hex'); // 48 lowercase hex chars
    const now = Date.now();
    const record = {
      id,
      token_id: tokenId,
      protocol_version: protocolVersion,
      client_info: clientInfo ?? {},
      created_at: now,
      last_seen: now,
      expires_at: now + this.ttlSeconds * 1000,
    };
    writeFileJsonAtomic(this.fileFor(id), record, 0o600);
    return record;
  }

  fileFor(id) { return path.join(this.directory, `${sha256Hex(id)}.json`); }

  /** Look up a session; requires ownership by tokenId. Refreshes sliding expiry. */
  get(sessionId, tokenId) {
    if (!SessionStore.validId(sessionId)) return null;
    const file = this.fileFor(sessionId);
    const record = readFileJsonSafe(file);
    if (!record || record.id !== sessionId) return null;
    if (Date.now() >= record.expires_at) {
      try { fs.unlinkSync(file); } catch { /* ok */ }
      return null;
    }
    if (record.token_id !== tokenId) return null;
    record.last_seen = Date.now();
    record.expires_at = record.last_seen + this.ttlSeconds * 1000;
    try { writeFileJsonAtomic(file, record, 0o600); } catch { /* ok */ }
    return record;
  }

  delete(sessionId) {
    try { fs.unlinkSync(this.fileFor(sessionId)); return true; } catch { return false; }
  }

  cleanup() {
    let removed = 0;
    let entries;
    try { entries = fs.readdirSync(this.directory); } catch { return 0; }
    for (const name of entries) {
      if (!name.endsWith('.json')) continue;
      const file = path.join(this.directory, name);
      const record = readFileJsonSafe(file);
      if (!record || typeof record.expires_at !== 'number' || Date.now() >= record.expires_at) {
        try { fs.unlinkSync(file); removed++; } catch { /* ok */ }
      }
    }
    return removed;
  }
}

export class SecurityValidator {
  constructor(config) {
    this.config = config;
    this.requireHttps = config.get('security.require_https') === true;
    this.trustProxy = config.get('security.trust_proxy_headers') === true;
    this.allowedHosts = (config.get('security.allowed_hosts', []) || []).map((h) => h.toLowerCase());
    this.allowedOrigins = (config.get('mcp.allowed_origins', []) || []).map((o) => o.toLowerCase());
  }

  clientIp(request) {
    if (this.trustProxy) {
      const forwarded = request.header('x-forwarded-for');
      if (forwarded) {
        const first = forwarded.split(',')[0].trim();
        if (/^[0-9a-fA-F.:]+$/.test(first)) return first;
      }
    }
    return request.ip ?? null;
  }

  clientSummary(request) {
    return {
      ip: this.clientIp(request),
      user_agent: (request.header('user-agent') ?? '').slice(0, 200) || null,
    };
  }

  isHttps(request) {
    if (request.secure) return true;
    if (this.trustProxy) {
      const proto = (request.header('x-forwarded-proto') ?? '').split(',')[0].trim().toLowerCase();
      if (proto === 'https') return true;
    }
    return false;
  }

  /** Full validation for MCP requests: Host, Origin, HTTPS. */
  validate(request) {
    this.validateHostAndHttps(request);
    const origin = request.header('origin');
    if (origin !== null && origin !== undefined && origin !== '') {
      const normalized = origin.trim().replace(/\/$/, '').toLowerCase();
      if (!this.allowedOrigins.includes(normalized)) {
        throw new SecurityException('Forbidden: Origin is not allowed.');
      }
    }
  }

  /** Host allow-list + HTTPS enforcement (used by /mcp and /config-mcp). */
  validateHostAndHttps(request) {
    const host = request.header('host');
    if (this.allowedHosts.length > 0) {
      if (!host) throw new SecurityException('Bad Request: Host header is missing.');
      const normalized = host.trim().toLowerCase();
      if (!this.allowedHosts.includes(normalized)) {
        throw new SecurityException('Forbidden: Host is not allowed.');
      }
    }
    if (this.requireHttps && !this.isHttps(request)) {
      throw new SecurityException('Forbidden: HTTPS is required.');
    }
  }
}

/** Password hashing for the /config-mcp admin UI (scrypt). */
export function hashPassword(password) {
  const N = 16384, r = 8, p = 1;
  const salt = crypto.randomBytes(16);
  const hash = crypto.scryptSync(password, salt, 32, { N, r, p });
  return `scrypt$${N}$${r}$${p}$${salt.toString('hex')}$${hash.toString('hex')}`;
}

export function verifyPassword(password, digest) {
  if (typeof digest !== 'string') return false;
  const match = /^scrypt\$(\d+)\$(\d+)\$(\d+)\$([0-9a-f]{32})\$([0-9a-f]{64})$/.exec(digest);
  if (!match) return false;
  const [, n, r, p, saltHex, hashHex] = match;
  const expected = Buffer.from(hashHex, 'hex');
  const actual = crypto.scryptSync(password, Buffer.from(saltHex, 'hex'), 32, {
    N: parseInt(n, 10), r: parseInt(r, 10), p: parseInt(p, 10), maxmem: 64 * 1024 * 1024,
  });
  return crypto.timingSafeEqual(expected, actual);
}

export { ConfigError, MODERN_VERSION };
