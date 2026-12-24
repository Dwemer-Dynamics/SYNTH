<?php

// Optimistic concurrency for dashboard settings.
declare(strict_types=1);

namespace Synth\Managers\ConfigManager;

use DomainException;
use InvalidArgumentException;
use RuntimeException;
use Synth\Core\Entities\System\ConfigSetting;

final class WebSettings {
    /** Distinguish older clients from malformed requests and stale drafts. */
    private static function compare(mixed $expected, string $current): void {
        if ($expected === null) {
            throw new DomainException('Reload Global Settings before saving.', 428);
        }
        if (!is_string($expected) || !preg_match('/^[a-f0-9]{64}$/D', $expected)) {
            throw new InvalidArgumentException('Invalid revision.');
        }
        if ($expected !== $current) {
            throw new DomainException('Settings or preset changed. Reload Global Settings.', 409);
        }
    }

    /** Derive both display value and revision from one physical image. */
    public static function item(string $key, bool $lock = false): array {
        $definition = ConfigManager::shared()->definition($key);
        if ($definition === null) {
            throw new InvalidArgumentException('Unknown setting.');
        }
        $row = ConfigSetting::image($key, $lock);
        $raw = $row['config_value'] ?? null;
        if ($row !== null && isset(CommentChance::LABELS[$key])) {
            // The general runtime reads a physical SQL NULL as empty text, distinct from a missing row.
            $raw = (string) $raw;
            $value = CommentChance::stored($key, $raw);
            // Legacy readers can disagree on malformed text. Flag it without exposing the raw setting.
            if ($raw !== (string) $value) {
                $definition['invalid_saved'] = true;
            }
        } elseif (self::clearableConnector($key) && ($raw === null || trim((string) $raw) === '')) {
            $value = $definition['default'];
        } else {
            $value = $raw === null ? $definition['default'] : synthSettingsNormalizeScalar($raw, $definition);
        }
        unset($definition['options']);
        $isDefault = $raw === null || (self::clearableConnector($key) && trim((string) $raw) === '');
        return $definition + ($lock ? ['missing' => $row === null] : []) + [
            'value' => $value, 'source' => $isDefault ? 'default' : 'global',
            'revision' => hash('sha256', serialize(['general-v1', $key, $row, $raw === null ? $value : null])),
        ];
    }

    /** Lock in consistent order. Only reserve missing keys after every comparison passes. */
    private static function checkTargets(array $keys, mixed $expected): void {
        if ($expected === null) {
            throw new DomainException('Reload Global Settings before applying.', 428);
        }
        if (!is_array($expected) || count($keys) !== count($expected) || array_diff($keys, array_keys($expected))) {
            throw new InvalidArgumentException('Expected revisions for exactly the preset targets.');
        }
        sort($keys, SORT_STRING);
        $missing = [];
        foreach ($keys as $key) {
            $item = self::item($key, true);
            self::compare($expected[$key], $item['revision']);
            if ($item['readonly']) {
                throw new DomainException('This setting is read-only.', 422);
            }
            if ($item['missing']) {
                $missing[] = $key;
            }
        }
        ConfigSetting::reserve($missing);
    }

    /** A trigger can report an updated row while retaining its old value. */
    private static function confirmStored(array $settings): void {
        foreach ($settings as $key => $value) {
            $stored = ConfigSetting::image($key);
            $expected = is_float($value) ? json_encode($value, JSON_THROW_ON_ERROR) : synthSettingsStringifyValue($value);
            if (($stored['config_value'] ?? null) !== $expected) {
                throw new RuntimeException('The stored setting did not match the requested value.');
            }
        }
    }

    /** Use the same validation and storage path as other editable settings. */
    public static function patch(string $key, mixed $value, mixed $expected): array {
        return self::patchMany([$key => $value], [$key => $expected])[$key];
    }

    /** Connector settings where clearing the global row restores Large Tasks Model inheritance (distinct from explicit 0 Off). */
    private static function clearableConnector(string $key): bool {
        return in_array($key, ['RELLLM_CONNECTOR', 'BGL_LIFE_CONNECTOR', 'CORE_CONNECTOR_MEDIUMTERM'], true);
    }

    /**
     * Writes several settings in one transaction: every key is locked and compared with its expected revision before the
     * first write. ['clear' => true] removes the Global row of a comment-chance key, a clearable fallback connector key,
     * or any key when $clear is true.
     */
    public static function patchMany(array $values, array $expected, bool $clear = false): array {
        return ConfigSetting::writeSettings(static function () use ($values, $expected, $clear): array {
            self::checkTargets(array_keys($values), $expected);
            $items = [];
            foreach ($values as $key => $value) {
                // Keep managed clearable connector rows present with empty text so synthRuntimeNeedsDbUpdates() stays false,
                // runtime bootstrap overrides conf.sample.php defaults, and bootstrap-database.php never re-seeds legacy IDs.
                if (self::clearableConnector($key) && $value === ['clear' => true]) {
                    if (!ConfigManager::shared()->set('general', $key, '')) {
                        throw new RuntimeException('The setting could not be cleared.');
                    }
                    self::confirmStored([$key => '']);
                    $items[$key] = self::item($key);
                    continue;
                }
                // Reserve missing keys just like a normal write, then verify physical absence before commit.
                if (($clear || isset(CommentChance::LABELS[$key])) && $value === ['clear' => true]) {
                    if (!ConfigManager::shared()->delete('general', $key) || ConfigSetting::image($key) !== null) {
                        throw new RuntimeException('The setting could not be cleared.');
                    }
                    $items[$key] = self::item($key);
                    continue;
                }
                try {
                    $normalized = ConfigManager::shared()->setEditable($key, $value);
                } catch (InvalidArgumentException $error) {
                    throw new DomainException($error->getMessage(), 422, $error);
                }
                self::confirmStored([$key => $normalized]);
                $items[$key] = self::item($key);
            }
            return $items;
        });
    }
}
