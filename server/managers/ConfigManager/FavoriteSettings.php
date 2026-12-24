<?php

// Common is an ordered UI preference shared by Settings surfaces. No setting values are edited here.
declare(strict_types=1);

namespace Synth\Managers\ConfigManager;

use Synth\Core\Entities\System\ConfigSetting;

final class FavoriteSettings {
    // Only keys with controls on the global Settings page may be added.
    private const CATALOG = [
        'PROMPT_HEAD', 'EMOTEMOODS', 'COMPACT_NPC_CONTEXT_HISTORY', 'SHORT_TERM_MEMORY_IN_COMPACT_CHAT',
        'PROMPT_HEAD_MARKDOWN_ENABLED', 'RECHAT_MODE', 'ENFORCE_STRICT_RECHAT_RESPONSE',
        'CONVERSATIONS_DELAY_SECONDS', 'CONVERSATIONS_NEARBY_VOLUME', 'CONVERSATIONS_INTERRUPT', 'CONVERSATIONS_TALK_OVER',
        'CONVERSATIONS_NEARBY_SIZE', 'CONVERSATIONS_YOUR_SIZE', 'CONVERSATIONS_QUIET_SNEAKING',
        'CONVERSATIONS_LINE_GAP', 'CONVERSATIONS_TIMING_VARIATION', 'CONVERSATIONS_OVERLAP_CHANCE', 'CONVERSATIONS_OVERLAP_MS',
        'CONVERSATIONS_VOICES', 'CONVERSATIONS_CANCEL_COMBAT',
        'SPEECH_OPEN_MIC', 'SPEECH_OPEN_MIC_NPC_POLICY', 'SPEECH_OPEN_MIC_COMBAT_PAUSE', 'SPEECH_OPEN_MIC_END_DELAY',
        'SPEECH_OPEN_MIC_MIN_SPEECH', 'SPEECH_OPEN_MIC_SENSITIVITY', 'SPEECH_OPEN_MIC_PER_MINUTE',
        'SILENT_LINES_VOICE', 'SILENT_LINES_SCOPE', 'SILENT_LINES_WAIT', 'SILENT_LINES_HOLD_CHOICE',
        'GROUP_ORDER_COMMANDS', 'GROUP_ORDER_LIMIT', 'GROUP_ORDER_WILLINGNESS', 'REPLY_IN_VOICE_LANGUAGE',
        'RPG_COMMENTS_NPC_WAIT_SECONDS', 'RPG_COMMENTS_MIN_GAP_SECONDS', 'RPG_COMMENTS_QUEST_WAIT_SECONDS', 'COMBAT_BARK_COOLDOWN',
        'TTS_VOICE_SOUNDS', 'TTS_BUILTIN_PRONUNCIATIONS', 'SPEECH_ECHO_GUARD', 'SPEECH_FILLER_FILTER',
        'RPG_COMMENTS_CHANCE', 'RPG_COMMENTS_COMPANION_CHANCE', 'RPG_COMMENTS_QUEST_CHANCE',
        'REPLY_LANGUAGE', 'CONVERSATIONS_BACKGROUND', 'CONVERSATIONS_REPLIES_AT_ONCE', 'ACTIONS_FAMILY_LINES', 'RPG_COMMENTS_MAX_PER_10_MINUTES',
        'BORED_EVENT', 'RECHAT_P', 'RECHAT_H', 'RECHAT_ALLOW_ACTIONS', 'PRIVATE_THOUGHTS_ENABLED', 'FOLLOWER_PROFILE_ID', 'RPG_COMMENTS', 'RPG_COMMENTS_RULES',
        'RPG_COMMENTS_PARTY_CHANCE', 'RPG_COMMENTS_OVERHEARD_CHANCE', 'READING_COMMENTS', 'READING_COMMENT_EVERY', 'JEV_ACTIONS_ENABLED',
        'SINGLE_MODEL_MODE', 'DECISIONS_ENABLED', 'CORE_CONNECTOR_SMALL', 'CORE_CONNECTOR_LARGE', 'CORE_CONNECTOR_CHAT_BACKUP',
        'CHAT_BACKUP_AFTER_SECONDS', 'GLOBAL_STT_CONNECTOR_ID', 'GLOBAL_ITT_CONNECTOR_ID', 'CORE_CONNECTOR_DECISION', 'JEV_ACTION_TIMEOUT_MS', 'JEV_ACTION_MIN_CONFIDENCE',
        'TWO_STEP_ACTIONS_ENABLED', 'CORE_CONNECTOR_TWO_STEP', 'TWO_STEP_ACTION_TIMEOUT_MS',
        'ACTIONS_BACKUP_ALWAYS', 'ACTIONS_SHORT_CHOICES', 'RECHAT_AI_PICKS', 'SPEECH_TARGET_AI',
        'CORE_CONNECTOR_AUTO_CHAT', 'CORE_CONNECTOR_QUEST_PROGRESS', 'CORE_CONNECTOR_SPEECH_TARGET', 'CORE_CONNECTOR_CONVERSATIONS',
        'CORE_CONNECTOR_PLAYER', 'CORE_CONNECTOR_DIARY', 'CORE_CONNECTOR_SUMMARY', 'CORE_CONNECTOR_MEDIUMTERM',
        'SCENE_CLASSIFIER_ENABLED', 'CORE_CONNECTOR_SCENECLASSIFIER', 'CORE_CONNECTOR_PROFILES',
        'CORE_CONNECTOR_DIRECTOR', 'RELATIONSHIP_SYSTEM_ENABLED', 'RELLLM_CONNECTOR',
        'NEVER_CLEAR_RELATIONSHIP_DATA', 'WORLDKNOWLEDGE_CUSTOM', 'CORE_CONNECTOR_WORLDKNOWLEDGE_CUSTOM',
        'FEATURES@MEMORY_EMBEDDING@ENABLED', 'FEATURES@MEMORY_EMBEDDING@TXTAI_URL',
        'FEATURES@MEMORY_EMBEDDING@USE_TEXT2VEC', 'FEATURES@MEMORY_EMBEDDING@AUTO_CREATE_SUMMARY_INTERVAL',
        'AUTO_LOCK_PROFILE', 'AUTOFILL_CUSTOM_PROFILES', 'AUTOFILL_CUSTOM_PROFILES_TRIGGER',
        'BIOGRAPHY_AUTOFILL_ENABLED', 'BIOGRAPHY_AUTOFILL_MIN_LINES', 'NPC_HYPNOSIS_ENABLED', 'CLEAN_CONTEXT_FOCUS_CHAT_HISTORY',
        'GROUND_ITEMS_DESCRIPTIONS_ONLY', 'INVENTORY_ITEMS_DESCRIPTIONS_ONLY', 'HIDE_AMBIENT_COMBAT',
        'POWER_AWARENESS_ENABLED', 'CONDITION_CONTEXT_ENABLED', 'NPC_PERCEPTION_ENABLED', 'PROMPT_TIMESTAMP',
        'PROMPT_CONTEXT_OPTIONS', 'WORLDKNOWLEDGE_INFINIUM', 'WORLDKNOWLEDGE_AMOUNT',
        'WORLDKNOWLEDGE_RESULT_LIMIT', 'LOCATION_WORLDKNOWLEDGE', 'RACE_WORLDKNOWLEDGE',
        'FACTION_WORLDKNOWLEDGE', 'WORLDKNOWLEDGE_EXTRACTOR_FALLBACK', 'WORLDKNOWLEDGE_EXTRACTOR_TIMEOUT_MS',
        'WORLDKNOWLEDGE_GAMEPLAY', 'WORLDKNOWLEDGE_RUMOR_SCANNER', 'WORLDKNOWLEDGE_RUMOR_JUDGE',
        'WORLDKNOWLEDGE_RUMOR_SCAN_MAX_CHARS', 'WORLDKNOWLEDGE_RUMOR_SCAN_MAX_PER_DAY',
        'WORLDKNOWLEDGE_GROUP_DEATHS_MIN', 'WORLDKNOWLEDGE_GROUP_DEATHS_WINDOW_HOURS',
        'WORLDKNOWLEDGE_RUMOR_LIFETIME_MINOR', 'WORLDKNOWLEDGE_RUMOR_LIFETIME_NOTABLE',
        'WORLDKNOWLEDGE_RUMOR_LIFETIME_MAJOR', 'WORLDKNOWLEDGE_RUMOR_LIFETIME_LEGENDARY',
        'WORLDKNOWLEDGE_RUMOR_RETIRE_AFTER_DAYS',
        'LOCATION_BLACKLIST', 'ITEM_BLACKLIST', 'SHORTER_NEARBY_ITEM_LIST', 'EVENT_TYPE_FILTER', 'BGL_ENABLED',
        'BGL_MAP_REVEAL_ALL', 'BGL_AUTO_ENROLL', 'BGL_AUTO_ENROLL_MIN_LINES', 'BGL_AUTO_DRIVE', 'BGL_AUTO_DRIVE_MIN_LINES', 'BGL_ROSTER_MAX',
        'BGL_TRACK_MINUTES', 'BGL_LIFE_ENABLED', 'BGL_LIFE_LETTERS', 'BGL_LIFE_PERIOD_HOURS',
        'BGL_LIFE_NPCS_PER_RUN', 'BGL_LIFE_CALLS_PER_HOUR', 'BGL_LIFE_CONNECTOR', 'BGL_LETTER_TRAVEL_HOURS',
        'BGL_LETTER_ROUTES', 'BGL_ENCOUNTERS', 'BGL_CONVERSATIONS', 'BGL_CONVERSATIONS_PER_DAY', 'BGL_DRIVE',
        'BGL_NPC_SCHEDULE', 'BGL_NPC_CONTROL', 'BGL_NPC_RELATION', 'BGL_ECONOMY', 'BGL_CAPS_MAX', 'BGL_TRADES_PER_DAY',
        'BGL_TRADE_MAX_CAPS', 'BGL_TRADE_BUDGET_CAPS',
        'BGL_SUSPEND_NET_CAPS', 'BORED_EVENT_SERVERSIDE', 'QUEST_AUTHORED_PROGRESSION_ENABLED', 'QUEST_AUTHORED_REWARDS_ENABLED',
        'QUEST_AUTHORED_NOTICES', 'QUEST_COMPANION_MEMORY', 'QUEST_DRAFTS_ENABLED', 'QUEST_SHADOW_DECIDE_ENABLED', 'QUEST_DRAFTS_CONNECTOR',
        'MUSIC_CONNECTOR_ID', 'MUSIC_RESTRICT', 'MUSIC_AUTONOMOUS', 'MUSIC_MEMORIES', 'MUSIC_CACHE', 'MUSIC_COOLDOWN', 'MUSIC_DAILY_LIMIT',
        'INTERACT_ENABLED', 'INTERACT_FREETEXT', 'INTERACT_RATE_PER_MINUTE', 'INTERACT_MAX_RANGE', 'INTERACT_MAX_STEPS', 'INTERACT_NPC_REACTION',
        'CONTEXT_HISTORY', 'CONTEXT_HISTORY_MAX_TOKENS', 'CONTEXT_HISTORY_DIARY', 'CONTEXT_HISTORY_DYNAMIC_PROFILE', 'PROMPT_TIMESTAMP_EXACT',
        'PLAYER_CONSUME_HISTORY', 'WORLD_EVENTS_IGNORED', 'PICKUP_MIN_CAPS', 'SAVE_ROLLBACK_PROMPT_DAYS', 'SAVED_TIMELINES_KEPT',
        'SMALL_GAMEPLAY_EVENTS', 'PLAYER_CONSUME_REPEAT_SECONDS', 'HARVEST_REPEAT_SECONDS', 'FIRST_MEETING_EXCHANGES',
        'GAME_START_DATE', 'LOCATION_BESIDE_METRES',
        'LOCATION_VICINITY', 'LOCATION_NEAR_METRES', 'NPC_PERCEPTION_MAX_AGE_SECONDS', 'NPC_GO_TO_DISCOVERED', 'NPC_MEETINGS_ENABLED',
        'NPC_VIEW_PICTURE_MODE', 'NPC_VIEW_PICTURE_COOLDOWN_MINUTES', 'NPC_VIEW_PICTURES_PER_HOUR',
        'VISUAL_CONTEXT_SCENE_TTL_MINUTES', 'VISUAL_CONTEXT_PROMPT_MAX_CHARS', 'ITEM_AUTO_DESCRIPTIONS_ENABLED', 'ITEM_AUTO_DESCRIPTIONS_PER_HOUR',
        'FEATURES@MEMORY_EMBEDDING@AUTO_CREATE_SUMMARYS', 'FEATURES@MEMORY_EMBEDDING@AUTO_CREATE_SUMMARY_MIN_EVENTS',
        'NPC_PERCEPTION_REMEMBER', 'BRIDGING_MEMORIES', 'DYNAMIC_PROFILE_MIN_EVENTS', 'DYNAMIC_PROFILE_SKIP_BELOW_EVENTS',
        'DYNAMIC_PROFILE_MAX_TOKENS', 'DYNAMIC_PROFILE_INTERVAL_HOURS',
        'SHORT_TERM_MEMORY_SCENES', 'MEMORY_RECALL_LIMIT', 'MIDDLE_TERM_MEMORY_ENABLED', 'MIDDLE_TERM_MEMORY_MIN_MEMORIES',
        'WORLDKNOWLEDGE_RUMORS_IN_PROMPT', 'WORLDKNOWLEDGE_RUMORS_MAX_AGE_DAYS', 'RELATIONSHIPS_UPDATE_CHANCE', 'AUTHORED_RELATIONSHIPS_ENABLED',
        'DYNAMIC_PROFILE', 'DYNAMIC_PROFILE_FIELDS', 'DIARY_COOLDOWN', 'AUTO_DIARY_ENABLED', 'AUTO_DIARY_WAIT_ENABLED',
        'BGL_NPC_JOB', 'BGL_NPC_JOB_ITEM', 'BGL_NPC_HOME', 'BGL_MAX_AWAKE_HOURS', 'BGL_SALE_PRICE', 'BGL_PURCHASE_PRICE',
        'BGL_HISTORY_TRAVEL', 'BGL_HISTORY_DIARY', 'BGL_HISTORY_TRADE', 'DIARY_HISTORY_EVENTS', 'PHYSICAL_DIARIES_ENABLED',
        'SENTIMENTS_ENABLED', 'SENTIMENTS_CONNECTOR_ID', 'SENTIMENTS_REACTION_STRENGTH', 'SENTIMENTS_MIN_REACTION',
        'SENTIMENTS_FADE_DAYS', 'SENTIMENTS_PROMPT_MIN_FEELING', 'SENTIMENTS_PROMPT_FEELINGS',
        'SENTIMENTS_EVALUATIONS_PER_PASS', 'SENTIMENTS_REQUESTS_PER_HOUR', 'SENTIMENTS_BACKFILL', 'SENTIMENTS_BACKFILL_DAYS',
        'NPC_ROUTINES_BACKGROUND', 'BGL_COURIER_FEE', 'BGL_COURIER_WAIT_SECONDS', 'BGL_LETTERS_PER_DAY',
        'NPC_ROUTINES_IN_CONVERSATION', 'NPC_ROUTINES_CHANGE_YOURS', 'NPC_ROUTINES_NOTICES', 'AUTO_DIARY_NEARBY_ENABLED',
        'QUEST_AUTHORED_ENABLED', 'QUEST_AUTHORED_PLAYER_ONLY', 'NPC_DRUNK_ENABLED', 'NPC_DRUNK_DRINKS', 'NPC_DRUNK_WINDOW_HOURS',
        'NPC_DRUNK_DURATION_HOURS', 'NPC_DRUNK_VOICE', 'NPC_DRUNK_STUMBLE', 'VISION_BACKGROUND_PLACES', 'VISION_PLACES_PER_HOUR',
        'VISION_PLACES_PER_SESSION', 'VISION_PLACE_REFRESH_HOURS', 'VISION_BACKGROUND_NPCS', 'VISION_NPC_REFRESH_HOURS', 'ACTION_USE_PIPVISION',
        'PIPVISION_KEEP_PICTURES', 'PIPVISION_GALLERY_MAX_MB', 'PORTRAIT_APPEARANCE_MODE', 'PORTRAIT_APPEARANCE_PER_HOUR', 'WORLDKNOWLEDGE_UPDATES_ENABLED',
        'WORLDKNOWLEDGE_GAMEPLAY_NPC_LEARNS', 'WORLDKNOWLEDGE_GAMEPLAY_NPC_TRACKED', 'WORLDKNOWLEDGE_GAMEPLAY_LORE_ENABLED',
        'WORLDKNOWLEDGE_GAMEPLAY_LORE_PER_LINE', 'WORLDKNOWLEDGE_GAMEPLAY_BOOKS_ENABLED', 'WORLDKNOWLEDGE_GAMEPLAY_BOOKS_TOPICS_PER_BOOK',
        'WORLDKNOWLEDGE_GAMEPLAY_FOLLOWERS_ENABLED', 'WORLDKNOWLEDGE_GAMEPLAY_KNOWS_ENABLED', 'WORLDKNOWLEDGE_GAMEPLAY_KNOWS_TALK_DAYS',
        'WORLDKNOWLEDGE_GAMEPLAY_KNOWS_PARTY_DAYS', 'WORLDKNOWLEDGE_GAMEPLAY_KNOWS_RELATIONSHIP_AFFINITY', 'WORLDKNOWLEDGE_GAMEPLAY_FACTS_DEATHS',
        'WORLDKNOWLEDGE_GAMEPLAY_FACTS_MURDER', 'WORLDKNOWLEDGE_GAMEPLAY_FACTS_ASSAULT', 'WORLDKNOWLEDGE_GAMEPLAY_FACTS_THEFT',
        'WORLDKNOWLEDGE_GAMEPLAY_FACTS_PICKPOCKET', 'WORLDKNOWLEDGE_GAMEPLAY_BGL_ENABLED', 'WORLDKNOWLEDGE_GAMEPLAY_KNOWS_BGL_COUNTS',
        'WORLDKNOWLEDGE_GAMEPLAY_BGL_FACTS', 'WORLDKNOWLEDGE_GAMEPLAY_BGL_LETTERS', 'WORLDKNOWLEDGE_RUMORS_ENABLED',
        'WORLDKNOWLEDGE_RUMORS_REGION_DAYS', 'WORLDKNOWLEDGE_RUMORS_NEIGHBOUR_DAYS', 'WORLDKNOWLEDGE_RUMORS_COMMON_DAYS',
        'WORLDKNOWLEDGE_RUMORS_LEGENDARY_LORE', 'WORLDKNOWLEDGE_RUMORS_THRESHOLD_NOTABLE', 'WORLDKNOWLEDGE_RUMORS_THRESHOLD_MAJOR',
        'WORLDKNOWLEDGE_RUMORS_THRESHOLD_LEGENDARY', 'WORLDKNOWLEDGE_RUMORS_POINTS_DEATH', 'WORLDKNOWLEDGE_RUMORS_POINTS_MURDER',
        'WORLDKNOWLEDGE_RUMORS_POINTS_CRIME', 'WORLDKNOWLEDGE_RUMORS_POINTS_ASSAULT', 'WORLDKNOWLEDGE_RUMORS_POINTS_CLEARED',
        'WORLDKNOWLEDGE_RUMORS_POINTS_FEAT', 'WORLDKNOWLEDGE_RUMORS_POINTS_RUMOR', 'WORLDKNOWLEDGE_RUMORS_POINTS_PROFILED',
        'WORLDKNOWLEDGE_RUMORS_POINTS_FOLLOWER', 'WORLDKNOWLEDGE_RUMORS_POINTS_SETTLEMENT', 'WORLDKNOWLEDGE_RUMORS_POINTS_CROWD',
        'WORLDKNOWLEDGE_RUMORS_CROWD_SIZE', 'WORLDKNOWLEDGE_RUMORS_POINTS_GROUP', 'WORLDKNOWLEDGE_RUMORS_POINTS_EXTRA_DEATH',
        'WORLDKNOWLEDGE_RUMORS_REACH_MINOR', 'WORLDKNOWLEDGE_RUMORS_REACH_NOTABLE', 'WORLDKNOWLEDGE_RUMORS_REACH_MAJOR',
        'WORLDKNOWLEDGE_RUMORS_REACH_LEGENDARY',
        'WORLDKNOWLEDGE_GAMEPLAY_PLACES_DISCOVERED', 'WORLDKNOWLEDGE_GAMEPLAY_KNOWS_MAX_NAMES', 'WORLDKNOWLEDGE_GAMEPLAY_FACTS_PLACE_ARTICLES',
        'WORLDKNOWLEDGE_GAMEPLAY_FACTS_MAX_PER_DAY', 'WORLDKNOWLEDGE_RUMORS_FACTION_DAYS', 'WORLDKNOWLEDGE_RUMORS_POINTS_FIGHT',
        'WORLDKNOWLEDGE_RUMORS_POINTS_FAMOUS', 'WORLDKNOWLEDGE_RUMORS_POINTS_WITNESSED',
    ];
    // CHIM 4's default stars in its order. CHIM's one background vision switch is two here, places and NPCs. Two of its stars
    // are left out: Auto Chat has no on/off setting here, and Filler Lines do not play in the clients.
    private const DEFAULTS = [
        self::CHAT_MODE, 'REPLY_LANGUAGE', 'PLAYER_TTS', 'PLAYER_VOICE_ID', 'PLAYER_RESPEECH', 'PLAYER_MENU_VOICE',
        'NARRATOR_INLINE_NARRATION_MODE', 'RECHAT_P', 'RECHAT_H', 'CONVERSATIONS_BACKGROUND', 'RPG_COMMENTS_MAX_PER_10_MINUTES',
        'RPG_COMMENTS_COMPANION_CHANCE', 'BORED_EVENT', 'SPEECH_OPEN_MIC', 'SPEECH_OPEN_MIC_NPC_POLICY',
        'SPEECH_OPEN_MIC_COMBAT_PAUSE', 'VISION_BACKGROUND_PLACES', 'VISION_BACKGROUND_NPCS',
    ];
    // The Chat Mode card is starred like a setting but saves through its own endpoint.
    private const CHAT_MODE = 'CHAT_MODE';
    // Rows of the Settings page that save through the Narrator or the default profile. settings.js starKey() makes the same IDs.
    // The PLAYER_ rows are edited on the Player page only, so Common links to them.
    private const PAGE_ROWS = [
        'NARRATOR_INLINE_NARRATION_MODE', 'NARRATOR_REMOVE_ASTERISKS_FROM_NPC_OUTPUT', 'NARRATOR_PRESERVE_ASTERISKS_IN_CONTEXT',
        'NARRATOR_REMOVE_ASTERISKS_FROM_PLAYER_INPUT', 'NARRATOR_REMOVE_PLAYER_AUTOCHAT_ASTERISKS', 'DEFAULT_PROFILE_VOICE',
        'PLAYER_TTS', 'PLAYER_VOICE_ID', 'PLAYER_RESPEECH', 'PLAYER_MENU_VOICE',
    ];
    private readonly array $eligible;

