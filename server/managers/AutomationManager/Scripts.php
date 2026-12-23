<?php

/** Starts, stops and reports script runs, for the page, the triggers and plugins. The automations worker does the work. */
declare(strict_types=1);

namespace Synth\Managers\AutomationManager;

use InvalidArgumentException;
use Synth\Core\Entities\System\AiQuest;
use Synth\Core\Entities\System\AutomationFeed;
use Synth\Core\Entities\System\AutomationLibrary;
use Synth\Core\Entities\System\AutomationRun;
use Synth\Managers\ExtensionManager\ExtensionManager;
use Synth\Managers\ExtensionManager\Hooks;
use Synth\Managers\ReferenceResolver\ReferenceResolver;
use Synth\Workers\Supervisor\WorkerWake;
use Throwable;

final class Scripts
{
    public const MAX_ACTIVE = 5;
    public const STALE_SECONDS = 120;
    public const WORKER = 'automations';
    public const MODEL_WORKER = 'automation-models';

    /** The playthrough of the loaded save; null while no game is loaded. */
    public static function playthrough(): ?string
    {
        return AiQuest::loadedSession()['playthrough_id'] ?? null;
    }

    /** Names of one playthrough for checking and saving; $game also fills roles, for a run. */
    public static function names(string $playthrough, ?AutomationGame $game = null): ScriptNames
    {
        $manifest = ReferenceResolver::current()->currentManifest($playthrough);

        return new ScriptNames($playthrough, $manifest === null ? null : array_column($manifest->toList(), 'name'), $game === null ? null : $game->role(...));
    }

    /**
     * Checks a program against the loaded game and starts it.
     *
     * @return array{script_id: string, name: string, steps: int, npcs: list<string>}
     */
    public static function run(AutomationGame $game, mixed $program, string $name, bool $replace, string $origin, int $depth = 0): array
    {
        if (preg_match('/\A[\p{L}\p{N} _\'-]{1,60}\z/u', $name) !== 1) {
            throw new InvalidArgumentException('name must be 1 to 60 letters, digits, spaces, _ or -.');
        }
        ['program' => $steps, 'actors' => $people] = (new ScriptValidator(self::names($game->playthrough, $game)))->normalize($program);
        $actors = [];
        foreach ($people as $npc => $label) {
            $row = AutomationFeed::npc($game->playthrough, $npc);
            if ($row !== null) {
                $actors[] = ['npc' => $npc, 'name' => $label, 'form_id' => $row['form_id'], 'origin_plugin' => $row['origin_plugin']];
            }
        }
        $id = ScriptModels::uuid();
        $refused = AutomationRun::create($game->playthrough, ['id' => $id, 'name' => $name, 'origin' => $origin, 'depth' => $depth,
            'program' => $steps, 'actors' => $actors] + ScriptInterpreter::initialState(), $replace, self::MAX_ACTIVE);
        if ($refused !== null) {
            throw new InvalidArgumentException($refused === 'name_active' ? "\"{$name}\" is already running." : 'At most '.self::MAX_ACTIVE.' scripts can run at once.');
        }
        self::wake();

        return ['script_id' => $id, 'name' => $name, 'steps' => self::countSteps($steps), 'npcs' => array_values($people)];
    }

    /** Runs a saved script with values for its parameters. @return array{script_id: string, name: string, steps: int, npcs: list<string>} */
    public static function runSaved(AutomationGame $game, mixed $name, mixed $args, string $origin): array
    {
        $script = ScriptLibrary::show($name);

        return self::run($game, ScriptLibrary::withArguments($script['params'], $script['program'], $args), self::runName($script['name']), false, $origin);
    }

    /** What a saved script's runs are called: no dot, so a plugin's is "<plugin id> <name>", with the id cut to fit $room. */
    public static function runName(string $script, int $room = 60): string
    {
        [$plugin, $name] = str_contains($script, '.') ? explode('.', $script, 2) : ['', $script];

        return ltrim(mb_substr($plugin, 0, max(0, $room - 1 - mb_strlen($name))).' '.$name);
    }

