<?php

// Authorize wheel reads and record one selected transfer per acknowledged publication.
declare(strict_types=1);

namespace Synth\Managers\ActionsManager;

use Synth\Core\Entities\System\RuntimeContext;

final class PlayerExchange {
    // Only an explicit Give can claim a transfer. Comparison remains read-only.
    public static function read(array $input): array {
        $keys = ['type', 'session_id', 'playthrough_id', 'context_request_id', 'generation', 'context_sequence',
            'opening', 'request_id', 'form_id', 'origin_plugin'];
        $type = $input['type'] ?? '';
        $terminal = $type === 'interact.receipt.v1';
        $give = $terminal || $type === 'interact.give.v1';
        $compare = $give || $type === 'interact.compare.v1';
        if ($give) {
            array_push($keys, 'recipient_before', 'recipient_teammate');
            $before = $input['recipient_before'] ?? null;
            if (!is_bool($input['recipient_teammate'] ?? null) || !is_int($before) || $before < 0 || $before > 1099511627776) {
                throw new \InvalidArgumentException();
            }
        }
        if ($terminal) {
            array_push($keys, 'verified', 'donor_after', 'recipient_after');
        }
        if ($compare) {
            array_push($keys, 'item', 'plugin', 'quantity', 'stack_base', 'unique_id', 'lifetime', 'amount');
        }
        if (count($input) !== count($keys) || array_diff($keys, array_keys($input))
            || (!$give && !in_array($input['type'], ['exchange.offer.v1', 'exchange.confirm.v1', 'interact.offer.v1', 'interact.compare.v1'], true))) {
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
        // A comparison never grants mutation. Echo the private client binding only after checking the publication.
        if ($compare) {
            foreach (['quantity' => 2147483647, 'stack_base' => 4294967295, 'unique_id' => 65535,
                'lifetime' => 9007199254740991, 'amount' => 1000000] as $key => $limit) {
                if (!is_int($input[$key]) || $input[$key] < 1 || $input[$key] > $limit) {
                    throw new \InvalidArgumentException();
                }
            }
            if ($input['amount'] > $input['quantity'] || !is_string($input['item'])
                || !preg_match('/^0x(?!FF|00000000|0000000F)[A-F0-9]{8}$/D', $input['item'])
                || !is_string($input['plugin']) || strlen($input['plugin']) > 255
                || !preg_match('~^[^/\\\\:\x00-\x1f]+\.es[mpl]$~iD', $input['plugin'])) {
                throw new \InvalidArgumentException();
            }
        }
        if ($terminal) {
            foreach (['donor_after', 'recipient_after'] as $key) {
                if (!is_int($input[$key]) || $input[$key] < 0 || $input[$key] > 1099511627776) {
                    throw new \InvalidArgumentException();
                }
            }
            if (!is_bool($input['verified']) || ($input['verified'] &&
                ($input['donor_after'] !== $input['quantity'] - $input['amount']
                || $input['recipient_after'] !== $input['recipient_before'] + $input['amount']))) {
                throw new \InvalidArgumentException();
            }
        }
        // Interact Option off turns down the wheel's Interact offer, Compare and Give. A receipt still records a finished give.
        if (str_starts_with($type, 'interact.') && !$terminal
            && \Synth\Managers\ConfigManager\ConfigManager::shared()->effective('INTERACT_ENABLED') === false) {
            throw new \DomainException();
        }
        if (str_starts_with($type, 'interact.') && !$terminal && !\Synth\Managers\InteractManager\PlayerAction::inReach(
            $input['session_id'], $input['generation'], $input['context_sequence'])) {
            throw new \DomainException();
        }
        if ($give) {
            RuntimeContext::recordInteract($input, $terminal);
        } elseif (!RuntimeContext::allowsExchange($input)) {
            throw new \DomainException();
        }
        return ['authorized' => true] + $input;
    }
}
