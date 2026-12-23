<?php

declare(strict_types=1);

namespace Synth\Managers\ExtensionManager;

// Which extensions are enabled, their setting values and their failure bookkeeping: conf/extensions.json (local,
// git-ignored). It is a config file on purpose: no table exists for it, and a missing file simply means "nothing
// enabled".
//   {"enabled": [ids], "settings": {id: {name: value}}, "failures": {id: count}, "auto_disabled": {id: {at, reason}},
//    "deferred_events": bool, "uninstalled": {id: true}}
// Every change is a locked read-modify-write followed by an atomic rename, so two processes (a dialogue request and
// the ExtensionEvents worker) cannot lose each other's update.
final class ExtensionState
{
    public function __construct(private string $file) {}

    public function exists(): bool
    {
        return is_file($this->file);
    }

    /** @return array{enabled: list<string>, uninstalled: array, settings: array<string, array>, failures: array<string, int>, auto_disabled: array<string, array{at: int, reason: string}>, deferred_events: bool} */
    public function read(): array
    {
        $json = $this->exists() ? file_get_contents($this->file) : false;
        $data = is_string($json) ? json_decode($json, true) : null;
        $data = is_array($data) ? $data : [];
        $enabled = is_array($data['enabled'] ?? null) ? array_values(array_filter($data['enabled'], 'is_string')) : [];
        $settings = is_array($data['settings'] ?? null) ? array_filter($data['settings'], 'is_array') : [];
        $failures = [];
        foreach (is_array($data['failures'] ?? null) ? $data['failures'] : [] as $id => $count) {
            if (is_string($id) && is_int($count) && $count > 0) $failures[$id] = $count;
        }
        $auto = [];
        foreach (is_array($data['auto_disabled'] ?? null) ? $data['auto_disabled'] : [] as $id => $entry) {
            if (is_string($id) && is_array($entry)) $auto[$id] = ['at' => intval($entry['at'] ?? 0), 'reason' => strval($entry['reason'] ?? '')];
        }
        return ['uninstalled' => is_array($data['uninstalled'] ?? null) ? $data['uninstalled'] : [],
            'enabled' => array_values(array_unique($enabled)), 'settings' => $settings, 'failures' => $failures,
            'auto_disabled' => $auto, 'deferred_events' => ($data['deferred_events'] ?? false) === true];
    }

    // An explicit enable clears the extension's failure history and any auto-disable record.
    public function setEnabled(string $id, bool $enabled): void
    {
        // Read after migration under the short state lock. Preserve typed settings and unknown fields.
        $this->editSettings(static function (\stdClass $state) use ($id, $enabled): array {
            $ids = is_array($state->enabled ?? null) ? array_filter($state->enabled, 'is_string') : [];
            $ids = array_diff(array_unique($ids), [$id]);
            if ($enabled) {
                $ids[] = $id;
                foreach (['failures', 'auto_disabled', 'uninstalled'] as $field) {
                    if (is_object($state->$field ?? null)) {
                        unset($state->$field->$id);
                    }
                }
            }
            sort($ids);
            $state->enabled = $ids;
            return [];
        });
    }

    // Deregister only a disabled package. Keep the typed snapshot and unrelated keys intact under the state lock.
    public function uninstall(string $id, bool $deleteSettings): void {
        $this->editSettings(static function (\stdClass $state) use ($id, $deleteSettings): array {
            $enabled = property_exists($state, 'enabled') ? $state->enabled : [];
            if (!is_array($enabled) || !array_is_list($enabled) || array_filter($enabled, 'is_string') !== $enabled) {
                throw new \RuntimeException('extension_state_invalid');
            }
            if (in_array($id, $enabled, true)) throw new \RuntimeException('disable_extension_first');
            $removed = self::historyMap($state, 'uninstalled');
            $removed->$id = true;
            $fields = ['failures', 'auto_disabled'];
            if ($deleteSettings) $fields[] = 'settings';
            foreach ($fields as $field) {
                if (!property_exists($state, $field)) continue;
                $map = self::historyMap($state, $field);
                unset($map->$id);
            }
            return [];
        });
    }

