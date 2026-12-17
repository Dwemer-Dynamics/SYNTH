<?php

// BglRoutes: the navigation graphs Background Life routes on (CHIM 4 parity: chevo's BglRoutes and core_bgl_nav_graph). A
// graph is read offline from a Fallout 4 load order's plugin files (managers/Fallout4/NavmeshReader, run by
// bin/bgl-nav-graph.php), never uploaded by the game. Routes are walking estimates between two position samples on the newest
// stored graph. Rules and limits: README.md.

declare(strict_types=1);

namespace Synth\Managers\BglManager;

use Synth\Core\Entities\System\BglNavGraph;
use Synth\Managers\Fallout4\NavmeshReader;

/** Reading and storing Background Life navigation graphs, and walking estimates on them. */
final class BglRoutes
{
    // Game units walked in one game hour (chevo's estimate, not measured in Fallout 4).
    public const UNITS_PER_HOUR = 14400.0;
    // Cost in game units of going through a door, or across a link between two frames.
    private const DOOR_COST = 256.0;
    // Farthest an end may be from a node of its own worldspace or interior cell, in game units (one exterior cell).
    private const MAX_SNAP = 4096.0;
    // Nodes, nearest first, a route may start or end on.
    private const SNAP_NODES = 8;

    /**
     * Reads the plugin files in load order and, when $store is set and the read succeeded, stores the graph as the newest.
     * Returns the reader's status and report, with the graph's signature when it was read.
     *
     * @param list<string> $paths
     * @return array{status: string, report?: array<string, int>, signature?: string, stored?: bool}
     */
    public static function import(array $paths, bool $store): array
    {
        $read = NavmeshReader::read($paths);
        if ($read['status'] !== 'ok') {
            return ['status' => $read['status']];
        }
        $graph = $read['graph'];
        $text = json_encode(['nodes' => $graph['nodes'], 'links' => $graph['links'], 'doors' => $graph['doors']], JSON_THROW_ON_ERROR);
        $signature = substr(hash('sha256', json_encode([$graph['plugins'], $graph['frames']], JSON_THROW_ON_ERROR) . "\n" . $text), 0, 16);
        if ($store) {
            BglNavGraph::store(null, ['signature' => $signature, 'plugins' => $graph['plugins'], 'frames' => $graph['frames'],
                'graph' => $text, 'node_count' => $read['report']['nodes'], 'edge_count' => $read['report']['edges']]);
        }

        return ['status' => 'ok', 'report' => $read['report'], 'signature' => $signature, 'stored' => $store];
    }

    /**
     * Game hours of walking from one position sample to another on the newest stored graph, or null when it does not cover
     * both: no graph, an end in a worldspace or interior cell the graph lacks or farther than MAX_SNAP from its nodes, or
     * ends the graph does not join. A sample is an interior cell or a worldspace (its runtime form id and plugin) and
     * coordinates, as core_bgl_position stores it.
     *
     * @param array{interior: bool, x: float, y: float, z: float, cell_form_id: ?string, cell_plugin: ?string, worldspace_form_id: ?string, worldspace_plugin: ?string} $from
     * @param array{interior: bool, x: float, y: float, z: float, cell_form_id: ?string, cell_plugin: ?string, worldspace_form_id: ?string, worldspace_plugin: ?string} $to
     */
    public static function hours(array $from, array $to): ?float
    {
        $stored = BglNavGraph::newest(null);
        if ($stored === null) {
            return null;
        }
        $frames = [];
        foreach ($stored['frames'] as $index => [$exterior, $plugin, $local]) {
            $frames[($exterior ? 'w|' : 'c|') . $plugin . ':' . $local] = $index;
        }
        $graph = json_decode($stored['graph'], true, 4, JSON_THROW_ON_ERROR);
        $starts = self::snap($from, $frames, $graph['nodes']);
        $ends = self::snap($to, $frames, $graph['nodes']);
        if ($starts === [] || $ends === []) {
            return null;
        }
        $length = self::shortest($graph, $starts, $ends);

        return $length === null ? null : $length / self::UNITS_PER_HOUR;
    }

