# Configuration reference

The server is driven by a single **strict JSON** file. No comments, no trailing
commas, no unknown keys — validation fails closed on the first violation.

## Where the config is read from

Resolution order (first hit wins):

1. `--config=<path>` CLI flag (or `ASSISTANT_CONFIG_PATH` equivalent passed to `createServer`)
2. `ASSISTANT_CONFIG_PATH` environment variable
3. `<projectRoot>/.assistant-config`

Default locations for each config file:

| Key | Resolved relative to |
|---|---|
| `workspace.root` | the **config file's directory** |
| `storage.cache_directory` | the **project root** |
| `logging.directory` | the **project root** |
| `database.export_directory` | the **project root** |
| SQLite `database` paths in `database.connections` | the **config file's directory** |

Absolute paths are used as-is.

## Environment interpolation

Any string value may contain `${ENV:NAME}` placeholders
(NAME: `[A-Z_][A-Z0-9_]*`). Interpolation runs before validation;
an **unset or empty** variable fails the whole config load with
`Required environment variable "NAME" is not set`. Use this for credentials and
anything secret so no plaintext secret ever lands in the config file:

```jsonc
"connections": {
  "prod": {
    "driver": "mysql",
    "username": "${ENV:DB_USER}",
    "password": "${ENV:DB_PASSWORD}"
  }
}
```

## Root sections

`app`, `mcp`, `auth`, `admin`, `modules`, `permissions`, `workspace`, `storage`,
`logging`, `limits`, `exclude`, `security`, `archive`, `rate_limit`, `diagnostics`,
`database`. Anything else is rejected. `auth` and `workspace` are required.

## `app`

| Key | Type / default | Notes |
|---|---|---|
| `name` | string 1–100, `"P3A - Node AI Assistant MCP"` | Shown in health/root/diagnostics responses. |
| `version` | string 1–32, `"1.0.0"` | |
| `environment` | string 1–32, `"production"` | Label only. |
| `debug` | bool, `false` | |
| `timezone` | IANA timezone 1–64, `"UTC"` | Must be valid (`Intl` check). |

## `mcp`

| Key | Type / default | Notes |
|---|---|---|
| `transport` | `"streamable-http"` (fixed) | The only supported transport. |
| `endpoint` | `"/mcp"` | Must match `^/[A-Za-z0-9_\-./]*$`, no `..` or `//`, never `/config-mcp`. |
| `supported_versions` | array, all of `[2026-07-28, 2025-11-25, 2025-06-18, 2025-03-26]` | Must keep `2026-07-28` **and** at least one legacy version; no duplicates. |
| `instructions` | string 0–4000 | Sent to clients in discovery/initialize results; appended to agent system prompts. |
| `max_request_bytes` | 1024–33554432, default 2 MiB | Request body cap on `/mcp`. |
| `legacy_sessions` | bool, `true` | Enables the `initialize` + `Mcp-Session-Id` era. |
| `session_ttl_seconds` | 60–86400, default 3600 | Sliding expiry for legacy sessions. |
| `allowed_origins` | array (≤100 exact origins), default `[]` | DNS-rebinding defense. **Empty list: every request carrying an `Origin` header is rejected, headerless server-to-server clients pass.** |

## `auth` (required)

Bearer authentication is mandatory; `auth.enabled` cannot be `false`.

