/**
 * /config-mcp administrator UI: sign-in, raw JSON configuration editor with
 * validated atomic saves, and administrator password change. Own cookie/CSRF
 * session flow, server-side sessions under storage/cache/config-ui-sessions,
 * strict output hardening, login rate limiting.
 */
import fs from 'node:fs';
import path from 'node:path';
import crypto from 'node:crypto';
import { HttpResponse } from './core/http.js';
import { verifyPassword, hashPassword, sha256Hex } from './security.js';
import { loadConfig } from './config.js';
import { ConfigError } from './errors.js';
import { RateLimitException } from './errors.js';

const CSP = "default-src 'none'; style-src 'unsafe-inline'; img-src 'none'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'";
const BASE_HEADERS = {
  'Cache-Control': 'no-store, max-age=0',
  Pragma: 'no-cache',
  'X-Content-Type-Options': 'nosniff',
  'X-Frame-Options': 'DENY',
  'Referrer-Policy': 'no-referrer',
  'X-Robots-Tag': 'noindex, nofollow',
  'Cross-Origin-Resource-Policy': 'same-origin',
  'Content-Security-Policy': CSP,
};

function escapeHtml(value) {
  return String(value ?? '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#39;');
}

function parseCookies(header) {
  const cookies = {};
  for (const part of String(header ?? '').split(';')) {
    const index = part.indexOf('=');
    if (index === -1) continue;
    cookies[part.slice(0, index).trim()] = part.slice(index + 1).trim();
  }
  return cookies;
}

function parseForm(body) {
  const params = new URLSearchParams(body ?? '');
  const out = {};
  for (const [key, value] of params) out[key] = value;
  return out;
}

function readJsonFile(file) {
  try { return fs.readFileSync(file, 'utf8'); } catch { return null; }
}

function writeFileAtomic(file, content, mode = 0o600) {
  const dir = path.dirname(file);
  const tmp = path.join(dir, `.tmp-${process.pid}-${crypto.randomBytes(4).toString('hex')}`);
  try {
    const previousMode = (() => { try { return fs.statSync(file).mode & 0o777; } catch { return mode; } })();
    fs.writeFileSync(tmp, content, { mode: previousMode });
    fs.renameSync(tmp, file);
    return true;
  } finally {
    try { fs.unlinkSync(tmp); } catch { /* already renamed */ }
  }
}

export class ConfigUiController {
  constructor(config, audit, logger, rateLimiter, validator, onConfigChanged = null) {
    this.config = config;
    this.audit = audit;
    this.logger = logger;
    this.rateLimiter = rateLimiter;
    this.validator = validator;
    this.onConfigChanged = onConfigChanged;
    this.sessionsDirectory = path.join(config.get('storage.cache_directoryResolved'), 'config-ui-sessions');
    try { fs.mkdirSync(this.sessionsDirectory, { recursive: true }); } catch { /* ok */ }
  }

  fileFor(id) { return path.join(this.sessionsDirectory, `${sha256Hex(id)}.json`); }

  readSession(id) {
    if (typeof id !== 'string' || !/^[0-9a-f]{64}$/.test(id)) return null;
    let record;
    try { record = JSON.parse(fs.readFileSync(this.fileFor(id), 'utf8')); } catch { return null; }
    if (!record || typeof record !== 'object' || typeof record.expires_at !== 'number' || Date.now() >= record.expires_at) {
      this.destroySession(id);
      return null;
    }
    // Invalidate sessions created under a different admin password hash.
    const fingerprint = sha256Hex(String(this.config.get('admin.password_hash', '')));
    if (record.credential !== fingerprint) {
      this.destroySession(id);
      return null;
    }
    return record;
  }

  createSession() {
    const id = crypto.randomBytes(32).toString('hex');
    const record = {
      csrf: crypto.randomBytes(16).toString('hex'),
      expires_at: Date.now() + 1800 * 1000,
      credential: sha256Hex(String(this.config.get('admin.password_hash', ''))),
    };
    fs.writeFileSync(this.fileFor(id), JSON.stringify(record), { mode: 0o600 });
    return { id, record };
  }

