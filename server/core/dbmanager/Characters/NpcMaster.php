<?php

namespace Synth\Core\DbManager\Characters;

if (!function_exists('synthParseStableFormReference')) {
    require_once(dirname(__DIR__, 3).'/lib/core/game_plugins.php');
}
require_once(dirname(__DIR__, 3).'/managers/TtsStudio/Native/voice_clone_resolver.php');
require_once(dirname(__DIR__, 3).'/managers/CharacterManager/Native/synth_npc_identity.php');

class NpcMaster
{
    private $table = "core_npc";
    private $db;
    private $rows;
    private string $lastError = '';

    private bool $turnMetadataOnly = false;

    // Keep incidental turn writes separate from assignment edits, even with a stale NPC snapshot.
    public function forTurnMetadata(): self {
        $writer = clone $this;
        $writer->turnMetadataOnly = true;
        return $writer;
    }

    public static function profileExists($npcName)
    {
        if (!\Synth\Bootstrap::has('db')) \Synth\Bootstrap::set('db', new \sql());
        return (bool)(new self())->getByName($npcName);
    }

    public function __construct()
    {
        $this->db = \Synth\Bootstrap::db();
        // Without a session the DAO stays null, so pure helpers still work and database calls fail as before.
        if ($this->db !== null) {
            $this->rows = new \Synth\Core\DbManager\Dao\NpcMasterRowsDao($this->db);
        }
    }

    // Create (Insert)
    public function create($data)
    {
        // All new/imported NPC rows preserve legacy expertise in Background rather than a Skills field.
        if (is_array($data) && is_string($data['skills'] ?? null) && trim($data['skills'])!=='') {
            require_once dirname(__DIR__, 3).'/managers/CharacterManager/Native/synth_biography.php';
            $data['npc_static_bio']=synth_biography_background(strval($data['npc_static_bio'] ?? ''),$data['skills']);
            $data['skills']='';
        }
        if (synth_npc_native_request()) {
            require_once dirname(__DIR__, 3).'/managers/ListenerManager/Native/synth_runtime.php';
            synth_ensure_npc($this->db,(string)($data['npc_name'] ?? ''));
            $owned=$this->getByName($data['npc_name']);
            if (!$owned) throw new \RuntimeException('Native profile creation did not return its owner.');
            return $this->update($owned['id'],$data,$owned);
        }
        // Prevent creating The Narrator - it's now managed via core_narrator table
        if (isset($data["npc_name"]) && $data["npc_name"] === "The Narrator") {
            throw new \Exception("The Narrator cannot be created via NpcMaster. Use the Narrator class and Narrator Management UI instead.");
        }

        $data = $this->normalizeNpcDataForPersistence($data);
        $data = $this->normalizeProfileAssignment($data);

        $fields = [
            "npc_name",
            "npc_favorite",
            "lock_profile",
            "prompt_head",
            "npc_static_bio",
            "worldknowledge_tags",
            "emote_moods",
            "personality",
            "occupation",
            "appearance",
            "skills",
            "speechstyle",
            "goals",
            "voiceid",
            "metadata",
            "extended_data",
            "gender",
            "race",
            "refid",
            "profile_id",
            "dynamic_profile",
            "md5",
            "gamets_last_updated",
            "base",
            "core",
            "tags",
        ];

        foreach ($data as $k => $v) {
            // Preserve explicit 0/false values; only treat empty-string/null as unset.
            if ($v === '' || $v === null) {
                $data[$k] = null;
            }
        }
        $data["md5"] = md5($data["npc_name"]);
        $filtered    = array_intersect_key($data, array_flip($fields));
        $this->lastError = '';
        $created = $this->rows->insert($this->table, $filtered);
        if ($created === false) {
            $this->lastError = trim((string)$this->rows->lastError());
        }
        return $created;
    }

    // Read NPC by ID
    public function getById($id)
    {
        $id    = (int) $id;
        return $this->rows->byId($this->table, $id);
    }

    // Resolve a captured actor label in native requests, or an unbound legacy name.
    public function getByName($npcName)
    {
        // The Narrator is now managed via core_narrator table, not core_npc_master
        if ($npcName === "The Narrator" && !(synth_npc_native_request()
            && synth_protocol_owns_rechat(\Synth\Bootstrap::requestEvent()['json']))) {
            return null;
        }

        if (synth_npc_native_request()) {
            $actorId=synth_npc_request_actor_id($this->db,(string)$npcName);
            return $actorId===null ? null : $this->rows->byActorIdentity($this->table, $actorId);
        }
        return $this->rows->unboundByName($this->table, $npcName);
    }

    /**
     * Batch-resolve multiple NPC names in 1-2 queries instead of N sequential getByName() calls,
     * preserving native-request uniqueness/ownership rules and legacy unbound scoping.
     *
     * @param list<string> $npcNames
     * @return array<string, array<string, mixed>> Keyed by input name
     */
    public function getByNames(array $npcNames): array
    {
        $uniqueNames = [];
        $native = synth_npc_native_request();
        $rechatNarrator = $native && synth_protocol_owns_rechat(\Synth\Bootstrap::requestEvent()['json']);
        foreach ($npcNames as $name) {
            $name = (string) $name;
            if ($name === '' || ($name === 'The Narrator' && !$rechatNarrator)) {
                continue;
            }
            $uniqueNames[$name] = true;
        }
        if ($uniqueNames === []) {
            return [];
        }
        $namesList = array_keys($uniqueNames);
        if (!$native) {
            return $this->rows->unboundByNames($this->table, $namesList);
        }

        synth_protocol_assert_request_active();
        if (\Synth\Bootstrap::has('SYNTH_NATIVE_PROFILE_BINDINGS')) {
            $bindings = \Synth\Bootstrap::config('SYNTH_NATIVE_PROFILE_BINDINGS');
            $actorIdsByName = [];
            foreach ($namesList as $name) {
                $binding = $bindings[$name] ?? null;
                if (is_array($binding) && intval($binding['actor_identity_id'] ?? 0) > 0) {
                    $actorIdsByName[$name] = intval($binding['actor_identity_id']);
                }
            }
            if ($actorIdsByName === []) {
                return [];
            }
            $rowsById = $this->rows->byActorIdentities($this->table, array_values($actorIdsByName));
            $result = [];
            foreach ($actorIdsByName as $name => $actorId) {
                if (isset($rowsById[$actorId])) {
                    $result[$name] = $rowsById[$actorId];
                }
            }
            return $result;
        }

        $event = \Synth\Bootstrap::requestEvent()['json'];
        $context = synth_protocol_current_context($this->db, $event);
        if (!$context) {
            return [];
        }
        $target = synth_protocol_response_actor_identity($this->db, $event, $context);
        if ($target === null) {
            return [];
        }
        $participants = array_merge([$context['target'] ?? null], $context['payload']['audience'] ?? []);
        $identitiesByName = [];
        $identitiesToResolve = [];
        foreach ($namesList as $name) {
            $trimmed = trim($name);
            $matches = [];
            if (is_array($target) && strcasecmp(trim((string) ($target['display_name'] ?? '')), $trimmed) === 0) {
                $matches = [$target];
            } else {
                foreach ($participants as $identity) {
                    if (!is_array($identity)) continue;
                    if (strcasecmp(trim((string) ($identity['display_name'] ?? '')), $trimmed) !== 0) continue;
                    $key = strtoupper((string) ($identity['form_id'] ?? '')) . '|'
                        . strtolower((string) ($identity['origin_plugin'] ?? '')) . '|'
                        . (string) ($identity['playthrough_id'] ?? '');
                    $matches[$key] = $identity;
                }
            }
            if (count($matches) === 1) {
                $idRow = reset($matches);
                $key = strtoupper((string) ($idRow['form_id'] ?? '')) . '|'
                    . strtolower((string) ($idRow['origin_plugin'] ?? '')) . '|'
                    . (string) ($idRow['playthrough_id'] ?? '');
                $identitiesByName[$name] = $key;
                $identitiesToResolve[$key] = [
                    'form_id' => (string) ($idRow['form_id'] ?? ''),
                    'origin_plugin' => (string) ($idRow['origin_plugin'] ?? ''),
                    'playthrough_id' => (string) ($idRow['playthrough_id'] ?? ''),
                ];
            }
        }
        if ($identitiesToResolve === []) {
            return [];
        }
        $actorIdsByKey = \Synth\Core\DbManager\Dao\ActorIdentityDao::current($this->db)->findIdsInSessionBatch(
            strval($event['session_id']),
            strval($event['runtime_variant']),
            array_values($identitiesToResolve)
        );
        if ($actorIdsByKey === []) {
            return [];
        }
        $rowsById = $this->rows->byActorIdentities($this->table, array_values($actorIdsByKey));
        $result = [];
        foreach ($identitiesByName as $name => $key) {
            $actorId = $actorIdsByKey[$key] ?? null;
            if ($actorId !== null && isset($rowsById[$actorId])) {
                $result[$name] = $rowsById[$actorId];
            }
        }
        return $result;
    }

