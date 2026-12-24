<?php

/**
 * CLI tool to backfill, replay, recalculate and generate HTML reports for NPC -> player sentiment relationships.
 *
 * Usage (from server/):
 *   php tools/sentiments-recalculate.php [--from=<NPC name|npc_id>] [--to=player|<player name>]
 *       [--playthrough=<ID>] [--limit=N] [--enabled-only] [--dry-run] [--no-cache] [--write]
 *       [--html=PATH | --no-html] [--show-strength] [--help]
 *
 * Without --dry-run, uncached answers call the configured decision connector (SENTIMENTS_CONNECTOR_ID, else
 * CORE_CONNECTOR_DECISION) and log usage in core_llm_request_log. Nothing overwrites stored snapshots unless
 * --write is passed (refused with --dry-run).
 */
declare(strict_types=1);

use Synth\Core\DbManager\Dao\NpcSentimentDao;
use Synth\Core\DbManager\Database;
use Synth\Core\Entities\System\NpcSentiment;
use Synth\Managers\ConfigManager\ConfigManager;
use Synth\Managers\SentimentManager\SentimentClassifier;
use Synth\Managers\SentimentManager\SentimentEngine;
use Synth\Managers\SentimentManager\SentimentEvaluator;
use Synth\Managers\SentimentManager\SentimentManager;
use Synth\Managers\SentimentManager\SentimentParameters;
use Synth\Managers\SentimentManager\SentimentReport;
use Synth\Workers\Sentiments\SentimentWorker;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$options = getopt('', [
    'from:',
    'to:',
    'playthrough:',
    'limit:',
    'enabled-only',
    'dry-run',
    'no-cache',
    'write',
    'html:',
    'no-html',
    'show-strength',
    'help',
]);
if ($options === false || isset($options['help'])) {
    fwrite(
        STDERR,
        "Usage: php tools/sentiments-recalculate.php [--from=<NPC name|npc_id>] [--to=player] [--playthrough=<ID>]\n"
        . "  [--limit=N] [--enabled-only] [--dry-run] [--no-cache] [--write] [--html=PATH | --no-html] [--show-strength]\n"
    );
    exit(isset($options['help']) ? 0 : 2);
}

$dryRun = isset($options['dry-run']);
$write = isset($options['write']);
$showStrength = isset($options['show-strength']);
$limit = isset($options['limit']) ? (int) $options['limit'] : 50;
if ($dryRun && $write) {
    fwrite(STDERR, "--write is refused with --dry-run: neutral offline answers are not learned feelings.\n");
    exit(2);
}

$enginePath = dirname(__DIR__) . DIRECTORY_SEPARATOR;
require_once $enginePath . 'lib/autoload.php';
require_once $enginePath . 'lib/runtime_bootstrap.php';

const SENTIMENT_CLI_SCAN = 20000;

