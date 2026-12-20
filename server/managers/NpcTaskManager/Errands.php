<?php

/** Typed errands use only the existing one-day schedule and its observed arrival. */

declare(strict_types=1);

namespace Synth\Managers\NpcTaskManager;

use Synth\Core\Entities\System\AiQuest;
use Synth\Core\Entities\System\Automation;

final class Errands {
    private const DAY = 10000000;
    private const COMMANDS = ['SAVE', 'START', 'ARM', 'CONTINUE', 'CANCEL', 'DELETE'];

    /** Only a bounded list of opaque place choices, game delays and player decisions can be saved. */
    public static function valid(array $body): bool {
        $command = $body['confirm'] ?? null;
        if (!is_string($command) || !str_starts_with($command, 'ERRAND_')
            || !in_array(substr($command, 7), self::COMMANDS, true)
            || !is_string($body['revision'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $body['revision'])) {
            return false;
        }
        if ($command !== 'ERRAND_SAVE') {
            return count($body) === 4;
        }
        if (count($body) !== 5 || !is_string($body['steps'] ?? null)) {
            return false;
        }
        $steps = explode(',', $body['steps']);

        return count($steps) >= 2 && count($steps) <= 12 && (bool) preg_grep('/^go-/', $steps)
            && !preg_grep('/^(go-[a-f0-9]{64}|delay-(15|60|180)|ask)$/D', $steps, PREG_GREP_INVERT);
    }

    /** Project the same eligible destinations that a subsequent confirmed write will resolve. */
    public static function overview(object $db, array $load): array {
        return self::process($db, $load, 'view') ?? [];
    }

    /** Live verification precedes all locks. The displayed task and script must still match after waiting. */
    public static function edit(array $body): bool {
        $load = Automations::verifiedLoad($body);

        $changes = $load ? self::process(null, $load, substr($body['confirm'], 7), $body) : null;
        if (!$changes) {
            return false;
        }
        self::publishFinished($changes);

        return true;
    }

    /** Only commit owners call this. Ordinary writes return true without a terminal observation. */
    public static function publishFinished(array $changes): void {
        foreach ($changes as $change) {
            if (is_array($change) && isset($change['playthrough_id'], $change['plan_id'])
                && in_array($change['status'] ?? null, ['finished', 'interrupted', 'cancelled'], true)) {
                \Synth\Managers\ExtensionManager\ExtensionManager::publish(
                    \Synth\Managers\ExtensionManager\Hooks::NPC_PLAN_FINISHED, [
                        'playthrough_id' => $change['playthrough_id'],
                        'plan_id' => $change['plan_id'],
                        'status' => $change['status'],
                    ]
                );
            }
        }
    }

    /** Advance once inside admission, never from a dashboard read or a repeated status. */
    public static function observe(?object $db, array $event): array {
        if (NpcSchedules::supported($event) && ($event['type'] ?? '') === 'context'
            && in_array('context.saved_anchor', $event['capabilities'], true)
            && isset($event['payload']['loaded_context']) && ($load = AiQuest::loadedSession())) {
            return self::process($db, $load, 'observe', [], $event) ?? [];
        }

        return [];
    }

    /** Re-publish the same immutable lease in a full list. Normal meetings always take precedence. */
    public static function append(?object $db, array $event, array &$entries): void {
        if (!isset($event['payload']['loaded_context']) || !($load = AiQuest::loadedSession())) {
            return;
        }
        foreach (self::process($db, $load, 'status', [], $event) ?? [] as $entry) {
            if (count($entries) >= NpcSchedules::MAX_ENTRIES) {
                break;
            }
            $entries[] = $entry;
        }
    }

    /** Bind scripts to the saved player, generation, task revision and versioned remembered places. */
    private static function process(?object $db, array $load, string $mode, array $body = [], array $event = []): ?array {
        $source = $event ? NpcSchedules::load($event) : null;
        if ($event && (!$source || $load['playthrough_id'] !== $event['payload']['playthrough_id'])) {
            return null;
        }
        $enabled = NpcSchedules::meetingsEnabled();
        $apply = static function (array $context, array $task, array $places, ?array $script, string $revision,
            \Closure $reserve, \Closure $busy) use ($load, $mode, $body, $event, $enabled): ?array {
            $caps = json_decode($context['capabilities'], true, 8, JSON_THROW_ON_ERROR);
            $now = (int) $context['ticks'];
            if (!in_array(NpcSchedules::CAPABILITY, $caps, true) || !in_array('context.saved_anchor', $caps, true)
                || !preg_match('/^[1-9][0-9]{0,12}$/D', $context['ticks'] ?? '') || intdiv($now, self::DAY) >= 100000
                || ($now < $task['created_gamets'] && $mode !== 'observe')
                || !RoutineHoursProposal::record($task['npc_form_id'], $task['npc_plugin'])
                || ($body && $revision !== $body['revision'])) {
                return null;
            }
            $run = $script['run'] ?? null;
            // Admission owns expiry and publishes the terminal change only after commit.
            if ($task['due_gamets'] !== null && $task['due_gamets'] <= $now) {
                if (!$run || !in_array($mode, ['observe', 'CANCEL'], true)) {
                    return null;
                }
                unset($script['run']);
                $script['result'] = $mode === 'CANCEL' ? 'cancelled' : 'interrupted';

                return ['save' => $script];
            }
            $binding = hash('sha256', json_encode([$load, $context['anchor'], $task], JSON_THROW_ON_ERROR));
            // Sequence can advance while the game clock goes backwards. Keep the lease without credit.
            $floor = $run['floor'] ?? $run['since'] ?? 0;
            $previous = $context['previous'] ?? null;
            if ($run && $previous && $previous['snapshot_sequence'] >= $run['sequence']) {
                $floor = max($floor, (int) $previous['ticks']);
            }
            $older = $run && $run['binding'] === $binding && $now < $floor;
            // A rewind past creation still has to remember the peak before the next valid snapshot.
            if ($now < $task['created_gamets'] && !$older) {
                return null;
            }
            $placeTime = $older ? $floor : $now;
            $options = ['delay-15' => 'Delay 15 game minutes', 'delay-60' => 'Delay one game hour',
                'delay-180' => 'Delay three game hours', 'ask' => 'Ask player whether to continue'];
            $targets = [];
            foreach ($places as $place) {
                if ($place['gamets'] > $placeTime || !RoutineHoursProposal::record($place['location_form_id'], $place['location_plugin'])) {
                    continue;
                }
                $key = 'go-' . hash('sha256', json_encode($place, JSON_THROW_ON_ERROR));
                $options[$key] = 'Travel to ' . $place['place_name'] . ' · ' . $place['location_form_id'] . ' · ' . $place['location_plugin'];
                $targets[$key] = $place;
            }
            $steps = $script['steps'] ?? [];
            $valid = $enabled && $steps !== [] && !array_diff($steps, array_keys($options)) && ($script['owner'] ?? null) === $task['actor'];
            $current = $run && $valid && $run['binding'] === $binding;
            if ($mode === 'view') {
                if (!$script && (!$enabled || !$targets)) {
                    return null;
                }

                return ['view' => ['id' => $task['id'], 'revision' => $revision, 'options' => $options,
                    'steps' => $steps, 'enabled' => $enabled && (bool) $targets, 'can_start' => !$run && $valid,
                    'phase' => $run ? ($current ? $run['phase'] : 'stale') : ($script['result'] ?? 'new'),
                    'index' => $run['index'] ?? 0, 'trigger' => $run['trigger'] ?? false]];
            }
            if ($mode === 'SAVE' && !$run && $enabled) {
                $steps = explode(',', $body['steps']);

                return array_diff($steps, array_keys($options)) ? null
                    : ['save' => ['steps' => $steps, 'owner' => $task['actor'], 'result' => 'saved']];
            }
            if ($mode === 'DELETE' && $script && !$run) {
                return ['save' => null];
            }
            if ($mode === 'CANCEL' && $run) {
                unset($script['run']);
                $script['result'] = 'cancelled';

                return ['save' => $script];
            }
            if (in_array($mode, ['START', 'ARM'], true) && !$run && $valid && !$busy()) {
                $script['run'] = ['plan_id' => bin2hex(random_bytes(16)), 'binding' => $binding,
                    'index' => 0, 'phase' => $mode === 'ARM' ? 'armed' : 'ready',
                    'since' => $now, 'sequence' => (int) $context['snapshot_sequence'], 'trigger' => $mode === 'ARM'];

                return ['save' => $script];
            }
            // Losing consent, ownership or a remembered destination retires the old lease.
            if ($mode === 'observe' && $run && !$current) {
                unset($script['run']);
                $script['result'] = 'interrupted';

                return ['save' => $script];
            }
            // Remember a peak across any number of older snapshots without restarting the step.
            if ($mode === 'observe' && $older && $floor > ($run['floor'] ?? $run['since'])) {
                $script['run']['floor'] = $floor;

                return ['save' => $script, 'floor' => true];
            }
            if (!$current || ($older && $mode !== 'status')) {
                return null;
            }
            if ($mode === 'CONTINUE' && $run['phase'] === 'question') {
                return self::advance($script, $now, (int) $context['snapshot_sequence']);
            }
            if ($mode === 'status') {
                return $run['phase'] === 'travelling' && $now < $run['until'] && !$busy()
                    && $run['sequence'] <= $event['payload']['snapshot_sequence'] ? ['view' => $run['entry']] : null;
            }
            if ($mode !== 'observe' || $run['sequence'] >= $event['payload']['snapshot_sequence']) {
                return null;
            }

            return self::tick($script, $task, $targets, $event['payload'], $now, $reserve, $busy);
        };

        return Automation::errands($db, $load, $source, $body['id'] ?? null, $apply, $mode === 'status');
    }

    /** A question is answered by the player. A delay only measures game time, never presence. */
    private static function tick(array $script, array $task, array $targets, array $payload, int $now,
        \Closure $reserve, \Closure $busy): ?array {
        $run = &$script['run'];
        $sequence = $payload['snapshot_sequence'];
        $step = $script['steps'][$run['index']];
        if ($run['phase'] === 'question') {
            return null;
        }
        if ($run['phase'] === 'armed') {
            $target = $payload['target'] ?? [];
            if (($target['form_id'] ?? null) !== $task['npc_form_id']
                || ($target['playthrough_id'] ?? null) !== $payload['playthrough_id']
                || strcasecmp($target['origin_plugin'] ?? '', $task['npc_plugin']) !== 0 || $now < ($run['after'] ?? $run['since'])) {
                return null;
            }
        }
        if ($run['phase'] === 'delay') {
            return $now >= $run['until'] ? self::advance($script, $now, $sequence) : null;
        }
        if ($run['phase'] === 'travelling') {
            $arrival = $payload['schedule_arrival'] ?? null;
            $entry = $run['entry'];
            if ($now >= $run['until'] || $busy()) {
                unset($script['run']);
                $script['result'] = 'interrupted';

                return ['save' => $script];
            }
            if (!NpcSchedules::validArrival($arrival) || $arrival['schedule_id'] !== $entry['schedule_id']
                || $arrival['revision'] !== $entry['revision'] || $arrival['day'] !== $entry['once_day']) {
                return null;
            }

            return self::advance($script, $now, $sequence);
        }

        $run['sequence'] = $sequence;
        $run['since'] = $now;
        if ($step === 'ask') {
            $run['phase'] = 'question';
        } elseif (str_starts_with($step, 'delay-')) {
            $run['phase'] = 'delay';
            $run['until'] = $now + (int) ceil((int) substr($step, 6) * self::DAY / 1440);
        } elseif (isset($targets[$step]) && !$busy()) {
            $place = $targets[$step];
            $minute = intdiv($now * 1440, self::DAY);
            $run['phase'] = 'travelling';
            $run['until'] = (int) ceil(($minute + 180) * self::DAY / 1440);
            $run['entry'] = [
                'schedule_id' => 'npc-schedule-' . $reserve(), 'revision' => random_int(1, 2147483647), 'activity' => 'meet',
                'actor' => ['form_id' => $task['npc_form_id'], 'origin_plugin' => $task['npc_plugin'],
                    'playthrough_id' => $payload['playthrough_id'], 'display_name' => $task['npc_name']],
                'start_minute' => $minute % 1440, 'end_minute' => ($minute + 180) % 1440,
                'once_day' => intdiv($now, self::DAY), 'location_form_id' => $place['location_form_id'],
                'location_origin_plugin' => $place['location_plugin'],
            ];
        } else {
            unset($script['run']);
            $script['result'] = 'interrupted';
        }

        return ['save' => $script];
    }

    /** A recurring trigger can fire again only after a full game day and another matching target snapshot. */
    private static function advance(array $script, int $now, int $sequence): array {
        $run = $script['run'];
        unset($run['entry'], $run['until']);
        $run['sequence'] = $sequence;
        $run['since'] = $now;
        $run['phase'] = 'ready';
        if (++$run['index'] === count($script['steps'])) {
            if (!$run['trigger']) {
                unset($script['run']);
                $script['result'] = 'finished';

                return ['save' => $script];
            }
            $run['plan_id'] = bin2hex(random_bytes(16));
            $run['index'] = 0;
            $run['phase'] = 'armed';
            $run['after'] = $now + self::DAY;
        }
        $script['run'] = $run;

        return ['save' => $script];
    }
}
