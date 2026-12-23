<?php

/**
 * Runs the PostgreSQL client programs (pg_dump, pg_restore, psql) and the schema bootstrap a backup or restore needs.
 *
 * Programs run with a fixed argument list (no shell), a minimal environment and a time limit. The database password
 * travels only in the child's environment, never on its command line.
 */
declare(strict_types=1);

namespace Synth\Managers\DatabaseBackups;

use RuntimeException;

final class PgTools
{
    private const PROGRAM_DIRECTORIES = ['/usr/bin', '/usr/local/bin'];

    public const TIMEOUT_SECONDS = 900;

    private const OUTPUT_MAX_BYTES = 8 * 1024 * 1024;

    /** The absolute path of a PostgreSQL client program, or null when it is not installed. */
    public static function find(string $name): ?string
    {
        foreach (self::PROGRAM_DIRECTORIES as $directory) {
            if (is_executable($directory . '/' . $name)) {
                return $directory . '/' . $name;
            }
        }

        return null;
    }

    /** The absolute path of a PostgreSQL client program. */
    public static function program(string $name): string
    {
        return self::find($name) ?? throw new RuntimeException("{$name} is not installed on this server.");
    }

    /**
     * The connection arguments of the install's own database. Only these settings are ever passed to a program.
     *
     * @param array{host: string, port: string, dbname: string, username: string} $settings
     * @return list<string>
     */
    public static function connection(array $settings): array
    {
        return ['--no-password', '--host=' . $settings['host'], '--port=' . $settings['port'],
            '--username=' . $settings['username'], '--dbname=' . $settings['dbname']];
    }

    /**
     * Runs one program and returns its standard output (at most 8 MiB) when $captureOutput is set.
     *
     * @param list<string> $command
     * @param array<string, string> $environment Added to the minimal environment (PGPASSWORD, PGOPTIONS).
     * @throws RuntimeException When it cannot start, times out or exits non-zero.
     */
    public static function execute(array $command, string $name, array $environment = [], bool $captureOutput = false): string
    {
        $environment = ['PATH' => implode(':', self::PROGRAM_DIRECTORIES) . ':/bin', 'LANG' => 'C', 'PGCONNECT_TIMEOUT' => '10']
            + $environment;
        // Temporary streams, never pipes, so a chatty program can never block on a full pipe.
        $errorStream = fopen('php://temp', 'w+');
        $outputStream = $captureOutput ? fopen('php://temp', 'w+') : null;
        if ($errorStream === false || $outputStream === false) {
            throw new RuntimeException("{$name} could not be started.");
        }
        $output = $outputStream ?? ['file', '/dev/null', 'w'];
        $process = @proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => $output, 2 => $errorStream], $pipes, null, $environment);
        if (!is_resource($process)) {
            throw new RuntimeException("{$name} could not be started.");
        }
        $deadline = microtime(true) + self::TIMEOUT_SECONDS;
        do {
            $status = proc_get_status($process);
            if (!$status['running']) {
                break;
            }
            usleep(100_000);
        } while (microtime(true) < $deadline);
        if ($status['running']) {
            proc_terminate($process);
            proc_close($process);
            throw new RuntimeException("{$name} took longer than " . self::TIMEOUT_SECONDS . ' seconds.');
        }
        proc_close($process);
        rewind($errorStream);
        $message = trim((string) stream_get_contents($errorStream, 2000));
        fclose($errorStream);
        $text = '';
        if ($outputStream !== null) {
            rewind($outputStream);
            $text = (string) stream_get_contents($outputStream, self::OUTPUT_MAX_BYTES);
            fclose($outputStream);
        }
        if ($status['exitcode'] !== 0) {
            // Messages name objects and settings, never the password, which travels in the environment.
            throw new RuntimeException("{$name} failed (exit {$status['exitcode']}): " . $message);
        }

        return $text;
    }

    /**
     * Writes a new private file and flushes it to disk; refuses to replace an existing one.
     */
    public static function writeFile(string $file, string $contents): void
    {
        $stream = @fopen($file, 'x');
        if ($stream === false) {
            throw new RuntimeException('A backup file could not be written.');
        }
        try {
            if (fwrite($stream, $contents) !== strlen($contents) || !fflush($stream) || !fsync($stream)) {
                throw new RuntimeException('A backup file could not be written.');
            }
        } finally {
            fclose($stream);
        }
        @chmod($file, 0640);
    }
}
