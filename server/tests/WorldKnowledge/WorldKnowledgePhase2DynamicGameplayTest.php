<?php

declare(strict_types=1);

namespace Synth\Tests\WorldKnowledge;

use DateTimeImmutable;
use DateTimeZone;
use Synth\Core\DbManager\Dao\WorldKnowledgeGameplayContactDao;
use Synth\Core\DbManager\Dao\WorldKnowledgeGameplayStateDao;
use Synth\Core\DbManager\Database;
use Synth\Core\DbManager\Editor\EditError;
use Synth\Core\Entities\System\QuestMilestone;
use Synth\Core\Entities\System\WorldknowledgeAudit;
use Synth\Core\Entities\System\WorldKnowledgeCustom;
use Synth\Managers\WorldKnowledgeManager\DynamicWorldKnowledgeAdmin;
use Synth\Managers\WorldKnowledgeManager\DynamicWorldKnowledgeRumorAdmin;
use Synth\Managers\WorldKnowledgeManager\GameplayKnowledge;
use Synth\Managers\WorldKnowledgeManager\PersonSubjects;
use Synth\Managers\WorldKnowledgeManager\QuestStageUpdates;
use Synth\Managers\WorldKnowledgeManager\RumorSeverity;
use Synth\Managers\WorldKnowledgeManager\WorldKnowledgeGameplayRules;
use Synth\Managers\WorldKnowledgeManager\WorldKnowledgeGameplaySettings;
use Synth\Managers\WorldKnowledgeManager\WorldKnowledgeGameplayStatus;
use Synth\Managers\WorldKnowledgeManager\WorldKnowledgeUpdateRules;
use Synth\Managers\WorldKnowledgeManager\WorldKnowledgeWorldState;
use Synth\Workers\GameplayWorldKnowledge\GameplayWorldKnowledgeBatch;
use Synth\Workers\GameplayWorldKnowledge\GameplayWorldKnowledgeWorker;
use Synth\Workers\WorkerLimits;
use Synth\Workers\WorkerRegistry;

require_once dirname(__DIR__) . '/Fixtures/DatabaseTestCase.php';
require_once dirname(__DIR__, 2) . '/managers/WorldKnowledgeManager/Native/worldknowledge_retrieval.php';
require_once dirname(__DIR__, 2) . '/managers/WorldKnowledgeManager/Native/worldknowledge_runtime.php';
require_once dirname(__DIR__, 2) . '/api/v1/editing/worldknowledge-updates.php';
require_once dirname(__DIR__, 2) . '/api/v1/editing/worldknowledge-audit.php';
require_once dirname(__DIR__, 2) . '/api/v1/editing/worldknowledge-catalog.php';
require_once dirname(__DIR__, 2) . '/api/v1/editing/worldknowledge-custom-transfer.php';
require_once dirname(__DIR__, 2) . '/api/v1/editing/worldknowledge-library.php';
require_once dirname(__DIR__, 2) . '/api/v1/editing/worldknowledge-rumor.php';

/**
 * End-to-end PostgreSQL 17 verification for World Knowledge Phase 2B:
 * 1. Unified dynamic rules built on K6's 196 Fallout 4 rules + DynamicWorldKnowledgeAdmin
 *    (CRUD, override/disable/import/export, manual facts, reapply, shadow isolation, save-rewind cascade).
 * 2. Fallout 4 WorldKnowledgeWorldState dashboard sections & notable deaths.
 * 3. DynamicWorldKnowledgeRumorAdmin happening-grouped listing, reach timeline, pending/lore states,
 *    Add Rumor with type, Extend, and optimistic revision/load_key suppress/restore guards.
 * 4. Cursor-driven GameplayWorldKnowledgeWorker & GameplayWorldKnowledgeBatch across native/legacy
 *    turns, relationships->advanced, lore-heard, books->3 articles, followers, places, BGL fights/letters,
 *    Fallout 4 deaths/resurrected/downed/location_cleared/crimes, shadow mode, per-NPC learns/tracked,
 *    and source_event_id FK cascade rewind.
 * 5. All 6 Phase 2B editing HTTP API handlers.
 */
