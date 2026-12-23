<?php

declare(strict_types=1);

namespace Assistant\ConfigUi;

use Assistant\Core\Config;
use Assistant\Core\Http\HttpRequest;
use Assistant\Core\Http\HttpResponse;
use Assistant\Exception\ConfigException;
use Assistant\Exception\HttpException;
use Assistant\Exception\RateLimitException;
use Assistant\Logging\AuditLogger;
use Assistant\Logging\Logger;
use Assistant\Security\RateLimiter;
use Assistant\Security\SecurityValidator;

/**
 * Web administration UI served at /config-mcp.
 *
 * Authenticated with the admin username/password (default admin/admin, stored
 * as a password_hash in admin.password_hash). The default password is accepted
 * only so the owner can log in to change it; the panel shows a persistent
 * warning until it is changed. Sessions are random server-side records under
 * the protected cache directory, login and state-changing forms are protected
 * by CSRF tokens, and every configuration write is validated before touching
 * the real file.
 */
final class ConfigUiController
{
    private const COOKIE = 'assistant_config_admin';
    private const SESSION_TTL = AdminSessionStore::TTL_SECONDS;
    private const PROJECT_NAME = 'P3A - PHP AI Assistant MCP';
    private const DEVELOPER_NAME = 'Azaran-code.ir';
    private const DEVELOPER_URL = 'https://azaran-code.ir';
    private const REPOSITORY_URL = 'https://github.com/saeedvir/P3A-MCP';

    private readonly ConfigFileManager $files;
    private readonly AdminSessionStore $sessions;

    public function __construct(
        private readonly Config $config,
        private readonly SecurityValidator $security,
        private readonly RateLimiter $rateLimiter,
        private readonly AuditLogger $audit,
        private readonly Logger $logger,
    ) {
        $this->files = new ConfigFileManager($config);
        $this->sessions = new AdminSessionStore($config);
    }

    public function handle(HttpRequest $request, string $basePath = '/'): HttpResponse
    {
        try {
            $this->security->validateHostAndHttps($request);
        } catch (HttpException $e) {
            return $this->errorPage($e->status, 'Request blocked', $e->getMessage());
        }

        if (!in_array($request->method, ['GET', 'POST'], true)) {
            return $this->errorPage(405, 'Method not allowed', 'Use GET or POST.')
                ->withHeader('Allow', 'GET, POST');
        }

        try {
            $fresh = $this->files->freshConfig();
        } catch (\Throwable $e) {
            $this->logError('config_ui.config_load_failed', $e);
            return $this->errorPage(500, 'Configuration error', 'The configuration file could not be loaded. Check the server logs.');
        }

        $passwordHash = (string) $fresh->get('admin.password_hash', '');
        $session = $this->session($request, $passwordHash);

        try {
            if ($request->method === 'GET') {
                if ($session === null) {
                    return $this->loginPage($request, $fresh, $basePath, null, null, 200);
                }
                return $this->renderPanel($fresh, $session, $this->files->raw(), null, null, 200, $basePath);
            }
            return $this->handlePost($request, $basePath, $fresh, $passwordHash, $session);
        } catch (\Throwable $e) {
            $this->logError('config_ui.request_failed', $e);
            return $this->errorPage(500, 'Request failed', 'The request could not be completed. Check the server logs.');
        }
    }

    /**
     * @param array<string, mixed> $post
     */
    private function handlePost(HttpRequest $request, string $basePath, Config $fresh, string $passwordHash, ?array $session): HttpResponse
    {
        $maxBody = max(ConfigFileManager::MAX_CONFIG_BYTES + 65_536, (int) $fresh->get('mcp.max_request_bytes', 2_097_152));
        if (strlen($request->body) > $maxBody) {
            return $this->errorPage(413, 'Request too large', 'The submitted form is too large.');
        }

        $post = [];
        parse_str($request->body, $post);
        $action = is_string($post['action'] ?? null) ? $post['action'] : '';

        if ($action === 'login') {
            return $this->handleLogin($request, $basePath, $fresh, $passwordHash, $post, $session);
        }
        if ($session === null) {
            return $this->loginPage($request, $fresh, $basePath, null, 'Please sign in to manage the configuration.', 401, true);
        }
        if (!$this->csrfValid($session, $post['_csrf'] ?? null)) {
            $this->audit->securityViolation('config_ui.csrf_rejected', ['ip' => $this->security->clientIp($request)]);
            return $this->errorPage(403, 'Request rejected', 'The security token is invalid or expired. Reload the page and try again.');
        }

        return match ($action) {
            'logout' => $this->handleLogout($request, $basePath, $fresh, $session),
            'save_config' => $this->handleSaveConfig($request, $basePath, $fresh, $session, $post),
            'change_password' => $this->handleChangePassword($request, $basePath, $fresh, $session, $post),
            default => $this->errorPage(400, 'Unknown action', 'The requested action is not supported.'),
        };
    }

