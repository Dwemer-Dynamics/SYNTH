<?php

// One row of core_quest as pages and managers see it, copied out of the mapped row so changing it never touches the database.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\QuestDao;
use Synth\Core\Entities\Base\AbstractQuest;

/** One row of core_quest. */
final class Quest extends AbstractQuest
{
    use CopiesMappedEntity;

    /** Copies a loaded row into an untracked system object. */
    public static function fromMapped(AbstractQuest $mapped): self
    {
        return self::copyOf($mapped);
    }

    /**
     * The quests the game reported, the selected one first, then newest first: name, quest ID, the current objective
     * (briefing2, else briefing) and status.
     *
     * @return list<array{name: string, id: string, objective: string, status: string}>
     */
    public static function activeList(int $limit): array
    {
        return array_map(static fn (array $row): array => [
            'name' => (string) ($row['name'] ?? ''),
            'id' => (string) ($row['id_quest'] ?? ''),
            'objective' => trim((string) ($row['briefing2'] ?? '')) !== '' ? trim((string) $row['briefing2']) : trim((string) ($row['briefing'] ?? '')),
            'status' => (string) ($row['status'] ?? ''),
        ], QuestDao::current()->dashboardActive($limit));
    }
}
