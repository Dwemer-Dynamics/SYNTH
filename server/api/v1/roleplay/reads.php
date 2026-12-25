<?php

/**
 * The Roleplay pages' read-only routes; included by routes.php. Every route is GET or HEAD only and writes nothing.
 *
 * - GET roleplay/event-types           every Event Log type with its count (the Events page's type filter).
 * - GET roleplay/adventure             the Adventure journal's days: {"days": [{day, date, events}]}, oldest first.
 * - GET roleplay/adventure?day=N       one day's chapter: {day, date, events: [{rowid, type, text, people, location,
 *                                      time}], truncated}.
 * - GET roleplay/diaries               everyone with diary entries: {"authors": [{name, entries}]}.
 * - GET roleplay/diaries?npc=Name      one NPC's diary book, oldest first: {npc, entries: [{rowid, topic, text, location,
 *                                      date, localts}], truncated}.
 * - GET roleplay/pipvision             the PipVision gallery, locked first: {"items": [...], "usage":
 *                                      {used_bytes, limit_bytes (0 = none), keep}} (managers/VisualContext).
 * - GET roleplay/looks                 the kept PipVision looks of places and NPCs, places first: {"items": [...]}.
 * - GET roleplay/perception            What NPCs See: each NPC's newest stored scan in the save being played (or last scanned),
 *                                      {enabled, items: [{name, scanned_at, lines, partial}]}. Asks the game for nothing.
 * - GET roleplay/diary-archive?author=&role=&save=&search=&page=   the Diary Archive (R13d; formerly ui/diaries.php): 20
 *                                      written diaries per page, newest first, with the author and playthrough lists.
 * - GET roleplay/diary-calendar        the diary calendar (R13e): the Fallout days with entries, {"days": [{date, entries}]}.
 * - GET roleplay/diary-calendar?date=YYYY-MM-DD   one Fallout day's entries: {date, entries: [{rowid, people, topic, text,
 *                                      location, date}], truncated}.
 *
 * The Event Log lines themselves come from the read-only edit API (/edit/context-event). Gates: the dashboard's
 * management guard (allowed host, same-origin), as the edit API's reads. The answers hold private playthrough text, so
 * they are never cached. Unknown query names answer 400. A database failure answers 503 and logs only the exception class.
 */
declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';

use Synth\Core\Entities\System\ContextEvent;
use Synth\Managers\ContextManager\AdventureJournal;
use Synth\Managers\ContextManager\NpcPerception;
use Synth\Managers\MemoryManager\DiaryBook;
use Synth\Managers\VisualContext\GalleryStorage;
use Synth\Managers\VisualContext\PipVisionGallery;
use Synth\Managers\VisualContext\VisionLooks;

if (!isset($route, $method)) {
    http_response_code(404);
    return;
}

(static function (string $route): void {
    if (!headers_sent()) {
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
    }
    if (PHP_SAPI !== 'cli' && synthManagementRequestRefusal($_SERVER, 'browser') !== null) {
        synthApiRefuse(403, 'Request not allowed', 'forbidden');
        return;
    }
    $allowed = [
        'roleplay/event-types' => [],
        'roleplay/adventure' => ['day'],
        'roleplay/diaries' => ['npc'],
        'roleplay/pipvision' => [],
        'roleplay/looks' => [],
        'roleplay/perception' => [],
        'roleplay/diary-archive' => ['author', 'role', 'save', 'search', 'page'],
        'roleplay/diary-calendar' => ['date'],
    ][$route];
    foreach ($_GET as $name => $value) {
        if (!in_array($name, $allowed, true) || !is_string($value)) {
            synthApiRefuse(400, 'Unknown or repeated query option: ' . (is_string($name) ? $name : '?'), 'unknown_parameter');
            return;
        }
    }
    $day = null;
    if (isset($_GET['day'])) {
        $day = filter_var($_GET['day'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 100000000]]);
        if ($day === false) {
            synthApiRefuse(400, 'day must be a game day number.', 'invalid');
            return;
        }
    }

    $date = isset($_GET['date']) ? $_GET['date'] : null;
    if ($date !== null && (preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/D', $date, $part) !== 1 || !checkdate((int) $part[2], (int) $part[3], (int) $part[1]))) {
        synthApiRefuse(400, 'date must be a Fallout date as YYYY-MM-DD.', 'invalid');
        return;
    }

    $npc = isset($_GET['npc']) ? trim($_GET['npc']) : null;
    if ($npc !== null && ($npc === '' || mb_strlen($npc) > 128 || !mb_check_encoding($npc, 'UTF-8'))) {
        synthApiRefuse(400, 'npc must be a name of at most 128 characters.', 'invalid');
        return;
    }

    try {
        synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), ['run_db_updates' => false]);
        \Synth\Core\DbManager\Database::boot(\Synth\Bootstrap::db());
        $answer = match ($route) {
            'roleplay/event-types' => ['types' => ContextEvent::typeCounts()],
            'roleplay/adventure' => $day === null ? ['days' => (new AdventureJournal())->days()] : (new AdventureJournal())->chapter($day),
            'roleplay/diaries' => $npc === null ? ['authors' => (new DiaryBook())->authors()] : (new DiaryBook())->book($npc),
            'roleplay/pipvision' => ['items' => (new PipVisionGallery(dirname(__DIR__, 3)))->items(),
                'usage' => (new GalleryStorage(dirname(__DIR__, 3)))->usage()],
            'roleplay/looks' => [
                'items' => (new VisionLooks())->items(),
                'vision' => [
                    'places_enabled' => VisionLooks::backgroundPlacesEnabled(),
                    'npcs_enabled' => VisionLooks::backgroundNpcsEnabled(),
                ],
            ],
            'roleplay/perception' => NpcPerception::stored(),
            'roleplay/diary-calendar' => $date === null ? (new DiaryBook())->calendar() : (new DiaryBook())->calendarDay($date),
            // A thin call-through to the archive's legacy reads (frozen path), which validate the filters.
            'roleplay/diary-archive' => (static function (): array {
                require_once dirname(__DIR__, 3) . '/managers/MemoryManager/Native/synth_diary_browser.php';
                return synth_diary_browser_load(\Synth\Bootstrap::db(), $_GET);
            })(),
        };
    } catch (\InvalidArgumentException $invalid) {
        synthApiRefuse(400, 'Choose valid diary filters and try again.', 'invalid');
        return;
    } catch (\Throwable $error) {
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'roleplay', $route . ' read failed: ' . get_class($error));
        synthApiRefuse(503, 'The data could not be read right now.', 'unavailable');
        return;
    }
    synthApiSend(200, ['ok' => true] + $answer);
})((string) $route);
