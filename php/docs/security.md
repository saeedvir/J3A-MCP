# Security Guide

This server exposes filesystem mutation capabilities to remote AI agents. Treat every bearer token as a high-value credential and deploy the server behind HTTPS on a host you control.

## Threat model

In scope:

- A remote client with or without a valid bearer token attempting to read, modify, or delete files outside the configured workspace.
- Path traversal, absolute paths, symlinks, Windows drive/UNC paths, device names, alternate data streams and control-character tricks.
- Access to protected files inside the workspace (configuration, `.env*`, keys/certificates, logs, cache, `.git` metadata, excluded build/vendor directories).
- Malicious or malformed ZIP archives (Zip Slip, absolute/backslash paths, symlink entries, encrypted entries, zip bombs, decompression bombs, overwrite of existing files).
- Cross-origin / DNS-rebinding requests against a local or internal MCP endpoint.
- Credential disclosure through configuration files, logs, error messages or token storage.
- Compromise or brute-forcing of the `/config-mcp` administrator password leading to configuration disclosure or tampering.
- Resource exhaustion through huge requests, oversized files, regex backtracking, deep directory trees, excessive entry counts, or high request rates.

Out of scope (operational responsibilities):

- Compromise of the PHP process, host OS, or the web server itself.
- A valid token holder intentionally destroying files they are authorized to delete (audit logs record mutations, but the server does not keep backups).
- Encryption of workspace data at rest (files are stored as-is on the host filesystem).
- Malicious content placed inside files by an agent — the server only reads/writes text and does not execute workspace code.

## Authentication

- **Bearer token required for every `/mcp` request** (`POST`, `DELETE`, and all other methods). There is no anonymous mode: `auth.enabled` cannot be `false` and `auth.tokens` must contain at least one entry.
- **Only SHA-256 hashes are stored.** `auth.tokens[].token_sha256` must be 64 lowercase hex characters. A plaintext `"token"` key in a token entry is rejected at configuration load with an explanatory error.
- **Tokens are generated** with `php bin/assistant.php token:generate` using `random_bytes(32)` (CSPRNG), prefixed `mcp_`, URL-safe Base64 encoded (about 256 bits of entropy). The plaintext token is printed once and never written to disk by the server.
- **Comparison**: the presented token must match `^Bearer[ \t]+(\S+)$` (case-insensitive `Bearer`), be 16–512 bytes long, and its SHA-256 digest is compared to each configured hash with `hash_equals`. The loop evaluates all entries so timing does not depend on which token matched.
- **Failures** return HTTP `401`, JSON-RPC error code `1001`, and `WWW-Authenticate: Bearer realm="mcp", error="invalid_token"` without distinguishing which check failed. Failures are audited as `auth.failure` with reason `missing_authorization`, `malformed_authorization`, `invalid_token_length`, or `invalid_token`, plus the client IP.
- **Token ids** are non-secret identifiers used for audit logs, rate-limit keys and legacy session ownership. Use one token per client/agent so tokens can be revoked independently by removing or replacing the entry in `.assistant-config`.
- **Health endpoint**: `/health` is public by default (`diagnostics.public_health=true`) and exposes only service metadata (name, version, protocol versions, workspace-readable boolean, extension availability). Set `diagnostics.public_health=false` to require a bearer token on health checks as well.

HTTPS enforcement (`security.require_https=true`, the default) rejects any `/mcp` request that is not detected as HTTPS with HTTP `403`, JSON-RPC code `1002`, and audited `security.violation` event `https.required`. HTTPS is detected from `$_SERVER['HTTPS']` (not `off`/empty) or `SERVER_PORT=443`; behind a TLS-terminating proxy set `security.trust_proxy_headers=true` so the first value of `X-Forwarded-Proto` is honored. Only enable `trust_proxy_headers` when the proxy overwrites client-supplied `X-Forwarded-*` headers.

### Admin UI authentication (`/config-mcp`)

