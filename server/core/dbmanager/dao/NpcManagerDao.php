<?php

// The statements of the NPC manager page API (ui/api/synth_npc_manager.php): NPC lookup and paging, the NPC's visible event
// history and type counts, a single visible event row, an injected event, the nearest named location and the temporary
// return-location marker. Same SQL and literals on the same legacy session, so results are unchanged. The visibility and
// people filters come from ContextEventDao::visibleWhereSql() and ::peopleMatchSql().

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/** Reads and writes the rows behind the NPC manager page. */
final class NpcManagerDao
{
    public function __construct(private readonly object $db) {}

    /** One NPC row by id, as fetchOne returns it. */
    public function npc(int $id): mixed
    {
        return $this->db->fetchOne("SELECT * FROM core_npc WHERE id = {$id} LIMIT 1");
    }

    /** The named NPC count and one page of id and name, ordered by name. @return array{0: mixed, 1: mixed} */
    public function npcPage(string $search, int $limit, int $offset): array
    {
        $conditions = ["npc_name IS NOT NULL", "btrim(npc_name) <> ''"];
        if ($search !== '') {
            $escapedSearch = $this->db->escape('%' . $search . '%');
            $conditions[] = "(npc_name ILIKE '{$escapedSearch}' OR race ILIKE '{$escapedSearch}' OR refid ILIKE '{$escapedSearch}')";
        }
        $where = implode(' AND ', $conditions);
        $countRow = $this->db->fetchOne("SELECT COUNT(*) AS total FROM core_npc WHERE {$where}");
        $rows = $this->db->fetchAll(
            "SELECT id, npc_name FROM core_npc WHERE {$where} ORDER BY npc_name ASC, id ASC LIMIT {$limit} OFFSET {$offset}"
        );

        return [$countRow, $rows];
    }

    /** The newest visible events of the allowed types, as fetchAll returns them. @param list<string> $allowedTypes */
    public function history(array $allowedTypes, string $visibleWhere, string $peopleWhere, int $limit): mixed
    {
        $allowedTypesWhere = $this->allowedTypesWhere($allowedTypes);

        return $this->db->fetchAll(
            "SELECT a.rowid, a.type, a.data, a.people, a.gamets, a.localts, a.ts, a.sess
         FROM core_context_event a
         WHERE {$allowedTypesWhere} AND {$visibleWhere} AND {$peopleWhere}
         ORDER BY a.localts DESC, a.rowid DESC, a.gamets DESC, a.ts DESC
         LIMIT {$limit}"
        );
    }

    /** Visible event counts by type, as fetchAll returns them. @param list<string> $allowedTypes */
    public function historyTypeCounts(array $allowedTypes, string $visibleWhere, string $peopleWhere): mixed
    {
        $allowedTypesWhere = $this->allowedTypesWhere($allowedTypes);

        return $this->db->fetchAll(
            "SELECT a.type, COUNT(*) AS total
         FROM core_context_event a
         WHERE {$allowedTypesWhere} AND {$visibleWhere} AND {$peopleWhere}
         GROUP BY a.type
         ORDER BY a.type ASC"
        );
    }

    /** The event row when it is visible to this filter, as fetchOne returns it. */
    public function visibleEvent(int $rowId, string $visibleWhere, string $peopleWhere): mixed
    {
        return $this->db->fetchOne(
            "SELECT a.rowid FROM core_context_event a WHERE a.rowid = {$rowId} AND {$visibleWhere} AND {$peopleWhere} LIMIT 1"
        );
    }

    /** Inserts one event row; its rowid, or 0 or less on failure. */
    public function insertEvent(array $row): mixed
    {
        return $this->db->insertReturningId('core_context_event', $row, 'rowid');
    }

    /** The legacy location best matching this name (exact first, then trigram similarity), as fetchOne returns it. */
    public function locationByName(string $locationName): mixed
    {
        $escapedLocation = $this->db->escape($locationName);

        return $this->db->fetchOne(
            "SELECT name, formid, worldspace, " .
            "CASE WHEN lower(name) = lower('{$escapedLocation}') THEN 1.0 ELSE similarity(name, '{$escapedLocation}') END AS score " .
            "FROM core_location_legacy WHERE COALESCE(name, '') <> '' " .
            "ORDER BY CASE WHEN lower(name) = lower('{$escapedLocation}') THEN 1 ELSE 0 END DESC, score DESC, name ASC LIMIT 1"
        );
    }

    /** Removes the NPC's return-location marker; false when the statement failed. */
    public function clearReturnLocation(int $npcId): bool
    {
        return $this->db->execQuery(
            "UPDATE core_npc SET metadata = COALESCE(metadata, '{}'::jsonb) - 'npc_manager_return_location' WHERE id = {$npcId}"
        ) !== false;
    }

    /** Sets the NPC's return-location marker to this JSON text; false when the statement failed. */
    public function saveReturnLocation(int $npcId, string $encoded): bool
    {
        return $this->db->execQuery(
            "UPDATE core_npc SET metadata = jsonb_set(" .
            "COALESCE(metadata, '{}'::jsonb), '{npc_manager_return_location}', '" .
            $this->db->escape($encoded) . "'::jsonb, true) WHERE id = {$npcId}"
        ) !== false;
    }

    // The page's fixed narrative event list as an IN filter.
    private function allowedTypesWhere(array $allowedTypes): string
    {
        $escapedAllowedEventTypes = array_map(function ($eventType) {
            return "'" . $this->db->escape($eventType) . "'";
        }, $allowedTypes);

        return 'a.type IN (' . implode(',', $escapedAllowedEventTypes) . ')';
    }
}
