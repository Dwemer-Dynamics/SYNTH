<?php

declare(strict_types=1);

namespace Synth\Tests\WorldKnowledge;

use DateTimeImmutable;
use DateTimeZone;
use Synth\Core\DbManager\Database;
use Synth\Core\Entities\System\WorldKnowledgeCustom;
use Synth\Managers\WorldKnowledgeManager\GameplayKnowledge;
use Synth\Managers\WorldKnowledgeManager\NpcKnowledgeMap;
use Synth\Managers\WorldKnowledgeManager\PersonSubjects;

require_once dirname(__DIR__) . '/Fixtures/DatabaseTestCase.php';
require_once dirname(__DIR__, 2) . '/core/dbmanager/SchemaMigrations.php';
require_once dirname(__DIR__, 2) . '/core/entities/dialogue.php';
require_once dirname(__DIR__, 2) . '/api/v1/editing/npc-worldknowledge-map.php';

/**
 * End-to-end PostgreSQL 17 tests for full-catalog NpcKnowledgeMap and GET /api/v1/edit/npc/{id}/worldknowledge-map:
 * - Full 1,014+ catalog + additive core_worldknowledge_custom + standalone custom + dynamic + gameplay unlocks
 * - PersonSubjects::isOwnArticle() own-article exclusion & K3 reader_tags inheritance
 * - Stripped esoteric tag, !tag > knowall precedence, denial-only open
 * - Fallout 4 prewar base-ID isolation (2077 readers only see explicit prewar rows)
 * - ?common=1 toggle and ?topic=<slug> exact reader preview
 * - HTTP dispatcher validation (200 / 400 / 404 / 405)
 */
final class WorldKnowledgeNpcMapTest extends \DatabaseTestCase
{
    private function freshPgDb(): \sql
    {
        if (\Synth\Bootstrap::db() instanceof \sql) {
            \Synth\Bootstrap::db()->close();
            \Synth\Bootstrap::forget('db');
        }
        \sql::resetConnection();
        $db = new \sql();
        \Synth\Bootstrap::set('db', $db);
        Database::boot($db);
        PersonSubjects::resetCache();

        return $db;
    }

    private function seedPlaythrough(\sql $db, string $playthroughId, int $gamets = 200000000): void
    {
        $conn = \Synth\Managers\WorldKnowledgeManager\WorldKnowledgeUpdateRules::connection($db);
        $conn->executeStatement("DELETE FROM public.core_runtime_session WHERE state = 'active'");
        $conn->executeStatement(
            "INSERT INTO public.core_runtime_session
                (session_id, playthrough_id, game, runtime_variant, client_version, runtime_version, active_generation, state)
             VALUES (:sid, :pt, 'fo4', 'flat', '1.0', '1.0', 1, 'active')",
            ['sid' => 'sess-' . $playthroughId, 'pt' => $playthroughId]
        );
        $conn->executeStatement(
            "INSERT INTO public.core_context_event (type, data, gamets, localts, ts)
             VALUES ('chat', 'Sanctuary patrol report', :gts, 1700000000, 1700000000)",
            ['gts' => $gamets]
        );
    }

    private function insertNpc(
        \sql $db,
        string $name,
        string $tags,
        array $extendedData = [],
        string $playthroughId = 'pt_map_test'
    ): int {
        $conn = \Synth\Managers\WorldKnowledgeManager\WorldKnowledgeUpdateRules::connection($db);
        $baseId = (string) ($extendedData['baseid'] ?? '00099901');
        $plugin = (string) ($extendedData['base_origin_plugin'] ?? 'Fallout4.esm');
        $actorId = (int) $conn->fetchOne(
            "INSERT INTO public.core_actor_identity (game, playthrough_id, origin_plugin, full_form_id, display_name)
             VALUES ('fo4', :pt, :plugin, :form, :name)
             RETURNING id",
            [
                'pt' => $playthroughId,
                'plugin' => $plugin,
                'form' => '0x' . strtoupper((string) preg_replace('/^0x/i', '', $baseId)),
                'name' => $name,
            ]
        );

        return (int) $conn->fetchOne(
            "INSERT INTO public.core_npc (npc_name, actor_identity_id, scope_playthrough_id, worldknowledge_tags, extended_data, metadata)
             VALUES (:name, :aid, :pt, :tags, :ext::jsonb, '{}'::jsonb)
             RETURNING id",
            [
                'name' => $name,
                'aid' => $actorId,
                'pt' => $playthroughId,
                'tags' => $tags,
                'ext' => json_encode($extendedData, JSON_THROW_ON_ERROR),
            ]
        );
    }

