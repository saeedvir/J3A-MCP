<?php

declare(strict_types=1);

namespace Assistant\Server;

/**
 * Identify the web server from server variables only. Client-supplied HTTP
 * headers are never trusted for this; a reverse proxy or shared-hosting setup
 * that hides the real server is reported as unidentified rather than guessed.
 */
final class WebServerDetector
{
    /**
     * @return array<string, mixed>
     */
    public function detect(): array
    {
        $software = $_SERVER['SERVER_SOFTWARE'] ?? '';
        $gateway = $_SERVER['GATEWAY_INTERFACE'] ?? '';
        $protocol = $_SERVER['SERVER_PROTOCOL'] ?? '';
        $sapi = php_sapi_name();

        $identification = $this->identify((string) $software, $sapi);
        $executionMode = $this->executionMode($sapi, (string) $gateway);

        return [
            'identification' => $identification,
            'software_reported' => $software !== '' ? $software : null,
            'gateway_interface' => $gateway !== '' ? $gateway : null,
            'server_protocol' => $protocol !== '' ? $protocol : null,
            'sapi' => $sapi,
            'execution_mode' => $executionMode,
            'confidence' => $identification === 'unknown' ? 'none' : 'high',
            'note' => $identification === 'unknown'
                ? 'Web server could not be reliably identified (CLI SAPI or a proxy that hides server variables).'
                : null,
        ];
    }

    private function identify(string $software, string $sapi): string
    {
        $s = strtolower($software);
        if ($sapi === 'cli' || $sapi === 'cli-server') {
            return $sapi === 'cli-server' ? 'php-builtin' : 'unknown';
        }
        if (str_contains($s, 'litespeed')) {
            return str_contains($s, 'open') ? 'openlitespeed' : 'litespeed';
        }
        if (str_contains($s, 'nginx')) {
            return 'nginx';
        }
        if (str_contains($s, 'apache') || str_contains($s, 'httpd')) {
            return 'apache';
        }
        if (str_contains($s, 'iis') || str_contains($s, 'microsoft') || str_contains($s, 'world wide web publishing')) {
            return 'iis';
        }
        if ($s === '') {
            return 'unknown';
        }
        // A non-empty but unrecognized SERVER_SOFTWARE is still "some" server we
        // cannot name — report unknown rather than guess a product.
        return 'unknown';
    }

    private function executionMode(string $sapi, string $gateway): string
    {
        return match (true) {
            $sapi === 'fpm-fcgi', $sapi === 'litespeed' => 'fpm',
            $sapi === 'cgi-fcgi' => 'cgi-fcgi',
            $sapi === 'cgi' => 'cgi',
            $sapi === 'apache2handler' => 'apache2handler',
            $sapi === 'apache2filter' => 'apache2filter',
            $sapi === 'cli' => 'cli',
            $sapi === 'cli-server' => 'cli-server',
            $gateway !== '' => 'unknown',
            default => 'unknown',
        };
    }
}
