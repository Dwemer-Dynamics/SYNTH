<?php

/**
 * Code-owned Fallout 4 Interact effect registry, ported from CHIM 4 InteractEffects.
 *
 * Registers every Fallout 4-applicable effect from CHIM 4's catalog (restorative/survival,
 * damage/elemental/combat, buffs/debuffs, AI/behavioral/social, and equipment/physical),
 * omitting Skyrim-only magic/undead concepts (soul_trap, reanimate, banish, turn_undead,
 * ethereal, *_magicka, cast_selected_magic, magic, dispel).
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

    /** Longest duration in seconds a timed step may ask for. */
    public const MAX_DURATION = 60;

    /** Target kinds a recipe or step may name. @var list<string> */
    public const TARGET_KINDS = ['living', 'dead', 'object', 'self'];

    /** @var list<string> */
    public const EVIDENCE_KINDS = ['actor_value', 'state', 'position', 'none'];

    /** @var list<string> */
    public const CATEGORIES = ['restorative', 'combat', 'buff_debuff', 'social_ai', 'equipment', 'physical'];

    /** @var list<string> */
    public const DIRECTIONS = ['', 'toward', 'away', 'up', 'left', 'right', 'forward', 'back', 'down'];

    /** @var list<string> */
    public const AXES = ['', 'x', 'y', 'z'];

    /**
     * Fallout 4 Interact effect catalog.
     *
     * @var array<string, array{
     *     min: int|float,
     *     max: int|float,
     *     whole: bool,
     *     target: string,
     *     alive: bool,
     *     timed: bool,
     *     directional: bool,
     *     axial: bool,
     *     category: string,
     *     evidence: string,
     *     actor_value: string,
     *     about: string
     * }>
     */
    private const EFFECTS = [
        // Restorative / Survival
        'heal' => [
            'min' => 1, 'max' => 100, 'whole' => false, 'target' => 'living', 'alive' => true,
            'timed' => false, 'directional' => false, 'axial' => false,
            'category' => 'restorative', 'evidence' => 'actor_value', 'actor_value' => 'health',
            'about' => 'restores %s Health',
        ],
        'restore_limbs' => [
            'min' => 1, 'max' => 100, 'whole' => false, 'target' => 'living', 'alive' => true,
            'timed' => false, 'directional' => false, 'axial' => false,
            'category' => 'restorative', 'evidence' => 'actor_value', 'actor_value' => 'limbs',
            'about' => 'mends crippled limbs by %s',
        ],
        'restore_ap' => [
            'min' => 1, 'max' => 100, 'whole' => false, 'target' => 'living', 'alive' => true,
            'timed' => false, 'directional' => false, 'axial' => false,
            'category' => 'restorative', 'evidence' => 'actor_value', 'actor_value' => 'action_points',
            'about' => 'restores %s Action Points',
        ],
        'cure_rads' => [
            'min' => 1, 'max' => 100, 'whole' => false, 'target' => 'living', 'alive' => true,
            'timed' => false, 'directional' => false, 'axial' => false,
            'category' => 'restorative', 'evidence' => 'actor_value', 'actor_value' => 'rads',
            'about' => 'removes %s Rads',
        ],
        'add_rads' => [
            'min' => 1, 'max' => 100, 'whole' => false, 'target' => 'living', 'alive' => true,
            'timed' => false, 'directional' => false, 'axial' => false,
            'category' => 'restorative', 'evidence' => 'actor_value', 'actor_value' => 'rads',
            'about' => 'applies %s Rads',
        ],
        'neutralize_poison' => [
            'min' => 0, 'max' => 0, 'whole' => true, 'target' => 'living', 'alive' => true,
            'timed' => false, 'directional' => false, 'axial' => false,
            'category' => 'restorative', 'evidence' => 'state', 'actor_value' => 'poison_resistance',
            'about' => 'neutralizes poison',
        ],
        'extinguish' => [
            'min' => 0, 'max' => 0, 'whole' => true, 'target' => 'living', 'alive' => true,
            'timed' => false, 'directional' => false, 'axial' => false,
            'category' => 'restorative', 'evidence' => 'state', 'actor_value' => 'fire_resistance',
            'about' => 'extinguishes flames',
        ],

        // Damage / Elemental / Combat
        'injure' => [
            'min' => 1, 'max' => 100, 'whole' => false, 'target' => 'living', 'alive' => true,
            'timed' => false, 'directional' => false, 'axial' => false,
            'category' => 'combat', 'evidence' => 'actor_value', 'actor_value' => 'health',
            'about' => 'deals %s Health damage',
        ],
        'poison' => [
            'min' => 1, 'max' => 10, 'whole' => false, 'target' => 'living', 'alive' => true,
            'timed' => true, 'directional' => false, 'axial' => false,
            'category' => 'combat', 'evidence' => 'actor_value', 'actor_value' => 'health',
            'about' => 'inflicts %s poison damage',
        ],
        'burning' => [
            'min' => 1, 'max' => 10, 'whole' => false, 'target' => 'living', 'alive' => true,
            'timed' => true, 'directional' => false, 'axial' => false,
            'category' => 'combat', 'evidence' => 'actor_value', 'actor_value' => 'health',
            'about' => 'inflicts %s fire damage',
        ],
        'shock' => [
            'min' => 1, 'max' => 10, 'whole' => false, 'target' => 'living', 'alive' => true,
            'timed' => true, 'directional' => false, 'axial' => false,
            'category' => 'combat', 'evidence' => 'actor_value', 'actor_value' => 'health',
            'about' => 'inflicts %s electrical damage',
        ],
        'frost' => [
            'min' => 1, 'max' => 10, 'whole' => false, 'target' => 'living', 'alive' => true,
            'timed' => true, 'directional' => false, 'axial' => false,
            'category' => 'combat', 'evidence' => 'actor_value', 'actor_value' => 'health',
            'about' => 'inflicts %s cryo damage',
        ],
        'drain_ap' => [
            'min' => 1, 'max' => 10, 'whole' => false, 'target' => 'living', 'alive' => true,
            'timed' => true, 'directional' => false, 'axial' => false,
            'category' => 'combat', 'evidence' => 'actor_value', 'actor_value' => 'action_points',
            'about' => 'drains %s Action Points',
        ],
        'absorb_health' => [
            'min' => 1, 'max' => 10, 'whole' => false, 'target' => 'living', 'alive' => true,
            'timed' => true, 'directional' => false, 'axial' => false,
            'category' => 'combat', 'evidence' => 'actor_value', 'actor_value' => 'health',
            'about' => 'transfers %s Health to player',
        ],
        'absorb_ap' => [
            'min' => 1, 'max' => 10, 'whole' => false, 'target' => 'living', 'alive' => true,
            'timed' => true, 'directional' => false, 'axial' => false,
            'category' => 'combat', 'evidence' => 'actor_value', 'actor_value' => 'action_points',
            'about' => 'transfers %s Action Points to player',
        ],
        'stagger' => [
            'min' => 0, 'max' => 1, 'whole' => false, 'target' => 'living', 'alive' => true,
            'timed' => false, 'directional' => false, 'axial' => false,
            'category' => 'combat', 'evidence' => 'state', 'actor_value' => '',
            'about' => 'staggers the target',
        ],
        'knockdown' => [
            'min' => 1, 'max' => 1, 'whole' => true, 'target' => 'living', 'alive' => true,
            'timed' => false, 'directional' => false, 'axial' => false,
            'category' => 'combat', 'evidence' => 'state', 'actor_value' => '',
            'about' => 'knocks down the target',
        ],
        'paralysis' => [
            'min' => 1, 'max' => 1, 'whole' => true, 'target' => 'living', 'alive' => true,
            'timed' => true, 'directional' => false, 'axial' => false,
            'category' => 'combat', 'evidence' => 'state', 'actor_value' => 'paralysis',
            'about' => 'paralyzes the target',
        ],
        'release_paralysis' => [
            'min' => 0, 'max' => 0, 'whole' => true, 'target' => 'living', 'alive' => true,
            'timed' => false, 'directional' => false, 'axial' => false,
            'category' => 'combat', 'evidence' => 'state', 'actor_value' => 'paralysis',
            'about' => 'releases paralysis',
        ],
        'kill' => [
            'min' => 0, 'max' => 0, 'whole' => true, 'target' => 'living', 'alive' => true,
            'timed' => false, 'directional' => false, 'axial' => false,
            'category' => 'combat', 'evidence' => 'state', 'actor_value' => '',
            'about' => 'kills the target',
        ],

        // Buffs / Debuffs
        'slow' => [
            'min' => 1, 'max' => 50, 'whole' => false, 'target' => 'living', 'alive' => true,
            'timed' => true, 'directional' => false, 'axial' => false,
            'category' => 'buff_debuff', 'evidence' => 'actor_value', 'actor_value' => 'speed_mult',
            'about' => 'reduces movement speed by %s%%',
        ],
        'haste' => [
            'min' => 1, 'max' => 50, 'whole' => false, 'target' => 'living', 'alive' => true,
            'timed' => true, 'directional' => false, 'axial' => false,
            'category' => 'buff_debuff', 'evidence' => 'actor_value', 'actor_value' => 'speed_mult',
            'about' => 'increases movement speed by %s%%',
        ],
        'fortify_armor' => [
            'min' => 1, 'max' => 100, 'whole' => false, 'target' => 'living', 'alive' => true,
            'timed' => true, 'directional' => false, 'axial' => false,
            'category' => 'buff_debuff', 'evidence' => 'actor_value', 'actor_value' => 'damage_resistance',
            'about' => 'boosts Damage Resistance by %s',
        ],
        'weaken_armor' => [
            'min' => 1, 'max' => 100, 'whole' => false, 'target' => 'living', 'alive' => true,
            'timed' => true, 'directional' => false, 'axial' => false,
            'category' => 'buff_debuff', 'evidence' => 'actor_value', 'actor_value' => 'damage_resistance',
            'about' => 'reduces Damage Resistance by %s',
        ],
        'fortify_weapon' => [
            'min' => 1, 'max' => 50, 'whole' => false, 'target' => 'living', 'alive' => true,
            'timed' => true, 'directional' => false, 'axial' => false,
            'category' => 'buff_debuff', 'evidence' => 'actor_value', 'actor_value' => 'attack_damage_mult',
            'about' => 'boosts weapon damage by %s%%',
        ],
        'weaken_weapon' => [
            'min' => 1, 'max' => 50, 'whole' => false, 'target' => 'living', 'alive' => true,
            'timed' => true, 'directional' => false, 'axial' => false,
            'category' => 'buff_debuff', 'evidence' => 'actor_value', 'actor_value' => 'attack_damage_mult',
            'about' => 'reduces weapon damage by %s%%',
        ],

        // AI / Behavioral / Social
        'calm' => [
            'min' => 1, 'max' => 100, 'whole' => false, 'target' => 'living', 'alive' => true,
            'timed' => true, 'directional' => false, 'axial' => false,
            'category' => 'social_ai', 'evidence' => 'state', 'actor_value' => 'aggression',
            'about' => 'calms the target',
        ],
        'fear' => [
            'min' => 1, 'max' => 100, 'whole' => false, 'target' => 'living', 'alive' => true,
            'timed' => true, 'directional' => false, 'axial' => false,
            'category' => 'social_ai', 'evidence' => 'state', 'actor_value' => 'confidence',
            'about' => 'frightens the target',
        ],
        'frenzy' => [
            'min' => 1, 'max' => 100, 'whole' => false, 'target' => 'living', 'alive' => true,
            'timed' => true, 'directional' => false, 'axial' => false,
            'category' => 'social_ai', 'evidence' => 'state', 'actor_value' => 'aggression',
            'about' => 'provokes the target into frenzy',
        ],

        // Equipment / Physical
        'disarm' => [
            'min' => 0, 'max' => 1, 'whole' => true, 'target' => 'living', 'alive' => true,
            'timed' => false, 'directional' => false, 'axial' => false,
            'category' => 'equipment', 'evidence' => 'state', 'actor_value' => '',
            'about' => 'disarms the target',
        ],
        'unequip' => [
            'min' => 1, 'max' => 100, 'whole' => true, 'target' => 'living', 'alive' => true,
            'timed' => false, 'directional' => false, 'axial' => false,
            'category' => 'equipment', 'evidence' => 'state', 'actor_value' => '',
            'about' => 'unequips gear in slot %s',
        ],
        'push' => [
            'min' => 1, 'max' => 10, 'whole' => false, 'target' => 'living', 'alive' => true,
            'timed' => false, 'directional' => true, 'axial' => false,
            'category' => 'physical', 'evidence' => 'position', 'actor_value' => '',
            'about' => 'pushes the target back by %s',
        ],
        'rotate' => [
            'min' => -180, 'max' => 180, 'whole' => false, 'target' => 'living', 'alive' => true,
            'timed' => false, 'directional' => false, 'axial' => true,
            'category' => 'physical', 'evidence' => 'position', 'actor_value' => '',
            'about' => 'turns the target by %s degrees',
        ],
        'move' => [
            'min' => 1, 'max' => 256, 'whole' => false, 'target' => 'living', 'alive' => true,
            'timed' => false, 'directional' => true, 'axial' => false,
            'category' => 'physical', 'evidence' => 'position', 'actor_value' => '',
            'about' => 'repositions the target by %s units',
        ],
        'observe' => [
            'min' => 0, 'max' => 0, 'whole' => true, 'target' => 'living', 'alive' => true,
            'timed' => false, 'directional' => false, 'axial' => false,
            'category' => 'physical', 'evidence' => 'none', 'actor_value' => '',
            'about' => 'observes the target',
        ],
    ];

    /** Actor value effects that raise the value; restorative delta check matches CHIM 4. @var list<string> */
    private const RAISES = ['heal', 'restore_limbs', 'restore_ap', 'add_rads', 'haste', 'fortify_armor', 'fortify_weapon'];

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
     * Returns every registered Fallout 4 effect definition keyed by name.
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
     * @param array{min: int|float, max: int|float, whole: bool, target: string, alive: bool, timed: bool, directional: bool, axial: bool, category: string, evidence: string, actor_value: string, about: string} $entry
     * @return array{name: string, min: int|float, max: int|float, whole: bool, target: string, alive: bool, timed: bool, directional: bool, axial: bool, category: string, evidence: string, actor_value: string, about: string, version: int}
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
            'timed' => $entry['timed'],
            'directional' => $entry['directional'],
            'axial' => $entry['axial'],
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
