<?php

declare(strict_types=1);

namespace Synth\Tests\VisualContext;

use Synth\Bootstrap;
use Synth\Core\DbManager\Database;
use Synth\Core\Entities\System\VisualContext;
use Synth\Managers\ConfigManager\ConfigManager;
use Synth\Managers\DialogueManager\TurnContext;
use Synth\Managers\PromptManager\TurnPromptBuilder;
use Synth\Managers\VisualContext\CaptureProcessor;
use Synth\Managers\VisualContext\VisionLooks;

require_once dirname(__DIR__) . '/Fixtures/DatabaseTestCase.php';
require_once dirname(__DIR__, 2) . '/lib/data_functions.php';
require_once dirname(__DIR__, 2) . '/drivers/tts/Native/media_store.php';
require_once dirname(__DIR__, 2) . '/managers/VisualContext/Native/visual_context.php';
require_once dirname(__DIR__, 2) . '/managers/VisualContext/Native/visual_context_request.php';
require_once dirname(__DIR__, 2) . '/managers/MessageHandler/Native/synth_protocol_state.php';

/**
 * Verifies SYNTH P7-SCENE-VISION parity with CHIM 4:
 * - VisionLooks writer/reader key parity (place + NPC, unknown normalization, duplicate-name NPC disambiguation)
 * - Isolated Afterglow portrait uploads are never blocked when VISION_BACKGROUND_NPCS/PLACES are off
 * - Background place/NPC vision gates (disabled 409, known 200 skip, UNSEEN guard)
 * - Live scene observation (posture, furniture, sneaking, weapon drawn, Power Armor, combat, conversation_held)
 * - TurnPromptBuilder injects stored looks + live scene observation + enriched world into the volatile
 *   post-history system message while keeping messages[0] byte-identical across turns.
 */
final class SceneVisionParityTest extends \DatabaseTestCase
{
    /** @var list<string> */
    private array $tempFiles = [];

    public function setUp(): void
    {
        parent::setUp();
        $db = new \sql();
        Bootstrap::set('db', $db);
        Database::bootWith(\Synth\Core\Doctrine\EntityManagerFactory::forSharedSession($db));
        ConfigManager::reset();
        synth_protocol_reset_context_cache();
    }

