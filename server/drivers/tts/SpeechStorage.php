<?php

namespace Synth\Drivers\Tts;

use Synth\Core\Entities\System\WorkerJob;

require_once __DIR__ . '/../../lib/autoload.php';
require_once dirname(__DIR__, 2) . '/drivers/tts/Native/media_store.php';
require_once dirname(__DIR__, 2) . '/managers/MessageHandler/Native/synth_protocol_state.php';

// Speech storage: per-line status files under data/tmp/npc_tts_status and the media published for finished speech.
// The managers/TtsStudio/Native/npc_tts_status.php functions are thin delegates to these methods.
final class SpeechStorage
{
    public static function statusKey(string $cacheKey): string
    {
        $cacheKey = strtolower(trim($cacheKey));
        return preg_match('/^[a-f0-9]{32}$/', $cacheKey) === 1 ? $cacheKey : '';
    }

    public static function statusDir(?string $root = null): string
    {
        $root = $root ?: dirname(__DIR__, 2);
        return rtrim($root, DIRECTORY_SEPARATOR)
            . DIRECTORY_SEPARATOR . 'data'
            . DIRECTORY_SEPARATOR . 'tmp'
            . DIRECTORY_SEPARATOR . 'npc_tts_status';
    }

    // Workers hold this lock through generation and registration. Nested status writes reuse the same handle.
    private static array $cacheLocks = [];

