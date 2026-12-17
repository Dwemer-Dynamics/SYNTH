<?php

declare(strict_types=1);

namespace Synth\Managers\DialogueManager;

use Synth\Bootstrap;
use Synth\Managers\ConfigManager\ConfigManager;

final class SpectatorAdmission
{
    private function __construct(
        public readonly bool $denied,
        public readonly ?string $admittedMode = null
    ) {}

    // Called on the validated wire event, before the native or legacy route opens its session.
    public static function check(string $root, array $event): self
    {
        if (!in_array($event['type'] ?? null, ['input_text', 'input_audio'], true)) {
            return new self(false);
        }

        $settings = ConfigManager::forSession(Bootstrap::boot($root)->db);
        if (!$settings->getBool('general', 'player.spectator', false)) {
            return new self(false);
        }

        // Native /talk only admits player speech. It never executes pipeline control modes.
        if (($event['payload']['intent'] ?? null) === 'conversation') {
            return new self(true);
        }

        // Match TurnExecutionMode. Native input never inherits the mutable global selection.
        $mode = ($event['protocol_version'] ?? null) === 2
            ? ($event['payload']['control']['mode'] ?? 'STANDARD')
            : strtoupper($settings->get('conf', 'synth_mode') ?? 'STANDARD');

        return in_array($mode, ['NARRATOR', 'CHEATMODE', 'INJECTION_LOG', 'INJECTION_CHAT', 'DIRECTOR'], true)
            ? new self(false, $mode)
            : new self(true);
    }
}