  destroySession(id) {
    if (typeof id !== 'string' || id === '') return;
    try { fs.unlinkSync(this.fileFor(id)); } catch { /* ok */ }
  }

  /** Validate the submitted raw config JSON and replace the file atomically. */
  validateAndReplace(rawJson) {
    const configPath = this.config.configPath;
    const dir = path.dirname(configPath);
    const tmp = path.join(dir, `.assistant-config.validate-${process.pid}-${crypto.randomBytes(4).toString('hex')}`);
    try {
      fs.writeFileSync(tmp, rawJson, { mode: 0o600 });
      loadConfig(tmp, this.config.projectRoot); // full validation on the temp file
      const previousMode = (() => { try { return fs.statSync(configPath).mode & 0o777; } catch { return 0o600; } })();
      fs.renameSync(tmp, configPath);
      try { fs.chmodSync(configPath, previousMode); } catch { /* ok */ }
      return null;
    } catch (err) {
      if (err instanceof ConfigError) return err.message;
      return `Configuration validation failed: ${err.message}`;
    } finally {
      try { fs.unlinkSync(tmp); } catch { /* ok */ }
    }
  }

  handle(request) {
    try {
      return this.handleInner(request);
    } catch (err) {
      this.logger.error('http.unhandled_exception', { message: err?.message, component: 'config_ui' });
      return HttpResponse.html('<h1>500 — Internal error</h1>', 500, BASE_HEADERS);
    }
  }

  handleInner(request) {
    try {
      this.validatorHostCheck(request);
    } catch (err) {
      return HttpResponse.html(`<h1>403 — Forbidden</h1><p>${escapeHtml(err.message)}</p>`, err.status ?? 403, BASE_HEADERS);
    }

    if (request.method !== 'GET' && request.method !== 'POST') {
      return HttpResponse.html('<h1>405 — Method not allowed</h1>', 405, { ...BASE_HEADERS, Allow: 'GET, POST' });
    }

    const cookies = parseCookies(request.header('cookie'));
    const adminCookie = cookies.assistant_config_admin ?? null;
    const session = adminCookie ? this.readSession(adminCookie) : null;

    if (request.method === 'GET') {
      if (session) return this.editorPage(request, session, null);
      return this.loginPage(request, null);
    }

    // POST: bounded body, form actions.
    if (Buffer.byteLength(request.body ?? '', 'utf8') > 4 * 1024 * 1024) {
      return HttpResponse.html('<h1>413 — Payload too large</h1>', 413, BASE_HEADERS);
    }
    const form = parseForm(request.body);
    const action = form.action ?? '';

    if (action === 'login') return this.handleLogin(request, form, cookies);
    if (action === 'logout') {
      if (!session || !this.csrfOk(session, form)) return this.forbidden('CSRF token mismatch.');
      this.destroySession(adminCookie);
      this.audit.record('config_ui.logout', { client: request.ip }, 'info');
      return this.loginPage(request, { message: 'Signed out.' });
    }
    if (action === 'save_config') {
      if (!session) return this.loginPage(request, { error: 'Session expired. Sign in again.' });
      if (!this.csrfOk(session, form)) {
        this.audit.record('config_ui.csrf_rejected', { client: request.ip }, 'warning');
        return this.forbidden('CSRF token mismatch.');
      }
      const rawJson = form.config ?? '';
      const error = this.validateAndReplace(rawJson);
      if (error !== null) {
        this.audit.record('config_ui.config_save_failed', { client: request.ip }, 'warning');
        return this.editorPage(request, session, error);
      }
      this.audit.record('config_ui.config_saved', { client: request.ip }, 'info');
      // Reload the whole server configuration in place (tools, auth, sessions).
      if (this.onConfigChanged) this.onConfigChanged();
      const fresh = this.config;
      const newHash = fresh.get('admin.password_hash', '');
      const sessionStillValid = this.readSession(adminCookie);
      if (!sessionStillValid) {
        this.audit.record('config_ui.session_revoked', { reason: 'password_hash_changed', client: request.ip }, 'info');
        return this.loginPage(request, { message: 'Configuration saved. The administrator password changed — sign in again.' });
      }
      return this.editorPage(request, sessionStillValid, { message: 'Configuration saved.' });
    }
    if (action === 'change_password') {
      if (!session) return this.loginPage(request, { error: 'Session expired. Sign in again.' });
      if (!this.csrfOk(session, form)) {
        this.audit.record('config_ui.csrf_rejected', { client: request.ip }, 'warning');
        return this.forbidden('CSRF token mismatch.');
      }
      return this.handlePasswordChange(request, form, adminCookie, session);
    }
    return HttpResponse.html('<h1>400 — Unknown action</h1>', 400, BASE_HEADERS);
  }

