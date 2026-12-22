<?php

/**
 * Every tab list and top menu of the SYNTH web UI, in one place.
 *
 * The Slim/Twig dashboard reads it: ui/public/index.php (through navigation.php) gives it to every template as the Twig
 * global `nav` (components/top-nav.twig draws the bar, components/synth-nav.twig the row under it). A tab added here
 * therefore appears in every menu without editing another list.
 *
 * Hrefs are relative to the UI base path (/ui) and point at each page's current URL. `page` is the script a tab
 * shows (relative to ui/), so a page opened on its own still marks its tab and menu. `default` marks the tab a section
 * opens with no ?tab=. `route` marks a tab ported to the Slim/Twig dashboard: its href is the Slim URL and
 * ui/public/index.php has a page for it. A tab without `route` opens its classic page directly. Icons are shown in
 * navigation only.
 *
 * This file is include-only: .htaccess does not serve it.
 */
declare(strict_types=1);

$navigation = [
    // Where the DwemerDistro Home link goes (the distro dashboard, outside this application).
    'distro_home' => '/Dwemer-Dashboard/index.php',

    // The Settings group of the /configuration tabs. SYNTH has no separate Global categories page, so this list is that
    // group; the hub list below uses it as its first group.
    'settings' => [
        ['key' => 'globals', 'icon' => '🌐', 'label' => 'Global Settings', 'href' => '/configuration?tab=settings', 'route' => true],
        ['key' => 'profiles', 'icon' => '🗃️', 'label' => 'Profiles', 'href' => '/configuration?tab=profiles', 'route' => true],
        ['key' => 'npc', 'icon' => '🌟', 'label' => 'SYNTH NPCs', 'href' => '/configuration?tab=npc', 'default' => true, 'route' => true],
        ['key' => 'player', 'icon' => '👤', 'label' => 'Player', 'href' => '/configuration?tab=player', 'route' => true],
        ['key' => 'narrator', 'icon' => '🗣️', 'label' => 'Narration', 'href' => '/configuration?tab=narrator', 'route' => true],
    ],
];

// The /configuration tabs, in their groups and order (the retired Configuration hub's rows). A tab without `route`
// opens its classic page.
$navigation['hub'] = [
    ['key' => 'settings', 'label' => 'Settings', 'items' => $navigation['settings']],
    ['key' => 'ai-voice', 'label' => 'AI & Voice', 'items' => [
        ['key' => 'llm', 'icon' => '🧠', 'label' => 'LLM', 'href' => '/configuration?tab=llm', 'route' => true],
        ['key' => 'chatmodes', 'icon' => '🎛️', 'label' => 'Chat Modes', 'href' => '/configuration?tab=chatmodes', 'route' => true],
        ['key' => 'ttscfg', 'icon' => '🔊', 'label' => 'TTS', 'href' => '/configuration?tab=ttscfg', 'route' => true],
        ['key' => 'xtts', 'icon' => '📢', 'label' => 'TTS Studio', 'href' => '/tts-studio', 'route' => true],
        ['key' => 'sttcfg', 'icon' => '🎤', 'label' => 'STT', 'href' => '/configuration?tab=sttcfg', 'route' => true],
        ['key' => 'pipvision', 'icon' => '🖼️', 'label' => 'ITT/PipVision', 'href' => '/configuration?tab=pipvision', 'route' => true],
        ['key' => 'keys', 'icon' => '🔑', 'label' => 'API Keys', 'href' => '/configuration?tab=keys', 'route' => true],
    ]],
    ['key' => 'world-behavior', 'label' => 'World & Behavior', 'items' => [
        ['key' => 'factions', 'icon' => '⚑', 'label' => 'Factions', 'href' => '/configuration?tab=factions', 'route' => true],
        ['key' => 'npcbio', 'icon' => '🪪', 'label' => 'NPC Biographies', 'href' => '/configuration?tab=npcbio', 'route' => true],
        ['key' => 'worldknowledge', 'icon' => '📜', 'label' => 'World Knowledge', 'href' => '/configuration?tab=worldknowledge', 'route' => true],
        ['key' => 'items', 'icon' => '📖', 'label' => 'Descriptions', 'href' => '/configuration?tab=items', 'route' => true],
        ['key' => 'locations', 'icon' => '📍', 'label' => 'Locations', 'href' => '/configuration?tab=locations', 'route' => true],
        ['key' => 'actioncatalog', 'icon' => '📋', 'label' => 'Action Catalog', 'href' => '/configuration?tab=actioncatalog', 'route' => true],
        ['key' => 'prompts', 'icon' => '💬', 'label' => 'Prompts Manager', 'href' => '/configuration?tab=prompts', 'route' => true],
        ['key' => 'automations', 'icon' => '⏱', 'label' => 'Automations', 'href' => '/configuration?tab=automations', 'route' => true],
        ['key' => 'serverplugins', 'icon' => '🧩', 'label' => 'Server Plugins', 'href' => '/configuration?tab=serverplugins', 'route' => true],
        ['key' => 'extensions', 'icon' => '🔌', 'label' => 'Extensions', 'href' => '/configuration?tab=extensions', 'route' => true],
    ]],
];

