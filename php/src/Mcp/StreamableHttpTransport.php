<?php

declare(strict_types=1);

namespace Assistant\Mcp;

use Assistant\Core\Config;
use Assistant\Core\Http\HttpRequest;
use Assistant\Core\Http\HttpResponse;
use Assistant\Exception\AuthenticationException;
use Assistant\Exception\HttpException;
use Assistant\Exception\RateLimitException;
use Assistant\Logging\AuditLogger;
use Assistant\Logging\Logger;
use Assistant\Security\Authentication;
use Assistant\Security\RateLimiter;
use Assistant\Security\SecurityValidator;
use Assistant\Security\SessionStore;

/**
 * Streamable HTTP transport supporting both MCP eras on a single POST endpoint.
 *
 * Modern (2026-07-28): stateless, strict header/body validation (MCP-Protocol-Version, Mcp-Method,
 * Mcp-Name), HTTP 404 for unknown methods. Legacy: initialize + Mcp-Session-Id sessions, DELETE
 * termination, GET refused with 405. Responses are always application/json (no SSE streams).
 */
final class StreamableHttpTransport
{
    private const LEGACY_NAME_METHODS = ['resources/read', 'prompts/get'];

    public function __construct(
        private readonly Config $config,
        private readonly SecurityValidator $validator,
        private readonly Authentication $authentication,
        private readonly RateLimiter $rateLimiter,
        private readonly McpServer $server,
        private readonly SessionStore $sessions,
        private readonly AuditLogger $audit,
        private readonly Logger $logger,
    ) {
    }

    public function handle(HttpRequest $request): HttpResponse
    {
        $traceId = bin2hex(random_bytes(8));

        try {
            $this->validator->validate($request);
        } catch (HttpException $e) {
            $this->logger->warning('http.rejected', ['status' => $e->status, 'reason' => $e->getMessage(), 'ip' => $this->validator->clientIp($request)]);
            return $this->finalize($this->error($e->status, $e->status === 400 ? JsonRpc::APP_BAD_REQUEST : JsonRpc::APP_FORBIDDEN, $e->getMessage()), $traceId);
        }

        try {
            $token = $this->authentication->authenticate($request);
        } catch (AuthenticationException $e) {
            return $this->finalize($this->error(401, JsonRpc::APP_UNAUTHORIZED, $e->getMessage(), null, null, [
                'WWW-Authenticate' => 'Bearer realm="mcp", error="invalid_token"',
            ]), $traceId);
        }

        try {
            $this->rateLimiter->consume('token:' . $token['id']);
        } catch (RateLimitException $e) {
            return $this->finalize($this->error(429, JsonRpc::APP_RATE_LIMITED, $e->getMessage(), null, null, [
                'Retry-After' => (string) $e->retryAfter,
            ]), $traceId);
        }

        $response = match ($request->method) {
            'POST' => $this->handlePost($request, $token, $traceId),
            'DELETE' => $this->handleDelete($request, $token),
            default => $this->error(
                405,
                JsonRpc::APP_METHOD_NOT_ALLOWED,
                'Method not allowed. MCP messages are sent with POST to this endpoint.',
                null,
                null,
                ['Allow' => 'POST, DELETE']
            ),
        };

        return $this->finalize($response, $traceId);
    }

    /**
     * Apply response hardening headers to every transport response (including early 401/429 errors).
     */
    private function finalize(HttpResponse $response, string $traceId): HttpResponse
    {
        return $response
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('X-Request-Id', $traceId);
    }

