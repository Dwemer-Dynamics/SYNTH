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
