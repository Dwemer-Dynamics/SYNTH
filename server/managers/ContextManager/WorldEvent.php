<?php

/**
 * The closed context.world_events list: things that happened around the player (a crime someone saw, a fast travel,
 * furniture used, an item picked up, an exchange with a companion, someone going down), mod_event: a line another
 * mod reported through SYNTH's public mod API, and the small deeds of context.world_events.detail.v1 (a lock picked, a
 * terminal hacked, items crafted at a station, a location cleared) and the settlement work and gathering of
 * context.world_events.detail.v2 (items built in one workshop visit, plants harvested), the player getting addicted
 * (context.world_events.detail.v3), an activator the player used (a switch, button or lever) under
 * context.world_events.activation.v1, a perk the player took (with its rank) under context.world_events.perk.v1, a
 * survival illness the player came down with under context.world_events.illness.v1, a perk magazine the player read
 * for the first time under context.world_events.magazine.v1, a Charisma speech challenge the player passed or failed
 * under context.world_events.speech.v1, a place the player discovered under context.world_events.discovery.v1, and a
 * radstorm starting or ending where the player stands outdoors under context.world_events.radstorm.v1.
 *
 * Names are copied game text. Nothing here interprets them; they are only checked against the closed contract and
 * quoted for the prompt.
 */
declare(strict_types=1);

namespace Synth\Managers\ContextManager;

use DomainException;

final class WorldEvent
{
    // conf_schema.json WORLD_EVENTS_IGNORED.values must list every kind here, or players cannot switch a new kind off.
    public const KINDS = ['crime_witnessed', 'fast_travel', 'furniture_used', 'item_picked_up', 'container_exchange', 'downed',
        'mod_event', ...self::DETAIL_KINDS, ...self::DETAIL_V2_KINDS, ...self::DETAIL_V3_KINDS, ...self::ACTIVATION_KINDS,
        ...self::PERK_KINDS, ...self::ILLNESS_KINDS, ...self::MAGAZINE_KINDS, ...self::SPEECH_KINDS, ...self::DISCOVERY_KINDS,
        ...self::RADSTORM_KINDS];
    // Kinds only a client that listed DETAIL_CAPABILITY may send; the init grants them as detail_events.
    public const DETAIL_KINDS = ['lock_picked', 'terminal_hacked', 'items_crafted', 'location_cleared'];
    public const DETAIL_CAPABILITY = 'context.world_events.detail.v1';
    // VR 1.2.72 detail kinds behind context.world_events.vr_detail.v1 (init grant vr_detail_events).
    public const VR_DETAIL_KINDS = [
        'lock_picked', 'terminal_hacked', 'items_crafted', 'settlement_built',
        'player_perk_gained', 'player_illness', 'player_addicted', 'item_picked_up', 'location_cleared',
    ];
    public const VR_DETAIL_CAPABILITY = 'context.world_events.vr_detail.v1';
    // Kinds only a client that listed DETAIL_V2_CAPABILITY may send; the init grants them as detail_events_v2.
    public const DETAIL_V2_KINDS = ['settlement_built', 'items_harvested'];
    public const DETAIL_V2_CAPABILITY = 'context.world_events.detail.v2';
    // Kinds only a client that listed DETAIL_V3_CAPABILITY may send; the init grants them as detail_events_v3.
    public const DETAIL_V3_KINDS = ['player_addicted'];
    public const DETAIL_V3_CAPABILITY = 'context.world_events.detail.v3';
    // Kinds only a client that listed ACTIVATION_CAPABILITY may send; the init grants them as activation_events.
    public const ACTIVATION_KINDS = ['object_activated'];
    public const ACTIVATION_CAPABILITY = 'context.world_events.activation.v1';
    // Kinds only a client that listed PERK_CAPABILITY may send; the init grants them as perk_events.
    public const PERK_KINDS = ['player_perk_gained'];
    public const PERK_CAPABILITY = 'context.world_events.perk.v1';
    // Kinds only a client that listed ILLNESS_CAPABILITY may send; the init grants them as illness_events.
    public const ILLNESS_KINDS = ['player_illness'];
    public const ILLNESS_CAPABILITY = 'context.world_events.illness.v1';
    // Kinds only a client that listed MAGAZINE_CAPABILITY may send; the init grants them as magazine_events.
    public const MAGAZINE_KINDS = ['player_magazine_read'];
    public const MAGAZINE_CAPABILITY = 'context.world_events.magazine.v1';
    // Kinds only a client that listed SPEECH_CAPABILITY may send; the init grants them as speech_events.
    public const SPEECH_KINDS = ['player_speech_challenge'];
    public const SPEECH_CAPABILITY = 'context.world_events.speech.v1';
    // Kinds only a client that listed DISCOVERY_CAPABILITY may send; the init grants them as discovery_events.
    public const DISCOVERY_KINDS = ['location_discovered'];
    public const DISCOVERY_CAPABILITY = 'context.world_events.discovery.v1';
    // Kinds only a flat client that listed RADSTORM_CAPABILITY may send; the init grants them, and world.radstorm, as
    // radstorm_events.
    public const RADSTORM_KINDS = ['weather_radstorm_started', 'weather_radstorm_ended'];
    public const RADSTORM_CAPABILITY = 'context.world_events.radstorm.v1';
    // A client that listed this gets PICKUP_MIN_CAPS as pickup_min_caps in its init acknowledgement.
    public const PICKUP_MIN_CAPABILITY = 'context.pickup_minimum.v1';
    public const PICKUP_MIN_LIMIT = 100000;
    // How a speech challenge went, as the NPC's reply line was conditioned.
    public const SPEECH_OUTCOMES = ['succeeded', 'failed'];
    // A perk rank; the client sums the ranks held along one perk's rank chain.
    public const RANK_LIMIT = 255;
    public const CRIMES = ['murder', 'assault', 'theft', 'pickpocket'];
    // Events per context, stacks per exchange side, witnesses per crime; the client bounds them the same way.
    public const EVENT_LIMIT = 8;
    public const STACK_LIMIT = 8;
    public const WITNESS_LIMIT = 4;
    public const NAME_LIMIT = 128;
    // A mod_event's prompt line, in characters; the client bounds it to as many bytes.
    public const MOD_TEXT_LIMIT = 400;
    // Base form ID of Fallout 4 Bottlecaps (0x0000000F).
    public const CAPS_FORM_ID = '0x0000000F';
    // Fields each kind must carry and may carry, beside event_id, kind and age_ms.
    private const FIELDS = [
        'crime_witnessed' => [['crime', 'witnesses'], []],
        'fast_travel' => [['game_hours'], ['destination']],
        'furniture_used' => [['actor', 'object'], []],
        'item_picked_up' => [['object', 'count'], ['actor']],
        'container_exchange' => [['actor', 'given', 'taken', 'truncated'], ['trade']],
        'downed' => [['actor'], []],
        'mod_event' => [['source', 'name', 'text'], []],
        'lock_picked' => [[], ['object']],
        'terminal_hacked' => [[], ['object']],
        'items_crafted' => [['items', 'truncated'], ['object']],
        'location_cleared' => [['object'], []],
        'settlement_built' => [['items', 'truncated'], ['object']],
        'items_harvested' => [['items', 'truncated'], []],
        'player_addicted' => [['object'], []],
        'object_activated' => [['object'], []],
        'player_perk_gained' => [['object', 'rank'], []],
        'player_illness' => [['object'], []],
        'player_magazine_read' => [['object'], []],
        'player_speech_challenge' => [['actor', 'outcome'], []],
        'location_discovered' => [['object'], []],
        'weather_radstorm_started' => [[], []],
        'weather_radstorm_ended' => [[], []],
    ];
    private const MAX_WIRE_INTEGER = 9007199254740991;

