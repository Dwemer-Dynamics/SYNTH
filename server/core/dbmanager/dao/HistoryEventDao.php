<?php

// Reads core_history_event. Writes stay with the statements that own them, so this DAO only reads and holds no lock.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Synth\Core\Entities\Base\AbstractHistoryEvent;

/** Finds rows of core_history_event. */
class HistoryEventDao
{
    use UsesEntityManager;
    use TextRows;
    use FailSoftQueries;

    // Read only the observation rows owned by this admission, in insertion order. Never expose party or private metadata.
    public function recordedObservations(string $session, int $generation, int $sequence, string $playthrough, string $request): array {
        return $this->connection()->fetchAllAssociative(
            "SELECT eventlog_rowid AS event_id, event_payload->>'type' AS event_type,
                    event_payload->>'gamets' AS gamets, event_payload->>'data' AS data,
                    event_payload->>'people' AS people, event_payload->>'location' AS location
               FROM public.core_history_event
              WHERE session_id = ? AND generation = ? AND context_sequence = ? AND playthrough_id = ? AND request_id = ?
                AND event_payload->>'type' IN ('world_context','nearby_items','points_of_interest','quest_observation',
                    'quest_events','player_event','reading_event','world_event','actor_equipment','actor_resurrection',
                    'player_consume','backgroundchat')
              ORDER BY id",
            [$session, $generation, $sequence, $playthrough, $request]
        );
    }

    /** Read the loaded player's saved dialogue and its scope in one snapshot, without moving the saved frontier. */
    public function dashboardDialogue(object $db): ?array {
        $connection = $this->connection();
        return $this->inTransaction(function () use ($connection, $db): ?array {
            $connection->executeStatement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            $load = AiQuestDao::shared()->loadedSession();
            $context = $load ? AutomationDao::shared()->context($load) : null;
            if (!isset($context['history_event_id'])) {
                return null;
            }
            $session = $load['session_id'];
            $generation = (int) $load['active_generation'];
            $sequence = (int) $context['snapshot_sequence'];
            $player = RuntimeContextDao::shared()->savedPlayerIdentityId($session, $generation, $sequence);
            if ($player < 1) {
                return null;
            }

            // Reuse frozen ancestry and insertion-time player visibility. Require a public input origin.
            $history = NativeHistorySql::history($db, $session, $context['runtime_variant'], $generation, $sequence,
                '', null, true, false, null, 'diary', false, false, false, true);
            $lines = $connection->fetchFirstColumn(JsonbOperatorSql::plain($history) . "
                , sample AS (
                    SELECT n.data, jsonb_typeof(h.event_payload->'data') AS kind
                    FROM native_history n JOIN public.core_history_event h ON h.id = n.history_event_id
                    JOIN public.core_protocol_event p ON p.session_id = h.session_id AND p.generation = h.generation
                        AND p.request_id = h.request_id AND p.canonical_event->>'context_sequence' = h.context_sequence::text
                    -- Ordinary typed and transcribed inputs have no delivery state. Replies still need delivery evidence.
                    WHERE ((n.type = 'inputtext' AND (n.delivery_state IS NULL OR n.delivery_state = 'received'))
                        OR (n.type = 'chat' AND n.delivery_state IN ('emitted', 'spoken', 'presented')))
                      AND p.event_type IN ('input_text', 'input_audio')
                      AND jsonb_typeof(p.canonical_event->'payload') = 'object'
                      AND (NOT jsonb_exists(p.canonical_event->'payload', 'control')
                          OR p.canonical_event#>>'{payload,control,mode}' IN ('STANDARD', 'SHOUT'))
                      AND NOT jsonb_exists(h.event_payload, 'synth_dialogue_hearer_ids')
                      AND NOT jsonb_exists(h.event_payload, 'synth_witness_observation')
                      AND NOT jsonb_exists(h.event_payload, 'synth_wait_consequence')
                      AND COALESCE(n.data, '') !~* '^(The )?Narrator:|\\((whispering|speaking privately) to '
                    ORDER BY h.recorded_at DESC, h.id ASC LIMIT 10000
                )
                SELECT CASE WHEN SUM(octet_length(data)) OVER () <= 8388608 AND kind = 'string'
                            THEN data END AS line FROM sample");
            // A null marker rejects the complete sample before any counts leave the server.
            if (in_array(null, $lines, true)) {
                throw new \LengthException('Invalid or oversized dialogue sample.');
            }
            return [
                'playthrough_id' => $load['playthrough_id'],
                'load_id' => hash('sha256', json_encode([$load, $player, $context['anchor']], JSON_THROW_ON_ERROR)),
                'lines' => $lines,
            ];
        });
    }

    /** One row by its primary key, or null. */
    public function find(int|string $id): ?AbstractHistoryEvent
    {
        return $this->fresh()->find(AbstractHistoryEvent::class, $id);
    }

    // Reads over the saved-history CTE. $historyCte is the fixed WITH list built by synth_protocol_history_cte(); every value is bound.

    /**
     * Evidence for a relationship build preview: the newest $limit heard lines of one playthrough whose context snapshot had
     * $sourceIdentityId as the addressed NPC, newest first, each with the other characters of that snapshot's audience (never the
     * source or the player). $atOrBelowId bounds the window for a repeat read. Reads only; holds no lock.
     *
     * @return list<array{id: int, text: string, counterparts: list<int>}>
     */
    public function relationshipPreviewEvidence(string $playthroughId, int $sourceIdentityId, int $limit, ?int $atOrBelowId = null): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            "SELECT h.id, COALESCE(h.event_payload->>'data', '') AS text, c.audience_identity_ids, c.player_identity_id
               FROM public.core_history_event h
               JOIN public.core_runtime_context c ON c.session_id = h.session_id AND c.generation = h.generation
                AND c.snapshot_sequence = h.context_sequence AND c.playthrough_id = h.playthrough_id
              WHERE h.playthrough_id = :playthrough AND c.target_identity_id = :source
                AND (CAST(:upper AS bigint) IS NULL OR h.id <= CAST(:upper AS bigint))
                AND h.event_payload->>'type' IN ('inputtext', 'inputtext_s', 'chat', 'backgroundchat')
                AND COALESCE(h.event_payload->>'delivery_state', '') IN ('received', 'emitted', 'spoken', 'presented')
              ORDER BY h.id DESC LIMIT :limit",
            ['playthrough' => $playthroughId, 'source' => $sourceIdentityId, 'upper' => $atOrBelowId, 'limit' => max(1, min(400, $limit))],
            ['limit' => \Doctrine\DBAL\ParameterType::INTEGER]
        );
        $events = [];
        foreach ($rows as $row) {
            $audience = json_decode((string) $row['audience_identity_ids'], true);
            $counterparts = [];
            foreach (is_array($audience) ? $audience : [] as $id) {
                if (is_numeric($id) && (int) $id > 0 && (int) $id !== $sourceIdentityId && (int) $id !== (int) $row['player_identity_id']) {
                    $counterparts[(int) $id] = true;
                }
            }
            $events[] = ['id' => (int) $row['id'], 'text' => (string) $row['text'], 'counterparts' => array_keys($counterparts)];
        }

        return $events;
    }

