<?php

/**
 * The Control Panel's read-only routes; included by routes.php. Every route is GET or HEAD only and writes nothing.
 *
 * - GET control/request-log-purposes               the purposes core_llm_request_log has recorded, with counts (the
 *                                                  Request Logs filter; the rows themselves come from /edit/llm-request-log).
 * - GET control/cost-breakdown?period=day|week&date=YYYY-MM-DD
 *                                                  recorded LLM cost of one UTC day or ISO week, by purpose.
 * - GET control/response-queue?limit=N             core_response_log totals and its newest lines (10..500, default 100).
 * - GET control/relationship-logs?kind=&limit=&offset=
 *                                                  relationship revisions, newest first (kind dialogue|npc).
 * - GET control/worldknowledge-play?view=world|people|facts|rumors&limit=&offset=&q=&state=&severity=&origin=
 * - GET control/worldknowledge-audit?status=&matched=1&limit=&offset=
 *                                                  World Knowledge retrieval decisions, newest first.
 * - GET control/cache                              the newest cached speech files and the gallery's item count.
 *
 * Gates: the dashboard's management guard (allowed host, same-origin), as the edit API's reads. The answers hold
 * private playthrough text, so they are never cached. Unknown query names answer 400. A database failure answers 503
 * and logs only the exception class.
 */
declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';

