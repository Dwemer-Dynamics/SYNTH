<?php

// Reads and replaces core_npc_perception, the newest cleaned perception scan of one NPC per playthrough
// (managers/ContextManager/NpcPerception), with what the newest picture of its view showed (managers/VisualContext/NpcView). No method begins a transaction.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/** Keeps one perception scan per NPC and playthrough. */
final class NpcPerceptionDao
{
    use UsesEntityManager;

    /** Stores the scan as the NPC's newest one. The plugin is keyed in lower case. */
    public function store(string $playthroughId, string $formId, string $plugin, string $sessionId, string $scanJson): void
    {
        $this->connection()->executeStatement(
            'INSERT INTO public.core_npc_perception (playthrough_id,actor_form_id,actor_plugin,session_id,scan)
             VALUES (?,?,?,?,CAST(? AS jsonb))
             ON CONFLICT (playthrough_id,actor_form_id,actor_plugin)
             DO UPDATE SET session_id=EXCLUDED.session_id, scan=EXCLUDED.scan, observed_at=clock_timestamp()',
            [$playthroughId, $formId, strtolower($plugin), $sessionId, $scanJson]
        );
    }

    /**
     * The NPC's stored scan when it is from $sessionId and at most $maxAgeSeconds old, or null.
     *
     * @return array{scan: string, observed_at: string}|null
     */
    public function recent(string $playthroughId, string $formId, string $plugin, string $sessionId, int $maxAgeSeconds): ?array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT scan::text AS scan, observed_at FROM public.core_npc_perception
             WHERE playthrough_id=? AND actor_form_id=? AND actor_plugin=? AND session_id=?
               AND observed_at >= clock_timestamp() - make_interval(secs => ?)',
            [$playthroughId, $formId, strtolower($plugin), $sessionId, max(0, $maxAgeSeconds)]
        );

        return $row === false ? null : $row;
    }

    /**
     * When the view of an NPC scanned in $sessionId was last pictured, in game time (null when never); null without a scan.
     *
     * @return array{view_gamets: int|string|null}|null
     */
    public function viewState(string $playthroughId, string $formId, string $plugin, string $sessionId): ?array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT view_gamets FROM public.core_npc_perception
             WHERE playthrough_id=? AND actor_form_id=? AND actor_plugin=? AND session_id=?',
            [$playthroughId, $formId, strtolower($plugin), $sessionId]
        );

        return $row === false ? null : $row;
    }

    /** Stores what the picture of the view showed ('' when it could not be told) beside the scan of the same session. */
    public function storeView(string $playthroughId, string $formId, string $plugin, string $sessionId, int $generation, int $gamets, string $text): void
    {
        $this->connection()->executeStatement(
            'UPDATE public.core_npc_perception SET view_text=?, view_session_id=session_id, view_generation=?, view_gamets=?, viewed_at=clock_timestamp()
             WHERE playthrough_id=? AND actor_form_id=? AND actor_plugin=? AND session_id=?',
            [$text, $generation, $gamets, $playthroughId, $formId, strtolower($plugin), $sessionId]
        );
    }

    /** The described view of the NPC from this session and generation, at most $maxAgeSeconds old; '' without one. */
    public function recentView(string $playthroughId, string $formId, string $plugin, string $sessionId, int $generation, int $maxAgeSeconds): string
    {
        return (string) $this->connection()->fetchOne(
            'SELECT view_text FROM public.core_npc_perception
             WHERE playthrough_id=? AND actor_form_id=? AND actor_plugin=? AND view_session_id=? AND view_generation=?
               AND viewed_at >= clock_timestamp() - make_interval(secs => ?)',
            [$playthroughId, $formId, strtolower($plugin), $sessionId, $generation, max(0, $maxAgeSeconds)]
        );
    }

    /**
     * Each NPC's newest scan in the save being played, or in the last scanned save when no game is running, newest first.
     *
     * @return list<array{name: string, scan: string, scanned_at: string}>
     */
    public function newest(int $limit): array
    {
        return $this->connection()->fetchAllAssociative(
            "SELECT COALESCE(who.name, p.actor_form_id) AS name, p.scan::text AS scan,
                    to_char(p.observed_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS scanned_at
             FROM public.core_npc_perception p
             LEFT JOIN LATERAL (
                SELECT NULLIF(btrim(a.display_name), '') AS name FROM public.core_actor_identity a
                WHERE a.playthrough_id = p.playthrough_id AND lower(a.origin_plugin) = p.actor_plugin
                  AND upper(a.full_form_id) = upper(p.actor_form_id)
                ORDER BY a.last_seen_at DESC LIMIT 1
             ) who ON true
             WHERE p.playthrough_id = COALESCE(
                (SELECT playthrough_id FROM public.core_runtime_session WHERE state = 'active' AND playthrough_id <> ''
                 ORDER BY updated_at DESC LIMIT 1),
                (SELECT playthrough_id FROM public.core_npc_perception ORDER BY observed_at DESC LIMIT 1))
             ORDER BY p.observed_at DESC, p.actor_plugin, p.actor_form_id LIMIT " . max(1, $limit)
        );
    }
}
