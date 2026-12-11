<?php

/**
 * A memory admin change that was refused before anything was written. The reason is
 * one of the fixed codes below, safe to show to a client as is; the message never
 * holds row contents.
 */
declare(strict_types=1);

namespace Synth\Managers\MemoryManager;

final class MemoryEditRefused extends \RuntimeException
{
    public const INVALID = 'invalid';
    public const NOT_FOUND = 'not_found';
    public const CONFLICT = 'conflict';
    public const UNSUPPORTED = 'unsupported';
    public const ALREADY_UNDONE = 'already_undone';

    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
