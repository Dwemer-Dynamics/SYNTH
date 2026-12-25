<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/Fixtures/DatabaseTestCase.php';
require_once dirname(__DIR__, 2) . '/managers/MessageHandler/Native/synth_protocol_state.php';
require_once dirname(__DIR__, 2) . '/managers/ContextManager/Native/synth_dialogue_policy.php';
require_once dirname(__DIR__, 2) . '/managers/Conversation/Rechat/synth_rechat_admission.php';
require_once dirname(__DIR__, 2) . '/managers/Conversation/Rechat/synth_rechat_selection.php';

use Doctrine\DBAL\DriverManager;
use Synth\Core\DbManager\Dao\EventWriterDao;
use Synth\Core\DbManager\Dao\NativeHistorySql;
use Synth\Core\DbManager\Dao\NpcDao;
use Synth\Core\DbManager\Database;
use Synth\Core\DbManager\Editor\EntityEditor;
use Synth\Managers\Conversation\ConversationManager;
use Synth\Managers\Notification\NotifyHint;
use Synth\Managers\NpcRegistration\ObjectNpcWire;

final class ObjectNpcPrivateVoiceTest extends DatabaseTestCase
{
    private string $tempVoicesDir = '';

    public function setUp(): void
    {
        parent::setUp();
        $db = new sql();
        \Synth\Bootstrap::set('db', $db);
        \Synth\Bootstrap::forget('SYNTH_PRIVATE_OBJECT_TURN');
        \Synth\Bootstrap::forget('SYNTH_TURN_ACTOR_STATES');
        \Synth\Bootstrap::forget('SYNTH_PROTOCOL_REQUEST_CLAIMED');
        \Synth\Bootstrap::forget('SYNTH_REQUEST_EVENT');
    }

