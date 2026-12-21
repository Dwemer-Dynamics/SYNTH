<?php

/**
 * Tests World Knowledge gameplay settings, RumorSeverity overrides, 2-question judged-severity RumorJudgeWorker,
 * and same_as-renewing RumorScanWorker with templates/scan.md and shadow mode isolation against an isolated PG17
 * database with fake decision and LLM providers.
 */
declare(strict_types=1);

namespace Synth\Tests\WorldKnowledge;

use DatabaseTestCase;
use ReflectionMethod;
use RuntimeException;
use sql;
use Synth\Core\DbManager\Database;
use Synth\Core\Entities\System\WorldKnowledgeGameplay;
use Synth\Managers\ConfigManager\ConfigManager;
use Synth\Managers\DecisionManager\ChoiceQuestion;
use Synth\Managers\DecisionManager\ChoiceResult;
use Synth\Managers\DecisionManager\TypedChoice;
use Synth\Managers\WorldKnowledgeManager\GameplayKnowledge;
use Synth\Managers\WorldKnowledgeManager\GameplayLearning;
use Synth\Managers\WorldKnowledgeManager\RumorSeverity;
use Synth\Managers\WorldKnowledgeManager\WorldKnowledgeGameplaySettings;
use Synth\Workers\RumorJudge\RumorJudgeWorker;
use Synth\Workers\RumorScan\RumorScanWorker;
use Synth\Workers\WorkerLimits;

require_once dirname(__DIR__) . '/Fixtures/DatabaseTestCase.php';

final class WorldKnowledgeRumorWorkersTest extends DatabaseTestCase
{
    private const PLAYTHROUGH = 'pt-rumor-workers-test';
    private const SESSION = 'sess-rumor-workers-1';

    public function tearDown(): void
    {
        ConfigManager::reset();
        Database::reset();
        parent::tearDown();
    }

    /**
     * conf_schema.json validates cleanly and carries aligned Fallout 4 defaults and granular gameplay/rumor settings.
     */
    public function testSchemaContainsGranularWorldKnowledgeSettingsAndAlignedDefaults(): void
    {
        $path = dirname(__DIR__, 2) . '/conf/conf_schema.json';
        $raw = file_get_contents($path);
        self::assertIsString($raw);
        $schema = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        self::assertIsArray($schema);

        // Opt-in forced location and race defaults are aligned off and profile/NPC-scoped.
        self::assertFalse($schema['LOCATION_WORLDKNOWLEDGE']['default']);
        self::assertSame('profile', $schema['LOCATION_WORLDKNOWLEDGE']['scope']);
        self::assertFalse($schema['RACE_WORLDKNOWLEDGE']['default']);
        self::assertSame('profile', $schema['RACE_WORLDKNOWLEDGE']['scope']);

        // Shadow switches, per-NPC switches, legendary lore, prompt caps, spread days, reaches, thresholds, points.
        self::assertFalse($schema['WORLDKNOWLEDGE_UPDATES_SHADOW']['default']);
        self::assertFalse($schema['WORLDKNOWLEDGE_GAMEPLAY_SHADOW']['default']);
        self::assertTrue($schema['WORLDKNOWLEDGE_GAMEPLAY_NPC_LEARNS']['default']);
        self::assertSame('profile', $schema['WORLDKNOWLEDGE_GAMEPLAY_NPC_LEARNS']['scope']);
        self::assertTrue($schema['WORLDKNOWLEDGE_GAMEPLAY_NPC_TRACKED']['default']);
        self::assertSame('profile', $schema['WORLDKNOWLEDGE_GAMEPLAY_NPC_TRACKED']['scope']);
        self::assertTrue($schema['WORLDKNOWLEDGE_RUMORS_LEGENDARY_LORE']['default']);

        self::assertSame(3, $schema['WORLDKNOWLEDGE_RUMORS_IN_PROMPT']['default']);
        self::assertSame('profile', $schema['WORLDKNOWLEDGE_RUMORS_IN_PROMPT']['scope']);
        self::assertSame(10, $schema['WORLDKNOWLEDGE_RUMORS_MAX_AGE_DAYS']['default']);
        self::assertSame('profile', $schema['WORLDKNOWLEDGE_RUMORS_MAX_AGE_DAYS']['scope']);

        self::assertSame(1, $schema['WORLDKNOWLEDGE_RUMORS_REGION_DAYS']['default']);
        self::assertSame(2, $schema['WORLDKNOWLEDGE_RUMORS_FACTION_DAYS']['default']);
        self::assertSame(3, $schema['WORLDKNOWLEDGE_RUMORS_NEIGHBOUR_DAYS']['default']);
        self::assertSame(5, $schema['WORLDKNOWLEDGE_RUMORS_COMMON_DAYS']['default']);

        $expectedReaches = ['witnesses', 'region', 'neighbours', 'commonwealth'];
        self::assertSame($expectedReaches, $schema['WORLDKNOWLEDGE_RUMORS_REACH_MINOR']['values']);
        self::assertSame('witnesses', $schema['WORLDKNOWLEDGE_RUMORS_REACH_MINOR']['default']);
        self::assertSame('region', $schema['WORLDKNOWLEDGE_RUMORS_REACH_NOTABLE']['default']);
        self::assertSame('neighbours', $schema['WORLDKNOWLEDGE_RUMORS_REACH_MAJOR']['default']);
        self::assertSame('commonwealth', $schema['WORLDKNOWLEDGE_RUMORS_REACH_LEGENDARY']['default']);

        self::assertSame(3, $schema['WORLDKNOWLEDGE_RUMORS_THRESHOLD_NOTABLE']['default']);
        self::assertSame(6, $schema['WORLDKNOWLEDGE_RUMORS_THRESHOLD_MAJOR']['default']);
        self::assertSame(9, $schema['WORLDKNOWLEDGE_RUMORS_THRESHOLD_LEGENDARY']['default']);
        self::assertSame(2, $schema['WORLDKNOWLEDGE_RUMORS_POINTS_DEATH']['default']);
        self::assertSame(3, $schema['WORLDKNOWLEDGE_RUMORS_POINTS_MURDER']['default']);
        self::assertSame(1, $schema['WORLDKNOWLEDGE_RUMORS_POINTS_EXTRA_DEATH']['default']);
    }

