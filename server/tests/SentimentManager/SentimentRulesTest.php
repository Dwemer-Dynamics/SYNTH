<?php

/**
 * Pure unit tests for SentimentRules, SentimentClassifier, SentimentParameters,
 * SentimentQuestions, SentimentSources, SentimentManager::formatPrompt, and SentimentReport::html.
 * Requires no database and no network calls.
 */
declare(strict_types=1);

namespace Synth\Tests\SentimentManager;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Synth\Managers\SentimentManager\SentimentClassifier;
use Synth\Managers\SentimentManager\SentimentManager;
use Synth\Managers\SentimentManager\SentimentParameters;
use Synth\Managers\SentimentManager\SentimentQuestions;
use Synth\Managers\SentimentManager\SentimentReport;
use Synth\Managers\SentimentManager\SentimentRules;
use Synth\Managers\SentimentManager\SentimentSources;

final class SentimentRulesTest extends TestCase
{
    private const DAY = SentimentRules::GAMETS_PER_DAY;

    public function testScoresUseShrinkingMultiplierAndClamp(): void
    {
        self::assertSame(4.0, SentimentRules::multiplier(0));
        self::assertSame(2.0, SentimentRules::multiplier(3));
        self::assertSame(0.9, SentimentRules::multiplier(400));

        $scores = array_fill_keys(SentimentClassifier::DIMENSIONS, 2.0);
        $scores['Trust'] = 4.0;
        $scores['Fear'] = 0.0;
        $applied = SentimentRules::applyScores(SentimentClassifier::zeroVector(), $scores, 4.0);
        self::assertSame(8, $applied['after']['Trust']);
        self::assertSame(0, $applied['after']['Fear']);
        self::assertSame(0, $applied['deltas']['Fear']);
        self::assertSame(4, SentimentRules::applyScores(SentimentClassifier::zeroVector(), $scores, 4.0, 0.5)['after']['Trust']);
    }

    public function testSilenceDecaysLinearlyOverNinetyFalloutDays(): void
    {
        $vector = ['Love' => 100, 'Fear' => 80] + SentimentClassifier::zeroVector();
        self::assertSame(50, SentimentRules::decay($vector, 45 * self::DAY)['Love']);
        self::assertSame(40, SentimentRules::decay($vector, 45 * self::DAY)['Fear']);
        self::assertSame(0, SentimentRules::decay($vector, 90 * self::DAY)['Love']);
        self::assertSame(99, SentimentRules::decay($vector, self::DAY)['Love']);
        self::assertSame(100, SentimentRules::decay($vector, 1000 * self::DAY, 0)['Love']);
    }

    public function testCombatAndWarmRecovery(): void
    {
        $start = ['Trust' => 50] + SentimentClassifier::zeroVector();
        $combat = SentimentRules::applyCombat($start, [], 0, false);
        self::assertSame(32, $combat['after']['Hate']);
        self::assertSame(18, $combat['after']['Trust']);
        self::assertSame(
            ['Distrust' => 32, 'Resentment' => 32, 'Hate' => 32, 'Contempt' => 32, 'Trust' => -32],
            $combat['offsets']
        );

        $friendly = SentimentRules::applyCombat($start, [], 0, true);
        self::assertSame(32, $friendly['after']['Rivalry']);
        self::assertSame([], $friendly['offsets']);

        $warm = array_fill_keys(SentimentClassifier::DIMENSIONS, 2.0);
        $warm['Trust'] = 3.0;
        $recovered = SentimentRules::recoverCombat($combat['after'], $combat['after'], $combat['offsets'], $warm);
        self::assertSame(25, $recovered['after']['Hate']);
        self::assertSame(25, $recovered['after']['Trust']);

        $cold = SentimentRules::recoverCombat(
            $combat['after'],
            $combat['after'],
            $combat['offsets'],
            array_fill_keys(SentimentClassifier::DIMENSIONS, 2.0)
        );
        self::assertSame(32, $cold['after']['Hate']);
    }

