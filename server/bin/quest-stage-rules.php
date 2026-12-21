<?php

/**
 * Checks the shipped quest-stage rule package from the command line, without the database.
 *
 *   php bin/quest-stage-rules.php verify
 *
 * Loads data/fallout_quest_stage_rules.json through QuestStageRules and checks that every append names an article
 * of the shipped World Knowledge catalogue (data/fallout_worldknowledge_parity_v1.csv). Prints one JSON line and exits
 * with 0 when the package is valid, 1 otherwise.
 */
declare(strict_types=1);

use Synth\Managers\QuestManager\QuestStageRules;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
require_once $root . '/lib/autoload.php';

try {
    if (($argv[1] ?? 'verify') !== 'verify' || count($argv) > 2) {
        throw new InvalidArgumentException('Usage: php bin/quest-stage-rules.php verify');
    }
    $rules = QuestStageRules::load();
    $stream = fopen($root . '/data/fallout_worldknowledge_parity_v1.csv', 'rb') ?: throw new RuntimeException('catalogue_unreadable');
    $header = fgetcsv($stream, null, ',', '"', '');
    $topics = [];
    while (($row = fgetcsv($stream, null, ',', '"', '')) !== false) {
        $topics[$row[array_search('topic', $header, true)]] = true;
    }
    fclose($stream);
    $missing = [];
    $appends = 0;
    foreach ($rules->rules() as $rule) {
        foreach ($rule['appends'] as $append) {
            $appends++;
            if (!isset($topics[$append['topic']])) {
                $missing[] = $rule['id'] . ':' . $append['topic'];
            }
        }
    }
    $quests = count(array_unique(array_map(static fn (array $rule): string
        => QuestStageRules::key($rule['trigger']['plugin'], $rule['trigger']['form_id'], 0), $rules->rules())));
    echo json_encode(['result' => $missing === [] ? 'valid' : 'invalid', 'version' => $rules->version,
        'rules' => count($rules->rules()), 'quests' => $quests, 'appends' => $appends, 'watched_stages' => count($rules->watched()),
        'unknown_topics' => $missing], JSON_UNESCAPED_SLASHES) . PHP_EOL;
    exit($missing === [] ? 0 : 1);
} catch (Throwable $error) {
    echo json_encode(['result' => 'error', 'error' => $error->getMessage()]) . PHP_EOL;
    exit(1);
}