    /**
     * WorldKnowledgeGameplaySettings enforces defaults, bounds, shadow isolation, and NPC -> profile -> global scope.
     */
    public function testWorldKnowledgeGameplaySettingsDefaultsBoundsAndScopedOverrides(): void
    {
        $defaults = WorldKnowledgeGameplaySettings::fromValues();
        self::assertTrue($defaults->enabled);
        self::assertFalse($defaults->shadow);
        self::assertTrue($defaults->updatesEnabled);
        self::assertFalse($defaults->updatesShadow);
        self::assertTrue($defaults->gameplayReachesPrompts());
        self::assertSame(3, $defaults->talkDays);
        self::assertSame(3, $defaults->partyDays);
        self::assertSame(50, $defaults->relationshipAffinity);
        self::assertSame(64, $defaults->maxNamesPerLevel);
        self::assertSame(['region_days' => 1, 'faction_days' => 2, 'neighbour_days' => 3, 'common_days' => 5], $defaults->rumorDays);
        self::assertSame(3, $defaults->rumorsInPrompt);
        self::assertSame(10, $defaults->rumorsMaxAgeDays);
        self::assertTrue($defaults->severity->legendaryLore);
        self::assertSame(6000, $defaults->scanLogChars);
        self::assertSame(3, $defaults->scanRumorsPerDay);

        // Out-of-range values clamp cleanly; disabled lore/books zero their per-item limits.
        $clamped = WorldKnowledgeGameplaySettings::fromValues([
            WorldKnowledgeGameplaySettings::KEY_SHADOW => 'true',
            WorldKnowledgeGameplaySettings::KEY_UPDATES_SHADOW => true,
            WorldKnowledgeGameplaySettings::KEY_KNOWS_TALK_DAYS => 999,
            WorldKnowledgeGameplaySettings::KEY_KNOWS_PARTY_DAYS => -5,
            WorldKnowledgeGameplaySettings::KEY_RUMORS_IN_PROMPT => 99,
            WorldKnowledgeGameplaySettings::KEY_RUMORS_MAX_AGE_DAYS => 0,
            WorldKnowledgeGameplaySettings::KEY_SCANNER_MAX_LOG_CHARS => 50,
            WorldKnowledgeGameplaySettings::KEY_SCANNER_MAX_PER_DAY => 99,
            WorldKnowledgeGameplaySettings::KEY_LORE_ENABLED => false,
            WorldKnowledgeGameplaySettings::KEY_LORE_PER_LINE => 8,
            WorldKnowledgeGameplaySettings::KEY_BOOKS_ENABLED => false,
            WorldKnowledgeGameplaySettings::KEY_BOOKS_TOPICS_PER_BOOK => 7,
            WorldKnowledgeGameplaySettings::KEY_RUMORS_REACH_NOTABLE => 'invalid_reach',
            // Non-ascending thresholds fall back safely to 3 / 6 / 9.
            WorldKnowledgeGameplaySettings::KEY_RUMORS_THRESHOLD_NOTABLE => 10,
            WorldKnowledgeGameplaySettings::KEY_RUMORS_THRESHOLD_MAJOR => 5,
            WorldKnowledgeGameplaySettings::KEY_RUMORS_THRESHOLD_LEGENDARY => 8,
        ]);
        self::assertFalse($clamped->gameplayReachesPrompts());
        self::assertSame(30, $clamped->talkDays);
        self::assertSame(1, $clamped->partyDays);
        self::assertSame(5, $clamped->rumorsInPrompt);
        self::assertSame(1, $clamped->rumorsMaxAgeDays);
        self::assertSame(1000, $clamped->scanLogChars);
        self::assertSame(10, $clamped->scanRumorsPerDay);
        self::assertSame(0, $clamped->lorePerLine);
        self::assertSame(0, $clamped->bookTopics);
        self::assertSame(RumorSeverity::REACH_REGION, $clamped->severity->reach(RumorSeverity::NOTABLE));
        self::assertSame(RumorSeverity::NOTABLE, $clamped->severity->fromScore(3));
        self::assertSame(RumorSeverity::MAJOR, $clamped->severity->fromScore(6));
        self::assertSame(RumorSeverity::LEGENDARY, $clamped->severity->fromScore(9));

        // Scoped NPC -> profile -> global resolution + per-NPC caching.
        self::assertTrue($defaults->learns(null, null, 'npc-1'));
        self::assertFalse($defaults->learns([WorldKnowledgeGameplaySettings::KEY_NPC_LEARNS => false], null, 'npc-2'));
        self::assertTrue($defaults->learns(
            [WorldKnowledgeGameplaySettings::KEY_NPC_LEARNS => false],
            [WorldKnowledgeGameplaySettings::KEY_NPC_LEARNS => true],
            'npc-3'
        ));
        self::assertFalse($defaults->tracked(null, [WorldKnowledgeGameplaySettings::KEY_NPC_TRACKED => false], 'npc-4'));
        self::assertSame(1, $defaults->rumorsInPromptFor([WorldKnowledgeGameplaySettings::KEY_RUMORS_IN_PROMPT => 1]));
        self::assertSame(25, $defaults->rumorsMaxAgeDaysFor(null, [WorldKnowledgeGameplaySettings::KEY_RUMORS_MAX_AGE_DAYS => 25]));

        // Verify ConfigManager-backed reachesPrompts() and updatesReachPrompts() with PG17 storage.
        $db = $this->bootDatabaseSession();
        $config = ConfigManager::shared();
        self::assertTrue(WorldKnowledgeGameplaySettings::reachesPrompts($config));
        self::assertTrue(WorldKnowledgeGameplaySettings::updatesReachPrompts($config));
        $config->setEditable(WorldKnowledgeGameplaySettings::KEY_SHADOW, true);
        $config->setEditable(WorldKnowledgeGameplaySettings::KEY_UPDATES_SHADOW, true);
        self::assertFalse(WorldKnowledgeGameplaySettings::reachesPrompts($config));
        self::assertFalse(WorldKnowledgeGameplaySettings::updatesReachPrompts($config));
        $db->close();
    }

    /**
     * RumorSeverity honors custom thresholds, point weights, per-severity reach, and spread days while preserving
     * exact Fallout 4 defaults when unset.
     */
    public function testRumorSeverityCustomThresholdsPointsReachAndSpreadDays(): void
    {
        $day = GameplayKnowledge::GAMETS_PER_DAY;
        $gamets = 10 * $day;

        // Exact defaults.
        $defaultTable = RumorSeverity::fromValues();
        self::assertSame(RumorSeverity::MINOR, $defaultTable->fromScore(2));
        self::assertSame(RumorSeverity::NOTABLE, $defaultTable->fromScore(3));
        self::assertSame(RumorSeverity::MAJOR, $defaultTable->fromScore(6));
        self::assertSame(RumorSeverity::LEGENDARY, $defaultTable->fromScore(9));
        self::assertSame(2, $defaultTable->witnessPoints(3));
        self::assertSame(1, $defaultTable->bountyPoints(40));
        self::assertSame(2, $defaultTable->bountyPoints(1000));

        $defaultMajor = RumorSeverity::rate(6, $gamets, 'diamond_city', ['commonwealth'], $defaultTable);
        self::assertSame(RumorSeverity::MAJOR, $defaultMajor['severity']);
        self::assertSame($gamets + 30 * $day, $defaultMajor['expires']);
        self::assertSame([
            ['after' => $gamets + $day, 'tags' => ['diamond_city']],
            ['after' => $gamets + 3 * $day, 'tags' => ['commonwealth']],
        ], $defaultMajor['spread']);

        // Custom overrides: lower thresholds, custom reach, custom spread days, and common_days = 0 disabling global step.
        $custom = RumorSeverity::fromValues([
            WorldKnowledgeGameplaySettings::KEY_RUMORS_THRESHOLD_NOTABLE => 2,
            WorldKnowledgeGameplaySettings::KEY_RUMORS_THRESHOLD_MAJOR => 4,
            WorldKnowledgeGameplaySettings::KEY_RUMORS_THRESHOLD_LEGENDARY => 6,
            WorldKnowledgeGameplaySettings::KEY_RUMORS_POINTS_RUMOR => 2,
            WorldKnowledgeGameplaySettings::KEY_RUMORS_POINTS_PROFILED => 3,
            WorldKnowledgeGameplaySettings::KEY_RUMORS_REACH_MINOR => RumorSeverity::REACH_REGION,
            WorldKnowledgeGameplaySettings::KEY_RUMORS_REACH_NOTABLE => RumorSeverity::REACH_WITNESSES,
            WorldKnowledgeGameplaySettings::KEY_RUMORS_REGION_DAYS => 2,
            WorldKnowledgeGameplaySettings::KEY_RUMORS_NEIGHBOUR_DAYS => 4,
            WorldKnowledgeGameplaySettings::KEY_RUMORS_COMMON_DAYS => 0,
            WorldKnowledgeGameplaySettings::KEY_RUMORS_LIFETIME_MAJOR => 45,
        ]);
        self::assertSame(RumorSeverity::MAJOR, $custom->fromScore(4));
        self::assertSame(RumorSeverity::LEGENDARY, $custom->fromScore(6));
        self::assertSame(5, RumorSeverity::score('rumor', true, false, false, 1, $custom));

        // Notable reach overridden to witnesses -> no spread steps.
        self::assertSame([], $custom->spreadFor(RumorSeverity::NOTABLE, $gamets, 'diamond_city', ['commonwealth']));
        // Minor reach overridden to region with region_days=2.
        self::assertSame(
            [['after' => $gamets + 2 * $day, 'tags' => ['diamond_city']]],
            $custom->spreadFor(RumorSeverity::MINOR, $gamets, 'diamond_city', ['commonwealth'])
        );
        // Legendary with common_days = 0 spreads to place and own region, never to other DLC regions.
        self::assertSame([
            ['after' => $gamets + 2 * $day, 'tags' => ['diamond_city']],
            ['after' => $gamets + 2 * $day, 'tags' => ['commonwealth']],
        ], $custom->spreadFor(RumorSeverity::LEGENDARY, $gamets, 'diamond_city', ['commonwealth']));

        // capPlan respects configured reach steps.
        $fullPlan = [
            RumorSeverity::STEP_REGION => 'diamond_city',
            RumorSeverity::STEP_FACTION => 'minutemen',
            RumorSeverity::STEP_NEIGHBOUR => 'commonwealth',
            RumorSeverity::STEP_COMMON => 'all',
        ];
        self::assertSame([], $custom->capPlan($fullPlan, RumorSeverity::NOTABLE));
        self::assertSame(
            [RumorSeverity::STEP_REGION => 'diamond_city', RumorSeverity::STEP_FACTION => 'minutemen'],
            $custom->capPlan($fullPlan, RumorSeverity::MINOR)
        );
    }

