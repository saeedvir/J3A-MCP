# MCP Protocol Reference

This server speaks the **Model Context Protocol** over **Streamable HTTP**, on a single `POST /mcp` endpoint (configurable via `mcp.endpoint`), with `DELETE /mcp` for legacy session termination. Both the modern era (`2026-07-28`, stateless) and the legacy session-based eras (`2025-11-25`, `2025-06-18`, `2025-03-26`) are supported on the same endpoint. Responses are plain JSON documents — the server never emits SSE streams — with `Content-Type: application/json; charset=utf-8`.

`/config-mcp` is reserved for the browser administration UI (HTML, own login/CSRF flow, see [security.md](security.md#admin-ui-authentication-config-mcp)); it is not an MCP endpoint and `mcp.endpoint` / `diagnostics.health_endpoint` cannot use that path.

Every MCP request requires:

- `Authorization: Bearer <token>` (see [security.md](security.md#authentication))
- `Content-Type: application/json` for `POST /mcp`
- Body ≤ `mcp.max_request_bytes` (default 2 MiB, else `413`)

Transport responses also include:

- `Cache-Control: no-store`
- `X-Content-Type-Options: nosniff`
- `X-Request-Id: <16 hex chars>` (random per request; recorded in logs as `trace_id`)

## Common request rules (both eras)

| Rule | Result |
|---|---|
| `Content-Type` is not `application/json` (parameters such as `charset` are allowed) | HTTP 415, code `1005` |
| Declared `Content-Length` or actual body length exceeds `mcp.max_request_bytes` | HTTP 413, code `1004` |
| Empty body, or body is not a single JSON object (`jsonrpc` ≠ `"2.0"` or missing `method`, or batch array) | HTTP 400, code `-32700` (parse) or `-32600` (invalid request) |
| Invalid `id` (not an integer or non-empty ≤200-char string) | HTTP 400, code `-32600` |
| Authentication failure | HTTP 401, code `1001`, `WWW-Authenticate: Bearer realm="mcp", error="invalid_token"` |
| Rate limit exceeded | HTTP 429, code `1003`, `Retry-After: <seconds>` |
| `Host` / `Origin` / HTTPS violation | HTTP 400 or 403, code `1006` or `1002` (see [security.md](security.md#request-hardening)) |
| `GET` or other non-POST/DELETE method on `/mcp` | HTTP 405, code `1008`, `Allow: POST, DELETE` |
| Unknown route (outside `mcp.endpoint` / health endpoint; `/config-mcp` serves the admin UI HTML) | HTTP 404, code `1007`, JSON body `{"error":{"code":1007,"message":"Not found."}}` (no `jsonrpc`/`id` — routing-level, not JSON-RPC, error) |

## Era selection

On `POST /mcp` the transport picks modern or legacy semantics using:

| Signal | Result |
|---|---|
| No `Mcp-Session-Id` header and method is `server/discover` | Modern |
| No `Mcp-Session-Id` header, `MCP-Protocol-Version` header present and not one of the configured legacy versions | Modern — even for legacy-only method names such as `initialize` (which then fails with `404` / `-32601` as an unknown modern method) |
| No session header, no version header, method is not `initialize`, and body `_meta["io.modelcontextprotocol/protocolVersion"]` is a non-legacy version | Modern |
| A `Mcp-Session-Id` header is present, or the method is `initialize` with no modern signals | Legacy |

In practice: **modern clients must always send `MCP-Protocol-Version: 2026-07-28`**; legacy clients send `initialize` first and then reuse the returned session id.

### Modern era — `2026-07-28` (stateless)

There are no server-side sessions. Each request is self-describing. Required elements:

1. `MCP-Protocol-Version` header, equal to `2026-07-28` (any other configured version in the header is only "modern" when it is not a legacy version; in the default configuration only `2026-07-28` qualifies).
2. `params._meta["io.modelcontextprotocol/protocolVersion"]` — must equal the header value exactly. Missing or mismatched → `400` / `-32020`.
3. `params._meta["io.modelcontextprotocol/clientCapabilities"]` — must be a JSON object (an empty object `{}` is fine). Missing or not an object → `400` / `-32602`.
4. `Mcp-Method` header equal to the JSON-RPC body `method`. Missing/mismatched → `400` / `-32020`.
5. For `tools/call` only: `Mcp-Name` header equal to body `params.name`. May be RFC 2047-style Base64: `=?base64?<base64>?=`. Missing/mismatched/invalid UTF-8 → `400` / `-32020`.
6. `params._meta["io.modelcontextprotocol/clientInfo"]` is optional; when present it is recorded in audit context (truncated to 100/50 chars).

All modern results include:

- `resultType: "complete"`
- `_meta["io.modelcontextprotocol/serverInfo"]` = `{"name": <app.name>, "version": <app.version>}`

`server/discover` additionally returns:

```json
{
  "resultType": "complete",
  "supportedVersions": ["2026-07-28", "2025-11-25", "2025-06-18", "2025-03-26"],
  "capabilities": {"tools": {}},
  "_meta": {"io.modelcontextprotocol/serverInfo": {"name": "P3A - PHP AI Assistant MCP", "version": "1.0.0"}},
  "instructions": "File-management MCP server ...",
  "ttlMs": 600000,
  "cacheScope": "public"
}
```

- `supportedVersions` is the configured `mcp.supported_versions` list.
- `ttlMs: 600000` / `cacheScope: "public"` hint that the discovery payload (protocol metadata, not per-client tool state) is shareable for 10 minutes.
- `capabilities.tools` is an empty object; tool discovery happens through `tools/list`, not capabilities.

`tools/list` additionally returns:

```json
{
  "resultType": "complete",
  "tools": [ ... ],
  "ttlMs": 60000,
  "cacheScope": "private",
  "_meta": { "io.modelcontextprotocol/serverInfo": { ... } }
}
```

- `cacheScope: "private"` because the visible tool set depends on the token's scopes; do not share across credentials.
- `ttlMs: 60000` hints a short revalidation window.
- Tools are returned **deterministically sorted by name**; each entry has `name`, `title`, `description`, `inputSchema` (with `additionalProperties: false`), and MCP annotations (`readOnlyHint`, `destructiveHint`, `idempotentHint`).
- A non-empty `cursor` parameter is rejected with JSON-RPC `-32602` ("this server returns all available tools in a single page"); cursor-based pagination is not used.
- A token missing scopes simply gets fewer tools; there is no per-tool error in the list.

### Legacy era — `2025-11-25`, `2025-06-18`, `2025-03-26` (sessions)

`initialize` handshake (required for all subsequent requests on a session):

```json
POST /mcp
{
  "jsonrpc": "2.0",
  "id": 1,
  "method": "initialize",
  "params": {
    "protocolVersion": "2025-11-25",
    "capabilities": {},
    "clientInfo": {"name": "my-client", "version": "1.0"}
  }
}
```

- `protocolVersion` is optional. If present and one of the configured legacy versions, that version is negotiated; otherwise the **first configured legacy version** is used (`2025-11-25` in the default configuration).
- Response is HTTP 200 with `Mcp-Session-Id: <48 lowercase hex chars>` header and:

```json
{
  "jsonrpc": "2.0",
  "id": 1,
  "result": {
    "protocolVersion": "2025-11-25",
    "capabilities": {"tools": {}},
    "serverInfo": {"name": "P3A - PHP AI Assistant MCP", "version": "1.0.0"},
    "instructions": "File-management MCP server ..."
  }
}
```

Subsequent requests on the session:

- Include `Mcp-Session-Id: <id>` header (and optionally `MCP-Protocol-Version: <session's version>` — if present it must equal the session's negotiated version, else `400` / `-32022` with `data.supported` = `[session version]`).
- Missing session header → HTTP 400 / code `1006` ("Send initialize first").
- Unknown / expired / foreign session → HTTP 404 / code `1007`.
- Sessions are bound to the token that created them; another token using the same `Mcp-Session-Id` gets `404` / `1007`.
- Legacy results do **not** carry `resultType` or caching metadata. `ping` returns `{}`.

`DELETE /mcp` with `Mcp-Session-Id` terminates the session:

- HTTP 204, empty body, when the session exists and belongs to the caller.
- HTTP 400 / code `1006` when the header is missing; HTTP 404 / code `1007` for unknown/expired sessions.
- If `mcp.legacy_sessions=false`, `DELETE` returns HTTP 405 / code `1008` with `Allow: POST`.

### Notifications

Both eras accept JSON-RPC notifications (no `id`) after authentication and era-specific header validation, and acknowledge with HTTP `202` and an empty body. No state is created by a notification.

## Method support matrix

| Method | Modern `2026-07-28` | Legacy | Notes |
|---|---|---|---|
| `server/discover` | Yes | — (unknown) | Modern-only discovery. |
| `initialize` | No (unknown method → 404 / `-32601`) | Yes | Legacy handshake. |
| `ping` | Yes (returns `{}` plus `resultType`) | Yes (returns `{}`) | Keep-alive; no side effects. |
| `tools/list` | Yes | Yes | Scope-dependent; legacy lacks caching metadata. |
| `tools/call` | Yes (requires `Mcp-Name`) | Yes | Tool execution. |
| `resources/read`, `prompts/get` | Header validation only | Header validation only | Declared in `LEGACY_NAME_METHODS` for `Mcp-Name` mirroring; unimplemented → `404` / `-32601` (modern) or `JSON-RPC -32601` (legacy). |
| Any other method | `404` / `-32601` | JSON-RPC `-32601` | No other server methods are implemented. |

## `tools/call` request and result

### Success

```json
POST /mcp
{
  "jsonrpc": "2.0",
  "id": 4,
  "method": "tools/call",
  "params": {
    "name": "read_file",
    "arguments": {"path": "docs/example.txt"},
    "_meta": {
      "io.modelcontextprotocol/protocolVersion": "2026-07-28",
      "io.modelcontextprotocol/clientInfo": {"name": "client", "version": "1.0"},
      "io.modelcontextprotocol/clientCapabilities": {}
    }
  }
}
```

Headers (modern): `MCP-Protocol-Version: 2026-07-28`, `Mcp-Method: tools/call`, `Mcp-Name: read_file`.

Modern success response:

```json
{
  "jsonrpc": "2.0",
  "id": 4,
  "result": {
    "resultType": "complete",
    "content": [
      { "type": "text", "text": "{\n  \"content\": \"alpha\\nbeta\\ngamma\\n\",\n  \"sha256\": \"...\",\n  \"lines\": 3,\n  \"size\": 17,\n  \"mtime\": \"2026-12-21T04:36:42+00:00\"\n}" }
    ],
    "structuredContent": {
      "content": "alpha\nbeta\ngamma\n",
      "sha256": "4fdbc4412996...",
      "lines": 3,
      "size": 17,
      "mtime": "2026-12-21T04:36:42+00:00"
    },
    "isError": false,
    "_meta": {"io.modelcontextprotocol/serverInfo": {"name": "P3A - PHP AI Assistant MCP", "version": "1.0.0"}}
  }
}
```

- `content[0].text` is a pretty-printed JSON serialization of `structuredContent` (the tool's structured data). The text always mirrors `structuredContent` on success.
- `structuredContent` is omitted from the result on **tool errors**.
- Legacy responses: same result object without `resultType` and without `_meta` metadata.

### Tool execution error (a valid tool, but the operation failed)

```json
{
  "jsonrpc": "2.0",
  "id": 4,
  "result": {
    "resultType": "complete",
    "content": [
      { "type": "text", "text": "File not found: notes/missing.txt" }
    ],
    "isError": true,
    "_meta": { "io.modelcontextprotocol/serverInfo": { ... } }
  }
}
```

Tool-level failures (missing file, protected path, validation error, limit exceeded, unknown argument) are **results** with `isError: true`, not JSON-RPC errors. The HTTP status is still 200 in both eras.

### Protocol-level error (unknown tool, bad params, header mismatch)

```json
{
  "jsonrpc": "2.0",
  "id": 4,
  "error": { "code": -32602, "message": "Unknown tool: no_such_tool" }
}
```

An unknown or scope-denied tool returns JSON-RPC `-32602` with the message `Unknown tool: <name>` so that the server does not disclose which tools exist for a restricted credential. Modern requests with missing/invalid `params._meta["io.modelcontextprotocol/clientCapabilities"]`, or `tools/call` with a missing/invalid `params.name`, also return `-32602` (HTTP 400 in the modern header-mismatch cases, HTTP 200 when only the tool/argument-level problem is detected after header checks pass).

## Error code table

| JSON-RPC / app code | HTTP status | Meaning |
|---|---|---|
| `-32700` | 400 | Parse error: body is not valid JSON, or empty. |
| `-32600` | 400 | Invalid Request: not a JSON-RPC 2.0 object, invalid `id`, batch request, or `initialize` sent without an `id` (legacy). |
| `-32601` | 404 (modern) / 200 (legacy) | Method not found. Modern: any unknown method including `initialize`. Legacy: methods outside the supported set return the JSON-RPC error with HTTP 200. |
| `-32602` | 400 or 200 | Invalid params: missing `clientCapabilities`, missing `tools/call` `name`, invalid cursor, unknown/unauthorized tool. |
| `-32020` | 400 | Header mismatch: `MCP-Protocol-Version` vs body, `Mcp-Method` vs body `method`, or `Mcp-Name` vs `params.name`. |
| `-32022` | 400 | Unsupported protocol version, or version mismatch for a legacy session. `data.supported` and `data.requested` are included. |
| `1001` | 401 | Bearer authentication failure. |
| `1002` | 403 | Forbidden: `Host` not allowed, `Origin` not allowed, or HTTPS required but not detected. |
| `1003` | 429 | Rate limit exceeded; `Retry-After` is set to the remaining window seconds. |
| `1004` | 413 | Request body exceeds `mcp.max_request_bytes`. |
| `1005` | 415 | `Content-Type` is not `application/json`. |
| `1006` | 400 | Bad request at the transport level: missing session header, legacy sessions disabled, or security validation failure mapped to 400. |
| `1007` | 404 | Not found: unknown route, unknown/expired/foreign session. |
| `1008` | 405 | Method not allowed (for example `GET /mcp`, or `DELETE` when legacy sessions are disabled). `Allow` header lists permitted methods. |
| `1009` | 500 | Internal server error (unhandled exception in the transport, bootstrap failure, or application-level failure). |

Standard JSON-RPC constants `JsonRpc::PARSE_ERROR`, `INVALID_REQUEST`, `METHOD_NOT_FOUND`, `INVALID_PARAMS`, `INTERNAL_ERROR` and app-specific `JsonRpc::APP_*` are defined in `src/Mcp/JsonRpc.php`. Application error responses (codes 1000-series) are emitted without a `jsonrpc`/`id` envelope by `Application` (routing/health failures), and with the envelope by the transport (JSON-RPC-style transport errors).

## Tool call semantics and limits

All tools operate on **workspace-relative paths**. The resolved absolute path must be inside `workspace.root` and below it; escape attempts are rejected. Tool schemas set `additionalProperties: false`, and the dispatcher also rejects unknown argument keys at runtime (tool-level error, not a JSON-RPC error).

Common argument constraints:

- `path` / `archive` / `source` / `destination` / `new_path`: string, max 4096 characters, workspace-relative. Some read/list/find tools default to the workspace root when omitted.
- `content`: UTF-8 text, max 128 MiB per argument, but the resulting file is capped at `limits.max_write_bytes` (default 2 MiB).
- `expected_sha256` / `expected_mtime_ms` (optional on write/replace/insert tools): optimistic-concurrency guards. Passing them makes the operation fail cleanly if the file changed since your last read.
- `page` (1-based) / `limit` (items per page): `page` 1–100000, `limit` 1–`limits.pagination.max_limit` (default 500). Omitting `limit` uses `limits.pagination.default_limit` (default 100).
- `include` / `exclude` (arrays of glob patterns): max 200 patterns each; matched with forward-slash glob semantics against relative paths and base names.
- `max_depth` (tree/list/stats): 1–`limits.max_tree_depth` (default 10, cap 64).
- `max_files`, `max_results`: bounded by `limits.max_search_files` and `limits.max_search_results`; omitted values use the configured defaults.
- `query` for `search_text`: max 2000 bytes, literal single-line match, case-insensitive by default.
- `query` for `search_regex` and `use_regex` mode of `replace_in_file`: max `limits.regex_max_pattern_length` (default 500) bytes, no delimiters, evaluated per line with PCRE Unicode mode and `limits.regex_backtrack_limit` (default 100,000) backtrack budget.
- `read_file_chunk.offset_bytes` must be on a UTF-8 character boundary; the returned `next_offset` is null at EOF. `length_bytes` is bounded by `limits.max_chunk_bytes`.
- `set_permissions.mode`: 3- or 4-digit octal, no special (setuid/setgid/sticky) bits; no effect on Windows.
- ZIP `sources`: 1–1000 workspace-relative paths; symlinks, protected/denied paths, and excluded directories are skipped. `overwrite` controls replacement of an existing archive (create/add) or existing destination files (extract).
- `zip_extract.entries`: optional list of exact entry names or directory prefixes to extract, max 5000; when present, every other entry in the archive is still validated for safety before any extraction starts.

Tool errors include:

- Domain exceptions translated to `isError: true` with a human-readable message (for example `File not found: notes/a.txt`, `Search text was not found.`, `Access denied for protected path: .env`, `Request body exceeds the 2097152 byte limit`).
- Unexpected exceptions become `Internal tool error.` (logged to `app.log` with class/message/line) and are never leaked to the client.

## Result envelopes (summary)

- **Success (modern):** `resultType`, `content`, `structuredContent`, `isError: false`, `_meta`.
- **Success (legacy):** `content`, `structuredContent`, `isError: false` (no `resultType`, no `_meta`).
- **Tool error (both eras):** `content` (message), `isError: true`, no `structuredContent`. Modern adds `resultType` and `_meta`.
- **Protocol error:** `error: {code, message, data?}` and no `result`.

## Client configuration

### OpenCode

`opencode.json` (project or `.opencode/opencode.json`):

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

`P3A_TOKEN` is the plaintext bearer token from `token:generate`. Verify with `opencode mcp list`. If you previously ran an older client build that expected pre-fix `tools/list` responses, run `opencode service restart` so cached failures are cleared.

For a non-OpenCode client, configure the MCP server at the same URL with the `Authorization` header. Modern clients must send `MCP-Protocol-Version: 2026-07-28`, `Mcp-Method`, and (for `tools/call`) `Mcp-Name`, and put `protocolVersion`/`clientCapabilities` under `params._meta`.

### Curl sanity check

```bash
curl -sS -X POST "https://assistant.example.com/mcp" \
  -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" \
  -H "MCP-Protocol-Version: 2026-07-28" \
  -H "Mcp-Method: server/discover" \
  -d '{"jsonrpc":"2.0","id":1,"method":"server/discover","params":{"_meta":{"io.modelcontextprotocol/protocolVersion":"2026-07-28","io.modelcontextprotocol/clientInfo":{"name":"curl","version":"1.0"},"io.modelcontextprotocol/clientCapabilities":{}}}}'
```

## Compatibility notes

- Verified live with **OpenCode `v2.6.4`**: `server/discover`, `tools/list` (31 filesystem tools on the v1 token; 67 total when the database and diagnostics scopes/modules are enabled), `tools/call` through Code Mode `tools.p3a.*` bridge, and session-based legacy `initialize` + `tools/list` + `tools/call`.
- If a client only supports one era, use that era's handshake and ignore the other.
- The `2025-06-18` and `2025-03-26` legacy versions are accepted only if listed in `mcp.supported_versions`; by default all four versions are supported.
- The server does **not** implement `resources/read`, `prompts/get`, or any prompt/resource server-side methods; they are treated as unknown (JSON-RPC `-32601`) once era/header validation passes.

---

## Tool reference

All paths are workspace-relative. `REQ` = required, `opt` = optional. Types are JSON types; `string|null` allows the null literal. Defaults shown are the tool's defaults (not configuration defaults). Argument names and types are strict — sending unknown keys produces a tool-level error.

### Read / discovery tools (scope `read`, 14 tools)

#### `read_file`

Read a UTF-8 text file (up to `limits.max_read_bytes`) and return content, line count, size, mtime and SHA-256. Binary files are refused. Use the returned `sha256` as `expected_sha256` in edit tools for safe concurrent edits.

| Arg | Type | Required | Description |
|---|---|---|---|
| `path` | string (max 4096) | REQ | Workspace-relative path of the text file. |

Result: `{ content, lines, size, sha256, mtime, is_binary }`.

#### `read_file_lines`

Read a 1-based inclusive line range from a UTF-8 text file. Entire file must fit within `limits.max_read_bytes`.

| Arg | Type | Required | Description |
|---|---|---|---|
| `path` | string | REQ | Text file path. |
| `start_line` | integer (≥1) | REQ | First line (1-based, inclusive). |
| `end_line` | integer (≥1) | opt | Last line (1-based, inclusive). Omit to read to the end. |

Result: `{ lines: [{number, text}], total_lines, size, ... }`.

#### `read_file_chunk`

Read a byte range from a large UTF-8 text file (up to `limits.max_chunked_file_bytes`) without splitting multi-byte characters.

| Arg | Type | Required | Description |
|---|---|---|---|
| `path` | string | REQ | Text file path. |
| `offset_bytes` | integer (≥0) | REQ | Byte offset to start reading from (must be on a UTF-8 character boundary). |
| `length_bytes` | integer (≥1) | opt | Bytes to read, bounded by `limits.max_chunk_bytes`. Omit for up to 64 KiB. |

Result: `{ content, offset, next_offset, eof }` (where `next_offset` is `null` at EOF).

#### `list_directory`

List direct children of a workspace-relative directory (non-recursive). Protected and excluded entries are omitted. Supports glob `include`/`exclude` filters and pagination.

| Arg | Type | Required | Description |
|---|---|---|---|
| `path` | string | opt, default `"."` | Directory to list. |
| `page` | integer (≥1) | opt, default 1 | 1-based page number. |
| `limit` | integer (1–5000) | opt | Items per page. Omit for the configured default. |
| `include` | array (≤200) | opt | Only include entries matching these glob patterns. |
| `exclude` | array (≤200) | opt | Exclude entries matching these glob patterns. |

Result: paginated items (name, path, type, size, mtime) plus `total`, `returned`, `page`, `limit`, `has_more`, `truncated`.

#### `list_directory_recursive`

Recursively list files and directories under a path with depth, size, mtime and pagination. Symbolic links are never followed; excluded directories are skipped.

| Arg | Type | Required | Description |
|---|---|---|---|
| `path` | string | opt, default `"."` | Root to scan. |
| `max_depth` | integer (1–64) | opt, default 3 | Maximum recursion depth. |
| `page` / `limit` | integer | opt | Pagination (same semantics as `list_directory`). |
| `include` / `exclude` | array | opt | Glob filters. |

#### `get_file_info`

Metadata for a file or directory: type, size, extension, MIME type, octal permissions, timestamps, binary flag, and (for files up to `limits.max_read_bytes`) SHA-256.

| Arg | Type | Required | Description |
|---|---|---|---|
| `path` | string | REQ | File or directory path. |
| `include_sha256` | boolean | opt, default true | Include the SHA-256 digest for reasonably sized files. |

#### `get_directory_tree`

Nested tree of directories and files. Useful for understanding project structure. Truncates at the configured walk limit and skips excluded directories and symlinks.

| Arg | Type | Required | Description |
|---|---|---|---|
| `path` | string | opt, default `"."` | Root directory. |
| `max_depth` | integer (1–64) | opt, default 3 | Maximum tree depth. |
| `include` / `exclude` | array | opt | Glob filters; ancestor directories of matching nodes are retained. |

Result: `{ root: {name, path, type, children: [...]}, max_depth, truncated, skipped_symlinks }`.

#### `get_directory_stats`

Compute file count, directory count, total bytes, per-extension breakdown and empty directories for a path.

| Arg | Type | Required | Description |
|---|---|---|---|
| `path` | string | opt, default `"."` | Directory. |
| `max_depth` | integer (1–64) | opt, default 10 | Depth for statistics. |

Result: `{ path, max_depth, files, directories, total_bytes, by_extension, empty_directories_count, empty_directories, truncated, skipped_symlinks }`.

#### `find_files`

Find files under a path by name glob, extension list and glob filters, with depth limit and pagination. Excluded directories and symbolic links are skipped.

| Arg | Type | Required | Description |
|---|---|---|---|
| `path` | string | opt, default `"."` | Directory to search. |
| `name_pattern` | string\|null (≤255) | opt | Optional glob matched against file names. |
| `extensions` | array (≤100) | opt | Optional file extensions (with or without leading dot). |
| `max_depth` | integer (1–64) | opt, default 10 | Maximum recursion depth. |
| `page` / `limit` | integer | opt | Pagination. |
| `include` / `exclude` | array | opt | Glob filters. |

#### `find_empty_directories`

Find directories that contain no entries beneath a path, with pagination. Protected and excluded directories are ignored.

| Arg | Type | Required | Description |
|---|---|---|---|
| `path`, `max_depth`, `page`, `limit`, `include`, `exclude` | — | opt | Same semantics as `find_files`. |

Result: paginated list of empty-directory paths.

#### `search_text`

Search workspace text files line-by-line for literal text. Skips binary files, oversized files, excluded directories, protected paths, and symlinks. Results are bounded and report truncation.

| Arg | Type | Required | Description |
|---|---|---|---|
| `query` | string (1–2000) | REQ | Literal text (single line; case-insensitive by default). |
| `paths` | array (≤50) | opt, default `"."` | Files/directories to search. |
| `include` / `exclude` | array (≤200) | opt | Glob filters. |
| `max_results` | integer (1–5000) | opt | Maximum matches to return. |
| `max_depth` | integer (1–64) | opt, default 10 | Maximum directory depth. |
| `max_files` | integer (1–1000000) | opt | Maximum files to scan. |
| `case_sensitive` | boolean | opt, default false | Case-sensitive matching. |

Result: `{ query, total, returned, matches: [{path, line, column, text, snippet}], truncated, ... }`.

#### `search_regex`

Same as `search_text` but with a PCRE regular expression (no delimiters, evaluated line-by-line with the configured backtrack budget).

| Arg | Type | Required | Description |
|---|---|---|---|
| `query` | string (1–4000) | REQ | Regex (no delimiters). |
| Remaining args | — | opt | Same as `search_text` (without `case_sensitive`). |

#### `zip_list`

List entries of a ZIP archive with pagination: name, size, compressed size, timestamps, directory/symlink/encryption flags, and safety checks. Does not extract anything.

| Arg | Type | Required | Description |
|---|---|---|---|
| `archive` | string | REQ | Workspace-relative path of the `.zip` archive. |
| `page` / `limit` | integer | opt | Pagination (same rules as directory tools). |

Result: paginated entry metadata plus `total`, `returned`, `has_more`.

#### `zip_inspect`

Analyze a ZIP archive before extraction: entry counts, total uncompressed/compressed sizes, compression ratio, largest files, encrypted entries, symlinks, unsafe path patterns, and whether it fits the configured extraction limits.

| Arg | Type | Required | Description |
|---|---|---|---|
| `archive` | string | REQ | ZIP path. |

Result: `{ entry_count, file_entries, directory_entries, total_compressed_bytes, total_uncompressed_bytes, compression_ratio, largest_files, unsafe_paths, symlink_entries, encrypted_entries, safe_to_extract, ... }`.

### Write / edit / directory tools (scope `write`, 11 tools)

All write tools refuse binary or non-UTF-8 content, enforce `limits.max_write_bytes`, write atomically (temp file + rename) where applicable, and respect `security.denied_paths` and workspace isolation. `expected_sha256` / `expected_mtime_ms` are optional optimistic-concurrency guards.

#### `create_file`

Create a new UTF-8 text file in the workspace. By default fails if the file already exists; set `overwrite=true` to replace it.

| Arg | Type | Required | Description |
|---|---|---|---|
| `path` | string | REQ | Workspace-relative path. |
| `content` | string | REQ | UTF-8 text content. |
| `overwrite` | boolean | opt, default false | Replace an existing file. |
| `create_dirs` | boolean | opt, default true | Create missing parent directories. |

Result: `{ path, bytes, sha256, mtime, created, already_existed }`.

#### `write_file`

Create or fully replace a UTF-8 text file atomically. Strongly recommended: pass `expected_sha256` (from `read_file` / `get_file_info`) to avoid overwriting concurrent changes.

| Arg | Type | Required | Description |
|---|---|---|---|
| `path` | string | REQ | File path. |
| `content` | string | REQ | Complete new content. |
| `expected_sha256` | string\|null | opt | Fail if the current file SHA-256 differs. |
| `expected_mtime_ms` | integer | opt | Fail if the current mtime (ms) differs. |
| `create_dirs` | boolean | opt, default true | Create missing parents. |

#### `append_file`

Append UTF-8 text to a text file (or create it if missing), atomically. Refuses binary files and results that exceed `limits.max_write_bytes`.

| Arg | Type | Required | Description |
|---|---|---|---|
| `path` | string | REQ | Text file path. |
| `content` | string | REQ | Text to append. |
| `expected_sha256` | string\|null | opt | Concurrency guard. |
| `create_if_missing` | boolean | opt, default true | Create the file if it does not exist. |

#### `replace_in_file`

Replace the first (or all, with `replace_all=true`) occurrences of literal text or a regular expression inside a UTF-8 text file. Fails if the search text is not found.

| Arg | Type | Required | Description |
|---|---|---|---|
| `path` | string | REQ | Text file. |
| `search` | string (1–4000) | REQ | Literal text (or regex when `use_regex=true`). |
| `replace` | string | REQ | Replacement (may be empty to delete; may contain backreferences in regex mode). |
| `use_regex` | boolean | opt, default false | Treat `search` as a PCRE regex. |
| `replace_all` | boolean | opt, default false | Replace every match. |
| `expected_sha256` | string\|null | opt | Concurrency guard. |

Result: `{ path, replacements, sha256, ... }` (`replacements` is `0` or more; `0` raises a tool error "Search text was not found.").

#### `replace_lines`

Replace an inclusive 1-based line range with new text, preserving the file's line-ending style.

| Arg | Type | Required | Description |
|---|---|---|---|
| `path` | string | REQ | Text file. |
| `start_line` | integer (≥1) | REQ | First line to replace (1-based, inclusive). |
| `end_line` | integer (≥1) | REQ | Last line to replace (1-based, inclusive). |
| `content` | string | REQ | Replacement text (may be empty to delete the range). |
| `expected_sha256` / `expected_mtime_ms` | — | opt | Concurrency guards. |

#### `insert_content`

Insert text before a given 1-based line number, preserving the file's line-ending style. Use `line = total_lines + 1` to append at the end.

| Arg | Type | Required | Description |
|---|---|---|---|
| `path` | string | REQ | Text file. |
| `line` | integer (≥1) | REQ | Line before which to insert. |
| `content` | string | REQ | Non-empty text to insert. |
| `expected_sha256` / `expected_mtime_ms` | — | opt | Concurrency guards. |

#### `create_directory`

Create a directory. Reports `already_existed=true` if it was already present. Fails if a file exists at the path.

| Arg | Type | Required | Description |
|---|---|---|---|
| `path` | string | REQ | Directory path to create. |
| `recursive` | boolean | opt, default true | Create missing parents. |

#### `rename_path`

Rename a file or directory to a new workspace-relative path. Fails if the destination exists unless `overwrite=true`. Refuses to replace non-empty directories.

| Arg | Type | Required | Description |
|---|---|---|---|
| `path` | string | REQ | Current path. |
| `new_path` | string | REQ | New path. |
| `overwrite` | boolean | opt, default false | Replace existing destination file or empty directory. |
| `create_dirs` | boolean | opt, default true | Create missing destination parents. |

#### `move_path`

Move or rename a file or directory to a new workspace path. Works across directories on the same filesystem. Protected/denied paths cannot be moved; symlinks are never followed when resolving parents.

| Arg | Type | Required | Description |
|---|---|---|---|
| `source` | string | REQ | Current path. |
| `destination` | string | REQ | Destination path. |
| `overwrite` | boolean | opt, default false | Replace existing destination file or empty directory. |
| `create_dirs` | boolean | opt, default true | Create missing destination parents. |

#### `copy_path`

Copy a file or directory tree within the workspace. Directory copies include files and subdirectories; protected/denied paths or symlinks inside the source abort the copy and clean up partial output.

| Arg | Type | Required | Description |
|---|---|---|---|
| `source` | string | REQ | Source file or directory. |
| `destination` | string | REQ | Destination path. |
| `overwrite` | boolean | opt, default false | Replace existing destination file. |
| `recursive` | boolean | opt, default true | Required true to copy a directory and its contents. |
| `create_dirs` | boolean | opt, default true | Create missing destination parents. |

#### `set_permissions`

Change Unix-style permission bits (`0000`–`7777`) on a workspace file or directory, optionally recursively. Symlinks and protected/denied paths are skipped. On Windows this has no effect on access checks.

| Arg | Type | Required | Description |
|---|---|---|---|
| `path` | string | REQ | File or directory. |
| `mode` | string (3–4 digits) | REQ | Octal mode, e.g. `"0644"` or `"755"`. Special bits are not allowed. |
| `recursive` | boolean | opt, default false | Apply to directory contents. |

### Delete tools (scope `delete`, 2 tools)

Irreversible. Protected/denied files cannot be deleted.

#### `delete_file`

Permanently delete a single file or symbolic link inside the workspace. Directories are refused (use `delete_directory`).

| Arg | Type | Required | Description |
|---|---|---|---|
| `path` | string | REQ | File path. |

Result: `{ path, deleted: true }`.

#### `delete_directory`

Permanently delete a directory. Empty directories can be deleted by default; non-empty directories require `recursive=true` and `security.allow_recursive_delete=true`. Aborts if the directory contains protected or denied paths.

| Arg | Type | Required | Description |
|---|---|---|---|
| `path` | string | REQ | Directory path. |
| `recursive` | boolean | opt, default false | Delete non-empty directories. |

### Archive tools (scopes `write` + `archive`, 4 tools; `delete_archive` also needs `delete`)

ZIP archives are the only archive format. Every tool enforces the `archive.*` limits and validates entry names against Zip Slip, absolute paths, symlinks, and encrypted entries. `zip_extract` never overwrites existing files by default and rolls back partial extractions on failure.

#### `zip_create`

Create a new ZIP archive from selected workspace files/directories. Archive path must end with `.zip`. Enforces `archive.max_archive_entries` and `archive.max_archive_bytes`.

| Arg | Type | Required | Description |
|---|---|---|---|
| `archive` | string | REQ | Workspace-relative `.zip` path. |
| `sources` | array (1–1000) | REQ | Workspace-relative files/directories to include. |
| `compression_level` | integer (0–9) | opt | ZIP compression level (0 = store, 9 = maximum). Omit for the configured default. |
| `overwrite` | boolean | opt, default false | Replace an existing archive. |

Result: `{ archive, files_added, directories_added, entries_added, bytes_written, entries_overwritten }`.

#### `zip_add`

Add files/directories to an existing ZIP archive, optionally replacing entries with the same name when `overwrite=true`. Staged through a temporary copy and finalized atomically.

| Arg | Type | Required | Description |
|---|---|---|---|
| `archive` | string | REQ | Existing `.zip` archive. |
| `sources` | array (1–1000) | REQ | Workspace-relative files/directories to add. |
| `compression_level` | integer (0–9) | opt | Compression level. |
| `overwrite` | boolean | opt, default false | Replace same-named entries. |

Duplicate entry names coming from overlapping sources are rejected.

#### `zip_extract`

Safely extract a ZIP archive into the workspace. Every entry is validated first: Zip Slip, absolute/backslash paths, symlinks, and encrypted entries are rejected even for selective extraction. Entry count, per-file size, total size, and compression-ratio caps prevent zip bombs; bytes are written with a cap; existing files are never overwritten unless `overwrite=true`; on failure, files created during the extraction are rolled back.

| Arg | Type | Required | Description |
|---|---|---|---|
| `archive` | string | REQ | `.zip` archive to extract. |
| `destination` | string | opt, default `"."` | Workspace-relative destination directory. |
| `entries` | array (≤5000) | opt | Exact entry names or directory prefixes to extract. Omit to extract everything. |
| `overwrite` | boolean | opt, default false | Replace existing destination files. |
| `create_dirs` | boolean | opt, default true | Create the destination directory if missing. |

Result: `{ archive, destination, files_extracted, directories_created, entries_extracted, bytes_written, entries_overwritten, skipped_entries }`.

#### `delete_archive`

Permanently delete a `.zip` archive file from the workspace. Requires both `delete` and `archive` scopes. This action is irreversible.

| Arg | Type | Required | Description |
|---|---|---|---|
| `archive` | string | REQ | `.zip` archive path. |

Result: `{ archive, deleted: true }`.

### Database tools (module `database`; scopes `db_*`, 30 tools)

The database module is registered only when `modules.database=true`, `database.enabled=true` and `permissions.database.enabled=true`. Every tool takes an optional `connection` argument (a configured connection name; omitted = `database.default_connection`) and works only against those allowlisted connections. `database` optionally selects the target schema for MySQL/MariaDB: record, mutation, DDL and export tools qualify the table reference with it (and schema discovery uses it); for SQLite it is ignored. Credentials never appear in any result, error or log. Column names and table names are validated and identifier-quoted; values are always bound as parameters. Discovery/record tools also accept `database`; pagination uses `page`/`limit` (1-based, bounded) or `limit`/`offset`.

Common filter arguments:

- `where`: object mapping `column` to a scalar (equality) or `{"operator": "<op>", "value": <v>}` with operators `=`, `<>`, `!=`, `<`, `<=`, `>`, `>=`, `LIKE`, `NOT LIKE`, `IN`, `NOT IN`, `IS NULL`, `IS NOT NULL` (`IN`/`NOT IN` values are arrays of at most 200 scalars). Column names are validated; values are never interpolated into SQL. Unfiltered updates/deletes are refused.
- `order_by`: array (max 20) of `"column"` or `"column DESC"`/`"column ASC"`.
- `columns`: list of selectable columns; `"*"` is accepted only as the sole entry and returns all columns.

#### Discovery and schema inspection (scope `db_read`, 13 tools)

| Tool | Args | Result |
|---|---|---|
| `db_list_connections` | — | `{ default_connection, connections: [{ name, enabled, readonly, default }], note }` — no hosts or credentials. |
| `db_test_connection` | `connection`, `database` | `{ connection, driver, pdo_driver, status: "ok", engine, version, detected, note, duration_ms }`; failures are sanitized. |
| `db_get_server_info` | `connection`, `database` | Engine, server version, active database, charset, collation, server timezone. |
| `db_list_databases` | `connection`, `database` | `{ connection, databases }` with system schemas hidden. |
| `db_list_tables` | `connection`, `database`, `page`, `limit` | Paginated `{ connection, items, total, page, limit, has_more }`. |
| `db_list_views` | `connection`, `database` | `{ connection, views }`. |
| `db_describe_table` | `connection`, `database`, `table` (REQ) | `{ columns, indexes, constraints, status }`. |
| `db_get_columns` | `connection`, `database`, `table` (REQ) | `{ connection, table, columns }`. |
| `db_get_indexes` | `connection`, `database`, `table` (REQ) | `{ connection, table, indexes }`. |
| `db_get_foreign_keys` | `connection`, `database`, `table` (REQ) | `{ connection, table, foreign_keys }` with local/referenced columns and rules. |
| `db_get_constraints` | `connection`, `database`, `table` (REQ) | `{ connection, table, constraints }`. |
| `db_get_table_status` | `connection`, `database`, `table` (REQ) | `{ connection, table, status }`. |
| `db_get_table_relationships` | `connection`, `database`, `table` (REQ) | `{ connection, table, relationships }` (outgoing and incoming foreign keys). |

#### Query and record tools (5 tools)

| Tool | Scope | Args | Behavior |
|---|---|---|---|
| `db_execute_query` | declared `db_read`; runtime capability depends on statement kind | `connection`, `sql` (REQ, ≤8000), `params` (≤100 scalars), `limit`, `offset` | Exactly one statement per call (multi-statement input is rejected; a trailing semicolon is tolerated). `SELECT`/`SHOW`/`DESCRIBE`/`EXPLAIN` (and `EXPLAIN` of a read) run immediately under `db_read` with row/byte caps and `LIMIT`/`OFFSET`. Write kinds require the matching capability (`INSERT`/`UPDATE`/`REPLACE` → `db_write`, `CREATE`/`ALTER` → `db_schema`, `DELETE`/`TRUNCATE` → `db_delete`, `DROP` → `db_drop`) and are confirmation-gated when `database.require_confirmation_for_destructive=true`: they return a frozen preview and execute only after `db_confirm_operation`; when the key is `false` they execute directly. `WITH ...` CTEs inherit the main statement's kind, `EXPLAIN` of DML is classified as that DML, and `SELECT ... INTO OUTFILE`/`DUMPFILE` is rejected. Destructive kinds (`DELETE`, `TRUNCATE`, `DROP`, `GRANT`, `CALL`, `SET`, `USE`, `LOCK`, transaction control and anything unrecognized) **always** return a confirmation preview instead of executing. |
| `db_get_records` | `db_read` | `connection`, `database`, `table` (REQ), `columns`, `where`, `order_by`, `limit`, `offset` | Parameterized `SELECT` of a table. |
| `db_count_records` | `db_read` | `connection`, `database`, `table` (REQ), `where` | `{ connection, table, count }`. |
| `db_search_records` | `db_read` | `connection`, `database`, `table` (REQ), `term` (REQ, 1–500), `columns`, `limit`, `offset` | `LIKE %term%` across the listed columns (or all columns when omitted), with `!`-escaped wildcards and an explicit `ESCAPE '!'` clause. |
| `db_explain_query` | `db_read` | `connection`, `sql` (REQ) | `EXPLAIN` (MySQL) / `EXPLAIN QUERY PLAN` (SQLite) of a `SELECT` (including `WITH ... SELECT`); non-SELECT input is rejected. |

#### Mutation tools (7 tools; destructive ones are confirmation-gated)

| Tool | Scope | Args | Behavior |
|---|---|---|---|
| `db_insert_record` | `db_write` | `connection`, `database`, `table` (REQ), `values` (REQ object) | Inserts one row; returns `inserted`, `last_insert_id`. |
| `db_update_record` | `db_write` | `connection`, `database`, `table` (REQ), `values` (REQ object), `where` (REQ non-empty) | Updates matching rows; returns `updated`. |
| `db_delete_record` | `db_delete` | `connection`, `database`, `table` (REQ), `where` (REQ non-empty) | **Prepares** a filtered `DELETE` and returns a confirmation preview; nothing is deleted until `db_confirm_operation`. |
| `db_create_table` | `db_schema` | `connection`, `database`, `table` (REQ), `columns` (REQ, 1–50 definitions), `if_not_exists`, `drop_if_exists` | Plain creation executes directly; `drop_if_exists=true` prepares a `DROP TABLE IF EXISTS` + `CREATE TABLE` and requires confirmation. |
| `db_alter_table` | `db_schema` | `connection`, `database`, `table` (REQ), `add_columns`, `drop_columns`, `rename_table` | Adds/renames execute directly; dropping columns is destructive and returns a confirmation preview. |
| `db_truncate_table` | `db_delete` | `connection`, `database`, `table` (REQ) | **Prepares** truncation (`TRUNCATE TABLE` on MySQL, `DELETE FROM` on SQLite); returns a confirmation preview. |
| `db_drop_table` | `db_drop` | `connection`, `database`, `table` (REQ), `if_exists` | **Prepares** `DROP TABLE`; the `drop` capability is off by default. |

Column definitions use `{"name", "type", "nullable"?, "default"?, "primary_key"?, "auto_increment"?, "unique"?}`; types are validated per driver before any DDL.

#### Confirmation workflow (2 tools, declared scope `db_read`)

Destructive operations never execute automatically. The preparation tool returns a frozen preview:

```json
{
  "confirmation_required": true,
  "operation_id": "<32 hex>",
  "challenge": "<48 hex>",
  "expires_at": "2026-01-01T12:05:00+00:00",
  "expires_in_seconds": 300,
  "preview": { "operation": "DELETE", "sql": "...", "affected_estimate": 3, "consequences": ["..."] },
  "instruction": "Present this preview to the user and ask for explicit approval..."
}
```

Present the preview to the user and call `db_confirm_operation` **only after explicit approval**:

| Tool | Args | Result |
|---|---|---|
| `db_confirm_operation` | `operation_id` (REQ, 32 hex), `challenge` (REQ, 32–96 chars) | `{ operation_id, executed: true, action, connection, table, affected, duration_ms }`. |
| `db_cancel_operation` | `operation_id` (REQ, 32 hex) | `{ operation_id, cancelled }` (`false` when no pending record exists). |

Confirmation invariants:

- The record is stored under `storage.cache_directory/dbconfirmations/<sha256(operation_id)>.json` and HMAC-SHA256-signed over `operation_id|challenge|operation` using `database.secret` (or a derived key when the secret is empty).
- Records expire after `database.confirmation_ttl_seconds` (default 300 s) and are bound to the token id that prepared them. A different token cannot confirm or cancel them.
- Every pending record is **single-use**: it is deleted on success, on cancellation, or on the first rejected attempt (wrong challenge, expired, tampered, foreign token). Replays fail with `Unknown or already executed confirmation operation`. Malformed or structurally corrupt records are rejected (and removed) instead of being executed; cancellation is owner-token-only and follows the same corrupt-record handling.
- The stored SQL and parameters are frozen; the operation cannot be modified after preparation. Before execution, every permission layer (module switch, token scope, global permission, connection grant, read-only overrides) is re-checked, so revoking access between prepare and confirm prevents execution.
- Lifecycle audit events: `db.confirmation.created`, `db.confirmation.executed`, `db.confirmation.rejected` (with `reason`: `unknown_operation`, `invalid_challenge`, `expired`, `tampered`, `foreign_operation`, `cancelled_by_user`). The raw challenge and SQL text are never logged.

#### Export tools (scope `db_export`, 3 tools)

| Tool | Args | Result |
|---|---|---|
| `db_export_table` | `connection`, `database`, `table` (REQ), `format` (`csv`/`sql`, default `csv`), `where`, `order_by`, `limit` | Streamed export in bounded chunks to `database.export_directory`; returns `file` (basename only, unique per export with a timestamp + random suffix), `rows`, `columns`, `size_bytes`, `duration_ms`. SQL exports include `BEGIN;`/`COMMIT;`. Exceeding `database.max_export_size` aborts and deletes the partial file. |
| `db_export_database` | `connection`, `database`, `format`, `max_tables` (1–50, default 50) | Exports every table (refuses when the database has more tables than `max_tables`); returns `tables`, `rows`, `files`. The total size is checked cumulatively against `database.max_export_size`; an overflow removes all files written in that run. |
| `db_get_export_status` | — | `{ exports: [{ file, size_bytes, modified }], total }`. |

### Server diagnostics tools (module `server_info`; scope `server_info`, 6 tools)

Read-only, native PHP only — no `phpinfo()`, no shell commands, no command execution for capability detection. Each tool additionally requires its fine-grained `permissions.server_info.*` switch to be `true`; a disabled switch returns a tool error naming the switch. Values PHP cannot observe are reported as `null` with a note rather than guessed.

| Tool | Permission switch | Result |
|---|---|---|
| `server_get_info` | `general` | OS family/name/release/architecture (with `detected`/`note`), PHP version/SAPI, timezone, server time (UTC ISO-8601), execution environment, basic extension availability. `hostname` is `null` with a note unless `permissions.server_info.hostname=true`. |
| `server_get_web_server_info` | `web_server_info` | `{ identification, software_reported, gateway_interface, server_protocol, sapi, execution_mode, confidence, note }`. Identification uses `SERVER_SOFTWARE` only (never client headers); unknown setups report `identification: "unknown"`, `confidence: "none"` with a note. |
| `server_get_php_info` | `php_info` | PHP version/version id/SAPI/int size/Zend version, sorted loaded extension list and count, PDO drivers, zend extensions, execution limits (`memory_limit`, `max_execution_time`, upload/post limits, `max_input_vars`), capability report, and `extension_status: { available, unavailable }`. |
| `server_get_php_config` | `php_config` (+ `php_ini_file_read` for the raw file) | Args: `directives` (optional list of ≤100 names; omit for the recommended set), `include_ini_file` (default `false`). Returns `php_config: { loaded_file, scanned_files, directives: { name: { value, runtime_modifiable, source_section } } }`. When `include_ini_file=true` **and** `permissions.server_info.php_ini_file_read=true`, also returns `ini_file: { file, line_count, redacted_lines, content }`; sensitive lines (`password`, `secret`, `token`, `api_key`, `auth`, `credential`, `private_key`, `ssl_cert`, …) are replaced with `key = [redacted]`. No agent-supplied path is ever accepted. |
| `server_check_capabilities` | `general` | `{ php_version, operating_system, web_server, capabilities, functions, limitations }`. Function map reports shell/process function availability as booleans via reflection only. |
| `server_get_database_info` | `database_info` | `{ module_enabled, databases: [{ name, status, ... }] }` for configured connections. When the database module is disabled, each entry is `status: "skipped"` with a note and no connection is attempted; when enabled, returns curated fields (`driver`, `engine`, `version`, `active_database`, `charset`, `collation`, `server_timezone`, `connection_status`) and sanitized errors — never credentials. |

### Argument validation and unknown arguments

Every tool schema declares `additionalProperties: false`. The `Input` helpers also reject unknown argument keys at runtime (tool-level `isError: true`), so clients never silently pass through fields the tool does not understand. Common argument errors:

- `path` / `archive` / `source` / `destination` that are empty or exceed 4096 characters → tool error.
- `content` exceeding `limits.max_write_bytes` after merging → tool error (`The ... is N bytes, exceeding limits.max_write_bytes (M).`).
- `read_file` / `read_file_lines` on files larger than `limits.max_read_bytes` → tool error directing you to `read_file_chunk`.
- `search` in `replace_in_file` not found → tool error `Search text was not found.`
- `expected_sha256` mismatch → tool error mentioning the hash mismatch (file left untouched).
- Unknown tool argument key → tool error `Unknown argument: <key>.`

### Tool visibility by effective scopes

Effective scopes = `token scopes ∩ permissions.*` (and the module registration switches). A tool is visible only when all of its required scopes are effective.

Filesystem scopes (with default permissions):

| Effective scopes | Visible tools |
|---|---|
| `read` | 14 (all read tools) |
| `read`, `write` | 25 (14 read + 11 write) |
| `read`, `write`, `delete` | 27 (+2 delete) |
| `read`, `write`, `archive` | 28 (14 + 11 + `zip_create`/`zip_add`/`zip_extract`) |
| `read`, `write`, `delete`, `archive` | 31 (all filesystem tools) |

`delete_archive` needs `delete` **and** `archive`, so it is only visible in the full four-scope case.

Module scopes are additive and independent of the filesystem scopes (cumulative counts, starting from zero database tools):

| Effective scopes | Additional visible tools |
|---|---|
| `db_read` | 20 (13 discovery + 5 query/record + `db_confirm_operation`, `db_cancel_operation`) |
| `+ db_write` | 22 (`db_insert_record`, `db_update_record`) |
| `+ db_delete` | 24 (`db_delete_record`, `db_truncate_table`) |
| `+ db_schema` | 26 (`db_create_table`, `db_alter_table`) |
| `+ db_export` | 29 (`db_export_table`, `db_export_database`, `db_get_export_status`) |
| `+ db_drop` | 30 (`db_drop_table`) |
| `server_info` | 6 diagnostics tools (registered by default; `modules.server_info=false` removes them) |

With all filesystem scopes, all six `db_*` scopes, and `server_info` effective, `tools/list` returns **67 tools** (31 + 30 + 6). `db_execute_query` is declared with only `db_read`; write/destructive statements it receives are additionally checked for the matching capability at execution time and require confirmation.

---

**P3A - PHP AI Assistant MCP** · Developed by [Azaran-code.ir](https://azaran-code.ir) · [GitHub repository](https://github.com/saeedvir/P3A-MCP)