  validatorHostCheck(request) {
    this.validator.validateHostAndHttps(request);
  }

  csrfOk(session, form) {
    return typeof form._csrf === 'string' && form._csrf === session.csrf;
  }

  handleLogin(request, form, cookies) {
    // Login nonce CSRF: cookie must match the submitted hidden field.
    const nonceCookie = cookies.assistant_config_login ?? null;
    if (!nonceCookie || nonceCookie !== form._csrf) {
      this.audit.record('config_ui.login_csrf_rejected', { client: request.ip }, 'warning');
      return this.forbidden('CSRF token mismatch. Reload the sign-in page.');
    }
    try {
      this.rateLimiter.consume(`config_ui_login:${request.ip ?? 'unknown'}`);
    } catch (err) {
      if (err instanceof RateLimitException) {
        this.audit.record('config_ui.login_rate_limited', { client: request.ip }, 'warning');
        return HttpResponse.html(`<h1>429 — Too many requests</h1><p>Retry after ${err.retryAfter} seconds.</p>`, 429, {
          ...BASE_HEADERS, 'Retry-After': String(err.retryAfter),
        });
      }
      throw err;
    }
    const username = form.username ?? '';
    const password = form.password ?? '';
    const storedHash = this.config.get('admin.password_hash', '');
    const defaultMode = storedHash === '';
    const ok = username === 'admin' && (defaultMode ? password === 'admin' : verifyPassword(password, storedHash));
    if (!ok) {
      this.audit.record('config_ui.login_failed', { client: request.ip }, 'warning');
      return this.loginPage(request, { error: 'Invalid username or password.' });
    }
    const { id } = this.createSession();
    this.audit.record('config_ui.login_success', { client: request.ip, default_credentials: defaultMode }, 'info');
    const secure = this.config.get('security.require_https') === true ? '; Secure' : '';
    const response = this.editorPage(request, this.readSession(id), defaultMode
      ? { warning: 'You are signed in with the default password. Change it immediately below (Administrator password).' }
      : null);
    response.headers['Set-Cookie'] = `assistant_config_admin=${id}; Path=/; HttpOnly; SameSite=Strict${secure}; Max-Age=1800`;
    return response;
  }

