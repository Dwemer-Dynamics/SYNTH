<?php

/** Project stored automation progress without advancing gameplay. */

declare(strict_types=1);

namespace Synth\Managers\NpcTaskManager;

use Synth\Core\Entities\System\AiQuest;
use Synth\Core\Entities\System\Automation;
use Synth\Managers\ContextManager\AdventureJournal;
use Synth\Managers\GameRpc\ActiveQuests;

/** Inspect stored work and withdraw one routine or commitment. */
final class Automations {
    /** Check the displayed load before the live probe. No database lock is held while waiting for the game. */
    public static function verifiedLoad(array $body, ?array $load = null): ?array {
        $load ??= AiQuest::loadedSession();

        return $load !== null && hash('sha256', json_encode($load, JSON_THROW_ON_ERROR)) === $body['load']
            && ActiveQuests::verifiesLoad($load['session_id'], $load['playthrough_id'], (int) $load['active_generation'])
            ? $load : null;
    }

    /** Verify the current game before closing a commitment. */
    public static function drop(array $body): bool {
        $load = self::verifiedLoad($body);

        return $load !== null && Automation::drop($load, $body['id'], $body['revision']);
    }

    /** Verify the current game before removing a single saved routine. */
    public static function cancelRoutine(array $body): bool {
        $load = self::verifiedLoad($body);

        return $load !== null && Automation::cancelRoutine($load, $body['id'], $body['revision']);
    }

    /** Both steps probe the displayed load before locking. Only the reviewed digest can confirm a change. */
    public static function routineHours(array $body): ?array {
        $edit = new RoutineHoursEdit(Automation::routineHours(...),
            static fn (array $load): bool => self::verifiedLoad($body, $load) !== null);
        $id = (int) $body['id'];
        $hours = ['from_hour' => $body['from_hour'], 'to_hour' => $body['to_hour']];
        if ($body['confirm'] === 'REVIEW_ROUTINE_HOURS') {
            $proposal = $edit->review($id, $hours);
            if ($proposal === null) {
                return null;
            }
            $proposal['id'] = $body['id'];

            return ['review' => $proposal];
        }
        $decision = ['confirm' => $body['confirm'], 'expected' => $body['expected']];

        return $edit->confirm($id, $hours, $decision) ? ['saved' => true] : null;
    }

    /** Resolve only choices generated for this routine on the displayed load. */
    public static function routinePlace(array $body): ?array {
        $edit = $body['confirm'] === 'EDIT_ROUTINE_PLACE';
        if ($edit !== isset($body['expected']) || ($edit && !is_string($body['expected']))) {
            return null;
        }
        $result = Automation::routineEdit((int) $body['id'], ['choice' => $body['choice'] ?? null],
            RoutineHoursProposal::place(...), static fn (array $load): bool => self::verifiedLoad($body, $load) !== null,
            $body['expected'] ?? null, NpcTaskActions::MAX_PLACES);
        if ($result === null || $body['confirm'] !== 'REVIEW_ROUTINE_PLACE') {
            return $result;
        }
        $result['id'] = $body['id'];

        return ['review' => $result];
    }

