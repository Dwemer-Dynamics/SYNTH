<?php

// Authorize opening a player-controlled exchange. No action queue, conversation or inventory write.
declare(strict_types=1);

namespace Synth\Managers\ActionsManager;

use Synth\Core\Entities\System\RuntimeContext;

final class PlayerExchange {
    // The client owns cancellation. Neither phase leaves a server ticket to replay or retire.
    public static function read(array $input): array {
        $keys = ['type', 'session_id', 'playthrough_id', 'context_request_id', 'generation', 'context_sequence',
            'opening', 'request_id', 'form_id', 'origin_plugin'];
        if (count($input) !== count($keys) || array_diff($keys, array_keys($input))
            || !in_array($input['type'], ['exchange.offer.v1', 'exchange.confirm.v1'], true)) {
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
        // Only canonical placed NPC references can be re-resolved safely by the existing game menu.
        if (!is_string($input['form_id']) || !preg_match('/^0x(?!FF|00000000|00000014)[A-F0-9]{8}$/D', $input['form_id'])
            || !is_string($input['origin_plugin']) || strlen($input['origin_plugin']) > 255
            || !preg_match('~^[^/\\\\:\x00-\x1f]+\.es[mpl]$~iD', $input['origin_plugin'])) {
            throw new \InvalidArgumentException();
        }
        if (!RuntimeContext::allowsExchange($input)) {
            throw new \DomainException();
        }
        return ['authorized' => true] + $input;
    }
}
