<?php

// BglRoutes: the navigation graphs Background Life routes on (stored in core_bgl_nav_graph). A graph is uploaded by the
// flat game client via POST /api/v1/bgl/nav-graph from the active load order's plugin files, or read offline via
// managers/Fallout4/NavmeshReader (run by bin/bgl-nav-graph.php). Routes are walking estimates between two position
// samples on the newest stored graph. Rules and limits: README.md.

declare(strict_types=1);

namespace Synth\Managers\BglManager;

use InvalidArgumentException;
use Synth\Core\Entities\System\BglNavGraph;
use Synth\Lib\Logger;
use Synth\Managers\Fallout4\NavmeshReader;

/** Reading, uploading, and storing Background Life navigation graphs, and walking estimates on them. */
final class BglRoutes
{
    public const SIGNATURE = '/^[0-9a-f]{16}$/D';
    public const PLUGIN_NAME = '/^[ -9;-~]{1,250}\.(esm|esp|esl)$/Di';
    public const MAX_BODY_BYTES = 8388608;
    public const MAX_NODES = 100000;
    public const MAX_EDGES = 400000;
    public const MAX_FRAMES = 20000;
    public const MAX_PLUGINS = 4096;
    private const MAX_COORDINATE = 4194304;
    private const MAX_LOCAL_FORM_ID = 0xFFFFFF;
    // Game units walked in one game hour.
    public const UNITS_PER_HOUR = 14400.0;
    // Cost in game units of going through a door, or across a link between two frames.
    private const DOOR_COST = 256.0;
    // Farthest an end may be from a node of its own worldspace or interior cell, in game units (one exterior cell).
    private const MAX_SNAP = 4096.0;
    // Nodes, nearest first, a route may start or end on.
    private const SNAP_NODES = 8;

    /**
     * Notes that the game reported a graph; false when the server does not have it and wants the upload.
     *
     * @throws InvalidArgumentException for a malformed signature.
     */
    public static function known(string $signature, ?object $db = null): bool
    {
        if (preg_match(self::SIGNATURE, $signature) !== 1) {
            throw new InvalidArgumentException('signature must be 16 lowercase hexadecimal digits.');
        }

        return BglNavGraph::touch($db, $signature);
    }