    /**
     * @param array{id: string, scopes: list<string>} $token
     */
    private function handlePost(HttpRequest $request, array $token, string $traceId): HttpResponse
    {
        $contentType = strtolower(trim(explode(';', (string) $request->header('content-type', ''))[0]));
        if ($contentType !== 'application/json') {
            return $this->error(415, JsonRpc::APP_UNSUPPORTED_MEDIA_TYPE, 'Unsupported Media Type: Content-Type must be application/json.');
        }

        $maxBytes = (int) $this->config->get('mcp.max_request_bytes');
        $declared = $request->header('content-length');
        if ($declared !== null && ctype_digit(trim($declared)) && (int) trim($declared) > $maxBytes) {
            return $this->error(413, JsonRpc::APP_PAYLOAD_TOO_LARGE, sprintf('Request body exceeds the %d byte limit.', $maxBytes));
        }
        if (strlen($request->body) > $maxBytes) {
            return $this->error(413, JsonRpc::APP_PAYLOAD_TOO_LARGE, sprintf('Request body exceeds the %d byte limit.', $maxBytes));
        }

        $body = trim($request->body);
        if ($body === '') {
            return $this->error(400, JsonRpc::PARSE_ERROR, 'Parse error: empty request body.');
        }
        try {
            $message = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return $this->error(400, JsonRpc::PARSE_ERROR, 'Parse error: request body is not valid JSON.');
        }
        if (!is_array($message) || array_is_list($message)) {
            return $this->error(400, JsonRpc::INVALID_REQUEST, 'Invalid Request: body must be a single JSON-RPC object (batch requests are not supported).');
        }

        $method = $message['method'] ?? null;
        if (($message['jsonrpc'] ?? null) !== '2.0' || !is_string($method) || $method === '') {
            return $this->error(
                400,
                JsonRpc::INVALID_REQUEST,
                'Invalid Request: "jsonrpc" must be "2.0" and "method" must be a non-empty string.',
                null,
                $this->safeId($message['id'] ?? null)
            );
        }

        $hasId = array_key_exists('id', $message);
        $id = $hasId ? $this->safeId($message['id']) : null;
        if ($hasId && $id === null) {
            return $this->error(400, JsonRpc::INVALID_REQUEST, 'Invalid Request: "id" must be a string or integer.');
        }
        $id ??= null;

        // Locate per-request _meta (object params only).
        $params = null;
        if (array_key_exists('params', $message) && $message['params'] !== null) {
            if (is_array($message['params']) && !(array_is_list($message['params']) && $message['params'] !== [])) {
                $params = $message['params'];
            }
        }
        $meta = is_array($params['_meta'] ?? null) ? $params['_meta'] : null;
        $bodyVersion = isset($meta['io.modelcontextprotocol/protocolVersion']) && is_string($meta['io.modelcontextprotocol/protocolVersion'])
            ? $meta['io.modelcontextprotocol/protocolVersion']
            : null;

        $headerVersion = $request->header('mcp-protocol-version');
        $headerVersion = $headerVersion !== null ? trim($headerVersion) : null;
        $headerVersion = $headerVersion === '' ? null : $headerVersion;
        $sessionHeader = $request->header('mcp-session-id');
        $sessionHeader = $sessionHeader !== null ? trim($sessionHeader) : null;
        $sessionHeader = $sessionHeader === '' ? null : $sessionHeader;

        $supported = $this->server->supportedVersions();
        $legacyVersions = $this->server->legacyVersions();

        // Era detection: initialize always selects legacy semantics; an explicit session selects legacy;
        // a legacy protocol version value selects legacy; modern _meta / headers / server/discover select modern.
        $modern = false;
        if ($sessionHeader === null) {
            if ($method === 'server/discover') {
                $modern = true;
            } elseif ($headerVersion !== null) {
                // A modern version header selects the modern era even for legacy-only method names.
                $modern = !in_array($headerVersion, $legacyVersions, true);
            } elseif ($method !== 'initialize' && $bodyVersion !== null) {
                $modern = !in_array($bodyVersion, $legacyVersions, true);
            }
        }

        try {
            if ($modern) {
                return $this->handleModern($request, $message, $token, $traceId, $id, $hasId, $headerVersion, $bodyVersion, $meta, $supported, $legacyVersions);
            }
            return $this->handleLegacy($request, $message, $token, $traceId, $id, $hasId, $headerVersion, $sessionHeader);
        } catch (McpException $e) {
            return $this->error($e->httpStatus, $e->jsonRpcCode, $e->getMessage(), $e->data, $id, $e->headers);
        } catch (\Throwable $e) {
            $this->logger->error('mcp.internal_error', [
                'exception' => $e::class,
                'message' => $e->getMessage(),
                'file' => basename($e->getFile()) . ':' . $e->getLine(),
                'trace_id' => $traceId,
            ]);
            return $this->error(500, JsonRpc::APP_INTERNAL_ERROR, 'Internal server error.', null, $id);
        }
    }

