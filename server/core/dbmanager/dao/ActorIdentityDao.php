<?php

// Reads core_actor_identity. Writes stay with the statements that own them, so this DAO only reads and holds no lock.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Synth\Core\Entities\Base\AbstractActorIdentity;

/** Finds rows of core_actor_identity. */
class ActorIdentityDao
{
    use UsesEntityManager;

    /** One snapshot for eligibility, total and page. Detail repeats every exclusion before comparing the offered row. */
    public function knownPlaced(string $playthrough, int $player, string $query, int $offset, int $limit,
        ?string $actor = null): array {
        return $this->placedRows($playthrough, $player, $query, $offset, $limit, $actor, false, null, false);
    }

    // Only null requests All. Reject malformed selectors before they can become SQL parameters.
    // A valid assignment may have no matches for this search or offset.
    public function assignedPage(string $playthrough, int $player, string $query, int $offset, int $limit,
        mixed $profile, bool $cards = false): array {
        if ($offset < 0 || $offset > 100000 || $limit < 1 || $limit > 32 || strlen($query) > 64
            || preg_match('/\p{Cc}/u', $query) !== 0
            || ($profile !== null && (!is_int($profile) || $profile < 1 || $profile > 2147483647))) {
            throw new \InvalidArgumentException();
        }

        return $this->placedRows($playthrough, $player, $query, $offset, $limit, null, true, $profile, $cards);
    }

    // Recheck the exact private row after the caller has revalidated its filtered page.
    // The single-actor lookup cannot establish the playthrough-wide choice set on its own.
    public function assignedDetail(string $playthrough, int $player, array $offered, mixed $profile,
        bool $cards = false): ?array {
        $actor = $offered['actor_id'] ?? null;
        if (!is_string($actor) || !ctype_digit($actor) || strlen($actor) > 19
            || ($profile !== null && (!is_int($profile) || $profile < 1 || $profile > 2147483647))) {
            return null;
        }
        $result = $this->placedRows($playthrough, $player, '', 0, 1, $actor, true, $profile, $cards);
        $row = $result['rows'][0] ?? null;

        return $row === $offered ? $row : null;
    }

