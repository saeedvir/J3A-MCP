<?php

declare(strict_types=1);

namespace Assistant\Mcp\Tool;

use Assistant\Exception\ToolException;

/**
 * Strict argument validation for tool handlers. Violations are reported as tool execution
 * errors (isError: true) so the model can correct its arguments and retry.
 */
final class Input
{
    /**
     * @param array<string, mixed> $args
     * @param list<string> $allowed
     */
    public static function assertKnown(array $args, array $allowed): void
    {
        foreach ($args as $key => $_) {
            if (!is_string($key) || !in_array($key, $allowed, true)) {
                throw new ToolException(sprintf('Unknown argument "%s". Allowed arguments: %s.', (string) $key, implode(', ', $allowed)));
            }
        }
    }

    /**
     * @param array<string, mixed> $args
     */
    public static function requiredString(array $args, string $key, int $max = 8192, int $min = 0): string
    {
        if (!array_key_exists($key, $args) || $args[$key] === null) {
            throw new ToolException(sprintf('Missing required argument "%s".', $key));
        }
        return self::asString($args[$key], $key, $min, $max);
    }

    /**
     * @param array<string, mixed> $args
     */
    public static function optionalString(array $args, string $key, string $default, int $max = 8192, int $min = 0): string
    {
        if (!array_key_exists($key, $args) || $args[$key] === null) {
            return $default;
        }
        return self::asString($args[$key], $key, $min, $max);
    }

    /**
     * @param array<string, mixed> $args
     */
    public static function nullableString(array $args, string $key, int $max = 8192, int $min = 0): ?string
    {
        if (!array_key_exists($key, $args) || $args[$key] === null) {
            return null;
        }
        return self::asString($args[$key], $key, $min, $max);
    }

    /**
     * @param array<string, mixed> $args
     */
    public static function requiredInt(array $args, string $key, ?int $min = null, ?int $max = null): int
    {
        if (!array_key_exists($key, $args) || $args[$key] === null) {
            throw new ToolException(sprintf('Missing required argument "%s".', $key));
        }
        return self::asInt($args[$key], $key, $min, $max);
    }

    /**
     * @param array<string, mixed> $args
     */
    public static function optionalInt(array $args, string $key, int $default, ?int $min = null, ?int $max = null): int
    {
        if (!array_key_exists($key, $args) || $args[$key] === null) {
            return $default;
        }
        return self::asInt($args[$key], $key, $min, $max);
    }

    /**
     * @param array<string, mixed> $args
     */
    public static function nullableInt(array $args, string $key, ?int $min = null, ?int $max = null): ?int
    {
        if (!array_key_exists($key, $args) || $args[$key] === null) {
            return null;
        }
        return self::asInt($args[$key], $key, $min, $max);
    }

    /**
     * @param array<string, mixed> $args
     */
    public static function optionalBool(array $args, string $key, bool $default): bool
    {
        if (!array_key_exists($key, $args) || $args[$key] === null) {
            return $default;
        }
        if (!is_bool($args[$key])) {
            throw new ToolException(sprintf('Argument "%s" must be a boolean.', $key));
        }
        return $args[$key];
    }

    /**
     * @param array<string, mixed> $args
     * @param list<string> $default
     * @return list<string>
     */
    public static function optionalStringList(
        array $args,
        string $key,
        array $default = [],
        int $maxItems = 1000,
        bool $allowEmpty = true,
    ): array {
        if (!array_key_exists($key, $args) || $args[$key] === null) {
            return $default;
        }
        return self::asStringList($args[$key], $key, $maxItems, $allowEmpty);
    }

    /**
     * @param array<string, mixed> $args
     * @return list<string>
     */
    public static function requiredStringList(array $args, string $key, int $maxItems = 1000, bool $allowEmpty = false): array
    {
        if (!array_key_exists($key, $args) || $args[$key] === null) {
            throw new ToolException(sprintf('Missing required argument "%s".', $key));
        }
        return self::asStringList($args[$key], $key, $maxItems, $allowEmpty);
    }

    private static function asString(mixed $value, string $key, int $min, int $max): string
    {
        if (!is_string($value)) {
            throw new ToolException(sprintf('Argument "%s" must be a string.', $key));
        }
        $length = strlen($value);
        if ($length < $min || $length > $max) {
            throw new ToolException(sprintf('Argument "%s" must be between %d and %d bytes (got %d).', $key, $min, $max, $length));
        }
        return $value;
    }

    private static function asInt(mixed $value, string $key, ?int $min, ?int $max): int
    {
        if (is_float($value) && is_finite($value) && floor($value) === $value && abs($value) <= 9.007199254740992E15) {
            $value = (int) $value;
        }
        if (!is_int($value)) {
            throw new ToolException(sprintf('Argument "%s" must be an integer.', $key));
        }
        if ($min !== null && $value < $min) {
            throw new ToolException(sprintf('Argument "%s" must be at least %d.', $key, $min));
        }
        if ($max !== null && $value > $max) {
            throw new ToolException(sprintf('Argument "%s" must be at most %d.', $key, $max));
        }
        return $value;
    }

    /**
     * @return list<string>
     */
    private static function asStringList(mixed $value, string $key, int $maxItems, bool $allowEmpty): array
    {
        if (!is_array($value) || (!array_is_list($value) && $value !== [])) {
            throw new ToolException(sprintf('Argument "%s" must be an array of strings.', $key));
        }
        if ($value === [] && !$allowEmpty) {
            throw new ToolException(sprintf('Argument "%s" must contain at least one item.', $key));
        }
        if (count($value) > $maxItems) {
            throw new ToolException(sprintf('Argument "%s" must contain at most %d items.', $key, $maxItems));
        }
        $out = [];
        foreach ($value as $item) {
            if (!is_string($item) || $item === '' || strlen($item) > 4096) {
                throw new ToolException(sprintf('Argument "%s" must contain only non-empty strings up to 4096 bytes.', $key));
            }
            $out[] = $item;
        }
        return $out;
    }
}