    // Read NPC by md5
    public function getByMD5($md5Hash)
    {
        // The Narrator is now managed via core_narrator table, not core_npc_master
        // Check if this MD5 corresponds to The Narrator
        if ($md5Hash === md5('The Narrator')) {
            return null;
        }

        $escaped = $this->escape($md5Hash);
        $actorId=null;
        $allScopes=false;
        if (synth_npc_native_request()) {
            $actorId=synth_npc_request_actor_id($this->db,'');
            if ($actorId===null) return null;
        } elseif (!\Synth\Bootstrap::has('SYNTH_REQUEST_EVENT')) {
            // Explicit management tokens continue to address their existing rows.
            $allScopes=true;
        }
        $rows=$this->rows->byMd5($this->table, $escaped, $actorId, $allScopes);
        return count($rows)===1 ? $rows[0] : null;
    }

    // Reference-only legacy lookups never select native actors from another playthrough.
    public function getByRefId($npcName)
    {
        $escaped = $this->escape($npcName);
        $actorId=null;
        if (synth_npc_native_request()) {
            $actorId=synth_npc_request_actor_id($this->db,'');
            if ($actorId===null) return null;
        }
        return $this->rows->byRefId($this->table, $escaped, $actorId);
    }

    // Read all NPCs (optional WHERE)
    public function getAll($where = "TRUE")
    {
        return $this->rows->all($this->table, $where);
    }

    // ID-based profile edits share the native request lock and re-read ownership; caller snapshots are not authority.
    // Outside a native request an idle session gets its own transaction, so the profile history row lands with the edit.
    private function withProfileRowWrite(int $id, callable $write, bool $lockRow = false) {
        $native=synth_npc_native_request();
        $owned=!$native && $this->db->isTransactionIdle();
        $operation=function() use($id,$write,$native,$owned,$lockRow) {
            $row=$this->rows->rowForWrite($this->table, $id, $native || $owned || $lockRow);
            if (!$row) {
                $this->lastError='NPC profile no longer exists.';
                return false;
            }
            if ($native) {
                $owner=synth_npc_request_actor_id($this->db,'');
                if ($owner===null || intval($row['actor_identity_id'] ?? 0)!==$owner) {
                    throw new \RuntimeException('Native NPC write owner mismatch.');
                }
            } elseif (!empty($row['actor_identity_id'])
                && isset(\Synth\Bootstrap::requestEvent()['json']['protocol_version'])) {
                throw new \RuntimeException('Legacy NPC writer cannot modify a native profile.');
            }
            return $write($row);
        };
        if ($native) return $this->rows->withNativeRequestLock($operation,2000);
        if (!$owned) return $operation();
        // A refused write (false) rolls the transaction back and still answers false, as it did without one.
        $refused=false;
        try {
            return $this->db->withManagementTransaction(function() use($operation,&$refused) {
                $result=$operation();
                if ($result===false) {
                    $refused=true;
                    throw new \RuntimeException('NPC profile write refused.');
                }
                return $result;
            });
        } catch (\RuntimeException $error) {
            if ($refused) return false;
            throw $error;
        }
    }

    // The optional historical snapshot argument remains callable but never selects fields or ownership.
    public function update($id, $data, $existingNpcData = null)
    {
        $id=(int)$id;
        // A concurrent assignment must be visible before deciding whether to skip normalization.
        return $this->withProfileRowWrite($id, fn ($existing) =>
            $this->persistProfileUpdate($id, $data, $existing), !array_key_exists('profile_id', $data));
    }

    // Rules ladder Apply and Undo: sets one NPC's profile through the normal save path, only while the NPC is unlocked
    // and still has $expectedProfileId. Answers the outcome (changed, locked, stale or missing) and the stored profile.
    public function assignProfileIfUnchanged(int $id, ?int $expectedProfileId, ?int $profileId): array
    {
        $outcome = 'missing';
        $stored = null;
        $this->withProfileRowWrite($id, function ($existing) use ($id, $expectedProfileId, $profileId, &$outcome, &$stored) {
            if (!empty($existing['lock_profile'])) {
                $outcome = 'locked';
                return false;
            }
            if (($existing['profile_id'] === null ? null : (int) $existing['profile_id']) !== $expectedProfileId) {
                $outcome = 'stale';
                return false;
            }
            if ($this->persistProfileUpdate($id, ['profile_id' => $profileId], $existing) === false) {
                $outcome = 'failed';
                return false;
            }
            $row = $this->rows->byId($this->table, $id);
            $stored = is_array($row) && $row['profile_id'] !== null ? (int) $row['profile_id'] : null;
            $outcome = 'changed';
            return true;
        }, true);

        return ['outcome' => $outcome, 'profile_id' => $stored];
    }

    // Normalization uses the row read inside the write boundary, for both explicit and generic updates.
    private function persistProfileUpdate(int $id, $data, array $existing, bool $overwrite = false) {
        $data = $this->normalizeNpcDataForPersistence($data, $existing ?: null);
        if ($this->turnMetadataOnly) {
            // Autofill passes a full snapshot. Only the randomizer owns metadata.
            $field = array_key_exists('extended_data', $data) ? 'extended_data' : 'metadata';
            $data = array_intersect_key($data, [$field => true]);
        } elseif ($overwrite || empty($existing['lock_profile']) || array_key_exists('profile_id', $data)) {
            // A partial edit must leave a locked assignment out of SQL, including a locked NULL.
            if (!empty($existing['actor_identity_id']) && !array_key_exists('profile_id', $data)) {
                $data['profile_id'] = $existing['profile_id'] ?? null;
            }
            $data = $this->normalizeProfileAssignment($data);
        }

        // A display-name edit must never replace an existing canonical row's stable profile token.
        if (!$this->turnMetadataOnly && !empty($existing['actor_identity_id'])) {
            $data['md5']=$existing['md5'];
        }

        $fields = [
            "npc_name",
            "npc_favorite",
            "lock_profile",
            "prompt_head",
            "npc_static_bio",
            "worldknowledge_tags",
            "emote_moods",
            "personality",
            "occupation",
            "appearance",
            "skills",
            "speechstyle",
            "goals",
            "voiceid",
            "metadata",
            "extended_data",
            "gender",
            "race",
            "refid",
            "profile_id",
            "dynamic_profile",
            "md5",
            "gamets_last_updated",
            "base",
            "core",
            "tags",
        ];

        // Prevent renaming The Narrator
        if ($existing && isset($existing['npc_name']) && $existing['npc_name'] === 'The Narrator') {
            if (isset($data['npc_name']) && $data['npc_name'] !== $existing['npc_name']) {
                unset($data['npc_name']);
            }
        }

        foreach ($data as $k => $v) {
            // Preserve explicit 0/false values; only treat empty-string/null as unset.
            if ($v === '' || $v === null) {
                $data[$k] = null;
            }
        }

        $id       = intval($id);
        $filtered = array_intersect_key($data, array_flip($fields));
        $this->lastError = '';
        $updated = (new \Synth\Core\DbManager\Dao\NpcMasterRowsDao(\Synth\Bootstrap::db()))->updateById($this->table, $filtered, $id);
        if ($updated === false) {
            $this->lastError = trim((string)$this->rows->lastError());
            return $updated;
        }
        // Profile history: the row as stored now against the locked row read before the write.
        if (array_intersect_key($filtered, array_flip(\Synth\Core\Entities\System\NpcProfileRevision::FIELDS))) {
            $stored = $this->rows->byId($this->table, $id);
            if (is_array($stored)) {
                \Synth\Core\DbManager\Dao\NpcProfileRevisionDao::current($this->db)
                    ->recordChange($id, synth_npc_native_request() ? 'game' : 'server', $existing, $stored);
            }
        }
        return $updated;

    }

