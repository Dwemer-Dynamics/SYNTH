<?php

declare(strict_types=1);

require_once __DIR__ . '/Fixtures/DatabaseTestCase.php';

use Synth\Core\DbManager\Database;
use Synth\Core\Entities\System\BglEnrollment;
use Synth\Managers\BglManager\BglRoster;
use Synth\Managers\CharacterManager\CharacterCreator;
use Synth\Managers\ConfigManager\ConfigManager;
use Synth\Managers\GameRpc\GameRpcClient;
use Synth\Managers\GameRpc\GameRpcMethods;

final class CharacterCreatorFieldsTest extends DatabaseTestCase
{
    public function setUp(): void
    {
        parent::setUp();
        $db = new class extends \sql {
            private bool $inTx = false;

            public function isTransactionIdle(): bool
            {
                return !$this->inTx;
            }

            public function withManagementTransaction(callable $work): mixed
            {
                $this->execQuery('BEGIN');
                $this->inTx = true;
                try {
                    $result = $work();
                    $this->execQuery('COMMIT');

                    return $result;
                } catch (\Throwable $error) {
                    $this->execQuery('ROLLBACK');
                    throw $error;
                } finally {
                    $this->inTx = false;
                }
            }
        };
        \Synth\Bootstrap::set('db', $db);
        Database::reset();
        Database::boot($db);
        ConfigManager::reset();
    }

    public function tearDown(): void
    {
        Database::reset();
        ConfigManager::reset();
        parent::tearDown();
    }

    public function testRecipeAndGameRpcMethodsValidateExactWireLocationsAndRejectSlugsOrBackground(): void
    {
        $catalog = CharacterCreator::catalog();
        $firstFace = (string) array_key_first($catalog['faces']);

        // Curated slugs, Fallout4.esm 00XXXXXX baseids, nulls, and booleans are accepted in saved recipes.
        $bySlug = CharacterCreator::recipe([
            'face' => $firstFace,
            'disposition' => 'friendly',
            'protection' => 'normal',
            'outfit' => null,
            'location' => 'sanctuary_hills',
            'destination' => 'diamond_city',
            'background' => true,
            'items' => [],
        ], $catalog);
        self::assertSame('sanctuary_hills', $bySlug['location']);
        self::assertSame('diamond_city', $bySlug['destination']);
        self::assertTrue($bySlug['background']);

        $byBaseId = CharacterCreator::recipe([
            'face' => $firstFace,
            'disposition' => 'neutral',
            'protection' => 'essential',
            'outfit' => null,
            'location' => '00002CEF',
            'destination' => '0000395C',
            'background' => false,
            'items' => [],
        ], $catalog);
        self::assertSame('00002CEF', $byBaseId['location']);
        self::assertSame('0000395C', $byBaseId['destination']);
        self::assertFalse($byBaseId['background']);

        // Reject invalid location baseid (zero), unknown slug, and non-bool background.
        foreach ([
            ['location' => '00000000'],
            ['location' => 'unknown_place_xyz'],
            ['destination' => '01002CEF'],
            ['background' => 'yes'],
            ['background' => 1],
        ] as $override) {
            try {
                CharacterCreator::recipe($override + [
                    'face' => $firstFace,
                    'disposition' => 'neutral',
                    'protection' => 'normal',
                    'outfit' => null,
                    'items' => [],
                ], $catalog);
                self::fail('Expected DomainException for invalid recipe override: ' . json_encode($override));
            } catch (\DomainException) {
                self::assertTrue(true);
            }
        }

        // GameRpcMethods::cleanParams accepts 8-key legacy and 10-key {plugin, baseid}/null character.spawn payloads.
        $base = [
            'playthrough_id' => 'pt-fields-1',
            'session_id' => 'sess-fields-1',
            'request_id' => '3f2a9c1e-5b7d-4e8f-9a10-2b3c4d5e6f70',
            'creation_key' => '8d1e2f30-4a5b-4c6d-8e7f-90a1b2c3d4e5',
            'name' => 'Mags Kowalski',
            'allow_new' => true,
            'character' => [
                'face' => '18B5F7',
                'race' => 'human',
                'sex' => 'female',
                'protection' => 'normal',
                'disposition' => 'friendly',
            ],
            'items' => [],
        ];
        self::assertSame($base, GameRpcMethods::cleanParams(GameRpcMethods::CHARACTER_SPAWN, $base));

        $withRefs = $base + [
            'location' => ['plugin' => 'Fallout4.esm', 'baseid' => '00002CEF'],
            'destination' => ['plugin' => 'Fallout4.esm', 'baseid' => '0000395C'],
        ];
        self::assertSame($withRefs, GameRpcMethods::cleanParams(GameRpcMethods::CHARACTER_SPAWN, $withRefs));

        $withNulls = $base + [
            'location' => null,
            'destination' => null,
        ];
        self::assertSame($withNulls, GameRpcMethods::cleanParams(GameRpcMethods::CHARACTER_SPAWN, $withNulls));

        // Reject wire string slugs, background on the wire, malformed location/destination, and extra keys.
        self::assertNull(GameRpcMethods::cleanParams(GameRpcMethods::CHARACTER_SPAWN, $base + ['location' => 'sanctuary_hills']));
        self::assertNull(GameRpcMethods::cleanParams(GameRpcMethods::CHARACTER_SPAWN, $base + ['destination' => 'diamond_city']));
        self::assertNull(GameRpcMethods::cleanParams(GameRpcMethods::CHARACTER_SPAWN, $base + ['background' => true]));
        self::assertNull(GameRpcMethods::cleanParams(GameRpcMethods::CHARACTER_SPAWN, $base + ['background' => false]));
        self::assertNull(GameRpcMethods::cleanParams(GameRpcMethods::CHARACTER_SPAWN, $base + ['location' => ['plugin' => 'Fallout4.esm', 'baseid' => '00000000']]));
        self::assertNull(GameRpcMethods::cleanParams(GameRpcMethods::CHARACTER_SPAWN, $base + ['location' => ['plugin' => 'SYNTH.esp', 'baseid' => '00002CEF']]));
        self::assertNull(GameRpcMethods::cleanParams(GameRpcMethods::CHARACTER_SPAWN, $base + ['unknown_field' => 1]));
    }

