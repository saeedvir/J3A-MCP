<?php

declare(strict_types=1);

namespace Assistant\Mcp\Tool;

use Closure;

/**
 * Tool backed by a closure. Used by grouped tool providers to keep each tool compact.
 */
final class ClosureTool implements ToolInterface
{
    /**
     * @param array<string, mixed> $inputSchema
     * @param list<string> $requiredScopes
     * @param array<string, bool> $annotations
     * @param Closure(array<string, mixed>, array<string, mixed>): array<string, mixed> $handler
     */
    public function __construct(
        private readonly string $name,
        private readonly string $title,
        private readonly string $description,
        private readonly array $inputSchema,
        private readonly array $requiredScopes,
        private readonly Closure $handler,
        private readonly array $annotations = [],
    ) {
    }

    public function name(): string
    {
        return $this->name;
    }

    public function definition(): array
    {
        return [
            'name' => $this->name,
            'title' => $this->title,
            'description' => $this->description,
            'inputSchema' => $this->inputSchema,
            'annotations' => $this->annotations,
        ];
    }

    public function requiredScopes(): array
    {
        return $this->requiredScopes;
    }

    public function execute(array $arguments, array $context): array
    {
        return ($this->handler)($arguments, $context);
    }
}
