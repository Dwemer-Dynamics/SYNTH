<?php

declare(strict_types=1);

/**
 * Picks the handler of a version one API route; included by `api/index.php`.
 *
 * Expects `$route` (the path after `/api/v1/`) and `$method`. Every row maps a route to the allowed methods
 * and a handler script under `api/v1/<area>/`. The handler validates and adapts; it never reimplements the
 * logic of the legacy entry point it calls. A known route with another method answers 405, an unknown one 404.
 * `edit` and `extensions` route themselves (`v1/editing/index.php`, `v1/extensions.php`).
 */

/** @var array<string, array{0: list<string>, 1: string}> $synthApiRoutes */
$synthApiRoutes = [
    'health' => [['GET', 'HEAD'], 'health.php'],
    'health/live' => [['GET', 'HEAD'], 'health.php'],
    'health/db' => [['GET', 'HEAD'], 'health.php'],
    'health/api-keys-configured' => [['GET', 'HEAD'], 'health.php'],
    'health/npcs-available' => [['GET', 'HEAD'], 'health.php'],
    'health/llm' => [['GET', 'HEAD', 'POST'], 'health.php'],
    'init-status' => [['GET', 'HEAD'], 'init-status.php'],
    'context/preview' => [['GET'], 'context/preview.php'],
    'interact/config' => [['GET', 'HEAD'], 'interact/config.php'],
    'interact/compositions' => [['GET', 'HEAD'], 'interact/compositions.php'],
    'interact/plan' => [['POST'], 'interact/plan.php'],
    'interact/runs' => [['POST'], 'interact/runs.php'],
    'interact/run' => [['POST'], 'interact/runs.php'],
    'interact/receipt' => [['POST'], 'interact/receipt.php'],
    'context/event' => [['POST'], 'context/event.php'],
    'context/exchange' => [['POST'], 'context/exchange.php'],
    'context/history' => [['POST'], 'context/history.php'],
    // The in-game chat panel (P48): delete history lines of the active load, and the player's scene note.
    'context/history-delete' => [['POST'], 'context/history-delete.php'],
    'context/history-recent-delete' => [['POST'], 'context/history-recent-delete.php'],
    'dialogue/request' => [['POST'], 'dialogue/request.php'],
    'dialogue/spoken' => [['POST'], 'dialogue/spoken.php'],
    'dialogue/cancel' => [['POST'], 'dialogue/cancel.php'],
    'dialogue/observe' => [['POST'], 'dialogue/observe.php'],
    'dialogue/suggestions' => [['POST'], 'dialogue/suggestions.php'],
    'dialogue/scene-note' => [['POST'], 'dialogue/scene-note.php'],
    'diary/page' => [['POST'], 'diary/page.php'],
    'diary/audio' => [['POST'], 'diary/audio.php'],
    'narrator-diary/book' => [['POST'], 'diary/narrator.php'],
    'narrator-diary/settings' => [['POST'], 'diary/narrator.php'],
    'narrator-diary/preview' => [['POST'], 'diary/narrator.php'],
    'narrator-diary/request' => [['POST'], 'diary/narrator.php'],
    // Create Character in the in-game menu (managers/CharacterManager/CharacterCreator).
    'character/creator' => [['POST'], 'character/creator.php'],
    'settings/favorites' => [['GET', 'POST'], 'settings/favorites.php'],
    ...(is_file(__DIR__ . '/v1/settings/star.php') ? ['settings/star' => [['POST'], 'settings/star.php']] : []),
    'settings/globals' => [['POST'], 'settings/globals.php'],
    'settings/catalog' => [['POST'], 'settings/catalog.php'],
    'settings/profiles' => [['POST'], 'settings/profiles.php'],
    'settings/known' => [['POST'], 'settings/known.php'],
    'bgl/page' => [['POST'], 'bgl/page.php'],
    'bgl/action' => [['POST'], 'bgl/action.php'],
    'bgl/map' => [['POST'], 'bgl/map.php'],
    'bgl/maps' => [['GET', 'HEAD'], 'bgl/maps.php'],
    'bgl/map-tiles' => [['POST'], 'bgl/map-tiles.php'],
    'bgl/nav-graph' => [['POST'], 'bgl/nav-graph.php'],
    'dialogue/profile' => [['POST'], 'dialogue/profile.php'],
    'user/input' => [['POST'], 'user/input.php'],
    'save/created' => [['POST'], 'save/created.php'],
    'save/loaded' => [['POST'], 'save/loaded.php'],
    // Spectator policy sync and acknowledgement (dialogue.spectator.v1, managers/ContextManager/Spectator).
    'spectator/sync' => [['POST'], 'spectator/sync.php'],
    'speech/transcribe' => [['POST'], 'speech/transcribe.php'],
    'vision/describe' => [['POST'], 'vision/describe.php'],
    'plugins/manifest' => [['POST'], 'plugins/manifest.php'],
    'npc/add' => [['POST'], 'npc/add.php'],
    'npc/view' => [['POST'], 'npc/view.php'],
    // Voice Silent Game Lines: one game line without a voice file, spoken by its NPC (client/silent_line_voice.hpp).
    'npc/silent-line' => [['POST'], 'npc/silent-line.php'],
    'readables/read' => [['POST'], 'readables/read.php'],
    // Automatic item descriptions: the game reports an item and its text (managers/LibraryManager/AutoItemDescriptions).
    'items/describe' => [['POST'], 'items/describe.php'],
    // Voice My Dialogue Choices: the flat game's probe and chosen player line (client/player_menu_voice.hpp).
    'player/menu-voice' => [['POST'], 'player/menu-voice.php'],
    'locations/save' => [['POST'], 'locations/save.php'],
    // The Locations page's catalog reads (P41); one handler answers the list and one location.
    'locations/catalog' => [['GET', 'HEAD'], 'locations/catalog.php'],
    'narrator/checkpoint' => [['POST'], 'narrator/checkpoint.php'],
    'quests/active' => [['GET'], 'quests/active.php'],
    'narrator/transcribe' => [['POST'], 'narrator/transcribe.php'],
    // The Narrator page's settings (R13b): read, and save under the edit API write gate.
    'narrator/settings' => [['GET', 'HEAD', 'PATCH'], 'narrator/settings.php'],
    // The Narrator page's private narrator library (R13c): the list and a save; one narrator's retirement below.
    'narrator/private/conversation' => [['POST'], 'narrator/private.php'],
    'narrator/private/dynamic-profile' => [['POST'], 'narrator/private.php'],
    'narrator/private/import' => [['POST'], 'narrator/private.php'],
    'narrator/private' => [['GET', 'HEAD', 'POST'], 'narrator/private.php'],
    // The chat Scene drawer's narrator editor (V210): the library read and save from the flat menu.
    'narrator/native' => [['POST'], 'narrator/native.php'],
    'tts/studio' => [['POST'], 'tts/studio.php'],
    'tts/voice-preview' => [['POST'], 'tts/voice-preview.php'],
    'tts/voice-sample' => [['POST'], 'tts/voice-sample.php'],
    'music/connector-test' => [['POST'], 'music/connector-test.php'],
    'music/songs' => [['GET', 'POST'], 'music/songs.php'],
    'tts/voice-samples' => [['POST'], 'tts/voice-samples.php'],
    'tts/voice-types' => [['POST'], 'tts/voice-types.php'],
    // TTS Studio's Play sample (P43): one stored sample as audio/wav.
    'tts/voice-sample-audio' => [['POST'], 'tts/voice-sample-audio.php'],
    'tts/fillers' => [['GET', 'POST'], 'tts/fillers.php'],
    // TTS Studio's pronunciation rules (P43): the list and a new rule; one rule's change or removal below.
    'tts/pronunciations' => [['GET', 'HEAD', 'POST'], 'tts/pronunciations.php'],
    // TTS Studio's sample upload (P43b): .wav files or a .zip of them into data/voices.
    'tts/voice-samples/upload' => [['POST'], 'tts/cloning.php'],
    // The Control Panel's read-only views (P33a); one handler answers them all.
    'control/request-log-purposes' => [['GET', 'HEAD'], 'control/reads.php'],
    'control/cost-breakdown' => [['GET', 'HEAD'], 'control/reads.php'],
    'control/response-queue' => [['GET', 'HEAD'], 'control/reads.php'],
    'control/worldknowledge-play' => [['GET', 'HEAD'], 'control/reads.php'],
    'control/worldknowledge-audit' => [['GET', 'HEAD'], 'control/reads.php'],
    // Request Logs' clean-up of the request audit (R13d).
    'control/request-audit/clear' => [['POST'], 'control/request-audit.php'],
    'control/playthrough-impact' => [['GET'], 'control/playthrough-impact.php'],
    'control/timeline' => [['POST'], 'control/timeline.php'],
    // The Playthrough Manager's delete of an inactive playthrough, after a verified safety backup .
    'control/playthrough-delete' => [['POST'], 'control/playthrough-delete.php'],
    'control/cache' => [['GET', 'HEAD'], 'control/reads.php'],
    // Server Logs and its Diagnose assistant (P34); only the assistant's POST calls a model.
    'control/server-logs' => [['GET', 'HEAD'], 'control/server-logs.php'],
    'control/server-logs/assist' => [['GET', 'HEAD', 'POST'], 'control/server-logs.php'],
    // Home and the Player page (P40): their reads, and the player background save.
    'home/locations' => [['GET', 'HEAD'], 'home/locations.php'],
    'home/mods' => [['GET', 'HEAD'], 'home/locations.php'],
    'home/event-types' => [['GET', 'HEAD'], 'home/event-types.php'],
    'home/dialogue-words' => [['GET', 'HEAD'], 'home/dialogue-words.php'],
    'home/stats' => [['GET', 'HEAD'], 'home/summary.php'],
    'home/summary' => [['GET', 'HEAD'], 'home/summary.php'],
    'player/summary' => [['GET', 'HEAD'], 'home/summary.php'],
    'player/portrait' => [['GET', 'HEAD', 'PATCH', 'POST'], 'player/portrait.php'],
    'player/portrait/thumbnails' => [['GET', 'HEAD'], 'player/portrait.php'],
    'player/portrait/status' => [['GET', 'HEAD'], 'player/portrait.php'],
    'player/diary' => [['POST'], 'player/diary.php'],
    'player/background' => [['PATCH'], 'player/background.php'],
    // The Player page's AI Generate of the speech style (R13c): one LLM call, only when pressed.
    'player/speech-style' => [['POST'], 'player/speech-style.php'],
    'connectors/catalog' => [['GET', 'HEAD'], 'editing/connector-catalog.php'],
    'names/catalog' => [['GET', 'HEAD'], 'editing/name-catalog.php'],
    // The Prompts Manager (P35): the prompt texts, and one prompt's custom wording (below).
    'prompt-catalog' => [['GET', 'HEAD'], 'prompts/catalog.php'],
    'prompts' => [['GET', 'HEAD'], 'prompts/texts.php'],
    // The Roleplay pages' reads (P37): Event Log types, the Adventure journal, diary books and the PipVision gallery.
    'roleplay/event-types' => [['GET', 'HEAD'], 'roleplay/reads.php'],
    'roleplay/adventure' => [['GET', 'HEAD'], 'roleplay/reads.php'],
    'roleplay/diaries' => [['GET', 'HEAD'], 'roleplay/reads.php'],
    'roleplay/pipvision' => [['GET', 'HEAD'], 'roleplay/reads.php'],
    'roleplay/looks' => [['GET', 'HEAD'], 'roleplay/reads.php'],
    'roleplay/perception' => [['GET', 'HEAD'], 'roleplay/reads.php'],
    // The Diary Archive (R13d): the written diaries with their author, playthrough and text filters.
    'roleplay/diary-archive' => [['GET', 'HEAD'], 'roleplay/reads.php'],
    // The diary calendar (R13e): the Fallout days with diary entries, and one day's entries.
    'roleplay/diary-calendar' => [['GET', 'HEAD'], 'roleplay/reads.php'],
    // The Songs page (CHIM's bard songs): the saved repertoire, and one song's audio (managers/DialogueManager/SongLibrary).
    'roleplay/songs' => [['GET', 'HEAD'], 'roleplay/songs.php'],
    // The Roleplay pages' CSV downloads (R13c): AI Responses and the Adventure journal.
    'roleplay/responses.csv' => [['GET'], 'roleplay/exports.php'],
    'roleplay/adventure.csv' => [['GET'], 'roleplay/exports.php'],
    'roleplay/diaries.csv' => [['GET'], 'roleplay/exports.php'],
];

