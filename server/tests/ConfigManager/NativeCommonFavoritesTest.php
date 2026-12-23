<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/Fixtures/DatabaseTestCase.php';

use Synth\Managers\ConfigManager\ConfigManager;
use Synth\Managers\ConfigManager\FavoriteSettings;
use Synth\Managers\ConfigManager\NativeGlobals;

final class NativeCommonFavoritesTest extends DatabaseTestCase
{
    /** @var resource|null */
    private $server = null;
    private string $baseUrl = '';

    private const EXPECTED_DEFAULTS = [
        'CHAT_MODE', 'REPLY_LANGUAGE', 'PLAYER_TTS', 'PLAYER_VOICE_ID', 'PLAYER_RESPEECH', 'PLAYER_MENU_VOICE',
        'NARRATOR_INLINE_NARRATION_MODE', 'RECHAT_P', 'RECHAT_H', 'CONVERSATIONS_BACKGROUND',
        'RPG_COMMENTS_MAX_PER_10_MINUTES', 'RPG_COMMENTS_COMPANION_CHANCE', 'BORED_EVENT',
        'SPEECH_OPEN_MIC', 'SPEECH_OPEN_MIC_NPC_POLICY', 'SPEECH_OPEN_MIC_COMBAT_PAUSE',
        'VISION_BACKGROUND_PLACES', 'VISION_BACKGROUND_NPCS',
    ];

    public function setUp(): void
    {
        parent::setUp();
        $db = new sql();
        \Synth\Bootstrap::set('db', $db);
        \Synth\Core\DbManager\Database::boot(\Synth\Core\Doctrine\EntityManagerFactory::forSharedSession($db));
        ConfigManager::reset();
    }

