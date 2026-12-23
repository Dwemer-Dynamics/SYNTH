<?php

/**
 * Decides whether one resolved action may be sent now: its game-time cooldown and, for a player-confirmed action,
 * whether the game can ask the player.
 *
 * The policy is the declaration's (ActionDefinitions): the Action Editor never changes it (owner decision, 2026-12-08).
 * Cooldowns count game time, as chevo's do: the game timestamp of this request against the game timestamp of the
 * actor's last issue of the same action (core_action_issued for v1, the native history for v2). A clock that cannot
 * be read never blocks an action: the cooldown then counts as passed.
 *
 * evaluate() is pure and takes the facts; facts() reads them for the current request.
 */
declare(strict_types=1);

namespace Synth\Managers\ActionsManager;

final class ActionEligibility
{
    public const ELIGIBLE = 'eligible';
    public const UNKNOWN_ACTION = 'unknown_action';
    public const COOLDOWN = 'cooldown';
    public const CONFIRM_UNAVAILABLE = 'confirm_unavailable';

    /**
     * @param array{now_game_seconds?: ?int, last_game_seconds?: ?int, confirm_available?: bool} $facts
     * @return array{eligible: bool, reason: string, remaining_seconds: int}
     */
    public static function evaluate(?ActionDeclaration $declaration, array $facts): array
    {
        if ($declaration === null) {
            return self::verdict(false, self::UNKNOWN_ACTION);
        }
        $remaining = self::cooldownRemaining($declaration->cooldownSeconds, $facts['now_game_seconds'] ?? null, $facts['last_game_seconds'] ?? null);
        if ($remaining > 0) {
            return self::verdict(false, self::COOLDOWN, $remaining);
        }
        if ($declaration->needsPlayerConfirm() && ($facts['confirm_available'] ?? false) !== true) {
            return self::verdict(false, self::CONFIRM_UNAVAILABLE);
        }

        return self::verdict(true, self::ELIGIBLE);
    }

    /**
     * Game seconds left before the action may run again; 0 when it may run now or a clock is unknown.
     */
    public static function cooldownRemaining(int $cooldownSeconds, ?int $nowGameSeconds, ?int $lastGameSeconds): int
    {
        if ($cooldownSeconds <= 0 || $nowGameSeconds === null || $lastGameSeconds === null
            || $nowGameSeconds <= 0 || $lastGameSeconds <= 0 || $lastGameSeconds > $nowGameSeconds) {
            return 0;
        }

        return max(0, $cooldownSeconds - ($nowGameSeconds - $lastGameSeconds));
    }

    // This grant covers only the complete, player-confirmed VR controller contract.
    public static function vrExchangeAvailable(array $event): bool
    {
        return ($event['protocol_version'] ?? 1) === 2 && ($event['runtime_variant'] ?? '') === 'vr'
            && ($event['runtime_version'] ?? '') === '1.2.72'
            && array_diff(['action.vr_exchange.v1', 'action.consume', 'action.give_item_to', 'action.give_caps_to',
                'action.take_caps_from_player', 'action.take_item_from_player', 'action.open_inventory',
                'action.inventory_observation', 'dialogue.turn_ownership', 'action.equip_item', 'action.unequip_item'],
                $event['capabilities'] ?? []) === [];
    }

    /** Equipment alone never authorizes an exchange. */
    public static function vrEquipmentAvailable(array $event): bool
    {
        return ($event['type'] ?? '') === 'init' && ($event['protocol_version'] ?? 1) === 2
            && ($event['runtime_variant'] ?? '') === 'vr' && ($event['runtime_version'] ?? '') === '1.2.72'
            && array_diff(['dialogue.turn_ownership', 'action.inventory_observation', 'action.equip_item', 'action.unequip_item'],
                $event['capabilities'] ?? []) === [];
    }

    /**
     * True when the game in this request can ask the player to confirm: v2, flat or VR 1.2.72 (its one VR approval
     * flow), and the init negotiated action.player_confirm (the ingress checks its prerequisites).
     *
     * @param array<string, mixed> $event
     * @param list<string> $capabilities The negotiated client capabilities.
     */
    public static function confirmAvailable(array $event, array $capabilities): bool
    {
        return ($event['protocol_version'] ?? 1) === 2
            && (($event['runtime_variant'] ?? '') === 'flat'
                || (($event['runtime_variant'] ?? '') === 'vr' && ($event['runtime_version'] ?? '') === '1.2.72'))
            && in_array(ActionResolver::PLAYER_CONFIRM_CAPABILITY, $capabilities, true)
            && in_array('dialogue.turn_ownership', $capabilities, true);
    }

    /**
     * The facts of the current request for one action of one actor.
     *
     * @return array{now_game_seconds: ?int, last_game_seconds: ?int, confirm_available: bool}
     */
    public static function facts(ActionDeclaration $declaration): array
    {
        $event = is_array(\Synth\Bootstrap::requestEvent()['json'] ?? null) ? \Synth\Bootstrap::requestEvent()['json'] : [];
        $capabilities = is_array(\Synth\Bootstrap::config('SYNTH_CLIENT_CAPABILITIES') ?? null)
            ? \Synth\Bootstrap::config('SYNTH_CLIENT_CAPABILITIES') : [];
        $now = null;
        $last = null;
        if ($declaration->cooldownSeconds > 0) {
            $now = self::gameSeconds(\Synth\Bootstrap::gameRequest()[2] ?? null);
            if ($now !== null && function_exists('synthActionCatalogGetLastActionsIssuedMap')) {
                try {
                    $issued = synthActionCatalogGetLastActionsIssuedMap();
                    $last = self::gameSeconds($issued[$declaration->code]['gamets'] ?? null);
                } catch (\Throwable) {
                    $last = null;
                }
            }
        }

        return ['now_game_seconds' => $now, 'last_game_seconds' => $last, 'confirm_available' => self::confirmAvailable($event, $capabilities)];
    }

    /** Game seconds of a game timestamp, or null when it is missing or not positive. */
    public static function gameSeconds(mixed $gamets): ?int
    {
        if (!is_numeric($gamets) || floatval($gamets) <= 0) {
            return null;
        }
        if (!function_exists('convert_gamets2seconds')) {
            require_once dirname(__DIR__, 2) . '/managers/ContextManager/Native/utils_game_timestamp.php';
        }
        $seconds = convert_gamets2seconds($gamets);

        return $seconds > 0 ? $seconds : null;
    }

    /** @return array{eligible: bool, reason: string, remaining_seconds: int} */
    private static function verdict(bool $eligible, string $reason, int $remaining = 0): array
    {
        return ['eligible' => $eligible, 'reason' => $reason, 'remaining_seconds' => $remaining];
    }
}
