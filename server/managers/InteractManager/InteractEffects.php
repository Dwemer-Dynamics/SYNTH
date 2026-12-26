<?php

/**
 * Code-owned Fallout 4 Interact effect registry: every verified effect name, its bounds,
 * and the evidence a receipt must carry.
 *
 * Registers the three Fallout 4 restorative treatment effects with verified native executors:
 * heal (Health points), restore_limbs (crippled limb condition), and cure_rads (Rads removed).
 * The bounds live here and mirror client/src/fallout/flat/flat_interact_recipe.hpp 1:1.
 * A plugin-reported result is not an effect and is not registered here.
 */
declare(strict_types=1);

namespace Synth\Managers\InteractManager;

final class InteractEffects
{
    public const VERSION = 1;

    /** Largest accepted witness delta above the requested magnitude. */
    public const OBSERVED_EPSILON = 0.05;

    /** Longest duration in seconds a timed step may ask for. */
    public const MAX_DURATION = 60;

    /** Target kinds a plan or run names. A definition may also say "actor" (living or dead) or "any". @var list<string> */
    public const TARGET_KINDS = ['living', 'dead', 'object', 'self'];

    /** @var list<string> */
    public const EVIDENCE_KINDS = ['actor_value', 'active_effect', 'state', 'inventory', 'position', 'visual', 'none'];

    /** @var list<string> */
    public const NEEDS = ['none', 'item'];

    /** @var list<string> */
    public const DIRECTIONS = ['', 'toward', 'away', 'up', 'left', 'right', 'forward', 'back', 'down'];

    /** @var list<string> */
    public const AXES = ['', 'x', 'y', 'z'];

    /** @var list<string> */
    public const STATE_FIELDS = [
        'dead', 'disabled', 'locked', 'lock_level', 'open', 'in_combat', 'staggered', 'commanded',
        'destruction_stage', 'scale', 'has_effect', 'equipped', 'deleted',
    ];

    /** @var list<string> */
    public const INVENTORY_OWNERS = ['player', 'target', 'world'];

    /**
     * Verified Fallout 4 Interact effect catalog.
     *
     * @var array<string, array{
     *     min: int|float,
     *     max: int|float,
     *     whole: bool,
     *     target: string,
     *     needs: string,
     *     alive: bool,
     *     timed: bool,
     *     evidence: string,
     *     evidence_also: list<string>,
     *     actor_value: string,
     *     about: string
     * }>
     */
    private const EFFECTS = [
        'heal' => [
            'min' => 1, 'max' => 100, 'whole' => false, 'target' => 'living', 'needs' => 'none',
            'alive' => true, 'timed' => false, 'evidence' => 'actor_value', 'evidence_also' => [],
            'actor_value' => 'health', 'about' => 'restores %s Health',
        ],
        'restore_limbs' => [
            'min' => 1, 'max' => 100, 'whole' => false, 'target' => 'living', 'needs' => 'none',
            'alive' => true, 'timed' => false, 'evidence' => 'actor_value', 'evidence_also' => [],
            'actor_value' => 'limbs', 'about' => 'mends crippled limbs by %s',
        ],
        'cure_rads' => [
            'min' => 1, 'max' => 100, 'whole' => false, 'target' => 'living', 'needs' => 'none',
            'alive' => true, 'timed' => false, 'evidence' => 'actor_value', 'evidence_also' => [],
            'actor_value' => 'rads', 'about' => 'removes %s Rads',
        ],
    ];

    /** Effects a stored composition may name: the verified restorative treatments. @var list<string> */
    private const COMPOSABLE = ['heal', 'restore_limbs', 'cure_rads'];

    /** Actor value effects that raise the value; cure_rads lowers Rads. @var list<string> */
    private const RAISES = ['heal', 'restore_limbs'];

    /**
     * Returns 'registered' or 'unknown' for one effect name.
     */
    public static function status(string $name): string
    {
        return isset(self::EFFECTS[$name]) ? 'registered' : 'unknown';
    }

    /**
     * Returns every registered Fallout 4 effect name in catalog order.
     *
     * @return list<string>
     */
    public static function names(): array
    {
        return array_keys(self::EFFECTS);
    }

    /**
     * Returns the registered declaration, or null for an unknown effect name.
     *
     * @return array{name: string, min: int|float, max: int|float, whole: bool, target: string, needs: string, alive: bool, timed: bool, evidence: string, evidence_also: list<string>, actor_value: string, composable: bool, about: string, version: int}|null
     */
    public static function definition(string $name): ?array
    {
        $entry = self::EFFECTS[$name] ?? null;

        return $entry === null ? null : self::hydrate($name, $entry);
    }

    /**
     * Tells whether a stored composition may name this effect.
     */
    public static function composable(string $name): bool
    {
        return in_array($name, self::COMPOSABLE, true);
    }

