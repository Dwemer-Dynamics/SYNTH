<?php

declare(strict_types=1);

namespace Synth\Tests\SentimentManager;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Synth\Managers\SentimentManager\SentimentClassifier;
use Synth\Managers\SentimentManager\SentimentSeed;

require_once dirname(__DIR__, 2) . '/tools/sentiment-seeds/convert.php';

final class SentimentSeedTest extends TestCase
{
    public function testNullPassesThroughUnchanged(): void
    {
        self::assertNull(SentimentSeed::validate(null));
        self::assertNull(SentimentSeed::encode(null));
        self::assertNull(SentimentSeed::toObject(null));
        self::assertTrue(SentimentSeed::same(null, null));
    }

    public function testValidEmptyAndPopulatedDocumentsRoundTrip(): void
    {
        $emptyJson = '{"format":"synth-sentiment-seed-1","targets":{}}';
        $empty = SentimentSeed::validate($emptyJson);
        self::assertSame(['format' => SentimentSeed::FORMAT, 'targets' => []], $empty);
        self::assertSame($emptyJson, SentimentSeed::encode($empty));
        self::assertTrue(SentimentSeed::same($emptyJson, $empty));

        $vector = SentimentClassifier::zeroVector();
        $vector['Trust'] = 42;
        $vector['Respect'] = 56;
        $doc = [
            'format' => SentimentSeed::FORMAT,
            'targets' => [
                'Sturges' => [
                    'kind' => 'npc',
                    'vector' => $vector,
                    'evidence' => [
                        ['type' => 'Professional', 'source' => 'Context', 'evidence' => 'technical peer', 'strength' => 42],
                    ],
                    'relation' => 'technical peer',
                    'note' => 'Respects his practical engineering experience.',
                    'best' => 'Keeps workshops running.',
                    'worst' => 'Overcommits on repairs.',
                ],
                'Brotherhood of Steel' => [
                    'kind' => 'group',
                    'vector' => SentimentClassifier::zeroVector(),
                    'evidence' => [
                        ['type' => 'Estranged', 'source' => 'History', 'evidence' => 'left the chapter'],
                    ],
                ],
            ],
        ];

        $encoded = SentimentSeed::encode($doc);
        self::assertIsString($encoded);
        $decoded = SentimentSeed::validate($encoded);
        self::assertSame($doc, $decoded);
        self::assertTrue(SentimentSeed::same($encoded, $doc));
        self::assertInstanceOf(\stdClass::class, SentimentSeed::toObject($encoded));
    }