    /**
     * The nodes of the sample's frame within MAX_SNAP of it, nearest SNAP_NODES first, with their distance: across the map in
     * a worldspace, in all three axes in an interior cell (whose coordinates are its own).
     *
     * @param array<string, int> $frames
     * @param list<int> $nodes flat [frame, x, y, z]
     * @return array<int, float> node => distance
     */
    private static function snap(array $sample, array $frames, array $nodes): array
    {
        [$formId, $plugin] = $sample['interior'] ? [$sample['cell_form_id'], $sample['cell_plugin']]
            : [$sample['worldspace_form_id'], $sample['worldspace_plugin']];
        if (!is_string($formId) || !is_string($plugin) || preg_match('/^0x[0-9A-F]{8}$/D', $formId) !== 1) {
            return [];
        }
        $id = hexdec(substr($formId, 2));
        $local = ($id >> 24) === 0xFE ? $id & 0xFFF : $id & 0xFFFFFF;
        $frame = $frames[($sample['interior'] ? 'c|' : 'w|') . strtolower($plugin) . ':' . $local] ?? null;
        if ($frame === null) {
            return [];
        }
        $near = [];
        for ($i = 0, $n = count($nodes); $i < $n; $i += 4) {
            if ($nodes[$i] !== $frame) {
                continue;
            }
            $distance = sqrt(($nodes[$i + 1] - $sample['x']) ** 2 + ($nodes[$i + 2] - $sample['y']) ** 2
                + ($sample['interior'] ? ($nodes[$i + 3] - $sample['z']) ** 2 : 0.0));
            if ($distance <= self::MAX_SNAP) {
                $near[intdiv($i, 4)] = $distance;
            }
        }
        asort($near);

        return array_slice($near, 0, self::SNAP_NODES, true);
    }

    /**
     * The shortest route length from any start to any end, each start and end charged its snap distance: Dijkstra over the
     * links (centre to centre within a frame, DOOR_COST across frames) and the doors (DOOR_COST). Null when none joins them.
     *
     * @param array{nodes: list<int>, links: list<int>, doors: list<int>} $graph
     * @param array<int, float> $starts
     * @param array<int, float> $ends
     */
    private static function shortest(array $graph, array $starts, array $ends): ?float
    {
        $nodes = $graph['nodes'];
        $next = [];
        foreach (['links' => $graph['links'], 'doors' => $graph['doors']] as $kind => $pairs) {
            for ($i = 0, $n = count($pairs); $i < $n; $i += 2) {
                [$a, $b] = [$pairs[$i], $pairs[$i + 1]];
                $cost = $kind === 'doors' || $nodes[4 * $a] !== $nodes[4 * $b] ? self::DOOR_COST : sqrt(($nodes[4 * $a + 1]
                    - $nodes[4 * $b + 1]) ** 2 + ($nodes[4 * $a + 2] - $nodes[4 * $b + 2]) ** 2 + ($nodes[4 * $a + 3] - $nodes[4 * $b + 3]) ** 2);
                $next[$a][$b] = min($next[$a][$b] ?? INF, $cost);
                $next[$b][$a] = $next[$a][$b];
            }
        }
        $distance = $starts;
        $queue = new \SplPriorityQueue();
        foreach ($starts as $node => $cost) {
            $queue->insert([$node, $cost], -$cost);
        }
        $best = INF;
        while (!$queue->isEmpty()) {
            [$node, $cost] = $queue->extract();
            if ($cost > $distance[$node] || $cost >= $best) {
                continue;
            }
            if (isset($ends[$node])) {
                $best = min($best, $cost + $ends[$node]);
            }
            foreach ($next[$node] ?? [] as $neighbour => $step) {
                $total = $cost + $step;
                if ($total < ($distance[$neighbour] ?? INF)) {
                    $distance[$neighbour] = $total;
                    $queue->insert([$neighbour, $total], -$total);
                }
            }
        }

        return is_finite($best) ? $best : null;
    }
}
