<?php
declare(strict_types=1);

namespace Synth\Managers\SpeechManager;

use Synth\Bootstrap;

// Only the selected graph enters the speech plan and its cache digest. Actor observations stay on the turn.
final class NpcDelivery
{
    private const COMBAT = 'highpass=f=95,equalizer=f=1850:t=q:w=0.8:g=6,'
        . 'acompressor=threshold=-26dB:ratio=6:attack=2:release=55:makeup=3,atempo=1.11,'
        . 'loudnorm=I=-13:TP=-2:LRA=5,aresample=24000,alimiter=limit=0.89:level=false';
    private const SNEAKING = 'highpass=f=260,lowpass=f=8000,equalizer=f=600:t=q:w=0.8:g=-4,'
        . 'acompressor=threshold=-30dB:ratio=2:attack=5:release=80:makeup=1,atempo=0.975,'
        . 'loudnorm=I=-27:TP=-8:LRA=5,aresample=24000,alimiter=limit=0.4:level=false';
    // CHIM 4's drunk voice: slower, swaying pitch and volume. It goes in front of every other graph.
    private const DRUNK = 'atempo=0.9,vibrato=f=1.6:d=0.11,tremolo=f=2.4:d=0.05';

    // Legacy dialogue and triggers bind the responder before speech capture, including combat barks.
    public static function forCurrentSpeaker(array $inputs, string $speaker): array
    {
        if (($inputs['SYNTH_SPEECH_ROLE'] ?? null) !== 'npc' || !Bootstrap::claimedRequest()) return $inputs;
        $target = Bootstrap::config('SYNTH_INPUT_TARGET_IDENTITY');
        $states = Bootstrap::config('SYNTH_TURN_ACTOR_STATES');
        if (!is_array($target) || !is_array($states) || trim($speaker) === ''
            || strcasecmp(trim($speaker), trim($target['display_name'] ?? '')) !== 0) return $inputs;

        return self::apply($inputs, $target, $states);
    }

    public static function apply(array $inputs, array $speaker, array $states): array
    {
        if (empty($speaker['form_id']) || empty($speaker['origin_plugin']) || empty($speaker['playthrough_id'])
            || strcasecmp($speaker['form_id'], '0x00000014') === 0) return $inputs;

        $match = null;
        foreach ($states as $state) {
            $actor = $state['actor'] ?? [];
            if (($actor['playthrough_id'] ?? null) !== $speaker['playthrough_id']
                || strcasecmp($actor['form_id'] ?? '', $speaker['form_id']) !== 0
                || strcasecmp($actor['origin_plugin'] ?? '', $speaker['origin_plugin']) !== 0) continue;
            if ($match !== null || ($actor['runtime_actor_id'] ?? null) !== ($speaker['runtime_actor_id'] ?? null)) {
                return $inputs;
            }
            $match = $state;
        }
        if (($match['alive'] ?? null) !== true || ($match['disabled'] ?? null) !== false
            || ($match['life_state'] ?? null) !== 'alive'
            || in_array($match['posture'] ?? null, ['sleeping', 'want_to_wake'], true)) return $inputs;

        // A trigger label or nearby fight cannot establish combat. A reported empty target can mean searching.
        $graph = null;
        if (($match['in_combat'] ?? null) === true) {
            if (!isset($match['combat_target']) || ($match['combat_target']['observation'] ?? null) === 'identified') {
                $graph = self::COMBAT;
            }
        } elseif (($match['in_combat'] ?? null) === false && ($match['sneaking'] ?? null) === true) {
            $graph = self::SNEAKING;
        }
        // DrunkState reads the current request's answering NPC, which both callers have bound as this speaker.
        // It is read once per request and counts as sober outside a v2 request.
        $drunk = \Synth\Managers\CharacterManager\DrunkState::currentHoursLeft() !== null
            && \Synth\Managers\ConfigManager\ConfigManager::shared()->effective('NPC_DRUNK_VOICE') !== false;

        $filters = $inputs['TTS_FFMPEG_FILTERS'] ?? [];
        if (!is_array($filters)) return $inputs;
        if ($drunk && !array_key_exists('npc_drunk', $filters)) {
            // Drivers join the graphs in key order, so the drunk graph is put first.
            $inputs['TTS_FFMPEG_FILTERS'] = $filters = ['npc_drunk' => self::DRUNK] + $filters;
        }
        if ($graph !== null && !array_key_exists('npc_delivery', $filters)) {
            $filters['npc_delivery'] = $graph;
            $inputs['TTS_FFMPEG_FILTERS'] = $filters;
        }
        return $inputs;
    }
}