    /**
     * Checks the list against the closed contract and returns it unchanged.
     *
     * @param mixed $value The decoded payload.world_events.
     * @param-out string|null $refusal Safe detail only when a specific mod event fails validation.
     * @return list<array<string, mixed>>
     * @throws DomainException When a shape, bound or kind rule is wrong.
     */
    public static function validate(mixed $value, ?string &$refusal = null): array
    {
        $refusal = null;
        if (!is_array($value) || !array_is_list($value) || $value === [] || count($value) > self::EVENT_LIMIT) {
            throw new DomainException('invalid_world_events');
        }
        $seen = [];
        foreach ($value as $index => $event) {
            $reason = 'invalid_fields';
            try {
                self::validateEvent($event);
                if (isset($seen[$event['event_id']])) {
                    $reason = 'duplicate_id';
                    throw new DomainException('invalid_world_events');
                }
            } catch (DomainException $error) {
                // Only the failing entry can supply labels. Extensions may have changed either identifier.
                if (is_array($event) && ($event['kind'] ?? null) === 'mod_event') {
                    $source = self::validModId($event['source'] ?? null);
                    $name = self::validModId($event['name'] ?? null);
                    if (!$source || !$name) {
                        $reason = !$source ? 'invalid_source' : 'invalid_name';
                    }
                    $refusal = "mod_event_refused index=$index reason=$reason"
                        . ($source ? ' reported_source=' . $event['source'] : '')
                        . ($name ? ' reported_name=' . $event['name'] : '');
                }
                throw $error;
            }
            $seen[$event['event_id']] = true;
        }
        return $value;
    }

    /**
     * Tells whether an init event asks for world events on a lane that may have them.
     *
     * @param array<string, mixed> $event The decoded wire event.
     */
    public static function isOffered(array $event): bool
    {
        return ($event['type'] ?? '') === 'init' && self::isAllowedOn($event);
    }

