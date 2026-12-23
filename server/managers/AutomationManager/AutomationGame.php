<?php

/**
 * The loaded game as automations see it, for one pass: what automation.state reads (the clock, the player, up to eight NPCs
 * a call), the orders npc.order gives and the narrator lines narrator.cue asks for. Readings are cached for the pass, so every
 * script and trigger of it sees one moment.
 *
 * It exists only while the game channel holds exactly the loaded session and that game lists both methods (Fallout 4 flat).
 * A reply that is lost, or that answers something else, throws a GameRpcException: the caller keeps what is settled and asks
 * again on the next pass with the same request id, which the game answers without acting twice.
 */
declare(strict_types=1);

namespace Synth\Managers\AutomationManager;

use InvalidArgumentException;
use Synth\Core\Entities\System\AiQuest;
use Synth\Core\Entities\System\AutomationFeed;
use Synth\Core\Entities\System\BglLife;
use Synth\Managers\GameRpc\AdvertisedMethods;
use Synth\Managers\GameRpc\GameCallFailedException;
use Synth\Managers\GameRpc\GameRpc;
use Synth\Managers\GameRpc\GameRpcClient;
use Synth\Managers\GameRpc\GameRpcMethods;
use Synth\Managers\GameRpc\RpcLoopback;

final class AutomationGame
{
    /** Why no script can run now. */
    public const NO_LOAD = 'no_load';
    public const NOT_CONNECTED = 'not_connected';
    public const UNSUPPORTED = 'unsupported';
    private const TIMEOUT_MS = 1500;
    private const ROLE_CANDIDATES = 8;

    /** @var array<string, mixed>|null the clock, menu and player of the first reading */
    private ?array $reading = null;
    /** @var array<int, array<string, mixed>|null> NPC id => its reading; null when the game does not know it */
    private array $npcs = [];
    /** @var array<int, array<string, mixed>|null> NPC id => id, name, form_id and origin_plugin */
    private array $actors = [];
    /** @var array<int, true> */
    private array $wanted = [];
    /** @var array{session_id: string, generation: int, sequence: int, gamets: int}|null|false */
    private array|false|null $context = false;

    private function __construct(
        private readonly GameRpcClient $client,
        public readonly string $playthrough,
        public readonly string $session,
        public readonly int $generation,
        private readonly bool $narrates,
    ) {
    }

    /** The loaded game, or why no script can run now. */
    public static function connect(): self|string
    {
        $load = AiQuest::loadedSession();
        if ($load === null) {
            return self::NO_LOAD;
        }
        $session = (string) $load['session_id'];
        if (!RpcLoopback::isOnlyBoundSession($session, microtime(true) + 1.0)) {
            return self::NOT_CONNECTED;
        }
        $client = GameRpc::forSession($session);
        $methods = new AdvertisedMethods($client);
        if ($methods->methods() === []) {
            return self::NOT_CONNECTED;
        }
        if (!$methods->supports(GameRpcMethods::AUTOMATION_STATE) || !$methods->supports(GameRpcMethods::NPC_ORDER)) {
            return self::UNSUPPORTED;
        }

        return new self($client, (string) $load['playthrough_id'], $session, (int) $load['active_generation'],
            $methods->supports(GameRpcMethods::NARRATOR_CUE));
    }

    /** Asks for these NPCs together with the next reading. @param list<int> $npcs */
    public function want(array $npcs): void
    {
        foreach ($npcs as $npc) {
            if ($npc > 0) {
                $this->wanted[$npc] = true;
            }
        }
    }

    /** The game clock (NpcTaskActions::GAMETS_PER_HOUR an hour). */
    public function gamets(): int
    {
        return $this->reading()['game_time_ticks'];
    }

    /** Whether a menu holds the game: nothing is ordered or decided then. */
    public function paused(): bool
    {
        return $this->reading()['menu'];
    }

    /** @return array{in_combat: bool, interior: bool, cell: ?array<string, string>, worldspace: ?array<string, string>, location: ?array<string, string>} */
    public function player(): array
    {
        return $this->reading()['player'];
    }

    /** What the player calls where they are: the location, else the cell, else the world. */
    public function placeName(): ?string
    {
        foreach (['location', 'cell', 'worldspace'] as $kind) {
            $name = trim($this->player()[$kind]['name'] ?? '');
            if ($name !== '') {
                return $name;
            }
        }

        return null;
    }

    /** The NPC's live reading, or null when this game has no such actor now. @return array<string, mixed>|null */
    public function npc(int $id): ?array
    {
        if (!array_key_exists($id, $this->npcs)) {
            $this->want([$id]);
            $this->read($id);
        }

        return $this->npcs[$id] ?? null;
    }

