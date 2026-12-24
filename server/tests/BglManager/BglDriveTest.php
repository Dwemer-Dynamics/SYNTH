<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/Fixtures/DatabaseTestCase.php';

use Synth\Bootstrap;
use Synth\Core\DbManager\Dao\BglLifeDao;
use Synth\Core\DbManager\Database;
use Synth\Core\Entities\System\BglActivity;
use Synth\Core\Entities\System\BglLife;
use Synth\Managers\BglManager\BglDrive;
use Synth\Managers\BglManager\BglEconomy;
use Synth\Managers\BglManager\BglInnerLife;
use Synth\Managers\BglManager\BglLetters;
use Synth\Managers\ConfigManager\ConfigManager;
use Synth\Managers\ContextManager\HistorySources;
use Synth\Managers\NpcTaskManager\NpcTaskActions;

final class BglDriveTest extends DatabaseTestCase
{
    private const PLAYTHROUGH = 'pt-bgl-drive-a107';
    private const SESSION = 'sess-bgl-drive-a107';
    private const PIPER_FORM = '0x0002F25E';
    private const NICK_FORM = '0x00002F25';
    private const PLUGIN = 'Fallout4.esm';

    public function setUp(): void
    {
        parent::setUp();
        $db = new class extends \sql {
            public function withManagementTransaction(callable $work): mixed
            {
                $this->execQuery('BEGIN');
                try {
                    $result = $work();
                    $this->execQuery('COMMIT');

                    return $result;
                } catch (\Throwable $error) {
                    $this->execQuery('ROLLBACK');
                    throw $error;
                }
            }
        };
        Bootstrap::set('db', $db);
        Database::reset();
        Database::boot($db);
        ConfigManager::reset();
        BglLifeDao::inject(null);
    }

    public function tearDown(): void
    {
        ConfigManager::reset();
        BglLifeDao::inject(null);
        parent::tearDown();
    }

    /** @return array{session_id: string, generation: int, sequence: int, gamets: int, player: string, location: string} */
    private function seedRuntimeContext(int $gamets, string $playerLocation = 'Sanctuary Hills', array $ancestry = []): array
    {
        $conn = Database::getEntityManager()->getConnection();
        $conn->executeStatement(
            "INSERT INTO public.core_runtime_session (session_id, playthrough_id, game, runtime_variant, client_version, runtime_version, active_generation, state)
             VALUES (?, ?, 'fo4', 'flat', '1.0.0', '1.10.163', 1, 'active')
             ON CONFLICT (session_id) DO NOTHING",
            [self::SESSION, self::PLAYTHROUGH]
        );
        $playerIdentityId = (int) $conn->fetchOne(
            "INSERT INTO public.core_actor_identity (game, playthrough_id, full_form_id, origin_plugin, display_name)
             VALUES ('fo4', ?, '0x00000014', 'Fallout4.esm', 'Nate')
             ON CONFLICT DO NOTHING RETURNING id",
            [self::PLAYTHROUGH]
        );
        if ($playerIdentityId <= 0) {
            $playerIdentityId = (int) $conn->fetchOne(
                "SELECT id FROM public.core_actor_identity WHERE game = 'fo4' AND playthrough_id = ? AND full_form_id = '0x00000014' LIMIT 1",
                [self::PLAYTHROUGH]
            );
        }
        $world = [
            'location' => $playerLocation,
            'cell' => $playerLocation,
            'worldspace' => 'Commonwealth',
            'weather' => 'Clear',
            'interior' => false,
            'game_time_ticks' => $gamets,
        ];
        if ($ancestry !== []) {
            $world['location_ancestry'] = [
                'end' => 'root',
                'chain' => array_map(static fn (string $name, int $i): array => [
                    'origin_plugin' => self::PLUGIN,
                    'local_form_id' => sprintf('0x%06X', 100 + $i),
                    'display_name' => $name,
                ], $ancestry, array_keys($ancestry)),
            ];
        }
        $payload = json_encode([
            'playthrough_id' => self::PLAYTHROUGH,
            'snapshot_sequence' => 1,
            'player' => ['display_name' => 'Nate'],
            'world' => $world,
        ], JSON_THROW_ON_ERROR);
        $conn->executeStatement(
            "INSERT INTO public.core_runtime_context (session_id, generation, snapshot_sequence, playthrough_id, player_identity_id, context_payload)
             VALUES (?, 1, 1, ?, ?, CAST(? AS jsonb))
             ON CONFLICT (session_id, generation, snapshot_sequence) DO UPDATE SET context_payload = EXCLUDED.context_payload",
            [self::SESSION, self::PLAYTHROUGH, $playerIdentityId, $payload]
        );

        return [
            'session_id' => self::SESSION,
            'generation' => 1,
            'sequence' => 1,
            'gamets' => $gamets,
            'player' => 'Nate',
            'location' => $playerLocation,
        ];
    }

