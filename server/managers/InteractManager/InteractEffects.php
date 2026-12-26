<?php

/**
 * Code-owned Fallout 4 Interact recipe effect registry.
 *
 * Registers the three Fallout 4 restorative treatment effects a stored recipe may name:
 * heal (Health points), restore_limbs (crippled limb condition), and cure_rads (Rads removed).
 * Non-restorative effects require the InteractPlanner / InteractRuns subsystem (follow-up C-14).
 *
 * The bounds live here and mirror client/src/fallout/flat/flat_interact_recipe.hpp 1:1.
 */
declare(strict_types=1);

namespace Synth\Managers\InteractManager;

final class InteractEffects
{
    public const VERSION = 1;

    /** Largest accepted witness delta above the requested magnitude. */
    public const OBSERVED_EPSILON = 0.05;

    /** Target kinds a recipe or step may name. @var list<string> */
    public const TARGET_KINDS = ['living', 'dead', 'object', 'self'];

    /** @var list<string> */
    public const EVIDENCE_KINDS = ['actor_value'];

    /** @var list<string> */
    public const CATEGORIES = ['restorative'];

    /**
     * Fallout 4 Interact recipe effect catalog.
     *
     * @var array<string, array{
     *     min: int|float,
     *     max: int|float,
     *     whole: bool,
     *     target: string,
     *     alive: bool,
     *     category: string,
     *     evidence: string,
     *     actor_value: string,
     *     about: string
     * }>
     */
    private const EFFECTS = [
        'heal' => [
            'min' => 1, 'max' => 100, 'whole' => false, 'target' => 'living', 'alive' => true,
            'category' => 'restorative', 'evidence' => 'actor_value', 'actor_value' => 'health',
            'about' => 'restores %s Health',
        ],
        'restore_limbs' => [
            'min' => 1, 'max' => 100, 'whole' => false, 'target' => 'living', 'alive' => true,
            'category' => 'restorative', 'evidence' => 'actor_value', 'actor_value' => 'limbs',
            'about' => 'mends crippled limbs by %s',
        ],
        'cure_rads' => [
            'min' => 1, 'max' => 100, 'whole' => false, 'target' => 'living', 'alive' => true,
            'category' => 'restorative', 'evidence' => 'actor_value', 'actor_value' => 'rads',
            'about' => 'removes %s Rads',
        ],
    ];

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
     * Returns every registered Fallout 4 recipe effect name in catalog order.
     *
     * @return list<string>
     */
    public static function names(): array
    {
        return array_keys(self::EFFECTS);
    }

    /**
     * Returns every registered Fallout 4 recipe effect definition keyed by name.
     *
     * @return array<string, array{name: string, min: int|float, max: int|float, whole: bool, target: string, alive: bool, category: string, evidence: string, actor_value: string, about: string, version: int}>
     */
    public static function all(): array
    {
        $catalog = [];
        foreach (self::EFFECTS as $name => $entry) {
            $catalog[$name] = self::hydrate($name, $entry);
        }

        return $catalog;
    }

    /**
     * Returns the registered declaration, or null for an unknown effect name.
     *
     * @return array{name: string, min: int|float, max: int|float, whole: bool, target: string, alive: bool, category: string, evidence: string, actor_value: string, about: string, version: int}|null
     */
    public static function definition(string $name): ?array
    {
        $entry = self::EFFECTS[$name] ?? null;

        return $entry === null ? null : self::hydrate($name, $entry);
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
     * Returns the actor value witnessed by an effect, or null.
     */
    public static function actorValue(string $name): ?string
    {
        $value = self::EFFECTS[$name]['actor_value'] ?? '';

        return $value === '' ? null : $value;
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
     * @param array{min: int|float, max: int|float, whole: bool, target: string, alive: bool, category: string, evidence: string, actor_value: string, about: string} $entry
     * @return array{name: string, min: int|float, max: int|float, whole: bool, target: string, alive: bool, category: string, evidence: string, actor_value: string, about: string, version: int}
     */
    private static function hydrate(string $name, array $entry): array
    {
        return [
            'name' => $name,
            'min' => $entry['min'],
            'max' => $entry['max'],
            'whole' => $entry['whole'],
            'target' => $entry['target'],
            'alive' => $entry['alive'],
            'category' => $entry['category'],
            'evidence' => $entry['evidence'],
            'actor_value' => $entry['actor_value'],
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
