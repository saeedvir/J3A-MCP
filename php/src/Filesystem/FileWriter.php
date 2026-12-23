<?php

declare(strict_types=1);

namespace Assistant\Filesystem;

use Assistant\Core\Config;
use Assistant\Exception\ConflictException;
use Assistant\Exception\NotFoundException;
use Assistant\Exception\ToolException;
use Assistant\Security\PathGuard;

/**
 * Safe text-file mutations. Every replacement is written to a unique temporary file in the
 * same directory and atomically renamed into place. Optional optimistic concurrency guards
 * (expected SHA-256 and/or mtime) are checked before writing.
 */
final class FileWriter
{
    public function __construct(
        private readonly PathGuard $guard,
        private readonly Config $config,
    ) {
    }

    public function create(string $path, string $content, bool $overwrite = false, bool $createDirs = true): array
    {
        $this->assertContentSize($content, 'content');
        TextFile::assertText($content, 'content');
        $abs = $this->guard->resolveForWrite($path);
        $relative = $this->guard->relative($abs);
        $existed = file_exists($abs);
        if ($existed && is_dir($abs)) {
            throw new ToolException(sprintf('Path is a directory: %s', $relative));
        }
        if ($existed && !$overwrite) {
            throw new ConflictException(sprintf('File already exists: %s (set overwrite=true to replace it).', $relative));
        }
        if (!$existed) {
            $this->ensureParentDirectory($abs, $createDirs);
        }
        $this->atomicPut($abs, $content);

        return [
            'path' => $this->guard->relative($abs),
            'created' => !$existed,
            'bytes' => strlen($content),
            'sha256' => hash('sha256', $content),
            'lines' => count(TextFile::splitLines($content)),
        ];
    }

    public function write(
        string $path,
        string $content,
        ?string $expectedSha256 = null,
        ?int $expectedMtimeMs = null,
        bool $createDirs = true,
    ): array {
        $this->assertContentSize($content, 'content');
        TextFile::assertText($content, 'content');
        $this->validateExpectedSha($expectedSha256);
        $abs = $this->guard->resolveForWrite($path);
        $relative = $this->guard->relative($abs);
        $exists = file_exists($abs);
        if ($exists && is_dir($abs)) {
            throw new ToolException(sprintf('Path is a directory: %s', $relative));
        }
        $this->assertConcurrency($abs, $exists, $expectedSha256, $expectedMtimeMs);
        if (!$exists) {
            $this->ensureParentDirectory($abs, $createDirs);
        }
        $previousLines = $exists ? count(TextFile::splitLines((string) file_get_contents($abs))) : null;
        $this->atomicPut($abs, $content);

        return [
            'path' => $this->guard->relative($abs),
            'created' => !$exists,
            'replaced' => $exists,
            'bytes' => strlen($content),
            'sha256' => hash('sha256', $content),
            'lines' => count(TextFile::splitLines($content)),
            'previous_lines' => $previousLines,
        ];
    }

    public function append(
        string $path,
        string $content,
        ?string $expectedSha256 = null,
        bool $createIfMissing = true,
    ): array {
        $this->assertContentSize($content, 'content');
        TextFile::assertText($content, 'content');
        $this->validateExpectedSha($expectedSha256);
        $abs = $this->guard->resolveForWrite($path);
        $relative = $this->guard->relative($abs);
        $exists = file_exists($abs);
        if ($exists && is_dir($abs)) {
            throw new ToolException(sprintf('Path is a directory: %s', $relative));
        }
        if (!$exists && !$createIfMissing) {
            throw new NotFoundException(sprintf('File not found: %s', $relative));
        }
        $existing = '';
        if ($exists) {
            $this->assertConcurrency($abs, true, $expectedSha256, null);
            $existing = file_get_contents($abs);
            if ($existing === false) {
                throw new ToolException('Unable to read existing file.');
            }
            if (TextFile::isBinarySample(substr($existing, 0, 8192))) {
                throw new ToolException('Refusing to append text to a binary file.');
            }
            TextFile::assertUtf8($existing);
        } elseif ($expectedSha256 !== null) {
            throw new ConflictException('File does not exist; expected_sha256 cannot be satisfied.');
        }
        $combined = $existing . $content;
        $this->assertContentSize($combined, 'resulting file');
        if (!$exists) {
            $this->ensureParentDirectory($abs, true);
        }
        $this->atomicPut($abs, $combined);

        return [
            'path' => $this->guard->relative($abs),
            'created' => !$exists,
            'appended_bytes' => strlen($content),
            'bytes' => strlen($combined),
            'sha256' => hash('sha256', $combined),
            'lines' => count(TextFile::splitLines($combined)),
        ];
    }