if (preg_match('#^bgl/map-tile/.+$#D', $route) === 1) {
    $synthApiRoutes[$route] = [['GET', 'HEAD'], 'bgl/map-tile.php'];
}

if (preg_match('#^locations/catalog/[^/]+$#D', $route) === 1) {
    $synthApiRoutes[$route] = [['GET', 'HEAD'], 'locations/catalog.php'];
}

// The Locations page's Custom places tab (managers/LocationManager/LocationPlaces): places the player named; own gates.
if (preg_match('#^edit/locations/places/[^/]+(?:/[^/]+)?$#D', $route) === 1) {
    require __DIR__ . '/v1/editing/location-places.php';
    return;
}
// The Locations page's game location overrides (A86-3): shown name, description and Hidden of one catalog location; own gates.
if (preg_match('#^edit/locations/overrides/[^/]+$#D', $route) === 1) {
    require __DIR__ . '/v1/editing/location-overrides.php';
    return;
}

if (preg_match('#^tts/pronunciations/[^/]+$#D', $route) === 1) {
    $synthApiRoutes[$route] = [['PATCH', 'DELETE'], 'tts/pronunciations.php'];
}

// TTS Studio's provider voice cloning (P43b): a provider's state (GET) and its actions (POST); the handler checks the rest.
if (preg_match('#^tts/cloning/[a-z]+(?:/[a-z]+)?$#D', $route) === 1) {
    $synthApiRoutes[$route] = [str_contains(substr($route, strlen('tts/cloning/')), '/') ? ['POST'] : ['GET', 'HEAD'], 'tts/cloning.php'];
}

