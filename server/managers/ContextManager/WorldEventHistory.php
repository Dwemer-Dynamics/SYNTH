<?php

/**
 * Records each world event of a context in the existing observation timeline, once.
 *
 * Runs inside context admission's session lock and transaction, like the reading history.
 */
declare(strict_types=1);

namespace Synth\Managers\ContextManager;

use DomainException;
use RuntimeException;

require_once __DIR__ . '/WorldEvent.php';
require_once __DIR__ . '/../../managers/MessageHandler/Native/synth_protocol_state.php';

final class WorldEventHistory
{
    // A retry reuses its capture within a few contexts; the duplicate lookup only reaches this far back.
    private const RETRY_WINDOW = 256;

    /**
     * Stores every world event carried by a context event, except the kinds in WORLD_EVENTS_IGNORED (all of them while
     * SMALL_GAMEPLAY_EVENTS is off); a retry of the same event is a no-op. Returns the IDs of the events this context
     * recorded for the first time.
     *
     * @param object $db The request's database connection.
     * @param array<string, mixed> $event The validated context event.
     * @return array<string, true>
     * @throws DomainException When world events are not negotiated or an event conflicts with an earlier one.
     * @throws RuntimeException When the history cannot be read or written.
     */
    public static function persist($db, array $event): array
    {
        $payload = $event['payload'];
        if (!isset($payload['world_events'])) {
            return [];
        }
        if (!WorldEvent::isAllowedOn($event)) {
            throw new DomainException('world_events_capability_required');
        }
        $events = WorldEvent::validate($payload['world_events']);
        // Kinds the player chose not to remember (WORLD_EVENTS_IGNORED) are dropped here, after validation: never stored,
        // so never commented on (WorldEventComment) nor turned into facts (GameplayLearning). The context is still admitted.
        if (!self::enabled()) {
            return [];
        }
        $ignored = (array) (\Synth\Bootstrap::config('WORLD_EVENTS_IGNORED') ?? []);
        $events = array_values(array_filter($events, static fn (array $world): bool => !in_array($world['kind'], $ignored, true)));
        if ($events === []) {
            return [];
        }
        $player = array_intersect_key($payload['player'], array_flip(['form_id', 'origin_plugin', 'playthrough_id']));
        $playerName = self::clean($payload['player']['display_name']);
        // Everyone present may recall it: the player, the published audience and the actors the events name.
        $present = [$playerName];
        foreach ($payload['audience'] as $member) {
            $present[] = self::clean((string) ($member['display_name'] ?? ''));
        }
        foreach (WorldEvent::peopleNames($events) as $name) {
            $present[] = self::clean($name);
        }
        $people = '|' . implode('|', array_values(array_unique(array_filter($present, static fn (string $name): bool => $name !== '')))) . '|';
        $gamets = (int) ($payload['world']['game_time_ticks'] ?? 0);
        $recorded = [];
        foreach ($events as $world) {
            $input = $world;
            unset($input['age_ms']);
            if (self::alreadyRecorded($db, $event, $world['event_id'], $player, $input)) {
                continue;
            }
            $metadata = ['schema' => 'synth.world.event.v1', 'event_id' => $world['event_id'], 'player' => $player,
                'input_event' => $input, 'capture_age_ms' => $world['age_ms'], 'snapshot_sequence' => $payload['snapshot_sequence']];
            if (($world['trade'] ?? false) === true) {
                $metadata['trade'] = true;
            }
            if ($world['kind'] === 'items_harvested') {
                $new = self::newlyHarvested($db, (string) $payload['playthrough_id'], $world['items']);
                if ($new === []) {
                    continue;
                }
                // input_event stays whole, so a retry still matches it; told_items is what the line and the window use.
                if (count($new) < count($world['items'])) {
                    $metadata['told_items'] = $new;
                    $world['items'] = $new;
                }
            }
            \synth_protocol_persist_observation_history($db, $event, 'world_event', WorldEvent::describe($world, $playerName), $people,
                (string) ($payload['world']['location'] ?? ''), $metadata, $gamets > 0 ? $gamets : (int) $payload['snapshot_sequence']);
            $recorded[$world['event_id']] = true;
        }
        return $recorded;
    }

    /** Record Small Gameplay Events: off, no world event and no chem or food line is stored. On when never set. */
    public static function enabled(): bool
    {
        $value = \Synth\Bootstrap::config('SMALL_GAMEPLAY_EVENTS');

        return $value === null || filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    // The gathered stacks not already told within HARVEST_REPEAT_SECONDS real seconds (0 keeps every one).
    private static function newlyHarvested($db, string $playthroughId, array $items): array
    {
        $seconds = max(0, min(3600, (int) (\Synth\Bootstrap::config('HARVEST_REPEAT_SECONDS') ?? 0)));
        if ($seconds === 0) {
            return $items;
        }
        $recent = \Synth\Core\DbManager\Dao\HistoryEventDao::current($db)->recentHarvestedItems($playthroughId, $seconds);
        if ($recent === false) {
            throw new RuntimeException('world_event_history_read_failed');
        }

        return array_values(array_filter($items, static fn (array $item): bool =>
            !in_array(strtoupper($item['form_id']) . '|' . strtolower($item['origin_plugin']), $recent, true)));
    }

    // A name as a people token entry: trimmed, without the separator.
    private static function clean(string $name): string
    {
        return str_replace('|', ' ', trim($name));
    }

    // Looks for the same event ID in this session; same content is a retry, different content a conflict.
    private static function alreadyRecorded($db, array $event, string $eventId, array $player, array $input): bool
    {
        $payload = $event['payload'];
        try {
            $party = \Synth\Core\DbManager\Dao\HistoryEventDao::current($db)->worldEventParty((string) $event['session_id'],
                (int) $event['generation'], (string) $payload['playthrough_id'], $eventId,
                max(0, (int) $payload['snapshot_sequence'] - self::RETRY_WINDOW));
        } catch (\Throwable $failure) {
            throw new RuntimeException('world_event_history_read_failed', 0, $failure);
        }
        if ($party === null) {
            return false;
        }
        $previous = json_decode($party, true, flags: JSON_THROW_ON_ERROR);
        if (($previous['player'] ?? null) != $player || ($previous['input_event'] ?? null) != $input) {
            throw new DomainException('world_event_conflict');
        }
        return true;
    }
}