    public function tearDown(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
            $this->server = null;
        }
        ConfigManager::reset();
        parent::tearDown();
    }

    public function testNativeGlobalsCatalogHas42EditableSettingsAndValidCodeRoundTrip(): void
    {
        self::assertCount(8, NativeGlobals::KEYS);
        self::assertCount(34, NativeGlobals::SETTINGS);
        self::assertCount(42, NativeGlobals::all());
        self::assertSame(42, count(array_unique(NativeGlobals::all())));

        $expectedAdded = [
            'REPLY_LANGUAGE', 'RECHAT_P', 'RECHAT_H', 'CONVERSATIONS_BACKGROUND',
            'RPG_COMMENTS_MAX_PER_10_MINUTES', 'RPG_COMMENTS_COMPANION_CHANCE', 'BORED_EVENT',
            'SPEECH_OPEN_MIC', 'SPEECH_OPEN_MIC_NPC_POLICY', 'SPEECH_OPEN_MIC_COMBAT_PAUSE',
            'VISION_BACKGROUND_PLACES', 'VISION_BACKGROUND_NPCS',
        ];
        foreach ($expectedAdded as $key) {
            self::assertContains($key, NativeGlobals::all(), "Missing {$key} in NativeGlobals::all()");
        }

        // Build a canonical 42-setting draft code exercising all 12 new entries (including REPLY_LANGUAGE index 11 = 'ko').
        $tokens = [
            '10101010',
            '1', '1', '1', '0', '1', '40',
            '0', '1', '1', '35', '0', '1', '1', '1', '0',
            '1', '5', '4', '6', '1', '0', '1',
            '11', '75', '4', '1', '12', '55', '25', '1', '1', '1', '1', '0',
        ];
        $decoded = NativeGlobals::decode(implode(':', $tokens));
        self::assertCount(42, $decoded);
        self::assertTrue($decoded['BGL_ENABLED']);
        self::assertFalse($decoded['BGL_AUTO_ENROLL']);
        self::assertSame('ko', $decoded['REPLY_LANGUAGE']);
        self::assertSame(75, $decoded['RECHAT_P']);
        self::assertSame(4, $decoded['RECHAT_H']);
        self::assertTrue($decoded['CONVERSATIONS_BACKGROUND']);
        self::assertSame(12, $decoded['RPG_COMMENTS_MAX_PER_10_MINUTES']);
        self::assertSame(55, $decoded['RPG_COMMENTS_COMPANION_CHANCE']);
        self::assertSame(25, $decoded['BORED_EVENT']);
        self::assertSame('on', $decoded['SPEECH_OPEN_MIC']);
        self::assertSame('ignore', $decoded['SPEECH_OPEN_MIC_NPC_POLICY']);
        self::assertTrue($decoded['SPEECH_OPEN_MIC_COMBAT_PAUSE']);
        self::assertTrue($decoded['VISION_BACKGROUND_PLACES']);
        self::assertFalse($decoded['VISION_BACKGROUND_NPCS']);

        // Out-of-range REPLY_LANGUAGE index (12) is rejected.
        $badTokens = $tokens;
        $badTokens[23] = '12';
        $this->expectException(\InvalidArgumentException::class);
        NativeGlobals::decode(implode(':', $badTokens));
    }

    public function testFavoriteSettingsSetKeyFlatPreservesOrderAndEnforcesCapacityAndRevision(): void
    {
        $manager = new FavoriteSettings();
        $initial = $manager->read();
        self::assertSame(self::EXPECTED_DEFAULTS, $initial['favorites']);
        self::assertSame('', $manager->flat()['favorites']);

        // Star an in-game non-BGL setting via setKeyFlat inside a transaction.
        $db = \Synth\Bootstrap::db();
        $db->execQuery('BEGIN');
        try {
            $added = $manager->setKeyFlat($initial['revision'], 'NPC_PERCEPTION_ENABLED', true);
            $db->execQuery('COMMIT');
        } catch (\Throwable $e) {
            $db->execQuery('ROLLBACK');
            throw $e;
        }
        self::assertSame([...self::EXPECTED_DEFAULTS, 'NPC_PERCEPTION_ENABLED'], $added['favorites']);
        self::assertNotSame($initial['revision'], $added['revision']);

        // Unstar a web-only default (CHAT_MODE) while preserving every other key in order.
        $db->execQuery('BEGIN');
        try {
            $removed = $manager->setKeyFlat($added['revision'], 'CHAT_MODE', false);
            $db->execQuery('COMMIT');
        } catch (\Throwable $e) {
            $db->execQuery('ROLLBACK');
            throw $e;
        }
        $expectedAfterRemove = array_values(array_diff([...self::EXPECTED_DEFAULTS, 'NPC_PERCEPTION_ENABLED'], ['CHAT_MODE']));
        self::assertSame($expectedAfterRemove, $removed['favorites']);

        // Stale revision throws DomainException.
        $db->execQuery('BEGIN');
        try {
            $manager->setKeyFlat($initial['revision'], 'BGL_ENABLED', true);
            self::fail('Expected DomainException on stale revision');
        } catch (\DomainException) {
            $db->execQuery('ROLLBACK');
        }

        // Unknown key throws InvalidArgumentException.
        $db->execQuery('BEGIN');
        try {
            $manager->setKeyFlat($removed['revision'], 'NOT_A_REAL_SETTING', true);
            self::fail('Expected InvalidArgumentException on unknown key');
        } catch (\InvalidArgumentException) {
            $db->execQuery('ROLLBACK');
        }

        // Fill to 60 keys and confirm the 61st throws LengthException (mapped to HTTP 422).
        $allEligible = array_keys(FavoriteSettings::searchLabels());
        $sixty = array_slice($allEligible, 0, 60);
        $extra = $allEligible[60];
        $db->upsertRowOnConflict('core_config_setting', [
            'scope' => 'meta',
            'config_key' => 'ui.favorite_settings',
            'config_value' => implode(',', $sixty),
            'description' => 'test 60 favorites',
        ], 'scope, config_key');

        $full = $manager->read();
        self::assertCount(60, $full['favorites']);
        $db->execQuery('BEGIN');
        try {
            $manager->setKeyFlat($full['revision'], $extra, true);
            self::fail('Expected LengthException at 60-key capacity');
        } catch (\LengthException) {
            $db->execQuery('ROLLBACK');
        }
    }

    public function testGlobalsAndStarEndpointsSupportLegacyPositionsV1AndNewKeysV2(): void
    {
        $owner = $this->seedActiveFlatContext('sess-common-v2', 'save:common:001', 1, 1);
        $this->startLoopbackServer();

        $baseHeaders = [
            'Content-Type: application/json',
            'X-Synth-Request: edit-api',
        ];

        // 1. Fresh install with keys-v2 + independent-v2 returns all 42 values, 18 default favorites_keys, and independent-v2 offer.
        [$status, $v2Read] = $this->postJson('/api/v1/settings/globals', $owner + [
            'type' => 'settings.globals.v1',
            'opening' => 1,
            'request_id' => 1,
        ], [...$baseHeaders, 'X-Synth-Globals-Favorites: keys-v2', 'X-Synth-Globals-Stars: independent-v2']);
        self::assertSame(200, $status, json_encode($v2Read));
        self::assertTrue($v2Read['ok'] ?? false);
        self::assertCount(42, $v2Read['values']);
        self::assertSame('auto', $v2Read['values']['REPLY_LANGUAGE']);
        self::assertSame(50, $v2Read['values']['RECHAT_P']);
        self::assertSame(2, $v2Read['values']['RECHAT_H']);
        self::assertSame(30, $v2Read['values']['BORED_EVENT']);
        self::assertTrue($v2Read['values']['CONVERSATIONS_BACKGROUND']);
        self::assertSame(3, $v2Read['values']['RPG_COMMENTS_MAX_PER_10_MINUTES']);
        self::assertSame(0, $v2Read['values']['RPG_COMMENTS_COMPANION_CHANCE']);
        self::assertSame('game', $v2Read['values']['SPEECH_OPEN_MIC']);
        self::assertSame('interrupt', $v2Read['values']['SPEECH_OPEN_MIC_NPC_POLICY']);
        self::assertFalse($v2Read['values']['SPEECH_OPEN_MIC_COMBAT_PAUSE']);
        self::assertFalse($v2Read['values']['VISION_BACKGROUND_PLACES']);
        self::assertFalse($v2Read['values']['VISION_BACKGROUND_NPCS']);
        self::assertSame(self::EXPECTED_DEFAULTS, $v2Read['favorites_keys'] ?? null);
        self::assertArrayNotHasKey('favorites', $v2Read);
        self::assertIsString($v2Read['stars'] ?? null);
        self::assertStringStartsWith('independent-v2:', $v2Read['stars']);
        $v2Offer = substr($v2Read['stars'], strlen('independent-v2:'));

        // Cross-version mismatch: v2 request without independent-v2 header is refused with 400.
        [$badHeaderStatus] = $this->postJson('/api/v1/settings/star', $owner + [
            'type' => 'settings.star.v2',
            'opening' => 1,
            'request_id' => 2,
            'expected' => $v2Offer,
        ], $baseHeaders);
        self::assertSame(400, $badHeaderStatus);

        // Cross-version replay: v2 offer cannot be used on legacy settings.star.v1 (409).
        [$replayStatus] = $this->postJson('/api/v1/settings/star', $owner + [
            'type' => 'settings.star.v1',
            'opening' => 1,
            'request_id' => 2,
            'expected' => $v2Offer,
        ], $baseHeaders);
        self::assertSame(409, $replayStatus);

        // 2. settings.star.v2 read issues single-use receipt and full 18-key list.
        [$status, $starRead] = $this->postJson('/api/v1/settings/star', $owner + [
            'type' => 'settings.star.v2',
            'opening' => 1,
            'request_id' => 2,
            'expected' => $v2Offer,
        ], [...$baseHeaders, 'X-Synth-Globals-Stars: independent-v2']);
        self::assertSame(200, $status, json_encode($starRead));
        self::assertSame(self::EXPECTED_DEFAULTS, $starRead['keys'] ?? null);
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', (string) ($starRead['star'] ?? ''));

        // 3. settings.star.save.v2 stars a non-BGL setting (NPC_PERCEPTION_ENABLED) and consumes the receipt.
        [$status, $starAdd] = $this->postJson('/api/v1/settings/star', $owner + [
            'type' => 'settings.star.save.v2',
            'opening' => 1,
            'request_id' => 3,
            'expected' => $starRead['star'],
            'key' => 'NPC_PERCEPTION_ENABLED',
            'favorite' => true,
        ], [...$baseHeaders, 'X-Synth-Globals-Stars: independent-v2']);
        self::assertSame(200, $status, json_encode($starAdd));
        self::assertSame([...self::EXPECTED_DEFAULTS, 'NPC_PERCEPTION_ENABLED'], $starAdd['keys'] ?? null);

        // Consumed receipt cannot be reused (409).
        [$reusedStatus] = $this->postJson('/api/v1/settings/star', $owner + [
            'type' => 'settings.star.save.v2',
            'opening' => 1,
            'request_id' => 4,
            'expected' => $starRead['star'],
            'key' => 'CHAT_MODE',
            'favorite' => false,
        ], [...$baseHeaders, 'X-Synth-Globals-Stars: independent-v2']);
        self::assertSame(409, $reusedStatus);

        // Re-read star receipt and unstar a Web-only default (CHAT_MODE).
        [$status, $starRead2] = $this->postJson('/api/v1/settings/star', $owner + [
            'type' => 'settings.star.v2',
            'opening' => 1,
            'request_id' => 5,
            'expected' => $v2Offer,
        ], [...$baseHeaders, 'X-Synth-Globals-Stars: independent-v2']);
        self::assertSame(200, $status);

        [$status, $starRemove] = $this->postJson('/api/v1/settings/star', $owner + [
            'type' => 'settings.star.save.v2',
            'opening' => 1,
            'request_id' => 6,
            'expected' => $starRead2['star'],
            'key' => 'CHAT_MODE',
            'favorite' => false,
        ], [...$baseHeaders, 'X-Synth-Globals-Stars: independent-v2']);
        self::assertSame(200, $status, json_encode($starRemove));
        $expectedAfterV2 = array_values(array_diff([...self::EXPECTED_DEFAULTS, 'NPC_PERCEPTION_ENABLED'], ['CHAT_MODE']));
        self::assertSame($expectedAfterV2, $starRemove['keys'] ?? null);

        // 4. Editing new scalar globals via settings.globals.save.v1 persists cleanly using the still-valid switch edit stamp!
        $nextValues = $v2Read['values'];
        $nextValues['REPLY_LANGUAGE'] = 'ja';
        $nextValues['RECHAT_P'] = 80;
        $nextValues['RECHAT_H'] = 5;
        $nextValues['SPEECH_OPEN_MIC'] = 'on';
        $nextValues['VISION_BACKGROUND_PLACES'] = true;
        $code = $this->encodeDraft($nextValues);

        [$status, $saved] = $this->postJson('/api/v1/settings/globals', $owner + [
            'type' => 'settings.globals.save.v1',
            'opening' => 1,
            'request_id' => 7,
            'expected' => $v2Read['edit'],
            'switches' => $code,
        ], $baseHeaders);
        self::assertSame(200, $status, json_encode($saved));
        self::assertSame('ja', $saved['values']['REPLY_LANGUAGE']);
        self::assertSame(80, $saved['values']['RECHAT_P']);
        self::assertSame(5, $saved['values']['RECHAT_H']);
        self::assertSame('on', $saved['values']['SPEECH_OPEN_MIC']);
        self::assertTrue($saved['values']['VISION_BACKGROUND_PLACES']);

        // 5. Legacy positions-v1 + independent-v1 still works untouched for older clients!
        [$status, $v1Read] = $this->postJson('/api/v1/settings/globals', $owner + [
            'type' => 'settings.globals.v1',
            'opening' => 2,
            'request_id' => 8,
        ], [...$baseHeaders, 'X-Synth-Globals-Favorites: positions-v1', 'X-Synth-Globals-Stars: independent-v1']);
        self::assertSame(200, $status, json_encode($v1Read));
        self::assertSame('', $v1Read['favorites'] ?? null);
        self::assertArrayNotHasKey('favorites_keys', $v1Read);
        self::assertStringStartsWith('independent-v1:', (string) ($v1Read['stars'] ?? ''));
        $v1Offer = substr($v1Read['stars'], strlen('independent-v1:'));

        [$status, $v1StarRead] = $this->postJson('/api/v1/settings/star', $owner + [
            'type' => 'settings.star.v1',
            'opening' => 2,
            'request_id' => 9,
            'expected' => $v1Offer,
        ], $baseHeaders);
        self::assertSame(200, $status, json_encode($v1StarRead));
        self::assertSame('', $v1StarRead['positions'] ?? null);

        [$status, $v1StarSave] = $this->postJson('/api/v1/settings/star', $owner + [
            'type' => 'settings.star.save.v1',
            'opening' => 2,
            'request_id' => 10,
            'expected' => $v1StarRead['star'],
            'position' => 1,
            'favorite' => true,
        ], $baseHeaders);
        self::assertSame(200, $status, json_encode($v1StarSave));
        self::assertSame('1', $v1StarSave['positions'] ?? null);

        // Confirm legacy v1 write preserved all v2 favorites in place and appended BGL_ENABLED at the end.
        self::assertSame([...$expectedAfterV2, 'BGL_ENABLED'], (new FavoriteSettings())->read()['favorites']);
    }

    public function testStarV2Returns422WhenCommonIsFull(): void
    {
        $owner = $this->seedActiveFlatContext('sess-common-cap', 'save:common:cap', 1, 1);
        $db = \Synth\Bootstrap::db();
        $allEligible = array_keys(FavoriteSettings::searchLabels());
        $sixty = array_slice($allEligible, 0, 60);
        $extra = $allEligible[60];
        $db->upsertRowOnConflict('core_config_setting', [
            'scope' => 'meta',
            'config_key' => 'ui.favorite_settings',
            'config_value' => implode(',', $sixty),
            'description' => 'test 60 cap',
        ], 'scope, config_key');

        $this->startLoopbackServer();
        $headers = [
            'Content-Type: application/json',
            'X-Synth-Request: edit-api',
            'X-Synth-Globals-Favorites: keys-v2',
            'X-Synth-Globals-Stars: independent-v2',
        ];

        [$status, $read] = $this->postJson('/api/v1/settings/globals', $owner + [
            'type' => 'settings.globals.v1',
            'opening' => 1,
            'request_id' => 1,
        ], $headers);
        self::assertSame(200, $status);
        self::assertCount(60, $read['favorites_keys']);
        $offer = substr($read['stars'], strlen('independent-v2:'));

        [$status, $starRead] = $this->postJson('/api/v1/settings/star', $owner + [
            'type' => 'settings.star.v2',
            'opening' => 1,
            'request_id' => 2,
            'expected' => $offer,
        ], $headers);
        self::assertSame(200, $status);

        [$status, $fullResp] = $this->postJson('/api/v1/settings/star', $owner + [
            'type' => 'settings.star.save.v2',
            'opening' => 1,
            'request_id' => 3,
            'expected' => $starRead['star'],
            'key' => $extra,
            'favorite' => true,
        ], $headers);
        self::assertSame(422, $status, json_encode($fullResp));
    }

    /** @return array{session_id: string, playthrough_id: string, generation: int, context_sequence: int, context_request_id: string} */
    private function seedActiveFlatContext(string $sessionId, string $playthroughId, int $generation, int $sequence): array
    {
        $conn = \Synth\Core\Doctrine\EntityManagerFactory::forSharedSession(\Synth\Bootstrap::db())->getConnection();
        $initReq = 'req-init-1';
        $initTurn = 'turn-init-1';
        $ctxReq = 'req-ctx-1';
        $ctxTurn = 'turn-ctx-1';

        $conn->executeStatement(
            "INSERT INTO public.core_runtime_session
                (session_id, playthrough_id, game, runtime_variant, client_version, runtime_version,
                 active_generation, capabilities, state)
             VALUES (?, ?, 'fo4', 'flat', '0.1.0', '1.11.240', ?, '[\"control.menu\",\"menu.profile_scene.v1\"]'::jsonb, 'active')",
            [$sessionId, $playthroughId, $generation]
        );

        $playerId = (int) $conn->fetchOne(
            "INSERT INTO public.core_actor_identity (game, playthrough_id, full_form_id, origin_plugin, display_name)
             VALUES ('fo4', ?, '0x00000014', 'Fallout4.esm', 'Sole Survivor') RETURNING id",
            [$playthroughId]
        );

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

        $ctxPayload = [
            'snapshot_sequence' => $sequence,
            'playthrough_id' => $playthroughId,
            'player' => [
                'form_id' => '0x00000014',
                'origin_plugin' => 'Fallout4.esm',
                'playthrough_id' => $playthroughId,
                'display_name' => 'Sole Survivor',
            ],
        ];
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
                (session_id, generation, snapshot_sequence, playthrough_id, player_identity_id, history_event_id, context_payload)
             VALUES (?, ?, ?, ?, ?, NULL, ?::jsonb)",
            [$sessionId, $generation, $sequence, $playthroughId, $playerId, $ctxPayloadJson]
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

        return [
            'session_id' => $sessionId,
            'playthrough_id' => $playthroughId,
            'generation' => $generation,
            'context_sequence' => $sequence,
            'context_request_id' => $ctxReq,
        ];
    }

    /** @param array<string, mixed> $values */
    private function encodeDraft(array $values): string
    {
        $code = '';
        foreach (NativeGlobals::KEYS as $key) {
            $code .= !empty($values[$key]) ? '1' : '0';
        }
        foreach (NativeGlobals::SETTINGS as $setting) {
            [$key, $type] = $setting;
            $val = $values[$key];
            if ($type === 'boolean') {
                $code .= ':' . ($val ? '1' : '0');
            } elseif ($type === 'integer') {
                $code .= ':' . (string) $val;
            } else {
                $idx = array_search($val, $setting[2], true);
                self::assertIsInt($idx, "Unknown option for {$key}");
                $code .= ':' . (string) $idx;
            }
        }
        return $code;
    }

    /**
     * @param array<string, mixed> $payload
     * @param list<string> $headers
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function postJson(string $path, array $payload, array $headers): array
    {
        $ch = curl_init($this->baseUrl . $path);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => $headers,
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
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        if ($socket === false) {
            self::markTestSkipped('No loopback port available');
        }
        $port = (int) explode(':', (string) stream_socket_get_name($socket, false))[1];
        fclose($socket);

        $root = dirname(__DIR__, 2);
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
}