    // Share all placement exclusions. Only private pages need the complete list of assignments.
    // Keep v1 rows byte-compatible because their exact field order participates in the pick digest.
    // Cards append the stored occupation, flags and portrait reference after the v2 fields.
    private function placedRows(string $playthrough, int $player, string $query, int $offset, int $limit,
        ?string $actor, bool $assigned, ?int $profile, bool $cards): array {
        if ($player < 1 || $playthrough === 'unknown' || str_starts_with($playthrough, 'unbound:')
            || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/D', $playthrough)) {
            throw new \InvalidArgumentException();
        }
        // Reject noncanonical IDs before the bigint lookup, including out-of-range retained values.
        if ($actor !== null && (string) (int) $actor !== $actor) {
            return ['total' => 0, 'rows' => []];
        }
        // CharacterKey keeps three digits for light plugins. Placed registration pads both kinds to six.
        $eligible = <<<'SQL'
            WITH bindings AS NOT MATERIALIZED (
                SELECT a.*, lower(btrim(origin_plugin, E' \t\n\r\013')) AS plugin,
                    a.metadata#>>'{base_identity,form_id}' AS observed_base,
                    a.metadata#>>'{base_identity,origin_plugin}' AS observed_plugin,
                    lpad(lower(right(full_form_id, CASE WHEN upper(left(full_form_id, 4)) = '0XFE'
                        THEN 3 ELSE 6 END)), 6, '0') AS local_id
                FROM public.core_actor_identity a WHERE game = 'fo4' AND playthrough_id = ?
            ), candidates AS (
                -- Pages rank every observation, including those without a linked profile.
                SELECT b.*, count(*) OVER (PARTITION BY plugin, local_id) AS aliases,
                    count(*) OVER (PARTITION BY upper(full_form_id)) AS forms
                FROM bindings b WHERE CAST(? AS text) IS NULL
                UNION ALL
                -- A detail read only needs conflicts with the retained actor. Keep both checks in this snapshot.
                SELECT b.*, 1, 1 FROM bindings b
                WHERE b.id = CAST(? AS bigint)
                  AND NOT EXISTS (SELECT 1 FROM bindings x WHERE x.id <> b.id
                      AND upper(x.full_form_id) = upper(b.full_form_id))
                  AND NOT EXISTS (SELECT 1 FROM bindings x WHERE x.id <> b.id
                      AND x.local_id = b.local_id AND x.plugin = b.plugin)
            ), unique_bindings AS (
                SELECT b.*,
                    lpad(lower(right(observed_base, CASE WHEN upper(left(observed_base, 4)) = '0XFE'
                        THEN 3 ELSE 6 END)), 6, '0') AS base_local
                FROM candidates b WHERE b.aliases = 1 AND b.forms = 1
            ), eligible AS (
                SELECT a.id AS sort_id, a.id::text AS actor_id, n.id::text AS npc_id, a.playthrough_id,
                    btrim(a.display_name) AS name, a.full_form_id, a.origin_plugin, a.local_id,
                    n.scope_playthrough_id, n.refid AS profile_refid, n.base AS profile_base,
                    a.observed_base, a.observed_plugin, p.refid AS registration_refid, p.base_plugin, p.base_formid,
                    n.profile_id AS assigned_id, coalesce(n.occupation, '') AS role,
                    CASE WHEN coalesce(n.npc_favorite, 0) <> 0 THEN 1 ELSE 0 END AS favourite,
                    CASE WHEN coalesce(n.lock_profile, 0) <> 0 THEN 1 ELSE 0 END AS locked,
                    CASE WHEN jsonb_typeof(n.metadata->'portrait') = 'string'
                        THEN left(n.metadata->>'portrait', 264) END AS picture,
                    CASE WHEN jsonb_typeof(n.metadata->'portrait_media_id') = 'string'
                        THEN left(n.metadata->>'portrait_media_id', 71) END AS media
                FROM unique_bindings a
                JOIN public.core_npc n ON n.actor_identity_id = a.id
                LEFT JOIN public.core_npc_actor p ON p.plugin = a.plugin AND p.refid = a.local_id
                WHERE a.id <> ?
                  AND upper(a.full_form_id) NOT LIKE '0XFF%' AND upper(a.full_form_id) <> '0X00000014'
                  AND NOT jsonb_exists(a.metadata, 'runtime_actor_id')
                  AND coalesce(a.metadata->>'reference_kind', 'placed') = 'placed'
                  AND upper(n.refid) = upper(a.full_form_id)
                  AND a.observed_base ~* '^0x[0-9a-f]{8}$' AND upper(a.observed_base) NOT LIKE '0XFF%'
                  AND a.base_local <> '000000'
                  AND octet_length(a.observed_plugin) BETWEEN 5 AND 255
                  AND a.observed_plugin = btrim(a.observed_plugin)
                  AND a.observed_plugin ~* '^[^/\\|[:cntrl:]]+\.(esm|esp|esl)$'
                  AND lower(n.base) = lower(a.observed_plugin) || '|00' || a.base_local
                  AND a.local_id <> '000000' AND a.origin_plugin = btrim(a.origin_plugin)
                  AND octet_length(a.origin_plugin) BETWEEN 5 AND 255 AND a.origin_plugin !~ '[[:cntrl:]]'
                  AND octet_length(btrim(a.display_name)) BETWEEN 1 AND 128 AND a.display_name !~ '[[:cntrl:]]'
                  -- Exclude labels blank after JavaScript trim before counting and paging.
                  AND btrim(a.display_name, U&' \00A0\1680\2000\2001\2002\2003\2004\2005\2006\2007\2008\2009\200A\2028\2029\202F\205F\3000\FEFF') <> ''
                  AND lower(btrim(n.npc_name)) NOT IN ('', 'the narrator')
                  AND lower(btrim(a.display_name)) <> 'the narrator'
                  AND (n.scope_playthrough_id IS NULL OR n.scope_playthrough_id = a.playthrough_id)
                  AND NOT EXISTS (SELECT 1 FROM public.core_npc_runtime_actor r WHERE r.character_id = n.id)
                  -- A map is optional. Neither the profile nor the placement may have another binding.
                  AND (p.character_id IS NULL OR p.character_id = n.id)
                  AND NOT EXISTS (SELECT 1 FROM public.core_npc_actor x
                      WHERE x.character_id = n.id AND (x.plugin, x.refid) <> (a.plugin, a.local_id))
                  AND NOT EXISTS (SELECT 1 FROM public.core_npc_actor x
                      WHERE btrim(x.plugin, E' \t\n\r\013') = a.plugin
                        AND ltrim(x.refid, '0') = ltrim(a.local_id, '0')
                        AND (x.plugin, x.refid) <> (a.plugin, a.local_id))
                  AND ((p.base_plugin IS NULL AND p.base_formid IS NULL)
                      OR (lower(p.base_plugin) = lower(a.observed_plugin) AND lower(p.base_formid) = a.base_local))
            )
            SQL;
        $choices = $assigned && $actor === null;
        $sql = $eligible;
        if ($choices) {
            // Fetch one extra ID to detect overflow. Bound labels only after deduplicating IDs.
            $sql .= <<<'SQL'
                , options AS (
                    SELECT p.id, left(p.label, 128) AS label
                    FROM (SELECT DISTINCT assigned_id FROM eligible WHERE assigned_id > 0) e
                    JOIN public.core_profiles p ON p.id = e.assigned_id
                    ORDER BY p.id LIMIT 65
                )
                SQL;
        }
        $params = [$playthrough, $actor, $actor, $player, $query];
        $sql .= ', matches AS (SELECT * FROM eligible WHERE strpos(lower(name), lower(?)) > 0';
        if ($profile !== null) {
            $sql .= ' AND assigned_id = ? AND EXISTS (SELECT 1 FROM public.core_profiles WHERE id = assigned_id)';
            $params[] = $profile;
        }
        $sql .= ') SELECT totals.total, page.*';
        if ($choices) {
            $sql .= ', (SELECT json_agg(options ORDER BY id) FROM options) AS profiles';
        }
        $sql .= <<<'SQL'

            FROM (SELECT count(*) AS total FROM matches) totals
            LEFT JOIN (SELECT * FROM matches ORDER BY lower(name), sort_id LIMIT ? OFFSET ?) page ON true
            ORDER BY lower(page.name), page.sort_id
            SQL;
        $rows = $this->connection()->fetchAllAssociative($sql, [...$params, $limit, $offset]);
        $extra = [];
        if ($choices) {
            $options = json_decode($rows[0]['profiles'] ?? '[]', true, 8, JSON_THROW_ON_ERROR);
            $overflow = count($options) > 64;
            if ($profile !== null && ($overflow || !in_array($profile, array_column($options, 'id'), true))) {
                throw new \DomainException();
            }
            $extra = ['choices' => $overflow ? [] : $options, 'overflow' => $overflow];
        }
        $total = (int) $rows[0]['total'];
        if ($rows[0]['actor_id'] === null) {
            return ['total' => $total, 'rows' => []] + $extra;
        }
        foreach ($rows as &$row) {
            unset($row['total'], $row['sort_id'], $row['profiles']);
            if ($cards) {
                $row['favourite'] = (int) $row['favourite'] === 1;
                $row['locked'] = (int) $row['locked'] === 1;
            } else {
                unset($row['role'], $row['favourite'], $row['locked'], $row['picture'], $row['media']);
            }
            if (!$assigned) {
                unset($row['assigned_id']);
            } elseif ($row['assigned_id'] !== null) {
                $row['assigned_id'] = (int) $row['assigned_id'];
            }
        }

        return ['total' => $total, 'rows' => $rows] + $extra;
    }