    private function enrollNpc(string $formId, string $name, string $locationName, float $x = 10000.0, float $y = 10000.0, string $reason = 'companion'): void
    {
        $conn = Database::getEntityManager()->getConnection();
        $conn->executeStatement(
            "INSERT INTO public.core_bgl_enrollment (playthrough_id, npc_form_id, npc_plugin, npc_name, reason, state)
             VALUES (?, ?, ?, ?, ?, 'enrolled')
             ON CONFLICT (playthrough_id, npc_form_id) DO NOTHING",
            [self::PLAYTHROUGH, $formId, self::PLUGIN, $name, $reason]
        );
        $conn->executeStatement(
            "INSERT INTO public.core_bgl_position (playthrough_id, npc_form_id, gamets, loaded, interior, dead, x, y, z, cell_name, worldspace_name, location_name)
             VALUES (?, ?, 100000, false, false, false, ?, ?, 0.0, ?, 'Commonwealth', ?)",
            [self::PLAYTHROUGH, $formId, $x, $y, $locationName, $locationName]
        );
    }

    private function enableBglSettings(array $overrides = []): void
    {
        $defaults = [
            'BGL_ENABLED' => true,
            'BGL_LIFE_ENABLED' => true,
            'BGL_LIFE_LETTERS' => true,
            'BGL_DRIVE' => true,
            'BGL_ECONOMY' => true,
            'BGL_NPC_CONTROL' => 'drive',
            'BGL_NPC_JOB' => 'scavenger',
            'BGL_MAX_AWAKE_HOURS' => 0,
            'BGL_HISTORY_TRAVEL' => true,
            'BGL_HISTORY_DIARY' => true,
            'BGL_HISTORY_TRADE' => true,
        ];
        foreach ($overrides + $defaults as $key => $value) {
            $typed = match (true) {
                $value === '1' => true,
                $value === '0' => false,
                default => $value,
            };
            ConfigManager::shared()->set('general', $key, $typed);
            Bootstrap::set($key, $typed);
        }
        ConfigManager::reset();
    }

    public function testLongPlaythroughGametsPastInt32IsStoredCleanly(): void
    {
        $gamets = 3_000_000_000; // > 2^31 (2,147,483,647)
        $load = $this->seedRuntimeContext($gamets);
        $slot = BglInnerLife::slot($gamets);

        $runId = BglLife::storeRun(
            null,
            self::PLAYTHROUGH,
            self::PIPER_FORM,
            'Piper',
            $load,
            $slot,
            'Diamond City',
            [
                ['kind' => 'thought', 'title' => null, 'recipient' => null, 'body' => 'Long playthrough thought.'],
                ['kind' => 'diary', 'title' => null, 'recipient' => null, 'body' => 'Still writing past 2^31 ticks.'],
                ['kind' => 'letter', 'title' => 'Check in', 'recipient' => 'player', 'body' => 'Meet me in Goodneighbor.'],
            ]
        );

        self::assertNotNull($runId);
        $entries = BglLife::entries(null, self::PLAYTHROUGH, self::PIPER_FORM, $load, ['thought', 'diary', 'letter'], 10);
        self::assertCount(3, $entries);
        foreach ($entries as $entry) {
            self::assertSame($gamets, $entry['gamets']);
        }

        // Delivery & player-letter checks past 2^31 also succeed without int32 overflow.
        $deliverable = BglLife::lettersToDeliver(null, self::PLAYTHROUGH, $load, $gamets + 10_000_000, 1_000_000, 140_000_000, 5);
        self::assertCount(1, $deliverable);
        BglLife::recordDelivery(null, self::PLAYTHROUGH, $deliverable[0]['id'], 'delivered', $load);

        $letterId = BglLife::writePlayerLetter(null, self::PLAYTHROUGH, self::PIPER_FORM, 'Piper', 'Heading to Bunker Hill.', $load, $gamets + 500_000, 25);
        self::assertNotNull($letterId);
        BglLife::recordFee(null, self::PLAYTHROUGH, $letterId, 'paid', 25, $load);
        self::assertSame(1, BglLife::countPlayerLetters(null, self::PLAYTHROUGH, $load, $gamets - 1_000_000));
    }

