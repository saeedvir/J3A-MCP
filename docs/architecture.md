# Architecture

j3a is a single-process Node.js HTTP service with **zero required npm dependencies**.
Everything runs on core modules: `node:http`, `node:crypto`, `node:fs`,
`node:zlib`, `node:sqlite`, `node:os`, `node:v8`. The only optional dependency is
`mysql2` (MySQL/MariaDB connections).

## Request lifecycle

```
HTTP request
   │
   ▼
Application.handle()                    src/app.js
   ├── route: /mcp → transport           /health → health JSON
   │          /config-mcp → config UI    / → metadata, else 404/1007
   ▼
StreamableHttpTransport                  src/mcp/transport.js
   ├── Content-Type must be application/json (415/1005)
   ├── HTTPS check (security.require_https, X-Forwarded-Proto when trusted)
   ├── Host allow-list (403/1002) · Origin allow-list (403/1003)
   ├── Bearer auth → token + scopes (401/1001; audited, no token material)
   ├── Rate limiter, per-token fixed window (429/1003 + Retry-After)
   ├── era detection
   │     modern: MCP-Protocol-Version + Mcp-Method headers
   │     legacy: Mcp-Session-Id session state
   ▼
McpServer                                src/mcp/server.js
   ├── JSON-RPC parse (400/-32700), batch rejection
   ├── modern: header/body agreement (400/-32020…-32022, -32602)
   ├── legacy: session create/validate/expire (400/1006, 404/1007)
   ▼
ToolRegistry + ToolDispatcher             src/mcp/registry.js
   ├── tools/list → visibleFor(effective scopes), name-sorted, cached
   ├── tools/call → scope gate → unknown tools answered -32602 "Unknown tool"
   │                 (denied and missing are indistinguishable)
   └── executes with audit hooks (before/after, redacted arguments)
   ▼
Tool handlers                             src/tools/*.js
   └── services: PathGuard, fs services, db manager, zip, diagnostics
```

All responses are `application/json` (no SSE), with `Cache-Control: no-store`,
`X-Content-Type-Options: nosniff` and a random `X-Request-Id`. Error bodies are
`{"error": {"code": NNNN, "message": ...}}` for HTTP-level failures and
JSON-RPC errors for protocol-level ones.

## Two protocol eras on one endpoint

The same `POST /mcp` speaks two generations of the MCP protocol, selected per
request (both enabled by default; see `mcp.supported_versions`):

**Modern era — `2026-07-28` (stateless).** The client sends
`MCP-Protocol-Version: 2026-07-28`, `Mcp-Method: <body method>` and, for
`tools/call`, `Mcp-Name: <tool>` (RFC 2047-style `=?base64…?=` forms are
accepted). The body's `params._meta` must carry
`io.modelcontextprotocol/protocolVersion` and an object
`io.modelcontextprotocol/clientCapabilities` matching the headers. Any mismatch
→ HTTP 400 with `-32020` (header mismatch), `-32022` (unknown version, reply
lists supported versions) or `-32602`. Every success result carries
`resultType` (`"complete"`) and mirrors its `structuredContent` into
`content[0].text`. `server/discover` returns capabilities,
`supportedVersions`, `instructions`, `ttlMs: 600000`,
`cacheScope: "public"`; `tools/list` is scope-dependent and answers with
`cacheScope: "private"`, `ttlMs: 60000`.

**Legacy era — `2025-11-25`, `2025-06-18`, `2025-03-26` (sessions).** The
client `initialize`s (requesting a version the server negotiates downward),
receives a 48-hex `Mcp-Session-Id` response header, and must present it on
every subsequent request. Sessions are **file-backed** under
`storage/cache/`, bound to the creating token, with a sliding
`session_ttl_seconds` TTL; `DELETE /mcp` terminates one with `204`. Unknown or
foreign session ids get `404/1007`; missing session on a legacy request gets
`400/1006`.

