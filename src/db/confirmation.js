/**
 * ConfirmationManager: two-phase confirmation for destructive database
 * operations. Records live under storage/cache/dbconfirmations/, are
 * HMAC-SHA256-signed over operation_id|challenge|operation using
 * database.secret (or a derived fallback), single-use and token-bound.
 */
import fs from 'node:fs';
import path from 'node:path';
import crypto from 'node:crypto';
import { ValidationException, DatabaseException } from '../errors.js';
import { sha256Hex } from '../security.js';

function isoTime(ms) {
  return new Date(ms).toISOString().replace(/\.\d{3}Z$/, '+00:00');
}

export class ConfirmationManager {
  constructor(config, audit) {
    this.config = config;
    this.audit = audit;
    this.directory = path.join(config.get('storage.cache_directoryResolved'), 'dbconfirmations');
    this.ttlSeconds = config.get('database.confirmation_ttl_seconds');
    try { fs.mkdirSync(this.directory, { recursive: true }); } catch { /* created lazily */ }
  }

  hmacKey() {
    const secret = this.config.get('database.secret', '');
    if (secret && secret !== '') return crypto.createHash('sha256').update(`confirm:${secret}`).digest();
    // Derived fallback: NOT portable across hosts/clusters.
    const tokens = (this.config.get('auth.tokens', []) ?? []).map((t) => t.token_sha256).join('|');
    return crypto.createHash('sha256')
      .update(`derived:${tokens}:${this.config.get('storage.cache_directoryResolved')}`)
      .digest();
  }

  sign(operationId, challenge, operation) {
    return crypto.createHmac('sha256', this.hmacKey())
      .update(`${operationId}|${challenge}|${JSON.stringify(operation)}`)
      .digest('hex');
  }

  verify(operationId, challenge, operation, hmac) {
    const expected = this.sign(operationId, challenge, operation);
    const hmacText = String(hmac ?? '');
    if (!/^[0-9a-f]{64}$/.test(hmacText)) return false;
    const a = Buffer.from(expected, 'hex');
    const b = Buffer.from(hmacText, 'hex');
    return crypto.timingSafeEqual(a, b);
  }

  /** Create a frozen confirmation record. Returns {operation_id, challenge, ...}. */
  prepare(tokenId, operation) {
    const operationId = crypto.randomBytes(16).toString('hex');
    const challenge = crypto.randomBytes(24).toString('hex');
    const now = Date.now();
    const record = {
      operation_id: operationId,
      token_id: tokenId,
      challenge,
      operation,
      hmac: this.sign(operationId, challenge, operation),
      created_at: now,
      expires_at: now + this.ttlSeconds * 1000,
    };
    fs.writeFileSync(path.join(this.directory, `${sha256Hex(operationId)}.json`), JSON.stringify(record), { mode: 0o600 });
    this.audit.record('db.confirmation.created', {
      token_id: tokenId,
      operation_id: operationId,
      operation: operation.operation ?? null,
      connection: operation.connection ?? null,
      table: operation.table ?? null,
      expires_at: isoTime(record.expires_at),
    }, 'info');
    return {
      confirmation_required: true,
      operation_id: operationId,
      challenge,
      expires_at: isoTime(record.expires_at),
      expires_in_seconds: this.ttlSeconds,
      preview: operation.preview ?? {},
      instruction: 'Present this preview to the user and ask for explicit approval. Only call db_confirm_operation after the user approves; the challenge is single-use and expires.',
    };
  }

  fileFor(operationId) {
    return path.join(this.directory, `${sha256Hex(String(operationId))}.json`);
  }

  /** Burn (delete) a pending record. */
  burn(operationId) {
    try { fs.unlinkSync(this.fileFor(operationId)); } catch { /* ok */ }
  }

  /**
   * Validate and claim a pending record (single-use: deleted before return).
   * reason is null on success, otherwise a rejection reason string.
   */
  claim(operationId, challenge, tokenId) {
    if (typeof operationId !== 'string' || !/^[0-9a-f]{32}$/.test(operationId)) {
      return { reason: 'unknown_operation' };
    }
    const file = this.fileFor(operationId);
    let record;
    try {
      record = JSON.parse(fs.readFileSync(file, 'utf8'));
    } catch {
      this.burn(operationId);
      return { reason: 'unknown_operation' };
    }
    if (!record || typeof record !== 'object' || record.operation_id !== operationId
      || typeof record.operation !== 'object' || record.operation === null
      || typeof record.hmac !== 'string') {
      this.burn(operationId);
      return { reason: 'tampered' };
    }
    if (record.token_id !== tokenId) {
      this.burn(operationId);
      return { reason: 'foreign_operation' };
    }
    if (Date.now() >= record.expires_at) {
      this.burn(operationId);
      return { reason: 'expired' };
    }
    if (!this.verify(operationId, record.challenge, record.operation, record.hmac)) {
      this.burn(operationId);
      return { reason: 'tampered' };
    }
    if (typeof challenge !== 'string' || challenge.length < 32 || challenge.length > 96 || challenge !== record.challenge) {
      this.burn(operationId);
      return { reason: 'invalid_challenge' };
    }
    // Claim: delete before execution (single-use).
    this.burn(operationId);
    return { reason: null, record };
  }

  cancel(operationId, tokenId) {
    if (typeof operationId !== 'string' || !/^[0-9a-f]{32}$/.test(operationId)) {
      return false;
    }
    const file = this.fileFor(operationId);
    let record;
    try {
      record = JSON.parse(fs.readFileSync(file, 'utf8'));
    } catch {
      this.burn(operationId);
      return false;
    }
    if (!record || record.operation_id !== operationId || record.token_id !== tokenId) {
      if (record && record.operation_id === operationId && record.token_id === tokenId) this.burn(operationId);
      return false;
    }
    if (!this.verify(operationId, record.challenge, record.operation, record.hmac)) {
      this.burn(operationId);
      return false;
    }
    this.burn(operationId);
    this.audit.record('db.confirmation.rejected', {
      token_id: tokenId,
      operation_id: operationId,
      reason: 'cancelled_by_user',
    }, 'info');
    return true;
  }
}
