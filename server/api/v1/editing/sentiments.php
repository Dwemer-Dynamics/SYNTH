<?php

declare(strict_types=1);

/**
 * Serves the Sentiments editing endpoints:
 * - GET    /api/v1/edit/playthrough/{pt}/sentiments/{source}/player
 * - GET    /api/v1/edit/playthrough/{pt}/sentiments/{source}/player-recalculation
 * - POST   /api/v1/edit/playthrough/{pt}/sentiments/{source}/player-recalculation
 * - DELETE /api/v1/edit/playthrough/{pt}/sentiments/{source}/player-recalculation
 * - GET    /api/v1/edit/playthrough/{pt}/sentiments/{source}/player-report
 * - POST   /api/v1/edit/playthrough/{pt}/sentiments/{source}/player-report
 *
 * Legacy alias paths `/relationships/{source}/player-sentiments*` remain accepted for backward compatibility.
 *
 * Security gates:
 * - Cache-Control: no-store, X-Content-Type-Options: nosniff on every response.
 * - Management guard on all browser requests; mutating requests (POST, DELETE) require LocalAccess::allows()
 *   and same-origin header X-Synth-Request, plus application/json {"confirm": true} on POST.
 * - HTML reports are self-contained, escape all text, run zero scripts, and send strict CSP headers.
 */

namespace Synth\Api\Editing;

use Closure;
use Synth\Core\DbManager\Dao\NpcSentimentDao;
use Synth\Core\DbManager\Database;
use Synth\Core\Entities\System\NpcSentiment;
use Synth\Lib\LocalAccess;
use Synth\Lib\Logger;
use Synth\Lib\RequestBody;
use Synth\Managers\ConfigManager\ConfigManager;
use Synth\Managers\SentimentManager\SentimentClassifier;
use Synth\Managers\SentimentManager\SentimentEvaluator;
use Synth\Managers\SentimentManager\SentimentManager;
use Synth\Managers\SentimentManager\SentimentParameters;
use Synth\Managers\SentimentManager\SentimentRecalculation;
use Synth\Managers\SentimentManager\SentimentReport;
use Synth\Workers\Sentiments\SentimentWorker;
use Throwable;