  handlePasswordChange(request, form, adminCookie, session) {
    const current = form.current_password ?? '';
    const next = form.new_password ?? '';
    const confirm = form.confirm_password ?? '';
    const storedHash = this.config.get('admin.password_hash', '');
    const currentOk = storedHash === '' ? current === 'admin' : verifyPassword(current, storedHash);
    if (!currentOk) {
      this.audit.record('config_ui.password_change_failed', { reason: 'wrong_current_password', client: request.ip }, 'warning');
      return this.editorPage(request, session, { error: 'Current password is incorrect.' });
    }
    if (next !== confirm) {
      this.audit.record('config_ui.password_change_failed', { reason: 'confirmation_mismatch', client: request.ip }, 'warning');
      return this.editorPage(request, session, { error: 'New password and confirmation do not match.' });
    }
    const bytes = Buffer.byteLength(next, 'utf8');
    if (bytes < 8 || bytes > 72) {
      this.audit.record('config_ui.password_change_failed', { reason: 'length', client: request.ip }, 'warning');
      return this.editorPage(request, session, { error: 'New password must be 8-72 bytes.' });
    }
    if (next === 'admin' || next === current) {
      this.audit.record('config_ui.password_change_failed', { reason: 'rejected_value', client: request.ip }, 'warning');
      return this.editorPage(request, session, { error: 'New password must differ from "admin" and from the current password.' });
    }
    const digest = hashPassword(next);
    const raw = readJsonFile(this.config.configPath);
    if (raw === null) {
      return this.editorPage(request, session, { error: 'Configuration file is not writable; password not changed.' });
    }
    let parsed;
    try { parsed = JSON.parse(raw); } catch {
      return this.editorPage(request, session, { error: 'Configuration file is not valid JSON; password not changed.' });
    }
    parsed.admin = parsed.admin && typeof parsed.admin === 'object' ? parsed.admin : {};
    parsed.admin.password_hash = digest;
    const error = this.validateAndReplace(JSON.stringify(parsed, null, 2) + '\n');
    if (error !== null) {
      this.audit.record('config_ui.password_change_failed', { reason: 'save_failed', client: request.ip }, 'warning');
      return this.editorPage(request, session, { error: `Password not saved: ${error}` });
    }
    this.destroySession(adminCookie);
    this.audit.record('config_ui.password_changed', { client: request.ip }, 'info');
    const response = this.loginPage(request, { message: 'Administrator password changed. Sign in with the new password.' });
    response.headers['Set-Cookie'] = 'assistant_config_admin=; Path=/; HttpOnly; SameSite=Strict; Max-Age=0';
    return response;
  }

  loginPage(request, flash) {
    const nonce = crypto.randomBytes(16).toString('hex');
    const secure = this.config.get('security.require_https') === true ? '; Secure' : '';
    const defaultWarning = this.config.get('admin.password_hash', '') === ''
      ? '<div class="warning">Security warning: the default password (admin / admin) is active. Sign in and change it immediately.</div>'
      : '';
    const flashHtml = flash?.error ? `<div class="error">${escapeHtml(flash.error)}</div>`
      : flash?.message ? `<div class="notice">${escapeHtml(flash.message)}</div>` : '';
    const html = `<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>P3A MCP — Configuration sign-in</title>
<style>body{font-family:system-ui,sans-serif;background:#0f172a;color:#e2e8f0;display:flex;justify-content:center;padding:2rem}main{max-width:26rem;width:100%}h1{font-size:1.25rem}form{background:#1e293b;border-radius:.75rem;padding:1.5rem;display:grid;gap:.75rem}input{padding:.5rem;border-radius:.375rem;border:1px solid #475569;background:#0f172a;color:#e2e8f0;width:100%;box-sizing:border-box}button{padding:.6rem;border:0;border-radius:.375rem;background:#38bdf8;color:#0f172a;font-weight:600;cursor:pointer}.warning{background:#7f1d1d;padding:.75rem;border-radius:.375rem;font-size:.9rem}.error{background:#450a0a;color:#fecaca;padding:.75rem;border-radius:.375rem;font-size:.9rem}.notice{background:#14532d;padding:.75rem;border-radius:.375rem;font-size:.9rem}label{font-size:.85rem;color:#94a3b8}</style></head>
<body><main><h1>P3A MCP — Administrator sign-in</h1>${defaultWarning}${flashHtml}
<form method="post" action="/config-mcp">
<input type="hidden" name="action" value="login">
<input type="hidden" name="_csrf" value="${escapeHtml(nonce)}">
<label for="username">Username</label><input id="username" name="username" autocomplete="username" required>
<label for="password">Password</label><input id="password" name="password" type="password" autocomplete="current-password" required>
<button type="submit">Sign in</button></form></main></body></html>`;
    const response = HttpResponse.html(html, 200, BASE_HEADERS);
    response.headers['Set-Cookie'] = `assistant_config_login=${nonce}; Path=/config-mcp; HttpOnly; SameSite=Strict${secure}; Max-Age=600`;
    return response;
  }

