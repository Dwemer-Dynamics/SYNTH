<?php

declare(strict_types=1);

namespace Synth\Tests\Music;

require_once dirname(__DIR__) . '/Fixtures/DatabaseTestCase.php';
require_once __DIR__ . '/MusicProviderTest.php';

use DatabaseTestCase;
use RuntimeException;
use Synth\Core\DbManager\Dao\MusicConnectorDao;
use Synth\Core\DbManager\Dao\PlaythroughDeleteDao;
use Synth\Core\DbManager\Dao\PlaythroughProfileDao;
use Synth\Core\DbManager\Dao\SongDao;
use Synth\Core\DbManager\Database;
use Synth\Core\Doctrine\EntityManagerFactory;
use Synth\Managers\ActionsManager\PerformSongAction;
use Synth\Managers\ConfigManager\ConfigManager;
use Synth\Managers\DecisionManager\TypedChoice;
use Synth\Managers\Music\MusicKeyResolver;
use Synth\Managers\Music\MusicProvider;
use Synth\Managers\Music\SongPerformance;
use Synth\Managers\Music\SongRepertoire;

final class SongPerformanceTest extends DatabaseTestCase
{
    private \sql $db;
    private ConfigManager $config;
    private string $storageDir;
    private int $aceId;
    private int $now = 1770000000;
    private bool $hadEnginePath = false;
    private mixed $previousEnginePath = null;

    public function setUp(): void
    {
        parent::setUp();
        $this->db = new \sql();
        \Synth\Bootstrap::set('db', $this->db);
        Database::bootWith(EntityManagerFactory::forSharedSession($this->db));
        $this->config = ConfigManager::forSession($this->db);
        $ace = MusicConnectorDao::shared()->findByDriver('ace');
        self::assertNotNull($ace);
        $this->aceId = $ace->getId();
        $this->config->setEditable('MUSIC_CONNECTOR_ID', $this->aceId);
        $this->config->setEditable('MUSIC_COOLDOWN', 300);
        $this->config->setEditable('MUSIC_DAILY_LIMIT', 5);

        $this->storageDir = sys_get_temp_dir() . '/synth-song-perf-test-' . bin2hex(random_bytes(6));
        mkdir($this->storageDir, 0700, true);
        $this->hadEnginePath = \Synth\Bootstrap::exists('ENGINE_PATH');
        $this->previousEnginePath = \Synth\Bootstrap::config('ENGINE_PATH');
        \Synth\Bootstrap::set('ENGINE_PATH', $this->storageDir);

        SongPerformance::setTestSeams(
            storageDir: $this->storageDir,
            verseWriter: static fn (): string => "Neon Rain Over Goodneighbor\nNeon rain falls on the alley floor\nA jazz note drifts behind the iron door\nHold your glass while the night runs slow\nWe keep our fire in the wasteland glow",
            clock: fn (): int => $this->now
        );
        MusicKeyResolver::setRowsProvider(static fn (): array => []);
    }

    public function tearDown(): void
    {
        SongPerformance::resetTestSeams();
        MusicProvider::resetTestSeams();
        MusicKeyResolver::setRowsProvider(null);
        PerformSongAction::setDecisionChooserFactory(null);
        if ($this->hadEnginePath) {
            \Synth\Bootstrap::set('ENGINE_PATH', $this->previousEnginePath);
        } else {
            \Synth\Bootstrap::forget('ENGINE_PATH');
        }
        Database::reset();
        $this->db->close();
        \Synth\Bootstrap::forget('db');
        $this->removeDir($this->storageDir);
        parent::tearDown();
    }

