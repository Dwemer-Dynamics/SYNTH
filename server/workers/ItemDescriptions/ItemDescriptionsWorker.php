<?php

/**
 * Writes the automatic descriptions of items the game reported without one (managers/LibraryManager/AutoItemDescriptions).
 *
 * One item per unit, one model call on the Small Background connector, with no transaction open while the model is asked.
 * The claim is committed first and counts against ITEM_AUTO_DESCRIPTIONS_PER_HOUR, so an item reaches the provider at most
 * once per claim. A failed item waits a day before the game may queue it again. Nothing runs while
 * ITEM_AUTO_DESCRIPTIONS_ENABLED is off or no connector is set, and nothing is pending while the hourly cap is spent.
 */
declare(strict_types=1);

namespace Synth\Workers\ItemDescriptions;

use Synth\Core\Entities\System\ItemDescriptionRequest;
use Synth\Managers\LibraryManager\AutoItemDescriptions;
use Synth\Workers\RuntimeWorker;

final class ItemDescriptionsWorker extends RuntimeWorker
{
    public const NAME = 'item-descriptions';

    private ?AutoItemDescriptions $descriptions = null;

    public function name(): string
    {
        return self::NAME;
    }

    public function description(): string
    {
        return 'Describes items the game reported without a description (LLM); stock and authored text is never replaced.';
    }

    /** Replaces the manager; used by tests. */
    public function withDescriptions(AutoItemDescriptions $descriptions): self
    {
        $this->descriptions = $descriptions;

        return $this;
    }

    protected function countPending(object $db): int
    {
        if (!AutoItemDescriptions::enabled() || AutoItemDescriptions::connectorId() === null
            || ItemDescriptionRequest::attemptsInLastHour() >= AutoItemDescriptions::callsPerHour()) {
            return 0;
        }

        return ItemDescriptionRequest::dueCount();
    }

    protected function runUnit(object $db): int
    {
        $outcome = ($this->descriptions ??= new AutoItemDescriptions())->describeNext($db);
        if ($outcome === null) {
            return 0;
        }
        \Logger::info("[item-descriptions] one queued item: {$outcome}.");

        return 1;
    }
}