    // Update NPC using an array (id key required)
    public function updateByArray($data)
    {
        if (! isset($data['id'])) {
            return false;
        }

        $id = (int) $data['id'];
        unset($data['id']); // Remove 'id' from the data array to avoid updating it

        return $this->withProfileRowWrite($id,function($existing)use($id,$data) {
            $data=$this->preserveResolvedVoiceOnGenericUpdate($data,$existing);
            return $this->persistProfileUpdate($id,$data,$existing);
        }, !array_key_exists('profile_id', $data));
    }

    // Prevent stale runtime row snapshots from erasing a voice resolved by a newer game-data event.
    private function preserveResolvedVoiceOnGenericUpdate($data, $existing)
    {
        if (!is_array($data)) {
            return $data;
        }

        $incomingVoiceId = trim((string)($data['voiceid'] ?? ''));
        if ($incomingVoiceId !== '' || !array_key_exists('voiceid', $data)) {
            return $data;
        }

        unset($data['voiceid']);
        $existingVoiceId = is_array($existing) ? trim((string)($existing['voiceid'] ?? '')) : '';
        if ($existingVoiceId === '' || !array_key_exists('extended_data', $data)) {
            return $data;
        }

        $incomingExtended = $this->getExtendedData($data);
        $existingExtended = $this->getExtendedData($existing);
        foreach (array_keys($incomingExtended) as $key) {
            if (str_starts_with((string)$key, 'voice_')) {
                unset($incomingExtended[$key]);
            }
        }
        foreach ($existingExtended as $key => $value) {
            if (str_starts_with((string)$key, 'voice_')) {
                $incomingExtended[$key] = $value;
            }
        }
        $data['extended_data'] = $this->encodeJsonObjectForPersistence($incomingExtended, 'extended_data');

        return $data;
    }

    // Legacy summaries may only follow the original unbound NPC through generation.
    public function saveLegacyMiddleTermSummary(array $npc, string $gamets, string $summary): bool {
        $id = (int) $npc['id'];
        return $this->withProfileRowWrite($id, function ($row) use ($id, $npc, $gamets, $summary) {
            // Recheck identity after waiting for any editor or registration transaction.
            if ($row['actor_identity_id'] !== null || $npc['actor_identity_id'] !== null
                || $row['md5'] !== $npc['md5'] || $row['npc_name'] !== $npc['npc_name']) {
                return false;
            }

            return $this->rows->saveLegacyMiddleTermSummary($this->table, $id, $gamets, $summary);
        }, true);
    }

    /** A delayed queue or failure must not supersede a newer attempt, cancellation or completed generation. */
    private static function sameAutofillAttempt(array $snapshot, array $row): bool {
        if ($snapshot['npc_name'] !== $row['npc_name'] || $snapshot['actor_identity_id'] !== $row['actor_identity_id']) {
            return false;
        }
        $before = json_decode($snapshot['extended_data'] ?? '{}');
        $current = json_decode($row['extended_data'] ?? '{}');
        if (!is_object($before) || !is_object($current)) {
            return false;
        }
        foreach (['auto_profile_pending', 'auto_profile_generated', 'auto_profile_generated_by',
            'auto_profile_generated_at_gamets', 'auto_profile_last_attempt_ts', 'auto_profile_last_error',
            'auto_profile_job_id'] as $key) {
            if (($before->$key ?? null) !== ($current->$key ?? null)) {
                return false;
            }
        }

        return true;
    }

    // Recheck the biography under the same row lock as the attempt, including in a caller transaction.
    public function clearPendingAutofill(array $snapshot, callable $hasMeaningfulData): bool {
        $id = (int) $snapshot['id'];
        return $this->withProfileRowWrite($id, function ($row) use ($snapshot, $id, $hasMeaningfulData) {
            return self::sameAutofillAttempt($snapshot, $row)
                && empty($row['lock_profile'])
                && !empty($this->getExtendedData($row)['auto_profile_pending'])
                && $hasMeaningfulData($row)
                && $this->rows->clearPendingAutofill($this->table, $id);
        }, true);
    }

    // Hold the row until dispatch and its marker commit together. A failed dispatch leaves no cooldown.
    public function queueAutofill(array $snapshot, callable $dispatch): bool {
        $id = (int) $snapshot['id'];
        return $this->withProfileRowWrite($id, function ($row) use ($snapshot, $id, $dispatch) {
            if (!self::sameAutofillAttempt($snapshot, $row)) {
                return false;
            }
            $jobId = bin2hex(random_bytes(16));
            return $dispatch($jobId)
                && $this->rows->stampAutofillAttempt($this->table, $id, 'queued_async', time(), $jobId);
        }, true);
    }

    // Wait for the dispatch transaction before taking the worker snapshot. Keep legacy name lookup scope.
    public function queuedAutofillProfile(string $name, int $id, string $jobId): ?array {
        if ($id <= 0 || $jobId === '') {
            return null;
        }
        return $this->withProfileRowWrite($id, function ($row) use ($name, $jobId) {
            $data = $this->getExtendedData($row);
            return $row['npc_name'] === $name && $row['actor_identity_id'] === null
                && !empty($data['auto_profile_pending'])
                && ($data['auto_profile_last_error'] ?? null) === 'queued_async'
                && ($data['auto_profile_job_id'] ?? null) === $jobId
                ? $row : null;
        }, true) ?: null;
    }

    // Keep native ownership checks and lock even inside a caller transaction.
    public function stampAutofillAttempt(array $snapshot, string $error): bool {
        $id = (int) $snapshot['id'];
        return $this->withProfileRowWrite($id, function ($row) use ($snapshot, $id, $error) {
            return self::sameAutofillAttempt($snapshot, $row)
                && $this->rows->stampAutofillAttempt($this->table, $id, $error, time());
        }, true);
    }

    // Record a missing-voice refresh without rewriting the NPC row captured by the request.
    public function updateVoiceRefreshRequest(int $id, int $requestedAt, ?int $attempts = null, ?int $expectedActorId = null): bool {
        $id = max(0, $id);
        if ($id === 0) {
            return false;
        }

        $requestedAt = max(0, $requestedAt);
        // Serialize competing turns even when the caller already owns the transaction.
        $result = $this->withProfileRowWrite($id, function ($row) use ($id, $requestedAt, $attempts, $expectedActorId) {
            if ($expectedActorId !== null && (int) ($row['actor_identity_id'] ?? 0) !== $expectedActorId) {
                return false;
            }
            $extended = $this->getExtendedData($row);
            $last = (int) ($extended['voice_refresh_requested_at'] ?? 0);
            if (trim((string) $row['voiceid']) !== '' || ($last > 0 && $requestedAt - $last < 300)) {
                return false;
            }

            $next = $attempts ?? ((int) ($extended['voice_refresh_attempts'] ?? 0) + 1);
            return $this->rows->markVoiceRefreshRequested($this->table, $id, $requestedAt, max(1, $next));
        }, true);

        if ($result === false) {
            $this->lastError = trim((string)$this->rows->lastError());
            return false;
        }
        return true;
    }

