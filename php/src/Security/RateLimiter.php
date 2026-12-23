<?php

declare(strict_types=1);

namespace Assistant\Security;

use Assistant\Core\Config;
use Assistant\Exception\RateLimitException;

/**
 * File-backed fixed-window rate limiter stored in the server's protected cache directory.
 * Keyed by token id (or an arbitrary caller-supplied key), so one client cannot exhaust another's quota.
 */
final class RateLimiter
{
    private string $directory;

    public function __construct(
        private readonly Config $config,
        string $cacheDirectory,
    ) {
        $this->directory = rtrim(str_replace('\\', '/', $cacheDirectory), '/') . '/ratelimit';
    }

    /**
     * Consume one request for the key or throw RateLimitException when the window is exhausted.
     *
     * @return array{allowed: bool, limit: int, remaining: int, reset_at: int}
     */
    public function consume(string $key): array
    {
        $max = (int) $this->config->get('rate_limit.max_requests');
        $window = (int) $this->config->get('rate_limit.window_seconds');
        if ($this->config->get('rate_limit.enabled') !== true) {
            return ['allowed' => true, 'limit' => $max, 'remaining' => $max, 'reset_at' => time() + $window];
        }

        $file = $this->fileFor($key);
        $handle = $this->open($file);
        $now = time();
        try {
            if (!flock($handle, LOCK_EX)) {
                // Fail open on filesystem lock issues rather than making the server unusable.
                return ['allowed' => true, 'limit' => $max, 'remaining' => $max, 'reset_at' => $now + $window];
            }
            $raw = stream_get_contents($handle);
            $data = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
            $start = is_array($data) && isset($data['window_start']) ? (int) $data['window_start'] : $now;
            $count = is_array($data) && isset($data['count']) ? (int) $data['count'] : 0;
            if ($now - $start >= $window || $now < $start) {
                $start = $now;
                $count = 0;
            }
            $resetAt = $start + $window;
            if ($count >= $max) {
                flock($handle, LOCK_UN);
                $retryAfter = max(1, $resetAt - $now);
                throw new RateLimitException(
                    sprintf('Rate limit exceeded: %d requests per %d seconds. Retry after %d seconds.', $max, $window, $retryAfter),
                    $retryAfter
                );
            }
            $count++;
            $payload = json_encode(['window_start' => $start, 'count' => $count]);
            ftruncate($handle, 0);
            rewind($handle);
            if (is_string($payload)) {
                fwrite($handle, $payload);
            }
            fflush($handle);
            flock($handle, LOCK_UN);
        } finally {
            fclose($handle);
        }

        if (random_int(1, 100) === 1) {
            $this->cleanup($window);
        }

        return ['allowed' => true, 'limit' => $max, 'remaining' => max(0, $max - $count), 'reset_at' => $resetAt];
    }

    private function fileFor(string $key): string
    {
        $this->ensureDirectory();
        return $this->directory . '/' . hash('sha256', $key) . '.json';
    }

    /**
     * @return resource
     */
    private function open(string $file)
    {
        $handle = @fopen($file, 'c+');
        if ($handle === false) {
            $this->ensureDirectory();
            $handle = @fopen($file, 'c+');
        }
        if ($handle === false) {
            throw new \RuntimeException('Unable to open rate-limit storage.');
        }
        return $handle;
    }

    private function ensureDirectory(): void
    {
        if (!is_dir($this->directory)) {
            @mkdir($this->directory, 0750, true);
        }
    }

    private function cleanup(int $window): void
    {
        $cutoff = time() - max(3600, $window * 4);
        foreach (glob($this->directory . '/*.json') ?: [] as $file) {
            $mtime = @filemtime($file);
            if ($mtime !== false && $mtime < $cutoff) {
                @unlink($file);
            }
        }
    }
}
