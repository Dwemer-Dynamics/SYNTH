<?php

declare(strict_types=1);

namespace Synth\Tests\Music;

require_once dirname(__DIR__) . '/Fixtures/DatabaseTestCase.php';

use DatabaseTestCase;
use InvalidArgumentException;
use Synth\Core\DbManager\Dao\MusicConnectorDao;
use Synth\Core\DbManager\Database;
use Synth\Core\DbManager\Editor\EditError;
use Doctrine\DBAL\DriverManager;
use Synth\Core\DbManager\Editor\EntityEditor;
use Synth\Core\Doctrine\EntityManagerFactory;
use Synth\Core\Entities\System\MusicConnector;
use Synth\Managers\ConfigManager\ConfigManager;
use Synth\Managers\Music\MusicKeyResolver;

final class MusicConnectorTest extends DatabaseTestCase
{
    private \sql $db;
    private \Doctrine\DBAL\Connection $editorConn;
    private EntityEditor $editor;

    public function setUp(): void
    {
        parent::setUp();
        $this->db = new \sql();
        \Synth\Bootstrap::set('db', $this->db);
        $em = EntityManagerFactory::forSharedSession($this->db);
        Database::bootWith($em);
        $settings = synthTestDatabaseSettings();
        $this->editorConn = DriverManager::getConnection([
            'driver' => 'pgsql',
            'host' => $settings['host'],
            'port' => (int) $settings['port'],
            'dbname' => self::$testDatabaseName,
            'user' => $settings['user'],
            'password' => $settings['password'],
        ]);
        $this->editor = new EntityEditor($this->editorConn);
        MusicKeyResolver::setRowsProvider(static fn (): array => []);
    }

    public function tearDown(): void
    {
        MusicKeyResolver::setRowsProvider(null);
        $this->editorConn->close();
        Database::reset();
        $this->db->close();
        \Synth\Bootstrap::forget('db');
        parent::tearDown();
    }

    public function testSeededPresetsMatchFixedFourServices(): void
    {
        $rows = MusicConnectorDao::shared()->findAll();
        self::assertCount(4, $rows);

        $byDriver = [];
        foreach ($rows as $entity) {
            $arr = $entity->toArray();
            $byDriver[$arr['driver']] = $arr;
            MusicConnector::validate($arr);
        }

        self::assertSame(['eleven', 'suno', 'minimax', 'ace'], array_keys($byDriver));
        self::assertSame('music_v2_5', $byDriver['eleven']['model']);
        self::assertSame(30, $byDriver['eleven']['duration']);
        self::assertNull($byDriver['eleven']['url']);

        self::assertSame('V6', $byDriver['suno']['model']);
        self::assertSame(30, $byDriver['suno']['duration']);
        self::assertNull($byDriver['suno']['url']);

        self::assertSame('v2.6', $byDriver['minimax']['model']);
        self::assertNull($byDriver['minimax']['duration']);
        self::assertNull($byDriver['minimax']['url']);

        self::assertSame('server-default', $byDriver['ace']['model']);
        self::assertSame(30, $byDriver['ace']['duration']);
        self::assertSame('http://127.0.0.1:8026', $byDriver['ace']['url']);
    }

    public function testEditorEnrichesServiceAndKeyStatusWithoutExposingSecrets(): void
    {
        MusicKeyResolver::setRowsProvider(static fn (): array => [
            ['id' => 'shared:1', 'store' => 'shared', 'label' => 'ElevenLabs', 'provider' => 'elevenlabs', 'origin' => 'https://api.elevenlabs.io:443', 'revision' => '1', 'secret' => 'sk_super_secret_123'],
        ]);

        $list = $this->editor->list('music-connector', []);
        self::assertSame(4, $list['total']);
        $byDriver = [];
        foreach ($list['items'] as $item) {
            $byDriver[$item['driver']] = $item;
            self::assertStringNotContainsString('sk_super_secret_123', json_encode($item, JSON_THROW_ON_ERROR));
        }

        self::assertSame('ElevenLabs Music', $byDriver['eleven']['service']);
        self::assertSame('Global key linked', $byDriver['eleven']['key_status']);
        self::assertSame('Suno', $byDriver['suno']['service']);
        self::assertSame('No key saved', $byDriver['suno']['key_status']);
        self::assertSame('ACE-Step', $byDriver['ace']['service']);
        self::assertSame('No key needed', $byDriver['ace']['key_status']);
    }

    public function testFixedPresetRefusesCreateAndDeleteWith409(): void
    {
        $ace = MusicConnectorDao::shared()->findByDriver('ace');
        self::assertNotNull($ace);

        try {
            $this->editor->create('music-connector', [
                'label' => 'Extra',
                'driver' => 'suno',
                'model' => 'V6',
                'url' => null,
                'duration' => 30,
                'style' => 'acoustic ballad',
                'conversion' => 'off',
            ]);
            self::fail('POST music-connector must be refused with 409.');
        } catch (EditError $e) {
            self::assertSame(409, $e->getStatus());
        }

        try {
            $this->editor->delete('music-connector', [(string) $ace->getId()]);
            self::fail('DELETE music-connector must be refused with 409.');
        } catch (EditError $e) {
            self::assertSame(409, $e->getStatus());
        }
    }