    public function tearDown(): void
    {
        foreach ($this->tempFiles as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
        $this->tempFiles = [];
        synth_protocol_reset_context_cache();
        foreach ([
            'SYNTH_NAME', 'PLAYER_NAME', 'SYNTH_PERS', 'PROMPT_HEAD', 'COMMAND_PROMPT',
            'SYNTH_BACKGROUND', 'SYNTH_PERSONALITY', 'SYNTH_APPEARANCE', 'SYNTH_OCCUPATION',
            'SYNTH_SKILLS', 'SYNTH_SPEECHSTYLE', 'SYNTH_GOALS', 'SYNTH_REQUEST_EVENT',
            'SYNTH_PLAYER_IDENTITY', 'SYNTH_INPUT_TARGET_IDENTITY', 'SYNTH_TURN_ACTOR_STATES',
            'SYNTH_TURN_WORLD_STATE', 'SYNTH_CORE_CURRENT_NPC_DATA', 'SYNTH_CORE_CURRENT_PROFILE_DATA',
            'PROMPT_NEARBY_SECTIONS', 'PROMPT_ACTIONS_LIST', 'WORLDKNOWLEDGE_HINT',
            'PROMPT_HEAD_MARKDOWN_ENABLED', 'TTSFUNCTION', 'PROFILE_PROMPT',
        ] as $key) {
            Bootstrap::forget($key);
        }
        parent::tearDown();
    }

    // -------------------------------------------------------------------------
    // 1. VisionLooks Read/Write Key Parity & Disambiguation
    // -------------------------------------------------------------------------

    public function testVisionLooksPlaceAndNpcReadWriteKeyParityAndDisambiguation(): void
    {
        $db = Bootstrap::db();

        // Unknown worldspace/location normalization matches WorldManager::isUnknown().
        self::assertSame('commonwealth|sanctuary hills', VisionLooks::placeKey('  Commonwealth ', ' Sanctuary Hills '));
        self::assertSame('|root cellar', VisionLooks::placeKey('Unknown', 'Root Cellar'));
        self::assertSame('|root cellar', VisionLooks::placeKey('', 'Root Cellar'));
        self::assertSame('', VisionLooks::placeKey('Commonwealth', 'Unknown'));
        self::assertSame('', VisionLooks::placeKey('Commonwealth', 'None'));
        self::assertTrue(VisionLooks::isUnseenResponse('UNSEEN'));
        self::assertTrue(VisionLooks::isUnseenResponse("  unseen. \n"));
        self::assertFalse(VisionLooks::isUnseenResponse('Sunlit pre-war cul-de-sac with rusted blue roofs.'));

        // Writing a place look is immediately found by placeLook() and promptSection().
        $captureId = $this->insertVisualCaptureRow($db, 'cap-place-parity-1', 'Commonwealth', 'Sanctuary Hills');
        VisionLooks::recordPlace(
            'Commonwealth',
            'Sanctuary Hills',
            'Sunlit pre-war cul-de-sac with collapsed carports, rusted turquoise siding, and a quiet creek bridge.',
            $captureId
        );

        $place = VisionLooks::placeLook('Commonwealth', 'Sanctuary Hills');
        self::assertNotNull($place);
        self::assertSame('commonwealth|sanctuary hills', $place['key']);
        self::assertStringContainsString('collapsed carports', $place['text']);

        // UNSEEN never overwrites a stored place look.
        VisionLooks::recordPlace('Commonwealth', 'Sanctuary Hills', 'UNSEEN.', $captureId);
        $afterUnseen = VisionLooks::placeLook('Commonwealth', 'Sanctuary Hills');
        self::assertNotNull($afterUnseen);
        self::assertStringContainsString('collapsed carports', $afterUnseen['text']);

        // Two NPCs sharing the same display name ("Settler"): exact NPC ID reads the right look.
        $settlerA = $this->seedNpcWithIdentity($db, 'Settler', '0x000AA001', 'Fallout4.esm', 'save-p7-key');
        $settlerB = $this->seedNpcWithIdentity($db, 'Settler', '0x000AA002', 'Fallout4.esm', 'save-p7-key');

        $capNpcA = $this->insertVisualCaptureRow($db, 'cap-npc-a', 'Commonwealth', 'Sanctuary Hills');
        $capNpcB = $this->insertVisualCaptureRow($db, 'cap-npc-b', 'Commonwealth', 'Sanctuary Hills');
        self::assertTrue(VisionLooks::recordNpc($settlerA['npc_id'], 'save-p7-key', 'Settler', 'Greasy flannel shirt and faded blue cap.', 'Flannel Shirt', $capNpcA));
        self::assertTrue(VisionLooks::recordNpc($settlerB['npc_id'], 'save-p7-key', 'Settler', 'Weathered leather duster with welding goggles.', 'Leather Duster', $capNpcB));

        $lookB = VisionLooks::npcLook($settlerB['npc_id'], 'save-p7-key');
        self::assertNotNull($lookB);
        self::assertStringContainsString('welding goggles', $lookB['text']);
        self::assertSame('Leather Duster', $lookB['worn']);

        // promptSection() bound via SYNTH_CORE_CURRENT_NPC_DATA selects Settler B, not Settler A.
        Bootstrap::set('SYNTH_CORE_CURRENT_NPC_DATA', ['id' => $settlerB['npc_id'], 'npc_name' => 'Settler']);
        $section = VisionLooks::promptSection(
            ['worldspace' => 'Commonwealth', 'location' => 'Sanctuary Hills'],
            'Settler',
            'save-p7-key',
            1800
        );
        self::assertStringContainsString('# KEPT LOOKS', $section);
        self::assertStringContainsString('collapsed carports', $section);
        self::assertStringContainsString('welding goggles', $section);
        self::assertStringNotContainsString('Greasy flannel shirt', $section);
    }

    // -------------------------------------------------------------------------
    // 2. Isolated Portrait NOT Blocked When VISION_BACKGROUND_NPCS=false & Gates
    // -------------------------------------------------------------------------

    public function testIsolatedPortraitUploadSucceedsWhenBackgroundVisionSettingsAreOff(): void
    {
        $db = Bootstrap::db();
        $enginePath = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR;

        // Explicitly disable both background vision toggles.
        $this->setGeneralSetting($db, 'VISION_BACKGROUND_NPCS', 'false');
        $this->setGeneralSetting($db, 'VISION_BACKGROUND_PLACES', 'false');
        ConfigManager::reset();
        self::assertFalse(VisionLooks::backgroundNpcsEnabled());
        self::assertFalse(VisionLooks::backgroundPlacesEnabled());

        $sessionId = 'sess-p7-isolated-1';
        $playthroughId = 'save-p7-isolated';
        $npc = $this->seedNpcWithIdentity($db, 'Piper', '0x00002F1F', 'Fallout4.esm', $playthroughId);
        $this->seedRuntimeSessionAndContext($db, $sessionId, $playthroughId, 1, 1, $npc['actor_identity_id']);

        // Publish a real 512x768 JPEG via media_store and reserve the isolated portrait upload.
        $jpegBytes = $this->makeTestJpeg(512, 768);
        $published = synth_media_publish_bytes($enginePath, $jpegBytes, 'image/jpeg');
        $this->tempFiles[] = $published['path'];
        $this->tempFiles[] = $published['path'] . '.json';

        $captureId = 'cap-isolated-piper-1';
        $mediaRef = [
            'schema' => 'synth.media.v1',
            'media_id' => $published['media_id'],
            'content_type' => 'image/jpeg',
            'sha256' => $published['sha256'],
            'size' => $published['size'],
        ];
        // Mark media object ready in core_media_object and reserve isolated upload in core_portrait_upload.
        synth_media_register($db, $published, [
            'request_id' => 'req-iso-1',
            'turn_id' => 'turn-iso-1',
            'generation' => 1,
            'speaker_identity_id' => $npc['actor_identity_id'],
        ]);
        $conn = Database::getEntityManager()->getConnection();
        $conn->executeStatement(
            "INSERT INTO public.core_portrait_upload (session_id, generation, capture_id, media_id, active, expires_at)
             VALUES (?, 1, ?, ?, TRUE, clock_timestamp() + interval '5 minutes')",
            [$sessionId, $captureId, $published['media_id']]
        );

        $request = [
            'schema' => 'synth.visual_context.capture.v2',
            'protocol_version' => 2,
            'session_id' => $sessionId,
            'request_id' => 'req-iso-1',
            'turn_id' => 'turn-iso-1',
            'generation' => 1,
            'game' => 'fo4',
            'runtime_variant' => 'flat',
            'capture_id' => $captureId,
            'interaction_mode' => 'npc_portrait',
            'perspective' => 'isolated',
            'media' => $mediaRef,
            'world' => [
                'location' => 'Sanctuary Hills',
                'worldspace' => 'Commonwealth',
                'cell_form_id' => '',
                'worldspace_form_id' => '',
                'weather' => 'Clear',
                'interior' => false,
                'game_time_ticks' => 50000,
            ],
            'subject' => [
                'form_id' => '0x00002F1F',
                'origin_plugin' => 'Fallout4.esm',
                'playthrough_id' => $playthroughId,
                'display_name' => 'Piper',
            ],
            'nearby_actors' => [],
            'visual_type' => 'actor',
            'visual_key' => '',
            'context_sequence' => 1,
            'only_if_missing' => true,
        ];

        $validated = synth_visual_validate_request($request);
        $recordId = 0;
        [$status, $ok, $extra] = (new CaptureProcessor($enginePath, $db))->process($validated, $recordId);

        self::assertSame(200, $status);
        self::assertTrue($ok);
        self::assertGreaterThan(0, $recordId);
        $committedMediaId = (string) ($extra['portrait_media']['media_id'] ?? '');
        self::assertNotEmpty($committedMediaId);
        self::assertArrayNotHasKey('code', $extra);

        // Track the cropped portrait media file for cleanup.
        try {
            $portraitResolved = synth_media_resolve($enginePath, $committedMediaId, ['image/jpeg']);
            $this->tempFiles[] = $portraitResolved['path'];
            $this->tempFiles[] = $portraitResolved['path'] . '.json';
        } catch (\Throwable $cleanupError) {
            self::assertNotSame('', $cleanupError->getMessage());
        }

        // A second isolated capture with only_if_missing=true must keep the existing portrait under the NPC row lock,
        // return portrait_kept with the original committed portrait_media.media_id, publish no derivative JPEG,
        // release the unused uploaded capture image, and add no PipVision gallery row.
        $galleryBefore = count((new \Synth\Managers\VisualContext\PipVisionGallery($enginePath))->items());
        $secondBytes = $this->makeTestJpeg(512, 768);
        // Make distinct bytes so the second upload has a distinct media_id from the first upload and committed portrait.
        $secondImg = imagecreatetruecolor(512, 768);
        imagefilledrectangle($secondImg, 0, 0, 511, 767, imagecolorallocate($secondImg, 180, 60, 40));
        ob_start();
        imagejpeg($secondImg, null, 72);
        $secondBytes = (string) ob_get_clean();
        imagedestroy($secondImg);
        $secondPublished = synth_media_publish_bytes($enginePath, $secondBytes, 'image/jpeg');
        $this->tempFiles[] = $secondPublished['path'];
        $this->tempFiles[] = $secondPublished['path'] . '.json';
        synth_media_register($db, $secondPublished, [
            'request_id' => 'req-iso-2',
            'turn_id' => 'turn-iso-1',
            'generation' => 1,
            'speaker_identity_id' => $npc['actor_identity_id'],
        ]);
        $secondCaptureId = 'cap-isolated-piper-kept-2';
        $conn->executeStatement(
            "INSERT INTO public.core_portrait_upload (session_id, generation, capture_id, media_id, active, expires_at)
             VALUES (?, 1, ?, ?, TRUE, clock_timestamp() + interval '5 minutes')",
            [$sessionId, $secondCaptureId, $secondPublished['media_id']]
        );
        $mediaCountBeforeKept = (int) $conn->fetchOne('SELECT COUNT(*) FROM public.core_media_object');
        $keptRequest = $request;
        $keptRequest['capture_id'] = $secondCaptureId;
        $keptRequest['request_id'] = 'req-iso-2';
        $keptRequest['turn_id'] = 'turn-iso-1';
        $keptRequest['media'] = [
            'schema' => 'synth.media.v1',
            'media_id' => $secondPublished['media_id'],
            'content_type' => 'image/jpeg',
            'sha256' => $secondPublished['sha256'],
            'size' => $secondPublished['size'],
        ];
        $keptValidated = synth_visual_validate_request($keptRequest);
        $keptRecordId = 0;
        [$keptStatus, $keptOk, $keptExtra] = (new CaptureProcessor($enginePath, $db))->process($keptValidated, $keptRecordId);

        self::assertSame(200, $keptStatus);
        self::assertTrue($keptOk);
        self::assertSame('portrait_kept', $keptExtra['code'] ?? null);
        self::assertSame($committedMediaId, $keptExtra['portrait_media']['media_id'] ?? null);
        self::assertFalse(\Synth\Managers\VisualContext\PortraitAppearance::applies($keptValidated, $keptExtra));
        // No new PipVision gallery row and unused upload released without publishing any derivative.
        self::assertSame($galleryBefore, count((new \Synth\Managers\VisualContext\PipVisionGallery($enginePath))->items()));
        self::assertLessThan($mediaCountBeforeKept, (int) $conn->fetchOne('SELECT COUNT(*) FROM public.core_media_object'));
        self::assertFalse(is_file($secondPublished['path']));
        // Replay of the kept capture_id still returns the stored portrait_kept answer.
        $replayRecordId = 0;
        [$replayStatus, $replayOk, $replayExtra] = (new CaptureProcessor($enginePath, $db))->process($keptValidated, $replayRecordId);
        self::assertSame(200, $replayStatus);
        self::assertTrue($replayOk);
        self::assertTrue($replayExtra['replayed'] ?? false);
        self::assertSame('portrait_kept', $replayExtra['code'] ?? null);
        self::assertSame($committedMediaId, $replayExtra['portrait_media']['media_id'] ?? null);

        // Flat first-person only_if_missing=true still reports HTTP 409 portrait_exists (unchanged contract).
        $fpRequest = $request;
        $fpRequest['capture_id'] = 'cap-fp-piper-exists-3';
        $fpRequest['request_id'] = 'req-fp-3';
        $fpRequest['perspective'] = 'first_person';
        $fpValidated = synth_visual_validate_request($fpRequest);
        try {
            $fpRecordId = 0;
            (new CaptureProcessor($enginePath, $db))->process($fpValidated, $fpRecordId);
            self::fail('Expected 409 portrait_exists for flat first_person only_if_missing');
        } catch (\SynthVisualRequestException $e) {
            self::assertSame(409, $e->httpStatus);
            self::assertSame('portrait_exists', $e->errorCode);
        }

        $storedMeta = json_decode((string) $conn->fetchOne(
            'SELECT metadata FROM public.core_npc WHERE id = ?',
            [$npc['npc_id']]
        ), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($committedMediaId, $storedMeta['portrait_media_id'] ?? null);

        // Kept-media lookup must require a valid file on disk AND a ready registry row (same check as media delivery).
        if (isset($portraitResolved['path']) && is_file($portraitResolved['path'])) {
            $galleryBeforeMissing = count((new \Synth\Managers\VisualContext\PipVisionGallery($enginePath))->items());
            $missingBackup = $portraitResolved['path'] . '.missing-check';
            self::assertTrue(rename($portraitResolved['path'], $missingBackup));
            try {
                $thirdImg = imagecreatetruecolor(512, 768);
                imagefilledrectangle($thirdImg, 0, 0, 511, 767, imagecolorallocate($thirdImg, 90, 140, 60));
                ob_start();
                imagejpeg($thirdImg, null, 74);
                $thirdBytes = (string) ob_get_clean();
                imagedestroy($thirdImg);
                $thirdPublished = synth_media_publish_bytes($enginePath, $thirdBytes, 'image/jpeg');
                $this->tempFiles[] = $thirdPublished['path'];
                $this->tempFiles[] = $thirdPublished['path'] . '.json';
                synth_media_register($db, $thirdPublished, [
                    'request_id' => 'req-iso-4',
                    'turn_id' => 'turn-iso-1',
                    'generation' => 1,
                    'speaker_identity_id' => $npc['actor_identity_id'],
                ]);
                $thirdCaptureId = 'cap-isolated-piper-kept-missing-4';
                $conn->executeStatement(
                    "INSERT INTO public.core_portrait_upload (session_id, generation, capture_id, media_id, active, expires_at)
                     VALUES (?, 1, ?, ?, TRUE, clock_timestamp() + interval '5 minutes')",
                    [$sessionId, $thirdCaptureId, $thirdPublished['media_id']]
                );
                $missingReq = $request;
                $missingReq['capture_id'] = $thirdCaptureId;
                $missingReq['request_id'] = 'req-iso-4';
                $missingReq['media'] = [
                    'schema' => 'synth.media.v1',
                    'media_id' => $thirdPublished['media_id'],
                    'content_type' => 'image/jpeg',
                    'sha256' => $thirdPublished['sha256'],
                    'size' => $thirdPublished['size'],
                ];
                $missingRecordId = 0;
                [$missingStatus, $missingOk, $missingExtra] = (new CaptureProcessor($enginePath, $db))->process(
                    synth_visual_validate_request($missingReq),
                    $missingRecordId
                );
                self::assertSame(200, $missingStatus);
                self::assertTrue($missingOk);
                self::assertSame('portrait_kept', $missingExtra['code'] ?? null);
                self::assertArrayNotHasKey('portrait_media', $missingExtra);
                self::assertSame($galleryBeforeMissing, count((new \Synth\Managers\VisualContext\PipVisionGallery($enginePath))->items()));
            } finally {
                rename($missingBackup, $portraitResolved['path']);
            }
        }

        // Background place_describe is still properly gated with 409 when VISION_BACKGROUND_PLACES=false.
        $placeRequest = $request;
        $placeRequest['capture_id'] = 'cap-bg-place-disabled-1';
        $placeRequest['request_id'] = 'req-bg-place-1';
        $placeRequest['turn_id'] = 'turn-bg-place-1';
        $placeRequest['interaction_mode'] = VisionLooks::PLACE_MODE;
        $placeRequest['perspective'] = 'first_person';
        $placeRequest['visual_type'] = 'scene';
        unset($placeRequest['subject']);

        try {
            $bgRecordId = 0;
            (new CaptureProcessor($enginePath, $db))->process($placeRequest, $bgRecordId);
            self::fail('Expected place_vision_disabled when VISION_BACKGROUND_PLACES=false');
        } catch (\SynthVisualRequestException $e) {
            self::assertSame(409, $e->httpStatus);
            self::assertSame('place_vision_disabled', $e->errorCode);
        }

        // When VISION_BACKGROUND_PLACES=true and Sanctuary Hills already has a look, CaptureProcessor returns place_known without calling ITT.
        $this->setGeneralSetting($db, 'VISION_BACKGROUND_PLACES', 'true');
        ConfigManager::reset();
        $existingCapId = $this->insertVisualCaptureRow($db, 'cap-known-place-seed', 'Commonwealth', 'Sanctuary Hills');
        VisionLooks::recordPlace('Commonwealth', 'Sanctuary Hills', 'Pre-war suburban street lined with yellow houses.', $existingCapId);

        $placeRequest['capture_id'] = 'cap-bg-place-known-1';
        $knownRecordId = 0;
        [$knownStatus, $knownOk, $knownExtra] = (new CaptureProcessor($enginePath, $db))->process($placeRequest, $knownRecordId);
        self::assertSame(200, $knownStatus);
        self::assertTrue($knownOk);
        self::assertSame('place_known', $knownExtra['code'] ?? null);
        self::assertSame(0, $knownRecordId);
    }

    // -------------------------------------------------------------------------
    // 3. Live Scene Observation (CHIM 4 SceneObservation Parity)
    // -------------------------------------------------------------------------

    public function testLiveSceneObservationPhrasingPowerArmorConversationHoldAndSpectator(): void
    {
        $playerIdentity = [
            'form_id' => '0x00000014',
            'origin_plugin' => 'Fallout4.esm',
            'playthrough_id' => 'save-p7-scene',
            'display_name' => 'Nate',
        ];
        $piperIdentity = [
            'form_id' => '0x00002F1F',
            'origin_plugin' => 'Fallout4.esm',
            'playthrough_id' => 'save-p7-scene',
            'display_name' => 'Piper',
        ];
        $actorStates = [
            [
                'actor' => $playerIdentity,
                'alive' => true,
                'sex' => 'male',
                'race' => 'Human',
                'posture' => 'normal',
                'in_power_armor' => true,
                'sneaking' => true,
                'weapon_drawn' => true,
                'in_combat' => false,
                'health_percent' => 60.0,
                'health_percent_available' => true,
                'actor_condition' => [
                    'observation' => 'observed',
                    'radiation_percent' => 25.0,
                    'crippled_limbs' => ['left_leg'],
                    'addictions' => [],
                    'effects' => [],
                    'truncated' => false,
                ],
            ],
            [
                'actor' => $piperIdentity,
                'alive' => true,
                'life_state' => 'restrained',
                'conversation_held' => true, // MUST NOT report "restrained and cannot move freely"!
                'posture' => 'sitting',
                'furniture' => 'Red Leather Armchair',
                'in_power_armor' => false,
                'sneaking' => false,
                'weapon_drawn' => true,
                'in_combat' => false,
                'health_percent' => 45.0,
                'health_percent_available' => true,
                'action_points_percent' => 80.0,
                'action_points_percent_available' => true,
            ],
            [
                'actor' => [
                    'form_id' => '0x0001CA7D',
                    'origin_plugin' => 'Fallout4.esm',
                    'playthrough_id' => 'save-p7-scene',
                    'display_name' => 'Codsworth',
                ],
                'alive' => true,
                'posture' => 'normal',
                'in_combat' => true,
                'combat_target' => ['observation' => 'identified', 'actor' => ['display_name' => 'Radroach']],
                'weapon_drawn' => false,
            ],
        ];

        $obs = synthBuildLiveSceneObservation($actorStates, $playerIdentity, $piperIdentity, false, false);

        self::assertStringContainsString('You are sitting (Red Leather Armchair).', $obs['speaker_activity']);
        self::assertStringContainsString('Your weapon is drawn and ready.', $obs['speaker_activity']);
        self::assertStringNotContainsString('restrained', $obs['speaker_activity']);
        self::assertContains('- Health: Badly wounded', $obs['speaker_condition']);
        self::assertContains('- Action Points: Ready', $obs['speaker_condition']);

        self::assertStringContainsString('<scene_observation>', $obs['scene_observation']);
        self::assertStringContainsString('Nate (male Human): in Power Armor, sneaking, weapon drawn; wounded; 25% irradiated; crippled left leg', $obs['scene_observation']);
        self::assertStringContainsString('- Codsworth: in combat with Radroach', $obs['scene_observation']);

        // Spectator mode omits the player from <scene_observation> while keeping nearby actors.
        $spectatorObs = synthBuildLiveSceneObservation($actorStates, $playerIdentity, $piperIdentity, true, false);
        self::assertStringNotContainsString('Nate', $spectatorObs['scene_observation']);
        self::assertStringContainsString('Codsworth: in combat with Radroach', $spectatorObs['scene_observation']);
    }

    // -------------------------------------------------------------------------
    // 4. TurnPromptBuilder Full Injection & Byte-Identical Prefix Caching
    // -------------------------------------------------------------------------

    public function testTurnPromptBuilderInjectsLooksAndLiveSceneIntoVolatileSystemWithoutBustingPrefix(): void
    {
        $db = Bootstrap::db();
        $playthroughId = 'save-p7-prompt';
        $npc = $this->seedNpcWithIdentity($db, 'Piper', '0x00002F1F', 'Fallout4.esm', $playthroughId);

        // Store both a place look and an NPC look in core_vision_look.
        $placeCap = $this->insertVisualCaptureRow($db, 'cap-prompt-place', 'Commonwealth', 'Sanctuary Hills');
        $npcCap = $this->insertVisualCaptureRow($db, 'cap-prompt-npc', 'Commonwealth', 'Sanctuary Hills');
        VisionLooks::recordPlace('Commonwealth', 'Sanctuary Hills', 'Rusted pre-war cul-de-sac under a bright autumn sky.', $placeCap);
        VisionLooks::recordNpc($npc['npc_id'], $playthroughId, 'Piper', 'Red leather trench coat, press cap, and smudged ink on her cheek.', 'Red Leather Trench Coat', $npcCap);

        $playerIdentity = [
            'form_id' => '0x00000014',
            'origin_plugin' => 'Fallout4.esm',
            'playthrough_id' => $playthroughId,
            'display_name' => 'Nate',
        ];
        $targetIdentity = [
            'form_id' => '0x00002F1F',
            'origin_plugin' => 'Fallout4.esm',
            'playthrough_id' => $playthroughId,
            'display_name' => 'Piper',
        ];

        Bootstrap::set('SYNTH_NAME', 'Piper');
        Bootstrap::set('PLAYER_NAME', 'Nate');
        Bootstrap::set('PROMPT_HEAD', 'Roleplay as Piper Wright.');
        Bootstrap::set('SYNTH_PERS', 'Piper Wright, reporter for Publick Occurrences.');
        Bootstrap::set('SYNTH_BACKGROUND', 'Investigative journalist from Diamond City.');
        Bootstrap::set('SYNTH_SPEECHSTYLE', 'Sharp, witty, and direct.');
        Bootstrap::set('SYNTH_CORE_CURRENT_NPC_DATA', ['id' => $npc['npc_id'], 'npc_name' => 'Piper']);
        Bootstrap::set('SYNTH_PLAYER_IDENTITY', $playerIdentity);
        Bootstrap::set('SYNTH_INPUT_TARGET_IDENTITY', $targetIdentity);
        Bootstrap::set('PROMPT_HEAD_MARKDOWN_ENABLED', false);
        Bootstrap::set('SYNTH_REQUEST_EVENT', ['json' => ['protocol_version' => 1, 'type' => 'input_text']]);

        // Turn 1: Sanctuary Hills outdoors, Piper sitting on a porch chair, Nate sneaking in Power Armor.
        Bootstrap::set('COMMAND_PROMPT', 'Reply naturally in character.');
        Bootstrap::set('SYNTH_TURN_WORLD_STATE', [
            'worldspace' => 'Commonwealth',
            'location' => 'Sanctuary Hills',
            'cell' => 'SanctuaryExt02', // Internal EditorID: must be skipped, not shown as <area>
            'interior' => false,
            'weather' => 'Clear',
            'game_time' => ['year' => 2287, 'month' => 10, 'day' => 23, 'hour' => 10.5],
        ]);
        Bootstrap::set('SYNTH_TURN_ACTOR_STATES', [
            [
                'actor' => $playerIdentity,
                'alive' => true,
                'sex' => 'male',
                'race' => 'Human',
                'posture' => 'normal',
                'in_power_armor' => true,
                'sneaking' => true,
                'weapon_drawn' => true,
                'in_combat' => false,
            ],
            [
                'actor' => $targetIdentity,
                'alive' => true,
                'posture' => 'sitting',
                'furniture' => 'Porch Chair',
                'in_power_armor' => false,
                'sneaking' => false,
                'weapon_drawn' => false,
                'in_combat' => false,
                'health_percent' => 88.0,
                'health_percent_available' => true,
            ],
        ]);

        $gameRequest1 = ['inputtext', 1000, 5000000, 'Nate: How does Sanctuary look today?'];
        $inv1 = '';
        $turn1 = new TurnContext($db, $gameRequest1, ['protocol_version' => 1, 'type' => 'input_text'], null, false, $inv1, microtime(true));
        $built1 = TurnPromptBuilder::build($turn1, "Nate: Hey Piper.\nPiper: Hey Blue.");

        // Turn 2: Indoors in Root Cellar during a Radstorm, Piper standing with weapon drawn in combat.
        Bootstrap::set('COMMAND_PROMPT', 'Reply naturally in character.');
        Bootstrap::set('SYNTH_TURN_WORLD_STATE', [
            'worldspace' => 'Commonwealth',
            'location' => 'Sanctuary Hills',
            'cell' => 'Root Cellar', // Human-readable cell: SHOULD appear as <area>
            'interior' => true,
            'weather' => 'Radstorm',
            'game_time' => ['year' => 2287, 'month' => 10, 'day' => 23, 'hour' => 21.25],
        ]);
        Bootstrap::set('SYNTH_TURN_ACTOR_STATES', [
            [
                'actor' => $playerIdentity,
                'alive' => true,
                'sex' => 'male',
                'race' => 'Human',
                'posture' => 'sleeping',
                'furniture' => 'Mattress',
                'in_power_armor' => false,
                'sneaking' => false,
                'weapon_drawn' => false,
                'in_combat' => false,
            ],
            [
                'actor' => $targetIdentity,
                'alive' => true,
                'posture' => 'normal',
                'in_power_armor' => false,
                'sneaking' => false,
                'weapon_drawn' => true,
                'in_combat' => true,
                'health_percent' => 40.0,
                'health_percent_available' => true,
            ],
        ]);

        $gameRequest2 = ['inputtext', 1001, 5001000, 'Nate: Stay sharp down here.'];
        $inv2 = '';
        $turn2 = new TurnContext($db, $gameRequest2, ['protocol_version' => 1, 'type' => 'input_text'], null, false, $inv2, microtime(true));
        $built2 = TurnPromptBuilder::build($turn2, "Nate: Hey Piper.\nPiper: Hey Blue.");

        // PR #876 invariant: messages[0] MUST remain byte-identical across turns!
        self::assertSame($built1->head[0]['content'], $built2->head[0]['content'], 'Static messages[0] prefix must be byte-identical across live scene changes');
        self::assertStringNotContainsString('<world>', $built1->head[0]['content']);
        self::assertStringNotContainsString('<visual_context>', $built1->head[0]['content']);
        self::assertStringNotContainsString('<scene_observation>', $built1->head[0]['content']);
        self::assertStringNotContainsString('<activity>', $built1->head[0]['content']);
        self::assertStringNotContainsString('Porch Chair', $built1->head[0]['content']);

        // Volatile post-history system message on Turn 1 carries enriched world + live scene + stored looks.
        // Note: <setting> respects enabled_world_details.interior (default false).
        $vol1 = $built1->volatileSystemPrompt;
        self::assertStringContainsString('<world>', $vol1);
        self::assertStringContainsString('<location>Sanctuary Hills</location>', $vol1);
        self::assertStringNotContainsString('<setting>', $vol1);
        self::assertMatchesRegularExpression('/<world>.*?<\/world>/s', $vol1);
        preg_match('/<world>.*?<\/world>/s', $vol1, $worldMatch1);
        self::assertStringNotContainsString('SanctuaryExt02', $worldMatch1[0] ?? '', 'Internal cell EditorID must not be injected into <world>');
        self::assertStringContainsString('<activity>', $vol1);
        self::assertStringContainsString('You are sitting (Porch Chair).', $vol1);
        self::assertStringContainsString('<condition>', $vol1);
        self::assertStringContainsString('<scene_observation>', $vol1);
        self::assertStringContainsString('in Power Armor, sneaking, weapon drawn', $vol1);
        self::assertStringContainsString('<visual_context>', $vol1);
        self::assertStringContainsString('Rusted pre-war cul-de-sac under a bright autumn sky.', $vol1);
        self::assertStringContainsString('Red leather trench coat, press cap', $vol1);

        // Volatile system message on Turn 2 updates human-readable <area>Root Cellar</area>, combat & weapon drawn.
        $vol2 = $built2->volatileSystemPrompt;
        self::assertStringContainsString('<area>Root Cellar</area>', $vol2);
        self::assertStringContainsString('You are in combat. Your weapon is drawn and ready.', $vol2);
        self::assertStringContainsString('asleep (Mattress)', $vol2);

        // R881 regression checks: backreference-safe cell names ($100), spectator hiding, and underscore EditorID filtering.
        $dollarWorld = TurnPromptBuilder::enrichWorldPrompt(
            "<world>\n  <location>Goodneighbor</location>\n</world>",
            ['location' => 'Goodneighbor', 'worldspace' => 'Commonwealth', 'cell' => 'Vault $100 Club', 'interior' => true],
            null,
            false
        );
        self::assertStringContainsString('<area>Vault $100 Club</area>', $dollarWorld);

        $underscoreWorld = TurnPromptBuilder::enrichWorldPrompt(
            "<world>\n  <location>Far Harbor</location>\n</world>",
            ['location' => 'Far Harbor', 'worldspace' => 'DLC03FarHarbor', 'cell' => 'DLC03_DOCK', 'interior' => false],
            null,
            false
        );
        self::assertStringNotContainsString('DLC03_DOCK', $underscoreWorld);

        $spectatorWorld = TurnPromptBuilder::enrichWorldPrompt(
            "<world>\n  <location>Sanctuary Hills</location>\n  <settlement>Sanctuary Hills, the player's settlement</settlement>\n</world>",
            ['location' => 'Sanctuary Hills', 'worldspace' => 'Commonwealth', 'interior' => false],
            ['settlement' => ['name' => 'Sanctuary Hills', 'owned' => true, 'population' => 5]],
            true
        );
        self::assertStringNotContainsString('<settlement>', $spectatorWorld);

        $spectatorScene = synthBuildLiveSceneObservation(
            [
                [
                    'actor' => ['form_id' => '0x00099999', 'origin_plugin' => 'Fallout4.esm', 'display_name' => 'Raider'],
                    'alive' => true,
                    'hostile_to_player' => true,
                    'in_combat' => false,
                ],
            ],
            $playerIdentity,
            $targetIdentity,
            true
        );
        self::assertStringNotContainsString('hostile to the player', $spectatorScene['scene_observation']);

        // Zero duplicate sections in volatile prompt!
        foreach (['<world>', '<visual_context>', '<scene_observation>', '<activity>', '<condition>', '# KEPT LOOKS'] as $tag) {
            self::assertSame(1, substr_count($vol1, $tag), "Expected exactly one {$tag} block in Turn 1 volatile prompt");
        }

        // Prompt composition metrics reflect non-zero world, visual_context, volatile_character, and scene_observation.
        self::assertGreaterThan(0, strlen((string) ($built1->promptCompositionSections['world'] ?? '')));
        self::assertGreaterThan(0, strlen((string) ($built1->promptCompositionSections['visual_context'] ?? '')));
        self::assertGreaterThan(0, strlen((string) ($built1->promptCompositionSections['volatile_character'] ?? '')));
        self::assertGreaterThan(0, strlen((string) ($built1->promptCompositionSections['scene_observation'] ?? '')));
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    private function setGeneralSetting(\sql $db, string $key, string $value): void
    {
        $db->upsertRowOnConflict('core_config_setting', [
            'scope' => 'general',
            'config_key' => $key,
            'config_value' => $value,
            'description' => 'SceneVisionParityTest override',
        ], 'scope, config_key');
    }

    private function insertVisualCaptureRow(\sql $db, string $captureId, string $worldspace, string $location): int
    {
        return synthVisualContextStore([
            'capture_id' => $captureId,
            'request_id' => 'req-' . $captureId,
            'turn_id' => 'turn-' . $captureId,
            'runtime_variant' => 'flat',
            'interaction_mode' => 'describe',
            'subject_type' => 'scene',
            'subject_key' => 'scene:' . strtolower($worldspace . ':' . $location),
            'subject_name' => $location,
            'location_name' => $location,
            'worldspace_name' => $worldspace,
            'description' => 'Seed capture',
            'perspective' => 'first_person',
        ]);
    }

    /** @return array{npc_id: int, actor_identity_id: int} */
    private function seedNpcWithIdentity(\sql $db, string $name, string $formId, string $plugin, string $playthroughId): array
    {
        $actorIdentityId = synth_protocol_actor_identity_id($db, [
            'form_id' => $formId,
            'origin_plugin' => $plugin,
            'playthrough_id' => $playthroughId,
            'display_name' => $name,
        ]);
        $conn = Database::getEntityManager()->getConnection();
        $npcId = (int) $conn->fetchOne(
            "INSERT INTO public.core_npc (npc_name, actor_identity_id, core, metadata)
             VALUES (?, ?, ?, '{}'::jsonb)
             RETURNING id",
            [$name, $actorIdentityId, $name . ' test profile']
        );
        self::assertGreaterThan(0, $npcId);

        return ['npc_id' => $npcId, 'actor_identity_id' => $actorIdentityId];
    }

    private function seedRuntimeSessionAndContext(\sql $db, string $sessionId, string $playthroughId, int $generation, int $sequence, int $targetActorIdentityId): void
    {
        $conn = Database::getEntityManager()->getConnection();
        $playerIdentityId = synth_protocol_actor_identity_id($db, [
            'form_id' => '0x00000014',
            'origin_plugin' => 'Fallout4.esm',
            'playthrough_id' => $playthroughId,
            'display_name' => 'Nate',
        ]);
        $capabilities = json_encode([
            'synth.isolated_render.v1',
            'media.image.upload',
            'visual_context.capture',
            'visual_context.portrait',
            'vision.place_background.v1',
            'vision.npc_background.v1',
        ], JSON_THROW_ON_ERROR);
        $conn->executeStatement(
            "INSERT INTO public.core_runtime_session
                (session_id, playthrough_id, game, runtime_variant, client_version, runtime_version,
                 active_generation, capabilities, state)
             VALUES (?, ?, 'fo4', 'flat', '0.1.0', '1.11.240', ?, ?::jsonb, 'active')",
            [$sessionId, $playthroughId, $generation, $capabilities]
        );
        $initEvent = json_encode([
            'protocol_version' => 2,
            'runtime_variant' => 'flat',
            'type' => 'init',
            'session_id' => $sessionId,
            'generation' => $generation,
            'request_id' => 'req-init-p7',
            'turn_id' => 'turn-init-p7',
        ], JSON_THROW_ON_ERROR);
        $initSha = hash('sha256', $initEvent);
        $conn->executeStatement(
            "INSERT INTO public.core_request_execution (session_id, generation, request_id, turn_id, event_type, request_sha256, state)
             VALUES (?, ?, 'req-init-p7', 'turn-init-p7', 'init', ?, 'complete')",
            [$sessionId, $generation, $initSha]
        );
        $conn->executeStatement(
            "INSERT INTO public.core_protocol_event (session_id, generation, request_id, turn_id, event_type, event_sha256, canonical_event)
             VALUES (?, ?, 'req-init-p7', 'turn-init-p7', 'init', ?, ?::jsonb)",
            [$sessionId, $generation, $initSha, $initEvent]
        );
        $contextPayload = [
            'snapshot_sequence' => $sequence,
            'playthrough_id' => $playthroughId,
            'player' => [
                'form_id' => '0x00000014',
                'origin_plugin' => 'Fallout4.esm',
                'playthrough_id' => $playthroughId,
                'display_name' => 'Nate',
            ],
            'target' => [
                'form_id' => '0x00002F1F',
                'origin_plugin' => 'Fallout4.esm',
                'playthrough_id' => $playthroughId,
                'display_name' => 'Piper',
            ],
            'world' => [
                'location' => 'Sanctuary Hills',
                'worldspace' => 'Commonwealth',
                'cell_form_id' => '',
                'worldspace_form_id' => '',
                'weather' => 'Clear',
                'interior' => false,
                'game_time_ticks' => 50000,
            ],
            'actor_states' => [],
        ];
        $ctxEvent = json_encode([
            'protocol_version' => 2,
            'runtime_variant' => 'flat',
            'type' => 'context',
            'session_id' => $sessionId,
            'generation' => $generation,
            'request_id' => 'req-ctx-p7',
            'turn_id' => 'turn-iso-1',
            'payload' => $contextPayload,
        ], JSON_THROW_ON_ERROR);
        $ctxSha = hash('sha256', $ctxEvent);
        $conn->executeStatement(
            "INSERT INTO public.core_request_execution (session_id, generation, request_id, turn_id, event_type, request_sha256, state)
             VALUES (?, ?, 'req-ctx-p7', 'turn-iso-1', 'context', ?, 'complete')",
            [$sessionId, $generation, $ctxSha]
        );
        $conn->executeStatement(
            "INSERT INTO public.core_protocol_event (session_id, generation, request_id, turn_id, event_type, event_sha256, canonical_event)
             VALUES (?, ?, 'req-ctx-p7', 'turn-iso-1', 'context', ?, ?::jsonb)",
            [$sessionId, $generation, $ctxSha, $ctxEvent]
        );
        $conn->executeStatement(
            "INSERT INTO public.core_runtime_context
                (session_id, generation, snapshot_sequence, playthrough_id, player_identity_id, target_identity_id, context_payload)
             VALUES (?, ?, ?, ?, ?, ?, ?::jsonb)",
            [
                $sessionId,
                $generation,
                $sequence,
                $playthroughId,
                $playerIdentityId,
                $targetActorIdentityId,
                json_encode($contextPayload, JSON_THROW_ON_ERROR),
            ]
        );
        $eventlogRowId = (int) $conn->fetchOne("SELECT nextval('public.eventlog_rowid_seq')");
        $historyId = (int) $conn->fetchOne(
            "INSERT INTO public.core_history_event
                (session_id, generation, context_sequence, request_id, playthrough_id, eventlog_rowid, event_payload)
             VALUES (?, ?, ?, 'req-ctx-p7', ?, ?, '{}'::jsonb) RETURNING id",
            [$sessionId, $generation, $sequence, $playthroughId, $eventlogRowId]
        );
        $conn->executeStatement(
            "UPDATE public.core_runtime_context SET history_event_id = ?
             WHERE session_id = ? AND generation = ? AND snapshot_sequence = ?",
            [$historyId, $sessionId, $generation, $sequence]
        );
    }

    private function makeTestJpeg(int $width, int $height): string
    {
        $img = imagecreatetruecolor($width, $height);
        self::assertNotFalse($img);
        $bg = imagecolorallocate($img, 42, 95, 130);
        imagefilledrectangle($img, 0, 0, $width, $height, $bg);
        ob_start();
        $ok = imagejpeg($img, null, 85);
        $bytes = ob_get_clean();
        imagedestroy($img);
        self::assertTrue($ok);
        self::assertIsString($bytes);
        self::assertNotSame('', $bytes);

        return $bytes;
    }
}
