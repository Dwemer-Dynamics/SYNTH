<?php

declare(strict_types=1);

namespace Synth\Managers\ContextManager;

/** An Event Log delete or undo that was refused before anything changed; $reason is the API error code. */
final class EventEditRefused extends \RuntimeException
{
    public const CONFLICT = 'conflict';
    public const INVALID = 'invalid';
    public const NOT_FOUND = 'not_found';
    public const ALREADY_UNDONE = 'already_undone';

    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
