<?php

/**
 * Projects active and upcoming scheduled trips for a playthrough from core_npc_schedule (sleep, work and one-time
 * meetings) and active Background Life travel activities, for the Background Life map and side panel.
 *
 * Read-only; asks the game for nothing.
 */
declare(strict_types=1);

namespace Synth\Managers\BglManager;

use Synth\Core\Entities\System\BglEnrollment;
use Synth\Core\Entities\System\BglLife;
use Synth\Core\Entities\System\Location;
use Synth\Core\Entities\System\NpcSchedule;
use Synth\Managers\ContextManager\AdventureJournal;
use Synth\Managers\LocationManager\LocationVicinity;

final class BglScheduledTrips
{
    public const UPCOMING_HOURS = 12;

    /**
     * @param array<int, string> $byWorldspace map_worldspace_id => map_id
     * @param array<string, array<string, mixed>> $markersByForm form_id => BglMap marker
     * @param array<int, array<string, mixed>> $placesById location_id => BglMap place
     * @return array{as_of: ?array{date: string, gamets: int}, trips: list<array<string, mixed>>}
     */
    public static function forPlaythrough(
        string $playthroughId,
        array $byWorldspace,
        array $markersByForm = [],
        array $placesById = [],
        bool $revealAll = false
    ): array {
        $load = BglLife::load(null, null, $playthroughId);
        $gamets = $load['gamets'] ?? BglEnrollment::newestGamets(null, null, $playthroughId);
        $journal = new AdventureJournal();
        $asOf = $gamets !== null && $gamets > 0
            ? ['date' => $journal->dateTimeOf($gamets) ?? '', 'gamets' => (int) $gamets]
            : null;
        if ($gamets === null || $gamets <= 0) {
            return ['as_of' => $asOf, 'trips' => []];
        }

        $day = intdiv($gamets, NpcSchedule::GAMETS_PER_DAY);
        $minute = intdiv(($gamets % NpcSchedule::GAMETS_PER_DAY) * 1440, NpcSchedule::GAMETS_PER_DAY);

        $schedules = NpcSchedule::forPlaythrough(null, $playthroughId, 200);
        $byNpc = [];
        foreach ($schedules as $entry) {
            $byNpc[(string) $entry['npc_form_id']][] = $entry;
        }

        $trips = [];
        $seenForms = [];
        foreach ($byNpc as $formId => $entries) {
            $chosen = self::pickEntry($entries, $day, $minute, $gamets);
            if ($chosen === null || !is_array($chosen['place'] ?? null)) {
                continue;
            }
            $place = $chosen['place'];
            $ref = LocationVicinity::localRef([
                'form_id' => $place['location_form_id'] ?? null,
                'origin_plugin' => $place['location_plugin'] ?? null,
            ]);
            $point = $ref === null ? null : Location::mapPointOfRef(null, $ref[0], $ref[1]);
            $mapId = $point !== null ? ($byWorldspace[$point['map_worldspace_id']] ?? null) : null;
            $toPlaceId = self::findPlaceId($placesById, $place['name'] ?? null, $mapId);
            $toDiscovered = $revealAll || $toPlaceId !== null;
            $marker = $markersByForm[$formId] ?? null;
            $fromPos = $marker['position'] ?? null;

            $isMeet = $chosen['activity'] === NpcSchedule::MEET;
            $inWindow = self::inWindow($chosen, $day, $minute, $gamets);
            $phase = $inWindow
                ? ($chosen['meeting_arrived_gamets'] !== null || ($marker && $toPlaceId !== null && $marker['place_id'] === $toPlaceId) ? 'activity' : 'travel')
                : 'upcoming';

            $trips[] = [
                'id' => $formId,
                'form_id' => $formId,
                'name' => (string) $chosen['npc_name'],
                'title' => $isMeet ? 'Scheduled meeting' : ($chosen['activity'] === 'work' ? 'Work shift' : 'Sleep routine'),
                'kind' => $isMeet ? 'meeting' : ($chosen['activity'] === 'sleep' ? 'stay' : 'visit'),
                'phase' => $phase,
                'to' => $toDiscovered ? (string) $place['name'] : null,
                'to_discovered' => $toDiscovered,
                'to_place_id' => $toPlaceId,
                'to_position' => $toDiscovered && $mapId !== null && $point !== null
                    ? ['map' => $mapId, 'x' => (float) $point['x'], 'y' => (float) $point['y']]
                    : null,
                'from' => is_array($fromPos) ? ($fromPos['place'] ?? null) : null,
                'from_position' => is_array($fromPos) ? ['map' => $fromPos['map'], 'x' => (float) $fromPos['x'], 'y' => (float) $fromPos['y']] : null,
                'starts' => self::formatMinute($chosen['start_minute']),
                'ends' => self::formatMinute($chosen['end_minute']),
                'meeting' => $isMeet ? ['with' => 'player', 'partner' => 'you'] : null,
                'status' => $chosen['meeting_arrived_gamets'] !== null ? 'Arrived at meeting place' : null,
            ];
            $seenForms[$formId] = true;
        }

        // Also surface active BGL story/drive trips for NPCs that do not have a scheduled trip row.
        foreach ($markersByForm as $formId => $marker) {
            if (isset($seenForms[$formId]) || !is_array($marker['trip'] ?? null)) {
                continue;
            }
            $trip = $marker['trip'];
            $toPos = $trip['position'] ?? null;
            $fromPos = $marker['position'] ?? null;
            $trips[] = [
                'id' => $formId,
                'form_id' => $formId,
                'name' => (string) $marker['name'],
                'title' => $trip['with'] ? 'Visiting ' . $trip['with'] : 'Background Life trip',
                'kind' => $trip['with'] ? 'meeting' : 'visit',
                'phase' => 'travel',
                'to' => (string) $trip['place'],
                'to_discovered' => true,
                'to_place_id' => null,
                'to_position' => is_array($toPos) ? ['map' => $toPos['map'], 'x' => (float) $toPos['x'], 'y' => (float) $toPos['y']] : null,
                'from' => is_array($fromPos) ? ($fromPos['place'] ?? null) : null,
                'from_position' => is_array($fromPos) ? ['map' => $fromPos['map'], 'x' => (float) $fromPos['x'], 'y' => (float) $fromPos['y']] : null,
                'starts' => (string) ($trip['date'] ?? ''),
                'ends' => '',
                'meeting' => $trip['with'] ? ['with' => 'npc', 'partner' => (string) $trip['with']] : null,
                'status' => 'Reported by Background Life',
            ];
        }

        return ['as_of' => $asOf, 'trips' => $trips];
    }