    public function testExhaustedNpcSleepsInsteadOfRetryingRefusedJourney(): void
    {
        $gamets = 50 * (int) round(NpcTaskActions::GAMETS_PER_HOUR);
        $load = $this->seedRuntimeContext($gamets, 'Sanctuary Hills');
        $this->enrollNpc(self::PIPER_FORM, 'Piper', 'Diamond City');
        $this->enrollNpc(self::NICK_FORM, 'Nick Valentine', 'Goodneighbor');
        $this->enableBglSettings([
            'BGL_MAX_AWAKE_HOURS' => '24',
            'BGL_LIFE_CONNECTOR' => '1',
        ]);

        // Seed an earlier work choice 30 game hours ago with no rest since, so Piper is past 24 awake hours.
        $earlierGamets = 20 * (int) round(NpcTaskActions::GAMETS_PER_HOUR);
        $earlierLoad = ['gamets' => $earlierGamets] + $load;
        $prevRun = BglLife::storeRun(null, self::PLAYTHROUGH, self::PIPER_FORM, 'Piper', $earlierLoad, BglInnerLife::slot($earlierGamets), 'Diamond City', [
            ['kind' => 'thought', 'title' => null, 'recipient' => null, 'body' => 'Busy day.'],
        ]);
        self::assertNotNull($prevRun);
        BglActivity::storeActivity(null, $prevRun, self::PLAYTHROUGH, self::PIPER_FORM, 'Piper', $earlierLoad,
            BglDrive::activity(['name' => 'work', 'reason' => 'press'], 'done', null, 'Diamond City'));

        $npc = [
            'npc_form_id' => self::PIPER_FORM,
            'npc_plugin' => self::PLUGIN,
            'npc_name' => 'Piper',
            'reason' => 'companion',
            'interior' => false,
            'x' => 10000.0,
            'y' => 10000.0,
            'location_name' => 'Diamond City',
            'cell_name' => 'Diamond City',
            'worldspace_name' => 'Commonwealth',
        ];
        $capturedPrompt = '';
        $life = new BglInnerLife(static function (int $connectorId, array $messages) use (&$capturedPrompt): string {
            $capturedPrompt = $messages[0]['content'] . "\n" . $messages[1]['content'];

            return json_encode([
                'thought' => 'I should go see Nick in Goodneighbor.',
                'action' => ['name' => 'socialize', 'with' => 'Nick Valentine', 'reason' => 'check case'],
            ], JSON_THROW_ON_ERROR);
        });

        $outcome = $life->run(
            self::PLAYTHROUGH,
            $load,
            BglInnerLife::slot($gamets),
            $npc,
            static fn (\Closure $write): bool => $write(),
            'standard'
        );

        self::assertSame('stored', $outcome);
        self::assertStringContainsString('too tired for a new journey now', $capturedPrompt);
        self::assertStringNotContainsString('"name": "socialize"', $capturedPrompt);

        $rows = BglActivity::recent(null, self::PLAYTHROUGH, self::PIPER_FORM, $load, 0, 5);
        // Newest row is the converted sleep/rest activity; before it is the refused socialize naming Nick Valentine.
        self::assertSame('rest', $rows[0]['action']);
        self::assertSame('done', $rows[0]['status']);
        self::assertSame('too tired to set out', $rows[0]['reason']);

        self::assertSame('socialize', $rows[1]['action']);
        self::assertSame('refused', $rows[1]['status']);
        self::assertSame('too_tired', $rows[1]['refusal']);
        self::assertSame('Nick Valentine', $rows[1]['other_name']);
        self::assertStringContainsString('see Nick Valentine', BglDrive::describe($rows[1]));
    }