    /** One row by its primary key, or null. */
    public function find(int|string $id): ?AbstractActorIdentity
    {
        return $this->fresh()->find(AbstractActorIdentity::class, $id);
    }

    /** The id of the Fallout 4 actor identity with this form id (any case), origin plugin (any case) and playthrough, or null. */
    public function findFo4IdentityId(string $formId, string $originPlugin, string $playthroughId): ?string
    {
        $id = $this->connection()->fetchOne(
            "SELECT id FROM public.core_actor_identity WHERE game='fo4'
            AND upper(full_form_id)=upper(?) AND lower(origin_plugin)=lower(?) AND playthrough_id=?",
            [$formId, $originPlugin, $playthroughId]
        );

        return $id === false ? null : (string) $id;
    }

    /** Rows ordered by primary key, at most $limit. @return list<AbstractActorIdentity> */
    public function findAll(int $limit = 1000): array
    {
        return array_values($this->fresh()->getRepository(AbstractActorIdentity::class)->findBy([], ['id' => 'ASC'], max(1, $limit)));
    }

    /**
     * The newest-seen actor of this session's playthrough whose display name equals this one (compared without case): form id, origin
     * plugin, playthrough and display name; null when none or the statement fails (the legacy fetchOne contract: no speaker resolves).
     *
     * @return array<string, mixed>|null
     */
    public function latestByDisplayName(string $sessionId, string $displayName): ?array
    {
        try {
            $row = $this->connection()->fetchAssociative(
                "SELECT a.full_form_id, a.origin_plugin, a.playthrough_id, a.display_name
                   FROM public.core_actor_identity a
                   JOIN public.core_runtime_session s ON s.playthrough_id=a.playthrough_id
                  WHERE s.session_id = ? AND lower(a.display_name)=lower(?)
                  ORDER BY a.last_seen_at DESC LIMIT 1",
                [$sessionId, $displayName]
            );
        } catch (\Doctrine\DBAL\Exception $error) {
            return null;
        }

        return $row === false ? null : $row;
    }

