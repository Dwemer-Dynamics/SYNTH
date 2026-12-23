<?php

// A recipe row changed between the revision check and its write; the whole batch rolls back.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

final class InteractCompositionWriteConflict extends \RuntimeException
{
    public function __construct(public readonly int $index, public readonly string $id)
    {
        parent::__construct('The interact composition changed during the write.');
    }
}
