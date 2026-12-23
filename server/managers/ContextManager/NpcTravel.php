<?php

/**
 * NPC editor game actions (CHIM 4 #567, for Fallout 4): Visit, Bring here and Send back (game RPC npc.travel), and Say a line
 * (npc.say). Both run in the loaded game only, through the edit API (api/v1/editing/index.php).
 *
 * The page names an NPC; the server finds the loaded session (AiQuest::loadedSession) and the NPC's actor in its playthrough
 * (Npc::liveActor). The channel must hold exactly that session, and the game must not be paused (GameStateGuard). One call
 * carries the playthrough, the session, a fresh request id and the NPC; the answer counts only when it echoes all of them and
 * names a known outcome. Nothing is retried: an unanswered call is `unavailable`, and the page says the outcome is unknown.
 * A line the game took (`sent`) is written once to the event log as the NPC's spoken line to the player. Say a line is limited
 * to one line every RATE_SECONDS. The game's error text and the internal reason are never returned.
 */

declare(strict_types=1);

namespace Synth\Managers\ContextManager;

use Closure;
use Synth\Managers\GameRpc\AdvertisedMethods;
use Synth\Managers\GameRpc\GameCallFailedException;
use Synth\Managers\GameRpc\GameRpcClient;
use Synth\Managers\GameRpc\GameRpcException;
use Synth\Managers\GameRpc\GameRpcMethods;

final class NpcTravel
{
    /** What the game did with a move; `unavailable` means the outcome is unknown. */
    public const OUTCOMES = ['done', 'blocked', 'no_return', 'full'];
    /** No loaded game, or the channel holds another session than the loaded one. */
    public const INACTIVE = 'inactive';
    /** The NPC has no actor in the loaded playthrough. */
    public const NO_ACTOR = 'no_actor';
    public const PAUSED = 'paused';
    public const RATE_LIMITED = 'rate_limited';
    public const UNAVAILABLE = 'unavailable';
    public const RATE_SECONDS = 3;

    private const TRAVEL_TIMEOUT_MS = 6000;
    private const SAY_TIMEOUT_MS = 2000;
    private const ECHO_KEYS = ['playthrough_id', 'session_id', 'request_id', 'form_id', 'origin_plugin'];

    /**
     * @param Closure(): (array{playthrough_id: string, session_id: string}|null) $load the loaded session
     * @param Closure(string): bool $onlyBound whether the channel holds exactly this session
     * @param Closure(int, string): (array{form_id: string, origin_plugin: string, name: string}|null) $actor
     * @param Closure(string): GameRpcClient $clientFor
     * @param Closure(): bool $paused whether the game is paused (GameStateGuard)
     * @param Closure(): bool $admitSay takes one Say a line from the rate limit, false when it is spent
     * @param Closure(array{playthrough_id: string, session_id: string}, array{name: string}, string): void $recordLine
     */
    public function __construct(
        private readonly Closure $load,
        private readonly Closure $onlyBound,
        private readonly Closure $actor,
        private readonly Closure $clientFor,
        private readonly Closure $paused,
        private readonly Closure $admitSay,
        private readonly Closure $recordLine,
    ) {
    }

    /** The actions over the real channel and database. */
    public static function createDefault(): self
    {
        return new self(
            static function (): ?array {
                $session = \Synth\Core\Entities\System\AiQuest::loadedSession();

                return is_array($session) ? ['playthrough_id' => (string) $session['playthrough_id'],
                    'session_id' => (string) $session['session_id']] : null;
            },
            static fn (string $session): bool => \Synth\Managers\GameRpc\RpcLoopback::isOnlyBoundSession($session, microtime(true) + 1.0),
            static fn (int $npcId, string $playthrough): ?array => \Synth\Core\Entities\System\Npc::liveActor($npcId, $playthrough),
            static fn (string $session): GameRpcClient => \Synth\Managers\GameRpc\GameRpc::forSession($session),
            static fn (): bool => \Synth\Managers\GameRpc\GameStateGuard::live()->shouldWait(),
            self::admitSayOncePerWindow(...),
            self::recordSpokenLine(...),
        );
    }