    /** Search only the global editor's keys. Never send definitions, defaults or saved preferences. */
    public static function searchLabels(): array {
        $definitions = ConfigManager::declaredDefinitions();
        $labels = [];
        foreach (self::CATALOG as $key) {
            if (($definitions[$key]['readonly'] ?? true) === false
                && ($key !== 'PROMPT_CONTEXT_OPTIONS' || array_filter(synthGetPromptContextOptionCatalog()))) {
                $labels[$key] = synthPrettySettingLabel($key);
            }
        }

        return $labels;
    }

    /** Intersect the page layout with this server's published, editable definitions. */
    public function __construct() {
        $definitions = ConfigManager::shared()->definitions();
        $eligible = array_values(array_filter(self::CATALOG,
            static fn (string $key): bool => ($definitions[$key]['readonly'] ?? true) === false));
        if (!$eligible) {
            throw new \RuntimeException('Settings catalog unavailable.');
        }
        $this->eligible = [self::CHAT_MODE, ...self::PAGE_ROWS, ...$eligible];
    }

    /** Reject duplicate JSON members as well as fields outside the three scalar inputs. */
    public static function parse(string $body): array {
        if (strlen($body) > 512 || substr_count($body, ',') !== 2 || !str_starts_with(ltrim($body), '{')) {
            throw new \InvalidArgumentException();
        }
        $input = json_decode($body, true, 3, JSON_THROW_ON_ERROR);
        if (count($input) !== 3 || !is_bool($input['favorite'] ?? null)
            || !is_string($input['key'] ?? null) || !is_string($input['expected'] ?? null)
            || !preg_match('/^[a-f0-9]{64}$/D', $input['expected'])) {
            throw new \InvalidArgumentException();
        }
        return $input;
    }