    public function testFullCatalogCustomDynamicGameplayAndOwnSubjectExclusion(): void
    {
        $db = $this->freshPgDb();
        $pt = 'pt_map_full_1';
        $now = 250000000;
        $this->seedPlaythrough($db, $pt, $now);

        // Cathy is a real K3 subject in fallout_worldknowledge_subjects.csv:
        // fallout4.esm,00002CCF,cathy,"commonwealth,diamond_city"
        $npcId = $this->insertNpc($db, 'Cathy', 'minutemen,esoteric', [
            'base_origin_plugin' => 'Fallout4.esm',
            'baseid' => '00002CCF',
        ], $pt);

        $utcNow = new DateTimeImmutable('now', new DateTimeZone('UTC'));

        // 1. Additive custom overlay on a stock article (diamond_city)
        WorldKnowledgeCustom::create([
            'topic' => 'diamond_city',
            'basic_text' => 'Custom overlay note: Power Noodles added a new brahmin broth.',
            'advanced_text' => 'Custom insider note: Security checks caravan manifests at sundown.',
            'advanced_tags' => 'minutemen',
        ], $utcNow, null, $db);

        // 2. Standalone custom_only article with !minutemen denial (must deny even knowall!)
        WorldKnowledgeCustom::create([
            'topic' => 'institute_black_ledger',
            'basic_text' => 'Secret synth courier routes.',
            'basic_tags' => 'institute,!minutemen',
            'advanced_text' => 'SRB directorate clearance codes.',
            'advanced_tags' => 'institute,!minutemen',
        ], $utcNow, null, $db);

        // 3. Standalone custom_only article with denial-only rule (!raider -> open to non-raiders)
        WorldKnowledgeCustom::create([
            'topic' => 'commonwealth_caravan_code',
            'basic_text' => 'Bunker Hill caravan whistle signals used across the roads.',
            'basic_tags' => '!raider',
        ], $utcNow, null, $db);

        // 4. Dynamic manual update + gameplay knows unlock + gameplay fact on active playthrough
        $conn = \Synth\Managers\WorldKnowledgeManager\WorldKnowledgeUpdateRules::connection($db);
        $conn->executeStatement(
            "INSERT INTO public.core_worldknowledge_update
                (playthrough_id, gamets, gametm, topic, basic_text, source, status, provenance)
             VALUES (:pt, :gts, :gts, 'diamond_city', 'Yesterday market guards doubled the gate patrol.', 'manual', 'active', '{}'::jsonb)",
            ['pt' => $pt, 'gts' => $now - GameplayKnowledge::GAMETS_PER_DAY]
        );
        $conn->executeStatement(
            "INSERT INTO public.core_worldknowledge_update
                (playthrough_id, gamets, gametm, topic, basic_text, basic_tags, source, status, gameplay_kind, audience_tags, expires_gamets, provenance)
             VALUES (:pt, :gts, :gts, 'quincy_ruins', 'Minutemen scouts spotted Gunners reinforcing Quincy.', NULL, 'gameplay', 'active', 'fact', 'minutemen', :exp, '{\"severity\":\"notable\",\"shadow\":false}'::jsonb)",
            ['pt' => $pt, 'gts' => $now - 1000, 'exp' => $now + 7 * GameplayKnowledge::GAMETS_PER_DAY]
        );

        // Build map without common articles expanded
        $map = NpcKnowledgeMap::build($npcId, false, $db);
        $this->assertNotNull($map);
        $this->assertSame('full_catalog', $map['scope']);
        $this->assertFalse($map['with_common']);
        $this->assertGreaterThanOrEqual(1014, $map['counts']['catalog_scanned']);

        // K3 reader tags inherited & esoteric stripped
        $this->assertContains('commonwealth', $map['npc']['tags']);
        $this->assertContains('diamond_city', $map['npc']['tags']);
        $this->assertContains('minutemen', $map['npc']['tags']);
        $this->assertNotContains('esoteric', $map['npc']['tags']);

        // Own-article exclusion: Cathy's own article 'cathy' must be excluded from items & listed in own_topics
        $this->assertContains('cathy', $map['npc']['own_topics']);
        $topicsNoCommon = array_column($map['items'], 'topic');
        $this->assertNotContains('cathy', $topicsNoCommon);
        $this->assertNotContains('institute_black_ledger', $topicsNoCommon);

        // Common group is counted and marked collapsed when ?common=0
        $groupsByKey = array_column($map['groups'], null, 'key');
        $this->assertArrayHasKey('common', $groupsByKey);
        $this->assertTrue($groupsByKey['common']['collapsed']);
        $this->assertGreaterThan(0, $groupsByKey['common']['count']);
        $this->assertLessThan($map['counts']['total'], $map['counts']['shown']);

        // Gameplay fact on quincy is marked with recent gain
        $itemsByTopic = array_column($map['items'], null, 'topic');
        $this->assertArrayHasKey('quincy_ruins', $itemsByTopic);
        $this->assertNotNull($itemsByTopic['quincy_ruins']['gain']);
        $this->assertSame('fact', $itemsByTopic['quincy_ruins']['gain']['kind']);
        $this->assertTrue($itemsByTopic['quincy_ruins']['gain']['recent']);

        // Build map WITH ?common=1: common items (including denial-only commonwealth_caravan_code) are now listed
        $mapCommon = NpcKnowledgeMap::build($npcId, true, $db);
        $this->assertNotNull($mapCommon);
        $this->assertTrue($mapCommon['with_common']);
        $this->assertSame($mapCommon['counts']['total'], $mapCommon['counts']['shown']);
        $topicsWithCommon = array_column($mapCommon['items'], 'topic');
        $this->assertContains('commonwealth_caravan_code', $topicsWithCommon);
        $this->assertNotContains('cathy', $topicsWithCommon);

        // ?topic=diamond_city reader preview returns composed stock + custom + dynamic text
        $preview = NpcKnowledgeMap::article($npcId, 'diamond_city', $db);
        $this->assertNotNull($preview);
        $this->assertSame('diamond_city', $preview['topic']);
        $this->assertSame('advanced', $preview['access']);
        $this->assertSame('factory+custom+dynamic', $preview['source']);
        $this->assertStringContainsString('Custom insider note', $preview['content']);
        $this->assertStringContainsString('Yesterday market guards doubled the gate patrol.', $preview['content']);
        $this->assertNotEmpty($preview['dynamic_appends']);
        $this->assertNotSame('', $preview['reason']);
    }

