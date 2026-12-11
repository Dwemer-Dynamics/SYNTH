<?php

/**
 * A diary consent request that was refused before anything was written. The reason
 * is one of the fixed codes below, safe to show to a client as is.
 */
declare(strict_types=1);

namespace Synth\Managers\Diary;

final class DiaryConsentRefused extends \RuntimeException
{
    public const INVALID = 'invalid';
    public const NOT_FOUND = 'not_found';
    public const NO_CONNECTOR = 'no_connector';
    public const CHANGED = 'destination_changed';

    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
