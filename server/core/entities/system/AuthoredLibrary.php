<?php

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Editor\LibraryImport;

/** A single review or replacement of authored descriptions or biographies. */
final class AuthoredLibrary
{
    public const NAME_PADDING = LibraryImport::NAME_PADDING;

    private function __construct(private readonly LibraryImport $rows, private readonly bool $applying)
    {
    }

    /** Pin destination inspection and any confirmed replacement to the same transaction. */
    public static function transaction(bool $items, bool $applying, \Closure $work): ?array
    {
        return \Synth\Bootstrap::db()->withManagementTransaction(
            static function ($connection) use ($items, $applying, $work): ?array {
                $rows = new LibraryImport($connection, $items);
                if ($applying) {
                    $rows->lock();
                }
                return $work(new self($rows, $applying));
            }
        );
    }

    /** Return destination identities in CSV order. */
    public function inspect(array $rows): \Generator
    {
        return $this->rows->inspect($rows);
    }

    /** A preview never holds the locks required to replace rows. */
    public function replace(array $rows): void
    {
        if (!$this->applying) {
            throw new \LogicException('A preview cannot replace library rows.');
        }
        $this->rows->replace($rows);
    }
}
