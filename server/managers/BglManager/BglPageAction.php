<?php

// The flat menu's Background Life row actions (CHIM 4 parity: chevo's bgl/game-run and the roster's Enrol and Remove).
declare(strict_types=1);

namespace Synth\Managers\BglManager;

use Synth\Core\Entities\System\BglEnrollment;
use Synth\Core\Entities\System\BglHistory;

final class BglPageAction
{
    // Each action's outcome tokens; the game turns them into the page's words.
    public const OUTCOMES = [
        'run' => ['queued', 'already_pending', 'not_on_roster', 'life_disabled', 'no_game_time'],
        'remove' => ['removed', 'not_on_roster'],
        'enrol' => ['enrolled', 'already_enrolled', 'full', 'unknown_npc'],
    ];

    /**
     * One action bound to the exact context and opening of the roster the page shows. Run and Remove name a roster NPC
     * by the handle bgl.page.v1 gave it in this opening; Enrol names the menu's NPC by its form id and origin plugin.
     * A receipt that is no longer the active session's latest context is refused before anything is written.
     *
     * @return array{ok: true, type: string, request: array<string, mixed>, outcome: string}
     */
    public static function apply(array $input): array
    {
        $keys = array_keys($input);
        sort($keys);
        if ($keys !== ['action', 'actor', 'context_request_id', 'context_sequence', 'form_id', 'generation', 'opening',
            'origin_plugin', 'playthrough_id', 'request_id', 'session_id', 'type'] || $input['type'] !== 'bgl.action.v1'
            || !is_string($input['action']) || !isset(self::OUTCOMES[$input['action']])
            || !is_string($input['actor']) || !is_string($input['form_id']) || !is_string($input['origin_plugin'])) {
            throw new \InvalidArgumentException();
        }
        $enrol = $input['action'] === 'enrol';
        if ($enrol ? $input['actor'] !== '' || !preg_match('/^0x(?!00000000)[0-9A-F]{8}$/D', $input['form_id'])
                || strlen($input['origin_plugin']) < 5 || strlen($input['origin_plugin']) > 255
                || preg_match('/[\x00-\x1F]/', $input['origin_plugin'])
            : !preg_match('/^[a-f0-9]{64}$/D', $input['actor']) || $input['form_id'] !== '' || $input['origin_plugin'] !== '') {
            throw new \InvalidArgumentException();
        }
        foreach (['session_id', 'playthrough_id', 'context_request_id'] as $key) {
            if (!is_string($input[$key]) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/D', $input[$key])) {
                throw new \InvalidArgumentException();
            }
        }
        foreach (['generation', 'context_sequence', 'request_id', 'opening'] as $key) {
            if (!is_int($input[$key]) || $input[$key] < 1 || $input[$key] > 9007199254740991) {
                throw new \InvalidArgumentException();
            }
        }
        if (!BglHistory::liveReceipt($input)) {
            throw new \DomainException();
        }
        $pt = $input['playthrough_id'];
        $outcome = $enrol ? self::enrol($pt, $input['form_id'], $input['origin_plugin']) : self::onRoster($input);

        return ['ok' => true, 'type' => 'bgl.action.v1.result', 'request' => $input, 'outcome' => $outcome];
    }

    // Enrol the menu's NPC by hand; a removed NPC comes back, as on the server's Background Life page.
    private static function enrol(string $pt, string $form, string $plugin): string
    {
        foreach (BglEnrollment::roster(null, $pt, false, BglRoster::MAX_LISTED) as $row) {
            if ($row['npc_form_id'] === $form && strcasecmp((string) $row['npc_plugin'], $plugin) === 0) {
                return 'already_enrolled';
            }
        }
        $npc = BglEnrollment::identityByForm(null, $pt, $form, $plugin);

        return $npc === null ? 'unknown_npc' : BglRoster::enrollByHand($pt, $npc['id']);
    }

    // Run now or Remove for the roster NPC behind this opening's handle.
    private static function onRoster(array $input): string
    {
        $pt = $input['playthrough_id'];
        foreach (BglEnrollment::roster(null, $pt, false, BglRoster::MAX_LISTED) as $row) {
            $form = (string) $row['npc_form_id'];
            $plugin = (string) $row['npc_plugin'];
            if (!hash_equals(BglPage::handle($input, $form, $plugin, trim((string) $row['npc_name'])), $input['actor'])) {
                continue;
            }
            if ($input['action'] === 'remove') {
                return BglRoster::remove($pt, $form, $plugin) ? 'removed' : 'not_on_roster';
            }
            $run = BglInnerLife::requestRun($pt, $form);

            return is_string($run) ? $run : ($run['created'] ? 'queued' : 'already_pending');
        }

        return 'not_on_roster';
    }
}