    /**
     * @param array<string, mixed> $post
     * @param array{id: string, csrf: string, expires_at: int}|null $existingSession
     */
    private function handleLogin(
        HttpRequest $request,
        string $basePath,
        Config $fresh,
        string $passwordHash,
        array $post,
        ?array $existingSession,
    ): HttpResponse {
        $ip = $this->security->clientIp($request);
        if (!$this->loginCsrfValid($request, $post['_csrf'] ?? null)) {
            $this->audit->securityViolation('config_ui.login_csrf_rejected', ['ip' => $ip]);
            $username = is_string($post['username'] ?? null) ? $post['username'] : null;
            return $this->loginPage($request, $fresh, $basePath, $username, 'Your sign-in form expired. Please try again.', 403, true);
        }

        try {
            $this->rateLimiter->consume('config_ui_login:' . $ip);
        } catch (RateLimitException $e) {
            $this->audit->record('config_ui.login_rate_limited', ['ip' => $ip], 'warning');
            return $this->errorPage(429, 'Too many attempts', $e->getMessage())
                ->withHeader('Retry-After', (string) $e->retryAfter);
        }

        $username = is_string($post['username'] ?? null) ? $post['username'] : '';
        $password = is_string($post['password'] ?? null) ? $post['password'] : '';
        $hash = (string) $fresh->get('admin.password_hash', '');
        if (!$this->files->verifyCredentials($username, $password, $hash)) {
            $this->audit->record('config_ui.login_failed', ['ip' => $ip], 'warning');
            return $this->loginPage($request, $fresh, $basePath, $username, 'Invalid administrator credentials.', 401, true);
        }

        if ($existingSession !== null) {
            $this->sessions->destroy($existingSession['id']);
        }
        $this->audit->record('config_ui.login_success', ['ip' => $ip]);
        $session = $this->sessions->create($passwordHash);
        return $this->renderPanel(
            $fresh,
            $session,
            $this->files->raw(),
            'Signed in.',
            null,
            200,
            $basePath,
            $this->cookieHeader($session['id'], $fresh, $request)
        );
    }

    /**
     * @param array{id: string, csrf: string, expires_at: int} $session
     */
    private function handleLogout(HttpRequest $request, string $basePath, Config $fresh, array $session): HttpResponse
    {
        $this->sessions->destroy($session['id']);
        $this->audit->record('config_ui.logout', ['ip' => $this->security->clientIp($request)]);
        // The request carried a session id (64 hex), so loginPage() replaces it
        // with a fresh anonymous login nonce cookie on the returned sign-in page.
        return $this->loginPage($request, $fresh, $basePath, null, 'You have been signed out.', 200);
    }

    /**
     * @param array{id: string, csrf: string, expires_at: int} $session
     * @param array<string, mixed> $post
     */
    private function handleSaveConfig(HttpRequest $request, string $basePath, Config $fresh, array $session, array $post): HttpResponse
    {
        $ip = $this->security->clientIp($request);
        $rawInput = $post['config'] ?? null;
        if (!is_string($rawInput)) {
            return $this->renderPanel($fresh, $session, $this->files->raw(), null, 'Missing configuration content.', 422, $basePath);
        }
        try {
            $this->files->saveRaw($rawInput);
        } catch (ConfigException $e) {
            $this->audit->record('config_ui.config_save_failed', ['ip' => $ip], 'warning');
            return $this->renderPanel($fresh, $session, $rawInput, null, $e->getMessage(), 422, $basePath);
        }

        $newFresh = $this->files->freshConfig();
        $this->audit->record('config_ui.config_saved', ['ip' => $ip]);
        if ((string) $fresh->get('admin.password_hash', '') !== (string) $newFresh->get('admin.password_hash', '')) {
            $this->sessions->destroy($session['id']);
            $this->audit->record('config_ui.session_revoked', ['reason' => 'admin_password_changed']);
            return $this->loginPage(
                $request,
                $newFresh,
                $basePath,
                null,
                'Configuration saved. The administrator password changed; please sign in again.',
                200
            );
        }
        return $this->renderPanel($newFresh, $session, $this->files->raw(), 'Configuration saved.', null, 200, $basePath);
    }

