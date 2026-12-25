<?php

/**
 * Drive mode of Background Life (CHIM 4 parity: chevo's bgl.control = drive and BglDrive, for Fallout 4): the player gives a
 * roster NPC a drive on the Background Life page, what it does with its days (work, trade, socialize, travel or rest; `none`
 * keeps it observed only). While BGL_DRIVE is on, each inner-life run of a driven NPC may also answer one action: a work
 * shift, a sale or purchase (BglEconomy, with BGL_ECONOMY), a trip, a visit to another roster NPC, or a rest. The action rides
 * the run's one model call; the server checks it and stores it as core_bgl_activity with the run, done or refused.
 *
 * A trip is the NPC's own story: it is told in its prompts and on the page, and the game's position reads still say where its
 * body is. Only with BGL_AUTO_DRIVE does the game also move an automatically added NPC there (BglTravel). A visit, and a deal with an enrolled merchant, becomes
 * a meeting of the two (core_bgl_encounter) that BglConversation may write. The NPC's P17 routine steers its days: a work
 * shift happens only inside its work window. With NPC_ROUTINES_BACKGROUND on, it may also change that routine
 * (`plan`). Nothing in this class changes the game or the save. Rules: README.md.
 */
declare(strict_types=1);

namespace Synth\Managers\BglManager;

use Synth\Core\DbManager\Dao\BglLifeDao;
use Synth\Core\Entities\System\BglActivity;
use Synth\Core\Entities\System\BglEncounter;
use Synth\Core\Entities\System\BglEnrollment;
use Synth\Core\Entities\System\NpcPlace;
use Synth\Core\Entities\System\NpcSchedule;
use Synth\Core\Entities\System\NpcTask;
use Synth\Managers\ContextManager\AdventureJournal;
use Synth\Managers\NpcTaskManager\NpcSchedules;
use Synth\Managers\NpcTaskManager\NpcTaskActions;
use Synth\Managers\WorldKnowledgeManager\GameplayLearning;

final class BglDrive
{
    public const DRIVES = ['none', 'work', 'trade', 'socialize', 'travel', 'rest'];
    // The drive of a roster NPC without its own rules while the NPC Defaults control is Drive (CHIM 4's bgl.control); never
    // stored, so the page cannot set it.
    public const DEFAULT_DRIVE = 'any';
    public const ACTIONS = ['work', 'sell', 'buy', 'travel', 'socialize', 'rest', 'plan'];
    public const DRIVE_TEXT = ['work' => 'working at their job', 'trade' => 'trading: buying, selling and making a profit',
        'socialize' => 'seeing the people they know', 'travel' => 'travelling the Commonwealth', 'rest' => 'resting and keeping to themselves',
        self::DEFAULT_DRIVE => 'living their own life: working, trading, seeing people, travelling or resting as they see fit'];
    public const MAX_REASON = 200;
    // Game hours before a visit or deal between the same two is a new meeting.
    public const MEETING_GAP_HOURS = 4;
    // Two exterior places at most one Commonwealth cell apart are next to each other (isPlayerClose).
    public const CLOSE_RADIUS = 4096.0;
    // Player letters from the last week can still name travel destinations for this NPC.
    public const LETTER_DESTINATION_HOURS = 168;
    // What one run is told about: places it could go, people it could visit, and its own activity of the last game days.
    private const PLACES_LISTED = 12;
    private const PEOPLE_LISTED = 10;
    private const OWN_PLACES = 8;
    private const ACTIVITY_SHOWN = 4;
    private const ACTIVITY_DAYS = 3;
    // The pace summary: the NPC's own done choices of the last PACE_SLOTS inner-life slots (at most PACE_ROWS rows), and how
    // many work or travel choices in a row, with no rest and no slot without a record between them, make it rather rest.
    private const PACE_SLOTS = 6;
    private const PACE_ROWS = 12;
    private const REST_AFTER = 3;
    // The done choices searched for the NPC's last rest (tired()).
    private const REST_ROWS = 40;

    /** Whether driven NPCs act: BGL_DRIVE (off by default) with the inner life on. */
    public static function enabled(): bool
    {
        return BglInnerLife::enabled() && BglRoster::setting('BGL_DRIVE') === true;
    }

    /**
     * The rules that apply to one roster NPC: its own row from the Background Life page, else the NPC Defaults (BGL_NPC_CONTROL
     * Drive gives DEFAULT_DRIVE; BGL_NPC_JOB gives the job; no shop).
     *
     * @param array<string, array{drive: string, job: string, merchant: string}> $rules rules()
     * @return array{drive: string, job: string, merchant: string}
     */
    public static function ruleOf(array $rules, string $npcFormId): array
    {
        return $rules[$npcFormId] ?? ['drive' => BglRoster::setting('BGL_NPC_CONTROL') === 'drive' ? self::DEFAULT_DRIVE : 'none',
            'job' => isset(BglEconomy::JOBS[BglRoster::setting('BGL_NPC_JOB')]) ? BglRoster::setting('BGL_NPC_JOB') : 'none', 'merchant' => 'none'];
    }

    /**
     * Every rule that applies in a playthrough: the rows of the Background Life page, and DEFAULT_DRIVE for the NPCs without
     * one that SYNTH may move (BglTravel::movable).
     *
     * @return array<string, array{drive: string, job: string, merchant: string}>
     */
    public static function rules(?object $db, string $playthroughId): array
    {
        $rules = BglActivity::rules($db, $playthroughId);
        foreach (self::enabled() ? BglTravel::movable($db, $playthroughId) : [] as $formId) {
            $rules[$formId] ??= ['drive' => self::DEFAULT_DRIVE] + self::ruleOf([], $formId);
        }

        return $rules;
    }

