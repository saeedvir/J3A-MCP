<?php

declare(strict_types=1);

/**
 * Two-phase confirmation lifecycle for destructive database operations:
 * no early execution, wrong/expired/tampered/foreign/replayed challenge handling,
 * HMAC binding to the configured secret, cancellation, and audit records.
 */

function confirm_fail(TestEnvironment $env, string $token, string $tool, array $args): string
{
    try {
        $env->tool($tool, $args, $token);
    } catch (TestFailure $e) {
        return $e->getMessage();
    }
    throw new TestFailure('Expected tool failure for ' . $tool . ', but it succeeded.');
}

function confirm_rows(TestEnvironment $env, string $token, string $table): int
{
    return (int) $env->tool('db_count_records', ['table' => $table], $token)['count'];
}

function confirm_dir(TestEnvironment $env): string
{
    return rtrim((string) $env->config->get('storage.cache_directory'), '/\\') . '/dbconfirmations';
}

function confirm_file(TestEnvironment $env, string $operationId): string
{
    return confirm_dir($env) . '/' . hash('sha256', $operationId) . '.json';
}

function confirm_delete_preview(TestEnvironment $env, string $token = DbTestEnv::TOKEN_FULL, int $id = 1): array
{
    return $env->tool('db_delete_record', [
        'table' => 'users',
        'where' => ['id' => $id],
    ], $token);
}