    public function testSpawnResolvesExactBaseIdsOmitsBackgroundAndReports0xFfBglHonestly(): void
    {
        $conn = Database::getEntityManager()->getConnection();
        $sessionId = 'sess-creator-fields-1';
        $playthroughId = 'pt-creator-fields-1';
        $this->seedLoadedSession($sessionId, $playthroughId);

        // Seed Fallout4.esm core_location entries for arbitrary 00XXXXXX ID verification.
        $conn->executeStatement(
            "INSERT INTO public.core_location (kind, plugin, baseid, name, editor_id)
             VALUES ('game', 'fallout4.esm', ?, 'Sanctuary Hills', 'SanctuaryHillsLocation'),
                    ('game', 'fallout4.esm', ?, 'Diamond City', 'DiamondCityLocation'),
                    ('game', 'fallout4.esm', ?, 'Dugout Inn', 'DiamondCityDugoutInnLocation')",
            [0x0001F228, 0x00002CEF, 0x0000395C]
        );

        $calls = [];
        $nextRid = '0xFF002101';
        $fakeRpc = new class ($calls, $nextRid) implements GameRpcClient {
            /** @param array<int, array{method: string, params: array<string, mixed>}> $calls */
            public function __construct(public array &$calls, public string &$rid)
            {
            }

            public function call(string $method, array $params = [], int $timeoutMs = 3000): array
            {
                $this->calls[] = ['method' => $method, 'params' => $params];
                if ($method === GameRpcMethods::SESSION_INFO) {
                    return ['methods' => [GameRpcMethods::PING, GameRpcMethods::SESSION_INFO, GameRpcMethods::CHARACTER_SPAWN]];
                }
                if ($method === GameRpcMethods::CHARACTER_SPAWN) {
                    return [
                        'request_id' => $params['request_id'],
                        'creation_key' => $params['creation_key'],
                        'playthrough_id' => $params['playthrough_id'],
                        'session_id' => $params['session_id'],
                        'rid' => $this->rid,
                        'runtime_actor_id' => '11111111-2222-4333-8444-5555' . strtolower(substr($this->rid, 2)),
                        'complete' => true,
                        'repeated' => false,
                    ];
                }
                throw new \RuntimeException('Unexpected RPC method: ' . $method);
            }
        };

        $creator = new CharacterCreator(
            static fn (): array => ['playthrough_id' => $playthroughId, 'session_id' => $sessionId],
            static fn (string $session): GameRpcClient => $fakeRpc,
            static fn (array $messages): string => '{}'
        );

        $req = static fn (string $op, array $payload = []): array => [
            'type' => 'character.creator',
            'playthrough_id' => $playthroughId,
            'session_id' => $sessionId,
            'request_id' => sprintf(
                '%08x-%04x-4%03x-%04x-%012x',
                random_int(0, 0xffffffff),
                random_int(0, 0xffff),
                random_int(0, 0x0fff),
                random_int(0x8000, 0xbfff),
                random_int(0, 0xffffffffffff)
            ),
            'operation' => $op,
            'payload' => $payload,
        ];

        $firstFace = (string) array_key_first(CharacterCreator::catalog()['faces']);

        // 1. Curated UI slugs resolve server-side to exact verified Fallout4.esm BGSLocation baseids
        //    (sanctuary_hills -> 0001F228 SanctuaryHillsLocation, diamond_city -> 00002CEF DiamondCityLocation).
        //    Even with BGL_ENABLED = true and background = true, 0xFF actor is NOT enrolled in core_bgl_enrollment,
        //    metadata.settings['bgl.enabled'] is NOT written, `background` is NOT sent on the RPC wire,
        //    and the response reports background_unsupported=true with an honest note.
        ConfigManager::shared()->set('general', 'BGL_ENABLED', true);
        self::assertTrue(BglRoster::enabled());

        $c1 = $creator->handle($req('create', [
            'name' => 'Wren Mercer',
            'document' => [
                'export_version' => '1.0',
                'npc_name' => 'Wren Mercer',
                'creation' => [
                    'face' => $firstFace,
                    'disposition' => 'friendly',
                    'protection' => 'normal',
                    'outfit' => null,
                    'location' => 'sanctuary_hills',
                    'destination' => 'diamond_city',
                    'background' => true,
                    'items' => [],
                ],
            ],
        ]));
        $spawn1 = $creator->handle($req('spawn', ['id' => $c1['id'], 'revision' => $c1['revision'], 'name' => 'Wren Mercer']));
        self::assertFalse($spawn1['confirmed']);
        $conn->executeStatement(
            "INSERT INTO public.core_npc_runtime_actor (playthrough_id, runtime_actor_id, character_id, last_form_id, name, base_plugin, base_local_id)
             VALUES (?, '11111111-2222-4333-8444-5555ff002101', ?, 'FF002101', 'Wren Mercer', 'synth.esp', '000d00')",
            [$playthroughId, $c1['id']]
        );
        self::assertTrue($creator->handle($req('state', ['id' => $c1['id']]))['confirmed']);
        self::assertTrue($spawn1['background_unsupported']);
        self::assertIsString($spawn1['background_note']);
        self::assertStringContainsString('Background Life is unavailable', $spawn1['background_note']);

        $spawnCall1 = end($calls);
        self::assertSame(GameRpcMethods::CHARACTER_SPAWN, $spawnCall1['method']);
        self::assertSame(['plugin' => 'Fallout4.esm', 'baseid' => '0001F228'], $spawnCall1['params']['location']);
        self::assertSame(['plugin' => 'Fallout4.esm', 'baseid' => '00002CEF'], $spawnCall1['params']['destination']);
        self::assertArrayNotHasKey('background', $spawnCall1['params']);

        $rawMeta1 = $conn->fetchOne('SELECT metadata FROM public.core_npc WHERE id = ?', [$c1['id']]);
        $meta1 = is_string($rawMeta1) ? json_decode($rawMeta1, true, 8, JSON_THROW_ON_ERROR) : [];
        self::assertArrayNotHasKey('bgl.enabled', $meta1['settings'] ?? []);
        self::assertSame(0, BglEnrollment::enrolledCount(null, $playthroughId));

        // 2. Direct 00XXXXXX baseid with background = false: sends exact {plugin, baseid} and reports background_unsupported=false.
        $nextRid = '0xFF002102';
        $c2 = $creator->handle($req('create', [
            'name' => 'Harlan Brooks',
            'document' => [
                'export_version' => '1.0',
                'npc_name' => 'Harlan Brooks',
                'creation' => [
                    'face' => $firstFace,
                    'disposition' => 'neutral',
                    'protection' => 'protected',
                    'outfit' => null,
                    'location' => '00002CEF',
                    'destination' => '0000395C',
                    'background' => false,
                    'items' => [],
                ],
            ],
        ]));
        $spawn2 = $creator->handle($req('spawn', ['id' => $c2['id'], 'revision' => $c2['revision'], 'name' => 'Harlan Brooks']));
        self::assertFalse($spawn2['confirmed']);
        self::assertFalse($spawn2['background_unsupported']);
        self::assertNull($spawn2['background_note']);

        $spawnCall2 = end($calls);
        self::assertSame(['plugin' => 'Fallout4.esm', 'baseid' => '00002CEF'], $spawnCall2['params']['location']);
        self::assertSame(['plugin' => 'Fallout4.esm', 'baseid' => '0000395C'], $spawnCall2['params']['destination']);
        self::assertArrayNotHasKey('background', $spawnCall2['params']);
        self::assertSame(0, BglEnrollment::enrolledCount(null, $playthroughId));

        // 3. Unknown 00XXXXXX baseid missing from core_location is refused before reserving placement.
        $c3 = $creator->handle($req('create', [
            'name' => 'Orson Hale',
            'document' => [
                'export_version' => '1.0',
                'npc_name' => 'Orson Hale',
                'creation' => [
                    'face' => $firstFace,
                    'disposition' => 'neutral',
                    'protection' => 'normal',
                    'outfit' => null,
                    'location' => '00099999',
                    'destination' => null,
                    'background' => false,
                    'items' => [],
                ],
            ],
        ]));
        $callsBefore = count($calls);
        try {
            $creator->handle($req('spawn', ['id' => $c3['id'], 'revision' => $c3['revision'], 'name' => 'Orson Hale']));
            self::fail('Expected DomainException for unavailable location marker.');
        } catch (\DomainException $e) {
            self::assertStringContainsString('Location unavailable', $e->getMessage());
        }
        // Placement must remain unlocked and no character.spawn RPC was sent.
        $state3 = $creator->handle($req('state', ['id' => $c3['id']]));
        self::assertFalse($state3['locked']);
        self::assertSame($callsBefore + 1, count($calls)); // Only SESSION_INFO ran; no CHARACTER_SPAWN.
    }

    private function seedLoadedSession(string $sessionId, string $playthroughId): void
    {
        $conn = Database::getEntityManager()->getConnection();
        $conn->executeStatement(
            "INSERT INTO public.core_runtime_session
                (session_id, playthrough_id, game, runtime_variant, client_version, runtime_version,
                 active_generation, active_turn_id, active_turn_sequence, capabilities, state)
             VALUES (?, ?, 'fo4', 'flat', '0.1.0', '1.11.240', 1, 'turn:context:1', 1, '[]'::jsonb, 'active')",
            [$sessionId, $playthroughId]
        );
    }
}
