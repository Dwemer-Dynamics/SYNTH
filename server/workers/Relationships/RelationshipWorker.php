<?php

/**
 * Registers the native relationship dispatch (`workers/Relationships/relationship_dispatch.php`) as the "relationship" worker.
 */
declare(strict_types=1);

namespace Synth\Workers\Relationships;

use Synth\Managers\GameRpc\GameStateGuard;
use Synth\Workers\Legacy\LegacyDispatchWorker;
use Synth\Workers\WorkerLimits;
use Synth\Workers\WorkerReport;

final class RelationshipWorker extends LegacyDispatchWorker
{
    public const NAME = 'relationship';

    public function name(): string
    {
        return self::NAME;
    }

    public function description(): string
    {
        return 'Evaluates player and NPC-pair relationships from recent interactions.';
    }

    protected function script(): string
    {
        return 'workers/Relationships/relationship_dispatch.php';
    }

    /** Relationship evaluation waits while the player's game is paused (game.state); without a game channel it runs as before. */
    public function run(WorkerLimits $limits): WorkerReport
    {
        if (GameStateGuard::live()->shouldWait()) {
            return WorkerReport::idle(self::NAME, 'The game is paused.');
        }

        return parent::run($limits);
    }

    protected function doneMarker(): string
    {
        return 'Native relationship dispatch completed.';
    }
}
