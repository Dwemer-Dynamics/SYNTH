<?php

/**
 * Advances the sentiment state of one directed pair item by item.
 *
 * Stored state (version 1):
 * - anchor: {vector, gamets} after the last evaluation; vectorAt() fades it linearly for silence since;
 * - interactions: evaluation count shrinking the reaction multiplier;
 * - combat_offsets: combat-induced changes not yet recovered by warm exchanges;
 * - evidence: explicit label records (Transactional, Foe, Enthralled, diary labels) with game_time;
 * - attitude_streaks: consecutive diary confirmations of relational attitudes (2 required);
 * - reflections: last 2 private reflections sent as context and used for repeat-damping;
 * - recent: last 8 spoken lines for combat context;
 * - cursor: {event, diary} cursors;
 * - start: backfill start cursor preserved for recalculations.
 */
declare(strict_types=1);

namespace Synth\Managers\SentimentManager;

final class SentimentEngine
{
    public const VERSION = 1;

    private const RECENT_LINES = 8;
    private const REFLECTIONS = 2;
    private const REPEAT_WINDOW_GAMETS = SentimentRules::GAMETS_PER_DAY;
    private const MAX_ENTHRALLED = 4;
    private const ATTITUDE_CONFIRMATIONS = 2;
    private const MAX_TEXT = 4000;

    public int $evaluations = 0;

    private readonly SentimentParameters $parameters;

    public function __construct(private readonly SentimentEvaluator $evaluator, ?SentimentParameters $parameters = null)
    {
        $this->parameters = $parameters ?? new SentimentParameters();
    }

    /**
     * Initial state for a pair never evaluated before, optionally starting after a backfill cursor.
     *
     * @param array{id: int, gamets: int, gametm?: int}|null $start
     * @return array<string, mixed>
     */
    public static function initialState(?array $start = null): array
    {
        $cursor = $start === null
            ? ['id' => 0, 'gamets' => 0, 'gametm' => 0]
            : ['id' => (int) $start['id'], 'gamets' => (int) $start['gamets'], 'gametm' => (int) ($start['gametm'] ?? 0)];

        return [
            'version' => self::VERSION,
            'anchor' => null,
            'interactions' => 0,
            'combat_offsets' => [],
            'evidence' => [],
            'attitude_streaks' => [],
            'reflections' => [],
            'recent' => [],
            'cursor' => [
                'event' => $cursor,
                'diary' => ['id' => 0, 'gamets' => $cursor['gamets'], 'gametm' => $cursor['gametm']],
            ],
            'start' => $start === null ? null : $cursor,
        ];
    }

    /**
     * Returns the vector at $gamets (anchor faded for silence since), or the zero vector.
     *
     * @param array<string, mixed> $state
     * @return array<string, int>
     */
    public static function vectorAt(array $state, int $gamets, ?SentimentParameters $parameters = null): array
    {
        $anchor = $state['anchor'] ?? null;
        if (!is_array($anchor)) {
            return SentimentClassifier::zeroVector();
        }

        return SentimentRules::decay(
            array_map('intval', $anchor['vector']),
            $gamets - (int) $anchor['gamets'],
            ($parameters ?? new SentimentParameters())->fadeGamets
        );
    }

    /**
     * Returns classified labels of $state at ($gamets, $gametm).
     *
     * @param array<string, mixed> $state
     * @return list<array<string, mixed>>
     */
    public static function labelsAt(array $state, int $gamets, int $gametm = 0, ?SentimentParameters $parameters = null): array
    {
        $parameters ??= new SentimentParameters();

        return $parameters->classifier()->classify(
            self::vectorAt($state, $gamets, $parameters),
            $state['evidence'] ?? [],
            ['gamets' => $gamets, 'gametm' => $gametm]
        );
    }