// The library pages' file tools (R13c): downloads and Recently Deleted (GET); import, restore, delete all and catalog sync (POST); the handler checks the rest.
if (preg_match('#^library/[a-z]+/[a-z.-]+$#D', $route) === 1
    || in_array($route, ['library/npcbio/import/review', 'library/items/import/review'], true)) {
    $synthApiRoutes[$route] = [preg_match('#\.(?:csv|json)$|/removed$#D', $route) === 1 ? ['GET'] : ['POST'], 'library/files.php'];
}

// The SYNTH NPCs page's admin routes (R13c): gallery pictures, bulk actions and an NPC's picture; R13d added the template
// read, and the model calls (AI Generate Profile, the evolution report, Hypnosis) in npc/ai.php. The handlers check the rest.
if ($route === 'npcs/pictures' || preg_match('#^npcs/[1-9][0-9]*/template$#D', $route) === 1) {
    $synthApiRoutes[$route] = [['GET', 'HEAD'], 'npc/admin.php'];
} elseif (preg_match('#^npcs/(?:bulk/[a-z-]+(?:/preview)?|[0-9]+/picture)$#D', $route) === 1) {
    $synthApiRoutes[$route] = [['POST'], 'npc/admin.php'];
} elseif (preg_match('#^npcs/[0-9]+/(?:ai-profile(?:/preview)?|evolution-report|hypnosis)$#D', $route) === 1) {
    $synthApiRoutes[$route] = [['POST'], 'npc/ai.php'];
}