    public function testClassifierLabelsFriendTiersFoeHirerAndEnthralled(): void
    {
        $classifier = new SentimentClassifier();
        self::assertSame([], $classifier->classify(SentimentClassifier::zeroVector()));

        $close = ['Affection' => 80, 'Trust' => 80, 'Loyalty' => 80, 'Gratitude' => 40, 'Love' => 30, 'Respect' => 40] + SentimentClassifier::zeroVector();
        $types = array_column($classifier->classify($close), 'type');
        self::assertContains('Best Friend', $types);
        self::assertNotContains('Friend', $types);
        self::assertNotContains('Close Friend', $types);

        $foe = [['type' => 'Foe', 'source' => 'Behaviour', 'evidence' => 'Attacked in Diamond City.']];
        self::assertSame([], $classifier->classify(SentimentClassifier::zeroVector(), $foe));
        self::assertSame(['Foe'], array_column($classifier->classify(['Hate' => 30] + SentimentClassifier::zeroVector(), $foe), 'type'));

        $hirer = [['type' => 'Hirer', 'source' => 'Context', 'evidence' => 'Hired as caravan guard.', 'strength' => 100, 'game_time' => ['gamets' => 0, 'gametm' => 0]]];
        $at = static fn (int $days): array => $classifier->classify(SentimentClassifier::zeroVector(), $hirer, ['gamets' => $days * self::DAY]);
        self::assertSame('Active Hirer', $at(30)[0]['displayName']);
        self::assertSame('Fading Hirer', $at(100)[0]['displayName']);
        self::assertSame([], $at(200));

        $one = [['type' => 'Enthralled', 'source' => 'Behaviour', 'evidence' => 'First record.', 'origin' => 'dialogue']];
        $submissive = ['Submission' => 30] + SentimentClassifier::zeroVector();
        self::assertSame([], $classifier->classify($submissive, $one));
        self::assertSame(['Enthralled'], array_column($classifier->classify($submissive, [...$one, ...$one]), 'type'));
        self::assertSame(['Foe'], array_column($classifier->classify(['Hate' => 30] + SentimentClassifier::zeroVector(), [...$foe, ...$foe]), 'type'));
    }

    public function testPromptBlockAndFloorSettings(): void
    {
        self::assertNull(SentimentManager::formatPrompt(SentimentClassifier::zeroVector(), [], 'Piper', 'Nate'));

        $vector = ['Trust' => 62, 'Loyalty' => 55, 'Fear' => 10] + SentimentClassifier::zeroVector();
        $block = SentimentManager::formatPrompt($vector, [['type' => 'Ally', 'displayName' => 'Close Ally']], 'Piper', 'Nate');
        self::assertStringContainsString('Close Ally (Ally)', (string) $block);
        self::assertStringContainsString('trust 62/100, loyalty 55/100', (string) $block);
        self::assertStringNotContainsString('fear', (string) $block);

        self::assertStringContainsString('fear 10/100', (string) SentimentManager::formatPrompt($vector, [], 'Piper', 'Nate', 5, 5));
        $one = (string) SentimentManager::formatPrompt($vector, [], 'Piper', 'Nate', 15, 1);
        self::assertStringContainsString('trust 62/100.', $one);
        self::assertStringNotContainsString('loyalty', $one);
        self::assertNull(SentimentManager::formatPrompt($vector, [], 'Piper', 'Nate', 15, 0));
        self::assertStringNotContainsString('/100', (string) SentimentManager::formatPrompt($vector, [['type' => 'Ally', 'displayName' => 'Ally']], 'Piper', 'Nate', 15, 0));
        self::assertStringNotContainsString('love', (string) SentimentManager::formatPrompt($vector, [], 'Piper', 'Nate', 0, 17));
    }

    public function testParametersValidationAndSummary(): void
    {
        $defaults = new SentimentParameters();
        self::assertSame(
            [4.0, 0.9, SentimentRules::SILENCE_DECAY_GAMETS],
            [$defaults->reactionStrength, $defaults->minimumReaction, $defaults->fadeGamets]
        );
        self::assertSame(
            ['reaction_strength' => 4.0, 'min_reaction' => 0.9, 'fade_days' => 90.0, 'prompt_min_feeling' => 15, 'prompt_feelings' => 5],
            $defaults->summary()
        );
        self::assertEqualsWithDelta(1.5, SentimentRules::multiplier(99, 4.0, 1.5), 1e-9);
        $combat = SentimentRules::applyCombat(SentimentClassifier::zeroVector(), [], 0, false, new SentimentParameters(combatStrength: 2.0));
        self::assertSame(16, $combat['after']['Hate']);

        $hirer = new SentimentParameters(hirerFadeGamets: self::DAY);
        $meta = (new ReflectionProperty($hirer->classifier(), 'labelMetadata'))->getValue($hirer->classifier());
        self::assertSame(self::DAY, $meta['Hirer']['decay']['duration'] ?? null);

        $this->expectException(InvalidArgumentException::class);
        new SentimentParameters(reactionStrength: 0.0);
    }

