<?php

/**
 * The scripts and triggers an extension ships in the files its manifest names under `content`, and keeping the library in step.
 *
 * `content.scripts` is {"scripts": [{name, description, params, program}]}. Each one is stored as "<extension id>.<name>".
 * `content.triggers` is {"triggers": [{script, event, filter, args, cooldown_minutes, once}]}, naming the extension's own scripts.
 *
 * sync() makes the library match the enabled extensions: it stores what they ship, hides what a disabled one added, and gives the
 * loaded playthrough each trigger it lacks. A trigger the player switched off stays off. What an extension made while running is
 * kept. A trigger this playthrough cannot take yet (an NPC it has not met) is logged and tried again later.
 */
declare(strict_types=1);

namespace Synth\Managers\AutomationManager;

use InvalidArgumentException;
use Synth\Core\Entities\System\AutomationLibrary;
use Synth\Managers\ExtensionManager\ExtensionManager;
use Throwable;

final class PluginAutomations
{
    private const MAX_FILE_BYTES = 1048576;
    private const RESYNC_SECONDS = 60;
    private const SCRIPT_KEYS = ['name', 'description', 'params', 'program'];
    private const TRIGGER_KEYS = ['script', 'event', 'filter', 'args', 'cooldown_minutes', 'once'];

    /** The playthrough and time of this process's last sync. @var array{0: string, 1: float}|null */
    private static ?array $synced = null;

    /** The library name of an extension's script. */
    public static function scriptName(string $plugin, string $name): string
    {
        return "{$plugin}.{$name}";
    }

    /**
     * Reads and checks what a manifest's `content` names. One problem refuses all of it.
     *
     * @param array<string, mixed> $manifest a valid manifest
     * @return array{scripts: list<array<string, mixed>>, triggers: list<array<string, mixed>>, problems: list<string>}
     */
    public static function read(string $folder, array $manifest): array
    {
        $problems = [];
        $content = $manifest['content'] ?? [];
        $scripts = self::entries($folder, $content['scripts'] ?? null, 'scripts', self::SCRIPT_KEYS, $problems, self::script(...), []);
        $triggers = self::entries($folder, $content['triggers'] ?? null, 'triggers', self::TRIGGER_KEYS, $problems, self::trigger(...), $scripts);

        return ['scripts' => $problems === [] ? array_values($scripts) : [], 'triggers' => $problems === [] ? array_values($triggers) : [], 'problems' => $problems];
    }

    /** sync(), at most once a minute in one process while the same playthrough stays loaded. */
    public static function keepInStep(string $playthrough): void
    {
        if (self::$synced === null || self::$synced[0] !== $playthrough || microtime(true) - self::$synced[1] >= self::RESYNC_SECONDS) {
            self::$synced = [$playthrough, microtime(true)];
            self::sync(ExtensionManager::instance());
        }
    }

    /**
     * After an extension was switched, so the page is right at once. The switch has already happened, so this never fails it; the
     * automations worker catches up. An extension without the permission needs no database here.
     */
    public static function switched(ExtensionManager $manager, string $plugin, callable $bootDatabase, bool $forget = false): void
    {
        if (!$manager->mayAutomate($plugin)) {
            return;
        }
        try {
            $bootDatabase();
            if ($forget) {
                AutomationLibrary::forgetPlugin($plugin);
            }
            self::sync($manager);
        } catch (Throwable $error) {
            self::log($plugin, 'switched, but its automations are not in step yet: '.$error::class, \Synth\Lib\Logger::WARN);
        }
    }

