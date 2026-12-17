<?php

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\BglHistoryDao;

final class BglHistory
{
    public static function newest(string $playthrough, array $load, array $forms): array
    {
        return BglHistoryDao::current(null)->newest($playthrough, $load, $forms);
    }
}
