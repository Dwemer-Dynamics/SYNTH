<?php

// AutomationLibraryDao: saved automation scripts (public.core_automation_script, shared by every playthrough) and the triggers
// that start them (public.core_automation_trigger, one set per playthrough).

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

final class AutomationLibraryDao
{
    use UsesEntityManager;

    private const TRIGGERS = 'SELECT t.*, s.name AS script, s.plugin_hidden AS script_hidden FROM public.core_automation_trigger t
        JOIN public.core_automation_script s ON s.id = t.script_id';

    /** Every script the player can see, by name. @return list<array<string, mixed>> */
    public function scripts(): array
    {
        return array_map(self::script(...), $this->connection()->fetchAllAssociative(
            'SELECT * FROM public.core_automation_script WHERE NOT plugin_hidden ORDER BY lower(name)'
        ));
    }

    /** One script by name, whatever its letter case; null when unknown. A disabled plugin's script is found only with $hidden. @return array<string, mixed>|null */
    public function scriptNamed(string $name, bool $hidden = false): ?array
    {
        return self::script($this->connection()->fetchAssociative(
            'SELECT * FROM public.core_automation_script WHERE lower(name) = lower(?)'.($hidden ? '' : ' AND NOT plugin_hidden'),
            [$name]
        ));
    }

    /** @return list<array<string, mixed>> the plugin's scripts, hidden ones included */
    public function pluginScripts(string $plugin): array
    {
        return array_map(self::script(...), $this->connection()->fetchAllAssociative(
            'SELECT * FROM public.core_automation_script WHERE plugin_id = ? ORDER BY id',
            [$plugin]
        ));
    }

    /** @return list<string> */
    public function pluginsWithScripts(): array
    {
        return array_map('strval', $this->connection()->fetchFirstColumn(
            'SELECT plugin_id FROM public.core_automation_script WHERE plugin_id IS NOT NULL
             UNION SELECT plugin_id FROM public.core_automation_trigger WHERE plugin_id IS NOT NULL ORDER BY 1'
        ));
    }

    /**
     * Stores a script. Returns its id, or null when the name is taken: by any script without $replace, by another owner always.
     *
     * @param array{name: string, description: string, params: list<array<string, mixed>>, program: list<mixed>} $script
     */
    public function saveScript(array $script, bool $replace, ?string $plugin = null, bool $runtime = false): ?int
    {
        $id = $this->connection()->fetchOne(
            'INSERT INTO public.core_automation_script AS s (name, description, params, program, plugin_id, plugin_runtime)
             VALUES (?, ?, CAST(? AS jsonb), CAST(? AS jsonb), ?, CAST(? AS boolean))
             ON CONFLICT (lower(name)) DO UPDATE SET name = EXCLUDED.name, description = EXCLUDED.description, params = EXCLUDED.params,
                program = EXCLUDED.program, plugin_runtime = EXCLUDED.plugin_runtime, plugin_hidden = false, updated_at = now()
              WHERE CAST(? AS boolean) AND s.plugin_id IS NOT DISTINCT FROM EXCLUDED.plugin_id RETURNING id',
            [$script['name'], $script['description'], self::json($script['params']), self::json($script['program']), $plugin,
                $runtime ? 'true' : 'false', $replace ? 'true' : 'false']
        );

        return $id === false ? null : (int) $id;
    }

    /** Removes a script; its triggers in every playthrough go with it. @return int how many triggers went */
    public function deleteScript(int $id): int
    {
        return $this->inTransaction(function () use ($id): int {
            $triggers = $this->connection()->executeStatement('DELETE FROM public.core_automation_trigger WHERE script_id = ?', [$id]);
            $this->connection()->executeStatement('DELETE FROM public.core_automation_script WHERE id = ?', [$id]);

            return (int) $triggers;
        });
    }

    /** Shows or hides everything one plugin added, as it is enabled or disabled. */
    public function hidePlugin(string $plugin, bool $hidden): void
    {
        foreach (['core_automation_script', 'core_automation_trigger'] as $table) {
            $this->connection()->executeStatement(
                "UPDATE public.{$table} SET plugin_hidden = CAST(? AS boolean) WHERE plugin_id = ? AND plugin_hidden <> CAST(? AS boolean)",
                [$hidden ? 'true' : 'false', $plugin, $hidden ? 'true' : 'false']
            );
        }
    }

    /** Removes everything one plugin added. */
    public function forgetPlugin(string $plugin): void
    {
        $this->inTransaction(function () use ($plugin): void {
            $this->connection()->executeStatement('DELETE FROM public.core_automation_trigger WHERE plugin_id = ?', [$plugin]);
            $this->connection()->executeStatement('DELETE FROM public.core_automation_script WHERE plugin_id = ?', [$plugin]);
        });
    }