| Key | Type | Notes |
|---|---|---|
| `tokens` | array, ≥1 entry | One entry per agent. |
| `tokens[].id` | `[A-Za-z0-9_-]{1,64}`, unique | |
| `tokens[].token_sha256` | exactly 64 lowercase hex chars | SHA-256 of the plaintext token. **The plaintext `token` key is forbidden** and fails validation. |
| `tokens[].scopes` | subset of the 11 scopes; default `["read","write","delete","archive"]` | See [security.md](security.md#authorization-four-independent-layers). |

Generate tokens with `node bin/assistant.js token:generate` — it prints the
plaintext once and a ready-to-paste hash-only entry.

## `admin`

| Key | Type / default | Notes |
|---|---|---|
| `password_hash` | `""` or `scrypt$N$r$p$<32-hex salt>$<64-hex hash>` | Empty → `/config-mcp` runs on the default `admin` / `admin` (persistent warning shown). Generate with `node bin/assistant.js password:hash --password=...`. Plaintext is rejected by validation. |

## `modules`

| Key | Default | Effect |
|---|---|---|
| `database` | `false` | Registers the 30 `db_*` tools only when this **and** `database.enabled` **and** `permissions.database.enabled` are all true. |
| `server_info` | `true` | Registers the 6 `server_*` tools. |

## `permissions`

Server-wide capability switches. A tool is usable only when **token scope ∩
this section ∩ module switches** all allow it.

| Key | Default |
|---|---|
| `read` | `true` (must stay `true`; read is the baseline) |
| `write`, `delete`, `archive` | `true` |
| `database.enabled`, `database.readonly` | `true`, `false` |
| `database.read`, `database.write`, `database.delete`, `database.schema`, `database.export` | `true` |
| `database.drop` | `false` (off by default; granting it exposes `db_drop_table`) |
| `database.require_confirmation_for_destructive` | `true` |
| `server_info.enabled`, `.general`, `.web_server_info`, `.node_info`, `.node_config`, `.database_info` | `true` |
| `server_info.env_file_read` | `false` (gates `server_get_node_config`'s `include_env_file`) |
| `server_info.hostname` | `false` (when false, `server_get_info` returns `hostname: null` + note) |

Per-connection grants under `database.connections.<name>.permissions`
(`connect, read, write, insert, update, delete, schema, export` default true;
`drop` default false) add a fourth, connection-level layer — see [security.md](security.md).

## `workspace` (required)

| Key | Type / notes |
|---|---|
| `root` | An **existing, readable+executable directory**. May be relative (resolved against the config file's directory). Must not be a filesystem root. Resolved through `realpath`. |

Every path handled by the server is confined to this directory (see
[architecture.md#workspace-isolation](architecture.md#workspace-isolation)).

## `storage`

| Key | Default | Notes |
|---|---|---|
| `cache_directory` | `storage/cache` | Created on demand (with a write probe). Holds legacy-session state, rate-limit counters, pending DB confirmations and config-UI sessions. Keep it off the document root. |

## `logging`

| Key | Default | Notes |
|---|---|---|
| `enabled` | `true` | |
| `level` | `info` (`debug`/`info`/`warning`/`error`) | |
| `directory` | `storage/logs` | Created when logging is enabled. |
| `max_file_bytes` | 5 MiB | Size-based rotation (`app.log.N` / `audit.log.N`). |
| `max_files` | 5 | Rotated files kept. |
| `retention_days` | 30 | `logs:prune` removes rotated files older than this. |

Logs are JSON lines; `audit.log` records auth events and tool calls with
secret/content redaction — see [security.md](security.md#audit-logging).

## `limits`

All integers. Defaults in parentheses.

| Key | (default) | Range / rule |
|---|---|---|
| `max_read_bytes` | 1048576 | ≥ 1024, ≤ 100 MiB — cap for `read_file`. |
| `max_write_bytes` | 2097152 | ≥ 1024 — cap for writes/appends/replace results. |
| `max_chunk_bytes` | 262144 | 1024–16 MiB — `read_file_chunk` chunk cap. |
| `max_chunked_file_bytes` | 67108864 | ≥ `max_chunk_bytes`, ≤ 1 GiB — files readable chunk-by-chunk. |
| `max_search_file_bytes` | 2097152 | Files larger are skipped by `search_text`/`search_regex`. |
| `max_search_files` | 5000 | |
| `max_search_results` | 200 | ≤ 5000. |
| `max_tree_depth` | 10 | ≤ 64 — `get_directory_tree`. |
| `max_walk_entries` | 20000 | ≤ 1 000 000 — directory walks. |
| `regex_max_pattern_length` | 500 | ≤ 4000. |
| `regex_backtrack_limit` | 100000 | 100–10 000 000 (advisory; JS `RegExp` has no hard backtracking limit — patterns are capped by length instead). |
| `search_snippet_bytes` | 300 | 40–2000. |
| `max_execution_seconds` | 30 | 0–600 — tool execution wall-clock cap (0 = no cap). |
| `pagination.default_limit` | 100 | 1–1000, must be ≤ `max_limit`. |
| `pagination.max_limit` | 500 | 1–5000. |

## `exclude`

Skipped by directory walks and searches.

| Key | Default |
|---|---|
| `directories` (≤200 exact names) | `.git`, `.svn`, `.hg`, `node_modules`, `vendor`, `.cache`, `cache` |
| `files` (≤200 glob patterns) | `*.log`, `*.tmp`, `*.cache` |

## `security`

| Key | Default | Notes |
|---|---|---|
| `require_https` | `true` | Serve refuses non-TLS requests (or, behind a proxy, non-`https` `X-Forwarded-Proto`). Set `false` for local HTTP development only. |
| `trust_proxy_headers` | `false` | When true, the first `X-Forwarded-Proto` value decides "is this HTTPS". |
| `allowed_hosts` | `[]` (any host) | Exact `Host` header allow-list; foreign hosts get `403`/`1002`. |
| `denied_paths` | `.env`, `.env.*`, `*.pem`, `*.key`, `.assistant-config`, `.assistant-config.*` | Filename glob patterns refused for read **and** write, even inside the workspace. |
| `allow_recursive_delete` | `true` | Set false to force `delete_directory` to fail on non-empty trees. |

## `archive`

ZIP tool limits (all in bytes where named):

| Key | Default | Range |
|---|---|---|
| `max_archive_bytes` | 256 MiB | 1024–4 GiB |
| `max_archive_entries` | 10 000 | 1–1 000 000 |
| `max_extract_bytes` | 128 MiB | 1024–4 GiB |
| `max_extract_entries` | 5 000 | 1–1 000 000 |
| `max_extract_file_bytes` | 64 MiB | 1024–1 GiB; must be ≤ `max_extract_bytes` |
| `max_compression_ratio` | 200 | 2–100 000 — zip-bomb tripwire (applied to archives ≥ `ratio_check_min_bytes`) |
| `ratio_check_min_bytes` | 1 MiB | 0–1 GiB |
| `compression_level` | 6 | 0–9 |

Extraction is no-overwrite-by-default with rollback of partial extraction.

## `rate_limit`

Per-token fixed-window limiter, file-backed under `storage/cache/ratelimit/`.

| Key | Default | Notes |
|---|---|---|
| `enabled` | `true` | `false` only for local testing (curl loops are not throttled). |
| `max_requests` | 120 | 1–1 000 000 |
| `window_seconds` | 60 | 1–3600. Exceeding → `429` with `Retry-After` (error code `1003`). |

## `diagnostics`

| Key | Default | Notes |
|---|---|---|
| `public_health` | `true` | When false, `/health` requires a bearer token. |
| `health_endpoint` | `/health` | Endpoint rules as `mcp.endpoint`; must differ from both `/config-mcp` and `mcp.endpoint`. |

## `database`

Registered tool availability is controlled by the `modules`/`permissions`
switches; the section below controls behaviour.

| Key | Default | Range / notes |
|---|---|---|
| `enabled` | `false` | Must be true (plus `modules.database` and `permissions.database.enabled`) for any `db_*` tool to exist. |
| `default_connection` | `"default"` | Used when a call omits `connection`. **Must exist in `connections` when connections are defined.** |
| `require_confirmation_for_destructive` | `true` | Write/delete-class SQL and DDL return a preview instead of executing. |
| `max_query_execution_time` | 15 s | 1–600, statement timeout. |
| `max_result_rows` | 500 | 1–100 000 — SELECT result cap (`truncated: true` when hit). |
| `max_result_bytes` | 1 MiB | 1024–10 MiB. |
| `max_export_size` | 50 MiB | 1024–4 GiB, per export file. |
| `confirmation_ttl_seconds` | 300 | 30–86400, pending-confirmation lifetime. |
| `secret` | `""` | **Set explicitly in production.** HMAC key for confirmation records; empty falls back to a derived key (doctor warns). |
| `export_directory` | `storage/exports` | Created on demand; relative to the project root. |
| `connections` | `{}` | Named, allowlisted connections (below). |

### Connection entries — `database.connections.<name>`

Name: `[A-Za-z0-9_-]{1,64}`.

| Key | Default | Notes |
|---|---|---|
| `driver` | — required | `sqlite`, `mysql` or `maria`. MySQL/MariaDB require the optional `mysql2` package (`npm install mysql2`); SQLite uses built-in `node:sqlite`. |
| `host` | `localhost` | 1–255 chars (mysql/maria). |
| `port` | 3306 | 0–65535 (mysql/maria). |
| `database` | `""` | Schema name (mysql/maria) or **SQLite file path** (required unless `dsn` is set, e.g. `:memory:` or `./data/app.db`). Relative paths resolve against the config file's directory. |
| `username` / `password` | `""` | 0–255 / 0–4096 bytes. Prefer `${ENV:...}`. |
| `charset` | `utf8mb4` | 1–64 (mysql/maria). |
| `dsn` | `""` | 0–1024 — alternative SQLite connection string. |
| `enabled` | `true` | Disabled connections are hidden from `db_list_connections` and rejected on use. |
| `readonly` | `false` | Refuses all mutations on this connection. |
| `timeout_seconds` | 0 | 0–600 connection/query timeout (0 = driver default). |
| `permissions` | all `true` except `drop: false` | Connection-level grants: `connect, read, write, insert, update, delete, schema, drop, export`. |

### Example

```jsonc
"database": {
  "enabled": true,
  "default_connection": "local",
  "secret": "long-random-value-change-me",
  "export_directory": "storage/exports",
  "connections": {
    "local": { "driver": "sqlite", "database": "./workspace-local/local.db" },
    "prod": {
      "driver": "mysql",
      "host": "127.0.0.1",
      "port": 3306,
      "database": "azran_tools",
      "username": "${ENV:DB_USER}",
      "password": "${ENV:DB_PASSWORD}",
      "readonly": false,
      "permissions": { "drop": false, "export": true }
    }
  }
}
```

## The bundled examples

| File | Purpose |
|---|---|
| `.assistant-config.example` | Production-leaning template: HTTPS on, least-privilege token (read+write, delete/archive off, database module off). Unusable until its placeholder token hash is replaced. |
| `assistant-config.local.example` | Local-development template: `require_https=false`, rate limiting off, debug logging, a relative `workspace-local/` root and one SQLite connection. Copy to `.assistant-config`, replace the token placeholder, and run. |

## Validation behaviour

- Unknown keys are rejected at **every** nesting level with the full dotted path in the error.
- Wrong types, out-of-range values and failed cross-field rules produce explicit
  `ConfigError` messages; `serve`/`doctor` exit non-zero and print them.
- Load order: read → JSON parse → root-key check → `${ENV:...}` interpolation →
  per-section validation → directory probes (workspace exists, storage is writable).
