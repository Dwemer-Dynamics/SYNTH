<?php

// Read only the two columns needed to link a dashboard search result.
declare(strict_types=1);

namespace Synth\Core\DbManager\Editor;

use Synth\Core\DbManager\Database;

final class NameLookup {
    /** Match inside the profile picker window. NPCs can be opened by ID across all pages. */
    public static function search(string $kind, string $query): array {
        $pool = match ($kind) {
            'profile' => 'SELECT id, label FROM public.core_profiles ORDER BY id LIMIT ' . EntityEditor::MAX_LIMIT,
            'npc' => 'SELECT id, npc_name AS label FROM public.core_npc',
        };
        // Use an explicit escape so literal backslashes do not change the pattern.
        $literal = strtr($query, ['!' => '!!', '%' => '!%', '_' => '!_']);
        return Database::getEntityManager()->getConnection()->executeQuery(
            "SELECT id, label FROM ($pool) AS names
             WHERE id BETWEEN 1 AND 2147483647 AND label ILIKE ? ESCAPE '!'
             ORDER BY lower(label), id LIMIT 6",
            ['%' . $literal . '%']
        )->fetchAllAssociative();
    }
}