if (!class_exists(SentimentsEndpoint::class, false)) {
    final class SentimentsEndpoint
    {
        public const REPORT_MAX_REQUESTS = 60;
        public const HISTORY_LIMIT = 12;
        public const RECALC_HEADER = 'sentiments-recalculation';
        public const REPORT_HEADER = 'sentiments-report';

        /**
         * Reads the NPC's current sentiment state toward the player (never includes evidence text).
         *
         * @return array{status: int, body: array<string, mixed>}
         */
        public static function readPlayerSentiments(
            string $playthroughId,
            int $sourceId,
            ?ConfigManager $config = null,
            ?object $db = null
        ): array {
            $dao = NpcSentimentDao::current($db);
            if (!$dao->playthroughExists($playthroughId)) {
                return ['status' => 404, 'body' => ['ok' => false, 'error' => 'Playthrough not found', 'code' => 'not_found']];
            }
            $npc = $dao->resolveNpcForPlaythrough($playthroughId, $sourceId);
            if ($npc === null || strcasecmp($npc['npc_name'], 'The Narrator') === 0) {
                return ['status' => 404, 'body' => ['ok' => false, 'error' => 'NPC not found', 'code' => 'not_found']];
            }
            $npcId = $npc['id'];
            $enabled = SentimentManager::enabledFor($config, $npcId, $db);
            $parameters = SentimentParameters::forNpc($config, $npcId, $db);
            $recalculation = SentimentRecalculation::status($playthroughId, $npcId, $db);
            $latestGamets = $dao->findLatestGamets($playthroughId) ?? 0;
            $current = SentimentManager::currentTowardPlayer($playthroughId, $npcId, $latestGamets, $parameters, $db);
            $history = array_map(
                static fn (array $row): array => [
                    'id' => $row['id'],
                    'cursor_gamets' => $row['cursor_gamets'],
                    'evaluations' => $row['evaluations'],
                    'vector' => $row['vector'],
                    'labels' => self::stripEvidence($row['labels']),
                    'created_at' => $row['created_at'],
                ],
                NpcSentiment::historyTowardPlayer($playthroughId, $npcId, self::HISTORY_LIMIT, $db)
            );

            return [
                'status' => 200,
                'body' => [
                    'ok' => true,
                    'playthrough_id' => $playthroughId,
                    'npc_id' => $npcId,
                    'npc_name' => $npc['npc_name'],
                    'enabled' => $enabled,
                    'settings' => $parameters->summary(),
                    'recalculation' => $recalculation,
                    'status' => $current === null ? 'none' : 'learned',
                    'vector' => $current['vector'] ?? null,
                    'labels' => $current === null ? [] : self::stripEvidence($current['labels']),
                    'evaluations' => $current['evaluations'] ?? 0,
                    'updated_gamets' => $current['updated_gamets'] ?? null,
                    'history' => $history,
                    'fade' => $current === null ? null : self::sentimentFadeAnswer($current['fade'] ?? null),
                    'toward_npcs' => self::seededTowardNpcs($playthroughId, $npcId, $db),
                    'capabilities' => [
                        'recalculation_marker' => self::RECALC_HEADER,
                        'report_marker' => self::REPORT_HEADER,
                        'report_max_requests' => self::REPORT_MAX_REQUESTS,
                    ],
                ],
            ];
        }

        /**
         * Returns the NPC -> NPC part of the sentiments answer: each other NPC's newest row (seeded from the
         * bio via SentimentSeeds), with target identity, relation, ordered vector, and labels without evidence text.
         *
         * @return list<array<string, mixed>>
         */
        private static function seededTowardNpcs(string $playthroughId, int $sourceNpcId, ?object $db = null): array
        {
            $dimensions = array_combine(SentimentClassifier::DIMENSIONS, SentimentClassifier::DIMENSIONS);

            return array_map(
                static fn (array $row): array => [
                    'target_npc_id' => (int) $row['target_npc_id'],
                    'target_character_id' => (int) $row['target_npc_id'],
                    'target_name' => (string) $row['target_name'],
                    'relation' => is_string($row['state']['seed']['relation'] ?? null) ? $row['state']['seed']['relation'] : null,
                    'seeded' => is_array($row['state']['seed'] ?? null),
                    'evaluations' => (int) $row['evaluations'],
                    // Preserve classifier dimension order: jsonb stores object keys in its own order.
                    'vector' => array_map(
                        static fn (string $dimension): int => (int) ($row['vector'][$dimension] ?? 0),
                        $dimensions
                    ),
                    'labels' => self::stripEvidence($row['labels']),
                ],
                NpcSentiment::latestTowardNpcs($playthroughId, $sourceNpcId, $db)
            );
        }

        /**
         * Handles GET (estimate), POST (queue), or DELETE (cancel) for player-recalculation.
         *
         * @param array<string, mixed> $body
         * @return array{status: int, body: array<string, mixed>}
         */
        public static function handleRecalculation(
            string $playthroughId,
            int $sourceId,
            string $method,
            array $body = [],
            ?ConfigManager $config = null,
            ?object $db = null
        ): array {
            $dao = NpcSentimentDao::current($db);
            if (!$dao->playthroughExists($playthroughId)) {
                return ['status' => 404, 'body' => ['ok' => false, 'error' => 'Playthrough not found', 'code' => 'not_found']];
            }
            $npc = $dao->resolveNpcForPlaythrough($playthroughId, $sourceId);
            if ($npc === null || strcasecmp($npc['npc_name'], 'The Narrator') === 0) {
                return ['status' => 404, 'body' => ['ok' => false, 'error' => 'NPC not found', 'code' => 'not_found']];
            }
            $npcId = $npc['id'];

            if ($method === 'GET' || $method === 'HEAD') {
                $estimate = SentimentRecalculation::estimate($playthroughId, $npcId, $config, $db);

                return [
                    'status' => 200,
                    'body' => [
                        'ok' => true,
                        'playthrough_id' => $playthroughId,
                        'npc_id' => $npcId,
                        'estimated_evaluations' => $estimate['evaluations'],
                        'complete' => $estimate['complete'],
                        'start_gamets' => $estimate['start_gamets'],
                        'hourly_budget_left' => SentimentWorker::remainingBudget($config, $db),
                        'recalculation' => SentimentRecalculation::status($playthroughId, $npcId, $db),
                    ],
                ];
            }

            if ($method === 'POST') {
                if (($body['confirm'] ?? null) !== true) {
                    return ['status' => 400, 'body' => ['ok' => false, 'error' => 'Confirmation ({"confirm": true}) is required.', 'code' => 'confirmation_required']];
                }
                $job = SentimentRecalculation::queue($playthroughId, $npcId, $config, $db);

                return [
                    'status' => 200,
                    'body' => [
                        'ok' => true,
                        'queued' => true,
                        'recalculation' => $job,
                    ],
                ];
            }

            if ($method === 'DELETE') {
                $cancelled = SentimentRecalculation::cancel($playthroughId, $npcId, $db);

                return [
                    'status' => 200,
                    'body' => [
                        'ok' => true,
                        'cancelled' => $cancelled,
                    ],
                ];
            }

            return ['status' => 405, 'body' => ['ok' => false, 'error' => 'Method not allowed', 'code' => 'method_not_allowed']];
        }

        /**
         * Builds the self-contained HTML report (GET = cache-only, POST {"confirm": true} = asks model up to budget & cap).
         *
         * @param array<string, mixed> $body
         * @param (Closure(array<string, mixed>): array<string, mixed>)|null $transport Optional offline transport for tests.
         * @return array{status: int, html?: string, uncached?: int, complete?: bool, requests?: int, body?: array<string, mixed>}
         */
        public static function handleReport(
            string $playthroughId,
            int $sourceId,
            string $method,
            array $body = [],
            ?ConfigManager $config = null,
            ?object $db = null,
            ?Closure $transport = null,
            ?int $now = null
        ): array {
            $dao = NpcSentimentDao::current($db);
            if (!$dao->playthroughExists($playthroughId)) {
                return ['status' => 404, 'body' => ['ok' => false, 'error' => 'Playthrough not found', 'code' => 'not_found']];
            }
            $npc = $dao->resolveNpcForPlaythrough($playthroughId, $sourceId);
            if ($npc === null || strcasecmp($npc['npc_name'], 'The Narrator') === 0) {
                return ['status' => 404, 'body' => ['ok' => false, 'error' => 'NPC not found', 'code' => 'not_found']];
            }
            $npcId = $npc['id'];
            $askModel = $method === 'POST';
            if ($askModel && ($body['confirm'] ?? null) !== true) {
                return ['status' => 400, 'body' => ['ok' => false, 'error' => 'Confirmation ({"confirm": true}) is required.', 'code' => 'confirmation_required']];
            }

            $connector = SentimentWorker::resolveConnector($config, $db);
            if ($connector === null) {
                return ['status' => 422, 'body' => ['ok' => false, 'error' => 'decision_connector_unusable: configure a valid decision connector first.', 'code' => 'decision_connector_unusable']];
            }

            $maxRequests = 0;
            if ($askModel) {
                $budget = SentimentWorker::remainingBudget($config, $db);
                $maxRequests = $budget === null ? self::REPORT_MAX_REQUESTS : min(self::REPORT_MAX_REQUESTS, $budget);
            }
            $evaluator = new SentimentEvaluator($connector, true, true, !$askModel, $transport, $db);
            $parameters = SentimentParameters::forNpc($config, $npcId, $db);
            $start = SentimentRecalculation::startState($playthroughId, $npcId, $config, $db);
            $entry = SentimentReport::replay(
                $playthroughId,
                $npcId,
                $evaluator,
                $parameters,
                $start,
                null,
                $askModel ? $maxRequests : null,
                null,
                $now,
                $config,
                $db,
                $dao->findLatestGamets($playthroughId)
            );
            $player = $entry['player'];
            $modeNote = $askModel
                ? sprintf('Model requests made: %d (cache hits: %d).', $evaluator->requests, $evaluator->cacheHits)
                : sprintf('Built from the reply cache only (cache hits: %d, no model requests).', $evaluator->cacheHits);
            $html = SentimentReport::html([$entry], $player, ["Save {$playthroughId}. Model: {$connector['model']}. {$modeNote}"]);

            return [
                'status' => 200,
                'html' => $html,
                'uncached' => (int) $entry['remaining'],
                'complete' => (bool) $entry['remaining_complete'],
                'requests' => $evaluator->requests,
            ];
        }

        /**
         * Formats the fade block of the sentiments response without private evidence text.
         *
         * @param array<string, mixed>|null $fade
         * @return array<string, mixed>|null
         */
        private static function sentimentFadeAnswer(?array $fade): ?array
        {
            if ($fade === null) {
                return null;
            }
            $point = static fn (array $at): array => [
                'gamets' => $at['gamets'],
                'vector' => $at['vector'],
                'labels' => array_map(
                    static fn (array $label): array => array_intersect_key(
                        $label,
                        array_flip(['type', 'category', 'source', 'strength', 'descriptor', 'displayName'])
                    ),
                    $at['labels']
                ),
            ];

            return [
                'last' => $point($fade['last']),
                'now' => $point($fade['now']),
                'elapsed_gamets' => $fade['elapsed_gamets'],
                'elapsed' => $fade['elapsed'],
                'faded_percent' => $fade['faded_percent'],
                'fade_days' => $fade['fade_days'],
            ];
        }

        /**
         * Strips private evidence text from classified label entries before returning them to the UI.
         *
         * @param list<array<string, mixed>> $labels
         * @return list<array<string, mixed>>
         */
        private static function stripEvidence(array $labels): array
        {
            return array_map(static function (array $label): array {
                unset($label['evidence']);

                return $label;
            }, $labels);
        }
    }
}

