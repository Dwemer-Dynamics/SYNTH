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

$distroHost = trim((string) ($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? ''));
if (preg_match('/^(\[[0-9A-Fa-f:]+\])(?::\d{1,5})?$/', $distroHost, $distroMatch) === 1
    || preg_match('/^([A-Za-z0-9.-]+)(?::\d{1,5})?$/', $distroHost, $distroMatch) === 1) {
    $distroHost = $distroMatch[1];
} else {
    $distroHost = '127.0.0.1';
}

$navigation = [
    // Where the DwemerDistro Home link goes (the distro dashboard on port 8081, outside this application).
    'distro_home' => 'http://' . $distroHost . ':8081/Dwemer-Dashboard/index.php',

    // The Settings pages of /configuration: the Settings page (its five categories are the `settings` section of the
    // menus below), then Profiles, Narrators and Player, which are their own pages. The menus show Profiles under
    // Settings, Narrators under Roleplay's Characters and Player under Roleplay's Playthrough.
    'settings' => [
        ['key' => 'globals', 'icon' => '🌐', 'label' => 'Settings', 'href' => '/configuration?tab=settings', 'route' => true],
        ['key' => 'profiles', 'icon' => '🗃️', 'label' => 'Profiles', 'href' => '/configuration?tab=profiles', 'route' => true],
        ['key' => 'npc', 'icon' => '🌟', 'label' => 'SYNTH NPCs', 'href' => '/configuration?tab=npc', 'default' => true, 'route' => true],
        ['key' => 'player', 'icon' => '🎮', 'label' => 'Player', 'href' => '/configuration?tab=player', 'route' => true],
        ['key' => 'narration', 'icon' => '🗣️', 'label' => 'Narrators', 'href' => '/configuration?tab=narration', 'route' => true],
    ],
];

