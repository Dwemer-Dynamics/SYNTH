<?php

// Reads core_npc_profile_rule, and the stored NPC fields the rules ladder tests. Rule rows are written by the edit API
// (EntityEditor); this DAO writes only the ladder's reorder, in one transaction.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Synth\Core\Entities\Base\AbstractNpcProfileRule;

/** Finds rows of core_npc_profile_rule. */
final class NpcProfileRuleDao
{
    use UsesEntityManager;

    /** One row by its primary key, or null. */
    public function find(int $id): ?AbstractNpcProfileRule
    {
        return $this->fresh()->find(AbstractNpcProfileRule::class, $id);
    }

    /** Rows ordered by primary key, at most $limit. @return list<AbstractNpcProfileRule> */
    public function findAll(int $limit = 1000): array
    {
        return array_values($this->fresh()->getRepository(AbstractNpcProfileRule::class)->findBy([], ['id' => 'ASC'], max(1, $limit)));
    }

    /**
     * Enabled rules whose patterns match this character, highest priority first. $includeDisabled also returns disabled
     * rules (the rules ladder previews them). Empty patterns match everything; a faction
     * pattern needs one of the character's factions to match; a rule's mod list must be contained in the character's mods.
     *
     * @param list<string> $factions
     * @param list<string> $mods
     * @return list<array<string, mixed>>
     */
    public function matching(string $name, string $race, string $gender, string $base, array $factions, array $mods, bool $includeDisabled = false): array
    {
        $parameters = [$includeDisabled ? 'true' : 'false', $name, $race, $gender, $base];
        $array = static function (array $values) use (&$parameters): string {
            if ($values === []) {
                return 'ARRAY[]::text[]';
            }
            array_push($parameters, ...array_map('strval', array_values($values)));

            return 'ARRAY['.implode(', ', array_fill(0, count($values), '?')).']::text[]';
        };
        $factionsArray = $array($factions);
        $modsArray = $array($mods);

        return $this->connection()->fetchAllAssociative(
            "SELECT * FROM public.core_npc_profile_rule r
             WHERE (r.enabled = TRUE OR CAST(? AS boolean))
               AND (NULLIF(BTRIM(r.match_name), '') IS NULL OR ? ~ r.match_name)
               AND (NULLIF(BTRIM(r.match_race), '') IS NULL OR ? ~ r.match_race)
               AND (NULLIF(BTRIM(r.match_gender), '') IS NULL OR ? ~ r.match_gender)
               AND (NULLIF(BTRIM(r.match_base), '') IS NULL OR ? ~ r.match_base)
               AND (NULLIF(BTRIM(r.match_faction), '') IS NULL
                    OR EXISTS (SELECT 1 FROM unnest({$factionsArray}) AS npc_faction(name) WHERE npc_faction.name ~ r.match_faction))
               AND (r.match_mods IS NULL OR r.match_mods <@ {$modsArray})
             ORDER BY r.priority DESC, r.id DESC",
            $parameters
        );
    }

    /**
     * Every rule in ladder order (highest priority first, then lowest ID, the order registration picks a winner in).
     * match_mods is returned as JSON text.
     *
     * @return list<array<string, mixed>>
     */
    public function ladder(): array
    {
        return $this->connection()->fetchAllAssociative(
            'SELECT id, description, enabled, COALESCE(priority, 0) AS priority, profile, match_name, match_race, match_gender,
                    match_base, match_faction, to_json(match_mods) AS match_mods
             FROM public.core_npc_profile_rule ORDER BY COALESCE(priority, 0) DESC, id ASC'
        );
    }

    /**
     * The stored NPCs the ladder tests, at most $limit, with the fields registration matches on: name, race, gender,
     * base and the factions reported in metadata. The Narrator and object-bound rows are left out.
     *
     * @return list<array<string, mixed>>
     */
    public function storedNpcInputs(int $limit): array
    {
        return $this->connection()->fetchAllAssociative(
            "SELECT id, npc_name, race, gender, base, profile_id, lock_profile, metadata->'factions' AS factions
             FROM public.core_npc
             WHERE npc_name <> 'The Narrator' AND object_binding IS NULL
             ORDER BY id LIMIT ".max(1, $limit)
        );
    }

    /**
     * Gives the rules the priorities in $priorities (id => priority) in one transaction, only when the stored rules are
     * exactly $seen (id => priority last read). Returns false when a rule was added, removed or reprioritised meanwhile.
     *
     * @param array<int, int> $seen
     * @param array<int, int> $priorities
     */
    public function reorder(array $seen, array $priorities): bool
    {
        return $this->inTransaction(function () use ($seen, $priorities): bool {
            $stored = array_map('intval', $this->connection()->fetchAllKeyValue(
                'SELECT id, COALESCE(priority, 0) FROM public.core_npc_profile_rule ORDER BY id FOR UPDATE'
            ));
            ksort($seen);
            if ($stored !== $seen) {
                return false;
            }
            foreach ($priorities as $id => $priority) {
                $this->connection()->executeStatement(
                    'UPDATE public.core_npc_profile_rule SET priority = ? WHERE id = ?',
                    [$priority, $id]
                );
            }

            return true;
        });
    }
}
