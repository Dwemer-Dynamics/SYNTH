<?php

/**
 * The NPC's own tasks, places and routine, chosen in conversation (managers/ActionsManager, dispatch server_action):
 * Create_Task, Resolve_Task, Remember_Place and Set_Schedule. The server carries them out and nothing is sent to the
 * game; each one leaves one action receipt (applied, or refused / command_refused) for the NPC's next prompt.
 * Go_To_Place is the game's action: this class only names the remembered location it walks to (wireArguments()).
 *
 * The owner is always the placed NPC that speaks, as the captured scene names it (form id and plugin of a v2 request);
 * names in the model's arguments never pick another NPC. Every read and write is scoped to that NPC's playthrough.
 * Follows chevo's ActionsManager/NpcTaskAction (create_task, resolve_task) and ScheduleManager in SYNTH's shape.
 */
declare(strict_types=1);

namespace Synth\Managers\NpcTaskManager;

use Synth\Core\Entities\System\NpcPlace;
use Synth\Core\Entities\System\NpcSchedule;
use Synth\Core\Entities\System\NpcTask;
use Synth\Lib\Logger;
use Synth\Managers\ActionsManager\ActionReceipt;
use Throwable;

final class NpcTaskActions
{
    public const CODES = ['CreateTask', 'ResolveTask', 'RememberPlace', 'SetSchedule'];

    /** The most open tasks one NPC carries; Create_Task is not offered beyond it. */
    public const MAX_OPEN_TASKS = 5;

    /** The most places one NPC remembers; a new name beyond it is refused, an existing name is moved. */
    public const MAX_PLACES = 8;

    /** The longest deadline a task may take, in game hours. */
    public const MAX_DUE_HOURS = 168;

    /** Game time units (gamets) per game hour: a game day is 10,000,000. */
    public const GAMETS_PER_HOUR = 10000000 / 24;

    /** @var array{key: string, owner: ?array}|null the owner of the last request asked, so a prompt reads it once */
    private static ?array $cached = null;

    /**
     * Whether a task action is offered on this request: a v2 turn of a placed NPC, with room for a new task, an open
     * task to resolve, a known location to remember, or a game that applies routines.
     */
    public static function offered(string $code): bool
    {
        try {
            $owner = self::owner(null);
            if ($owner === null) {
                return false;
            }
            $db = \Synth\Bootstrap::db() ?? null;

            return match ($code) {
                'CreateTask' => count(NpcTask::open($db, $owner['playthrough'], $owner['form_id'], self::MAX_OPEN_TASKS)) < self::MAX_OPEN_TASKS,
                'ResolveTask' => NpcTask::open($db, $owner['playthrough'], $owner['form_id'], 1) !== [],
                'RememberPlace' => $owner['location'] !== null,
                'SetSchedule' => NpcSchedules::supported(\Synth\Bootstrap::requestEvent()['json'] ?? []),
                'GoToPlace' => NpcPlace::count($db, $owner['playthrough'], $owner['form_id'], $owner['plugin']) > 0,
                default => false,
            };
        } catch (Throwable $exception) {
            Logger::log(Logger::WARN, 'NpcTaskActions', 'Task actions were not offered (' . $exception::class . ').');

            return false;
        }
    }

    /**
     * True when the command is one of CODES: it is then carried out here and must not be buffered for the game.
     * $applied tells whether it took effect (false when it was refused).
     *
     * @param array<string, mixed> $args The model's named parameters.
     */
    public static function consume(string $speaker, string $commandName, array $args, string $positional, ?bool &$applied = null): bool
    {
        $code = function_exists('getFunctionCodeName') ? getFunctionCodeName($commandName) : false;
        $code = is_string($code) && $code !== '' ? $code : $commandName;
        if (!in_array($code, self::CODES, true)) {
            return false;
        }
        $target = trim(strval($args['target'] ?? $positional));
        $db = \Synth\Bootstrap::db() ?? null;
        $owner = null;
        $refusal = 'no placed NPC owns this request';
        try {
            $owner = self::owner($speaker);
            if ($owner !== null) {
                $refusal = match ($code) {
                    'CreateTask' => self::createTask($db, $owner, $target, $args),
                    'ResolveTask' => self::resolveTask($db, $owner, $target, $args),
                    'RememberPlace' => self::rememberPlace($db, $owner, $target),
                    default => self::setSchedule($db, $owner, $target, $args),
                };
            }
        } catch (Throwable $exception) {
            $refusal = 'the task store failed (' . $exception::class . ')';
        }
        if ($refusal !== null) {
            Logger::log(Logger::INFO, 'NpcTaskActions', "{$code} was refused: {$refusal}.");
        }
        $applied = $refusal === null;
        self::receipt($db, $owner, $speaker, $code, $applied);

        return true;
    }

