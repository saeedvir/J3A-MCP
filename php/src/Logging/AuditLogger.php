<?php

declare(strict_types=1);

namespace Assistant\Logging;

/**
 * Audit trail for authentication, tool execution, mutations and security violations.
 * File contents and credentials are never written here.
 */
final class AuditLogger
{
    private const SENSITIVE_KEYS = [
        'content', 'new_content', 'old_text', 'new_text', 'replacement', 'search', 'replace', 'data', 'text',
        'token', 'password', 'secret', 'authorization', 'source', 'body', 'patch',
        'params', 'values', 'where', 'filters', 'sql', 'statement', 'challenge',
    ];

    public function __construct(private readonly Logger $logger)
    {
    }

    public function record(string $event, array $context = [], string $level = 'info'): void
    {
        $this->logger->channel('audit.log', $level, $event, $context);
    }

    public function authSuccess(string $tokenId, array $client = [], string $ip = ''): void
    {
        $this->record('auth.success', ['token_id' => $tokenId, 'client' => $client, 'ip' => $ip], 'info');
    }

    public function authFailure(string $reason, string $ip = '', array $client = []): void
    {
        $this->record('auth.failure', ['reason' => $reason, 'ip' => $ip, 'client' => $client], 'warning');
    }

    public function securityViolation(string $type, array $details = []): void
    {
        $this->record('security.violation', ['type' => $type] + $details, 'warning');
    }

    /**
     * @param array<string, mixed> $context Transport/client identifiers.
     * @param array<string, mixed> $arguments Raw tool arguments; summarized, never logged in full.
     */
    public function toolCall(
        string $tool,
        array $arguments,
        array $context,
        bool $ok,
        int $durationMs,
        ?string $error = null,
    ): void {
        $record = [
            'tool' => $tool,
            'arguments' => $this->summarizeArguments($arguments),
            'ok' => $ok,
            'duration_ms' => $durationMs,
            'token_id' => $context['token_id'] ?? null,
            'client' => $context['client'] ?? null,
            'request_id' => $context['request_id'] ?? null,
            'session_id' => $context['session_id'] ?? null,
        ];
        if ($error !== null) {
            $record['error'] = strlen($error) > 300 ? substr($error, 0, 300) . '…' : $error;
        }
        $this->record('tool.call', $record, $ok ? 'info' : 'warning');
    }

    public function mutation(string $action, string $path, array $context = [], array $extra = []): void
    {
        $this->record('file.mutation', [
            'action' => $action,
            'path' => $path,
            'token_id' => $context['token_id'] ?? null,
            'client' => $context['client'] ?? null,
            'request_id' => $context['request_id'] ?? null,
        ] + $extra, 'info');
    }

    /**
     * Produce a compact, content-free summary of tool arguments for the audit log.
     */
    private function summarizeArguments(array $arguments, int $depth = 0): array
    {
        $out = [];
        $count = 0;
        foreach ($arguments as $key => $value) {
            if (++$count > 12) {
                $out['…'] = 'truncated';
                break;
            }
            $keyString = (string) $key;
            if (in_array(strtolower($keyString), self::SENSITIVE_KEYS, true)) {
                $out[$keyString] = '[redacted ' . (is_string($value) ? strlen($value) . ' bytes' : gettype($value)) . ']';
                continue;
            }
            if (is_string($value)) {
                $out[$keyString] = strlen($value) > 160 ? substr($value, 0, 160) . '…' : $value;
            } elseif (is_int($value) || is_float($value) || is_bool($value) || $value === null) {
                $out[$keyString] = $value;
            } elseif (is_array($value)) {
                $out[$keyString] = $depth >= 2
                    ? '[array(' . count($value) . ')]'
                    : $this->summarizeArguments($value, $depth + 1);
            } else {
                $out[$keyString] = '[' . gettype($value) . ']';
            }
        }
        return $out;
    }
}
