<?php

declare(strict_types=1);

namespace Synth\Tests\DecisionManager;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Synth\Managers\DecisionManager\ChoiceQuestion;

// A question that cannot be asked is refused when it is created, before any model call.
final class ChoiceQuestionTest extends TestCase
{
    /** @return array<string, mixed> Named arguments of a valid question. */
    private static function valid(): array
    {
        return [
            'purpose' => 'action.jev',
            'instruction' => 'Choose the action.',
            'context' => ['line' => 'wait here'],
            'options' => [['id' => 'WaitHere', 'description' => 'Wait.'], ['id' => 'Talk', 'description' => 'Talk.']],
            'fallback' => 'Talk',
        ];
    }

    public function testValidQuestionKeepsOptionsAndIds(): void
    {
        $question = new ChoiceQuestion(...(['allowNone' => true, 'fallback' => ChoiceQuestion::NO_POLICY] + self::valid()));
        $this->assertSame(['WaitHere', 'Talk', 'none'], $question->ids());
        $this->assertSame('{"line":"wait here"}', $question->contextJson);
        $this->assertSame(ChoiceQuestion::FLOOR_PROBABILITY, $question->floorMode);
        $this->assertSame(ChoiceQuestion::MIN_TIMEOUT_MS, $question->minTimeoutMs);
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function invalid(): array
    {
        $many = [];
        for ($i = 1; $i <= 13; $i++) {
            $many[] = ['id' => "o{$i}", 'description' => "Option {$i}."];
        }
        $messages = [['role' => 'system', 'content' => 'x']];

        return [
            'purpose not dotted lowercase' => [['purpose' => 'Action Jev']],
            'empty instruction' => [['instruction' => '  ']],
            'no options' => [['options' => []]],
            'too many options' => [['options' => $many, 'fallback' => 'o1']],
            'duplicate id' => [['options' => [['id' => 'a', 'description' => 'A.'], ['id' => 'a', 'description' => 'B.']], 'fallback' => 'a']],
            'reserved id' => [['options' => [['id' => 'none', 'description' => 'A.']], 'fallback' => 'none']],
            'id equal to the none key' => [['options' => [['id' => 'abstain', 'description' => 'A.']], 'fallback' => 'abstain', 'noneKey' => 'abstain']],
            'control character in id' => [['options' => [['id' => "a\nb", 'description' => 'A.']], 'fallback' => "a\nb"]],
            'empty description' => [['options' => [['id' => 'a', 'description' => '']], 'fallback' => 'a']],
            'multi-line description' => [['options' => [['id' => 'a', 'description' => "A\nB"]], 'fallback' => 'a']],
            'unknown fallback' => [['fallback' => 'Follow']],
            'none fallback without allowNone' => [['fallback' => ChoiceQuestion::NONE]],
            'timeout below the default minimum' => [['timeoutMs' => 199]],
            'timeout below the legacy minimum' => [['timeoutMs' => 49, 'minTimeoutMs' => ChoiceQuestion::LEGACY_MIN_TIMEOUT_MS]],
            'minimum below 50 ms' => [['minTimeoutMs' => 40]],
            'timeout above the maximum' => [['timeoutMs' => 10001]],
            'floor above 1' => [['confidenceFloor' => 1.5]],
            'unknown floor mode' => [['floorMode' => 'top']],
            'no floor without own prompt' => [['floorMode' => ChoiceQuestion::FLOOR_NONE]],
            'own prompt without reader' => [['chatMessages' => $messages]],
            'reader without own prompt' => [['readChatAnswer' => static fn (string $text): ?string => null]],
            'empty own prompt' => [['chatMessages' => [], 'readChatAnswer' => static fn (string $text): ?string => null]],
            'context that is not JSON' => [['context' => ['x' => NAN]]],
            'bad question id' => [['questionId' => 'q 1']],
            'max options above the extended limit' => [['maxOptions' => ChoiceQuestion::EXTENDED_MAX_OPTIONS + 1]],
        ];
    }

    /** @param array<string, mixed> $patch */
    #[DataProvider('invalid')]
    public function testMalformedQuestionThrows(array $patch): void
    {
        $this->expectException(InvalidArgumentException::class);
        new ChoiceQuestion(...($patch + self::valid()));
    }

    public function testLegacyMinimumAcceptsFiftyMilliseconds(): void
    {
        $question = new ChoiceQuestion(...(['timeoutMs' => 50, 'minTimeoutMs' => ChoiceQuestion::LEGACY_MIN_TIMEOUT_MS] + self::valid()));
        $this->assertSame(50, $question->timeoutMs);
    }

    public function testExtendedQuestionTakesTheWholeFalloutCatalogue(): void
    {
        $options = [];
        for ($i = 1; $i <= 37; $i++) {
            $options[] = ['id' => "Code{$i}", 'description' => "Action {$i}."];
        }
        $question = new ChoiceQuestion(...(['options' => $options, 'fallback' => 'Code1',
            'maxOptions' => ChoiceQuestion::EXTENDED_MAX_OPTIONS] + self::valid()));
        $this->assertCount(37, $question->options);
    }
}