// TTS Studio's own tab row (/tts-studio?tab=, P43), in chevo's order: the server's voice samples, the cloning providers,
// Higgs TTS 3 (no SYNTH driver yet), Fallback Voices and Pronunciations (/tts-studio/pronunciations). The provider tabs hold
// their upload, sync and clean-up actions (P43b).
$navigation['studio'] = [
    ['key' => 'studio', 'label' => 'TTS Studio', 'items' => [
        ['key' => 'samples', 'icon' => '🎙️', 'label' => 'Voice Samples', 'href' => '/tts-studio?tab=samples', 'route' => true],
        ['key' => 'xtts', 'icon' => '🔊', 'label' => 'XTTS', 'href' => '/tts-studio?tab=xtts', 'driver' => 'xtts-fastapi', 'route' => true],
        ['key' => 'chatterbox', 'icon' => '🔊', 'label' => 'Chatterbox', 'href' => '/tts-studio?tab=chatterbox', 'driver' => 'chatterbox', 'route' => true],
        ['key' => 'pockettts', 'icon' => '🔊', 'label' => 'PocketTTS', 'href' => '/tts-studio?tab=pockettts', 'driver' => 'pockettts', 'route' => true],
        ['key' => 'higgs', 'icon' => '🔊', 'label' => 'Higgs TTS 3', 'href' => '/tts-studio?tab=higgs', 'route' => true],
        ['key' => 'omnivoice', 'icon' => '🔊', 'label' => 'OmniVoice', 'href' => '/tts-studio?tab=omnivoice', 'driver' => 'omnivoice', 'route' => true],
        ['key' => 'cartesia', 'icon' => '☁️', 'label' => 'Cartesia', 'href' => '/tts-studio?tab=cartesia', 'driver' => 'cartesia', 'route' => true],
        ['key' => 'inworld', 'icon' => '☁️', 'label' => 'Inworld', 'href' => '/tts-studio?tab=inworld', 'driver' => 'inworld', 'route' => true],
        ['key' => 'fallbacks', 'icon' => '🧭', 'label' => 'Fallback Voices', 'href' => '/tts-studio?tab=fallbacks', 'route' => true],
        ['key' => 'fillers', 'icon' => '💬', 'label' => 'Filler Lines', 'href' => '/tts-studio/fillers', 'route' => true],
        ['key' => 'pronunciations', 'icon' => '🗣️', 'label' => 'Pronunciations', 'href' => '/tts-studio/pronunciations', 'route' => true],
    ]],
];

// The Control Panel tabs (/?section=control&tab=), in their groups and order. `page` is a classic page the tab still
// links to. Database (P44) replaced the DwemerDistro Database Manager link; /database-manager now opens it.
$navigation['control'] = [
    ['key' => 'diagnostics', 'label' => 'Diagnostics', 'aria' => 'Diagnostics pages', 'items' => [
        ['key' => 'srvlogs', 'icon' => '🌲', 'label' => 'Server Logs', 'href' => '/?section=control&tab=srvlogs', 'default' => true, 'route' => true],
        ['key' => 'requests', 'icon' => '🔍', 'label' => 'Request Logs', 'href' => '/?section=control&tab=requests', 'route' => true],
        ['key' => 'health', 'icon' => '❤️', 'label' => 'System Health', 'href' => '/?section=control&tab=health', 'route' => true],
        ['key' => 'worldknowledgeaudit', 'icon' => '📖', 'label' => 'World Knowledge Audit', 'href' => '/?section=control&tab=worldknowledgeaudit', 'route' => true],
        ['key' => 'worldknowledgedynamic', 'icon' => '🌍', 'label' => 'Playthrough World Knowledge', 'href' => '/?section=control&tab=worldknowledgedynamic', 'route' => true],
        ['key' => 'rellogs', 'icon' => '🔗', 'label' => 'Relationship Logs', 'href' => '/?section=control&tab=rellogs', 'route' => true],
        ['key' => 'relationships', 'icon' => '🤝', 'label' => 'Relationships', 'href' => '/?section=control&tab=relationships', 'route' => true],
    ]],
    ['key' => 'monitoring', 'label' => 'Monitoring', 'aria' => 'Monitoring pages', 'items' => [
        ['key' => 'audit', 'icon' => '📊', 'label' => 'Cost Breakdown', 'href' => '/?section=control&tab=audit', 'route' => true],
        ['key' => 'responses', 'icon' => '💬', 'label' => 'Response Queue', 'href' => '/?section=control&tab=responses', 'route' => true],
    ]],
    ['key' => 'data-tools', 'label' => 'Data & Tools', 'aria' => 'Data and tools pages', 'items' => [
        ['key' => 'storage', 'icon' => '🗄️', 'label' => 'Manage Saves', 'href' => '/?section=control&tab=storage', 'route' => true],
        ['key' => 'cache', 'icon' => '🎼', 'label' => 'Audio Cache', 'href' => '/?section=control&tab=cache', 'route' => true],
        ['key' => 'gallery', 'icon' => '🖼️', 'label' => 'Image Gallery', 'href' => '/?section=control&tab=gallery', 'route' => true],
        ['key' => 'database', 'icon' => '💾', 'label' => 'Database', 'href' => '/?section=control&tab=database', 'route' => true],
    ]],
];

