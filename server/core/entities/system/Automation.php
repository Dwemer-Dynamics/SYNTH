<?php

/** Tie dashboard reads to the saved player for the active load. */

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\AutomationDao;

/** Settings reads only the selected generation's player and that playthrough's durable rows. */
final class Automation {
    /** Require a saved player before reading playthrough records. */
    public static function read(object $db, array $load): ?array {
        $dao = AutomationDao::current($db);
        $context = $dao->context($load);
        if ($context === null) {
            return null;
        }
        $sequence = (int) $context['snapshot_sequence'];
        $player = RuntimeContext::savedPlayerIdentityId($load['session_id'], (int) $load['active_generation'], $sequence);
        if ($player < 1) {
            return null;
        }
        $context['capabilities'] = json_decode($context['capabilities'], true, 8, JSON_THROW_ON_ERROR);

        return $context + $dao->entries($load, $context) + ['player' => $player];
    }

    /** Withdraw only the commitment confirmed for this verified load. */
    public static function drop(array $load, string $id, string $revision): bool {
        return AutomationDao::shared()->drop($load, $id, $revision);
    }

    /** Remove only the saved activity identified by the confirmation digest. */
    public static function cancelRoutine(array $load, string $id, string $revision): bool {
        return AutomationDao::shared()->cancelRoutine($load, $id, $revision);
    }

    /** Keep social visits on the same player and snapshot. */
    public static function visits(object $db, array $load, array $context): array {
        return AutomationDao::current($db)->visits($db, $load, (int) $context['snapshot_sequence'], $context['player']);
    }
}