    /** @return array{id: int, name: string, form_id: string, origin_plugin: string}|null */
    public function actor(int $id): ?array
    {
        return $this->actors[$id] ??= AutomationFeed::npc($this->playthrough, $id);
    }

    /** One live fact a condition or a value names; null when it is unknown now. */
    public function fact(string $read, ?int $npc): mixed
    {
        if (!str_starts_with($read, 'npc.')) {
            return match ($read) {
                'player.in_combat' => $this->player()['in_combat'],
                'player.interior' => $this->player()['interior'],
                'player.location' => $this->placeName(),
                'game.day' => intdiv($this->gamets(), ScriptSteps::GAMETS_PER_DAY),
                'game.hour' => round(($this->gamets() % ScriptSteps::GAMETS_PER_DAY) * 24 / ScriptSteps::GAMETS_PER_DAY, 2),
                default => null,
            };
        }
        $row = $npc === null || $npc < 1 ? null : $this->npc($npc);
        if ($read === 'npc.loaded') {
            return $row !== null && $row['loaded'];
        }

        return $row === null ? null : match ($read) {
            'npc.alive' => $row['alive'],
            'npc.in_combat' => $row['in_combat'],
            'npc.hostile' => $row['hostile'],
            'npc.follower' => $row['teammate'],
            'npc.distance' => $row['distance'],
            'npc.sees_player' => $row['sees_player'],
            'npc.location' => ($row['location']['name'] ?? '') === '' ? null : $row['location']['name'],
            default => null,
        };
    }

    /** Who fits a role now: the nearest living person who is not hostile, a companion for `follower`. @return array{npc: int, name: string} */
    public function role(string $role): array
    {
        $people = AutomationFeed::peopleSeen($this->playthrough, $this->session, self::ROLE_CANDIDATES);
        $this->want(array_column($people, 'id'));
        $best = null;
        foreach ($people as $person) {
            $row = $this->npc($person['id']);
            if ($row === null || !$row['loaded'] || !$row['alive'] || $row['hostile'] || $row['distance'] === null
                || ($role === 'follower' && !$row['teammate'])) {
                continue;
            }
            if ($best === null || $row['distance'] < $best[0]) {
                $best = [$row['distance'], ['npc' => $person['id'], 'name' => $person['name']]];
            }
        }
        if ($best === null) {
            throw new InvalidArgumentException($role === 'follower' ? 'No companion is with the player.' : 'Nobody friendly is near the player.');
        }

        return $best[1];
    }

    /**
     * Gives or re-asks one order. The same $requestId never acts twice.
     *
     * @param array<string, mixed> $arguments
     * @return array{state: string, detail: string, at_place: bool} state is pending, done or refused
     */
    public function order(int $npc, string $action, array $arguments, string $requestId): array
    {
        $actor = $this->actor($npc);
        if ($actor === null) {
            return ['state' => 'refused', 'detail' => 'This NPC is not in the loaded game.', 'at_place' => false];
        }
        $params = $this->ids($requestId) + ['form_id' => $actor['form_id'], 'origin_plugin' => $actor['origin_plugin'], 'action' => $action]
            + ($arguments === [] ? [] : ['arguments' => $arguments]);
        if (GameRpcMethods::cleanParams(GameRpcMethods::NPC_ORDER, $params) === null) {
            return ['state' => 'refused', 'detail' => 'The game cannot take this order.', 'at_place' => false];
        }
        $reply = $this->client->call(GameRpcMethods::NPC_ORDER, $params, self::TIMEOUT_MS);
        foreach (['playthrough_id', 'session_id', 'request_id', 'form_id', 'origin_plugin', 'action'] as $key) {
            if (($reply[$key] ?? null) !== $params[$key]) {
                throw new GameCallFailedException('invalid_reply');
            }
        }
        if (!in_array($reply['state'] ?? null, ['pending', 'done', 'refused'], true) || !is_string($reply['detail'] ?? null)
            || !is_bool($reply['at_place'] ?? null)) {
            throw new GameCallFailedException('invalid_reply');
        }

        return ['state' => $reply['state'], 'detail' => $reply['detail'], 'at_place' => $reply['at_place']];
    }

