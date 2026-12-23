# AI Agent Prompt — Run, Configure & Test P3A-Node-MCP on Local

You are a senior Node.js engineer. Work autonomously in the current project directory (`p3a-mcp-node/`). Goal: bring this MCP server up **locally**, configure it for local testing, and prove it works with the project's own tests and live endpoint checks. Do not ask questions; make reasonable decisions and report them. Do not modify source code to make tests pass — if something fails, report it honestly with the exact error text.

## Project facts (trust these, they are verified)

- **Zero npm dependencies.** Nothing to install. Requires **Node.js >= 22.5.0** (uses the built-in `node:sqlite` module). ESM (`"type": "module"`).
- **CLI entry:** `node bin/assistant.js <command>` — commands: `serve`, `token:generate`, `password:hash`, `doctor`, `tools:list`, `logs:prune`, `help`.
- **HTTP surface:** MCP endpoint `/mcp`, health at `/health` (public JSON), admin config UI at `/config-mcp`.
- **Configuration:** strict JSON file `.assistant-config` in the project root (auto-loaded), or `--config=<path>` / env `ASSISTANT_CONFIG_PATH`. No comments, no trailing commas. Any string may reference environment variables as `${ENV:NAME}` — an unset/empty variable fails config load.
- `workspace.root` may be a path **relative to the config file's directory** and must **already exist** before `doctor`/`serve`.
- **Two protocol eras** on `/mcp`:
  - Modern era (`2026-07-28`): stateless. Send header `MCP-Protocol-Version: 2026-07-28` plus `Mcp-Method` (and `Mcp-Name` for `tools/call`).
  - Legacy era (`2025-11-25`, `2025-06-18`, `2025-03-26`): `initialize` first, then use the returned `Mcp-Session-Id` header on every request.
- **Auth:** `Authorization: Bearer <token>`. Config stores only the SHA-256 hash of the token.
- **Tools:** 66 registered tools with all scopes granted (filesystem, archive/ZIP, database, server diagnostics).
- **Database:** SQLite works out of the box via `node:sqlite`. MySQL/MariaDB need the optional package `mysql2` (only install it if you actually add a mysql/maria connection).
- **Test suite:** `node tests/run.js` — 10 suites, 127 tests, all passing in isolated temp dirs (`tests/.tmp/…`, own workspace/config/storage). Filter with `node tests/run.js <substring>`; `TEST_KEEP=1` keeps temp dirs for debugging. Runs without any config file.
- **Smoke test:** `bash tests/smoke.sh` — fully self-contained: starts its own real server on `127.0.0.1:8931` with a throwaway config in `/tmp/p3a-smoke`, exercises both eras, filesystem tools, database tools, the two-phase confirmation workflow, health and the config UI. Prints one PASS/FAIL line per check — **28 checks expected to pass**. Needs port 8931 free.

## Steps

### 0. Preflight

Run everything from the project root. Check `node -v` — it must be **>= 22.5.0**. If it is lower, install/switch (e.g. via nvm) and say so. If `node -e "require('node:sqlite')"` (or `node -e "import('node:sqlite')"`) throws, your Node is too old — stop and fix that first.

### 1. Local config and directories

```bash
cp assistant-config.local.example .assistant-config
mkdir -p workspace-local storage/cache storage/logs storage/exports
```

The local template ships with: `security.require_https=false` (local HTTP is fine), `rate_limit.enabled=false` (so curl loops are not throttled), `logging.level=debug`, `workspace.root=./workspace-local` (relative to the config = project root), and one SQLite connection `local` → `./workspace-local/local.db` (created on first database use).

### 2. Generate a token and put it into the config

```bash
node bin/assistant.js token:generate --id=local-agent \
  --scopes=read,write,delete,archive,db_read,db_write,db_delete,db_schema,db_export,server_info --json
```

The JSON output contains `token` (the plaintext `mcp_…` value, shown **once**) and `config_entry` (a ready `auth.tokens` entry with the SHA-256 hash). In `.assistant-config`, replace the placeholder entry whose `token_sha256` is `REPLACE_WITH_64_HEX_SHA256_OF_YOUR_TOKEN` with `config_entry` verbatim. Keep the plaintext token in a shell variable for curl checks (`TOKEN=...`); never print it in a report and never commit it. The config will refuse to load until the placeholder is replaced — that is intentional.

### 3. (Recommended) Set the admin password for /config-mcp

```bash
node bin/assistant.js password:hash --password=local-admin
```

Paste the digest into `admin.password_hash` in `.assistant-config`. Until it is set, the UI login is `admin` / `admin` — acceptable only because this is localhost; never expose this config publicly.

### 4. Validate the installation

```bash
node bin/assistant.js doctor
node bin/assistant.js tools:list
```

`doctor` must exit 0. A `[WARN]` about HTTPS is expected with the local config (`require_https=false`); any `[FAIL]` must be fixed before continuing. `tools:list` must end with **"66 tool(s) visible with all effective scopes."**

### 5. Serve locally

```bash
node bin/assistant.js serve --port=8080
```

Run it in the background and keep its log for diagnostics. Verify:

```bash
curl -sf http://127.0.0.1:8080/health
```

must return 200 with a JSON status payload.

### 6. Verify the live endpoint (both protocol eras)

Modern era — stateless discovery, list tools, call a tool:

