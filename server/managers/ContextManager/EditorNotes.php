<?php

// The notes the NPC editor told the speaking NPC (History > Add Event), read back into its prompt so it remembers them.

declare(strict_types=1);

namespace Synth\Managers\ContextManager;

use Synth\Core\Entities\System\NpcRecentHistory;

final class EditorNotes
{
    // As many recent notes as CHIM 4's memory recall would bring back for a short conversation.
    private const LIMIT = 10;

    /**
     * The block for the speaking NPC on a native turn, or ''. The read follows the loaded save's history ancestry, so a note
     * from another save or a rolled-back branch never appears; a note added after the last published context shows from the
     * next turn.
     */
    public static function promptBlock(object $db): string
    {
        if (!function_exists('synth_npc_native_request') || !synth_npc_native_request() || synth_protocol_response_is_narrator()) {
            return '';
        }
        // Switched off in Events NPCs Learn About: the notes stay stored and come back with it.
        if (HistorySources::hides(HistorySources::EDITOR_NOTE)) {
            return '';
        }
        // Only the NPC that speaks, as PrivateThoughts checks: never another responder, the player's voice or a narrator.
        $role = \Synth\Bootstrap::config('SYNTH_SPEECH_ROLE');
        $actor = trim((string) (\Synth\Bootstrap::config('SYNTH_NAME') ?? ''));
        $current = trim((string) ((\Synth\Bootstrap::config('SYNTH_CORE_CURRENT_NPC_DATA') ?? [])['npc_name'] ?? ''));
        if (($role !== null && $role !== 'npc') || $actor === '' || mb_strtolower($current) !== mb_strtolower($actor)) {
            return '';
        }
        // The actor also requires the published context's target to be this NPC.
        $notes = $db->withNativeRequestLock(static fn ($connection, array $event): array =>
            NpcRecentHistory::notesForReader($db, synth_protocol_history_cte($db, $event, $actor), self::LIMIT), 2000);
        if (!is_array($notes) || $notes === []) {
            return '';
        }
        $lines = array_map(static fn (string $note): string => '- ' . str_replace(["\r", "\n"], ' ', $note), $notes);
        return "\n\n<things_you_learned>\nYou learned these and remember them, oldest first:\n" . implode("\n", $lines)
            . "\n</things_you_learned>";
    }
}