    /** The playthrough's visible triggers, oldest first. @return list<array<string, mixed>> */
    public function triggers(string $playthrough, int $limit): array
    {
        return array_map(self::trigger(...), $this->connection()->fetchAllAssociative(
            self::TRIGGERS.' WHERE t.playthrough_id = ? AND NOT t.plugin_hidden AND NOT s.plugin_hidden ORDER BY t.created_at, t.id LIMIT '.max(1, $limit),
            [$playthrough]
        ));
    }

    public function countTriggers(string $playthrough): int
    {
        return (int) $this->connection()->fetchOne('SELECT count(*) FROM public.core_automation_trigger WHERE playthrough_id = ?', [$playthrough]);
    }

    /** The triggers a pass must check. @return list<array<string, mixed>> */
    public function armed(string $playthrough): array
    {
        return array_map(self::trigger(...), $this->connection()->fetchAllAssociative(
            self::TRIGGERS." WHERE t.playthrough_id = ? AND t.status = 'active' AND NOT t.plugin_hidden AND NOT s.plugin_hidden ORDER BY t.created_at, t.id",
            [$playthrough]
        ));
    }

    /** Whether an armed trigger waits for one of these events, so nothing is recorded for a playthrough without one. @param list<string> $events */
    public function waitsFor(string $playthrough, array $events): bool
    {
        return $this->connection()->fetchOne(
            "SELECT 1 FROM public.core_automation_trigger WHERE playthrough_id = ? AND status = 'active' AND NOT plugin_hidden
                AND jsonb_exists(CAST(? AS jsonb), event) LIMIT 1",
            [$playthrough, self::json($events)]
        ) !== false;
    }

    /** @return array<string, mixed>|null */
    public function findTrigger(string $playthrough, string $id): ?array
    {
        return self::trigger($this->connection()->fetchAssociative(
            self::TRIGGERS.' WHERE t.playthrough_id = ? AND t.id = CAST(? AS uuid)',
            [$playthrough, $id]
        ));
    }

    /** @return list<array<string, mixed>> one plugin's triggers in this playthrough, hidden and switched-off ones included */
    public function pluginTriggers(string $playthrough, string $plugin): array
    {
        return array_map(self::trigger(...), $this->connection()->fetchAllAssociative(
            self::TRIGGERS.' WHERE t.playthrough_id = ? AND t.plugin_id = ? ORDER BY t.created_at, t.id',
            [$playthrough, $plugin]
        ));
    }

    /** Removes a plugin's shipped triggers, in every playthrough, whose key is not in $keep. Those it added while running stay. @param list<string> $keep */
    public function dropPluginTriggers(string $plugin, array $keep): void
    {
        $this->connection()->executeStatement(
            "DELETE FROM public.core_automation_trigger WHERE plugin_id = ? AND NOT starts_with(plugin_key, 'rt:') AND NOT jsonb_exists(CAST(? AS jsonb), plugin_key)",
            [$plugin, self::json($keep)]
        );
    }

    /** @param array<string, mixed> $trigger id, script_id, event, filter, args, once, cooldown_minutes, state, plugin_id, plugin_key, added_by */
    public function addTrigger(string $playthrough, array $trigger): void
    {
        $this->connection()->executeStatement(
            'INSERT INTO public.core_automation_trigger (id, playthrough_id, script_id, event, filter, args, once, cooldown_minutes, state, plugin_id, plugin_key, added_by)
             VALUES (CAST(? AS uuid), ?, ?, ?, CAST(? AS jsonb), CAST(? AS jsonb), CAST(? AS boolean), ?, CAST(? AS jsonb), ?, ?, ?)',
            [$trigger['id'], $playthrough, $trigger['script_id'], $trigger['event'], self::object($trigger['filter']), self::object($trigger['args']),
                $trigger['once'] ? 'true' : 'false', $trigger['cooldown_minutes'], self::object($trigger['state']), $trigger['plugin_id'],
                $trigger['plugin_key'], $trigger['added_by']]
        );
    }

    /** Rewrites what the player can edit; a new filter starts watching afresh. @param array<string, mixed> $trigger */
    public function editTrigger(string $playthrough, array $trigger, bool $fresh): bool
    {
        return $this->connection()->executeStatement(
            "UPDATE public.core_automation_trigger SET filter = CAST(? AS jsonb), args = CAST(? AS jsonb), once = CAST(? AS boolean), cooldown_minutes = ?,
                    state = CASE WHEN CAST(? AS boolean) THEN '{}'::jsonb ELSE state END,
                    status = CASE WHEN status = 'spent' AND NOT CAST(? AS boolean) THEN 'active' ELSE status END, revision = revision + 1, updated_at = now()
              WHERE playthrough_id = ? AND id = CAST(? AS uuid)",
            [self::object($trigger['filter']), self::object($trigger['args']), $trigger['once'] ? 'true' : 'false', $trigger['cooldown_minutes'],
                $fresh ? 'true' : 'false', $trigger['once'] ? 'true' : 'false', $playthrough, $trigger['id']]
        ) === 1;
    }

