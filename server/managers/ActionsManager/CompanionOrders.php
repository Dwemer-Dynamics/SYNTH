<?php

/**
 * Follow, Stop Following, Take a Seat and Set Pace companion orders.
 *
 * The server only names the order and binds it to the exact NPC reply line it rides on; the game
 * applies it through owned packages and reports a bounded physical receipt. The model never names
 * a target, a place or a seat. Set Pace names one closed pace (walk, jog, run, default) and is
 * offered only while the captured NPC holds a SYNTH Follow order. See README.md.
 */
declare(strict_types=1);

namespace Synth\Managers\ActionsManager;

require_once dirname(__DIR__, 2).'/managers/ActionsManager/Native/synth_wait_actions.php';

final class CompanionOrders
{
    /** Server action code => wire action name. */
    public const CODES = ['FollowPlayer' => 'follow_player', 'StopFollowing' => 'stop_following', 'TakeASeat' => 'take_a_seat',
        'SetPace' => 'set_pace'];

    /** Set Pace's closed argument; default is the Follow package's own pace. */
    public const PACES = ['walk', 'jog', 'run', 'default'];

    /** The detail prefixes of a pace the game did not set. */
    public const PACE_REFUSALS = ['no_follow_order', 'unchanged', 'records_missing'];

    // Returns the server action codes of the orders.
    public static function codes(): array
    {
        return array_keys(self::CODES);
    }

    // Owned flat player text/audio input only; autonomous, narrator and VR turns never issue an order. Set Pace also
    // needs the captured NPC to hold a SYNTH Follow order.
    public static function supported(array $event, string $code): bool
    {
        $name = self::CODES[$code] ?? null;
        return $name !== null && ($event['protocol_version'] ?? 1) === 2
            && ($event['runtime_variant'] ?? '') === 'flat'
            && in_array($event['type'] ?? '', ['input_text', 'input_audio'], true)
            && in_array($event['payload']['control']['mode'] ?? 'STANDARD', ['STANDARD', 'WHISPER', 'CLOSE', 'SHOUT'], true)
            && count(array_diff(['dialogue.turn_ownership', 'action.order_verified', 'action.' . $name], $event['capabilities'] ?? [])) === 0
            && ($code !== 'SetPace' || self::holdsFollowOrder($event));
    }

    // True when this session's newest order receipt for the captured NPC is an applied Follow. A load starts a new
    // session (the game clears every order then), and a later Stop or Sit receipt ends the Follow; Set Pace receipts
    // do not count. The game still checks its own order and answers no_follow_order when the Follow ended on its own.
    private static function holdsFollowOrder(array $event): bool
    {
        static $held = null; // [request key, answer] of the last request only.
        $db = \Synth\Bootstrap::db() ?? null;
        if (!$db || !function_exists('synth_protocol_current_context') || !function_exists('synth_protocol_response_actor_identity')) return false;
        $key = strval($event['session_id'] ?? '') . '|' . strval($event['request_id'] ?? '');
        if (($held[0] ?? null) === $key) return $held[1];
        $context = synth_protocol_current_context($db, $event);
        $actor = $context ? synth_protocol_response_actor_identity($db, $event, $context) : null;
        $name = is_array($actor) ? trim(strval($actor['display_name'] ?? '')) : '';
        $result = false;
        if ($name !== '' && strval($event['session_id'] ?? '') !== '') {
            try {
                $rows = \Synth\Core\DbManager\Dao\ActionReceiptDao::current($db)
                    ->recentFor(strval($event['session_id']), $name, '1970-01-01T00:00:00Z', 64);
            } catch (\Throwable) {
                $rows = [];
            }
            foreach ($rows as $row) {
                if (!in_array($row['action'] ?? '', ['FollowPlayer', 'StopFollowing', 'TakeASeat'], true)) continue;
                $result = $row['action'] === 'FollowPlayer' && ($row['outcome'] ?? '') === 'applied';
                break;
            }
        }
        $held = [$key, $result];
        return $result;
    }

    // The closed pace word, or null for anything else.
    public static function pace($value): ?string
    {
        $value = is_string($value) ? strtolower(trim($value)) : null;
        return $value !== null && in_array($value, self::PACES, true) ? $value : null;
    }

    // Set Pace's legacy action line: one pace word in its target slot and no other argument.
    public static function legacyPace(array $line): ?string
    {
        $metadata = $line['metadata'] ?? [];
        if (!is_array($metadata)) return null;
        foreach ([$line, $metadata] as $part) {
            foreach (['item', 'amount', 'location', 'message', 'instruction', 'speed'] as $key)
                if (array_key_exists($key, $part) && $part[$key] !== '') return null;
            if (array_key_exists('arguments', $part)) return null;
        }
        $target = $line['target'] ?? $metadata['target'] ?? null;
        if (array_key_exists('target', $line) && array_key_exists('target', $metadata) && $line['target'] !== $metadata['target']) return null;
        return self::pace($target);
    }

