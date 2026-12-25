<?php

/**
 * PostgreSQL 17 integration tests for Sentiments naming hygiene and NPC -> NPC bio seed initialization:
 * - Bio-seed parsing, snapshot creation on the playthrough's earliest event (including 64-bit bigint gamets)
 * - Bidirectional SentimentSeeds::seedAround() as NPCs register
 * - Idempotency, seed updates replacing seed-only rows, seed removals deleting seed-only rows
 * - Protection of learned NPC -> NPC snapshots (never overwritten or deleted by seed changes)
 * - Ambiguous, self, unknown, invalid, disabled, and no-event edge cases
 * - SentimentsEndpoint::readPlayerSentiments() toward_npcs payload (ordered vector, no evidence text, renamed markers)
 * - Renamed Sentiments routes (primary + legacy alias) and UI/hygiene checks
 */
declare(strict_types=1);

namespace Synth\Tests\SentimentManager;

use DatabaseTestCase;
use sql;
use Synth\Api\Editing\SentimentsEndpoint;
use Synth\Bootstrap;
use Synth\Core\DbManager\Characters\NpcMaster;
use Synth\Core\DbManager\Dao\ContextEventDao;
use Synth\Core\DbManager\Dao\NpcSentimentDao;
use Synth\Core\DbManager\Database;
use Synth\Core\Entities\System\NpcSentiment;
use Synth\Managers\ConfigManager\ConfigManager;
use Synth\Managers\NpcRegistration\ActorProfileRegistration;
use Synth\Managers\SentimentManager\SentimentClassifier;
use Synth\Managers\SentimentManager\SentimentEngine;
use Synth\Managers\SentimentManager\SentimentSeed;
use Synth\Managers\SentimentManager\SentimentSeeds;

require_once dirname(__DIR__) . '/Fixtures/DatabaseTestCase.php';
require_once dirname(__DIR__, 2) . '/api/v1/editing/sentiments.php';
require_once dirname(__DIR__, 2) . '/managers/ListenerManager/Native/game_data_records.php';
require_once dirname(__DIR__, 2) . '/managers/ListenerManager/Native/synth_runtime.php';

final class SentimentSeedsTest extends DatabaseTestCase
{
    private const PLAYTHROUGH = 'pt-sentiment-seeds-001';
    private const SESSION = 'sess-sentiment-seeds-001';

    private ?sql $db = null;

    public function setUp(): void
    {
        parent::setUp();
        $this->db = new class extends sql {
            public function withManagementTransaction(callable $work): mixed
            {
                $this->execQuery('BEGIN');
                try {
                    $result = $work();
                    $this->execQuery('COMMIT');

                    return $result;
                } catch (\Throwable $error) {
                    try {
                        $this->execQuery('ROLLBACK');
                    } catch (\Throwable) {
                    }
                    throw $error;
                }
            }
        };
        Bootstrap::set('db', $this->db);
        Database::reset();
        Database::boot($this->db);
        ConfigManager::reset();

        $conn = Database::getEntityManager()->getConnection();
        $conn->executeStatement(
            "INSERT INTO public.core_runtime_session (session_id, playthrough_id, game, runtime_variant, client_version, runtime_version, active_generation, capabilities, state)
             VALUES (?, ?, 'fo4', 'flat', '1.0', '1.0', 1, '[]'::jsonb, 'active')",
            [self::SESSION, self::PLAYTHROUGH]
        );
    }

    public function tearDown(): void
    {
        ConfigManager::reset();
        Database::reset();
        if ($this->db !== null) {
            $this->db->close();
            $this->db = null;
        }
        parent::tearDown();
    }