Notifications (requests without `id`) are acknowledged `202` in both eras.
Unknown modern methods → `404/-32601` (including `initialize` in the modern
era — that method belongs to the legacy era).

## Workspace isolation

`PathGuard` (`src/pathguard.js`) confines every filesystem operation to
`workspace.root`. Enforced layers, in order:

1. **Normalization** — control characters, NUL bytes and Windows device names
   are rejected; the path is canonicalized lexically.
2. **Confinement** — absolute paths and `..` escapes are refused; the
   canonical result must stay inside the workspace root.
3. **Symlinks** — a resolved (realpath) target outside the workspace is
   refused even if the lexical path is inside it.
4. **Denied patterns** — `security.denied_paths` globs (default:
   `.env`, `.env.*`, `*.pem`, `*.key`, `.assistant-config*`) are refused for
   read and write.
5. **Protected paths** — the server's own config, log, cache and export
   paths are refused even when they sit inside the workspace.

The guard is the same object every filesystem, ZIP and database-export tool
passes paths through; there is no other way to reach the disk.

## Database layer

```
db_* tools            src/tools/database.js
   │  connection name (or default) + per-connection permissions
   ▼
DatabaseManager       src/db/manager.js
   │  capability layering, result caps, revalidation before execution
   ├── QueryClassifier / SqlBuilder / identifier validation   src/db/sql.js
   ├── SchemaInspector (tables, columns, indexes, FKs, constraints)  src/db/schema.js
   ├── SqliteDriver (node:sqlite) / MysqlDriver (optional mysql2)  src/db/drivers.js
   ├── ConfirmationManager (two-phase workflow)               src/db/confirmation.js
   └── DatabaseExporter (bounded CSV/SQL)                     src/db/exporter.js
```

Key properties:

- **Allowlisted connections only.** A query names a configured connection;
  arbitrary DSNs/credentials cannot be injected at call time.
- **Single-statement lexical classification.** `db_execute_query` classifies
  one statement (read/write/DML/DDL), detects CTEs by their main statement,
  accepts `EXPLAIN` of DML, and rejects multi-statement bodies and
  `INTO OUTFILE`/`INTO DUMPFILE`. The classifier is a pre-filter, not a
  parser — least-privilege database accounts are the final authority.
- **Structured record tools.** `db_get_records` / `db_insert_record` /
  `db_update_record` / `db_delete_record` / `db_count_records` /
  `db_search_records` build parameterized SQL from validated identifiers and
  bound values; unfiltered updates/deletes are refused.
- **Result caps.** `max_result_rows` / `max_result_bytes` truncate with
  `truncated: true`; exports are additionally bounded by `max_export_size` and
  written as basenames into `database.export_directory`.
- **Credential hygiene.** Connection listings and errors never contain
  credentials; `db_get_server_info` reports the engine without exposing DSNs.

### Two-phase confirmation

Write-class and destructive statements (and DDL like `CREATE TABLE`) do not
execute directly. The server returns a **frozen preview**:

```json
{
  "confirmation_required": true,
  "operation_id": "…32 hex…",
  "challenge": "…32 hex…",
  "expires_at": "…", "expires_in_seconds": 300,
  "preview": { "operation": "CREATE", "sql": "…", "connection": "…",
               "consequences": ["Write-class statement requires confirmation…"] }
}
```

