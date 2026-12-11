<?php

// The legacy character reads of managers/CharacterManager/Native (data_identity.php, data_profile_helpers.php): the connector
// id by driver/model/url, an NPC's weapon use from death events and its newest base data. Same SQL and interpolation on the
// same legacy session.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/** Reads legacy character data on one legacy session. */
final class CharacterLegacyDao
{
    public function __construct(private readonly object $db) {}

    /** The LLM connector row with this url, model and driver (as interpolated before), as fetchAll returns it. */
    public function connectorIdRows(mixed $driver, mixed $model, mixed $url): array
    {
        $query = "SELECT id FROM public.core_llm_connector WHERE (url='{$url}') AND (model='{$model}') AND (driver='{$driver}') LIMIT 1 ";

        return $this->db->fetchAll($query);
    }

    /** Weapons the NPC defeated someone with more than once (type, item, usage_count), most used first. */
    public function weaponUse(mixed $npcName): array
    {
        $npcEscapedName = $this->db->escape($npcName);
        $query = "
WITH npc_weapons AS (
  SELECT
    TRIM(SUBSTRING(data FROM 'using weapon\s+(.+)$')) AS weapon
  FROM public.core_context_event
  WHERE type = 'death' AND data LIKE '%$npcEscapedName has defeated%'
)

SELECT
  'weapon' AS type,
  weapon AS item,
  COUNT(*) AS usage_count
FROM npc_weapons
where weapon is not null
GROUP BY weapon
HAVING COUNT(*)>1

ORDER BY type, usage_count DESC;
";

        return $this->db->fetchAll($query);
    }

    /** The newest NPC row of this name (gender, race, refid), as fetchOne returns it. */
    public function baseData(mixed $npcName): array
    {
        $npcNameEscaped = $this->db->escape($npcName);

        return $this->db->fetchOne("
        SELECT gender, race, refid
        FROM core_npc
        WHERE npc_name = '$npcNameEscaped'
        ORDER BY id DESC
        LIMIT 1
    ");
    }
}