    /**
     * RumorJudgeWorker asks 2 closed questions (spread|none + severity) with a 0.5 confidence floor:
     * upgrades minor -> major, downgrades major -> minor, suppresses on none, and falls back to score severity on <0.5.
     */
    public function testRumorJudgeWorkerTwoQuestionVerdictsInPostgres(): void
    {
        $db = $this->bootDatabaseSession();
        $day = GameplayKnowledge::GAMETS_PER_DAY;
        $nowGamets = 10 * $day;
        $this->seedActiveLoad($db, $nowGamets, 'Commonwealth');

        // Insert 5 undecided rumors (ordered newest first by gamets so h1..h5 map deterministically).
        $idUpgrade = $this->insertFact($db, 'fact:upgrade', 'minor', 2, $nowGamets - 1000, [], 'rumor:sole_survivor:diamond_city', 'Minor rumor upgraded to major.');
        $idDowngrade = $this->insertFact($db, 'fact:downgrade', 'major', 6, $nowGamets - 2000, [
            ['after' => $nowGamets - 2000 + $day, 'tags' => ['diamond_city']],
            ['after' => $nowGamets - 2000 + 3 * $day, 'tags' => ['commonwealth']],
        ], 'crime:assault:diamond_city', 'Major rumor downgraded to minor.');
        $idSuppress = $this->insertFact($db, 'fact:suppress', 'notable', 3, $nowGamets - 3000, [
            ['after' => $nowGamets - 3000 + $day, 'tags' => ['goodneighbor']],
        ], 'crime:theft:goodneighbor', 'Trivial rumor suppressed by judge.');
        $idLowConfSize = $this->insertFact($db, 'fact:lowsize', 'notable', 4, $nowGamets - 4000, [
            ['after' => $nowGamets - 4000 + $day, 'tags' => ['sanctuary']],
        ], 'rumor:sole_survivor:sanctuary', 'Spread confirmed but size below 0.5 floor.');
        $idTiedSpread = $this->insertFact($db, 'fact:tied', 'notable', 4, $nowGamets - 5000, [
            ['after' => $nowGamets - 5000 + $day, 'tags' => ['bunker_hill']],
        ], 'rumor:sole_survivor:bunker_hill', 'Spread tied at 0.5/0.5 keeps score severity.');

        $capturedQuestions = [];
        $decider = static function (string $stateJson, array $questions, float $timeout) use (&$capturedQuestions): array {
            $capturedQuestions = $questions;
            $state = json_decode($stateJson, true, 12, JSON_THROW_ON_ERROR);
            self::assertSame('Commonwealth', $state['setting']);
            self::assertCount(5, $state['news']);

            return [
                // h1 ($idUpgrade): minor -> major
                'h1_spread' => ['spread' => 0.9, 'none' => 0.1],
                'h1_size' => ['minor' => 0.05, 'notable' => 0.05, 'major' => 0.85, 'legendary' => 0.05],
                // h2 ($idDowngrade): major -> minor
                'h2_spread' => ['spread' => 0.8, 'none' => 0.2],
                'h2_size' => ['minor' => 0.8, 'notable' => 0.1, 'major' => 0.05, 'legendary' => 0.05],
                // h3 ($idSuppress): none -> suppressed
                'h3_spread' => ['spread' => 0.15, 'none' => 0.85],
                'h3_size' => ['minor' => 0.7, 'notable' => 0.2, 'major' => 0.05, 'legendary' => 0.05],
                // h4 ($idLowConfSize): spread ok, size top share 0.35 < 0.5 -> falls back to score severity (notable)
                'h4_spread' => ['spread' => 0.8, 'none' => 0.2],
                'h4_size' => ['minor' => 0.2, 'notable' => 0.2, 'major' => 0.35, 'legendary' => 0.25],
                // h5 ($idTiedSpread): spread tied 0.5/0.5 -> falls back to score severity (notable)
                'h5_spread' => ['spread' => 0.5, 'none' => 0.5],
                'h5_size' => ['minor' => 0.0, 'notable' => 0.0, 'major' => 0.0, 'legendary' => 1.0],
            ];
        };

        $settings = WorldKnowledgeGameplaySettings::fromValues([
            WorldKnowledgeGameplaySettings::KEY_ENABLED => true,
            WorldKnowledgeGameplaySettings::KEY_RUMORS_ENABLED => true,
            WorldKnowledgeGameplaySettings::KEY_RUMORS_JUDGE => true,
        ]);

        $worker = new RumorJudgeWorker(
            runtime: static fn (): object => $db,
            decide: $decider,
            settings: $settings,
        );
        self::assertSame(1, $worker->pendingUnits());
        $report = $worker->run(new WorkerLimits(maxUnits: 1));
        self::assertSame(1, $report->unitsDone);
        self::assertSame(0, $report->unitsFailed);
        self::assertSame([], $report->errors);

        // Verify 2 questions per rumor (10 total) were asked.
        self::assertCount(10, $capturedQuestions);
        self::assertArrayHasKey('h1_spread', $capturedQuestions);
        self::assertArrayHasKey('h1_size', $capturedQuestions);

        // 1) Upgraded minor -> major: spread populated, expiry extended to 30 days.
        $rowUpgrade = $this->fetchFact($db, $idUpgrade);
        self::assertSame('spread', $rowUpgrade['judge']);
        self::assertSame('major', $rowUpgrade['severity']);
        self::assertFalse($rowUpgrade['suppressed']);
        self::assertSame(($nowGamets - 1000) + 30 * $day, $rowUpgrade['expires_gamets']);
        self::assertCount(2, $rowUpgrade['spread']);
        self::assertSame(['diamond_city', 'commonwealth'], $rowUpgrade['spread_tags']);

        // 2) Downgraded major -> minor: spread cleared, expiry trimmed to 2 days.
        $rowDowngrade = $this->fetchFact($db, $idDowngrade);
        self::assertSame('spread', $rowDowngrade['judge']);
        self::assertSame('minor', $rowDowngrade['severity']);
        self::assertFalse($rowDowngrade['suppressed']);
        self::assertSame(($nowGamets - 2000) + 2 * $day, $rowDowngrade['expires_gamets']);
        self::assertSame([], $rowDowngrade['spread']);
        self::assertSame([], $rowDowngrade['spread_tags']);

        // 3) Suppressed on none.
        $rowSuppress = $this->fetchFact($db, $idSuppress);
        self::assertSame('none', $rowSuppress['judge']);
        self::assertSame('minor', $rowSuppress['severity']);
        self::assertTrue($rowSuppress['suppressed']);
        self::assertSame([], $rowSuppress['spread']);

        // 4) Below 0.5 size confidence -> keeps score severity (notable).
        $rowLowSize = $this->fetchFact($db, $idLowConfSize);
        self::assertSame('spread', $rowLowSize['judge']);
        self::assertSame('notable', $rowLowSize['severity']);
        self::assertFalse($rowLowSize['suppressed']);
        self::assertSame(($nowGamets - 4000) + 7 * $day, $rowLowSize['expires_gamets']);

        // 5) Tied spread -> keeps score severity (notable).
        $rowTied = $this->fetchFact($db, $idTiedSpread);
        self::assertSame('spread', $rowTied['judge']);
        self::assertSame('notable', $rowTied['severity']);
        self::assertFalse($rowTied['suppressed']);

        $db->close();
    }