    public function testNegativeTagDeniesKnowallAndPrewarIsolationEnforced(): void
    {
        $db = $this->freshPgDb();
        $pt = 'pt_map_rules_2';
        $this->seedPlaythrough($db, $pt, 180000000);

        $utcNow = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        WorldKnowledgeCustom::create([
            'topic' => 'railroad_safehouse_cipher',
            'advanced_text' => 'Ticonderoga dead-drop cipher.',
            'advanced_tags' => 'railroad,!institute',
        ], $utcNow, null, $db);

        // NPC with both knowall and institute: !institute MUST deny even knowall!
        $knowallId = $this->insertNpc($db, 'Institute Scholar', 'knowall,institute,esoteric', [
            'base_origin_plugin' => 'Fallout4.esm',
            'baseid' => '00099911',
        ], $pt);
        $knowallMap = NpcKnowledgeMap::build($knowallId, true, $db);
        $this->assertNotNull($knowallMap);
        $this->assertNotContains('esoteric', $knowallMap['npc']['tags']);
        $this->assertNotContains('railroad_safehouse_cipher', array_column($knowallMap['items'], 'topic'));
        $this->assertNull(NpcKnowledgeMap::article($knowallId, 'railroad_safehouse_cipher', $db));

        // Pre-War 2077 NPC (Fallout4.esm 000AA763 base ID isolation)
        $prewarId = $this->insertNpc($db, 'Vault-Tec Rep 2077', '', [
            'base_origin_plugin' => 'Fallout4.esm',
            'baseid' => '000AA763',
        ], $pt);
        $prewarMap = NpcKnowledgeMap::build($prewarId, true, $db);
        $this->assertNotNull($prewarMap);
        $this->assertTrue($prewarMap['npc']['prewar']);
        $this->assertSame(['prewar'], $prewarMap['npc']['tags']);
        $prewarTopics = array_column($prewarMap['items'], 'topic');
        // Explicitly prewar-tagged articles (e.g. vault_111, sanctuary_hills, nuka_cola) are readable
        $this->assertContains('vault_111', $prewarTopics);
        $this->assertContains('nuka_cola', $prewarTopics);
        // Post-war common articles without explicit prewar tag (e.g. drumlin_diner, great_war) are denied
        $this->assertNotContains('drumlin_diner', $prewarTopics);
        $this->assertNotContains('great_war', $prewarTopics);
    }