    public function testBidirectionalSeedAroundUsesEarliestEventBigintGametsAndIsIdempotent(): void
    {
        $earliestGamets = 4_500_000_100; // > 32-bit INT_MAX to verify bigint casts
        $laterGamets = 4_500_005_000;
        $earliestId = $this->insertEvent($earliestGamets, 12);
        $this->insertEvent($laterGamets, 99);

        $earliest = ContextEventDao::current($this->db)->findEarliestEvent(self::PLAYTHROUGH);
        self::assertSame(['id' => $earliestId, 'gamets' => $earliestGamets, 'gametm' => 12], $earliest);

        $piperSeed = $this->makeSeed([
            'nick valentine' => [
                'vector' => ['Trust' => 65, 'Respect' => 70, 'Affection' => 45],
                'evidence' => [
                    ['type' => 'Professional', 'source' => 'Context', 'evidence' => 'investigative partner', 'strength' => 65],
                ],
                'relation' => 'detective ally',
                'note' => 'Private author note stays out of snapshot API.',
            ],
            'Unknown Stranger' => [
                'vector' => ['Distrust' => 40],
                'evidence' => [],
                'relation' => 'rumored figure',
            ],
            'Piper Wright' => [
                'vector' => ['Love' => 80],
                'evidence' => [],
                'relation' => 'self target ignored',
            ],
        ]);
        $piperId = $this->insertNpc('Piper Wright', $piperSeed);

        $config = ConfigManager::forSession($this->db);
        // Nick is not registered yet, Unknown Stranger does not exist, and self-target is ignored.
        self::assertSame(0, SentimentSeeds::seedAround($config, self::PLAYTHROUGH, $piperId, $this->db));
        self::assertSame([], NpcSentiment::latestTowardNpcs(self::PLAYTHROUGH, $piperId, $this->db));

        // Register Nick with a seed naming Piper; seedAround(Nick) must seed BOTH Nick -> Piper and Piper -> Nick.
        $nickSeed = $this->makeSeed([
            'Piper Wright' => [
                'vector' => ['Trust' => 60, 'Protectiveness' => 55, 'Respect' => 65],
                'evidence' => [
                    ['type' => 'Colleague', 'source' => 'Context', 'evidence' => 'fellow investigator'],
                ],
                'relation' => 'trusted reporter',
            ],
        ]);
        $nickId = $this->insertNpc('Nick Valentine', $nickSeed);

        self::assertSame(2, SentimentSeeds::seedAround($config, self::PLAYTHROUGH, $nickId, $this->db));

        $piperToward = NpcSentiment::latestTowardNpcs(self::PLAYTHROUGH, $piperId, $this->db);
        self::assertCount(1, $piperToward);
        self::assertSame($nickId, $piperToward[0]['target_npc_id']);
        self::assertSame('Nick Valentine', $piperToward[0]['target_name']);
        self::assertSame('npc', $piperToward[0]['target_kind']);
        self::assertSame($earliestId, $piperToward[0]['cursor_event_id']);
        self::assertSame($earliestGamets, $piperToward[0]['cursor_gamets']);
        self::assertSame(12, $piperToward[0]['cursor_gametm']);
        self::assertSame(0, $piperToward[0]['evaluations']);
        self::assertSame(65, $piperToward[0]['vector']['Trust']);
        self::assertSame(70, $piperToward[0]['vector']['Respect']);
        self::assertSame('detective ally', $piperToward[0]['state']['seed']['relation']);
        self::assertSame(0, $piperToward[0]['state']['interactions']);
        self::assertContains('Professional', array_column($piperToward[0]['labels'], 'type'));

        $nickToward = NpcSentiment::latestTowardNpcs(self::PLAYTHROUGH, $nickId, $this->db);
        self::assertCount(1, $nickToward);
        self::assertSame($piperId, $nickToward[0]['target_npc_id']);
        self::assertSame('Piper Wright', $nickToward[0]['target_name']);
        self::assertSame(60, $nickToward[0]['vector']['Trust']);
        self::assertSame('trusted reporter', $nickToward[0]['state']['seed']['relation']);

        // Seeded NPC -> NPC rows never appear in NPC -> player reads.
        self::assertNull(NpcSentiment::latestTowardPlayer(self::PLAYTHROUGH, $piperId, $this->db));
        self::assertSame([], NpcSentiment::sourcesTowardPlayer(self::PLAYTHROUGH, $this->db));

        // Second call with unchanged seeds is strictly idempotent (0 writes, snapshot ID unchanged).
        $firstSnapshotId = $piperToward[0]['id'];
        self::assertSame(0, SentimentSeeds::seedAround($config, self::PLAYTHROUGH, $nickId, $this->db));
        self::assertSame(0, SentimentSeeds::seedAround($config, self::PLAYTHROUGH, $piperId, $this->db));
        $afterIdempotent = NpcSentiment::latestTowardNpcs(self::PLAYTHROUGH, $piperId, $this->db);
        self::assertSame($firstSnapshotId, $afterIdempotent[0]['id']);
    }