// The Quickstart page (R13d): its state and Save and Continue, the MiniMe check, the local model test and apply, and the
// prompt size plan and apply (A80-4).
if ($route === 'setup/quickstart') {
    $synthApiRoutes[$route] = [['GET', 'HEAD', 'POST'], 'setup/quickstart.php'];
} elseif ($route === 'setup/minime-probe' || preg_match('#^setup/(?:local-llm|prompt-size)/[a-z]+$#D', $route) === 1) {
    $synthApiRoutes[$route] = [['POST'], 'setup/quickstart.php'];
}

// The Image Gallery page (R13d): the list, upload, delete, copy-capture, appearance, Reimagine tools and Animate.
if ($route === 'gallery/files') {
    $synthApiRoutes[$route] = [['GET', 'HEAD'], 'gallery/files.php'];
} elseif (preg_match('#^gallery/(?:upload|delete|copy-capture|appearance|animate|reimagine/[a-z]+)$#D', $route) === 1) {
    $synthApiRoutes[$route] = [['POST'], 'gallery/files.php'];
}

// The SYNTH Diaries page's entry edits, deletes and Delete all (R13d); the handler checks the rest.
if ($route === 'roleplay/diaries/delete-all') {
    $synthApiRoutes[$route] = [['POST'], 'roleplay/diary-edits.php'];
} elseif (preg_match('#^roleplay/diaries/[0-9]+$#D', $route) === 1) {
    $synthApiRoutes[$route] = [['PATCH', 'DELETE'], 'roleplay/diary-edits.php'];
}

if (preg_match('#^narrator/private/[^/]+/(retire|offer)$#D', $route) === 1) {
    $synthApiRoutes[$route] = [['POST'], 'narrator/private.php'];
}

if (preg_match('#^prompts/[^/]+$#D', $route) === 1) {
    $synthApiRoutes[$route] = [['PATCH'], 'prompts/texts.php'];
}

