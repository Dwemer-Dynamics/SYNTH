<?php

namespace Synth\Core\DbManager\Settings;

use Synth\Core\DbManager\Dao\ConfigSettingDao;
use Synth\Core\Doctrine\EntityManagerFactory;

require_once dirname(__DIR__, 3).'/managers/MessageHandler/Native/synth_protocol_state.php';

class Narrator
{
    public const CANONICAL_NAME = 'The Narrator';
    public const DEFAULT_ROLEPLAY_NAME = self::CANONICAL_NAME;

    private $table = "public.core_config_setting";
    private $db;
    private $rows;

    public function __construct()
    {
        if (!\Synth\Bootstrap::has('db')) {
            throw new \Exception("Database connection not initialized. Please ensure the shared database handle (Bootstrap::db()) is installed before instantiating Narrator class.");
        }
        $this->db = \Synth\Bootstrap::db();
        $this->rows = new \Synth\Core\DbManager\Dao\NarratorSettingsDao($this->db);
    }

    /**
     * Get a single narrator setting value
     * @param string $key The setting key
     * @return string|null The value, or null if not found
     */
    public function get(string $key): ?string
    {
        $result = $this->rows->valueRow($this->table, $key);
        
        if ($result && isset($result['value'])) {
            return $result['value'];
        }
        
        return null;
    }

    // Share the profile lock with the caller, including any uncommitted assignment.
    private function assignmentStore(): ConfigSettingDao
    {
        require_once dirname(__DIR__).'/dao/ConfigSettingDao.php';
        require_once dirname(__DIR__).'/EntityManagerFactory.php';
        return ConfigSettingDao::using(EntityManagerFactory::forSharedSession($this->db));
    }

    /**
     * Set/update a single narrator setting value
     * @param string $key The setting key
     * @param string $value The value to set
     * @return bool Success status
     */
    public function set(string $key, string $value): bool
    {
        if ($key === 'profile_id') {
            return $this->assignmentStore()->upsert('narrator', $key, $value);
        }

        $escaped_key = $this->escape($key);
        $escaped_value = $this->escape($value);
        
        // Check if key exists
        $exists = $this->get($key);
        
        if ($exists !== null) {
            // Update existing
            $result = $this->rows->update($this->table, $escaped_key, $escaped_value);
        } else {
            // Insert new
            $result = $this->rows->insert($this->table, $escaped_key, $escaped_value);
        }
        
        return $result !== false;
    }

    /**
     * Get all narrator settings as associative array
     * @return array Associative array of key => value
     */
    public function getAll(): array
    {
        $results = $this->rows->allRows($this->table);
        
        $data = [];
        if (is_array($results)) {
            foreach ($results as $row) {
                if (isset($row['id']) && isset($row['value'])) {
                    $data[$row['id']] = $row['value'];
                }
            }
        }
        
        return $data;
    }

    /**
     * Set multiple narrator settings at once
     * @param array $data Associative array of key => value pairs
     * @return bool Success status
     */
    public function setMultiple(array $data): bool
    {
        // A refused assignment must not leave a partial batch.
        if (array_key_exists('profile_id', $data)) {
            require_once dirname(__DIR__, 3).'/lib/settings.php';
            $stored = [];
            foreach ($data as $key => $value) {
                $key = trim((string) $key);
                if ($key === '') {
                    return false;
                }
                $stored[$key] = synthSettingsStringifyValue($value);
            }
            return $this->assignmentStore()->upsertMany('narrator', $stored);
        }

        $success = true;
        foreach ($data as $key => $value) {
            if (!$this->set($key, $value)) {
                $success = false;
            }
        }
        return $success;
    }

    /**
     * Delete a narrator setting
     * @param string $key The setting key to delete
     * @return bool Success status
     */
    public function delete(string $key): bool
    {
        $result = $this->rows->delete($this->table, $key);
        return $result !== false;
    }

    /**
     * Check if a key exists
     * @param string $key The setting key
     * @return bool True if exists, false otherwise
     */
    public function exists(string $key): bool
    {
        return $this->get($key) !== null;
    }

