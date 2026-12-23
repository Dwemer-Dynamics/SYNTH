<?php

// Reads core_narrator_definition. Writes stay with the statements that own them, so this DAO only reads and holds no lock.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Synth\Core\Entities\Base\AbstractNarratorDefinition;

/** Finds rows of core_narrator_definition. */
final class NarratorDefinitionDao
{
    use UsesEntityManager;

    /** One row by its primary key, or null. */
    public function find(string $definitionId): ?AbstractNarratorDefinition
    {
        return $this->fresh()->find(AbstractNarratorDefinition::class, $definitionId);
    }

    /** Rows ordered by primary key, at most $limit. @return list<AbstractNarratorDefinition> */
    public function findAll(int $limit = 1000): array
    {
        return array_values($this->fresh()->getRepository(AbstractNarratorDefinition::class)->findBy([], ['definitionId' => 'ASC'], max(1, $limit)));
    }

    /** Retires a live narrator definition; false when it was already retired or does not exist. Runs inside the caller's transaction. */
    public function retire(string $definitionId): bool
    {
        return $this->connection()->executeStatement(
            'UPDATE public.core_narrator_definition SET retired_at=NOW() WHERE definition_id=? AND retired_at IS NULL',
            [$definitionId]
        ) === 1;
    }

    /** Takes SHARE ROW EXCLUSIVE on the definition table until the caller's transaction ends, so the library size check cannot race. */
    public function lockLibrary(): void
    {
        $this->connection()->executeStatement('LOCK TABLE public.core_narrator_definition IN SHARE ROW EXCLUSIVE MODE');
    }

    /** Number of definitions of this scope ('narrator' or 'object') not retired. */
    public function countActive(string $scope = 'narrator'): int
    {
        return (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM public.core_narrator_definition WHERE retired_at IS NULL AND scope=?', [$scope]);
    }

    /** Creates a definition row with this id. The scope is fixed here; a talking object may carry a hint. */
    public function insertDefinition(string $definitionId, string $scope = 'narrator', ?string $objectHint = null): void
    {
        $this->connection()->executeStatement('INSERT INTO public.core_narrator_definition(definition_id,scope,object_hint) VALUES(?,?,?)',
            [$definitionId, $scope, $objectHint]);
    }

    /** Replaces a talking object's hint (what the thing is, for its prompt). Runs inside the caller's transaction. */
    public function setObjectHint(string $definitionId, ?string $objectHint): void
    {
        $this->connection()->executeStatement("UPDATE public.core_narrator_definition SET object_hint=? WHERE definition_id=? AND scope='object'",
            [$objectHint, $definitionId]);
    }

    /**
     * Locks a live definition row FOR UPDATE (the caller's transaction holds it) and returns its latest revision id, or null when
     * the definition is retired or missing. The lock serializes concurrent edits into one linear revision chain.
     *
     * @return array{prior: int|null, scope: string}|null
     */
    public function lockLiveForRevision(string $definitionId): ?array
    {
        $db = $this->connection();
        $locked = $db->fetchOne(
            'SELECT scope FROM public.core_narrator_definition WHERE definition_id=? AND retired_at IS NULL FOR UPDATE',
            [$definitionId]
        );
        if ($locked === false) {
            return null;
        }

        // A statement that waited for the lock still has its pre-wait snapshot. Read the head afterwards.
        $prior = $db->fetchOne(
            'SELECT MAX(revision_id) FROM public.core_narrator_definition_revision WHERE definition_id=?',
            [$definitionId]
        );

        return ['prior' => $prior === null ? null : (int) $prior, 'scope' => (string) $locked];
    }

    /** Bumps the edit generation of a definition. */
    public function bumpEditGeneration(string $definitionId): void
    {
        $this->connection()->executeStatement('UPDATE public.core_narrator_definition SET edit_generation=edit_generation+1 WHERE definition_id=?', [$definitionId]);
    }

    /** The newest revision of every live definition, with its revision count. @return list<array<string, mixed>> */
    public function currentWithRevisionCounts(): array
    {
        return $this->connection()->fetchAllAssociative(
            'SELECT DISTINCT ON (d.definition_id) d.definition_id,d.scope,d.object_hint,r.revision_id,r.name,r.personality,
                r.background,r.style,r.voice,r.profile_id,r.narrator_actions_enabled,r.behaviour,r.created_at,
                (SELECT COUNT(*) FROM public.core_narrator_definition_revision x WHERE x.definition_id=d.definition_id) AS revisions
            FROM public.core_narrator_definition d JOIN public.core_narrator_definition_revision r USING(definition_id)
            WHERE d.retired_at IS NULL ORDER BY d.definition_id,r.revision_id DESC'
        );
    }

    /** The last revision of the narrators retired most recently, newest first, at most $limit. @return list<array<string, mixed>> */
    public function retired(int $limit): array
    {
        return $this->connection()->fetchAllAssociative(
            "SELECT d.definition_id,d.retired_at,r.revision_id,r.name,r.personality,r.background,r.style,r.voice,r.profile_id,
                r.narrator_actions_enabled,r.behaviour
            FROM (SELECT definition_id,retired_at FROM public.core_narrator_definition
                  WHERE retired_at IS NOT NULL AND scope='narrator' ORDER BY retired_at DESC,definition_id LIMIT ".max(1, $limit).") d
            JOIN LATERAL (SELECT * FROM public.core_narrator_definition_revision x
                  WHERE x.definition_id=d.definition_id ORDER BY x.revision_id DESC LIMIT 1) r ON true
            ORDER BY d.retired_at DESC,d.definition_id"
        );
    }
}
