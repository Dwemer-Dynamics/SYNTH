<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/Fixtures/DatabaseTestCase.php';
require_once dirname(__DIR__, 2) . '/managers/ListenerManager/Native/synth_ingress.php';
require_once dirname(__DIR__, 2) . '/managers/MessageHandler/Native/synth_protocol_state.php';
require_once dirname(__DIR__, 2) . '/managers/MessageHandler/Native/response.php';
require_once dirname(__DIR__, 2) . '/managers/Conversation/Rechat/synth_rechat_selection.php';
require_once dirname(__DIR__, 2) . '/managers/Conversation/Rechat/synth_rechat_routes.php';
require_once dirname(__DIR__, 2) . '/managers/ContextManager/Native/rolemaster_bored.php';

use Synth\Core\DbManager\Dao\ActorActivationDao;

final class ManualDeactivationTest extends DatabaseTestCase
{
    public function setUp(): void
    {
        parent::setUp();
        $db = new sql();
        \Synth\Bootstrap::set('db', $db);
    }

    private function seedSession(object $db, string $sessionId, string $playthroughId, int $generation = 1): void
    {
        $db->execQuery(
            "INSERT INTO public.core_runtime_session
                (session_id, playthrough_id, game, runtime_variant, client_version, runtime_version,
                 active_generation, capabilities, state)
             VALUES ($1, $2, 'fo4', 'flat', '0.1.0', '1.11.240', $3, '[\"agents.manage\",\"context.actor_identity\",\"agents.deactivate.v1\"]'::jsonb, 'active')
             ON CONFLICT (session_id) DO UPDATE SET
                playthrough_id = EXCLUDED.playthrough_id,
                active_generation = EXCLUDED.active_generation,
                state = 'active'",
            [$sessionId, $playthroughId, $generation]
        );
    }