    public function testQuestionsUseFallout4FramingAndParseStrictly(): void
    {
        $dialogue = SentimentQuestions::dialogueState('Piper', 'Nate', 'Watch your back out there.', 'Real in-game dialogue.', [], 'warm', 'medium');
        $diary = SentimentQuestions::diaryState('Piper', 'Nate', 'Nate came through for Diamond City.', [], false);
        $thought = SentimentQuestions::diaryState('Piper', 'Nate', 'I wonder if Nate is alright.', [], true);
        $combat = SentimentQuestions::combatState('Piper', 'Nate', ['Piper -> Nate: "Back off!"']);

        self::assertSame('Fallout 4 (real in-game dialogue)', $dialogue['universe']);
        self::assertSame('Fallout 4 (private NPC diary)', $diary['universe']);
        self::assertSame('Fallout 4 (private NPC inner thought)', $thought['universe']);
        self::assertSame('Fallout 4 (recorded in-game events)', $combat['universe']);

        self::assertCount(17, SentimentQuestions::scoreQuestions());
        self::assertCount(18, SentimentQuestions::dialogueQuestions());
        self::assertCount(31, SentimentQuestions::diaryQuestions());
        self::assertCount(1, SentimentQuestions::combatQuestions());
    }

    public function testSourcesGroupChainsEnforceSettleDelayAndDetectCapsTransfers(): void
    {
        $npc = 7;
        $now = 1_000_000;
        $line = static fn (int $id, int $gamets, string $chain, array $speaker, array $listener, string $text, int $age = 600): array => [
            'id' => $id,
            'event_type' => 'dialogue',
            'gamets' => $gamets,
            'gametm' => 0,
            'recorded_at' => gmdate('Y-m-d H:i:s', $now - $age) . '+00',
            'chain_id' => $chain,
            'characters_present' => [$speaker + ['role' => 'speaker'], $listener + ['role' => 'listener']],
            'payload' => ['text' => $text],
        ];
        $player = ['player' => true];
        $me = ['npc_id' => $npc];
        $sources = new SentimentSources($npc, 'Piper', 'Nate', 'Nate Howard');
        $events = [
            $line(1, 10, 'a', $player, $me, 'Need a hand in Diamond City?'),
            $line(2, 11, 'a', $me, $player, 'Always, Blue.'),
            $line(3, 12, 'a', $me, $player, 'We have a story to break.'),
            [
                'id' => 4,
                'event_type' => 'npc.action',
                'gamets' => 13,
                'gametm' => 0,
                'recorded_at' => '2026-01-01 00:00:00+00',
                'chain_id' => null,
                'characters_present' => [['role' => 'actor', 'player' => true], ['role' => 'target', 'npc_id' => $npc]],
                'payload' => ['action' => 'items_transferred', 'direction' => 'give', 'items' => [['name' => 'Bottle Cap', 'form_id' => '0000000F', 'count' => 50]]],
            ],
            [
                'id' => 5,
                'event_type' => 'npc.action',
                'gamets' => 14,
                'gametm' => 0,
                'recorded_at' => '2026-01-01 00:00:00+00',
                'chain_id' => null,
                'characters_present' => [['role' => 'actor', 'player' => true], ['role' => 'target', 'npc_id' => $npc]],
                'payload' => ['action' => 'items_transferred', 'direction' => 'give', 'items' => [['name' => 'Nuka-Cola', 'form_id' => '0004835D', 'count' => 1]]],
            ],
            $line(6, 20, 'b', $me, $player, 'Still talking.', 30),
        ];
        $diaries = [
            ['id' => 1, 'source' => 'requested', 'gamets' => 15, 'gametm' => 0, 'text' => 'Nate trusted me with the lead today.'],
            ['id' => 2, 'source' => 'requested', 'gamets' => 25, 'gametm' => 0, 'text' => 'Nate again.'],
        ];
        $items = $sources->items($events, $diaries, $now);
        self::assertSame(['chain', 'transfer', 'skip', 'reflection'], array_column($items, 'kind'));
        $input = SentimentSources::chainInput($items[0]);
        self::assertSame("Always, Blue.\nWe have a story to break.", $input['text']);
        self::assertSame(['Need a hand in Diamond City?'], array_column($input['history'], 'text'));
        self::assertStringContainsString('50 Caps from Nate to Piper', $items[1]['evidence']);
        self::assertSame(['type' => 'diary', 'id' => 1, 'gamets' => 15, 'gametm' => 0], $items[3]['cursor']);
        self::assertSame('skip', (new SentimentSources($npc, 'Piper', 'Player', ''))->items([], $diaries, $now)[0]['kind']);
    }