    /**
     * @param array<string, mixed> $message
     * @param array{id: string, scopes: list<string>} $token
     * @param array<string, mixed>|null $meta
     * @param list<string> $supported
     * @param list<string> $legacyVersions
     */
    private function handleModern(
        HttpRequest $request,
        array $message,
        array $token,
        string $traceId,
        int|string|null $id,
        bool $hasId,
        ?string $headerVersion,
        ?string $bodyVersion,
        ?array $meta,
        array $supported,
        array $legacyVersions,
    ): HttpResponse {
        $method = (string) $message['method'];

        // 1. Protocol version header and body agreement.
        if ($headerVersion === null) {
            throw new McpException(400, JsonRpc::HEADER_MISMATCH, 'Header mismatch: missing required MCP-Protocol-Version header.');
        }
        if (!in_array($headerVersion, $supported, true)) {
            throw new McpException(400, JsonRpc::UNSUPPORTED_PROTOCOL_VERSION, 'Unsupported protocol version', [
                'supported' => $supported,
                'requested' => $headerVersion,
            ]);
        }
        if ($bodyVersion === null) {
            throw new McpException(400, JsonRpc::HEADER_MISMATCH, 'Header mismatch: params._meta["io.modelcontextprotocol/protocolVersion"] is missing.');
        }
        if ($bodyVersion !== $headerVersion) {
            throw new McpException(400, JsonRpc::HEADER_MISMATCH, sprintf(
                'Header mismatch: MCP-Protocol-Version header "%s" does not match body protocolVersion "%s".',
                $headerVersion,
                $bodyVersion
            ));
        }

        // 2. Required per-request _meta fields (clientCapabilities).
        if ($meta === null || !array_key_exists('io.modelcontextprotocol/clientCapabilities', $meta) || !is_array($meta['io.modelcontextprotocol/clientCapabilities'])) {
            throw new McpException(400, JsonRpc::INVALID_PARAMS, 'Invalid params: params._meta["io.modelcontextprotocol/clientCapabilities"] is required.');
        }

        // 3. Mirrored standard headers must match the body (headers are validated after parsing body).
        $headerMethod = $request->header('mcp-method');
        if ($headerMethod === null || trim($headerMethod) === '') {
            throw new McpException(400, JsonRpc::HEADER_MISMATCH, 'Header mismatch: missing required Mcp-Method header.');
        }
        if (trim($headerMethod) !== $method) {
            throw new McpException(400, JsonRpc::HEADER_MISMATCH, sprintf(
                'Header mismatch: Mcp-Method header "%s" does not match body method "%s".',
                trim($headerMethod),
                $method
            ));
        }
        if ($method === 'tools/call' || in_array($method, self::LEGACY_NAME_METHODS, true)) {
            $headerName = $request->header('mcp-name');
            if ($headerName === null || trim($headerName) === '') {
                throw new McpException(400, JsonRpc::HEADER_MISMATCH, 'Header mismatch: missing required Mcp-Name header.');
            }
            $decodedName = $this->decodeHeaderValue(trim($headerName));
            if ($decodedName === null) {
                throw new McpException(400, JsonRpc::HEADER_MISMATCH, 'Header mismatch: Mcp-Name header is malformed or not valid UTF-8.');
            }
            if ($method === 'tools/call') {
                $params = is_array($message['params'] ?? null) ? $message['params'] : [];
                $bodyName = $params['name'] ?? null;
                if (!is_string($bodyName) || $bodyName === '') {
                    throw new McpException(200, JsonRpc::INVALID_PARAMS, 'Invalid params: tools/call requires a non-empty string "name".');
                }
                if ($decodedName !== $bodyName) {
                    throw new McpException(400, JsonRpc::HEADER_MISMATCH, sprintf(
                        'Header mismatch: Mcp-Name header "%s" does not match body value "%s".',
                        $decodedName,
                        $bodyName
                    ));
                }
            }
        }

        // 4. Notifications (no id) are acknowledged without side effects.
        if (!$hasId) {
            return HttpResponse::empty(202);
        }

        $client = $this->validator->clientSummary($request);
        $context = [
            'token_id' => $token['id'],
            'token_scopes' => $token['scopes'],
            'client' => $client,
            'client_info' => $this->extractClientInfo($meta),
            'request_id' => $traceId,
            'rpc_id' => $id,
            'session_id' => null,
            'protocol_version' => $headerVersion,
            'era' => 'modern',
        ];

        $response = $this->server->handleModern($message, $token['scopes'], $context);
        $this->logger->debug('mcp.request', [
            'method' => $method,
            'era' => 'modern',
            'token_id' => $token['id'],
            'trace_id' => $traceId,
        ]);

        return HttpResponse::json($response, 200);
    }