    /**
     * The wire arguments of Go_To_Place for the NPC's remembered place named $name, or null when it has none.
     *
     * @param array<string, mixed> $actor The acting NPC's wire identity.
     * @return array{location: string, location_form_id: string, location_origin_plugin: string}|null
     */
    public static function wireArguments(?object $db, array $actor, string $name): ?array
    {
        $formId = self::formId($actor['form_id'] ?? null);
        $playthrough = $actor['playthrough_id'] ?? null;
        $plugin = $actor['origin_plugin'] ?? null;
        $name = self::line($name, 60);
        if ($formId === null || !is_string($playthrough) || $playthrough === '' || $name === null
            || !is_string($plugin) || trim($plugin) === '') {
            return null;
        }
        $place = NpcPlace::named($db, $playthrough, $formId, $plugin, $name);

        return $place === null ? null : ['location' => $place['name'], 'location_form_id' => $place['location_form_id'],
            'location_origin_plugin' => $place['location_plugin']];
    }

    /**
     * The placed NPC this request is for: the speaker when named, else the captured target. Null for the narrator,
     * the player, a runtime-created (0xFF) actor or a v1 request.
     *
     * @return array{playthrough: string, form_id: string, plugin: string, name: string, gamets: int,
     *     location: ?array{form_id: string, plugin: string, name: string}}|null
     */
    public static function owner(?string $speaker): ?array
    {
        $event = \Synth\Bootstrap::requestEvent()['json'] ?? [];
        if (!is_array($event) || ($event['protocol_version'] ?? 1) !== 2) {
            return null;
        }
        $key = strval($event['request_id'] ?? '') . '|' . strtolower(trim(strval($speaker)));
        if (self::$cached !== null && self::$cached['key'] === $key) {
            return self::$cached['owner'];
        }
        $db = \Synth\Bootstrap::db() ?? null;
        $context = $db && function_exists('synth_protocol_current_context') ? synth_protocol_current_context($db, $event) : null;
        $identity = $speaker === null ? ($context['target'] ?? null)
            : (function_exists('synth_protocol_response_speaker') ? synth_protocol_response_speaker($speaker) : null);
        $owner = null;
        $formId = is_array($identity) && !isset($identity['kind']) ? self::formId($identity['form_id'] ?? null) : null;
        if ($formId !== null && $formId !== '0x00000014' && !str_starts_with($formId, '0xFF')
            && is_string($identity['origin_plugin'] ?? null) && trim($identity['origin_plugin']) !== ''
            && is_string($identity['playthrough_id'] ?? null)
            && $identity['playthrough_id'] !== '') {
            $world = is_array($context['payload']['world'] ?? null) ? $context['payload']['world'] : [];
            $ref = is_array($world['location_ref'] ?? null) ? $world['location_ref'] : null;
            $refId = self::formId($ref['form_id'] ?? null);
            $gamets = intval(\Synth\Bootstrap::gameRequest()[2] ?? 0);
            $owner = [
                'playthrough' => $identity['playthrough_id'],
                'form_id' => $formId,
                'plugin' => $identity['origin_plugin'],
                'name' => self::line(strval($identity['display_name'] ?? $speaker ?? ''), 128) ?? 'NPC',
                'gamets' => $gamets > 0 ? $gamets : max(0, intval($world['game_time_ticks'] ?? 0)),
                'location' => $refId === null || !is_string($ref['origin_plugin'] ?? null) ? null
                    : ['form_id' => $refId, 'plugin' => $ref['origin_plugin'], 'name' => self::line(strval($world['location'] ?? ''), 128) ?? ''],
            ];
        }
        self::$cached = ['key' => $key, 'owner' => $owner];

        return $owner;
    }

