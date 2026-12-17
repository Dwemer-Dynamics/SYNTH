<?php

// Game records and separately owned dashboard overrides.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Doctrine\DBAL\Exception as DbalException;
use Synth\Core\Entities\Base\AbstractFaction;

/** Finds rows of core_faction. */
class FactionDao
{
    use UsesEntityManager;
    use UsesFactionLoad;

    /**
     * Called inside the context claim while the session is locked. Read the admitted snapshot
     * and its own validated init, never the replaceable global plugin list. The ingress checks
     * formid_prefix against compile indexes and rejects duplicate owners and prefixes.
     */
    public function observeFactions(string $session, int $generation, int $sequence): array {
        $rows = $this->connection()->fetchFirstColumn(<<<'SQL'
            WITH latest_init AS (
                SELECT session_id,generation,canonical_event AS init,event_sha256
                FROM public.core_protocol_event WHERE event_type='init' ORDER BY id DESC LIMIT 1
            ), capture AS (
                SELECT i.*,s.runtime_variant,c.snapshot_sequence,c.context_payload AS payload
                FROM latest_init i
                JOIN public.core_runtime_session s ON s.session_id=i.session_id AND s.active_generation=i.generation
                JOIN public.core_runtime_context c ON c.session_id=i.session_id AND c.generation=i.generation
                WHERE i.session_id=? AND i.generation=? AND c.snapshot_sequence=?
                  AND s.game='fo4' AND s.state='active' AND s.runtime_variant=i.init->>'runtime_variant'
                  AND s.playthrough_id=c.playthrough_id AND c.playthrough_id=c.context_payload->>'playthrough_id'
                  AND (c.history_event_id IS NOT NULL OR i.init->>'protocol_version'='1')
                  AND c.context_payload->>'snapshot_sequence'=c.snapshot_sequence::text
                  AND s.capabilities @> '["context.actor_factions","context.loaded_plugins"]'::jsonb
                  AND NOT EXISTS (SELECT 1 FROM public.core_runtime_context newer
                      WHERE newer.session_id=c.session_id AND newer.generation=c.generation
                        AND newer.playthrough_id=c.playthrough_id AND newer.snapshot_sequence>c.snapshot_sequence)
            ), owners AS (
                SELECT lower(p->>'plugin_name') AS plugin,p->>'formid_prefix' AS prefix
                FROM capture CROSS JOIN LATERAL jsonb_array_elements(init#>'{payload,plugins}') p
                WHERE (p->>'formid_prefix'='00')=(lower(p->>'plugin_name')='fallout4.esm')
                  AND (p->>'formid_prefix' ~ '^(0[0-9A-F]|[1-9A-E][0-9A-F]|F[0-9A-D])$'
                       OR (runtime_variant='flat' AND p->>'formid_prefix' ~ '^FE[A-F0-9]{3}$'))
                  AND p->>'plugin_name' ~* '^[^/\\|[:cntrl:]]{1,251}\.(esp|esm|esl)$'
            ), actors AS (
                SELECT c.session_id,c.generation,c.snapshot_sequence,c.runtime_variant,c.event_sha256,
                       c.init->>'protocol_version' AS version,actor_no,a,a->>'faction_observation' AS observation
                FROM capture c CROSS JOIN LATERAL jsonb_array_elements(payload->'actor_states')
                    WITH ORDINALITY AS actor(a,actor_no)
                WHERE upper(a#>>'{actor,form_id}') <> '0X00000014'
                  AND a#>>'{actor,playthrough_id}'=payload->>'playthrough_id'
                  AND a->>'faction_observation' IN ('effective','base_only')
                  AND coalesce(a->>'faction_completeness','partial') IN ('complete','partial')
                  AND EXISTS (SELECT 1 FROM owners)
            ), samples AS (
                SELECT actor_no,member_no,m,upper(substr(m->>'form_id',3)) AS rid
                FROM actors CROSS JOIN LATERAL jsonb_array_elements(a->'factions')
                    WITH ORDINALITY AS member(m,member_no)
                WHERE m->>'form_id' ~ '^0x[A-Fa-f0-9]{8}$' AND jsonb_typeof(m->'rank')='number'
                  AND m->>'rank' ~ '^[0-9]+$' AND btrim(m->>'display_name') <> ''
            ), verified AS (
                SELECT * FROM samples JOIN owners
                    ON plugin=lower(m->>'origin_plugin') AND left(rid,length(prefix))=prefix
                WHERE substr(rid,length(prefix)+1) !~ '^0+$'
            ), aliases AS (
                INSERT INTO public.core_faction_observation
                    (plugin,local_formid,game_name,editor_id,session_id,generation,snapshot_sequence,
                     runtime_variant,init_sha256,observation)
                SELECT DISTINCT plugin,lpad(substr(rid,length(prefix)+1),8,'0'),btrim(m->>'display_name'),
                       btrim(m->>'editor_id'),session_id,generation,snapshot_sequence,runtime_variant,event_sha256,observation
                FROM verified JOIN actors USING (actor_no)
                WHERE version='2'
                ORDER BY 1,2,3,4,10
                ON CONFLICT DO NOTHING
            ), memberships AS (
                SELECT actor_no,jsonb_agg(m ORDER BY member_no) AS members FROM verified GROUP BY actor_no
            )
            SELECT a || jsonb_build_object('factions',coalesce(members,'[]'::jsonb),
                'faction_completeness',CASE WHEN jsonb_array_length(a->'factions') > jsonb_array_length(members)
                    THEN 'partial' ELSE coalesce(a->>'faction_completeness','partial') END)
            FROM actors LEFT JOIN memberships USING (actor_no)
            WHERE members IS NOT NULL OR (a->'factions'='[]'::jsonb AND a->>'faction_completeness'='complete')
            ORDER BY actor_no
            SQL, [$session,$generation,$sequence]);
        return array_map(static fn(string $row): array => json_decode($row, true, flags: JSON_THROW_ON_ERROR), $rows);
    }

    /** One row by its primary key, or null. */
    public function find(string $formid): ?AbstractFaction
    {
        return $this->fresh()->find(AbstractFaction::class, $formid);
    }

    /** Rows ordered by primary key, at most $limit. @return list<AbstractFaction> */
    public function findAll(int $limit = 1000): array
    {
        return array_values($this->fresh()->getRepository(AbstractFaction::class)->findBy([], ['formid' => 'ASC'], max(1, $limit)));
    }

    /** Empties the faction table (a full replace from the game). False when the statement fails. */
    public function truncate(): bool
    {
        try {
            $this->connection()->executeStatement('TRUNCATE TABLE public.core_faction');
        } catch (DbalException $error) {
            return false;
        }

        return true;
    }

    /** Stores one faction by formid, replacing its name and vendor container. False when the statement fails. */
    public function upsert(string $name, string $formid, string $vendorCont): bool
    {
        try {
            $this->connection()->executeStatement(
                'INSERT INTO public.core_faction (name, formid, vendor_cont) VALUES (?, ?, ?) '
                .'ON CONFLICT (formid) DO UPDATE SET name = EXCLUDED.name, vendor_cont = EXCLUDED.vendor_cont',
                [$name, $formid, $vendorCont]
            );
        } catch (DbalException $error) {
            return false;
        }

        return true;
    }

    /** Replaces one faction's market stock (JSON text), caps and the player's rank. False when the statement fails. */
    public function updateStock(string $formid, string $stockJson, int $caps, int $playerRank): bool
    {
        try {
            $this->connection()->executeStatement(
                'UPDATE public.core_faction SET stock = CAST(? AS jsonb), caps = ?, player_rank = ? WHERE formid = ?',
                [$stockJson, $caps, $playerRank, $formid]
            );
        } catch (DbalException $error) {
            return false;
        }

        return true;
    }

    /** Name rows of the factions whose form id equals one of these exactly. Throws on a database error. @param list<string> $formIds @return list<array<string, mixed>> */
    public function nameRowsByExactFormIds(array $formIds): array
    {
        if ($formIds === []) {
            return [];
        }

        return $this->connection()->fetchAllAssociative(
            'SELECT name FROM public.core_faction WHERE formid IN ('.implode(', ', array_fill(0, count($formIds), '?')).')',
            array_map('strval', array_values($formIds))
        );
    }

    /**
     * Faction names for the given (already upper-cased) form ids. Throws when the table is unreadable, as older
     * installs can reach this before the faction migration.
     *
     * @param list<string> $formIds
     * @return list<string>
     */
    public function namesByFormIds(array $formIds): array
    {
        $in = implode(',', array_fill(0, count($formIds), '?'));

        return array_map('strval', $this->connection()->fetchFirstColumn(
            'SELECT name FROM public.core_faction WHERE upper(formid) IN ('.$in.')',
            array_values($formIds)
        ));
    }

    /**
     * Stable identities only. A missing or ambiguous manifest prefix cannot own a user edit.
     * Only fixed base-game slots can identify world records without an actor observation.
     */
    public function catalogue(?array $memberships = null): array {
        $world = <<<'SQL'
            -- The feed has no manifest epoch. Even a matching name cannot prove a movable slot's owner.
            WITH world AS (
                SELECT p.plugin, lpad(substr(f.formid,3),8,'0') AS local_formid,
                       f.name AS game_name, f.vendor_cont, f.formid
                FROM public.core_faction f CROSS JOIN (
                    SELECT min(plugin_name) AS plugin FROM public.core_plugins
                    WHERE NOT is_light AND formid_prefix='00'
                    HAVING count(*)=1 AND lower(min(plugin_name))='fallout4.esm'
                ) p
                WHERE f.formid ~ '^00[A-F0-9]{6}$'
            )
            SQL;
        // Limit the evidence to requested identities before grouping. An editor read needs all of them.
        $scope = $memberships === null ? '' : <<<'SQL'
                    AND EXISTS (SELECT 1 FROM requested r
                        WHERE lower(r.plugin)=lower(m->>'plugin') AND r.local_formid=m->>'local_formid')
            SQL;
        $worldScope = $memberships === null ? '' : <<<'SQL'
                WHERE EXISTS (SELECT 1 FROM requested r
                    WHERE lower(r.plugin)=lower(w.plugin) AND r.local_formid=w.local_formid)
            SQL;
        $currentInit = self::CURRENT_INIT;
        $records = $world . <<<SQL
            , requested AS (
                SELECT * FROM jsonb_to_recordset(CAST(? AS jsonb))
                    AS r(plugin text, local_formid text, game_name text, editor_id text)
            ), observed AS (
                SELECT a.id, m->>'plugin' AS plugin, m->>'local_formid' AS local_formid,
                       m->>'name' AS game_name, m->>'editor_id' AS editor_id
                FROM public.core_actor_identity a
                CROSS JOIN LATERAL jsonb_array_elements(CASE WHEN jsonb_typeof(metadata->'factions')='array'
                    THEN metadata->'factions' ELSE '[]'::jsonb END) m
                WHERE a.game='fo4' AND upper(a.full_form_id) <> '0X00000014'
                    AND metadata->>'faction_observation' IN ('effective','base_only')
                    AND (metadata->'faction_completeness' IS NULL
                        OR metadata->>'faction_completeness' IN ('complete','partial'))
                    $scope
                    AND (left(m->>'formid',2)='00') = (lower(m->>'plugin')='fallout4.esm')
                    AND (m->'stable_key' IS NULL OR m->>'stable_key' = (m->>'plugin') || '|' || (m->>'local_formid'))
                    AND jsonb_typeof(m->'rank')='number' AND m->>'rank' ~ '^[0-9]+$'
                    AND m->>'formid' ~ '^[A-F0-9]{8}$' AND left(m->>'formid',2) <> 'FF'
                    AND m->>'local_formid' = lpad(right(m->>'formid', CASE WHEN left(m->>'formid',2)='FE' THEN 3 ELSE 6 END),8,'0')
            ), records AS (
                SELECT plugin,local_formid,game_name,vendor_cont,formid,NULL::text AS editor_id,NULL::bigint AS id
                FROM world w $worldScope
                UNION ALL
                SELECT plugin,local_formid,game_name,NULL,NULL,editor_id,NULL
                FROM public.core_faction_observation w $worldScope
                UNION ALL
                SELECT w.plugin,w.local_formid,w.game_name,NULL,NULL,w.editor_id,NULL
                FROM public.core_faction_export w
                JOIN ($currentInit) active ON active.event_sha256=w.init_sha256
                $worldScope
                UNION ALL
                SELECT plugin,local_formid,game_name,NULL,NULL,editor_id,id FROM observed
                UNION ALL
                SELECT plugin,local_formid,game_name,NULL,NULL,editor_id,NULL FROM requested
            ), factions AS (
                SELECT coalesce(min(plugin) FILTER (WHERE formid IS NOT NULL),
                           min(plugin) FILTER (WHERE id IS NOT NULL),min(plugin)) AS plugin,
                       local_formid,max(formid) AS formid,max(vendor_cont) AS vendor_cont,
                       max(game_name) FILTER (WHERE formid IS NOT NULL) AS world_name,
                       coalesce(max(game_name) FILTER (WHERE formid IS NOT NULL),max(game_name),'') AS game_name,
                       max(editor_id) AS editor_id,count(DISTINCT id) AS members,
                       jsonb_agg(DISTINCT jsonb_build_array(game_name,editor_id)
                           ORDER BY jsonb_build_array(game_name,editor_id)) AS evidence
                FROM records GROUP BY lower(plugin),local_formid
            )
            SQL;
        return $this->connection()->fetchAllAssociative($records . "\n" . <<<'SQL'
            , variants AS (
                SELECT plugin,baseid,name,description,origin,true AS authored
                FROM public.core_item_description_custom WHERE origin IN ('manual','import')
                UNION ALL
                SELECT plugin,baseid,name,description,NULL,false FROM public.core_item_description
            ), inherited AS (
                -- Reduce each source separately before joining so case variants never multiply rows.
                SELECT lower(v.plugin) AS owner,v.baseid,v.authored,
                       CASE WHEN min(nullif(v.name,''))=max(nullif(v.name,'')) THEN min(nullif(v.name,'')) END AS name,
                       CASE WHEN min(nullif(v.description,''))=max(nullif(v.description,''))
                           THEN min(nullif(v.description,'')) END AS description,
                       min(nullif(v.name,'')) IS DISTINCT FROM max(nullif(v.name,''))
                           OR min(nullif(v.description,'')) IS DISTINCT FROM max(nullif(v.description,'')) AS ambiguous,
                       -- Include even discarded variants in the editor's reviewed revision.
                       encode(sha256(convert_to(jsonb_agg(jsonb_build_array(v.plugin,v.origin,v.name,v.description)
                           ORDER BY v.plugin COLLATE "C")::text,'UTF8')),'hex') AS fingerprint
                FROM variants v JOIN factions k ON lower(v.plugin)=lower(k.plugin) AND v.baseid=k.local_formid
                GROUP BY lower(v.plugin),v.baseid,v.authored
            )
            SELECT f.*, lower(f.plugin) AS owner, o.custom_name,o.custom_description,o.visibility,o.revision,
                   c.name AS authored_name,c.description AS authored_description,
                   s.name AS stock_name,s.description AS stock_description,
                   c.fingerprint AS authored_revision,s.fingerprint AS stock_revision,
                   CASE WHEN c.ambiguous OR s.ambiguous THEN 1 ELSE 0 END AS inherited_conflict
            FROM factions f
            LEFT JOIN public.core_faction_override o ON o.plugin=lower(f.plugin) AND o.local_formid=f.local_formid
            LEFT JOIN inherited c ON c.owner=lower(f.plugin) AND c.baseid=f.local_formid AND c.authored
            LEFT JOIN inherited s ON s.owner=lower(f.plugin) AND s.baseid=f.local_formid AND NOT s.authored
            WHERE f.plugin ~* '^[^/\\|[:cntrl:]]{1,251}\.(esp|esm|esl)$' AND f.local_formid <> '00000000'
            ORDER BY lower(f.plugin),f.local_formid
            SQL, [json_encode($memberships ?? [], JSON_THROW_ON_ERROR)]);
    }

    /**
     * Recheck the reviewed rows under the same locks as the write, including previously absent overrides.
     * Lock the source tables too, since a changed name can alter a filter match.
     */
    public function editCatalogue(\Closure $select): int {
        return $this->inTransaction(function () use ($select): int {
            $db = $this->connection();
            $db->executeStatement("SET LOCAL lock_timeout = '2s'");
            $this->lockFactionLoad(false);
            $db->fetchOne(self::CURRENT_INIT . ' FOR SHARE OF s,e');
            $db->executeStatement('LOCK TABLE public.core_faction_override IN SHARE ROW EXCLUSIVE MODE');
            $db->executeStatement('LOCK TABLE public.core_plugins, public.core_faction, public.core_actor_identity,
                public.core_item_description, public.core_item_description_custom, public.core_faction_observation,
                public.core_faction_export IN SHARE MODE');
            [$rows, $changes] = $select($this->catalogue());
            $payload = [];
            foreach ($rows as $row) {
                $payload[] = $changes + array_intersect_key($row, array_flip(['owner','local_formid','custom_name','custom_description','visibility']));
            }
            return $db->executeStatement(<<<'SQL'
                INSERT INTO public.core_faction_override AS o (plugin,local_formid,custom_name,custom_description,visibility)
                SELECT owner,local_formid,custom_name,custom_description,visibility FROM jsonb_to_recordset(CAST(? AS jsonb))
                    AS r(owner text,local_formid text,custom_name text,custom_description text,visibility text)
                ON CONFLICT (plugin,local_formid) DO UPDATE SET custom_name=excluded.custom_name,
                    custom_description=excluded.custom_description,visibility=excluded.visibility,revision=o.revision+1
                SQL, [json_encode($payload, JSON_THROW_ON_ERROR)]);
        });
    }
}
