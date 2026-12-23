<?php

// Accept positive faction evidence from a still-current native scan.

declare(strict_types=1);

namespace Synth\Managers\FactionManager;

use DomainException;
use Synth\Core\Entities\System\FactionExport as ExportAlias;

final class FactionExport {
    // A batch is atomic. No page or scan status confers removal authority.
    public static function store(string $session, int $generation, string $lane, string $initHash, array $records): int {
        if (!preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,127}\z/', $session) || $generation < 1
            || !in_array($lane, ['flat', 'vr'], true) || !preg_match('/\A[a-f0-9]{64}\z/', $initHash)
            || !array_is_list($records) || !$records || count($records) > 200) {
            throw new DomainException('invalid_faction_capture');
        }
        return ExportAlias::storeExport($session, $generation, $lane, $initHash,
            static function (array $plugins) use ($records, $lane): array {
                $owners = self::owners($plugins, $lane);
                $rows = [];
                foreach ($records as $record) {
                    $owner = $record['plugin'] ?? null;
                    $id = $record['formid'] ?? null;
                    $local = $record['local_formid'] ?? null;
                    $name = $record['game_name'] ?? null;
                    $editor = $record['editor_id'] ?? null;
                    if (!is_array($record) || count($record) !== 5 || !is_string($owner)
                        || !isset($owners[strtolower($owner)]) || !is_string($id)
                        || !preg_match('/\A[A-F0-9]{8}\z/', $id)
                        || !is_string($name) || strlen($name) > 255 || !preg_match('/\A[^\p{Cc}\p{Cf}]*\z/u', $name)
                        || !is_string($editor) || !preg_match('/\A[!-~]{0,255}\z/', $editor)) {
                        throw new DomainException('invalid_faction_record');
                    }
                    $plugin = strtolower($owner);
                    $prefix = $owners[$plugin];
                    // Check the runtime map key as well as the copied PluginForm.
                    if (!str_starts_with($id, $prefix) || $local === '00000000'
                        || $local !== str_pad(substr($id, strlen($prefix)), 8, '0', STR_PAD_LEFT)
                        || isset($rows[$id])) {
                        throw new DomainException('invalid_faction_identity');
                    }
                    $rows[$id] = ['plugin' => $plugin, 'local_formid' => $local,
                        'game_name' => trim($name), 'editor_id' => $editor];
                }
                return array_values($rows);
            });
    }

    // Recheck the admitted manifest as a whole. A collision invalidates both possible owners.
    private static function owners(array $plugins, string $lane): array {
        $owners = [];
        $slots = [];
        if (!array_is_list($plugins) || count($plugins) > 512) {
            throw new DomainException('invalid_faction_manifest');
        }
        foreach ($plugins as $entry) {
            $plugin = $entry['plugin_name'] ?? null;
            $light = $entry['is_light'] ?? null;
            $index = $entry['compile_index'] ?? null;
            $slot = $light ? ($entry['small_file_compile_index'] ?? null) : $index;
            if (!is_string($plugin) || strlen($plugin) > 255
                || !preg_match('~\A[^/\\\\|\p{Cc}]+\.(?:esp|esm|esl)\z~iu', $plugin)
                || !is_bool($light) || !is_int($slot) || $slot < 0 || ($entry['partial_index'] ?? null) !== $slot
                || ($light ? $lane !== 'flat' || $index !== 254 || $slot > 4095 : $slot > 253)) {
                throw new DomainException('invalid_faction_manifest');
            }
            $plugin = strtolower($plugin);
            $prefix = sprintf($light ? 'FE%03X' : '%02X', $slot);
            if (($entry['formid_prefix'] ?? null) !== $prefix || ($prefix === '00') !== ($plugin === 'fallout4.esm')
                || isset($owners[$plugin]) || isset($slots[$prefix])) {
                throw new DomainException('ambiguous_faction_manifest');
            }
            $owners[$plugin] = $prefix;
            $slots[$prefix] = true;
        }
        if (!isset($slots['00'])) {
            throw new DomainException('missing_faction_base');
        }
        return $owners;
    }
}