    /**
     * @param array{id: string, csrf: string, expires_at: int} $session
     * @param array<string, mixed> $post
     */
    private function handleChangePassword(HttpRequest $request, string $basePath, Config $fresh, array $session, array $post): HttpResponse
    {
        $ip = $this->security->clientIp($request);
        $current = is_string($post['current_password'] ?? null) ? $post['current_password'] : '';
        $new = is_string($post['new_password'] ?? null) ? $post['new_password'] : '';
        $confirm = is_string($post['confirm_password'] ?? null) ? $post['confirm_password'] : '';

        $hash = (string) $fresh->get('admin.password_hash', '');
        if (!$this->files->verifyCredentials(ConfigFileManager::DEFAULT_USERNAME, $current, $hash)) {
            $this->audit->record('config_ui.password_change_failed', ['ip' => $ip, 'reason' => 'current_password'], 'warning');
            return $this->renderPanel($fresh, $session, $this->files->raw(), null, 'Current password is incorrect.', 422, $basePath);
        }

        try {
            if ($new !== $confirm) {
                throw new ConfigException('The new password and confirmation do not match.');
            }
            ConfigFileManager::validateNewPassword($new);
            if (hash_equals($current, $new)) {
                throw new ConfigException('The new password must be different from the current password.');
            }
            $newHash = $this->files->hashPassword($new);
            $this->files->updatePasswordHash($newHash);
        } catch (ConfigException $e) {
            $this->audit->record('config_ui.password_change_failed', ['ip' => $ip, 'reason' => 'validation'], 'warning');
            return $this->renderPanel($fresh, $session, $this->files->raw(), null, $e->getMessage(), 422, $basePath);
        }

        $this->sessions->destroy($session['id']);
        $newFresh = $this->files->freshConfig();
        $newHash = (string) $newFresh->get('admin.password_hash', '');
        $newSession = $this->sessions->create($newHash);
        $this->audit->record('config_ui.password_changed', ['ip' => $ip]);
        return $this->renderPanel(
            $newFresh,
            $newSession,
            $this->files->raw(),
            'Administrator password changed.',
            null,
            200,
            $basePath,
            $this->cookieHeader($newSession['id'], $newFresh, $request)
        );
    }

    // ------------------------------------------------------------------
    // Session cookie and CSRF
    // ------------------------------------------------------------------

    /**
     * @return array{id: string, csrf: string, expires_at: int}|null
     */
    private function session(HttpRequest $request, string $passwordHash): ?array
    {
        $value = $this->cookie($request, self::COOKIE);
        if ($value === null || strlen($value) > 128) {
            return null;
        }
        return $this->sessions->load($value, $passwordHash);
    }

    /**
     * @param array{id: string, csrf: string, expires_at: int} $session
     */
    private function csrfValid(array $session, mixed $token): bool
    {
        return is_string($token) && hash_equals($session['csrf'], $token);
    }

    private function loginCsrfValid(HttpRequest $request, mixed $token): bool
    {
        if (!is_string($token) || preg_match('/^[a-f0-9]{32}$/', $token) !== 1) {
            return false;
        }
        $cookie = $this->cookie($request, self::COOKIE);
        return $cookie !== null
            && preg_match('/^[a-f0-9]{32}$/', $cookie) === 1
            && hash_equals($cookie, $token);
    }

    private function cookieHeader(string $value, Config $fresh, HttpRequest $request, int $maxAge = self::SESSION_TTL): string
    {
        return self::COOKIE . '=' . $value
            . '; Path=/; Max-Age=' . $maxAge . '; HttpOnly; SameSite=Strict'
            . ($this->cookieSecure($fresh, $request) ? '; Secure' : '');
    }

    private function cookieSecure(Config $fresh, HttpRequest $request): bool
    {
        return $this->security->isSecure($request) || $fresh->get('security.require_https') === true;
    }