    public function replaceInFile(
        string $path,
        string $search,
        string $replace,
        bool $useRegex = false,
        bool $replaceAll = false,
        ?string $expectedSha256 = null,
    ): array {
        if ($search === '') {
            throw new ToolException('search must not be empty.');
        }
        TextFile::assertText($search, 'search');
        TextFile::assertText($replace, 'replace');
        $this->validateExpectedSha($expectedSha256);
        $abs = $this->guard->resolveForWrite($path);
        $relative = $this->guard->relative($abs);
        if (!file_exists($abs)) {
            throw new NotFoundException(sprintf('File not found: %s', $relative));
        }
        if (is_dir($abs)) {
            throw new ToolException(sprintf('Path is a directory: %s', $relative));
        }
        $content = $this->readExistingText($abs, $expectedSha256, null);

        if ($useRegex) {
            $maxPattern = (int) $this->config->get('limits.regex_max_pattern_length');
            if (strlen($search) > $maxPattern) {
                throw new ToolException(sprintf('Regular expression exceeds the %d byte limit.', $maxPattern));
            }
            $pattern = $this->compileRegex($search);
            $previousBacktrack = ini_get('pcre.backtrack_limit');
            ini_set('pcre.backtrack_limit', (string) (int) $this->config->get('limits.regex_backtrack_limit'));
            try {
                $limit = $replaceAll ? -1 : 1;
                $count = 0;
                $result = preg_replace($pattern, $replace, $content, $limit, $count);
                $error = preg_last_error();
                if ($result === null || $error !== PREG_NO_ERROR) {
                    throw new ToolException('Regular expression failed: ' . preg_last_error_msg());
                }
            } finally {
                if ($previousBacktrack !== false) {
                    ini_set('pcre.backtrack_limit', (string) $previousBacktrack);
                }
            }
            if ($count === 0) {
                throw new ToolException('Regular expression did not match any content.');
            }
        } else {
            $count = substr_count($content, $search);
            if ($count === 0) {
                throw new ToolException('Search text was not found.');
            }
            if ($replaceAll) {
                $result = str_replace($search, $replace, $content);
            } else {
                $pos = strpos($content, $search);
                $result = $pos === false ? $content : substr_replace($content, $replace, $pos, strlen($search));
                $count = 1;
            }
        }

        $this->assertContentSize($result, 'resulting file');
        $this->atomicPut($abs, $result);
        return [
            'path' => $this->guard->relative($abs),
            'replacements' => $count,
            'replace_all' => $replaceAll,
            'used_regex' => $useRegex,
            'bytes' => strlen($result),
            'sha256' => hash('sha256', $result),
        ];
    }

