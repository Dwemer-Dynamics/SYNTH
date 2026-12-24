<?php

/**
 * Replays one NPC's sentiment history step by step and renders a self-contained HTML report.
 *
 * Used by both tools/sentiments-recalculate.php and api/v1/editing/sentiments.php.
 * Every text value in HTML output is escaped with htmlspecialchars(ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
 * and the rendered page contains zero inline or external scripts.
 */
declare(strict_types=1);

namespace Synth\Managers\SentimentManager;

use Closure;
use Synth\Core\DbManager\Dao\NpcSentimentDao;
use Synth\Managers\ConfigManager\ConfigManager;
use Synth\Workers\Sentiments\SentimentWorker;

final class SentimentReport
{
    public const STOP_LIMIT = 'limit';
    public const STOP_NOT_CACHED = 'not_cached';

    private const HOSTILE = ['Fear', 'Distrust', 'Resentment', 'Hate', 'Contempt', 'Jealousy'];

    /**
     * Replays $npcId's history toward the player from $state.
     *
     * @param array<string, mixed> $state
     * @param (Closure(array<string, mixed>, array<string, mixed>): void)|null $onStep
     * @return array{npc: string, id: int, player: string, vector: array<string, int>, labels: list<array<string, mixed>>,
     *     evaluations: int, timeline: list<array<string, mixed>>, state: array<string, mixed>, stopped: ?string,
     *     remaining: int, remaining_complete: bool, settings: array<string, mixed>}
     */
    public static function replay(
        string $playthroughId,
        int $npcId,
        SentimentEvaluator $evaluator,
        SentimentParameters $parameters,
        array $state,
        ?int $maxEvaluations = null,
        ?int $maxRequests = null,
        ?Closure $onStep = null,
        ?int $now = null,
        ?ConfigManager $config = null,
        ?object $db = null,
    ): array {
        $dao = NpcSentimentDao::current($db);
        $npc = $dao->findNpc($npcId);
        $npcName = $npc['npc_name'] ?? "NPC #{$npcId}";
        $names = SentimentManager::playerNamesFor($playthroughId, $config, $db);
        $player = $names['display'];
        $sources = new SentimentSources($npcId, $npcName, $player, $names['match'], $npc['actor_identity_id'] ?? null);
        $engine = new SentimentEngine($evaluator, $parameters);
        $requestsBefore = $evaluator->requests;
        $timeline = [];
        $stopped = null;

        while ($stopped === null) {
            $input = SentimentWorker::inputsAfter($playthroughId, $npcId, $state['cursor'], $db);
            $items = $sources->items($input['events'], $input['diaries'], $now ?? time());
            if ($items === []) {
                break;
            }
            foreach ($items as $item) {
                $evaluated = in_array($item['kind'], ['chain', 'reflection', 'combat'], true);
                if ($evaluated && (
                    ($maxEvaluations !== null && $engine->evaluations >= $maxEvaluations)
                    || ($maxRequests !== null && $evaluator->requests - $requestsBefore >= $maxRequests)
                )) {
                    $stopped = self::STOP_LIMIT;
                    break;
                }
                $before = SentimentEngine::vectorAt($state, (int) $item['gamets'], $parameters);
                $labelsBefore = SentimentEngine::labelsAt($state, (int) $item['gamets'], (int) ($item['gametm'] ?? 0), $parameters);
                try {
                    $state = $engine->apply($state, $item, $npcName, $player);
                } catch (SentimentNotCached) {
                    $stopped = self::STOP_NOT_CACHED;
                    break;
                }
                if ($item['kind'] === 'skip') {
                    continue;
                }
                $after = SentimentEngine::vectorAt($state, (int) $item['gamets'], $parameters);
                $labels = SentimentEngine::labelsAt($state, (int) $item['gamets'], (int) ($item['gametm'] ?? 0), $parameters);
                $changes = [];
                foreach (SentimentClassifier::DIMENSIONS as $key) {
                    if ($after[$key] !== $before[$key]) {
                        $changes[$key] = $after[$key] - $before[$key];
                    }
                }
                $row = [
                    'gamets' => (int) $item['gamets'],
                    'time' => self::gameTime((int) $item['gamets']),
                    'kind' => $item['kind'],
                    'text' => self::describe($item),
                    'changes' => $changes,
                    'before' => $before,
                    'after' => $after,
                    'labels' => $labels,
                    'labels_changed' => array_column($labels, 'displayName') !== array_column($labelsBefore, 'displayName'),
                ];
                $timeline[] = $row;
                if ($onStep !== null) {
                    $onStep($row, $item);
                }
            }
        }

        $remaining = $stopped === null
            ? ['evaluations' => 0, 'complete' => true]
            : SentimentRecalculation::countAfter($playthroughId, $npcId, $state['cursor'], $config, $db);
        $cursor = $state['cursor'];
        $at = max((int) $cursor['event']['gamets'], (int) $cursor['diary']['gamets']);

        return [
            'npc' => $npcName,
            'id' => $npcId,
            'player' => $player,
            'vector' => SentimentEngine::vectorAt($state, $at, $parameters),
            'labels' => SentimentEngine::labelsAt($state, $at, 0, $parameters),
            'evaluations' => (int) $state['interactions'],
            'timeline' => $timeline,
            'state' => $state,
            'stopped' => $stopped,
            'remaining' => $remaining['evaluations'],
            'remaining_complete' => $remaining['complete'],
            'settings' => $parameters->summary(),
        ];
    }

