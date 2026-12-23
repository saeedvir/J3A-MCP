<?php

declare(strict_types=1);

use Assistant\Core\Config;
use Assistant\Core\Http\HttpResponse;

if (!function_exists('config_ui_extract_csrf')) {
    function config_ui_extract_csrf(HttpResponse $response, string $label = 'config_ui'): string
    {
        if (preg_match('~name="_csrf" value="([^"]+)"~', $response->body, $m) !== 1) {
            throw new TestFailure($label . ': CSRF hidden input not found in ' . substr($response->body, 0, 300));
        }
        return html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
}

if (!function_exists('config_ui_auth_cookie')) {
    function config_ui_auth_cookie(HttpResponse $response): string
    {
        $header = $response->header('set-cookie');
        if ($header === null || preg_match('~^assistant_config_admin=([^;]+)~', $header, $m) !== 1) {
            throw new TestFailure('Expected a signed config UI session cookie, got: ' . var_export($header, true));
        }
        return 'assistant_config_admin=' . $m[1];
    }
}

if (!function_exists('config_ui_get')) {
    /**
     * @param array<string, string> $headers
     */
    function config_ui_get(TestEnvironment $env, ?string $cookie = null, array $headers = [], string $path = '/config-mcp'): HttpResponse
    {
        if ($cookie !== null) {
            $headers['Cookie'] = $cookie;
        }
        return $env->call('GET', $path, [
            'token' => false,
            'headers' => $headers,
        ]);
    }
}

if (!function_exists('config_ui_post')) {
    /**
     * @param array<string, mixed> $fields
     * @param array<string, string> $headers
     */
    function config_ui_post(TestEnvironment $env, array $fields, array $headers = []): HttpResponse
    {
        if (!isset($headers['Content-Type']) && !isset($headers['content-type'])) {
            $headers['Content-Type'] = 'application/x-www-form-urlencoded';
        }
        return $env->call('POST', '/config-mcp', [
            'token' => false,
            'headers' => $headers,
            'body' => http_build_query($fields),
        ]);
    }
}

if (!function_exists('config_ui_textarea')) {
    function config_ui_textarea(HttpResponse $response): string
    {
        if (preg_match('~<textarea[^>]*>(.*?)</textarea>~s', $response->body, $m) !== 1) {
            throw new TestFailure('Config textarea not found in response');
        }
        return html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
}

if (!function_exists('config_ui_login')) {
    /**
     * Sign in through the real login form and return [response, cookie, panel csrf].
     *
     * @return array{0: HttpResponse, 1: string, 2: string}
     */
    function config_ui_login(TestEnvironment $env, string $password = 'admin', string $username = 'admin'): array
    {
        $page = config_ui_get($env);
        $loginCsrf = config_ui_extract_csrf($page, 'login page');
        $loginCookie = config_ui_auth_cookie($page);
        $login = config_ui_post($env, [
            'action' => 'login',
            '_csrf' => $loginCsrf,
            'username' => $username,
            'password' => $password,
        ], ['Cookie' => $loginCookie]);
        if ($login->status !== 200) {
            throw new TestFailure('Config UI login failed: HTTP ' . $login->status . ' ' . substr($login->body, 0, 300));
        }
        $cookie = config_ui_auth_cookie($login);
        $panel = config_ui_get($env, $cookie);
        if ($panel->status !== 200 || !str_contains($panel->body, '<textarea')) {
            throw new TestFailure('Authenticated config panel was not rendered');
        }
        return [$login, $cookie, config_ui_extract_csrf($panel, 'panel')];
    }
}

return [
    'config_ui_requires_login_and_warns_about_default_password' => static function (): void {
        $env = TestEnvironment::create();
        $original = (string) file_get_contents($env->configPath);

        $page = config_ui_get($env);
        Assert::same(200, $page->status);
        Assert::contains('text/html; charset=utf-8', (string) $page->header('content-type'));
        Assert::same('no-store, max-age=0', $page->header('cache-control'));
        Assert::same('no-cache', $page->header('pragma'));
        Assert::same('nosniff', $page->header('x-content-type-options'));
        Assert::same('DENY', $page->header('x-frame-options'));
        Assert::same('no-referrer', $page->header('referrer-policy'));
        Assert::contains('noindex', (string) $page->header('x-robots-tag'));
        $csp = (string) $page->header('content-security-policy');
        Assert::contains("default-src 'none'", $csp);
        Assert::contains("frame-ancestors 'none'", $csp);
        Assert::contains("form-action 'self'", $csp);
        Assert::contains('Administrator sign in', $page->body);
        Assert::contains('P3A - PHP AI Assistant MCP', $page->body, 'Project name is shown in the footer');
        Assert::contains('Developed by', $page->body);
        Assert::contains('https://azaran-code.ir', $page->body);
        Assert::contains('Azaran-code.ir', $page->body);
        Assert::contains('https://github.com/saeedvir/P3A-MCP', $page->body);
        Assert::contains('Security warning', $page->body);
        Assert::contains('<code>admin</code> / <code>admin</code>', $page->body, 'Login page warns about the default credentials');
        Assert::notContains('token_sha256', $page->body);
        Assert::notContains('mcp_test_', $page->body);
        Assert::notContains($env->token, $page->body, 'The MCP bearer token is never rendered');
        $loginCsrf = config_ui_extract_csrf($page, 'login page');
        $loginCookie = config_ui_auth_cookie($page);
        $nonce = substr($loginCookie, strlen('assistant_config_admin='));
        Assert::matches('/^[a-f0-9]{32}$/', $nonce, 'Anonymous page issues only an opaque login nonce cookie');
        Assert::same($loginCsrf, $nonce, 'Hidden login CSRF token matches the nonce cookie');
        $cookieHeader = (string) $page->header('set-cookie');
        Assert::contains('HttpOnly', $cookieHeader);
        Assert::contains('SameSite=Strict', $cookieHeader);
        Assert::contains('Secure', $cookieHeader);
        Assert::contains('Path=/', $cookieHeader);
        Assert::contains('Max-Age=1800', $cookieHeader);
        $sameCookiePage = config_ui_get($env, $loginCookie);
        Assert::same(200, $sameCookiePage->status);
        Assert::same(null, $sameCookiePage->header('set-cookie'), 'Existing login nonce cookie is reused');
        Assert::same($loginCsrf, config_ui_extract_csrf($sameCookiePage), 'Login CSRF token is stable for the cookie');

        // Trailing slash maps to the same route; unknown subpaths stay JSON 404s.
        Assert::same(200, config_ui_get($env, null, [], '/config-mcp/')->status);
        Assert::jsonError(404, $env->call('GET', '/config-mcp/unknown', ['token' => false]), 1007);

        // Unsupported method.
        $put = $env->call('PUT', '/config-mcp', ['token' => false]);
        Assert::same(405, $put->status);
        Assert::same('GET, POST', $put->header('allow'));
        Assert::contains('text/html', (string) $put->header('content-type'));

        // Anonymous POSTs to protected actions are rejected before any CSRF or write work.
        $anon = config_ui_post($env, [
            'action' => 'save_config',
            '_csrf' => 'invalid',
            'config' => '{"mutated":true}',
        ]);
        Assert::same(401, $anon->status);
        Assert::contains('Please sign in', $anon->body);
        Assert::same($original, file_get_contents($env->configPath), 'Anonymous POST cannot modify the config');
    },

    'config_ui_login_and_config_save_validate_before_replacing_the_file' => static function (): void {
        $env = TestEnvironment::create();
        $original = (string) file_get_contents($env->configPath);

        $page = config_ui_get($env);
        $loginCsrf = config_ui_extract_csrf($page, 'login page');
        $loginCookie = config_ui_auth_cookie($page);

        // Missing and malformed login CSRF tokens are rejected.
        $noCsrf = config_ui_post($env, ['action' => 'login', 'username' => 'admin', 'password' => 'admin'], ['Cookie' => $loginCookie]);
        Assert::same(403, $noCsrf->status);
        Assert::contains('Your sign-in form expired', $noCsrf->body);
        Assert::contains('config_ui.login_csrf_rejected', $env->readLog('audit.log'));

        $badCsrf = config_ui_post($env, [
            'action' => 'login',
            '_csrf' => '123.deadbeef.' . str_repeat('A', 43),
            'username' => 'admin',
            'password' => 'admin',
        ], ['Cookie' => $loginCookie]);
        Assert::same(403, $badCsrf->status);
        Assert::same(null, $badCsrf->header('set-cookie'), 'Valid nonce cookie is reused on CSRF failure');

        // A token from another browser (no matching nonce cookie) is rejected too.
        $noCookie = config_ui_post($env, [
            'action' => 'login',
            '_csrf' => $loginCsrf,
            'username' => 'admin',
            'password' => 'admin',
        ]);
        Assert::same(403, $noCookie->status);
        Assert::contains('Your sign-in form expired', $noCookie->body);
        $freshNonce = config_ui_auth_cookie($noCookie);
        Assert::matches('/^[a-f0-9]{32}$/', substr($freshNonce, strlen('assistant_config_admin=')), 'CSRF failure page issues a new nonce cookie');

        // Wrong credentials return 401 without a session cookie and without echoing the password.
        $wrongPassword = config_ui_post($env, [
            'action' => 'login',
            '_csrf' => $loginCsrf,
            'username' => 'admin',
            'password' => 'Not-The-Password-123!',
        ], ['Cookie' => $loginCookie]);
        Assert::same(401, $wrongPassword->status);
        Assert::contains('Invalid administrator credentials', $wrongPassword->body);
        Assert::same(null, $wrongPassword->header('set-cookie'));
        Assert::notContains('Not-The-Password-123!', $wrongPassword->body);

        $wrongUser = config_ui_post($env, [
            'action' => 'login',
            '_csrf' => $loginCsrf,
            'username' => 'root',
            'password' => 'admin',
        ], ['Cookie' => $loginCookie]);
        Assert::same(401, $wrongUser->status);
        Assert::same(null, $wrongUser->header('set-cookie'));
        Assert::contains('config_ui.login_failed', $env->readLog('audit.log'));

        // Default credentials admin / admin work.
        $login = config_ui_post($env, [
            'action' => 'login',
            '_csrf' => $loginCsrf,
            'username' => 'admin',
            'password' => 'admin',
        ], ['Cookie' => $loginCookie]);
        Assert::same(200, $login->status);
        Assert::contains('Signed in.', $login->body);
        Assert::contains('Security warning', $login->body, 'Authenticated panel also warns about the default password');
        Assert::contains('Configuration file', $login->body);
        Assert::same($original, config_ui_textarea($login), 'Raw config (with secrets) is shown only after login');
        $setCookie = (string) $login->header('set-cookie');
        Assert::contains('HttpOnly', $setCookie);
        Assert::contains('SameSite=Strict', $setCookie);
        Assert::contains('Secure', $setCookie);
        Assert::contains('Path=/', $setCookie);
        $cookie = config_ui_auth_cookie($login);
        $sessionId = substr($cookie, strlen('assistant_config_admin='));
        Assert::matches('/^[a-f0-9]{64}$/', $sessionId, 'Login replaces the nonce cookie with an opaque session id');
        Assert::false(hash_equals($loginCookie, $cookie), 'Session id differs from the login nonce');

        // Sessions live server-side under the protected cache directory, keyed by a hash.
        $sessionDir = (string) $env->config->get('storage.cache_directory') . '/config-ui-sessions';
        $sessionFiles = glob($sessionDir . '/*.json') ?: [];
        Assert::count(1, $sessionFiles);
        Assert::same(hash('sha256', $sessionId) . '.json', basename($sessionFiles[0]), 'Session file is named by the hash of the cookie id');
        $storedSession = (string) file_get_contents($sessionFiles[0]);
        Assert::notContains($sessionId, $storedSession, 'Plaintext session id is not stored');
        Assert::notContains('admin', $storedSession, 'No credentials are stored in the session file');
        $storedData = json_decode($storedSession, true, 8, JSON_THROW_ON_ERROR);
        Assert::matches('/^[a-f0-9]{32}$/', (string) ($storedData['csrf'] ?? ''));
        Assert::true(($storedData['expires_at'] ?? 0) > time() + 1700);

        $panel = config_ui_get($env, $cookie);
        Assert::same(200, $panel->status);
        Assert::contains('Configuration file', $panel->body);
        $sessionCsrf = config_ui_extract_csrf($panel, 'panel');
        Assert::same((string) $storedData['csrf'], $sessionCsrf, 'Panel CSRF token matches the server-side session');

        // Authenticated POST without a valid session CSRF token does nothing.
        $badSessionCsrf = config_ui_post($env, [
            'action' => 'save_config',
            '_csrf' => str_repeat('0', 32),
            'config' => '{"changed":true}',
        ], ['Cookie' => $cookie]);
        Assert::same(403, $badSessionCsrf->status);
        Assert::same($original, file_get_contents($env->configPath));
        Assert::contains('config_ui.csrf_rejected', $env->readLog('audit.log'));

        // Malformed JSON is rejected on a temporary copy, never touching the real file.
        $malformed = config_ui_post($env, [
            'action' => 'save_config',
            '_csrf' => $sessionCsrf,
            'config' => '{"app": ',
        ], ['Cookie' => $cookie]);
        Assert::same(422, $malformed->status);
        Assert::contains('not valid JSON', $malformed->body);
        Assert::same($original, file_get_contents($env->configPath));

        // Structurally valid JSON that fails Config validation is also rejected.
        $decoded = json_decode($original, true, 64, JSON_THROW_ON_ERROR);
        $decoded['mcp']['max_request_bytes'] = 10;
        $invalid = config_ui_post($env, [
            'action' => 'save_config',
            '_csrf' => $sessionCsrf,
            'config' => json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        ], ['Cookie' => $cookie]);
        Assert::same(422, $invalid->status);
        Assert::contains('mcp.max_request_bytes', $invalid->body);
        Assert::same($original, file_get_contents($env->configPath));
        Assert::same([], glob($env->root . '/assistant-config-*') ?: [], 'No temporary files are left behind on failure');

        // Missing config field.
        $missing = config_ui_post($env, [
            'action' => 'save_config',
            '_csrf' => $sessionCsrf,
        ], ['Cookie' => $cookie]);
        Assert::same(422, $missing->status);
        Assert::contains('Missing configuration content', $missing->body);

        // Plaintext admin.password_hash is rejected by Config validation.
        $plaintextAdmin = $decoded;
        $plaintextAdmin['mcp']['max_request_bytes'] = 2_097_152;
        $plaintextAdmin['admin'] = ['password_hash' => 'not-a-hash'];
        $rejectedHash = config_ui_post($env, [
            'action' => 'save_config',
            '_csrf' => $sessionCsrf,
            'config' => json_encode($plaintextAdmin, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        ], ['Cookie' => $cookie]);
        Assert::same(422, $rejectedHash->status);
        Assert::contains('admin.password_hash', $rejectedHash->body);
        Assert::same($original, file_get_contents($env->configPath));

        // A valid save persists the new file and escapes submitted content when re-rendered.
        $valid = $decoded;
        $valid['mcp']['max_request_bytes'] = 2_097_152;
        $valid['app']['name'] = 'Config UI Updated';
        $valid['mcp']['instructions'] = 'Updated <script>alert(1)</script> & "quotes"';
        $validJson = json_encode($valid, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $saved = config_ui_post($env, [
            'action' => 'save_config',
            '_csrf' => $sessionCsrf,
            'config' => $validJson,
        ], ['Cookie' => $cookie]);
        Assert::same(200, $saved->status);
        Assert::contains('Configuration saved.', $saved->body);
        Assert::notContains('<script>alert(1)</script>', $saved->body, 'Config content is HTML-escaped in the editor');
        Assert::contains('&lt;script&gt;alert(1)&lt;/script&gt;', $saved->body);
        Assert::same($valid, json_decode((string) file_get_contents($env->configPath), true, 64, JSON_THROW_ON_ERROR));
        Assert::same('Config UI Updated', Config::load($env->configPath, $env->root)->get('app.name'));
        Assert::same([], glob($env->root . '/assistant-config-*') ?: []);

        // Changing admin.password_hash in the raw editor revokes the current session.
        $rawHash = $valid;
        $rawHash['admin'] = ['password_hash' => password_hash('RawEditorPass123!', PASSWORD_DEFAULT)];
        $rawSave = config_ui_post($env, [
            'action' => 'save_config',
            '_csrf' => $sessionCsrf,
            'config' => json_encode($rawHash, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        ], ['Cookie' => $cookie]);
        Assert::same(200, $rawSave->status);
        Assert::contains('Configuration saved. The administrator password changed; please sign in again.', $rawSave->body);
        Assert::contains('Administrator sign in', $rawSave->body);
        $revokedCookie = config_ui_auth_cookie($rawSave);
        Assert::matches(
            '/^[a-f0-9]{32}$/',
            substr($revokedCookie, strlen('assistant_config_admin=')),
            'Password-change sign-in page replaces the session cookie with a fresh login nonce'
        );
        Assert::same([], glob($sessionDir . '/*.json') ?: [], 'Changing the password destroys the existing session file');
        $staleSession = config_ui_post($env, [
            'action' => 'save_config',
            '_csrf' => $sessionCsrf,
            'config' => $validJson,
        ], ['Cookie' => $cookie]);
        Assert::same(401, $staleSession->status);
        Assert::contains('Please sign in', $staleSession->body);

        // Audit log records state changes without file contents, hashes or credentials.
        $audit = $env->readLog('audit.log');
        Assert::contains('config_ui.login_success', $audit);
        Assert::contains('config_ui.config_save_failed', $audit);
        Assert::contains('config_ui.config_saved', $audit);
        Assert::contains('config_ui.session_revoked', $audit);
        Assert::notContains('Not-The-Password-123!', $audit);
        Assert::notContains('RawEditorPass123!', $audit);
        Assert::notContains((string) $rawHash['admin']['password_hash'], $audit);
        Assert::notContains('Updated <script>', $audit);
        Assert::notContains((string) $valid['auth']['tokens'][0]['token_sha256'], $audit);
    },

    'config_ui_change_password_hashes_revokes_sessions_and_removes_warning' => static function (): void {
        $env = TestEnvironment::create();
        [$login, $cookie, $csrf] = config_ui_login($env);
        Assert::contains('Security warning', $login->body);
        $original = (string) file_get_contents($env->configPath);

        $wrongCurrent = config_ui_post($env, [
            'action' => 'change_password',
            '_csrf' => $csrf,
            'current_password' => 'definitely-wrong',
            'new_password' => 'N3w-S3cure-Pass!',
            'confirm_password' => 'N3w-S3cure-Pass!',
        ], ['Cookie' => $cookie]);
        Assert::same(422, $wrongCurrent->status);
        Assert::contains('Current password is incorrect', $wrongCurrent->body);
        Assert::same($original, file_get_contents($env->configPath));

        foreach ([
            ['N3w-S3cure-Pass!', 'Different-Pass-123!', 'do not match'],
            ['short', 'short', 'between 8 and 72 bytes'],
            ['admin', 'admin', 'between 8 and 72 bytes'],
        ] as [$new, $confirm, $error]) {
            $rejected = config_ui_post($env, [
                'action' => 'change_password',
                '_csrf' => $csrf,
                'current_password' => 'admin',
                'new_password' => $new,
                'confirm_password' => $confirm,
            ], ['Cookie' => $cookie]);
            Assert::same(422, $rejected->status, 'Rejected password: ' . $error);
            Assert::contains($error, $rejected->body);
            Assert::same($original, file_get_contents($env->configPath));
        }

        $newPassword = 'N3w-S3cure-Pass!';
        $changed = config_ui_post($env, [
            'action' => 'change_password',
            '_csrf' => $csrf,
            'current_password' => 'admin',
            'new_password' => $newPassword,
            'confirm_password' => $newPassword,
        ], ['Cookie' => $cookie]);
        Assert::same(200, $changed->status);
        Assert::contains('Administrator password changed.', $changed->body);
        Assert::notContains('Security warning', $changed->body, 'Warning disappears once a custom password is active');
        $newCookie = config_ui_auth_cookie($changed);

        $raw = (string) file_get_contents($env->configPath);
        $data = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        $hash = $data['admin']['password_hash'] ?? null;
        Assert::true(is_string($hash) && $hash !== '', 'Password hash is stored in the config file');
        Assert::true(password_verify($newPassword, $hash), 'Stored value verifies the new password');
        Assert::true(password_get_info($hash)['algoName'] !== 'unknown', 'Stored value is a password_hash() digest');
        Assert::notContains($newPassword, $raw, 'Plaintext password is never written to the config file');

        $loaded = Config::load($env->configPath, $env->root);
        Assert::same($hash, $loaded->get('admin.password_hash'));
        Assert::same($data['auth'], $loaded->get('auth'), 'Other auth configuration is unchanged');

        // Sessions signed with the previous password hash no longer authenticate.
        $stale = config_ui_post($env, [
            'action' => 'save_config',
            '_csrf' => $csrf,
            'config' => json_encode($data, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        ], ['Cookie' => $cookie]);
        Assert::same(401, $stale->status);
        Assert::contains('Please sign in', $stale->body);

        // The new session works.
        $newPanel = config_ui_get($env, $newCookie);
        Assert::same(200, $newPanel->status);
        Assert::contains('Configuration file', $newPanel->body);
        Assert::notContains('Security warning', $newPanel->body);

        // Signing out destroys the server-side session and replaces it with a fresh login nonce.
        $logout = config_ui_post($env, [
            'action' => 'logout',
            '_csrf' => config_ui_extract_csrf($newPanel, 'new panel'),
        ], ['Cookie' => $newCookie]);
        Assert::same(200, $logout->status);
        Assert::contains('You have been signed out.', $logout->body);
        $logoutCookie = config_ui_auth_cookie($logout);
        $logoutNonce = substr($logoutCookie, strlen('assistant_config_admin='));
        Assert::matches('/^[a-f0-9]{32}$/', $logoutNonce, 'Logout replaces the session cookie with a fresh login nonce');
        Assert::same($logoutNonce, config_ui_extract_csrf($logout, 'logout page'), 'Logout page is immediately ready to sign in again');
        $sessionDir = (string) $env->config->get('storage.cache_directory') . '/config-ui-sessions';
        Assert::same([], glob($sessionDir . '/*.json') ?: [], 'Logout removes the session file');
        $replayed = config_ui_get($env, $newCookie);
        Assert::same(200, $replayed->status);
        Assert::contains('Administrator sign in', $replayed->body, 'A logged-out session id no longer opens the panel');
        Assert::notContains('Configuration file', $replayed->body);

        // A fresh login page no longer carries the default-password warning.
        $freshPage = config_ui_get($env);
        Assert::same(200, $freshPage->status);
        Assert::notContains('Security warning', $freshPage->body);
        $freshLoginCsrf = config_ui_extract_csrf($freshPage, 'login page after change');
        $freshLoginCookie = config_ui_auth_cookie($freshPage);

        $oldLogin = config_ui_post($env, [
            'action' => 'login',
            '_csrf' => $freshLoginCsrf,
            'username' => 'admin',
            'password' => 'admin',
        ], ['Cookie' => $freshLoginCookie]);
        Assert::same(401, $oldLogin->status);
        Assert::same(null, $oldLogin->header('set-cookie'));

        $newLogin = config_ui_post($env, [
            'action' => 'login',
            '_csrf' => $freshLoginCsrf,
            'username' => 'admin',
            'password' => $newPassword,
        ], ['Cookie' => $freshLoginCookie]);
        Assert::same(200, $newLogin->status);
        Assert::contains('Configuration file', $newLogin->body);
        Assert::notContains('Security warning', $newLogin->body);
        Assert::notContains($newPassword, $newLogin->body);
        $finalCookie = config_ui_auth_cookie($newLogin);
        Assert::matches(
            '/^[a-f0-9]{64}$/',
            substr($finalCookie, strlen('assistant_config_admin=')),
            'Successful login after password change creates a new server-side session'
        );

        $audit = $env->readLog('audit.log');
        Assert::contains('config_ui.password_change_failed', $audit);
        Assert::contains('config_ui.password_changed', $audit);
        Assert::notContains($newPassword, $audit);
        Assert::notContains($hash, $audit);
    },

    'config_ui_enforces_https_hosts_and_login_rate_limit' => static function (): void {
        // HTTPS requirement applies to the admin UI too.
        $httpsEnv = TestEnvironment::create(['security' => ['require_https' => true]]);
        $insecure = $httpsEnv->call('GET', '/config-mcp', ['token' => false, 'secure' => false]);
        Assert::same(403, $insecure->status);
        Assert::contains('text/html', (string) $insecure->header('content-type'));
        Assert::contains('HTTPS is required', $insecure->body);
        Assert::notContains('Administrator sign in', $insecure->body);
        Assert::contains('https.required', $httpsEnv->readLog('audit.log'));
        Assert::same(200, $httpsEnv->call('GET', '/config-mcp', ['token' => false, 'secure' => true])->status);

        // Host allow-list applies; an Origin header does not block the UI (CSRF tokens protect writes).
        $hostEnv = TestEnvironment::create(['security' => ['allowed_hosts' => ['admin.example.com']]]);
        $missingHost = config_ui_get($hostEnv);
        Assert::same(400, $missingHost->status);
        Assert::contains('Host header is required', $missingHost->body);
        $wrongHost = config_ui_get($hostEnv, null, ['Host' => 'evil.example.com']);
        Assert::same(403, $wrongHost->status);
        Assert::contains('Host is not allowed', $wrongHost->body);
        Assert::contains('host.rejected', $hostEnv->readLog('audit.log'));
        $rightHost = config_ui_get($hostEnv, null, ['Host' => 'ADMIN.EXAMPLE.COM', 'Origin' => 'https://evil.example']);
        Assert::same(200, $rightHost->status);
        Assert::contains('Administrator sign in', $rightHost->body);

        // Repeated failed sign-ins are throttled per client IP.
        $limitEnv = TestEnvironment::create([
            'rate_limit' => ['enabled' => true, 'max_requests' => 2, 'window_seconds' => 60],
        ]);
        $page = config_ui_get($limitEnv);
        $csrf = config_ui_extract_csrf($page, 'rate-limited login page');
        $limitCookie = config_ui_auth_cookie($page);
        foreach (['wrong-one', 'wrong-two'] as $password) {
            $failed = config_ui_post($limitEnv, [
                'action' => 'login',
                '_csrf' => $csrf,
                'username' => 'admin',
                'password' => $password,
            ], ['Cookie' => $limitCookie]);
            Assert::same(401, $failed->status);
        }
        $blocked = config_ui_post($limitEnv, [
            'action' => 'login',
            '_csrf' => $csrf,
            'username' => 'admin',
            'password' => 'admin',
        ], ['Cookie' => $limitCookie]);
        Assert::same(429, $blocked->status);
        Assert::contains('Too many attempts', $blocked->body);
        $retryAfter = (string) $blocked->header('retry-after');
        Assert::true($retryAfter !== '' && ctype_digit($retryAfter) && (int) $retryAfter >= 1 && (int) $retryAfter <= 60);
        Assert::same(null, $blocked->header('set-cookie'));
        Assert::contains('config_ui.login_rate_limited', $limitEnv->readLog('audit.log'));
        Assert::notContains('wrong-one', $limitEnv->readLog('audit.log'));
    },

    'config_ui_save_preserves_environment_placeholders_in_raw_file' => static function (): void {
        $env = TestEnvironment::create();
        $data = json_decode((string) file_get_contents($env->configPath), true, 64, JSON_THROW_ON_ERROR);
        $data['app']['name'] = '${ENV:P3A_CONFIGUI_TEST_NAME}';
        $encoded = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        file_put_contents($env->configPath, $encoded);

        putenv('P3A_CONFIGUI_TEST_NAME=Resolved For Display Only');
        try {
            // Config resolution sees the env value, so the page title uses it...
            $page = config_ui_get($env);
            Assert::same(200, $page->status);
            Assert::contains('Resolved For Display Only', $page->body);

            // ...but the editor textarea still shows the raw placeholder.
            [$login, $cookie, $csrf] = config_ui_login($env);
            $panel = config_ui_get($env, $cookie);
            $textarea = config_ui_textarea($panel);
            Assert::contains('${ENV:P3A_CONFIGUI_TEST_NAME}', $textarea);
            Assert::notContains('Resolved For Display Only', $textarea, 'Editor shows raw config, not interpolated secrets');

            $save = config_ui_post($env, [
                'action' => 'save_config',
                '_csrf' => $csrf,
                'config' => $textarea,
            ], ['Cookie' => $cookie]);
            Assert::same(200, $save->status);
            Assert::contains('Configuration saved.', $save->body);

            $raw = (string) file_get_contents($env->configPath);
            Assert::contains('${ENV:P3A_CONFIGUI_TEST_NAME}', $raw, 'Placeholder is preserved in the raw file');
            Assert::notContains('Resolved For Display Only', $raw, 'Resolved secret is never written back to the config');
            Assert::same('Resolved For Display Only', Config::load($env->configPath, $env->root)->get('app.name'));
        } finally {
            putenv('P3A_CONFIGUI_TEST_NAME');
        }
    },
];