// The Roleplay tabs (P37: the Slim Roleplay pages, /?section=roleplay&tab=). The diaries tab retains its route group
// (`menu`), as it always has. Active Quests are listed on the Player page.
$navigation['roleplay'] = [
    ['key' => 'activity-logs', 'label' => 'Activity & Logs', 'aria' => 'Activity and log pages', 'items' => [
        ['key' => 'eventlog', 'icon' => '📝', 'label' => 'Events', 'href' => '/?section=roleplay&tab=eventlog', 'default' => true, 'route' => true],
        ['key' => 'responselog', 'icon' => '💬', 'label' => 'AI Responses', 'href' => '/?section=roleplay&tab=responselog', 'route' => true],
        ['key' => 'adventure', 'icon' => '📆', 'label' => 'Adventure Log', 'href' => '/?section=roleplay&tab=adventure', 'route' => true],
    ]],
    ['key' => 'memories-records', 'label' => 'Memories & Records', 'aria' => 'Memory and record pages', 'items' => [
        ['key' => 'memory', 'icon' => '🧠', 'label' => 'Memories', 'href' => '/?section=roleplay&tab=memory', 'route' => true],
        ['key' => 'diaries', 'icon' => '📔', 'label' => 'SYNTH Diaries', 'href' => '/?section=roleplay&tab=diaries', 'menu' => 'diaries', 'route' => true],
        ['key' => 'pipvision', 'icon' => '👁️', 'label' => 'PipVision Gallery', 'href' => '/?section=roleplay&tab=pipvision', 'route' => true],
    ]],
    ['key' => 'world-quests', 'label' => 'World & Quests', 'aria' => 'World and quest pages', 'items' => [
        ['key' => 'quests', 'icon' => '🎯', 'label' => 'Active Quests', 'href' => '/configuration?tab=player#player-quests'],
        ['key' => 'questgen', 'icon' => '🧭', 'label' => 'AI Quest Manager', 'href' => '/?section=roleplay&tab=questgen', 'route' => true],
        ['key' => 'bgl', 'icon' => '🌆', 'label' => 'Background Life', 'href' => '/?section=roleplay&tab=bgl', 'route' => true],
        ['key' => 'bglhistory', 'icon' => '📖', 'label' => 'Background Life History', 'href' => '/?section=roleplay&tab=bglhistory', 'route' => true],
        ['key' => 'bglmap', 'icon' => '🗺️', 'label' => 'Background Life Map', 'href' => '/?section=roleplay&tab=bglmap', 'route' => true],
    ]],
];

// Diary routes keep their own keys. The dashboard presents them together under Playthrough.
$navigation['diaries'] = [
    ['key' => 'diaries', 'label' => 'Diaries', 'items' => [
        ['key' => 'diaries', 'icon' => '📔', 'label' => 'SYNTH Diaries', 'href' => '/?section=roleplay&tab=diaries', 'default' => true, 'route' => true],
        ['key' => 'diaryarchive', 'icon' => '🗄️', 'label' => 'Diary Archive', 'href' => '/?section=roleplay&tab=diaryarchive', 'route' => true],
        ['key' => 'diarycalendar', 'icon' => '🗓️', 'label' => 'Diary Calendar', 'href' => '/?section=roleplay&tab=diarycalendar', 'route' => true],
    ]],
];

