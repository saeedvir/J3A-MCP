<?php

declare(strict_types=1);

namespace Assistant\Filesystem;

use Assistant\Core\Config;
use Assistant\Exception\ToolException;
use Assistant\Security\PathGuard;

/**
 * Deterministic, non-following recursive directory scanner shared by discovery, search and stats.
 * Symbolic links are never followed or returned. Protected/denied entries are hidden.
 */
final class DirectoryScanner
{
    public function __construct(
        private readonly PathGuard $guard,
        private readonly Config $config,
    ) {
    }

    /**
     * @param list<string> $exclude Additional exclude globs supplied by the caller.
     * @return array{root: string, entries: list<array{path: string, abs: string, name: string, type: string, depth: int, size: int, mtime: int}>, truncated: bool, skipped_symlinks: int, skipped_denied: int}
     */
    public function scan(string $startPath, int $maxDepth, int $maxEntries, array $exclude = []): array
    {
        $startAbs = $this->guard->resolveExisting($startPath, true);
        if (!is_dir($startAbs)) {
            throw new ToolException(sprintf('Path is not a directory: %s', $this->guard->relative($startAbs)));
        }
        $startRel = $this->guard->relative($startAbs);
        $filter = new PathFilter([], $exclude, $this->config);

        $entries = [];
        $truncated = false;
        $skippedSymlinks = 0;
        $skippedDenied = 0;

        $walk = function (string $dirAbs, string $dirRel, int $depth) use (
            &$walk, &$entries, &$truncated, &$skippedSymlinks, &$skippedDenied, $filter, $maxDepth, $maxEntries
        ): void {
            if ($depth >= $maxDepth || $truncated) {
                return;
            }
            $names = @scandir($dirAbs);
            if ($names === false) {
                return;
            }
            foreach ($names as $name) {
                if ($name === '.' || $name === '..') {
                    continue;
                }
                if (count($entries) >= $maxEntries) {
                    $truncated = true;
                    return;
                }
                $abs = $dirAbs . '/' . $name;
                $rel = $dirRel === '.' ? $name : $dirRel . '/' . $name;

                if ($this->guard->isProtected($abs) || $this->guard->isDeniedRelative($rel)) {
                    $skippedDenied++;
                    continue;
                }
                if (is_link($abs)) {
                    $skippedSymlinks++;
                    continue;
                }
                if (is_dir($abs)) {
                    if ($filter->isExcludedDirectory($rel, $name)) {
                        continue;
                    }
                    $entries[] = [
                        'path' => $rel,
                        'abs' => $abs,
                        'name' => $name,
                        'type' => 'directory',
                        'depth' => $depth + 1,
                        'size' => 0,
                        'mtime' => (int) @filemtime($abs),
                    ];
                    $walk($abs, $rel, $depth + 1);
                } elseif (is_file($abs)) {
                    if ($filter->isExcludedFile($rel, $name)) {
                        continue;
                    }
                    $entries[] = [
                        'path' => $rel,
                        'abs' => $abs,
                        'name' => $name,
                        'type' => 'file',
                        'depth' => $depth + 1,
                        'size' => (int) @filesize($abs),
                        'mtime' => (int) @filemtime($abs),
                    ];
                } else {
                    // Sockets, FIFOs and other special entries are ignored.
                    $skippedDenied++;
                }
            }
        };

        $walk($startAbs, $startRel, 0);

        return [
            'root' => $startRel,
            'entries' => $entries,
            'truncated' => $truncated,
            'skipped_symlinks' => $skippedSymlinks,
            'skipped_denied' => $skippedDenied,
        ];
    }

    public static function isEmptyDirectory(string $abs): bool
    {
        $names = @scandir($abs);
        if ($names === false) {
            return false;
        }
        foreach ($names as $name) {
            if ($name !== '.' && $name !== '..') {
                return false;
            }
        }
        return true;
    }
}
