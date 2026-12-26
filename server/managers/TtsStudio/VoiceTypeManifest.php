<?php

declare(strict_types=1);

// Atomic, locked manifest of game voice types under data/voices/.voice-types.json.
// Keeps VoiceSampleStore strictly read-only while letting Initialize SYNTH track which voice samples exist,
// which are missing, and whether the recorded list still matches the active load order.

namespace Synth\Managers\TtsStudio;

use InvalidArgumentException;
use RuntimeException;
use Synth\Core\DbManager\Dao\LocationCatalogStateDao;
use Synth\Core\DbManager\Dao\PluginsDao;
use Synth\Managers\LocationManager\LocationStore;

final class VoiceTypeManifest
{
    public const FILE_NAME = '.voice-types.json';
    public const LOCK_FILE = '.voice-types.lock';
    public const MAX_VOICE_TYPES = 4096;

    private readonly string $voiceDir;

    public function __construct(string $voiceDir)
    {
        $this->voiceDir = rtrim($voiceDir, '/\\');
    }

    /** Returns the default data/voices directory for the given server root (or this installation). */
    public static function defaultDirectory(?string $enginePath = null): string
    {
        $root = $enginePath !== null && $enginePath !== ''
            ? rtrim($enginePath, '/\\')
            : dirname(__DIR__, 2);

        return $root . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'voices';
    }

    public static function forEngine(?string $enginePath = null): self
    {
        return new self(self::defaultDirectory($enginePath));
    }

    /**
     * Normalizes one voice type identifier to a safe lowercase file stem.
     *
     * Accepts only ASCII letters, digits, underscores and hyphens starting with an alphanumeric character
     * (1..128 bytes), case-folded to lowercase, and rejects any path separator or traversal sequence.
     */
    public static function normalizeId(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $trimmed = trim($value);
        if ($trimmed === '' || strlen($trimmed) > 128
            || str_contains($trimmed, '..') || str_contains($trimmed, '/') || str_contains($trimmed, '\\')
            || str_contains($trimmed, "\0")) {
            return null;
        }
        $lower = strtolower($trimmed);
        if (preg_match('/^[a-z0-9][a-z0-9_-]{0,127}$/D', $lower) !== 1 || !VoiceSampleStore::isValidId($lower)) {
            return null;
        }

        return $lower;
    }

    /**
     * Validates, normalizes and deduplicates a list of voice type identifiers.
     *
     * @param array<mixed> $voiceTypes
     * @return list<string>
     * @throws InvalidArgumentException when the list is not a list, exceeds MAX_VOICE_TYPES, or contains an invalid id.
     */
    public static function normalizeIds(array $voiceTypes): array
    {
        if (!array_is_list($voiceTypes)) {
            throw new InvalidArgumentException('voice_types must be a JSON array.');
        }
        if (count($voiceTypes) > self::MAX_VOICE_TYPES) {
            throw new InvalidArgumentException('voice_types exceeds the maximum allowed count.');
        }
        $seen = [];
        $normalized = [];
        foreach ($voiceTypes as $raw) {
            $id = self::normalizeId($raw);
            if ($id === null) {
                throw new InvalidArgumentException('voice_types contains an invalid voice identifier.');
            }
            if (!isset($seen[$id])) {
                $seen[$id] = true;
                $normalized[] = $id;
            }
        }

        return $normalized;
    }

    /**
     * Validates an optional load-order hash string (null or empty returns null).
     *
     * @throws InvalidArgumentException when a non-null value is not a safe hash string.
     */
    public static function normalizeLoadOrderHash(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (!is_string($value)) {
            throw new InvalidArgumentException('load_order_hash must be a string.');
        }
        $trimmed = trim($value);
        if ($trimmed === '') {
            return null;
        }
        if (strlen($trimmed) > 128 || preg_match('/^[A-Za-z0-9._:-]{1,128}$/D', $trimmed) !== 1) {
            throw new InvalidArgumentException('load_order_hash contains invalid characters.');
        }

        return $trimmed;
    }

    /**
     * Resolves the active load-order fingerprint from core_plugins via LocationStore::fingerprint(),
     * falling back to core_location_catalog_state when plugins are absent. Never throws on empty tables.
     */
    public static function resolveLoadOrderHash(?object $db): ?string
    {
        if ($db === null) {
            return null;
        }
        try {
            $pluginNames = [];
            foreach (PluginsDao::current($db)->signatureRows() as $row) {
                $name = trim((string) ($row['plugin_name'] ?? ''));
                if ($name !== '') {
                    $pluginNames[] = $name;
                }
            }
            if ($pluginNames !== []) {
                return LocationStore::fingerprint($pluginNames);
            }
        } catch (\Throwable) {
            // Fall through to location catalog state check below.
        }
        try {
            $stateDao = LocationCatalogStateDao::current($db);
            if ($stateDao->installed()) {
                $row = $stateDao->row();
                $fingerprint = is_array($row) ? ($row['load_order_fingerprint'] ?? null) : null;
                if (is_string($fingerprint) && $fingerprint !== '') {
                    return $fingerprint;
                }
            }
        } catch (\Throwable) {
            // Empty or unavailable catalog state: return null without crashing.
        }

        return null;
    }