    public function replaceLines(
        string $path,
        int $startLine,
        int $endLine,
        string $content,
        ?string $expectedSha256 = null,
        ?int $expectedMtimeMs = null,
    ): array {
        TextFile::assertText($content, 'content');
        $this->validateExpectedSha($expectedSha256);
        $abs = $this->guard->resolveForWrite($path);
        $relative = $this->guard->relative($abs);
        if (!file_exists($abs)) {
            throw new NotFoundException(sprintf('File not found: %s', $relative));
        }
        if (is_dir($abs)) {
            throw new ToolException(sprintf('Path is a directory: %s', $relative));
        }
        $original = $this->readExistingText($abs, $expectedSha256, $expectedMtimeMs);
        $lines = TextFile::splitLines($original, $eol, $trailing);
        $total = count($lines);
        if ($total === 0) {
            throw new ToolException('File has no lines to replace.');
        }
        if ($startLine < 1 || $endLine < $startLine || $endLine > $total) {
            throw new ToolException(sprintf('Invalid line range %d-%d for a file with %d lines.', $startLine, $endLine, $total));
        }

        $replacementLines = $this->linesFromFragment($content, (string) $eol);
        array_splice($lines, $startLine - 1, $endLine - $startLine + 1, $replacementLines);
        $result = TextFile::joinLines($lines, (string) $eol, (bool) $trailing);
        $this->assertContentSize($result, 'resulting file');
        $this->atomicPut($abs, $result);

        return [
            'path' => $this->guard->relative($abs),
            'replaced_range' => ['start_line' => $startLine, 'end_line' => $endLine],
            'lines_before' => $total,
            'lines_after' => count($lines),
            'bytes' => strlen($result),
            'sha256' => hash('sha256', $result),
        ];
    }

    public function insertContent(
        string $path,
        int $line,
        string $content,
        ?string $expectedSha256 = null,
        ?int $expectedMtimeMs = null,
    ): array {
        if ($content === '') {
            throw new ToolException('content must not be empty.');
        }
        TextFile::assertText($content, 'content');
        $this->validateExpectedSha($expectedSha256);
        $abs = $this->guard->resolveForWrite($path);
        $relative = $this->guard->relative($abs);
        if (!file_exists($abs)) {
            throw new NotFoundException(sprintf('File not found: %s', $relative));
        }
        if (is_dir($abs)) {
            throw new ToolException(sprintf('Path is a directory: %s', $relative));
        }
        $original = $this->readExistingText($abs, $expectedSha256, $expectedMtimeMs);
        $lines = TextFile::splitLines($original, $eol, $trailing);
        $total = count($lines);
        if ($line < 1 || $line > $total + 1) {
            throw new ToolException(sprintf('line must be between 1 and %d (total_lines + 1).', $total + 1));
        }

        if ($original === '') {
            $eol = str_contains($content, "\r\n") ? "\r\n" : (str_contains($content, "\r") && !str_contains($content, "\n") ? "\r" : "\n");
            $trailing = str_ends_with($content, "\n") || str_ends_with($content, "\r");
        }
        $insertLines = $this->linesFromFragment($content, (string) $eol);
        array_splice($lines, $line - 1, 0, $insertLines);
        $result = TextFile::joinLines($lines, (string) $eol, (bool) $trailing);
        $this->assertContentSize($result, 'resulting file');
        $this->atomicPut($abs, $result);

        return [
            'path' => $this->guard->relative($abs),
            'inserted_at_line' => $line,
            'lines_inserted' => count($insertLines),
            'lines_before' => $total,
            'lines_after' => count($lines),
            'bytes' => strlen($result),
            'sha256' => hash('sha256', $result),
        ];
    }

    private function compileRegex(string $pattern): string
    {
        $delimiter = null;
        foreach (['~', '#', '%', '!', '@', ';', '`'] as $candidate) {
            if (!str_contains($pattern, $candidate)) {
                $delimiter = $candidate;
                break;
            }
        }
        if ($delimiter === null) {
            $delimiter = '~';
            $pattern = str_replace('~', '\\~', $pattern);
        }
        $compiled = $delimiter . $pattern . $delimiter . 'u';
        if (@preg_match($compiled, '') === false) {
            throw new ToolException('Invalid regular expression: ' . preg_last_error_msg());
        }
        return $compiled;
    }