    /** Merges the faction snapshot (JSON object text) into the actor's metadata and stamps it as seen. False when the statement fails. */
    public function mergeFactionMetadata(int $id, string $snapshotJson): bool
    {
        return TimelineStateDao::using($this->entityManager)->editWorld(null,
            function () use ($id, $snapshotJson) {
                return $this->tryStatement(
                    "UPDATE public.core_actor_identity SET metadata=COALESCE(metadata, '{}'::jsonb) || CAST(? AS jsonb), last_seen_at=NOW() WHERE id = ?",
                    [$snapshotJson, $id]
                );
            });
    }

    // Lock before profile upsert so a delayed registration cannot overwrite a newer actor reading.
    public function lockedFactionMetadata(int $id): ?array {
        $row = $this->connection()->fetchAssociative(
            "SELECT metadata->'factions' AS factions, metadata->'faction_observation' AS observation,
                    metadata->'faction_completeness' AS completeness,
                    metadata#>>'{base_identity,form_id}' AS base_form_id,
                    metadata#>>'{base_identity,origin_plugin}' AS base_origin_plugin
             FROM public.core_actor_identity WHERE id = ? FOR UPDATE", [$id]
        );
        return isset($row['factions'], $row['observation'], $row['completeness']) ? $row : null;
    }

    /** The id of the fo4 actor with this form id and origin plugin (compared without case) in this playthrough, or null. */
    public function idByIdentity(string $formId, string $originPlugin, string $playthroughId): ?int
    {
        $id = $this->connection()->fetchOne(
            "SELECT id FROM public.core_actor_identity WHERE game='fo4'
                AND upper(full_form_id)=upper(:p1) AND lower(origin_plugin)=lower(:p2) AND playthrough_id=:p3",
            ['p1' => $formId, 'p2' => $originPlugin, 'p3' => $playthroughId]
        );

        return $id === false ? null : (int) $id;
    }

    /**
     * The id of the fo4 actor with this form id (compared without case), origin plugin and playthrough, locked FOR UPDATE until the
     * caller's open transaction ends; null when there is none.
     */
    public function lockFo4Identity(string $fullFormId, string $originPlugin, string $playthroughId): ?int
    {
        $id = $this->connection()->fetchOne(
            "SELECT id FROM public.core_actor_identity
              WHERE game = 'fo4' AND upper(full_form_id) = upper(?) AND lower(origin_plugin) = lower(?) AND playthrough_id = ?
              FOR UPDATE",
            [$fullFormId, $originPlugin, $playthroughId]
        );

        return $id === false ? null : (int) $id;
    }

    /** Stamps the actor as seen now; a non-null display name replaces the stored one. */
    public function touch(int $id, ?string $displayName): bool
    {
        return $this->tryStatement(
            'UPDATE public.core_actor_identity SET last_seen_at = NOW(), display_name = COALESCE(?, display_name) WHERE id = ?',
            [$displayName, $id]
        );
    }

