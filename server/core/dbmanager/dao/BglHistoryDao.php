<?php

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/** One newest-first window across the enrolled NPCs and the loaded save's four Background Life streams. */
final class BglHistoryDao
{
    use UsesEntityManager;

    // Pin all readers to the completed flat receipt and one consistent, read-only snapshot.
    public function nativePage(array $input, \Closure $project): array
    {
        return $this->inTransaction(function () use ($input, $project): array {
            $db = $this->connection();
            $db->executeStatement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            $ok = $db->fetchOne(<<<'SQL'
                SELECT 1
                FROM public.core_runtime_session r
                JOIN public.core_runtime_context c ON c.session_id = r.session_id AND c.generation = r.active_generation
                   AND c.playthrough_id = r.playthrough_id AND c.history_event_id IS NOT NULL
                JOIN public.core_protocol_event p ON p.session_id = c.session_id AND p.generation = c.generation
                   AND p.request_id = ? AND p.event_type = 'context' AND p.canonical_event->>'protocol_version' = '2'
                   AND p.canonical_event->>'runtime_variant' = r.runtime_variant AND p.canonical_event->>'type' = 'context'
                   AND p.canonical_event->>'session_id' = p.session_id AND p.canonical_event->>'request_id' = p.request_id
                   AND p.canonical_event->>'generation' = p.generation::text AND p.canonical_event->>'turn_id' = p.turn_id
                   AND p.canonical_event->'payload' = c.context_payload
                JOIN public.core_request_execution e ON e.session_id = p.session_id AND e.request_id = p.request_id
                   AND e.generation = p.generation AND e.turn_id = p.turn_id AND e.event_type = 'context'
                   AND e.request_sha256 = p.event_sha256 AND e.state = 'complete'
                WHERE r.session_id = ? AND r.active_generation = ? AND r.playthrough_id = ? AND r.state = 'active'
                  AND r.game = 'fo4' AND r.runtime_variant = 'flat' AND r.playthrough_id <> 'unknown'
                  AND r.playthrough_id NOT LIKE 'unbound:%' AND c.snapshot_sequence = ? AND c.player_identity_id > 0
                  AND c.context_payload->>'snapshot_sequence' = c.snapshot_sequence::text
                  AND c.context_payload->>'playthrough_id' = r.playthrough_id
                  AND c.context_payload#>>'{player,playthrough_id}' = r.playthrough_id
                  AND r.capabilities @> '["menu.profile_scene.v1","control.menu","menu.profile_bgl.v1"]'::jsonb
                  AND NOT EXISTS (SELECT 1 FROM public.core_runtime_context newer WHERE newer.session_id = c.session_id
                      AND newer.generation = c.generation AND newer.snapshot_sequence > c.snapshot_sequence)
                SQL, [$input['context_request_id'], $input['session_id'], $input['generation'],
                    $input['playthrough_id'], $input['context_sequence']]);
            if (!$ok) {
                throw new \DomainException();
            }

            return $project();
        });
    }

