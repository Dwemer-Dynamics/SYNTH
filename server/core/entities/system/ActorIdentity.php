<?php

// One row of core_actor_identity as pages and managers see it, copied out of the mapped row so changing it never touches the database.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\Entities\Base\AbstractActorIdentity;

/** One row of core_actor_identity. */
final class ActorIdentity extends AbstractActorIdentity
{
    use CopiesMappedEntity;

    /** Internal only. The caller must already hold a validated playthrough and its player identity. */
    public static function knownPage(string $playthrough, int $player, string $query, int $offset, int $limit): array {
        if ($offset < 0 || $offset > 100000 || $limit < 1 || $limit > 32 || strlen($query) > 64
            || preg_match('/\p{Cc}/u', $query) !== 0) {
            throw new \InvalidArgumentException();
        }

        return \Synth\Core\DbManager\Dao\ActorIdentityDao::current()
            ->knownPlaced($playthrough, $player, $query, $offset, $limit);
    }

    /** Recheck an internally retained page row. This is neither an edit grant nor a client selection token. */
    public static function knownDetail(string $playthrough, int $player, array $offered): ?array {
        if (!is_string($offered['actor_id'] ?? null) || !ctype_digit($offered['actor_id'])
            || strlen($offered['actor_id']) > 19) {
            return null;
        }
        $result = \Synth\Core\DbManager\Dao\ActorIdentityDao::current()
            ->knownPlaced($playthrough, $player, '', 0, 1, $offered['actor_id']);
        $row = $result['rows'][0] ?? null;

        return $row === $offered ? $row : null;
    }

    /** Read assignments only for the validated player and playthrough. Null explicitly selects All. Cards add the NPC card fields. */
    public static function assignedPage(string $playthrough, int $player, string $query, int $offset, int $limit,
        mixed $profile, bool $cards = false): array {
        return \Synth\Core\DbManager\Dao\ActorIdentityDao::current()
            ->assignedPage($playthrough, $player, $query, $offset, $limit, $profile, $cards);
    }

    /** Repeat the assignment check within the same snapshot as the freshly validated page. */
    public static function assignedDetail(string $playthrough, int $player, array $offered, mixed $profile,
        bool $cards = false): ?array {
        return \Synth\Core\DbManager\Dao\ActorIdentityDao::current()
            ->assignedDetail($playthrough, $player, $offered, $profile, $cards);
    }

    /** Copies a loaded row into an untracked system object. */
    public static function fromMapped(AbstractActorIdentity $mapped): self
    {
        return self::copyOf($mapped);
    }
}
