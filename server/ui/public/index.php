<?php

/**
 * Runs the Slim/Twig dashboard under the application's /ui path.
 *
 * .htaccess (and router.php, which reads it) sends the bare /ui/ (Home), extension-less paths such as /ui/configuration,
 * the /ui/assets/ files and the URLs of the retired classic scripts (R13: the iframe hubs and the replaced pages) here.
 * R13d retired the last classic pages and their shell; only the connector test tools (ui/tests, ui/core/tests) answer
 * their own URLs. A page adds a row to a page table below, its old URLs to legacy-redirects.php and a `route` flag to its
 * ui/nav.php tab. Navigation is ui/nav.php (read through navigation.php); every page renders inside layouts/shell.twig
 * (through layouts/page.twig).
 *
 * Routes, as in chevo (abeiro/chevo ui/public/index.php):
 *   /configuration?tab=<hub tab>               $configurationPages
 *   /?section=home|roleplay|control[&tab=…]   $sectionPages (the bare /ui/ is Home)
 *   /tts-studio                                $studioPage
 *   /tts-studio/pronunciations                 the pronunciation rules (P43)
 *   /entity/{entity}                           the read-only record browser, for any generic edit API entity
 *   /about-style                               the theme token probe
 *   /database-manager                          302 to the Database page (/?section=control&tab=database)
 *   /<retired script>.php                      302 by legacy-redirects.php, else 404
 * A tab with no page here opens its classic page (302), and an unknown tab the section's default page, so an old or
 * mistyped link never ends on an error.
 */
declare(strict_types=1);

ini_set('display_errors', '0');

// The browser guard runs before anything else: Host allowlist and same-origin evidence (lib/management_request_guard.php).
require_once dirname(__DIR__, 2) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 2) . '/lib/autoload.php';

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Exception\HttpMethodNotAllowedException;
use Slim\Exception\HttpNotFoundException;
use Slim\Factory\AppFactory;
use Slim\Views\Twig;
use Slim\Views\TwigMiddleware;
use Synth\Bootstrap;
use Synth\Core\Entities\System\Npc;
use Synth\Lib\ServerBuild;
use Synth\Lib\Ui\ManagementGuardMiddleware;
use Synth\Managers\ConfigManager\FavoriteSettings;
use Twig\TwigFunction;

if (!class_exists(AppFactory::class) || !class_exists(Twig::class)) {
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    echo "The dashboard libraries are not installed. Run composer install from composer.lock.\n";
    return;
}

// The base path is whatever precedes /ui in the request, so the app works at the root and below an alias such as
// /synth. It is taken from the raw path, as Slim matches routes against it.
$synthUiRequestPath = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/ui'), PHP_URL_PATH);
$synthUiRequestPath = is_string($synthUiRequestPath) ? $synthUiRequestPath : '/ui';
$synthAppBasePath = preg_match('~^(.*?)/ui(?:/|$)~', $synthUiRequestPath, $synthUiMatch) === 1 ? $synthUiMatch[1] : '';
$synthUiBasePath = $synthAppBasePath . '/ui';
// The API the page modules read (SynthUi.url): /api/v1 and its generic edit API.
$synthApiRootPath = $synthAppBasePath . '/api/v1';
$synthApiBasePath = $synthApiRootPath . '/edit';

$app = AppFactory::create();
$app->setBasePath($synthUiBasePath);

// The Twig cache stays off: the WSL deploy's unanchored --exclude=cache/ would skip any cache folder.
$twig = Twig::create(dirname(__DIR__) . '/templates', ['cache' => false]);
$twigEnvironment = $twig->getEnvironment();
$twigEnvironment->addGlobal('app_base_path', $synthAppBasePath);
$twigEnvironment->addGlobal('ui_base_path', $synthUiBasePath);
$twigEnvironment->addGlobal('api_root_path', $synthApiRootPath);
$twigEnvironment->addGlobal('api_base_path', $synthApiBasePath);
// The legacy theme (ui/css/synth-theme.css) is linked, not copied; it imports the --synth-* tokens (ui/assets/css/tokens.css).
$twigEnvironment->addGlobal('synth_theme_href', $synthAppBasePath . '/ui/css/synth-theme.css');
// The navigation (ui/nav.php) and the legacy redirect lookup (navigation.php).
require_once __DIR__ . '/navigation.php';
$navigation = synth_nav();
$twigEnvironment->addGlobal('nav', $navigation);
$synthDistroHost = trim((string) ($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? ''));
if (preg_match('/^(\[[0-9A-Fa-f:]+\])(?::\d{1,5})?$/', $synthDistroHost, $synthDistroMatch) === 1
    || preg_match('/^([A-Za-z0-9.-]+)(?::\d{1,5})?$/', $synthDistroHost, $synthDistroMatch) === 1) {
    $synthDistroHost = $synthDistroMatch[1];
} else {
    $synthDistroHost = '127.0.0.1';
}
$twigEnvironment->addGlobal('distro_home_url', 'http://' . $synthDistroHost . ':8081/Dwemer-Dashboard/index.php');
$twigEnvironment->addGlobal('synth_dev_build', synth_nav_dev_build());
// The dashboard session token (lib/management_request_guard.php). It is created only when a template asks for it.
$twigEnvironment->addFunction(new TwigFunction('csrf_token', static fn(): string => synthManagementCsrfToken()));