    /**
     * RumorJudgeWorker leaves fresh rumors undecided on provider failure, auto-publishes rumors >= 10 minutes old by
     * score without calling the provider, and respects legendary_lore during rumor retirement.
     */
    public function testRumorJudgeWorkerRetryWindowAutoPublishAndLegendaryLoreRetention(): void
    {
        $db = $this->bootDatabaseSession();
        $day = GameplayKnowledge::GAMETS_PER_DAY;
        $nowGamets = 20 * $day;
        $this->seedActiveLoad($db, $nowGamets, 'Commonwealth');

        $freshId = $this->insertFact($db, 'fact:fresh', 'notable', 4, $nowGamets - 1000, [
            ['after' => $nowGamets - 1000 + $day, 'tags' => ['diamond_city']],
        ], 'rumor:sole_survivor:diamond_city', 'Fresh rumor waits for retry on provider error.');

        $agedId = $this->insertFact($db, 'fact:aged', 'major', 7, $nowGamets - 2000, [
            ['after' => $nowGamets - 2000 + $day, 'tags' => ['diamond_city']],
            ['after' => $nowGamets - 2000 + 3 * $day, 'tags' => ['commonwealth']],
        ], 'rumor:sole_survivor:diamond_city', 'Aged rumor past 10-minute retry window publishes by score.');

        // Backdate created_at of $agedId beyond RETRY_SECONDS (600s).
        $db->execQuery("UPDATE public.core_worldknowledge_fact SET created_at = now() - interval '11 minutes' WHERE id = {$agedId}");

        $askedTexts = [];
        $failingDecider = static function (string $stateJson) use (&$askedTexts): array {
            $decoded = json_decode($stateJson, true, 12, JSON_THROW_ON_ERROR);
            foreach ($decoded['news'] as $item) {
                $askedTexts[] = $item['news'];
            }
            throw new RuntimeException('transport');
        };

        $settings = WorldKnowledgeGameplaySettings::fromValues([
            WorldKnowledgeGameplaySettings::KEY_ENABLED => true,
            WorldKnowledgeGameplaySettings::KEY_RUMORS_ENABLED => true,
            WorldKnowledgeGameplaySettings::KEY_RUMORS_JUDGE => true,
        ]);

        $worker = new RumorJudgeWorker(
            runtime: static fn (): object => $db,
            decide: $failingDecider,
            settings: $settings,
        );
        $report = $worker->run(new WorkerLimits(maxUnits: 1));
        self::assertSame(1, $report->unitsDone);

        // Only the fresh rumor was sent to the failing provider; the aged rumor auto-published by score!
        self::assertSame(['Fresh rumor waits for retry on provider error.'], $askedTexts);

        $freshRow = $this->fetchFact($db, $freshId);
        self::assertNull($freshRow['judge']);
        self::assertFalse($freshRow['suppressed']);

        $agedRow = $this->fetchFact($db, $agedId);
        self::assertSame('spread', $agedRow['judge']);
        self::assertSame('major', $agedRow['severity']);
        self::assertFalse($agedRow['suppressed']);
        self::assertSame(($nowGamets - 2000) + 30 * $day, $agedRow['expires_gamets']);

        // Now test retirement respecting legendary_lore = true vs false.
        $expiredNotable = $this->insertFact($db, 'fact:exp_notable', 'notable', 3, $day, [], null, 'Expired notable rumor.', $day + 2 * $day);
        $expiredLegendary = $this->insertFact($db, 'fact:exp_legendary', 'legendary', 10, $day, [], null, 'Expired legendary rumor.', $day + 2 * $day);

        $retireKeepLore = WorldKnowledgeGameplaySettings::fromValues([
            WorldKnowledgeGameplaySettings::KEY_ENABLED => true,
            WorldKnowledgeGameplaySettings::KEY_RUMORS_JUDGE => false,
            WorldKnowledgeGameplaySettings::KEY_RUMORS_RETIRE_AFTER_DAYS => 5,
            WorldKnowledgeGameplaySettings::KEY_RUMORS_LEGENDARY_LORE => true,
        ]);
        $retireWorker1 = new RumorJudgeWorker(runtime: static fn (): object => $db, settings: $retireKeepLore);
        self::assertSame(1, $retireWorker1->pendingUnits());
        $retireWorker1->run(new WorkerLimits(maxUnits: 1));
        self::assertNull($this->fetchFact($db, $expiredNotable));
        self::assertNotNull($this->fetchFact($db, $expiredLegendary), 'Legendary rumor must stay preserved when legendary_lore is on.');

        $retireDropLore = WorldKnowledgeGameplaySettings::fromValues([
            WorldKnowledgeGameplaySettings::KEY_ENABLED => true,
            WorldKnowledgeGameplaySettings::KEY_RUMORS_JUDGE => false,
            WorldKnowledgeGameplaySettings::KEY_RUMORS_RETIRE_AFTER_DAYS => 5,
            WorldKnowledgeGameplaySettings::KEY_RUMORS_LEGENDARY_LORE => false,
        ]);
        $retireWorker2 = new RumorJudgeWorker(runtime: static fn (): object => $db, settings: $retireDropLore);
        self::assertSame(1, $retireWorker2->pendingUnits());
        $retireWorker2->run(new WorkerLimits(maxUnits: 1));
        self::assertNull($this->fetchFact($db, $expiredLegendary), 'Legendary rumor retires once legendary_lore is off.');

        $db->close();
    }