    /**
     * Visit, Bring here (`teleport`) or Send back (`return`) one NPC: {"state": done|blocked|no_return|full, "can_return"},
     * or {"state": inactive|no_actor|paused} before anything is sent, or {"state": unavailable, "reason"}.
     *
     * @return array<string, mixed>
     */
    public function travel(int $npcId, string $action): array
    {
        if (!in_array($action, GameRpcMethods::TRAVEL_ACTIONS, true)) {
            throw new \InvalidArgumentException('Unknown move.');
        }
        $scope = $this->scope($npcId, GameRpcMethods::NPC_TRAVEL);
        if (!isset($scope['params'])) {
            return $scope;
        }
        $reply = $this->call($scope['client'], GameRpcMethods::NPC_TRAVEL, $scope['params'] + ['action' => $action],
            self::TRAVEL_TIMEOUT_MS);
        if (isset($reply['state'])) {
            return $reply;
        }
        if (($reply['action'] ?? null) !== $action || !in_array($reply['outcome'] ?? null, self::OUTCOMES, true)
            || !is_bool($reply['can_return'] ?? null) || count($reply) !== 8) {
            return ['state' => self::UNAVAILABLE, 'reason' => 'invalid_reply'];
        }

        return ['state' => $reply['outcome'], 'can_return' => $reply['can_return']];
    }

    /**
     * Say a line: {"state": sent|not_sent}, or {"state": inactive|no_actor|paused|rate_limited}, or {"state": unavailable,
     * "reason"}. A sent line is written to the event log once.
     *
     * @return array<string, mixed>
     */
    public function say(int $npcId, string $text): array
    {
        $text = trim($text);
        if (GameRpcMethods::cleanParams(GameRpcMethods::NPC_SAY, ['playthrough_id' => 'p', 'session_id' => 's',
            'request_id' => 'r', 'form_id' => '0x00000001', 'origin_plugin' => 'Fallout4.esm', 'text' => $text]) === null) {
            throw new \InvalidArgumentException('A line is 1 to 500 characters.');
        }
        $scope = $this->scope($npcId, GameRpcMethods::NPC_SAY);
        if (!isset($scope['params'])) {
            return $scope;
        }
        if (!($this->admitSay)()) {
            return ['state' => self::RATE_LIMITED];
        }
        $reply = $this->call($scope['client'], GameRpcMethods::NPC_SAY, $scope['params'] + ['text' => $text], self::SAY_TIMEOUT_MS);
        if (isset($reply['state'])) {
            return $reply;
        }
        $state = $reply['state_reply'] ?? null;
        if (!in_array($state, ['sent', 'not_sent'], true) || count($reply) !== 6) {
            return ['state' => self::UNAVAILABLE, 'reason' => 'invalid_reply'];
        }
        if ($state === 'sent') {
            ($this->recordLine)($scope['load'], $scope['actor'], $text);
        }

        return ['state' => $state];
    }

    /**
     * Only a committed, single-use errand claim can send a line or visit this NPC.
     * Check again after channel discovery. Never retry or infer success from an unanswered call.
     */
    public function runErrand(array $ids, ?string $line, Closure $authorized): string
    {
        $method = $line === null ? GameRpcMethods::NPC_TRAVEL : GameRpcMethods::NPC_SAY;
        if (!($this->onlyBound)($ids['session_id']) || ($this->paused)()) {
            return 'unavailable';
        }
        $client = ($this->clientFor)($ids['session_id']);
        if (!(new AdvertisedMethods($client))->supports($method) || !$authorized()) {
            return 'unavailable';
        }
        if ($line !== null && !($this->admitSay)()) {
            return 'rate_limited';
        }
        $params = $ids + ($line === null ? ['action' => 'visit'] : ['text' => $line]);
        $reply = $this->call($client, $method, $params, $line === null ? self::TRAVEL_TIMEOUT_MS : self::SAY_TIMEOUT_MS);
        if (isset($reply['state']) || ($reply['errand_generation'] ?? null) !== $ids['errand_generation']) {
            return 'unknown';
        }
        if ($line !== null) {
            return count($reply) === 7 && in_array($reply['state_reply'] ?? null, ['sent', 'not_sent'], true)
                ? $reply['state_reply'] : 'unknown';
        }

        return count($reply) === 9 && ($reply['action'] ?? null) === 'visit' && is_bool($reply['can_return'] ?? null)
            && in_array($reply['outcome'] ?? null, self::OUTCOMES, true) ? $reply['outcome'] : 'unknown';
    }

