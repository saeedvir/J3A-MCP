<?php

declare(strict_types=1);

namespace Assistant\Server;

/**
 * Best-effort operating-system identification from PHP runtime constants.
 * Values are reported as "detected" only when the source is authoritative;
 * otherwise the provider must say it is unknown rather than guess.
 */
final class OperatingSystemDetector
{
    /**
     * @return array<string, mixed>
     */
    public function detect(): array
    {
        $family = defined('PHP_OS_FAMILY') ? PHP_OS_FAMILY : 'unknown';
        $name = defined('PHP_OS') ? PHP_OS : '';
        $arch = defined('PHP_ARCH') ? PHP_ARCH : 'unknown';

        $normalized = strtolower((string) $name);
        $familyLower = strtolower((string) $family);
        if ($familyLower === '' || $familyLower === 'unknown') {
            if (str_contains($normalized, 'linux')) {
                $family = 'Linux';
            } elseif (str_contains($normalized, 'darwin')) {
                $family = 'Darwin';
            } elseif (str_contains($normalized, 'win')) {
                $family = 'Windows';
            } else {
                $family = 'unknown';
            }
        }

        $release = function_exists('php_uname') ? (string) php_uname('r') : '';

        return [
            'os_family' => $family,
            'os_name' => $name !== '' ? $name : 'unknown',
            'kernel_release' => $release !== '' ? $release : null,
            'machine_architecture' => $arch !== 'unknown' ? $arch : null,
            'detected' => $family !== 'unknown',
            'note' => $family === 'unknown'
                ? 'Operating system could not be reliably identified from the PHP runtime.'
                : null,
        ];
    }
}