// Roleplay, Settings and Control Panel reuse the existing route lists.
// Keep the internal world key for Roleplay so saved links and route selection stay aligned.
// `$pick` only regroups their items by key, so each tab keeps one label,
// icon and href. A key is looked up in the named list only, so the two `pipvision` tabs (ITT and the gallery) never
// collide.
$pick = static function (string $list, array $keys) use (&$navigation): array {
    $source = [];
    foreach ($navigation[$list] as $entry) {
        foreach ($entry['items'] ?? [$entry] as $item) {
            $source[$item['key']] = $item;
        }
    }
    $items = [];
    foreach ($keys as $key) {
        if (!isset($source[$key])) {
            throw new LogicException('ui/nav.php: a SYNTH menu names an unknown ' . $list . ' tab: ' . $key);
        }
        $items[] = $source[$key];
    }
    return $items;
};
$navigation['synth'] = [
    // The dashboard groups Home and the diary destinations with the other Playthrough pages.
    ['key' => 'playthrough', 'menu' => 'world', 'label' => 'Playthrough', 'items' => array_merge(
        [['key' => 'home', 'icon' => '🏠', 'label' => 'Home', 'href' => '/?section=home']],
        $pick('roleplay', ['eventlog', 'responselog', 'adventure', 'memory']),
        $pick('diaries', ['diaries', 'diaryarchive', 'diarycalendar']),
        $pick('roleplay', ['pipvision', 'quests', 'questgen', 'bgl', 'bglmap', 'bglhistory'])
    )],
    ['key' => 'player', 'menu' => 'world', 'label' => 'Player', 'items' => [
        ['key' => 'player', 'icon' => '👤', 'label' => 'Character', 'href' => '/configuration?tab=player#player-character'],
        ['key' => 'player-voice', 'icon' => '🎙️', 'label' => 'Voice', 'href' => '/configuration?tab=player#player-voice'],
        ['key' => 'player-dialogue', 'icon' => '💬', 'label' => 'Dialogue', 'href' => '/configuration?tab=player#player-dialogue'],
        ['key' => 'player-diary', 'icon' => '📔', 'label' => 'Diary', 'href' => '/configuration?tab=player#player-diary'],
    ]],
    ['key' => 'characters', 'menu' => 'world', 'label' => 'Characters', 'items' => array_merge(
        $pick('settings', ['npc', 'narrator']),
        $pick('hub', ['npcbio', 'factions'])
    )],
    ['key' => 'places-lore', 'menu' => 'world', 'label' => 'Places & Lore', 'items' => $pick('hub',
        ['worldknowledge', 'items', 'locations', 'actioncatalog'])],
    ['key' => 'settings', 'menu' => 'settings', 'label' => 'Settings', 'items' => [
        ['key' => 'common', 'icon' => '⭐', 'label' => 'Common', 'href' => '/configuration?tab=settings&settings_tab=common', 'settings_section' => true],
        ['key' => 'global-connectors', 'icon' => '🔌', 'label' => 'Models', 'href' => '/configuration?tab=settings&settings_tab=global-connectors', 'settings_section' => true],
        ['key' => 'prompt-rechat', 'icon' => '🗨️', 'label' => 'Conversations', 'href' => '/configuration?tab=settings&settings_tab=prompt-rechat', 'settings_section' => true],
        ['key' => 'context-knowledge', 'icon' => '👁️', 'label' => 'Context & Memory', 'href' => '/configuration?tab=settings&settings_tab=context-knowledge', 'settings_section' => true],
        ['key' => 'world', 'icon' => '🌍', 'label' => 'World & Lore', 'href' => '/configuration?tab=settings&settings_tab=world', 'settings_section' => true],
        ...$pick('settings', ['profiles']),
    ]],
    ['key' => 'ai-voice', 'menu' => 'settings', 'label' => 'AI & Voice', 'items' => $pick('hub',
        ['llm', 'chatmodes', 'ttscfg', 'xtts', 'sttcfg', 'pipvision', 'keys'])],
    ['key' => 'tools', 'menu' => 'settings', 'label' => 'Tools', 'items' => $pick('hub',
        ['prompts', 'automations', 'serverplugins', 'extensions'])],
];

// The top bar's menus in bar order (components/top-nav.twig), each with its icon and sections.
// Home is the brand image. The "Pages" menu of narrow screens lists the same sections in the same order, and the row
// under the bar shows the sections of the page's own menu. `also` lists the pages (relative to ui/) that have no tab of
// their own but belong to the menu, so the bar still marks it there.
$navigation['menus'] = [];
foreach ([
    'world' => ['label' => 'Roleplay', 'icon' => '📚'],
    'settings' => ['label' => 'Settings', 'icon' => '⚙️'],
    'control' => ['label' => 'Control Panel', 'icon' => '🛠️', 'also' => ['tests/tts-test.php', 'tests/stt-test.php']],
] as $key => $menu) {
    if ($key === 'control') {
        $sections = $navigation[$key];
    } else {
        $sections = array_values(array_filter($navigation['synth'], static fn (array $section): bool => $section['menu'] === $key));
    }
    $navigation['menus'][] = $menu + ['key' => $key, 'sections' => $sections];
}

return $navigation;
