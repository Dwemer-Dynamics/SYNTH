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
    // Voice name addressing: the flat client offers its nearby named listeners with a fallback-targeted voice turn.
    public const NAME_TARGETING_CAPABILITY = 'speech.name_targeting.v1';
    public const TEXT_ORIGIN_CAPABILITY = 'speech.text_origin.v1';
    public const NAME_TARGETING_SETTING = 'SPEECH_NAME_TARGETING';

    /** The flat v2 lane that listed name targeting; VR and v1 never may. */
    public static function nameTargetingSupported(array $event): bool
    {
        return ($event['protocol_version'] ?? 1) === 2 && ($event['runtime_variant'] ?? '') === 'flat'
            && in_array(self::NAME_TARGETING_CAPABILITY, $event['capabilities'] ?? [], true);
    }

    /** Offer transcript provenance even when retargeting is disabled in server settings. */
    public static function textOriginOffered(array $event): bool {
        return ($event['type'] ?? '') === 'init' && self::nameTargetingSupported($event)
            && in_array(self::TEXT_ORIGIN_CAPABILITY, $event['capabilities'], true);
    }

    /** Only a paired flat client can declare the origin of an input line. */
    public static function textOriginIssue(array $event): ?array {
        $offered = in_array(self::TEXT_ORIGIN_CAPABILITY, $event['capabilities'] ?? [], true);
        if ($offered && !self::nameTargetingSupported($event)) {
            return ['field'=>'capabilities','issue'=>'name_targeting_capability_required'];
        }
        if ($event['type'] === 'input_text' && array_key_exists('text_origin', $event['payload'])
            && (!$offered || !in_array($event['payload']['text_origin'], ['typed', 'voice'], true))) {
            return ['field'=>'payload.text_origin','issue'=>'invalid'];
        }
        return null;
    }

    /** A legacy name-targeting peer may resend voice as indistinguishable text. */
    public static function typedInput(array $event): bool
    {
        $caps = $event['capabilities'] ?? null;
        if (($event['type'] ?? '') !== 'input_text' || ($event['protocol_version'] ?? null) !== 2
            || !is_array($caps) || !array_is_list($caps) || !is_array($event['payload'] ?? null)
            || !is_string($event['payload']['text'] ?? null) || !in_array($event['runtime_variant'] ?? null, ['flat','vr'], true)) {
            return false;
        }
        if (!in_array(self::NAME_TARGETING_CAPABILITY, $caps, true)) {
            return !array_key_exists('text_origin', $event['payload']) && !in_array(self::TEXT_ORIGIN_CAPABILITY, $caps, true);
        }

        return self::nameTargetingSupported($event) && in_array(self::TEXT_ORIGIN_CAPABILITY, $caps, true)
            && ($event['payload']['text_origin'] ?? null) === 'typed';
    }

    /** The init grant: a supported init while SPEECH_NAME_TARGETING is on. */
    public static function nameTargetingOffered(array $event): bool
    {
        return ($event['type'] ?? '') === 'init' && self::nameTargetingSupported($event) && self::nameTargetingEnabled();
    }

    private static function nameTargetingEnabled(): bool
    {
        return filter_var(Bootstrap::config(self::NAME_TARGETING_SETTING) ?? false, FILTER_VALIDATE_BOOLEAN);
    }

    // The one offered candidate other than the bound target that the transcript opens with, or null. No match, two or
    // more matches (two NPCs named Nick) or a match on the bound target keep the turn. Only a line that opens with no
    // offered name may ask the decision model, and only while SpeechTarget is switched on.
    private static function nameRetarget($db, array $event, string $transcript): ?array
    {
        $candidates = $event['payload']['name_candidates'] ?? null;
        if (!is_array($candidates) || !self::nameTargetingSupported($event) || !self::nameTargetingEnabled()) return null;
        $matches = ListenerRouter::addressed($transcript, array_map(static fn(array $candidate): string =>
            strval($candidate['display_name'] ?? ''), $candidates));
        $index = count($matches) === 1 ? $matches[0]
            : ($matches === [] ? SpeechTarget::addressed($transcript, $candidates, strval($event['request_id'] ?? '')) : null);
        if ($index === null) return null;
        $named = $candidates[$index];
        // Even the nearest listener becomes direct when explicitly named. Older clients reject a same-target retry.
        if (in_array('dialogue.manual_group.v1', $event['capabilities'] ?? [], true)) return $named;
        $bound = synth_protocol_original_context($db, $event)['target'] ?? null;
        $key = static fn(array $actor): string => strval($actor['playthrough_id'] ?? '').'|'
            .strtolower(strval($actor['origin_plugin'] ?? '')).'|'.strtoupper(strval($actor['form_id'] ?? ''));
        return is_array($bound) && $key($bound) === $key($named) ? null : $named;
    }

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
            $retarget = self::nameRetarget($db, $event, $transcript);
            if ($retarget !== null) {
                synth_protocol_emit_ack('speech_retarget', ['retarget' => ['target' => $retarget, 'transcript' => $transcript]]);
                exit;
            }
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