    /** Where an NPC calls home: the place of its own sleep routine, else BGL_NPC_HOME (fuzzy-matched against known places); '' without one. */
    public static function home(?object $db, string $playthroughId, string $npcFormId, string $npcPlugin): string
    {
        foreach (NpcSchedule::forNpc($db, $playthroughId, $npcFormId, $npcPlugin) as $entry) {
            if ($entry['activity'] === 'sleep' && $entry['place'] !== null) {
                return $entry['place']['name'];
            }
        }
        $configured = mb_substr(trim((string) preg_replace('/\s+/u', ' ', (string) BglRoster::setting('BGL_NPC_HOME'))), 0, 128, 'UTF-8');
        if ($configured === '') {
            return '';
        }
        try {
            $known = BglLifeDao::current($db)->knownLocationNames($playthroughId);
            $matched = $known === [] ? null : PlaceNameMatcher::best($configured, $known);
            if ($matched !== null) {
                return $known[$matched['key']];
            }
        } catch (\Throwable) {
            // Keep the configured home text when the catalog is unavailable.
        }

        return $configured;
    }

    /**
     * Says whether the player is so close to an NPC that mailing a letter makes no sense:
     * in the same place, in a nested place (location ancestry), or within CLOSE_RADIUS exterior units.
     * Being in the same broad worldspace (e.g., Commonwealth) is not close. False when either place is unknown.
     *
     * @param array{session_id?: string, generation?: int, sequence?: int, gamets?: int, location?: string} $load
     * @param array<string, mixed> $npc
     * @param array{location?: string, cell?: string, worldspace?: string, interior?: bool, ancestry?: list<string>, x?: float|int, y?: float|int}|null $playerPlace
     */
    public static function isPlayerClose(string $playthroughId, array $load, array $npc, ?array $playerPlace = null): bool
    {
        $npcLocation = trim((string) ($npc['location_name'] ?? ''));
        $npcCell = trim((string) ($npc['cell_name'] ?? ''));
        $npcWorldspace = trim((string) ($npc['worldspace_name'] ?? ''));
        $npcInterior = ($npc['interior'] ?? false) === true || ($npc['interior'] ?? '') === 't';
        if ($playerPlace === null) {
            try {
                if (isset($load['session_id'], $load['generation'], $load['sequence'])) {
                    $playerPlace = BglLifeDao::current(null)->playerContextPlace($playthroughId, $load);
                }
            } catch (\Throwable) {
                $playerPlace = null;
            }
            if ($playerPlace === null && isset($load['location']) && trim((string) $load['location']) !== '') {
                $playerPlace = ['location' => trim((string) $load['location']), 'cell' => '', 'worldspace' => '', 'interior' => false, 'ancestry' => []];
            }
        }
        if ($playerPlace === null) {
            return false;
        }
        $playerLoc = trim((string) ($playerPlace['location'] ?? ''));
        $playerCell = trim((string) ($playerPlace['cell'] ?? ''));
        $playerWorldspace = trim((string) ($playerPlace['worldspace'] ?? ''));
        $playerInterior = ($playerPlace['interior'] ?? false) === true;
        $worldspaces = array_values(array_filter([
            mb_strtolower($npcWorldspace, 'UTF-8'),
            mb_strtolower($playerWorldspace, 'UTF-8'),
            'commonwealth',
            'far harbor',
            'nuka-world',
        ], static fn (string $v): bool => $v !== ''));
        $isRegionRoot = static fn (string $name): bool => $name === '' || in_array(mb_strtolower($name, 'UTF-8'), $worldspaces, true);

        $npcPlaces = array_values(array_filter([$npcLocation, $npcCell], static fn (string $v): bool => !$isRegionRoot($v)));
        $playerPlaces = array_values(array_filter(array_merge([$playerLoc, $playerCell], (array) ($playerPlace['ancestry'] ?? [])),
            static fn (string $v): bool => is_string($v) && !$isRegionRoot(trim($v))));
        foreach ($npcPlaces as $np) {
            foreach ($playerPlaces as $pp) {
                if (strcasecmp($np, $pp) === 0) {
                    return true;
                }
            }
        }

        if (!$npcInterior && !$playerInterior
            && is_numeric($npc['x'] ?? null) && is_numeric($npc['y'] ?? null)
            && is_numeric($playerPlace['x'] ?? null) && is_numeric($playerPlace['y'] ?? null)) {
            if ($npcWorldspace === '' || $playerWorldspace === '' || strcasecmp($npcWorldspace, $playerWorldspace) === 0) {
                $dx = (float) $npc['x'] - (float) $playerPlace['x'];
                $dy = (float) $npc['y'] - (float) $playerPlace['y'];

                return hypot($dx, $dy) <= self::CLOSE_RADIUS;
            }
        }

        return false;
    }

    /**
     * Converts a `too_tired` refusal into a done `rest` activity at the NPC's current place so an exhausted NPC sleeps
     * instead of retrying a refused journey on every run. Returns null for any other activity.
     *
     * @param array<string, mixed> $activity
     * @return array<string, mixed>|null
     */
    public static function sleepFallback(array $activity, string $placeName): ?array
    {
        if (($activity['status'] ?? null) !== 'refused' || ($activity['refusal'] ?? null) !== 'too_tired') {
            return null;
        }

        return self::activity(['name' => 'rest', 'reason' => 'too tired to set out'], 'done', null, $placeName);
    }

