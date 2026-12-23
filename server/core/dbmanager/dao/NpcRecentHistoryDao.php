<?php

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/**
 * One NPC's recent history in one playthrough (the in-game NPC editor's History tab, CHIM 4's NpcRecentHistory), and the
 * editor notes a speaking NPC was told (its prompt reads them back). Public events are the NPC manager's event types that
 * name the NPC; editor notes are core_npc_editor_memory copies NpcEditorEventDao wrote for the NPC's actor identity.
 */
final class NpcRecentHistoryDao
{
    use UsesEntityManager;

    // The NPC manager's history event types (ui/api/synth_npc_manager.php).
    public const TYPES = ['im_alive', 'chat', 'infoaction', 'rpg_lvlup', 'rechat', 'quest', 'itemfound', 'inputtext', 'goodnight',
        'goodmorning', 'death', 'combatendmighty', 'combatend', 'lockpicked'];

    /**
     * Newest first, by game time then arrival. Rows keep only the event's own text; an editor note also counts its recipients.
     *
     * @param list<string> $excludedTypes event types the user hid from the event log
     * @return array{total: int, items: list<array{id: int, type: string, text: string, gamets: int, recipients: ?int}>}
     */
    public function page(string $playthroughId, string $npcName, int $actorIdentityId, array $excludedTypes, int $limit, int $offset): array
    {
        $events = ContextEventDao::current();
        $types = array_values(array_diff(self::TYPES, $excludedTypes));
        $rows = $this->connection()->fetchAllAssociative(
            'WITH matched AS (
                SELECT a.rowid AS id, a.type, a.data AS text, a.gamets, a.localts, NULL::int AS recipients
                  FROM public.core_context_event a
                  JOIN public.core_history_event h ON h.eventlog_rowid = a.rowid AND h.playthrough_id = :playthrough
                 WHERE a.type = ANY(CAST(:types AS text[])) AND ' . $events->peopleMatchSql($npcName, 'a.people') . '
                UNION ALL
                SELECT e.rowid, e.type, m.body, e.gamets, e.localts,
                       (SELECT count(*) FROM public.core_npc_editor_memory c WHERE c.history_event_id = h.id)::int
                  FROM public.core_npc_editor_memory m
                  JOIN public.core_history_event h ON h.id = m.history_event_id AND h.playthrough_id = :playthrough
                  JOIN public.core_context_event e ON e.rowid = h.eventlog_rowid AND e.type = \'npc_editor\'
                 WHERE m.actor_identity_id = :actor
             )
             SELECT (SELECT count(*) FROM matched) AS total, page.id, page.type, page.text, page.gamets, page.recipients
               FROM (SELECT 1) AS anchor LEFT JOIN LATERAL (
                   SELECT * FROM matched ORDER BY gamets DESC, localts DESC, id DESC LIMIT :limit OFFSET :offset
               ) page ON true',
            ['playthrough' => $playthroughId, 'types' => '{' . implode(',', $types) . '}', 'actor' => $actorIdentityId,
                'limit' => $limit, 'offset' => $offset]
        );
        $items = [];
        foreach ($rows as $row) {
            if ($row['id'] === null) {
                continue;
            }
            $items[] = ['id' => (int) $row['id'], 'type' => (string) $row['type'], 'text' => (string) ($row['text'] ?? ''),
                'gamets' => (int) $row['gamets'], 'recipients' => $row['recipients'] === null ? null : (int) $row['recipients']];
        }
        return ['total' => (int) ($rows[0]['total'] ?? 0), 'items' => $items];
    }

    /**
     * How many earlier requests the reader of this native history answered to the player aloud, counted up to $limit. $cte is a
     * native history CTE (NativeHistorySql); $requestId is the request being answered now, which never counts.
     */
    public function exchangesWithPlayer(string $cte, string $requestId, int $limit): int
    {
        return (int) $this->connection()->fetchOne(
            JsonbOperatorSql::plain($cte) . ' SELECT count(*) FROM (
                SELECT DISTINCT h.session_id, h.request_id FROM native_history n
                  JOIN public.core_history_event h ON h.id = n.history_event_id
                 WHERE n.type = \'chat\' AND n.speaker_identity_id = n.reader_identity_id
                   AND n.receipt_speech->>\'listener_identity_id\' = n.reader_player_id::text
                   AND h.request_id IS NOT NULL AND h.request_id <> :request
                 LIMIT ' . max(1, min(50, $limit)) . ') answered',
            ['request' => $requestId]
        );
    }

    /**
     * The newest editor notes the reader of this native history was told, oldest first. $cte is a native history CTE
     * (NativeHistorySql) whose native_history_scopes bound the read to the loaded save's ancestry.
     *
     * @return list<string>
     */
    public function notesForReader(string $cte, int $limit): array
    {
        $rows = $this->connection()->fetchFirstColumn(
            JsonbOperatorSql::plain($cte) . ' SELECT m.body FROM native_history_scopes s
                JOIN public.core_history_event h ON h.session_id = s.session_id AND h.generation = s.generation
                    AND h.playthrough_id = s.playthrough_id AND h.id <= s.cutoff
                JOIN public.core_npc_editor_memory m ON m.history_event_id = h.id AND m.actor_identity_id = s.reader_identity_id
               WHERE h.request_id IS NULL AND h.event_payload->>\'type\' = \'npc_editor\'
                 AND h.event_payload->>\'delivery_state\' = \'derived\' AND h.event_payload->>\'data\' <> ?
               ORDER BY (h.event_payload->>\'gamets\')::bigint DESC, h.id DESC LIMIT ' . max(1, min(20, $limit)),
            [NpcEditorEventDao::SIGHT]
        );
        return array_reverse(array_map('strval', $rows));
    }

    /**
     * What the reader noticed itself (NotableSights), read as notesForReader reads its notes, oldest first. With $load, also what
     * it noticed in that load after its newest context, from $since (game time) on.
     *
     * @param array{session_id: string, generation: int}|null $load
     * @return list<string>
     */
    public function sightsForReader(string $cte, int $limit, ?array $load = null, int $since = 0): array
    {
        $rows = $this->connection()->fetchFirstColumn(
            JsonbOperatorSql::plain($cte) . " SELECT m.body FROM native_history_scopes s
                JOIN public.core_history_event h ON h.session_id = s.session_id AND h.generation = s.generation
                    AND h.playthrough_id = s.playthrough_id AND (h.id <= s.cutoff OR (s.session_id = ? AND s.generation = ?))
                JOIN public.core_npc_editor_memory m ON m.history_event_id = h.id AND m.actor_identity_id = s.reader_identity_id
               WHERE h.request_id IS NULL AND h.event_payload->>'type' = 'npc_editor'
                 AND h.event_payload->>'delivery_state' = 'derived' AND h.event_payload->>'data' = ?
                 AND (h.event_payload->>'gamets')::bigint >= ?
               ORDER BY (h.event_payload->>'gamets')::bigint DESC, h.id DESC LIMIT " . max(1, min(200, $limit)),
            [$load['session_id'] ?? '', $load['generation'] ?? 0, NpcEditorEventDao::SIGHT, $since]
        );
        return array_reverse(array_map('strval', $rows));
    }
}