    public function setSetting(string $id, string $name, mixed $value): void
    {
        $this->mutate(static function (array $state) use ($id, $name, $value): array {
            $state['settings'][$id][$name] = $value;
            return $state;
        });
    }

    // Counts one failure and returns the new count. At $limit the extension is removed from the enabled list and
    // recorded as auto-disabled in the same write. Zero means it was already off.
    public function recordFailure(string $id, string $reason, int $limit): int
    {
        return $this->locked(function () use ($id, $reason, $limit): int {
            $state = $this->settingsSnapshot();
            $enabled = is_array($state->enabled ?? null) ? $state->enabled : [];
            if (!in_array($id, $enabled, true)) return 0;
            $failures = self::historyMap($state, 'failures');
            $previous = $failures->$id ?? 0;
            $count = (is_int($previous) && $previous > 0 ? $previous : 0) + 1;
            if ($count >= $limit) {
                $state->enabled = array_values(array_filter($enabled, static fn ($entry) => $entry !== $id));
                $disabled = self::historyMap($state, 'auto_disabled');
                $disabled->$id = ['at' => time(), 'reason' => mb_substr($reason, 0, 200)];
                unset($failures->$id);
            } else {
                $failures->$id = $count;
            }
            $this->writeSnapshot($state);
            return $count;
        });
    }

    // Accept legacy empty lists, but never discard unrelated entries in a malformed map.
    private static function historyMap(\stdClass $state, string $field): \stdClass
    {
        if (!property_exists($state, $field) || $state->$field === []) {
            $state->$field = new \stdClass();
        }
        if (!$state->$field instanceof \stdClass) throw new \RuntimeException('extension_state_invalid');
        return $state->$field;
    }

    public function clearFailures(string $id): void
    {
        // Atomic replacement lets clean callbacks skip the lock. Another manager may have
        // recorded failures since boot, so inspect the published file and recheck before editing.
        $count = json_decode($this->snapshotJson(), false, 64, JSON_THROW_ON_ERROR)->failures->$id ?? 0;
        if (!is_int($count) || $count <= 0) return;
        $this->locked(function () use ($id): void {
            $state = $this->settingsSnapshot();
            if (!is_array($state->enabled ?? null) || !in_array($id, $state->enabled, true)) return;
            $count = $state->failures->$id ?? 0;
            if (!is_int($count) || $count <= 0) return;
            unset($state->failures->$id);
            $this->writeSnapshot($state);
        });
    }

    /** @param callable(array): array $change */
    private function mutate(callable $change): void
    {
        $this->locked(function () use ($change): void {
            $this->write($change($this->read()));
        });
    }

    // The editor must retain unknown keys and JSON objects that read() normalizes away.
    public function settingsSnapshot(): \stdClass
    {
        return self::readObject($this->snapshotJson(), true);
    }

    // Apply the same file and size checks to the initial count lookup and the locked settings read.
    private function snapshotJson(): string {
        clearstatcache(true, $this->file);
        if (is_link($this->file)) throw new \RuntimeException('extension_state_invalid');
        if (!file_exists($this->file)) return '{}';
        $json = is_file($this->file) ? @file_get_contents($this->file, false, null, 0, 1048577) : false;
        if ($json === false || strlen($json) > 1048576) throw new \RuntimeException('extension_state_invalid');
        return $json;
    }

    // Reject duplicate properties and lossy number conversions. Strip strings before comparing
    // JSON structure so escaped characters and whitespace inside a value remain immaterial.
    public static function decodeObject(string $json): \stdClass
    {
        return self::readObject($json, false);
    }

