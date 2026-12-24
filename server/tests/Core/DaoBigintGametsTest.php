<?php

declare(strict_types=1);

namespace Synth\Tests\Core;

use Synth\Bootstrap;
use Synth\Core\DbManager\Dao\AiQuestDao;
use Synth\Core\DbManager\Dao\QuestMilestoneDao;
use Synth\Core\DbManager\Dao\QuestWitnessDao;
use Synth\Core\DbManager\Database;

require_once dirname(__DIR__) . '/Fixtures/DatabaseTestCase.php';

/**
 * Regression test for the 4 remaining DAO queries using (? = 0 OR gamets <= ?):
 * verifies gamets > 2^31 - 1 (e.g. 834_000_000_000) never overflows PostgreSQL int4.
 */
final class DaoBigintGametsTest extends \DatabaseTestCase
{
    public function testQuestMilestoneWitnessAiQuestAndTimelineDaosAcceptBigintGamets(): void
    {
        Database::reset();
        \sql::resetConnection();
        $db = new \sql();
        Bootstrap::set('db', $db);
        Database::boot($db);
        $conn = Database::getEntityManager()->getConnection();

        $playthroughId = 'pt-bigint-gamets';
        $sessionId = 'sess-bigint-gamets';
        $cutoff = 834_000_000_000;
        $before = 833_999_999_000;
        $after = 834_000_001_000;

        // 1. QuestMilestoneDao::recent() & reachedStages()
        $conn->executeStatement(
            "INSERT INTO public.core_quest_milestone
                (playthrough_id, session_id, quest_plugin, quest_form_id, quest_name, kind, stage, failed, source, gamets)
             VALUES
                (?, ?, 'Fallout4.esm', '0x0001CC2A', 'When Freedom Calls', 'stage', 20, FALSE, 'event', ?),
                (?, ?, 'Fallout4.esm', '0x0001CC2A', 'When Freedom Calls', 'stage', 30, FALSE, 'event', ?)",
            [$playthroughId, $sessionId, $before, $playthroughId, $sessionId, $after]
        );

        $milestoneDao = QuestMilestoneDao::current($db);
        $recentMilestones = $milestoneDao->recent($playthroughId, $cutoff, 10);
        self::assertCount(1, $recentMilestones);
        self::assertSame(20, $recentMilestones[0]['stage']);
        self::assertSame($before, $recentMilestones[0]['gamets']);

        $reachedStages = $milestoneDao->reachedStages($playthroughId, $cutoff, 10);
        self::assertCount(1, $reachedStages);
        self::assertSame(20, $reachedStages[0]['stage']);

        // 2. QuestWitnessDao::recent()
        $conn->executeStatement(
            "INSERT INTO public.core_quest_witness
                (playthrough_id, session_id, quest_plugin, quest_form_id, kind, stage, failed, quest_name, objective_text, actor_form_id, actor_origin_plugin, gamets)
             VALUES
                (?, ?, 'Fallout4.esm', '0x0001CC2A', 'stage', 20, FALSE, 'When Freedom Calls', 'Clear the museum.', '0x00019FD9', 'Fallout4.esm', ?),
                (?, ?, 'Fallout4.esm', '0x0001CC2A', 'stage', 30, FALSE, 'When Freedom Calls', 'Meet Preston.', '0x00019FD9', 'Fallout4.esm', ?)",
            [$playthroughId, $sessionId, $before, $playthroughId, $sessionId, $after]
        );

        $witnessDao = QuestWitnessDao::current($db);
        $recentWitness = $witnessDao->recent($playthroughId, '0x00019FD9', 'Fallout4.esm', $cutoff, 10);
        self::assertCount(1, $recentWitness);
        self::assertSame(20, $recentWitness[0]['stage']);
        self::assertSame($before, $recentWitness[0]['gamets']);

        // 3. AiQuestDao::reachedSteps()
        $questId = '11111111-1111-4111-8111-111111111111';
        $conn->executeStatement(
            'INSERT INTO public.core_ai_quest (quest_id, playthrough_id, latest_revision) VALUES (?, ?, 1)',
            [$questId, $playthroughId]
        );
        $conn->executeStatement(
            "INSERT INTO public.core_ai_quest_definition (quest_id, revision, character_ids, definition) VALUES (?, 1, '{1}', '{}'::jsonb)",
            [$questId]
        );
        $conn->executeStatement(
            "INSERT INTO public.core_ai_quest_progress (quest_id, revision, step_index, step_id, character_id, source, gamets)
             VALUES
                (?, 1, 0, 'step-0', 1, 'model', ?),
                (?, 1, 1, 'step-1', 1, 'model', ?)",
            [$questId, $before, $questId, $after]
        );

        $aiQuestDao = AiQuestDao::current($db);
        $reached = $aiQuestDao->reachedSteps([['quest_id' => $questId, 'revision' => 1]], $cutoff);
        self::assertArrayHasKey($questId, $reached);
        self::assertArrayHasKey(0, $reached[$questId]);
        self::assertArrayNotHasKey(1, $reached[$questId]);

        // 4. Static check that TimelineStateDao.php uses CAST(? AS bigint) = 0
        $timelineSource = (string) file_get_contents(
            dirname(__DIR__, 2) . '/core/dbmanager/dao/TimelineStateDao.php'
        );
        self::assertStringContainsString('CAST(? AS bigint) = 0 OR NOT EXISTS', $timelineSource);
    }
}
