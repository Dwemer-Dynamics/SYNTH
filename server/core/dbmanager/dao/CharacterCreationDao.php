<?php

// Reads and writes core_character_creation (Create Character). The created profile is an ordinary core_npc row of the
// playthrough; this table keeps its physical recipe and its one placement. Every write is one guarded statement, or the
// create pair in one transaction.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Synth\Core\Entities\Base\AbstractCharacterCreation;

/** Finds and guards rows of core_character_creation. */
final class CharacterCreationDao
{
    use UsesEntityManager;

    /** One row by its primary key, or null. */
    public function find(int $characterId): ?AbstractCharacterCreation
    {
        return $this->fresh()->find(AbstractCharacterCreation::class, $characterId);
    }

    /** Rows ordered by primary key, at most $limit. @return list<AbstractCharacterCreation> */
    public function findAll(int $limit = 1000): array
    {
        return array_values($this->fresh()->getRepository(AbstractCharacterCreation::class)->findBy([], ['characterId' => 'ASC'], max(1, $limit)));
    }

    /**
     * The created characters of one playthrough, newest first.
     *
     * @return list<array{character_id: int, name: string, placed: bool}>
     */
    public function listFor(string $playthroughId, int $limit): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            'SELECT c.character_id, n.npc_name AS name, (c.creation_key IS NOT NULL)::int AS placed
             FROM public.core_character_creation c JOIN public.core_npc n ON n.id = c.character_id
             WHERE c.playthrough_id = ? ORDER BY c.character_id DESC LIMIT ' . max(1, min($limit, 500)),
            [$playthroughId]
        );

        return array_map(static fn (array $row): array => ['character_id' => (int) $row['character_id'],
            'name' => (string) $row['name'], 'placed' => (int) $row['placed'] === 1], $rows);
    }

    /**
     * The created character with its profile fields, or null. linked (0 or 1): an actor identity already speaks as this profile.
     *
     * @return array<string, mixed>|null
     */
    public function state(int $characterId): ?array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT n.npc_name, n.occupation, c.playthrough_id, c.recipe, c.revision, c.creation_key, c.spawn_name, c.bound_rid,
                c.bound_session, (n.actor_identity_id IS NOT NULL)::int AS linked
             FROM public.core_character_creation c JOIN public.core_npc n ON n.id = c.character_id WHERE c.character_id = ?',
            [$characterId]
        );

        return $row === false ? null : $row;
    }

    /**
     * Creates the profile and its recipe together. Returns the new id, or null when an unbound character already has the
     * name (the legacy name index allows one).
     *
     * @param array{npc_name: string, npc_static_bio: ?string, personality: ?string, occupation: ?string, speechstyle: ?string,
     *     goals: ?string, voiceid: ?string, race: string, gender: string} $profile
     */
    public function create(array $profile, string $playthroughId, string $recipeJson): ?int
    {
        return $this->inTransaction(function () use ($profile, $playthroughId, $recipeJson): ?int {
            $db = $this->connection();
            $id = $db->fetchOne(
                "INSERT INTO public.core_npc (npc_name, npc_favorite, lock_profile, npc_static_bio, personality, occupation,
                    speechstyle, goals, voiceid, race, gender, metadata, extended_data, gamets_last_updated, scope_playthrough_id)
                 VALUES (?, 0, 0, ?, ?, ?, ?, ?, ?, ?, ?, CAST(? AS jsonb), '{}'::jsonb, 0, ?)
                 ON CONFLICT (npc_name) WHERE actor_identity_id IS NULL DO NOTHING RETURNING id",
                [$profile['npc_name'], $profile['npc_static_bio'], $profile['personality'], $profile['occupation'],
                    $profile['speechstyle'], $profile['goals'], $profile['voiceid'], $profile['race'], $profile['gender'],
                    json_encode(['source' => 'synth', 'game' => 'fo4', 'created_character' => true], JSON_THROW_ON_ERROR),
                    $playthroughId]
            );
            if ($id === false || $id === null) {
                return null;
            }
            $db->executeStatement(
                'INSERT INTO public.core_character_creation (character_id, playthrough_id, recipe) VALUES (?, ?, CAST(? AS jsonb))',
                [(int) $id, $playthroughId, $recipeJson]
            );

            return (int) $id;
        });
    }

    /** Replaces the recipe of an unplaced, unlinked character at the expected revision. False when anything changed. */
    public function saveRecipe(int $characterId, int $revision, string $recipeJson): bool
    {
        return $this->connection()->executeStatement(
            'UPDATE public.core_character_creation c SET recipe = CAST(? AS jsonb), revision = c.revision + 1
             WHERE c.character_id = ? AND c.revision = ? AND c.creation_key IS NULL
             AND NOT EXISTS (SELECT 1 FROM public.core_npc n WHERE n.id = c.character_id AND n.actor_identity_id IS NOT NULL)',
            [$recipeJson, $characterId, $revision]
        ) === 1;
    }

    /**
     * Takes the placement before the game is asked: the first request stores $key, the name and the load that asked; a retry
     * keeps all three. Null when the revision changed or the character belongs to another playthrough.
     *
     * @return array{creation_key: string, spawn_name: string, bound_rid: ?string, requested_session: string}|null
     */
    public function reserve(int $characterId, int $revision, string $playthroughId, string $name, string $key, string $sessionId): ?array
    {
        $row = $this->connection()->fetchAssociative(
            'UPDATE public.core_character_creation SET creation_key = COALESCE(creation_key, CAST(? AS uuid)),
                spawn_name = COALESCE(spawn_name, ?), requested_session = COALESCE(requested_session, ?), revision = revision + 1
             WHERE character_id = ? AND revision = ? AND playthrough_id = ?
             RETURNING creation_key::text AS creation_key, spawn_name, bound_rid, requested_session',
            [$key, $name, $sessionId, $characterId, $revision, $playthroughId]
        );

        return $row === false ? null : $row;
    }

    /** Undoes a first reservation the game certainly refused before placing anyone. */
    public function release(string $key, int $revision): void
    {
        $this->connection()->executeStatement(
            'UPDATE public.core_character_creation SET creation_key = NULL, spawn_name = NULL, requested_session = NULL
             WHERE creation_key = CAST(? AS uuid) AND revision = ? AND bound_rid IS NULL',
            [$key, $revision]
        );
    }

    /**
     * Records the placed reference the game reported for this placement in this load. When the actor's runtime registration
     * arrived first and gave it a new blank scoped character, that runtime actor is moved to the created character.
     */
    public function bind(string $key, string $rid, string $sessionId): bool
    {
        $row = $this->connection()->fetchAssociative(
            'UPDATE public.core_character_creation SET bound_rid = ?, bound_session = ?
             WHERE creation_key = CAST(? AS uuid) AND (bound_rid IS NULL OR bound_rid = ?)
             RETURNING character_id, playthrough_id',
            [$rid, $sessionId, $key, $rid]
        );
        if ($row === false) {
            return false;
        }
        $this->connection()->executeStatement(
            "UPDATE public.core_npc_runtime_actor r SET character_id = ?
             WHERE r.playthrough_id = ? AND upper(r.last_form_id) = ? AND r.status = 'active' AND r.character_id <> ?
               AND NOT EXISTS (SELECT 1 FROM public.core_npc_runtime_actor o WHERE o.playthrough_id = r.playthrough_id
                               AND o.character_id = ? AND o.runtime_actor_id <> r.runtime_actor_id)
               AND NOT EXISTS (SELECT 1 FROM public.core_character_creation c WHERE c.character_id = r.character_id)
               AND EXISTS (SELECT 1 FROM public.core_npc n WHERE n.id = r.character_id AND n.scope_playthrough_id = r.playthrough_id
                           AND n.npc_static_bio IS NULL AND n.personality IS NULL AND n.actor_identity_id IS NULL)",
            [(int) $row['character_id'], $row['playthrough_id'], strtoupper(substr($rid, 2)), (int) $row['character_id'],
                (int) $row['character_id']]
        );

        return true;
    }
}
