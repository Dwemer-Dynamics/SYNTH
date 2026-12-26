<?php

/**
 * Turns what the player describes doing to one Interact target into a checked, stored Interact run.
 *
 * POST /api/v1/interact/plan reaches plan(). The free-text planner is the third offer source next
 * to plugin actions and compositions: its answer is an ordinary core_interact_run row under
 * composition synth:freetext, rev 1, which the game executes and reports through the receipt route.
 *
 * Order of work: the request is checked (400 on a bad shape); INTERACT_ENABLED and
 * INTERACT_FREETEXT must be on (409 interact_disabled); then, under the active playthrough lock,
 * the load session must match, a request already stored is answered from its row, and
 * INTERACT_RATE_PER_MINUTE bounds new plans of the playthrough (409 rate_limited). The model is
 * asked outside any transaction. Beside the built-in effects the model may name the plugin actions
 * the game sent (plugins) and the runnable recipes as recipe:<composition id>; see InteractPlugins.
 * A recipe is expanded into its built-in steps before checking. Its steps are checked against the
 * effect registry; an invalid step is dropped, not the whole plan, and a plan with no valid step
 * is an empty plan the receipt still narrates. The checked plan is stored in a second,
 * database-only transaction.
 *
 * Connector: the Director model (CORE_CONNECTOR_DIRECTOR), the slot that already interprets
 * free-text player instructions, when it names a usable chat connector; otherwise the default
 * background model (CORE_CONNECTOR_LARGE, then CORE_CONNECTOR_SMALL, then single-model default).
 * The Decisions connector is a decision router that cannot write a plan, so it is never asked.
 * With neither, or on any model failure, the route answers 503 planner_unavailable and logs the cause.
 */
declare(strict_types=1);

namespace Synth\Managers\InteractManager;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;
use Synth\Bootstrap;
use Synth\Core\DbManager\Connectors\LLMConnector;
use Synth\Core\Entities\System\InteractRun;
use Synth\Drivers\Llm\LlmWrapper;
use Synth\Drivers\Llm\ModelSlot;
use Synth\Drivers\Llm\Response\InteractPlanParser;
use Synth\Lib\Logger;
use Synth\Managers\ConfigManager\ConfigManager;
use Throwable;

final class InteractPlanner
{
    public const MAX_BODY_BYTES = 32768;

    public const MAX_SNAPSHOT_BYTES = 24576;

    public const MAX_INTENT_BYTES = 1000;

    public const MAX_PLUGINS = 16;

    /** Transport limits for a single non-streaming plan. */
    public const CONNECT_TIMEOUT_S = 5.0;

    public const READ_TIMEOUT_S = 20.0;

    public const TOTAL_TIMEOUT_S = 25.0;

    public const MAX_RESPONSE_BYTES = InteractPlanParser::MAX_REPLY_BYTES;

    /** Longest narration line of one step, in bytes. */
    public const STEP_NARRATION_BYTES = 160;

    /** The player, as an Interact target of kind self. */
    public const PLAYER_RID = '00000014';

    /** How many recent context events the planner sees. */
    public const RECENT_EVENTS = 10;

    /** Most bytes of recent event text the planner sees, all lines together. */
    public const RECENT_EVENT_BYTES = 6000;

    /** Target profile fields the planner sees, each clipped to PROFILE_FIELD_BYTES. @var list<string> */
    public const PROFILE_FIELDS = ['core', 'npc_static_bio', 'personality', 'occupation', 'goals', 'speechstyle'];

    public const PROFILE_FIELD_BYTES = 500;

    /** The line narrated when the model gave no usable failure line. */
    public const DEFAULT_FAILURE = 'Nothing came of it.';

    /** Effects that move one counted stack; a plan holds at most one of them. @var list<string> */
    public const INVENTORY_EFFECTS = ['give', 'store', 'consume', 'equip', 'drop', 'place'];

    /** Effects that take an object from the world; a plan holds at most one of them. @var list<string> */
    public const WORLD_TAKES = ['pickup', 'consume_world'];

    /** @var list<string> */
    private const FIELDS = [
        'request_id', 'playthrough_id', 'session_id', 'target_rid', 'target_kind', 'intent',
        'item', 'snapshot', 'effects_supported', 'plugins',
    ];

    private const TEMPLATE = __DIR__ . '/../PromptManager/templates/interact_planner.txt';