// Middleware runs last added first: errors, then the guard, then routing, then Twig.
$app->add(TwigMiddleware::create($app, $twig));
$app->addRoutingMiddleware();
$app->add(new ManagementGuardMiddleware($app->getResponseFactory()));
$errorMiddleware = $app->addErrorMiddleware(false, true, true);
// An unknown path or a wrong method is the client's mistake: answer it plainly, as the root index.php does, without
// a stack trace in the server log for every probe. Every other error keeps the default handler and is logged.
$errorMiddleware->setErrorHandler(
    [HttpNotFoundException::class, HttpMethodNotAllowedException::class],
    static function (ServerRequestInterface $request, Throwable $error) use ($app): ResponseInterface {
        $notAllowed = $error instanceof HttpMethodNotAllowedException;
        $response = $app->getResponseFactory()->createResponse($notAllowed ? 405 : 404)
            ->withHeader('Content-Type', 'text/plain; charset=utf-8')
            ->withHeader('Cache-Control', 'no-store');
        if ($notAllowed) {
            $response = $response->withHeader('Allow', implode(', ', $error->getAllowedMethods()));
        }
        $response->getBody()->write($notAllowed ? "Method not allowed.\n" : "Not found.\n");

        return $response;
    },
    true
);

// Probe page: proves the Slim, Twig, guard and asset stack and shows the theme tokens the pages draw with. Read-only.
$app->get('/about-style', static function (ServerRequestInterface $request, ResponseInterface $response): ResponseInterface {
    $themeFile = dirname(__DIR__) . '/assets/css/tokens.css';
    $theme = is_file($themeFile) ? (string) file_get_contents($themeFile) : '';
    preg_match_all('~^\s*(--synth-[a-z0-9-]+)\s*:\s*([^;]+);~m', $theme, $matches, PREG_SET_ORDER);
    $tokens = [];
    foreach ($matches as [, $name, $value]) {
        $value = trim($value);
        $swatch = null;
        if (str_ends_with($name, '-rgb')) {
            $swatch = 'rgb(var(' . $name . '))';
        } elseif (preg_match('~^(?:#|rgba?\(|hsla?\(|var\()~', $value) === 1) {
            $swatch = 'var(' . $name . ')';
        }
        $tokens[$name] ??= ['name' => $name, 'value' => $value, 'swatch' => $swatch];
    }

    return Twig::fromRequest($request)->render($response, 'about-style.twig', [
        'tokens' => array_values($tokens),
        'stack' => [
            'PHP' => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
            'Slim' => \Slim\App::VERSION,
            'Twig' => \Twig\Environment::VERSION,
        ],
    ])->withHeader('Cache-Control', 'no-store');
});

// Old bookmarks the Slim side still answers: the rows of ui/public/legacy-redirects.php keyed by a Slim path
// (configuration, tts-studio, …). Each redirects (302, Cache-Control: no-store) before any page is chosen. The rows
// keyed by a retired classic script are answered by the route at the end, where .htaccess sends those URLs.
$legacyRedirect = static function (ServerRequestInterface $request) use ($synthUiBasePath): ?string {
    $path = substr($request->getUri()->getPath(), strlen($synthUiBasePath));
    $path = trim($path, '/');

    return synth_legacy_redirect($path, $request->getQueryParams(), $synthUiBasePath);
};

