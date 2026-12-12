<?php

// BglLetters: letters between the player and Background Life NPCs (CHIM 4 parity: chevo's courier, BglLetters and the
// bgl-letters worker, for Fallout 4). A letter an NPC wrote to the player (BglInnerLife, a core_bgl_entry `letter`) travels
// BGL_LETTER_TRAVEL_HOURS game hours; then the bgl-letters worker hands it to the running game with `bgl.letter.deliver`,
// whose courier shows it to the player, and records the `delivered` and `read` receipts the game reports. A letter the
// player writes on the Background Life page travels as long the other way; the NPC reads it on its next inner-life run and
// may answer. Rules, settings and caps: README.md.

declare(strict_types=1);

namespace Synth\Managers\BglManager;

use Synth\Core\Entities\System\BglEnrollment;
use Synth\Core\Entities\System\BglLife;
use Synth\Managers\GameRpc\AdvertisedMethods;
use Synth\Managers\GameRpc\GameRpcClient;
use Synth\Managers\GameRpc\GameRpcMethods;
use Synth\Managers\NpcTaskManager\NpcTaskActions;

/** The courier of NPC letters and the player's own letters to roster NPCs. */
final class BglLetters
{
    public const TIMEOUT_MS = 1500;
    /** Longest letter the player may write, in characters. */
    public const MAX_PLAYER_LETTER = 2000;
    /** Letters older than this many game days are no longer carried, so turning the courier on does not flood the player. */
    public const MAX_AGE_DAYS = 14;
    /** The game's answers; `unknown` only to a status call. */
    public const STATES = ['queued', 'delivered', 'read', 'unknown'];

    /** Whether the courier carries NPC letters: Companion Letters (BGL_LIFE_LETTERS) with Background Life on. */
    public static function courierEnabled(): bool
    {
        return BglRoster::enabled() && BglInnerLife::lettersEnabled();
    }

    /** Game hours a letter travels, either way (BGL_LETTER_TRAVEL_HOURS, 0 to 72). */
    public static function travelHours(): int
    {
        return BglRoster::bounded('BGL_LETTER_TRAVEL_HOURS', 6, 0, 72);
    }

    /** The travel time in game time. */
    public static function travel(): int
    {
        return (int) round(self::travelHours() * NpcTaskActions::GAMETS_PER_HOUR);
    }

    /** Whether the session's game has a courier (a flat client that registered bgl.letter.deliver). */
    public static function supported(GameRpcClient $client): bool
    {
        return (new AdvertisedMethods($client))->supports(GameRpcMethods::BGL_LETTER_DELIVER);
    }

    /**
     * The letters of one connected game the courier may carry now, with the load they are read in; null when the playthrough
     * has no game time yet.
     *
     * @return array{load: array<string, mixed>, letters: list<array<string, mixed>>}|null
     */
    public static function due(string $sessionId, string $playthroughId, int $limit): ?array
    {
        $load = BglLife::load(null, $sessionId, $playthroughId);
        if ($load === null || $load['gamets'] <= 0) {
            return null;
        }

        return ['load' => $load, 'letters' => BglLife::lettersToDeliver(null, $playthroughId, $load, $load['gamets'], self::travel(),
            self::MAX_AGE_DAYS * BglInnerLife::GAMETS_PER_DAY, $limit)];
    }

    /**
     * One courier call for one letter: `deliver` for a letter not delivered yet, `status` for one waiting to be read. Stores
     * the receipts the answer reports and returns the game's state. Throws GameRpcException when the call fails and
     * UnexpectedValueException when the answer does not echo the call.
     *
     * @param array{session_id: string, generation: int, sequence: int, gamets: int, player: string} $load
     * @param array{id: int, npc_name: string, title: string, body: string, delivered: bool} $letter a row of due()
     */
    public static function carry(GameRpcClient $client, string $playthroughId, array $load, array $letter): string
    {
        $params = ['playthrough_id' => $playthroughId, 'letter_id' => $letter['id'], 'mode' => $letter['delivered'] ? 'status' : 'deliver'];
        if (!$letter['delivered']) {
            $params += ['from_name' => mb_substr($letter['npc_name'], 0, GameRpcMethods::MAX_LETTER_FROM, 'UTF-8'),
                'title' => mb_substr($letter['title'], 0, GameRpcMethods::MAX_LETTER_TITLE, 'UTF-8'),
                'body' => mb_strcut(mb_substr($letter['body'], 0, GameRpcMethods::MAX_LETTER_BODY, 'UTF-8'), 0,
                    GameRpcMethods::MAX_LETTER_BYTES, 'UTF-8')];
        }
        $result = $client->call(GameRpcMethods::BGL_LETTER_DELIVER, $params, self::TIMEOUT_MS);
        $state = $result['state'] ?? null;
        if (($result['playthrough_id'] ?? null) !== $playthroughId || ($result['letter_id'] ?? null) !== $letter['id']
            || !in_array($state, self::STATES, true) || ($state === 'unknown' && !$letter['delivered'])) {
            throw new \UnexpectedValueException('bgl.letter.deliver answered for another letter or with an unknown state');
        }
        if (($state === 'delivered' || $state === 'read') && !$letter['delivered']) {
            BglLife::recordDelivery(null, $playthroughId, $letter['id'], 'delivered', $load);
        }
        if ($state === 'read') {
            BglLife::recordDelivery(null, $playthroughId, $letter['id'], 'read', $load);
        }

        return $state;
    }

    /**
     * Stores a letter from the player to an enrolled NPC of the playthrough. It arrives travel() game time after the
     * playthrough's newest game time, and the NPC reads it on its next inner-life run. Returns the letter id, or the refusal:
     * `disabled`, `not_on_roster`, `no_game_time`, `bad_body` or `letter_pending` (the NPC has not read the last one yet).
     */
    public static function write(string $playthroughId, string $npcFormId, string $body): int|string
    {
        if (!BglRoster::enabled()) {
            return 'disabled';
        }
        $body = trim(str_replace("\0", '', $body));
        if ($body === '' || !mb_check_encoding($body, 'UTF-8') || mb_strlen($body, 'UTF-8') > self::MAX_PLAYER_LETTER) {
            return 'bad_body';
        }
        $npc = null;
        foreach (BglEnrollment::roster(null, $playthroughId, false, BglRoster::MAX_LISTED) as $row) {
            if ($row['npc_form_id'] === $npcFormId) {
                $npc = $row;
            }
        }
        if ($npc === null) {
            return 'not_on_roster';
        }
        $load = BglLife::load(null, null, $playthroughId);
        if ($load === null || $load['gamets'] <= 0) {
            return 'no_game_time';
        }

        return BglLife::writePlayerLetter(null, $playthroughId, $npcFormId, (string) $npc['npc_name'], $body, $load,
            $load['gamets'] + self::travel()) ?? 'letter_pending';
    }
}