    /**
     * RumorScanWorker loads templates/scan.md, lists live rumors from the past 7 days, renews an existing live rumor
     * via same_as without duplicating, creates a new rumor, and records cleanly under shadow mode without prompt leak.
     */
    public function testRumorScanWorkerLoadsTemplateRenewsSameAsCreatesNewAndRespectsShadowMode(): void
    {
        $db = $this->bootDatabaseSession();
        $day = GameplayKnowledge::GAMETS_PER_DAY;
        $day2Gamets = 2 * $day + 500_000;
        $day4Gamets = 4 * $day + 500_000;
        $day5Gamets = 5 * $day + 500_000;

        // Seed active session on day 5 with saved history dialogue on finished day 4 at Diamond City.
        $this->seedActiveLoadWithDay4Dialogue($db, $day4Gamets, $day5Gamets);

        // Seed an existing live rumor from day 2 (within past 7 game days of day 4).
        $originalExpiry = $day2Gamets + 7 * $day;
        $liveId = $this->insertFact(
            $db,
            'rumor:day2:existing',
            'notable',
            3,
            $day2Gamets,
            [['after' => $day2Gamets + $day, 'tags' => ['diamond_city']]],
            null,
            '{{player}} claims to be General of the Minutemen.',
            $originalExpiry
        );

        // Enable shadow mode in DB config too, verifying prompt isolation.
        $config = ConfigManager::shared();
        $config->setEditable(WorldKnowledgeGameplaySettings::KEY_ENABLED, true);
        $config->setEditable(WorldKnowledgeGameplaySettings::KEY_SHADOW, true);
        $config->setEditable(WorldKnowledgeGameplaySettings::KEY_SCANNER_ENABLED, true);
        self::assertFalse(WorldKnowledgeGameplaySettings::reachesPrompts($config), 'Shadow mode must keep gameplay knowledge out of prompts.');

        $capturedPrompt = '';
        $fakeCompletion = static function (array $messages) use (&$capturedPrompt, $liveId): string {
            $capturedPrompt = (string) ($messages[0]['content'] ?? '');

            return json_encode([
                'rumors' => [
                    [
                        'text' => '',
                        'subject' => 'Nate',
                        'place' => 'Diamond City',
                        'severity' => 'notable',
                        'same_as' => $liveId,
                    ],
                    [
                        'text' => 'Nate threatened Mayor McDonough in Diamond City market.',
                        'subject' => 'Nate',
                        'place' => 'Diamond City',
                        'severity' => 'major',
                        'same_as' => null,
                    ],
                ],
            ], JSON_THROW_ON_ERROR);
        };

        $settings = WorldKnowledgeGameplaySettings::load($config);
        self::assertTrue($settings->shadow);
        self::assertFalse($settings->gameplayReachesPrompts());

        $worker = new RumorScanWorker(
            runtime: static fn (): object => $db,
            complete: $fakeCompletion,
            settings: $settings,
        );
        self::assertSame(1, $worker->pendingUnits());
        $report = $worker->run(new WorkerLimits(maxUnits: 1));
        self::assertSame(1, $report->unitsDone);
        self::assertSame(0, $report->unitsFailed);
        self::assertSame([], $report->errors);

        // Verify template loading and prompt contents (live rumor from past 7 days included, Fallout 4 wording).
        self::assertStringContainsString('# Rumors of the day', $capturedPrompt);
        self::assertStringContainsString('## Rumors already going around', $capturedPrompt);
        self::assertStringContainsString("- #{$liveId}: Nate claims to be General of the Minutemen.", $capturedPrompt);
        self::assertStringContainsString('same_as', $capturedPrompt);
        self::assertStringContainsString('Commonwealth', $capturedPrompt);

        // Verify existing live rumor was renewed IN PLACE without creating a duplicate row.
        $renewedRow = $this->fetchFact($db, $liveId);
        self::assertSame($day4Gamets, $renewedRow['renewed_gamets']);
        self::assertSame($day4Gamets + 7 * $day, $renewedRow['expires_gamets']);
        self::assertGreaterThan($originalExpiry, $renewedRow['expires_gamets']);
        self::assertSame('scan-renew:' . $liveId, $renewedRow['renew_key']);
        self::assertContains('piper', $renewedRow['audience_tags']);

        $allRows = $db->fetchAll(
            "SELECT id, rule, severity, fact_text, source_key FROM public.core_worldknowledge_fact
              WHERE playthrough_id = '" . self::PLAYTHROUGH . "' ORDER BY id"
        );
        // Exactly 2 rows total: the renewed original row + 1 brand-new rumor (0 duplicates!).
        self::assertCount(2, $allRows);
        self::assertSame($liveId, (int) $allRows[0]['id']);
        self::assertSame('rumor', $allRows[1]['rule']);
        self::assertSame('major', $allRows[1]['severity']);
        self::assertSame('{{player}} threatened Mayor McDonough in Diamond City market.', $allRows[1]['fact_text']);

        // Day 4 scan marker stored; second run has 0 pending units.
        self::assertSame(0, $worker->pendingUnits());

        // Missing template directory throws RuntimeException clearly.
        $broken = new RumorScanWorker(
            runtime: static fn (): object => $db,
            complete: $fakeCompletion,
            templateDirectory: sys_get_temp_dir() . '/nonexistent-rumor-scan-templates-' . bin2hex(random_bytes(4)),
            settings: $settings,
        );
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The rumor scanner template is missing.');
        $broken->renderPrompt(['day' => 4, 'gamets' => $day4Gamets], '- [12:00] test', [], 'Nate', 3);

        $db->close();
    }

    /**
     * RumorJudgeWorker::buildDecider() / buildChoiceQuestion() constructs valid ChoiceQuestion objects for both
     * h1_spread (using allowNone + noneDescription) and h1_size, skips h<n>_size when h<n>_spread decides "none",
     * and throws RuntimeException on all non-model ChoiceResult fallback reasons so fresh rumors stay undecided.
     */
    public function testRumorJudgeBuildDeciderChoiceQuestionsSkipSizeOnNoneAndRetryFallbackReasons(): void
    {
        $db = $this->bootDatabaseSession();
        $day = GameplayKnowledge::GAMETS_PER_DAY;
        $nowGamets = 15 * $day;
        $this->seedActiveLoad($db, $nowGamets, 'Commonwealth');

        $idSpread = $this->insertFact(
            $db,
            'fact:decider:spread',
            'minor',
            2,
            $nowGamets - 1000,
            [],
            'rumor:sole_survivor:concord',
            '{{player}} defeated a Deathclaw in Concord.'
        );
        $idNone = $this->insertFact(
            $db,
            'fact:decider:none',
            'notable',
            3,
            $nowGamets - 2000,
            [['after' => $nowGamets - 2000 + $day, 'tags' => ['diamond_city']]],
            'rumor:sole_survivor:diamond_city',
            '{{player}} bought a bottle of purified water.'
        );

        [$stateJson, $questions, $timeoutSeconds] = RumorJudgeWorker::questions([
            [
                'id' => $idSpread,
                'rule' => 'rumor',
                'severity' => 'minor',
                'fact_text' => '{{player}} defeated a Deathclaw in Concord.',
                'audience_tags' => ['preston_garvey'],
                'spread' => [],
                'renew_key' => 'rumor:sole_survivor:concord',
            ],
            [
                'id' => $idNone,
                'rule' => 'rumor',
                'severity' => 'notable',
                'fact_text' => '{{player}} bought a bottle of purified water.',
                'audience_tags' => ['piper'],
                'spread' => [],
                'renew_key' => 'rumor:sole_survivor:diamond_city',
            ],
        ], 'Nate');
        $context = json_decode($stateJson, true, 12, JSON_THROW_ON_ERROR);

        // Verify ChoiceQuestion construction for h1_spread (allowNone: true, "none" omitted from options) and h1_size.
        $spreadQuestion = RumorJudgeWorker::buildChoiceQuestion('h1_spread', $questions['h1_spread'], $context, 8000);
        self::assertTrue($spreadQuestion->allowNone);
        self::assertSame($questions['h1_spread']['criteria'][ChoiceQuestion::NONE], $spreadQuestion->noneDescription);
        self::assertSame(['spread'], array_column($spreadQuestion->options, 'id'));
        self::assertSame(['spread', 'none'], $spreadQuestion->ids());
        self::assertSame('spread', $spreadQuestion->fallback);

        $sizeQuestion = RumorJudgeWorker::buildChoiceQuestion('h1_size', $questions['h1_size'], $context, 8000);
        self::assertFalse($sizeQuestion->allowNone);
        self::assertNull($sizeQuestion->noneDescription);
        self::assertSame(['minor', 'notable', 'major', 'legendary'], array_column($sizeQuestion->options, 'id'));
        self::assertSame(['minor', 'notable', 'major', 'legendary'], $sizeQuestion->ids());

        // Exercise deciderForChoice() with a real TypedChoice chat lane: h1 spreads -> major; h2 is none -> skips h2_size.
        $askedQuestionIds = [];
        $typedChoice = new TypedChoice(complete: static function (array $messages, int $limitMs, ChoiceQuestion $q) use (&$askedQuestionIds): string {
            $askedQuestionIds[] = $q->questionId;

            return match ($q->questionId) {
                'h1_spread' => '{"o1": 90, "none": 10}',
                'h1_size' => '{"o1": 5, "o2": 10, "o3": 80, "o4": 5}',
                'h2_spread' => '{"o1": 10, "none": 90}',
                default => throw new RuntimeException('Unexpected question: ' . $q->questionId),
            };
        });

        $settings = WorldKnowledgeGameplaySettings::fromValues([
            WorldKnowledgeGameplaySettings::KEY_ENABLED => true,
            WorldKnowledgeGameplaySettings::KEY_RUMORS_ENABLED => true,
            WorldKnowledgeGameplaySettings::KEY_RUMORS_JUDGE => true,
        ]);
        $worker = new RumorJudgeWorker(
            runtime: static fn (): object => $db,
            decide: RumorJudgeWorker::deciderForChoice($typedChoice),
            settings: $settings,
        );
        $report = $worker->run(new WorkerLimits(maxUnits: 1));
        self::assertSame(1, $report->unitsDone);
        self::assertSame(0, $report->unitsFailed);
        self::assertSame(['h1_spread', 'h1_size', 'h2_spread'], $askedQuestionIds, 'h2_size must be skipped when h2_spread already decided none.');

        $rowSpread = $this->fetchFact($db, $idSpread);
        self::assertSame('spread', $rowSpread['judge']);
        self::assertSame('major', $rowSpread['severity']);
        self::assertFalse($rowSpread['suppressed']);

        $rowNone = $this->fetchFact($db, $idNone);
        self::assertSame('none', $rowNone['judge']);
        self::assertSame('minor', $rowNone['severity']);
        self::assertTrue($rowNone['suppressed']);

        // Every non-model fallback reason must throw RuntimeException so fresh rumors defer into the 10-minute retry window.
        $fallbackCases = [
            ChoiceResult::REASON_INVALID_ANSWER => [new TypedChoice(complete: static fn (): string => 'not valid json'), null],
            ChoiceResult::REASON_NO_CONNECTOR => [new TypedChoice(), null],
            ChoiceResult::REASON_DISABLED => [new TypedChoice(complete: static fn (): string => '{"o1": 90, "none": 10}', enabled: false), null],
            ChoiceResult::REASON_CANCELLED => [new TypedChoice(complete: static fn (): string => '{"o1": 90, "none": 10}'), static fn (): bool => true],
            ChoiceResult::REASON_CALL_FAILED => [new TypedChoice(complete: static fn (): string => throw new RuntimeException('http_error')), null],
            ChoiceResult::REASON_TIMEOUT => [new TypedChoice(complete: static fn (): string => throw new RuntimeException('timeout')), null],
        ];
        foreach ($fallbackCases as $reason => [$service, $cancelWhen]) {
            $decider = RumorJudgeWorker::deciderForChoice($service, $cancelWhen);
            $caught = null;
            try {
                $decider($stateJson, $questions, $timeoutSeconds);
            } catch (RuntimeException $exception) {
                $caught = $exception;
            }
            self::assertInstanceOf(RuntimeException::class, $caught, "Expected RuntimeException for fallback reason {$reason}.");
        }

        // Verify a fresh rumor stays undecided (judge IS NULL) when TypedChoice returns REASON_INVALID_ANSWER.
        $idDeferred = $this->insertFact(
            $db,
            'fact:decider:deferred',
            'notable',
            4,
            $nowGamets - 500,
            [['after' => $nowGamets - 500 + $day, 'tags' => ['concord']]],
            'rumor:sole_survivor:concord',
            'Fresh rumor deferred on invalid decision answer.'
        );
        $invalidWorker = new RumorJudgeWorker(
            runtime: static fn (): object => $db,
            decide: RumorJudgeWorker::deciderForChoice(new TypedChoice(complete: static fn (): string => 'malformed')),
            settings: $settings,
        );
        $invalidReport = $invalidWorker->run(new WorkerLimits(maxUnits: 1));
        self::assertSame(0, $invalidReport->unitsDone);
        self::assertSame(1, $invalidReport->unitsFailed);
        $deferredRow = $this->fetchFact($db, $idDeferred);
        self::assertNull($deferredRow['judge'], 'Fresh rumor must remain unjudged on invalid_answer fallback.');

        // Directly exercise private buildDecider() with a configured chat connector in PG17.
        $connectorRow = $db->fetchOne(
            "INSERT INTO public.core_llm_connector (label, driver, url, model, reasoning_model, metadata)
             VALUES ('Test Decision Chat', 'openaijson', 'http://127.0.0.1:9/v1/chat/completions', 'loopback-model', 0, '{}'::jsonb)
             RETURNING id"
        );
        $connectorId = (int) $connectorRow['id'];
        \Synth\Managers\ConfigManager\RuntimeConfig::set('DECISIONS_ENABLED', true);
        \Synth\Managers\ConfigManager\RuntimeConfig::set('CORE_CONNECTOR_SMALL', $connectorId);

        $directWorker = new RumorJudgeWorker(runtime: static fn (): object => $db, settings: $settings);
        $buildDeciderMethod = new ReflectionMethod(RumorJudgeWorker::class, 'buildDecider');
        $builtClosure = $buildDeciderMethod->invoke($directWorker);
        self::assertInstanceOf(\Closure::class, $builtClosure);

        // Switching DECISIONS_ENABLED off causes DecisionRoute::choice() inside buildDecider() to return REASON_DISABLED
        // after building h1_spread ChoiceQuestion cleanly (no InvalidArgumentException).
        \Synth\Managers\ConfigManager\RuntimeConfig::set('DECISIONS_ENABLED', false);
        $caughtDisabled = null;
        try {
            $builtClosure($stateJson, $questions, $timeoutSeconds);
        } catch (RuntimeException $exception) {
            $caughtDisabled = $exception;
        }
        self::assertInstanceOf(RuntimeException::class, $caughtDisabled);
        self::assertSame(ChoiceResult::REASON_DISABLED, $caughtDisabled->getMessage());

        $db->close();
    }