    /** A canonical runtime form id (0x and eight uppercase hex digits), or null. */
    public static function formId(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^0x[0-9A-Fa-f]{8}$/D', $value) === 1 ? '0x' . strtoupper(substr($value, 2)) : null;
    }

    /** One line of plain text of 1..$max characters with control characters removed, or null. */
    public static function line(string $text, int $max): ?string
    {
        $text = trim(preg_replace('/[\p{Cc}\p{Cf}\s]+/u', ' ', $text) ?? '');

        return $text === '' || mb_strlen($text, 'UTF-8') > $max ? null : $text;
    }

    /** @return ?string null when written, else why it was refused */
    private static function createTask(?object $db, array $owner, string $text, array $args): ?string
    {
        $text = self::line($text, 200);
        if ($text === null || mb_strlen($text, 'UTF-8') < 3) {
            return 'the task needs a sentence of 3 to 200 characters';
        }
        $kind = strtolower(trim(strval($args['kind'] ?? 'other')));
        $kind = in_array($kind, NpcTask::KINDS, true) ? $kind : 'other';
        $hours = $args['hours'] ?? null;
        $due = null;
        if ($hours !== null && trim(strval($hours)) !== '' && intval($hours) !== 0) {
            if (!is_numeric($hours) || intval($hours) < 1 || intval($hours) > self::MAX_DUE_HOURS || $owner['gamets'] <= 0) {
                return 'the deadline must be 1 to ' . self::MAX_DUE_HOURS . ' game hours';
            }
            $due = $owner['gamets'] + (int) round(intval($hours) * self::GAMETS_PER_HOUR);
        }
        if (count(NpcTask::open($db, $owner['playthrough'], $owner['form_id'], self::MAX_OPEN_TASKS)) >= self::MAX_OPEN_TASKS) {
            return 'the NPC already carries ' . self::MAX_OPEN_TASKS . ' open tasks';
        }
        foreach (NpcTask::open($db, $owner['playthrough'], $owner['form_id'], self::MAX_OPEN_TASKS) as $task) {
            if (strcasecmp($task['text'], $text) === 0) {
                return null;
            }
        }
        NpcTask::add($db, $owner['playthrough'], $owner['form_id'], $owner['plugin'], $owner['name'], $kind, $text, $owner['gamets'], $due);

        return null;
    }

    /** @return ?string null when written, else why it was refused */
    private static function resolveTask(?object $db, array $owner, string $target, array $args): ?string
    {
        $outcome = strtolower(trim(strval($args['outcome'] ?? $args['item'] ?? '')));
        if (!in_array($outcome, NpcTask::OUTCOMES, true)) {
            return 'the outcome must be done, failed or dropped';
        }
        $open = NpcTask::open($db, $owner['playthrough'], $owner['form_id'], self::MAX_OPEN_TASKS);
        $chosen = null;
        $number = ltrim($target, '#');
        if (ctype_digit($number) && isset($open[intval($number) - 1])) {
            $chosen = $open[intval($number) - 1];
        }
        foreach ($chosen === null ? $open : [] as $task) {
            if (strcasecmp($task['text'], $target) === 0) {
                $chosen = $task;
            }
        }
        if ($chosen === null) {
            return 'no open task of the NPC matches';
        }

        return NpcTask::close($db, $owner['playthrough'], $owner['form_id'], $chosen['id'], $outcome, $owner['gamets'])
            ? null : 'the task was closed already';
    }

