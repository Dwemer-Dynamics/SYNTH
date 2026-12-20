<?php

// Present saved connector names and quick slots without forwarding configuration to the menu.
declare(strict_types=1);

namespace Synth\Managers\ConfigManager;

use Synth\Core\Entities\System\NpcProfileRevision;
use Synth\Managers\CharacterManager\ChatModes;

final class NativeModels {
    /** Reuse the strict publication parser. All fields are scalars so duplicate keys change the comma count. */
    public static function parse(string $body): array {
        if (strlen($body) > 1024 || !str_starts_with(ltrim($body), '{')) {
            throw new \InvalidArgumentException();
        }
        $input = json_decode($body, true, 3, JSON_THROW_ON_ERROR);
        $owner = $input;
        $save = ($input['type'] ?? '') === 'settings.models.save.v1';
        if ($save) {
            if (!is_string($input['expected'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $input['expected'])
                || !is_string($input['field'] ?? null) || !preg_match('/^(?:speech|player|vision|life|slot|voice|primary|secondary|tertiary|fourth|fallback|second|third|mode[1-9][0-9]{0,9})$/D', $input['field'])) {
                throw new \InvalidArgumentException();
            }
            foreach (['profile', 'choice'] as $key) {
                if (!is_int($input[$key] ?? null) || $input[$key] < 0 || $input[$key] > 2147483647) {
                    throw new \InvalidArgumentException();
                }
            }
            if ($input['field'] === 'slot' && (!$input['profile'] || $input['choice'] > 4)) {
                throw new \InvalidArgumentException();
            }
            unset($owner['profile'], $owner['field'], $owner['choice'], $owner['expected']);
        }
        if ((!$save && ($input['type'] ?? '') !== 'settings.models.v1') || substr_count($body, ',') !== ($save ? 11 : 7)) {
            throw new \InvalidArgumentException();
        }
        NativeProfiles::parse(json_encode(['type' => 'settings.profiles.v1'] + $owner, JSON_THROW_ON_ERROR));
        return $input;
    }

    /** Compare the entire projected result before committing. No save can also enable a feature or reassign an NPC. */
    public static function exchange(array $input): array {
        $owner = $input;
        unset($owner['profile'], $owner['field'], $owner['choice'], $owner['expected']);
        $wanted = null;
        return NpcProfileRevision::modelSelection($owner, static function (array $rows, string $init, mixed $nonce, bool $after)
            use ($input, $owner, &$wanted): array {
            if (!$after && !isset($input['expected'])) {
                return [];
            }
            $values = self::project($rows);
            // Include row versions for changed-back values, the opening and the previous native request number.
            $stamp = hash('sha256', serialize(['models.v1', $nonce, $init, $owner['session_id'], $owner['generation'],
                $owner['playthrough_id'], $owner['context_request_id'], $owner['context_sequence'], $owner['opening'],
                $owner['request_id'] - ($after ? 0 : 1), $rows]));
            if (!$after && isset($input['expected'])) {
                if (!$nonce || !hash_equals($stamp, $input['expected'])) {
                    throw new \DomainException();
                }
                $wanted = $values;
                return ['change' => self::select($wanted, $input, $rows['modes'])];
            }
            if ($wanted !== null && $values !== $wanted) {
                throw new \DomainException();
            }
            $reply = $owner + ['ok' => true, 'edit' => $stamp, 'values' => $values];
            if (strlen(json_encode($reply, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) > 524286) {
                throw new \DomainException();
            }
            return $reply;
        });
    }

    /** Only allow the exact group, field and catalog entry in the fresh snapshot. Zero means unset. */
    private static function select(array &$values, array $input, array $modes): array {
        $id = $input['profile'];
        $key = $input['field'];
        $choice = $input['choice'];
        $index = array_search($id, array_column($values['groups'], 'id'), true);
        if ($index === false || !isset($values['groups'][$index]['fields'][$key])
            || $values['groups'][$index]['fields'][$key] === $choice) {
            throw new \DomainException();
        }
        $mode = null;
        if (str_starts_with($key, 'mode')) {
            foreach ($modes as $item) {
                if ('mode' . $item['id'] === $key) {
                    $mode = $item;
                }
            }
        }
        if ($key === 'slot') {
            if ($choice > 4 || ($choice && in_array($choice, array_column(array_column($values['groups'], 'fields'), 'slot'), true))) {
                throw new \DomainException();
            }
        } else {
            $kind = match ($key) {
                'player', 'voice' => 'tts', 'vision' => 'itt', 'speech' => 'stt', default => 'llm',
            };
            if ((!$choice && $key === 'primary') || ($choice && !in_array($choice, array_column($values[$kind], 0), true))) {
                throw new \DomainException();
            }
        }
        $values['groups'][$index]['fields'][$key] = $choice;
        return [$id, $key, $choice, $mode];
    }

    /** Send only bounded labels, numeric choices and the fallback switch state. Never substitute endpoint text for a label. */
    private static function project(array $rows): array {
        $values = [];
        foreach (['llm', 'tts', 'itt', 'stt'] as $kind) {
            if (count($rows[$kind]) > 200) {
                throw new \DomainException();
            }
            $values[$kind] = [];
            foreach ($rows[$kind] as $row) {
                if ($kind !== 'llm' || ChatModes::eligible($row, null)) {
                    $values[$kind][] = [(int) $row['id'], (string) $row['label']];
                }
            }
        }
        if (count($rows['modes']) > 8 || count($rows['profiles']) > 256) {
            throw new \DomainException();
        }
        $settings = array_column($rows['settings'], 'config_value', 'config_key');
        $global = ['speech' => (int) ($settings['GLOBAL_STT_CONNECTOR_ID'] ?? 0),
            'player' => (int) ($settings['tts_connector_id'] ?? 0), 'vision' => (int) ($settings['GLOBAL_ITT_CONNECTOR_ID'] ?? 0),
            'life' => (int) ($settings['BGL_LIFE_CONNECTOR'] ?? 0)];
        $values['modes'] = [];
        foreach ($rows['modes'] as $mode) {
            if (!ChatModes::validKey($mode['mode_key'])) {
                throw new \DomainException();
            }
            $global['mode' . $mode['id']] = (int) $mode['connector_id'];
            $values['modes'][] = [(int) $mode['id'], (string) $mode['label'], $mode['mode_key'] === 'standard'];
        }
        $values['groups'] = [['id' => 0, 'label' => 'Global', 'enabled' => false, 'fields' => $global]];
        foreach ($rows['profiles'] as $row) {
            $fields = ['slot' => (int) $row['slot'], 'voice' => (int) $row['tts_connector_id'], 'vision' => (int) $row['vision'],
                'primary' => (int) $row['llm_primary_id'], 'secondary' => (int) $row['llm_secondary_id'],
                'tertiary' => (int) $row['llm_tertiary_id'], 'fourth' => (int) $row['llm_quaternary_id'],
                'fallback' => (int) $row['llm_fallback_id'], 'second' => (int) $row['second'], 'third' => (int) $row['third']];
            $overrides = json_decode($row['overrides'] ?? '{}', true, 4, JSON_THROW_ON_ERROR);
            foreach ($rows['modes'] as $mode) {
                $fields['mode' . $mode['id']] = (int) ($overrides['CHAT_MODE_CONNECTOR_' . $mode['mode_key']] ?? 0);
            }
            $values['groups'][] = ['id' => (int) $row['id'], 'label' => (string) $row['label'],
                'enabled' => filter_var($row['enabled'], FILTER_VALIDATE_BOOLEAN), 'fields' => $fields];
        }
        return $values;
    }
}