    // Persist plugin-resolved voice data without rewriting unrelated NPC fields from a stale row.
    public function updateResolvedVoiceMetadata(int $id, string $voiceId, array $voiceMetadata, string $replaceableVoiceId = ''): bool
    {
        $id = max(0, $id);
        $voiceId = trim($voiceId);
        if ($id === 0 || $voiceId === '') {
            return false;
        }

        try {
            $voiceMetadataJson = json_encode($voiceMetadata, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (\JsonException $error) {
            $this->lastError = $error->getMessage();
            return false;
        }

        $update = $this->rows->resolvedVoiceUpdate($this->table, $id, $voiceId, $voiceMetadataJson, $replaceableVoiceId);

        $result = $this->withProfileRowWrite($id,fn()=> $this->rows->execQuery($update));

        if ($result === false) {
            $this->lastError = trim((string)$this->rows->lastError());
            return false;
        }
        return true;
    }

    // Delete NPC by ID
    public function delete($id)
    {
        $id    = (int) $id;
        return $this->withProfileRowWrite($id,function($row)use($id) {
            // Disallow deleting The Narrator profile (by id or name).
            if (intval($row['id'])===1 || ($row['npc_name'] ?? '')==='The Narrator') return false;
            return $this->rows->deleteById($this->table,$id);
        });
    }

    // Truncate table (dangerous!)
    public function truncate($restart = false, $cascade = false)
    {
        if (isset(\Synth\Bootstrap::requestEvent()['json']['protocol_version'])) {
            throw new \RuntimeException('Game requests cannot truncate NPC profiles.');
        }
        return $this->rows->truncate($this->table, $restart, $cascade);
    }

    // Upsert using ON CONFLICT
    public function upsert($data, $conflictTarget)
    {
        if (isset(\Synth\Bootstrap::requestEvent()['json']['protocol_version'])) {
            throw new \RuntimeException('Game requests require owned NPC profile upserts.');
        }
        return $this->rows->upsertOnConflict($this->table, $data, $conflictTarget);
    }

    // Escape strings for raw queries
    public function escape($str)
    {
        return $this->rows->escape($str);
    }

    // Convert NPC name to codename
    public function npcNameToCodename($npcName)
    {
        $codename = mb_convert_encoding($npcName, 'UTF-8', mb_detect_encoding($npcName));
        // Use multibyte lowercase so accented capitals convert correctly.
        $codename = mb_strtolower(trim($codename), 'UTF-8');
        $codename = strtr($codename, [" " => "_", "'" => "+"]);
        // Allow unicode letters/digits plus underscore, plus and hyphen
        $codename = preg_replace('/[^\p{L}\p{N}_+-]/u', '', $codename);
        return $codename;
    }

    public function normalizeNpcDataForPersistence($data, ?array $existingNpcData = null)
    {
        if (!is_array($data)) {
            return $data;
        }

        $hasIndividualMemoryUpdate = array_key_exists('individual_memory_enabled', $data);
        if ($hasIndividualMemoryUpdate || array_key_exists('extended_data', $data)) {
            $extendedDataSource = array_key_exists('extended_data', $data)
                ? $data['extended_data']
                : ($existingNpcData['extended_data'] ?? null);
            $extendedData = $this->decodeJsonObjectForPersistence($extendedDataSource, 'extended_data');

            if ($hasIndividualMemoryUpdate) {
                if (!empty($data['individual_memory_enabled'])) {
                    $extendedData['individual_memory_enabled'] = 1;
                } else {
                    unset($extendedData['individual_memory_enabled']);
                }
            } elseif (is_array($existingNpcData)) {
                // This NPC-only setting belongs to the profile UI, not stale telemetry or background row snapshots.
                $storedExtendedData = $this->getExtendedData($existingNpcData);
                if (array_key_exists('individual_memory_enabled', $storedExtendedData)) {
                    $extendedData['individual_memory_enabled'] = $storedExtendedData['individual_memory_enabled'];
                } else {
                    unset($extendedData['individual_memory_enabled']);
                }
            }

            $data['extended_data'] = $this->encodeJsonObjectForPersistence($extendedData, 'extended_data');
        }
        unset($data['individual_memory_enabled']);

        $aliasMap = [
            'npc_misc' => 'worldknowledge_tags',
            'npc_background' => 'npc_static_bio',
            'npc_personality' => 'personality',
            'npc_appearance' => 'appearance',
            'npc_occupation' => 'occupation',
            'npc_skills' => 'skills',
            'npc_speechstyle' => 'speechstyle',
            'npc_goals' => 'goals',
        ];

        foreach ($aliasMap as $inputKey => $canonicalKey) {
            if (
                array_key_exists($inputKey, $data)
                && (
                    !array_key_exists($canonicalKey, $data)
                    || $data[$canonicalKey] === null
                    || $data[$canonicalKey] === ''
                )
            ) {
                $data[$canonicalKey] = $data[$inputKey];
            }
            unset($data[$inputKey]);
        }

        unset($data['relationships'], $data['npc_relationships']);

        if (array_key_exists('extended_data', $data) && $data['extended_data'] !== null && $data['extended_data'] !== '') {
            $data['extended_data'] = $this->encodeJsonObjectForPersistence($data['extended_data'], 'extended_data');
        }

        if (array_key_exists('sentiments', $data)) {
            $rawSentiments = $data['sentiments'];
            $data['sentiments'] = ($rawSentiments === null || (is_string($rawSentiments) && trim($rawSentiments) === ''))
                ? null
                : \Synth\Managers\SentimentManager\SentimentSeed::encode($rawSentiments);
        }

        if (array_key_exists('metadata', $data) && $data['metadata'] !== null && $data['metadata'] !== '') {
            $data['metadata'] = $this->encodeJsonObjectForPersistence($data['metadata'], 'metadata');
        }

        return $data;
    }

    private function normalizeProfileAssignment(array $data): array
    {
        if (!array_key_exists('profile_id', $data) || $data['profile_id'] === '' || $data['profile_id'] === null) {
            $defaultProfileId = $this->getDefaultNpcProfileId();
            if ($defaultProfileId !== null) {
                $data['profile_id'] = $defaultProfileId;
            }
            return $data;
        }

        $profileId = intval($data['profile_id']);
        if ($profileId <= 0 || !$this->profileIdExists($profileId)) {
            $defaultProfileId = $this->getDefaultNpcProfileId();
            $data['profile_id'] = $defaultProfileId;
            return $data;
        }

        $data['profile_id'] = $profileId;
        return $data;
    }

    private function getDefaultNpcProfileId(): ?int
    {
        $row = $this->rows->defaultNpcProfileRow();
        if (!is_array($row) || empty($row['id'])) {
            $row = $this->rows->firstProfileRow();
        }

        return (is_array($row) && !empty($row['id'])) ? intval($row['id']) : null;
    }

    private function profileIdExists(int $profileId): bool
    {
        $row = $this->rows->profileRow($profileId);
        return is_array($row) && count($row) > 0;
    }

    public function decodeJsonObjectForPersistence($value, string $fieldName = 'JSON field'): array
    {
        if (is_array($value)) {
            if ($value !== [] && array_is_list($value)) {
                throw new \InvalidArgumentException("{$fieldName} must be a JSON object, not a list.");
            }
            return $value;
        }

        if ($value === null || $value === '') {
            return [];
        }

        if (!is_string($value)) {
            throw new \InvalidArgumentException("{$fieldName} must be a JSON object.");
        }

        $trimmed = trim($value);
        if ($trimmed === '') {
            return [];
        }

        if ($trimmed[0] !== '{' && $trimmed !== '[]') {
            throw new \InvalidArgumentException("{$fieldName} must be a JSON object.");
        }

        try {
            $decoded = json_decode($trimmed, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \InvalidArgumentException("{$fieldName} is invalid JSON: " . $e->getMessage(), 0, $e);
        }

        if (!is_array($decoded)) {
            throw new \InvalidArgumentException("{$fieldName} must be a JSON object.");
        }

        return $decoded;
    }

    public function encodeJsonObjectForPersistence($value, string $fieldName = 'JSON field'): string
    {
        $decoded = $this->decodeJsonObjectForPersistence($value, $fieldName);
        $jsonValue = $decoded === [] ? new \stdClass() : $decoded;

        try {
            return json_encode(
                $jsonValue,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            );
        } catch (\JsonException $e) {
            throw new \InvalidArgumentException("{$fieldName} contains invalid UTF-8: " . $e->getMessage(), 0, $e);
        }
    }

    public function createProfile($npcname, $FORCE_PARMS = [], $overwrite = false, $baseprofile = '')
    {
        if ($npcname === "The Narrator") {
            return; // refuse narrator
        }

        $codename        = $this->npcNameToCodename($npcname);
        $baseprofileName = $this->npcNameToCodename($baseprofile);

        // Check if NPC already exists in DB
        $existing = $this->getByName($npcname);

        if ($existing && ! $overwrite) {
            // Profile exists, and no overwrite requested
            // BUT still update race/gender/refid if they're empty and FORCE_PARMS has them
            $needsUpdate = false;
            $updateFields = [];

            if (empty($existing['race']) && !empty($FORCE_PARMS['race'])) {
                $updateFields['race'] = $FORCE_PARMS['race'];
                $needsUpdate = true;
            }
            if (empty($existing['gender']) && !empty($FORCE_PARMS['gender'])) {
                $updateFields['gender'] = $FORCE_PARMS['gender'];
                $needsUpdate = true;
            }
            if (empty($existing['refid']) && !empty($FORCE_PARMS['refid'])) {
                $updateFields['refid'] = $FORCE_PARMS['refid'];
                $needsUpdate = true;
            }
            if (empty($existing['voiceid']) && !empty($FORCE_PARMS['voiceid'])) {
                $updateFields['voiceid'] = $FORCE_PARMS['voiceid'];
                $needsUpdate = true;
            }
            if (empty($existing['voiceid']) && !empty($FORCE_PARMS['voice'])) {
                $updateFields['voiceid'] = $FORCE_PARMS['voice'];
                $needsUpdate = true;
            }

            if ($needsUpdate) {
                $this->update($existing['id'], $updateFields);
                \Logger::info("NPC '{$npcname}' updated with game data (race/gender/refid/voiceid).");
            }
            return;
        }

        // Fetch NPC templates
        $templateRow = $this->fetchTemplateRow($codename);

        // Override with FORCE_PARMS
        foreach ($FORCE_PARMS as $key => $value) {
            $templateRow[$key] = $value;
        }

        // Compose knowledge string (WORLDKNOWLEDGE)
        $templateRow['worldknowledge_tags'] = $this->composeKnowledgeString($templateRow['worldknowledge_tags'] ?? '', $codename);

        // Fetch voice IDs
        $voiceData = $this->fetchVoiceData($codename);

        // Compose the row data to insert/update. Runtime game data wins over template voice fallback.
        $rowData = array_merge($templateRow, $voiceData, $FORCE_PARMS, [
            'npc_name'     => $npcname,
            'npc_codename' => $codename,
        ]);
        require_once dirname(__DIR__, 3).'/managers/CharacterManager/Native/synth_biography.php';
        $rowData['npc_static_bio']=synth_biography_background(strval($rowData['npc_static_bio'] ?? ''),strval($rowData['skills'] ?? ''));
        $rowData['skills']='';

        if (empty($rowData['voiceid']) && !empty($FORCE_PARMS['voice'])) {
            $rowData['voiceid'] = $FORCE_PARMS['voice'];
        }

        // Insert or update into DB
        if ($existing) {
            $id = (int) $existing['id'];
            $this->withProfileRowWrite($id, fn ($current) =>
                $this->persistProfileUpdate($id, $rowData, $current, true));
        } else {
            $this->create($rowData);
        }

        // Log success
        \Logger::info("NPC profile created/updated for '{$npcname}' in DB.");
    }

    private function fetchTemplateRow($codename)
    {
        $templateRow = $this->rows->templateRow($codename);

        return $templateRow ?: [
            'core' => 'Roleplay as ' . $codename,
            'worldknowledge_tags' => '',
            'npc_static_bio' => '',
            'personality' => '',
            'appearance' => '',
            'sentiments' => null,
            'occupation' => '',
            'skills' => '',
            'speechstyle' => '',
            'goals' => '',
        ];
    }

    private function composeKnowledgeString($misc, $codename)
    {
        $normalizeTag = static function ($tag): string {
            $normalized = strtolower(preg_replace('/[^a-z0-9]+/i', '_', trim((string)$tag)) ?? '');
            return trim($normalized, '_');
        };
        $normalizedCodename = $normalizeTag($codename);
        $miscParts = array_unique(array_filter(
            array_map($normalizeTag, preg_split('/\s*[,|;]\s*/', (string)$misc) ?: []),
            static fn($tag): bool => $tag !== ''
                && $tag !== $normalizedCodename
                && !in_array($tag, ['blocked', 'common'], true)
        ));
        return implode(', ', $miscParts);
    }

    private function fetchVoiceData($codename)
    {
        $voiceRow        = $this->rows->templateVoiceRow($codename);

        return array_merge($voiceRow ?: [], ['voicetype' => '']);
    }

    public function setOldGlobalsFromCurrentNpcData($currentNpcData, bool $resolveVoice = true)
    {
        require_once dirname(__DIR__, 3).'/workers/Profiles/Native/synth_profile_state.php';
        $currentNpcData=synth_profile_effective_data($this->db,$currentNpcData);
        if (isset($currentNpcData['npc_name'])) {
            \Synth\Bootstrap::set('SYNTH_NAME', $currentNpcData['npc_name']);
        }

        if (isset($currentNpcData['lock_profile'])) {
            \Synth\Bootstrap::set('LOCK_PROFILE', $currentNpcData['lock_profile'] ? true : false);
        }

        if (isset($currentNpcData['dynamic_profile'])) {
            \Synth\Bootstrap::set('DYNAMIC_PROFILE', $currentNpcData['dynamic_profile'] ? true : false);
        }

        if (isset($currentNpcData['prompt_head']) && trim((string)$currentNpcData['prompt_head']) !== '') {
            \Synth\Bootstrap::set('PROMPT_HEAD', $currentNpcData['prompt_head']);
        }

        if (isset($currentNpcData['npc_static_bio'])) {
            \Synth\Bootstrap::set('SYNTH_BACKGROUND', $currentNpcData['npc_static_bio']);
        }

        // Always replace the previous actor's knowledge context, including when
        // the new profile has no explicit tags, so knowall cannot leak between turns.
        \Synth\Bootstrap::set('WORLDKNOWLEDGE', (string)($currentNpcData['worldknowledge_tags'] ?? ''));

        if (isset($currentNpcData['personality'])) {
            \Synth\Bootstrap::set('SYNTH_PERSONALITY', $currentNpcData['personality']);
        }

        \Synth\Bootstrap::forget('SYNTH_RELATIONSHIPS');

        if (isset($currentNpcData['occupation'])) {
            \Synth\Bootstrap::set('SYNTH_OCCUPATION', $currentNpcData['occupation']);
        }

        if (isset($currentNpcData['appearance'])) {
            \Synth\Bootstrap::set('SYNTH_APPEARANCE', $currentNpcData['appearance']);
        }

        if (isset($currentNpcData['skills'])) {
            \Synth\Bootstrap::set('SYNTH_SKILLS', $currentNpcData['skills']);
        }

        if (isset($currentNpcData['speechstyle'])) {
            \Synth\Bootstrap::set('SYNTH_SPEECHSTYLE', $currentNpcData['speechstyle']);
        }

        if (isset($currentNpcData['emote_moods']) && ! empty(trim($currentNpcData['emote_moods']))) {
            \Synth\Bootstrap::set('EMOTEMOODS', $currentNpcData['emote_moods']);
        }

        if (isset($currentNpcData['goals'])) {
            \Synth\Bootstrap::set('SYNTH_GOALS', $currentNpcData['goals']);
        }

        if (isset($currentNpcData['core'])) {
            \Synth\Bootstrap::set('SYNTH_PERS', ("Roleplay as " . \Synth\Bootstrap::config('SYNTH_NAME') . ".\n{$currentNpcData['core']}"));
        } else {
            \Synth\Bootstrap::set('SYNTH_PERS', ("Roleplay as " . \Synth\Bootstrap::config('SYNTH_NAME')));
        }

        if ($resolveVoice) {
            if (class_exists('Logger')) {
                \Logger::phaseStart('npc_profile_voice_resolution', [
                    'npc' => $currentNpcData['npc_name'] ?? '',
                    'voiceid' => $currentNpcData['voiceid'] ?? '',
                ]);
            }
            $voiceResolution = $this->resolveNpcTtsVoice($currentNpcData);
            if (class_exists('Logger')) {
                \Logger::phaseEnd('npc_profile_voice_resolution', [
                    'npc' => $currentNpcData['npc_name'] ?? '',
                    'resolved_voice' => $voiceResolution['resolved_voice'] ?? '',
                    'sample' => !empty($voiceResolution['resolved_voice_sample'] ?? '') ? 'yes' : 'no',
                ], 'info');
            }
            $resolvedVoice = $voiceResolution['resolved_voice'];
            $originalVoice = $voiceResolution['original_voice'];
            $fallbackVoice = $voiceResolution['fallback_voice'];
            $resolvedVoiceReference = $voiceResolution['resolved_voice_reference'] ?? $resolvedVoice;
            $resolvedVoiceSample = $voiceResolution['resolved_voice_sample'] ?? '';

            if ($resolvedVoiceReference !== '') {
                \Synth\Bootstrap::set('PATCH_OVERRIDE_VOICE', $resolvedVoiceReference);
                $this->applyNpcVoiceToTtsGlobals($resolvedVoiceReference, $resolvedVoice);
            } else {
                \Synth\Bootstrap::forget('PATCH_OVERRIDE_VOICE');
            }

            if ($originalVoice !== '') {
                \Synth\Bootstrap::set('TTS_NPC_ORIGINAL_VOICE', $originalVoice);
            } else {
                \Synth\Bootstrap::forget('TTS_NPC_ORIGINAL_VOICE');
            }

            if ($fallbackVoice !== '') {
                \Synth\Bootstrap::set('TTS_NPC_FALLBACK_VOICE', $fallbackVoice);
            } else {
                \Synth\Bootstrap::forget('TTS_NPC_FALLBACK_VOICE');
            }

            if ($resolvedVoice !== '') {
                \Synth\Bootstrap::set('TTS_NPC_RESOLVED_VOICE', $resolvedVoice);
            } else {
                \Synth\Bootstrap::forget('TTS_NPC_RESOLVED_VOICE');
            }

            if ($resolvedVoiceSample !== '') {
                \Synth\Bootstrap::set('TTS_NPC_RESOLVED_VOICE_SAMPLE', $resolvedVoiceSample);
            } else {
                \Synth\Bootstrap::forget('TTS_NPC_RESOLVED_VOICE_SAMPLE');
            }
        }

        // Decode metadata and extended_data if available
        $metadata = json_decode($currentNpcData['metadata'] ?? '{}', true);
        $narratorManagedKeys = [
            'REMOVE_ASTERISKS_FROM_PLAYER_INPUT',
            'REMOVE_ASTERISKS_FROM_NPC_OUTPUT',
            'INLINE_NARRATION_MODE',
            'REMOVE_PLAYER_AUTOCHAT_ASTERISKS',
            'READ_PLAYER_ACTIONS_AS_TYPED',
            'PRESERVE_ASTERISKS_IN_CONTEXT'
        ];
        if (is_array($metadata)) {
            foreach ($metadata as $key => $value) {
                if (in_array(strtoupper((string)$key), $narratorManagedKeys, true)) {
                    continue;
                }
                // Handle boolean false and numeric 0 properly - empty() would skip these
                if (! empty($value) || is_numeric($value) || is_bool($value)) {
                    synthApplyOverrideValueToGlobals(strval($key), $value);
                    //error_log("[CORE] NPC  GLOBALS[$key] = ".print_r($value,true));
                }

            }
        }

        // Apply extended_data overrides (highest precedence - NPC level)
        // Reserved keys are excluded (system fields managed by dedicated subsystems/toggles)
        $reservedKeys = ['middle_term_memory', 'middle_term_enabled', 'individual_memory_enabled', 'synth_core_migrated'];
        $extendedData = json_decode($currentNpcData['extended_data'] ?? '{}', true);
        if (is_array($extendedData)) {
            foreach ($extendedData as $key => $value) {
                // Skip reserved system keys
                if (in_array($key, $reservedKeys, true)) {
                    continue;
                }
                if (in_array(strtoupper((string)$key), $narratorManagedKeys, true)) {
                    continue;
                }
                if (! empty($value) || is_numeric($value) || is_bool($value)) {
                    synthApplyOverrideValueToGlobals(strval($key), $value);
                }
            }
        }

        \Synth\Bootstrap::set('ENFORCE_ACTIONS_PROMPT', false);

    }

    public function getAllFk($field)
    {
        // Map foreign key fields to their respective tables
        $fkMap = [
            "profile_id" => "core_profiles",
        ];

        if (! array_key_exists($field, $fkMap)) {
            return []; // Unknown field
        }

        $table = $fkMap[$field];
        return (new \Synth\Core\DbManager\Dao\NpcMasterRowsDao(\Synth\Bootstrap::db()))->fkRows($table);
    }

    public function getExtendedData($currentNpcData): array
    {
        return $this->decodeStoredJsonObject($currentNpcData, 'extended_data');
    }

    public function setExtendedData($currentNpcData, array $data)
    {
        $currentNpcData['extended_data'] = $this->encodeJsonObjectForPersistence($data, 'extended_data');
        return $currentNpcData;
    }

    public function getMetadata($currentNpcData): array
    {
        return $this->decodeStoredJsonObject($currentNpcData, 'metadata');
    }

    public function setMetadata($currentNpcData, array $data)
    {
        $currentNpcData['metadata'] = $this->encodeJsonObjectForPersistence($data, 'metadata');
        return $currentNpcData;
    }

    private function decodeStoredJsonObject($currentNpcData, string $fieldName): array
    {
        $row = is_array($currentNpcData) ? $currentNpcData : [];
        $rawValue = $row[$fieldName] ?? '{}';

        try {
            return $this->decodeJsonObjectForPersistence($rawValue, $fieldName);
        } catch (\InvalidArgumentException $error) {
            $recovered = $this->recoverStoredJsonObject($rawValue, $fieldName);
            $npcId = intval($row['id'] ?? 0);
            $npcName = trim(strval($row['npc_name'] ?? ''));
            $repaired = false;

            // Game reads and dashboard GET/HEAD page loads normalize malformed JSON in memory only;
            // only a management write request may persist the repair.
            $readOnlyWebRequest = PHP_SAPI !== 'cli'
                && in_array(strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? '')), ['GET', 'HEAD'], true);
            if (!$readOnlyWebRequest
                && !isset(\Synth\Bootstrap::requestEvent()['json']['protocol_version'])
                && $npcId > 0 && in_array($fieldName, ['extended_data', 'metadata'], true)) {
                $encoded = $this->encodeJsonObjectForPersistence($recovered, $fieldName);
                $repaired = $this->rows->updateById(
                    $this->table,
                    [$fieldName => $encoded],
                    $npcId
                ) !== false;
            }

            static $loggedRows = [];
            $logKey = $fieldName . ':' . $npcId . ':' . $npcName;
            if (!isset($loggedRows[$logKey])) {
                \Logger::warn('[NPC] Normalized malformed JSON metadata' . \Logger::formatContext([
                    'npc_id' => $npcId,
                    'npc' => $npcName,
                    'field' => $fieldName,
                    'repaired' => $repaired,
                    'reason' => $error->getMessage(),
                ]));
                $loggedRows[$logKey] = true;
            }

            return $recovered;
        }
    }

    private function recoverStoredJsonObject($value, string $fieldName): array
    {
        if (!is_string($value) || trim($value) === '') {
            return [];
        }

        try {
            $decoded = json_decode(
                trim($value),
                true,
                512,
                JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE
            );
            if (is_string($decoded)) {
                return $this->decodeJsonObjectForPersistence($decoded, $fieldName);
            }
            if (is_array($decoded) && ($decoded === [] || !array_is_list($decoded))) {
                return $decoded;
            }
        } catch (\Throwable $ignored) {
        }

        return [];
    }

    public function updateMetadataKeysByName(string $npcName, array $setValues = [], array $unsetKeys = []): bool
    {
        $this->lastError = '';
        $npcName = trim($npcName);
        if ($npcName === '') {
            return false;
        }

        $normalizedSetValues = [];
        foreach ($setValues as $key => $value) {
            $metadataKey = trim((string) $key);
            if ($metadataKey === '') {
                continue;
            }

            if ($value === null) {
                $unsetKeys[] = $metadataKey;
                continue;
            }

            $normalizedSetValues[$metadataKey] = $value;
        }

        $normalizedUnsetKeys = [];
        foreach ($unsetKeys as $key) {
            $metadataKey = trim((string) $key);
            if ($metadataKey === '') {
                continue;
            }
            $normalizedUnsetKeys[$metadataKey] = true;
        }

        if (count($normalizedSetValues) === 0 && count($normalizedUnsetKeys) === 0) {
            return false;
        }

        $encodedSetValues = [];
        foreach ($normalizedSetValues as $metadataKey => $value) {
            try {
                $encodedValue = json_encode(
                    $value,
                    JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                );
            } catch (\JsonException $e) {
                $this->lastError = "metadata.{$metadataKey} contains invalid UTF-8: " . $e->getMessage();
                \Logger::error('[NPC] ' . $this->lastError);
                return false;
            }

            $encodedSetValues[$metadataKey] = $encodedValue;
        }

        $metadataExpr = $this->rows->metadataExpression($normalizedUnsetKeys, $encodedSetValues);

        $owned=$this->getByName($npcName);
        if (!$owned) return false;
        $ownedId=intval($owned['id']);

        $updated = $this->withProfileRowWrite($ownedId,fn()=> $this->rows->updateMetadataExpression($this->table, $ownedId, $metadataExpr)) !== false;
        if (!$updated) {
            $this->lastError = trim((string)$this->rows->lastError());
        }
        return $updated;
    }

    public function getLastError(): string
    {
        return $this->lastError !== '' ? $this->lastError : 'Database operation failed.';
    }

    public function backupNpcById($id, $source = null)
    {
        $id = (int) $id;
        return $this->withProfileRowWrite($id,function($npc)use($id,$source) {
            // npc_id retains this exact row's ownership; the history schema has no actor_identity_id column.
            unset($npc['id'],$npc['actor_identity_id']);
            $npc['npc_id'] = $id;
            $npc['created'] = date('Y-m-d H:i:s');

            if (is_string($source) && trim($source) !== '') {
                $extended = json_decode((string)($npc['extended_data'] ?? '{}'), true);
                if (!is_array($extended)) {
                    $extended = [];
                }
                $extended['_synth_history_source'] = trim($source);
                $npc['extended_data'] = json_encode($extended, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            }
            return $this->rows->insertHistory($npc);
        });
    }

    public function backupAllNpcs($timestamp)
    {
        if (synth_npc_native_request()) throw new \RuntimeException('Native requests cannot run legacy profile backups.');
        // Validate the timestamp (ensure it's a float or numeric format, as per your schema)
        if (! is_numeric($timestamp)) {
            throw new \InvalidArgumentException("Invalid timestamp value.");
        }

        date_default_timezone_set('UTC');

        $startTime = time();
        (new \Synth\Core\DbManager\Dao\NpcMasterRowsDao(\Synth\Bootstrap::db()))->stampLegacyGamets($this->table, $timestamp);

        // Insert all NPCs into history table in a single query
        $createdTimestamp = date('Y-m-d H:i:s');
        (new \Synth\Core\DbManager\Dao\NpcMasterRowsDao(\Synth\Bootstrap::db()))->snapshotLegacyHistory($timestamp, $createdTimestamp);
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::INFO, 'NPC BACKUP', "" . date('Y-m-d H:i:s') . ", NPCs backup made in " . (time() - $startTime) . " secs ");
        return true;
    }

    public function restoreNPC($timestamp)
    {
        if (synth_npc_native_request()) throw new \RuntimeException('Native requests cannot run legacy profile restoration.');
        // Validate the timestamp (ensure it's a float or numeric format, as per your schema)
        if (! is_numeric($timestamp)) {
            throw new \InvalidArgumentException("Invalid timestamp value.");
        }
        $startTime = time();
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::INFO, 'NPC RESTORE', "using gamets: $timestamp.. " . date('Y-m-d H:i:s'));
        (new \Synth\Core\DbManager\Dao\NpcMasterRowsDao(\Synth\Bootstrap::db()))->restoreLegacyRows($timestamp);
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::INFO, 'NPC RESTORE', "" . date('Y-m-d H:i:s') . ", NPCs restore made in " . (time() - $startTime) . " secs ");
        return true;
    }

    public function renameNPC($oldname, $newname)
    {
        if (synth_npc_native_request()) {
            // Captured native renames already preserve the row; this legacy operation rewrites global history by name.
            throw new \RuntimeException('Native requests cannot run legacy name-history merges.');
        }

        $currentNpcData    = $this->getByName($newname);
        $currentNpcDataAlt = $this->getByName($oldname);

        $newId   = $currentNpcData["id"];
        $newName = $currentNpcData["npc_name"];

        $oldName = (new \Synth\Core\DbManager\Dao\NpcMasterRowsDao(\Synth\Bootstrap::db()))->escape($currentNpcDataAlt["npc_name"]);
        $newName = (new \Synth\Core\DbManager\Dao\NpcMasterRowsDao(\Synth\Bootstrap::db()))->escape($currentNpcData["npc_name"]);

        $currentNpcData = $currentNpcDataAlt; // Copy data from the existing row.

        $currentNpcData["id"]       = $newId;
        $currentNpcData["npc_name"] = $newName;
        $currentNpcData["md5"]      = md5($newName);

        (new \Synth\Core\DbManager\Dao\NpcMasterRowsDao(\Synth\Bootstrap::db()))->renameInHistory($oldName, $newName);

        if ($currentNpcDataAlt["npc_name"] !== $currentNpcData["npc_name"]) {
            $currentNpcData["core"] .= ".Formerly known as {$currentNpcDataAlt["npc_name"]}";
        }
        $this->updateByArray($currentNpcData);
    }

    /**
     * Retrieve all rows from the factions table.
     *
     * @param string $where Optional SQL WHERE clause (defaults to TRUE = all rows).
     * @return array        Array of faction rows from the factions table.
     */
    public function getAllfactions($where = "TRUE")
    {
        return $this->rows->factions($where);
    }

    /**
     * Extract the factions an NPC belongs to from their extended_data JSON.
     *
     * Returns the raw factions array stored in extended_data, optionally filtered
     * to only active memberships (rank > -1).
     *
     * @param array $npcData        The NPC data array (must contain 'extended_data').
     * @param bool  $activeOnly     When true, only factions with rank > -1 are returned.
     * @return array                Array of faction entries (each with 'formid' and 'rank'),
     *                              or an empty array when none are found.
     */
    public function getNpcFactions(array $npcData, bool $activeOnly = true): array
    {
        if (empty($npcData['extended_data'])) {
            return [];
        }

        $extendedData = json_decode($npcData['extended_data'], true);

        if (!is_array($extendedData) || !isset($extendedData['factions']) || !is_array($extendedData['factions'])) {
            return [];
        }

        if (!$activeOnly) {
            return $extendedData['factions'];
        }

        return array_values(array_filter($extendedData['factions'], function ($faction) {
            return isset($faction['rank']) && $faction['rank'] > -1;
        }));
    }

    /**
     * Check if an NPC is in a specific faction by formid
     *
     * @param array $npcData The NPC data array
     * @param string $factionFormId The faction formid to check (e.g., "0002817C")
     * @return bool True if the NPC is in the faction, false otherwise
     */
    public function isNpcInFaction($npcData, $factionFormId)
    {
        if (!isset($npcData['extended_data']) || empty($npcData['extended_data'])) {
            return false;
        }

        $extendedData = json_decode($npcData['extended_data'], true);

        if (!is_array($extendedData) || !isset($extendedData['factions']) || !is_array($extendedData['factions'])) {
            return false;
        }

        $stableReference = synthParseStableFormReference($factionFormId);
        if ($stableReference) {
            foreach ($extendedData['factions'] as $faction) {
                if (
                    isset($faction['rank']) && $faction['rank'] > -1 &&
                    synthFactionEntryMatchesStableFormReference($faction, $stableReference['stable_key'])
                ) {
                    return true;
                }
            }

            $resolvedRuntimeFormId = synthResolveStableFormReferenceToRuntimeFormId($stableReference['stable_key']);
            if ($resolvedRuntimeFormId !== null) {
                $factionFormId = $resolvedRuntimeFormId;
            }
        }

        // Normalize formid for comparison (handle case-insensitive comparison)
        $normalizedSearchFormId = strtoupper($factionFormId);

        // Check if any faction in the array matches the formid
        foreach ($extendedData['factions'] as $faction) {
            if (isset($faction['formid']) && strtoupper($faction['formid']) === $normalizedSearchFormId) {
                if ($faction['rank'] > -1) { // Optional: check if rank is greater than 0 to confirm active membership
                    return true;
                }
            }
        }

        return false;
    }

    // Explicit-profile form of the legacy voice resolution; it reads no per-turn profile globals.
    public function resolveNpcTtsVoiceForProfile(array $currentNpcData, array $profileData): array
    {
        return $this->resolveNpcTtsVoice($currentNpcData, $profileData);
    }

    private function resolveNpcTtsVoice(array $currentNpcData, ?array $explicitProfile = null): array
    {
        require_once dirname(__DIR__, 3).'/managers/CharacterManager/Native/synth_character_voice.php';
        $currentNpcData=synth_character_request_voice_profile($this->db,$currentNpcData);
        if (!class_exists(\Synth\Core\DbManager\Connectors\TTSConnector::class)) {
            }

        $connectorData = null;
        $profileData = $explicitProfile ?? (\Synth\Bootstrap::config("SYNTH_CORE_CURRENT_PROFILE_DATA") ?? []);
        $connectorId = intval($profileData['tts_connector_id'] ?? 0);
        if ($connectorId > 0) {
            $ttsConnector = new \Synth\Core\DbManager\Connectors\TTSConnector();
            $connectorData = $ttsConnector->getById($connectorId);
            // An explicit profile's sample policy follows its own connector, never the runtime's active TTS.
            return $this->withResolvedVoiceSample(
                $ttsConnector->resolveNpcVoiceForConnector($currentNpcData, $connectorData),
                $currentNpcData,
                $explicitProfile !== null && is_array($connectorData) ? strval($connectorData['driver'] ?? '') : null
            );
        }

        $voiceId = trim(strval($currentNpcData['voiceid'] ?? ''));
        return $this->withResolvedVoiceSample([
            'original_voice' => $voiceId,
            'fallback_voice' => '',
            'resolved_voice' => $voiceId,
            'used_fallback' => false,
        ], $currentNpcData);
    }

    private function withResolvedVoiceSample(array $voiceResolution, array $currentNpcData, ?string $driver = null): array
    {
        $resolvedVoice = trim(strval($voiceResolution['resolved_voice'] ?? ''));
        if ($resolvedVoice === '') {
            $voiceResolution['resolved_voice_reference'] = '';
            $voiceResolution['resolved_voice_sample'] = '';
            return $voiceResolution;
        }

        $extendedData = $this->getExtendedData($currentNpcData);
        $voiceMetadata = is_array($extendedData['voice_metadata'] ?? null) ? $extendedData['voice_metadata'] : [];

        if (class_exists('Logger')) {
            \Logger::phaseStart('voice_clone_resolve_wav', [
                'voice' => $resolvedVoice,
                'npc' => $currentNpcData['npc_name'] ?? '',
            ]);
        }

        $voiceSample = synth_resolve_voice_clone_wav($resolvedVoice, [
            'voice_name' => $voiceMetadata['voice_name'] ?? ($currentNpcData['voice_name'] ?? ''),
            'voice_formid' => $voiceMetadata['voice_formid'] ?? ($currentNpcData['voice_formid'] ?? ''),
            'actor_name' => $currentNpcData['npc_name'] ?? '',
            'sync_sample' => false,
        ]);

        $usesVoiceSample = synth_tts_active_provider_uses_voice_sample($driver);
        $fallbackReason = '';
        if ($usesVoiceSample && $voiceSample === '') {
            $fallbackVoice = trim(strval($voiceResolution['fallback_voice'] ?? ''));
            if ($fallbackVoice !== '' && strcasecmp($fallbackVoice, $resolvedVoice) !== 0) {
                $fallbackSample = synth_resolve_voice_clone_wav($fallbackVoice, [
                    'actor_name' => $currentNpcData['npc_name'] ?? '',
                    'sync_sample' => false,
                ]);
                $voiceResolution['resolved_voice'] = $fallbackVoice;
                $voiceResolution['used_fallback'] = true;
                $voiceResolution['fallback_reason'] = 'sample_missing';
                $resolvedVoice = $fallbackVoice;
                $voiceSample = $fallbackSample;
                $fallbackReason = 'sample_missing';

                if (class_exists('Logger')) {
                    \Logger::warn('[TTS FALLBACK] Requested NPC voice sample is unavailable; using connector fallback' . \Logger::formatContext([
                        'npc' => $currentNpcData['npc_name'] ?? '',
                        'requested_voice' => $voiceResolution['original_voice'] ?? '',
                        'fallback_voice' => $fallbackVoice,
                    ]));
                }
            }
        }

        if (class_exists('Logger')) {
            \Logger::phaseEnd('voice_clone_resolve_wav', [
                'voice' => $resolvedVoice,
                'sample' => $voiceSample !== '' ? 'yes' : 'no',
                'sync_sample' => 'false',
                'fallback_reason' => $fallbackReason,
            ], 'info');
        }

        $voiceResolution['resolved_voice_sample'] = $voiceSample;
        $voiceResolution['resolved_voice_reference'] = ($voiceSample !== '' && $usesVoiceSample)
            ? $voiceSample
            : $resolvedVoice;
        return $voiceResolution;
    }

    private function applyNpcVoiceToTtsGlobals(string $voiceReference, string $voiceId = ''): void
    {
        foreach (self::ttsVoiceSettings($voiceReference, $voiceId) as $provider => $values) {
            foreach ($values as $key => $value) \Synth\Bootstrap::setPath('TTS', [$provider, $key], $value);
        }
    }

    // Pure per-provider voice keys for one resolved NPC voice.
    public static function ttsVoiceSettings(string $voiceReference, string $voiceId = ''): array
    {
        $voiceId = $voiceId !== '' ? $voiceId : $voiceReference;
        return ['XTTSFASTAPI' => ['voiceid' => $voiceReference], 'CHATTERBOX' => ['voiceid' => $voiceReference],
            'POCKETTTS' => ['voiceid' => $voiceReference], 'OMNIVOICE' => ['voiceid' => $voiceReference],
            'PIPERTTS' => ['voiceid' => $voiceId], 'ELEVEN_LABS' => ['voice_id' => $voiceId],
            'KOKORO' => ['voiceid' => $voiceId], 'CARTESIA' => ['voiceid' => $voiceId], 'INWORLD' => ['voiceid' => $voiceId]];
    }
}
