<?php

/**
 * "Follow Nick": the addressed NPC follows one other named actor near it (CHIM 4 FollowActorAction, catalogue code Follow).
 *
 * The model names the actor in the Follow target slot. The server resolves that name to exactly one captured actor, as
 * Move To does; an ambiguous or unknown name sends nothing. The player is not a target here: response.php sends Follow
 * Player instead. The order rides the NPC's own first reply line like the other companion orders, and the game
 * checks again that the actor is alive, loaded and within 1024 units in the NPC's cell or worldspace. It rides
 * [Actions] CompanionOrders: nothing is offered until the client advertises action.follow. See docs/COMPANION-ORDERS.md.
 */
declare(strict_types=1);

namespace Synth\Managers\ActionsManager;

require_once dirname(__DIR__, 2).'/managers/ActionsManager/Native/synth_wait_actions.php';

final class FollowActorOrder
{
    /** Server action code, wire action name and capability. */
    public const CODE = 'Follow';
    public const NAME = 'follow';
    public const CAPABILITY = 'action.follow';

    /** The detail prefixes of a Follow the game refused. */
    public const REFUSALS = ['target_unavailable', 'records_missing'];

    // Owned player text/audio input only, like the other companion orders; autonomous and narrator turns never
    // issue it.
    public static function supported(array $event): bool
    {
        if (CompanionOrders::withholdsListenerOrders($event)) {
            return false;
        }
        return ($event['protocol_version'] ?? 1) === 2
            && in_array($event['runtime_variant'] ?? '', ['flat', 'vr'], true)
            && ($event['runtime_variant'] !== 'vr' || in_array('dialogue.native_turn', $event['capabilities'] ?? [], true))
            && in_array($event['type'] ?? '', ['input_text', 'input_audio'], true)
            && in_array($event['payload']['control']['mode'] ?? 'STANDARD', ['STANDARD', 'WHISPER', 'CLOSE', 'SHOUT'], true)
            && count(array_diff(['dialogue.turn_ownership', 'action.order_verified', self::CAPABILITY], $event['capabilities'] ?? [])) === 0;
    }

    // Tells whether a target names the player (who is followed via FollowPlayer, not Follow).
    public static function namesPlayer(mixed $target, ?string $playerName = null): bool
    {
        return CombatDecideFirst::namesPlayer($target, $playerName);
    }

    // True when an emitted or recorded action is a Follow of another actor.
    public static function isIntent(array $action): bool
    {
        return ($action['name'] ?? '') === self::NAME || ($action['server_code'] ?? '') === self::CODE
            || ($action['capability'] ?? '') === self::CAPABILITY;
    }

    // The order addresses only the captured NPC the player spoke to, names one other captured actor that is not the
    // player, carries no arguments and is bound to that NPC's reply line.
    public static function validate($db, array $event, array $action): void
    {
        $arguments = ($action['arguments'] ?? null) instanceof \stdClass ? get_object_vars($action['arguments']) : null;
        if (!self::supported($event) || ($action['name'] ?? '') !== self::NAME || ($action['capability'] ?? '') !== self::CAPABILITY
            || (isset($action['server_code']) && $action['server_code'] !== self::CODE)
            || array_key_exists('group', $action) || $arguments !== []
            || !is_string($action['reply_line_id'] ?? null)
            || preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/D', $action['reply_line_id']) !== 1
            || !is_array($action['actor'] ?? null) || !is_array($action['target'] ?? null)) throw new \DomainException('invalid_follow_intent');
        $context = synth_protocol_current_context($db, $event);
        $actor = $context ? synth_protocol_response_actor_identity($db, $event, $context) : null;
        if (!is_array($actor) || strcasecmp($actor['form_id'] ?? '', '0x00000014') === 0
            || synth_protocol_canonical_json($action['actor']) !== synth_protocol_canonical_json($actor)) throw new \DomainException('order_actor_not_owned');
        $target = synth_wait_actor_key($action['target']);
        if ($target === null || $target === synth_wait_actor_key($actor) || $target === synth_wait_actor_key($context['player'] ?? null)
            || strcasecmp(strval($action['target']['form_id'] ?? ''), '0x00000014') === 0) throw new \DomainException('follow_target_invalid');
        $captured = false;
        foreach (array_merge([$context['target'] ?? null], $context['payload']['audience'] ?? []) as $candidate)
            if (synth_wait_actor_key($candidate) === $target) $captured = true;
        if (!$captured) throw new \DomainException('follow_target_not_captured');
    }

