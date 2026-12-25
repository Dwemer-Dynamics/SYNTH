<?php

/**
 * Imported gestures: animation packs for Fallout 4. One CSV holds one mod's rows under the standard header, where `mod`
 * is the plugin file, `animation` the IDLE record's FormID inside it (eight hex digits, load order byte 00) and `category`
 * a GestureCatalog cue. Nothing is stored unless every row is valid and the running game says an NPC can play it
 * (GameRpc\GestureCheck). Stock gestures are not rows here, so an import never changes them.
 */
declare(strict_types=1);

namespace Synth\Managers\DialogueManager;

use Synth\Core\DbManager\Editor\EditError;
use Synth\Core\Entities\System\GestureClip;
use Synth\Managers\GameRpc\GestureCheck;

final class GesturePack
{
    private const HEADER = ['id', 'name', 'category', 'mod', 'animation', 'gender', 'enabled'];
    private const PRESETS = __DIR__ . '/../../resources/gestures/';
    public const MAX_BYTES = 98304;
    private const PROBLEMS = [
        'plugin_missing' => 'the game has not loaded this plugin',
        'record_missing' => 'the plugin has no such record',
        'not_idle' => 'the record is not an idle animation',
        'not_playable' => 'NPCs cannot play this idle on its own',
    ];

    /** @return list<string> the shipped CSV files; only these names can be asked for */
    public static function presets(): array
    {
        return array_map('basename', glob(self::PRESETS . '*.csv') ?: []);
    }

    /** One action of POST edit/gesture-variants/packs. @return array<string, mixed> */
    public static function transfer(array $body, ?GestureCheck $check = null): array
    {
        $value = $body['value'] ?? null;
        if (!is_string($value) || count($body) !== 2) throw EditError::invalid('Choose one animation pack.');
        $db = \Synth\Bootstrap::db();
        switch ($body['action'] ?? null) {
            case 'preview':
                $rows = self::parse($value);
                $existing = array_column(GestureClip::all($db), null, 'id');
                $mod = reset($rows)['mod'];
                $removed = [];
                foreach ($existing as $id => $clip) {
                    if ($clip['mod'] === $mod && !isset($rows[$id])) {
                        $removed[] = ['id' => $clip['id'], 'name' => $clip['name'], 'category' => $clip['category']];
                    }
                }
                foreach ($rows as $id => $row) {
                    if (isset($existing[$id]) && $existing[$id]['mod'] !== $row['mod']) {
                        throw EditError::conflict('An animation ID already belongs to another mod.');
                    }
                    $rows[$id]['update'] = isset($existing[$id]);
                    $rows[$id]['enabled'] = $existing[$id]['enabled'] ?? $row['enabled'];
                }
                self::requirePlayable($rows, $check);
                // Import replaces this mod's clips, so list the ones it would remove too.
                return ['rows' => array_values($rows), 'removed' => $removed];
            case 'preset':
                if (!in_array($value, self::presets(), true)) throw EditError::notFound('Unknown preset.');
                return ['csv' => file_get_contents(self::PRESETS . $value)];
            case 'import':
                $rows = self::parse($value);
                self::requirePlayable($rows, $check);
                GestureClip::import($db, $rows);
                return ['count' => count($rows)];
            case 'remove':
                if (GestureClip::removePack($db, $value) === 0) throw EditError::notFound('No imported mod has this name.');
                return ['removed' => $value];
            case 'export':
                $rows = array_filter(GestureClip::all($db), static fn (array $row): bool => $row['mod'] === $value);
                if (!$rows) throw EditError::notFound('No imported mod has this name.');
                // Stored fields passed parse(): only a name can hold a comma, and none can hold a quote.
                $lines = [implode(',', self::HEADER)];
                foreach ($rows as $row) {
                    $row['enabled'] = $row['enabled'] ? 'true' : 'false';
                    $lines[] = implode(',', array_map(static fn (string $key): string => str_contains($row[$key], ',')
                        ? '"' . $row[$key] . '"' : $row[$key], self::HEADER));
                }
                return ['csv' => implode("\n", $lines) . "\n"];
            default:
                throw EditError::invalid('Unknown animation pack action.');
        }
    }

