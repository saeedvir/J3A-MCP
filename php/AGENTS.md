# AGENTS.md

Guidance for AI agents (and humans) working on this repository, and for agents using the deployed MCP server.

## What this project is

A framework-free **PHP 8.3+** MCP (Model Context Protocol) server for Linux shared hosting. It exposes one isolated workspace, an optional allowlisted database module and native-PHP server diagnostics to AI agents over Streamable HTTP (`POST /mcp`, `DELETE /mcp`) with dual-era MCP support (modern `2026-07-28` stateless, plus legacy session-based `2025-11-25` / `2025-06-18` / `2025-03-26`), bearer authentication, permission-scoped tools, workspace isolation, hardened ZIP handling, rate limiting, structured logging, and audit trails.

There is no framework, no Composer dependency, no shell execution, and no database dependency unless the optional database module is enabled. There are **67 tools** when all modules are enabled: 31 filesystem/ZIP tools (`FilesystemTools`, `EditTools`, `SearchTools`, `ArchiveTools`), 30 database tools (`DatabaseTools`, module disabled by default), and 6 server diagnostics tools (`ServerInfoTools`). See [docs/architecture.md](docs/architecture.md).

## Working in this codebase

- **Language / runtime:** PHP 8.3+ only. Every file starts with `declare(strict_types=1);` and lives in the `Assistant\` namespace (`src/autoload.php` registers a PSR-4-style autoloader).
- **No new external dependencies.** Do not add Composer packages, Node, Python, Docker, Redis, or shell commands. Runtime requires `ext-json` and `ext-zip`; `ext-mbstring`, `ext-fileinfo`, `ext-zlib` are recommended. The database module uses PDO (`pdo_mysql`/`pdo_mariadb` and/or `pdo_sqlite`) only when enabled.
- **Exception hierarchy lives in `src/Exception/Exceptions.php`.** Tools and services throw domain exceptions (`DatabaseException`, `ConfirmationException`, etc.); `ToolDispatcher` converts them into MCP tool results (`isError: true`) without leaking stack traces.
- **Tool schema + runtime validation.** Each tool declares a strict JSON Schema (`additionalProperties: false` via `Schema`) and re-checks keys with `Input::assertKnown(...)` inside `execute()`. If you add an argument, update both the schema and the runtime check, and keep defaults aligned with `limits.*` / `archive.*` / `database.*` configuration.
- **Scopes are declared per tool.** Filesystem: mutating tools need `write`, deletes `delete`, ZIP creation/extraction `write` + `archive`, `delete_archive` `delete` + `archive`, read/discovery/search `read`. Database: discovery/reads/confirm/cancel `db_read`, inserts/updates `db_write`, filtered delete/truncate `db_delete`, create/alter `db_schema`, drop `db_drop`, exports `db_export`; `db_execute_query` is declared `db_read` and re-checks the matching capability at runtime for non-read statements. Diagnostics: `server_info`. `ToolDispatcher` hides tools whose required scopes are not all effective (also gated by module switches and `permissions.*`).
- **Audit hooks.** `ToolDispatcher` calls `AuditLogger::toolCall()` and `AuditLogger::mutation()` automatically for non-`readOnlyHint` tools. Do not bypass the dispatcher for new tools; register them through a `ToolRegistry` provider instead. Database lifecycle events (`db.confirmation.created`, `db.confirmation.executed`, `db.confirmation.rejected`) are recorded by `ConfirmationManager`.
- **Redaction.** Never log raw request bodies, file contents, bearer tokens, `token_sha256`, database credentials, raw SQL/parameters or confirmation challenges. `Logger::redact()` already scrubs sensitive keys and `Bearer ...` strings; `AuditLogger::summarizeArguments()` redacts sensitive argument values (`sql`, `params`, `where`, `values`, `challenge`, ...). If you add a new sensitive argument name, extend `AuditLogger::SENSITIVE_KEYS`.
- **Workspace isolation.** All workspace filesystem access goes through `PathGuard`/`PathResolver`. Do not call `realpath()`/`readfile()` on user-supplied paths outside those helpers. New filesystem features must respect `security.denied_paths`, exclusions, and the symlink policy. Database exports go only to `database.export_directory`, never to agent-supplied paths.
- **Database safety.** Connections are allowlisted by name in `database.connections`; agents can never pass hosts, DSNs or credentials. Use native prepared statements only (`ATTR_EMULATE_PREPARES=false`); bind values, validate/quote identifiers, reject multi-statement SQL, and never interpolate agent input into SQL. Destructive operations must go through `ConfirmationManager` (frozen operation, HMAC-signed, single-use, TTL, token-bound, permission re-validation). Reuse `DatabaseManager::requireCapability()` for every capability check.
- **Diagnostics safety.** Native PHP only: no `phpinfo()`, no shell/process execution, no agent-supplied paths for php.ini. Report undetectable values as `null` with a note; never use client-supplied headers for web-server identification. Keep php.ini file reads behind `permissions.server_info.php_ini_file_read` and line redaction.
- **Configuration validation is in `Config::normalizeAndValidate()`.** Keep it fail-closed; add validation for any new key with sensible defaults and range checks.

## How to add a tool (pattern)

1. Pick a provider (`src/Mcp/Tool/FilesystemTools.php`, `EditTools.php`, `SearchTools.php`, `ArchiveTools.php`, `DatabaseTools.php`, `ServerInfoTools.php`) or add a new provider class in the same directory.
2. In the provider's `register(ToolRegistry $registry)` method, add a `ClosureTool`:
   - name (snake_case, unique), title, description, `inputSchema` (strict, `additionalProperties: false`), `requiredScopes()` list, and optional `readOnlyHint` / `destructiveHint` annotations.
   - Body: validate with `Input` helpers, resolve paths/connections with the injected services, and throw domain exceptions on failure.
3. Register the provider in `Bootstrap.php` (the same place `FilesystemTools`, `EditTools`, `SearchTools`, `ArchiveTools`, `DatabaseTools`, and `ServerInfoTools` are wired, including their module switches).
4. Add tests under `tests/suites/` (a new suite or an existing one) that:
   - assert the tool is visible for the right scopes and hidden otherwise;
   - cover at least one success and one failure/edge case;
   - use the `TestMcp` helpers (`modernOk`, `modern`, `legacy`) for protocol-level checks, `$env->tool()` for direct tool execution, and `DbTestEnv::create()` for isolated SQLite database environments.
5. Update `docs/mcp.md` (tool reference) and `README.md` (counts/groups) if the tool list changes.

## Running checks

From the project root:

```bash
php tests/run.php                 # all suites
php tests/run.php security        # filter by substring
TEST_KEEP=1 php tests/run.php     # keep tests/.tmp for inspection
```

- Lint: `find src tests public bin -name '*.php' -exec php -l {} \;`
- The runner creates isolated `tests/.tmp/...` environments; it deletes that tree at the end unless `TEST_KEEP=1`.
- Suites: `config`, `path_guard`, `filesystem`, `zip`, `mcp_protocol`, `security`, `bin`, `database` (hermetic SQLite), `db_mysql` (live local MySQL/MariaDB; skips cleanly when unreachable), `db_confirmation`, `server_info`.
- Do not claim a feature is done unless the relevant tests pass and the feature is exercised by at least one test or a verified manual step.

## Using the server as an MCP client (agent-to-agent)

When you are the *caller* of this server's tools, follow these rules:

- **Discover first.** Call `server/discover` (modern) or `initialize` (legacy) and then `tools/list` to see which tools are actually visible for your token. A 401/1001 means the bearer token is wrong or missing; `-32022` means the protocol version is unsupported.
- **Read before writing.** Use `read_file`, `read_file_lines`, or `get_file_info` (which returns `sha256`) before `write_file`, `append_file`, `replace_in_file`, `replace_lines`, `insert_content`. Pass the returned `sha256` as `expected_sha256` to make edits atomic against concurrent changes; if the hash mismatches, re-read instead of retrying blindly.
- **Search before assuming.** Use `search_text` / `search_regex` with `include`/`exclude` globs and `max_results`/`max_files` bounds; results are capped and `truncated` is reported when the limit is hit.
- **ZIP safety order.** Call `zip_inspect` on an archive before `zip_extract`. `safe_to_extract` false, `unsafe_paths` > 0, `symlink_entries` > 0, `encrypted_entries` > 0, or `fits_limits` false means do not extract. Prefer `zip_list` for quick metadata.
- **Destructive tools.** `delete_file`, `delete_directory`, `delete_archive`, and `overwrite=true` variants are irreversible. Prefer reads / non-overwriting operations unless the user explicitly asked for deletion. `delete_directory` only removes non-empty trees when `recursive=true` *and* `security.allow_recursive_delete=true`.
- **Database tools.** Use only names returned by `db_list_connections`; never invent hosts/DSNs. Prefer read/discovery tools and `db_get_records`/`db_count_records` over raw SQL. `db_execute_query` runs one statement per call (no multi-statement strings); read queries should use bound `params` (`?`), not interpolated values. `db_insert_record`/`db_update_record` write directly; `db_delete_record`, `db_truncate_table`, `db_drop_table`, destructive `db_create_table`/`db_alter_table`, and destructive/write-class `db_execute_query` statements return a confirmation preview instead of executing.
- **Confirmation rule (human approval).** When a database tool returns `confirmation_required: true`, show the `preview` (operation, SQL, affected estimate, consequences) to the user and call `db_confirm_operation` **only after the user explicitly approves that exact preview**. Never auto-confirm, never fabricate or guess `operation_id`/`challenge`, never use another token's confirmation, and never retry a failed confirmation (the record is burned; prepare a new one and ask again). Use `db_cancel_operation` when the user declines.
- **Diagnostics tools.** `server_*` tools are read-only and native-PHP only. Treat `null` values with notes as unknown; do not infer unavailable OS metrics. Only set `include_ini_file=true` on `server_get_php_config` when the user explicitly asks for the raw php.ini file (and the token/permission allows it).
- **Paths are workspace-relative.** Never send absolute paths, `..` segments, backslashes, drive letters, or `~`. Protected paths (`.env`, `*.pem`, `*.key`, `.assistant-config*`, and the server's own logs/cache) will be rejected.
- **Line endings and text only.** The text tools handle UTF-8 with the file's dominant line ending preserved; binary files are refused. `read_file_chunk` is for large files; `offset_bytes` must land on a character boundary.
- **Pagination.** List/find/search/`zip_list` are paged: `page` starts at 1, `limit` is bounded by `limits.pagination.max_limit` (default 500); check `has_more` / `truncated` and page until they are false.
- **Error handling.**
  - `result.isError: true` → a *tool* failure; `content[0].text` is the human message. Retry only after fixing the cause (for example re-read for hash mismatch, or change a path that hit a denied/protected rule).
  - JSON-RPC `error` → *protocol* failure. `-32602` with "Unknown tool" usually means your token lacks the required scopes; `-32020`/`-32022` are header/version problems; `1003` is a rate limit (honor `Retry-After`); `1001` is auth; `1002` is host/origin/HTTPS.
- **No shell, no arbitrary database connections, no prompts/resources.** Up to 67 tools exist depending on token scopes and module switches: 31 filesystem/ZIP, 30 database (`db_*`, only when the database module is enabled), and 6 diagnostics (`server_*`). Do not attempt `shell`, `prompts/*`, or `resources/*` methods, and never try to pass a host, DSN or credential to a database tool — they are not implemented/not accepted and will error.

## Example: safe text-edit loop

```text
read_file(path="notes/a.txt")
  -> content, sha256: "abc..."
replace_in_file(path="notes/a.txt", search="foo", replace="bar",
                expected_sha256="abc...")
  -> replacements=1, new sha256
read_file(path="notes/a.txt")   # verify
  -> content, new sha256
```

If the `expected_sha256` mismatches, stop and re-read instead of forcing the write.

## Documentation and change reports

When you finish a batch of changes:

- Update affected docs (`README.md`, `docs/*.md`) in the same change.
- Run the full test suite and record pass/fail counts in the change report.
- Call out any new configuration keys, tool arguments, error codes, or security invariants you introduced.
- Do not leave `tests/.tmp` behind; use `TEST_KEEP=1` only for debugging.
