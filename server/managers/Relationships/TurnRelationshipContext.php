<?php

declare(strict_types=1);

namespace Synth\Managers\Relationships;

use Synth\Managers\DialogueManager\TurnContext;

// Injects the authored relationship block into native (protocol v2) turns when AUTHORED_RELATIONSHIPS_ENABLED is on.
final class TurnRelationshipContext
{
    public static function run(TurnContext $turn): void
    {
        if ((\Synth\Bootstrap::requestEvent()['json']['protocol_version'] ?? 1) !== 2) {
            return;
        }
        if (!AuthoredRelationships::enabled()) {
            return;
        }
        try {
            $authoredContext = AuthoredRelationships::promptBlock(
                \Synth\Bootstrap::db(),
                strval(\Synth\Bootstrap::config('SYNTH_NAME') ?? '')
            );
        } catch (\SYNTHProtocolCancelled $error) {
            throw $error;
        } catch (\Throwable) {
            \Synth\Lib\Logger::log(\Synth\Lib\Logger::WARN, 'TurnRelationshipContext', 'Authored relationship context unavailable');
            $authoredContext = '';
        }
        if ($authoredContext !== '') {
            \Synth\Bootstrap::set(
                'SYNTH_PERS',
                strval(\Synth\Bootstrap::config('SYNTH_PERS') ?? '') . "\n\n" . $authoredContext
            );
        }
    }
}
