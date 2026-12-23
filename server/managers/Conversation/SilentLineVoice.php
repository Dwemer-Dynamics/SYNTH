<?php

declare(strict_types=1);

namespace Synth\Managers\Conversation;

use Synth\Bootstrap;
use Synth\Core\DbManager\Characters\CoreProfile;
use Synth\Core\DbManager\Characters\NpcMaster;
use Synth\Core\DbManager\Connectors\TTSConnector;
use Synth\Core\DbManager\Dao\NpcDao;
use Synth\Drivers\Tts\ProfileSpeechDriver;
use Synth\Drivers\Tts\SpeechStorage;
use Synth\Managers\ConfigManager\ConfigManager;

/**
 * Settings > Conversations silent NPC lines (dialogue.silent_lines.v1). The flat client finds game lines without a voice
 * file and asks for one at a time; the line is spoken with the NPC's own SYNTH voice and kept in the speech cache.
 */
final class SilentLineVoice
{
    public const CAPABILITY = 'dialogue.silent_lines.v1';

    // Seconds to wait for another request that is already making the same line.
    private const LOCK_SECONDS = 10;

    /** The grant for a flat init that asked for it while the feature is on, or null. Values are read once per init. */
    public static function grant(array $event): ?array
    {
        if (($event['type'] ?? '') !== 'init' || ($event['protocol_version'] ?? 1) !== 2
            || ($event['runtime_variant'] ?? '') !== 'flat'
            || !in_array(self::CAPABILITY, $event['capabilities'] ?? [], true)) return null;
        try {
            $values = ConfigManager::shared()->effectiveMany(['SILENT_LINES_VOICE', 'SILENT_LINES_SCOPE', 'SILENT_LINES_WAIT',
                'SILENT_LINES_HOLD_CHOICE']);
        } catch (\Throwable) {
            return null;
        }
        if (($values['SILENT_LINES_VOICE'] ?? false) !== true) return null;
        $wait = $values['SILENT_LINES_WAIT'] ?? null;
        return [
            'scenes' => ($values['SILENT_LINES_SCOPE'] ?? '') === 'menu_and_scenes',
            'wait_ms' => is_int($wait) && $wait >= 0 && $wait <= 5000 ? $wait : 1500,
            'hold_choice' => ($values['SILENT_LINES_HOLD_CHOICE'] ?? true) !== false,
        ];
    }

    /** The words to speak: stage notes such as "(laughs)" at either end are dropped. Empty when nothing is left to say. */
    public static function words(string $text): string
    {
        $text = trim((string) preg_replace('/[\p{C}\s]+/u', ' ', $text));
        $note = '[\(\[\{<][^\(\)\[\]\{\}<>]{0,60}[\)\]\}>]';
        $text = trim((string) preg_replace("/\A(?:$note\s*)+|(?:\s*$note)+\z/u", '', $text));
        return preg_match('/[\p{L}\p{N}]/u', $text) === 1 ? mb_substr($text, 0, 500) : '';
    }

    /**
     * Speaks one line with the voice AI lines of this NPC use.
     * @param array{form_id: string, origin_plugin: string, playthrough_id: string} $speaker
     * @return array{0: string, 1: string} outcome (voiced, skipped or failed) and the cached WAV's path
     */
    public static function speak(object $db, string $root, array $speaker, string $text): array
    {
        $text = self::words($text);
        $dao = NpcDao::current($db);
        $linked = $dao->linkedToActor($speaker['form_id'], $speaker['origin_plugin'], $speaker['playthrough_id']);
        // Two profiles for one placed actor name no voice. Never guess between them.
        $npc = $text !== '' && count($linked) === 1 ? $dao->row((int) $linked[0]['id']) : null;
        $profiles = new CoreProfile();
        $profile = $npc === null ? null
            : (intval($npc['profile_id'] ?? 0) > 0 ? $profiles->getById(intval($npc['profile_id'])) : $profiles->getDefaultNpc());
        $connector = is_array($profile) && intval($profile['tts_connector_id'] ?? 0) > 0
            ? (new TTSConnector())->getById(intval($profile['tts_connector_id'])) : null;
        if (!is_array($connector) || strtolower(trim(strval($connector['driver'] ?? 'none'))) === 'none'
            || synth_tts_is_temporary_silent_voice(strval($npc['voiceid'] ?? ''))) return ['skipped', ''];

        $name = strval($npc['npc_name']);
        $settings = ProfileSpeechDriver::profileSettings($npc, $profile, [
            'LANG_LLM_XTTS' => Bootstrap::config('LANG_LLM_XTTS') ?? false,
            'TTS_FFMPEG_FILTERS' => Bootstrap::config('TTS_FFMPEG_FILTERS') ?? [],
        ]);
        if ($settings !== null) {
            $plan = synth_capture_tts_plan($root, $name, $text, 'default', $text, $settings, $speaker);
        } else {
            // Drivers without a portable plan: the NPC's own connector and voice become the active ones first.
            $voice = (new NpcMaster())->resolveNpcTtsVoiceForProfile($npc, $profile);
            $reference = trim(strval($voice['resolved_voice_reference'] ?? $voice['resolved_voice'] ?? ''));
            if ($reference === '') return ['skipped', ''];
            (new TTSConnector())->setOldGlobals($connector);
            foreach (NpcMaster::ttsVoiceSettings($reference, trim(strval($voice['resolved_voice'] ?? ''))) as $provider => $values) {
                foreach ($values as $key => $value) Bootstrap::setPath('TTS', [$provider, $key], $value);
            }
            Bootstrap::set('SYNTH_NAME', $name);
            Bootstrap::set('SYNTH_SPEECH_ROLE', 'npc');
            Bootstrap::set('SYNTH_CORE_CURRENT_NPC_DATA', $npc);
            Bootstrap::set('SYNTH_CORE_CURRENT_PROFILE_DATA', $profile);
            Bootstrap::set('PATCH_OVERRIDE_VOICE', $reference);
            $plan = synth_capture_tts_plan($root, $name, $text, 'default');
        }
        $key = md5($plan['cache_seed']);
        $path = rtrim($root, '/\\') . '/soundcache/' . $key . '.wav';
        if (synth_speech_cache_valid($path)) return ['voiced', $path];

        $deadline = microtime(true) + self::LOCK_SECONDS;
        while (!SpeechStorage::tryLockCache($key, $root)) {
            if (microtime(true) >= $deadline) return ['failed', ''];
            usleep(50000);
        }
        try {
            clearstatcache(true, $path);
            if (!synth_speech_cache_valid($path)) synth_call_planned_npc_tts($plan, $text, 'default', $plan['cache_seed']);
        } finally {
            SpeechStorage::unlockCache($key, $root);
        }
        clearstatcache(true, $path);
        return synth_speech_cache_valid($path) ? ['voiced', $path] : ['failed', ''];
    }
}