    // Saved files can contain equivalent decimal spellings. Keep the request decoder strict.
    private static function readObject(string $json, bool $stored): \stdClass
    {
        $data = json_decode($json, false, 64, JSON_THROW_ON_ERROR);
        $structure = static function (string $text): string {
            $bare = preg_replace('~"[^"\\\\]*+(?:\\\\.[^"\\\\]*+)*+"~s', '""', $text);
            if ($bare === null) throw new \JsonException();
            return str_replace([" ", "\n", "\t", "\r"], '', $bare);
        };
        if (!$data instanceof \stdClass) throw new \JsonException();
        $before = $structure($json);
        $after = $structure(json_encode($data, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
        if ($before !== $after && (!$stored || self::decimalShape($before) !== self::decimalShape($after))) {
            throw new \JsonException();
        }
        return $data;
    }

    // Compare significant digits and powers of ten without rounding either token to a float.
    // Strings are already stripped. Keep integer tokens distinct from decimal and exponent forms.
    private static function decimalShape(string $structure): string
    {
        $shape = preg_replace_callback('~(-?)([0-9]+)(?:\.([0-9]+))?(?:[eE]([+-]?[0-9]+))?~',
            static function (array $parts): string {
                if (!isset($parts[3])) return $parts[0];
                $digits = ltrim($parts[2].$parts[3], '0');
                if ($digits === '') return $parts[1].'0e0';
                $significant = rtrim($digits, '0');
                $power = (int) ($parts[4] ?? 0) + strlen($digits) - strlen($significant) - strlen($parts[3]);
                return $parts[1].$significant.'e'.$power;
            }, $structure);
        if ($shape === null) throw new \JsonException();
        return $shape;
    }

    /** @param callable(\stdClass): array $edit Validates and edits the snapshot in place, returning its public projection. */
    public function editSettings(callable $edit): array
    {
        return $this->locked(function () use ($edit): array {
            $state = $this->settingsSnapshot();
            $result = $edit($state);
            $this->writeSnapshot($state);
            return $result;
        });
    }

    // Publish the typed snapshot while the caller holds the state lock.
    private function writeSnapshot(\stdClass $state): void
    {
        $json = json_encode($state, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)."\n";
        if (strlen($json) > 1048576) throw new \RuntimeException('extension_state_too_large');
        $this->replace($json);
    }

    // Keep the per-ID lock separate so settings can still be edited during migrations.
    public function withOperationLock(string $id, callable $operation): mixed
    {
        if (strlen($id) > 64 || preg_match(ExtensionManager::ID_PATTERN, $id) !== 1) {
            throw new \InvalidArgumentException('invalid_extension_id');
        }
        // A second flock in the same call stack would wait on itself.
        static $active = [];
        if (isset($active[$id])) throw new \LogicException('extension_operation_in_progress');
        $active[$id] = true;
        try {
            return $this->locked($operation, '.operation.'.$id);
        } finally {
            unset($active[$id]);
        }
    }

    // Serialize settings edits with ordinary extension state changes.
    private function locked(callable $operation, string $suffix = ''): mixed
    {
        $dir = dirname($this->file);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) throw new \RuntimeException('extension_state_unwritable');
        $lock = @fopen($this->file.$suffix.'.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) throw new \RuntimeException('extension_state_unwritable');
        try { return $operation(); }
        finally { flock($lock, LOCK_UN); fclose($lock); }
    }

    private function write(array $state): void
    {
        if (empty($state['uninstalled'])) unset($state['uninstalled']);
        $state['failures'] = (object) ($state['failures'] ?? []);
        $state['auto_disabled'] = (object) ($state['auto_disabled'] ?? []);
        $state['settings'] = (object) ($state['settings'] ?? []);
        if (($state['deferred_events'] ?? false) !== true) unset($state['deferred_events']);
        $json = json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
        $this->replace($json);
    }

    // Publish the encoded state through a temporary file in the same directory.
    private function replace(string $json): void
    {
        $temp = $this->file.'.'.bin2hex(random_bytes(4)).'.tmp';
        if (@file_put_contents($temp, $json, LOCK_EX) !== strlen($json) || !@rename($temp, $this->file)) {
            @unlink($temp);
            throw new \RuntimeException('extension_state_unwritable');
        }
    }
}
