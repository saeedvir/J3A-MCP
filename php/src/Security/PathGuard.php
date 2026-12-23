<?php

declare(strict_types=1);

namespace Assistant\Security;

use Assistant\Core\Config;
use Assistant\Exception\NotFoundException;
use Assistant\Exception\PathException;
use Assistant\Filesystem\PathResolver;
use Assistant\Logging\AuditLogger;

/**
 * Centralized path authorization. Every filesystem tool must resolve paths through this service.
 *
 * Guarantees:
 *  - workspace-relative paths only (no absolute paths, no ".." segments, no null bytes)
 *  - realpath validation against the canonical workspace root (symlink escapes blocked)
 *  - protected server files (config, logs, cache) and configured denied patterns cannot be read/written
 *  - writes never follow a final symbolic link
 */
final class PathGuard
{
    public const MAX_SYMLINK_DEPTH = 40;

    private PathResolver $resolver;
    private string $root;

    /** @var list<string> */
    private array $protectedAbsolute = [];

    /** @var list<string> */
    private array $deniedPatterns;

    public function __construct(
        private readonly Config $config,
        private readonly AuditLogger $audit,
    ) {
        $root = (string) $config->get('workspace.root');
        $this->resolver = new PathResolver($root);
        $this->root = $this->resolver->root();
        $this->deniedPatterns = $config->get('security.denied_paths', []);

        $configPath = realpath($config->configPath());
        if ($configPath !== false) {
            $this->protectedAbsolute[] = $this->normalizeAbsolute($configPath);
        }
        foreach ([$config->get('logging.directory'), $config->get('storage.cache_directory')] as $dir) {
            $real = realpath((string) $dir);
            if ($real !== false) {
                $this->protectedAbsolute[] = $this->normalizeAbsolute($real);
            }
        }
        $this->protectedAbsolute = array_values(array_unique($this->protectedAbsolute));
    }

    public function root(): string
    {
        return $this->root;
    }

    /**
     * Resolve an existing path for reading/listing; final symlinks are followed only when their target stays inside the workspace.
     */
    public function resolveExisting(string $path, bool $allowRoot = true): string
    {
        $relative = $this->lexical($path);
        if ($relative === '.' && !$allowRoot) {
            throw new PathException('The workspace root is not allowed for this operation.');
        }

        $candidate = $this->resolver->absolute($relative);
        $this->assertLexicalAllowed($relative, $candidate);

        $real = realpath($candidate);
        if ($real === false) {
            throw new NotFoundException(sprintf('Path not found: %s', $relative));
        }
        $real = $this->normalizeAbsolute($real);
        $realRelative = $this->resolver->relativeFromAbsolute($real);
        if ($realRelative === null) {
            $this->audit->securityViolation('path.outside_workspace', ['path' => $relative]);
            throw new PathException('Path resolves outside the workspace.');
        }
        $this->assertRealAllowed($relative, $realRelative, $real);

        return $real;
    }

    /**
     * Resolve a directory entry without following a final symlink (used by delete/rename/chmod).
     */
    public function resolveEntry(string $path, bool $allowRoot = true): string
    {
        $relative = $this->lexical($path);
        if ($relative === '.') {
            if (!$allowRoot) {
                throw new PathException('The workspace root is not allowed for this operation.');
            }
            return $this->root;
        }

        $candidate = $this->resolver->absolute($relative);
        $this->assertLexicalAllowed($relative, $candidate);
        if (!file_exists($candidate) && !is_link($candidate)) {
            throw new NotFoundException(sprintf('Path not found: %s', $relative));
        }

        $parentReal = realpath(dirname($candidate));
        if ($parentReal === false) {
            throw new NotFoundException(sprintf('Parent directory not found: %s', $relative));
        }
        $parentReal = $this->normalizeAbsolute($parentReal);
        $parentRelative = $this->resolver->relativeFromAbsolute($parentReal);
        if ($parentRelative === null) {
            $this->audit->securityViolation('path.outside_workspace', ['path' => $relative]);
            throw new PathException('Path resolves outside the workspace.');
        }
        $entry = $parentReal . '/' . basename($candidate);
        $entryRelative = $this->relativeOf($entry);
        $this->assertRealAllowed($relative, $parentRelative, $parentReal);
        $this->assertRealAllowed($relative, $entryRelative, $entry);
        return $entry;
    }