    /** Never throws: an extension that cannot be read or stored is logged, and the others still go through. */
    public static function sync(ExtensionManager $manager): void
    {
        try {
            $enabled = $manager->automationContent();
            foreach (array_diff(AutomationLibrary::pluginsWithScripts(), array_keys($enabled)) as $plugin) {
                AutomationLibrary::hidePlugin($plugin, true);
            }
            $playthrough = $enabled === [] ? null : Scripts::playthrough();
            foreach ($enabled as $plugin => $content) {
                try {
                    self::store((string) $plugin, $content);
                    if ($playthrough !== null) {
                        self::install($playthrough, (string) $plugin, $content['triggers']);
                    }
                } catch (Throwable $error) {
                    self::log((string) $plugin, 'not stored: '.$error::class, \Synth\Lib\Logger::WARN);
                }
            }
        } catch (Throwable $error) {
            self::log('extensions', 'not in step: '.$error::class, \Synth\Lib\Logger::WARN);
        }
    }

    /** A script_finished filter names the extension's own script; the library knows it with the extension's id. */
    public static function ownFilter(string $plugin, string $event, array $filter): array
    {
        return $event === 'script_finished' && is_string($filter['script'] ?? null)
            ? ['script' => self::scriptName($plugin, trim($filter['script']))] + $filter : $filter;
    }

    /** Makes one enabled extension's part of the library match its files. @param array{scripts: list<array<string, mixed>>, triggers: list<array<string, mixed>>} $content */
    private static function store(string $plugin, array $content): void
    {
        $shipped = [];
        foreach ($content['scripts'] as $script) {
            $name = self::scriptName($plugin, $script['name']);
            $shipped[mb_strtolower($name)] = ['name' => $name] + $script;
        }
        AutomationLibrary::hidePlugin($plugin, false);
        AutomationLibrary::dropPluginTriggers($plugin, array_column($content['triggers'], 'key'));
        foreach (AutomationLibrary::pluginScripts($plugin) as $row) {
            $key = mb_strtolower($row['name']);
            if ($row['runtime']) {
                if (isset($shipped[$key])) {
                    self::log($plugin, "the script {$row['name']} was saved while running, so the shipped one is left out");
                    unset($shipped[$key]);
                }
            } elseif (!isset($shipped[$key])) {
                AutomationLibrary::deleteScript($row['id']);
            } elseif (self::sorted(array_intersect_key($row, $shipped[$key])) === self::sorted($shipped[$key])) {
                unset($shipped[$key]);
            }
        }
        foreach ($shipped as $script) {
            if (AutomationLibrary::saveScript($script, true, $plugin) === null) {
                self::log($plugin, "the name {$script['name']} is taken");
            }
        }
    }

    /** Gives the playthrough each shipped trigger it lacks. @param list<array<string, mixed>> $triggers */
    private static function install(string $playthrough, string $plugin, array $triggers): void
    {
        $held = $triggers === [] ? [] : array_column(AutomationLibrary::pluginTriggers($playthrough, $plugin), 'plugin_key');
        $missing = array_filter($triggers, static fn (array $trigger): bool => !in_array($trigger['key'], $held, true));
        $names = $missing === [] ? null : Scripts::names($playthrough);
        foreach ($missing as $trigger) {
            try {
                ScriptTriggers::add($playthrough, $names, $trigger['event'], self::ownFilter($plugin, $trigger['event'], $trigger['filter']),
                    self::scriptName($plugin, $trigger['script']), $trigger['args'], $trigger['once'], $trigger['cooldown_minutes'], ['id' => $plugin, 'key' => $trigger['key']]);
            } catch (InvalidArgumentException $refused) {
                self::log($plugin, "the trigger for {$trigger['script']} on {$trigger['event']} is not added yet: ".mb_substr($refused->getMessage(), 0, 200));
            }
        }
    }

