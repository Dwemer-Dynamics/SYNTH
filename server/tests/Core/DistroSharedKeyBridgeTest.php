<?php

declare(strict_types=1);

namespace Synth\Tests\Core;

use DatabaseTestCase;
use sql;
use Synth\Bootstrap;
use Synth\Core\DbManager\Dao\ApiBadgeDao;
use Synth\Core\DbManager\Dao\ApiKeyRowsDao;
use Synth\Core\DbManager\Database;
use Synth\Core\SharedApiKeyStore;

require_once dirname(__DIR__) . '/Fixtures/DatabaseTestCase.php';

/**
 * Verifies DwemerDistro shared_keys.php bridge discovery, security checks, fallback behavior,
 * and provider-based global key resolution (including custom DwemerDistro labels like "Standard dialogue").
 */
final class DistroSharedKeyBridgeTest extends DatabaseTestCase
{
    /** @var array<string, string|false> */
    private array $savedEnv = [];
    /** @var list<string> */
    private array $tempFiles = [];

    public function setUp(): void
    {
        parent::setUp();
        foreach (['CHIM_SHARED_DB_HOST', 'CHIM_SHARED_DB_PORT', 'CHIM_SHARED_DB_NAME', 'CHIM_SHARED_DB_USER', 'CHIM_SHARED_DB_PASSWORD'] as $name) {
            $this->savedEnv[$name] = getenv($name);
        }
        SharedApiKeyStore::resetDistroBridge();
    }

    public function tearDown(): void
    {
        SharedApiKeyStore::resetDistroBridge();
        foreach ($this->savedEnv as $name => $value) {
            if ($value === false) {
                putenv($name);
            } else {
                putenv($name . '=' . $value);
            }
        }
        foreach ($this->tempFiles as $file) {
            if (is_link($file) || is_file($file)) {
                @unlink($file);
            }
        }
        $this->tempFiles = [];
        parent::tearDown();
    }

    private function clearSharedEnv(): void
    {
        foreach (['CHIM_SHARED_DB_HOST', 'CHIM_SHARED_DB_PORT', 'CHIM_SHARED_DB_NAME', 'CHIM_SHARED_DB_USER', 'CHIM_SHARED_DB_PASSWORD'] as $name) {
            putenv($name);
        }
    }

    public function testAbsentBridgeAndEmptyEnvFallsBackCleanlyToNull(): void
    {
        $this->clearSharedEnv();
        SharedApiKeyStore::setDistroBridge(sys_get_temp_dir() . '/nonexistent-synth-bridge-' . bin2hex(random_bytes(6)) . '.php');

        self::assertSame(SharedApiKeyStore::BRIDGE_ABSENT, SharedApiKeyStore::distroBridgeState());
        self::assertNull(SharedApiKeyStore::fromEnvironment());
    }

    public function testExplicitSharedDbEnvTakesPrecedenceOverBridge(): void
    {
        SharedApiKeyStore::setDistroBridge(null, true);
        putenv('CHIM_SHARED_DB_HOST=127.0.0.1');
        putenv('CHIM_SHARED_DB_PORT=5433');
        putenv('CHIM_SHARED_DB_NAME=dwemer_unit_keys');
        putenv('CHIM_SHARED_DB_USER=dwemer');
        putenv('CHIM_SHARED_DB_PASSWORD=dwemer');

        $store = SharedApiKeyStore::fromEnvironment();
        self::assertInstanceOf(SharedApiKeyStore::class, $store);
        self::assertFalse($store->isDistroBridge());
    }

    public function testSymlinkAndWorldWritableBridgeFilesAreRefused(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('POSIX file mode and symlink checks run on Linux/WSL.');
        }
        $this->clearSharedEnv();

        $writable = sys_get_temp_dir() . '/synth-writable-bridge-' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents($writable, "<?php\n");
        chmod($writable, 0666);
        $this->tempFiles[] = $writable;

        SharedApiKeyStore::setDistroBridge($writable, false, false);
        self::assertSame(SharedApiKeyStore::BRIDGE_UNSUPPORTED, SharedApiKeyStore::distroBridgeState());
        self::assertNull(SharedApiKeyStore::fromEnvironment());

        $target = sys_get_temp_dir() . '/synth-target-bridge-' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents($target, "<?php\n");
        chmod($target, 0644);
        $this->tempFiles[] = $target;

        $link = sys_get_temp_dir() . '/synth-link-bridge-' . bin2hex(random_bytes(4)) . '.php';
        symlink($target, $link);
        $this->tempFiles[] = $link;

