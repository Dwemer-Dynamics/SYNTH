<?php

require_once __DIR__.'/autoload.php';

if (!function_exists('synthDbSetting')) {
    function synthDbSetting(string $key, string $default): string
    {
        $envValue = getenv($key);
        if ($envValue !== false && trim(strval($envValue)) !== '') {
            return trim(strval($envValue));
        }

        if (\Synth\Bootstrap::has($key) && trim(strval(\Synth\Bootstrap::config($key))) !== '') {
            return trim(strval(\Synth\Bootstrap::config($key)));
        }

        return $default;
    }
}

if (!function_exists('synthPgConnectionValue')) {
    function synthPgConnectionValue(string $value): string
    {
        if (preg_match('/^[A-Za-z0-9_.:-]+$/', $value) === 1) {
            return $value;
        }

        return "'" . str_replace(["\\", "'"], ["\\\\", "\\'"], $value) . "'";
    }
}

// Test runs only. The PHPUnit bootstraps set SYNTH_TEST_ENVIRONMENT=1 and pass it to every server, worker and CLI
// child they spawn; production never sets it, so nothing below changes a production connection. The live cluster
// (chevo, Dialectic and SYNTH share it) listens on local port 5432; the test cluster is a separate one (5433).
if (!function_exists('synthDbLiveServerReason')) {
    /** Why these settings would reach the live server or a live database, or null. An empty port is libpq's (PGPORT, then 5432). */
    function synthDbLiveServerReason(array $settings): ?string
    {
        $host = strtolower(trim(strval($settings['host'] ?? '')));
        $port = trim(strval($settings['port'] ?? ''));
        if ($port === '') {
            $libpqPort = getenv('PGPORT');
            $port = ($libpqPort !== false && trim(strval($libpqPort)) !== '') ? trim(strval($libpqPort)) : '5432';
        }
        $local = $host === '' || str_starts_with($host, '/') || in_array($host, ['localhost', '127.0.0.1', '::1', '[::1]'], true);
        if ($local && $port === '5432') {
            return "host {$host}, port 5432 is the live PostgreSQL server";
        }
        $database = strtolower(trim(strval($settings['dbname'] ?? '')));
        if (in_array($database, ['dwemer', 'synth'], true)) {
            return "database {$database} is a live database name";
        }
        return null;
    }
}

if (!function_exists('synthDbUnderTest')) {
    /** True inside a test run that has not opted into the live server (SYNTH_TEST_SHARE_LIVE_SERVER=1). */
    function synthDbUnderTest(): bool
    {
        return getenv('SYNTH_TEST_ENVIRONMENT') === '1' && getenv('SYNTH_TEST_SHARE_LIVE_SERVER') !== '1';
    }
}

if (!function_exists('synthDbRefuseLiveServerUnderTest')) {
    /** Inside a test run, throws instead of letting a connection reach the live server. No effect outside tests. */
    function synthDbRefuseLiveServerUnderTest(array $settings): void
    {
        if (!synthDbUnderTest()) {
            return;
        }
        $reason = synthDbLiveServerReason($settings);
        if ($reason !== null) {
            throw new \RuntimeException("SYNTH test run refused a database connection: {$reason}. Point SYNTH_DB_* at the "
                . "test cluster (port 5433, database testdb); see Tests in README.md.");
        }
    }
}

if (!function_exists('synthDbConnectionSettings')) {
    function synthDbConnectionSettings(string $defaultDatabase = 'synth'): array
    {
        // A test run never falls back to 5432: that default is the live server.
        if (synthDbUnderTest() && synthDbSetting('SYNTH_DB_PORT', '') === '') {
            throw new \RuntimeException('SYNTH test run: SYNTH_DB_PORT is not set and the 5432 fallback is the live '
                . 'PostgreSQL server. Pass the full SYNTH_DB_* settings to this process; see Tests in README.md.');
        }
        $settings = [
            'host' => synthDbSetting('SYNTH_DB_HOST', '127.0.0.1'),
            'port' => synthDbSetting('SYNTH_DB_PORT', '5432'),
            'dbname' => synthDbSetting('SYNTH_DB_NAME', $defaultDatabase),
            // Management pages qualify tables explicitly; match the application
            // schema used by runtime connections and migrations.
            'schema' => 'synth',
            'username' => synthDbSetting('SYNTH_DB_USER', 'dwemer'),
            'password' => synthDbSetting('SYNTH_DB_PASSWORD', 'dwemer'),
        ];
        synthDbRefuseLiveServerUnderTest($settings);
        return $settings;
    }
}

if (!function_exists('synthPgConnectionString')) {
    function synthPgConnectionString(array $settings): string
    {
        return implode(' ', [
            'host=' . synthPgConnectionValue(strval($settings['host'] ?? '127.0.0.1')),
            'port=' . synthPgConnectionValue(strval($settings['port'] ?? '5432')),
            'dbname=' . synthPgConnectionValue(strval($settings['dbname'] ?? 'synth')),
            'user=' . synthPgConnectionValue(strval($settings['username'] ?? 'dwemer')),
            'password=' . synthPgConnectionValue(strval($settings['password'] ?? 'dwemer')),
        ]);
    }
}

?>