return [
    'confirmation_is_single_use_token_bound_and_never_executes_early' => static function (): void {
        $env = DbTestEnv::create();
        DbTestEnv::fixture($env);
        $full = DbTestEnv::TOKEN_FULL;
        $ro = DbTestEnv::TOKEN_RO;

        $preview = confirm_delete_preview($env, $full, 1);
        Assert::same(true, $preview['confirmation_required']);
        Assert::matches('/^[a-f0-9]{32}$/', (string) $preview['operation_id']);
        Assert::matches('/^[a-f0-9]{48}$/', (string) $preview['challenge']);
        Assert::true((int) $preview['expires_in_seconds'] > 0);
        Assert::true((int) $preview['expires_in_seconds'] <= 300);
        Assert::contains('irreversible', strtolower(json_encode($preview['preview'])));

        // Preparing the operation wrote one protected record and ran nothing.
        $file = confirm_file($env, (string) $preview['operation_id']);
        Assert::true(is_file($file), 'confirmation record exists in the protected cache directory');
        Assert::same(3, confirm_rows($env, $full, 'users'), 'prepare must not delete anything');
        $record = json_decode((string) file_get_contents($file), true);
        Assert::same('db-full', (string) $record['token_id']);
        Assert::same((string) $preview['challenge'], (string) $record['challenge']);
        Assert::matches('/^[a-f0-9]{64}$/', (string) $record['hmac']);

        // A different token cannot confirm someone else's operation, and the failed
        // attempt burns the record (single-use even on rejection).
        $msg = confirm_fail($env, $ro, 'db_confirm_operation', [
            'operation_id' => $preview['operation_id'],
            'challenge' => $preview['challenge'],
        ]);
        Assert::contains('different token', $msg);
        Assert::false(is_file($file), 'foreign attempt removed the pending record');
        Assert::same(3, confirm_rows($env, $full, 'users'));
        $msg = confirm_fail($env, $full, 'db_confirm_operation', [
            'operation_id' => $preview['operation_id'],
            'challenge' => $preview['challenge'],
        ]);
        Assert::contains('Unknown or already executed', $msg);

        // Happy path: the owner confirms with the exact id + challenge, once.
        $preview2 = confirm_delete_preview($env, $full, 1);
        $done = $env->tool('db_confirm_operation', [
            'operation_id' => $preview2['operation_id'],
            'challenge' => $preview2['challenge'],
        ], $full);
        Assert::same(true, $done['executed']);
        Assert::same('delete_records', (string) $done['action']);
        Assert::same(1, (int) $done['affected']);
        Assert::same(2, confirm_rows($env, $full, 'users'), 'the confirmed delete removed exactly one row');
        Assert::false(is_file(confirm_file($env, (string) $preview2['operation_id'])), 'record deleted before execution');

        // Replay of the consumed confirmation is rejected and changes nothing.
        $msg = confirm_fail($env, $full, 'db_confirm_operation', [
            'operation_id' => $preview2['operation_id'],
            'challenge' => $preview2['challenge'],
        ]);
        Assert::contains('Unknown or already executed', $msg);
        Assert::same(2, confirm_rows($env, $full, 'users'));

        // Audit trail: lifecycle events are recorded, the raw challenge is never logged.
        $audit = $env->readLog('audit.log');
        Assert::contains('db.confirmation.created', $audit);
        Assert::contains('db.confirmation.executed', $audit);
        Assert::contains('"reason":"foreign_operation"', $audit);
        Assert::contains('"reason":"unknown_operation"', $audit);
        Assert::notContains((string) $preview['challenge'], $audit, 'challenge must never appear in the audit log');
        Assert::notContains((string) $preview2['challenge'], $audit, 'challenge must never appear in the audit log');
    },

    'wrong_expired_and_tampered_confirmations_are_rejected_without_execution' => static function (): void {
        $env = DbTestEnv::create();
        DbTestEnv::fixture($env);
        $full = DbTestEnv::TOKEN_FULL;

        // 1) Wrong challenge of the right shape.
        $p1 = confirm_delete_preview($env, $full, 1);
        $msg = confirm_fail($env, $full, 'db_confirm_operation', [
            'operation_id' => $p1['operation_id'],
            'challenge' => str_repeat('a', 48),
        ]);
        Assert::contains('challenge is invalid', $msg);
        Assert::false(is_file(confirm_file($env, (string) $p1['operation_id'])));
        Assert::same(3, confirm_rows($env, $full, 'users'), 'wrong challenge executed nothing');

        // 2) Expired record: expire the stored record, keep its valid HMAC.
        $p2 = confirm_delete_preview($env, $full, 1);
        $file2 = confirm_file($env, (string) $p2['operation_id']);
        $record2 = json_decode((string) file_get_contents($file2), true);
        $record2['expires_at'] = time() - 5;
        file_put_contents($file2, json_encode($record2) . "\n");
        $msg = confirm_fail($env, $full, 'db_confirm_operation', [
            'operation_id' => $p2['operation_id'],
            'challenge' => $p2['challenge'],
        ]);
        Assert::contains('expired', $msg);
        Assert::false(is_file($file2), 'expired record was removed');
        Assert::same(3, confirm_rows($env, $full, 'users'), 'expired confirmation executed nothing');

        // 3) Tampered operation payload without re-signing: the HMAC must catch it.
        $p3 = confirm_delete_preview($env, $full, 1);
        $file3 = confirm_file($env, (string) $p3['operation_id']);
        $record3 = json_decode((string) file_get_contents($file3), true);
        $record3['operation']['statements'][0]['sql'] = 'DELETE FROM "users"';
        $record3['operation']['statements'][0]['params'] = [];
        file_put_contents($file3, json_encode($record3) . "\n");
        $msg = confirm_fail($env, $full, 'db_confirm_operation', [
            'operation_id' => $p3['operation_id'],
            'challenge' => $p3['challenge'],
        ]);
        Assert::contains('integrity verification', $msg);
        Assert::false(is_file($file3));
        Assert::same(3, confirm_rows($env, $full, 'users'), 'tampered record executed nothing');

        // 4) Tampered challenge stored in the record is also detected (HMAC covers it).
        $p4 = confirm_delete_preview($env, $full, 1);
        $file4 = confirm_file($env, (string) $p4['operation_id']);
        $record4 = json_decode((string) file_get_contents($file4), true);
        $record4['challenge'] = str_repeat('b', 48);
        file_put_contents($file4, json_encode($record4) . "\n");
        $msg = confirm_fail($env, $full, 'db_confirm_operation', [
            'operation_id' => $p4['operation_id'],
            'challenge' => str_repeat('b', 48),
        ]);
        Assert::contains('integrity verification', $msg);
        Assert::false(is_file($file4));
        Assert::same(3, confirm_rows($env, $full, 'users'));

        // 5) A record correctly signed with the configured secret is accepted; this
        //    proves the HMAC is computed over operation_id|challenge|operation using
        //    database.secret, with no other hidden binding.
        $p5 = confirm_delete_preview($env, $full, 2);
        $file5 = confirm_file($env, (string) $p5['operation_id']);
        $record5 = json_decode((string) file_get_contents($file5), true);
        $record5['operation']['statements'][0]['sql'] = 'DELETE FROM "users" WHERE "id" = ?';
        $record5['operation']['statements'][0]['params'] = [2];
        $record5['hmac'] = hash_hmac(
            'sha256',
            $p5['operation_id'] . '|' . $p5['challenge'] . '|' . json_encode($record5['operation'], JSON_THROW_ON_ERROR),
            'test-confirmation-secret'
        );
        file_put_contents($file5, json_encode($record5) . "\n");
        $done = $env->tool('db_confirm_operation', [
            'operation_id' => $p5['operation_id'],
            'challenge' => $p5['challenge'],
        ], $full);
        Assert::same(true, $done['executed']);
        Assert::same(2, confirm_rows($env, $full, 'users'), 'row 2 deleted, row 1 kept');
        $remaining = $env->tool('db_get_records', ['table' => 'users', 'order_by' => ['id ASC']], $full);
        Assert::same([1, 3], array_map(static fn (array $r): int => (int) $r['id'], $remaining['rows']));

        $audit = $env->readLog('audit.log');
        Assert::contains('"reason":"invalid_challenge"', $audit);
        Assert::contains('"reason":"expired"', $audit);
        Assert::contains('"reason":"tampered"', $audit);
        Assert::contains('db.confirmation.executed', $audit);
    },

    'derived_signing_key_works_when_no_secret_is_configured' => static function (): void {
        $env = DbTestEnv::create(['database' => ['secret' => '']]);
        DbTestEnv::fixture($env);
        $full = DbTestEnv::TOKEN_FULL;

        $preview = confirm_delete_preview($env, $full, 3);
        $record = json_decode((string) file_get_contents(confirm_file($env, (string) $preview['operation_id'])), true);
        // Empty secret -> key is derived from token hashes + cache directory, not from the challenge.
        Assert::notContains('test-confirmation-secret', (string) json_encode($record));
        $done = $env->tool('db_confirm_operation', [
            'operation_id' => $preview['operation_id'],
            'challenge' => $preview['challenge'],
        ], $full);
        Assert::same(true, $done['executed']);
        Assert::same(2, confirm_rows($env, $full, 'users'));

        // A record signed with a different secret is rejected.
        $preview2 = confirm_delete_preview($env, $full, 1);
        $file2 = confirm_file($env, (string) $preview2['operation_id']);
        $record2 = json_decode((string) file_get_contents($file2), true);
        $record2['hmac'] = hash_hmac(
            'sha256',
            $preview2['operation_id'] . '|' . $preview2['challenge'] . '|' . json_encode($record2['operation'], JSON_THROW_ON_ERROR),
            'some-other-secret'
        );
        file_put_contents($file2, json_encode($record2) . "\n");
        $msg = confirm_fail($env, $full, 'db_confirm_operation', [
            'operation_id' => $preview2['operation_id'],
            'challenge' => $preview2['challenge'],
        ]);
        Assert::contains('integrity verification', $msg);
        Assert::same(2, confirm_rows($env, $full, 'users'));
    },

    'cancel_is_owner_only_removes_the_record_and_is_audited' => static function (): void {
        $env = DbTestEnv::create();
        DbTestEnv::fixture($env);
        $full = DbTestEnv::TOKEN_FULL;
        $ro = DbTestEnv::TOKEN_RO;

        $preview = $env->tool('db_drop_table', ['table' => 'orders'], $full);
        Assert::same(true, $preview['confirmation_required']);
        $file = confirm_file($env, (string) $preview['operation_id']);
        Assert::true(is_file($file));

        // Foreign token cannot cancel somebody else's pending operation.
        $msg = confirm_fail($env, $ro, 'db_cancel_operation', ['operation_id' => $preview['operation_id']]);
        Assert::contains('different token', $msg);
        Assert::true(is_file($file), 'foreign cancel must not remove the record');

        // Owner cancels: the pending drop is discarded and cannot be confirmed later.
        $cancelled = $env->tool('db_cancel_operation', ['operation_id' => $preview['operation_id']], $full);
        Assert::same(true, $cancelled['cancelled']);
        Assert::false(is_file($file));
        Assert::same(1, confirm_rows($env, $full, 'orders'), 'cancelled drop left the table intact');
        $again = $env->tool('db_cancel_operation', ['operation_id' => $preview['operation_id']], $full);
        Assert::same(false, $again['cancelled'], 'cancelling an already cancelled id is a no-op');
        $msg = confirm_fail($env, $full, 'db_confirm_operation', [
            'operation_id' => $preview['operation_id'],
            'challenge' => $preview['challenge'],
        ]);
        Assert::contains('Unknown or already executed', $msg);

        // Malformed ids are rejected by input validation before any file access.
        $msg = confirm_fail($env, $full, 'db_cancel_operation', ['operation_id' => 'not-an-operation-id']);
        Assert::contains('operation_id', $msg);
        $msg = confirm_fail($env, $full, 'db_confirm_operation', [
            'operation_id' => $preview['operation_id'],
            'challenge' => 'short',
        ]);
        Assert::contains('challenge', $msg);

        $audit = $env->readLog('audit.log');
        Assert::contains('db.confirmation.created', $audit);
        Assert::contains('"reason":"cancelled_by_user"', $audit);
        Assert::notContains((string) $preview['challenge'], $audit);
    },

    'corrupt_or_malformed_confirmation_records_are_rejected_cleanly_and_removed' => static function (): void {
        $env = DbTestEnv::create();
        DbTestEnv::fixture($env);
        $full = DbTestEnv::TOKEN_FULL;

        // 1) Malformed JSON.
        $p1 = confirm_delete_preview($env, $full, 1);
        $file1 = confirm_file($env, (string) $p1['operation_id']);
        file_put_contents($file1, "{not valid json\n");
        $msg = confirm_fail($env, $full, 'db_confirm_operation', [
            'operation_id' => $p1['operation_id'],
            'challenge' => $p1['challenge'],
        ]);
        Assert::contains('invalid or has been corrupted', $msg);
        Assert::false(is_file($file1), 'malformed record removed');
        Assert::same(3, confirm_rows($env, $full, 'users'));

        // 2) Valid JSON but missing required record fields.
        $p2 = confirm_delete_preview($env, $full, 1);
        $file2 = confirm_file($env, (string) $p2['operation_id']);
        file_put_contents($file2, json_encode(['operation_id' => $p2['operation_id']]) . "\n");
        $msg = confirm_fail($env, $full, 'db_confirm_operation', [
            'operation_id' => $p2['operation_id'],
            'challenge' => $p2['challenge'],
        ]);
        Assert::contains('invalid or has been corrupted', $msg);
        Assert::false(is_file($file2));
        Assert::same(3, confirm_rows($env, $full, 'users'));

        // 3) Corrupt record encountered by cancel is rejected and removed too.
        $p3 = confirm_delete_preview($env, $full, 1);
        $file3 = confirm_file($env, (string) $p3['operation_id']);
        file_put_contents($file3, "[]\n");
        $msg = confirm_fail($env, $full, 'db_cancel_operation', ['operation_id' => $p3['operation_id']]);
        Assert::contains('invalid or has been corrupted', $msg);
        Assert::false(is_file($file3));
        Assert::contains('"reason":"corrupt_record"', $env->readLog('audit.log'));
    },
];