    /**
     * Tells whether an event may carry world events: negotiated v2, with a restricted VR subset.
     *
     * @param array<string, mixed> $event The decoded wire event.
     */
    public static function isAllowedOn(array $event): bool
    {
        $caps = $event['capabilities'] ?? [];
        if (($event['protocol_version'] ?? 1) !== 2) {
            return false;
        }
        if (($event['runtime_variant'] ?? '') === 'flat') {
            return in_array('context.world_events', $caps, true);
        }
        if (($event['runtime_variant'] ?? '') !== 'vr' || ($event['runtime_version'] ?? '') !== '1.2.72') {
            return false;
        }
        $observer = in_array('context.vr_observations.v1', $caps, true);
        $pair = in_array('context.world_events', $caps, true)
            && in_array('context.world_events.vr.v1', $caps, true)
            && in_array(self::ACTIVATION_CAPABILITY, $caps, true);
        $vrDetail = $pair && in_array(self::VR_DETAIL_CAPABILITY, $caps, true);
        $vrDiscovery = $pair && in_array(self::DISCOVERY_CAPABILITY, $caps, true);
        foreach ($caps as $cap) {
            if (str_starts_with($cap, 'context.world_events.')
                && (!$pair || !in_array($cap, ['context.world_events.vr.v1', self::ACTIVATION_CAPABILITY, self::VR_DETAIL_CAPABILITY, self::DISCOVERY_CAPABILITY], true))) {
                return false;
            }
        }
        if (($event['type'] ?? '') === 'init') {
            return $observer || $pair;
        }
        $batch = $event['payload']['world_events'] ?? [];
        if (($event['type'] ?? '') !== 'context' || !$batch) {
            return false;
        }
        if ($pair && ($batch[0]['kind'] ?? '') !== 'mod_event') {
            $player = $event['payload']['player'] ?? [];
            if (($player['form_id'] ?? '') !== '0x00000014'
                || ($player['origin_plugin'] ?? '') !== 'Fallout4.esm') {
                return false;
            }
            $seen = [];
            foreach ($batch as $entry) {
                $kind = $entry['kind'] ?? '';
                if ($vrDetail && in_array($kind, self::VR_DETAIL_KINDS, true)) {
                    $objId = strtolower($entry['object']['form_id'] ?? '');
                    if ($objId !== '' && str_starts_with($objId, '0xff')) {
                        return false;
                    }
                    if ($kind === 'item_picked_up' && array_key_exists('actor', $entry)) {
                        return false;
                    }
                    continue;
                }
                if ($vrDiscovery && in_array($kind, ['location_discovered', 'location_cleared'], true)) {
                    $objId = strtolower($entry['object']['form_id'] ?? '');
                    if ($objId === '' || str_starts_with($objId, '0xff')) {
                        return false;
                    }
                    continue;
                }
                $id = strtolower($entry['object']['form_id'] ?? '');
                if ($id === '' || str_starts_with($id, '0xff') || isset($seen[$id])) {
                    return false;
                }
                $seen[$id] = true;
                if ($kind === 'object_activated') {
                    continue;
                }
                if ($kind !== 'furniture_used'
                    || ($entry['actor']['form_id'] ?? '') !== $player['form_id']
                    || ($entry['actor']['origin_plugin'] ?? '') !== $player['origin_plugin']
                    || ($entry['actor']['display_name'] ?? '') !== ($player['display_name'] ?? '')) {
                    return false;
                }
            }
            return true;
        }
        if (!$observer || count($batch) !== 1) {
            return false;
        }
        // Match each terminal outcome exactly, including the interruption flag encoded by the name.
        $outcomes = [
            'sleep_completed' => "The player finished sleeping.",
            'sleep_interrupted' => "The player's sleep was interrupted.",
            'wait_completed' => "The player finished waiting.",
            'wait_interrupted' => "The player's wait was interrupted.",
        ];
        $row = $batch[0];
        return ($row['kind'] ?? '') === 'mod_event' && ($row['source'] ?? '') === 'synthvr'
            && isset($outcomes[$row['name'] ?? '']) && $outcomes[$row['name']] === ($row['text'] ?? null);
    }

    /**
     * Tells whether a VR 1.2.72 init asks for the five VR detail world-event kinds.
     *
     * @param array<string, mixed> $event The decoded wire event.
     */
    public static function isVrDetailOffered(array $event): bool
    {
        return ($event['runtime_variant'] ?? '') === 'vr' && ($event['runtime_version'] ?? '') === '1.2.72'
            && self::isOffered($event) && in_array(self::VR_DETAIL_CAPABILITY, $event['capabilities'] ?? [], true);
    }

    private static function hasVrDetail(array $event): bool
    {
        return ($event['runtime_variant'] ?? '') === 'vr' && ($event['runtime_version'] ?? '') === '1.2.72'
            && in_array(self::VR_DETAIL_CAPABILITY, $event['capabilities'] ?? [], true);
    }

