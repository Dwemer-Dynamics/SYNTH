<?php

/**
 * The NPC's own tasks, places and routine, chosen in conversation (managers/ActionsManager, dispatch server_action):
 * Create_Task, Resolve_Task, Remember_Place and Set_Schedule. The server carries them out and nothing is sent to the
 * game; each one leaves one action receipt (applied, or refused / command_refused) for the NPC's next prompt.
 * Go_To_Place is the game's action: this class only names the location it walks to (wireArguments()), a remembered place
 * or, while NPC_GO_TO_DISCOVERED is on, one of the discovered catalog places this request offered (destinations()).
 *
 * The owner is always the placed NPC that speaks, as the captured scene names it (form id and plugin of a v2 request);
 * names in the model's arguments never pick another NPC. Every read and write is scoped to that NPC's playthrough, form
 * id and plugin. Resolve_Task closes only a task this request showed this NPC in <npc_tasks> (holdOffer/confirmOffer),
 * by its number or exact text there, and only while that row is unchanged; task writes recheck the request's owner first.
 * Follows chevo's ActionsManager/NpcTaskAction (create_task, resolve_task) and ScheduleManager in SYNTH's shape.
 */
declare(strict_types=1);

namespace Synth\Managers\NpcTaskManager;

use Synth\Core\DbManager\Dao\LocationDao;
use Synth\Core\Entities\System\NpcPlace;
use Synth\Core\Entities\System\NpcSchedule;
use Synth\Core\Entities\System\NpcTask;
use Synth\Lib\Logger;
use Synth\Managers\ActionsManager\ActionReceipt;
use Synth\Managers\LocationManager\LocationVicinity;
use Synth\Managers\ReferenceResolver\ReferenceResolver;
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

    /** The global setting that lets Go_To_Place name a discovered catalog place (default off). */
    public const GO_TO_DISCOVERED_SETTING = 'NPC_GO_TO_DISCOVERED';

    /** The most catalog places Go_To_Place offers on one request. */
    public const MAX_DESTINATIONS = 25;

    /**
     * The catalog places Go_To_Place offered on the last request, frozen once built.
     *
     * @var array{key: string, places: list<array{location: string, location_form_id: string, location_origin_plugin: string}>}|null
     */
    private static ?array $destinations = null;

    /** @var array{key: string, owner: ?array}|null the owner of the last request asked, so a prompt reads it once */
    private static ?array $cached = null;

    /**
     * The open tasks the last <npc_tasks> section numbered, bound to the request and NPC it was built for. It authorizes
     * Resolve_Task only once confirmOffer() found the list in the composed prompt.
     *
     * @var array{request: string, owner: string, shown: string, confirmed: bool,
     *     tasks: list<array{id: int, text: string, version: string}>}|null
     */
    private static ?array $offer = null;

    /**
     * Whether a task action is offered on this request: a v2 turn of a placed NPC, with room for a new task, an open
     * task to resolve, a known location to remember, a remembered or offered catalog place to walk to, or a game that
     * applies routines.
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
                'CreateTask' => $owner['gamets'] > 0 && count(self::openTasks($db, $owner, self::MAX_OPEN_TASKS)) < self::MAX_OPEN_TASKS,
                'ResolveTask' => $owner['gamets'] > 0 && self::openTasks($db, $owner, 1) !== [],
                'RememberPlace' => $owner['location'] !== null,
                'SetSchedule' => NpcSchedules::inConversation() && NpcSchedules::supported(\Synth\Bootstrap::requestEvent()['json'] ?? []),
                'GoToPlace' => NpcPlace::count($db, $owner['playthrough'], $owner['form_id'], $owner['plugin']) > 0
                    || self::destinations($db) !== [],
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
        } catch (\SYNTHProtocolCancelled $cancelled) {
            // A cancelled or superseded request leaves no task write and no receipt; its owner handles the cancellation.
            throw $cancelled;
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
     * The wire arguments of Go_To_Place for the NPC's remembered place named $name, else for the catalog place of that exact
     * name (case-insensitive) this request offered (destinations()); null for any other name. A remembered place shadows a
     * catalog place of the same name. An active teammate is refused a catalog place (teammateMayTravel()).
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
        if ($place !== null) {
            return ['location' => $place['name'], 'location_form_id' => $place['location_form_id'],
                'location_origin_plugin' => $place['location_plugin']];
        }
        foreach (self::destinations($db) as $destination) {
            if (mb_strtolower($destination['location'], 'UTF-8') === mb_strtolower($name, 'UTF-8')) {
                return self::teammateMayTravel($db, $actor) ? $destination : null;
            }
        }

        return null;
    }

    /** Whether NPC_GO_TO_DISCOVERED is on (destinations(), and the Action Catalog's "Also needs" line). Throws when unreadable. */
    public static function goToDiscoveredEnabled(): bool
    {
        return \Synth\Managers\ConfigManager\ConfigManager::shared()->effective(self::GO_TO_DISCOVERED_SETTING) === true;
    }

    /**
     * Go_To_Place's catalog places on this request while NPC_GO_TO_DISCOVERED is on (else none): at most MAX_DESTINATIONS
     * locations this playthrough discovered on the scene's map, nearest the captured NPC's place first, one per name, never
     * the current location. Built once per request and then frozen, so the model can only name a place this request listed.
     *
     * @return list<array{location: string, location_form_id: string, location_origin_plugin: string}>
     */
    public static function destinations(?object $db): array
    {
        $key = self::requestKey();
        if (self::$destinations !== null && self::$destinations['key'] === $key) {
            return self::$destinations['places'];
        }
        $places = [];
        try {
            if ($db !== null && self::goToDiscoveredEnabled()) {
                $places = self::discoveredDestinations($db);
            }
        } catch (Throwable $exception) {
            Logger::log(Logger::WARN, 'NpcTaskActions', 'Catalog places were not offered (' . $exception::class . ').');
            $places = [];
        }
        self::$destinations = ['key' => $key, 'places' => $places];

        return $places;
    }

    /**
     * The catalog place names Go_To_Place lists on this request, without the ones the captured NPC remembers under the same
     * name (it finds those in <npc_tasks>).
     *
     * @return list<string>
     */
    public static function destinationNames(?object $db): array
    {
        $places = self::destinations($db);
        $owner = $places === [] ? null : self::owner(null);
        if ($owner === null) {
            return [];
        }
        $remembered = array_map(static fn (array $place): string => mb_strtolower($place['name'], 'UTF-8'),
            NpcPlace::forNpc($db, $owner['playthrough'], $owner['form_id'], self::MAX_PLACES, $owner['plugin']));

        return array_values(array_filter(array_column($places, 'location'),
            static fn (string $name): bool => !in_array(mb_strtolower($name, 'UTF-8'), $remembered, true)));
    }

    /** @return list<array{location: string, location_form_id: string, location_origin_plugin: string}> */
    private static function discoveredDestinations(object $db): array
    {
        $owner = self::owner(null);
        $event = \Synth\Bootstrap::requestEvent()['json'] ?? [];
        $context = $owner !== null && function_exists('synth_protocol_current_context') ? synth_protocol_current_context($db, $event) : null;
        $payload = is_array($context['payload'] ?? null) ? $context['payload'] : [];
        $world = is_array($payload['world'] ?? null) ? $payload['world'] : null;
        if ($owner === null || $world === null) {
            return [];
        }
        $locations = LocationDao::current($db);
        $ref = LocationVicinity::localRef($world['location_ref'] ?? null);
        $place = $ref === null ? null : $locations->placeFacts($ref[0], $ref[1], $owner['playthrough']);
        $map = LocationVicinity::currentMap($world, $place, $db);
        if ($map === null) {
            return [];
        }
        $anchor = null;
        if ($place !== null && $place['map_x'] !== null && $place['map_worldspace_id'] === $map) {
            $anchor = [$place['map_x'], $place['map_y']];
        } elseif (($world['interior'] ?? null) === false) {
            // Outdoors with no placed location on this map: the NPC's own observed position, in the same worldspace.
            foreach (is_array($payload['actor_states'] ?? null) ? $payload['actor_states'] : [] as $state) {
                $position = is_array($state) && is_array($state['position'] ?? null) ? $state['position'] : [];
                if (is_array($state) && self::isOwner($state['actor'] ?? null, $owner)
                    && is_numeric($position['x'] ?? null) && is_numeric($position['y'] ?? null)) {
                    $anchor = [(float) $position['x'], (float) $position['y']];
                    break;
                }
            }
        }
        // The game takes a runtime form id: each plugin-local catalog id is encoded under this playthrough's load order.
        $manifest = $anchor === null ? null : ReferenceResolver::over($db)->currentManifest($owner['playthrough']);
        if ($manifest === null) {
            return [];
        }
        $places = [];
        foreach ($locations->discoveredDestinations($map, $anchor[0], $anchor[1], $owner['playthrough'],
            $place === null ? [] : [$place['location_id']], array_column($manifest->toList(), 'name'), self::MAX_DESTINATIONS) as $row) {
            $name = self::line($row['name'], 60);
            $formId = $manifest->encode($row['plugin'], dechex($row['baseid']));
            $key = $name === null ? '' : mb_strtolower($name, 'UTF-8');
            if ($name === null || $formId === null || isset($places[$key])) {
                continue;
            }
            $places[$key] = ['location' => $name, 'location_form_id' => '0x' . $formId, 'location_origin_plugin' => $row['plugin']];
        }

        return array_values($places);
    }

    /**
     * An NPC held in SYNTH Wait (`wait_held`) is refused: the client rejects Go_To_Place until the wait is released. An
     * active teammate's follow package would fight the walk, so it goes to a catalog place only when this response already
     * told it to stop following. An NPC the scene did not capture is not held back.
     *
     * @param array<string, mixed> $actor The acting NPC's wire identity.
     */
    private static function teammateMayTravel(?object $db, array $actor): bool
    {
        $event = \Synth\Bootstrap::requestEvent()['json'] ?? [];
        $context = $db !== null && function_exists('synth_protocol_current_context') ? synth_protocol_current_context($db, $event) : null;
        $owner = ['form_id' => self::formId($actor['form_id'] ?? null), 'plugin' => strval($actor['origin_plugin'] ?? '')];
        foreach (is_array($context['payload']['actor_states'] ?? null) ? $context['payload']['actor_states'] : [] as $state) {
            if (!is_array($state) || !self::isOwner($state['actor'] ?? null, $owner)) {
                continue;
            }
            if (($state['wait_held'] ?? null) === true) {
                return false;
            }
            if (($state['teammate'] ?? null) !== true) {
                return true;
            }
            foreach (explode("\n", strval(\Synth\Bootstrap::config('SYNTH_PROTOCOL_RESPONSE_BODY') ?? '')) as $wire) {
                $line = json_decode($wire, true);
                $issued = is_array($line) && ($line['type'] ?? '') === 'action' ? ($line['payload']['action'] ?? null) : null;
                if (is_array($issued) && ($issued['capability'] ?? '') === 'action.stop_following'
                    && self::isOwner($issued['actor'] ?? null, $owner)) {
                    return true;
                }
            }

            return false;
        }

        return true;
    }

    /** Whether a captured identity is $owner's NPC (form id and plugin, case-insensitive). */
    private static function isOwner(mixed $identity, array $owner): bool
    {
        return is_array($identity) && $owner['form_id'] !== null && self::formId($identity['form_id'] ?? null) === $owner['form_id']
            && is_string($identity['origin_plugin'] ?? null) && strcasecmp($identity['origin_plugin'], $owner['plugin']) === 0;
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
        $key = self::requestKey() . '|' . ($speaker === null ? "\0" : strtolower(trim($speaker)));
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

    /** Forgets the offered task list; every <npc_tasks> build starts from none. */
    public static function forgetOffer(): void
    {
        self::$offer = null;
    }

    /**
     * Holds the open tasks NpcRoutinePrompt just numbered for $owner, with $shown the exact text of that list.
     *
     * @param list<array<string, mixed>> $tasks rows of NpcTask::open, in the order shown
     */
    public static function holdOffer(array $owner, array $tasks, string $shown): void
    {
        self::$offer = $tasks === [] ? null : [
            'request' => self::requestKey(),
            'owner' => self::ownerKey($owner),
            'shown' => $shown,
            'confirmed' => false,
            'tasks' => array_map(static fn (array $task): array => ['id' => (int) $task['id'], 'text' => (string) $task['text'],
                'version' => (string) $task['version']], $tasks),
        ];
    }

    /** Keeps the held list only when the composed system prompt still shows it unchanged, on the same request. */
    public static function confirmOffer(string $systemPrompt): void
    {
        if (self::$offer === null) {
            return;
        }
        if (self::$offer['request'] === self::requestKey() && str_contains($systemPrompt, self::$offer['shown'])) {
            self::$offer['confirmed'] = true;
        } else {
            self::$offer = null;
        }
    }

    /**
     * Runs one task write under the request session's lock after rechecking that this request still owns its live turn
     * (claim, generation, turn and cancellation). A request that lost it throws SYNTHProtocolCancelled and writes nothing.
     */
    public static function ownedWrite(?object $db, \Closure $write): mixed
    {
        require_once dirname(__DIR__, 2) . '/managers/MessageHandler/Native/synth_protocol_state.php';
        $event = \Synth\Bootstrap::requestEvent()['json'] ?? [];
        if (!is_array($event) || !is_string($event['session_id'] ?? null) || !is_string($event['request_id'] ?? null)
            || !is_int($event['generation'] ?? null)) {
            throw new \LogicException('A task write needs the v2 request that owns it.');
        }

        return NpcTask::underSessionLock($db, $event['session_id'], static function () use ($db, $event, $write): mixed {
            synth_protocol_assert_owner_active($db, $event);

            return $write();
        });
    }

    /** @return list<array<string, mixed>> the owner's tasks open at its current game time */
    private static function openTasks(?object $db, array $owner, int $limit): array
    {
        return NpcTask::open($db, $owner['playthrough'], $owner['form_id'], $owner['plugin'], $owner['gamets'], $limit);
    }

    /** The request this process answers: session, generation, request, turn and context snapshot. */
    private static function requestKey(): string
    {
        $event = \Synth\Bootstrap::requestEvent()['json'] ?? [];
        $event = is_array($event) ? $event : [];

        return json_encode([$event['session_id'] ?? null, $event['generation'] ?? null, $event['request_id'] ?? null,
            $event['turn_id'] ?? null, $event['context_sequence'] ?? null], JSON_INVALID_UTF8_SUBSTITUTE) ?: '';
    }

    /** The placed NPC an offer belongs to (playthrough, form id, plugin). */
    private static function ownerKey(array $owner): string
    {
        return $owner['playthrough'] . '|' . $owner['form_id'] . '|' . strtolower($owner['plugin']);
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
        if ($owner['gamets'] <= 0) {
            return 'the game clock is unknown';
        }
        if ($hours !== null && trim(strval($hours)) !== '' && intval($hours) !== 0) {
            if (!is_numeric($hours) || intval($hours) < 1 || intval($hours) > self::MAX_DUE_HOURS) {
                return 'the deadline must be 1 to ' . self::MAX_DUE_HOURS . ' game hours';
            }
            $due = $owner['gamets'] + (int) round(intval($hours) * self::GAMETS_PER_HOUR);
        }

        return self::ownedWrite($db, static function () use ($db, $owner, $kind, $text, $due): ?string {
            // The same lock an author's assignment takes (NPC editor Tasks tab), so both share the open-task cap.
            NpcTask::lockOwner($db, $owner['playthrough'], $owner['form_id'], $owner['plugin']);
            $open = self::openTasks($db, $owner, self::MAX_OPEN_TASKS);
            if (count($open) >= self::MAX_OPEN_TASKS) {
                return 'the NPC already carries ' . self::MAX_OPEN_TASKS . ' open tasks';
            }
            foreach ($open as $task) {
                if (strcasecmp($task['text'], $text) === 0) {
                    return null;
                }
            }
            NpcTask::add($db, $owner['playthrough'], $owner['form_id'], $owner['plugin'], $owner['name'], $kind, $text,
                $owner['gamets'], $due);

            return null;
        });
    }

    /** @return ?string null when written, else why it was refused */
    private static function resolveTask(?object $db, array $owner, string $target, array $args): ?string
    {
        $outcome = strtolower(trim(strval($args['outcome'] ?? $args['item'] ?? '')));
        if (!in_array($outcome, NpcTask::OUTCOMES, true)) {
            return 'the outcome must be done, failed or dropped';
        }
        // Only the list this request showed this NPC counts: never a fresh read, another speaker's or an earlier request's.
        $offer = self::$offer;
        if ($offer === null || !$offer['confirmed'] || $offer['request'] !== self::requestKey()
            || $offer['owner'] !== self::ownerKey($owner)) {
            return 'no task list was shown to this NPC on this request';
        }
        if ($owner['gamets'] <= 0) {
            return 'the game clock is unknown';
        }
        $number = ltrim($target, '#');
        if (ctype_digit($number) && isset($offer['tasks'][intval($number) - 1])) {
            $chosen = $offer['tasks'][intval($number) - 1];
        } else {
            $named = array_values(array_filter($offer['tasks'],
                static fn (array $task): bool => strcasecmp($task['text'], $target) === 0));
            if (count($named) > 1) {
                return 'the text names more than one shown task';
            }
            $chosen = $named[0] ?? null;
        }
        if ($chosen === null) {
            return 'no shown task of the NPC matches';
        }

        // The exact shown row, unchanged and still open now; a withdrawn or edited row is never replaced by another.
        return self::ownedWrite($db, static fn (): bool => NpcTask::close($db, $owner['playthrough'], $owner['form_id'],
            $owner['plugin'], $chosen['id'], $chosen['version'], $outcome, $owner['gamets']))
            ? null : 'the shown task changed, closed or ran out of time';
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
        if (!NpcSchedules::supported(\Synth\Bootstrap::requestEvent()['json'] ?? [])) {
            return 'this game does not support schedules';
        }
        if (!NpcSchedules::inConversation()) {
            return 'plans in conversation are turned off';
        }
        $keepYours = !NpcSchedules::mayChangeYours();
        if ($activity === 'clear') {
            return NpcSchedule::clear($db, $owner['playthrough'], $owner['form_id'], $owner['plugin'], null, $keepYours) > 0
                ? null : 'the NPC has no routine it may clear';
        }
        if ($keepYours) {
            foreach (NpcSchedule::forNpc($db, $owner['playthrough'], $owner['form_id'], $owner['plugin']) as $current) {
                if ($current['authored'] && $current['activity'] === $activity) {
                    return 'the player set this routine';
                }
            }
        }
        $entry = self::scheduleEntry($db, $owner, $activity, $args['from_hour'] ?? null, $args['to_hour'] ?? null, $placeName,
            $args['day'] ?? 'today');
        if (is_string($entry)) {
            return match ($entry) {
                'bad_activity', 'meetings_disabled' => 'the activity must be sleep, work or clear'
                    . (NpcSchedules::meetingsEnabled() ? ' (or meet)' : ''),
                'bad_hours' => 'the hours must be two different whole hours from 0 to 23',
                'unknown_place' => 'the NPC remembers no place by that name',
                'no_place' => $activity . ' needs a remembered place',
                'bad_day' => 'the day must be today or tomorrow',
                'no_clock' => 'the game clock is unknown',
                default => 'the meeting window has already passed',
            };
        }
        if (NpcSchedule::set($db, $owner['playthrough'], $owner['form_id'], $owner['plugin'], $owner['name'],
            $activity, $entry['start'], $entry['end'], $entry['place'], $overlap, $entry['once_day'])) {
            return null;
        }

        return $overlap !== null ? "the hours overlap the NPC's $overlap hours" : 'the routine slot belongs to another NPC';
    }

    /**
     * Checks one sleep, work or meet entry for $owner the same way for Set_Schedule and the NPC editor (ScheduleEditor):
     * two different whole hours 0..23; a remembered place by name (work and meet need one); meet only while
     * NPC_MEETINGS_ENABLED is on, on today's or tomorrow's game day counted from $owner['gamets'], and not already over.
     * Sleep and work overlap is checked by NpcSchedule::set under its lock.
     *
     * @param array{playthrough: string, form_id: string, plugin: string, gamets: int} $owner
     * @return array{start: int, end: int, place: ?array, once_day: ?int}|string the entry, else a refusal code: bad_activity,
     *     meetings_disabled, bad_hours, unknown_place, no_place, bad_day, no_clock or meeting_passed
     */
    public static function scheduleEntry(?object $db, array $owner, string $activity, mixed $from, mixed $to, string $placeName,
        mixed $day): array|string
    {
        $meet = $activity === NpcSchedule::MEET;
        if ($meet && !NpcSchedules::meetingsEnabled()) {
            return 'meetings_disabled';
        }
        if (!$meet && !in_array($activity, NpcSchedule::ACTIVITIES, true)) {
            return 'bad_activity';
        }
        if (!is_numeric($from) || !is_numeric($to) || intval($from) < 0 || intval($from) > 23 || intval($to) < 0
            || intval($to) > 23 || intval($from) === intval($to)) {
            return 'bad_hours';
        }
        $place = null;
        if ($placeName !== '') {
            $place = NpcPlace::named($db, $owner['playthrough'], $owner['form_id'], $owner['plugin'], $placeName);
            if ($place === null) {
                return 'unknown_place';
            }
        } elseif ($activity !== 'sleep') {
            return 'no_place';
        }
        $start = intval($from) * 60;
        $end = intval($to) * 60;
        $onceDay = null;
        if ($meet) {
            // A meeting is one window on today's or tomorrow's game day, counted from the owner's game time.
            $day = strtolower(trim(strval($day)));
            if (!in_array($day, ['today', 'tomorrow'], true)) {
                return 'bad_day';
            }
            if ($owner['gamets'] <= 0) {
                return 'no_clock';
            }
            $onceDay = intdiv($owner['gamets'], NpcSchedule::GAMETS_PER_DAY) + ($day === 'tomorrow' ? 1 : 0);
            if (NpcSchedule::meetingWindow($onceDay, $start, $end)[1] <= $owner['gamets']) {
                return 'meeting_passed';
            }
        }

        return ['start' => $start, 'end' => $end, 'place' => $place, 'once_day' => $onceDay];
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
        $receipt = [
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
        ];
        if (ActionReceipt::record($db, $receipt) && $owner !== null && $db !== null) {
            // Only ordinary player requests establish a public origin here. Private narration stays local.
            \Synth\Managers\ExtensionManager\CommittedEvents::action($db, $owner['playthrough'], $receipt['action_id'],
                $code, $receipt['outcome'], in_array($event['type'] ?? '', ['input_text', 'input_audio'], true), (string) $actor);
        }
    }
}