- **Default credentials and warning.** The browser administration UI uses a fixed username `admin` and the password stored as a `password_hash()` digest in `admin.password_hash`. While that value is empty, the default password `admin` is accepted **only** so the owner can sign in and change it; the login page and editor show a persistent `Security warning`, and `doctor` reports a recommended `admin.password` issue. Set a custom password immediately after deployment. Plaintext or malformed `admin.password_hash` values are rejected at configuration load. A forgotten password is recovered by setting `admin.password_hash` back to `""` (restoring the warned-about default) or pasting a new `password_hash()` digest directly, then signing in and changing it at once.
- **Password change.** Requires the current password, a matching confirmation, 8–72 bytes, and a value other than `admin` or the current password. Stored only as a `password_hash()` digest (`PASSWORD_DEFAULT`); the plaintext password is never written to the config file, logs or audit log. Changing the hash invalidates all existing `/config-mcp` sessions, including the one that made the change (the page returns to sign-in).
- **Server-side sessions.** Login creates a random 64-hex-character (~256-bit) session id sent in the `assistant_config_admin` cookie (`Path=/; HttpOnly; SameSite=Strict`, plus `Secure` when HTTPS is active or `security.require_https=true`, `Max-Age=1800`). The browser stores only that opaque id; the server keeps `<sha256(id)>.json` under `storage/cache/config-ui-sessions/` (mode `0600`) with the per-session CSRF token, expiry and a fingerprint of the current password hash. Missing, expired, malformed or hash-mismatched sessions are rejected. Logout and password changes delete the session file immediately.
- **CSRF protection.** Anonymous GET pages issue/reuse a random 32-hex nonce cookie that is also the hidden `_csrf` value for the `login` form and must match the submitted cookie. After sign-in, every authenticated POST (`save_config`, `logout`, `change_password`) must carry the session's 32-hex CSRF token. Missing, mismatched or stale tokens are rejected (`403`) and audited as `config_ui.login_csrf_rejected` / `config_ui.csrf_rejected` without performing the action.
- **Login throttling and enumeration resistance.** Sign-in attempts count against the fixed-window `RateLimiter` using key `config_ui_login:<client-ip>` and the configured `rate_limit.*` values; over-limit requests receive `429` with `Retry-After` and audit event `config_ui.login_rate_limited`. Wrong usernames and passwords return the same generic `401` message and are audited as `config_ui.login_failed` with the client IP only (no submitted username/password). Use the web server/WAF for additional brute-force protection.
- **Request checks.** `/config-mcp` applies the same `security.allowed_hosts` allow-list and `security.require_https` check as `/mcp` via `SecurityValidator::validateHostAndHttps()`. MCP `mcp.allowed_origins` validation is not applied because admin writes are protected by CSRF tokens and `SameSite=Strict` cookies instead. Only `GET` and `POST` are accepted (`405` HTML with `Allow: GET, POST`); POST bodies are capped; unknown actions return `400`.
- **Output hardening.** All dynamic text (configuration JSON, username echo, errors) is HTML-escaped. Responses use `text/html; charset=utf-8`, `Cache-Control: no-store, max-age=0`, `Pragma: no-cache`, `X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`, `Referrer-Policy: no-referrer`, `X-Robots-Tag: noindex, nofollow`, `Cross-Origin-Resource-Policy: same-origin`, and `Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src 'none'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'`.
- **Validated configuration writes.** The signed-in admin sees the raw configuration file (including token hashes and `${ENV:...}` placeholders — not resolved environment values) and may submit JSON up to 4 MiB. Saves are parsed as strict JSON and fully validated through `Config::load()` on a temporary file in the configuration directory before the real file is replaced; the original file's permissions are preserved, Unix replacement is atomic `rename()`, and the temporary file is always removed. Invalid JSON, schema/validation errors, missing content or unwritable paths return `422` (or `500` page) and leave the real configuration untouched. Editing `admin.password_hash` directly in the raw JSON also revokes the current session.
- **Audit events** (no passwords, hashes, config contents or tokens): `config_ui.login_success`, `config_ui.login_failed`, `config_ui.login_rate_limited`, `config_ui.login_csrf_rejected`, `config_ui.csrf_rejected`, `config_ui.config_save_failed`, `config_ui.config_saved`, `config_ui.password_change_failed`, `config_ui.password_changed`, `config_ui.session_revoked`, `config_ui.logout`.

## Authorization

Authorization is the intersection of two independent layers:

1. **Token scopes** (`auth.tokens[].scopes`), a subset of `read`, `write`, `delete`, `archive`, `db_read`, `db_write`, `db_delete`, `db_schema`, `db_export`, `db_drop`, `server_info`.
2. **Server-wide capability switches** (`permissions.read`, `write`, `delete`, `archive`, nested `permissions.database.*`, `permissions.server_info.*`). `permissions.read` must stay `true`. Other filesystem permissions default to `true` if omitted, but the example config deliberately disables `delete` and `archive`, and `permissions.database.drop` defaults to `false`.
3. **Module switches** (`modules.database`, `database.enabled`, `modules.server_info`) and, for the database module, per-connection grants/read-only flags (`database.connections.<name>.permissions.*`, `readonly`), plus the global `permissions.database.readonly` override.