    /** The reader identity of the first history scope the CTE resolves, or 0 when it resolves none. */
    public function scopeReaderIdentityId(string $historyCte): int
    {
        $historyCte = JsonbOperatorSql::plain($historyCte);
        return (int) $this->connection()->fetchOne($historyCte.' SELECT DISTINCT reader_identity_id FROM native_history_scopes LIMIT 1');
    }

    /**
     * The newest $limit event texts of the given types in the visible history, newest first. $visibleChatSql is the fixed delivery-state
     * condition built by synthBuildChatDeliveryStateSql(); chat events count only when it holds.
     *
     * @param list<string> $types
     * @return list<array<string, mixed>>
     */
    public function recentDataByType(string $historyCte, array $types, string $visibleChatSql, int $limit): array
    {
        $historyCte = JsonbOperatorSql::plain($historyCte);
        if ($types === []) return [];
        $marks = implode(',', array_fill(0, count($types), '?'));

        return $this->connection()->fetchAllAssociative(
            $historyCte."SELECT data FROM native_history WHERE type IN ({$marks})"
            ." AND (type<>'chat' OR {$visibleChatSql})"
            ." ORDER BY gamets DESC,ts DESC,rowid DESC LIMIT {$limit}",
            array_values($types)
        );
    }

    /**
     * The newest $limit dialogue lines (speech) the reader said or heard after $afterGamets, newest first, in the visible history.
     *
     * @return list<array<string, mixed>>
     */
    public function recentDialogueSince(string $historyCte, int $afterGamets, string $visibleChatSql, int $limit): array
    {
        $historyCte = JsonbOperatorSql::plain($historyCte);
        return $this->connection()->fetchAllAssociative(
            $historyCte."SELECT substring(data FROM position(':' IN data)+1) AS speech FROM native_history"
            ." WHERE type IN ('chat','inputtext','inputtext_s') AND gamets>".$afterGamets
            ." AND speaker_identity_id IN (reader_identity_id,reader_player_id)"
            ." AND (type<>'chat' OR {$visibleChatSql})"
            ." ORDER BY gamets DESC,ts DESC,rowid DESC LIMIT {$limit}"
        );
    }

