<?php

/**
 * Tests World Knowledge lightweight retrieval, WorldKnowledgeTopicRouter, WorldKnowledgeNarrator,
 * native /talk WorldKnowledgeManager and legacy TurnWorldKnowledge both offline and against an
 * isolated PostgreSQL 17 database loaded with the full 1,014-row Fallout 4 catalog.
 */
declare(strict_types=1);

namespace Synth\Tests\WorldKnowledge;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Synth\Core\DbManager\Dao\GeneralSettingsDao;
use Synth\Core\PlacedCharacter;
use Synth\Core\TurnRequest;
use Synth\Managers\ConfigManager\RuntimeConfig;
use Synth\Managers\DecisionManager\ChoiceQuestion;
use Synth\Managers\DecisionManager\ChoiceResult;
use Synth\Managers\DialogueManager\TurnContext;
use Synth\Managers\WorldKnowledgeManager\GameplayKnowledge;
use Synth\Managers\WorldKnowledgeManager\QuestStageUpdates;
use Synth\Managers\WorldKnowledgeManager\TurnWorldKnowledge;
use Synth\Managers\WorldKnowledgeManager\WorldKnowledgeManager;
use Synth\Managers\WorldKnowledgeManager\WorldKnowledgeNarrator;
use Synth\Managers\WorldKnowledgeManager\WorldKnowledgeRules;
use Synth\Managers\WorldKnowledgeManager\WorldKnowledgeTopicRouter;

require_once dirname(__DIR__, 2) . '/managers/WorldKnowledgeManager/Native/worldknowledge_retrieval.php';
require_once dirname(__DIR__, 2) . '/managers/WorldKnowledgeManager/Native/worldknowledge_runtime.php';
require_once dirname(__DIR__, 2) . '/managers/WorldKnowledgeManager/Native/worldknowledge_forced_context.php';
require_once dirname(__DIR__) . '/Fixtures/DatabaseTestCase.php';

final class WorldKnowledgeRouterNarratorTest extends TestCase
{
    private const SAMPLE_INDEX = [
        ['topic' => 'diamond_city', 'aliases' => '', 'retrieval_phrases' => ''],
        ['topic' => 'the_institute', 'aliases' => 'Institute, subterranean scientists', 'retrieval_phrases' => ''],
        ['topic' => 'the_railroad', 'aliases' => 'Railroad, covert synth network', 'retrieval_phrases' => ''],
        ['topic' => 'the_minutemen', 'aliases' => 'Minutemen', 'retrieval_phrases' => ''],
        ['topic' => 'brotherhood_of_steel', 'aliases' => 'Brotherhood', 'retrieval_phrases' => ''],
        ['topic' => 'synths', 'aliases' => 'synth', 'retrieval_phrases' => ''],
        ['topic' => 'vault', 'aliases' => 'Vault-Tec Vaults', 'retrieval_phrases' => ''],
        ['topic' => 'commonwealth', 'aliases' => 'post-nuclear commonwealth', 'retrieval_phrases' => ''],
        ['topic' => 'commonwealth_doctors', 'aliases' => 'wasteland doctor, doctor', 'retrieval_phrases' => ''],
        ['topic' => 'beacon_rumor', 'aliases' => 'signal_conflict', 'retrieval_phrases' => ''],
        ['topic' => 'beacon_truth', 'aliases' => 'signal_conflict', 'retrieval_phrases' => ''],
    ];

    private const SECRET = 'Provider secret 7f3a';
    private const UNMATCHED_LORE = 'Tell me about the scientists beneath Boston.';

    private static bool $pgReady = false;
    private static string $testDbName = '';
    private static string $testDbBkpName = '';
    private static string $pgHost = 'localhost';
    private static string $pgPort = '5433';

    /** @var list<ChoiceQuestion> */
    private array $sent = [];
    private string $logFile = '';
    private ?\sql $db = null;

