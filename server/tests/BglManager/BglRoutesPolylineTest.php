<?php

declare(strict_types=1);

namespace Synth\Tests\BglManager;

use PHPUnit\Framework\TestCase;
use Synth\Managers\BglManager\BglRoutes;

final class BglRoutesPolylineTest extends TestCase
{
    public function testRouteOnGraphReturnsMultiHopNavmeshPolylineAndHours(): void
    {
        // Exterior frame 0 = Fallout4.esm:0x3C (Commonwealth).
        // Nodes spaced > MAX_SNAP (4096) apart so start snaps only to node 0 and end snaps only to node 3:
        // (0,0) -> (5000,0) -> (5000,5000) -> (10000,5000).
        $stored = [
            'frames' => [[true, 'fallout4.esm', 0x3C]],
            'graph' => json_encode([
                'nodes' => [
                    0, 0, 0, 0,
                    0, 5000, 0, 0,
                    0, 5000, 5000, 0,
                    0, 10000, 5000, 0,
                ],
                'links' => [0, 1, 1, 2, 2, 3],
                'doors' => [],
            ], JSON_THROW_ON_ERROR),
        ];

        $from = [
            'interior' => false,
            'x' => 100.0,
            'y' => 0.0,
            'z' => 0.0,
            'cell_form_id' => null,
            'cell_plugin' => null,
            'worldspace_form_id' => '0x0000003C',
            'worldspace_plugin' => 'Fallout4.esm',
        ];
        $to = [
            'interior' => false,
            'x' => 10100.0,
            'y' => 5000.0,
            'z' => 0.0,
            'cell_form_id' => null,
            'cell_plugin' => null,
            'worldspace_form_id' => '0x0000003C',
            'worldspace_plugin' => 'Fallout4.esm',
        ];

        $route = BglRoutes::routeOnGraph($stored, $from, $to);
        self::assertNotNull($route);
        // 100 snap + 5000 + 5000 + 5000 + 100 snap = 15200 game units
        self::assertEqualsWithDelta(15200.0, $route['length'], 1.0);
        self::assertEqualsWithDelta(15200.0 / BglRoutes::UNITS_PER_HOUR, $route['hours'], 0.001);
        self::assertSame([
            [100, 0],
            [0, 0],
            [5000, 0],
            [5000, 5000],
            [10000, 5000],
            [10100, 5000],
        ], $route['points']);

        // Polyline helper returns the same navmesh waypoints.
        self::assertSame($route['points'], BglRoutes::polyline($from, $to, $stored));
    }

    public function testPolylineFallsBackToStraightLineWhenDisconnectedOrOutOfSnapRange(): void
    {
        $stored = [
            'frames' => [[true, 'fallout4.esm', 0x3C]],
            'graph' => json_encode([
                'nodes' => [
                    0, 0, 0, 0,
                    0, 50000, 50000, 0,
                ],
                'links' => [],
                'doors' => [],
            ], JSON_THROW_ON_ERROR),
        ];

        $from = [
            'interior' => false,
            'x' => 50.0,
            'y' => 75.0,
            'z' => 0.0,
            'cell_form_id' => null,
            'cell_plugin' => null,
            'worldspace_form_id' => '0x0000003C',
            'worldspace_plugin' => 'Fallout4.esm',
        ];
        $to = [
            'interior' => false,
            'x' => 50020.0,
            'y' => 50040.0,
            'z' => 0.0,
            'cell_form_id' => null,
            'cell_plugin' => null,
            'worldspace_form_id' => '0x0000003C',
            'worldspace_plugin' => 'Fallout4.esm',
        ];

        self::assertNull(BglRoutes::routeOnGraph($stored, $from, $to));
        self::assertSame([[50, 75], [50020, 50040]], BglRoutes::polyline($from, $to, $stored));
    }
}
