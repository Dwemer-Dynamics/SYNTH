<?php

// The core_npc, core_npc_history, core_profiles, combined_bio_templates, core_faction and name-history statements of the
// NpcMaster class (core/dbmanager/Characters): profile row reads and writes, voice and metadata
// patches, backups, rollback restore and the legacy rename. Same SQL and literals on the same legacy session, so results are
// unchanged.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/** Reads and writes NPC profile rows on one legacy session. */
final class NpcMasterRowsDao
{
    public function __construct(private readonly object $db) {}

    /** Inserts one NPC row; what insert returns. */
    public function insert(string $table, array $filtered): mixed
    {
        return $this->db->insert($table, $filtered);
    }

    /** The session's last error text. */
    public function lastError(): mixed
    {
        return $this->db->GetLastError();
    }

    /** Escapes a value for raw SQL; what the session's escape returns. */
    public function escape(mixed $str): mixed
    {
        return $this->db->escape($str);
    }

    /** One NPC row by id, as fetchOne returns it. */
    public function byId(string $table, mixed $id): mixed
    {
        $query = "SELECT * FROM {$table} WHERE id = $id LIMIT 1";
        return $this->db->fetchOne($query);
    }

    /** The NPC row owned by this actor identity, as fetchOne returns it. */
    public function byActorIdentity(string $table, mixed $actorId): mixed
    {
        return $this->db->fetchOne(
                "SELECT * FROM {$table} WHERE actor_identity_id={$actorId} LIMIT 1");
    }

