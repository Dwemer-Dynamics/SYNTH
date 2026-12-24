<?php

// BglLetters: letters between the player and Background Life NPCs (CHIM 4 parity: chevo's courier, BglLetters and the
// bgl-letters worker, for Fallout 4). A letter an NPC wrote to the player (BglInnerLife, a core_bgl_entry `letter`) travels
// BGL_LETTER_TRAVEL_HOURS game hours; then the bgl-letters worker hands it to the running game with `bgl.letter.deliver`,
// whose courier shows it to the player, and records the `delivered` and `read` receipts the game reports. A letter the
// player writes on the Background Life page travels as long the other way; the NPC reads it on its next inner-life run and
// may answer. With BGL_COURIER_FEE the game first asks the player for the courier's caps (`bgl.letter.collect`), and the
// letter leaves once that is settled. Rules, settings and caps: README.md.

declare(strict_types=1);

namespace Synth\Managers\BglManager;

use Synth\Core\Entities\System\BglEnrollment;
use Synth\Core\Entities\System\BglLife;
use Synth\Core\Entities\System\BglPosition;
use Synth\Managers\GameRpc\AdvertisedMethods;
use Synth\Managers\GameRpc\GameCallFailedException;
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
    /** What a `bgl.letter.collect` answer may say; `waiting` settles nothing. */
    public const FEE_STATES = ['waiting', 'paid', 'free', 'declined', 'unknown'];
    /** Longest routed walk a player's letter takes, in game hours. */
    private const MAX_ROUTED_HOURS = 72;

    /**
     * Whether the player is close enough to the NPC that sending or answering a letter makes no sense.
     *
     * @param array<string, mixed> $load
     * @param array<string, mixed> $npc
     * @param array<string, mixed>|null $playerPlace
     */
    public static function isPlayerClose(string $playthroughId, array $load, array $npc, ?array $playerPlace = null): bool
    {
        return BglDrive::isPlayerClose($playthroughId, $load, $npc, $playerPlace);
    }

    /**
     * Whether an inner-life run may offer a letter (or answer player letters): skipped when the player is right next
     * to the NPC unless explicitly requested from the roster/editor (`$manual = true`).
     *
     * @param array<string, mixed> $load
     * @param array<string, mixed> $npc
     * @param array<string, mixed>|null $playerPlace
     */
    public static function mayOfferLetter(string $playthroughId, array $load, array $npc, bool $manual = false, ?array $playerPlace = null): bool
    {
        return $manual || !self::isPlayerClose($playthroughId, $load, $npc, $playerPlace);
    }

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

    /**
     * Whether a player's letter takes the walk from the player to the NPC when that is longer (BGL_LETTER_ROUTES, off by
     * default; needs a stored navigation graph, see BglRoutes).
     */
    public static function routesEnabled(): bool
    {
        return BglRoster::setting('BGL_LETTER_ROUTES') === true;
    }

    /** Caps the courier takes for a letter the player sends (BGL_COURIER_FEE). 0, the default, is free. */
    public static function fee(): int
    {
        return BglRoster::bounded('BGL_COURIER_FEE', 0, 0, GameRpcMethods::MAX_LETTER_FEE);
    }

    /** What a letter from the player shows on the page. */
    public static function sentStatus(?string $postage, bool $read, bool $arrived): string
    {
        return match (true) {
            $read => 'read',
            $postage === 'not_sent' => 'not sent',
            $postage === 'courier' => 'waiting for the courier',
            default => $arrived ? 'arrived' : 'travelling',
        };
    }

    /**
     * Player letters of one connected game that wait for the courier's fee, with the load they are read in; null when the
     * playthrough has no game time yet.
     *
     * @return array{load: array<string, mixed>, letters: list<array<string, mixed>>}|null
     */
    public static function unpaid(string $sessionId, string $playthroughId, int $limit): ?array
    {
        $load = BglLife::load(null, $sessionId, $playthroughId);

        return $load === null || $load['gamets'] <= 0 ? null
            : ['load' => $load, 'letters' => BglLife::unpaidLetters(null, $playthroughId, $load, $limit)];
    }

    /**
     * One step of the courier's fee for one letter of unpaid(): asks the game to take the caps, or, after
     * BGL_COURIER_WAIT_SECONDS or once the fee is switched off, tells it to stop asking. Returns how the fee ended (`paid`,
     * `free` or `declined`), which is stored, or null while it is open. The letter goes free when this game has no such call, or
     * when an earlier load was asked and its answer never came: the caps may have been taken there, so they are never asked
     * twice. Throws GameRpcException when the call fails and UnexpectedValueException when the answer does not echo the call.
     *
     * @param array{session_id: string, generation: int, sequence: int, gamets: int, player: string} $load
     * @param array{id: int, npc_name: string, fee: int, asked: ?int, asked_elsewhere: bool} $letter a row of unpaid()
     */
    public static function collect(GameRpcClient $client, string $playthroughId, array $load, array $letter): ?string
    {
        $settle = static function (string $state, int $caps = 0) use ($playthroughId, $load, $letter): string {
            BglLife::recordFee(null, $playthroughId, $letter['id'], $state, $caps, $load);

            return $state;
        };
        if ($letter['asked_elsewhere'] || ($letter['asked'] === null && self::fee() === 0)
            || !(new AdvertisedMethods($client))->supports(GameRpcMethods::BGL_LETTER_COLLECT)) {
            return $settle('free');
        }
        if ($letter['asked'] === null) {
            BglLife::recordFee(null, $playthroughId, $letter['id'], 'asked', 0, $load);
        }
        $release = self::fee() === 0 || ($letter['asked'] ?? 0) >= BglRoster::bounded('BGL_COURIER_WAIT_SECONDS', 180, 30, 3600);
        $params = ['playthrough_id' => $playthroughId, 'errand_generation' => $load['generation'], 'letter_id' => $letter['id'],
            'mode' => $release ? 'release' : 'ask',
            'to_name' => mb_substr($letter['npc_name'], 0, GameRpcMethods::MAX_LETTER_FROM, 'UTF-8'), 'fee' => $letter['fee']];
        try {
            $result = $client->call(GameRpcMethods::BGL_LETTER_COLLECT, $params, self::TIMEOUT_MS);
        } catch (GameCallFailedException $error) {
            // A game that refuses the question itself will never take the caps.
            if (in_array($error->errorCode, ['invalid_params', 'method_unavailable'], true)) {
                return $settle('free');
            }
            throw $error;
        }
        $state = $result['state'] ?? null;
        $caps = $result['charged'] ?? null;
        foreach (['playthrough_id', 'errand_generation', 'letter_id'] as $key) {
            if (($result[$key] ?? null) !== $params[$key]) {
                throw new \UnexpectedValueException('bgl.letter.collect answered for another letter');
            }
        }
        if (!in_array($state, self::FEE_STATES, true) || !is_int($caps) || $caps < 0 || $caps > $letter['fee']
            || ($state === 'paid') !== ($caps > 0)) {
            throw new \UnexpectedValueException('bgl.letter.collect answered with an unknown state');
        }
        if ($state === 'unknown') {
            \Logger::warn("[bgl-letters] letter {$letter['id']}: the game could not confirm the courier's caps; the letter is sent.");

            return $settle('free');
        }

        return $state === 'waiting' ? null : $settle($state, $caps);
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
     * playthrough's newest game time, or later when routesEnabled() and the walk from where the running flat game says the
     * player is to the NPC's newest position is longer on the stored graph (at most MAX_ROUTED_HOURS); the time is fixed when
     * the letter is sent. The NPC reads it on its next inner-life run. Returns the letter id and its travel hours, or the
     * refusal: `disabled`, `not_on_roster`, `no_game_time`, `daily_limit` (BGL_LETTERS_PER_DAY letters sent this game day),
     * `bad_body` or `letter_pending` (the NPC has not read the last one yet).
     *
     * @return array{letter_id: int, travel_hours: float, fee: int}|string
     */
    public static function write(string $playthroughId, string $npcFormId, string $body): array|string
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
        $daily = BglRoster::bounded('BGL_LETTERS_PER_DAY', 0, 0, 100);
        if ($daily > 0 && BglLife::countPlayerLetters(null, $playthroughId, $load,
            intdiv($load['gamets'], BglInnerLife::GAMETS_PER_DAY) * BglInnerLife::GAMETS_PER_DAY) >= $daily) {
            return 'daily_limit';
        }
        $travel = self::travel();
        if (self::routesEnabled()) {
            try {
                $player = BglTracker::livePlayer($playthroughId, BglMap::PLAYER_TIMEOUT_MS);
                $recipient = BglPosition::newest(null, $playthroughId, $npcFormId);
                $hours = $player === null || $recipient === null ? null : BglRoutes::hours(['interior' => $player['interior'],
                    'x' => $player['x'], 'y' => $player['y'], 'z' => $player['z'], 'cell_form_id' => $player['cell']['form_id'] ?? null,
                    'cell_plugin' => $player['cell']['plugin'] ?? null, 'worldspace_form_id' => $player['worldspace']['form_id'] ?? null,
                    'worldspace_plugin' => $player['worldspace']['plugin'] ?? null], $recipient);
            } catch (\Throwable) {
                $hours = null; // An estimate that cannot be made leaves the fixed time.
            }
            if ($hours !== null) {
                $travel = max($travel, (int) ceil(min($hours, self::MAX_ROUTED_HOURS) * NpcTaskActions::GAMETS_PER_HOUR));
            }
        }
        $fee = self::fee();
        $id = BglLife::writePlayerLetter(null, $playthroughId, $npcFormId, (string) $npc['npc_name'], $body, $load,
            $load['gamets'] + $travel, $fee);

        return $id === null ? 'letter_pending'
            : ['letter_id' => $id, 'travel_hours' => round($travel / NpcTaskActions::GAMETS_PER_HOUR, 2), 'fee' => $fee];
    }
}
