<?php

declare(strict_types=1);

namespace Assistant\Filesystem;

use Assistant\Exception\ToolException;

/**
 * Text/binary detection and line-ending utilities shared by filesystem services.
 */
final class TextFile
{
    public static function isBinarySample(string $sample): bool
    {
        if ($sample === '') {
            return false;
        }
        if (str_contains($sample, "\0")) {
            return true;
        }
        $controls = preg_match_all('/[\x01-\x08\x0B\x0C\x0E-\x1F]/', $sample);
        return $controls !== false && ($controls / max(1, strlen($sample))) > 0.05;
    }

    public static function assertUtf8(string $content, string $label = 'File'): void
    {
        if (function_exists('mb_check_encoding')) {
            if (!mb_check_encoding($content, 'UTF-8')) {
                throw new ToolException($label . ' is not valid UTF-8 text and cannot be handled by text tools.');
            }
            return;
        }
        if (preg_match('//u', $content) !== 1) {
            throw new ToolException($label . ' is not valid UTF-8 text and cannot be handled by text tools.');
        }
    }

    /**
     * Ensure content supplied to a text-editing tool is valid UTF-8 and free of binary data/control characters.
     */
    public static function assertText(string $content, string $label = 'content'): void
    {
        self::assertUtf8($content, ucfirst($label));
        if (self::isBinarySample($content)) {
            throw new ToolException(ucfirst($label) . ' contains binary data or control characters; text tools accept only plain UTF-8 text.');
        }
    }

    /**
     * @return list<string> Lines without terminators.
     */
    public static function splitLines(string $content, ?string &$eol = null, ?bool &$trailingNewline = null): array
    {
        $eol = str_contains($content, "\r\n") ? "\r\n" : (str_contains($content, "\r") && !str_contains($content, "\n") ? "\r" : "\n");
        $trailingNewline = $content !== '' && (str_ends_with($content, "\n") || str_ends_with($content, "\r"));
        if ($content === '') {
            return [];
        }
        $lines = preg_split('/\r\n|\n|\r/', $content);
        if ($lines === false) {
            return [];
        }
        if ($trailingNewline && end($lines) === '') {
            array_pop($lines);
        }
        return array_values($lines);
    }

    public static function joinLines(array $lines, string $eol, bool $trailingNewline): string
    {
        if ($lines === []) {
            return '';
        }
        return implode($eol, $lines) . ($trailingNewline ? $eol : '');
    }

    public static function mimeType(string $absolutePath, ?bool $binary = null): string
    {
        $mime = null;
        if (function_exists('finfo_open')) {
            $finfo = @finfo_open(FILEINFO_MIME_TYPE);
            if ($finfo !== false) {
                $detected = @finfo_file($finfo, $absolutePath);
                if (is_string($detected) && $detected !== '') {
                    $mime = $detected;
                }
                @finfo_close($finfo);
            }
        }
        if ($mime !== null && $mime !== 'application/octet-stream') {
            return $mime;
        }
        if ($binary === true) {
            return 'application/octet-stream';
        }
        return $mime ?? 'text/plain';
    }

    public static function isoTime(int $timestamp): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', $timestamp);
    }
}