    /**
     * Records a private `bgl.travel` context event (`departed`, `arrived`, or `gave_up`) visible only to the travelling NPC.
     *
     * @param array{session_id: string, generation: int, sequence: int, gamets: int} $load
     * @param array<string, mixed> $activity
     */
    public static function recordTravel(string $playthroughId, array $load, string $npcName, array $activity, ?int $runId = null,
        string $phase = 'departed'): bool
    {
        if (($activity['action'] ?? null) !== 'travel' || ($activity['status'] ?? null) !== 'done') {
            return false;
        }
        $place = trim((string) ($activity['place_name'] ?? ''));
        $with = isset($activity['other_name']) && is_string($activity['other_name']) ? trim($activity['other_name']) : '';
        $reason = isset($activity['reason']) && is_string($activity['reason']) ? trim($activity['reason']) : '';
        $sentence = match ($phase) {
            'arrived' => "{$npcName} arrived at " . ($place !== '' ? $place : 'their destination')
                . ($with !== '' ? " to find {$with}" : '') . '.',
            'gave_up' => "{$npcName} gave up on travelling to " . ($place !== '' ? $place : 'their destination') . '.',
            default => "{$npcName} set out for " . ($place !== '' ? $place : 'another place')
                . ($with !== '' ? " to find {$with}" : '') . ($reason !== '' ? " ({$reason})" : '') . '.',
        };
        $metadata = ['phase' => $phase, 'place' => $place, 'npc_name' => $npcName];
        if ($runId !== null) {
            $metadata['run_id'] = $runId;
        }
        if ($with !== '') {
            $metadata['find'] = $with;
        }
        $dedupe = $runId !== null ? ['run_id' => $runId, 'phase' => $phase] : [];

        return BglLifeDao::current(null)->recordBglContextEvent(
            $playthroughId,
            $load,
            'bgl.travel',
            $sentence,
            [$npcName],
            $place,
            $metadata,
            $dedupe
        );
    }

    /**
     * Whether a driven NPC has been awake for BGL_MAX_AWAKE_HOURS game hours (0, the default: no limit), counted from its last
     * rest or the end of its sleep hours, whichever is newer; from its oldest choice when it has neither.
     *
     * @param array{session_id: string, generation: int, sequence: int, gamets: int} $load
     */
    private static function tired(string $playthroughId, string $npcFormId, string $npcPlugin, array $load): bool
    {
        $hours = BglRoster::bounded('BGL_MAX_AWAKE_HOURS', 0, 0, 72);
        $done = $hours === 0 ? [] : BglActivity::ownDone(null, $playthroughId, $npcFormId, $load, 0, self::REST_ROWS);
        if ($done === []) {
            return false;
        }
        $rests = array_filter($done, static fn (array $row): bool => $row['action'] === 'rest');
        $woke = $rests === [] ? null : max(array_column($rests, 'gamets'));
        $minute = intdiv(($load['gamets'] % BglInnerLife::GAMETS_PER_DAY) * 1440, BglInnerLife::GAMETS_PER_DAY);
        foreach (NpcSchedule::forNpc(null, $playthroughId, $npcFormId, $npcPlugin) as $entry) {
            if ($entry['activity'] === 'sleep') {
                $start = $entry['start_minute'];
                $end = $entry['end_minute'];
                $asleep = $start < $end ? $minute >= $start && $minute < $end : $minute >= $start || $minute < $end;
                $woke = max($woke ?? 0, $load['gamets'] - ($asleep ? 0
                    : intdiv((($minute - $end + 1440) % 1440) * BglInnerLife::GAMETS_PER_DAY, 1440)));
            }
        }

        return $load['gamets'] - ($woke ?? min(array_column($done, 'gamets'))) >= BglEconomy::hours($hours);
    }

    /** The lists a rule takes its words from. @return array{drive: list<string>, job: list<string>, merchant: list<string>} */
    public static function choices(): array
    {
        return ['drive' => self::DRIVES, 'job' => ['none', ...array_keys(BglEconomy::JOBS)],
            'merchant' => ['none', ...array_keys(BglEconomy::MERCHANTS)]];
    }

    /**
     * The player's rules for one roster NPC: `set`, `not_on_roster` or `bad_rule` (a word not on its list).
     */
    public static function setRule(string $playthroughId, string $npcFormId, string $drive, string $job, string $merchant): string
    {
        $choices = self::choices();
        if (!in_array($drive, $choices['drive'], true) || !in_array($job, $choices['job'], true)
            || !in_array($merchant, $choices['merchant'], true)) {
            return 'bad_rule';
        }
        $enrolled = array_filter(BglEnrollment::roster(null, $playthroughId, false, BglRoster::MAX_LISTED),
            static fn (array $row): bool => $row['npc_form_id'] === $npcFormId);
        if ($enrolled === []) {
            return 'not_on_roster';
        }
        BglActivity::setRule(null, $playthroughId, $npcFormId, $drive, $job, $merchant);

        return 'set';
    }

