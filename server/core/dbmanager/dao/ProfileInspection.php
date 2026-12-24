<?php

// Inspect slotted choices and guard the one supported assigned-profile change.
declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

trait ProfileInspection
{
    /** Bind to the published target only. The settings view cannot choose an actor or database id. */
    public function inspectProfiles(array $request): array
    {
        return $this->inTransaction(function () use ($request): array {
            $db = $this->connection();
            $save = $request['type'] === 'settings.profiles.save.v1';
            if ($request['management']) {
                require_once __DIR__ . '/../SchemaMigrations.php';
                $request['management'] = \Synth\Core\Doctrine\SchemaMigrations::pinRecordedVersion(
                    $db, \Synth\Core\Doctrine\SchemaMigrations::BASELINE_VERSION
                ) && $this->profileOwnershipReady();
            }
            if ($request['management'] || $save) {
                // Follow admission order. Serialize this session and exclude init, without blocking ordinary traffic.
                $db->executeStatement("SET LOCAL lock_timeout = '250ms'");
                if (!$request['management']
                    || !$db->fetchOne('SELECT pg_try_advisory_xact_lock(hashtext(?))::int', [$request['session_id']])
                    || !$db->fetchOne('SELECT pg_try_advisory_xact_lock_shared(1178682196, 1)::int')
                    || !RuntimeContextDao::current()->canReadGlobals($request, true)) {
                    throw new \DomainException();
                }
            } else {
                $db->fetchOne('SELECT pg_advisory_xact_lock(hashtext(?))', [$request['session_id']]);
            }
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
            $edit = null;
            if ($assigned > 0 && $request['management']) {
                $init = RuntimeContextDao::current()->globalsRevision($request, true, 'general', []);
                if ($init !== '') {
                    $edit = $this->memoryRevision($request, $npc, $assigned, $init);
                }
            }
            if ($save) {
                $nonce = $db->fetchOne(
                    'SELECT nonce FROM public.core_native_profiles_edit WHERE session_id=? FOR UPDATE NOWAIT',
                    [$request['session_id']]
                );
                if (!$nonce || $edit === null || !hash_equals(hash('sha256', $nonce.$edit), $request['expected'])) {
                    throw new \DomainException();
                }
                $previous = $edit;
                // Match profiles.js. The profile stores its own choice, which wins over the global setting.
                $changed = $db->executeStatement(
                    "UPDATE public.core_profiles SET metadata = CASE WHEN ? = 1
                        THEN metadata || '{\"MIDDLE_TERM_MEMORY_ENABLED\":\"1\"}'::jsonb
                        ELSE metadata || '{\"MIDDLE_TERM_MEMORY_ENABLED\":\"0\"}'::jsonb END
                     WHERE id=? AND (coalesce(metadata->>'MIDDLE_TERM_MEMORY_ENABLED',
                         (SELECT config_value FROM public.core_config_setting WHERE scope = 'general' AND config_key = 'MIDDLE_TERM_MEMORY_ENABLED'), '') IN ('1','true')) <> (? = 1)",
                    [(int) $request['memory'], $assigned, (int) $request['memory']]
                );
                $edit = $this->memoryRevision($request, $npc, $assigned, $init);
                if ($changed !== 1 || $edit === null || $edit === $previous) {
                    throw new \DomainException();
                }
            }
            // Editable snapshots lock the assignment separately. Other profiles can still be edited on the web.
            $rows = $db->fetchAllAssociative(
                "SELECT p.id, left(p.label,128) AS label, p.slot, p.default_npc,
                    p.llm_primary_id, p.llm_fallback_id,
                    jsonb_build_object('LLM_FALLBACK_ENABLED', p.metadata->'LLM_FALLBACK_ENABLED',
                        'LLM_FALLBACK_2_ID', p.metadata->'LLM_FALLBACK_2_ID',
                        'LLM_FALLBACK_3_ID', p.metadata->'LLM_FALLBACK_3_ID') AS metadata,
                    p.metadata->>'LLM_RANDOMIZER_ENABLED' AS rotation,
                    COALESCE(p.metadata->>'MIDDLE_TERM_MEMORY_ENABLED',
                        (SELECT config_value FROM public.core_config_setting WHERE scope = 'general' AND config_key = 'MIDDLE_TERM_MEMORY_ENABLED')) AS memory,
                    a.id AS first, b.id AS second, c.id AS third, d.id AS fourth
                 FROM public.core_profiles p
                 LEFT JOIN public.core_llm_connector a ON a.id=p.llm_primary_id
                 LEFT JOIN public.core_llm_connector b ON b.id=p.llm_secondary_id
                 LEFT JOIN public.core_llm_connector c ON c.id=p.llm_tertiary_id
                 LEFT JOIN public.core_llm_connector d ON d.id=p.llm_quaternary_id
                 WHERE p.slot>0 OR p.id=? OR p.default_npc='1'
                 ORDER BY p.slot,p.id LIMIT 259" . ($request['management'] ? '' : ' FOR SHARE OF p'), [$assigned]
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
            if ($edit !== null) {
                // Revoke outstanding drafts across openings even when recovery saw identical rows.
                // Keep the new owner and any profile change in this transaction.
                $next = $db->fetchOne(
                    'INSERT INTO public.core_native_profiles_edit (session_id, nonce) VALUES (?, gen_random_uuid())
                     ON CONFLICT (session_id) DO UPDATE SET nonce=EXCLUDED.nonce RETURNING nonce',
                    [$request['session_id']]
                );
                if (!$next) {
                    throw new \DomainException();
                }
                $edit = hash('sha256', $next.$edit);
            }
            if ($edit !== null && (!$active || !RuntimeContextDao::current()->canReadGlobals($request, true)
                || RuntimeContextDao::current()->globalsRevision($request, true, 'general', []) !== $init
                || ($save && array_column($rows, 'memory', 'id')[$active] !== ($request['memory'] ? '1' : '0')))) {
                throw new \DomainException();
            }
            return ['active' => $active, 'default' => $default, 'rows' => $rows, 'edit' => $edit];
        });
    }

    // Check only this grant relation under the migration pin. A retained table alone never enables edits.
    private function profileOwnershipReady(): bool
    {
        return (bool) $this->connection()->fetchOne(<<<'SQL'
            SELECT 1 FROM pg_catalog.pg_class t
             WHERE t.oid=to_regclass('public.core_native_profiles_edit') AND t.relkind='r' AND t.relpersistence='p' AND NOT t.relrowsecurity
               AND (SELECT count(*)=1 AND bool_and(i.indisprimary AND i.indisvalid AND i.indisready)
                      FROM pg_catalog.pg_index i WHERE i.indrelid=t.oid)
               AND has_table_privilege(t.oid,'SELECT') AND has_table_privilege(t.oid,'INSERT')
               AND has_table_privilege(t.oid,'UPDATE')
               AND (SELECT array_agg(a.attname::text || ':' || a.atttypid::regtype::text ORDER BY a.attname)
                      FROM pg_catalog.pg_attribute a WHERE a.attrelid=t.oid AND a.attnum>0 AND NOT a.attisdropped
                     HAVING bool_and(a.attnotnull AND NOT a.atthasdef AND a.attgenerated='' AND a.attidentity=''))
                   = ARRAY['nonce:uuid','session_id:text']
               AND (SELECT array_agg(pg_get_constraintdef(c.oid) ORDER BY c.contype)
                      FROM pg_catalog.pg_constraint c WHERE c.conrelid=t.oid
                     HAVING bool_and(c.convalidated AND NOT c.condeferrable))
                   = ARRAY['FOREIGN KEY (session_id) REFERENCES core_runtime_session(session_id) ON DELETE CASCADE',
                           'PRIMARY KEY (session_id)']
            SQL);
    }

    /** sceneNpc already holds the assignment. Lock only its slotted profile and reject noncanonical flags. */
    private function memoryRevision(array $request, int $npc, int $assigned, string $init): ?string
    {
        $version = $this->connection()->fetchAssociative(
            "SELECT n.id, n.actor_identity_id, n.xmin::text AS assignment_version, p.id AS profile,
                    p.slot, p.xmin::text AS profile_version, p.ctid::text AS tuple
             FROM public.core_npc n JOIN public.core_profiles p ON n.profile_id=p.id
             WHERE n.id=? AND p.id=? AND p.slot>0 AND jsonb_typeof(p.metadata)='object'
               AND (p.metadata->'MIDDLE_TERM_MEMORY_ENABLED' IS NULL
                    OR (p.metadata->'MIDDLE_TERM_MEMORY_ENABLED')::text IN ('true','false','1','0','\"1\"','\"0\"'))
             FOR SHARE OF p NOWAIT",
            [$npc, $assigned]
        );
        return $version ? hash('sha256', json_encode([$version, $init, $request['session_id'], $request['generation'],
            $request['playthrough_id'], $request['context_request_id'], $request['context_sequence'], $request['opening']],
            JSON_THROW_ON_ERROR)) : null;
    }
}