  editorPage(request, session, flash) {
    if (!session) return this.loginPage(request, { error: 'Session expired. Sign in again.' });
    const raw = readJsonFile(this.config.configPath) ?? '{}';
    const defaultWarning = this.config.get('admin.password_hash', '') === ''
      ? '<div class="warning">Security warning: the default administrator password is active — change it below.</div>'
      : '';
    const flashHtml = flash?.error ? `<div class="error">${escapeHtml(flash.error)}</div>`
      : flash?.warning ? `<div class="warning">${escapeHtml(flash.warning)}</div>`
      : flash?.message ? `<div class="notice">${escapeHtml(flash.message)}</div>` : '';
    const html = `<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>P3A MCP — Configuration</title>
<style>body{font-family:system-ui,sans-serif;background:#0f172a;color:#e2e8f0;padding:1.5rem}main{max-width:60rem;margin:0 auto}h1{font-size:1.25rem}h2{font-size:1.05rem;margin-top:2rem}textarea{width:100%;min-height:28rem;background:#0f172a;color:#e2e8f0;border:1px solid #475569;border-radius:.5rem;padding:.75rem;font-family:ui-monospace,monospace;font-size:.85rem;box-sizing:border-box}form{background:#1e293b;border-radius:.75rem;padding:1.25rem;margin-bottom:1.5rem}input{padding:.45rem;border-radius:.375rem;border:1px solid #475569;background:#0f172a;color:#e2e8f0;width:100%;box-sizing:border-box}button{padding:.55rem .9rem;border:0;border-radius:.375rem;background:#38bdf8;color:#0f172a;font-weight:600;cursor:pointer}button.danger{background:#f87171}.warning{background:#7f1d1d;padding:.75rem;border-radius:.375rem;font-size:.9rem}.error{background:#450a0a;color:#fecaca;padding:.75rem;border-radius:.375rem;font-size:.9rem}.notice{background:#14532d;padding:.75rem;border-radius:.375rem;font-size:.9rem}label{font-size:.85rem;color:#94a3b8;display:block;margin-top:.5rem}.grid{display:grid;gap:.75rem;grid-template-columns:1fr 1fr}@media(max-width:640px){.grid{grid-template-columns:1fr}}</style></head>
<body><main><h1>P3A MCP — Configuration editor</h1>${defaultWarning}${flashHtml}
<h2>Raw configuration (.assistant-config)</h2>
<form method="post" action="/config-mcp">
<input type="hidden" name="action" value="save_config">
<input type="hidden" name="_csrf" value="${escapeHtml(session.csrf)}">
<textarea name="config" spellcheck="false">${escapeHtml(raw)}</textarea>
<p><button type="submit">Save configuration</button> <a href="/config-mcp" style="color:#38bdf8">Reload</a></p>
</form>
<h2>Administrator password</h2>
<form method="post" action="/config-mcp">
<input type="hidden" name="action" value="change_password">
<input type="hidden" name="_csrf" value="${escapeHtml(session.csrf)}">
<div class="grid">
<div><label for="current_password">Current password</label><input id="current_password" name="current_password" type="password" required></div>
<div></div>
<div><label for="new_password">New password (8-72 bytes)</label><input id="new_password" name="new_password" type="password" required></div>
<div><label for="confirm_password">Confirm new password</label><input id="confirm_password" name="confirm_password" type="password" required></div>
</div>
<p><button type="submit">Change password</button></p></form>
<form method="post" action="/config-mcp">
<input type="hidden" name="action" value="logout">
<input type="hidden" name="_csrf" value="${escapeHtml(session.csrf)}">
<button type="submit" class="danger">Sign out</button></form>
</main></body></html>`;
    return HttpResponse.html(html, 200, BASE_HEADERS);
  }

  forbidden(message) {
    return HttpResponse.html(`<h1>403 — Forbidden</h1><p>${escapeHtml(message)}</p>`, 403, BASE_HEADERS);
  }
}
