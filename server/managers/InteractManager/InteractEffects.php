<?php

/**
 * What an Interact recipe step may do. The game carries out exactly these two effects on a living NPC.
 *
 * heal restores Health points. restore_limbs restores condition points to every crippled limb. Fallout 4 has no Magicka,
 * and Action Points do nothing visible for an NPC, so CHIM's other stock effects have no counterpart here.
 */
declare(strict_types=1);

namespace Synth\Managers\InteractManager;

final class InteractEffects
{
    private const EFFECTS = [
        'heal' => ['min' => 1, 'max' => 100, 'whole' => false, 'target' => 'living', 'alive' => true, 'about' => 'restores %s Health'],
        'restore_limbs' => ['min' => 1, 'max' => 100, 'whole' => false, 'target' => 'living', 'alive' => true, 'about' => 'mends crippled limbs by %s'],
    ];

    /** @return array{min: int, max: int, whole: bool, target: string, alive: bool, about: string}|null */
    public static function definition(string $name): ?array
    {
        return self::EFFECTS[$name] ?? null;
    }

    /** 25.0 and 25 are one value, so an unchanged edit stays unchanged. */
    public static function canonicalNumber(int|float $value): int|float
    {
        return is_float($value) && floor($value) === $value ? (int) $value : $value;
    }
}
