<?php

/** The short facts scripts and plugins keep about NPCs and the player (the `state` step), as the NPC that answers is told them. */
declare(strict_types=1);

namespace Synth\Managers\AutomationManager;

use Synth\Bootstrap;
use Synth\Core\Entities\System\AiQuest;
use Synth\Core\Entities\System\AutomationFeed;

final class PublicFacts
{
    private const LIMIT = 20;

    /** The live facts about the speaking NPC and the player; '' for a narrator, another speaker or none. */
    public static function promptBlock(): string
    {
        if (!function_exists('synth_npc_native_request') || !synth_npc_native_request() || synth_protocol_response_is_narrator()) {
            return '';
        }
        $role = Bootstrap::config('SYNTH_SPEECH_ROLE');
        $actor = trim((string) (Bootstrap::config('SYNTH_NAME') ?? ''));
        $current = trim((string) ((Bootstrap::config('SYNTH_CORE_CURRENT_NPC_DATA') ?? [])['npc_name'] ?? ''));
        if (($role !== null && $role !== 'npc') || $actor === '' || mb_strtolower($current) !== mb_strtolower($actor)) {
            return '';
        }
        $load = AiQuest::loadedSession();
        if ($load === null) {
            return '';
        }
        $npc = [];
        $player = [];
        foreach (AutomationFeed::facts((string) $load['playthrough_id'], (string) $load['session_id'], [mb_strtolower($actor)], self::LIMIT) as $fact) {
            $line = '- '.str_replace(["\r", "\n", '<', '>'], ' ', $fact['value']);
            if ($fact['name'] === '') {
                $player[] = $line;
            } else {
                $npc[] = $line;
            }
        }

        return ($npc === [] ? '' : "\n\n<public_facts_about_you>\nTrue of you right now, and plain for others to see:\n".implode("\n", $npc)."\n</public_facts_about_you>")
            .($player === [] ? '' : "\n\n<public_facts_about_the_player>\nTrue of the player right now, and plain for others to see:\n".implode("\n", $player)
                ."\n</public_facts_about_the_player>");
    }
}
