<?php

// BglRoster: which NPCs live a background life in a playthrough (CHIM 4 parity: chevo's Background Life roster and its
// bgl-enroll worker). Automatic enrolment adds the player's companions and the NPCs the player talked with enough; the
// player adds and removes NPCs by hand on the Background Life page. A removed NPC is never put back automatically. Rules
// and settings: README.md.

declare(strict_types=1);

namespace Synth\Managers\BglManager;

use Synth\Core\Entities\System\BglActivity;
use Synth\Core\Entities\System\BglEncounter;
use Synth\Core\Entities\System\BglEnrollment;
use Synth\Core\Entities\System\BglLife;
use Synth\Core\Entities\System\NpcSchedule;
use Synth\Managers\ConfigManager\ConfigManager;
use Synth\Managers\ContextManager\AdventureJournal;
use Synth\Managers\NpcTaskManager\NpcTaskActions;

/** Roster rules, the settings that bound them, and the roster as the page shows it. */
final class BglRoster
{
    // Most NPCs one automatic pass adds, so a first pass over a long playthrough does not fill the roster at once.
    public const MAX_AUTO_PER_PASS = 5;
    // How many of the session's newest contexts are searched for companions.
    public const COMPANION_CONTEXTS = 10;
    public const MAX_LISTED = 200;
    // Inner-life entries the page shows per enrolled NPC, newest first, each cut to this many characters.
    public const LIFE_LISTED = 5;
    public const LIFE_TEXT = 600;

    /** Whether Background Life runs at all (BGL_ENABLED, off by default): automatic enrolment and position tracking. */
    public static function enabled(): bool
    {
        return self::setting('BGL_ENABLED') === true;
    }

    /** Whether automatic enrolment adds NPCs (BGL_AUTO_ENROLL, off by default). */
    public static function autoEnrollEnabled(): bool
    {
        return self::enabled() && self::setting('BGL_AUTO_ENROLL') === true;
    }

    /** Most NPCs on one playthrough's roster (BGL_ROSTER_MAX, 1 to 50). */
    public static function rosterMax(): int
    {
        return self::bounded('BGL_ROSTER_MAX', 20, 1, 50);
    }

    /** Delivered replies to the player that make an NPC "met" (BGL_AUTO_ENROLL_MIN_LINES, 3 to 200). */
    public static function minLines(): int
    {
        return self::bounded('BGL_AUTO_ENROLL_MIN_LINES', 10, 3, 200);
    }

    /** Real seconds between two position reads of one NPC (BGL_TRACK_MINUTES, 1 to 60). */
    public static function trackSeconds(): int
    {
        return 60 * self::bounded('BGL_TRACK_MINUTES', 5, 1, 60);
    }

    /**
     * One automatic pass for the playthrough a connected session plays: companions first, then the NPCs the player met,
     * until the roster is full or MAX_AUTO_PER_PASS were added. Returns how many were added.
     */
    public static function autoEnroll(string $sessionId, string $playthroughId): int
    {
        if (!self::autoEnrollEnabled()) {
            return 0;
        }
        $max = self::rosterMax();
        $room = min(self::MAX_AUTO_PER_PASS, $max - BglEnrollment::enrolledCount(null, $playthroughId));
        if ($room <= 0) {
            return 0;
        }
        $gamets = BglEnrollment::newestGamets(null, $sessionId, $playthroughId) ?? 0;
        $added = 0;
        $sources = [
            'companion' => static fn (int $limit): array => BglEnrollment::companionCandidates(null, $sessionId, $playthroughId,
                self::COMPANION_CONTEXTS, $limit),
            'met' => static fn (int $limit): array => BglEnrollment::metCandidates(null, $playthroughId, self::minLines(), $limit),
        ];
        foreach ($sources as $reason => $candidates) {
            foreach ($added < $room ? $candidates($room - $added) : [] as $npc) {
                if (BglEnrollment::enroll(null, $playthroughId, $npc['form_id'], $npc['plugin'], $npc['name'], $reason, $gamets,
                    $max, false, $npc['id'] ?? null)) {
                    $added++;
                    \Logger::info("[bgl] {$npc['name']} ({$npc['form_id']}) joined Background Life ({$reason}).");
                }
            }
        }

        return $added;
    }

