<?php

declare(strict_types=1);

namespace Synth\Managers\ConfigManager;

/**
 * The runtime configuration projection: the effective settings under their legacy names, in the order the runtime
 * loads them (conf.sample.php < conf.php < general settings < connector, player, narrator and profile values), plus the
 * per-request values legacy code keeps beside them. It is the store behind the \Synth\Bootstrap accessors and replaces
 * $GLOBALS there: the runtime session installs nothing in the global scope.
 *
 * Legacy files that still run at global scope (api/v2/pipeline.php and the Native/ files)
 * create plain variables. While a global variable of a name exists it is the live value of that name: reads, writes
 * and references go to it, so a value written either way is read either way, exactly as when both were $GLOBALS.
 * Everything else lives only here.
 */
final class RuntimeConfig
{
    /** @var array<string, mixed> */
    private static array $values = [];

    /** A reference to the live value of a name (created as null in the projection when it does not exist). */
    public static function &slot(string $name): mixed
    {
        if (array_key_exists($name, $GLOBALS)) {
            $ref = &$GLOBALS[$name];
        } else {
            $ref = &self::$values[$name];
        }

        return $ref;
    }

    /** The value of a name, or $default when it is missing or null. */
    public static function get(string $name, mixed $default = null): mixed
    {
        if (array_key_exists($name, $GLOBALS)) {
            return $GLOBALS[$name] ?? $default;
        }

        return self::$values[$name] ?? $default;
    }

    /** The name exists, even with a null value. */
    public static function exists(string $name): bool
    {
        return array_key_exists($name, $GLOBALS) || array_key_exists($name, self::$values);
    }

    public static function set(string $name, mixed $value): void
    {
        $ref = &self::slot($name);
        $ref = $value;
    }

    /** The name becomes a reference to the caller's variable. */
    public static function bind(string $name, mixed &$source): void
    {
        if (array_key_exists($name, $GLOBALS)) {
            $GLOBALS[$name] = &$source;
        } else {
            self::$values[$name] = &$source;
        }
    }

    /** Removes the name everywhere, so a legacy global of the same name cannot leave an older value behind. */
    public static function forget(string $name): void
    {
        unset($GLOBALS[$name], self::$values[$name]);
    }

    /**
     * Every live value by name (the projection with the legacy globals over it), for legacy functions that take the
     * whole settings map, such as buildDynamicBiography() or a save-and-restore of some names.
     *
     * @return array<string, mixed>
     */
    public static function snapshot(): array
    {
        return array_replace(self::$values, $GLOBALS);
    }

    /** Forgets the projection (not the legacy globals). For tests that start a new runtime session. */
    public static function reset(): void
    {
        self::$values = [];
    }
}