    // Join the acknowledged audience by ordinal. Count conflicting forms before matching plugins.
    public function observations(array $input): array
    {
        return $this->connection()->fetchAllAssociative(<<<'SQL'
            WITH captured AS (
                SELECT context_payload AS payload, audience_identity_ids AS ids, player_identity_id AS player
                FROM public.core_runtime_context
                WHERE session_id = ? AND generation = ? AND snapshot_sequence = ? AND playthrough_id = ?
            ), members AS (
                SELECT member, ids->(ordinal::int - 1) AS identity_id, player,
                    count(*) OVER (PARTITION BY upper(member->>'form_id')) AS copies
                FROM captured, jsonb_array_elements(CASE WHEN jsonb_typeof(payload->'audience') = 'array'
                    THEN payload->'audience' END) WITH ORDINALITY AS audience(member, ordinal)
            ), states AS (
                SELECT state, state->'actor' AS actor,
                    count(*) OVER (PARTITION BY upper(state#>>'{actor,form_id}')) AS copies
                FROM captured, jsonb_array_elements(CASE WHEN jsonb_typeof(payload->'actor_states') = 'array'
                    THEN payload->'actor_states' END) AS items(state)
            )
            SELECT a.full_form_id AS form, a.origin_plugin AS plugin,
                CASE WHEN jsonb_typeof(state->'in_combat') = 'boolean' THEN state->>'in_combat' END AS combat
            FROM members m
            JOIN states s ON upper(actor->>'form_id') = upper(member->>'form_id')
            JOIN public.core_actor_identity a ON upper(a.full_form_id) = upper(actor->>'form_id')
                AND lower(a.origin_plugin) = lower(actor->>'origin_plugin')
                AND to_jsonb(a.id) = m.identity_id AND a.id <> m.player
            WHERE m.copies = 1 AND s.copies = 1 AND a.game = 'fo4' AND a.playthrough_id = ?
              AND a.full_form_id ~ '^0x(?!FF|00000014|00000000)[0-9A-F]{8}$'
              AND a.full_form_id = actor->>'form_id' AND a.full_form_id = member->>'form_id'
              AND a.origin_plugin <> '' AND to_jsonb(a.origin_plugin) = actor->'origin_plugin'
              AND actor->'origin_plugin' = member->'origin_plugin'
              AND to_jsonb(a.playthrough_id) = actor->'playthrough_id'
              AND actor->'playthrough_id' = member->'playthrough_id'
            SQL, [$input['session_id'], $input['generation'], $input['context_sequence'],
                $input['playthrough_id'], $input['playthrough_id']]);
    }

    public function newest(string $playthrough, array $load, array $forms): array
    {
        // Resolve both sides of a meeting before limiting. A shared meeting appears once, even with both NPCs enrolled.
        // Within a transaction the closing letters and diary follow meetings, actions and the opening thought.
        $entry = BglLifeDao::visible('x');
        $sent = BglLifeDao::visible('p');
        $read = BglLifeDao::visible('r');
        $met = BglLifeDao::visible('c');
        $activity = BglLifeDao::visible('a');
        return $this->connection()->fetchAllAssociative(
            BglLifeDao::lineage() . ",
            selected AS (
                SELECT npc_form_id FROM public.core_bgl_enrollment
                WHERE playthrough_id = :playthrough AND state = 'enrolled' AND npc_form_id = ANY(CAST(:forms AS text[]))
            )
            SELECT * FROM (
                SELECT x.id, x.gamets, x.created_at, x.npc_form_id, x.kind,
                       jsonb_build_object('title', x.title, 'text', x.body, 'place', x.location_name) AS detail
                FROM public.core_bgl_entry x JOIN selected USING (npc_form_id)
                WHERE x.playthrough_id = :playthrough AND $entry
                UNION ALL
                SELECT p.id, p.gamets, p.created_at, p.npc_form_id, 'sent',
                       jsonb_build_object('text', p.body, 'arrives', p.arrives_gamets, 'read',
                           EXISTS (SELECT 1 FROM public.core_bgl_run r WHERE r.id = p.read_run_id
                               AND r.playthrough_id = p.playthrough_id AND r.npc_form_id = p.npc_form_id AND $read))
                FROM public.core_bgl_player_letter p JOIN selected USING (npc_form_id)
                WHERE p.playthrough_id = :playthrough AND $sent
                UNION ALL
                SELECT c.id, c.gamets, c.created_at, coalesce(first_npc.npc_form_id, second_npc.npc_form_id), 'meeting',
                       jsonb_build_object('place', c.place_name, 'summary', c.summary, 'lines', c.lines,
                           'partner', CASE WHEN first_npc.npc_form_id IS NULL THEN c.npc_name
                                           WHEN c.other_form_id IS NULL THEN 'you' ELSE c.other_name END)
                FROM public.core_bgl_encounter c
                LEFT JOIN selected first_npc ON first_npc.npc_form_id = c.npc_form_id
                LEFT JOIN selected second_npc ON second_npc.npc_form_id = c.other_form_id
                WHERE c.playthrough_id = :playthrough AND $met
                  AND (first_npc.npc_form_id IS NOT NULL OR second_npc.npc_form_id IS NOT NULL)
                UNION ALL
                SELECT a.id, a.gamets, a.created_at, a.npc_form_id, 'activity',
                       jsonb_build_object('npc_name', a.npc_name, 'action', a.action, 'status', a.status,
                           'refusal', a.refusal, 'place_name', a.place_name, 'other_name', a.other_name,
                           'goods', a.goods, 'goods_count', a.goods_count, 'caps', a.caps, 'reason', a.reason)
                FROM public.core_bgl_activity a JOIN selected USING (npc_form_id)
                WHERE a.playthrough_id = :playthrough AND $activity
            ) history
            ORDER BY gamets DESC, created_at DESC,
                CASE kind WHEN 'sent' THEN 6 WHEN 'letter' THEN 6 WHEN 'diary' THEN 5 WHEN 'meeting' THEN 4
                    WHEN 'activity' THEN CASE WHEN detail->>'action' IN ('travel', 'socialize') THEN 3 ELSE 2 END
                    ELSE 1 END DESC,
                id DESC, kind LIMIT 100",
            BglLifeDao::loadParameters($playthrough, $load) + ['forms' => '{' . implode(',', $forms) . '}']
        );
    }
}