    public static function setUpBeforeClass(): void
    {
        if (!function_exists('pg_connect')) {
            self::$pgReady = false;

            return;
        }
        $settings = \synthTestDatabaseSettings();
        self::$pgHost = $settings['host'];
        self::$pgPort = $settings['port'];
        self::$testDbName = \synthTestDatabaseName('testdb_wk_router');
        self::$testDbBkpName = \synthTestDatabaseName('testdb_wk_router_bkp');

        $admin = @pg_connect(
            sprintf(
                'host=%s port=%s dbname=postgres user=%s password=%s connect_timeout=3',
                self::$pgHost,
                self::$pgPort,
                $settings['user'],
                $settings['password']
            ),
            PGSQL_CONNECT_FORCE_NEW
        );
        if (!$admin) {
            self::$pgReady = false;

            return;
        }

        try {
            pg_query($admin, 'DROP DATABASE IF EXISTS ' . self::$testDbName . ' WITH (FORCE)');
            pg_query($admin, 'DROP DATABASE IF EXISTS ' . self::$testDbBkpName . ' WITH (FORCE)');
            $created = pg_query(
                $admin,
                'CREATE DATABASE ' . self::$testDbName . " WITH TEMPLATE template0 ENCODING 'UTF8' LC_COLLATE 'C' LC_CTYPE 'C'"
            );
            if (!$created) {
                self::fail('Failed to create disposable test database: ' . pg_last_error($admin));
            }
            pg_query($admin, 'ALTER DATABASE ' . self::$testDbName . ' SET search_path TO synth, synth_meta, public');
            pg_close($admin);

            $env = \synthTestDatabaseEnvironment(['SYNTH_DB_NAME' => self::$testDbName]);
            $process = proc_open(
                [PHP_BINARY, dirname(__DIR__, 2) . '/tools/bootstrap-database.php'],
                [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]],
                $pipes,
                null,
                $env
            );
            if (!is_resource($process)) {
                self::fail('Failed to launch tools/bootstrap-database.php');
            }
            $output = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            $exit = proc_close($process);
            if ($exit !== 0) {
                self::fail("tools/bootstrap-database.php failed (exit {$exit}): {$output}");
            }

            $admin = pg_connect(
                sprintf(
                    'host=%s port=%s dbname=postgres user=%s password=%s',
                    self::$pgHost,
                    self::$pgPort,
                    $settings['user'],
                    $settings['password']
                ),
                PGSQL_CONNECT_FORCE_NEW
            );
            pg_query($admin, 'CREATE DATABASE ' . self::$testDbBkpName . ' WITH TEMPLATE ' . self::$testDbName);
            pg_query($admin, 'ALTER DATABASE ' . self::$testDbBkpName . ' SET search_path TO synth, synth_meta, public');
            pg_close($admin);

            putenv('SYNTH_DB_NAME=' . self::$testDbName);
            $_ENV['SYNTH_DB_NAME'] = self::$testDbName;
            self::$pgReady = true;
        } catch (\Throwable $error) {
            self::$pgReady = false;
            throw $error;
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (!self::$pgReady) {
            return;
        }
        if (class_exists('sql', false) && method_exists('sql', 'resetConnection')) {
            \sql::resetConnection();
        }
        $settings = \synthTestDatabaseSettings();
        $admin = @pg_connect(
            sprintf(
                'host=%s port=%s dbname=postgres user=%s password=%s',
                self::$pgHost,
                self::$pgPort,
                $settings['user'],
                $settings['password']
            ),
            PGSQL_CONNECT_FORCE_NEW
        );
        if ($admin) {
            pg_query($admin, 'DROP DATABASE IF EXISTS ' . self::$testDbName . ' WITH (FORCE)');
            pg_query($admin, 'DROP DATABASE IF EXISTS ' . self::$testDbBkpName . ' WITH (FORCE)');
            pg_close($admin);
        }
    }

    protected function setUp(): void
    {
        $this->sent = [];
        $this->logFile = (string) tempnam(sys_get_temp_dir(), 'wk-router-test');
        ini_set('error_log', $this->logFile);
        TurnWorldKnowledge::setRouterFactory(null);
        GameplayKnowledge::bind(null, '', 0);
        QuestStageUpdates::bind(null, '', 0, '');
    }

    protected function tearDown(): void
    {
        TurnWorldKnowledge::setRouterFactory(null);
        GameplayKnowledge::bind(null, '', 0);
        QuestStageUpdates::bind(null, '', 0, '');
        if ($this->db instanceof \sql) {
            $this->db->close();
            $this->db = null;
        }
        \Synth\Bootstrap::forget('db');
        RuntimeConfig::reset();
        \Synth\Managers\ConfigManager\ConfigManager::reset();
        ini_restore('error_log');
        if ($this->logFile !== '') {
            @unlink($this->logFile);
        }
    }

    // -------------------------------------------------------------------------
    // Offline unit tests (no DB required)
    // -------------------------------------------------------------------------

    /**
     * Multi-topic lines return every named topic (no WORLDKNOWLEDGE_AMOUNT=1 drop), and core
     * single-word Fallout 4 topics match cleanly (no isRiskySingleWord suppression).
     */
    public function testOfflineMultiTopicAndSingleWordFalloutMatches(): void
    {
        $retriever = new \SynthWorldKnowledgeRetriever(self::SAMPLE_INDEX);

        $multi = $retriever->extract('Tell me about the Railroad, the Institute, and the Minutemen.');
        self::assertSame(['the_institute', 'the_minutemen', 'the_railroad'], $multi['topics']);

        $singleWords = [
            'Have you seen the Railroad?' => 'the_railroad',
            'I fear the Institute.' => 'the_institute',
            'Call the Minutemen!' => 'the_minutemen',
            'Watch out for the Brotherhood.' => 'brotherhood_of_steel',
            'That traveler might be a synth.' => 'synths',
            'We found a vault nearby.' => 'vault',
            'News across the Commonwealth.' => 'commonwealth',
            'I need a doctor right now.' => 'commonwealth_doctors',
        ];
        foreach ($singleWords as $line => $expectedTopic) {
            $result = $retriever->extract($line);
            self::assertContains($expectedTopic, $result['topics'], "Single-word line failed: {$line}");
        }

        // Speaker labels are stripped so the speaker's name is not mistaken for a lore mention.
        $labeled = $retriever->extract('Diamond City: Have you heard of the Railroad?');
        self::assertSame(['the_railroad'], $labeled['topics']);
    }

    /**
     * Forced context uses exact catalog matching only: no generic 25-suffix stripping and no faction forcing.
     */
    public function testOfflineForcedContextExactCatalogMatchOnly(): void
    {
        // Generic suffix stripping is removed: "Diamond City General Store" does NOT collapse to "diamond_city".
        self::assertSame(['diamond city general store'], \synthWorldKnowledgeLocationNameSignals('Diamond City General Store'));

        $forcedNoMatch = \synthWorldKnowledgeForcedTopics(self::SAMPLE_INDEX, [
            'force_location' => true,
            'force_race' => true,
            'location_name' => 'Diamond City General Store',
            'worldspace_name' => 'Uncharted Worldspace',
            'npc_race' => 'UnknownCustomRace',
        ]);
        self::assertSame([], $forcedNoMatch);

        $forcedMatch = \synthWorldKnowledgeForcedTopics(self::SAMPLE_INDEX, [
            'force_location' => true,
            'force_race' => true,
            'location_name' => 'Diamond City',
            'worldspace_name' => 'The Commonwealth',
            'npc_race' => 'SynthGen2Race',
        ]);
        self::assertSame([
            ['topic' => 'diamond_city', 'source' => 'location'],
            ['topic' => 'commonwealth', 'source' => 'worldspace'],
            ['topic' => 'synths', 'source' => 'race'],
        ], $forcedMatch);
    }

