<?php

// Background Life navigation graphs as managers store and read them (core_bgl_nav_graph). $db is the caller's legacy session
// when it has one; CLI scripts and workers pass null.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\BglNavGraphDao;

/** The navigation graphs read from plugin files, newest first. */
final class BglNavGraph
{
    /** @param array{signature: string, plugins: list<string>, frames: list<array{0: bool, 1: string, 2: int}>, graph: string, node_count: int, edge_count: int} $row */
    public static function store(?object $db, array $row): void
    {
        BglNavGraphDao::current($db)->store($row);
    }

    /** Marks a stored graph as seen now; false when the server does not have it. */
    public static function touch(?object $db, string $signature): bool
    {
        return BglNavGraphDao::current($db)->touch($signature);
    }

    /** Returns the signature of the graph reported last, or null when none is stored. */
    public static function newestSignature(?object $db): ?string
    {
        return BglNavGraphDao::current($db)->newestSignature();
    }

    /** @return array{signature: string, plugins: list<string>, frames: list<array{0: bool, 1: string, 2: int}>, graph: string, node_count: int, edge_count: int}|null */
    public static function find(?object $db, string $signature): ?array
    {
        return BglNavGraphDao::current($db)->find($signature);
    }

    /** @return array{signature: string, plugins: list<string>, frames: list<array{0: bool, 1: string, 2: int}>, graph: string}|null */
    public static function newest(?object $db): ?array
    {
        return BglNavGraphDao::current($db)->newest();
    }
}
