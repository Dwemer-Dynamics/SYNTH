<?php

declare(strict_types=1);

// Stores voice samples uploaded from TTS Studio in data/voices: .wav files, or the .wav entries of a .zip archive
// (the classic studio's upload form, P43b). The voice id is the file name without ".wav". A sample is kept only when it
// is a readable RIFF/WAVE file of at most VoiceSampleStore::MAX_SAMPLE_BYTES with audible sound. An existing sample is
// replaced only when the caller asks; its sidecar (<voice>.json, the reference text of the old audio) is removed with
// it. Each file is written beside its target and renamed into place, so a reader never sees half a sample. Nothing is
// sent to a provider here.

namespace Synth\Managers\TtsStudio;

use ZipArchive;

final class VoiceSampleUpload
{
    /** At most this many samples are taken from one upload, ZIP entries included. */
    public const MAX_SAMPLES = 200;

    /** @var array{stored:list<string>,replaced:list<string>,errors:list<string>} */
    private array $result = ['stored' => [], 'replaced' => [], 'errors' => []];

    /** $voiceDir ends with a directory separator. */
    public function __construct(private readonly string $voiceDir, private readonly bool $replace)
    {
    }

    /**
     * Stores the uploaded files ($_FILES['file'] rearranged as a list).
     *
     * @param list<array{name:string,tmp_name:string,error:int}> $files
     * @return array{stored:list<string>,replaced:list<string>,errors:list<string>}
     */
    public function store(array $files): array
    {
        $trimmedDir = rtrim($this->voiceDir, '/\\');
        $dataDir = dirname($trimmedDir);
        if (!is_dir($trimmedDir) && !@mkdir($trimmedDir, 02770, true) && !is_dir($trimmedDir)) {
            $this->result['errors'][] = 'The voice folder data/voices could not be created.';
            return $this->result;
        }
        if (!is_link($dataDir) && is_dir($dataDir)) {
            $dataPerms = @fileperms($dataDir);
            if (PHP_OS_FAMILY !== 'Windows' && $dataPerms !== false && ($dataPerms & 0050) !== 0050 && !@chmod($dataDir, 0750)) {
                \Synth\Lib\Logger::log(\Synth\Lib\Logger::WARN, 'VoiceSampleUpload', 'Unable to set 0750 on ' . $dataDir);
            }
        }
        if (!is_link($trimmedDir) && is_dir($trimmedDir)) {
            $voicePerms = @fileperms($trimmedDir);
            if (PHP_OS_FAMILY !== 'Windows' && ($voicePerms === false || ($voicePerms & 02777) !== 02770) && !@chmod($trimmedDir, 02770)) {
                \Synth\Lib\Logger::log(\Synth\Lib\Logger::WARN, 'VoiceSampleUpload', 'Unable to set 02770 on ' . $trimmedDir);
            }
        }
        foreach ($files as $file) {
            $name = basename(str_replace('\\', '/', (string) $file['name']));
            if ((int) $file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file((string) $file['tmp_name'])) {
                $this->result['errors'][] = $name . ': the upload failed (code ' . (int) $file['error'] . ').';
                continue;
            }
            $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            if ($extension === 'zip') {
                $this->storeZip((string) $file['tmp_name'], $name);
            } elseif ($extension === 'wav') {
                $temp = $this->tempPath();
                if (@move_uploaded_file((string) $file['tmp_name'], $temp)) {
                    $this->keep($temp, $name);
                } else {
                    $this->result['errors'][] = $name . ': the file could not be saved.';
                }
            } else {
                $this->result['errors'][] = $name . ': only .wav files and .zip archives of them are taken.';
            }
        }
        return $this->result;
    }

