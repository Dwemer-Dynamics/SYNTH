<?php

// Stores and reads the private thought an NPC kept about one of its own dialogue lines (managers/PrivateThoughts).
//
// Thoughts live in core_npc_private_thought, a table of their own keyed by the heard history row (ON DELETE CASCADE), so no
// entity, edit API, history reader, memory or biography worker, extension payload or event projection reads them by accident.
// There is deliberately no ORM entity and no findAll(): only this DAO reads the table.
//
// A thought is attached once: one per history row, and one per session, request and owner NPC. Every insert reads its target
// in the same statement and only accepts a dialogue line of that session and request said by the owner:
// - a line enrolled for a delivery receipt that is still open (core_dialogue_utterance.state 'generated'): the thought waits
//   on the line; migration Version20261208140000 binds it to the heard history row, or deletes it when the line closes unheard;
// - a heard history row (receipt spoken or presented, or an emission-time row of a line without receipts).
// A missing, closed-unheard or foreign target inserts nothing. Reads join the history row again and return a thought only
// while that row is a chat line of the owner's playthrough in a delivered state. No method begins a transaction.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;

/** Finds and changes rows of core_npc_private_thought. */
final class PrivateThoughtDao
{
    use UsesEntityManager;

    // A history row (alias h) that counts as a delivered chat line. Receipt rows are spoken or presented; a line without
    // receipts keeps its emission state (emitted, or none on an old row).
    private const DELIVERED_SQL = "h.event_payload->>'type' = 'chat' "
        . "AND COALESCE(h.event_payload->>'delivery_state', 'spoken') IN ('emitted', 'spoken', 'presented')";

    // The route (alias rr) was said by the owner NPC n: its speaker is n's actor identity.
    private const ROUTE_OWNER_SQL = 'EXISTS (SELECT 1 FROM public.core_actor_identity a WHERE a.id = n.actor_identity_id '
        . "AND upper(a.full_form_id) = upper(rr.speaker->>'form_id') AND lower(a.origin_plugin) = lower(rr.speaker->>'origin_plugin'))";

    /** The playthrough of one runtime context snapshot, or null. */
    public function playthroughOf(string $sessionId, int $generation, int $contextSequence): ?string
    {
        $value = $this->connection()->fetchOne(
            'SELECT playthrough_id FROM public.core_runtime_context WHERE session_id = ? AND generation = ? AND snapshot_sequence = ?',
            [$sessionId, $generation, $contextSequence]
        );

        return $value === false || $value === null ? null : (string) $value;
    }

