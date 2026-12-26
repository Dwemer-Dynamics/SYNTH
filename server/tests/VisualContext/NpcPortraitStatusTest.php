<?php

declare(strict_types=1);

namespace Synth\Tests\VisualContext;

require_once dirname(__DIR__) . '/Fixtures/DatabaseTestCase.php';

use DatabaseTestCase;
use Synth\Core\DbManager\Database;

/**
 * Verifies GET /api/v1/edit/npc/portrait/status: context-sequence-free read-only portrait status for AutoPortraits.
 * Never returns HTTP 409 for unregistered actors or missing profile revisions; enforces loopback/browser guard and strict validation.
 */
final class NpcPortraitStatusTest extends DatabaseTestCase
{
    /** @var resource|null */
    private $server = null;
    private ?\sql $db = null;
    private string $base = '';
    private string $playthrough = '';

    public function setUp(): void
    {
        parent::setUp();
        $socket = @stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        if ($socket === false) {
            self::markTestSkipped('No loopback port available');
        }
        $port = (int) explode(':', (string) stream_socket_get_name($socket, false))[1];
        fclose($socket);

        $this->db = new \sql();
        \Synth\Bootstrap::set('db', $this->db);
        Database::reset();
        Database::boot($this->db);
        $this->playthrough = 'pt-npc-portrait-' . bin2hex(random_bytes(6));

        $root = dirname(__DIR__, 2);
        $env = synthTestDatabaseEnvironment(['SYNTH_DB_NAME' => synthTestDatabaseName()]);
        unset($env['PHPUNIT_TEST']);
        $env['SYNTH_BACKGROUND_START_SCRIPT'] = '/nonexistent-disposable-background-script';
        $env['SYNTH_BACKGROUND_PORT'] = '61998';
        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';

        $this->server = proc_open(
            [PHP_BINARY, '-S', "127.0.0.1:$port", '-t', $root, $root . '/router.php'],
            [0 => ['file', $null, 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']],
            $pipes,
            $root,
            $env
        );
        $this->base = "http://127.0.0.1:$port";
        for ($i = 0; $i < 50; $i++) {
            $probe = @fsockopen('127.0.0.1', $port);
            if ($probe) {
                fclose($probe);
                return;
            }
            usleep(100000);
        }
        self::fail('The test server did not start');
    }

    public function tearDown(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
        if ($this->playthrough !== '' && $this->db !== null) {
            $pt = $this->db->escape($this->playthrough);
            $rows = $this->db->fetchAll("SELECT id FROM public.core_actor_identity WHERE playthrough_id = '{$pt}'");
            foreach ($rows as $row) {
                $id = (int) ($row['id'] ?? 0);
                if ($id > 0) {
                    $this->db->execQuery("DELETE FROM public.core_npc WHERE actor_identity_id = {$id}");
                    $this->db->execQuery("DELETE FROM public.core_actor_identity WHERE id = {$id}");
                }
            }
        }
        Database::reset();
        parent::tearDown();
    }

    /**
     * @param list<string> $headers
     * @return array{0: int, 1: array<string, mixed>, 2: string}
     */
    private function call(string $method, string $path, array $headers = []): array
    {
        $ch = curl_init($this->base . $path);
        $allow = '';
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_NOBODY => $method === 'HEAD',
            CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$allow): int {
                if (stripos($line, 'Allow:') === 0) {
                    $allow = trim(substr($line, 6));
                }
                return strlen($line);
            },
        ]);
        $raw = (string) curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $decoded = json_decode($raw, true);

