<?php

declare(strict_types=1);

namespace Synth\Managers\SpeechManager;

use Synth\Bootstrap;
use Synth\Drivers\Tts\SpeechStorage;
use Synth\Drivers\Tts\TtsProviderRegistry;
use Synth\Managers\DialogueManager\TurnState;

// A streamed line goes out in dialogue order. Portable HTTP TTS drivers run non-blockingly in-process
// via PendingSpeech (overlapping synthesis with SSE reads and next-line generation), falling back to
// durable worker dispatch when a driver is unsupported, mocked, or busy.
final class StreamedSpeech
{
    private const MAX_IN_FLIGHT = 2;

    private static int $turnDepth = 0;
    private static bool $flushing = false;
    /**
     * Ordered FIFO queue of streamed lines awaiting async TTS completion.
     *
     * @var list<array{
     *   line: ?array<string, mixed>,
     *   utterance_id: string,
     *   cache_key: string,
     *   pending: ?PendingSpeech,
     *   shared_with_key: ?string,
     *   awaiting_start: bool
     * }>
     */
    private static array $slots = [];

    /** Opens an async streaming TTS turn scope (called around the LLM SSE stream). */
    public static function beginTurn(): void
    {
        self::$turnDepth++;
    }

    /** Closes the async streaming TTS turn scope and cancels any stranded handles. */
    public static function endTurn(): void
    {
        if (self::$turnDepth > 0) {
            self::$turnDepth--;
        }
        if (self::$turnDepth === 0) {
            self::cancelAll();
        }
    }

    public static function isTurnActive(): bool
    {
        return self::$turnDepth > 0;
    }

    public static function hasPendingSlots(): bool
    {
        return self::$slots !== [];
    }

    /**
     * True when the current request's configured TTS driver can run non-blockingly in-process
     * without bypassing custom text hooks, fallback closures, or mocked SYNTH_TTS_DRIVERS.
     */
    public static function canStreamCurrentConfig(): bool
    {
        if (!self::isTurnActive()) {
            return false;
        }
        $driver = PendingSpeech::normalizeDriver(strval(Bootstrap::config('TTSFUNCTION') ?? ''));
        if (!PendingSpeech::supportsDriver($driver)) {
            return false;
        }
        $hooks = Bootstrap::config('HOOKS');
        if (is_array($hooks)) {
            if (!empty($hooks['XTTS_TEXTMODIFIER'])) {
                return false;
            }
            if ($driver === 'omnivoice' && !empty($hooks['OMNIVOICE_TEXTMODIFIER'])) {
                return false;
            }
        }
        if (Bootstrap::has('TTS_FALLBACK_FNCT') && Bootstrap::config('TTS_FALLBACK_FNCT') !== null) {
            return false;
        }
        require_once dirname(__DIR__, 2) . '/drivers/tts/TtsProviderRegistry.php';

        return TtsProviderRegistry::isNativeCallable($driver);
    }

    /**
     * Holds a streamed dialogue line until its in-process PendingSpeech finishes, so the line
     * emits with speech.status="ready" + media in strict dialogue order.
     */
    public static function holdLine(array $line): bool
    {
        if (!self::isTurnActive() || self::$flushing) {
            return false;
        }

        // Flush any earlier line that was held but never paired with startAsync().
        self::releaseUnpairedSlots();

        $utteranceId = trim(strval($line['utterance_id'] ?? $line['metadata']['utterance_id'] ?? ''));
        $cacheKey = SpeechStorage::statusKey(strval($line['tts_cache_key'] ?? ''));
        if ($cacheKey === '') {
            return false;
        }

        self::$slots[] = [
            'line' => $line,
            'utterance_id' => $utteranceId,
            'cache_key' => $cacheKey,
            'pending' => null,
            'shared_with_key' => null,
            'awaiting_start' => true,
        ];

        return true;
    }