    private function cookie(HttpRequest $request, string $name): ?string
    {
        $header = $request->header('cookie');
        if ($header === null || $header === '') {
            return null;
        }
        foreach (explode(';', $header) as $pair) {
            $pos = strpos($pair, '=');
            if ($pos === false) {
                continue;
            }
            if (trim(substr($pair, 0, $pos)) === $name) {
                $value = trim(substr($pair, $pos + 1));
                return $value === '' ? null : $value;
            }
        }
        return null;
    }

    // ------------------------------------------------------------------
    // HTML rendering
    // ------------------------------------------------------------------

    /**
     * @param array{id: string, csrf: string, expires_at: int} $session
     */
    private function renderPanel(
        Config $fresh,
        array $session,
        string $configText,
        ?string $notice,
        ?string $error,
        int $status,
        string $basePath,
        ?string $cookieHeader = null,
    ): HttpResponse {
        $action = $this->e($this->configUrl($basePath));
        $csrf = $this->e($session['csrf']);
        $defaultPassword = ConfigFileManager::isDefaultPassword((string) $fresh->get('admin.password_hash', ''));
        $appName = $this->e((string) $fresh->get('app.name', self::PROJECT_NAME));

        $banner = '';
        if ($defaultPassword) {
            $banner .= '<div class="warning" role="alert"><strong>Security warning:</strong> the administrator password is still the default '
                . '(<code>admin</code> / <code>admin</code>). Change it now in the password section below. '
                . 'Anyone who can reach <code>/config-mcp</code> can otherwise read and rewrite the entire configuration file.</div>';
        }
        if ($notice !== null) {
            $banner .= '<div class="notice" role="status">' . $this->e($notice) . '</div>';
        }
        if ($error !== null) {
            $banner .= '<div class="error" role="alert">' . $this->e($error) . '</div>';
        }

        $content = '<header class="top"><div><h1>Config MCP</h1><p class="muted">Signed in as <strong>admin</strong> &middot; '
            . $appName . '</p></div>'
            . '<form method="post" action="' . $action . '" class="inline">'
            . '<input type="hidden" name="action" value="logout">'
            . '<input type="hidden" name="_csrf" value="' . $csrf . '">'
            . '<button type="submit" class="secondary">Sign out</button>'
            . '</form></header>'
            . $banner
            . '<section class="card">'
            . '<h2>Configuration file</h2>'
            . '<p class="muted">Editing <code>' . $this->e($fresh->configPath()) . '</code>. The submitted JSON is validated on a temporary copy before the real file is replaced; invalid changes are rejected and nothing is saved. '
            . 'Secrets in this file are visible to the signed-in administrator.</p>'
            . '<form method="post" action="' . $action . '">'
            . '<input type="hidden" name="action" value="save_config">'
            . '<input type="hidden" name="_csrf" value="' . $csrf . '">'
            . '<label for="config">Raw JSON configuration</label>'
            . '<textarea id="config" name="config" rows="28" spellcheck="false" autocapitalize="off" autocomplete="off">' . $this->e($configText) . '</textarea>'
            . '<button type="submit">Save configuration</button>'
            . '</form>'
            . '</section>'
            . '<section class="card">'
            . '<h2>Change administrator password</h2>'
            . '<p class="muted">The password is stored in the configuration file as a one-way hash (<code>admin.password_hash</code>). '
            . 'Minimum 8 bytes. Changing it signs out all existing admin sessions.</p>'
            . '<form method="post" action="' . $action . '">'
            . '<input type="hidden" name="action" value="change_password">'
            . '<input type="hidden" name="_csrf" value="' . $csrf . '">'
            . '<label for="current_password">Current password</label>'
            . '<input id="current_password" name="current_password" type="password" maxlength="200" required autocomplete="current-password">'
            . '<label for="new_password">New password</label>'
            . '<input id="new_password" name="new_password" type="password" minlength="8" maxlength="72" required autocomplete="new-password">'
            . '<label for="confirm_password">Confirm new password</label>'
            . '<input id="confirm_password" name="confirm_password" type="password" minlength="8" maxlength="72" required autocomplete="new-password">'
            . '<button type="submit">Change password</button>'
            . '</form>'
            . '</section>';

        return $this->html($status, $this->layout($fresh, 'Config MCP', $content), $cookieHeader);
    }

