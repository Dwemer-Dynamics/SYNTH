<?php

// Reads and writes core_location_override: the shown name, description and Hidden flag the player set for a game location
// (managers/LocationManager/README.md, "Game location overrides"). The catalog row itself is never changed here, and a catalog
// re-sync never touches this table, so an override survives every re-export.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;

/** Finds and stores the override of one game location, and the overrides of a few locations by plugin and local id. */
final class LocationOverrideDao
{
    use UsesEntityManager;

    /**
     * One catalog location with its override, or null when the location is unknown. A location without an override has
     * revision 0 and no values.
     *
     * @return array{location_id: int, game_name: string, shown_name: ?string, description: ?string, hidden: bool, revision: int, updated_at: ?string}|null
     */
    public function find(int $locationId): ?array
    {
        $row = $this->connection()->fetchAssociative(
            "SELECT l.location_id, l.name, o.shown_name, o.description, coalesce(o.hidden, false) AS hidden, coalesce(o.revision, 0) AS revision,
                    to_char(o.updated_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS.US\"Z\"') AS updated_at
               FROM public.core_location l
               LEFT JOIN public.core_location_override o ON o.location_id = l.location_id
              WHERE l.location_id = ?",
            [$locationId]
        );
        if ($row === false) {
            return null;
        }

        return ['location_id' => (int) $row['location_id'], 'game_name' => (string) $row['name'],
            'shown_name' => $row['shown_name'] === null ? null : (string) $row['shown_name'],
            'description' => $row['description'] === null ? null : (string) $row['description'],
            'hidden' => in_array($row['hidden'], [true, 't', 1, '1'], true), 'revision' => (int) $row['revision'],
            'updated_at' => $row['updated_at'] === null ? null : (string) $row['updated_at']];
    }

    /**
     * Stores the override when the stored revision is still the one the caller read (0 for none), and returns the location as
     * find() does, or 'not_found' or 'stale'. A shown name equal to the game's own name is stored as none. The row is kept even
     * when every value is empty, so its revision only grows.
     *
     * @return array<string, mixed>|string
     */
    public function save(int $locationId, int $expectedRevision, ?string $shownName, ?string $description, bool $hidden): array|string
    {
        return $this->inTransaction(function () use ($locationId, $expectedRevision, $shownName, $description, $hidden): array|string {
            $connection = $this->connection();
            // Locks the catalog row first, so two saves of one location queue here. The revision is read by a second
            // statement: under READ COMMITTED it takes a fresh snapshot after the lock, so it sees a save that just committed.
            $current = $connection->fetchAssociative(
                'SELECT l.name FROM public.core_location l WHERE l.location_id = ? FOR UPDATE',
                [$locationId]
            );
            if ($current === false) {
                return 'not_found';
            }
            $revision = $connection->fetchOne(
                'SELECT revision FROM public.core_location_override WHERE location_id = ?',
                [$locationId]
            );
            if (($revision === false ? 0 : (int) $revision) !== $expectedRevision) {
                return 'stale';
            }
            if ($shownName !== null && $shownName === trim((string) $current['name'])) {
                $shownName = null;
            }
            $connection->executeStatement(
                'INSERT INTO public.core_location_override (location_id, shown_name, description, hidden, revision, updated_at)
                 VALUES (:id, :shown_name, :description, :hidden, 1, clock_timestamp())
                 ON CONFLICT (location_id) DO UPDATE SET shown_name = EXCLUDED.shown_name, description = EXCLUDED.description,
                   hidden = EXCLUDED.hidden, revision = core_location_override.revision + 1, updated_at = clock_timestamp()',
                ['id' => $locationId, 'shown_name' => $shownName, 'description' => $description, 'hidden' => $hidden],
                ['hidden' => ParameterType::BOOLEAN]
            );

            return $this->find($locationId) ?? 'not_found';
        });
    }

    /**
     * The overrides of the given catalog locations, keyed as asked ("<lowercase plugin>|<local id>"); locations without an
     * override are left out.
     *
     * @param list<string> $keys
     * @return array<string, array{location_id: int, name: string, shown_name: ?string, description: ?string, hidden: bool}>
     */
    public function forKeys(array $keys): array
    {
        $keys = array_values(array_unique(array_filter($keys, 'is_string')));
        if ($keys === []) {
            return [];
        }
        $rows = $this->connection()->fetchAllAssociative(
            "SELECT l.plugin || '|' || l.baseid::text AS key, l.location_id, l.name, o.shown_name, o.description, o.hidden
               FROM public.core_location_override o
               JOIN public.core_location l ON l.location_id = o.location_id
              WHERE l.plugin || '|' || l.baseid::text IN (:keys)",
            ['keys' => $keys],
            ['keys' => ArrayParameterType::STRING]
        );
        $overrides = [];
        foreach ($rows as $row) {
            $overrides[(string) $row['key']] = ['location_id' => (int) $row['location_id'], 'name' => (string) $row['name'],
                'shown_name' => $row['shown_name'] === null ? null : (string) $row['shown_name'],
                'description' => $row['description'] === null ? null : (string) $row['description'],
                'hidden' => in_array($row['hidden'], [true, 't', 1, '1'], true)];
        }

        return $overrides;
    }
}