    /**
     * Asks the game to let its private narrator speak the stored line with this id. False when it will not: an older client, or
     * no narrator is selected. The game keeps the cue until the narrator is free and then sends it as an automatic narrator turn.
     */
    public function cue(string $requestId): bool
    {
        if (!$this->narrates) {
            return false;
        }
        $params = $this->ids($requestId);
        $reply = $this->client->call(GameRpcMethods::NARRATOR_CUE, $params, self::TIMEOUT_MS);
        if (array_intersect_key($reply, $params) != $params || !in_array($reply['state'] ?? null, ['queued', 'refused'], true)) {
            throw new GameCallFailedException('invalid_reply');
        }

        return $reply['state'] === 'queued';
    }

    /** The newest context of this load, for what a script writes into the save; null while there is none. @return array<string, mixed>|null */
    public function context(): ?array
    {
        if ($this->context === false) {
            $this->context = BglLife::load(null, $this->session, $this->playthrough);
        }

        return $this->context !== null && (int) $this->context['generation'] === $this->generation ? $this->context : null;
    }

    /** @return array<string, mixed> */
    private function reading(): array
    {
        if ($this->reading === null) {
            $this->read(null);
        }

        return $this->reading;
    }

    /** One automation.state call for $npc and as many other wanted NPCs as fit. */
    private function read(?int $npc): void
    {
        $ids = array_values(array_unique(array_filter(
            [$npc, ...array_keys($this->wanted)],
            fn (?int $id): bool => $id !== null && !array_key_exists($id, $this->npcs)
        )));
        $asked = [];
        foreach ($ids as $id) {
            $actor = $this->actor($id);
            if ($actor === null) {
                $this->npcs[$id] = null;
            } elseif (count($asked) < GameRpcMethods::MAX_STATE_ACTORS) {
                $asked[$id] = ['form_id' => $actor['form_id'], 'origin_plugin' => $actor['origin_plugin']];
            }
        }
        if ($asked === [] && $this->reading !== null) {
            return;
        }
        $params = $this->ids('auto-state-'.bin2hex(random_bytes(8))) + ['actors' => array_values($asked)];
        $reply = $this->client->call(GameRpcMethods::AUTOMATION_STATE, $params, self::TIMEOUT_MS);
        $player = $reply['player'] ?? null;
        if (($reply['playthrough_id'] ?? null) !== $this->playthrough || ($reply['session_id'] ?? null) !== $this->session
            || ($reply['request_id'] ?? null) !== $params['request_id'] || !is_int($reply['game_time_ticks'] ?? null)
            || $reply['game_time_ticks'] < 0 || !is_bool($reply['menu'] ?? null) || !is_array($player)
            || !is_bool($player['in_combat'] ?? null) || !is_bool($player['interior'] ?? null) || !is_array($reply['actors'] ?? null)) {
            throw new GameCallFailedException('invalid_reply');
        }
        foreach (['cell', 'worldspace', 'location'] as $kind) {
            $player[$kind] = self::form($player[$kind] ?? null);
        }
        $this->reading ??= ['game_time_ticks' => $reply['game_time_ticks'], 'menu' => $reply['menu'], 'player' => $player];
        foreach ($asked as $id => $actor) {
            $this->npcs[$id] = null;
            foreach ($reply['actors'] as $row) {
                if (is_array($row) && strcasecmp((string) ($row['form_id'] ?? ''), $actor['form_id']) === 0
                    && strcasecmp((string) ($row['origin_plugin'] ?? ''), $actor['origin_plugin']) === 0) {
                    $distance = $row['distance'] ?? null;
                    $this->npcs[$id] = ['distance' => is_int($distance) || is_float($distance) ? round((float) $distance, 1) : null,
                        'sees_player' => is_bool($row['sees_player'] ?? null) ? $row['sees_player'] : null,
                        'location' => self::form($row['location'] ?? null)]
                        + array_map(static fn (string $key): bool => ($row[$key] ?? null) === true,
                            array_combine($flags = ['loaded', 'alive', 'in_combat', 'hostile', 'teammate'], $flags));
                }
            }
        }
    }

    /** @return array{form_id: string, origin_plugin: string, name: string}|null */
    private static function form(mixed $form): ?array
    {
        return is_array($form) && is_string($form['form_id'] ?? null) && is_string($form['origin_plugin'] ?? null)
            ? ['form_id' => $form['form_id'], 'origin_plugin' => $form['origin_plugin'], 'name' => is_string($form['name'] ?? null) ? $form['name'] : '']
            : null;
    }

    /** @return array{playthrough_id: string, session_id: string, request_id: string} */
    private function ids(string $requestId): array
    {
        return ['playthrough_id' => $this->playthrough, 'session_id' => $this->session, 'request_id' => $requestId];
    }
}