    /**
     * The checked entries of one content file, by a key no two entries share.
     *
     * @param list<string> $keys
     * @param list<string> $problems
     * @param callable(array<string, mixed>, array<string, array<string, mixed>>): array{0: string, 1: array<string, mixed>} $check
     * @param array<string, array<string, mixed>> $scripts
     * @return array<string, array<string, mixed>>
     */
    private static function entries(string $folder, ?string $path, string $list, array $keys, array &$problems, callable $check, array $scripts): array
    {
        if ($path === null) {
            return [];
        }
        $file = realpath($folder.'/'.$path);
        $root = realpath($folder);
        if ($file === false || $root === false || !is_file($file) || !str_starts_with($file, $root.DIRECTORY_SEPARATOR) || filesize($file) > self::MAX_FILE_BYTES) {
            $problems[] = "{$path} must be a file inside the extension, up to 1 MB.";

            return [];
        }
        $data = json_decode((string) file_get_contents($file), true, 64);
        $rows = is_array($data) && array_keys($data) === [$list] ? $data[$list] : null;
        if (!is_array($rows) || !array_is_list($rows)) {
            $problems[] = "{$path} must hold {\"{$list}\": [...]}.";

            return [];
        }
        $checked = [];
        foreach ($rows as $index => $row) {
            try {
                if (!is_array($row) || array_is_list($row)) {
                    throw new InvalidArgumentException('must be an object.');
                }
                $unknown = array_diff(array_keys($row), $keys);
                if ($unknown !== []) {
                    throw new InvalidArgumentException('unknown fields '.implode(', ', $unknown).'; use '.implode(', ', $keys).'.');
                }
                [$key, $entry] = $check($row, $scripts);
                if (isset($checked[$key])) {
                    throw new InvalidArgumentException('repeats an earlier one.');
                }
                $checked[$key] = $entry;
            } catch (InvalidArgumentException $error) {
                $problems[] = "{$path} {$list}[{$index}]: {$error->getMessage()}";
            }
        }

        return $checked;
    }

    /** @param array<string, mixed> $row @return array{0: string, 1: array<string, mixed>} */
    private static function script(array $row): array
    {
        if (is_string($row['name'] ?? null) && str_contains($row['name'], '.')) {
            throw new InvalidArgumentException('name must not hold a dot; the extension id is put in front of it.');
        }
        $script = ScriptLibrary::check($row['name'] ?? null, $row['description'] ?? null, $row['params'] ?? null, $row['program'] ?? null, null);

        return [mb_strtolower($script['name']), $script];
    }

    /** @param array<string, mixed> $row @param array<string, array<string, mixed>> $scripts @return array{0: string, 1: array<string, mixed>} */
    private static function trigger(array $row, array $scripts): array
    {
        $own = static fn (mixed $name, string $field): array => (is_string($name) ? $scripts[mb_strtolower(trim($name))] ?? null : null)
            ?? throw new InvalidArgumentException("{$field} must name a script of this extension: ".(implode(', ', array_column($scripts, 'name')) ?: 'it has none').'.');
        $script = $own($row['script'] ?? null, 'script');
        $event = $row['event'] ?? null;
        $filter = $row['filter'] ?? [];
        if ($event === 'script_finished' && is_array($filter) && isset($filter['script'])) {
            $filter['script'] = $own($filter['script'], 'filter.script')['name'];
        }
        $trigger = ['script' => $script['name']] + ScriptTriggers::check($event, $filter, $script, $row['args'] ?? [], $row['once'] ?? null, $row['cooldown_minutes'] ?? null, null);
        // The key names this trigger in every playthrough; a changed one is a new one.
        $key = substr(sha1(self::sorted($trigger)), 0, 16);

        return [$key, $trigger + ['key' => $key]];
    }

    /** One spelling of a value whatever the order of its keys, because jsonb keeps its own. */
    private static function sorted(mixed $value): string
    {
        $sort = static function (mixed $item) use (&$sort): mixed {
            if (is_array($item)) {
                $item = array_map($sort, $item);
                if (!array_is_list($item)) {
                    ksort($item);
                }
            }

            return $item;
        };

        return json_encode($sort($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    }

    /** A state that stays, such as a trigger waiting for an NPC, comes up at every sync, so it is only a debug line. */
    private static function log(string $plugin, string $message, int $level = \Synth\Lib\Logger::DEBUG): void
    {
        \Synth\Lib\Logger::log($level, 'automations', "{$plugin}: {$message}");
    }
}
