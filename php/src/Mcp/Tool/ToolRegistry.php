<?php

declare(strict_types=1);

namespace Assistant\Mcp\Tool;

/**
 * Ordered, name-indexed collection of MCP tools.
 */
final class ToolRegistry
{
    /** @var array<string, ToolInterface> */
    private array $tools = [];

    public function register(ToolInterface $tool): void
    {
        $name = $tool->name();
        if (preg_match('/^[A-Za-z0-9_.-]{1,128}$/', $name) !== 1) {
            throw new \InvalidArgumentException(sprintf('Invalid tool name: %s', $name));
        }
        if (isset($this->tools[$name])) {
            throw new \InvalidArgumentException(sprintf('Duplicate tool registration: %s', $name));
        }
        $this->tools[$name] = $tool;
    }

    public function get(string $name): ?ToolInterface
    {
        return $this->tools[$name] ?? null;
    }

    /**
     * @return list<ToolInterface>
     */
    public function all(): array
    {
        $tools = array_values($this->tools);
        usort($tools, static fn (ToolInterface $a, ToolInterface $b): int => strcmp($a->name(), $b->name()));
        return $tools;
    }

    /**
     * Tools usable with the given effective scopes (every required scope present).
     *
     * @param list<string> $effectiveScopes
     * @return list<ToolInterface>
     */
    public function visibleFor(array $effectiveScopes): array
    {
        return array_values(array_filter(
            $this->all(),
            static fn (ToolInterface $tool): bool => array_diff($tool->requiredScopes(), $effectiveScopes) === []
        ));
    }
}
