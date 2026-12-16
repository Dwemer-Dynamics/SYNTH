<?php

// Reads and writes core_npc_place, the places NPCs remember by their own name for them (managers/NpcTaskManager).

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/** One NPC's remembered places in one playthrough, unique by name (case-insensitive). */
final class NpcPlaceDao
{
    use UsesEntityManager;

    /** The NPC's places, oldest first, at most $limit. @return list<array<string, mixed>> */
    public function forNpc(string $playthroughId, string $npcFormId, int $limit, ?string $npcPlugin = null): array
    {
        $sql = 'SELECT place_name, location_form_id, location_plugin, location_name FROM public.core_npc_place
                WHERE playthrough_id = ? AND npc_form_id = ?';
        $params = [$playthroughId, $npcFormId];
        if ($npcPlugin !== null) {
            $sql .= ' AND lower(npc_plugin) = lower(?)';
            $params[] = $npcPlugin;
        }

        return array_map(self::place(...), $this->connection()->fetchAllAssociative(
            $sql . ' ORDER BY id LIMIT ' . max(1, $limit), $params
        ));
    }

    /** One place by the NPC's name for it (case-insensitive), or null. @return array<string, string>|null */
    public function named(string $playthroughId, string $npcFormId, string $name): ?array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT place_name, location_form_id, location_plugin, location_name FROM public.core_npc_place
             WHERE playthrough_id = ? AND npc_form_id = ? AND lower(place_name) = lower(?)',
            [$playthroughId, $npcFormId, $name]
        );

        return is_array($row) ? self::place($row) : null;
    }

    /** How many places the NPC remembers. */
    public function count(string $playthroughId, string $npcFormId): int
    {
        return (int) $this->connection()->fetchOne(
            'SELECT count(*) FROM public.core_npc_place WHERE playthrough_id = ? AND npc_form_id = ?',
            [$playthroughId, $npcFormId]
        );
    }

    /** Remembers a place, or points an existing name at the new location. */
    public function remember(string $playthroughId, string $npcFormId, string $npcPlugin, string $npcName, string $name,
        string $locationFormId, string $locationPlugin, string $locationName, int $gamets): void
    {
        $this->connection()->executeStatement(
            'INSERT INTO public.core_npc_place (playthrough_id, npc_form_id, npc_plugin, npc_name, place_name, location_form_id,
                location_plugin, location_name, gamets)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON CONFLICT (playthrough_id, npc_form_id, lower(place_name)) DO UPDATE SET place_name = EXCLUDED.place_name,
                npc_plugin = EXCLUDED.npc_plugin, npc_name = EXCLUDED.npc_name,
                location_form_id = EXCLUDED.location_form_id, location_plugin = EXCLUDED.location_plugin,
                location_name = EXCLUDED.location_name, gamets = EXCLUDED.gamets, updated_at = now()',
            [$playthroughId, $npcFormId, $npcPlugin, $npcName, $name, $locationFormId, $locationPlugin, $locationName, $gamets]
        );
    }

    /** @return array{name: string, location_form_id: string, location_plugin: string, location_name: string} */
    private static function place(array $row): array
    {
        return [
            'name' => (string) $row['place_name'],
            'location_form_id' => (string) $row['location_form_id'],
            'location_plugin' => (string) $row['location_plugin'],
            'location_name' => (string) $row['location_name'],
        ];
    }
}
