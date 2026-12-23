<?php

declare(strict_types=1);

namespace Assistant\Database\Confirmation;

use Assistant\Core\Config;
use Assistant\Exception\ConfirmationException;
use Assistant\Exception\DatabaseException;
use RuntimeException;

/**
 * Two-phase confirmation for destructive database operations.
 *
 * Phase A (prepare): validates permissions, computes a preview, and stores a
 * pending operation with a cryptographically secure single-use challenge.
 * Nothing is executed.
 *
 * Phase B (confirm): the only path to execution. The challenge is verified,
 * the record is atomically claimed/removed before the query runs (replay-safe
 * even under concurrent confirms), permissions are rechecked via the optional
 * pre-execution callback, and the frozen operation is executed exactly as stored.
 *
 * Records live under storage/cache/dbconfirmations (outside the public document
 * root), one JSON file per operation, named by SHA-256 of the operation id so
 * ids never appear in filenames. Files are HMAC-signed with a server-side key
 * so local tampering is detected.
 */
final class ConfirmationManager
{
    public function __construct(
        private readonly Config $config,
        private readonly \Assistant\Logging\AuditLogger $audit,
        private readonly string $cacheDirectory,
    ) {
    }

    private function dir(): string
    {
        $dir = rtrim($this->cacheDirectory, '/\\') . '/dbconfirmations';
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new DatabaseException('Confirmation state directory is not available.');
        }
        return $dir;
    }

    private function fileFor(string $operationId): string
    {
        return $this->dir() . '/' . hash('sha256', $operationId) . '.json';
    }

    /**
     * Prepare (but do not execute) a destructive operation.
     *
     * @param array<string, mixed> $operation Frozen description of the exact operation.
     * @return array{operation_id: string, challenge: string, expires_at: int, expires_at_iso: string, operation: array<string, mixed>}
     */
    public function prepare(string $tokenId, array $operation): array
    {
        $operationId = bin2hex(random_bytes(16));
        $challenge = bin2hex(random_bytes(24));
        $ttl = (int) $this->config->get('database.confirmation_ttl_seconds', 300);
        $expiresAt = time() + $ttl;

        $record = [
            'operation_id' => $operationId,
            'token_id' => $tokenId,
            'operation' => $operation,
            'challenge' => $challenge,
            'created_at' => time(),
            'expires_at' => $expiresAt,
            'hmac' => $this->sign($operationId, $challenge, $operation),
        ];
        $this->atomicWrite($this->fileFor($operationId), $record);
        $this->cleanup();
        $this->audit->record('db.confirmation.created', [
            'operation_id' => $operationId,
            'token_id' => $tokenId,
            'action' => $operation['action'] ?? null,
            'connection' => $operation['connection'] ?? null,
            'table' => $operation['table'] ?? null,
            'expires_in_seconds' => $ttl,
        ]);

        return [
            'operation_id' => $operationId,
            'challenge' => $challenge,
            'expires_at' => $expiresAt,
            'expires_at_iso' => gmdate('Y-m-d\TH:i:s\Z', $expiresAt),
            'operation' => $operation,
        ];
    }

    /**
     * Validate a confirmation and atomically mark the operation as consumed.
     * Returns the frozen operation payload. Execution happens after this call.
     *
     * @param callable(array<string, mixed>): void|null $beforeExecute Revalidation hook run after
     *        the record is consumed but before the "executed" audit event is recorded.
     * @return array{operation: array<string, mixed>, token_id: string}
     */
    public function confirm(string $operationId, string $challenge, string $tokenId, ?callable $beforeExecute = null): array
    {
        $id = $this->normalizeId($operationId);
        $file = $this->fileFor($id);
        if (!is_file($file)) {
            $this->audit->record('db.confirmation.rejected', ['operation_id' => $id, 'token_id' => $tokenId, 'reason' => 'unknown_operation'], 'warning');
            throw new ConfirmationException('Unknown or already executed operation id.');
        }

        // Exclusive claim: rename is atomic on both POSIX and Windows, so two
        // concurrent confirmations cannot both proceed with the same record.
        $claim = $this->claim($file);
        if ($claim === null) {
            $this->audit->record('db.confirmation.rejected', ['operation_id' => $id, 'token_id' => $tokenId, 'reason' => 'unknown_operation'], 'warning');
            throw new ConfirmationException('Unknown or already executed operation id.');
        }

        try {
            $record = $this->loadRecord($claim);
        } catch (RuntimeException) {
            $this->reject($claim, $id, $tokenId, 'corrupt_record');
            throw new ConfirmationException('The confirmation record is invalid or has been corrupted.');
        }

        if (!hash_equals((string) $record['operation_id'], $id)) {
            $this->reject($claim, $id, $tokenId, 'corrupt_record');
            throw new ConfirmationException('The confirmation record is invalid or has been corrupted.');
        }
        if (!hash_equals((string) $record['token_id'], $tokenId)) {
            $this->reject($claim, $id, $tokenId, 'foreign_operation');
            throw new ConfirmationException('This confirmation belongs to a different token.');
        }
        if ((int) $record['expires_at'] < time()) {
            $this->reject($claim, $id, $tokenId, 'expired');
            throw new ConfirmationException('The confirmation has expired. Request a new confirmation.');
        }
        try {
            $expectedHmac = $this->sign($id, (string) $record['challenge'], $record['operation']);
        } catch (\Throwable) {
            $this->reject($claim, $id, $tokenId, 'tampered');
            throw new ConfirmationException('The confirmation record failed integrity verification.');
        }
        if (!hash_equals((string) $record['hmac'], $expectedHmac)) {
            $this->reject($claim, $id, $tokenId, 'tampered');
            throw new ConfirmationException('The confirmation record failed integrity verification.');
        }
        if (!is_string($challenge) || strlen($challenge) < 32 || !hash_equals((string) $record['challenge'], $challenge)) {
            $this->reject($claim, $id, $tokenId, 'invalid_challenge');
            throw new ConfirmationException('The confirmation challenge is invalid.');
        }

        // Single-use: remove the consumed record before the caller executes anything.
        if (!$this->remove($claim)) {
            throw new DatabaseException('Failed to consume the confirmation record.');
        }
        if ($beforeExecute !== null) {
            $beforeExecute($record['operation']);
        }
        $this->audit->record('db.confirmation.executed', [
            'operation_id' => $id,
            'token_id' => $tokenId,
            'action' => $record['operation']['action'] ?? null,
            'connection' => $record['operation']['connection'] ?? null,
            'table' => $record['operation']['table'] ?? null,
        ]);

        return ['operation' => $record['operation'], 'token_id' => $record['token_id']];
    }

    /**
     * Explicitly cancel a pending operation (e.g. the user declined).
     */
    public function cancel(string $operationId, string $tokenId): bool
    {
        $id = $this->normalizeId($operationId);
        $file = $this->fileFor($id);
        if (!is_file($file)) {
            return false;
        }
        // Claim first: a concurrent confirm/cancel must not both act on one record.
        $claim = $this->claim($file);
        if ($claim === null) {
            return false;
        }
        try {
            $record = $this->loadRecord($claim);
        } catch (RuntimeException) {
            $this->reject($claim, $id, $tokenId, 'corrupt_record');
            throw new ConfirmationException('The confirmation record is invalid or has been corrupted.');
        }
        if (!hash_equals((string) $record['token_id'], $tokenId)) {
            // Put a foreign record back untouched; only its owner may consume it.
            @rename($claim, $file);
            throw new ConfirmationException('This confirmation belongs to a different token.');
        }
        if (!hash_equals((string) $record['operation_id'], $id)) {
            $this->reject($claim, $id, $tokenId, 'corrupt_record');
            throw new ConfirmationException('The confirmation record is invalid or has been corrupted.');
        }
        if (!$this->remove($claim)) {
            throw new DatabaseException('Failed to cancel the confirmation record.');
        }
        $this->audit->record('db.confirmation.rejected', ['operation_id' => $id, 'token_id' => $tokenId, 'reason' => 'cancelled_by_user']);
        return true;
    }

    /**
     * Opportunistic cleanup of expired records and stale abandoned claims (no cron required).
     */
    public function cleanup(): int
    {
        $removed = 0;
        $dir = $this->dir();
        foreach (glob($dir . '/*.json') ?: [] as $file) {
            try {
                $record = $this->loadRecord($file);
            } catch (RuntimeException) {
                @unlink($file);
                $removed++;
                continue;
            }
            if ((int) $record['expires_at'] < time()) {
                @unlink($file);
                $removed++;
            }
        }
        $ttl = max(60, (int) $this->config->get('database.confirmation_ttl_seconds', 300));
        foreach (glob($dir . '/*.claim') ?: [] as $file) {
            $mtime = @filemtime($file);
            if (is_int($mtime) && $mtime < time() - $ttl) {
                @unlink($file);
                $removed++;
            }
        }
        return $removed;
    }

    private function claim(string $file): ?string
    {
        $claim = $file . '.' . bin2hex(random_bytes(4)) . '.claim';
        return @rename($file, $claim) ? $claim : null;
    }

    private function remove(string $file): bool
    {
        return @unlink($file);
    }

    private function reject(string $file, string $operationId, string $tokenId, string $reason): void
    {
        @unlink($file);
        $this->audit->record('db.confirmation.rejected', ['operation_id' => $operationId, 'token_id' => $tokenId, 'reason' => $reason], 'warning');
    }

    private function sign(string $operationId, string $challenge, array $operation): string
    {
        $key = (string) $this->config->get('database.secret', '');
        if ($key === '') {
            // Derive a stable per-installation key from the configured token hashes so
            // records cannot be transplanted between installs.
            $tokenHashes = array_map(
                static fn (array $t): string => (string) ($t['token_sha256'] ?? ''),
                (array) $this->config->get('auth.tokens', [])
            );
            $key = hash('sha256', 'assistant-confirmations|' . json_encode(array_values($tokenHashes)) . '|' . $this->config->get('storage.cache_directory', ''));
        }
        $payload = $operationId . '|' . $challenge . '|' . json_encode($operation, JSON_THROW_ON_ERROR);
        return hash_hmac('sha256', $payload, $key);
    }

    /**
     * @return array{operation_id: string, token_id: string, challenge: string, expires_at: int, operation: array<string, mixed>, hmac: string}
     */
    private function loadRecord(string $file): array
    {
        $raw = @file_get_contents($file);
        if ($raw === false) {
            throw new RuntimeException('Unreadable confirmation record.');
        }
        try {
            $record = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new RuntimeException('Corrupt confirmation record.');
        }
        if (!is_array($record)) {
            throw new RuntimeException('Corrupt confirmation record.');
        }
        foreach (['operation_id', 'token_id', 'challenge', 'hmac'] as $key) {
            if (!isset($record[$key]) || !is_string($record[$key]) || $record[$key] === '') {
                throw new RuntimeException('Corrupt confirmation record.');
            }
        }
        if (!isset($record['expires_at']) || !is_int($record['expires_at'])) {
            throw new RuntimeException('Corrupt confirmation record.');
        }
        if (!isset($record['operation']) || !is_array($record['operation']) || array_is_list($record['operation'])) {
            throw new RuntimeException('Corrupt confirmation record.');
        }
        /** @var array{operation_id: string, token_id: string, challenge: string, expires_at: int, operation: array<string, mixed>, hmac: string} $record */
        return $record;
    }

    private function atomicWrite(string $file, array $record): void
    {
        $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (file_put_contents($tmp, json_encode($record, JSON_THROW_ON_ERROR) . "\n") === false) {
            throw new DatabaseException('Failed to store the confirmation record.');
        }
        if (!rename($tmp, $file)) {
            @unlink($tmp);
            throw new DatabaseException('Failed to store the confirmation record.');
        }
        @chmod($file, 0600);
    }

    private function normalizeId(string $id): string
    {
        if (!preg_match('/^[a-f0-9]{32}$/', $id)) {
            throw new ConfirmationException('Invalid operation id.');
        }
        return $id;
    }
}
