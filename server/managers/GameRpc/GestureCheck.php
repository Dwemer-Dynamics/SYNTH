<?php

// GestureCheck: asks the running game whether an NPC can play each imported gesture of one plugin (`gesture.check`, flat only).
// The game reads the records and plays nothing. An answer for another session, request or plugin is refused.

declare(strict_types=1);

namespace Synth\Managers\GameRpc;

use Closure;
use Synth\Core\DbManager\Editor\EditError;

/** One check against the connected game that offers it. */
final class GestureCheck
{
    public const TIMEOUT_MS = 4000;
    private const STATES = ['ok', 'plugin_missing', 'record_missing', 'not_idle', 'not_playable'];

    /**
     * @param Closure(): list<string> $sessions
     * @param Closure(string): GameRpcClient $clientFor
     */
    public function __construct(private readonly Closure $sessions, private readonly Closure $clientFor)
    {
    }

    public static function live(): self
    {
        return new self(RpcLoopback::boundSessions(...), GameRpc::forSession(...));
    }

    /**
     * One state per local FormID (`0x` and six hex digits), keyed by it.
     *
     * @param list<string> $formIds
     * @return array<string, string>
     * @throws EditError when no connected game can answer
     */
    public function states(string $plugin, array $formIds): array
    {
        foreach (($this->sessions)() as $session) {
            $client = ($this->clientFor)($session);
            if (!(new AdvertisedMethods($client))->supports(GameRpcMethods::GESTURE_CHECK)) {
                continue;
            }
            $states = [];
            foreach (array_chunk(array_values(array_unique($formIds)), GameRpcMethods::MAX_GESTURE_FORMS) as $chunk) {
                $states += self::ask($client, $session, $plugin, $chunk);
            }

            return $states;
        }

        throw EditError::unavailable('Start Fallout 4 with the current SYNTH plugin and load a save first. The game checks that each animation can play. Flat only.');
    }

    /**
     * @param list<string> $chunk
     * @return array<string, string>
     */
    private static function ask(GameRpcClient $client, string $session, string $plugin, array $chunk): array
    {
        $params = ['session_id' => $session, 'request_id' => 'gesture-' . bin2hex(random_bytes(8)), 'plugin' => $plugin, 'form_ids' => $chunk];
        try {
            $reply = $client->call(GameRpcMethods::GESTURE_CHECK, $params, self::TIMEOUT_MS);
        } catch (GameRpcException) {
            throw EditError::unavailable('The game did not check the animations. Load a save, leave any menu and try again.');
        }
        $rows = $reply['states'] ?? null;
        if (($reply['session_id'] ?? null) !== $session || ($reply['request_id'] ?? null) !== $params['request_id']
            || ($reply['plugin'] ?? null) !== $plugin || !is_array($rows) || array_column($rows, 'form_id') !== $chunk
            || count(array_column($rows, 'state')) !== count($chunk) || array_diff(array_column($rows, 'state'), self::STATES) !== []) {
            throw EditError::unavailable('The game returned an unusable animation check. Try again.');
        }

        return array_combine($chunk, array_column($rows, 'state'));
    }
}
