# Deployment Guide

Target environment: Linux shared hosting or a small VPS running PHP 8.3+ behind Apache, LiteSpeed, or Nginx. The application is plain PHP files with no Composer or build step.

## 1. Files and directory layout

Upload the project outside the web root when possible:

```
/home/USERNAME/p3a/                       <- project root (not web-accessible)
  public/                                 <- document root (web-accessible)
  src/ bin/ storage/ tests/ docs/ ...     <- not web-accessible
  .assistant-config                       <- secrets/config, not web-accessible
/home/USERNAME/private/assistant-workspace/   <- workspace root (not web-accessible)
```

Recommended ownership and permissions (adjust the group to your host's PHP user, e.g. `www-data`, `apache`, or your cPanel user):

```bash
# Code: readable by the web server, not writable
find /home/USERNAME/p3a -type d -exec chmod 755 {} \;
find /home/USERNAME/p3a -type f -exec chmod 644 {} \;
chmod 755 /home/USERNAME/p3a/bin/assistant.php

# Configuration: readable only by owner/PHP user
chmod 600 /home/USERNAME/p3a/.assistant-config

# Runtime directories: writable by the PHP user
mkdir -p /home/USERNAME/p3a/storage/cache /home/USERNAME/p3a/storage/logs /home/USERNAME/p3a/storage/exports
chmod 750 /home/USERNAME/p3a/storage /home/USERNAME/p3a/storage/cache /home/USERNAME/p3a/storage/logs /home/USERNAME/p3a/storage/exports

# Workspace: writable by the PHP user, private
mkdir -p /home/USERNAME/private/assistant-workspace
chmod 750 /home/USERNAME/private /home/USERNAME/private/assistant-workspace
```

On shared hosting the PHP process usually runs as your account user, so standard ownership is sufficient. If PHP-FPM runs as a different user, grant group ownership/write access to `storage/` and the workspace (for example `chown -R USERNAME:www-data storage workspace` with `chmod 770`), or ask the host for the correct ownership model. Verify with:

```bash
sudo -u www-data php /home/USERNAME/p3a/bin/assistant.php doctor --config=/home/USERNAME/p3a/.assistant-config
```

**Configuration editing from `/config-mcp`:** saving configuration or changing the administrator password from the web UI uses a temporary file in the configuration file's directory and atomically replaces `.assistant-config`. That directory must be writable by the PHP user. To keep the project code read-only, put the configuration in its own private writable directory outside the web root and point PHP at it with the `ASSISTANT_CONFIG_PATH` environment variable:

```bash
mkdir -p /home/USERNAME/private/p3a-config
chmod 750 /home/USERNAME/private/p3a-config
cp .assistant-config.example /home/USERNAME/private/p3a-config/.assistant-config
chmod 600 /home/USERNAME/private/p3a-config/.assistant-config
# Then set ASSISTANT_CONFIG_PATH=/home/USERNAME/private/p3a-config/.assistant-config
# in the web server / PHP-FPM environment (and use --config= for CLI commands).
```

Requiring the PHP user to own/write `/home/USERNAME/private/p3a-config` (`chown USERNAME:www-data`, `chmod 750`) is safer than making the project root writable. If the config stays in the project root, make only that file and its directory writable for UI saves (the directory write bit is required for `rename()` of the temporary file); otherwise keep them read-only and edit via CLI/File Manager, accepting that `/config-mcp` saves return an error page.

## 2. Create the configuration and token

```bash
cd /home/USERNAME/p3a
cp .assistant-config.example .assistant-config
```

Edit `.assistant-config`:

1. Set `workspace.root` to the absolute workspace path, e.g. `/home/USERNAME/private/assistant-workspace`.
2. Generate a token and paste the `config_entry` into `auth.tokens` (remove the placeholder entry):

```bash
php bin/assistant.php token:generate --id=primary-agent --scopes=read,write --json
```

3. Review `permissions` (example: `read` + `write`, `delete` and `archive` disabled), nested `permissions.database.*` / `permissions.server_info.*` switches, and `security.require_https` (`true` in production).
4. Set the `/config-mcp` administrator password. `admin.password_hash` is empty in the example, which activates the built-in default login `admin` / `admin` and a persistent warning; either sign in at `https://assistant.example.com/config-mcp` and change it immediately, or pre-populate `admin.password_hash` with a `password_hash()` digest (plaintext is rejected). Changing it invalidates existing admin sessions.
5. Optionally set `security.allowed_hosts` to `["assistant.example.com"]` once you know the exact host clients will use (this also applies to `/config-mcp`).
6. Keep `${ENV:...}` placeholders in mind: the web server/PHP-FPM environment and the CLI environment must define those variables if you use them. The `/config-mcp` editor preserves placeholders in the raw file and never writes resolved env values back.
7. **Optional database module:** leave `modules.database=false` / `database.enabled=false` (the example default) if unused. To enable it:
   - Confirm `ext-pdo` plus `pdo_mysql`/`pdo_mariadb` and/or `pdo_sqlite` are loaded (cPanel → Select PHP Version → Extensions, or install `php8.3-mysql`/`php8.3-sqlite3`); `doctor` checks this.
   - Set `modules.database=true`, `database.enabled=true` (keep `permissions.database.enabled=true`, its default) and define least-privilege `database.connections.<name>` entries (allowlisted names; `driver` one of `mysql`, `maria`, `sqlite`). Provide username/password through `${ENV:ASSISTANT_DB_USER}` / `${ENV:ASSISTANT_DB_PASSWORD}` in the web/PHP-FPM environment (not committed to the config, and never returned by tools or logs).
   - Set `database.secret` to a long random value (for example via `${ENV:ASSISTANT_DB_SECRET}`). It signs pending confirmation records; without it a key derived from token hashes and the cache path is used.
   - Make sure `database.export_directory` (default `storage/exports`, resolved from the project root, or an absolute path outside the web root) is creatable/writable by the PHP user. Exports are never served over HTTP.
   - Pending confirmations live under `storage/cache/dbconfirmations/` (protected and **not** served); no extra directory is needed.
   - Use least-privilege database accounts at the server level too: the SQL classifier is a pre-filter, not a substitute for database grants. Start with a `readonly` connection and `db_read` tokens, and grant `db_write`/`db_delete`/`db_schema`/`db_export`/`db_drop` only as needed (`permissions.database.drop` and per-connection `drop` default to `false`). Prefer a dedicated token for destructive operations; `database.require_confirmation_for_destructive=true` keeps write-class `db_execute_query` statements confirmation-gated and destructive statements always require confirmation.
   - No MySQL/MariaDB client binary is needed on the host: the module uses PDO only (supports TCP and local socket/host as configured; no shell tools).

Validate:

```bash
php bin/assistant.php doctor
php bin/assistant.php tools:list
```

`doctor` must exit 0. A `[WARN] security.https: HTTPS is NOT required` entry means `require_https` is `false` — acceptable only for local development. A `[WARN] admin.password` entry means the default `/config-mcp` login `admin` / `admin` is still active; sign in and change it. A `[WARN] permissions.token-coverage` entry means one or more `permissions.*` (including enabled `permissions.database.*` scopes) are enabled but no token's scopes can satisfy them; tools requiring the missing scope stay hidden for every token. Add the scope to a token (re-issuing the token entry in `auth.tokens`) or disable the permission. When the database module is enabled, `doctor` also reports `database.connections` (enabled count, read-only count, default and missing PDO drivers), `database.export_directory`, `database.secret` (a recommended warning when empty), `database.confirmations` (TTL/cache path) and `database.permissions`; `module.server_info` summarises diagnostics settings.

## 3. Web server configuration

### Option A — Apache / LiteSpeed with document root at `public/` (recommended)

Point the domain or subdomain document root to `/home/USERNAME/p3a/public` (in cPanel: **Domains → Document Root**; on a VPS: `DocumentRoot /home/USERNAME/p3a/public` in the VirtualHost).

The bundled `public/.htaccess` already:

- disables directory listing and sets `DirectoryIndex index.php`;
- forwards the `Authorization` header to PHP under CGI/FastCGI (`E=HTTP_AUTHORIZATION`);
- rewrites every non-file request (`/mcp`, `/health`, `/config-mcp`, `/`) to `index.php`;
- clears `X-Powered-By` when `mod_headers` is available.

Requirements: `AllowOverride All` (or at least `FileInfo Options=Indexes,MultiViews` and `AuthConfig`), `mod_rewrite` enabled. The base path is computed from `SCRIPT_NAME` and will be `/`, so clients use `https://assistant.example.com/mcp` and `https://assistant.example.com/health`.

Minimal VirtualHost:

```apache
<VirtualHost *:443>
    ServerName assistant.example.com
    DocumentRoot /home/USERNAME/p3a/public

    SSLEngine on
    SSLCertificateFile /etc/ssl/assistant.example.com/fullchain.pem
    SSLCertificateKeyFile /etc/ssl/assistant.example.com/privkey.pem

    <Directory /home/USERNAME/p3a/public>
        AllowOverride All
        Require all granted
    </Directory>

    ErrorLog ${APACHE_LOG_DIR}/assistant-error.log
    CustomLog ${APACHE_LOG_DIR}/assistant-access.log combined
</VirtualHost>
```

Keep HTTP (port 80) redirected to HTTPS. Ensure `mod_php` is off for this vhost if using PHP-FPM (`SetHandler proxy:unix:/run/php/php8.3-fpm.sock|fcgi://localhost`), or configure your host's PHP 8.3 handler (LiteSpeed/cPanel does this automatically).

#### cPanel / LiteSpeed shared-host walkthrough (subdomain)

For a host that only offers cPanel with a subdomain per app (no vhost edits, no root access):

1. **Upload**: place the project in a new folder inside the home directory — never inside `public_html/`. When the host created a subdomain folder (for example `~/assistant.example.com/`), use that folder as the project root.
2. **Point the document root at `public/`**: cPanel → **Domains → Subdomains** → *Edit* the subdomain → set the document root to `~/assistant.example.com/public`. Keep the *Redirect to https* option enabled.
3. **SSL**: issue the subdomain's Let's Encrypt certificate (cPanel → **Domains → Run Auto SSL**, or SSL/TLS Status).
4. **PHP**: cPanel → **Select PHP Version** → 8.3+. Shared hosts often default to an older version — verify it, and confirm the `json` and `zip` extensions are enabled.
5. **Config and token** (cPanel → **Terminal/Shell Access**, or File Manager if SSH is unavailable): copy `.assistant-config.example` to `.assistant-config`, set `workspace.root` to a private directory outside every document root (for example `~/assistant-workspace`), run `php bin/assistant.php token:generate`, set `chmod 600` on the config file, and finish with `php bin/assistant.php doctor` (must exit 0).
6. **Client URL**: `https://assistant.example.com/mcp` (and `/health`). LiteSpeed honors the bundled `public/.htaccess` (rewrite + `HTTP_AUTHORIZATION` forwarding), and TLS terminates directly on the subdomain, so `security.trust_proxy_headers` stays `false`.

### Option B — Subdirectory under an existing document root (shared-host fallback)

If you cannot change the document root, upload the project as a folder (for example `/home/USERNAME/public_html/p3a`). The root `.htaccess` denies direct web access to everything outside `public/`, and `public/.htaccess` allows access to the front controller. In that case the application is reachable under `/p3a/public/...`:

- MCP endpoint: `https://example.com/p3a/public/mcp`
- Health endpoint: `https://example.com/p3a/public/health`

The base path is auto-detected from `SCRIPT_NAME`, so no extra configuration is required. `/config-mcp` is served through the same front controller at `https://example.com/p3a/public/config-mcp`. Verify `.htaccess` overrides work on your host (some shared hosts ignore nested `Require` rules or disable `AllowOverride`). A subdomain with a custom document root is strongly preferred.

### Option C — Nginx + PHP-FPM

```nginx
server {
    listen 443 ssl;
    http2 on;
    server_name assistant.example.com;

    ssl_certificate     /etc/ssl/assistant.example.com/fullchain.pem;
    ssl_certificate_key /etc/ssl/assistant.example.com/privkey.pem;

    root /home/USERNAME/p3a/public;
    index index.php;

    # Only the front controller is executable.
    location = /index.php {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root/index.php;
        fastcgi_param SCRIPT_NAME     /index.php;
        fastcgi_param HTTPS           on;
        fastcgi_param HTTP_AUTHORIZATION $http_authorization;
        fastcgi_pass unix:/run/php/php8.3-fpm.sock;
    }

    location / {
        try_files $uri /index.php$is_args$args;
    }

    # Never serve dotfiles (defense in depth; public/ contains only index.php and .htaccess).
    location ~ /\. {
        deny all;
    }
}
```

Notes:

- `fastcgi_param HTTPS on;` makes PHP see `$_SERVER['HTTPS'] = 'on'`. If TLS terminates at a load balancer in front of Nginx, instead pass `X-Forwarded-Proto` through and set `security.trust_proxy_headers=true`.
- `HTTP_AUTHORIZATION` is explicitly forwarded so the bearer token reaches PHP.
- `SCRIPT_NAME` is set to `/index.php` so the base path resolves to `/`.
- Nginx ignores `.htaccess`; the rules above are the equivalents. Keep `storage/`, source and `.assistant-config` outside `public/` (they already are).
- If you use a TCP PHP-FPM pool instead of a socket, replace `fastcgi_pass` with `127.0.0.1:9000`.

### Option D — Local development only

```bash
# Terminal 1: create a local config with require_https=false and local paths
ASSISTANT_CONFIG_PATH=/home/USERNAME/p3a-local.json php -S 127.0.0.1:8080 router.php
```

`router.php` sets `ASSISTANT_BASE_PATH=/` and routes every request to `public/index.php`. Do not expose the built-in server to the network: it is single-process and has no TLS. For a LAN test with OpenCode, bind `0.0.0.0:PORT` only on a trusted network and set `require_https=false` in a throwaway config.

## 4. TLS and reverse proxies

- Terminate HTTPS at Apache/Nginx or the shared host's load balancer. Do not leave `security.require_https=false` on an Internet-facing host.
- If PHP only sees plain HTTP because TLS ends at a proxy or CDN, set `security.trust_proxy_headers=true` and ensure the proxy sets `X-Forwarded-Proto: https` and overwrites any client-supplied `X-Forwarded-*` headers. With Nginx + PHP-FPM on the same host, prefer `fastcgi_param HTTPS on;` and leave `trust_proxy_headers=false`.
- The client IP recorded in logs/audit uses `REMOTE_ADDR` unless `trust_proxy_headers=true`, in which case the first `X-Forwarded-For` value is used if it looks like an IP.
- Set `security.allowed_hosts` to your exact public Host header values (including a non-default port if clients use one). Requests with any other Host are rejected before authentication.
- Leave `mcp.allowed_origins` empty unless a browser-based MCP client must connect. If you do need one, list exact origins (e.g. `["https://app.example.com"]`); `*` is rejected by configuration validation.

## 5. Verify the deployment

Replace host and token below.

```bash
export HOST="assistant.example.com"
export TOKEN="mcp_..."   # the plaintext token from token:generate

# 1. Health (public by default; returns 401 if diagnostics.public_health=false)
curl -sS -i "https://$HOST/health"

# 2. Modern discovery (2026-07-28)
curl -sS -i -X POST "https://$HOST/mcp" \
  -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" \
  -H "MCP-Protocol-Version: 2026-07-28" \
  -H "Mcp-Method: server/discover" \
  -d '{"jsonrpc":"2.0","id":1,"method":"server/discover","params":{"_meta":{"io.modelcontextprotocol/protocolVersion":"2026-07-28","io.modelcontextprotocol/clientInfo":{"name":"curl","version":"1.0"},"io.modelcontextprotocol/clientCapabilities":{}}}}'

# 3. Tool listing
curl -sS -X POST "https://$HOST/mcp" \
  -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" \
  -H "MCP-Protocol-Version: 2026-07-28" \
  -H "Mcp-Method: tools/list" \
  -d '{"jsonrpc":"2.0","id":2,"method":"tools/list","params":{"_meta":{"io.modelcontextprotocol/protocolVersion":"2026-07-28","io.modelcontextprotocol/clientCapabilities":{}}}}'

# 4. Read a test file (after placing a text file in the workspace)
curl -sS -X POST "https://$HOST/mcp" \
  -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" \
  -H "MCP-Protocol-Version: 2026-07-28" \
  -H "Mcp-Method: tools/call" \
  -H "Mcp-Name: read_file" \
  -d '{"jsonrpc":"2.0","id":3,"method":"tools/call","params":{"name":"read_file","arguments":{"path":"hello.txt"},"_meta":{"io.modelcontextprotocol/protocolVersion":"2026-07-28","io.modelcontextprotocol/clientCapabilities":{}}}}'
```

Expected results:

- `/health` → `200` JSON with `"status":"ok"`, `"workspace_readable":true`.
- `server/discover` → `200` with `result.resultType: "complete"` and `result.supportedVersions` containing `"2026-07-28"`.
- `tools/list` → number of tools matches the effective scopes (for example 25 for `read`+`write` with default permissions; add database/diagnostics scopes for `db_*` / `server_*` tools as modules allow).
- `read_file` → `result.isError: false` and a `structuredContent.content` string.

Legacy clients (those that do not send the modern headers) start with `initialize`:

```bash
curl -sS -i -X POST "https://$HOST/mcp" \
  -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-11-25","capabilities":{},"clientInfo":{"name":"curl","version":"1.0"}}}'
```

The response includes an `Mcp-Session-Id` header; send it on subsequent requests and `DELETE /mcp` with the same header to terminate. See [mcp.md](mcp.md#legacy-era-2025-11-252025-06-182025-03-26) for the full sequence.

### Configuration UI check

`GET https://$HOST/config-mcp` returns the administrator sign-in page (`200`, `text/html`). Sign in with the default `admin` / `admin` only to change the password; the page and `doctor` warn until the default is replaced. The UI requires HTTPS (when `security.require_https=true`), honors `security.allowed_hosts`, sets an `HttpOnly; SameSite=Strict` admin cookie, and validates every saved configuration on a temporary copy before replacing `.assistant-config`. After saving, the next request loads the new configuration automatically.

```bash
curl -sS -i "https://$HOST/config-mcp" | head -n 20
```

A `403 HTTPS is required`/`Host is not allowed` response means the same HTTPS/Host configuration issues as `/mcp` apply. A `422` after submitting a save means validation failed (the existing file was left unchanged); check the message shown on the page. If saving fails because the file or its directory is not writable, fix ownership as described in section 1 or set `ASSISTANT_CONFIG_PATH` to a writable private directory.

## 6. Connecting OpenCode

Create or update `opencode.json` in the client project (or `.opencode/opencode.json`):

```json
{
  "$schema": "https://opencode.ai/config.json",
  "mcp": {
    "servers": {
      "p3a": {
        "type": "remote",
        "url": "https://assistant.example.com/mcp",
        "oauth": false,
        "headers": {
          "Authorization": "Bearer {env:P3A_TOKEN}"
        }
      }
    }
  }
}
```

- `{env:P3A_TOKEN}` is resolved by OpenCode from the client environment; export the plaintext bearer token there (`export P3A_TOKEN="mcp_..."`). Do not commit the token to `opencode.json`.
- Keep `"oauth": false` — this server uses static bearer tokens.
- `"type": "remote"` selects the Streamable HTTP client.
- Verify with `opencode mcp list` from the project directory; the server should show `connected`. If OpenCode reports a `tools/list` validation error, make sure you are on this server version (modern `tools/list` responses include `ttlMs` and `cacheScope`).
- On a LAN test where the OpenCode background service cannot reach `127.0.0.1`, use the machine's LAN address (for example `http://192.168.1.50:8080/mcp`) with the server bound to `0.0.0.0`, and use a temporary config with `require_https=false`.

For a non-OpenCode MCP client, configure the same URL and `Authorization: Bearer <token>` header; modern clients must send `MCP-Protocol-Version: 2026-07-28`, `Mcp-Method`, and (for `tools/call`) `Mcp-Name`.

## 7. Scheduled maintenance (optional)

Rotated log files are pruned occasionally during normal logging, but for predictable retention add a daily cron job:

```cron
15 3 * * * php /home/USERNAME/p3a/bin/assistant.php logs:prune --config=/home/USERNAME/p3a/.assistant-config >> /home/USERNAME/p3a/storage/logs/prune.cron.log 2>&1
```

Use the same PHP binary (8.3+) and user as the web server if permissions differ. On cPanel use **Cron Jobs** with the absolute PHP path reported by the host. Ensure the cron output log file does not grow without bound (or redirect to `/dev/null` and rely on `app.log`/`audit.log`).

Session and rate-limit files are cleaned lazily: expired sessions are deleted on access, and `SessionStore::cleanup()` exists for explicit maintenance; rate-limit files are tiny and overwritten when their window resets. No other cron jobs are required.

## 8. Backups

The server has no built-in backup or trash. Before enabling `delete`/mutation tools for an agent:

- Back up the workspace directory with your host's backup system or a scheduled archive outside the workspace.
- Keep `.assistant-config` and the token hashes in your secret/config management; losing the plaintext token requires generating a new one (you cannot recover it from the hash).
- Back up or ship `storage/logs/audit.log*` if audit retention is required; rotation deletes old entries after `logging.max_files` files.

## 9. Troubleshooting

| Symptom | Likely cause and fix |
|---|---|
| HTTP 500 `{"error":{"code":1009,"message":"Server is not configured correctly. Check server logs."}}` | Configuration or bootstrap failure. Run `php bin/assistant.php doctor --config=...` as the web user and inspect the PHP error log. Common causes: placeholder workspace path, missing/unwritable storage, unset `${ENV:...}` variable. |
| Every request returns HTTP 401 `Authentication required` | Missing `Authorization` header. Under Apache CGI/FPM the header may be stripped: confirm `public/.htaccess` is active and `AllowOverride` permits `FileInfo`; on Nginx add `fastcgi_param HTTP_AUTHORIZATION $http_authorization;`. Also check token length (16–512 chars) and that the token matches the configured SHA-256. |
| HTTP 403 `HTTPS is required for this MCP endpoint.` | You reached the endpoint over HTTP, or TLS terminates at a proxy and PHP doesn't know. Use HTTPS, configure `fastcgi_param HTTPS on;`, or set `security.trust_proxy_headers=true` behind a header-overwriting proxy. Do not disable `require_https` in production. |
| HTTP 403 `Origin is not allowed.` | The client sent an `Origin` header not listed in `mcp.allowed_origins`. Server-to-server clients normally omit `Origin`; browser clients need their exact origin listed. |
| HTTP 403 `Host is not allowed.` | `security.allowed_hosts` is set and the request's `Host` header (including port, if sent) does not match exactly. |
| HTTP 404 route errors, `/mcp` not found | Document root or base path mismatch. With docroot at `public/`, use `https://host/mcp`. With the subdirectory fallback, use `https://host/p3a/public/mcp`. Check `/health` to confirm routing. |
| HTTP 413 or 415 | Body exceeds `mcp.max_request_bytes`, or `Content-Type` is not `application/json`. |
| HTTP 429 with `Retry-After` | Rate limit reached (`rate_limit.max_requests` per `rate_limit.window_seconds` per token). Wait for the window to reset or raise the limit deliberately. |
| HTTP 400 `-32020 Header mismatch` | Modern client headers do not match the body: ensure `MCP-Protocol-Version` equals body `_meta` protocol version, `Mcp-Method` equals body `method`, and `Mcp-Name` equals body `params.name` for `tools/call`. |
| HTTP 400 `-32022 Unsupported protocol version` | Client requested a version not in `mcp.supported_versions`, or a legacy session request used a version different from the session's negotiated version. |
| `tools/list` or `tools/call` shows fewer tools than expected | Tools are hidden unless all required scopes are in both the token scopes and `permissions.*`. E.g. `delete` tools need token `delete` and `permissions.delete=true`; `zip_create` needs token `write`+`archive` and `permissions.archive=true`. |
| Log files are empty | `logging.enabled=false`, `logging.level` filters the events, or the log directory is not writable. `mcp.request` events are `debug` level, so an `info` threshold hides them by design. |
| `doctor` reports `workspace.writable` false | PHP user cannot write to `workspace.root`. Fix ownership/permissions or point `workspace.root` to a writable directory. |
| `doctor` warns `admin.password`; `/config-mcp` shows `Security warning` | The default administrator login `admin` / `admin` is still active (`admin.password_hash` empty). Sign in at `/config-mcp` and change the password, or set `admin.password_hash` to a `password_hash()` digest; plaintext values are rejected. |
| `/config-mcp` change-password or save fails with "not writable" | The configuration file and its directory must be writable by the PHP user for atomic replacement. Move `.assistant-config` to a private writable directory via `ASSISTANT_CONFIG_PATH` (recommended; keeps code read-only) or grant write permissions on the config file's directory. |
| `/config-mcp` sign-in appears to succeed but returns to the sign-in page or loops | Cookies are `Secure` when HTTPS is required/active; use `https://` (or a local dev config with `require_https=false`). Sessions live under `storage.cache_directory/config-ui-sessions/`, which must be writable. Changing the admin password revokes all existing admin sessions. |
| `/config-mcp` returns `429 Too many attempts` | Failed sign-ins are rate-limited per client IP using `rate_limit.max_requests` / `window_seconds`; wait for `Retry-After` seconds. Clear stale rate-limit state under `storage/cache/ratelimit/` only if you understand the impact. |
| `doctor` fails `database.connections` | Database module is enabled (`modules.database=true` and `database.enabled=true`) but no connection is enabled, or a required PDO driver (`pdo_mysql`/`pdo_sqlite`) is missing. Enable a connection and install the PHP extension. |
| `db_test_connection` or any `db_*` tool reports "Connection ... is not configured" / unknown tool | Only names under `database.connections` are addressable; `db_*` tools are also hidden unless the token has the matching `db_*` scopes, `modules.database`, `database.enabled`, `permissions.database.enabled` and the matching `permissions.database.*` capability are enabled. |
| `db_confirm_operation` reports expired / invalid / unknown operation | Confirmation records are single-use and time-limited (`database.confirmation_ttl_seconds`, default 300 s); a rejected attempt burns the record. Re-run the destructive tool, show the new preview and obtain fresh approval. Confirmations are also bound to the token that prepared them. |
| `server_get_php_config` omits `ini_file` | Raw php.ini content is only returned when the request sets `include_ini_file=true` and `permissions.server_info.php_ini_file_read=true`; sensitive lines are redacted. |
| `database.export_directory` not writable | Create the directory/chown it for the PHP user or set `database.export_directory` to a writable path outside the web root. |
| OpenCode shows `failed: Invalid result for tools/list` | The client expects modern `tools/list` fields (`ttlMs`, `cacheScope`, `resultType`). Confirm the deployed code includes the current `McpServer` and clear/restart the OpenCode background service (`opencode service restart`) so cached failures are dropped. |
| OpenCode cannot connect on localhost | If OpenCode's background service runs in a different network context, bind the dev server to `0.0.0.0` and use the LAN IP URL in `opencode.json`. |

---

**P3A - PHP AI Assistant MCP** · Developed by [Azaran-code.ir](https://azaran-code.ir) · [GitHub repository](https://github.com/saeedvir/P3A-MCP)
