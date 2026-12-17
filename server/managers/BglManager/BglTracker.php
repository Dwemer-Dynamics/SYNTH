<?php

// BglTracker: reads where the roster NPCs are from the running game (CHIM 4 parity: chevo's bgl-track worker and its
// bgl.position.get call; SYNTH's game RPC method is actors.positions, flat only). One read asks for at most 20 due NPCs and
// stores each answered sample in core_bgl_position. It runs only while a game that lists the method is connected and not
// paused; every refusal of the answer is the whole answer's, so nothing half-checked is stored.

declare(strict_types=1);

namespace Synth\Managers\BglManager;

use Synth\Core\Entities\System\BglEnrollment;
use Synth\Core\Entities\System\BglPosition;
use Synth\Managers\GameRpc\AdvertisedMethods;
use Synth\Managers\GameRpc\GameRpcClient;
use Synth\Managers\GameRpc\GameRpcMethods;
use Synth\Managers\GameRpc\NotifyGameRpcClient;
use Synth\Managers\GameRpc\RpcBridge;
use Synth\Managers\GameRpc\RpcLoopback;

/** One bounded position read of due roster NPCs over game RPC. */
final class BglTracker
{
    public const TIMEOUT_MS = 2000;
    // Samples kept per NPC; older ones are removed as new ones arrive.
    public const KEEP_SAMPLES = 48;
    // Real seconds an NPC the game did not have waits before it is asked again (doubling, at most a day).
    public const MISS_WAIT_SECONDS = 600;
    // The player's reference, which only the map asks for.
    private const PLAYER_FORM_ID = '0x00000014';
    private const PLAYER_PLUGIN = 'Fallout4.esm';
    private const NAME_LENGTH = 80;
    private const MAX_COORDINATE = 1000000.0;
    private const FORMS = ['cell', 'worldspace', 'location'];
    private const SAMPLE_KEYS = ['form_id', 'origin_plugin', 'loaded', 'interior', 'dead', 'x', 'y', 'z'];

    /** Due roster NPCs of the playthrough, oldest read first, at most one call's worth. @return list<array{npc_form_id: string, npc_plugin: string}> */
    public static function due(string $playthroughId): array
    {
        return BglEnrollment::due(null, $playthroughId, BglRoster::trackSeconds(), GameRpcMethods::MAX_POSITION_ACTORS);
    }

    /** Whether the session's game answers actors.positions (a flat client that registered it). */
    public static function supported(GameRpcClient $client): bool
    {
        return (new AdvertisedMethods($client))->supports(GameRpcMethods::ACTORS_POSITIONS);
    }

    /**
     * Asks the game where the due NPCs are and stores the answer. Returns how many samples were stored; throws
     * GameRpcException when the call fails and UnexpectedValueException when the answer breaks the contract.
     *
     * @param list<array{npc_form_id: string, npc_plugin: string}> $due
     */
    public static function read(GameRpcClient $client, string $sessionId, string $playthroughId, array $due): int
    {
        if ($due === []) {
            return 0;
        }
        $requestId = 'bgl-' . bin2hex(random_bytes(8));
        $actors = array_map(static fn (array $npc): array => ['form_id' => $npc['npc_form_id'], 'origin_plugin' => $npc['npc_plugin']],
            $due);
        $result = $client->call(GameRpcMethods::ACTORS_POSITIONS,
            ['actors' => $actors, 'playthrough_id' => $playthroughId, 'request_id' => $requestId], self::TIMEOUT_MS);
        if (($result['playthrough_id'] ?? null) !== $playthroughId || ($result['request_id'] ?? null) !== $requestId
            || !is_array($result['positions'] ?? null) || !array_is_list($result['positions'])
            || !is_array($result['missing'] ?? null) || !array_is_list($result['missing'])) {
            throw new \UnexpectedValueException('actors.positions answered for another request or without its lists');
        }
        $samples = [];
        foreach ($result['positions'] as $position) {
            $sample = is_array($position) ? self::sample($position) : null;
            $index = $sample === null ? false : array_search($sample['form_id'], array_column($actors, 'form_id'), true);
            if ($index === false || strcasecmp($actors[$index]['origin_plugin'], $sample['origin_plugin']) !== 0
                || isset($samples[$sample['form_id']])) {
                throw new \UnexpectedValueException('actors.positions answered with a sample that was not asked for or is malformed');
            }
            $samples[$sample['form_id']] = $sample;
        }
        $missing = [];
        foreach ($result['missing'] as $index) {
            if (!is_int($index) || !isset($actors[$index]) || isset($samples[$actors[$index]['form_id']])) {
                throw new \UnexpectedValueException('actors.positions answered with a bad missing index');
            }
            $missing[$actors[$index]['form_id']] = true;
        }
        $gamets = BglEnrollment::newestGamets(null, $sessionId, $playthroughId) ?? 0;
        foreach ($samples as $formId => $sample) {
            BglPosition::add(null, $playthroughId, $formId, $gamets, $sample, self::KEEP_SAMPLES);
        }
        BglEnrollment::clearMisses(null, $playthroughId, array_keys($samples));
        BglEnrollment::recordMisses(null, $playthroughId, array_keys($missing), self::MISS_WAIT_SECONDS);

        return count($samples);
    }