    /**
     * Tells whether an effect may touch one target kind (living, dead, object or self).
     */
    public static function allowsTarget(string $name, string $targetKind): bool
    {
        $definition = self::definition($name);
        if ($definition === null || !in_array($targetKind, self::TARGET_KINDS, true)) {
            return false;
        }
        $target = $definition['target'];

        return $target === $targetKind
            || $target === 'any'
            || ($target === 'actor' && ($targetKind === 'living' || $targetKind === 'dead'));
    }

    /**
     * Tells whether a before/after pair is a plausible change within the requested magnitude plus epsilon.
     */
    public static function plausibleChange(string $effect, mixed $before, mixed $after, int|float $value): bool
    {
        $before = self::finiteNumber($before);
        $after = self::finiteNumber($after);
        $definition = self::definition($effect);
        if ($before === null || $after === null || $definition === null || !is_finite((float) $value)
            || $value < $definition['min'] || $value > $definition['max']) {
            return false;
        }
        if ($before < -1000000 || $after < -1000000 || $before > 1000000 || $after > 1000000) {
            return false;
        }
        $delta = in_array($effect, self::RAISES, true) ? ($after - $before) : ($before - $after);

        return $delta > 0 && $delta <= (float) $value + self::OBSERVED_EPSILON;
    }

    /**
     * Checks the evidence of one applied step and returns it in the form the receipt stores, or null.
     *
     * Restorative actor value evidence is stored in its canonical shape {av, before, after}, so a
     * repeated composition receipt compares equal.
     *
     * @param array<string, mixed> $step
     * @param array<string, mixed>|null $observed The parsed evidence object from the receipt.
     * @param array<string, mixed>|null $item
     * @return array<string, mixed>|null
     */
    public static function acceptedEvidence(array $step, ?array $observed, ?array $item = null): ?array
    {
        $effect = is_string($step['effect'] ?? null) ? $step['effect'] : '';
        $definition = self::definition($effect);
        $value = $step['value'] ?? null;
        if ($definition === null || $observed === null || (!is_int($value) && !is_float($value))) {
            return null;
        }
        $kind = $observed['kind'] ?? 'actor_value';
        if (!in_array($kind, [$definition['evidence'], ...$definition['evidence_also']], true)) {
            return null;
        }

        return match ($kind) {
            'actor_value' => self::actorValueEvidence($definition, $observed, $value),
            default => null,
        };
    }

    /**
     * Stores a whole finite float (including -0.0) as an int so an unchanged edit or repeated receipt compares equal.
     */
    public static function canonicalNumber(int|float $value): int|float
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_finite($value) && floor($value) === $value && abs($value) <= 1000000) {
            return (int) $value;
        }

        return $value;
    }

    /**
     * Checks actor value evidence: a restorative treatment must move its actor value in the expected direction
     * within the requested value plus OBSERVED_EPSILON.
     *
     * @param array<string, mixed> $definition
     * @param array<string, mixed> $observed
     * @return array<string, mixed>|null
     */
    private static function actorValueEvidence(array $definition, array $observed, int|float $value): ?array
    {
        $name = $definition['name'];
        $before = self::finiteNumber($observed['before'] ?? null);
        $after = self::finiteNumber($observed['after'] ?? null);
        if (($observed['av'] ?? null) !== $definition['actor_value'] || $before === null || $after === null) {
            return null;
        }
        if (!self::plausibleChange($name, $observed['before'], $observed['after'], $value)) {
            return null;
        }

        return [
            'av' => $definition['actor_value'],
            'before' => self::canonicalNumber($observed['before']),
            'after' => self::canonicalNumber($observed['after']),
        ];
    }

    /**
     * @param array{min: int|float, max: int|float, whole: bool, target: string, needs: string, alive: bool, timed: bool, evidence: string, evidence_also: list<string>, actor_value: string, about: string} $entry
     * @return array{name: string, min: int|float, max: int|float, whole: bool, target: string, needs: string, alive: bool, timed: bool, evidence: string, evidence_also: list<string>, actor_value: string, composable: bool, about: string, version: int}
     */
    private static function hydrate(string $name, array $entry): array
    {
        return [
            'name' => $name,
            'min' => $entry['min'],
            'max' => $entry['max'],
            'whole' => $entry['whole'],
            'target' => $entry['target'],
            'needs' => $entry['needs'],
            'alive' => $entry['alive'],
            'timed' => $entry['timed'],
            'evidence' => $entry['evidence'],
            'evidence_also' => $entry['evidence_also'],
            'actor_value' => $entry['actor_value'],
            'composable' => in_array($name, self::COMPOSABLE, true),
            'about' => $entry['about'],
            'version' => self::VERSION,
        ];
    }

    private static function finiteNumber(mixed $value): ?float
    {
        if (!is_int($value) && !is_float($value)) {
            return null;
        }
        if (!is_finite((float) $value)) {
            return null;
        }

        return (float) $value;
    }
}