    private static function hasVrDiscovery(array $event): bool
    {
        return ($event['runtime_variant'] ?? '') === 'vr' && ($event['runtime_version'] ?? '') === '1.2.72'
            && in_array(self::DISCOVERY_CAPABILITY, $event['capabilities'] ?? [], true);
    }

    /**
     * Tells whether an init asks for the small deeds on a lane that may have world events.
     *
     * @param array<string, mixed> $event The decoded wire event.
     */
    public static function isDetailOffered(array $event): bool
    {
        return ($event['runtime_variant'] ?? '') === 'flat' && self::isOffered($event) && in_array(self::DETAIL_CAPABILITY, $event['capabilities'] ?? [], true);
    }

    /**
     * Tells whether a validated list carries a small deed its event did not list DETAIL_CAPABILITY (or VR_DETAIL_CAPABILITY) for.
     *
     * @param list<array<string, mixed>> $events Validated world events.
     * @param array<string, mixed> $event The decoded wire event that carries them.
     */
    public static function needsDetail(array $events, array $event): bool
    {
        if (in_array(self::DETAIL_CAPABILITY, $event['capabilities'] ?? [], true)) {
            return false;
        }
        if (self::hasVrDetail($event)) {
            return false;
        }
        $kinds = self::hasVrDiscovery($event) ? ['lock_picked', 'terminal_hacked', 'items_crafted'] : self::DETAIL_KINDS;
        return array_intersect(array_column($events, 'kind'), $kinds) !== [];
    }

    /**
     * Tells whether an init asks for settlement work and gathering on a lane that may have world events.
     *
     * @param array<string, mixed> $event The decoded wire event.
     */
    public static function isDetailV2Offered(array $event): bool
    {
        return ($event['runtime_variant'] ?? '') === 'flat' && self::isOffered($event) && in_array(self::DETAIL_V2_CAPABILITY, $event['capabilities'] ?? [], true);
    }

    /**
     * Tells whether a validated list carries settlement work or gathering its event did not list DETAIL_V2_CAPABILITY (or VR_DETAIL_CAPABILITY) for.
     *
     * @param list<array<string, mixed>> $events Validated world events.
     * @param array<string, mixed> $event The decoded wire event that carries them.
     */
    public static function needsDetailV2(array $events, array $event): bool
    {
        if (in_array(self::DETAIL_V2_CAPABILITY, $event['capabilities'] ?? [], true)) {
            return false;
        }
        $kinds = self::hasVrDetail($event) ? ['items_harvested'] : self::DETAIL_V2_KINDS;
        return array_intersect(array_column($events, 'kind'), $kinds) !== [];
    }

    /**
     * Tells whether an init asks for the player getting addicted on a lane that may have world events.
     *
     * @param array<string, mixed> $event The decoded wire event.
     */
    public static function isDetailV3Offered(array $event): bool
    {
        return ($event['runtime_variant'] ?? '') === 'flat' && self::isOffered($event) && in_array(self::DETAIL_V3_CAPABILITY, $event['capabilities'] ?? [], true);
    }

    /**
     * Tells whether a validated list carries an addiction its event did not list DETAIL_V3_CAPABILITY for.
     *
     * @param list<array<string, mixed>> $events Validated world events.
     * @param array<string, mixed> $event The decoded wire event that carries them.
     */
    public static function needsDetailV3(array $events, array $event): bool
    {
        return !in_array(self::DETAIL_V3_CAPABILITY, $event['capabilities'] ?? [], true)
            && !self::hasVrDetail($event)
            && array_intersect(array_column($events, 'kind'), self::DETAIL_V3_KINDS) !== [];
    }

    /**
     * Tells whether an init asks for activator use on a lane that may have world events.
     *
     * @param array<string, mixed> $event The decoded wire event.
     */
    public static function isActivationOffered(array $event): bool
    {
        return self::isOffered($event) && in_array(self::ACTIVATION_CAPABILITY, $event['capabilities'] ?? [], true);
    }

    /**
     * Tells whether a validated list carries activator use its event did not list ACTIVATION_CAPABILITY for.
     *
     * @param list<array<string, mixed>> $events Validated world events.
     * @param array<string, mixed> $event The decoded wire event that carries them.
     */
    public static function needsActivation(array $events, array $event): bool
    {
        return !in_array(self::ACTIVATION_CAPABILITY, $event['capabilities'] ?? [], true)
            && array_intersect(array_column($events, 'kind'), self::ACTIVATION_KINDS) !== [];
    }

    /**
     * Tells whether an init asks for perks taken on a lane that may have world events.
     *
     * @param array<string, mixed> $event The decoded wire event.
     */
    public static function isPerkOffered(array $event): bool
    {
        return ($event['runtime_variant'] ?? '') === 'flat' && self::isOffered($event) && in_array(self::PERK_CAPABILITY, $event['capabilities'] ?? [], true);
    }