`Authorization::effectiveScopes()` computes the allowed scopes; module scopes are included only while their module is enabled. Each tool declares all scopes it needs:

| Tool group | Required scopes |
|---|---|
| Filesystem read tools (read, list, tree, stats, find, search, `zip_list`, `zip_inspect`) | `read` |
| Create/edit/mutation tools and `set_permissions` | `write` |
| `delete_file`, `delete_directory` | `delete` |
| `zip_create`, `zip_add`, `zip_extract` | `write` + `archive` |
| `delete_archive` | `delete` + `archive` |
| Database discovery, query/record reads, `db_confirm_operation`, `db_cancel_operation` | `db_read` |
| `db_insert_record`, `db_update_record` | `db_write` |
| `db_delete_record`, `db_truncate_table` | `db_delete` |
| `db_create_table`, `db_alter_table` | `db_schema` |
| `db_drop_table` | `db_drop` |
| `db_export_table`, `db_export_database`, `db_get_export_status` | `db_export` |
| Server diagnostics (`server_*`) | `server_info` (+ the matching `permissions.server_info.*` switch) |

`db_execute_query` is declared with `db_read` only; write and destructive statements it receives are additionally checked at execution time for `db_write`/`db_schema`/`db_delete`/`db_drop` and routed through two-phase confirmation, and `db_confirm_operation` re-validates the stored operation's capability before executing it.

Consequences:

- Tools the caller cannot use are **not listed** by `tools/list` (the list depends on the token, hence `cacheScope: "private"` in modern mode).
- Calling an unauthorized or unknown tool returns JSON-RPC `-32602` with `"Unknown tool: <name>"`; the server does not reveal whether the tool exists.
- Service-level checks (`Authorization::assertAllowed`) also guard operations where relevant, so a tool gap cannot silently bypass the permission switches.

Recommended scoping: give each agent the smallest set of scopes it needs; keep `permissions.delete=false` and `permissions.archive=false` unless archive/delete workflows are actually required; rotate tokens by issuing a new token id and removing the old one.

## Database module security

The database module is **disabled by default** (`modules.database=false`, `database.enabled=false`) and registers no tools and opens no connections while off. It is also gated by `permissions.database.enabled` (default `true`).

- **Allowlisted connections only.** Connection names are validated against `database.connections`; agents cannot supply hosts, ports, DSNs, usernames or passwords. Each connection has its own driver (`mysql`, `maria`, `sqlite`), timeout, read-only flag and per-connection capability grants (`connect`, `read`, `write`, `insert`, `update`, `delete`, `schema`, `drop`, `export`).
- **Layered permissions.** Every database operation passes `DatabaseManager::requireCapability()`: module switch (`modules.database`, `database.enabled`, `permissions.database.enabled`) → token scope → `permissions.database.*` (including global `readonly`) → connection grant → connection/global read-only overrides (mutations only). `permissions.database.drop` and per-connection `drop` default to `false`.
- **Prepared statements only.** Values are bound through native prepared statements (`ATTR_EMULATE_PREPARES=false`); identifiers (table/column names) come from validated allow-patterns and are quoted, never taken verbatim from free-form input. The structured record/DDL tools never accept raw SQL in `where`, `values`, `order_by` or column definitions.
- **Single-statement SQL.** `QueryClassifier` rejects multiple statements outside quoted strings/comments, classifies CTEs by their main statement, classifies `EXPLAIN` of DML as that DML, and rejects `SELECT ... INTO OUTFILE`/`DUMPFILE`; `db_execute_query` read paths accept only `SELECT`/`SHOW`/`DESCRIBE`/`EXPLAIN` in `QueryExecutor`, and `db_explain_query` accepts only `SELECT`. `db_execute_query` requires the capability matching the statement kind (`CREATE`/`ALTER` → `db_schema`, `DELETE`/`TRUNCATE` → `db_delete`, `DROP` → `db_drop`). This is a defense-in-depth pre-filter, not the only boundary: the configured database account's own grants are the final authority on what SQL can do. Use least-privilege database accounts.
- **Result/export bounds.** Rows are capped (`database.max_result_rows`), payloads capped (`database.max_result_bytes`, with `truncated` reported), cells clipped to 4000 characters, binary cells base64-encoded. Exports stream in bounded chunks, get unique timestamp+random filenames in binary write mode, are capped at `database.max_export_size` (partial file deleted on overflow; whole-database exports enforce the cap cumulatively and remove all files from the failed run), wrap SQL output in `BEGIN;`/`COMMIT;`, require `db_export` + `permissions.database.export` + connection `export`, and are written to `database.export_directory` (default `storage/exports/`), outside the agent workspace and not web-served.
- **Two-phase confirmation for destructive work.** `db_delete_record`, `db_truncate_table`, `db_drop_table`, destructive `db_create_table` (`drop_if_exists`) / `db_alter_table` (`drop_columns`), and destructive/write-class `db_execute_query` statements never execute inline. They return a frozen preview plus `operation_id` and `challenge`. `db_confirm_operation` requires explicit human approval, verifies the record was created by the same token, is not expired (`database.confirmation_ttl_seconds`), and matches its HMAC-SHA256 signature over `operation_id|challenge|operation` keyed by `database.secret` (or a derived fallback key when empty), deletes the record before executing (single-use), and re-checks every permission layer. A wrong challenge, foreign token, tampered record, expiry, or replay all fail and burn the pending record. Pending records live under `storage.cache_directory/dbconfirmations/` and are inaccessible to filesystem tools. Malformed or structurally invalid records are rejected and deleted; cancellation is owner-token-only.
- **Credential hygiene.** Passwords/usernames are never returned by tools, summaries, logs or error messages; PDO errors are sanitized (`user '[redacted]'`, `password=[redacted]`) and truncated. `server_get_database_info` returns only curated fields and skips probing when the module is off. Set `database.secret` explicitly (for example via `${ENV:ASSISTANT_DB_SECRET}`) in production so confirmation HMAC keys do not depend on token hashes or the cache path.
- **No shell.** Connections, metadata, inspection, querying and export use PDO only; no `mysql`/`mysqldump`/`sqlite3` binaries are invoked.

