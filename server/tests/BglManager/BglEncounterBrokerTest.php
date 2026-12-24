<?php

declare(strict_types=1);

namespace Synth\Tests\BglManager;

use PHPUnit\Framework\TestCase;
use Synth\Managers\BglManager\BglEncounterBroker;
use Synth\Managers\GameRpc\GameCallFailedException;
use Synth\Managers\GameRpc\GameRpcMethods;
use Synth\Managers\GameRpc\GameTimeoutException;

final class BglEncounterBrokerTest extends TestCase
{
    private const PT = 'pt-broker-01';
    private const SESSION = 'sess-broker-01';
    private const GAMETS = 50_000_000;
    private const OP_ID = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
    private const LOOT_OP = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';

    /** @return list<array{plugin: string, refid: string, rid: string}> */
    private static function roster(): array
    {
        return [
            ['plugin' => 'Fallout4.esm', 'refid' => '0002F25E', 'rid' => '0x0002F25E'],
            ['plugin' => 'Fallout4.esm', 'refid' => '0002F25F', 'rid' => '0x0002F25F'],
        ];
    }

    /** @return array{playthrough_id: string, session_id: string, gamets: int} */
    private static function scope(int $gamets = self::GAMETS): array
    {
        return ['playthrough_id' => self::PT, 'session_id' => self::SESSION, 'gamets' => $gamets];
    }

    public function testObserveValidatesProtocolContractAndSixHourFalloutClock(): void
    {
        $captured = [];
        $broker = new BglEncounterBroker(
            static function (string $method, array $params, int $timeoutMs) use (&$captured): array {
                $captured = ['method' => $method, 'params' => $params, 'timeout' => $timeoutMs];
                self::assertNotNull(GameRpcMethods::cleanParams($method, $params));

                return [
                    'playthrough_id' => $params['playthrough_id'],
                    'session_id' => $params['session_id'],
                    'request_id' => $params['request_id'],
                    'gamets' => self::GAMETS + BglEncounterBroker::MAX_CLOCK_ADVANCE_GAMETS,
                    'actors' => [
                        [
                            'plugin' => 'Fallout4.esm', 'refid' => '0002F25E', 'status' => 'observed',
                            'rid' => '0x0002F25E', 'is_dead' => false, 'is_essential' => false,
                            'is_protected' => false, 'in_party' => false, 'anchor_distance' => 0.0,
                            'health' => ['current' => 110, 'maximum' => 120],
                            'inventory' => ['caps' => 80, 'truncated' => false, 'items' => []],
                            'equipment' => [],
                        ],
                        [
                            'plugin' => 'Fallout4.esm', 'refid' => '0002F25F', 'status' => 'observed',
                            'rid' => '0x0002F25F', 'is_dead' => false, 'is_essential' => false,
                            'is_protected' => false, 'in_party' => false, 'anchor_distance' => 240.0,
                            'health' => ['current' => 95, 'maximum' => 100],
                            'inventory' => [
                                'caps' => 15, 'truncated' => false,
                                'items' => [
                                    ['plugin' => 'Fallout4.esm', 'base_id' => '00023736', 'name' => 'Stimpak', 'count' => 2, 'equipped' => false, 'is_quest_item' => false],
                                ],
                            ],
                            'equipment' => [],
                        ],
                    ],
                ];
            },
            static fn (): array => self::scope(),
            static fn (): array => self::roster(),
        );

        $sample = $broker->observe(self::PT, self::SESSION);
        self::assertSame(BglEncounterBroker::ACCEPTED, $sample['state']);
        self::assertSame(GameRpcMethods::BGL_ENCOUNTER_OBSERVE, $captured['method']);
        self::assertSame(self::GAMETS, $sample['gamets']);
        self::assertSame(self::GAMETS + 2_500_000, $sample['observed_gamets']);
        self::assertCount(2, $sample['actors']);
        self::assertSame('0x0002F25E', $sample['actors'][0]['rid']);
    }