    /**
     * WorldKnowledgeTopicRouter routes an eligible unmatched lore question within the 12-item
     * shortlist using ChoiceQuestion(purpose: 'worldknowledge.topic', allowNone: true, timeoutMs: 2500, omit_payload_logs: true).
     */
    public function testRouterRoutesEligibleLoreQuestionWithinShortlist(): void
    {
        $router = $this->fakeRouter('the_institute');
        $ranked = $router->rankTopics(self::SAMPLE_INDEX, 'Diamond City', self::UNMATCHED_LORE, ['the_railroad']);

        self::assertSame(['the_institute', 'the_railroad', 'diamond_city'], $ranked);
        self::assertCount(1, $this->sent);

        $question = $this->sent[0];
        self::assertSame('worldknowledge.topic', $question->purpose);
        self::assertSame(['line' => self::UNMATCHED_LORE], $question->context);
        self::assertSame(ChoiceQuestion::NONE, $question->fallback);
        self::assertTrue($question->allowNone);
        self::assertSame(2500, $question->timeoutMs);
        self::assertSame(['purpose' => 'worldknowledge_topic_route', 'omit_payload_logs' => true], $question->meta);
        self::assertLessThanOrEqual(WorldKnowledgeRules::SHORTLIST_LIMIT, count($question->options));
        self::assertSame(['the_institute'], array_column($question->options, 'id'));
        self::assertStringNotContainsString('diamond_city', strtolower($question->contextJson));
    }

    /**
     * Non-lore lines, private readings, companion orders, sales, books, Rechat, NPC speakers,
     * unresolved listeners, named-topic lines, >1024B lines, and empty shortlists fail closed with 0 calls.
     */
    public function testRouterFailsClosedOnIneligibleOrInvalidInputsWithZeroCalls(): void
    {
        $router = $this->fakeRouter('the_institute');

        // Named topic line skips routing.
        $named = $router->routeWithOutcome(self::SAMPLE_INDEX, 'Tell me about the Railroad.', []);
        self::assertSame(WorldKnowledgeTopicRouter::OUTCOME_SKIPPED, $named['outcome']);
        self::assertNull($named['topic']);

        // Pre-supplied lineTopics skips routing.
        $withTopics = $router->routeWithOutcome(self::SAMPLE_INDEX, self::UNMATCHED_LORE, ['the_railroad']);
        self::assertSame(WorldKnowledgeTopicRouter::OUTCOME_SKIPPED, $withTopics['outcome']);

        // Non-lore question skips routing.
        foreach (['Good afternoon, friend.', "Don't tell me about subterranean scientists.", 'Watch the perimeter.'] as $nonLore) {
            $res = $router->routeWithOutcome(self::SAMPLE_INDEX, $nonLore);
            self::assertSame(WorldKnowledgeTopicRouter::OUTCOME_SKIPPED, $res['outcome'], $nonLore);
        }

        // Ineligible turn contexts fail closed.
        $ineligibleContexts = [
            'private_reading' => ['is_private_reading' => true],
            'companion_order' => ['is_companion_order' => true],
            'sale' => ['is_sale' => true],
            'barter' => ['barter' => true],
            'book' => ['is_book' => true],
            'rechat' => ['request_type' => 'rechat'],
            'rechat_flag' => ['is_rechat' => true],
            'npc_speaker' => ['speaker_is_npc' => true],
            'speaker_type_npc' => ['speaker_type' => 'npc'],
            'unresolved_listener' => ['listener_resolved' => false],
            'explicit_false' => ['eligible' => false],
        ];
        foreach ($ineligibleContexts as $label => $ctx) {
            $res = $router->routeWithOutcome(self::SAMPLE_INDEX, self::UNMATCHED_LORE, [], true, $ctx);
            self::assertSame(WorldKnowledgeTopicRouter::OUTCOME_SKIPPED, $res['outcome'], $label);
            self::assertSame('ineligible', $res['reason'], $label);
        }

        // Over-1024B UTF-8, blank, invalid UTF-8, and symbol-only lines skip routing.
        foreach ([
            str_repeat('a', 1025),
            'Tell me about ' . str_repeat('ä', 513),
            '   ',
            "\xC3\x28",
            '?!...',
        ] as $unsendable) {
            $res = $router->routeWithOutcome(self::SAMPLE_INDEX, $unsendable);
            self::assertSame(WorldKnowledgeTopicRouter::OUTCOME_SKIPPED, $res['outcome']);
        }

        // Empty shortlist (no content word shared with any catalog entry) returns shortlist_empty.
        $emptyShortlist = $router->routeWithOutcome(self::SAMPLE_INDEX, 'Tell me about quantum zeppelins.');
        self::assertSame(WorldKnowledgeTopicRouter::OUTCOME_SHORTLIST_EMPTY, $emptyShortlist['outcome']);
        self::assertNull($emptyShortlist['topic']);

        self::assertSame([], $this->sent, 'All fail-closed checks must make 0 provider calls.');
    }