    public function testDailyScheduleOffersDriveTravelWithoutTrading(): void
    {
        $gamets = 40 * (int) round(NpcTaskActions::GAMETS_PER_HOUR);
        $load = $this->seedRuntimeContext($gamets, 'Sanctuary Hills');
        $this->enrollNpc(self::PIPER_FORM, 'Piper', 'Diamond City');
        $this->enrollNpc(self::NICK_FORM, 'Nick Valentine', 'Goodneighbor');
        $this->enableBglSettings(['BGL_NPC_SCHEDULE' => 'daily']);

        $npc = [
            'npc_form_id' => self::PIPER_FORM,
            'npc_plugin' => self::PLUGIN,
            'npc_name' => 'Piper',
            'reason' => 'companion',
            'location_name' => 'Diamond City',
        ];
        $dailyOffer = BglDrive::offer(self::PLAYTHROUGH, $load, $npc, ['name' => 'Diamond City', 'text' => 'Diamond City'], 'daily');
        self::assertNotNull($dailyOffer);
        self::assertContains('travel', $dailyOffer['actions']);
        self::assertContains('rest', $dailyOffer['actions']);
        self::assertNotContains('work', $dailyOffer['actions']);
        self::assertNotContains('sell', $dailyOffer['actions']);
        self::assertNotContains('buy', $dailyOffer['actions']);

        $standardOffer = BglDrive::offer(self::PLAYTHROUGH, $load, $npc, ['name' => 'Diamond City', 'text' => 'Diamond City'], 'standard');
        self::assertNotNull($standardOffer);
        self::assertContains('work', $standardOffer['actions']);
        self::assertContains('travel', $standardOffer['actions']);
    }

