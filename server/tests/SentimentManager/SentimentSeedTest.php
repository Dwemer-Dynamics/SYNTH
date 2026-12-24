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
    public function testKindsOnlyAllowsNpc(): void
    {
        self::assertSame(['npc'], SentimentSeed::KINDS);
    }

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

        // Validator keeps full 0..100 integer range; multiples of 5 are enforced by the converter only.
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
                'Dogmeat' => [
                    'kind' => 'npc',
                    'vector' => SentimentClassifier::zeroVector(),
                    'evidence' => [
                        ['type' => 'Family-like', 'source' => 'Context', 'evidence' => 'loyal hound'],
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

    public function testRejectsGroupAndNonNpcKinds(): void
    {
        foreach (['group', 'faction', 'place', ''] as $kind) {
            try {
                SentimentSeed::validate([
                    'format' => SentimentSeed::FORMAT,
                    'targets' => [
                        'Brotherhood of Steel' => [
                            'kind' => $kind,
                            'vector' => SentimentClassifier::zeroVector(),
                            'evidence' => [],
                        ],
                    ],
                ]);
                self::fail("Expected kind '{$kind}' to be rejected.");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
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
            ['kind' => 'group', 'vector' => SentimentClassifier::zeroVector(), 'evidence' => []],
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

    public function testRoundToFiveHalvesUpAndClamps(): void
    {
        self::assertSame(0, \Synth\Tools\SentimentSeeds\roundToFive(-10));
        self::assertSame(0, \Synth\Tools\SentimentSeeds\roundToFive(0));
        self::assertSame(0, \Synth\Tools\SentimentSeeds\roundToFive(2));
        self::assertSame(5, \Synth\Tools\SentimentSeeds\roundToFive(2.5));
        self::assertSame(5, \Synth\Tools\SentimentSeeds\roundToFive(3));
        self::assertSame(5, \Synth\Tools\SentimentSeeds\roundToFive(7));
        self::assertSame(10, \Synth\Tools\SentimentSeeds\roundToFive(7.5));
        self::assertSame(10, \Synth\Tools\SentimentSeeds\roundToFive(8));
        self::assertSame(20, \Synth\Tools\SentimentSeeds\roundToFive(17.4999999));
        self::assertSame(100, \Synth\Tools\SentimentSeeds\roundToFive(98));
        self::assertSame(100, \Synth\Tools\SentimentSeeds\roundToFive(100));
        self::assertSame(100, \Synth\Tools\SentimentSeeds\roundToFive(105));
    }

    public function testConverterKeepsNamedNpcsDropsNonIndividualsAndRoundsToFive(): void
    {
        $catalog = \Synth\Tools\SentimentSeeds\loadCatalogNames(dirname(__DIR__, 2));

        // Kept: catalog NPCs, named companions/robots/pets, and named individuals outside the catalog.
        self::assertSame('catalog', \Synth\Tools\SentimentSeeds\personMatch('Sturges', $catalog));
        self::assertSame('catalog', \Synth\Tools\SentimentSeeds\personMatch('Dogmeat', $catalog));
        self::assertSame('catalog', \Synth\Tools\SentimentSeeds\personMatch('Codsworth', $catalog));
        self::assertSame('catalog', \Synth\Tools\SentimentSeeds\personMatch('Strong', $catalog));
        self::assertSame('catalog', \Synth\Tools\SentimentSeeds\personMatch('Curie', $catalog));
        self::assertSame('outside', \Synth\Tools\SentimentSeeds\personMatch('Preston Garvey', $catalog));
        self::assertSame('outside', \Synth\Tools\SentimentSeeds\personMatch('Elena Vance', $catalog));
        self::assertSame('outside', \Synth\Tools\SentimentSeeds\personMatch('Sparky', $catalog));

        // Dropped: groups/factions, generic NPC/creature/robot kinds, places, unnamed roles/relatives, gods/abstracts, Player.
        foreach ([
            'Sanctuary Settlers',
            'Brotherhood of Steel',
            'Diamond City Doctors',
            'Bunker Hill Traders',
            'The Railroad',
            'Minutemen',
            'The Institute',
            'Children of Atom',
            'Piper and Nat',
            'Raider',
            'Settler',
            'Gunner',
            'Guard',
            'Brotherhood Knight',
            'Super Mutant',
            'Dog',
            'Brahmin',
            'Robot',
            'Vault 81',
            'Diamond City',
            'Goodneighbor',
            'Mother',
            'Unnamed Mother',
            'Guard Captain',
            'Vendor',
            'Local Doctors',
            "Sturges's Mother",
            'Atom',
            'Mother of the Fog',
            'Player',
            'player',
            '  PLAYER  ',
        ] as $dropped) {
            self::assertNull(
                \Synth\Tools\SentimentSeeds\personMatch($dropped, $catalog),
                "Expected '{$dropped}' to be dropped."
            );
        }

        $counts = [];
        $types = [];
        $outside = [];
        $json = \Synth\Tools\SentimentSeeds\convertLegacyRelationships(
            'test_npc',
            [
                'Sturges' => ['aff' => 42, 'type' => 'professional', 'relation' => 'technical peer', 'note' => 'Good mechanic.'],
                'Dogmeat' => ['aff' => 98, 'type' => 'familial', 'relation' => 'loyal companion'],
                'Elena Vance' => ['aff' => -43, 'type' => 'indebted', 'note' => 'owes supplies'],
                'Local Doctors' => ['aff' => -55, 'type' => 'rival', 'relation' => 'suspicion'],
                'Brotherhood of Steel' => ['aff' => 50, 'type' => 'respect', 'relation' => 'allies'],
                'Vault 81' => ['aff' => -40, 'type' => 'indebted', 'note' => 'owes supplies'],
                'Guard Captain' => ['aff' => 25, 'type' => 'professional', 'relation' => 'watch leader'],
                'Player' => ['aff' => -30, 'type' => 'suspicious', 'relation' => 'stranger'],
            ],
            $catalog,
            $counts,
            $types,
            $outside
        );

        self::assertSame(8, $counts['entries']);
        self::assertSame(3, $counts['kept']);
        self::assertSame(5, $counts['dropped']);
        self::assertSame(['Elena Vance'], array_keys($outside));

        $decoded = SentimentSeed::validate($json);
        self::assertNotNull($decoded);
        self::assertSame(['Sturges', 'Dogmeat', 'Elena Vance'], array_keys($decoded['targets']));

        // professional @ +42 -> Respect 33.6->35, Trust 25.2->25, Loyalty 12.6->15, strength 42->40
        $sturges = $decoded['targets']['Sturges'];
        self::assertSame('npc', $sturges['kind']);
        self::assertSame(35, $sturges['vector']['Respect']);
        self::assertSame(25, $sturges['vector']['Trust']);
        self::assertSame(15, $sturges['vector']['Loyalty']);
        self::assertSame([['type' => 'Professional', 'source' => 'Context', 'evidence' => 'technical peer', 'strength' => 40]], $sturges['evidence']);

        // familial @ +98 -> Love 88.2->90, Affection 88.2->90, Loyalty 83.3->85, Trust 78.4->80, Protectiveness 58.8->60, strength 98->100
        $dogmeat = $decoded['targets']['Dogmeat'];
        self::assertSame('npc', $dogmeat['kind']);
        self::assertSame(90, $dogmeat['vector']['Love']);
        self::assertSame(85, $dogmeat['vector']['Loyalty']);
        self::assertSame(80, $dogmeat['vector']['Trust']);
        self::assertSame(60, $dogmeat['vector']['Protectiveness']);
        self::assertSame(100, $dogmeat['evidence'][0]['strength']);

        // indebted @ -43 -> Resentment 25.8->25, Fear 17.2->15, Submission 17.2->15, magnitude strength 43->45
        $elena = $decoded['targets']['Elena Vance'];
        self::assertSame('npc', $elena['kind']);
        self::assertSame(25, $elena['vector']['Resentment']);
        self::assertSame(15, $elena['vector']['Fear']);
        self::assertSame(15, $elena['vector']['Submission']);
        self::assertSame(45, $elena['evidence'][0]['strength']);

        // Every vector value and evidence strength is a multiple of 5.
        foreach ($decoded['targets'] as $target) {
            self::assertSame('npc', $target['kind']);
            foreach ($target['vector'] as $score) {
                self::assertSame(0, $score % 5);
            }
            foreach ($target['evidence'] as $record) {
                if (array_key_exists('strength', $record)) {
                    self::assertSame(0, $record['strength'] % 5);
                }
            }
        }
    }

    public function testConverterEmitsEmptyTargetsWhenAllTargetsAreDropped(): void
    {
        $catalog = \Synth\Tools\SentimentSeeds\loadCatalogNames(dirname(__DIR__, 2));
        $counts = [];
        $types = [];
        $outside = [];
        $json = \Synth\Tools\SentimentSeeds\convertLegacyRelationships(
            'lone_npc',
            [
                'Diamond City Doctors' => ['aff' => 70, 'type' => 'professional', 'relation' => 'mentor organization'],
                'Player' => ['aff' => -30, 'type' => 'suspicious', 'relation' => 'potential witness'],
            ],
            $catalog,
            $counts,
            $types,
            $outside
        );

        self::assertSame('{"format":"synth-sentiment-seed-1","targets":{}}', $json);
        self::assertSame(2, $counts['entries']);
        self::assertSame(0, $counts['kept'] ?? 0);
        self::assertSame(2, $counts['dropped']);
        self::assertSame(1, $counts['rows_without_targets']);
        self::assertSame(['format' => SentimentSeed::FORMAT, 'targets' => []], SentimentSeed::validate($json));
    }

    public function testShippedExampleBiosCsvHasValidNpcOnlyMultiplesOfFiveSeeds(): void
    {
        $path = dirname(__DIR__, 2) . '/data/example_bios_format.csv';
        $handle = fopen($path, 'rb');
        self::assertNotFalse($handle);
        try {
            $header = fgetcsv($handle, 0, ',', '"', '');
            self::assertIsArray($header);
            self::assertContains('sentiments', $header);
            self::assertNotContains('relationships', $header);
            $nameIdx = array_search('npc_name', $header, true);
            $sentimentsIdx = array_search('sentiments', $header, true);
            self::assertIsInt($nameIdx);
            self::assertIsInt($sentimentsIdx);

            $rows = [];
            while (($row = fgetcsv($handle, 0, ',', '"', '')) !== false) {
                $validated = SentimentSeed::validate($row[$sentimentsIdx]);
                self::assertNotNull($validated);
                self::assertArrayNotHasKey('Player', $validated['targets']);
                foreach ($validated['targets'] as $targetName => $target) {
                    self::assertSame('npc', $target['kind'], "Target '{$targetName}' must be kind npc.");
                    foreach ($target['vector'] as $dim => $score) {
                        self::assertSame(0, $score % 5, "Target '{$targetName}' {$dim} ({$score}) must be a multiple of 5.");
                    }
                    foreach ($target['evidence'] as $record) {
                        if (array_key_exists('strength', $record)) {
                            self::assertSame(0, $record['strength'] % 5, "Target '{$targetName}' evidence strength must be a multiple of 5.");
                        }
                    }
                }
                $rows[$row[$nameIdx]] = $validated;
            }

            self::assertCount(3, $rows);
            self::assertSame(['Sturges'], array_keys($rows['rangroo']['targets']));
            self::assertSame(35, $rows['rangroo']['targets']['Sturges']['vector']['Respect']);
            self::assertSame(25, $rows['rangroo']['targets']['Sturges']['vector']['Trust']);
            self::assertSame(15, $rows['rangroo']['targets']['Sturges']['vector']['Loyalty']);
            self::assertSame(40, $rows['rangroo']['targets']['Sturges']['evidence'][0]['strength']);
            self::assertSame([], $rows['tyler_maister']['targets']);
            self::assertSame([], $rows['jack_the_ripper']['targets']);
        } finally {
            fclose($handle);
        }
    }
}
