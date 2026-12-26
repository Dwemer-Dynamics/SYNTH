<?php

// NPC reads, locked diary settings and default-profile repair.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Synth\Core\DbManager\Editor\EditError;
use Synth\Core\DbManager\Editor\EntityEditor;
use Synth\Core\Entities\Base\AbstractNpc;
use Synth\Managers\SentimentManager\SentimentSeed;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\DBAL\Driver\Exception as DriverException;

/** Finds rows of core_npc. */
class NpcDao
{
    use FailSoftQueries;
    use UsesEntityManager;

    // metadata.private of an object NPC that only the player hears.
    public const PRIVATE_OBJECT = 'private';
    // metadata.talk_while_carried false: an object NPC the player carries is not present and never answers.
    public const TALK_WHILE_CARRIED = 'talk_while_carried';
    // metadata.object_profile lifecycle for BiographyAutofillWorker ('pending' -> 'done').
    public const OBJECT_PROFILE = 'object_profile';
    public const OBJECT_PROFILE_PENDING = 'pending';
    public const OBJECT_PROFILE_DONE = 'done';
    // metadata.settings['bgl.enabled'] = false keeps inanimate Item NPCs out of Background Life.
    public const BACKGROUND_LIFE_SETTING = 'bgl.enabled';

    /** Lock the assigned profile after the NPC and reject stale settings before writing. */
    public function lockDiarySettings(int $id, array $values): void {
        $db = $this->connection();
        $revision = EntityEditor::PROFILE_REVISION;
        $npc = $db->fetchAssociative(
            "SELECT profile_id, lock_profile, $revision AS revision FROM public.core_npc WHERE id = ? FOR UPDATE",
            [$id]
        );
        if (!$npc) {
            throw EditError::notFound('No record has this key.', 'record_not_found');
        }
        if ($npc['lock_profile']) {
            throw EditError::conflict('Unlock the NPC profile and read it again.', 'profile_locked');
        }
        $profile = $npc['profile_id'] === null ? null : (int) $npc['profile_id'];
        if ($npc['revision'] !== $values['expected_revision'] || $profile !== $values['expected_profile_id']
            || ($profile !== null && $db->fetchOne(
                "SELECT $revision FROM public.core_profiles WHERE id = ? FOR SHARE", [$profile]
            ) !== $values['expected_profile_revision'])) {
            throw EditError::conflict('The NPC or profile changed. Read settings again.', 'stale_revision');
        }
    }

    /** Apply just the submitted keys under both locks and verify the entire resulting document. */
    public function writeDiaryOverrides(int $id, array $values): bool {
        $db = $this->connection();
        $revision = EntityEditor::PROFILE_REVISION;
        // Only fixed paths enter SQL. An inherit-only edit must leave SQL NULL and legacy [] alone.
        $original = $expression = "CASE WHEN jsonb_typeof(extended_data) = 'object' THEN extended_data ELSE '{}'::jsonb END";
        foreach (EntityEditor::DIARY_KEYS as $key) {
            if (!isset($values['diary_overrides'][$key])) {
                continue;
            }
            $choice = $values['diary_overrides'][$key];
            if ($choice === 'inherit') {
                $expression = "($expression - '$key')";
            } else {
                $boolean = $choice === 'on' ? 'true' : 'false';
                $expression = "jsonb_set($expression, ARRAY['$key'], '$boolean'::jsonb)";
            }
        }
        $where = "id = ? AND $revision = ?";
        $params = [$id, $values['expected_revision']];
        // Compare the complete PostgreSQL document without decoding and rounding unrelated numbers.
        $target = $db->fetchAssociative(
            "SELECT ($expression)::text AS expected, ($original)::text AS original
             FROM public.core_npc WHERE $where", $params
        );
        if (!$target) {
            throw EditError::conflict('Read settings again.', 'stale_revision');
        }
        if ($target['original'] === $target['expected']) {
            return false;
        }
        if ($db->executeStatement("UPDATE public.core_npc SET extended_data = $expression WHERE $where", $params) !== 1
            || $db->fetchOne('SELECT extended_data::text FROM public.core_npc WHERE id = ?', [$id]) !== $target['expected']) {
            throw EditError::conflict('The diary edit could not be verified.', 'diary_edit_failed');
        }

        return true;
    }

    /** Keep both dashboard revisions and their original JSON numbers in one statement snapshot. */
    public function savedSettings(int $id): ?array {
        // Scope the unqualified revision expression to each base row, including an absent assignment.
        $revision = EntityEditor::PROFILE_REVISION;
        $row = $this->connection()->fetchAssociative(
            "SELECT n.*, p.metadata::text AS profile_metadata, p.revision AS profile_revision
             FROM (SELECT id, actor_identity_id, profile_id, lock_profile, dynamic_profile,
                          metadata::text AS metadata, extended_data::text AS extended_data, $revision AS revision
                   FROM public.core_npc WHERE id = ?) n
             LEFT JOIN (SELECT id, metadata, $revision AS revision FROM public.core_profiles) p ON p.id = n.profile_id",
            [$id]
        );

        return $row === false ? null : $row;
    }

    /** One row by its primary key, or null. */
    public function find(int $id): ?AbstractNpc
    {
        return $this->fresh()->find(AbstractNpc::class, $id);
    }

    /**
     * True when this NPC still has this identity and profile for this runtime session (same game, plugin form id, origin plugin,
     * playthrough and variant); locks the NPC and profile rows FOR SHARE until the caller's open transaction ends.
     */
    public function lockRechatBinding(string $sessionId, int $npcId, int $actorIdentityId, int $profileId, string $formId, string $originPlugin, string $playthroughId, string $runtimeVariant): bool
    {
        return $this->connection()->fetchOne(
            "SELECT 1 FROM public.core_npc n
            JOIN public.core_profiles p ON p.id=n.profile_id
            JOIN public.core_actor_identity a ON a.id=n.actor_identity_id AND a.game='fo4'
            JOIN public.core_runtime_session r ON r.session_id=? AND r.playthrough_id=a.playthrough_id
            WHERE n.id=? AND n.actor_identity_id=? AND p.id=?
                AND upper(a.full_form_id)=upper(?) AND lower(a.origin_plugin)=lower(?) AND a.playthrough_id=?
                AND r.runtime_variant=? FOR SHARE OF n,p",
            [$sessionId, $npcId, $actorIdentityId, $profileId, $formId, $originPlugin, $playthroughId, $runtimeVariant]
        ) !== false;
    }

    /** Gives every non-Narrator NPC whose profile is missing or no longer exists this profile. */
    public function assignProfileWhereMissing(int $profileId): void
    {
        $this->connection()->executeStatement(
            "UPDATE public.core_npc SET profile_id = ? WHERE npc_name <> 'The Narrator' "
            .'AND (profile_id IS NULL OR NOT EXISTS (SELECT 1 FROM public.core_profiles p WHERE p.id = public.core_npc.profile_id))',
            [$profileId]
        );
    }

    /** The extended_data JSON text of the legacy NPC row with this name, or null when there is none. */
    public function legacyExtendedDataByName(string $npcName): ?string
    {
        $value = $this->connection()->fetchOne('SELECT extended_data FROM core_npc WHERE npc_name=? LIMIT 1', [$npcName]);

        return $value === false || $value === null ? null : (string) $value;
    }

    /**
     * Removes the legacy middle-term digest (extended_data.middle_term_memory) of the legacy NPC row with this name, so the next
     * legacy middleterm pass writes it again from the active summaries. Returns the row id and the removed digest as JSON text
     * (null when it had none), or null when no legacy row (one without a native actor) has this name. Runs inside the caller's
     * transaction and locks the row.
     *
     * @return array{id: int|string, digest: ?string}|null
     */
    public function takeLegacyMiddletermDigest(string $npcName): ?array
    {
        $row = $this->connection()->fetchAssociative(
            "WITH target AS (
                SELECT id,extended_data->'middle_term_memory' AS digest FROM public.core_npc
                WHERE npc_name=? AND actor_identity_id IS NULL ORDER BY id LIMIT 1 FOR UPDATE
             ) UPDATE public.core_npc n SET extended_data=n.extended_data-'middle_term_memory'
               FROM target WHERE n.id=target.id RETURNING n.id,target.digest",
            [$npcName]
        );

