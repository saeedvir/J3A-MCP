# Security model

j3a is built for one threat model: **an AI agent with file/database access
that must not be able to leave its sandbox, escalate privileges, or drag
secrets out through the protocol.** Every layer below is enforced in code and
covered by the test suite.

## Authentication

- **Bearer tokens, hashes only.** `auth.tokens` stores exactly 64 hex chars —
  the SHA-256 of a plaintext `mcp_…` token (CSPRNG, ~256 bits). Config
  validation **rejects** a plaintext `token` key, so a leaked config file
  cannot leak working credentials.
- **Constant-time comparison; no oracle.** Missing/malformed/unknown tokens
  all answer `401` (error code `1001`) with an identical body; the audit log
  records `auth.failure` with the token **id** and reason, never the token.
- **Token length bounds** 16–512 bytes at transport level.
- Every session, confirmation record and rate-limit bucket is **bound to the
  creating token** — credentials cannot be mixed across agents.

## Authorization: four independent layers

A tool is visible and callable only when **all four** agree:

```
token scopes          ∩  server-wide permissions  ∩  module switches  ∩  connection grants
 (auth.tokens[].scopes)   (permissions.*)            (modules.*)        (connections[].permissions)
```

- **Scopes** (11): `read`, `write`, `delete`, `archive`,
  `db_read`, `db_write`, `db_delete`, `db_schema`, `db_export`, `db_drop`,
  `server_info`.
- **Tool invisibility.** `tools/list` returns only tools whose *effective*
  scopes the token holds; calling a hidden tool returns the same
  `-32602 "Unknown tool"` answer as a misspelled name — **capability
  existence is not disclosed**.
- `permissions.read` is the one switch that may not be turned off (a zero-read
  server is meaningless).
- `permissions.database.drop` is off by default; `db_drop_table` only exists
  when token, server-wide permission **and** the connection grant all allow it.
- `permissions.server_info.hostname` / `.env_file_read` gate the two
  potentially sensitive diagnostics outputs (see below).
- `doctor` warns when a capability is enabled server-wide but **no token
  grants it** (dormant permission), and when `database.secret` is empty.

## Transport and host

- **HTTPS mandatory in production** (`security.require_https=true`; the server
  refuses non-TLS requests, or non-`https` `X-Forwarded-Proto` when
  `trust_proxy_headers` is set).
- **Host allow-list** (`security.allowed_hosts`): foreign `Host` headers →
  `403/1002`.
- **Origin allow-list** (`mcp.allowed_origins`): browser cross-origin request
  defense. Exact origins only (no wildcards/paths). The default empty list
  **rejects every request that carries an `Origin` header** while allowing
  headerless server-to-server clients — the safe default.
- Per-token **rate limiting** (file-backed fixed window, `429/1003` +
  `Retry-After`).
- Legacy sessions are 48-hex random ids, sliding TTL, token-bound; `DELETE`
  terminates them (`204`).

## Workspace isolation

`PathGuard` refuses, for every tool: `..`/absolute escapes, control
characters, NUL bytes, Windows device names, symlink resolution targets that
leave the workspace, `security.denied_paths` globs (default: `.env*`,
`*.pem`, `*.key`, `.assistant-config*`), and the server's own config/log/
cache/export paths even inside the workspace. Directory operations additionally
skip `exclude.directories`/`exclude.files`, and recursive delete is switchable
(`security.allow_recursive_delete`).

## Database safety

- **Allowlisted named connections** only; no DSN/credential injection at
  call time; per-connection `readonly` and fine-grained `permissions`.
- **Single-statement lexical classification** of `db_execute_query`
  (multi-statement and `INTO OUTFILE/DUMPFILE` rejected; CTE main-kind
  detection; `EXPLAIN` accepted for DML). This is a pre-filter, not a
  parser — the database account's own privileges remain the final authority.
  Use least-privilege accounts.
- **Structured record tools** build parameterized SQL: identifiers are
  validated and quoted per dialect, values are always bound parameters;
  unfiltered `UPDATE`/`DELETE` are refused.
- **Result/export caps** (`max_result_rows`, `max_result_bytes`,
  `max_export_size`) and basenames-only export filenames.
