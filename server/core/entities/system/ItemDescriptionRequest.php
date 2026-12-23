<?php

// An item waiting for, or past, its automatic description as pages and managers see it, copied out of the mapped row so
// changing it never touches the database, plus the queue reads and writes (see ItemDescriptionRequestDao).

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\ItemDescriptionRequestDao;
use Synth\Core\Entities\Base\AbstractItemDescriptionRequest;

/** One row of core_item_description_request. */
final class ItemDescriptionRequest extends AbstractItemDescriptionRequest
{
    use CopiesMappedEntity;

    /** Copies a loaded row into an untracked system object. */
    public static function fromMapped(AbstractItemDescriptionRequest $mapped): self
    {
        return self::copyOf($mapped);
    }

    /** Queues an item once; returns queued, pending, described, tried or full. */
    public static function admit(string $plugin, string $baseid, string $name, string $formType, string $gameData, int $maxQueued): string
    {
        return ItemDescriptionRequestDao::current()->admit($plugin, $baseid, $name, $formType, $gameData, $maxQueued);
    }

    public static function dueCount(): int
    {
        return ItemDescriptionRequestDao::current()->dueCount();
    }

    public static function attemptsInLastHour(): int
    {
        return ItemDescriptionRequestDao::current()->attemptsInLastHour();
    }

    /** @return array{plugin: string, baseid: string, name: string, form_type: string, game_data: string}|null */
    public static function claimNext(): ?array
    {
        return ItemDescriptionRequestDao::current()->claimNext();
    }

    public static function finish(string $plugin, string $baseid, bool $described): void
    {
        ItemDescriptionRequestDao::current()->finish($plugin, $baseid, $described);
    }
}
