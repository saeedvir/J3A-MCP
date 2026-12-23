# j3a — Node AI Assistant MCP

A production-oriented, **zero-dependency Node.js (22.5+)** server that exposes a
single isolated workspace, optional allowlisted databases and native Node.js
server diagnostics to AI agents through the **Model Context Protocol (MCP)**
over **Streamable HTTP**.

- **No npm install, no build step, no shell execution.** Core modules only
  (`node:http`, `node:crypto`, `node:fs`, `node:zlib`, `node:sqlite`,
  `node:os`, `node:v8`). One optional package: `mysql2`, and only if you add
  MySQL/MariaDB connections.
- **67 MCP tools** in three switchable modules: 26 filesystem + 5 ZIP-archive
  tools, 30 database tools (registered only when the database module and its
  permission layer are enabled — SQLite out of the box via `node:sqlite`),
  and 6 read-only server-diagnostics tools.
- **Two-phase human confirmation** for every destructive database operation:
  frozen preview, single-use HMAC-signed challenge, TTL, token binding,
  permission re-validation at execution time.
- **Dual-era MCP protocol** on one `POST /mcp`: the modern stateless
  `2026-07-28` revision and the legacy session-based revisions
  (`2025-11-25`, `2025-06-18`, `2025-03-26`).
- **Hash-only bearer tokens** (SHA-256; plaintext is rejected by config
  validation) with **layered authorization**: token scopes ∩ server-wide
  permissions ∩ module switches ∩ per-connection grants. Unusable tools are
  hidden from `tools/list` and answered "unknown".
- **Workspace isolation** for every file operation: traversal, absolute
  paths, symlinks, control characters, device names, denied filename patterns
  and the server's own config/log/cache paths.
- **Hardened ZIP handling** on `node:zlib`: Zip Slip, symlink and encrypted
  entries rejected, entry/size/compression-ratio limits, no overwrite by
  default, rollback of partial extraction.
- **Password-protected configuration UI** at `/config-mcp` (CSRF-protected,
  validated atomic saves, scrypt digest; persistent warning while the default
  `admin`/`admin` is active).
- **JSON-lines logging** with rotation, retention and secret/content redaction;
  file-backed rate limiting and legacy sessions.

## Documentation

| Document | Contents |
|---|---|
| [docs/configuration.md](docs/configuration.md) | Full configuration reference (every key, default, range), env interpolation, examples |
| [docs/tools.md](docs/tools.md) | Argument-by-argument reference of all 67 tools, extracted from the live registry |
| [docs/architecture.md](docs/architecture.md) | Request lifecycle, dual-era protocol, path guard, database pipeline, ZIP and diagnostics design |
| [docs/security.md](docs/security.md) | Threat model, authn/authz layers, two-phase confirmation, secret handling, hardening checklist |
| [docs/deployment.md](docs/deployment.md) | TLS termination, systemd/Docker/PM2, sub-path base, operations and upgrades |
| [AI-RUN-PROMPT.md](AI-RUN-PROMPT.md) | Agent runbook: bring the server up locally, configure, and test it end-to-end |

## Requirements

| Requirement | Notes |
|---|---|
| Node.js **22.5+** | Uses the built-in `node:sqlite` module (Node 22.5+). |
| Optional: `mysql2` | `npm install mysql2` — only for MySQL/MariaDB connections. |

Writable directories are created automatically: `storage/cache` (sessions,
rate-limit state, pending confirmations, config-UI sessions), `storage/logs`,
`storage/exports`. The workspace root must already exist.

## Quick start

```bash
# 1. Local config: copy the local template, make the workspace dir
cp assistant-config.local.example .assistant-config
mkdir -p workspace-local storage/cache storage/logs storage/exports

# 2. Generate a token (prints the plaintext once + a hash-only config entry)
node bin/assistant.js token:generate --id=local-agent \
  --scopes=read,write,delete,archive,db_read,db_write,db_delete,db_schema,db_export,server_info --json
#    → paste the "config_entry" into .assistant-config auth.tokens
#    → set the admin password digest:
node bin/assistant.js password:hash --password=…      # → admin.password_hash

# 3. Validate
node bin/assistant.js doctor
node bin/assistant.js tools:list

# 4. Serve
node bin/assistant.js serve --port=8080
curl -s http://127.0.0.1:8080/health
```