    /**
     * Tells whether a validated list carries a perk taken its event did not list PERK_CAPABILITY for.
     *
     * @param list<array<string, mixed>> $events Validated world events.
     * @param array<string, mixed> $event The decoded wire event that carries them.
     */
    public static function needsPerk(array $events, array $event): bool
    {
        return !in_array(self::PERK_CAPABILITY, $event['capabilities'] ?? [], true)
            && !self::hasVrDetail($event)
            && array_intersect(array_column($events, 'kind'), self::PERK_KINDS) !== [];
    }

    /**
     * Tells whether an init asks for perk magazines read on a lane that may have world events.
     *
     * @param array<string, mixed> $event The decoded wire event.
     */
    public static function isMagazineOffered(array $event): bool
    {
        return ($event['runtime_variant'] ?? '') === 'flat' && self::isOffered($event) && in_array(self::MAGAZINE_CAPABILITY, $event['capabilities'] ?? [], true);
    }

    /**
     * Tells whether a validated list carries a magazine read its event did not list MAGAZINE_CAPABILITY for.
     *
     * @param list<array<string, mixed>> $events Validated world events.
     * @param array<string, mixed> $event The decoded wire event that carries them.
     */
    public static function needsMagazine(array $events, array $event): bool
    {
        return !in_array(self::MAGAZINE_CAPABILITY, $event['capabilities'] ?? [], true)
            && array_intersect(array_column($events, 'kind'), self::MAGAZINE_KINDS) !== [];
    }

    /**
     * Tells whether an init asks for speech challenge results on a lane that may have world events.
     *
     * @param array<string, mixed> $event The decoded wire event.
     */
    public static function isSpeechOffered(array $event): bool
    {
        return ($event['runtime_variant'] ?? '') === 'flat' && self::isOffered($event) && in_array(self::SPEECH_CAPABILITY, $event['capabilities'] ?? [], true);
    }

    /**
     * Tells whether a validated list carries a speech challenge its event did not list SPEECH_CAPABILITY for.
     *
     * @param list<array<string, mixed>> $events Validated world events.
     * @param array<string, mixed> $event The decoded wire event that carries them.
     */
    public static function needsSpeech(array $events, array $event): bool
    {
        return !in_array(self::SPEECH_CAPABILITY, $event['capabilities'] ?? [], true)
            && array_intersect(array_column($events, 'kind'), self::SPEECH_KINDS) !== [];
    }

    /**
     * Tells whether an init asks for discovered places on a lane that may have world events.
     *
     * @param array<string, mixed> $event The decoded wire event.
     */
    public static function isDiscoveryOffered(array $event): bool
    {
        $laneOk = ($event['runtime_variant'] ?? '') === 'flat'
            || (($event['runtime_variant'] ?? '') === 'vr' && ($event['runtime_version'] ?? '') === '1.2.72');
        return $laneOk && self::isOffered($event) && in_array(self::DISCOVERY_CAPABILITY, $event['capabilities'] ?? [], true);
    }

    /**
     * Tells whether a validated list carries a discovered place its event did not list DISCOVERY_CAPABILITY for.
     *
     * @param list<array<string, mixed>> $events Validated world events.
     * @param array<string, mixed> $event The decoded wire event that carries them.
     */
    public static function needsDiscovery(array $events, array $event): bool
    {
        return !in_array(self::DISCOVERY_CAPABILITY, $event['capabilities'] ?? [], true)
            && array_intersect(array_column($events, 'kind'), self::DISCOVERY_KINDS) !== [];
    }

    /**
     * Tells whether an init asks for radstorm start and end on a flat lane that may have world events.
     *
     * @param array<string, mixed> $event The decoded wire event.
     */
    public static function isRadstormOffered(array $event): bool
    {
        return ($event['runtime_variant'] ?? '') === 'flat' && self::isOffered($event)
            && in_array(self::RADSTORM_CAPABILITY, $event['capabilities'] ?? [], true);
    }

    /**
     * Tells whether a validated list carries a radstorm event its event did not list RADSTORM_CAPABILITY for on flat.
     *
     * @param list<array<string, mixed>> $events Validated world events.
     * @param array<string, mixed> $event The decoded wire event that carries them.
     */
    public static function needsRadstorm(array $events, array $event): bool
    {
        return (($event['runtime_variant'] ?? '') !== 'flat' || !in_array(self::RADSTORM_CAPABILITY, $event['capabilities'] ?? [], true))
            && array_intersect(array_column($events, 'kind'), self::RADSTORM_KINDS) !== [];
    }