    public function testSeedChangesUpdateOrDeleteSeedOnlyRowsButNeverOverwriteLearnedRows(): void
    {
        $eventId = $this->insertEvent(100_000, 0);
        $sturgesId = $this->insertNpc('Sturges', null);
        $prestonId = $this->insertNpc('Preston Garvey', null);

        $initialSeed = $this->makeSeed([
            'Sturges' => [
                'vector' => ['Respect' => 40, 'Trust' => 30],
                'evidence' => [['type' => 'Professional', 'source' => 'Context', 'evidence' => 'mechanic', 'strength' => 40]],
                'relation' => 'workshop mechanic',
            ],
            'Preston Garvey' => [
                'vector' => ['Loyalty' => 50, 'Trust' => 45],
                'evidence' => [],
                'relation' => 'minutemen officer',
            ],
        ]);
        $mamaId = $this->insertNpc('Mama Murphy', $initialSeed);
        $config = ConfigManager::forSession($this->db);

        self::assertSame(2, SentimentSeeds::seed($config, self::PLAYTHROUGH, $mamaId, $this->db));

        // Simulate a learned interaction on Mama Murphy -> Preston Garvey (interactions = 2).
        $learnedState = SentimentEngine::initialState(['id' => $eventId, 'gamets' => 100_000, 'gametm' => 0]);
        $learnedVec = SentimentClassifier::zeroVector();
        $learnedVec['Trust'] = 88;
        $learnedState['anchor'] = ['vector' => $learnedVec, 'gamets' => 100_000];
        $learnedState['interactions'] = 2;
        $learnedState['seed'] = ['name' => 'Preston Garvey', 'relation' => 'minutemen officer', 'digest' => 'old'];
        NpcSentiment::replace([
            'playthrough_id' => self::PLAYTHROUGH,
            'source_npc_id' => $mamaId,
            'target_npc_id' => $prestonId,
            'cursor_gamets' => 100_000,
            'cursor_gametm' => 0,
            'cursor_event_id' => $eventId,
            'cursor_diary_id' => null,
            'state' => $learnedState,
            'vector' => $learnedVec,
            'labels' => [],
            'evaluations' => 2,
        ], $this->db);

        // Update Sturges vector & remove Preston Garvey from the bio seed.
        $updatedSeed = $this->makeSeed([
            'Sturges' => [
                'vector' => ['Respect' => 75, 'Trust' => 60],
                'evidence' => [['type' => 'Professional', 'source' => 'Context', 'evidence' => 'chief engineer', 'strength' => 75]],
                'relation' => 'trusted engineer',
            ],
        ]);
        $conn = Database::getEntityManager()->getConnection();
        $conn->executeStatement(
            'UPDATE public.core_npc SET sentiments = CAST(? AS jsonb) WHERE id = ?',
            [SentimentSeed::encode($updatedSeed), $mamaId]
        );

        // Sturges seed-only row is replaced; Preston Garvey learned row is preserved (not deleted or overwritten)!
        self::assertSame(1, SentimentSeeds::seed($config, self::PLAYTHROUGH, $mamaId, $this->db));

        $rows = [];
        foreach (NpcSentiment::latestTowardNpcs(self::PLAYTHROUGH, $mamaId, $this->db) as $row) {
            $rows[(int) $row['target_npc_id']] = $row;
        }
        self::assertCount(2, $rows);
        self::assertSame(75, $rows[$sturgesId]['vector']['Respect']);
        self::assertSame('trusted engineer', $rows[$sturgesId]['state']['seed']['relation']);
        self::assertSame(88, $rows[$prestonId]['vector']['Trust']);
        self::assertSame(2, $rows[$prestonId]['evaluations']);

        // Clearing the seed removes the seed-only Sturges row while still preserving the learned Preston row.
        $conn->executeStatement('UPDATE public.core_npc SET sentiments = NULL WHERE id = ?', [$mamaId]);
        self::assertSame(1, SentimentSeeds::seed($config, self::PLAYTHROUGH, $mamaId, $this->db));
        $remaining = NpcSentiment::latestTowardNpcs(self::PLAYTHROUGH, $mamaId, $this->db);
        self::assertCount(1, $remaining);
        self::assertSame($prestonId, $remaining[0]['target_npc_id']);
        self::assertSame(88, $remaining[0]['vector']['Trust']);
    }

