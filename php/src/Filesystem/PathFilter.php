<?php

declare(strict_types=1);

namespace Assistant\Filesystem;

use Assistant\Core\Config;

/**
 * Glob-based include/exclude filtering combined with configured default exclusions.
 */
final class PathFilter
{
    /** @var list<string> */
    private array $include;

    /** @var list<string> */
    private array $exclude;

    /** @var list<string> */
    private array $excludeDirs;

    /** @var list<string> */
    private array $excludeFiles;

    /**
     * @param list<string> $include
     * @param list<string> $exclude
     */
    public function __construct(array $include, array $exclude, Config $config)
    {
        $this->include = array_values(array_filter($include, static fn ($p) => is_string($p) && $p !== ''));
        $this->exclude = array_values(array_filter($exclude, static fn ($p) => is_string($p) && $p !== ''));
        $this->excludeDirs = $config->get('exclude.directories', []);
        $this->excludeFiles = $config->get('exclude.files', []);
    }

    public function isExcludedDirectory(string $relative, string $name): bool
    {
        return self::matchesAny($this->excludeDirs, $relative, $name)
            || self::matchesAny($this->exclude, $relative, $name);
    }

    public function isExcludedFile(string $relative, string $name): bool
    {
        return self::matchesAny($this->excludeFiles, $relative, $name)
            || self::matchesAny($this->exclude, $relative, $name);
    }

    public function matchesInclude(string $relative, string $name): bool
    {
        return $this->include === [] || self::matchesAny($this->include, $relative, $name);
    }

    /**
     * @param list<string> $patterns
     */
    public static function matchesAny(array $patterns, string $relative, string $name): bool
    {
        foreach ($patterns as $pattern) {
            if (self::globMatch($pattern, $relative, $name)) {
                return true;
            }
        }
        return false;
    }

    public static function globMatch(string $pattern, string $relative, string $name): bool
    {
        $pattern = str_replace('\\', '/', trim($pattern));
        if ($pattern === '') {
            return false;
        }
        if (str_starts_with($pattern, '**/')) {
            $tail = substr($pattern, 3);
            if (fnmatch($pattern, $relative) || fnmatch($tail, $relative) || fnmatch($tail, $name)) {
                return true;
            }
        }
        if (!str_contains($pattern, '/')) {
            return fnmatch($pattern, $name) || fnmatch($pattern, $relative);
        }
        return fnmatch($pattern, $relative);
    }
}
