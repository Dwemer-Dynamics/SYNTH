<?php

/**
 * The NPC's ReadBook action (managers/ActionsManager, dispatch server_action). When the model chooses it, the NPC reads
 * the first passage of that text aloud in the same response through CompanionReading, exactly as after "read me
 * <title>", and nothing is sent to the game. Later passages follow the player's "keep reading" as usual.
 */

namespace Synth\Managers\ReadingManager;

use Synth\Lib\Logger;

// No strict_types: it calls the legacy response functions with their loosely typed values, like TurnCompanionReading.
final class ReadBookAction
{
    public const CODE = 'ReadBook';

    /** True when the command is ReadBook: it is then handled here and must not be buffered for the game. */
    public static function consume(string $speaker, string $commandName, string $title): bool
    {
        $code = function_exists('getFunctionCodeName') ? getFunctionCodeName($commandName) : false;
        if ((is_string($code) && $code !== '' ? $code : $commandName) !== self::CODE) {
            return false;
        }
        $db = \Synth\Bootstrap::db();
        $event = \Synth\Bootstrap::requestEvent()['json'] ?? [];
        $reading = $db === null || empty(\Synth\Bootstrap::claimedRequest()) ? null
            : CompanionReading::forTitle($db, $event, static fn () => synth_protocol_current_context($db, $event), $title, $speaker);
        if ($reading === null) {
            // The NPC never saw a text by that title; its own reply stands and nothing is read.
            Logger::log(Logger::INFO, 'reading', 'ReadBook found no stored text for ' . substr($title, 0, 128));
            return true;
        }
        synth_protocol_assert_request_active();
        \Synth\Bootstrap::set('SCRIPTLINE_LISTENER', $reading['listener']['display_name'] ?? \Synth\Bootstrap::config('PLAYER_NAME'));
        returnLines($reading['lines'], true, false);
        synth_protocol_assert_request_active();
        ($reading['commit'])();
        return true;
    }
}