    /** Inserts a first-seen fo4 actor and returns its id, or null when the insert fails. */
    public function insertFo4(string $fullFormId, string $originPlugin, string $playthroughId, ?string $displayName): ?int
    {
        try {
            $id = $this->connection()->fetchOne(
                "INSERT INTO public.core_actor_identity (game, full_form_id, origin_plugin, playthrough_id, display_name)
                 VALUES ('fo4', ?, ?, ?, ?) RETURNING id",
                [$fullFormId, $originPlugin, $playthroughId, $displayName]
            );
        } catch (\Doctrine\DBAL\Exception $error) {
            return null;
        }

        return $id === false ? null : (int) $id;
    }

    /**
     * Form id, origin plugin and playthrough of one identity (only of this game when $game is given); null when none.
     *
     * @return array{full_form_id: string, origin_plugin: string, playthrough_id: string}|null
     */
    public function identityRow(int $id, ?string $game = null): ?array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT full_form_id, origin_plugin, playthrough_id FROM public.core_actor_identity WHERE id = ?'.($game !== null ? ' AND game = ?' : ''),
            $game !== null ? [$id, $game] : [$id]
        );

        return $row === false ? null : $row;
    }

    /** Id and playthrough of the identities with these ids. @param list<int> $ids @return list<array<string, mixed>> */
    public function playthroughsByIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return $this->connection()->fetchAllAssociative(
            'SELECT id, playthrough_id FROM public.core_actor_identity WHERE id IN ('.implode(', ', array_fill(0, count($ids), '?')).')',
            array_map('intval', array_values($ids))
        );
    }

    /**
     * The id of the Fallout 4 identity for this form, plugin and playthrough (form and plugin compared case-insensitively) that
     * belongs to the playthrough of this runtime session and variant; null when none.
     */
    public function findIdInSession(string $sessionId, string $runtimeVariant, string $formId, string $originPlugin, string $playthroughId): ?int
    {
        $id = $this->connection()->fetchOne(
            "SELECT a.id FROM public.core_actor_identity a JOIN public.core_runtime_session r ON r.playthrough_id = a.playthrough_id
             WHERE a.game = 'fo4' AND r.session_id = ? AND r.runtime_variant = ? AND upper(a.full_form_id) = upper(?)
             AND lower(a.origin_plugin) = lower(?) AND a.playthrough_id = ?",
            [$sessionId, $runtimeVariant, $formId, $originPlugin, $playthroughId]
        );

        return $id === false ? null : (int) $id;
    }

    /**
     * Batch-resolve Fallout 4 actor identity IDs in one query for a list of ['form_id', 'origin_plugin', 'playthrough_id'] rows
     * belonging to the playthrough of this runtime session and variant.
     *
     * @param list<array{form_id: string, origin_plugin: string, playthrough_id: string}> $identities
     * @return array<string, int> Keyed by UPPER(form_id)|lower(origin_plugin)|playthrough_id
     */
    public function findIdsInSessionBatch(string $sessionId, string $runtimeVariant, array $identities): array
    {
        $forms = [];
        $wanted = [];
        foreach ($identities as $identity) {
            $form = strtoupper((string) ($identity['form_id'] ?? ''));
            $plugin = strtolower((string) ($identity['origin_plugin'] ?? ''));
            $playthrough = (string) ($identity['playthrough_id'] ?? '');
            if ($form === '' || $plugin === '' || $playthrough === '') {
                continue;
            }
            $forms[$form] = true;
            $wanted[$form . '|' . $plugin . '|' . $playthrough] = true;
        }
        if ($forms === []) {
            return [];
        }
        $formList = array_keys($forms);
        $placeholders = implode(', ', array_fill(0, count($formList), '?'));
        $rows = $this->connection()->fetchAllAssociative(
            "SELECT a.id, upper(a.full_form_id) AS form_upper, lower(a.origin_plugin) AS plugin_lower, a.playthrough_id
             FROM public.core_actor_identity a
             JOIN public.core_runtime_session r ON r.playthrough_id = a.playthrough_id
             WHERE a.game = 'fo4' AND r.session_id = ? AND r.runtime_variant = ?
               AND upper(a.full_form_id) IN ({$placeholders})",
            array_merge([$sessionId, $runtimeVariant], $formList)
        );
        $resolved = [];
        foreach ($rows as $row) {
            $key = ((string) $row['form_upper']) . '|' . ((string) $row['plugin_lower']) . '|' . ((string) $row['playthrough_id']);
            if (isset($wanted[$key])) {
                $resolved[$key] = (int) $row['id'];
            }
        }
        return $resolved;
    }
}