    /**
     * What one run of a driven NPC may do and is told: its rule, the actions offered, the places, people and merchants it may
     * name, its purse, and the prompt texts. Null when drive mode is off or the NPC has no drive.
     *
     * @param array{session_id: string, generation: int, sequence: int, gamets: int, player: string} $load
     * @param array<string, mixed> $npc a row of BglLife::due()
     * @param array{name: string, text: string} $place
     * @return array<string, mixed>|null
     */
    public static function offer(string $playthroughId, array $load, array $npc, array $place, string $schedule = 'standard'): ?array
    {
        $formId = (string) $npc['npc_form_id'];
        $name = (string) $npc['npc_name'];
        $rules = self::rules(null, $playthroughId);
        $rule = self::ruleOf($rules, $formId);
        if (!self::enabled() || $rule['drive'] === 'none') {
            return null;
        }
        $people = [];
        $places = [];
        $plugin = $npc['npc_plugin'] ?? null;
        if (!is_string($plugin) || trim($plugin) === '') {
            return null;
        }
        $home = self::home(null, $playthroughId, $formId, $plugin);
        if ($home !== '') {
            $places[] = $home;
        }
        $remembered = array_column(NpcPlace::forNpc(null, $playthroughId, $formId, self::OWN_PLACES, $plugin), 'name');
        array_push($places, ...$remembered);
        // Destinations named in open tasks or player letters from the last 168 game hours (fuzzy-matched against known places).
        try {
            $knownPlaces = BglLifeDao::current(null)->knownLocationNames($playthroughId);
            if ($knownPlaces !== []) {
                $texts = BglLifeDao::current(null)->recentPlayerLetterTexts(
                    $playthroughId,
                    $formId,
                    $load,
                    max(0, $load['gamets'] - BglEconomy::hours(self::LETTER_DESTINATION_HOURS))
                );
                foreach (NpcTask::open(null, $playthroughId, $formId, $plugin, $load['gamets'], NpcTaskActions::MAX_OPEN_TASKS) as $task) {
                    if (is_string($task['text'] ?? null) && trim($task['text']) !== '') {
                        $texts[] = $task['text'];
                    }
                }
                foreach ($texts as $text) {
                    foreach (array_keys(PlaceNameMatcher::mentioned($text, $knownPlaces)) as $mentionedPlace) {
                        $places[] = $mentionedPlace;
                    }
                }
            }
        } catch (\Throwable) {
            // Optional destination hints never block a run.
        }
        foreach (BglEnrollment::roster(null, $playthroughId, false, BglRoster::MAX_LISTED) as $row) {
            $where = trim((string) ($row['location_name'] ?? '')) ?: trim((string) ($row['cell_name'] ?? ''));
            if ($row['npc_form_id'] === $formId || $row['dead'] === true || $row['dead'] === 't' || count($people) >= self::PEOPLE_LISTED) {
                continue;
            }
            $people[] = ['form_id' => (string) $row['npc_form_id'], 'name' => (string) $row['npc_name'], 'place' => $where];
            if ($where !== '') {
                $places[] = $where;
            }
        }
        // Daily schedule offers movement/rest drive actions while keeping trading standard-only.
        $economy = $schedule !== 'daily' && BglEconomy::enabled();
        $merchants = $economy ? BglEconomy::merchants($playthroughId, $rules, $load, $formId, $place['name']) : [];
        foreach ($merchants as $merchant) {
            if ($merchant['place'] !== '') {
                $places[] = $merchant['place'];
            }
        }
        $seen = [mb_strtolower($place['name'], 'UTF-8') => true];
        $places = array_slice(array_values(array_filter($places, static function (string $candidate) use (&$seen): bool {
            $key = mb_strtolower($candidate, 'UTF-8');
            if (isset($seen[$key])) {
                return false;
            }

            return $seen[$key] = true;
        })), 0, self::PLACES_LISTED);
        $purse = $economy ? BglEconomy::purse($playthroughId, $formId, $rule, $load) : null;
        $actions = array_values(array_filter([
            $economy && $rule['job'] !== 'none' ? 'work' : null,
            $economy && $purse['goods'] !== [] ? 'sell' : null,
            $economy && $merchants !== [] ? 'buy' : null,
            $places !== [] ? 'travel' : null,
            $people !== [] ? 'socialize' : null,
            'rest',
            BglRoster::setting('NPC_ROUTINES_BACKGROUND') === true ? 'plan' : null,
        ]));
        $tired = self::tired($playthroughId, $formId, $plugin, $load);
        if ($tired) {
            // Too long awake: it goes home or rests, nothing else.
            $places = array_values(array_filter($places, static fn (string $candidate): bool => $home !== ''
                && mb_strtolower($candidate, 'UTF-8') === mb_strtolower($home, 'UTF-8')));
            $actions = $places !== [] ? ['travel', 'rest'] : ['rest'];
        }

        $journal = new AdventureJournal();
        $data = "What {$name} does with their days: " . self::DRIVE_TEXT[$rule['drive']] . ".\n";
        $routine = BglEconomy::routineText($playthroughId, $formId, $plugin);
        if ($routine !== null) {
            $data .= "{$name}'s daily routine: {$routine}.\n";
        }
        if ($home !== '') {
            $data .= "Home: {$home}.\n";
        }
        if ($tired) {
            $data .= "{$name} is too tired for a new journey now: travel and visiting others are refused until {$name} has rested, so answer rest"
                . ($places !== [] ? ' or go home' : '') . ".\n";
        }
        if ($purse !== null) {
            $data .= 'Job: ' . ($rule['job'] === 'none' ? 'none' : $rule['job']) . '. Caps: ' . $purse['caps'] . '. Carries: '
                . BglEconomy::packText($purse['goods']) . ".\n";
            if ($rule['merchant'] !== 'none') {
                $data .= "{$name} keeps a {$rule['merchant']} shop.\n";
            }
        }
        if ($merchants !== []) {
            $purseGoods = $purse['goods'] ?? [];
            $data .= "Merchants {$name} knows of:\n" . implode("\n", array_map(static fn (array $merchant): string => '- '
                . $merchant['name'] . ' (' . $merchant['kind'] . ($merchant['place'] === '' ? '' : ', at ' . $merchant['place'])
                . ($merchant['here'] ? ', here' : '') . '): sells ' . implode(', ', array_map(static fn (string $goods): string => $goods
                    . ' ' . BglEconomy::buyPrice($goods) . ' caps each', $merchant['goods'])) . '; has ' . $merchant['caps'] . ' caps to buy with'
                . BglEconomy::merchantPromptSuffix($name, $merchant, $purseGoods),
                $merchants)) . "\n";
            $data .= BglTracker::knownStock($playthroughId, $load, $merchants);
        }
        if ($places !== []) {
            $data .= "Places {$name} could go: " . implode('; ', $places) . ".\n";
        }
        if ($people !== [] && !$tired) {
            $data .= "People {$name} could visit:\n" . implode("\n", array_map(static fn (array $person): string => '- ' . $person['name']
                . ($person['place'] === '' ? '' : ' (last at ' . $person['place'] . ')'), $people)) . "\n";
        }
        $done = [];
        foreach (array_reverse(BglActivity::recent(null, $playthroughId, $formId, $load,
            $load['gamets'] - self::ACTIVITY_DAYS * BglInnerLife::GAMETS_PER_DAY, self::ACTIVITY_SHOWN)) as $row) {
            $done[] = '- (' . ($journal->dateTimeOf($row['gamets']) ?? '?') . ') ' . self::describe($row, $load['player']);
        }
        if ($done !== []) {
            $data .= "What {$name} did lately, oldest first:\n" . implode("\n", $done) . "\n";
        }
        $period = BglEconomy::hours(BglInnerLife::periodHours());
        $pace = self::pace(BglActivity::ownDone(null, $playthroughId, $formId, $load,
            (intdiv($load['gamets'], $period) - self::PACE_SLOTS) * $period, self::PACE_ROWS), $load['gamets'], $period);
        if ($pace['counts'] !== []) {
            $data .= "{$name}'s own recorded choices of the last " . self::PACE_SLOTS * BglInnerLife::periodHours()
                . ' game hours (one per run; how long each lasted is not known): ' . implode(', ', array_map(
                    static fn (string $action, int $count): string => "{$action} {$count}", array_keys($pace['counts']),
                    $pace['counts'])) . ".\n";
            if ($pace['gaps'] > 0) {
                $data .= "Runs with nothing recorded: {$pace['gaps']}; what {$name} did then is not known.\n";
            }
            if ($pace['rest']) {
                $data .= "{$name} worked or travelled in each of their last {$pace['streak']} recorded runs without resting; they "
                    . "would rather rest now unless something presses.\n";
            }
        }

        $goods = implode('|', array_keys(BglEconomy::GOODS));
        $system = "- action (optional): the one thing {$name} does next, as an object with \"name\" and a short \"reason\" (at most "
            . self::MAX_REASON . " characters). Choose what fits what {$name} does with their days; leave it out to carry on as "
            . "before. Prices are set by the world, never by you. One of:\n"
            . implode("\n", array_filter([
                in_array('work', $actions, true) ? '  {"name": "work"}: a shift at their job' : null,
                in_array('sell', $actions, true) ? "  {\"name\": \"sell\", \"goods\": \"{$goods}\", \"count\": 1 to " . BglEconomy::MAX_COUNT
                    . ', "with": a merchant\'s name, or leave "with" out to sell at the local market}: sell what they carry' : null,
                in_array('buy', $actions, true) ? "  {\"name\": \"buy\", \"goods\": \"{$goods}\", \"count\": 1 to " . BglEconomy::MAX_COUNT
                    . ', "with": a merchant\'s name}: buy from a merchant who sells it' : null,
                in_array('travel', $actions, true) ? '  {"name": "travel", "place": one of the places listed}: go there' : null,
                in_array('socialize', $actions, true) ? '  {"name": "socialize", "with": one of the people listed}: go and see them' : null,
                '  {"name": "rest"}: rest where they are' . ($pace['rest'] ? ' (what they would rather do now)' : ''),
                !in_array('plan', $actions, true) ? null : '  {"name": "plan", "activity": "sleep"' . ($remembered === [] ? '' : ' or "work"')
                    . ', "from_hour": 0 to 23, "to_hour": 0 to 23' . ($remembered === [] ? '' : ', "place": one of '
                        . implode('; ', $remembered)) . '}: change when they do that each day; only when their routine no longer fits',
            ])) . "\n";

        return ['npc_name' => $name, 'npc_plugin' => $plugin, 'rule' => $rule, 'tired' => $tired, 'actions' => $actions, 'places' => $places,
            'people' => $people, 'merchants' => $merchants, 'data' => $data, 'system' => $system, 'pace' => $pace];
    }

