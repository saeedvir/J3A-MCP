<?php

declare(strict_types=1);

namespace Assistant\ConfigUi;

use Assistant\Core\Config;

/**
 * File-backed administrator sessions for the /config-mcp web UI.
 *
 * Only a random session id is sent to the browser; the storage file is named
 * by the SHA-256 of that id and holds the CSRF token, expiry and a fingerprint
 * of the current admin password hash. Changing the password therefore
 * invalidates every existing session, and destroying a session removes its
 * file immediately (logout). Files live under the protected cache directory
 * and never contain plaintext credentials or the session id.
 */
final class AdminSessionStore
{
    public const TTL_SECONDS = 1800;

    private string $directory;

    public function __construct(private readonly Config $config)
    {
        $cache = rtrim(str_replace('\\', '/', (string) $config->get('storage.cache_directory')), '/');
        $this->directory = $cache . '/config-ui-sessions';
    }

    /**
     * @return array{id: string, csrf: string, expires_at: int}
     */
    public function create(string $passwordHash): array
    {
        $this->ensureDirectory();
        $id = bin2hex(random_bytes(32));
        $csrf = bin2hex(random_bytes(16));
        $expiresAt = time() + self::TTL_SECONDS;
        $payload = json_encode([
            'expires_at' => $expiresAt,
            'csrf' => $csrf,
            'credential' => self::credentialFingerprint($passwordHash),
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $file = $this->fileFor($id);
        if (@file_put_contents($file, $payload, LOCK_EX) === false) {
            throw new \RuntimeException('Unable to persist configuration UI session.');
        }
        @chmod($file, 0600);
        if (random_int(1, 20) === 1) {
            $this->cleanup();
        }
        return ['id' => $id, 'csrf' => $csrf, 'expires_at' => $expiresAt];
    }

    /**
     * @return array{id: string, csrf: string, expires_at: int}|null
     */
    public function load(string $id, string $passwordHash): ?array
    {
        if (preg_match('/^[a-f0-9]{64}$/', $id) !== 1) {
            return null;
        }
        $file = $this->fileFor($id);
        $raw = @file_get_contents($file);
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $data = json_decode($raw, true);
        if (
            !is_array($data)
            || !is_int($data['expires_at'] ?? null)
            || !is_string($data['csrf'] ?? null)
            || !is_string($data['credential'] ?? null)
            || preg_match('/^[a-f0-9]{32}$/', $data['csrf']) !== 1
        ) {
            @unlink($file);
            return null;
        }
        if (
            $data['expires_at'] < time()
            || !hash_equals(self::credentialFingerprint($passwordHash), $data['credential'])
        ) {
            @unlink($file);
            return null;
        }
        return ['id' => $id, 'csrf' => $data['csrf'], 'expires_at' => $data['expires_at']];
    }

    public function destroy(string $id): void
    {
        if (preg_match('/^[a-f0-9]{64}$/', $id) !== 1) {
            return;
        }
        $file = $this->fileFor($id);
        if (is_file($file)) {
            @unlink($file);
        }
    }

    public static function credentialFingerprint(string $passwordHash): string
    {
        return hash(
            'sha256',
            "assistant-config-admin-session-v1\0" . ($passwordHash !== '' ? $passwordHash : 'default-admin')
        );
    }

    private function fileFor(string $id): string
    {
        return $this->directory . '/' . hash('sha256', $id) . '.json';
    }

    private function ensureDirectory(): void
    {
        if (!is_dir($this->directory)) {
            @mkdir($this->directory, 0750, true);
        }
        if (!is_dir($this->directory) || !is_writable($this->directory)) {
            throw new \RuntimeException('Configuration UI session directory is not writable.');
        }
    }

    private function cleanup(): void
    {
        $now = time();
        foreach (glob($this->directory . '/*.json') ?: [] as $file) {
            $raw = @file_get_contents($file);
            $data = is_string($raw) ? json_decode($raw, true) : null;
            if (!is_array($data) || !is_int($data['expires_at'] ?? null) || $data['expires_at'] < $now) {
                @unlink($file);
            }
        }
    }
}
