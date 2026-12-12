<?php

declare(strict_types=1);

namespace Synth\Managers\CharacterManager;

use Synth\Core\Entities\System\ChatPanel;

/**
 * The latest mood of each NPC in the active load, for the in-game chat panel (P48). The dialogue pipeline records the mood
 * of every NPC line it emits; the history read shows the addressed NPC's. A mood from another load is never shown.
 */
final class NpcMood
{
    /** Records $mood for the NPC named $name in the current request's load. Never throws: a lost mood only hides it. */
    public static function record(string $name, string $mood): void
    {
        try {
            $mood = mb_substr(trim($mood), 0, 32);
            if (trim($name) === '' || $mood === '' || !function_exists('synth_protocol_response_context')) return;
            $context = synth_protocol_response_context();
            if (($context['protocol_version'] ?? 0) !== 2 || ($context['session_id'] ?? '') === '') return;
            ChatPanel::recordMood($context['session_id'], intval($context['generation']), $name, $mood);
        } catch (\Throwable $error) {
            \Logger::warn('[npc_mood] not recorded: ' . get_class($error));
        }
    }
}