    /** The in-game hours spanned by the newest $limit spoken chat events of the visible history, or 0 when there are none. */
    public function recentChatSpanHours(string $historyCte, int $limit): float
    {
        $historyCte = JsonbOperatorSql::plain($historyCte);
        $hours = $this->connection()->fetchOne(
            $historyCte."SELECT (MAX(gamets)-MIN(gamets))*0.0000024 AS hours
                FROM (SELECT gamets FROM native_history WHERE type='chat'
                    AND COALESCE(delivery_state,'spoken') IN ('emitted','spoken','presented')
                    ORDER BY gamets DESC,ts DESC,history_event_id DESC LIMIT {$limit}) recent_chat"
        );

        return $hours === false || $hours === null ? 0.0 : (float) $hours;
    }

    /** Rows ordered by primary key, at most $limit. @return list<AbstractHistoryEvent> */
    public function findAll(int $limit = 1000): array
    {
        return array_values($this->fresh()->getRepository(AbstractHistoryEvent::class)->findBy([], ['id' => 'ASC'], max(1, $limit)));
    }

    /**
     * A SQL boolean over history rows (columns type and history_event_id) that prefers dialogue rows of one conversation:
     * every non-dialogue row counts as preferred, a dialogue row only when its protocol event carries the conversation id.
     * The values are quoted literals, because the text is spliced into the caller's own history statement.
     */
    public function conversationRankSql(string $sessionId, string $conversationId): string
    {
        $session = $this->connection()->quote($sessionId);
        $conversation = $this->connection()->quote($conversationId);

        return "(type NOT IN ('chat','inputtext','inputtext_s','backgroundchat') OR EXISTS (SELECT 1 FROM public.core_history_event conv_h
            JOIN public.core_protocol_event conv_e ON conv_e.session_id=conv_h.session_id AND conv_e.request_id=conv_h.request_id
                AND conv_e.generation=conv_h.generation
            WHERE conv_h.id=history_event_id AND conv_h.session_id={$session}
                AND conv_e.canonical_event#>>'{payload,conversation_id}'={$conversation}))";
    }

    /**
     * The processed text inputs of one request at one context sequence, oldest first, at most two (a third would already be
     * ambiguous to the caller).
     *
     * @return list<array{id: string, event_payload: string}>
     */
    public function processedInputs(string $sessionId, int $generation, string $requestId, int $contextSequence, string $playthroughId): array
    {
        return self::textRows($this->connection()->fetchAllAssociative(
            "SELECT id,event_payload FROM public.core_history_event
                    WHERE session_id=:p1 AND generation=:p2 AND request_id=:p3 AND context_sequence=:p4
                        AND playthrough_id=:p5 AND event_payload->>'type' IN ('inputtext','inputtext_s')
                    ORDER BY id LIMIT 2",
            ['p1' => $sessionId, 'p2' => $generation, 'p3' => $requestId, 'p4' => $contextSequence, 'p5' => $playthroughId]
        ));
    }

    /** True when this event still carries exactly this payload type and data. */
    public function hasTypeAndData(int $id, string $type, string $data): bool
    {
        return $this->connection()->fetchOne(
            "SELECT 1 FROM public.core_history_event WHERE id=:p1 AND event_payload->>'type'=:p2 AND event_payload->>'data'=:p3",
            ['p1' => $id, 'p2' => $type, 'p3' => $data]
        ) !== false;
    }

    /**
     * How many of $sourceIds are visible relationship sources. $visibleCte is the reader's visibility CTE chain ending in
     * `relationship_visible_sources` (built by the relationship manager from the saved frontier; it contains the jsonb `?` operator, so
     * this statement binds no parameters and the ids are validated integers).
     *
     * @param list<int> $sourceIds
     */
    public function visibleSourceCount(string $visibleCte, array $sourceIds): int
    {
        return (int) $this->connection()->fetchOne(
            $visibleCte.'SELECT count(*) AS n FROM relationship_visible_sources WHERE history_event_id IN ('.implode(',', array_map('intval', $sourceIds)).')'
        );
    }

