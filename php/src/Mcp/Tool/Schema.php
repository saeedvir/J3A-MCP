<?php

declare(strict_types=1);

namespace Assistant\Mcp\Tool;

/**
 * Small builders for JSON Schema (2020-12) tool input schemas.
 */
final class Schema
{
    /**
     * @param array<string, array<string, mixed>> $properties
     * @param list<string> $required
     * @return array<string, mixed>
     */
    public static function object(array $properties, array $required = []): array
    {
        $schema = [
            'type' => 'object',
            'properties' => $properties === [] ? (object) [] : $properties,
            'additionalProperties' => false,
        ];
        if ($required !== []) {
            $schema['required'] = array_values($required);
        }
        return $schema;
    }

    /**
     * @param list<string>|null $enum
     * @return array<string, mixed>
     */
    public static function string(string $description, ?int $minLength = null, ?int $maxLength = null, ?array $enum = null, ?string $default = null): array
    {
        $schema = ['type' => 'string', 'description' => $description];
        if ($minLength !== null) {
            $schema['minLength'] = $minLength;
        }
        if ($maxLength !== null) {
            $schema['maxLength'] = $maxLength;
        }
        if ($enum !== null) {
            $schema['enum'] = array_values($enum);
        }
        if ($default !== null) {
            $schema['default'] = $default;
        }
        return $schema;
    }

    /**
     * @return array<string, mixed>
     */
    public static function integer(string $description, ?int $minimum = null, ?int $maximum = null, ?int $default = null): array
    {
        $schema = ['type' => 'integer', 'description' => $description];
        if ($minimum !== null) {
            $schema['minimum'] = $minimum;
        }
        if ($maximum !== null) {
            $schema['maximum'] = $maximum;
        }
        if ($default !== null) {
            $schema['default'] = $default;
        }
        return $schema;
    }

    /**
     * @return array<string, mixed>
     */
    public static function boolean(string $description, bool $default): array
    {
        return ['type' => 'boolean', 'description' => $description, 'default' => $default];
    }

    /**
     * @param list<string>|null $default
     * @return array<string, mixed>
     */
    public static function stringList(string $description, ?int $maxItems = null, ?array $default = null, int $minItems = 0): array
    {
        $schema = [
            'type' => 'array',
            'description' => $description,
            'items' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 4096],
        ];
        if ($minItems > 0) {
            $schema['minItems'] = $minItems;
        }
        if ($maxItems !== null) {
            $schema['maxItems'] = $maxItems;
        }
        if ($default !== null) {
            $schema['default'] = array_values($default);
        }
        return $schema;
    }

    public static function nullableString(string $description, ?int $maxLength = null): array
    {
        return ['type' => ['string', 'null'], 'description' => $description] + ($maxLength !== null ? ['maxLength' => $maxLength] : []);
    }
}
