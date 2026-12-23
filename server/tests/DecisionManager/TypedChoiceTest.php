<?php

declare(strict_types=1);

namespace Synth\Tests\DecisionManager;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Synth\Managers\DecisionManager\ChoiceQuestion;
use Synth\Managers\DecisionManager\ChoiceResult;
use Synth\Managers\DecisionManager\TypedChoice;

// The decision service without a provider: both lanes are closures the tests replace.
final class TypedChoiceTest extends TestCase
{
    private const UTTERANCE = 'Codsworth, wait right here for me.';

    /** @param array<string, mixed> $patch */
    private static function question(array $patch = []): ChoiceQuestion
    {
        return new ChoiceQuestion(...($patch + [
            'purpose' => 'test.pick',
            'instruction' => 'Pick the option.',
            'context' => ['player_utterance' => self::UTTERANCE],
            'options' => [['id' => 'alpha', 'description' => 'Alpha.'], ['id' => 'beta', 'description' => 'Beta.']],
            'fallback' => 'alpha',
        ]));
    }

    /** The SYNTH Jev shape: action codes plus Talk, abstain as none, no-policy fallback, Jev confidence floor. */
    private static function jevQuestion(int $timeoutMs = 350, float $floor = 0.8): ChoiceQuestion
    {
        return new ChoiceQuestion(
            purpose: 'action.jev',
            instruction: 'Choose the single action.',
            context: ['player_utterance' => self::UTTERANCE, 'responder' => 'Codsworth'],
            options: [['id' => 'WaitHere', 'description' => 'Wait.'], ['id' => 'Talk', 'description' => 'Talk.']],
            fallback: ChoiceQuestion::NO_POLICY,
            allowNone: true,
            timeoutMs: $timeoutMs,
            confidenceFloor: $floor,
            maxOptions: ChoiceQuestion::EXTENDED_MAX_OPTIONS,
            floorMode: ChoiceQuestion::FLOOR_JEV_CONFIDENCE,
            minTimeoutMs: ChoiceQuestion::LEGACY_MIN_TIMEOUT_MS,
            questionId: 'action',
            noneKey: 'abstain',
            noneDescription: 'Ambiguous.',
        );
    }

    private static function jevReply(string $choice, mixed $confidence): array
    {
        return ['answers' => ['action' => ['type' => 'choice', 'choice' => $choice, 'confidence' => $confidence]]];
    }

    private static function chat(string $reply): TypedChoice
    {
        return new TypedChoice(complete: static fn (array $messages): string => $reply);
    }

    public function testChatWeightsChooseTheTopOption(): void
    {
        $result = self::chat('{"o1": 10, "o2": 90}')->choose(self::question());
        $this->assertSame('beta', $result->chosen);
        $this->assertSame(ChoiceResult::SOURCE_MODEL, $result->source);
        $this->assertNull($result->reason);
        $this->assertEqualsWithDelta(0.9, $result->probabilityOf('beta'), 1e-9);
    }

    public function testSingleOptionNeverAsks(): void
    {
        $service = new TypedChoice(complete: static fn (): string => throw new \LogicException('asked'));
        $result = $service->choose(self::question(['options' => [['id' => 'alpha', 'description' => 'Alpha.']]]));
        $this->assertSame([ChoiceResult::SOURCE_FALLBACK, ChoiceResult::REASON_SINGLE_OPTION, 'alpha'],
            [$result->source, $result->reason, $result->chosen]);
    }

    public function testDisabledAndNoConnectorUseTheFallback(): void
    {
        $never = static fn (): string => throw new \LogicException('asked');
        $this->assertSame(ChoiceResult::REASON_DISABLED, (new TypedChoice(complete: $never, enabled: false))->choose(self::question())->reason);
        $this->assertSame(ChoiceResult::REASON_NO_CONNECTOR, (new TypedChoice())->choose(self::question())->reason);
    }

    public function testTimeoutFromTheLaneAndFromALateAnswer(): void
    {
        $thrown = new TypedChoice(complete: static fn (): string => throw new RuntimeException('timeout'));
        $this->assertSame(ChoiceResult::REASON_TIMEOUT, $thrown->choose(self::question())->reason);
        $late = new TypedChoice(complete: static function (): string {
            usleep(260000);
            return '{"o1": 0, "o2": 100}';
        });
        $result = $late->choose(self::question(['timeoutMs' => 200]));
        $this->assertSame([ChoiceResult::REASON_TIMEOUT, 'alpha'], [$result->reason, $result->chosen]);
    }

