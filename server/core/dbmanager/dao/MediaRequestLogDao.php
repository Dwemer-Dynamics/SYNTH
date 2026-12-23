<?php

// Writes and prunes core_media_request_log, the log of speech, transcription and vision requests. Its rows are read
// through the edit API (EntityCatalog, media-request-log). A write runs between a voice line and the game, so it never
// reconnects, never waits long for a lock or the disk, and never spoils a transaction the caller has open.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use RuntimeException;

/** Adds finished media requests and applies their retention. */
final class MediaRequestLogDao
{
    use UsesEntityManager;

    private const LIMITS = "SET LOCAL lock_timeout = '200ms'; SET LOCAL statement_timeout = '500ms'";
    private const PRUNE_BATCH = 1000;
    private const PRUNE_BATCHES = 100;

    /** True when a row can be written now: the session is connected and not busy or in a failed transaction. */
    public function isReady(): bool
    {
        $link = $this->link();

        return $link !== null && in_array(pg_transaction_status($link), [PGSQL_TRANSACTION_IDLE, PGSQL_TRANSACTION_INTRANS], true);
    }

    /**
     * Stores one finished request. Inside the caller's transaction it is written under a savepoint and commits with it.
     *
     * @param array{duration_ms: int, kind: string, status: string, correlation_id: ?string, connector_id: ?int, driver: string,
     *     model: string, input_text: ?string, output_text: ?string, details: array<string, mixed>, error_message: ?string} $row
     *     already redacted and size-bounded by the recorder
     * @throws RuntimeException When the row was not stored; the caller's transaction is as it was.
     */
    public function add(array $row): void
    {
        $link = $this->link() ?? throw new RuntimeException('The database session is not connected.');
        $values = [
            $row['duration_ms'], $row['kind'], $row['status'], $row['correlation_id'], $row['connector_id'], $row['driver'],
            $row['model'], $row['input_text'], $row['output_text'],
            json_encode((object) $row['details'], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE), $row['error_message'],
        ];
        if (pg_transaction_status($link) === PGSQL_TRANSACTION_IDLE) {
            // The row is diagnostic: losing the last ones in a crash is cheaper than a disk flush per voice line.
            $open = 'BEGIN; SET LOCAL synchronous_commit = off; ' . self::LIMITS;
            $close = 'COMMIT';
            $undo = 'ROLLBACK';
        } else {
            // SET LOCAL outlives a released savepoint, so the caller's own limits are put back before the release.
            $limits = @pg_query($link, "SELECT current_setting('lock_timeout'), current_setting('statement_timeout')");
            $limits = $limits === false ? false : pg_fetch_row($limits);
            if ($limits === false) {
                throw new RuntimeException('The session limits could not be read.');
            }
            $open = 'SAVEPOINT media_request_log; ' . self::LIMITS;
            $close = 'SET LOCAL lock_timeout = ' . pg_escape_literal($link, (string) $limits[0])
                . '; SET LOCAL statement_timeout = ' . pg_escape_literal($link, (string) $limits[1])
                . '; RELEASE SAVEPOINT media_request_log';
            $undo = 'ROLLBACK TO SAVEPOINT media_request_log; RELEASE SAVEPOINT media_request_log';
        }
        $stored = @pg_query($link, $open) !== false
            && @pg_query_params(
                $link,
                'INSERT INTO public.core_media_request_log
                     (duration_ms, kind, status, correlation_id, connector_id, driver, model, input_text, output_text, details, error_message)
                 VALUES ($1, $2, $3, $4, $5, $6, $7, $8, $9, $10::jsonb, $11)',
                $values
            ) !== false
            && @pg_query($link, $close) !== false;
        if (!$stored) {
            @pg_query($link, $undo);
            throw new RuntimeException('The media request was not stored.');
        }
    }

    /**
     * Retention: deletes rows older than the given number of days, then the oldest rows beyond the cap, in short batches.
     *
     * @return array{expired: int, capped: int}
     */
    public function prune(int $retentionDays, int $maxRows): array
    {
        return [
            'expired' => $this->deleteBatches('created_at < now() - make_interval(days => :bound)', max(1, $retentionDays)),
            'capped' => $this->deleteBatches(
                'id <= (SELECT id FROM public.core_media_request_log ORDER BY id DESC OFFSET :bound LIMIT 1)',
                max(100, $maxRows)
            ),
        ];
    }

    private function deleteBatches(string $condition, int $bound): int
    {
        $deleted = 0;
        for ($batch = 0; $batch < self::PRUNE_BATCHES; $batch++) {
            $count = (int) $this->connection()->executeStatement(
                "DELETE FROM public.core_media_request_log WHERE id IN (
                     SELECT id FROM public.core_media_request_log WHERE {$condition} ORDER BY id LIMIT :batch)",
                ['bound' => $bound, 'batch' => self::PRUNE_BATCH]
            );
            $deleted += $count;
            if ($count < self::PRUNE_BATCH) {
                break;
            }
        }

        return $deleted;
    }

    /** The shared session's live connection. The session's own query methods reconnect, and end the process when they cannot. */
    private function link(): ?\PgSql\Connection
    {
        $driver = $this->connection()->getDriver();
        $session = $driver instanceof \Synth\Core\Doctrine\SharedSessionDriver ? $driver->session() : null;

        return $session !== null && method_exists($session, 'openConnection') ? $session->openConnection() : null;
    }
}
