<?php

declare(strict_types=1);

namespace Synth\Managers\DatabaseBackups;

/** Another backup or restore holds the backup folder's lock. */
final class BackupBusy extends \RuntimeException
{
}