    /** Path to the hidden manifest dotfile inside data/voices. */
    public function manifestPath(): string
    {
        return $this->voiceDir . DIRECTORY_SEPARATOR . self::FILE_NAME;
    }

    /**
     * Returns the set of normalized voice IDs that currently have a regular non-empty .wav sample in data/voices.
     *
     * @return array<string, true>
     */
    public function presentVoiceSet(): array
    {
        if (!is_dir($this->voiceDir)) {
            return [];
        }
        $entries = @scandir($this->voiceDir);
        if (!is_array($entries)) {
            return [];
        }
        $present = [];
        foreach ($entries as $entry) {
            if ($entry === '' || $entry[0] === '.' || !str_ends_with(strtolower($entry), '.wav')) {
                continue;
            }
            $stem = substr($entry, 0, -4);
            if (!VoiceSampleStore::isValidId($stem)) {
                continue;
            }
            $wav = $this->voiceDir . DIRECTORY_SEPARATOR . $entry;
            if (is_link($wav) || !is_file($wav)) {
                continue;
            }
            $size = @filesize($wav);
            if ($size === false || $size < 1) {
                continue;
            }
            $normalized = self::normalizeId($stem);
            if ($normalized !== null) {
                $present[$normalized] = true;
            }
        }

        return $present;
    }

    /**
     * Returns the normalized voice IDs from $voiceTypes that do not currently have a stored .wav sample.
     *
     * @param array<mixed> $voiceTypes
     * @return list<string>
     * @throws InvalidArgumentException when any voice ID is invalid.
     */
    public function missing(array $voiceTypes): array
    {
        $normalized = self::normalizeIds($voiceTypes);
        $present = $this->presentVoiceSet();

        return array_values(array_filter(
            $normalized,
            static fn (string $id): bool => !isset($present[$id])
        ));
    }

    /**
     * Reads the recorded manifest, or null when none has been recorded or the file is unreadable/corrupt.
     *
     * @return array{voice_types: list<string>, unavailable: int, load_order_hash: ?string, recorded_at: ?string}|null
     */
    public function read(): ?array
    {
        $path = $this->manifestPath();
        if (is_link($path) || !is_file($path)) {
            return null;
        }
        $raw = @file_get_contents($path);
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || !is_array($decoded['voice_types'] ?? null) || !array_is_list($decoded['voice_types'])) {
            return null;
        }
        try {
            $voiceTypes = self::normalizeIds($decoded['voice_types']);
            $loadOrderHash = self::normalizeLoadOrderHash($decoded['load_order_hash'] ?? null);
        } catch (InvalidArgumentException) {
            return null;
        }
        $unavailable = $decoded['unavailable'] ?? 0;
        if (!is_int($unavailable) || $unavailable < 0) {
            $unavailable = 0;
        }
        $recordedAt = is_string($decoded['recorded_at'] ?? null) && trim($decoded['recorded_at']) !== ''
            ? trim($decoded['recorded_at'])
            : null;