    /**
     * The newest ten visible dialogue events (oldest first) the reader's frozen relationship evaluation may quote. $visibleCte is the
     * reader's visibility CTE chain; the statement binds no parameters (see visibleSourceCount()).
     *
     * @return list<array{history_event_id: string, type: string|null, data: string|null}>
     */
    public function recentVisibleEvents(string $visibleCte): array
    {
        $rows = self::textRows($this->connection()->fetchAllAssociative(
            $visibleCte."SELECT h.history_event_id,h.type,h.data FROM native_history h JOIN relationship_visible_sources s USING(history_event_id)
                    ORDER BY h.gamets DESC NULLS LAST,h.ts DESC NULLS LAST,h.history_event_id DESC LIMIT 10"
        ));

        return array_reverse($rows);
    }

    /**
     * The reader's own frontier row (depth 1 of the saved ancestry) for the request's saved context, or null. $historyCte is the
     * history visibility CTE chain ending in `native_ancestry`; the statement binds no parameters (see visibleSourceCount()).
     *
     * @return array<string, string|null>|null
     */
    public function readerFrontier(string $historyCte): ?array
    {
        return self::textRow($this->connection()->fetchAssociative($historyCte.'SELECT * FROM native_ancestry WHERE depth=1'));
    }

    /**
     * The first-observation input of a witnessed dialogue observation of this owner while its generation is the active one:
     * its input JSON, null when there is none, false when the read failed.
     */
    public function observedDialogueInput(string $sessionId, int $generation, string $playthroughId, string $observationId): string|null|false
    {
        try {
            $row = $this->connection()->fetchAssociative(
                "SELECT h.event_payload->'synth_witness_observation'->'input' AS input
                 FROM public.core_history_event h JOIN public.core_runtime_session s ON s.session_id = h.session_id
                 WHERE h.session_id = :session AND h.generation = :generation AND h.playthrough_id = :playthrough
                   AND h.event_payload->'synth_witness_observation'->>'observation_id' = :observation
                   AND s.active_generation = h.generation AND s.state = 'active' LIMIT 1",
                ['session' => $sessionId, 'generation' => $generation, 'playthrough' => $playthroughId, 'observation' => $observationId]
            );
        } catch (\Doctrine\DBAL\Exception) {
            return false;
        }

        return $row === false ? null : (string) $row['input'];
    }

    /**
     * The witnessed dialogue observations of this owner recorded in the last $seconds while its generation is the active one,
     * newest first, at most eight: each row's observation binding (JSON text) and the milliseconds since it was recorded.
     * False when the read failed.
     *
     * @return list<array{observation: string, elapsed_ms: mixed}>|false
     */
    public function recentObservedDialogues(string $sessionId, int $generation, string $playthroughId, int $seconds): array|false
    {
        try {
            return $this->connection()->fetchAllAssociative(
                "SELECT h.event_payload->'synth_witness_observation' AS observation,
                        EXTRACT(EPOCH FROM (clock_timestamp()-h.recorded_at))*1000 AS elapsed_ms
                 FROM public.core_history_event h JOIN public.core_runtime_session s ON s.session_id = h.session_id
                 WHERE h.session_id = :session AND h.generation = :generation AND h.playthrough_id = :playthrough
                   AND h.event_payload->'synth_witness_observation'->>'schema' = 'synth.dialogue.observed.v1'
                   AND h.recorded_at > clock_timestamp() - make_interval(secs => :seconds)
                   AND s.active_generation = h.generation AND s.state = 'active'
                 ORDER BY h.id DESC LIMIT 8",
                ['session' => $sessionId, 'generation' => $generation, 'playthrough' => $playthroughId, 'seconds' => $seconds]
            );
        } catch (\Doctrine\DBAL\Exception) {
            return false;
        }
    }

    /**
     * Publishes a witnessed dialogue as a background-chat context event and its history row in one statement, against the
     * active runtime context. True when the history row was written, false when the context is not active or the statement failed.
     */
    public function publishObservedDialogue(string $sessionId, int $generation, int $snapshotSequence, string $playthroughId, string $requestId, string $text, int $gameTimeTicks, int $localTime, string $location, string $observationJson, string $hearerIdsJson): bool
    {
        try {
            $row = $this->connection()->fetchAssociative(
                "WITH captured AS (
                    SELECT c.session_id, c.generation, c.snapshot_sequence, c.playthrough_id
                      FROM public.core_runtime_context c JOIN public.core_runtime_session s USING (session_id)
                     WHERE c.session_id = :session AND c.generation = :generation AND c.snapshot_sequence = :sequence AND c.playthrough_id = :playthrough
                       AND s.active_generation = c.generation AND s.state = 'active'
                ), publication AS (
                    INSERT INTO public.core_context_event(type, data, sess, gamets, localts, ts, people, location, party, delivery_state,
                        synth_session_id, synth_generation, synth_context_sequence, synth_request_id)
                    SELECT 'backgroundchat', :text, playthrough_id, :ticks, :localts, :localts, '', :location, CAST(:observation AS jsonb), 'received',
                        session_id, generation, snapshot_sequence, :request FROM captured RETURNING *
                ) INSERT INTO public.core_history_event
                    (session_id, generation, context_sequence, request_id, playthrough_id, eventlog_rowid, event_payload)
                    SELECT synth_session_id, synth_generation, synth_context_sequence, synth_request_id, sess, rowid,
                        to_jsonb(publication)||jsonb_build_object('synth_witness_observation', CAST(:observation AS jsonb), 'synth_dialogue_hearer_ids', CAST(:hearers AS jsonb))
                      FROM publication RETURNING id",
                ['session' => $sessionId, 'generation' => $generation, 'sequence' => $snapshotSequence, 'playthrough' => $playthroughId,
                 'request' => $requestId, 'text' => $text, 'ticks' => $gameTimeTicks, 'localts' => $localTime, 'location' => $location,
                 'observation' => $observationJson, 'hearers' => $hearerIdsJson]
            );
        } catch (\Doctrine\DBAL\Exception) {
            return false;
        }