    /**
     * Escape string for SQL
     * @param string $value The value to escape
     * @return string Escaped value
     */
    private function escape(string $value): string
    {
        return $this->rows->escape($value);
    }

    /**
     * Get a value and parse it as boolean
     * @param string $key The setting key
     * @param bool $default Default value if not found
     * @return bool The boolean value
     */
    public function getBool(string $key, bool $default = false): bool
    {
        $value = $this->get($key);
        if ($value === null) {
            return $default;
        }
        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Get a value and parse it as integer
     * @param string $key The setting key
     * @param int $default Default value if not found
     * @return int The integer value
     */
    public function getInt(string $key, int $default = 0): int
    {
        $value = $this->get($key);
        if ($value === null) {
            return $default;
        }
        return intval($value);
    }

    /**
     * Normalize and validate the prompt-facing narrator name.
     */
    public static function normalizeRoleplayName($value): string
    {
        $name = preg_replace('/\s+/u', ' ', trim((string)$value));
        if ($name === '') {
            return self::DEFAULT_ROLEPLAY_NAME;
        }

        $length = function_exists('mb_strlen') ? mb_strlen($name, 'UTF-8') : strlen($name);
        if ($length > 64) {
            throw new \InvalidArgumentException('Narrator roleplay name must be 64 characters or fewer.');
        }

        if (preg_match("/^[\\p{L}\\p{M}\\p{N} .'\\x{2019}\\-]+$/u", $name) !== 1) {
            throw new \InvalidArgumentException('Narrator roleplay name may only contain letters, numbers, spaces, apostrophes, periods, and hyphens.');
        }

        if (in_array(strtolower($name), ['player', 'everyone'], true)) {
            throw new \InvalidArgumentException("Narrator roleplay name cannot be '{$name}'.");
        }

        return $name;
    }

    public function getRoleplayName(): string
    {
        try {
            return self::normalizeRoleplayName($this->get('roleplay_name'));
        } catch (\InvalidArgumentException $e) {
            return self::DEFAULT_ROLEPLAY_NAME;
        }
    }

    /**
     * Load all narrator settings into GLOBALS with proper type conversion. $seedMissing false (read-only dashboard
     * views) leaves missing optional rows absent and uses the same defaults in GLOBALS.
     */
    public function loadIntoGlobals(bool $seedMissing = true): void
    {
        $allSettings = $this->getAll();

        if ($seedMissing && !isset($allSettings['inline_narration_mode'])) {
            $currentGlobalMode = strtolower(trim((string)(\Synth\Bootstrap::config('INLINE_NARRATION_MODE') ?? '')));
            $inlineNarrationMode = in_array($currentGlobalMode, ['disabled', 'narrator', 'npc', 'text_only'], true)
                ? $currentGlobalMode
                : 'disabled';

            if ($this->set('inline_narration_mode', $inlineNarrationMode)) {
                $allSettings['inline_narration_mode'] = $inlineNarrationMode;
            }
        }

        if ($seedMissing && !isset($allSettings['remove_asterisks_from_npc_output'])) {
            $serialized = !\Synth\Bootstrap::exists('REMOVE_ASTERISKS_FROM_NPC_OUTPUT') || !empty(\Synth\Bootstrap::config('REMOVE_ASTERISKS_FROM_NPC_OUTPUT')) ? '1' : '0';
            if ($this->set('remove_asterisks_from_npc_output', $serialized)) {
                $allSettings['remove_asterisks_from_npc_output'] = $serialized;
            }
        }

        if ($seedMissing && !isset($allSettings['remove_asterisks_from_player_input'])) {
            $serialized = !\Synth\Bootstrap::exists('REMOVE_ASTERISKS_FROM_PLAYER_INPUT') || !empty(\Synth\Bootstrap::config('REMOVE_ASTERISKS_FROM_PLAYER_INPUT')) ? '1' : '0';
            if ($this->set('remove_asterisks_from_player_input', $serialized)) {
                $allSettings['remove_asterisks_from_player_input'] = $serialized;
            }
        }

        if ($seedMissing && !isset($allSettings['remove_player_autochat_asterisks'])) {
            $serialized = !\Synth\Bootstrap::exists('REMOVE_PLAYER_AUTOCHAT_ASTERISKS') || !empty(\Synth\Bootstrap::config('REMOVE_PLAYER_AUTOCHAT_ASTERISKS')) ? '1' : '0';
            if ($this->set('remove_player_autochat_asterisks', $serialized)) {
                $allSettings['remove_player_autochat_asterisks'] = $serialized;
            }
        }
        
        // Map database keys to GLOBALS keys with type conversion
        $keyMapping = [
            'roleplay_name' => ['NARRATOR_ROLEPLAY_NAME', 'string', self::DEFAULT_ROLEPLAY_NAME],
            'enabled' => ['NARRATOR_TALKS', 'bool', true],
            'welcome_enabled' => ['NARRATOR_WELCOME', 'bool', false],
            'random_enabled' => ['RANDOM_NARATION', 'bool', false],
            'random_chance' => ['RANDOM_NARATION_CHANCE', 'int', 15],
            'random_cooldown' => ['RANDOM_NARRATION_COOLDOWN', 'int', 2],
            'bored_enabled' => ['ALLOW_NARRATOR_BORED_EVENTS', 'bool', false],
            'bored_chance' => ['ALLOW_NARRATOR_BORED_EVENTS_CHANCE', 'int', 25],
            'quest_comment_cooldown' => ['QUEST_COMMENT_COOLDOWN', 'int', 3],
            'hide_from_context' => ['HIDE_NARRATOR_DIALOGUE', 'bool', false],
            'dynamic_profile' => ['DYNAMIC_PROFILE', 'bool', false],
            'inline_narration_mode' => ['INLINE_NARRATION_MODE', 'string', \Synth\Bootstrap::has('INLINE_NARRATION_MODE') ? \Synth\Bootstrap::config('INLINE_NARRATION_MODE') : 'disabled'],
            'remove_player_autochat_asterisks' => [
                'REMOVE_PLAYER_AUTOCHAT_ASTERISKS',
                'bool',
                \Synth\Bootstrap::has('REMOVE_PLAYER_AUTOCHAT_ASTERISKS') ? (bool)\Synth\Bootstrap::config('REMOVE_PLAYER_AUTOCHAT_ASTERISKS') : true,
            ],
            'read_player_actions_as_typed' => ['READ_PLAYER_ACTIONS_AS_TYPED', 'bool', false],
            'preserve_asterisks_in_context' => ['PRESERVE_ASTERISKS_IN_CONTEXT', 'bool', false],
            'remove_asterisks_from_player_input' => [
                'REMOVE_ASTERISKS_FROM_PLAYER_INPUT',
                'bool',
                \Synth\Bootstrap::has('REMOVE_ASTERISKS_FROM_PLAYER_INPUT') ? (bool)\Synth\Bootstrap::config('REMOVE_ASTERISKS_FROM_PLAYER_INPUT') : true,
            ],
            'remove_asterisks_from_npc_output' => [
                'REMOVE_ASTERISKS_FROM_NPC_OUTPUT',
                'bool',
                \Synth\Bootstrap::has('REMOVE_ASTERISKS_FROM_NPC_OUTPUT') ? (bool)\Synth\Bootstrap::config('REMOVE_ASTERISKS_FROM_NPC_OUTPUT') : true,
            ],
            'diary_enabled' => ['NARRATOR_DIARY_ENABLED', 'bool', false],
            'auto_diary_enabled' => ['NARRATOR_AUTO_DIARY_ENABLED', 'bool', false],
            'only_diary_access' => ['NARRATOR_ONLY_DIARY_ACCESS', 'bool', false],
            'connector_id' => ['NARRATOR_CONNECTOR_ID', 'int', null],
            'diary_connector_id' => ['NARRATOR_DIARY_CONNECTOR_ID', 'int', null],
        ];
        
        foreach ($keyMapping as $dbKey => $config) {
            list($globalKey, $type, $default) = $config;
            
            if (isset($allSettings[$dbKey])) {
                if ($type === 'bool') {
                    \Synth\Bootstrap::set($globalKey, filter_var($allSettings[$dbKey], FILTER_VALIDATE_BOOLEAN));
                } elseif ($type === 'int') {
                    \Synth\Bootstrap::set($globalKey, intval($allSettings[$dbKey]));
                } else {
                    \Synth\Bootstrap::set($globalKey, $allSettings[$dbKey]);
                }
            } elseif (!\Synth\Bootstrap::has($globalKey)) {
                // Only set default if GLOBALS doesn't already have a value
                \Synth\Bootstrap::set($globalKey, $default);
            }
        }

        $inlineNarrationMode = strtolower(trim((string)(\Synth\Bootstrap::config('INLINE_NARRATION_MODE') ?? 'disabled')));
        if (!in_array($inlineNarrationMode, ['disabled', 'narrator', 'npc', 'text_only'], true)) {
            $inlineNarrationMode = 'disabled';
        }
        \Synth\Bootstrap::set('INLINE_NARRATION_MODE', $inlineNarrationMode);
        
        // NOTE: Character data (SYNTH_NAME, SYNTH_PERS, PROMPT_HEAD, etc.) is NOT loaded here.
        // loadCharacterIntoGlobals() should only be called when The Narrator is confirmed
        // as the active speaker (in main.php profile loading or book override sections).
        // Loading it here would overwrite global PROMPT_HEAD before profile selection.
    }
    
    /**
     * Load narrator character data into GLOBALS (SYNTH_* variables)
     */
    public function loadCharacterIntoGlobals(): void
    {
        $allSettings = $this->getAll();
        require_once dirname(__DIR__, 3).'/workers/Profiles/Native/synth_profile_state.php';
        $allSettings=synth_profile_effective_data($this->db,$allSettings,true);
        
        // Routing always uses the canonical name; prompts may use the roleplay alias.
        \Synth\Bootstrap::set('SYNTH_NAME', self::CANONICAL_NAME);
        \Synth\Bootstrap::set('NARRATOR_ROLEPLAY_NAME', $this->getRoleplayName());
        \Synth\Bootstrap::set('SYNTH_ROLEPLAY_NAME', \Synth\Bootstrap::config('NARRATOR_ROLEPLAY_NAME'));
        $promptName = \Synth\Bootstrap::config('NARRATOR_ROLEPLAY_NAME');
        
        // Map character fields to GLOBALS
        // Set SYNTH_PERS from core field (like NPCs do)
        if (isset($allSettings['core']) && $allSettings['core'] !== null && $allSettings['core'] !== '') {
            \Synth\Bootstrap::set('SYNTH_PERS', "Roleplay as {$promptName}.\n" . synthRenderNarratorRoleplayText($allSettings['core']));
        } else {
            \Synth\Bootstrap::set('SYNTH_PERS', "Roleplay as {$promptName}");
        }
        
        if (isset($allSettings['background'])) {
            \Synth\Bootstrap::set('SYNTH_BACKGROUND', synthRenderNarratorRoleplayText($allSettings['background']));
        }
        
        if (isset($allSettings['personality'])) {
            \Synth\Bootstrap::set('SYNTH_PERSONALITY', synthRenderNarratorRoleplayText($allSettings['personality']));
        }
        
        if (isset($allSettings['speechstyle'])) {
            \Synth\Bootstrap::set('SYNTH_SPEECHSTYLE', synthRenderNarratorRoleplayText($allSettings['speechstyle']));
        }
        
        if (isset($allSettings['goals'])) {
            \Synth\Bootstrap::set('SYNTH_GOALS', synthRenderNarratorRoleplayText($allSettings['goals']));
        }

        foreach (['occupation'=>'SYNTH_OCCUPATION','skills'=>'SYNTH_SKILLS'] as $field=>$global) {
            if (isset($allSettings[$field])) \Synth\Bootstrap::set($global, synthRenderNarratorRoleplayText($allSettings[$field]));
        }
        
        if (isset($allSettings['worldknowledge'])) {
            \Synth\Bootstrap::set('WORLDKNOWLEDGE', $allSettings['worldknowledge']);
        }

        // Override PROMPT_HEAD if narrator has a custom prompt_head (like NPCs do)
        if (isset($allSettings['prompt_head']) && $allSettings['prompt_head'] !== null && $allSettings['prompt_head'] !== '') {
            \Synth\Bootstrap::set('PROMPT_HEAD', synthRenderNarratorRoleplayText($allSettings['prompt_head']));
        }

        if (isset($allSettings['voiceid']) && $allSettings['voiceid']) {
            \Synth\Bootstrap::set('PATCH_OVERRIDE_VOICE', $allSettings['voiceid']);

            \Synth\Bootstrap::setPath('TTS', ['XTTSFASTAPI', 'voiceid'], $allSettings['voiceid']);
            \Synth\Bootstrap::setPath('TTS', ['CHATTERBOX', 'voiceid'], $allSettings['voiceid']);
            \Synth\Bootstrap::setPath('TTS', ['POCKETTTS', 'voiceid'], $allSettings['voiceid']);
            \Synth\Bootstrap::setPath('TTS', ['OMNIVOICE', 'voiceid'], $allSettings['voiceid']);
            \Synth\Bootstrap::setPath('TTS', ['PIPERTTS', 'voiceid'], $allSettings['voiceid']);
            \Synth\Bootstrap::setPath('TTS', ['ELEVEN_LABS', 'voice_id'], $allSettings['voiceid']);
            \Synth\Bootstrap::setPath('TTS', ['KOKORO', 'voiceid'], $allSettings['voiceid']);
            \Synth\Bootstrap::setPath('TTS', ['CARTESIA', 'voiceid'], $allSettings['voiceid']);
            \Synth\Bootstrap::setPath('TTS', ['INWORLD', 'voiceid'], $allSettings['voiceid']);

        } else {
            \Synth\Bootstrap::forget('PATCH_OVERRIDE_VOICE');
        }
    }
    
    /**
     * Get the profile_id for the narrator
     * @return int|null The profile ID, or null if not set
     */
    public function getProfileId(): ?int
    {
        $value = $this->get('profile_id');
        if ($value === null) {
            return null;
        }
        return intval($value);
    }
    
    /**
     * Get all narrator data as an array compatible with NpcMaster::getByName format
     * This allows existing code to work with minimal changes
     * @return array Narrator data in NPC format
     */
    public function getNarratorData(): array
    {
        $allSettings = $this->getAll();
        
        return [
            'id' => 1, // Narrator always has ID 1 conceptually
            'npc_name' => self::CANONICAL_NAME,
            'roleplay_name' => $this->getRoleplayName(),
            'profile_id' => $this->getProfileId(),
            'voiceid' => $allSettings['voiceid'] ?? 'TheNarrator',
            'core' => $allSettings['core'] ?? '',
            'npc_static_bio' => $allSettings['background'] ?? '',
            'personality' => $allSettings['personality'] ?? '',
            'speechstyle' => $allSettings['speechstyle'] ?? '',
            'goals' => $allSettings['goals'] ?? '',
            'worldknowledge_tags' => $allSettings['worldknowledge'] ?? 'knowall',
            'gender' => $allSettings['gender'] ?? 'male',
            'prompt_head' => $allSettings['prompt_head'] ?? '',
            'lock_profile' => 1, // Narrator is always locked
            'npc_favorite' => 1, // Narrator is always favorited
            'md5' => md5(self::CANONICAL_NAME),
            'dynamic_profile' => $this->getBool('dynamic_profile', false) ? 1 : 0,
        ];
    }
    
    /**
     * Get dynamic profile fields array
     * @return array Array of field names to update dynamically
     */
    public function getDynamicProfileFields(): array
    {
        $value = $this->get('dynamic_profile_fields');
        if ($value === null || $value === '') {
            return [];
        }
        
        $decoded = json_decode($value, true);
        if (!is_array($decoded)) {
            return [];
        }
        
        return $decoded;
    }
    
    /**
     * Set dynamic profile fields array
     * @param array $fields Array of field names (personality, speechstyle, goals)
     * @return bool Success status
     */
    public function setDynamicProfileFields(array $fields): bool
    {
        $validFields = ['personality', 'speechstyle', 'goals'];
        $filtered = array_intersect($fields, $validFields);
        $json = json_encode(array_values($filtered));
        return $this->set('dynamic_profile_fields', $json);
    }
    
}

