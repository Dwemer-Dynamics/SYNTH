/**
 * Global Settings (templates/settings.twig): the declared general settings grouped by category. Reads
 * GET /api/v1/edit/config/_schema (types, options, global-only) and GET /api/v1/edit/config (values), plus the LLM
 * connectors for the connector choices. Common stars save separately. Every setting value is a draft until Save All, which sends one
 * PATCH /api/v1/edit/config/{key} {value, expected_revision} per changed setting ({purpose: SynthUi.api.EDIT}); the server validates each
 * (ConfigManager::setEditable). A refused setting keeps its draft and says why. Categories switch in place, so drafts
 * survive; leaving the page with drafts asks first (SynthUi.guard).
 *
 * The layout below is CHIM 4's Settings sections (settings.js groupSections there) filled with SYNTH's settings, with
 * CHIM's controls (settings-controls.js): switches, segmented choices, sliders and steppers over the original field.
 * A setting the server does not declare is left out. Settings > Models also holds the Chat Modes editor
 * (/edit/chat-mode records, saved as they change, outside Save All; the Chat Mode in use leads Common, as in CHIM) and
 * the Voice, Vision And Music rows. NPC Voice there is the default profile's voice connector, saved with PATCH /edit/profile/1.
 *
 * Also here: Test Global Connectors (the plan and one test per connector from
 * ui/api/profile_connector_tests.php?scope=global, only when pressed) and a Browse picker beside each filter list
 * (GET ui/api/filter_candidates.php?field=), which adds the chosen values to the draft.
 */
