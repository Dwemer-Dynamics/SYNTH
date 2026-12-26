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
    public const SIGNATURE = '/^[0-9a-f]{16}$/D';
    // Largest live game navmesh graph upload accepted (CHIM 4 parity).
    public const MAX_BODY_BYTES = 8388608;
    public const MAX_NODES = 100000;
    public const MAX_EDGES = 400000;
    public const MAX_FRAMES = 20000;
    public const MAX_PLUGINS = 4096;
    private const MAX_COORDINATE = 4194304;
    // Game units walked in one game hour (chevo's estimate, not measured in Fallout 4).
    public const UNITS_PER_HOUR = 14400.0;
    // Cost in game units of going through a door, or across a link between two frames.
    private const DOOR_COST = 256.0;
    // Farthest an end may be from a node of its own worldspace or interior cell, in game units (one exterior cell).
    private const MAX_SNAP = 4096.0;
    // Nodes, nearest first, a route may start or end on.
    private const SNAP_NODES = 8;

    /**
     * Notes that the game reported a graph signature; false when the server does not have it and wants the upload.
     *
     * @throws \InvalidArgumentException for a malformed signature.
     */
    public function known(string $signature): bool
    {
        if (preg_match(self::SIGNATURE, $signature) !== 1) {
            throw new \InvalidArgumentException('signature must be 16 lowercase hexadecimal digits.');
        }

        return BglNavGraph::touch(null, $signature);
    }

    /**
     * Validates and stores an uploaded live navmesh graph (POST /api/v1/bgl/nav-graph, CHIM 4 parity).
     *
     * Accepts either SYNTH [exterior, plugin, local] frames or CHIM 4 {"rid", "interior"} frames.
     *
     * @param array<string, mixed> $input
     * @return array{nodes: int, edges: int}
     * @throws \InvalidArgumentException for a malformed graph.
     */
    public function storeUpload(array $input): array
    {
        $signature = $input['signature'] ?? null;
        $plugins = $input['plugins'] ?? null;
        $frames = $input['frames'] ?? null;
        $nodes = $input['nodes'] ?? null;
        $edges = $input['edges'] ?? null;
        if (!is_string($signature) || preg_match(self::SIGNATURE, $signature) !== 1) {
            throw new \InvalidArgumentException('signature must be 16 lowercase hexadecimal digits.');
        }
        if (!is_array($plugins) || !array_is_list($plugins) || count($plugins) > self::MAX_PLUGINS
            || array_filter($plugins, static fn (mixed $name): bool => !is_string($name) || $name === '' || strlen($name) > 255) !== []) {
            throw new \InvalidArgumentException('plugins must list at most ' . self::MAX_PLUGINS . ' plugin names.');
        }
        if (!is_array($frames) || !array_is_list($frames) || $frames === [] || count($frames) > self::MAX_FRAMES) {
            throw new \InvalidArgumentException('frames must list 1 to ' . self::MAX_FRAMES . ' frames.');
        }
        if (!is_array($nodes) || !array_is_list($nodes) || $nodes === [] || count($nodes) % 4 !== 0 || count($nodes) > 4 * self::MAX_NODES) {
            throw new \InvalidArgumentException('nodes must be [frame, x, y, z] for 1 to ' . self::MAX_NODES . ' nodes.');
        }
        if (!is_array($edges) || !array_is_list($edges) || count($edges) % 2 !== 0 || count($edges) > 2 * self::MAX_EDGES) {
            throw new \InvalidArgumentException('edges must be node pairs, at most ' . self::MAX_EDGES . '.');
        }
        $normalizedFrames = [];
        foreach ($frames as $index => $frame) {
            if (!is_array($frame)) {
                throw new \InvalidArgumentException("frames[{$index}] is invalid.");
            }
            if (array_is_list($frame) && count($frame) === 3
                && is_bool($frame[0]) && is_string($frame[1]) && $frame[1] !== '' && strlen($frame[1]) <= 255
                && is_int($frame[2]) && $frame[2] >= 0) {
                $normalizedFrames[] = [$frame[0], $frame[1], $frame[2]];
            } elseif (is_bool($frame['interior'] ?? null)) {
                $rid = is_string($frame['rid'] ?? null) ? trim($frame['rid']) : '';
                $plugin = is_string($frame['plugin'] ?? null) && $frame['plugin'] !== '' ? $frame['plugin'] : ($plugins[0] ?? 'Fallout4.esm');
                $local = 0;
                if ($rid !== '' && preg_match('/^(?:0x)?([0-9A-Fa-f]{1,8})$/D', $rid, $m) === 1) {
                    $id = (int) hexdec($m[1]);
                    $local = ($id >> 24) === 0xFE ? ($id & 0xFFF) : ($id & 0xFFFFFF);
                }
                $normalizedFrames[] = [!$frame['interior'], $plugin, $local];
            } else {
                throw new \InvalidArgumentException("frames[{$index}] must be {\"rid\", \"interior\"} or [exterior, plugin, local].");
            }
        }
        $nodeCount = intdiv(count($nodes), 4);
        foreach ($nodes as $index => $value) {
            $limit = $index % 4 === 0 ? count($normalizedFrames) - 1 : self::MAX_COORDINATE;
            if (!is_int($value) || $value > $limit || $value < ($index % 4 === 0 ? 0 : -self::MAX_COORDINATE)) {
                throw new \InvalidArgumentException("nodes[{$index}] is not a frame index or a coordinate.");
            }
        }
        foreach ($edges as $index => $value) {
            if (!is_int($value) || $value < 0 || $value >= $nodeCount) {
                throw new \InvalidArgumentException("edges[{$index}] is not a valid node index.");
            }
        }
        $edgeCount = intdiv(count($edges), 2);
        $text = json_encode(['nodes' => $nodes, 'links' => $edges, 'doors' => []], JSON_THROW_ON_ERROR);
        BglNavGraph::store(null, [
            'signature' => $signature,
            'plugins' => $plugins,
            'frames' => $normalizedFrames,
            'graph' => $text,
            'node_count' => $nodeCount,
            'edge_count' => $edgeCount,
        ]);

        return ['nodes' => $nodeCount, 'edges' => $edgeCount];
    }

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

    // Maximum number of polyline vertices returned for one map route.
    private const MAX_POLYLINE_POINTS = 256;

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
        $route = self::route($from, $to);

        return $route === null ? null : $route['hours'];
    }

    /**
     * Walking route from one position sample to another on the newest stored graph: length in game units, walking hours,
     * and exterior polyline waypoints [[x, y], ...]. Null when no stored graph joins them.
     *
     * @param array{interior: bool, x: float, y: float, z: float, cell_form_id: ?string, cell_plugin: ?string, worldspace_form_id: ?string, worldspace_plugin: ?string} $from
     * @param array{interior: bool, x: float, y: float, z: float, cell_form_id: ?string, cell_plugin: ?string, worldspace_form_id: ?string, worldspace_plugin: ?string} $to
     * @return array{length: float, hours: float, points: list<array{0: int, 1: int}>}|null
     */
    public static function route(array $from, array $to): ?array
    {
        $stored = BglNavGraph::newest(null);
        if ($stored === null) {
            return null;
        }

        return self::routeOnGraph($stored, $from, $to);
    }

    /**
     * Returns navmesh polyline waypoints [[x, y], ...] between two position samples when the newest stored graph joins them,
     * or falls back to a two-point straight line [[fromX, fromY], [toX, toY]].
     *
     * @param array{interior: bool, x: float, y: float, z: float, cell_form_id: ?string, cell_plugin: ?string, worldspace_form_id: ?string, worldspace_plugin: ?string} $from
     * @param array{interior: bool, x: float, y: float, z: float, cell_form_id: ?string, cell_plugin: ?string, worldspace_form_id: ?string, worldspace_plugin: ?string} $to
     * @param array<string, mixed>|null $storedGraph Optional pre-fetched navmesh graph row (used in tests and batch map views).
     * @return list<array{0: int, 1: int}>
     */
    public static function polyline(array $from, array $to, ?array $storedGraph = null): array
    {
        $route = $storedGraph !== null ? self::routeOnGraph($storedGraph, $from, $to) : self::route($from, $to);
        if ($route !== null && count($route['points']) >= 2) {
            return $route['points'];
        }

        return [
            [(int) round($from['x']), (int) round($from['y'])],
            [(int) round($to['x']), (int) round($to['y'])],
        ];
    }

    /**
     * Computes a walking route and polyline on an already-loaded stored graph row.
     *
     * @param array{frames: list<array{0: bool, 1: string, 2: int}>, graph: string} $stored
     * @param array{interior: bool, x: float, y: float, z: float, cell_form_id: ?string, cell_plugin: ?string, worldspace_form_id: ?string, worldspace_plugin: ?string} $from
     * @param array{interior: bool, x: float, y: float, z: float, cell_form_id: ?string, cell_plugin: ?string, worldspace_form_id: ?string, worldspace_plugin: ?string} $to
     * @return array{length: float, hours: float, points: list<array{0: int, 1: int}>}|null
     */
    public static function routeOnGraph(array $stored, array $from, array $to): ?array
    {
        $frames = [];
        $frameExterior = [];
        foreach ($stored['frames'] as $index => [$exterior, $plugin, $local]) {
            $frames[($exterior ? 'w|' : 'c|') . strtolower((string) $plugin) . ':' . (int) $local] = $index;
            $frameExterior[$index] = (bool) $exterior;
        }
        $graph = json_decode($stored['graph'], true, 4, JSON_THROW_ON_ERROR);
        $starts = self::snap($from, $frames, $graph['nodes']);
        $ends = self::snap($to, $frames, $graph['nodes']);
        if ($starts === [] || $ends === []) {
            return null;
        }
        $solved = self::shortestPath($graph, $starts, $ends);
        if ($solved === null) {
            return null;
        }
        $points = self::buildPolyline($graph['nodes'], $frameExterior, $solved['path'], $from, $to);

        return [
            'length' => $solved['length'],
            'hours' => $solved['length'] / self::UNITS_PER_HOUR,
            'points' => $points,
        ];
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
        if (!is_string($formId) || !is_string($plugin) || preg_match('/^0x[0-9A-F]{8}$/Di', $formId) !== 1) {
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
     * The shortest route length and node sequence from any start to any end, each start and end charged its snap distance:
     * Dijkstra over the links (centre to centre within a frame, DOOR_COST across frames) and the doors (DOOR_COST).
     * Null when none joins them.
     *
     * @param array{nodes: list<int>, links: list<int>, doors: list<int>} $graph
     * @param array<int, float> $starts
     * @param array<int, float> $ends
     * @return array{length: float, path: list<int>}|null
     */
    private static function shortestPath(array $graph, array $starts, array $ends): ?array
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
        $prev = [];
        $queue = new \SplPriorityQueue();
        foreach ($starts as $node => $cost) {
            $queue->insert([$node, $cost], -$cost);
        }
        $best = INF;
        $bestEnd = null;
        while (!$queue->isEmpty()) {
            [$node, $cost] = $queue->extract();
            if ($cost > $distance[$node] || $cost >= $best) {
                continue;
            }
            if (isset($ends[$node]) && $cost + $ends[$node] < $best) {
                $best = $cost + $ends[$node];
                $bestEnd = $node;
            }
            foreach ($next[$node] ?? [] as $neighbour => $step) {
                $total = $cost + $step;
                if ($total < ($distance[$neighbour] ?? INF)) {
                    $distance[$neighbour] = $total;
                    $prev[$neighbour] = $node;
                    $queue->insert([$neighbour, $total], -$total);
                }
            }
        }
        if (!is_finite($best) || $bestEnd === null) {
            return null;
        }
        $path = [];
        for ($cursor = $bestEnd; $cursor !== null; $cursor = $prev[$cursor] ?? null) {
            $path[] = $cursor;
        }

        return ['length' => $best, 'path' => array_reverse($path)];
    }

    /**
     * Converts a solved node path into a compact exterior [[x, y], ...] polyline including start and destination endpoints.
     *
     * @param list<int> $nodes
     * @param array<int, bool> $frameExterior
     * @param list<int> $path
     * @param array{interior: bool, x: float, y: float} $from
     * @param array{interior: bool, x: float, y: float} $to
     * @return list<array{0: int, 1: int}>
     */
    private static function buildPolyline(array $nodes, array $frameExterior, array $path, array $from, array $to): array
    {
        $points = [];
        $append = static function (int $x, int $y) use (&$points): void {
            $last = $points === [] ? null : $points[count($points) - 1];
            if ($last !== null && $last[0] === $x && $last[1] === $y) {
                return;
            }
            $points[] = [$x, $y];
        };

        if (!$from['interior']) {
            $append((int) round($from['x']), (int) round($from['y']));
        }
        foreach ($path as $node) {
            $frame = $nodes[4 * $node];
            if (!($frameExterior[$frame] ?? false)) {
                continue;
            }
            $append((int) $nodes[4 * $node + 1], (int) $nodes[4 * $node + 2]);
        }
        if (!$to['interior']) {
            $append((int) round($to['x']), (int) round($to['y']));
        }
        if (count($points) <= 1) {
            return [
                [(int) round($from['x']), (int) round($from['y'])],
                [(int) round($to['x']), (int) round($to['y'])],
            ];
        }
        if (count($points) > self::MAX_POLYLINE_POINTS) {
            $step = (count($points) - 1) / (self::MAX_POLYLINE_POINTS - 1);
            $sampled = [];
            for ($i = 0; $i < self::MAX_POLYLINE_POINTS - 1; $i++) {
                $sampled[] = $points[(int) round($i * $step)];
            }
            $sampled[] = $points[count($points) - 1];
            $points = $sampled;
        }

        return $points;
    }
}
