<?php

/**
 * A log cursor or tail token no longer matches the files (a rotation or a cut moved them): the page reads afresh.
 */
declare(strict_types=1);

namespace Synth\Managers\ServerLogs;

final class ServerLogRefresh extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('The log files changed since this page was read.');
    }
}
