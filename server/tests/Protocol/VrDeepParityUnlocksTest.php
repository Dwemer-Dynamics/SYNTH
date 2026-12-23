<?php

declare(strict_types=1);

namespace Synth\Tests\Protocol;

use PHPUnit\Framework\TestCase;
use Synth\Bootstrap;
use Synth\Managers\CharacterManager\DrunkState;
use Synth\Managers\CharacterManager\NpcHypnosisWire;
use Synth\Managers\ContextManager\EventCommentChance;
use Synth\Managers\ContextManager\NpcPerception;
use Synth\Managers\ContextManager\WorldEvent;
use Synth\Managers\LocationManager\LocationCatalog;
use Synth\Managers\QuestManager\VrQuestStage;
use Synth\Managers\ReadingManager\ReadingEvent;

final class VrDeepParityUnlocksTest extends TestCase
{
    private array $savedGlobals = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['RPG_COMMENTS', 'RPG_COMMENTS_QUEST_CHANCE', 'PICKUP_MIN_CAPS', 'SYNTH_EXTERNAL_REQUEST',
                  'SYNTH_CORE_CURRENT_PROFILE_DATA', 'SYNTH_EVENT_COMMENT_SPEAKER', 'SYNTH_NAME',
                  'SYNTH_DRUNK_HOURS_LEFT', 'SYNTH_INPUT_TARGET_IDENTITY'] as $key) {
            if (Bootstrap::has($key)) {
                $this->savedGlobals[$key] = Bootstrap::config($key);
            }
        }
    }

    protected function tearDown(): void
    {
        foreach (['RPG_COMMENTS', 'RPG_COMMENTS_QUEST_CHANCE', 'PICKUP_MIN_CAPS', 'SYNTH_EXTERNAL_REQUEST',
                  'SYNTH_CORE_CURRENT_PROFILE_DATA', 'SYNTH_EVENT_COMMENT_SPEAKER', 'SYNTH_NAME',
                  'SYNTH_DRUNK_HOURS_LEFT', 'SYNTH_INPUT_TARGET_IDENTITY'] as $key) {
            if (array_key_exists($key, $this->savedGlobals)) {
                Bootstrap::set($key, $this->savedGlobals[$key]);
            } else {
                Bootstrap::forget($key);
            }
        }
        parent::tearDown();
    }

    public function testVrTerminalAndHolotapeReadingEventsAllowedWithVrReadingText(): void
    {
        $base = [
            'protocol_version' => 2,
            'type' => 'context',
            'runtime_variant' => 'vr',
            'runtime_version' => '1.2.72',
            'capabilities' => ['context.vr_reading_text.v1'],
        ];
        foreach (['book', 'magazine', 'terminal', 'holotape'] as $kind) {
            $event = $base + ['payload' => ['reading_event' => ['kind' => $kind, 'text' => 'Overseer log', 'text_truncated' => false]]];
            self::assertTrue(ReadingEvent::isAllowedOn($event), "VR reading kind $kind should be allowed with vr_reading_text");
        }

        // Without context.vr_reading_text.v1, VR terminal/holotape must still be rejected.
        $noText = $base;
        $noText['capabilities'] = ['context.vr_observations.v1'];
        $noText['payload'] = ['reading_event' => ['kind' => 'terminal', 'text' => 'Denied', 'text_truncated' => false]];
        self::assertFalse(ReadingEvent::isAllowedOn($noText));
    }

    public function testVrIllnessAddictionPickupDiscoveryAndClearedWorldEvents(): void
    {
        $vrCaps = [
            'context.world_events',
            'context.world_events.vr.v1',
            'context.world_events.activation.v1',
            'context.world_events.vr_detail.v1',
            'context.world_events.discovery.v1',
            'context.pickup_minimum.v1',
        ];
        $player = ['form_id' => '0x00000014', 'origin_plugin' => 'Fallout4.esm', 'display_name' => 'Sole Survivor'];
        $batch = [
            ['event_id' => 'world:1', 'kind' => 'player_illness', 'object' => ['form_id' => '0x000008B4', 'origin_plugin' => 'Fallout4.esm', 'display_name' => 'Infection'], 'age_ms' => 100],
            ['event_id' => 'world:2', 'kind' => 'player_addicted', 'object' => ['form_id' => '0x000366C0', 'origin_plugin' => 'Fallout4.esm', 'display_name' => 'Jet Addiction'], 'age_ms' => 100],
            ['event_id' => 'world:3', 'kind' => 'item_picked_up', 'object' => ['form_id' => '0x00023736', 'origin_plugin' => 'Fallout4.esm', 'display_name' => 'Stimpak'], 'count' => 2, 'age_ms' => 100],
            ['event_id' => 'world:4', 'kind' => 'location_discovered', 'object' => ['form_id' => '0x0001F228', 'origin_plugin' => 'Fallout4.esm', 'display_name' => 'Sanctuary Hills'], 'age_ms' => 100],
            ['event_id' => 'world:5', 'kind' => 'location_cleared', 'object' => ['form_id' => '0x0001F5BE', 'origin_plugin' => 'Fallout4.esm', 'display_name' => 'Corvega Assembly Plant'], 'age_ms' => 100],
        ];
        $event = [
            'protocol_version' => 2,
            'type' => 'context',
            'runtime_variant' => 'vr',
            'runtime_version' => '1.2.72',
            'capabilities' => $vrCaps,
            'payload' => ['player' => $player, 'world_events' => $batch],
        ];

        self::assertTrue(WorldEvent::isAllowedOn($event));
        self::assertFalse(WorldEvent::needsIllness($batch, $event));
        self::assertFalse(WorldEvent::needsDetailV3($batch, $event));
        self::assertFalse(WorldEvent::needsDetail($batch, $event));
        self::assertFalse(WorldEvent::needsDiscovery($batch, $event));

        // Teammate item_picked_up (with actor) must be refused on VR.
        $teammatePickup = $event;
        $teammatePickup['payload']['world_events'] = [[
            'event_id' => 'world:9', 'kind' => 'item_picked_up',
            'actor' => ['form_id' => '0x00002F1F', 'origin_plugin' => 'Fallout4.esm', 'display_name' => 'Piper'],
            'object' => ['form_id' => '0x00023736', 'origin_plugin' => 'Fallout4.esm', 'display_name' => 'Stimpak'],
            'count' => 1, 'age_ms' => 100,
        ]];
        self::assertFalse(WorldEvent::isAllowedOn($teammatePickup));

        // VR init grants discovery_events and pickup_min_caps.
        Bootstrap::set('PICKUP_MIN_CAPS', 25);
        $init = [
            'protocol_version' => 2,
            'type' => 'init',
            'runtime_variant' => 'vr',
            'runtime_version' => '1.2.72',
            'capabilities' => $vrCaps,
        ];
        self::assertTrue(WorldEvent::isDiscoveryOffered($init));
        self::assertSame(25, WorldEvent::pickupMinimumFor($init));

        // VR location catalog is supported on VR 1.2.72.
        $catInit = $init;
        $catInit['capabilities'][] = 'world.location_catalog';
        self::assertTrue(LocationCatalog::isSupported($catInit));
    }

    public function testVrHypnosisAndDrunkStumbleGateOnVr1272AndCapability(): void
    {
        $vrHypnosis = [
            'protocol_version' => 2,
            'runtime_variant' => 'vr',
            'runtime_version' => '1.2.72',
            'capabilities' => ['dialogue.text', NpcHypnosisWire::CAPABILITY],
        ];
        self::assertTrue(NpcHypnosisWire::supported($vrHypnosis));

        $oldVr = $vrHypnosis;
        $oldVr['runtime_version'] = '1.11.240';
        self::assertFalse(NpcHypnosisWire::supported($oldVr));

        $noCap = $vrHypnosis;
        $noCap['capabilities'] = ['dialogue.text'];
        self::assertFalse(NpcHypnosisWire::supported($noCap));

        // DrunkState::stumbleUntil accepts VR 1.2.72 with npc.drunk_stumble.v1 (when speaker matches and not sober,
        // without throwing or rejecting VR lane).
        $vrStumbleEvent = [
            'protocol_version' => 2,
            'runtime_variant' => 'vr',
            'runtime_version' => '1.2.72',
            'request_id' => 'req-vr-drunk-1',
            'capabilities' => [DrunkState::STUMBLE_CAPABILITY],
        ];
        $line = ['speech_role' => 'npc'];
        $speaker = ['form_id' => '0x00002F1F', 'display_name' => 'Piper'];
        // Without capability -> null immediately.
        self::assertNull(DrunkState::stumbleUntil(array_merge($vrStumbleEvent, ['capabilities' => []]), $line, $speaker));
        // Wrong VR version -> null immediately.
        self::assertNull(DrunkState::stumbleUntil(array_merge($vrStumbleEvent, ['runtime_version' => '1.0.0']), $line, $speaker));
    }

    public function testVrQuestReactionsWitnessStageTransitionsWithActiveObjectives(): void
    {
        require_once dirname(__DIR__, 2) . '/managers/QuestManager/Native/quest_reaction.php';

        $vrTrigger = [
            'protocol_version' => 2,
            'type' => 'trigger',
            'runtime_variant' => 'vr',
            'runtime_version' => '1.2.72',
            'capabilities' => ['context.vr_quest_stage.v1', 'context.vr_journal.v1', 'context.vr_journal.v2', 'dialogue.quest_reactions'],
            'payload' => ['kind' => 'quest_updated', 'previous_context_sequence' => 2],
        ];
        self::assertTrue(VrQuestStage::admitsReactions($vrTrigger));

        $missingV2 = $vrTrigger;
        $missingV2['capabilities'] = ['context.vr_quest_stage.v1', 'context.vr_journal.v1', 'dialogue.quest_reactions'];
        self::assertFalse(VrQuestStage::admitsReactions($missingV2));

        $prev = [
            'active_quests_observation' => 'partial',
            'active_quests' => [[
                'form_id' => '0x0001CC2A', 'origin_plugin' => 'Fallout4.esm', 'display_name' => 'Out of Time',
                'current_stage' => 10, 'active_objectives' => 1, 'objectives' => [], 'objectives_observation' => 'partial',
                'vr_journal' => ['active' => true, 'rows' => [['index' => 10, 'state' => 'displayed']]],
            ]],
        ];
        $nextStage = [
            'active_quests_observation' => 'partial',
            'active_quests' => [[
                'form_id' => '0x0001CC2A', 'origin_plugin' => 'Fallout4.esm', 'display_name' => 'Out of Time',
                'current_stage' => 20, 'active_objectives' => 1, 'objectives' => [], 'objectives_observation' => 'partial',
                'vr_journal' => ['active' => true, 'rows' => [['index' => 20, 'state' => 'displayed']]],
            ]],
        ];
        self::assertCount(1, \synthQuestReactionChanges($prev, $nextStage, true));

        // Same stage produces no change.
        self::assertSame([], \synthQuestReactionChanges($prev, $prev, true));

        // Inactive vr_journal produces no change even when stage advances.
        $inactive = $nextStage;
        $inactive['active_quests'][0]['vr_journal']['active'] = false;
        self::assertSame([], \synthQuestReactionChanges($prev, $inactive, true));

        // EventCommentChance::allows permits VR 1.2.72 quest_updated at 100% chance.
        Bootstrap::set('RPG_COMMENTS', ['quest_updated']);
        Bootstrap::set('RPG_COMMENTS_QUEST_CHANCE', 100);
        Bootstrap::set('SYNTH_EXTERNAL_REQUEST', ['quest_change' => ['reports' => []]]);
        Bootstrap::set('SYNTH_CORE_CURRENT_PROFILE_DATA', ['metadata' => []]);
        self::assertTrue(EventCommentChance::allows('quest_updated', $vrTrigger, ['id' => 1, 'metadata' => [], 'extended_data' => []]));
        self::assertFalse(EventCommentChance::allows('quest_updated', $missingV2, ['id' => 1, 'metadata' => [], 'extended_data' => []]));
    }

    public function testVrNpcPerceptionCleansValidVrScanPayload(): void
    {
        $identity = ['form_id' => '0x00002F1F', 'origin_plugin' => 'Fallout4.esm', 'playthrough_id' => 'save-vr-001'];
        $scan = NpcPerception::clean([
            'actor' => $identity,
            'perception_observation' => 'complete',
            'fov_degrees' => 120,
            'range' => 1800,
            'truncated' => false,
            'tags' => [[
                'kind' => 'person',
                'display_name' => 'Sole Survivor',
                'bearing' => 'ahead',
                'distance' => 210,
                'height' => 'level',
                'flags' => ['player', 'in_reach'],
                'form_id' => '0x00000014',
                'origin_plugin' => 'Fallout4.esm',
            ]],
        ], $identity);
        self::assertNotNull($scan);
        self::assertFalse($scan['partial']);
        self::assertCount(1, $scan['tags']);
    }
}
