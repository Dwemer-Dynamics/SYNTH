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

    // Read only inside the native page's pinned snapshot.
    public static function observations(array $input): array
    {
        return BglHistoryDao::current(null)->observations($input);
    }

    public static function newest(string $playthrough, array $load, array $forms): array
    {
        return BglHistoryDao::current(null)->newest($playthrough, $load, $forms);
    }
}
