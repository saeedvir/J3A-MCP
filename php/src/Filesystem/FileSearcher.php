<?php

declare(strict_types=1);

namespace Assistant\Filesystem;

use Assistant\Core\Config;
use Assistant\Exception\ToolException;
use Assistant\Security\PathGuard;

/**
 * Safe literal and regular-expression content search across workspace files.
 * Patterns are evaluated line-by-line with bounded PCRE limits and bounded results.
 */
final class FileSearcher
{
    public function __construct(
        private readonly PathGuard $guard,
        private readonly Config $config,
    ) {
    }

    /**
     * @param list<string> $paths
     * @param list<string> $include
     * @param list<string> $exclude
     */
    public function search(
        array $paths,
        string $query,
        bool $regex = false,
        bool $caseSensitive = false,
        array $include = [],
        array $exclude = [],
        int $maxResults = 0,
        int $maxDepth = 0,
        int $maxFiles = 0,
    ): array {
        if ($query === '') {
            throw new ToolException('query must not be empty.');
        }
        if (str_contains($query, "\n") || str_contains($query, "\r") || str_contains($query, "\0")) {
            throw new ToolException('query must be a single line without null bytes.');
        }
        if ($paths === []) {
            $paths = ['.'];
        }
        $queryLimit = $regex ? (int) $this->config->get('limits.regex_max_pattern_length') : 2000;
        if (strlen($query) > $queryLimit) {
            throw new ToolException(sprintf('query exceeds the %d byte %s limit.', $queryLimit, $regex ? 'regular expression' : 'search'));
        }

        $compiled = $this->compilePattern($query, $regex, $caseSensitive);
        $maxResults = $this->bounded($maxResults, (int) $this->config->get('limits.max_search_results'), 'max_results');
        $maxDepth = $this->bounded($maxDepth, (int) $this->config->get('limits.max_tree_depth'), 'max_depth');
        $maxFiles = $this->bounded($maxFiles, (int) $this->config->get('limits.max_search_files'), 'max_files');
        $maxFileBytes = (int) $this->config->get('limits.max_search_file_bytes');
        $maxSnippet = (int) $this->config->get('limits.search_snippet_bytes');
        $maxWalk = (int) $this->config->get('limits.max_walk_entries');

        $filter = new PathFilter($include, $exclude, $this->config);
        $reader = new FileReader($this->guard, $this->config);
        $candidates = [];
        $seen = [];
        $scanTruncated = false;
        $resolvedPaths = [];

        foreach ($paths as $path) {
            $abs = $this->guard->resolveExisting($path, true);
            $resolvedPaths[] = $this->guard->relative($abs);
            if (is_file($abs)) {
                $real = realpath($abs) ?: $abs;
                if (!isset($seen[$real])) {
                    $seen[$real] = true;
                    $candidates[] = $real;
                }
                continue;
            }
            if (!is_dir($abs)) {
                continue;
            }
            $scan = (new DirectoryScanner($this->guard, $this->config))->scan($path, $maxDepth, $maxWalk, $exclude);
            $scanTruncated = $scanTruncated || $scan['truncated'];
            foreach ($scan['entries'] as $entry) {
                if ($entry['type'] !== 'file') {
                    continue;
                }
                if (!$filter->matchesInclude($entry['path'], $entry['name'])) {
                    continue;
                }
                $real = realpath($entry['abs']) ?: $entry['abs'];
                if (!isset($seen[$real])) {
                    $seen[$real] = true;
                    $candidates[] = $real;
                }
            }
        }

        $results = [];
        $filesScanned = 0;
        $filesSkippedLarge = 0;
        $filesSkippedBinary = 0;
        $truncated = $scanTruncated;

        $previousBacktrack = ini_get('pcre.backtrack_limit');
        ini_set('pcre.backtrack_limit', (string) (int) $this->config->get('limits.regex_backtrack_limit'));
        try {
            foreach ($candidates as $abs) {
                if ($filesScanned >= $maxFiles) {
                    $truncated = true;
                    break;
                }
                $size = @filesize($abs);
                if ($size === false) {
                    $filesSkippedBinary++;
                    continue;
                }
                if ($size > $maxFileBytes) {
                    $filesSkippedLarge++;
                    continue;
                }
                $content = $reader->readForSearch($abs, $maxFileBytes);
                if ($content === null) {
                    $filesSkippedBinary++;
                    continue;
                }
                $filesScanned++;
                $relative = $this->guard->relative($abs);
                $lines = TextFile::splitLines($content);
                foreach ($lines as $lineIndex => $line) {
                    if (count($results) >= $maxResults) {
                        $truncated = true;
                        break 2;
                    }
                    $matched = @preg_match($compiled, $line, $m, PREG_OFFSET_CAPTURE);
                    if ($matched === false) {
                        throw new ToolException('Regular expression failed: ' . preg_last_error_msg() . '. Simplify the pattern.');
                    }
                    if ($matched === 1) {
                        $byteOffset = (int) $m[0][1];
                        $matchedText = (string) $m[0][0];
                        if (strlen($matchedText) > 200) {
                            $matchedText = substr($matchedText, 0, 200) . '…';
                        }
                        $results[] = [
                            'path' => $relative,
                            'line' => $lineIndex + 1,
                            'column' => $this->column($line, $byteOffset),
                            'match' => $matchedText,
                            'snippet' => $this->snippet($line, $byteOffset, strlen((string) $m[0][0]), $maxSnippet),
                        ];
                    }
                }
                if (count($results) >= $maxResults) {
                    // Only mark truncated if more candidates or lines could remain.
                    $truncated = true;
                    break;
                }
            }
        } finally {
            if ($previousBacktrack !== false) {
                ini_set('pcre.backtrack_limit', (string) $previousBacktrack);
            }
        }

        return [
            'paths' => $resolvedPaths,
            'query' => $regex ? $query : $query,
            'mode' => $regex ? 'regex' : 'literal',
            'case_sensitive' => $regex ? null : $caseSensitive,
            'results' => $results,
            'returned' => count($results),
            'max_results' => $maxResults,
            'truncated' => $truncated && count($results) >= $maxResults,
            'scan_truncated' => $scanTruncated,
            'files_scanned' => $filesScanned,
            'files_skipped_large' => $filesSkippedLarge,
            'files_skipped_binary' => $filesSkippedBinary,
        ];
    }

