<?php

declare(strict_types=1);

namespace Assistant\Filesystem;

use Assistant\Core\Config;
use Assistant\Exception\AuthorizationException;
use Assistant\Exception\ConflictException;
use Assistant\Exception\NotFoundException;
use Assistant\Exception\ToolException;
use Assistant\Security\PathGuard;

/**
 * Directory discovery, statistics and directory lifecycle operations.
 */
final class DirectoryManager
{
    private DirectoryScanner $scanner;

    public function __construct(
        private readonly PathGuard $guard,
        private readonly Config $config,
    ) {
        $this->scanner = new DirectoryScanner($guard, $config);
    }

    public function listDirectory(string $path, int $page = 1, int $limit = 0, array $include = [], array $exclude = []): array
    {
        $start = $this->guard->resolveExisting($path, true);
        if (!is_dir($start)) {
            throw new ToolException(sprintf('Path is not a directory: %s', $this->guard->relative($start)));
        }
        $scan = $this->scanner->scan($path, 1, (int) $this->config->get('limits.max_walk_entries'), $exclude);
        $filter = new PathFilter($include, $exclude, $this->config);
        $items = [];
        foreach ($scan['entries'] as $entry) {
            if (!$filter->matchesInclude($entry['path'], $entry['name'])) {
                continue;
            }
            $items[] = $this->item($entry);
        }
        $paged = $this->paginate($items, $page, $limit);
        $paged['path'] = $scan['root'];
        $paged['scanned_truncated'] = $scan['truncated'];
        $paged['skipped_symlinks'] = $scan['skipped_symlinks'];
        return $paged;
    }

    public function listRecursive(string $path, int $maxDepth, int $page = 1, int $limit = 0, array $include = [], array $exclude = []): array
    {
        $maxDepth = $this->clampDepth($maxDepth);
        $scan = $this->scanner->scan($path, $maxDepth, (int) $this->config->get('limits.max_walk_entries'), $exclude);
        $filter = new PathFilter($include, $exclude, $this->config);
        $items = [];
        foreach ($scan['entries'] as $entry) {
            if (!$filter->matchesInclude($entry['path'], $entry['name'])) {
                continue;
            }
            $item = $this->item($entry);
            $item['depth'] = $entry['depth'];
            $items[] = $item;
        }
        $paged = $this->paginate($items, $page, $limit);
        $paged['path'] = $scan['root'];
        $paged['max_depth'] = $maxDepth;
        $paged['scanned_truncated'] = $scan['truncated'];
        $paged['skipped_symlinks'] = $scan['skipped_symlinks'];
        return $paged;
    }

    public function tree(string $path, int $maxDepth, array $include = [], array $exclude = []): array
    {
        $maxDepth = $this->clampDepth($maxDepth);
        $scan = $this->scanner->scan($path, $maxDepth, (int) $this->config->get('limits.max_walk_entries'), $exclude);
        $filter = new PathFilter($include, $exclude, $this->config);
        $entries = $scan['entries'];
        $index = 0;
        $build = function (string $dirRel, int $depth) use (&$index, &$build, $entries, $filter): array {
            $children = [];
            $count = count($entries);
            while ($index < $count) {
                $entry = $entries[$index];
                if ($entry['depth'] <= $depth) {
                    break;
                }
                $index++;
                if ($entry['type'] === 'directory') {
                    $node = [
                        'name' => $entry['name'],
                        'path' => $entry['path'],
                        'type' => 'directory',
                        'children' => $build($entry['path'], $entry['depth']),
                    ];
                    $matches = $filter->matchesInclude($entry['path'], $entry['name']);
                    if (!$matches && $node['children'] === []) {
                        continue;
                    }
                    $children[] = $node;
                } else {
                    if (!$filter->matchesInclude($entry['path'], $entry['name'])) {
                        continue;
                    }
                    $children[] = [
                        'name' => $entry['name'],
                        'path' => $entry['path'],
                        'type' => 'file',
                        'size' => $entry['size'],
                        'mtime' => TextFile::isoTime($entry['mtime']),
                    ];
                }
            }
            return $children;
        };
        $children = $build($scan['root'], 0);
        $name = $scan['root'] === '.' ? basename($this->guard->root()) : basename($scan['root']);
        return [
            'root' => [
                'name' => $name,
                'path' => $scan['root'],
                'type' => 'directory',
                'children' => $children,
            ],
            'max_depth' => $maxDepth,
            'truncated' => $scan['truncated'],
            'skipped_symlinks' => $scan['skipped_symlinks'],
        ];
    }