    /**
     * Plans, checks and stores one described action, or answers the run already stored for the request.
     *
     * $ask replaces the model call in tests: it takes the messages and the
     * JSON schema and returns the reply's fields, or null.
     *
     * @param array<string, mixed> $input The decoded request body.
     * @param (Closure(list<array{role: string, content: string}>, array<string, mixed>): ?array<string, mixed>)|null $ask
     * @return array{status: int, body: array<string, mixed>}
     * @throws InvalidArgumentException When the request is malformed.
     */
    public static function plan(array $input, ?Closure $ask = null, ?DateTimeImmutable $now = null): array
    {
        $request = self::parsed($input);
        $fixedNow = $now;
        $now ??= new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $settings = ConfigManager::shared()->effectiveMany([
            'INTERACT_ENABLED',
            'INTERACT_FREETEXT',
            'INTERACT_MAX_STEPS',
            'INTERACT_RATE_PER_MINUTE',
        ]);
        if (($settings['INTERACT_ENABLED'] ?? true) !== true || ($settings['INTERACT_FREETEXT'] ?? true) !== true) {
            return ['status' => 409, 'body' => ['error' => 'interact_disabled']];
        }
        $identity = [
            'request_id' => $request['request_id'],
            'playthrough_id' => $request['playthrough_id'],
            'session_id' => $request['session_id'],
            'composition_id' => InteractRuns::FREETEXT_ID,
            'composition_rev' => InteractRuns::FREETEXT_REV,
            'target_rid' => $request['target_rid'],
            'target_kind' => $request['target_kind'],
            'effects_supported' => InteractRuns::versionSet($request['effects_supported']),
            // A reused request id with a different description or item is a mismatch, not a duplicate.
            'request_digest' => hash('sha256', json_encode([$request['intent'], $request['item']], JSON_THROW_ON_ERROR)),
        ];
        $rate = max(1, (int) ($settings['INTERACT_RATE_PER_MINUTE'] ?? 6));
        $capturedGeneration = null;
        $capturedContext = null;
        $admitted = InteractRun::withActivePlaythrough($request['playthrough_id'], static function (?int $generation) use ($request, $identity, $rate, $now, &$capturedGeneration, &$capturedContext): ?array {
            if ($generation === null) {
                return ['status' => 409, 'body' => ['error' => 'interact_session_mismatch']];
            }
            $capturedGeneration = $generation;
            $capturedContext = InteractRun::activeContext($request['playthrough_id'], $request['session_id'], $generation);
            $stored = InteractRuns::storedPlan($identity + ['session_generation' => $generation, 'context_binding' => $capturedContext['binding'] ?? null]);
            if ($stored !== null) {
                return $stored;
            }
            if (InteractRun::countSince($request['playthrough_id'], InteractRuns::FREETEXT_ID, $now->modify('-60 seconds')) >= $rate) {
                return ['status' => 409, 'body' => ['error' => 'rate_limited']];
            }

            return null;
        }, $request['session_id']);
        if (($admitted['outcome'] ?? null) !== InteractRun::ACCEPTED) {
            return ['status' => 409, 'body' => ['error' => 'inactive_playthrough']];
        }
        if (($admitted['result'] ?? null) !== null) {
            return $admitted['result'];
        }

        // The model is asked outside every transaction.
        $maxSteps = max(1, min(InteractCompositions::MAX_STEPS, (int) ($settings['INTERACT_MAX_STEPS'] ?? InteractCompositions::MAX_STEPS)));
        $eligible = self::eligibleEffects($request);
        $plugins = InteractPlugins::eligible($request['plugins'], $request['target_kind'], $request['item']);
        $recipes = self::offeredRecipes($eligible, $request['target_kind'], $maxSteps);
        $request['session_generation'] = $capturedGeneration;
        $request['context_sequence'] = $capturedContext['sequence'] ?? null;
        $npc = self::targetNpc($request);
        try {
            $messages = self::messages($request, $eligible, $plugins, $recipes, $npc, $maxSteps);
            $schema = self::schema([...array_keys($eligible), ...array_keys($plugins), ...array_keys($recipes)], $maxSteps);
            $reply = $ask === null ? self::askModel($messages, $schema) : $ask($messages, $schema);
            if (!is_array($reply)) {
                throw new RuntimeException('The planner model gave no usable answer.');
            }
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, 'InteractPlanner', 'Plan ' . $request['request_id'] . ' failed (' . $exception::class . ').');

            return ['status' => 503, 'body' => ['error' => 'planner_unavailable']];
        }
        $checked = self::validatedPlan($reply, $request, $maxSteps, $recipes);
        $plan = [
            'label' => 'Described action',
            'context_sequence' => $request['context_sequence'],
            'context_binding' => $capturedContext['binding'] ?? null,
            'target' => $request['target_kind'],
            'target_name' => $npc['name'] ?? $request['target_name'],
            'intent' => $request['intent'],
            'item' => $request['item'],
            'failure_narration' => $checked['failure_narration'],
            'recipes' => $checked['recipes'],
            'steps' => $checked['steps'],
        ];

        // The run's start and expiry are taken after the model call, so a slow model does not use up the step budget.
        $storedAt = $fixedNow ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $saved = InteractRun::withActivePlaythrough($request['playthrough_id'], static function (?int $generation) use ($request, $identity, $plan, $rate, $storedAt, $capturedGeneration): array {
            if ($generation === null || $generation !== $capturedGeneration
                || (InteractRun::activeContext($request['playthrough_id'], $request['session_id'], $generation)['binding'] ?? null) !== $plan['context_binding']) {
                return ['status' => 409, 'body' => ['error' => 'interact_session_mismatch']];
            }
            $scopedIdentity = $identity + ['session_generation' => $generation, 'context_binding' => $plan['context_binding']];
            $stored = InteractRuns::storedPlan($scopedIdentity);
            if ($stored !== null) {
                return $stored;
            }
            // Checked again here: concurrent requests all pass the first check before any of them is stored.
            if (InteractRun::countSince($request['playthrough_id'], InteractRuns::FREETEXT_ID, $storedAt->modify('-60 seconds')) >= $rate) {
                return ['status' => 409, 'body' => ['error' => 'rate_limited']];
            }

            return InteractRuns::insertPlan($scopedIdentity, $plan, $storedAt);
        }, $request['session_id']);
        if (($saved['outcome'] ?? null) !== InteractRun::ACCEPTED || !is_array($saved['result'] ?? null)) {
            return ['status' => 409, 'body' => ['error' => 'interact_session_mismatch']];
        }