    /**
     * RumorScanWorker rejects cross-playthrough and bogus same_as proposals (both empty and non-empty text) with 0
     * renewals and 0 new rows, and guards against stamping a rumor as renewed on its own creation day.
     */
    public function testRumorScanRejectsCrossPlaythroughAndBogusSameAsAndGuardsCreationDay(): void
    {
        $db = $this->bootDatabaseSession();
        $day = GameplayKnowledge::GAMETS_PER_DAY;
        $day4EarlyGamets = 4 * $day + 100_000;
        $day4LateGamets = 4 * $day + 500_000;
        $day5Gamets = 5 * $day + 500_000;

        $this->seedActiveLoadWithDay4Dialogue($db, $day4LateGamets, $day5Gamets);

        // Seed a live rumor in a DIFFERENT playthrough so its numeric ID is valid in PG but foreign to self::PLAYTHROUGH.
        $otherPlaythrough = 'pt-other-playthrough';
        $db->execQuery("DELETE FROM public.core_worldknowledge_fact WHERE playthrough_id = '{$otherPlaythrough}'");
        WorldKnowledgeGameplay::addFact(
            null,
            $otherPlaythrough,
            GameplayLearning::PLAYER_TAG,
            'the Sole Survivor',
            'rumor',
            '{{player}} saved another settlement.',
            ['piper'],
            [['after' => $day4EarlyGamets + $day, 'tags' => ['diamond_city']]],
            'rumor:other:foreign',
            $day4EarlyGamets - 2 * $day,
            ['severity' => 'notable', 'score' => 3, 'expires' => $day4EarlyGamets + 5 * $day],
            null
        );
        $otherRow = $db->fetchOne(
            "SELECT id FROM public.core_worldknowledge_fact WHERE playthrough_id = '{$otherPlaythrough}' AND source_key = 'rumor:other:foreign'"
        );
        $otherPlaythroughId = (int) $otherRow['id'];

        // Seed a rumor created earlier on Day 4 (same game day being scanned) in self::PLAYTHROUGH.
        $creationDayExpiry = $day4EarlyGamets + 7 * $day;
        $sameDayId = $this->insertFact(
            $db,
            'rumor:day4:early',
            'notable',
            3,
            $day4EarlyGamets,
            [['after' => $day4EarlyGamets + $day, 'tags' => ['diamond_city']]],
            null,
            '{{player}} rallied settlers in Diamond City.',
            $creationDayExpiry
        );

        // Unit-check parseProposals(): bogus and foreign same_as values with empty OR non-empty text produce 0 proposals.
        $load = ['playthrough_id' => self::PLAYTHROUGH, 'player' => 'Nate', 'worldspace' => 'Commonwealth'];
        $dayPayload = [
            'gamets' => $day4LateGamets,
            'lines' => [['location' => 'Diamond City']],
            'hearers' => ['Piper'],
        ];
        $liveRumors = [['id' => $sameDayId, 'fact_text' => '{{player}} rallied settlers in Diamond City.']];
        $bogusAnswer = json_encode([
            'rumors' => [
                ['same_as' => $otherPlaythroughId, 'text' => '', 'subject' => 'Nate', 'place' => 'Diamond City', 'severity' => 'notable'],
                ['same_as' => $otherPlaythroughId, 'text' => 'Nate raided another playthrough.', 'subject' => 'Nate', 'place' => 'Diamond City', 'severity' => 'major'],
                ['same_as' => 999999, 'text' => 'Nate invented a fake ID.', 'subject' => 'Nate', 'place' => 'Diamond City', 'severity' => 'notable'],
                ['same_as' => '#bogus', 'text' => 'Nate passed a bogus tag.', 'subject' => 'Nate', 'place' => 'Diamond City', 'severity' => 'minor'],
                ['same_as' => '0', 'text' => 'Nate passed zero.', 'subject' => 'Nate', 'place' => 'Diamond City', 'severity' => 'minor'],
                ['same_as' => -5, 'text' => 'Nate passed negative.', 'subject' => 'Nate', 'place' => 'Diamond City', 'severity' => 'minor'],
                ['same_as' => '   ', 'text' => 'Nate passed spaces.', 'subject' => 'Nate', 'place' => 'Diamond City', 'severity' => 'minor'],
                ['same_as' => true, 'text' => 'Nate passed true.', 'subject' => 'Nate', 'place' => 'Diamond City', 'severity' => 'minor'],
            ],
        ], JSON_THROW_ON_ERROR);
        self::assertSame([], RumorScanWorker::parseProposals($bogusAnswer, 10, $load, $dayPayload, $liveRumors, $db));

        // End-to-end PG17 scan returning cross-playthrough same_as (empty + non-empty text), bogus same_as, and same-day same_as.
        $fakeCompletion = static fn (): string => json_encode([
            'rumors' => [
                [
                    'same_as' => $otherPlaythroughId,
                    'text' => 'Nate raided another playthrough.',
                    'subject' => 'Nate',
                    'place' => 'Diamond City',
                    'severity' => 'major',
                ],
                [
                    'same_as' => '#999999',
                    'text' => '',
                    'subject' => 'Nate',
                    'place' => 'Diamond City',
                    'severity' => 'notable',
                ],
                [
                    'same_as' => $sameDayId,
                    'text' => '',
                    'subject' => 'Nate',
                    'place' => 'Diamond City',
                    'severity' => 'notable',
                ],
            ],
        ], JSON_THROW_ON_ERROR);

        $settings = WorldKnowledgeGameplaySettings::fromValues([
            WorldKnowledgeGameplaySettings::KEY_ENABLED => true,
            WorldKnowledgeGameplaySettings::KEY_RUMORS_ENABLED => true,
            WorldKnowledgeGameplaySettings::KEY_SCANNER_ENABLED => true,
            WorldKnowledgeGameplaySettings::KEY_SCANNER_MAX_PER_DAY => 5,
        ]);

        $worker = new RumorScanWorker(
            runtime: static fn (): object => $db,
            complete: $fakeCompletion,
            settings: $settings,
        );
        $report = $worker->run(new WorkerLimits(maxUnits: 1));
        self::assertSame(1, $report->unitsDone);
        self::assertSame(0, $report->unitsFailed);

        // 0 new rows created in self::PLAYTHROUGH (only the original creation-day row remains).
        $allRows = $db->fetchAll(
            "SELECT id FROM public.core_worldknowledge_fact WHERE playthrough_id = '" . self::PLAYTHROUGH . "' ORDER BY id"
        );
        self::assertCount(1, $allRows);
        self::assertSame($sameDayId, (int) $allRows[0]['id']);

        // Creation-day rumor must NOT be stamped as renewed on its creation day.
        $sameDayRow = $this->fetchFact($db, $sameDayId);
        self::assertNull($sameDayRow['renewed_gamets']);
        self::assertSame($creationDayExpiry, $sameDayRow['expires_gamets']);
        self::assertNull($sameDayRow['renew_key']);

        // Foreign playthrough row must remain completely untouched.
        $otherAfter = $this->fetchFact($db, $otherPlaythroughId);
        self::assertNull($otherAfter['renewed_gamets']);
        self::assertNull($otherAfter['renew_key']);

        $db->execQuery("DELETE FROM public.core_worldknowledge_fact WHERE playthrough_id = '{$otherPlaythrough}'");
        $db->close();
    }

