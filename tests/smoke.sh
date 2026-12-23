#!/usr/bin/env bash
# End-to-end smoke test for P3A - Node AI Assistant MCP.
# Starts the real HTTP server, generates a token, and exercises both protocol
# eras, filesystem tools, database tools, the confirmation workflow, health and
# the config UI. Prints one PASS/FAIL line per check.
set -u
cd "$(dirname "$0")/.."

BASE=http://127.0.0.1:8931
DIR=/tmp/p3a-smoke
PASS=0; FAIL=0

check() { # name, condition(0/1)
  if [ "$2" = "0" ]; then PASS=$((PASS+1)); echo "  ok  $1"; else FAIL=$((FAIL+1)); echo "FAIL  $1"; fi
}

rm -rf "$DIR" && mkdir -p "$DIR/workspace" "$DIR/storage/cache" "$DIR/storage/logs" "$DIR/storage/exports"

# 1. Generate a token via the CLI (exercises token:generate)
TOKEN_JSON=$(node bin/assistant.js token:generate --id=smoke-agent --scopes=read,write,db_read,db_write,db_delete,db_schema,db_export,server_info --json)
TOKEN=$(echo "$TOKEN_JSON" | node -e "let d='';process.stdin.on('data',c=>d+=c).on('end',()=>console.log(JSON.parse(d).token))")
HASH=$(echo "$TOKEN_JSON" | node -e "let d='';process.stdin.on('data',c=>d+=c).on('end',()=>console.log(JSON.parse(d).config_entry.token_sha256))")

# 2. Write a local development config (HTTPS off)
WORKSPACE="$DIR/workspace"
node -e "
const fs = require('fs');
const cfg = {
  app: { name: 'P3A Smoke MCP', version: '1.0.0', timezone: 'UTC' },
  auth: { tokens: [{ id: 'smoke-agent', token_sha256: process.argv[1], scopes: ['read','write','db_read','db_write','db_delete','db_schema','db_export','server_info'] }] },
  modules: { database: true, server_info: true },
  permissions: { database: { enabled: true, drop: false, export: true } },
  workspace: { root: process.argv[2] },
  storage: { cache_directory: '$DIR/storage/cache' },
  logging: { enabled: true, level: 'info', directory: '$DIR/storage/logs' },
  security: { require_https: false },
  database: { enabled: true, default_connection: 'smoke', secret: 'smoke-secret-0123456789', export_directory: '$DIR/storage/exports',
    connections: { smoke: { driver: 'sqlite', database: '$DIR/smoke.db' } } },
};
fs.writeFileSync('$DIR/.assistant-config', JSON.stringify(cfg));
" "$HASH" "$WORKSPACE"

# 3. doctor passes
node bin/assistant.js doctor --config="$DIR/.assistant-config" > /tmp/p3a-doctor.txt 2>&1
check "doctor exits 0" $?
grep -q "doctor: PASSED" /tmp/p3a-doctor.txt
check "doctor prints PASSED" $?

# 4. Start the server
ASSISTANT_CONFIG_PATH="$DIR/.assistant-config" node bin/assistant.js serve --port=8931 --host=127.0.0.1 > "$DIR/server.log" 2>&1 &
SERVER_PID=$!
trap 'kill $SERVER_PID 2>/dev/null' EXIT
for i in $(seq 1 30); do curl -s -o /dev/null "$BASE/health" && break; sleep 0.2; done

# 5. Health + root
curl -s "$BASE/health" | grep -q '"status":"ok"'; check "GET /health ok" $?
curl -s "$BASE/" | grep -q 'mcp-streamable-http'; check "GET / service metadata" $?
curl -s -o /dev/null -w '%{http_code}' "$BASE/nope" | grep -q 404; check "GET /nope -> 404" $?

# 6. Config UI login page (default admin/admin warning)
curl -s "$BASE/config-mcp" | grep -q 'Administrator sign-in'; check "GET /config-mcp renders sign-in" $?