    public function testHttpEndpointDispatcherRoutesAndValidation(): void
    {
        $db = $this->freshPgDb();
        $pt = 'pt_map_http_3';
        $this->seedPlaythrough($db, $pt, 190000000);
        $npcId = $this->insertNpc($db, 'Commonwealth Scout', 'commonwealth,minutemen', [
            'base_origin_plugin' => 'Fallout4.esm',
            'baseid' => '00099922',
        ], $pt);

        // Default GET
        $res = \synthDispatchNpcWorldKnowledgeMapApi('GET', "edit/npc/{$npcId}/worldknowledge-map", [], $db);
        $this->assertSame(200, $res['status']);
        $this->assertTrue($res['body']['ok']);
        $this->assertSame('full_catalog', $res['body']['scope']);
        $this->assertFalse($res['body']['with_common']);

        // ?common=1
        $resCommon = \synthDispatchNpcWorldKnowledgeMapApi('GET', "edit/npc/{$npcId}/worldknowledge-map", ['common' => '1'], $db);
        $this->assertSame(200, $resCommon['status']);
        $this->assertTrue($resCommon['body']['with_common']);
        $this->assertGreaterThan(count($res['body']['items']), count($resCommon['body']['items']));

        // ?topic=sanctuary_hills
        $resTopic = \synthDispatchNpcWorldKnowledgeMapApi('GET', "edit/npc/{$npcId}/worldknowledge-map", ['topic' => 'sanctuary_hills'], $db);
        $this->assertSame(200, $resTopic['status']);
        $this->assertSame('sanctuary_hills', $resTopic['body']['item']['topic']);
        $this->assertNotSame('', $resTopic['body']['item']['content']);

        // Validation & error codes
        $this->assertSame(405, \synthDispatchNpcWorldKnowledgeMapApi('POST', "edit/npc/{$npcId}/worldknowledge-map", [], $db)['status']);
        $this->assertSame(400, \synthDispatchNpcWorldKnowledgeMapApi('GET', "edit/npc/{$npcId}/worldknowledge-map", ['common' => '1', 'topic' => 'vault_111'], $db)['status']);
        $this->assertSame(400, \synthDispatchNpcWorldKnowledgeMapApi('GET', "edit/npc/{$npcId}/worldknowledge-map", ['unknown' => '1'], $db)['status']);
        $this->assertSame(404, \synthDispatchNpcWorldKnowledgeMapApi('GET', 'edit/npc/999999/worldknowledge-map', [], $db)['status']);
        $this->assertSame(404, \synthDispatchNpcWorldKnowledgeMapApi('GET', "edit/npc/{$npcId}/worldknowledge-map", ['topic' => 'nonexistent_topic_xyz'], $db)['status']);
    }

