<?php

require_once dirname(__DIR__, 3).'/lib/autoload.php';
if (!function_exists('synthParseStableFormReference')) {
    require_once(dirname(__DIR__, 3).'/lib/core/game_plugins.php');
}
require_once(dirname(__DIR__, 3).'/managers/TtsStudio/Native/voice_clone_resolver.php');
require_once(dirname(__DIR__, 3).'/managers/CharacterManager/Native/synth_npc_identity.php');

class NpcMaster
{
    private $table = "core_npc";
    private $db;
    private string $lastError = '';

    public static function profileExists($npcName)
    {
        if (!\Synth\Bootstrap::has('db')) \Synth\Bootstrap::set('db', new sql());
        return (bool)(new self())->getByName($npcName);
    }

    public function __construct()
    {
        $this->db = \Synth\Bootstrap::db();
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
            if (!$owned) throw new RuntimeException('Native profile creation did not return its owner.');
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
        $created = $this->db->insert($this->table, $filtered);
        if ($created === false) {
            $this->lastError = trim((string)$this->db->GetLastError());
        }
        return $created;
    }

    // Read NPC by ID
    public function getById($id)
    {
        $id    = (int) $id;
        $query = "SELECT * FROM {$this->table} WHERE id = $id LIMIT 1";
        return $this->db->fetchOne($query);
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
            return $actorId===null ? null : $this->db->fetchOne(
                "SELECT * FROM {$this->table} WHERE actor_identity_id={$actorId} LIMIT 1");
        }
        $escaped = $this->escape($npcName);
        $query   = "SELECT * FROM {$this->table} WHERE npc_name = '{$escaped}' AND actor_identity_id IS NULL LIMIT 1";
        return $this->db->fetchOne($query);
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
        $scope='actor_identity_id IS NULL';
        if (synth_npc_native_request()) {
            $actorId=synth_npc_request_actor_id($this->db,'');
            if ($actorId===null) return null;
            $scope="actor_identity_id={$actorId}";
        } elseif (!\Synth\Bootstrap::has('SYNTH_REQUEST_EVENT')) {
            // Explicit management tokens continue to address their existing rows.
            $scope='TRUE';
        }
        $query   = "SELECT * FROM {$this->table} WHERE md5 = '{$escaped}' AND {$scope} LIMIT 2";
        $rows=$this->db->fetchAll($query);
        return count($rows)===1 ? $rows[0] : null;
    }

    // Reference-only legacy lookups never select native actors from another playthrough.
    public function getByRefId($npcName)
    {
        $escaped = $this->escape($npcName);
        $scope='actor_identity_id IS NULL';
        if (synth_npc_native_request()) {
            $actorId=synth_npc_request_actor_id($this->db,'');
            if ($actorId===null) return null;
            $scope="actor_identity_id={$actorId}";
        }
        $query   = "SELECT * FROM {$this->table} WHERE refid = '{$escaped}' AND {$scope} order by gamets_last_updated desc nulls last LIMIT 1";
        return $this->db->fetchOne($query);
    }

    // Read all NPCs (optional WHERE)
    public function getAll($where = "TRUE")
    {
        $query = "SELECT * FROM {$this->table} WHERE $where";
        return $this->db->fetchAll($query);
    }

    // ID-based profile edits share the native request lock and re-read ownership; caller snapshots are not authority.
    private function withProfileRowWrite(int $id, callable $write)
    {
        $native=synth_npc_native_request();
        $operation=function() use($id,$write,$native) {
            $row=$this->db->fetchOne("SELECT * FROM {$this->table} WHERE id={$id}"
                .($native ? ' FOR UPDATE' : '').' LIMIT 1');
            if (!$row) {
                $this->lastError='NPC profile no longer exists.';
                return false;
            }
            if ($native) {
                $owner=synth_npc_request_actor_id($this->db,'');
                if ($owner===null || intval($row['actor_identity_id'] ?? 0)!==$owner) {
                    throw new RuntimeException('Native NPC write owner mismatch.');
                }
            } elseif (!empty($row['actor_identity_id'])
                && isset(\Synth\Bootstrap::requestEvent()['json']['protocol_version'])) {
                throw new RuntimeException('Legacy NPC writer cannot modify a native profile.');
            }
            return $write($row);
        };
        return $native ? $this->db->withNativeRequestLock($operation,2000) : $operation();
    }

    // The optional historical snapshot argument remains callable but never selects fields or ownership.
    public function update($id, $data, $existingNpcData = null)
    {
        $id=(int)$id;
        return $this->withProfileRowWrite($id,fn($existing)=>$this->persistProfileUpdate($id,$data,$existing));
    }

    // Normalization uses the row read inside the write boundary, for both explicit and generic updates.
    private function persistProfileUpdate(int $id, $data, array $existing)
    {
        $data = $this->normalizeNpcDataForPersistence($data, $existing ?: null);
        if (!empty($existing['actor_identity_id']) && !array_key_exists('profile_id',$data)) {
            $data['profile_id']=$existing['profile_id'] ?? null;
        }
        $data = $this->normalizeProfileAssignment($data);

        // A display-name edit must never replace an existing canonical row's stable profile token.
        if (!empty($existing['actor_identity_id'])) {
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

        $where = "id = $id";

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
        $where    = "id = {$id}";
        $filtered = array_intersect_key($data, array_flip($fields));
        $this->lastError = '';
        $updated = \Synth\Bootstrap::db()->updateRow($this->table, $filtered, $where);
        if ($updated === false) {
            $this->lastError = trim((string)$this->db->GetLastError());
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
        });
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

    // Record a missing-voice refresh without rewriting the NPC row captured by the request.
    public function updateVoiceRefreshRequest(int $id, int $requestedAt, int $attempts): bool
    {
        $id = max(0, $id);
        if ($id === 0) {
            return false;
        }

        $requestedAt = max(0, $requestedAt);
        $attempts = max(1, $attempts);
        $result = $this->withProfileRowWrite($id,fn()=> $this->db->execQuery("
            UPDATE {$this->table}
            SET extended_data = (
                    CASE WHEN jsonb_typeof(extended_data) = 'object' THEN extended_data ELSE '{}'::jsonb END
                ) || jsonb_build_object(
                    'voice_refresh_requested_at', {$requestedAt},
                    'voice_refresh_attempts', {$attempts},
                    'voice_refresh_last_result', 'awaiting_plugin_profile'
                )
            WHERE id = {$id}
              AND NULLIF(trim(voiceid), '') IS NULL
        "));

        if ($result === false) {
            $this->lastError = trim((string)$this->db->GetLastError());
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
        } catch (JsonException $error) {
            $this->lastError = $error->getMessage();
            return false;
        }

        $escapedVoiceId = $this->db->escape($voiceId);
        $escapedMetadata = $this->db->escape($voiceMetadataJson);
        $replaceablePredicate = '';
        if (trim($replaceableVoiceId) !== '') {
            $escapedReplaceableVoiceId = $this->db->escape(trim($replaceableVoiceId));
            $replaceablePredicate = " OR lower(trim(voiceid)) = lower('{$escapedReplaceableVoiceId}')";
        }

        $result = $this->withProfileRowWrite($id,fn()=> $this->db->execQuery("
            UPDATE {$this->table}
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
        "));

        if ($result === false) {
            $this->lastError = trim((string)$this->db->GetLastError());
            return false;
        }
        return true;
    }

    // Delete NPC by ID
    public function delete($id)
    {
        $id    = (int) $id;
        $where = "id = $id";
        return $this->withProfileRowWrite($id,function($row)use($where) {
            // Disallow deleting The Narrator profile (by id or name).
            if (intval($row['id'])===1 || ($row['npc_name'] ?? '')==='The Narrator') return false;
            return $this->db->delete($this->table,$where);
        });
    }

    // Truncate table (dangerous!)
    public function truncate($restart = false, $cascade = false)
    {
        if (isset(\Synth\Bootstrap::requestEvent()['json']['protocol_version'])) {
            throw new RuntimeException('Game requests cannot truncate NPC profiles.');
        }
        return $this->db->truncate($this->table, $restart, $cascade);
    }

    // Upsert using ON CONFLICT
    public function upsert($data, $conflictTarget)
    {
        if (isset(\Synth\Bootstrap::requestEvent()['json']['protocol_version'])) {
            throw new RuntimeException('Game requests require owned NPC profile upserts.');
        }
        return $this->db->upsertRowOnConflict($this->table, $data, $conflictTarget);
    }

    // Escape strings for raw queries
    public function escape($str)
    {
        return $this->db->escape($str);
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

        $relationshipSeed = null;
        foreach (['relationships', 'npc_relationships'] as $relationshipKey) {
            if (!array_key_exists($relationshipKey, $data)) {
                continue;
            }

            $relationshipSeed = $this->decodeRelationshipSeed($data[$relationshipKey]);
            unset($data[$relationshipKey]);

            if (is_array($relationshipSeed)) {
                break;
            }
        }

        if (is_array($relationshipSeed)) {
            $extendedData = $this->decodeJsonObjectForPersistence($data['extended_data'] ?? null, 'extended_data');
            $extendedData['relationships'] = $relationshipSeed;
            $data['extended_data'] = $this->encodeJsonObjectForPersistence($extendedData, 'extended_data');
        } elseif (array_key_exists('extended_data', $data) && $data['extended_data'] !== null && $data['extended_data'] !== '') {
            $data['extended_data'] = $this->encodeJsonObjectForPersistence($data['extended_data'], 'extended_data');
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
        $row = $this->db->fetchOne("SELECT id FROM core_profiles WHERE default_npc = '1' ORDER BY id ASC LIMIT 1");
        if (!is_array($row) || empty($row['id'])) {
            $row = $this->db->fetchOne("SELECT id FROM core_profiles ORDER BY id ASC LIMIT 1");
        }

        return (is_array($row) && !empty($row['id'])) ? intval($row['id']) : null;
    }

    private function profileIdExists(int $profileId): bool
    {
        $row = $this->db->fetchOne("SELECT 1 FROM core_profiles WHERE id = {$profileId} LIMIT 1");
        return is_array($row) && count($row) > 0;
    }

    public function decodeJsonObjectForPersistence($value, string $fieldName = 'JSON field'): array
    {
        if (is_array($value)) {
            if ($value !== [] && array_is_list($value)) {
                throw new InvalidArgumentException("{$fieldName} must be a JSON object, not a list.");
            }
            return $value;
        }

        if ($value === null || $value === '') {
            return [];
        }

        if (!is_string($value)) {
            throw new InvalidArgumentException("{$fieldName} must be a JSON object.");
        }

        $trimmed = trim($value);
        if ($trimmed === '') {
            return [];
        }

        if ($trimmed[0] !== '{' && $trimmed !== '[]') {
            throw new InvalidArgumentException("{$fieldName} must be a JSON object.");
        }

        try {
            $decoded = json_decode($trimmed, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InvalidArgumentException("{$fieldName} is invalid JSON: " . $e->getMessage(), 0, $e);
        }

        if (!is_array($decoded)) {
            throw new InvalidArgumentException("{$fieldName} must be a JSON object.");
        }

        return $decoded;
    }

    public function encodeJsonObjectForPersistence($value, string $fieldName = 'JSON field'): string
    {
        $decoded = $this->decodeJsonObjectForPersistence($value, $fieldName);
        $jsonValue = $decoded === [] ? new stdClass() : $decoded;

        try {
            return json_encode(
                $jsonValue,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            );
        } catch (JsonException $e) {
            throw new InvalidArgumentException("{$fieldName} contains invalid UTF-8: " . $e->getMessage(), 0, $e);
        }
    }

    private function decodeRelationshipSeed($value)
    {
        if (is_array($value)) {
            return $value;
        }

        if (!is_string($value)) {
            return null;
        }

        $trimmed = trim($value);
        if ($trimmed === '') {
            return null;
        }

        if ($trimmed[0] !== '{') {
            return null;
        }

        try {
            $decoded = json_decode($trimmed, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InvalidArgumentException('relationships is invalid JSON: ' . $e->getMessage(), 0, $e);
        }

        return is_array($decoded) ? $decoded : null;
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
                Logger::info("NPC '{$npcname}' updated with game data (race/gender/refid/voiceid).");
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
            $this->update($existing['id'], $rowData);
        } else {
            $this->create($rowData);
        }

        // Log success
        Logger::info("NPC profile created/updated for '{$npcname}' in DB.");
    }

    private function fetchTemplateRow($codename)
    {
        $escCode = $this->db->escape($codename);
        $templateRow = $this->db->fetchOne(
            "SELECT core, worldknowledge_tags, npc_static_bio, personality, appearance, relationships, occupation, skills, speechstyle, goals FROM combined_bio_templates WHERE lower(npc_name) = lower('{$escCode}')"
        );

        return $templateRow ?: [
            'core' => 'Roleplay as ' . $codename,
            'worldknowledge_tags' => '',
            'npc_static_bio' => '',
            'personality' => '',
            'appearance' => '',
            'relationships' => '',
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
        $escCode         = $this->db->escape($codename);
        $voiceRow        = $this->db->fetchOne("SELECT voiceid FROM combined_bio_templates WHERE lower(npc_name) = lower('{$escCode}')");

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
                Logger::phaseStart('npc_profile_voice_resolution', [
                    'npc' => $currentNpcData['npc_name'] ?? '',
                    'voiceid' => $currentNpcData['voiceid'] ?? '',
                ]);
            }
            $voiceResolution = $this->resolveNpcTtsVoice($currentNpcData);
            if (class_exists('Logger')) {
                Logger::phaseEnd('npc_profile_voice_resolution', [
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
        $query = "SELECT id, label FROM {$table} ORDER BY id ASC";
        return \Synth\Bootstrap::db()->fetchAll($query);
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
        } catch (InvalidArgumentException $error) {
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
                $repaired = $this->db->updateRow(
                    $this->table,
                    [$fieldName => $encoded],
                    "id = {$npcId}"
                ) !== false;
            }

            static $loggedRows = [];
            $logKey = $fieldName . ':' . $npcId . ':' . $npcName;
            if (!isset($loggedRows[$logKey])) {
                Logger::warn('[NPC] Normalized malformed JSON metadata' . Logger::formatContext([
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
        } catch (Throwable $ignored) {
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

        $metadataExpr = "COALESCE(metadata, '{}'::jsonb)";

        foreach (array_keys($normalizedUnsetKeys) as $metadataKey) {
            $escapedKey = $this->db->escape($metadataKey);
            $metadataExpr = "({$metadataExpr} - '{$escapedKey}')";
        }

        foreach ($normalizedSetValues as $metadataKey => $value) {
            $escapedKey = $this->db->escape($metadataKey);
            try {
                $encodedValue = json_encode(
                    $value,
                    JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                );
            } catch (JsonException $e) {
                $this->lastError = "metadata.{$metadataKey} contains invalid UTF-8: " . $e->getMessage();
                Logger::error('[NPC] ' . $this->lastError);
                return false;
            }

            $escapedValue = $this->db->escape($encodedValue);
            $metadataExpr = "jsonb_set({$metadataExpr}, '{\"{$escapedKey}\"}', '{$escapedValue}'::jsonb, true)";
        }

        $owned=$this->getByName($npcName);
        if (!$owned) return false;
        $ownedId=intval($owned['id']);
        $query = "
            UPDATE {$this->table}
            SET metadata = {$metadataExpr}
            WHERE id = {$ownedId}
        ";

        $updated = $this->withProfileRowWrite($ownedId,fn()=> $this->db->execQuery($query)) !== false;
        if (!$updated) {
            $this->lastError = trim((string)$this->db->GetLastError());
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
            return $this->db->insert('core_npc_history', $npc);
        });
    }

    public function backupAllNpcs($timestamp)
    {
        if (synth_npc_native_request()) throw new RuntimeException('Native requests cannot run legacy profile backups.');
        // Validate the timestamp (ensure it's a float or numeric format, as per your schema)
        if (! is_numeric($timestamp)) {
            throw new InvalidArgumentException("Invalid timestamp value.");
        }

        date_default_timezone_set('UTC');

        $startTime = time();
        $updateQuery = "UPDATE {$this->table} SET gamets_last_updated = $timestamp WHERE actor_identity_id IS NULL";
        \Synth\Bootstrap::db()->execQuery($updateQuery);

        // Insert all NPCs into history table in a single query
        $createdTimestamp = date('Y-m-d H:i:s');
        $insertQuery = "
            INSERT INTO core_npc_history (
                npc_id, npc_name, npc_favorite, lock_profile, prompt_head, npc_static_bio,
                worldknowledge_tags, emote_moods, personality, relationships,
                occupation, skills, speechstyle, goals, voiceid, metadata,
                gender, race, refid, profile_id, dynamic_profile, extended_data,
                md5, gamets_last_updated, core, base, tags, appearance, created
            )
            SELECT
                id, npc_name, npc_favorite, lock_profile, prompt_head, npc_static_bio,
                worldknowledge_tags, emote_moods, personality, relationships,
                occupation, skills, speechstyle, goals, voiceid, metadata,
                gender, race, refid, profile_id, dynamic_profile,
                jsonb_set(COALESCE(extended_data, '{}'::jsonb), '{_synth_history_source}', '\"infosave\"'::jsonb, true),
                md5, $timestamp, core, base, tags, appearance, '{$createdTimestamp}'
            FROM core_npc WHERE actor_identity_id IS NULL
        ";
        \Synth\Bootstrap::db()->execQuery($insertQuery);
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::INFO, 'NPC BACKUP', "" . date('Y-m-d H:i:s') . ", NPCs backup made in " . (time() - $startTime) . " secs ");
        return true;
    }

    public function restoreNPC($timestamp)
    {
        if (synth_npc_native_request()) throw new RuntimeException('Native requests cannot run legacy profile restoration.');
        // Validate the timestamp (ensure it's a float or numeric format, as per your schema)
        if (! is_numeric($timestamp)) {
            throw new InvalidArgumentException("Invalid timestamp value.");
        }
        require_once(dirname(__DIR__, 3).'/lib/settings.php');
        $neverClearRelationshipData = synthGetGeneralSettingBool('NEVER_CLEAR_RELATIONSHIP_DATA', false);
        $preserveRelationshipDataSql = $neverClearRelationshipData ? 'TRUE' : 'FALSE';
        $startTime = time();
        // Preserve user-controlled memory, diary, and locked relationship settings while rolling back save-scoped history.
        $query = "WITH deleted AS (
    DELETE FROM core_npc AS c
    WHERE c.npc_name<>'The Narrator' AND c.actor_identity_id IS NULL and COALESCE(c.lock_profile,0)=0
    and COALESCE(c.gamets_last_updated,0)>0
    and (
        NOT {$preserveRelationshipDataSql}
        OR EXISTS (
            SELECT 1 FROM core_npc_history eligible_history
            WHERE eligible_history.npc_id = c.id
              AND (eligible_history.gamets_last_updated <= $timestamp OR eligible_history.gamets_last_updated IS NULL)
        )
    )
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
                'individual_memory_enabled', 'middle_term_enabled',
                'auto_diary_enabled', 'auto_diary_wait_enabled', 'relationships_locked'
            ])
        ), '{}'::jsonb) AS persistent_settings,
        CASE WHEN {$preserveRelationshipDataSql} THEN COALESCE((
            SELECT jsonb_object_agg(entry.key, entry.value)
            FROM jsonb_each(COALESCE(d.current_extended_data, '{}'::jsonb)) AS entry
            WHERE entry.key = ANY (ARRAY[
                'relationships', 'relationships_analyzed', 'relationships_inferred',
                'relationships_last_eval', 'relationships_model', 'relationships_updated'
            ])
        ), '{}'::jsonb) ELSE '{}'::jsonb END AS preserved_relationships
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
        h.relationships,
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
                'individual_memory_enabled', 'middle_term_enabled',
                'auto_diary_enabled', 'auto_diary_wait_enabled', 'relationships_locked'
            ]::text[]
            - CASE WHEN {$preserveRelationshipDataSql} THEN ARRAY[
                'relationships', 'relationships_analyzed', 'relationships_inferred',
                'relationships_last_eval', 'relationships_model', 'relationships_updated'
            ]::text[] ELSE ARRAY[]::text[] END
            || d.persistent_settings
        ) || CASE
            WHEN {$preserveRelationshipDataSql} THEN d.preserved_relationships
            WHEN COALESCE((d.current_extended_data->>'relationships_locked')::boolean, false)
                THEN jsonb_build_object('relationships', COALESCE(d.current_extended_data->'relationships', '{}'::jsonb))
            ELSE '{}'::jsonb
        END AS extended_data,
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
    worldknowledge_tags, emote_moods, personality, relationships,
    occupation, skills, speechstyle, goals, voiceid, metadata,
    gender, race, refid, profile_id, dynamic_profile, extended_data,
    md5, gamets_last_updated, core, base, tags, appearance
)
SELECT
    id, npc_name, npc_favorite, lock_profile, prompt_head, npc_static_bio,
    worldknowledge_tags, emote_moods, personality, relationships,
    occupation, skills, speechstyle, goals, voiceid, metadata,
    gender, race, refid, profile_id, dynamic_profile, extended_data,
    md5, gamets_last_updated, core, base, tags, appearance
FROM restore
";

        \Synth\Lib\Logger::log(\Synth\Lib\Logger::INFO, 'NPC RESTORE', "using gamets: $timestamp.. " . date('Y-m-d H:i:s'));
        \Synth\Bootstrap::db()->query($query);

        if ($neverClearRelationshipData) {
            \Synth\Lib\Logger::log(\Synth\Lib\Logger::INFO, 'NPC RESTORE', 'Preserved current relationships because Never Clear Relationship Data is enabled');
        } else {
            $relationshipRestoreSucceeded = false;
            try {
                $relationshipRestoreResult = (new \Synth\Core\DbManager\Dao\RelationshipLegacyDao(\Synth\Bootstrap::db()))->restoreTimelineAt($timestamp);
                if (!is_array($relationshipRestoreResult) || !array_key_exists('affected', $relationshipRestoreResult)) {
                    throw new RuntimeException('relationship restore query did not return a result');
                }
                $relationshipRestoreCount = (int)($relationshipRestoreResult['affected'] ?? 0);
                $relationshipRestoreSucceeded = true;
                \Synth\Lib\Logger::log(\Synth\Lib\Logger::INFO, 'NPC RESTORE', "Restored relationship timeline data for {$relationshipRestoreCount} NPCs at gamets $timestamp");
            } catch (Throwable $e) {
                \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'NPC RESTORE', "Failed to restore NPC relationships: " . $e->getMessage());
            }

            if ($relationshipRestoreSucceeded) {
                try {
                    $clearResult = (new \Synth\Core\DbManager\Dao\RelationshipLegacyDao(\Synth\Bootstrap::db()))->clearTimelineAfter($timestamp);
                    if (!is_array($clearResult) || !array_key_exists('affected', $clearResult)) {
                        throw new RuntimeException('future relationship clear query did not return a result');
                    }
                    $clearCount = (int)($clearResult['affected'] ?? 0);
                    \Synth\Lib\Logger::log(\Synth\Lib\Logger::INFO, 'NPC RESTORE', "Cleared future relationship data for {$clearCount} NPCs with gamets > $timestamp");
                } catch (Throwable $e) {
                    \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'NPC RESTORE', "Failed to clear future relationships: " . $e->getMessage());
                }
            } else {
                \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'NPC RESTORE', 'Skipped future relationship clear because timeline restore failed');
            }
        }

        \Synth\Lib\Logger::log(\Synth\Lib\Logger::INFO, 'NPC RESTORE', "" . date('Y-m-d H:i:s') . ", NPCs restore made in " . (time() - $startTime) . " secs ");
        return true;
    }

    public function renameNPC($oldname, $newname)
    {
        if (synth_npc_native_request()) {
            // Captured native renames already preserve the row; this legacy operation rewrites global history by name.
            throw new RuntimeException('Native requests cannot run legacy name-history merges.');
        }

        $currentNpcData    = $this->getByName($newname);
        $currentNpcDataAlt = $this->getByName($oldname);

        $newId   = $currentNpcData["id"];
        $newName = $currentNpcData["npc_name"];

        $oldName = \Synth\Bootstrap::db()->escape($currentNpcDataAlt["npc_name"]);
        $newName = \Synth\Bootstrap::db()->escape($currentNpcData["npc_name"]);

        $currentNpcData = $currentNpcDataAlt; // Copy data from the existing row.

        $currentNpcData["id"]       = $newId;
        $currentNpcData["npc_name"] = $newName;
        $currentNpcData["md5"]      = md5($newName);

        // eventlog.people (pipe-separated list)
        \Synth\Bootstrap::db()->execQuery("
                    UPDATE core_context_event
                    SET people = REPLACE(people, '$oldName', '$newName')
                    WHERE people LIKE CONCAT('%', '$oldName', '%')
                ");

        // speech.speaker and speech.listener
        \Synth\Bootstrap::db()->execQuery("
                    UPDATE core_speech
                    SET speaker = '$newName'
                    WHERE speaker = '$oldName'
                ");
        \Synth\Bootstrap::db()->execQuery("
                    UPDATE core_speech
                    SET listener = '$newName'
                    WHERE listener = '$oldName'
                ");

        // memory.speaker and memory.listener
        \Synth\Bootstrap::db()->execQuery("
                    UPDATE core_memory_log
                    SET speaker = '$newName'
                    WHERE speaker = '$oldName'
                ");
        \Synth\Bootstrap::db()->execQuery("
                    UPDATE core_memory_log
                    SET listener = '$newName'
                    WHERE listener = '$oldName'
                ");

        // memory_summary.companions (pipe-separated list)
        \Synth\Bootstrap::db()->execQuery("
                    UPDATE core_memory
                    SET companions = REPLACE(companions, '$oldName', '$newName')
                    WHERE companions LIKE CONCAT('%', '$oldName', '%')
                ");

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
        $query = "SELECT * FROM core_faction WHERE $where";
        return $this->db->fetchAll($query);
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
            Logger::phaseStart('voice_clone_resolve_wav', [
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
                    Logger::warn('[TTS FALLBACK] Requested NPC voice sample is unavailable; using connector fallback' . Logger::formatContext([
                        'npc' => $currentNpcData['npc_name'] ?? '',
                        'requested_voice' => $voiceResolution['original_voice'] ?? '',
                        'fallback_voice' => $fallbackVoice,
                    ]));
                }
            }
        }

        if (class_exists('Logger')) {
            Logger::phaseEnd('voice_clone_resolve_wav', [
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
