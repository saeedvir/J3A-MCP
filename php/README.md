![P3A — PHP AI Assistant MCP](p3a-mcp-intro.png)

# P3A - PHP AI Assistant MCP

Developed by [Azaran-code.ir](https://azaran-code.ir) · Repository: [github.com/saeedvir/P3A-MCP](https://github.com/saeedvir/P3A-MCP)

A production-oriented, framework-free **PHP 8.3+** server that exposes a single isolated workspace, optional allowlisted databases and native PHP server diagnostics to AI agents through the **Model Context Protocol (MCP)** over **Streamable HTTP** (with optional light co-existence on the same endpoint).

It is designed for Linux shared hosting: plain PHP files, no Composer install, no Node/Python/Docker/Redis, no shell execution, and no database dependency unless the optional database module is enabled. Every filesystem operation is validated centrally and confined to one configured workspace directory.

- **67 MCP tools** across three independently switchable modules:
  - 31 filesystem tools (discovery, reading, searching, editing, directories, permissions, ZIP archives).
  - 30 database tools (discovery/schema inspection, record queries, mutations, bounded CSV/SQL exports) registered only when `modules.database=true`, `database.enabled=true` and `permissions.database.enabled=true` (disabled by default).
  - 6 server diagnostics tools (`server_*`), native PHP only, read-only, registered unless `modules.server_info=false`.
- **Two-phase human confirmation** for every destructive database operation (filtered delete, truncate, drop, destructive DDL and destructive/write-class `db_execute_query` statements): frozen preview, single-use HMAC-signed challenge, TTL, token binding and permission re-validation at execution time.
- **Dual-era MCP protocol** on one `POST /mcp` endpoint:
  - Modern `2026-07-28`: stateless, `server/discover`, strict header/body agreement, `resultType` on every result.
  - Legacy `2025-11-25`, `2025-06-18`, `2025-03-26`: `initialize` + `Mcp-Session-Id` sessions, `DELETE` termination.
- **Bearer-token authentication** with SHA-256 hashes only (plaintext tokens are rejected by configuration validation).
- **Password-protected configuration UI** at `/config-mcp`: edit the raw configuration JSON and change the administrator password from a browser. Starts with `admin` / `admin` (persisted as `admin.password_hash` once changed) and shows a persistent warning until the default password is replaced.
- **Layered authorization**: token scopes ∩ server-wide `permissions.*` ∩ module and per-connection grants; tools the caller cannot use are hidden from `tools/list` and rejected as unknown.
- **Central workspace isolation** (`PathGuard`): traversal, absolute paths, symlinks, control characters, device names, protected configuration/log/cache paths and denied filename patterns.
- **Hardened ZIP handling**: Zip Slip, symlink entries, encrypted entries, entry-count/size/ratio limits (zip-bomb protection), streaming byte caps, no overwrite by default, rollback of partial extraction.
- **Database safety**: allowlisted named connections only (no agent-supplied hosts/credentials), prepared statements, single-statement enforcement, read-only statement filtering, result/row/export size caps, credential redaction, and an optional read-only mode.
- **Diagnostics safety**: no `phpinfo()`, no shell/process execution, detected-vs-unknown reporting, php.ini reads gated by `permissions.server_info.php_ini_file_read` with line redaction.
- **Structured JSON-lines logging** (`app.log`, `audit.log`) with size-based rotation, retention pruning and secret/content redaction.
- **File-backed rate limiting** and **file-backed legacy sessions** with sliding expiry.
- Tested with an automated suite (`php tests/run.php`, 100 tests across 12 suites, including hermetic SQLite database tests, live MySQL driver tests and `/config-mcp` UI/controller tests) and live-tested against a real OpenCode `2.6.4` client (discovery, `tools/list`, `tools/call` through Code Mode).

The database module is disabled by default (`.assistant-config.example` keeps it off) and uses PDO only when enabled. See [docs/architecture.md](docs/architecture.md#module-registration-and-extension) for the module architecture.

---

## Requirements

| Requirement | Notes |
|---|---|
| PHP **8.3+** | CLI and web SAPI (PHP-FPM, mod_php, LiteSpeed, CGI). |
| `ext-json` | Required. |
| `ext-zip` | Required for archive tools. |
| `ext-pdo` + `pdo_mysql` / `pdo_mariadb` and/or `pdo_sqlite` | Required only when the database module is enabled; checked by `doctor`. |
| `ext-mbstring`, `ext-fileinfo`, `ext-zlib` | Recommended (UTF-8 handling, MIME detection, compression). |
| Writable directories | `storage/cache` (sessions, rate-limit state, pending database confirmations and `/config-mcp` sessions) and `storage/logs` (when logging is enabled). Also `database.export_directory` (default `storage/exports`, created on demand) when the database module is enabled. |
| A workspace directory | Must exist, be readable/writable by PHP, outside the public web root. |
| Writable configuration location (optional) | To save changes or change the password from `/config-mcp`, `.assistant-config` and its directory must be writable by the PHP user (atomic validated replacement uses a temporary file in the same directory). |

`token:generate` uses `random_bytes()` (PHP core CSPRNG); no additional extension is required.

No Composer, no build step, no external services.

---

## Quick start

### 1. Copy and edit the configuration

```bash
cp .assistant-config.example .assistant-config
```

Edit `.assistant-config`:

- Set `workspace.root` to an **existing absolute directory** outside the web root (for example `/home/USERNAME/private/assistant-workspace`). The example uses a placeholder and is intentionally not usable until edited.
- Keep `security.require_https` as `true` in production.
- The `/config-mcp` administrator password starts as `admin` / `admin` while `admin.password_hash` is empty. Sign in at `https://assistant.example.com/config-mcp` and change it immediately; the page and `doctor` warn until you do. To set it non-interactively, put a `password_hash()` digest in `admin.password_hash` (a plaintext value is rejected).
- The example starts least-privilege: one token with `read` + `write` scopes, `permissions.delete=false`, `permissions.archive=false`, `modules.database=false` (with `database.enabled=false`), `modules.server_info=true`, `permissions.database.drop=false`, `permissions.server_info.php_ini_file_read=false` and `permissions.server_info.hostname=false`.
- To enable database access, set `modules.database=true` and `database.enabled=true` (keep `permissions.database.enabled=true`, its default), define least-privilege `database.connections.<name>` entries (using `${ENV:...}` for credentials), set `database.secret` to a long random value, and grant the required `db_*` scopes to a dedicated token. Start with a `readonly` connection and `db_read` only.

Configuration is strict JSON (no comments, no trailing commas). Strings may reference environment variables with `${ENV:NAME}`.

The config file is read from `.assistant-config` in the project root, or from the path in the `ASSISTANT_CONFIG_PATH` environment variable, or `--config=<path>` for CLI commands.

### 2. Generate a bearer token and store only its hash

```bash
php bin/assistant.php token:generate --id=primary-agent --scopes=read,write --json
```

Copy the generated `config_entry` object into `auth.tokens` in `.assistant-config`, replacing the placeholder entry. The plaintext token is printed once and never stored by the server; add it to the client's secret store or environment.

Plaintext `"token"` keys in the config are rejected. `token_sha256` must be a 64-character lowercase hex SHA-256 hash.

### 3. Check the installation

```bash
php bin/assistant.php doctor
php bin/assistant.php tools:list
```

`doctor` exits non-zero when a required check fails and prints `[WARN]` for recommended items (for example HTTPS disabled during local development).

### 4. Serve the endpoint

**Production (Apache shared hosting, recommended):** point the document root at `public/` and upload the project outside or at the same level. See [docs/deployment.md](docs/deployment.md).

**Local development (PHP built-in server):**

```bash
php -S 127.0.0.1:8080 router.php
```

`router.php` sets `ASSISTANT_BASE_PATH=/` and routes every request through `public/index.php`. The example config requires HTTPS, so for local HTTP testing create a local copy of the config with `"require_https": false` and point `ASSISTANT_CONFIG_PATH` at it:

```bash
ASSISTANT_CONFIG_PATH=/path/to/local-config.json php -S 127.0.0.1:8080 router.php
```

Then:

```bash
curl -s http://127.0.0.1:8080/health
```

### 5. Connect a client

Example OpenCode configuration (`.opencode/opencode.json` or `opencode.json`), using the server's default endpoint:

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

Export `P3A_TOKEN` in the environment where OpenCode runs. OpenCode `2.6.4` was verified to call `server/discover`, `tools/list`, and `tools/call` (through its Code Mode `tools.p3a.*` bridge) against this server.

---

## HTTP endpoints

| Method | Path | Purpose |
|---|---|---|
| `POST` | `/mcp` (configurable) | JSON-RPC request or notification for both protocol eras. |
| `DELETE` | `/mcp` | Terminate a legacy session (`Mcp-Session-Id` header). Returns `204`. |
| `GET` | `/health` (configurable) | Liveness/configuration summary; public by default (`diagnostics.public_health`), otherwise requires bearer auth. |
| `GET` | `/config-mcp` | Administrator sign-in page, or the configuration editor when signed in. |
| `POST` | `/config-mcp` | Login, logout, validated configuration save and administrator password change (CSRF-protected forms). |
| `GET` | `/` | Service metadata (name, version, MCP/health paths). |

All other methods on `/mcp` return `405` with `Allow: POST, DELETE`; unknown routes return `404` with `{"error":{"code":1007,...}}`. Responses are always `application/json` (no SSE streams), with `Cache-Control: no-store`, `X-Content-Type-Options: nosniff`, and `X-Request-Id` on MCP transport responses.

`/config-mcp` returns HTML (`text/html; charset=utf-8`) with its own headers: `Cache-Control: no-store, max-age=0`, `Pragma: no-cache`, `X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`, `Referrer-Policy: no-referrer`, `X-Robots-Tag: noindex, nofollow`, `Cross-Origin-Resource-Policy: same-origin` and a strict `Content-Security-Policy`. It is reserved: `mcp.endpoint` and `diagnostics.health_endpoint` cannot be set to `/config-mcp`. Unknown subpaths such as `/config-mcp/unknown` stay JSON `404`s. The UI applies the same HTTPS (`security.require_https`) and Host allow-list (`security.allowed_hosts`) checks as `/mcp`, enforces CSRF tokens on its forms and rate-limits failed sign-ins per client IP (`Retry-After` seconds on `429`).

All `/mcp` responses are JSON-RPC 2.0 envelopes, including transport-level errors (auth, rate limit, payload size, method not allowed). See [docs/mcp.md](docs/mcp.md) for the full protocol reference, and [docs/security.md](docs/security.md#admin-ui-authentication-config-mcp) for `/config-mcp` session, password and configuration-write safeguards.

---

## Tools

Tools are registered by group and sorted deterministically by name. Each tool declares the scopes it requires; the effective scopes are the intersection of the token's scopes and `permissions.<scope>`.

### Read (scope: `read`) — 14 tools

`read_file`, `read_file_lines`, `read_file_chunk`, `list_directory`, `list_directory_recursive`, `get_file_info`, `get_directory_tree`, `get_directory_stats`, `find_files`, `find_empty_directories`, `search_text`, `search_regex`, `zip_list`, `zip_inspect`

### Write (scope: `write`) — 11 tools

`create_file`, `write_file`, `append_file`, `replace_in_file`, `replace_lines`, `insert_content`, `create_directory`, `rename_path`, `move_path`, `copy_path`, `set_permissions`

### Delete (scope: `delete`) — 2 tools

`delete_file`, `delete_directory`

### Archive (scopes: `write` + `archive`, or `delete` + `archive`) — 4 tools

`zip_create`, `zip_add`, `zip_extract` (require `write` + `archive`), `delete_archive` (requires `delete` + `archive`)

### Server diagnostics (scope: `server_info`) — 6 tools

`server_get_info`, `server_get_web_server_info`, `server_get_php_info`, `server_get_php_config`, `server_check_capabilities`, `server_get_database_info` — registered unless `modules.server_info=false`; each tool additionally requires its `permissions.server_info.*` switch (`general`, `web_server_info`, `php_info`, `php_config`, `database_info`) and `server_get_php_config` only returns the raw php.ini when `include_ini_file=true` and `php_ini_file_read=true` (redacted either way).

### Database (scopes: `db_read`, `db_write`, `db_delete`, `db_schema`, `db_export`, `db_drop`) — 30 tools

Registered only when `modules.database=true`, `database.enabled=true` and `permissions.database.enabled=true` and only against allowlisted `database.connections` entries (default driver set: `mysql`, `maria`, `sqlite`). All agent-facing arguments are validation/schema-level only: SQL text is rejected in structure tools, values are bound, and destructive operations require two-phase confirmation.

- **Discovery / schema inspection (`db_read`) — 13:** `db_list_connections`, `db_test_connection`, `db_get_server_info`, `db_list_databases`, `db_list_tables`, `db_list_views`, `db_describe_table`, `db_get_columns`, `db_get_indexes`, `db_get_foreign_keys`, `db_get_constraints`, `db_get_table_status`, `db_get_table_relationships`.
- **Query / record reads (`db_read`) — 5:** `db_execute_query` (single statement; `SELECT`/`SHOW`/`DESCRIBE`/`EXPLAIN` run directly), `db_get_records`, `db_count_records`, `db_search_records`, `db_explain_query`.
- **Mutations (`db_write`/`db_delete`/`db_schema`/`db_drop`) — 7:** `db_insert_record`, `db_update_record`, `db_delete_record` (confirmation-gated), `db_create_table`, `db_alter_table`, `db_truncate_table` (confirmation-gated), `db_drop_table` (confirmation-gated).
- **Confirmation lifecycle (`db_read`) — 2:** `db_confirm_operation`, `db_cancel_operation`.
- **Export (`db_export`) — 3:** `db_export_table`, `db_export_database`, `db_get_export_status`.

Destructive operations return a frozen preview (`confirmation_required: true`, `operation_id`, `challenge`, `expires_at`, `preview`). Present the preview to the user and call `db_confirm_operation` only after explicit approval; challenges are single-use, HMAC-signed, time-limited, token-bound and re-validated before execution. See [docs/mcp.md](docs/mcp.md#confirmation-workflow-2-tools-declared-scope-db_read) and [docs/security.md](docs/security.md#database-module-security).

### Visible tool counts

Filesystem tools (default permissions):

| Effective scopes | Visible filesystem tools |
|---|---|
| `read` | 14 |
| `read`, `write` | 25 |
| `read`, `write`, `delete` | 27 |
| `read`, `write`, `archive` | 28 |
| `read`, `write`, `delete`, `archive` | 31 |

Module scopes are additive: `db_read` adds 20 tools, `+db_write` 2, `+db_delete` 2, `+db_schema` 2, `+db_export` 3, `+db_drop` 1 (30 total); `server_info` adds 6. All scopes together → **67 tools**.

Full per-tool arguments, behavior and limits are in [docs/mcp.md](docs/mcp.md#tool-reference).

---

## CLI

```bash
php bin/assistant.php help
php bin/assistant.php token:generate [--scopes=read,write,delete,archive,db_read,db_write,db_delete,db_schema,db_export,db_drop,server_info] [--id=<id>] [--json]
php bin/assistant.php doctor [--config=<path>] [--json]
php bin/assistant.php tools:list [--config=<path>] [--json]
php bin/assistant.php logs:prune [--config=<path>]
```

- `token:generate` creates a random `mcp_...` bearer token and prints the token, its id, scopes and SHA-256 hash plus a ready-to-paste `auth.tokens` entry.
- `doctor` checks PHP version, extensions, config validity, workspace/storage writability, token setup, HTTPS setting, administrator password status (warns while `admin.password_hash` is empty/default), protocol versions, token-scope coverage of enabled permissions, and — when the database module is enabled — enabled connections, PDO driver availability, export-directory writability, `database.secret`, confirmation TTL and permission summary (`module.server_info` reports diagnostics settings).
- `tools:list` prints registered tools with required scopes.
- `logs:prune` removes rotated log files older than `logging.retention_days`. Rotation also triggers an occasional automatic prune during logging.

---

## Project layout

```
.assistant-config.example   Sample configuration (edit before use; do not deploy as-is)
.htaccess                   Deny-all safety net for project roots that cannot be moved
router.php                  Router for PHP's built-in development server
bin/assistant.php           CLI utility
public/
  index.php                 Front controller (single entry point)
  .htaccess                 Rewrite all non-file requests to index.php; forwards Authorization
src/
  autoload.php              PSR-4-style autoloader for Assistant\*
  Bootstrap.php             Service wiring
  App/Application.php       HTTP routing (MCP, health, config UI, root, 404)
  ConfigUi/                 /config-mcp controller, validated atomic config file editor, admin session store
  Core/                     Config loader, container, HTTP request/response
  Filesystem/               Path resolver/guard helpers, reader, writer, scanner, searcher
  Archive/ZipManager.php    Safe ZIP create/add/list/inspect/extract/delete
  Database/                 Allowlisted PDO connections (mysql/maria/sqlite), SQL classifier/executor,
                            schema inspector, confirmation manager, bounded CSV/SQL exporter
  Server/                   Native-PHP diagnostics detectors (OS, web server, PHP config/capabilities)
  Security/                 Authentication, authorization, path guard, rate limiter, sessions, request validator
  Logging/                  Logger (JSON lines, rotation, redaction), AuditLogger
  Mcp/                      JSON-RPC helpers, McpServer, StreamableHttpTransport, tool framework
  Mcp/Tool/                 67 tools across FilesystemTools, EditTools, SearchTools, ArchiveTools,
                            DatabaseTools (30), ServerInfoTools (6)
  Exception/Exceptions.php  Domain exceptions
storage/
  cache/                    Sessions, rate-limit state, pending database confirmations and admin UI sessions (created automatically)
  exports/                  Database exports (created automatically when the database module is used; not web-served)
  logs/                     app.log and audit.log (created automatically)
tests/
  bootstrap.php             Test harness (Assert, TestEnvironment, DbTestEnv, TestMcp)
  run.php                   Test runner (optional substring filter)
  suites/                   config, path_guard, filesystem, zip, mcp_protocol, security, bin, config_ui,
                            database, db_mysql, db_confirmation, server_info
```

---

## Testing

From the project root:

```bash
php tests/run.php
```

- Runs all suites in `tests/suites/`; exits non-zero on failure.
- Pass a substring to filter suites/tests: `php tests/run.php security`.
- Tests run in isolated temporary environments under `tests/.tmp/tests` with their own workspace, storage, logs and config. The directory is removed at the end unless `TEST_KEEP=1` is set.
- Current state: **100 tests passing** across 12 suites (config 13, path_guard 7, filesystem 9, zip 7, mcp_protocol 12, security 4, bin 5, config_ui 5, database 21, db_mysql 6, db_confirmation 5, server_info 6).
- The `database` suite is hermetic (SQLite). The `db_mysql` suite runs against a live local MySQL/MariaDB server (default `127.0.0.1:3306`, user `root`, empty password, scratch database `assistant_mcp_test`); it is skipped cleanly when no server is reachable. Start MySQL before running the full suite to exercise the live driver paths.
- Syntax check all PHP files:

```bash
find src tests public bin -name '*.php' -exec php -l {} \;
```

The live HTTP checks used during development (not part of the automated suite) verified the full modern and legacy request matrix, tool calls, ZIP operations, error codes, and log redaction against a running `php -S` instance, plus a real OpenCode agent session that read `docs/example.txt` and created a new file through the MCP server.

---

## Documentation

- [docs/architecture.md](docs/architecture.md) — request flow, components, storage, security boundaries, and the database/diagnostics module architecture.
- [docs/security.md](docs/security.md) — threat model, authentication/authorization, workspace isolation, ZIP safety, database confirmation workflow, diagnostics gating, logging/redaction, hardening checklist and known limitations.
- [docs/configuration.md](docs/configuration.md) — every configuration key with type, default, constraints and behavior; environment interpolation; token setup.
- [docs/deployment.md](docs/deployment.md) — Apache/LiteSpeed shared hosting, Nginx, permissions, HTTPS/proxy settings, verification and cron.
- [docs/p3a-shared-hosts-fa.pdf](docs/p3a-shared-hosts-fa.pdf) — آموزش نصب و راه‌اندازی روی هاست‌های اشتراکی (فارسی).
- [docs/mcp.md](docs/mcp.md) — dual-era protocol details, headers, error codes, session lifecycle, tool reference and client configuration.

---

## Credits and status

- **Project:** P3A - PHP AI Assistant MCP
- **Developed by:** [Azaran-code.ir](https://azaran-code.ir)
- **Repository:** [github.com/saeedvir/P3A-MCP](https://github.com/saeedvir/P3A-MCP)

No license file is included. Before production use, review [docs/security.md](docs/security.md), replace all placeholder values in `.assistant-config`, enable HTTPS, and confirm `doctor` passes without warnings you have not consciously accepted.