    /**
     * WorldKnowledgeGameplaySettings::learns() and tracked() treat empty and whitespace-only cache keys as uncached
     * so they never poison subsequent callers across distinct profiles.
     */
    public function testGameplaySettingsEmptyAndWhitespaceCacheKeysNeverPoisonAcrossProfiles(): void
    {
        $settings = WorldKnowledgeGameplaySettings::fromValues();
        $offLearns = [WorldKnowledgeGameplaySettings::KEY_NPC_LEARNS => false];
        $onLearns = [WorldKnowledgeGameplaySettings::KEY_NPC_LEARNS => true];
        $offTracked = [WorldKnowledgeGameplaySettings::KEY_NPC_TRACKED => false];
        $onTracked = [WorldKnowledgeGameplaySettings::KEY_NPC_TRACKED => true];

        foreach (['', '   ', "\t\n"] as $blankKey) {
            self::assertFalse($settings->learns($offLearns, null, $blankKey));
            self::assertTrue($settings->learns($onLearns, null, $blankKey));
            self::assertFalse($settings->learns($offLearns, null, $blankKey));

            self::assertFalse($settings->tracked($offTracked, null, $blankKey));
            self::assertTrue($settings->tracked($onTracked, null, $blankKey));
            self::assertFalse($settings->tracked($offTracked, null, $blankKey));
        }

        // Non-empty cache keys continue to cache as expected.
        self::assertFalse($settings->learns($offLearns, null, 'npc-cached'));
        self::assertFalse($settings->learns($onLearns, null, 'npc-cached'));
        self::assertFalse($settings->tracked($offTracked, null, 'npc-cached'));
        self::assertFalse($settings->tracked($onTracked, null, 'npc-cached'));
    }

    private function bootDatabaseSession(): sql
    {
        $db = new class extends sql {
            public function withManagementTransaction(callable $work): mixed
            {
                if (!$this->isTransactionIdle()) {
                    throw new RuntimeException('Management transaction requires an idle session.');
                }
                $this->execQuery('BEGIN');
                try {
                    $result = $work();
                    $this->execQuery('COMMIT');

                    return $result;
                } catch (\Throwable $error) {
                    if (!$this->isTransactionIdle()) {
                        $this->execQuery('ROLLBACK');
                    }
                    throw $error;
                }
            }
        };
        \Synth\Bootstrap::set('db', $db);
        Database::reset();
        Database::boot($db);
        ConfigManager::reset();

        return $db;
    }

    private function seedActiveLoad(sql $db, int $gamets, string $worldspace): void
    {
        $db->execQuery("DELETE FROM public.core_worldknowledge_fact WHERE playthrough_id = '" . self::PLAYTHROUGH . "'");
        $db->execQuery("DELETE FROM public.core_worldknowledge_rumor_scan WHERE playthrough_id = '" . self::PLAYTHROUGH . "'");
        $db->execQuery("DELETE FROM public.core_history_event WHERE playthrough_id = '" . self::PLAYTHROUGH . "'");
        $db->execQuery("DELETE FROM public.core_runtime_context WHERE playthrough_id = '" . self::PLAYTHROUGH . "'");
        $db->execQuery("DELETE FROM public.core_runtime_session WHERE state = 'active'");
        $db->execQuery("DELETE FROM public.core_actor_identity WHERE playthrough_id = '" . self::PLAYTHROUGH . "'");

        $playerRow = $db->fetchOne(
            "INSERT INTO public.core_actor_identity (playthrough_id, game, full_form_id, origin_plugin, display_name)
             VALUES ('" . self::PLAYTHROUGH . "', 'fo4', '0x00000014', 'Fallout4.esm', 'Nate') RETURNING id"
        );
        $playerId = (int) $playerRow['id'];

        $db->execQuery(
            "INSERT INTO public.core_runtime_session
                (session_id, playthrough_id, game, runtime_variant, client_version, runtime_version, active_generation, state)
             VALUES ('" . self::SESSION . "', '" . self::PLAYTHROUGH . "', 'fo4', 'flat', '1.0', '1.0', 1, 'active')"
        );

        $payload = json_encode([
            'player' => ['display_name' => 'Nate', 'form_id' => '0x00000014', 'origin_plugin' => 'Fallout4.esm'],
            'world' => ['game_time_ticks' => $gamets, 'location' => 'Diamond City', 'worldspace' => $worldspace],
        ], JSON_THROW_ON_ERROR);
        $escapedPayload = $db->escape($payload);
        $db->execQuery(
            "INSERT INTO public.core_runtime_context
                (session_id, generation, snapshot_sequence, playthrough_id, player_identity_id, context_payload)
             VALUES ('" . self::SESSION . "', 1, 1, '" . self::PLAYTHROUGH . "', {$playerId}, '{$escapedPayload}'::jsonb)"
        );
    }