    /** Preserve unrecognized IDs during downgrades. Never repair corrupt storage on a click. */
    private function sequence(?array $row): array {
        if ($row === null) {
            return array_values(array_intersect(self::DEFAULTS, $this->eligible));
        }
        $raw = $row['config_value'];
        if (!is_string($raw) || strlen($raw) > 3840) {
            throw new \RuntimeException('Invalid favorite settings.');
        }
        $keys = $raw === '' ? [] : explode(',', $raw);
        if (count($keys) > 60 || array_unique($keys) !== $keys
            || preg_grep('/^[A-Z][A-Z0-9_]*(?:@[A-Z][A-Z0-9_]*)*$/D', $keys, PREG_GREP_INVERT)) {
            throw new \RuntimeException('Invalid favorite settings.');
        }
        return $keys;
    }

    /** Even a change followed by a revert invalidates earlier drafts. Never expose hidden IDs. */
    private function snapshot(?array $row): array {
        $keys = $this->sequence($row);
        $revision = hash('sha256', json_encode(['common.v1', $this->eligible, self::DEFAULTS, $row, $keys], JSON_THROW_ON_ERROR));
        return ['favorites' => array_values(array_intersect($keys, $this->eligible)), 'revision' => $revision];
    }

    /** An unopened preference needs no database write. */
    public function read(): array {
        return $this->snapshot(ConfigSetting::favorites());
    }