// Queued reply lines read again after a broken stream, and the game's acknowledgements (managers/MessageHandler/ResponseOutbox).
if ($route === 'messages') {
    $synthApiRoutes[$route] = [['GET'], 'messages/replay.php'];
} elseif ($route === 'messages/ack') {
    $synthApiRoutes[$route] = [['POST'], 'messages/ack.php'];
} elseif (preg_match('#^messages/([^/]+)$#', $route, $synthApiMessage) === 1) {
    $messageIdText = $synthApiMessage[1];
    $synthApiRoutes[$route] = [['GET', 'HEAD'], 'messages.php'];
}

// Memory administration (forget, restore, edit, undo, sync, digest rebuild) answers its own methods and gates.
if ($route === 'edit/memory-edits') {
    require __DIR__ . '/v1/editing/memory-edits.php';
    return;
}

// Event Log deletes and Undo from the Roleplay page (managers/ContextManager/EventLogEdits) answer their own methods and gates.
if ($route === 'edit/event-edits') {
    require __DIR__ . '/v1/editing/event-edits.php';
    return;
}

// AI Responses on the Roleplay page (managers/DialogueManager/ReplyReview): replies, ratings and Explain answer their own
// methods and gates.
if (preg_match('#^(?:roleplay/responses(?:/[^/]+(?:/explain)?)?|edit/reply-ratings/[^/]+)$#D', $route) === 1) {
    require __DIR__ . '/v1/roleplay/responses.php';
    return;
}

// PipVision gallery changes and capture actions from the Roleplay page (managers/VisualContext/PipVisionGallery) answer
// their own methods and gates.
if (preg_match('#^edit/pipvision/[^/]+(?:/(?:portrait|appearance|place-look))?$#D', $route) === 1) {
    require __DIR__ . '/v1/editing/pipvision.php';
    return;
}

// PipVision looks from the Roleplay page's Looks view (managers/VisualContext/VisionLooks) answer their own methods and gates.
if (preg_match('#^edit/looks/[^/]+(?:/forget)?$#D', $route) === 1) {
    require __DIR__ . '/v1/editing/vision-looks.php';
    return;
}

// Standing consent for automatic NPC diaries (status, grant, revoke) answers its own methods and gates.
if ($route === 'diary/wait-consent' || str_starts_with($route, 'diary/wait-consent/')) {
    require __DIR__ . '/v1/diary/wait-consent.php';
    return;
}

// An NPC's private thought on one Event Log line (managers/PrivateThoughts): loopback-only GET, answers its own gates.
if (preg_match('#^edit/context-event/[^/]+/private-thought$#D', $route) === 1) {
    require __DIR__ . '/v1/editing/private-thought.php';
    return;
}

// Lightweight read-only NPC portrait status for native AutoPortraits (context-sequence-free, never HTTP 409).
if ($route === 'edit/npc/portrait/status') {
    require __DIR__ . '/v1/editing/npc-portrait-status.php';
    return;
}

if (preg_match('#^edit/npc/[^/]+/worldknowledge-map$#D', $route) === 1) {
    require __DIR__ . '/v1/editing/npc-worldknowledge-map.php';
    return;
}

// What one NPC inherits, for the NPC editor (private thoughts, dynamic profile, its sentiments playthrough); read only.
if (preg_match('#^edit/npc/[^/]+/settings$#D', $route) === 1) {
    require __DIR__ . '/v1/editing/npc-settings.php';
    return;
}

// The NPC editor's Schedule tab (managers/NpcTaskManager/ScheduleEditor): sleep, work and meeting entries; own gates.
if (preg_match('#^edit/npc-schedules/[^/]+/[^/]+(?:/[^/]+)?$#D', $route) === 1) {
    require __DIR__ . '/v1/editing/npc-schedules.php';
    return;
}

// The NPC editor's Tasks tab (managers/NpcTaskManager, "Authored tasks"): list, assign, edit, cancel, mark done; own gates.
if (preg_match('#^edit/npc-tasks/[^/]+/[^/]+(?:/[^/]+(?:/done)?)?$#D', $route) === 1) {
    require __DIR__ . '/v1/editing/npc-tasks.php';
    return;
}

// Sentiments (NPC -> player and seeded NPC -> NPC): effective feelings, recalculation jobs and detailed HTML report; own gates.
if (preg_match('#^edit/playthrough/[^/]+/(?:sentiments/[^/]+/player|relationships/[^/]+/player-sentiments)(?:-recalculation|-report)?$#D', $route) === 1) {
    require __DIR__ . '/v1/editing/sentiments.php';
    return;
}

