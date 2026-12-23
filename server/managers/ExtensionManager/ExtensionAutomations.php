<?php

declare(strict_types=1);

namespace Synth\Managers\ExtensionManager;

use InvalidArgumentException;
use Synth\Core\Entities\System\AutomationFeed;
use Synth\Core\Entities\System\AutomationLibrary;
use Synth\Core\Entities\System\AutomationRun;
use Synth\Managers\AutomationManager\AutomationGame;
use Synth\Managers\AutomationManager\PluginAutomations;
use Synth\Managers\AutomationManager\ScriptLibrary;
use Synth\Managers\AutomationManager\Scripts;
use Synth\Managers\AutomationManager\ScriptTriggers;
use Synth\Managers\AutomationManager\ScriptValidator;
use Synth\Managers\GameRpc\GameRpcException;

// An extension's own automations, made, run and stopped while it runs. It needs the automations permission. Scripts are named here
// without the extension id, triggers run only the extension's scripts, and only runs it started can be stopped. The checks and
// limits are those of the Automations page (managers/AutomationManager/README.md).
//
// Every refusal is an InvalidArgumentException with a plain message. Triggers, events and runs need a loaded save. run() asks the
// game, so call it from a worker, a route or a deferred event, not from a filter.
final class ExtensionAutomations
{
    public function __construct(private string $id) {}

    /**
     * Saves one of this extension's scripts, or replaces the one saved before under that name.
     *
     * @param list<array<string, mixed>> $params
     * @param list<mixed> $program
     * @return string the name in the library, "<extension id>.<name>"
     */
    public function saveScript(string $name, string $description, array $params, array $program): string
    {
        if (str_contains($name, '.')) throw new InvalidArgumentException('A script name has no dot; the extension id is put in front of it.');
        $playthrough = Scripts::playthrough();
        $script = ScriptLibrary::check($name, $description, $params, $program, $playthrough === null ? null : Scripts::names($playthrough));
        $full = PluginAutomations::scriptName($this->id, $script['name']);
        if (!(AutomationLibrary::scriptNamed($full, true)['runtime'] ?? true)
            || AutomationLibrary::saveScript(['name' => $full] + $script, true, $this->id, true) === null) {
            throw new InvalidArgumentException("The script {$script['name']} comes with the extension's files; save under another name.");
        }
        return $full;
    }

    /** Deletes a script saved with saveScript() and its triggers in every playthrough. False when there is none of that name. */
    public function deleteScript(string $name): bool
    {
        $script = AutomationLibrary::scriptNamed(PluginAutomations::scriptName($this->id, trim($name)), true);
        if ($script === null || $script['plugin'] !== $this->id || !$script['runtime']) return false;
        AutomationLibrary::deleteScript($script['id']);
        return true;
    }

    /**
     * Adds a trigger for one of this extension's scripts to the loaded playthrough.
     *
     * @param array<string, mixed> $filter
     * @param array<string, mixed> $args
     * @return array<string, mixed> trigger_id, and what was added
     */
    public function addTrigger(string $event, array $filter, string $script, array $args = [], bool $once = false, int $cooldownMinutes = 0): array
    {
        $playthrough = $this->playthrough();
        return ScriptTriggers::add($playthrough, Scripts::names($playthrough), $event, PluginAutomations::ownFilter($this->id, $event, $filter),
            PluginAutomations::scriptName($this->id, trim($script)), $args, $once, $cooldownMinutes,
            ['id' => $this->id, 'key' => ScriptTriggers::RUNTIME_KEY.bin2hex(random_bytes(8))]);
    }

    /**
     * Changes a trigger added with addTrigger(); what is null stays.
     *
     * @param array<string, mixed>|null $args
     * @param array<string, mixed>|null $filter
     * @return array<string, mixed> trigger_id, and what it is now
     */
    public function editTrigger(string $triggerId, ?array $args = null, ?bool $once = null, ?int $cooldownMinutes = null, ?array $filter = null): array
    {
        $playthrough = $this->playthrough();
        $triggerId = $this->uuid($triggerId);
        if ($filter !== null) {
            $filter = PluginAutomations::ownFilter($this->id, (string) (AutomationLibrary::findTrigger($playthrough, $triggerId)['event'] ?? ''), $filter);
        }
        return ScriptTriggers::edit($playthrough, Scripts::names($playthrough), $triggerId, $filter, $args, $once, $cooldownMinutes, $this->id);
    }

