/**
 * JSON-lines logging with size-based rotation, retention pruning and
 * recursive redaction. Channels: app.log (operational), audit.log (security).
 */
import fs from 'node:fs';
import path from 'node:path';
import { AssistantError } from './errors.js';

const LEVELS = { debug: 10, info: 20, warning: 30, error: 40 };
const REDACT_KEY_RE = /token(?!_id)|authorization|password|secret|content|body/i;
const SENSITIVE_ARG_KEYS = new Set([
  'content', 'new_content', 'old_text', 'new_text', 'replacement', 'search', 'replace',
  'data', 'text', 'token', 'password', 'secret', 'authorization', 'source', 'body',
  'patch', 'params', 'values', 'where', 'filters', 'sql', 'statement', 'challenge',
  'query', 'columns', 'order_by', 'directives',
]);

function isoStamp(date) {
  return date.toISOString().replace(/\.\d{3}Z$/, '+00:00');
}

export class Logger {
  constructor(config) {
    this.enabled = config.get('logging.enabled') === true;
    this.level = LEVELS[config.get('logging.level', 'info')] ?? 20;
    this.directory = config.get('logging.directoryResolved');
    this.maxFileBytes = config.get('logging.max_file_bytes');
    this.maxFiles = config.get('logging.max_files');
    this.retentionDays = config.get('logging.retention_days');
    this.appLog = path.join(this.directory ?? '', 'app.log');
    this.auditLog = path.join(this.directory ?? '', 'audit.log');
    this._lastPrune = 0;
  }

  shouldLog(level) {
    return this.enabled && (LEVELS[level] ?? 20) >= this.level;
  }

  log(channelFile, level, event, context = {}) {
    if (!this.shouldLog(level)) return;
    const record = {
      timestamp: isoStamp(new Date()),
      level,
      event,
      context: this.redact(context),
    };
    let line = JSON.stringify(record);
    // Drop records that cannot serialize (circular etc.)
    if (line === undefined) line = JSON.stringify({ timestamp: isoStamp(new Date()), level, event, context: { serialization: 'failed' } });
    try {
      this.writeRotating(channelFile, line + '\n');
      this.maybePrune();
    } catch {
      // Logging must never break request handling.
    }
  }

  writeRotating(file, line) {
    let size = 0;
    try { size = fs.statSync(file).size; } catch { /* new file */ }
    if (size + Buffer.byteLength(line) > this.maxFileBytes) this.rotate(file);
    fs.appendFileSync(file, line, 'utf8');
  }

  rotate(file) {
    if (this.maxFiles <= 1) {
      try { fs.unlinkSync(file); } catch { /* ok */ }
      return;
    }
    const newest = `${file}.${this.maxFiles - 1}`;
    try { fs.unlinkSync(newest); } catch { /* ok */ }
    for (let i = this.maxFiles - 2; i >= 1; i--) {
      const from = `${file}.${i}`;
      const to = `${file}.${i + 1}`;
      try { fs.renameSync(from, to); } catch { /* ok */ }
    }
    try { fs.renameSync(file, `${file}.1`); } catch { /* ok */ }
  }

  maybePrune() {
    const now = Date.now();
    if (now - this._lastPrune < 60000) return; // occasional
    this._lastPrune = now;
    try {
      const entries = fs.readdirSync(this.directory ?? '/');
      const cutoff = now - this.retentionDays * 86400000;
      for (const name of entries) {
        const match = /^(app|audit)\.log\.\d+$/.exec(name);
        if (!match) continue;
        const full = path.join(this.directory, name);
        try {
          if (fs.statSync(full).mtimeMs < cutoff) fs.unlinkSync(full);
        } catch { /* ok */ }
      }
    } catch { /* ok */ }
  }

  redact(value, depth = 0) {
    if (depth > 6) return '[truncated]';
    if (typeof value === 'string') return clip(value);
    if (typeof value === 'number' || typeof value === 'boolean' || value === null) return value;
    if (value instanceof AssistantError || value instanceof Error) {
      return `${value.name}: ${clip(value.message, 300)}`;
    }
    if (Array.isArray(value)) return value.map((item) => this.redact(item, depth + 1));
    if (typeof value === 'object') {
      const out = {};
      for (const [key, item] of Object.entries(value)) {
        out[key] = REDACT_KEY_RE.test(key) && !this.isPreRedacted(item) ? '[redacted]' : this.redact(item, depth + 1);
      }
      return out;
    }
    return clip(String(value));
  }

  isPreRedacted(value) {
    return typeof value === 'string' && /^\[redacted \d+ bytes\]$/.test(value);
  }

  debug(event, context) { this.log(this.appLog, 'debug', event, context); }
  info(event, context) { this.log(this.appLog, 'info', event, context); }
  warning(event, context) { this.log(this.appLog, 'warning', event, context); }
  error(event, context) { this.log(this.appLog, 'error', event, context); }
}

function clip(value, max = 500) {
  if (typeof value !== 'string') return value;
  const bearer = value.replace(/Bearer\s+\S+/gi, 'Bearer [redacted]');
  if (Buffer.byteLength(bearer, 'utf8') <= max) return bearer;
  return Buffer.from(bearer, 'utf8').subarray(0, max).toString('utf8') + '\u2026';
}

export class AuditLogger {
  constructor(logger) {
    this.logger = logger;
  }

  record(event, context = {}, level = 'info') {
    this.logger.log(this.logger.auditLog, level, event, context);
  }

  /** Summarize tool arguments for audit logging (values redacted, keys preserved). */
  summarizeArguments(args) {
    if (args === null || typeof args !== 'object') return {};
    const out = {};
    let count = 0;
    for (const [key, value] of Object.entries(args)) {
      if (count >= 12) { out.more = true; break; }
      count++;
      out[key] = summarizeValue(key, value, 0);
    }
    return out;
  }

  clientSummary(client) {
    return client ?? { ip: null, user_agent: null };
  }
}

function summarizeValue(key, value, depth) {
  if (value === null || value === undefined) return value === undefined ? null : value;
  if (typeof value === 'string') {
    if (SENSITIVE_ARG_KEYS.has(key)) return `[redacted ${Buffer.byteLength(value, 'utf8')} bytes]`;
    return value.length > 160 ? value.slice(0, 160) + '\u2026' : value;
  }
  if (typeof value === 'number' || typeof value === 'boolean') return value;
  if (Array.isArray(value)) {
    if (SENSITIVE_ARG_KEYS.has(key)) return `[redacted array of ${value.length} items]`;
    if (depth >= 2) return '[array]';
    return value.slice(0, 12).map((item) => summarizeValue('', item, depth + 1));
  }
  if (typeof value === 'object') {
    if (SENSITIVE_ARG_KEYS.has(key)) return `[redacted object with ${Object.keys(value).length} keys]`;
    if (depth >= 2) return '[object]';
    const out = {};
    for (const [k, v] of Object.entries(value).slice(0, 12)) out[k] = summarizeValue(k, v, depth + 1);
    return out;
  }
  return String(value);
}