    public function testObserveRejectsClockBeyondSixHoursSwappedOrderAndUnsupportedRpc(): void
    {
        $futureBroker = new BglEncounterBroker(
            static fn (string $m, array $p): array => [
                'playthrough_id' => $p['playthrough_id'], 'session_id' => $p['session_id'],
                'request_id' => $p['request_id'], 'gamets' => self::GAMETS + 2_500_001, 'actors' => [],
            ],
            static fn (): array => self::scope(),
            static fn (): array => self::roster(),
        );
        self::assertSame(BglEncounterBroker::FUTURE_CLOCK, $futureBroker->observe(self::PT, self::SESSION)['reason']);

        $swappedBroker = new BglEncounterBroker(
            static fn (string $m, array $p): array => [
                'playthrough_id' => $p['playthrough_id'], 'session_id' => $p['session_id'],
                'request_id' => $p['request_id'], 'gamets' => self::GAMETS,
                'actors' => [
                    ['plugin' => 'Fallout4.esm', 'refid' => '0002F25F', 'status' => 'missing', 'reason' => 'not_found'],
                    ['plugin' => 'Fallout4.esm', 'refid' => '0002F25E', 'status' => 'missing', 'reason' => 'not_found'],
                ],
            ],
            static fn (): array => self::scope(),
            static fn (): array => self::roster(),
        );
        self::assertSame(BglEncounterBroker::SWAPPED, $swappedBroker->observe(self::PT, self::SESSION)['reason']);

        $vrBroker = new BglEncounterBroker(
            static function (): array {
                throw new GameCallFailedException('method_unavailable');
            },
            static fn (): array => self::scope(),
            static fn (): array => self::roster(),
        );
        self::assertSame(BglEncounterBroker::UNSUPPORTED, $vrBroker->observe(self::PT, self::SESSION)['reason']);

        $timeoutBroker = new BglEncounterBroker(
            static function (): array {
                throw new GameTimeoutException('timed out');
            },
            static fn (): array => self::scope(),
            static fn (): array => self::roster(),
        );
        self::assertSame(BglEncounterBroker::TIMEOUT, $timeoutBroker->observe(self::PT, self::SESSION)['reason']);
    }

    public function testApplyEnforcesExactObservationIdAllowedFlagAndDowngrade(): void
    {
        $sentParams = null;
        $broker = new BglEncounterBroker(
            static function (string $method, array $params) use (&$sentParams): array {
                $sentParams = $params;
                self::assertSame(GameRpcMethods::BGL_ENCOUNTER_APPLY, $method);
                self::assertNotNull(GameRpcMethods::cleanParams($method, $params));

                return [
                    'playthrough_id' => $params['playthrough_id'],
                    'session_id' => $params['session_id'],
                    'operation_id' => $params['operation_id'],
                    'observation_id' => $params['observation_id'],
                    'gamets' => self::GAMETS + 100,
                    'actor' => $params['actor'],
                    'other' => $params['other'],
                    'intended_outcome' => 'dead',
                    'applied_outcome' => 'incapacitated',
                    'status' => 'applied',
                    'downgraded' => true,
                    'repeat' => false,
                    'mutated' => true,
                    'dead' => false,
                    'reason' => null,
                ];
            },
            static fn (): array => self::scope(),
            static fn (): array => self::roster(),
        );

        $res = $broker->apply(self::PT, self::SESSION, self::OP_ID, '0x0002F25F', 'dead', false);
        self::assertSame(BglEncounterBroker::ACCEPTED, $res['state']);
        self::assertFalse($sentParams['allowed'], 'Revoked consent must send allowed=false for receipt retrieval only.');
        self::assertSame(self::OP_ID, $sentParams['observation_id']);
        self::assertTrue($res['receipt']['downgraded']);

        // Mismatched observation_id in reply must be rejected as invalid_reply.
        $spoofed = new BglEncounterBroker(
            static fn (string $m, array $p): array => [
                'playthrough_id' => $p['playthrough_id'], 'session_id' => $p['session_id'],
                'operation_id' => $p['operation_id'], 'observation_id' => '99999999-9999-4999-8999-999999999999',
                'gamets' => self::GAMETS + 100, 'actor' => $p['actor'], 'other' => $p['other'],
                'intended_outcome' => 'minor_wound', 'applied_outcome' => 'minor_wound', 'status' => 'applied',
                'downgraded' => false, 'repeat' => false, 'mutated' => true, 'dead' => false, 'reason' => null,
            ],
            static fn (): array => self::scope(),
            static fn (): array => self::roster(),
        );
        self::assertSame(BglEncounterBroker::INVALID_REPLY, $spoofed->apply(self::PT, self::SESSION, self::OP_ID, '0x0002F25E', 'minor_wound', true)['reason']);
    }