The record is stored under `storage/cache/dbconfirmations/`, HMAC-SHA256-signed
over `operation_id|challenge|operation` with `database.secret`, **single-use**
(deleted before `db_confirm_operation` returns), TTL-bound and **bound to the
creating token** (a foreign token cannot confirm). All permission layers are
re-validated at execution time. Replays, wrong challenges, tampered records
and foreign-token attempts burn the record and are audited. `db_cancel_operation`
drops a pending record explicitly. Full detail in
[security.md](security.md#two-phase-confirmation).

## ZIP handling

`src/zip.js` implements a reader and writer on `node:zlib` (no external zip
library) with the classic defenses:

- Zip Slip (absolute / `..` / backslash entry names) rejected
- symlink and encrypted entries rejected
- entry-count, total-size and per-file-size limits
- compression-ratio tripwire (zip-bomb guard, applied past
  `ratio_check_min_bytes`)
- no overwrite without `overwrite: true`; partial extraction rolls back

Archives larger than 4 GiB (ZIP64) are not supported.

## Diagnostics

The `server_*` tools report only what Node core APIs expose: OS family/name,
Node version and engine, a curated set of runtime directives
(`server_get_node_config`), database module state and capability checks
(`server_check_capabilities` reports that no shell execution exists in this
server). There are no process metrics, no OS-specific APIs, and environment
viewing is gated behind `permissions.server_info.env_file_read` with
secret-looking variables (`*password*`, `*secret*`, `*token*`, `*api_key*`,
`*auth*`, `*credential*`, `*private_key*`) replaced by `[redacted]`.

## Logging and audit

`src/logger.js` writes JSON-lines `app.log` / `audit.log` with size-based
rotation (`max_file_bytes`, `max_files`) and retention pruning
(`retention_days`, `logs:prune`). The audit logger records auth failures and
every tool call **without** secrets or file contents; tokens, passwords and
SHA-256 hashes never appear in either log (verified by the test suite).

## Configuration UI

`src/configui.js` serves `/config-mcp`: a sign-in page (scrypt-verified
`admin.password_hash`, server-side session under `storage/cache/config-ui-sessions`,
CSRF tokens on every POST) that renders the raw configuration JSON in a
validated editor. Saves re-run the full `loadConfig` validation before the
file is written atomically; invalid configs are rejected without touching the
disk. While `admin.password_hash` is empty the UI runs on `admin`/`admin`
and shows a persistent warning — acceptable on localhost only.

## Project layout

```
bin/assistant.js            CLI: serve, token:generate, password:hash, doctor,
                            tools:list, logs:prune, help
src/
  app.js                    Bootstrap + HTTP front controller
  config.js                 Strict config loader: interpolation, validation, defaults
  errors.js                 Domain exception hierarchy
  logger.js                 JSON-lines logger + AuditLogger (rotation, redaction)
  security.js               Bearer auth, layered authorization, rate limiter,
                            scrypt password hashing, request validation
  pathguard.js              Workspace confinement
  fsservice.js              File/directory read, write, search, stats services
  zip.js                    ZIP reader/writer on node:zlib (all archive defenses)
  configui.js               /config-mcp controller (sessions, CSRF, validated saves)
  core/http.js              HttpRequest / HttpResponse primitives
  mcp/jsonrpc.js            JSON-RPC constants, envelopes, McpException
  mcp/schema.js             JSON-schema builders, strict Input validation, glob filter
  mcp/registry.js           ToolRegistry / ToolDispatcher (audit hooks) / defineTool
  mcp/server.js             Dual-era protocol methods
  mcp/transport.js          Era detection, headers, auth, sessions, rate limiting
  tools/filesystem.js       26 filesystem + 5 archive tools
  tools/serverinfo.js       6 diagnostics tools
  tools/database.js         30 database tools
  db/sql.js                 Query classification, SQL building, identifier rules
  db/drivers.js             SQLite (node:sqlite) + MySQL/Maria (optional mysql2)
  db/schema.js              SchemaInspector
  db/manager.js             Capability layering, capped execution, revalidation
  db/confirmation.js        HMAC-signed single-use confirmation records
  db/exporter.js            Bounded CSV/SQL exports
storage/                    Runtime state (created automatically)
tests/                      Self-contained suite (node tests/run.js) + smoke.sh
docs/                       This documentation
```

## Tool surface

67 tools registered with the full scope set: **26 filesystem + 5 archive +
30 database + 6 diagnostics**. What a deployment actually exposes is the
intersection with its tokens and permission switches (66 without `db_drop`,
60 without delete/archive scopes, 14 read-only). See
[tools.md](tools.md) for the argument-by-argument reference.