    /**
     * Resolve a target that will be created or overwritten. Existing final symlinks are rejected.
     */
    public function resolveForWrite(string $path, bool $allowRoot = false): string
    {
        $relative = $this->lexical($path);
        if ($relative === '.') {
            if ($allowRoot) {
                return $this->root;
            }
            throw new PathException('A file or directory path inside the workspace is required.');
        }

        $candidate = $this->resolver->absolute($relative);
        $this->assertLexicalAllowed($relative, $candidate);

        if (is_link($candidate)) {
            $this->audit->securityViolation('path.symlink_write', ['path' => $relative]);
            throw new PathException(sprintf('Refusing to write through symbolic link: %s', $relative));
        }

        if (file_exists($candidate)) {
            $real = realpath($candidate);
            if ($real === false) {
                throw new NotFoundException(sprintf('Path not found: %s', $relative));
            }
            $real = $this->normalizeAbsolute($real);
            $realRelative = $this->resolver->relativeFromAbsolute($real);
            if ($realRelative === null) {
                $this->audit->securityViolation('path.outside_workspace', ['path' => $relative]);
                throw new PathException('Path resolves outside the workspace.');
            }
            $this->assertRealAllowed($relative, $realRelative, $real);
            return $real;
        }

        // Walk up to the nearest existing ancestor, canonicalize it, then append the missing segments.
        $segments = explode('/', $relative);
        $ancestor = $relative;
        $missing = [];
        while ($ancestor !== '.' && $ancestor !== '' && $ancestor !== '/') {
            $ancestorAbs = $this->resolver->absolute($ancestor);
            if (file_exists($ancestorAbs) || is_link($ancestorAbs)) {
                break;
            }
            array_unshift($missing, basename($ancestor));
            $parent = dirname($ancestor);
            $ancestor = $parent === '.' || $parent === '' ? '.' : str_replace('\\', '/', $parent);
        }

        $ancestorAbs = $ancestor === '.' ? $this->root : $this->resolver->absolute($ancestor);
        $ancestorReal = realpath($ancestorAbs);
        if ($ancestorReal === false) {
            throw new NotFoundException('The parent directory could not be resolved.');
        }
        $ancestorReal = $this->normalizeAbsolute($ancestorReal);
        $ancestorRelative = $this->resolver->relativeFromAbsolute($ancestorReal);
        if ($ancestorRelative === null) {
            $this->audit->securityViolation('path.outside_workspace', ['path' => $relative]);
            throw new PathException('Path resolves outside the workspace.');
        }
        if (!is_dir($ancestorReal)) {
            throw new PathException(sprintf('Parent path is not a directory: %s', $ancestor));
        }
        $this->assertRealAllowed($relative, $ancestorRelative, $ancestorReal);

        $resolved = $ancestorReal;
        foreach ($missing as $segment) {
            $resolved .= '/' . $segment;
        }
        $resolvedRelative = $this->relativeOf($resolved);
        $this->assertLexicalAllowed($resolvedRelative, $resolved);
        $this->assertRealAllowed($relative, $resolvedRelative, $resolved);

        if (is_link($resolved)) {
            $this->audit->securityViolation('path.symlink_write', ['path' => $relative]);
            throw new PathException(sprintf('Refusing to write through symbolic link: %s', $relative));
        }
        if (file_exists($resolved)) {
            $real = realpath($resolved);
            if ($real === false || $this->resolver->relativeFromAbsolute($this->normalizeAbsolute($real)) === null) {
                $this->audit->securityViolation('path.outside_workspace', ['path' => $relative]);
                throw new PathException('Path resolves outside the workspace.');
            }
            $real = $this->normalizeAbsolute($real);
            $realRelative = $this->relativeOf($real);
            $this->assertRealAllowed($relative, $realRelative, $real);
            return $real;
        }

        $this->ensureAncestorsWithinWorkspace($resolved);
        return $resolved;
    }