    private function loginPage(
        HttpRequest $request,
        Config $fresh,
        string $basePath,
        ?string $username,
        ?string $message,
        int $status,
        bool $messageIsError = false,
    ): HttpResponse {
        $cookie = $this->cookie($request, self::COOKIE);
        if ($cookie !== null && preg_match('/^[a-f0-9]{32}$/', $cookie) === 1) {
            $nonce = $cookie;
            $cookieHeader = null;
        } else {
            $nonce = bin2hex(random_bytes(16));
            $cookieHeader = $this->cookieHeader($nonce, $fresh, $request);
        }
        return $this->renderLogin($fresh, $username, $message, $status, $basePath, $nonce, $cookieHeader, $messageIsError);
    }

    private function renderLogin(
        Config $fresh,
        ?string $username,
        ?string $message,
        int $status,
        string $basePath,
        string $loginCsrf,
        ?string $cookieHeader = null,
        bool $messageIsError = false,
    ): HttpResponse {
        $action = $this->e($this->configUrl($basePath));
        $csrf = $this->e($loginCsrf);
        $usernameValue = $this->e($username ?? ConfigFileManager::DEFAULT_USERNAME);
        $banner = '';
        if (ConfigFileManager::isDefaultPassword((string) $fresh->get('admin.password_hash', ''))) {
            $banner .= '<div class="warning" role="alert"><strong>Security warning:</strong> the default administrator password '
                . '(<code>admin</code> / <code>admin</code>) is still active. Sign in and change it immediately.</div>';
        }
        if ($message !== null) {
            $class = $messageIsError ? 'error' : 'notice';
            $role = $messageIsError ? 'alert' : 'status';
            $banner .= '<div class="' . $class . '" role="' . $role . '">' . $this->e($message) . '</div>';
        }

        $content = '<header class="top"><div><h1>Config MCP</h1><p class="muted">Administrator sign in</p></div></header>'
            . $banner
            . '<section class="card narrow">'
            . '<p class="muted">Manage the server configuration file and administrator password.</p>'
            . '<form method="post" action="' . $action . '">'
            . '<input type="hidden" name="action" value="login">'
            . '<input type="hidden" name="_csrf" value="' . $csrf . '">'
            . '<label for="username">Username</label>'
            . '<input id="username" name="username" type="text" value="' . $usernameValue . '" maxlength="64" required autocomplete="username">'
            . '<label for="password">Password</label>'
            . '<input id="password" name="password" type="password" maxlength="200" required autocomplete="current-password">'
            . '<button type="submit">Sign in</button>'
            . '</form>'
            . '<p class="muted small">Sessions last ' . (int) (self::SESSION_TTL / 60) . ' minutes and are bound to this browser.</p>'
            . '</section>';

        return $this->html($status, $this->layout($fresh, 'Sign in', $content), $cookieHeader);
    }

    private function errorPage(int $status, string $title, string $message): HttpResponse
    {
        $content = '<header class="top"><div><h1>Config MCP</h1></div></header>'
            . '<section class="card narrow">'
            . '<h2>' . $this->e($title) . '</h2>'
            . '<div class="error" role="alert">' . $this->e($message) . '</div>'
            . '<p><a href="' . $this->e($this->configUrl('/')) . '">Back to sign in</a></p>'
            . '</section>';
        return $this->html($status, $this->layout($this->config, $title, $content));
    }

    private function html(int $status, string $body, ?string $cookieHeader = null): HttpResponse
    {
        $headers = [
            'Content-Type' => 'text/html; charset=utf-8',
            'Cache-Control' => 'no-store, max-age=0',
            'Pragma' => 'no-cache',
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'no-referrer',
            'X-Robots-Tag' => 'noindex, nofollow',
            'Cross-Origin-Resource-Policy' => 'same-origin',
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; img-src 'none'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'",
        ];
        if ($cookieHeader !== null) {
            $headers['Set-Cookie'] = $cookieHeader;
        }
        return new HttpResponse($status, $body, $headers);
    }