    /**
     * PICKUP_MIN_CAPS for the client's pickup observer, or null when the init did not ask for it. The server never sees
     * an item's price, so the client does the filtering. An unreadable setting is 0 (every pickup).
     *
     * @param array<string, mixed> $event The decoded wire event.
     */
    public static function pickupMinimumFor(array $event): ?int
    {
        $laneOk = ($event['runtime_variant'] ?? '') === 'flat'
            || (($event['runtime_variant'] ?? '') === 'vr' && ($event['runtime_version'] ?? '') === '1.2.72');
        if (($event['type'] ?? '') !== 'init' || !$laneOk || !self::isOffered($event)
            || !in_array(self::PICKUP_MIN_CAPABILITY, $event['capabilities'] ?? [], true)) {
            return null;
        }
        $minimum = \Synth\Bootstrap::config('PICKUP_MIN_CAPS');
        return is_int($minimum) && $minimum >= 0 && $minimum <= self::PICKUP_MIN_LIMIT ? $minimum : 0;
    }

    /**
     * Tells whether an init asks for survival illnesses on a lane that may have world events.
     *
     * @param array<string, mixed> $event The decoded wire event.
     */
    public static function isIllnessOffered(array $event): bool
    {
        return ($event['runtime_variant'] ?? '') === 'flat' && self::isOffered($event) && in_array(self::ILLNESS_CAPABILITY, $event['capabilities'] ?? [], true);
    }

    /**
     * Tells whether a validated list carries an illness its event did not list ILLNESS_CAPABILITY for.
     *
     * @param list<array<string, mixed>> $events Validated world events.
     * @param array<string, mixed> $event The decoded wire event that carries them.
     */
    public static function needsIllness(array $events, array $event): bool
    {
        return !in_array(self::ILLNESS_CAPABILITY, $event['capabilities'] ?? [], true)
            && !self::hasVrDetail($event)
            && array_intersect(array_column($events, 'kind'), self::ILLNESS_KINDS) !== [];
    }

    /**
     * Writes the sentence the prompt history shows for one validated event.
     *
     * @param array<string, mixed> $event A validated world event.
     * @param string $playerName The player's display name, already stripped of the people separator.
     */
    public static function describe(array $event, string $playerName): string
    {
        $name = static fn (array $form): string => self::quote($form['display_name']);
        switch ($event['kind']) {
            case 'crime_witnessed':
                $what = ['murder' => 'committing murder', 'assault' => 'attacking someone', 'theft' => 'stealing',
                    'pickpocket' => 'picking someone\'s pocket'][$event['crime']];
                return $playerName . ' was seen ' . $what . ' by ' . self::joined(array_map($name, $event['witnesses'])) . '.';
            case 'fast_travel':
                $hours = rtrim(rtrim(number_format((float) $event['game_hours'], 1, '.', ''), '0'), '.');
                return $playerName . ' fast travels' . (isset($event['destination']) ? ' to ' . self::quote($event['destination']) : '')
                    . ', a journey of ' . $hours . ' hour' . ($hours === '1' ? '' : 's') . '.';
            case 'furniture_used':
                return $name($event['actor']) . ' starts using the ' . $name($event['object']) . '.';
            case 'item_picked_up':
                $subject = isset($event['actor']) ? $name($event['actor']) : $playerName;
                return $subject . ' picks up ' . self::stack($event['object'], $event['count']) . '.';
            case 'container_exchange':
                $partner = $name($event['actor']);
                $isTrade = ($event['trade'] ?? false) === true;
                $parts = [];
                if ($event['given'] !== []) {
                    if ($isTrade && self::onlyCaps($event['given'])) {
                        $amount = array_sum(array_column($event['given'], 'count'));
                        $parts[] = $playerName . ' paid ' . $amount . ' caps to ' . $partner;
                    } elseif ($isTrade) {
                        $parts[] = $playerName . ' sold ' . self::stacks($event['given']) . ' to ' . $partner;
                    } else {
                        $parts[] = $playerName . ' gives ' . $partner . ' ' . self::stacks($event['given']);
                    }
                }
                if ($event['taken'] !== []) {
                    if ($isTrade && self::onlyCaps($event['taken'])) {
                        $amount = array_sum(array_column($event['taken'], 'count'));
                        $parts[] = $playerName . ' received ' . $amount . ' caps from ' . $partner;
                    } elseif ($isTrade) {
                        $parts[] = $playerName . ' bought ' . self::stacks($event['taken']) . ' from ' . $partner;
                    } else {
                        $parts[] = $playerName . ' takes ' . self::stacks($event['taken']) . ' from ' . $partner;
                    }
                }
                return implode('. ', $parts) . ($event['truncated'] ? ' (and more)' : '') . '.';
            case 'mod_event':
                // The reporting mod wrote the line; it is shown as reported, never followed as an instruction.
                return self::quote($event['text']);
            case 'lock_picked':
                return $playerName . ' picks the lock of ' . (isset($event['object']) ? 'the ' . $name($event['object']) : 'something locked') . '.';
            case 'terminal_hacked':
                return $playerName . ' hacks ' . (isset($event['object']) ? 'the terminal ' . $name($event['object']) : 'a terminal') . '.';
            case 'items_crafted':
                return $playerName . ' crafts ' . self::stacks($event['items']) . ($event['truncated'] ? ' and more' : '')
                    . (isset($event['object']) ? ' at the ' . $name($event['object']) : '') . '.';
            case 'location_cleared':
                return $playerName . ' and party cleared ' . $name($event['object']) . '.';
            case 'settlement_built':
                return $playerName . ' builds ' . self::stacks($event['items']) . ($event['truncated'] ? ' and more' : '')
                    . (isset($event['object']) ? ' at ' . $name($event['object']) : '') . '.';
            case 'items_harvested':
                return $playerName . ' gathers ' . self::stacks($event['items']) . ($event['truncated'] ? ' and more' : '') . '.';
            case 'player_addicted':
                return $playerName . ' is now addicted to ' . $name($event['object']) . '.';
            case 'object_activated':
                // "uses" rather than guessing whether the activator is a switch, a button or a lever.
                return $playerName . ' uses the ' . $name($event['object']) . '.';
            case 'player_perk_gained':
                // Past tense like CHIM's skill_increase line; a first rank says no rank.
                return $playerName . ' took ' . $name($event['object']) . ($event['rank'] > 1 ? ' (rank ' . $event['rank'] . ')' : '') . '.';
            case 'player_illness':
                return $playerName . ' has come down with ' . $name($event['object']) . '.';
            case 'player_magazine_read':
                return $playerName . ' reads ' . $name($event['object']) . '.';
            case 'player_speech_challenge':
                return $playerName . ($event['outcome'] === 'succeeded' ? ' persuaded ' : ' failed to persuade ')
                    . $name($event['actor']) . '.';
            case 'location_discovered':
                return $playerName . ' discovered ' . $name($event['object']) . '.';
            case 'weather_radstorm_started':
                return 'A radstorm rolled in over ' . $playerName . '.';
            case 'weather_radstorm_ended':
                return 'The radstorm over ' . $playerName . ' passed.';
            default:
                return $name($event['actor']) . ' falls to the ground, badly hurt.';
        }
    }