    /**
     * Validates an uploaded navmesh graph payload and normalizes it onto the canonical stored frame contract
     * ([exterior, lower_plugin, local_id] frames and {nodes, links, doors} graph JSON).
     *
     * @param array<string, mixed> $input
     * @return array{signature: string, plugins: list<string>, frames: list<array{0: bool, 1: string, 2: int}>, graph: string, node_count: int, edge_count: int}
     * @throws InvalidArgumentException for any malformed field, ID, or bound violation.
     */
    public static function validateUpload(array $input): array
    {
        $allowedKeys = ['type' => 1, 'signature' => 1, 'plugins' => 1, 'frames' => 1, 'nodes' => 1, 'edges' => 1, 'doors' => 1];
        if (array_diff_key($input, $allowedKeys) !== []) {
            throw new InvalidArgumentException('Unexpected fields in nav-graph payload.');
        }
        $signature = $input['signature'] ?? null;
        $plugins = $input['plugins'] ?? null;
        $frames = $input['frames'] ?? null;
        $nodes = $input['nodes'] ?? null;
        $edges = $input['edges'] ?? null;
        $doors = $input['doors'] ?? [];

        if (!is_string($signature) || preg_match(self::SIGNATURE, $signature) !== 1) {
            throw new InvalidArgumentException('signature must be 16 lowercase hexadecimal digits.');
        }
        if (!is_array($plugins) || !array_is_list($plugins) || $plugins === [] || count($plugins) > self::MAX_PLUGINS) {
            throw new InvalidArgumentException('plugins must list 1 to ' . self::MAX_PLUGINS . ' plugin names.');
        }
        $canonicalPlugins = [];
        $pluginSet = [];
        foreach ($plugins as $index => $name) {
            if (!is_string($name) || preg_match(self::PLUGIN_NAME, $name) !== 1
                || str_contains($name, '/') || str_contains($name, '\\')) {
                throw new InvalidArgumentException("plugins[{$index}] is not a valid plugin name.");
            }
            $lower = strtolower($name);
            if (isset($pluginSet[$lower])) {
                throw new InvalidArgumentException("plugins[{$index}] duplicates an earlier plugin.");
            }
            $pluginSet[$lower] = true;
            $canonicalPlugins[] = $lower;
        }
        if (!is_array($frames) || !array_is_list($frames) || $frames === [] || count($frames) > self::MAX_FRAMES) {
            throw new InvalidArgumentException('frames must list 1 to ' . self::MAX_FRAMES . ' frames.');
        }
        $frameKeys = ['plugin' => 1, 'local' => 1, 'interior' => 1];
        $canonicalFrames = [];
        foreach ($frames as $index => $frame) {
            if (!is_array($frame) || array_diff_key($frame, $frameKeys) !== []
                || !is_string($frame['plugin'] ?? null)
                || !is_int($frame['local'] ?? null)
                || !is_bool($frame['interior'] ?? null)) {
                throw new InvalidArgumentException("frames[{$index}] must be {\"plugin\", \"local\", \"interior\"}.");
            }
            $plugin = $frame['plugin'];
            if (preg_match(self::PLUGIN_NAME, $plugin) !== 1 || str_contains($plugin, '/') || str_contains($plugin, '\\')) {
                throw new InvalidArgumentException("frames[{$index}].plugin is not a valid plugin name.");
            }
            $lowerPlugin = strtolower($plugin);
            if (!isset($pluginSet[$lowerPlugin])) {
                throw new InvalidArgumentException("frames[{$index}].plugin is not listed in plugins.");
            }
            $local = $frame['local'];
            if ($local < 1 || $local > self::MAX_LOCAL_FORM_ID) {
                throw new InvalidArgumentException("frames[{$index}].local must be between 1 and 0xFFFFFF.");
            }
            if (str_ends_with($lowerPlugin, '.esl') && $local > 0xFFF) {
                throw new InvalidArgumentException("frames[{$index}].local exceeds light plugin range.");
            }
            $canonicalFrames[] = [!$frame['interior'], $lowerPlugin, $local];
        }
        if (!is_array($nodes) || !array_is_list($nodes) || $nodes === []
            || count($nodes) % 4 !== 0 || count($nodes) > 4 * self::MAX_NODES) {
            throw new InvalidArgumentException('nodes must be [frame, x, y, z] for 1 to ' . self::MAX_NODES . ' nodes.');
        }
        $frameCount = count($canonicalFrames);
        foreach ($nodes as $index => $value) {
            if (!is_int($value)) {
                throw new InvalidArgumentException("nodes[{$index}] must be an integer.");
            }
            if ($index % 4 === 0) {
                if ($value < 0 || $value >= $frameCount) {
                    throw new InvalidArgumentException("nodes[{$index}] is not a valid frame index.");
                }
            } elseif ($value < -self::MAX_COORDINATE || $value > self::MAX_COORDINATE) {
                throw new InvalidArgumentException("nodes[{$index}] coordinate is out of range.");
            }
        }
        $nodeCount = intdiv(count($nodes), 4);
        if (!is_array($edges) || !array_is_list($edges) || count($edges) % 2 !== 0) {
            throw new InvalidArgumentException('edges must be a flat list of node index pairs.');
        }
        if (!is_array($doors) || !array_is_list($doors) || count($doors) % 2 !== 0) {
            throw new InvalidArgumentException('doors must be a flat list of node index pairs.');
        }
        $edgePairs = intdiv(count($edges), 2);
        $doorPairs = intdiv(count($doors), 2);
        if ($edgePairs + $doorPairs > self::MAX_EDGES) {
            throw new InvalidArgumentException('edges and doors together exceed ' . self::MAX_EDGES . ' pairs.');
        }
        foreach (['edges' => $edges, 'doors' => $doors] as $label => $pairs) {
            for ($i = 0, $n = count($pairs); $i < $n; $i += 2) {
                $a = $pairs[$i];
                $b = $pairs[$i + 1];
                if (!is_int($a) || !is_int($b) || $a < 0 || $a >= $nodeCount || $b < 0 || $b >= $nodeCount || $a === $b) {
                    throw new InvalidArgumentException("{$label}[{$i}] is not a valid distinct node pair.");
                }
            }
        }

        return [
            'signature' => $signature,
            'plugins' => $canonicalPlugins,
            'frames' => $canonicalFrames,
            'graph' => json_encode(['nodes' => $nodes, 'links' => $edges, 'doors' => $doors], JSON_THROW_ON_ERROR),
            'node_count' => $nodeCount,
            'edge_count' => $edgePairs + $doorPairs,
        ];
    }

    /**
     * Persists a pre-validated upload row from validateUpload() and returns its node and edge counts.
     *
     * @param array{signature: string, plugins: list<string>, frames: list<array{0: bool, 1: string, 2: int}>, graph: string, node_count: int, edge_count: int} $row
     * @return array{nodes: int, edges: int}
     */
    public static function storeValidatedUpload(array $row, ?object $db = null): array
    {
        BglNavGraph::store($db, $row);
        Logger::log(Logger::INFO, 'BglRoutes', sprintf(
            'Stored navmesh graph %s: %d nodes, %d edges, %d frames, %d plugins',
            $row['signature'],
            $row['node_count'],
            $row['edge_count'],
            count($row['frames']),
            count($row['plugins'])
        ));

        return ['nodes' => $row['node_count'], 'edges' => $row['edge_count']];
    }

    /**
     * Validates and stores an uploaded navmesh graph, returning its node and edge counts.
     *
     * @param array<string, mixed> $input
     * @return array{nodes: int, edges: int}
     * @throws InvalidArgumentException for any malformed field, ID, or bound violation.
     */
    public static function storeUpload(array $input, ?object $db = null): array
    {
        return self::storeValidatedUpload(self::validateUpload($input), $db);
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
