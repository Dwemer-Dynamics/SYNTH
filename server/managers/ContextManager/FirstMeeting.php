<?php

// Tells an NPC that has barely talked with the player to treat them as someone new (First-Meeting Length).

declare(strict_types=1);

namespace Synth\Managers\ContextManager;

use Synth\Core\Entities\System\NpcRecentHistory;
use Synth\Managers\ConfigManager\ConfigManager;

final class FirstMeeting
{
    public const SETTING = 'FIRST_MEETING_EXCHANGES';
    private const MAX = 50;

    /**
     * The <first_meeting> block for the speaking NPC's answer to the player, or ''. An earlier exchange is a request the NPC
     * answered to the player aloud, read through the loaded save's history ancestry, so another save's talks never count.
     */
    public static function forCurrentRequest(): string
    {
        $db = \Synth\Bootstrap::db();
        if (!is_object($db) || !function_exists('synth_npc_native_request') || !synth_npc_native_request()
            || synth_protocol_response_is_narrator() || Spectator::npcTurn()
            || !in_array(\Synth\Bootstrap::gameRequest()[0] ?? null, ['inputtext', 'inputtext_s', 'input_audio'], true)
            || !synthPromptContextOptionEnabled('enabled_added_sections', 'first_meeting')) {
            return '';
        }
        // Only the NPC that speaks, as EditorNotes checks: never another responder, the player's voice or a narrator.
        $role = \Synth\Bootstrap::config('SYNTH_SPEECH_ROLE');
        $actor = trim((string) (\Synth\Bootstrap::config('SYNTH_NAME') ?? ''));
        $current = trim((string) ((\Synth\Bootstrap::config('SYNTH_CORE_CURRENT_NPC_DATA') ?? [])['npc_name'] ?? ''));
        if (($role !== null && $role !== 'npc') || $actor === '' || mb_strtolower($current) !== mb_strtolower($actor)) {
            return '';
        }
        try {
            $limit = min(self::MAX, (int) ConfigManager::shared()->effective(self::SETTING));
            if ($limit < 1) {
                return '';
            }
            $count = $db->withNativeRequestLock(static fn ($connection, array $event): int =>
                NpcRecentHistory::exchangesWithPlayer($db, synth_protocol_history_cte($db, $event, $actor),
                    (string) ($event['request_id'] ?? ''), $limit), 2000);
        } catch (\SYNTHProtocolCancelled $cancelled) {
            throw $cancelled;
        } catch (\Throwable $exception) {
            \Synth\Lib\Logger::log(\Synth\Lib\Logger::WARN, 'FirstMeeting', 'Earlier talks were not counted (' . $exception::class . ').');
            return '';
        }

        return is_int($count) ? self::section($count, $limit, $actor, trim((string) (\Synth\Bootstrap::config('PLAYER_NAME') ?? ''))) : '';
    }

    /** The block for $count earlier exchanges, or '' from $limit on. */
    public static function section(int $count, int $limit, string $npc, string $player): string
    {
        if ($count >= $limit) {
            return '';
        }
        $player = $player === '' ? 'the player' : $player;
        $text = $count === 0
            ? "$npc and $player have never spoken before now. Unless another section says they know each other, $npc treats $player as a"
                . " stranger, does not call $player by name until $player gives it, and does not speak of earlier talks. $npc may still"
                . " know what it has seen or heard about $player."
            : "$npc met $player only lately, and they have spoken just a few times. Unless another section says they know each other,"
                . " they are barely acquainted: $npc uses $player's name only if $player gave it, and then seldom, and does not act as"
                . ' if they share a long past.';

        return "\n\n<first_meeting>\n" . htmlspecialchars($text, ENT_NOQUOTES | ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8') . "\n</first_meeting>";
    }
}
