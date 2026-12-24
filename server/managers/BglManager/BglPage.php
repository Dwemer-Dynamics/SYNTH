<?php

// Project enrolled actors and a bounded history window for the flat menu.
declare(strict_types=1);

namespace Synth\Managers\BglManager;

use Synth\Core\Entities\System\BglActivity;
use Synth\Core\Entities\System\BglEnrollment;
use Synth\Core\Entities\System\BglHistory;
use Synth\Core\Entities\System\BglLife;
use Synth\Core\Entities\System\NpcSchedule;
use Synth\Managers\ContextManager\AdventureJournal;
use Synth\Managers\NpcTaskManager\NpcTaskActions;

final class BglPage
{
    // What a staying NPC does, in the roster's words, for drive actions and routine activities.
    private const STAY_WORDS = ['work' => 'Working at', 'sell' => 'Trading at', 'buy' => 'Trading at', 'socialize' => 'With others at',
        'rest' => 'Resting at', 'sleep' => 'Sleeping at'];

    // A columns roster answer may be this large; the native decoder takes the same ceiling.
    public const COLUMNS_BYTES = 262144;

    // A page is relative to the exact roster selection and history revision. Names never select actors.
    public static function read(array $input, bool $enrollment = false, bool $observations = false, bool $columns = false): array
    {
        $keys = array_keys($input);
        sort($keys);
        if ($keys !== ['actor', 'context_request_id', 'context_sequence', 'generation', 'opening', 'page',
            'playthrough_id', 'request_id', 'revision', 'session_id', 'type'] || $input['type'] !== 'bgl.page.v1'
            || !is_int($input['page']) || $input['page'] < 0 || $input['page'] > 9
            || ($input['actor'] === '' && $input['page'] !== 0)
            || ($input['page'] > 0 && $input['revision'] === '') || ($input['actor'] === '' && $input['revision'] !== '')) {
            throw new \InvalidArgumentException();
        }
        foreach (['actor', 'revision'] as $key) {
            if ($input[$key] !== '' && (!is_string($input[$key]) || !preg_match('/^[a-f0-9]{64}$/D', $input[$key]))) {
                throw new \InvalidArgumentException();
            }
        }
        foreach (['session_id', 'playthrough_id', 'context_request_id'] as $key) {
            if (!is_string($input[$key]) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/D', $input[$key])) {
                throw new \InvalidArgumentException();
            }
        }
        foreach (['generation', 'context_sequence', 'request_id', 'opening'] as $key) {
            if (!is_int($input[$key]) || $input[$key] < 1 || $input[$key] > 9007199254740991) {
                throw new \InvalidArgumentException();
            }
        }

        $columns = $columns && $observations && $enrollment;

        return BglHistory::nativePage($input, static function () use ($input, $enrollment, $observations, $columns): array {
            $pt = $input['playthrough_id'];
            $roster = BglEnrollment::roster(null, $pt, false, BglRoster::MAX_LISTED + 1);
            $live = $columns && $input['actor'] === '' ? self::liveColumns($pt, $input['session_id']) : null;
            $samples = [];
            if ($observations && $enrollment && $input['actor'] === '') {
                foreach (BglHistory::observations($input) as $sample) {
                    $samples[$sample['form']] = $sample;
                }
            }
            $actors = [];
            $names = [];
            $selected = null;
            foreach ($roster as $row) {
                $form = $row['npc_form_id'];
                $name = trim($row['npc_name']);
                if (count($roster) > BglRoster::MAX_LISTED || isset($names[$form]) || $name === ''
                    || !preg_match('/^0x(?!00000000)[0-9A-F]{8}$/D', $form) || $row['npc_plugin'] === '') {
                    throw new \DomainException();
                }
                $names[$form] = $name;
                $actor = self::handle($input, $form, $row['npc_plugin'], $name);
                if ($input['actor'] === '') {
                    $display = ['actor' => $actor, 'form' => $form, 'name' => mb_strcut($name, 0, 192, 'UTF-8')];
                    // Position samples cannot prove the actor's plugin or load.
                    if ($enrollment) {
                        if ($row['state'] !== 'enrolled') {
                            throw new \DomainException();
                        }
                        $display['membership'] = $row['state'];
                        $display['enrollmentReason'] = in_array($row['reason'], ['manual', 'companion', 'met'], true)
                            ? $row['reason'] : null;
                        if ($observations) {
                            $sample = $samples[$form] ?? null;
                            $display['snapshot'] = $sample && $sample['plugin'] === $row['npc_plugin']
                                ? ['inCombat' => match ($sample['combat']) {
                                    'true' => true,
                                    'false' => false,
                                    default => null,
                                }] : null;
                        }
                        if ($live !== null) {
                            $display += self::columns($pt, $row, $live);
                        }
                    }
                    $actors[] = $display;
                }
                if ($input['actor'] === $actor) {
                    $selected = $form;
                }
            }
            $reply = ['ok' => true, 'type' => 'bgl.page.v1.result', 'request' => $input];
            if ($input['actor'] === '') {
                $reply += ['rows' => $actors, 'revision' => '', 'more' => false];
                // Match synthApiSend including its trailing newline and the native decoder's byte ceiling.
                if (strlen(json_encode($reply, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))
                    >= ($live !== null ? self::COLUMNS_BYTES : 131072)) {
                    throw new \DomainException();
                }
                return $reply;
            }
            $load = BglLife::load(null, $input['session_id'], $pt);
            if ($selected === null || !$load || $load['generation'] !== $input['generation']
                || $load['sequence'] !== $input['context_sequence']) {
                throw new \DomainException();
            }
            $rows = BglHistory::newest($pt, $load, [$selected]);
            $revision = hash('sha256', json_encode([$selected, $rows], JSON_THROW_ON_ERROR));
            $offset = $input['page'] * 10;
            if (($offset && $offset >= count($rows)) || ($input['revision'] !== '' && $revision !== $input['revision'])) {
                throw new \DomainException();
            }
            $entries = [];
            foreach (BglJournal::entries($pt, $load, $names, array_slice($rows, $offset, 10)) as $entry) {
                $text = $entry['text'] !== '' ? $entry['text'] : implode("\n", array_map(static fn (array $line): string =>
                    $line['speaker'] . ': ' . $line['text'], $entry['lines'] ?? []));
                $title = (string) ($entry['title'] ?? '');
                if ($entry['kind'] === 'encounter' && !empty($entry['status'])) {
                    $title = $title !== '' ? $title . ' · ' . $entry['status'] : (string) $entry['status'];
                }
                $entries[] = ['kind' => mb_strcut($entry['kind'], 0, 64, 'UTF-8'), 'date' => $entry['date'] ?? '',
                    'title' => mb_strcut($title, 0, 512, 'UTF-8'),
                    'text' => mb_substr($text, 0, BglRoster::LIFE_TEXT, 'UTF-8')];
            }

            return $reply + ['rows' => $entries, 'revision' => $revision, 'more' => count($rows) > $offset + 10];
        });
    }