    /**
     * A driven NPC's recent pace from its own done choices (BglActivity::ownDone, any order): the choices per action, counted
     * once per inner-life slot so repeated timestamps count once; the slots without a record between its oldest choice and the
     * run being asked for (`gaps`, left unknown); the work or travel choices in a row before that run (`streak`), broken by a
     * rest, by a slot with no work or travel, or by any slot without a record; and whether it would rather rest (`rest`, from REST_AFTER in a row). A choice is not
     * a duration: nothing here says how long an NPC worked, travelled or slept.
     *
     * @param list<array{action: string, gamets: int}> $rows
     * @return array{counts: array<string, int>, gaps: int, streak: int, rest: bool}
     */
    public static function pace(array $rows, int $now, int $period): array
    {
        $period = max(1, $period);
        $slots = [];
        foreach ($rows as $row) {
            if ($row['gamets'] <= $now && in_array($row['action'], self::ACTIONS, true)) {
                $slots[intdiv($row['gamets'], $period)][$row['action']] = true;
            }
        }
        krsort($slots);
        $counts = [];
        $gaps = 0;
        $streak = 0;
        $running = true;
        // The run being asked for is in the slot of $now; a choice of the slot right before it is the last run's.
        $next = intdiv($now, $period);
        foreach ($slots as $slot => $actions) {
            foreach (array_keys($actions) as $action) {
                $counts[$action] = ($counts[$action] ?? 0) + 1;
            }
            $missing = max(0, $next - $slot - 1);
            $gaps += $missing;
            $running = $running && $missing === 0 && !isset($actions['rest'])
                && (isset($actions['work']) || isset($actions['travel']));
            if ($running) {
                $streak++;
            }
            $next = $slot;
        }
        ksort($counts);

        return ['counts' => $counts, 'gaps' => $gaps, 'streak' => $streak, 'rest' => $streak >= self::REST_AFTER];
    }

