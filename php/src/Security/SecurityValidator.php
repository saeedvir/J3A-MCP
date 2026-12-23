<?php

declare(strict_types=1);

namespace Assistant\Security;

use Assistant\Core\Config;
use Assistant\Core\Http\HttpRequest;
use Assistant\Exception\HttpException;
use Assistant\Logging\AuditLogger;
use Assistant\Logging\Logger;

/**
 * Request-level security checks: HTTPS enforcement, Host allow-listing and Origin validation
 * (DNS-rebinding protection for Streamable HTTP).
 */
final class SecurityValidator
{
    public function __construct(
        private readonly Config $config,
        private readonly AuditLogger $audit,
        private readonly Logger $logger,
    ) {
    }

    public function validate(HttpRequest $request): void
    {
        $this->validateHost($request);
        $this->validateOrigin($request);
        $this->validateHttps($request);
    }

    /**
     * Apply only the Host allow-list and HTTPS requirements (used by the
     * /config-mcp administration UI, which is protected by its own login and
     * CSRF tokens instead of MCP Origin rules).
     */
    public function validateHostAndHttps(HttpRequest $request): void
    {
        $this->validateHost($request);
        $this->validateHttps($request);
    }

    public function isSecure(HttpRequest $request): bool
    {
        if ($request->secure) {
            return true;
        }
        if ($this->config->get('security.trust_proxy_headers') === true) {
            $proto = $request->header('x-forwarded-proto');
            if ($proto !== null) {
                $first = strtolower(trim(explode(',', $proto)[0]));
                return $first === 'https';
            }
        }
        return false;
    }

    public function clientIp(HttpRequest $request): string
    {
        if ($this->config->get('security.trust_proxy_headers') === true) {
            $forwarded = $request->header('x-forwarded-for');
            if ($forwarded !== null) {
                $first = trim(explode(',', $forwarded)[0]);
                if ($first !== '' && preg_match('/^[0-9a-fA-F:.]{3,45}$/', $first) === 1) {
                    return $first;
                }
            }
        }
        return $request->remoteAddress;
    }

    /**
     * @return array{user_agent: string, ip: string}
     */
    public function clientSummary(HttpRequest $request): array
    {
        $ua = trim((string) ($request->header('user-agent') ?? ''));
        return [
            'user_agent' => strlen($ua) > 200 ? substr($ua, 0, 200) . '…' : $ua,
            'ip' => $this->clientIp($request),
        ];
    }

    private function validateHost(HttpRequest $request): void
    {
        $allowed = $this->config->get('security.allowed_hosts', []);
        if ($allowed === []) {
            return;
        }
        $host = strtolower(trim((string) ($request->header('host') ?? '')));
        if ($host === '') {
            $this->audit->securityViolation('host.missing');
            throw new HttpException(400, 'Host header is required.');
        }
        foreach ($allowed as $candidate) {
            if (strtolower(trim($candidate)) === $host) {
                return;
            }
        }
        $this->audit->securityViolation('host.rejected', ['host' => substr($host, 0, 120)]);
        throw new HttpException(403, 'Host is not allowed.');
    }

    private function validateOrigin(HttpRequest $request): void
    {
        $origin = $request->header('origin');
        if ($origin === null || trim($origin) === '') {
            return;
        }
        $origin = strtolower(rtrim(trim($origin), '/'));
        $allowed = array_map(static fn (string $o): string => strtolower(rtrim(trim($o), '/')), $this->config->get('mcp.allowed_origins', []));
        if (!in_array($origin, $allowed, true)) {
            $this->audit->securityViolation('origin.rejected', ['origin' => substr($origin, 0, 200)]);
            throw new HttpException(403, 'Origin is not allowed.');
        }
    }

    private function validateHttps(HttpRequest $request): void
    {
        if ($this->config->get('security.require_https') !== true) {
            return;
        }
        if ($this->isSecure($request)) {
            return;
        }
        $this->audit->securityViolation('https.required', ['ip' => $this->clientIp($request)]);
        throw new HttpException(403, 'HTTPS is required for this MCP endpoint.');
    }
}