    /** Batch-load NPC rows owned by these actor identities, keyed by integer actor_identity_id.
     * @param list<int> $actorIds
     * @return array<int, array<string, mixed>>
     */
    public function byActorIdentities(string $table, array $actorIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $actorIds), static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }
        $rows = $this->db->fetchAll("SELECT * FROM {$table} WHERE actor_identity_id IN (" . implode(',', $ids) . ')');
        if (!is_array($rows)) {
            return [];
        }
        $byId = [];
        foreach ($rows as $row) {
            if (is_array($row) && isset($row['actor_identity_id'])) {
                $byId[(int) $row['actor_identity_id']] = $row;
            }
        }
        return $byId;
    }

    /** The unbound legacy NPC row with this exact name, as fetchOne returns it. */
    public function unboundByName(string $table, mixed $npcName): mixed
    {
        $escaped = $this->db->escape($npcName);
        $query   = "SELECT * FROM {$table} WHERE npc_name = '{$escaped}' AND actor_identity_id IS NULL LIMIT 1";
        return $this->db->fetchOne($query);
    }

    /** Batch-load unbound legacy NPC rows matching these exact names, keyed by npc_name.
     * @param list<string> $npcNames
     * @return array<string, array<string, mixed>>
     */
    public function unboundByNames(string $table, array $npcNames): array
    {
        $names = array_values(array_unique(array_filter(array_map(
            static fn ($n): string => (string) $n,
            $npcNames
        ), static fn (string $n): bool => $n !== '')));
        if ($names === []) {
            return [];
        }
        $quoted = array_map(fn (string $n): string => "'" . $this->db->escape($n) . "'", $names);
        $rows = $this->db->fetchAll(
            "SELECT * FROM {$table} WHERE npc_name IN (" . implode(',', $quoted) . ') AND actor_identity_id IS NULL'
        );
        if (!is_array($rows)) {
            return [];
        }
        $byName = [];
        foreach ($rows as $row) {
            if (is_array($row) && isset($row['npc_name']) && !isset($byName[$row['npc_name']])) {
                $byName[(string) $row['npc_name']] = $row;
            }
        }
        return $byName;
    }

    /** Up to two NPC rows with this escaped md5 in the actor's, the unbound or (when $allScopes) every scope, as fetchAll returns them. */
    public function byMd5(string $table, mixed $escaped, mixed $actorId, bool $allScopes): mixed
    {
        $scope='actor_identity_id IS NULL';
        if ($actorId!==null) {
            $scope="actor_identity_id={$actorId}";
        } elseif ($allScopes) {
            $scope='TRUE';
        }
        $query   = "SELECT * FROM {$table} WHERE md5 = '{$escaped}' AND {$scope} LIMIT 2";
        return $this->db->fetchAll($query);
    }

    /** The newest NPC row with this escaped refid in the actor's or the unbound scope, as fetchOne returns it. */
    public function byRefId(string $table, mixed $escaped, mixed $actorId): mixed
    {
        $scope='actor_identity_id IS NULL';
        if ($actorId!==null) {
            $scope="actor_identity_id={$actorId}";
        }
        $query   = "SELECT * FROM {$table} WHERE refid = '{$escaped}' AND {$scope} order by gamets_last_updated desc nulls last LIMIT 1";
        return $this->db->fetchOne($query);
    }

    /** NPC rows matching a raw WHERE clause, as fetchAll returns them. */
    public function all(string $table, mixed $where): mixed
    {
        $query = "SELECT * FROM {$table} WHERE $where";
        return $this->db->fetchAll($query);
    }

    /** The NPC row about to be written (locked FOR UPDATE in native requests), as fetchOne returns it. */
    public function rowForWrite(string $table, mixed $id, bool $native): mixed
    {
        return $this->db->fetchOne("SELECT * FROM {$table} WHERE id={$id}"
                .($native ? ' FOR UPDATE' : '').' LIMIT 1');
    }

    /** Runs the operation under the session's native request lock; what the lock returns. */
    public function withNativeRequestLock(callable $operation, mixed $statementTimeoutMs): mixed
    {
        return $this->db->withNativeRequestLock($operation,$statementTimeoutMs);
    }

    /** Legacy snapshots and management repairs never own diary overrides. */
    public function updateById(string $table, array $filtered, mixed $id): mixed
    {
        if (!array_key_exists('extended_data', $filtered)) {
            return $this->db->updateRow($table, $filtered, "id = {$id}");
        }

        // Copy only present keys from the UPDATE target, even after waiting for a competing edit.
        // Keep JSON null and arbitrary JSONB values out of the PHP decode/encode round trip.
        $params = [$id, $filtered['extended_data']];
        unset($filtered['extended_data']);
        $assignments = ["extended_data = ($2::jsonb - 'auto_diary_enabled' - 'auto_diary_wait_enabled')
            || CASE WHEN extended_data -> 'auto_diary_enabled' IS NOT NULL
                THEN jsonb_build_object('auto_diary_enabled', extended_data -> 'auto_diary_enabled') ELSE '{}'::jsonb END
            || CASE WHEN extended_data -> 'auto_diary_wait_enabled' IS NOT NULL
                THEN jsonb_build_object('auto_diary_wait_enabled', extended_data -> 'auto_diary_wait_enabled') ELSE '{}'::jsonb END"];
        foreach ($filtered as $column => $value) {
            $params[] = $value;
            $assignments[] = $column.' = $'.count($params);
        }
        $result = $this->db->execQuery(
            "UPDATE {$table} SET ".implode(', ', $assignments)." WHERE id = $1 AND jsonb_typeof($2::jsonb) = 'object'",
            $params
        );
        return $result && pg_affected_rows($result) === 1;
    }

    // Merge only this timestamp so other keys keep their JSON types and numeric precision.
    public function saveLegacyMiddleTermSummary(string $table, int $id, string $gamets, string $summary): bool {
        // Older lists represent timestamps indexed from zero.
        $history = "extended_data->'middle_term_memory'";
        $result = $this->db->execQuery("
            UPDATE {$table}
            SET extended_data = COALESCE(NULLIF(extended_data, '[]'::jsonb), '{}'::jsonb)
                || jsonb_build_object('middle_term_memory',
                    CASE jsonb_typeof({$history})
                        WHEN 'object' THEN {$history}
                        WHEN 'array' THEN COALESCE((
                            SELECT jsonb_object_agg((n - 1)::text, entry)
                            FROM jsonb_array_elements({$history}) WITH ORDINALITY AS a(entry, n)
                        ), '{}'::jsonb)
                        ELSE '{}'::jsonb
                    END || jsonb_build_object($2::text, $3::text))
            WHERE id = $1 AND actor_identity_id IS NULL
                AND (extended_data IS NULL OR extended_data = '[]'::jsonb OR jsonb_typeof(extended_data) = 'object')
                AND COALESCE(jsonb_typeof({$history}), 'null') IN ('object', 'array', 'null')",
            [$id, $gamets, $summary]
        );
        return $result && pg_affected_rows($result) === 1;
    }

    /** Retire only the verified attempt, preserving all unrelated JSON values on the locked row. */
    public function clearPendingAutofill(string $table, int $id): bool {
        $result = $this->db->execQuery("
            UPDATE {$table}
            SET extended_data = (extended_data - 'auto_profile_job_id' - 'auto_profile_last_error' - 'auto_profile_last_attempt_ts')
                || jsonb_build_object('auto_profile_pending', false)
            WHERE id = $1 AND jsonb_typeof(extended_data) = 'object'",
            [$id]
        );
        return $result && pg_affected_rows($result) === 1;
    }

    /** Merge only the attempt fields into the locked row without re-encoding other JSON values. */
    public function stampAutofillAttempt(string $table, int $id, string $error, int $at, ?string $jobId = null): bool {
        $result = $this->db->execQuery("
            UPDATE {$table}
            SET extended_data = (COALESCE(extended_data, '{}'::jsonb) - 'auto_profile_job_id')
                || jsonb_strip_nulls(jsonb_build_object(
                    'auto_profile_last_error', $2::text, 'auto_profile_last_attempt_ts', $3::bigint,
                    'auto_profile_job_id', $4::text
                ))
            WHERE id = $1 AND (extended_data IS NULL OR jsonb_typeof(extended_data) = 'object')",
            [$id, $error, $at, $jobId]
        );
        return $result && pg_affected_rows($result) === 1;
    }

    /** Records a missing-voice refresh request on a voiceless NPC row and confirms it changed. */
    public function markVoiceRefreshRequested(string $table, int $id, int $requestedAt, int $attempts): bool {
        return (bool) $this->db->fetchOne("
            UPDATE {$table}
            SET extended_data = (
                    CASE WHEN jsonb_typeof(extended_data) = 'object' THEN extended_data ELSE '{}'::jsonb END
                ) || jsonb_build_object(
                    'voice_refresh_requested_at', {$requestedAt},
                    'voice_refresh_attempts', {$attempts},
                    'voice_refresh_last_result', 'awaiting_plugin_profile'
                )
            WHERE id = {$id}
              AND NULLIF(trim(voiceid), '') IS NULL
            RETURNING id
        ");
    }

    /** The statement saving a plugin-resolved voice and its metadata, with its values escaped. */
    public function resolvedVoiceUpdate(string $table, mixed $id, mixed $voiceId, mixed $voiceMetadataJson, mixed $replaceableVoiceId): string
    {
        $escapedVoiceId = $this->db->escape($voiceId);
        $escapedMetadata = $this->db->escape($voiceMetadataJson);
        $replaceablePredicate = '';
        if (trim($replaceableVoiceId) !== '') {
            $escapedReplaceableVoiceId = $this->db->escape(trim($replaceableVoiceId));
            $replaceablePredicate = " OR lower(trim(voiceid)) = lower('{$escapedReplaceableVoiceId}')";
        }

        return "
            UPDATE {$table}
            SET voiceid = CASE
                    WHEN NULLIF(trim(voiceid), '') IS NULL{$replaceablePredicate} THEN '{$escapedVoiceId}'
                    ELSE voiceid
                END,
                extended_data = (
                    CASE WHEN jsonb_typeof(extended_data) = 'object' THEN extended_data ELSE '{}'::jsonb END
                    - 'voice_refresh_requested_at'
                ) || jsonb_build_object(
                    'voice_metadata', '{$escapedMetadata}'::jsonb,
                    'voice_refresh_last_result', 'metadata_resolved',
                    'voice_refresh_last_resolved_at', extract(epoch from now())::bigint
                )
            WHERE id = {$id}
              AND (
                    NULLIF(trim(voiceid), '') IS NULL
                    OR lower(trim(voiceid)) = lower('{$escapedVoiceId}')
                    {$replaceablePredicate}
              )
        ";
    }

    /** Runs a statement built by this DAO; what execQuery returns. */
    public function execQuery(mixed $query): mixed
    {
        return $this->db->execQuery($query);
    }

    /** Deletes one NPC row by id; what delete returns. */
    public function deleteById(string $table, mixed $id): mixed
    {
        $where = "id = $id";
        return $this->db->delete($table,$where);
    }

    /** Empties the NPC table; what truncate returns. */
    public function truncate(string $table, mixed $restart, mixed $cascade): mixed
    {
        return $this->db->truncate($table, $restart, $cascade);
    }

    /** Upserts one NPC row on the conflict target; what upsertRowOnConflict returns. */
    public function upsertOnConflict(string $table, mixed $data, mixed $conflictTarget): mixed
    {
        return $this->db->upsertRowOnConflict($table, $data, $conflictTarget);
    }

    /** The first default NPC profile id row, as fetchOne returns it. */
    public function defaultNpcProfileRow(): mixed
    {
        return $this->db->fetchOne("SELECT id FROM core_profiles WHERE default_npc = '1' ORDER BY id ASC LIMIT 1");
    }

    /** The lowest profile id row, as fetchOne returns it. */
    public function firstProfileRow(): mixed
    {
        return $this->db->fetchOne("SELECT id FROM core_profiles ORDER BY id ASC LIMIT 1");
    }

    /** A row when this profile id exists, as fetchOne returns it. */
    public function profileRow(mixed $profileId): mixed
    {
        return $this->db->fetchOne("SELECT 1 FROM core_profiles WHERE id = {$profileId} LIMIT 1");
    }

    /** The bio template row for this codename, as fetchOne returns it. */
    public function templateRow(mixed $codename): mixed
    {
        $escCode = $this->db->escape($codename);
        return $this->db->fetchOne(
            "SELECT core, worldknowledge_tags, npc_static_bio, personality, appearance, sentiments, occupation, skills, speechstyle, goals FROM combined_bio_templates WHERE lower(npc_name) = lower('{$escCode}')"
        );
    }

    /** The bio template voiceid row for this codename, as fetchOne returns it. */
    public function templateVoiceRow(mixed $codename): mixed
    {
        $escCode         = $this->db->escape($codename);
        return $this->db->fetchOne("SELECT voiceid FROM combined_bio_templates WHERE lower(npc_name) = lower('{$escCode}')");
    }

    /** The id and label rows of a foreign key's table, as fetchAll returns them. */
    public function fkRows(string $table): mixed
    {
        $query = "SELECT id, label FROM {$table} ORDER BY id ASC";
        return $this->db->fetchAll($query);
    }

    /** The metadata expression removing the keys of $normalizedUnsetKeys, then setting each already JSON-encoded value. */
    public function metadataExpression(array $normalizedUnsetKeys, array $encodedSetValues): string
    {
        $metadataExpr = "COALESCE(metadata, '{}'::jsonb)";

        foreach (array_keys($normalizedUnsetKeys) as $metadataKey) {
            $escapedKey = $this->db->escape($metadataKey);
            $metadataExpr = "({$metadataExpr} - '{$escapedKey}')";
        }

        foreach ($encodedSetValues as $metadataKey => $encodedValue) {
            $escapedKey = $this->db->escape($metadataKey);
            $escapedValue = $this->db->escape($encodedValue);
            $metadataExpr = "jsonb_set({$metadataExpr}, '{\"{$escapedKey}\"}', '{$escapedValue}'::jsonb, true)";
        }

        return $metadataExpr;
    }

    /** Sets one NPC row's metadata to the expression from metadataExpression(); what execQuery returns. */
    public function updateMetadataExpression(string $table, mixed $ownedId, mixed $metadataExpr): mixed
    {
        $query = "
            UPDATE {$table}
            SET metadata = {$metadataExpr}
            WHERE id = {$ownedId}
        ";

        return $this->db->execQuery($query);
    }

    /** Inserts one core_npc_history row; what insert returns. */
    public function insertHistory(array $npc): mixed
    {
        return $this->db->insert('core_npc_history', $npc);
    }

    /** Stamps every unbound legacy NPC with this game time; what execQuery returns. */
    public function stampLegacyGamets(string $table, mixed $timestamp): mixed
    {
        $updateQuery = "UPDATE {$table} SET gamets_last_updated = $timestamp WHERE actor_identity_id IS NULL";
        return $this->db->execQuery($updateQuery);
    }

    /** Copies every unbound legacy NPC into core_npc_history as an infosave snapshot; what execQuery returns. */
    public function snapshotLegacyHistory(mixed $timestamp, mixed $createdTimestamp): mixed
    {
        $insertQuery = "
            INSERT INTO core_npc_history (
                npc_id, npc_name, npc_favorite, lock_profile, prompt_head, npc_static_bio,
                worldknowledge_tags, emote_moods, personality, sentiments,
                occupation, skills, speechstyle, goals, voiceid, metadata,
                gender, race, refid, profile_id, dynamic_profile, extended_data,
                md5, gamets_last_updated, core, base, tags, appearance, created
            )
            SELECT
                id, npc_name, npc_favorite, lock_profile, prompt_head, npc_static_bio,
                worldknowledge_tags, emote_moods, personality, sentiments,
                occupation, skills, speechstyle, goals, voiceid, metadata,
                gender, race, refid, profile_id, dynamic_profile,
                jsonb_set(COALESCE(extended_data, '{}'::jsonb), '{_synth_history_source}', '\"infosave\"'::jsonb, true),
                md5, $timestamp, core, base, tags, appearance, '{$createdTimestamp}'
            FROM core_npc WHERE actor_identity_id IS NULL
        ";
        return $this->db->execQuery($insertQuery);
    }

    /** Rolls unlocked legacy NPC rows back to their newest history at or before this game time; what query returns. */
    public function restoreLegacyRows(mixed $timestamp): mixed
    {
        // Preserve user-controlled memory and diary settings while rolling back save-scoped history.
        $query = "WITH deleted AS (
    DELETE FROM core_npc AS c
    WHERE c.npc_name<>'The Narrator' AND c.actor_identity_id IS NULL and COALESCE(c.lock_profile,0)=0
    and COALESCE(c.gamets_last_updated,0)>0
    RETURNING c.id, c.extended_data AS current_extended_data
),
persistent AS (
    SELECT
        d.id,
        d.current_extended_data,
        COALESCE((
            SELECT jsonb_object_agg(entry.key, entry.value)
            FROM jsonb_each(COALESCE(d.current_extended_data, '{}'::jsonb)) AS entry
            WHERE entry.key = ANY (ARRAY[
                'individual_memory_enabled', 'middle_term_enabled', 'salutation_after_a_while',
                'auto_diary_enabled', 'auto_diary_wait_enabled'
            ])
        ), '{}'::jsonb) AS persistent_settings
    FROM deleted d
),
restore AS (
    SELECT
        h.npc_id AS id,
        h.npc_name,
        h.npc_favorite,
        h.lock_profile,
        h.prompt_head,
        h.npc_static_bio,
        h.worldknowledge_tags,
        h.emote_moods,
        h.personality,
        h.sentiments,
        h.occupation,
        h.skills,
        h.speechstyle,
        h.goals,
        h.voiceid,
        h.metadata,
        h.gender,
        h.race,
        h.refid,
        h.profile_id,
        h.dynamic_profile,
        (
            (COALESCE(h.extended_data, '{}'::jsonb) - '_synth_history_source') - ARRAY[
                'individual_memory_enabled', 'middle_term_enabled', 'salutation_after_a_while',
                'auto_diary_enabled', 'auto_diary_wait_enabled'
            ]::text[]
            || d.persistent_settings
        ) AS extended_data,
        h.md5,
        h.gamets_last_updated,
        h.core,
        h.base,
        h.tags,
        h.appearance
    FROM persistent d
    JOIN LATERAL (
        SELECT h.*
        FROM core_npc_history h
        WHERE h.npc_id = d.id
          AND (h.gamets_last_updated <= $timestamp OR h.gamets_last_updated IS NULL)
        ORDER BY h.gamets_last_updated DESC NULLS LAST,
            CASE WHEN h.extended_data ->> '_synth_history_source' = 'infosave' THEN 1 ELSE 0 END DESC,
            h.created DESC, h.history_id DESC
        LIMIT 1
    ) h ON true
)
INSERT INTO core_npc (
    id, npc_name, npc_favorite, lock_profile, prompt_head, npc_static_bio,
    worldknowledge_tags, emote_moods, personality, sentiments,
    occupation, skills, speechstyle, goals, voiceid, metadata,
    gender, race, refid, profile_id, dynamic_profile, extended_data,
    md5, gamets_last_updated, core, base, tags, appearance
)
SELECT
    id, npc_name, npc_favorite, lock_profile, prompt_head, npc_static_bio,
    worldknowledge_tags, emote_moods, personality, sentiments,
    occupation, skills, speechstyle, goals, voiceid, metadata,
    gender, race, refid, profile_id, dynamic_profile, extended_data,
    md5, gamets_last_updated, core, base, tags, appearance
FROM restore
";

        return $this->db->query($query);
    }

    /** Rewrites the already escaped old name to the new one in events, speech, memory logs and memory companions. */
    public function renameInHistory(mixed $oldName, mixed $newName): void
    {
        // eventlog.people (pipe-separated list)
        $this->db->execQuery("
                    UPDATE core_context_event
                    SET people = REPLACE(people, '$oldName', '$newName')
                    WHERE people LIKE CONCAT('%', '$oldName', '%')
                ");

        // speech.speaker and speech.listener
        $this->db->execQuery("
                    UPDATE core_speech
                    SET speaker = '$newName'
                    WHERE speaker = '$oldName'
                ");
        $this->db->execQuery("
                    UPDATE core_speech
                    SET listener = '$newName'
                    WHERE listener = '$oldName'
                ");

        // memory.speaker and memory.listener
        $this->db->execQuery("
                    UPDATE core_memory_log
                    SET speaker = '$newName'
                    WHERE speaker = '$oldName'
                ");
        $this->db->execQuery("
                    UPDATE core_memory_log
                    SET listener = '$newName'
                    WHERE listener = '$oldName'
                ");

        // memory_summary.companions (pipe-separated list)
        $this->db->execQuery("
                    UPDATE core_memory
                    SET companions = REPLACE(companions, '$oldName', '$newName')
                    WHERE companions LIKE CONCAT('%', '$oldName', '%')
                ");
    }

    /** Faction rows matching a raw WHERE clause, as fetchAll returns them. */
    public function factions(mixed $where): mixed
    {
        $query = "SELECT * FROM core_faction WHERE $where";
        return $this->db->fetchAll($query);
    }
}