// The /configuration tabs, in hub groups and order. A tab without `route` opens its classic page.
$navigation['hub'] = [
    ['key' => 'settings', 'label' => 'Settings', 'items' => [
        ...$navigation['settings'],
        ['key' => 'serverplugins', 'icon' => '🧩', 'label' => 'Server Plugins', 'href' => '/configuration?tab=serverplugins', 'route' => true],
        ['key' => 'automations', 'icon' => '🔁', 'label' => 'Automations', 'href' => '/configuration?tab=automations', 'route' => true],
    ]],
    ['key' => 'ai-voice', 'label' => 'AI & Voice', 'items' => [
        ['key' => 'llm', 'icon' => '🧠', 'label' => 'LLM', 'href' => '/configuration?tab=llm', 'route' => true],
        ['key' => 'ttscfg', 'icon' => '🔊', 'label' => 'TTS', 'href' => '/configuration?tab=ttscfg', 'route' => true],
        ['key' => 'sttcfg', 'icon' => '🎤', 'label' => 'STT', 'href' => '/configuration?tab=sttcfg', 'route' => true],
        ['key' => 'ittcfg', 'icon' => '🖼️', 'label' => 'ITT', 'href' => '/configuration?tab=ittcfg', 'route' => true],
        ['key' => 'musiccfg', 'icon' => '🎵', 'label' => 'Music', 'href' => '/configuration?tab=musiccfg', 'route' => true],
        ['key' => 'keys', 'icon' => '🔑', 'label' => 'API Keys', 'href' => '/configuration?tab=keys', 'route' => true],
    ]],
    ['key' => 'world-behavior', 'label' => 'World & Behavior', 'items' => [
        ['key' => 'npcbio', 'icon' => '📇', 'label' => 'NPC Biographies', 'href' => '/configuration?tab=npcbio', 'route' => true],
        ['key' => 'worldknowledge', 'icon' => '📜', 'label' => 'World Knowledge', 'href' => '/configuration?tab=worldknowledge', 'route' => true],
        ['key' => 'items', 'icon' => '📖', 'label' => 'Items', 'href' => '/configuration?tab=items', 'route' => true],
        ['key' => 'animations', 'icon' => '🎭', 'label' => 'Animations', 'href' => '/configuration?tab=animations', 'route' => true],
        ['key' => 'actions', 'icon' => '⚔️', 'label' => 'Actions', 'href' => '/configuration?tab=actions', 'route' => true],
        ['key' => 'prompts', 'icon' => '💬', 'label' => 'Prompts Manager', 'href' => '/configuration?tab=prompts', 'route' => true],
        ['key' => 'locations', 'icon' => '📍', 'label' => 'Locations', 'href' => '/configuration?tab=locations', 'route' => true],
        ['key' => 'factions', 'icon' => '🛡️', 'label' => 'Factions', 'href' => '/configuration?tab=factions', 'route' => true],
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

// The Control Panel tabs (/?section=control&tab=). The bare Control Panel opens Server Logs.
$navigation['control'] = [
    ['key' => 'diagnostics', 'label' => 'Diagnostics', 'aria' => 'Diagnostics pages', 'items' => [
        ['key' => 'srvlogs', 'icon' => '🌲', 'label' => 'Server Logs', 'href' => '/?section=control&tab=srvlogs', 'default' => true, 'route' => true],
        ['key' => 'requests', 'icon' => '🔍', 'label' => 'Request Logs', 'href' => '/?section=control&tab=requests', 'route' => true],
        ['key' => 'worldknowledgeaudit', 'icon' => '📖', 'label' => 'World Knowledge Audit', 'href' => '/?section=control&tab=worldknowledgeaudit', 'route' => true],
        ['key' => 'worldknowledgedynamic', 'icon' => '🌍', 'label' => 'Playthrough World Knowledge', 'href' => '/?section=control&tab=worldknowledgedynamic', 'route' => true],
    ]],
    ['key' => 'monitoring', 'label' => 'Monitoring', 'aria' => 'Monitoring pages', 'items' => [
        ['key' => 'audit', 'icon' => '📊', 'label' => 'Cost Breakdown', 'href' => '/?section=control&tab=audit', 'route' => true],
        ['key' => 'responses', 'icon' => '💬', 'label' => 'Response Queue', 'href' => '/?section=control&tab=responses', 'route' => true],
    ]],
    ['key' => 'data-tools', 'label' => 'Data & Tools', 'aria' => 'Data and tools pages', 'items' => [
        ['key' => 'storage', 'icon' => '🗄️', 'label' => 'Manage Saves', 'href' => '/?section=control&tab=storage', 'route' => true],
        ['key' => 'cache', 'icon' => '🎼', 'label' => 'Audio Cache', 'href' => '/?section=control&tab=cache', 'route' => true],
        ['key' => 'database', 'icon' => '💾', 'label' => 'Database', 'href' => '/?section=control&tab=database', 'route' => true],
    ]],
];

// The Roleplay tabs (/?section=roleplay&tab=).
$navigation['roleplay'] = [
    ['key' => 'activity-logs', 'label' => 'Activity & Logs', 'aria' => 'Activity and log pages', 'items' => [
        ['key' => 'events', 'icon' => '📝', 'label' => 'Events', 'href' => '/?section=roleplay&tab=events', 'default' => true, 'route' => true],
        ['key' => 'responselog', 'icon' => '💬', 'label' => 'AI Responses', 'href' => '/?section=roleplay&tab=responselog', 'route' => true],
    ]],
    ['key' => 'memories-records', 'label' => 'Memories & Records', 'aria' => 'Memory and record pages', 'items' => [
        ['key' => 'memory', 'icon' => '🧠', 'label' => 'Memories', 'href' => '/?section=roleplay&tab=memory', 'route' => true],
        ['key' => 'diaries', 'icon' => '📔', 'label' => 'Diaries', 'href' => '/?section=roleplay&tab=diaries', 'route' => true],
        ['key' => 'bardsongs', 'icon' => '🎵', 'label' => 'Songs', 'href' => '/?section=roleplay&tab=bardsongs', 'route' => true],
        ['key' => 'pipvision', 'icon' => '🖼️', 'label' => 'PipVision', 'href' => '/?section=roleplay&tab=pipvision', 'route' => true],
    ]],
    ['key' => 'world-quests', 'label' => 'World', 'aria' => 'World pages', 'items' => [
        ['key' => 'backgroundlife', 'icon' => '🗺️', 'label' => 'Background Life', 'href' => '/?section=roleplay&tab=backgroundlife', 'route' => true],
    ]],
];

// The menus, grouped into Roleplay (`world`) and Settings (`settings`).
// Control Panel is the third menu, built from `control`. `$pick` only regroups the lists above by key, so each tab
// keeps one label, icon and href.
$pick = static function (array $lists, array $keys, array $overrides = []) use (&$navigation): array {
    $source = [];
    foreach ($lists as $list) {
        foreach ($navigation[$list] as $entry) {
            foreach ($entry['items'] ?? [$entry] as $item) {
                $source[$item['key']] = $item;
            }
        }
    }
    $items = [];
    foreach ($keys as $key) {
        if (!isset($source[$key])) {
            throw new LogicException('ui/nav.php: a SYNTH menu names an unknown tab: ' . $key);
        }
        $items[] = ($overrides[$key] ?? []) + $source[$key];
    }
    return $items;
};
$scoped = ['scoped' => true];
$navigation['synth'] = [
    // Home (also the logo) and Player, the playthrough's own character, open the Playthrough section.
    ['key' => 'playthrough', 'menu' => 'world', 'label' => 'Playthrough', 'items' => array_merge(
        [['key' => 'home', 'icon' => '🏠', 'label' => 'Home', 'href' => '/?section=home']],
        $pick(['settings'], ['player']),
        $pick(['roleplay'], ['events', 'responselog', 'memory', 'diaries', 'bardsongs', 'backgroundlife', 'pipvision'], [
            'events' => $scoped,
            'responselog' => $scoped,
            'memory' => $scoped,
            'diaries' => $scoped,
            'bardsongs' => $scoped,
            'backgroundlife' => $scoped,
            'pipvision' => $scoped,
        ])
    )],
    ['key' => 'characters', 'menu' => 'world', 'label' => 'Characters', 'items' => $pick(['settings', 'hub'],
        ['npc', 'narration', 'npcbio', 'factions'])],
    ['key' => 'places-lore', 'menu' => 'world', 'label' => 'Places & Lore', 'items' => $pick(['hub'],
        ['worldknowledge', 'items', 'animations', 'actions', 'locations'])],
    // The five Global categories of /configuration?tab=settings, which settings.js switches in place
    // (data-settings-section), then Profiles.
    ['key' => 'settings', 'menu' => 'settings', 'label' => 'Settings', 'items' => [
        ['key' => 'common', 'icon' => '⭐', 'label' => 'Common', 'href' => '/configuration?tab=settings&settings_tab=common', 'settings_section' => true],
        ['key' => 'global-connectors', 'icon' => '🔌', 'label' => 'Models', 'href' => '/configuration?tab=settings&settings_tab=global-connectors', 'settings_section' => true],
        ['key' => 'prompt-rechat', 'icon' => '🗨️', 'label' => 'Conversations', 'href' => '/configuration?tab=settings&settings_tab=prompt-rechat', 'settings_section' => true],
        ['key' => 'context-knowledge', 'icon' => '👁️', 'label' => 'Context & Memory', 'href' => '/configuration?tab=settings&settings_tab=context-knowledge', 'settings_section' => true],
        ['key' => 'world', 'icon' => '🌍', 'label' => 'World & Lore', 'href' => '/configuration?tab=settings&settings_tab=world', 'settings_section' => true],
        ...$pick(['settings'], ['profiles']),
    ]],
    ['key' => 'ai-voice', 'menu' => 'settings', 'label' => 'AI & Voice', 'items' => $pick(['hub'],
        ['llm', 'ttscfg', 'sttcfg', 'ittcfg', 'musiccfg', 'keys'])],
    ['key' => 'tools', 'menu' => 'settings', 'label' => 'Tools', 'items' => $pick(['hub'], ['prompts', 'serverplugins', 'automations'])],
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