    private function installOfflineAceSeams(int &$providerCalls, ?string $wavBytes = null, bool $failProvider = false): void
    {
        $wav = $wavBytes ?? MusicProviderTest::makeToneWav(4.0);
        $step = 0;
        MusicProvider::setTestSeams(
            transport: static function (string $url) use (&$providerCalls, &$step, $failProvider): string {
                if (str_ends_with($url, '/release_task')) {
                    ++$providerCalls;
                    $step = 1;
                    if ($failProvider) {
                        throw new RuntimeException('Simulated provider error');
                    }
                    return json_encode(['data' => ['task_id' => 'ace-' . $providerCalls]], JSON_THROW_ON_ERROR);
                }
                if (str_ends_with($url, '/query_result')) {
                    return json_encode(['data' => [['status' => 1, 'result' => json_encode([['file' => '/v1/audio?path=out.mp3']])]]], JSON_THROW_ON_ERROR);
                }
                return 'FAKE_MP3_BYTES';
            },
            ffmpeg: static function (array $args) use ($wav): int {
                file_put_contents(end($args), $wav);
                return 0;
            },
            sleeper: static function (int $s): void {}
        );
    }

    public function testTwoGateRequestedAcceptDeclineErrorAndCancel(): void
    {
        $accept = new TypedChoice(complete: static fn (): string => '{"o1": 100, "none": 0}', enabled: true);
        self::assertTrue(PerformSongAction::requested('Play us a song, Magnolia!', static fn (): bool => false, $accept));

        $decline = new TypedChoice(complete: static fn (): string => '{"o1": 0, "none": 100}', enabled: true);
        self::assertFalse(PerformSongAction::requested('Do not sing right now.', static fn (): bool => false, $decline));

        $failing = new TypedChoice(complete: static function (): string {
            throw new RuntimeException('timeout');
        }, enabled: true);
        self::assertFalse(PerformSongAction::requested('Sing something', static fn (): bool => false, $failing));

        // Cancelled closure fails closed immediately.
        self::assertFalse(PerformSongAction::requested('Sing something', static fn (): bool => true, $accept));
    }

    public function testPrepareCachesReusesByExactAndTitleSubstringAndRehydratesFromPg(): void
    {
        $providerCalls = 0;
        $this->installOfflineAceSeams($providerCalls);

        $first = SongPerformance::prepare(
            $this->aceId, 'Sing about Goodneighbor', 'pt-alpha', 77, 'Magnolia', null, 'req-1',
            static fn (): bool => false, 'Here is one for the Third Rail.', 'The Third Rail', 123456, $this->config
        );
        self::assertSame(1, $providerCalls);
        self::assertFalse($first['audio']['from_cache']);
        self::assertFileExists($first['audio']['audio_path']);
        self::assertSame('Neon Rain Over Goodneighbor', $first['title']);

        // Exact request hits DB cache with zero provider calls.
        $second = SongPerformance::prepare(
            $this->aceId, 'Sing about Goodneighbor', 'pt-alpha', 77, 'Magnolia', null, 'req-2',
            static fn (): bool => false, 'Here is one for the Third Rail.', 'The Third Rail', 123460, $this->config
        );
        self::assertSame(1, $providerCalls);
        self::assertTrue($second['audio']['from_cache']);

        // Delete local WAV file and request by title substring (>= 4 chars) in a different sentence: rehydrates from PostgreSQL!
        @unlink($first['audio']['audio_path']);
        self::assertFileDoesNotExist($first['audio']['audio_path']);

        $third = SongPerformance::prepare(
            $this->aceId, 'Could you play Neon Rain Over Goodneighbor again?', 'pt-alpha', 77, 'Magnolia', null, 'req-3',
            static fn (): bool => false, '', 'The Third Rail', 123500, $this->config
        );
        self::assertSame(1, $providerCalls);
        self::assertTrue($third['audio']['from_cache']);
        self::assertFileExists($third['audio']['audio_path']);
    }

