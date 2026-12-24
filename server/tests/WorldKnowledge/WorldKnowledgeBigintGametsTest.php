<?php

declare(strict_types=1);

namespace Synth\Tests\WorldKnowledge;

use DatabaseTestCase;
use sql;
use Synth\Core\DbManager\Database;
use Synth\Managers\WorldKnowledgeManager\NpcKnowledgeMap;
use Synth\Managers\WorldKnowledgeManager\PersonSubjects;
use Synth\Managers\WorldKnowledgeManager\QuestStageUpdates;
use Synth\Managers\WorldKnowledgeManager\WorldKnowledgeUpdateRules;

require_once dirname(__DIR__) . '/Fixtures/DatabaseTestCase.php';

/**
 * Regression test for live PostgreSQL 17 bigint gamets overflow:
 * `WHERE ... (:now = 0 OR gamets <= :now)` caused PostgreSQL to infer `$2` as int4 and fail with
 * `ERROR: value "834000000000" is out of range for type integer` whenever gamets exceeded 2^31-1.
 */
final class WorldKnowledgeBigintGametsTest extends DatabaseTestCase
{
    private const PLAYTHROUGH = 'pt-wk-bigint-834000000000';
    private const BIG_GAMETS = 834_000_000_000;

    private ?sql $db = null;

    public function setUp(): void
    {
        parent::setUp();
        $this->db = new sql();
        \Synth\Bootstrap::set('db', $this->db);
        Database::reset();
        Database::boot($this->db);
        PersonSubjects::resetCache();
        QuestStageUpdates::bind(null, '', 0, '');
    }

    public function tearDown(): void
    {
        QuestStageUpdates::bind(null, '', 0, '');
        PersonSubjects::resetCache();
        Database::reset();
        if ($this->db !== null) {
            $this->db->close();
            $this->db = null;
        }
        parent::tearDown();
    }

    public function testQuestStageUpdatesAndNpcKnowledgeMapAcceptBigintGametsAboveInt32(): void
    {
        $conn = WorldKnowledgeUpdateRules::connection($this->db);
        $conn->executeStatement("DELETE FROM public.core_runtime_session WHERE state = 'active'");
        $conn->executeStatement(
            "INSERT INTO public.core_runtime_session
                (session_id, playthrough_id, game, runtime_variant, client_version, runtime_version, active_generation, state)
             VALUES ('sess-bigint', :pt, 'fo4', 'flat', '1.0', '1.0', 1, 'active')",
            ['pt' => self::PLAYTHROUGH]
        );
        $conn->executeStatement(
            "INSERT INTO public.core_context_event (type, data, gamets, localts, ts)
             VALUES ('chat', 'Diamond City patrol', :gts, 1700000000, 1700000000)",
            ['gts' => self::BIG_GAMETS]
        );
        $conn->executeStatement(
            "INSERT INTO public.core_quest_milestone
                (playthrough_id, session_id, quest_plugin, quest_form_id, quest_name, kind, stage, failed, source, gamets)
             VALUES (:pt, 'sess-bigint', 'Fallout4.esm', '0x0001CC2A', 'Out of Time', 'stage', 100, false, 'event', :gts)",
            ['pt' => self::PLAYTHROUGH, 'gts' => self::BIG_GAMETS - 10_000]
        );
        $conn->executeStatement(
            "INSERT INTO public.core_worldknowledge_update
                (playthrough_id, topic, basic_text, basic_tags, source, status, gamets, gametm)
             VALUES (:pt, 'sanctuary_hills', 'Sanctuary Hills has been fortified with turrets.', 'sanctuary,commonwealth', 'manual', 'active', :gts, 0)",
            ['pt' => self::PLAYTHROUGH, 'gts' => self::BIG_GAMETS - 5_000]
        );
        $conn->executeStatement(
            "INSERT INTO public.core_worldknowledge_update
                (playthrough_id, topic, gameplay_kind, basic_text, basic_tags, audience_tags, source, status, gamets, gametm)
             VALUES (:pt, 'sanctuary_hills', 'knows', 'Fortified settlement.', 'sanctuary', 'sanctuary', 'gameplay', 'active', :gts, 0)",
            ['pt' => self::PLAYTHROUGH, 'gts' => self::BIG_GAMETS - 2_000]
        );
        $npcId = (int) $conn->fetchOne(
            "INSERT INTO public.core_npc (npc_name, profile_id, worldknowledge_tags, extended_data)
             VALUES ('Preston Garvey', 1, 'sanctuary,commonwealth', '{}'::jsonb) RETURNING id"
        );

        // 1. QuestStageUpdates::texts() must execute both core_worldknowledge_update and core_quest_milestone
        // queries with gamets = 834,000,000,000 without throwing an integer out-of-range error.
        \Synth\Bootstrap::set('WORLDKNOWLEDGE_UPDATES_ENABLED', true);
        \Synth\Bootstrap::set('WORLDKNOWLEDGE_UPDATES_SHADOW', false);
        QuestStageUpdates::bind($this->db, self::PLAYTHROUGH, self::BIG_GAMETS, 'Nate');
        $result = QuestStageUpdates::texts(
            ['topic' => 'sanctuary_hills'],
            'Sanctuary Hills advanced lore.',
            'Sanctuary Hills is a pre-war neighborhood.'
        );
        self::assertStringContainsString('Sanctuary Hills has been fortified with turrets.', $result['basic']);

        // 2. NpcKnowledgeMap::build() must also execute its core_quest_milestone and core_worldknowledge_update
        // queries cleanly with gamets = 834,000,000,000.
        $map = NpcKnowledgeMap::build($npcId, false, $this->db);
        self::assertIsArray($map);
        self::assertArrayHasKey('items', $map);
        self::assertArrayHasKey('groups', $map);
        self::assertSame(self::BIG_GAMETS, $map['playthrough']['now_gamets'] ?? self::BIG_GAMETS);
    }
}
