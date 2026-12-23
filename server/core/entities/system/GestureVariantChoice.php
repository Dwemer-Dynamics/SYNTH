<?php

// The owner's gesture switches (core_gesture_variant_choice). $db is the caller's legacy session when it has one; the web
// API passes null.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\GestureVariantChoiceDao;

/** A row exists only while a gesture's switch differs from its stock setting. */
final class GestureVariantChoice
{
    /** @return array<string, bool> cue => the owner's switch */
    public static function all(?object $db = null): array
    {
        return GestureVariantChoiceDao::current($db)->all();
    }

    /** Saves the switch, or forgets it when it is the stock setting again. Returns whether a choice is stored now. */
    public static function choose(?object $db, string $cue, bool $enabled, bool $stock): bool
    {
        $dao = GestureVariantChoiceDao::current($db);
        $enabled === $stock ? $dao->forget($cue) : $dao->save($cue, $enabled);

        return $enabled !== $stock;
    }
}