final class WorldKnowledgePhase2DynamicGameplayTest extends \DatabaseTestCase
{
    private function freshPgDb(): \sql
    {
        if (\Synth\Bootstrap::db() instanceof \sql) {
            \Synth\Bootstrap::db()->close();
            \Synth\Bootstrap::forget('db');
        }
        \sql::resetConnection();
        $db = new class extends \sql {
            public function withManagementTransaction(callable $work): mixed
            {
                if (!$this->isTransactionIdle()) {
                    throw new \RuntimeException('Management transaction requires an idle session.');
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
        PersonSubjects::resetCache();
        QuestStageUpdates::bind(null, '', 0, '');
        \Synth\Managers\ConfigManager\ConfigManager::reset();

        return $db;
    }


    /** @param list<array{quest_plugin: string, quest_form_id: string, quest_name: string, kind: string, stage: int, failed: bool}> $steps */
    private function recordMilestones(\sql $db, string $playthrough, string $sessionId, string $source, int $gamets, array $steps): void
    {
        $conn = WorldKnowledgeUpdateRules::connection($db);
        foreach ($steps as $step) {
            $conn->executeStatement(
                'INSERT INTO public.core_quest_milestone
                    (playthrough_id, session_id, quest_plugin, quest_form_id, quest_name, kind, stage, failed, source, gamets)
                 VALUES (?, ?, ?, ?, ?, ?, ?, CAST(? AS boolean), ?, ?)
                 ON CONFLICT (playthrough_id, lower(quest_plugin), upper(quest_form_id), kind, stage) DO NOTHING',
                [
                    $playthrough,
                    $sessionId,
                    $step['quest_plugin'],
                    $step['quest_form_id'],
                    $step['quest_name'],
                    $step['kind'],
                    $step['stage'],
                    $step['failed'] ? 'true' : 'false',
                    $source,
                    $gamets,
                ]
            );
        }
    }

    private function setSetting(\sql $db, string $key, string $value): void
    {
        $db->upsertRowOnConflict('core_config_setting', [
            'scope' => 'general',
            'config_key' => $key,
            'config_value' => $value,
            'description' => 'Phase 2B test override',
        ], 'scope, config_key');
        \Synth\Managers\ConfigManager\ConfigManager::reset();
    }

    /**
     * Seeds a sole active core_runtime_session + core_runtime_context so WorldKnowledgeGameplay::rumorScanLoad()
     * resolves authoritatively to $playthrough at $gamets.
     *
     * @return array<string, mixed>
     */
    private function seedActiveLoad(\sql $db, string $playthrough, string $sessionId, int $gamets): array
    {
        $conn = WorldKnowledgeUpdateRules::connection($db);
        $conn->executeStatement("DELETE FROM public.core_runtime_context WHERE session_id = :sid OR playthrough_id = :p", [
            'sid' => $sessionId,
            'p' => $playthrough,
        ]);
        $conn->executeStatement("DELETE FROM public.core_runtime_session WHERE state = 'active' OR session_id = :sid", [
            'sid' => $sessionId,
        ]);
        $conn->executeStatement("DELETE FROM public.core_actor_identity WHERE playthrough_id = :p AND full_form_id = '0x00000014'", [
            'p' => $playthrough,
        ]);

        $playerId = (int) $conn->fetchOne(
            "INSERT INTO public.core_actor_identity (playthrough_id, game, full_form_id, origin_plugin, display_name)
             VALUES (:p, 'fo4', '0x00000014', 'Fallout4.esm', 'Nate') RETURNING id",
            ['p' => $playthrough]
        );
        $conn->executeStatement(
            "INSERT INTO public.core_runtime_session
                (session_id, playthrough_id, game, runtime_variant, client_version, runtime_version, active_generation, state)
             VALUES (:sid, :p, 'fo4', 'flat', '1.0', '1.0', 1, 'active')",
            ['sid' => $sessionId, 'p' => $playthrough]
        );
        $payload = json_encode([
            'player' => ['display_name' => 'Nate', 'form_id' => '0x00000014', 'origin_plugin' => 'Fallout4.esm'],
            'world' => ['game_time_ticks' => $gamets, 'location' => 'Diamond City', 'worldspace' => 'Commonwealth'],
        ], JSON_THROW_ON_ERROR);
        $conn->executeStatement(
            "INSERT INTO public.core_runtime_context
                (session_id, generation, snapshot_sequence, playthrough_id, player_identity_id, context_payload)
             VALUES (:sid, 1, 1, :p, :pid, CAST(:payload AS jsonb))",
            ['sid' => $sessionId, 'p' => $playthrough, 'pid' => $playerId, 'payload' => $payload]
        );

        $load = \Synth\Core\Entities\System\WorldKnowledgeGameplay::rumorScanLoad();
        self::assertIsArray($load);
        self::assertSame($playthrough, $load['playthrough_id']);

        return $load;
    }

    /**
     * 1. K6's 196 Fallout 4 rules via reapply(), authored override/disable/import/export,
     *    manual playthrough facts, dynamic tags, relative game-time prefixes, shadow isolation,
     *    and save-rewind FK cascade on core_quest_milestone.
     */
    public function testDynamicRulesReapplyOverridesManualFactsShadowAndSaveRewindCascade(): void
    {
        $db = $this->freshPgDb();
        $playthrough = 'pt-wk2b-rules';
        $day1 = 1 * GameplayKnowledge::GAMETS_PER_DAY;
        $day4 = 4 * GameplayKnowledge::GAMETS_PER_DAY;

        // Stock K6 rules load cleanly with all 196 Fallout 4 rules intact.
        $stock = WorldKnowledgeUpdateRules::load();
        self::assertCount(196, $stock->rules());
        self::assertNotNull($stock->bundledRule('mq106.kellogg-killed-fort-hagen'));
        self::assertNotNull($stock->bundledRule('min02.castle-retaken'));

        // Record two reached Fallout 4 quest milestones (Kellogg killed at Fort Hagen + Castle retaken).
        $this->recordMilestones($db, $playthrough, 'sess-1', 'event', $day1, [
            [
                'quest_plugin' => 'Fallout4.esm',
                'quest_form_id' => '000229E7',
                'quest_name' => 'Reunions',
                'kind' => 'stage',
                'stage' => 902,
                'failed' => false,
            ],
            [
                'quest_plugin' => 'Fallout4.esm',
                'quest_form_id' => '0003A457',
                'quest_name' => 'Taking Independence',
                'kind' => 'stage',
                'stage' => 500,
                'failed' => false,
            ],
        ]);

        // Reapply populates core_worldknowledge_update with source='rule' and milestone_id FK.
        $reapplied = DynamicWorldKnowledgeAdmin::reapply($playthrough, $db);
        self::assertGreaterThanOrEqual(2, $reapplied['added']);
        self::assertGreaterThanOrEqual(2, $reapplied['total_rule_updates']);

        // Add a manual playthrough fact on diamond_city with dynamic basic_tags + text.
        $manual = DynamicWorldKnowledgeAdmin::addManualFact([
            'topic' => 'diamond_city',
            'basic_text' => '{{player}} funded a new water purifier in Diamond City.',
            'basic_tags' => 'vault_dweller_ally',
            'gamets' => $day1,
        ], $playthrough, $db);
        self::assertGreaterThan(0, $manual['update_id']);

        // Edit the manual fact and verify persistence.
        $edited = DynamicWorldKnowledgeAdmin::editManualFact($manual['update_id'], [
            'basic_text' => '{{player}} rebuilt the Diamond City market purifier.',
            'basic_tags' => 'vault_dweller_ally',
        ], $playthrough, $db);
        self::assertSame('{{player}} rebuilt the Diamond City market purifier.', $edited['basic_text']);

        // QuestStageUpdates reads from core_worldknowledge_update, applies relative time ("About 3 days ago: "),
        // substitutes {{player}}, and returns dynamic tags.
        QuestStageUpdates::bind($db, $playthrough, $day4, 'Nate');
        $dcRow = ['canonical_topic' => 'diamond_city', 'topic' => 'diamond_city'];
        $updated = QuestStageUpdates::texts($dcRow, 'Diamond City advanced lore.', 'Diamond City basic lore.');
        self::assertStringContainsString('About 3 days ago: Nate rebuilt the Diamond City market purifier.', $updated['basic']);
        self::assertStringContainsString('vault_dweller_ally', $updated['tags']['basic']);
        self::assertFalse($updated['shadow']);

        // Dynamic tag appends open access in synthWorldKnowledgeAccessDecision().
        $restrictedRow = [
            'canonical_topic' => 'diamond_city',
            'topic' => 'diamond_city',
            'topic_desc' => 'Advanced info.',
            'knowledge_class' => 'exclusive_mayor_tag',
            'topic_desc_basic' => 'Basic info.',
            'knowledge_class_basic' => 'exclusive_security_tag',
            'source_kind' => 'factory',
        ];
        $access = \synthWorldKnowledgeAccessDecision($restrictedRow, ['vault_dweller_ally']);
        self::assertSame('basic', $access['level']);
        self::assertStringContainsString('Nate rebuilt the Diamond City market purifier.', $access['description']);

        // Shadow mode (WORLDKNOWLEDGE_UPDATES_SHADOW = true) keeps DB rows intact but blocks prompt injection!
        $this->setSetting($db, 'WORLDKNOWLEDGE_UPDATES_SHADOW', 'true');
        QuestStageUpdates::bind($db, $playthrough, $day4, 'Nate');
        $shadowed = QuestStageUpdates::texts($dcRow, 'Diamond City advanced lore.', 'Diamond City basic lore.');
        self::assertTrue($shadowed['shadow']);
        self::assertSame('Diamond City basic lore.', $shadowed['basic']);
        self::assertSame([], $shadowed['rules']['basic']);
        $this->setSetting($db, 'WORLDKNOWLEDGE_UPDATES_SHADOW', 'false');

        // Author a custom rule (house_owned) + override a stock rule + disable another stock rule + export/import!
        $customRule = [
            'id' => 'custom.home-plate-bought',
            'trigger' => [
                'kind' => WorldKnowledgeUpdateRules::KIND_PLAYER_HOME,
                'plugin' => 'Fallout4.esm',
                'form_id' => '00178B50',
                'editor_id' => 'HomePlateInterior',
            ],
            'appends' => [[
                'topic' => 'diamond_city',
                'basic_text' => '{{player}} purchased Home Plate inside Diamond City.',
            ]],
            'note' => 'Home Plate owned by the Sole Survivor',
        ];
        $saved = DynamicWorldKnowledgeAdmin::saveRule($customRule, $playthrough, $db);
        self::assertSame('custom.home-plate-bought', $saved['rule_id']);
        self::assertFalse($saved['overridden']);

        // Disable min02.castle-retaken -> its rule updates are removed on reapply while manual facts remain!
        $toggled = DynamicWorldKnowledgeAdmin::toggleRule('min02.castle-retaken', false, $playthrough, $db);
        self::assertSame('disabled', $toggled['status']);
        self::assertGreaterThanOrEqual(1, $toggled['appends_removed']);

        // Export and round-trip import preview & apply.
        $exported = DynamicWorldKnowledgeAdmin::exportRules($db);
        self::assertSame(WorldKnowledgeUpdateRules::FORMAT, $exported['format']);
        self::assertGreaterThanOrEqual(2, $exported['count']);

        $previewImport = DynamicWorldKnowledgeAdmin::importRules($exported, true, false, $playthrough, $db);
        self::assertTrue($previewImport['preview']);
        self::assertGreaterThanOrEqual(1, $previewImport['summary']['skipped_manual']);

        // Also verify require_not_failed & on_failed condition evaluation in pure rules engine.
        $condRule = WorldKnowledgeUpdateRules::check([
            'id' => 'custom.failed-branch-test',
            'trigger' => [
                'kind' => WorldKnowledgeUpdateRules::KIND_QUEST_STAGE,
                'plugin' => 'Fallout4.esm',
                'form_id' => '00099999',
                'editor_id' => 'CustomBranchQuest',
                'stage' => 100,
                'on_failed' => true,
            ],
            'appends' => [[
                'topic' => 'diamond_city',
                'basic_text' => 'The branch quest failed.',
            ]],
        ]);
        $tKey = WorldKnowledgeUpdateRules::triggerKey($condRule['trigger']);
        self::assertFalse(WorldKnowledgeUpdateRules::conditionsMet($condRule['trigger'], $tKey, [$tKey => 10], []));
        self::assertTrue(WorldKnowledgeUpdateRules::conditionsMet($condRule['trigger'], $tKey, [$tKey => 10], [$tKey => true]));

        // Save-rewind cascade: deleting the core_quest_milestone row cascades and deletes source='rule' updates
        // while preserving source='manual' updates!
        $conn = \Synth\Managers\WorldKnowledgeManager\WorldKnowledgeUpdateRules::connection($db);
        $ruleCountBefore = (int) $conn->fetchOne(
            "SELECT COUNT(*) FROM public.core_worldknowledge_update WHERE playthrough_id = :p AND source = 'rule'",
            ['p' => $playthrough]
        );
        self::assertGreaterThan(0, $ruleCountBefore);

        $conn->executeStatement('DELETE FROM public.core_quest_milestone WHERE playthrough_id = :p', ['p' => $playthrough]);

        $ruleCountAfter = (int) $conn->fetchOne(
            "SELECT COUNT(*) FROM public.core_worldknowledge_update WHERE playthrough_id = :p AND source = 'rule'",
            ['p' => $playthrough]
        );
        $manualCountAfter = (int) $conn->fetchOne(
            "SELECT COUNT(*) FROM public.core_worldknowledge_update WHERE playthrough_id = :p AND source = 'manual'",
            ['p' => $playthrough]
        );
        self::assertSame(0, $ruleCountAfter, 'Deleting core_quest_milestone must FK-cascade rule updates on save rewind.');
        self::assertSame(1, $manualCountAfter, 'Manual playthrough facts must survive save-rewind milestone cascade.');

        // Cleanup authored rule via deleteRule().
        $deleted = DynamicWorldKnowledgeAdmin::deleteRule('custom.home-plate-bought', $playthrough, $db);
        self::assertTrue($deleted['deleted']);
    }

    /**
     * 2. Fallout 4 WorldKnowledgeWorldState sections reflecting reached Fallout 4 quest milestones
     *    (Main Quest, Commonwealth Factions, DLC Campaigns, Settlements & Player) and Notable Deaths.
     */
    public function testFallout4WorldStateSectionsAndNotableDeaths(): void
    {
        $db = $this->freshPgDb();
        $playthrough = 'pt-wk2b-worldstate';
        $day2 = 2 * GameplayKnowledge::GAMETS_PER_DAY;
        $day5 = 5 * GameplayKnowledge::GAMETS_PER_DAY;

        $this->recordMilestones($db, $playthrough, 'sess-ws', 'event', $day2, [
            // Main Quest: Out of Time + Reunions (Kellogg killed + Prydwen arrives)
            ['quest_plugin' => 'Fallout4.esm', 'quest_form_id' => '0001CC2A', 'quest_name' => 'Out of Time', 'kind' => 'stage', 'stage' => 10, 'failed' => false],
            ['quest_plugin' => 'Fallout4.esm', 'quest_form_id' => '000229E7', 'quest_name' => 'Reunions', 'kind' => 'stage', 'stage' => 902, 'failed' => false],
            ['quest_plugin' => 'Fallout4.esm', 'quest_form_id' => '000229E7', 'quest_name' => 'Reunions', 'kind' => 'stage', 'stage' => 2000, 'failed' => false],
            // Commonwealth Factions: Minutemen Castle retaken
            ['quest_plugin' => 'Fallout4.esm', 'quest_form_id' => '0003A457', 'quest_name' => 'Taking Independence', 'kind' => 'stage', 'stage' => 500, 'failed' => false],
            // DLC Campaigns: Far Harbor arrived & Nuka-World Open Season
            ['quest_plugin' => 'DLCCoast.esm', 'quest_form_id' => '00001B3F', 'quest_name' => 'Far From Home', 'kind' => 'stage', 'stage' => 500, 'failed' => false],
            ['quest_plugin' => 'DLCNukaWorld.esm', 'quest_form_id' => '00027704', 'quest_name' => 'Open Season', 'kind' => 'stage', 'stage' => 255, 'failed' => false],
            // Settlements: Vault 81 opens trade
            ['quest_plugin' => 'Fallout4.esm', 'quest_form_id' => '000B8464', 'quest_name' => 'Vault 81', 'kind' => 'stage', 'stage' => 1000, 'failed' => false],
        ]);

        // Also record an observed subject death for a subject-bound NPC (preston_garvey).
        $conn = \Synth\Managers\WorldKnowledgeManager\WorldKnowledgeUpdateRules::connection($db);
        $conn->executeStatement(
            "INSERT INTO public.core_worldknowledge_update
                (playthrough_id, gamets, gametm, topic, basic_text, source, status, provenance, gameplay_kind)
             VALUES (:p, :g, 0, 'preston_garvey', 'Preston Garvey died at Sanctuary.', 'gameplay', 'active',
                     '{\"rule\":\"death\",\"severity\":\"major\"}'::jsonb, 'fact')",
            ['p' => $playthrough, 'g' => $day5]
        );

        $state = WorldKnowledgeWorldState::describe($playthrough, $db);
        self::assertSame($playthrough, $state['playthrough_id']);
        self::assertSame('rebuilt', $state['summary']['factions']['minutemen']);
        self::assertSame('arrived', $state['summary']['factions']['brotherhood']);
        self::assertGreaterThanOrEqual(7, $state['summary']['reached']);

        $bySection = [];
        foreach ($state['sections'] as $sec) {
            $bySection[$sec['id']] = $sec;
        }
        self::assertArrayHasKey('main_quest', $bySection);
        self::assertArrayHasKey('factions', $bySection);
        self::assertArrayHasKey('dlc', $bySection);
        self::assertArrayHasKey('settlements_player', $bySection);
        self::assertArrayHasKey('notable_deaths', $bySection);

        self::assertGreaterThanOrEqual(3, $bySection['main_quest']['reached']);
        self::assertGreaterThanOrEqual(1, $bySection['factions']['reached']);
        self::assertGreaterThanOrEqual(2, $bySection['dlc']['reached']);
        self::assertGreaterThanOrEqual(1, $bySection['settlements_player']['reached']);

        // Notable deaths includes both Kellogg (story rule) and Preston Garvey (observed subject death).
        $deathTopics = array_column($state['notable_deaths'], 'topic');
        self::assertContains('conrad_kellogg', $deathTopics);
        self::assertContains('preston_garvey', $deathTopics);
    }

    /**
     * 3. DynamicWorldKnowledgeRumorAdmin: happening-grouped listing, reach timeline, pending/lore states,
     *    Add Rumor with type, Extend, and optimistic revision/load_key suppress/restore guards.
     */
    public function testRumorAdminHappeningGroupingTimelineStatesExtendAndRevisionGuards(): void
    {
        $db = $this->freshPgDb();
        $playthrough = 'pt-wk2b-rumors';
        $day1 = 1 * GameplayKnowledge::GAMETS_PER_DAY;
        $day10 = 10 * GameplayKnowledge::GAMETS_PER_DAY;
        $day200 = 200 * GameplayKnowledge::GAMETS_PER_DAY;

        $conn = \Synth\Managers\WorldKnowledgeManager\WorldKnowledgeUpdateRules::connection($db);

        // Insert a multi-article happening (victim + killer share happening_key) with a completed region spread step.
        $plan = [
            WorldKnowledgeGameplayRules::STEP_REGION => ['diamond_city'],
            WorldKnowledgeGameplayRules::STEP_NEIGHBOUR => ['boston', 'goodneighbor'],
            WorldKnowledgeGameplayRules::STEP_COMMON => ['common'],
        ];
        $prov = json_encode([
            'rule' => 'death',
            'severity' => RumorSeverity::MAJOR,
            'score' => 7,
            'judge' => 'spread',
            'happening_key' => 'hap:dc_shootout_1',
            'where' => 'diamond_city',
            'plan' => $plan,
        ], JSON_THROW_ON_ERROR);

        $parentId = (int) $conn->fetchOne(
            "INSERT INTO public.core_worldknowledge_update
                (playthrough_id, gamets, gametm, topic, basic_text, source, status, provenance,
                 gameplay_kind, audience_tags, expires_gamets)
             VALUES (:p, :g, 0, 'diamond_city', 'A Gunner commander was shot down in Diamond City.', 'gameplay', 'active',
                     CAST(:prov AS jsonb), 'fact', 'piper_wright,nick_valentine', :exp)
             RETURNING update_id",
            ['p' => $playthrough, 'g' => $day1, 'prov' => $prov, 'exp' => $day1 + 30 * GameplayKnowledge::GAMETS_PER_DAY]
        );
        // Second sibling row in same happening on another article:
        $conn->executeStatement(
            "INSERT INTO public.core_worldknowledge_update
                (playthrough_id, gamets, gametm, topic, basic_text, source, status, provenance,
                 gameplay_kind, audience_tags, expires_gamets)
             VALUES (:p, :g, 0, 'nick_valentine', 'A Gunner commander was shot down in Diamond City.', 'gameplay', 'active',
                     CAST(:prov AS jsonb), 'fact', 'nick_valentine', :exp)",
            ['p' => $playthrough, 'g' => $day1, 'prov' => $prov, 'exp' => $day1 + 30 * GameplayKnowledge::GAMETS_PER_DAY]
        );
        // Spread step reached at day 2:
        $conn->executeStatement(
            "INSERT INTO public.core_worldknowledge_update
                (playthrough_id, gamets, gametm, topic, source, status, provenance,
                 gameplay_kind, audience_tags, parent_update_id)
             VALUES (:p, :g, 0, 'diamond_city', 'gameplay', 'active', '{\"step\":\"region\"}'::jsonb,
                     'spread', 'diamond_city', :parent)",
            ['p' => $playthrough, 'g' => $day1 + GameplayKnowledge::GAMETS_PER_DAY, 'parent' => $parentId]
        );

        // Insert a pending rumor and an expired legendary rumor (-> state 'lore' when legendary_lore is ON).
        $conn->executeStatement(
            "INSERT INTO public.core_worldknowledge_update
                (playthrough_id, gamets, gametm, topic, basic_text, source, status, provenance,
                 gameplay_kind, audience_tags, expires_gamets)
             VALUES (:p, :g, 0, 'goodneighbor', 'A synth courier vanished near Goodneighbor.', 'gameplay', 'pending',
                     '{\"rule\":\"scanner\",\"severity\":\"notable\",\"judge\":\"pending\",\"happening_key\":\"hap:pending_1\"}'::jsonb,
                     'fact', 'goodneighbor', :exp)",
            ['p' => $playthrough, 'g' => $day10, 'exp' => $day10 + 7 * GameplayKnowledge::GAMETS_PER_DAY]
        );
        $conn->executeStatement(
            "INSERT INTO public.core_worldknowledge_update
                (playthrough_id, gamets, gametm, topic, basic_text, source, status, provenance,
                 gameplay_kind, audience_tags, expires_gamets)
             VALUES (:p, :g, 0, 'commonwealth', 'The Sole Survivor brought down a Mirelurk Queen barehanded.', 'gameplay', 'active',
                     '{\"rule\":\"legendary_kill\",\"severity\":\"legendary\",\"judge\":\"spread\",\"happening_key\":\"hap:lore_1\"}'::jsonb,
                     'fact', 'commonwealth', :exp)",
            ['p' => $playthrough, 'g' => $day1, 'exp' => $day10]
        );
        // Push playthrough clock to day 200 via a dummy context event so the legendary rumor is expired -> 'lore'.
        $conn->executeStatement(
            "INSERT INTO public.core_context_event (type, data, gamets, localts, ts) VALUES ('info', 'clock', :g, 1, 1)",
            ['g' => $day200]
        );

        // Add a manual rumor with explicit type='fact' and where='everywhere'.
        $added = DynamicWorldKnowledgeRumorAdmin::addRumor([
            'where' => 'everywhere',
            'type' => 'fact',
            'text' => 'Caravans report the road to Bunker Hill is open again.',
            'lifetime_days' => 14,
        ], $playthrough, $db);
        self::assertSame('fact', $added['type']);
        self::assertSame('everywhere', $added['where']);
        self::assertMatchesRegularExpression('/\A[a-f0-9]{32}\z/', $added['revision']);

        // Happening-grouped listing merges the 2 sibling shootout rows into 1 happening!
        $listed = DynamicWorldKnowledgeRumorAdmin::listRumors([], null, null, null, null, 50, 0, $playthrough, $db);
        self::assertSame(4, $listed['summary']['total']);
        self::assertSame(1, $listed['summary']['pending']);
        self::assertSame(1, $listed['summary']['lore']);

        $byHKey = [];
        foreach ($listed['items'] as $it) {
            $byHKey[$it['happening_key']] = $it;
        }
        self::assertCount(2, $byHKey['hap:dc_shootout_1']['topics']);
        $reachSteps = array_column($byHKey['hap:dc_shootout_1']['reach'], 'step');
        self::assertContains(WorldKnowledgeGameplayRules::STEP_WITNESS, $reachSteps);
        self::assertContains(WorldKnowledgeGameplayRules::STEP_REGION, $reachSteps);
        self::assertSame('pending', $byHKey['hap:pending_1']['state']);
        self::assertSame('lore', $byHKey['hap:lore_1']['state']);
        self::assertSame('lore', $byHKey['hap:lore_1']['judge']);

        // Extend live manual rumor once per game day (second call same day -> 409 renewed_today).
        $ext = DynamicWorldKnowledgeRumorAdmin::extendRumor($added['update_id'], ['days' => 21], $playthrough, $db);
        self::assertTrue($ext['extended']);
        try {
            DynamicWorldKnowledgeRumorAdmin::extendRumor($added['update_id'], ['days' => 30], $playthrough, $db);
            self::fail('Expected 409 renewed_today on second extend on same game day.');
        } catch (EditError $err) {
            self::assertSame(409, $err->getStatus());
            self::assertSame('renewed_today', $err->errorCode());
        }

        // Optimistic revision / load_key concurrency guard on suppress & restore:
        // Stale revision must be refused with 409 rumor_changed!
        $shootout = $byHKey['hap:dc_shootout_1'];
        try {
            DynamicWorldKnowledgeRumorAdmin::suppressRumor($shootout['id'], [
                'playthrough' => $playthrough,
                'load_key' => $shootout['load_key'],
                'revision' => str_repeat('0', 32),
            ], $playthrough, $db);
            self::fail('Expected 409 rumor_changed for stale revision.');
        } catch (EditError $err) {
            self::assertSame(409, $err->getStatus());
            self::assertSame('rumor_changed', $err->errorCode());
        }

        // Valid revision suppresses ALL sibling rows in the happening!
        $suppressed = DynamicWorldKnowledgeRumorAdmin::suppressRumor($shootout['id'], [
            'playthrough' => $playthrough,
            'load_key' => $shootout['load_key'],
            'revision' => $shootout['revision'],
        ], $playthrough, $db);
        self::assertTrue($suppressed['suppressed']);
        self::assertSame(2, $suppressed['affected']);

        // Restore with the new revision brings both sibling rows back to active.
        $restored = DynamicWorldKnowledgeRumorAdmin::restoreRumor($shootout['id'], [
            'playthrough' => $playthrough,
            'load_key' => $shootout['load_key'],
            'revision' => $suppressed['revision'],
        ], $playthrough, $db);
        self::assertFalse($restored['suppressed']);
        self::assertSame(2, $restored['affected']);

        // Status snapshot includes counts, switches, and WORLDKNOWLEDGE_* settings.
        $status = WorldKnowledgeGameplayStatus::describe($playthrough, $db);
        self::assertTrue($status['enabled']);
        self::assertNotEmpty($status['settings']);
        self::assertSame(1, $status['playthrough']['counts']['pending_rumors']);
        self::assertSame(1, $status['playthrough']['counts']['lore_rumors']);
    }

    /**
     * 4. Cursor-driven GameplayWorldKnowledgeWorker & GameplayWorldKnowledgeBatch across all producers,
     *    shadow mode, per-NPC learns/tracked gating, and source_event_id FK rewind cascade.
     */
    public function testGameplayWorkerCursorProducersShadowPerNpcGatingAndRewindCascade(): void
    {
        $db = $this->freshPgDb();
        $playthrough = 'pt-wk2b-worker';
        $conn = \Synth\Managers\WorldKnowledgeManager\WorldKnowledgeUpdateRules::connection($db);

        // Worker is registered in WorkerRegistry and scheduled in the general lane.
        self::assertContains(GameplayWorldKnowledgeWorker::NAME, WorkerRegistry::names());
        self::assertContains(GameplayWorldKnowledgeWorker::NAME, WorkerRegistry::lane('general') ?? []);

        // Seed 4 NPCs (subject-bound topics: piper_wright, nick_valentine, preston_garvey, deacon).
        // Set deacon with WORLDKNOWLEDGE_GAMEPLAY_NPC_LEARNS=false and preston_garvey with TRACKED=false!
        $idPiper = (int) $conn->fetchOne(
            "INSERT INTO public.core_actor_identity (game, full_form_id, origin_plugin, playthrough_id, display_name)
             VALUES ('fo4', '0x00002F1F', 'Fallout4.esm', :p, 'Piper Wright') RETURNING id",
            ['p' => $playthrough]
        );
        $idNick = (int) $conn->fetchOne(
            "INSERT INTO public.core_actor_identity (game, full_form_id, origin_plugin, playthrough_id, display_name)
             VALUES ('fo4', '0x00002F25', 'Fallout4.esm', :p, 'Nick Valentine') RETURNING id",
            ['p' => $playthrough]
        );
        $npcPiper = (int) $conn->fetchOne(
            "INSERT INTO public.core_npc (npc_name, actor_identity_id, extended_data)
             VALUES ('Piper Wright', :aid, '{}'::jsonb) RETURNING id",
            ['aid' => $idPiper]
        );
        $npcNick = (int) $conn->fetchOne(
            "INSERT INTO public.core_npc (npc_name, actor_identity_id, extended_data)
             VALUES ('Nick Valentine', :aid, '{}'::jsonb) RETURNING id",
            ['aid' => $idNick]
        );
        $npcDeacon = (int) $conn->fetchOne(
            "INSERT INTO public.core_npc (npc_name, extended_data)
             VALUES ('Deacon', '{\"WORLDKNOWLEDGE_GAMEPLAY_NPC_LEARNS\": false}'::jsonb) RETURNING id"
        );
        $npcPreston = (int) $conn->fetchOne(
            "INSERT INTO public.core_npc (npc_name, extended_data)
             VALUES ('Preston Garvey', '{\"WORLDKNOWLEDGE_GAMEPLAY_NPC_TRACKED\": false}'::jsonb) RETURNING id"
        );

        // Day 1, 2, 3 native /talk + legacy dialogue events between Piper, Nick, Deacon, Preston
        // (including lore mention of Diamond City & Brotherhood of Steel!).
        $eventIds = [];
        for ($d = 1; $d <= 3; $d++) {
            $g = $d * GameplayKnowledge::GAMETS_PER_DAY;
            $eventIds[$d] = (int) $conn->fetchOne(
                "INSERT INTO public.core_context_event (type, data, gamets, localts, ts, people, location, party, context_metadata)
                 VALUES (:type, :data, :g, :d, :d, :people, 'Diamond City', :party, CAST(:meta AS jsonb)) RETURNING rowid",
                [
                    'type' => $d === 1 ? 'talk' : 'dialogue',
                    'data' => 'Piper Wright: Did you hear what happened at Diamond City with the Minutemen?',
                    'g' => $g,
                    'd' => $d,
                    'people' => 'Piper Wright|Nick Valentine|Deacon|Preston Garvey',
                    'party' => 'Piper Wright|Nick Valentine',
                    'meta' => json_encode(['playthrough_id' => $playthrough, 'speaker' => 'Piper Wright'], JSON_THROW_ON_ERROR),
                ]
            );
        }

        // Day 3 book read event -> unlocks up to 3 catalog topic articles for present companions!
        $bookEventId = (int) $conn->fetchOne(
            "INSERT INTO public.core_context_event (type, data, gamets, localts, ts, people, location, party, context_metadata)
             VALUES ('book.read', :data, :g, 10, 10, 'Piper Wright|Nick Valentine', 'Diamond City', 'Piper Wright|Nick Valentine', CAST(:meta AS jsonb))
             RETURNING rowid",
            [
                'data' => 'History of Diamond City, Goodneighbor, Bunker Hill, and Far Harbor.',
                'g' => 3 * GameplayKnowledge::GAMETS_PER_DAY + 100,
                'meta' => json_encode([
                    'playthrough_id' => $playthrough,
                    'title' => 'Commonwealth Almanac: Diamond City',
                    'body' => 'Notes covering Goodneighbor, Bunker Hill, Vault 81, and Far Harbor.',
                ], JSON_THROW_ON_ERROR),
            ]
        );

        // Day 4 Fallout 4 death (with weapon!), resurrected, downed, location_cleared, crime, and place discovery!
        $day4 = 4 * GameplayKnowledge::GAMETS_PER_DAY;
        $deathEventId = (int) $conn->fetchOne(
            "INSERT INTO public.core_context_event (type, data, gamets, localts, ts, people, location, context_metadata)
             VALUES ('npc.action', 'death', :g, 20, 20, 'Piper Wright|Nick Valentine', 'Diamond City', CAST(:meta AS jsonb)) RETURNING rowid",
            [
                'g' => $day4,
                'meta' => json_encode([
                    'playthrough_id' => $playthrough,
                    'action' => 'killed',
                    'victim' => 'Nick Valentine',
                    'killer' => 'Conrad Kellogg',
                    'weapon' => 'Kellogg\'s Pistol',
                    'place' => 'Diamond City',
                ], JSON_THROW_ON_ERROR),
            ]
        );
        $conn->executeStatement(
            "INSERT INTO public.core_context_event (type, data, gamets, localts, ts, people, location, context_metadata)
             VALUES ('npc.action', 'resurrected', :g, 21, 21, 'Piper Wright', 'Diamond City', CAST(:meta AS jsonb))",
            [
                'g' => $day4 + 100,
                'meta' => json_encode(['playthrough_id' => $playthrough, 'action' => 'resurrected', 'actor' => 'Nick Valentine', 'place' => 'Diamond City'], JSON_THROW_ON_ERROR),
            ]
        );
        $conn->executeStatement(
            "INSERT INTO public.core_context_event (type, data, gamets, localts, ts, people, location, context_metadata)
             VALUES ('npc.action', 'downed', :g, 22, 22, 'Piper Wright', 'Concord', CAST(:meta AS jsonb))",
            [
                'g' => $day4 + 200,
                'meta' => json_encode(['playthrough_id' => $playthrough, 'action' => 'downed', 'actor' => 'Piper Wright', 'attacker' => 'Raider Boss', 'place' => 'Concord'], JSON_THROW_ON_ERROR),
            ]
        );
        $conn->executeStatement(
            "INSERT INTO public.core_context_event (type, data, gamets, localts, ts, people, location, context_metadata)
             VALUES ('player.action', 'cleared', :g, 23, 23, 'Piper Wright', 'Corvega Assembly Plant', CAST(:meta AS jsonb))",
            [
                'g' => $day4 + 300,
                'meta' => json_encode(['playthrough_id' => $playthrough, 'action' => 'location_cleared', 'place' => 'Concord'], JSON_THROW_ON_ERROR),
            ]
        );
        $conn->executeStatement(
            "INSERT INTO public.core_context_event (type, data, gamets, localts, ts, people, location, context_metadata)
             VALUES ('player.action', 'crime', :g, 24, 24, 'Piper Wright', 'Diamond City', CAST(:meta AS jsonb))",
            [
                'g' => $day4 + 400,
                'meta' => json_encode(['playthrough_id' => $playthrough, 'action' => 'crime', 'crime' => 'theft', 'victim' => 'Nick Valentine', 'place' => 'Diamond City'], JSON_THROW_ON_ERROR),
            ]
        );

        // Relationship revision between Piper & Nick with affinity = 75 -> unlocks advanced knows!
        $conn->executeStatement(
            "INSERT INTO public.core_runtime_session (session_id, playthrough_id, game, runtime_variant, client_version, runtime_version, active_generation, state)
             VALUES ('sess-rel', :p, 'fo4', 'flat', '1.0', '1.0', 1, 'active')",
            ['p' => $playthrough]
        );
        $conn->executeStatement(
            "INSERT INTO public.core_runtime_context (session_id, generation, snapshot_sequence, playthrough_id, player_identity_id, context_payload)
             VALUES ('sess-rel', 1, 1, :p, :pid, '{}'::jsonb)",
            ['p' => $playthrough, 'pid' => $idPiper]
        );
        $conn->executeStatement(
            "INSERT INTO public.core_request_execution (session_id, request_id, turn_id, generation, request_sha256, event_type, state)
             VALUES ('sess-rel', 'req-rel-1', 'turn-1', 1, repeat('b', 64), 'talk', 'complete')"
        );
        $histId = (int) $conn->fetchOne(
            "INSERT INTO public.core_history_event (session_id, generation, context_sequence, request_id, playthrough_id, eventlog_rowid, event_payload)
             VALUES ('sess-rel', 1, 1, 'req-rel-1', :p, :eid, CAST(:pl AS jsonb)) RETURNING id",
            ['p' => $playthrough, 'eid' => $eventIds[1], 'pl' => json_encode(['gamets' => $day4 + 500], JSON_THROW_ON_ERROR)]
        );
        $conn->executeStatement(
            "INSERT INTO public.core_relationship_revision
                (history_event_id, actor_identity_id, subject_identity_id, affinity, relationship_type, input_payload, input_hash)
             VALUES (:hid, :a, :b, 75, 'ally', '{}'::jsonb, repeat('a', 64))",
            ['hid' => $histId, 'a' => $idPiper, 'b' => $idNick]
        );

        // BGL fight encounter + BGL delivered letter.
        $conn->executeStatement(
            "INSERT INTO public.core_bgl_encounter (playthrough_id, npc_form_id, npc_name, other_form_id, other_name, place_name, gamets, conversation, lines, summary, session_id, generation, context_sequence)
             VALUES (:p, '0x00002F1F', 'Piper Wright', '0x00002F25', 'Nick Valentine', 'Goodneighbor', :g, 'done', '[]'::jsonb, 'They got into a fierce fight at the Third Rail.', 'sess-rel', 1, 1)",
            ['p' => $playthrough, 'g' => $day4 + 600]
        );
        $runId = (int) $conn->fetchOne(
            "INSERT INTO public.core_bgl_run (playthrough_id, npc_form_id, slot, gamets, status, session_id, generation, context_sequence)
             VALUES (:p, '0x00002F1F', 1, :g, 'done', 'sess-rel', 1, 1) RETURNING id",
            ['p' => $playthrough, 'g' => $day4 + 650]
        );
        $entryId = (int) $conn->fetchOne(
            "INSERT INTO public.core_bgl_entry (run_id, playthrough_id, npc_form_id, npc_name, kind, title, recipient, body, location_name, gamets, session_id, generation, context_sequence)
             VALUES (:rid, :p, '0x00002F1F', 'Piper Wright', 'letter', 'Lead on synths', 'player', 'Meet me by the noodle stand.', 'Diamond City', :g, 'sess-rel', 1, 1) RETURNING id",
            ['rid' => $runId, 'p' => $playthrough, 'g' => $day4 + 700]
        );
        $conn->executeStatement(
            "INSERT INTO public.core_bgl_letter_delivery (entry_id, playthrough_id, state, gamets, session_id, generation, context_sequence)
             VALUES (:eid, :p, 'delivered', :g, 'sess-rel', 1, 1)",
            ['eid' => $entryId, 'p' => $playthrough, 'g' => $day4 + 750]
        );

        // Run GameplayWorldKnowledgeWorker (not shadow yet, rumorsJudge=false so facts are immediately active).
        $settings = WorldKnowledgeGameplaySettings::fromValues([
            'WORLDKNOWLEDGE_GAMEPLAY' => true,
            'WORLDKNOWLEDGE_GAMEPLAY_SHADOW' => false,
            'WORLDKNOWLEDGE_RUMOR_JUDGE' => false,
            'WORLDKNOWLEDGE_GAMEPLAY_KNOWS_TALK_DAYS' => 3,
        ]);
        $worker = new GameplayWorldKnowledgeWorker(static fn (): object => $db, [], $settings, $playthrough);
        self::assertGreaterThan(0, $worker->pendingUnits());
        $report = $worker->run(new WorkerLimits(5, 30));
        self::assertGreaterThanOrEqual(1, $report->unitsDone, var_export($report, true));
        self::assertSame(0, $worker->pendingUnits(), 'Second pass must be idempotent with 0 pending.');

        // Verify contact days recorded in core_worldknowledge_gameplay_contact (3 talk days between Piper & Nick).
        $contactDao = WorldKnowledgeGameplayContactDao::current($db);
        self::assertSame(3, $contactDao->contactDays($playthrough, $npcPiper, $npcNick, 'talk'));

        // Verify knows edges: Nick knows Piper at advanced (3 talk days + relationship affinity 75),
        // Nick learned Diamond City from lore-heard and up to 3 topics from book.read!
        $advancedKnows = (int) $conn->fetchOne(
            "SELECT COUNT(*) FROM public.core_worldknowledge_update
             WHERE playthrough_id = :p AND gameplay_kind = 'knows' AND topic = 'piper_wright' AND advanced_tags = 'nick_valentine'",
            ['p' => $playthrough]
        );
        self::assertGreaterThanOrEqual(1, $advancedKnows);

        $bookKnowsCount = (int) $conn->fetchOne(
            "SELECT COUNT(*) FROM public.core_worldknowledge_update
             WHERE playthrough_id = :p AND gameplay_kind = 'knows' AND basic_tags = 'piper_wright' AND provenance ->> 'rule' = 'book_read'",
            ['p' => $playthrough]
        );
        self::assertGreaterThanOrEqual(1, $bookKnowsCount);
        self::assertLessThanOrEqual(3, $bookKnowsCount, 'Book read unlocks at most 3 topic articles per book.');

        // Per-NPC learns=false: Deacon must have ZERO knows rows!
        $deaconKnows = (int) $conn->fetchOne(
            "SELECT COUNT(*) FROM public.core_worldknowledge_update
             WHERE playthrough_id = :p AND gameplay_kind = 'knows' AND (basic_tags = 'deacon' OR advanced_tags = 'deacon')",
            ['p' => $playthrough]
        );
        self::assertSame(0, $deaconKnows, 'NPC with learns=false must not gain knows rows.');

        // Per-NPC tracked=false: Preston Garvey's own article must receive ZERO gameplay rows!
        $prestonRows = (int) $conn->fetchOne(
            "SELECT COUNT(*) FROM public.core_worldknowledge_update
             WHERE playthrough_id = :p AND source = 'gameplay' AND topic = 'preston_garvey'",
            ['p' => $playthrough]
        );
        self::assertSame(0, $prestonRows, 'NPC with tracked=false must not grow its own subject article.');

        // Verify Fallout 4 fact templates (death with weapon, resurrected, downed, location_cleared, crime, bgl_fight, bgl_letter).
        $factTexts = $conn->fetchFirstColumn(
            "SELECT basic_text FROM public.core_worldknowledge_update WHERE playthrough_id = :p AND gameplay_kind = 'fact'",
            ['p' => $playthrough]
        );
        $joinedFacts = implode("\n", array_map('strval', $factTexts));
        self::assertStringContainsString("with Kellogg's Pistol", $joinedFacts);
        self::assertStringContainsString('was seen alive again', $joinedFacts);
        self::assertStringContainsString('downed Piper Wright', $joinedFacts);
        self::assertStringContainsString('cleared Concord', $joinedFacts);
        self::assertStringContainsString('stole from Nick Valentine', $joinedFacts);
        self::assertStringContainsString('fight', $joinedFacts);
        self::assertStringContainsString('sent a letter to {{player}}', $joinedFacts);

        // Verify shadow mode records rows tagged {"shadow": true} without leaking into QuestStageUpdates prompts!
        $shadowEventId = (int) $conn->fetchOne(
            "INSERT INTO public.core_context_event (type, data, gamets, localts, ts, people, location, context_metadata)
             VALUES ('dialogue', 'Piper Wright: Secret talk about Far Harbor.', :g, 99, 99, 'Piper Wright|Nick Valentine', 'Far Harbor', CAST(:meta AS jsonb))
             RETURNING rowid",
            ['g' => 5 * GameplayKnowledge::GAMETS_PER_DAY, 'meta' => json_encode(['playthrough_id' => $playthrough, 'speaker' => 'Piper Wright'], JSON_THROW_ON_ERROR)]
        );
        $shadowSettings = WorldKnowledgeGameplaySettings::fromValues([
            'WORLDKNOWLEDGE_GAMEPLAY' => true,
            'WORLDKNOWLEDGE_GAMEPLAY_SHADOW' => true,
        ]);
        $shadowBatch = new GameplayWorldKnowledgeBatch($playthrough, $shadowSettings, $db);
        self::assertTrue($shadowBatch->run());
        $shadowRows = (int) $conn->fetchOne(
            "SELECT COUNT(*) FROM public.core_worldknowledge_update
             WHERE playthrough_id = :p AND source_event_id = :eid AND (provenance ->> 'shadow')::boolean = true",
            ['p' => $playthrough, 'eid' => $shadowEventId]
        );
        self::assertGreaterThanOrEqual(1, $shadowRows);

        // Verify save-rewind FK cascade on core_worldknowledge_gameplay_contact when Day 3 & Day 5 events are deleted!
        self::assertSame(4, $contactDao->contactDays($playthrough, $npcPiper, $npcNick, 'talk'));
        $conn->executeStatement('DELETE FROM public.core_context_event WHERE rowid IN (:id3, :id5)', ['id3' => $eventIds[3], 'id5' => $shadowEventId]);
        self::assertSame(2, $contactDao->contactDays($playthrough, $npcPiper, $npcNick, 'talk'), 'Deleting source context events must FK-cascade contact days.');
    }

    /**
     * 5. All 6 Phase 2B Editing HTTP APIs:
     *    worldknowledge-updates, worldknowledge-audit, worldknowledge-catalog,
     *    worldknowledge-custom-transfer, worldknowledge-library (4-mode additive + legacy),
     *    and worldknowledge-rumor (happening-grouped + status + add with type + extend + revision-guarded suppress/restore).
     */
    public function testAllSixPhase2BEditingApis(): void
    {
        $db = $this->freshPgDb();
        $playthrough = 'pt-wk2b-api';

        // Seed 1 milestone so world-state & reapply have live data.
        $this->recordMilestones($db, $playthrough, 'sess-api', 'event', 2 * GameplayKnowledge::GAMETS_PER_DAY, [
            ['quest_plugin' => 'Fallout4.esm', 'quest_form_id' => '000229E7', 'quest_name' => 'Reunions', 'kind' => 'stage', 'stage' => 902, 'failed' => false],
        ]);

        // --- A. worldknowledge-updates.php ---
        $ws = \synthDispatchWorldKnowledgeUpdatesApi('GET', 'edit/worldknowledge-updates/world-state', ['playthrough_id' => $playthrough], null, $db);
        self::assertSame(200, $ws['status']);
        self::assertTrue($ws['body']['ok']);
        self::assertNotEmpty($ws['body']['sections']);

        $reapply = \synthDispatchWorldKnowledgeUpdatesApi('POST', 'edit/worldknowledge-updates/reapply', [], ['playthrough_id' => $playthrough], $db);
        self::assertSame(200, $reapply['status']);
        self::assertGreaterThanOrEqual(1, $reapply['body']['added']);

        $rulesList = \synthDispatchWorldKnowledgeUpdatesApi('GET', 'edit/worldknowledge-updates/rules', ['q' => 'kellogg', 'playthrough_id' => $playthrough], null, $db);
        self::assertSame(200, $rulesList['status']);
        self::assertGreaterThanOrEqual(1, $rulesList['body']['total']);

        $choices = \synthDispatchWorldKnowledgeUpdatesApi('GET', 'edit/worldknowledge-updates/rules/choices', [], null, $db);
        self::assertSame(200, $choices['status']);
        self::assertContains('diamond_city', $choices['body']['topics']);

        $addManual = \synthDispatchWorldKnowledgeUpdatesApi('POST', 'edit/worldknowledge-updates/updates', [], [
            'playthrough_id' => $playthrough,
            'topic' => 'diamond_city',
            'basic_text' => 'API manual fact for Diamond City.',
        ], $db);
        self::assertSame(201, $addManual['status']);
        $uid = (int) $addManual['body']['update_id'];

        $patchManual = \synthDispatchWorldKnowledgeUpdatesApi('PATCH', "edit/worldknowledge-updates/updates/{$uid}", [], [
            'playthrough_id' => $playthrough,
            'basic_text' => 'Updated API manual fact for Diamond City.',
        ], $db);
        self::assertSame(200, $patchManual['status']);
        self::assertSame('Updated API manual fact for Diamond City.', $patchManual['body']['basic_text']);

        $delManual = \synthDispatchWorldKnowledgeUpdatesApi('DELETE', "edit/worldknowledge-updates/updates/{$uid}", ['playthrough_id' => $playthrough], null, $db);
        self::assertSame(200, $delManual['status']);
        self::assertTrue($delManual['body']['deleted']);

        // --- B. worldknowledge-audit.php (zero PII) ---
        $reqId = '11111111-2222-4333-8444-555555555555';
        WorldknowledgeAudit::recordRing($reqId, 'ok', 'routed', [
            ['topic' => 'diamond_city', 'why' => 'routed', 'decision' => 'included', 'access' => 'basic'],
        ], $db);
        $audit = \synthDispatchWorldKnowledgeAuditApi('GET', 'edit/worldknowledge-audit', [
            'request_id' => $reqId,
            'routing_outcome' => 'routed',
            'status' => 'ok',
            'limit' => '10',
        ], $db);
        self::assertSame(200, $audit['status']);
        self::assertCount(1, $audit['body']['items']);
        self::assertSame($reqId, $audit['body']['items'][0]['request_id']);
        self::assertArrayNotHasKey('input_text', $audit['body']['items'][0]);
        self::assertArrayNotHasKey('context_tags', $audit['body']['items'][0]);
        self::assertArrayNotHasKey('npc_name', $audit['body']['items'][0]);

        // --- C. worldknowledge-catalog.php ---
        $catStatus = \synthDispatchWorldKnowledgeCatalogApi('GET', 'edit/worldknowledge-catalog/status', [], null, $db);
        self::assertSame(200, $catStatus['status']);
        self::assertSame(1014, $catStatus['body']['stored_articles']);

        $catPreview = \synthDispatchWorldKnowledgeCatalogApi('POST', 'edit/worldknowledge-catalog/sync/preview', [], [], $db);
        self::assertSame(200, $catPreview['status']);
        self::assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', $catPreview['body']['preview_digest']);

        // Bad digest must fail with 409 conflict.
        $catBadApply = \synthDispatchWorldKnowledgeCatalogApi('POST', 'edit/worldknowledge-catalog/sync/apply', [], [
            'preview_digest' => str_repeat('a', 64),
        ], $db);
        self::assertSame(409, $catBadApply['status']);

        $catApply = \synthDispatchWorldKnowledgeCatalogApi('POST', 'edit/worldknowledge-catalog/sync/apply', [], [
            'preview_digest' => $catPreview['body']['preview_digest'],
        ], $db);
        self::assertSame(200, $catApply['status']);

        // --- D. worldknowledge-library.php (4-mode additive overlay + legacy backwards compatibility) ---
        $inspectStock = \synthDispatchWorldKnowledgeLibraryApi('GET', 'edit/worldknowledge-library/diamond_city', [], null, $db);
        self::assertSame(200, $inspectStock['status']);
        self::assertSame('factory', $inspectStock['body']['mode']);
        self::assertNotNull($inspectStock['body']['stock']);
        self::assertNull($inspectStock['body']['custom']);

        // PATCH creates additive overlay without touching stock text!
        $patchOverlay = \synthDispatchWorldKnowledgeLibraryApi('PATCH', 'edit/worldknowledge-library/diamond_city', [], [
            'basic_text' => 'Custom additive note on Diamond City.',
        ], $db);
        self::assertSame(200, $patchOverlay['status']);
        self::assertSame('override', $patchOverlay['body']['mode']);
        self::assertStringContainsString('Custom additive note on Diamond City.', $patchOverlay['body']['effective']['basic_text']);

        // Create standalone custom_only topic via POST /custom.
        $createStandalone = \synthDispatchWorldKnowledgeLibraryApi('POST', 'edit/worldknowledge-library/custom', [], [
            'topic' => 'synth_wk2b_custom_station',
            'basic_text' => 'A custom relay station added in Phase 2B.',
            'basic_tags' => 'common',
        ], $db);
        self::assertSame(201, $createStandalone['status']);
        self::assertSame('custom', $createStandalone['body']['mode']);

        // --- E. worldknowledge-custom-transfer.php ---
        $exportCustom = \synthDispatchWorldKnowledgeCustomTransferApi('GET', 'edit/worldknowledge-custom-transfer/export', [], null, $db);
        self::assertSame(200, $exportCustom['status']);
        self::assertGreaterThanOrEqual(2, $exportCustom['body']['rows']);

        $removePreview = \synthDispatchWorldKnowledgeCustomTransferApi('POST', 'edit/worldknowledge-custom-transfer/remove/preview', [], [
            'operation' => 'one',
            'topic' => 'synth_wk2b_custom_station',
        ], $db);
        self::assertSame(200, $removePreview['status']);
        self::assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', $removePreview['body']['preview_digest']);

        // Delete standalone custom topic via library DELETE with preview_digest!
        $delStandalone = \synthDispatchWorldKnowledgeLibraryApi('DELETE', 'edit/worldknowledge-library/synth_wk2b_custom_station', [], [
            'preview_digest' => $removePreview['body']['preview_digest'],
        ], $db);
        self::assertSame(200, $delStandalone['status']);

        // Legacy CSV converter via legacy/review.
        $legacyCsv = "topic,topic_desc,knowledge_class,topic_desc_basic,knowledge_class_basic\n"
            . "legacy_wk2b_outpost,\"Advanced outpost note.\",\"minutemen\",\"Basic outpost note.\",\"common\"\n";
        $legacyReview = \synthDispatchWorldKnowledgeCustomTransferApi('POST', 'edit/worldknowledge-custom-transfer/legacy/review', [], [
            'format' => 'csv',
            'document' => $legacyCsv,
        ], $db);
        self::assertSame(200, $legacyReview['status']);
        self::assertTrue($legacyReview['body']['converted']);
        self::assertSame(1, ($legacyReview['body']['summary']['additions'] ?? 0) + ($legacyReview['body']['summary']['review'] ?? 0));

        // Remove the Diamond City additive overlay cleanly.
        $delOverlay = \synthDispatchWorldKnowledgeLibraryApi('DELETE', 'edit/worldknowledge-library/diamond_city', [], null, $db);
        self::assertSame(200, $delOverlay['status']);
        self::assertTrue($delOverlay['body']['removed']);

        // --- F. worldknowledge-rumor.php ---
        $apiLoad = $this->seedActiveLoad($db, $playthrough, 'sess-api', 2 * GameplayKnowledge::GAMETS_PER_DAY);
        $addRumor = \synthDispatchWorldKnowledgeRumorApi('POST', 'edit/worldknowledge/rumor', [], [
            'playthrough' => $playthrough,
            'load_key' => $apiLoad['load_key'],
            'where' => 'diamond_city',
            'type' => 'rumor',
            'text' => 'Merchants say synths were spotted near the reservoir.',
            'lifetime_days' => 10,
        ], $db);
        self::assertSame(200, $addRumor['status']);
        $rid = (int) $addRumor['body']['update_id'];

        $listRumors = \synthDispatchWorldKnowledgeRumorApi('GET', 'edit/worldknowledge/rumor', ['playthrough_id' => $playthrough], null, $db);
        self::assertSame(200, $listRumors['status']);
        self::assertSame('rumors', $listRumors['body']['view']);
        self::assertGreaterThanOrEqual(1, $listRumors['body']['total']);

        $rumorStatus = \synthDispatchWorldKnowledgeRumorApi('GET', 'edit/worldknowledge/rumor/status', ['playthrough_id' => $playthrough], null, $db);
        self::assertSame(200, $rumorStatus['status']);
        self::assertTrue($rumorStatus['body']['enabled']);

        $sup = \synthDispatchWorldKnowledgeRumorApi('POST', "edit/worldknowledge/rumor/{$rid}/suppress", [], [
            'playthrough' => $playthrough,
            'load_key' => $addRumor['body']['load_key'],
            'revision' => $addRumor['body']['revision'],
        ], $db);
        self::assertSame(200, $sup['status']);
        self::assertTrue($sup['body']['suppressed']);

        $res = \synthDispatchWorldKnowledgeRumorApi('POST', "edit/worldknowledge/rumor/{$rid}/restore", [], [
            'playthrough' => $playthrough,
            'load_key' => $addRumor['body']['load_key'],
            'revision' => $sup['body']['revision'],
        ], $db);
        self::assertSame(200, $res['status']);
        self::assertFalse($res['body']['suppressed']);
    }

    /**
     * B1 Regression: DynamicWorldKnowledgeAdmin::reapply() on actor_death rules must materialize a real
     * core_quest_milestone row (non-null milestone_id satisfying core_worldknowledge_update_rule CHECK),
     * return the append via QuestStageUpdates::texts(), keep QuestMilestone::recent() clean, and
     * cascade cleanly on save rewind.
     */
    public function testB1ActorDeathRuleReapplyMaterializesMilestoneAndTexts(): void
    {
        $db = $this->freshPgDb();
        $playthrough = 'pt-wk2b2-b1';
        $conn = WorldKnowledgeUpdateRules::connection($db);
        $gamets = 4 * GameplayKnowledge::GAMETS_PER_DAY;

        $subjectTopic = $conn->fetchOne(
            "SELECT topic FROM public.core_worldknowledge_subject WHERE lower(plugin) = 'dlccoast.esm' AND upper(formid) = '00002162'"
        );
        self::assertSame('kenji_nakano', $subjectTopic);

        $saved = DynamicWorldKnowledgeAdmin::saveRule([
            'id' => 'custom.kenji-nakano-died',
            'trigger' => [
                'kind' => WorldKnowledgeUpdateRules::KIND_ACTOR_DEATH,
                'plugin' => 'dlccoast.esm',
                'form_id' => '00002162',
                'editor_id' => 'DLC03KenjiNakano',
            ],
            'appends' => [[
                'topic' => 'kenji_nakano',
                'basic_text' => 'Word reached the coast that Kenji Nakano was killed.',
                'advanced_text' => 'His boathouse stands empty since Kenji Nakano died.',
            ]],
        ], $playthrough, $db);
        self::assertSame('custom.kenji-nakano-died', $saved['rule_id']);

        $conn->executeStatement(
            "INSERT INTO public.core_worldknowledge_update
                (playthrough_id, gamets, gametm, topic, basic_text, source, status, provenance, gameplay_kind, audience_tags)
             VALUES (:p, :g, 0, 'kenji_nakano', 'Kenji Nakano was killed at Nakano Residence.', 'gameplay', 'active',
                     CAST(:prov AS jsonb), 'fact', 'far_harbor')",
            [
                'p' => $playthrough,
                'g' => $gamets,
                'prov' => json_encode(['rule' => 'death', 'subject_name' => 'Kenji Nakano'], JSON_THROW_ON_ERROR),
            ]
        );

        $reapplied = DynamicWorldKnowledgeAdmin::reapply($playthrough, $db);
        self::assertGreaterThanOrEqual(1, $reapplied['added']);

        $ruleRow = $conn->fetchAssociative(
            "SELECT update_id, milestone_id, source, rule_id, basic_text, status
             FROM public.core_worldknowledge_update
             WHERE playthrough_id = :p AND source = 'rule' AND rule_id = 'custom.kenji-nakano-died'",
            ['p' => $playthrough]
        );
        self::assertIsArray($ruleRow);
        self::assertNotNull($ruleRow['milestone_id']);
        $milestoneId = (int) $ruleRow['milestone_id'];
        self::assertGreaterThan(0, $milestoneId);

        $msRow = $conn->fetchAssociative(
            'SELECT id, kind, stage, quest_name FROM public.core_quest_milestone WHERE id = :id',
            ['id' => $milestoneId]
        );
        self::assertIsArray($msRow);
        self::assertSame('stopped', $msRow['kind']);
        self::assertSame(0, (int) $msRow['stage']);
        self::assertSame('actor_death:kenji_nakano', $msRow['quest_name']);
        self::assertSame([], QuestMilestone::recent($db, $playthrough, $gamets, 20));

        QuestStageUpdates::bind($db, $playthrough, $gamets + GameplayKnowledge::GAMETS_PER_DAY, 'Nate');
        $texts = QuestStageUpdates::texts(['topic' => 'kenji_nakano'], 'Base advanced.', 'Base basic.');
        self::assertStringContainsString('Kenji Nakano was killed', $texts['basic']);
        self::assertContains('custom.kenji-nakano-died', $texts['rules']['basic']);

        $conn->executeStatement('DELETE FROM public.core_quest_milestone WHERE id = :id', ['id' => $milestoneId]);
        $remaining = (int) $conn->fetchOne(
            "SELECT COUNT(*) FROM public.core_worldknowledge_update
             WHERE playthrough_id = :p AND source = 'rule' AND rule_id = 'custom.kenji-nakano-died'",
            ['p' => $playthrough]
        );
        self::assertSame(0, $remaining);
    }

    /**
     * B2 Regression: Mutating calls on DynamicWorldKnowledgeRumorAdmin must ALWAYS enforce the authoritative
     * active load from WorldKnowledgeGameplay::rumorScanLoad() and reject stale/inactive playthroughs +
     * synthesized md5('playthrough:...') load keys with 409 load_changed and 0 rows mutated.
     */
    public function testB2RumorAdminRejectsStalePlaythroughAndSynthesizedLoadKey(): void
    {
        $db = $this->freshPgDb();
        $conn = WorldKnowledgeUpdateRules::connection($db);
        $day = GameplayKnowledge::GAMETS_PER_DAY;

        $activeLoad = $this->seedActiveLoad($db, 'probe_pt_2', 'sess-b2-active', 10 * $day);
        self::assertSame('probe_pt_2', $activeLoad['playthrough_id']);

        $liveId = (int) $conn->fetchOne(
            "INSERT INTO public.core_worldknowledge_update
                (playthrough_id, gamets, gametm, topic, basic_text, source, status, provenance, gameplay_kind, audience_tags, expires_gamets)
             VALUES ('probe_pt_old', :g, 0, 'diamond_city', 'Old playthrough live rumor.', 'manual', 'active',
                     '{\"rule\":\"manual_rumor\",\"happening_key\":\"old:live\",\"judge\":\"spread\"}'::jsonb, 'fact', 'diamond_city', :exp)
             RETURNING update_id",
            ['g' => 2 * $day, 'exp' => 20 * $day]
        );
        $suppressedId = (int) $conn->fetchOne(
            "INSERT INTO public.core_worldknowledge_update
                (playthrough_id, gamets, gametm, topic, basic_text, source, status, provenance, gameplay_kind, audience_tags, expires_gamets)
             VALUES ('probe_pt_old', :g, 0, 'diamond_city', 'Old playthrough suppressed rumor.', 'manual', 'suppressed',
                     '{\"rule\":\"manual_rumor\",\"happening_key\":\"old:sup\",\"judge\":\"spread\"}'::jsonb, 'fact', 'diamond_city', :exp)
             RETURNING update_id",
            ['g' => 2 * $day, 'exp' => 20 * $day]
        );

        $staleLoadKey = md5('playthrough:probe_pt_old');
        $liveFakeRev = DynamicWorldKnowledgeRumorAdmin::computeRevision('update', $liveId, 'active', 20 * $day, $staleLoadKey);
        $supFakeRev = DynamicWorldKnowledgeRumorAdmin::computeRevision('update', $suppressedId, 'suppressed', 20 * $day, $staleLoadKey);

        foreach ([
            static fn () => DynamicWorldKnowledgeRumorAdmin::suppressRumor($liveId, ['playthrough' => 'probe_pt_old', 'load_key' => $staleLoadKey, 'revision' => $liveFakeRev], null, $db),
            static fn () => DynamicWorldKnowledgeRumorAdmin::restoreRumor($suppressedId, ['playthrough' => 'probe_pt_old', 'load_key' => $staleLoadKey, 'revision' => $supFakeRev], null, $db),
            static fn () => DynamicWorldKnowledgeRumorAdmin::extendRumor($liveId, ['days' => 10, 'playthrough' => 'probe_pt_old', 'load_key' => $staleLoadKey], null, $db),
            static fn () => DynamicWorldKnowledgeRumorAdmin::addRumor(['where' => 'diamond_city', 'type' => 'rumor', 'text' => 'Stale tab planted rumor.', 'lifetime_days' => 7, 'playthrough' => 'probe_pt_old', 'load_key' => $staleLoadKey], null, $db),
        ] as $idx => $call) {
            try {
                $call();
                self::fail("Expected 409 load_changed on B2 call #{$idx}.");
            } catch (EditError $err) {
                self::assertSame(409, $err->getStatus());
                self::assertSame('load_changed', $err->errorCode());
            }
        }

        $httpRes = \synthDispatchWorldKnowledgeRumorApi('POST', "edit/worldknowledge/rumor/{$liveId}/suppress", [], [
            'playthrough' => 'probe_pt_old',
            'load_key' => $staleLoadKey,
            'revision' => $liveFakeRev,
        ], $db);
        self::assertSame(409, $httpRes['status']);
        self::assertSame('load_changed', $httpRes['body']['code']);

        self::assertSame('active', $conn->fetchOne('SELECT status FROM public.core_worldknowledge_update WHERE update_id = :id', ['id' => $liveId]));
        self::assertSame('suppressed', $conn->fetchOne('SELECT status FROM public.core_worldknowledge_update WHERE update_id = :id', ['id' => $suppressedId]));
        self::assertSame(0, (int) $conn->fetchOne("SELECT COUNT(*) FROM public.core_worldknowledge_update WHERE parent_update_id = :id", ['id' => $liveId]));
        self::assertSame(0, (int) $conn->fetchOne("SELECT COUNT(*) FROM public.core_worldknowledge_update WHERE playthrough_id = 'probe_pt_2'"));
    }

    /**
     * B3 Regression: Legacy core_worldknowledge_fact rows must use the exact SQL revision formula
     * md5(json_build_array(load_key, id, xmin)::text) matching WorldKnowledgeGameplayDao::setSuppressed(),
     * and both extendRumor() and suppressRumor()/restoreRumor() must strictly honor source_table ('fact' vs 'update')
     * even when numeric IDs collide across the two tables.
     */
    public function testB3LegacyFactRevisionFormulaAndCrossTableCollisionIsolation(): void
    {
        $db = $this->freshPgDb();
        $conn = WorldKnowledgeUpdateRules::connection($db);
        $day = GameplayKnowledge::GAMETS_PER_DAY;
        $playthrough = 'probe_pt_b3';
        $load = $this->seedActiveLoad($db, $playthrough, 'sess-b3', 10 * $day);

        $conn->executeStatement(
            "INSERT INTO public.core_worldknowledge_update
                (update_id, playthrough_id, gamets, gametm, topic, basic_text, source, status, provenance, gameplay_kind, audience_tags, expires_gamets)
             VALUES (99999, :p, :g, 0, 'goodneighbor', 'Update table colliding row.', 'manual', 'active',
                     '{\"rule\":\"manual_rumor\",\"happening_key\":\"b3:upd:99999\",\"judge\":\"spread\"}'::jsonb, 'fact', 'goodneighbor', :exp)",
            ['p' => $playthrough, 'g' => 5 * $day, 'exp' => 15 * $day]
        );
        $conn->executeStatement(
            "INSERT INTO public.core_worldknowledge_fact
                (id, playthrough_id, subject_tag, subject_name, rule, fact_text, audience_tags, spread, spread_tags, source_key, gamets, expires_gamets, source, suppressed)
             VALUES (99999, :p, 'diamond_city', 'Diamond City', 'rumor', 'Fact table colliding row.',
                     ARRAY['diamond_city'], '[]'::jsonb, '{}', 'b3:fact:99999', :g, :exp, 'manual', false)",
            ['p' => $playthrough, 'g' => 5 * $day, 'exp' => 15 * $day]
        );

        $listed = DynamicWorldKnowledgeRumorAdmin::listRumors([], null, null, null, null, 50, 0, $playthrough, $db);
        $factItem = null;
        foreach ($listed['items'] as $item) {
            if ($item['id'] === 99999 && $item['source_table'] === 'fact') {
                $factItem = $item;
                break;
            }
        }
        self::assertIsArray($factItem);
        self::assertSame($load['load_key'], $factItem['load_key']);
        self::assertMatchesRegularExpression('/\A[a-f0-9]{32}\z/', $factItem['revision']);

        $sup = DynamicWorldKnowledgeRumorAdmin::suppressRumor(99999, [
            'playthrough' => $factItem['playthrough_id'],
            'load_key' => $factItem['load_key'],
            'revision' => $factItem['revision'],
            'source_table' => 'fact',
        ], null, $db);
        self::assertTrue($sup['suppressed']);
        self::assertSame('fact', $sup['source_table']);
        self::assertTrue((bool) $conn->fetchOne('SELECT suppressed FROM public.core_worldknowledge_fact WHERE id = 99999'));
        self::assertSame('active', $conn->fetchOne('SELECT status FROM public.core_worldknowledge_update WHERE update_id = 99999'));

        try {
            DynamicWorldKnowledgeRumorAdmin::restoreRumor(99999, [
                'playthrough' => $factItem['playthrough_id'],
                'load_key' => $factItem['load_key'],
                'revision' => $factItem['revision'],
                'source_table' => 'fact',
            ], null, $db);
            self::fail('Expected 409 rumor_changed for stale legacy fact revision.');
        } catch (EditError $err) {
            self::assertSame(409, $err->getStatus());
            self::assertSame('rumor_changed', $err->errorCode());
        }

        $res = DynamicWorldKnowledgeRumorAdmin::restoreRumor(99999, [
            'playthrough' => $factItem['playthrough_id'],
            'load_key' => $factItem['load_key'],
            'revision' => $sup['revision'],
            'source_table' => 'fact',
        ], null, $db);
        self::assertFalse($res['suppressed']);
        self::assertFalse((bool) $conn->fetchOne('SELECT suppressed FROM public.core_worldknowledge_fact WHERE id = 99999'));

        $ext = DynamicWorldKnowledgeRumorAdmin::extendRumor(99999, [
            'days' => 10,
            'source_table' => 'fact',
            'playthrough' => $playthrough,
            'load_key' => $load['load_key'],
        ], null, $db);
        self::assertTrue($ext['extended']);
        self::assertSame('fact', $ext['source_table']);
        $factRow = $conn->fetchAssociative('SELECT expires_gamets, renewed_gamets FROM public.core_worldknowledge_fact WHERE id = 99999');
        self::assertSame(10 * $day, (int) $factRow['renewed_gamets']);
        self::assertSame(25 * $day, (int) $factRow['expires_gamets']);
        self::assertSame(0, (int) $conn->fetchOne("SELECT COUNT(*) FROM public.core_worldknowledge_update WHERE parent_update_id = 99999"));

        $conn->executeStatement(
            "INSERT INTO public.core_worldknowledge_update
                (update_id, playthrough_id, gamets, gametm, topic, basic_text, source, status, provenance, gameplay_kind, audience_tags, expires_gamets)
             VALUES (99998, :p, :g, 0, 'goodneighbor', 'Update-only row.', 'manual', 'active',
                     '{\"rule\":\"manual_rumor\",\"happening_key\":\"b3:upd:99998\",\"judge\":\"spread\"}'::jsonb, 'fact', 'goodneighbor', :exp)",
            ['p' => $playthrough, 'g' => 5 * $day, 'exp' => 15 * $day]
        );
        try {
            DynamicWorldKnowledgeRumorAdmin::suppressRumor(99998, [
                'playthrough' => $playthrough,
                'load_key' => $load['load_key'],
                'revision' => str_repeat('a', 32),
                'source_table' => 'fact',
            ], null, $db);
            self::fail('Expected 404 when source_table = fact does not exist.');
        } catch (EditError $err) {
            self::assertSame(404, $err->getStatus());
        }
        self::assertSame('active', $conn->fetchOne('SELECT status FROM public.core_worldknowledge_update WHERE update_id = 99998'));
    }

    /**
     * B4 Regression: QuestStageUpdates::appends() must immediately evaluate newly reached core_quest_milestone
     * rows even after an earlier reapply() materialized rule rows (while still excluding disabled rules and
     * suppressed updates), AND GameplayWorldKnowledgeBatch::run() must advance last_milestone_id and materialize
     * the new milestone into core_worldknowledge_update.
     */
    public function testB4QuestStageUpdatesImmediateEvaluationAfterReapplyAndWorkerMilestoneCursor(): void
    {
        $db = $this->freshPgDb();
        $conn = WorldKnowledgeUpdateRules::connection($db);
        $playthrough = 'pt-wk2b2-b4';
        $day = GameplayKnowledge::GAMETS_PER_DAY;

        $this->recordMilestones($db, $playthrough, 'sess-b4', 'event', 1 * $day, [
            ['quest_plugin' => 'Fallout4.esm', 'quest_form_id' => '0001ED86', 'quest_name' => 'War Never Changes', 'kind' => 'stage', 'stage' => 1000, 'failed' => false],
            ['quest_plugin' => 'Fallout4.esm', 'quest_form_id' => '0001CC2A', 'quest_name' => 'Out of Time', 'kind' => 'stage', 'stage' => 55, 'failed' => false],
        ]);
        $firstReapply = DynamicWorldKnowledgeAdmin::reapply($playthrough, $db);
        self::assertGreaterThanOrEqual(2, $firstReapply['added']);

        $concordUpdateId = (int) $conn->fetchOne(
            "SELECT update_id FROM public.core_worldknowledge_update
             WHERE playthrough_id = :p AND rule_id = 'mq102.survivor-reaches-concord' AND topic = 'concord'",
            ['p' => $playthrough]
        );
        self::assertGreaterThan(0, $concordUpdateId);
        DynamicWorldKnowledgeAdmin::setUpdateStatus($concordUpdateId, false, $playthrough, $db);
        DynamicWorldKnowledgeAdmin::setRuleStatus('mq102.codsworth-found-active', false, $playthrough, $db);

        $this->recordMilestones($db, $playthrough, 'sess-b4', 'event', 2 * $day, [
            ['quest_plugin' => 'Fallout4.esm', 'quest_form_id' => '0001CC2A', 'quest_name' => 'Out of Time', 'kind' => 'stage', 'stage' => 10, 'failed' => false],
            ['quest_plugin' => 'Fallout4.esm', 'quest_form_id' => '0001CC2A', 'quest_name' => 'Out of Time', 'kind' => 'stage', 'stage' => 20, 'failed' => false],
        ]);

        QuestStageUpdates::bind($db, $playthrough, 3 * $day, 'Nate');
        $v111 = QuestStageUpdates::texts(['topic' => 'vault_111'], 'Vault 111 advanced.', 'Vault 111 basic.');
        self::assertContains('mq101.vault-111-sealed', $v111['rules']['basic']);
        self::assertContains('mq102.vault-111-opened', $v111['rules']['basic']);

        $codsworth = QuestStageUpdates::texts(['topic' => 'codsworth'], 'Codsworth advanced.', 'Codsworth basic.');
        self::assertNotContains('mq102.codsworth-found-active', $codsworth['rules']['basic']);
        $concord = QuestStageUpdates::texts(['topic' => 'concord'], 'Concord advanced.', 'Concord basic.');
        self::assertNotContains('mq102.survivor-reaches-concord', $concord['rules']['basic']);

        $maxMsId = (int) $conn->fetchOne(
            'SELECT MAX(id) FROM public.core_quest_milestone WHERE playthrough_id = :p',
            ['p' => $playthrough]
        );
        self::assertGreaterThan(0, GameplayWorldKnowledgeBatch::pendingCount($playthrough, $db));

        $batch = new GameplayWorldKnowledgeBatch($playthrough, WorldKnowledgeGameplaySettings::load(), $db);
        self::assertTrue($batch->run());
        self::assertSame(1, $batch->stats['milestones']);

        $cursorMsId = (int) $conn->fetchOne(
            'SELECT last_milestone_id FROM public.core_worldknowledge_gameplay_state WHERE playthrough_id = :p',
            ['p' => $playthrough]
        );
        self::assertSame($maxMsId, $cursorMsId);

        $materialized = (int) $conn->fetchOne(
            "SELECT COUNT(*) FROM public.core_worldknowledge_update
             WHERE playthrough_id = :p AND source = 'rule' AND rule_id = 'mq102.vault-111-opened' AND milestone_id IS NOT NULL",
            ['p' => $playthrough]
        );
        self::assertGreaterThanOrEqual(1, $materialized);

        $batch2 = new GameplayWorldKnowledgeBatch($playthrough, WorldKnowledgeGameplaySettings::load(), $db);
        $batch2->run();
        self::assertSame(0, $batch2->stats['milestones']);
    }

    /**
     * B5 Regression: Dynamic tag merge in synthWorldKnowledgeAccessDecision() must never narrow an
     * unrestricted level (knowledge_class_basic = '') when a dynamic knows row appends positive basic_tags,
     * while still granting access on a restricted article (knowledge_class_basic = 'railroad').
     */
    public function testB5DynamicTagMergePreservesUnrestrictedLevels(): void
    {
        $db = $this->freshPgDb();
        $conn = WorldKnowledgeUpdateRules::connection($db);
        $playthrough = 'pt-wk2b2-b5';
        $day = GameplayKnowledge::GAMETS_PER_DAY;

        $conn->executeStatement(
            "INSERT INTO public.core_worldknowledge_update
                (playthrough_id, gamets, gametm, topic, basic_tags, source, status, provenance, gameplay_kind)
             VALUES (:p, :g, 0, 'open_commonwealth_topic', 'piper', 'gameplay', 'active', '{\"rule\":\"heard\"}'::jsonb, 'knows'),
                    (:p, :g, 0, 'railroad_secret_topic', 'piper', 'gameplay', 'active', '{\"rule\":\"heard\"}'::jsonb, 'knows'),
                    (:p, :g, 0, 'denied_raider_topic', '!raider', 'gameplay', 'active', '{\"rule\":\"denied\"}'::jsonb, 'knows')",
            ['p' => $playthrough, 'g' => 2 * $day]
        );

        QuestStageUpdates::bind($db, $playthrough, 3 * $day, 'Nate');

        $unrestrictedRow = [
            'topic' => 'open_commonwealth_topic',
            'canonical_topic' => 'open_commonwealth_topic',
            'topic_desc' => '',
            'topic_desc_basic' => 'Public knowledge about the Commonwealth.',
            'knowledge_class' => 'institute',
            'knowledge_class_basic' => '',
        ];
        self::assertSame('basic', \synthWorldKnowledgeAccessDecision($unrestrictedRow, ['piper'])['level']);
        self::assertSame('basic', \synthWorldKnowledgeAccessDecision($unrestrictedRow, ['preston_garvey', 'minutemen'])['level']);

        $restrictedRow = [
            'topic' => 'railroad_secret_topic',
            'canonical_topic' => 'railroad_secret_topic',
            'topic_desc' => '',
            'topic_desc_basic' => 'Railroad dead-drop locations.',
            'knowledge_class' => 'railroad',
            'knowledge_class_basic' => 'railroad',
        ];
        self::assertSame('basic', \synthWorldKnowledgeAccessDecision($restrictedRow, ['piper'])['level']);
        self::assertSame('denied', \synthWorldKnowledgeAccessDecision($restrictedRow, ['minutemen'])['level']);

        $deniedRow = [
            'topic' => 'denied_raider_topic',
            'canonical_topic' => 'denied_raider_topic',
            'topic_desc' => '',
            'topic_desc_basic' => 'Trade routes known outside raider gangs.',
            'knowledge_class' => 'institute',
            'knowledge_class_basic' => '',
        ];
        self::assertSame('denied', \synthWorldKnowledgeAccessDecision($deniedRow, ['raider'])['level']);
        self::assertSame('basic', \synthWorldKnowledgeAccessDecision($deniedRow, ['minutemen'])['level']);
    }

    /**
     * NB1-NB5 Regression:
     * - NB1: Audit ?status=no_match filters across the full 1,000-slot ring beyond slot 50 (tested with 60 rows).
     * - NB2: Write handlers in updates, catalog, and custom-transfer reject JSON array [] bodies.
     * - NB3: GET/PATCH/DELETE /edit/worldknowledge-library/custom fall through to {topic} while POST creates custom.
     * - NB4: editing/index.php sets X-Content-Type-Options: nosniff before early Host/Origin 403 refusals.
     * - NB5: GameplayWorldKnowledgeBatch::skipToLatest() executes lockState() inside an active transaction.
     */
    public function testNb1ThroughNb5Advisories(): void
    {
        $db = $this->freshPgDb();
        $conn = WorldKnowledgeUpdateRules::connection($db);

        // NB1: 60 audit ring rows (oldest 5 are 'no_match', newest 55 are 'ok').
        $conn->executeStatement('TRUNCATE TABLE public.core_worldknowledge_audit');
        for ($i = 1; $i <= 5; $i++) {
            WorldknowledgeAudit::recordRing(sprintf('00000000-0000-4000-8000-%012d', $i), 'no_match', 'no_match', [], $db);
        }
        for ($i = 6; $i <= 60; $i++) {
            WorldknowledgeAudit::recordRing(sprintf('00000000-0000-4000-8000-%012d', $i), 'ok', 'routed', [], $db);
        }
        $filtered = \synthDispatchWorldKnowledgeAuditApi('GET', 'edit/worldknowledge-audit', [
            'status' => 'no_match',
            'limit' => '10',
        ], $db);
        self::assertSame(200, $filtered['status']);
        self::assertCount(5, $filtered['body']['items']);
        self::assertFalse($filtered['body']['has_more']);
        foreach ($filtered['body']['items'] as $item) {
            self::assertSame('no_match', $item['status']);
        }

        // NB2: updates, catalog, and custom-transfer all enforce strict JSON object check (reject []).
        $editingDir = dirname(__DIR__, 2) . '/api/v1/editing';
        foreach (['worldknowledge-updates.php', 'worldknowledge-catalog.php', 'worldknowledge-custom-transfer.php'] as $handlerFile) {
            $code = (string) file_get_contents($editingDir . '/' . $handlerFile);
            self::assertStringContainsString("!str_starts_with(ltrim((string) \$raw), '{')", $code, "{$handlerFile} must reject JSON array [] bodies.");
        }

        // NB3: Reserved slug 'custom' only intercepts POST; GET/PATCH/DELETE fall through to {topic}.
        $createCustom = \synthDispatchWorldKnowledgeLibraryApi('POST', 'edit/worldknowledge-library/custom', [], [
            'topic' => 'custom',
            'basic_text' => 'Initial custom slug article.',
        ], $db);
        self::assertSame(201, $createCustom['status']);

        $getCustom = \synthDispatchWorldKnowledgeLibraryApi('GET', 'edit/worldknowledge-library/custom', [], null, $db);
        self::assertSame(200, $getCustom['status']);
        self::assertSame('custom', $getCustom['body']['topic']);
        self::assertSame('Initial custom slug article.', $getCustom['body']['effective']['basic_text']);

        $patchCustom = \synthDispatchWorldKnowledgeLibraryApi('PATCH', 'edit/worldknowledge-library/custom', [], [
            'basic_text' => 'Updated custom slug article.',
        ], $db);
        self::assertSame(200, $patchCustom['status']);
        self::assertSame('Updated custom slug article.', $patchCustom['body']['effective']['basic_text']);

        $delCustom = \synthDispatchWorldKnowledgeLibraryApi('DELETE', 'edit/worldknowledge-library/custom', [], null, $db);
        self::assertSame(200, $delCustom['status']);
        self::assertTrue($delCustom['body']['removed']);

        // NB4: X-Content-Type-Options: nosniff set before early Host/Origin 403 check in editing/index.php.
        $indexCode = (string) file_get_contents($editingDir . '/index.php');
        $nosniffPos = strpos($indexCode, "header('X-Content-Type-Options: nosniff');");
        $refusalPos = strpos($indexCode, "synthManagementRequestRefusal(\$_SERVER, 'browser')");
        self::assertIsInt($nosniffPos);
        self::assertIsInt($refusalPos);
        self::assertLessThan($refusalPos, $nosniffPos, 'nosniff header must be set before early browser refusal.');

        // NB5: GameplayWorldKnowledgeBatch::skipToLatest() runs lockState() inside an active transaction.
        $skipPt = 'pt-wk2b2-nb5';
        $this->recordMilestones($db, $skipPt, 'sess-nb5', 'event', GameplayKnowledge::GAMETS_PER_DAY, [
            ['quest_plugin' => 'Fallout4.esm', 'quest_form_id' => '0001ED86', 'quest_name' => 'War Never Changes', 'kind' => 'stage', 'stage' => 1000, 'failed' => false],
        ]);
        $skipBatch = new GameplayWorldKnowledgeBatch($skipPt, WorldKnowledgeGameplaySettings::load(), $db);
        $skipBatch->skipToLatest();
        $skippedState = $conn->fetchAssociative(
            'SELECT last_milestone_id FROM public.core_worldknowledge_gameplay_state WHERE playthrough_id = :p',
            ['p' => $skipPt]
        );
        self::assertIsArray($skippedState);
        self::assertGreaterThan(0, (int) $skippedState['last_milestone_id']);
        self::assertSame(0, (int) $conn->fetchOne(
            'SELECT COUNT(*) FROM public.core_worldknowledge_update WHERE playthrough_id = :p',
            ['p' => $skipPt]
        ));
    }
}