    /**
     * @param array<string, mixed> $message
     * @param array{id: string, scopes: list<string>} $token
     */
    private function handleLegacy(
        HttpRequest $request,
        array $message,
        array $token,
        string $traceId,
        int|string|null $id,
        bool $hasId,
        ?string $headerVersion,
        ?string $sessionHeader,
    ): HttpResponse {
        $method = (string) $message['method'];
        $client = $this->validator->clientSummary($request);

        if ($method === 'initialize') {
            if (!$hasId) {
                throw new McpException(400, JsonRpc::INVALID_REQUEST, 'Invalid Request: initialize must be a request with an id.');
            }
            if ($this->config->get('mcp.legacy_sessions') !== true) {
                throw new McpException(400, JsonRpc::UNSUPPORTED_PROTOCOL_VERSION, 'Legacy initialize is disabled on this server; use protocol version 2026-07-28.', [
                    'supported' => $this->server->supportedVersions(),
                ]);
            }
            $params = is_array($message['params'] ?? null) && !(array_is_list($message['params']) && $message['params'] !== [])
                ? $message['params']
                : [];
            $initialized = $this->server->initialize($params, $token['id']);
            $session = $initialized['session'];

            $this->audit->record('session.created', [
                'token_id' => $token['id'],
                'session_id' => $session['id'],
                'protocol_version' => $session['protocol_version'],
                'client' => $client,
            ], 'info');
            $this->logger->debug('mcp.request', [
                'method' => 'initialize',
                'era' => 'legacy',
                'protocol_version' => $session['protocol_version'],
                'token_id' => $token['id'],
                'trace_id' => $traceId,
            ]);

            return HttpResponse::json(JsonRpc::success($id, $initialized['result']), 200, [
                'Mcp-Session-Id' => (string) $session['id'],
            ]);
        }

        if ($this->config->get('mcp.legacy_sessions') !== true) {
            return $this->error(400, JsonRpc::APP_BAD_REQUEST, 'Legacy sessions are disabled on this server; use protocol version 2026-07-28.', null, $id);
        }
        if ($sessionHeader === null) {
            return $this->error(400, JsonRpc::APP_BAD_REQUEST, 'Bad Request: missing Mcp-Session-Id header. Send initialize first.', null, $id);
        }
        $session = $this->sessions->get($sessionHeader, $token['id']);
        if ($session === null) {
            return $this->error(404, JsonRpc::APP_NOT_FOUND, 'Session not found, expired, or not owned by this token. Send initialize again.', null, $id);
        }
        if ($headerVersion !== null) {
            if (!in_array($headerVersion, $this->server->supportedVersions(), true) || $headerVersion !== $session['protocol_version']) {
                return $this->error(400, JsonRpc::UNSUPPORTED_PROTOCOL_VERSION, 'Unsupported or mismatched protocol version for this session.', [
                    'supported' => [$session['protocol_version']],
                    'requested' => $headerVersion,
                ], $id);
            }
        }

        // Legacy notifications (e.g. notifications/initialized) are accepted with 202 and no body.
        if (!$hasId) {
            return HttpResponse::empty(202);
        }

        $context = [
            'token_id' => $token['id'],
            'token_scopes' => $token['scopes'],
            'client' => $client,
            'client_info' => is_array($session['client_info'] ?? null) ? $session['client_info'] : [],
            'request_id' => $traceId,
            'rpc_id' => $id,
            'session_id' => $session['id'],
            'protocol_version' => $session['protocol_version'],
            'era' => 'legacy',
        ];

        $response = $this->server->handleLegacy($message, $session, $token['scopes'], $context);
        $this->logger->debug('mcp.request', [
            'method' => $method,
            'era' => 'legacy',
            'protocol_version' => $session['protocol_version'],
            'token_id' => $token['id'],
            'trace_id' => $traceId,
        ]);

        return HttpResponse::json($response, 200);
    }