The local template ships with `require_https=false` and rate limiting off —
fine for localhost only. For anything else, start from
`.assistant-config.example`, keep HTTPS on, and use `${ENV:...}` for
credentials.

### Connect a client

OpenCode (`opencode.json`, project-level):

```jsonc
{
  "$schema": "https://opencode.ai/config.json",
  "mcp": {
    "servers": {
      "j3a": {
        "type": "remote",
        "url": "http://127.0.0.1:8080/mcp",
        "oauth": false,
        "headers": { "Authorization": "Bearer {env:J3A_TOKEN}" }
      }
    }
  }
}
```

Any MCP client: modern-era requests send `MCP-Protocol-Version: 2026-07-28`,
`Mcp-Method` (and `Mcp-Name` for `tools/call`) mirroring the body, with
`protocolVersion`/`clientCapabilities` under `params._meta`. Legacy clients
`initialize` first and reuse the returned `Mcp-Session-Id`. Full protocol
details: [docs/architecture.md](docs/architecture.md#two-protocol-eras-on-one-endpoint).

## HTTP endpoints

| Method | Path | Purpose |
|---|---|---|
| `POST` | `/mcp` (configurable) | JSON-RPC for both protocol eras |
| `DELETE` | `/mcp` | Terminate a legacy session (`Mcp-Session-Id`) → `204` |
| `GET` | `/health` (configurable) | Liveness + service metadata; public by default |
| `GET/POST` | `/config-mcp` | Admin sign-in and validated configuration editor |
| `GET` | `/` | Service metadata |

Responses are always JSON (no SSE) with `Cache-Control: no-store`,
`X-Content-Type-Options: nosniff` and a random `X-Request-Id`.

## CLI

```bash
node bin/assistant.js help
node bin/assistant.js serve [--config=<path>] [--port=<n>] [--host=<addr>]
node bin/assistant.js token:generate [--id=<id>] [--scopes=…] [--json]
node bin/assistant.js password:hash --password=<pw>
node bin/assistant.js doctor [--config=<path>] [--json]
node bin/assistant.js tools:list [--config=<path>] [--json]
node bin/assistant.js logs:prune [--config=<path>]
```

## Tools

Effective tool set = token scopes ∩ permissions ∩ module switches, so a
deployment shows fewer tools than the registry's 67: 66 without `db_drop`, 60
without the delete/archive scopes, 14 read-only.

- **Filesystem** (read/write/delete): create, read (whole, ranged, chunked),
  append, replace (literal/regex/line-based), move/copy/rename, directories
  (tree, stats, recursive delete), search (text + regex), find, permissions.
- **Archive (ZIP)**: create, add, extract, list, inspect — with zip-bomb and
  Zip Slip defenses; `delete_archive` for removal.
- **Database**: connections/schema discovery, single-statement
  `db_execute_query`, structured record CRUD, bounded CSV/SQL exports, and the
  two-phase confirmation workflow (`db_confirm_operation` /
  `db_cancel_operation`).
- **Server diagnostics**: OS/runtime info, Node config directives (env-file
  view gated + redacted), capability checks, database module state.

Full argument reference: [docs/tools.md](docs/tools.md).

## Project layout

```
bin/assistant.js          CLI
src/                      server implementation (see docs/architecture.md)
tests/                    self-contained test suite + smoke test
docs/                     this documentation
.assistant-config.example     production-leaning template
assistant-config.local.example  local-development template
```

## Testing

```bash
node tests/run.js            # 10 suites, 127 tests (isolated temp dirs, no config needed)
node tests/run.js mcp        # filter by substring
bash tests/smoke.sh          # end-to-end: real server on :8931, 28 checks
```

## License

[MIT](LICENSE)
