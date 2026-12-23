<?php

declare(strict_types=1);

namespace Synth\Tests\ActionsManager;

use PHPUnit\Framework\TestCase;
use Synth\Managers\ActionsManager\ActionEligibility;
use Synth\Managers\ActionsManager\UsePipVision;
use Synth\Managers\ContextManager\WorldEvent;

require_once dirname(__DIR__, 2) . '/managers/VisualContext/Native/visual_context_request.php';

final class VrCoreUnlocksTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function vrWorldEvent(array $caps, array $events = [], string $type = 'context'): array
    {
        $base = [
            'schema' => 'synth.event.v2',
            'protocol_version' => 2,
            'type' => $type,
            'session_id' => 'session-vr-1',
            'request_id' => 'req-vr-1',
            'turn_id' => 'turn-vr-1',
            'generation' => 1,
            'game' => 'fo4',
            'runtime_variant' => 'vr',
            'client_version' => '0.1.0',
            'runtime_version' => '1.2.72',
            'capabilities' => $caps,
            'context_sequence' => 0,
            'payload' => [
                'playthrough_id' => 'save-vr-1',
                'snapshot_sequence' => 2,
                'player' => [
                    'form_id' => '0x00000014',
                    'origin_plugin' => 'Fallout4.esm',
                    'playthrough_id' => 'save-vr-1',
                    'display_name' => 'Sole Survivor',
                ],
                'audience' => [],
                'active_quests' => [],
                'nearby_items' => [],
                'points_of_interest' => [],
            ],
        ];
        if ($type === 'context' && $events !== []) {
            $base['payload']['world_events'] = $events;
        }
        return $base;
    }

    public function testVrDetailWorldEventsOfferedAndValidated(): void
    {
        $caps = [
            'context.world_events',
            'context.world_events.vr.v1',
            'context.world_events.activation.v1',
            WorldEvent::VR_DETAIL_CAPABILITY,
        ];
        $init = self::vrWorldEvent($caps, [], 'init');
        self::assertTrue(WorldEvent::isOffered($init));
        self::assertTrue(WorldEvent::isVrDetailOffered($init));
        self::assertFalse(WorldEvent::isDetailOffered($init));
        self::assertFalse(WorldEvent::isPerkOffered($init));

        $events = [
            ['event_id' => 'world:1', 'kind' => 'lock_picked', 'age_ms' => 100],
            [
                'event_id' => 'world:2',
                'kind' => 'terminal_hacked',
                'object' => ['form_id' => '0x0006DE89', 'origin_plugin' => 'Fallout4.esm', 'display_name' => 'Terminal'],
                'age_ms' => 200,
            ],
            [
                'event_id' => 'world:3',
                'kind' => 'items_crafted',
                'object' => ['form_id' => '0x00104E87', 'origin_plugin' => 'Fallout4.esm', 'display_name' => 'Chemistry Station'],
                'items' => [['form_id' => '0x00023736', 'origin_plugin' => 'Fallout4.esm', 'display_name' => 'Stimpak', 'count' => 2]],
                'truncated' => false,
                'age_ms' => 300,
            ],
            [
                'event_id' => 'world:4',
                'kind' => 'settlement_built',
                'object' => ['form_id' => '0x0001F228', 'origin_plugin' => 'Fallout4.esm', 'display_name' => 'Sanctuary Hills'],
                'items' => [['form_id' => '0x0001D6C2', 'origin_plugin' => 'Fallout4.esm', 'display_name' => 'Wood Wall', 'count' => 3]],
                'truncated' => false,
                'age_ms' => 400,
            ],
            [
                'event_id' => 'world:5',
                'kind' => 'player_perk_gained',
                'object' => ['form_id' => '0x0004A0D7', 'origin_plugin' => 'Fallout4.esm', 'display_name' => 'Gun Nut'],
                'rank' => 2,
                'age_ms' => 500,
            ],
        ];
        $validated = WorldEvent::validate($events);
        $context = self::vrWorldEvent($caps, $validated, 'context');
        self::assertTrue(WorldEvent::isAllowedOn($context));
        self::assertFalse(WorldEvent::needsDetail($validated, $context));
        self::assertFalse(WorldEvent::needsDetailV2($validated, $context));
        self::assertFalse(WorldEvent::needsPerk($validated, $context));

        // Without context.world_events.vr_detail.v1, VR detail kinds are refused.
        $withoutDetail = self::vrWorldEvent(
            ['context.world_events', 'context.world_events.vr.v1', 'context.world_events.activation.v1'],
            $validated,
            'context'
        );
        self::assertFalse(WorldEvent::isAllowedOn($withoutDetail));
        self::assertTrue(WorldEvent::needsDetail($validated, $withoutDetail));
        self::assertTrue(WorldEvent::needsDetailV2($validated, $withoutDetail));
        self::assertTrue(WorldEvent::needsPerk($validated, $withoutDetail));

        // location_cleared is unlocked on VR when vr_detail.v1 is negotiated, and refused without it.
        $cleared = WorldEvent::validate([[
            'event_id' => 'world:9',
            'kind' => 'location_cleared',
            'object' => ['form_id' => '0x0001F5BE', 'origin_plugin' => 'Fallout4.esm', 'display_name' => 'Corvega'],
            'age_ms' => 50,
        ]]);
        $vrCleared = self::vrWorldEvent($caps, $cleared, 'context');
        self::assertTrue(WorldEvent::isAllowedOn($vrCleared));
        self::assertFalse(WorldEvent::needsDetail($cleared, $vrCleared));
        $vrClearedWithoutDetail = self::vrWorldEvent(
            ['context.world_events', 'context.world_events.vr.v1', 'context.world_events.activation.v1'],
            $cleared,
            'context'
        );
        self::assertFalse(WorldEvent::isAllowedOn($vrClearedWithoutDetail));
        self::assertTrue(WorldEvent::needsDetail($cleared, $vrClearedWithoutDetail));

        // Flat-only kinds (items_harvested) remain refused on VR even with vr_detail.v1.

        $harvested = WorldEvent::validate([[
            'event_id' => 'world:10',
            'kind' => 'items_harvested',
            'items' => [['form_id' => '0x000330F8', 'origin_plugin' => 'Fallout4.esm', 'display_name' => 'Mutfruit', 'count' => 1]],
            'truncated' => false,
            'age_ms' => 50,
        ]]);
        $vrHarvested = self::vrWorldEvent($caps, $harvested, 'context');
        self::assertFalse(WorldEvent::isAllowedOn($vrHarvested));
        self::assertTrue(WorldEvent::needsDetailV2($harvested, $vrHarvested));
    }

    public function testVrVisualActionDescribeValidationAcceptsHmdAndRejectsFirstPerson(): void
    {
        if (!defined('SYNTH_MEDIA_MAX_BYTES')) {
            define('SYNTH_MEDIA_MAX_BYTES', 10 * 1024 * 1024);
        }
        $sha = str_repeat('a', 64);
        $request = [
            'schema' => 'synth.visual_context.capture.v2',
            'protocol_version' => 2,
            'session_id' => 'session-vr-1',
            'request_id' => 'req-vis-1',
            'turn_id' => 'turn-vis-1',
            'generation' => 1,
            'context_sequence' => 4,
            'game' => 'fo4',
            'runtime_variant' => 'vr',
            'capture_id' => 'cap-vr-1',
            'interaction_mode' => 'action_describe',
            'perspective' => 'hmd',
            'action_id' => 'action:use_pipvision_vr',
            'media' => [
                'schema' => 'synth.media.v1',
                'media_id' => 'media/' . $sha,
                'content_type' => 'image/jpeg',
                'sha256' => $sha,
                'size' => 1024,
            ],
            'world' => [
                'location' => 'Diamond City',
                'worldspace' => 'Commonwealth',
                'cell_form_id' => '',
                'worldspace_form_id' => '',
                'weather' => 'Clear',
                'interior' => false,
                'game_time_ticks' => 1000,
            ],
            'subject' => [
                'form_id' => '0x00002F1F',
                'origin_plugin' => 'Fallout4.esm',
                'playthrough_id' => 'save-vr-1',
                'display_name' => 'Piper',
            ],
        ];
        $validated = \synth_visual_validate_request($request);
        self::assertSame('vr', $validated['runtime_variant']);
        self::assertSame('hmd', $validated['perspective']);
        self::assertSame('action:use_pipvision_vr', $validated['action_id']);

        $badPerspective = $request;
        $badPerspective['perspective'] = 'first_person';
        $this->expectException(\SynthVisualRequestException::class);
        \synth_visual_validate_request($badPerspective);
    }

    public function testVrConfirmAvailableSupportsBringNpcOnVr1272(): void
    {
        $event = self::vrWorldEvent(['dialogue.turn_ownership', 'action.player_confirm', 'action.bring_npc'], [], 'init');
        self::assertTrue(ActionEligibility::confirmAvailable($event, $event['capabilities']));
        self::assertSame('action.use_pipvision', UsePipVision::CAPABILITY);
    }
}