# 7. Modern era: server/discover
DISCOVER=$(curl -s -X POST "$BASE/mcp" -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
  -H 'MCP-Protocol-Version: 2026-07-28' -H 'Mcp-Method: server/discover' \
  -d '{"jsonrpc":"2.0","id":1,"method":"server/discover","params":{"_meta":{"io.modelcontextprotocol/protocolVersion":"2026-07-28","io.modelcontextprotocol/clientCapabilities":{},"io.modelcontextprotocol/clientInfo":{"name":"curl","version":"1.0"}}}}')
echo "$DISCOVER" | grep -q '"resultType":"complete"'; check "modern server/discover" $?
echo "$DISCOVER" | grep -q '2026-07-28'; check "discover lists supported versions" $?

# 8. tools/list: visible tool count for granted scopes
TOOLS=$(curl -s -X POST "$BASE/mcp" -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
  -H 'MCP-Protocol-Version: 2026-07-28' -H 'Mcp-Method: tools/list' \
  -d '{"jsonrpc":"2.0","id":2,"method":"tools/list","params":{"_meta":{"io.modelcontextprotocol/protocolVersion":"2026-07-28","io.modelcontextprotocol/clientCapabilities":{}}}}')
COUNT=$(echo "$TOOLS" | node -e "let d='';process.stdin.on('data',c=>d+=c).on('end',()=>console.log(JSON.parse(d).result.tools.length))")
[ "$COUNT" = "60" ]; check "tools/list returns 60 visible tools (25 fs + 29 db + 6 server)" $?

# 9. tools/call: create_file then read_file (with Mcp-Name)
CALL() {
  curl -s -X POST "$BASE/mcp" -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
    -H 'MCP-Protocol-Version: 2026-07-28' -H "Mcp-Method: tools/call" -H "Mcp-Name: $1" \
    -d "{\"jsonrpc\":\"2.0\",\"id\":9,\"method\":\"tools/call\",\"params\":{\"name\":\"$1\",\"arguments\":$2,\"_meta\":{\"io.modelcontextprotocol/protocolVersion\":\"2026-07-28\",\"io.modelcontextprotocol/clientCapabilities\":{}}}}"
}
CALL create_file '{"path":"docs/hello.txt","content":"hello from the smoke test\n"}' | grep -q '"created":true'; check "tools/call create_file" $?
READ=$(CALL read_file '{"path":"docs/hello.txt"}')
echo "$READ" | grep -q 'hello from the smoke test'; check "tools/call read_file round-trip" $?

# 10. traversal is refused
CALL read_file '{"path":"../../etc/passwd"}' | grep -q 'isError":true'; check "traversal refused as tool error" $?

# 11. Legacy era: initialize + session
SESSION_JSON=$(curl -s -D /tmp/p3a-headers -X POST "$BASE/mcp" -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
  -d '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-11-25","capabilities":{},"clientInfo":{"name":"legacy","version":"1.0"}}}')
