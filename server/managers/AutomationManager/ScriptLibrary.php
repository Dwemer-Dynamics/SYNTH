<?php

/**
 * Saved scripts: a named program with typed parameters that can run again with other values, in any playthrough.
 *
 * The program is kept as it was written. {param: "name"} stands for a value anywhere in it. An actor goes in as a name where a
 * name is expected (actor, target, actor_name) and as {actor: name} anywhere else, so one parameter works in both places.
 *
 * Saving checks the whole program with the defaults, and each run checks it again with its own values. Every refusal is an
 * InvalidArgumentException written for the player. A plugin's scripts are named "<plugin id>.<name>" and only it can change them.
 */
declare(strict_types=1);

namespace Synth\Managers\AutomationManager;

use InvalidArgumentException;
use Synth\Core\Entities\System\AutomationLibrary;

final class ScriptLibrary
{
    public const MAX_PARAMS = 10;
    public const TYPES = ['string', 'int', 'float', 'bool', 'actor', 'place'];
    // Keys under which an actor goes in as plain text.
    private const TEXT_KEYS = ['actor', 'target', 'actor_name'];

    /**
     * Checks and stores one of the player's scripts; one of the same name is overwritten only with $replace.
     *
     * @return array{name: string, params: list<string>, replaced: bool}
     */
    public static function save(ScriptNames $names, mixed $name, mixed $description, mixed $params, mixed $program, bool $replace): array
    {
        $script = self::check($name, $description, $params, $program, $names);
        if (str_contains($script['name'], '.')) {
            throw new InvalidArgumentException("A name with a dot belongs to a plugin's script; choose a name without one.");
        }
        $existed = AutomationLibrary::scriptNamed($script['name'], true) !== null;
        if (AutomationLibrary::saveScript($script, $replace) === null) {
            throw new InvalidArgumentException("A saved script is already called \"{$script['name']}\".");
        }

        return ['name' => $script['name'], 'params' => array_column($script['params'], 'name'), 'replaced' => $existed];
    }

    /**
     * A script as it is stored. Without $names, NPC and place names are checked only as names (a plugin's own files).
     *
     * @return array{name: string, description: string, params: list<array<string, mixed>>, program: list<mixed>}
     */
    public static function check(mixed $name, mixed $description, mixed $params, mixed $program, ?ScriptNames $names): array
    {
        $name = self::name($name);
        if ($description !== null && (!is_string($description) || mb_strlen($description) > 300)) {
            throw new InvalidArgumentException('description must be text of up to 300 characters.');
        }
        $params = self::params($params);
        if (!is_array($program) || !array_is_list($program) || $program === []) {
            throw new InvalidArgumentException('program must be a list of at least one step.');
        }
        try {
            (new ScriptValidator($names))->normalize(self::withArguments($params, $program, null));
        } catch (InvalidArgumentException $error) {
            throw new InvalidArgumentException("With the defaults: {$error->getMessage()}");
        }

        return ['name' => $name, 'description' => $description ?? '', 'params' => $params, 'program' => $program];
    }

    /** @return array<string, mixed> the stored script; a disabled plugin's script is not found */
    public static function show(mixed $name): array
    {
        return AutomationLibrary::scriptNamed(self::name($name)) ?? throw new InvalidArgumentException('No saved script has that name.');
    }

    /** Deletes a script and, in every playthrough, the triggers that run it. @return array{name: string, triggers_removed: int} */
    public static function delete(mixed $name): array
    {
        $script = self::show($name);
        if ($script['plugin'] !== null) {
            throw new InvalidArgumentException("{$script['name']} comes with the plugin {$script['plugin']}. Turn the plugin off to take it away.");
        }

        return ['name' => $script['name'], 'triggers_removed' => AutomationLibrary::deleteScript($script['id'])];
    }

    /** A program with values put in for its parameters, defaults for those left out. @param list<array<string, mixed>> $params */
    public static function withArguments(array $params, mixed $program, mixed $args): mixed
    {
        return self::bind($program, array_column($params, 'type', 'name'), self::arguments($params, $args), null);
    }

    /** @param array<string, string> $types @param array<string, mixed> $values */
    private static function bind(mixed $program, array $types, array $values, ?string $key): mixed
    {
        if (!is_array($program)) {
            return $program;
        }
        if (count($program) === 1 && array_key_exists('param', $program)) {
            $name = is_string($program['param']) ? strtolower($program['param']) : '';
            if (!isset($types[$name])) {
                throw new InvalidArgumentException('{param: '.json_encode($program['param']).'} names no parameter; declare it in params.');
            }

            return $types[$name] === 'actor' && !in_array($key, self::TEXT_KEYS, true) ? ['actor' => $values[$name]] : $values[$name];
        }
        $bound = [];
        foreach ($program as $index => $item) {
            $bound[$index] = self::bind($item, $types, $values, is_string($index) ? $index : $key);
        }

        return $bound;
    }