// The pages, one entry each. /configuration pages are chosen by ?tab=, the root pages by ?section= and ?tab= (no
// section is Home). Tabs, labels and menus are ui/nav.php's; a page sets nav_menu and nav_current to mark them. An
// entry names:
//   template   the page skeleton under ui/templates;
//   menu, tab  the ui/nav.php menu and tab it marks (nav_menu, nav_current);
//   no_store   the page shows live or private state, so the browser must not cache it;
//   loader     the one server-side read the page needs, from $dataLoaders below;
//   vars       fixed template variables (the connector pages name their entity and wording here).
// The four connector menus share one workbench (connectors.twig, assets/connectors.js), as in chevo.
$connectorPage = static fn (string $tab, string $entity, string $kind, string $note): array => [
    'template' => 'connectors.twig', 'menu' => 'settings', 'tab' => $tab, 'no_store' => true,
    'vars' => ['connector' => ['entity' => $entity, 'kind' => $kind, 'tab' => $tab, 'note' => $note]],
];
$configurationPages = [
    'llm' => $connectorPage('llm', 'llm-connector', 'LLM', 'Language model connectors for NPC replies and tasks'),
    'ttscfg' => $connectorPage('ttscfg', 'tts-connector', 'TTS', 'Text-to-speech connectors for NPC voices'),
    'sttcfg' => $connectorPage('sttcfg', 'stt-connector', 'STT', "Speech-to-text connectors for the player's microphone"),
    'ittcfg' => $connectorPage('ittcfg', 'itt-connector', 'ITT', 'Image-to-text connectors for PipVision and vision'),
    // The music presets (music-connector, server music connectors).
    'musiccfg' => ['template' => 'music-connectors.twig', 'menu' => 'settings', 'tab' => 'musiccfg', 'no_store' => true, 'loader' => 'musicModels'],
    'keys' => ['template' => 'keys.twig', 'menu' => 'settings', 'tab' => 'keys', 'no_store' => true, 'loader' => 'apiKeyTestToken'],
    // The library pages (P38): World > Characters and World > Places & Lore.
    'factions' => ['template' => 'factions.twig', 'menu' => 'world', 'tab' => 'factions', 'no_store' => true],
    'npcbio' => ['template' => 'biographies.twig', 'menu' => 'world', 'tab' => 'npcbio', 'no_store' => true],
    'worldknowledge' => ['template' => 'worldknowledge.twig', 'menu' => 'world', 'tab' => 'worldknowledge', 'no_store' => true],
    'items' => ['template' => 'descriptions.twig', 'menu' => 'world', 'tab' => 'items', 'no_store' => true],
    // WP3: the Fallout 4 gesture idles NPCs can play (managers/DialogueManager/GestureCatalog), read only.
    'animations' => ['template' => 'animations.twig', 'menu' => 'world', 'tab' => 'animations', 'no_store' => true, 'loader' => 'gestureCatalog'],
    // P40: the Player page (background, diary, quests and reads). Its Settings tab is also the Playthrough menu's first.
    'player' => ['template' => 'player.twig', 'menu' => 'playthrough', 'tab' => 'player', 'no_store' => true],
    // P41: the location catalog, read from /api/v1/locations/catalog. World > Places & Lore, as in chevo.
    'locations' => ['template' => 'locations.twig', 'menu' => 'world', 'tab' => 'locations', 'no_store' => true],
    // P42: the read-only Action Catalog over the action registry (managers/ActionsManager/ActionCatalog).
    'actions' => ['template' => 'action-catalog.twig', 'menu' => 'world', 'tab' => 'actions', 'no_store' => true],
    // P39: the NPC list and editor over the edit API. World > Characters, as in chevo.
    'npc' => ['template' => 'npcs.twig', 'menu' => 'world', 'tab' => 'npc', 'no_store' => true],
    // P35: Settings (five categories over /api/v1/edit/config), Profiles (/api/v1/edit/profile) and the Prompts Manager
    // (/api/v1/prompts). Settings is chevo's tab=settings; it marks the ui/nav.php `globals` tab.
    'settings' => ['template' => 'settings.twig', 'menu' => 'settings', 'tab' => 'globals', 'no_store' => true, 'loader' => 'settingLabels'],
    'profiles' => ['template' => 'profiles.twig', 'menu' => 'settings', 'tab' => 'profiles', 'no_store' => true, 'loader' => 'settingLabels'],
    'prompts' => ['template' => 'prompts.twig', 'menu' => 'settings', 'tab' => 'prompts', 'no_store' => true],
    // R13b: the last classic Settings and World pages.
    'automations' => ['template' => 'automations.twig', 'menu' => 'settings', 'tab' => 'automations', 'no_store' => true],
    'serverplugins' => ['template' => 'server-plugins.twig', 'menu' => 'settings', 'tab' => 'serverplugins', 'no_store' => true],
    'narration' => ['template' => 'narrator.twig', 'menu' => 'world', 'tab' => 'narration', 'no_store' => true],
];
$sectionPages = [
    // Home is the section's page with no tab (/?section=home, P40).
    'home' => ['' => ['template' => 'home.twig', 'menu' => 'home', 'no_store' => true, 'loader' => 'versions']],
    // P37: the Roleplay pages. Events (with delete and undo); tabs not here open their legacy page.
    'roleplay' => [
        'events' => ['template' => 'roleplay-events.twig', 'menu' => 'playthrough', 'tab' => 'events', 'no_store' => true],
        // P37b: AI Responses (ratings, review, Explain on click) and Memories (over P10's memory-edits).
        'responselog' => ['template' => 'roleplay-responses.twig', 'menu' => 'playthrough', 'tab' => 'responselog', 'no_store' => true],
        'memory' => ['template' => 'roleplay-memories.twig', 'menu' => 'playthrough', 'tab' => 'memory', 'no_store' => true],
        // P37c: the diary books, as CHIM's Diaries tab, and the PipVision gallery (CHIM's Soulgaze tab).
        'diaries' => ['template' => 'roleplay-diaries.twig', 'menu' => 'playthrough', 'tab' => 'diaries', 'no_store' => true],
        'pipvision' => ['template' => 'roleplay-pipvision.twig', 'menu' => 'playthrough', 'tab' => 'pipvision', 'no_store' => true],
        // CHIM's Songs tab over the song repertoire (managers/DialogueManager/SongLibrary).
        'bardsongs' => ['template' => 'roleplay-bard-songs.twig', 'menu' => 'playthrough', 'tab' => 'bardsongs', 'no_store' => true],
        // P28/P32: Background Life, one page as in CHIM: the map with the roster beside it, and History (bgl_tab=history).
        'backgroundlife' => ['template' => 'roleplay-bgl.twig', 'menu' => 'playthrough', 'tab' => 'backgroundlife', 'no_store' => true],
    ],
    'control' => [
        // P33a: the read-only views. Each page reads its rows from /api/v1 (control/* routes, or the edit API).
        'requests' => ['template' => 'control-request-logs.twig', 'menu' => 'control', 'tab' => 'requests', 'no_store' => true],
        'responses' => ['template' => 'control-response-queue.twig', 'menu' => 'control', 'tab' => 'responses', 'no_store' => true],
        'audit' => ['template' => 'control-cost-breakdown.twig', 'menu' => 'control', 'tab' => 'audit', 'no_store' => true],
        'cache' => ['template' => 'control-cache.twig', 'menu' => 'control', 'tab' => 'cache', 'no_store' => true],
        'worldknowledgeaudit' => ['template' => 'control-worldknowledge-audit.twig', 'menu' => 'control', 'tab' => 'worldknowledgeaudit', 'no_store' => true],
        // CHIM 4's Playthrough Oghma: what this save learned in play, over the dynamic World Knowledge rules.
        'worldknowledgedynamic' => ['template' => 'control-worldknowledge-dynamic.twig', 'menu' => 'control', 'tab' => 'worldknowledgedynamic', 'no_store' => true],
        // P34: Server Logs and Diagnose, from /api/v1/control/server-logs.
        'srvlogs' => ['template' => 'control-server-logs.twig', 'menu' => 'control', 'tab' => 'srvlogs', 'no_store' => true],
        // R13b: Manage Saves, the read-only playthrough list (snapshots stay paused).
        'storage' => ['template' => 'control-playthroughs.twig', 'menu' => 'control', 'tab' => 'storage', 'no_store' => true],
        // P44: the Database page (backups, restore, maintenance, reset) over /api/v1/edit/database.
        'database' => ['template' => 'control-database.twig', 'menu' => 'control', 'tab' => 'database', 'no_store' => true],
    ],
];
// TTS Studio (/tts-studio?tab=, P43): one page for every tab of ui/nav.php's studio row; the studioTab loader picks it.
// Studio is a sub-tab of TTS (layouts/tts-studio.twig), so its pages mark the TTS tab.
$studioPage = ['template' => 'tts-studio.twig', 'menu' => 'settings', 'tab' => 'ttscfg', 'no_store' => true, 'loader' => 'studioTab'];

