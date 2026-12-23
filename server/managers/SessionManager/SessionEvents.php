<?php

declare(strict_types=1);

namespace Synth\Managers\SessionManager;

use Synth\Bootstrap;

// Session state events: init, context, activate, cancel and halt. Each one's state change commits inside the request
// claim (synth_protocol_claim_request); what is left is the acknowledgement. Reached from api/v2 PipelineRouter.
final class SessionEvents
{
    // The init acknowledgement reports the audience reset its claim committed; a context of a session that negotiated
    // social tasks also lists the open task offers. The stored body is what replays return.
    public static function acknowledge($db, array $event): void
    {
        if (($event['type'] ?? '') === 'context' && in_array('social.tasks.v1', $event['capabilities'] ?? [], true)) {
            require_once dirname(__DIR__, 2).'/managers/ActionsManager/Native/synth_social_tasks.php';
            Bootstrap::set('SYNTH_SOCIAL_ACK_TASKS', synth_social_offers($db, $event));
        }
        $detail = is_array(Bootstrap::config('SYNTH_AUDIENCE_INIT_ACK') ?? null)
            ? ['control_audience' => Bootstrap::config('SYNTH_AUDIENCE_INIT_ACK')] : [];
        $spectator = \Synth\Managers\ContextManager\Spectator::grantInit($db, $event);
        if ($spectator !== null) $detail['spectator'] = $spectator;
        synth_protocol_emit_ack(($event['type'] ?? 'event').'_accepted', $detail);
    }
}