## Server diagnostics module security

- Tools are read-only (`readOnlyHint: true`) and gated by the `server_info` scope, `modules.server_info`, `permissions.server_info.enabled` and the per-capability switch.
- Detection uses PHP runtime constants and reflection only (`phpversion`, `php_sapi_name`, `extension_loaded`, `function_exists`, `php_uname`), never `phpinfo()`, shell commands or process execution; capability probes never invoke the shell functions they report on.
- Web-server identification uses server variables (`SERVER_SOFTWARE`, `GATEWAY_INTERFACE`), never client-supplied HTTP headers; unknown setups are reported as `unknown` with confidence `none`.
- `server_get_info` hides the hostname (`null` with a note) unless `permissions.server_info.hostname=true`.
- `server_get_php_config` reads only the php.ini file PHP itself reports (`php_ini_loaded_file()`), never an agent-supplied path; raw file contents are returned only when the request sets `include_ini_file=true` **and** `permissions.server_info.php_ini_file_read=true` (default `false`), and sensitive lines matching password/secret/token/auth/credential/private-key/certificate patterns are replaced with `key = [redacted]` even then.
- `server_get_database_info` never opens a connection when the database module is disabled (`status: "skipped"`), and strips credentials from any error text.

## Workspace isolation and path handling

Every path that arrives from a tool call is a **workspace-relative path** resolved by `PathGuard` / `PathResolver`. Before a filesystem call is made:

- Paths are normalized lexically and resolved against the canonical workspace root (`realpath()`), then checked to ensure the resolved path is the root itself or below it. Prefix checks include the directory separator to prevent `/workspace-evil` matching `/workspace`.
- **Absolute paths** (`/etc/passwd`, `C:\...`, `\\server\share`), **drive-relative paths** (`C:foo`), **UNC paths** and **backslashes** (where they act as separators/escapes) are rejected.
- **Traversal** (`..` segments, URL-encoded or nested) cannot escape the workspace.
- **NUL and other control characters** are rejected; Windows **reserved device names** (`CON`, `PRN`, `AUX`, `NUL`, `COM1`–`COM9`, `LPT1`–`LPT9`, with or without extensions) and trailing dots/spaces are rejected.
- **Symlinks**: resolution checks the real path of parent directories and of the target. Existing symlinks are never followed out of the workspace. Creating or writing through a symlink that points outside the workspace is refused; `delete_file` can remove a symlink itself without following it; scans and searches skip symlinks. Directory tools and copies (for example `copy_path`) abort rather than silently skipping protected paths or symlinks inside a copied tree.
- **Protected and denied paths**:
  - `security.denied_paths` (default: `.env`, `.env.*`, `*.pem`, `*.key`, `.assistant-config`, `.assistant-config.*`) are blocked for read, write, delete, move/copy destination and traversal, matched by filename/path pattern.
  - The server's own configuration files, log directory and cache directory are protected even if they happen to live inside the workspace. Attempts to access them are denied and logged as security violations.
  - Default excluded directories (`.git`, `.svn`, `.hg`, `node_modules`, `vendor`, `.cache`, `cache`) and excluded files (`*.log`, `*.tmp`, `*.cache`) are omitted from listings and searches; create/edit tools also respect exclusions/protected patterns where applicable.
  - Some directory mutations refuse to operate on trees containing protected or denied paths (for example recursive delete and directory copy), and abort.
