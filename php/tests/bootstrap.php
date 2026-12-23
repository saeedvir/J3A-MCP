<?php

declare(strict_types=1);

/**
 * Minimal dependency-free test harness: assertions, an isolated environment builder
 * (temp workspace + config + wired container) and MCP request helpers.
 */

use Assistant\Bootstrap;
use Assistant\Core\Config;
use Assistant\Core\Container;
use Assistant\Core\Http\HttpRequest;
use Assistant\Core\Http\HttpResponse;

final class TestFailure extends RuntimeException
{
}

final class Assert
{
    public static function true(bool $condition, string $message = 'Expected true'): void
    {
        if (!$condition) {
            throw new TestFailure($message);
        }
    }

    public static function false(bool $condition, string $message = 'Expected false'): void
    {
        self::true(!$condition, $message);
    }

    public static function same(mixed $expected, mixed $actual, string $message = ''): void
    {
        if ($expected !== $actual) {
            throw new TestFailure(
                ($message !== '' ? $message . ': ' : '')
                . 'expected ' . self::export($expected) . ', got ' . self::export($actual)
            );
        }
    }

    public static function contains(string $needle, string $haystack, string $message = ''): void
    {
        if (!str_contains($haystack, $needle)) {
            throw new TestFailure(
                ($message !== '' ? $message . ': ' : '')
                . 'expected to find ' . self::export($needle) . ' in ' . self::export(self::clip($haystack))
            );
        }
    }

    public static function notContains(string $needle, string $haystack, string $message = ''): void
    {
        if (str_contains($haystack, $needle)) {
            throw new TestFailure(
                ($message !== '' ? $message . ': ' : '')
                . 'did not expect to find ' . self::export($needle) . ' in ' . self::export(self::clip($haystack))
            );
        }
    }

    public static function matches(string $pattern, string $value, string $message = ''): void
    {
        if (preg_match($pattern, $value) !== 1) {
            throw new TestFailure(
                ($message !== '' ? $message . ': ' : '')
                . 'expected ' . self::export($value) . ' to match ' . $pattern
            );
        }
    }

    public static function count(int $expected, array|Countable $actual, string $message = ''): void
    {
        self::same($expected, count($actual), $message !== '' ? $message : 'Unexpected item count');
    }

    public static function jsonError(int $status, HttpResponse $response, ?int $code = null, string $message = ''): array
    {
        $label = 'HTTP ' . $status;
        if ($response->status !== $status) {
            throw new TestFailure(($message !== '' ? $message . ': ' : '') . "expected status {$status}, got {$response->status} (body: " . self::clip($response->body) . ')');
        }
        $payload = json_decode($response->body, true);
        if (!is_array($payload) || !isset($payload['error']) || !is_array($payload['error'])) {
            throw new TestFailure($label . ': expected a JSON-RPC error object, got ' . self::clip($response->body));
        }
        if ($code !== null && ($payload['error']['code'] ?? null) !== $code) {
            throw new TestFailure($label . ': expected error code ' . $code . ', got ' . self::export($payload['error']['code'] ?? null) . ' (' . ($payload['error']['message'] ?? '') . ')');
        }
        return $payload;
    }

    public static function throws(callable $fn, ?string $class = null, ?string $messageContains = null, string $label = ''): Throwable
    {
        $prefix = $label !== '' ? $label . ': ' : '';
        try {
            $fn();
        } catch (Throwable $e) {
            if ($class !== null && !($e instanceof $class)) {
                throw new TestFailure($prefix . sprintf('Expected %s, got %s: %s', $class, $e::class, $e->getMessage()));
            }
            if ($messageContains !== null && !str_contains($e->getMessage(), $messageContains)) {
                throw new TestFailure($prefix . sprintf('Expected exception message containing %s, got: %s', self::export($messageContains), $e->getMessage()));
            }
            return $e;
        }
        throw new TestFailure($prefix . sprintf('Expected %s to be thrown, but nothing was thrown.', $class ?? 'an exception'));
    }