    /**
     * Starts non-blocking in-process synthesis for a streamed line, supporting line-ahead overlap
     * (up to MAX_IN_FLIGHT concurrent transfers). Returns false when the caller should fall back
     * to StreamedSpeech::dispatch() or legacy worker spawning.
     */
    public static function startAsync(array $entry, ?string $root = null): bool
    {
        if (!self::isTurnActive()) {
            return false;
        }
        $root = $root !== null ? rtrim($root, '/\\') : dirname(__DIR__, 2);
        $utteranceId = trim(strval($entry['utterance_id'] ?? ''));
        $cacheKey = SpeechStorage::statusKey(strval($entry['cache_key'] ?? ''));
        if ($cacheKey === '' && !empty($entry['cache_seed'])) {
            $cacheKey = md5(strval($entry['cache_seed']));
        }
        $slotIndex = self::findAwaitingSlot($utteranceId, $cacheKey);

        if (!PendingSpeech::canStartPlan(is_array($entry['tts_plan'] ?? null) ? $entry['tts_plan'] : null)) {
            self::releaseSlotForFallback($utteranceId, $cacheKey);
            return false;
        }

        // Duplicate line text/voice in the same turn reuses the already in-flight PendingSpeech.
        if ($cacheKey !== '' && self::hasEarlierSlotWithKey($cacheKey, $slotIndex)) {
            if ($slotIndex !== null) {
                self::$slots[$slotIndex]['awaiting_start'] = false;
                self::$slots[$slotIndex]['shared_with_key'] = $cacheKey;
            }
            self::poll();
            return true;
        }

        // Bound concurrency to MAX_IN_FLIGHT (current line + 1 line-ahead) to avoid saturating GPU/API.
        while (self::inFlightCount() >= self::MAX_IN_FLIGHT) {
            self::finishHeadSlot();
            // Re-locate slot index after head slot shifted off.
            $slotIndex = self::findAwaitingSlot($utteranceId, $cacheKey);
        }

        try {
            $pending = PendingSpeech::start($entry, $root);
        } catch (\SYNTHProtocolCancelled $error) {
            throw $error;
        } catch (\Throwable $error) {
            if (class_exists(\Logger::class)) {
                \Logger::warn('[TTS] Async speech start failed, falling back to dispatch: ' . get_class($error));
            }
            $pending = null;
        }
        if ($pending === null) {
            self::releaseSlotForFallback($utteranceId, $cacheKey);
            return false;
        }

        TurnState::current()->timing?->mark('line1_tts_start');

        if ($slotIndex !== null) {
            self::$slots[$slotIndex]['awaiting_start'] = false;
            self::$slots[$slotIndex]['pending'] = $pending;
        } else {
            self::$slots[] = [
                'line' => null,
                'utterance_id' => $utteranceId,
                'cache_key' => $cacheKey,
                'pending' => $pending,
                'shared_with_key' => null,
                'awaiting_start' => false,
            ];
        }

        self::poll();
        return true;
    }

    /**
     * Non-blocking step called on each SSE chunk: advances all in-flight transfers and immediately
     * emits any head-of-line dialogue slots whose audio is ready (or failed) in strict order.
     */
    public static function poll(?callable $onTick = null): void
    {
        if (self::$slots === [] || self::$flushing) {
            return;
        }

        foreach (self::$slots as $slot) {
            if ($slot['pending'] instanceof PendingSpeech && !$slot['pending']->isCompleted()) {
                $slot['pending']->poll();
            }
        }
        if ($onTick !== null) {
            $onTick();
        }

        self::drainReadyHeadSlots();
    }

    /**
     * Waits for all remaining in-flight async speech lines to finish and emits them in strict order.
     * Checks protocol cancellation and optional $onTick (e.g. throttled userInputAfter) every ~10ms.
     */
    public static function flush(?callable $onTick = null): void
    {
        if (self::$slots === [] || self::$flushing) {
            return;
        }

        while (self::$slots !== []) {
            self::poll($onTick);
            if (self::$slots === []) {
                break;
            }
            $head = self::$slots[0];
            if ($head['pending'] instanceof PendingSpeech && !$head['pending']->isCompleted()) {
                $head['pending']->finish(10, static function () use ($onTick): void {
                    self::pollBackgroundSlots();
                    if ($onTick !== null) {
                        $onTick();
                    }
                });
            }
            self::drainReadyHeadSlots(true);
        }
    }

    /**
     * Immediately aborts every in-flight PendingSpeech handle, withdraws pending reservations,
     * unlocks all caches, and discards unemitted held lines.
     */
    public static function cancelAll(): void
    {
        $slots = self::$slots;
        self::$slots = [];
        $root = dirname(__DIR__, 2);
        foreach ($slots as $slot) {
            if ($slot['pending'] instanceof PendingSpeech) {
                $slot['pending']->cancel();
            } elseif ($slot['awaiting_start'] && $slot['cache_key'] !== '' && $slot['utterance_id'] !== '') {
                SpeechStorage::withdrawPending($slot['cache_key'], $slot['utterance_id'], $root);
            }
        }
    }

