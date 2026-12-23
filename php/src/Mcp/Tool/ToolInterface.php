<?php

declare(strict_types=1);

namespace Assistant\Mcp\Tool;

/**
 * A tool exposed over MCP.
 */
interface ToolInterface
{
    public function name(): string;

    /**
     * MCP tool definition: name, title, description, inputSchema, annotations.
     *
     * @return array<string, mixed>
     */
    public function definition(): array;

    /**
     * Permission scopes that must all be granted to the calling token.
     *
     * @return list<string>
     */
    public function requiredScopes(): array;

    /**
     * Execute the tool and return structured result data.
     *
     * @param array<string, mixed> $arguments Validated arguments.
     * @param array<string, mixed> $context Request/token/client identifiers for auditing.
     * @return array<string, mixed>
     */
    public function execute(array $arguments, array $context): array;
}