SID=$(grep -i '^mcp-session-id:' /tmp/p3a-headers | tr -d '\r' | awk '{print $2}')
[ ${#SID} = 48 ]; check "legacy initialize returns 48-hex session id" $?
echo "$SESSION_JSON" | grep -q '"protocolVersion":"2025-11-25"'; check "legacy negotiated version" $?
curl -s -X POST "$BASE/mcp" -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
  -H "Mcp-Session-Id: $SID" -d '{"jsonrpc":"2.0","id":2,"method":"ping","params":{}}' | grep -q '"result":{}'; check "legacy ping on session" $?
CODE=$(curl -s -o /dev/null -w '%{http_code}' -X POST "$BASE/mcp" -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' -d '{"jsonrpc":"2.0","id":3,"method":"ping","params":{}}')
[ "$CODE" = "400" ]; check "legacy without session -> 400/1006" $?
CODE=$(curl -s -o /dev/null -w '%{http_code}' -X DELETE "$BASE/mcp" -H "Authorization: Bearer $TOKEN" -H "Mcp-Session-Id: $SID")
[ "$CODE" = "204" ]; check "DELETE /mcp terminates session (204)" $?

# 12. Database: execute_query seeds (write-class SQL auto-confirmed manually below)
DBCALL() {
  curl -s -X POST "$BASE/mcp" -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
    -H 'MCP-Protocol-Version: 2026-07-28' -H "Mcp-Method: tools/call" -H "Mcp-Name: $1" \
    -d "{\"jsonrpc\":\"2.0\",\"id\":9,\"method\":\"tools/call\",\"params\":{\"name\":\"$1\",\"arguments\":$2,\"_meta\":{\"io.modelcontextprotocol/protocolVersion\":\"2026-07-28\",\"io.modelcontextprotocol/clientCapabilities\":{}}}}"
}
PREVIEW=$(DBCALL db_execute_query '{"sql":"CREATE TABLE notes (id INTEGER PRIMARY KEY, body TEXT)"}')
echo "$PREVIEW" | grep -q '"confirmation_required":true'; check "write-class SQL returns confirmation preview" $?
OPID=$(echo "$PREVIEW" | node -e "let d='';process.stdin.on('data',c=>d+=c).on('end',()=>console.log(JSON.parse(d).result.structuredContent.operation_id))")
CHAL=$(echo "$PREVIEW" | node -e "let d='';process.stdin.on('data',c=>d+=c).on('end',()=>console.log(JSON.parse(d).result.structuredContent.challenge))")
DBCALL db_confirm_operation "{\"operation_id\":\"$OPID\",\"challenge\":\"$CHAL\"}" | grep -q '"executed":true'; check "db_confirm_operation executes CREATE" $?
DBCALL db_insert_record '{"table":"notes","values":{"body":"first note"}}' | grep -q '"inserted":1'; check "db_insert_record" $?
DBCALL db_count_records '{"table":"notes"}' | grep -q '"count":1'; check "db_count_records" $?

# 13. Destructive delete is always two-phase
PREVIEW2=$(DBCALL db_delete_record '{"table":"notes","where":{"id":1}}')
echo "$PREVIEW2" | grep -q '"confirmation_required":true'; check "db_delete_record returns preview" $?
OPID2=$(echo "$PREVIEW2" | node -e "let d='';process.stdin.on('data',c=>d+=c).on('end',()=>console.log(JSON.parse(d).result.structuredContent.operation_id))")
CHAL2=$(echo "$PREVIEW2" | node -e "let d='';process.stdin.on('data',c=>d+=c).on('end',()=>console.log(JSON.parse(d).result.structuredContent.challenge))")
DBCALL db_cancel_operation "{\"operation_id\":\"$OPID2\"}" | grep -q '"cancelled":true'; check "db_cancel_operation cancels" $?
DBCALL db_count_records '{"table":"notes"}' | grep -q '"count":1'; check "cancelled delete did not run" $?

# 14. Server diagnostics
DBCALL server_get_info '{}' | grep -q '"node_version"'; check "server_get_info" $?

# 15. Auth failure
CODE=$(curl -s -o /dev/null -w '%{http_code}' -X POST "$BASE/mcp" -H 'Content-Type: application/json' -H 'Authorization: Bearer mcp_wrong_wrong_wrong' -d '{}')
[ "$CODE" = "401" ]; check "invalid token -> 401" $?

# 16. Audit log redaction
grep -q '"auth.failure"' "$DIR/storage/logs/audit.log"; check "audit.log records auth.failure" $?
if grep -q "$TOKEN" "$DIR/storage/logs/audit.log" 2>/dev/null; then check "logs never contain the token" 1; else check "logs never contain the token" 0; fi

kill $SERVER_PID 2>/dev/null
echo ""
echo "smoke test: $PASS passed, $FAIL failed"
[ $FAIL = 0 ]
