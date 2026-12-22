<?php

/**
 * Database-owned song store and local playback cache rehydration for public.core_song.
 * Validates 24 kHz mono 16-bit PCM WAV bounds (3..180 seconds, 144,000..9,000,000 bytes, non-silent).
 */
declare(strict_types=1);

namespace Synth\Managers\Music;

use Closure;
use RuntimeException;
use Synth\Core\DbManager\Dao\SongDao;
use Synth\Drivers\Tts\WaveSilence;

final class SongRepertoire
{
    public const MIN_DATA_BYTES = 144_000;      // 3 seconds @ 24 kHz mono 16-bit PCM (48,000 B/s)
    public const MAX_DATA_BYTES = 8_640_000;    // 180 seconds @ 24 kHz mono 16-bit PCM
    public const MAX_WAV_BYTES = 9_000_000;     // Matches core_song CHECK (octet_length(audio) <= 9000000)
    public const SAMPLE_RATE = 24000;
    public const CHANNELS = 1;
    public const BITS_PER_SAMPLE = 16;
    public const BYTES_PER_MS = 48;

    /**
     * Validate raw WAV bytes as 24 kHz mono 16-bit PCM within song duration/size bounds and non-silent.
     *
     * @return array{dataBytes: int, durationMs: int}
     */
    public static function validateWav(string $wav): array
    {
        $length = strlen($wav);
        if ($length < 44 || $length > self::MAX_WAV_BYTES
            || substr($wav, 0, 4) !== 'RIFF' || substr($wav, 8, 4) !== 'WAVE') {
            throw new RuntimeException('Invalid song WAV container.');
        }

        $riff = unpack('Vsize', substr($wav, 4, 4));
        $riffEnd = (int) ($riff['size'] ?? 0) + 8;
        if ($riffEnd < 44 || $riffEnd > $length) {
            throw new RuntimeException('Truncated song WAV container.');
        }

        $format = null;
        $dataBytes = 0;
        for ($offset = 12; $offset + 8 <= $riffEnd;) {
            $chunk = substr($wav, $offset, 4);
            $decoded = unpack('Vsize', substr($wav, $offset + 4, 4));
            $chunkSize = (int) ($decoded['size'] ?? -1);
            $start = $offset + 8;
            if ($chunkSize < 0 || $chunkSize > $riffEnd - $start) {
                throw new RuntimeException('Corrupt song WAV chunk.');
            }
            if ($chunk === 'fmt ' && $chunkSize >= 16) {
                $format = unpack('vtag/vchannels/Vsample_rate/Vbyte_rate/vblock_align/vbits', substr($wav, $start, 16));
            } elseif ($chunk === 'data') {
                $dataBytes = $chunkSize;
            }
            $offset = $start + $chunkSize + ($chunkSize & 1);
        }

        if (!is_array($format)
            || (int) ($format['tag'] ?? 0) !== 1
            || (int) ($format['channels'] ?? 0) !== self::CHANNELS
            || (int) ($format['sample_rate'] ?? 0) !== self::SAMPLE_RATE
            || (int) ($format['bits'] ?? 0) !== self::BITS_PER_SAMPLE
            || (int) ($format['block_align'] ?? 0) !== 2
            || $dataBytes % 2 !== 0) {
            throw new RuntimeException('Song WAV must be 24 kHz mono 16-bit PCM.');
        }

        if ($dataBytes < self::MIN_DATA_BYTES || $dataBytes > self::MAX_DATA_BYTES) {
            throw new RuntimeException('Song length outside playback limits.');
        }

        if (WaveSilence::isSilent($wav)) {
            throw new RuntimeException('Song recording contains only silence.');
        }

        return [
            'dataBytes' => $dataBytes,
            'durationMs' => (int) round($dataBytes / self::BYTES_PER_MS),
        ];
    }

    /** Validate a WAV file on disk. @return array{dataBytes: int, durationMs: int} */
    public static function validateWavFile(string $path): array
    {
        if (!is_file($path)) {
            throw new RuntimeException('Song audio file missing.');
        }
        $size = @filesize($path);
        if (!is_int($size) || $size < 44 || $size > self::MAX_WAV_BYTES) {
            throw new RuntimeException('Song audio file outside size limits.');
        }
        $bytes = @file_get_contents($path);
        if (!is_string($bytes) || strlen($bytes) !== $size) {
            throw new RuntimeException('Song audio file unreadable.');
        }

        return self::validateWav($bytes);
    }