// Reserve anchors against the entire layout before filtering unavailable or read-only keys.
const synthSettingsLayout = (() => {
    'use strict';
    const CONTEXT = 'PROMPT_CONTEXT_OPTIONS';
    const VOICE = 'Voice, Vision And Music';
    const NPC_VOICE = 'default-profile-voice';

    const chances = new Map([
        ['RPG_COMMENTS_CHANCE', 'How Often NPCs React To Events'],
        ['RPG_COMMENTS_COMPANION_CHANCE', 'After-Fight Comments'],
        ['RPG_COMMENTS_QUEST_CHANCE', 'Quest Comments'],
    ]);
    // Conversation sizes: 0 is no limit, and a limit starts at two.
    const SIZES = {values: ['0', '2', '3', '4', '5', '6'], more: true,
        names: {0: 'No Limit', 2: '2 NPCs', 3: '3 NPCs', 4: '4 NPCs', 5: '5 NPCs', 6: '6 NPCs'}};

    // Tile lists for settings that hold a list: [[stored values], name, help]. A tile that "keeps" its values is ticked while
    // the setting, a list of what NPCs do not remember, holds none of them.
    const RUMOR_SIZES = ['MINOR', 'NOTABLE', 'MAJOR', 'LEGENDARY'];
    // Cards of many short rows, shown up to four across as in CHIM.
    const COMPACT = ['Witnessed Facts', 'Learning From Background Life', 'Rumor Sizes', 'Rumor Scoring'];
    const REACH = {values: ['witnesses', 'region', 'neighbours', 'commonwealth'],
        names: {witnesses: 'Witnesses', region: 'Local Area', neighbours: 'Neighbouring Areas', commonwealth: 'All Of The Commonwealth'}};
    // `splits` opens an older, wider value into the tiles that replaced it (HistorySources).
    const EVENT_TILES = {keeps: true, more: 'Other Event Types', splits: {infoaction: ['npc_action', 'player_action', 'waiting']}, list: [
        [['backgroundchat'], 'Background Speech', 'NPCs hear background lines spoken near them.'],
        [['reading_event'], 'Books You Read', 'NPCs who saw you read a book know about it.'],
        [['quest_events', 'quest_observation'], 'Quest Progress', 'Followers who were with you know your quest objectives and results.'],
        [['player_event'], 'Party, Levels And Fights', 'NPCs know when someone joins or leaves you, you level up or a fight ends.'],
        [['npc_action'], 'NPC Actions', 'NPCs near them and your party know what NPCs did.'],
        [['player_action'], 'Your Actions', 'NPCs near you and your party know what you did.'],
        [['travel'], 'Places You Travel', 'Your party knows where you have been.'],
        [['waiting'], 'Waiting And Sleeping', 'NPCs know when you skipped time.'],
        [['bgl_thought'], 'Background Life Thoughts', 'NPCs remember thoughts they had while you were away.'],
        [['bgl_talk'], 'Background Life Talks', 'NPCs remember what they talked about with others while you were away.'],
        [['bgl_travel'], 'Background Life Trips', 'NPCs remember trips they took while you were away.'],
        [['bgl_diary'], 'Background Life Diary', 'NPCs remember diary entries they wrote while you were away.'],
        [['bgl_trade'], 'Background Life Trades', 'NPCs and merchants remember settled Background Life deals.'],
        [['editor_note'], 'Notes From The Editor', 'NPCs know the notes you gave them in their history.'],
        [['actor_equipment'], 'Gear Changes', 'NPCs notice when you or others change clothes or weapons.'],
        [['visual_result'], 'PipVision Pictures', 'NPCs remember what a PipVision picture showed.'],
    ]};
    const SMALL_EVENT_TILES = {keeps: true, list: [
        [['fast_travel'], 'Fast Travel', 'Your fast travels are recorded.'],
        [['location_discovered'], 'Places You Discover', 'NPCs know when you find a new place on the map.'],
        [['location_cleared'], 'Places You Clear', 'NPCs know which places you and your party cleared.'],
        [['crime_witnessed'], 'Crimes They See', 'Witnesses remember a theft, an attack or a murder.'],
        [['downed'], 'People Going Down', 'NPCs notice when someone falls badly hurt.'],
        [['item_picked_up'], 'Items You Pick Up', 'NPCs near you see what you take.'],
        [['container_exchange'], 'Items You Trade', 'A companion remembers what you gave it or took from it.'],
        [['items_crafted'], 'Items You Craft', 'NPCs see what you make at a workbench.'],
        [['items_harvested'], 'Plants You Gather', 'NPCs see what you pick.'],
        [['settlement_built'], 'What You Build', 'Settlers see what you add to a settlement.'],
        [['lock_picked'], 'Locks You Pick', 'NPCs near you notice a picked lock.'],
        [['terminal_hacked'], 'Terminals You Hack', 'NPCs near you notice a hacked terminal.'],
        [['object_activated'], 'Things You Use', 'NPCs see you use switches, buttons and levers.'],
        [['furniture_used'], 'Seats And Workbenches', 'NPCs notice who sits down or starts working.'],
        [['player_speech_challenge'], 'Persuasion Attempts', 'NPCs remember whether you talked someone round.'],
        [['player_magazine_read'], 'Magazines You Read', 'NPCs know which magazines you read.'],
        [['player_perk_gained'], 'Perks You Take', 'NPCs know what you got better at.'],
        [['player_addicted'], 'Addictions', 'NPCs notice when you get hooked on something.'],
        [['player_illness'], 'Illnesses', 'NPCs notice when you fall ill.'],
        [['mod_event'], 'Events From Other Mods', 'NPCs remember lines other mods report.'],
    ]};
    const PROFILE_TILES = {list: [
        [['personality'], 'Personality', 'How the NPC thinks and behaves.'],
        [['occupation'], 'Occupation', 'What the NPC does for a living.'],
        [['skills'], 'Skills', 'What the NPC is good at.'],
        [['speechstyle'], 'Speech Style', 'How the NPC talks.'],
        [['goals'], 'Goals', 'What the NPC wants.'],
    ]};

    // CHIM 4's sections, in CHIM's order: [category, [[section, icon, [[group title or '', note, [setting or
    // [setting, {min, max, values, unit, choices, more, confirm}]]]]]]]. A section is one card with its Jump To chip; its groups are
    // subheadings. `more: true` keeps a setting behind the section's More Settings button. `choices: [off, on]` shows a switch
    // as CHIM's two segments with those words. `under: key` folds a setting into Use A Different Model For… below that row.
    // `help` replaces the server's description. `tags`, `rules` and `control: 'chance'` pick a special editor (controlFor).
    // `pick: entity` offers that connector list for a plain ID setting. `tiles` shows a list setting as
    // tiles and `chips` a comma list as chips. CHIM sections SYNTH has no settings for are left out.
    const LAYOUT = {
        'global-connectors': [
            ['Model Scheduling', '🗓️', [['', 'Runs every task on one model. Combat and dialogue go first.', ['SINGLE_MODEL_MODE']]]],
            ['Chat', '💬', [['', '', ['CORE_CONNECTOR_CHAT_BACKUP', ['CHAT_BACKUP_AFTER_SECONDS', {unit: 'seconds', more: true}], 'CORE_CONNECTOR_DIRECTOR']]]],
            ['Background', '⚙️', [['', '', ['CORE_CONNECTOR_SMALL', ['CORE_CONNECTOR_PLAYER', {under: 'CORE_CONNECTOR_SMALL'}],
                ['CORE_CONNECTOR_AUTO_CHAT', {under: 'CORE_CONNECTOR_SMALL'}],
                'CORE_CONNECTOR_LARGE', ...['CORE_CONNECTOR_MEDIUMTERM', 'CORE_CONNECTOR_PROFILES', 'BGL_LIFE_CONNECTOR', 'CORE_CONNECTOR_DIARY',
                    'QUEST_DRAFTS_CONNECTOR', 'RELLLM_CONNECTOR', 'CORE_CONNECTOR_SUMMARY'].map(key => [key, {under: 'CORE_CONNECTOR_LARGE'}]),
                'CORE_CONNECTOR_DECISION', 'DECISIONS_ENABLED', ['CORE_CONNECTOR_TWO_STEP', {more: true}],
                ['JEV_ACTIONS_ENABLED', {under: 'CORE_CONNECTOR_TWO_STEP', more: true}], ['JEV_ACTION_TIMEOUT_MS', {min: 50, max: 750, under: 'CORE_CONNECTOR_TWO_STEP', more: true}],
                ['JEV_ACTION_MIN_CONFIDENCE', {under: 'CORE_CONNECTOR_TWO_STEP', more: true}], ['TWO_STEP_ACTIONS_ENABLED', {under: 'CORE_CONNECTOR_TWO_STEP', more: true}],
                ['TWO_STEP_ACTION_TIMEOUT_MS', {min: 500, max: 10000, under: 'CORE_CONNECTOR_TWO_STEP', more: true}],
                ...['ACTIONS_BACKUP_ALWAYS', 'ACTIONS_SHORT_CHOICES', 'SCENE_CLASSIFIER_ENABLED', 'CORE_CONNECTOR_SCENECLASSIFIER', 'SPEECH_TARGET_AI',
                    'CORE_CONNECTOR_SPEECH_TARGET', 'CORE_CONNECTOR_CONVERSATIONS', 'CORE_CONNECTOR_WORLDKNOWLEDGE_CUSTOM', 'CORE_CONNECTOR_QUEST_PROGRESS', 'SENTIMENTS_CONNECTOR_ID']
                    .map(key => [key, {under: 'CORE_CONNECTOR_TWO_STEP', more: true}])]]]],
            // CHIM's speech, voice, vision and music rows. The Player Voice link (voiceRows below) follows NPC Voice.
            [VOICE, '🎧', [['', '', [['GLOBAL_STT_CONNECTOR_ID', {pick: 'stt-connector'}], NPC_VOICE,
                ['GLOBAL_ITT_CONNECTOR_ID', {pick: 'itt-connector'}], 'MUSIC_CONNECTOR_ID']]]],
        ],
        'prompt-rechat': [
            ['NPC Conversations', '💬', [['', ['Follow-up rounds, follow-up chance, bored chatter and actions in follow-ups can also be set per profile on the ',
                ['Profiles', '/configuration', {tab: 'profiles'}], ' page.'], [['CONVERSATIONS_DELAY_SECONDS', {unit: 'seconds'}], ['CONVERSATIONS_NEARBY_VOLUME', {unit: 'percent'}],
                ['RECHAT_MODE', {values: ['tight', 'conversational', 'group', 'random']}], 'RECHAT_AI_PICKS', 'CONVERSATIONS_INTERRUPT', 'CONVERSATIONS_TALK_OVER',
                ['BORED_EVENT', {min: 0, max: 100, control: 'chance', unit: 'percent', help: 'Chance that an idle NPC starts a random conversation every few minutes.'}],
                ['RECHAT_P', {min: 0, max: 100, control: 'chance', unit: 'percent', help: 'Chance that an NPC carries on a conversation with a follow-up line.'}],
                ['RECHAT_H', {min: 0, max: 10, presets: [0, 2, 5, 10], help: 'How many times NPCs go back and forth before a conversation ends.'}],
                'CONVERSATIONS_BACKGROUND',
                ['CONVERSATIONS_NEARBY_SIZE', {...SIZES, help: 'Most NPCs in one conversation you are not part of.'}],
                ['CONVERSATIONS_YOUR_SIZE', {...SIZES, help: 'Most NPCs who can join in with follow-up lines after you speak.'}],
                ['GROUP_ORDER_COMMANDS', {more: true, help: 'Orders such as "Both of you, follow me" reach every companion nearby. Needs companion orders on in the game. Flat only.'}],
                ['GROUP_ORDER_LIMIT', {more: true}],
                ['GROUP_ORDER_WILLINGNESS', {more: true, help: 'Your decision model first lets each NPC accept, refuse or ask what you mean. Adds one model call to each group order.'}],
                ['CONVERSATIONS_LINE_GAP', {more: true, unit: 'seconds'}], ['CONVERSATIONS_TIMING_VARIATION', {more: true, unit: 'percent'}],
                ['CONVERSATIONS_OVERLAP_CHANCE', {more: true, control: 'chance', unit: 'percent'}], ['CONVERSATIONS_OVERLAP_MS', {more: true, unit: 'ms'}],
                ['CONVERSATIONS_VOICES', {more: true}],
                ['CONVERSATIONS_REPLIES_AT_ONCE', {values: ['1', '2'], more: true}],
                ['CONVERSATIONS_QUIET_SNEAKING', {more: true}],
                ['CONVERSATIONS_CANCEL_COMBAT', {more: true, names: {game: 'Game Setting', on: 'On', off: 'Off'}}], ['BORED_EVENT_SERVERSIDE', {more: true}], ['RECHAT_ALLOW_ACTIONS', {more: true}],
                ['ENFORCE_STRICT_RECHAT_RESPONSE', {more: true, help: 'Each follow-up answers the NPC who just spoke.'}]]]]],
            ['How NPCs Reply', '🗨️', [
                ['', '', [['REPLY_LANGUAGE', {names: {auto: 'Automatic', en: 'English', de: 'German', es: 'Spanish', fr: 'French', ja: 'Japanese', it: 'Italian',
                    pt: 'Portuguese', pl: 'Polish', ru: 'Russian', zh: 'Chinese (Mandarin)', ko: 'Korean'}}], 'REPLY_IN_VOICE_LANGUAGE', ['PRIVATE_THOUGHTS_ENABLED', {help: 'Each reply also keeps one short unspoken thought. Only that NPC reads it back later. Works with OpenAI JSON and OpenRouter JSON connectors.'}],
                    'FOLLOWER_PROFILE_ID', ['ACTIONS_FAMILY_LINES', {more: true}]]],
                ['Stage Directions', 'Stage directions in NPC replies. Your own speech is under Player Voice.', ['narrator:inline_narration_mode',
                    'narrator:remove_asterisks_from_npc_output', ['narrator:preserve_asterisks_in_context', {more: true}]]]]],
            ['Unprompted Speech', '📢', [
                ['', 'Lines NPCs say without being spoken to: after fights, while idle and about quests.', [
                    ['RPG_COMMENTS', {tags: true, help: 'Game events NPCs may react to when near you. An empty list stops event comments, unless a profile or NPC has its own list.'}],
                    ['RPG_COMMENTS_CHANCE', {help: 'Percent chance that an NPC comments on an event in the list.'}],
                    ['RPG_COMMENTS_RULES', {rules: true, more: true}], ['RPG_COMMENTS_NPC_WAIT_SECONDS', {unit: 'seconds', more: true}],
                    ['RPG_COMMENTS_MIN_GAP_SECONDS', {unit: 'seconds'}], ['RPG_COMMENTS_MAX_PER_10_MINUTES', {unit: 'lines'}],
                    ['RPG_COMMENTS_COMPANION_CHANCE', {help: 'Chance that a companion makes a remark after a fight.'}],
                    ['RPG_COMMENTS_PARTY_CHANCE', {control: 'chance', unit: 'percent', help: 'Chance that a companion remarks when someone joins or leaves the party. Needs Party Changes in the event list. Each remark is one model call. Flat only.'}],
                    ['RPG_COMMENTS_OVERHEARD_CHANCE', {control: 'chance', unit: 'percent', help: 'Chance that a companion remarks on two NPCs you both overheard. Needs Overheard Conversation in the event list. Each remark is one model call. Flat only.'}],
                    ['COMBAT_BARK_COOLDOWN', {unit: 'seconds', min: 30, more: true}],
                    ['RPG_COMMENTS_QUEST_CHANCE', {help: 'Chance that an NPC you told about a quest comments when it moves on. Needs Quest Progress in the event list.'}],
                    ['RPG_COMMENTS_QUEST_WAIT_SECONDS', {unit: 'seconds', more: true}]]],
                ['Books', 'What companions say while a book is read aloud.', ['READING_COMMENTS', ['READING_COMMENT_EVERY', {more: true}]]]]],
            ['NPC Voice', '🔊', [
                ['', '', ['TTS_VOICE_SOUNDS']],
                ['Pronunciation', ['Words NPC voices say differently are on the ', ['Pronunciations', '/tts-studio/pronunciations'],
                    ' page. Subtitles keep the written word.'], ['TTS_BUILTIN_PRONUNCIATIONS']],
                ['Silent NPC Lines', '', ['SILENT_LINES_VOICE', ['SILENT_LINES_SCOPE', {more: true,
                    names: {menu: 'Dialogue Menu Replies', menu_and_scenes: 'Dialogue Menu Replies And Scenes'}}],
                    ['SILENT_LINES_WAIT', {unit: 'ms', more: true}], ['SILENT_LINES_HOLD_CHOICE', {more: true}]]]]],
            ['Player Voice', '🎙️', [
                ['Speech Input', '', [['SPEECH_ECHO_GUARD', {more: true}], ['SPEECH_FILLER_FILTER', {more: true}]]],
                ['Open Mic', '', [['SPEECH_OPEN_MIC', {names: {game: 'Game Setting', on: 'On', off: 'Off'}}],
                    ['SPEECH_OPEN_MIC_NPC_POLICY', {values: ['ignore', 'interrupt'],
                        names: {ignore: 'Ignore My Voice While NPCs Speak', interrupt: 'Interrupt NPCs When I Speak'}}],
                    'SPEECH_OPEN_MIC_COMBAT_PAUSE', ['SPEECH_OPEN_MIC_END_DELAY', {unit: 'ms', more: true, presets: [500, 1000, 1500, 2000]}],
                    ['SPEECH_OPEN_MIC_MIN_SPEECH', {unit: 'ms', more: true, presets: [250, 500, 1000, 1500]}], ['SPEECH_OPEN_MIC_SENSITIVITY', {more: true}],
                    ['SPEECH_OPEN_MIC_PER_MINUTE', {more: true, presets: [1, 21, 40, 60]}]]],
                ['Player Speech', '', ['narrator:remove_player_autochat_asterisks', ['narrator:remove_asterisks_from_player_input', {wide: true}]]]]],
            // A bard is a musician NPC (Music/MusicianResolver): Magnolia, RedEye, or one whose biography, occupation or tags say so.
            ['Music And Musicians', '🎵', [['Musicians', '', ['MUSIC_RESTRICT', 'MUSIC_AUTONOMOUS', 'MUSIC_MEMORIES', 'MUSIC_CACHE',
                ['MUSIC_COOLDOWN', {min: 0, max: 86400, unit: 'seconds'}], ['MUSIC_DAILY_LIMIT', {min: 0, max: 1000}]]]]],
        ],
        'context-knowledge': [
            ['Prompt Sections', '🧩', [
                ['', 'Choose what NPC dialogue prompts show, omit or group.', [CONTEXT, ['FIRST_MEETING_EXCHANGES', {unit: 'exchanges'}]]],
                ['Reply Instructions', 'Guidance and answer rules sent with every reply.', ['PROMPT_HEAD', ['EMOTEMOODS', {chips: true}],
                    ['PROMPT_HEAD_MARKDOWN_ENABLED', {more: true}]]]]],
            ['History', '📜', [
                ['Conversation History', '', [['CONTEXT_HISTORY', {presets: [1, 67, 134, 200]}], ['CONTEXT_HISTORY_MAX_TOKENS', {unit: 'tokens'}],
                    ['COMPACT_NPC_CONTEXT_HISTORY', {choices: ['Line By Line', 'Compact Story']}], 'PROMPT_TIMESTAMP', 'PROMPT_TIMESTAMP_EXACT',
                    ['CLEAN_CONTEXT_FOCUS_CHAT_HISTORY', {more: true}], ['GAME_START_DATE', {date: true, more: true}]]],
                ['Events NPCs Learn About', 'Which game events NPCs see in their history.', ['HIDE_AMBIENT_COMBAT', ['EVENT_TYPE_FILTER', {tiles: EVENT_TILES}]]],
                ['Small Gameplay Events', '', ['SMALL_GAMEPLAY_EVENTS', ['WORLD_EVENTS_IGNORED', {tiles: SMALL_EVENT_TILES}], ['PICKUP_MIN_CAPS', {unit: 'caps'}], 'PLAYER_CONSUME_HISTORY',
                    ['PLAYER_CONSUME_REPEAT_SECONDS', {unit: 'seconds'}], ['HARVEST_REPEAT_SECONDS', {unit: 'seconds'}]]],
                ['Save Loading', 'What happens to memories when you load an older save.', ['NEVER_CLEAR_RELATIONSHIP_DATA', ['SAVE_ROLLBACK_PROMPT_DAYS', {unit: 'days'}],
                    ['SAVED_TIMELINES_KEPT', {unit: 'timelines', more: true}]]]]],
            ['Scene', '🏞️', [
                ['Items', '', ['GROUND_ITEMS_DESCRIPTIONS_ONLY', 'INVENTORY_ITEMS_DESCRIPTIONS_ONLY', 'SHORTER_NEARBY_ITEM_LIST', 'ITEM_AUTO_DESCRIPTIONS_ENABLED',
                    ['ITEM_AUTO_DESCRIPTIONS_PER_HOUR', {min: 1, max: 120}], ['ITEM_BLACKLIST', {more: true}]]],
                ['Places', '', ['LOCATION_VICINITY', ['LOCATION_BESIDE_METRES', {unit: 'metres'}], ['LOCATION_NEAR_METRES', {unit: 'metres'}], 'NPC_GO_TO_DISCOVERED',
                    ['LOCATION_BLACKLIST', {more: true}]]],
                ['NPC Perception', '', ['NPC_PERCEPTION_ENABLED', ['NPC_PERCEPTION_MAX_AGE_SECONDS', {unit: 'seconds'}], 'NPC_PERCEPTION_REMEMBER', 'POWER_AWARENESS_ENABLED',
                    'CONDITION_CONTEXT_ENABLED', ['VISUAL_CONTEXT_SCENE_TTL_MINUTES', {unit: 'minutes', more: true}],
                    ['VISUAL_CONTEXT_PROMPT_MAX_CHARS', {unit: 'characters', more: true}],
                    ['NPC_VIEW_PICTURE_MODE', {more: true, names: {off: 'Off', shared: 'Shared View'},
                        help: 'Shared View takes a picture only when you stand beside the NPC and look the same way. Each picture is a paid vision call.'}],
                    ['NPC_VIEW_PICTURE_COOLDOWN_MINUTES', {min: 1, max: 1440, unit: 'minutes', more: true, help: "Least game time before the same NPC's view picture is taken again."}],
                    ['NPC_VIEW_PICTURES_PER_HOUR', {min: 1, max: 120, more: true, help: 'Most NPC view pictures per real hour, across all NPCs.'}]]]]],
            ['Memory', '🧠', [
                ['Memory Summaries', '', ['FEATURES@MEMORY_EMBEDDING@AUTO_CREATE_SUMMARYS', 'FEATURES@MEMORY_EMBEDDING@AUTO_CREATE_SUMMARY_INTERVAL',
                    'MIDDLE_TERM_MEMORY_ENABLED', ['MIDDLE_TERM_MEMORY_MIN_MEMORIES', {unit: 'memories'}],
                    ['FEATURES@MEMORY_EMBEDDING@AUTO_CREATE_SUMMARY_MIN_EVENTS', {unit: 'events', more: true}]]],
                ['Memory In Replies', '', ['FEATURES@MEMORY_EMBEDDING@ENABLED', 'MEMORY_RECALL_LIMIT', ['BRIDGING_MEMORIES', {unit: 'memories', more: true}],
                    'SHORT_TERM_MEMORY_IN_COMPACT_CHAT', 'SHORT_TERM_MEMORY_SCENES']],
                ['MiniMe', 'A small local helper that finds memories by meaning.', ['FEATURES@MEMORY_EMBEDDING@USE_TEXT2VEC',
                    ['FEATURES@MEMORY_EMBEDDING@TXTAI_URL', {more: true}]]]]],
            ['Lore In Replies', '📚', [['', 'Lore articles and rumors added to each reply.', [['WORLDKNOWLEDGE_AMOUNT', {values: ['1', '2', '3']}],
                ['WORLDKNOWLEDGE_RESULT_LIMIT', {values: ['1', '2', '3', '4', '5']}], 'LOCATION_WORLDKNOWLEDGE', 'RACE_WORLDKNOWLEDGE', 'FACTION_WORLDKNOWLEDGE',
                'WORLDKNOWLEDGE_RUMORS_IN_PROMPT', ['WORLDKNOWLEDGE_RUMORS_MAX_AGE_DAYS', {unit: 'days'}]]]]],
            ['Characters Over Time', '⏳', [
                ['Relationships', '', ['RELATIONSHIP_SYSTEM_ENABLED', ['RELATIONSHIPS_UPDATE_CHANCE', {control: 'chance', unit: 'percent'}], 'AUTHORED_RELATIONSHIPS_ENABLED',
                    'SENTIMENTS_ENABLED', ['SENTIMENTS_REACTION_STRENGTH', {more: true}], ['SENTIMENTS_MIN_REACTION', {more: true}],
                    ['SENTIMENTS_FADE_DAYS', {unit: 'days', more: true}], ['SENTIMENTS_PROMPT_MIN_FEELING', {unit: 'points', more: true}],
                    ['SENTIMENTS_PROMPT_FEELINGS', {more: true}], ['SENTIMENTS_EVALUATIONS_PER_PASS', {more: true}],
                    ['SENTIMENTS_REQUESTS_PER_HOUR', {more: true}],
                    ['SENTIMENTS_BACKFILL', {more: true, names: {all: 'Whole History', days: 'Last Days', now: 'From Now On'}}],
                    ['SENTIMENTS_BACKFILL_DAYS', {unit: 'days', more: true}]]],
                ['Dynamic Profiles', '', ['DYNAMIC_PROFILE', ['DYNAMIC_PROFILE_MIN_EVENTS', {unit: 'events', more: true}],
                    ['DYNAMIC_PROFILE_SKIP_BELOW_EVENTS', {unit: 'events', more: true}], ['CONTEXT_HISTORY_DYNAMIC_PROFILE', {unit: 'events'}],
                    ['DYNAMIC_PROFILE_MAX_TOKENS', {unit: 'tokens', more: true}], ['DYNAMIC_PROFILE_INTERVAL_HOURS', {unit: 'game hours', more: true}],
                    ['DYNAMIC_PROFILE_FIELDS', {tiles: PROFILE_TILES}],
                    'AUTO_LOCK_PROFILE', 'AUTOFILL_CUSTOM_PROFILES', ['AUTOFILL_CUSTOM_PROFILES_TRIGGER', {min: 10, max: 100}], 'NPC_HYPNOSIS_ENABLED']],
                ['First Biographies', '', ['BIOGRAPHY_AUTOFILL_ENABLED', ['BIOGRAPHY_AUTOFILL_MIN_LINES', {min: 10, max: 100}]]],
                ['NPC Diaries', ['The writing prompt is in the ', ['Prompts Manager', '/configuration', {tab: 'prompts'}], '. Allow each NPC on the ',
                    ['NPCs', '/configuration', {tab: 'npcs'}], ' page. A ', ['profile', '/configuration', {tab: 'profiles'}], ' can choose for itself. Your own diary is on the ',
                    ['Player', '/configuration', {tab: 'player'}], ' page.'], ['AUTO_DIARY_ENABLED', 'AUTO_DIARY_WAIT_ENABLED', 'AUTO_DIARY_NEARBY_ENABLED',
                    ['DIARY_COOLDOWN', {unit: 'seconds'}], ['DIARY_HISTORY_EVENTS', {min: 5, max: 60, unit: 'events'}],
                    'PHYSICAL_DIARIES_ENABLED', ['CONTEXT_HISTORY_DIARY', {max: 200, unit: 'events', more: true}]]]]],
        ],
        'world': [
            ['Background Life', '🏘️', [
                ['', 'Times on this card are game hours. Position reads and the request limit use real time.', [['BGL_ENABLED', {help: 'Keeps a list of NPCs that live their own day and tracks where they are. No AI requests. Flat only. Off keeps the list and pauses it.'}],
                    ['BGL_AUTO_ENROLL', {help: 'Companions and NPCs you talk to often are added automatically. An NPC you removed is not added back.'}],
                    'BGL_MAP_REVEAL_ALL', ['BGL_AUTO_ENROLL_MIN_LINES', {min: 3, max: 200, unit: 'replies', help: 'Replies an NPC gives you in this playthrough before it is added. Companions are added at once.'}],
                    ['BGL_AUTO_DRIVE', {help: 'Experimental. SYNTH can send NPCs it added to places you have discovered, while you are elsewhere. This can break quests and other mods that move NPCs. Each NPC\'s own setting wins. Needs Allow Drive Control. Flat only.',
                        confirm: 'Let SYNTH move added NPCs?\n\nSYNTH can move NPCs and interrupt other mods. NPCs may leave the places you expect. Make a separate save before you turn this on.'}],
                    ['BGL_AUTO_DRIVE_MIN_LINES', {min: 3, max: 200, unit: 'replies', help: 'Replies an NPC gives you before SYNTH may move it. It must also be added first.'}],
                    ['BGL_LIFE_ENABLED', {help: 'Listed NPCs think, write diaries and choose what to do while you are elsewhere. Each request is a model call. Off pauses it.'}],
                    ['BGL_LIFE_PERIOD_HOURS', {min: 2, max: 72, presets: [2, 25, 48, 72], unit: 'hours', help: 'Game hours between two runs of a Standard NPC. Daily NPCs run once a game day.'}],
                    ['BGL_LIFE_CALLS_PER_HOUR', {min: 1, max: 120, help: 'Most Background Life model calls per real hour, all playthroughs together.'}],
                    ['BGL_ENCOUNTERS', {help: 'Records when two listed NPCs are in the same place, or one comes near you. Both remember it. No AI requests. Flat only.'}],
                    ['BGL_CONVERSATIONS', {help: 'Two NPCs that met hold a short talk off screen, which both remember. One model call each. Needs NPCs Meet Each Other and Background Life AI.'}],
                    ['BGL_DRIVE', {help: 'NPCs set to Drive choose one thing to do in each run: work, trade, travel, visit or rest. Uses the same model call.'}],
                    ['BGL_ROSTER_MAX', {min: 1, max: 50, unit: 'NPCs', more: true, help: 'Most Background Life NPCs in one playthrough.'}],
                    ['BGL_TRACK_MINUTES', {min: 1, max: 60, unit: 'minutes', more: true, help: 'Real minutes between two position reads of one NPC while the game runs.'}],
                    ['BGL_CONVERSATIONS_PER_DAY', {min: 1, max: 10, more: true, help: 'Most talks between Background Life NPCs in one game day.'}],
                    ['BGL_LIFE_NPCS_PER_RUN', {min: 1, max: 10, unit: 'NPCs', more: true, help: 'Most NPCs that think in one run. The others wait for the next.'}],
                    ['BGL_HISTORY_TRAVEL', {more: true}], ['BGL_HISTORY_DIARY', {more: true}], ['BGL_HISTORY_TRADE', {more: true}]]],
                // CHIM 4's bgl.schedule, bgl.control, bgl.relation, bgl.economy, bgl.job, bgl.job_item and bgl.home. CHIM's Real economy is left out: moving caps and goods between unloaded NPCs is not verified in Fallout 4.
                ['Background Life NPC Defaults', 'Defaults for every Background Life NPC; an NPC can set its own. Per-NPC Combat Encounter rules (all off by default) are set individually in the NPCs Editor.', ['BGL_NPC_SCHEDULE',
                    'BGL_NPC_CONTROL', 'BGL_NPC_RELATION', ['BGL_ECONOMY', {choices: ['Off', 'Simulate'], help: 'Off: no trading. Simulate: NPCs set to Drive work and trade caps off screen. Nothing changes in your game. Needs Allow Drive Control.'}],
                    ['BGL_NPC_JOB', {help: 'The job an NPC works at. It sets what a work shift earns. Needs Allow Drive Control and Economy.'}],
                    ['BGL_NPC_JOB_ITEM', {help: 'What a farmer or scavenger brings back. Caps: the shift earns caps instead.'}],
                    ['BGL_NPC_HOME', {help: 'Where an NPC set to Drive calls home, by place name. An NPC with its own sleeping place uses that.'}],
                    ['BGL_MAX_AWAKE_HOURS', {min: 0, max: 72, unit: 'hours', help: 'Game hours an NPC set to Drive may stay awake. After that it only rests or goes home. 0 is no limit.'}]]],
                ['Background Life Trade', '', [['BGL_SALE_PRICE', {more: true, help: 'Share of an item\'s worth an NPC gets when selling. 0.5 is half.'}],
                    ['BGL_PURCHASE_PRICE', {more: true, help: 'Times an item\'s worth an NPC pays when buying from a merchant.'}], ['BGL_CAPS_MAX', {min: 100, max: 20000, unit: 'caps', more: true}],
                    ['BGL_TRADES_PER_DAY', {min: 1, max: 10, more: true, help: 'Most work shifts, sales and purchases one NPC may make in a game day.'}],
                    ['BGL_TRADE_MAX_CAPS', {min: 10, max: 2000, unit: 'caps', more: true, help: 'Most caps one sale or purchase may be worth. Bigger ones are refused.'}],
                    ['BGL_TRADE_BUDGET_CAPS', {min: 100, max: 20000, unit: 'caps', more: true, help: 'Most caps of sales and purchases one NPC may make in 24 game hours.'}],
                    ['BGL_SUSPEND_NET_CAPS', {min: 50, max: 20000, unit: 'caps', more: true, help: 'If an NPC would gain or lose more than this in 24 game hours, its trading stops for a day.'}]]]]],
            ['Letters And Plans', '✉️', [
                ['Letters', '', [['BGL_LIFE_LETTERS', {help: 'Companions may write to you, at most once every three game days, and NPCs answer the letters you send. Needs Background Life AI. Delivery is flat only.'}],
                    ['BGL_COURIER_FEE', {min: 0, max: 10000, unit: 'caps', help: 'Caps the courier takes from you for each letter you send. The game asks you first. 0 is free. Flat only.'}],
                    ['BGL_LETTER_TRAVEL_HOURS', {min: 0, max: 72, unit: 'hours', help: 'Game hours a letter travels before it arrives.'}],
                    ['BGL_LETTERS_PER_DAY', {min: 0, max: 100, unit: 'letters'}],
                    ['BGL_LETTER_ROUTES', {more: true, help: 'Your letters take longer when the NPC is far away, up to 72 game hours. Flat only.'}],
                    ['BGL_COURIER_WAIT_SECONDS', {min: 30, max: 3600, unit: 'seconds', more: true, help: 'Real seconds the courier may take to reach you. After that your letter is sent anyway, free.'}]]],
                ['NPC Plans', '', ['NPC_ROUTINES_IN_CONVERSATION',
                    ['NPC_ROUTINES_BACKGROUND', {help: 'NPCs set to Drive may change their own sleep and work hours while you are away. Uses the same model call.'}], 'NPC_ROUTINES_CHANGE_YOURS', ['NPC_ROUTINES_NOTICES', {help: 'Shows a notice in game when an NPC changes a routine. Flat only.'}], 'NPC_MEETINGS_ENABLED']]]],
            // CHIM's Live mode and its three rows are left out: no safe way to run a game quest line in Fallout 4 is known.
            ['Quests', '🗺️', [['', ['AI quests. The quests themselves are on the ', ['AI Quests', '/', {section: 'roleplay', tab: 'questgen'}], ' page.'], [
                ['QUEST_AUTHORED_ENABLED', {help: 'Runs the AI quests you activated. Off pauses them; nothing is deleted.'}],
                ['QUEST_AUTHORED_PROGRESSION_ENABLED', {help: 'Conversation moves an active AI quest to its next step. One decision call for each reply that could count.'}],
                ['QUEST_AUTHORED_PLAYER_ONLY', {help: 'Only your lines can move a quest forward. Off lets an NPC deliver a quest step.'}],
                ['QUEST_AUTHORED_REWARDS_ENABLED', {help: 'NPCs hand over the caps or item a finished step promises, from their own inventory.'}],
                ['QUEST_AUTHORED_NOTICES', {help: 'Shows a notice in game when an AI quest starts, moves on or ends. Flat only.'}], 'QUEST_COMPANION_MEMORY',
                ['QUEST_DRAFTS_ENABLED', {help: 'The AI drafts new quests for you to review. Uses your quest writing model, one call per click.'}],
                ['QUEST_SHADOW_DECIDE_ENABLED', {choices: ['Off', 'Watch only'], help: 'Watch only logs which game quest a conversation moved on. SYNTH never runs game quest lines. One decision call per answer.'}]]]]],
            ['Interact', '✋', [['Interact Option', '', ['INTERACT_ENABLED', 'INTERACT_FREETEXT',
                ['INTERACT_MAX_RANGE', {min: 0, max: 8192, unit: 'game units', more: true, help: "How far away an NPC may be for Interact to work. 0 uses the dialogue wheel's own reach."}],
                ['INTERACT_MAX_STEPS', {min: 1, max: 5, more: true, help: 'Most effects one Interact recipe may have. A recipe with more is not offered to the NPC.'}],
                ['INTERACT_NPC_REACTION', {help: 'The NPC answers the action you describe. Off, the NPC only remembers it, and Interact recipes do not run.'}],
                ['INTERACT_RATE_PER_MINUTE', {min: 1, max: 30, more: true}]]]]],
            ['Drunk NPCs', '🍺', [['', 'Hours on this card are game hours.', [
                ['NPC_DRUNK_ENABLED', {help: 'NPCs who drink too much alcohol talk and act drunk for a while.'}],
                ['NPC_DRUNK_DRINKS', {min: 1, max: 20, help: 'Alcoholic drinks within the window that make an NPC drunk.'}],
                ['NPC_DRUNK_WINDOW_HOURS', {min: 1, max: 24, unit: 'hours', help: 'Game hours in which those drinks must be taken.'}],
                ['NPC_DRUNK_DURATION_HOURS', {min: 1, max: 24, unit: 'hours', help: 'Game hours an NPC stays drunk after its last drink.'}],
                ['NPC_DRUNK_VOICE', {help: 'Drunk NPCs speak slower, with a swaying voice. Needs a voice service that supports audio filters.'}],
                ['NPC_DRUNK_STUMBLE', {help: 'Drunk NPCs near you sometimes sway on their feet. Also needs Stumbles under Speech in SYNTH.ini. Flat only.'}]]]]],
            // CHIM's item pictures are left out: Fallout 4 has no verified way to draw one item alone.
            ['Vision', '👁️', [
                ['Background Vision', 'Limits and refresh times on this card are real hours, not game hours.', [
                    ['VISION_BACKGROUND_PLACES', {help: 'Describes each new place you settle in from one picture without the HUD. One vision call per place. Flat only.'}],
                    ['VISION_BACKGROUND_NPCS', {help: 'Describes how each NPC you have met looks from one picture without the HUD, while you stand still. At most one every two minutes. One vision call per NPC. Flat only.'}],
                    ['VISION_PLACES_PER_HOUR', {min: 0, max: 60, presets: [1, 21, 40, 60], help: 'Most background descriptions per real hour, places and NPCs together. 0 is no limit for places and 60 for NPCs. A place or NPC over the limit waits for a later game session.'}],
                    ['VISION_PLACES_PER_SESSION', {min: 0, max: 500, presets: [1, 167, 334, 500], help: 'Most NPCs and places described in one game session. 0 is no limit.'}],
                    ['VISION_NPC_REFRESH_HOURS', {min: 0, max: 720, presets: [1, 241, 480, 720], unit: 'hours', help: "Real hours before an NPC's look is described again. 0 describes it once. Locked looks and your own text are kept."}],
                    ['VISION_PLACE_REFRESH_HOURS', {min: 0, max: 720, presets: [1, 241, 480, 720], unit: 'hours', help: 'Real hours before a place is described again. 0 describes it once. Locked places and your own text are kept.'}]]],
                ['PipVision', '', [['ACTION_USE_PIPVISION', {help: 'NPCs can look at your screen when you ask them to. Each look is one vision call. Flat only.'}],
                    ['PIPVISION_KEEP_PICTURES', {help: 'Saves each PipVision picture in the gallery. Off, a new picture is deleted once it was described. Its description and any NPC portrait made from it stay.'}],
                    ['PIPVISION_GALLERY_MAX_MB', {min: 0, max: 102400, unit: 'MB', more: true, help: 'Disk space the gallery may use, in megabytes. 0 is no limit. New pictures are not saved once it is full. A lower limit never deletes pictures you already have.'}]]],
                ['Portrait Appearance', '', [
                    ['PORTRAIT_APPEARANCE_MODE', {names: {off: 'Off', created: 'Created Characters', all: 'Every NPC'}, help: 'Writes an NPC\'s appearance from its game portrait when it has none. One vision call per NPC. Written appearances are never replaced.'}],
                    ['PORTRAIT_APPEARANCE_PER_HOUR', {min: 1, max: 120, more: true, help: 'Most portrait appearances per real hour. NPCs over the limit wait for a new portrait.'}]]]]],
            ['World Knowledge', '📖', [['', '', [['WORLDKNOWLEDGE_INFINIUM', {help: 'NPCs use Commonwealth lore articles they would know when they reply.'}],
                ['WORLDKNOWLEDGE_UPDATES_ENABLED', {help: 'Lore articles gain what this playthrough changed, such as finished quests.'}],
                ['WORLDKNOWLEDGE_CUSTOM', {more: true}], ['WORLDKNOWLEDGE_EXTRACTOR_FALLBACK', {more: true}],
                ['WORLDKNOWLEDGE_EXTRACTOR_TIMEOUT_MS', {min: 250, max: 3000, more: true}]]]]],
            ['NPC Learning Rules', '🎓', [
                ['Learning Sources', '', [
                    ['WORLDKNOWLEDGE_GAMEPLAY', {help: 'Master switch: NPCs pick up names, witnessed events and rumors as you play. Off turns off everything in this section.'}],
                    ['WORLDKNOWLEDGE_GAMEPLAY_NPC_LEARNS', {help: 'Default for NPCs without their own setting: they learn from play.'}],
                    ['WORLDKNOWLEDGE_GAMEPLAY_NPC_TRACKED', {help: 'Default for NPCs without their own setting: others can learn about them.'}],
                    ['WORLDKNOWLEDGE_GAMEPLAY_LORE_ENABLED', {help: 'Listeners learn places and lore named in conversation.'}],
                    ['WORLDKNOWLEDGE_GAMEPLAY_LORE_PER_LINE', {min: 0, max: 10, more: true, help: 'Most places or lore listeners learn from one line. 0 turns it off.'}],
                    ['WORLDKNOWLEDGE_GAMEPLAY_PLACES_DISCOVERED', {help: 'Your companions and the people there learn that you found a place, and word reaches the local area.'}],
                    ['WORLDKNOWLEDGE_GAMEPLAY_BOOKS_ENABLED', {help: 'Companions learn places, people and lore from what you read.'}],
                    ['WORLDKNOWLEDGE_GAMEPLAY_BOOKS_TOPICS_PER_BOOK', {min: 0, max: 10, more: true, help: 'Most topics companions learn from one book, magazine or terminal. 0 turns it off.'}],
                    ['WORLDKNOWLEDGE_GAMEPLAY_FOLLOWERS_ENABLED', {help: 'A companion joining or leaving your party is recorded and spreads.'}]]],
                ['Who Knows Whom', '', [
                    ['WORLDKNOWLEDGE_GAMEPLAY_KNOWS_ENABLED', {help: "NPCs who talk, travel together or bond learn each other's names."}],
                    ['WORLDKNOWLEDGE_GAMEPLAY_KNOWS_TALK_DAYS', {min: 1, max: 30, unit: 'days', more: true, help: 'Game days two NPCs must talk before they know each other well.'}],
                    ['WORLDKNOWLEDGE_GAMEPLAY_KNOWS_PARTY_DAYS', {min: 1, max: 30, unit: 'days', more: true, help: 'Game days two NPCs must spend in your party before they know each other well.'}],
                    ['WORLDKNOWLEDGE_GAMEPLAY_KNOWS_RELATIONSHIP_AFFINITY', {min: 1, max: 100, more: true, help: 'How strong a liking or dislike must be before two NPCs know each other well.'}],
                    ['WORLDKNOWLEDGE_GAMEPLAY_KNOWS_MAX_NAMES', {min: 8, max: 256, more: true, help: 'Most names play may add to one level of one lore article.'}]]],
                ['Witnessed Facts', '', [
                    ['WORLDKNOWLEDGE_GAMEPLAY_FACTS_DEATHS', {help: 'A death becomes a fact known first to the killer and those who saw it.'}],
                    ['WORLDKNOWLEDGE_GAMEPLAY_FACTS_MURDER', {help: 'Witnesses remember a murder by you and may spread it.'}],
                    ['WORLDKNOWLEDGE_GAMEPLAY_FACTS_ASSAULT', {help: 'Witnesses remember an assault by you and may spread it.'}],
                    ['WORLDKNOWLEDGE_GAMEPLAY_FACTS_THEFT', {help: 'Witnesses remember a theft by you and may spread it.'}],
                    ['WORLDKNOWLEDGE_GAMEPLAY_FACTS_PICKPOCKET', {help: 'Witnesses remember pickpocketing by you and may spread it.'}],
                    ['WORLDKNOWLEDGE_GAMEPLAY_FACTS_PLACE_ARTICLES', {help: 'A death is also recorded on the place where it happened.'}],
                    ['WORLDKNOWLEDGE_GAMEPLAY_FACTS_MAX_PER_DAY', {min: 1, max: 20, help: 'Most new facts about one person or place in one game day.'}]]],
                ['Learning From Background Life', '', [
                    ['WORLDKNOWLEDGE_GAMEPLAY_BGL_ENABLED', {help: 'Master switch: Background Life meetings, fights and letters teach NPCs. The switches below pick which.'}],
                    ['WORLDKNOWLEDGE_GAMEPLAY_KNOWS_BGL_COUNTS', {help: 'Background Life conversations between NPCs count as talking together.'}],
                    ['WORLDKNOWLEDGE_GAMEPLAY_BGL_FACTS', {help: 'A Background Life fight is recorded on each fighter: who won, who was hurt or killed.'}],
                    ['WORLDKNOWLEDGE_GAMEPLAY_BGL_LETTERS', {help: 'A delivered Background Life letter is recorded on both writer and reader.'}]]]]],
            ['Rumors', '🗣️', [
                ['', '', [
                    ['WORLDKNOWLEDGE_RUMORS_ENABLED', {help: 'News spreads beyond the witnesses over game days. Off keeps it with those who saw it.'}],
                    ['WORLDKNOWLEDGE_RUMORS_REGION_DAYS', {min: 0, max: 30, unit: 'days', more: true, help: 'Game days before news reaches the area where it happened.'}],
                    ['WORLDKNOWLEDGE_RUMORS_FACTION_DAYS', {min: 0, max: 30, unit: 'days', more: true, help: 'Game days before news reaches the factions of the person it is about. 0 means never.'}],
                    ['WORLDKNOWLEDGE_RUMORS_NEIGHBOUR_DAYS', {min: 0, max: 60, unit: 'days', more: true, help: 'Game days before bigger news reaches the neighbouring areas.'}],
                    ['WORLDKNOWLEDGE_RUMORS_COMMON_DAYS', {min: 0, max: 90, unit: 'days', more: true, help: 'Game days before the biggest news reaches everyone. 0 means never.'}],
                    ['WORLDKNOWLEDGE_RUMOR_JUDGE', {help: 'The decision model checks each new rumor: would people spread it, and how big is it? Off: rumors spread by their score alone.'}],
                    ['WORLDKNOWLEDGE_RUMOR_SCANNER', {help: 'After each game day, one model call reads the day and suggests rumors.'}],
                    ['WORLDKNOWLEDGE_RUMOR_SCAN_MAX_PER_DAY', {min: 1, max: 5, help: 'Most rumors the daily scan may suggest for one game day.'}],
                    ['WORLDKNOWLEDGE_RUMOR_SCAN_MAX_CHARS', {min: 1000, max: 20000, unit: 'characters', more: true}]]],
                ['Rumor Sizes', 'Days are game days. Reach is how far a rumor of that size travels.', [
                    ...RUMOR_SIZES.map(size => ['WORLDKNOWLEDGE_RUMOR_LIFETIME_' + size,
                        {min: 1, max: 365, unit: 'days', more: true, help: 'Game days NPCs keep telling a ' + size.toLowerCase() + ' rumor.'}]),
                    ...RUMOR_SIZES.map(size => ['WORLDKNOWLEDGE_RUMORS_REACH_' + size, {...REACH, help: 'How far a ' + size.toLowerCase() + ' rumor travels.'}]),
                    ['WORLDKNOWLEDGE_RUMORS_LEGENDARY_LORE', {help: 'Legendary rumors stay in the lore for good after people stop telling them.'}],
                    ['WORLDKNOWLEDGE_RUMOR_RETIRE_AFTER_DAYS', {min: 0, max: 365, unit: 'days', more: true, help: 'Game days after a rumor stops being told before it is deleted. 0 keeps them.'}]]],
                ['Rumor Scoring', 'Advanced. A happening adds up these points; its score sets its size. The lowest scores must rise from notable to legendary, or the built-in ones are used.', [
                    ['WORLDKNOWLEDGE_RUMORS_THRESHOLD_NOTABLE', 'Lowest score of a notable rumor. Below it a rumor is minor.', 1, 50],
                    ['WORLDKNOWLEDGE_RUMORS_THRESHOLD_MAJOR', 'Lowest score of a major rumor.', 1, 50],
                    ['WORLDKNOWLEDGE_RUMORS_THRESHOLD_LEGENDARY', 'Lowest score of a legendary rumor.', 1, 50],
                    ['WORLDKNOWLEDGE_RUMORS_POINTS_DEATH', 'Points for a death. A death always scores at least 6 in total.'],
                    ['WORLDKNOWLEDGE_RUMORS_POINTS_MURDER', 'Points for a murder by you. A murder always scores at least 6 in total.'],
                    ['WORLDKNOWLEDGE_RUMORS_POINTS_CRIME', 'Points for a theft or pickpocketing.'],
                    ['WORLDKNOWLEDGE_RUMORS_POINTS_ASSAULT', 'Points for an assault.'],
                    ['WORLDKNOWLEDGE_RUMORS_POINTS_FIGHT', 'Points for a fight between Background Life NPCs.'],
                    ['WORLDKNOWLEDGE_RUMORS_POINTS_CLEARED', 'Points for clearing a place of enemies.'],
                    ['WORLDKNOWLEDGE_RUMORS_POINTS_FEAT', 'Points for a remarkable kill, such as a legendary or much stronger enemy.'],
                    ['WORLDKNOWLEDGE_RUMORS_POINTS_RUMOR', 'Points for a rumor from the daily scan.'],
                    ['WORLDKNOWLEDGE_RUMORS_POINTS_PROFILED', 'Extra points when it is about an NPC on your NPCs page, or you.'],
                    ['WORLDKNOWLEDGE_RUMORS_POINTS_FAMOUS', 'Extra points when it is about someone everyone or a whole faction knows of.'],
                    ['WORLDKNOWLEDGE_RUMORS_POINTS_FOLLOWER', 'Extra points when a companion is involved.'],
                    ['WORLDKNOWLEDGE_RUMORS_POINTS_SETTLEMENT', 'Extra points when it happens in a settlement or city.'],
                    ['WORLDKNOWLEDGE_RUMORS_POINTS_WITNESSED', 'Extra points when anyone saw it.'],
                    ['WORLDKNOWLEDGE_RUMORS_POINTS_CROWD', 'Extra points when a crowd saw it.'],
                    ['WORLDKNOWLEDGE_RUMORS_CROWD_SIZE', 'How many witnesses make a crowd.', 2, 50],
                    ['WORLDKNOWLEDGE_RUMORS_POINTS_GROUP', 'Points for several deaths at one place.'],
                    ['WORLDKNOWLEDGE_RUMORS_POINTS_EXTRA_DEATH', 'Points for each extra death in a group of deaths.'],
                    ['WORLDKNOWLEDGE_GROUP_DEATHS_WINDOW_HOURS', 'Deaths at one place within this many game hours count as one rumor.', 1, 168],
                    ['WORLDKNOWLEDGE_GROUP_DEATHS_MIN', 'Deaths at one place needed to make one group rumor.', 2, 50],
                ].map(([key, help, min = 0, max = 20]) => [key, {min, max, more: true, help, unit: key.includes('_POINTS_') || key.includes('_THRESHOLD_') ? 'points' : key.endsWith('_HOURS') ? 'hours' : 'count'}])]]],
        ],
    };
    // Old Memory and Lore links open the categories they were merged into.
    const merged = new Map([['ai-memory', 'context-knowledge'], ['lore', 'world']]);
    const destinations = new Map();
    const ids = new Set();
    for (const [category, sections] of Object.entries(LAYOUT)) {
        for (const [section, , groups] of sections) {
            for (const [, , entries] of groups) {
                for (const entry of entries) {
                    const key = Array.isArray(entry) ? entry[0] : entry;
                    const base = 'setting-global-' + key.replace(/[^A-Za-z0-9_-]/g, '-');
                    let id = base;
                    for (let n = 2; ids.has(id); n++) id = base + '-' + n;
                    ids.add(id);
                    const aliases = key === 'SHORT_TERM_MEMORY_IN_COMPACT_CHAT' ? 'scene summaries (compact story)' : '';
                    destinations.set(key, {key, category, section, id, aliases});
                }
            }
        }
    }
    // Format display labels only. Keep raw keys intact when no label is available.
    const labelFor = (key, labels) => {
        if (key === 'BGL_MAP_REVEAL_ALL') return 'Reveal All Map Locations';
        // Curated labels for the settings placed in CHIM's sections, where the catalog label is a raw key.
        const curated = {CHAT_MODE: 'Chat Mode', BGL_LIFE_ENABLED: 'Background Life AI', WORLDKNOWLEDGE_CUSTOM: 'Custom Lore Search Model',
            WORLDKNOWLEDGE_INFINIUM: 'World Knowledge', RPG_COMMENTS_PARTY_CHANCE: 'Party Change Comments', RPG_COMMENTS_OVERHEARD_CHANCE: 'Overheard Conversation Remarks',
            PRIVATE_THOUGHTS_ENABLED: 'Private NPC Thoughts', BORED_EVENT: 'Bored Chatter Chance', RPG_COMMENTS: 'Game Events To Comment On',
            RECHAT_P: 'Follow-Up Chance', RECHAT_H: 'Follow-Up Rounds', GROUP_ORDER_COMMANDS: 'Group Orders',
            GROUP_ORDER_WILLINGNESS: 'Companions May Refuse Group Orders', ENFORCE_STRICT_RECHAT_RESPONSE: 'Answer The Last Speaker', RECHAT_ALLOW_ACTIONS: 'Actions In Follow-Ups',
            VISION_BACKGROUND_PLACES: 'Background Place Pictures', VISION_BACKGROUND_NPCS: 'Background NPC Pictures', RELATIONSHIPS_UPDATE_CHANCE: 'Relationship Update Chance',
            PIPVISION_KEEP_PICTURES: 'Save PipVision Pictures', PIPVISION_GALLERY_MAX_MB: 'Gallery Size Limit',
            PORTRAIT_APPEARANCE_MODE: 'Describe NPC Looks From Portraits', PORTRAIT_APPEARANCE_PER_HOUR: 'Portrait Appearances Per Hour',
            ACTION_USE_PIPVISION: 'Allow PipVision', WORLDKNOWLEDGE_GAMEPLAY: 'NPCs Learn From Play',
            WORLDKNOWLEDGE_RUMOR_SCANNER: 'Daily Rumor Scan', WORLDKNOWLEDGE_RUMOR_JUDGE: 'Judge New Rumors',
            WORLDKNOWLEDGE_RUMOR_LIFETIME_MINOR: 'Minor: Days Told', WORLDKNOWLEDGE_RUMOR_LIFETIME_NOTABLE: 'Notable: Days Told',
            WORLDKNOWLEDGE_RUMOR_LIFETIME_MAJOR: 'Major: Days Told', WORLDKNOWLEDGE_RUMOR_LIFETIME_LEGENDARY: 'Legendary: Days Told',
            BGL_NPC_SCHEDULE: 'Schedule', BGL_NPC_CONTROL: 'Control', BGL_NPC_RELATION: 'Relation To You', BGL_ECONOMY: 'Economy',
            BGL_HISTORY_TRAVEL: 'Remember Trips In Dialogue', BGL_HISTORY_DIARY: 'Remember Diary In Dialogue', BGL_HISTORY_TRADE: 'Remember Trades In Dialogue',
            DIARY_HISTORY_EVENTS: 'Diary History Events', PHYSICAL_DIARIES_ENABLED: 'Physical NPC Diaries',
            SENTIMENTS_ENABLED: 'Sentiment Relationships', SENTIMENTS_CONNECTOR_ID: 'Sentiment Relationships Model',
            SENTIMENTS_REACTION_STRENGTH: 'Sentiment Reaction Strength', SENTIMENTS_MIN_REACTION: 'Sentiment Minimum Reaction',
            SENTIMENTS_FADE_DAYS: 'Sentiment Fade Time', SENTIMENTS_PROMPT_MIN_FEELING: 'Minimum Feeling Shown',
            SENTIMENTS_PROMPT_FEELINGS: 'Feelings Shown', SENTIMENTS_EVALUATIONS_PER_PASS: 'Sentiment Evaluations Per Pass',
            SENTIMENTS_REQUESTS_PER_HOUR: 'Sentiment Requests Per Hour', SENTIMENTS_BACKFILL: 'Sentiment Backfill',
            SENTIMENTS_BACKFILL_DAYS: 'Sentiment Backfill Days',
            BGL_LIFE_CONNECTOR: 'Background Life Model', RECHAT_MODE: 'Who Speaks Next', CONVERSATIONS_DELAY_SECONDS: 'Next Conversation Delay',
            CONVERSATIONS_NEARBY_VOLUME: 'Nearby Talk Volume', CONVERSATIONS_INTERRUPT: 'NPCs Interrupt', CONVERSATIONS_TALK_OVER: 'NPCs Talk Over', BORED_EVENT_SERVERSIDE: 'Smart Bored Events', PROMPT_CONTEXT_OPTIONS: 'Prompt Sections',
            QUEST_AUTHORED_PROGRESSION_ENABLED: 'Advance Quests From Dialogue', QUEST_AUTHORED_REWARDS_ENABLED: 'AI Quest Rewards',
            QUEST_AUTHORED_NOTICES: 'AI Quest HUD Notices', QUEST_DRAFTS_ENABLED: 'AI Writes New Quests', QUEST_DRAFTS_CONNECTOR: 'Quest Writing Model',
            QUEST_COMPANION_MEMORY: 'Companion Quest Memory', QUEST_SHADOW_DECIDE_ENABLED: 'Game Quest Lines',
            MUSIC_CONNECTOR_ID: 'Musician Music Service', MUSIC_RESTRICT: 'Only Musicians Sing', MUSIC_AUTONOMOUS: 'Autonomous Musician Songs',
            MUSIC_MEMORIES: 'Use Memories In Songs', MUSIC_CACHE: 'Reuse Musician Songs',
            MUSIC_COOLDOWN: 'Wait Between Songs', MUSIC_DAILY_LIMIT: 'New Songs Per Day',
            INTERACT_ENABLED: 'Interact Option', INTERACT_FREETEXT: 'Describe Your Own Actions', INTERACT_RATE_PER_MINUTE: 'Described Actions Per Minute',
            INTERACT_MAX_RANGE: 'Interact Reach', INTERACT_MAX_STEPS: 'Most Effects Per Action', INTERACT_NPC_REACTION: 'NPC Reactions',
            BGL_AUTO_ENROLL: 'Add NPCs You Know To Background Life', BGL_AUTO_ENROLL_MIN_LINES: 'Lines Before An NPC Is Added',
            BGL_AUTO_DRIVE: 'Let SYNTH Move Added NPCs (Experimental)', BGL_AUTO_DRIVE_MIN_LINES: 'Lines Before SYNTH May Move An NPC',
            BGL_LIFE_PERIOD_HOURS: 'Time Between Runs', BGL_LIFE_CALLS_PER_HOUR: 'AI Requests Per Hour', BGL_ENCOUNTERS: 'NPCs Meet Each Other', BGL_ENCOUNTER_PARTICIPATE: 'Combat Participation', BGL_ENCOUNTER_INITIATE: 'Initiate Combat', BGL_ENCOUNTER_LETHAL: 'Lethal Outcomes', BGL_ENCOUNTER_LOOT: 'Loot Encounters',
            BGL_CONVERSATIONS: 'NPCs Talk To Each Other', BGL_CONVERSATIONS_PER_DAY: 'NPC Talks Per Day', BGL_DRIVE: 'Allow Drive Control',
            BGL_ROSTER_MAX: 'Most Background Life NPCs', BGL_TRACK_MINUTES: 'Time Between Position Reads', BGL_LIFE_NPCS_PER_RUN: 'NPCs Per Run',
            BGL_NPC_JOB_ITEM: 'Job Item', BGL_NPC_HOME: 'Home Place', BGL_MAX_AWAKE_HOURS: 'Longest Time Awake', BGL_SALE_PRICE: 'Sale Price',
            BGL_PURCHASE_PRICE: 'Purchase Price', NPC_ROUTINES_BACKGROUND: 'Plans In Background Life',
            BGL_NPC_JOB: 'Job', BGL_CAPS_MAX: 'Most Caps An NPC Can Hold', BGL_TRADES_PER_DAY: 'Deals Per Day', BGL_TRADE_MAX_CAPS: 'Largest Single Deal',
            BGL_TRADE_BUDGET_CAPS: 'Daily Trade Limit', BGL_SUSPEND_NET_CAPS: 'Daily Caps Change Limit', BGL_LIFE_LETTERS: 'NPC Letters',
            BGL_LETTER_TRAVEL_HOURS: 'Letter Travel Time', BGL_COURIER_FEE: 'Courier Fee', BGL_COURIER_WAIT_SECONDS: 'Courier Wait', BGL_LETTERS_PER_DAY: 'Letters Per Day', BGL_LETTER_ROUTES: 'Distance Slows Letters',
            NPC_ROUTINES_IN_CONVERSATION: 'Plans In Conversation', NPC_ROUTINES_CHANGE_YOURS: 'May Change Your Routines',
            NPC_ROUTINES_NOTICES: 'Show Plan Changes', NPC_MEETINGS_ENABLED: 'One-Time Meetings', QUEST_AUTHORED_ENABLED: 'Run AI Quests',
            QUEST_AUTHORED_PLAYER_ONLY: 'Only You Advance Quests', NPC_DRUNK_ENABLED: 'Drunk NPCs', NPC_DRUNK_DRINKS: 'Drinks To Get Drunk',
            NPC_DRUNK_WINDOW_HOURS: 'Drinking Window', NPC_DRUNK_DURATION_HOURS: 'Drunk For', NPC_DRUNK_VOICE: 'Drunk Voice',
            NPC_DRUNK_STUMBLE: 'Drunk Stumble', VISION_PLACES_PER_HOUR: 'Descriptions Per Hour', VISION_PLACES_PER_SESSION: 'Subjects Per Session',
            VISION_NPC_REFRESH_HOURS: 'Redescribe NPCs After',
            NPC_VIEW_PICTURE_MODE: 'NPC View Picture', NPC_VIEW_PICTURE_COOLDOWN_MINUTES: 'View Picture Cooldown', NPC_VIEW_PICTURES_PER_HOUR: 'View Pictures Per Hour',
            VISION_PLACE_REFRESH_HOURS: 'Redescribe Places After', WORLDKNOWLEDGE_UPDATES_ENABLED: 'Lore Follows Your Quests',
            WORLDKNOWLEDGE_GAMEPLAY_NPC_LEARNS: 'Default: NPCs Learn', WORLDKNOWLEDGE_GAMEPLAY_NPC_TRACKED: 'Default: NPCs Can Be Learned About',
            WORLDKNOWLEDGE_GAMEPLAY_LORE_ENABLED: 'Learn Lore From Talk', WORLDKNOWLEDGE_GAMEPLAY_LORE_PER_LINE: 'Lore Heard Per Line',
            WORLDKNOWLEDGE_GAMEPLAY_BOOKS_ENABLED: 'Companions Learn From Books', WORLDKNOWLEDGE_GAMEPLAY_BOOKS_TOPICS_PER_BOOK: 'Topics Per Book',
            WORLDKNOWLEDGE_GAMEPLAY_FOLLOWERS_ENABLED: 'Record Party Changes', WORLDKNOWLEDGE_GAMEPLAY_KNOWS_ENABLED: 'Who Knows Whom',
            WORLDKNOWLEDGE_GAMEPLAY_KNOWS_TALK_DAYS: 'Days Talking', WORLDKNOWLEDGE_GAMEPLAY_KNOWS_PARTY_DAYS: 'Days Travelling Together',
            WORLDKNOWLEDGE_GAMEPLAY_KNOWS_RELATIONSHIP_AFFINITY: 'Bond Strength', WORLDKNOWLEDGE_GAMEPLAY_FACTS_DEATHS: 'Deaths',
            WORLDKNOWLEDGE_GAMEPLAY_FACTS_MURDER: 'Murder', WORLDKNOWLEDGE_GAMEPLAY_FACTS_ASSAULT: 'Assault', WORLDKNOWLEDGE_GAMEPLAY_FACTS_THEFT: 'Theft',
            WORLDKNOWLEDGE_GAMEPLAY_FACTS_PICKPOCKET: 'Pickpocketing', WORLDKNOWLEDGE_GAMEPLAY_BGL_ENABLED: 'Background Life Teaches NPCs',
            WORLDKNOWLEDGE_GAMEPLAY_KNOWS_BGL_COUNTS: 'Background Life Conversations', WORLDKNOWLEDGE_GAMEPLAY_BGL_FACTS: 'Fight Facts',
            WORLDKNOWLEDGE_GAMEPLAY_BGL_LETTERS: 'Letter Facts', WORLDKNOWLEDGE_RUMORS_ENABLED: 'Rumors Spread',
            WORLDKNOWLEDGE_RUMORS_REGION_DAYS: 'To The Local Area', WORLDKNOWLEDGE_RUMORS_NEIGHBOUR_DAYS: 'To Neighbouring Areas',
            WORLDKNOWLEDGE_RUMORS_COMMON_DAYS: 'To All Of The Commonwealth', WORLDKNOWLEDGE_RUMOR_SCAN_MAX_PER_DAY: 'Scanned Rumors Per Day',
            WORLDKNOWLEDGE_RUMOR_SCAN_MAX_CHARS: 'Longest Day Log Scanned', WORLDKNOWLEDGE_RUMORS_LEGENDARY_LORE: 'Legendary News Becomes Lore',
            WORLDKNOWLEDGE_RUMOR_RETIRE_AFTER_DAYS: 'Delete Old Rumors After', WORLDKNOWLEDGE_RUMORS_THRESHOLD_NOTABLE: 'Notable From Score',
            WORLDKNOWLEDGE_RUMORS_THRESHOLD_MAJOR: 'Major From Score', WORLDKNOWLEDGE_RUMORS_THRESHOLD_LEGENDARY: 'Legendary From Score',
            WORLDKNOWLEDGE_RUMORS_POINTS_DEATH: 'Death Points', WORLDKNOWLEDGE_RUMORS_POINTS_MURDER: 'Murder By You Points',
            WORLDKNOWLEDGE_RUMORS_POINTS_CRIME: 'Theft Or Pickpocketing Points', WORLDKNOWLEDGE_RUMORS_POINTS_ASSAULT: 'Assault Points',
            WORLDKNOWLEDGE_RUMORS_POINTS_CLEARED: 'Place Cleared Points', WORLDKNOWLEDGE_RUMORS_POINTS_FEAT: 'Remarkable Kill Points',
            WORLDKNOWLEDGE_RUMORS_POINTS_RUMOR: 'Scanned Rumor Points', WORLDKNOWLEDGE_RUMORS_POINTS_PROFILED: 'Known NPC Points',
            WORLDKNOWLEDGE_RUMORS_POINTS_FOLLOWER: 'Companion Points', WORLDKNOWLEDGE_RUMORS_POINTS_SETTLEMENT: 'Settlement Or City Points',
            WORLDKNOWLEDGE_RUMORS_POINTS_CROWD: 'Crowd Points', WORLDKNOWLEDGE_RUMORS_CROWD_SIZE: 'Crowd Size',
            WORLDKNOWLEDGE_RUMORS_POINTS_GROUP: 'Group Deaths Points', WORLDKNOWLEDGE_RUMORS_POINTS_EXTRA_DEATH: 'Extra Death Points',
            WORLDKNOWLEDGE_GROUP_DEATHS_WINDOW_HOURS: 'Group Deaths Window', WORLDKNOWLEDGE_GROUP_DEATHS_MIN: 'Deaths For A Group',
            WORLDKNOWLEDGE_GAMEPLAY_PLACES_DISCOVERED: 'Record Places You Find', WORLDKNOWLEDGE_GAMEPLAY_KNOWS_MAX_NAMES: 'Names Per Article Level',
            WORLDKNOWLEDGE_GAMEPLAY_FACTS_PLACE_ARTICLES: 'Record On The Place', WORLDKNOWLEDGE_GAMEPLAY_FACTS_MAX_PER_DAY: 'Facts Per Day',
            WORLDKNOWLEDGE_RUMORS_FACTION_DAYS: 'To Their Factions', WORLDKNOWLEDGE_RUMORS_POINTS_FIGHT: 'Fight Points',
            WORLDKNOWLEDGE_RUMORS_POINTS_FAMOUS: 'Famous Person Points', WORLDKNOWLEDGE_RUMORS_POINTS_WITNESSED: 'Witnessed Points',
            WORLDKNOWLEDGE_RUMORS_REACH_MINOR: 'Minor: Reach', WORLDKNOWLEDGE_RUMORS_REACH_NOTABLE: 'Notable: Reach',
            WORLDKNOWLEDGE_RUMORS_REACH_MAJOR: 'Major: Reach', WORLDKNOWLEDGE_RUMORS_REACH_LEGENDARY: 'Legendary: Reach'};
        if (curated[key]) return curated[key];
        const label = chances.get(key) || labels[key];
        return typeof label === 'string' && label && label !== key ? label.replace(/(^|[\s(/-])(?!ms\b)[a-z]/g, word => word.toUpperCase())
            .replace(/\bNpc(s?)\b/g, 'NPC$1').replace(/^Bgl /, '').replace(/\bWorldknowledge\b/g, 'World Knowledge') : key;
    };

    // Older templates supply no metadata. Keep the editor and the existing catalog link independent.
    const source = document.currentScript?.dataset.settingLabels;
    if (source) {
        let labels;
        try { labels = JSON.parse(source); } catch { labels = null; }
        if (labels && typeof labels === 'object' && !Array.isArray(labels)) {
            SynthUi.settingDestinations = [...destinations.values()]
                .filter(({key}) => Object.hasOwn(labels, key) && typeof labels[key] === 'string')
                .map(item => ({...item, label: labelFor(item.key, labels)}));
        }
    }
    return {LAYOUT, merged, CONTEXT, VOICE, NPC_VOICE, destinations, labelFor, chances, COMPACT};
})();

SynthUi.page('settings', ctx => {
    'use strict';
    const {root, h, api, status, toast, signal, url, guard} = ctx;
    const $ = selector => root.querySelector(selector);
    const labels = JSON.parse(root.dataset.labels || '{}');
    const {LAYOUT, merged, CONTEXT, VOICE, NPC_VOICE, destinations, labelFor, chances, COMPACT} = synthSettingsLayout;
    const contextOptions = JSON.parse(root.dataset.contextOptions || '{}');
    // What an unset setting uses (the server's local configuration), and each RPG_COMMENTS key's event and built-in wait.
    const localDefaults = JSON.parse(root.dataset.localDefaults || '{}');
    const commentEvents = JSON.parse(root.dataset.commentEvents || '{}');
    const EVENT_NAMES = {levelup: 'Level Up', combat_end: 'Fight Ends', sleep: 'Waking Up', location_changed: 'Entering A Named Place',
        quest_updated: 'Quest Progress', downed: 'Someone Goes Down', fast_travel: 'Fast Travel', container_exchange: 'Swapping Gear',
        item_picked_up: 'Picking Something Up', furniture_used: 'Using Furniture', party_changed: 'Party Changes',
        overheard_conversation: 'Overheard Conversation', location_cleared: 'Location Cleared', terminal_hacked: 'Hacking A Terminal',
        lock_picked: 'Picking A Lock', items_crafted: 'Crafting', settlement_built: 'Building In A Settlement', items_harvested: 'Harvesting Plants',
        player_addicted: 'Getting Addicted', object_activated: 'Using A Switch Or Lever', player_perk_gained: 'Taking A Perk',
        player_illness: 'Falling Ill', player_magazine_read: 'Reading A Magazine', player_speech_challenge: 'Speech Challenge'};
    const BUCKETS = {enabled_sections: 'Top-Level Sections', enabled_character_subsections: 'Character Subsections', enabled_appearance_subsections:
        'Appearance / State Subsections', enabled_general_subsections: 'General Instruction Subsections',
        enabled_world_details: 'World Details', enabled_extra_sections: 'Scene And Story Sections', enabled_added_sections: 'Observed Scene Sections',
        enabled_nearby_actor_subsections: 'Nearby Actor Details'};

    const PICKERS = ['LOCATION_BLACKLIST', 'ITEM_BLACKLIST'];

    // ---- Filter pickers: recent values from the event log, added to the comma list as a draft.
    const pickDialog = $('[data-pick-dialog]');
    const pickList = pickDialog.querySelector('[data-pick-list]');
    const pickStatus = pickDialog.querySelector('[data-pick-status]');
    const pickFilter = pickDialog.querySelector('[data-pick-filter]');
    let picking = null;
    let pickerRequest = 0;
    const listOf = text => String(text ?? '').split(',').map(value => value.trim()).filter(Boolean);
    const pickButton = (key, made) => {
        const button = h('button', {type: 'button', class: 'btn-sm', text: 'Browse', title: 'Pick from values seen in your playthrough'});
        button.addEventListener('click', async () => {
            const request = ++pickerRequest;
            picking = made;
            pickFilter.value = '';
            pickList.replaceChildren();
            pickDialog.querySelector('[data-pick-title]').textContent = labels[key] || key;
            pickDialog.querySelector('[data-pick-note]').textContent = '';
            status(pickStatus, 'Loading values…');
            pickDialog.showModal();
            try {
                const answer = await api.json(url.ui('/api/filter_candidates.php', {field: key}), {signal});
                if (request !== pickerRequest || !pickDialog.open) return;
                const have = new Set(listOf(made.read()).map(value => value.toLowerCase()));
                const items = Array.isArray(answer.data) ? answer.data.filter(item => typeof item?.value === 'string') : [];
                pickDialog.querySelector('[data-pick-note]').textContent = answer.meta?.description || '';
                status(pickStatus, items.length ? '' : 'No values were found in the recent event log.');
                pickList.replaceChildren(...items.map(item => h('label', {class: 'st-pick-item', title: item.sample || ''},
                    h('input', {type: 'checkbox', value: item.value, checked: have.has(item.value.toLowerCase()), disabled: have.has(item.value.toLowerCase())}),
                    h('span', {text: item.value}), h('span', {class: 'synth-muted', text: item.count ? ' (' + item.count + ')' : ''}))));
                filterPicker();
            } catch (error) {
                if (request !== pickerRequest || !pickDialog.open) return;
                if (error?.name !== 'AbortError') status(pickStatus, error.message || 'The values could not be read.', 'error');
            }
        });
        return button;
    };
    const filterPicker = () => {
        const needle = pickFilter.value.trim().toLowerCase();
        for (const item of pickList.children) item.hidden = needle !== '' && !item.textContent.toLowerCase().includes(needle);
    };
    pickFilter.addEventListener('input', filterPicker);
    const styleDialogFrame = (dlg, closeHandler, readOnly = false) => {
        if (!dlg) return;
        dlg.querySelector('.st-dialog-head')?.classList.add('synth-dialog-head');
        const closeBtn = dlg.querySelector('.st-dialog-head [data-close]');
        if (closeBtn) {
            closeBtn.classList.add('synth-dialog-close');
            closeBtn.textContent = '×';
            closeBtn.setAttribute('aria-label', 'Close');
        }
        dlg.querySelector('.st-dialog-actions')?.classList.add('synth-dialog-foot');
        if (readOnly && !dlg.querySelector('.synth-dialog-foot')) {
            const footClose = h('button', {type: 'button', text: 'Close'});
            footClose.addEventListener('click', closeHandler);
            dlg.append(h('div', {class: 'synth-dialog-foot'}, footClose));
        }
    };
    styleDialogFrame(pickDialog, () => pickDialog.close());
    pickDialog.querySelector('[data-close]').addEventListener('click', () => pickDialog.close());
    pickDialog.querySelector('[data-pick-form]').addEventListener('submit', event => {
        event.preventDefault();
        const chosen = [...pickList.querySelectorAll('input:checked:not(:disabled)')].map(box => box.value);
        if (picking && chosen.length) {
            picking.write([...listOf(picking.read()), ...chosen].join(', '));
            refresh();
        }
        pickDialog.close();
    });

    // ---- Test Global Connectors (SynthUi.connectorTests, lib/connector-tests.js), only when pressed.
    const globalDialog = $('[data-global-dialog]');
    let testing = false;
    styleDialogFrame(globalDialog, () => globalDialog.close(), true);
    globalDialog.querySelector('[data-close]').addEventListener('click', () => globalDialog.close());
    $('[data-global-test]').addEventListener('click', async () => {
        globalDialog.showModal();
        if (testing) return;
        testing = true;
        const line = globalDialog.querySelector('[data-global-status]');
        try {
            await SynthUi.connectorTests.run({endpoint: url.ui('/api/profile_connector_tests.php'), scope: 'global',
                rows: globalDialog.querySelector('[data-global-rows]'), line, signal});
        } catch (error) {
            if (error?.name !== 'AbortError') status(line, error.message || 'The test could not run.', 'error');
        } finally {
            testing = false;
        }
    });

    const allTabs = [...document.querySelectorAll('.synth-settings-nav [data-settings-section]')];
    const links = [...document.querySelectorAll('[data-settings-section]')];
    const panelsBox = $('[data-panels]');
    const saveAll = $('[data-save-all]');
    const statusLine = $('[data-status]');
    let tabs = [];
    const rows = [];
    // Only the opening read and confirmed PATCHes advance the displayed settings baseline.
    const revisions = new Map();
    const validRevision = value => typeof value === 'string' && /^[a-f0-9]{64}$/.test(value);
    const reloadHint = 'Copy any drafts, then reload Global Settings to get current versions.';
    let configVersioned = false;
    let busy = false;
    let favoritePending = false;

    // A lost reply can mean the write committed. Keep the lock and drafts until reload.
    const unknownWrite = () => {
        status(statusLine, 'The server did not confirm the change. Copy any drafts, then reload to check what was saved before trying again.', 'error');
    };

    const same = (a, b) => JSON.stringify(a) === JSON.stringify(b);
    const dirtyRows = () => rows.filter(row => !same(row.read(), row.saved));
    let updatePreview;
    const disclosures = [];
    // The model an unset row really uses, in the order the server tries them.
    const INHERITS = {
        CORE_CONNECTOR_PLAYER: ['CORE_CONNECTOR_SMALL'], CORE_CONNECTOR_AUTO_CHAT: ['CORE_CONNECTOR_PLAYER', 'CORE_CONNECTOR_SMALL'],
        ...Object.fromEntries(['CORE_CONNECTOR_QUEST_PROGRESS', 'CORE_CONNECTOR_SPEECH_TARGET', 'CORE_CONNECTOR_CONVERSATIONS', 'SENTIMENTS_CONNECTOR_ID']
            .map(key => [key, ['CORE_CONNECTOR_DECISION', 'CORE_CONNECTOR_SMALL']])),
        CORE_CONNECTOR_SUMMARY: ['CORE_CONNECTOR_LARGE'], CORE_CONNECTOR_MEDIUMTERM: ['CORE_CONNECTOR_LARGE'], CORE_CONNECTOR_PROFILES: ['CORE_CONNECTOR_LARGE'],
        BGL_LIFE_CONNECTOR: ['CORE_CONNECTOR_LARGE', 'CORE_CONNECTOR_PROFILES'],
        RELLLM_CONNECTOR: ['CORE_CONNECTOR_LARGE', 'CORE_CONNECTOR_PROFILES'],
        QUEST_DRAFTS_CONNECTOR: ['CORE_CONNECTOR_SUMMARY', 'CORE_CONNECTOR_LARGE'],
        CORE_CONNECTOR_DIARY: ['CORE_CONNECTOR_LARGE'],
        CORE_CONNECTOR_DECISION: ['CORE_CONNECTOR_SMALL'], CORE_CONNECTOR_TWO_STEP: ['CORE_CONNECTOR_SMALL'], CORE_CONNECTOR_SCENECLASSIFIER: ['CORE_CONNECTOR_SMALL'],
        CORE_CONNECTOR_WORLDKNOWLEDGE_CUSTOM: ['CORE_CONNECTOR_DECISION'],
    };
    // With Single Model Mode on, these use the Standard chat mode when nothing else is set.
    const STANDARD = ['CORE_CONNECTOR_SUMMARY', 'CORE_CONNECTOR_MEDIUMTERM', 'CORE_CONNECTOR_PROFILES', 'BGL_LIFE_CONNECTOR', 'RELLLM_CONNECTOR', 'CORE_CONNECTOR_DIRECTOR'];
    // Connector routes where empty/unset inherits Large Tasks Model while explicit 0 means Off.
    const OFF_AND_INHERIT = new Set(['RELLLM_CONNECTOR', 'BGL_LIFE_CONNECTOR', 'CORE_CONNECTOR_MEDIUMTERM']);
    const EMPTY_LABELS = {
        RELLLM_CONNECTOR: 'Use large tasks model',
        BGL_LIFE_CONNECTOR: 'Use large tasks model',
        CORE_CONNECTOR_MEDIUMTERM: 'Use large tasks model',
    };
    const inherited = key => {
        const on = name => rows.find(row => row.key === name)?.read() === true;
        for (const step of key === 'CORE_CONNECTOR_WORLDKNOWLEDGE_CUSTOM' && !on('DECISIONS_ENABLED') ? [] : INHERITS[key] || []) {
            const row = rows.find(item => item.key === step);
            if (Number(row?.read()) > 0) {
                return [row.node.querySelector('select').selectedOptions[0].textContent,
                    'via ' + labelFor(step, labels) + (key === 'CORE_CONNECTOR_DIARY' ? ', for your diary only' : '')];
            }
        }
        return STANDARD.includes(key) && on('SINGLE_MODEL_MODE') ? ['Standard chat mode', 'if available'] : null;
    };
    // Rows saved outside /edit/config carry no setting revision of their own.
    const separate = row => Boolean(row.narration || row.profile);
    // The Common list's ID of a row: its key, or for a row saved elsewhere the name FavoriteSettings::PAGE_ROWS gives it.
    const starKey = row => row.narration ? 'NARRATOR_' + row.narration.toUpperCase() : row.profile ? 'DEFAULT_PROFILE_VOICE' : row.key;
    const PLAYER_ROWS = {PLAYER_TTS: 'Speak My Lines', PLAYER_VOICE_ID: 'Voice ID', PLAYER_RESPEECH: 'Respeech', PLAYER_MENU_VOICE: 'Voice My Dialogue Choices'};
    const groupBoxes = [];
    const folds = [];
    const refresh = () => {
        const dirty = dirtyRows();
        // Show the inherited model without changing the stored zero or marking the selector dirty.
        for (const row of rows) if (row.choice) row.choice();
        const missingRevision = dirty.some(row => !separate(row) && !revisions.has(row.key));
        if (importButton && exportButton && review) {
            importButton.disabled = busy || choosing || !portable.size;
            exportButton.disabled = busy || !portable.size;
        }
        if (transferStatus && (busy || !dirty.length && transferStatus.dataset.staged)) {
            status(transferStatus, '');
            delete transferStatus.dataset.staged;
        }
        saveAll.disabled = busy || missingRevision;
        if (!busy && missingRevision) status(statusLine, reloadHint, 'error');
        else if (statusLine.textContent === reloadHint) status(statusLine, '');
        saveAll.textContent = dirty.length ? `Save All (${dirty.length})` : 'Save All';
        for (const tab of tabs) {
            const count = dirty.filter(row => row.category === tab.dataset.tab).length;
            const badge = tab.querySelector('[data-count]');
            badge.hidden = count === 0;
            badge.textContent = count ? ' ' + count : '';
        }
        for (const row of rows) row.node.classList.toggle('is-dirty', !same(row.read(), row.saved));
        for (const {button, card, editors: group} of disclosures) {
            const editors = group.filter(row => row.category !== 'common');
            button.hidden = !editors.length;
            const changed = editors.filter(row => row.node.classList.contains('is-dirty')).length;
            const invalid = editors.some(row => row.node.querySelector(':invalid, .st-row-error:not([hidden])'));
            if (invalid || changed) card.classList.add('is-more-open');
            const open = card.classList.contains('is-more-open');
            button.setAttribute('aria-expanded', String(open));
            button.textContent = (open ? 'Fewer Settings' : 'More Settings (' + editors.length + ')') +
                (changed ? ' · ' + changed + ' unsaved' : '') + (invalid ? ' · Check settings' : '');
        }
        // A closed expander still says when it holds a draft, and opens on a problem.
        for (const {fold, state, editors: group} of folds) {
            const editors = group.filter(row => row.category !== 'common');
            fold.hidden = !editors.length;
            const changed = editors.filter(row => row.node.classList.contains('is-dirty')).length;
            const invalid = editors.some(row => row.node.querySelector(':invalid, .st-row-error:not([hidden])'));
            if (invalid) fold.open = true;
            state.textContent = [changed ? changed + ' unsaved' : '', invalid ? 'Check settings' : ''].filter(Boolean).join(' · ');
        }
        updatePreview?.();
    };
    const release = guard(() => busy || dirtyRows().length > 0);

    const frame = root.closest('.synth-page-frame');
    // Track the card under the sticky jump bar, including after a search or tab change.
    const syncSection = () => {
        const panel = panelsBox.querySelector('.st-panel:not([hidden])');
        const jumps = panel?.querySelector('nav.st-jumps');
        if (!jumps) return;
        const chips = [...jumps.querySelectorAll('.st-jump-chip:not([hidden])')];
        if (!chips.length) return;
        const cards = chips.map(chip => chip.card);
        const bounds = frame.getBoundingClientRect();
        const line = Math.max(jumps.getBoundingClientRect().bottom + 16, bounds.top + bounds.height * .35);
        let index = 0;
        if (frame.scrollTop > 0) {
            for (let i = 1; i < cards.length; i++) {
                if (cards[i].getBoundingClientRect().top <= line) index = i;
            }
            if (frame.scrollTop + frame.clientHeight >= frame.scrollHeight - 1) index = cards.length - 1;
        }
        const active = jumps.querySelector('[aria-current]');
        const selected = chips[index];
        if (active !== selected) {
            active?.removeAttribute('aria-current');
            selected.setAttribute('aria-current', 'location');
        }
        // Reveal the chip without moving the editor or stealing keyboard focus.
        if (jumps.scrollWidth > jumps.clientWidth) {
            const chip = selected.getBoundingClientRect();
            const bar = jumps.getBoundingClientRect();
            if (chip.left < bar.left || chip.right > bar.right) {
                jumps.scrollLeft += chip.left - bar.left + (chip.width - bar.width) / 2;
            }
        }
    };
    frame.addEventListener('scroll', syncSection, {signal, passive: true});
    window.addEventListener('resize', syncSection, {signal});

    const activate = (key, focus = false, hash = '') => {
        if (!tabs.length) return;
        const requested = merged.get(key) || key || 'common';
        const known = tabs.some(tab => tab.dataset.tab === requested) ? requested :
            tabs.find(tab => tab.dataset.tab === 'prompt-rechat')?.dataset.tab || tabs[0].dataset.tab;
        for (const link of links) {
            const on = link.dataset.settingsSection === known;
            link.classList.toggle('active', on);
            if (on) link.setAttribute('aria-current', 'page');
            else link.removeAttribute('aria-current');
        }
        const current = tabs.find(tab => tab.dataset.tab === known);
        current.closest('.tab-group').classList.add('active');
        if (focus) current.focus();
        current.scrollIntoView({block: 'nearest', inline: 'nearest'});
        if (known === 'common') current.closest('.tab-groups').scrollLeft = 0;
        for (const panel of panelsBox.children) panel.hidden = panel.dataset.category !== known;
        if (known === 'context-knowledge') updatePreview?.();
        if (!hash) frame.scrollTop = 0;
        syncSection();
        const address = new URL(window.location.href);
        address.searchParams.set('settings_tab', known);
        if (hash || address.hash === '#search-settings' || address.hash.startsWith('#setting-global-')) address.hash = hash;
        history.replaceState(history.state, '', address);
    };
    // Index only rendered editors. Never include saved values, drafts or connector choices.
    const catalog = [];
    const reveal = item => {
        activate(item.category, false, item.id ? '#' + item.id : '');
        if (item.node.classList.contains('is-advanced')) item.node.closest('.st-section')?.classList.add('is-more-open');
        item.node.closest('details')?.setAttribute('open', '');
        const control = item.node.querySelector('input:enabled, select:enabled, textarea:enabled');
        control.focus({preventScroll: true});
        control.scrollIntoView({block: 'center'});
    };
    const followBookmark = () => {
        const item = catalog.find(entry => '#' + entry.id === location.hash);
        if (item) reveal(item);
        else activate(new URLSearchParams(location.search).get('settings_tab'));
    };
    // The inline finder shares the editor catalog with the navigation dialog.
    const bindFinder = box => {
        const field = box.querySelector('input');
        const list = box.querySelector('[role=listbox]');
        let matches = [];
        let active = -1;
        const close = () => {
            field.value = '';
            field.setAttribute('aria-expanded', 'false');
            field.removeAttribute('aria-activedescendant');
            list.hidden = true;
            box.querySelector('[role=status]').textContent = '';
        };
        list.addEventListener('mousedown', event => event.preventDefault());
        box.addEventListener('focusout', event => {
            if (!box.contains(event.relatedTarget)) close();
        });
        const highlight = index => {
            if (!matches.length) return;
            list.children[active]?.setAttribute('aria-selected', 'false');
            active = (index + matches.length) % matches.length;
            const option = list.children[active];
            option.setAttribute('aria-selected', 'true');
            field.setAttribute('aria-activedescendant', option.id);
            option.scrollIntoView({block: 'nearest'});
        };
        const findSettings = () => {
            if (!field.value.trim()) return close();
            field.setAttribute('aria-expanded', 'true');
            list.hidden = false;
            const terms = field.value.toLowerCase().split(/\s+/).filter(Boolean);
            matches = catalog.filter(item => terms.every(term => item.text.includes(term)));
            field.removeAttribute('aria-activedescendant');
            active = -1;
            list.replaceChildren(...matches.map((item, index) => {
                const address = new URL(location.href);
                address.searchParams.set('settings_tab', item.category);
                address.hash = item.id;
                return h('a', {id: list.id + '-' + index, href: address.href, role: 'option', tabindex: -1, 'data-index': index},
                    h('strong', {text: item.label}), h('span', {class: 'synth-muted', text: item.where}));
            }));
            box.querySelector('[role=status]').textContent = matches.length
                ? matches.length + ' found. Use ↑ and ↓ to choose, Enter to open.' : 'No matching settings.';
            highlight(0);
        };
        field.addEventListener('input', findSettings);
        field.addEventListener('keydown', event => {
            if (event.isComposing) return;
            if (list.hidden) return;
            if (event.key === 'Escape') {
                event.preventDefault();
                close();
            } else if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                event.preventDefault();
                highlight(active + (event.key === 'ArrowDown' ? 1 : -1));
            } else if (event.key === 'Enter' && matches[active]) {
                event.preventDefault();
                close();
                reveal(matches[active]);
            }
        });
        list.addEventListener('click', event => {
            const option = event.target.closest('[role=option]');
            if (!option || event.button !== 0 || event.altKey || event.ctrlKey || event.metaKey || event.shiftKey) return;
            event.preventDefault();
            close();
            reveal(matches[Number(option.dataset.index)]);
        });
    };
    bindFinder($('[data-find]'));
    const sharedChance = () => {
        const own = rows.find(row => row.key === 'RPG_COMMENTS_CHANCE')?.read();
        return Number.isInteger(own) ? own : localDefaults.RPG_COMMENTS_CHANCE ?? 20;
    };
    // An unset chance shows the number it inherits. Keep a damaged baseline distinct from both zero and Inherit, including after Discard.
    const invalidSaved = {invalid: true};
    const validChance = item => item?.source === 'default' ? item.value === null && !Object.hasOwn(item, 'invalid_saved')
        : item?.source === 'global' && (!Object.hasOwn(item, 'invalid_saved') || item.invalid_saved === true)
            && Number.isInteger(item.value) && item.value >= 0 && item.value <= 100;
    const chanceControl = (key, id, label) => {
        const shared = key === 'RPG_COMMENTS_CHANCE';
        const fallback = shared ? 'Default' : 'How Often NPCs React To Events';
        const inheritedChance = () => shared ? localDefaults.RPG_COMMENTS_CHANCE ?? 20 : sharedChance();
        const number = h('input', {id, type: 'text', inputmode: 'numeric', style: 'width:5rem;min-height:30px;padding:4px;margin:0', 'aria-describedby': id + '-state'});
        const slider = h('input', {type: 'range', min: 0, max: 100, step: 1, 'aria-label': label, style: 'flex:1;min-width:5rem;height:22px'});
        const state = h('span', {id: id + '-state', class: 'st-help'});
        const inherit = h('button', {type: 'button', class: 'btn-sm', text: shared ? 'Use Default' : 'Inherit', 'aria-label': label + (shared ? ' · Use Default' : ' · Inherit from ' + fallback)});
        const frequency = n => n === 0 ? 'Never' : n <= 3 ? 'Very rare' : n <= 15 ? 'Rare'
            : n <= 35 ? 'Sometimes' : n <= 70 ? 'Often' : n < 100 ? 'Very often' : 'Always';
        // Empty typing is an unfinished draft. Only Inherit requests deletion.
        let value;
        const read = () => value;
        const check = () => typeof value === 'string' ? 'Enter a whole percentage from 0 to 100 or choose ' + inherit.textContent + '.' : '';
        const paint = () => {
            const shown = value === null ? inheritedChance() : value;
            slider.hidden = typeof shown !== 'number';
            slider.disabled = slider.hidden;
            inherit.disabled = value === null;
            state.textContent = value === invalidSaved ? 'Invalid saved value. Enter a percentage or choose ' + inherit.textContent + '.'
                : value === null ? frequency(shown) + (shared ? ' · Default' : ' · Follows ' + fallback) : check() || frequency(value);
            number.placeholder = value === null ? shown : '';
            if (!slider.hidden) {
                slider.value = shown;
                slider.setAttribute('aria-valuetext', shown + '%');
            }
        };
        const write = next => {
            value = next;
            number.value = next === invalidSaved ? '' : next ?? '';
            paint();
        };
        number.addEventListener('input', () => {
            const raw = number.value;
            value = /^(?:0|[1-9][0-9]?|100)$/.test(raw) ? Number(raw) : raw;
            paint();
        });
        slider.addEventListener('input', () => write(slider.valueAsNumber));
        inherit.addEventListener('click', () => { write(null); refresh(); number.focus(); });
        const ticks = [0, 5, 25, 50, 100].map(n => {
            const name = label + ' · ' + n + '%';
            const button = h('button', {type: 'button', class: 'st-chance-tick', text: frequency(n), title: name, 'aria-label': name});
            button.addEventListener('click', () => { write(n); refresh(); });
            return button;
        });
        const style = 'display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:6px';
        const control = h('div', {class: 'st-chance'}, h('div', {style: style + ';justify-content:flex-start'}, slider, number, h('span', {class: 'sc-unit', text: '%'})),
            h('div', {style}, state, inherit), h('div', {style}, ticks));
        return {control, read, write, check, wide: true, follow: paint};
    };

    // The RPG_COMMENTS list as chips. A stored key no event uses any more stays stored but is not shown.
    const eventTags = (id, keys, disabled) => {
        const live = keys.filter(key => commentEvents[key]);
        const input = h('input', {type: 'text', id, disabled, value: '[]'});
        let kept = [];
        const read = () => {
            const on = [...JSON.parse(input.value), ...kept];
            return keys.filter(key => on.includes(key));
        };
        const write = value => {
            let list = value;
            try { list = typeof value === 'string' && value.trim() ? JSON.parse(value) : value; } catch { list = []; }
            list = Array.isArray(list) ? list.map(String) : [];
            kept = list.filter(key => !live.includes(key));
            input.value = JSON.stringify(live.filter(key => list.includes(key)));
        };
        return {control: input, field: input, wide: true, choices: live.map(key => [key, EVENT_NAMES[key] || key.replace(/_/g, ' ')]), read, write};
    };

    // RPG_COMMENTS_RULES: one line per event with its place in the list above, its own chance and its own wait. Blank
    // means the shared chance or the event's built-in wait. The value is the JSON text EventCommentTuning reads.
    const rulesControl = id => {
        const controls = window.SynthSettingControls;
        const events = () => rows.find(row => row.key === 'RPG_COMMENTS');
        const parts = [];
        let others = {};
        const number = (title, max, spec) => {
            const input = h('input', {type: 'number', min: 0, max, step: 1, 'aria-label': title});
            const cell = h('td', {}, input);
            const repaint = controls?.enhance(input, {key: 'event_rule', label: title, ...spec}) || (() => {});
            if (controls) cell.append(controls.reset(input, title, '', () => input.value !== ''));
            return {input, cell, repaint};
        };
        const lines = Object.entries(commentEvents).filter(([key]) => key !== 'quest_updated').map(([key, {event, wait: usual}]) => {
            const name = EVENT_NAMES[key] || key.replace(/_/g, ' ');
            const box = h('input', {type: 'checkbox', role: 'switch', 'aria-label': 'Comment on ' + name});
            const line = h('tr', {}, h('th', {scope: 'row'}, h('label', {class: 'st-rule-event'}, box, name)));
            const ownSlider = {party_changed: 'RPG_COMMENTS_PARTY_CHANCE', overheard_conversation: 'RPG_COMMENTS_OVERHEARD_CHANCE'}[key];
            const chance = ownSlider ? null : number(name + ' · How Often', 100, {control: 'chance', unit: 'percent', fallback: sharedChance});
            const wait = number(name + ' · Wait After', 86400, {unit: 'seconds', fallback: usual});
            line.append(chance?.cell || h('td', {class: 'st-help', text: 'Set by ' + labelFor(ownSlider, labels)}), wait.cell);
            box.addEventListener('change', () => {
                const row = events();
                const list = row.read();
                row.write(box.checked ? [...list, key] : list.filter(item => item !== key));
            });
            parts.push({key, event, box, line, chance, wait});
            return line;
        });
        const follow = () => {
            const list = events()?.read() || [];
            for (const {key, box, line, chance} of parts) {
                box.checked = list.includes(key);
                box.disabled = !events();
                line.classList.toggle('sc-off', !box.checked);
                if (chance) {
                    chance.input.placeholder = sharedChance();
                    chance.repaint();
                }
            }
        };
        const read = () => {
            const rules = {...others};
            for (const {event, chance, wait} of parts) {
                const rule = {};
                if (chance?.input.value) rule.chance = Number(chance.input.value);
                if (wait.input.value) rule.wait = Number(wait.input.value);
                if (Object.keys(rule).length) rules[event] = rule;
            }
            return Object.keys(rules).length ? JSON.stringify(rules) : '';
        };
        const write = value => {
            let rules;
            try { rules = JSON.parse(value || '{}'); } catch { rules = {}; }
            others = {...rules};
            for (const {event, chance, wait} of parts) {
                const rule = rules[event] || {};
                // A chance stored for an event with its own slider is kept as it is.
                if (!chance && rule.chance !== undefined) others[event] = {chance: rule.chance};
                else delete others[event];
                if (chance) chance.input.value = rule.chance ?? '';
                wait.input.value = rule.wait ?? '';
                wait.repaint();
            }
            follow();
        };
        const control = h('div', {id, class: 'st-rules'}, h('table', {}, h('thead', {}, h('tr', {},
            ...['Event', 'How Often', 'Wait After'].map(text => h('th', {scope: 'col', text})))), h('tbody', {}, ...lines)));
        return {control, read, write, follow, wide: true, check: () => control.querySelector('input:invalid') ? 'Fix the marked number.' : ''};
    };

    // One control for a declared setting. Returns {control, read, write}; read() gives the value Save All sends.
    // `field` is the original input that settings-controls.js turns into CHIM's switch, segments, slider or stepper.
    // Saved connectors by edit API entity, for settings that store a plain connector ID.
    let picks = {};
    const pickControl = (id, items, disabled = false) => {
        const select = h('select', {id, disabled}, h('option', {value: '0', text: '— None —'}),
            ...items.map(item => h('option', {value: String(item.id), text: item.label || item.driver || '#' + item.id})));
        return {control: select, connector: true, read: () => Number(select.value), write: value => {
            const text = String(Number(value) || 0);
            if (![...select.options].some(option => option.value === text)) select.append(h('option', {value: text, text: '#' + text + ' (not listed)'}));
            select.value = text;
        }};
    };
    const controlFor = (definition, extra, id, connectors, profiles, musicConnectors) => {
        const type = String(definition.type || 'string');
        const disabled = definition.readonly === true;
        if (extra.pick) return pickControl(id, picks[extra.pick], disabled);
        if (extra.tags && Array.isArray(definition.options)) return eventTags(id, definition.options.map(String), disabled);
        if (extra.rules) return rulesControl(id);
        if (type === 'boolean' && extra.choices) {
            const select = h('select', {id, disabled}, ...extra.choices.map((text, index) => h('option', {value: String(index === 1), text})));
            return {control: select, field: select, read: () => select.value === 'true',
                write: value => { select.value = String(value === true || value === 'true' || value === 1 || value === '1'); }};
        }
        if (type === 'boolean') {
            const box = h('input', {type: 'checkbox', id, disabled});
            if (extra.confirm) box.addEventListener('click', event => { if (box.checked && !window.confirm(extra.confirm)) event.preventDefault(); });
            return {control: box, field: box, read: () => box.checked,
                write: value => { box.checked = value === true || value === 'true' || value === 1 || value === '1'; }};
        }
        const values = extra.values || (Array.isArray(definition.options) ? definition.options.map(String) : null);
        // A list setting: one tick per allowed value; read() gives the ticked values in the declared order.
        if (type === 'selectmultiple' && values) {
            const boxes = values.map(value => h('input', {type: 'checkbox', value, disabled}));
            const control = h('div', {id, class: 'st-context-group'},
                ...boxes.map(box => h('label', {class: 'st-context-option'}, box, h('code', {text: box.value}))));
            return {control, wide: true, read: () => boxes.filter(box => box.checked).map(box => box.value), write: value => {
                let list = value;
                try { list = typeof value === 'string' && value.trim() ? JSON.parse(value) : value; } catch { list = []; }
                const on = Array.isArray(list) ? list.map(String) : [];
                for (const box of boxes) box.checked = on.includes(box.value);
            }};
        }
        if (type.startsWith('foreign:') || values) {
            const offAndInherit = type.startsWith('foreign:core_llm_connector:') && OFF_AND_INHERIT.has(definition.key);
            const emptyLabel = EMPTY_LABELS[definition.key] || '— None —';
            const choices = type.startsWith('foreign:core_profiles:')
                ? [['0', '— None —'], ...profiles.map(item => [String(item.id), item.label || 'Profile #' + item.id])]
                : type.startsWith('foreign:core_music_connector:')
                ? [['0', 'Off'], ...musicConnectors.map(item => [String(item.id), item.label || item.service || 'Music #' + item.id])]
                : offAndInherit
                ? [['', emptyLabel], ['0', 'Off'], ...connectors.map(item => [String(item.id), item.label || item.model || 'LLM #' + item.id])]
                : type.startsWith('foreign:')
                ? [['0', '— None —'], ...connectors.map(item => [String(item.id), item.label || item.model || 'LLM #' + item.id])]
                : values.map(value => [value, extra.names?.[value] ?? value.charAt(0).toUpperCase() + value.slice(1)]);
            const select = h('select', {id, disabled}, ...choices.map(([value, text]) => h('option', {value, text})));
            const numeric = type.startsWith('foreign:') || type === 'integer';
            return {control: select, field: type.startsWith('foreign:') ? null : select,
                connector: type.startsWith('foreign:core_llm_connector:') || type.startsWith('foreign:core_music_connector:'),
                read: () => (offAndInherit && select.value === '' ? '' : (numeric ? Number(select.value) : select.value)),
                write: value => {
                const text = value === null || value === undefined || value === ''
                    ? (offAndInherit ? '' : (numeric ? '0' : ''))
                    : String(value);
                if (![...select.options].some(option => option.value === text)) {
                    select.append(h('option', {value: text, text: text === '' ? emptyLabel : text + ' (not listed)'}));
                }
                select.value = text;
            }};
        }
        if (type === 'integer' || type === 'number') {
            const min = extra.min ?? definition.min ?? definition.minimum;
            const max = extra.max ?? definition.max ?? definition.maximum;
            const input = h('input', {type: 'number', id, disabled, step: type === 'integer' ? '1' : 'any', min, max, inputmode: 'decimal'});
            // The server checks the type only; the classic page's ranges are checked here, before anything is sent.
            const check = () => (input.checkValidity() ? '' : input.validationMessage || 'Enter a number in the allowed range.');
            return {control: input, field: input, check, read: () => (input.value.trim() === '' ? '' : Number(input.value)), write: value => { input.value = value ?? ''; }};
        }
        const long = type === 'longstring';
        const input = long ? h('textarea', {id, disabled, rows: 4, spellcheck: 'true'}) : h('input', {type: type === 'url' ? 'url' : extra.date ? 'date' : 'text', id, disabled});
        return {control: input, read: () => input.value, write: value => { input.value = value === null || value === undefined ? '' : String(value); }};
    };

    // Context Selections: one tick per prompt section, laid out as CHIM's Prompt sections grid (a tile per section under
    // its group's legend, with a count above). The value is the JSON text the classic page stores; the server reads it
    // through synthNormalizePromptContextOptions(). The tile name is the section tag in words; the tag stays in the title.
    const contextControl = (id, disabled) => {
        const catalog = contextOptions.catalog || {};
        const defaults = contextOptions.defaults || {};
        const boxes = {};
        const words = tag => tag.replace(/[<>]/g, '').replace(/_/g, ' ').replace(/\b[a-z]/g, letter => letter.toUpperCase()).replace(/\bNpc\b/g, 'NPC');
        const groups = Object.entries(catalog).map(([bucket, options]) => h('fieldset', {class: 'st-context-group'},
            h('legend', {text: BUCKETS[bucket] || bucket}),
            h('div', {class: 'st-context-tiles'}, ...Object.entries(options).map(([option, meta]) => {
                const box = h('input', {type: 'checkbox', 'data-bucket': bucket, value: option, disabled});
                (boxes[bucket] ||= []).push(box);
                return h('label', {class: 'st-context-option', title: meta.label || option}, box, h('code', {text: words(meta.label || option)}),
                    h('span', {class: 'st-help', text: meta.description || ''}));
            }))));
        const all = () => Object.values(boxes).flat();
        const count = h('p', {class: 'st-context-count'});
        const paintCount = () => { count.textContent = 'Includes ' + all().filter(box => box.checked).length + ' of ' + all().length + ' sections when available.'; };
        groups.forEach(group => group.addEventListener('change', paintCount));
        const read = () => JSON.stringify(Object.fromEntries(Object.keys(catalog).map(bucket =>
            [bucket, (boxes[bucket] || []).filter(box => box.checked).map(box => box.value)])));
        const write = value => {
            let stored = {};
            try { stored = typeof value === 'string' && value.trim() ? JSON.parse(value) : (value && typeof value === 'object' ? value : {}); } catch { stored = {}; }
            stored ??= {};
            for (const [bucket, list] of Object.entries(boxes)) {
                // An absent bucket inherits defaults. A present invalid selection must not enable nearby details.
                const value = stored[bucket];
                let on = Array.isArray(value) ? value : (defaults[bucket] || []);
                if ((bucket === 'enabled_sections' || bucket === 'enabled_nearby_actor_subsections')
                    && Object.hasOwn(stored, bucket)) {
                    on = value && typeof value === 'object' ? Object.values(value) : [];
                }
                for (const box of list) box.checked = on.includes(box.value);
            }
            paintCount();
        };
        return {control: h('div', {class: 'st-context', id}, count, ...groups), read, write, wide: true};
    };

    // A list setting as tiles. Values without a tile are kept; `tiles.more` names the fold that shows the whole comma list.
    const tileControl = (key, definition, tiles, id, label) => {
        const disabled = definition.readonly === true;
        const text = definition.type !== 'selectmultiple';
        const known = new Set(tiles.list.flatMap(([values]) => values));
        const boxes = tiles.list.map(() => h('input', {type: 'checkbox', disabled}));
        const raw = tiles.more ? h('input', {type: 'text', disabled, 'aria-label': tiles.more}) : null;
        let initial = '', list = [];
        const parse = value => [...new Set(listOf(value).flatMap(entry => tiles.splits?.[entry.toLowerCase()] ?? [entry]))];
        const paint = () => {
            const have = new Set(list.map(value => value.toLowerCase()));
            tiles.list.forEach(([values], index) => {
                boxes[index].checked = tiles.keeps ? !values.some(value => have.has(value)) : values.every(value => have.has(value));
            });
        };
        const read = () => {
            if (text) return raw ? raw.value : list.join(', ');
            return (Array.isArray(definition.options) ? definition.options.map(String) : [...known]).filter(value => list.includes(value));
        };
        const show = () => {
            // An undone change gives back the saved text, not a reformatted one.
            const before = parse(initial);
            if (raw) raw.value = before.length === list.length && list.every(value => before.includes(value)) ? initial : list.join(', ');
        };
        boxes.forEach((box, index) => box.addEventListener('change', () => {
            const values = tiles.list[index][0];
            const rest = list.filter(value => !values.includes(value.toLowerCase()));
            list = box.checked === !tiles.keeps ? [...rest, ...values] : rest;
            show();
        }));
        raw?.addEventListener('input', () => { list = parse(raw.value); paint(); });
        const write = value => {
            if (text) {
                initial = String(value ?? '');
                list = parse(initial);
                if (raw) raw.value = initial;
            } else {
                let saved = value;
                try { saved = typeof value === 'string' && value.trim() ? JSON.parse(value) : value; } catch { saved = []; }
                list = Array.isArray(saved) ? saved.map(String) : [];
            }
            paint();
        };
        const control = h('div', {class: 'st-context', id, role: 'group', 'aria-label': label},
            h('div', {class: 'st-context-tiles'}, ...tiles.list.map(([values, name, help], index) =>
                h('label', {class: 'st-context-option', title: values.join(', ')}, boxes[index], h('code', {text: name}), h('span', {class: 'st-help', text: help})))));
        const made = {control, read, write, wide: true};
        if (raw) {
            const typed = value => { raw.value = value; list = parse(value); paint(); };
            control.append(h('details', {class: 'st-tiles-more'}, h('summary', {text: tiles.more}),
                h('div', {class: 'st-pick-field'}, raw, pickButton(key, {read, write: typed}))));
        }
        return made;
    };

    // A comma list as chips: × removes one, Enter or Add puts one in. The saved text returns when a change is undone.
    const chipControl = (definition, id) => {
        const disabled = definition.readonly === true;
        const entry = h('input', {type: 'text', id, disabled, maxlength: 60, placeholder: 'Add a word'});
        const add = h('button', {type: 'button', class: 'btn-sm', text: 'Add', disabled});
        const chips = h('span', {class: 'st-chips'});
        let initial = '', list = [];
        const paint = () => chips.replaceChildren(...list.map((word, index) => {
            const drop = h('button', {type: 'button', class: 'st-chip-drop', text: '×', 'aria-label': 'Remove ' + word, disabled});
            drop.addEventListener('click', () => { list.splice(index, 1); paint(); entry.focus(); refresh(); });
            return h('span', {class: 'st-chip'}, word, drop);
        }));
        const put = () => {
            const have = new Set(list.map(word => word.toLowerCase()));
            for (const word of listOf(entry.value)) if (!have.has(word.toLowerCase())) list.push(word);
            entry.value = '';
            paint();
            refresh();
        };
        add.addEventListener('click', put);
        entry.addEventListener('change', put);
        entry.addEventListener('keydown', event => { if (event.key === 'Enter') { event.preventDefault(); put(); } });
        return {control: h('div', {class: 'st-context st-chip-field'}, chips, h('span', {class: 'st-chip-add'}, entry, add)), wide: true,
            read: () => { const before = listOf(initial); return before.join() === list.join() ? initial : list.join(', '); },
            write: value => { initial = String(value ?? ''); list = listOf(initial); paint(); }};
    };

    const favoritesUrl = url.root('/settings/favorites');
    const favoriteSignal = () => AbortSignal.any ? AbortSignal.any([signal, AbortSignal.timeout(10000)]) : signal;
    const validFavorites = data => data?.ok === true && typeof data.revision === 'string' &&
        /^[a-f0-9]{64}$/.test(data.revision) && Array.isArray(data.favorites) && data.favorites.length <= 60 &&
        data.favorites.every(key => typeof key === 'string' && /^[A-Z][A-Z0-9_]*(?:@[A-Z][A-Z0-9_]*)*$/.test(key)) &&
        new Set(data.favorites).size === data.favorites.length && data.favorites.join(',').length <= 3840;

    // Move the original editors so search, validation and Save All follow the same drafts.
    const mountCommon = (common, saved, byKey, holder) => {
        const list = h('div', {class: 'st-rows'});
        const empty = h('p', {class: 'st-note', text: 'No starred settings yet.'});
        common.querySelector('.st-note').textContent = 'The settings you star. Star a setting on any tab to add it; unstar it to put it back.';
        // Starred settings edited on the Player page are linked, not moved, as in CHIM.
        const elsewhere = h('p', {class: 'st-note', hidden: true});
        common.querySelector('.st-jumps').replaceWith(elsewhere, empty, list);
        const notice = h('p', {class: 'synth-status', role: 'status', hidden: true});
        panelsBox.before(notice);
        const homes = new Map();
        const place = () => {
            for (const [key, {row, marker, category, where, star}] of homes) {
                const on = saved.favorites.includes(key);
                if (!on && row.category === 'common') marker.after(row.node);
                row.category = on ? 'common' : category;
                row.where = on ? 'Common' : where;
                star.textContent = on ? '★' : '☆';
                star.title = on ? 'Remove from Common' : 'Add to Common';
                star.setAttribute('aria-pressed', String(on));
            }
            let index = 0;
            for (const key of saved.favorites) {
                const home = homes.get(key);
                if (!home) continue;
                const next = list.children[index++];
                if (next !== home.row.node) list.insertBefore(home.row.node, next || null);
            }
            const linked = saved.favorites.filter(key => Object.hasOwn(PLAYER_ROWS, key));
            elsewhere.hidden = !linked.length;
            elsewhere.replaceChildren('Also starred, on the ', h('a', {href: url.ui('/configuration', {tab: 'player'}), text: 'Player'}),
                ' page: ' + linked.map(key => PLAYER_ROWS[key]).join(', ') + '.');
            empty.hidden = index > 0 || linked.length > 0;
            // A group, or a whole section with its jump chip, leaves the page while all its rows are on Common.
            for (const {box, list: groupRows} of groupBoxes) box.hidden = !groupRows.querySelector('.st-row');
            for (const chip of panelsBox.querySelectorAll('.st-jump-chip')) {
                if (chip.card.matches('.st-section')) chip.hidden = chip.card.hidden = !chip.card.querySelector('.st-row, .st-mode-holder');
            }
            refresh();
            syncSection();
        };

        // A lost acknowledgement may have committed. Read once and never replay the click.
        const toggle = async (key, star) => {
            if (favoritePending || panelsBox.inert || star.disabled || signal.aborted) return;
            favoritePending = true;
            notice.hidden = true;
            const favorite = !saved.favorites.includes(key);
            const expected = saved.revision;
            const next = favorite ? [...saved.favorites, key] : saved.favorites.filter(item => item !== key);
            const focused = document.activeElement === star;
            for (const home of homes.values()) home.star.disabled = true;
            let locked = false;
            try {
                const result = await api.json(favoritesUrl, {method: 'POST', purpose: api.EDIT, signal: favoriteSignal(),
                    body: {expected, key, favorite}});
                if (!validFavorites(result) || result.revision === expected || !same(result.favorites, next)) throw new Error();
                saved = result;
            } catch (error) {
                if (signal.aborted) return;
                let message = 'Common could not be updated. Reload Settings before trying again.';
                locked = true;
                if (error.status === 403) message = 'You do not have permission to change Common.';
                else if (error.status === 400) {
                    locked = false;
                    message = 'This change was refused. Check the setting and the 60-star limit.';
                } else if (error.status !== 404) {
                    const latest = await api.json(favoritesUrl, {signal: favoriteSignal()}).catch(() => null);
                    if (validFavorites(latest)) {
                        saved = latest;
                        locked = false;
                        message = 'Common was refreshed. Check your stars before trying again.';
                    }
                }
                notice.hidden = false;
                status(notice, message, 'error');
            }
            if (signal.aborted) return;
            place();
            favoritePending = false;
            for (const home of homes.values()) home.star.disabled = locked;
            if (focused && document.activeElement === document.body) {
                if (!locked && star.getClientRects().length) star.focus();
                else tabs.find(tab => tab.hasAttribute('aria-current'))?.focus();
            }
        };
        // Chat Mode stars like a setting; its row redraws itself, so it picks the star up from the holder.
        for (const row of [{key: 'CHAT_MODE', label: 'Chat Mode', node: holder, category: 'global-connectors', where: 'Models › Chat'}, ...catalog]) {
            if (row.node !== holder && !separate(row) && byKey[row.key].readonly !== false) continue;
            const marker = document.createComment('home');
            row.node.before(marker);
            const star = h('button', {type: 'button', class: 'btn-sm', 'data-favorite': '',
                'aria-label': 'Show ' + row.label + ' on the Common tab'});
            star.addEventListener('click', () => toggle(starKey(row), star));
            if (row.node === holder) holder.star = star;
            row.node.querySelector('.st-row-head')?.prepend(star);
            homes.set(starKey(row), {row, marker, category: row.category, where: row.where, star});
        }
        place();
    };

    // Only fixed choices, switches and bounded integers. Never infer portability from presets or schema alone.
    const portable = new Map();
    const switches = new Set([
        'COMPACT_NPC_CONTEXT_HISTORY', 'SHORT_TERM_MEMORY_IN_COMPACT_CHAT', 'PROMPT_HEAD_MARKDOWN_ENABLED',
        'ENFORCE_STRICT_RECHAT_RESPONSE', 'GROUND_ITEMS_DESCRIPTIONS_ONLY', 'INVENTORY_ITEMS_DESCRIPTIONS_ONLY',
        'HIDE_AMBIENT_COMBAT', 'PROMPT_TIMESTAMP', 'SHORTER_NEARBY_ITEM_LIST',
    ]);
    const accepts = (key, type, options, extra, definition = {}) => {
        if (switches.has(key) && type === 'boolean') return value => typeof value === 'boolean';
        if (['RECHAT_MODE', 'WORLDKNOWLEDGE_AMOUNT'].includes(key) && type === 'select' && Array.isArray(options)) {
            return value => extra.values.includes(value) && options.includes(value);
        }
        if (key === 'WORLDKNOWLEDGE_RESULT_LIMIT' && type === 'integer') {
            return value => Number.isInteger(value) && extra.values.includes(String(value));
        }
        if (key === 'BGL_LETTER_TRAVEL_HOURS' && type === 'integer') {
            const lo = extra.min ?? definition.min ?? definition.minimum;
            const hi = extra.max ?? definition.max ?? definition.maximum;
            return value => Number.isInteger(value) && (lo == null || value >= lo) && (hi == null || value <= hi);
        }
    };

    const exportButton = $('[data-export-globals]');
    const importButton = $('[data-import-globals]');
    const transferStatus = $('[data-transfer-status]');
    const review = $('[data-review-globals]');
    const envelope = {format: 'SYNTH-settings', version: 1, scope: 'globals'};
    let choosing = false;
    let pending = null;

    exportButton?.addEventListener('click', () => {
        if (busy || signal.aborted) return;
        const data = {};
        for (const [key, {row, valid}] of portable) {
            if (valid(row.saved)) data[key] = row.saved;
        }
        if (!Object.keys(data).length) return status(transferStatus, 'No portable saved values available.', 'error');
        const link = h('a', {download: 'SYNTH_Global_Settings.json'});
        link.href = URL.createObjectURL(new Blob([JSON.stringify({...envelope, data}, null, 2)], {type: 'application/json'}));
        link.click();
        setTimeout(() => URL.revokeObjectURL(link.href), 30000);
        status(transferStatus, 'Exported portable saved settings. Drafts, prompts and connections were excluded.');
    });

    // Check again after file selection, asynchronous reading and explicit review.
    const mayImport = () => {
        if (signal.aborted || busy) return false;
        if (!dirtyRows().length) return true;
        status(transferStatus, 'Save your changes or reload before importing.', 'error');
        return false;
    };
    importButton?.addEventListener('click', () => {
        if (!mayImport() || choosing || review.open) return;
        const picker = h('input', {type: 'file', accept: '.json,application/json'});
        const baseline = new Map(revisions);
        picker.addEventListener('change', async () => {
            const file = picker.files[0];
            if (!file || !mayImport()) return;
            choosing = true;
            refresh();
            try {
                if (file.size > 512 * 1024) throw new Error();
                const bytes = await file.arrayBuffer();
                if (!mayImport()) return;
                if (rows.some(row => baseline.get(row.key) !== revisions.get(row.key))) {
                    return status(transferStatus, 'Settings changed. Choose the file again.', 'error');
                }
                const parsed = JSON.parse(new TextDecoder('utf-8', {fatal: true}).decode(bytes));
                const data = parsed?.data;
                if (!data || typeof data !== 'object' || Array.isArray(data) ||
                    Object.entries(envelope).some(([key, value]) => parsed[key] !== value)) throw new Error();
                const changes = [];
                const skipped = [];
                for (const [key, value] of Object.entries(data)) {
                    const entry = portable.get(key);
                    if (!entry) { skipped.push(key.slice(0, 64)); continue; }
                    const {row, valid} = entry;
                    if (!valid(value) || !valid(row.saved)) {
                        return status(transferStatus, 'Invalid setting: ' + row.label + '. Nothing imported.', 'error');
                    }
                    if (!same(row.saved, value)) changes.push({row, value});
                }
                const note = skipped.length ? ' Skipped ' + skipped.length + ': ' + skipped.slice(0, 5).join(', ') +
                    (skipped.length > 5 ? '…' : '') : '';
                if (!changes.length) return status(transferStatus, 'No portable changes.' + note);
                status(transferStatus, '');
                $('[data-transfer-summary]').textContent = file.name + ' · ' + changes.length +
                    (changes.length === 1 ? ' change.' : ' changes.') + note;
                $('[data-transfer-list]').replaceChildren(...changes.map(({row, value}) =>
                    h('li', {text: row.label + ': ' + row.saved + ' → ' + value})));
                pending = changes;
                review.showModal();
            } catch {
                status(transferStatus, 'Choose a valid SYNTH Global Settings v1 JSON file up to 512 KiB.', 'error');
            } finally {
                choosing = false;
                refresh();
            }
        }, {once: true});
        picker.click();
    });
    styleDialogFrame(review, () => review.close());
    review?.addEventListener('close', () => {
        if (review.open || signal.aborted) return;
        const target = pending || saveAll.disabled ? importButton : saveAll;
        pending = null;
        target.focus();
    });
    $('[data-stage-globals]')?.addEventListener('click', () => {
        review.close();
        if (!pending || !mayImport()) return;
        for (const {row, value} of pending) row.write(value);
        pending = null;
        refresh();
        transferStatus.dataset.staged = 'true';
        status(transferStatus, 'Changes staged. Use Save All to save them.');
    });

    // vrOff: settings the connected Fallout 4 VR game cannot use; empty unless VR is the connected lane.
    // Models rows show the chosen connector and a Choose… button, as in CHIM; the native select stays the value holder
    // and opens in place while choosing. Returns the repaint for programmatic writes.
    const connectorChooser = (select, label, key, note = '') => {
        const current = h('span', {class: 'st-cx-current'});
        const choose = h('button', {type: 'button', class: 'btn-sm st-cx-choose', text: 'Choose…', 'aria-label': 'Choose ' + label});
        select.classList.add('st-cx-native');
        select.after(current, choose);
        const paint = () => {
            const option = select.selectedOptions[0];
            const offAndInherit = OFF_AND_INHERIT.has(key);
            const explicitOff = offAndInherit && option?.value === '0';
            const unset = !option || (offAndInherit ? option.value === '' : option.value === '0');
            const from = unset ? inherited(key) : null;
            const fallbackText = explicitOff ? 'Off' : (unset ? (EMPTY_LABELS[key] || (option?.textContent === 'Off' ? 'Off' : 'Not set')) : option.textContent);
            const [text, via] = from || [fallbackText, note];
            current.replaceChildren(h('span', {class: 'st-cx-name'}, text, via ? h('span', {class: 'st-cx-via', text: ' · ' + via}) : ''));
            current.title = text + (via ? ' · ' + via : '');
            current.classList.toggle('is-muted', unset || explicitOff);
            choose.disabled = select.disabled;
        };
        const close = () => { select.closest('.st-row').classList.remove('is-choosing'); paint(); };
        choose.addEventListener('click', () => {
            select.closest('.st-row').classList.add('is-choosing');
            select.focus();
            select.showPicker?.();
        });
        select.addEventListener('change', close);
        select.addEventListener('blur', close);
        return paint;
    };

    // Settings > Models > Chat: one compact row per chat mode (edit API entity chat-mode), and the Chat Mode in use, drawn
    // into `holder`: it sits above the modes until it is starred onto Common.
    // Records, not settings: every change is written at once, then the list is read again. Standard cannot be deleted.
    const MODE_ICONS = {chat: '💬', bolt: '⚡', shield: '🛡️', star: '⭐', heart: '❤️', brain: '🧠', moon: '🌙', sun: '☀️'};
    const MODE_LIMIT = 8;
    let llmConnectors = [];
    const chatModesBox = holder => {
        const modesUrl = url.edit('/chat-mode');
        const box = h('div', {class: 'st-modes'});
        let modes = null, selection = '', writing = false, message = '', problem = false, adding = false;
        const say = (text, bad = false) => { message = text; problem = bad; };
        const load = async () => {
            try {
                const [list, chosen] = await Promise.all([
                    api.json(modesUrl + '?limit=' + MODE_LIMIT + '&order=position', {signal}),
                    api.json(modesUrl + '/selection', {signal}),
                ]);
                modes = Array.isArray(list.items) ? list.items : [];
                selection = typeof chosen.selected === 'string' ? chosen.selected : '';
            } catch (error) {
                if (error?.name === 'AbortError') return;
                if (modes === null) say('Chat modes could not be read. Reload Settings to edit them.', true);
            }
            paint();
        };
        // One locked write (or a pair, for a move), then a fresh read.
        const run = async (work, done) => {
            if (writing) return;
            writing = true;
            say('Saving…');
            paint();
            try {
                await work();
                say(done);
            } catch (error) {
                if (error?.name === 'AbortError') return;
                say(error.unknown ? 'The server did not confirm the change. Reload to see whether it was saved.' : error.message, true);
            }
            writing = false;
            await load();
        };
        const send = (target, options) => api.json(target, {...options, purpose: api.EDIT, signal});
        const write = (target, options, done) => run(() => send(target, options), done);
        const patch = (mode, values, done) => write(modesUrl + '/' + encodeURIComponent(mode.id), {method: 'PATCH', body: values}, done);
        const modeRow = (mode, index) => {
            const label = mode.name || 'chat mode';
            const name = h('input', {type: 'text', class: 'st-mode-name', value: mode.name, maxlength: 40, required: true, 'aria-label': 'Name of ' + label});
            name.addEventListener('change', () => {
                const value = name.value.trim();
                if (!value) { name.value = mode.name; say('A chat mode needs a name.', true); paint(); return; }
                if (value !== mode.name) patch(mode, {name: value}, value + ' saved.');
            });
            const connector = h('select', {class: 'st-mode-connector', 'aria-label': 'Model for ' + label},
                h('option', {value: '', text: mode.mode_key === 'standard' ? 'Not selected' : 'Use Standard'}),
                llmConnectors.map(item => h('option', {value: String(item.id), text: item.label || item.model || 'LLM #' + item.id})));
            connector.value = mode.connector_id === null || mode.connector_id === undefined ? '' : String(mode.connector_id);
            connector.addEventListener('change', () => patch(mode, {connector_id: connector.value === '' ? null : Number(connector.value)}, label + ' saved.'));
            const icon = h('select', {'aria-label': 'Icon for ' + label},
                Object.entries(MODE_ICONS).map(([key, glyph]) => h('option', {value: key, text: glyph + ' ' + key.charAt(0).toUpperCase() + key.slice(1)})));
            if (!Object.hasOwn(MODE_ICONS, mode.icon)) icon.prepend(h('option', {value: mode.icon, text: mode.icon}));
            icon.value = mode.icon;
            icon.addEventListener('change', () => patch(mode, {icon: icon.value}, label + ' saved.'));
            const valid = /^#[0-9a-fA-F]{6}$/.test(mode.color || '');
            const color = h('input', {type: 'color', class: 'st-mode-color', value: valid ? mode.color : '#808080', 'aria-label': 'Colour for ' + label});
            color.addEventListener('change', () => patch(mode, {color: color.value}, label + ' saved.'));
            const rotation = h('input', {type: 'checkbox', checked: !!mode.in_rotation});
            rotation.addEventListener('change', () => patch(mode, {in_rotation: rotation.checked}, label + ' saved.'));
            // Moving swaps the two positions, so the order stays as shown.
            const move = step => {
                const other = modes[index + step];
                if (!other) return;
                const at = id => modesUrl + '/' + encodeURIComponent(id);
                run(async () => {
                    await send(at(mode.id), {method: 'PATCH', body: {position: Number(other.position)}});
                    if (Number(other.position) !== Number(mode.position)) {
                        await send(at(other.id), {method: 'PATCH', body: {position: Number(mode.position)}});
                    }
                }, label + ' moved.');
            };
            const up = h('button', {type: 'button', class: 'btn-sm', text: '↑', 'aria-label': 'Move ' + label + ' up', disabled: index === 0});
            const down = h('button', {type: 'button', class: 'btn-sm', text: '↓', 'aria-label': 'Move ' + label + ' down', disabled: index === modes.length - 1});
            up.addEventListener('click', () => move(-1));
            down.addEventListener('click', () => move(1));
            const remove = mode.mode_key === 'standard' ? '' : h('button', {type: 'button', class: 'btn-sm', text: 'Delete', 'aria-label': 'Delete ' + label});
            remove && remove.addEventListener('click', () => {
                if (window.confirm('Delete ' + label + '? Replies that used it go back to Standard.')) {
                    write(modesUrl + '/' + encodeURIComponent(mode.id), {method: 'DELETE'}, label + ' deleted.');
                }
            });
            return h('li', {class: 'st-mode', 'data-mode-id': mode.id},
                h('span', {class: 'st-mode-title'}, h('span', {class: 'st-mode-icon', 'aria-hidden': 'true', text: MODE_ICONS[mode.icon] || MODE_ICONS.chat,
                    style: valid ? '--mode-color:' + mode.color : ''}), name),
                h('span', {class: 'st-mode-controls'}, connector, icon, color,
                    h('label', {class: 'st-mode-rotate'}, rotation, ' In Rotation'), h('span', {class: 'st-mode-actions'}, up, down, remove)));
        };
        // The Chat Mode in use: Model Slots (each profile's own model), one mode, or Rotate among In Rotation modes.
        const chatModeRow = () => {
            const choices = [['', 'Model Slots'], ...modes.map(mode => [mode.mode_key, mode.name]), ['rotate', 'Rotate']];
            const select = h('select', {id: 'st-chat-mode'}, choices.map(([value, text]) => h('option', {value, text})));
            if (!choices.some(([value]) => value === selection)) select.append(h('option', {value: selection, text: 'Deleted mode (uses Standard)'}));
            select.value = selection;
            const row = h('div', {class: 'st-row st-chat-mode'}, h('div', {class: 'st-row-head'}, holder.star || '', h('label', {for: 'st-chat-mode', class: 'st-label', text: 'Chat Mode'})),
                select, h('p', {class: 'st-help', text: 'Chat mode NPCs use for replies. Rotate picks one In Rotation mode at random for each exchange. Saved as you change it.'}),
                box.parentElement?.contains(holder) ? '' : h('p', {class: 'st-note st-mode-status' + (problem ? ' is-error' : ''), role: 'status', text: message}));
            window.SynthSettingControls?.enhance(select, {key: 'chat_mode', label: 'Chat Mode', choice: true});
            select.addEventListener('change', () => write(modesUrl + '/selection', {method: 'PATCH', body: {key: select.value}},
                (select.selectedOptions[0]?.textContent || 'Model Slots') + ' is now in use.'));
            return row;
        };
        const paint = () => {
            const focusId = document.activeElement?.closest?.('[data-mode-id]')?.dataset.modeId;
            const parts = [];
            if (modes !== null) {
                const full = modes.length >= MODE_LIMIT;
                const add = adding
                    ? [h('input', {type: 'text', class: 'st-mode-name', 'data-mode-new': '', maxlength: 40, placeholder: 'Mode name', 'aria-label': 'New chat mode name'}),
                        h('button', {type: 'button', class: 'btn-sm', 'data-mode-create': '', text: 'Add'}),
                        h('button', {type: 'button', class: 'btn-sm', 'data-mode-cancel': '', text: 'Cancel'})]
                    : [h('button', {type: 'button', class: 'btn-sm', 'data-mode-add': '', text: 'Add Mode', disabled: full})];
                holder.replaceChildren(chatModeRow());
                parts.push(h('div', {class: 'st-modes-head'}, h('h3', {class: 'st-group-title', id: 'st-modes-title', text: 'Chat Modes'}),
                        h('span', {class: 'st-note', text: 'Chat modes save as you change them. With Chat Mode on Rotate, each exchange picks one In Rotation mode at random.'})),
                    h('ul', {class: 'st-mode-list', 'aria-labelledby': 'st-modes-title'}, modes.map(modeRow)),
                    h('div', {class: 'st-mode-add'}, ...add, h('span', {class: 'st-note', text: 'Up to ' + MODE_LIMIT + ' chat modes.'})));
            }
            parts.push(h('p', {class: 'st-note st-mode-status' + (problem ? ' is-error' : ''), role: 'status', text: message}));
            box.replaceChildren(...parts);
            for (const control of [...box.querySelectorAll('input, select, button'), ...holder.querySelectorAll('select, button:not([data-favorite])')]) control.disabled ||= writing;
            if (adding && !writing) box.querySelector('[data-mode-new]')?.focus();
            else if (focusId) box.querySelector('[data-mode-id="' + CSS.escape(focusId) + '"] .st-mode-name')?.focus();
        };
        box.addEventListener('click', event => {
            if (event.target.closest('[data-mode-add]')) { adding = true; paint(); }
            else if (event.target.closest('[data-mode-cancel]')) { adding = false; paint(); }
            else if (event.target.closest('[data-mode-create]')) {
                const name = box.querySelector('[data-mode-new]').value.trim();
                if (!name) { say('A chat mode needs a name.', true); paint(); return; }
                adding = false;
                write(modesUrl, {method: 'POST', body: {name}}, name + ' added.');
            }
        });
        box.addEventListener('keydown', event => {
            if (event.key === 'Enter' && event.target.matches('[data-mode-new]')) {
                event.preventDefault();
                box.querySelector('[data-mode-create]').click();
            }
        });
        load();
        return box;
    };

    // Narration fields CHIM keeps in Global Settings: [label, description]. They save with one PATCH /narrator/settings.
    const NARRATION = {
        inline_narration_mode: ['NPC Stage Directions', 'Hide a short action before an NPC\'s words, show it in subtitles, or speak it.'],
        remove_asterisks_from_npc_output: ['Remove Actions From NPC Speech', 'Removes *actions* from what NPCs say aloud.'],
        preserve_asterisks_in_context: ['Keep Stage Directions In History', 'Keeps stage directions in dialogue history so NPCs can recall them.'],
        // Three choices over two stored switches: this one and read_player_actions_as_typed.
        remove_asterisks_from_player_input: ['Your *Action* Text', 'How your own voice handles text between asterisks. Subtitles and history keep what you typed.'],
        remove_player_autochat_asterisks: ['Remove Actions From Auto Chat', 'Removes text between asterisks from the lines Auto Chat writes for you.'],
    };
    const INLINE_MODES = [['disabled', 'Off'], ['text_only', 'Subtitles Only'], ['npc', 'NPC Voice'], ['narrator', 'Narrator Voice']];
    let narration = null;
    const narrationRow = (key, extra, category, sectionTitle, tab) => {
        const field = key.slice('narrator:'.length);
        if (!narration || !Object.hasOwn(narration.settings, field) || !NARRATION[field]) return null;
        const {id} = destinations.get(key);
        const [label, help] = NARRATION[field];
        const value = narration.settings[field];
        let field_, read, write;
        let toSettings = next => ({[field]: next});
        let fromSettings = settings => settings[field];
        if (field === 'inline_narration_mode') {
            const modes = INLINE_MODES.filter(([mode]) => narration.modes.includes(mode));
            field_ = h('select', {id}, modes.map(([mode, text]) => h('option', {value: mode, text})));
            read = () => field_.value;
            write = next => {
                if (![...field_.options].some(option => option.value === next)) field_.append(h('option', {value: next, text: next}));
                field_.value = next;
            };
        } else if (field === 'remove_asterisks_from_player_input') {
            const choices = [['typed', 'Read As Typed'], ['words', 'Say The Words, Drop The Asterisks'], ['skip', 'Skip *Actions*']];
            field_ = h('select', {id}, choices.map(([choice, text]) => h('option', {value: choice, text})));
            read = () => field_.value;
            write = next => { field_.value = next; };
            toSettings = next => ({remove_asterisks_from_player_input: next === 'skip', read_player_actions_as_typed: next === 'typed'});
            fromSettings = settings => settings.remove_asterisks_from_player_input ? 'skip' : settings.read_player_actions_as_typed ? 'typed' : 'words';
        } else if (typeof value === 'boolean') {
            field_ = h('input', {type: 'checkbox', id});
            read = () => field_.checked;
            write = next => { field_.checked = next === true; };
        } else {
            return null;
        }
        const node = h('div', {class: 'st-row' + (extra.wide ? ' is-wide' : '') + (extra.more ? ' is-advanced' : ''), 'data-key': key},
            h('div', {class: 'st-row-head'}, h('label', {for: id, class: 'st-label', text: label})), field_,
            h('p', {class: 'st-help', text: help}), h('p', {class: 'st-row-error', role: 'alert', hidden: true}));
        const repaint = window.SynthSettingControls?.enhance(field_, {key, label, choice: field_.tagName === 'SELECT'}) || (() => {});
        write(fromSettings(narration.settings));
        repaint();
        const row = {key, category, node, narration: field, toSettings, fromSettings, read, write: next => { write(next); repaint(); }, check: () => '', saved: read()};
        rows.push(row);
        const where = tab.querySelector('.tab-label').textContent + ' › ' + sectionTitle;
        catalog.push(Object.assign(row, {id, label, where, text: [label, where, help].join(' ').toLowerCase()}));
        return row;
    };

    // Models > NPC Voice: the default profile's voice connector, which other profiles may replace.
    let voiceProfile = null;
    const npcVoiceRow = (category, sectionTitle, tab) => {
        if (!voiceProfile || !validRevision(voiceProfile.revision)) return null;
        const {id} = destinations.get(NPC_VOICE);
        const label = 'NPC Voice';
        const help = 'Speaks for NPCs on the default profile. Other profiles can choose their own on the Profiles page.';
        const made = pickControl(id, picks['tts-connector']);
        const node = h('div', {class: 'st-row', 'data-key': NPC_VOICE}, h('div', {class: 'st-row-head'}, h('label', {for: id, class: 'st-label', text: label})),
            made.control, h('p', {class: 'st-help', text: help}), h('p', {class: 'st-row-error', role: 'alert', hidden: true}));
        const repaint = connectorChooser(made.control, label, NPC_VOICE, 'default profile');
        made.write(voiceProfile.tts_connector_id);
        repaint();
        const row = {key: NPC_VOICE, category, node, profile: 'tts_connector_id', choice: repaint, read: made.read,
            write: value => { made.write(value); repaint(); }, check: () => '', saved: made.read()};
        rows.push(row);
        const where = tab.querySelector('.tab-label').textContent + ' › ' + sectionTitle;
        catalog.push(Object.assign(row, {id, label, where, text: [label, where, help].join(' ').toLowerCase()}));
        return row;
    };

    const render = (definitions, values, connectors, favorites, profiles, vrOff, musicConnectors) => {
        const byKey = Object.fromEntries(definitions.map(definition => [definition.key, definition]));
        llmConnectors = connectors;
        const modeHolder = h('div', {class: 'st-mode-holder'});
        const valueOf = Object.fromEntries(values.map(item => [item.key, item]));
        const shortcuts = h('div', {class: 'st-jumps'});
        const common = h('section', {class: 'st-panel', 'data-category': 'common', 'aria-labelledby': 'st-tab-common', hidden: true},
            h('div', {class: 'synth-card st-card'}, h('h2', {text: 'Common Settings'}),
                h('p', {class: 'st-note', text: 'Jump to a setting in its category.'}), shortcuts));
        panelsBox.append(common);
        // Models > Voice, Vision And Music: the row list, the read-only Player Voice row that links to its page, and the
        // connector links below. A voice name that cannot be read says so.
        const voiceRows = () => {
            const tab = name => url.ui('/configuration', {tab: name});
            const current = h('span', {class: 'st-cx-current is-muted', text: 'Loading…'});
            const show = value => {
                current.textContent = value || 'Not set';
                current.classList.toggle('is-muted', !value);
            };
            api.json(url.root('/player/summary'), {signal}).then(answer => {
                const id = answer?.voice?.tts_connector_id;
                const item = picks['tts-connector'].find(voice => String(voice.id) === String(id));
                show(id === '' ? 'Off' : !id || String(id) === '0' ? null : item?.label || item?.driver || '#' + id);
            }).catch(error => { if (error?.name !== 'AbortError') show('Could not be read'); });
            const player = h('div', {class: 'st-row st-voice-row'}, h('div', {class: 'st-row-head'}, h('span', {class: 'st-label', text: 'Player Voice'})),
                current, h('a', {class: 'st-cx-link', href: tab('player'), text: 'Player'}));
            const list = h('div', {class: 'st-rows'});
            return {group: h('div', {class: 'st-group st-voice'}, list), list, player, links: h('p', {class: 'st-cx-links'}, h('a', {href: tab('sttcfg'), text: 'STT Connectors'}), ' · ', h('a', {href: tab('ttscfg'), text: 'TTS Connectors'}),
                    ' · ', h('a', {href: tab('ittcfg'), text: 'ITT Connectors'}), ' · ', h('a', {href: tab('musiccfg'), text: 'Music Connectors'}))};
        };
        // One editor row: the label (with Common's star), CHIM's control and the description.
        const settingRow = (key, extra, category, sectionTitle, tab) => {
            if (key.startsWith('narrator:')) return narrationRow(key, extra, category, sectionTitle, tab);
            if (key === NPC_VOICE) return npcVoiceRow(category, sectionTitle, tab);
            const definition = byKey[key];
            if (!definition || definition.npc_only) return null;
            const {id, aliases} = destinations.get(key);
            const label = labelFor(key, labels);
            const chance = chances.has(key);
            if (chance && (!configVersioned || definition.type !== 'integer' || definition.readonly !== false
                || definition.default !== null || definition.global_only !== false || !validChance(valueOf[key])
                || !validRevision(valueOf[key].revision))) return null;
            const made = chance ? chanceControl(key, id, label) : key === CONTEXT ? contextControl(id, definition.readonly === true)
                : extra.tiles ? tileControl(key, definition, extra.tiles, id, label) : extra.chips ? chipControl(definition, id) : controlFor(definition, extra, id, connectors, profiles, musicConnectors);
            const node = h('div', {class: 'st-row' + (made.wide || definition.type === 'longstring' ? ' is-wide' : '') + (extra.more ? ' is-advanced' : ''), 'data-key': key},
                h('div', {class: 'st-row-head'}, h('label', {for: id, class: 'st-label', text: label})),
                made.control,
                key === CONTEXT ? h('p', {class: 'st-help', text: 'Untick a section to keep it out of NPC replies.'})
                    : extra.help || definition.description ? h('p', {class: 'st-help', text: extra.help || definition.description.replace(/<[^>]*>/g, ' ')}) : '',
                h('p', {class: 'st-row-error', role: 'alert', hidden: true}));
            let repaint = () => {};
            if (made.field && window.SynthSettingControls) {
                repaint = SynthSettingControls.enhance(made.field, {key, label, choice: made.field.tagName === 'SELECT', unit: extra.unit, presets: extra.presets,
                    control: extra.control, tags: Boolean(made.choices), choices: made.choices, schema: {}});
                if (made.field.parentElement?.classList.contains('sc-slider')) node.classList.add('is-wide');
            } else if (made.connector) {
                repaint = connectorChooser(made.control, label, key);
            }
            if (PICKERS.includes(key)) {
                const field = h('div', {class: 'st-pick-field'});
                made.control.replaceWith(field);
                field.append(made.control, pickButton(key, made));
            }
            const item = valueOf[key];
            made.write(chance && item.invalid_saved ? invalidSaved : item?.value ?? definition.default ?? (chance ? null : localDefaults[key]));
            repaint();
            // Lock after write, which re-enables a chance control's parts. Out of search, Common and import; flat keeps the value.
            if (vrOff.has(key)) {
                for (const control of node.querySelectorAll('input, select, textarea, button')) control.disabled = true;
                node.classList.add('is-vr-unavailable');
                node.querySelector('.st-row-head').append(h('span', {class: 'st-tag', text: 'Flat Only',
                    title: 'Fallout 4 VR is connected and cannot use this feature.'}));
                repaint();
            }
            if (configVersioned && validRevision(item?.revision) && Object.hasOwn(item, 'value')) {
                revisions.set(key, item.revision);
            }
            const write = value => { made.write(value); repaint(); };
            const row = {key, category, node, choice: made.connector ? repaint : made.follow, foreign: definition.type?.startsWith('foreign:'), read: made.read, write, check: made.check || (() => ''), saved: made.read()};
            // A null default has no preset value. After input, even an empty or incomplete number must face validation.
            if (made.control.type === 'number' && revisions.has(key) && item.source === 'default' && item.value === null) {
                row.unsetNumber = true;
                made.control.addEventListener('input', () => { row.unsetNumber = false; });
            }
            rows.push(row);
            if (!definition.readonly && node.querySelector('input:enabled, select:enabled, textarea:enabled')) {
                const valid = accepts(key, definition.type, definition.options, extra, definition);
                // Unset switches have a null server default and display as off.
                if (valid && revisions.has(key) && definition.global_only === true &&
                    (same(item.value, row.saved) || (item.value === null && definition.type === 'boolean'))) {
                    portable.set(key, {row, valid});
                }
                const where = tab.querySelector('.tab-label').textContent + ' › ' + sectionTitle;
                const text = [label, key, where, aliases, node.querySelector('.st-help')?.textContent].join(' ').toLowerCase();
                catalog.push(Object.assign(row, {id, label, where, text}));
            }
            return row;
        };
        for (const [category, sections] of Object.entries(LAYOUT)) {
            const tab = allTabs.find(item => item.dataset.tab === category);
            if (!tab) continue;
            const panel = h('div', {class: 'st-panel', id: 'st-panel-' + category, role: 'region', 'aria-labelledby': tab.id, 'data-category': category, hidden: true});
            const chips = [];
            for (const [title, icon, groups] of sections) {
                const start = catalog.length;
                const card = h('section', {class: 'synth-card st-card st-section', 'data-section': title});
                const heading = h('h2', {text: title, tabindex: -1});
                card.append(heading);
                const advanced = [];
                const voice = category === 'global-connectors' && title === VOICE ? voiceRows() : null;
                if (voice) card.append(voice.group);
                for (const [groupTitle, note, keys] of groups) {
                    const list = voice ? voice.list : h('div', {class: 'st-rows'});
                    for (const entry of keys) {
                        const [key, extra] = Array.isArray(entry) ? entry : [entry, {}];
                        const row = settingRow(key, extra, category, title, tab);
                        const parent = extra.under && rows.find(item => item.key === extra.under);
                        if (row && parent) {
                            let group = folds.find(item => item.key === extra.under);
                            if (!group) {
                                const state = h('span', {class: 'st-cx-state'});
                                const body = h('div', {class: 'st-cx-more-rows'});
                                group = {key: extra.under, state, body, editors: [], fold: h('details', {class: 'st-cx-more' + (extra.more ? ' is-advanced' : '')},
                                    h('summary', {}, h('span', {text: 'Use A Different Model For…'}), state), body)};
                                folds.push(group);
                                parent.node.after(group.fold);
                            }
                            group.body.append(row.node);
                            group.editors.push(row);
                        } else if (row) list.append(row.node);
                        if (voice && key === NPC_VOICE) list.append(voice.player);
                        if (!row) continue;
                        if (extra.more) advanced.push(row);
                    }
                    if (voice || !list.children.length) continue;
                    // Models notes follow their rows, as CHIM's connector notes do. A note may hold [text, path, query] links.
                    const noteNode = note ? h('p', {class: 'st-note'}, ...(Array.isArray(note) ? note : [note]).map(part =>
                        typeof part === 'string' ? part : h('a', {href: url.ui(part[1], part[2]), text: part[0]}))) : '';
                    // Elsewhere each group is CHIM's boxed card inside the section.
                    const box = category === 'global-connectors'
                        ? h('div', {class: 'st-group'}, groupTitle ? h('h3', {class: 'st-group-title', text: groupTitle}) : '', list, noteNode)
                        : h('div', {class: 'st-group in-section' + (COMPACT.includes(groupTitle) ? ' is-compact' : '')}, groupTitle ? h('h3', {class: 'st-group-title', text: groupTitle}) : '', noteNode, list);
                    card.append(box);
                    groupBoxes.push({box, list});
                }
                if (category === 'global-connectors' && title === 'Chat') heading.after(h('div', {class: 'st-rows'}, modeHolder), chatModesBox(modeHolder));
                if (card.children.length === 1) continue;
                if (advanced.length) {
                    const button = h('button', {type: 'button', class: 'st-more-toggle', 'aria-expanded': 'false'});
                    button.addEventListener('click', () => { card.classList.toggle('is-more-open'); refresh(); });
                    disclosures.push({button, card, editors: advanced});
                    card.append(button);
                }
                if (catalog.length > start) {
                    const item = catalog[start];
                    const shortcut = h('button', {type: 'button', text: item.label});
                    shortcut.addEventListener('click', () => reveal(item));
                    shortcuts.append(shortcut);
                }
                panel.append(card);
                // CHIM's connector links sit under their card.
                if (voice) panel.append(voice.links);
                if (category === 'global-connectors' && title === 'Background') {
                    panel.append(h('p', {class: 'st-cx-links'}, h('a', {href: url.ui('/configuration', {tab: 'llm'}), text: 'LLM Connectors'})));
                }
                chips.push([title, icon, heading]);
                // CHIM's guide card follows Model Scheduling on Models.
                if (category === 'global-connectors' && title === 'Model Scheduling') {
                    const guideHeading = h('h2', {text: 'What Each Model Does', tabindex: -1});
                    panel.append(h('section', {class: 'synth-card st-card st-guide'}, guideHeading, h('ul', {class: 'st-guide-list'},
                        h('li', {}, h('b', {text: 'Chat model'}), ' handles NPC dialogue.'),
                        h('li', {}, h('b', {text: 'Small tasks model'}), ' handles rewrites and Auto Chat.'),
                        h('li', {}, h('b', {text: 'Large tasks model'}), ' writes memories, biographies, Background Life, relationships, quests and your diary.'),
                        h('li', {}, h('b', {text: 'Decision model'}), ' picks actions, speakers and moods. The small model can fill in.'),
                        h('li', {}, h('b', {text: 'Backups'}), ' take over if the main model is unavailable.'))));
                }
            }
            if (category === 'context-knowledge') {
                updatePreview = SynthUi.settingsPreview(panel, rows, contextOptions.catalog || {}, BUCKETS, ctx);
                // CHIM has one Prompt Preview section: the saved-vs-draft comparison becomes its last part.
                const previews = [...panel.querySelectorAll(':scope > .st-preview')];
                const preview = previews.at(-1), compare = previews.length > 1 ? previews[0] : null;
                const previewHeading = preview?.querySelector('h2');
                if (previewHeading) {
                    previewHeading.textContent = 'Prompt Preview';
                    previewHeading.tabIndex = -1;
                    if (compare) {
                        compare.querySelector('h2').replaceWith(h('h3', {class: 'st-group-title', text: 'Saved Vs Draft'}));
                        preview.append(h('div', {class: 'st-group'}, ...compare.childNodes));
                        compare.remove();
                    }
                    chips.push(['Prompt Preview', '🔍', previewHeading]);
                }
            }
            if (chips.length > 1) {
                const jumps = h('nav', {class: 'st-jumps', 'aria-label': 'Jump to section'}, h('span', {class: 'st-jumps-label', text: 'Jump To'}));
                for (const [title, icon, heading] of chips) {
                    const jump = h('button', {type: 'button', class: 'st-jump-chip'}, h('span', {'aria-hidden': 'true', text: icon + ' '}), title);
                    jump.card = heading.parentElement;
                    if (heading === chips[0][2]) jump.setAttribute('aria-current', 'location');
                    jump.addEventListener('click', () => {
                        jumps.querySelector('[aria-current]')?.removeAttribute('aria-current');
                        jump.setAttribute('aria-current', 'location');
                        heading.focus({preventScroll: true});
                        frame.scrollTop += heading.parentElement.getBoundingClientRect().top -
                            frame.getBoundingClientRect().top - jumps.offsetHeight - 8;
                    });
                    jumps.append(jump);
                }
                const top = h('button', {type: 'button', class: 'st-jump-top', text: '↑ Top'});
                top.addEventListener('click', () => {
                    frame.scrollTop = 0;
                    syncSection();
                    $('#st-find-input').focus({preventScroll: true});
                });
                jumps.append(top);
                panel.prepend(jumps);
            }
            tab.hidden = !panel.children.length;
            for (const link of links) if (link.dataset.settingsSection === category) link.hidden = tab.hidden;
            if (!tab.hidden) panelsBox.append(panel);
        }
        const hasCommon = validFavorites(favorites) && allTabs.some(tab => tab.dataset.tab === 'common');
        if (hasCommon) mountCommon(common, favorites, byKey, modeHolder);
        panelsBox.addEventListener('input', refresh);
        panelsBox.addEventListener('change', refresh);
        for (const link of links) {
            if (link.dataset.settingsSection === 'common') link.hidden = !hasCommon && !shortcuts.children.length;
            link.addEventListener('click', event => {
                if (event.defaultPrevented || event.button || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
                event.preventDefault();
                activate(link.dataset.settingsSection);
            }, {signal});
        }
        tabs = allTabs.filter(tab => !tab.hidden);
        if (!tabs.length) status(statusLine, 'No settings are available.', 'error');
        tabs.forEach((tab, index) => {
            tab.addEventListener('keydown', event => {
                const step = {ArrowRight: 1, ArrowLeft: -1}[event.key];
                if (!step) return;
                event.preventDefault();
                activate(tabs[(index + step + tabs.length) % tabs.length].dataset.tab, true);
            });
        });
        SynthUi.settingsSearch?.attach(catalog, reveal);
        $('#st-find-input').disabled = !catalog.length;
        const searchRequested = location.hash === '#search-settings';
        followBookmark();
        if (searchRequested && catalog.length) SynthUi.settingsSearch?.open();
        window.addEventListener('hashchange', followBookmark, {signal});
        refresh();
    };

    saveAll.addEventListener('click', async () => {
        const all = dirtyRows();
        const dirty = all.filter(row => !separate(row));
        const profileDirty = all.filter(row => row.profile);
        const narrationDirty = all.filter(row => row.narration);
        if (busy || !all.length || dirty.some(row => !revisions.has(row.key))) return;
        const invalid = dirty.filter(row => {
            const problem = row.check();
            const error = row.node.querySelector('.st-row-error');
            error.textContent = problem;
            error.hidden = problem === '';
            return problem !== '';
        });
        if (invalid.length) {
            status(statusLine, 'Nothing was saved. Fix the marked setting' + (invalid.length === 1 ? '' : 's') + ' first.', 'error');
            refresh();
            reveal(invalid[0]);
            return;
        }
        // Keep the validated batch stable while earlier requests are in flight.
        const submitted = new Map(all.map(row => [row, row.read()]));
        busy = true;
        updatePreview?.invalidate?.();
        refresh();
        status(statusLine, `Saving ${all.length} setting${all.length === 1 ? '' : 's'}…`);
        let failed = 0;
        for (const row of dirty) {
            const error = row.node.querySelector('.st-row-error');
            const value = submitted.get(row);
            try {
                const chance = chances.has(row.key);
                const clearable = OFF_AND_INHERIT.has(row.key) && value === '';
                const payload = (chance && value === null) || clearable ? {clear: true} : value;
                const answer = await api.json(url.edit('/config/' + encodeURIComponent(row.key)) + (chance ? '?scope=general' : ''), {
                    method: 'PATCH', body: {value: payload, expected_revision: revisions.get(row.key)}, purpose: api.EDIT, signal,
                });
                const expectedValue = clearable ? null : (row.foreign ? String(value) : value);
                if (answer.ok !== true || answer.revision_version !== 1 || answer.item?.key !== row.key
                    || (chance && (Object.keys(answer).length !== 3 || !validChance(answer.item) || answer.item.invalid_saved))
                    || !same(answer.item.value, expectedValue)
                    || answer.item.revision === revisions.get(row.key)
                    || !validRevision(answer.item.revision) || !Object.hasOwn(answer.item, 'value')) {
                    throw new Error();
                }
                if (signal.aborted) return;
                revisions.set(row.key, answer.item.revision);
                row.saved = answer.item.value;
                if (same(row.read(), value)) {
                    row.write(row.saved);
                    row.saved = row.read();
                }
                error.hidden = true;
            } catch (problem) {
                if (signal.aborted) return;
                if (problem.unknown !== false) {
                    error.textContent = 'Save unconfirmed. The batch stopped here.';
                    error.hidden = false;
                    refresh();
                    unknownWrite();
                    reveal(row);
                    return;
                }
                failed += 1;
                // Keep a stale draft visible, but never resubmit it against a newer baseline.
                if (chances.has(row.key) && problem.status === 409) {
                    revisions.delete(row.key);
                    error.textContent = reloadHint;
                } else {
                    error.textContent = problem.message;
                }
                error.hidden = false;
            }
        }
        if (narrationDirty.length) {
            const error = narrationDirty[0].node.querySelector('.st-row-error');
            try {
                const answer = await api.json(url.root('/narrator/settings'), {method: 'PATCH', purpose: api.EDIT, signal,
                    body: Object.assign({}, ...narrationDirty.map(row => row.toSettings(submitted.get(row))))});
                if (signal.aborted) return;
                if (!answer?.settings || typeof answer.settings !== 'object') throw Object.assign(new Error(), {unknown: true});
                narration.settings = answer.settings;
                for (const row of narrationDirty) {
                    row.saved = row.fromSettings(answer.settings);
                    if (same(row.read(), submitted.get(row))) row.write(row.saved);
                }
                error.hidden = true;
            } catch (problem) {
                if (signal.aborted || problem?.name === 'AbortError') return;
                failed += 1;
                error.textContent = problem.unknown ? 'Save unconfirmed. Reload to see whether it was saved.' : problem.message;
                error.hidden = false;
            }
        }
        for (const row of profileDirty) {
            const error = row.node.querySelector('.st-row-error');
            try {
                const answer = await api.json(url.edit('/profile/1') + '?expected_revision=' + encodeURIComponent(voiceProfile.revision),
                    {method: 'PATCH', purpose: api.EDIT, signal, body: {[row.profile]: submitted.get(row) || null}});
                if (signal.aborted) return;
                const saved = Number(answer?.item?.[row.profile]) || 0;
                if (answer?.item?.id !== 1 || !validRevision(answer.item.revision) || saved !== submitted.get(row)) throw Object.assign(new Error(), {unknown: true});
                voiceProfile = answer.item;
                row.saved = saved;
                error.hidden = true;
            } catch (problem) {
                if (signal.aborted || problem?.name === 'AbortError') return;
                failed += 1;
                error.textContent = problem.unknown ? 'Save unconfirmed. Reload to see whether it was saved.'
                    : problem.status === 409 ? 'The default profile changed elsewhere. ' + reloadHint : problem.message;
                error.hidden = false;
            }
        }
        busy = false;
        refresh();
        if (failed) {
            status(statusLine, `${failed} setting${failed === 1 ? ' was' : 's were'} rejected. Each one says why.`, 'error');
            const first = rows.find(row => !row.node.querySelector('.st-row-error').hidden);
            if (first) reveal(first);
        } else {
            status(statusLine, '');
            toast('Settings saved. Dialogue uses them from its next request.');
        }
    });
    (async () => {
        let schema, values, connectors, favorites, profiles, narrator, music, stt, tts, itt;
        try {
            [schema, values, connectors, favorites, profiles, narrator, music, stt, tts, itt] = await Promise.all([
                api.json(url.edit('/config/_schema'), {signal}),
                api.json(url.edit('/config'), {signal}),
                api.json(url.edit('/llm-connector') + '?limit=500&order=id', {signal}).catch(error => {
                    if (error?.name === 'AbortError') throw error;
                    return {items: []};
                }),
                api.json(favoritesUrl, {signal: favoriteSignal()}).catch(() => null),
                api.json(url.edit('/profile') + '?limit=500&order=id', {signal}).catch(error => {
                    if (error?.name === 'AbortError') throw error;
                    return {items: []};
                }),
                api.json(url.root('/narrator/settings'), {signal}).catch(error => {
                    if (error?.name === 'AbortError') throw error;
                    return null;
                }),
                api.json(url.edit('/music-connector') + '?limit=50&order=id', {signal}).catch(error => {
                    if (error?.name === 'AbortError') throw error;
                    return {items: []};
                }),
                ...['stt-connector', 'tts-connector', 'itt-connector'].map(entity => api.json(url.edit('/' + entity) + '?limit=500&order=id', {signal}).catch(error => {
                    if (error?.name === 'AbortError') throw error;
                    return {items: []};
                })),
            ]);
        } catch (error) {
            if (error?.name !== 'AbortError') status(statusLine, error.message || 'The settings could not be read.', 'error');
            return;
        }
        status(statusLine, '');
        if (narrator?.settings && typeof narrator.settings === 'object') {
            narration = {settings: narrator.settings, modes: Array.isArray(narrator.inline_modes) ? narrator.inline_modes : []};
        }
        const itemsOf = page => (Array.isArray(page.items) ? page.items : []);
        picks = {'stt-connector': itemsOf(stt), 'tts-connector': itemsOf(tts), 'itt-connector': itemsOf(itt)};
        voiceProfile = itemsOf(profiles).find(profile => profile.id === 1) || null;
        configVersioned = values.revision_version === 1;
        const vr = values.runtime_lane === 'vr' && Array.isArray(values.vr_unavailable);
        if (vr) panelsBox.before(h('p', {class: 'synth-status', role: 'status',
            text: 'Fallout 4 VR is connected. Settings marked Flat Only work in flat Fallout 4 only.'}));
        const musicOrder = ['eleven', 'suno', 'minimax', 'ace'];
        const musicItems = (Array.isArray(music.items) ? music.items : []).slice().sort((a, b) => {
            const ai = musicOrder.indexOf(a.driver), bi = musicOrder.indexOf(b.driver);
            return (ai < 0 ? 99 : ai) - (bi < 0 ? 99 : bi) || a.id - b.id;
        });
        render(Array.isArray(schema.entity?.settings) ? schema.entity.settings : [], Array.isArray(values.items) ? values.items : [],
            Array.isArray(connectors.items) ? connectors.items : [], favorites, Array.isArray(profiles.items) ? profiles.items : [],
            new Set(vr ? values.vr_unavailable : []), musicItems);
    })();

    return release;
});
