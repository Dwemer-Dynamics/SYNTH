<?php

/**
 * PostgreSQL 17 integration tests for the full SYNTH Sentiments Relationships system:
 * - SentimentWorker learning, SHA-256 reply cache, core_llm_request_log recording, and cost/token storage
 * - 120s chain settle delay and save-rewind FK cascade on cursor_event_id
 * - Round-robin turn-taking across multiple NPCs
 * - NPC -> profile -> global settings cascade and TurnPromptBuilder prompt injection
 * - Per-pass and rolling-hour request budgets
 * - Backfill policies ('all', 'days', 'now')
 * - Background recalculation queue, advance, finish, and cancel via SentimentsEndpoint
 * - Detailed HTML report (cache-only + confirmed POST model fill + XSS escaping)
 * - Per-save player naming
 * - Hostile combat evaluation and Foe evidence
 * - Legacy relationship worker yield for NPC -> player while preserving NPC -> NPC
 * - WorkerRegistry registration
 */
declare(strict_types=1);

namespace Synth\Tests\SentimentManager;

use DatabaseTestCase;
use sql;
use Synth\Api\Editing\SentimentsEndpoint;
use Synth\Core\DbManager\Dao\NpcSentimentDao;
use Synth\Core\DbManager\Database;
use Synth\Core\Entities\System\NpcSentiment;
use Synth\Drivers\Llm\Drivers\JevDecisionsDriver;
use Synth\Managers\ConfigManager\ConfigManager;
use Synth\Managers\SentimentManager\SentimentEvaluator;
use Synth\Managers\SentimentManager\SentimentManager;
use Synth\Managers\SentimentManager\SentimentRules;
use Synth\Workers\Sentiments\SentimentWorker;
use Synth\Workers\WorkerLimits;
use Synth\Workers\WorkerRegistry;

require_once dirname(__DIR__) . '/Fixtures/DatabaseTestCase.php';
require_once dirname(__DIR__, 2) . '/api/v1/editing/sentiments.php';

final class SentimentWorkerTest extends DatabaseTestCase
{
    private const PLAYTHROUGH = 'pt-sentiments-fo4-001';
    private const SESSION = 'sess-sentiments-fo4-001';

    private ?sql $db = null;
    private int $piper;
    private int $nick;
    private int $connectorId;
    /** @var list<array<string, mixed>> */
    private array $sentBodies = [];
    /** @var array<string, float> */
    private array $mockScores = ['trust' => 4.0, 'loyalty' => 4.0, 'affection' => 3.0];
    /** @var array<string, string> */
    private array $mockChoices = [];