    public static function tryLockCache(string $cacheKey, string $root): bool
    {
        $root = rtrim($root, '/\\');
        if (isset(self::$cacheLocks[$root][$cacheKey])) return false;
        $directory = $root.'/data/tmp/npc_tts_jobs';
        if (self::statusKey($cacheKey) !== $cacheKey || $cacheKey === ''
            || (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory))) {
            throw new \RuntimeException('Speech cache unavailable');
        }
        $path = $directory.'/'.$cacheKey.'.media-lock';
        // Do not let a converter inherit the worker's lock.
        $lock = @fopen($path, PHP_OS_FAMILY === 'Windows' ? 'c' : 'ce');
        if (!$lock) throw new \RuntimeException('Cannot open speech cache lock');
        if (!flock($lock, LOCK_EX | LOCK_NB, $busy)) {
            fclose($lock);
            if (!$busy) throw new \RuntimeException('Cannot lock speech cache');
            return false;
        }
        self::$cacheLocks[$root][$cacheKey] = $lock;
        return true;
    }

    public static function unlockCache(string $cacheKey, string $root): void
    {
        $root = rtrim($root, '/\\');
        fclose(self::$cacheLocks[$root][$cacheKey]);
        unset(self::$cacheLocks[$root][$cacheKey]);
    }

    // A successful pending write may have preserved ready audio or another owner. Only the actual
    // reservation holder may synthesize inline, and a durable job always retains its own attempt.
    public static function reserveInline(string $cacheKey, string $utteranceId, string $root, bool $preview): bool
    {
        if ($utteranceId === '' || !isset(self::$cacheLocks[rtrim($root, '/\\')][$cacheKey])) return false;
        clearstatcache(true, $root.'/soundcache/'.$cacheKey.'.wav');
        if (!self::writeStatus($cacheKey, 'pending', ['utterance_id' => $utteranceId], $root)) {
            throw new \RuntimeException('Cannot reserve inline speech');
        }
        $path = self::statusDir($root).'/'.$cacheKey.'.json';
        $current = json_decode((string)@file_get_contents($path), true);
        // Connector previews explicitly request a fresh sample, even when a previous sample is ready.
        if ($preview && ($current['status'] ?? '') === 'ready') return true;
        return ($current['status'] ?? '') === 'pending' && !isset($current['job_id'])
            && ($current['utterance_id'] ?? '') === $utteranceId;
    }

    // A cancelled or unbuffered line can withdraw only its own unadmitted reservation.
    public static function withdrawPending(string $cacheKey, string $utteranceId, string $root): void
    {
        try {
            // A cancelled worker must withdraw before the next waiter takes its lock.
            $held = isset(self::$cacheLocks[rtrim($root, '/\\')][$cacheKey]);
            if ($utteranceId === '' || (!$held && !self::tryLockCache($cacheKey, $root))) return;
            try {
                $path = self::statusDir($root).'/'.$cacheKey.'.json';
                $current = json_decode((string)@file_get_contents($path), true);
                if (($current['status'] ?? '') === 'pending' && !isset($current['job_id'])
                    && ($current['utterance_id'] ?? '') === $utteranceId) {
                    @unlink($path);
                }
            } finally {
                if (!$held) self::unlockCache($cacheKey, $root);
            }
        } catch (\Throwable) {
            error_log('[SYNTH TTS] Could not withdraw pending speech');
        }
    }

    // Capture the actual pending owner, even when our write preserved another line. If a
    // worker is busy, take one read-only snapshot and never wait or issue a later write.
    public static function reserveLegacy(string $cacheKey, array $metadata, string $root): string
    {
        $cacheKey = self::statusKey($cacheKey);
        if ($cacheKey === '') return '';
        $locked = false;
        try {
            $locked = self::tryLockCache($cacheKey, $root);
            if ($locked && !self::writeStatus($cacheKey, 'pending', $metadata, $root)) return '';
            $current = json_decode((string)@file_get_contents(self::statusDir($root).'/'.$cacheKey.'.json'), true);
            return ($current['status'] ?? '') === 'pending' ? ($current['reservation_id'] ?? '') : '';
        } catch (\RuntimeException) {
            return '';
        } finally {
            if ($locked) self::unlockCache($cacheKey, $root);
        }
    }

    public static function writeStatus(
        string $cacheKey,
        string $status,
        array $metadata = [],
        ?string $root = null,
        ?string $claimLegacy = null
    ): bool {
        $cacheKey = synth_npc_tts_status_key($cacheKey);
        $status = strtolower(trim($status));
        if ($cacheKey === '' || !in_array($status, ['pending', 'ready', 'failed'], true)) {
            return false;
        }
        try { synth_protocol_assert_request_active(); }
        catch (\SYNTHProtocolCancelled) { return false; }

        $directory = synth_npc_tts_status_dir($root);
        if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) {
            return false;
        }

        $payload = array_merge($metadata, [
            'schema' => 'synth.tts_status.v1',
            'cache_key' => $cacheKey,
            'status' => $status,
            'updated_at' => time(),
        ]);
        // A withdrawal and re-reservation can happen within the same second, even for the same line.
        if ($status === 'pending') $payload['reservation_id'] = bin2hex(random_bytes(16));
        $target = $directory . DIRECTORY_SEPARATOR . $cacheKey . '.json';
        $temporary = $target . '.' . bin2hex(random_bytes(8)) . '.tmp';
        $encoded = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($encoded) || @file_put_contents($temporary, $encoded, LOCK_EX) !== strlen($encoded)) {
            @unlink($temporary);
            return false;
        }

        $root = $root ?: dirname(__DIR__, 2);
        $publish=static function() use($temporary,$target,$cacheKey,$root,$payload,$claimLegacy): bool {
            synth_protocol_assert_request_active();
            $held = isset(self::$cacheLocks[rtrim($root, '/\\')][$cacheKey]);
            if ($claimLegacy !== null && (!$held || $payload['status'] !== 'pending'
                || ($payload['utterance_id'] ?? '') === '' || isset($payload['job_id']))) return false;
            // Admission may already own the session lock. Never wait here for a worker needing that lock.
            if (!$held && !self::tryLockCache($cacheKey, $root)) {
                $current = self::readStatus($cacheKey, $root);
                return $payload['status'] === 'pending' && ($current['status'] === 'ready'
                    || ($current['status'] === 'pending' && (!isset($payload['job_id']) || isset($current['_job_id']))));
            }
            try {
                return self::publishStatus($target, $temporary, $payload, $root, $claimLegacy);
            } finally {
                if (!$held) self::unlockCache($cacheKey, $root);
            }
        };
        try {
            if (!empty(\Synth\Bootstrap::claimedRequest())
                && (\Synth\Bootstrap::requestEvent()['json']['protocol_version'] ?? 1)===2) {
                $db=\Synth\Bootstrap::db() ?? null;
                if (!is_object($db) || !method_exists($db,'withNativeRequestLock')) return false;
                return $db->withNativeRequestLock($publish,2000);
            }
            return $publish();
        } catch (\SYNTHProtocolCancelled) {
            return false;
        } catch (\Throwable) {
            \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'SYNTH TTS', 'Status publication failed');
            return false;
        } finally {
            if (is_file($temporary)) @unlink($temporary);
        }
    }

    // Compare the private owner and replace the file in one cache critical section. Polls never see these fields.
    private static function publishStatus(string $target, string $temporary, array $next, string $root, ?string $claimLegacy): bool
    {
        clearstatcache(true, $target);
        $current = is_file($target) ? json_decode((string)@file_get_contents($target), true) : [];
        if (!is_array($current)) return false;
        $key = $next['cache_key'];
        $state = $current['status'] ?? '';
        $job = intval($current['job_id'] ?? 0);
        $sameLine = ($next['utterance_id'] ?? '') !== ''
            && ($current['utterance_id'] ?? null) === $next['utterance_id'];
        $sameJob = $job > 0 && $job === ($next['job_id'] ?? null)
            && ($sameLine || !isset($current['utterance_id']));

        // A waiting worker can inherit only the reservation captured by its dispatch.
        if ($claimLegacy !== null) {
            if ($state !== 'pending') return true;
            if ($claimLegacy === '' || $claimLegacy !== ($current['reservation_id'] ?? null)) return false;
            if (isset($current['job_id']) || $sameLine) return true;
        }
        if (($next['reason'] ?? '') === 'admission_failed' && ($state !== 'pending' || $job || !$sameLine)) return false;
        if ($state === 'ready') {
            if ($next['status'] !== 'pending') return $next['status'] === 'ready';
            if (self::completedStatus($key, $root, \Synth\Bootstrap::db())['status'] === 'ready') return true;
        }
        if ($state === 'pending' && $job > 0 && !$sameJob) {
            // Keep the durable pointer while another job runs. Its poller can also resolve shared, registered audio.
            if ($next['status'] === 'failed') return false;
            if (($next['job_id'] ?? null) === $job) return false;
            if ($next['status'] === 'ready' || isset($next['job_id'])) return true;
            if (WorkerJob::speechPending($job, $key, intval($current['updated_at'] ?? 0))) return true;
            // Another owner may already have completed while the original job was cancelled.
            if (self::completedStatus($key, $root, \Synth\Bootstrap::db())['status'] === 'ready') return true;
        }
        if ($state === 'pending' && !$job && !$sameLine && $claimLegacy === null) {
            // A short reservation covers the gap between sending the line and admitting its durable job.
            if ($next['status'] !== 'pending') return false;
            if (time() - intval($current['updated_at'] ?? 0) < 30) return !isset($next['job_id']);
        }
        if ($next['status'] === 'ready' && isset($next['job_id']) && !$sameJob) return false;
        @chmod($temporary, 0664);
        return @rename($temporary, $target);
    }

    public static function readStatus(string $cacheKey, ?string $root = null): array
    {
        $cacheKey = synth_npc_tts_status_key($cacheKey);
        $root = $root ?: dirname(__DIR__, 2);
        if ($cacheKey === '') {
            return [
                'schema' => 'synth.tts_status.v1',
                'cache_key' => '',
                'status' => 'invalid',
            ];
        }

        $path = synth_npc_tts_status_dir($root) . DIRECTORY_SEPARATOR . $cacheKey . '.json';
        if (!is_file($path)) {
            return [
                'schema' => 'synth.tts_status.v1',
                'cache_key' => $cacheKey,
                'status' => 'unknown',
            ];
        }

        $decoded = json_decode((string)@file_get_contents($path), true);
        if (!is_array($decoded)) {
            return [
                'schema' => 'synth.tts_status.v1',
                'cache_key' => $cacheKey,
                'status' => 'unknown',
            ];
        }

        $status = strtolower(trim(strval($decoded['status'] ?? 'unknown')));
        if (!in_array($status, ['pending', 'ready', 'failed'], true)) {
            $status = 'unknown';
        }
        $result = [
            'schema' => 'synth.tts_status.v1',
            'cache_key' => $cacheKey,
            'status' => $status,
        ];
        if (isset($decoded['updated_at']) && is_numeric($decoded['updated_at'])) {
            $result['updated_at'] = intval($decoded['updated_at']);
        }
        // Internal only: HTTP and response encoders must resolve/remove this identifier before writing the wire.
        if ($status==='pending' && intval($decoded['job_id'] ?? 0)>0) $result['_job_id']=intval($decoded['job_id']);
        if ($status === 'failed') {
            $result['error_code'] = 'synthesis_failed';
        }
        if ($status==='ready') {
            // Polling may resolve existing immutable audio, but cannot publish or register it.
            $media=synth_resolve_npc_tts_media($cacheKey,$root);
            if ($media!==null) $result['media']=$media;
            else {
                $result['status']='failed';
                $result['error_code']='media_not_published';
            }
        }
        return $result;
    }

    // A second job can register the same audio while the first job still owns the pending status.
    public static function completedStatus(string $cacheKey, string $root, $db): array
    {
        $status = self::readStatus($cacheKey, $root);
        if (isset($status['_job_id'])) {
            unset($status['_job_id']);
            $status['media'] = self::resolveMedia($cacheKey, $root);
        }
        if (!isset($status['media'])) return $status;
        try {
            synth_media_require_ready($db, $status['media']);
            $status['status'] = 'ready';
        } catch (\SynthMediaException $error) {
            // A missing or retired registry entry can be repaired. An unavailable registry cannot prove that.
            if (!in_array($error->httpStatus, [404, 409], true)) throw $error;
            unset($status['media']);
            $status['status'] = 'failed';
        }
        return $status;
    }

    // Resolve existing immutable audio; only the generation path opts into publication.
    public static function resolveMedia(string $cacheKey, ?string $root = null, bool $publish = false): ?array
    {
        $cacheKey = synth_npc_tts_status_key($cacheKey);
        $root = $root ?: dirname(__DIR__, 2);
        if ($cacheKey === '') {
            return null;
        }
        $cachePath = rtrim($root, DIRECTORY_SEPARATOR)
            . DIRECTORY_SEPARATOR . 'soundcache'
            . DIRECTORY_SEPARATOR . $cacheKey . '.wav';
        $size = is_file($cachePath) && !is_link($cachePath) ? @filesize($cachePath) : false;
        if (!is_int($size) || $size <= 44 || $size > \SYNTH_MEDIA_MAX_BYTES) {
            return null;
        }
        $bytes = @file_get_contents($cachePath);
        if (!is_string($bytes) || strlen($bytes) !== $size) {
            return null;
        }
        // Digital silence is never deliverable speech, whichever provider wrote the cache file.
        if (synth_media_wave_is_silent($bytes)) {
            return null;
        }
        try {
            $media = $publish ? synth_media_publish_bytes($root, $bytes, 'audio/wav')
                : synth_media_resolve($root,'media/'.hash('sha256',$bytes),['audio/wav']);
            return [
                'schema' => 'synth.media.v1',
                'media_id' => $media['media_id'],
                'content_type' => $media['content_type'],
                'sha256' => $media['sha256'],
                'size' => $media['size'],
            ];
        } catch (\Throwable) {
            return null;
        }
    }

    // Publishes and registers ready TTS audio so status=ready always names deliverable media.
    public static function registerMedia(
        string $cacheKey,
        $db,
        array $correlation = [],
        ?string $root = null,
        array $statusMetadata = []
    ): ?array {
        synth_protocol_assert_request_active();
        $cacheKey = self::statusKey($cacheKey);
        // A nested native lock returns without committing the caller's transaction.
        if ($cacheKey === '' || !is_object($db) || !method_exists($db, 'isTransactionIdle')
            || !$db->isTransactionIdle()) return null;

        $root = $root ?: dirname(__DIR__, 2);
        $held = isset(self::$cacheLocks[rtrim($root, '/\\')][$cacheKey]);
        if (!$held && !self::tryLockCache($cacheKey, $root)) return null;
        try {
            $media = synth_resolve_npc_tts_media($cacheKey, $root, true);
            if ($media === null) return null;

            $register = static function () use ($db, $media, $correlation): void {
                synth_protocol_assert_request_active();
                synth_media_register($db, $media, $correlation);
            };
            if (!empty(\Synth\Bootstrap::claimedRequest())
                && (\Synth\Bootstrap::requestEvent()['json']['protocol_version'] ?? 1) === 2) {
                if (!method_exists($db, 'withNativeRequestLock')) {
                    throw new \LogicException('Speech registration requires its native owner lock');
                }
                $db->withNativeRequestLock($register, 2000);
            } else {
                $register();
            }

            // Pollers read without the cache lock. Leave pending intact until the registry row is committed.
            if (!$db->isTransactionIdle()) return null;
            $metadata = array_intersect_key(array_merge($correlation, $statusMetadata), array_flip([
                'request_id','turn_id','utterance_id','generation','speaker_identity_id','speaker_identity','speaker','output','job_id',
            ]));
            if (!synth_write_npc_tts_status($cacheKey, 'ready', $metadata, $root)) {
                synth_protocol_assert_request_active();
                return null;
            }
            return $media;
        } catch (\SynthMediaException) {
            return null;
        } finally {
            if (!$held) self::unlockCache($cacheKey, $root);
        }
    }
}
