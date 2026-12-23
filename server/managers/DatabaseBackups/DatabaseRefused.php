<?php

declare(strict_types=1);

namespace Synth\Managers\DatabaseBackups;

/** A Database page action refused before it changed anything: an HTTP status, a stable code and a message for the page. */
final class DatabaseRefused extends \RuntimeException
{
    public function __construct(public readonly int $status, public readonly string $reason, string $message, public readonly array $extra = [])
    {
        parent::__construct($message);
    }
}