    // Return the published path, false on failure, or null when the line should follow shared status.
    public static function generateInline(?array $plan, string $text, string $mood, string $seed,
        array $correlation, array $metadata, bool $preview = false): string|false|null
    {
        $root = dirname(__DIR__, 2);
        require_once $root.'/managers/TtsStudio/Native/speech_cache.php';
        $key = md5($seed);
        $utteranceId = (string)$correlation['utterance_id'];
        $locked = $reserved = false;
        try {
            synth_protocol_assert_request_active();
            // Never wait on a worker that may need this request's session lock. Poll its result instead.
            $locked = SpeechStorage::tryLockCache($key, $root);
            if (!$locked) return null;
            $reserved = SpeechStorage::reserveInline($key, $utteranceId, $root, $preview);
            synth_protocol_assert_request_active();
            if (!$reserved) return null;

            $output = false;
            try {
                $path = 'soundcache/'.$key.'.wav';
                $output = !$preview && synth_speech_cache_valid($root.'/'.$path)
                    ? $path : synth_call_planned_npc_tts($plan, $text, $mood, $seed);
                synth_protocol_assert_request_active();
                if ($output && synth_register_npc_tts_media($key, Bootstrap::db(), $correlation, $root,
                    $metadata + ['output' => $output]) !== null) {
                    $reserved = false;
                    return (string)$output;
                }
            } catch (\SYNTHProtocolCancelled $error) {
                throw $error;
            } catch (\Throwable) {
                // A failed callback or publication must not strand later lines or trigger another synthesis.
                synth_protocol_assert_request_active();
            }
            $reserved = !synth_write_npc_tts_status($key, 'failed', $correlation + $metadata + [
                'reason' => $output ? 'media_publication_failed' : 'generation_failed',
            ], $root);
            synth_protocol_assert_request_active();
            return false;
        } catch (\SYNTHProtocolCancelled $error) {
            throw $error;
        } catch (\Throwable) {
            synth_protocol_assert_request_active();
            return false;
        } finally {
            if ($reserved) SpeechStorage::withdrawPending($key, $utteranceId, $root);
            if ($locked) SpeechStorage::unlockCache($key, $root);
        }
    }

    // The line has already been sent. Admission failure leaves a visible caption, never a second inline
    // synthesis. After admission the dispatcher owns recovery even if the immediate wake-up fails.
    public static function dispatch(array $entry, ?int $messageId = null): void
    {
        $root = dirname(__DIR__, 2);
        require_once $root.'/managers/TtsStudio/Native/synth_tts_worker.php';
        try {
            $job = synth_tts_enqueue_job(Bootstrap::db(), $entry, $root, messageId: $messageId);
        } catch (\SYNTHProtocolCancelled $error) {
            SpeechStorage::withdrawPending($entry['cache_key'], $entry['utterance_id'], $root);
            throw $error;
        } catch (\Throwable) {
            if ($messageId !== null) {
                // No inline reservation belongs to this message. Never retry an ambiguous admission.
                try {
                    \Synth\Managers\MessageHandler\MessageHandler::current()->complete($messageId, [
                        'schema' => 'synth.tts_status.v1', 'cache_key' => $entry['cache_key'],
                        'status' => 'failed', 'error_code' => 'synthesis_failed',
                    ]);
                } catch (\Throwable) {
                    error_log('[SYNTH TTS] Unable to settle queued player speech');
                }
                synth_protocol_assert_request_active();
                return;
            }
            // Storage compares the reservation under the cache lock, including an uncertain admission outcome.
            if (!synth_write_npc_tts_status($entry['cache_key'], 'failed',
                ['utterance_id' => $entry['utterance_id'], 'reason' => 'admission_failed'], $root)) {
                SpeechStorage::withdrawPending($entry['cache_key'], $entry['utterance_id'], $root);
            }
            synth_protocol_assert_request_active();
            return;
        }
        synth_protocol_assert_request_active();
        try {
            synth_tts_launch_job($job, $root);
        } catch (\SYNTHProtocolCancelled $error) {
            throw $error;
        } catch (\Throwable) {
            error_log('[SYNTH TTS] Speech wake-up unavailable, job left for dispatcher');
        }
    }