    /**
     * @param array{id: string, scopes: list<string>} $token
     */
    private function handleDelete(HttpRequest $request, array $token): HttpResponse
    {
        if ($this->config->get('mcp.legacy_sessions') !== true) {
            return $this->error(405, JsonRpc::APP_METHOD_NOT_ALLOWED, 'Method not allowed. Legacy session termination is disabled.', null, null, ['Allow' => 'POST']);
        }
        $sessionId = trim((string) $request->header('mcp-session-id', ''));
        if ($sessionId === '') {
            return $this->error(400, JsonRpc::APP_BAD_REQUEST, 'Missing Mcp-Session-Id header.');
        }
        $session = $this->sessions->get($sessionId, $token['id']);
        if ($session === null) {
            return $this->error(404, JsonRpc::APP_NOT_FOUND, 'Session not found or expired.');
        }
        $this->sessions->delete($sessionId);
        $this->audit->record('session.terminated', [
            'token_id' => $token['id'],
            'session_id' => $sessionId,
            'client' => $this->validator->clientSummary($request),
        ], 'info');
        return HttpResponse::empty(204);
    }

    /**
     * @param array<string, mixed>|null $meta
     * @return array{name: string, version: string}
     */
    private function extractClientInfo(?array $meta): array
    {
        $info = $meta['io.modelcontextprotocol/clientInfo'] ?? null;
        if (!is_array($info)) {
            return ['name' => '', 'version' => ''];
        }
        return [
            'name' => substr((string) ($info['name'] ?? ''), 0, 100),
            'version' => substr((string) ($info['version'] ?? ''), 0, 50),
        ];
    }

    private function decodeHeaderValue(string $value): ?string
    {
        if (str_starts_with($value, '=?base64?') && str_ends_with($value, '?=')) {
            $encoded = substr($value, 9, -2);
            $decoded = base64_decode($encoded, true);
            if ($decoded === false || !$this->validUtf8($decoded)) {
                return null;
            }
            return $decoded;
        }
        if (preg_match('/[\x00-\x1F\x7F]/', $value) === 1 || !$this->validUtf8($value)) {
            return null;
        }
        return $value;
    }

    private function validUtf8(string $value): bool
    {
        if (function_exists('mb_check_encoding')) {
            return mb_check_encoding($value, 'UTF-8');
        }
        return preg_match('//u', $value) === 1;
    }

    /**
     * @param array<string, string> $headers
     */
    private function error(
        int $status,
        int $code,
        string $message,
        mixed $data = null,
        int|string|null $id = null,
        array $headers = [],
    ): HttpResponse {
        $payload = JsonRpc::error($id, $code, $message, $data);
        return new HttpResponse(
            $status,
            JsonRpc::encode($payload),
            $headers + ['Content-Type' => 'application/json; charset=utf-8']
        );
    }

    private function safeId(mixed $value): int|string|null
    {
        return is_int($value) || (is_string($value) && $value !== '' && strlen($value) <= 200) ? $value : null;
    }
}