    public function testGenericFalloutPlayerPhrasesAndHtmlEscaping(): void
    {
        $diary = [['id' => 1, 'source' => 'requested', 'gamets' => 15, 'gametm' => 0, 'text' => 'The player helped me; the Sole Survivor shared a stimpak.']];
        $named = (new SentimentSources(7, 'Piper', 'Nora', 'Nora'))->items([], $diary, 0)[0];
        self::assertSame(['reflection', 'Nora helped me; Nora shared a stimpak.'], [$named['kind'], $named['text']]);

        $unknown = (new SentimentSources(7, 'Piper', 'Player', ''))->items([], $diary, 0)[0];
        self::assertSame(['reflection', 'The player helped me; the Sole Survivor shared a stimpak.'], [$unknown['kind'], $unknown['text']]);

        $html = SentimentReport::html([[
            'npc' => 'Piper <script>alert(1)</script>',
            'id' => 7,
            'player' => 'Nora & Friends',
            'vector' => ['Trust' => 42] + SentimentClassifier::zeroVector(),
            'labels' => [['type' => 'Ally', 'displayName' => 'Close Ally']],
            'evaluations' => 1,
            'timeline' => [[
                'time' => 'day 1 08:00',
                'kind' => 'chain',
                'text' => '<b>Hello</b> & welcome',
                'changes' => ['Trust' => 8],
                'labels' => [['type' => 'Ally', 'displayName' => 'Close Ally']],
                'labels_changed' => true,
            ]],
            'stopped' => null,
            'remaining' => 0,
            'remaining_complete' => true,
            'settings' => (new SentimentParameters())->summary(),
        ]], 'Nora & Friends', ['Note <img src=x onerror=alert(1)>']);

        self::assertStringNotContainsString('<script>', $html);
        self::assertStringNotContainsString('<img ', $html);
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        self::assertStringContainsString('&lt;b&gt;Hello&lt;/b&gt; &amp; welcome', $html);
    }

    public function testFadeSinceLastInteraction(): void
    {
        $state = ['anchor' => ['vector' => ['Trust' => 60, 'Fear' => 20] + SentimentClassifier::zeroVector(), 'gamets' => 10 * self::DAY], 'evidence' => []];
        $fade = SentimentReport::fade($state, 40 * self::DAY + intdiv(self::DAY, 2), new SentimentParameters());
        self::assertNotNull($fade);
        self::assertSame(
            [60, 40, '30 days 12 hours', 34, 90.0],
            [$fade['last']['vector']['Trust'], $fade['now']['vector']['Trust'], $fade['elapsed'], $fade['faded_percent'], $fade['fade_days']]
        );
        self::assertSame(0, SentimentReport::fade($state, 5 * self::DAY, new SentimentParameters())['elapsed_gamets'], 'never before the last interaction');
        self::assertSame(100, SentimentReport::fade($state, 500 * self::DAY, new SentimentParameters())['faded_percent']);
        self::assertNull(SentimentReport::fade(['anchor' => null], self::DAY, new SentimentParameters()));
        self::assertSame(
            ['0 hours', '1 day', '2 days 1 hour'],
            [SentimentReport::duration(0), SentimentReport::duration(self::DAY), SentimentReport::duration(2 * self::DAY + intdiv(self::DAY, 24))]
        );

        $kept = SentimentReport::fade($state, 400 * self::DAY, new SentimentParameters(fadeGamets: 0));
        self::assertNotNull($kept);
        self::assertSame([60, 0], [$kept['now']['vector']['Trust'], $kept['faded_percent']]);
        $entry = [
            'npc' => 'Piper Wright',
            'id' => 7,
            'vector' => $kept['now']['vector'],
            'labels' => [],
            'evaluations' => 3,
            'timeline' => [],
            'stopped' => null,
            'settings' => [],
            'fade' => $kept,
        ];
        self::assertStringContainsString('Fade Time is off', SentimentReport::html([$entry], 'Nate', []));
    }
}