    // True when an emitted or recorded action is one of the orders.
    public static function isIntent(array $action): bool
    {
        return in_array($action['name'] ?? '', self::CODES, true)
            || in_array($action['server_code'] ?? '', self::codes(), true)
            || in_array(substr(strval($action['capability'] ?? ''), 7), self::CODES, true);
    }

    // Records each NPC dialogue line as it is encoded, so an order can name the exact reply it belongs to.
    public static function noteReplyLine(array $line): void
    {
        $speaker = $line['payload']['speaker'] ?? null;
        $key = is_array($speaker) ? synth_wait_actor_key($speaker) : null;
        if ($key === null || !is_string($line['line_id'] ?? null) || !is_string($line['request_id'] ?? null)) return;
        $notes = \Synth\Bootstrap::config('SYNTH_ORDER_REPLY_LINES') ?? [];
        $notes[] = ['request_id' => $line['request_id'], 'line_id' => $line['line_id'], 'actor' => $key];
        \Synth\Bootstrap::set('SYNTH_ORDER_REPLY_LINES', array_slice($notes, -64));
    }

    // The first reply line of this actor in this request; one order per request, so a second order is refused.
    public static function claimReplyLine(string $requestId, array $actor): ?string
    {
        $key = synth_wait_actor_key($actor);
        if ($key === null || !empty(\Synth\Bootstrap::config('SYNTH_ORDER_ISSUED')[$requestId])) return null;
        foreach (\Synth\Bootstrap::config('SYNTH_ORDER_REPLY_LINES') ?? [] as $note) {
            if ($note['request_id'] === $requestId && $note['actor'] === $key) {
                \Synth\Bootstrap::setAt('SYNTH_ORDER_ISSUED', $requestId, true);
                return $note['line_id'];
            }
        }
        return null;
    }

    // The order addresses only the captured NPC the player spoke to: no target, never the player, and no arguments
    // except Set Pace's one closed pace.
    public static function validate($db, array $event, array $action): void
    {
        $code = array_search($action['name'] ?? '', self::CODES, true);
        $arguments = ($action['arguments'] ?? null) instanceof \stdClass ? get_object_vars($action['arguments']) : null;
        if (!is_string($code) || !self::supported($event, $code)
            || ($action['capability'] ?? '') !== 'action.' . $action['name']
            || (isset($action['server_code']) && $action['server_code'] !== $code)
            || array_key_exists('target', $action)
            || $arguments === null
            || ($code === 'SetPace' ? array_keys($arguments) !== ['pace'] || self::pace($arguments['pace']) !== $arguments['pace'] : $arguments !== [])
            || !is_string($action['reply_line_id'] ?? null)
            || preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/D', $action['reply_line_id']) !== 1
            || !is_array($action['actor'] ?? null)) throw new \DomainException('invalid_order_intent');
        $context = synth_protocol_current_context($db, $event);
        $actor = $context ? synth_protocol_response_actor_identity($db, $event, $context) : null;
        if (!is_array($actor) || strcasecmp($actor['form_id'] ?? '', '0x00000014') === 0
            || synth_protocol_canonical_json($action['actor']) !== synth_protocol_canonical_json($actor)) throw new \DomainException('order_actor_not_owned');
    }