// Where a tab with no page above lives: the ui/nav.php list that holds the section's tabs and the section's default
// page. A known tab opens its own href (a classic page); anything else (an unknown or retired tab) the default page.
$legacyHomes = [
    'configuration' => ['list' => 'hub', 'home' => '/configuration?tab=npc'],
    'home' => ['list' => null, 'home' => '/?section=home'],
    'roleplay' => ['list' => 'roleplay', 'home' => '/?section=roleplay&tab=events'],
    'control' => ['list' => 'control', 'home' => '/?section=control&tab=srvlogs'],
    'tts-studio' => ['list' => 'hub', 'home' => '/tts-studio?tab=samples'],
];
$legacyLocation = static function (string $where, ?string $tab) use ($legacyHomes, $navigation, $synthUiBasePath): string {
    $legacy = $legacyHomes[$where];
    $target = $legacy['home'];
    foreach ($legacy['list'] === null ? [] : ($navigation[$legacy['list']] ?? []) as $group) {
        foreach ($group['items'] ?? [] as $item) {
            // A `route` tab's href is a Slim URL; with no page here it would come straight back, so it goes home.
            if ($tab !== null && ($item['key'] ?? null) === $tab && empty($item['route']) && isset($item['href'])) {
                $target = (string) $item['href'];
            }
        }
    }

    return $synthUiBasePath . $target;
};