    private function layout(Config $config, string $title, string $content): string
    {
        $appName = $this->e((string) $config->get('app.name', self::PROJECT_NAME));
        $footer = '<footer class="footer"><p><strong>' . $this->e(self::PROJECT_NAME) . '</strong>'
            . ' &middot; Developed by <a href="' . $this->e(self::DEVELOPER_URL) . '" rel="noopener noreferrer">'
            . $this->e(self::DEVELOPER_NAME) . '</a>'
            . ' &middot; <a href="' . $this->e(self::REPOSITORY_URL) . '" rel="noopener noreferrer">GitHub repository</a>'
            . '</p></footer>';
        return '<!doctype html><html lang="en"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="robots" content="noindex,nofollow">'
            . '<title>' . $this->e($title) . ' &middot; ' . $appName . '</title>'
            . '<style>' . $this->style() . '</style></head><body><main class="wrap">' . $content . $footer . '</main></body></html>';
    }

    private function configUrl(string $basePath): string
    {
        $prefix = $basePath === '' || $basePath === '/' ? '' : '/' . trim($basePath, '/');
        return $prefix . '/config-mcp';
    }

    private function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function logError(string $event, \Throwable $e): void
    {
        $message = $e->getMessage();
        $this->logger->error($event, [
            'exception' => $e::class,
            'message' => strlen($message) > 300 ? substr($message, 0, 300) . '…' : $message,
        ]);
    }

    private function style(): string
    {
        return <<<'CSS'
:root{color-scheme:light dark;--bg:#f4f6f8;--panel:#fff;--text:#18212b;--muted:#5a6876;--line:#d6dde4;--accent:#0b5fff;--accent-text:#fff;--warn-bg:#fff4d6;--warn-line:#d99a00;--err-bg:#fde8e8;--err-line:#c62828;--ok-bg:#e7f6ec;--ok-line:#2e7d32}
@media (prefers-color-scheme:dark){:root{--bg:#10151b;--panel:#171e26;--text:#e7edf3;--muted:#9aa8b6;--line:#2b3642;--accent:#5b9bff;--accent-text:#08111c;--warn-bg:#3a2f12;--warn-line:#e0b341;--err-bg:#3a1c1c;--err-line:#ff8a80;--ok-bg:#12301c;--ok-line:#6fcf8a}}
*{box-sizing:border-box}
body{margin:0;background:var(--bg);color:var(--text);font:15px/1.5 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif}
.wrap{max-width:1040px;margin:0 auto;padding:28px 18px 56px}
.top{display:flex;align-items:center;justify-content:space-between;gap:16px;flex-wrap:wrap;margin-bottom:18px}
h1{font-size:1.65rem;line-height:1.2;margin:0 0 4px}
h2{font-size:1.15rem;margin:0 0 8px}
p{margin:0 0 12px}
.muted{color:var(--muted)}
.small{font-size:.86rem;margin-top:14px}
code{font-family:ui-monospace,SFMono-Regular,Consolas,monospace;font-size:.92em;word-break:break-all}
.card{background:var(--panel);border:1px solid var(--line);border-radius:14px;padding:22px;margin:0 0 18px;box-shadow:0 1px 2px rgba(0,0,0,.04)}
.card.narrow{max-width:460px;margin-inline:auto}
.warning,.notice,.error{border:1px solid;border-radius:10px;padding:12px 14px;margin:0 0 16px}
.warning{background:var(--warn-bg);border-color:var(--warn-line)}
.notice{background:var(--ok-bg);border-color:var(--ok-line)}
.error{background:var(--err-bg);border-color:var(--err-line)}
label{display:block;font-weight:600;margin:14px 0 6px}
input[type=text],input[type=password],textarea{width:100%;padding:10px 12px;border:1px solid var(--line);border-radius:9px;background:var(--bg);color:var(--text);font:inherit}
textarea{font-family:ui-monospace,SFMono-Regular,Consolas,monospace;font-size:13px;line-height:1.45;resize:vertical;white-space:pre;tab-size:2}
input:focus,textarea:focus{outline:2px solid var(--accent);outline-offset:1px}
button{appearance:none;border:1px solid transparent;border-radius:9px;padding:9px 16px;margin-top:14px;background:var(--accent);color:var(--accent-text);font:inherit;font-weight:650;cursor:pointer}
button.secondary{background:transparent;color:var(--text);border-color:var(--line);margin-top:0}
button:hover{filter:brightness(1.06)}
form.inline{margin:0}
.footer{margin-top:28px;padding-top:16px;border-top:1px solid var(--line);color:var(--muted);font-size:.86rem;text-align:center}
.footer p{margin:0}
a{color:var(--accent)}
CSS;
    }
}
