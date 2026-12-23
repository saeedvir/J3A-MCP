<?php

declare(strict_types=1);

/**
 * Send a raw JSON body with an explicit application/json content type.
 *
 * @param array<string, string|null> $headers
 */
function mcp_raw(TestEnvironment $env, string $body, array $headers = [], ?string $token = null): \Assistant\Core\Http\HttpResponse
{
    $clean = [];
    foreach ($headers as $name => $value) {
        if ($value !== null) {
            $clean[$name] = $value;
        }
    }
    if (!isset(array_change_key_case($clean, CASE_LOWER)['content-type'])) {
        $clean['Content-Type'] = 'application/json';
    }
    return $env->call('POST', '/mcp', [
        'token' => $token ?? $env->token,
        'headers' => $clean,
        'body' => $body,
    ]);
}

return [
    'rejects_missing_malformed_and_wrong_credentials_with_401_json_errors' => static function (): void {
        $env = TestEnvironment::create();
        $client = new TestMcp($env, 'this-token-is-not-configured-anywhere');

        $cases = [
            'no header' => ['token' => false, 'headers' => []],
            'wrong token' => ['token' => $client->token, 'headers' => []],
            'short token' => ['token' => false, 'headers' => ['Authorization' => 'Bearer abc']],
            'wrong scheme' => ['token' => false, 'headers' => ['Authorization' => 'Basic ' . base64_encode('user:pass')]],
            'empty bearer' => ['token' => false, 'headers' => ['Authorization' => 'Bearer ']],
            'two tokens' => ['token' => false, 'headers' => ['Authorization' => 'Bearer token-one token-two']],
            'token with newline' => ['token' => false, 'headers' => ['Authorization' => "Bearer abcdefghijklmnopqrstu\nX-Evil: 1"]],
        ];
        foreach ($cases as $label => $case) {
            $response = $env->call('POST', '/mcp', [
                'token' => $case['token'],
                'headers' => $case['headers'] + [
                    'Content-Type' => 'application/json',
                    'mcp-protocol-version' => '2026-07-28',
                    'mcp-method' => 'server/discover',
                ],
                'body' => TestMcp::modernBody('server/discover'),
            ]);
            $payload = Assert::jsonError(401, $response, 1001, $label);
            Assert::same('2.0', $payload['jsonrpc'] ?? null);
            Assert::false(array_key_exists('result', $payload), 'Transport-level errors never carry a result');
            Assert::true(str_contains((string) ($payload['error']['message'] ?? ''), 'Authentication') || str_contains((string) ($payload['error']['message'] ?? ''), 'bearer') || str_contains((string) ($payload['error']['message'] ?? ''), 'Authorization'), $label . ' message');
            Assert::same('Bearer realm="mcp", error="invalid_token"', $response->header('www-authenticate'), $label);
            Assert::same('application/json; charset=utf-8', $response->header('content-type'));
        }

        // Authorization still wins over other validation errors (no information leak).
        $noAuthBadContent = $env->call('POST', '/mcp', [
            'token' => false,
            'headers' => ['Content-Type' => 'text/plain'],
            'body' => 'garbage',
        ]);
        Assert::jsonError(401, $noAuthBadContent, 1001);

        // The valid token is accepted.
        $ok = (new TestMcp($env, $env->token))->modern('server/discover');
        Assert::same(200, $ok->status);

        // Failures are audited without ever writing the presented token.
        $audit = $env->readLog('audit.log');
        Assert::contains('auth.failure', $audit);
        foreach (['missing_authorization', 'malformed_authorization', 'invalid_token_length', 'invalid_token'] as $reason) {
            Assert::contains($reason, $audit);
        }
        Assert::notContains($client->token, $audit);
        Assert::notContains($client->token, $env->readLog('app.log'));
        Assert::notContains($env->token, $audit);
        Assert::notContains($env->token, $env->readLog('app.log'));
    },

    'modern_discover_ping_and_result_envelope' => static function (): void {
        $env = TestEnvironment::create();
        $mcp = new TestMcp($env, $env->token);

        $discover = $mcp->modern('server/discover', [], 7);
        Assert::same(200, $discover->status);
        Assert::matches('/^application\/json/', (string) $discover->header('content-type'));
        Assert::same('no-store', $discover->header('cache-control'));
        Assert::same('nosniff', $discover->header('x-content-type-options'));
        Assert::matches('/^[a-f0-9]{16}$/', (string) $discover->header('x-request-id'));
        $json = test_json($discover, 'server/discover');
        Assert::same('2.0', $json['jsonrpc']);
        Assert::same(7, $json['id']);
        $result = $json['result'];
        Assert::same('complete', $result['resultType']);
        Assert::same(['2026-07-28', '2025-11-25', '2025-06-18', '2025-03-26'], $result['supportedVersions']);
        Assert::same([], $result['capabilities']['tools'], 'tools capability is an empty object');
        Assert::contains('"tools":{}', $discover->body);
        Assert::same('Test Assistant', $result['_meta']['io.modelcontextprotocol/serverInfo']['name']);
        Assert::same('9.9.9', $result['_meta']['io.modelcontextprotocol/serverInfo']['version']);
        Assert::same('Test MCP server instructions.', $result['instructions']);
        Assert::same(600000, $result['ttlMs']);
        Assert::same('public', $result['cacheScope']);

        // String ids are echoed unchanged; discover needs no params at all.
        $stringId = $mcp->modernOk('server/discover', [], 'req-abc');
        Assert::same('complete', $stringId['resultType']);
        $rawDiscover = $mcp->rawPost(
            ['jsonrpc' => '2.0', 'id' => 9, 'method' => 'server/discover', 'params' => ['_meta' => [
                'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
                'io.modelcontextprotocol/clientCapabilities' => new stdClass(),
            ]]],
            ['MCP-Protocol-Version' => '2026-07-28', 'Mcp-Method' => 'server/discover']
        );
        Assert::same(200, $rawDiscover->status, 'clientInfo is optional');
        Assert::same(9, test_json($rawDiscover)['id']);

        // ping returns a complete modern envelope with serverInfo metadata.
        $ping = $mcp->modernOk('ping', [], 3);
        Assert::same('complete', $ping['resultType']);
        Assert::same('Test Assistant', $ping['_meta']['io.modelcontextprotocol/serverInfo']['name']);

        // Every modern result carries resultType complete, including tools/list and tools/call.
        $list = $mcp->modernOk('tools/list');
        Assert::same('complete', $list['resultType']);
        Assert::same('Test Assistant', $list['_meta']['io.modelcontextprotocol/serverInfo']['name']);
        // tools/list is a cacheable list result: private because it depends on token scopes.
        Assert::same(60000, $list['ttlMs']);
        Assert::same('private', $list['cacheScope']);
        $call = $mcp->modernOk('tools/call', ['name' => 'create_file', 'arguments' => ['path' => 'hello.txt', 'content' => 'hi']]);
        Assert::same('complete', $call['resultType']);
        Assert::false($call['isError']);
    },

    'modern_enforces_protocol_header_body_agreement' => static function (): void {
        $env = TestEnvironment::create();
        $mcp = new TestMcp($env, $env->token);

        // Unknown method → HTTP 404 with JSON-RPC -32601.
        $unknown = $mcp->modern('prompts/list', [], 11);
        $payload = Assert::jsonError(404, $unknown, -32601, 'unknown method');
        Assert::same(11, $payload['id']);
        Assert::true(str_contains((string) $payload['error']['message'], 'prompts/list'));
        Assert::matches('/^[a-f0-9]{16}$/', (string) $unknown->header('x-request-id'));

        // Missing MCP-Protocol-Version header.
        $noVersionHeader = $mcp->modern('server/discover', [], 1, ['mcp-protocol-version' => null]);
        Assert::jsonError(400, $noVersionHeader, -32020, 'missing protocol header');

        // Header value not supported → -32022 with supported/requested data.
        $unsupported = $mcp->modern('server/discover', [], 1, ['mcp-protocol-version' => '2099-01-01'], '2099-01-01');
        $payload = Assert::jsonError(400, $unsupported, -32022, 'unsupported version');
        Assert::same('2099-01-01', $payload['error']['data']['requested']);
        Assert::same(['2026-07-28', '2025-11-25', '2025-06-18', '2025-03-26'], $payload['error']['data']['supported']);
        Assert::contains('Unsupported protocol version', (string) $payload['error']['message']);

        // Header and body disagree.
        $mismatch = mcp_raw($env, json_encode(TestMcp::modernBody('tools/list', [], 1, '2025-11-25'), JSON_THROW_ON_ERROR), [
            'MCP-Protocol-Version' => '2026-07-28',
            'Mcp-Method' => 'tools/list',
        ]);
        Assert::jsonError(400, $mismatch, -32020, 'header/body version mismatch');

        // Body is missing protocolVersion.
        $body = TestMcp::modernBody('ping', [], 1);
        unset($body['params']['_meta']['io.modelcontextprotocol/protocolVersion']);
        $missingBodyVersion = mcp_raw($env, json_encode($body, JSON_THROW_ON_ERROR), [
            'MCP-Protocol-Version' => '2026-07-28',
            'Mcp-Method' => 'ping',
        ]);
        Assert::jsonError(400, $missingBodyVersion, -32020, 'missing body version');

        // Missing clientCapabilities → Invalid params.
        $body = TestMcp::modernBody('ping', [], 1);
        unset($body['params']['_meta']['io.modelcontextprotocol/clientCapabilities']);
        $noCaps = mcp_raw($env, json_encode($body, JSON_THROW_ON_ERROR), [
            'MCP-Protocol-Version' => '2026-07-28',
            'Mcp-Method' => 'ping',
        ]);
        Assert::jsonError(400, $noCaps, -32602, 'missing clientCapabilities');
        Assert::contains('clientCapabilities', (string) test_json($noCaps)['error']['message']);

        // Missing / wrong Mcp-Method header.
        $noMethodHeader = $mcp->modern('ping', [], 1, ['mcp-method' => null]);
        Assert::jsonError(400, $noMethodHeader, -32020, 'missing Mcp-Method');
        $wrongMethodHeader = $mcp->modern('ping', [], 1, ['mcp-method' => 'tools/list']);
        $payload = Assert::jsonError(400, $wrongMethodHeader, -32020, 'mismatched Mcp-Method');
        Assert::contains('does not match', (string) $payload['error']['message']);

        // tools/call requires Mcp-Name and it must match the body "name".
        $noName = $mcp->modern('tools/call', ['name' => 'read_file', 'arguments' => ['path' => 'x.txt']], 1, ['mcp-name' => null]);
        Assert::jsonError(400, $noName, -32020, 'missing Mcp-Name');
        $wrongName = $mcp->modern('tools/call', ['name' => 'read_file', 'arguments' => ['path' => 'x.txt']], 1, ['mcp-name' => 'write_file']);
        $payload = Assert::jsonError(400, $wrongName, -32020, 'mismatched Mcp-Name');
        Assert::contains('Mcp-Name', (string) $payload['error']['message']);
        $malformedBase64 = $mcp->modern('tools/call', ['name' => 'read_file', 'arguments' => ['path' => 'x.txt']], 1, ['mcp-name' => '=?base64?***not-base64***?=']);
        Assert::jsonError(400, $malformedBase64, -32020, 'malformed base64 sentinel');
        $controlChars = $mcp->modern('tools/call', ['name' => 'read_file', 'arguments' => ['path' => 'x.txt']], 1, ['mcp-name' => "read_file\x07"]);
        Assert::jsonError(400, $controlChars, -32020, 'control character in Mcp-Name');

        // The Mcp-Name header accepts the base64 sentinel for values that need encoding.
        $env->put('x.txt', 'hello');
        $sentinel = '=?base64?' . base64_encode('read_file') . '?=';
        $encodedName = $mcp->modern('tools/call', ['name' => 'read_file', 'arguments' => ['path' => 'x.txt']], 5, ['mcp-name' => $sentinel]);
        Assert::same(200, $encodedName->status);
        $payload = test_json($encodedName, 'sentinel-header tools/call');
        Assert::false($payload['result']['isError']);
        Assert::same('hello', $payload['result']['structuredContent']['content']);

        // A non-ASCII tool name can only pass header matching through the sentinel and is then an unknown tool.
        $unicodeName = 'café_tool';
        $unicodeResponse = $mcp->modern(
            'tools/call',
            ['name' => $unicodeName, 'arguments' => new stdClass()],
            6,
            ['mcp-name' => '=?base64?' . base64_encode($unicodeName) . '?=']
        );
        Assert::jsonError(200, $unicodeResponse, -32602, 'unicode tool name reaches registry');
        Assert::contains('Unknown tool', (string) test_json($unicodeResponse)['error']['message']);

        // Legacy methods called under modern headers are unknown in the modern era.
        $legacyUnderModern = $mcp->modern('initialize', [], 8);
        Assert::jsonError(404, $legacyUnderModern, -32601, 'initialize is not a modern method');
        $resourcesUnderModern = $mcp->modern('resources/read', [], 8, ['mcp-name' => 'x']);
        Assert::jsonError(404, $resourcesUnderModern, -32601, 'resources/read is not supported');
        $promptsUnderModern = $mcp->modern('prompts/get', [], 8, ['mcp-name' => 'x']);
        Assert::jsonError(404, $promptsUnderModern, -32601, 'prompts/get is not supported');
    },

    'modern_notifications_are_acknowledged_without_a_body' => static function (): void {
        $env = TestEnvironment::create();
        $mcp = new TestMcp($env, $env->token);

        $notification = $mcp->modern('notifications/initialized', [], null);
        Assert::same(202, $notification->status);
        Assert::same('', $notification->body);
        Assert::same('no-store', $notification->header('cache-control'));
        Assert::matches('/^[a-f0-9]{16}$/', (string) $notification->header('x-request-id'));

        // Even an unknown notification method is simply acknowledged (no side effects, no result).
        $other = $mcp->modern('notifications/cancelled', ['requestId' => 4], null);
        Assert::same(202, $other->status);
        Assert::same('', $other->body);

        // Notifications still enforce header agreement first.
        $bad = $mcp->modern('notifications/initialized', [], null, ['mcp-method' => 'ping']);
        Assert::jsonError(400, $bad, -32020);
        Assert::false(file_exists($env->ws('mcp-probe.txt')));
    },

    'modern_tools_list_is_complete_sorted_and_scope_filtered' => static function (): void {
        $env = TestEnvironment::create();
        $mcp = new TestMcp($env, $env->token);
        $tools = $mcp->toolsList();
        Assert::same(31, count($tools));
        $names = array_column($tools, 'name');
        $sorted = $names;
        sort($sorted);
        Assert::same($sorted, $names, 'Tool order is deterministic and sorted by name');
        Assert::same(31, count(array_unique($names)), 'Tool names are unique');
        foreach ($tools as $tool) {
            Assert::matches('/^[a-z][a-z0-9_]{1,63}$/', $tool['name']);
            Assert::true(is_string($tool['description']) && strlen($tool['description']) > 20, $tool['name'] . ' has a description');
            Assert::same('object', $tool['inputSchema']['type'] ?? null, $tool['name'] . ' input schema');
            Assert::same(false, $tool['inputSchema']['additionalProperties'] ?? null, $tool['name'] . ' rejects unknown arguments');
            Assert::true(is_array($tool['annotations'] ?? null), $tool['name'] . ' annotations');
        }
        Assert::true(in_array('read_file', $names, true));
        Assert::true(in_array('delete_archive', $names, true));

        // Cursor pagination is not used: an explicit cursor is rejected.
        $withCursor = $mcp->modern('tools/list', ['cursor' => 'abc'], 1);
        $payload = Assert::jsonError(200, $withCursor, -32602, 'cursor rejection');
        Assert::contains('cursor', (string) $payload['error']['message']);

        // Scope filtering: a read-only token sees only the 14 read tools.
        $readerToken = 'reader-token-0123456789abcdef';
        $restricted = TestEnvironment::create(['auth' => ['tokens' => [[
            'id' => 'reader',
            'token_sha256' => hash('sha256', $readerToken),
            'scopes' => ['read'],
        ]]]]);
        $reader = new TestMcp($restricted, $readerToken);
        $readerNames = array_column($reader->toolsList(), 'name');
        $expectedReader = [
            'find_empty_directories', 'find_files', 'get_directory_stats', 'get_directory_tree', 'get_file_info',
            'list_directory', 'list_directory_recursive', 'read_file', 'read_file_chunk', 'read_file_lines',
            'search_regex', 'search_text', 'zip_inspect', 'zip_list',
        ];
        Assert::same($expectedReader, $readerNames);
        // tools/call on a hidden tool is indistinguishable from an unknown tool.
        $hidden = $reader->modern('tools/call', ['name' => 'write_file', 'arguments' => ['path' => 'a.txt', 'content' => 'x']]);
        $payload = Assert::jsonError(200, $hidden, -32602, 'unauthorized tool call');
        Assert::contains('Unknown tool', (string) $payload['error']['message']);
        Assert::false(file_exists($restricted->ws('a.txt')));

        // Global permissions intersect with token scopes: disabling delete/archive hides those tools.
        $limited = TestEnvironment::create(['permissions' => ['delete' => false, 'archive' => false]]);
        $limitedNames = array_column((new TestMcp($limited, $limited->token))->toolsList(), 'name');
        Assert::same(25, count($limitedNames));
        foreach (['delete_file', 'delete_directory', 'delete_archive', 'zip_create', 'zip_add', 'zip_extract'] as $hiddenName) {
            Assert::false(in_array($hiddenName, $limitedNames, true), $hiddenName . ' must be hidden when its permission is disabled');
        }
        Assert::true(in_array('set_permissions', $limitedNames, true));
    },

    'modern_tools_call_returns_structured_results_and_tool_errors' => static function (): void {
        $env = TestEnvironment::create();
        $mcp = new TestMcp($env, $env->token);

        // Successful write through the helper.
        $data = $env->tool('write_file', ['path' => 'notes/todo.txt', 'content' => "first\nsecond\n"]);
        Assert::same('notes/todo.txt', $data['path']);
        Assert::same("first\nsecond\n", $env->get('notes/todo.txt'));

        // Raw call shape.
        $raw = $mcp->modern('tools/call', ['name' => 'read_file', 'arguments' => ['path' => 'notes/todo.txt']], 'call-1');
        $payload = test_json($raw, 'read_file');
        Assert::same('call-1', $payload['id']);
        $result = $payload['result'];
        Assert::same('complete', $result['resultType']);
        Assert::false($result['isError']);
        Assert::same('text', $result['content'][0]['type']);
        Assert::same($result['structuredContent'], json_decode($result['content'][0]['text'], true, 64, JSON_THROW_ON_ERROR));
        Assert::same("first\nsecond\n", $result['structuredContent']['content']);
        Assert::same(2, $result['structuredContent']['lines'] ?? $result['structuredContent']['total_lines']);
        Assert::same('Test Assistant', $result['_meta']['io.modelcontextprotocol/serverInfo']['name']);

        // Domain errors are tool execution errors: HTTP 200, result.isError = true, no structuredContent.
        $missing = $mcp->modern('tools/call', ['name' => 'read_file', 'arguments' => ['path' => 'missing.txt']], 2);
        Assert::same(200, $missing->status);
        $payload = test_json($missing, 'missing file');
        Assert::true($payload['result']['isError']);
        Assert::same('complete', $payload['result']['resultType']);
        Assert::true(isset($payload['result']['_meta']));
        Assert::contains('Path not found', $payload['result']['content'][0]['text']);
        Assert::false(array_key_exists('structuredContent', $payload['result']));
        Assert::false(isset($payload['error']));

        // Argument validation failures are also tool execution errors.
        $badArgs = $mcp->modern('tools/call', ['name' => 'read_file', 'arguments' => ['path' => 'notes/todo.txt', 'unknown' => true]], 3);
        $payload = test_json($badArgs, 'unknown argument');
        Assert::true($payload['result']['isError']);
        Assert::contains('Unknown argument', $payload['result']['content'][0]['text']);

        $wrongType = $mcp->modern('tools/call', ['name' => 'read_file', 'arguments' => ['path' => 123]], 4);
        $payload = test_json($wrongType, 'wrong argument type');
        Assert::true($payload['result']['isError']);
        Assert::contains('path', $payload['result']['content'][0]['text']);

        $missingRequired = $mcp->modern('tools/call', ['name' => 'read_file', 'arguments' => []], 5);
        $payload = test_json($missingRequired, 'missing required argument');
        Assert::true($payload['result']['isError']);
        Assert::contains('path', $payload['result']['content'][0]['text']);

        // Security violations surface as tool execution errors too.
        $traversal = $mcp->modern('tools/call', ['name' => 'read_file', 'arguments' => ['path' => '../../etc/passwd']], 6);
        $payload = test_json($traversal, 'traversal');
        Assert::true($payload['result']['isError']);
        Assert::contains('not allowed', $payload['result']['content'][0]['text']);

        // Unknown tool and malformed params are JSON-RPC errors.
        $unknownTool = $mcp->modern('tools/call', ['name' => 'no_such_tool', 'arguments' => new stdClass()], 7);
        $payload = Assert::jsonError(200, $unknownTool, -32602, 'unknown tool');
        Assert::contains('Unknown tool: no_such_tool', (string) $payload['error']['message']);

        $noNameHeaderOk = $mcp->modern('tools/call', ['arguments' => new stdClass()], 8, ['mcp-name' => 'read_file']);
        $payload = Assert::jsonError(200, $noNameHeaderOk, -32602, 'tools/call without name');
        Assert::contains('non-empty string "name"', (string) $payload['error']['message']);

        $listArgs = $mcp->modern('tools/call', ['name' => 'read_file', 'arguments' => ['a', 'b']], 9);
        $payload = Assert::jsonError(200, $listArgs, -32602, 'arguments must be an object');
        Assert::contains('must be an object', (string) $payload['error']['message']);

        $env->put('secret-note.txt', 'ORIGINAL');
        $env->tool('write_file', ['path' => 'secret-note.txt', 'content' => 'TOP_SECRET_FILE_CONTENT_98765']);
        $env->tool('read_file', ['path' => 'secret-note.txt']);

        // Audit entries record summarized arguments; file contents and tokens never reach the logs.
        $audit = $env->readLog('audit.log');
        $app = $env->readLog('app.log');
        Assert::contains('"tool":"write_file"', $audit);
        Assert::contains('"content":"[redacted 29 bytes]"', $audit);
        Assert::contains('"ok":false', $audit);
        Assert::notContains('TOP_SECRET_FILE_CONTENT_98765', $audit);
        Assert::notContains('TOP_SECRET_FILE_CONTENT_98765', $app);
        Assert::notContains($env->token, $audit);
        Assert::notContains($env->token, $app);
        Assert::contains('file.mutation', $audit);
        Assert::contains('mcp.request', $app);

        // Every audit line is valid JSON.
        foreach (explode("\n", trim($audit)) as $line) {
            if ($line === '') {
                continue;
            }
            Assert::true(is_array(json_decode($line, true)), 'audit.log lines are JSON objects');
        }
    },

    'legacy_initialize_sessions_tool_calls_and_termination' => static function (): void {
        $tokenA = 'legacy-token-alpha-0123456789';
        $tokenB = 'legacy-token-bravo-0123456789';
        $env = TestEnvironment::create(['auth' => ['tokens' => [
            ['id' => 'alpha', 'token_sha256' => hash('sha256', $tokenA), 'scopes' => ['read', 'write', 'delete', 'archive']],
            ['id' => 'beta', 'token_sha256' => hash('sha256', $tokenB), 'scopes' => ['read', 'write', 'delete', 'archive']],
        ]]]);
        $env->put('hello.txt', "legacy content\n");
        $mcp = new TestMcp($env, $tokenA);

        // initialize handshake.
        $init = $mcp->initialize('2025-11-25');
        Assert::same(200, $init->status);
        $sessionId = $init->header('mcp-session-id');
        Assert::matches('/^[a-f0-9]{48}$/', (string) $sessionId);
        $payload = test_json($init, 'initialize');
        Assert::same(1, $payload['id']);
        $result = $payload['result'];
        Assert::same('2025-11-25', $result['protocolVersion']);
        Assert::same([], $result['capabilities']['tools']);
        Assert::same('Test Assistant', $result['serverInfo']['name']);
        Assert::same('Test MCP server instructions.', $result['instructions']);
        Assert::false(array_key_exists('resultType', $result), 'Legacy responses do not carry resultType');

        // Unsupported requested version negotiates the newest legacy version.
        $fallback = $mcp->initialize('1999-01-01');
        Assert::same(200, $fallback->status);
        Assert::same('2025-11-25', test_json($fallback)['result']['protocolVersion']);
        Assert::matches('/^[a-f0-9]{48}$/', (string) $fallback->header('mcp-session-id'));

        // The other legacy versions are echoed when supported.
        foreach (['2025-06-18', '2025-03-26'] as $version) {
            $negotiated = $mcp->initialize($version);
            Assert::same(200, $negotiated->status);
            Assert::same($version, test_json($negotiated)['result']['protocolVersion']);
        }

        // initialize without an id is rejected.
        $noId = $mcp->rawPost(['jsonrpc' => '2.0', 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-11-25']]);
        Assert::jsonError(400, $noId, -32600, 'initialize without id');

        // notifications/initialized → 202 empty.
        $initialized = $mcp->legacy((string) $sessionId, 'notifications/initialized', [], null);
        Assert::same(202, $initialized->status);
        Assert::same('', $initialized->body);

        // ping → empty object result (no resultType in legacy).
        $ping = $mcp->legacy((string) $sessionId, 'ping', [], 2, '2025-11-25');
        Assert::same(200, $ping->status);
        $pingJson = test_json($ping, 'legacy ping');
        Assert::same(2, $pingJson['id']);
        Assert::true(is_array($pingJson['result']));
        Assert::false(array_key_exists('resultType', $pingJson['result']));
        Assert::contains('"result":{}', $ping->body);

        // tools/list works with the session header, with or without MCP-Protocol-Version.
        $list = $mcp->legacy((string) $sessionId, 'tools/list', [], 3, '2025-11-25');
        $listJson = test_json($list, 'legacy tools/list');
        Assert::same(31, count($listJson['result']['tools']));
        Assert::false(array_key_exists('resultType', $listJson['result']));
        $listNoVersion = $mcp->legacy((string) $sessionId, 'tools/list', [], 4);
        Assert::same(200, $listNoVersion->status);
        Assert::same(31, count(test_json($listNoVersion)['result']['tools']));

        // tools/call.
        $call = $mcp->legacy((string) $sessionId, 'tools/call', ['name' => 'read_file', 'arguments' => ['path' => 'hello.txt']], 5, '2025-11-25');
        $callJson = test_json($call, 'legacy tools/call');
        Assert::false($callJson['result']['isError']);
        Assert::same("legacy content\n", $callJson['result']['structuredContent']['content']);
        Assert::false(array_key_exists('resultType', $callJson['result']));
        $missingTool = $mcp->legacy((string) $sessionId, 'tools/call', ['name' => 'nope', 'arguments' => new stdClass()], 6);
        Assert::jsonError(200, $missingTool, -32602, 'legacy unknown tool');
        $domainError = $mcp->legacy((string) $sessionId, 'tools/call', ['name' => 'read_file', 'arguments' => ['path' => 'missing.txt']], 7);
        $domainJson = test_json($domainError, 'legacy domain error');
        Assert::true($domainJson['result']['isError']);
        Assert::contains('Path not found', $domainJson['result']['content'][0]['text']);

        // Unknown legacy method → JSON-RPC -32601 with HTTP 200.
        $unknown = $mcp->legacy((string) $sessionId, 'sampling/createMessage', [], 8);
        $unknownJson = Assert::jsonError(200, $unknown, -32601, 'legacy unknown method');

        // Params must be an object when present.
        $badParams = $mcp->legacy((string) $sessionId, 'tools/list', [1, 2], 9);
        Assert::jsonError(200, $badParams, -32602, 'legacy list params');

        // Missing session header → 400; malformed or unknown session → 404.
        $noSession = $mcp->rawPost(['jsonrpc' => '2.0', 'id' => 10, 'method' => 'tools/list']);
        $payload = Assert::jsonError(400, $noSession, 1006, 'missing session');
        Assert::same(10, $payload['id']);
        $badSession = $mcp->rawPost(['jsonrpc' => '2.0', 'id' => 11, 'method' => 'tools/list'], ['Mcp-Session-Id' => 'not-a-hex-session']);
        Assert::jsonError(404, $badSession, 1007, 'malformed session');
        $unknownSession = $mcp->rawPost(['jsonrpc' => '2.0', 'id' => 12, 'method' => 'tools/list'], ['Mcp-Session-Id' => str_repeat('ab', 24)]);
        Assert::jsonError(404, $unknownSession, 1007, 'unknown session');

        // Sessions are bound to the token that created them.
        $foreign = $mcp->legacy((string) $sessionId, 'tools/list', [], 13, null, $tokenB);
        Assert::jsonError(404, $foreign, 1007, 'foreign token');
        $foreignDelete = $env->call('DELETE', '/mcp', ['token' => $tokenB, 'headers' => ['Mcp-Session-Id' => (string) $sessionId]]);
        Assert::jsonError(404, $foreignDelete, 1007, 'foreign token delete');
        $stillWorks = $mcp->legacy((string) $sessionId, 'ping', [], 14);
        Assert::same(200, $stillWorks->status, 'A foreign delete attempt must not destroy the session');

        // Protocol version on a session must match the negotiated version.
        $wrongVersion = $mcp->legacy((string) $sessionId, 'tools/list', [], 15, '2025-06-18');
        $payload = Assert::jsonError(400, $wrongVersion, -32022, 'session version mismatch');
        Assert::same(['2025-11-25'], $payload['error']['data']['supported']);
        Assert::same('2025-06-18', $payload['error']['data']['requested']);
        $unknownVersion = $mcp->legacy((string) $sessionId, 'tools/list', [], 16, '2099-01-01');
        Assert::jsonError(400, $unknownVersion, -32022, 'unknown version on session');

        // A session negotiated as 2025-03-26 only accepts that version.
        $s326 = $mcp->startSession('2025-03-26');
        Assert::jsonError(400, $mcp->legacy($s326, 'ping', [], 1, '2025-11-25'), -32022);
        Assert::same(200, $mcp->legacy($s326, 'ping', [], 1, '2025-03-26')->status);

        // GET and other verbs are refused with 405.
        $get = $env->call('GET', '/mcp', ['token' => $tokenA, 'headers' => ['Mcp-Session-Id' => (string) $sessionId]]);
        $payload = Assert::jsonError(405, $get, 1008, 'GET refused');
        Assert::same('POST, DELETE', $get->header('allow'));
        $put = $env->call('PUT', '/mcp', ['token' => $tokenA, 'body' => '{}']);
        Assert::jsonError(405, $put, 1008, 'PUT refused');
        $options = $env->call('OPTIONS', '/mcp', ['token' => $tokenA]);
        Assert::jsonError(405, $options, 1008, 'OPTIONS refused');

        // DELETE requires a session header; unknown → 404; valid → 204.
        $deleteNoHeader = $env->call('DELETE', '/mcp', ['token' => $tokenA]);
        Assert::jsonError(400, $deleteNoHeader, 1006, 'DELETE without session');
        $deleteUnknown = $env->call('DELETE', '/mcp', ['token' => $tokenA, 'headers' => ['Mcp-Session-Id' => str_repeat('cd', 24)]]);
        Assert::jsonError(404, $deleteUnknown, 1007, 'DELETE unknown session');
        $deleteForeignBad = $env->call('DELETE', '/mcp', ['token' => $tokenB, 'headers' => ['Mcp-Session-Id' => 'bogus']]);
        Assert::jsonError(404, $deleteForeignBad, 1007, 'DELETE malformed session');

        $delete = $env->call('DELETE', '/mcp', ['token' => $tokenA, 'headers' => ['Mcp-Session-Id' => (string) $sessionId]]);
        Assert::same(204, $delete->status);
        Assert::same('', $delete->body);
        Assert::same('no-store', $delete->header('cache-control'));

        // The terminated session no longer works.
        $afterDelete = $mcp->legacy((string) $sessionId, 'ping', [], 17);
        Assert::jsonError(404, $afterDelete, 1007, 'terminated session');

        // Audit trail records session lifecycle.
        $audit = $env->readLog('audit.log');
        Assert::contains('session.created', $audit);
        Assert::contains('session.terminated', $audit);
        Assert::notContains($tokenA, $audit);
        Assert::notContains($tokenB, $audit);
    },

    'legacy_sessions_can_be_disabled' => static function (): void {
        $env = TestEnvironment::create(['mcp' => ['legacy_sessions' => false]]);
        $mcp = new TestMcp($env, $env->token);

        $init = $mcp->initialize('2025-11-25');
        $payload = Assert::jsonError(400, $init, -32022, 'initialize disabled');
        Assert::contains('disabled', (string) $payload['error']['message']);
        Assert::same(null, $init->header('mcp-session-id'));

        $list = $mcp->rawPost(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'], ['Mcp-Session-Id' => str_repeat('ab', 24)]);
        Assert::jsonError(400, $list, 1006, 'legacy POST disabled');

        $delete = $env->call('DELETE', '/mcp', ['headers' => ['Mcp-Session-Id' => str_repeat('ab', 24)]]);
        $payload = Assert::jsonError(405, $delete, 1008, 'legacy DELETE disabled');
        Assert::same('POST', $delete->header('allow'));

        // Modern requests keep working.
        Assert::same(200, $mcp->modern('server/discover')->status);
        Assert::same(31, count($mcp->toolsList()));

        // A session header does not turn a legacy request into a modern one when sessions are disabled.
        $withSessionAndModernVersion = $mcp->rawPost(
            TestMcp::modernBody('tools/list'),
            ['Mcp-Session-Id' => str_repeat('ab', 24), 'MCP-Protocol-Version' => '2026-07-28', 'Mcp-Method' => 'tools/list']
        );
        Assert::jsonError(400, $withSessionAndModernVersion, 1006, 'session header forces legacy, which is disabled');
    },

    'rejects_malformed_jsonrpc_transport_requests' => static function (): void {
        $env = TestEnvironment::create();
        $mcp = new TestMcp($env, $env->token);

        // Empty body.
        $empty = mcp_raw($env, '   ');
        $payload = Assert::jsonError(400, $empty, -32700, 'empty body');
        Assert::true(str_contains((string) $payload['error']['message'], 'empty'));

        // Invalid JSON.
        $invalid = mcp_raw($env, '{"jsonrpc": "2.0", ');
        $payload = Assert::jsonError(400, $invalid, -32700, 'invalid json');
        Assert::false(array_key_exists('id', $payload), 'Unparseable requests have no id');

        // Batch arrays are not supported.
        $batch = mcp_raw($env, json_encode([TestMcp::modernBody('ping')], JSON_THROW_ON_ERROR), [
            'MCP-Protocol-Version' => '2026-07-28', 'Mcp-Method' => 'ping',
        ]);
        $payload = Assert::jsonError(400, $batch, -32600, 'batch');
        Assert::contains('batch', (string) $payload['error']['message']);

        // Scalar and empty JSON values.
        foreach (['"hello"', '42', 'null', 'true'] as $scalar) {
            Assert::jsonError(400, mcp_raw($env, $scalar), -32600, 'scalar ' . $scalar);
        }
        Assert::jsonError(400, mcp_raw($env, '[]'), -32600, 'empty array');

        // Missing or wrong jsonrpc version.
        $noJsonRpc = mcp_raw($env, json_encode(['id' => 1, 'method' => 'ping'], JSON_THROW_ON_ERROR));
        $payload = Assert::jsonError(400, $noJsonRpc, -32600, 'missing jsonrpc');
        Assert::same(1, $payload['id'], 'id is echoed when it is valid');
        $wrongJsonRpc = mcp_raw($env, json_encode(['jsonrpc' => '1.0', 'id' => 'x', 'method' => 'ping'], JSON_THROW_ON_ERROR));
        $payload = Assert::jsonError(400, $wrongJsonRpc, -32600, 'wrong jsonrpc');
        Assert::same('x', $payload['id']);

        // Missing or empty method.
        Assert::jsonError(400, mcp_raw($env, '{"jsonrpc":"2.0","id":1}'), -32600, 'missing method');
        Assert::jsonError(400, mcp_raw($env, '{"jsonrpc":"2.0","id":1,"method":""}'), -32600, 'empty method');
        Assert::jsonError(400, mcp_raw($env, '{"jsonrpc":"2.0","id":1,"method":123}'), -32600, 'non-string method');

        // Invalid ids.
        foreach (['{"jsonrpc":"2.0","id":true,"method":"ping"}', '{"jsonrpc":"2.0","id":[1],"method":"ping"}', '{"jsonrpc":"2.0","id":1.5,"method":"ping"}', '{"jsonrpc":"2.0","id":"","method":"ping"}'] as $badId) {
            $payload = Assert::jsonError(400, mcp_raw($env, $badId), -32600, 'invalid id ' . $badId);
            Assert::contains('id', (string) $payload['error']['message']);
        }

        // Content-Type must be application/json.
        $textPlain = $env->call('POST', '/mcp', [
            'headers' => ['Content-Type' => 'text/plain'],
            'body' => json_encode(TestMcp::modernBody('server/discover'), JSON_THROW_ON_ERROR),
        ]);
        $payload = Assert::jsonError(415, $textPlain, 1005, 'text/plain');
        Assert::contains('application/json', (string) $payload['error']['message']);
        $missingType = $env->call('POST', '/mcp', [
            'headers' => ['Content-Type' => null],
            'body' => '{}',
        ]);
        Assert::jsonError(415, $missingType, 1005, 'missing content type');
        $acceptedType = $env->call('POST', '/mcp', [
            'headers' => [
                'Content-Type' => 'application/json; charset=UTF-8',
                'MCP-Protocol-Version' => '2026-07-28',
                'Mcp-Method' => 'server/discover',
            ],
            'body' => TestMcp::modernBody('server/discover'),
        ]);
        Assert::same(200, $acceptedType->status, 'Charset parameter is accepted');
    },

    'enforces_request_size_limits_and_rate_limits' => static function (): void {
        $env = TestEnvironment::create(['mcp' => ['max_request_bytes' => 1024]]);
        $mcp = new TestMcp($env, $env->token);
        $big = str_repeat('a', 2048);

        $declared = $env->call('POST', '/mcp', [
            'headers' => ['Content-Type' => 'application/json', 'Content-Length' => '999999'],
            'body' => '{}',
        ]);
        $payload = Assert::jsonError(413, $declared, 1004, 'declared content-length');
        Assert::contains('1024', (string) $payload['error']['message']);

        $actual = mcp_raw($env, '{"jsonrpc":"2.0","id":1,"method":"ping","pad":"' . $big . '"}');
        Assert::jsonError(413, $actual, 1004, 'actual oversized body');

        // At or under the limit is processed normally.
        $fit = mcp_raw($env, json_encode(TestMcp::modernBody('ping'), JSON_THROW_ON_ERROR), [
            'MCP-Protocol-Version' => '2026-07-28', 'Mcp-Method' => 'ping',
        ]);
        Assert::same(200, $fit->status);
        Assert::true(strlen((string) json_encode(TestMcp::modernBody('ping'))) <= 1024);

        // Rate limiting: 3 requests per window, the 4th is rejected with Retry-After.
        $tokenA = 'rate-token-alpha-0123456789';
        $tokenB = 'rate-token-bravo-0123456789';
        $limited = TestEnvironment::create([
            'auth' => ['tokens' => [
                ['id' => 'alpha', 'token_sha256' => hash('sha256', $tokenA), 'scopes' => ['read']],
                ['id' => 'beta', 'token_sha256' => hash('sha256', $tokenB), 'scopes' => ['read']],
            ]],
            'rate_limit' => ['enabled' => true, 'max_requests' => 3, 'window_seconds' => 60],
        ]);
        $clientA = new TestMcp($limited, $tokenA);
        $clientB = new TestMcp($limited, $tokenB);
        for ($i = 1; $i <= 3; $i++) {
            Assert::same(200, $clientA->modern('ping', [], $i)->status, 'Request ' . $i . ' is within the limit');
        }
        $blocked = $clientA->modern('ping', [], 4);
        $payload = Assert::jsonError(429, $blocked, 1003, 'rate limited');
        Assert::contains('Rate limit exceeded', (string) $payload['error']['message']);
        Assert::contains('3 requests per 60 seconds', (string) $payload['error']['message']);
        $retryAfter = $blocked->header('retry-after');
        Assert::true($retryAfter !== null && ctype_digit($retryAfter) && (int) $retryAfter >= 1 && (int) $retryAfter <= 60, 'Retry-After header is present and sane');
        Assert::false(array_key_exists('id', $payload), 'Rate-limited responses are not tied to a JSON-RPC message id');
        // The whole request is throttled before JSON parsing: even garbage is a 429.
        $garbage = mcp_raw($limited, 'not json', [], $tokenA);
        Assert::jsonError(429, $garbage, 1003, 'throttled garbage');
        // A different token keeps its own quota.
        Assert::same(200, $clientB->modern('ping')->status, 'Rate limits are per token');
        // The rate limit store lives in the protected cache directory and stores no plaintext token.
        $files = glob((string) $limited->config->get('storage.cache_directory') . '/ratelimit/*.json') ?: [];
        Assert::same(2, count($files));
        foreach ($files as $file) {
            $name = basename($file);
            Assert::false(str_contains($name, $tokenA) || str_contains($name, $tokenB), 'Rate limit files are keyed by hash');
            $raw = (string) file_get_contents($file);
            Assert::notContains($tokenA, $raw);
            Assert::notContains($tokenB, $raw);
            $state = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
            Assert::true(isset($state['window_start'], $state['count']));
        }
    },

    'security_validator_enforces_https_hosts_and_origins' => static function (): void {
        // HTTPS enforcement.
        $env = TestEnvironment::create(['security' => ['require_https' => true]]);
        $body = TestMcp::modernBody('server/discover');
        $headers = ['Content-Type' => 'application/json', 'MCP-Protocol-Version' => '2026-07-28', 'Mcp-Method' => 'server/discover'];
        $insecure = $env->call('POST', '/mcp', ['secure' => false, 'headers' => $headers, 'body' => $body]);
        $payload = Assert::jsonError(403, $insecure, 1002, 'plain HTTP rejected');
        Assert::contains('HTTPS is required', (string) $payload['error']['message']);
        Assert::contains('https.required', $env->readLog('audit.log'));

        $secure = $env->call('POST', '/mcp', ['secure' => true, 'headers' => $headers, 'body' => $body]);
        Assert::same(200, $secure->status);

        // Proxy headers are ignored unless explicitly trusted.
        $untrusted = $env->call('POST', '/mcp', ['secure' => false, 'headers' => $headers + ['X-Forwarded-Proto' => 'https'], 'body' => $body]);
        Assert::jsonError(403, $untrusted, 1002, 'untrusted X-Forwarded-Proto');
        $trustedEnv = TestEnvironment::create(['security' => ['require_https' => true, 'trust_proxy_headers' => true]]);
        $trusted = $trustedEnv->call('POST', '/mcp', ['secure' => false, 'headers' => $headers + ['X-Forwarded-Proto' => 'https, http'], 'body' => $body]);
        Assert::same(200, $trusted->status, 'First X-Forwarded-Proto value wins when proxy headers are trusted');
        $trustedHttp = $trustedEnv->call('POST', '/mcp', ['secure' => false, 'headers' => $headers + ['X-Forwarded-Proto' => 'http'], 'body' => $body]);
        Assert::jsonError(403, $trustedHttp, 1002, 'X-Forwarded-Proto http is still insecure');

        // Origin validation: with no configured origins, any browser Origin header is rejected.
        $originEnv = TestEnvironment::create();
        $rejected = $originEnv->call('POST', '/mcp', ['headers' => $headers + ['Origin' => 'https://evil.example'], 'body' => $body]);
        $payload = Assert::jsonError(403, $rejected, 1002, 'origin rejected by default');
        Assert::contains('Origin is not allowed', (string) $payload['error']['message']);
        Assert::contains('origin.rejected', $originEnv->readLog('audit.log'));

        // With an allow-list, exact origins are accepted (case/trailing slash tolerant) and others refused.
        $allowEnv = TestEnvironment::create(['mcp' => ['allowed_origins' => ['https://agent.example.com']]]);
        $allowed = $allowEnv->call('POST', '/mcp', ['headers' => $headers + ['Origin' => 'HTTPS://AGENT.EXAMPLE.COM/'], 'body' => $body]);
        Assert::same(200, $allowed->status);
        $noOrigin = $allowEnv->call('POST', '/mcp', ['headers' => $headers, 'body' => $body]);
        Assert::same(200, $noOrigin->status, 'Non-browser clients without Origin are unaffected');
        $subdomain = $allowEnv->call('POST', '/mcp', ['headers' => $headers + ['Origin' => 'https://agent.example.com.evil.com'], 'body' => $body]);
        Assert::jsonError(403, $subdomain, 1002, 'origin suffix spoofing');
        $httpOrigin = $allowEnv->call('POST', '/mcp', ['headers' => $headers + ['Origin' => 'http://agent.example.com'], 'body' => $body]);
        Assert::jsonError(403, $httpOrigin, 1002, 'origin scheme mismatch');

        // Host allow-listing.
        $hostEnv = TestEnvironment::create(['security' => ['allowed_hosts' => ['mcp.example.com']]]);
        $noHost = $hostEnv->call('POST', '/mcp', ['headers' => $headers, 'body' => $body]);
        $payload = Assert::jsonError(400, $noHost, 1006, 'missing host');
        Assert::contains('Host header is required', (string) $payload['error']['message']);
        $wrongHost = $hostEnv->call('POST', '/mcp', ['headers' => $headers + ['Host' => 'evil.example.com'], 'body' => $body]);
        $payload = Assert::jsonError(403, $wrongHost, 1002, 'wrong host');
        Assert::contains('Host is not allowed', (string) $payload['error']['message']);
        Assert::contains('host.rejected', $hostEnv->readLog('audit.log'));
        $rightHost = $hostEnv->call('POST', '/mcp', ['headers' => $headers + ['Host' => 'MCP.EXAMPLE.COM'], 'body' => $body]);
        Assert::same(200, $rightHost->status);

        // The health endpoint is also protected by HTTPS enforcement but not by Origin rules.
        $health = $env->call('GET', '/health', ['secure' => false]);
        Assert::same(200, $health->status, 'Health handler applies its own rules; transport security applies to /mcp');
    },

    'routes_health_root_configured_endpoints_and_base_paths' => static function (): void {
        $env = TestEnvironment::create();
        $mcp = new TestMcp($env, $env->token);

        // Root and health.
        $root = $env->call('GET', '/', ['token' => false]);
        Assert::same(200, $root->status);
        $rootJson = test_json($root, 'root');
        Assert::same('mcp-streamable-http', $rootJson['transport']);
        Assert::same('/mcp', $rootJson['mcp_endpoint']);
        Assert::same('/health', $rootJson['health_endpoint']);
        Assert::same('no-store', $root->header('cache-control'));
        Assert::jsonError(405, $env->call('POST', '/', ['body' => '{}']), 1008, 'root POST');
        Assert::jsonError(404, $env->call('GET', '/unknown', ['token' => false]), 1007, 'unknown route');

        $health = $env->call('GET', '/health', ['token' => false]);
        Assert::same(200, $health->status);
        $healthJson = test_json($health, 'health');
        Assert::same('ok', $healthJson['status']);
        Assert::same('Test Assistant', $healthJson['name']);
        Assert::true($healthJson['workspace_readable']);
        Assert::same(['2026-07-28', '2025-11-25', '2025-06-18', '2025-03-26'], $healthJson['protocol_versions']);
        Assert::true($healthJson['legacy_sessions']);
        Assert::same(['zip' => true, 'mbstring' => true, 'fileinfo' => true], $healthJson['services']);
        Assert::true(str_contains((string) $healthJson['time'], 'T'));
        Assert::jsonError(405, $env->call('POST', '/health', ['body' => '{}']), 1008, 'health POST');
        Assert::same('GET', $env->call('POST', '/health', ['body' => '{}'])->header('allow'));

        // Private health endpoint requires auth.
        $privateEnv = TestEnvironment::create(['diagnostics' => ['public_health' => false]]);
        $healthNoAuth = $privateEnv->call('GET', '/health', ['token' => false]);
        Assert::jsonError(401, $healthNoAuth, 1001, 'private health without token');
        $healthWithAuth = $privateEnv->call('GET', '/health');
        Assert::same(200, $healthWithAuth->status);
        $healthBadAuth = $privateEnv->call('GET', '/health', ['token' => 'wrong-token-0123456789']);
        Assert::jsonError(401, $healthBadAuth, 1001, 'private health bad token');

        // Custom endpoints.
        $custom = TestEnvironment::create([
            'mcp' => ['endpoint' => '/api/v1/mcp'],
            'diagnostics' => ['health_endpoint' => '/api/v1/health', 'public_health' => false],
        ]);
        $customMcp = new TestMcp($custom, $custom->token);
        $discover = $customMcp->rawPost(
            TestMcp::modernBody('server/discover'),
            ['MCP-Protocol-Version' => '2026-07-28', 'Mcp-Method' => 'server/discover']
        );
        Assert::same(200, $discover->status);
        Assert::jsonError(404, $custom->call('POST', '/mcp', ['headers' => ['Content-Type' => 'application/json'], 'body' => '{}']), 1007, 'old endpoint is 404');
        Assert::same(200, $custom->call('GET', '/api/v1/health')->status);
        Assert::jsonError(404, $custom->call('GET', '/health', ['token' => false]), 1007, 'old health endpoint is 404');

        // Trailing slashes navigate to the same endpoint.
        $trailing = $custom->call('POST', '/api/v1/mcp/', [
            'headers' => ['Content-Type' => 'application/json', 'MCP-Protocol-Version' => '2026-07-28', 'Mcp-Method' => 'server/discover'],
            'body' => TestMcp::modernBody('server/discover'),
        ]);
        Assert::same(200, $trailing->status, 'Trailing slash on the endpoint is accepted');

        // Application base path (subdirectory deployments).
        $request = $env->request('POST', '/assistant/mcp', [
            'headers' => ['Content-Type' => 'application/json', 'MCP-Protocol-Version' => '2026-07-28', 'Mcp-Method' => 'server/discover'],
            'body' => TestMcp::modernBody('server/discover'),
        ]);
        $baseResponse = $env->app()->handle($request, '/assistant');
        Assert::same(200, $baseResponse->status);
        $outside = $env->request('POST', '/mcp', [
            'headers' => ['Content-Type' => 'application/json', 'MCP-Protocol-Version' => '2026-07-28', 'Mcp-Method' => 'server/discover'],
            'body' => TestMcp::modernBody('server/discover'),
        ]);
        Assert::jsonError(404, $env->app()->handle($outside, '/assistant'), 1007, 'path outside the base path');
        $healthRequest = $env->request('GET', '/assistant/health', ['token' => false]);
        Assert::same(200, $env->app()->handle($healthRequest, '/assistant')->status, 'Health is reachable under the base path');

        // Malformed base path or endpoint should not throw.
        Assert::same(200, $mcp->modern('server/discover')->status);
    },
];