    public function testCancelledBeforeAndDuringTheCall(): void
    {
        $asked = 0;
        $service = new TypedChoice(complete: static function () use (&$asked): string {
            $asked++;
            return '{"o1": 0, "o2": 100}';
        });
        $this->assertSame(ChoiceResult::REASON_CANCELLED, $service->choose(self::question(['cancelWhen' => static fn (): bool => true]))->reason);
        $this->assertSame(0, $asked, 'a question abandoned before it is asked opens no connection');
        $stop = false;
        $failing = new TypedChoice(complete: static function () use (&$stop): string {
            $stop = true;
            throw new RuntimeException('transport');
        });
        $this->assertSame(ChoiceResult::REASON_CANCELLED,
            $failing->choose(self::question(['cancelWhen' => static function () use (&$stop): bool { return $stop; }]))->reason);
    }

    public function testCallFailedKeepsOnlyAFixedDetail(): void
    {
        $known = new TypedChoice(complete: static fn (): string => throw new RuntimeException('http_error'));
        $result = $known->choose(self::question());
        $this->assertSame([ChoiceResult::REASON_CALL_FAILED, 'http_error'], [$result->reason, $result->detail]);
        $leaky = new TypedChoice(complete: static fn (): string => throw new RuntimeException('Bearer sk-or-secret rejected'));
        $result = $leaky->choose(self::question());
        $this->assertSame([ChoiceResult::REASON_CALL_FAILED, 'error'], [$result->reason, $result->detail]);
    }

    public function testInvalidAnswersUseTheFallback(): void
    {
        foreach (['', 'beta', '[]', '{"o1": 50}', '{"o1": 50, "o2": 50, "o3": 1}', '{"o1": 0, "o2": 0}',
            '{"o1": 101, "o2": 0}', '{"o1": 1.5, "o2": 2}', '{"o1": "9", "o2": 1}'] as $reply) {
            $result = self::chat($reply)->choose(self::question());
            $this->assertSame([ChoiceResult::REASON_INVALID_ANSWER, 'alpha'], [$result->reason, $result->chosen], $reply);
        }
    }

    public function testLowConfidenceAndTiesUseTheFallback(): void
    {
        $this->assertSame(ChoiceResult::REASON_LOW_CONFIDENCE, self::chat('{"o1": 50, "o2": 50}')->choose(self::question(['fallback' => 'beta']))->reason);
        $this->assertSame(ChoiceResult::REASON_LOW_CONFIDENCE,
            self::chat('{"o1": 30, "o2": 70}')->choose(self::question(['confidenceFloor' => 0.8]))->reason);
    }

    public function testStrictJevParsingAndAbstainMapsToNone(): void
    {
        $cases = [
            'selected' => [self::jevReply('WaitHere', 0.95), 'WaitHere', null],
            'abstain is none' => [self::jevReply('abstain', 0.99), ChoiceQuestion::NONE, null],
            'unoffered choice' => [self::jevReply('RunShell', 0.99), ChoiceQuestion::NONE, ChoiceResult::REASON_INVALID_ANSWER],
            'confidence above 1' => [self::jevReply('WaitHere', 1.01), ChoiceQuestion::NONE, ChoiceResult::REASON_INVALID_ANSWER],
            'confidence below 0' => [self::jevReply('WaitHere', -0.1), ChoiceQuestion::NONE, ChoiceResult::REASON_INVALID_ANSWER],
            'confidence as text' => [self::jevReply('WaitHere', '0.95'), ChoiceQuestion::NONE, ChoiceResult::REASON_INVALID_ANSWER],
            'wrong answer type' => [['answers' => ['action' => ['type' => 'text', 'choice' => 'WaitHere', 'confidence' => 0.9]]], ChoiceQuestion::NONE, ChoiceResult::REASON_INVALID_ANSWER],
            'other question id' => [['answers' => ['q1' => ['type' => 'choice', 'choice' => 'WaitHere', 'confidence' => 0.9]]], ChoiceQuestion::NONE, ChoiceResult::REASON_INVALID_ANSWER],
            'malformed answers' => [['answers' => 'invalid'], ChoiceQuestion::NONE, ChoiceResult::REASON_INVALID_ANSWER],
        ];
        foreach ($cases as $name => [$reply, $chosen, $reason]) {
            $result = (new TypedChoice(decide: static fn (): array => $reply))->choose(self::jevQuestion());
            $this->assertSame([$chosen, $reason], [$result->chosen, $result->reason], $name);
        }
    }

