<?php

namespace Synth\Api\V2;

use Synth\Managers\ActionsManager\SocialTaskEvents;
use Synth\Managers\ContextManager\ControlEvent;
use Synth\Managers\Diary\DiaryRequestEvent;
use Synth\Managers\DialogueManager\DialogueStageTiming;
use Synth\Managers\ListenerManager\TurnAdmission;
use Synth\Managers\SessionManager\SessionEvents;

// The family dispatch for v2 events without a native route (WireRouter::family). api/v2/pipeline.php calls it once
// its request setup is done: the request is claimed here, a state-only family ends in its manager, and only an admitted
// turn returns to the legacy dialogue pipeline.
final class PipelineRouter
{
    // Returns the admitted turn's [transcript, inventory prompt text, Auto Chat selected]; every other family exits.
    public static function admit($db, array $event, array &$gameRequest): array
    {
        $wantExplicitOwner = WireRouter::family($event) === 'turn'
            && ($event['protocol_version'] ?? 0) === 2
            && in_array($event['type'] ?? '', ['input_text', 'input_audio'], true)
            && is_int($event['context_sequence'] ?? null)
            && $event['context_sequence'] >= 1;
        $claim = synth_protocol_claim_request($db, $event, $wantExplicitOwner);
        if (($claim['status'] ?? '') === 'replay') {
            synth_protocol_emit_replay($claim);
            exit;
        }
        if (($claim['status'] ?? '') === 'pending') {
            synth_reject_json_request(409, 'An identical request is already being processed', [
                'code' => 'request_pending',
                'retryable' => true,
            ]);
        }
        // Claim admission has committed. Early context ACK work and terminal error reporting
        // need the same durable owner marker as dialogue; keep the canonical event unchanged.
        \Synth\Bootstrap::set('SYNTH_PROTOCOL_REQUEST_CLAIMED', true);
        if ($wantExplicitOwner && ($claim['owner'] ?? null) instanceof \SYNTHClaimedRequest) {
            \Synth\Bootstrap::set('SYNTH_PIPELINE_CLAIMED_OWNER', $claim['owner']);
        } else {
            \Synth\Bootstrap::forget('SYNTH_PIPELINE_CLAIMED_OWNER');
        }
        $family = WireRouter::family($event);
        if ($family === 'turn') DialogueStageTiming::startPipeline($event['request_id']);
        if ($family === 'session') { SessionEvents::acknowledge($db, $event); exit; }
        synth_protocol_assert_request_active();
        if ($family === 'social_task') { SocialTaskEvents::handle($db, $event); exit; }
        // Speech receipts and explicit conversation intent (/talk) never reach this router: main.php dispatches
        // them natively. Unmarked typed text keeps the existing action-capable turn unchanged.
        if ($family === 'control') { ControlEvent::acknowledge($db, $event); exit; }
        if ($family === 'diary') { DiaryRequestEvent::admit($db); exit; }
        if ($family === 'turn') return TurnAdmission::admit($db, $event, $gameRequest);
        return [null, '', false];
    }
}