    public function testShadowIsolationDisabledRulesQuestGateDenialOwnTopicAndManualGain(): void
    {
        $db = $this->freshPgDb();
        $pt = 'pt_map_regressions_4';
        $nowGamets = 210000000;
        $this->seedPlaythrough($db, $pt, $nowGamets);
        $utcNow = new \DateTimeImmutable('2026-12-21T00:00:00Z');

        // Seed Cathy (subject-bound to Fallout4.esm 00002F06 -> topic 'cathy', diamond_city + minutemen)
        $npcId = $this->insertNpc($db, 'Cathy', 'diamond_city,minutemen', [
            'base_origin_plugin' => 'Fallout4.esm',
            'baseid' => '00002F06',
        ], $pt);

        // NB1: Own-article ?topic=cathy returns null (404 via HTTP) matching build() and runtime denial
        $this->assertNull(NpcKnowledgeMap::article($npcId, 'cathy', $db));
        $this->assertSame(404, \synthDispatchNpcWorldKnowledgeMapApi('GET', "edit/npc/{$npcId}/worldknowledge-map", ['topic' => 'cathy'], $db)['status']);

        // B1: Shadow gameplay knows & fact rows must NEVER leak into NpcKnowledgeMap::build() or article()
        WorldKnowledgeCustom::create([
            'topic' => 'shadow_locked_topic',
            'basic_text' => 'Institute secret facility log.',
            'basic_tags' => 'institute',
        ], $utcNow, null, $db);
        $db->execQuery(
            "INSERT INTO public.core_worldknowledge_update
                (playthrough_id, gamets, gametm, topic, basic_text, basic_tags, source, status, provenance, gameplay_kind, audience_tags)
             VALUES
                (" . $db->escapeLiteral($pt) . ", {$nowGamets}, 1700000000, 'shadow_locked_topic', NULL, 'diamond_city', 'gameplay', 'active', '{\"shadow\":true}'::jsonb, 'knows', NULL),
                (" . $db->escapeLiteral($pt) . ", {$nowGamets}, 1700000001, 'diamond_city', 'SHADOW_LEAK_CANARY_TEXT', NULL, 'gameplay', 'active', '{\"shadow\":true}'::jsonb, 'fact', 'diamond_city')"
        );

        $map = NpcKnowledgeMap::build($npcId, true, $db);
        $this->assertNotNull($map);
        $this->assertNotContains('shadow_locked_topic', array_column($map['items'], 'topic'));
        $this->assertNull(NpcKnowledgeMap::article($npcId, 'shadow_locked_topic', $db));
        $dcPreview = NpcKnowledgeMap::article($npcId, 'diamond_city', $db);
        $this->assertNotNull($dcPreview);
        $this->assertStringNotContainsString('SHADOW_LEAK_CANARY_TEXT', $dcPreview['content']);

        // B2: Reviewed quest-access topic must still enforce WorldKnowledgeRules::levelAllows() (!tag denials)
        WorldKnowledgeCustom::create([
            'topic' => 'quest_when_freedom_calls',
            'basic_text' => 'Minutemen siege in Concord.',
            'basic_tags' => '!diamond_city',
        ], $utcNow, null, $db);
        $this->assertNull(NpcKnowledgeMap::article($npcId, 'quest_when_freedom_calls', $db));
        $mapAfterQuest = NpcKnowledgeMap::build($npcId, true, $db);
        $this->assertNotNull($mapAfterQuest);
        $this->assertNotContains('quest_when_freedom_calls', array_column($mapAfterQuest['items'], 'topic'));

        // NB2: Active rule row whose rule_id is disabled in core_worldknowledge_update_rule must be excluded
        $db->execQuery(
            "INSERT INTO public.core_quest_milestone
                (playthrough_id, session_id, quest_plugin, quest_form_id, quest_name, kind, stage, failed, source, gamets)
             VALUES (" . $db->escapeLiteral($pt) . ", 'sess_nb2', 'Fallout4.esm', '0x0001CC2A', 'MQ102', 'stage', 50, false, 'event', {$nowGamets})"
        );
        $msId = (int) ($db->fetchOne('SELECT MAX(id) AS id FROM public.core_quest_milestone')['id'] ?? 0);
        $db->execQuery(
            "INSERT INTO public.core_worldknowledge_update_rule (rule_id, status, origin, rule)
             VALUES ('nb2.disabled-rule', 'disabled', 'manual', '{\"id\":\"nb2.disabled-rule\",\"trigger\":{\"kind\":\"quest_stage\",\"plugin\":\"Fallout4.esm\",\"form_id\":\"0001CC2A\",\"stage\":50},\"appends\":[{\"topic\":\"diamond_city\",\"basic_text\":\"DISABLED_RULE_CANARY\"}]}'::jsonb)"
        );
        $db->execQuery(
            "INSERT INTO public.core_worldknowledge_update
                (playthrough_id, milestone_id, gamets, gametm, topic, basic_text, source, rule_id, append_index, status)
             VALUES (" . $db->escapeLiteral($pt) . ", {$msId}, {$nowGamets}, 1700000002, 'diamond_city', 'DISABLED_RULE_CANARY', 'rule', 'nb2.disabled-rule', 0, 'active')"
        );
        $dcAfterDisabled = NpcKnowledgeMap::article($npcId, 'diamond_city', $db);
        $this->assertNotNull($dcAfterDisabled);
        $this->assertStringNotContainsString('DISABLED_RULE_CANARY', $dcAfterDisabled['content']);

        // NB3: Manual rumor (source='manual', gameplay_kind='fact') receives a play-gain marker
        $db->execQuery(
            "INSERT INTO public.core_worldknowledge_update
                (playthrough_id, gamets, gametm, topic, basic_text, source, status, provenance, gameplay_kind, audience_tags)
             VALUES (" . $db->escapeLiteral($pt) . ", {$nowGamets}, 1700000003, 'goodneighbor', 'Manual rumor: Bobbi No-Nose is hiring diggers.', 'manual', 'active', '{}'::jsonb, 'fact', 'diamond_city')"
        );
        $gnPreview = NpcKnowledgeMap::article($npcId, 'goodneighbor', $db);
        $this->assertNotNull($gnPreview);
        $this->assertIsArray($gnPreview['gain']);
        $this->assertSame('fact', $gnPreview['gain']['kind']);
        $this->assertTrue($gnPreview['gain']['recent']);
    }
}