    private static function inFlightCount(): int
    {
        $count = 0;
        foreach (self::$slots as $slot) {
            if ($slot['pending'] instanceof PendingSpeech && !$slot['pending']->isCompleted()) {
                $count++;
            }
        }

        return $count;
    }

    private static function findAwaitingSlot(string $utteranceId, string $cacheKey): ?int
    {
        for ($i = count(self::$slots) - 1; $i >= 0; $i--) {
            $slot = self::$slots[$i];
            if (!$slot['awaiting_start']) {
                continue;
            }
            if (($utteranceId !== '' && $slot['utterance_id'] === $utteranceId)
                || ($cacheKey !== '' && $slot['cache_key'] === $cacheKey)) {
                return $i;
            }
        }

        return null;
    }

    private static function hasEarlierSlotWithKey(string $cacheKey, ?int $beforeIndex): bool
    {
        $limit = $beforeIndex ?? count(self::$slots);
        for ($i = 0; $i < $limit; $i++) {
            $slot = self::$slots[$i];
            if ($slot['cache_key'] === $cacheKey
                && ($slot['pending'] instanceof PendingSpeech || $slot['shared_with_key'] !== null)) {
                return true;
            }
        }

        return false;
    }

    private static function pollBackgroundSlots(): void
    {
        $count = count(self::$slots);
        for ($i = 1; $i < $count; $i++) {
            $pending = self::$slots[$i]['pending'];
            if ($pending instanceof PendingSpeech && !$pending->isCompleted()) {
                $pending->poll();
            }
        }
    }

    private static function finishHeadSlot(): void
    {
        if (self::$slots === []) {
            return;
        }
        $head = self::$slots[0];
        if ($head['pending'] instanceof PendingSpeech && !$head['pending']->isCompleted()) {
            $head['pending']->finish(10, static function (): void {
                self::pollBackgroundSlots();
            });
        }
        self::drainReadyHeadSlots();
    }

    private static function drainReadyHeadSlots(bool $includeAwaiting = false): void
    {
        while (self::$slots !== []) {
            $head = self::$slots[0];
            if ($head['awaiting_start']) {
                if (!$includeAwaiting) {
                    break;
                }
                array_shift(self::$slots);
                self::emitSlotLine($head['line']);
                continue;
            }
            if ($head['shared_with_key'] !== null) {
                array_shift(self::$slots);
                self::emitSlotLine($head['line']);
                continue;
            }
            if ($head['pending'] instanceof PendingSpeech) {
                if (!$head['pending']->isCompleted()) {
                    break;
                }
                TurnState::current()->timing?->mark('line1_tts');
                array_shift(self::$slots);
                self::emitSlotLine($head['line']);
                continue;
            }
            array_shift(self::$slots);
            self::emitSlotLine($head['line']);
        }
    }

    private static function releaseUnpairedSlots(): void
    {
        // Only emit if there are no in-flight slots ahead of an unpaired slot; otherwise let drain order handle it.
        while (self::$slots !== [] && self::$slots[0]['awaiting_start']) {
            $head = array_shift(self::$slots);
            self::emitSlotLine($head['line']);
        }
    }

    private static function releaseSlotForFallback(string $utteranceId, string $cacheKey): void
    {
        $slotIndex = self::findAwaitingSlot($utteranceId, $cacheKey);
        if ($slotIndex === null) {
            return;
        }
        // Flush any earlier in-flight slots first so wire ordering stays strictly sequential.
        while (($slotIndex = self::findAwaitingSlot($utteranceId, $cacheKey)) !== null && $slotIndex > 0) {
            self::finishHeadSlot();
        }
        $slotIndex = self::findAwaitingSlot($utteranceId, $cacheKey);
        if ($slotIndex === 0) {
            $slot = array_shift(self::$slots);
            if (is_array($slot)) {
                self::emitSlotLine($slot['line']);
            }
        }
    }

    /**
     * @param ?array<string, mixed> $line
     */
    private static function emitSlotLine(?array $line): void
    {
        if ($line === null || !function_exists('synth_emit_json_response_envelope')) {
            return;
        }
        $previous = self::$flushing;
        self::$flushing = true;
        try {
            synth_emit_json_response_envelope([$line], false);
        } finally {
            self::$flushing = $previous;
        }
    }
}