        return $row !== false;
    }

    /**
     * The party JSON of the newest earlier quest_observation row of this owner before this snapshot sequence: null when none,
     * false when the read failed.
     */
    public function previousQuestObservationParty(string $sessionId, int $generation, string $playthroughId, int $beforeSequence): string|null|false
    {
        try {
            $row = $this->connection()->fetchAssociative(
                "SELECT event_payload->'party' AS party FROM public.core_history_event
                  WHERE session_id = ? AND generation = ? AND playthrough_id = ?
                    AND context_sequence < ? AND event_payload->>'type'='quest_observation'
                  ORDER BY id DESC LIMIT 1",
                [$sessionId, $generation, $playthroughId, $beforeSequence]
            );
        } catch (\Doctrine\DBAL\Exception) {
            return false;
        }

        return $row === false ? null : (string) $row['party'];
    }

    /** The party JSON of this owner's quest_events batch with this id: null when none, false when the read failed. */
    public function questBatchParty(string $sessionId, int $generation, string $playthroughId, string $batchId): string|null|false
    {
        try {
            $row = $this->connection()->fetchAssociative(
                "SELECT (event_payload->>'party')::jsonb AS party
                   FROM public.core_history_event WHERE session_id = ? AND generation = ? AND playthrough_id = ?
                    AND event_payload->>'type'='quest_events'
                    AND (event_payload->>'party')::jsonb->>'batch_id' = ? LIMIT 1",
                [$sessionId, $generation, $playthroughId, $batchId]
            );
        } catch (\Doctrine\DBAL\Exception) {
            return false;
        }

        return $row === false ? null : (string) $row['party'];
    }

    /** The party JSON of an earlier player_event history row with this event id for this owner: null when none, false when the read failed. */
    public function playerEventParty(string $sessionId, int $generation, string $playthroughId, string $eventId): string|null|false
    {
        try {
            $row = $this->connection()->fetchAssociative(
                "SELECT (event_payload->>'party')::jsonb AS party FROM public.core_history_event
                 WHERE session_id = :session AND generation = :generation AND playthrough_id = :playthrough AND event_payload->>'type' = 'player_event'
                   AND (event_payload->>'party')::jsonb->>'event_id' = :event LIMIT 1",
                ['session' => $sessionId, 'generation' => $generation, 'playthrough' => $playthroughId, 'event' => $eventId]
            );
        } catch (\Doctrine\DBAL\Exception) {
            return false;
        }

        return $row === false ? null : (string) $row['party'];
    }

    /**
     * The acknowledged player_event history row a still-recent active context points at, with the milliseconds elapsed since it
     * was recorded: array{party: string, elapsed_ms: mixed}, null when there is none, false when the read failed.
     *
     * @return array<string, mixed>|null|false
     */
    public function recentPlayerEventEvidence(string $sessionId, int $generation, int $contextSequence, string $eventId): array|null|false
    {
        try {
            $row = $this->connection()->fetchAssociative(
                "SELECT (h.event_payload->>'party')::jsonb AS party,
                        EXTRACT(EPOCH FROM (clock_timestamp()-h.recorded_at))*1000 AS elapsed_ms
                 FROM public.core_runtime_context c
                 JOIN public.core_runtime_session r ON r.session_id=c.session_id AND r.active_generation=c.generation
                    AND r.playthrough_id=c.playthrough_id AND r.state='active'
                 JOIN public.core_actor_activation a ON a.session_id=c.session_id AND a.generation=c.generation
                    AND a.actor_identity_id=c.target_identity_id AND a.state='active'
                 JOIN public.core_history_event h ON h.session_id=c.session_id AND h.generation=c.generation
                    AND h.playthrough_id=c.playthrough_id AND h.id<=c.history_event_id
                    AND h.context_sequence<=c.snapshot_sequence AND h.event_payload->>'type'='player_event'
                    AND (h.event_payload->>'party')::jsonb->>'event_id'=:event
                 JOIN public.core_runtime_context original ON original.session_id=h.session_id AND original.generation=h.generation
                    AND original.snapshot_sequence=h.context_sequence AND original.player_identity_id=c.player_identity_id
                 WHERE c.session_id=:session AND c.generation=:generation AND c.snapshot_sequence=:sequence
                   AND c.received_at BETWEEN clock_timestamp()-interval '10 seconds' AND clock_timestamp()",
                ['session' => $sessionId, 'generation' => $generation, 'sequence' => $contextSequence, 'event' => $eventId]
            );
        } catch (\Doctrine\DBAL\Exception) {
            return false;
        }

        return $row === false ? null : $row;
    }

    /**
     * The party document (as JSON text) of the reading event with this event id, recorded in this session and playthrough at or
     * after $minSequence; null when none.
     */
    public function readingEventParty(string $sessionId, int $generation, string $playthroughId, string $eventId, int $minSequence): ?string
    {
        $party = $this->connection()->fetchOne(
            "SELECT (event_payload->>'party')::jsonb AS party FROM public.core_history_event
             WHERE session_id = ? AND generation = ? AND playthrough_id = ? AND event_payload->>'type' = 'reading_event'
               AND context_sequence >= ? AND (event_payload->>'party')::jsonb->>'event_id' = ? LIMIT 1",
            [$sessionId, $generation, $playthroughId, $minSequence, $eventId]
        );

        return $party === false ? null : (string) $party;
    }

    /**
     * The party documents (as JSON text) of these world event history rows, by history event id, for folding the prompt
     * history (NativeHistoryFold). Ids that are not world events are left out; at most 512 ids are read.
     *
     * @param list<int> $ids
     * @return array<int, string>
     */
    public function worldEventParties(array $ids): array
    {
        $ids = array_slice(array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0))), 0, 512);
        if ($ids === []) {
            return [];
        }
        $rows = $this->connection()->fetchAllKeyValue(
            "SELECT id, event_payload->>'party' FROM public.core_history_event
             WHERE id IN (" . implode(',', $ids) . ") AND event_payload->>'type' = 'world_event'"
        );
        $parties = [];
        foreach ($rows as $id => $party) {
            if (is_string($party)) {
                $parties[(int) $id] = $party;
            }
        }

        return $parties;
    }

    /**
     * Which of these history rows hold the narrator's account of a Smart Wait (PrivateNarratorDao); at most 512 ids are read.
     *
     * @param array<int, mixed> $ids
     * @return list<int>
     */
    public function smartWaitIds(array $ids): array
    {
        $ids = array_slice(array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0))), 0, 512);
        if ($ids === []) {
            return [];
        }

        return array_map('intval', $this->connection()->fetchFirstColumn(
            "SELECT id FROM public.core_history_event
             WHERE id IN (" . implode(',', $ids) . ") AND event_payload->>'synth_smart_wait_source' = 'smart_wait'"
        ));
    }

    /**
     * The party document (as JSON text) of the world event with this event id, recorded in this session and playthrough at or
     * after $minSequence; null when none.
     */
    public function worldEventParty(string $sessionId, int $generation, string $playthroughId, string $eventId, int $minSequence): ?string
    {
        $party = $this->connection()->fetchOne(
            "SELECT (event_payload->>'party')::jsonb AS party FROM public.core_history_event
             WHERE session_id = ? AND generation = ? AND playthrough_id = ? AND event_payload->>'type' = 'world_event'
               AND context_sequence >= ? AND (event_payload->>'party')::jsonb->>'event_id' = ? LIMIT 1",
            [$sessionId, $generation, $playthroughId, $minSequence, $eventId]
        );

        return $party === false ? null : (string) $party;
    }

    /**
     * The party document (as JSON text) and the milliseconds since it was recorded of the world event with this event id in
     * this session and playthrough; null when none, false when the read failed.
     *
     * @return array{party: string, elapsed_ms: string}|null|false
     */
    public function worldEventEvidence(string $sessionId, int $generation, string $playthroughId, string $eventId): array|null|false
    {
        try {
            $row = $this->connection()->fetchAssociative(
                "SELECT (event_payload->>'party')::jsonb AS party, EXTRACT(EPOCH FROM (clock_timestamp()-recorded_at))*1000 AS elapsed_ms
                 FROM public.core_history_event
                 WHERE session_id = ? AND generation = ? AND playthrough_id = ? AND event_payload->>'type' = 'world_event'
                   AND (event_payload->>'party')::jsonb->>'event_id' = ? ORDER BY id LIMIT 1",
                [$sessionId, $generation, $playthroughId, $eventId]
            );
        } catch (\Doctrine\DBAL\Exception) {
            return false;
        }

        return $row === false ? null : $row;
    }

    /**
     * The items ("FORM_ID|origin_plugin", form id upper-cased, plugin lower-cased) of this playthrough's player_consume rows
     * recorded in the last $seconds real seconds; false when the read failed.
     *
     * @return list<string>|false
     */
    public function recentPlayerConsumeItems(string $playthroughId, int $seconds): array|false
    {
        try {
            return $this->connection()->fetchFirstColumn(
                "SELECT DISTINCT upper(item->>'form_id')||'|'||lower(item->>'origin_plugin')
                 FROM (SELECT event_payload FROM public.core_history_event
                        WHERE playthrough_id = :playthrough AND event_payload->>'type' = 'player_consume'
                          AND recorded_at > clock_timestamp() - make_interval(secs => :seconds)
                        ORDER BY id DESC LIMIT 16) h,
                      jsonb_array_elements((h.event_payload->>'party')::jsonb->'items') item",
                ['playthrough' => $playthroughId, 'seconds' => $seconds]
            );
        } catch (\Doctrine\DBAL\Exception) {
            return false;
        }
    }

    /**
     * The base forms ("FORM|plugin") a playthrough's items_harvested lines told in the last $seconds real seconds; false when
     * they cannot be read. Newest 16 lines only.
     *
     * @return list<string>|false
     */
    public function recentHarvestedItems(string $playthroughId, int $seconds): array|false
    {
        try {
            return $this->connection()->fetchFirstColumn(
                "SELECT DISTINCT upper(item->>'form_id')||'|'||lower(item->>'origin_plugin')
                 FROM (SELECT (event_payload->>'party')::jsonb AS party FROM public.core_history_event
                        WHERE playthrough_id = :playthrough AND event_payload->>'type' = 'world_event'
                          AND recorded_at > clock_timestamp() - make_interval(secs => :seconds)
                          AND (event_payload->>'party')::jsonb->'input_event'->>'kind' = 'items_harvested'
                        ORDER BY id DESC LIMIT 16) h,
                      jsonb_array_elements(COALESCE(h.party->'told_items', h.party->'input_event'->'items')) item",
                ['playthrough' => $playthroughId, 'seconds' => $seconds]
            );
        } catch (\Doctrine\DBAL\Exception) {
            return false;
        }
    }

    /**
     * Visible public player-witnessed history rows from [$fromGamets, $toGamets] before a Smart Wait, newest first.
     * Reuses the claimed snapshot's saved ancestry and player-perspective visibility; excludes events at or after the
     * wait snapshot, private whispers, legacy narrator lines, pending/hidden rows and internal observation records.
     *
     * @param array<string, mixed> $event The v2 narrator_turn wire event.
     * @return list<array{id: int, type: string, data: string, party: ?string, gamets: int}>
     */
    public function smartWaitBeforeWait(array $event, int $fromGamets, int $toGamets, ?object $db = null, int $limit = 32): array
    {
        if (($event['protocol_version'] ?? 1) !== 2) {
            return [];
        }
        $session = trim(strval($event['session_id'] ?? ''));
        $variant = trim(strval($event['runtime_variant'] ?? ''));
        $generation = intval($event['generation'] ?? 0);
        $sequence = intval($event['context_sequence'] ?? 0);
        if ($session === '' || $variant === '' || $generation < 1 || $sequence < 1 || $fromGamets < 1 || $toGamets < $fromGamets) {
            return [];
        }

        $connection = $this->connection();
        $escaper = ($db !== null && method_exists($db, 'escapeLiteral')) ? $db : new class($connection) {
            public function __construct(private readonly \Doctrine\DBAL\Connection $connection)
            {
            }

            public function escapeLiteral(mixed $value): string
            {
                return (string) $this->connection->quote((string) $value);
            }
        };

        $history = NativeHistorySql::history(
            $escaper,
            $session,
            $variant,
            $generation,
            $sequence,
            '',
            null,
            true,
            false,
            null,
            'diary',
            false,
            false,
            false,
            true
        );

        $rows = $connection->fetchAllAssociative(
            JsonbOperatorSql::plain($history) . "
            SELECT n.history_event_id AS id, n.type, n.data, n.party, n.gamets
              FROM native_history n
              JOIN public.core_history_event h ON h.id = n.history_event_id
             WHERE n.gamets IS NOT NULL
               AND n.gamets >= :from_gamets
               AND n.gamets <= :to_gamets
               AND NOT (h.session_id = :skip_session AND h.generation = :skip_generation AND h.context_sequence >= :skip_sequence)
               AND jsonb_typeof(h.event_payload->'data') = 'string'
               AND COALESCE(h.event_payload->>'show_in_history', 'true') <> 'false'
               AND NOT jsonb_exists(h.event_payload, 'synth_witness_observation')
               AND NOT jsonb_exists(h.event_payload, 'synth_wait_consequence')
               AND (
                   (n.type = 'chat' AND COALESCE(n.delivery_state, 'spoken') IN ('emitted', 'spoken', 'presented', 'interrupted'))
                   OR (n.type IN ('inputtext', 'inputtext_s', 'backgroundchat', 'world_event', 'player_event', 'player_consume',
                                  'reading_event', 'actor_resurrection', 'death', 'combatendmighty', 'itemfound', 'lockpicked',
                                  'quest', 'location', 'infoaction')
                       AND (n.delivery_state IS NULL OR n.delivery_state IN ('received', 'emitted', 'spoken', 'presented')))
               )
               AND COALESCE(n.data, '') !~* '^\\s*(The )?Narrator:'
               AND COALESCE(n.data, '') !~* '\\((whispering|speaking privately) to '
               AND COALESCE(n.data, '') NOT LIKE '#%MEMORY%'
               AND COALESCE(n.data, '') NOT ILIKE '%sSubtitle%'
               AND COALESCE(n.data, '') NOT ILIKE '%sSpeakerName%'
               AND NOT EXISTS (
                   SELECT 1 FROM public.core_protocol_event p
                    WHERE p.session_id = h.session_id AND p.generation = h.generation AND p.request_id = h.request_id
                      AND p.canonical_event#>>'{payload,control,mode}' IN ('WHISPER', 'NARRATOR')
               )
             ORDER BY n.gamets DESC, n.ts DESC NULLS LAST, n.history_event_id DESC
             LIMIT :limit",
            [
                'from_gamets' => $fromGamets,
                'to_gamets' => $toGamets,
                'skip_session' => $session,
                'skip_generation' => $generation,
                'skip_sequence' => $sequence,
                'limit' => max(1, min(64, $limit)),
            ],
            [
                'from_gamets' => \Doctrine\DBAL\ParameterType::INTEGER,
                'to_gamets' => \Doctrine\DBAL\ParameterType::INTEGER,
                'skip_generation' => \Doctrine\DBAL\ParameterType::INTEGER,
                'skip_sequence' => \Doctrine\DBAL\ParameterType::INTEGER,
                'limit' => \Doctrine\DBAL\ParameterType::INTEGER,
            ]
        );

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'type' => (string) ($row['type'] ?? ''),
            'data' => (string) ($row['data'] ?? ''),
            'party' => isset($row['party']) && is_string($row['party']) ? $row['party'] : null,
            'gamets' => (int) $row['gamets'],
        ], $rows);
    }

    /**
     * Publishes a native wait consequence in one statement: an emitted infoaction context event and the history event that wraps
     * it together with the consequence document. Throws when the statement fails.
     */
    public function publishWaitConsequence(string $message, string $playthroughId, int $gameTime, int $now, string $location, string $sessionId, int $generation,
        int $contextSequence, string $requestId, string $consequenceJson): void
    {
        $this->connection()->executeStatement(
            "WITH publication AS (INSERT INTO public.core_context_event (type, data, sess, gamets, localts, ts, people, location, party, delivery_state,
                    synth_session_id, synth_generation, synth_context_sequence, synth_request_id)
                VALUES ('infoaction', ?, ?, ?, ?, ?, '', ?, '', 'emitted', ?, ?, ?, ?) RETURNING *)
             INSERT INTO public.core_history_event (session_id, generation, context_sequence, request_id, playthrough_id, eventlog_rowid, event_payload)
             SELECT synth_session_id, synth_generation, synth_context_sequence, synth_request_id, CAST(? AS text), rowid,
                    to_jsonb(publication) || jsonb_build_object('synth_wait_consequence', CAST(? AS jsonb))
             FROM publication",
            [$message, $playthroughId, $gameTime, $now, $now, $location, $sessionId, $generation, $contextSequence, $requestId, $playthroughId, $consequenceJson]
        );
    }
}