    /** @return ?string null when written, else why it was refused */
    private static function rememberPlace(?object $db, array $owner, string $name): ?string
    {
        $name = self::line($name, 60);
        if ($name === null) {
            return 'the place needs a name of 1 to 60 characters';
        }
        if ($owner['location'] === null) {
            return 'the scene has no game location to remember';
        }
        if (NpcPlace::named($db, $owner['playthrough'], $owner['form_id'], $owner['plugin'], $name) === null
            && NpcPlace::count($db, $owner['playthrough'], $owner['form_id'], $owner['plugin']) >= self::MAX_PLACES) {
            return 'the NPC already remembers ' . self::MAX_PLACES . ' places';
        }
        NpcPlace::remember($db, $owner['playthrough'], $owner['form_id'], $owner['plugin'], $owner['name'], $name,
            $owner['location']['form_id'], $owner['location']['plugin'], $owner['location']['name'], $owner['gamets']);

        return null;
    }

    /** @return ?string null when written, else why it was refused */
    private static function setSchedule(?object $db, array $owner, string $placeName, array $args): ?string
    {
        $activity = strtolower(trim(strval($args['activity'] ?? '')));
        // Schedule slots still share a form key. Never attach this NPC's destination to another plugin's slot.
        $entries = NpcSchedule::forNpc($db, $owner['playthrough'], $owner['form_id']);
        foreach ($entries as $entry) {
            if (strcasecmp($entry['npc_plugin'], $owner['plugin']) !== 0) {
                return 'the existing routine belongs to another NPC';
            }
        }
        if ($activity === 'clear') {
            NpcSchedule::clear($db, $owner['playthrough'], $owner['form_id'], null);

            return null;
        }
        if (!in_array($activity, NpcSchedule::ACTIVITIES, true)) {
            return 'the activity must be sleep, work or clear';
        }
        $from = $args['from_hour'] ?? null;
        $to = $args['to_hour'] ?? null;
        if (!is_numeric($from) || !is_numeric($to) || intval($from) < 0 || intval($from) > 23 || intval($to) < 0
            || intval($to) > 23 || intval($from) === intval($to)) {
            return 'the hours must be two different whole hours from 0 to 23';
        }
        $place = null;
        if ($placeName !== '') {
            $place = NpcPlace::named($db, $owner['playthrough'], $owner['form_id'], $owner['plugin'], $placeName);
            if ($place === null) {
                return 'the NPC remembers no place by that name';
            }
        } elseif ($activity === 'work') {
            return 'work needs a remembered place';
        }
        $start = intval($from) * 60;
        $end = intval($to) * 60;
        foreach ($entries as $other) {
            if ($other['activity'] !== $activity && NpcSchedules::overlaps($start, $end, $other['start_minute'], $other['end_minute'])) {
                return 'the hours overlap the NPC\'s ' . $other['activity'] . ' hours';
            }
        }
        NpcSchedule::set($db, $owner['playthrough'], $owner['form_id'], $owner['plugin'], $owner['name'], $activity, $start, $end, $place);

        return null;
    }

    // One receipt per chosen action, so the NPC's next prompt says whether it took effect (ContextManager/NpcActionOutcomes).
    private static function receipt(?object $db, ?array $owner, string $speaker, string $code, bool $applied): void
    {
        $event = \Synth\Bootstrap::requestEvent()['json'] ?? [];
        if (!is_array($event) || !is_string($event['session_id'] ?? null) || !is_string($event['request_id'] ?? null)) {
            return;
        }
        $actor = trim($owner['name'] ?? $speaker);
        static $sequence = 0;
        $sequence++;
        ActionReceipt::record($db, [
            'action_id' => 'server:' . substr(hash('sha256', implode('|', [$event['session_id'], $event['generation'] ?? 0,
                $event['request_id'], strtolower($actor), $code, $sequence])), 0, 32),
            'origin_request_id' => $event['request_id'],
            'session_id' => $event['session_id'],
            'generation' => max(0, intval($event['generation'] ?? 0)),
            'actor_name' => $actor,
            'actor_form_id' => $owner['form_id'] ?? null,
            'action' => $code,
            'outcome' => $applied ? 'applied' : 'refused',
            'reason' => $applied ? null : 'command_refused',
            'game_seconds' => (int) floor(max(0, $owner['gamets'] ?? 0) * 0.00864),
        ]);
    }
}