    public static function notThrows(callable $fn): mixed
    {
        try {
            return $fn();
        } catch (Throwable $e) {
            throw new TestFailure('Unexpected ' . $e::class . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
        }
    }

    private static function export(mixed $value): string
    {
        $out = var_export($value, true);
        if (is_string($value)) {
            $out = '"' . self::clip($value, 300) . '"';
        }
        return strlen($out) > 700 ? substr($out, 0, 700) . '…' : $out;
    }

    private static function clip(string $value, int $max = 400): string
    {
        return strlen($value) > $max ? substr($value, 0, $max) . '…' : $value;
    }
}

/**
 * @return array<string, mixed>
 */
function test_json(HttpResponse $response, string $label = 'Response'): array
{
    $decoded = json_decode($response->body, true);
    if (!is_array($decoded)) {
        throw new TestFailure($label . ' is not valid JSON object/array: ' . substr($response->body, 0, 300));
    }
    return $decoded;
}

final class TestEnvironment
{
    public readonly string $root;
    public readonly string $workspace;
    public readonly string $configPath;
    public readonly string $token;
    public readonly Config $config;
    public readonly Container $container;

    private function __construct(string $root, string $workspace, string $configPath, string $token, Config $config, Container $container)
    {
        $this->root = $root;
        $this->workspace = $workspace;
        $this->configPath = $configPath;
        $this->token = $token;
        $this->config = $config;
        $this->container = $container;
    }

