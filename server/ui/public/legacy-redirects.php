<?php

/**
 * The legacy redirect table: old dashboard URLs that now open a Slim/Twig page. ui/public/index.php reads it as
 * $legacyRedirect (synth_legacy_redirect() in navigation.php). The classic scripts the cutover (R13, R13d) retired are
 * gone; .htaccess sends their URLs to ui/public/index.php, which answers them from this table.
 *
 * Keys are paths relative to ui/: a legacy script (control_panel.php) or a Slim path (configuration). Each rule:
 *   tab     optional: the rule applies only when ?tab= has this value; without it, to every request of that path.
 *   no_tab  optional: true makes the rule apply only to requests with no ?tab=.
 *   match   optional: query values that must all be present and equal (ui/index.php?table=).
 *   to      the new URL, relative to the UI base path (/ui), with its own query.
 *   root    optional: true makes `to` relative to the install root instead (the /api/v1 CSV downloads, R13c); no
 *           argument travels to it.
 *   drop    query names not carried to the new URL (default: tab and embed). Every other argument travels along,
 *           unless the new URL already names it.
 * The first matching rule wins, so a rule without tab or match goes last.
 *
 * Include-only: ui/public/ serves only index.php.
 */
declare(strict_types=1);

// The query arguments of the retired hubs' own views; none of them means anything on the new pages.
$hubDrop = ['tab', 'embed', 'page', 'limit', 'offset', 'autorefresh', 'deleted', 'updated'];
$tableDrop = array_merge($hubDrop, ['table', 'export']);

