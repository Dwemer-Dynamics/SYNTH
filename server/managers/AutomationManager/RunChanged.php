<?php

/** A run was stopped or changed by someone else while the worker was advancing it, so what the worker holds is out of date. */
declare(strict_types=1);

namespace Synth\Managers\AutomationManager;

use RuntimeException;

final class RunChanged extends RuntimeException
{
}