try {
    \Synth\Bootstrap::set('ENGINE_ROOT', $enginePath);
    \synthRuntimeBootstrap($enginePath, [
        'throw_db_connection_errors' => true,
        'load_general_settings' => true,
        'load_stt_connector' => false,
    ]);
    $db = \Synth\Bootstrap::db();
    Database::boot($db);

    $config = ConfigManager::forSession($db);
    $dao = NpcSentimentDao::current($db);
    $playthroughId = isset($options['playthrough']) && is_string($options['playthrough']) && trim($options['playthrough']) !== ''
        ? trim($options['playthrough'])
        : $dao->activePlaythroughId();
    if (!is_string($playthroughId) || $playthroughId === '') {
        fwrite(STDERR, "No active playthrough found; pass --playthrough=<ID>.\n");
        exit(1);
    }

    $names = SentimentManager::playerNamesFor($playthroughId, $config, $db);
    $player = $names['display'];
    $to = mb_strtolower(trim((string) ($options['to'] ?? 'player')));
    if (!in_array($to, ['player', mb_strtolower($player)], true)) {
        fwrite(STDERR, "Only feelings toward the player ({$player}) can be recalculated in Phase 1.\n");
        exit(2);
    }

    if (isset($options['from'])) {
        $from = trim((string) $options['from']);
        $matches = ctype_digit($from)
            ? (($found = $dao->findNpc((int) $from)) !== null ? [$found] : [])
            : $dao->findNpcsByName($from);
        if (count($matches) !== 1) {
            fwrite(STDERR, $matches === [] ? "NPC not found: {$from}\n" : "Multiple NPCs match; pass a numeric NPC ID:\n");
            foreach ($matches as $match) {
                fwrite(STDERR, "  {$match['id']}  {$match['npc_name']}\n");
            }
            exit(1);
        }
        $npcIds = [(int) $matches[0]['id']];
    } else {
        $npcIds = array_values(array_unique([
            ...$dao->findPlayerConversationPartners($playthroughId, SENTIMENT_CLI_SCAN),
            ...NpcSentiment::sourcesTowardPlayer($playthroughId, $db),
        ]));
        if (isset($options['enabled-only'])) {
            $npcIds = array_values(array_filter(
                $npcIds,
                static fn (int $id): bool => SentimentManager::enabledFor($config, $id, $db)
            ));
        }
        sort($npcIds);
    }

    if ($dryRun) {
        $connector = ['id' => 0, 'model' => 'dry-run', 'key' => 'dry-run'];
        $transport = static function (array $body): array {
            $answers = [];
            foreach ($body['questions'] ?? [] as $id => $q) {
                if (($q['type'] ?? '') === 'score') {
                    $answers[$id] = ['type' => 'score', 'score' => 2.0];
                } else {
                    $keys = array_keys(is_array($q['criteria'] ?? null) ? $q['criteria'] : ['absent' => '']);
                    $answers[$id] = ['type' => 'choice', 'choice' => end($keys) ?: 'absent', 'confidence' => 1.0];
                }
            }

            return ['answers' => $answers];
        };
        $modelLabel = 'dry run (neutral offline answers)';
    } else {
        $connector = SentimentWorker::resolveConnector($config, $db);
        if ($connector === null) {
            fwrite(STDERR, "No usable decision connector: configure SENTIMENTS_CONNECTOR_ID or CORE_CONNECTOR_DECISION.\n");
            exit(1);
        }
        $transport = null;
        $modelLabel = "connector #{$connector['id']}, {$connector['model']}";
    }

    $evaluator = new SentimentEvaluator($connector, !$dryRun && !isset($options['no-cache']), !$dryRun, false, $transport, $db);
    $connection = Database::getEntityManager()->getConnection();
    $firstLogId = (int) $connection->fetchOne('SELECT COALESCE(MAX(id), 0) FROM public.core_llm_request_log');

    printf(
        "Playthrough: %s; player: %s%s\n",
        $playthroughId,
        $player,
        $names['match'] === '' ? ' (name unknown: only generic player references match reflections)' : ''
    );
    printf(
        "Model: %s; cache: %s; limit: %s evaluations per NPC; write: %s\n",
        $modelLabel,
        $dryRun || isset($options['no-cache']) ? 'off' : 'on',
        $limit === 0 ? 'none' : (string) $limit,
        $write ? 'yes' : 'no'
    );
    printf("NPCs: %d. Every relationship starts at 0.\n\n", count($npcIds));

    $report = [];
    foreach ($npcIds as $npcId) {
        $npc = $dao->findNpc($npcId);
        $npcName = $npc['npc_name'] ?? "NPC #{$npcId}";
        echo "=== {$npcName} (#{$npcId}) -> {$player}" . (SentimentManager::enabledFor($config, $npcId, $db) ? '' : ' [Sentiments off]') . " ===\n";
        $parameters = SentimentParameters::forNpc($config, $npcId, $db);
        echo 'Settings: ' . implode(', ', array_map(
            static fn (string $k, mixed $v): string => "{$k} {$v}",
            array_keys($parameters->summary()),
            $parameters->summary()
        )) . "\n";

        $entry = SentimentReport::replay(
            $playthroughId,
            $npcId,
            $evaluator,
            $parameters,
            SentimentEngine::initialState(),
            $limit > 0 ? $limit : null,
            null,
            static function (array $row) use ($showStrength): void {
                printf("[%s] %s: %s\n", $row['time'], $row['kind'], $row['text']);
                echo '  ' . ($row['changes'] === [] ? '(no change)' : implode(', ', array_map(
                    static fn (string $k): string => sprintf('%s %d->%d', $k, $row['before'][$k], $row['after'][$k]),
                    array_keys($row['changes'])
                ))) . "\n";
                if ($row['labels_changed']) {
                    echo '  Labels: ' . SentimentReport::labelText($row['labels'], $showStrength) . "\n";
                }
            },
            null,
            $config,
            $db
        );

        if ($entry['stopped'] === SentimentReport::STOP_LIMIT) {
            echo "(limit of {$limit} evaluations reached; use --limit=0 for all)\n";
        }
        $state = $entry['state'];
        $cursor = $state['cursor'];
        $nonZero = array_filter($entry['vector']);
        arsort($nonZero);
        echo 'Final: ' . ($nonZero === [] ? 'all 0' : implode(', ', array_map(
            static fn (string $k, int $v): string => "{$k} {$v}",
            array_keys($nonZero),
            $nonZero
        ))) . "\nLabels: " . SentimentReport::labelText($entry['labels'], $showStrength) . "\nEvaluations: {$state['interactions']}\n";

        $written = null;
        if ($write) {
            if ((int) $cursor['event']['id'] === 0 && (int) $cursor['diary']['id'] === 0) {
                $written = 'nothing to store';
            } elseif (!$dao->tryUnitLock(SentimentWorker::NAME, $npcId)) {
                $written = 'skipped: worker is currently evaluating this NPC';
            } else {
                try {
                    NpcSentiment::replace(SentimentWorker::snapshotOf($playthroughId, $npcId, $state, $parameters), $db);
                    $written = 'stored; earlier snapshots replaced';
                } finally {
                    $dao->unlockUnit(SentimentWorker::NAME, $npcId);
                }
            }
            echo "Write: {$written}\n";
        }
        echo "\n";
        $report[] = $entry + ['written' => $written];
    }

    $loggedCount = (int) $connection->fetchOne(
        'SELECT COUNT(*) FROM public.core_llm_request_log WHERE id > :first AND purpose = :purpose',
        ['first' => $firstLogId, 'purpose' => SentimentEvaluator::LOG_PURPOSE]
    );
    $summary = $dryRun
        ? sprintf('Dry run: %d offline answers, no request sent or logged', $evaluator->requests)
        : sprintf('Real requests: %d (logged: %d); cache hits: %d', $evaluator->requests, $loggedCount, $evaluator->cacheHits);
    echo $summary . "\n";

    if (!isset($options['no-html'])) {
        $slug = static fn (string $text): string => trim((string) preg_replace('/[^a-z0-9_-]+/', '-', mb_strtolower($text)), '-_') ?: 'any';
        $path = $options['html'] ?? sys_get_temp_dir() . '/synth-sentiments/sentiment_report_from-'
            . $slug(isset($options['from']) ? ($report[0]['npc'] ?? 'any') : 'any') . '_to-' . $slug($player) . '.html';
        if (!is_dir(dirname($path)) && !mkdir(dirname($path), 0775, true) && !is_dir(dirname($path))) {
            throw new RuntimeException('Cannot create the report directory.');
        }
        $html = SentimentReport::html($report, $player, ["Playthrough {$playthroughId}. Model: {$modelLabel}. {$summary}."], $showStrength);
        file_put_contents($path, $html);
        echo 'HTML report written to ' . (realpath($path) ?: $path) . "\n";
    }
} catch (Throwable $exception) {
    fwrite(STDERR, $exception::class . ': ' . $exception->getMessage() . "\n");
    exit(1);
}