    public function relative(string $absolute): string
    {
        $relative = $this->resolver->relativeFromAbsolute($this->normalizeAbsolute($absolute));
        if ($relative === null) {
            throw new PathException('Path is outside the workspace.');
        }
        return $relative;
    }

    public function isProtected(string $absolute): bool
    {
        $absolute = $this->normalizeAbsolute($absolute);
        foreach ($this->protectedAbsolute as $protected) {
            if ($absolute === $protected || str_starts_with($absolute, $protected . '/')) {
                return true;
            }
        }
        return false;
    }

    public function isDeniedRelative(string $relative): bool
    {
        if ($relative === '.' || $relative === '') {
            return false;
        }
        $parts = explode('/', $relative);
        $candidates = [];
        $prefix = '';
        foreach ($parts as $part) {
            $prefix = $prefix === '' ? $part : $prefix . '/' . $part;
            $candidates[] = $prefix;
        }
        foreach ($this->deniedPatterns as $pattern) {
            $pattern = str_replace('\\', '/', trim($pattern));
            if ($pattern === '') {
                continue;
            }
            foreach ($candidates as $candidate) {
                $basename = basename($candidate);
                if (fnmatch($pattern, $candidate) || fnmatch($pattern, $basename)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * @return list<string>
     */
    public function protectedPaths(): array
    {
        return $this->protectedAbsolute;
    }

    private function lexical(string $path): string
    {
        try {
            return $this->resolver->normalizeRelative($path);
        } catch (PathException $e) {
            $this->audit->securityViolation('path.rejected', ['path' => substr($path, 0, 200), 'reason' => $e->getMessage()]);
            throw $e;
        }
    }

    private function assertLexicalAllowed(string $relative, string $candidate): void
    {
        if ($relative === '.') {
            return;
        }
        if ($this->isDeniedRelative($relative)) {
            $this->audit->securityViolation('path.denied', ['path' => $relative]);
            throw new PathException(sprintf('Access denied for path: %s', $relative));
        }
        if ($this->isProtected($candidate)) {
            $this->audit->securityViolation('path.protected', ['path' => $relative]);
            throw new PathException(sprintf('Access denied for protected path: %s', $relative));
        }
    }

    private function assertRealAllowed(string $requestedRelative, string $relative, string $absolute): void
    {
        if ($relative !== '.' && $this->isDeniedRelative($relative)) {
            $this->audit->securityViolation('path.denied', ['path' => $requestedRelative]);
            throw new PathException(sprintf('Access denied for path: %s', $requestedRelative));
        }
        if ($this->isProtected($absolute)) {
            $this->audit->securityViolation('path.protected', ['path' => $requestedRelative]);
            throw new PathException(sprintf('Access denied for protected path: %s', $requestedRelative));
        }
    }

    /**
     * Verify that every existing ancestor of a new target resolves inside the workspace.
     */
    private function ensureAncestorsWithinWorkspace(string $resolvedCandidate): void
    {
        $dir = dirname($resolvedCandidate);
        while ($dir !== $this->root && str_starts_with($dir, $this->root . '/')) {
            if (is_link($dir)) {
                $real = realpath($dir);
                if ($real === false || $this->resolver->relativeFromAbsolute($this->normalizeAbsolute($real)) === null) {
                    $this->audit->securityViolation('path.outside_workspace', ['path' => $this->relativeOf($resolvedCandidate)]);
                    throw new PathException('Path resolves outside the workspace.');
                }
            }
            $parent = dirname($dir);
            if ($parent === $dir) {
                break;
            }
            $dir = $parent;
        }
    }

    private function relativeOf(string $absolute): string
    {
        $relative = $this->resolver->relativeFromAbsolute($this->normalizeAbsolute($absolute));
        if ($relative === null) {
            throw new PathException('Path is outside the workspace.');
        }
        return $relative;
    }

    private function normalizeAbsolute(string $absolute): string
    {
        $absolute = rtrim(str_replace('\\', '/', $absolute), '/');
        return $absolute === '' ? '/' : $absolute;
    }
}
