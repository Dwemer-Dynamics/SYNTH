<?php

declare(strict_types=1);

namespace Synth\Tests\CharacterManager;

use PHPUnit\Framework\TestCase;
use Synth\Managers\CharacterManager\SpeechExpression;

final class SpeechExpressionTest extends TestCase
{
    public function testSynonymsResolveToCanonicalExpression(): void
    {
        $expected = [
            'happy' => 'DialogueHappy',
            'Playful' => 'DialogueHappy',
            'sarcastic' => 'DialogueHappy',
            'worried' => 'DialogueFear',
            'furious' => 'DialogueAnger',
            'heartbroken' => 'DialogueSad',
            'shocked' => 'DialogueSurprise',
            'suspicious' => 'DialoguePuzzled',
            'contemptuous' => 'DialogueDisgusted',
            'calm' => 'MoodNeutral',
            'matter-of-fact' => 'MoodNeutral',
            'aroused' => 'DialogueHappy',
        ];
        foreach ($expected as $mood => $name) {
            self::assertSame($name, SpeechExpression::resolve($mood, 'medium')['name'] ?? null, $mood);
        }
    }

    public function testIntensityWordsAndNumbersSetStrength(): void
    {
        self::assertSame(
            ['name' => 'DialogueAnger', 'emotion' => 'angry', 'intensity' => 1.0, 'strength' => 1.0, 'clear_on_end' => true],
            SpeechExpression::resolve('angry', 'strong')
        );
        self::assertSame(0.33, SpeechExpression::resolve('angry', 'slight')['intensity']);
        self::assertSame(0.66, SpeechExpression::resolve('angry', '')['intensity']);
        self::assertSame(0.8, SpeechExpression::resolve('angry', '0.8')['intensity']);
        self::assertSame(0.7, SpeechExpression::resolve('angry', '7/10')['intensity']);
        self::assertSame(0.45, SpeechExpression::resolve('angry', '45%')['intensity']);
    }

    public function testMoodModifiersAndSlyCaps(): void
    {
        self::assertSame(['DialogueAnger', 0.33], self::nameAndIntensity('slightly annoyed', ''));
        self::assertSame(['DialogueFear', 1.0], self::nameAndIntensity('very worried', ''));
        self::assertSame(['DialogueHappy', 0.33], self::nameAndIntensity('sarcastic', 'strong'));
        self::assertSame(['DialogueHappy', 0.66], self::nameAndIntensity('smug', 'strong'));
    }

    public function testGameNamesAndUnknownMoods(): void
    {
        self::assertSame(['CombatShout', 0.66], self::nameAndIntensity('combatshout', ''));
        self::assertNull(SpeechExpression::resolve('purple', 'strong'));
        self::assertNull(SpeechExpression::resolve('', 'strong'));
        self::assertNull(SpeechExpression::resolve(null));
    }

    /**
     * @return array{0: string|null, 1: float|null}
     */
    private static function nameAndIntensity(string $mood, string $intensity): array
    {
        $expression = SpeechExpression::resolve($mood, $intensity);

        return [$expression['name'] ?? null, $expression['intensity'] ?? null];
    }
}