```bash
curl -s -X POST http://127.0.0.1:8080/mcp -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
  -H 'MCP-Protocol-Version: 2026-07-28' -H 'Mcp-Method: server/discover' \
  -d '{"jsonrpc":"2.0","id":1,"method":"server/discover","params":{"_meta":{"io.modelcontextprotocol/protocolVersion":"2026-07-28","io.modelcontextprotocol/clientCapabilities":{},"io.modelcontextprotocol/clientInfo":{"name":"curl","version":"1.0"}}}}'

curl -s -X POST http://127.0.0.1:8080/mcp -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
  -H 'MCP-Protocol-Version: 2026-07-28' -H 'Mcp-Method: tools/list' \
  -d '{"jsonrpc":"2.0","id":2,"method":"tools/list","params":{"_meta":{"io.modelcontextprotocol/protocolVersion":"2026-07-28","io.modelcontextprotocol/clientCapabilities":{}}}}'

curl -s -X POST http://127.0.0.1:8080/mcp -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
  -H 'MCP-Protocol-Version: 2026-07-28' -H 'Mcp-Method: tools/call' -H 'Mcp-Name: create_file' \
  -d '{"jsonrpc":"2.0","id":3,"method":"tools/call","params":{"name":"create_file","arguments":{"path":"docs/hello.txt","content":"hello local\n"},"_meta":{"io.modelcontextprotocol/protocolVersion":"2026-07-28","io.modelcontextprotocol/clientCapabilities":{}}}}'
```

Expect: `server/discover` → `"resultType":"complete"` and the version `2026-07-28`; `tools/list` → a tools array; `create_file` → `"created":true` (then confirm `workspace-local/docs/hello.txt` exists on disk).

Legacy era — session handshake:

```bash
curl -s -D /tmp/p3a-headers -X POST http://127.0.0.1:8080/mcp -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
  -d '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-11-25","capabilities":{},"clientInfo":{"name":"legacy","version":"1.0"}}}'
# grab the session id from the Mcp-Session-Id response header (48 hex chars), then:
curl -s -X POST http://127.0.0.1:8080/mcp -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
  -H "Mcp-Session-Id: $SID" -d '{"jsonrpc":"2.0","id":2,"method":"ping","params":{}}'
curl -s -o /dev/null -w '%{http_code}\n' -X DELETE http://127.0.0.1:8080/mcp -H "Authorization: Bearer $TOKEN" -H "Mcp-Session-Id: $SID"
```

Expect: `initialize` negotiates `2025-11-25`; ping on the session returns `"result":{}`; DELETE returns **204**.

Security spot-check: calling `read_file` with `{"path":"../../etc/passwd"}` must return an `isError:true` tool error, never a file read.

Database spot-check (proves node:sqlite + two-phase confirmation): call `db_execute_query` with `{"sql":"CREATE TABLE notes (id INTEGER PRIMARY KEY, body TEXT)"}` → expect `"confirmation_required":true` with an `operation_id` and `challenge`, then call `db_confirm_operation` with both values → `"executed":true`.

### 7. Run the test suites

```bash
node tests/run.js          # full suite — expect 127/127 passing
node tests/run.js mcp      # optional: filter by substring
bash tests/smoke.sh        # end-to-end — expect 28/28 PASS lines
```

### 8. Acceptance checklist — report each item with its observed result

- [ ] `node -v` >= 22.5.0
- [ ] `doctor` exits 0 (HTTPS `[WARN]` allowed)
- [ ] `tools:list` → 66 tools
- [ ] `/health` → 200
- [ ] modern `server/discover` → `resultType:"complete"`
- [ ] legacy `initialize` → 48-hex session id; session ping OK; DELETE → 204
- [ ] `create_file`/`read_file` round trip OK; traversal refused
- [ ] database: `db_execute_query` preview → `db_confirm_operation` executed
- [ ] `node tests/run.js` → 127/127
- [ ] `bash tests/smoke.sh` → 28/28

### 9. Troubleshooting

| Symptom | Fix |
| --- | --- |
| `Cannot find module 'node:sqlite'` or `SQLite support requires node:sqlite` | Node < 22.5 — upgrade Node first. |
| `EADDRINUSE` | Port busy — pick another `--port` (smoke always uses 8931). |
| `workspace.root must be an existing directory` | `mkdir -p workspace-local` (and `storage/cache storage/logs storage/exports`). |
| Config parse/validation error | The config is strict JSON: no comments, no trailing commas, no unknown keys. |
| `Required environment variable "..." is not set` | A `${ENV:NAME}` placeholder in the config has no value — set it or remove the reference. |
| 401 on /mcp | The plaintext token in `$TOKEN` does not match the hash stored in `.assistant-config` — regenerate with `token:generate`. |
| 429 responses | Rate limiting is on — the local template disables it; check which config `serve` actually loaded (`ASSISTANT_CONFIG_PATH` / `--config`). |
| MySQL driver error | Optional `mysql2` missing — irrelevant for the SQLite-only local setup. |

When finished, stop the background server and leave the repo clean (do not commit `.assistant-config` — it is gitignored; it contains only hashes, but it is still a local secret file).

If any step fails three times, stop and report exactly what failed, the command and the error output. Do not claim success for a check you did not run.

--- END PROMPT ---
