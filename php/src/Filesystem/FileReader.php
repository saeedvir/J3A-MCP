<?php

declare(strict_types=1);

namespace Assistant\Filesystem;

use Assistant\Core\Config;
use Assistant\Exception\NotFoundException;
use Assistant\Exception\ToolException;
use Assistant\Security\PathGuard;

/**
 * Read-only text access. Binary content is never returned through text tools.
 */
final class FileReader
{
    public function __construct(
        private readonly PathGuard $guard,
        private readonly Config $config,
    ) {
    }

    public function read(string $path): array
    {
        $abs = $this->guard->resolveExisting($path, false);
        $this->assertRegularFile($abs, $path);
        $size = filesize($abs);
        $size = $size === false ? 0 : $size;
        $max = (int) $this->config->get('limits.max_read_bytes');
        if ($size > $max) {
            throw new ToolException(sprintf(
                'File is %d bytes, exceeding limits.max_read_bytes (%d). Use read_file_chunk for large files.',
                $size,
                $max
            ));
        }

        $content = file_get_contents($abs);
        if ($content === false) {
            throw new ToolException('Unable to read file.');
        }
        if (TextFile::isBinarySample(substr($content, 0, 8192))) {
            throw new ToolException(sprintf(
                'Binary file detected (%s). Use get_file_info or archive tools; text tools do not return binary content.',
                TextFile::mimeType($abs, true)
            ));
        }
        TextFile::assertUtf8($content);

        $lines = TextFile::splitLines($content);
        return [
            'path' => $this->guard->relative($abs),
            'size' => $size,
            'sha256' => hash('sha256', $content),
            'modified_at' => TextFile::isoTime((int) filemtime($abs)),
            'encoding' => 'utf-8',
            'total_lines' => count($lines),
            'content' => $content,
        ];
    }

    public function readLines(string $path, int $startLine, ?int $endLine = null): array
    {
        $abs = $this->guard->resolveExisting($path, false);
        $this->assertRegularFile($abs, $path);
        $size = filesize($abs);
        $size = $size === false ? 0 : $size;
        if ($size > (int) $this->config->get('limits.max_read_bytes')) {
            throw new ToolException('File exceeds limits.max_read_bytes; use read_file_chunk instead.');
        }
        $content = file_get_contents($abs);
        if ($content === false) {
            throw new ToolException('Unable to read file.');
        }
        if (TextFile::isBinarySample(substr($content, 0, 8192))) {
            throw new ToolException('Binary file detected; text tools do not return binary content.');
        }
        TextFile::assertUtf8($content);

        $lines = TextFile::splitLines($content);
        $total = count($lines);
        if ($startLine < 1) {
            throw new ToolException('start_line must be at least 1.');
        }
        if ($total === 0 || $startLine > $total) {
            throw new ToolException(sprintf('start_line %d exceeds total_lines (%d).', $startLine, $total));
        }
        if ($endLine === null) {
            $endLine = $total;
        }
        if ($endLine < $startLine) {
            throw new ToolException('end_line must be greater than or equal to start_line.');
        }
        $endLine = min($endLine, $total);

        $selected = [];
        for ($i = $startLine; $i <= $endLine; $i++) {
            $selected[] = ['line' => $i, 'text' => $lines[$i - 1]];
        }
        return [
            'path' => $this->guard->relative($abs),
            'start_line' => $startLine,
            'end_line' => $endLine,
            'total_lines' => $total,
            'lines' => $selected,
            'content' => implode("\n", array_column($selected, 'text')),
            'sha256' => hash('sha256', $content),
        ];
    }

    public function readChunk(string $path, int $offsetBytes, int $lengthBytes): array
    {
        $abs = $this->guard->resolveExisting($path, false);
        $this->assertRegularFile($abs, $path);
        $size = filesize($abs);
        $size = $size === false ? 0 : $size;
        $maxFile = (int) $this->config->get('limits.max_chunked_file_bytes');
        $maxChunk = (int) $this->config->get('limits.max_chunk_bytes');
        if ($size > $maxFile) {
            throw new ToolException(sprintf('File is %d bytes, exceeding limits.max_chunked_file_bytes (%d).', $size, $maxFile));
        }
        if ($offsetBytes < 0) {
            throw new ToolException('offset_bytes must be zero or greater.');
        }
        if ($lengthBytes < 1 || $lengthBytes > $maxChunk) {
            throw new ToolException(sprintf('length_bytes must be between 1 and %d.', $maxChunk));
        }
        if ($size === 0 || $offsetBytes >= $size) {
            throw new ToolException(sprintf('offset_bytes %d is outside the file (size %d).', $offsetBytes, $size));
        }

        $handle = @fopen($abs, 'rb');
        if ($handle === false) {
            throw new ToolException('Unable to open file.');
        }
        try {
            $sample = (string) fread($handle, 8192);
            if (TextFile::isBinarySample($sample)) {
                throw new ToolException('Binary file detected; text tools do not return binary content.');
            }
            if (fseek($handle, $offsetBytes) !== 0) {
                throw new ToolException('Unable to seek to offset_bytes.');
            }
            $chunk = (string) fread($handle, $lengthBytes);
        } finally {
            fclose($handle);
        }

        $requestedEnd = $offsetBytes + strlen($chunk);
        $eof = $requestedEnd >= $size;

        if (function_exists('mb_check_encoding') && !$eof) {
            // Never split a trailing multi-byte UTF-8 sequence; back off at most 3 bytes.
            $trimmed = $chunk;
            $attempts = 0;
            while ($trimmed !== '' && !mb_check_encoding($trimmed, 'UTF-8') && $attempts < 3) {
                $trimmed = substr($trimmed, 0, -1);
                $attempts++;
            }
            if ($trimmed === '' || !mb_check_encoding($trimmed, 'UTF-8')) {
                throw new ToolException('offset_bytes is not on a UTF-8 character boundary.');
            }
            $chunk = $trimmed;
        } elseif (function_exists('mb_check_encoding') && $chunk !== '' && !mb_check_encoding($chunk, 'UTF-8')) {
            TextFile::assertUtf8($chunk);
        }

        $actualEnd = $offsetBytes + strlen($chunk);
        $eof = $actualEnd >= $size;
        return [
            'path' => $this->guard->relative($abs),
            'total_size' => $size,
            'offset_bytes' => $offsetBytes,
            'length_bytes' => strlen($chunk),
            'next_offset' => $eof ? null : $actualEnd,
            'eof' => $eof,
            'content' => $chunk,
        ];
    }

    /**
     * Return up to max_preview bytes of a text file for search snippets; null for binary/unreadable files.
     */
    public function readForSearch(string $abs, int $maxBytes): ?string
    {
        $size = filesize($abs);
        if ($size === false || $size > $maxBytes) {
            return null;
        }
        $content = @file_get_contents($abs);
        if ($content === false) {
            return null;
        }
        if (TextFile::isBinarySample(substr($content, 0, 8192))) {
            return null;
        }
        if (function_exists('mb_check_encoding') && !mb_check_encoding($content, 'UTF-8')) {
            return null;
        }
        return $content;
    }

    private function assertRegularFile(string $abs, string $requested): void
    {
        if (!file_exists($abs)) {
            throw new NotFoundException(sprintf('Path not found: %s', $requested));
        }
        if (is_dir($abs)) {
            throw new ToolException(sprintf('Path is a directory, not a file: %s', $requested));
        }
        if (!is_file($abs)) {
            throw new ToolException(sprintf('Path is not a regular file: %s', $requested));
        }
    }
}
