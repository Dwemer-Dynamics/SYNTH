<?php

// The imported gestures (core_gesture_clip). $db is the caller's legacy session when it has one; the web API passes null.
// managers/DialogueManager/GesturePack checks every row before it gets here.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\GestureClipDao;

/** Rows of one mod's pack, each with its own switch. Stock gestures are never stored here. */
final class GestureClip
{
    /** @return list<array{id:string,name:string,category:string,mod:string,animation:string,gender:string,enabled:bool}> */
    public static function all(?object $db = null): array
    {
        return GestureClipDao::current($db)->all();
    }

    /**
     * Replaces one mod's rows, all or none. An existing row keeps its switch; omitted rows for that mod are removed.
     * @param array<string, array{id:string,name:string,category:string,mod:string,animation:string,gender:string,enabled:bool}> $rows
     */
    public static function import(?object $db, array $rows): void
    {
        GestureClipDao::current($db)->import($rows);
    }

    /** Deletes one mod's rows and returns how many there were. */
    public static function removePack(?object $db, string $mod): int
    {
        return GestureClipDao::current($db)->removePack($mod);
    }

    /** False when no row has this id. */
    public static function setEnabled(?object $db, string $id, bool $enabled): bool
    {
        return GestureClipDao::current($db)->setEnabled($id, $enabled);
    }
}