// The data a page reads while it renders, by name. Each gets the request and returns the template variables it sets,
// plus no_store when its result must not be cached. Keep loaders cheap: no backups, scans or external calls.
$dataLoaders = [
    // Home's version line: this server's version and release date, and the plugin version the game last sent
    // during session initialization (falling back to the legacy conf value, else N/A).
    'versions' => static function (): array {
        $root = dirname(__DIR__, 2);
        $reported = null;
        try {
            require_once $root . '/lib/runtime_bootstrap.php';
            \Synth\Lib\Logger::suspendFileWrites();
            if (function_exists('pg_connect')) {
                $db = synthRuntimeConnectDatabase($root, 2);
                $tables = $db->fetchOne(
                    "SELECT to_regclass('public.core_runtime_session') AS sessions, to_regclass('public.core_config_setting') AS settings"
                );
                if (is_array($tables) && !empty($tables['sessions'])) {
                    $row = $db->fetchOne(
                        "SELECT client_version FROM public.core_runtime_session WHERE client_version IS NOT NULL AND btrim(client_version) <> '' ORDER BY updated_at DESC LIMIT 1"
                    );
                    if (is_array($row) && isset($row['client_version']) && is_string($row['client_version']) && trim($row['client_version']) !== '') {
                        $reported = $row['client_version'];
                    }
                }
                if ($reported === null && is_array($tables) && !empty($tables['settings'])) {
                    $legacy = $db->fetchOne(
                        "SELECT config_value FROM public.core_config_setting WHERE scope = 'conf' AND config_key = 'plugin_dll_version' LIMIT 1"
                    );
                    if (is_array($legacy) && isset($legacy['config_value']) && is_string($legacy['config_value']) && trim($legacy['config_value']) !== '') {
                        $reported = $legacy['config_value'];
                    }
                }
            }
        } catch (\Throwable) {
            // No database: the plugin version is not known.
        }

        return ['vars' => [
            'server_version' => ServerBuild::version($root),
            'server_release_date' => ServerBuild::RELEASE_DATE,
            'plugin_version' => ServerBuild::formatPluginVersion($reported),
        ]];
    },
    // TTS Studio's open tab: ?tab= when it is a tab of ui/nav.php's studio row, else Voice Samples.
    'studioTab' => static function (ServerRequestInterface $request) use ($navigation): array {
        $tab = $request->getQueryParams()['tab'] ?? 'samples';
        $tabs = [];
        foreach ($navigation['studio'] as $group) {
            foreach ($group['items'] as $item) {
                $tabs[$item['key']] = $item;
            }
        }
        $current = is_string($tab) && isset($tabs[$tab]) && !empty($tabs[$tab]['route']) ? $tabs[$tab] : $tabs['samples'];

        return ['vars' => ['studio_tab' => $current['key'], 'studio_item' => $current]];
    },
    // API Keys: the session token ui/core/tests/apikey_test.php checks before it sends a key to a provider.
    'apiKeyTestToken' => static function (): array {
        if (session_status() === PHP_SESSION_NONE) {
            @session_start();
        }
        $token = $_SESSION['synth_api_key_csrf'] ?? null;
        if (!is_string($token) || preg_match('/^[a-f0-9]{64}$/D', $token) !== 1) {
            $token = bin2hex(random_bytes(32));
            $_SESSION['synth_api_key_csrf'] = $token;
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        return ['vars' => ['key_test_token' => $token], 'no_store' => true];
    },
    // Music: the models each music service offers (MusicConnector::MODELS); none on a server without music connectors.
    'musicModels' => static function (): array {
        $class = '\Synth\Core\Entities\System\MusicConnector';

        return ['vars' => ['music_models' => class_exists($class) ? $class::MODELS : []]];
    },
    // The Animations page: GestureCatalog's reviewed cues and the imported clips with their switches, the shipped CSV
    // presets, and whether gestures are on at all.
    'gestureCatalog' => static function (): array {
        try {
            \Synth\Core\DbManager\Database::boot(Bootstrap::boot(dirname(__DIR__, 2))->db);
            $catalog = \Synth\Managers\DialogueManager\GestureCatalog::class;

            return ['vars' => ['gestures' => $catalog::rows(), 'gestures_on' => $catalog::enabled(),
                'gesture_clips' => \Synth\Core\Entities\System\GestureClip::all(Bootstrap::db()),
                'gesture_presets' => \Synth\Managers\DialogueManager\GesturePack::presets()]];
        } catch (\Throwable $error) {
            \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'animations', 'catalog read failed: ' . get_class($error));

            return ['vars' => ['gestures' => [], 'gestures_unavailable' => true]];
        }
    },
    // The Settings and Profiles pages' labels: each declared setting's display name (lib/settings.php, the names the
    // classic pages show) and the Context Selections choices with their defaults. Read from code and conf_schema.json
    // only: no database. Values and overrides come from the edit API.
    'settingLabels' => static function (): array {
        require_once dirname(__DIR__, 2) . '/lib/settings.php';
        $labels = [];
        foreach (array_keys(synthFlattenConfSchema()) as $key) {
            $labels[$key] = synthPrettySettingLabel((string) $key);
        }

        // What these settings use while unset; the edit API reports them as null. Named keys only: conf.php holds secrets.
        $defaults = array_intersect_key(\Synth\Bootstrap::readConfiguration(dirname(__DIR__, 2)), array_flip(['BORED_EVENT',
            'RECHAT_MODE', 'RECHAT_H', 'RECHAT_P', 'RECHAT_ALLOW_ACTIONS', 'RPG_COMMENTS', 'RPG_COMMENTS_CHANCE', 'EMOTEMOODS']));
        $catalog = \Synth\Managers\ContextManager\EventCommentCatalog::class;
        $events = [];
        foreach (synthFlattenConfSchema()['RPG_COMMENTS']['values'] ?? [] as $key) {
            // 'lockpick' is an older key that no client reports.
            if ($key !== 'lockpick' && $catalog::has($event = $catalog::canonical($key))) {
                $events[$key] = ['event' => $event, 'wait' => $catalog::row($event)['cooldown']];
            }
        }

        return ['vars' => ['setting_labels' => $labels, 'local_defaults' => $defaults, 'comment_events' => $events, 'context_options' => [
            'catalog' => synthGetPromptContextOptionCatalog(),
            'defaults' => synthGetDefaultPromptContextOptions(),
        ]]];
    },
];