    public function testSingleFlightLockDailyLimitCooldownAndFailedAttemptAccounting(): void
    {
        $providerCalls = 0;
        $this->installOfflineAceSeams($providerCalls, null, true);

        // 1. Single-flight lock contention rejects immediately.
        $lock = fopen($this->storageDir . '/music.lock', 'c');
        self::assertIsResource($lock);
        self::assertTrue(flock($lock, LOCK_EX | LOCK_NB));
        try {
            SongPerformance::prepare($this->aceId, 'Any song', 'pt-lock', 10, 'Magnolia', null, 'req-lock', static fn (): bool => false, '', '', null, $this->config);
            self::fail('Concurrent prepare must fail when music.lock is held.');
        } catch (RuntimeException $e) {
            self::assertSame('Another performance is being prepared.', $e->getMessage());
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        // 2. Failed attempt still counts toward daily limit and per-performer cooldown!
        $this->config->setEditable('MUSIC_DAILY_LIMIT', 1);
        try {
            SongPerformance::prepare($this->aceId, 'First try', 'pt-lim', 10, 'Magnolia', null, 'req-f1', static fn (): bool => false, '', '', null, $this->config);
            self::fail('Simulated provider failure must throw.');
        } catch (RuntimeException $e) {
            self::assertSame('Simulated provider error', $e->getMessage());
        }
        self::assertSame(1, $providerCalls);

        // Second attempt on same UTC day must be rejected by daily limit BEFORE calling provider again.
        $this->now += 600;
        try {
            SongPerformance::prepare($this->aceId, 'Second try', 'pt-lim', 10, 'Magnolia', null, 'req-f2', static fn (): bool => false, '', '', null, $this->config);
            self::fail('Daily limit must reject after failed attempt consumed quota.');
        } catch (RuntimeException $e) {
            self::assertSame('Song limit reached.', $e->getMessage());
        }
        self::assertSame(1, $providerCalls);

        // 3. Daily limit = 0 blocks new generation, while cached playback still succeeds!
        $this->now += 90000; // Next UTC day
        $this->config->setEditable('MUSIC_DAILY_LIMIT', 5);
        $this->installOfflineAceSeams($providerCalls, null, false);
        $saved = SongPerformance::prepare($this->aceId, 'Saved track', 'pt-zero', 11, 'Magnolia', null, 'req-z1', static fn (): bool => false, '', '', null, $this->config);
        self::assertFalse($saved['audio']['from_cache']);

        $this->config->setEditable('MUSIC_DAILY_LIMIT', 0);
        // Cached replay still succeeds even with limit = 0.
        $replayed = SongPerformance::prepare($this->aceId, 'Saved track', 'pt-zero', 11, 'Magnolia', null, 'req-z2', static fn (): bool => false, '', '', null, $this->config);
        self::assertTrue($replayed['audio']['from_cache']);
        // New topic is blocked when limit = 0.
        $this->now += 600;
        try {
            SongPerformance::prepare($this->aceId, 'Brand new topic', 'pt-zero', 11, 'Magnolia', null, 'req-z3', static fn (): bool => false, '', '', null, $this->config);
            self::fail('New generation must be blocked when MUSIC_DAILY_LIMIT = 0.');
        } catch (RuntimeException $e) {
            self::assertSame('Song limit reached.', $e->getMessage());
        }
    }

    public function testAuditionNeverPersistsAndRepriseClaimsAtomically(): void
    {
        $providerCalls = 0;
        $this->installOfflineAceSeams($providerCalls);

        $wav = SongPerformance::audition($this->aceId, '', $this->config);
        self::assertGreaterThan(144000, strlen($wav));
        self::assertSame(0, SongDao::shared()->listPage([])['total'], 'Audition must never persist to core_song.');

        // Prepare one real song for idle reprise test.
        $this->now += 600;
        $song = SongPerformance::prepare($this->aceId, 'Third Rail Blues', 'pt-rep', 55, 'Magnolia', null, 'req-r1', static fn (): bool => false, '', 'Third Rail', 900, $this->config);
        $this->config->setEditable('MUSIC_AUTONOMOUS', true);
        $this->config->setEditable('MUSIC_COOLDOWN', 300);

        // Immediately after creation, last_requested_at is NOW(), so reprise is blocked by cooldown.
        self::assertNull(SongPerformance::reprise($this->config, 'pt-rep', 55));

        // Age last_requested_at past cooldown: probe succeeds, first atomic claim succeeds, second claim returns null!
        $this->db->execQuery("UPDATE public.core_song SET last_requested_at = NOW() - INTERVAL '600 seconds' WHERE playthrough_id = 'pt-rep'");
        $probe = SongPerformance::reprise($this->config, 'pt-rep', 55, null);
        self::assertNotNull($probe);
        self::assertSame($song['audio']['recording_key'], $probe['hash']);

        $claim1 = SongPerformance::reprise($this->config, 'pt-rep', 55, $probe['hash']);
        self::assertNotNull($claim1);
        self::assertFileExists((string) $claim1['audio_path']);

        $claim2 = SongPerformance::reprise($this->config, 'pt-rep', 55, $probe['hash']);
        self::assertNull($claim2, 'Atomic single-claim must prevent duplicate reprise.');
    }

    public function testPlaythroughDeletionRemovesSongsAndKeepsMusicConnectors(): void
    {
        $providerCalls = 0;
        $this->installOfflineAceSeams($providerCalls);

        $pt = 'pt-delete-' . bin2hex(random_bytes(4));
        // Create an inactive (halted) runtime session for this playthrough.
        $this->db->execQuery(
            "INSERT INTO public.core_runtime_session (session_id, playthrough_id, game, runtime_variant, runtime_version, client_version, state, active_generation)
             VALUES ($1, $2, 'fo4', 'flat', '1.0', '1.0', 'halted', 1)",
            ['sess-' . $pt, $pt]
        );
        SongPerformance::prepare($this->aceId, 'Goodbye Song', $pt, 99, 'Magnolia', null, 'req-del', static fn (): bool => false, '', 'Goodneighbor', 500, $this->config);

        $impact = PlaythroughProfileDao::shared()->inactiveImpact($pt, '');
        self::assertNotNull($impact);
        self::assertSame(1, $impact['counts']['song']);

        $settings = synthTestDatabaseSettings();
        $dbal = \Doctrine\DBAL\DriverManager::getConnection([
            'driver' => 'pgsql',
            'host' => $settings['host'],
            'port' => (int) $settings['port'],
            'dbname' => self::$testDatabaseName,
            'user' => $settings['user'],
            'password' => $settings['password'],
        ]);
        $cfg = new \Doctrine\ORM\Configuration();
        $cfg->setMetadataDriverImpl(new \Doctrine\ORM\Mapping\Driver\AttributeDriver([dirname(__DIR__, 2) . '/core/entities/base']));
        if (PHP_VERSION_ID >= 80400) {
            $cfg->enableNativeLazyObjects(true);
        }
        $nativeEm = new \Doctrine\ORM\EntityManager($dbal, $cfg);
        try {
            $deleted = PlaythroughDeleteDao::using($nativeEm)->delete($pt, $impact['digest']);
        } finally {
            $dbal->close();
        }
        self::assertSame(1, $deleted['deleted_rows_by_table']['core_song'] ?? 0);
        self::assertSame(0, SongDao::shared()->listPage(['playthrough_id' => $pt])['total']);
        self::assertSame(4, MusicConnectorDao::shared()->dashboardCount(), 'Music presets must survive playthrough deletion.');
    }

    public function testSynthActionCodeIsNegotiatedUsesBootstrapNpcProfileDataWithoutActionCapability(): void
    {
        if (!is_array(\Synth\Bootstrap::config('FUNCTIONS'))) {
            \Synth\Bootstrap::set('FUNCTIONS', []);
        }
        require_once dirname(__DIR__, 2) . '/managers/ActionsManager/Native/functions.php';

        $event = [
            'protocol_version' => 2,
            'type' => 'input_text',
            'capabilities' => ['dialogue.audio', 'music.performance.v1'],
            'payload' => ['performer_role' => 'other', 'text' => 'Play something'],
        ];
        \Synth\Bootstrap::set('SYNTH_CLIENT_CAPABILITIES', $event['capabilities']);
        \Synth\Bootstrap::set('SYNTH_REQUEST_EVENT', ['json' => $event]);
        // NPC is non-musician by role, but Profile sets MUSIC_PERFORMER=allow via SYNTH_CORE_CURRENT_PROFILE_DATA!
        \Synth\Bootstrap::set('SYNTH_CORE_CURRENT_NPC_DATA', [
            'id' => 42,
            'npc_name' => 'Piper Wright',
            'metadata' => json_encode([]),
        ]);
        \Synth\Bootstrap::set('SYNTH_CORE_CURRENT_PROFILE_DATA', [
            'id' => 7,
            'metadata' => json_encode(['MUSIC_PERFORMER' => 'allow']),
        ]);
        $this->config->setEditable('MUSIC_RESTRICT', true);

        try {
            // Must negotiate via music.performance.v1 directly (NOT fall through to action.perform_song!).
            self::assertTrue(\synthActionCodeIsNegotiated('PerformSong'));

            // NPC deny override beats Profile allow!
            \Synth\Bootstrap::set('SYNTH_CORE_CURRENT_NPC_DATA', [
                'id' => 42,
                'npc_name' => 'Piper Wright',
                'metadata' => json_encode(['MUSIC_PERFORMER' => 'deny']),
            ]);
            self::assertFalse(\synthActionCodeIsNegotiated('PerformSong'));

            // Rechat requires BOTH RECHAT_ALLOW_ACTIONS and MUSIC_AUTONOMOUS.
            $rechatEvent = $event;
            $rechatEvent['type'] = 'trigger';
            $rechatEvent['payload']['kind'] = 'rechat';
            $rechatEvent['payload']['performer_role'] = 'musician';
            \Synth\Bootstrap::set('SYNTH_REQUEST_EVENT', ['json' => $rechatEvent]);
            \Synth\Bootstrap::set('SYNTH_CORE_CURRENT_NPC_DATA', ['id' => 42, 'npc_name' => 'Magnolia', 'metadata' => '{}']);
            \Synth\Bootstrap::set('RECHAT_ALLOW_ACTIONS', true);
            $this->config->setEditable('MUSIC_AUTONOMOUS', false);
            self::assertFalse(\synthActionCodeIsNegotiated('PerformSong'));
            $this->config->setEditable('MUSIC_AUTONOMOUS', true);
            self::assertTrue(\synthActionCodeIsNegotiated('PerformSong'));
        } finally {
            \Synth\Bootstrap::forget('SYNTH_CLIENT_CAPABILITIES');
            \Synth\Bootstrap::forget('SYNTH_CORE_CURRENT_NPC_DATA');
            \Synth\Bootstrap::forget('SYNTH_CORE_CURRENT_PROFILE_DATA');
            \Synth\Bootstrap::forget('RECHAT_ALLOW_ACTIONS');
            \Synth\Bootstrap::forget('SYNTH_REQUEST_EVENT');
        }
    }

    public function testFulfillBufferedTurnSavesSongWithBootstrapNpcDataAndRefusesUnauthorizedRechat(): void
    {
        $providerCalls = 0;
        $this->installOfflineAceSeams($providerCalls);
        PerformSongAction::setDecisionChooserFactory(
            static fn (): TypedChoice => new TypedChoice(complete: static fn (): string => '{"o1": 100, "none": 0}', enabled: true)
        );

        $npcRow = [
            'id' => 301,
            'npc_name' => 'Magnolia',
            'metadata' => json_encode(['MUSIC_PERFORMER' => 'auto']),
            'core' => 'Jazz singer at the Third Rail',
        ];
        $profileRow = ['id' => 9, 'metadata' => json_encode(['MUSIC_PERFORMER' => 'auto'])];

        // 1. Unauthorized Rechat (MUSIC_AUTONOMOUS = false) MUST refuse fail-closed with zero provider calls.
        $this->config->setEditable('MUSIC_AUTONOMOUS', false);
        \Synth\Bootstrap::set('RECHAT_ALLOW_ACTIONS', true);
        \Synth\Bootstrap::set('SYNTH_CORE_CURRENT_NPC_DATA', $npcRow);
        \Synth\Bootstrap::set('SYNTH_CORE_CURRENT_PROFILE_DATA', $profileRow);
        \Synth\Bootstrap::set('SYNTH_PENDING_PERFORM_SONG', true);
        \Synth\Bootstrap::set('SYNTH_JSON_RESPONSE_LINES', []);

        $rechatEvent = [
            'protocol_version' => 2,
            'request_id' => 'req-unauth-rechat',
            'playthrough_id' => 'pt-turn',
            'type' => 'trigger',
            'capabilities' => ['dialogue.audio', 'music.performance.v1'],
            'payload' => [
                'kind' => 'rechat',
                'performer_role' => 'musician',
                'text' => 'Sing a song',
                'world' => ['location' => 'Goodneighbor'],
            ],
        ];
        $rechatGameRequest = ['inputtext', 0, 5000, 'Sing a song'];
        $rechatInventoryPrompt = '';
        $turn = new \Synth\Managers\DialogueManager\TurnContext($this->db, $rechatGameRequest, $rechatEvent, null, false, $rechatInventoryPrompt, microtime(true));
        $talked = [];
        PerformSongAction::fulfillBufferedTurn($turn, $talked);
        self::assertSame(0, $providerCalls, 'Unauthorized Rechat must not invoke music provider.');

        // 2. Authorized player turn reads SYNTH_CORE_CURRENT_NPC_DATA + payload.world.location, marks intro, saves to core_song.
        \Synth\Bootstrap::set('SYNTH_PENDING_PERFORM_SONG', true);
        \Synth\Bootstrap::set('SYNTH_JSON_RESPONSE_LINES', [[
            'schema' => 'synth.response.line.v1',
            'action' => 'say',
            'speaker' => 'Magnolia',
            'text' => 'This one is for Goodneighbor.',
        ]]);
        $playerEvent = [
            'protocol_version' => 2,
            'request_id' => 'req-auth-turn',
            'playthrough_id' => 'pt-turn',
            'type' => 'input_text',
            'capabilities' => ['dialogue.audio', 'music.performance.v1'],
            'payload' => [
                'performer_role' => 'musician',
                'text' => 'Play us a tune about Goodneighbor',
                'world' => ['location' => 'Goodneighbor'],
            ],
        ];
        $playerGameRequest = ['inputtext', 0, 5123, 'Play us a tune about Goodneighbor'];
        $playerInventoryPrompt = '';
        $turn2 = new \Synth\Managers\DialogueManager\TurnContext($this->db, $playerGameRequest, $playerEvent, null, false, $playerInventoryPrompt, microtime(true));
        $talked2 = ['This one is for Goodneighbor.'];
        try {
            PerformSongAction::fulfillBufferedTurn($turn2, $talked2);
            self::assertSame(1, $providerCalls);
            $lines = \Synth\Bootstrap::config('SYNTH_JSON_RESPONSE_LINES');
            self::assertIsArray($lines);
            self::assertCount(2, $lines);
            self::assertTrue((bool) ($lines[0]['metadata']['music_song_intro'] ?? false));
            self::assertTrue((bool) ($lines[1]['metadata']['music_song'] ?? false));
            self::assertIsArray($lines[1]['metadata']['prebuilt_speech'] ?? null);

            $saved = SongDao::shared()->listPage(['playthrough_id' => 'pt-turn']);
            self::assertSame(1, $saved['total']);
            self::assertSame('Goodneighbor', $saved['items'][0]['location']);
            self::assertSame(301, (int) $saved['items'][0]['character_id']);
        } finally {
            \Synth\Bootstrap::forget('RECHAT_ALLOW_ACTIONS');
            \Synth\Bootstrap::forget('SYNTH_CORE_CURRENT_NPC_DATA');
            \Synth\Bootstrap::forget('SYNTH_CORE_CURRENT_PROFILE_DATA');
            \Synth\Bootstrap::forget('SYNTH_JSON_RESPONSE_LINES');
            \Synth\Bootstrap::forget('SYNTH_PENDING_PERFORM_SONG');
        }
    }

    public function testCallDialogueLlmUsesDialogueProviderConfigNon16BudgetAndLogsZeroRows(): void
    {
        $providerCalls = 0;
        $this->installOfflineAceSeams($providerCalls);
        $capturedRequest = null;

        // Disable verseWriterOverride so the real SongPerformance::callDialogueLlm() runs through PlayerRewriteDriver + NullLlmRequestRecorder!
        SongPerformance::setTestSeams(
            storageDir: $this->storageDir,
            verseWriter: null,
            clock: fn (): int => $this->now,
            llmStreamOpener: static function (string $url, $context) use (&$capturedRequest): object {
                $opts = stream_context_get_options($context);
                $capturedRequest = [
                    'url' => $url,
                    'body' => json_decode((string) ($opts['http']['content'] ?? '{}'), true),
                ];
                $sse = [
                    'data: ' . json_encode(['choices' => [['delta' => ['content' => "Third Rail Midnight\nNeon rain falls on the iron street\nA brass horn plays with a steady beat\nRaise a glass to the friends we know\nWarm lights shine in the midnight glow"], 'finish_reason' => 'stop']]]),
                    'data: [DONE]',
                ];
                return new class ($sse) {
                    private int $i = 0;
                    /** @param list<string> $lines */
                    public function __construct(private readonly array $lines) {}
                    public function status(): int { return 200; }
                    public function failed(): bool { return false; }
                    public function eof(): bool { return $this->i >= count($this->lines); }
                    public function readLine(): string|false { return $this->lines[$this->i++] ?? false; }
                    public function close(): void {}
                };
            }
        );

        $beforeLogCount = (int) $this->db->fetchOne('SELECT count(*) AS c FROM public.core_llm_request_log')['c'];
        \Synth\Bootstrap::set('SYNTH_CORE_CURRENT_CONNECTOR_DATA', [
            'id' => 999,
            'driver' => 'openaijson',
            'url' => 'http://127.0.0.1:18080/v1/chat/completions',
            'model' => 'local-test-model',
            'max_tokens' => 64,
            'temperature' => 0.7,
            'reasoning_model' => false,
            'metadata' => '{}',
        ]);
        try {
            $song = SongPerformance::prepare(
                $this->aceId, 'Sing about Goodneighbor', 'pt-llm-real', 88, 'Magnolia', null, 'req-llm-real',
                static fn (): bool => false, '', 'The Third Rail', 5555, $this->config
            );
            self::assertSame('Third Rail Midnight', $song['title']);
            self::assertIsArray($capturedRequest);
            self::assertSame('http://127.0.0.1:18080/v1/chat/completions', $capturedRequest['url']);
            self::assertSame('local-test-model', $capturedRequest['body']['model'] ?? null);
            self::assertGreaterThanOrEqual(512, (int) ($capturedRequest['body']['max_tokens'] ?? 0), 'Verse LLM max_tokens must never clamp to 16.');
            $afterLogCount = (int) $this->db->fetchOne('SELECT count(*) AS c FROM public.core_llm_request_log')['c'];
            self::assertSame($beforeLogCount, $afterLogCount, 'Verse LLM call must NOT log prompts/lyrics to core_llm_request_log.');
        } finally {
            \Synth\Bootstrap::forget('SYNTH_CORE_CURRENT_CONNECTOR_DATA');
        }
    }

    public function testCallDialogueLlmLegacyReasoningFallbackUsesSetOldGlobalsAndRestoresConnector(): void
    {
        $providerCalls = 0;
        $this->installOfflineAceSeams($providerCalls);
        $captured = [];

        SongPerformance::setTestSeams(
            storageDir: $this->storageDir,
            verseWriter: null,
            clock: fn (): int => $this->now,
            legacyConnectorFactory: static function (string $driverName, array $row) use (&$captured): object {
                return new class ($driverName, $captured) {
                    /** @param array<int, array<string, mixed>> $captured */
                    public function __construct(private readonly string $driverName, private array &$captured) {}

                    /** @param array<int, array<string, string>> $messages @param array<string, mixed> $customParms */
                    public function fast_request(array $messages, array $customParms = [], string $callName = ''): string
                    {
                        $conn = \Synth\Bootstrap::config('CONNECTOR');
                        $this->captured[] = [
                            'driver' => $this->driverName,
                            'customParms' => $customParms,
                            'callName' => $callName,
                            'projected_max_tokens' => is_array($conn) ? ($conn[$this->driverName]['max_tokens'] ?? null) : null,
                        ];

                        return "Commonwealth Ballad\nSoft neon lights along the broken lane\nA lonely guitar hums out through the rain\nWe trade our stories till the dawn breaks gold\nA warm refrain against the wasteland cold";
                    }
                };
            }
        );

        $beforeLogCount = (int) $this->db->fetchOne('SELECT count(*) AS c FROM public.core_llm_request_log')['c'];
        $badgeId = (int) Database::getEntityManager()->getConnection()->fetchOne(
            'INSERT INTO public.core_api_badge (label, api_key) VALUES (?, ?) RETURNING id',
            ['MusicLegacyTest-' . bin2hex(random_bytes(4)), 'offline-dummy-key']
        );
        self::assertGreaterThan(0, $badgeId);
        $sentinel = ['sentinel' => ['preserved' => true]];
        \Synth\Bootstrap::set('CONNECTOR', $sentinel);

        try {
            // 1. Reasoning openaijson model (max_tokens=48 raised to >=512, customParms=[]).
            \Synth\Bootstrap::set('SYNTH_CORE_CURRENT_CONNECTOR_DATA', [
                'id' => 998,
                'driver' => 'openaijson',
                'url' => 'https://api.openai.com/v1/chat/completions',
                'model' => 'o3-mini',
                'api_key_id' => 'local:' . $badgeId,
                'max_tokens' => 48,
                'temperature' => 0.7,
                'reasoning_model' => true,
                'metadata' => '{}',
            ]);
            $song1 = SongPerformance::prepare(
                $this->aceId, 'Sing for Diamond City', 'pt-legacy-1', 89, 'Magnolia', null, 'req-legacy-1',
                static fn (): bool => false, '', 'Diamond City', 5556, $this->config
            );
            self::assertSame('Commonwealth Ballad', $song1['title']);
            self::assertSame($sentinel, \Synth\Bootstrap::config('CONNECTOR'), 'Prior CONNECTOR must be restored in finally.');

            // 2. Reasoning openrouterjson model (max_tokens set to 0 so OpenRouterJsonDriver omits max_tokens/max_completion_tokens, customParms=[]).
            $this->now += 600;
            \Synth\Bootstrap::set('SYNTH_CORE_CURRENT_CONNECTOR_DATA', [
                'id' => 997,
                'driver' => 'openrouterjson',
                'url' => 'https://openrouter.ai/api/v1/chat/completions',
                'model' => 'deepseek/deepseek-r1',
                'api_key_id' => 'local:' . $badgeId,
                'max_tokens' => 64,
                'temperature' => 0.7,
                'reasoning_model' => true,
                'metadata' => '{}',
            ]);
            $song2 = SongPerformance::prepare(
                $this->aceId, 'Sing for Bunker Hill', 'pt-legacy-2', 90, 'RedEye', null, 'req-legacy-2',
                static fn (): bool => false, '', 'Bunker Hill', 5557, $this->config
            );
            self::assertSame('Commonwealth Ballad', $song2['title']);
            self::assertSame($sentinel, \Synth\Bootstrap::config('CONNECTOR'));

            self::assertCount(2, $captured);
            self::assertSame('openaijson', $captured[0]['driver']);
            self::assertSame([], $captured[0]['customParms']);
            self::assertSame('music_song', $captured[0]['callName']);
            self::assertGreaterThanOrEqual(512, (int) $captured[0]['projected_max_tokens']);

            self::assertSame('openrouterjson', $captured[1]['driver']);
            self::assertSame([], $captured[1]['customParms']);
            self::assertSame(0, $captured[1]['projected_max_tokens']);

            $afterLogCount = (int) $this->db->fetchOne('SELECT count(*) AS c FROM public.core_llm_request_log')['c'];
            self::assertSame($beforeLogCount, $afterLogCount, 'Legacy/reasoning verse LLM fallback must NOT log to core_llm_request_log.');
        } finally {
            \Synth\Bootstrap::forget('SYNTH_CORE_CURRENT_CONNECTOR_DATA');
            \Synth\Bootstrap::forget('CONNECTOR');
        }
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $entry;
            is_dir($path) ? $this->removeDir($path) : @unlink($path);
        }
        @rmdir($dir);
    }
}
