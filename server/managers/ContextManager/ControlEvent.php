<?php

declare(strict_types=1);

namespace Synth\Managers\ContextManager;

// The control event (mode, model slot, audience preference, Stop AI Quests). The change commits inside the request claim
// (synth_control_apply); the answer is the resulting control state. Reached from api/v2 PipelineRouter.
// A client that offers control.ai_quests learns from every control_state that this server can stop its AI quests
// (ai_quests.stop_all); its ai_quests/stop_all control stops them here and the answer carries the number stopped.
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
        if (in_array('control.ai_quests', $event['capabilities'] ?? [], true)) {
            $quests = ['stop_all' => true];
            if (($event['payload']['setting'] ?? '') === 'ai_quests') {
                try {
                    $stopped = \Synth\Core\Entities\System\AiQuest::stopAllForGame(strval($event['session_id']), intval($event['generation']));
                    if ($stopped !== null) $quests['stopped'] = min($stopped, 10000);
                } catch (\Throwable $error) {
                    // Without a count the game reports that nothing was stopped.
                    \Logger::warn('Stop AI quests failed'.\Logger::formatContext(['reason' => $error::class]));
                }
            }
            $state['ai_quests'] = $quests;
        }
        synth_protocol_emit_ack('control_state', $state);
    }
}