    /**
     * The loaded session, the NPC's actor and a client that offers the method, with the call's ids; or the refusal.
     *
     * @return array<string, mixed>
     */
    private function scope(int $npcId, string $method): array
    {
        $load = ($this->load)();
        if ($load === null || !($this->onlyBound)($load['session_id'])) {
            return ['state' => self::INACTIVE];
        }
        $actor = ($this->actor)($npcId, $load['playthrough_id']);
        if ($actor === null) {
            return ['state' => self::NO_ACTOR];
        }
        if (($this->paused)()) {
            return ['state' => self::PAUSED];
        }
        $client = ($this->clientFor)($load['session_id']);
        if (!(new AdvertisedMethods($client))->supports($method)) {
            return ['state' => self::UNAVAILABLE, 'reason' => 'method_not_offered'];
        }

        return ['load' => $load, 'actor' => $actor, 'client' => $client, 'params' => [
            'playthrough_id' => $load['playthrough_id'],
            'session_id' => $load['session_id'],
            'request_id' => 'npc-editor-' . bin2hex(random_bytes(8)),
            'form_id' => $actor['form_id'],
            'origin_plugin' => $actor['origin_plugin'],
        ]];
    }

    /**
     * One call, never retried. Returns the reply (npc.say's `state` moved to `state_reply`) when it echoes every id, else
     * {"state": unavailable, "reason"}.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function call(GameRpcClient $client, string $method, array $params, int $timeoutMs): array
    {
        if (GameRpcMethods::cleanParams($method, $params) === null) {
            return ['state' => self::UNAVAILABLE, 'reason' => 'invalid_actor'];
        }
        try {
            $reply = $client->call($method, $params, $timeoutMs);
        } catch (GameCallFailedException $failed) {
            return ['state' => self::UNAVAILABLE, 'reason' => $failed->errorCode];
        } catch (GameRpcException $failed) {
            return ['state' => self::UNAVAILABLE, 'reason' => (new \ReflectionClass($failed))->getShortName()];
        }
        if (array_key_exists('state_reply', $reply) || ($method === GameRpcMethods::NPC_TRAVEL && array_key_exists('state', $reply))) {
            return ['state' => self::UNAVAILABLE, 'reason' => 'invalid_reply'];
        }
        foreach (self::ECHO_KEYS as $key) {
            if (($reply[$key] ?? null) !== $params[$key]) {
                return ['state' => self::UNAVAILABLE, 'reason' => 'echo_mismatch'];
            }
        }
        if ($method === GameRpcMethods::NPC_SAY && array_key_exists('state', $reply)) {
            $reply['state_reply'] = $reply['state'];
            unset($reply['state']);
        }

        return $reply;
    }

    /** One Say a line per RATE_SECONDS for this install, kept in a locked runtime file; a file that cannot be used refuses. */
    private static function admitSayOncePerWindow(): bool
    {
        $handle = @fopen(\Synth\Lib\RuntimeTemp::path('npc-editor-say.rate'), 'c+');
        if ($handle === false) {
            return false;
        }
        try {
            if (!flock($handle, LOCK_EX)) {
                return false;
            }
            $last = (int) stream_get_contents($handle);
            $now = time();
            if ($last > $now - self::RATE_SECONDS && $last <= $now) {
                return false;
            }
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, (string) $now);
            fflush($handle);

            return true;
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * Writes the sent line once to the event log: a `chat` row spoken by the NPC to the player at the load's newest game
     * time, so it shows in the NPC's history.
     *
     * @param array{playthrough_id: string, session_id: string} $load
     * @param array{name: string} $actor
     */
    private static function recordSpokenLine(array $load, array $actor, string $text): void
    {
        $context = \Synth\Core\Entities\System\BglLife::load(null, $load['session_id'], $load['playthrough_id']);
        $name = str_replace('|', ' ', trim($actor['name']));
        $player = str_replace('|', ' ', trim((string) ($context['player'] ?? '')));
        $player = $player !== '' ? $player : 'the player';
        $now = time();
        (new \Synth\Core\DbManager\Dao\NpcManagerDao(\Synth\Bootstrap::db()))->insertEvent([
            'ts' => $now,
            'gamets' => (int) ($context['gamets'] ?? 0),
            'type' => 'chat',
            'data' => "{$name}: {$text} (Talking to {$player})",
            'sess' => 'npc_editor',
            'localts' => $now,
            'people' => '|' . $name . '|' . ($player !== 'the player' ? $player . '|' : ''),
            'location' => (string) ($context['location'] ?? ''),
            'party' => '[]',
            'delivery_state' => 'spoken',
        ]);
    }
}