    public function testManualOffPersistsAcrossGenerationAndSessionReloadAndRefusesAutomatic(): void
    {
        $db = \Synth\Bootstrap::db();
        $playthrough = 'save:deact:001';
        $this->seedSession($db, 'sess-1', $playthrough, 1);
        $this->seedSession($db, 'sess-2', $playthrough, 9);
        $actor = [
            'form_id' => '0x0001a4d7',
            'origin_plugin' => 'Fallout4.esm',
            'playthrough_id' => $playthrough,
            'display_name' => 'Preston Garvey',
        ];
        $actorId = synth_protocol_actor_identity_id($db, $actor);
        $profileId = intval($db->fetchOne('SELECT id FROM public.core_profiles ORDER BY id LIMIT 1')['id']);
        $db->execQuery(
            "INSERT INTO public.core_npc (npc_name, md5, actor_identity_id, scope_playthrough_id, profile_id, metadata)
             VALUES ('Preston Garvey', md5('Preston Garvey'), {$actorId}, '{$playthrough}', {$profileId}, '{\"existing\":\"keep\"}'::jsonb)"
        );

        $dao = ActorActivationDao::current($db);
        $this->assertTrue($dao->upsertActive('sess-1', 1, $actorId, 'manual'));
        $this->assertFalse($dao->isManuallyDeactivated($actorId, 'sess-1', 1));

        // Deactivate via manual_off: sets core_actor_activation.state='inactive' and persists core_npc.metadata['activation'].
        $this->assertTrue($dao->markInactive('sess-1', 1, $actorId));
        $this->assertTrue($dao->isManuallyDeactivated($actorId, 'sess-1', 1));

        $npcRow = $db->fetchOne("SELECT metadata::text AS metadata FROM public.core_npc WHERE actor_identity_id = {$actorId}");
        $meta = json_decode((string)($npcRow['metadata'] ?? '{}'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('keep', $meta['existing'] ?? null);
        $this->assertSame(['active' => false, 'reason' => 'manual_off'], $meta['activation'] ?? null);

        // Automatic activation in the same session/generation is refused.
        $this->assertFalse($dao->upsertActive('sess-1', 1, $actorId, 'automatic'));
        $this->assertSame('manual_off', $dao->lastRefusalReason());

        // Across a new generation AND a new session (save reload), manual_off persists and refuses automatic.
        $this->assertTrue($dao->isManuallyDeactivated($actorId, 'sess-2', 9));
        $this->assertFalse($dao->upsertActive('sess-2', 9, $actorId, 'automatic'));
        $this->assertSame('manual_off', $dao->lastRefusalReason());

        // Playthrough sync returns canonical lowercase 0x + uppercase hex digits.
        $synced = $dao->deactivatedActorsForPlaythrough($playthrough, 'sess-2', 9);
        $this->assertCount(1, $synced);
        $this->assertSame('0x0001A4D7', $synced[0]['form_id']);
        $this->assertSame('Fallout4.esm', $synced[0]['origin_plugin']);
        $this->assertSame($playthrough, $synced[0]['playthrough_id']);

        // Manual activation clears manual_off and restores 'active'.
        $this->assertTrue($dao->upsertActive('sess-2', 9, $actorId, 'manual'));
        $this->assertFalse($dao->isManuallyDeactivated($actorId, 'sess-2', 9));
        $this->assertSame([], $dao->deactivatedActorsForPlaythrough($playthrough, 'sess-2', 9));

        $npcRowAfter = $db->fetchOne("SELECT metadata::text AS metadata FROM public.core_npc WHERE actor_identity_id = {$actorId}");
        $metaAfter = json_decode((string)($npcRowAfter['metadata'] ?? '{}'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('keep', $metaAfter['existing'] ?? null);
        $this->assertSame(['active' => true, 'reason' => 'manual'], $metaAfter['activation'] ?? null);
    }

    public function testClaimRequestRunsActivationInsideLegacyTransactionAndMultibyteDisplayNameIsValidUtf8(): void
    {
        $db = \Synth\Bootstrap::db();
        $playthrough = 'save:claim:tx';
        $caps = ['agents.manage', 'context.actor_identity', 'agents.deactivate.v1'];
        $longUtf8Name = str_repeat('É', 140);
        $actor = [
            'form_id' => '0x0001a4d7',
            'origin_plugin' => 'Fallout4.esm',
            'playthrough_id' => $playthrough,
            'display_name' => $longUtf8Name,
        ];
        $base = [
            'schema' => 'synth.event.v2',
            'protocol_version' => 2,
            'session_id' => 'sess:claim:tx',
            'generation' => 7,
            'game' => 'fo4',
            'runtime_variant' => 'flat',
            'client_version' => '0.1.0',
            'runtime_version' => '1.11.240',
            'capabilities' => $caps,
        ];

        $this->assertSame('accepted', synth_protocol_claim_request($db, $base + [
            'type' => 'init', 'request_id' => 'req:init', 'turn_id' => 'turn:init',
            'payload' => ['locale' => 'en-US'], 'context_sequence' => 0,
        ])['status']);

        $this->assertSame('accepted', synth_protocol_claim_request($db, $base + [
            'type' => 'context', 'request_id' => 'req:ctx', 'turn_id' => 'turn:ctx',
            'payload' => [
                'playthrough_id' => $playthrough, 'snapshot_sequence' => 1,
                'player' => ['form_id' => '0x00000014', 'origin_plugin' => 'Fallout4.esm', 'playthrough_id' => $playthrough, 'display_name' => 'Player'],
                'target' => $actor, 'audience' => [$actor],
                'active_quests' => [], 'nearby_items' => [], 'points_of_interest' => [],
            ],
            'context_sequence' => 0,
        ])['status']);

        // End-to-end manual_off inside synth_protocol_claim_request()'s open legacy $db transaction.
        $this->assertSame('accepted', synth_protocol_claim_request($db, $base + [
            'type' => 'activate', 'request_id' => 'req:off', 'turn_id' => 'turn:off',
            'payload' => ['actor' => $actor, 'source' => 'manual_off'], 'context_sequence' => 1,
        ])['status']);

        $dao = ActorActivationDao::current($db);
        $synced = $dao->deactivatedActorsForPlaythrough($playthrough, 'sess:claim:tx', 7);
        $this->assertCount(1, $synced);
        $this->assertSame('0x0001A4D7', $synced[0]['form_id']);
        $this->assertTrue(mb_check_encoding($synced[0]['display_name'], 'UTF-8'));
        $this->assertSame(128, mb_strlen($synced[0]['display_name'], 'UTF-8'));

        // Automatic activation inside claim_request records manual_off refusal cleanly.
        $this->assertSame('accepted', synth_protocol_claim_request($db, $base + [
            'type' => 'activate', 'request_id' => 'req:auto', 'turn_id' => 'turn:auto',
            'payload' => ['actor' => $actor, 'source' => 'automatic'], 'context_sequence' => 1,
        ])['status']);
        $this->assertSame('manual_off', \Synth\Bootstrap::config('SYNTH_ACTIVATION_REFUSED_REASON'));

        // Manual re-activation inside claim_request restores active state cleanly.
        $this->assertSame('accepted', synth_protocol_claim_request($db, $base + [
            'type' => 'activate', 'request_id' => 'req:on', 'turn_id' => 'turn:on',
            'payload' => ['actor' => $actor, 'source' => 'manual'], 'context_sequence' => 1,
        ])['status']);
        $this->assertNull(\Synth\Bootstrap::config('SYNTH_ACTIVATION_REFUSED_REASON'));
        $this->assertSame([], $dao->deactivatedActorsForPlaythrough($playthrough, 'sess:claim:tx', 7));

        // Unexpected DB error in synth_protocol_persist_activation() throws instead of silently succeeding.
        $this->expectException(\RuntimeException::class);
        synth_protocol_persist_activation($db, $base + [
            'type' => 'activate', 'request_id' => 'req:bad', 'turn_id' => 'turn:bad',
            'payload' => ['actor' => $actor, 'source' => 'manual'], 'context_sequence' => 1,
        ], 'nonexistent:session:fk:violation');
    }

    public function testUnregisteredActorStaysSessionScopedWithoutStubNpcRow(): void
    {
        $db = \Synth\Bootstrap::db();
        $playthrough = 'save:deact:unreg';
        $this->seedSession($db, 'sess-unreg', $playthrough, 3);
        $actor = [
            'form_id' => '0x0002B110',
            'origin_plugin' => 'Fallout4.esm',
            'playthrough_id' => $playthrough,
            'display_name' => 'Settler',
        ];
        $actorId = synth_protocol_actor_identity_id($db, $actor);
        $dao = ActorActivationDao::current($db);

        $this->assertTrue($dao->markInactive('sess-unreg', 3, $actorId));
        $npcCount = $db->fetchOne("SELECT count(*) AS n FROM public.core_npc WHERE actor_identity_id = {$actorId}");
        $this->assertSame('0', strval($npcCount['n'] ?? ''));

        // Refused in same session/generation; synced in same session/generation.
        $this->assertFalse($dao->upsertActive('sess-unreg', 3, $actorId, 'automatic'));
        $this->assertSame('manual_off', $dao->lastRefusalReason());
        $syncedSame = $dao->deactivatedActorsForPlaythrough($playthrough, 'sess-unreg', 3);
        $this->assertCount(1, $syncedSame);
        $this->assertSame('0x0002B110', $syncedSame[0]['form_id']);

        // New generation has no persistent core_npc manual_off, so it is no longer deactivated.
        $this->assertFalse($dao->isManuallyDeactivated($actorId, 'sess-unreg', 4));
        $this->assertTrue($dao->upsertActive('sess-unreg', 4, $actorId, 'automatic'));
    }

    public function testBoredFilteringIsScopedPerPlaythroughAndFailsClosedWhenUnscoped(): void
    {
        $db = \Synth\Bootstrap::db();
        $ptA = 'save:bored:ptA';
        $ptB = 'save:bored:ptB';
        $this->seedSession($db, 'sess-ptA', $ptA, 1);

        $actorA = [
            'form_id' => '0x0001A4D7',
            'origin_plugin' => 'Fallout4.esm',
            'playthrough_id' => $ptA,
            'display_name' => 'Preston Garvey',
        ];
        $actorIdA = synth_protocol_actor_identity_id($db, $actorA);
        $profileId = intval($db->fetchOne('SELECT id FROM public.core_profiles ORDER BY id LIMIT 1')['id']);
        $db->execQuery(
            "INSERT INTO public.core_npc (npc_name, md5, actor_identity_id, scope_playthrough_id, profile_id, metadata)
             VALUES ('Preston Garvey', md5('Preston Garvey ptA'), {$actorIdA}, '{$ptA}', {$profileId}, '{}'::jsonb)"
        );

        $dao = ActorActivationDao::current($db);
        $this->assertTrue($dao->markInactive('sess-ptA', 1, $actorIdA));

        // Scoped to Playthrough A: Preston Garvey is excluded.
        $this->assertSame(['Preston Garvey'], $dao->deactivatedNpcNames($ptA));
        $mapA = synthRolemasterBoredActorMap(
            [['name' => 'Preston Garvey'], ['name' => 'Piper']],
            'Player',
            'Preston Garvey',
            null,
            $ptA
        );
        $this->assertArrayNotHasKey('preston garvey', $mapA);
        $this->assertArrayHasKey('piper', $mapA);

        // Scoped to Playthrough B: Playthrough A's deactivation NEVER leaks into Playthrough B.
        $this->assertSame([], $dao->deactivatedNpcNames($ptB));
        $mapB = synthRolemasterBoredActorMap(
            [['name' => 'Preston Garvey'], ['name' => 'Piper']],
            'Player',
            'Preston Garvey',
            null,
            $ptB
        );
        $this->assertArrayHasKey('preston garvey', $mapB);
        $this->assertArrayHasKey('piper', $mapB);

        // Unscoped / empty playthrough ID fails closed to [] instead of leaking across playthroughs.
        $this->assertSame([], $dao->deactivatedNpcNames(null));
        $this->assertSame([], $dao->deactivatedNpcNames(''));
        $this->assertSame([], synthRolemasterBoredExcludedActorKeys(null));
        $this->assertSame([], synthRolemasterBoredExcludedActorKeys(''));
        $mapUnscoped = synthRolemasterBoredActorMap(
            [['name' => 'Preston Garvey'], ['name' => 'Piper']],
            'Player',
            'Preston Garvey'
        );
        $this->assertArrayHasKey('preston garvey', $mapUnscoped);
        $this->assertArrayHasKey('piper', $mapUnscoped);
    }

    public function testRechatAndBoredExcludeManuallyDeactivatedActors(): void
    {
        $deactivatedCandidate = [
            'identity' => ['form_id' => '0x0001A4D7', 'origin_plugin' => 'Fallout4.esm', 'playthrough_id' => 'save:1', 'display_name' => 'Preston'],
            'state' => ['alive' => true, 'disabled' => false, 'life_state' => 'alive', 'posture' => 'normal', 'race' => 'HumanRace', 'position' => ['x' => 10, 'y' => 0, 'z' => 0]],
            'npc' => ['race' => 'HumanRace', 'metadata' => ['activation' => ['active' => false, 'reason' => 'manual_off']]],
        ];
        $activeCandidate = [
            'identity' => ['form_id' => '0x00002F1F', 'origin_plugin' => 'Fallout4.esm', 'playthrough_id' => 'save:1', 'display_name' => 'Piper'],
            'state' => ['alive' => true, 'disabled' => false, 'life_state' => 'alive', 'posture' => 'normal', 'race' => 'HumanRace', 'position' => ['x' => 20, 'y' => 0, 'z' => 0]],
            'npc' => ['race' => 'HumanRace', 'metadata' => ['activation' => ['active' => true, 'reason' => 'manual']]],
        ];
        $this->assertFalse(synth_rechat_candidate_available($deactivatedCandidate));
        $this->assertTrue(synth_rechat_candidate_available($activeCandidate));

        $boredMap = synthRolemasterBoredActorMap(
            [
                ['name' => 'Preston', 'metadata' => ['activation' => ['active' => false, 'reason' => 'manual_off']]],
                ['name' => 'Piper', 'metadata' => ['activation' => ['active' => true, 'reason' => 'manual']]],
            ],
            'Player',
            'Preston',
            []
        );
        $this->assertArrayNotHasKey('preston', $boredMap);
        $this->assertArrayHasKey('piper', $boredMap);
        $filtered = synthRolemasterFilterBoredInstructions(
            [['character' => 'Preston', 'action' => 'chat'], ['character' => 'Piper', 'action' => 'chat']],
            $boredMap,
            'Preston'
        );
        $this->assertSame([], $filtered);

        // Close audience projection excludes deactivated keys.
        $player = ['form_id' => '0x00000014', 'origin_plugin' => 'Fallout4.esm', 'playthrough_id' => 'save:1', 'display_name' => 'Player'];
        $piper = $activeCandidate['identity'];
        $preston = $deactivatedCandidate['identity'];
        $ctx = [
            'player' => $player,
            'target' => $piper,
            'audience' => [$piper, $preston],
            'actor_states' => [
                ['actor' => $player, 'alive' => true, 'disabled' => false, 'life_state' => 'alive', 'posture' => 'normal', 'distance' => 0, 'position' => ['x' => 0, 'y' => 0, 'z' => 0]],
                ['actor' => $piper, 'alive' => true, 'disabled' => false, 'life_state' => 'alive', 'posture' => 'normal', 'distance' => 50, 'position' => ['x' => 50, 'y' => 0, 'z' => 0]],
                ['actor' => $preston, 'alive' => true, 'disabled' => false, 'life_state' => 'alive', 'posture' => 'normal', 'distance' => 60, 'position' => ['x' => 60, 'y' => 0, 'z' => 0]],
            ],
        ];
        $projected = synth_rechat_close_audience($ctx, $ctx, true, ['0X0001A4D7|fallout4.esm|save:1' => true]);
        $this->assertIsArray($projected);
        $this->assertCount(1, $projected['audience']);
        $this->assertSame('0x00002F1F', $projected['audience'][0]['form_id']);
    }

    public function testInitAndContextStatusEncodeAgentsDeactivateAndSync(): void
    {
        $initEvent = [
            'schema' => 'synth.event.v2', 'protocol_version' => 2, 'type' => 'init',
            'session_id' => 'sess:ack', 'request_id' => 'init:1', 'turn_id' => 'turn:1',
            'generation' => 1, 'game' => 'fo4', 'runtime_variant' => 'flat',
            'client_version' => '0.1.0', 'runtime_version' => '1.11.240',
            'capabilities' => ['agents.manage', 'agents.deactivate.v1'],
            'payload' => ['locale' => 'en-US'], 'context_sequence' => 0,
        ];
        $lines = explode("\n", trim(synth_protocol_encode_ack('init_accepted', [], $initEvent)));
        $status = json_decode($lines[1], true, flags: JSON_THROW_ON_ERROR)['payload'];
        $this->assertTrue($status['agents_deactivate'] ?? false);

        // Older v2 init without capability never receives agents_deactivate.
        $legacyInit = $initEvent;
        $legacyInit['capabilities'] = ['agents.manage'];
        $legacyLines = explode("\n", trim(synth_protocol_encode_ack('init_accepted', [], $legacyInit)));
        $legacyStatus = json_decode($legacyLines[1], true, flags: JSON_THROW_ON_ERROR)['payload'];
        $this->assertArrayNotHasKey('agents_deactivate', $legacyStatus);
    }
}
