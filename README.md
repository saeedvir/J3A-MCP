# P3A - Node AI Assistant MCP

A production-oriented, **zero-dependency Node.js 22.5+** server that exposes a single isolated workspace, optional allowlisted databases and native Node.js server diagnostics to AI agents through the **Model Context Protocol (MCP)** over **Streamable HTTP**.

This is a Node.js port of the PHP project [P3A-MCP](https://github.com/saeedvir/P3A-MCP) (PHP 8.3 + ZipArchive + PDO). The port keeps the protocol, security architecture and tool surface; runtime-specific pieces are adapted honestly (details below).

- **No npm install.** Only Node core modules: `node:http`, `node:crypto`, `node:fs`, `node:zlib`, `node:sqlite`, `node:os`, `node:v8`. No build step, no shell execution, no external services.
- **67 MCP tools** across three independently switchable modules:
  - 31 filesystem tools (discovery, reading, searching, editing, directories, permissions, ZIP archives).
  - 30 database tools (discovery/schema inspection, record queries, mutations, bounded CSV/SQL exports) registered only when `modules.database=true`, `database.enabled=true` and `permissions.database.enabled=true` (disabled by default). SQLite works out of the box via built-in `node:sqlite`; MySQL/MariaDB uses the optional `mysql2` package if installed.
  - 6 server diagnostics tools (`server_*`), native Node.js only, read-only.
- **Two-phase human confirmation** for every destructive database operation: frozen preview, single-use HMAC-signed challenge, TTL, token binding and permission re-validation at execution time.
- **Dual-era MCP protocol** on one `POST /mcp` endpoint:
  - Modern `2026-07-28`: stateless, `server/discover`, strict header/body agreement, `resultType` on every result.
  - Legacy `2025-11-25`, `2025-06-18`, `2025-03-26`: `initialize` + `Mcp-Session-Id` sessions, `DELETE` termination.
- **Bearer-token authentication** with SHA-256 hashes only (plaintext tokens are rejected by configuration validation).
- **Password-protected configuration UI** at `/config-mcp`: edit the raw configuration JSON and change the administrator password from a browser. Starts with `admin` / `admin` and shows a persistent warning until the default password is replaced.
- **Layered authorization**: token scopes ∩ server-wide `permissions.*` ∩ module and per-connection grants; tools the caller cannot use are hidden from `tools/list` and rejected as unknown.
- **Central workspace isolation** (`PathGuard`): traversal, absolute paths, symlinks, control characters, device names, protected configuration/log/cache paths and denied filename patterns.
- **Hardened ZIP handling**: Zip Slip, symlink entries, encrypted entries, entry-count/size/ratio limits (zip-bomb protection), no overwrite by default, rollback of partial extraction. Implemented directly on `node:zlib`.
- **Database safety**: allowlisted named connections only, single-statement SQL classification, structured where-filters with bound values, result/row/export size caps, credential redaction, optional read-only mode.
- **Diagnostics safety**: no environment dumps by default, no shell/process execution, `null` + note instead of guesses, env-file view gated by a dedicated permission with secret redaction.
- **Structured JSON-lines logging** (`app.log`, `audit.log`) with size-based rotation, retention pruning and secret/content redaction.
- **File-backed rate limiting** and **file-backed legacy sessions** with sliding expiry.

---

## Requirements

| Requirement | Notes |
|---|---|
| Node.js **22.5+** | Built and tested on Node 24. `node:sqlite` is used for the database module's SQLite driver (built into Node 22.5+). |
| Optional: `mysql2` | `npm install mysql2` only if you enable MySQL/MariaDB connections. Everything else needs zero packages. |

Writable directories: `storage/cache` (sessions, rate-limit state, pending confirmations, config-UI sessions) and `storage/logs` (when logging is enabled), plus `database.export_directory` (default `storage/exports`, created on demand). A workspace directory outside the web root is required.

---

## Quick start

### 1. Copy and edit the configuration

```bash
cp .assistant-config.example .assistant-config
node bin/assistant.js token:generate --id=primary-agent --scopes=read,write --json
```

Paste the printed `config_entry` into `auth.tokens`, and set `workspace.root` to an **existing absolute directory** outside the web root. The example is intentionally unusable until both placeholders are replaced.

- Keep `security.require_https=true` in production. For local testing create a local copy with `"require_https": false` and point `ASSISTANT_CONFIG_PATH` at it.
- The `/config-mcp` administrator password starts as `admin` / `admin` while `admin.password_hash` is empty; change it immediately in the UI. To set it non-interactively: `node bin/assistant.js password:hash --password=...` and paste the digest into `admin.password_hash`.
- The example starts least-privilege: one token with `read` + `write`, `permissions.delete=false`, `permissions.archive=false`, `modules.database=false`.
- To enable databases: set `modules.database=true`, `database.enabled=true`, define least-privilege `database.connections.<name>` entries (use `${ENV:...}` for credentials), set `database.secret` to a long random value, and grant `db_*` scopes to a dedicated token. Start with a `readonly` SQLite connection and `db_read` only.

Configuration is strict JSON; any string may reference environment variables with `${ENV:NAME}` (missing/empty variables fail configuration load).

### 2. Check the installation

```bash
node bin/assistant.js doctor
node bin/assistant.js tools:list
```

`doctor` exits non-zero when a required check fails and prints `[WARN]` for recommended items.

### 3. Serve the endpoint

```bash
node bin/assistant.js serve --port=8080          # production: put HTTPS in front
ASSISTANT_CONFIG_PATH=/path/local-config.json node bin/assistant.js serve  # local HTTP config
```

Then:

```bash
curl -s http://127.0.0.1:8080/health
```

### 4. Connect a client

OpenCode example (`opencode.json`):

```json
{
  "$schema": "https://opencode.ai/config.json",
  "mcp": {
    "servers": {
      "p3a": {
        "type": "remote",
        "url": "http://127.0.0.1:8080/mcp",
        "oauth": false,
        "headers": {
          "Authorization": "Bearer {env:P3A_TOKEN}"
        }
      }
    }
  }
}
```

Any modern MCP client: send `MCP-Protocol-Version: 2026-07-28`, `Mcp-Method` mirroring the body method, and (for `tools/call`) `Mcp-Name` mirroring `params.name`, with `protocolVersion` and `clientCapabilities` under `params._meta`. Legacy clients simply call `initialize` first and reuse the returned `Mcp-Session-Id`.

---

## HTTP endpoints

| Method | Path | Purpose |
|---|---|---|
| `POST` | `/mcp` (configurable) | JSON-RPC request or notification for both protocol eras. |
| `DELETE` | `/mcp` | Terminate a legacy session (`Mcp-Session-Id` header). Returns `204`. |
| `GET` | `/health` (configurable) | Liveness/configuration summary; public by default (`diagnostics.public_health`), otherwise requires bearer auth. |
| `GET` | `/config-mcp` | Administrator sign-in page, or the configuration editor when signed in. |
| `POST` | `/config-mcp` | Login, logout, validated configuration save and administrator password change (CSRF-protected). |
| `GET` | `/` | Service metadata (name, version, MCP/health paths). |

All other methods on `/mcp` return `405` with `Allow: POST, DELETE`; unknown routes return `404` with `{"error":{"code":1007,...}}`. Responses are always `application/json` (no SSE), with `Cache-Control: no-store`, `X-Content-Type-Options: nosniff` and a random `X-Request-Id`.

### Protocol essentials

- Modern era requires `MCP-Protocol-Version: 2026-07-28` matching `params._meta["io.modelcontextprotocol/protocolVersion"]`, an object `params._meta["io.modelcontextprotocol/clientCapabilities"]`, and `Mcp-Method` matching the body `method`; `tools/call` additionally mirrors `Mcp-Name` (RFC 2047-style `=?base64?...?=` supported). Violations are HTTP 400 with `-32020`/`-32022`/`-32602`.
- `server/discover` returns `resultType: "complete"`, `supportedVersions`, `capabilities.tools`, `instructions`, `ttlMs: 600000`, `cacheScope: "public"`.
- `tools/list` is scope-dependent (`cacheScope: "private"`, `ttlMs: 60000`), deterministically sorted by name, with `additionalProperties: false` schemas and MCP annotations.
- Tool execution errors are results with `isError: true` (HTTP 200); unknown or unauthorized tools return JSON-RPC `-32602` `Unknown tool: <name>` without disclosing existence.
- Legacy sessions are 48-hex ids bound to the token, sliding TTL (`mcp.session_ttl_seconds`), `DELETE /mcp` terminates with 204.
- Notifications (no `id`) are acknowledged `202` in both eras.

---

## Tools

Registered by group, sorted deterministically by name. Effective scopes = token scopes ∩ `permissions.*` ∩ module switches.

### Read (scope `read`) — 14 tools
`read_file`, `read_file_lines`, `read_file_chunk`, `list_directory`, `list_directory_recursive`, `get_file_info`, `get_directory_tree`, `get_directory_stats`, `find_files`, `find_empty_directories`, `search_text`, `search_regex`, `zip_list`, `zip_inspect`

### Write (scope `write`) — 11 tools
`create_file`, `write_file`, `append_file`, `replace_in_file`, `replace_lines`, `insert_content`, `create_directory`, `rename_path`, `move_path`, `copy_path`, `set_permissions`

### Delete (scope `delete`) — 2 tools
`delete_file`, `delete_directory`

### Archive (scopes `write` + `archive`, or `delete` + `archive`) — 4 tools
`zip_create`, `zip_add`, `zip_extract` (require `write` + `archive`), `delete_archive` (requires `delete` + `archive`)

### Server diagnostics (scope `server_info`) — 6 tools
`server_get_info`, `server_get_web_server_info`, `server_get_node_info`, `server_get_node_config`, `server_check_capabilities`, `server_get_database_info`

**Node adaptation.** The PHP project's `server_get_php_info` / `server_get_php_config` become `server_get_node_info` / `server_get_node_config` (same count and gating). `server_get_node_config` returns runtime directives (memory limits, uv thread pool, exec argv) and — only with `include_env_file=true` **and** `permissions.server_info.env_file_read=true` — the process environment with secret-looking variables (`password`, `secret`, `token`, `api_key`, `auth`, `credential`, `private_key`, …) replaced by `[redacted]`, mirroring the PHP php.ini redaction.

### Database (scopes `db_*`) — 30 tools
Registered only when `modules.database=true`, `database.enabled=true` and `permissions.database.enabled=true`.

- **Discovery / schema (`db_read`) — 13:** `db_list_connections`, `db_test_connection`, `db_get_server_info`, `db_list_databases`, `db_list_tables`, `db_list_views`, `db_describe_table`, `db_get_columns`, `db_get_indexes`, `db_get_foreign_keys`, `db_get_constraints`, `db_get_table_status`, `db_get_table_relationships`
- **Query / records (`db_read`) — 5:** `db_execute_query` (single statement; reads run directly, writes are capability-checked and confirmation-gated), `db_get_records`, `db_count_records`, `db_search_records`, `db_explain_query`
- **Mutations — 7:** `db_insert_record`, `db_update_record` (`db_write`); `db_delete_record`, `db_truncate_table` (`db_delete`, confirmation-gated); `db_create_table`, `db_alter_table` (`db_schema`; destructive variants confirmation-gated); `db_drop_table` (`db_drop`, off by default)
- **Confirmation lifecycle (`db_read`) — 2:** `db_confirm_operation`, `db_cancel_operation`
- **Export (`db_export`) — 3:** `db_export_table`, `db_export_database`, `db_get_export_status`

Destructive operations return a frozen preview (`confirmation_required: true`, `operation_id`, `challenge`, `expires_at`, `preview`). Present the preview to the user and call `db_confirm_operation` only after explicit approval. Records are HMAC-SHA256-signed over `operation_id|challenge|operation` with `database.secret` (set it explicitly in production), single-use, TTL-bound (`database.confirmation_ttl_seconds`) and token-bound; every permission layer is re-checked before execution. Replays, wrong challenges, foreign tokens and tampered records burn the pending record and are audited.

`where` filters map columns to scalars or `{"operator", "value"}` with `=`, `<>`, `!=`, `<`, `<=`, `>`, `>=`, `LIKE`, `NOT LIKE`, `IN`, `NOT IN`, `IS NULL`, `IS NOT NULL`; values are always bound parameters, identifiers validated and quoted. Unfiltered updates/deletes are refused. SQL classification is a lexical pre-filter (single statement, CTE main-kind detection, `EXPLAIN` of DML, `INTO OUTFILE/DUMPFILE` rejected) — least-privilege database accounts remain the final authority.

---

## CLI

```bash
node bin/assistant.js help
node bin/assistant.js serve [--config=<path>] [--port=<n>] [--host=<addr>]
node bin/assistant.js token:generate [--id=<id>] [--scopes=read,write,...] [--json]
node bin/assistant.js password:hash --password=<pw>
node bin/assistant.js doctor [--config=<path>] [--json]
node bin/assistant.js tools:list [--config=<path>] [--json]
node bin/assistant.js logs:prune [--config=<path>]
```

`token:generate` prints a random `mcp_...` token (CSPRNG, ~256 bits) once, its SHA-256 hash and a ready-to-paste `auth.tokens` entry. `doctor` checks Node version, runtime capabilities, config validity, workspace/storage writability, token setup, HTTPS, admin-password status, protocol versions, scope coverage and — when the database module is enabled — connections, driver availability and `database.secret`.

---

## Project layout

```
bin/assistant.js            CLI: serve, token:generate, password:hash, doctor, tools:list, logs:prune
src/
  app.js                    Bootstrap + HTTP front controller (createServer / Application)
  config.js                 Strict JSON config: ${ENV:...} interpolation, validation, defaults
  errors.js                 Domain exception hierarchy
  logger.js                 JSON-lines logger (rotation, retention, redaction) + AuditLogger
  security.js               Bearer auth, authorization, rate limiter, sessions, request validator,
                            scrypt password hashing
  pathguard.js              Workspace confinement (traversal/symlink/denied/protected paths)
  fsservice.js              FileReader, FileWriter, DirectoryScanner/Manager, FileManager, FileSearcher
  zip.js                    ZIP reader/writer on node:zlib with all archive defenses
  configui.js               /config-mcp controller (login, CSRF, validated atomic saves)
  core/http.js              HttpRequest / HttpResponse
  mcp/jsonrpc.js            JSON-RPC constants + envelopes + McpException
  mcp/schema.js             JSON-schema builders + strict Input validation + PathFilter glob
  mcp/registry.js           ToolRegistry, ToolDispatcher (audit hooks), defineTool
  mcp/server.js             McpServer: dual-era protocol methods
  mcp/transport.js          StreamableHttpTransport: era detection, headers, auth, sessions
  tools/filesystem.js       31 filesystem tools
  tools/serverinfo.js       6 diagnostics tools (Node-adapted)
  tools/database.js         30 database tools
  db/sql.js                 QueryClassifier, SqlBuilder, identifier validation/quoting
  db/drivers.js             SqliteDriver (node:sqlite), MysqlDriver (optional mysql2)
  db/schema.js              SchemaInspector (tables/columns/indexes/FKs/constraints)
  db/manager.js             DatabaseManager: capability layering, capped execution, revalidation
  db/confirmation.js        HMAC-signed single-use confirmation records
  db/exporter.js            Bounded CSV/SQL exports
storage/                    Runtime state (created automatically; keep outside the web root)
tests/                      Self-contained test suite (node tests/run.js)
.assistant-config.example   Sample configuration (copy + edit before use)
```

---

## Testing

```bash
node tests/run.js            # full suite
node tests/run.js mcp        # filter suites by substring
```

Suites cover configuration validation, path-guard isolation, filesystem tools, ZIP safety, the dual-era MCP protocol matrix (headers, eras, sessions, notifications, error codes), authentication/authorization, database tools against hermetic SQLite, the two-phase confirmation workflow, server diagnostics and the config UI. Tests run in isolated temporary directories with their own workspace/storage/config.

---

## Deployment notes

- **HTTPS is mandatory in production** (`security.require_https=true`). Terminate TLS at Apache/Nginx/a load balancer; when proxying, set `security.trust_proxy_headers=true` so the first `X-Forwarded-Proto` value is honored.
- `security.allowed_hosts` restricts the `Host` header; `mcp.allowed_origins` rejects browser cross-origin requests (DNS-rebinding defense). An empty origins list rejects every request carrying an `Origin` header while allowing headerless server-to-server clients.
- Rate limits are per token, fixed-window, file-backed under `storage/cache/ratelimit/`.
- Keep `.assistant-config` (mode 600) and `storage/` outside the document root. The server protects its own config/log/cache/export paths even if they are inside the workspace.
- No automatic backups: delete tools are irreversible. Keep workspace backups outside this server.
- Run `node bin/assistant.js logs:prune` from cron if long log retention matters (rotation prunes occasionally on its own).

## Known limitations (Node port)

- MySQL/MariaDB connections require the optional `mysql2` package (`npm install mysql2`); without it only SQLite (`node:sqlite`) is available.
- SQL classification is a lexical pre-filter, not a full parser — same as the PHP original; least-privilege database accounts are required.
- PCRE-style regexes run through JavaScript `RegExp` (no backtrack limit enforcement; pattern length is capped instead). Most PCRE patterns behave the same; exotic PCRE-only features (`\p{...}` script names differ, possessive quantifiers) are not supported.
- Password hashing uses scrypt in a self-describing digest format (`scrypt$N$r$p$salt$hash`); PHP `password_hash()` bcrypt/argon digests are not portable to this port — set a fresh digest via `password:hash`.
- Diagnostics intentionally do not collect process metrics (CPU load, disk, systemd) — no OS-specific APIs are used.
- ZIP archives larger than 4 GiB (ZIP64) are not supported.

---

**Project:** P3A - Node AI Assistant MCP (Node.js port of [P3A-MCP](https://github.com/saeedvir/P3A-MCP), developed by Azaran-code.ir)
