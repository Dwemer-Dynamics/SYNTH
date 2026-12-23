<?php

declare(strict_types=1);

namespace Synth\Drivers\Llm\Logging;

use Synth\Core\DbManager\Dao\MediaRequestLogDao;
use Synth\Drivers\Llm\ModelBusy;

/**
 * Logs each speech, transcription and vision request in core_media_request_log, after it ended.
 *
 * measure() runs the provider call and hands back exactly what it returned or threw. Everything about the log happens
 * afterwards and is caught here, so a voice line cannot fail because of it; after a storage error logging rests for
 * PAUSE_SECONDS. Text is redacted and bounded first (LlmRequestSanitizer). Audio, images, headers and URLs are never
 * passed in: a row holds text, sizes and the HTTP status. The switch and retention are the LLM request log's settings.
 */
final class MediaRequestRecorder
{
    private const MAX_TEXT = 16384;
    private const PAUSE_SECONDS = 60;

    private static ?bool $enabled = null;
    private static float $pausedUntil = 0.0;

    /** @var array{calls: int, http_status: ?int}|null what the transports reported during the current measure() */
    private static ?array $transport = null;

    /**
     * Runs $call and logs it. A cancelled line and a refused busy model never got an answer to log, so they leave no row.
     *
     * @template T
     * @param \Closure(): T $call
     * @param \Closure(mixed, ?\Throwable): array{driver: string, model?: ?string, connector_id?: ?int, input_text?: ?string,
     *     output_text?: ?string, details?: array<string, mixed>, error?: ?string, secrets?: list<string>} $describe
     *     called with the result (null when it threw) and the exception; "error" marks a call that failed without throwing
     * @return T
     */
    public static function measure(string $kind, \Closure $call, \Closure $describe): mixed
    {
        $outer = self::$transport;
        self::$transport = ['calls' => 0, 'http_status' => null];
        $started = hrtime(true);
        try {
            try {
                $result = $call();
            } catch (\Throwable $error) {
                if (!$error instanceof ModelBusy && stripos($error::class, 'cancel') === false) {
                    self::store($kind, $started, $describe, null, $error);
                }
                throw $error;
            }
            self::store($kind, $started, $describe, $result, null);

            return $result;
        } finally {
            self::$transport = $outer;
        }
    }

    /** Called by the provider transports after each call; 0 means no HTTP answer. Does nothing outside measure(). */
    public static function noteTransport(int $httpStatus): void
    {
        if (self::$transport !== null) {
            self::$transport = ['calls' => self::$transport['calls'] + 1, 'http_status' => $httpStatus > 0 ? $httpStatus : null];
        }
    }

    /** True when the current call reached for a provider, so its result did not come from the speech cache. */
    public static function calledProvider(): bool
    {
        return (self::$transport['calls'] ?? 0) > 0;
    }

    /**
     * The values under key-, token- or password-like names of a connector's settings, to be redacted by value.
     *
     * @param array<array-key, mixed> $settings
     * @return list<string>
     */
    public static function secretsIn(array $settings): array
    {
        $secrets = [];
        array_walk_recursive($settings, static function (mixed $value, int|string $name) use (&$secrets): void {
            if (is_string($value) && preg_match('/key|token|secret|password|authorization/i', (string) $name) === 1) {
                $secrets[] = trim($value);
            }
        });

        return $secrets;
    }

    /**
     * Applies the LLM request log's retention settings to this log.
     *
     * @return array{expired: int, capped: int}
     */
    public static function prune(): array
    {
        return MediaRequestLogDao::current()->prune(DatabaseLlmRequestRecorder::retentionDays(), DatabaseLlmRequestRecorder::maxRows());
    }

    private static function store(string $kind, int $started, \Closure $describe, mixed $result, ?\Throwable $error): void
    {
        try {
            $duration = intdiv(hrtime(true) - $started, 1_000_000);
            if (\Synth\Bootstrap::db() === null || microtime(true) < self::$pausedUntil) {
                return;
            }
            $dao = MediaRequestLogDao::current();
            // Asked before the setting is read: that read would reconnect, and a lost database would end the process.
            if (!$dao->isReady() || !(self::$enabled ??= DatabaseLlmRequestRecorder::isEnabled())) {
                return;
            }
            $entry = $describe($result, $error);
            $sanitizer = new LlmRequestSanitizer($entry['secrets'] ?? []);
            $failure = $entry['error'] ?? null;
            $details = ($entry['details'] ?? []) + ['http_status' => self::$transport['http_status'] ?? null];
            if ($error !== null) {
                $failure ??= trim($error->getMessage()) ?: 'The request failed.';
                $details['error_class'] = $error::class;
            }
            $details = array_filter($details, static fn (mixed $value): bool => $value !== null && $value !== '');
            $dao->add([
                'duration_ms' => $duration,
                'kind' => $kind,
                'status' => $failure === null ? 'completed' : 'failed',
                'correlation_id' => self::text($sanitizer, LlmCallLog::correlationId()),
                'connector_id' => ($entry['connector_id'] ?? 0) > 0 ? $entry['connector_id'] : null,
                'driver' => $entry['driver'],
                'model' => self::text($sanitizer, $entry['model'] ?? ''),
                'input_text' => self::text($sanitizer, $entry['input_text'] ?? null),
                'output_text' => self::text($sanitizer, $entry['output_text'] ?? null),
                'details' => array_map(static fn (mixed $value): mixed => is_string($value) ? self::text($sanitizer, $value) : $value, $details),
                'error_message' => $failure === null ? null : $sanitizer->message(self::withoutPayload($failure)),
            ]);
        } catch (\Throwable $problem) {
            self::$pausedUntil = microtime(true) + self::PAUSE_SECONDS;
            // Never the message of a storage error: a driver message can carry connection details or the SQL.
            error_log('[MEDIA REQUEST LOG] not stored: ' . $problem::class);
        }
    }

    /** Redacted and bounded text. PostgreSQL text cannot hold a NUL byte. */
    private static function text(LlmRequestSanitizer $sanitizer, ?string $text): ?string
    {
        return $text === null ? null : $sanitizer->cleanText(str_replace("\0", '', $text), self::MAX_TEXT)[0];
    }

    /** A provider's error text can quote a header or the uploaded data; neither is kept. */
    private static function withoutPayload(string $text): string
    {
        $text = (string) preg_replace('/[\x00-\x08\x0B-\x1F\x7F]+/', '', mb_scrub($text, 'UTF-8'));
        $text = (string) preg_replace(
            '/((?:authorization|(?:[a-z0-9]+[-_])*api[-_]?key|subscription-key)["\']?\s*[:=]\s*["\']?(?:(?:Basic|Bearer|Token|Key)\s+)?)[^\s"\',;}]+/i',
            '$1[redacted]',
            $text
        );

        return (string) preg_replace('~(?:data:[\w./+-]+;base64,)?[A-Za-z0-9+/_=-]{160,}~', '[data removed]', $text);
    }
}
