<?php

// The changes to the stock Interact recipes (core_interact_composition). $db is the caller's legacy session when it has
// one; the web API passes null. managers/InteractManager/InteractCompositions owns the recipes and checks every value.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\InteractCompositionDao;

/** One row per changed recipe; a recipe with no row is the stock one. */
final class InteractComposition
{
    public const ACCEPTED = InteractCompositionDao::ACCEPTED;
    public const MAX_BATCH = InteractCompositionDao::MAX_BATCH;

    /** @return list<array{id: string, revision: int|null, based_on_code_rev: int|null, overrides: mixed}> */
    public static function readRows(?object $db = null): array
    {
        return InteractCompositionDao::current($db)->readRows();
    }

    /** @return array{id: string, revision: int|null, based_on_code_rev: int|null, overrides: mixed}|null */
    public static function readOne(?object $db, string $id): ?array
    {
        return InteractCompositionDao::current($db)->readOne($id);
    }

    /**
     * Applies every change or none of them.
     *
     * @param list<array{id: string, expected_revision: int, reset_composition: bool, set: array<string, mixed>, clear: list<string>}> $changes
     * @return array<string, mixed> outcome ACCEPTED with changed and compositions, or a rejection with its reason
     */
    public static function apply(?object $db, array $changes): array
    {
        return InteractCompositionDao::current($db)->apply($changes);
    }
}