    /**
     * Applies one item from SentimentSources::items() and advances its cursor.
     *
     * @param array<string, mixed> $state
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    public function apply(array $state, array $item, string $npc, string $player): array
    {
        $state = match ($item['kind']) {
            'chain' => $this->chain($state, $item, $npc, $player),
            'reflection' => $this->reflection($state, $item, $npc, $player),
            'combat' => $this->combat($state, $item, $npc, $player),
            'transfer' => $this->transfer($state, $item),
            default => $state,
        };
        $cursor = $item['cursor'];
        $state['cursor'][$cursor['type']] = [
            'id' => (int) $cursor['id'],
            'gamets' => (int) $cursor['gamets'],
            'gametm' => (int) ($cursor['gametm'] ?? 0),
        ];

        return $state;
    }

    /**
     * @param array<string, mixed> $state
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private function chain(array $state, array $item, string $npc, string $player): array
    {
        foreach ($item['lines'] as $line) {
            $state['recent'][] = sprintf('%s -> %s: "%s"', $line['speaker'], $line['listener'], self::clip($line['text'], 400));
        }
        $state['recent'] = array_slice($state['recent'], -self::RECENT_LINES);
        $input = SentimentSources::chainInput($item);
        if ($input === null) {
            return $state;
        }
        $history = array_map(static fn (array $line): array => ['text' => self::clip($line['text'], 600)] + $line, $input['history']);
        $text = self::clip($input['text'], self::MAX_TEXT);
        $build = static fn (array $history, string $text): array => SentimentQuestions::dialogueState(
            $npc,
            $player,
            $text,
            $input['context'],
            $history,
            $input['mood'],
            $input['intensity']
        );
        $answers = $this->evaluator->ask(
            $build($history, $text),
            SentimentQuestions::dialogueQuestions(),
            static function () use (&$history, &$text, $build): ?array {
                if ($history !== []) {
                    array_shift($history);
                } elseif (mb_strlen($text) > 200) {
                    $text = mb_substr($text, 0, (int) (mb_strlen($text) * 0.7)) . '…';
                } else {
                    return null;
                }

                return $build($history, $text);
            }
        );
        $scores = SentimentQuestions::scoresFrom($answers);
        $time = ['gamets' => (int) $item['gamets'], 'gametm' => (int) ($item['gametm'] ?? 0)];
        $before = self::vectorAt($state, (int) $item['gamets'], $this->parameters);
        $applied = SentimentRules::applyScores($before, $scores, $this->multiplier($state));
        $recovered = SentimentRules::recoverCombat($before, $applied['after'], $state['combat_offsets'], $scores, $this->parameters->combatRecovery);
        foreach (SentimentQuestions::presentLabels($answers, 'dialogue', SentimentQuestions::DIALOGUE_EVIDENCE_LABELS) as $label) {
            $state = $this->addEvidence($state, $label, $text, 'dialogue', $time);
        }
        $state['combat_offsets'] = $recovered['offsets'];

        return $this->settle($state, $recovered['after'], (int) $item['gamets']);
    }

    /**
     * @param array<string, mixed> $state
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private function reflection(array $state, array $item, string $npc, string $player): array
    {
        $text = self::clip((string) $item['text'], self::MAX_TEXT);
        $previous = array_map(
            static fn (array $entry): array => ['speaker' => $npc, 'listener' => $player, 'text' => self::clip((string) $entry['text'], 1500)],
            $state['reflections']
        );
        $thought = (bool) ($item['thought'] ?? false);
        $build = static fn (array $previous, string $text): array => SentimentQuestions::diaryState($npc, $player, $text, $previous, $thought);
        $answers = $this->evaluator->ask(
            $build($previous, $text),
            SentimentQuestions::diaryQuestions(),
            static function () use (&$previous, &$text, $build): ?array {
                if ($previous !== []) {
                    array_shift($previous);
                } elseif (mb_strlen($text) > 200) {
                    $text = mb_substr($text, 0, (int) (mb_strlen($text) * 0.7)) . '…';
                } else {
                    return null;
                }

                return $build($previous, $text);
            }
        );
        $scores = SentimentQuestions::scoresFrom($answers);
        $last = $state['reflections'] === [] ? null : $state['reflections'][array_key_last($state['reflections'])];
        $factor = $last !== null && (int) $item['gamets'] - (int) $last['gamets'] < self::REPEAT_WINDOW_GAMETS
            ? $this->parameters->repeatedDiaryFactor
            : 1.0;
        $before = self::vectorAt($state, (int) $item['gamets'], $this->parameters);
        $applied = SentimentRules::applyScores($before, $scores, $this->multiplier($state), $factor);
        $recovered = SentimentRules::recoverCombat($before, $applied['after'], $state['combat_offsets'], $scores, $this->parameters->combatRecovery);
        $state['combat_offsets'] = $recovered['offsets'];

        $time = ['gamets' => (int) $item['gamets'], 'gametm' => (int) ($item['gametm'] ?? 0)];
        $present = SentimentQuestions::presentLabels($answers, 'diary', SentimentQuestions::DIARY_EVIDENCE_LABELS);
        foreach ($present as $label) {
            if (SentimentClassifier::LABEL_METADATA[$label]['category'] === 'RelationalAttitude') {
                $state['attitude_streaks'][$label] = (int) ($state['attitude_streaks'][$label] ?? 0) + 1;
                if ($label !== 'Enthralled' && $state['attitude_streaks'][$label] < self::ATTITUDE_CONFIRMATIONS) {
                    continue;
                }
            }
            $state = $this->addEvidence($state, $label, $text, $thought ? 'thought' : 'diary', $time);
        }
        foreach (array_keys($state['attitude_streaks']) as $label) {
            if (!in_array($label, $present, true)) {
                unset($state['attitude_streaks'][$label]);
            }
        }
        $state['reflections'][] = ['text' => $text, 'gamets' => (int) $item['gamets']];
        $state['reflections'] = array_slice($state['reflections'], -self::REFLECTIONS);

        return $this->settle($state, $recovered['after'], (int) $item['gamets']);
    }

    /**
     * @param array<string, mixed> $state
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private function combat(array $state, array $item, string $npc, string $player): array
    {
        $before = $state['recent'];
        $answers = $this->evaluator->ask(
            SentimentQuestions::combatState($npc, $player, $before),
            SentimentQuestions::combatQuestions(),
            static function () use (&$before, $npc, $player): ?array {
                if ($before === []) {
                    return null;
                }
                array_shift($before);

                return SentimentQuestions::combatState($npc, $player, $before);
            }
        );
        $friendly = SentimentQuestions::friendlyFrom($answers);
        $vector = self::vectorAt($state, (int) $item['gamets'], $this->parameters);
        $applied = SentimentRules::applyCombat($vector, $state['combat_offsets'], (int) $state['interactions'], $friendly, $this->parameters);
        $state['combat_offsets'] = $applied['offsets'];
        if (!$friendly) {
            $state = $this->addEvidence(
                $state,
                'Foe',
                sprintf('Recorded npc.action combat_start event #%d identifies %s as attacking %s.', (int) $item['id'], $npc, $player),
                null,
                ['gamets' => (int) $item['gamets'], 'gametm' => (int) ($item['gametm'] ?? 0)]
            );
        }
        // Combat start does not increment the interaction count (multiplier stays unchanged).
        $state['anchor'] = ['vector' => $applied['after'], 'gamets' => (int) $item['gamets']];
        $this->evaluations++;

        return $state;
    }

    /**
     * @param array<string, mixed> $state
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private function transfer(array $state, array $item): array
    {
        return $this->addEvidence(
            $state,
            'Transactional',
            (string) $item['evidence'],
            null,
            ['gamets' => (int) $item['gamets'], 'gametm' => (int) ($item['gametm'] ?? 0)]
        );
    }

    /**
     * @param array<string, mixed> $state
     */
    private function multiplier(array $state): float
    {
        return SentimentRules::multiplier((int) $state['interactions'], $this->parameters->reactionStrength, $this->parameters->minimumReaction);
    }