    /**
     * Shortlist is bounded to 12 options, timeout clamps to 250..3000 ms, resolve() enforces exact unique
     * names, and failures/none/unoffered IDs keep native order without logging raw payloads or secrets.
     */
    public function testRouterShortlistLimitTimeoutClampingResolveAndSafeFailureLogging(): void
    {
        $wideIndex = self::SAMPLE_INDEX;
        for ($i = 0; $i < 15; $i++) {
            $wideIndex[] = ['topic' => sprintf('scientist_%02d', $i), 'aliases' => 'scientists', 'retrieval_phrases' => ''];
        }
        $shortlist = WorldKnowledgeRules::decisionShortlist($wideIndex, self::UNMATCHED_LORE);
        self::assertCount(WorldKnowledgeRules::SHORTLIST_LIMIT, $shortlist);

        foreach ([100 => 250, 250 => 250, 1500 => 1500, 3000 => 3000, 9000 => 3000] as $requested => $expected) {
            $router = new WorldKnowledgeTopicRouter(function (ChoiceQuestion $q) use ($expected): ChoiceResult {
                self::assertSame($expected, $q->timeoutMs);

                return $this->modelResult('the_institute');
            }, $requested);
            self::assertSame('the_institute', $router->route(self::SAMPLE_INDEX, self::UNMATCHED_LORE));
        }

        // Exact unique resolution only.
        self::assertSame('the_railroad', WorldKnowledgeTopicRouter::resolve(self::SAMPLE_INDEX, 'the_railroad'));
        self::assertSame('the_railroad', WorldKnowledgeTopicRouter::resolve(self::SAMPLE_INDEX, 'Railroad'));
        self::assertNull(WorldKnowledgeTopicRouter::resolve(self::SAMPLE_INDEX, 'signal_conflict'));
        self::assertNull(WorldKnowledgeTopicRouter::resolve(self::SAMPLE_INDEX, 'rail'));
        self::assertNull(WorldKnowledgeTopicRouter::resolve(self::SAMPLE_INDEX, "the_railroad\n"));
        self::assertNull(WorldKnowledgeTopicRouter::resolve(self::SAMPLE_INDEX, str_repeat('a', 257)));

        // Choice NONE -> OUTCOME_NONE.
        $noneRouter = new WorldKnowledgeTopicRouter(fn (): ChoiceResult => $this->modelResult(ChoiceQuestion::NONE));
        self::assertSame(
            WorldKnowledgeTopicRouter::OUTCOME_NONE,
            $noneRouter->routeWithOutcome(self::SAMPLE_INDEX, self::UNMATCHED_LORE)['outcome']
        );

        // Unoffered ID -> OUTCOME_FAILED.
        self::assertSame(
            WorldKnowledgeTopicRouter::OUTCOME_FAILED,
            $this->fakeRouter('the_railroad')->routeWithOutcome(self::SAMPLE_INDEX, self::UNMATCHED_LORE)['outcome']
        );

        // Provider exception -> OUTCOME_FAILED, fixed log message, zero secret/payload leakage.
        $failing = new WorldKnowledgeTopicRouter(static fn (): ChoiceResult => throw new RuntimeException(self::SECRET));
        $failed = $failing->routeWithOutcome(self::SAMPLE_INDEX, self::UNMATCHED_LORE);
        self::assertSame(WorldKnowledgeTopicRouter::OUTCOME_FAILED, $failed['outcome']);
        self::assertNull($failed['topic']);

        $log = (string) file_get_contents($this->logFile);
        self::assertStringContainsString('Using the native topics.', $log);
        self::assertStringNotContainsString(self::SECRET, $log);
        self::assertStringNotContainsString('subterranean', $log);

        // Chat connector row is refused; decision connector row is accepted.
        self::assertFalse(WorldKnowledgeTopicRouter::isDecisionConnectorRow([
            'id' => 10,
            'driver' => 'openrouterjson',
            'url' => 'https://openrouter.ai/api/v1/chat/completions',
            'model' => 'google/gemma-4-26b-a4b-it',
        ]));
        self::assertTrue(WorldKnowledgeTopicRouter::isDecisionConnectorRow([
            'id' => 11,
            'driver' => 'openrouterjson',
            'url' => 'https://openrouter.ai/api/v1/chat/completions',
            'model' => 'typesafe/jev-latest',
        ]));

        // Lazy connector router performs no lookup when line names a topic.
        $lazy = WorldKnowledgeTopicRouter::forConnector(999999);
        self::assertSame(['the_railroad'], $lazy->rankTopics(self::SAMPLE_INDEX, null, 'Tell me about the Railroad.'));
    }

    // -------------------------------------------------------------------------
    // Isolated PostgreSQL 17 integration tests (full 1,014-row Fallout 4 catalog)
    // -------------------------------------------------------------------------

    /**
     * Lightweight search index loads all 1,014+ rows without body text or access classes, and
     * targeted fetch loads full columns ONLY for requested candidate topics.
     */
    public function testPg17LightweightSearchIndexAndTargetedFetchOver1014RowCatalog(): void
    {
        $db = $this->freshPgDb();

        $index = \synthWorldKnowledgeFetchSearchIndex($db);
        self::assertGreaterThanOrEqual(1014, count($index));

        $sample = $index[0];
        self::assertArrayHasKey('entry_id', $sample);
        self::assertArrayHasKey('topic', $sample);
        self::assertArrayHasKey('canonical_topic', $sample);
        self::assertArrayHasKey('aliases', $sample);
        self::assertArrayHasKey('category', $sample);
        self::assertArrayHasKey('source_kind', $sample);
        self::assertArrayNotHasKey('topic_desc', $sample);
        self::assertArrayNotHasKey('topic_desc_basic', $sample);
        self::assertArrayNotHasKey('knowledge_class', $sample);
        self::assertArrayNotHasKey('knowledge_class_basic', $sample);

        $fetched = \synthWorldKnowledgeFetchArticlesByTopics($db, ['the_railroad', 'the_institute']);
        self::assertCount(2, $fetched);
        self::assertArrayHasKey('the_railroad', $fetched);
        self::assertArrayHasKey('the_institute', $fetched);
        self::assertNotEmpty(trim(strval($fetched['the_railroad']['topic_desc_basic'] ?? '')));
        self::assertNotEmpty(trim(strval($fetched['the_institute']['topic_desc'] ?? '')));
    }