    /**
     * Picks the most relevant active or soon-upcoming schedule entry for one NPC.
     *
     * @param list<array<string, mixed>> $entries
     * @return array<string, mixed>|null
     */
    private static function pickEntry(array $entries, int $day, int $minute, int $gamets): ?array
    {
        $best = null;
        $bestRank = PHP_INT_MAX;
        foreach ($entries as $entry) {
            if (!is_array($entry['place'] ?? null)) {
                continue;
            }
            if ($entry['activity'] === NpcSchedule::MEET) {
                if ($entry['meeting_outcome'] !== null || $entry['once_day'] === null) {
                    continue;
                }
                [$from, $to] = NpcSchedule::meetingWindow((int) $entry['once_day'], (int) $entry['start_minute'], (int) $entry['end_minute']);
                if ($to <= $gamets) {
                    continue;
                }
                $hoursUntil = max(0.0, ($from - $gamets) / (NpcSchedule::GAMETS_PER_DAY / 24.0));
                if ($hoursUntil <= self::UPCOMING_HOURS) {
                    return $entry;
                }
                continue;
            }
            if (self::inWindow($entry, $day, $minute, $gamets)) {
                $rank = 1;
            } else {
                $delta = ((int) $entry['start_minute'] - $minute + 1440) % 1440;
                if ($delta > self::UPCOMING_HOURS * 60) {
                    continue;
                }
                $rank = 10 + $delta;
            }
            if ($rank < $bestRank) {
                $bestRank = $rank;
                $best = $entry;
            }
        }

        return $best;
    }

    /** @param array<string, mixed> $entry */
    private static function inWindow(array $entry, int $day, int $minute, int $gamets): bool
    {
        if ($entry['activity'] === NpcSchedule::MEET && $entry['once_day'] !== null) {
            [$from, $to] = NpcSchedule::meetingWindow((int) $entry['once_day'], (int) $entry['start_minute'], (int) $entry['end_minute']);

            return $gamets >= $from && $gamets < $to;
        }
        $start = (int) $entry['start_minute'];
        $end = (int) $entry['end_minute'];

        return $start < $end ? ($minute >= $start && $minute < $end) : ($minute >= $start || $minute < $end);
    }

    private static function formatMinute(int $minute): string
    {
        $minute = (($minute % 1440) + 1440) % 1440;
        $hour = intdiv($minute, 60);
        $min = $minute % 60;

        return sprintf('%d:%02d %s', $hour % 12 ?: 12, $min, $hour >= 12 ? 'PM' : 'AM');
    }

    /** @param array<int, array<string, mixed>> $placesById */
    private static function findPlaceId(array $placesById, ?string $name, ?string $mapId): ?int
    {
        if (!is_string($name) || trim($name) === '') {
            return null;
        }
        $needle = mb_strtolower(trim($name), 'UTF-8');
        foreach ($placesById as $id => $place) {
            if (($mapId === null || ($place['map'] ?? null) === $mapId)
                && mb_strtolower((string) ($place['name'] ?? ''), 'UTF-8') === $needle) {
                return (int) $id;
            }
        }

        return null;
    }
}
