<?php

// One row of core_dialogue_utterance as pages and managers see it, copied out of the mapped row so changing it never touches the database.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\Entities\Base\AbstractDialogueUtterance;

/** One row of core_dialogue_utterance. */
final class DialogueUtterance extends AbstractDialogueUtterance
{
    use CopiesMappedEntity;

    /** Check whether the exact parent line still awaits a delivery receipt. */
    public static function awaitingReceipt(array $event, string $parent, string $line): bool
    {
        return \Synth\Core\DbManager\Dao\DialogueUtteranceDao::current()->awaitingReceipt($event, $parent, $line);
    }

    /** Require positive delivery evidence for the exact turn and context. */
    public static function wasHeard(string $sessionId, string $requestId, string $lineId,
        int $generation, int $contextSequence, string $turnId): bool
    {
        return (bool) \Synth\Core\DbManager\Dao\DialogueUtteranceDao::current()->heardLine(
            $sessionId, $requestId, $lineId, $generation, $contextSequence, $turnId);
    }

    /** Copies a loaded row into an untracked system object. */
    public static function fromMapped(AbstractDialogueUtterance $mapped): self
    {
        return self::copyOf($mapped);
    }
}