    /**
     * WorldKnowledgeNarrator enforces positive-tag-only access, profile -> defaults -> global settings,
     * context.prompt_excluded_sections ("knowledge"), QuestStageUpdates dynamic appends, and zero
     * routing / forced context / audit writes / own-subject exclusion.
     */
    public function testPg17WorldKnowledgeNarratorFullContract(): void
    {
        $db = $this->freshPgDb();

        // Record baseline audit count to prove narrator writes zero audit rows.
        $auditBefore = intval($db->fetchOne('SELECT COUNT(*) AS c FROM public.core_worldknowledge_audit')['c'] ?? 0);

        // Blank, common, !tag, and esoteric-only tags always return [] (never grant common basic articles).
        foreach ([null, '', '   ', 'common', 'esoteric', '!institute', 'common, !railroad, esoteric'] as $noPositive) {
            self::assertSame(
                [],
                WorldKnowledgeNarrator::knowledgeFor($noPositive, null, 'Diamond City', 'Tell me about the Railroad and the Institute.', $db),
                var_export($noPositive, true)
            );
        }

        // Positive tag returns matched topics + current location, bounded, with advanced/basic tiers.
        $known = WorldKnowledgeNarrator::knowledgeFor(
            'commonwealth, institute',
            null,
            'Diamond City',
            'Tell me about the Railroad and the Institute.',
            $db
        );
        $byTopic = array_column($known, null, 'topic');
        self::assertArrayHasKey('the_institute', $byTopic);
        self::assertArrayHasKey('the_railroad', $byTopic);
        self::assertArrayHasKey('diamond_city', $byTopic);
        self::assertSame('advanced', $byTopic['the_institute']['access']);
        self::assertSame('basic', $byTopic['the_railroad']['access']);

        // No routing even on explicit lore question with a decision connector configured.
        $db->execQuery(
            "INSERT INTO public.core_llm_connector (id, label, driver, url, model)
             VALUES (9101, 'Decision Stub', 'openrouterjson', 'https://openrouter.ai/api/v1/chat/completions', 'typesafe/jev-latest')
             ON CONFLICT (id) DO NOTHING"
        );
        $this->upsertGeneralSetting($db, 'CORE_CONNECTOR_DECISION', '9101');
        self::assertSame(
            [],
            WorldKnowledgeNarrator::knowledgeFor('commonwealth', null, null, 'Tell me about those vanished astronomers from the ruins.', $db)
        );

        // QuestStageUpdates dynamic appends merge into narrator articles with +dynamic source.
        $playthrough = 'pt-narrator-test';
        $db->execQuery(
            "INSERT INTO public.core_quest_milestone
                (playthrough_id, session_id, quest_plugin, quest_form_id, quest_name, kind, stage, failed, source, gamets)
             VALUES ('{$playthrough}', 'sess-1', 'Fallout4.esm', '0x000229E5', 'MQ103', 'stage', 100, false, 'event', 5000)"
        );
        $withDynamic = WorldKnowledgeNarrator::knowledgeFor(
            'commonwealth',
            null,
            null,
            'What happened in Diamond City?',
            $db,
            $playthrough,
            6000,
            'Nora'
        );
        self::assertCount(1, $withDynamic);
        self::assertSame('diamond_city', $withDynamic[0]['topic']);
        self::assertStringEndsWith('+dynamic', $withDynamic[0]['source']);
        self::assertStringContainsString('detective agency', $withDynamic[0]['content']);

        // Profile -> defaults -> global precedence and context.prompt_excluded_sections ("knowledge").
        $db->execQuery("UPDATE public.core_profiles SET default_narrator = '0', default_npc = '0'");
        $db->execQuery(
            "INSERT INTO public.core_profiles (id, label, metadata, default_narrator, default_npc)
             VALUES
               (701, 'Defaults Narrow', '{\"WORLDKNOWLEDGE_RESULT_LIMIT\":1}', '1', '0'),
               (702, 'Narrator Wide', '{\"WORLDKNOWLEDGE_RESULT_LIMIT\":4}', '0', '0'),
               (703, 'Narrator Excluded', '{\"context.prompt_excluded_sections\":[\"knowledge\"]}', '0', '0'),
               (704, 'Narrator Disabled', '{\"WORLDKNOWLEDGE_INFINIUM\":false}', '0', '0')"
        );
        $multiLine = 'Tell me about the Railroad, the Institute, and the Minutemen.';
        self::assertCount(1, WorldKnowledgeNarrator::knowledgeFor('commonwealth', null, null, $multiLine, $db));
        self::assertCount(3, WorldKnowledgeNarrator::knowledgeFor('commonwealth', 702, null, $multiLine, $db));
        self::assertSame([], WorldKnowledgeNarrator::knowledgeFor('commonwealth', 703, null, $multiLine, $db));
        self::assertSame([], WorldKnowledgeNarrator::knowledgeFor('commonwealth', 704, null, $multiLine, $db));

        // Global disable wins when neither narrator profile nor defaults overrides enabled.
        $this->upsertGeneralSetting($db, 'WORLDKNOWLEDGE_INFINIUM', 'false');
        self::assertSame([], WorldKnowledgeNarrator::knowledgeFor('commonwealth', 702, null, $multiLine, $db));

        // Zero audit rows written by narrator lookups.
        $auditAfter = intval($db->fetchOne('SELECT COUNT(*) AS c FROM public.core_worldknowledge_audit')['c'] ?? 0);
        self::assertSame($auditBefore, $auditAfter);
    }