    /**
     * Create an isolated environment: workspace, storage, config.json and a wired container.
     *
     * @param array<string, mixed> $overrides Deep-merged over the test defaults (lists are replaced).
     */
    public static function create(array $overrides = []): self
    {
        $base = dirname(__DIR__) . '/tests/.tmp';
        if (!is_dir($base) && !@mkdir($base, 0777, true) && !is_dir($base)) {
            throw new RuntimeException('Unable to create tests/.tmp');
        }
        $root = str_replace('\\', '/', $base . '/env-' . bin2hex(random_bytes(6)));
        foreach (['/workspace', '/workspace/sub', '/workspace/empty-dir', '/storage/cache', '/storage/logs', '/outside'] as $dir) {
            if (!mkdir($root . $dir, 0777, true) && !is_dir($root . $dir)) {
                throw new RuntimeException('Unable to create test directory: ' . $root . $dir);
            }
        }

        $token = 'mcp_test_' . bin2hex(random_bytes(16));
        $defaults = [
            'app' => [
                'name' => 'Test Assistant',
                'version' => '9.9.9',
                'environment' => 'testing',
                'debug' => true,
                'timezone' => 'UTC',
            ],
            'mcp' => [
                'transport' => 'streamable-http',
                'endpoint' => '/mcp',
                'supported_versions' => ['2026-07-28', '2025-11-25', '2025-06-18', '2025-03-26'],
                'instructions' => 'Test MCP server instructions.',
                'max_request_bytes' => 2_097_152,
                'legacy_sessions' => true,
                'session_ttl_seconds' => 3600,
                'allowed_origins' => [],
            ],
            'auth' => [
                'tokens' => [
                    [
                        'id' => 'full',
                        'token_sha256' => hash('sha256', $token),
                        'scopes' => ['read', 'write', 'delete', 'archive'],
                    ],
                ],
            ],
            'permissions' => ['read' => true, 'write' => true, 'delete' => true, 'archive' => true],
            'workspace' => ['root' => $root . '/workspace'],
            'storage' => ['cache_directory' => $root . '/storage/cache'],
            'logging' => [
                'enabled' => true,
                'level' => 'debug',
                'directory' => $root . '/storage/logs',
                'max_file_bytes' => 1_048_576,
                'max_files' => 3,
                'retention_days' => 7,
            ],
            'security' => [
                'require_https' => false,
                'trust_proxy_headers' => false,
                'allowed_hosts' => [],
                'allow_recursive_delete' => true,
            ],
            'rate_limit' => ['enabled' => false, 'max_requests' => 120, 'window_seconds' => 60],
        ];

        $configData = self::merge($defaults, $overrides);
        $configPath = $root . '/config.json';
        $encoded = json_encode($configData, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (file_put_contents($configPath, $encoded) === false) {
            throw new RuntimeException('Unable to write test config.');
        }

        $config = Config::load($configPath, $root);
        $container = Bootstrap::create($configPath);
        $container->instance('config', $config);

        return new self($root, $root . '/workspace', $configPath, $token, $config, $container);
    }

    /**
     * Recursive merge where associative arrays are merged and lists are replaced wholesale.
     *
     * @param array<string, mixed> $base
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function merge(array $base, array $overrides): array
    {
        foreach ($overrides as $key => $value) {
            if (is_array($value) && isset($base[$key]) && is_array($base[$key]) && !array_is_list($value) && !array_is_list($base[$key])) {
                $base[$key] = self::merge($base[$key], $value);
            } else {
                $base[$key] = $value;
            }
        }
        return $base;
    }

    public function service(string $id): mixed
    {
        return $this->container->get($id);
    }

    public function app(): \Assistant\App\Application
    {
        return $this->container->get('app');
    }

    public function ws(string $relative = ''): string
    {
        $relative = trim(str_replace('\\', '/', $relative), '/');
        return $relative === '' ? $this->workspace : $this->workspace . '/' . $relative;
    }

    public function put(string $relative, string $content): string
    {
        $abs = $this->ws($relative);
        $dir = dirname($abs);
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        file_put_contents($abs, $content);
        return $abs;
    }

    public function get(string $relative): string
    {
        $content = file_get_contents($this->ws($relative));
        if ($content === false) {
            throw new TestFailure('Unable to read workspace file: ' . $relative);
        }
        return $content;
    }

    /**
     * @param array{
     *   headers?: array<string, string|null>,
     *   body?: string|array<string, mixed>|list<mixed>,
     *   token?: string|false|null,
     *   secure?: bool,
     *   ip?: string,
     *   query?: array<string, mixed>
     * } $options
     */
    public function request(string $method, string $path, array $options = []): HttpRequest
    {
        $headers = [];
        foreach (($options['headers'] ?? []) as $name => $value) {
            if ($value !== null) {
                $headers[strtolower($name)] = $value;
            }
        }
        $token = array_key_exists('token', $options) ? $options['token'] : $this->token;
        if ($token !== false && $token !== null && !isset($headers['authorization'])) {
            $headers['authorization'] = 'Bearer ' . $token;
        }
        $body = $options['body'] ?? '';
        if (is_array($body)) {
            $body = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            if (!isset($headers['content-type'])) {
                $headers['content-type'] = 'application/json';
            }
        }
        return new HttpRequest(
            strtoupper($method),
            $path,
            $headers,
            (string) $body,
            $options['query'] ?? [],
            $options['ip'] ?? '203.0.113.10',
            $options['secure'] ?? true,
        );
    }

    /**
     * @param array{
     *   headers?: array<string, string|null>,
     *   body?: string|array<string, mixed>|list<mixed>,
     *   token?: string|false|null,
     *   secure?: bool,
     *   ip?: string,
     *   query?: array<string, mixed>
     * } $options
     */
    public function call(string $method, string $path, array $options = []): HttpResponse
    {
        return $this->app()->handle($this->request($method, $path, $options));
    }

    /**
     * Execute a tool through the modern MCP endpoint and return structuredContent.
     * Throws TestFailure when the tool reports isError.
     *
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    public function tool(string $name, array $arguments = [], ?string $token = null): array
    {
        $client = new TestMcp($this, $token ?? $this->token);
        $response = $client->modern('tools/call', ['name' => $name, 'arguments' => $arguments === [] ? new stdClass() : $arguments]);
        $json = test_json($response, 'tools/call ' . $name);
        if (!isset($json['result']) || !is_array($json['result'])) {
            throw new TestFailure('tools/call ' . $name . ' returned no result: ' . substr($response->body, 0, 400));
        }
        if (($json['result']['isError'] ?? false) === true) {
            $text = (string) ($json['result']['content'][0]['text'] ?? 'unknown tool error');
            throw new TestFailure('Tool ' . $name . ' failed: ' . $text);
        }
        return json_decode((string) $json['result']['content'][0]['text'], true) ?: [];
    }

    public function readLog(string $channel): string
    {
        $file = (string) $this->config->get('logging.directory') . '/' . $channel;
        return is_file($file) ? (string) file_get_contents($file) : '';
    }

    public static function removeTree(string $path): void
    {
        if (is_link($path)) {
            // `unlink()` can fail for directory symbolic links on Windows; `rmdir()` removes the link itself.
            if (@unlink($path) === false) {
                @rmdir($path);
            }
            return;
        }
        if (is_file($path)) {
            @unlink($path);
            return;
        }
        if (!is_dir($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $child = $path . '/' . $entry;
            if (is_link($child)) {
                if (@unlink($child) === false) {
                    @rmdir($child);
                }
                continue;
            }
            self::removeTree($child);
        }
        @rmdir($path);
    }
}

/**
 * MCP protocol test client bound to one token.
 */
final class TestMcp
{
    public const MODERN = '2026-07-28';

    public function __construct(public readonly TestEnvironment $env, public readonly string $token)
    {
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public static function modernBody(string $method, array $params = [], int|string|null $id = 1, string $version = self::MODERN): array
    {
        $meta = isset($params['_meta']) && is_array($params['_meta']) ? $params['_meta'] : [];
        $params['_meta'] = $meta + [
            'io.modelcontextprotocol/protocolVersion' => $version,
            'io.modelcontextprotocol/clientInfo' => ['name' => 'php-test-client', 'version' => '1.0.0'],
            'io.modelcontextprotocol/clientCapabilities' => new stdClass(),
        ];
        $message = ['jsonrpc' => '2.0', 'method' => $method, 'params' => $params];
        if ($id !== null) {
            $message = ['jsonrpc' => '2.0', 'id' => $id] + $message;
        }
        return $message;
    }

    /**
     * Send a modern (2026-07-28) request with the standard mirrored headers.
     *
     * @param array<string, mixed> $params
     * @param array<string, string|null> $headerOverrides null removes a default header
     */
    public function modern(
        string $method,
        array $params = [],
        int|string|null $id = 1,
        array $headerOverrides = [],
        string $version = self::MODERN,
    ): HttpResponse {
        $headers = [
            'mcp-protocol-version' => $version,
            'mcp-method' => $method,
        ];
        if ($method === 'tools/call' && isset($params['name']) && is_string($params['name'])) {
            $headers['mcp-name'] = $params['name'];
        }
        foreach ($headerOverrides as $name => $value) {
            $key = strtolower($name);
            if ($value === null) {
                unset($headers[$key]);
            } else {
                $headers[$key] = $value;
            }
        }
        return $this->env->call('POST', $this->endpoint(), [
            'token' => $this->token,
            'headers' => $headers,
            'body' => self::modernBody($method, $params, $id, $version),
        ]);
    }

    private function endpoint(): string
    {
        $endpoint = rtrim((string) $this->env->config->get('mcp.endpoint', '/mcp'), '/');
        return $endpoint === '' ? '/' : $endpoint;
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function modernOk(string $method, array $params = [], int|string|null $id = 1): array
    {
        $response = $this->modern($method, $params, $id);
        if ($response->status !== 200) {
            throw new TestFailure(sprintf('%s: expected HTTP 200, got %d: %s', $method, $response->status, substr($response->body, 0, 400)));
        }
        $json = test_json($response, $method);
        if (!isset($json['result']) || !is_array($json['result'])) {
            throw new TestFailure($method . ': missing result: ' . substr($response->body, 0, 400));
        }
        return $json['result'];
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    public function toolsList(): array
    {
        return $this->modernOk('tools/list')['tools'];
    }

    /**
     * Send raw modern JSON (no automatic _meta), with explicit headers.
     *
     * @param array<string, mixed>|string $body
     * @param array<string, string|null> $headers
     */
    public function rawPost(array|string $body, array $headers = [], ?string $token = null): HttpResponse
    {
        $clean = [];
        foreach ($headers as $name => $value) {
            if ($value !== null) {
                $clean[strtolower($name)] = $value;
            }
        }
        return $this->env->call('POST', $this->endpoint(), [
            'token' => $token ?? $this->token,
            'headers' => $clean,
            'body' => $body,
        ]);
    }

    /**
     * Send a legacy initialize request.
     *
     * @param array<string, mixed> $extraParams
     */
    public function initialize(string $protocolVersion = '2025-11-25', array $extraParams = []): HttpResponse
    {
        return $this->rawPost([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => $extraParams + [
                'protocolVersion' => $protocolVersion,
                'capabilities' => new stdClass(),
                'clientInfo' => ['name' => 'legacy-test-client', 'version' => '1.2.3'],
            ],
        ]);
    }

    /**
     * Perform initialize and return the session id.
     *
     * @param array<string, mixed> $extraParams
     */
    public function startSession(string $protocolVersion = '2025-11-25', ?string $token = null, array $extraParams = []): string
    {
        $response = $this->rawPost([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => $extraParams + [
                'protocolVersion' => $protocolVersion,
                'capabilities' => new stdClass(),
                'clientInfo' => ['name' => 'legacy-test-client', 'version' => '1.2.3'],
            ],
        ], [], $token);
        if ($response->status !== 200) {
            throw new TestFailure('initialize failed: HTTP ' . $response->status . ' ' . substr($response->body, 0, 300));
        }
        $session = $response->header('Mcp-Session-Id');
        if ($session === null || $session === '') {
            throw new TestFailure('initialize did not return an Mcp-Session-Id header.');
        }
        return $session;
    }

    /**
     * Send a legacy session-scoped request or notification.
     *
     * @param array<string, mixed> $params
     */
    public function legacy(
        string $sessionId,
        string $method,
        array $params = [],
        int|string|null $id = 1,
        ?string $protocolVersion = null,
        ?string $token = null,
    ): HttpResponse {
        $headers = ['mcp-session-id' => $sessionId];
        if ($protocolVersion !== null) {
            $headers['mcp-protocol-version'] = $protocolVersion;
        }
        $message = ['jsonrpc' => '2.0', 'method' => $method];
        if ($id !== null) {
            $message['id'] = $id;
        }
        if ($method === 'tools/call') {
            $message['params'] = $params;
        } elseif ($params !== []) {
            $message['params'] = $params;
        }
        return $this->env->call('POST', $this->endpoint(), [
            'token' => $token ?? $this->token,
            'headers' => $headers,
            'body' => $message,
        ]);
    }
}

/**
 * Hermetic database test environment: enables the database module with SQLite
 * file connections (fresh file per env, no production databases) and defines
 * the db_* / server_info scoped tokens used across the database suites.
 */
final class DbTestEnv
{
    public const TOKEN_FULL = 'mcp_db_full_token';
    public const TOKEN_RO = 'mcp_db_ro_token_x';
    public const TOKEN_WRITER = 'mcp_db_writer_raw';

    /**
     * @param array<string, mixed> $extra extra overrides, deep-merged over the database defaults
     */
    public static function create(array $extra = []): TestEnvironment
    {
        $dir = dirname(__DIR__) . '/.tmp/dbfx-' . bin2hex(random_bytes(5));
        if (!mkdir($dir, 0777, true) && !is_dir($dir)) {
            throw new RuntimeException('Unable to create database fixture directory.');
        }

        $base = [
            'modules' => ['database' => true, 'server_info' => true],
            'database' => [
                'enabled' => true,
                'default_connection' => 'test',
                'secret' => 'test-confirmation-secret',
                'connections' => [
                    'test' => [
                        'driver' => 'sqlite',
                        'database' => $dir . '/main.sqlite',
                        'permissions' => ['drop' => true],
                    ],
                    'readonly' => [
                        'driver' => 'sqlite',
                        'database' => $dir . '/ro.sqlite',
                        'readonly' => true,
                    ],
                ],
            ],
            'permissions' => ['database' => ['drop' => true]],
            'auth' => ['tokens' => [
                [
                    'id' => 'db-full',
                    'token_sha256' => hash('sha256', self::TOKEN_FULL),
                    'scopes' => ['read', 'write', 'delete', 'archive', 'db_read', 'db_write', 'db_delete', 'db_schema', 'db_export', 'db_drop', 'server_info'],
                ],
                [
                    'id' => 'db-ro',
                    'token_sha256' => hash('sha256', self::TOKEN_RO),
                    'scopes' => ['db_read'],
                ],
                [
                    'id' => 'db-writer',
                    'token_sha256' => hash('sha256', self::TOKEN_WRITER),
                    'scopes' => ['db_read', 'db_write', 'db_export'],
                ],
            ]],
        ];

        return TestEnvironment::create(self::deepMerge($base, $extra));
    }

    /**
     * Standard fixture: users (3 rows) + orders (1 row) + products (FK to users, raw PDO).
     */
    public static function fixture(TestEnvironment $env, string $token = self::TOKEN_FULL): void
    {
        $env->tool('db_create_table', [
            'table' => 'users',
            'columns' => [
                ['name' => 'id', 'type' => 'INTEGER', 'nullable' => false, 'primary_key' => true],
                ['name' => 'name', 'type' => 'TEXT', 'nullable' => false],
                ['name' => 'age', 'type' => 'INTEGER'],
            ],
        ], $token);
        $rows = [[1, 'alice', 30], [2, 'bob', 25], [3, 'carol', 40]];
        foreach ($rows as $row) {
            $env->tool('db_insert_record', [
                'table' => 'users',
                'values' => ['id' => $row[0], 'name' => $row[1], 'age' => $row[2]],
            ], $token);
        }
        $env->tool('db_create_table', [
            'table' => 'orders',
            'columns' => [
                ['name' => 'id', 'type' => 'INTEGER', 'nullable' => false, 'primary_key' => true],
                ['name' => 'user_id', 'type' => 'INTEGER'],
                ['name' => 'note', 'type' => 'TEXT'],
            ],
        ], $token);
        $env->tool('db_insert_record', [
            'table' => 'orders',
            'values' => ['id' => 100, 'user_id' => 1, 'note' => 'first order'],
        ], $token);

        // FK table + an explicit index, created through raw PDO (the tool layer
        // intentionally has no FK clause builder).
        $path = (string) $env->config->get('database.connections.test.database');
        $pdo = new PDO('sqlite:' . $path);
        $pdo->exec('CREATE TABLE products ('
            . 'id INTEGER PRIMARY KEY, name TEXT, user_id INTEGER, price REAL, '
            . 'FOREIGN KEY (user_id) REFERENCES users(id))');
        $pdo->exec("INSERT INTO products (id, name, user_id, price) VALUES (1, 'widget', 2, 9.5)");
        $pdo->exec('CREATE INDEX idx_users_name ON users(name)');
    }

    private static function deepMerge(array $base, array $extra): array
    {
        foreach ($extra as $key => $value) {
            if (is_array($value) && isset($base[$key]) && is_array($base[$key]) && !array_is_list($value) && !array_is_list($base[$key])) {
                $base[$key] = self::deepMerge($base[$key], $value);
            } else {
                $base[$key] = $value;
            }
        }
        return $base;
    }
}
