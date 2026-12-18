<?php

declare(strict_types=1);

namespace Synth\Managers\ListenerManager;

use Synth\Bootstrap;
use Synth\Managers\ActionsManager\SocialTaskEvents;

// Admission of the v2 turn family (input_text without conversation intent, input_audio, trigger, profile_refresh,
// action_result) after the request claim: speech is transcribed, the event is bound to its claimed context and
// $gameRequest is filled for the legacy dialogue pipeline. A turn that ends here (unrecognised speech, a suppressed
// trigger, a social task directive, a refusal) answers and exits. Reached from api/v2 PipelineRouter.
final class TurnAdmission
{
    // Returns [transcript, inventory prompt text, Auto Chat selected] for the pipeline.
    public static function admit($db, array $event, array &$gameRequest): array
    {
        $root = dirname(__DIR__, 2);
        $transcript = null;
        $inventoryPromptText = '';
        $autoChat = false;
        if (($event['type'] ?? '') === 'input_audio') {
            require_once $root.'/drivers/stt/Native/synth_stt_pipeline.php';
            try {
                $transcript = synth_protocol_transcribe_media($event['payload']['media']);
            } catch (\SYNTHSpeechNotRecognized $error) {
                synth_protocol_assert_request_active();
                synth_protocol_emit_ack('speech_not_recognized');
                exit;
            } catch (\Throwable $error) {
                if ($error instanceof \SYNTHProtocolCancelled) throw $error;
                synth_protocol_emit_terminal_error('stt_failed', $error->getMessage());
                exit;
            }
            synth_protocol_assert_request_active();
        }
        if (in_array($event['type'] ?? '', ['input_text', 'input_audio'], true)) {
            try {
                $inventoryPromptText = synth_protocol_bind_dialogue_context($db, $event, $gameRequest, $transcript);
            } catch (\Throwable $error) {
                if ($error instanceof \SYNTHProtocolCancelled) throw $error;
                synth_protocol_emit_terminal_error('context_required', $error->getMessage());
                exit;
            }
            // Explicit Auto Chat intent is an instruction for the player's line, never a command: no raw-intent shortcut.
            require_once $root.'/managers/Conversation/Rechat/synth_autochat.php';
            $autoChat = synth_autochat_selected($event);
            if (!$autoChat && in_array('social.tasks.v1', $event['capabilities'] ?? [], true)) {
                require_once $root.'/managers/ActionsManager/Native/synth_social_tasks.php';
                $taskText = $event['type'] === 'input_audio' ? $transcript : ($event['payload']['text'] ?? '');
                if (is_string($taskText)
                    && synth_social_parse_directive($taskText, strval(Bootstrap::config('SYNTH_INPUT_TARGET') ?? '')) !== null) {
                    try {
                        require_once $root.'/managers/ContextManager/Native/synth_dialogue_policy.php';
                        synth_dialogue_capture_origin_policy($db, $event, \Synth\Bootstrap::snapshot(),
                            strval($event['payload']['control']['mode'] ?? 'STANDARD'), $transcript);
                        $task = synth_social_admit_from_input($db, $event, $transcript);
                        if ($task !== null) {
                            Bootstrap::set('SYNTH_SOCIAL_ACK_TASKS', [$task]);
                            Bootstrap::set('SYNTH_SOCIAL_INPUT_TEXT', $taskText);
                            synth_protocol_emit_ack('social_task_accepted');
                            exit;
                        }
                    } catch (\SYNTHProtocolCancelled $error) { throw $error; }
                    catch (\DomainException $error) {
                        synth_protocol_emit_terminal_error('social_task_rejected', SocialTaskEvents::rejection($error));
                        exit;
                    }
                }
            }
        }
        if (($event['type'] ?? '') === 'trigger') {
            try {
                $triggerStopReason = null;
                if (!synth_protocol_bind_trigger_context($db, $event, $gameRequest, $triggerStopReason)) {
                    synth_protocol_emit_ack(match($event['payload']['kind'] ?? '') {
                        'player_reaction' => 'player_reaction_suppressed',
                        'world_reaction' => 'world_reaction_suppressed',
                        'overheard_reaction' => 'overheard_reaction_suppressed',
                        'companion_combat_comment' => 'companion_combat_comment_suppressed',
                        'rechat' => 'rechat_complete',
                        'bored' => 'ambient_exchange_suppressed',
                        'quest_updated' => 'quest_reaction_suppressed',
                        'reading_continue' => 'reading_continue_suppressed', default => 'auto_greeting_suppressed'},
                        $triggerStopReason === null ? [] : ['detail' => $triggerStopReason]);
                    exit;
                }
            } catch (\SYNTHProtocolCancelled $error) { throw $error; }
            catch (\Throwable $error) {
                synth_protocol_emit_terminal_error('trigger_invalid', $error->getMessage());
                exit;
            }
        }
        if (($event['type'] ?? '') === 'profile_refresh') {
            try {
                if (!synth_protocol_bind_profile_refresh($db, $event, $gameRequest)) {
                    synth_protocol_emit_ack('profile_refresh_no_linked_profiles');
                    exit;
                }
            } catch (\Throwable $error) {
                synth_protocol_emit_terminal_error('profile_refresh_invalid', $error->getMessage());
                exit;
            }
        }
        if (($event['type'] ?? '') === 'action_result') {
            try {
                synth_protocol_bind_action_result($db, $event, $gameRequest);
            } catch (\Throwable $error) {
                synth_protocol_emit_terminal_error('action_result_invalid', $error->getMessage());
                exit;
            }
        }
        return [$transcript, $inventoryPromptText, $autoChat];
    }
}
