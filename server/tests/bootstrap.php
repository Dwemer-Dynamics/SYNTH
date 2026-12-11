<?php

/**
 * Prepares the test run: loads the Composer autoloader (production and Synth\Tests classes) and the server's
 * autoload entry, the way production entries load it, so test files need no require_once for PSR-4 classes.
 */
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';
require_once dirname(__DIR__) . '/lib/autoload.php';

// Refuse the live PostgreSQL server before any test runs; children get the same settings (see the file).
require_once __DIR__ . '/Fixtures/test_database_guard.php';
synthTestDatabaseGuard();
