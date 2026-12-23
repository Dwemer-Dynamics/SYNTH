<?php

declare(strict_types=1);

namespace Synth\Tests\Music;

require_once dirname(__DIR__) . '/Fixtures/DatabaseTestCase.php';

use DatabaseTestCase;
use Synth\Core\DbManager\Dao\MusicConnectorDao;
use Synth\Core\DbManager\Database;
use Synth\Core\Doctrine\EntityManagerFactory;
use Synth\Managers\ConfigManager\ConfigManager;
use Synth\Managers\Music\MusicianResolver;

final class MusicianResolverTest extends DatabaseTestCase
{
    private \sql $db;
    private ConfigManager $config;
    private int $connectorId;

    public function setUp(): void
    {
        parent::setUp();
        $this->db = new \sql();
        \Synth\Bootstrap::set('db', $this->db);
        Database::bootWith(EntityManagerFactory::forSharedSession($this->db));
        $this->config = ConfigManager::forSession($this->db);
        $ace = MusicConnectorDao::shared()->findByDriver('ace');
        self::assertNotNull($ace);
        $this->connectorId = $ace->getId();
        $this->config->setEditable('MUSIC_CONNECTOR_ID', $this->connectorId);
    }

    public function tearDown(): void
    {
        Database::reset();
        $this->db->close();
        \Synth\Bootstrap::forget('db');
        parent::tearDown();
    }

    public function testCanonicalFallout4MusiciansPositive(): void
    {
        self::assertTrue(MusicianResolver::isCanonicalMusician(['origin_plugin' => 'Fallout4.esm', 'form_id' => '0x0002268A']));
        self::assertTrue(MusicianResolver::isCanonicalMusician(['base_origin_plugin' => 'fallout4.esm', 'base_form_id' => '2268a']));
        self::assertTrue(MusicianResolver::isCanonicalMusician(['origin_plugin' => 'DLCNukaWorld.esm', 'form_id' => '0000A5B2']));
        self::assertFalse(MusicianResolver::isCanonicalMusician(['origin_plugin' => 'Fallout4.esm', 'form_id' => '00002F1F']));
    }

    public function testFalsePositiveGuardsForDrummerBoyAndWrvrActors(): void
    {
        // Railroad courier Drummer Boy (000678CE) must NOT match even with "Drummer" in prose/occupation.
        self::assertFalse(MusicianResolver::matchesBiography(
            ['npc_name' => 'Drummer Boy', 'occupation' => 'Drummer Boy courier', 'core' => 'Railroad headquarters courier and drummer boy runner.'],
            ['origin_plugin' => 'Fallout4.esm', 'form_id' => '000678CE']
        ));

        // WRVR radio play voice actors mention "fellow performers" in prose without being singers.
        self::assertFalse(MusicianResolver::matchesBiography(
            ['npc_name' => 'Anne Hargraves', 'occupation' => 'Radio voice actor', 'core' => 'Works at WRVR broadcast station with fellow performers on radio dramas.'],
            ['origin_plugin' => 'Fallout4.esm', 'form_id' => '00036D72']
        ));
        self::assertFalse(MusicianResolver::matchesBiography(
            ['npc_name' => 'Rex Goodman', 'occupation' => 'Radio play host', 'core' => 'Performer and radio host who reads Shakespeare over the air.'],
            ['origin_plugin' => 'Fallout4.esm', 'form_id' => '0003F2E7']
        ));
    }

    public function testBioOccupationAndTagMatchingPositive(): void
    {
        self::assertTrue(MusicianResolver::matchesBiography(['core' => 'A smooth lounge singer at the Third Rail.']));
        self::assertTrue(MusicianResolver::matchesBiography(['skills' => 'Plays guitar around settlement campfires.']));
        self::assertTrue(MusicianResolver::matchesBiography(['metadata' => ['occupation' => 'Wasteland Musician']]));
        self::assertTrue(MusicianResolver::matchesBiography(['worldknowledge_tags' => 'goodneighbor, singer, commonwealth']));
        // Internal mod-compatibility tag token works for modded Fallout 4 NPCs.
        self::assertTrue(MusicianResolver::matchesBiography(['tags' => 'settler, bard']));
    }

    public function testFullOptionBEligibilityMatrix(): void
    {
        $piperId = ['origin_plugin' => 'Fallout4.esm', 'form_id' => '00002F1F'];
        $piperBio = ['npc_name' => 'Piper Wright', 'occupation' => 'Investigative journalist', 'core' => 'Editor of Publick Occurrences.'];
        $magnoliaId = ['origin_plugin' => 'Fallout4.esm', 'form_id' => '0002268A'];

        // MUSIC_RESTRICT = true (default): Magnolia sings even with client role 'other', Piper does not.
        self::assertTrue(MusicianResolver::canPerform($this->config, 'other', null, null, $magnoliaId));
        self::assertFalse(MusicianResolver::canPerform($this->config, 'other', null, null, $piperId, $piperBio));
        self::assertTrue(MusicianResolver::canPerform($this->config, 'musician', null, null, $piperId, $piperBio));

        // Profile/NPC overrides: allow permits Piper, deny silences Magnolia; NPC overrides Profile.
        self::assertTrue(MusicianResolver::canPerform($this->config, 'other', ['MUSIC_PERFORMER' => 'allow'], null, $piperId, $piperBio));
        self::assertFalse(MusicianResolver::canPerform($this->config, 'other', ['MUSIC_PERFORMER' => 'allow'], ['MUSIC_PERFORMER' => 'deny'], $magnoliaId));
        self::assertTrue(MusicianResolver::canPerform($this->config, 'other', ['MUSIC_PERFORMER' => 'deny'], ['MUSIC_PERFORMER' => 'allow'], $piperId, $piperBio));

        // MUSIC_RESTRICT = false: any physically safe NPC may sing under auto, unless explicitly denied.
        $this->config->setEditable('MUSIC_RESTRICT', false);
        self::assertTrue(MusicianResolver::canPerform($this->config, 'other', null, null, $piperId, $piperBio));
        self::assertFalse(MusicianResolver::canPerform($this->config, 'other', null, ['MUSIC_PERFORMER' => 'deny'], $piperId, $piperBio));

        // Hard client physical safety invariant: absent/invalid client role ALWAYS refuses, even with allow + restrict=false!
        self::assertFalse(MusicianResolver::canPerform($this->config, null, ['MUSIC_PERFORMER' => 'allow'], ['MUSIC_PERFORMER' => 'allow'], $magnoliaId));
        self::assertFalse(MusicianResolver::canPerform($this->config, 'unsafe', ['MUSIC_PERFORMER' => 'allow'], null, $magnoliaId));

        // MUSIC_CONNECTOR_ID = 0 ALWAYS refuses.
        $this->config->setEditable('MUSIC_CONNECTOR_ID', 0);
        self::assertFalse(MusicianResolver::canPerform($this->config, 'musician', ['MUSIC_PERFORMER' => 'allow'], null, $magnoliaId));
    }
}
