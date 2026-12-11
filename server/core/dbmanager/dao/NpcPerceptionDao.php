<?php

// Reads and replaces core_npc_perception, the newest cleaned perception scan of one NPC per playthrough
// (managers/ContextManager/NpcPerception). No method begins a transaction.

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
}