    public function testJevConfidenceFloorOfPointEightIsKept(): void
    {
        foreach ([[0.8, 'WaitHere', null], [0.79, ChoiceQuestion::NONE, ChoiceResult::REASON_LOW_CONFIDENCE],
            [1, 'WaitHere', null]] as [$confidence, $chosen, $reason]) {
            $result = (new TypedChoice(decide: static fn (): array => self::jevReply('WaitHere', $confidence)))->choose(self::jevQuestion());
            $this->assertSame([$chosen, $reason], [$result->chosen, $result->reason], (string) $confidence);
            $this->assertSame((float) $confidence, $result->confidence);
        }
        // The service floor does not replace the question's: SYNTH's 0.8 holds against chevo's 0.5 default.
        $this->assertSame(0.5, TypedChoice::CONFIDENCE_FLOOR);
    }

    public function testFiftyMillisecondJevBudgetIsHonoured(): void
    {
        $limits = [];
        $fast = new TypedChoice(decide: static function (ChoiceQuestion $question, int $limitMs) use (&$limits): array {
            $limits[] = $limitMs;
            return self::jevReply('WaitHere', 0.99);
        });
        $this->assertSame('WaitHere', $fast->choose(self::jevQuestion(50))->chosen);
        $this->assertSame([50], $limits);
        $slow = new TypedChoice(decide: static function (): array {
            usleep(65000);
            return self::jevReply('WaitHere', 0.99);
        });
        $this->assertSame(ChoiceResult::REASON_TIMEOUT, $slow->choose(self::jevQuestion(50))->reason);
    }

    public function testJevProbabilityModeNeedsProbabilities(): void
    {
        $question = new ChoiceQuestion(purpose: 'test.jev', instruction: 'Pick.', context: ['a' => 1],
            options: [['id' => 'alpha', 'description' => 'Alpha.'], ['id' => 'beta', 'description' => 'Beta.']], fallback: 'alpha');
        $without = (new TypedChoice(decide: static fn (): array => ['answers' => ['q1' => ['type' => 'choice', 'choice' => 'beta', 'confidence' => 0.9]]]))->choose($question);
        $this->assertSame(ChoiceResult::REASON_INVALID_ANSWER, $without->reason);
        $with = (new TypedChoice(decide: static fn (): array => ['answers' => ['q1' => ['type' => 'choice', 'choice' => 'beta',
            'confidence' => 0.9, 'probabilities' => ['alpha' => 0.1, 'beta' => 0.9]]]]))->choose($question);
        $this->assertSame(['beta', null], [$with->chosen, $with->reason]);
    }

    public function testClosedChatPickKeepsTheRawAnswerForTheCaller(): void
    {
        $question = self::question([
            'allowNone' => true,
            'floorMode' => ChoiceQuestion::FLOOR_NONE,
            'chatMessages' => [['role' => 'system', 'content' => 'Answer {"action": ...}']],
            'readChatAnswer' => static fn (string $text): ?string => json_decode($text, true)['action'] ?? null,
        ]);
        $result = self::chat('{"action":"beta","arguments":{"x":"1"}}')->choose($question);
        $this->assertSame(['beta', null, '{"action":"beta","arguments":{"x":"1"}}'], [$result->chosen, $result->reason, $result->answer]);
        $this->assertSame(ChoiceResult::REASON_INVALID_ANSWER, self::chat('{"action":"gamma"}')->choose($question)->reason);
    }

    public function testRequestLogRowHasPurposeIdsChoiceReasonAndTimingButNoUtterance(): void
    {
        $recorder = new RecordingRecorder();
        $service = new TypedChoice(decide: static fn (): array => self::jevReply('WaitHere', 0.95), recorder: $recorder, model: 'typesafe/jev-1.13', connectorId: 7);
        $service->choose(self::jevQuestion());
        $this->assertCount(1, $recorder->begun);
        $row = $recorder->begun[0];
        $this->assertSame('decision.action.jev', $row['purpose']);
        $this->assertSame(['fast', 'jev_decisions', 'typesafe/jev-1.13', 7], [$row['call_kind'], $row['driver'], $row['model'], $row['connector_id']]);
        $this->assertSame(['WaitHere', 'Talk', 'none'], $row['request']['options']);
        $this->assertSame(['WaitHere', 'model', null], [$row['request']['chosen'], $row['request']['source'], $row['request']['reason']]);
        $this->assertIsInt($row['request']['duration_ms']);
        $stored = json_encode([$recorder->begun, $recorder->ended]);
        $this->assertStringNotContainsString('wait right here', $stored);
        $this->assertStringNotContainsString('Codsworth', $stored);
        $this->assertSame('completed', $recorder->ended[0]['status']);
        $failed = new RecordingRecorder();
        (new TypedChoice(decide: static fn (): array => throw new RuntimeException('http_error'), recorder: $failed))->choose(self::jevQuestion());
        $this->assertSame(['failed', 'http_error'], [$failed->ended[0]['status'], $failed->ended[0]['error_message']]);
    }
}