    // The opaque actor handle of one roster NPC, valid only for this opening of this context.
    public static function handle(array $input, string $form, string $plugin, string $name): string
    {
        return hash('sha256', json_encode([$input['playthrough_id'], $input['session_id'], $input['generation'],
            $input['context_request_id'], $input['opening'], $form, $plugin, $name], JSON_THROW_ON_ERROR));
    }

    /**
     * What every columns row shares: the load, its game minute, the drive rules, the newest runs, the waiting Run now
     * requests and the journal that names game times.
     *
     * @return array{load: ?array, minute: ?int, rules: array, runs: array, pending: array<string, true>, journal: AdventureJournal}
     */
    private static function liveColumns(string $pt, string $sessionId): array
    {
        $load = BglLife::load(null, $sessionId, $pt);
        $gamets = $load['gamets'] ?? BglEnrollment::newestGamets(null, null, $pt);
        $day = (int) round(NpcTaskActions::GAMETS_PER_HOUR * 24);

        return ['load' => $load, 'minute' => $gamets === null ? null : intdiv(($gamets % $day) * 1440, $day),
            'rules' => BglDrive::rules(null, $pt), 'runs' => $load === null ? [] : BglLife::lastRuns(null, $pt, $load),
            'pending' => array_fill_keys(BglLife::waitingRunRequests(null, $pt), true), 'journal' => new AdventureJournal()];
    }

