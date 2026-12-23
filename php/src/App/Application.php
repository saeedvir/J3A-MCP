<?php

declare(strict_types=1);

namespace Assistant\App;

use Assistant\ConfigUi\ConfigUiController;
use Assistant\Core\Config;
use Assistant\Core\Http\HttpRequest;
use Assistant\Core\Http\HttpResponse;
use Assistant\Exception\HttpException;
use Assistant\Exception\SecurityException;
use Assistant\Logging\Logger;
use Assistant\Mcp\JsonRpc;
use Assistant\Mcp\StreamableHttpTransport;
use Assistant\Security\Authentication;
use Assistant\Security\SecurityValidator;

/**
 * HTTP front controller: routes the MCP endpoint, the health endpoint and everything else.
 */
final class Application
{
    public function __construct(
        private readonly Config $config,
        private readonly StreamableHttpTransport $transport,
        private readonly SecurityValidator $validator,
        private readonly Authentication $authentication,
        private readonly Logger $logger,
        private readonly ConfigUiController $configUi,
    ) {
    }

    public function handle(HttpRequest $request, string $basePath = '/'): HttpResponse
    {
        $base = '/' . trim($basePath, '/');
        if ($base !== '/' && $request->path !== $base && !str_starts_with($request->path, $base . '/')) {
            return $this->jsonError(404, JsonRpc::APP_NOT_FOUND, 'Not found.');
        }
        $path = $request->pathRelativeTo($basePath);
        $normalized = rtrim($path, '/');
        if ($normalized === '') {
            $normalized = '/';
        }
        $mcpEndpoint = rtrim((string) $this->config->get('mcp.endpoint'), '/');
        $mcpEndpoint = $mcpEndpoint === '' ? '/' : $mcpEndpoint;
        $healthEndpoint = rtrim((string) $this->config->get('diagnostics.health_endpoint'), '/');
        $healthEndpoint = $healthEndpoint === '' ? '/' : $healthEndpoint;

        try {
            if ($normalized === $mcpEndpoint) {
                return $this->transport->handle($request);
            }
            if ($normalized === $healthEndpoint) {
                return $this->handleHealth($request);
            }
            if ($normalized === '/config-mcp') {
                return $this->configUi->handle($request, $basePath);
            }
            if ($normalized === '/') {
                return $this->handleRoot($request);
            }
            return $this->jsonError(404, JsonRpc::APP_NOT_FOUND, 'Not found.');
        } catch (\Throwable $e) {
            $this->logger->error('http.unhandled_exception', [
                'exception' => $e::class,
                'message' => $e->getMessage(),
                'file' => basename($e->getFile()) . ':' . $e->getLine(),
            ]);
            return $this->jsonError(500, JsonRpc::APP_INTERNAL_ERROR, 'Internal server error.');
        }
    }

    private function handleHealth(HttpRequest $request): HttpResponse
    {
        if ($request->method !== 'GET') {
            return $this->jsonError(405, JsonRpc::APP_METHOD_NOT_ALLOWED, 'Method not allowed. Use GET.', ['Allow' => 'GET']);
        }
        if ($this->config->get('diagnostics.public_health') !== true) {
            try {
                $this->authentication->authenticate($request);
            } catch (SecurityException $e) {
                return $this->jsonError(401, JsonRpc::APP_UNAUTHORIZED, $e->getMessage(), [
                    'WWW-Authenticate' => 'Bearer realm="mcp", error="invalid_token"',
                ]);
            }
        }

        $root = (string) $this->config->get('workspace.root');
        $payload = [
            'status' => 'ok',
            'name' => (string) $this->config->get('app.name'),
            'version' => (string) $this->config->get('app.version'),
            'time' => gmdate('c'),
            'mcp_endpoint' => (string) $this->config->get('mcp.endpoint'),
            'protocol_versions' => $this->config->get('mcp.supported_versions'),
            'legacy_sessions' => $this->config->get('mcp.legacy_sessions'),
            'workspace_readable' => is_readable($root) && is_dir($root),
            'services' => [
                'zip' => class_exists(\ZipArchive::class),
                'mbstring' => function_exists('mb_check_encoding'),
                'fileinfo' => function_exists('finfo_open'),
            ],
        ];

        return $this->json(200, $payload, ['Cache-Control' => 'no-store']);
    }

    private function handleRoot(HttpRequest $request): HttpResponse
    {
        if ($request->method !== 'GET') {
            return $this->jsonError(405, JsonRpc::APP_METHOD_NOT_ALLOWED, 'Method not allowed. Use GET.', ['Allow' => 'GET']);
        }
        return $this->json(200, [
            'name' => (string) $this->config->get('app.name'),
            'version' => (string) $this->config->get('app.version'),
            'transport' => 'mcp-streamable-http',
            'mcp_endpoint' => (string) $this->config->get('mcp.endpoint'),
            'health_endpoint' => (string) $this->config->get('diagnostics.health_endpoint'),
        ], ['Cache-Control' => 'no-store']);
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, string> $headers
     */
    private function json(int $status, array $payload, array $headers = []): HttpResponse
    {
        $response = HttpResponse::json($payload, $status, $headers);
        return $response
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('X-Content-Type-Options', 'nosniff');
    }

    /**
     * @param array<string, string> $headers
     */
    private function jsonError(int $status, int $code, string $message, array $headers = []): HttpResponse
    {
        $payload = ['error' => ['code' => $code, 'message' => $message]];
        $response = new HttpResponse(
            $status,
            JsonRpc::encode($payload),
            $headers + ['Content-Type' => 'application/json; charset=utf-8']
        );
        return $response
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('X-Content-Type-Options', 'nosniff');
    }
}
