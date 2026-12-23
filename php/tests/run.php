<?php

declare(strict_types=1);

/**
 * Dependency-free test runner.
 *
 * Usage:
 *   php tests/run.php                 Run every suite in tests/suites/*_test.php
 *   php tests/run.php suite           Run suites whose file name contains "suite"
 *   php tests/run.php suite::name     Run tests whose "suite::name" contains the filter
 *
 * Environment:
 *   TEST_KEEP=1   Keep tests/.tmp artifacts after the run (useful for debugging)
 */

require dirname(__DIR__) . '/src/autoload.php';
require __DIR__ . '/bootstrap.php';

if (function_exists('ini_set')) {
    ini_set('display_errors', '1');
    error_reporting(E_ALL);
}

$filter = $argv[1] ?? null;
$suiteFiles = glob(__DIR__ . '/suites/*_test.php') ?: [];
sort($suiteFiles);

if ($suiteFiles === []) {
    fwrite(STDERR, "No test suites found in tests/suites.\n");
    exit(1);
}

$totalPassed = 0;
$totalFailed = 0;
$failures = [];

foreach ($suiteFiles as $file) {
    $suite = basename($file, '_test.php');
    $tests = require $file;
    if (!is_array($tests)) {
        fwrite(STDERR, "Suite {$suite} did not return an array of tests.\n");
        $totalFailed++;
        continue;
    }

    $selected = [];
    foreach ($tests as $name => $fn) {
        if (!is_callable($fn)) {
            $failures[] = "{$suite}::{$name}\n    Test is not callable.";
            $totalFailed++;
            continue;
        }
        $full = $suite . '::' . $name;
        if ($filter !== null && stripos($full, $filter) === false) {
            continue;
        }
        $selected[$name] = $fn;
    }
    if ($selected === []) {
        continue;
    }

    $suitePassed = 0;
    $suiteFailed = 0;
    echo "== {$suite} ==\n";
    foreach ($selected as $name => $fn) {
        $started = hrtime(true);
        try {
            $fn();
            $suitePassed++;
            $totalPassed++;
            $ms = (int) round((hrtime(true) - $started) / 1_000_000);
            echo sprintf("  ok   %s (%d ms)\n", $name, $ms);
        } catch (Throwable $e) {
            $suiteFailed++;
            $totalFailed++;
            if ($e instanceof TestFailure) {
                $detail = $e->getMessage();
            } else {
                $detail = $e::class . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine();
                $frame = $e->getTrace()[0] ?? null;
                if (is_array($frame) && isset($frame['file'], $frame['line'])) {
                    $detail .= ' (called from ' . basename((string) $frame['file']) . ':' . $frame['line'] . ')';
                }
            }
            $failures[] = "{$suite}::{$name}\n    " . str_replace("\n", "\n    ", $detail);
            echo "  FAIL {$name}\n       " . str_replace("\n", "\n       ", $detail) . "\n";
        }
    }
    echo sprintf("  -> %d passed, %d failed\n\n", $suitePassed, $suiteFailed);
}

if ($failures !== []) {
    echo "Failures:\n";
    foreach ($failures as $i => $failure) {
        echo ($i + 1) . '. ' . $failure . "\n";
    }
    echo "\n";
}

echo sprintf("TOTAL: %d passed, %d failed\n", $totalPassed, $totalFailed);

$tmp = __DIR__ . '/.tmp';
if (getenv('TEST_KEEP') !== '1' && is_dir($tmp)) {
    // Remove the whole per-run temp tree; tests never rely on artifacts after the run.
    TestEnvironment::removeTree($tmp);
}

exit($totalFailed === 0 ? ($totalPassed === 0 ? 2 : 0) : 1);
