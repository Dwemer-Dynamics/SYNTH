<?php

declare(strict_types=1);

require_once __DIR__ . '/Fixtures/DatabaseTestCase.php';

use Synth\Core\Entities\System\CharacterGenerateJob;
use Synth\Managers\ActionsManager\PlayerExchange;
use Synth\Managers\BglManager\BglMapRegistry;
use Synth\Managers\BglManager\BglMapTiles;
use Synth\Managers\BglManager\BglPageMap;
use Synth\Managers\CharacterManager\CharacterCreator;
use Synth\Managers\ConfigManager\ConfigManager;
use Synth\Managers\GameRpc\GameRpcClient;
use Synth\Managers\GameRpc\GameRpcMethods;

final class WaveP8ServerParityTest extends DatabaseTestCase
{
    /** @var resource|null */
    private $server = null;
    private string $baseUrl = '';
    private string $tmpDir = '';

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
        \Synth\Core\DbManager\Database::reset();
        \Synth\Core\DbManager\Database::boot($db);
        ConfigManager::reset();
        $this->tmpDir = sys_get_temp_dir() . '/synth-p8-parity-' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0750, true);
    }

    public function tearDown(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
            $this->server = null;
        }
        \Synth\Core\DbManager\Database::reset();
        ConfigManager::reset();
        $this->removeTree($this->tmpDir);
        parent::tearDown();
    }

    public function testPlayerExchangeAndInteractSucceedAfterCompletedTurnAndBlockInFlightTurn(): void
    {
        $owner = $this->seedLiveExchangeContext(
            'runtime:flat:14468:125931231178700:1:save:2027edf7-16c3-496e-85e6-09c39ad2ce91',
            'b96e35ac-4e62-462e-abef-85ff5ffc85a2',
            2,
            14,
            'turn:context:14',
            'complete'
        );

        $baseRequest = [
            'session_id' => $owner['session_id'],
            'playthrough_id' => $owner['playthrough_id'],
            'context_request_id' => $owner['context_request_id'],
            'generation' => $owner['generation'],
            'context_sequence' => $owner['context_sequence'],
            'opening' => 1,
            'request_id' => 1,
            'form_id' => '0x0001A4DA',
            'origin_plugin' => 'Fallout4.esm',
        ];

        // Exact live playtest failure case: active_turn_id='turn:context:14' is retained on core_runtime_session
        // after activate/trigger/context all completed. Exchange & Interact must authorize cleanly.
        $offer = PlayerExchange::read(['type' => 'exchange.offer.v1'] + $baseRequest);
        self::assertTrue($offer['authorized']);
        self::assertSame('0x0001A4DA', $offer['form_id']);

        $confirm = PlayerExchange::read(['type' => 'exchange.confirm.v1', 'request_id' => 2] + $baseRequest);
        self::assertTrue($confirm['authorized']);

        $interactOffer = PlayerExchange::read(['type' => 'interact.offer.v1', 'request_id' => 3] + $baseRequest);
        self::assertTrue($interactOffer['authorized']);

        $itemBinding = [
            'item' => '0x00023736',
            'plugin' => 'Fallout4.esm',
            'quantity' => 3,
            'stack_base' => 145206,
            'unique_id' => 1,
            'lifetime' => 101,
            'amount' => 1,
        ];
        $compare = PlayerExchange::read(['type' => 'interact.compare.v1', 'request_id' => 4] + $baseRequest + $itemBinding);
        self::assertTrue($compare['authorized']);

        $give = PlayerExchange::read(
            ['type' => 'interact.give.v1', 'request_id' => 5, 'recipient_before' => 0, 'recipient_teammate' => false]
            + $baseRequest + $itemBinding
        );
        self::assertTrue($give['authorized']);

        $receipt = PlayerExchange::read([
            'type' => 'interact.receipt.v1',
            'request_id' => 5,
            'recipient_before' => 0,
            'recipient_teammate' => false,
            'verified' => true,
            'donor_after' => 2,
            'recipient_after' => 1,
        ] + $baseRequest + $itemBinding);
        self::assertTrue($receipt['authorized']);

        // End-to-end loopback HTTP check on POST /api/v1/context/exchange returns HTTP 200.
        $this->startLoopbackServer();
        [$httpStatus, $httpBody] = $this->postJson('/api/v1/context/exchange', ['type' => 'exchange.offer.v1'] + $baseRequest);
        self::assertSame(200, $httpStatus, json_encode($httpBody));
        self::assertTrue($httpBody['authorized'] ?? false);

        // Security invariant: a genuinely in-flight turn (claimed or streaming) must still be refused with 409.
        $conn = \Synth\Core\Doctrine\EntityManagerFactory::forSharedSession(\Synth\Bootstrap::db())->getConnection();
        $conn->executeStatement(
            "INSERT INTO public.core_request_execution (session_id, generation, request_id, turn_id, event_type, request_sha256, state)
             VALUES (?, ?, 'input:2:50', 'turn:context:14', 'input_text', ?, 'streaming')",
            [$owner['session_id'], $owner['generation'], hash('sha256', 'live-stream')]
        );
        [$busyStatus] = $this->postJson('/api/v1/context/exchange', ['type' => 'exchange.offer.v1'] + $baseRequest);
        self::assertSame(409, $busyStatus);

        try {
            PlayerExchange::read(['type' => 'exchange.offer.v1'] + $baseRequest);
            self::fail('Expected DomainException while a dialogue turn is streaming.');
        } catch (\DomainException) {
            self::assertTrue(true);
        }

        // Security invariant: an orphaned active_turn_id with no execution rows fails closed.
        $conn->executeStatement(
            "UPDATE public.core_runtime_session SET active_turn_id = 'turn:orphan:99' WHERE session_id = ?",
            [$owner['session_id']]
        );
        try {
            PlayerExchange::read(['type' => 'exchange.offer.v1'] + $baseRequest);
            self::fail('Expected DomainException for orphaned active_turn_id.');
        } catch (\DomainException) {
            self::assertTrue(true);
        }

        // Restore completed turn and verify INTERACT_MAX_RANGE + INTERACT_ENABLED gates still hold.
        $conn->executeStatement(
            "DELETE FROM public.core_request_execution WHERE session_id = ? AND request_id = 'input:2:50'",
            [$owner['session_id']]
        );
        $conn->executeStatement(
            "UPDATE public.core_runtime_session SET active_turn_id = 'turn:context:14' WHERE session_id = ?",
            [$owner['session_id']]
        );

        $db = \Synth\Bootstrap::db();
        $db->upsertRowOnConflict('core_config_setting', [
            'scope' => 'general',
            'config_key' => 'INTERACT_MAX_RANGE',
            'config_value' => '100',
            'description' => 'test range',
        ], 'scope, config_key');
        \Synth\Core\DbManager\Database::reset();
        ConfigManager::reset();
        try {
            PlayerExchange::read(['type' => 'interact.offer.v1'] + $baseRequest);
            self::fail('Expected DomainException when target distance (174.6) exceeds INTERACT_MAX_RANGE (100).');
        } catch (\DomainException) {
            self::assertTrue(true);
        }
        // Exchange remains independent of INTERACT_MAX_RANGE.
        self::assertTrue(PlayerExchange::read(['type' => 'exchange.offer.v1'] + $baseRequest)['authorized']);
    }

    public function testBglMapTilesEnforcesPermissionsUnderRestrictiveUmaskAndSortsCoarseToFine(): void
    {
        $root = $this->tmpDir . '/bgl-maps';
        $fakeJpeg = static fn (string $tag): string => "\xFF\xD8\xFF\xE0" . $tag . "\xFF\xD9";
        $prevUmask = umask(0077);
        try {
            self::assertSame('stored', BglMapTiles::store('commonwealth', 4, 0, 0, '4444444444444444', $fakeJpeg('l4'), $root));
            self::assertSame('stored', BglMapTiles::store('commonwealth', 16, -32, -32, '1616161616161616', $fakeJpeg('l16'), $root));
            self::assertSame('stored', BglMapTiles::store('commonwealth', 32, -96, -96, '3232323232323232', $fakeJpeg('l32'), $root));
            self::assertSame('stored', BglMapTiles::store('commonwealth', 8, -16, -16, '8888888888888888', $fakeJpeg('l8'), $root));

            if (PHP_OS_FAMILY !== 'Windows') {
                clearstatcache();
                self::assertSame(0750, fileperms($root . '/commonwealth') & 0777);
                self::assertSame(0750, fileperms($root . '/commonwealth/terrain') & 0777);
                $l32Path = BglMapTiles::path('commonwealth', '32.-96.-96.3232323232323232.jpg', $root);
                self::assertNotNull($l32Path);
                self::assertSame(0640, fileperms($l32Path) & 0777);

                // Self-heal pre-existing 0700 directory and 0600 tile file on unchanged re-upload.
                chmod($root . '/commonwealth/terrain', 0700);
                chmod($l32Path, 0600);
                self::assertSame('unchanged', BglMapTiles::store('commonwealth', 32, -96, -96, '3232323232323232', $fakeJpeg('l32'), $root));
                clearstatcache();
                self::assertSame(0750, fileperms($root . '/commonwealth/terrain') & 0777);
                self::assertSame(0640, fileperms($l32Path) & 0777);

                // Import also enforces 0750/0640 under umask 0077.
                $src = $this->tmpDir . '/import-src';
                mkdir($src, 0700, true);
                file_put_contents($src . '/32.-73.-59.aaaaaaaaaaaaaaaa.jpg', $fakeJpeg('fh'));
                $importResult = BglMapTiles::import($src, 'far-harbor', $root);
                self::assertSame(1, $importResult['copied']);
                clearstatcache();
                self::assertSame(0750, fileperms($root . '/far-harbor/terrain') & 0777);
                $fhPath = BglMapTiles::path('far-harbor', '32.-73.-59.aaaaaaaaaaaaaaaa.jpg', $root);
                self::assertNotNull($fhPath);
                self::assertSame(0640, fileperms($fhPath) & 0777);
            }
        } finally {
            umask($prevUmask);
        }

        // Listing returns coarse-to-fine order (32 -> 16 -> 8 -> 4).
        $listed = BglMapTiles::list('commonwealth', $root);
        self::assertSame([32, 16, 8, 4], array_column($listed, 0));

        // Registry withTileCounts reports exact count + grid metadata.
        $registry = new BglMapRegistry([], [], BglMapRegistry::shippedDirectory(), $this->tmpDir . '/no-user');
        $counted = BglMapRegistry::withTileCounts($registry->maps(), $root);
        $byId = [];
        foreach ($counted as $map) {
            $byId[$map['id']] = $map;
        }
        self::assertSame(4, $byId['commonwealth']['tiles']);
        self::assertSame(['x0' => -96, 'y0' => -96], $byId['commonwealth']['grid']);

        // BglPageMap::read returns valid maps within BglMapAnswer::decode's 6..10 key contract.
        $owner = $this->seedLiveExchangeContext('sess-bgl-map', 'pt-bgl-map', 1, 1, null, null);
        $pageMap = BglPageMap::read([
            'type' => 'bgl.map.v1',
            'session_id' => $owner['session_id'],
            'playthrough_id' => $owner['playthrough_id'],
            'context_request_id' => $owner['context_request_id'],
            'generation' => $owner['generation'],
            'context_sequence' => $owner['context_sequence'],
            'opening' => 1,
            'request_id' => 1,
        ]);
        self::assertTrue($pageMap['ok']);
        self::assertSame('bgl.map.v1.result', $pageMap['type']);
        self::assertNotEmpty($pageMap['maps']);
        foreach ($pageMap['maps'] as $mapRow) {
            self::assertGreaterThanOrEqual(6, count($mapRow));
            self::assertLessThanOrEqual(10, count($mapRow));
            self::assertArrayHasKey('gridX', $mapRow);
            self::assertArrayHasKey('gridY', $mapRow);
        }
    }

    public function testCharacterCreatorHandlesFullLifecycleAgainstLivePostgres(): void
    {
        $owner = $this->seedLiveExchangeContext('sess-creator-p8', 'pt-creator-p8', 1, 5, 'turn:context:5', 'complete');

        $spawnCalls = [];
        $fakeRpc = new class ($spawnCalls) implements GameRpcClient {
            /** @param array<int, array{method: string, params: array<string, mixed>}> $calls */
            public function __construct(public array &$calls)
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
                        'rid' => '0xFF001234',
                        'complete' => true,
                        'repeated' => false,
                    ];
                }
                throw new \RuntimeException('Unexpected RPC method: ' . $method);
            }
        };

        $creator = new CharacterCreator(
            static fn (): ?array => \Synth\Core\Entities\System\AiQuest::loadedSession() !== null
                ? [
                    'playthrough_id' => (string) \Synth\Core\Entities\System\AiQuest::loadedSession()['playthrough_id'],
                    'session_id' => (string) \Synth\Core\Entities\System\AiQuest::loadedSession()['session_id'],
                ]
                : null,
            static fn (string $session): GameRpcClient => $fakeRpc,
            static fn (array $messages): string => '{}'
        );

        $req = static fn (string $op, array $payload = []): array => [
            'type' => 'character.creator',
            'playthrough_id' => $owner['playthrough_id'],
            'session_id' => $owner['session_id'],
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

        // 1. catalog (full + item description)
        $catalog = $creator->handle($req('catalog'));
        self::assertNotEmpty($catalog['faces']);
        self::assertNotEmpty($catalog['outfits']);
        self::assertNotEmpty($catalog['items']);
        self::assertNotEmpty($catalog['voices']);
        self::assertArrayHasKey('sanctuary_hills', $catalog['locations']);

        $itemInfo = $creator->handle($req('catalog', ['item' => '019568']));
        self::assertStringContainsString('Long Johns', $itemInfo['description']);

        // 2. list (empty initially)
        self::assertSame(['profiles' => []], $creator->handle($req('list')));

        // 3. create (including empty voiceid normalization and Commonwealth location/destination)
        $created = $creator->handle($req('create', [
            'name' => 'Clara Vance',
            'document' => [
                'export_version' => '1.0',
                'npc_name' => 'Clara Vance',
                'occupation' => 'Radio Technician',
                'voiceid' => '',
                'npc_static_bio' => 'Repaired relay towers north of Diamond City.',
                'personality' => 'Resourceful, guarded, dry humor.',
                'speechstyle' => 'Clipped sentences with technical slang.',
                'goals' => [['text' => 'Restore the northern relay array', 'status' => 'active']],
                'creation' => [
                    'face' => '18B5F3',
                    'disposition' => 'friendly',
                    'protection' => 'protected',
                    'outfit' => '019565',
                    'location' => 'sanctuary_hills',
                    'destination' => 'diamond_city',
                    'background' => true,
                    'items' => [
                        ['id' => '019568', 'count' => 1, 'equip' => true],
                        ['id' => '00000F', 'count' => 50, 'equip' => false],
                    ],
                ],
            ],
        ]));
        self::assertGreaterThan(0, $created['id']);
        self::assertSame('Clara Vance', $created['name']);
        self::assertSame(1, $created['revision']);
        self::assertFalse($created['locked']);
        self::assertFalse($created['confirmed']);
        self::assertSame('sanctuary_hills', $created['recipe']['location']);
        self::assertSame('diamond_city', $created['recipe']['destination']);
        self::assertTrue($created['recipe']['background']);

        // 4. list + state
        $listed = $creator->handle($req('list'));
        self::assertCount(1, $listed['profiles']);
        self::assertSame($created['id'], $listed['profiles'][0]['character_id']);
        self::assertFalse($listed['profiles'][0]['placed']);

        $state = $creator->handle($req('state', ['id' => $created['id']]));
        self::assertSame('Clara Vance', $state['name']);
        self::assertSame(1, $state['revision']);

        // 5. save (updates recipe + bumps revision; stale revision refused)
        $updatedRecipe = $state['recipe'];
        $updatedRecipe['protection'] = 'essential';
        $updatedRecipe['outfit'] = '';
        $saved = $creator->handle($req('save', [
            'id' => $created['id'],
            'revision' => 1,
            'recipe' => $updatedRecipe,
        ]));
        self::assertSame(2, $saved['revision']);
        self::assertSame('essential', $saved['recipe']['protection']);
        self::assertNull($saved['recipe']['outfit']);

        try {
            $creator->handle($req('save', ['id' => $created['id'], 'revision' => 1, 'recipe' => $updatedRecipe]));
            self::fail('Expected DomainException on stale revision.');
        } catch (\DomainException) {
            self::assertTrue(true);
        }

        // 6. generate + generate_status
        \Synth\Bootstrap::set('CORE_CONNECTOR_PROFILES', 1);
        $queued = $creator->handle($req('generate', [
            'section' => 'all',
            'prompt' => 'A retired Minutemen scout',
            'fields' => [],
            'locks' => [],
        ]));
        self::assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $queued['job']);

        $pending = $creator->handle($req('generate_status', ['job' => $queued['job']]));
        self::assertSame(['state' => 'pending'], $pending);

        $claimed = CharacterGenerateJob::claim();
        self::assertNotNull($claimed);
        self::assertSame($queued['job'], $claimed['job_id']);
        $draftPayload = ['fields' => ['npc_name' => 'Eli Mercer'], 'creation' => $saved['recipe']];
        CharacterGenerateJob::finish($queued['job'], json_encode($draftPayload, JSON_THROW_ON_ERROR), null);

        $done = $creator->handle($req('generate_status', ['job' => $queued['job']]));
        self::assertSame('done', $done['state']);
        self::assertSame('Eli Mercer', $done['draft']['fields']['npc_name']);

        // 7. spawn (reserves placement, calls character.spawn RPC, binds rid)
        \Synth\Core\DbManager\Database::getEntityManager()->getConnection()->executeStatement(
            "INSERT INTO public.core_location (kind, plugin, baseid, name, editor_id)
             VALUES ('game', 'fallout4.esm', ?, 'Sanctuary Hills', 'SanctuaryHillsLocation'),
                    ('game', 'fallout4.esm', ?, 'Diamond City', 'DiamondCityLocation')",
            [0x0001F228, 0x00002CEF]
        );
        $spawned = $creator->handle($req('spawn', [
            'id' => $created['id'],
            'revision' => $saved['revision'],
            'name' => 'Clara Vance',
        ]));
        self::assertTrue($spawned['complete']);
        self::assertFalse($spawned['repeated']);
        self::assertTrue($spawned['locked']);
        self::assertFalse($spawned['confirmed']); // Legacy receipt, no runtime actor registration.
        self::assertCount(2, $spawnCalls);
        self::assertSame(GameRpcMethods::CHARACTER_SPAWN, $spawnCalls[1]['method']);

        $listedAfterSpawn = $creator->handle($req('list'));
        self::assertTrue($listedAfterSpawn['profiles'][0]['placed']);

        // 8. End-to-end loopback HTTP check on POST /api/v1/character/creator (catalog + list -> 200)
        $this->startLoopbackServer();
        [$catStatus, $catBody] = $this->postJson('/api/v1/character/creator', $req('catalog'));
        self::assertSame(200, $catStatus, json_encode($catBody));
        self::assertArrayHasKey('faces', $catBody);

        [$listStatus, $listBody] = $this->postJson('/api/v1/character/creator', $req('list'));
        self::assertSame(200, $listStatus, json_encode($listBody));
        self::assertCount(1, $listBody['profiles'] ?? []);
    }

    /**
     * Seeds an active flat session + completed context with player & placed NPC (Marcy Long, 0x0001A4DA),
     * full exchange/interact/bgl capabilities, and an optional active_turn_id with completed executions.
     *
     * @return array{session_id: string, playthrough_id: string, generation: int, context_sequence: int, context_request_id: string}
     */
    private function seedLiveExchangeContext(
        string $sessionId,
        string $playthroughId,
        int $generation,
        int $sequence,
        ?string $activeTurnId,
        ?string $turnExecState
    ): array {
        $conn = \Synth\Core\Doctrine\EntityManagerFactory::forSharedSession(\Synth\Bootstrap::db())->getConnection();
        $caps = [
            'control.menu',
            'menu.profile_scene.v1',
            'menu.profile_bgl.v1',
            'dialogue.turn_ownership',
            'action.inventory_observation',
            'action.transfer_inventory',
            'action.give_item_to',
            'action.open_inventory',
            'action.gift_menu_inventory',
            'action.check_inventory',
            'action.player_item_inventory',
            'action.take_item_from_player',
        ];
        $conn->executeStatement(
            "INSERT INTO public.core_runtime_session
                (session_id, playthrough_id, game, runtime_variant, client_version, runtime_version,
                 active_generation, active_turn_id, active_turn_sequence, capabilities, state)
             VALUES (?, ?, 'fo4', 'flat', '1.0.0', '1.10.163', ?, ?, ?, ?::jsonb, 'active')",
            [$sessionId, $playthroughId, $generation, $activeTurnId, $activeTurnId !== null ? $sequence : 0, json_encode($caps, JSON_THROW_ON_ERROR)]
        );

        $playerId = (int) $conn->fetchOne(
            "INSERT INTO public.core_actor_identity (game, playthrough_id, full_form_id, origin_plugin, display_name)
             VALUES ('fo4', ?, '0x00000014', 'Fallout4.esm', 'RANGROO') RETURNING id",
            [$playthroughId]
        );
        $targetId = (int) $conn->fetchOne(
            "INSERT INTO public.core_actor_identity (game, playthrough_id, full_form_id, origin_plugin, display_name)
             VALUES ('fo4', ?, '0x0001A4DA', 'Fallout4.esm', 'Marcy Long') RETURNING id",
            [$playthroughId]
        );

        $initReq = "init:{$generation}:1";
        $initTurn = "turn:init:{$generation}";
        $initEvent = [
            'protocol_version' => 2,
            'runtime_variant' => 'flat',
            'type' => 'init',
            'session_id' => $sessionId,
            'generation' => $generation,
            'request_id' => $initReq,
            'turn_id' => $initTurn,
        ];
        $initJson = json_encode($initEvent, JSON_THROW_ON_ERROR);
        $initSha = hash('sha256', $initJson);
        $conn->executeStatement(
            "INSERT INTO public.core_request_execution (session_id, generation, request_id, turn_id, event_type, request_sha256, state)
             VALUES (?, ?, ?, ?, 'init', ?, 'complete')",
            [$sessionId, $generation, $initReq, $initTurn, $initSha]
        );
        $conn->executeStatement(
            "INSERT INTO public.core_protocol_event (session_id, generation, request_id, turn_id, event_type, event_sha256, canonical_event)
             VALUES (?, ?, ?, ?, 'init', ?, ?::jsonb)",
            [$sessionId, $generation, $initReq, $initTurn, $initSha, $initJson]
        );

        $playerObj = [
            'form_id' => '0x00000014',
            'origin_plugin' => 'Fallout4.esm',
            'playthrough_id' => $playthroughId,
            'display_name' => 'RANGROO',
        ];
        $targetObj = [
            'form_id' => '0x0001A4DA',
            'origin_plugin' => 'Fallout4.esm',
            'playthrough_id' => $playthroughId,
            'display_name' => 'Marcy Long',
        ];
        $ctxPayload = [
            'snapshot_sequence' => $sequence,
            'playthrough_id' => $playthroughId,
            'player' => $playerObj,
            'target' => $targetObj,
            'actor_states' => [
                [
                    'actor' => $playerObj,
                    'distance' => 0.0,
                    'teammate' => false,
                    'inventory_observation' => 'complete',
                    'inventory' => [
                        [
                            'form_id' => '0x00023736',
                            'origin_plugin' => 'Fallout4.esm',
                            'display_name' => 'Stimpak',
                            'count' => 3,
                            'form_type' => 48,
                            'equipped' => false,
                        ],
                    ],
                ],
                [
                    'actor' => $targetObj,
                    'distance' => 174.63,
                    'teammate' => false,
                    'inventory_observation' => 'complete',
                    'inventory' => [],
                ],
            ],
        ];
        $ctxReq = "context:{$generation}:47";
        $ctxTurn = $activeTurnId ?? "turn:context:{$sequence}";
        $ctxEvent = [
            'protocol_version' => 2,
            'runtime_variant' => 'flat',
            'type' => 'context',
            'session_id' => $sessionId,
            'generation' => $generation,
            'request_id' => $ctxReq,
            'turn_id' => $ctxTurn,
            'payload' => $ctxPayload,
        ];
        $ctxJson = json_encode($ctxEvent, JSON_THROW_ON_ERROR);
        $ctxSha = hash('sha256', $ctxJson);
        $ctxPayloadJson = json_encode($ctxPayload, JSON_THROW_ON_ERROR);

        $conn->executeStatement(
            "INSERT INTO public.core_request_execution (session_id, generation, request_id, turn_id, event_type, request_sha256, state)
             VALUES (?, ?, ?, ?, 'context', ?, 'complete')",
            [$sessionId, $generation, $ctxReq, $ctxTurn, $ctxSha]
        );
        $conn->executeStatement(
            "INSERT INTO public.core_protocol_event (session_id, generation, request_id, turn_id, event_type, event_sha256, canonical_event)
             VALUES (?, ?, ?, ?, 'context', ?, ?::jsonb)",
            [$sessionId, $generation, $ctxReq, $ctxTurn, $ctxSha, $ctxJson]
        );
        $conn->executeStatement(
            "INSERT INTO public.core_runtime_context
                (session_id, generation, snapshot_sequence, playthrough_id, player_identity_id, target_identity_id, history_event_id, context_payload)
             VALUES (?, ?, ?, ?, ?, ?, NULL, ?::jsonb)",
            [$sessionId, $generation, $sequence, $playthroughId, $playerId, $targetId, $ctxPayloadJson]
        );
        $eventlogRowId = (int) $conn->fetchOne("SELECT nextval('public.eventlog_rowid_seq')");
        $historyId = (int) $conn->fetchOne(
            "INSERT INTO public.core_history_event
                (session_id, generation, context_sequence, request_id, playthrough_id, eventlog_rowid, event_payload)
             VALUES (?, ?, ?, ?, ?, ?, '{}'::jsonb) RETURNING id",
            [$sessionId, $generation, $sequence, $ctxReq, $playthroughId, $eventlogRowId]
        );
        $conn->executeStatement(
            "UPDATE public.core_runtime_context SET history_event_id = ?
             WHERE session_id = ? AND generation = ? AND snapshot_sequence = ?",
            [$historyId, $sessionId, $generation, $sequence]
        );

        if ($activeTurnId !== null && $turnExecState !== null) {
            foreach ([['activate:2:48', 'activate'], ['trigger:2:49', 'trigger']] as [$reqId, $evType]) {
                $conn->executeStatement(
                    "INSERT INTO public.core_request_execution (session_id, generation, request_id, turn_id, event_type, request_sha256, state)
                     VALUES (?, ?, ?, ?, ?, ?, ?)",
                    [$sessionId, $generation, $reqId, $activeTurnId, $evType, hash('sha256', $reqId), $turnExecState]
                );
            }
        }

        // Ensure TakeItemFromPlayer is enabled for interact.give.v1 tests.
        $conn->executeStatement(
            "UPDATE public.core_action SET is_activated = true, game_function = true, available_to_npc = true, available_to_followers = true
             WHERE code_name = 'TakeItemFromPlayer'"
        );

        return [
            'session_id' => $sessionId,
            'playthrough_id' => $playthroughId,
            'generation' => $generation,
            'context_sequence' => $sequence,
            'context_request_id' => $ctxReq,
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function postJson(string $path, array $payload): array
    {
        $ch = curl_init($this->baseUrl . $path);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Accept: application/json',
                'User-Agent: SYNTH/1',
            ],
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_THROW_ON_ERROR),
        ]);
        $raw = (string) curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $decoded = json_decode($raw, true);

        return [$status, is_array($decoded) ? $decoded : ['raw' => $raw]];
    }

    private function startLoopbackServer(): void
    {
        if (is_resource($this->server)) {
            return;
        }
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        if ($socket === false) {
            self::markTestSkipped('No loopback port available');
        }
        $port = (int) explode(':', (string) stream_socket_get_name($socket, false))[1];
        fclose($socket);

        $root = dirname(__DIR__);
        $env = synthTestDatabaseEnvironment(['SYNTH_DB_NAME' => self::$testDatabaseName]);
        unset($env['PHPUNIT_TEST']);
        $env['SYNTH_BACKGROUND_START_SCRIPT'] = '/nonexistent-disposable-background-script';
        $env['SYNTH_BACKGROUND_PORT'] = '61999';
        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $this->server = proc_open(
            [PHP_BINARY, '-S', "127.0.0.1:{$port}", '-t', $root, $root . '/router.php'],
            [0 => ['file', $null, 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']],
            $pipes,
            $root,
            $env
        );
        $this->baseUrl = "http://127.0.0.1:{$port}";
        for ($i = 0; $i < 50; $i++) {
            $probe = @fsockopen('127.0.0.1', $port);
            if ($probe) {
                fclose($probe);
                return;
            }
            usleep(100000);
        }
        self::fail('The loopback test server did not start.');
    }

    private function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            if (is_dir($path) && !is_link($path)) {
                $this->removeTree($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
