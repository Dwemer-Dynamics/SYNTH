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

    public function testRecipeAndGameRpcMethodsValidateOptionalLocationDestinationAndBackground(): void
    {
        $catalog = CharacterCreator::catalog();
        $firstFace = (string) array_key_first($catalog['faces']);

        // Curated slugs, Fallout4.esm 00XXXXXX baseids, nulls, and booleans are accepted.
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

        // GameRpcMethods::cleanParams accepts 8-key legacy and 11-key extended character.spawn payloads.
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
            'background' => true,
        ];
        self::assertSame($withRefs, GameRpcMethods::cleanParams(GameRpcMethods::CHARACTER_SPAWN, $withRefs));

        $withSlugs = $base + [
            'location' => 'sanctuary_hills',
            'destination' => null,
            'background' => false,
        ];
        self::assertSame($withSlugs, GameRpcMethods::cleanParams(GameRpcMethods::CHARACTER_SPAWN, $withSlugs));

        // Reject malformed location/destination/background and extra keys.
        self::assertNull(GameRpcMethods::cleanParams(GameRpcMethods::CHARACTER_SPAWN, $base + ['location' => ['plugin' => 'Fallout4.esm', 'baseid' => '00000000']]));
        self::assertNull(GameRpcMethods::cleanParams(GameRpcMethods::CHARACTER_SPAWN, $base + ['location' => ['plugin' => '../bad.esm', 'baseid' => '00002CEF']]));
        self::assertNull(GameRpcMethods::cleanParams(GameRpcMethods::CHARACTER_SPAWN, $base + ['destination' => 'Invalid Name']));
        self::assertNull(GameRpcMethods::cleanParams(GameRpcMethods::CHARACTER_SPAWN, $base + ['background' => 'true']));
        self::assertNull(GameRpcMethods::cleanParams(GameRpcMethods::CHARACTER_SPAWN, $base + ['unknown_field' => 1]));
    }

    public function testSpawnResolvesCoreLocationsEmitsFieldsAndRespectsBglEnabledGate(): void
    {
        $conn = Database::getEntityManager()->getConnection();
        $sessionId = 'sess-creator-fields-1';
        $playthroughId = 'pt-creator-fields-1';
        $this->seedLoadedSession($sessionId, $playthroughId);

        // Seed Fallout4.esm core_location entries so both slugs and 00XXXXXX baseids resolve to {plugin, baseid}.
        $conn->executeStatement(
            "INSERT INTO public.core_location (kind, plugin, baseid, name, editor_id)
             VALUES ('game', 'fallout4.esm', ?, 'Sanctuary Hills', 'SanctuaryLocation'),
                    ('game', 'fallout4.esm', ?, 'Diamond City', 'DiamondCityLocation')",
            [0x00002B8A, 0x00002CEF]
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

        // 1. BGL_ENABLED = false + background = true: sends resolved {plugin, baseid} + background=true,
        //    records metadata.settings['bgl.enabled']=true, and does NOT enroll in core_bgl_enrollment.
        ConfigManager::shared()->set('general', 'BGL_ENABLED', false);
        self::assertFalse(BglRoster::enabled());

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
        self::assertTrue($spawn1['confirmed']);

        $spawnCall1 = end($calls);
        self::assertSame(GameRpcMethods::CHARACTER_SPAWN, $spawnCall1['method']);
        self::assertSame(['plugin' => 'Fallout4.esm', 'baseid' => '00002B8A'], $spawnCall1['params']['location']);
        self::assertSame(['plugin' => 'Fallout4.esm', 'baseid' => '00002CEF'], $spawnCall1['params']['destination']);
        self::assertTrue($spawnCall1['params']['background']);

        $meta1 = json_decode((string) $conn->fetchOne('SELECT metadata FROM public.core_npc WHERE id = ?', [$c1['id']]), true, 8, JSON_THROW_ON_ERROR);
        self::assertTrue($meta1['settings']['bgl.enabled'] ?? null);
        self::assertSame(0, BglEnrollment::enrolledCount(null, $playthroughId));

        // 2. BGL_ENABLED = true + background = true: records metadata AND auto-enrolls on the BGL roster.
        ConfigManager::shared()->set('general', 'BGL_ENABLED', true);
        self::assertTrue(BglRoster::enabled());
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
                    'destination' => null,
                    'background' => true,
                    'items' => [],
                ],
            ],
        ]));
        $spawn2 = $creator->handle($req('spawn', ['id' => $c2['id'], 'revision' => $c2['revision'], 'name' => 'Harlan Brooks']));
        self::assertTrue($spawn2['confirmed']);

        $spawnCall2 = end($calls);
        self::assertSame(['plugin' => 'Fallout4.esm', 'baseid' => '00002CEF'], $spawnCall2['params']['location']);
        self::assertNull($spawnCall2['params']['destination']);
        self::assertTrue($spawnCall2['params']['background']);

        $roster = BglEnrollment::roster(null, $playthroughId, false, 10);
        self::assertCount(1, $roster);
        self::assertSame('0xFF002102', $roster[0]['npc_form_id']);
        self::assertSame('SYNTH.esp', $roster[0]['npc_plugin']);
        self::assertSame('Harlan Brooks', $roster[0]['npc_name']);
        self::assertSame('enrolled', $roster[0]['state']);

        // Retry spawn after player removes NPC from BGL roster must NOT re-enroll it.
        self::assertTrue(BglRoster::remove($playthroughId, '0xFF002102', 'SYNTH.esp'));
        self::assertSame(0, BglEnrollment::enrolledCount(null, $playthroughId));
        $creator->handle($req('spawn', ['id' => $c2['id'], 'revision' => $spawn2['revision'], 'name' => 'Harlan Brooks']));
        self::assertSame(0, BglEnrollment::enrolledCount(null, $playthroughId));

        // 3. BGL_ENABLED = true + background = false: records bgl.enabled=false and does NOT enroll.
        $nextRid = '0xFF002103';
        $c3 = $creator->handle($req('create', [
            'name' => 'Sable Vance',
            'document' => [
                'export_version' => '1.0',
                'npc_name' => 'Sable Vance',
                'creation' => [
                    'face' => $firstFace,
                    'disposition' => 'neutral',
                    'protection' => 'normal',
                    'outfit' => null,
                    'location' => null,
                    'destination' => null,
                    'background' => false,
                    'items' => [],
                ],
            ],
        ]));
        $creator->handle($req('spawn', ['id' => $c3['id'], 'revision' => $c3['revision'], 'name' => 'Sable Vance']));
        $meta3 = json_decode((string) $conn->fetchOne('SELECT metadata FROM public.core_npc WHERE id = ?', [$c3['id']]), true, 8, JSON_THROW_ON_ERROR);
        self::assertFalse($meta3['settings']['bgl.enabled'] ?? null);
        self::assertSame(0, BglEnrollment::enrolledCount(null, $playthroughId));

        // 4. Unknown 00XXXXXX baseid missing from core_location is refused before reserving placement.
        $c4 = $creator->handle($req('create', [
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
            $creator->handle($req('spawn', ['id' => $c4['id'], 'revision' => $c4['revision'], 'name' => 'Orson Hale']));
            self::fail('Expected DomainException for unavailable location marker.');
        } catch (\DomainException $e) {
            self::assertStringContainsString('Location unavailable', $e->getMessage());
        }
        // Placement must remain unlocked and no character.spawn RPC was sent.
        $state4 = $creator->handle($req('state', ['id' => $c4['id']]));
        self::assertFalse($state4['locked']);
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
