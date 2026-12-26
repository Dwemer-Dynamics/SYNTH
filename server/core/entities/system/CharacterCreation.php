<?php

// One row of core_character_creation as pages and managers see it, copied out of the mapped row so changing it never touches the
// database, and the Create Character statements managers/CharacterManager/CharacterCreator runs.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\CharacterCreationDao;
use Synth\Core\Entities\Base\AbstractCharacterCreation;

/** One row of core_character_creation. */
final class CharacterCreation extends AbstractCharacterCreation
{
    use CopiesMappedEntity;

    /** Copies a loaded row into an untracked system object. */
    public static function fromMapped(AbstractCharacterCreation $mapped): self
    {
        return self::copyOf($mapped);
    }

    /** @return list<array{character_id: int, name: string, placed: bool}> */
    public static function listFor(string $playthroughId, int $limit): array
    {
        return CharacterCreationDao::current()->listFor($playthroughId, $limit);
    }

    /** @return array<string, mixed>|null */
    public static function state(int $characterId): ?array
    {
        return CharacterCreationDao::current()->state($characterId);
    }

    /** @param array<string, ?string> $profile */
    public static function create(array $profile, string $playthroughId, string $recipeJson): ?int
    {
        return CharacterCreationDao::current()->create($profile, $playthroughId, $recipeJson);
    }

    public static function saveRecipe(int $characterId, int $revision, string $recipeJson): bool
    {
        return CharacterCreationDao::current()->saveRecipe($characterId, $revision, $recipeJson);
    }

    /** @return array{creation_key: string, spawn_name: string, bound_rid: ?string, requested_session: string}|null */
    public static function reserve(int $characterId, int $revision, string $playthroughId, string $name, string $key, string $sessionId): ?array
    {
        return CharacterCreationDao::current()->reserve($characterId, $revision, $playthroughId, $name, $key, $sessionId);
    }

    public static function release(string $key, int $revision): void
    {
        CharacterCreationDao::current()->release($key, $revision);
    }

    public static function bind(string $key, string $rid, string $sessionId, ?string $actorId): bool
    {
        return CharacterCreationDao::current()->bind($key, $rid, $sessionId, $actorId);
    }
}
