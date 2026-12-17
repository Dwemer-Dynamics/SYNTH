<?php

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/** One newest-first window across the enrolled NPCs and the loaded save's four Background Life streams. */
final class BglHistoryDao
{
    use UsesEntityManager;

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