    /**
     * Native /talk (WorldKnowledgeManager) returns >1 article on multi-topic lines (ignoring
     * WORLDKNOWLEDGE_AMOUNT=1), matches single-word "railroad"/"institute", includes current-location
     * candidate, enforces opt-in force_location/force_race, routes via decision connector while refusing
     * chat connectors, preserves K3 PersonSubjects own_subject and K6b QuestStageUpdates tail protection
     * under 2000/5000 char budgets, and emits <world_knowledge> with zero <denial> tags.
     */
    public function testPg17NativeTalkWorldKnowledgeManagerFullParity(): void
    {
        $db = $this->freshPgDb();
        $this->upsertGeneralSetting($db, 'WORLDKNOWLEDGE_AMOUNT', '1');
        $this->upsertGeneralSetting($db, 'WORLDKNOWLEDGE_RESULT_LIMIT', '4');
        $this->upsertGeneralSetting($db, 'LOCATION_WORLDKNOWLEDGE', 'false');
        $this->upsertGeneralSetting($db, 'RACE_WORLDKNOWLEDGE', 'false');

        $manager = new WorldKnowledgeManager($db, ['WORLDKNOWLEDGE_AMOUNT' => 1], new GeneralSettingsDao($db));

        // 1. Multi-topic + single-word "railroad" / "institute" + current-location candidate -> <world_knowledge>.
        $settler = $this->character('Preston Settler', 'commonwealth', 'HumanRace');
        $request = $this->turnRequest(
            'What do you know about railroad and institute?',
            ['location' => 'Diamond City', 'worldspace' => 'Commonwealth', 'game_time_ticks' => 1000]
        );
        $xml = $manager->context($request, $settler, []);
        self::assertStringStartsWith('<world_knowledge status="grounded">', $xml);
        self::assertStringEndsWith('</world_knowledge>', $xml);
        self::assertStringNotContainsString('<denial', $xml);
        self::assertStringContainsString('topic="the_railroad"', $xml);
        self::assertStringContainsString('topic="the_institute"', $xml);
        self::assertStringContainsString('topic="diamond_city"', $xml);

        // 2. Opt-in force_location / force_race (off above, now on via profile metadata).
        $synthNpc = $this->character(
            'Synth Scout',
            'commonwealth',
            'SynthGen2Race',
            ['WORLDKNOWLEDGE_FORCE_LOCATION' => true, 'WORLDKNOWLEDGE_FORCE_RACE' => true]
        );
        $forcedReq = $this->turnRequest(
            'Quiet day out here.',
            ['location' => 'Diamond City General Store', 'worldspace' => 'The Commonwealth', 'game_time_ticks' => 1000]
        );
        $forcedXml = $manager->context($forcedReq, $synthNpc, []);
        self::assertStringContainsString('topic="commonwealth"', $forcedXml);
        self::assertStringContainsString('topic="synths"', $forcedXml);
        // No generic suffix stripping: "Diamond City General Store" does NOT force "diamond_city".
        self::assertStringNotContainsString('topic="diamond_city"', $forcedXml);

        // 3. K3 PersonSubjects own_subject: Nick Valentine never gets nick_valentine, still gets other topics.
        $nick = $this->character(
            'Nick Valentine',
            'commonwealth',
            'SynthGen2Race',
            [],
            ['base_origin_plugin' => 'Fallout4.esm', 'baseid' => '00002F24']
        );
        $nickReq = $this->turnRequest(
            'People ask about Nick Valentine and the Railroad.',
            ['location' => 'Goodneighbor', 'worldspace' => 'Commonwealth', 'game_time_ticks' => 1000]
        );
        $nickXml = $manager->context($nickReq, $nick, []);
        self::assertStringNotContainsString('topic="nick_valentine"', $nickXml);
        self::assertStringContainsString('topic="the_railroad"', $nickXml);
        self::assertStringNotContainsString('<denial', $nickXml);

        // 4. K6b QuestStageUpdates tail protection under 2000/5000 char budgets.
        $longBase = str_repeat('Diamond City market stalls trade purified water and salvaged supplies. ', 40);
        $db->execQuery(
            "INSERT INTO public.core_worldknowledge_article
                (topic, aliases, canonical_topic, topic_desc, knowledge_class, topic_desc_basic, knowledge_class_basic, tags, category, source_kind, is_active)
             VALUES
                ('diamond_city', '', 'diamond_city', NULL, NULL, " . $db->escapeLiteral($longBase) . ", 'commonwealth', '', 'location', 'custom', TRUE)
             ON CONFLICT (canonical_topic) WHERE source_kind = 'custom' AND is_active
             DO UPDATE SET topic_desc_basic = EXCLUDED.topic_desc_basic"
        );
        $playthrough = 'pt-native-tail-test';
        $db->execQuery(
            "INSERT INTO public.core_quest_milestone
                (playthrough_id, session_id, quest_plugin, quest_form_id, quest_name, kind, stage, failed, source, gamets)
             VALUES ('{$playthrough}', 'sess-2', 'Fallout4.esm', '0x000229E5', 'MQ103', 'stage', 100, false, 'event', 5000)"
        );
        $tailReq = $this->turnRequest(
            'Tell me about Diamond City.',
            ['location' => '', 'worldspace' => 'Commonwealth', 'game_time_ticks' => 6000],
            $playthrough
        );
        $tailXml = $manager->context($tailReq, $settler, []);
        self::assertStringContainsString('topic="diamond_city"', $tailXml);
        self::assertStringContainsString('source="custom+dynamic"', $tailXml);
        self::assertStringContainsString('pointed toward the detective agency', $tailXml);
        preg_match('/<content>(.*?)<\/content>/s', $tailXml, $contentMatch);
        self::assertNotEmpty($contentMatch[1] ?? '');
        $decodedBody = html_entity_decode($contentMatch[1], ENT_QUOTES | ENT_XML1, 'UTF-8');
        self::assertLessThanOrEqual(WorldKnowledgeRules::MAX_ARTICLE_CHARS, mb_strlen($decodedBody, 'UTF-8'));

        // 5. Topic router on native /talk: chat connector is refused (0 calls), decision connector routes cleanly.
        $db->execQuery(
            "INSERT INTO public.core_llm_connector (id, label, driver, url, model)
             VALUES
               (9201, 'Chat Connector', 'openrouterjson', 'https://openrouter.ai/api/v1/chat/completions', 'google/gemma-4-26b-a4b-it'),
               (9202, 'Decision Connector', 'openrouterjson', 'https://openrouter.ai/api/v1/chat/completions', 'typesafe/jev-latest')
             ON CONFLICT (id) DO NOTHING"
        );
        $routerCalls = 0;
        $routedManager = new WorldKnowledgeManager(
            $db,
            [],
            new GeneralSettingsDao($db),
            function (int $connectorId, int $timeoutMs) use (&$routerCalls): WorldKnowledgeTopicRouter {
                self::assertSame(9202, $connectorId);
                self::assertSame(2500, $timeoutMs);

                return new WorldKnowledgeTopicRouter(function (ChoiceQuestion $q) use (&$routerCalls): ChoiceResult {
                    $routerCalls++;
                    $this->sent[] = $q;

                    return $this->modelResult('the_institute');
                }, $timeoutMs);
            }
        );

        // Chat connector configured -> 0 calls!
        $this->upsertGeneralSetting($db, 'CORE_CONNECTOR_WORLDKNOWLEDGE_CUSTOM', '9201');
        $unmatchedReq = $this->turnRequest('Tell me about that granite monument in Charlestown.', ['location' => '', 'worldspace' => '', 'game_time_ticks' => 1000]);
        $routedManager->context($unmatchedReq, $settler, []);
        self::assertSame(0, $routerCalls, 'Chat connector must be refused with 0 provider calls.');

        // Switch to decision connector -> routes within shortlist!
        $this->upsertGeneralSetting($db, 'CORE_CONNECTOR_WORLDKNOWLEDGE_CUSTOM', '9202');
        $routedManager2 = new WorldKnowledgeManager(
            $db,
            [],
            new GeneralSettingsDao($db),
            function (int $connectorId, int $timeoutMs) use (&$routerCalls): WorldKnowledgeTopicRouter {
                return new WorldKnowledgeTopicRouter(function (ChoiceQuestion $q) use (&$routerCalls): ChoiceResult {
                    $routerCalls++;
                    $this->sent[] = $q;
                    $firstId = $q->options[0]['id'];

                    return $this->modelResult($firstId);
                }, $timeoutMs);
            }
        );
        $routedXml = $routedManager2->context($unmatchedReq, $settler, []);
        $lastAudit = $db->fetchOne('SELECT status, fallback, grounded_matches FROM public.core_worldknowledge_audit ORDER BY audit_id DESC LIMIT 1');
        self::assertSame(1, $routerCalls, 'Expected 1 router call; last audit=' . json_encode($lastAudit));
        self::assertStringContainsString('<world_knowledge status="grounded">', $routedXml);
        self::assertStringContainsString('topic="bunker_hill"', $routedXml);
    }

