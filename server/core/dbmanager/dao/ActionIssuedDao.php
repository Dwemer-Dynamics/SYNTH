<?php

// Reads core_action_issued. Writes stay with the statements that own them, so this DAO only reads and holds no lock.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Synth\Core\Entities\Base\AbstractActionIssued;

/** Finds rows of core_action_issued. */
final class ActionIssuedDao
{
    use UsesEntityManager;

    /** One row by its primary key, or null. */
    public function find(int $rowid): ?AbstractActionIssued
    {
        return $this->fresh()->find(AbstractActionIssued::class, $rowid);
    }

    /** Rows ordered by primary key, at most $limit. @return list<AbstractActionIssued> */
    public function findAll(int $limit = 1000): array
    {
        return array_values($this->fresh()->getRepository(AbstractActionIssued::class)->findBy([], ['rowid' => 'ASC'], max(1, $limit)));
    }

    /** The newest action issued to this actor (every column), or false when there is none or the read failed. @return array<string, mixed>|false */
    public function lastForActor(string $actor): array|false
    {
        try {
            return $this->connection()->fetchAssociative(
                'SELECT * FROM public.core_action_issued WHERE actorname = :actor ORDER BY gamets DESC, ts DESC LIMIT 1 OFFSET 0',
                ['actor' => $actor]
            );
        } catch (\Doctrine\DBAL\Exception) {
            return false;
        }
    }

    /**
     * The newest game timestamp at which each action was issued to this actor, matched as the v1 cooldown check matches
     * it (the actor's own name, a comma-separated group naming it, or "*"). At most one row per action.
     *
     * @return list<array{action: string, gamets: mixed}>
     */
    public function lastGametsByAction(string $actor): array
    {
        return $this->connection()->fetchAllAssociative(
            'SELECT action, MAX(gamets) AS gamets FROM public.core_action_issued
             WHERE action IS NOT NULL AND (actorname = :actor OR actorname = :all OR position(:group IN actorname) > 0)
             GROUP BY action ORDER BY action LIMIT 200',
            ['actor' => $actor, 'all' => '*', 'group' => $actor . ',']
        );
    }
}