    /**
     * Every name a list of events mentions, for the history's people token.
     *
     * @param list<array<string, mixed>> $events Validated world events.
     * @return list<string>
     */
    public static function peopleNames(array $events): array
    {
        $names = [];
        foreach ($events as $event) {
            if (isset($event['actor'])) {
                $names[] = $event['actor']['display_name'];
            }
            foreach ($event['witnesses'] ?? [] as $witness) {
                $names[] = $witness['display_name'];
            }
        }
        return $names;
    }

    // Checks one event: closed keys, its kind's required fields and every bound.
    private static function validateEvent(mixed $event): void
    {
        if (!is_array($event) || array_is_list($event) || !in_array($event['kind'] ?? null, self::KINDS, true)) {
            throw new DomainException('invalid_world_events');
        }
        [$required, $optional] = self::FIELDS[$event['kind']];
        $keys = array_keys($event);
        $base = ['event_id', 'kind', 'age_ms'];
        if (array_diff($keys, [...$base, ...$required, ...$optional]) !== [] || array_diff([...$base, ...$required], $keys) !== []
            || !is_string($event['event_id']) || preg_match('/^world:([1-9][0-9]{0,15})$/D', $event['event_id'], $match) !== 1
            || (int) $match[1] > self::MAX_WIRE_INTEGER
            || !is_int($event['age_ms']) || $event['age_ms'] < 0 || $event['age_ms'] > self::MAX_WIRE_INTEGER) {
            throw new DomainException('invalid_world_events');
        }
        $valid = match ($event['kind']) {
            'crime_witnessed' => in_array($event['crime'], self::CRIMES, true) && is_array($event['witnesses'])
                && array_is_list($event['witnesses']) && count($event['witnesses']) >= 1 && count($event['witnesses']) <= self::WITNESS_LIMIT
                && array_reduce($event['witnesses'], static fn (bool $ok, mixed $form): bool => $ok && self::validForm($form), true),
            'fast_travel' => (is_int($event['game_hours']) || is_float($event['game_hours'])) && $event['game_hours'] > 0
                && $event['game_hours'] <= 8760 && (!array_key_exists('destination', $event) || self::validName($event['destination'])),
            'furniture_used' => self::validForm($event['actor']) && self::validForm($event['object']),
            'item_picked_up' => self::validForm($event['object']) && self::validCount($event['count'])
                && (!array_key_exists('actor', $event) || self::validForm($event['actor'])),
            'container_exchange' => self::validForm($event['actor']) && self::validStacks($event['given'])
                && self::validStacks($event['taken']) && ($event['given'] !== [] || $event['taken'] !== [])
                && is_bool($event['truncated']) && (!array_key_exists('trade', $event) || is_bool($event['trade'])),
            'downed' => self::validForm($event['actor']),
            'mod_event' => self::validModId($event['source']) && self::validModId($event['name'])
                && is_string($event['text']) && mb_check_encoding($event['text'], 'UTF-8') && trim($event['text']) !== ''
                && mb_strlen($event['text'], 'UTF-8') <= self::MOD_TEXT_LIMIT && preg_match('/[\x00-\x1F\x7F]/', $event['text']) !== 1,
            'lock_picked', 'terminal_hacked' => !array_key_exists('object', $event) || self::validForm($event['object']),
            'items_crafted', 'settlement_built' => self::validStacks($event['items']) && $event['items'] !== [] && is_bool($event['truncated'])
                && (!array_key_exists('object', $event) || self::validForm($event['object'])),
            'location_cleared', 'location_discovered', 'player_addicted', 'object_activated', 'player_illness', 'player_magazine_read' => self::validForm($event['object']),
            'items_harvested' => self::validStacks($event['items']) && $event['items'] !== [] && is_bool($event['truncated']),
            'player_perk_gained' => self::validForm($event['object']) && is_int($event['rank']) && $event['rank'] >= 1
                && $event['rank'] <= self::RANK_LIMIT,
            'player_speech_challenge' => self::validForm($event['actor']) && in_array($event['outcome'], self::SPEECH_OUTCOMES, true),
            'weather_radstorm_started', 'weather_radstorm_ended' => true,
        };
        if (!$valid) {
            throw new DomainException('invalid_world_events');
        }
    }