        return [$status, is_array($decoded) ? $decoded : [], $allow];
    }

    private function seedNpc(string $formId, string $plugin, string $name, array $metadata = []): void
    {
        self::assertNotNull($this->db);
        $f = $this->db->escape($formId);
        $p = $this->db->escape($plugin);
        $pt = $this->db->escape($this->playthrough);
        $n = $this->db->escape($name);
        $m = $this->db->escape(json_encode($metadata, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $row = $this->db->fetchOne(
            "INSERT INTO public.core_actor_identity (game, full_form_id, origin_plugin, playthrough_id, display_name)
             VALUES ('fo4', '{$f}', '{$p}', '{$pt}', '{$n}') RETURNING id"
        );
        $identityId = (int) ($row['id'] ?? 0);
        self::assertGreaterThan(0, $identityId);
        $this->db->execQuery(
            "INSERT INTO public.core_npc (actor_identity_id, npc_name, metadata)
             VALUES ({$identityId}, '{$n}', CAST('{$m}' AS jsonb))"
        );
    }

    public function testUnregisteredPlacedActorReturns200MissingNot409(): void
    {
        $query = http_build_query([
            'playthrough' => $this->playthrough,
            'actor' => '0x0001A4DA',
            'plugin' => 'Fallout4.esm',
        ]);
        [$status, $body] = $this->call('GET', '/api/v1/edit/npc/portrait/status?' . $query);
        self::assertSame(200, $status);
        self::assertSame([
            'ok' => true,
            'has_portrait' => false,
            'image_id' => '',
            'refresh' => false,
            'registered' => false,
        ], $body);
    }

    public function testRegisteredNpcWithoutAndWithPortraitAndCaseInsensitivity(): void
    {
        $this->seedNpc('0x0001A4DA', 'Fallout4.esm', 'Marcy Long', []);
        $this->seedNpc('0x0001A4D8', 'Fallout4.esm', 'Sturges', [
            'portrait_media_id' => 'media/' . str_repeat('a', 64),
            'portrait_refresh_requested' => true,
        ]);
        $this->seedNpc('0x00002F1F', 'Fallout4.esm', 'Piper', [
            'portrait' => 'data/pictures/gallery/piper.jpg',
        ]);

        // Missing portrait, case-insensitive hex & plugin.
        [$status1, $body1] = $this->call('GET', '/api/v1/edit/npc/portrait/status?' . http_build_query([
            'playthrough' => $this->playthrough,
            'actor' => '0x0001a4da',
            'plugin' => 'fallout4.esm',
        ]));
        self::assertSame(200, $status1);
        self::assertSame([
            'ok' => true,
            'has_portrait' => false,
            'image_id' => '',
            'refresh' => false,
            'registered' => true,
        ], $body1);

        // Portrait via portrait_media_id + refresh flag.
        [$status2, $body2] = $this->call('GET', '/api/v1/edit/npc/portrait/status?' . http_build_query([
            'playthrough' => $this->playthrough,
            'actor' => '0x0001A4D8',
            'plugin' => 'Fallout4.esm',
        ]));
        self::assertSame(200, $status2);
        self::assertSame([
            'ok' => true,
            'has_portrait' => true,
            'image_id' => 'media/' . str_repeat('a', 64),
            'refresh' => true,
            'registered' => true,
        ], $body2);

        // Legacy portrait path fallback.
        [$status3, $body3] = $this->call('GET', '/api/v1/edit/npc/portrait/status?' . http_build_query([
            'playthrough' => $this->playthrough,
            'actor' => '0x00002F1F',
            'plugin' => 'Fallout4.esm',
        ]));
        self::assertSame(200, $status3);
        self::assertSame([
            'ok' => true,
            'has_portrait' => true,
            'image_id' => 'data/pictures/gallery/piper.jpg',
            'refresh' => false,
            'registered' => true,
        ], $body3);

        // HEAD succeeds with 200.
        [$headStatus] = $this->call('HEAD', '/api/v1/edit/npc/portrait/status?' . http_build_query([
            'playthrough' => $this->playthrough,
            'actor' => '0x0001A4DA',
            'plugin' => 'Fallout4.esm',
        ]));
        self::assertSame(200, $headStatus);
    }

    public function testMethodValidationQueryValidationAndLoopbackGuard(): void
    {
        $validQuery = http_build_query([
            'playthrough' => $this->playthrough,
            'actor' => '0x0001A4DA',
            'plugin' => 'Fallout4.esm',
        ]);

        // POST refused with 405 and Allow: GET, HEAD.
        [$postStatus, , $allow] = $this->call('POST', '/api/v1/edit/npc/portrait/status?' . $validQuery);
        self::assertSame(405, $postStatus);
        self::assertSame('GET, HEAD', $allow);

        // Proxy forwarding header and cross-site Origin are both refused with 403.
        [$fwdStatus] = $this->call('GET', '/api/v1/edit/npc/portrait/status?' . $validQuery, ['X-Forwarded-For: 203.0.113.5']);
        self::assertSame(403, $fwdStatus);
        [$originStatus] = $this->call('GET', '/api/v1/edit/npc/portrait/status?' . $validQuery, ['Origin: https://evil.example']);
        self::assertSame(403, $originStatus);

        // Invalid actor (zero, runtime 0xFF, malformed), invalid plugin, unknown parameter -> 400.
        foreach ([
            ['playthrough' => $this->playthrough, 'actor' => '0x00000000', 'plugin' => 'Fallout4.esm'],
            ['playthrough' => $this->playthrough, 'actor' => '0xFF000123', 'plugin' => 'Fallout4.esm'],
            ['playthrough' => $this->playthrough, 'actor' => '1234', 'plugin' => 'Fallout4.esm'],
            ['playthrough' => $this->playthrough, 'actor' => '0x0001A4DA', 'plugin' => '../evil.esm'],
            ['playthrough' => '../bad', 'actor' => '0x0001A4DA', 'plugin' => 'Fallout4.esm'],
            ['playthrough' => $this->playthrough, 'actor' => '0x0001A4DA', 'plugin' => 'Fallout4.esm', 'extra' => '1'],
        ] as $params) {
            [$status] = $this->call('GET', '/api/v1/edit/npc/portrait/status?' . http_build_query($params));
            self::assertSame(400, $status, 'Expected 400 for params: ' . json_encode($params));
        }
    }

    public function testSetPortraitMediaClearsRefreshFlagAndEmptyPortraitIsReplacedWhenOnlyIfMissing(): void
    {
        self::assertNotNull($this->db);
        $mediaId = 'media/' . str_repeat('b', 64);
        $this->seedNpc('0x0001A4D9', 'Fallout4.esm', 'Jun Long', [
            'portrait' => '',
            'portrait_refresh_requested' => true,
        ]);

        $npcRow = $this->db->fetchOne(
            "SELECT n.id, n.actor_identity_id FROM public.core_npc n
             JOIN public.core_actor_identity a ON a.id = n.actor_identity_id
             WHERE a.playthrough_id = '" . $this->db->escape($this->playthrough) . "' AND a.full_form_id = '0x0001A4D9'"
        );
        $npcId = (int) ($npcRow['id'] ?? 0);
        $actorIdentityId = (int) ($npcRow['actor_identity_id'] ?? 0);
        self::assertGreaterThan(0, $npcId);
        self::assertGreaterThan(0, $actorIdentityId);

        // Blank portrait string must not short-circuit onlyIfMissing capture, and storing media clears refresh flag.
        $written = \Synth\Core\Entities\System\Npc::setCapturedPortrait($this->db, $actorIdentityId, $mediaId, true);
        self::assertTrue($written);

        $updated = $this->db->fetchOne("SELECT metadata FROM public.core_npc WHERE id = {$npcId}");
        $meta = json_decode((string) ($updated['metadata'] ?? '{}'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($mediaId, $meta['portrait_media_id'] ?? null);
        self::assertArrayNotHasKey('portrait_refresh_requested', $meta);
    }
}
