<?php

/**
 * Makes one profile the default NPC profile or the default Narrator profile, for PUT /edit/profile/{id}/default.
 *
 * The flags default_npc and default_narrator are server-set in EntityCatalog, so this is their one writer through the edit
 * API. The move runs in one transaction under a table lock that conflicts with itself and with every row change, so the
 * new default is flagged and every other profile unflagged together and exactly one profile holds each flag afterwards.
 * Reads go on while it runs. Messages are fixed text; a lock that cannot be taken within five seconds answers 503.
 */
declare(strict_types=1);

namespace Synth\Core\DbManager\Editor;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;

final class ProfileDefaults
{
    /** Role in the request body => the flag column it moves. */
    public const ROLES = ['npc' => 'default_npc', 'narrator' => 'default_narrator'];

    /**
     * Keeps the connection the move runs on.
     */
    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * Makes profile $id the default for $role ("npc" or "narrator").
     *
     * @throws EditError When the role is unknown (400), the profile does not exist (404) or the table is busy (503).
     */
    public function make(int $id, mixed $role): void
    {
        $column = is_string($role) ? (self::ROLES[$role] ?? null) : null;
        if ($column === null) {
            throw EditError::invalid('role must be "npc" or "narrator".', 'invalid_value');
        }

        $db = $this->connection;
        $move = static function () use ($db, $id, $column): void {
            $db->executeStatement("SET LOCAL lock_timeout = '5s'");
            $db->executeStatement('LOCK TABLE public.core_profiles IN SHARE ROW EXCLUSIVE MODE');
            if ($db->fetchOne('SELECT 1 FROM public.core_profiles WHERE id = ?', [$id]) === false) {
                throw EditError::notFound('No record has this key.', 'record_not_found');
            }
            $db->executeStatement(
                "UPDATE public.core_profiles SET {$column} = CASE WHEN id = ? THEN '1' ELSE '0' END "
                . "WHERE id = ? OR {$column} = '1'",
                [$id, $id]
            );
        };
        // The shared-session driver refuses BEGIN; its legacy owner's withManagementTransaction() runs the move there.
        $driver = $db->getDriver();
        try {
            if ($driver instanceof \Synth\Core\Doctrine\SharedSessionDriver) {
                $driver->session()->withManagementTransaction(static fn () => $move());
            } else {
                $db->transactional($move);
            }
        } catch (LockWaitTimeoutException) {
            throw EditError::unavailable('Profiles are being changed elsewhere. Try again.', 'busy');
        }
    }
}
