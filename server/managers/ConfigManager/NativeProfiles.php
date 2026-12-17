<?php

// Read the target and slotted profiles without exposing connector configuration.
declare(strict_types=1);

namespace Synth\Managers\ConfigManager;

use Synth\Core\Entities\System\RuntimeContext;

final class NativeProfiles {
    /** Reject malformed owners before bootstrap. No allowed scalar contains a comma, so duplicates cannot hide. */
    public static function parse(string $body): array {
        if (strlen($body) > 1024 || !str_starts_with(ltrim($body), '{')) {
            throw new \InvalidArgumentException();
        }
        $input = json_decode($body, true, 4, JSON_THROW_ON_ERROR);
        $keys = array_keys($input);
        sort($keys);
        $save = ($input['type'] ?? '') === 'settings.profiles.save.v1';
        if ($save) {
            if (!is_bool($input['memory'] ?? null) || !is_string($input['expected'] ?? null)
                || !preg_match('/^[a-f0-9]{64}$/D', $input['expected'])) {
                throw new \InvalidArgumentException();
            }
            $keys = array_values(array_diff($keys, ['memory', 'expected']));
        }
        if (substr_count($body, ',') !== ($save ? 9 : 7)
            || $keys !== ['context_request_id', 'context_sequence', 'generation', 'opening', 'playthrough_id',
            'request_id', 'session_id', 'type'] || (!$save && $input['type'] !== 'settings.profiles.v1')) {
            throw new \InvalidArgumentException();
        }
        foreach (['session_id', 'playthrough_id', 'context_request_id'] as $key) {
            if (!is_string($input[$key]) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/D', $input[$key])) {
                throw new \InvalidArgumentException();
            }
        }
        foreach (['generation', 'context_sequence', 'opening', 'request_id'] as $key) {
            if (!is_int($input[$key]) || $input[$key] < 1 || $input[$key] > 9007199254740991) {
                throw new \InvalidArgumentException();
            }
        }
        return $input;
    }

    /** Bind the read to the acknowledged flat context. Check again before releasing the snapshot. */
    public static function read(array $input, bool $management = false): array {
        $save = $input['type'] === 'settings.profiles.save.v1';
        if (!$management && $save) {
            throw new \DomainException();
        }
        if (!RuntimeContext::canReadGlobals($input)) {
            throw new \DomainException();
        }

        $values = \Synth\Core\Entities\System\NpcProfileRevision::inspectProfiles($input + ['management' => $management]);
        unset($input['expected'], $input['memory']);
        if (isset($values['edit'])) {
            $input['edit'] = $values['edit'];
        }
        unset($values['edit']);
        $control = ConfigManager::shared()->getMany('conf', ['synth_profile_model', 'synth_chat_mode']);
        $slot = $control['synth_profile_model'] ?? '1';
        $values['slot'] = in_array($slot, ['1', '2', '3', '4'], true) ? (int) $slot : 1;
        $values['mode'] = match ($control['synth_chat_mode'] ?? '') {
            '' => 'slots', 'rotate' => 'rotate', default => 'named',
        };
        if (!RuntimeContext::canReadGlobals($input)) {
            throw new \DomainException();
        }
        return $input + ['ok' => true, 'values' => $values,
            'revision' => hash('sha256', json_encode($values, JSON_THROW_ON_ERROR))];
    }
}
