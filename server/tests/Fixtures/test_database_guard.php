<?php

/**
 * Keeps every test run off the live PostgreSQL server.
 *
 * The live cluster on local port 5432 serves chevo, Dialectic and SYNTH; tests run against a separate disposable
 * cluster (the shared one is port 5433). Both PHPUnit bootstraps call synthTestDatabaseGuard() before any test:
 * it resolves the test server once (SYNTH_DB_*, then libpq's PG*, then the defaults), refuses to start when that is
 * local port 5432 or a live database name, and exports the result plus SYNTH_TEST_ENVIRONMENT=1. Every child a test
 * spawns takes its environment from synthTestDatabaseEnvironment(), so it gets the same full SYNTH_DB_* settings
 * instead of falling back to 127.0.0.1:5432. lib/db_connection_settings.php and the sql class refuse the live server
 * themselves whenever SYNTH_TEST_ENVIRONMENT=1 is set.
 *
 * SYNTH_TEST_SHARE_LIVE_SERVER=1 turns the refusal off (a disposable machine whose only cluster is 5432).
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/lib/db_connection_settings.php';

if (!function_exists('synthTestDatabaseName')) {
    /**
     * A test database name for this run: $base itself, or $base_<suffix> when SYNTH_TEST_DB_SUFFIX is set, so runs
     * with different suffixes use their own databases on the same test cluster and need no shared lock. The suffix is
     * 1-24 characters of a-z, 0-9 and _; anything else stops the run.
     */
    function synthTestDatabaseName(string $base = 'testdb'): string
    {
        $suffix = getenv('SYNTH_TEST_DB_SUFFIX');
        $suffix = $suffix === false ? '' : trim($suffix);
        if ($suffix === '') {
            return $base;
        }
        if (preg_match('/^[a-z0-9_]{1,24}$/', $suffix) !== 1) {
            fwrite(STDERR, "
SYNTH tests refused to start: SYNTH_TEST_DB_SUFFIX must be 1-24 characters of a-z, 0-9 and _.

");
            exit(1);
        }
        return $base . '_' . $suffix;
    }
}

if (!function_exists('synthTestConnectionString')) {
    /** The libpq connection string for a test database of this run (port and host from PGPORT/PGHOST). */
    function synthTestConnectionString(string $base = 'testdb'): string
    {
        return 'host=localhost dbname=' . synthTestDatabaseName($base) . ' user=dwemer password=dwemer';
    }
}

if (!function_exists('synthTestDatabaseSettings')) {
    /** @return array{host: string, port: string, dbname: string, user: string, password: string} */
    function synthTestDatabaseSettings(): array
    {
        $first = static function (array $names, string $default): string {
            foreach ($names as $name) {
                $value = getenv($name);
                if ($value !== false && trim($value) !== '') {
                    return trim($value);
                }
            }
            return $default;
        };

        return [
            'host' => $first(['SYNTH_DB_HOST', 'PGHOST'], 'localhost'),
            'port' => $first(['SYNTH_DB_PORT', 'PGPORT'], '5432'),
            'dbname' => $first(['SYNTH_DB_NAME'], synthTestDatabaseName()),
            'user' => $first(['SYNTH_DB_USER', 'PGUSER'], 'dwemer'),
            'password' => $first(['SYNTH_DB_PASSWORD', 'PGPASSWORD'], 'dwemer'),
        ];
    }
}

if (!function_exists('synthTestDatabaseEnvironment')) {
    /**
     * The environment for a server, worker or CLI child of a test: the current one plus the full test SYNTH_DB_* and
     * libpq settings and the test marker, then $overrides. CHIM_SHARED_DB_* is dropped so a child never reaches the
     * shared dwemer store of the live install.
     *
     * @param array<string, string> $overrides
     * @return array<string, string>
     */
    function synthTestDatabaseEnvironment(array $overrides = []): array
    {
        $settings = synthTestDatabaseSettings();
        $environment = getenv();
        foreach (array_keys($environment) as $name) {
            if (str_starts_with($name, 'CHIM_SHARED_DB_')) {
                unset($environment[$name]);
            }
        }
        return array_merge($environment, [
            'SYNTH_DB_HOST' => $settings['host'],
            'SYNTH_DB_PORT' => $settings['port'],
            'SYNTH_DB_NAME' => $settings['dbname'],
            'SYNTH_DB_USER' => $settings['user'],
            'SYNTH_DB_PASSWORD' => $settings['password'],
            'PGHOST' => $settings['host'],
            'PGPORT' => $settings['port'],
            'SYNTH_TEST_ENVIRONMENT' => '1',
        ], $overrides);
    }
}

if (!function_exists('synthTestDatabaseGuard')) {
    /** Refuses the run (exit 1) when it would reach the live server; otherwise exports the resolved test settings. */
    function synthTestDatabaseGuard(): void
    {
        $settings = synthTestDatabaseSettings();
        $reasons = [];
        $reason = synthDbLiveServerReason($settings);
        if ($reason !== null) {
            $reasons[] = $reason;
        }
        // The shared key store is optional; when it is configured it must not be the live dwemer database either.
        $shared = getenv('CHIM_SHARED_DB_PORT');
        if ($shared !== false && trim($shared) !== '') {
            $sharedReason = synthDbLiveServerReason(['host' => strval(getenv('CHIM_SHARED_DB_HOST')), 'port' => trim($shared),
                'dbname' => strval(getenv('CHIM_SHARED_DB_NAME'))]);
            if ($sharedReason !== null) {
                $reasons[] = 'CHIM_SHARED_DB_*: ' . $sharedReason;
            }
        }

        if ($reasons !== [] && getenv('SYNTH_TEST_SHARE_LIVE_SERVER') !== '1') {
            fwrite(STDERR, "\nSYNTH tests refused to start: " . implode('; ', $reasons) . ".\n"
                . "Resolved test database: {$settings['host']}:{$settings['port']}/{$settings['dbname']} "
                . "(from SYNTH_DB_HOST/PORT/NAME, then PGHOST/PGPORT, then localhost:5432/testdb).\n"
                . "Run against the disposable test cluster instead, for example:\n"
                . "  PGHOST=localhost PGPORT=5433 ./vendor/bin/phpunit\n"
                . "Only on a disposable machine whose sole cluster is 5432, set SYNTH_TEST_SHARE_LIVE_SERVER=1.\n"
                . "See \"Tests\" in README.md.\n\n");
            exit(1);
        }

        foreach ([
            'SYNTH_DB_HOST' => $settings['host'],
            'SYNTH_DB_PORT' => $settings['port'],
            'SYNTH_DB_NAME' => $settings['dbname'],
            'SYNTH_DB_USER' => $settings['user'],
            'SYNTH_DB_PASSWORD' => $settings['password'],
            'PGPORT' => $settings['port'],
            'SYNTH_TEST_ENVIRONMENT' => '1',
        ] as $name => $value) {
            putenv("{$name}={$value}");
            $_ENV[$name] = $value;
        }
    }
}