    public function testSkipsDisabledNpcsMissingEventsAndAmbiguousTargets(): void
    {
        $config = ConfigManager::forSession($this->db);

        $conn = Database::getEntityManager()->getConnection();

        // Ambiguous target: two NPCs in the same playthrough share the exact same name.
        $a1 = (int) $conn->fetchOne(
            "INSERT INTO public.core_actor_identity (playthrough_id, full_form_id, origin_plugin, display_name)
             VALUES (?, '0x00001001', 'Fallout4.esm', 'Diamond City Guard') RETURNING id",
            [self::PLAYTHROUGH]
        );
        $a2 = (int) $conn->fetchOne(
            "INSERT INTO public.core_actor_identity (playthrough_id, full_form_id, origin_plugin, display_name)
             VALUES (?, '0x00001002', 'Fallout4.esm', 'Diamond City Guard') RETURNING id",
            [self::PLAYTHROUGH]
        );
        $conn->executeStatement(
            "INSERT INTO public.core_npc (actor_identity_id, npc_name, profile_id) VALUES (?, 'Diamond City Guard', 1), (?, 'Diamond City Guard', 1)",
            [$a1, $a2]
        );

        $curieId = $this->insertNpc('Curie', null);
        $sourceSeed = $this->makeSeed([
            'Diamond City Guard' => ['vector' => ['Respect' => 50], 'evidence' => []],
            'Curie' => ['vector' => ['Admiration' => 60], 'evidence' => [], 'relation' => 'scientist'],
        ]);
        $sourceId = $this->insertNpc('Ada', $sourceSeed);

        // No events in playthrough yet -> writes nothing.
        self::assertSame(0, SentimentSeeds::seed($config, self::PLAYTHROUGH, $sourceId, $this->db));

        // Add an event, but disable sentiments for Ada -> writes nothing.
        $this->insertEvent(50_000, 0);
        $conn->executeStatement(
            "UPDATE public.core_npc SET extended_data = '{\"SENTIMENTS_ENABLED\": false}'::jsonb WHERE id = ?",
            [$sourceId]
        );
        self::assertSame(0, SentimentSeeds::seed($config, self::PLAYTHROUGH, $sourceId, $this->db));

        // Re-enable Ada -> seeds only Curie (unique), skipping ambiguous Diamond City Guard.
        $conn->executeStatement(
            "UPDATE public.core_npc SET extended_data = '{}'::jsonb WHERE id = ?",
            [$sourceId]
        );
        self::assertSame(1, SentimentSeeds::seed($config, self::PLAYTHROUGH, $sourceId, $this->db));
        $rows = NpcSentiment::latestTowardNpcs(self::PLAYTHROUGH, $sourceId, $this->db);
        self::assertCount(1, $rows);
        self::assertSame($curieId, $rows[0]['target_npc_id']);
    }