    /**
     * Renders replay entries as one self-contained, script-free HTML document with all dynamic strings escaped.
     *
     * @param list<array<string, mixed>> $entries
     * @param list<string> $notes
     */
    public static function html(array $entries, string $player, array $notes = [], bool $showStrength = false): string
    {
        $e = static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $html = '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>' . $e('Sentiment Report: ' . implode(', ', array_column($entries, 'npc')) . ' → ' . $player) . '</title><style>'
            . 'body{font:14px/1.45 system-ui,sans-serif;margin:24px;color:#222;background:#fafafa}h1{font-size:22px}h2{font-size:18px;margin-top:32px}'
            . '.chip{display:inline-block;border:1px solid #c80;border-radius:10px;padding:1px 8px;margin:2px;color:#840}'
            . 'table{border-collapse:collapse;width:100%;background:#fff}td,th{border:1px solid #ddd;padding:4px 6px;vertical-align:top;text-align:left}'
            . '.bar{display:inline-block;height:8px;background:#3a3;vertical-align:middle}.bar.h{background:#c33}.n{white-space:nowrap}.up{color:#286b28}.down{color:#a22}'
            . '.warn{background:#fff3cd;border:1px solid #e0c36a;padding:8px 10px}'
            . '</style></head><body><h1>' . $e('Sentiment Report: Feelings Toward ' . $player) . '</h1>';
        foreach ($notes as $note) {
            $html .= '<p>' . $e($note) . '</p>';
        }
        foreach ($entries as $entry) {
            $html .= '<h2>' . $e("{$entry['npc']} (#{$entry['id']}) → {$player}") . '</h2>';
            if (($entry['settings'] ?? []) !== []) {
                $html .= '<p>' . $e('Settings: ' . implode(', ', array_map(
                    static fn (string $key, mixed $value): string => str_replace('_', ' ', $key) . ' ' . $value,
                    array_keys($entry['settings']),
                    $entry['settings']
                ))) . '</p>';
            }
            if (($entry['stopped'] ?? null) !== null) {
                $rest = ($entry['remaining_complete'] ? '' : 'at least ') . $entry['remaining']
                    . ($entry['remaining'] === 1 && $entry['remaining_complete'] ? ' evaluation follows' : ' evaluations follow');
                $html .= '<p class="warn">' . $e($entry['stopped'] === self::STOP_NOT_CACHED
                    ? "The report stops here: the next answer is not in the cache yet ({$rest}). The worker has not reached them, or they were evaluated with another model. The feelings below are those up to this point."
                    : "The report stops at its limit; {$rest}. The feelings below are those up to this point.") . '</p>';
            }
            $html .= '<p>' . ($entry['labels'] === [] ? 'No relationship label yet.' : implode('', array_map(
                static fn (array $label): string => '<span class="chip">' . $e(($label['displayName'] ?? $label['type']) . ($showStrength && isset($label['strength']) ? ' ' . $label['strength'] : '')) . '</span>',
                $entry['labels']
            ))) . ' Evaluations: ' . (int) $entry['evaluations']
                . (($entry['written'] ?? null) !== null ? '. Write: ' . $e((string) $entry['written']) : '') . '</p><table>';
            foreach ($entry['vector'] as $key => $value) {
                $value = max(0, min(100, (int) $value));
                $html .= '<tr><td class="n">' . $e((string) $key) . '</td><td class="n">' . $value . '</td><td style="width:70%"><span class="bar'
                    . (in_array($key, self::HOSTILE, true) ? ' h' : '') . '" style="width:' . $value . '%"></span></td></tr>';
            }
            $html .= '</table><h3>Timeline</h3>';
            if ($entry['timeline'] === []) {
                $html .= '<p>Nothing evaluated.</p>';
                continue;
            }
            $html .= '<table><tr><th>Game Time</th><th>Source</th><th>What Happened</th><th>Changes</th><th>Labels</th></tr>';
            foreach ($entry['timeline'] as $row) {
                $changes = implode('<br>', array_map(
                    static fn (string $key, int $change): string => '<span class="' . ($change > 0 ? 'up' : 'down') . '">'
                        . $e(sprintf('%s %+d', $key, $change)) . '</span>',
                    array_keys($row['changes']),
                    $row['changes']
                ));
                $html .= '<tr><td class="n">' . $e($row['time']) . '</td><td>' . $e($row['kind']) . '</td><td>' . $e($row['text'])
                    . '</td><td class="n">' . ($changes === '' ? '—' : $changes) . '</td><td>'
                    . ($row['labels_changed'] ? $e(self::labelText($row['labels'], $showStrength)) : '') . '</td></tr>';
            }
            $html .= '</table>';
        }

        return $html . '</body></html>';
    }