        SharedApiKeyStore::setDistroBridge($link, false, false);
        self::assertSame(SharedApiKeyStore::BRIDGE_UNSUPPORTED, SharedApiKeyStore::distroBridgeState());
        self::assertNull(SharedApiKeyStore::fromEnvironment());
    }

    public function testDefaultForProviderMatchesCustomDwemerDistroLabelsAndPloofy(): void
    {
        $db = new sql();
        Bootstrap::set('db', $db);
        Database::reset();
        Database::boot($db);

        try {
            $dao = new ApiBadgeDao($db);
            // Delete the fixture's default "OpenRouter" key so we can test a DwemerDistro-labelled OpenRouter key.
            foreach ($dao->listAll() as $existing) {
                if ($existing->store() === 'shared' && $existing->provider() === 'openrouter') {
                    $dao->delete($existing->ref());
                }
            }

            $orRef = $dao->create('shared', 'Standard dialogue', 'SYNTHKEY-distro-or', ['provider' => 'openrouter']);
            self::assertNotNull($orRef);

            $inworldRef = $dao->create('shared', 'Inworld speech', 'SYNTHKEY-distro-inworld', ['provider' => 'inworld']);
            self::assertNotNull($inworldRef);

            $ploofyRef = $dao->create('shared', 'Ploofy', 'SYNTHKEY-distro-ploofy', ['provider' => 'ploofy']);
            self::assertNotNull($ploofyRef);

            $foundOr = $dao->defaultForProvider('OpenRouter');
            self::assertNotNull($foundOr);
            self::assertSame($orRef->toString(), $foundOr->ref()->toString());
            self::assertSame('Standard dialogue', $foundOr->label());

            $foundInworld = $dao->defaultForProvider('Inworld');
            self::assertNotNull($foundInworld);
            self::assertSame($inworldRef->toString(), $foundInworld->ref()->toString());

            $foundPloofy = $dao->defaultForProvider('Ploofy');
            self::assertNotNull($foundPloofy);
            self::assertSame($ploofyRef->toString(), $foundPloofy->ref()->toString());

            // Origin-pinned lookup returns metadata without secrets and enforces exact origin.
            $matches = $dao->globalKeysForOrigin('openrouter', 'https://openrouter.ai:443');
            self::assertCount(1, $matches);
            self::assertSame($orRef->toString(), $matches[0]->ref()->toString());
            self::assertSame([], $dao->globalKeysForOrigin('openrouter', 'https://evil.example.test:443'));

            // Secret resolution still enforces exact origin.
            self::assertSame('SYNTHKEY-distro-or', $dao->secretForEndpoint($orRef, 'https://openrouter.ai/api/v1/chat/completions', 'OpenRouter'));
            self::assertSame('', $dao->secretForEndpoint($orRef, 'https://evil.example.test/api/v1/chat/completions', 'OpenRouter'));
        } finally {
            Database::reset();
            $db->close();
        }
    }

    public function testLocalKeysKeepWorkingWhenSharedStoreIsUnavailable(): void
    {
        $db = new sql();
        Bootstrap::set('db', $db);
        Database::reset();
        Database::boot($db);

        try {
            ApiKeyRowsDao::useSharedStore(null);
            $dao = new ApiBadgeDao($db);
            self::assertSame('not_configured', ApiBadgeDao::unavailableReason());
            self::assertFalse($dao->storeStatus()['available']);

            $localRef = $dao->create('local', 'Quickstart openrouter', 'SYNTHKEY-local-only');
            self::assertNotNull($localRef);
            self::assertFalse($localRef->isShared());
            self::assertSame('local', $localRef->store());
            self::assertSame('SYNTHKEY-local-only', $dao->secretForEndpoint($localRef, 'https://openrouter.ai/api/v1/chat/completions', 'OpenRouter'));
        } finally {
            ApiKeyRowsDao::useSharedStore(false);
            Database::reset();
            $db->close();
        }
    }

    public function testSealedSharedKeyIsRecognizedWhenDistroBridgeIsAvailable(): void
    {
        $db = new sql();
        Bootstrap::set('db', $db);
        Database::reset();
        Database::boot($db);

        try {
            $dao = new ApiBadgeDao($db);
            foreach ($dao->listAll() as $existing) {
                if ($existing->store() === 'shared' && $existing->provider() === 'openrouter') {
                    $dao->delete($existing->ref());
                }
            }

            $sharedDb = pg_connect(synthTestConnectionString('dwemer_unit_keys'), PGSQL_CONNECT_FORCE_NEW);
            self::assertNotFalse($sharedDb);
            $sealedId = '11111111-2222-4333-8444-555555555555';
            pg_query_params(
                $sharedDb,
                "INSERT INTO public.api_keys (key_id, provider, label, origin, status, secret, nonce, ciphertext, revision)
                 VALUES (\$1::uuid, 'openrouter', 'Sealed OpenRouter', 'https://openrouter.ai:443', 'active', NULL, decode('01020304', 'hex'), decode('05060708', 'hex'), 1)",
                [$sealedId]
            );
            pg_close($sharedDb);

            // Without the Distro bridge, a sealed row cannot be opened so hasKey() stays false.
            SharedApiKeyStore::setDistroBridge(null, true);
            $withoutBridge = $dao->defaultForProvider('OpenRouter');
            self::assertNotNull($withoutBridge);
            self::assertFalse($withoutBridge->hasKey());

            // With the Distro bridge available, sealed rows report hasKey() = true and masked preview.
            $fakeBridge = sys_get_temp_dir() . '/synth-fake-bridge-' . bin2hex(random_bytes(4)) . '.php';
            file_put_contents($fakeBridge, "<?php\nif (!class_exists('DistroSharedKeys', false)) { final class DistroSharedKeys { public const CAPABILITIES = ['chim_badge_binding']; } }\n");
            chmod($fakeBridge, 0644);
            $this->tempFiles[] = $fakeBridge;
            SharedApiKeyStore::setDistroBridge($fakeBridge, false, false);

            $withBridge = $dao->defaultForProvider('OpenRouter');
            self::assertNotNull($withBridge);
            self::assertTrue($withBridge->hasKey());
            self::assertSame('********', $withBridge->preview());
            self::assertGreaterThanOrEqual(1, (new ApiKeyRowsDao($db))->countWithKeys());
        } finally {
            SharedApiKeyStore::resetDistroBridge();
            Database::reset();
            $db->close();
        }
    }
}
