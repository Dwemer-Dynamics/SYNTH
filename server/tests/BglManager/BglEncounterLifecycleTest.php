<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/Fixtures/DatabaseTestCase.php';

use Synth\Core\DbManager\Dao\BglCombatEncounterDao;
use Synth\Core\DbManager\Dao\BglHistoryDao;
use Synth\Core\DbManager\Dao\PlaythroughDeleteDao;
use Synth\Core\DbManager\Dao\PlaythroughProfileDao;
use Synth\Core\DbManager\Database;
use Synth\Core\Doctrine\EntityManagerFactory;
use Synth\Core\Entities\System\BglCombatEncounter;
use Synth\Core\Entities\System\BglEnrollment;
use Synth\Managers\BglManager\BglJournal;

final class BglEncounterLifecycleTest extends DatabaseTestCase
{
    private const PT = 'pt-combat-lifecycle';
    private const SESSION = 'sess-combat-1';
    private const BIG_GAMETS = 5_000_000_000; // > 2^32 (verifies 64-bit bigint safety)

    private ?sql $db = null;

    public function setUp(): void
    {
        parent::setUp();
        $this->db = new class extends \sql {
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
        \Synth\Bootstrap::set('db', $this->db);
        Database::reset();
        Database::boot($this->db);
    }

    public function tearDown(): void
    {
        Database::reset();
        parent::tearDown();
    }

    private function seedSessionAndRoster(string $pt = self::PT, string $session = self::SESSION, int $gen = 1, int $seq = 10, int $gamets = self::BIG_GAMETS): void
    {
        $conn = Database::getEntityManager()->getConnection();
        $conn->executeStatement(
            "INSERT INTO public.core_runtime_session (session_id, playthrough_id, game, runtime_variant, client_version, runtime_version, active_generation, state, capabilities)
             VALUES (?, ?, 'fo4', 'flat', '1.0.0', '1.10.163', ?, 'active', '[]'::jsonb)
             ON CONFLICT (session_id) DO UPDATE SET active_generation = EXCLUDED.active_generation, state = EXCLUDED.state",
            [$session, $pt, $gen]
        );
        $playerIdentityId = (int) $conn->fetchOne(
            "INSERT INTO public.core_actor_identity (game, playthrough_id, full_form_id, origin_plugin, display_name)
             VALUES ('fo4', ?, '0x00000014', 'Fallout4.esm', 'Sole Survivor')
             ON CONFLICT DO NOTHING RETURNING id",
            [$pt]
        );
        if ($playerIdentityId <= 0) {
            $playerIdentityId = (int) $conn->fetchOne(
                "SELECT id FROM public.core_actor_identity WHERE game = 'fo4' AND playthrough_id = ? AND full_form_id = '0x00000014' LIMIT 1",
                [$pt]
            );
        }
        $payload = json_encode([
            'playthrough_id' => $pt,
            'snapshot_sequence' => $seq,
            'world' => ['game_time_ticks' => (string) $gamets, 'location' => 'Diamond City'],
            'player' => ['display_name' => 'Sole Survivor'],
        ], JSON_THROW_ON_ERROR);
        $conn->executeStatement(
            "INSERT INTO public.core_runtime_context (session_id, generation, snapshot_sequence, playthrough_id, player_identity_id, context_payload)
             VALUES (?, ?, ?, ?, ?, CAST(? AS jsonb))
             ON CONFLICT (session_id, generation, snapshot_sequence) DO NOTHING",
            [$session, $gen, $seq, $pt, $playerIdentityId, $payload]
        );
        BglEnrollment::enroll(null, $pt, '0x0002F25E', 'Fallout4.esm', 'Piper', 'manual', $gamets, 20, true);
        BglEnrollment::enroll(null, $pt, '0x0002F25F', 'Fallout4.esm', 'Nick', 'manual', $gamets, 20, true);
    }

    public function testFullStateMachineSixtyFourBitGametsJournalAndIsolationFromSocialMeetings(): void
    {
        $this->seedSessionAndRoster();
        $load = ['session_id' => self::SESSION, 'generation' => 1, 'sequence' => 10, 'gamets' => self::BIG_GAMETS];
        $obsId = '11111111-2222-4333-8444-555555555555';

        // 1. Reserve -> reserved, bound to observation UUID, holding both participants.
        $reserved = BglCombatEncounter::reserveOutcome(
            null,
            self::PT,
            $load,
            '0x0002F25E',
            '0x0002F25F',
            'victory',
            'aggressor',
            [
                ['npc_form_id' => '0x0002F25E', 'npc_plugin' => 'Fallout4.esm', 'npc_name' => 'Piper', 'side' => 'aggressor', 'intended_outcome' => 'minor_wound'],
                ['npc_form_id' => '0x0002F25F', 'npc_plugin' => 'Fallout4.esm', 'npc_name' => 'Nick', 'side' => 'defender', 'intended_outcome' => 'dead'],
            ],
            $obsId,
            'A tense alley clash in Diamond City.'
        );
        self::assertSame(BglCombatEncounterDao::ACCEPTED, $reserved['outcome']);
        self::assertTrue($reserved['changed']);
        $enc = $reserved['encounter'];
        self::assertSame(BglCombatEncounterDao::STATE_RESERVED, $enc['state']);
        self::assertSame($obsId, $enc['outcome_operation_id']);
        self::assertSame(self::BIG_GAMETS, $enc['gamets']);
        self::assertTrue(BglCombatEncounter::isNpcBusy(null, self::PT, '0x0002F25E'));

        // Public social meetings table core_bgl_encounter remains untouched.
        $socialCount = (int) ($this->db->fetchOne('SELECT count(*) AS c FROM public.core_bgl_encounter')['c'] ?? 0);
        self::assertSame(0, $socialCount);

        // Concurrent reservation with a busy participant is rejected.
        $busy = BglCombatEncounter::reserveOutcome(
            null,
            self::PT,
            $load,
            '0x0002F25E',
            '0x0002F25F',
            'draw',
            'none',
            [
                ['npc_form_id' => '0x0002F25E', 'side' => 'aggressor', 'intended_outcome' => 'unhurt'],
                ['npc_form_id' => '0x0002F25F', 'side' => 'defender', 'intended_outcome' => 'unhurt'],
            ],
            'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee'
        );
        self::assertSame(BglCombatEncounterDao::REJECTED, $busy['outcome']);
        self::assertSame('participant_busy', $busy['reason']);

        // 2. Advance reserved -> resolving (idempotent on repeat).
        $adv1 = BglCombatEncounter::advance(null, self::PT, self::SESSION, $enc['encounter_key'], $obsId, BglCombatEncounterDao::GATE_DISPATCH, self::BIG_GAMETS + 10);
        self::assertSame(BglCombatEncounterDao::ACCEPTED, $adv1['outcome']);
        self::assertSame(BglCombatEncounterDao::STATE_RESOLVING, $adv1['encounter']['state']);
        $adv2 = BglCombatEncounter::advance(null, self::PT, self::SESSION, $enc['encounter_key'], $obsId, BglCombatEncounterDao::GATE_DISPATCH, self::BIG_GAMETS + 10);
        self::assertFalse($adv2['changed']);

        // Before any applied receipt, journal shows nothing.
        self::assertSame([], BglJournal::view(self::PT, '0x0002F25E')['entries']);

        // 3. Acknowledge outcomes (including dead -> incapacitated downgrade); duplicate is idempotent.
        $ack1 = BglCombatEncounter::acknowledgeOutcome(
            null, self::PT, self::SESSION, $enc['encounter_key'], $obsId, BglCombatEncounterDao::GATE_APPLY_OUTCOME,
            '0x0002F25E', 'applied', 'minor_wound', 'minor_wound', self::BIG_GAMETS + 20
        );
        self::assertSame(BglCombatEncounterDao::STATE_RESOLVING, $ack1['encounter']['state']);
        $dup = BglCombatEncounter::acknowledgeOutcome(
            null, self::PT, self::SESSION, $enc['encounter_key'], $obsId, BglCombatEncounterDao::GATE_APPLY_OUTCOME,
            '0x0002F25E', 'applied', 'minor_wound', 'minor_wound', self::BIG_GAMETS + 20
        );
        self::assertFalse($dup['changed']);

        $ack2 = BglCombatEncounter::acknowledgeOutcome(
            null, self::PT, self::SESSION, $enc['encounter_key'], $obsId, BglCombatEncounterDao::GATE_APPLY_OUTCOME,
            '0x0002F25F', 'applied', 'dead', 'incapacitated', self::BIG_GAMETS + 30
        );
        self::assertSame(BglCombatEncounterDao::STATE_APPLIED, $ack2['encounter']['state']);
        self::assertSame('victory', $ack2['encounter']['result']);
        self::assertSame('aggressor', $ack2['encounter']['winning_side']);
        self::assertSame('available', $ack2['encounter']['loot_status']);
        self::assertFalse(BglCombatEncounter::isNpcBusy(null, self::PT, '0x0002F25E'));

        // 4. Reserve loot -> loot_pending -> apply loot -> complete.
        $lootRes = BglCombatEncounter::reserveLoot(null, self::PT, self::SESSION, $enc['encounter_key'], self::BIG_GAMETS + 40, [[
            'source_form_id' => '0x0002F25F', 'recipient_form_id' => '0x0002F25E',
            'item_plugin' => 'Fallout4.esm', 'item_base_id' => '00023736', 'item_name' => 'Stimpak', 'count' => 2,
        ]]);
        self::assertSame(BglCombatEncounterDao::ACCEPTED, $lootRes['outcome']);
        self::assertSame(BglCombatEncounterDao::STATE_LOOT_PENDING, $lootRes['encounter']['state']);
        $lootOp = (string) $lootRes['encounter']['loot_operation_id'];

        $lootAck = BglCombatEncounter::acknowledgeLoot(
            null, self::PT, self::SESSION, $enc['encounter_key'], $lootOp, BglCombatEncounterDao::GATE_APPLY_LOOT,
            '0x0002F25F', '0x0002F25E', 'Fallout4.esm', '00023736', 'applied', 2, self::BIG_GAMETS + 50
        );
        self::assertSame(BglCombatEncounterDao::STATE_COMPLETE, $lootAck['encounter']['state']);
        self::assertSame('complete', $lootAck['encounter']['loot_status']);

        // 5. Journal shows confirmed encounter with applied outcomes + loot count on active lineage,
        //    and hides it when reading an earlier save context sequence.
        $journal = BglJournal::view(self::PT, '0x0002F25E');
        self::assertCount(1, $journal['entries']);
        self::assertSame('encounter', $journal['entries'][0]['kind']);
        self::assertStringContainsString('Piper attacked Nick', $journal['entries'][0]['text']);
        self::assertStringContainsString('incapacitated', $journal['entries'][0]['text']);
        self::assertStringContainsString('Items taken: 2', $journal['entries'][0]['text']);

        // Earlier save sequence (sequence 5 < 10) must NOT see the encounter.
        $earlierRows = BglHistoryDao::current(null)->newest(self::PT, ['session_id' => self::SESSION, 'generation' => 1, 'sequence' => 5, 'gamets' => self::BIG_GAMETS - 100], ['0x0002F25E']);
        self::assertSame([], $earlierRows);

        // Transition audit log captured every step cleanly.
        $transitions = BglCombatEncounterDao::current(null)->transitions($enc['encounter_id']);
        self::assertSame(['reserve_outcome', 'dispatch_outcome', 'apply_outcome', 'reserve_loot', 'apply_loot'], array_column($transitions, 'gate'));
    }

    public function testUnknownLootStopsPermanentlyAndPlaythroughDeleteSweepsAllFiveTables(): void
    {
        $this->seedSessionAndRoster();
        $load = ['session_id' => self::SESSION, 'generation' => 1, 'sequence' => 10, 'gamets' => self::BIG_GAMETS];
        $res = BglCombatEncounter::reserveOutcome(
            null, self::PT, $load, '0x0002F25E', '0x0002F25F', 'victory', 'aggressor',
            [
                ['npc_form_id' => '0x0002F25E', 'side' => 'aggressor', 'intended_outcome' => 'unhurt'],
                ['npc_form_id' => '0x0002F25F', 'side' => 'defender', 'intended_outcome' => 'surrendered'],
            ]
        );
        $key = $res['encounter']['encounter_key'];
        $op = $res['encounter']['outcome_operation_id'];
        BglCombatEncounter::advance(null, self::PT, self::SESSION, $key, $op, BglCombatEncounterDao::GATE_DISPATCH, self::BIG_GAMETS + 1);
        BglCombatEncounter::acknowledgeOutcome(null, self::PT, self::SESSION, $key, $op, BglCombatEncounterDao::GATE_APPLY_OUTCOME, '0x0002F25E', 'applied', 'unhurt', 'unhurt', self::BIG_GAMETS + 2);
        BglCombatEncounter::acknowledgeOutcome(null, self::PT, self::SESSION, $key, $op, BglCombatEncounterDao::GATE_APPLY_OUTCOME, '0x0002F25F', 'applied', 'surrendered', 'surrendered', self::BIG_GAMETS + 3);

        $loot = BglCombatEncounter::reserveLoot(null, self::PT, self::SESSION, $key, self::BIG_GAMETS + 4, [[
            'source_form_id' => '0x0002F25F', 'recipient_form_id' => '0x0002F25E',
            'item_plugin' => 'Fallout4.esm', 'item_base_id' => '00023736', 'count' => 1,
        ]]);
        $lootOp = (string) $loot['encounter']['loot_operation_id'];

        // Unknown receipt permanently sets loot_status = 'not_available' so loot is never re-offered.
        $stopped = BglCombatEncounter::acknowledgeLoot(
            null, self::PT, self::SESSION, $key, $lootOp, BglCombatEncounterDao::GATE_STOP_LOOT,
            '0x0002F25F', '0x0002F25E', 'Fallout4.esm', '00023736', 'unknown', null, self::BIG_GAMETS + 5
        );
        self::assertSame(BglCombatEncounterDao::STATE_APPLIED, $stopped['encounter']['state']);
        self::assertSame('not_available', $stopped['encounter']['loot_status']);
        self::assertNull(BglCombatEncounter::nextResumable(null, self::PT, self::SESSION));

        // Mark session ended (inactive) and verify PlaythroughDeleteDao sweeps all 5 core_bgl_combat_* tables.
        $this->db->execQuery("UPDATE public.core_runtime_session SET state = 'expired' WHERE playthrough_id = $1", [self::PT]);
        $impact = PlaythroughProfileDao::current(null)->inactiveImpact(self::PT, '');
        self::assertNotNull($impact);
        $deleted = PlaythroughDeleteDao::current(null)->delete(self::PT, $impact['digest']);
        self::assertArrayHasKey('deleted_rows_by_table', $deleted);
        foreach ([
            'core_bgl_combat_encounter',
            'core_bgl_combat_participant',
            'core_bgl_combat_receipt',
            'core_bgl_combat_loot',
            'core_bgl_combat_transition',
        ] as $table) {
            self::assertGreaterThan(0, $deleted['deleted_rows_by_table'][$table] ?? 0, "Expected {$table} rows to be swept.");
            $left = (int) Database::getEntityManager()->getConnection()->fetchOne("SELECT count(*) FROM public.{$table} WHERE playthrough_id = ?", [self::PT]);
            self::assertSame(0, $left);
        }
    }
}