        return $row === false ? null : ['id' => $row['id'], 'digest' => $row['digest']];
    }

    /**
     * The legacy NPC rows (without a native actor) that have middle-term memory enabled: by their own extended_data key, else by their
     * profile's MIDDLE_TERM_MEMORY_ENABLED. @return list<array<string, mixed>>
     */
    public function legacyMiddletermNpcs(): array
    {
        return $this->connection()->fetchAllAssociative(
            "SELECT n.*
        FROM core_npc n
        LEFT JOIN core_profiles p ON p.id = n.profile_id
        WHERE n.actor_identity_id IS NULL AND (
            lower(COALESCE(n.extended_data->>'middle_term_enabled', '')) IN ('1', 'true', 't', 'yes', 'on')
            OR (
                NOT jsonb_exists(COALESCE(n.extended_data, '{}'::jsonb), 'middle_term_enabled')
                AND lower(COALESCE(p.metadata->>'MIDDLE_TERM_MEMORY_ENABLED',
                    (SELECT config_value FROM public.core_config_setting WHERE scope = 'general' AND config_key = 'MIDDLE_TERM_MEMORY_ENABLED'), '')) IN ('1', 'true', 't', 'yes', 'on')
            )
        )"
        );
    }


    /** The raw core_npc row of one actor identity, or null (or when the statement fails). @return array<string, mixed>|null */
    public function rowByActor(int $actorId): ?array
    {
        try {
            $row = $this->connection()->fetchAssociative('SELECT * FROM public.core_npc WHERE actor_identity_id = ?', [$actorId]);
        } catch (\Doctrine\DBAL\Exception $error) {
            return null;
        }

        return $row === false ? null : $row;
    }

    /** The NPC's extended data and its profile's metadata (NULL without a profile), or null when there is no NPC (or the statement fails). @return array<string, mixed>|null */
    public function extendedDataWithProfileMetadata(int $actorId): ?array
    {
        try {
            $row = $this->connection()->fetchAssociative(
                'SELECT n.extended_data,p.metadata FROM public.core_npc n
                 LEFT JOIN public.core_profiles p ON p.id=n.profile_id WHERE n.actor_identity_id = ?',
                [$actorId]
            );
        } catch (\Doctrine\DBAL\Exception $error) {
            return null;
        }

        return $row === false ? null : $row;
    }

    /**
     * The NPC name linked to this actor identity; null when there is no row, the name is NULL or the statement fails (the legacy
     * fetchOne contract: the profile refresh then has no name for this actor).
     */
    public function nameForIdentity(int $actorIdentityId): ?string
    {
        try {
            $value = $this->connection()->fetchOne('SELECT npc_name FROM public.core_npc WHERE actor_identity_id = ? LIMIT 1', [$actorIdentityId]);
        } catch (\Doctrine\DBAL\Exception $error) {
            return null;
        }

        return $value === false || $value === null ? null : (string) $value;
    }

    /**
     * Writes the faction facts of a linked actor into its NPC row's extended data (factions, observation and completeness, each as
     * JSON text) and, when $baseIdentity is not empty, its base reference. False when the statement fails.
     */
    public function mergeFactionData(int $actorIdentityId, string $factionsJson, string $observationJson, string $completenessJson, string $baseIdentity): bool
    {
        return TimelineStateDao::using($this->entityManager)->editWorld(null,
            function () use ($actorIdentityId, $factionsJson, $observationJson, $completenessJson, $baseIdentity) {
                return $this->tryStatement(
                    "UPDATE public.core_npc
                        SET extended_data=jsonb_set(
                            jsonb_set(
                                jsonb_set(COALESCE(extended_data, '{}'::jsonb), '{factions}', CAST(? AS jsonb), true),
                                '{faction_observation}', CAST(? AS jsonb), true
                            ), '{faction_completeness}', CAST(? AS jsonb), true
                        ),
                            base=CASE WHEN CAST(? AS text) <> '' THEN CAST(? AS text) ELSE base END
                      WHERE actor_identity_id = ?",
                    [$factionsJson, $observationJson, $completenessJson, $baseIdentity, $baseIdentity, $actorIdentityId]
                );
            });
    }

    /** The names of the NPCs a playthrough can meet (unscoped or scoped to it), shortest first, at most $limit. @return list<string> */
    public function namesForPlaythrough(string $playthroughId, int $limit): array
    {
        return array_map('strval', $this->connection()->fetchFirstColumn(
            "SELECT DISTINCT npc_name FROM public.core_npc
             WHERE npc_name <> 'The Narrator' AND (scope_playthrough_id IS NULL OR scope_playthrough_id = ?)
             ORDER BY npc_name LIMIT ".max(1, $limit),
            [$playthroughId]
        ));
    }

    /** The lore access tags (comma-separated) of the playthrough's own characters with this name; '' when it has none. */
    public function knowledgeTags(string $playthroughId, string $name): string
    {
        return strval($this->connection()->fetchOne(
            "SELECT string_agg(worldknowledge_tags, ',' ORDER BY id) FROM public.core_npc
              WHERE npc_name = ? AND npc_name <> 'The Narrator' AND (scope_playthrough_id IS NULL OR scope_playthrough_id = ?)",
            [$name, $playthroughId]
        ));
    }

    /**
     * The characters of a playthrough whose own row or profile sets one of two on/off settings, as stored text.
     *
     * @return list<array{npc_name: string, learns: ?string, tracked: ?string}>
     */
    public function learningSwitches(string $playthroughId, string $learnsKey, string $trackedKey): array
    {
        return $this->connection()->fetchAllAssociative(
            "SELECT * FROM (
                SELECT n.npc_name,
                       COALESCE(n.extended_data ->> CAST(:learns AS text), n.metadata ->> CAST(:learns AS text),
                                p.metadata ->> CAST(:learns AS text)) AS learns,
                       COALESCE(n.extended_data ->> CAST(:tracked AS text), n.metadata ->> CAST(:tracked AS text),
                                p.metadata ->> CAST(:tracked AS text)) AS tracked
                FROM public.core_npc n
                LEFT JOIN public.core_profiles p ON p.id = n.profile_id
                WHERE n.npc_name <> 'The Narrator' AND (n.scope_playthrough_id IS NULL OR n.scope_playthrough_id = :playthrough)
                ORDER BY n.id
             ) npc WHERE learns IS NOT NULL OR tracked IS NOT NULL",
            ['learns' => $learnsKey, 'tracked' => $trackedKey, 'playthrough' => $playthroughId]
        );
    }

    /** Rows ordered by primary key, at most $limit. @return list<AbstractNpc> */
    public function findAll(int $limit = 1000): array
    {
        return array_values($this->fresh()->getRepository(AbstractNpc::class)->findBy([], ['id' => 'ASC'], max(1, $limit)));
    }

    /**
     * The character Create Character placed as $formId (eight upper-case hex digits) in this playthrough while no runtime actor
     * speaks as it yet, or null (core_character_creation, CharacterManager/CharacterCreator). On this DAO's session, so a runtime
     * registration links the placed actor to the created profile in its own transaction.
     */
    public function placedCreatedCharacter(string $playthroughId, string $formId, string $sessionId, string $actorId): ?int
    {
        // CharacterCreationDao::bind takes the same lock before looking for an early registration.
        $this->connection()->fetchOne('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [$actorId]);
        $id = $this->connection()->fetchOne(
            "SELECT c.character_id FROM public.core_character_creation c JOIN public.core_npc n ON n.id = c.character_id
             JOIN public.core_runtime_session s ON s.session_id = c.bound_session AND s.playthrough_id = c.playthrough_id
             WHERE c.playthrough_id = ? AND c.bound_rid = ? AND c.bound_session = ? AND s.state = 'active'
               AND c.requested_session = c.bound_session AND n.metadata->>'creator_runtime_actor_id' = ?
               AND NOT EXISTS (SELECT 1 FROM public.core_npc_runtime_actor r
                               WHERE r.playthrough_id = c.playthrough_id AND r.character_id = c.character_id)",
            [$playthroughId, '0x' . strtoupper($formId), $sessionId, $actorId]
        );

        return $id === false || $id === null ? null : (int) $id;
    }

    /**
     * Creates the character of a playthrough-scoped (runtime) actor and returns its id. The legacy name index allows one
     * unbound character per name, so a second actor of the same name gets its form id appended until the identity redesign
     * replaces that index; the display name lives on core_npc_runtime_actor.
     */
    public function createScoped(string $name, string $playthroughId, string $disambiguator): int
    {
        $name = trim($name);
        if ($name === '' || $playthroughId === '') {
            throw new \InvalidArgumentException('A scoped character needs a name and a playthrough.');
        }
        foreach ([$name, $name.' ['.$disambiguator.']'] as $candidate) {
            $id = $this->connection()->fetchOne(
                'INSERT INTO public.core_npc (npc_name, scope_playthrough_id) VALUES (:name, :playthrough)
                 ON CONFLICT (npc_name) WHERE actor_identity_id IS NULL DO NOTHING RETURNING id',
                ['name' => $candidate, 'playthrough' => $playthroughId]
            );
            if ($id !== false && $id !== null) {
                return (int) $id;
            }
        }
        throw new \RuntimeException('The scoped character could not be created.');
    }

    /**
     * Item NPCs (managers/NpcRegistration/ObjectNpcWire): stores one aimed world object (loose item, terminal, radio/activator,
     * container, furniture, light or movable static) as a public or private NPC of its playthrough in one transaction. The object's
     * game identity becomes an ordinary actor identity, the NPC row is locked (lock_profile=1, dynamic_profile=0, bgl.enabled=false)
     * with metadata.object_profile='pending' for BiographyAutofillWorker, and core_npc_actor links its plugin, local reference id,
     * base record and optional base item class when no other character holds that link.
     * Refused (nothing stored, the reason returned) when the object is a legacy talking object of this playthrough, is already an
     * NPC, or the playthrough already has $limit Item NPCs.
     *
     * @param array{ref_plugin: string, ref_id: string, base_plugin: string, base_id: string} $binding normalized
     * @return array{id: int}|array{reason: string}
     */
    public function registerObjectNpc(string $playthroughId, string $fullFormId, string $plugin, string $localId, array $binding,
        string $name, string $bio, string $voice, ?int $profileId, int $limit, bool $isPrivate = false, ?string $baseName = null): array
    {
        $json = json_encode($binding, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $actorClass = $baseName !== null && trim($baseName) !== '' ? mb_substr(trim($baseName), 0, 64, 'UTF-8') : null;
        $basePlugin = strtolower(trim((string) ($binding['base_plugin'] ?? '')));
        $baseFormId = null;
        if (isset($binding['base_id']) && is_string($binding['base_id'])
            && preg_match('/^0x([0-9a-f]{8})$/i', $binding['base_id'], $baseMatch) === 1) {
            $baseHex = strtoupper($baseMatch[1]);
            $baseFull = hexdec($baseHex);
            $baseLocal = str_starts_with($baseHex, 'FE') ? ($baseFull & 0xFFF) : ($baseFull & 0xFFFFFF);
            $baseFormId = str_pad(strtolower(dechex($baseLocal)), 6, '0', STR_PAD_LEFT);
        }
        $work = function () use ($playthroughId, $fullFormId, $plugin, $localId, $json, $name, $bio, $voice, $profileId, $limit, $isPrivate, $actorClass, $basePlugin, $baseFormId): array {
            $db = $this->connection();
            // One registration at a time per playthrough, so the limit and the uniqueness checks see every committed row.
            $db->executeQuery("SELECT pg_advisory_xact_lock(hashtextextended('synth-object-npc:' || ?, 0))", [$playthroughId]);
            if ($this->talkingObjectBound($playthroughId, $json)) return ['reason' => 'talking_object'];
            if ($this->objectNpcBound($playthroughId, $json)) return ['reason' => 'exists'];
            if ((int) $db->fetchOne('SELECT count(*) FROM public.core_npc WHERE scope_playthrough_id = ? AND object_binding IS NOT NULL',
                [$playthroughId]) >= $limit) return ['reason' => 'registry_full'];
            $identities = ActorIdentityDao::using($this->entityManager);
            $identity = $identities->lockFo4Identity($fullFormId, $plugin, $playthroughId)
                ?? $identities->insertFo4($fullFormId, $plugin, $playthroughId, $name);
            if ($identity === null) throw new \RuntimeException('Unable to persist the object NPC identity.');
            // The reference already speaks as an NPC (or did); it never becomes a second one.
            if ($db->fetchOne('SELECT 1 FROM public.core_npc WHERE actor_identity_id = ?', [$identity]) !== false) return ['reason' => 'exists'];
            $metadata = [
                'source' => 'synth',
                'game' => 'fo4',
                'object_npc' => true,
                self::PRIVATE_OBJECT => $isPrivate,
                self::OBJECT_PROFILE => self::OBJECT_PROFILE_PENDING,
                'settings' => [self::BACKGROUND_LIFE_SETTING => false],
            ];
            $id = $db->fetchOne(
                "INSERT INTO public.core_npc (actor_identity_id, npc_name, npc_favorite, lock_profile, dynamic_profile, npc_static_bio, personality, voiceid,
                    refid, profile_id, metadata, extended_data, gamets_last_updated, md5, scope_playthrough_id, object_binding)
                 VALUES (?, ?, 0, 1, 0, ?, NULL, ?, ?, ?, CAST(? AS jsonb), '{}'::jsonb, 0, ?, ?, CAST(? AS jsonb)) RETURNING id",
                [$identity, $name, $bio === '' ? null : $bio,
                    $voice === '' ? null : $voice, $fullFormId, $profileId,
                    json_encode($metadata, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                    md5('synth:npc:actor:'.$identity), $playthroughId, $json]
            );
            if ($id === false || $id === null) throw new \RuntimeException('Unable to persist the object NPC.');
            // The global plugin link is only taken while free: another playthrough's character keeps an earlier one.
            if ($db->fetchOne('SELECT 1 FROM public.core_npc_actor WHERE refid = ? AND plugin = ?', [$localId, $plugin]) === false) {
                NpcActorDao::using($this->entityManager)->save([
                    'refid' => $localId,
                    'plugin' => $plugin,
                    'character_id' => (int) $id,
                    'name' => $name,
                    'actor_class' => $actorClass,
                    'base_plugin' => $basePlugin !== '' ? $basePlugin : null,
                    'base_formid' => $baseFormId,
                ]);
            }

            return ['id' => (int) $id];
        };
        // Never open a management transaction inside an already-open caller legacy transaction.
        $driver = $this->connection()->getDriver();
        if ($driver instanceof \Synth\Core\Doctrine\SharedSessionDriver) {
            $session = $driver->session();
            if (!$session->isTransactionIdle()) {
                return $work();
            }
            if (!method_exists($session, 'withManagementTransaction')) {
                $session->execQuery('BEGIN');
                try {
                    $result = $work();
                    $session->execQuery('COMMIT');
                    return $result;
                } catch (\Throwable $error) {
                    $session->execQuery('ROLLBACK');
                    throw $error;
                }
            }
        }

        return $this->inTransaction($work);
    }

    /**
     * Extracts object NPC settings from decoded metadata. Absent or non-boolean keys keep the defaults:
     * heard by everyone nearby (private: false) and talking while carried (talk_while_carried: true).
     *
     * @param array<string, mixed> $metadata
     * @return array{private: bool, talk_while_carried: bool}
     */
    public static function objectSettingsOf(array $metadata): array
    {
        return [
            self::PRIVATE_OBJECT => ($metadata[self::PRIVATE_OBJECT] ?? false) === true,
            self::TALK_WHILE_CARRIED => ($metadata[self::TALK_WHILE_CARRIED] ?? true) !== false,
        ];
    }

    /**
     * Returns the stored settings of an object NPC (private, talk_while_carried), or null when the row does not exist
     * or is not an object NPC.
     *
     * @return array{private: bool, talk_while_carried: bool}|null
     */
    public function objectSettings(int $npcId): ?array
    {
        $row = $this->connection()->fetchAssociative(
            "SELECT metadata::text AS metadata
               FROM public.core_npc
              WHERE id = ?
                AND (object_binding IS NOT NULL OR (jsonb_typeof(metadata) = 'object' AND metadata->'object_npc' = 'true'::jsonb))",
            [$npcId]
        );
        if ($row === false) {
            return null;
        }
        $decoded = is_string($row['metadata']) ? json_decode($row['metadata'], true) : null;

        return self::objectSettingsOf(is_array($decoded) ? $decoded : []);
    }

    /** True when the NPC row is an Item NPC (object_binding set or metadata.object_npc = true). */
    public function isObjectNpc(int $npcId): bool
    {
        return $this->connection()->fetchOne(
            "SELECT 1 FROM public.core_npc
              WHERE id = ?
                AND (object_binding IS NOT NULL OR (jsonb_typeof(metadata) = 'object' AND metadata->'object_npc' = 'true'::jsonb))",
            [$npcId]
        ) !== false;
    }

    /** True when the NPC row is an object NPC marked private (metadata.private = true). */
    public function isPrivateObject(int $npcId): bool
    {
        return $this->connection()->fetchOne(
            "SELECT 1 FROM public.core_npc
              WHERE id = ? AND object_binding IS NOT NULL
                AND jsonb_typeof(metadata) = 'object'
                AND metadata->'private' = 'true'::jsonb",
            [$npcId]
        ) !== false;
    }

    /** True when the actor identity is bound to a private object NPC (metadata.private = true). */
    public function isPrivateObjectByActorIdentity(int $actorIdentityId): bool
    {
        return $this->connection()->fetchOne(
            "SELECT 1 FROM public.core_npc
              WHERE actor_identity_id = ? AND object_binding IS NOT NULL
                AND jsonb_typeof(metadata) = 'object'
                AND metadata->'private' = 'true'::jsonb",
            [$actorIdentityId]
        ) !== false;
    }

    /** True when the Fallout 4 actor identity is bound to a private object NPC (metadata.private = true). */
    public function isPrivateObjectByActor(string $formId, string $originPlugin, string $playthroughId): bool
    {
        return $this->connection()->fetchOne(
            "SELECT 1 FROM public.core_npc n
              JOIN public.core_actor_identity a ON a.id = n.actor_identity_id
             WHERE a.game = 'fo4' AND upper(a.full_form_id) = upper(?) AND lower(a.origin_plugin) = lower(?) AND a.playthrough_id = ?
               AND n.object_binding IS NOT NULL
               AND jsonb_typeof(n.metadata) = 'object'
               AND n.metadata->'private' = 'true'::jsonb",
            [$formId, $originPlugin, $playthroughId]
        ) !== false;
    }

    /** True when an object NPC of this playthrough is bound to this exact item (the binding as JSON). */
    public function objectNpcBound(string $playthroughId, string $bindingJson): bool
    {
        return $this->connection()->fetchOne(
            'SELECT 1 FROM public.core_npc WHERE scope_playthrough_id = ? AND object_binding = CAST(? AS jsonb)', [$playthroughId, $bindingJson]
        ) !== false;
    }

    /** True when any narrator state of this playthrough binds this exact item as a talking object (docs/TALKING-OBJECTS.md). */
    public function talkingObjectBound(string $playthroughId, string $bindingJson): bool
    {
        return $this->connection()->fetchOne(
            'SELECT 1 FROM public.core_narrator_state s, jsonb_each(s.objects) bound
              WHERE s.playthrough_id = ? AND bound.value = CAST(? AS jsonb) LIMIT 1', [$playthroughId, $bindingJson]
        ) !== false;
    }

    /** The object NPCs of one playthrough, oldest first. @return list<array{binding: array<string, mixed>, name: string, private?: true, talk_while_carried?: false}> */
    public function objectNpcs(string $playthroughId, int $limit): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            "SELECT npc_name, object_binding::text AS binding,
                    CASE WHEN jsonb_typeof(metadata) = 'object' THEN metadata::text ELSE NULL END AS metadata
               FROM public.core_npc
              WHERE scope_playthrough_id = ? AND object_binding IS NOT NULL ORDER BY id LIMIT ?", [$playthroughId, max(1, $limit)]
        );

        return array_map(static function (array $row): array {
            $stored = json_decode((string) $row['binding'], true, 4, JSON_THROW_ON_ERROR);
            // jsonb reorders keys; the wire keeps the binding's own field order.
            $binding = [];
            foreach (['ref_plugin', 'ref_id', 'base_plugin', 'base_id'] as $key) $binding[$key] = $stored[$key] ?? null;

            $decoded = is_string($row['metadata'] ?? null) ? json_decode($row['metadata'], true) : null;
            $settings = self::objectSettingsOf(is_array($decoded) ? $decoded : []);

            $entry = ['binding' => $binding, 'name' => (string) $row['npc_name']];
            if ($settings[self::PRIVATE_OBJECT]) {
                $entry[self::PRIVATE_OBJECT] = true;
            }
            if (!$settings[self::TALK_WHILE_CARRIED]) {
                $entry[self::TALK_WHILE_CARRIED] = false;
            }

            return $entry;
        }, $rows);
    }

    /** One NPC row locked FOR UPDATE until the caller's open transaction ends; null when it does not exist. @return array<string, mixed>|null */
    public function lockRowById(int $id): ?array
    {
        $row = $this->connection()->fetchAssociative('SELECT * FROM public.core_npc WHERE id=? FOR UPDATE', [$id]);

        return $row === false ? null : $row;
    }

    /** Named NPC rows with the columns the memory-bank tools read, by name. @return list<array<string, mixed>> */
    public function namedProfiles(): array
    {
        return $this->connection()->fetchAllAssociative('SELECT id, npc_name, core, npc_static_bio, personality, goals, speechstyle, extended_data FROM core_npc WHERE npc_name IS NOT NULL ORDER BY npc_name ASC');
    }

    /** A gallery selection replaces only the PipVision reference, leaving the published media intact. */
    public function setPortrait(int $id, string $portrait): bool
    {
        return $this->connection()->executeStatement("UPDATE public.core_npc SET metadata = jsonb_set(
                CASE WHEN jsonb_typeof(metadata) = 'object' THEN metadata - 'portrait_media_id' - 'portrait_refresh_requested' ELSE '{}'::jsonb END,
                '{portrait}', to_jsonb(?::text))
            WHERE id = ?", [$portrait, $id]) > 0;
    }

    /** PipVision and in-game captures replace the gallery reference without removing the file. */
    public function setPortraitMedia(int $id, string $mediaId): bool
    {
        return $this->connection()->executeStatement("UPDATE public.core_npc SET metadata = jsonb_set(
                CASE WHEN jsonb_typeof(metadata) = 'object' THEN metadata - 'portrait' - 'portrait_refresh_requested' ELSE '{}'::jsonb END,
                '{portrait_media_id}', to_jsonb(?::text))
            WHERE id = ?", [$mediaId, $id]) > 0;
    }

    /**
     * Reverse lookup of portrait media_id => NPCs so the PipVision gallery can label "Portrait of <NPC>".
     *
     * @return array<string, list<array{id: int, name: string}>>
     */
    public function portraitMediaMap(): array
    {
        $rows = $this->connection()->fetchAllAssociative(<<<'SQL'
            SELECT id, npc_name, metadata->>'portrait_media_id' AS media_id
            FROM public.core_npc
            WHERE jsonb_typeof(metadata) = 'object'
              AND metadata->>'portrait_media_id' IS NOT NULL
              AND metadata->>'portrait_media_id' <> ''
            ORDER BY npc_name ASC, id ASC
            SQL);
        $map = [];
        foreach ($rows as $row) {
            $media = (string) ($row['media_id'] ?? '');
            if ($media === '') {
                continue;
            }
            $map[$media][] = ['id' => (int) $row['id'], 'name' => (string) ($row['npc_name'] ?? '')];
        }

        return $map;
    }

    /** Set or remove just this override on the locked row, retaining chat memory and other private data. */
    public function setPrivateThoughts(int $id, ?bool $enabled): bool
    {
        $override = $enabled === null ? '{}' : json_encode(['PRIVATE_THOUGHTS_ENABLED' => $enabled], JSON_THROW_ON_ERROR);

        return $this->connection()->executeStatement("UPDATE public.core_npc SET extended_data =
                (COALESCE(extended_data, '{}'::jsonb) - 'PRIVATE_THOUGHTS_ENABLED') || ?::jsonb
            WHERE id = ? AND (extended_data IS NULL OR jsonb_typeof(extended_data) = 'object')", [$override, $id]) > 0;
    }

    /**
     * Sets one of the NPC's own switches, Recollections (middle_term_enabled) or Auto Greeting (salutation_after_a_while), or
     * removes it (null) so its profile decides again. Everything else in extended_data stays.
     */
    public function setOwnSwitch(int $id, string $key, ?bool $enabled): bool
    {
        if (!in_array($key, ['middle_term_enabled', 'salutation_after_a_while'], true)) {
            throw new \InvalidArgumentException('Unknown NPC switch.');
        }
        $override = $enabled === null ? '{}' : json_encode([$key => $enabled], JSON_THROW_ON_ERROR);

        return $this->connection()->executeStatement("UPDATE public.core_npc SET extended_data =
                (COALESCE(extended_data, '{}'::jsonb) - ?::text) || ?::jsonb
            WHERE id = ? AND (extended_data IS NULL OR jsonb_typeof(extended_data) = 'object')", [$key, $override, $id]) > 0;
    }

    /** Change only the editor's override on the current row. An empty selection restores inheritance. */
    public function setDynamicProfileFields(int $id, array $fields): bool
    {
        $override = $fields === [] ? '{}' : json_encode(['DYNAMIC_PROFILE_FIELDS' => $fields], JSON_THROW_ON_ERROR);

        return $this->connection()->executeStatement("UPDATE public.core_npc SET metadata =
                CASE WHEN jsonb_typeof(metadata) = 'object' THEN metadata - 'DYNAMIC_PROFILE_FIELDS' ELSE '{}'::jsonb END
                || ?::jsonb WHERE id = ?", [$override, $id]) > 0;
    }

    /** Number of characters (home dashboard). */
    public function dashboardCount(): int
    {
        return (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM core_npc');
    }

    /** Gender and race of the character with this reference id, or null. @return array<string, mixed>|null */
    public function genderAndRaceByRefid(string $refid): ?array
    {
        $row = $this->connection()->fetchAssociative('SELECT gender, race FROM core_npc WHERE refid = ?', [$refid]);

        return $row === false ? null : $row;
    }

    /**
     * The rechat responder candidates among the captured actors of a scene, in capture order, with their NPC row and profile
     * metadata. The NPC and profile rows are locked FOR SHARE, as the legacy read did. Null when the read fails.
     *
     * @return list<array<string, mixed>>|null
     */
    public function rechatCandidates(string $capturedActorsJson, string $sessionId): ?array
    {
        return $this->rowsOrNull("SELECT a.id AS actor_identity_id,n.id AS npc_id,n.profile_id,
            to_jsonb(n) AS npc,captured.actor AS identity,p.metadata AS profile_metadata
        FROM jsonb_array_elements(:p1::jsonb) WITH ORDINALITY captured(actor,ordinal)
        JOIN public.core_actor_identity a ON a.game='fo4' AND upper(a.full_form_id)=upper(captured.actor->>'form_id')
            AND lower(a.origin_plugin)=lower(captured.actor->>'origin_plugin')
            AND a.playthrough_id=captured.actor->>'playthrough_id'
        JOIN public.core_runtime_session s ON s.session_id=:p2 AND s.playthrough_id=a.playthrough_id
        JOIN public.core_npc n ON n.actor_identity_id=a.id
        JOIN public.core_profiles p ON p.id=n.profile_id
        ORDER BY captured.ordinal FOR SHARE OF n,p", [$capturedActorsJson, $sessionId]);
    }

    /**
     * Id, actor identity and name of one character; with $lock the row is locked FOR UPDATE until the caller's open
     * transaction ends. Null when the character does not exist.
     *
     * @return array<string, mixed>|null
     */
    public function linkRow(int $id, bool $lock = false): ?array
    {
        $row = $this->connection()->fetchAssociative('SELECT id, actor_identity_id, npc_name FROM public.core_npc WHERE id = ?'.($lock ? ' FOR UPDATE' : ''), [$id]);

        return $row === false ? null : $row;
    }

    /** The whole row of one character, or null. @return array<string, mixed>|null */
    public function row(int $id): ?array
    {
        $row = $this->connection()->fetchAssociative('SELECT * FROM public.core_npc WHERE id = ?', [$id]);

        return $row === false ? null : $row;
    }

    /** Resolve the same six-digit placement as Known NPCs. A light plugin contributes three digits. */
    public function linkedToPlacement(string $local, string $plugin, string $playthrough): array
    {
        return $this->connection()->fetchAllAssociative(
            "SELECT n.id FROM public.core_actor_identity a
             LEFT JOIN public.core_npc n ON n.actor_identity_id = a.id AND upper(n.refid) = upper(a.full_form_id)
               AND (n.scope_playthrough_id IS NULL OR n.scope_playthrough_id = a.playthrough_id)
               AND NOT jsonb_exists(a.metadata, 'runtime_actor_id')
               AND coalesce(a.metadata->>'reference_kind', 'placed') = 'placed'
             WHERE a.game = 'fo4' AND a.playthrough_id = ? AND lower(a.origin_plugin) = lower(?)
               AND a.full_form_id ~* '^0x[0-9a-f]{8}$' AND upper(left(a.full_form_id, 4)) <> '0XFF'
               AND upper(a.full_form_id) <> '0X00000014'
               AND lpad(lower(right(a.full_form_id, CASE WHEN upper(left(a.full_form_id, 4)) = '0XFE'
                   THEN 3 ELSE 6 END)), 6, '0') = ?
             LIMIT 2",
            [$playthrough, $plugin, $local]
        );
    }

    /**
     * Up to two characters linked to the Fallout 4 actor identity with this form id (case-insensitive), origin plugin
     * (case-insensitive) and playthrough, ordered by id; two rows mean the link is ambiguous.
     *
     * @return list<array<string, mixed>> id, actor_identity_id, npc_name and scope_playthrough_id
     */
    public function linkedToActor(string $formId, string $originPlugin, string $playthroughId): array
    {
        return $this->connection()->fetchAllAssociative(
            "SELECT n.id, n.actor_identity_id, n.npc_name, n.scope_playthrough_id FROM public.core_npc n
             JOIN public.core_actor_identity a ON a.id = n.actor_identity_id
             WHERE a.game = 'fo4' AND upper(a.full_form_id) = upper(?) AND lower(a.origin_plugin) = lower(?) AND a.playthrough_id = ?
             ORDER BY n.id LIMIT 2",
            [$formId, $originPlugin, $playthroughId]
        );
    }

    /** The whole row of the profile bound to an actor identity, or null. @return array<string, mixed>|null */
    public function rowByActorIdentity(int $actorIdentityId): ?array
    {
        $row = $this->connection()->fetchAssociative('SELECT * FROM public.core_npc WHERE actor_identity_id = ? LIMIT 1', [$actorIdentityId]);

        return $row === false ? null : $row;
    }

    /** As rowByActorIdentity(), with the row locked FOR UPDATE until the caller's open transaction ends. @return array<string, mixed>|null */
    public function lockRowByActorIdentity(int $actorIdentityId): ?array
    {
        $row = $this->connection()->fetchAssociative('SELECT * FROM public.core_npc WHERE actor_identity_id = ? FOR UPDATE', [$actorIdentityId]);

        return $row === false ? null : $row;
    }

    /** The name of the profile with this md5, or null. */
    public function nameByMd5(string $md5): ?string
    {
        $name = $this->connection()->fetchOne('SELECT npc_name FROM public.core_npc WHERE md5 = ? LIMIT 1', [$md5]);

        return $name === false || $name === null ? null : (string) $name;
    }

    /** The whole row of the profile with this name, compared without case, or null. @return array<string, mixed>|null */
    public function rowByNameIgnoreCase(string $name): ?array
    {
        $row = $this->connection()->fetchAssociative('SELECT * FROM public.core_npc WHERE lower(npc_name) = lower(?) LIMIT 1', [$name]);

        return $row === false ? null : $row;
    }

    /** Fills the base id of the profile with this name that is not bound to an actor identity, when it has none yet. False when the statement fails. */
    public function fillBaseWhereEmpty(string $name, string $baseId): bool
    {
        try {
            $this->connection()->executeStatement(
                "UPDATE public.core_npc SET base = COALESCE(NULLIF(base, ''), ?) WHERE npc_name = ? AND actor_identity_id IS NULL",
                [$baseId, $name]
            );
        } catch (DbalException $error) {
            return false;
        }

        return true;
    }

    /** Stores the last known coordinates (JSON text) in the metadata of the profile with this name that is not bound to an actor identity. False when the statement fails. */
    public function setLastCoordsWhereUnbound(string $name, string $coordsJson): bool
    {
        try {
            $this->connection()->executeStatement(
                "UPDATE public.core_npc SET metadata = jsonb_set(COALESCE(metadata, '{}'::jsonb), '{last_coords}', CAST(? AS jsonb), true) WHERE npc_name = ? AND actor_identity_id IS NULL",
                [$coordsJson, $name]
            );
        } catch (DbalException $error) {
            return false;
        }

        return true;
    }

    /** The metadata row of the character with this exact name (first match), or null. @return array<string, mixed>|null */
    public function metadataByName(string $name): ?array
    {
        $row = $this->connection()->fetchAssociative('SELECT metadata FROM core_npc WHERE npc_name = ? LIMIT 1', [$name]);

        return $row === false ? null : $row;
    }

    /** Voice id and extended data of the character with this exact name (first match), or null. @return array<string, mixed>|null */
    public function voiceByName(string $name): ?array
    {
        $row = $this->connection()->fetchAssociative('SELECT voiceid, extended_data FROM core_npc WHERE npc_name = ? LIMIT 1', [$name]);

        return $row === false ? null : $row;
    }

    /** Voice id and extended data of the character bound to this Fallout 4 actor identity, or null. @return array<string, mixed>|null */
    public function voiceByActor(string $formId, string $originPlugin, string $playthroughId): ?array
    {
        $row = $this->connection()->fetchAssociative(
            "SELECT n.voiceid, n.extended_data FROM public.core_npc n JOIN public.core_actor_identity a ON a.id = n.actor_identity_id
             WHERE a.game = 'fo4' AND upper(a.full_form_id) = upper(?) AND lower(a.origin_plugin) = lower(?) AND a.playthrough_id = ?",
            [$formId, $originPlugin, $playthroughId]
        );

        return $row === false ? null : $row;
    }

    /**
     * Up to two rows {id, npc_name, public_summary, public_appearance} of the characters bound to this exact Fallout 4 actor
     * identity (more than one means the binding is ambiguous). Read-only. @return list<array<string, mixed>>
     */
    public function publicProfilesByActor(string $formId, string $originPlugin, string $playthroughId): array
    {
        return $this->connection()->fetchAllAssociative(
            "SELECT n.id, n.npc_name, n.public_summary, n.public_appearance FROM public.core_npc n
             JOIN public.core_actor_identity a ON a.id = n.actor_identity_id
             WHERE a.game = 'fo4' AND upper(a.full_form_id) = upper(?) AND lower(a.origin_plugin) = lower(?) AND a.playthrough_id = ?
             LIMIT 2",
            [$formId, $originPlugin, $playthroughId]
        );
    }

    /** Up to two profile rows of the characters bound to this actor identity (more than one means the binding is ambiguous). @return list<array<string, mixed>> */
    public function profileRowsByActor(int $actorIdentityId): array
    {
        return $this->connection()->fetchAllAssociative(
            'SELECT id, npc_name, npc_static_bio, personality, occupation, skills, speechstyle, goals FROM public.core_npc WHERE actor_identity_id = ? LIMIT 2',
            [$actorIdentityId]
        );
    }

    /**
     * Every unlocked NPC profile with its origin plugin, row-locked FOR UPDATE OF n in id order. The lock lasts as long as
     * the caller's transaction, and the caller owns it. Throws when the read fails.
     *
     * @return list<array<string, mixed>>
     */
    public function lockUnlockedProfilesWithOrigin(): array
    {
        return $this->connection()->fetchAllAssociative(
            'SELECT n.*,a.origin_plugin FROM public.core_npc n JOIN public.core_actor_identity a ON a.id=n.actor_identity_id WHERE COALESCE(n.lock_profile,0)<>1 ORDER BY n.id FOR UPDATE OF n'
        );
    }

    /**
     * Seeds the profile row of a character from its captured actor or bio template. A new row is inserted; on conflict (the actor
     * identity, or the name when there is no identity) an unlocked profile fills only its empty or placeholder fields and a locked
     * profile keeps every authored field. Empty strings are stored as NULL. Throws when the statement fails.
     *
     * For a legacy actor_profile inside the caller's transaction, return the inserted ID or zero on refresh.
     * Other seeds return zero. Only INSERT sets profile_id. Refresh preserves even an unlocked NULL.
     *
     * @param array<string, mixed> $fields core, npc_static_bio, worldknowledge_tags, personality, sentiments, occupation, appearance,
     *                                      skills, speechstyle, goals, gender, race, voice, baseid
     */
    public function seedProfile(?int $actorId, string $npcName, array $fields, string $refid, ?int $profileId, string $metadataJson, string $extendedJson,
        string $profileToken, bool $mappedCreature, string $actorProfileVoice, bool $legacyRegistration = false): int
    {
        $conflict = $actorId === null ? '(npc_name) WHERE actor_identity_id IS NULL' : '(actor_identity_id) WHERE actor_identity_id IS NOT NULL';
        $nullable = static fn(string $value): ?string => trim($value) === '' ? null : trim($value);
        $rawSentiments = $fields['sentiments'] ?? null;
        $sentimentsJson = null;
        if ($rawSentiments !== null && (!is_string($rawSentiments) || trim($rawSentiments) !== '')) {
            $sentimentsJson = SentimentSeed::encode($rawSentiments);
        }
        $parameters = [$actorId, $npcName];
        foreach (['core', 'npc_static_bio', 'worldknowledge_tags', 'personality'] as $key) {
            $parameters[] = $nullable((string) ($fields[$key] ?? ''));
        }
        $parameters[] = $sentimentsJson;
        foreach (['occupation', 'appearance', 'skills', 'speechstyle', 'goals', 'gender', 'race', 'voice'] as $key) {
            $parameters[] = $nullable((string) ($fields[$key] ?? ''));
        }
        array_push($parameters, $refid !== '' ? $refid : null, $nullable((string) ($fields['baseid'] ?? '')), $profileId, $metadataJson, $extendedJson,
            $profileToken);
        $insert = "INSERT INTO public.core_npc (actor_identity_id, npc_name, npc_favorite, lock_profile, core, npc_static_bio, worldknowledge_tags,
                personality, sentiments, occupation, appearance, skills, speechstyle, goals, gender, race, voiceid, refid, base, profile_id,
                metadata, extended_data, gamets_last_updated, md5)
             VALUES (?, ?, 0, 0, ?, ?, ?, ?, CAST(? AS jsonb), ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, CAST(? AS jsonb), CAST(? AS jsonb), 0, ?)
        ON CONFLICT {$conflict}";
        if ($legacyRegistration && $actorId === null) {
            // Only RETURNING from the insert can authorize rules.
            $id = $this->connection()->fetchOne($insert.' DO NOTHING RETURNING id', $parameters);
            if ($id !== false) {
                return (int) $id;
            }
            // Pin the conflict owner through metadata updates. A concurrent deletion must not turn a refresh into an insert.
            $existing = $this->connection()->fetchAssociative(
                'SELECT refid FROM public.core_npc WHERE actor_identity_id IS NULL AND scope_playthrough_id IS NULL AND npc_name = ? FOR UPDATE',
                [$npcName]
            );
            if (!$existing) {
                throw new \RuntimeException('Legacy NPC changed during registration.');
            }
        }
        array_push($parameters, $mappedCreature ? 'true' : 'false', $nullable($actorProfileVoice));
        // PostgreSQL checks the locked conflict row, even if a competing seed just created or changed it.
        // Missing references retain name-only matching. Opaque references must match exactly.
        $ownership = '';
        if ($actorId === null) {
            $ownership = " WHERE public.core_npc.scope_playthrough_id IS NULL";
            if ($refid !== '') {
                $stored = "btrim(public.core_npc.refid, E' \\t\\n\\r\\013')";
                $ownership .= " AND (NULLIF({$stored}, '') IS NULL OR {$stored} = EXCLUDED.refid";
                if (preg_match('/^(?:0x)?([a-f0-9]{1,8})$/iD', $refid, $match)) {
                    $ownership .= " OR ({$stored} ~ '^(0[xX])?[a-fA-F0-9]{1,8}$'
                        AND lpad(upper(regexp_replace({$stored}, '^0[xX]', '')), 8, '0') = ?)";
                    $parameters[] = str_pad(strtoupper($match[1]), 8, '0', STR_PAD_LEFT);
                }
                $ownership .= ')';
            }
        }
        $affected = $this->connection()->executeStatement(
            $insert." DO UPDATE SET
            npc_name = EXCLUDED.npc_name,
            md5 = COALESCE(NULLIF(public.core_npc.md5, ''), EXCLUDED.md5),
            core = CASE WHEN public.core_npc.lock_profile = 1 THEN public.core_npc.core ELSE COALESCE(NULLIF(public.core_npc.core, ''), EXCLUDED.core) END,
            npc_static_bio = CASE WHEN public.core_npc.lock_profile = 1 THEN public.core_npc.npc_static_bio ELSE COALESCE(NULLIF(public.core_npc.npc_static_bio, ''), EXCLUDED.npc_static_bio) END,
            worldknowledge_tags = CASE WHEN public.core_npc.lock_profile = 1 THEN public.core_npc.worldknowledge_tags ELSE COALESCE(NULLIF(public.core_npc.worldknowledge_tags, ''), EXCLUDED.worldknowledge_tags) END,
            personality = CASE
                WHEN public.core_npc.lock_profile = 1 THEN public.core_npc.personality
                WHEN public.core_npc.personality IN (
                    'A Fallout 4 wasteland resident. Replace this generated SYNTH seed profile with richer character data when available.',
                    'A Fallout 4 wasteland resident. Replace this generated SYNTH seed profile with richer character data when available.'
                )
                    THEN EXCLUDED.personality
                ELSE COALESCE(NULLIF(public.core_npc.personality, ''), EXCLUDED.personality)
            END,
            sentiments = CASE WHEN public.core_npc.lock_profile = 1 THEN public.core_npc.sentiments ELSE COALESCE(public.core_npc.sentiments, EXCLUDED.sentiments) END,
            occupation = CASE WHEN public.core_npc.lock_profile = 1 THEN public.core_npc.occupation ELSE COALESCE(NULLIF(public.core_npc.occupation, ''), EXCLUDED.occupation) END,
            appearance = CASE WHEN public.core_npc.lock_profile = 1 THEN public.core_npc.appearance ELSE COALESCE(NULLIF(public.core_npc.appearance, ''), EXCLUDED.appearance) END,
            skills = CASE WHEN public.core_npc.lock_profile = 1 THEN public.core_npc.skills ELSE COALESCE(NULLIF(public.core_npc.skills, ''), EXCLUDED.skills) END,
            speechstyle = CASE
                WHEN public.core_npc.lock_profile = 1 THEN public.core_npc.speechstyle
                WHEN public.core_npc.speechstyle = 'Speaks plainly and reacts to the Sole Survivor and the current situation.'
                    THEN EXCLUDED.speechstyle
                ELSE COALESCE(NULLIF(public.core_npc.speechstyle, ''), EXCLUDED.speechstyle)
            END,
            goals = CASE WHEN public.core_npc.lock_profile = 1 THEN public.core_npc.goals ELSE COALESCE(NULLIF(public.core_npc.goals, ''), EXCLUDED.goals) END,
            gender = CASE WHEN public.core_npc.lock_profile = 1 THEN public.core_npc.gender ELSE COALESCE(NULLIF(EXCLUDED.gender, ''), public.core_npc.gender) END,
            race = CASE WHEN public.core_npc.lock_profile = 1 THEN public.core_npc.race ELSE COALESCE(NULLIF(EXCLUDED.race, ''), public.core_npc.race) END,
            voiceid = CASE
                WHEN public.core_npc.lock_profile = 1 THEN public.core_npc.voiceid
                WHEN CAST(? AS boolean)
                 AND (
                    NULLIF(public.core_npc.voiceid, '') IS NULL
                    OR lower(public.core_npc.voiceid) = lower(CAST(? AS text))
                 ) THEN EXCLUDED.voiceid
                ELSE COALESCE(NULLIF(public.core_npc.voiceid, ''), NULLIF(EXCLUDED.voiceid, ''))
            END,
            refid = COALESCE(NULLIF(EXCLUDED.refid, ''), public.core_npc.refid),
            base = COALESCE(NULLIF(EXCLUDED.base, ''), public.core_npc.base),
            metadata = COALESCE(public.core_npc.metadata, '{}'::jsonb) || EXCLUDED.metadata,
            extended_data = CASE
                WHEN public.core_npc.lock_profile = 1
                    THEN COALESCE(public.core_npc.extended_data, '{}'::jsonb)
                -- Empty PHP maps can encode as []. Merge objects so a refresh cannot wrap the stored settings in a list.
                ELSE COALESCE(NULLIF(public.core_npc.extended_data, '[]'::jsonb), '{}'::jsonb)
                    || (COALESCE(NULLIF(EXCLUDED.extended_data, '[]'::jsonb), '{}'::jsonb)
                        - 'auto_diary_enabled' - 'auto_diary_wait_enabled')
            END,
            gamets_last_updated = EXCLUDED.gamets_last_updated{$ownership}",
            $parameters
        );
        if ($actorId === null && $affected !== 1) {
            throw new \RuntimeException('Conflicting legacy NPC owner.');
        }
        return 0;
    }

    /**
     * Sets the given columns of one NPC that is not profile-locked. The keys of $values are column names from the checked-in
     * content field list and must be plain identifiers. False when the statement fails.
     *
     * @param array<string, string> $values
     */
    public function fillUnlockedProfile(int $id, array $values): bool
    {
        $assignments = [];
        foreach (array_keys($values) as $column) {
            if (!is_string($column) || preg_match('/^[a-z_][a-z0-9_]*$/', $column) !== 1) {
                return false;
            }
            $assignments[] = $column.'=?';
        }
        if ($assignments === []) {
            return false;
        }
        try {
            $this->connection()->executeStatement(
                'UPDATE public.core_npc SET '.implode(',', $assignments).' WHERE id=? AND COALESCE(lock_profile,0)<>1',
                [...array_values($values), $id]
            );

            return true;
        } catch (DbalException|DriverException $error) {
            return false;
        }
    }

    /** NPCs with a delivered line in the loaded game, newest first. @return list<array{id: int, name: string}> */
    public function previewSpeakers(array $session): array
    {
        $rows = $this->connection()->fetchAllAssociative(<<<'SQL'
            SELECT n.id, left(n.npc_name, 100) AS name
              FROM (SELECT speaker_identity_id, max(receipt_at) AS last_at FROM public.core_dialogue_utterance
                     WHERE session_id = ? AND generation = ? AND state IN ('spoken','presented') AND receipt_at IS NOT NULL
                     GROUP BY speaker_identity_id) u
              JOIN public.core_npc n ON n.actor_identity_id = u.speaker_identity_id AND n.npc_name <> 'The Narrator'
             ORDER BY u.last_at DESC, n.id LIMIT 50
            SQL, [$session['session_id'], $session['active_generation']]);

        return array_map(static fn (array $row): array => ['id' => (int) $row['id'], 'name' => (string) $row['name']], $rows);
    }

    /**
     * Select the latest delivered line first so an ineligible speaker never reveals an older profile. $npc picks that NPC's
     * latest line instead of the newest one of all.
     */
    public function previewSpeaker(array $session, ?int $npc = null): ?array
    {
        $plan = CharacterDao::PREVIEW_PLAN;
        $speaker = $npc === null ? '' : 'AND speaker_identity_id = (SELECT actor_identity_id FROM public.core_npc WHERE id = ?)';
        $row = $this->connection()->fetchAssociative(<<<SQL
            WITH last_line AS (
                SELECT session_id, generation, request_id, turn_id, speaker_identity_id, context_sequence, receipt_at,
                       prompt_call_id, prompt_plan_sha256
                  FROM public.core_dialogue_utterance
                 WHERE session_id = ? AND generation = ? AND state IN ('spoken','presented')
                   AND receipt_at IS NOT NULL $speaker
                 ORDER BY receipt_at DESC, created_at DESC, line_id DESC LIMIT 1
            )
            SELECT n.id, left(n.npc_name, 100) AS name,
                   CASE WHEN length(n.personality) <= 4096 THEN n.personality END AS personality,
                   CASE WHEN length(n.occupation) <= 4096 THEN n.occupation END AS occupation,
                   CASE WHEN length(n.appearance) <= 4096 THEN n.appearance END AS appearance,
                   CASE WHEN length(n.goals) <= 4096 THEN n.goals END AS goals,
                   setting.config_value AS selection, u.request_id, u.turn_id, u.receipt_at,
                   u.prompt_call_id,
                   CASE WHEN u.prompt_plan_sha256 = ($plan)
                        AND l.call_kind = 'stream' AND l.purpose = 'dialogue' AND l.status = 'completed'
                        AND l.replay_of_id IS NULL AND l.error_class IS NULL AND l.error_message IS NULL
                        AND NOT l.request_truncated AND NOT l.response_truncated
                        AND l.driver = 'openai-compatible' AND c.driver = 'openaijson'
                        AND l.connector_id = c.id AND l.model = c.model AND l.correlation_id = u.turn_id
                        AND l.request->>'call' = 'stream' AND l.request->>'usage_source' = 'provider_trailer_v1'
                        AND l.prompt_tokens > 0 AND l.usage->'prompt_tokens' = to_jsonb(l.prompt_tokens)
                        AND l.created_at BETWEEN e.claimed_at AND l.finished_at
                        AND l.finished_at <= e.completed_at AND e.completed_at <= current_timestamp
                        AND l.created_at >= current_timestamp - interval '15 minutes'
                        AND (r.active_turn_id IS NULL OR r.active_turn_id = u.turn_id)
                        AND NOT EXISTS (SELECT 1 FROM public.core_request_execution x
                            WHERE x.session_id = u.session_id AND x.generation = u.generation
                              AND x.event_type IN ('input_text','input_audio') AND x.request_id <> u.request_id
                              AND x.claimed_at >= e.claimed_at)
                        AND NOT EXISTS (SELECT 1 FROM public.core_config_setting g
                            WHERE g.scope = 'general' AND (g.updated_at IS NULL OR g.updated_at >= e.claimed_at))
                        AND NOT EXISTS (SELECT 1 FROM public.core_runtime_context newer
                            WHERE newer.session_id = u.session_id AND newer.generation = u.generation
                              AND newer.snapshot_sequence > u.context_sequence)
                        THEN l.prompt_tokens END AS recorded
              FROM last_line u
              JOIN public.core_runtime_session r ON r.session_id = u.session_id AND r.active_generation = u.generation
                   AND r.playthrough_id = ? AND r.state = 'active'
              JOIN public.core_request_execution e ON e.session_id = u.session_id AND e.request_id = u.request_id
                   AND e.turn_id = u.turn_id AND e.generation = u.generation AND e.event_type IN ('input_text','input_audio')
                   AND e.state = 'complete' AND e.error_code IS NULL
              JOIN public.core_runtime_context origin ON origin.session_id = u.session_id
                   AND origin.generation = u.generation AND origin.snapshot_sequence = u.context_sequence
                   AND origin.playthrough_id = r.playthrough_id AND origin.player_identity_id <> u.speaker_identity_id
              JOIN public.core_actor_identity a ON a.id = u.speaker_identity_id AND a.game = 'fo4'
                   AND a.playthrough_id = r.playthrough_id
              JOIN public.core_npc n ON n.actor_identity_id = a.id AND n.npc_name <> 'The Narrator'
                   AND (n.scope_playthrough_id IS NULL OR n.scope_playthrough_id = a.playthrough_id)
              LEFT JOIN public.core_profiles p ON p.id = n.profile_id
              LEFT JOIN public.core_llm_connector c ON c.id = p.llm_primary_id
              LEFT JOIN public.core_llm_request_log l ON l.id = u.prompt_call_id
              LEFT JOIN public.core_config_setting setting ON setting.scope = 'general'
                   AND setting.config_key = 'PROMPT_CONTEXT_OPTIONS'
             WHERE NOT EXISTS (SELECT 1 FROM public.core_npc other WHERE other.actor_identity_id = a.id AND other.id <> n.id)
            SQL, [$session['session_id'], $session['active_generation'], ...($npc === null ? [] : [$npc]), $session['playthrough_id']]);

        return $row === false ? null : $row;
    }

    /** Only a unique Fallout actor linked to the loaded playthrough. Never resolve by label. */
    /**
     * The game actor of one NPC in one playthrough, for the NPC editor's game calls: its form id, plugin and name, through
     * the NPC's own actor identity (game fo4, this playthrough, not shared with another NPC); null when there is none.
     *
     * @return array{form_id: string, origin_plugin: string, name: string}|null
     */
    public function liveActor(int $id, string $playthrough): ?array
    {
        $row = $this->connection()->fetchAssociative(<<<'SQL'
            SELECT upper(a.full_form_id) AS form_id, a.origin_plugin, n.npc_name AS name
              FROM public.core_npc n JOIN public.core_actor_identity a ON a.id = n.actor_identity_id
             WHERE n.id = ? AND a.game = 'fo4' AND a.playthrough_id = ?
               AND (n.scope_playthrough_id IS NULL OR n.scope_playthrough_id = a.playthrough_id)
               AND NOT EXISTS (SELECT 1 FROM public.core_npc other
                                WHERE other.actor_identity_id = a.id AND other.id <> n.id)
            SQL, [$id, $playthrough]);
        if ($row === false) {
            return null;
        }
        $form = '0x' . substr((string) $row['form_id'], 2);

        return ['form_id' => $form, 'origin_plugin' => (string) $row['origin_plugin'], 'name' => (string) $row['name']];
    }

    /**
     * The registered NPCs with exactly one actor link in this playthrough (the ones liveActor() can move), at most $limit,
     * oldest first: the narrator's Bring here candidates (A87-3).
     *
     * @return list<array{id: int, name: string, form_id: string, origin_plugin: string}>
     */
    public function linkedActors(string $playthrough, int $limit): array
    {
        $rows = $this->connection()->fetchAllAssociative(<<<'SQL'
            SELECT n.id, n.npc_name AS name, upper(a.full_form_id) AS form_id, a.origin_plugin
              FROM public.core_npc n JOIN public.core_actor_identity a ON a.id = n.actor_identity_id
             WHERE a.game = 'fo4' AND a.playthrough_id = ? AND n.npc_name <> 'The Narrator'
               AND (n.scope_playthrough_id IS NULL OR n.scope_playthrough_id = a.playthrough_id)
               AND NOT EXISTS (SELECT 1 FROM public.core_npc other
                                WHERE other.actor_identity_id = a.id AND other.id <> n.id)
             ORDER BY n.id
            SQL . ' LIMIT ' . max(1, $limit), [$playthrough]);

        return array_map(static fn (array $row): array => ['id' => (int) $row['id'], 'name' => (string) $row['name'],
            'form_id' => '0x' . substr((string) $row['form_id'], 2), 'origin_plugin' => (string) $row['origin_plugin']], $rows);
    }

    public function knowledgeReader(int $id, string $playthrough): ?array
    {
        $row = $this->connection()->fetchAssociative(<<<'SQL'
            SELECT a.id AS actor_identity_id, n.worldknowledge_tags,
                   n.extended_data->>'baseid' AS baseid, n.extended_data->>'base_origin_plugin' AS plugin
              FROM public.core_npc n JOIN public.core_actor_identity a ON a.id = n.actor_identity_id
             WHERE n.id = ? AND a.game = 'fo4' AND a.playthrough_id = ?
               AND (n.scope_playthrough_id IS NULL OR n.scope_playthrough_id = a.playthrough_id)
               AND NOT EXISTS (SELECT 1 FROM public.core_npc other
                                WHERE other.actor_identity_id = a.id AND other.id <> n.id)
               AND octet_length(coalesce(n.worldknowledge_tags,'')) <= 2048
               AND CASE WHEN (n.metadata IS NULL OR jsonb_typeof(n.metadata::jsonb) = 'object')
                         AND (n.extended_data IS NULL OR jsonb_typeof(n.extended_data::jsonb) = 'object')
                   THEN NOT EXISTS (
                       SELECT 1 FROM jsonb_object_keys(coalesce(n.metadata::jsonb,'{}'::jsonb)
                           || coalesce(n.extended_data::jsonb,'{}'::jsonb)) k
                        -- Match PHP trim on override keys. PostgreSQL jsonb excludes NUL.
                        WHERE btrim(k, E' \t\n\r\013') = 'WORLDKNOWLEDGE')
                   ELSE false END
            SQL, [$id, $playthrough]);

        return $row === false ? null : $row;
    }

    /** How many NPCs override at least one of these settings in metadata or extended_data (not null, '' or []). Reads only. */
    public function countSettingOverrides(array $keys): int
    {
        return (int) $this->connection()->fetchOne(
            "SELECT count(*) FROM public.core_npc n WHERE EXISTS (
                SELECT 1 FROM jsonb_each(CASE WHEN jsonb_typeof(n.metadata) = 'object' THEN n.metadata ELSE '{}'::jsonb END
                    || CASE WHEN jsonb_typeof(n.extended_data) = 'object' THEN n.extended_data ELSE '{}'::jsonb END) e
                WHERE e.key = ANY(?::text[]) AND e.value NOT IN ('null', '\"\"', '[]'))",
            ['{' . implode(',', $keys) . '}']
        );
    }
}
