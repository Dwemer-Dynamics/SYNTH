<?php

namespace Synth\Api\V2;

// The v2 wire routing table. route() names the native routes that api/v2 serves before the legacy runtime loads;
// family() names where every other v2 event type goes once that runtime is set up (PipelineRouter). Explicit routes
// only: capability alone never selects native dialogue, and unmarked typed text stays a pipeline turn.
// synth_api_v2_route() in routes.php forwards to route().
final class WireRouter
{
    // Every remaining v2 event type and its family. A turn family event continues into the legacy dialogue pipeline
    // after its admission; the others end in their manager.
    private const FAMILIES = [
        'init' => 'session', 'context' => 'session', 'activate' => 'session', 'cancel' => 'session', 'halt' => 'session',
        'control' => 'control',
        'social_task_request' => 'social_task', 'social_task_progress' => 'social_task',
        'diary_request' => 'diary',
        'input_text' => 'turn', 'input_audio' => 'turn', 'trigger' => 'turn', 'profile_refresh' => 'turn',
        'action_result' => 'turn',
    ];

    public static function route(array $event): ?string
    {
        if (($event['protocol_version'] ?? null) !== 2) return null;
        if (($event['type'] ?? '') === 'speech_receipt') return 'speech_receipt';
        if (($event['type'] ?? '') === 'location_catalog') return 'location_catalog';
        if (($event['type'] ?? '') === 'save_created') return 'save_created';
        if (($event['type'] ?? '') === 'save_rollback') return 'save_rollback';
        if (in_array($event['type'] ?? '', \Synth\Managers\NpcRegistration\RuntimeActorWire::TYPES, true)) return 'runtime_actor';
        if (in_array($event['type'] ?? '', ['narrator_command', 'narrator_turn', 'narrator_receipt'], true)) return 'narrator';
        if (in_array($event['type'] ?? '', ['note_read', 'note_share'], true)) return 'note';
        if (($event['type'] ?? '') === 'npc_hypnosis') return 'npc_hypnosis';
        if (($event['type'] ?? '') === 'npc_add') return 'npc_add';
        if (($event['type'] ?? '') === 'place_name') return 'place_name';
        if (($event['type'] ?? '') === 'input_text' && is_array($event['payload'] ?? null)
            && ($event['payload']['intent'] ?? null) === 'conversation') return 'conversation';
        return null;
    }

    // The pipeline family of an event that has no native route. Protocol v1 events share the v2 families: ingress
    // accepts the same base types for both versions.
    public static function family(array $event): ?string
    {
        if (self::route($event) !== null) return null;
        return self::FAMILIES[$event['type'] ?? ''] ?? null;
    }
}
