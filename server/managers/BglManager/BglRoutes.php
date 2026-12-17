<?php

// BglRoutes: the navigation graphs Background Life routes on (CHIM 4 parity: chevo's BglRoutes and core_bgl_nav_graph). A
// graph is read offline from a Fallout 4 load order's plugin files (managers/Fallout4/NavmeshReader, run by
// bin/bgl-nav-graph.php), never uploaded by the game. Rules and limits: README.md.

declare(strict_types=1);

namespace Synth\Managers\BglManager;

use Synth\Core\Entities\System\BglNavGraph;
use Synth\Managers\Fallout4\NavmeshReader;

/** Reading and storing Background Life navigation graphs. */
final class BglRoutes
{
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
}
