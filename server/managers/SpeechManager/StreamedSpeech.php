<?php

declare(strict_types=1);

namespace Synth\Managers\SpeechManager;

use Synth\Bootstrap;
use Synth\Drivers\Tts\SpeechStorage;

// A streamed line goes out in dialogue order. Its worker can then publish audio independently of model reads.
final class StreamedSpeech
{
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
}