    public function stats(string $path, int $maxDepth = 10): array
    {
        $maxDepth = $this->clampDepth($maxDepth);
        $scan = $this->scanner->scan($path, $maxDepth, (int) $this->config->get('limits.max_walk_entries'));
        $files = 0;
        $directories = 0;
        $bytes = 0;
        $extensions = [];
        $emptyDirs = [];
        foreach ($scan['entries'] as $entry) {
            if ($entry['type'] === 'directory') {
                $directories++;
                if (DirectoryScanner::isEmptyDirectory($entry['abs'])) {
                    $emptyDirs[] = $entry['path'];
                }
                continue;
            }
            $files++;
            $bytes += $entry['size'];
            $ext = strtolower(pathinfo($entry['name'], PATHINFO_EXTENSION));
            $key = $ext === '' ? '(none)' : $ext;
            if (!isset($extensions[$key])) {
                $extensions[$key] = ['files' => 0, 'bytes' => 0];
            }
            $extensions[$key]['files']++;
            $extensions[$key]['bytes'] += $entry['size'];
        }
        uksort($extensions, static function (string $a, string $b) use ($extensions): int {
            return ($extensions[$b]['files'] <=> $extensions[$a]['files']) ?: strcmp($a, $b);
        });
        $rootAbs = $this->guard->resolveExisting($path, true);
        if (is_dir($rootAbs) && DirectoryScanner::isEmptyDirectory($rootAbs)) {
            array_unshift($emptyDirs, $scan['root']);
        }
        return [
            'path' => $scan['root'],
            'max_depth' => $maxDepth,
            'files' => $files,
            'directories' => $directories,
            'total_bytes' => $bytes,
            'by_extension' => $extensions,
            'empty_directories_count' => count($emptyDirs),
            'empty_directories' => array_slice($emptyDirs, 0, 100),
            'truncated' => $scan['truncated'],
            'skipped_symlinks' => $scan['skipped_symlinks'],
        ];
    }

    public function findEmptyDirectories(string $path, int $maxDepth, int $page = 1, int $limit = 0, array $include = [], array $exclude = []): array
    {
        $maxDepth = $this->clampDepth($maxDepth);
        $scan = $this->scanner->scan($path, $maxDepth, (int) $this->config->get('limits.max_walk_entries'), $exclude);
        $filter = new PathFilter($include, $exclude, $this->config);
        $items = [];
        $rootAbs = $this->guard->resolveExisting($path, true);
        if (is_dir($rootAbs) && DirectoryScanner::isEmptyDirectory($rootAbs) && $filter->matchesInclude($scan['root'], basename($rootAbs))) {
            $items[] = ['path' => $scan['root'], 'mtime' => TextFile::isoTime((int) @filemtime($rootAbs))];
        }
        foreach ($scan['entries'] as $entry) {
            if ($entry['type'] !== 'directory' || !DirectoryScanner::isEmptyDirectory($entry['abs'])) {
                continue;
            }
            if (!$filter->matchesInclude($entry['path'], $entry['name'])) {
                continue;
            }
            $items[] = ['path' => $entry['path'], 'mtime' => TextFile::isoTime($entry['mtime'])];
        }
        $paged = $this->paginate($items, $page, $limit);
        $paged['scanned_truncated'] = $scan['truncated'];
        return $paged;
    }

    /**
     * @param list<string> $extensions e.g. ["php", ".md"]
     */
    public function findFiles(
        string $path,
        ?string $namePattern,
        array $extensions,
        int $maxDepth,
        int $page = 1,
        int $limit = 0,
        array $include = [],
        array $exclude = [],
    ): array {
        $maxDepth = $this->clampDepth($maxDepth);
        $scan = $this->scanner->scan($path, $maxDepth, (int) $this->config->get('limits.max_walk_entries'), $exclude);
        $filter = new PathFilter($include, $exclude, $this->config);
        $normalizedExt = [];
        foreach ($extensions as $extension) {
            $extension = strtolower(ltrim(trim($extension), '.'));
            if ($extension !== '') {
                $normalizedExt[] = $extension;
            }
        }
        $items = [];
        foreach ($scan['entries'] as $entry) {
            if ($entry['type'] !== 'file' || !$filter->matchesInclude($entry['path'], $entry['name'])) {
                continue;
            }
            if ($namePattern !== null && $namePattern !== '' && !PathFilter::globMatch($namePattern, $entry['name'], $entry['name'])) {
                continue;
            }
            if ($normalizedExt !== []) {
                $ext = strtolower(pathinfo($entry['name'], PATHINFO_EXTENSION));
                if (!in_array($ext, $normalizedExt, true)) {
                    continue;
                }
            }
            $items[] = $this->item($entry);
        }
        $paged = $this->paginate($items, $page, $limit);
        $paged['path'] = $scan['root'];
        $paged['max_depth'] = $maxDepth;
        $paged['scanned_truncated'] = $scan['truncated'];
        return $paged;
    }

    public function createDirectory(string $path, bool $recursive = true): array
    {
        $abs = $this->guard->resolveForWrite($path);
        $relative = $this->guard->relative($abs);
        if (is_dir($abs)) {
            return ['path' => $relative, 'created' => false, 'already_existed' => true];
        }
        if (file_exists($abs)) {
            throw new ConflictException(sprintf('A file already exists at: %s', $relative));
        }
        $parent = dirname($abs);
        if (!is_dir($parent)) {
            if (!$recursive) {
                throw new NotFoundException('Parent directory does not exist (set recursive=true to create it).');
            }
        }
        if (!@mkdir($abs, 0755, $recursive) && !is_dir($abs)) {
            throw new ToolException(sprintf('Unable to create directory: %s', $relative));
        }
        $real = realpath($abs);
        if ($real === false) {
            throw new ToolException('Directory creation could not be verified.');
        }
        $relativeReal = $this->guard->relative($real);
        return ['path' => $relativeReal, 'created' => true, 'already_existed' => false];
    }