    /** Stops an active run; its NPCs are let go on the worker's next pass. */
    public static function stop(string $playthrough, string $id, string $reason = 'stopped by the player'): bool
    {
        $run = preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', $id) === 1 ? AutomationRun::find($id) : null;
        if ($run === null || $run['playthrough_id'] !== $playthrough || !AutomationRun::finish($id, 'cancelled', $reason)) {
            return false;
        }
        self::announce(['status' => 'cancelled', 'reason' => $reason] + $run);
        self::wake();

        return true;
    }

    /** What a run is doing or how it ended, for people to read. @param array<string, mixed> $run @return array<string, mixed> */
    public static function report(array $run): array
    {
        $doing = [];
        foreach ($run['threads'] as $thread) {
            if ($thread['state'] !== 'running' || $thread['join'] !== null || $thread['frames'] === []) {
                continue;
            }
            $frame = $thread['frames'][count($thread['frames']) - 1];
            $node = $run['program'];
            foreach ([...$frame['list'], $frame['i']] as $key) {
                $node = $node[$key] ?? null;
            }
            $doing[] = ['type' => $node['type'] ?? 'end', 'npc' => $node['actor']['name'] ?? null, 'place' => $node['step']['place']['name'] ?? null,
                'waiting_on' => $thread['op']['step']['reason'] ?? $thread['op']['kind'] ?? null, 'node' => is_array($node) ? self::authored($node) : null];
        }

        return ['id' => $run['id'], 'name' => $run['name'], 'origin' => $run['origin'], 'status' => $run['status'], 'reason' => $run['reason'],
            'started_at' => $run['created_at'], 'updated_at' => $run['updated_at'], 'steps_done' => $run['executed'],
            'npcs' => array_column($run['actors'], 'name'), 'doing' => $run['status'] === 'active' ? $doing : [], 'log' => $run['vars']['$log'] ?? []];
    }

    /** A stored step in the shape its author wrote, without the steps inside it. @param array<string, mixed> $node @return array<string, mixed> */
    private static function authored(array $node): array
    {
        $fields = array_diff_key($node['step'] ?? [], array_flip(['on_fail', 'retries', 'timeout_minutes', 'state', 'attempt', 'reason']));

        return ['type' => $node['type'] === 'sleep' ? 'wait' : $node['type']] + $fields
            + array_diff_key($node, array_flip(['step', 'path', 'on_fail', 'then', 'else', 'body', 'branches']));
    }

    /** Tells triggers and plugins that a run ended. @param array<string, mixed> $run */
    public static function announce(array $run): void
    {
        self::happened((string) $run['playthrough_id'], 'script_finished', ['script' => $run['name'], 'status' => $run['status'], 'reason' => $run['reason']], (int) $run['depth']);
        ExtensionManager::publish(Hooks::NPC_PLAN_FINISHED, ['playthrough_id' => $run['playthrough_id'], 'plan_id' => $run['id'],
            'status' => match ($run['status']) { 'completed' => 'finished', 'failed' => 'interrupted', default => 'cancelled' }]);
    }

    /**
     * Keeps something that happened for the triggers waiting for it; nothing is stored when none does. A failure is only logged: a
     * trigger may miss an event, but what caused the event must never fail over it.
     *
     * @param array<string, mixed> $payload
     */
    public static function happened(string $playthrough, string $event, array $payload, int $depth = 0): void
    {
        try {
            if (AutomationLibrary::waitsFor($playthrough, [$event])) {
                AutomationFeed::addHappening($playthrough, $event, $payload, $depth);
                self::wake();
            }
        } catch (Throwable $error) {
            \Logger::info("[automations] a {$event} event was not kept (".$error::class.').');
        }
    }

    public static function wake(bool $models = false): void
    {
        (new WorkerWake())->signal($models ? self::MODEL_WORKER : self::WORKER);
    }

    /** @param list<array<string, mixed>> $steps */
    private static function countSteps(array $steps): int
    {
        $count = count($steps);
        foreach ($steps as $step) {
            foreach ([$step['then'] ?? [], $step['else'] ?? [], $step['body'] ?? [], ...($step['branches'] ?? [])] as $block) {
                $count += self::countSteps($block);
            }
        }

        return $count;
    }
}