    /** Removes a trigger added with addTrigger(), or switches off one from the files. False when it is not this extension's. */
    public function removeTrigger(string $triggerId): bool
    {
        $playthrough = $this->playthrough();
        $trigger = AutomationLibrary::findTrigger($playthrough, $this->uuid($triggerId));
        if ($trigger === null || $trigger['plugin_id'] !== $this->id) return false;
        if (self::madeWhileRunning($trigger)) return AutomationLibrary::deleteTrigger($playthrough, $trigger['id']);
        return AutomationLibrary::switchTrigger($playthrough, $trigger['id'], false, "switched off by the plugin {$this->id}");
    }

    /**
     * This extension's triggers in the loaded playthrough, with the names and filters addTrigger() takes. `runtime` is true for
     * one it added.
     *
     * @return list<array<string, mixed>>
     */
    public function triggers(): array
    {
        $playthrough = Scripts::playthrough();
        $prefix = strlen($this->id) + 1;
        return $playthrough === null ? [] : array_map(static function (array $row) use ($prefix): array {
            $filter = array_diff_key($row['filter'], ['npc_id' => 1, 'place_id' => 1]);
            if ($row['event'] === 'script_finished' && isset($filter['script'])) $filter['script'] = substr($filter['script'], $prefix);
            return ['trigger_id' => $row['id'], 'script' => substr($row['script'], $prefix), 'filter' => $filter, 'runtime' => self::madeWhileRunning($row)]
                + array_intersect_key($row, array_flip(['event', 'args', 'once', 'cooldown_minutes', 'status', 'fired', 'last_result']));
        }, AutomationLibrary::pluginTriggers($playthrough, $this->id));
    }

    /**
     * Records the event plugin.<extension id>.<name>, which starts the triggers waiting for it.
     *
     * @param array<string, mixed> $fields
     * @param list<array<string, mixed>> $actors
     */
    public function recordEvent(string $name, array $fields = [], array $actors = []): void
    {
        $playthrough = $this->playthrough();
        $event = (new ScriptValidator(Scripts::names($playthrough)))->normalize([
            ['type' => 'event', 'event_type' => "plugin.{$this->id}.{$name}", 'fields' => $fields, 'actors' => $actors],
        ])['program'][0];
        Scripts::happened($playthrough, 'event', ['type' => $event['event_type'], 'fields' => $event['fields'], 'actors' => $event['actors']]);
    }

    /**
     * Runs one of this extension's scripts now. These runs share the playthrough's hourly limit with the triggers, so an
     * extension that starts a script whenever one ends cannot run on for ever.
     *
     * @param array<string, mixed> $args
     * @return array<string, mixed> script_id, and what was started
     */
    public function run(string $script, array $args = []): array
    {
        if (AutomationFeed::startsLastHour($this->playthrough(), $this->origin())['all'] >= ScriptTriggers::HOUR_ALL) {
            throw new InvalidArgumentException('Automations started '.ScriptTriggers::HOUR_ALL.' scripts in the last hour; try again later.');
        }
        try {
            $game = AutomationGame::connect();
            if (is_string($game)) throw new InvalidArgumentException($game);
            return Scripts::runSaved($game, PluginAutomations::scriptName($this->id, trim($script)), $args, $this->origin());
        } catch (GameRpcException) {
            throw new InvalidArgumentException('The game did not answer.');
        }
    }

    /** Stops a run started with run(). False when it is not one of those or has ended. */
    public function stop(string $scriptId): bool
    {
        $run = AutomationRun::find($this->uuid($scriptId));
        return $run !== null && $run['origin'] === $this->origin()
            && Scripts::stop((string) $run['playthrough_id'], (string) $run['id'], "stopped by the plugin {$this->id}");
    }

    /** The newest runs started with run() in the loaded playthrough, up to 50. @return list<array{script_id: string, name: string, status: string, reason: ?string}> */
    public function runs(int $limit = 10): array
    {
        $playthrough = Scripts::playthrough();
        return $playthrough === null ? [] : array_map(
            static fn (array $run): array => ['script_id' => $run['id'], 'name' => $run['name'], 'status' => $run['status'], 'reason' => $run['reason']],
            AutomationRun::recent($playthrough, max(1, min(50, $limit)), $this->origin())
        );
    }

    /** @param array<string, mixed> $trigger */
    private static function madeWhileRunning(array $trigger): bool
    {
        return str_starts_with((string) $trigger['plugin_key'], ScriptTriggers::RUNTIME_KEY);
    }

    // The origin of the runs this extension starts, which marks them as its own.
    private function origin(): string
    {
        return "plugin:{$this->id}";
    }

    private function playthrough(): string
    {
        return Scripts::playthrough() ?? throw new InvalidArgumentException('No playthrough is active; load a save first.');
    }

    // PostgreSQL refuses anything else as an id.
    private function uuid(string $id): string
    {
        $id = strtolower(trim($id));
        return preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', $id) === 1 ? $id : throw new InvalidArgumentException('That is not the id of an automation or a run.');
    }
}