    /**
     * Where a driven NPC is for its run: the destination of its own trip (travel or visit) of the last inner-life period, while
     * drive mode is on, else $place. The game's position reads go on saying where its body is.
     *
     * @param array{session_id: string, generation: int, sequence: int, gamets: int} $load
     * @param array{name: string, text: string} $place
     * @return array{name: string, text: string}
     */
    public static function tripPlace(string $playthroughId, string $npcFormId, array $load, array $place): array
    {
        if (!self::enabled()) {
            return $place;
        }
        $trip = BglActivity::lastTrip(null, $playthroughId, $npcFormId, $load,
            $load['gamets'] - BglEconomy::hours(BglInnerLife::periodHours()));

        return $trip === null || $trip['place_name'] === '' ? $place
            : ['name' => $trip['place_name'], 'text' => $trip['place_name'] . ' (went there on their own)'];
    }

    /**
     * The action of a run's answer, cut to its known keys; null when the answer has none or names no known action.
     *
     * @return array{name: string, goods: ?string, count: ?int, with: ?string, place: ?string, activity: ?string, from_hour: mixed,
     *     to_hour: mixed, reason: ?string}|null
     */
    public static function parse(string $answer): ?array
    {
        $start = strpos($answer, '{');
        $end = strrpos($answer, '}');
        $data = $start === false || $end === false || $end < $start ? null : json_decode(substr($answer, $start, $end - $start + 1), true);
        $action = is_array($data) && is_array($data['action'] ?? null) ? $data['action'] : null;
        $name = is_string($action['name'] ?? null) ? strtolower(trim($action['name'])) : '';
        if (!in_array($name, self::ACTIONS, true)) {
            return null;
        }
        $text = static fn (mixed $value, int $max): ?string => BglInnerLife::text($value, $max);
        $count = $action['count'] ?? null;

        return ['name' => $name,
            'goods' => is_string($action['goods'] ?? null) ? strtolower(trim($action['goods'])) : null,
            'count' => is_int($count) || (is_string($count) && preg_match('/^[0-9]{1,3}$/D', $count) === 1) ? (int) $count : null,
            'with' => $text($action['with'] ?? $action['from'] ?? $action['to'] ?? null, 128),
            'place' => $text($action['place'] ?? null, 128),
            'activity' => is_string($action['activity'] ?? null) ? strtolower(trim($action['activity'])) : null,
            'from_hour' => $action['from_hour'] ?? null, 'to_hour' => $action['to_hour'] ?? null,
            'reason' => $text($action['reason'] ?? null, self::MAX_REASON)];
    }

    /**
     * Checks a run's action against what the run offered and returns the activity to store, done or refused. Call inside the
     * run's transaction, so the purse it reads is the one the write lands on.
     *
     * @param array{name: string, goods: ?string, count: ?int, with: ?string, place: ?string, activity: ?string, from_hour: mixed,
     *     to_hour: mixed, reason: ?string} $action
     * @param array<string, mixed> $offer as offer() made it
     * @param array{session_id: string, generation: int, sequence: int, gamets: int} $load
     * @param array{name: string, text: string} $place
     * @return array<string, mixed>
     */
    public static function settle(string $playthroughId, string $npcFormId, array $action, array $offer, array $load, array $place): array
    {
        $person = isset($action['with']) ? self::person($offer['people'], $action['with']) : null;
        if (!in_array($action['name'], $offer['actions'], true)) {
            $named = ($action['name'] === 'socialize' || $action['name'] === 'travel') && $person !== null
                ? ['other_form_id' => $person['form_id'], 'other_name' => $person['name']] : [];

            return $named + self::activity($action, 'refused', $offer['tired'] ? 'too_tired' : 'not_offered', $place['name']);
        }
        if ($action['name'] === 'plan') {
            return self::plan($playthroughId, $npcFormId, $action, $offer, $load, $place);
        }
        if (in_array($action['name'], ['work', 'sell', 'buy'], true)) {
            return BglEconomy::settle($playthroughId, $npcFormId, $offer['npc_plugin'], $action, $offer['rule'], $load,
                $place, $offer['merchants']);
        }
        if ($action['name'] === 'rest') {
            return self::activity($action, 'done', null, $place['name']);
        }
        if ($action['name'] === 'socialize') {
            return $person === null ? self::activity($action, 'refused', 'unknown_npc', $place['name'])
                : ['other_form_id' => $person['form_id'], 'other_name' => $person['name']]
                    + self::activity($action, 'done', null, $person['place'] !== '' ? $person['place'] : $place['name']);
        }
        // A listed travel destination wins over a person's name unless a companion was specified.
        $places = [];
        foreach ($offer['places'] as $candidate) {
            $places[mb_strtolower($candidate, 'UTF-8')] = $candidate;
        }
        $target = (string) ($action['place'] ?? $action['with'] ?? '');
        $key = mb_strtolower($target, 'UTF-8');
        if (!isset($action['with']) && !isset($places[$key])) {
            $person = self::person($offer['people'], $target);
        }
        if ($person !== null && $person['place'] !== '') {
            $key = mb_strtolower($person['place'], 'UTF-8');
        }
        if ($key !== '' && isset($places[$key])) {
            return ($person === null ? [] : ['other_form_id' => $person['form_id'], 'other_name' => $person['name']])
                + self::activity($action, 'done', null, $places[$key]);
        }
        if ($target !== '' && $offer['places'] !== []) {
            $fuzzy = PlaceNameMatcher::best($target, $offer['places']);
            if ($fuzzy !== null) {
                return ($person === null ? [] : ['other_form_id' => $person['form_id'], 'other_name' => $person['name']])
                    + self::activity($action, 'done', null, $offer['places'][$fuzzy['key']]);
            }
        }
        $isHere = $key !== '' && ($key === mb_strtolower($place['name'], 'UTF-8')
            || ($place['name'] !== '' && PlaceNameMatcher::score($target, $place['name']) >= PlaceNameMatcher::MIN_SCORE));
        $named = $person === null ? [] : ['other_form_id' => $person['form_id'], 'other_name' => $person['name']];

        return $named + self::activity(
            $action,
            'refused',
            $isHere ? 'already_there' : ($offer['tired'] ? 'too_tired' : 'unknown_place'),
            $place['name']
        );
    }

