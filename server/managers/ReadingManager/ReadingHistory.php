<?php

/**
 * Records one reading in the existing observation timeline, once, and keeps its text once in core_readable.
 *
 * Runs inside context admission's session lock and transaction. The history lookup below is the only
 * SQL; it moves into a system entity class when the persistence redesign lands a home for it.
 */
declare(strict_types=1);

namespace Synth\Managers\ReadingManager;

use DomainException;
use RuntimeException;

require_once __DIR__ . '/../../managers/MessageHandler/Native/synth_protocol_state.php';

final class ReadingHistory
{
    // A retry reuses its capture within a few contexts; the duplicate lookup only reaches this far back so its
    // cost does not grow with the whole history. A schema-level unique key belongs to the persistence redesign.
    private const RETRY_WINDOW = 256;
    private const MAX_COMPANIONS = 4;

    /**
     * Stores the reading carried by a context event; a retry of the same reading is a no-op.
     *
     * @param object $db The request's database connection.
     * @param array<string, mixed> $event The validated context event.
     * @throws DomainException When the reading is not negotiated or conflicts with an earlier one.
     * @throws RuntimeException When the history cannot be read or written.
     */
    public static function persist($db, array $event): void
    {
        $payload = $event['payload'];
        if (!isset($payload['reading_event'])) {
            return;
        }
        if (!ReadingEvent::isAllowedOn($event)) {
            throw new DomainException('reading_events_capability_required');
        }
        // A reading is recorded for the addressed actor only. With nobody addressed it is kept only for the private
        // narrator's `/narrator read`, so a session without that grant has nobody who may use it.
        $targeted = is_array($payload['target'] ?? null);
        if (!$targeted && !\Synth\Managers\Narrator\PrivateNarratorProtocol::supported($event)) {
            throw new DomainException('reading_event_target_required');
        }
        $reading = ReadingEvent::validate($payload['reading_event']);
        $player = array_intersect_key($payload['player'], array_flip(['form_id', 'origin_plugin', 'playthrough_id']));
        $input = $reading;
        unset($input['age_ms']);
        if (self::alreadyRecorded($db, $event, $reading, $player, $input)) {
            return;
        }
        $name = str_replace('|', ' ', trim($payload['player']['display_name']));
        $metadata = ['schema' => 'synth.reading.event.v1', 'event_id' => $reading['event_id'], 'player' => $player,
            'input_event' => $input, 'capture_age_ms' => $reading['age_ms'],
            'snapshot_sequence' => $payload['snapshot_sequence']];
        $readableId = self::storeReadable($db, $reading);
        if ($readableId !== null) {
            $metadata['readable_id'] = $readableId;
        }
        // The companions present saw the player read it too; RecentReads names it to them by title only.
        $companions = $targeted ? self::companions($payload, $name) : [];
        if ($companions !== []) {
            $metadata['companions'] = $companions;
        }
        $gamets = (int) ($payload['world']['game_time_ticks'] ?? 0);
        \synth_protocol_persist_observation_history($db, $event, 'reading_event', ReadingEvent::describe($reading, $name),
            $targeted ? self::people($payload) : '', (string) ($payload['world']['location'] ?? ''), $metadata,
            $gamets > 0 ? $gamets : (int) $payload['snapshot_sequence']);
        if ($targeted) {
            // Nobody else read a player-only reading, so there is nothing to learn together.
            \Synth\Managers\WorldKnowledgeManager\GameplayLearning::readTogether($db, $event, $reading['title'], (string) ($reading['text'] ?? ''));
        }
    }

    // Keeps the text once in core_readable, keyed by plugin and plugin-local form id, and returns its id. A title-only reading,
    // a holotape (it already speaks, so it is only mentioned in history) or a form created at runtime (0xFF, no stable id)
    // has nothing to keep, so it stays a history row only.
    private static function storeReadable($db, array $reading): ?int
    {
        $hex = strtolower(substr($reading['source']['form_id'], 2));
        if (!array_key_exists('text', $reading) || $reading['kind'] === 'holotape' || str_starts_with($hex, 'ff')) {
            return null;
        }
        $local = str_starts_with($hex, 'fe') ? '000'.substr($hex, 5, 3) : substr($hex, 2, 6);
        try {
            return \Synth\Core\Entities\System\Readable::saveGameReadable(strtolower($reading['source']['origin_plugin']), $local,
                $reading['kind'], $reading['title'], $reading['text'], ['text_truncated' => $reading['text_truncated']], $db);
        } catch (\Throwable $failure) {
            throw new RuntimeException('reading_event_readable_write_failed', 0, $failure);
        }
    }

    // Only the addressed actor, as |Name|: history visibility matches this token, so no player-side reader and
    // no other NPC in the audience can recall the reading, in prompts or in diary inputs. A player-only reading
    // stores an empty token instead: an empty field matches no actor name (NativeHistorySql), so nobody recalls it.
    private static function people(array $payload): string
    {
        $name = str_replace('|', ' ', trim((string) ($payload['target']['display_name'] ?? '')));
        if ($name === '') {
            throw new DomainException('reading_event_target_required');
        }
        return '|' . $name . '|';
    }

    // The display names of the companions present (actor_states teammates), never the player or the addressed actor, who
    // already recalls the full row. At most MAX_COMPANIONS, in capture order.
    private static function companions(array $payload, string $playerName): array
    {
        $target = str_replace('|', ' ', trim((string) ($payload['target']['display_name'] ?? '')));
        $names = [];
        foreach ((array) ($payload['actor_states'] ?? []) as $state) {
            $name = is_array($state) && ($state['teammate'] ?? false) === true
                ? str_replace('|', ' ', trim((string) ($state['actor']['display_name'] ?? ''))) : '';
            if ($name !== '' && $name !== $playerName && $name !== $target && count($names) < self::MAX_COMPANIONS) {
                $names[$name] = $name;
            }
        }
        return array_values($names);
    }

    // Looks for the same event ID in this session; same content is a retry, different content a conflict.
    private static function alreadyRecorded($db, array $event, array $reading, array $player, array $input): bool
    {
        $payload = $event['payload'];
        try {
            $party = \Synth\Core\DbManager\Dao\HistoryEventDao::current($db)->readingEventParty((string) $event['session_id'], (int) $event['generation'],
                (string) $payload['playthrough_id'], (string) $reading['event_id'], max(0, (int) $payload['snapshot_sequence'] - self::RETRY_WINDOW));
        } catch (\Throwable $failure) {
            throw new RuntimeException('reading_event_history_read_failed', 0, $failure);
        }
        if ($party === null) {
            return false;
        }
        $previous = json_decode($party, true, flags: JSON_THROW_ON_ERROR);
        if (($previous['player'] ?? null) != $player || ($previous['input_event'] ?? null) != $input) {
            throw new DomainException('reading_event_conflict');
        }
        return true;
    }
}
