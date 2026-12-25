<?php

/**
 * Brings the built-in rows of core_action up to the shipped list (data/core_action_seed.sql) on every install, update and
 * restore. The seed inserts missing built-ins, refreshes the text and parameters of the ones with no Action Editor row and
 * deletes retired built-ins. It never changes activation or offers, and never writes an Action Editor row of a current
 * action. Running it again changes nothing.
 */
declare(strict_types=1);

namespace Synth\Managers\ActionsManager;

use RuntimeException;
use Synth\Core\DbManager\Dao\ActionCatalogDao;
use Synth\Core\DbManager\Dao\SessionTransactionDao;
use Throwable;

final class ActionSeedSync
{
    /**
     * Runs the seed in one transaction and counts the base rows it added, updated and removed.
     *
     * @return array{added: int, updated: int, removed: int}
     * @throws RuntimeException When the seed file is missing or a statement failed; nothing is written then.
     */
    public static function sync(object $db, string $root): array
    {
        $sql = trim((string) @file_get_contents(rtrim($root, '/\\') . '/data/core_action_seed.sql'));
        if ($sql === '') {
            throw new RuntimeException('data/core_action_seed.sql is missing or empty');
        }

        $catalog = new ActionCatalogDao($db);
        $transaction = new SessionTransactionDao($db);
        if ($transaction->begin() === false) {
            throw new RuntimeException('Unable to begin the core_action seed');
        }
        try {
            $before = $catalog->baseRowFingerprints();
            if ($catalog->runSeed($sql) === false) {
                throw new RuntimeException('the core_action seed failed');
            }
            $after = $catalog->baseRowFingerprints();
            if (!$transaction->commitAttested()) {
                throw new RuntimeException('the core_action seed did not commit');
            }
        } catch (Throwable $error) {
            $transaction->rollback();
            throw $error;
        }

        $kept = array_intersect_key($after, $before);

        return [
            'added' => count(array_diff_key($after, $before)),
            'updated' => count(array_diff_assoc($kept, $before)),
            'removed' => count(array_diff_key($before, $after)),
        ];
    }
}