    public function deleteDirectory(string $path, bool $recursive = false): array
    {
        $abs = $this->guard->resolveEntry($path, false);
        $relative = $this->guard->relative($abs);
        if (is_link($abs)) {
            throw new ToolException(sprintf('Path is a symbolic link, not a directory: %s (use delete_file).', $relative));
        }
        if (!is_dir($abs)) {
            throw new ToolException(sprintf('Path is not a directory: %s (use delete_file).', $relative));
        }
        if (!DirectoryScanner::isEmptyDirectory($abs)) {
            if (!$recursive) {
                throw new ConflictException(sprintf('Directory is not empty: %s (set recursive=true to delete it).', $relative));
            }
            if ($this->config->get('security.allow_recursive_delete') !== true) {
                throw new AuthorizationException('Recursive directory deletion is disabled by security.allow_recursive_delete.');
            }
        }

        $files = [];
        $dirs = [];
        $collect = function (string $dirAbs, string $dirRel) use (&$collect, &$files, &$dirs): void {
            $names = @scandir($dirAbs);
            if ($names === false) {
                throw new ToolException(sprintf('Unable to read directory: %s', $dirRel));
            }
            foreach ($names as $name) {
                if ($name === '.' || $name === '..') {
                    continue;
                }
                $childAbs = $dirAbs . '/' . $name;
                $childRel = $dirRel === '.' ? $name : $dirRel . '/' . $name;
                if ($this->guard->isProtected($childAbs) || $this->guard->isDeniedRelative($childRel)) {
                    throw new ToolException(sprintf('Refusing to delete a directory containing a protected or denied path: %s', $childRel));
                }
                if (is_link($childAbs)) {
                    $files[] = ['abs' => $childAbs, 'rel' => $childRel, 'link' => true];
                } elseif (is_dir($childAbs)) {
                    $collect($childAbs, $childRel);
                    $dirs[] = ['abs' => $childAbs, 'rel' => $childRel];
                } else {
                    $files[] = ['abs' => $childAbs, 'rel' => $childRel, 'link' => false];
                }
            }
        };
        $collect($abs, $relative);

        $deletedFiles = 0;
        $deletedDirs = 0;
        foreach ($files as $file) {
            if (!@unlink($file['abs'])) {
                throw new ToolException(sprintf('Unable to delete: %s', $file['rel']));
            }
            $deletedFiles++;
        }
        foreach ($dirs as $dir) {
            if (!@rmdir($dir['abs'])) {
                throw new ToolException(sprintf('Unable to remove directory: %s', $dir['rel']));
            }
            $deletedDirs++;
        }
        if (!@rmdir($abs)) {
            throw new ToolException(sprintf('Unable to remove directory: %s', $relative));
        }
        return [
            'path' => $relative,
            'deleted' => true,
            'recursive' => $recursive,
            'deleted_files' => $deletedFiles,
            'deleted_directories' => $deletedDirs + 1,
        ];
    }

    private function clampDepth(int $maxDepth): int
    {
        $max = (int) $this->config->get('limits.max_tree_depth');
        if ($maxDepth < 1 || $maxDepth > $max) {
            throw new ToolException(sprintf('max_depth must be between 1 and %d.', $max));
        }
        return $maxDepth;
    }

    /**
     * @param list<array<string, mixed>> $items
     */
    private function paginate(array $items, int $page, int $limit): array
    {
        $maxLimit = (int) $this->config->get('limits.pagination.max_limit');
        $defaultLimit = (int) $this->config->get('limits.pagination.default_limit');
        $limit = $limit === 0 ? $defaultLimit : $limit;
        if ($limit < 1 || $limit > $maxLimit) {
            throw new ToolException(sprintf('limit must be between 1 and %d.', $maxLimit));
        }
        if ($page < 1 || $page > 100000) {
            throw new ToolException('page must be between 1 and 100000.');
        }
        $total = count($items);
        $offset = ($page - 1) * $limit;
        $slice = array_slice($items, $offset, $limit);
        $hasMore = ($offset + count($slice)) < $total;
        return [
            'items' => $slice,
            'page' => $page,
            'limit' => $limit,
            'total' => $total,
            'returned' => count($slice),
            'has_more' => $hasMore,
            'next_page' => $hasMore ? $page + 1 : null,
        ];
    }

    /**
     * @param array{path: string, name: string, type: string, size: int, mtime: int} $entry
     * @return array<string, mixed>
     */
    private function item(array $entry): array
    {
        $isFile = $entry['type'] === 'file';
        return [
            'path' => $entry['path'],
            'name' => $entry['name'],
            'type' => $entry['type'],
            'size' => $entry['size'],
            'extension' => $isFile ? (strtolower(pathinfo($entry['name'], PATHINFO_EXTENSION)) ?: null) : null,
            'mtime' => TextFile::isoTime($entry['mtime']),
            'mtime_ms' => $entry['mtime'] * 1000,
        ];
    }
}