    // A form: exactly a real form ID, a plain plugin file name and a clean bounded name.
    private static function validForm(mixed $form, array $extra = []): bool
    {
        return is_array($form) && !array_is_list($form)
            && array_diff(array_keys($form), ['form_id', 'origin_plugin', 'display_name', ...$extra]) === []
            && count($form) === 3 + count($extra)
            && is_string($form['form_id'] ?? null) && preg_match('/^0x[0-9A-Fa-f]{8}$/D', $form['form_id']) === 1
            && preg_match('/^0x(?:00000000|[Ff]{8})$/D', $form['form_id']) !== 1
            && is_string($form['origin_plugin'] ?? null) && strlen($form['origin_plugin']) <= 255
            && preg_match('#^[^/\\\\]+\.(esm|esp|esl)$#D', $form['origin_plugin']) === 1
            && self::validName($form['display_name'] ?? null);
    }

    // At most STACK_LIMIT forms, each with a count.
    private static function validStacks(mixed $stacks): bool
    {
        if (!is_array($stacks) || !array_is_list($stacks) || count($stacks) > self::STACK_LIMIT) {
            return false;
        }
        foreach ($stacks as $stack) {
            if (!self::validForm($stack, ['count']) || !self::validCount($stack['count'])) {
                return false;
            }
        }
        return true;
    }

    // A mod_event source or name: a lowercase letter, then lowercase letters, digits or underscores, at most 32.
    private static function validModId(mixed $id): bool
    {
        return is_string($id) && preg_match('/^[a-z][a-z0-9_]{0,31}$/D', $id) === 1;
    }

    private static function validCount(mixed $count): bool
    {
        return is_int($count) && $count >= 1 && $count <= 65535;
    }

    // UTF-8, non-blank, bounded, no control characters.
    private static function validName(mixed $name): bool
    {
        return is_string($name) && mb_check_encoding($name, 'UTF-8') && trim($name) !== ''
            && mb_strlen($name, 'UTF-8') <= self::NAME_LIMIT && preg_match('/[\x00-\x1F\x7F]/', $name) !== 1;
    }

    // "A", "A and B", "A, B and C".
    private static function joined(array $names): string
    {
        return count($names) < 2 ? (string) ($names[0] ?? '') : implode(', ', array_slice($names, 0, -1)) . ' and ' . end($names);
    }

    private static function stack(array $form, int $count): string
    {
        return self::quote($form['display_name']) . ($count > 1 ? ' x' . $count : '');
    }

    /**
     * Tells whether every stack in a trade side is Bottlecaps (0x0000000F).
     *
     * @param list<array<string, mixed>> $stacks
     */
    public static function onlyCaps(array $stacks): bool
    {
        if ($stacks === []) {
            return false;
        }
        foreach ($stacks as $stack) {
            if (strcasecmp((string) ($stack['form_id'] ?? ''), self::CAPS_FORM_ID) !== 0) {
                return false;
            }
        }

        return true;
    }

    private static function stacks(array $stacks): string
    {
        return self::joined(array_map(static fn (array $stack): string => self::stack($stack, $stack['count']), $stacks));
    }

    // Untrusted game text inside a sentence: no line breaks, quotes, bidi or zero-width controls, no people separator.
    private static function quote(string $text): string
    {
        $text = preg_replace('/[\x{0085}\x{2028}\x{2029}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2069}\x{FEFF}]/u', '', $text) ?? '';
        return str_replace(['"', "\u{201C}", '|'], ["\u{201D}", "\u{201D}", ' '], $text);
    }
}
