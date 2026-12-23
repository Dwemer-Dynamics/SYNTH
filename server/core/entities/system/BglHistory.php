<?php

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\BglHistoryDao;

final class BglHistory
{
    // Keep enrollment and history on the same connection as the native receipt.
    public static function nativePage(array $input, \Closure $project): array
    {
        return BglHistoryDao::current(null)->nativePage($input, $project);
    }

    // A native menu write first proves its receipt is still the active session's latest context.
    public static function liveReceipt(array $input): bool
    {
        return BglHistoryDao::current(null)->liveReceipt($input);
    }

    // Read only inside the native page's pinned snapshot.
    public static function observations(array $input): array
    {
        return BglHistoryDao::current(null)->observations($input);
    }

    // Keep both evidence reads on the native page connection.
    public static function recordedVisit(array $input, string $form): ?array {
        return BglHistoryDao::current(null)->recordedVisit($input, $form);
    }

    // Only the exact plugin-local reference may supply the display name.
    public static function recordedCatalogPlace(string $plugin, int $baseId): ?array {
        return BglHistoryDao::current(null)->recordedCatalogPlace($plugin, $baseId);
    }

    public static function newest(string $playthrough, array $load, array $forms): array
    {
        return BglHistoryDao::current(null)->newest($playthrough, $load, $forms);
    }
}
