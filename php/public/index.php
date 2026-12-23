<?php

declare(strict_types=1);

/**
 * Single HTTP front controller for the MCP server.
 * Point the web server document root at /public (recommended) or rewrite all requests to this file.
 */

use Assistant\Bootstrap;
use Assistant\Core\Http\HttpRequest;
use Assistant\Core\Http\HttpResponse;
use Assistant\Mcp\JsonRpc;

require dirname(__DIR__) . '/src/autoload.php';

try {
    $container = Bootstrap::create();
    $application = $container->get('app');

    $scriptName = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? '/index.php'));
    $basePath = getenv('ASSISTANT_BASE_PATH');
    if (!is_string($basePath) || $basePath === '') {
        $dir = str_replace('\\', '/', dirname($scriptName));
        $basePath = ($dir === '/' || $dir === '.' || $dir === '\\') ? '/' : rtrim($dir, '/');
    }

    $response = $application->handle(HttpRequest::fromGlobals(), $basePath);
} catch (Throwable $e) {
    // Never leak configuration values, paths or stack traces to HTTP clients.
    error_log('[assistant] bootstrap failure: ' . $e::class . ': ' . $e->getMessage());
    $response = new HttpResponse(
        500,
        JsonRpc::encode(['error' => ['code' => JsonRpc::APP_INTERNAL_ERROR, 'message' => 'Server is not configured correctly. Check server logs.']]),
        ['Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff']
    );
}

$response->send();
