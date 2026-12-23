<?php

declare(strict_types=1);

namespace Synth\Managers\ActionsManager;

use Synth\Bootstrap;

// The v2 social task events (capability social.tasks.v1): social_task_request and social_task_progress. A request or a
// progress report is acknowledged with the task's state; the arrival report answers with the exchange itself. Reached
// from api/v2 PipelineRouter.
final class SocialTaskEvents
{
    public static function handle($db, array $event): void
    {
        require_once __DIR__.'/Native/synth_social_tasks.php';
        try {
            $task = $event['type'] === 'social_task_request'
                ? synth_social_admit($db, $event) : synth_social_progress($db, $event);
            if ($event['type'] === 'social_task_progress' && ($event['payload']['phase'] ?? '') === 'arrived') {
                require_once __DIR__.'/Native/synth_social_response.php';
                synth_social_emit_arrival($db, $event, $task, dirname(__DIR__, 2));
            } else {
                Bootstrap::set('SYNTH_SOCIAL_ACK_TASKS', [$task]);
                synth_protocol_emit_ack($event['type'] === 'social_task_request'
                    ? 'social_task_accepted' : 'social_task_progress_accepted');
            }
        } catch (\SYNTHProtocolCancelled $error) { throw $error; }
        catch (\DomainException $error) {
            synth_protocol_emit_terminal_error('social_task_rejected', self::rejection($error));
        }
    }

    // The refusal code sent to the client: a social_* reason as raised, anything else the generic one.
    public static function rejection(\DomainException $error): string
    {
        return preg_match('/^social_[a-z0-9_]{1,56}$/D', $error->getMessage()) === 1
            ? $error->getMessage() : 'social_request_invalid';
    }
}