    /** Formats gamets into in-game day and 24-hour clock. */
    public static function gameTime(int $gamets): string
    {
        $day = intdiv($gamets, SentimentRules::GAMETS_PER_DAY);
        $minutes = intdiv(($gamets % SentimentRules::GAMETS_PER_DAY) * 1440, SentimentRules::GAMETS_PER_DAY);

        return sprintf('day %d %02d:%02d', $day, intdiv($minutes, 60), $minutes % 60);
    }

    /**
     * @param list<array<string, mixed>> $labels
     */
    public static function labelText(array $labels, bool $strength): string
    {
        if ($labels === []) {
            return 'none';
        }

        return implode(', ', array_map(
            static fn (array $label): string => ($label['displayName'] ?? $label['type'])
                . ($strength && isset($label['strength']) ? ' (' . $label['strength'] . ')' : ''),
            $labels
        ));
    }

    /**
     * @param array<string, mixed> $item
     */
    public static function describe(array $item): string
    {
        return match ($item['kind']) {
            'chain' => implode(' / ', array_map(
                static fn (array $line): string => $line['speaker'] . ': ' . self::excerpt((string) $line['text'], 120),
                $item['lines']
            )),
            'reflection' => (($item['thought'] ?? false) ? 'Thought: ' : 'Diary: ') . self::excerpt((string) $item['text'], 240),
            'combat' => 'Combat start against the player (event #' . (int) $item['id'] . ')',
            'transfer' => (string) $item['evidence'],
            default => '',
        };
    }

    private static function excerpt(string $text, int $length): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        return mb_strlen($text) > $length ? mb_substr($text, 0, $length - 1) . '…' : $text;
    }
}