    /** Takes the .wav entries of one archive; folders inside it are ignored, only file names count. */
    private function storeZip(string $path, string $archive): void
    {
        $zip = class_exists(ZipArchive::class) ? new ZipArchive() : null;
        if ($zip === null || $zip->open($path, ZipArchive::RDONLY) !== true) {
            $this->result['errors'][] = $archive . ': the archive could not be opened.';
            return;
        }
        try {
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $entry = $zip->statIndex($index);
                $name = basename(str_replace('\\', '/', (string) ($entry['name'] ?? '')));
                if (!is_array($entry) || str_ends_with((string) $entry['name'], '/') || strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== 'wav') {
                    continue;
                }
                if ((int) $entry['size'] > VoiceSampleStore::MAX_SAMPLE_BYTES) {
                    $this->result['errors'][] = $name . ' (in ' . $archive . '): larger than 8 MiB.';
                    continue;
                }
                if ($this->taken() >= self::MAX_SAMPLES) {
                    $this->result['errors'][] = $archive . ': only the first ' . self::MAX_SAMPLES . ' samples were taken.';
                    return;
                }
                $stream = $zip->getStream((string) $entry['name']);
                $temp = $this->tempPath();
                $out = @fopen($temp, 'wb');
                $copied = is_resource($stream) && is_resource($out)
                    ? stream_copy_to_stream($stream, $out, VoiceSampleStore::MAX_SAMPLE_BYTES + 1) : false;
                if (is_resource($stream)) {
                    fclose($stream);
                }
                if (is_resource($out)) {
                    fclose($out);
                }
                if ($copied === false) {
                    @unlink($temp);
                    $this->result['errors'][] = $name . ' (in ' . $archive . '): could not be extracted.';
                    continue;
                }
                $this->keep($temp, $name);
            }
        } finally {
            $zip->close();
        }
    }

    /** Checks one written sample and renames it into place, or removes it with the reason. */
    private function keep(string $temp, string $name): void
    {
        $voice = substr($name, 0, -4);
        $reason = match (true) {
            $this->taken() >= self::MAX_SAMPLES => 'only ' . self::MAX_SAMPLES . ' samples are taken per upload.',
            !VoiceSampleStore::isValidId($voice) => 'a voice id has letters, digits, "_", "-" and "." only.',
            VoiceSampleStore::wavInfo($temp) === null => 'not a readable WAV file of at most 8 MiB.',
            VoiceSampleStore::isSilentWav($temp) !== false => 'the audio is silent.',
            default => '',
        };
        // Admission checks case aliases together, even when the original filename keeps its case.
        $lock = false;
        if ($reason === '') {
            $path = $this->voiceDir . '.' . strtolower($voice) . '.lock';
            $lock = is_link($path) ? false : @fopen($path, 'c');
            if ($lock && !is_link($path) && is_file($path) && PHP_OS_FAMILY !== 'Windows' && !@chmod($path, 0660)) {
                \Synth\Lib\Logger::log(\Synth\Lib\Logger::WARN, 'VoiceSampleUpload', 'Unable to set 0660 on ' . $path);
            }
            if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
                $reason = 'the voice could not be locked. Retry shortly.';
            }
        }
        try {
            clearstatcache();
            $target = $this->voiceDir . $voice . '.wav';
            $exists = $reason === '' && (is_file($target) || is_link($target));
            if ($exists && !$this->replace) {
                $reason = 'a sample with this voice id exists. To replace it, choose it in the Voice Library.';
            }
            if ($reason === '' && ($exists && is_link($target))) {
                $reason = 'the stored sample is a link and is left alone.';
            }
            if ($reason !== '' || !@rename($temp, $target)) {
                @unlink($temp);
                $this->result['errors'][] = $name . ': ' . ($reason !== '' ? $reason : 'the sample could not be stored.');
                return;
            }
            if (PHP_OS_FAMILY !== 'Windows' && !@chmod($target, 0660)) {
                \Synth\Lib\Logger::log(\Synth\Lib\Logger::WARN, 'VoiceSampleUpload', 'Unable to set 0660 on ' . $target);
            }
            if ($exists) {
                @unlink($this->voiceDir . $voice . '.json');
                $this->result['replaced'][] = $voice;
            } else {
                $this->result['stored'][] = $voice;
            }
        } finally {
            if (is_resource($lock)) {
                fclose($lock);
            }
        }
    }

    private function taken(): int
    {
        return count($this->result['stored']) + count($this->result['replaced']);
    }

    private function tempPath(): string
    {
        return $this->voiceDir . '.upload-' . bin2hex(random_bytes(8)) . '.tmp';
    }
}