if (!isset($route, $method)) {
    return;
}

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 3) . '/lib/RequestBody.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';

(static function () use ($route, $method): void {
    if (!headers_sent()) {
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
    }
    if (PHP_SAPI !== 'cli' && \synthManagementRequestRefusal($_SERVER, 'browser') !== null) {
        \synthApiRefuse(403, 'Request not allowed', 'forbidden');

        return;
    }

    $parts = array_map('rawurldecode', explode('/', (string) $route));
    if (count($parts) !== 6 || $parts[0] !== 'edit' || $parts[1] !== 'playthrough'
        || !in_array($parts[3], ['sentiments', 'relationships'], true)) {
        \synthApiRefuse(404, 'Route not found', 'not_found');

        return;
    }
    $playthroughId = $parts[2];
    $group = $parts[3];
    $sourceRaw = $parts[4];
    $rawAction = $parts[5];
    $action = match ([$group, $rawAction]) {
        ['sentiments', 'player'], ['relationships', 'player-sentiments'] => 'player',
        ['sentiments', 'player-recalculation'], ['relationships', 'player-sentiments-recalculation'] => 'player-recalculation',
        ['sentiments', 'player-report'], ['relationships', 'player-sentiments-report'] => 'player-report',
        default => null,
    };
    if (preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,127}\z/', $playthroughId) !== 1
        || preg_match('/\A[1-9][0-9]{0,9}\z/', $sourceRaw) !== 1
        || (int) $sourceRaw > 2147483647
        || $action === null) {
        \synthApiRefuse(404, 'Route not found', 'not_found');

        return;
    }
    $sourceId = (int) $sourceRaw;

    if ($_GET !== []) {
        \synthApiRefuse(400, 'This route accepts no query parameters.', 'unknown_parameter');

        return;
    }

    $allowedMethods = match ($action) {
        'player' => ['GET', 'HEAD'],
        'player-recalculation' => ['GET', 'HEAD', 'POST', 'DELETE'],
        'player-report' => ['GET', 'HEAD', 'POST'],
    };
    if (!in_array($method, $allowedMethods, true)) {
        header('Allow: ' . implode(', ', $allowedMethods));
        \synthApiRefuse(405, 'Method not allowed', 'method_not_allowed');

        return;
    }

    $body = [];
    if ($method === 'POST' || $method === 'DELETE') {
        $allowedHosts = function_exists('synthManagementConfiguredHosts') ? synthManagementConfiguredHosts() : [];
        if (PHP_SAPI !== 'cli' && !LocalAccess::allows($_SERVER, $allowedHosts)) {
            \synthApiRefuse(403, 'Local access required', 'forbidden');

            return;
        }
        $expectedHeader = $action === 'player-report'
            ? SentimentsEndpoint::REPORT_HEADER
            : SentimentsEndpoint::RECALC_HEADER;
        $headerValue = trim((string) ($_SERVER['HTTP_X_SYNTH_REQUEST'] ?? ''));
        if (!in_array($headerValue, [$expectedHeader, 'relationship-' . $expectedHeader, 'edit-api'], true)) {
            \synthApiRefuse(403, 'Missing or invalid request header', 'forbidden');

            return;
        }
        if ($method === 'POST') {
            $refusal = RequestBody::refusalStatus($_SERVER, 8192);
            if ($refusal !== null) {
                \synthApiRefuse($refusal, $refusal === 411 ? 'Content-Length is required' : 'Request body too large', 'bad_body');

                return;
            }
            $contentType = strtolower(trim(explode(';', (string) ($_SERVER['CONTENT_TYPE'] ?? ''))[0]));
            if ($contentType !== 'application/json') {
                \synthApiRefuse(415, 'Request body must be application/json', 'bad_body');

                return;
            }
            RequestBody::limit(8192);
            $raw = RequestBody::read();
            try {
                $decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true, 16, JSON_THROW_ON_ERROR) : null;
            } catch (\JsonException) {
                $decoded = null;
            }
            if (!is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
                \synthApiRefuse(400, 'Request body must be a JSON object', 'bad_body');

                return;
            }
            $body = $decoded;
        }
    }

    try {
        \synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), ['run_db_updates' => false]);
        Database::boot(\Synth\Bootstrap::db());

        if ($action === 'player') {
            $result = SentimentsEndpoint::readPlayerSentiments($playthroughId, $sourceId);
            \synthApiSend($result['status'], $result['body']);

            return;
        }
        if ($action === 'player-recalculation') {
            $result = SentimentsEndpoint::handleRecalculation($playthroughId, $sourceId, $method, $body);
            \synthApiSend($result['status'], $result['body']);

            return;
        }
        if ($method === 'POST') {
            @set_time_limit(600);
        }
        $result = SentimentsEndpoint::handleReport($playthroughId, $sourceId, $method, $body);
        if (($result['status'] ?? 500) !== 200 || !isset($result['html'])) {
            \synthApiSend($result['status'] ?? 500, $result['body'] ?? ['ok' => false, 'error' => 'The sentiment report could not be built.']);

            return;
        }
        http_response_code(200);
        header('Content-Type: text/html; charset=utf-8');
        header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'");
        header('X-Content-Type-Options: nosniff');
        header('X-Synth-Sentiment-Uncached: ' . $result['uncached'] . ($result['complete'] ? '' : '+'));
        header('X-Synth-Sentiment-Requests: ' . $result['requests']);
        if ($method !== 'HEAD') {
            echo $result['html'];
        }
    } catch (Throwable $exception) {
        Logger::log(Logger::ERROR, 'edit', 'sentiments_api_failed (' . $exception::class . ')');
        \synthApiRefuse(500, 'The sentiment request could not be completed.', 'internal');
    }
})();