    /** Both surfaces compare against the full list before changing any membership. */
    private function edit(string $expected, \Closure $operation, bool $join = false): array {
        $row = ConfigSetting::changeFavorites(function (?array $row) use ($expected, $operation, $join): string {
            if (!hash_equals($this->snapshot($row)['revision'], $expected)) {
                throw new \DomainException();
            }
            $keys = $this->sequence($row);
            $next = $operation($keys);
            $value = implode(',', $next);
            if (count($next) > 60 || strlen($value) > 3840) {
                // Only the native adapter distinguishes capacity from a malformed command.
                throw $join ? new \LengthException() : new \InvalidArgumentException();
            }
            if ($next === $keys) {
                throw new \InvalidArgumentException();
            }
            return $value;
        }, $join);
        return $this->snapshot($row);
    }

    /** One confirmed web click appends or removes a single control. */
    public function set(string $expected, string $key, bool $favorite): array {
        if (!in_array($key, $this->eligible, true)) {
            throw new \InvalidArgumentException();
        }
        return $this->edit($expected, static function (array $keys) use ($key, $favorite): array {
            if (in_array($key, $keys, true) === $favorite) {
                throw new \InvalidArgumentException();
            }
            return $favorite ? [...$keys, $key] : array_values(array_diff($keys, [$key]));
        });
    }