return [
    // WP0 (CHIM 4 menus): Slim tabs renamed to CHIM 4's keys or removed. A removed page opens the CHIM 4 home of its
    // function; the arguments it read travel unless named in drop. The game opens tab=narrator, bgl and bglhistory.
    '' => [
        ['match' => ['section' => 'roleplay'], 'tab' => 'eventlog', 'to' => '/?section=roleplay&tab=events'],
        ['match' => ['section' => 'roleplay'], 'tab' => 'adventure', 'to' => '/?section=roleplay&tab=events&view=adventure'],
        ['match' => ['section' => 'roleplay'], 'tab' => 'diaryarchive', 'to' => '/?section=roleplay&tab=diaries', 'drop' => ['tab', 'embed', 'role', 'q', 'playthrough', 'author', 'page']],
        ['match' => ['section' => 'roleplay'], 'tab' => 'diarycalendar', 'to' => '/?section=roleplay&tab=diaries', 'drop' => ['tab', 'embed', 'month', 'date']],
        ['match' => ['section' => 'roleplay'], 'tab' => 'quests', 'to' => '/configuration?tab=player#active-quests', 'drop' => ['tab', 'embed', 'section']],
        ['match' => ['section' => 'roleplay'], 'tab' => 'bgl', 'to' => '/?section=roleplay&tab=backgroundlife'],
        ['match' => ['section' => 'roleplay'], 'tab' => 'bglhistory', 'to' => '/?section=roleplay&tab=backgroundlife&bgl_tab=history'],
        ['match' => ['section' => 'roleplay'], 'tab' => 'bglmap', 'to' => '/?section=roleplay&tab=backgroundlife'],
        ['match' => ['section' => 'control'], 'tab' => 'health', 'to' => '/?section=home', 'drop' => ['tab', 'embed', 'section']],
        ['match' => ['section' => 'control'], 'tab' => 'relationships', 'to' => '/configuration?tab=npc', 'drop' => ['tab', 'embed', 'section', 'playthrough', 'source', 'target']],
        ['match' => ['section' => 'control'], 'tab' => 'gallery', 'to' => '/?section=roleplay&tab=pipvision', 'drop' => ['tab', 'embed', 'section', 'picker']],
        ['match' => ['section' => 'control'], 'tab' => 'playthrough', 'to' => '/?section=control&tab=storage'],
    ],
    'configuration' => [
        ['tab' => 'pipvision', 'to' => '/configuration?tab=ittcfg'],
        ['tab' => 'chatmodes', 'to' => '/configuration?tab=settings&settings_tab=global-connectors'],
        ['tab' => 'extensions', 'to' => '/configuration?tab=serverplugins'],
        ['tab' => 'actioncatalog', 'to' => '/configuration?tab=actions'],
        ['tab' => 'narrator', 'to' => '/configuration?tab=narration'],
    ],
    // System Health (Control Panel > Diagnostics), the first page on the Slim/Twig pattern.
    'system_health.php' => [
        ['to' => '/?section=home'],
    ],
    // The retired Control Panel hub (R13). Ported tabs open their Slim page, the others their classic page.
    'control_panel.php' => [
        ['tab' => 'health', 'to' => '/?section=home'],
        ['tab' => 'requests', 'to' => '/?section=control&tab=requests'],
        ['tab' => 'responses', 'to' => '/?section=control&tab=responses'],
        ['tab' => 'audit', 'to' => '/?section=control&tab=audit'],
        ['tab' => 'cache', 'to' => '/?section=control&tab=cache'],
        ['tab' => 'rellogs', 'to' => '/?section=control&tab=rellogs'],
        ['tab' => 'worldknowledgeaudit', 'to' => '/?section=control&tab=worldknowledgeaudit'],
        ['tab' => 'srvlogs', 'to' => '/?section=control&tab=srvlogs'],
        ['tab' => 'relationships', 'to' => '/configuration?tab=npc'],
        ['tab' => 'playthrough', 'to' => '/?section=control&tab=storage'],
        ['tab' => 'dbmgr', 'to' => '/?section=control&tab=database'],
        ['to' => '/?section=control&tab=srvlogs'],
    ],
    // The Control Panel pages their Slim pages replaced (P33a, P34; R13 retired the scripts).
    'server_logs.php' => [['to' => '/?section=control&tab=srvlogs']],
    'response_queue.php' => [['to' => '/?section=control&tab=responses']],
    'audit.php' => [['to' => '/?section=control&tab=audit']],
    'cache_browser.php' => [['to' => '/?section=control&tab=cache']],
    'worldknowledge_audit.php' => [['to' => '/?section=control&tab=worldknowledgeaudit']],
    // The retired Configuration hub (R13). Ported tabs open their Slim page, the others their classic page.
    'core/config_hub.php' => [
        ['tab' => 'llm', 'to' => '/configuration?tab=llm'],
        ['tab' => 'ttscfg', 'to' => '/configuration?tab=ttscfg'],
        ['tab' => 'sttcfg', 'to' => '/configuration?tab=sttcfg'],
        ['tab' => 'pipvision', 'to' => '/configuration?tab=ittcfg'],
        ['tab' => 'keys', 'to' => '/configuration?tab=keys'],
        ['tab' => 'npcbio', 'to' => '/configuration?tab=npcbio'],
        ['tab' => 'worldknowledge', 'to' => '/configuration?tab=worldknowledge'],
        ['tab' => 'items', 'to' => '/configuration?tab=items'],
        ['tab' => 'player', 'to' => '/configuration?tab=player'],
        ['tab' => 'locations', 'to' => '/configuration?tab=locations'],
        ['tab' => 'actioncatalog', 'to' => '/configuration?tab=actions'],
        ['tab' => 'npc', 'to' => '/configuration?tab=npc'],
        ['tab' => 'globals', 'to' => '/configuration?tab=settings'],
        ['tab' => 'profiles', 'to' => '/configuration?tab=profiles'],
        ['tab' => 'prompts', 'to' => '/configuration?tab=prompts'],
        ['tab' => 'xtts', 'to' => '/tts-studio'],
        ['tab' => 'narrator', 'to' => '/configuration?tab=narration'],
        ['tab' => 'actions', 'to' => '/configuration?tab=actions'],
        ['tab' => 'serverplugins', 'to' => '/configuration?tab=serverplugins'],
        ['tab' => 'extensions', 'to' => '/configuration?tab=serverplugins'],
        ['to' => '/configuration?tab=npc'],
    ],
    // P43, P43b: the classic studio. Each tab opens its Studio tab, anything else the XTTS tab. The old action, message
    // and language arguments are dropped.
    'xtts_clone.php' => [
        ['tab' => 'samples', 'to' => '/tts-studio?tab=samples'],
        ['tab' => 'pronunciations', 'to' => '/tts-studio/pronunciations'],
        ['tab' => 'chatterbox', 'to' => '/tts-studio?tab=chatterbox', 'drop' => ['tab', 'embed', 'action', 'voice', 'provider', 'synced', 'deleted', 'language']],
        ['tab' => 'pockettts', 'to' => '/tts-studio?tab=pockettts', 'drop' => ['tab', 'embed', 'action', 'voice', 'provider', 'synced', 'deleted', 'language']],
        ['tab' => 'omnivoice', 'to' => '/tts-studio?tab=omnivoice', 'drop' => ['tab', 'embed', 'action', 'voice', 'provider', 'synced', 'deleted', 'language']],
        ['tab' => 'cartesia', 'to' => '/tts-studio?tab=cartesia', 'drop' => ['tab', 'embed', 'action', 'voice', 'provider', 'synced', 'deleted', 'language']],
        ['tab' => 'inworld', 'to' => '/tts-studio?tab=inworld', 'drop' => ['tab', 'embed', 'action', 'voice', 'provider', 'synced', 'deleted', 'language']],
        ['to' => '/tts-studio?tab=xtts', 'drop' => ['tab', 'embed', 'action', 'voice', 'provider', 'synced', 'deleted', 'language']],
    ],
    // The retired Roleplay hub (R13). Active Quests are on the Player page; anything else opens the Event Log.
    'events-memories.php' => [
        ['tab' => 'adventure', 'to' => '/?section=roleplay&tab=events&view=adventure', 'drop' => $hubDrop],
        ['tab' => 'responselog', 'to' => '/?section=roleplay&tab=responselog', 'drop' => $hubDrop],
        ['tab' => 'memory', 'to' => '/?section=roleplay&tab=memory', 'drop' => $hubDrop],
        ['tab' => 'diaries', 'to' => '/?section=roleplay&tab=diaries', 'drop' => $hubDrop],
        ['tab' => 'pipvision', 'to' => '/?section=roleplay&tab=pipvision', 'drop' => $hubDrop],
        ['tab' => 'quests', 'to' => '/configuration?tab=player#active-quests', 'drop' => $hubDrop],
        ['to' => '/?section=roleplay&tab=events', 'drop' => $hubDrop],
    ],
    // The old native inspector and immersion bookmarks, which pointed at the Roleplay hub.
    'native-diaries.php' => [['to' => '/?section=roleplay&tab=diaries', 'drop' => $hubDrop]],
    'native-memories.php' => [['to' => '/?section=roleplay&tab=memory', 'drop' => $hubDrop]],
    'native-narratives.php' => [['to' => '/?section=roleplay&tab=diaries', 'drop' => $hubDrop]],
    'native-relationships.php' => [['to' => '/?section=control&tab=rellogs', 'drop' => $hubDrop]],
    'native_visual_context.php' => [['to' => '/?section=roleplay&tab=pipvision', 'drop' => $hubDrop]],
    'immersion.php' => [
        ['tab' => 'adventure', 'to' => '/?section=roleplay&tab=events&view=adventure', 'drop' => $hubDrop],
        ['tab' => 'gallery', 'to' => '/?section=roleplay&tab=pipvision', 'drop' => $hubDrop],
        ['to' => '/?section=roleplay&tab=diaries', 'drop' => $hubDrop],
    ],
    // The retired raw table browser (ui/index.php?table=). Each table opens the page that shows it now.
    'index.php' => [
        ['match' => ['table' => 'eventlog'], 'to' => '/?section=roleplay&tab=events', 'drop' => $tableDrop],
        ['match' => ['table' => 'log'], 'to' => '/?section=roleplay&tab=responselog', 'drop' => $tableDrop],
        ['match' => ['table' => 'responselog'], 'to' => '/?section=control&tab=responses', 'drop' => $tableDrop],
        ['match' => ['table' => 'memory'], 'to' => '/?section=roleplay&tab=memory', 'drop' => $tableDrop],
        ['match' => ['table' => 'memory_summary'], 'to' => '/?section=roleplay&tab=memory', 'drop' => $tableDrop],
        ['match' => ['table' => 'diarylog'], 'to' => '/?section=roleplay&tab=diaries', 'drop' => $tableDrop],
        ['match' => ['table' => 'quests'], 'to' => '/configuration?tab=player#active-quests', 'drop' => $tableDrop],
        ['match' => ['table' => 'audit_request'], 'to' => '/?section=control&tab=requests', 'drop' => $tableDrop],
        ['match' => ['table' => 'openai_token_count'], 'to' => '/?section=control&tab=audit', 'drop' => $tableDrop],
        ['match' => ['table' => 'cache'], 'to' => '/?section=control&tab=cache', 'drop' => $tableDrop],
        ['match' => ['export' => 'log'], 'to' => '/api/v1/roleplay/responses.csv', 'root' => true],
        ['match' => ['export' => 'diary'], 'to' => '/api/v1/roleplay/diaries.csv', 'root' => true],
        ['to' => '/?section=home', 'drop' => $tableDrop],
    ],
    // P37c: one NPC's diary book (?person= travels; the new page reads it) and the PipVision gallery.
    'diary_book.php' => [
        ['to' => '/?section=roleplay&tab=diaries'],
    ],
    'pipvision_gallery.php' => [
        ['to' => '/?section=roleplay&tab=pipvision'],
    ],
    // P37b: AI Responses; its own paging arguments do not travel. R13c: its ?export= download is /api/v1/roleplay/responses.csv.
    'ai-response.php' => [
        ['match' => ['export' => '1'], 'to' => '/api/v1/roleplay/responses.csv', 'root' => true],
        ['match' => ['export' => 'log'], 'to' => '/api/v1/roleplay/responses.csv', 'root' => true],
        ['to' => '/?section=roleplay&tab=responselog', 'drop' => ['tab', 'embed', 'page', 'limit', 'offset']],
    ],
    // Its date and calendar arguments are not the journal's game days, so none travel. R13c: both ?export= downloads are
    // the whole journal at /api/v1/roleplay/adventure.csv (the old ?date= was a real-world date, not a game day).
    'adventurelog.php' => [
        ['match' => ['export' => 'all_csv'], 'to' => '/api/v1/roleplay/adventure.csv', 'root' => true],
        ['match' => ['export' => 'csv'], 'to' => '/api/v1/roleplay/adventure.csv', 'root' => true],
        ['to' => '/?section=roleplay&tab=events&view=adventure', 'drop' => ['tab', 'embed', 'date', 'month', 'year', 'fallout']],
    ],
    // R13b: classic Settings and AI & Voice pages whose last features (presets, tests, pickers) moved to the Slim pages.
    // Their own form and editing arguments do not travel.
    'global_settings.php' => [['to' => '/configuration?tab=settings', 'drop' => ['tab', 'embed', 'saved']]],
    'core/api_badge.php' => [['to' => '/configuration?tab=keys', 'drop' => ['tab', 'embed', 'err', 'saved']]],
    'core/tts_connectors.php' => [['to' => '/configuration?tab=ttscfg', 'drop' => ['tab', 'embed', 'edit', 'partial']]],
    'stt_connectors.php' => [['to' => '/configuration?tab=sttcfg', 'drop' => ['tab', 'embed', 'edit', 'partial']]],
    'itt_connectors.php' => [['to' => '/configuration?tab=ittcfg', 'drop' => ['tab', 'embed', 'edit', 'partial']]],
    'core/llm_connectors.php' => [['to' => '/configuration?tab=llm', 'drop' => ['tab', 'embed', 'edit', 'partial', 'export']]],
    'core/core_profiles.php' => [['to' => '/configuration?tab=profiles', 'drop' => ['tab', 'embed', 'edit', 'export', 'error']]],
    'prompts_manager.php' => [['to' => '/configuration?tab=prompts', 'drop' => ['tab', 'embed', 'action']]],
    // R13b: World and Control Panel pages. The relationships editor keeps its playthrough and NPC arguments.
    'server_plugins.php' => [['to' => '/configuration?tab=serverplugins']],
    'extensions.php' => [['to' => '/configuration?tab=serverplugins']],
    'relationships.php' => [['to' => '/configuration?tab=npc', 'drop' => ['tab', 'embed', 'playthrough', 'source', 'target']]],
    'playthrough_manager.php' => [['to' => '/?section=control&tab=storage']],
    'playthrough_stats.php' => [['to' => '/?section=control&tab=storage']],
    // R13c: the classic Action Editor. The Action Catalog's Details edit its text and activation (owner decision); its own
    // search and editing arguments do not travel.
    // R13c: the classic library pages; their CSV tools are on the Batch card of each page. Their filter and action
    // arguments do not travel.
    'npc_upload.php' => [['to' => '/configuration?tab=npcbio', 'drop' => ['tab', 'embed', 'letter', 'search', 'action']]],
    'description_upload.php' => [['to' => '/configuration?tab=items', 'drop' => ['tab', 'embed', 'letter', 'search', 'action']]],
    'worldknowledge_upload.php' => [['to' => '/configuration?tab=worldknowledge', 'drop' => ['tab', 'embed', 'letter', 'search', 'cat', 'action', 'message', 'error']]],
    'worldknowledge_reset.php' => [['to' => '/configuration?tab=worldknowledge', 'drop' => ['tab', 'embed', 'message', 'error']]],
    // R13c: the classic Player page; voice, AI Generate and the game's report are on the Player page.
    'core/player_management.php' => [['to' => '/configuration?tab=player']],
    // R13c: the classic Narrator page; the private narrator library is now a card on Narration.
    'core/narrator_management.php' => [['to' => '/configuration?tab=narration', 'drop' => ['tab', 'embed', 'narrator_definition']]],
    'function_editor.php' => [['to' => '/configuration?tab=actions', 'drop' => ['tab', 'embed', 'search', 'scope', 'edit', 'saved', 'error']]],
    // R13d: the classic NPC page and its evolution report; AI Generate, From template and the report are in the NPC editor.
    'core/npc_master.php' => [['to' => '/configuration?tab=npc', 'drop' => ['tab', 'embed', 'partial', 'edit', 'id', 'name', 'page', 'letter', 'search']]],
    'core/npc_report.php' => [['to' => '/configuration?tab=npc', 'drop' => ['tab', 'embed', 'npcid']]],
    // R13d: the diary archive (its author, role, save, search and page filters travel), the older diary log (its tools are
    // on SYNTH Diaries; its CSV modes download the diary CSV) and the image gallery.
    'diaries.php' => [['to' => '/?section=roleplay&tab=diaries']],
    'diarylog.php' => [
        ['match' => ['export' => 'csv'], 'to' => '/api/v1/roleplay/diaries.csv', 'root' => true],
        ['match' => ['export' => 'all_csv'], 'to' => '/api/v1/roleplay/diaries.csv', 'root' => true],
        // R13e: the classic Fallout calendar view opens the diary calendar.
        ['match' => ['fallout' => 'true'], 'to' => '/?section=roleplay&tab=diaries', 'drop' => ['tab', 'embed', 'filter', 'person', 'fallout', 'month', 'year', 'day', 'date', 'export']],
        ['to' => '/?section=roleplay&tab=diaries', 'drop' => ['tab', 'embed', 'filter', 'person', 'fallout', 'month', 'year', 'day', 'date', 'export']],
    ],
    'image_gallery.php' => [['to' => '/?section=roleplay&tab=pipvision', 'drop' => ['tab', 'embed', 'picker']]],
    // R13d: Quickstart (its local model part was an include of the same page) and the setup guidance.
    'quickstart.php' => [['to' => '/quickstart', 'drop' => ['tab', 'embed', 'minime_probe', 'url']]],
    'local_llm_quickstart.php' => [['to' => '/quickstart']],
    'synth_setup.php' => [['to' => '/setup']],
    // R13d: the classic Home (its Fallout stats, audience control and word cloud were not ported, by owner decision) and
    // the classic log pages, whose clean-up buttons are now on their Slim pages.
    'home.php' => [['to' => '/?section=home', 'drop' => ['tab', 'embed']]],
    'request_logs.php' => [['to' => '/?section=control&tab=requests', 'drop' => ['tab', 'embed', 'page', 'limit', 'cleanlog']]],
    'relationship_logs.php' => [['to' => '/?section=control&tab=rellogs', 'drop' => ['tab', 'embed', 'page', 'limit', 'type']]],
];