    private function bounded(int $value, int $configMax, string $name): int
    {
        if ($value === 0) {
            return $configMax;
        }
        if ($value < 1 || $value > $configMax) {
            throw new ToolException(sprintf('%s must be between 1 and %d (or omitted for %d).', $name, $configMax, $configMax));
        }
        return $value;
    }

    private function compilePattern(string $query, bool $regex, bool $caseSensitive): string
    {
        $delimiter = null;
        foreach (['~', '#', '%', '!', '@', ';', '`'] as $candidate) {
            if (!str_contains($query, $candidate)) {
                $delimiter = $candidate;
                break;
            }
        }
        if ($delimiter === null) {
            $delimiter = '~';
            $query = str_replace('~', '\\~', $query);
        }
        $pattern = $regex ? $query : preg_quote($query, $delimiter);
        $compiled = $delimiter . $pattern . $delimiter . 'u' . (($regex || $caseSensitive) ? '' : 'i');
        if (@preg_match($compiled, '') === false) {
            throw new ToolException('Invalid regular expression: ' . preg_last_error_msg());
        }
        return $compiled;
    }

    private function column(string $line, int $byteOffset): int
    {
        $prefix = substr($line, 0, $byteOffset);
        return function_exists('mb_strlen') ? mb_strlen($prefix, 'UTF-8') + 1 : strlen($prefix) + 1;
    }

    private function snippet(string $line, int $byteOffset, int $matchLength, int $maxBytes): string
    {
        if (strlen($line) <= $maxBytes) {
            return $line;
        }
        $start = max(0, $byteOffset - intdiv($maxBytes, 3));
        $window = substr($line, $start, $maxBytes);
        if (function_exists('mb_strcut') && function_exists('mb_check_encoding')) {
            $cut = mb_strcut($line, $start, $maxBytes, 'UTF-8');
            $window = $cut === false ? $window : $cut;
        } elseif (function_exists('iconv')) {
            $window = iconv('UTF-8', 'UTF-8//IGNORE', $window) ?: $window;
        }
        $prefix = $start > 0 ? '…' : '';
        $suffix = ($start + strlen($window)) < strlen($line) ? '…' : '';
        return $prefix . $window . $suffix;
    }
}
