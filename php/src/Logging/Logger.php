<?php

declare(strict_types=1);

namespace Assistant\Logging;

/**
 * Dependency-free JSON-lines logger with size-based rotation and retention pruning.
 * Never receives raw request bodies or credentials from calling code.
 */
final class Logger
{
    private const LEVELS = ['debug' => 10, 'info' => 20, 'warning' => 30, 'error' => 40];

    private readonly int $threshold;

    public function __construct(
        private readonly bool $enabled,
        private readonly string $directory,
        string $level,
        private readonly int $maxFileBytes,
        private readonly int $maxFiles,
        private readonly int $retentionDays,
        private readonly string $timezone = 'UTC',
    ) {
        $this->threshold = self::LEVELS[$level] ?? 20;
        if ($this->enabled) {
            $this->ensureDirectory();
        }
    }

    public function debug(string $event, array $context = []): void
    {
        $this->log('debug', $event, $context);
    }

    public function info(string $event, array $context = []): void
    {
        $this->log('info', $event, $context);
    }

    public function warning(string $event, array $context = []): void
    {
        $this->log('warning', $event, $context);
    }

    public function error(string $event, array $context = []): void
    {
        $this->log('error', $event, $context);
    }

    public function log(string $level, string $event, array $context = []): void
    {
        $this->channel('app.log', $level, $event, $context);
    }

    /**
     * Write a structured record to a named channel inside the protected log directory.
     */
    public function channel(string $channel, string $level, string $event, array $context = []): void
    {
        if (!$this->enabled) {
            return;
        }
        $level = strtolower($level);
        if ((self::LEVELS[$level] ?? 20) < $this->threshold) {
            return;
        }

        $file = $this->directory . '/' . basename($channel);
        $record = [
            'timestamp' => (new \DateTimeImmutable('now', new \DateTimeZone($this->timezone)))->format('c'),
            'level' => $level,
            'event' => $event,
            'context' => $this->redact($context),
        ];
        $line = json_encode(
            $record,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
        );
        if ($line === false) {
            $line = '{"level":"error","event":"log_encode_failed"}';
        }
        $line .= "\n";

        try {
            $this->ensureDirectory();
            $this->rotateIfNeeded($file, strlen($line));
            @file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
            if (random_int(1, 200) === 1) {
                $this->prune();
            }
        } catch (\Throwable) {
            // Logging must never break a request or leak an exception page.
        }
    }

    /**
     * Remove rotated log files older than the configured retention window.
     */
    public function prune(): int
    {
        $removed = 0;
        $cutoff = time() - ($this->retentionDays * 86400);
        foreach (glob($this->directory . '/*.log.*') ?: [] as $file) {
            if (is_file($file) && filemtime($file) !== false && filemtime($file) < $cutoff) {
                if (@unlink($file)) {
                    $removed++;
                }
            }
        }
        return $removed;
    }

    private function ensureDirectory(): void
    {
        if (!is_dir($this->directory)) {
            @mkdir($this->directory, 0750, true);
        }
    }

    private function rotateIfNeeded(string $file, int $incoming): void
    {
        clearstatcache(true, $file);
        if (!is_file($file) || (filesize($file) + $incoming) <= $this->maxFileBytes) {
            return;
        }

        for ($i = $this->maxFiles - 1; $i >= 1; $i--) {
            $from = $file . '.' . $i;
            $to = $file . '.' . ($i + 1);
            if (!is_file($from)) {
                continue;
            }
            if ($i === $this->maxFiles - 1) {
                @unlink($from);
            } else {
                @rename($from, $to);
            }
        }
        if ($this->maxFiles > 1) {
            @rename($file, $file . '.1');
        } else {
            @unlink($file);
        }
    }

    private function redact(array $context): array
    {
        $out = [];
        foreach ($context as $key => $value) {
            if (is_string($key) && preg_match('/token(?!_id)|authorization|password|secret|content|body/i', $key) === 1) {
                // Preserve summaries already redacted upstream (e.g. AuditLogger's "[redacted N bytes]").
                $out[$key] = is_string($value) && preg_match('/^\[redacted(?: \d+ bytes)?\]$/', $value) === 1
                    ? $value
                    : '[redacted]';
                continue;
            }
            if (is_string($value)) {
                $value = preg_replace('/Bearer\s+[A-Za-z0-9._~+\/-]+=*/i', 'Bearer [redacted]', $value) ?? '[redacted]';
                $out[$key] = strlen($value) > 500 ? substr($value, 0, 500) . '…' : $value;
            } elseif (is_array($value)) {
                $out[$key] = $this->redact($value);
            } else {
                $out[$key] = $value;
            }
        }
        return $out;
    }
}