    /**
     * Legacy TurnWorldKnowledge uses lightweight index, drops WORLDKNOWLEDGE_AMOUNT=1 & single-word
     * suppressions, bounds output via WorldKnowledgeRules::boundArticles(), and emits <world_knowledge>
     * with zero <denial> tags while failing routing closed on Rechat.
     */
    public function testPg17LegacyTurnWorldKnowledgeEmitsWorldKnowledgeAndFailsClosedOnRechat(): void
    {
        $db = $this->freshPgDb();
        \Synth\Bootstrap::set('db', $db);
        \Synth\Bootstrap::set('WORLDKNOWLEDGE_INFINIUM', true);
        \Synth\Bootstrap::set('WORLDKNOWLEDGE_AMOUNT', 1);
        \Synth\Bootstrap::set('WORLDKNOWLEDGE_RESULT_LIMIT', 3);
        \Synth\Bootstrap::set('WORLDKNOWLEDGE_FORCE_LOCATION', false);
        \Synth\Bootstrap::set('WORLDKNOWLEDGE_FORCE_RACE', false);
        \Synth\Bootstrap::set('WORLDKNOWLEDGE', 'commonwealth');
        \Synth\Bootstrap::set('SYNTH_NAME', 'Piper Wright');
        \Synth\Bootstrap::set('SYNTH_CORE_CURRENT_NPC_DATA', [
            'npc_name' => 'Piper Wright',
            'race' => 'HumanRace',
            'extended_data' => json_encode(['base_origin_plugin' => 'Fallout4.esm', 'baseid' => '00002F1E']),
        ]);

        $gameRequest = ['inputtext', '100', '1000', 'Sole Survivor: Tell me about railroad and institute.'];
        $inventoryText = '';
        $turn = new TurnContext($db, $gameRequest, ['type' => 'inputtext'], null, false, $inventoryText, microtime(true));
        TurnWorldKnowledge::run($turn);

        $hint = strval(\Synth\Bootstrap::config('WORLDKNOWLEDGE_HINT') ?? '');
        self::assertStringStartsWith('<world_knowledge status="grounded">', $hint);
        self::assertStringEndsWith('</world_knowledge>', $hint);
        self::assertStringNotContainsString('<denial', $hint);
        self::assertStringContainsString('topic="the_railroad"', $hint);
        self::assertStringContainsString('topic="the_institute"', $hint);

        // Rechat must never invoke the topic router even with a decision connector configured.
        $db->execQuery(
            "INSERT INTO public.core_llm_connector (id, label, driver, url, model)
             VALUES (9301, 'Decision Rechat', 'openrouterjson', 'https://openrouter.ai/api/v1/chat/completions', 'typesafe/jev-latest')
             ON CONFLICT (id) DO NOTHING"
        );
        \Synth\Bootstrap::set('CORE_CONNECTOR_DECISION', 9301);
        $rechatCalls = 0;
        TurnWorldKnowledge::setRouterFactory(function (int $connectorId, int $timeoutMs) use (&$rechatCalls): WorldKnowledgeTopicRouter {
            return new WorldKnowledgeTopicRouter(function () use (&$rechatCalls): ChoiceResult {
                $rechatCalls++;

                return $this->modelResult('bunker_hill');
            }, $timeoutMs);
        });
        $rechatRequest = ['rechat', '101', '1001', 'Tell me about that granite monument in Charlestown.'];
        $rechatTurn = new TurnContext($db, $rechatRequest, ['type' => 'rechat'], null, false, $inventoryText, microtime(true));
        TurnWorldKnowledge::run($rechatTurn);
        self::assertSame(0, $rechatCalls, 'Rechat must fail routing closed with 0 provider calls.');
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    private function freshPgDb(): \sql
    {
        if (!self::$pgReady) {
            self::markTestSkipped('Isolated PostgreSQL 17 test cluster is not available.');
        }
        if (class_exists('sql', false) && method_exists('sql', 'resetConnection')) {
            \sql::resetConnection();
        }
        $settings = \synthTestDatabaseSettings();
        $admin = pg_connect(
            sprintf(
                'host=%s port=%s dbname=postgres user=%s password=%s',
                self::$pgHost,
                self::$pgPort,
                $settings['user'],
                $settings['password']
            ),
            PGSQL_CONNECT_FORCE_NEW
        );
        pg_query($admin, 'DROP DATABASE IF EXISTS ' . self::$testDbName . ' WITH (FORCE)');
        pg_query($admin, 'CREATE DATABASE ' . self::$testDbName . ' TEMPLATE ' . self::$testDbBkpName);
        pg_query($admin, 'ALTER DATABASE ' . self::$testDbName . ' SET search_path TO synth, synth_meta, public');
        pg_close($admin);

        require_once dirname(__DIR__, 2) . '/lib/postgresql.class.php';
        $this->db = new \sql([
            'SYNTH_DB_HOST' => self::$pgHost,
            'SYNTH_DB_PORT' => self::$pgPort,
            'SYNTH_DB_NAME' => self::$testDbName,
            'SYNTH_DB_USER' => $settings['user'],
            'SYNTH_DB_PASSWORD' => $settings['password'],
        ]);
        \Synth\Bootstrap::set('db', $this->db);
        \Synth\Managers\ConfigManager\ConfigManager::reset();

        return $this->db;
    }

    private function upsertGeneralSetting(\sql $db, string $key, string $value): void
    {
        $db->execQuery(
            "INSERT INTO public.core_config_setting (scope, config_key, config_value, description, updated_at)
             VALUES ('general', " . $db->escapeLiteral($key) . ', ' . $db->escapeLiteral($value) . ", '', CURRENT_TIMESTAMP)
             ON CONFLICT (scope, config_key) DO UPDATE SET config_value = EXCLUDED.config_value, updated_at = CURRENT_TIMESTAMP"
        );
    }

    /**
     * @param array<string, mixed> $profileMeta
     * @param array<string, mixed> $extendedData
     */
    private function character(
        string $name,
        string $tags,
        string $race,
        array $profileMeta = [],
        array $extendedData = []
    ): PlacedCharacter {
        return new PlacedCharacter(
            'chr:' . md5($name),
            ['display_name' => $name],
            1,
            [
                'npc_name' => $name,
                'race' => $race,
                'worldknowledge_tags' => $tags,
                'metadata' => '{}',
                'extended_data' => json_encode($extendedData, JSON_THROW_ON_ERROR),
            ],
            [
                'id' => 1,
                'label' => 'Test Profile',
                'metadata' => json_encode($profileMeta, JSON_THROW_ON_ERROR),
            ],
            []
        );
    }

    /**
     * @param array<string, mixed> $world
     */
    private function turnRequest(string $text, array $world, string $playthroughId = 'pt-native-test'): TurnRequest
    {
        return new TurnRequest(
            [
                'type' => 'input_text',
                'request_id' => 'req-native-' . bin2hex(random_bytes(4)),
                'payload' => ['text' => $text],
            ],
            [
                'player' => ['display_name' => 'Nora'],
                'payload' => [
                    'playthrough_id' => $playthroughId,
                    'world' => $world,
                    'audience' => [],
                ],
            ]
        );
    }

    private function fakeRouter(string $topic): WorldKnowledgeTopicRouter
    {
        return new WorldKnowledgeTopicRouter(function (ChoiceQuestion $question) use ($topic): ChoiceResult {
            $this->sent[] = $question;

            return $this->modelResult($topic);
        });
    }

    private function modelResult(string $topic): ChoiceResult
    {
        return new ChoiceResult(
            [['id' => $topic, 'probability' => 1.0]],
            $topic,
            ChoiceResult::SOURCE_MODEL,
            null,
            1
        );
    }
}
