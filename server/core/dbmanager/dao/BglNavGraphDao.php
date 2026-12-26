<?php

// Reads and writes core_bgl_nav_graph, the navigation graphs Background Life routes on (managers/BglManager).

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/** Navigation graphs kept by signature; the newest stored is the one routes use, and only KEEP_GRAPHS stay. */
final class BglNavGraphDao
{
    use UsesEntityManager;

    // Graphs kept, the most recently stored first; older ones are deleted.
    public const KEEP_GRAPHS = 3;

    /**
     * Stores a graph, or marks it newest again when it is already stored, and deletes the graphs past KEEP_GRAPHS.
     *
     * @param array{signature: string, plugins: list<string>, frames: list<array{0: bool, 1: string, 2: int}>, graph: string, node_count: int, edge_count: int} $row
     */
    public function store(array $row): void
    {
        $connection = $this->connection();
        $this->inTransaction(static function () use ($connection, $row): void {
            $connection->executeStatement(
                'INSERT INTO public.core_bgl_nav_graph (signature, plugins, frames, graph, node_count, edge_count)
                 VALUES (?, ?, ?, ?, ?, ?) ON CONFLICT (signature) DO UPDATE SET last_seen_at = clock_timestamp()',
                [$row['signature'], json_encode($row['plugins'], JSON_THROW_ON_ERROR), json_encode($row['frames'], JSON_THROW_ON_ERROR),
                    $row['graph'], $row['node_count'], $row['edge_count']]
            );
            $connection->executeStatement(
                'DELETE FROM public.core_bgl_nav_graph WHERE signature NOT IN (SELECT signature FROM public.core_bgl_nav_graph
                  ORDER BY last_seen_at DESC, signature LIMIT ' . self::KEEP_GRAPHS . ')'
            );
        });
    }

    /**
     * Marks a stored graph as seen now; false when the server does not have it.
     */
    public function touch(string $signature): bool
    {
        return $this->connection()->executeStatement(
            'UPDATE public.core_bgl_nav_graph SET last_seen_at = clock_timestamp() WHERE signature = ?',
            [$signature]
        ) === 1;
    }

    /**
     * Returns the signature of the graph reported last, or null when none is stored.
     */
    public function newestSignature(): ?string
    {
        $signature = $this->connection()->fetchOne(
            'SELECT signature FROM public.core_bgl_nav_graph ORDER BY last_seen_at DESC, signature LIMIT 1'
        );

        return is_string($signature) ? $signature : null;
    }

    /**
     * Returns one stored graph by signature, or null when not found.
     *
     * @return array{signature: string, plugins: list<string>, frames: list<array{0: bool, 1: string, 2: int}>, graph: string, node_count: int, edge_count: int}|null
     */
    public function find(string $signature): ?array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT signature, plugins, frames, graph, node_count, edge_count FROM public.core_bgl_nav_graph WHERE signature = ?',
            [$signature]
        );
        if (!is_array($row)) {
            return null;
        }

        return [
            'signature' => (string) $row['signature'],
            'plugins' => json_decode((string) $row['plugins'], true, 4, JSON_THROW_ON_ERROR),
            'frames' => json_decode((string) $row['frames'], true, 4, JSON_THROW_ON_ERROR),
            'graph' => (string) $row['graph'],
            'node_count' => (int) $row['node_count'],
            'edge_count' => (int) $row['edge_count'],
        ];
    }

    /**
     * The graph stored last, or null when there is none.
     *
     * @return array{signature: string, plugins: list<string>, frames: list<array{0: bool, 1: string, 2: int}>, graph: string}|null
     */
    public function newest(): ?array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT signature, plugins, frames, graph FROM public.core_bgl_nav_graph ORDER BY last_seen_at DESC, signature LIMIT 1'
        );
        if (!is_array($row)) {
            return null;
        }

        return ['signature' => (string) $row['signature'], 'plugins' => json_decode((string) $row['plugins'], true, 4, JSON_THROW_ON_ERROR),
            'frames' => json_decode((string) $row['frames'], true, 4, JSON_THROW_ON_ERROR), 'graph' => (string) $row['graph']];
    }
}
