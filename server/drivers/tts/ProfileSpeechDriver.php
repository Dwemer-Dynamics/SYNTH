<?php

namespace Synth\Drivers\Tts;



// Explicit profile speech planning and the durable TTS queue edge. Plans carry only the profile connector's
// own provider block and the resolved NPC voice, never another provider or per-turn prompt globals.
final class ProfileSpeechDriver implements TtsDriverInterface
{
    public const NAME = 'profile-speech';

    // Drivers whose existing speech plan is portable to the durable TTS worker.
    private const PORTABLE = ['xtts-fastapi', 'chatterbox', 'pockettts', 'cartesia', 'inworld'];

    /**
     * @param array $serverConfig server-wide LANG_LLM_XTTS / TTS_FFMPEG_FILTERS values only
     * @param \SYNTHClaimedRequest $owner explicit admission owner of every queued job
     * @param \Closure $legacy runs one legacy connector/voice/plan call with only its named configuration in scope
     */
    public function __construct(private $db, private string $root, private array $serverConfig,
        private \SYNTHClaimedRequest $owner, private \Closure $legacy) {}

    public function getName(): string { return self::NAME; }

    // Keep queued speech resolution inside its request scope.
    public function settings(array $npcRow, array $profile): ?array {
        return ($this->legacy)(fn() => self::profileSettings($npcRow, $profile, $this->serverConfig));
    }

    // TTSConnector and NpcMaster read the shared connection and voice directories from their legacy scope.
    public static function profileSettings(array $npcRow, array $profile, array $serverConfig): ?array {
        $tts = new \Synth\Core\DbManager\Connectors\TTSConnector();
        $connectorId = intval($profile['tts_connector_id'] ?? 0);
        $connector = $connectorId > 0 ? $tts->getById($connectorId) : null;
        if (!is_array($connector)) {
            return null;
        }
        $runtime = $tts->runtimeSettings($connector);
        if (!in_array($runtime['TTSFUNCTION'], self::PORTABLE, true) || $runtime['provider_key'] === '') {
            return null;
        }
        // Share profile resolution with Studio without creating a dialogue request.
        $voice = (new \Synth\Core\DbManager\Characters\NpcMaster())->resolveNpcTtsVoiceForProfile($npcRow, $profile);
        $reference = trim(strval($voice['resolved_voice_reference'] ?? $voice['resolved_voice'] ?? ''));
        $resolved = trim(strval($voice['resolved_voice'] ?? ''));
        $inputs = ['TTSFUNCTION' => $runtime['TTSFUNCTION'], 'TTS_FUNCTION' => $runtime['TTS_FUNCTION'], 'TTS' => $runtime['TTS'],
            'SYNTH_CORE_CURRENT_TTS_CONNECTOR_ID' => $runtime['SYNTH_CORE_CURRENT_TTS_CONNECTOR_ID'],
            'SYNTH_CORE_CURRENT_NPC_DATA' => $npcRow, 'SYNTH_CORE_CURRENT_PROFILE_DATA' => $profile, 'SYNTH_SPEECH_ROLE' => 'npc'];
        if ($reference !== '') {
            $inputs['PATCH_OVERRIDE_VOICE'] = $reference;
            $inputs['TTS'] = array_replace_recursive($inputs['TTS'], array_intersect_key(
                \Synth\Core\DbManager\Characters\NpcMaster::ttsVoiceSettings($reference, $resolved), [$runtime['provider_key'] => true]));
        }
        foreach (['original_voice' => 'TTS_NPC_ORIGINAL_VOICE', 'fallback_voice' => 'TTS_NPC_FALLBACK_VOICE',
            'resolved_voice' => 'TTS_NPC_RESOLVED_VOICE', 'resolved_voice_sample' => 'TTS_NPC_RESOLVED_VOICE_SAMPLE'] as $from => $to) {
            if (trim(strval($voice[$from] ?? '')) !== '') {
                $inputs[$to] = strval($voice[$from]);
            }
        }
        $language = $inputs['TTS'][$runtime['provider_key']]['language'] ?? '';
        foreach (['LANG_LLM_XTTS', 'TTS_FFMPEG_FILTERS'] as $key) {
            if (array_key_exists($key, $serverConfig)) {
                $inputs[$key] = $serverConfig[$key];
            }
        }
        if (!empty($inputs['LANG_LLM_XTTS']) && is_string($language) && trim($language) !== '') {
            $inputs['LLM_LANG'] = preg_replace('/[^a-z\-]/i', '', strtolower(trim($language)));
        }
        return $inputs;
    }

    public function queue(array $speaker, string $lineId, string $text, array $settings): string
    {
        $this->messageId = null;
        require_once dirname(__DIR__, 2).'/managers/TtsStudio/Native/synth_tts_plan.php';
        require_once dirname(__DIR__, 2).'/managers/TtsStudio/Native/synth_tts_jobs.php';
        require_once dirname(__DIR__, 2).'/managers/TtsStudio/Native/synth_tts_worker.php';
        $name = strval($speaker['display_name']);
        $plan = ($this->legacy)(fn() => synth_capture_tts_plan($this->root, $name, $text, 'default', $text, $settings, $speaker));
        if (empty($plan['portable'])) throw new \RuntimeException('speech_unavailable');
        $entry = ['speaker' => $name, 'speaker_identity' => $speaker, 'text' => $plan['text'], 'mood' => 'default',
            'cache_seed' => $plan['cache_seed'], 'cache_key' => md5($plan['cache_seed']), 'tts_plan' => $plan, 'utterance_id' => $lineId];
        // Admission commits under the claimed owner; the worker launch follows outside the transaction.
        $job = synth_tts_enqueue_job($this->db, $entry, $this->root, $this->owner);
        // The queue message exists before the worker can finish, so the worker always has one to complete.
        $this->messageId = \Synth\Managers\MessageHandler\SpeechMessages::admit($this->owner->event, $lineId);
        ($this->legacy)(fn() => synth_tts_launch_job($job, $this->root));
        return $entry['cache_key'];
    }

    /** The queue message id of the line queued last, or null when the client does not use the queue. */
    public function messageId(): ?int
    {
        return $this->messageId;
    }

    private ?int $messageId = null;
}