    /**
     * The player's own enrolment of one NPC of the playthrough, by its actor identity: `enrolled`, `full` (the roster holds
     * BGL_ROSTER_MAX NPCs) or `unknown_npc` (not a placed, named NPC of this playthrough).
     */
    public static function enrollByHand(string $playthroughId, int $identityId): string
    {
        $npc = BglEnrollment::identity(null, $playthroughId, $identityId);
        if ($npc === null) {
            return 'unknown_npc';
        }
        $gamets = BglEnrollment::newestGamets(null, null, $playthroughId) ?? 0;

        return BglEnrollment::enroll(null, $playthroughId, $npc['form_id'], $npc['plugin'], $npc['name'], 'manual', $gamets,
            self::rosterMax(), true, $identityId) ? 'enrolled' : 'full';
    }

    /** Takes an NPC off the roster; it stays off until the player adds it again. Returns whether it was on it. */
    public static function remove(string $playthroughId, string $npcFormId, string $npcPlugin): bool
    {
        return BglEnrollment::remove(null, $playthroughId, $npcFormId, $npcPlugin,
            BglEnrollment::newestGamets(null, null, $playthroughId) ?? 0);
    }

    /**
     * The roster as the page shows it: each NPC with its newest position and where it is now. An NPC seen loaded (near
     * the player) is where it was seen; otherwise a daily routine entry of NpcTaskManager that is running at the game's
     * current minute and names a place wins over the last sample, since the game moves unloaded NPCs rarely. An enrolled
     * NPC also lists its newest inner-life entries (BglInnerLife), the player's letters to it (BglLetters), its meetings
     * (BglEncounters; `with` null is the player) and its drive mode's activity, purse and newest trip (BglDrive, BglEconomy) as
     * the playthrough's newest load sees them; every NPC has its `rules`.
     *
     * Without $lifeEntries (the in-game map) `life`, `player_letters` and `encounters` stay empty.
     *
     * @return array{playthrough_id: string, gamets: ?int, enrolled: int, max: int, npcs: list<array<string, mixed>>}
     */
    public static function overview(string $playthroughId, bool $withRemoved, bool $lifeEntries = true): array
    {
        $gamets = BglEnrollment::newestGamets(null, null, $playthroughId);
        $day = (int) round(NpcTaskActions::GAMETS_PER_HOUR * 24);
        $minute = $gamets === null ? null : intdiv(($gamets % $day) * 1440, $day);
        $load = BglLife::load(null, null, $playthroughId);
        $journal = new AdventureJournal();
        $rules = BglDrive::rules(null, $playthroughId);
        $lastRuns = $load !== null ? BglLife::lastRuns(null, $playthroughId, $load) : [];
        $pendingRuns = array_fill_keys(BglLife::waitingRunRequests(null, $playthroughId), true);
        $inceptions = BglInception::pendingByPlaythrough($playthroughId);
        $npcs = [];
        foreach (BglEnrollment::roster(null, $playthroughId, $withRemoved, self::MAX_LISTED) as $row) {
            $seen = $row['seen_at'] === null ? null : [
                'at' => (string) $row['seen_at'],
                'gamets' => (int) $row['seen_gamets'],
                'loaded' => self::flag($row['loaded']),
                'interior' => self::flag($row['interior']),
                'dead' => self::flag($row['dead']),
                'x' => (float) $row['x'], 'y' => (float) $row['y'], 'z' => (float) $row['z'],
                'cell' => self::form($row, 'cell'),
                'worldspace' => self::form($row, 'worldspace'),
                'location' => self::form($row, 'location'),
            ];
            $formId = (string) $row['npc_form_id'];
            $routine = $minute === null ? null : self::runningRoutine($playthroughId, $formId,
                (string) $row['npc_plugin'], $minute);
            $rule = BglDrive::ruleOf($rules, $formId);
            $live = $load !== null && $row['state'] === 'enrolled';
            $entries = $lifeEntries && $live;
            $lastRun = $lastRuns[$formId] ?? null;
            $npcs[] = [
                'form_id' => $formId,
                'plugin' => (string) $row['npc_plugin'],
                'name' => (string) $row['npc_name'],
                'state' => (string) $row['state'],
                'reason' => (string) $row['reason'],
                'track_misses' => (int) $row['track_misses'],
                'seen' => $seen,
                'routine' => $routine,
                'last_run' => $lastRun === null ? null : [
                    'status' => $lastRun['status'],
                    'error' => $lastRun['error'] ?? null,
                    'manual' => $lastRun['manual'],
                    'date' => $journal->dateTimeOf($lastRun['gamets']) ?? '',
                ],
                'run_pending' => isset($pendingRuns[$formId]),
                'inception' => $inceptions[$formId] ?? null,
                'life' => !$entries ? [] : self::life($playthroughId, $formId,
                    $load, $journal),
                'player_letters' => !$entries ? [] : array_map(static fn (array $letter): array => [
                    'id' => $letter['id'], 'date' => $journal->dateTimeOf($letter['gamets']),
                    'state' => BglLetters::sentStatus($letter['postage'], $letter['read'], $load['gamets'] >= $letter['arrives_gamets']),
                    'text' => mb_substr($letter['body'], 0, self::LIFE_TEXT, 'UTF-8'),
                ], BglLife::playerLetters(null, $playthroughId, $formId, $load, self::LIFE_LISTED)),
                'encounters' => !$entries ? [] : array_map(static fn (array $met): array => [
                    'with' => $met['with_form_id'] === null ? null : $met['with'], 'date' => $journal->dateTimeOf($met['gamets']),
                    'place' => $met['place_name'], 'conversation' => $met['conversation'], 'summary' => $met['summary'],
                    'lines' => $met['lines'],
                ], BglEncounter::forNpc(null, $playthroughId, $formId, $load, 0, self::LIFE_LISTED)),
                'rules' => $rule,
            ] + self::drive($playthroughId, $formId, $rule, $live ? $load : null, $journal) + [
                'where' => match (true) {
                    $seen !== null && $seen['loaded'] => 'seen',
                    $routine !== null => 'routine',
                    $seen !== null => 'last_seen',
                    default => 'unknown',
                },
            ];
        }

        return ['playthrough_id' => $playthroughId, 'gamets' => $gamets,
            'enrolled' => BglEnrollment::enrolledCount(null, $playthroughId), 'max' => self::rosterMax(), 'npcs' => $npcs];
    }

