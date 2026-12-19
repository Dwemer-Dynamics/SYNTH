<?php

/**
 * Take Held Item: the player holds a world object with the grab key and says "Nick, take this." The answering NPC may
 * choose take_held_item; the flat game waits for the player to let go, walks the NPC over and moves that one captured
 * reference into the NPC's inventory, then reports applied, or refused with not_released, too_far or rejected.
 *
 * Off by default (the declaration's activated=false): it moves a world item into an NPC's inventory. Offered only on
 * owned flat player text or audio, to a game that listed action.take_held_item, while the turn's captured nearby items
 * hold exactly one item the player is holding. The model names no target and no argument, so no extra model call is
 * made and the server never moves an item. VR never lists the capability. Ported from CHIM 4 TakeHeldItemAction.
 */
declare(strict_types=1);

namespace Synth\Managers\ActionsManager;

final class TakeHeldItem
{
    public const CODE = 'TakeHeldItem';
    public const CAPABILITY = 'action.take_held_item';

    /**
     * Whether this request may list or publish the action: owned flat player text or audio in an ordinary mode, a game
     * that advertised the action, and exactly one held item in the turn's captured nearby items.
     *
     * @param array<string, mixed> $event
     */
    public static function offered(object|null $db, array $event): bool
    {
        if (($event['protocol_version'] ?? 1) !== 2
            || ($event['runtime_variant'] ?? '') !== 'flat'
            || !in_array($event['type'] ?? '', ['input_text', 'input_audio'], true)
            || !in_array($event['payload']['control']['mode'] ?? 'STANDARD', ['STANDARD', 'WHISPER', 'CLOSE', 'SHOUT'], true)
            || !in_array(self::CAPABILITY, $event['capabilities'] ?? [], true)
            || $db === null || !function_exists('synth_protocol_current_context')) {
            return false;
        }
        $items = synth_protocol_current_context($db, $event)['payload']['nearby_items'] ?? null;
        if (!is_array($items)) return false;
        $held = array_filter($items, static fn ($item): bool => is_array($item) && ($item['held'] ?? false) === true);

        return count($held) === 1;
    }
}