    public function tearDown(): void
    {
        if ($this->tempVoicesDir !== '' && is_dir($this->tempVoicesDir)) {
            foreach (glob($this->tempVoicesDir . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($this->tempVoicesDir);
        }
        $this->tempVoicesDir = '';
        parent::tearDown();
    }

    private function seedSession(object $db, string $sessionId, string $playthroughId, int $generation = 2): void
    {
        $caps = json_encode([
            'dialogue.text',
            'dialogue.turn_ownership',
            'dialogue.rechat.ownership',
            'dialogue.rechat.scene',
            'dialogue.conversation',
            'control.menu',
            'npc.object.v1',
        ], JSON_THROW_ON_ERROR);
        $db->execQuery(
            "INSERT INTO public.core_runtime_session
                (session_id, playthrough_id, game, runtime_variant, client_version, runtime_version,
                 active_generation, capabilities, state)
             VALUES ($1, $2, 'fo4', 'flat', '0.1.0', '1.11.240', $3, CAST($4 AS jsonb), 'active')
             ON CONFLICT (session_id) DO UPDATE SET
                playthrough_id = EXCLUDED.playthrough_id,
                active_generation = EXCLUDED.active_generation,
                capabilities = EXCLUDED.capabilities,
                state = 'active'",
            [$sessionId, $playthroughId, $generation, $caps]
        );
    }

    private function makeRegisterPayload(string $playthrough, string $formId, string $name, array $extra = []): array
    {
        return array_merge([
            'kind' => 'object',
            'action' => 'register',
            'playthrough_id' => $playthrough,
            'actor' => [
                'form_id' => $formId,
                'origin_plugin' => 'Fallout4.esm',
                'playthrough_id' => $playthrough,
                'display_name' => $name,
            ],
            'binding' => [
                'ref_plugin' => 'Fallout4.esm',
                'ref_id' => $formId,
                'base_plugin' => 'Fallout4.esm',
                'base_id' => '0x00059B02',
            ],
            'bio' => 'A weathered trinket with a voice.',
        ], $extra);
    }

    private function makeRegisterEvent(string $sessionId, int $generation, array $payload): array
    {
        return [
            'schema' => 'synth.event.v2',
            'protocol_version' => 2,
            'session_id' => $sessionId,
            'generation' => $generation,
            'game' => 'fo4',
            'runtime_variant' => 'flat',
            'client_version' => '0.1.0',
            'runtime_version' => '1.11.240',
            'capabilities' => ['dialogue.text', 'npc.object.v1'],
            'type' => 'npc_add',
            'request_id' => 'req-' . bin2hex(random_bytes(4)),
            'turn_id' => 'turn-' . bin2hex(random_bytes(4)),
            'context_sequence' => 0,
            'payload' => $payload,
        ];
    }

    private function createPlayableWav(string $path): void
    {
        $samples = pack('v*', 1000, -1000, 1200, -1200, 800, -800, 400, -400);
        $dataLen = strlen($samples);
        $riffLen = 36 + $dataLen;
        $header = 'RIFF' . pack('V', $riffLen) . 'WAVE'
            . 'fmt ' . pack('VvvVVvv', 16, 1, 1, 22050, 44100, 2, 16)
            . 'data' . pack('V', $dataLen);
        file_put_contents($path, $header . $samples);
    }

    public function testPrivateRegistrationVoiceValidationAndListing(): void
    {
        $db = \Synth\Bootstrap::db();
        $playthrough = 'save:obj:private-001';
        $this->seedSession($db, 'sess:obj:1', $playthrough, 2);

        // 1. Private object with picked FO4 generic vanilla voice (case-normalized).
        $privatePayload = ObjectNpcWire::validatePayload(
            $this->makeRegisterPayload($playthrough, '0x0001F2A4', 'Quiet Skull', [
                'private' => true,
                'voice_id' => 'MaleBoston',
            ])
        );
        $this->assertSame('maleboston', $privatePayload['voice_id']);

        [$code, $details] = ObjectNpcWire::handle($db, $this->makeRegisterEvent('sess:obj:1', 2, $privatePayload));
        $this->assertSame(ObjectNpcWire::REGISTERED, $code);
        $this->assertCount(1, $details);
        $this->assertSame('Quiet Skull', $details[0]['name']);
        $this->assertTrue($details[0]['private']);
        $privateNpcId = intval($details[0]['character_id']);

        $dao = NpcDao::current($db);
        $this->assertTrue($dao->isPrivateObject($privateNpcId));
        $this->assertTrue($dao->isPrivateObjectByActor('0x0001F2A4', 'Fallout4.esm', $playthrough));

        $row = $dao->row($privateNpcId);
        $this->assertNotNull($row);
        $this->assertSame('maleboston', $row['voiceid']);
        $meta = json_decode((string) $row['metadata'], true, flags: JSON_THROW_ON_ERROR);
        $this->assertTrue($meta['object_npc']);
        $this->assertTrue($meta['private']);

        // 2. Public object with omitted voice_id draws a random valid voice and omits 'private' from wire detail.
        $publicPayload = ObjectNpcWire::validatePayload(
            $this->makeRegisterPayload($playthrough, '0x0001F2A5', 'Loud Skull')
        );
        [$pubCode, $pubDetails] = ObjectNpcWire::handle($db, $this->makeRegisterEvent('sess:obj:1', 2, $publicPayload));
        $this->assertSame(ObjectNpcWire::REGISTERED, $pubCode);
        $this->assertArrayNotHasKey('private', $pubDetails[0]);
        $publicNpcId = intval($pubDetails[0]['character_id']);
        $this->assertFalse($dao->isPrivateObject($publicNpcId));
        $this->assertFalse($dao->isPrivateObjectByActor('0x0001F2A5', 'Fallout4.esm', $playthrough));
        $pubRow = $dao->row($publicNpcId);
        $this->assertNotEmpty($pubRow['voiceid']);
        $pubMeta = json_decode((string) $pubRow['metadata'], true, flags: JSON_THROW_ON_ERROR);
        $this->assertFalse($pubMeta['private']);

        // 3. Playable local VoiceSampleStore sample is accepted as voice_id.
        $this->tempVoicesDir = sys_get_temp_dir() . '/synth-obj-voices-' . bin2hex(random_bytes(4));
        mkdir($this->tempVoicesDir, 0700, true);
        $this->createPlayableWav($this->tempVoicesDir . '/custom_wasteland_01.wav');

        $localVoicePayload = ObjectNpcWire::validatePayload(
            $this->makeRegisterPayload($playthrough, '0x0001F2A6', 'Radio Tin', [
                'private' => false,
                'voice_id' => 'custom_wasteland_01',
            ]),
            $this->tempVoicesDir
        );
        [$localCode, $localDetails] = ObjectNpcWire::handle(
            $db,
            $this->makeRegisterEvent('sess:obj:1', 2, $localVoicePayload),
            $this->tempVoicesDir
        );
        $this->assertSame(ObjectNpcWire::REGISTERED, $localCode);
        $this->assertArrayNotHasKey('private', $localDetails[0]);
        $localRow = $dao->row(intval($localDetails[0]['character_id']));
        $this->assertSame('custom_wasteland_01', $localRow['voiceid']);

        // 4. List returns private: true on private object NPCs and omits private on public object NPCs.
        $listPayload = ObjectNpcWire::validatePayload([
            'kind' => 'object',
            'action' => 'list',
            'playthrough_id' => $playthrough,
        ]);
        [$listCode, $listed] = ObjectNpcWire::handle($db, $this->makeRegisterEvent('sess:obj:1', 2, $listPayload));
        $this->assertSame(ObjectNpcWire::LISTED, $listCode);
        $this->assertCount(3, $listed);
        $this->assertSame('Quiet Skull', $listed[0]['name']);
        $this->assertTrue($listed[0]['private']);
        $this->assertSame('Loud Skull', $listed[1]['name']);
        $this->assertArrayNotHasKey('private', $listed[1]);
        $this->assertSame('Radio Tin', $listed[2]['name']);
        $this->assertArrayNotHasKey('private', $listed[2]);
    }

    public function testValidationRejectsInvalidPrivateAndUnknownOrMalformedVoices(): void
    {
        $playthrough = 'save:obj:invalid-001';
        $badCases = [
            ['private' => 'true'],
            ['private' => 1],
            ['private' => null],
            ['voice_id' => 'unknown_non_fo4_voice'],
            ['voice_id' => 'maleargonian'],
            ['voice_id' => "maleboston\n"],
            ['voice_id' => '../escape'],
            ['voice_id' => ''],
            ['voice_id' => str_repeat('a', 129)],
        ];
        foreach ($badCases as $extra) {
            try {
                ObjectNpcWire::validatePayload($this->makeRegisterPayload($playthrough, '0x0001F2B0', 'Skull', $extra));
                $this->fail('Expected DomainException for ' . json_encode($extra));
            } catch (\DomainException $error) {
                $this->assertContains($error->getMessage(), ['invalid_private', 'invalid_voice_id']);
            }
        }

        // List with private or voice_id is rejected.
        foreach (['private' => true, 'voice_id' => 'maleboston'] as $key => $val) {
            try {
                ObjectNpcWire::validatePayload([
                    'kind' => 'object',
                    'action' => 'list',
                    'playthrough_id' => $playthrough,
                    $key => $val,
                ]);
                $this->fail('Expected DomainException for list with ' . $key);
            } catch (\DomainException $error) {
                $this->assertSame('unknown_or_missing_field', $error->getMessage());
            }
        }
    }

    public function testRegistrationWorksInsideOpenCallerLegacyTransaction(): void
    {
        $db = \Synth\Bootstrap::db();
        $playthrough = 'save:obj:tx-001';
        $this->seedSession($db, 'sess:obj:tx', $playthrough, 3);

        $payload = ObjectNpcWire::validatePayload(
            $this->makeRegisterPayload($playthrough, '0x0001F2C1', 'Tx Skull', [
                'private' => true,
                'voice_id' => 'femaleold',
            ])
        );

        $db->execQuery('BEGIN');
        try {
            [$code, $details] = ObjectNpcWire::handle($db, $this->makeRegisterEvent('sess:obj:tx', 3, $payload));
            $this->assertSame(ObjectNpcWire::REGISTERED, $code);
            $this->assertTrue($details[0]['private']);
            $db->execQuery('COMMIT');
        } catch (\Throwable $error) {
            $db->execQuery('ROLLBACK');
            throw $error;
        }

        $dao = NpcDao::current($db);
        $this->assertTrue($dao->isPrivateObject(intval($details[0]['character_id'])));
        $this->assertSame('femaleold', $dao->row(intval($details[0]['character_id']))['voiceid']);
    }

    public function testPrivateObjectTurnIsolatesHistoryRechatAndConversationWhileKeepingOwnScene(): void
    {
        // Execute the full turn pipeline (claim_request, bind_dialogue_context, origin policy, insertNativeHistory,
        // NativeHistorySql, Rechat admission/selection, ConversationManager::rankSql) in a clean child process using
        // production core/dbmanager/legacy_session.php against the isolated testdb.
        $serverRoot = dirname(__DIR__, 2);
        $childCode = <<<'PHP'
            require $argv[1] . '/vendor/autoload.php';
            require_once $argv[1] . '/lib/autoload.php';
            require_once $argv[1] . '/lib/runtime_bootstrap.php';
            require_once $argv[1] . '/core/dbmanager/legacy_session.php';
            require_once $argv[1] . '/managers/ListenerManager/Native/synth_ingress.php';
            require_once $argv[1] . '/managers/MessageHandler/Native/synth_protocol_state.php';
            require_once $argv[1] . '/managers/ContextManager/Native/synth_dialogue_policy.php';
            require_once $argv[1] . '/managers/Conversation/Rechat/synth_rechat_admission.php';
            require_once $argv[1] . '/managers/Conversation/Rechat/synth_rechat_selection.php';

            $assert = static function (bool $cond, string $msg): void {
                if (!$cond) { fwrite(STDERR, "ASSERTION FAILED: $msg\n"); exit(1); }
            };

            $db = new sql();
            \Synth\Bootstrap::set('db', $db);
            $playthrough = 'save:obj:turn-001';
            $sessionId = 'sess:obj:turn';
            $generation = 5;
            $caps = [
                'dialogue.text',
                'dialogue.turn_ownership',
                'dialogue.rechat.ownership',
                'dialogue.rechat.scene',
                'dialogue.conversation',
                'control.menu',
                'npc.object.v1',
            ];
            $base = [
                'schema' => 'synth.event.v2',
                'protocol_version' => 2,
                'session_id' => $sessionId,
                'generation' => $generation,
                'game' => 'fo4',
                'runtime_variant' => 'flat',
                'client_version' => '0.1.0',
                'runtime_version' => '1.11.240',
                'capabilities' => $caps,
            ];

            $assert(synth_protocol_claim_request($db, $base + [
                'type' => 'init', 'request_id' => 'req:init', 'turn_id' => 'turn:init',
                'context_sequence' => 0, 'payload' => ['locale' => 'en-US'],
            ])['status'] === 'accepted', 'init claim failed');

            $player = ['form_id' => '0x00000014', 'origin_plugin' => 'Fallout4.esm', 'playthrough_id' => $playthrough, 'display_name' => 'Sole Survivor'];
            $bystander = ['form_id' => '0x00002F1F', 'origin_plugin' => 'Fallout4.esm', 'playthrough_id' => $playthrough, 'display_name' => 'Piper'];
            $privateObj = ['form_id' => '0x0001F2D1', 'origin_plugin' => 'Fallout4.esm', 'playthrough_id' => $playthrough, 'display_name' => 'Secret Skull'];
            $publicObj = ['form_id' => '0x0001F2D2', 'origin_plugin' => 'Fallout4.esm', 'playthrough_id' => $playthrough, 'display_name' => 'Public Skull'];

            $assert(synth_protocol_claim_request($db, $base + [
                'type' => 'context', 'request_id' => 'req:ctx-1', 'turn_id' => 'turn:ctx-1', 'context_sequence' => 0,
                'payload' => [
                    'playthrough_id' => $playthrough, 'snapshot_sequence' => 1, 'player' => $player,
                    'target' => $bystander, 'audience' => [$bystander],
                    'actor_states' => [['actor' => $bystander, 'alive' => true, 'disabled' => false, 'distance' => 120.0, 'position' => ['x' => 10.0, 'y' => 0.0, 'z' => 0.0]]],
                    'active_quests' => [], 'nearby_items' => [], 'points_of_interest' => [],
                ],
            ])['status'] === 'accepted', 'ctx-1 claim failed');

            $makePayload = static fn(string $form, string $name, bool $priv, string $voice) => \Synth\Managers\NpcRegistration\ObjectNpcWire::validatePayload([
                'kind' => 'object', 'action' => 'register', 'playthrough_id' => $playthrough,
                'actor' => ['form_id' => $form, 'origin_plugin' => 'Fallout4.esm', 'playthrough_id' => $playthrough, 'display_name' => $name],
                'binding' => ['ref_plugin' => 'Fallout4.esm', 'ref_id' => $form, 'base_plugin' => 'Fallout4.esm', 'base_id' => '0x00059B02'],
                'bio' => 'Object NPC bio.', 'private' => $priv, 'voice_id' => $voice,
            ]);
            [$privCode, $privDetails] = \Synth\Managers\NpcRegistration\ObjectNpcWire::handle($db, $base + [
                'type' => 'npc_add', 'request_id' => 'req:reg-priv', 'turn_id' => 'turn:reg-priv', 'context_sequence' => 0,
                'payload' => $makePayload('0x0001F2D1', 'Secret Skull', true, 'malebrute'),
            ]);
            $assert($privCode === \Synth\Managers\NpcRegistration\ObjectNpcWire::REGISTERED && ($privDetails[0]['private'] ?? false) === true, 'private object registration failed');
            [$pubCode, $pubDetails] = \Synth\Managers\NpcRegistration\ObjectNpcWire::handle($db, $base + [
                'type' => 'npc_add', 'request_id' => 'req:reg-pub', 'turn_id' => 'turn:reg-pub', 'context_sequence' => 0,
                'payload' => $makePayload('0x0001F2D2', 'Public Skull', false, 'femaleboston'),
            ]);
            $assert($pubCode === \Synth\Managers\NpcRegistration\ObjectNpcWire::REGISTERED && !array_key_exists('private', $pubDetails[0]), 'public object registration failed');

            $dao = \Synth\Core\DbManager\Dao\NpcDao::current($db);
            $privRow = $dao->row(intval($privDetails[0]['character_id']));
            $pubRow = $dao->row(intval($pubDetails[0]['character_id']));

            // Rechat candidate availability excludes private object NPC, allows public object NPC.
            $assert(!synth_rechat_candidate_available(['state' => ['alive' => true, 'disabled' => false], 'npc' => $privRow, 'identity' => $privateObj]), 'private object should be ineligible for rechat');
            $assert(synth_rechat_candidate_available(['state' => ['alive' => true, 'disabled' => false], 'npc' => $pubRow, 'identity' => $publicObj]), 'public object should remain eligible for rechat');

            // Context 2: player speaks to Secret Skull while Piper stands nearby.
            $assert(synth_protocol_claim_request($db, $base + [
                'type' => 'context', 'request_id' => 'req:ctx-2', 'turn_id' => 'turn:ctx-2', 'context_sequence' => 0,
                'payload' => [
                    'playthrough_id' => $playthrough, 'snapshot_sequence' => 2, 'player' => $player,
                    'target' => $privateObj, 'audience' => [$bystander],
                    'actor_states' => [['actor' => $bystander, 'alive' => true, 'disabled' => false, 'distance' => 110.0, 'position' => ['x' => 10.0, 'y' => 0.0, 'z' => 0.0]]],
                    'world' => ['location' => 'Diamond City Market', 'game_time_ticks' => 5000],
                    'active_quests' => [], 'nearby_items' => [], 'points_of_interest' => [],
                ],
            ])['status'] === 'accepted', 'ctx-2 claim failed');

            $convId = '11111111-2222-4333-8444-555555555555';
            $privateInputEvent = $base + [
                'type' => 'input_text', 'request_id' => 'req:priv-turn', 'turn_id' => 'turn:priv-turn', 'context_sequence' => 2,
                'payload' => [
                    'text' => 'Tell me a secret only we know.',
                    'control' => ['mode' => 'STANDARD', 'model_slot' => 1],
                    'conversation_id' => $convId,
                ],
            ];
            $assert(synth_protocol_claim_request($db, $privateInputEvent)['status'] === 'accepted', 'private turn claim failed');
            \Synth\Bootstrap::set('SYNTH_PROTOCOL_REQUEST_CLAIMED', true);
            \Synth\Bootstrap::set('SYNTH_REQUEST_EVENT', ['json' => $privateInputEvent]);

            // 1. Bind dialogue context: people strips Piper, while own prompt snapshot keeps Piper in actor_states & audience!
            $gameRequest = ['', time(), 5000, '', ''];
            synth_protocol_bind_dialogue_context($db, $privateInputEvent, $gameRequest);
            $peopleField = json_decode((string) $gameRequest[4], true, flags: JSON_THROW_ON_ERROR);
            $assert($peopleField['people'] === '|Sole Survivor|Secret Skull|', 'unexpected private people: ' . $peopleField['people']);
            $structured = json_decode((string) $gameRequest[3], true, flags: JSON_THROW_ON_ERROR);
            $assert(!array_key_exists('audience_snapshot', $structured), 'audience_snapshot leaked on private object turn');
            $assert(count($structured['actor_states'] ?? []) === 1 && $structured['actor_states'][0]['actor']['display_name'] === 'Piper', 'own prompt lost nearby actors');
            $promptSnap = synth_protocol_prompt_snapshot($db);
            $assert(count($promptSnap['audience'] ?? []) === 1 && $promptSnap['audience'][0]['display_name'] === 'Piper', 'prompt snapshot lost nearby audience');

            // 2. Shared conversation ranking is disabled on private object turn.
            $assert(\Synth\Managers\Conversation\ConversationManager::rankSql($db, $privateInputEvent) === null, 'private turn attached shared conversation rankSql');

            // 3. Origin policy forces private = true, rounds = 0, random_narration = false.
            $settings = [
                'RECHAT_H' => 3, 'RECHAT_P' => 100, 'RANDOM_NARATION_CHANCE' => 50,
                'RANDOM_NARRATION_COOLDOWN' => 1, 'RECHAT_ALLOW_ACTIONS' => true,
                'RANDOM_NARATION' => true, 'RECHAT_MODE' => 'conversational',
            ];
            synth_dialogue_capture_origin_policy($db, $privateInputEvent, $settings, 'STANDARD');
            $storedPolicyRow = $db->fetchOne("SELECT policy::text AS policy FROM public.core_dialogue_origin_policy WHERE session_id = 'sess:obj:turn' AND request_id = 'req:priv-turn'");
            $storedPolicy = json_decode((string) $storedPolicyRow['policy'], true, flags: JSON_THROW_ON_ERROR);
            $assert($storedPolicy['private'] === true && $storedPolicy['rounds'] === 0 && $storedPolicy['random_narration'] === false, 'origin policy not forced private');

            // 4. Write player line and private object reply into native history: legacy_session strips bystanders & party and sets hearer_ids!
            $writer = new \Synth\Core\DbManager\Dao\EventWriterDao($db);
            $writer->recordEvent([
                'ts' => time(), 'gamets' => 5000, 'type' => 'inputtext',
                'data' => 'Sole Survivor: Tell me a secret only we know.',
                'sess' => 'web', 'localts' => time(),
                'people' => '|Sole Survivor|Secret Skull|Piper|',
                'location' => 'Diamond City Market', 'party' => '["Piper"]',
            ]);
            $writer->recordEvent([
                'ts' => time(), 'gamets' => 5001, 'type' => 'chat',
                'data' => 'Secret Skull: Only you can hear my whisper.',
                'sess' => 'web', 'localts' => time(),
                'people' => '|Sole Survivor|Secret Skull|Piper|',
                'location' => 'Diamond City Market', 'party' => '["Piper"]',
                'delivery_state' => 'spoken',
            ]);
            $privEvents = $db->fetchAll("SELECT type, people, party FROM public.core_context_event WHERE synth_request_id = 'req:priv-turn' ORDER BY rowid");
            $assert(count($privEvents) === 2, 'expected 2 private context events');
            foreach ($privEvents as $ev) {
                $assert($ev['people'] === '|Sole Survivor|Secret Skull|', 'bystander leaked into core_context_event.people: ' . $ev['people']);
                $assert($ev['party'] === '', 'party leaked into core_context_event.party: ' . $ev['party']);
            }

            // 5. Even if a Rechat trigger arrives with non-private policy passed directly to synth_rechat_reserve_continuation, budget is forced 0 & terminal=private!
            $replyLine = json_encode([
                'schema' => 'synth.response.line.v2', 'protocol_version' => 2, 'type' => 'dialogue',
                'line_id' => 'req:priv-turn:dialogue:1', 'request_id' => 'req:priv-turn', 'turn_id' => 'turn:priv-turn',
                'generation' => $generation, 'game' => 'fo4', 'runtime_variant' => 'flat', 'context_sequence' => 2,
                'payload' => ['speaker' => $privateObj, 'text' => 'Only you can hear my whisper.'],
            ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
            $startLine = json_encode([
                'schema' => 'synth.response.line.v2', 'protocol_version' => 2, 'type' => 'response_start',
                'line_id' => 'req:priv-turn:start', 'request_id' => 'req:priv-turn', 'turn_id' => 'turn:priv-turn',
                'generation' => $generation, 'game' => 'fo4', 'runtime_variant' => 'flat', 'context_sequence' => 2,
                'payload' => ['server_version' => '0.1.0'],
            ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
            $endLine = json_encode([
                'schema' => 'synth.response.line.v2', 'protocol_version' => 2, 'type' => 'response_end',
                'line_id' => 'req:priv-turn:end', 'request_id' => 'req:priv-turn', 'turn_id' => 'turn:priv-turn',
                'generation' => $generation, 'game' => 'fo4', 'runtime_variant' => 'flat', 'context_sequence' => 2,
                'payload' => ['status' => 'complete'],
            ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
            $recordedWire = synth_rechat_record_emitted_route($db, $privateInputEvent, $replyLine, ['listener' => 'Piper']);
            $fullBody = $startLine . $recordedWire . $endLine;
            $conn = $db->getCatalogueSqlConnection();
            pg_query_params($conn, "UPDATE public.core_request_execution SET state='complete', response_body=$1 WHERE session_id=$2 AND request_id=$3",
                ['\\x' . bin2hex($fullBody), $sessionId, 'req:priv-turn']);

            $rechatEvent = $base + [
                'type' => 'trigger', 'request_id' => 'req:priv-rechat', 'turn_id' => 'turn:priv-turn', 'context_sequence' => 2,
                'payload' => [
                    'kind' => 'rechat', 'actor' => $privateObj,
                    'reply_to_request_id' => 'req:priv-turn', 'reply_to_line_id' => 'req:priv-turn:dialogue:1',
                ],
            ];
            $assert(synth_protocol_claim_request($db, $rechatEvent)['status'] === 'accepted', 'rechat claim failed');
            \Synth\Bootstrap::set('SYNTH_PROTOCOL_REQUEST_CLAIMED', true);
            \Synth\Bootstrap::set('SYNTH_REQUEST_EVENT', ['json' => $rechatEvent]);
            $reservation = synth_rechat_reserve_continuation($db, $rechatEvent, [
                'rounds' => 3, 'probability' => 100, 'mode' => 'conversational', 'private' => false,
                'allow_actions' => false, 'random_narration' => true, 'narration_chance' => 50, 'narration_cooldown' => 0,
            ]);
            $assert(intval($reservation['budget']) === 0 && $reservation['terminal_reason'] === 'private' && $reservation['status'] === 'terminal',
                'rechat admission failed to force budget=0 private: ' . json_encode($reservation));

            // 6. Advance snapshot frontier (ctx-3 with Secret Skull + Piper) to verify NativeHistorySql visibility after req:priv-turn:
            // bystander Piper sees 0 private rows, while Secret Skull sees both its player line and its reply!
            $assert(synth_protocol_claim_request($db, $base + [
                'type' => 'context', 'request_id' => 'req:ctx-3', 'turn_id' => 'turn:ctx-3', 'context_sequence' => 0,
                'payload' => [
                    'playthrough_id' => $playthrough, 'snapshot_sequence' => 3, 'player' => $player,
                    'target' => $privateObj, 'audience' => [$bystander],
                    'actor_states' => [['actor' => $bystander, 'alive' => true, 'disabled' => false, 'distance' => 110.0, 'position' => ['x' => 10.0, 'y' => 0.0, 'z' => 0.0]]],
                    'world' => ['location' => 'Diamond City Market', 'game_time_ticks' => 5005],
                    'active_quests' => [], 'nearby_items' => [], 'points_of_interest' => [],
                ],
            ])['status'] === 'accepted', 'ctx-3 claim failed');
            $checkPrivEvent = $base + [
                'type' => 'input_text', 'request_id' => 'req:check-priv', 'turn_id' => 'turn:check-priv', 'context_sequence' => 3,
                'payload' => ['text' => 'Still listening?', 'control' => ['mode' => 'STANDARD', 'model_slot' => 1]],
            ];
            $piperRows = $db->fetchAll(
                synth_protocol_history_cte($db, $checkPrivEvent, 'Piper')
                . " SELECT type, data FROM native_history WHERE type IN ('inputtext', 'chat')"
            );
            $assert($piperRows === [], 'bystander Piper saw private object history: ' . json_encode($piperRows));
            $skullRows = $db->fetchAll(
                synth_protocol_history_cte($db, $checkPrivEvent, 'Secret Skull')
                . " SELECT type, data FROM native_history WHERE type IN ('inputtext', 'chat') ORDER BY history_event_id"
            );
            $assert(count($skullRows) === 2, 'private object NPC lost its own history: ' . json_encode($skullRows));

            // 7. Public object NPC turn (ctx-4): bystanders remain in people & history, origin policy stays public, conversation_id ranks.
            $assert(synth_protocol_claim_request($db, $base + [
                'type' => 'context', 'request_id' => 'req:ctx-4', 'turn_id' => 'turn:ctx-4', 'context_sequence' => 0,
                'payload' => [
                    'playthrough_id' => $playthrough, 'snapshot_sequence' => 4, 'player' => $player,
                    'target' => $publicObj, 'audience' => [$bystander],
                    'actor_states' => [['actor' => $bystander, 'alive' => true, 'disabled' => false, 'distance' => 110.0, 'position' => ['x' => 10.0, 'y' => 0.0, 'z' => 0.0]]],
                    'world' => ['location' => 'Diamond City Market', 'game_time_ticks' => 5010],
                    'active_quests' => [], 'nearby_items' => [], 'points_of_interest' => [],
                ],
            ])['status'] === 'accepted', 'ctx-4 claim failed');
            $publicInputEvent = $base + [
                'type' => 'input_text', 'request_id' => 'req:pub-turn', 'turn_id' => 'turn:pub-turn', 'context_sequence' => 4,
                'payload' => [
                    'text' => 'Say hello to everyone.',
                    'control' => ['mode' => 'STANDARD', 'model_slot' => 1],
                    'conversation_id' => $convId,
                ],
            ];
            $assert(synth_protocol_claim_request($db, $publicInputEvent)['status'] === 'accepted', 'public turn claim failed');
            \Synth\Bootstrap::set('SYNTH_PROTOCOL_REQUEST_CLAIMED', true);
            \Synth\Bootstrap::set('SYNTH_REQUEST_EVENT', ['json' => $publicInputEvent]);

            $pubReq = ['', time(), 5010, '', ''];
            synth_protocol_bind_dialogue_context($db, $publicInputEvent, $pubReq);
            $pubPeople = json_decode((string) $pubReq[4], true, flags: JSON_THROW_ON_ERROR);
            $assert(str_contains($pubPeople['people'], 'Piper'), 'public object turn dropped bystander');
            $assert(\Synth\Managers\Conversation\ConversationManager::rankSql($db, $publicInputEvent) !== null, 'public object turn dropped conversation rankSql');

            synth_dialogue_capture_origin_policy($db, $publicInputEvent, $settings, 'STANDARD');
            $pubPolicyRow = $db->fetchOne("SELECT policy::text AS policy FROM public.core_dialogue_origin_policy WHERE session_id = 'sess:obj:turn' AND request_id = 'req:pub-turn'");
            $pubPolicy = json_decode((string) $pubPolicyRow['policy'], true, flags: JSON_THROW_ON_ERROR);
            $assert($pubPolicy['private'] === false && $pubPolicy['rounds'] === 3, 'public object origin policy mutated');

            $writer->recordEvent([
                'ts' => time(), 'gamets' => 5010, 'type' => 'inputtext',
                'data' => 'Sole Survivor: Say hello to everyone.',
                'sess' => 'web', 'localts' => time(),
                'people' => '|Sole Survivor|Public Skull|Piper|',
                'location' => 'Diamond City Market', 'party' => '["Piper"]',
            ]);

            // Advance snapshot frontier (ctx-5) to verify Piper sees ONLY the public object turn and STILL 0 private rows!
            $assert(synth_protocol_claim_request($db, $base + [
                'type' => 'context', 'request_id' => 'req:ctx-5', 'turn_id' => 'turn:ctx-5', 'context_sequence' => 0,
                'payload' => [
                    'playthrough_id' => $playthrough, 'snapshot_sequence' => 5, 'player' => $player,
                    'target' => $bystander, 'audience' => [$bystander],
                    'actor_states' => [['actor' => $bystander, 'alive' => true, 'disabled' => false, 'distance' => 110.0, 'position' => ['x' => 10.0, 'y' => 0.0, 'z' => 0.0]]],
                    'world' => ['location' => 'Diamond City Market', 'game_time_ticks' => 5020],
                    'active_quests' => [], 'nearby_items' => [], 'points_of_interest' => [],
                ],
            ])['status'] === 'accepted', 'ctx-5 claim failed');
            $ctx5Event = $base + [
                'type' => 'input_text', 'request_id' => 'req:check-5', 'turn_id' => 'turn:check-5', 'context_sequence' => 5,
                'payload' => ['text' => 'Check', 'control' => ['mode' => 'STANDARD', 'model_slot' => 1]],
            ];
            $piperRowsAfter = $db->fetchAll(
                synth_protocol_history_cte($db, $ctx5Event, 'Piper')
                . " SELECT type, data FROM native_history WHERE type IN ('inputtext', 'chat')"
            );
            $assert(count($piperRowsAfter) === 1 && str_contains($piperRowsAfter[0]['data'], 'Say hello to everyone.'),
                'Piper history after public object turn unexpected: ' . json_encode($piperRowsAfter));

            echo "CHILD_PIPELINE_OK\n";
PHP;
        $env = synthTestDatabaseEnvironment(['SYNTH_DB_NAME' => synthTestDatabaseName()]);
        unset($env['PHPUNIT_TEST']);
        $process = proc_open([PHP_BINARY, '-r', $childCode, '--', $serverRoot],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $serverRoot, $env);
        $this->assertIsResource($process);
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);
        $this->assertSame(0, $exit, "Child production pipeline check failed:\nSTDOUT:\n{$stdout}\nSTDERR:\n{$stderr}");
        $this->assertStringContainsString('CHILD_PIPELINE_OK', (string) $stdout);
    }

    public function testPrivateObjectDeliveryReceiptsOrdinarySpectatorAndLegacySessionGuard(): void
    {
        $serverRoot = dirname(__DIR__, 2);
        $childCode = <<<'PHP'
            require $argv[1] . '/vendor/autoload.php';
            require_once $argv[1] . '/lib/autoload.php';
            require_once $argv[1] . '/lib/runtime_bootstrap.php';
            require_once $argv[1] . '/core/dbmanager/legacy_session.php';
            require_once $argv[1] . '/core/dbmanager/dao/UtteranceDao.php';
            require_once $argv[1] . '/managers/ListenerManager/Native/synth_ingress.php';
            require_once $argv[1] . '/managers/MessageHandler/Native/synth_protocol_state.php';
            require_once $argv[1] . '/managers/ContextManager/Native/synth_dialogue_policy.php';
            require_once $argv[1] . '/managers/Conversation/Rechat/synth_rechat_admission.php';
            require_once $argv[1] . '/managers/Conversation/Rechat/synth_rechat_routes.php';

            $assert = static function (bool $cond, string $msg): void {
                if (!$cond) { fwrite(STDERR, "ASSERTION FAILED: $msg\n"); exit(1); }
            };

            $db = new sql();
            \Synth\Bootstrap::set('db', $db);
            $playthrough = 'save:obj:rcpt-001';
            $sessionId = 'sess:obj:rcpt';
            $generation = 6;
            $caps = [
                'dialogue.text',
                'dialogue.turn_ownership',
                'dialogue.rechat.ownership',
                'dialogue.rechat.scene',
                'dialogue.conversation',
                'dialogue.delivery_receipts',
                'control.menu',
                'npc.object.v1',
            ];
            $base = [
                'schema' => 'synth.event.v2',
                'protocol_version' => 2,
                'session_id' => $sessionId,
                'generation' => $generation,
                'game' => 'fo4',
                'runtime_variant' => 'flat',
                'client_version' => '0.1.0',
                'runtime_version' => '1.11.240',
                'capabilities' => $caps,
            ];

            $assert(synth_protocol_claim_request($db, $base + [
                'type' => 'init', 'request_id' => 'req:init', 'turn_id' => 'turn:init',
                'context_sequence' => 0, 'payload' => ['locale' => 'en-US'],
            ])['status'] === 'accepted', 'init claim failed');

            $player = ['form_id' => '0x00000014', 'origin_plugin' => 'Fallout4.esm', 'playthrough_id' => $playthrough, 'display_name' => 'Sole Survivor'];
            $bystander = ['form_id' => '0x00002F1F', 'origin_plugin' => 'Fallout4.esm', 'playthrough_id' => $playthrough, 'display_name' => 'Piper'];
            $privateObj = ['form_id' => '0x0001F2E1', 'origin_plugin' => 'Fallout4.esm', 'playthrough_id' => $playthrough, 'display_name' => 'Secret Skull'];

            $assert(synth_protocol_claim_request($db, $base + [
                'type' => 'context', 'request_id' => 'req:ctx-1', 'turn_id' => 'turn:ctx-1', 'context_sequence' => 0,
                'payload' => [
                    'playthrough_id' => $playthrough, 'snapshot_sequence' => 1, 'player' => $player,
                    'target' => $bystander, 'audience' => [$bystander],
                    'actor_states' => [['actor' => $bystander, 'alive' => true, 'disabled' => false, 'distance' => 120.0, 'position' => ['x' => 10.0, 'y' => 0.0, 'z' => 0.0]]],
                    'active_quests' => [], 'nearby_items' => [], 'points_of_interest' => [],
                ],
            ])['status'] === 'accepted', 'ctx-1 claim failed');

            $regPayload = \Synth\Managers\NpcRegistration\ObjectNpcWire::validatePayload([
                'kind' => 'object', 'action' => 'register', 'playthrough_id' => $playthrough,
                'actor' => $privateObj,
                'binding' => ['ref_plugin' => 'Fallout4.esm', 'ref_id' => '0x0001F2E1', 'base_plugin' => 'Fallout4.esm', 'base_id' => '0x00059B02'],
                'bio' => 'Private object for receipt test.', 'private' => true, 'voice_id' => 'malebrute',
            ]);
            [$regCode] = \Synth\Managers\NpcRegistration\ObjectNpcWire::handle($db, $base + [
                'type' => 'npc_add', 'request_id' => 'req:reg-priv', 'turn_id' => 'turn:reg-priv', 'context_sequence' => 0,
                'payload' => $regPayload,
            ]);
            $assert($regCode === \Synth\Managers\NpcRegistration\ObjectNpcWire::REGISTERED, 'private object register failed');

            $assert(synth_protocol_claim_request($db, $base + [
                'type' => 'context', 'request_id' => 'req:ctx-2', 'turn_id' => 'turn:ctx-2', 'context_sequence' => 0,
                'payload' => [
                    'playthrough_id' => $playthrough, 'snapshot_sequence' => 2, 'player' => $player,
                    'target' => $privateObj, 'audience' => [$bystander],
                    'actor_states' => [['actor' => $bystander, 'alive' => true, 'disabled' => false, 'distance' => 110.0, 'position' => ['x' => 10.0, 'y' => 0.0, 'z' => 0.0]]],
                    'world' => ['location' => 'Diamond City Market', 'game_time_ticks' => 6000],
                    'active_quests' => [], 'nearby_items' => [], 'points_of_interest' => [],
                ],
            ])['status'] === 'accepted', 'ctx-2 claim failed');

            $conn = $db->getCatalogueSqlConnection();

            // 1. Ordinary (non-Spectator) UtteranceDao::recordReceipt() with listener_formid set to bystander Piper:
            // Piper must see [], while Secret Skull sees its own receipted reply.
            $ordEvent = $base + [
                'type' => 'input_text', 'request_id' => 'req:priv-ord', 'turn_id' => 'turn:priv-ord', 'context_sequence' => 2,
                'payload' => ['text' => 'Whisper the ordinary secret.', 'control' => ['mode' => 'STANDARD', 'model_slot' => 1]],
            ];
            $assert(synth_protocol_claim_request($db, $ordEvent)['status'] === 'accepted', 'ordinary turn claim failed');
            \Synth\Bootstrap::set('SYNTH_PROTOCOL_REQUEST_CLAIMED', true);
            \Synth\Bootstrap::set('SYNTH_REQUEST_EVENT', ['json' => $ordEvent]);
            $ordLine = json_encode([
                'schema' => 'synth.response.line.v2', 'protocol_version' => 2, 'type' => 'dialogue',
                'line_id' => 'req:priv-ord:dialogue:1', 'request_id' => 'req:priv-ord', 'turn_id' => 'turn:priv-ord',
                'generation' => $generation, 'game' => 'fo4', 'runtime_variant' => 'flat', 'context_sequence' => 2,
                'payload' => ['speaker' => $privateObj, 'text' => 'ORDINARY PRIVATE SECRET 1111'],
            ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
            $ordRouted = synth_rechat_record_emitted_route($db, $ordEvent, $ordLine, ['listener' => 'Piper', 'listener_formid' => '0x00002F1F', 'role' => 'npc']);
            pg_query($conn, 'BEGIN');
            $ordEnrolled = \Synth\Core\DbManager\Dao\UtteranceDao::enrollEmittedLine($conn, $ordEvent, $ordRouted, 'npc', \Synth\Core\DbManager\Dao\UtteranceDao::DELIVERY_RECEIPTS);
            pg_query($conn, 'COMMIT');
            $assert($ordEnrolled, 'ordinary utterance enrolment failed');

            $ordReceiptEvent = $base + [
                'type' => 'speech_receipt', 'request_id' => 'req:rcpt-ord', 'turn_id' => 'turn:priv-ord', 'context_sequence' => 2,
                'payload' => [
                    'dialogue_request_id' => 'req:priv-ord',
                    'line_id' => 'req:priv-ord:dialogue:1',
                    'character' => $privateObj,
                    'outcome' => 'audio_completed',
                ],
            ];
            $ordRcptClaim = synth_protocol_claim_request($db, $ordReceiptEvent, true);
            $assert($ordRcptClaim['status'] === 'accepted', 'ordinary receipt claim failed');
            \Synth\Bootstrap::set('SYNTH_PROTOCOL_REQUEST_CLAIMED', true);
            \Synth\Bootstrap::set('SYNTH_REQUEST_EVENT', ['json' => $ordReceiptEvent]);
            $ordDao = new \Synth\Core\DbManager\Dao\UtteranceDao($db, $ordRcptClaim['owner'], \Synth\Core\DbManager\Dao\UtteranceDao::DELIVERY_RECEIPTS);
            $ordState = $ordDao->recordReceipt(
                new \Synth\Core\TurnRequest($ordReceiptEvent, synth_protocol_original_context($db, $ordReceiptEvent)),
                $privateObj,
                \Synth\Core\CharacterKey::of($privateObj),
                'spoken',
                static fn(string $text, ?array $ord = null): string => ($ord['speaker'] ?? 'Secret Skull') . ': ' . $text,
                static fn(object $d, array $req): bool => false
            );
            $assert($ordState === 'spoken', 'ordinary receipt state mismatch: ' . $ordState);
            pg_query_params($conn, "UPDATE public.core_request_execution SET state = 'complete' WHERE session_id = $1 AND request_id IN ('req:priv-ord', 'req:rcpt-ord')", [$sessionId]);

            // 2. Spectator-fenced UtteranceDao::recordReceipt() (both spectator_at_issue=true and $spectating=true)
            // with listener_formid set to bystander Piper: must NOT leak a bystander receipt row!
            $assert(synth_protocol_claim_request($db, $base + [
                'type' => 'context', 'request_id' => 'req:ctx-3', 'turn_id' => 'turn:ctx-3', 'context_sequence' => 0,
                'payload' => [
                    'playthrough_id' => $playthrough, 'snapshot_sequence' => 3, 'player' => $player,
                    'target' => $privateObj, 'audience' => [$bystander],
                    'actor_states' => [['actor' => $bystander, 'alive' => true, 'disabled' => false, 'distance' => 110.0, 'position' => ['x' => 10.0, 'y' => 0.0, 'z' => 0.0]]],
                    'world' => ['location' => 'Diamond City Market', 'game_time_ticks' => 6002],
                    'active_quests' => [], 'nearby_items' => [], 'points_of_interest' => [],
                ],
            ])['status'] === 'accepted', 'ctx-3 claim failed');
            $specEvent = $base + [
                'type' => 'input_text', 'request_id' => 'req:priv-spec', 'turn_id' => 'turn:priv-spec', 'context_sequence' => 3,
                'payload' => ['text' => 'Whisper the spectator secret.', 'control' => ['mode' => 'STANDARD', 'model_slot' => 1]],
            ];
            $assert(synth_protocol_claim_request($db, $specEvent)['status'] === 'accepted', 'spectator turn claim failed');
            \Synth\Bootstrap::set('SYNTH_PROTOCOL_REQUEST_CLAIMED', true);
            \Synth\Bootstrap::set('SYNTH_REQUEST_EVENT', ['json' => $specEvent]);
            $specLine = json_encode([
                'schema' => 'synth.response.line.v2', 'protocol_version' => 2, 'type' => 'dialogue',
                'line_id' => 'req:priv-spec:dialogue:1', 'request_id' => 'req:priv-spec', 'turn_id' => 'turn:priv-spec',
                'generation' => $generation, 'game' => 'fo4', 'runtime_variant' => 'flat', 'context_sequence' => 3,
                'payload' => ['speaker' => $privateObj, 'text' => 'SPECTATOR PRIVATE SECRET 4242'],
            ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
            $specRouted = synth_rechat_record_emitted_route($db, $specEvent, $specLine, ['listener' => 'Piper', 'listener_formid' => '0x00002F1F', 'role' => 'npc']);
            pg_query($conn, 'BEGIN');
            $specEnrolled = \Synth\Core\DbManager\Dao\UtteranceDao::enrollEmittedLine($conn, $specEvent, $specRouted, 'npc', \Synth\Core\DbManager\Dao\UtteranceDao::DELIVERY_RECEIPTS);
            pg_query_params($conn, 'UPDATE public.core_dialogue_route SET spectator_at_issue = true WHERE session_id = $1 AND request_id = $2', [$sessionId, 'req:priv-spec']);
            pg_query($conn, 'COMMIT');
            $assert($specEnrolled, 'spectator utterance enrolment failed');

            $specReceiptEvent = $base + [
                'type' => 'speech_receipt', 'request_id' => 'req:rcpt-spec', 'turn_id' => 'turn:priv-spec', 'context_sequence' => 3,
                'payload' => [
                    'dialogue_request_id' => 'req:priv-spec',
                    'line_id' => 'req:priv-spec:dialogue:1',
                    'character' => $privateObj,
                    'outcome' => 'audio_completed',
                ],
            ];
            $specRcptClaim = synth_protocol_claim_request($db, $specReceiptEvent, true);
            $assert($specRcptClaim['status'] === 'accepted', 'spectator receipt claim failed');
            \Synth\Bootstrap::set('SYNTH_PROTOCOL_REQUEST_CLAIMED', true);
            \Synth\Bootstrap::set('SYNTH_REQUEST_EVENT', ['json' => $specReceiptEvent]);
            $specDao = new \Synth\Core\DbManager\Dao\UtteranceDao($db, $specRcptClaim['owner'], \Synth\Core\DbManager\Dao\UtteranceDao::DELIVERY_RECEIPTS);
            $specState = $specDao->recordReceipt(
                new \Synth\Core\TurnRequest($specReceiptEvent, synth_protocol_original_context($db, $specReceiptEvent)),
                $privateObj,
                \Synth\Core\CharacterKey::of($privateObj),
                'spoken',
                static fn(string $text, ?array $ord = null): string => ($ord['speaker'] ?? 'Secret Skull') . ': ' . $text,
                static fn(object $d, array $req): bool => true
            );
            $assert($specState === 'spoken', 'spectator receipt state mismatch: ' . $specState);
            pg_query_params($conn, "UPDATE public.core_request_execution SET state = 'complete' WHERE session_id = $1 AND request_id IN ('req:priv-spec', 'req:rcpt-spec')", [$sessionId]);
            $specHist = $db->fetchAll("SELECT id FROM public.core_history_event WHERE request_id = 'req:priv-spec'");
            $assert($specHist === [], 'spectator receipt wrote history row for private object: ' . json_encode($specHist));

            // 3. legacy_session::insertReceiptHistory defense-in-depth: passing bystander Piper's identity ID in
            // $privateHearers on a private object turn can NEVER widen synth_dialogue_hearer_ids beyond [player, target].
            $piperIdRow = $db->fetchOne("SELECT id FROM public.core_actor_identity WHERE full_form_id = '0x00002F1F' AND playthrough_id = 'save:obj:rcpt-001'");
            $skullIdRow = $db->fetchOne("SELECT id FROM public.core_actor_identity WHERE full_form_id = '0x0001F2E1' AND playthrough_id = 'save:obj:rcpt-001'");
            $piperId = intval($piperIdRow['id']);
            $skullId = intval($skullIdRow['id']);
            pg_query($conn, 'BEGIN');
            $db->insertReceiptHistory($conn, $specEvent, [
                'ts' => time(), 'gamets' => 6003, 'type' => 'chat',
                'data' => 'Secret Skull: WIDEN GUARD TEST 9999',
                'sess' => 'web', 'localts' => time(),
                'people' => '|Sole Survivor|Secret Skull|Piper|',
                'location' => 'Diamond City Market', 'party' => '["Piper"]',
                'delivery_state' => 'spoken',
            ], [$skullId, $piperId]);
            pg_query($conn, 'COMMIT');
            $widenRow = $db->fetchOne("SELECT event_payload->'synth_dialogue_hearer_ids' AS hearers, event_payload->>'people' AS people FROM public.core_history_event WHERE request_id = 'req:priv-spec' ORDER BY id DESC LIMIT 1");
            $widenHearers = json_decode((string) $widenRow['hearers'], true, flags: JSON_THROW_ON_ERROR);
            $assert($widenHearers === [$skullId], 'legacy_session widened private hearers: ' . json_encode($widenHearers));
            $assert($widenRow['people'] === '|Sole Survivor|Secret Skull|', 'legacy_session failed to strip bystander from people: ' . $widenRow['people']);

            // 4. Advance snapshot frontier (ctx-4) and verify via NativeHistorySql / synth_protocol_history_cte():
            // bystander Piper sees [] for BOTH ordinary and Spectator-fenced receipts, while Secret Skull sees its ordinary receipt!
            $assert(synth_protocol_claim_request($db, $base + [
                'type' => 'context', 'request_id' => 'req:ctx-4', 'turn_id' => 'turn:ctx-4', 'context_sequence' => 0,
                'payload' => [
                    'playthrough_id' => $playthrough, 'snapshot_sequence' => 4, 'player' => $player,
                    'target' => $bystander, 'audience' => [$bystander],
                    'actor_states' => [['actor' => $bystander, 'alive' => true, 'disabled' => false, 'distance' => 110.0, 'position' => ['x' => 10.0, 'y' => 0.0, 'z' => 0.0]]],
                    'world' => ['location' => 'Diamond City Market', 'game_time_ticks' => 6005],
                    'active_quests' => [], 'nearby_items' => [], 'points_of_interest' => [],
                ],
            ])['status'] === 'accepted', 'ctx-4 claim failed');
            $checkPiperEvent = $base + [
                'type' => 'input_text', 'request_id' => 'req:check-piper', 'turn_id' => 'turn:check-piper', 'context_sequence' => 4,
                'payload' => ['text' => 'Hear anything?', 'control' => ['mode' => 'STANDARD', 'model_slot' => 1]],
            ];
            $piperRows = $db->fetchAll(
                synth_protocol_history_cte($db, $checkPiperEvent, 'Piper')
                . " SELECT type, data FROM native_history WHERE type IN ('inputtext', 'chat')"
            );
            $assert($piperRows === [], 'bystander Piper saw private object receipt history: ' . json_encode($piperRows));

            $assert(synth_protocol_claim_request($db, $base + [
                'type' => 'context', 'request_id' => 'req:ctx-5', 'turn_id' => 'turn:ctx-5', 'context_sequence' => 0,
                'payload' => [
                    'playthrough_id' => $playthrough, 'snapshot_sequence' => 5, 'player' => $player,
                    'target' => $privateObj, 'audience' => [$bystander],
                    'actor_states' => [['actor' => $bystander, 'alive' => true, 'disabled' => false, 'distance' => 110.0, 'position' => ['x' => 10.0, 'y' => 0.0, 'z' => 0.0]]],
                    'world' => ['location' => 'Diamond City Market', 'game_time_ticks' => 6006],
                    'active_quests' => [], 'nearby_items' => [], 'points_of_interest' => [],
                ],
            ])['status'] === 'accepted', 'ctx-5 claim failed');
            $checkSkullEvent = $base + [
                'type' => 'input_text', 'request_id' => 'req:check-skull', 'turn_id' => 'turn:check-skull', 'context_sequence' => 5,
                'payload' => ['text' => 'Remember?', 'control' => ['mode' => 'STANDARD', 'model_slot' => 1]],
            ];
            $skullRows = $db->fetchAll(
                synth_protocol_history_cte($db, $checkSkullEvent, 'Secret Skull')
                . " SELECT type, data FROM native_history WHERE type = 'chat' ORDER BY history_event_id"
            );
            $assert(count($skullRows) >= 1 && str_contains($skullRows[0]['data'], 'ORDINARY PRIVATE SECRET 1111'),
                'Secret Skull lost its ordinary receipted reply: ' . json_encode($skullRows));

            // 5. legacy_session excludes NARRATOR and INJECTION_LOG modes (matching synth_protocol_event_targets_private_object).
            $narrEvent = $base + [
                'type' => 'input_text', 'request_id' => 'req:narr-mode', 'turn_id' => 'turn:narr-mode', 'context_sequence' => 5,
                'payload' => ['text' => 'Narration line.', 'control' => ['mode' => 'NARRATOR', 'model_slot' => 1]],
            ];
            $assert(synth_protocol_claim_request($db, $narrEvent)['status'] === 'accepted', 'narrator turn claim failed');
            \Synth\Bootstrap::set('SYNTH_PROTOCOL_REQUEST_CLAIMED', true);
            \Synth\Bootstrap::set('SYNTH_REQUEST_EVENT', ['json' => $narrEvent]);
            $writer = new \Synth\Core\DbManager\Dao\EventWriterDao($db);
            $writer->recordEvent([
                'ts' => time(), 'gamets' => 6010, 'type' => 'inputtext',
                'data' => 'Narration line.', 'sess' => 'web', 'localts' => time(),
                'people' => '|Sole Survivor|Secret Skull|Piper|',
                'location' => 'Diamond City Market', 'party' => '["Piper"]',
            ]);
            $narrRow = $db->fetchOne("SELECT event_payload->'synth_dialogue_hearer_ids' AS hearers, event_payload->>'people' AS people FROM public.core_history_event WHERE request_id = 'req:narr-mode'");
            $assert($narrRow['hearers'] === null && str_contains((string) $narrRow['people'], 'Piper'),
                'NARRATOR mode was erroneously treated as private object turn: ' . json_encode($narrRow));

            echo "CHILD_RECEIPT_GUARD_OK\n";
PHP;
        $env = synthTestDatabaseEnvironment(['SYNTH_DB_NAME' => synthTestDatabaseName()]);
        unset($env['PHPUNIT_TEST']);
        $process = proc_open([PHP_BINARY, '-r', $childCode, '--', $serverRoot],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $serverRoot, $env);
        $this->assertIsResource($process);
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);
        $this->assertSame(0, $exit, "Child receipt guard check failed:\nSTDOUT:\n{$stdout}\nSTDERR:\n{$stderr}");
        $this->assertStringContainsString('CHILD_RECEIPT_GUARD_OK', (string) $stdout);
    }

    public function testObjectSettingsOfDefaultsAndStrictBooleans(): void
    {
        $this->assertSame('talk_while_carried', NpcDao::TALK_WHILE_CARRIED);
        $this->assertSame(
            ['private' => false, 'talk_while_carried' => true],
            NpcDao::objectSettingsOf([])
        );
        $this->assertSame(
            ['private' => true, 'talk_while_carried' => true],
            NpcDao::objectSettingsOf(['private' => true])
        );
        $this->assertSame(
            ['private' => false, 'talk_while_carried' => false],
            NpcDao::objectSettingsOf(['talk_while_carried' => false])
        );
        $this->assertSame(
            ['private' => true, 'talk_while_carried' => false],
            NpcDao::objectSettingsOf(['private' => true, 'talk_while_carried' => false])
        );
        $this->assertSame(
            ['private' => false, 'talk_while_carried' => true],
            NpcDao::objectSettingsOf(['private' => 'true', 'talk_while_carried' => 0])
        );
        $this->assertSame(
            ['private' => false, 'talk_while_carried' => true],
            NpcDao::objectSettingsOf(['private' => 1, 'talk_while_carried' => null])
        );

        $this->assertContains('object_npc.settings_changed', NotifyHint::TOPICS);
        $this->assertSame(
            '{"schema":"synth.notify.hint.v1","type":"wake","topic":"object_npc.settings_changed"}',
            NotifyHint::wake('object_npc.settings_changed')
        );
    }

    public function testObjectSettingsWirePayloadAndEditorLiveWakePublisher(): void
    {
        $db = \Synth\Bootstrap::db();
        Database::boot($db);
        $playthrough = 'save:obj:settings-001';
        $this->seedSession($db, 'sess:obj:settings', $playthrough, 4);

        // Register one public object NPC and one ordinary non-object NPC.
        $regPayload = ObjectNpcWire::validatePayload(
            $this->makeRegisterPayload($playthrough, '0x0001F2F1', 'Pocket Lamp', [
                'private' => false,
                'voice_id' => 'maleboston',
            ])
        );
        [$regCode, $regDetails] = ObjectNpcWire::handle($db, $this->makeRegisterEvent('sess:obj:settings', 4, $regPayload));
        $this->assertSame(ObjectNpcWire::REGISTERED, $regCode);
        $this->assertArrayNotHasKey('private', $regDetails[0]);
        $this->assertArrayNotHasKey('talk_while_carried', $regDetails[0]);
        $objectNpcId = intval($regDetails[0]['character_id']);

        $dao = NpcDao::current($db);
        $this->assertSame(
            ['private' => false, 'talk_while_carried' => true],
            $dao->objectSettings($objectNpcId)
        );
        $this->assertNull($dao->objectSettings(999999));

        $dbSettings = synthTestDatabaseSettings();
        $editorConn = DriverManager::getConnection([
            'driver' => 'pgsql',
            'host' => $dbSettings['host'],
            'port' => (int) $dbSettings['port'],
            'dbname' => $dbSettings['dbname'],
            'user' => $dbSettings['user'],
            'password' => $dbSettings['password'],
        ]);
        $editor = new EntityEditor($editorConn);
        $ordinary = $editor->create('npc', ['npc_name' => 'Ordinary Settler']);
        $ordinaryId = intval($ordinary['id']);
        $this->assertNull($dao->objectSettings($ordinaryId));

        // Initial list omits both private and talk_while_carried (defaults).
        $listPayload = ObjectNpcWire::validatePayload([
            'kind' => 'object',
            'action' => 'list',
            'playthrough_id' => $playthrough,
        ]);
        [$listCode, $listed] = ObjectNpcWire::handle($db, $this->makeRegisterEvent('sess:obj:settings', 4, $listPayload));
        $this->assertSame(ObjectNpcWire::LISTED, $listCode);
        $this->assertCount(1, $listed);
        $this->assertArrayNotHasKey('private', $listed[0]);
        $this->assertArrayNotHasKey('talk_while_carried', $listed[0]);

        // Ephemeral loopback listener emulating the internal notify publish endpoint.
        $captureFile = sys_get_temp_dir() . '/synth-notify-capture-' . bin2hex(random_bytes(6)) . '.ndjson';
        $listenerCode = <<<'PHP'
            $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
            if ($server === false) { fwrite(STDERR, $errstr . "\n"); exit(1); }
            $name = stream_socket_get_name($server, false);
            $port = substr($name, strrpos($name, ':') + 1);
            fwrite(STDOUT, $port . "\n");
            fflush(STDOUT);
            stream_set_blocking($server, true);
            $deadline = microtime(true) + 15.0;
            while (microtime(true) < $deadline) {
                $read = [$server];
                $write = null;
                $except = null;
                if (@stream_select($read, $write, $except, 0, 200000) < 1) {
                    continue;
                }
                $client = @stream_socket_accept($server, 1);
                if (!is_resource($client)) {
                    continue;
                }
                stream_set_timeout($client, 1);
                $raw = '';
                while (!str_contains($raw, "\r\n\r\n")) {
                    $chunk = fread($client, 4096);
                    if ($chunk === '' || $chunk === false) { break; }
                    $raw .= $chunk;
                }
                $len = 0;
                if (preg_match('/Content-Length:\s*(\d+)/i', $raw, $m)) {
                    $len = (int) $m[1];
                }
                $parts = explode("\r\n\r\n", $raw, 2);
                $body = $parts[1] ?? '';
                while (strlen($body) < $len) {
                    $chunk = fread($client, $len - strlen($body));
                    if ($chunk === '' || $chunk === false) { break; }
                    $body .= $chunk;
                }
                file_put_contents($argv[1], trim($body) . "\n", FILE_APPEND);
                fwrite($client, "HTTP/1.1 204 No Content\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
                fclose($client);
            }
            fclose($server);
PHP;
        $listener = proc_open(
            [PHP_BINARY, '-r', $listenerCode, '--', $captureFile],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        $this->assertIsResource($listener);
        fclose($pipes[0]);
        stream_set_timeout($pipes[1], 5);
        $port = trim((string) fgets($pipes[1]));
        $this->assertMatchesRegularExpression('/^\d+$/', $port, 'Notify capture listener did not report a port.');

        $previousPort = getenv('SYNTH_NOTIFY_INTERNAL_PORT');
        putenv('SYNTH_NOTIFY_INTERNAL_PORT=' . $port);
        $readPublished = static function () use ($captureFile): array {
            if (!is_file($captureFile)) {
                return [];
            }
            $lines = file($captureFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

            return is_array($lines) ? $lines : [];
        };

        try {
            $baseMeta = [
                'source' => 'synth',
                'game' => 'fo4',
                'object_npc' => true,
                'private' => false,
            ];

            // 1. Unchanged settings (adding explicit default talk_while_carried: true + unrelated portrait) publishes nothing.
            $editor->update('npc', [(string) $objectNpcId], [
                'metadata' => $baseMeta + ['talk_while_carried' => true, 'portrait' => 'profile/lamp.png'],
            ]);
            $this->assertSame([], $readPublished());

            // 2. Non-metadata update on an object NPC publishes nothing.
            $editor->update('npc', [(string) $objectNpcId], [
                'npc_static_bio' => 'Still a weathered pocket lamp.',
            ]);
            $this->assertSame([], $readPublished());

            // 3. Metadata update on an ordinary non-object NPC publishes nothing even with private/talk_while_carried keys.
            $editor->update('npc', [(string) $ordinaryId], [
                'metadata' => ['private' => true, 'talk_while_carried' => false],
            ]);
            $this->assertSame([], $readPublished());

            // 4. Disabling talk_while_carried on the object NPC publishes one content-free wake and emits false in objectNpcs/LISTED.
            $editor->update('npc', [(string) $objectNpcId], [
                'metadata' => $baseMeta + ['talk_while_carried' => false],
            ]);
            $this->assertSame(['{"topic":"object_npc.settings_changed"}'], $readPublished());
            $this->assertSame(
                ['private' => false, 'talk_while_carried' => false],
                $dao->objectSettings($objectNpcId)
            );
            $listedDisabled = $dao->objectNpcs($playthrough, ObjectNpcWire::MAX_PER_PLAYTHROUGH);
            $this->assertCount(1, $listedDisabled);
            $this->assertArrayNotHasKey('private', $listedDisabled[0]);
            $this->assertFalse($listedDisabled[0]['talk_while_carried']);

            [$wireCode, $wireDisabled] = ObjectNpcWire::handle($db, $this->makeRegisterEvent('sess:obj:settings', 4, $listPayload));
            $this->assertSame(ObjectNpcWire::LISTED, $wireCode);
            $this->assertSame($listedDisabled, $wireDisabled);

            // 5. Re-saving the exact same disabled settings publishes nothing.
            $editor->update('npc', [(string) $objectNpcId], [
                'metadata' => $baseMeta + ['talk_while_carried' => false, 'note' => 'unchanged'],
            ]);
            $this->assertCount(1, $readPublished());

            // 6. Toggling private on and talk_while_carried back on publishes one more wake and omits talk_while_carried in LISTED.
            $editor->update('npc', [(string) $objectNpcId], [
                'metadata' => [
                    'source' => 'synth',
                    'game' => 'fo4',
                    'object_npc' => true,
                    'private' => true,
                    'talk_while_carried' => true,
                ],
            ]);
            $this->assertSame(
                ['{"topic":"object_npc.settings_changed"}', '{"topic":"object_npc.settings_changed"}'],
                $readPublished()
            );
            $this->assertSame(
                ['private' => true, 'talk_while_carried' => true],
                $dao->objectSettings($objectNpcId)
            );
            $listedRestored = $dao->objectNpcs($playthrough, ObjectNpcWire::MAX_PER_PLAYTHROUGH);
            $this->assertCount(1, $listedRestored);
            $this->assertTrue($listedRestored[0]['private']);
            $this->assertArrayNotHasKey('talk_while_carried', $listedRestored[0]);
        } finally {
            putenv($previousPort === false ? 'SYNTH_NOTIFY_INTERNAL_PORT' : 'SYNTH_NOTIFY_INTERNAL_PORT=' . $previousPort);
            $editorConn->close();
            proc_terminate($listener);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($listener);
            @unlink($captureFile);
        }
    }
}
