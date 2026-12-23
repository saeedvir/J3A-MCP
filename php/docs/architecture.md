# Architecture

This document describes how the server is structured, how a request flows through it, where state lives, and how the optional database and server-diagnostics modules integrate.

## Design principles

1. **Framework-free PHP 8.3+.** Only core PHP plus `ext-json` and `ext-zip` are required at runtime. There is no Composer dependency, build step, or shell execution. The optional database module uses PDO with `pdo_mysql`/`pdo_mariadb` or `pdo_sqlite` only when enabled and configured.
2. **Single workspace, single boundary.** Every tool path is resolved through `PathGuard`, which canonicalizes paths, rejects escapes, and checks protected/denied patterns before any filesystem call.
3. **One protocol endpoint, two eras.** `StreamableHttpTransport` speaks modern stateless MCP (`2026-07-28`) and legacy session-based MCP (`2025-11-25`, `2025-06-18`, `2025-03-26`) on the same `POST /mcp` URI.
4. **Tools are declarative and thin.** Each tool has a JSON input schema, a required-scope list, and delegates to a service (`FileReader`, `FileWriter`, `DirectoryManager`, `FileManager`, `FileSearcher`, `ZipManager`).
5. **Fail closed.** Authentication and `permissions.read` cannot be disabled. Plaintext token config is rejected. Unknown tool arguments are rejected. Protected paths cannot be read, written, moved, or deleted.
6. **No secret or content leakage.** Request bodies, file contents and bearer tokens are never written to logs; argument summaries and logger redaction are described in [security.md](security.md).
7. **Single administrator, no framework for the UI.** `/config-mcp` is rendered server-side with plain PHP HTML and a strict CSP/security headers. Configuration edits are validated on a temporary copy with the same `Config::load()` used at bootstrap before the real file is replaced.

## Directory layout