    private function seedActiveLoadWithDay4Dialogue(sql $db, int $day4Gamets, int $day5Gamets): void
    {
        $db->execQuery("DELETE FROM public.core_worldknowledge_fact WHERE playthrough_id = '" . self::PLAYTHROUGH . "'");
        $db->execQuery("DELETE FROM public.core_worldknowledge_rumor_scan WHERE playthrough_id = '" . self::PLAYTHROUGH . "'");
        $db->execQuery("DELETE FROM public.core_history_event WHERE playthrough_id = '" . self::PLAYTHROUGH . "'");
        $db->execQuery("DELETE FROM public.core_runtime_context WHERE playthrough_id = '" . self::PLAYTHROUGH . "'");
        $db->execQuery("DELETE FROM public.core_runtime_session WHERE state = 'active'");
        $db->execQuery("DELETE FROM public.core_actor_identity WHERE playthrough_id = '" . self::PLAYTHROUGH . "'");

        $playerRow = $db->fetchOne(
            "INSERT INTO public.core_actor_identity (playthrough_id, game, full_form_id, origin_plugin, display_name)
             VALUES ('" . self::PLAYTHROUGH . "', 'fo4', '0x00000014', 'Fallout4.esm', 'Nate') RETURNING id"
        );
        $playerId = (int) $playerRow['id'];

        $piperRow = $db->fetchOne(
            "INSERT INTO public.core_actor_identity (playthrough_id, game, full_form_id, origin_plugin, display_name)
             VALUES ('" . self::PLAYTHROUGH . "', 'fo4', '0x00002F1F', 'Fallout4.esm', 'Piper') RETURNING id"
        );
        $piperId = (int) $piperRow['id'];

        $db->execQuery(
            "INSERT INTO public.core_runtime_session
                (session_id, playthrough_id, game, runtime_variant, client_version, runtime_version, active_generation, state)
             VALUES ('" . self::SESSION . "', '" . self::PLAYTHROUGH . "', 'fo4', 'flat', '1.0', '1.0', 1, 'active')"
        );

        // Snapshot 1: Day 4 scene at Diamond City with Piper in audience.
        $day4Payload = $db->escape(json_encode([
            'player' => ['display_name' => 'Nate', 'form_id' => '0x00000014', 'origin_plugin' => 'Fallout4.esm'],
            'world' => ['game_time_ticks' => $day4Gamets, 'location' => 'Diamond City', 'worldspace' => 'Commonwealth'],
        ], JSON_THROW_ON_ERROR));
        $db->execQuery(
            "INSERT INTO public.core_runtime_context
                (session_id, generation, snapshot_sequence, playthrough_id, player_identity_id, target_identity_id, audience_identity_ids, context_payload)
             VALUES ('" . self::SESSION . "', 1, 1, '" . self::PLAYTHROUGH . "', {$playerId}, {$piperId}, '[{$piperId}]'::jsonb, '{$day4Payload}'::jsonb)"
        );

        // Snapshot 2: Day 5 current load so Day 4 is a finished day waiting to be scanned.
        $day5Payload = $db->escape(json_encode([
            'player' => ['display_name' => 'Nate', 'form_id' => '0x00000014', 'origin_plugin' => 'Fallout4.esm'],
            'world' => ['game_time_ticks' => $day5Gamets, 'location' => 'Diamond City', 'worldspace' => 'Commonwealth'],
        ], JSON_THROW_ON_ERROR));
        $db->execQuery(
            "INSERT INTO public.core_runtime_context
                (session_id, generation, snapshot_sequence, playthrough_id, player_identity_id, target_identity_id, audience_identity_ids, context_payload)
             VALUES ('" . self::SESSION . "', 1, 2, '" . self::PLAYTHROUGH . "', {$playerId}, {$piperId}, '[{$piperId}]'::jsonb, '{$day5Payload}'::jsonb)"
        );

        // History event on Day 4 (snapshot_sequence 1): player line heard by Piper.
        $sha = str_repeat('a', 64);
        $db->execQuery(
            "INSERT INTO public.core_request_execution
                (session_id, generation, request_id, turn_id, event_type, request_sha256, state)
             VALUES ('" . self::SESSION . "', 1, 'req-day4-line-1', 'turn-day4-1', 'input_text', '{$sha}', 'complete')"
        );
        $eventPayload = $db->escape(json_encode([
            'type' => 'inputtext',
            'data' => 'Nate: I am General of the Minutemen, and Mayor McDonough had better watch his step in Diamond City!',
            'synth_dialogue_hearer_ids' => [$piperId],
        ], JSON_THROW_ON_ERROR));
        $db->execQuery(
            "INSERT INTO public.core_history_event
                (session_id, generation, context_sequence, scene_context_sequence, playthrough_id, request_id, eventlog_rowid, event_payload)
             VALUES ('" . self::SESSION . "', 1, 1, 1, '" . self::PLAYTHROUGH . "', 'req-day4-line-1', 1001, '{$eventPayload}'::jsonb)"
        );
    }

    /**
     * @param list<array{after: int, tags: list<string>}> $spread
     */
    private function insertFact(
        sql $db,
        string $sourceKey,
        string $severity,
        int $score,
        int $gamets,
        array $spread,
        ?string $renewKey,
        string $factText,
        ?int $expiresGamets = null,
    ): int {
        $expires = $expiresGamets ?? ($gamets + RumorSeverity::fromValues()->lifetime($severity) * GameplayKnowledge::GAMETS_PER_DAY);
        WorldKnowledgeGameplay::addFact(
            null,
            self::PLAYTHROUGH,
            GameplayLearning::PLAYER_TAG,
            'the Sole Survivor',
            'rumor',
            $factText,
            ['preston_garvey'],
            $spread,
            $sourceKey,
            $gamets,
            ['severity' => $severity, 'score' => $score, 'expires' => $expires],
            $renewKey
        );
        $escapedKey = $db->escape($sourceKey);
        $row = $db->fetchOne(
            "SELECT id FROM public.core_worldknowledge_fact
              WHERE playthrough_id = '" . self::PLAYTHROUGH . "' AND source_key = '{$escapedKey}'"
        );

        return (int) $row['id'];
    }

    /** @return array<string, mixed>|null */
    private function fetchFact(sql $db, int $id): ?array
    {
        $row = $db->fetchOne(
            "SELECT id, severity, score, judge, suppressed, gamets, expires_gamets, renewed_gamets, renew_key,
                    array_to_json(audience_tags) AS audience_json,
                    array_to_json(spread_tags) AS spread_tags_json,
                    spread::text AS spread_json
               FROM public.core_worldknowledge_fact
              WHERE id = {$id}"
        );
        if (!is_array($row) || $row === []) {
            return null;
        }

        return [
            'id' => (int) $row['id'],
            'severity' => (string) $row['severity'],
            'score' => $row['score'] === null ? null : (int) $row['score'],
            'judge' => $row['judge'] === null ? null : (string) $row['judge'],
            'suppressed' => in_array($row['suppressed'], [true, 't', '1', 1], true),
            'gamets' => (int) $row['gamets'],
            'expires_gamets' => $row['expires_gamets'] === null ? null : (int) $row['expires_gamets'],
            'renewed_gamets' => $row['renewed_gamets'] === null ? null : (int) $row['renewed_gamets'],
            'renew_key' => $row['renew_key'] === null ? null : (string) $row['renew_key'],
            'audience_tags' => json_decode((string) $row['audience_json'], true, 8, JSON_THROW_ON_ERROR),
            'spread_tags' => json_decode((string) $row['spread_tags_json'], true, 8, JSON_THROW_ON_ERROR),
            'spread' => json_decode((string) $row['spread_json'], true, 8, JSON_THROW_ON_ERROR),
        ];
    }
}