    /** Switching on starts watching from now: nothing that happened while it was off fires it. */
    public function switchTrigger(string $playthrough, string $id, bool $on, string $result): bool
    {
        return $this->connection()->executeStatement(
            "UPDATE public.core_automation_trigger SET status = ?, state = '{}'::jsonb, last_result = ?, revision = revision + 1, updated_at = now()
              WHERE playthrough_id = ? AND id = CAST(? AS uuid)",
            [$on ? 'active' : 'off', $result, $playthrough, $id]
        ) === 1;
    }

    public function deleteTrigger(string $playthrough, string $id): bool
    {
        return $this->connection()->executeStatement(
            'DELETE FROM public.core_automation_trigger WHERE playthrough_id = ? AND id = CAST(? AS uuid)',
            [$playthrough, $id]
        ) === 1;
    }

    /** Saves what a pass learned when the player did not change the trigger meanwhile. @param array<string, mixed> $trigger */
    public function saveState(array $trigger): bool
    {
        $revision = $this->connection()->fetchOne(
            'UPDATE public.core_automation_trigger SET state = CAST(? AS jsonb), revision = revision + 1
              WHERE id = CAST(? AS uuid) AND revision = ? RETURNING revision',
            [self::object($trigger['state']), $trigger['id'], $trigger['revision']]
        );

        return $revision !== false;
    }

    /** Records one firing, started or skipped, whatever else changed. @param array<string, mixed> $entry */
    public function recordFiring(string $id, array $entry, string $result, int $keep): void
    {
        $this->connection()->executeStatement(
            "UPDATE public.core_automation_trigger SET last_result = ?,
                    history = (SELECT coalesce(jsonb_agg(value ORDER BY ordinality), '[]'::jsonb) FROM (
                        SELECT value, ordinality FROM jsonb_array_elements(jsonb_build_array(CAST(? AS jsonb)) || history) WITH ORDINALITY
                         ORDER BY ordinality LIMIT ".max(1, $keep).") kept),
                    fired = fired + CASE WHEN CAST(? AS boolean) THEN 1 ELSE 0 END,
                    last_fired_gamets = CASE WHEN CAST(? AS boolean) THEN CAST(? AS bigint) ELSE last_fired_gamets END,
                    status = CASE WHEN CAST(? AS boolean) AND once AND status = 'active' THEN 'spent' ELSE status END
              WHERE id = CAST(? AS uuid)",
            [$result, self::json($entry), $entry['started'] ? 'true' : 'false', $entry['started'] ? 'true' : 'false', $entry['gamets'],
                $entry['started'] ? 'true' : 'false', $id]
        );
    }

    /** @param array<string, mixed>|false $row @return array<string, mixed>|null */
    private static function script(array|false $row): ?array
    {
        return $row === false ? null : [
            'id' => (int) $row['id'], 'name' => (string) $row['name'], 'description' => (string) $row['description'],
            'params' => json_decode((string) $row['params'], true, 64, JSON_THROW_ON_ERROR),
            'program' => json_decode((string) $row['program'], true, 64, JSON_THROW_ON_ERROR),
            'plugin' => $row['plugin_id'], 'runtime' => self::truth($row['plugin_runtime']), 'hidden' => self::truth($row['plugin_hidden']),
            'updated_at' => (string) $row['updated_at'],
        ];
    }

    /** @param array<string, mixed>|false $row @return array<string, mixed>|null */
    private static function trigger(array|false $row): ?array
    {
        if ($row === false) {
            return null;
        }
        foreach (['filter', 'args', 'state', 'history'] as $key) {
            $row[$key] = json_decode((string) $row[$key], true, 64, JSON_THROW_ON_ERROR);
        }
        foreach (['script_id', 'cooldown_minutes', 'fired', 'revision'] as $key) {
            $row[$key] = (int) $row[$key];
        }
        $row['last_fired_gamets'] = $row['last_fired_gamets'] === null ? null : (int) $row['last_fired_gamets'];
        foreach (['once', 'plugin_hidden', 'script_hidden'] as $key) {
            $row[$key] = self::truth($row[$key]);
        }

        return $row;
    }

    private static function truth(mixed $value): bool
    {
        return in_array($value, [true, 't', 'true', '1', 1], true);
    }

    private static function object(array $value): string
    {
        return $value === [] ? '{}' : self::json($value);
    }

    private static function json(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    }
}
