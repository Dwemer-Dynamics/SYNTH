<?php

// The places NPCs remember as managers read and write them (core_npc_place). $db is the request's legacy session when
// the caller holds its transaction.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\NpcPlaceDao;

/** One NPC's named places per playthrough, each one game location. */
final class NpcPlace
{
    /** @return list<array{name: string, location_form_id: string, location_plugin: string, location_name: string}> */
    public static function forNpc(?object $db, string $playthroughId, string $npcFormId, int $limit, string $npcPlugin): array
    {
        return NpcPlaceDao::current($db)->forNpc($playthroughId, $npcFormId, $limit, $npcPlugin);
    }

    /** @return array{name: string, location_form_id: string, location_plugin: string, location_name: string}|null */
    public static function named(?object $db, string $playthroughId, string $npcFormId, string $npcPlugin, string $name): ?array
    {
        return NpcPlaceDao::current($db)->named($playthroughId, $npcFormId, $npcPlugin, $name);
    }

    public static function count(?object $db, string $playthroughId, string $npcFormId, string $npcPlugin): int
    {
        return NpcPlaceDao::current($db)->count($playthroughId, $npcFormId, $npcPlugin);
    }

    public static function remember(?object $db, string $playthroughId, string $npcFormId, string $npcPlugin, string $npcName,
        string $name, string $locationFormId, string $locationPlugin, string $locationName, int $gamets): void
    {
        NpcPlaceDao::current($db)->remember($playthroughId, $npcFormId, $npcPlugin, $npcName, $name, $locationFormId,
            $locationPlugin, $locationName, $gamets);
    }
}