    // A terminal status alone is not a physical observation. The detail must be the bounded owned receipt for
    // this exact action, actor and reply line, and its flags must agree with the order.
    public static function resultObservation(array $event, string $name, array $actor, ?string $replyLineId): ?array
    {
        if (!in_array($name, self::CODES, true)) throw new \DomainException('invalid_order_observation');
        $result = $event['payload']['result'] ?? [];
        if (($result['status'] ?? '') !== 'succeeded' || !in_array('action.order_verified', $event['capabilities'] ?? [], true)) return null;
        $detail = $result['detail'] ?? null;
        try {
            $proof = is_string($detail) && strlen($detail) <= 1024 && !str_contains($detail, "\0")
                ? json_decode($detail, true, 8, JSON_THROW_ON_ERROR) : null;
        } catch (\JsonException) {
            $proof = null;
        }
        $keys = ['schema', 'action_id', 'action', 'actor', 'reply_line_id', 'following', 'seated', 'released', 'owned_package', 'seat', 'reload_policy'];
        if ($name === 'set_pace') $keys[] = 'pace'; // Set Pace alone reports the pace the follow package now has.
        if (!is_array($proof) || array_is_list($proof) || array_diff(array_keys($proof), $keys) || count($proof) !== count($keys)
            || ($proof['schema'] ?? '') !== 'synth.action.order.result.v1'
            || ($proof['action_id'] ?? null) !== ($result['action_id'] ?? null) || ($proof['action'] ?? null) !== $name
            || synth_wait_actor_key($proof['actor'] ?? null) === null || synth_wait_actor_key($proof['actor']) !== synth_wait_actor_key($actor)
            || !is_string($proof['reply_line_id'] ?? null) || preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/D', $proof['reply_line_id']) !== 1
            || ($replyLineId !== null && $proof['reply_line_id'] !== $replyLineId)
            || !is_bool($proof['following']) || !is_bool($proof['seated']) || !is_bool($proof['released'])
            || ($proof['reload_policy'] ?? null) !== 'release_owned_order') throw new \DomainException('invalid_order_observation');
        $package = self::formValue($proof['owned_package'] ?? null);
        $seat = self::formValue($proof['seat'] ?? null);
        $held = $name !== 'stop_following';
        if ($package === null || $seat === null || ($held ? $package === 0 : $package !== 0)
            || (in_array($name, ['follow_player', 'set_pace'], true) && (!$proof['following'] || $proof['seated'] || $proof['released'] || $seat !== 0))
            || ($name === 'set_pace' && self::pace($proof['pace'] ?? null) !== ($proof['pace'] ?? null))
            || ($name === 'take_a_seat' && ($proof['following'] || !$proof['seated'] || $proof['released'] || $seat === 0))
            || ($name === 'stop_following' && ($proof['following'] || $proof['seated'] || !$proof['released'] || $seat !== 0)))
            throw new \DomainException('invalid_order_observation');
        return $proof;
    }

    // Any well-formed 0xXXXXXXXX form, including zero; ownership of the order package is the game's to prove.
    // Parses a 0xXXXXXXXX form value, or null when malformed.
    public static function formValue($value): ?int
    {
        return is_string($value) && preg_match('/^0x[0-9a-f]{8}$/Di', $value) === 1 ? (int) hexdec(substr($value, 2)) : null;
    }

    // Builds the text the NPC and history see for an order result. Set Pace reads its pace from the verified receipt,
    // or the refusal from the game's detail prefix.
    public static function resultMessage(string $name, string $display, string $status, bool $verified, ?string $pace = null, ?string $refusal = null): string
    {
        if ($name === 'set_pace' && $status !== 'succeeded' && $refusal !== null) {
            return match ($refusal) {
                'no_follow_order' => $display . ' is not following the player on an order, so the pace did not change.',
                'unchanged' => $display . ' already follows at that pace.',
                default => $display . '\'s pace did not change: the game is missing the updated SYNTH records.',
            };
        }
        if ($status !== 'succeeded' || !$verified) {
            return $display . ' could not be confirmed on this order (' . $status . '); do not assume it took effect.';
        }
        return match ($name) {
            'follow_player' => $display . ' is following the player now.',
            'set_pace' => $pace === 'default' ? $display . ' follows at the usual pace again.' : $display . ' now follows the player at a ' . $pace . '.',
            'take_a_seat' => $display . ' sat down.',
            default => $display . ' stopped following the player. Any native follower role is unchanged.',
        };
    }

    // The result text the NPC and history see, from the recorded intent's actor. An unverifiable receipt is
    // reported as unconfirmed rather than as success; it never raises into the result path.
    public static function boundResultDetail(array $event, array $row): string
    {
        $name = in_array($row['action_name'], self::CODES, true) ? $row['action_name'] : (self::CODES[$row['action_name']] ?? '');
        $actor = ['form_id' => $row['actor_form_id'] ?? '', 'origin_plugin' => $row['actor_plugin'] ?? '', 'playthrough_id' => $row['actor_playthrough'] ?? ''];
        $display = trim(strval($row['actor_name'] ?? '')) !== '' ? trim($row['actor_name']) : 'The addressed NPC';
        $status = strval($event['payload']['result']['status'] ?? 'failed');
        $proof = null;
        try {
            $proof = $name !== '' ? self::resultObservation($event, $name, $actor, null) : null;
        } catch (\DomainException) {
            $proof = null;
        }
        $detail = strval($event['payload']['result']['detail'] ?? '');
        $refusal = null;
        foreach (self::PACE_REFUSALS as $code) if (str_starts_with($detail, $code . ':')) $refusal = $code;
        return self::resultMessage($name, $display, $status, $proof !== null, $proof['pace'] ?? null, $refusal);
    }
}