    private function readExistingText(string $abs, ?string $expectedSha256, ?int $expectedMtimeMs): string
    {
        $this->assertConcurrency($abs, true, $expectedSha256, $expectedMtimeMs);
        $maxRead = (int) $this->config->get('limits.max_read_bytes');
        $size = filesize($abs);
        if ($size !== false && $size > $maxRead) {
            throw new ToolException(sprintf('File exceeds limits.max_read_bytes (%d); it is too large for in-place text editing.', $maxRead));
        }
        $content = file_get_contents($abs);
        if ($content === false) {
            throw new ToolException('Unable to read file.');
        }
        if (TextFile::isBinarySample(substr($content, 0, 8192))) {
            throw new ToolException('Refusing to edit a binary file with text tools.');
        }
        TextFile::assertUtf8($content);
        return $content;
    }

    private function assertConcurrency(string $abs, bool $exists, ?string $expectedSha256, ?int $expectedMtimeMs): void
    {
        if ($expectedSha256 !== null) {
            if (!$exists) {
                throw new ConflictException('File does not exist; expected_sha256 cannot be satisfied.');
            }
            $current = hash_file('sha256', $abs);
            if ($current === false || !hash_equals($current, strtolower($expectedSha256))) {
                throw new ConflictException('File content changed since it was read (expected_sha256 mismatch). Re-read the file and retry.');
            }
        }
        if ($expectedMtimeMs !== null) {
            if (!$exists) {
                throw new ConflictException('File does not exist; expected_mtime_ms cannot be satisfied.');
            }
            $mtime = filemtime($abs);
            if ($mtime === false || ($mtime * 1000) !== $expectedMtimeMs) {
                throw new ConflictException('File modification time changed since it was read (expected_mtime_ms mismatch). Re-read the file and retry.');
            }
        }
    }

    private function validateExpectedSha(?string $sha): void
    {
        if ($sha !== null && preg_match('/^[a-fA-F0-9]{64}$/', $sha) !== 1) {
            throw new ToolException('expected_sha256 must be a 64-character hex SHA-256 digest.');
        }
    }

    private function assertContentSize(string $content, string $label): void
    {
        $max = (int) $this->config->get('limits.max_write_bytes');
        if (strlen($content) > $max) {
            throw new ToolException(sprintf('The %s is %d bytes, exceeding limits.max_write_bytes (%d).', $label, strlen($content), $max));
        }
    }

    /** @return list<string> */
    private function linesFromFragment(string $fragment, string $eol): array
    {
        if ($fragment === '') {
            return [];
        }
        $lines = TextFile::splitLines($fragment);
        // splitLines drops a single trailing empty element when a newline is present.
        return array_map(static fn (string $l): string => $l, $lines);
    }

    private function ensureParentDirectory(string $abs, bool $createDirs): void
    {
        $dir = dirname($abs);
        if (is_dir($dir)) {
            return;
        }
        if (!$createDirs) {
            throw new NotFoundException('Parent directory does not exist (set create_dirs=true to create it).');
        }
        if (!@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new ToolException('Unable to create parent directory.');
        }
    }

    private function atomicPut(string $abs, string $content): void
    {
        $dir = dirname($abs);
        if (!is_dir($dir)) {
            throw new ToolException('Target directory does not exist.');
        }
        $mode = file_exists($abs) ? (fileperms($abs) & 0777) : 0644;
        $tmp = $dir . '/.' . basename($abs) . '.tmp.' . bin2hex(random_bytes(8));
        $written = @file_put_contents($tmp, $content, LOCK_EX);
        if ($written === false || $written !== strlen($content)) {
            @unlink($tmp);
            throw new ToolException('Unable to write temporary file.');
        }
        @chmod($tmp, $mode === 0 ? 0644 : $mode);
        if (!@rename($tmp, $abs)) {
            @unlink($tmp);
            throw new ToolException('Unable to atomically replace target file.');
        }
        @chmod($abs, $mode === 0 ? 0644 : $mode);
        clearstatcache(true, $abs);
    }
}
