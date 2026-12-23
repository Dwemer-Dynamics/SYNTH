<?php

// Saved automation scripts and the triggers that start them, for the managers and workers.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\AutomationLibraryDao;

final class AutomationLibrary
{
    /** Every script the player can see, by name. @return list<array<string, mixed>> */
    public static function scripts(): array
    {
        return AutomationLibraryDao::current()->scripts();
    }

    /** One script by name, whatever its letter case; null when unknown. A disabled plugin's script is found only with $hidden. @return array<string, mixed>|null */
    public static function scriptNamed(string $name, bool $hidden = false): ?array
    {
        return AutomationLibraryDao::current()->scriptNamed($name, $hidden);
    }

    /** @return list<array<string, mixed>> the plugin's scripts, hidden ones included */
    public static function pluginScripts(string $plugin): array
    {
        return AutomationLibraryDao::current()->pluginScripts($plugin);
    }

    /** @return list<string> */
    public static function pluginsWithScripts(): array
    {
        return AutomationLibraryDao::current()->pluginsWithScripts();
    }

    /**
     * Stores a script. Returns its id, or null when the name is taken: by any script without $replace, by another owner always.
     *
     * @param array{name: string, description: string, params: list<array<string, mixed>>, program: list<mixed>} $script
     */
    public static function saveScript(array $script, bool $replace, ?string $plugin = null, bool $runtime = false): ?int
    {
        return AutomationLibraryDao::current()->saveScript($script, $replace, $plugin, $runtime);
    }

    /** Removes a script; its triggers in every playthrough go with it. @return int how many triggers went */
    public static function deleteScript(int $id): int
    {
        return AutomationLibraryDao::current()->deleteScript($id);
    }

    /** Shows or hides everything one plugin added, as it is enabled or disabled. */
    public static function hidePlugin(string $plugin, bool $hidden): void
    {
        AutomationLibraryDao::current()->hidePlugin($plugin, $hidden);
    }

    /** Removes everything one plugin added. */
    public static function forgetPlugin(string $plugin): void
    {
        AutomationLibraryDao::current()->forgetPlugin($plugin);
    }

    /** The playthrough's visible triggers, oldest first. @return list<array<string, mixed>> */
    public static function triggers(string $playthrough, int $limit): array
    {
        return AutomationLibraryDao::current()->triggers($playthrough, $limit);
    }

    public static function countTriggers(string $playthrough): int
    {
        return AutomationLibraryDao::current()->countTriggers($playthrough);
    }

    /** The triggers a pass must check. @return list<array<string, mixed>> */
    public static function armed(string $playthrough): array
    {
        return AutomationLibraryDao::current()->armed($playthrough);
    }

    /** Whether an armed trigger waits for one of these events, so nothing is recorded for a playthrough without one. @param list<string> $events */
    public static function waitsFor(string $playthrough, array $events): bool
    {
        return AutomationLibraryDao::current()->waitsFor($playthrough, $events);
    }

    /** @return array<string, mixed>|null */
    public static function findTrigger(string $playthrough, string $id): ?array
    {
        return AutomationLibraryDao::current()->findTrigger($playthrough, $id);
    }

    /** @return list<array<string, mixed>> one plugin's triggers in this playthrough, hidden and switched-off ones included */
    public static function pluginTriggers(string $playthrough, string $plugin): array
    {
        return AutomationLibraryDao::current()->pluginTriggers($playthrough, $plugin);
    }

    /** Removes a plugin's shipped triggers, in every playthrough, whose key is not in $keep. Those it added while running stay. @param list<string> $keep */
    public static function dropPluginTriggers(string $plugin, array $keep): void
    {
        AutomationLibraryDao::current()->dropPluginTriggers($plugin, $keep);
    }

    /** @param array<string, mixed> $trigger id, script_id, event, filter, args, once, cooldown_minutes, state, plugin_id, plugin_key, added_by */
    public static function addTrigger(string $playthrough, array $trigger): void
    {
        AutomationLibraryDao::current()->addTrigger($playthrough, $trigger);
    }

    /** Rewrites what the player can edit; a new filter starts watching afresh. @param array<string, mixed> $trigger */
    public static function editTrigger(string $playthrough, array $trigger, bool $fresh): bool
    {
        return AutomationLibraryDao::current()->editTrigger($playthrough, $trigger, $fresh);
    }

    /** Switching on starts watching from now: nothing that happened while it was off fires it. */
    public static function switchTrigger(string $playthrough, string $id, bool $on, string $result): bool
    {
        return AutomationLibraryDao::current()->switchTrigger($playthrough, $id, $on, $result);
    }

    public static function deleteTrigger(string $playthrough, string $id): bool
    {
        return AutomationLibraryDao::current()->deleteTrigger($playthrough, $id);
    }

    /** Saves what a pass learned when the player did not change the trigger meanwhile. @param array<string, mixed> $trigger */
    public static function saveState(array $trigger): bool
    {
        return AutomationLibraryDao::current()->saveState($trigger);
    }

    /** Records one firing, started or skipped, whatever else changed. @param array<string, mixed> $entry */
    public static function recordFiring(string $id, array $entry, string $result, int $keep): void
    {
        AutomationLibraryDao::current()->recordFiring($id, $entry, $result, $keep);
    }
}