// The World Knowledge library page's article writes (save, recoverable remove, recover); they answer their own gates.
if ($route === 'edit/worldknowledge-library' || str_starts_with($route, 'edit/worldknowledge-library/')) {
    require __DIR__ . '/v1/editing/worldknowledge-library.php';
    return;
}

// Hand-written rumors and Extend on the World Knowledge playthrough page (GameplayLearning); they answer their own gates.
if (str_starts_with($route, 'edit/worldknowledge/rumor')) {
    require __DIR__ . '/v1/editing/worldknowledge-rumor.php';
    return;
}

// The AI Quest Manager page (managers/QuestManager/AuthoredQuests): authored quests of a playthrough; own gates.
if ($route === 'edit/quests' || str_starts_with($route, 'edit/quests/')) {
    require __DIR__ . '/v1/editing/quest-authoring.php';
    return;
}

if ($route === 'edit/automations') {
    require __DIR__ . '/v1/editing/automations.php';
    return;
}

// The scripts and triggers of the Automations page (managers/AutomationManager); own gates.
if ($route === 'edit/automation-scripts' || str_starts_with($route, 'edit/automation-scripts/')) {
    require __DIR__ . '/v1/editing/automation_scripts.php';
    return;
}

// The Background Life page (managers/BglManager): the roster of a playthrough and the player's own enrolment; own gates.
if ($route === 'edit/bgl' || str_starts_with($route, 'edit/bgl/')) {
    require __DIR__ . '/v1/editing/bgl-roster.php';
    return;
}

// The Database page (managers/DatabaseBackups): backups, restore, maintenance and reset answer their own methods and gates.
if ($route === 'edit/database' || str_starts_with($route, 'edit/database/')) {
    require __DIR__ . '/v1/editing/database.php';
    return;
}

// The Action Catalog's read-only views (managers/ActionsManager/ActionCatalog), GET or HEAD only.
if ($route === 'edit/action-catalog' || preg_match('#^edit/action-catalog/[^/]+$#D', $route) === 1) {
    require __DIR__ . '/v1/editing/action-catalog.php';
    return;
}

// The stock Interact recipes (managers/InteractManager/InteractCompositionEditor); own gates.
if ($route === 'edit/interact-compositions' || str_starts_with($route, 'edit/interact-compositions/')) {
    require __DIR__ . '/v1/editing/interact-compositions.php';
    return;
}

// The Animations page's Enabled switches and imported packs (managers/DialogueManager/GestureCatalog, GesturePack); own gates.
if ($route === 'edit/gesture-variants/enabled' || $route === 'edit/gesture-variants/packs') {
    require __DIR__ . '/v1/editing/gesture-variants.php';
    return;
}

// Request Logs' Compare: one recorded request sent again to another connector, and the side-by-side read; own gates.
if (preg_match('#^edit/llm-request-log/[^/]+/(?:replay|comparison)$#D', $route) === 1) {
    require __DIR__ . '/v1/editing/llm-request-replay.php';
    return;
}

if ($route === 'edit' || str_starts_with($route, 'edit/')) {
    require __DIR__ . '/v1/editing/index.php';
    return;
}

// Routes an enabled extension registered (/api/v1/ext/<id>/...); routed by v1/ext.php from the registry.
if (str_starts_with($route, 'ext/')) {
    require __DIR__ . '/v1/ext.php';
    return;
}

if ($route === 'extensions' || str_starts_with($route, 'extensions/')) {
    require __DIR__ . '/v1/extensions.php';
    return;
}

// The dashboard's voice routes are scripts of their own that answer their own methods and guard (they are
// management routes, not game endpoints); they run behind the body limits set in `index.php`.
if ($route === 'voice/preview.php' || $route === 'voice/samples.php') {
    require __DIR__ . '/v1/' . $route;
    return;
}

if ($route === 'health/llm' && $method === 'POST') {
    require __DIR__ . '/v1/reply-models.php';
    return;
}

if (!isset($synthApiRoutes[$route])) {
    synthApiRefuse(404, 'Route not found');
    return;
}

[$synthApiMethods, $synthApiHandler] = $synthApiRoutes[$route];
if (!in_array($method, $synthApiMethods, true)) {
    header('Allow: ' . implode(', ', $synthApiMethods));
    synthApiRefuse(405, 'Method not allowed');
    return;
}

require __DIR__ . '/v1/' . $synthApiHandler;
return;
