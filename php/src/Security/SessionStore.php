<?php

declare(strict_types=1);

namespace Assistant\Security;

use Assistant\Core\Config;

/**
 * File-backed session store for legacy (pre-2026-07-28) MCP clients that rely on
 * the initialize handshake and the Mcp-Session-Id header.
 * Sessions are bound to the authenticating token id and expire after inactivity.
 */
final class SessionStore
{
    private string $directory;

    public function __construct(private readonly Config $config, string $cacheDirectory)
    {
        $this->directory = rtrim(str_replace('\\', '/', $cacheDirectory), '/') . '/sessions';
        if (!is_dir($this->directory)) {
            @mkdir($this->directory, 0750, true);
        }
    }

    /**
     * @param array<string, mixed> $clientInfo
     * @return array{id: string, protocol_version: string, token_id: string, created_at: int, expires_at: int}
     */
    public function create(string $tokenId, string $protocolVersion, array $clientInfo = []): array
    {
        $id = bin2hex(random_bytes(24));
        $now = time();
        $ttl = (int) $this->config->get('mcp.session_ttl_seconds');
        $session = [
            'id' => $id,
            'token_id' => $tokenId,
            'protocol_version' => $protocolVersion,
            'client_info' => $clientInfo,
            'created_at' => $now,
            'last_seen' => $now,
            'expires_at' => $now + $ttl,
        ];
        $this->write($session);
        if (random_int(1, 50) === 1) {
            $this->cleanup();
        }
        return $session;
    }

    /**
     * Load a valid session belonging to the given token, refreshing its sliding expiry.
     *
     * @return array<string, mixed>|null
     */
    public function get(string $sessionId, string $tokenId): ?array
    {
        if (!$this->validId($sessionId)) {
            return null;
        }
        $session = $this->read($sessionId);
        if ($session === null) {
            return null;
        }
        if (!is_string($session['token_id'] ?? null) || !hash_equals($session['token_id'], $tokenId)) {
            return null;
        }
        $now = time();
        $expiresAt = (int) ($session['expires_at'] ?? 0);
        if ($expiresAt < $now) {
            $this->delete($sessionId);
            return null;
        }
        if ($now - (int) ($session['last_seen'] ?? 0) >= 30) {
            $session['last_seen'] = $now;
            $session['expires_at'] = $now + (int) $this->config->get('mcp.session_ttl_seconds');
            $this->write($session);
        }
        return $session;
    }

    public function delete(string $sessionId): bool
    {
        if (!$this->validId($sessionId)) {
            return false;
        }
        $file = $this->file($sessionId);
        if (!is_file($file)) {
            return false;
        }
        return @unlink($file);
    }

    public function cleanup(): int
    {
        $removed = 0;
        $now = time();
        foreach (glob($this->directory . '/*.json') ?: [] as $file) {
            $raw = @file_get_contents($file);
            $data = is_string($raw) ? json_decode($raw, true) : null;
            if (!is_array($data) || (int) ($data['expires_at'] ?? 0) < $now) {
                if (@unlink($file)) {
                    $removed++;
                }
            }
        }
        return $removed;
    }

    public function validId(string $sessionId): bool
    {
        return preg_match('/\A[a-f0-9]{32,96}\z/', $sessionId) === 1;
    }

    /**
     * @param array<string, mixed> $session
     */
    private function write(array $session): void
    {
        $file = $this->file((string) $session['id']);
        $encoded = json_encode($session);
        if ($encoded === false) {
            throw new \RuntimeException('Unable to encode session.');
        }
        if (!is_dir($this->directory)) {
            @mkdir($this->directory, 0750, true);
        }
        @file_put_contents($file, $encoded, LOCK_EX);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function read(string $sessionId): ?array
    {
        $file = $this->file($sessionId);
        if (!is_file($file)) {
            return null;
        }
        $raw = @file_get_contents($file);
        if (!is_string($raw)) {
            return null;
        }
        $data = json_decode($raw, true);
        return is_array($data) ? $data : null;
    }

    private function file(string $sessionId): string
    {
        return $this->directory . '/' . hash('sha256', $sessionId) . '.json';
    }
}