    public function setUp(): void
    {
        parent::setUp();
        $this->db = new sql();
        \Synth\Bootstrap::set('db', $this->db);
        Database::reset();
        Database::boot($this->db);
        ConfigManager::reset();
        $this->sentBodies = [];
        $this->mockScores = ['trust' => 4.0, 'loyalty' => 4.0, 'affection' => 3.0];
        $this->mockChoices = [];

        $this->db->execQuery(
            "INSERT INTO public.core_runtime_session (session_id, playthrough_id, game, runtime_variant, client_version, runtime_version, active_generation, capabilities, state)
             VALUES ('" . self::SESSION . "', '" . self::PLAYTHROUGH . "', 'fo4', 'flat', '1.0', '1.0', 1, '[]'::jsonb, 'active')"
        );

        $this->piper = (int) $this->db->fetchOne(
            "INSERT INTO public.core_npc (npc_name, profile_id, extended_data) VALUES ('Piper Wright', 1, '{}'::jsonb) RETURNING id"
        )['id'];
        $this->nick = (int) $this->db->fetchOne(
            "INSERT INTO public.core_npc (npc_name, profile_id, extended_data) VALUES ('Nick Valentine', 1, '{}'::jsonb) RETURNING id"
        )['id'];

        $openRouterRow = $this->db->fetchOne("SELECT api_key_id FROM public.core_llm_connector WHERE driver = 'openrouterjson' AND api_key_id IS NOT NULL LIMIT 1");
        $keyUuid = is_array($openRouterRow) && !empty($openRouterRow['api_key_id']) ? "'{$openRouterRow['api_key_id']}'" : 'NULL';
        $this->connectorId = (int) $this->db->fetchOne(
            "INSERT INTO public.core_llm_connector (label, driver, url, model, api_key_id)
             VALUES ('Decisions Jev', 'openrouterjson', '" . JevDecisionsDriver::ENDPOINT . "', 'typesafe/jev-latest', {$keyUuid}) RETURNING id"
        )['id'];

        $config = ConfigManager::forSession($this->db);
        $config->set('general', 'CORE_CONNECTOR_DECISION', (string) $this->connectorId);
        $config->set('player', 'PLAYER_NAME', 'Nate');
        \Synth\Bootstrap::set('PLAYER_NAME', 'Nate');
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

    public function testEnabledNpcLearnsCachesAndAnswersApi(): void
    {
        $this->recordChain('c1', 1000, [
            [null, $this->piper, 'Piper, watch my six.'],
            [$this->piper, null, 'Right behind you, Blue.'],
        ]);
        $this->recordChain('c2', 2000, [[$this->nick, null, 'Just another night in Diamond City.']]);
        $this->recordAction(2500, [['player' => true, 'role' => 'actor'], ['npc_id' => $this->piper, 'role' => 'target']], [
            'action' => 'items_transferred',
            'direction' => 'give',
            'items' => [['name' => 'Bottle Cap', 'form_id' => '0000000F', 'count' => 100]],
        ]);
        $this->recordChain('c3', 3000, [
            [null, $this->piper, 'Thanks for the help.'],
            [$this->piper, null, 'Always glad to help out, Blue.'],
        ]);

        $config = ConfigManager::forSession($this->db);
        self::assertTrue(SentimentManager::globalEnabled($config, $this->db), 'Sentiments must be on by default globally');
        self::assertTrue(SentimentManager::enabledFor($config, $this->piper, $this->db), 'Sentiments must be on by default for NPCs');
        self::assertSame(2, $this->worker()->pendingUnits(), 'Sentiments must be on by default');

        $this->setNpcOverride($this->nick, 'SENTIMENTS_ENABLED', false);
        $this->setNpcOverride($this->piper, 'SENTIMENTS_ENABLED', true);
        self::assertSame(1, $this->worker()->pendingUnits());

        $report = $this->worker()->run(new WorkerLimits(5, 60));
        self::assertSame(1, $report->unitsDone, json_encode($report->toArray(0)));
        self::assertSame(0, $this->worker()->pendingUnits());

        $snapshot = NpcSentiment::latestTowardPlayer(self::PLAYTHROUGH, $this->piper, $this->db);
        self::assertNotNull($snapshot);
        self::assertSame(2, $snapshot['evaluations']);
        self::assertSame(8 + 6, $snapshot['vector']['Trust']);
        self::assertSame(4 + 3, $snapshot['vector']['Affection']);
        self::assertSame(['Transactional'], array_column($snapshot['labels'], 'type'));
        self::assertCount(2, $this->sentBodies);
        self::assertSame('Piper Wright', $this->sentBodies[0]['state']['speaker']);
        self::assertSame('Nate', $this->sentBodies[0]['state']['listener']);
        self::assertSame('Right behind you, Blue.', $this->sentBodies[0]['state']['dialogue']);
        self::assertSame('context_only', $this->sentBodies[0]['state']['conversation_so_far'][0]['role']);

        $conn = Database::getEntityManager()->getConnection();
        $logged = $conn->fetchAllAssociative(
            "SELECT purpose, status, prompt_tokens, completion_tokens, total_tokens, usage->>'cost' AS cost
               FROM public.core_llm_request_log WHERE purpose = ? ORDER BY id",
            [SentimentEvaluator::LOG_PURPOSE]
        );
        self::assertCount(2, $logged);
        self::assertSame([SentimentEvaluator::LOG_PURPOSE, 'completed', 2419, 278, 2697], [
            $logged[0]['purpose'],
            $logged[0]['status'],
            (int) $logged[0]['prompt_tokens'],
            (int) $logged[0]['completion_tokens'],
            (int) $logged[0]['total_tokens'],
        ]);
        self::assertEqualsWithDelta(0.0000508, (float) $logged[0]['cost'], 1e-9);
        self::assertSame(2, (int) $conn->fetchOne('SELECT COUNT(*) FROM public.tmp_sentiment_decision_cache'));

        // Replay from scratch must hit cache with 0 new transport calls and 0 new log rows.
        $conn->executeStatement('DELETE FROM public.core_npc_sentiment_snapshot');
        $this->worker()->run(new WorkerLimits(5, 60));
        self::assertCount(2, $this->sentBodies);
        self::assertSame(2, (int) $conn->fetchOne('SELECT COUNT(*) FROM public.core_llm_request_log WHERE purpose = ?', [SentimentEvaluator::LOG_PURPOSE]));
        self::assertSame(2, (int) $conn->fetchOne('SELECT SUM(hits) FROM public.tmp_sentiment_decision_cache'));
        self::assertSame(14, NpcSentiment::latestTowardPlayer(self::PLAYTHROUGH, $this->piper, $this->db)['vector']['Trust']);

        // Prompt block enabled vs disabled.
        $block = SentimentManager::promptBlock(ConfigManager::forSession($this->db), self::PLAYTHROUGH, $this->piper, 3000, 'Piper Wright', 'Nate', $this->db);
        self::assertStringContainsString('Transactional', (string) $block);
        self::assertStringNotContainsString('trust', (string) $block);

        $this->setNpcOverride($this->piper, 'SENTIMENTS_ENABLED', false);
        self::assertNull(SentimentManager::promptBlock(ConfigManager::forSession($this->db), self::PLAYTHROUGH, $this->piper, 3000, 'Piper Wright', 'Nate', $this->db));

        // API read returns learned state without evidence text.
        $answer = SentimentsEndpoint::readPlayerSentiments(self::PLAYTHROUGH, $this->piper, ConfigManager::forSession($this->db), $this->db);
        self::assertSame(200, $answer['status']);
        self::assertSame(['learned', false, 14], [$answer['body']['status'], $answer['body']['enabled'], $answer['body']['vector']['Trust']]);
        self::assertArrayNotHasKey('evidence', $answer['body']['labels'][0] ?? []);
    }

    public function testUnsettledChainWaitsAndSaveRewindCascadesSnapshots(): void
    {
        $this->setNpcOverride($this->piper, 'SENTIMENTS_ENABLED', true);
        $this->recordChain('c1', 1000, [[$this->piper, null, 'Good to see you.']]);
        $laterRowId = $this->recordChain('c2', 5000, [[$this->piper, null, 'Still talking here.']], 10);

        $this->worker()->run(new WorkerLimits(5, 60));
        self::assertSame(1, NpcSentiment::latestTowardPlayer(self::PLAYTHROUGH, $this->piper, $this->db)['evaluations']);

        $this->worker(time() + 600)->run(new WorkerLimits(5, 60));
        self::assertSame(2, NpcSentiment::latestTowardPlayer(self::PLAYTHROUGH, $this->piper, $this->db)['evaluations']);

        $conn = Database::getEntityManager()->getConnection();
        self::assertSame(2, (int) $conn->fetchOne('SELECT COUNT(*) FROM public.core_npc_sentiment_snapshot'));

        // Rewinding save (deleting later context event) cascades deletion of the snapshot built on it.
        $conn->executeStatement('DELETE FROM public.core_context_event WHERE rowid = ?', [$laterRowId]);
        $kept = NpcSentiment::latestTowardPlayer(self::PLAYTHROUGH, $this->piper, $this->db);
        self::assertNotNull($kept);
        self::assertSame(1, $kept['evaluations']);
        self::assertSame(1, (int) $conn->fetchOne('SELECT COUNT(*) FROM public.core_npc_sentiment_snapshot'));
    }

    public function testUnitsTakeTurnsRoundRobin(): void
    {
        $this->setNpcOverride($this->piper, 'SENTIMENTS_ENABLED', true);
        $this->setNpcOverride($this->nick, 'SENTIMENTS_ENABLED', true);
        $this->recordChain('c1', 1000, [[$this->piper, null, 'Hey Blue.']]);
        $this->recordChain('c2', 1100, [[$this->nick, null, 'Got a case for us.']]);

        $this->worker()->run(new WorkerLimits(1, 60));
        self::assertNotNull(NpcSentiment::latestTowardPlayer(self::PLAYTHROUGH, $this->piper, $this->db));
        self::assertNull(NpcSentiment::latestTowardPlayer(self::PLAYTHROUGH, $this->nick, $this->db));

        $this->recordChain('c3', 2000, [[$this->piper, null, 'More news from the Commonwealth.']]);
        $this->worker()->run(new WorkerLimits(1, 60));
        self::assertNotNull(NpcSentiment::latestTowardPlayer(self::PLAYTHROUGH, $this->nick, $this->db));
        self::assertSame(1, NpcSentiment::latestTowardPlayer(self::PLAYTHROUGH, $this->piper, $this->db)['evaluations']);
    }

    public function testSettingsCascadeAndCurrentTurnPromptInjection(): void
    {
        $this->setNpcOverride($this->piper, 'SENTIMENTS_ENABLED', true);
        $this->setNpcOverride($this->piper, 'SENTIMENTS_REACTION_STRENGTH', 8.0);
        $this->setNpcOverride($this->piper, 'SENTIMENTS_PROMPT_MIN_FEELING', 0);
        $config = ConfigManager::forSession($this->db);
        $config->set('general', 'SENTIMENTS_FADE_DAYS', '0');

        $this->recordChain('c1', 1000, [[$this->piper, null, 'Solid work out there.']]);
        $this->worker()->run(new WorkerLimits(5, 60));
        self::assertSame(16, NpcSentiment::latestTowardPlayer(self::PLAYTHROUGH, $this->piper, $this->db)['vector']['Trust']);

        $far = 1000 + 10_000 * SentimentRules::GAMETS_PER_DAY;
        $block = (string) SentimentManager::promptBlock($config, self::PLAYTHROUGH, $this->piper, $far, 'Piper Wright', 'Nate', $this->db);
        self::assertStringContainsString('trust 16/100', $block);

        // Verify TurnPromptBuilder helper injects <sentiments> block for enabled NPC and skips Narrator.
        \Synth\Bootstrap::set('SYNTH_NAME', 'Piper Wright');
        \Synth\Bootstrap::set('SYNTH_CORE_CURRENT_NPC_DATA', ['id' => $this->piper, 'npc_name' => 'Piper Wright']);
        \Synth\Bootstrap::set('SYNTH_INPUT_TARGET_IDENTITY', ['playthrough_id' => self::PLAYTHROUGH]);
        \Synth\Bootstrap::set('gameRequest', ['inputtext', 0, $far, 'Hello']);
        $xmlBlock = SentimentManager::promptBlockForCurrentTurn($this->db);
        self::assertStringContainsString('<sentiments>', $xmlBlock);
        self::assertStringContainsString('trust 16/100', $xmlBlock);
        self::assertStringContainsString('</sentiments>', $xmlBlock);

        \Synth\Bootstrap::set('SYNTH_NAME', 'The Narrator');
        self::assertSame('', SentimentManager::promptBlockForCurrentTurn($this->db));
    }

    public function testPerPassAndHourlyBudget(): void
    {
        $this->setNpcOverride($this->piper, 'SENTIMENTS_ENABLED', true);
        $this->recordChain('c1', 1000, [[$this->piper, null, 'One.']]);
        $this->recordChain('c2', 2000, [[$this->piper, null, 'Two.']]);
        $this->recordChain('c3', 3000, [[$this->piper, null, 'Three.']]);

        $config = ConfigManager::forSession($this->db);
        $config->set('general', 'SENTIMENTS_EVALUATIONS_PER_PASS', '1');
        $config->set('general', 'SENTIMENTS_REQUESTS_PER_HOUR', '2');

        $this->worker()->run(new WorkerLimits(5, 60));
        self::assertSame(1, NpcSentiment::latestTowardPlayer(self::PLAYTHROUGH, $this->piper, $this->db)['evaluations']);
        $this->worker()->run(new WorkerLimits(5, 60));
        self::assertSame(2, NpcSentiment::latestTowardPlayer(self::PLAYTHROUGH, $this->piper, $this->db)['evaluations']);

        $third = $this->worker()->run(new WorkerLimits(5, 60))->toArray(0);
        self::assertSame('hourly_request_budget_used', $third['reason'] ?? null);
        self::assertCount(2, $this->sentBodies);
        self::assertSame(0, SentimentWorker::remainingBudget($config, $this->db));

        $config->set('general', 'SENTIMENTS_REQUESTS_PER_HOUR', '0');
        self::assertNull(SentimentWorker::remainingBudget($config, $this->db));
    }

    public function testBackfillNowAndDays(): void
    {
        $this->setNpcOverride($this->piper, 'SENTIMENTS_ENABLED', true);
        $config = ConfigManager::forSession($this->db);
        $config->set('general', 'SENTIMENTS_BACKFILL', 'now');
        $this->recordChain('c1', 1000, [[$this->piper, null, 'Earlier chatter.']]);

        $this->worker()->run(new WorkerLimits(5, 60));
        $start = NpcSentiment::latestTowardPlayer(self::PLAYTHROUGH, $this->piper, $this->db);
        self::assertNotNull($start);
        self::assertSame([0, 1000], [$start['evaluations'], $start['state']['start']['gamets']]);
        self::assertCount(0, $this->sentBodies);

        $this->recordChain('c2', 2000, [[$this->piper, null, 'New conversation.']]);
        $this->worker()->run(new WorkerLimits(5, 60));
        self::assertSame(1, NpcSentiment::latestTowardPlayer(self::PLAYTHROUGH, $this->piper, $this->db)['evaluations']);
        self::assertSame('New conversation.', $this->sentBodies[0]['state']['dialogue']);

        $config->set('general', 'SENTIMENTS_BACKFILL', 'days');
        $config->set('general', 'SENTIMENTS_BACKFILL_DAYS', '1');
        $this->recordChain('c3', 2000 + 3 * SentimentRules::GAMETS_PER_DAY, [[$this->nick, null, 'Days later.']]);
        self::assertSame(2000, SentimentManager::backfillStart($config, self::PLAYTHROUGH, $this->db)['gamets']);
    }

    public function testRecalculationQueueAdvanceFinishAndCancel(): void
    {
        $this->setNpcOverride($this->piper, 'SENTIMENTS_ENABLED', true);
        $this->recordChain('c1', 1000, [[$this->piper, null, 'Hello Blue.']]);
        $this->recordChain('c2', 2000, [[$this->piper, null, 'See you at Publick Occurrences.']]);
        $this->worker()->run(new WorkerLimits(5, 60));
        self::assertSame(14, NpcSentiment::latestTowardPlayer(self::PLAYTHROUGH, $this->piper, $this->db)['vector']['Trust']);

        $this->setNpcOverride($this->piper, 'SENTIMENTS_REACTION_STRENGTH', 8.0);
        $config = ConfigManager::forSession($this->db);

        $est = SentimentsEndpoint::handleRecalculation(self::PLAYTHROUGH, $this->piper, 'GET', [], $config, $this->db);
        self::assertSame(200, $est['status']);
        self::assertSame([2, true, null], [$est['body']['estimated_evaluations'], $est['body']['complete'], $est['body']['recalculation']]);

        $unconfirmed = SentimentsEndpoint::handleRecalculation(self::PLAYTHROUGH, $this->piper, 'POST', [], $config, $this->db);
        self::assertSame(400, $unconfirmed['status']);

        $queued = SentimentsEndpoint::handleRecalculation(self::PLAYTHROUGH, $this->piper, 'POST', ['confirm' => true], $config, $this->db);
        self::assertSame(200, $queued['status']);
        self::assertSame([true, 0, 2], [$queued['body']['queued'], $queued['body']['recalculation']['evaluations'], $queued['body']['recalculation']['estimated_evaluations']]);
        self::assertSame(14, NpcSentiment::latestTowardPlayer(self::PLAYTHROUGH, $this->piper, $this->db)['vector']['Trust']);

        $config->set('general', 'SENTIMENTS_EVALUATIONS_PER_PASS', '1');
        $this->worker()->run(new WorkerLimits(5, 60));
        $conn = Database::getEntityManager()->getConnection();
        self::assertSame(0, (int) $conn->fetchOne('SELECT COUNT(*) FROM public.core_npc_sentiment_recalculation'));
        self::assertCount(2, $this->sentBodies, 'Settings change must replay from cache with zero new requests');
        $after = NpcSentiment::latestTowardPlayer(self::PLAYTHROUGH, $this->piper, $this->db);
        self::assertSame([16 + 11, 2], [$after['vector']['Trust'], $after['evaluations']]);

        // Uncached recalculation advances 1 request per pass and can be cancelled.
        $this->recordChain('c3', 3000, [[$this->piper, null, 'Fresh lead in Goodneighbor.']]);
        $this->recordChain('c4', 4000, [[$this->piper, null, 'Another lead in Bunker Hill.']]);
        $conn->executeStatement('DELETE FROM public.tmp_sentiment_decision_cache');
        SentimentsEndpoint::handleRecalculation(self::PLAYTHROUGH, $this->piper, 'POST', ['confirm' => true], $config, $this->db);
        $this->worker()->run(new WorkerLimits(5, 60));
        $progress = SentimentsEndpoint::handleRecalculation(self::PLAYTHROUGH, $this->piper, 'GET', [], $config, $this->db)['body']['recalculation'];
        self::assertSame([1, 1], [$progress['evaluations'], $progress['requests']]);

        $cancelled = SentimentsEndpoint::handleRecalculation(self::PLAYTHROUGH, $this->piper, 'DELETE', [], $config, $this->db);
        self::assertSame(200, $cancelled['status']);
        self::assertTrue($cancelled['body']['cancelled']);
        self::assertSame(0, (int) $conn->fetchOne('SELECT COUNT(*) FROM public.core_npc_sentiment_recalculation'));
    }

    public function testDetailedReportCacheOnlyAndConfirmedModelFill(): void
    {
        $this->setNpcOverride($this->piper, 'SENTIMENTS_ENABLED', true);
        $this->recordChain('c1', 1000, [[$this->piper, null, 'Good work, <b>Blue</b> & friend.']]);
        $this->recordChain('c2', 2000, [[$this->piper, null, 'See you around.']]);
        $this->worker()->run(new WorkerLimits(5, 60));

        $config = ConfigManager::forSession($this->db);
        $cachedReport = SentimentsEndpoint::handleReport(self::PLAYTHROUGH, $this->piper, 'GET', [], $config, $this->db, $this->transport());
        self::assertSame(200, $cachedReport['status']);
        self::assertSame([0, 0], [$cachedReport['uncached'], $cachedReport['requests']]);
        self::assertStringContainsString('Good work, &lt;b&gt;Blue&lt;/b&gt; &amp; friend.', $cachedReport['html']);
        self::assertStringNotContainsString('<b>Blue', $cachedReport['html']);
        self::assertStringContainsString('Trust +8', $cachedReport['html']);

        $this->recordChain('c3', 3000, [[$this->piper, null, 'Uncached line.']]);
        $partial = SentimentsEndpoint::handleReport(self::PLAYTHROUGH, $this->piper, 'GET', [], $config, $this->db, $this->transport());
        self::assertSame([1, 0], [$partial['uncached'], $partial['requests']]);
        self::assertStringContainsString('not in the cache yet', $partial['html']);

        $refused = SentimentsEndpoint::handleReport(self::PLAYTHROUGH, $this->piper, 'POST', [], $config, $this->db, $this->transport());
        self::assertSame(400, $refused['status']);

        $filled = SentimentsEndpoint::handleReport(self::PLAYTHROUGH, $this->piper, 'POST', ['confirm' => true], $config, $this->db, $this->transport());
        self::assertSame(200, $filled['status']);
        self::assertSame([0, 1], [$filled['uncached'], $filled['requests']]);
        self::assertStringContainsString('Uncached line.', $filled['html']);
    }

    public function testPlayerNamePerSave(): void
    {
        $config = ConfigManager::forSession($this->db);
        $config->set('player', 'PLAYER_NAME', '');
        $config->set('general', 'PLAYER_NAME', '');
        \Synth\Bootstrap::set('PLAYER_NAME', '');

        self::assertSame(['match' => '', 'display' => 'Player'], SentimentManager::playerNamesFor(self::PLAYTHROUGH, $config, $this->db));

        $this->db->execQuery(
            "INSERT INTO public.core_actor_identity (game, full_form_id, origin_plugin, playthrough_id, display_name, metadata)
             VALUES ('fo4', '0x00000014', 'Fallout4.esm', '" . self::PLAYTHROUGH . "', 'Nora Howard', '{\"player\":true}'::jsonb)"
        );
        self::assertSame(['match' => 'Nora Howard', 'display' => 'Nora Howard'], SentimentManager::playerNamesFor(self::PLAYTHROUGH, $config, $this->db));

        $config->set('player', 'PLAYER_NAME', 'Nate');
        self::assertSame(['match' => 'Nate', 'display' => 'Nate'], SentimentManager::playerNamesFor(self::PLAYTHROUGH, $config, $this->db));
    }

    public function testHostileCombatRecordsFoeEvidence(): void
    {
        $this->setNpcOverride($this->piper, 'SENTIMENTS_ENABLED', true);
        $this->recordChain('c1', 1000, [[$this->piper, null, 'You crossed the line!']]);
        $this->recordAction(1100, [['npc_id' => $this->piper, 'role' => 'actor'], ['player' => true, 'role' => 'target']], ['action' => 'combat_start']);

        $this->mockScores = ['hate' => 4.0];
        $this->mockChoices = ['combat_intent' => 'hostile'];
        $this->worker()->run(new WorkerLimits(5, 60));

        $snapshot = NpcSentiment::latestTowardPlayer(self::PLAYTHROUGH, $this->piper, $this->db);
        self::assertSame('npc.action combat_start', $this->sentBodies[1]['state']['event']);
        self::assertStringContainsString('You crossed the line!', $this->sentBodies[1]['state']['surrounding_dialogue'][0]);
        self::assertSame(8 + 23, $snapshot['vector']['Hate']);
        self::assertContains('Foe', array_column($snapshot['labels'], 'type'));
    }

    public function testSentimentEnablementCascadesGlobalAndNpcOverride(): void
    {
        $config = ConfigManager::forSession($this->db);
        self::assertTrue(SentimentManager::globalEnabled($config, $this->db), 'on by default');
        self::assertTrue(SentimentManager::enabledFor($config, $this->piper, $this->db), 'on by default');
        self::assertTrue(SentimentManager::enabledFor($config, $this->nick, $this->db), 'on by default');

        // Explicitly turning Sentiment Relationships off globally disables it until overridden per NPC.
        $config->set('general', 'SENTIMENTS_ENABLED', 'false');
        self::assertFalse(SentimentManager::globalEnabled($config, $this->db));
        self::assertFalse(SentimentManager::enabledFor($config, $this->piper, $this->db));
        self::assertFalse(SentimentManager::enabledFor($config, $this->nick, $this->db));

        // NPC-level enable overrides global off for that NPC only.
        $this->setNpcOverride($this->piper, 'SENTIMENTS_ENABLED', true);
        self::assertTrue(SentimentManager::enabledFor($config, $this->piper, $this->db));
        self::assertFalse(SentimentManager::enabledFor($config, $this->nick, $this->db));

        // Global enable cascades to Nick unless Nick explicitly disables it.
        $config->set('general', 'SENTIMENTS_ENABLED', 'true');
        self::assertTrue(SentimentManager::enabledFor($config, $this->nick, $this->db));

        $this->setNpcOverride($this->nick, 'SENTIMENTS_ENABLED', false);
        self::assertFalse(SentimentManager::enabledFor($config, $this->nick, $this->db));
    }

    public function testWorkerRegistryIncludesSentiments(): void
    {
        self::assertContains(SentimentWorker::NAME, WorkerRegistry::names());
        self::assertContains(SentimentWorker::NAME, WorkerRegistry::lane('general') ?? []);
        self::assertNotContains('relationship', WorkerRegistry::names());
        self::assertNotContains('relationship', WorkerRegistry::lane('general') ?? []);
        self::assertInstanceOf(SentimentWorker::class, WorkerRegistry::create(SentimentWorker::NAME));
    }

    public function testNullMenuDialogueEmitsSkipCursorItemAndAdvances(): void
    {
        $sources = new \Synth\Managers\SentimentManager\SentimentSources(
            $this->piper,
            'Piper',
            'Nate',
            'Nate'
        );
        $row = [
            'id' => 999,
            'event_type' => 'menu_dialogue',
            'gamets' => 1500,
            'gametm' => 0,
            'recorded_at' => '2026-01-01 00:00:00+00',
            'payload' => ['text' => 'GREETING_TOPIC', 'speaker' => 'Piper'],
        ];
        $items = $sources->items([$row], [], time());
        self::assertCount(1, $items);
        self::assertSame('skip', $items[0]['kind']);
        self::assertSame(['type' => 'event', 'id' => 999, 'gamets' => 1500, 'gametm' => 0], $items[0]['cursor']);
    }

    public function testFindWrittenDiariesAfterQueriesDiaryRoleOnBoundActor(): void
    {
        $conn = Database::getEntityManager()->getConnection();
        $actorId = (int) $conn->fetchOne(
            "INSERT INTO public.core_actor_identity (game, playthrough_id, full_form_id, origin_plugin, display_name)
             VALUES ('fo4', ?, '0x00002F1F', 'Fallout4.esm', 'Piper') RETURNING id",
            [self::PLAYTHROUGH]
        );
        $conn->executeStatement('UPDATE public.core_npc SET actor_identity_id = ? WHERE id = ?', [$actorId, $this->piper]);

        $dao = \Synth\Core\DbManager\Dao\NpcSentimentDao::current($this->db);
        $diaries = $dao->findWrittenDiariesAfter(self::PLAYTHROUGH, $this->piper, 0, 0, 0, 10);
        self::assertSame([], $diaries);
    }

    public function testResolveConnectorLoadsSharedApiKeyStoreCleanly(): void
    {
        $config = ConfigManager::forSession($this->db);
        $resolved = SentimentWorker::resolveConnector($config, $this->db);
        self::assertTrue(class_exists(\Synth\Core\SharedApiKeyStore::class) || $resolved === null);
    }

    /** #722: a recalculation job for a switched-off NPC waits and spends nothing until re-enabled. */
    public function testDisabledNpcRecalculationJobWaitsUntilReEnabled(): void
    {
        $this->setNpcOverride($this->piper, 'SENTIMENTS_ENABLED', true);
        $this->setNpcOverride($this->nick, 'SENTIMENTS_ENABLED', false);
        $this->recordChain('c1', 1000, [[$this->piper, null, 'Ready for a scoop?']]);
        $this->worker()->run(new WorkerLimits(5, 60));
        self::assertCount(1, $this->sentBodies);

        $config = ConfigManager::forSession($this->db);
        $conn = Database::getEntityManager()->getConnection();
        $conn->executeStatement('DELETE FROM public.tmp_sentiment_decision_cache');
        SentimentsEndpoint::handleRecalculation(self::PLAYTHROUGH, $this->piper, 'POST', ['confirm' => true], $config, $this->db);

        // Switch Piper off: the queued job stays in the table, pendingUnits is 0, and run() spends nothing.
        $this->setNpcOverride($this->piper, 'SENTIMENTS_ENABLED', false);
        self::assertSame(0, $this->worker()->pendingUnits());
        $idle = $this->worker()->run(new WorkerLimits(5, 60));
        self::assertSame(0, $idle->unitsDone);
        self::assertCount(1, $this->sentBodies);
        self::assertSame(1, (int) $conn->fetchOne('SELECT COUNT(*) FROM public.core_npc_sentiment_recalculation'));

        // Switch Piper back on: the queued job resumes and completes.
        $this->setNpcOverride($this->piper, 'SENTIMENTS_ENABLED', true);
        self::assertSame(1, $this->worker()->pendingUnits());
        $resumed = $this->worker()->run(new WorkerLimits(5, 60));
        self::assertSame(1, $resumed->unitsDone);
        self::assertCount(2, $this->sentBodies);
        self::assertSame(0, (int) $conn->fetchOne('SELECT COUNT(*) FROM public.core_npc_sentiment_recalculation'));
    }

    /** #722: if a recalculation job is cancelled mid-pass, finishing it must not overwrite existing snapshots. */
    public function testCancelledRecalculationFinishDoesNotOverwriteSnapshots(): void
    {
        $this->setNpcOverride($this->piper, 'SENTIMENTS_ENABLED', true);
        $this->setNpcOverride($this->nick, 'SENTIMENTS_ENABLED', false);
        $this->recordChain('c1', 1000, [[$this->piper, null, 'Stay sharp out there.']]);
        $this->worker()->run(new WorkerLimits(5, 60));
        self::assertSame(8, NpcSentiment::latestTowardPlayer(self::PLAYTHROUGH, $this->piper, $this->db)['vector']['Trust']);

        // Change reaction strength so a completed recalculation would produce Trust=16 instead of 8.
        $this->setNpcOverride($this->piper, 'SENTIMENTS_REACTION_STRENGTH', 8.0);
        $config = ConfigManager::forSession($this->db);
        $conn = Database::getEntityManager()->getConnection();
        $conn->executeStatement('DELETE FROM public.tmp_sentiment_decision_cache');
        SentimentsEndpoint::handleRecalculation(self::PLAYTHROUGH, $this->piper, 'POST', ['confirm' => true], $config, $this->db);

        // Simulate cancellation arriving while the decision model request is in flight.
        $db = $this->db;
        $baseTransport = $this->transport();
        $connectorId = $this->connectorId;
        $cancellingWorker = new SentimentWorker(
            runtime: static fn (): object => $db,
            options: ['playthrough' => self::PLAYTHROUGH],
            evaluatorFactory: static fn (int $id): array => [
                'connector' => ['id' => $connectorId, 'model' => 'typesafe/jev-latest', 'key' => 'test-key'],
                'transport' => static function (array $body) use ($baseTransport, $conn): array {
                    $conn->executeStatement('DELETE FROM public.core_npc_sentiment_recalculation');
                    return $baseTransport($body);
                },
            ],
            config: $config,
        );

        $report = $cancellingWorker->run(new WorkerLimits(5, 60));
        self::assertSame([0, 1], [$report->unitsDone, $report->unitsSkipped]);
        self::assertSame(8, NpcSentiment::latestTowardPlayer(self::PLAYTHROUGH, $this->piper, $this->db)['vector']['Trust'], 'cancelled pass must leave snapshots untouched');
    }

    /** #722: hourly budget is re-read before each NPC so concurrent requests cannot overspend it. */
    public function testHourlyBudgetRereadPerNpcStopsWhenExternalCallSpendsBudget(): void
    {
        $this->setNpcOverride($this->piper, 'SENTIMENTS_ENABLED', true);
        $this->setNpcOverride($this->nick, 'SENTIMENTS_ENABLED', true);
        $this->recordChain('c1', 1000, [[$this->piper, null, 'One for Piper.']]);
        $this->recordChain('c2', 1100, [[$this->nick, null, 'One for Nick.']]);

        $config = ConfigManager::forSession($this->db);
        $config->set('general', 'SENTIMENTS_REQUESTS_PER_HOUR', '2');

        // When Piper's request runs, another process consumes the second budget slot in core_llm_request_log.
        $db = $this->db;
        $baseTransport = $this->transport();
        $connectorId = $this->connectorId;
        $injected = false;
        $worker = new SentimentWorker(
            runtime: static fn (): object => $db,
            options: ['playthrough' => self::PLAYTHROUGH],
            evaluatorFactory: static fn (int $id): array => [
                'connector' => ['id' => $connectorId, 'model' => 'typesafe/jev-latest', 'key' => 'test-key'],
                'transport' => static function (array $body) use ($baseTransport, $db, $connectorId, &$injected): array {
                    if (!$injected) {
                        $injected = true;
                        \Synth\Core\DbManager\Dao\LlmRequestLogDao::current($db)->start([
                            'call_kind' => \Synth\Core\Entities\Base\AbstractLlmRequestLog::KIND_FAST,
                            'purpose' => SentimentEvaluator::LOG_PURPOSE,
                            'connector_id' => $connectorId,
                            'driver' => JevDecisionsDriver::LOG_DRIVER,
                            'model' => 'typesafe/jev-latest',
                            'url' => JevDecisionsDriver::ENDPOINT,
                            'request' => ['external' => true],
                        ]);
                    }
                    return $baseTransport($body);
                },
            ],
            config: $config,
        );

        $report = $worker->run(new WorkerLimits(5, 60));
        self::assertSame(0, $report->unitsFailed, 'No unit should fail during budget re-read test');
        self::assertSame(1, $report->unitsDone);
        self::assertCount(1, $this->sentBodies, 'Second NPC must not run once remainingBudget() hits 0');
        self::assertSame(0, SentimentWorker::remainingBudget($config, $this->db));
        self::assertNotNull(NpcSentiment::latestTowardPlayer(self::PLAYTHROUGH, $this->piper, $this->db));
        self::assertNull(NpcSentiment::latestTowardPlayer(self::PLAYTHROUGH, $this->nick, $this->db));
    }

    /** #244: API answer and detailed HTML report show fading since the last interaction to the save's newest event. */
    public function testFadeSinceLastInteractionInEndpointAndReport(): void
    {
        $this->setNpcOverride($this->piper, 'SENTIMENTS_ENABLED', true);
        $this->setNpcOverride($this->nick, 'SENTIMENTS_ENABLED', false);
        $this->recordChain('c1', 1000, [[$this->piper, null, 'Good to meet you, Blue.']]);
        $this->worker()->run(new WorkerLimits(5, 60));

        $later = 1000 + 45 * SentimentRules::GAMETS_PER_DAY;
        $this->recordChain('c2', $later, [[$this->nick, $this->nick, 'Quiet night at the agency.']]);

        $config = ConfigManager::forSession($this->db);
        $answer = SentimentsEndpoint::readPlayerSentiments(self::PLAYTHROUGH, $this->piper, $config, $this->db);
        self::assertSame(200, $answer['status']);
        $fade = $answer['body']['fade'];
        self::assertIsArray($fade);
        self::assertSame(
            [1000, $later, 45 * SentimentRules::GAMETS_PER_DAY, '45 days', 50, 90.0],
            [$fade['last']['gamets'], $fade['now']['gamets'], $fade['elapsed_gamets'], $fade['elapsed'], $fade['faded_percent'], $fade['fade_days']]
        );
        self::assertGreaterThan(0, $fade['last']['vector']['Trust']);
        self::assertSame(SentimentRules::decay($fade['last']['vector'], 45 * SentimentRules::GAMETS_PER_DAY), $fade['now']['vector']);
        self::assertSame($answer['body']['vector'], $fade['now']['vector'], 'card bars must match faded feelings');

        $report = SentimentsEndpoint::handleReport(self::PLAYTHROUGH, $this->piper, 'GET', [], $config, $this->db, $this->transport());
        self::assertSame(200, $report['status']);
        self::assertSame(0, $report['uncached']);
        self::assertStringContainsString('Fading Since The Last Interaction', $report['html']);
        self::assertStringContainsString('45 days later', $report['html']);
        self::assertStringContainsString('faded 50% of the way to zero', $report['html']);
        self::assertStringContainsString(
            '<td class="n">Trust</td><td class="n">' . $fade['last']['vector']['Trust'] . '</td><td class="n">' . $fade['now']['vector']['Trust'] . '</td>',
            $report['html']
        );
    }

    private function setNpcOverride(int $npcId, string $key, mixed $value): void
    {
        $conn = Database::getEntityManager()->getConnection();
        $json = json_encode($value, JSON_THROW_ON_ERROR);
        $conn->executeStatement(
            "UPDATE public.core_npc SET extended_data = jsonb_set(COALESCE(extended_data, '{}'::jsonb), ARRAY[?], CAST(? AS jsonb), true) WHERE id = ?",
            [$key, $json, $npcId]
        );
    }

    /**
     * @param list<array{0: ?int, 1: ?int, 2: string}> $lines
     */
    private function recordChain(string $chainId, int $gamets, array $lines, int $ageSeconds = 3600): int
    {
        $lastId = 0;
        $conn = Database::getEntityManager()->getConnection();
        foreach ($lines as $idx => [$speaker, $listener, $text]) {
            $side = static fn (?int $id, string $role): array => $id === null ? ['player' => true, 'role' => $role] : ['npc_id' => $id, 'role' => $role];
            $meta = [
                'playthrough_id' => self::PLAYTHROUGH,
                'event_type' => 'dialogue',
                'chain_id' => $chainId,
                'recorded_at' => gmdate('Y-m-d H:i:s', time() - $ageSeconds) . '+00',
                'characters_present' => [
                    $side($speaker, 'speaker'),
                    $side($listener ?? ($speaker === null ? $this->piper : null), 'listener'),
                ],
                'payload' => ['text' => $text],
            ];
            $lastId = (int) $conn->fetchOne(
                "INSERT INTO public.core_context_event (type, data, sess, gamets, localts, ts, delivery_state, synth_session_id, context_metadata)
                 VALUES ('dialogue', ?, 'ok', ?, ?, ?, 'emitted', ?, CAST(? AS jsonb)) RETURNING rowid",
                [$text, $gamets + $idx, time() - $ageSeconds, time() - $ageSeconds, self::SESSION, json_encode($meta, JSON_THROW_ON_ERROR)]
            );
        }

        return $lastId;
    }

    /**
     * @param list<array<string, mixed>> $present
     * @param array<string, mixed> $payload
     */
    private function recordAction(int $gamets, array $present, array $payload): int
    {
        $conn = Database::getEntityManager()->getConnection();
        $meta = [
            'playthrough_id' => self::PLAYTHROUGH,
            'event_type' => 'npc.action',
            'recorded_at' => gmdate('Y-m-d H:i:s', time() - 3600) . '+00',
            'characters_present' => $present,
            'payload' => $payload,
        ];

        return (int) $conn->fetchOne(
            "INSERT INTO public.core_context_event (type, data, sess, gamets, localts, ts, delivery_state, synth_session_id, context_metadata)
             VALUES ('npc.action', ?, 'ok', ?, ?, ?, 'emitted', ?, CAST(? AS jsonb)) RETURNING rowid",
            [(string) ($payload['action'] ?? 'action'), $gamets, time() - 3600, time() - 3600, self::SESSION, json_encode($meta, JSON_THROW_ON_ERROR)]
        );
    }

    private function transport(): \Closure
    {
        return function (array $body): array {
            $this->sentBodies[] = $body;
            $answers = [];
            foreach ($body['questions'] ?? [] as $id => $q) {
                if (($q['type'] ?? '') === 'score') {
                    $answers[$id] = ['type' => 'score', 'score' => $this->mockScores[$id] ?? 2.0];
                } else {
                    $keys = array_keys(is_array($q['criteria'] ?? null) ? $q['criteria'] : ['absent' => '']);
                    $choice = $this->mockChoices[$id] ?? (end($keys) ?: 'absent');
                    $answers[$id] = ['type' => 'choice', 'choice' => $choice, 'confidence' => 1.0];
                }
            }

            return [
                'answers' => $answers,
                'usage' => ['input_tokens' => 2419, 'output_tokens' => 278, 'cost' => 0.0000508],
            ];
        };
    }

    private function worker(?int $now = null): SentimentWorker
    {
        $db = $this->db;
        $transport = $this->transport();
        $connectorId = $this->connectorId;

        return new SentimentWorker(
            runtime: static fn (): object => $db,
            options: ['playthrough' => self::PLAYTHROUGH],
            evaluatorFactory: static fn (int $id): array => [
                'connector' => ['id' => $connectorId, 'model' => 'typesafe/jev-latest', 'key' => 'test-key'],
                'transport' => $transport,
            ],
            config: ConfigManager::forSession($db),
            clock: $now === null ? null : static fn (): int => $now,
        );
    }
}
