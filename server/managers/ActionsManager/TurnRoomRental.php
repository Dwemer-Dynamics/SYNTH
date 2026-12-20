<?php

declare(strict_types=1);

namespace Synth\Managers\ActionsManager;

use Synth\Bootstrap;
use Synth\Managers\DialogueManager\TurnContext;
use Synth\Managers\DialogueManager\TurnResponse;

// Leave the purchase to the proprietor's own dialogue and its saved rental script.
final class TurnRoomRental {
    // Placed references, never NPC bases or display names.
    private const PROPRIETORS = ['0x0005fd2f', '0x00002eff', '0x000226dd'];

    // Match only a complete player request before generic payment and trade selection.
    // A referral never authorizes a debit, a bed change or a retry.
    public static function reply(TurnContext $turn): void {
        $event = $turn->wireEvent;
        if ($turn->autoChat || ($event['protocol_version'] ?? null) !== 2
            || ($event['payload']['control']['mode'] ?? 'STANDARD') !== 'STANDARD'
            || Bootstrap::config('SYNTH_EXECUTION_MODE') !== 'STANDARD'
            || empty(Bootstrap::claimedRequest())
            || $event !== (Bootstrap::requestEvent()['json'] ?? null)) {
            return;
        }
        $input = match ($event['type'] ?? '') {
            'input_text' => $event['payload']['text'] ?? null,
            'input_audio' => $turn->transcript,
            default => null,
        };
        if (!is_string($input) || preg_match(
            "/^(?:(?:can i|could i|may i|i want to|i['’]d like to) )?rent a room(?: for (?:tonight|the night))?[.!?]*$/iuD",
            trim($input)
        ) !== 1) {
            return;
        }

        synth_protocol_assert_request_active();
        $context = synth_protocol_original_context($turn->db, $event);
        $actor = $context['target'] ?? [];
        $player = $context['player'] ?? [];
        if (($actor['origin_plugin'] ?? '') !== 'Fallout4.esm'
            || !in_array(strtolower($actor['form_id'] ?? ''), self::PROPRIETORS, true)
            || empty($actor['display_name'])
            || strcasecmp($actor['display_name'], Bootstrap::config('SYNTH_NAME') ?? '') !== 0
            || ($player['origin_plugin'] ?? '') !== 'Fallout4.esm'
            || ($player['form_id'] ?? '') !== '0x00000014') {
            return;
        }

        // Preserve ordinary player speech and heard-line accounting for the referral.
        synth_protocol_assert_request_active();
        $gameRequest = $turn->gameRequest;
        require dirname(__DIR__).'/TtsStudio/Native/player_tts.php';
        Bootstrap::set('SCRIPTLINE_LISTENER', $player['display_name'] ?? Bootstrap::config('PLAYER_NAME'));
        returnLines(["Talk to me and choose the room option if it's available. Hold on to your caps until then."], true, false);
        synth_protocol_assert_request_active();
        synth_protocol_ensure_response_started();
        $status = ['code' => 'room_rental_dialogue'];
        // Only these two stock scripts return the bed to its original owner. Yefim remains referral only.
        $reference = strtolower($actor['form_id']);
        if (in_array($reference, ['0x0005fd2f', '0x000226dd'], true)) {
            $status['detail'] = $reference;
        }
        synth_protocol_write_response_line('status', $status, synth_protocol_next_line_suffix('status'));
        TurnResponse::finishDirectReply();
    }
}