    // The bounded owned receipt for this exact action, actor, target and reply line, or null when the result did not
    // succeed. A malformed receipt throws.
    public static function resultObservation(array $event, array $actor, array $target): ?array
    {
        $result = $event['payload']['result'] ?? [];
        if (($result['status'] ?? '') !== 'succeeded' || !in_array('action.order_verified', $event['capabilities'] ?? [], true)) return null;
        $detail = $result['detail'] ?? null;
        try {
            $proof = is_string($detail) && strlen($detail) <= 1024 && !str_contains($detail, "\0")
                ? json_decode($detail, true, 8, JSON_THROW_ON_ERROR) : null;
        } catch (\JsonException) {
            $proof = null;
        }
        $keys = ['schema', 'action_id', 'action', 'actor', 'reply_line_id', 'following', 'seated', 'released', 'owned_package', 'seat',
            'reload_policy', 'follows_actor', 'target'];
        if (!is_array($proof) || array_is_list($proof) || array_diff(array_keys($proof), $keys) || count($proof) !== count($keys)
            || ($proof['schema'] ?? '') !== 'synth.action.order.result.v1'
            || ($proof['action_id'] ?? null) !== ($result['action_id'] ?? null) || ($proof['action'] ?? null) !== self::NAME
            || synth_wait_actor_key($proof['actor'] ?? null) === null || synth_wait_actor_key($proof['actor']) !== synth_wait_actor_key($actor)
            || synth_wait_actor_key($proof['target'] ?? null) === null || synth_wait_actor_key($proof['target']) !== synth_wait_actor_key($target)
            || !is_string($proof['reply_line_id'] ?? null) || preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/D', $proof['reply_line_id']) !== 1
            || $proof['following'] !== false || $proof['seated'] !== false || $proof['released'] !== false || $proof['follows_actor'] !== true
            || ($proof['reload_policy'] ?? null) !== 'release_owned_order'
            || in_array(CompanionOrders::formValue($proof['owned_package'] ?? null), [null, 0], true)
            || CompanionOrders::formValue($proof['seat'] ?? null) !== 0) throw new \DomainException('invalid_order_observation');
        return $proof;
    }

    // The result text the NPC and history see. An unverifiable receipt is reported as unconfirmed, never as success; a
    // refusal names the game's reason. It never raises into the result path.
    public static function boundResultDetail(array $event, array $row): string
    {
        $key = static fn(string $role): array => ['form_id' => $row[$role.'_form_id'] ?? '', 'origin_plugin' => $row[$role.'_plugin'] ?? '',
            'playthrough_id' => $row[$role.'_playthrough'] ?? ''];
        $display = trim(strval($row['actor_name'] ?? '')) !== '' ? trim($row['actor_name']) : 'The addressed NPC';
        $leader = trim(strval($row['target_name'] ?? '')) !== '' && $row['target_form_id'] !== null ? trim($row['target_name']) : 'the named actor';
        $status = strval($event['payload']['result']['status'] ?? 'failed');
        try {
            $proof = $row['target_form_id'] !== null ? self::resultObservation($event, $key('actor'), $key('target')) : null;
        } catch (\DomainException) {
            $proof = null;
        }
        if ($status === 'succeeded' && $proof !== null) return $display . ' is following ' . $leader . ' now.';
        $detail = strval($event['payload']['result']['detail'] ?? '');
        if (str_starts_with($detail, 'target_unavailable:')) return $display . ' cannot follow ' . $leader . ': they are gone, hostile or not close enough.';
        if (str_starts_with($detail, 'records_missing:')) return $display . ' did not follow ' . $leader . ': the game is missing the updated SYNTH records.';
        return $display . ' could not be confirmed following ' . $leader . ' (' . $status . '); do not assume it took effect.';
    }
}