```
public/index.php            HTTP front controller (the only web-exposed PHP file)
router.php                  Router for `php -S` (sets ASSISTANT_BASE_PATH=/)
bin/assistant.php           CLI: token:generate, doctor, tools:list, logs:prune, help
src/
  autoload.php              Autoloader for the Assistant\ namespace
  Bootstrap.php             Builds the service container from Config
  App/Application.php       Routes /mcp, /health, /config-mcp, / and 404s; base-path guard
  ConfigUi/
    ConfigFileManager.php   Fresh config reload, raw read, credential checks, validated atomic saves
    AdminSessionStore.php   Server-side /config-mcp sessions under storage/cache/config-ui-sessions
    ConfigUiController.php  /config-mcp login, CSRF, config editor, password change and HTML rendering
  Core/
    Config.php              Strict JSON config: interpolation, validation, defaults
    Container.php           Minimal lazy service container
    Http/HttpRequest.php    Method, path, headers, body, client IP, secure flag
    Http/HttpResponse.php   JSON/empty responses; header handling and send()
  Exception/Exceptions.php  ConfigException, HttpException, SecurityException hierarchy,
                            ToolException, NotFoundException, RateLimitException, ...
  Security/
    PathGuard.php           Workspace confinement, protected paths, symlink policy
    Authentication.php      Bearer token -> SHA-256 lookup (timing-independent loop)
    Authorization.php       Effective scopes = token scopes ∩ permissions.*
    RateLimiter.php         Fixed-window per-key limiter stored as JSON files
    SessionStore.php        Legacy MCP sessions stored as hashed JSON files
    SecurityValidator.php   HTTPS, Host allow-list, Origin allow-list, client IP; Host+HTTPS-only variant for /config-mcp
  Database/
    DatabaseManager.php     Allowlisted connections, capability checks, query/write execution, operation revalidation
    ConnectionFactory.php   Named PDO connections (mysql/maria/sqlite), sanitized open errors
    Drivers/                MysqlDriver, SqliteDriver: metadata, DDL validation, server info
    Query/                  QueryClassifier (single-statement + kind), SqlBuilder (WHERE/ORDER BY), QueryExecutor, QueryResult
    Schema/SchemaInspector.php  Databases, tables, columns, indexes, constraints, relationships
    Confirmation/ConfirmationManager.php  HMAC-signed single-use confirmation records
    Export/DatabaseExporter.php  Bounded CSV/SQL exports to the protected export directory
  Server/
    OperatingSystemDetector.php, WebServerDetector.php, CapabilityDetector.php
    PhpConfigInspector.php  Effective ini directives + gated, redacted php.ini read
    ServerInfoProvider.php  Aggregates diagnostics payloads
  Filesystem/
    PathResolver.php        Lexical normalization, Windows/device-name/control-char checks
    PathFilter.php          Glob include/exclude filtering
    TextFile.php            UTF-8 validation, line-ending handling, ISO timestamps
    FileReader.php          read_file, read_file_lines, read_file_chunk
    FileWriter.php          create/write/append/replace/insert line operations
    DirectoryScanner.php    Bounded recursive scan skipping excluded dirs/symlinks
    DirectoryManager.php    list, recursive list, tree, stats, find, create, delete
    FileManager.php         copy, move, rename, delete file, chmod, info
    FileSearcher.php        Literal and regex line search with limits
  Archive/ZipManager.php    Safe ZIP create/add/list/inspect/extract/delete
  Logging/
    Logger.php              JSON-lines channels, rotation, pruning, redaction, levels
    AuditLogger.php         Audit events and argument summarization
  Mcp/
    JsonRpc.php             JSON-RPC 2.0 constants/helpers and app error codes
    McpException.php        Exception carrying HTTP status, JSON-RPC code, data, headers
    McpServer.php           Protocol methods for modern and legacy eras
    StreamableHttpTransport.php  HTTP transport: era detection, validation, auth,
                                 rate limit, sessions, response hardening
    Tool/
      ToolInterface.php     name(), definition(), requiredScopes(), execute()
      ClosureTool.php       Closure-backed tool implementation
      ToolRegistry.php      Registration, deterministic sorted listing
      Schema.php            JSON-schema builders
      Input.php             Runtime argument validation helpers
      ToolDispatcher.php    Authorization, execution, error mapping, audit hooks
      FilesystemTools.php   10 discovery/read tools
      EditTools.php         13 create/edit/directory/mutation tools
      SearchTools.php       2 search tools
      ArchiveTools.php      6 ZIP tools
      DatabaseTools.php     30 database discovery/query/mutation/confirmation/export tools
      ServerInfoTools.php   6 server diagnostics tools
tests/                      Self-contained test harness and suites
storage/                    Runtime cache/state and logs (not web-accessible)
```

## Request lifecycle

### HTTP routing

```
Client
  │  POST /mcp  (or DELETE /mcp)
  ▼
public/index.php
  │  Bootstrap::create()  -> Config::load(), Container wiring
  │  HttpRequest::fromGlobals()
  ▼
Application::handle(request, basePath)
  │  base-path guard -> 404 if path is outside configured base
  │  route: mcp.endpoint -> transport
  │         health_endpoint -> health
  │         /config-mcp -> ConfigUiController
  │         / -> service metadata
  ▼
StreamableHttpTransport::handle(request)
```

`public/index.php` computes the base path from `SCRIPT_NAME` (the directory containing `index.php`) or from the `ASSISTANT_BASE_PATH` environment variable when set (for example `router.php` sets `/`). Responses are emitted through `HttpResponse::send()`.

### Configuration UI routing

`ConfigUiController::handle()` is independent of MCP authentication and uses its own cookie/CSRF session flow:

1. `SecurityValidator::validateHostAndHttps()` enforces `security.allowed_hosts` and `security.require_https`; `mcp.allowed_origins` is not applied here because writes use CSRF tokens and `SameSite=Strict`.
2. Only `GET`/`POST` are accepted (`405` HTML with `Allow: GET, POST`); POST bodies are bounded.
3. The current configuration is freshly reloaded (`ConfigFileManager::freshConfig()`), and the `assistant_config_admin` cookie is resolved through `AdminSessionStore` against the current `admin.password_hash`. `GET` renders either the sign-in page or, for a valid session, the editor.
4. `POST action=login` validates the login nonce CSRF token, consumes the per-IP `config_ui_login:<ip>` rate limit, verifies `admin`/password against the current password hash, creates a server-side session and returns the editor. Other actions require a valid authenticated session and session CSRF token.
5. `save_config` validates the submitted raw JSON in `ConfigFileManager::validateAndReplace()` (temporary file in the config directory → `Config::load()` → atomic `rename()`), then reloads the configuration. If `admin.password_hash` changed, the session is destroyed and sign-in is required again.
6. `change_password` verifies the current password, requires a new 8–72-byte password (not `admin`), writes its `password_hash()` digest into the raw config via `updatePasswordHash()`, destroys the old session and issues a fresh one bound to the new hash.
7. `logout` destroys the session. Responses are HTML with `no-store`, `nosniff`, `DENY`, `no-referrer`, `noindex`, same-origin resource policy and a strict CSP; audit events are written without passwords, hashes or config contents.

### MCP transport pipeline

For `/mcp` requests, the transport applies steps in this order:

1. **Request security validation** (`SecurityValidator`):
   - Host allow-list (`security.allowed_hosts`; empty means no Host restriction).
   - Origin allow-list (`mcp.allowed_origins`; any request with an `Origin` header must match an exact entry; requests without `Origin` are allowed).
   - HTTPS enforcement (`security.require_https`; honors `X-Forwarded-Proto` only when `security.trust_proxy_headers=true`).
   - Failures return `400`/`403` with JSON-RPC error code `1006` (bad request) or `1002` (forbidden), and are logged as security violations where applicable.
2. **Bearer authentication** (`Authentication`): requires `Authorization: Bearer <token>`. Tokens shorter than 16 or longer than 512 characters are rejected. The SHA-256 of the presented token is compared with every configured `token_sha256` using `hash_equals`, and all entries are scanned so timing does not reveal token position. Failures return `401` with code `1001`, `WWW-Authenticate: Bearer realm="mcp", error="invalid_token"`, and an `auth.failure` audit record with a reason (`missing_authorization`, `malformed_authorization`, `invalid_token_length`, `invalid_token`).
3. **Rate limiting** (`RateLimiter`): fixed-window counter keyed by `token:<token-id>`. Exceeding the quota returns `429` with code `1003` and a `Retry-After` header.
4. **Method dispatch**:
   - `POST` → parse and handle the JSON-RPC message (both eras).
   - `DELETE` → terminate a legacy session (`204`).
   - Anything else → `405` code `1008` with `Allow: POST, DELETE`.
5. **Response finalization**: every transport response receives `Cache-Control: no-store`, `X-Content-Type-Options: nosniff`, and a random 16-hex-character `X-Request-Id`.

### Era detection (POST)

After JSON parsing and JSON-RPC envelope checks, the transport selects modern or legacy semantics:

| Condition | Era |
|---|---|
| No `Mcp-Session-Id` header and method is `server/discover` | Modern |
| No `Mcp-Session-Id` header and `MCP-Protocol-Version` header is present and not one of the configured legacy versions | Modern (even for legacy-only method names such as `initialize`, which then returns `404` / `-32601`) |
| No `Mcp-Session-Id` header, no version header, method is not `initialize`, body `_meta["io.modelcontextprotocol/protocolVersion"]` is present and not a legacy version | Modern |
| Otherwise | Legacy |

In practice: a legacy `initialize` without modern headers is legacy; any request carrying `Mcp-Session-Id` is handled by the legacy session branch; modern clients must send the `MCP-Protocol-Version` header.

### Modern era (`2026-07-28`)

Stateless — no session is created or read. The transport validates:

- `MCP-Protocol-Version` header is present, supported by the server, and equal to `params._meta["io.modelcontextprotocol/protocolVersion"]`.
- `params._meta["io.modelcontextprotocol/clientCapabilities"]` exists and is an object.
- `Mcp-Method` header equals the body `method`.
- For `tools/call`: `Mcp-Name` header is present and matches body `params.name`. `Mcp-Name` supports RFC 2047-style Base64 encoding: `=?base64?<base64>?=` (for names containing spaces or non-ASCII characters).
- Notifications (messages without `id`) are acknowledged with `202` and an empty body after header validation.

