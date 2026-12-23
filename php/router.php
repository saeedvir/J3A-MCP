<?php

declare(strict_types=1);

/**
 * Router script for PHP's built-in development server:
 *   php -S 0.0.0.0:8080 router.php
 * Production hosts should point the document root at /public instead.
 */

putenv('ASSISTANT_BASE_PATH=/');

require __DIR__ . '/public/index.php';
