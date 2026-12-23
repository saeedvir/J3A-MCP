<?php

declare(strict_types=1);

namespace Assistant\Mcp\Tool;

use Assistant\Exception\AssistantException;
use Assistant\Exception\ToolNotFoundException;
use Assistant\Logging\AuditLogger;
use Assistant\Logging\Logger;
use Assistant\Security\Authorization;

/**
 * Authorizes and executes tool calls, translating outcomes into MCP CallToolResult payloads.
 * Domain failures become tool execution errors (isError: true); unknown/unauthorized tools
 * become JSON-RPC Invalid params errors at the protocol layer.
 */
final class ToolDispatcher
{
    public function __construct(
        private readonly ToolRegistry $registry,
        private readonly Authorization $authorization,
        private readonly AuditLogger $audit,
        private readonly Logger $logger,
    ) {
    }

    /**
     * @param list<string> $tokenScopes
     * @return list<array<string, mixed>>
     */
    public function definitionsFor(array $tokenScopes): array
    {
        $effective = $this->authorization->effectiveScopes($tokenScopes);
        $definitions = [];
        foreach ($this->registry->visibleFor($effective) as $tool) {
            $definitions[] = $tool->definition();
        }
        return $definitions;
    }

    /**
     * @param array<string, mixed> $arguments
     * @param list<string> $tokenScopes
     * @param array<string, mixed> $context
     * @return array{content: list<array{type: string, text: string}>, structuredContent: mixed, isError: bool}
     */
    public function call(string $name, array $arguments, array $tokenScopes, array $context): array
    {
        $tool = $this->registry->get($name);
        if ($tool === null) {
            throw new ToolNotFoundException(sprintf('Unknown tool: %s', $name));
        }
        $effective = $this->authorization->effectiveScopes($tokenScopes);
        if (array_diff($tool->requiredScopes(), $effective) !== []) {
            // Do not disclose tools the caller is not allowed to use.
            throw new ToolNotFoundException(sprintf('Unknown tool: %s', $name));
        }

        $started = hrtime(true);
        try {
            $data = $tool->execute($arguments, $context);
            $durationMs = (int) round((hrtime(true) - $started) / 1_000_000);
            $this->audit->toolCall($name, $arguments, $context, true, $durationMs);
            $definition = $tool->definition();
            if (($definition['annotations']['readOnlyHint'] ?? false) !== true) {
                $target = $arguments['path'] ?? $arguments['archive'] ?? $arguments['source'] ?? $arguments['destination'] ?? '.';
                $this->audit->mutation($name, is_string($target) ? $target : '.', $context);
            }
            $json = json_encode(
                $data,
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE
            );
            return [
                'content' => [['type' => 'text', 'text' => $json === false ? '{}' : $json]],
                'structuredContent' => $data === [] ? (object) [] : $data,
                'isError' => false,
            ];
        } catch (\Throwable $e) {
            $durationMs = (int) round((hrtime(true) - $started) / 1_000_000);
            if ($e instanceof AssistantException) {
                $message = $e->getMessage();
            } else {
                $message = 'Internal tool error.';
                $this->logger->error('tool.internal_error', [
                    'tool' => $name,
                    'exception' => $e::class,
                    'message' => $e->getMessage(),
                    'file' => basename($e->getFile()) . ':' . $e->getLine(),
                ]);
            }
            $this->audit->toolCall($name, $arguments, $context, false, $durationMs, $message);
            return [
                'content' => [['type' => 'text', 'text' => $message]],
                'isError' => true,
            ];
        }
    }
}
