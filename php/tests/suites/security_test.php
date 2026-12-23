<?php

declare(strict_types=1);

use Assistant\Exception\RateLimitException;
use Assistant\Logging\Logger;
use Assistant\Security\RateLimiter;
use Assistant\Security\SessionStore;

return [
    'session_store_binds_tokens_expires_slides_and_cleans_up' => static function (): void {
        $env = TestEnvironment::create();
        /** @var SessionStore $sessions */
        $sessions = $env->service('sessions');
        $cache = (string) $env->config->get('storage.cache_directory');
        $sessionDir = $cache . '/sessions';
        $ttl = (int) $env->config->get('mcp.session_ttl_seconds');
        Assert::same(3600, $ttl);

        // Creation.
        $created = $sessions->create('token-a', '2025-11-25', ['name' => 'client-a', 'version' => '1.0']);
        $id = (string) $created['id'];
        Assert::matches('/^[a-f0-9]{48}$/', $id);
        Assert::same('token-a', $created['token_id']);
        Assert::same('2025-11-25', $created['protocol_version']);
        Assert::same($ttl, $created['expires_at'] - $created['created_at']);
        $file = $sessionDir . '/' . hash('sha256', $id) . '.json';
        Assert::true(is_file($file), 'Session file is named by the hash of the session id');
        $stored = json_decode((string) file_get_contents($file), true);
        Assert::same($id, $stored['id']);
        Assert::same(['name' => 'client-a', 'version' => '1.0'], $stored['client_info']);

        // ID validation and token binding.
        Assert::true($sessions->validId($id));
        foreach (['', 'short', strtoupper($id), str_repeat('g', 48), '../../etc/passwd', $id . "\n"] as $bad) {
            Assert::false($sessions->validId($bad), 'Invalid session ids are rejected');
            Assert::same(null, $sessions->get($bad, 'token-a'));
        }
        $loaded = $sessions->get($id, 'token-a');
        Assert::true(is_array($loaded) && $loaded['id'] === $id);
        Assert::same(null, $sessions->get($id, 'token-b'), 'A session is not readable by another token');
        Assert::true(is_file($file), 'A foreign lookup leaves the session intact');

        // Expiry on read: the session disappears and the file is removed.
        $expired = $stored;
        $expired['expires_at'] = time() - 5;
        file_put_contents($file, json_encode($expired, JSON_THROW_ON_ERROR));
        Assert::same(null, $sessions->get($id, 'token-a'), 'Expired sessions are rejected');
        Assert::false(file_exists($file), 'Expired sessions are deleted on access');

        // cleanup() removes expired and corrupt records while keeping live ones.
        $live1 = $sessions->create('token-a', '2025-11-25');
        $live2 = $sessions->create('token-b', '2025-06-18');
        $stale = $sessions->create('token-c', '2025-03-26');
        $staleFile = $sessionDir . '/' . hash('sha256', (string) $stale['id']) . '.json';
        $staleData = json_decode((string) file_get_contents($staleFile), true);
        $staleData['expires_at'] = time() - 100;
        file_put_contents($staleFile, json_encode($staleData, JSON_THROW_ON_ERROR));
        $corruptFile = $sessionDir . '/' . str_repeat('a', 64) . '.json';
        file_put_contents($corruptFile, 'this is not json');
        $unrelated = $sessionDir . '/keep.txt';
        file_put_contents($unrelated, 'not a session file');
        $removed = $sessions->cleanup();
        Assert::same(2, $removed, 'Cleanup removes the expired and corrupt session files');
        Assert::false(file_exists($staleFile));
        Assert::false(file_exists($corruptFile));
        Assert::true(file_exists($unrelated), 'Cleanup only touches *.json session files');
        Assert::true($sessions->get((string) $live1['id'], 'token-a') !== null);
        Assert::true($sessions->get((string) $live2['id'], 'token-b') !== null);

        // HTTP lifecycle: sliding expiry refresh, then expiry → 404 and removal.
        $mcp = new TestMcp($env, $env->token);
        $sessionId = $mcp->startSession('2025-11-25');
        $httpFile = $sessionDir . '/' . hash('sha256', $sessionId) . '.json';
        Assert::true(is_file($httpFile));
        $state = json_decode((string) file_get_contents($httpFile), true);
        Assert::same('full', $state['token_id'], 'Session is bound to the token id from the config');
        Assert::same('legacy-test-client', $state['client_info']['name']);

        $state['last_seen'] = time() - 600;
        $state['expires_at'] = time() + 10;
        file_put_contents($httpFile, json_encode($state, JSON_THROW_ON_ERROR));
        $oldExpiry = $state['expires_at'];
        $ping = $mcp->legacy($sessionId, 'ping', [], 2, '2025-11-25');
        Assert::same(200, $ping->status);
        clearstatcache(true, $httpFile);
        $refreshed = json_decode((string) file_get_contents($httpFile), true);
        Assert::true($refreshed['last_seen'] >= time() - 5, 'Activity updates last_seen');
        Assert::true($refreshed['expires_at'] > $oldExpiry, 'Sliding expiry extends expires_at');
        Assert::same($refreshed['created_at'], $state['created_at'], 'created_at is preserved');

        $refreshed['expires_at'] = time() - 1;
        file_put_contents($httpFile, json_encode($refreshed, JSON_THROW_ON_ERROR));
        $expiredPing = $mcp->legacy($sessionId, 'ping', [], 3, '2025-11-25');
        Assert::jsonError(404, $expiredPing, 1007, 'Expired session over HTTP');
        Assert::false(file_exists($httpFile), 'Expired HTTP session file is deleted');

        // No session plaintext tokens are stored on disk.
        foreach (glob($sessionDir . '/*.json') ?: [] as $sessionFile) {
            $raw = (string) file_get_contents($sessionFile);
            Assert::notContains($env->token, $raw, 'Bearer secrets are never persisted in session files');
            $decoded = json_decode($raw, true);
            Assert::true(isset($decoded['token_id']) && is_string($decoded['token_id']));
        }
    },

    'rate_limiter_enforces_fixed_windows_per_key' => static function (): void {
        $env = TestEnvironment::create([
            'rate_limit' => ['enabled' => true, 'max_requests' => 2, 'window_seconds' => 60],
        ]);
        /** @var RateLimiter $limiter */
        $limiter = $env->service('rate_limiter');
        $cache = (string) $env->config->get('storage.cache_directory');
        $stateFile = $cache . '/ratelimit/' . hash('sha256', 'token:alpha') . '.json';

        $first = $limiter->consume('token:alpha');
        Assert::same(true, $first['allowed']);
        Assert::same(2, $first['limit']);
        Assert::same(1, $first['remaining']);
        Assert::true($first['reset_at'] >= time() + 59 && $first['reset_at'] <= time() + 60);
        Assert::true(is_file($stateFile));
        $state = json_decode((string) file_get_contents($stateFile), true);
        Assert::same(['window_start', 'count'], array_keys($state));
        Assert::same(1, $state['count']);
        Assert::notContains('token:alpha', (string) file_get_contents($stateFile), 'State files are keyed and stored without the raw key');
        Assert::notContains('token:alpha', basename($stateFile));

        $second = $limiter->consume('token:alpha');
        Assert::same(0, $second['remaining']);
        Assert::same($first['reset_at'], $second['reset_at'], 'reset_at is fixed for the whole window');

        $error = Assert::throws(static fn () => $limiter->consume('token:alpha'), RateLimitException::class, '2 requests per 60 seconds');
        Assert::true($error instanceof RateLimitException);
        Assert::true($error->retryAfter >= 1 && $error->retryAfter <= 60);
        Assert::contains('Retry after ' . $error->retryAfter . ' seconds', $error->getMessage());
        $afterBlocked = json_decode((string) file_get_contents($stateFile), true);
        Assert::same(2, $afterBlocked['count'], 'Blocked requests do not advance the counter');

        // Other keys have independent quotas.
        $other = $limiter->consume('token:beta');
        Assert::same(1, $other['remaining']);
        $otherFile = $cache . '/ratelimit/' . hash('sha256', 'token:beta') . '.json';
        Assert::true(is_file($otherFile));
        Assert::same(1, json_decode((string) file_get_contents($otherFile), true)['count']);

        // Window rollover once the window has elapsed.
        $rolled = json_decode((string) file_get_contents($stateFile), true);
        $rolled['window_start'] = time() - 120;
        file_put_contents($stateFile, json_encode($rolled, JSON_THROW_ON_ERROR));
        $fresh = $limiter->consume('token:alpha');
        Assert::same(true, $fresh['allowed']);
        Assert::same(1, $fresh['remaining']);
        $newState = json_decode((string) file_get_contents($stateFile), true);
        Assert::same(1, $newState['count'], 'A new window starts counting from 1');
        Assert::same(true, $newState['window_start'] >= time() - 2, 'The window start is reset to now');

        // A clock that moved backwards also resets the window instead of locking the key out.
        $future = $newState;
        $future['window_start'] = time() + 3600;
        $future['count'] = 2;
        file_put_contents($stateFile, json_encode($future, JSON_THROW_ON_ERROR));
        $recovered = $limiter->consume('token:alpha');
        Assert::same(1, $recovered['remaining']);
        Assert::same(1, json_decode((string) file_get_contents($stateFile), true)['count']);

        // Disabled limiter never creates state and never blocks.
        $disabled = TestEnvironment::create([
            'rate_limit' => ['enabled' => false, 'max_requests' => 1, 'window_seconds' => 1],
        ]);
        /** @var RateLimiter $openLimiter */
        $openLimiter = $disabled->service('rate_limiter');
        for ($i = 0; $i < 5; $i++) {
            $result = $openLimiter->consume('token:any');
            Assert::same(true, $result['allowed']);
            Assert::same(1, $result['remaining']);
            Assert::same(1, $result['limit']);
        }
        $openDir = (string) $disabled->config->get('storage.cache_directory') . '/ratelimit';
        Assert::same([], glob($openDir . '/*.json') ?: [], 'Disabled limiter writes no state files');
    },

    'logger_rotates_by_size_respects_levels_redacts_and_prunes' => static function (): void {
        $env = TestEnvironment::create([
            'logging' => ['max_file_bytes' => 1024, 'max_files' => 3, 'retention_days' => 7, 'level' => 'debug'],
        ]);
        /** @var Logger $logger */
        $logger = $env->service('logger');
        $dir = (string) $env->config->get('logging.directory');

        for ($i = 0; $i < 40; $i++) {
            $logger->info('rotation.entry', ['index' => $i, 'pad' => str_repeat('x', 120)]);
        }
        $logger->info('rotation.last', ['index' => 99]);

        Assert::true(is_file($dir . '/app.log'));
        Assert::true(is_file($dir . '/app.log.1'));
        Assert::true(is_file($dir . '/app.log.2'));
        Assert::false(is_file($dir . '/app.log.3'), 'max_files=3 keeps the active log plus two rotations');
        $indexes = [];
        foreach (['app.log', 'app.log.1', 'app.log.2'] as $name) {
            $raw = (string) file_get_contents($dir . '/' . $name);
            Assert::true(strlen($raw) > 0 && strlen($raw) <= 1024, $name . ' stays within max_file_bytes');
            Assert::true(str_ends_with($raw, "\n"));
            foreach (explode("\n", trim($raw)) as $line) {
                $record = json_decode($line, true);
                Assert::true(is_array($record), $name . ' contains JSON lines');
                Assert::same(['timestamp', 'level', 'event', 'context'], array_keys($record));
                Assert::same('info', $record['level']);
                Assert::true(str_contains((string) $record['timestamp'], 'T'));
                if (isset($record['context']['index'])) {
                    $indexes[] = $record['context']['index'];
                }
            }
        }
        $active = (string) file_get_contents($dir . '/app.log');
        $lines = explode("\n", trim($active));
        $last = json_decode((string) end($lines), true);
        Assert::same('rotation.last', $last['event']);
        Assert::true(min($indexes) < max($indexes), 'Rotated files contain older entries than the active log');
        Assert::true(in_array(99, $indexes, true));
        Assert::false(in_array(0, $indexes, true), 'Old entries were eventually rotated away');

        // Direct channel calls redact sensitive keys and bearer-like values.
        $logger->channel('custom.log', 'warning', 'custom.event', [
            'token' => 'RAW_TOKEN_VALUE_123456',
            'authorization' => 'Bearer RAW_BEARER_VALUE_987654',
            'note' => 'sent Bearer abcdefghijklmnopqrstuvwxyz to upstream',
            'content' => 'RAW_CONTENT_VALUE',
            'long' => str_repeat('L', 700),
            'nested' => ['password' => 'hunter2-secret', 'safe' => 'visible', 'deep' => ['secret' => 'inner-secret']],
            'count' => 7,
        ]);
        $customRaw = (string) file_get_contents($dir . '/custom.log');
        foreach (['RAW_TOKEN_VALUE_123456', 'RAW_BEARER_VALUE_987654', 'abcdefghijklmnopqrstuvwxyz', 'RAW_CONTENT_VALUE', 'hunter2-secret', 'inner-secret'] as $secret) {
            Assert::notContains($secret, $customRaw);
        }
        Assert::contains('Bearer [redacted]', $customRaw);
        $customLines = explode("\n", trim($customRaw));
        $record = json_decode((string) end($customLines), true);
        Assert::same('warning', $record['level']);
        Assert::same('custom.event', $record['event']);
        Assert::same('[redacted]', $record['context']['token']);
        Assert::same('[redacted]', $record['context']['authorization']);
        Assert::same('[redacted]', $record['context']['content']);
        Assert::same('[redacted]', $record['context']['nested']['password']);
        Assert::same('[redacted]', $record['context']['nested']['deep']['secret']);
        Assert::same('visible', $record['context']['nested']['safe']);
        Assert::same(7, $record['context']['count']);
        Assert::same(501, mb_strlen((string) $record['context']['long'], 'UTF-8'), 'Strings are clipped to 500 characters plus ellipsis');
        Assert::true(str_ends_with((string) $record['context']['long'], '…'));

        // Level threshold filtering.
        $quiet = TestEnvironment::create(['logging' => ['level' => 'warning']]);
        /** @var Logger $quietLogger */
        $quietLogger = $quiet->service('logger');
        $quietLogger->debug('hidden.debug');
        $quietLogger->info('hidden.info');
        $quietLogger->warning('shown.warning');
        $quietLogger->error('shown.error');
        $quietLog = $quiet->readLog('app.log');
        Assert::notContains('hidden.debug', $quietLog);
        Assert::notContains('hidden.info', $quietLog);
        Assert::contains('shown.warning', $quietLog);
        Assert::contains('shown.error', $quietLog);
        Assert::same(2, count(array_filter(explode("\n", trim($quietLog)))));

        // Retention pruning removes only old rotated files.
        $pruneEnv = TestEnvironment::create(['logging' => ['retention_days' => 7]]);
        /** @var Logger $pruneLogger */
        $pruneLogger = $pruneEnv->service('logger');
        $pruneDir = (string) $pruneEnv->config->get('logging.directory');
        $old = $pruneDir . '/app.log.9';
        $fresh = $pruneDir . '/app.log.8';
        $unrelated = $pruneDir . '/app.log';
        file_put_contents($old, "old\n");
        file_put_contents($fresh, "fresh\n");
        file_put_contents($unrelated, "current\n");
        touch($old, time() - 10 * 86400);
        touch($fresh, time() - 3600);
        clearstatcache(true, $old);
        clearstatcache(true, $fresh);
        Assert::same(1, $pruneLogger->prune());
        Assert::false(file_exists($old));
        Assert::true(file_exists($fresh), 'Recent rotated files are kept');
        Assert::true(file_exists($unrelated), 'The active log is never pruned');

        // Disabled logging writes nothing at all.
        $off = TestEnvironment::create(['logging' => ['enabled' => false]]);
        $off->tool('create_file', ['path' => 'silent.txt', 'content' => 'no logs please']);
        $offDir = (string) $off->config->get('logging.directory');
        Assert::false(file_exists($offDir . '/app.log'));
        Assert::false(file_exists($offDir . '/audit.log'));
    },

    'audit_trail_records_security_and_tool_events_without_secrets' => static function (): void {
        $env = TestEnvironment::create();
        $mcp = new TestMcp($env, $env->token);
        $env->put('.env', 'ENV_SECRET_VALUE_SHOULD_NOT_LEAK');
        $fakeToken = 'fake-token-that-must-never-be-logged-0123456789';

        // Successful mutations and reads with secrets in the arguments.
        $env->tool('create_file', ['path' => 'notes/a.txt', 'content' => 'AUDIT_SECRET_CONTENT_ONE']);
        $env->tool('append_file', ['path' => 'notes/a.txt', 'content' => 'AUDIT_SECRET_CONTENT_TWO']);
        $env->tool('replace_in_file', [
            'path' => 'notes/a.txt',
            'search' => 'AUDIT_SECRET_CONTENT_TWO',
            'replace' => 'AUDIT_SECRET_NEW_TEXT',
        ]);
        $env->tool('read_file', ['path' => 'notes/a.txt']);

        // Domain failure: missing file.
        $missing = $mcp->modern('tools/call', ['name' => 'read_file', 'arguments' => ['path' => 'does-not-exist.txt']], 1);
        Assert::true(test_json($missing)['result']['isError'] ?? false);

        // Security violations: denied path, traversal, bad credentials, bad origin.
        $denied = $mcp->modern('tools/call', ['name' => 'read_file', 'arguments' => ['path' => '.env']], 2);
        Assert::true(test_json($denied)['result']['isError'] ?? false);
        $traversal = $mcp->modern('tools/call', ['name' => 'read_file', 'arguments' => ['path' => '../../etc/passwd']], 3);
        Assert::true(test_json($traversal)['result']['isError'] ?? false);
        $unauthorized = $env->call('POST', '/mcp', [
            'token' => $fakeToken,
            'headers' => ['Content-Type' => 'application/json'],
            'body' => TestMcp::modernBody('server/discover'),
        ]);
        Assert::jsonError(401, $unauthorized, 1001);
        $noAuth = $env->call('POST', '/mcp', [
            'token' => false,
            'headers' => ['Content-Type' => 'application/json'],
            'body' => TestMcp::modernBody('server/discover'),
        ]);
        Assert::jsonError(401, $noAuth, 1001);
        $evilOrigin = $env->call('POST', '/mcp', [
            'headers' => ['Content-Type' => 'application/json', 'Origin' => 'https://evil.example'],
            'body' => TestMcp::modernBody('server/discover'),
        ]);
        Assert::jsonError(403, $evilOrigin, 1002);

        // Legacy session lifecycle events.
        $sessionId = $mcp->startSession('2025-11-25');
        $terminated = $env->call('DELETE', '/mcp', ['headers' => ['Mcp-Session-Id' => $sessionId]]);
        Assert::same(204, $terminated->status);

        $audit = $env->readLog('audit.log');
        $app = $env->readLog('app.log');
        Assert::true($audit !== '', 'Audit log is written');

        // Required event and field coverage.
        foreach ([
            '"event":"tool.call"',
            '"event":"file.mutation"',
            '"event":"security.violation"',
            '"event":"auth.failure"',
            '"event":"session.created"',
            '"event":"session.terminated"',
            '"tool":"create_file"',
            '"tool":"replace_in_file"',
            '"tool":"read_file"',
            '"ok":true',
            '"ok":false',
            '"reason":"invalid_token"',
            '"reason":"missing_authorization"',
            '"type":"origin.rejected"',
            '"type":"path.denied"',
            '"action":"replace_in_file"',
            '"path":"notes/a.txt"',
            '"content":"[redacted ',
            '"search":"[redacted ',
            '"replace":"[redacted ',
            '"request_id":"',
            '"token_id":"full"',
        ] as $needle) {
            Assert::contains($needle, $audit);
        }
        Assert::contains('mcp.request', $app);
        Assert::contains('"method":"tools/call"', $app);

        // No secrets, tool arguments with content, or tokens anywhere in logs.
        $secrets = [
            'AUDIT_SECRET_CONTENT_ONE',
            'AUDIT_SECRET_CONTENT_TWO',
            'AUDIT_SECRET_OLD_TEXT',
            'AUDIT_SECRET_NEW_TEXT',
            'ENV_SECRET_VALUE_SHOULD_NOT_LEAK',
            $fakeToken,
            $env->token,
            'Bearer ' . $env->token,
        ];
        foreach ($secrets as $secret) {
            Assert::notContains($secret, $audit);
            Assert::notContains($secret, $app);
        }
        // Tool result payloads (file contents returned by read_file) are never logged.
        $env->tool('read_file', ['path' => 'notes/a.txt']);
        Assert::notContains('AUDIT_SECRET_NEW_TEXT', $env->readLog('audit.log'));
        Assert::notContains('AUDIT_SECRET_NEW_TEXT', $env->readLog('app.log'));

        // Both channels are strict JSON lines with the expected envelope.
        foreach (['audit.log' => $audit, 'app.log' => $app] as $channel => $raw) {
            foreach (explode("\n", trim($raw)) as $line) {
                $record = json_decode($line, true);
                Assert::true(is_array($record), $channel . ' must contain valid JSON lines');
                foreach (['timestamp', 'level', 'event', 'context'] as $key) {
                    Assert::true(array_key_exists($key, $record), $channel . ' record has ' . $key);
                }
                Assert::true(is_array($record['context']), $channel . ' context is an object');
            }
        }
        // Files stored on disk keep their content (only logs are redacted).
        Assert::same('AUDIT_SECRET_CONTENT_ONEAUDIT_SECRET_NEW_TEXT', $env->get('notes/a.txt'));
    },
];
