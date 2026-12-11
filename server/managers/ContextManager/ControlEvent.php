<?php

declare(strict_types=1);

namespace Synth\Managers\ContextManager;

// The control event (mode, model slot, audience preference). The change commits inside the request claim
// (synth_control_apply); the answer is the resulting control state. Reached from api/v2 PipelineRouter.
final class ControlEvent
{
    public static function acknowledge($db, array $event): void
    {
        require_once __DIR__.'/Native/synth_control.php';
        $state = ['detail' => synth_control_status($db)];
        try {
            $audience = synth_control_audience_status($db, $event);
            if ($audience !== null) $state['control_audience'] = $audience;
        } catch (\Throwable $error) {
            // The control itself committed. Without a readable audience the client disables Everyone; it never
            // assumes a directed fallback.
            \Logger::warn('Control audience status unavailable'.\Logger::formatContext(['reason' => $error->getMessage()]));
        }
        synth_protocol_emit_ack('control_state', $state);
    }
}