    /** @return list<array{name: string, type: string, default: mixed, description: string}> */
    private static function params(mixed $params): array
    {
        $params ??= [];
        if (!is_array($params) || !array_is_list($params) || count($params) > self::MAX_PARAMS) {
            throw new InvalidArgumentException('params must be a list of up to '.self::MAX_PARAMS.' {name, type, default, description?}.');
        }
        $checked = [];
        foreach ($params as $index => $param) {
            $label = "params[{$index}]";
            if (!is_array($param) || !is_string($param['name'] ?? null) || preg_match('/\A[A-Za-z_][A-Za-z0-9_]{0,31}\z/', $param['name']) !== 1) {
                throw new InvalidArgumentException("{$label}.name must be letters, digits and _ (up to 32).");
            }
            $name = strtolower($param['name']);
            if (isset($checked[$name])) {
                throw new InvalidArgumentException("{$label}: {$name} is declared twice.");
            }
            if (!in_array($param['type'] ?? null, self::TYPES, true)) {
                throw new InvalidArgumentException("{$label}.type must be one of ".implode(', ', self::TYPES).'.');
            }
            if (!array_key_exists('default', $param)) {
                throw new InvalidArgumentException("{$label}.default is needed; it is used when a run leaves {$name} out.");
            }
            $description = $param['description'] ?? '';
            if (!is_string($description) || mb_strlen($description) > 200) {
                throw new InvalidArgumentException("{$label}.description must be text of up to 200 characters.");
            }
            $checked[$name] = ['name' => $name, 'type' => $param['type'], 'default' => self::typed($param['default'], $param['type'], "{$label}.default"),
                'description' => $description];
        }

        return array_values($checked);
    }

    /** Every parameter's value: the one given, or its default. @param list<array<string, mixed>> $params @return array<string, mixed> */
    private static function arguments(array $params, mixed $args): array
    {
        $args ??= [];
        if (!is_array($args) || ($args !== [] && array_is_list($args))) {
            throw new InvalidArgumentException('args must be an object of parameter name and value.');
        }
        $types = array_column($params, 'type', 'name');
        $values = array_column($params, 'default', 'name');
        foreach ($args as $name => $value) {
            $lower = strtolower((string) $name);
            if (!isset($types[$lower])) {
                throw new InvalidArgumentException("args.{$name}: this script has no such parameter; it takes ".(implode(', ', array_keys($types)) ?: 'none').'.');
            }
            $values[$lower] = self::typed($value, $types[$lower], "args.{$name}");
        }

        return $values;
    }

    /** A value of a parameter's type. A whole number is fine as a float, and an actor may be a role ({"role": "nearest"}). */
    private static function typed(mixed $value, string $type, string $label): mixed
    {
        if ($type === 'actor' && is_array($value) && count($value) === 1 && is_string($value['role'] ?? null) && isset(ScriptNames::ROLES[$value['role']])) {
            return $value;
        }
        $ok = match ($type) {
            'int' => is_int($value),
            'float' => is_int($value) || is_float($value),
            'bool' => is_bool($value),
            'string' => is_string($value) && mb_strlen($value) <= ScriptValidator::MAX_TEXT,
            default => is_string($value) && trim($value) !== '' && mb_strlen($value) <= 120,
        };
        if (!$ok) {
            throw new InvalidArgumentException("{$label} must be ".match ($type) {
                'int' => 'a whole number', 'float' => 'a number', 'bool' => 'true or false', 'string' => 'text',
                'actor' => "an NPC's name, or {\"role\": \"".implode('" | "', array_keys(ScriptNames::ROLES)).'"}', default => 'a place name',
            }.'.');
        }

        return $type === 'float' ? (float) $value : $value;
    }

    /** 1 to 40 letters, digits, spaces, _, ' or -; a plugin's script starts with "<plugin id>.". */
    private static function name(mixed $name): string
    {
        if (!is_string($name) || preg_match('/\A(?:[a-z][a-z0-9]*(?:-[a-z0-9]+)*\.)?[\p{L}\p{N} _\'-]{1,40}\z/u', trim($name)) !== 1) {
            throw new InvalidArgumentException('name must be 1 to 40 letters, digits, spaces, _ or -.');
        }

        return trim($name);
    }
}
