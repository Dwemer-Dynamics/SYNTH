<?php

namespace Synth\Managers\TtsStudio;

// The speech delivery state behind tts_status.php: the cached status of one line, then its worker job and its ready
// media checked against the media registry. Moved from the root script unchanged (coercive typing, as it ran there).
final class TtsStatusRead
{
    /** The status as the speech cache records it, before any database check. */
    public static function initial(string $root, string $cacheKey): array
    {
        require_once $root . DIRECTORY_SEPARATOR . 'managers/TtsStudio/Native/npc_tts_status.php';

        return synth_read_npc_tts_status($cacheKey, $root);
    }

    /**
     * Resolves a queued job's state and confirms ready media is registered; any failure turns the answer into
     * `failed` with `media_registry_failed`. The internal `_job_id` never leaves.
     */
    public static function verified(string $root, array $status): array
    {
        if (isset($status['_job_id']) || (($status['status'] ?? '') === 'ready' && is_array($status['media'] ?? null))) {
            try {
                require_once $root . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'runtime_bootstrap.php';
                synthRuntimeBootstrap($root, ['run_db_updates' => false]);
                $db = \Synth\Bootstrap::db() ?? null;
                if (isset($status['_job_id'])) {
                    require_once $root.'/managers/TtsStudio/Native/synth_tts_worker.php';
                    $status=synth_tts_resolve_job_status($db,$status);
                }
                if (($status['status'] ?? '')==='ready') {
                    $media = $status['media'];
                    synth_media_require_ready($db, [
                        'media_id' => strval($media['media_id']),
                        'content_type' => strval($media['content_type']),
                        'sha256' => strval($media['sha256']),
                        'size' => intval($media['size']),
                    ]);
                }
            } catch (\Throwable $error) {
                error_log('[SYNTH TTS] Ready media verification failed: ' . $error->getMessage());
                $status['status'] = 'failed';
                $status['error_code'] = 'media_registry_failed';
                unset($status['media']);
            }
        }
        unset($status['_job_id']);

        return $status;
    }
}