    /** Store one complete performance atomically in public.core_song. */
    public static function save(array $details, string $wavPath, ?SongDao $dao = null): int
    {
        $format = self::validateWavFile($wavPath);
        $bytes = file_get_contents($wavPath);
        if (!is_string($bytes) || $bytes === '') {
            throw new RuntimeException('Song performance unavailable.');
        }

        return ($dao ?? SongDao::shared())->save($details, $bytes, $format['durationMs']);
    }

    /**
     * Prefer an exact request match; a named song (title >= 4 chars) can also be requested in another sentence.
     *
     * @return array{recording_key: string, lyrics: string}|null
     */
    public static function requested(string $repertoire, string $hash, string $topic, ?SongDao $dao = null): ?array
    {
        return ($dao ?? SongDao::shared())->requested($repertoire, $hash, $topic);
    }

    /**
     * Check or atomically claim the performer's newest cached song after cooldown for an idle reprise.
     *
     * @return array{recording_key: string, lyrics: string}|null
     */
    public static function recent(string $scope, int $cooldown, ?string $claim, ?SongDao $dao = null): ?array
    {
        return ($dao ?? SongDao::shared())->recent($scope, $cooldown, $claim);
    }

    /** Playback cache filename for a 64-hex recording key. */
    public static function cacheFilename(string $recordingKey): string
    {
        if (preg_match('/^[a-f0-9]{64}$/D', $recordingKey) !== 1) {
            throw new RuntimeException('Invalid song recording key.');
        }

        return 'song-' . $recordingKey . '.wav';
    }

    /**
     * Rehydrate a local playback WAV from PostgreSQL if missing from disk cache.
     */
    public static function playback(string $cacheDir, string $recordingKey, ?SongDao $dao = null): string
    {
        $filename = self::cacheFilename($recordingKey);
        if (!is_dir($cacheDir) && !@mkdir($cacheDir, 0700, true) && !is_dir($cacheDir)) {
            throw new RuntimeException('Music cache directory unavailable.');
        }
        $target = rtrim($cacheDir, '/\\') . DIRECTORY_SEPARATOR . $filename;
        if (is_file($target)) {
            self::validateWavFile($target);
            return $target;
        }

        $wav = ($dao ?? SongDao::shared())->audioBytesByKey($recordingKey);
        if ($wav === null) {
            throw new RuntimeException('Could not restore the saved song.');
        }
        self::validateWav($wav);

        $temp = $target . '.tmp-' . bin2hex(random_bytes(8));
        try {
            if (file_put_contents($temp, $wav) !== strlen($wav)) {
                throw new RuntimeException('Could not restore the saved song.');
            }
            self::validateWavFile($temp);
            if (!@rename($temp, $target)) {
                throw new RuntimeException('Could not publish the restored song.');
            }
        } finally {
            @unlink($temp);
        }

        return $target;
    }

    /** Unlink a deleted song's cached WAV copy if present. */
    public static function unlinkCached(string $cacheDir, string $recordingKey): void
    {
        if (preg_match('/^[a-f0-9]{64}$/D', $recordingKey) !== 1) {
            return;
        }
        $path = rtrim($cacheDir, '/\\') . DIRECTORY_SEPARATOR . 'song-' . $recordingKey . '.wav';
        @unlink($path);
    }

    /**
     * Publish validated song WAV bytes to SYNTH's shared media store and register them in PostgreSQL.
     *
     * @return array<string, mixed> synth.speech.v1 payload
     */
    public static function publishToMediaStore(
        string $serverRoot,
        object $db,
        string $wavBytes,
        string $utteranceId,
        ?Closure $assertActive = null
    ): array {
        self::validateWav($wavBytes);
        require_once rtrim($serverRoot, '/\\') . '/drivers/tts/Native/media_store.php';
        $assertActive?->__invoke();
        $media = \synth_media_publish_bytes($serverRoot, $wavBytes, 'audio/wav');
        $assertActive?->__invoke();
        \synth_media_register($db, $media);
        unset($media['path']);

        return [
            'schema' => 'synth.speech.v1',
            'utterance_id' => $utteranceId,
            'status' => 'ready',
            'cache_key' => substr((string) $media['sha256'], 0, 32),
            'deadline_ms' => 30000,
            'media' => ['schema' => 'synth.media.v1'] + $media,
        ];
    }
}