    public function testClosePlayerLetterGuardAndTravelDiaryHistoryEvents(): void
    {
        $gamets = 60 * (int) round(NpcTaskActions::GAMETS_PER_HOUR);
        $load = $this->seedRuntimeContext($gamets, 'Diamond City Market', ['Diamond City Market', 'Diamond City']);
        $this->enrollNpc(self::PIPER_FORM, 'Piper', 'Diamond City', 100.0, 200.0);
        $this->enrollNpc(self::NICK_FORM, 'Nick Valentine', 'Goodneighbor', 50000.0, 50000.0);
        $this->enableBglSettings(['BGL_LIFE_CONNECTOR' => '1']);

        $closeNpc = [
            'npc_form_id' => self::PIPER_FORM,
            'npc_plugin' => self::PLUGIN,
            'npc_name' => 'Piper',
            'reason' => 'companion',
            'interior' => false,
            'x' => 100.0,
            'y' => 200.0,
            'location_name' => 'Diamond City',
            'cell_name' => 'Diamond City',
            'worldspace_name' => 'Commonwealth',
        ];
        // Player in Diamond City Market (nested inside Diamond City) -> close!
        self::assertTrue(BglDrive::isPlayerClose(self::PLAYTHROUGH, $load, $closeNpc));
        self::assertFalse(BglLetters::mayOfferLetter(self::PLAYTHROUGH, $load, $closeNpc, false));
        // Manual Run Now still permits offering a letter.
        self::assertTrue(BglLetters::mayOfferLetter(self::PLAYTHROUGH, $load, $closeNpc, true));
        // Exterior coordinates within CLOSE_RADIUS (4096) -> close; far away -> not close.
        self::assertTrue(BglDrive::isPlayerClose(self::PLAYTHROUGH, $load, $closeNpc, [
            'location' => 'Back Street Apparel', 'cell' => '', 'worldspace' => 'Commonwealth', 'interior' => false,
            'ancestry' => [], 'x' => 1100.0, 'y' => 200.0,
        ]));
        self::assertFalse(BglDrive::isPlayerClose(self::PLAYTHROUGH, $load, $closeNpc, [
            'location' => 'Commonwealth', 'cell' => '', 'worldspace' => 'Commonwealth', 'interior' => false,
            'ancestry' => [], 'x' => 50000.0, 'y' => 50000.0,
        ]));

        // Send a player letter mentioning a misspelled destination ("Goodneigbor"); while close, it stays unread and no letter is offered.
        $letterId = BglLife::writePlayerLetter(null, self::PLAYTHROUGH, self::PIPER_FORM, 'Piper', 'Head to Goodneigbor when you can.', ['gamets' => $gamets - 1000] + $load, $gamets, 0);
        self::assertNotNull($letterId);

        $promptClose = '';
        $life = new BglInnerLife(static function (int $connectorId, array $messages) use (&$promptClose): string {
            $promptClose = $messages[0]['content'] . "\n" . $messages[1]['content'];

            return json_encode([
                'thought' => 'Heading out to Goodneighbor soon.',
                'diary' => 'Packed notes for the road.',
                'letter' => ['title' => 'Ignored', 'body' => 'Should not be stored while close.'],
                'action' => ['name' => 'travel', 'place' => 'Goodneigbor', 'reason' => 'follow lead'],
            ], JSON_THROW_ON_ERROR);
        });

        $outcome = $life->run(
            self::PLAYTHROUGH,
            $load,
            BglInnerLife::slot($gamets),
            $closeNpc,
            static fn (\Closure $write): bool => $write(),
            'daily'
        );
        self::assertSame('stored', $outcome);
        self::assertStringContainsString('Do not write a letter.', $promptClose);
        // Fuzzy PlaceNameMatcher resolved "Goodneigbor" -> "Goodneighbor" in BglDrive::settle().
        $activities = BglActivity::recent(null, self::PLAYTHROUGH, self::PIPER_FORM, $load, 0, 5);
        self::assertSame('travel', $activities[0]['action']);
        self::assertSame('done', $activities[0]['status']);
        self::assertSame('Goodneighbor', $activities[0]['place_name']);

        // Unread player letter remained unread because player was close.
        $letters = BglLife::playerLetters(null, self::PLAYTHROUGH, self::PIPER_FORM, $load, 5);
        self::assertFalse($letters[0]['read']);

        // Verify private bgl.travel and bgl.diary context events were recorded and respect HistorySources switches.
        $conn = Database::getEntityManager()->getConnection();
        $events = $conn->fetchAllAssociative(
            "SELECT type, data, people, location FROM public.core_context_event
              WHERE sess = ? AND type IN ('bgl.travel', 'bgl.diary') ORDER BY type",
            [self::PLAYTHROUGH]
        );
        self::assertCount(2, $events);
        self::assertSame('bgl.diary', $events[0]['type']);
        self::assertSame('|Piper|', $events[0]['people']);
        self::assertSame('bgl.travel', $events[1]['type']);
        self::assertSame('|Piper|', $events[1]['people']);
        self::assertStringContainsString('Goodneighbor', $events[1]['data']);

        // HistorySources respects BGL_HISTORY_TRAVEL / BGL_HISTORY_DIARY switches.
        self::assertFalse(HistorySources::hides(HistorySources::BACKGROUND_TRAVEL));
        self::assertFalse(HistorySources::hides(HistorySources::BACKGROUND_DIARY));
        $this->enableBglSettings(['BGL_HISTORY_TRAVEL' => '0', 'BGL_HISTORY_DIARY' => '0']);
        self::assertTrue(HistorySources::hides(HistorySources::BACKGROUND_TRAVEL));
        self::assertTrue(HistorySources::hides(HistorySources::BACKGROUND_DIARY));
        self::assertSame([], array_values(HistorySources::visible(null, $events, [])));
    }
}
