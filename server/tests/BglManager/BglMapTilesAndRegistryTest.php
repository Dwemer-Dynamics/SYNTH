<?php

declare(strict_types=1);

namespace Synth\Tests\BglManager;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Synth\Managers\BglManager\BglMapRegistry;
use Synth\Managers\BglManager\BglMapTiles;

final class BglMapTilesAndRegistryTest extends TestCase
{
    private string $tmpDir = '';

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/synth-bgl-map-test-' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0775, true);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->tmpDir);
    }

    private function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = scandir($dir) ?: [];
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            if (is_dir($path) && !is_link($path)) {
                $this->removeTree($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }

    private function fakeJpeg(string $body = 'tile-data'): string
    {
        return "\xFF\xD8\xFF\xE0" . $body . "\xFF\xD9";
    }

    public function testTileStoreReplacesOlderSignatureAndGuardsInvalidInputs(): void
    {
        $root = $this->tmpDir . '/tiles';
        $sigA = '0123456789abcdef';
        $sigB = 'fedcba9876543210';

        // Valid tile stores and identical re-store reports unchanged.
        self::assertSame('stored', BglMapTiles::store('commonwealth', 16, -32, 16, $sigA, $this->fakeJpeg('v1'), $root));
        self::assertSame('unchanged', BglMapTiles::store('commonwealth', 16, -32, 16, $sigA, $this->fakeJpeg('v1'), $root));

        $list = BglMapTiles::list('commonwealth', $root);
        self::assertSame([[16, -32, 16, "16.-32.16.{$sigA}.jpg"]], $list);

        // Newer signature for same level/x/y replaces older tile cleanly.
        self::assertSame('stored', BglMapTiles::store('commonwealth', 16, -32, 16, $sigB, $this->fakeJpeg('v2'), $root));
        $listAfter = BglMapTiles::list('commonwealth', $root);
        self::assertSame([[16, -32, 16, "16.-32.16.{$sigB}.jpg"]], $listAfter);
        self::assertNull(BglMapTiles::path('commonwealth', "16.-32.16.{$sigA}.jpg", $root));
        self::assertNotNull(BglMapTiles::path('commonwealth', "16.-32.16.{$sigB}.jpg", $root));

        // Reject invalid map IDs, reserved IDs, path traversal, bad levels, out-of-range coords, bad sigs, non-JPEG, and oversize.
        self::assertSame('refused', BglMapTiles::store('../escape', 16, 0, 0, $sigA, $this->fakeJpeg(), $root));
        self::assertSame('refused', BglMapTiles::store('maps', 16, 0, 0, $sigA, $this->fakeJpeg(), $root));
        self::assertSame('refused', BglMapTiles::store('terrain', 16, 0, 0, $sigA, $this->fakeJpeg(), $root));
        self::assertSame('refused', BglMapTiles::store('commonwealth', 12, 0, 0, $sigA, $this->fakeJpeg(), $root));
        self::assertSame('refused', BglMapTiles::store('commonwealth', 8, 2048, 0, $sigA, $this->fakeJpeg(), $root));
        self::assertSame('refused', BglMapTiles::store('commonwealth', 8, 0, 0, 'not-hex', $this->fakeJpeg(), $root));
        self::assertSame('refused', BglMapTiles::store('commonwealth', 8, 0, 0, $sigA, 'PNG-not-jpeg', $root));
        self::assertSame('refused', BglMapTiles::store('commonwealth', 8, 0, 0, $sigA, "\xFF\xD8\xFF" . str_repeat('A', BglMapTiles::MAX_BYTES), $root));

        // Path resolution guards against traversal and reserved map ids.
        self::assertNull(BglMapTiles::path('../commonwealth', "16.-32.16.{$sigB}.jpg", $root));
        self::assertNull(BglMapTiles::path('maps', "16.-32.16.{$sigB}.jpg", $root));
        self::assertNull(BglMapTiles::path('commonwealth', "../16.-32.16.{$sigB}.jpg", $root));
        self::assertNull(BglMapTiles::path('commonwealth', 'evil.jpg', $root));

        $this->expectException(InvalidArgumentException::class);
        BglMapTiles::directory('terrain', $root);
    }

    public function testTileImportCountsCopiedUnchangedReplacedAndSkipped(): void
    {
        $root = $this->tmpDir . '/tiles';
        $source = $this->tmpDir . '/import-src';
        mkdir($source, 0775, true);

        $sig1 = '1111111111111111';
        $sig2 = '2222222222222222';
        $sig3 = '3333333333333333';

        file_put_contents($source . "/32.-32.-32.{$sig1}.jpg", $this->fakeJpeg('a'));
        file_put_contents($source . "/16.0.0.{$sig2}.jpg", $this->fakeJpeg('b'));
        file_put_contents($source . '/not-a-tile.jpg', $this->fakeJpeg('skip-name'));
        file_put_contents($source . "/8.0.0.{$sig3}.jpg", 'not-jpeg-bytes');

        $first = BglMapTiles::import($source, 'far-harbor', $root);
        self::assertSame(['copied' => 2, 'unchanged' => 0, 'replaced' => 0, 'skipped' => 2], $first);

        // Replace one tile with a new signature and re-import.
        unlink($source . "/16.0.0.{$sig2}.jpg");
        file_put_contents($source . "/16.0.0.{$sig3}.jpg", $this->fakeJpeg('b-new'));
        $second = BglMapTiles::import($source, 'far-harbor', $root);
        self::assertSame(['copied' => 0, 'unchanged' => 1, 'replaced' => 1, 'skipped' => 2], $second);
        self::assertCount(2, BglMapTiles::list('far-harbor', $root));
    }

    public function testRegistryLoadsShippedFalloutManifestsUserOverridesAndAutoWorldspaces(): void
    {
        $userDir = $this->tmpDir . '/user-maps';
        $tilesRoot = $this->tmpDir . '/tiles';
        mkdir($userDir, 0775, true);

        // Hide Nuka-World via user override and add a custom mod manifest.
        file_put_contents($userDir . '/nuka-world.json', json_encode(['id' => 'nuka-world', 'enabled' => false], JSON_THROW_ON_ERROR));
        file_put_contents($userDir . '/point-lookout.json', json_encode([
            'id' => 'point-lookout',
            'name' => 'Point Lookout',
            'order' => 40,
            'worldspace' => ['plugin' => 'PointLookout.esm', 'baseid' => '00000F99', 'editor_id' => 'PointLookoutWorld'],
            'cells' => ['x0' => -20, 'y0' => -20, 'x1' => 20, 'y1' => 20],
            'levels' => [16, 8, 4],
            'regions' => 'none',
        ], JSON_THROW_ON_ERROR));

        $worldspaces = [
            ['worldspace_id' => 1, 'map_worldspace_id' => 1, 'plugin' => 'Fallout4.esm', 'baseid' => '0000003C', 'editor_id' => 'Commonwealth', 'name' => 'Commonwealth', 'lod' => null],
            ['worldspace_id' => 2, 'map_worldspace_id' => 2, 'plugin' => 'DLCCoast.esm', 'baseid' => '00000B0F', 'editor_id' => 'DLC03FarHarbor', 'name' => 'Far Harbor', 'lod' => null],
            ['worldspace_id' => 3, 'map_worldspace_id' => 3, 'plugin' => 'PointLookout.esm', 'baseid' => '00000F99', 'editor_id' => 'PointLookoutWorld', 'name' => 'Point Lookout', 'lod' => null],
            ['worldspace_id' => 4, 'map_worldspace_id' => 4, 'plugin' => 'CustomMod.esp', 'baseid' => '00001A2B', 'editor_id' => 'CustomValley', 'name' => 'Custom Valley', 'lod' => null],
        ];
        $locations = [
            ['map_worldspace_id' => 1, 'hidden' => false, 'map_x' => 4096.0, 'map_y' => 8192.0],
            ['map_worldspace_id' => 2, 'hidden' => false, 'map_x' => -4096.0, 'map_y' => 4096.0],
            ['map_worldspace_id' => 4, 'hidden' => false, 'map_x' => 0.0, 'map_y' => 0.0],
            ['map_worldspace_id' => 4, 'hidden' => false, 'map_x' => 12288.0, 'map_y' => 16384.0],
        ];

        $registry = new BglMapRegistry($worldspaces, $locations, BglMapRegistry::shippedDirectory(), $userDir);
        $maps = $registry->maps();
        $ids = array_column($maps, 'id');

        self::assertContains('commonwealth', $ids);
        self::assertContains('far-harbor', $ids);
        self::assertNotContains('nuka-world', $ids, 'Disabled user override must hide shipped map.');
        self::assertContains('point-lookout', $ids);
        self::assertContains('ws-custommod-00001a2b', $ids, 'Unmapped catalog worldspace with placed locations must auto-discover.');

        $commonwealth = $registry->find('commonwealth');
        self::assertNotNull($commonwealth);
        self::assertSame(1, $commonwealth['worldspace_id']);
        self::assertSame(1, $commonwealth['places']);
        self::assertSame('shipped', $commonwealth['source']);
        self::assertSame(['x0' => -96, 'y0' => -96], $commonwealth['grid']);

        $farHarbor = $registry->find('far-harbor');
        self::assertNotNull($farHarbor);
        self::assertSame(['x0' => -73, 'y0' => -59], $farHarbor['grid']);

        $auto = $registry->find('ws-custommod-00001a2b');
        self::assertNotNull($auto);
        self::assertSame('auto', $auto['source']);
        self::assertSame(2, $auto['places']);
        self::assertSame(['x0' => 0, 'y0' => 0], $auto['grid']);

        // Lookup by worldspace plugin + baseid, plugin + editor_id, or unique editor_id fallback.
        self::assertSame('commonwealth', $registry->findByWorldspace('Fallout4.esm', '0x0000003C')['id'] ?? null);
        self::assertSame('far-harbor', $registry->findByWorldspace('dlccoast.esm', null, 'DLC03FarHarbor')['id'] ?? null);
        self::assertSame('far-harbor', $registry->findByWorldspace('', null, 'DLC03FarHarbor')['id'] ?? null);
        self::assertSame('ws-custommod-00001a2b', $registry->idForWorldspace(4));

        // Tile count projection attaches live tile counts.
        BglMapTiles::store('commonwealth', 32, -32, -32, 'aaaaaaaaaaaaaaaa', $this->fakeJpeg(), $tilesRoot);
        $counted = BglMapRegistry::withTileCounts($maps, $tilesRoot);
        $cwCounted = array_values(array_filter($counted, static fn (array $m): bool => $m['id'] === 'commonwealth'))[0];
        self::assertSame(1, $cwCounted['tiles']);
    }

    public function testShippedFalloutManifestsHaveExactLodGridsAndLanGuardAllowsNativeUploads(): void
    {
        $registry = new BglMapRegistry([], [], BglMapRegistry::shippedDirectory(), $this->tmpDir . '/empty-user');
        $byId = [];
        foreach ($registry->maps() as $map) {
            $byId[$map['id']] = $map;
        }
        self::assertSame(['x0' => -96, 'y0' => -96], $byId['commonwealth']['grid'] ?? null);
        self::assertSame(['x0' => -73, 'y0' => -59], $byId['far-harbor']['grid'] ?? null);
        self::assertSame(['x0' => -32, 'y0' => -32], $byId['nuka-world']['grid'] ?? null);

        require_once dirname(__DIR__, 2) . '/lib/management_request_guard.php';
        // Native game client uploading from LAN IP literal must be allowed.
        $lanNative = [
            'REQUEST_METHOD' => 'POST',
            'HTTP_HOST' => '192.168.1.50:8110',
            'REMOTE_ADDR' => '192.168.1.42',
            'HTTP_USER_AGENT' => 'SYNTH/1',
            'CONTENT_TYPE' => 'application/json',
        ];
        self::assertNull(synthManagementRequestRefusal($lanNative, 'browser', true));

        // Cross-origin browser POST must still be refused.
        $crossOrigin = $lanNative + ['HTTP_ORIGIN' => 'http://evil.example'];
        self::assertNotNull(synthManagementRequestRefusal($crossOrigin, 'browser', true));

        // Unidentified browser POST must still be refused.
        $unidentifiedBrowser = [
            'REQUEST_METHOD' => 'POST',
            'HTTP_HOST' => '192.168.1.50:8110',
            'REMOTE_ADDR' => '192.168.1.42',
            'HTTP_USER_AGENT' => 'Mozilla/5.0',
        ];
        self::assertNotNull(synthManagementRequestRefusal($unidentifiedBrowser, 'browser', true));
    }

    public function testTileStorageRejectsSymlinkedMapOrTerrainDirectories(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('POSIX symlink test runs on Linux/WSL.');
        }
        $root = $this->tmpDir . '/symlink-root';
        $outside = $this->tmpDir . '/outside-target';
        mkdir($root . '/commonwealth', 0775, true);
        mkdir($outside, 0775, true);
        $sig = 'abcdef0123456789';
        file_put_contents($outside . "/16.0.0.{$sig}.jpg", $this->fakeJpeg('escape'));

        symlink($outside, $root . '/commonwealth/terrain');

        self::assertSame([], BglMapTiles::list('commonwealth', $root));
        self::assertNull(BglMapTiles::path('commonwealth', "16.0.0.{$sig}.jpg", $root));
        self::assertSame('refused', BglMapTiles::store('commonwealth', 16, 1, 1, $sig, $this->fakeJpeg('new'), $root));

        symlink($outside, $root . '/far-harbor');
        self::assertSame([], BglMapTiles::list('far-harbor', $root));
        self::assertSame('refused', BglMapTiles::store('far-harbor', 16, 1, 1, $sig, $this->fakeJpeg('new'), $root));
    }
}