    /** Position digits follow the existing switch order. This internal snapshot grants no editing authority. */
    public function flat(): array {
        return self::project($this->read());
    }

    /** Never pass the rest of the dashboard list to the game. */
    private static function project(array $snapshot): array {
        $positions = array_flip(NativeGlobals::KEYS);
        $digits = '';
        foreach ($snapshot['favorites'] as $key) {
            if (isset($positions[$key])) {
                $digits .= (string) ($positions[$key] + 1);
            }
        }
        return ['favorites' => $digits, 'revision' => $snapshot['revision']];
    }

    /** Requires the native owner's transaction. Keep web entries in place and append re-starred switches last. */
    public function setFlat(string $expected, string $retain, string $append): array {
        $digits = $retain . $append;
        if (!preg_match('/^[1-8]{0,8}$/D', $digits) || count(array_unique(str_split($digits))) !== strlen($digits)
            || array_diff(NativeGlobals::KEYS, $this->eligible)) {
            throw new \InvalidArgumentException();
        }
        $snapshot = $this->edit($expected, static function (array $keys) use ($retain, $append): array {
            $next = [];
            $kept = '';
            foreach ($keys as $key) {
                $index = array_search($key, NativeGlobals::KEYS, true);
                if ($index === false) {
                    $next[] = $key;
                } elseif (str_contains($retain, (string) ($index + 1))) {
                    $kept .= (string) ($index + 1);
                    $next[] = $key;
                }
            }
            // Retained positions must be a subsequence of the original order.
            if ($kept !== $retain) {
                throw new \InvalidArgumentException();
            }
            foreach (str_split($append) as $digit) {
                $next[] = NativeGlobals::KEYS[(int) $digit - 1];
            }
            return $next;
        }, join: true);
        return self::project($snapshot);
    }

    /** Requires the native owner's transaction. Toggle one eligible key in place, preserving all other entries. */
    public function setKeyFlat(string $expected, string $key, bool $favorite): array {
        if (!in_array($key, $this->eligible, true)) {
            throw new \InvalidArgumentException();
        }
        return $this->edit($expected, static function (array $keys) use ($key, $favorite): array {
            if (in_array($key, $keys, true) === $favorite) {
                throw new \InvalidArgumentException();
            }
            return $favorite ? [...$keys, $key] : array_values(array_diff($keys, [$key]));
        }, join: true);
    }
}