    public function testRejectsEmptyJsonListForTargetsAndRoot(): void
    {
        foreach ([
            '[]',
            '{"format":"synth-sentiment-seed-1","targets":[]}',
            '{"format":"synth-sentiment-seed-1","targets":["Sturges"]}',
            '{"format":"synth-sentiment-seed-1","targets":{"Sturges":[]}}',
            '{"format":"synth-sentiment-seed-1","targets":{"Sturges":{"kind":"npc","vector":[],"evidence":[]}}}',
            '{"format":"synth-sentiment-seed-1","targets":{"Sturges":{"kind":"npc","vector":' . json_encode(SentimentClassifier::zeroVector()) . ',"evidence":{}}}}',
        ] as $invalid) {
            try {
                SentimentSeed::validate($invalid);
                self::fail("Expected InvalidArgumentException for: {$invalid}");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testRejectsWrongFormatAndExtraKeys(): void
    {
        foreach ([
            '{"format":"other-sentiment-seed-1","targets":{}}',
            '{"format":"synth-sentiment-seed-2","targets":{}}',
            '{"format":"synth-sentiment-seed-1"}',
            '{"format":"synth-sentiment-seed-1","targets":{},"extra":1}',
        ] as $invalid) {
            try {
                SentimentSeed::validate($invalid);
                self::fail("Expected InvalidArgumentException for: {$invalid}");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testRejectsPlayerTargetCaseInsensitively(): void
    {
        $vector = SentimentClassifier::zeroVector();
        foreach (['Player', 'player', '  PLAYER  '] as $name) {
            try {
                SentimentSeed::validate([
                    'format' => SentimentSeed::FORMAT,
                    'targets' => [
                        $name => ['kind' => 'npc', 'vector' => $vector, 'evidence' => []],
                    ],
                ]);
                self::fail("Expected player target '{$name}' to be rejected.");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testRejectsBehaviourAndInvalidEvidenceSources(): void
    {
        $vector = SentimentClassifier::zeroVector();
        foreach (['Behaviour', 'Sentiment', 'Hybrid', ''] as $source) {
            try {
                SentimentSeed::validate([
                    'format' => SentimentSeed::FORMAT,
                    'targets' => [
                        'Sturges' => [
                            'kind' => 'npc',
                            'vector' => $vector,
                            'evidence' => [
                                ['type' => 'Indebted', 'source' => $source, 'evidence' => 'saved his shop', 'strength' => 40],
                            ],
                        ],
                    ],
                ]);
                self::fail("Expected evidence source '{$source}' to be rejected.");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testRejectsInvalidVectorKindAndTextLengths(): void
    {
        $missingDim = SentimentClassifier::zeroVector();
        unset($missingDim['Jealousy']);

        $outOfRange = SentimentClassifier::zeroVector();
        $outOfRange['Trust'] = 101;

        $floatScore = SentimentClassifier::zeroVector();
        $floatScore['Trust'] = 50.5;

        $cases = [
            ['kind' => 'faction', 'vector' => SentimentClassifier::zeroVector(), 'evidence' => []],
            ['kind' => 'npc', 'vector' => $missingDim, 'evidence' => []],
            ['kind' => 'npc', 'vector' => $outOfRange, 'evidence' => []],
            ['kind' => 'npc', 'vector' => $floatScore, 'evidence' => []],
            ['kind' => 'npc', 'vector' => SentimentClassifier::zeroVector(), 'evidence' => [], 'aff' => 10],
            ['kind' => 'npc', 'vector' => SentimentClassifier::zeroVector(), 'evidence' => [], 'note' => str_repeat('a', 2001)],
        ];
        foreach ($cases as $target) {
            try {
                SentimentSeed::validate([
                    'format' => SentimentSeed::FORMAT,
                    'targets' => ['Sturges' => $target],
                ]);
                self::fail('Expected invalid target to be rejected.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        $longName = str_repeat('x', 129);
        $this->expectException(InvalidArgumentException::class);
        SentimentSeed::validate([
            'format' => SentimentSeed::FORMAT,
            'targets' => [
                $longName => ['kind' => 'npc', 'vector' => SentimentClassifier::zeroVector(), 'evidence' => []],
            ],
        ]);
    }

    public function testConverterRulesFalloutKindsAndPlayerSkipping(): void
    {
        $catalog = \Synth\Tools\SentimentSeeds\loadCatalogNames(dirname(__DIR__, 2));
        self::assertSame('npc', \Synth\Tools\SentimentSeeds\targetKind('Sturges', $catalog));
        self::assertSame('npc', \Synth\Tools\SentimentSeeds\targetKind('Preston Garvey', $catalog));
        self::assertSame('group', \Synth\Tools\SentimentSeeds\targetKind('Sanctuary Settlers', $catalog));
        self::assertSame('group', \Synth\Tools\SentimentSeeds\targetKind('Brotherhood of Steel', $catalog));
        self::assertSame('group', \Synth\Tools\SentimentSeeds\targetKind('Diamond City Doctors', $catalog));
        self::assertSame('group', \Synth\Tools\SentimentSeeds\targetKind('Bunker Hill Traders', $catalog));
        self::assertSame('group', \Synth\Tools\SentimentSeeds\targetKind('The Railroad', $catalog));
        self::assertSame('group', \Synth\Tools\SentimentSeeds\targetKind('Minutemen', $catalog));

        $counts = [];
        $types = [];
        $skipped = [];
        $json = \Synth\Tools\SentimentSeeds\convertLegacyRelationships(
            'test_npc',
            [
                'Sturges' => ['aff' => 42, 'type' => 'professional', 'relation' => 'technical peer', 'note' => 'Good mechanic.'],
                'Local Doctors' => ['aff' => -55, 'type' => 'rival', 'relation' => 'suspicion'],
                'Old Flame' => ['aff' => -60, 'type' => 'ex', 'relation' => 'former partner'],
                'Vault 81' => ['aff' => -40, 'type' => 'indebted', 'note' => 'owes supplies'],
                'Player' => ['aff' => -30, 'type' => 'suspicious', 'relation' => 'stranger'],
            ],
            $catalog,
            $counts,
            $types,
            static function (string $owner, string $target) use (&$skipped): void {
                $skipped[] = "{$owner}:{$target}";
            }
        );

        self::assertSame(['test_npc:Player'], $skipped);
        self::assertSame(1, $counts['skipped_player']);
        self::assertSame(4, $counts['entries']);

        $decoded = SentimentSeed::validate($json);
        self::assertNotNull($decoded);
        self::assertArrayNotHasKey('Player', $decoded['targets']);

        // professional @ +42 -> Respect 34, Trust 25, Loyalty 13, Context evidence with positive strength 42
        $sturges = $decoded['targets']['Sturges'];
        self::assertSame('npc', $sturges['kind']);
        self::assertSame(34, $sturges['vector']['Respect']);
        self::assertSame(25, $sturges['vector']['Trust']);
        self::assertSame(13, $sturges['vector']['Loyalty']);
        self::assertSame([['type' => 'Professional', 'source' => 'Context', 'evidence' => 'technical peer', 'strength' => 42]], $sturges['evidence']);

        // rival @ -55 -> Rivalry 50, Resentment 33, Distrust 22, no evidence
        $doctors = $decoded['targets']['Local Doctors'];
        self::assertSame('group', $doctors['kind']);
        self::assertSame(50, $doctors['vector']['Rivalry']);
        self::assertSame(33, $doctors['vector']['Resentment']);
        self::assertSame(22, $doctors['vector']['Distrust']);
        self::assertSame([], $doctors['evidence']);

        // ex @ -60 -> History evidence Ex-Lover
        $flame = $decoded['targets']['Old Flame'];
        self::assertSame('History', $flame['evidence'][0]['source']);
        self::assertSame('Ex-Lover', $flame['evidence'][0]['type']);

        // indebted @ -40 -> magnitude strength 40
        $vault = $decoded['targets']['Vault 81'];
        self::assertSame('group', $vault['kind']);
        self::assertSame(40, $vault['evidence'][0]['strength']);
    }

    public function testShippedExampleBiosCsvHasValidSentimentSeedsAndNoPlayerTargets(): void
    {
        $path = dirname(__DIR__, 2) . '/data/example_bios_format.csv';
        $handle = fopen($path, 'rb');
        self::assertNotFalse($handle);
        try {
            $header = fgetcsv($handle, 0, ',', '"', '');
            self::assertIsArray($header);
            self::assertContains('sentiments', $header);
            self::assertNotContains('relationships', $header);
            $sentimentsIdx = array_search('sentiments', $header, true);
            $rows = 0;
            while (($row = fgetcsv($handle, 0, ',', '"', '')) !== false) {
                $validated = SentimentSeed::validate($row[$sentimentsIdx]);
                self::assertNotNull($validated);
                self::assertNotEmpty($validated['targets']);
                self::assertArrayNotHasKey('Player', $validated['targets']);
                $rows++;
            }
            self::assertSame(3, $rows);
        } finally {
            fclose($handle);
        }
    }
}