- **Credential redaction** in listings, errors and diagnostics.
- Two-phase confirmation (below) for everything destructive.

## Two-phase confirmation

Destructive or write-class operations never execute in place. The flow:

1. `db_execute_query` (write/DDL), `db_delete_record`, `db_truncate_table`,
   `db_drop_table`, destructive `db_alter_table`/`db_create_table` variants →
   response with `confirmation_required: true`, an `operation_id`, a
   `challenge`, `expires_at` (default 300 s) and a **frozen preview**
   (operation kind, exact SQL, connection, expected consequences).
2. Present the preview to the user; only after explicit approval call
   `db_confirm_operation` with both values → `executed: true`.
   `db_cancel_operation` discards the pending record instead.

Record properties (all enforced and tested):

| Property | Mechanism |
|---|---|
| Tamper-proof | HMAC-SHA256 over `operation_id \| challenge \| operation` keyed with `database.secret` |
| Single-use | The record is deleted **before** `db_confirm_operation` returns |
| Time-bounded | `confirmation_ttl_seconds` TTL; expired records are burned |
| Token-bound | Only the token that created the preview may confirm (foreign-token confirms are refused and audited) |
| Re-validated | Every permission layer (scope ∩ permissions ∩ module ∩ connection) is re-checked at execution time |
| No silent replay | Replays, wrong challenges, tampered digests and expired records "burn" the pending record and are audited |

**Agent instruction is part of the protocol:** the preview response carries
`instruction: "Present this preview to the user and ask for explicit
approval. Only call db_confirm_operation after the user approves; the
challenge is single-use and expires."`

## Diagnostics safety

- No shell, no process execution, no OS metrics collection — the capability
  surface is exactly what `server_check_capabilities` reports.
- `server_get_node_config` with `include_env_file=true` requires
  `permissions.server_info.env_file_read=true` and redacts every
  secret-looking environment variable (`password`, `secret`, `token`,
  `api_key`, `auth`, `credential`, `private_key` patterns) as `[redacted]`.
- `server_get_info` hides the hostname unless `permissions.server_info.hostname`
  is explicitly enabled; unavailable facts are `null` + a note, never guesses.

## Secret handling

| Secret | Storage | Exposure surface |
|---|---|---|
| Bearer tokens | SHA-256 hash in config (plaintext forbidden by validation) | Printed **once** by `token:generate`; never in logs, never in responses |
| Admin password | scrypt digest (`scrypt$N$r$p$salt$hash`) in `admin.password_hash`; plaintext rejected | None (scrypt verify only) |
| DB credentials | Config values, `${ENV:...}`-friendly | Redacted from listings/errors/diagnostics |
| Confirmation HMAC key | `database.secret` (config) | Never logged; empty value falls back to a derived key and is flagged by `doctor` |
| File contents / tool arguments | — | Audit log records calls **without** arguments' secret or content values |

## Audit logging

`audit.log` (JSON lines, rotated like `app.log`) records:

- `auth.failure` — token id, reason, remote address (never the token)
- tool calls — tool name, token id, outcome (`ok` / `isError`), duration
- confirmation events — creation, confirmation, cancellation, burns, foreign-token attempts

The test suite asserts that neither log ever contains a plaintext token.

## Hardening checklist (production)

- [ ] `security.require_https = true`, TLS terminated in front; `trust_proxy_headers` only behind your own proxy
- [ ] `admin.password_hash` set (never the default `admin`/`admin`)
- [ ] `database.secret` set to a long random value
- [ ] One token per agent, least-privilege scopes; `db_drop` and `server_info.env_file_read` off unless needed
- [ ] Database accounts with the minimum grants (drop almost never)
- [ ] `security.allowed_hosts` set to your hostnames; `mcp.allowed_origins` set to your browser origins if browsers connect
- [ ] `.assistant-config` and `storage/` outside the document root, mode 600
- [ ] `rate_limit` enabled with sane values
- [ ] `logs:prune` in cron (or rely on rotation's own pruning)
- [ ] Workspace and exports backed up **outside** this server — delete tools are irreversible and the server keeps no automatic backups
