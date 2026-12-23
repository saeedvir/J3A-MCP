<?php

declare(strict_types=1);

namespace Assistant\Mcp;

use Assistant\Core\Config;
use Assistant\Exception\ToolNotFoundException;
use Assistant\Mcp\Tool\ToolDispatcher;
use Assistant\Security\SessionStore;

/**
 * Protocol logic for the dual-era MCP server:
 *  - Modern (2026-07-28): stateless requests with per-request _meta, resultType on every result.
 *  - Legacy (2025-11-25 / 2025-06-18 / 2025-03-26): initialize handshake + session-scoped calls.
 */
final class McpServer
{
    public const MODERN_VERSION = '2026-07-28';

    public function __construct(
        private readonly Config $config,
        private readonly ToolDispatcher $dispatcher,
        private readonly SessionStore $sessions,
    ) {
    }

    /** @return list<string> */
    public function supportedVersions(): array
    {
        return array_values($this->config->get('mcp.supported_versions', [self::MODERN_VERSION]));
    }

    /** @return list<string> */
    public function legacyVersions(): array
    {
        return array_values(array_filter(
            $this->supportedVersions(),
            static fn (string $version): bool => $version !== self::MODERN_VERSION
        ));
    }

    /** @return array{name: string, version: string} */
    public function serverInfo(): array
    {
        return [
            'name' => (string) $this->config->get('app.name'),
            'version' => (string) $this->config->get('app.version'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function discoverResult(): array
    {
        return [
            'resultType' => 'complete',
            'supportedVersions' => $this->supportedVersions(),
            'capabilities' => ['tools' => (object) []],
            '_meta' => ['io.modelcontextprotocol/serverInfo' => $this->serverInfo()],
            'instructions' => (string) $this->config->get('mcp.instructions'),
            'ttlMs' => 600000,
            'cacheScope' => 'public',
        ];
    }

    /**
     * Legacy initialize handshake. Negotiates the highest supported legacy version when the
     * requested one is unsupported, creates a session and returns the initialize result.
     *
     * @param array<string, mixed> $params
     * @return array{result: array<string, mixed>, session: array<string, mixed>}
     */
    public function initialize(array $params, string $tokenId): array
    {
        $legacy = $this->legacyVersions();
        if ($legacy === []) {
            throw new McpException(400, JsonRpc::UNSUPPORTED_PROTOCOL_VERSION, 'Legacy initialize is not supported by this server.', [
                'supported' => $this->supportedVersions(),
            ]);
        }
        $requested = $params['protocolVersion'] ?? null;
        $negotiated = is_string($requested) && in_array($requested, $legacy, true) ? $requested : $legacy[0];

        $clientInfo = [];
        if (isset($params['clientInfo']) && is_array($params['clientInfo'])) {
            $clientInfo = [
                'name' => substr((string) ($params['clientInfo']['name'] ?? ''), 0, 100),
                'version' => substr((string) ($params['clientInfo']['version'] ?? ''), 0, 50),
            ];
        }
        $session = $this->sessions->create($tokenId, $negotiated, $clientInfo);

        return [
            'result' => [
                'protocolVersion' => $negotiated,
                'capabilities' => ['tools' => (object) []],
                'serverInfo' => $this->serverInfo(),
                'instructions' => (string) $this->config->get('mcp.instructions'),
            ],
            'session' => $session,
        ];
    }

    /**
     * Dispatch a modern (2026-07-28) JSON-RPC request.
     *
     * @param array<string, mixed> $message
     * @param list<string> $tokenScopes
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function handleModern(array $message, array $tokenScopes, array $context): array
    {
        $id = $message['id'];
        $method = (string) $message['method'];
        $params = $this->params($message);

        $result = match ($method) {
            'server/discover' => $this->discoverResult(),
            'ping' => $this->modernResult([]),
            'tools/list' => $this->modernResult([
                'tools' => $this->listTools($params, $tokenScopes),
                // The visible tool list depends on the caller's token scopes, so it is private
                // and revalidated quickly rather than shared across clients.
                'ttlMs' => 60000,
                'cacheScope' => 'private',
            ]),
            'tools/call' => $this->modernResult($this->callTool($params, $tokenScopes, $context)),
            default => throw new McpException(404, JsonRpc::METHOD_NOT_FOUND, 'Method not found: ' . $method),
        };

        return JsonRpc::success($id, $result);
    }

    /**
     * Dispatch a legacy session-scoped JSON-RPC request.
     *
     * @param array<string, mixed> $message
     * @param array<string, mixed> $session
     * @param list<string> $tokenScopes
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function handleLegacy(array $message, array $session, array $tokenScopes, array $context): array
    {
        $id = $message['id'];
        $method = (string) $message['method'];
        $params = $this->params($message);

        $result = match ($method) {
            'ping' => (object) [],
            'tools/list' => ['tools' => $this->listTools($params, $tokenScopes)],
            'tools/call' => $this->callTool($params, $tokenScopes, $context),
            default => throw new McpException(200, JsonRpc::METHOD_NOT_FOUND, 'Method not found: ' . $method),
        };

        return JsonRpc::success($id, $result);
    }

    /**
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    private function modernResult(array $result): array
    {
        $meta = ['io.modelcontextprotocol/serverInfo' => $this->serverInfo()];
        if (isset($result['_meta']) && is_array($result['_meta'])) {
            $meta = $result['_meta'] + $meta;
        }
        $result['_meta'] = $meta;
        return ['resultType' => 'complete'] + $result;
    }

    /**
     * @param array<string, mixed> $params
     * @param list<string> $tokenScopes
     * @return list<array<string, mixed>>
     */
    private function listTools(array $params, array $tokenScopes): array
    {
        if (array_key_exists('cursor', $params) && $params['cursor'] !== null && $params['cursor'] !== '') {
            throw new McpException(200, JsonRpc::INVALID_PARAMS, 'Invalid cursor: this server returns all available tools in a single page.');
        }
        return array_values($this->dispatcher->definitionsFor($tokenScopes));
    }

    /**
     * @param array<string, mixed> $params
     * @param list<string> $tokenScopes
     * @param array<string, mixed> $context
     * @return array{content: list<array{type: string, text: string}>, structuredContent: mixed, isError: bool}
     */
    private function callTool(array $params, array $tokenScopes, array $context): array
    {
        if (!array_key_exists('name', $params) || !is_string($params['name']) || trim($params['name']) === '') {
            throw new McpException(200, JsonRpc::INVALID_PARAMS, 'Invalid params: tools/call requires a non-empty string "name".');
        }
        $arguments = [];
        if (array_key_exists('arguments', $params) && $params['arguments'] !== null) {
            if (!is_array($params['arguments']) || (array_is_list($params['arguments']) && $params['arguments'] !== [])) {
                throw new McpException(200, JsonRpc::INVALID_PARAMS, 'Invalid params: "arguments" must be an object.');
            }
            $arguments = $params['arguments'];
        }
        try {
            return $this->dispatcher->call($params['name'], $arguments, $tokenScopes, $context);
        } catch (ToolNotFoundException $e) {
            throw new McpException(200, JsonRpc::INVALID_PARAMS, $e->getMessage());
        }
    }

    /**
     * @param array<string, mixed> $message
     * @return array<string, mixed>
     */
    private function params(array $message): array
    {
        if (!array_key_exists('params', $message) || $message['params'] === null) {
            return [];
        }
        $params = $message['params'];
        if (!is_array($params) || (array_is_list($params) && $params !== [])) {
            throw new McpException(200, JsonRpc::INVALID_PARAMS, 'Invalid params: "params" must be an object.');
        }
        return $params;
    }
}