    /**
     * Writes a run's change to the NPC's own sleep or work hours, under the rules of a plan made while talking (Set_Schedule):
     * a remembered place, no overlap, and no change to the player's own entry while NPC_ROUTINES_CHANGE_YOURS is off.
     *
     * @param array<string, mixed> $action
     * @param array<string, mixed> $offer
     * @param array{session_id: string, generation: int, sequence: int, gamets: int} $load
     * @param array{name: string, text: string} $place
     * @return array<string, mixed>
     */
    private static function plan(string $playthroughId, string $npcFormId, array $action, array $offer, array $load, array $place): array
    {
        $refuse = static fn (string $code): array => self::activity($action, 'refused', $code, $place['name']);
        $activity = (string) $action['activity'];
        if (!in_array($activity, NpcSchedule::ACTIVITIES, true)) {
            return $refuse('bad_activity');
        }
        $entry = NpcTaskActions::scheduleEntry(null, ['playthrough' => $playthroughId, 'form_id' => $npcFormId,
            'plugin' => $offer['npc_plugin'], 'gamets' => $load['gamets']], $activity, $action['from_hour'], $action['to_hour'],
            (string) $action['place'], 'today');
        if (is_string($entry)) {
            return $refuse($entry);
        }
        foreach (NpcSchedule::forNpc(null, $playthroughId, $npcFormId, $offer['npc_plugin']) as $current) {
            if ($current['activity'] !== $activity) {
                continue;
            }
            if ($current['authored'] && !NpcSchedules::mayChangeYours()) {
                return $refuse('your_routine');
            }
            if ($current['start_minute'] === $entry['start'] && $current['end_minute'] === $entry['end']
                && ($current['place']['name'] ?? '') === ($entry['place']['name'] ?? '')) {
                return $refuse('same_plan');
            }
        }
        if (!NpcSchedule::set(null, $playthroughId, $npcFormId, $offer['npc_plugin'], $offer['npc_name'], $activity, $entry['start'],
            $entry['end'], $entry['place'], $overlap)) {
            return $refuse('plan_overlap');
        }
        // The row keeps the hours in its reason, so the page and the NPC's prompts can tell what it planned.
        $hours = 'to ' . $activity . ' ' . NpcSchedules::window($entry['start'], $entry['end']);

        return self::activity(['reason' => mb_substr($hours . ($action['reason'] === null ? '' : '; ' . $action['reason']), 0,
            self::MAX_REASON, 'UTF-8')] + $action, 'done', null, $entry['place']['name'] ?? '');
    }

    /**
     * An activity row with nothing moved; callers add the caps, goods and other person of a done one in front (array union).
     *
     * @param array{name: string, reason: ?string} $action
     * @return array<string, mixed>
     */
    public static function activity(array $action, string $status, ?string $refusal, string $place): array
    {
        return ['action' => $action['name'], 'status' => $status, 'refusal' => $refusal,
            'place_name' => mb_substr($place, 0, 128, 'UTF-8'), 'other_form_id' => null, 'other_name' => null, 'goods' => null,
            'goods_count' => 0, 'caps' => 0, 'reason' => $action['reason'] ?? null];
    }

    /**
     * After a run is stored, outside its transaction: a done visit, or a deal with an enrolled merchant, is a meeting of the two
     * (core_bgl_encounter, once per pair and MEETING_GAP_HOURS game hours), pending a conversation while BGL_CONVERSATIONS is on
     * (BglConversation tells it as a trade talk), and both learn that they met. Returns whether a meeting was stored.
     *
     * @param array{session_id: string, generation: int, sequence: int, gamets: int, player: string} $load
     * @param array<string, mixed> $activity
     */
    public static function meet(string $playthroughId, array $load, string $npcFormId, string $npcName, array $activity): bool
    {
        if ($activity['status'] !== 'done' || $activity['other_form_id'] === null
            || !in_array($activity['action'], ['socialize', 'sell', 'buy'], true)) {
            return false;
        }
        $met = BglEncounter::record(null, $playthroughId, $load, $npcFormId, $npcName, (string) $activity['other_form_id'],
            (string) $activity['other_name'], (string) $activity['place_name'], BglEconomy::hours(self::MEETING_GAP_HOURS),
            BglConversation::enabled(), BglEconomy::dayStart($load['gamets']), BglConversation::perDay());
        if ($met !== null) {
            GameplayLearning::metInBackground(null, $playthroughId, $load['gamets'], $npcName, (string) $activity['other_name']);
        }

        return $met !== null;
    }

    /** One activity in words, in the third person: "Sturges sold 4 scrap and junk to Myrna for 6 caps." */
    public static function describe(array $row, string $player = ''): string
    {
        $name = (string) $row['npc_name'];
        $goods = $row['goods'] === null ? '' : abs((int) $row['goods_count']) . ' ' . BglEconomy::GOODS_NAMES[$row['goods']];
        $at = $row['place_name'] === '' ? '' : ' at ' . $row['place_name'];
        $with = $row['other_name'] === null ? '' : (string) $row['other_name'];
        if ($row['status'] !== 'done') {
            return "{$name} meant to " . match ($row['action']) {
                'socialize' => $with !== '' ? "see {$with}" : 'see someone',
                'travel' => $with !== '' ? "find {$with}" : 'travel',
                'plan' => 'change their routine',
                default => $row['action'],
            } . ' but could not ('
                . self::refusalText((string) $row['refusal']) . ').';
        }
        $text = match ($row['action']) {
            'work' => "{$name} worked a shift{$at} and " . ($goods !== '' ? "brought in {$goods}" : "earned {$row['caps']} caps"),
            'sell' => "{$name} sold {$goods} " . ($with !== '' ? "to {$with}" : 'at the market') . "{$at} for {$row['caps']} caps",
            'buy' => "{$name} bought {$goods} from {$with}{$at} for " . abs((int) $row['caps']) . ' caps',
            'travel' => "{$name} went to " . ($row['place_name'] !== '' ? $row['place_name'] : 'another place')
                . ($with !== '' ? " to find {$with}" : ''),
            'socialize' => "{$name} went to see {$with}{$at}",
            'plan' => "{$name} changed their daily routine{$at}",
            default => "{$name} rested{$at}",
        };

        return $text . ($row['reason'] !== null ? ' (' . $row['reason'] . ')' : '') . '.';
    }