use Synth\Core\Entities\System\LlmRequestLog;
use Synth\Core\Entities\System\RelationshipRevision;
use Synth\Core\Entities\System\ResponseLog;
use Synth\Core\Entities\System\WorldknowledgeAudit;
use Synth\Managers\WorldKnowledgeManager\GameplayKnowledge;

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
        'control/request-log-purposes' => [],
        'control/cost-breakdown' => ['period', 'date'],
        'control/response-queue' => ['limit'],
        'control/relationship-logs' => ['kind', 'limit', 'offset'],
        'control/worldknowledge-play' => ['view', 'limit', 'offset', 'q', 'state', 'severity', 'origin'],
        'control/worldknowledge-audit' => ['status', 'matched', 'limit', 'offset'],
        'control/cache' => [],
    ][$route];
    foreach ($_GET as $name => $value) {
        if (!in_array($name, $allowed, true) || !is_string($value)) {
            synthApiRefuse(400, 'Unknown or repeated query option: ' . (is_string($name) ? $name : '?'), 'unknown_parameter');
            return;
        }
    }
    // A whole number in [min, max] or the default when absent; null when given but invalid.
    $integer = static function (string $name, int $default, int $min, int $max): ?int {
        $text = $_GET[$name] ?? null;
        if ($text === null) {
            return $default;
        }
        $value = filter_var($text, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]);

        return $value === false ? null : $value;
    };

    if ($route === 'control/cache') {
        // Files only: names, sizes and times of the newest 300 cached speech files. Nothing is opened or decoded.
        $root = dirname(__DIR__, 3);
        $scan = static function (string $folder, array $extensions, int $limit): array {
            $files = [];
            $count = 0;
            if (!is_dir($folder)) {
                return ['count' => 0, 'files' => []];
            }
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                if (!$file->isFile() || !in_array(strtolower($file->getExtension()), $extensions, true)) {
                    continue;
                }
                $count++;
                $files[] = ['path' => str_replace('\\', '/', substr($file->getPathname(), strlen($folder) + 1)),
                    'size' => $file->getSize(), 'modified' => $file->getMTime()];
            }
            usort($files, static fn (array $a, array $b): int => $b['modified'] <=> $a['modified']);

            return ['count' => $count, 'files' => array_slice($files, 0, $limit)];
        };
        try {
            $audio = $scan($root . '/soundcache', ['wav', 'mp3', 'ogg'], 300);
            $gallery = $scan($root . '/data/pictures/gallery', ['jpg', 'jpeg', 'png', 'webp', 'mp4'], 0);
        } catch (\Throwable $error) {
            \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'control', 'cache scan failed: ' . get_class($error));
            synthApiRefuse(503, 'The cache folders could not be read.', 'unavailable');
            return;
        }
        synthApiSend(200, ['ok' => true, 'audio_count' => $audio['count'], 'audio' => $audio['files'], 'gallery_count' => $gallery['count']]);
        return;
    }

    if ($route === 'control/cost-breakdown') {
        $utc = new DateTimeZone('UTC');
        $period = $_GET['period'] ?? 'day';
        $date = $_GET['date'] ?? (new DateTimeImmutable('today', $utc))->format('Y-m-d');
        $start = preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $date) === 1 && !str_starts_with($date, '0000')
            ? DateTimeImmutable::createFromFormat('!Y-m-d', $date, $utc) : false;
        if (!in_array($period, ['day', 'week'], true) || $start === false || $start->format('Y-m-d') !== $date) {
            synthApiRefuse(400, 'Choose period day or week and a date as YYYY-MM-DD.', 'invalid_period_or_date');
            return;
        }
        if ($period === 'week') {
            $start = $start->modify('monday this week');
        }
        $end = $start->modify($period === 'week' ? '+7 days' : '+1 day');
    }
    $limit = $integer('limit', $route === 'control/response-queue' ? 100 : 50, $route === 'control/response-queue' ? 10 : 1,
        $route === 'control/response-queue' ? 500 : 200);
    $offset = $integer('offset', 0, 0, 1000000);
    $kind = $_GET['kind'] ?? '';
    $status = $_GET['status'] ?? '';
    $matched = $_GET['matched'] ?? '0';
    $view = $_GET['view'] ?? 'world';
    $filters = ['q' => trim($_GET['q'] ?? ''), 'state' => $_GET['state'] ?? '',
        'severity' => $_GET['severity'] ?? '', 'origin' => $_GET['origin'] ?? ''];
    if ($route === 'control/worldknowledge-play' && (!in_array($view, GameplayKnowledge::VIEWS, true)
        || !preg_match('/\A[^\x00]{0,120}\z/us', $filters['q'])
        || !in_array($filters['state'], ['', 'live', 'expired', 'suppressed'], true)
        || !in_array($filters['severity'], ['', 'minor', 'notable', 'major', 'legendary'], true)
        || !in_array($filters['origin'], ['', 'manual', 'gameplay'], true))) {
        synthApiRefuse(400, 'Unknown knowledge view or filter.', 'invalid');
        return;
    }
    if ($limit === null || $offset === null || !in_array($kind, ['', 'dialogue', 'npc'], true)
        || preg_match('/\A[a-z_]{0,40}\z/', $status) !== 1 || !in_array($matched, ['0', '1'], true)) {
        synthApiRefuse(400, 'A query option is out of range.', 'invalid');
        return;
    }

    try {
        synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), ['run_db_updates' => false]);
        \Synth\Core\DbManager\Database::boot(\Synth\Bootstrap::db());
        $answer = match ($route) {
            'control/request-log-purposes' => ['purposes' => LlmRequestLog::purposes()],
            'control/cost-breakdown' => ['period' => $period, 'start' => $start->format('Y-m-d'),
                'end_exclusive' => $end->format('Y-m-d'), 'timezone' => 'UTC'] + LlmRequestLog::costBreakdown($start, $end),
            'control/response-queue' => ResponseLog::queueView($limit),
            'control/relationship-logs' => RelationshipRevision::changeLog($kind, $limit, $offset),
            'control/worldknowledge-play' => GameplayKnowledge::inspect($view, $limit, $offset, $filters),
            'control/worldknowledge-audit' => WorldknowledgeAudit::page($limit, $offset, $matched === '1', $status),
        };
    } catch (\Throwable $error) {
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'control', $route . ' read failed: ' . get_class($error));
        synthApiRefuse(503, 'The data could not be read right now.', 'unavailable');
        return;
    }
    synthApiSend(200, ['ok' => true] + $answer);
})((string) $route);
