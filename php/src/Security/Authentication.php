<?php

declare(strict_types=1);

namespace Assistant\Security;

use Assistant\Core\Config;
use Assistant\Core\Http\HttpRequest;
use Assistant\Exception\AuthenticationException;
use Assistant\Logging\AuditLogger;

/**
 * Bearer-token authentication against configured SHA-256 token hashes.
 * Plaintext tokens are never stored or logged.
 */
final class Authentication
{
    public function __construct(
        private readonly Config $config,
        private readonly AuditLogger $audit,
    ) {
    }

    /**
     * @return array{id: string, scopes: list<string>}
     */
    public function authenticate(HttpRequest $request): array
    {
        $header = $request->header('authorization');
        $ip = $request->remoteAddress;

        if ($header === null || trim($header) === '') {
            $this->audit->authFailure('missing_authorization', $ip);
            throw new AuthenticationException('Authentication required: send "Authorization: Bearer <token>".');
        }

        if (preg_match('/^Bearer[ \t]+([^\s]+)$/i', trim($header), $matches) !== 1) {
            $this->audit->authFailure('malformed_authorization', $ip);
            throw new AuthenticationException('Invalid Authorization header format; expected "Bearer <token>".');
        }

        $token = $matches[1];
        if (strlen($token) < 16 || strlen($token) > 512) {
            $this->audit->authFailure('invalid_token_length', $ip);
            throw new AuthenticationException('Invalid bearer token.');
        }

        $hash = hash('sha256', $token);
        $matched = null;
        // Iterate through all token definitions to keep timing independent of token position.
        foreach ($this->config->get('auth.tokens', []) as $entry) {
            if (is_array($entry) && isset($entry['token_sha256']) && hash_equals((string) $entry['token_sha256'], $hash)) {
                $matched = $entry;
            }
        }

        if ($matched === null) {
            $this->audit->authFailure('invalid_token', $ip);
            throw new AuthenticationException('Invalid bearer token.');
        }

        return [
            'id' => (string) $matched['id'],
            'scopes' => array_values($matched['scopes'] ?? []),
        ];
    }
}
