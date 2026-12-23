<?php

declare(strict_types=1);

namespace Synth\Tests\CharacterManager;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Synth\Managers\CharacterManager\BiographyDialogue;
use Synth\Managers\CharacterManager\BiographyGenerator;
use Synth\Managers\CharacterManager\BiographyRewrite;

final class BiographyGeneratorTest extends TestCase
{
    public function testColumnsOfValidatesAndOrdersFields(): void
    {
        self::assertSame(
            ['core', 'npc_static_bio', 'personality', 'occupation', 'speechstyle', 'goals'],
            BiographyRewrite::columnsOf(null)
        );
        self::assertSame(
            ['core', 'goals'],
            BiographyRewrite::columnsOf(['goals', 'core'])
        );
    }

    public function testColumnsOfRejectsEmptyDuplicateOrUnknown(): void
    {
        foreach ([[], ['core', 'core'], ['unknown_field']] as $bad) {
            try {
                BiographyRewrite::columnsOf($bad);
                self::fail('Expected InvalidArgumentException.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testSelectTargetsRespectsOverwriteToggle(): void
    {
        $sheet = ['core' => 'A Diamond City trader.', 'occupation' => ''];
        [$targetsKeep, $skippedKeep] = BiographyRewrite::selectTargets(['core', 'occupation', 'goals'], $sheet, false);
        self::assertSame(['occupation', 'goals'], $targetsKeep);
        self::assertSame(['core'], $skippedKeep);

        [$targetsOverwrite, $skippedOverwrite] = BiographyRewrite::selectTargets(['core', 'occupation'], $sheet, true);
        self::assertSame(['core', 'occupation'], $targetsOverwrite);
        self::assertSame([], $skippedOverwrite);
    }

    public function testBuildMessagesIncludesRequestedContextAndFalloutLore(): void
    {
        $subject = [
            'name' => 'Piper Wright',
            'race' => 'Human',
            'gender' => 'Female',
            'sheet' => ['core' => 'Reporter for Publick Occurrences.'],
        ];
        $messages = BiographyRewrite::buildMessages($subject, ['core', 'goals'], [
            'instructions' => 'Focus on her recent reporting in Goodneighbor.',
            'include_sheet' => true,
            'dialogue' => ['Piper Wright: Keep your eyes open in the market.'],
            'events' => ['Location: Arrived at Goodneighbor.'],
            'memory' => 'She uncovered a lead about missing caravans.',
        ]);

        self::assertCount(2, $messages);
        self::assertStringContainsString('Fallout 4', $messages[0]['content']);
        self::assertStringContainsString('short_description', $messages[0]['content']);
        self::assertStringContainsString('goals', $messages[0]['content']);
        self::assertStringNotContainsString('speech_style', $messages[0]['content']);
        self::assertStringContainsString('Current character sheet', $messages[1]['content']);
        self::assertStringContainsString('Latest recollections', $messages[1]['content']);
        self::assertStringContainsString('Recent dialogue', $messages[1]['content']);
        self::assertStringContainsString('Recent events', $messages[1]['content']);
        self::assertStringContainsString('Goodneighbor', $messages[1]['content']);
    }

    public function testRewritePreviewDoesNotPersistAndReturnsFields(): void
    {
        $writes = 0;
        $subject = [
            'id' => 42,
            'name' => 'Nick Valentine',
            'race' => 'Synth',
            'gender' => 'Male',
            'locked' => false,
            'sheet' => ['core' => 'Existing summary'],
            'extended_data' => ['middle_term_memory' => ['Solved a case in Diamond City.']],
        ];
        $result = BiographyRewrite::run(
            42,
            [
                'fields' => ['core', 'goals'],
                'overwrite' => false,
                'preview_only' => true,
                'include_sheet' => true,
                'include_memory' => true,
                'include_events' => false,
                'include_dialogue' => false,
            ],
            completion: static fn (int $cid, array $msgs): string => "```json\n{\"goals\": \"Track down missing settlers across the Commonwealth.\"}\n```",
            subjectOverride: $subject,
            writer: static function () use (&$writes): bool {
                $writes++;
                return true;
            }
        );

        self::assertSame(0, $writes);
        self::assertFalse($result['applied']);
        self::assertSame(['core'], $result['skipped']);
        self::assertSame(['goals' => 'Track down missing settlers across the Commonwealth.'], $result['fields']);
    }

    public function testRewriteOverwritePersistsChosenFields(): void
    {
        $saved = [];
        $subject = [
            'id' => 7,
            'name' => 'MacCready',
            'race' => 'Human',
            'gender' => 'Male',
            'locked' => false,
            'sheet' => ['core' => 'Old summary'],
            'extended_data' => [],
        ];
        $result = BiographyRewrite::run(
            7,
            [
                'fields' => ['core', 'occupation'],
                'overwrite' => true,
                'preview_only' => false,
                'include_events' => false,
            ],
            completion: static fn (): string => json_encode([
                'short_description' => 'A sharpshooter mercenary working out of Goodneighbor.',
                'occupation' => 'Mercenary sniper',
            ], JSON_THROW_ON_ERROR),
            subjectOverride: $subject,
            writer: static function (int $id, array $fields) use (&$saved): bool {
                $saved = ['id' => $id, 'fields' => $fields];
                return true;
            }
        );

        self::assertTrue($result['applied']);
        self::assertSame(2, $result['fields_updated']);
        self::assertSame(7, $saved['id']);
        self::assertSame('Mercenary sniper', $saved['fields']['occupation']);
    }

    public function testParseRejectsMissingField(): void
    {
        $this->expectException(RuntimeException::class);
        BiographyRewrite::parse('{"short_description":"Only one field"}', ['core', 'goals']);
    }

    public function testNormalizeSelectedEventsAndLatestMemory(): void
    {
        $lines = BiographyDialogue::normalizeSelectedEvents([
            ['label' => 'Combat', 'content' => 'Defeated raiders at Corvega.'],
            'Traded caps at Bunker Hill.',
        ]);
        self::assertSame([
            'Combat: Defeated raiders at Corvega.',
            'Traded caps at Bunker Hill.',
        ], $lines);

        self::assertSame(
            'Met the Sole Survivor in Sanctuary Hills.',
            BiographyDialogue::latestMemory(['middle_term_memory' => ['Older note', 'Met the Sole Survivor in Sanctuary Hills.']])
        );
        self::assertSame(
            ['core', 'npc_static_bio', 'personality', 'occupation', 'speechstyle', 'goals'],
            BiographyGenerator::fieldColumns()
        );
    }
}