    public function testSentimentsEndpointExposesTowardNpcsWithoutEvidenceAndRenamedMarkers(): void
    {
        $this->insertEvent(250_000, 0);
        $danseId = $this->insertNpc('Paladin Danse', null);
        $haylenSeed = $this->makeSeed([
            'Paladin Danse' => [
                'vector' => ['Respect' => 80, 'Trust' => 70, 'Loyalty' => 75],
                'evidence' => [
                    ['type' => 'Professional', 'source' => 'Context', 'evidence' => 'SECRET_EVIDENCE_TEXT_DO_NOT_LEAK', 'strength' => 80],
                ],
                'relation' => 'commanding officer',
            ],
        ]);
        $haylenId = $this->insertNpc('Scribe Haylen', $haylenSeed);

        $config = ConfigManager::forSession($this->db);
        self::assertSame(1, SentimentSeeds::seed($config, self::PLAYTHROUGH, $haylenId, $this->db));

        $response = SentimentsEndpoint::readPlayerSentiments(self::PLAYTHROUGH, $haylenId, $config, $this->db);
        self::assertSame(200, $response['status']);
        $body = $response['body'];

        self::assertTrue($body['ok']);
        self::assertSame('none', $body['status']);
        self::assertSame('sentiments-recalculation', $body['capabilities']['recalculation_marker']);
        self::assertSame('sentiments-report', $body['capabilities']['report_marker']);
        self::assertSame(SentimentsEndpoint::RECALC_HEADER, 'sentiments-recalculation');
        self::assertSame(SentimentsEndpoint::REPORT_HEADER, 'sentiments-report');

        self::assertCount(1, $body['toward_npcs']);
        $entry = $body['toward_npcs'][0];
        self::assertSame($danseId, $entry['target_npc_id']);
        self::assertSame($danseId, $entry['target_character_id']);
        self::assertSame('Paladin Danse', $entry['target_name']);
        self::assertSame('commanding officer', $entry['relation']);
        self::assertTrue($entry['seeded']);
        self::assertSame(0, $entry['evaluations']);
        self::assertSame(SentimentClassifier::DIMENSIONS, array_keys($entry['vector']));
        self::assertSame(80, $entry['vector']['Respect']);
        self::assertNotEmpty($entry['labels']);
        foreach ($entry['labels'] as $label) {
            self::assertArrayNotHasKey('evidence', $label);
        }
        self::assertStringNotContainsString('SECRET_EVIDENCE_TEXT_DO_NOT_LEAK', json_encode($body, JSON_THROW_ON_ERROR));
    }

    public function testActorProfileRegistrationAutomaticallySeedsNpcToNpcSentiments(): void
    {
        $earliestId = $this->insertEvent(3_500_000_000, 5);
        $sturgesId = $this->insertNpc('Sturges', null);

        $seed = $this->makeSeed([
            'Sturges' => [
                'vector' => ['Respect' => 55, 'Trust' => 50],
                'evidence' => [['type' => 'Professional', 'source' => 'Context', 'evidence' => 'fellow mechanic', 'strength' => 55]],
                'relation' => 'workshop peer',
            ],
        ]);
        $conn = Database::getEntityManager()->getConnection();
        $conn->executeStatement(
            "INSERT INTO public.core_npc_biography_template_custom (npc_name, core, sentiments, origin)
             VALUES ('test_bio_engineer', 'A Commonwealth workshop mechanic.', CAST(? AS jsonb), 'manual')",
            [SentimentSeed::encode($seed)]
        );

        ActorProfileRegistration::handle([
            'type' => 'actor_profile',
            'actor_name' => 'Test Bio Engineer',
            'actor_type' => 'npc',
            'refid' => '0000A1B2',
        ], new NpcMaster());

        $registeredId = (int) $conn->fetchOne(
            "SELECT id FROM public.core_npc WHERE npc_name = 'Test Bio Engineer' LIMIT 1"
        );
        self::assertGreaterThan(0, $registeredId);

        $toward = NpcSentiment::latestTowardNpcs(self::PLAYTHROUGH, $registeredId, $this->db);
        self::assertCount(1, $toward);
        self::assertSame($sturgesId, $toward[0]['target_npc_id']);
        self::assertSame($earliestId, $toward[0]['cursor_event_id']);
        self::assertSame(3_500_000_000, $toward[0]['cursor_gamets']);
        self::assertSame(55, $toward[0]['vector']['Respect']);
        self::assertSame('workshop peer', $toward[0]['state']['seed']['relation']);
    }