    public function testPatchLocksDriverAndValidatesFullMergedRow(): void
    {
        $eleven = MusicConnectorDao::shared()->findByDriver('eleven');
        $minimax = MusicConnectorDao::shared()->findByDriver('minimax');
        $ace = MusicConnectorDao::shared()->findByDriver('ace');
        self::assertNotNull($eleven);
        self::assertNotNull($minimax);
        self::assertNotNull($ace);

        // Changing driver is forbidden.
        try {
            $this->editor->update('music-connector', [(string) $eleven->getId()], ['driver' => 'suno']);
            self::fail('Changing music connector driver must fail.');
        } catch (EditError $e) {
            self::assertSame(400, $e->getStatus());
        }

        // ElevenLabs duration cap is 120s.
        try {
            $this->editor->update('music-connector', [(string) $eleven->getId()], ['duration' => 121]);
            self::fail('ElevenLabs duration > 120 must fail.');
        } catch (EditError $e) {
            self::assertSame(400, $e->getStatus());
        }

        // Valid ElevenLabs update.
        $updated = $this->editor->update('music-connector', [(string) $eleven->getId()], ['duration' => 60, 'model' => 'music_v2']);
        self::assertSame(60, $updated['duration']);
        self::assertSame('music_v2', $updated['model']);

        // MiniMax requires null duration.
        try {
            $this->editor->update('music-connector', [(string) $minimax->getId()], ['duration' => 30]);
            self::fail('MiniMax non-null duration must fail.');
        } catch (EditError $e) {
            self::assertSame(400, $e->getStatus());
        }

        // Cloud URL must remain null.
        try {
            $this->editor->update('music-connector', [(string) $eleven->getId()], ['url' => 'https://example.com']);
            self::fail('Cloud connector URL must be refused.');
        } catch (EditError $e) {
            self::assertSame(400, $e->getStatus());
        }

        // ACE-Step origin validation.
        foreach (['http://example.com:8026', 'http://127.0.0.1:8026/path', 'http://127.0.0.1:99999', 'ftp://localhost:8026'] as $badUrl) {
            try {
                $this->editor->update('music-connector', [(string) $ace->getId()], ['url' => $badUrl]);
                self::fail("Invalid ACE-Step URL {$badUrl} must fail.");
            } catch (EditError $e) {
                self::assertSame(400, $e->getStatus());
            }
        }
        $aceUpdated = $this->editor->update('music-connector', [(string) $ace->getId()], ['url' => 'https://ace.example.com:8443', 'duration' => 180]);
        self::assertSame('https://ace.example.com:8443', $aceUpdated['url']);
        self::assertSame(180, $aceUpdated['duration']);
    }

    public function testConfigManagerValidatesMusicSettings(): void
    {
        $config = ConfigManager::forSession($this->db);
        self::assertSame(0, $config->effective('MUSIC_CONNECTOR_ID'));
        self::assertTrue((bool) $config->effective('MUSIC_RESTRICT'));
        self::assertSame('auto', $config->effective('MUSIC_PERFORMER'));
        self::assertSame('', $config->effective('MUSIC_SINGING_VOICE'));
        self::assertFalse((bool) $config->effective('MUSIC_AUTONOMOUS'));
        self::assertTrue((bool) $config->effective('MUSIC_MEMORIES'));
        self::assertTrue((bool) $config->effective('MUSIC_CACHE'));
        self::assertSame(300, $config->effective('MUSIC_COOLDOWN'));
        self::assertSame(5, $config->effective('MUSIC_DAILY_LIMIT'));

        $ace = MusicConnectorDao::shared()->findByDriver('ace');
        self::assertNotNull($ace);
        self::assertSame($ace->getId(), $config->setEditable('MUSIC_CONNECTOR_ID', $ace->getId()));
        self::assertSame('auto', $config->setEditable('MUSIC_SINGING_VOICE', 'auto'));
        self::assertSame('voice_abc-123', $config->setEditable('MUSIC_SINGING_VOICE', 'voice_abc-123'));
        self::assertSame(86400, $config->setEditable('MUSIC_COOLDOWN', 86400));
        self::assertSame(0, $config->setEditable('MUSIC_DAILY_LIMIT', 0));
        self::assertSame('allow', $config->setEditable('MUSIC_PERFORMER', 'allow'));

        foreach ([
            ['MUSIC_CONNECTOR_ID', 999999],
            ['MUSIC_CONNECTOR_ID', -1],
            ['MUSIC_SINGING_VOICE', 'bad voice with spaces!'],
            ['MUSIC_COOLDOWN', -1],
            ['MUSIC_COOLDOWN', 86401],
            ['MUSIC_DAILY_LIMIT', -1],
            ['MUSIC_DAILY_LIMIT', 1001],
            ['MUSIC_PERFORMER', 'invalid_mode'],
        ] as [$key, $bad]) {
            try {
                $config->setEditable($key, $bad);
                self::fail("Setting {$key} to " . json_encode($bad) . ' must fail validation.');
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }
}