    /**
     * CHIM 4's roster columns for one enrolled NPC: its routine in words, what Background Life has it do now (travel, stay
     * or its own routine), where and when it was last seen, its last run and whether a Run now waits.
     *
     * @param array<string, mixed> $row a BglEnrollment::roster() row
     * @param array<string, mixed> $live liveColumns()
     * @return array<string, mixed>
     */
    private static function columns(string $pt, array $row, array $live): array
    {
        $form = (string) $row['npc_form_id'];
        $plugin = (string) $row['npc_plugin'];
        $journal = $live['journal'];
        $own = array_filter(NpcSchedule::forNpc(null, $pt, $form, $plugin),
            static fn (array $entry): bool => $entry['activity'] !== NpcSchedule::MEET);
        $rule = BglDrive::ruleOf($live['rules'], $form);
        $routine = ($own === [] ? 'Standard schedule' : 'Daily schedule') . ' · ' . ($rule['drive'] !== 'none' ? 'Drive' : 'Observe');

        // A driven NPC's newest own activity of the last game day is what it does now; otherwise its running routine.
        $state = 'own';
        $doing = '';
        if ($rule['drive'] !== 'none' && $live['load'] !== null) {
            $since = $live['load']['gamets'] - BglInnerLife::GAMETS_PER_DAY;
            foreach (BglActivity::recent(null, $pt, $form, $live['load'], $since, 10) as $act) {
                // The newest of its own done choices; a merchant's side of another NPC's deal, a refusal or a
                // change of routine is skipped.
                if ($state === 'own' && $act['status'] === 'done' && !$act['as_other'] && $act['action'] !== 'plan') {
                    $state = $act['action'] === 'travel' ? 'travel' : 'stay';
                    $where = $act['place_name'] !== '' ? $act['place_name'] : 'an unknown place';
                    $doing = $state === 'travel' ? 'To ' . $where : (self::STAY_WORDS[$act['action']] ?? 'At') . ' ' . $where;
                }
            }
        }
        // The routine entry running at the game's minute, as BglRoster::runningRoutine() finds it, from the entries read above.
        $minute = $live['minute'];
        if ($state === 'own' && $minute !== null) {
            foreach ($own as $entry) {
                $start = $entry['start_minute'];
                $end = $entry['end_minute'];
                if ($entry['place'] !== null && ($start < $end ? $minute >= $start && $minute < $end : $minute >= $start || $minute < $end)) {
                    $doing = (self::STAY_WORDS[$entry['activity']] ?? 'At') . ' ' . $entry['place'];
                    break;
                }
            }
        }
        $place = '';
        foreach ($row['seen_at'] === null ? [] : ['location_name', 'cell_name', 'worldspace_name'] as $column) {
            $place = $place !== '' ? $place : trim((string) ($row[$column] ?? ''));
        }
        $run = $live['runs'][$form] ?? null;
        $loaded = $row['loaded'];

        return [
            'routine' => $routine,
            'state' => $state,
            'doing' => mb_strcut($doing, 0, 192, 'UTF-8'),
            'place' => $place === '' ? null : mb_strcut($place, 0, 128, 'UTF-8'),
            'seen' => $row['seen_at'] === null ? null : ['date' => $journal->dateTimeOf($row['seen_gamets']) ?? '',
                'near' => $loaded === true || $loaded === 't' || $loaded === 1 || $loaded === '1'],
            'lastRun' => $run === null ? null : ['status' => $run['status'] === 'done' ? 'done' : 'failed',
                'manual' => $run['manual'], 'date' => $journal->dateTimeOf($run['gamets']) ?? ''],
            'runPending' => isset($live['pending'][$form]),
        ];
    }
}
