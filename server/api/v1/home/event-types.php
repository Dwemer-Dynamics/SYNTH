<?php

/**
 * Complete recorded event-type counts for Home's Event Types modal: GET /api/v1/home/event-types.
 *
 * Accepts optional query parameters: playthrough (playthrough id), limit (1..100, default 50), offset (>=0, default 0).
 * Read-only; guarded by the dashboard's management browser guard.
 */
declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';

use Synth\Core\DbManager\Dao\ContextEventDao;
use Synth\Core\DbManager\Database;

if (!function_exists('synthBuildHomeEventTypesPayload')) {
    /**
     * Pure testable builder for GET /api/v1/home/event-types.
     *
     * @param list<array{type?: string, event_type?: string, event_count?: int|string, total?: int|string}> $rows
     * @return array<string, mixed>
     */
    function synthBuildHomeEventTypesPayload(array $rows, ?string $playthroughId, int $limit, int $offset): array
    {
        $normalized = [];
        $totalEvents = 0;
        foreach ($rows as $row) {
            $type = (string) ($row['type'] ?? $row['event_type'] ?? '');
            $count = max(0, (int) ($row['event_count'] ?? $row['total'] ?? 0));
            if ($count < 1) {
                continue;
            }
            $normalized[] = ['event_type' => $type, 'event_count' => $count];
            $totalEvents += $count;
        }
        usort($normalized, static fn (array $a, array $b): int => [$b['event_count'], $a['event_type']] <=> [$a['event_count'], $b['event_type']]);

        $totalTypes = count($normalized);
        $slice = array_slice($normalized, $offset, $limit);

        return [
            'ok' => true,
            'scope' => $playthroughId !== null ? 'playthrough' : 'all',
            'playthrough_id' => $playthroughId,
            'total' => $totalTypes,
            'total_events' => $totalEvents,
            'limit' => $limit,
            'offset' => $offset,
            'items' => array_values($slice),
        ];
    }
}

if (!isset($route, $method)) {
    return;
}

(static function (): void {
    if (!headers_sent()) {
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
    }
    if (PHP_SAPI !== 'cli' && synthManagementRequestRefusal($_SERVER, 'browser') !== null) {
        synthApiRefuse(403, 'Request not allowed', 'forbidden');
        return;
    }

    $allowed = ['playthrough', 'limit', 'offset'];
    foreach ($_GET as $key => $val) {
        if (!in_array($key, $allowed, true) || !is_string($val)) {
            synthApiRefuse(400, 'Invalid query parameter.', 'invalid');
            return;
        }
    }

    $playthroughId = null;
    if (isset($_GET['playthrough']) && $_GET['playthrough'] !== '') {
        $pt = trim($_GET['playthrough']);
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/D', $pt) !== 1) {
            synthApiRefuse(400, 'Invalid playthrough identifier.', 'invalid');
            return;
        }
        $playthroughId = $pt;
    }

    $limit = filter_var($_GET['limit'] ?? 50, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);
    $offset = filter_var($_GET['offset'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 100000]]);
    if ($limit === false || $offset === false) {
        synthApiRefuse(400, 'Invalid pagination parameters.', 'invalid');
        return;
    }

    try {
        synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), [
            'run_db_updates' => false,
            'load_general_settings' => false,
            'load_stt_connector' => false,
        ]);
        Database::boot(\Synth\Bootstrap::db());
        $rows = ContextEventDao::current()->dashboardTypeCounts($playthroughId);
        synthApiSend(200, synthBuildHomeEventTypesPayload($rows, $playthroughId, (int) $limit, (int) $offset));
    } catch (\Throwable $error) {
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'home', 'event-types read failed: ' . get_class($error));
        synthApiRefuse(503, 'Event types could not be read.', 'unavailable');
    }
})();
