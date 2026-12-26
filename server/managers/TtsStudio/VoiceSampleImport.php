<?php

namespace Synth\Managers\TtsStudio;

// Stores one voice sample the plugin sent (vsx.php) under data/voices and syncs it to the voice clone backend, or
// probes an existing one. Moved from the root script unchanged (coercive typing, as it ran there). Errors are thrown
// with the HTTP status as the code (404, 409, 423) or as InvalidArgumentException for a rejected sample (400).
final class VoiceSampleImport
{
    // Check again before committing a conversion, because a save may load during decoding.
    public static function checkSession(array $metadata): void
    {
        if ($metadata['schema'] !== 'synth.voice_sample.v2') return;
        $db = \Synth\Bootstrap::db();
        $row = \Synth\Core\DbManager\Dao\RuntimeSessionDao::current($db)->generationAndState((string)$metadata['session_id']);
        if (!$row || $row['state'] !== 'active' || intval($row['active_generation']) !== $metadata['generation']) {
            throw new \RuntimeException('Voice session is missing, halted or stale', 409);
        }
    }

    /**
     * Imports (or probes) the sample under its voice lock and returns the response fields. Temporary files and the
     * lock are released before returning or throwing.
     *
     * @param string $path server root with a trailing separator
     */
    public static function import(string $path, array $metadata): array
    {
        $temporary = [];
        $lock = null;
        try {
            $voice = $metadata['voice_id'];
            $dataDir = $path . 'data';
            $voiceDir = $dataDir . '/voices';
            if (!is_dir($voiceDir) && !mkdir($voiceDir, 02770, true) && !is_dir($voiceDir)) throw new \RuntimeException('Voice directory unavailable');
            if (!is_link($dataDir) && is_dir($dataDir)) {
                $dataPerms = @fileperms($dataDir);
                if ($dataPerms !== false && ($dataPerms & 0050) !== 0050) {
                    @chmod($dataDir, 0750);
                }
            }
            if (!is_link($voiceDir) && is_dir($voiceDir)) {
                $voicePerms = @fileperms($voiceDir);
                if ($voicePerms === false || ($voicePerms & 02777) !== 02770) {
                    @chmod($voiceDir, 02770);
                }
            }
            $wav = $voiceDir . '/' . $voice . '.wav';
            $lockPath = $voiceDir . '/.' . $voice . '.lock';
            $lock = @fopen($lockPath, 'c');
            if (!$lock) throw new \RuntimeException('Voice directory is not writable');
            if (!is_link($lockPath) && is_file($lockPath)) {
                @chmod($lockPath, 0660);
            }
            if (!flock($lock, LOCK_EX | LOCK_NB)) throw new \RuntimeException('This voice is already being imported; retry shortly', 423);
            $available = is_file($wav) && filesize($wav) > 44;
            if ($available) {
                if (!is_link($wav) && is_file($wav)) {
                    @chmod($wav, 0660);
                }
                $existingSidecar = $voiceDir . '/' . $voice . '.json';
                if (!is_link($existingSidecar) && is_file($existingSidecar)) {
                    @chmod($existingSidecar, 0660);
                }
            }
            $probe = $metadata['mode'] === 'probe';
            if ($probe && !$available) throw new \RuntimeException('Voice sample not found', 404);

            if (!$probe) {
                $upload = $_FILES['file'] ?? null;
                if (!is_array($upload) || ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
                    || !is_uploaded_file($upload['tmp_name'] ?? '') || ($upload['size'] ?? 0) < 1 || $upload['size'] > 8388608) {
                    throw new \InvalidArgumentException('Missing, failed or oversized voice upload (8 MiB maximum)');
                }
            }
            // Reviewed catalog authority survives both automatic v2 and legacy v1 uploads.
            $voiceDetails = is_file($voiceDir . '/' . $voice . '.json')
                ? json_decode(strval(file_get_contents($voiceDir . '/' . $voice . '.json')), true) : null;
            if (!$probe && ($voiceDetails['selection'] ?? '') === 'curated_catalog') {
                throw new \RuntimeException('Curated voice samples must be updated through the catalog importer', 409);
            }
            // Automatic v2 imports never replace an existing manually reviewed/uploaded sample.
            if (!$probe && (!$available || $metadata['schema'] === 'synth.voice_sample.v1')) {
                $bytes = synth_voice_sample_unpack(file_get_contents($upload['tmp_name']), $metadata);
                $ext = strtolower(pathinfo(str_replace('\\', '/', $metadata['original_name']), PATHINFO_EXTENSION));
                $soundcacheDir = $path . 'soundcache';
                if (!is_dir($soundcacheDir)) {
                    @mkdir($soundcacheDir, 0775, true);
                    @chmod($soundcacheDir, 0775);
                }
                $stem = tempnam($soundcacheDir, '_vsx_');
                if ($stem === false) throw new \RuntimeException('Voice staging directory unavailable');
                $temporary[] = $stem;
                $source = $stem . '.' . $ext;
                $temporary[] = $source;
                if (file_put_contents($source, $bytes) !== strlen($bytes)) throw new \RuntimeException('Voice staging failed');
                $converted = match ($ext) {
                    'fuz' => fuzToWav($source), 'xwm' => xwmToWav($source),
                    'wav' => wavToWav($source), 'ogg' => oggToWav($source),
                };
                // Track expected output even if ffmpeg leaves a partial file.
                $temporary[] = $ext === 'wav' ? $stem . '_normalized.wav' : $stem . '.wav';
                if ($converted === '' || !is_file($converted) || filesize($converted) < 132344) {
                    throw new \InvalidArgumentException('Voice conversion failed or speech sample is shorter than 3 seconds');
                }
                // Silence teaches a provider nothing: refuse all-zero decoded audio before it can replace or become a sample.
                VoiceSampleStore::assertAudible($converted);
                self::checkSession($metadata);
                $staged = $voiceDir . '/.' . $voice . '.' . bin2hex(random_bytes(8)) . '.wav';
                $temporary[] = $staged;
                if (!copy($converted, $staged)) throw new \RuntimeException('Voice sample could not be committed');
                @chmod($staged, 0660);
                if (!rename($staged, $wav)) throw new \RuntimeException('Voice sample could not be committed');
                @chmod($wav, 0660);
                $sidecar = $voiceDir . '/.' . $voice . '.' . bin2hex(random_bytes(8)) . '.json';
                $temporary[] = $sidecar;
                $details = [
                    'schema' => 'synth.voice_sample.metadata.v1', 'voice_id' => $voice,
                    'source' => $metadata['original_name'], 'reference_text' => $metadata['reference_text'],
                    'game' => 'fo4', 'sha256' => hash_file('sha256', $wav), 'bytes' => filesize($wav),
                    'source_sha256' => hash('sha256', $bytes), 'selection' => 'automatic_candidate', 'updated_at' => gmdate('c'),
                ];
                if (file_put_contents($sidecar, json_encode($details, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) === false) throw new \RuntimeException('Sample saved but metadata commit failed');
                @chmod($sidecar, 0660);
                $sidecarTarget = $voiceDir . '/' . $voice . '.json';
                if (!rename($sidecar, $sidecarTarget)) throw new \RuntimeException('Sample saved but metadata commit failed');
                @chmod($sidecarTarget, 0660);
            }
            $runtime = synth_voice_clone_sync_runtime(['root' => $path, 'actor_name' => $metadata['actor_name']]);
            $ready = synth_sync_voice_clone_sample($voice, $wav, ['root' => $path, 'actor_name' => $metadata['actor_name']]);
            return [
                'codename' => $voice, 'driver' => $runtime['driver'], 'saved' => true, 'ready' => $ready,
                'already_available' => $available, 'cached_path' => 'data/voices/' . $voice . '.wav',
                'sha256' => hash_file('sha256', $wav),
                'message' => $ready ? 'Voice sample ready; preview it in TTS Studio' : 'Sample saved; voice backend is not ready',
            ];
        } finally {
            foreach (array_unique($temporary) as $file) if (is_file($file)) @unlink($file);
            if (is_resource($lock)) { flock($lock, LOCK_UN); fclose($lock); }
        }
    }
}