    /**
     * The NPC's drive mode and economy for the page (BglDrive, BglEconomy): its newest activity in words, its purse while the
     * economy runs and it has a drive or a shop, and its newest trip of the last game days (`trip`, null without one: the place its story says it went,
     * for the map), as the load sees them.
     *
     * @param array{drive: string, job: string, merchant: string} $rule
     * @param array{session_id: string, generation: int, sequence: int, gamets: int}|null $load
     * @return array{activity: list<array<string, mixed>>, purse: ?array{caps: int, goods: array<string, int>}, trip: ?array<string, mixed>}
     */
    private static function drive(string $playthroughId, string $npcFormId, array $rule, ?array $load, AdventureJournal $journal): array
    {
        if ($load === null) {
            return ['activity' => [], 'purse' => null, 'trip' => null];
        }
        $trip = BglActivity::lastTrip(null, $playthroughId, $npcFormId, $load, $load['gamets'] - 3 * BglInnerLife::GAMETS_PER_DAY);
        $purse = BglEconomy::enabled() && ($rule['drive'] !== 'none' || $rule['merchant'] !== 'none')
            ? BglEconomy::purse($playthroughId, $npcFormId, $rule, $load) : null;

        return [
            'activity' => array_map(static fn (array $row): array => ['action' => $row['action'], 'status' => $row['status'],
                'date' => $journal->dateTimeOf($row['gamets']), 'place' => $row['place_name'], 'text' => BglDrive::describe($row)],
                BglActivity::recent(null, $playthroughId, $npcFormId, $load, 0, self::LIFE_LISTED)),
            'purse' => $purse === null ? null : ['caps' => $purse['caps'], 'goods' => $purse['goods']],
            'trip' => $trip === null ? null : ['place' => $trip['place_name'], 'with' => $trip['other_name'],
                'date' => $journal->dateTimeOf($trip['gamets']), 'gamets' => $trip['gamets']],
        ];
    }