    public function testRenamedRoutesAndUiHygiene(): void
    {
        $serverRoot = dirname(__DIR__, 2);

        $routes = (string) file_get_contents($serverRoot . '/api/routes.php');
        self::assertMatchesRegularExpression('#sentiments/\[\^/\]\+/player#', $routes);
        self::assertMatchesRegularExpression('#relationships/\[\^/\]\+/player-sentiments#', $routes);

        $npcsJs = (string) file_get_contents($serverRoot . '/ui/assets/npcs.js');
        self::assertStringContainsString("label: 'Sentiments'", $npcsJs);
        self::assertStringNotContainsString("label: 'Relationships'", $npcsJs);

        $npcSentimentsJs = (string) file_get_contents($serverRoot . '/ui/assets/npc-sentiments.js');
        self::assertStringContainsString('Feelings Toward Others (Seeded)', $npcSentimentsJs);
        self::assertStringContainsString('/sentiments/', $npcSentimentsJs);
        self::assertStringContainsString('No sentiment label yet.', $npcSentimentsJs);
        self::assertStringNotContainsString('No relationship label yet.', $npcSentimentsJs);
        self::assertStringNotContainsString('Sentiment Relationships', $npcSentimentsJs);

        $settingsJs = (string) file_get_contents($serverRoot . '/ui/assets/settings.js');
        self::assertStringContainsString("SENTIMENTS_ENABLED: 'Sentiments'", $settingsJs);
        self::assertStringContainsString("SENTIMENTS_CONNECTOR_ID: 'Sentiments Model'", $settingsJs);
        self::assertStringNotContainsString('Sentiment Relationships', $settingsJs);

        $biographiesTwig = (string) file_get_contents($serverRoot . '/ui/templates/biographies.twig');
        self::assertStringContainsString("Sentiments tab", $biographiesTwig);
        self::assertStringNotContainsString('not used in dialogue yet', $biographiesTwig);

        $serverLogsCss = (string) file_get_contents($serverRoot . '/ui/assets/server-logs.css');
        self::assertStringContainsString('--src-sentiments:', $serverLogsCss);
        self::assertStringContainsString('.src-sentiments', $serverLogsCss);
        self::assertStringNotContainsString('--src-relationships:', $serverLogsCss);

        $controlDbTwig = (string) file_get_contents($serverRoot . '/ui/templates/control-database.twig');
        self::assertStringContainsString('diaries, sentiments, quests', $controlDbTwig);
    }

    /**
     * @param array<string, array{vector: array<string, int>, evidence: list<array<string, mixed>>, relation?: string, note?: string}> $targets
     * @return array<string, mixed>
     */
    private function makeSeed(array $targets): array
    {
        $normalized = [];
        foreach ($targets as $name => $spec) {
            $vec = SentimentClassifier::zeroVector();
            foreach ($spec['vector'] as $dim => $score) {
                $vec[$dim] = $score;
            }
            $entry = [
                'kind' => 'npc',
                'vector' => $vec,
                'evidence' => $spec['evidence'],
            ];
            if (isset($spec['relation'])) {
                $entry['relation'] = $spec['relation'];
            }
            if (isset($spec['note'])) {
                $entry['note'] = $spec['note'];
            }
            $normalized[$name] = $entry;
        }

        return ['format' => SentimentSeed::FORMAT, 'targets' => $normalized];
    }

    /** @param array<string, mixed>|null $seed */
    private function insertNpc(string $name, ?array $seed): int
    {
        $encoded = $seed === null ? null : SentimentSeed::encode($seed);

        return (int) Database::getEntityManager()->getConnection()->fetchOne(
            'INSERT INTO public.core_npc (npc_name, profile_id, sentiments, extended_data)
             VALUES (?, 1, CAST(? AS jsonb), \'{}\'::jsonb) RETURNING id',
            [$name, $encoded]
        );
    }

    private function insertEvent(int $gamets, int $gametm): int
    {
        $meta = json_encode(['playthrough_id' => self::PLAYTHROUGH, 'gametm' => $gametm], JSON_THROW_ON_ERROR);

        return (int) Database::getEntityManager()->getConnection()->fetchOne(
            "INSERT INTO public.core_context_event (type, data, sess, gamets, localts, ts, synth_session_id, context_metadata)
             VALUES ('chat', 'test line', 'synth', CAST(? AS bigint), 1700000000, 1700000000, ?, CAST(? AS jsonb)) RETURNING rowid",
            [$gamets, self::SESSION, $meta]
        );
    }
}
