<?php

// What automations read about one playthrough, and the happenings, events and facts they leave, for the managers and workers.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\AutomationFeedDao;

final class AutomationFeed
{
    /** The playthrough's movable NPCs whose name contains $name, exact names first. @return list<array{id: int, name: string, form_id: string, origin_plugin: string}> */
    public static function npcsNamed(string $playthrough, string $name, int $limit): array
    {
        return AutomationFeedDao::current()->npcsNamed($playthrough, $name, $limit);
    }

    /** @return array{id: int, name: string, form_id: string, origin_plugin: string}|null */
    public static function npc(string $playthrough, int $id): ?array
    {
        return AutomationFeedDao::current()->npc($playthrough, $id);
    }

    /** The NPC behind an actor identity of this playthrough. @return array{id: int, name: string, form_id: string, origin_plugin: string}|null */
    public static function npcOfIdentity(string $playthrough, int $identity): ?array
    {
        return AutomationFeedDao::current()->npcOfIdentity($playthrough, $identity);
    }

    /** The NPC's own binding for a private note: its actor identity and its one live runtime actor. @return array{npc_id: int, actor_identity_id: int, runtime_actor_id: ?string}|null */
    public static function noteBinding(string $playthrough, int $id): ?array
    {
        return AutomationFeedDao::current()->noteBinding($playthrough, $id);
    }

    /** Living, non-hostile people of the newest contexts of this session, companions marked. @return list<array{id: int, name: string, form_id: string, origin_plugin: string, teammate: bool}> */
    public static function peopleSeen(string $playthrough, string $session, int $limit): array
    {
        return AutomationFeedDao::current()->peopleSeen($playthrough, $session, $limit);
    }

    /**
     * Discovered map places whose name contains $name, exact names first: where Go To Place can send an NPC.
     *
     * @param list<string> $plugins the loaded plugins
     * @return list<array{location_id: int, name: string, plugin: string, baseid: int}>
     */
    public static function placesNamed(string $playthrough, string $name, array $plugins, int $limit): array
    {
        return AutomationFeedDao::current()->placesNamed($playthrough, $name, $plugins, $limit);
    }

    /** @param list<string> $plugins @return array{location_id: int, name: string, plugin: string, baseid: int}|null null when it cannot be travelled to now */
    public static function place(string $playthrough, int $id, array $plugins): ?array
    {
        return AutomationFeedDao::current()->place($playthrough, $id, $plugins);
    }

    /** Any catalog place by name, for a trigger that waits for the player there. @return list<array{location_id: int, name: string}> */
    public static function catalogPlaces(string $name, int $limit): array
    {
        return AutomationFeedDao::current()->catalogPlaces($name, $limit);
    }

    /** The newest id of a feed, where a trigger that starts watching begins. */
    public static function newest(string $playthrough, string $feed): int
    {
        return AutomationFeedDao::current()->newest($playthrough, $feed);
    }

    /**
     * New history events of these types after $after, oldest first.
     *
     * @param list<string> $types
     * @return list<array{id: int, type: string, text: string, event: array<string, mixed>}>
     */
    public static function historySince(string $playthrough, array $types, int $after, int $limit): array
    {
        return AutomationFeedDao::current()->historySince($playthrough, $types, $after, $limit);
    }

    /** New happenings of one kind after $after, oldest first. @return list<array{id: int, depth: int, payload: array<string, mixed>}> */
    public static function happeningsSince(string $playthrough, string $event, int $after, int $limit): array
    {
        return AutomationFeedDao::current()->happeningsSince($playthrough, $event, $after, $limit);
    }

    /** @param array<string, mixed> $payload */
    public static function addHappening(string $playthrough, string $event, array $payload, int $depth): void
    {
        AutomationFeedDao::current()->addHappening($playthrough, $event, $payload, $depth);
    }

    public static function pruneHappenings(): void
    {
        AutomationFeedDao::current()->pruneHappenings();
    }

    /** What a committed memory, diary entry or relationship change says. @return array<string, mixed>|null */
    public static function committed(string $playthrough, string $kind, int $id): ?array
    {
        return AutomationFeedDao::current()->committed($playthrough, $kind, $id);
    }

    /**
     * Writes one event a script recorded into the loaded save's history, where NPCs read it. Null when the save changed.
     *
     * @param array{session_id: string, generation: int, sequence: int, gamets: int} $load
     */
    public static function recordEvent(string $playthrough, array $load, string $text, string $people, string $location): ?int
    {
        return AutomationFeedDao::current()->recordEvent($playthrough, $load, $text, $people, $location);
    }

    /** Keeps a short public fact about an NPC (0 = the player) for $seconds, or until cleared; '' clears it. */
    public static function setFact(string $playthrough, int $npc, string $key, string $value, string $session, ?int $seconds): void
    {
        AutomationFeedDao::current()->setFact($playthrough, $npc, $key, $value, $session, $seconds);
    }

    /** Live facts of this session about the named people and the player. @param list<string> $names @return list<array{name: string, value: string}> name '' is the player */
    public static function facts(string $playthrough, string $session, array $names, int $limit): array
    {
        return AutomationFeedDao::current()->facts($playthrough, $session, $names, $limit);
    }

    /** Runs triggers and plugins started in the last hour, so no loop between automations can run on. @return array{all: int, own: int} */
    public static function startsLastHour(string $playthrough, string $origin): array
    {
        return AutomationFeedDao::current()->startsLastHour($playthrough, $origin);
    }
}