    /**
     * The owner's first line of one request, oldest route first: line_id, the enrolled utterance's state (null when the line
     * was not enrolled) and the history utterance id its heard row carries. Null when the owner said no routed line.
     *
     * @return array{line_id: string, state: ?string, utterance_id: string}|null
     */
    public function firstRoutedLine(string $sessionId, string $requestId, int $ownerNpcId): ?array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT rr.line_id, u.state, COALESCE(rr.utterance_id, rr.line_id) AS utterance_id
             FROM public.core_dialogue_route rr
             JOIN public.core_npc n ON n.id = :owner AND n.actor_identity_id IS NOT NULL
             LEFT JOIN public.core_dialogue_utterance u ON u.session_id = rr.session_id AND u.request_id = rr.request_id
                AND u.line_id = rr.line_id
             WHERE rr.session_id = :session AND rr.request_id = :request AND ' . self::ROUTE_OWNER_SQL . '
             ORDER BY rr.created_at, rr.line_id LIMIT 1',
            ['owner' => $ownerNpcId, 'session' => $sessionId, 'request' => $requestId],
            ['owner' => ParameterType::INTEGER]
        );
        if ($row === false) {
            return null;
        }

        return ['line_id' => (string) $row['line_id'], 'state' => $row['state'] === null ? null : (string) $row['state'],
            'utterance_id' => (string) $row['utterance_id']];
    }

    /**
     * The id of the heard history row of one request carrying this utterance id, or of the owner's first chat row when
     * $utteranceId is null (a line said before routes: its text starts with "<owner name>:"). Null when there is none.
     */
    public function heardRow(string $sessionId, string $requestId, ?string $utteranceId, string $ownerName): ?int
    {
        $condition = $utteranceId === null
            ? "AND starts_with(lower(h.event_payload->>'data'), lower(:name) || ':')"
            : "AND h.event_payload->>'utterance_id' = :utterance";
        $parameters = ['session' => $sessionId, 'request' => $requestId];
        if ($utteranceId === null) {
            $parameters['name'] = $ownerName;
        } else {
            $parameters['utterance'] = $utteranceId;
        }
        $id = $this->connection()->fetchOne(
            'SELECT h.id FROM public.core_history_event h
             WHERE h.session_id = :session AND h.request_id = :request AND ' . self::DELIVERED_SQL . ' ' . $condition . '
             ORDER BY h.id LIMIT 1',
            $parameters
        );

        return $id === false ? null : (int) $id;
    }

    /**
     * Keeps a thought on an enrolled line whose delivery is still open; returns whether it was stored.
     *
     * The utterance is read FOR SHARE in the same statement, which conflicts with the receipt's FOR UPDATE: a receipt that came
     * first is waited for and the row is checked again, so a closed line stores nothing (the caller then looks for its heard
     * row). A receipt that comes later waits for this insert, and the bind or purge trigger then sees the thought.
     */
    public function waitOnLine(string $sessionId, string $requestId, string $lineId, int $ownerNpcId, string $ownerName, string $thought): bool
    {
        return $this->connection()->executeStatement(
            'INSERT INTO public.core_npc_private_thought (session_id, request_id, line_id, playthrough_id, owner_npc_id, owner_name, thought)
             SELECT u.session_id, u.request_id, u.line_id, c.playthrough_id, n.id, CAST(:name AS text), CAST(:thought AS text)
             FROM public.core_dialogue_utterance u
             JOIN public.core_runtime_context c ON c.session_id = u.session_id AND c.generation = u.generation
                AND c.snapshot_sequence = u.context_sequence
             JOIN public.core_npc n ON n.id = :owner AND n.actor_identity_id = u.speaker_identity_id
             WHERE u.session_id = :session AND u.request_id = :request AND u.line_id = :line AND u.state = \'generated\'
             FOR SHARE OF u
             ON CONFLICT DO NOTHING',
            ['name' => $ownerName, 'thought' => $thought, 'owner' => $ownerNpcId, 'session' => $sessionId, 'request' => $requestId,
                'line' => $lineId],
            ['owner' => ParameterType::INTEGER]
        ) === 1;
    }

    /** Attaches a thought to one heard history row of this session and request; returns whether it was stored. */
    public function attachToRow(int $historyEventId, string $sessionId, string $requestId, int $ownerNpcId, string $ownerName, string $thought): bool
    {
        return $this->connection()->executeStatement(
            'INSERT INTO public.core_npc_private_thought
                (history_event_id, session_id, request_id, playthrough_id, owner_npc_id, owner_name, thought, bound_at)
             SELECT h.id, h.session_id, h.request_id, h.playthrough_id, n.id, CAST(:name AS text), CAST(:thought AS text), clock_timestamp()
             FROM public.core_history_event h JOIN public.core_npc n ON n.id = :owner
             WHERE h.id = :id AND h.session_id = :session AND h.request_id = :request AND ' . self::DELIVERED_SQL . '
             FOR SHARE OF h
             ON CONFLICT DO NOTHING',
            ['name' => $ownerName, 'thought' => $thought, 'owner' => $ownerNpcId, 'id' => $historyEventId, 'session' => $sessionId,
                'request' => $requestId],
            ['owner' => ParameterType::INTEGER, 'id' => ParameterType::INTEGER]
        ) === 1;
    }

    /**
     * The owner's thoughts on the given history rows, newest row first, by history event id, at most $limit. Only bound
     * thoughts of this playthrough on delivered chat rows count; any other id is ignored, so a caller cannot widen the read.
     *
     * @param list<int> $historyEventIds
     * @return array<int, string>
     */
    public function findForOwner(string $playthroughId, int $ownerNpcId, array $historyEventIds, int $limit): array
    {
        if ($historyEventIds === [] || $limit < 1) {
            return [];
        }
        $rows = $this->connection()->fetchAllKeyValue(
            'SELECT t.history_event_id, t.thought FROM public.core_npc_private_thought t
             JOIN public.core_history_event h ON h.id = t.history_event_id
             WHERE t.history_event_id IN (:ids) AND t.playthrough_id = :playthrough AND t.owner_npc_id = :owner
                AND h.playthrough_id = t.playthrough_id AND ' . self::DELIVERED_SQL . '
             ORDER BY t.history_event_id DESC LIMIT :limit',
            ['ids' => $historyEventIds, 'playthrough' => $playthroughId, 'owner' => $ownerNpcId, 'limit' => $limit],
            ['ids' => ArrayParameterType::INTEGER, 'owner' => ParameterType::INTEGER, 'limit' => ParameterType::INTEGER]
        );
        $thoughts = [];
        foreach ($rows as $id => $thought) {
            $thoughts[(int) $id] = (string) $thought;
        }

        return $thoughts;
    }

    /**
     * The owner's name and thought kept with one delivered Event Log line (core_context_event rowid) of a playthrough, for the
     * local viewer, or null.
     *
     * @return array{owner: string, text: string}|null
     */
    public function findForViewer(string $playthroughId, int $eventlogRowid): ?array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT t.owner_name, t.thought FROM public.core_npc_private_thought t
             JOIN public.core_history_event h ON h.id = t.history_event_id
             WHERE h.eventlog_rowid = :rowid AND t.playthrough_id = :playthrough AND h.playthrough_id = t.playthrough_id
                AND ' . self::DELIVERED_SQL,
            ['rowid' => $eventlogRowid, 'playthrough' => $playthroughId],
            ['rowid' => ParameterType::INTEGER]
        );

        return $row === false ? null : ['owner' => (string) $row['owner_name'], 'text' => (string) $row['thought']];
    }

    /**
     * Which of these Event Log rows (core_context_event rowids) carry a thought, with their playthrough, for the Event Log's
     * reveal buttons. The thought text is not read.
     *
     * @param list<int> $eventlogRowids
     * @return array<int, string> rowid => playthrough id
     */
    public function markedRows(array $eventlogRowids): array
    {
        if ($eventlogRowids === []) {
            return [];
        }
        $rows = $this->connection()->fetchAllKeyValue(
            'SELECT h.eventlog_rowid, t.playthrough_id FROM public.core_npc_private_thought t
             JOIN public.core_history_event h ON h.id = t.history_event_id
             WHERE h.eventlog_rowid IN (:rowids) AND h.playthrough_id = t.playthrough_id AND ' . self::DELIVERED_SQL,
            ['rowids' => $eventlogRowids],
            ['rowids' => ArrayParameterType::INTEGER]
        );
        $marked = [];
        foreach ($rows as $rowid => $playthrough) {
            $marked[(int) $rowid] = (string) $playthrough;
        }

        return $marked;
    }
}