        return [
            'voice_types' => $voiceTypes,
            'unavailable' => $unavailable,
            'load_order_hash' => $loadOrderHash,
            'recorded_at' => $recordedAt,
        ];
    }

    /**
     * Atomically records the voice type manifest under an exclusive file lock.
     *
     * @param array<mixed> $voiceTypes
     * @return array{voice_types: list<string>, unavailable: int, load_order_hash: ?string, recorded_at: string}
     * @throws InvalidArgumentException|RuntimeException
     */
    public function record(array $voiceTypes, int $unavailable = 0, ?string $loadOrderHash = null): array
    {
        $normalized = self::normalizeIds($voiceTypes);
        if ($unavailable < 0 || $unavailable > self::MAX_VOICE_TYPES) {
            throw new InvalidArgumentException('unavailable must be a non-negative integer.');
        }
        $hash = self::normalizeLoadOrderHash($loadOrderHash);

        $dataDir = dirname($this->voiceDir);
        if (!is_dir($this->voiceDir) && !@mkdir($this->voiceDir, 02770, true) && !is_dir($this->voiceDir)) {
            throw new RuntimeException('Voice sample directory is unavailable.');
        }
        if (!is_link($dataDir) && is_dir($dataDir)) {
            $dataPerms = @fileperms($dataDir);
            if (PHP_OS_FAMILY !== 'Windows' && $dataPerms !== false && ($dataPerms & 0050) !== 0050 && !@chmod($dataDir, 0750)) {
                \Synth\Lib\Logger::log(\Synth\Lib\Logger::WARN, 'VoiceTypeManifest', 'Unable to set 0750 on ' . $dataDir);
            }
        }
        if (!is_link($this->voiceDir) && is_dir($this->voiceDir)) {
            $voicePerms = @fileperms($this->voiceDir);
            if (PHP_OS_FAMILY !== 'Windows' && ($voicePerms === false || ($voicePerms & 02777) !== 02770) && !@chmod($this->voiceDir, 02770)) {
                \Synth\Lib\Logger::log(\Synth\Lib\Logger::WARN, 'VoiceTypeManifest', 'Unable to set 02770 on ' . $this->voiceDir);
            }
        }

        $record = [
            'voice_types' => $normalized,
            'unavailable' => $unavailable,
            'load_order_hash' => $hash,
            'recorded_at' => gmdate('c'),
        ];
        $json = json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";

        $lockPath = $this->voiceDir . DIRECTORY_SEPARATOR . self::LOCK_FILE;
        $lock = @fopen($lockPath, 'c');
        if (!is_resource($lock)) {
            throw new RuntimeException('Unable to open voice type manifest lock.');
        }
        if (!is_link($lockPath) && is_file($lockPath) && PHP_OS_FAMILY !== 'Windows' && !@chmod($lockPath, 0660)) {
            \Synth\Lib\Logger::log(\Synth\Lib\Logger::WARN, 'VoiceTypeManifest', 'Unable to set 0660 on ' . $lockPath);
        }
        $tmpPath = null;
        try {
            if (!flock($lock, LOCK_EX)) {
                throw new RuntimeException('Unable to lock voice type manifest.');
            }
            $tmpPath = $this->voiceDir . DIRECTORY_SEPARATOR . '.voice-types.' . getmypid() . '.' . bin2hex(random_bytes(6)) . '.tmp';
            $tmp = @fopen($tmpPath, 'wb');
            if (!is_resource($tmp)) {
                throw new RuntimeException('Unable to create temporary voice type manifest.');
            }
            try {
                $written = fwrite($tmp, $json);
                if ($written !== strlen($json) || !fflush($tmp)) {
                    throw new RuntimeException('Unable to write temporary voice type manifest.');
                }
            } finally {
                fclose($tmp);
            }
            if (PHP_OS_FAMILY !== 'Windows' && !@chmod($tmpPath, 0660)) {
                throw new RuntimeException('Unable to set permissions on voice type manifest.');
            }
            $target = $this->manifestPath();
            if (!@rename($tmpPath, $target)) {
                throw new RuntimeException('Unable to publish voice type manifest.');
            }
            if (!is_link($target) && is_file($target) && PHP_OS_FAMILY !== 'Windows' && !@chmod($target, 0660)) {
                \Synth\Lib\Logger::log(\Synth\Lib\Logger::WARN, 'VoiceTypeManifest', 'Unable to set 0660 on ' . $target);
            }
            $tmpPath = null;
        } finally {
            if ($tmpPath !== null && is_file($tmpPath)) {
                @unlink($tmpPath);
            }
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        return $record;
    }

    /**
     * Computes voice sample sync status against stored .wav files and the current load-order fingerprint.
     *
     * @return array{needs_sync: bool, reason: ?string, total: int, missing: int, unavailable: int}
     */
    public function syncStatus(?string $currentLoadOrderHash = null): array
    {
        $manifest = $this->read();
        if ($manifest === null) {
            return [
                'needs_sync' => true,
                'reason' => 'never_exported',
                'total' => 0,
                'missing' => 0,
                'unavailable' => 0,
            ];
        }

        $total = count($manifest['voice_types']);
        $missing = count($this->missing($manifest['voice_types']));
        $unavailable = $manifest['unavailable'];
        $storedHash = $manifest['load_order_hash'];

        $reason = null;
        if ($currentLoadOrderHash !== null && $currentLoadOrderHash !== '') {
            if ($storedHash === null || $storedHash === '' || !hash_equals($storedHash, $currentLoadOrderHash)) {
                $reason = 'load_order_changed';
            }
        }
        if ($reason === null && $missing > $unavailable) {
            $reason = 'missing_samples';
        }

        return [
            'needs_sync' => $reason !== null,
            'reason' => $reason,
            'total' => $total,
            'missing' => $missing,
            'unavailable' => $unavailable,
        ];
    }
}
