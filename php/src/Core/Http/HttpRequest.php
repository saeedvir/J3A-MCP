<?php

declare(strict_types=1);

namespace Assistant\Core\Http;

/**
 * Transport-neutral HTTP request used by the MCP transport and tests.
 */
final class HttpRequest
{
    /**
     * @param array<string, string> $headers Lower-case header names.
     * @param array<string, mixed> $query
     */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $headers,
        public readonly string $body,
        public readonly array $query = [],
        public readonly string $remoteAddress = '0.0.0.0',
        /** True when the web server reports the request arrived over HTTPS. */
        public readonly bool $secure = false,
    ) {
    }

    public static function fromGlobals(): self
    {
        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (!is_string($value)) {
                continue;
            }
            if (str_starts_with($key, 'HTTP_')) {
                $name = strtolower(str_replace('_', '-', substr($key, 5)));
                $headers[$name] = $value;
            } elseif (in_array($key, ['CONTENT_TYPE', 'CONTENT_LENGTH'], true)) {
                $headers[strtolower(str_replace('_', '-', $key))] = $value;
            }
        }

        // Some FPM/CGI setups only expose Authorization through REDIRECT_HTTP_AUTHORIZATION.
        if (!isset($headers['authorization']) && isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
            $headers['authorization'] = (string) $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
        }

        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $path = parse_url($uri, PHP_URL_PATH);
        $queryString = parse_url($uri, PHP_URL_QUERY);
        $query = [];
        if (is_string($queryString) && $queryString !== '') {
            parse_str($queryString, $query);
        }

        $body = file_get_contents('php://input');

        $https = (string) ($_SERVER['HTTPS'] ?? '');
        $scheme = strtolower((string) ($_SERVER['REQUEST_SCHEME'] ?? ''));
        $port = (string) ($_SERVER['SERVER_PORT'] ?? '');
        $secure = ($https !== '' && strtolower($https) !== 'off') || $scheme === 'https' || $port === '443';

        return new self(
            strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')),
            is_string($path) && $path !== '' ? $path : '/',
            $headers,
            $body === false ? '' : $body,
            is_array($query) ? $query : [],
            (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'),
            $secure,
        );
    }

    public function header(string $name, ?string $default = null): ?string
    {
        return $this->headers[strtolower($name)] ?? $default;
    }

    public function hasHeader(string $name): bool
    {
        return isset($this->headers[strtolower($name)]);
    }

    /**
     * Remove the application base path (subdirectory deployments) from a request path.
     */
    public function pathRelativeTo(string $basePath): string
    {
        $basePath = '/' . trim($basePath, '/');
        if ($basePath === '/') {
            return $this->path;
        }
        if ($this->path === $basePath) {
            return '/';
        }
        if (str_starts_with($this->path, $basePath . '/')) {
            return substr($this->path, strlen($basePath));
        }
        return $this->path;
    }
}