$redirect = static function (ResponseInterface $response, string $location): ResponseInterface {
    return $response->withStatus(302)->withHeader('Location', $location)->withHeader('Cache-Control', 'no-store');
};
$renderPage = static function (ServerRequestInterface $request, ResponseInterface $response, array $page, array $vars = []) use ($dataLoaders, $synthUiBasePath): ResponseInterface {
    $loaded = isset($page['loader']) ? $dataLoaders[$page['loader']]($request) : [];
    if (($page['no_store'] ?? false) || ($loaded['no_store'] ?? false)) {
        $response = $response->withHeader('Cache-Control', 'no-store');
    }

    if ($page['template'] !== 'settings.twig') {
        $vars['setting_search_labels'] = FavoriteSettings::searchLabels();
    }

    $queryParams = $request->getQueryParams();
    $scopePlaythrough = $queryParams['playthrough'] ?? null;
    $scopeQuery = is_string($scopePlaythrough) && preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/D', $scopePlaythrough) === 1
        ? '&playthrough=' . rawurlencode($scopePlaythrough)
        : '';
    $isConfigurationPlayer = $request->getUri()->getPath() === $synthUiBasePath . '/configuration'
        && ($page['template'] ?? '') === 'player.twig';
    $embedded = $isConfigurationPlayer && ($queryParams['ingame'] ?? null) === '1';

    return Twig::fromRequest($request)->render($response, $page['template'], ($loaded['vars'] ?? []) + ($page['vars'] ?? []) + $vars + [
        'nav_menu' => $page['menu'] ?? null,
        'nav_current' => $page['tab'] ?? null,
        'scope_query' => $scopeQuery,
        'embedded' => $embedded,
    ]);
};
$tabOf = static function (array $query): ?string {
    $tab = $query['tab'] ?? null;

    return is_string($tab) && $tab !== '' ? $tab : null;
};

// SYNTH Control knows the game identity, not the editor's row id. Resolve it behind the same browser guard,
// then discard all supplied parameters and open only the existing numeric NPC link.
$openActor = static function (ResponseInterface $response, array $query, string $rawQuery) use ($redirect): ResponseInterface {
    $response = $response->withHeader('Cache-Control', 'no-store')->withHeader('Referrer-Policy', 'no-referrer');
    // PHP folds repeated and bracketed keys. Only accept the four original Control selectors.
    $keys = [];
    foreach (explode('&', $rawQuery) as $pair) {
        $keys[] = urldecode(explode('=', $pair, 2)[0]);
    }
    $form = $query['actor'] ?? null;
    $playthrough = $query['playthrough'] ?? null;
    $plugin = $query['plugin'] ?? '';
    $runtime = $query['runtime'] ?? '';
    if (!is_string($form) || !preg_match('/^(?:0x[0-9A-F]{8}|local-[0-9a-f]{6})$/D', $form)
        || in_array($form, ['0x00000000', '0x00000014', 'local-000000'], true)
        || !is_string($playthrough) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/D', $playthrough)
        || !is_string($plugin) || !is_string($runtime) || count($query) !== 4
        || count($keys) !== 4 || array_diff(['tab', 'actor', 'playthrough', str_starts_with($form, '0xFF') ? 'runtime' : 'plugin'], $keys) !== []
        || (str_starts_with($form, '0xFF')
            ? $plugin !== '' || !preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/iD', $runtime)
            : $runtime !== '' || strlen($plugin) > 255 || !preg_match('~^[^/\\\\\x00-\x1f\x7f]+\.(esm|esp|esl)$~iuD', $plugin))) {
        $response->getBody()->write('Invalid NPC selection. Reopen SYNTH Control.');
        return $response->withStatus(400)->withHeader('Content-Type', 'text/plain; charset=utf-8');
    }
    try {
        $db = Bootstrap::boot(dirname(__DIR__, 2))->db;
        $id = Npc::editorIdForActor($db, $playthrough, $form, $plugin, $runtime);
    } catch (\Throwable) {
        $response->getBody()->write('The NPC editor is unavailable. Try again later.');
        return $response->withStatus(503)->withHeader('Content-Type', 'text/plain; charset=utf-8');
    }
    if ($id === null || $id < 1 || $id > 2147483647) {
        $response->getBody()->write('No unique registered NPC matches this selection.');
        return $response->withStatus(404)->withHeader('Content-Type', 'text/plain; charset=utf-8');
    }
    return $redirect($response, '?tab=npc&npc=' . $id);
};