Errors use HTTP `400` with `-32020` (header/body mismatch), `-32022` with `data: {supported, requested}` (unsupported version), or `-32602` (missing/invalid params). Unknown modern methods return HTTP `404` with `-32601`.

`McpServer::handleModern` implements `server/discover`, `ping`, `tools/list`, and `tools/call`:

- `server/discover` returns `resultType: "complete"`, `supportedVersions`, `capabilities: {tools: {}}`, `_meta["io.modelcontextprotocol/serverInfo"]`, `instructions`, `ttlMs: 600000`, `cacheScope: "public"`.
- `tools/list` returns `resultType`, `tools`, `ttlMs: 60000`, `cacheScope: "private"` (the visible list depends on token scopes), and `_meta` server info.
- Every result carries `resultType: "complete"` and `_meta["io.modelcontextprotocol/serverInfo"]`.

Modern clients first call `server/discover` and can use the returned `supportedVersions`; older clients that expect the legacy handshake are supported through the legacy branch.

### Legacy era (`2025-11-25`, `2025-06-18`, `2025-03-26`)

- `initialize` must be a request (has an `id`). The requested `params.protocolVersion` is used if it is one of the configured legacy versions; otherwise the first configured legacy version is negotiated (with the example config, `2025-11-25`). A session is created and its id returned in the `Mcp-Session-Id` header. The result has no `resultType` and no caching hints.
- Subsequent requests require `Mcp-Session-Id`. The session must exist, be unexpired, and belong to the authenticating token; otherwise the server returns `404` code `1007` (a missing header returns `400` code `1006`).
- If `MCP-Protocol-Version` is sent on a legacy session request, it must equal the session's negotiated version; otherwise `400` `-32022` with `data.supported = [session version]`.
- Session access refreshes `last_seen` and sliding `expires_at` (TTL = `mcp.session_ttl_seconds`).
- Notifications without `id` return `202` with an empty body.
- `tools/list` and `tools/call` behave as in modern era but without `resultType`/caching metadata; `ping` returns `{}`.
- `DELETE /mcp` with `Mcp-Session-Id` removes the session and returns `204`.
- If `mcp.legacy_sessions=false`, `initialize` returns `400` `-32022` and other legacy requests return `400` code `1006`; `DELETE` returns `405`.

## Tool architecture

```
McpServer::handleModern / handleLegacy
  └─ tools/list ──> ToolDispatcher::definitionsFor(tokenScopes)
  │                    └─ Authorization::effectiveScopes()
  │                    └─ ToolRegistry::visibleFor(effectiveScopes)
  │
  └─ tools/call ──> ToolDispatcher::call(name, arguments, tokenScopes, context)
                       ├─ ToolRegistry::get(name)                 (unknown -> -32602)
                       ├─ scope check: missing scopes -> -32602 "Unknown tool: <name>"
                       ├─ Tool::execute(arguments, context)
                       │    ├─ Input::assertKnown / required / optional validation
                       │    └─ Service call (FileReader, FileWriter, ..., ZipManager)
                       └─ result mapping:
                            success -> {content:[{type:text,text:<json>}],
                                        structuredContent: <data>, isError: false}
                            AssistantException -> {content:[{type:text,text:<message>}],
                                                   isError: true}
```

Key behaviors:

- **Deterministic listing.** `ToolRegistry::all()` sorts tools by name; `tools/list` returns them in that order.
- **Authorization by visibility.** A tool whose required scopes are not all effective is omitted from `tools/list` and returns JSON-RPC `-32602` ("Unknown tool") on `tools/call`; the server does not reveal that the tool exists.
- **Two error layers.**
  - Protocol errors (JSON-RPC `error`) for malformed requests, unknown methods, unknown/unauthorized tools, header/version mismatches, auth/rate-limit failures.
  - Tool execution errors (`result.isError: true`) for validation failures inside a tool (including unknown arguments), missing files, protected paths, limit violations and other domain errors.