    /**
     * Manual drive command from the Background Life panel: resend an active travel/stay to the game or release the NPC
     * back to its own routine (stored as a release rest activity with zero schema migrations).
     *
     * @return array{done: string, outcome?: ?string}|string Error code on refusal
     */
    public static function command(string $playthroughId, string $npcFormId, string $operation): array|string
    {
        if (!in_array($operation, ['resend', 'release'], true)) {
            return 'bad_operation';
        }
        $npc = null;
        foreach (BglEnrollment::roster(null, $playthroughId, false, BglRoster::MAX_LISTED) as $row) {
            if ($row['npc_form_id'] === $npcFormId) {
                $npc = $row;
                break;
            }
        }
        if ($npc === null) {
            return 'not_on_roster';
        }
        $load = \Synth\Core\Entities\System\BglLife::load(null, null, $playthroughId);
        if ($load === null || $load['gamets'] <= 0) {
            return 'no_game_time';
        }
        $recent = BglActivity::recent(null, $playthroughId, $npcFormId, $load, $load['gamets'] - BglInnerLife::GAMETS_PER_DAY * 3, 10);
        $active = null;
        foreach ($recent as $row) {
            if ($row['status'] === 'done' && !$row['as_other'] && $row['action'] !== 'plan') {
                $active = $row;
                break;
            }
        }
        if ($active === null || $active['action'] === 'rest') {
            return 'not_driven';
        }
        if ($operation === 'release') {
            $placeName = trim((string) ($npc['location_name'] ?? '')) ?: trim((string) ($active['place_name'] ?? ''));
            $runId = \Synth\Core\Entities\System\BglLife::storeRun(
                null,
                $playthroughId,
                $npcFormId,
                (string) $npc['npc_name'],
                $load,
                BglInnerLife::slot($load['gamets']) + 1_000_000_000 + random_int(1, 999_999),
                $placeName,
                [['kind' => 'thought', 'title' => null, 'recipient' => null, 'body' => 'Decided to return to my normal routine.']],
                [],
                null,
                'standard'
            );
            if ($runId !== null) {
                BglActivity::storeActivity(
                    null,
                    $runId,
                    $playthroughId,
                    $npcFormId,
                    (string) $npc['npc_name'],
                    $load,
                    self::activity(['name' => 'rest', 'reason' => 'released by player'], 'done', null, $placeName)
                );
            }

            return ['done' => 'released'];
        }

        // Resend: replay the travel command to the bound game if travel, else queue a fresh pass.
        if ($active['action'] === 'travel') {
            $outcome = BglTravel::follow($playthroughId, $load, $npc, $active);
            if ($outcome === null) {
                $queued = BglInnerLife::requestRun($playthroughId, $npcFormId);
                return ['done' => 'resent', 'outcome' => is_array($queued) ? 'queued' : $queued];
            }

            return ['done' => 'resent', 'outcome' => $outcome];
        }
        $queued = BglInnerLife::requestRun($playthroughId, $npcFormId);

        return ['done' => 'resent', 'outcome' => is_array($queued) ? 'queued' : $queued];
    }

    /** A refusal code in words. */
    public static function refusalText(string $code): string
    {
        return match ($code) {
            'economy_off' => 'trading is off',
            'daily_limit' => 'enough deals for one day',
            'no_job' => 'no job',
            'off_shift' => 'not their working hours',
            'pack_full', 'purse_full' => 'they cannot carry more',
            'unknown_goods' => 'no such goods',
            'bad_count' => 'a count out of bounds',
            'unknown_merchant' => 'no such merchant',
            'merchant_no_goods' => 'the merchant does not sell that',
            'merchant_not_buying' => 'the merchant does not buy that',
            'not_carried' => 'they do not carry that much',
            'worthless' => 'worth nothing',
            'over_trade_cap' => 'too big a deal',
            'over_trade_budget' => 'enough trade for one day',
            'merchant_over_budget' => 'the merchant has traded enough for one day',
            'caps_anomaly', 'trade_suspended' => 'their trading is suspended for a day',
            'merchant_anomaly', 'merchant_suspended' => "the merchant's trading is suspended for a day",
            'merchant_no_caps' => 'the merchant has not enough caps',
            'merchant_purse_full' => 'the merchant cannot take more caps',
            'no_caps' => 'not enough caps',
            'unknown_npc' => 'no such person',
            'unknown_place' => 'no way there',
            'already_there' => 'already there',
            'too_tired' => 'awake for too long',
            'bad_activity', 'bad_hours' => 'no such hours',
            'no_place' => 'they remember no place for it',
            'your_routine' => 'you set that routine',
            'same_plan' => 'that is their routine already',
            'plan_overlap' => 'the hours overlap their other routine',
            default => 'not possible now',
        };
    }

    /** The person of the offer the model named, by full name or first word, ignoring case; null for anyone else. */
    private static function person(array $people, ?string $given): ?array
    {
        $given = mb_strtolower(trim((string) $given), 'UTF-8');
        foreach ($given === '' ? [] : $people as $person) {
            $full = mb_strtolower($person['name'], 'UTF-8');
            if ($given === $full || $given === explode(' ', $full)[0]) {
                return $person;
            }
        }

        return null;
    }
}