    /**
     * @param array<string, mixed> $state
     * @param array<string, int> $vector
     * @return array<string, mixed>
     */
    private function settle(array $state, array $vector, int $gamets): array
    {
        $state['anchor'] = ['vector' => $vector, 'gamets' => $gamets];
        $state['interactions'] = (int) $state['interactions'] + 1;
        $this->evaluations++;

        return $state;
    }

    /**
     * @param array<string, mixed> $state
     * @param array{gamets: int, gametm: int} $time
     * @return array<string, mixed>
     */
    private function addEvidence(array $state, string $label, string $text, ?string $origin, array $time): array
    {
        $record = [
            'type' => $label,
            'source' => $label === 'Transactional' ? 'History' : SentimentClassifier::LABEL_METADATA[$label]['sources'][0],
            'evidence' => self::clip($text, 500),
            'game_time' => $time,
        ] + ($origin === null ? [] : ['origin' => $origin === 'thought' ? 'diary' : $origin]);

        if ($label === 'Enthralled') {
            $state['evidence'][] = $record;
            $enthralled = array_keys(array_filter($state['evidence'], static fn (array $entry): bool => $entry['type'] === 'Enthralled'));
            foreach (array_slice($enthralled, 0, max(0, count($enthralled) - self::MAX_ENTHRALLED)) as $index) {
                unset($state['evidence'][$index]);
            }
            $state['evidence'] = array_values($state['evidence']);

            return $state;
        }
        foreach ($state['evidence'] as $index => $entry) {
            if ($entry['type'] === $label) {
                $state['evidence'][$index]['game_time'] = $time;

                return $state;
            }
        }
        $state['evidence'][] = $record;

        return $state;
    }

    private static function clip(string $text, int $length): string
    {
        return mb_strlen($text) <= $length ? $text : mb_substr($text, 0, $length - 1) . '…';
    }
}