- **Argument validation.** Each tool declares a strict JSON Schema (`additionalProperties: false`). Inside `execute()`, `Input::assertKnown` also rejects unknown keys at runtime (producing `isError: true`), and `Input` helpers enforce required/optional types and length bounds.
- **Audit hooks.** `ToolDispatcher` records `tool.call` for every executed tool (success or failure) and records a `file.mutation` event for tools whose schema is not marked `readOnlyHint`. Sensitive argument values are summarized/redacted by `AuditLogger`.

The 67 tools are split across six providers: `FilesystemTools` (10 read/discovery tools), `EditTools` (13 create/edit/directory/mutation tools), `SearchTools` (2 search tools), `ArchiveTools` (6 ZIP tools), `DatabaseTools` (30 database tools, registered only when the database module is enabled), and `ServerInfoTools` (6 diagnostics tools, registered unless `modules.server_info=false`). See [mcp.md](mcp.md#tool-reference) for the complete list.

### Database tools and two-phase confirmation

Database tools never see credentials or connection strings from arguments: they accept only a configured connection name, and `ConnectionFactory` resolves it against the `database.connections` allowlist. `DatabaseManager::requireCapability()` layers the checks:

1. Module enabled (`modules.database`, `database.enabled` and `permissions.database.enabled`).
2. Token scope (`db_read`, `db_write`, `db_delete`, `db_schema`, `db_export`, `db_drop`) via `Authorization::assertAllowed()`.
3. Global permission (`permissions.database.*`, including `readonly`).
4. Per-connection grant (`database.connections.<name>.permissions.*`).
5. Read-only overrides (`permissions.database.readonly`, `connections.<name>.readonly`) — never applied to read/connect.

SQL from `db_execute_query` is classified by `QueryClassifier` (single-statement enforcement outside quotes/comments; leading-keyword kind detection including CTE main-statement kinds and `EXPLAIN` inner statements; `SELECT ... INTO OUTFILE/DUMPFILE` rejected) and `QueryExecutor` re-checks that read calls only allow `SELECT`/`SHOW`/`DESCRIBE`/`EXPLAIN`. Statements are executed with native prepared statements (`ATTR_EMULATE_PREPARES=false`) and bound values typed as null/int/string. `db_explain_query` only accepts `SELECT`. Result rows/bytes are capped, cells clipped, and binary cells base64-encoded. Structuring tools (`db_get_records`, `db_insert_record`, `db_update_record`, `db_delete_record`, `db_create_table`, `db_alter_table`) build SQL through validated identifier quoting and parameter binding, qualifying tables with an explicit `database` argument on MySQL/MariaDB.

Destructive operations are frozen into a confirmation record by `ConfirmationManager::prepare()` (stored at `storage/cache_directory/dbconfirmations/<sha256(operation_id)>.json`, HMAC-signed with `database.secret`). `db_confirm_operation` validates ownership, expiry, HMAC, challenge and record structure, atomically claims and deletes the record before execution (single-use), calls `DatabaseManager::revalidateOperation()` to re-check all permission layers (before executing), then executes the stored frozen statements (SQLite runs the statement list inside a transaction). Malformed or corrupt records are rejected and removed; rejected attempts burn the record and are audited.

### Server diagnostics

`ServerInfoProvider` aggregates `OperatingSystemDetector`, `WebServerDetector`, `CapabilityDetector` and `PhpConfigInspector`. Detection is reflection/constant based only: no `phpinfo()`, no shell or process execution, and client-supplied headers are never used to identify the web server. Unknown values are reported as `null` with a `note` rather than guessed. `server_get_php_config` returns the raw loaded php.ini file only when the request explicitly asks for it and `permissions.server_info.php_ini_file_read=true`, and replaces sensitive lines with `[redacted]` in either case. `server_get_database_info` reports curated connection metadata and skips probing entirely when the database module is disabled.

## Storage and state

All runtime state lives under `storage/` (paths configured by `storage.cache_directory` and `logging.directory`, resolved relative to the project root unless absolute; `.htaccess`/`.gitignore` files deny or ignore the directory).

| Path | Content | Behavior |
|---|---|---|
| `storage/cache/sessions/<sha256(session-id)>.json` | Legacy session: `id`, `token_id`, `protocol_version`, `client_info`, `created_at`, `last_seen`, `expires_at` | Session id is 48 lowercase hex characters; filename is its SHA-256. Stored session id is validated on read. Expired sessions are deleted when accessed. `SessionStore::cleanup()` removes expired, stale, or corrupt `*.json` session files. |
| `storage/cache/ratelimit/<sha256(key)>.json` | Fixed-window counter: `window_start`, `count` | Keys are `token:<token-id>` for MCP requests and `config_ui_login:<client-ip>` for `/config-mcp` sign-ins; only the hash is used in the filename and the raw key is never stored. Window rolls over when elapsed or when the clock moves backwards; blocked requests do not increment the counter. Disabled limiter writes nothing. |
| `storage/cache/config-ui-sessions/<sha256(session-id)>.json` | `/config-mcp` admin session: `expires_at`, `csrf`, `credential` (fingerprint of the current `admin.password_hash`) | Cookie holds the random 64-hex session id; file stores only its SHA-256 name, a 32-hex CSRF token, a 30-minute expiry and a hash-derived credential fingerprint. Mode `0600`. Destroyed on logout, password change or hash mismatch; expired/corrupt files deleted lazily and opportunistically. |
| `storage/cache/dbconfirmations/<sha256(operation-id)>.json` | Pending destructive database operation: `operation_id`, `token_id`, `challenge`, `operation` (frozen action/connection/statements), `hmac`, `created_at`, `expires_at` | Created only by destructive/confirmation-gated database tools; deleted on confirm, cancel, rejection or expiry. Single-use and token-bound. |
| `database.export_directory` (default `storage/exports/`) | CSV/SQL database exports (`export-YYYYMMDD-HHMMSS-<table>-<random>.<ext>`) | Created on demand by `DatabaseExporter`; protected from workspace tools and never web-served. SQL exports wrap rows in `BEGIN;`/`COMMIT;`. |
| `storage/logs/app.log` (+ `.1`, `.2`, ...) | Operational events (`debug`/`info`/`warning`/`error`) | JSON lines; size-based rotation (`logging.max_file_bytes`), keeps `logging.max_files` total files (active plus rotations), occasional automatic `prune()` of rotated files older than `logging.retention_days`. |
| `storage/logs/audit.log` (+ rotations) | Security and audit events | Same JSON-lines format and rotation. |

Workspace files are never stored under `storage/`; they remain in `workspace.root`. The server does not cache file contents.

### Log record shape

Every line is one JSON object:

```json
{"timestamp":"2026-01-01T12:00:00+00:00","level":"info","event":"tool.call","context":{...}}
```

- `app.log` events include `mcp.request`, `http.rejected`, `http.unhandled_exception`, `mcp.internal_error`, `tool.internal_error`.
- `audit.log` events include `auth.failure`, `security.violation`, `tool.call`, `file.mutation`, `session.created`, `session.terminated`, database events `db.connection.opened`, `db.query`, `db.mutation`, `db.export`, `db.confirmation.created`, `db.confirmation.executed`, `db.confirmation.rejected`, and config UI events `config_ui.login_success`, `config_ui.login_failed`, `config_ui.login_rate_limited`, `config_ui.login_csrf_rejected`, `config_ui.csrf_rejected`, `config_ui.config_saved`, `config_ui.config_save_failed`, `config_ui.password_changed`, `config_ui.password_change_failed`, `config_ui.session_revoked`, `config_ui.logout`.

Redaction is applied twice: `AuditLogger::summarizeArguments` replaces sensitive argument values with `[redacted N bytes]`, then `Logger::redact` recursively overwrites keys matching token/authorization/password/secret/content/body regexes with `[redacted]`, replaces `Bearer <value>` strings with `Bearer [redacted]`, and clips long strings to 500 characters plus an ellipsis. See [security.md](security.md#logging-and-redaction).

## Configuration and bootstrapping

`Config::load($path, $projectRoot)`:

1. Resolves the config path: explicit path → `ASSISTANT_CONFIG_PATH` → `<projectRoot>/.assistant-config`.
2. Parses strict JSON (object root only).
3. Interpolates `${ENV:NAME}` placeholders; a missing or empty environment variable is a configuration error.
4. Normalizes and validates each section, filling defaults, resolving relative paths, requiring `workspace.root` to be an existing readable directory that is not a filesystem root, and verifying that cache and log directories are writable (creating them when needed).
5. Returns an immutable-ish `Config` object with dotted-path `get()` access and a non-secret `safeSummary()`.

`Bootstrap::create(?string $configPath)` wires the container: config, logger, audit logger, security services, filesystem services, ZIP manager, tool registry/providers, dispatcher, MCP server, transport, config UI controller and application. Details of every key are in [configuration.md](configuration.md).

## Error model

Three layers of errors are used:

1. **Domain exceptions** (`src/Exception/Exceptions.php`): `ConfigException`, `HttpException`, `AuthenticationException`, `AuthorizationException`, `SecurityException`, `PathException`, `NotFoundException`, `ConflictException`, `LimitException`, `ToolException`, `RateLimitException`, `ToolNotFoundException`, etc. Thrown by services and tools.
2. **Tool layer**: `ToolDispatcher` converts any `AssistantException` thrown by a tool into an MCP tool result with `isError: true` and the exception message as text. Unexpected throwables are logged as `tool.internal_error` and returned as `"Internal tool error."` without stack traces. `ToolNotFoundException` becomes JSON-RPC `-32602`.
3. **Transport layer**: `McpException` carries an HTTP status, JSON-RPC code, optional `data` and headers. Standard codes are `-32700`, `-32600`, `-32601`, `-32602`, `-32603`; MCP codes are `-32020` (header mismatch) and `-32022` (unsupported version). Application codes are positive 1000-series values (`1001` unauthorized, `1002` forbidden, `1003` rate limited, `1004` payload too large, `1005` unsupported media type, `1006` bad request, `1007` not found, `1008` method not allowed, `1009` internal error). Unexpected transport exceptions are logged and returned as HTTP `500` with code `1009`.

Transport error responses include `jsonrpc: "2.0"` and omit `id` when no valid request id could be determined.

## Module registration and extension

Modules are optional tool providers wired into the same `ToolRegistry` and `ToolDispatcher`, so authorization, visibility, deterministic ordering, auditing and error mapping work unchanged.

- **Database module** (`src/Database/`, `DatabaseTools`): registered in `Bootstrap` only when `modules.database=true`; every capability additionally requires `database.enabled=true` and `permissions.database.enabled=true`. Configuration is validated fail-closed in `Config::normalizeAndValidate()`/`databaseConnections()`: connection names form an allowlist, drivers are limited to `mysql`/`maria`/`sqlite`, and `default_connection` must exist when connections are configured. Credentials stay in config/env and are never returned by tools or written to logs.
- **Diagnostics module** (`src/Server/`, `ServerInfoTools`): registered unless `modules.server_info=false`; each tool requires the `server_info` scope plus its fine-grained `permissions.server_info.*` switch.

To add another module, follow the same pattern: validate its configuration section in `Config`, add its scopes to `Config::SCOPES` and `Authorization` (with a matching `moduleEnabled()` branch), extend `AuditLogger::SENSITIVE_KEYS` for any secret-bearing arguments, register a new `ClosureTool` provider from `Bootstrap`, and add a suite under `tests/suites/` that covers scope visibility, success and failure paths. Keep module state under `storage/` or a configured protected directory, never inside the agent workspace, and never use shell execution to implement it.

---

**P3A - PHP AI Assistant MCP** · Developed by [Azaran-code.ir](https://azaran-code.ir) · [GitHub repository](https://github.com/saeedvir/P3A-MCP)
