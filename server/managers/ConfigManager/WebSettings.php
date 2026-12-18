<?php

// Optimistic concurrency for dashboard settings and global presets.
declare(strict_types=1);

namespace Synth\Managers\ConfigManager;

use DomainException;
use InvalidArgumentException;
use RuntimeException;
use Synth\Core\Entities\System\ConfigPreset;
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
        } else {
            $value = $raw === null ? $definition['default'] : synthSettingsNormalizeScalar($raw, $definition);
        }
        unset($definition['options']);
        return $definition + ($lock ? ['missing' => $row === null] : []) + [
            'value' => $value, 'source' => $raw === null ? 'default' : 'global',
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

    /**
     * Writes several settings in one transaction: every key is locked and compared with its expected revision before the
     * first write. ['clear' => true] removes the Global row of a comment-chance key, or of any key when $clear is true.
     */
    public static function patchMany(array $values, array $expected, bool $clear = false): array {
        return ConfigSetting::writeSettings(static function () use ($values, $expected, $clear): array {
            self::checkTargets(array_keys($values), $expected);
            $items = [];
            foreach ($values as $key => $value) {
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

    /** Use the same normalized snapshot for catalog metadata and locked writes. */
    private static function selection(array $row): array {
        $custom = isset($row['version']);
        if ($custom) {
            $row['id'] = 'custom:'.$row['id'];
            $row['description'] = 'Saved global options. Profiles and connections stay unchanged.';
            $row['built_in'] = false;
            $row['snapshot'] = json_decode($row['snapshot'], true, 32, JSON_THROW_ON_ERROR);
        }
        if (!is_array($row['snapshot'])) {
            throw new InvalidArgumentException('Invalid preset settings.');
        }
        $snapshot = synthSettingsPresetNormalizeSnapshot($row['snapshot']);
        $settings = $snapshot['settings'] + ['PROMPT_CONTEXT_OPTIONS' => $snapshot['prompt_context_options']];
        $row['revision'] = hash('sha256', serialize(['preset-v1', $row['id'], $row['name'], $snapshot, $row['version'] ?? null]));
        $row['targets'] = array_keys($settings);
        unset($row['snapshot'], $row['version']);
        return [$row, $settings];
    }

    /** Never expose stored drafts to the catalog. */
    public static function catalog(): array {
        $result = [];
        foreach (synthSettingsPresetBuiltIns() as $row) {
            $result[] = self::selection($row)[0];
        }
        foreach (ConfigPreset::catalogRows() as $row) {
            try {
                $result[] = self::selection($row)[0];
            } catch (InvalidArgumentException | \JsonException) {
                // Keep the name visible without offering a revision for an unusable snapshot.
                $result[] = ['id' => 'custom:'.$row['id'], 'name' => $row['name'],
                    'built_in' => false, 'unavailable' => true];
            }
        }
        return $result;
    }

    /** Check selection before comparing any targets, including for built-ins. */
    private static function checked(string $id, mixed $revision): array {
        $row = synthSettingsPresetBuiltIns()[$id] ?? ConfigPreset::selected(synthSettingsPresetCustomId($id));
        if ($row === null) {
            throw new DomainException('Preset no longer exists. Reload Global Settings.', 409);
        }
        $selection = self::selection($row);
        self::compare($revision, $selection[0]['revision']);
        return $selection;
    }

    /** Save submitted drafts independently of active settings. */
    public static function save(string $name, array $snapshot, string $overwriteId, mixed $revision): array {
        try {
            $snapshot = synthSettingsPresetNormalizeSnapshot($snapshot);
        } catch (InvalidArgumentException $error) {
            throw new DomainException($error->getMessage(), 422, $error);
        }
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        $length = function_exists('mb_strlen') ? mb_strlen($name) : strlen($name);
        if ($overwriteId === '' && ($name === '' || $length > 60 || preg_match('/[\x00-\x1f\x7f]/', $name)
            || in_array(strtolower($name), ['default', 'local llm', 'local-llm', 'local_llm'], true))) {
            throw new InvalidArgumentException('Use a new preset name of 1–60 characters.');
        }
        $json = json_encode($snapshot, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        return ConfigSetting::writeSettings(static function () use ($name, $overwriteId, $revision, $json): array {
            ConfigPreset::lockStorage();
            if ($overwriteId !== '') {
                $id = synthSettingsPresetCustomId($overwriteId);
                $name = self::checked($overwriteId, $revision)[0]['name'];
                if (!ConfigPreset::overwrite($id, $json)) {
                    throw new RuntimeException('Could not overwrite the preset.');
                }
            } else {
                $existing = ConfigPreset::countsForName($name);
                if ($existing['duplicate'] > 0) {
                    throw new InvalidArgumentException('That name already exists. Select it and use Overwrite.');
                }
                if ($existing['count'] >= 50) {
                    throw new InvalidArgumentException('The 50-preset limit has been reached. Overwrite an existing preset.');
                }
                $id = ConfigPreset::insert($name, $json);
                if ($id <= 0) {
                    throw new RuntimeException('Could not save the preset.');
                }
            }
            if (!ConfigPreset::matchesSnapshot($id, $name, $json)) {
                throw new RuntimeException('The stored preset did not match the submitted draft.');
            }
            return ['id' => 'custom:'.$id, 'name' => $name, 'built_in' => false];
        });
    }

    /** Retain both the selection and target locks through the final context write. */
    public static function apply(string $id, mixed $revision, mixed $expected): array {
        return ConfigSetting::writeSettings(static function () use ($id, $revision, $expected): array {
            [$preset, $settings] = self::checked($id, $revision);
            self::checkTargets($preset['targets'], $expected);
            foreach ($settings as $key => $value) {
                if (!ConfigManager::shared()->set('general', $key, $value)) {
                    throw new RuntimeException('Could not apply global settings.');
                }
            }
            self::confirmStored($settings);
            return ['preset' => ['id' => $id, 'name' => $preset['name']], 'settings_updated' => count($settings)];
        });
    }
}