    /** Discard the overview if the active load changes during the read. */
    public static function overview(object $db): ?array {
        $load = AiQuest::loadedSession();
        if ($load === null || ($data = Automation::read($db, $load)) === null) {
            return null;
        }
        require_once dirname(__DIR__) . '/ListenerManager/Native/synth_ingress.php';
        $flat = $data['runtime_variant'] === 'flat';
        $capabilities = $data['capabilities'];
        $social = $flat && !array_diff(['social.tasks.v1', 'context.saved_anchor', 'dialogue.turn_ownership'], $capabilities);
        $visits = [];
        $recentVisits = [];
        $journal = null;
        foreach ($social ? Automation::visits($db, $load, $data) : [] as $row) {
            $origins = [];
            foreach (['input_origin', 'progress_origin'] as $key) {
                $origins[$key] = json_decode((string) $row[$key], true, 32, JSON_THROW_ON_ERROR);
                if (!hash_equals($row[$key . '_sha256'], hash('sha256', synth_protocol_canonical_json($origins[$key])))) {
                    throw new \DomainException('Invalid social task evidence');
                }
            }
            $input = json_decode($row['input_payload'], true, 32, JSON_THROW_ON_ERROR);
            $actor = $input['performer'];
            $recipient = $input['recipient'];
            $visit = [
                'id' => $row['task_id'], 'npc_name' => $actor['display_name'] ?? $actor['form_id'],
                'npc_form_id' => $actor['form_id'], 'npc_plugin' => $actor['origin_plugin'],
                'recipient' => $recipient['display_name'] ?? $recipient['form_id'],
                'recipient_plugin' => $recipient['origin_plugin'], 'recipient_form_id' => $recipient['form_id'],
                'place_name' => $input['location_name'] ?? '', 'when' => $input['when'],
                'recorded_at' => $row['recorded_at'], 'status' => $row['status'],
            ];
            // A recorded result has no live claim or revision for controls.
            if ($row['terminal'] ?? false) {
                $journal ??= new AdventureJournal();
                $visit['game_time'] = $journal->dateTimeOf($row['observation_ticks'] ?? null);
                if (isset($row['previous']) && self::verifiedStep($row, $origins['progress_origin'], $row['previous'])) {
                    $visit['previous_step'] = $row['previous']['status'];
                }
                $recentVisits[] = $visit;
                continue;
            }
            $visits[] = $visit + [
                'revision' => (string) $row['history_event_id'], 'claimed' => $row['claimed'],
            ];
        }

        $errands = $data['hours_available'] && in_array(NpcSchedules::CAPABILITY, $capabilities, true)
            ? Errands::overview($db, $load) : [];

        // A concurrent edit between the two reads must never authorize different confirmation text.
        $displayed = array_column($data['commitments'], null, 'id');
        foreach ($errands as $index => $errand) {
            if (!isset($displayed[$errand['id']]['revision']) || $displayed[$errand['id']] !== $errand['commitment']) {
                return null;
            }
            unset($errands[$index]['commitment']);
        }

        return AiQuest::loadedSession() !== $load ? null : [
            'playthrough' => $load['playthrough_id'], 'load' => hash('sha256', json_encode($load, JSON_THROW_ON_ERROR)),
            'runtime' => $data['runtime_variant'], 'context_at' => $data['received_at'],
            'schedule_limit' => $flat && in_array(NpcSchedules::CAPABILITY, $capabilities, true) ? NpcSchedules::MAX_ENTRIES : 0,
            'social' => $social, 'routines' => $data['routines'], 'commitments' => $data['commitments'], 'visits' => $visits,
            'recent_visits' => $recentVisits, 'hours_available' => $data['hours_available'],
            'places_available' => $data['hours_available'], 'errands' => $errands,
        ];
    }

    /** Optional evidence can disappear on rewind. Never substitute another attempt or discard a proven result. */
    private static function verifiedStep(array $row, array $result, array $step): bool {
        $payload = $result['payload'] ?? null;
        if ($step['task_id'] !== $row['task_id'] || $step['input_payload'] !== $row['input_payload']
            || $step['result_hash'] !== $row['progress_origin_sha256'] || $step['result_state'] !== $row['event_payload']
            || !is_array($payload) || !synth_social_progress_valid($payload)
            || $payload['expected_revision'] !== (int) $step['history_event_id']) {
            return false;
        }

        // Only claimed steps have a progress envelope. Earlier steps belong to admission or a context update.
        try {
            $origin = json_decode((string) $step['progress_origin'], true, 32, JSON_THROW_ON_ERROR);
            if (!is_array($origin) || !hash_equals($step['progress_origin_sha256'], hash('sha256', synth_protocol_canonical_json($origin)))) {
                return false;
            }
        } catch (\JsonException) {
            return false;
        }
        if ($step['execution_id'] === null) {
            return true;
        }
        $progress = $origin['payload'] ?? null;

        return is_array($progress) && synth_social_progress_valid($progress)
            && $progress['expected_revision'] === (int) $step['prior_revision'];
    }
}