    /**
     * Where the player is now, for the map: one actors.positions call naming only the player, never stored. Null when the
     * game does not answer for the player (an older client lists it as missing); throws GameRpcException when the call fails
     * and UnexpectedValueException when the answer breaks the contract.
     *
     * @return array<string, mixed>|null
     */
    public static function player(GameRpcClient $client, string $playthroughId, int $timeoutMs): ?array
    {
        $requestId = 'bglmap-' . bin2hex(random_bytes(8));
        $result = $client->call(GameRpcMethods::ACTORS_POSITIONS, ['actors' => [['form_id' => self::PLAYER_FORM_ID,
            'origin_plugin' => self::PLAYER_PLUGIN]], 'playthrough_id' => $playthroughId, 'request_id' => $requestId], $timeoutMs);
        if (($result['playthrough_id'] ?? null) !== $playthroughId || ($result['request_id'] ?? null) !== $requestId
            || !is_array($result['positions'] ?? null) || !array_is_list($result['positions']) || count($result['positions']) > 1) {
            throw new \UnexpectedValueException('actors.positions answered for another request or with more than the player');
        }
        if ($result['positions'] === []) {
            return null;
        }
        $sample = is_array($result['positions'][0]) ? self::sample($result['positions'][0]) : null;
        if ($sample === null || $sample['form_id'] !== self::PLAYER_FORM_ID) {
            throw new \UnexpectedValueException('actors.positions answered with a malformed player sample');
        }

        return $sample;
    }

    /**
     * Where the player is now, asked of the running flat game bound to the channel for this playthrough; null when no such
     * game is bound or it does not answer for the player (a busy or older game included). Never stored.
     *
     * @return array<string, mixed>|null
     */
    public static function livePlayer(string $playthroughId, int $timeoutMs): ?array
    {
        foreach (array_slice(RpcLoopback::boundSessions(), 0, RpcBridge::MAX_SESSIONS) as $sessionId) {
            if (BglEnrollment::playthroughOfSession(null, $sessionId) !== $playthroughId) {
                continue;
            }
            try {
                $client = new NotifyGameRpcClient($sessionId);

                return self::supported($client) ? self::player($client, $playthroughId, $timeoutMs) : null;
            } catch (\Throwable) {
                return null;
            }
        }

        return null;
    }

    /**
     * One sample of the answer with every field checked (protocol/v2 rpc-frame $defs/position_sample), or null.
     *
     * @return array<string, mixed>|null
     */
    private static function sample(array $position): ?array
    {
        $forms = [];
        foreach (self::FORMS as $form) {
            foreach (['form_id', 'plugin', 'name'] as $part) {
                $forms[] = "{$form}_{$part}";
            }
        }
        if (array_diff(array_keys($position), self::SAMPLE_KEYS, $forms) !== []
            || array_diff(self::SAMPLE_KEYS, array_keys($position)) !== []
            || !self::formId($position['form_id']) || !self::plugin($position['origin_plugin'])
            || !is_bool($position['loaded']) || !is_bool($position['interior']) || !is_bool($position['dead'])) {
            return null;
        }
        $sample = ['form_id' => $position['form_id'], 'origin_plugin' => $position['origin_plugin'], 'loaded' => $position['loaded'],
            'interior' => $position['interior'], 'dead' => $position['dead']];
        foreach (['x', 'y', 'z'] as $axis) {
            $value = $position[$axis];
            if ((!is_int($value) && !is_float($value)) || !is_finite((float) $value) || abs((float) $value) > self::MAX_COORDINATE) {
                return null;
            }
            $sample[$axis] = (float) $value;
        }
        foreach (self::FORMS as $form) {
            $formId = $position["{$form}_form_id"] ?? null;
            $plugin = $position["{$form}_plugin"] ?? null;
            $name = $position["{$form}_name"] ?? null;
            if ($formId === null && $plugin === null && $name === null) {
                continue;
            }
            if (!self::formId($formId) || !self::plugin($plugin) || ($name !== null && (!is_string($name) || $name === ''
                || mb_strlen($name, 'UTF-8') > self::NAME_LENGTH || !mb_check_encoding($name, 'UTF-8')))) {
                return null;
            }
            $sample[$form] = ['form_id' => $formId, 'plugin' => $plugin, 'name' => $name];
        }
        if ($sample['interior'] && isset($sample['worldspace'])) {
            return null;
        }

        return $sample;
    }

    private static function formId(mixed $value): bool
    {
        return is_string($value) && preg_match('/^0x[0-9A-F]{8}$/D', $value) === 1;
    }

    private static function plugin(mixed $value): bool
    {
        return is_string($value) && strlen($value) <= 255 && preg_match('#^[^/\\\\]+\.(esm|esp|esl)$#D', $value) === 1;
    }
}
