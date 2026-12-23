<?php

declare(strict_types=1);

namespace Assistant\Filesystem;

use Assistant\Exception\PathException;

/**
 * Pure lexical path handling relative to a single workspace root.
 * It never touches the filesystem; PathGuard performs authorization.
 */
final class PathResolver
{
    private readonly string $root;

    public function __construct(string $workspaceRoot)
    {
        $this->root = rtrim(str_replace('\\', '/', $workspaceRoot), '/');
    }

    public function root(): string
    {
        return $this->root;
    }

    /**
     * Normalize a client-supplied workspace-relative path. Absolute paths and any ".." segment are rejected.
     */
    public function normalizeRelative(string $path): string
    {
        if (str_contains($path, "\0")) {
            throw new PathException('Path contains a null byte.');
        }
        if (strlen($path) > 4096) {
            throw new PathException('Path is too long.');
        }
        $path = str_replace('\\', '/', $path);
        if (str_starts_with($path, '/') || preg_match('~^[A-Za-z]:~', $path) === 1) {
            throw new PathException('Absolute paths are not allowed; use a workspace-relative path.');
        }

        $segments = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                throw new PathException('Path traversal ("..") is not allowed.');
            }
            if (strlen($segment) > 255) {
                throw new PathException('A path segment is too long.');
            }
            if (str_contains($segment, ':') || preg_match('/[\x00-\x1F\x7F]/', $segment) === 1) {
                throw new PathException('A path segment contains characters that are not allowed.');
            }
            if (DIRECTORY_SEPARATOR === '\\') {
                // Windows: reject alternate data streams, trailing dots/spaces and reserved device names.
                if (rtrim($segment, '. ') !== $segment) {
                    throw new PathException('A path segment ends with a dot or space, which is not allowed on this platform.');
                }
                $stem = strtoupper(explode('.', $segment, 2)[0]);
                if (in_array($stem, ['CON', 'PRN', 'AUX', 'NUL', 'COM1', 'COM2', 'COM3', 'COM4', 'COM5', 'COM6', 'COM7', 'COM8', 'COM9', 'LPT1', 'LPT2', 'LPT3', 'LPT4', 'LPT5', 'LPT6', 'LPT7', 'LPT8', 'LPT9'], true)) {
                    throw new PathException('A path segment uses a reserved device name.');
                }
            }
            $segments[] = $segment;
        }

        return $segments === [] ? '.' : implode('/', $segments);
    }

    public function absolute(string $relative): string
    {
        $relative = $this->normalizeRelative($relative);
        return $relative === '.' ? $this->root : $this->root . '/' . $relative;
    }

    public function isWithin(string $absolute): bool
    {
        $absolute = str_replace('\\', '/', $absolute);
        return $absolute === $this->root || str_starts_with($absolute, $this->root . '/');
    }

    /**
     * Convert an absolute path inside the workspace to a relative path, or null when outside.
     */
    public function relativeFromAbsolute(string $absolute): ?string
    {
        $absolute = rtrim(str_replace('\\', '/', $absolute), '/');
        if ($absolute === $this->root) {
            return '.';
        }
        if (!str_starts_with($absolute, $this->root . '/')) {
            return null;
        }
        return substr($absolute, strlen($this->root) + 1);
    }
}