- **Error messages** for rejected paths do not include full server paths or stack traces; client-facing messages are short and generic, while details (such as exception class and basename) go to the server log.

## ZIP archive safety

ZIP operations are implemented in `ZipManager` with the native `ZipArchive` extension and explicit defenses:

- **Entry validation before extraction.** Every entry is inspected before any byte is extracted. Extraction is rejected if any entry has:
  - an absolute path, drive letter, UNC/backslash separator, or `..` traversal component;
  - a Unix symlink mode (`S_IFLNK`) in external attributes;
  - encryption (traditional or AES);
  - malformed/empty names or entries outside the destination resolution.
  This holds even for selective extraction (`entries` argument): one unsafe entry blocks the extraction.
- **Zip-bomb limits.**
  - `archive.max_archive_entries` (default 10,000) caps entries when creating/adding to an archive.
  - `archive.max_extract_entries` (default 5,000), `archive.max_extract_file_bytes` (default 64 MiB), `archive.max_extract_bytes` (default 128 MiB) cap extraction; `max_extract_file_bytes` must not exceed `max_extract_bytes`.
  - `archive.max_compression_ratio` (default 200) applies to entries at or above `archive.ratio_check_min_bytes` (default 1 MiB) — both per-entry and total-archive ratios are checked in `zip_inspect`/`zip_extract`.
  - `archive.max_archive_bytes` (default 256 MiB) caps the resulting archive size on create/add.
- **Streaming caps.** Extraction streams bytes entry-by-entry and enforces declared sizes and actual bytes written against the limits, so a lying header cannot cause unbounded writes. `limits.max_execution_seconds` (default 30; 0 disables the check) bounds long-running extractions.
- **No overwrite by default.** `zip_extract` never replaces existing files unless `overwrite=true`. Existing directories are reused; files are created with exclusive semantics.
- **Rollback.** Files and directories created during a failed extraction are removed; pre-existing files are never modified unless overwrite was requested, and failures leave no partial tree behind.
- **Creation safety.** `zip_create`/`zip_add` only take workspace-relative sources (skipping symlinks and excluded/protected entries), reject archives that would include themselves, stage updates through a temporary copy and finalize atomically, reject duplicate entry names from overlapping sources, and require `archive` + `write` scopes. `delete_archive` requires `delete` + `archive`.
- **Inspection first.** `zip_inspect` reports unsafe path counts, symlinks, encrypted entries, ratios, sizes and whether the archive fits extraction limits, without extracting anything. Agents should inspect before extracting.

## Request hardening

- **HTTPS / Host / Origin** (see Authentication above and `SecurityValidator`):
  - `security.allowed_hosts`: when non-empty, the `Host` header must match one of the listed values (case-insensitive, exact match); otherwise `400`/`1006` (`host.missing`) or `403`/`1002` (`host.rejected`).
  - `mcp.allowed_origins`: any request containing an `Origin` header must match an exact allowed origin (scheme + host + optional port, no wildcards, no trailing slash); otherwise `403`/`1002` and audited as `origin.rejected`. Requests without `Origin` (normal server-to-server MCP clients) are unaffected. Setting this list is recommended if browser-based clients are ever used; it is also the DNS-rebinding defense for a browser visiting a malicious page while targeting an internal server.