        return $saved['result'];
    }

    /**
     * Checks the model's answer step by step and returns the steps that may run, plus the failure line.
     *
     * A step is kept only when its effect is eligible for this request (registered,
     * advertised at its version, allowed on the target kind, item given when needed),
     * its value is in bounds (whole when required), its duration follows the timed rule,
     * direction and axis are known, and it names narration. requires may only name
     * earlier kept steps; a step that depends on a dropped step is dropped too.
     * pickup followed by consume_world becomes that one consume_world step. A plan
     * keeps at most one inventory effect, one pickup or consume_world and $maxSteps steps.
     *
     * @param array<string, mixed> $reply
     * @param array<string, mixed> $request The parsed request (target_kind, item, effects_supported, snapshot, plugins).
     * @param array<string, array<string, mixed>> $recipes The recipes offered (offeredRecipes()), by step name.
     * @return array{steps: list<array<string, mixed>>, failure_narration: string, recipes: list<array{id: string, rev: int, start: int, count: int}>}
     */
    public static function validatedPlan(array $reply, array $request, int $maxSteps, array $recipes = []): array
    {
        $failure = self::line($reply['failure_narration'] ?? null, InteractCompositions::FAILURE_NARRATION_CHARS);
        if ($failure === '') {
            $failure = self::DEFAULT_FAILURE;
        }
        $raw = is_array($reply['steps'] ?? null) && array_is_list($reply['steps']) ? array_slice($reply['steps'], 0, 16) : [];
        $raw = self::foldPickup($raw);
        $eligible = self::eligibleEffects($request);
        $plugins = InteractPlugins::eligible(
            is_array($request['plugins'] ?? null) ? $request['plugins'] : [],
            $request['target_kind'],
            $request['item']
        );
        $kept = [];
        $newIndex = [];
        $used = [];
        $counts = ['inventory' => 0, 'world' => 0];
        foreach ($raw as $position => $step) {
            if (count($kept) >= $maxSteps) {
                break;
            }
            if (!is_array($step)) {
                continue;
            }
            $effect = $step['effect'] ?? null;
            if (is_string($effect) && isset($recipes[$effect])) {
                $members = self::expandedRecipe($step, $recipes[$effect], $eligible, $newIndex, count($kept));
            } elseif (is_string($effect) && isset($plugins[$effect])) {
                $members = self::checkedPluginStep($step, $plugins[$effect], $request['target_kind'], $newIndex, $failure);
                $members = $members === null ? null : [$members];
            } else {
                $members = self::checkedStep($step, $eligible, $request['target_kind'], $newIndex, $failure);
                $members = $members === null ? null : [$members];
            }
            if ($members === null || count($kept) + count($members) > $maxSteps) {
                continue;
            }
            $groups = $counts;
            foreach ($members as $member) {
                $group = self::limitGroup($member['effect']);
                if ($group !== null && ++$groups[$group] > 1) {
                    continue 2;
                }
            }
            $counts = $groups;
            $start = count($kept);
            foreach ($members as $offset => $member) {
                $member['index'] = $start + $offset;
                $kept[] = $member;
            }
            $newIndex[$position] = range($start, count($kept) - 1);
            if (is_string($effect) && isset($recipes[$effect])) {
                $used[] = ['id' => $recipes[$effect]['id'], 'rev' => $recipes[$effect]['rev'], 'start' => $start, 'count' => count($members)];
            }
        }

        return ['steps' => $kept, 'failure_narration' => $failure, 'recipes' => $used];
    }

    /**
     * Returns the recipes this request may use; a store failure offers none and is logged.
     *
     * @param array<string, array<string, mixed>> $eligible
     * @return array<string, array<string, mixed>>
     */
    public static function offeredRecipes(array $eligible, string $targetKind, int $maxSteps): array
    {
        try {
            return InteractPlugins::recipes($eligible, $targetKind, $maxSteps);
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, 'InteractPlanner', 'Recipes unavailable (' . $exception::class . ').');

            return [];
        }
    }

    /**
     * Lists the effects this request may use, by name, with their definitions.
     *
     * @param array<string, mixed> $request
     * @return array<string, array<string, mixed>>
     */
    public static function eligibleEffects(array $request): array
    {
        $eligible = [];
        foreach ($request['effects_supported'] as $name => $version) {
            $definition = InteractEffects::definition($name);
            if ($definition === null || $definition['version'] !== $version
                || !InteractEffects::allowsTarget($name, $request['target_kind'])) {
                continue;
            }
            if ($definition['needs'] === 'item' && $request['item'] === null) {
                continue;
            }
            if ($name === 'consume_world' && $request['item'] !== null) {
                continue;
            }
            $eligible[$name] = $definition;
        }

        return $eligible;
    }

    /**
     * The planner connector: the Director model when it names a chat connector, else the default
     * background model (Large tasks, Small tasks, or single-model default). Never the Decisions router.
     */
    public static function connectorId(): ?int
    {
        $config = ConfigManager::shared();
        $settings = $config->effectiveMany([
            'CORE_CONNECTOR_DIRECTOR',
            'CORE_CONNECTOR_LARGE',
            'CORE_CONNECTOR_SMALL',
            'CORE_CONNECTOR_DECISION',
        ]);
        $decisionId = (int) ($settings['CORE_CONNECTOR_DECISION'] ?? 0);
        $candidates = [
            (int) ($settings['CORE_CONNECTOR_DIRECTOR'] ?? 0),
            (int) ($settings['CORE_CONNECTOR_LARGE'] ?? 0),
            (int) ($settings['CORE_CONNECTOR_SMALL'] ?? 0),
            ModelSlot::role('CORE_CONNECTOR_DIRECTOR'),
        ];
        $llm = new LLMConnector();
        foreach ($candidates as $candidate) {
            if ($candidate < 1 || ($decisionId > 0 && $candidate === $decisionId)) {
                continue;
            }
            $row = $llm->getById($candidate);
            if (!is_array($row)) {
                continue;
            }
            $driver = (string) ($row['driver'] ?? '');
            $model = strtolower(ltrim(trim((string) ($row['model'] ?? '')), '~'));
            if (!LlmWrapper::hasLegacyConnector($driver) || str_starts_with($model, 'typesafe/jev-')) {
                continue;
            }

            return $candidate;
        }

        return null;
    }

    /**
     * Resolves a living or dead target to its registered NPC, with the profile fields a prompt uses.
     *
     * @param array<string, mixed> $request
     * @return array{character_id: int, actor_identity_id: int, name: string, profile: array<string, mixed>}|null
     */
    public static function targetNpc(array $request): ?array
    {
        if ($request['target_kind'] !== 'living' && $request['target_kind'] !== 'dead') {
            return null;
        }
        $playthroughId = is_string($request['playthrough_id'] ?? null) ? $request['playthrough_id'] : '';
        if ($playthroughId === '') {
            return null;
        }
        try {
            $row = InteractRun::findTargetNpc($playthroughId, $request['target_rid']);
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, 'InteractPlanner', 'Target lookup failed (' . $exception::class . ').');

            return null;
        }
        if ($row === null) {
            return null;
        }

        $profile = [];
        foreach (self::PROFILE_FIELDS as $field) {
            $text = $row[$field] ?? null;
            if (!is_string($text) || trim($text) === '') {
                continue;
            }
            $profile[$field] = self::clip(trim($text), self::PROFILE_FIELD_BYTES);
        }

        return [
            'character_id' => (int) $row['id'],
            'actor_identity_id' => (int) $row['actor_identity_id'],
            'name' => (string) $row['npc_name'],
            'profile' => $profile,
        ];
    }

    /**
     * Expands one recipe step into the recipe's built-in steps, numbered from $start, or null when its requires is unusable.
     *
     * @param array<mixed> $step
     * @param array<string, mixed> $recipe
     * @param array<string, array<string, mixed>> $eligible
     * @param array<int, list<int>> $newIndex
     * @return list<array<string, mixed>>|null
     */
    private static function expandedRecipe(array $step, array $recipe, array $eligible, array $newIndex, int $start): ?array
    {
        $outer = self::requiresOf($step, $newIndex);
        if ($outer === null) {
            return null;
        }
        $members = [];
        foreach ($recipe['steps'] as $offset => $member) {
            $definition = $eligible[$member['effect']] ?? null;
            if ($definition === null) {
                return null;
            }
            $requires = $outer;
            foreach ($member['requires'] as $dependency) {
                $requires[] = $start + $dependency;
            }
            $requires = array_values(array_unique($requires));
            sort($requires);
            $members[] = [
                'index' => $start + $offset,
                'effect' => $member['effect'],
                'value' => $member['value'],
                'requires' => $requires,
                'alive' => $definition['alive'],
                'duration' => 0,
                'direction' => '',
                'axis' => '',
                'narration' => $member['narration'],
                'failure_narration' => $member['failure_narration'],
                'recipe' => $recipe['id'],
            ];
        }

        return $members;
    }

    /**
     * Checks one plugin action step against its declared bounds, or returns null to drop it.
     *
     * @param array<mixed> $step
     * @param array<string, mixed> $descriptor
     * @param array<int, list<int>> $newIndex
     * @return array<string, mixed>|null
     */
    private static function checkedPluginStep(array $step, array $descriptor, string $targetKind, array $newIndex, string $failure): ?array
    {
        $value = $step['value'] ?? null;
        if ((!is_int($value) && !is_float($value)) || !is_finite((float) $value)
            || $value < $descriptor['min'] || $value > $descriptor['max']) {
            return null;
        }
        $value = InteractEffects::canonicalNumber($value);
        if ($descriptor['whole'] && !is_int($value)) {
            return null;
        }
        if (($step['duration'] ?? 0) !== 0 || ($step['direction'] ?? '') !== '' || ($step['axis'] ?? '') !== '') {
            return null;
        }
        $requires = self::requiresOf($step, $newIndex);
        $narration = self::line($step['narration'] ?? null, self::STEP_NARRATION_BYTES);
        if ($requires === null || $narration === '') {
            return null;
        }
        $stepFailure = self::line($step['failure_narration'] ?? null, self::STEP_NARRATION_BYTES);

        return [
            'index' => 0,
            'effect' => $descriptor['id'],
            'value' => $value,
            'requires' => $requires,
            'alive' => ($step['alive'] ?? null) === true && $targetKind === 'living',
            'duration' => 0,
            'direction' => '',
            'axis' => '',
            'narration' => $narration,
            'failure_narration' => $stepFailure === '' ? self::clip($failure, self::STEP_NARRATION_BYTES) : $stepFailure,
            'plugin' => [
                'rev' => $descriptor['rev'],
                'min' => $descriptor['min'],
                'max' => $descriptor['max'],
                'whole' => $descriptor['whole'],
            ],
        ];
    }

    /**
     * Maps a step's requires onto kept step indexes, or null when one names a dropped or later step.
     *
     * @param array<mixed> $step
     * @param array<int, list<int>> $newIndex Kept steps by their original position.
     * @return list<int>|null
     */
    private static function requiresOf(array $step, array $newIndex): ?array
    {
        $requires = [];
        foreach (is_array($step['requires'] ?? null) ? $step['requires'] : [] as $dependency) {
            if (!is_int($dependency) || !isset($newIndex[$dependency])) {
                return null;
            }
            foreach ($newIndex[$dependency] as $index) {
                $requires[$index] = $index;
            }
        }
        sort($requires);

        return array_values($requires);
    }

    /**
     * Folds pickup then consume_world into the one consume_world step, keeping the pickup's dependencies.
     *
     * @param list<mixed> $raw
     * @return list<mixed>
     */
    private static function foldPickup(array $raw): array
    {
        $pickup = null;
        $consume = null;
        foreach ($raw as $position => $step) {
            $effect = is_array($step) ? ($step['effect'] ?? null) : null;
            if ($effect === 'pickup' && $pickup === null) {
                $pickup = $position;
            } elseif ($effect === 'consume_world' && $consume === null) {
                $consume = $position;
            }
        }
        if ($pickup === null || $consume === null || $consume < $pickup) {
            return $raw;
        }
        $merged = $raw[$consume];
        $merged['requires'] = is_array($raw[$pickup]['requires'] ?? null) ? $raw[$pickup]['requires'] : [];
        $folded = [];
        $moved = [];
        foreach ($raw as $position => $step) {
            if ($position === $consume) {
                continue;
            }
            if ($position === $pickup) {
                $step = $merged;
            }
            $moved[$position] = count($folded);
            $folded[] = $step;
        }
        $moved[$consume] = $moved[$pickup];
        foreach ($folded as $position => $step) {
            if (!is_array($step) || !is_array($step['requires'] ?? null)) {
                continue;
            }
            $requires = [];
            foreach ($step['requires'] as $dependency) {
                if (is_int($dependency) && isset($moved[$dependency]) && $moved[$dependency] < $position) {
                    $requires[] = $moved[$dependency];
                }
            }
            $folded[$position]['requires'] = array_values(array_unique($requires));
        }

        return $folded;
    }

    /**
     * Checks one model step and returns it in its stored form, or null to drop it.
     *
     * @param array<mixed> $step
     * @param array<string, array<string, mixed>> $eligible
     * @param array<int, list<int>> $newIndex Kept steps by their original position.
     * @return array<string, mixed>|null
     */
    private static function checkedStep(array $step, array $eligible, string $targetKind, array $newIndex, string $failure): ?array
    {
        $effect = $step['effect'] ?? null;
        if (!is_string($effect) || !isset($eligible[$effect])) {
            return null;
        }
        $definition = $eligible[$effect];
        $value = $step['value'] ?? null;
        if ((!is_int($value) && !is_float($value)) || !is_finite((float) $value)
            || $value < $definition['min'] || $value > $definition['max']) {
            return null;
        }
        $value = InteractEffects::canonicalNumber($value);
        if ($definition['whole'] && !is_int($value)) {
            return null;
        }
        $duration = $step['duration'] ?? 0;
        if (!is_int($duration)) {
            return null;
        }
        if ($definition['timed'] && ($duration < 1 || $duration > InteractEffects::MAX_DURATION)) {
            return null;
        }
        if (!$definition['timed'] && $duration !== 0) {
            return null;
        }
        $direction = $step['direction'] ?? '';
        $axis = $step['axis'] ?? '';
        if (!is_string($direction) || !in_array($direction, InteractEffects::DIRECTIONS, true)
            || !is_string($axis) || !in_array($axis, InteractEffects::AXES, true)) {
            return null;
        }
        $requires = self::requiresOf($step, $newIndex);
        $narration = self::line($step['narration'] ?? null, self::STEP_NARRATION_BYTES);
        if ($requires === null || $narration === '') {
            return null;
        }
        $stepFailure = self::line($step['failure_narration'] ?? null, self::STEP_NARRATION_BYTES);

        return [
            'index' => 0,
            'effect' => $effect,
            'value' => $value,
            'requires' => $requires,
            'alive' => $definition['alive'] || $targetKind === 'self' || (($step['alive'] ?? null) === true && $targetKind === 'living'),
            'duration' => $duration,
            'direction' => $direction,
            'axis' => $axis,
            'narration' => $narration,
            'failure_narration' => $stepFailure === '' ? self::clip($failure, self::STEP_NARRATION_BYTES) : $stepFailure,
        ];
    }

    /**
     * Names the one-per-plan group an effect belongs to, or null.
     */
    private static function limitGroup(string $effect): ?string
    {
        if (in_array($effect, self::INVENTORY_EFFECTS, true)) {
            return 'inventory';
        }
        if (in_array($effect, self::WORLD_TAKES, true)) {
            return 'world';
        }

        return null;
    }

    /**
     * Builds the planner messages: the template with the eligible effects, then the request's data, then the player's words.
     *
     * @param array<string, mixed> $request
     * @param array<string, array<string, mixed>> $eligible
     * @param array<string, array<string, mixed>> $plugins Eligible plugin actions by id.
     * @param array<string, array<string, mixed>> $recipes Offered recipes by step name.
     * @param array{character_id: int, actor_identity_id: int, name: string, profile: array<string, mixed>}|null $npc
     * @return list<array{role: string, content: string}>
     */
    private static function messages(array $request, array $eligible, array $plugins, array $recipes, ?array $npc, int $maxSteps): array
    {
        $effects = [];
        foreach ($eligible as $name => $definition) {
            $targets = is_array($definition['target']) ? implode('|', $definition['target']) : $definition['target'];
            $effects[] = $name . ' (' . $definition['min'] . ', ' . $definition['max'] . ', ' . ($definition['whole'] ? 'whole' : 'any')
                . ', ' . ($definition['timed'] ? 'timed' : 'untimed') . ', ' . $definition['needs'] . ', ' . $targets . ')';
        }
        $template = file_get_contents(self::TEMPLATE);
        if ($template === false) {
            throw new RuntimeException('The interact_planner template is missing.');
        }
        $system = strtr($template, [
            '{{max_steps}}' => (string) $maxSteps,
            '{{max_duration}}' => (string) InteractEffects::MAX_DURATION,
            '{{effects}}' => $effects === [] ? 'none' : implode('; ', $effects),
        ]);
        $flags = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;
        $facts = [
            'target_kind' => $request['target_kind'],
            'target_name' => $npc['name'] ?? $request['target_name'],
            'item' => $request['item'],
        ];
        $messages = [
            ['role' => 'system', 'content' => $system],
            ['role' => 'system', 'content' => 'Target and choices (data): ' . json_encode($facts, $flags)],
            ['role' => 'system', 'content' => 'Scene data from the game (data): ' . json_encode($request['snapshot'], $flags)],
        ];
        if ($plugins !== []) {
            $rows = [];
            foreach ($plugins as $descriptor) {
                $rows[] = [
                    'name' => $descriptor['id'],
                    'description' => $descriptor['description'],
                    'min' => $descriptor['min'],
                    'max' => $descriptor['max'],
                    'whole' => $descriptor['whole'],
                    'item' => $descriptor['item'],
                ];
            }
            $messages[] = ['role' => 'system', 'content' => 'Plugin actions other mods registered for this target (data): ' . json_encode($rows, $flags)];
        }
        if ($recipes !== []) {
            $rows = [];
            foreach ($recipes as $name => $recipe) {
                $steps = [];
                foreach ($recipe['steps'] as $step) {
                    $steps[] = ['effect' => $step['effect'], 'value' => $step['value']];
                }
                $rows[] = ['name' => $name, 'label' => $recipe['label'], 'steps' => $steps];
            }
            $messages[] = ['role' => 'system', 'content' => 'Recipes (data): ' . json_encode($rows, $flags)];
        }
        if ($npc !== null) {
            $messages[] = ['role' => 'system', 'content' => 'Target profile (data): ' . json_encode($npc['profile'], $flags)];
        }
        $recent = self::recentEvents($request, $npc['actor_identity_id'] ?? null, true);
        if ($recent !== []) {
            $messages[] = ['role' => 'system', 'content' => 'Recent events, oldest first (data): ' . json_encode($recent, $flags)];
        }
        $messages[] = ['role' => 'user', 'content' => 'The player describes what they do: ' . json_encode($request['intent'], $flags)];

        return $messages;
    }

    /**
     * Builds the answer schema; the effect name is limited to the offered names when there are any.
     *
     * @param list<string> $eligible
     * @return array<string, mixed>
     */
    private static function schema(array $eligible, int $maxSteps): array
    {
        $effect = ['type' => 'string'];
        if ($eligible !== []) {
            $effect['enum'] = $eligible;
        }

        return [
            'name' => 'interact_plan',
            'strict' => false,
            'schema' => [
                'type' => 'object',
                'additionalProperties' => false,
                'properties' => [
                    'steps' => [
                        'type' => 'array',
                        'maxItems' => $eligible === [] ? 0 : $maxSteps,
                        'items' => [
                            'type' => 'object',
                            'additionalProperties' => false,
                            'properties' => [
                                'effect' => $effect,
                                'value' => ['type' => 'number'],
                                'duration' => ['type' => 'integer'],
                                'direction' => ['type' => 'string', 'enum' => InteractEffects::DIRECTIONS],
                                'axis' => ['type' => 'string', 'enum' => InteractEffects::AXES],
                                'requires' => ['type' => 'array', 'items' => ['type' => 'integer']],
                                'alive' => ['type' => 'boolean'],
                                'narration' => ['type' => 'string'],
                                'failure_narration' => ['type' => 'string'],
                            ],
                            'required' => ['effect', 'value', 'duration', 'direction', 'axis', 'requires', 'alive', 'narration', 'failure_narration'],
                        ],
                    ],
                    'failure_narration' => ['type' => 'string'],
                ],
                'required' => ['steps', 'failure_narration'],
            ],
        ];
    }

    /**
     * Asks the planner connector once, without streaming, and returns the reply's fields.
     *
     * @param list<array{role: string, content: string}> $messages
     * @param array<string, mixed> $schema
     * @return array<string, mixed>|null
     */
    private static function askModel(array $messages, array $schema): ?array
    {
        $connectorId = self::connectorId();
        if ($connectorId === null) {
            throw new RuntimeException('No planner connector is chosen: set the Director model or the default background model.');
        }
        $llm = new LLMConnector();
        $row = $llm->getById($connectorId);
        if (!is_array($row)) {
            throw new RuntimeException('The planner connector row could not be loaded.');
        }
        $parser = new InteractPlanParser($schema);
        $params = [
            'MAX_TOKENS' => 1024,
            'stream' => false,
            'response_format' => [
                'type' => 'json_schema',
                'json_schema' => $parser->getJsonSchema(),
            ],
            'CONNECT_TIMEOUT' => self::CONNECT_TIMEOUT_S,
            'READ_TIMEOUT' => self::READ_TIMEOUT_S,
            'TIMEOUT' => self::TOTAL_TIMEOUT_S,
            'MAX_RESPONSE_BYTES' => self::MAX_RESPONSE_BYTES,
            'OMIT_PAYLOAD_LOGS' => true,
        ];
        $hadConnector = Bootstrap::exists('CONNECTOR');
        $priorConnector = Bootstrap::config('CONNECTOR');
        try {
            $llm->setOldGlobals($row);
            $raw = $llm->getConnector($row)->fast_request($messages, $params, 'interact_planner');
        } finally {
            if ($hadConnector) {
                Bootstrap::set('CONNECTOR', $priorConnector);
            } else {
                Bootstrap::forget('CONNECTOR');
            }
        }
        if (!is_string($raw) || trim($raw) === '' || strlen($raw) > self::MAX_RESPONSE_BYTES) {
            return null;
        }

        return $parser->parse($raw);
    }

    /**
     * Returns up to RECENT_EVENTS history lines, oldest first; internal lines are left out.
     *
     * @return list<string>
     */
    public static function recentEvents(array $scope, ?int $reader, bool $allowPublicFallback = false): array
    {
        try {
            $lines = $reader === null ? [] : self::eventLines(InteractRun::recentEvents($scope, $reader, self::RECENT_EVENTS * 2));
            if ($allowPublicFallback && $lines === []) {
                $lines = self::eventLines(InteractRun::recentEvents($scope, null, self::RECENT_EVENTS * 2));
            }
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, 'InteractPlanner', 'Recent events unavailable (' . $exception::class . ').');

            return [];
        }

        return array_reverse($lines);
    }

    /**
     * Turns newest-first rows into at most RECENT_EVENTS plain lines within RECENT_EVENT_BYTES, newest first.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<string>
     */
    private static function eventLines(array $rows): array
    {
        $lines = [];
        $budget = self::RECENT_EVENT_BYTES;
        foreach ($rows as $row) {
            $text = $row['data'] ?? null;
            if (!is_string($text) || trim($text) === '') {
                continue;
            }
            $line = self::clip(trim($text), min(600, $budget));
            if ($line === '') {
                break;
            }
            $lines[] = $line;
            $budget -= strlen($line);
            if (count($lines) >= self::RECENT_EVENTS || $budget <= 0) {
                break;
            }
        }

        return $lines;
    }

    /**
     * Checks the request body and returns its fields in canonical form.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     * @throws InvalidArgumentException When a field is missing, unexpected or malformed.
     */
    private static function parsed(array $input): array
    {
        if (array_diff(array_keys($input), self::FIELDS) !== [] || array_diff(self::FIELDS, array_keys($input)) !== []) {
            throw new InvalidArgumentException('The interact plan has unexpected or missing fields.');
        }
        $targetKind = $input['target_kind'];
        if (!is_string($targetKind) || !in_array($targetKind, InteractEffects::TARGET_KINDS, true)) {
            throw new InvalidArgumentException('The target kind is not usable.');
        }
        $targetRid = is_string($input['target_rid']) ? strtoupper(trim($input['target_rid'])) : '';
        if (preg_match('/^[0-9A-F]{8}$/', $targetRid) !== 1 || $targetRid === '00000000') {
            throw new InvalidArgumentException('The target_rid field must be an 8-digit form id.');
        }
        if ($targetKind === 'self' && $targetRid !== self::PLAYER_RID) {
            throw new InvalidArgumentException('A self target must be the player.');
        }
        $intent = $input['intent'];
        if (!is_string($intent) || $intent === '' || strlen($intent) > self::MAX_INTENT_BYTES || !mb_check_encoding($intent, 'UTF-8')
            || preg_match('/[\x00-\x09\x0B-\x1F\x7F]/', $intent) === 1 || trim($intent) === '') {
            throw new InvalidArgumentException('The intent must be 1 to 1000 bytes of text.');
        }
        $snapshot = $input['snapshot'];
        if (!is_array($snapshot) || ($snapshot !== [] && array_is_list($snapshot))
            || strlen(json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) > self::MAX_SNAPSHOT_BYTES) {
            throw new InvalidArgumentException('The snapshot must be an object of at most 24 KiB.');
        }
        $plugins = $input['plugins'];
        if (!is_array($plugins) || !array_is_list($plugins) || count($plugins) > self::MAX_PLUGINS) {
            throw new InvalidArgumentException('The plugins must be a short list.');
        }
        foreach ($plugins as $plugin) {
            if (!is_array($plugin) || array_is_list($plugin)) {
                throw new InvalidArgumentException('A plugin must be an object.');
            }
        }
        $targetName = $snapshot['target']['name'] ?? null;

        return [
            'request_id' => self::uuid($input['request_id'], 'request_id'),
            'playthrough_id' => InteractRuns::runtimeToken($input['playthrough_id'], 'playthrough_id'),
            'session_id' => InteractRuns::runtimeToken($input['session_id'], 'session_id'),
            'target_rid' => $targetRid,
            'target_kind' => $targetKind,
            'target_name' => is_string($targetName) ? self::line($targetName, 80) : '',
            'intent' => $intent,
            'item' => self::item($input['item']),
            'snapshot' => $snapshot,
            'effects_supported' => InteractRuns::supportedEffects($input['effects_supported']),
            'plugins' => InteractPlugins::accept($plugins),
        ];
    }

    /**
     * Checks the optional item the player chose from their inventory.
     *
     * @return array{base_rid: string, base_plugin: string, name: string, count: int, stack_count: int, quest: bool, fingerprint: string}|null
     */
    private static function item(mixed $item): ?array
    {
        if ($item === null) {
            return null;
        }
        $fields = ['base_rid', 'base_plugin', 'name', 'count', 'stack_count', 'quest', 'fingerprint'];
        if (!is_array($item) || array_diff(array_keys($item), $fields) !== [] || array_diff($fields, array_keys($item)) !== []) {
            throw new InvalidArgumentException('The item has unexpected or missing fields.');
        }
        $baseRid = is_string($item['base_rid']) ? strtoupper(trim($item['base_rid'])) : '';
        if (preg_match('/^[0-9A-F]{8}$/', $baseRid) !== 1 || !self::text($item['base_plugin'], 260) || !self::text($item['name'], 200)
            || !is_int($item['count']) || $item['count'] < 1 || $item['count'] > 100
            || !is_int($item['stack_count']) || $item['stack_count'] < 0 || $item['stack_count'] > 1000000
            || !is_bool($item['quest']) || !is_string($item['fingerprint']) || strlen($item['fingerprint']) > 64) {
            throw new InvalidArgumentException('The item is not usable.');
        }

        return [
            'base_rid' => $baseRid,
            'base_plugin' => $item['base_plugin'],
            'name' => $item['name'],
            'count' => $item['count'],
            'stack_count' => $item['stack_count'],
            'quest' => $item['quest'],
            'fingerprint' => $item['fingerprint'],
        ];
    }

    /**
     * Tells whether a value is non-empty UTF-8 text without control characters, within a byte limit.
     */
    private static function text(mixed $value, int $maxBytes): bool
    {
        return is_string($value) && $value !== '' && strlen($value) <= $maxBytes && mb_check_encoding($value, 'UTF-8')
            && preg_match('/\p{Cc}/u', $value) !== 1;
    }

    /**
     * Returns one trimmed line without control characters, clipped to $maxBytes, or '' when there is none.
     */
    private static function line(mixed $value, int $maxBytes): string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
            return '';
        }
        $clean = preg_replace('/\p{Cc}+/u', ' ', $value);

        return self::clip(trim(is_string($clean) ? $clean : ''), $maxBytes);
    }

    /**
     * Cuts text to at most $maxBytes without splitting a UTF-8 character.
     */
    private static function clip(string $text, int $maxBytes): string
    {
        if (strlen($text) <= $maxBytes) {
            return $text;
        }

        return rtrim(mb_strcut($text, 0, $maxBytes, 'UTF-8'));
    }

    /**
     * Returns a lowercase UUID, or refuses the field.
     */
    private static function uuid(mixed $value, string $field): string
    {
        $uuid = is_string($value) ? strtolower(trim($value)) : '';
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $uuid) !== 1) {
            throw new InvalidArgumentException("The {$field} field must be a UUID.");
        }

        return $uuid;
    }
}