// /?section=…&tab=… (no section is Home) and /configuration?tab=…
$renderSection = static function (ServerRequestInterface $request, ResponseInterface $response) use (
    $legacyRedirect, $redirect, $renderPage, $tabOf, $sectionPages, $configurationPages, $legacyLocation, $synthUiBasePath, $openActor
): ResponseInterface {
    $location = $legacyRedirect($request);
    if ($location !== null) {
        return $redirect($response, $location);
    }
    $query = $request->getQueryParams();
    $tab = $tabOf($query);
    if ($request->getUri()->getPath() === $synthUiBasePath . '/configuration') {
        if ($tab === 'worldknowledge') {
            $wkView = is_string($query['view'] ?? null) ? $query['view'] : 'articles';
            if (in_array($wkView, ['catalog-admin', 'authored-admin', 'dynamic', 'world'], true)) {
                return $renderPage($request, $response, [
                    'template' => 'worldknowledge.twig', 'menu' => 'world', 'tab' => 'worldknowledge',
                    'no_store' => true, 'vars' => ['knowledge_view' => $wkView === 'world' ? 'dynamic' : $wkView],
                ]);
            }
            if (in_array($wkView, ['gameplay', 'rumors', 'facts', 'people'], true)) {
                $listMode = is_string($query['list'] ?? null) && in_array($query['list'], ['rumors', 'learned'], true)
                    ? $query['list']
                    : ($wkView === 'rumors' ? 'rumors' : 'learned');
                return $renderPage($request, $response, [
                    'template' => 'worldknowledge-play.twig', 'menu' => 'world', 'tab' => 'worldknowledge',
                    'no_store' => true, 'vars' => ['knowledge_view' => 'gameplay', 'knowledge_list' => $listMode],
                ]);
            }
        }
        if ($tab === 'npc' && array_key_exists('actor', $query)) {
            return $openActor($response, $query, $request->getUri()->getQuery());
        }
        $where = 'configuration';
        $pages = $configurationPages;
    } else {
        $section = $query['section'] ?? 'home';
        if ($section === 'control' && $tab === 'automations') {
            return $redirect($response, $synthUiBasePath . '/configuration?tab=automations');
        }
        $where = is_string($section) && isset($sectionPages[$section]) ? $section : 'home';
        $pages = $sectionPages[$where];
        // Support CHIM 4's /?section=home&quickstart=1 route, plus bare /ui/ 302-redirect when Quickstart is pending.
        if ($where === 'home' && $tab === null) {
            if (($query['quickstart'] ?? null) === '1') {
                return $renderPage($request, $response, ['template' => 'quickstart.twig', 'menu' => 'settings', 'no_store' => true]);
            }
            if ($query === []) {
                $pending = false;
                try {
                    $db = Bootstrap::boot(dirname(__DIR__, 2))->db;
                    \Synth\Core\DbManager\Database::boot($db);
                    $pending = \Synth\Managers\Setup\Quickstart::isPending($db);
                } catch (\Throwable) {
                    $pending = false;
                }
                if ($pending) {
                    return $redirect($response, $synthUiBasePath . '/?section=home&quickstart=1');
                }
            }
        }
        // The Adventure journal is the Adventure subtab of Events (CHIM 4): ?tab=events&view=adventure, with Events
        // marked in the nav. The old ?tab=adventure address redirects there, keeping its day.
        if ($where === 'roleplay' && $tab === 'adventure') {
            $day = is_string($query['day'] ?? null) && preg_match('/^[0-9]{1,9}$/D', $query['day']) === 1 ? '&day=' . $query['day'] : '';
            return $redirect($response, $synthUiBasePath . '/?section=roleplay&tab=events&view=adventure' . $day);
        }
        if ($where === 'roleplay' && $tab === 'events' && ($query['view'] ?? null) === 'adventure') {
            return $renderPage($request, $response, ['template' => 'roleplay-adventure.twig', 'menu' => 'playthrough', 'tab' => 'events', 'no_store' => true]);
        }
    }
    if (isset($pages[$tab ?? ''])) {
        return $renderPage($request, $response, $pages[$tab ?? '']);
    }

    return $redirect($response, $legacyLocation($where, $tab));
};

$app->get('', $renderSection);
$app->get('/', $renderSection);
$app->get('/configuration', $renderSection);
$app->get('/tts-studio', static function (ServerRequestInterface $request, ResponseInterface $response) use (
    $legacyRedirect, $redirect, $renderPage, $studioPage, $legacyLocation
): ResponseInterface {
    $location = $legacyRedirect($request);
    if ($location !== null) {
        return $redirect($response, $location);
    }
    if (($request->getQueryParams()['tab'] ?? '') === 'fillers') {
        return $redirect($response, 'tts-studio/fillers');
    }
    if ($studioPage === null) {
        return $redirect($response, $legacyLocation('tts-studio', null));
    }

    return $renderPage($request, $response, $studioPage);
});

// Keep the Studio form and its dashboard token out of shared caches.
$app->get('/tts-studio/fillers', static function (ServerRequestInterface $request, ResponseInterface $response) use ($renderPage): ResponseInterface {
    return $renderPage($request, $response, ['template' => 'tts-fillers.twig', 'menu' => 'settings', 'tab' => 'ttscfg', 'no_store' => true]);
});

