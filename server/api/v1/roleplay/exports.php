<?php

/**
 * The Roleplay pages' CSV downloads (R13c; formerly the ?export= modes of ui/ai-response.php and ui/adventurelog.php);
 * included by routes.php. Both are GET only and write nothing.
 *
 * - GET roleplay/responses.csv          every recorded reply with its prompt and rating (ReplyReview::exportCsv).
 * - GET roleplay/adventure.csv[?day=N]  the Adventure journal, one game day or all of them (AdventureJournal::exportCsv).
 * - GET roleplay/diaries.csv[?npc=Name] the diary entries, one NPC's book or all of them (DiaryBook::exportCsv, R13d;
 *                                       formerly ui/diarylog.php?export=).
 *
 * Gates: the dashboard's management guard (allowed host, same-origin), as the pages' own reads. The files hold private
 * playthrough text, so they are never cached. Unknown query names answer 400; a database failure before the first byte
 * answers 503 and logs only the exception class.
 */
declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';

use Synth\Managers\ContextManager\AdventureJournal;
use Synth\Managers\DialogueManager\ReplyReview;
use Synth\Managers\MemoryManager\DiaryBook;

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
    $adventure = $route === 'roleplay/adventure.csv';
    $diaries = $route === 'roleplay/diaries.csv';
    foreach ($_GET as $name => $value) {
        if (!(($adventure && $name === 'day') || ($diaries && $name === 'npc')) || !is_string($value)) {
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

    $npc = isset($_GET['npc']) ? trim($_GET['npc']) : null;
    if ($npc !== null && ($npc === '' || mb_strlen($npc) > 128 || !mb_check_encoding($npc, 'UTF-8'))) {
        synthApiRefuse(400, 'npc must be a name of at most 128 characters.', 'invalid');
        return;
    }

    try {
        synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), ['run_db_updates' => false]);
        \Synth\Core\DbManager\Database::boot(\Synth\Bootstrap::db());
        $journal = $adventure ? new AdventureJournal() : null;
        // Read before the headers go out, so a database failure can still answer 503.
        $journal?->days();
    } catch (\Throwable $error) {
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'roleplay', 'export ' . $route . ' failed: ' . get_class($error));
        synthApiRefuse(503, 'The export could not be read.', 'unavailable');
        return;
    }
    $name = $adventure ? 'synth_adventure_' . ($day === null ? 'full' : 'day_' . $day) . '.csv'
        : ($diaries ? 'synth_diaries' . ($npc === null ? '' : '_' . trim((string) preg_replace('/[^A-Za-z0-9_-]+/', '_', $npc), '_')) . '.csv' : 'synth_ai_responses.csv');
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $name . '"');
    $out = fopen('php://output', 'wb');
    if ($out === false) {
        return;
    }
    // A byte order mark, so spreadsheet programs read the file as UTF-8.
    fwrite($out, "\xEF\xBB\xBF");
    try {
        match (true) {
            $adventure => $journal->exportCsv($out, $day),
            $diaries => (new DiaryBook())->exportCsv($out, $npc),
            default => (new ReplyReview())->exportCsv($out),
        };
    } catch (\Throwable $error) {
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'roleplay', 'export ' . $route . ' stopped: ' . get_class($error));
    }
    fclose($out);
})((string) $route);
