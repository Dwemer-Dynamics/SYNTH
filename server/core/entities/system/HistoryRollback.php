<?php

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\HistoryRollbackDao;

/** A saved load's one offer and the decision made against it. No mapped row. */
final class HistoryRollback
{
    /** @return array{status: string, events?: int, through?: int, deleted?: array<string, int>} */
    public static function resolve(string $sessionId, int $generation, string $playthroughId, string $runtimeVariant,
        string $decision, ?int $through): array
    {
        return HistoryRollbackDao::current()->resolve($sessionId, $generation, $playthroughId, $runtimeVariant, $decision, $through);
    }
}