    /**
     * The whole file or an error; nothing is read from the game or the database.
     * @return array<string, array{id:string,name:string,category:string,mod:string,animation:string,gender:string,enabled:bool}>
     */
    public static function parse(string $csv): array
    {
        if (strlen($csv) > self::MAX_BYTES) throw EditError::invalid('The file is larger than 96 KiB.');
        $lines = preg_split('/\r\n?|\n/', rtrim($csv, "\r\n"));
        $header = preg_replace('/^\xEF\xBB\xBF/', '', array_shift($lines));
        if (str_getcsv($header, ',', '"', '') !== self::HEADER || !$lines || count($lines) > 128) {
            throw EditError::invalid('Use the preset header and 1 to 128 animations per file.');
        }
        $rows = [];
        $mod = null;
        foreach ($lines as $index => $line) {
            $fields = str_getcsv($line, ',', '"', '');
            $row = count($fields) === count(self::HEADER) ? array_combine(self::HEADER, $fields) : null;
            $mod ??= $row['mod'] ?? null;
            if (!$row || !preg_match('/^[A-Za-z][A-Za-z0-9_]{0,57}$/D', $row['id']) || isset($rows[$row['id']])
                || !preg_match("/^[A-Za-z0-9][A-Za-z0-9 _.,'()&-]{0,79}$/D", $row['name']) || $row['mod'] !== $mod
                || !in_array($row['gender'], ['any', 'male', 'female'], true)
                || !in_array($row['enabled'], ['true', 'false'], true)) {
                throw EditError::invalid('Invalid or duplicate animation on line ' . ($index + 2) . '. Use one mod per file.');
            }
            $at = ' on line ' . ($index + 2) . '. ';
            if (!GestureCatalog::isCue($row['category'])) {
                throw EditError::invalid('Unknown category' . $at . 'Use one of: ' . implode(', ', GestureCatalog::cues()) . '.');
            }
            if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9 ._-]{0,118}\.(?:esm|esp|esl)$/D', $row['mod'])) {
                throw EditError::invalid('Invalid mod' . $at . 'Use the plugin file name, such as DLCworkshop03.esm.');
            }
            // A light plugin has only 12 bits of FormID.
            if (!preg_match(str_ends_with($row['mod'], '.esl') ? '/^00000(?!000)[0-9A-F]{3}$/D' : '/^00(?!000000)[0-9A-F]{6}$/D', $row['animation'])) {
                throw EditError::invalid('Invalid animation' . $at . 'Use the idle record\'s FormID with 00 as its first two digits, such as 00005E21.');
            }
            if (GestureCatalog::isStock($row['mod'], self::formId($row))) {
                throw EditError::conflict('Stock animation' . $at . 'Stock animations stay unchanged; use their switch instead.');
            }
            $row['enabled'] = $row['enabled'] === 'true';
            $rows[$row['id']] = $row;
        }

        return $rows;
    }

    /** The record as the game reads it: its FormID without the load order byte. */
    public static function formId(array $row): string
    {
        return '0x' . substr($row['animation'], 2);
    }

    /** Refuses the whole file unless the running game can play every row. */
    private static function requirePlayable(array $rows, ?GestureCheck $check): void
    {
        $states = ($check ?? GestureCheck::live())->states(reset($rows)['mod'], array_values(array_map(self::formId(...), $rows)));
        $bad = [];
        foreach ($rows as $row) {
            $state = $states[self::formId($row)] ?? 'not_playable';
            if ($state !== 'ok') $bad[] = $row['id'] . ': ' . self::PROBLEMS[$state];
        }
        if ($bad) {
            throw EditError::conflict('The game cannot play ' . count($bad) . ' of ' . count($rows) . ' animations. '
                . implode('; ', array_slice($bad, 0, 3)) . (count($bad) > 3 ? '; and more.' : '.'));
        }
    }
}
