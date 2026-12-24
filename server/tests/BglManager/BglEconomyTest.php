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
use Synth\Managers\BglManager\BglTracker;
use Synth\Managers\ConfigManager\ConfigManager;
use Synth\Managers\ContextManager\HistorySources;
use Synth\Managers\NpcTaskManager\NpcTaskActions;

final class BglEconomyTest extends DatabaseTestCase
{
    private const PLAYTHROUGH = 'pt-bgl-econ-a107';
    private const SESSION = 'sess-bgl-econ-a107';
    private const STURGES_FORM = '0x0001A4D8';
    private const MYRNA_FORM = '0x00002F06';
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
    private function seedContext(int $gamets): array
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
        $conn->executeStatement(
            "INSERT INTO public.core_runtime_context (session_id, generation, snapshot_sequence, playthrough_id, player_identity_id, context_payload)
             VALUES (?, 1, 1, ?, ?, CAST(? AS jsonb))
             ON CONFLICT (session_id, generation, snapshot_sequence) DO UPDATE SET context_payload = EXCLUDED.context_payload",
            [self::SESSION, self::PLAYTHROUGH, $playerIdentityId, json_encode([
                'playthrough_id' => self::PLAYTHROUGH,
                'snapshot_sequence' => 1,
                'player' => ['display_name' => 'Nate'],
                'world' => ['location' => 'Sanctuary Hills', 'cell' => 'Sanctuary Hills', 'worldspace' => 'Commonwealth', 'weather' => 'Clear', 'interior' => false, 'game_time_ticks' => $gamets],
            ], JSON_THROW_ON_ERROR)]
        );

        return ['session_id' => self::SESSION, 'generation' => 1, 'sequence' => 1, 'gamets' => $gamets, 'player' => 'Nate', 'location' => 'Sanctuary Hills'];
    }

    public function testBrokeMerchantPromptMarkerAndRestockAwareness(): void
    {
        // Scrap base value = 3, default sell share = 0.5 -> salePrice('scrap', 1) = floor(1.5) = 1.
        // Weapons base value = 60 -> salePrice('weapons', 1) = 30.
        self::assertSame(30, BglEconomy::cheapestSale(['weapons' => 2], ['weapons', 'ammo']));
        self::assertSame(1, BglEconomy::cheapestSale(['scrap' => 4, 'weapons' => 1], ['scrap', 'weapons']));
        self::assertNull(BglEconomy::cheapestSale(['food' => 3], ['weapons', 'ammo']));

        // Broke merchant (< cheapest sellable item) gets the prompt warning marker.
        $brokeSuffix = BglEconomy::merchantPromptSuffix('Sturges', ['caps' => 10, 'goods' => ['weapons', 'ammo']], ['weapons' => 1]);
        self::assertSame(' (too little to buy anything Sturges carries)', $brokeSuffix);

        // Funded & freshly restocked merchant has no broke warning and notes restock.
        $fundedRestocked = BglEconomy::merchantPromptSuffix('Sturges', ['caps' => 400, 'goods' => ['weapons', 'ammo'], 'restocked' => true], ['weapons' => 1]);
        self::assertSame(' (freshly restocked)', $fundedRestocked);
    }

    public function testMerchantTradeRecordsPrivateBglTradeEventAndBackfillsIdempotently(): void
    {
        $gamets = 30 * (int) round(NpcTaskActions::GAMETS_PER_HOUR);
        $load = $this->seedContext($gamets);

        $runId = BglLife::storeRun(null, self::PLAYTHROUGH, self::STURGES_FORM, 'Sturges', $load, BglInnerLife::slot($gamets), 'Diamond City', [
            ['kind' => 'thought', 'title' => null, 'recipient' => null, 'body' => 'Selling scrap to Myrna.'],
        ]);
        self::assertNotNull($runId);

        $deal = [
            'action' => 'sell',
            'status' => 'done',
            'refusal' => null,
            'place_name' => 'Diamond City',
            'other_form_id' => self::MYRNA_FORM,
            'other_name' => 'Myrna',
            'goods' => 'scrap',
            'goods_count' => -4,
            'caps' => 6,
            'reason' => 'need caps',
        ];
        BglActivity::storeActivity(null, $runId, self::PLAYTHROUGH, self::STURGES_FORM, 'Sturges', $load, $deal);

        // Market sale (no merchant) must NOT be picked up or recorded as bgl.trade.
        $marketSale = ['other_form_id' => null, 'other_name' => null] + $deal;
        BglActivity::storeActivity(null, $runId, self::PLAYTHROUGH, self::STURGES_FORM, 'Sturges', $load, $marketSale);
        self::assertFalse(BglEconomy::recordTrade(self::PLAYTHROUGH, $load, 'Sturges', $marketSale));

        $dao = BglLifeDao::current(null);
        $missing = $dao->settledMerchantDealsMissingEvents(self::PLAYTHROUGH);
        self::assertCount(1, $missing);
        self::assertSame('Myrna', $missing[0]['other_name']);

        // Backfill records the trade once; second call is idempotent.
        self::assertTrue(BglEconomy::recordTrade(self::PLAYTHROUGH, $load, $missing[0]['npc_name'], $missing[0], $missing[0]['id'], $missing[0]['run_id']));
        self::assertFalse(BglEconomy::recordTrade(self::PLAYTHROUGH, $load, $missing[0]['npc_name'], $missing[0], $missing[0]['id'], $missing[0]['run_id']));
        self::assertSame([], $dao->settledMerchantDealsMissingEvents(self::PLAYTHROUGH));

        $conn = Database::getEntityManager()->getConnection();
        $rows = $conn->fetchAllAssociative(
            "SELECT type, data, people, location, context_metadata FROM public.core_context_event WHERE sess = ? AND type = 'bgl.trade'",
            [self::PLAYTHROUGH]
        );
        self::assertCount(1, $rows);
        self::assertSame('|Sturges|Myrna|', $rows[0]['people']);
        self::assertStringContainsString('Sturges sold 4 scrap and junk to Myrna', $rows[0]['data']);

        // HistorySources hides bgl.trade when BGL_HISTORY_TRADE is off.
        ConfigManager::shared()->set('general', 'BGL_HISTORY_TRADE', false);
        ConfigManager::reset();
        self::assertTrue(HistorySources::hides(HistorySources::BACKGROUND_TRADE));
        self::assertSame([], array_values(HistorySources::visible(null, $rows, [])));
    }

    public function testTrackerParsesMerchantRestockRpcFlagsAndRejectsNonBoolean(): void
    {
        $parsed = BglTracker::parseRestockResult([
            'restock' => false,
            'positions' => [
                ['form_id' => self::MYRNA_FORM, 'restock' => true],
            ],
        ]);
        self::assertTrue($parsed['restocked']);
        self::assertSame([self::MYRNA_FORM => true], $parsed['by_actor']);

        $this->expectException(\UnexpectedValueException::class);
        BglTracker::parseRestockResult(['restock' => 'yes', 'positions' => []]);
    }
}
