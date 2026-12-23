<?php

declare(strict_types=1);

namespace Assistant\Mcp;

use RuntimeException;

/**
 * Protocol-level MCP failure carrying the HTTP status and JSON-RPC error details.
 */
final class McpException extends RuntimeException
{
    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        public readonly int $httpStatus,
        public readonly int $jsonRpcCode,
        string $message,
        public readonly mixed $data = null,
        public readonly array $headers = [],
    ) {
        parent::__construct($message);
    }
}