    public function testTransferLootVerifiesCountWitnessesAndAcceptsUnknown(): void
    {
        $validBroker = new BglEncounterBroker(
            static function (string $method, array $params): array {
                self::assertSame(GameRpcMethods::BGL_ENCOUNTER_LOOT, $method);
                self::assertNotNull(GameRpcMethods::cleanParams($method, $params));

                return [
                    'playthrough_id' => $params['playthrough_id'],
                    'session_id' => $params['session_id'],
                    'operation_id' => $params['operation_id'],
                    'observation_id' => $params['observation_id'],
                    'gamets' => self::GAMETS + 200,
                    'source' => $params['source'],
                    'recipient' => $params['recipient'],
                    'item' => $params['item'],
                    'requested_count' => 2,
                    'applied_count' => 2,
                    'status' => 'applied',
                    'repeat' => false,
                    'source_count' => ['before' => 3, 'after' => 1],
                    'recipient_count' => ['before' => 0, 'after' => 2],
                    'reason' => null,
                ];
            },
            static fn (): array => self::scope(),
            static fn (): array => self::roster(),
        );
        $ok = $validBroker->transferLoot(self::PT, self::SESSION, self::LOOT_OP, '0x0002F25F', '0x0002F25E', 'Fallout4.esm', '00023736', 2, self::OP_ID, true);
        self::assertSame(BglEncounterBroker::ACCEPTED, $ok['state']);
        self::assertSame(2, $ok['receipt']['applied_count']);

        // Mismatched witness delta (source lost 1 instead of 2) must be rejected.
        $badWitness = new BglEncounterBroker(
            static fn (string $m, array $p): array => [
                'playthrough_id' => $p['playthrough_id'], 'session_id' => $p['session_id'],
                'operation_id' => $p['operation_id'], 'observation_id' => $p['observation_id'],
                'gamets' => self::GAMETS + 200, 'source' => $p['source'], 'recipient' => $p['recipient'],
                'item' => $p['item'], 'requested_count' => 2, 'applied_count' => 2, 'status' => 'applied',
                'repeat' => false, 'source_count' => ['before' => 3, 'after' => 2],
                'recipient_count' => ['before' => 0, 'after' => 2], 'reason' => null,
            ],
            static fn (): array => self::scope(),
            static fn (): array => self::roster(),
        );
        self::assertSame(
            BglEncounterBroker::INVALID_REPLY,
            $badWitness->transferLoot(self::PT, self::SESSION, self::LOOT_OP, '0x0002F25F', '0x0002F25E', 'Fallout4.esm', '00023736', 2, self::OP_ID, true)['reason']
        );

        // Unknown receipt with applied_count=null is accepted so the ledger permanently stops loot.
        $unknownBroker = new BglEncounterBroker(
            static fn (string $m, array $p): array => [
                'playthrough_id' => $p['playthrough_id'], 'session_id' => $p['session_id'],
                'operation_id' => $p['operation_id'], 'observation_id' => $p['observation_id'],
                'gamets' => self::GAMETS + 200, 'source' => $p['source'], 'recipient' => $p['recipient'],
                'item' => $p['item'], 'requested_count' => 2, 'applied_count' => null, 'status' => 'unknown',
                'repeat' => false, 'source_count' => ['before' => 3, 'after' => null],
                'recipient_count' => ['before' => 0, 'after' => null], 'reason' => 'interrupted',
            ],
            static fn (): array => self::scope(),
            static fn (): array => self::roster(),
        );
        $unk = $unknownBroker->transferLoot(self::PT, self::SESSION, self::LOOT_OP, '0x0002F25F', '0x0002F25E', 'Fallout4.esm', '00023736', 2, self::OP_ID, true);
        self::assertSame(BglEncounterBroker::ACCEPTED, $unk['state']);
        self::assertSame('unknown', $unk['receipt']['status']);
    }

    public function testLocalRefOfMasksLightSlotForEslEspAndEsmPlugins(): void
    {
        self::assertSame('0002F25E', BglEncounterBroker::localRefOf('0x0002F25E', 'Fallout4.esm'));
        self::assertSame('00012345', BglEncounterBroker::localRefOf('0x05012345', 'FullMod.esp'));
        self::assertSame('00000345', BglEncounterBroker::localRefOf('0xFE012345', 'LightMod.esl'));
        self::assertSame('00000345', BglEncounterBroker::localRefOf('0xFE012345', 'LightFlaggedMod.esp'));
        self::assertSame('00000345', BglEncounterBroker::localRefOf('0xFE012345', 'LightFlaggedMaster.esm'));
    }
}