- **Body limits.** `mcp.max_request_bytes` (default 2 MiB) is checked from `Content-Length` and from the actual body length, returning `413` code `1004`. `Content-Type` must be `application/json` (parameters such as `charset` are tolerated); otherwise `415` code `1005`.
- **JSON-RPC strictness.** The body must be a single JSON object (batch arrays are rejected with `400` `-32600`). `jsonrpc` must be `"2.0"`, `method` a non-empty string, and `id` (when present) an integer or non-empty string of at most 200 bytes. Parse failures return `400` `-32700`. Request bodies are never logged.
- **Header mirroring (modern era).** `MCP-Protocol-Version`, `Mcp-Method`, and (for `tools/call`) `Mcp-Name` must match the JSON body; mismatches return `400` `-32020` before any tool executes. `Mcp-Name` may be Base64-encoded as `=?base64?...?=` and must decode to valid UTF-8 without control characters.
- **Protocol versions.** Only the configured versions are accepted; unsupported versions return `400` `-32022` with `data.supported` and `data.requested`. The config must include `2026-07-28` and at least one legacy version.
- **Rate limiting.** Fixed-window per-token limit (`rate_limit.max_requests` per `rate_limit.window_seconds`, default 120 per 60 s, enabled by default). Excess requests receive `429` code `1003` with `Retry-After`. State files contain only `window_start` and `count` under a SHA-256-hashed key filename; the raw token id is not stored. Failed auth attempts are not rate-limited per token (there is no valid token id) — rely on the web server/WAF for credential-stuffing protection if needed.
- **Legacy sessions.** Session ids are 48 hex characters (~192 bits) generated with `random_bytes`; files are named `sha256(sessionId).json`. Sessions are bound to the token id that created them — another valid token using the same session header gets `404`/`1007` (indistinguishable from unknown/expired). Idle sessions expire after `mcp.session_ttl_seconds` (default 3600, min 60) with sliding renewal; expired sessions are deleted on access. `DELETE /mcp` requires a valid session id for the calling token. `SessionStore::validId()` accepts only lowercase hex 32–96 characters, preventing path tricks in the session header.
- **Response headers.** `/mcp` responses set `Cache-Control: no-store`, `X-Content-Type-Options: nosniff`, and a random `X-Request-Id` (also recorded as `trace_id`/`request_id` in logs). Error responses are JSON (`application/json; charset=utf-8`). Stack traces and configuration values are never returned to clients. `/config-mcp` uses its own HTML/CSRF/session rules described under [Admin UI authentication](#admin-ui-authentication-config-mcp).

## Logging and redaction

Logs are written as JSON lines to `storage/logs/app.log` and `storage/logs/audit.log` (directory configurable via `logging.directory`). In production this directory must not be web-accessible (the bundled `storage/.htaccess` denies access, and the recommended deployment places it outside the document root). Set `logging.enabled=false` to disable all logging; set `logging.level` to `debug`, `info`, `warning` or `error` to filter records.

What is recorded:

- `mcp.request` (debug): method, era, protocol version, token id, trace id — no arguments, no body.
- `tool.call` (info on success, warning on failure): tool name, redacted argument summary, `ok`, duration, token id, client summary (user-agent truncated to 200 chars, IP), request id, session id, and a truncated error message on failure.
- `file.mutation` (info): mutating tool name, target path relative to the workspace, token id, client, request id.
- Database audit events (`audit.log`): `db.connection.opened`, `db.query` (kind, rows, truncation, duration — no SQL text), `db.mutation` (action, connection, table, affected rows), `db.export` (table, format, rows, size), `db.confirmation.created`, `db.confirmation.executed`, `db.confirmation.rejected` (reason). SQL text, bound parameters and confirmation challenges are never logged.
- Diagnostics tool calls are recorded through the standard `tool.call` event (arguments contain at most directive names or the `include_ini_file` flag; php.ini contents and results are never logged).
- `session.created` / `session.terminated` (info): token id, session id, protocol version, time, client.
- `auth.failure`, `security.violation`, `http.rejected`, `mcp.internal_error`, `tool.internal_error`, `http.unhandled_exception`: failure diagnostics.

What is never recorded:

- Raw request bodies, `Authorization` header values, bearer tokens, or `token_sha256` hashes. Legacy session ids are logged in `session.created`/`session.terminated` (and as `session_id` in tool-call context); a session id is a random handle bound to the token and is not accepted as a bearer credential.
- File contents or tool result payloads, including content returned by `read_file` or written by `create_file`/`write_file`/`append_file` and search match text.

Redaction mechanics:

1. `AuditLogger::summarizeArguments()` inspects up to 12 top-level arguments (recursively to depth 2). Keys matching sensitive names (`content`, `new_content`, `old_text`, `new_text`, `replacement`, `search`, `replace`, `data`, `text`, `token`, `password`, `secret`, `authorization`, `source`, `body`, `patch`, `params`, `values`, `where`, `filters`, `sql`, `statement`, `challenge`) are replaced with `[redacted N bytes]` (or the value type). Other strings are truncated to 160 characters.
2. `Logger::redact()` recurses through context arrays. String keys matching `/token(?!_id)|authorization|password|secret|content|body/i` are replaced with `[redacted]` (already-summarized `[redacted N bytes]` values are preserved so the audit detail above is visible). Any string value has `Bearer <credential>` substrings replaced with `Bearer [redacted]` and is clipped to 500 characters plus an ellipsis. The `token(?!_id)` lookahead keeps the useful non-secret `token_id` field readable while redacting `token` and `token_sha256`-like keys.

Limitations to understand:

- Redaction is pattern- and key-based, not a DLP system. Avoid placing secrets in fields that are intentionally logged (for example tool names, paths or client user-agent strings). Paths are logged on mutations; do not name files after secrets.
- Failure messages (for example a validation error quoting a bad argument value) are truncated to 300 characters before logging; tools must not echo large argument contents in error messages.
- Logs are plain text files protected by filesystem permissions; disk encryption and log shipping are host responsibilities.
- Rotation: when a write would exceed `logging.max_file_bytes`, the active log is renamed to `.1` and prior rotations shift up; at most `logging.max_files` files are kept (active plus `max_files - 1` rotations). Rotated files older than `logging.retention_days` are removed by the occasional automatic prune and by `php bin/assistant.php logs:prune`.

## Configuration and secret hygiene

- Keep `.assistant-config` outside the web root and readable only by the PHP user (for example `chmod 600`), especially if it contains `${ENV:...}` references or sensitive paths.
- The example `.assistant-config.example` contains a **placeholder token hash and placeholder workspace path**. Replace both before first use; never deploy it unchanged. Verify with `php bin/assistant.php doctor`.
- Configuration errors during bootstrap are written to the PHP `error_log` with a generic message; HTTP clients receive only `{"error":{"code":1009,"message":"Server is not configured correctly. Check server logs."}}`.
- `Config::safeSummary()` and `doctor` never print token hashes or plaintext.
- `.gitignore` excludes `.assistant-config`, `.assistant-config.local`, `storage/`, `tests/.tmp/`, and log/tmp files. `storage/.gitignore` keeps `storage/` out of version control while preserving `.gitignore`/`.htaccess`.
- For TLS, terminate HTTPS at Apache/Nginx or the shared-host load balancer; do not disable `require_https` in production.
- Filesystem permissions: the PHP user needs read/write on the workspace and storage directories. Prefer a dedicated workspace outside the document root (`chmod 750` on the workspace, owned by the PHP user), not a home directory or public_html folder.

## Web server hardening

- **Point the document root at `public/`.** Only `public/index.php` and `public/.htaccess` should be reachable. `src/`, `bin/`, `tests/`, `storage/`, docs, `.assistant-config` and `router.php` must not be web-servable.
- The bundled root `.htaccess` is a deny-all safety net for hosts that cannot move the document root; the bundled `storage/.htaccess` denies direct access to logs/cache.
- `public/.htaccess` rewrites non-file requests to `index.php`, forwards the `Authorization` header under CGI/FPM (`E=HTTP_AUTHORIZATION`), disables directory listing, and unsets `X-Powered-By` via `mod_headers`. On Nginx, add the equivalent `fastcgi_param HTTP_AUTHORIZATION $http_authorization;` and a front-controller `try_files` rule (see [deployment.md](deployment.md)).
- Serve only HTTPS; redirect HTTP to HTTPS at the web server level. Use HSTS if appropriate for the domain.
- Restrict HTTP methods at the web server if the health endpoint is the only thing needed publicly? The MCP endpoint needs `POST` and `DELETE`; health and root need `GET`.
- Do not expose PHP error display in production (`display_errors=Off`, `log_errors=On`); the server never sends stack traces itself, but PHP warnings could leak paths if display is on.

## Hardening checklist

- [ ] `.assistant-config` created from the example with a real workspace root and at least one generated token hash; placeholder values removed.
- [ ] `/config-mcp` administrator password changed from the default `admin` / `admin` (or `admin.password_hash` pre-set to a `password_hash()` digest); `doctor` shows no `admin.password` warning. Only make `.assistant-config` and its directory writable by the PHP user if the browser configuration editor is needed; otherwise a read-only file still serves `/config-mcp` but saves are refused.
- [ ] `security.require_https=true`; HTTPS configured and verified.
- [ ] `security.allowed_hosts` set to the real hostname(s) if the endpoint is exposed beyond localhost.
- [ ] `mcp.allowed_origins` set only if browser clients are expected; otherwise leave empty and note that any `Origin` header is then rejected.
- [ ] `permissions.delete=false`, `permissions.archive=false` unless needed; tokens scoped to the minimum required scopes. Review nested `permissions.database.*` / `permissions.server_info.*` switches (keep `drop=false`, `readonly=true` for read-only agents, `php_ini_file_read=false`, `hostname=false`).
- [ ] If the database module is enabled: connection allowlist contains only required databases, accounts are least-privilege, `database.secret` is set via `${ENV:...}`, and `database.export_directory` is writable but outside the web root/workspace and protected.
- [ ] `server_*` tools return host details/PHP config only to tokens that truly need diagnostics; remove the `server_info` scope from other tokens.
- [ ] `rate_limit.enabled=true` with limits appropriate to the client's request patterns.
- [ ] Document root points at `public/`; `storage/`, `.assistant-config` and source files are not web-accessible.
- [ ] `storage/` and workspace owned by the PHP user with least-privilege permissions; logs monitored/backed up as needed.
- [ ] `php bin/assistant.php doctor` passes; review and accept any `[WARN]` items.
- [ ] Cron job for `php bin/assistant.php logs:prune` if long retention is needed (rotation also prunes occasionally).
- [ ] Monitoring/alerting on `security.violation` and `auth.failure` audit events.
- [ ] Backups of the workspace exist outside this server (delete tools are irreversible).

## Known limitations

- **No OAuth/OIDC or per-user identity.** MCP authentication is static bearer tokens configured in a file; token rotation requires editing the config. There is no token management API. `/config-mcp` is a single-administrator raw-configuration/password editor, not a multi-user console.
- **File-backed state.** Rate-limit, session and `/config-mcp` admin-session files rely on local filesystem locks. This is appropriate for a single PHP host; it is not a distributed rate limiter or shared session store for multi-server clusters or shared storage with weak locking. Password changes invalidate `/config-mcp` sessions on this host; a multi-server deployment sharing nothing would need separate password/logout handling.
- **Rate limits are per token, not per IP.** Invalid-token floods are only limited by the web server/WAF.
- **No automatic backups/trash.** Deletions and overwrites are permanent.
- **Redaction is best-effort pattern matching** (see above).
- **Workspace must be on a local filesystem with working `realpath()`/symlink semantics.** Network filesystems with unusual symlink behavior or case-insensitive filesystems may weaken path checks; test in your environment.
- **Binary files cannot be read or written by the text tools** — the server rejects non-UTF-8 content and NUL bytes by design. Archives are handled only as ZIP files via the dedicated ZIP tools.
- **No SSE/streaming responses**; responses are single JSON documents. Very large outputs are bounded by configured limits and pagination.
- **`auth.success` is not recorded.** Audit logs cover authentication failures and subsequent authenticated activity (`tool.call`, `session.created`, etc.), not a separate success event for every request.
- **Database module limitations.** SQL classification is a lexical pre-filter (leading keyword + top-level semicolon counting) layered with read-only statement checks in `QueryExecutor`; it is not a full SQL parser, so least-privilege database accounts are required. Every `db_execute_query` call carries exactly one statement; prepared confirmation operations replay only the frozen statement list stored in the HMAC-signed record. SQLite has no PDO-level per-query timeout interrupt, so `database.max_query_execution_time` is applied as a session cap on MySQL/MariaDB where supported. Confirmation records rely on `database.secret` (set it explicitly) and the cache directory being protected; there is no cross-host confirmation state store.
- **Diagnostics limitations.** Web-server identification is limited to `SERVER_SOFTWARE`/SAPI and degrades to `unknown` under CLI, proxied or hardened hosting. php.ini redaction is line-pattern based (sensitive-looking assignments), not a DLP system; values in included files or non-matching keys are not redacted beyond the configured rules. Process/runtime metrics (CPU, load, disk, systemd, etc.) are intentionally not collected because no shell/OS-specific APIs are used.
- **Database module registers no tools while disabled.** When `modules.database=false`, `database.enabled=false` or `permissions.database.enabled=false`, no `db_*` tools exist and `server_get_database_info` reports `skipped`; enabling the module requires `pdo_mysql`/`pdo_sqlite` and valid allowlisted connections.

---

**P3A - PHP AI Assistant MCP** · Developed by [Azaran-code.ir](https://azaran-code.ir) · [GitHub repository](https://github.com/saeedvir/P3A-MCP)
