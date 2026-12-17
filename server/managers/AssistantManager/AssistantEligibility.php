<?php

declare(strict_types=1);

namespace Synth\Managers\AssistantManager;

final class AssistantEligibility
{
    /** Return only dashboard presentation data. Consent and readiness are trusted per-turn server decisions. */
    public static function dashboard(
        array $settings,
        bool $dashboardAllowed,
        bool $localReady = false,
        bool $localConsent = false,
        bool $launcherReady = false,
        bool $launcherConsent = false,
    ): array {
        if (!$dashboardAllowed || ($settings['enabled'] ?? null) !== true) {
            return ['visible' => false, 'can_send' => false];
        }

        $state = match ($settings['brain'] ?? null) {
            'local' => !$localConsent ? 'consent_required' : ($localReady ? 'ready' : 'no_model'),
            'distro' => !$launcherConsent ? 'consent_required' : ($launcherReady ? 'ready' : 'no_distro'),
            default => 'unavailable',
        };
        return [
            'visible' => true,
            'name' => $settings['name'] ?? 'Assistant',
            'state' => $state,
            'can_send' => $state === 'ready',
        ];
    }
}
