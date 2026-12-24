<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/Fixtures/DatabaseTestCase.php';

use Synth\Core\DbManager\Dao\BglCombatEncounterDao;
use Synth\Core\DbManager\Database;
use Synth\Core\Doctrine\EntityManagerFactory;
use Synth\Core\Entities\System\BglCombatEncounter;
use Synth\Core\Entities\System\BglEnrollment;
use Synth\Managers\BglManager\BglEncounterAdmission;
use Synth\Managers\BglManager\BglInnerLife;
use Synth\Managers\ConfigManager\ConfigManager;
use Synth\Managers\GameRpc\GameRpcMethods;
use Synth\Workers\BglLife\BglLifeWorker;

final class BglLifeWorkerEncounterTest extends DatabaseTestCase
{
    private const PT = 'pt-worker-encounter';
    private const SESSION = 'sess-worker-1';
    private const GAMETS = 80_000_000;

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
        ConfigManager::reset();
        $cfg = ConfigManager::shared();
        $cfg->set('general', 'BGL_ENABLED', 'true');
        $cfg->set('general', 'BGL_LIFE_ENABLED', 'true');
        $cfg->set('general', 'BGL_DRIVE', 'true');
        $cfg->set('general', 'BGL_NPC_CONTROL', 'drive');
        $cfg->set('general', 'BGL_LIFE_CONNECTOR', '1');
        $cfg->set('general', 'BGL_LIFE_CALLS_PER_HOUR', '50');
        \Synth\Bootstrap::set('BGL_LIFE_CONNECTOR', 1);
    }

    public function tearDown(): void
    {
        Database::reset();
        ConfigManager::reset();
        parent::tearDown();
    }

    private function seedLoadedPair(int $gamets = self::GAMETS): void
    {
        $conn = Database::getEntityManager()->getConnection();
        $conn->executeStatement(
            "INSERT INTO public.core_runtime_session (session_id, playthrough_id, game, runtime_variant, client_version, runtime_version, active_generation, state, capabilities)
             VALUES (?, ?, 'fo4', 'flat', '1.0.0', '1.10.163', 1, 'active', '[]'::jsonb)
             ON CONFLICT (session_id) DO NOTHING",
            [self::SESSION, self::PT]
        );
        $playerIdentityId = (int) $conn->fetchOne(
            "INSERT INTO public.core_actor_identity (game, playthrough_id, full_form_id, origin_plugin, display_name)
             VALUES ('fo4', ?, '0x00000014', 'Fallout4.esm', 'Sole Survivor')
             ON CONFLICT DO NOTHING RETURNING id",
            [self::PT]
        );
        if ($playerIdentityId <= 0) {
            $playerIdentityId = (int) $conn->fetchOne(
                "SELECT id FROM public.core_actor_identity WHERE game = 'fo4' AND playthrough_id = ? AND full_form_id = '0x00000014' LIMIT 1",
                [self::PT]
            );
        }
        $payload = json_encode([
            'playthrough_id' => self::PT,
            'snapshot_sequence' => 12,
            'world' => ['game_time_ticks' => (string) $gamets, 'location' => 'Goodneighbor'],
            'player' => ['display_name' => 'Sole Survivor'],
        ], JSON_THROW_ON_ERROR);
        $conn->executeStatement(
            "INSERT INTO public.core_runtime_context (session_id, generation, snapshot_sequence, playthrough_id, player_identity_id, context_payload)
             VALUES (?, 1, 12, ?, ?, CAST(? AS jsonb))
             ON CONFLICT (session_id, generation, snapshot_sequence) DO NOTHING",
            [self::SESSION, self::PT, $playerIdentityId, $payload]
        );

        BglEnrollment::enroll(null, self::PT, '0x0002F25E', 'Fallout4.esm', 'Piper', 'manual', $gamets, 20, true);
        BglEnrollment::enroll(null, self::PT, '0x0002F25F', 'Fallout4.esm', 'MacCready', 'manual', $gamets, 20, true);

        // Both NPCs recently loaded near the player (within 6 Fallout 4 game hours).
        foreach (['0x0002F25E', '0x0002F25F'] as $formId) {
            $this->db->execQuery(
                "INSERT INTO public.core_bgl_position (playthrough_id, npc_form_id, gamets, loaded, interior, dead, x, y, z, location_name)
                 VALUES ($1, $2, $3, true, false, false, 100.0, 200.0, 10.0, 'Goodneighbor')",
                [self::PT, $formId, $gamets - 10_000]
            );
        }
    }

    /** @return array<string, mixed> */
    private static function makeObserveReply(array $params, int $gamets): array
    {
        $actors = [];
        foreach ($params['actors'] as $index => $actor) {
            $ref = $actor['refid'];
            $actors[] = [
                'plugin' => $actor['plugin'],
                'refid' => $ref,
                'status' => 'observed',
                'rid' => '0x' . $ref,
                'is_dead' => false,
                'is_essential' => false,
                'is_protected' => false,
                'in_party' => false,
                'anchor_distance' => $index === 0 ? 0.0 : 320.0,
                'health' => ['current' => 100, 'maximum' => 100],
                'inventory' => [
                    'caps' => 30,
                    'truncated' => false,
                    'items' => $ref === '0002F25F'
                        ? [['plugin' => 'Fallout4.esm', 'base_id' => '00023736', 'name' => 'Stimpak', 'count' => 2, 'equipped' => false, 'is_quest_item' => false]]
                        : [],
                ],
                'equipment' => [],
            ];
        }

        return [
            'playthrough_id' => $params['playthrough_id'],
            'session_id' => $params['session_id'],
            'request_id' => $params['request_id'],
            'gamets' => $gamets,
            'actors' => $actors,
        ];
    }

    public function testScheduledNearbyConfrontationReobservesPairBindsObservationIdAndResumesBeforeInnerLife(): void
    {
        $this->seedLoadedPair();
        $rpcLog = [];
        $observeRequestIds = [];
        $llmCalls = 0;

        $consent = [
            '0x0002F25E' => ['participate' => true, 'initiate' => true, 'lethal' => false, 'loot' => true],
            '0x0002F25F' => ['participate' => true, 'initiate' => false, 'lethal' => false, 'loot' => false],
        ];

        $rpc = static function (string $session, string $method, array $params, int $timeoutMs) use (&$rpcLog, &$observeRequestIds): array {
            $rpcLog[] = ['method' => $method, 'params' => $params];
            if ($method === GameRpcMethods::BGL_ENCOUNTER_OBSERVE) {
                $observeRequestIds[] = $params['request_id'];

                return self::makeObserveReply($params, self::GAMETS + 500);
            }
            if ($method === GameRpcMethods::BGL_ENCOUNTER_APPLY) {
                return [
                    'playthrough_id' => $params['playthrough_id'],
                    'session_id' => $params['session_id'],
                    'operation_id' => $params['operation_id'],
                    'observation_id' => $params['observation_id'],
                    'gamets' => self::GAMETS + 600,
                    'actor' => $params['actor'],
                    'other' => $params['other'],
                    'intended_outcome' => $params['outcome'],
                    'applied_outcome' => $params['outcome'],
                    'status' => 'applied',
                    'downgraded' => false,
                    'repeat' => false,
                    'mutated' => true,
                    'dead' => $params['outcome'] === 'dead',
                    'reason' => null,
                ];
            }
            if ($method === GameRpcMethods::BGL_ENCOUNTER_LOOT) {
                return [
                    'playthrough_id' => $params['playthrough_id'],
                    'session_id' => $params['session_id'],
                    'operation_id' => $params['operation_id'],
                    'observation_id' => $params['observation_id'],
                    'gamets' => self::GAMETS + 700,
                    'source' => $params['source'],
                    'recipient' => $params['recipient'],
                    'item' => $params['item'],
                    'requested_count' => $params['count'],
                    'applied_count' => $params['count'],
                    'status' => 'applied',
                    'repeat' => false,
                    'source_count' => ['before' => 2, 'after' => 2 - $params['count']],
                    'recipient_count' => ['before' => 0, 'after' => $params['count']],
                    'reason' => null,
                ];
            }
            throw new \RuntimeException("Unexpected RPC method {$method}");
        };

        $completion = static function (int $connectorId, array $messages, string $purpose) use (&$llmCalls): string {
            $llmCalls++;
            $sys = (string) ($messages[0]['content'] ?? '');
            if (str_contains($sys, 'Prefer peace')) {
                return json_encode([
                    'thought' => 'MacCready crossed the line in Goodneighbor.',
                    'action' => ['name' => 'attack_npc', 'target_form_id' => '0x0002F25F'],
                ], JSON_THROW_ON_ERROR);
            }
            if (str_contains($sys, 'Resolve this Fallout 4 Wasteland combat encounter')) {
                return json_encode([
                    'result' => 'victory',
                    'winning_side' => 'aggressor',
                    'narrative' => 'Piper knocked MacCready out behind the Third Rail.',
                    'participants' => [
                        ['refid' => '0x0002F25E', 'side' => 'aggressor', 'outcome' => 'minor_wound'],
                        ['refid' => '0x0002F25F', 'side' => 'defender', 'outcome' => 'dead'], // Must downgrade to incapacitated!
                    ],
                ], JSON_THROW_ON_ERROR);
            }
            if (str_contains($sys, 'victorious Fallout 4 Wasteland fighter')) {
                $user = json_decode((string) ($messages[1]['content'] ?? '{}'), true, 16, JSON_THROW_ON_ERROR);

                return json_encode([
                    'encounter_id' => $user['encounter_id'],
                    'transfers' => [[
                        'source_refid' => '0x0002F25F',
                        'recipient_refid' => '0x0002F25E',
                        'itemid' => 'fallout4.esm:00023736',
                        'count' => 1,
                    ]],
                ], JSON_THROW_ON_ERROR);
            }

            return '{"thought":"Quiet day."}';
        };

        $makeWorker = function () use ($rpc, $completion, &$consent): BglLifeWorker {
            return new BglLifeWorker(
                life: new BglInnerLife(static fn (): string => '{"thought":"Away thought."}'),
                encounterRpc: $rpc,
                encounterCompletion: $completion,
                gamesProvider: static fn (): array => [[self::SESSION, self::PT]],
                pauseChecker: static fn (): bool => false,
                consentReader: static function (string $pt, string $formId, string $npcName = '') use (&$consent): array {
                    self::assertNotSame('', $npcName, "readConsent must pass non-empty npcName for {$formId} so unbound NPCs resolve.");

                    return $consent[$formId] ?? ['participate' => false, 'initiate' => false, 'lethal' => false, 'loot' => false];
                },
                autoActionsReader: static fn (): bool => true,
            );
        };

        // Pass 1: Nearby confrontation check -> observes pair, chooses attack_npc, resolves, re-observes exact pair, reserves.
        $w1 = $makeWorker();
        $runUnit = new \ReflectionMethod($w1, 'runUnit');
        self::assertSame(1, $runUnit->invoke($w1, $this->db));
        self::assertCount(2, $observeRequestIds, 'Must observe initially and re-observe exact 2-actor pair before reserving.');

        $reserved = BglCombatEncounter::nextResumable(null, self::PT, self::SESSION);
        self::assertNotNull($reserved);
        self::assertSame(BglCombatEncounterDao::STATE_RESERVED, $reserved['state']);
        self::assertSame($observeRequestIds[1], $reserved['outcome_operation_id'], 'outcome_operation_id must bind deterministically to final observation_id.');
        $byForm = array_column($reserved['participants'], null, 'npc_form_id');
        self::assertSame('incapacitated', $byForm['0x0002F25F']['intended_outcome'], 'Unauthorized dead must be downgraded to incapacitated.');

        // Verify normal away tasks (diary/letter) were skipped on the nearby slot (only thought stored).
        $kinds = Database::getEntityManager()->getConnection()->fetchAllAssociative('SELECT kind FROM public.core_bgl_entry WHERE playthrough_id = ?', [self::PT]);
        self::assertSame([['kind' => 'thought']], $kinds);

        // Pass 2: Resumes reserved encounter BEFORE any new inner-life work and applies both outcomes.
        $w2 = $makeWorker();
        self::assertSame(1, $runUnit->invoke($w2, $this->db));
        $applied = BglCombatEncounter::findByKey(null, self::PT, $reserved['encounter_key']);
        self::assertSame(BglCombatEncounterDao::STATE_APPLIED, $applied['state']);
        self::assertSame('available', $applied['loot_status']);

        // Pass 3: Resumes applied encounter -> proposes & reserves loot.
        $w3 = $makeWorker();
        self::assertSame(1, $runUnit->invoke($w3, $this->db));
        $lootPending = BglCombatEncounter::findByKey(null, self::PT, $reserved['encounter_key']);
        self::assertSame(BglCombatEncounterDao::STATE_LOOT_PENDING, $lootPending['state']);

        // Pass 4: Resumes loot_pending -> dispatches bgl.encounter.loot -> complete!
        $w4 = $makeWorker();
        self::assertSame(1, $runUnit->invoke($w4, $this->db));
        $complete = BglCombatEncounter::findByKey(null, self::PT, $reserved['encounter_key']);
        self::assertSame(BglCombatEncounterDao::STATE_COMPLETE, $complete['state']);
        self::assertSame('complete', $complete['loot_status']);
        self::assertNull(BglCombatEncounter::nextResumable(null, self::PT, self::SESSION));
    }

    public function testRevokedConsentPassesAllowedFalseOnResumeDispatch(): void
    {
        $this->seedLoadedPair();
        $load = ['session_id' => self::SESSION, 'generation' => 1, 'sequence' => 12, 'gamets' => self::GAMETS];
        $obsId = '22222222-3333-4444-8555-666666666666';
        $res = BglCombatEncounter::reserveOutcome(
            null, self::PT, $load, '0x0002F25E', '0x0002F25F', 'victory', 'aggressor',
            [
                ['npc_form_id' => '0x0002F25E', 'npc_plugin' => 'Fallout4.esm', 'npc_name' => 'Piper', 'side' => 'aggressor', 'intended_outcome' => 'minor_wound'],
                ['npc_form_id' => '0x0002F25F', 'npc_plugin' => 'Fallout4.esm', 'npc_name' => 'MacCready', 'side' => 'defender', 'intended_outcome' => 'incapacitated'],
            ],
            $obsId
        );
        self::assertSame(BglCombatEncounterDao::ACCEPTED, $res['outcome']);

        $allowedFlags = [];
        $worker = new BglLifeWorker(
            encounterRpc: static function (string $session, string $method, array $params) use (&$allowedFlags): array {
                $allowedFlags[] = $params['allowed'];

                return [
                    'playthrough_id' => $params['playthrough_id'],
                    'session_id' => $params['session_id'],
                    'operation_id' => $params['operation_id'],
                    'observation_id' => $params['observation_id'],
                    'gamets' => self::GAMETS + 100,
                    'actor' => $params['actor'],
                    'other' => $params['other'],
                    'intended_outcome' => $params['outcome'],
                    'applied_outcome' => $params['outcome'],
                    'status' => 'refused',
                    'downgraded' => false,
                    'repeat' => false,
                    'mutated' => false,
                    'dead' => false,
                    'reason' => 'not_allowed',
                ];
            },
            gamesProvider: static fn (): array => [[self::SESSION, self::PT]],
            pauseChecker: static fn (): bool => false,
            // Consent revoked before dispatch!
            consentReader: static fn (): array => ['participate' => false, 'initiate' => false, 'lethal' => false, 'loot' => false],
            autoActionsReader: static fn (): bool => true,
        );

        $runUnit = new \ReflectionMethod($worker, 'runUnit');
        self::assertSame(1, $runUnit->invoke($worker, $this->db));
        self::assertSame([false], $allowedFlags, 'Revoked consent must pass allowed=false to bgl.encounter.apply.');

        $after = BglCombatEncounter::findByKey(null, self::PT, $res['encounter']['encounter_key']);
        self::assertSame(BglCombatEncounterDao::STATE_ABANDONED, $after['state']);
    }
}
