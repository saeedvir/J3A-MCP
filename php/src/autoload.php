<?php

declare(strict_types=1);

/**
 * Lightweight PSR-4 style autoloader for the Assistant namespace.
 * No Composer or third-party runtime dependency is required.
 */

spl_autoload_register(static function (string $class): void {
    $prefix = 'Assistant\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }

    $relative = substr($class, strlen($prefix));
    $path = __DIR__ . '/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($path)) {
        require_once $path;
    }
});

// Small exception hierarchy lives in one file to keep the tree compact.
require_once __DIR__ . '/Exception/Exceptions.php';
