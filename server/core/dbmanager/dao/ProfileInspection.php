<?php

// Read the same target and slotted choices as the scene panel in one bounded snapshot.
declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Synth\Core\Entities\System\Profile;

trait ProfileInspection
{
    /** Bind to the published target only. The settings view cannot choose an actor or database id. */
    public function inspectProfiles(array $request): array
    {
        return $this->inTransaction(function () use ($request): array {
            $db = $this->connection();
            $db->fetchOne('SELECT pg_advisory_xact_lock(hashtext(?))', [$request['session_id']]);
            $target = $db->fetchAssociative(
                "SELECT context_payload#>>'{target,form_id}' AS form_id,
                        context_payload#>>'{target,origin_plugin}' AS origin_plugin
                 FROM public.core_runtime_context ctx
                 WHERE EXISTS (SELECT 1 FROM public.core_actor_identity a
                    WHERE a.id=ctx.target_identity_id AND a.game='fo4' AND a.playthrough_id=ctx.playthrough_id
                      AND upper(a.full_form_id)=upper(ctx.context_payload#>>'{target,form_id}')
                      AND lower(a.origin_plugin)=lower(ctx.context_payload#>>'{target,origin_plugin}'))
                   AND session_id=? AND generation=? AND snapshot_sequence=?
                   AND context_payload#>>'{target,playthrough_id}'=playthrough_id
                   AND coalesce(context_payload#>>'{target,reference_kind}', 'placed')='placed'
                   AND NOT jsonb_exists(context_payload->'target', 'runtime_actor_id') FOR SHARE",
                [$request['session_id'], $request['generation'], $request['context_sequence']]
            );
            if (!$target || !$target['form_id'] || !$target['origin_plugin']) {
                throw new \DomainException();
            }
            $npc = $this->sceneNpc($request + $target);
            $assigned = (int) $db->fetchOne('SELECT profile_id FROM public.core_npc WHERE id=?', [$npc]);
            $rows = $db->fetchAllAssociative(
                "SELECT p.id, left(p.label,128) AS label, p.slot, p.default_npc,
                    p.llm_primary_id, p.llm_fallback_id,
                    jsonb_build_object('LLM_FALLBACK_ENABLED', p.metadata->'LLM_FALLBACK_ENABLED',
                        'LLM_FALLBACK_2_ID', p.metadata->'LLM_FALLBACK_2_ID',
                        'LLM_FALLBACK_3_ID', p.metadata->'LLM_FALLBACK_3_ID') AS metadata,
                    p.metadata->>'LLM_RANDOMIZER_ENABLED' AS rotation,
                    p.metadata->>'MIDDLE_TERM_MEMORY_ENABLED' AS memory,
                    a.id AS first, b.id AS second, c.id AS third, d.id AS fourth
                 FROM public.core_profiles p
                 LEFT JOIN public.core_llm_connector a ON a.id=p.llm_primary_id
                 LEFT JOIN public.core_llm_connector b ON b.id=p.llm_secondary_id
                 LEFT JOIN public.core_llm_connector c ON c.id=p.llm_tertiary_id
                 LEFT JOIN public.core_llm_connector d ON d.id=p.llm_quaternary_id
                 WHERE p.slot>0 OR p.id=? OR p.default_npc='1'
                 ORDER BY p.slot,p.id LIMIT 259 FOR SHARE OF p", [$assigned]
            );
            $default = $active = 0;
            $slots = 0;
            foreach ($rows as $row) {
                $id = (int) $row['id'];
                if ($id === $assigned) {
                    $active = $id;
                }
                if ($row['default_npc'] === '1' && (!$default || $id < $default)) {
                    $default = $id;
                }
                $slots += (int) ($row['slot'] > 0);
            }
            if ((!$active && !$default) || $slots > 256 || count($rows) >= 259) {
                throw new \DomainException();
            }
            $profiles = [];
            foreach ($rows as $row) {
                $id = (int) $row['id'];
                if ($row['slot'] <= 0 && $id !== ($active ?: $default)) {
                    continue;
                }
                $profiles[] = [
                    'id' => $id, 'label' => (string) $row['label'], 'slot' => max(0, (int) $row['slot']),
                    'current' => $id === ($active ?: $default), 'default' => $id === $default,
                    'models' => [isset($row['first']), isset($row['second']), isset($row['third']), isset($row['fourth'])],
                    'rotation' => filter_var($row['rotation'], FILTER_VALIDATE_BOOLEAN),
                    'memory' => in_array(strtolower(trim($row['memory'] ?? '')), ['1','t','true','yes','on'], true),
                    'backups' => count(Profile::dialogueFallbackConnectorIds($row)),
                ];
            }
            return ['assigned' => $active !== 0, 'profiles' => $profiles];
        });
    }
}