// TTS Studio > Pronunciations (P43): the rule list and editor over /api/v1/tts/pronunciations.
$app->get('/tts-studio/pronunciations', static function (ServerRequestInterface $request, ResponseInterface $response) use ($renderPage): ResponseInterface {
    return $renderPage($request, $response, ['template' => 'pronunciations.twig', 'menu' => 'settings', 'tab' => 'ttscfg', 'no_store' => true]);
});
// The read-only record browser of one generic edit API entity (EntityCatalog). The name is checked against the
// catalog here, so an unknown entity is a plain 404 and never reaches the page; the page reads /api/v1/edit itself.
$app->get('/entity/{entity:[a-z][a-z0-9-]*}', static function (
    ServerRequestInterface $request,
    ResponseInterface $response,
    array $arguments
) use ($renderPage): ResponseInterface {
    $entity = (string) $arguments['entity'];
    if (!in_array($entity, \Synth\Core\DbManager\Editor\EntityCatalog::genericNames(), true)) {
        throw new HttpNotFoundException($request);
    }

    return $renderPage($request, $response, ['template' => 'entity.twig', 'no_store' => true], [
        'entity' => $entity,
        'entity_label' => \Synth\Core\DbManager\Editor\EntityCatalog::get($entity)['label'] ?? $entity,
    ]);
});

// Quickstart and the setup guidance (R13d; formerly ui/quickstart.php and ui/synth_setup.php). Both mark the Settings menu.
$app->get('/quickstart', static function (ServerRequestInterface $request, ResponseInterface $response) use ($renderPage): ResponseInterface {
    return $renderPage($request, $response, ['template' => 'quickstart.twig', 'menu' => 'settings', 'no_store' => true]);
});
$app->get('/setup', static function (ServerRequestInterface $request, ResponseInterface $response) use ($renderPage): ResponseInterface {
    return $renderPage($request, $response, ['template' => 'setup.twig', 'menu' => 'settings', 'no_store' => true]);
});

// The old Control Panel > Database Manager link (the DwemerDistro dashboard's page) now opens the Database page (P44).
$app->get('/database-manager', static function (ServerRequestInterface $request, ResponseInterface $response) use ($redirect, $synthUiBasePath): ResponseInterface {
    return $redirect($response, $synthUiBasePath . '/?section=control&tab=database');
});

// The retired classic scripts (R13), which .htaccess sends here: a bookmark answers 302 by legacy-redirects.php, any
// other URL 404. ui/index.php?section= is the root's own address, so it renders like /ui/?section=.
$app->get('/{script:(?:core/)?[A-Za-z0-9_-]+\.php}', static function (
    ServerRequestInterface $request,
    ResponseInterface $response,
    array $arguments
) use ($legacyRedirect, $redirect, $renderSection): ResponseInterface {
    if ($arguments['script'] === 'index.php' && isset($request->getQueryParams()['section'])) {
        return $renderSection($request, $response);
    }
    $location = $legacyRedirect($request);
    if ($location === null) {
        throw new HttpNotFoundException($request);
    }

    return $redirect($response, $location);
});

// UI assets: a file under ui/assets whose type is listed in $assetTypes, addressed by its path there
// (/ui/assets/about-style.css). This is a security boundary. A path is served only when:
//   - every segment is letters, digits, "_", "-" and ".", and starts with neither "." nor nothing, so "..", hidden
//     files, empty segments, backslashes, drive letters, absolute paths, encoded separators and NUL never match;
//   - its extension is in $assetTypes, which also gives the Content-Type (other types and folders are 404);
//   - realpath() of the file lies inside realpath(ui/assets), so a symbolic link cannot lead outside it.
// SVG is left out on purpose: it can carry script.
$assetRoot = realpath(dirname(__DIR__) . '/assets');
$assetTypes = [
    'css' => 'text/css; charset=utf-8',
    'js' => 'application/javascript; charset=utf-8',
    'png' => 'image/png',
    'jpg' => 'image/jpeg',
    'webp' => 'image/webp',
    'ico' => 'image/x-icon',
    'ttf' => 'font/ttf',
    'woff2' => 'font/woff2',
];
$app->get('/assets/{path:.+}', static function (
    ServerRequestInterface $request,
    ResponseInterface $response,
    array $arguments
) use ($assetRoot, $assetTypes): ResponseInterface {
    $notFound = static function () use ($response): ResponseInterface {
        $response->getBody()->write("Not found.\n");
        return $response->withStatus(404)->withHeader('Content-Type', 'text/plain; charset=utf-8')
            ->withHeader('Cache-Control', 'no-store');
    };
    $path = (string) ($arguments['path'] ?? '');
    $segments = '#^[A-Za-z0-9_-][A-Za-z0-9._-]*(?:/[A-Za-z0-9_-][A-Za-z0-9._-]*)*$#D';
    if ($assetRoot === false || preg_match($segments, $path) !== 1) {
        return $notFound();
    }
    $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    if (!isset($assetTypes[$extension])) {
        return $notFound();
    }
    $resolved = realpath($assetRoot . DIRECTORY_SEPARATOR . $path);
    if ($resolved === false || !str_starts_with($resolved, $assetRoot . DIRECTORY_SEPARATOR) || !is_file($resolved)) {
        return $notFound();
    }
    $contents = file_get_contents($resolved);
    if ($contents === false) {
        return $notFound();
    }
    $response->getBody()->write($contents);

    return $response->withHeader('Content-Type', $assetTypes[$extension])
        ->withHeader('X-Content-Type-Options', 'nosniff')
        ->withHeader('Cache-Control', 'no-cache');
});

$app->run();
