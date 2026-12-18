<?php

declare(strict_types=1);

namespace Synth\Managers\Narrator;

use Synth\Core\DbManager\Dao\NarratorLaneHeadDao;

// The private narrator the current v2 request's game session selected, for the ordinary dialogue pipeline: inline
// narration speaks in its voice, and the old Narrator stays out of ambient bored routing while it is selected. Reads
// only; a request without a v2 session, an older install or a failed read behaves as if none were selected.
final class PrivateNarratorLane
{
    /** @return array{definition_id: string, revision_id: int, name: string, voice: string, profile_id: ?int}|null */
    public static function selected(): ?array
    {
        $event = \Synth\Bootstrap::requestEvent()['json'] ?? null;
        if (!is_array($event) || ($event['protocol_version'] ?? 1) !== 2 || !is_string($event['session_id'] ?? null)
            || !is_int($event['generation'] ?? null) || !PrivateNarratorLibrary::ready()) return null;
        try {
            return NarratorLaneHeadDao::current()->selectedRevision($event['session_id'], $event['generation']);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Only an inherited profile uses the saved Narrator setting. A missing explicit binding throws
     * so the caller skips narration. False means there is no selection and permits legacy routing.
     */
    public static function loadInlineVoice(): bool
    {
        $selected = self::selected();
        if ($selected === null) return false;
        $profiles = new \Synth\Core\DbManager\Characters\CoreProfile();
        $profileId = $selected['profile_id'] ?? (new \Synth\Core\DbManager\Settings\Narrator())->getProfileId();
        $profile = $profileId ? $profiles->getById($profileId) : null;
        $connectorId = is_array($profile) ? intval($profile['tts_connector_id'] ?? 0) : 0;
        $connectors = new \Synth\Core\DbManager\Connectors\TTSConnector();
        $connector = $connectorId > 0 ? $connectors->getById($connectorId) : null;
        if (is_array($connector) && $connector !== []) {
            $connectors->setOldGlobals($connector);
        } elseif ($selected['profile_id'] !== null) {
            // False requests the legacy narrator. Throw so the caller skips only this narration block
            // instead of using the saved default or the NPC connector for a missing explicit binding.
            throw new \RuntimeException('Selected narrator speech unavailable. Select another narrator or update its profile.');
        }
        \Synth\Bootstrap::forget('PATCH_OVERRIDE_TTS_LANGUAGE');
        \Synth\Bootstrap::forget('PATCH_OVERRIDE_TTS_OPTIONS');
        $voice = trim($selected['voice']) ?: ((new \Synth\Core\DbManager\Settings\Narrator())->get('voiceid') ?: 'TheNarrator');
        \applyVoiceIdToTtsGlobals($voice);
        return true;
    }
}
