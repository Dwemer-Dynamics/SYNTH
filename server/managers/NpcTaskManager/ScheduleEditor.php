<?php

/**
 * The NPC editor's Schedule tab (api/v1/editing/npc-schedules.php): read and set one NPC's sleep, work and one-time
 * meeting entries and remember a discovered catalog location for it, without a conversation. CHIM 4 parity (chevo
 * ScheduleManager/ScheduleEditor), Fallout flavour.
 *
 * The NPC is the editor's NPC id resolved to its actor identity in the named playthrough (Npc::liveActor); never a name.
 * The player and runtime-created (0xFF) actors get no editor. Entries pass the same checks as the Set_Schedule action
 * (NpcTaskActions::scheduleEntry) and the same overlap rule under NpcSchedule::set's lock; a meeting's day counts from the
 * playthrough's newest saved game time. A flat game applies the edited list with its next context, while it is loaded.
 */
declare(strict_types=1);

namespace Synth\Managers\NpcTaskManager;

use Synth\Core\DbManager\Dao\LocationDao;
use Synth\Core\Entities\System\BglEnrollment;
use Synth\Core\Entities\System\Npc;
use Synth\Core\Entities\System\NpcPlace;
use Synth\Core\Entities\System\NpcSchedule;
use Synth\Managers\ReferenceResolver\ReferenceResolver;

final class ScheduleEditor
{
    /**
     * The placed NPC behind editor NPC $npcId in $playthrough, in NpcTaskActions::owner()'s shape, or null (unknown, not of
     * that playthrough, the player or a runtime 0xFF actor).
     *
     * @return array{playthrough: string, form_id: string, plugin: string, name: string, gamets: int, location: null}|null
     */
    public static function owner(int $npcId, string $playthrough): ?array
    {
        $actor = Npc::liveActor($npcId, $playthrough);
        $formId = NpcTaskActions::formId($actor['form_id'] ?? null);
        if ($formId === null || $formId === '0x00000014' || str_starts_with($formId, '0xFF') || trim($actor['origin_plugin']) === '') {
            return null;
        }

        return ['playthrough' => $playthrough, 'form_id' => $formId, 'plugin' => $actor['origin_plugin'],
            'name' => NpcTaskActions::line($actor['name'], 128) ?? 'NPC',
            'gamets' => max(0, BglEnrollment::newestGamets(null, null, $playthrough) ?? 0), 'location' => null];
    }

    /** @return array{entries: list<array<string, mixed>>, places: list<array<string, string>>, meetings_enabled: bool} */
    public static function read(array $owner): array
    {
        return [
            'entries' => array_map(static fn (array $row): array => [
                'schedule_id' => $row['id'], 'revision' => $row['revision'], 'activity' => $row['activity'],
                'from_hour' => intdiv($row['start_minute'], 60), 'to_hour' => intdiv($row['end_minute'], 60),
                'place' => $row['place']['name'] ?? null, 'once_day' => $row['once_day'], 'meeting_outcome' => $row['meeting_outcome'],
            ], NpcSchedule::forNpc(null, $owner['playthrough'], $owner['form_id'], $owner['plugin'])),
            'places' => array_map(static fn (array $place): array => ['name' => $place['name'], 'location_name' => $place['location_name']],
                NpcPlace::forNpc(null, $owner['playthrough'], $owner['form_id'], NpcTaskActions::MAX_PLACES, $owner['plugin'])),
            'meetings_enabled' => NpcSchedules::meetingsEnabled(),
        ];
    }

    /**
     * Sets one entry from {from_hour, to_hour, place?, day?}. Null when saved, else [refusal code, conflicting activity]:
     * a NpcTaskActions::scheduleEntry code, overlap (with the activity it overlaps) or slot_taken (another plugin's NPC
     * holds that form id's slot).
     *
     * @return array{0: string, 1: ?string}|null
     */
    public static function put(array $owner, string $activity, array $body): ?array
    {
        $entry = NpcTaskActions::scheduleEntry(null, $owner, $activity, $body['from_hour'] ?? null, $body['to_hour'] ?? null,
            trim(strval($body['place'] ?? '')), $body['day'] ?? 'today');
        if (is_string($entry)) {
            return [$entry, null];
        }
        if (NpcSchedule::set(null, $owner['playthrough'], $owner['form_id'], $owner['plugin'], $owner['name'], $activity,
            $entry['start'], $entry['end'], $entry['place'], $overlap, $entry['once_day'], authored: true)) {
            return null;
        }

        return $overlap !== null ? ['overlap', $overlap] : ['slot_taken', null];
    }

    /** Removes one activity's entry, or every entry when $activity is null; returns how many went. */
    public static function clear(array $owner, ?string $activity): int
    {
        return NpcSchedule::clear(null, $owner['playthrough'], $owner['form_id'], $owner['plugin'], $activity);
    }

    /**
     * Remembers catalog location $locationId under $name for the NPC, as Remember_Place and Go_To_Place store a place: the
     * location's runtime form id under the playthrough's plugin manifest and its catalog plugin. The playthrough must have
     * discovered it. Null when saved, else a refusal code: bad_name, unknown_location, not_discovered, not_loaded or
     * places_full.
     */
    public static function remember(array $owner, string $name, int $locationId): ?string
    {
        $name = NpcTaskActions::line($name, 60);
        if ($name === null) {
            return 'bad_name';
        }
        $place = LocationDao::current()->place($locationId, $owner['playthrough']);
        if ($place === null) {
            return 'unknown_location';
        }
        if (($place['state']['discovered'] ?? null) !== true) {
            return 'not_discovered';
        }
        $manifest = ReferenceResolver::current()->currentManifest($owner['playthrough']);
        $formId = $manifest?->encode($place['plugin'], dechex($place['baseid']));
        if ($formId === null) {
            return 'not_loaded';
        }
        if (NpcPlace::named(null, $owner['playthrough'], $owner['form_id'], $owner['plugin'], $name) === null
            && NpcPlace::count(null, $owner['playthrough'], $owner['form_id'], $owner['plugin']) >= NpcTaskActions::MAX_PLACES) {
            return 'places_full';
        }
        NpcPlace::remember(null, $owner['playthrough'], $owner['form_id'], $owner['plugin'], $owner['name'], $name, '0x' . $formId,
            $place['plugin'], NpcTaskActions::line($place['name'], 128) ?? $name, $owner['gamets']);

        return null;
    }
}