    /**
     * The NPC's newest inner-life entries for the page; a letter also has its courier state (`read`, `delivered` or
     * `stored`).
     *
     * @param array{session_id: string, generation: int, sequence: int} $load
     * @return list<array<string, mixed>>
     */
    private static function life(string $playthroughId, string $npcFormId, array $load, AdventureJournal $journal): array
    {
        $entries = BglLife::entries(null, $playthroughId, $npcFormId, $load, ['thought', 'diary', 'letter'], self::LIFE_LISTED);
        $letters = array_column(array_filter($entries, static fn (array $entry): bool => $entry['kind'] === 'letter'), 'id');
        $states = BglLife::deliveryStates(null, $playthroughId, $load, $letters);

        return array_map(static fn (array $entry): array => [
            'kind' => $entry['kind'], 'title' => $entry['title'], 'date' => $journal->dateTimeOf($entry['gamets']),
            'place' => $entry['location_name'], 'text' => mb_substr($entry['body'], 0, self::LIFE_TEXT, 'UTF-8'),
        ] + ($entry['kind'] === 'letter' ? ['delivery' => $states[$entry['id']] ?? 'stored'] : []), $entries);
    }

    /** The NPC's daily routine entry (sleep or work, never a one-time meeting) with a place running at this minute, or null. */
    public static function runningRoutine(string $playthroughId, string $npcFormId, string $npcPlugin, int $minute): ?array
    {
        foreach (NpcSchedule::forNpc(null, $playthroughId, $npcFormId, $npcPlugin) as $entry) {
            if ($entry['activity'] === NpcSchedule::MEET) {
                continue;
            }
            $start = $entry['start_minute'];
            $end = $entry['end_minute'];
            $running = $start < $end ? $minute >= $start && $minute < $end : $minute >= $start || $minute < $end;
            if ($running && $entry['place'] !== null) {
                return ['activity' => $entry['activity'], 'place' => $entry['place']];
            }
        }

        return null;
    }

    /** @return array{form_id: string, plugin: string, name: ?string}|null */
    private static function form(array $row, string $prefix): ?array
    {
        return $row["{$prefix}_form_id"] === null ? null : ['form_id' => (string) $row["{$prefix}_form_id"],
            'plugin' => (string) $row["{$prefix}_plugin"], 'name' => $row["{$prefix}_name"]];
    }

    /** A boolean column as either PostgreSQL driver returns it. */
    private static function flag(mixed $value): bool
    {
        return $value === true || $value === 't' || $value === 1 || $value === '1';
    }

    /** One effective global setting, or null when settings cannot be read. */
    public static function setting(string $key): mixed
    {
        try {
            return ConfigManager::shared()->effective($key);
        } catch (\Throwable) {
            return null; // Unreadable settings leave Background Life off.
        }
    }

    /** An integer setting kept within $min..$max; $default when it is not a number. */
    public static function bounded(string $key, int $default, int $min, int $max): int
    {
        $value = self::setting($key);

        return max($min, min($max, is_int($value) ? $value : (is_numeric($value) ? (int) $value : $default)));
    }
}
