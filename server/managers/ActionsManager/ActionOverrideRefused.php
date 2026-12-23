<?php

declare(strict_types=1);

namespace Synth\Managers\ActionsManager;

/** An action override that was refused before anything changed; $reason is the API error code. */
final class ActionOverrideRefused extends \RuntimeException
{
    public const INVALID = 'invalid';
    public const NOT_FOUND = 'not_found';
    public const CONFLICT = 'name_taken';
    public const UNAVAILABLE = 'unavailable';
    public const STALE = 'stale_revision';
    public const FAILED = 'failed';

    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
