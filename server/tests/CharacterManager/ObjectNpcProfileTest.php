<?php

declare(strict_types=1);

namespace Synth\Tests\CharacterManager;

require_once dirname(__DIR__) . '/Fixtures/DatabaseTestCase.php';
require_once dirname(__DIR__, 2) . '/managers/ListenerManager/Native/synth_ingress.php';

use DatabaseTestCase;
use Doctrine\DBAL\DriverManager;
use InvalidArgumentException;
use Synth\Core\DbManager\Dao\NarratorDefinitionDao;
use Synth\Core\DbManager\Dao\NarratorDefinitionRevisionDao;
use Synth\Core\DbManager\Dao\NpcActorDao;
use Synth\Core\DbManager\Dao\NpcDao;
use Synth\Core\DbManager\Database;
use Synth\Core\DbManager\Editor\EditError;
use Synth\Core\DbManager\Editor\EntityEditor;
use Synth\Core\Entities\System\NpcBiographyGeneration;
use Synth\Managers\CharacterManager\BiographyGenerator;
use Synth\Managers\Narrator\PrivateNarratorLibrary;
use Synth\Managers\NpcRegistration\ObjectNpcWire;
use Synth\Workers\BiographyAutofill\BiographyAutofillWorker;
use Synth\Workers\WorkerLimits;

final class ObjectNpcProfileTest extends DatabaseTestCase
{
    public function setUp(): void
    {
        parent::setUp();
        $db = new class extends \sql {
            public function withManagementTransaction(callable $work): mixed
            {
                if (!$this->isTransactionIdle()) {
                    throw new \RuntimeException('Management transaction requires an idle session.');
                }
                $this->execQuery('BEGIN');
                try {
                    $result = $work();
                    $this->execQuery('COMMIT');

                    return $result;
                } catch (\Throwable $error) {
                    if (!$this->isTransactionIdle()) {
                        $this->execQuery('ROLLBACK');
                    }
                    throw $error;
                }
            }
        };
        \Synth\Bootstrap::set('db', $db);
        Database::reset();
        Database::boot($db);
    }

    public function tearDown(): void
    {
        Database::reset();
        \Synth\Managers\ConfigManager\ConfigManager::reset();
        parent::tearDown();
    }

    private function seedSession(object $db, string $sessionId, string $playthroughId, int $generation = 2): void
    {
        $caps = json_encode(['dialogue.text', 'npc.object.v1'], JSON_THROW_ON_ERROR);
        $db->execQuery(
            "INSERT INTO public.core_runtime_session
                (session_id, playthrough_id, game, runtime_variant, client_version, runtime_version,
                 active_generation, capabilities, state)
             VALUES ($1, $2, 'fo4', 'flat', '0.1.0', '1.11.240', $3, CAST($4 AS jsonb), 'active')
             ON CONFLICT (session_id) DO UPDATE SET
                playthrough_id = EXCLUDED.playthrough_id,
                active_generation = EXCLUDED.active_generation,
                capabilities = EXCLUDED.capabilities,
                state = 'active'",
            [$sessionId, $playthroughId, $generation, $caps]
        );
    }

    /** @param array<string, mixed> $extra */
    private function registerItemNpc(
        object $db,
        string $playthrough,
        string $formId,
        string $baseId,
        string $name,
        string $bio = 'A rusted pre-war relic with a sharp tongue.',
        array $extra = []
    ): int {
        $sessionId = 'sess-' . bin2hex(random_bytes(4));
        $this->seedSession($db, $sessionId, $playthrough);
        $payload = ObjectNpcWire::validatePayload(array_merge([
            'kind' => 'object',
            'action' => 'register',
            'playthrough_id' => $playthrough,
            'actor' => [
                'form_id' => $formId,
                'origin_plugin' => 'Fallout4.esm',
                'playthrough_id' => $playthrough,
                'display_name' => $name,
            ],
            'binding' => [
                'ref_plugin' => 'Fallout4.esm',
                'ref_id' => $formId,
                'base_plugin' => 'Fallout4.esm',
                'base_id' => $baseId,
            ],
            'bio' => $bio,
        ], $extra));
        $event = [
            'schema' => 'synth.event.v2',
            'protocol_version' => 2,
            'session_id' => $sessionId,
            'generation' => 2,
            'game' => 'fo4',
            'runtime_variant' => 'flat',
            'capabilities' => ['dialogue.text', 'npc.object.v1'],
            'type' => 'npc_add',
            'payload' => $payload,
        ];
        [$status, $details] = ObjectNpcWire::handle($db, $event);
        self::assertSame(ObjectNpcWire::REGISTERED, $status);

        return (int) $details[0]['character_id'];
    }

    private function editorConnection(): \Doctrine\DBAL\Connection
    {
        $settings = \synthTestDatabaseSettings();

        return DriverManager::getConnection([
            'driver' => 'pgsql',
            'host' => $settings['host'],
            'port' => (int) $settings['port'],
            'dbname' => $settings['dbname'],
            'user' => $settings['user'],
            'password' => $settings['password'],
        ]);
    }

    public function testRegisterObjectNpcSetsLockBglPendingBaseClassAndRemovesBoilerplate(): void
    {
        $db = \Synth\Bootstrap::db();
        $playthrough = 'pt-obj-' . bin2hex(random_bytes(4));

        $fanId = $this->registerItemNpc(
            $db,
            $playthrough,
            '0x0001A2B3',
            '0x0001F908',
            'Whirly',
            'A noisy desk fan rescued from Red Rocket.',
            ['base_name' => 'Desk Fan', 'voice_id' => 'maleboston']
        );
        $terminalId = $this->registerItemNpc(
            $db,
            $playthrough,
            '0x0001A2B4',
            '0x0004B662',
            'Vault-Tec Terminal 09',
            'An anxious wall terminal left running since 2077.',
            ['base_name' => 'Vault-Tec Terminal', 'private' => true, 'voice_id' => 'femaleboston']
        );

        $dao = NpcDao::current($db);
        self::assertTrue($dao->isObjectNpc($fanId));
        self::assertTrue($dao->isObjectNpc($terminalId));

        $fan = $dao->row($fanId);
        self::assertNotNull($fan);
        self::assertSame(1, (int) $fan['lock_profile']);
        self::assertSame(0, (int) $fan['dynamic_profile']);
        self::assertNull($fan['personality']);
        self::assertSame('A noisy desk fan rescued from Red Rocket.', $fan['npc_static_bio']);

        $meta = json_decode((string) $fan['metadata'], true, flags: JSON_THROW_ON_ERROR);
        self::assertTrue($meta['object_npc']);
        self::assertFalse($meta['private']);
        self::assertSame(NpcDao::OBJECT_PROFILE_PENDING, $meta[NpcDao::OBJECT_PROFILE]);
        self::assertFalse($meta['settings'][NpcDao::BACKGROUND_LIFE_SETTING]);

        $actor = NpcActorDao::current($db)->find('01a2b3', 'fallout4.esm');
        self::assertNotNull($actor);
        self::assertSame('Desk Fan', $actor->getActorClass());
        self::assertSame('fallout4.esm', $actor->getBasePlugin());
        self::assertSame('01f908', $actor->getBaseFormId());

        $termActor = NpcActorDao::current($db)->find('01a2b4', 'fallout4.esm');
        self::assertNotNull($termActor);
        self::assertSame('Vault-Tec Terminal', $termActor->getActorClass());
        self::assertTrue($dao->isPrivateObject($terminalId));
    }

    public function testObjectProfileAutofillRespectsPlayerAuthoredFieldsAndKeepsLock(): void
    {
        $db = \Synth\Bootstrap::db();
        $playthrough = 'pt-auto-' . bin2hex(random_bytes(4));
        $npcId = $this->registerItemNpc(
            $db,
            $playthrough,
            '0x0002B3C4',
            '0x00033445',
            'Sarge the Radio',
            'A pre-war tabletop radio tuned to old jazz.',
            ['base_name' => 'Ham Radio', 'voice_id' => 'malerough']
        );

        // Author core beforehand to confirm gap-only fill never overwrites player-authored text.
        $db->execQuery(
            "UPDATE public.core_npc SET core = $1 WHERE id = $2",
            ['A cranky pre-war radio that insists it still commands a squad.', $npcId]
        );

        // Ambient actor autofill is OFF, yet pending Item NPCs still process without a line threshold.
        \Synth\Bootstrap::set('BIOGRAPHY_AUTOFILL_ENABLED', false);

        $capturedMessages = [];
        $calls = 0;
        $generator = new BiographyGenerator(
            completion: static function (int $connectorId, array $messages) use (&$capturedMessages, &$calls): string {
                $calls++;
                $capturedMessages = $messages;

                return json_encode([
                    'short_description' => 'Should NOT overwrite authored core.',
                    'background' => 'Should NOT overwrite player bio.',
                    'personality' => 'Gruff, fiercely loyal to its listener, and stubbornly proud of its vacuum tubes.',
                    'occupation' => 'Morale broadcaster and wasteland lookout',
                    'speech_style' => 'Speaks in clipped wartime radio cadence with crackles of dry humor.',
                    'appearance' => 'A dented olive-drab steel radio chassis with a glowing amber dial and frayed cord.',
                    'goal' => 'Keep its owner alive and tuned in to every rumor across the Commonwealth.',
                ], JSON_THROW_ON_ERROR);
            },
            connectorId: 99
        );

        $worker = (new BiographyAutofillWorker())->withGenerator($generator);
        self::assertGreaterThanOrEqual(1, $worker->pendingUnits());

        $report = $worker->run(new WorkerLimits(maxUnits: 5, maxSeconds: 30));
        self::assertSame(1, $calls);
        self::assertSame(1, $report->unitsDone);
        self::assertSame(0, $worker->pendingUnits());

        // Verify prompt context includes Fallout 4 talking-object instructions, base class, form ref and existing text.
        self::assertCount(2, $capturedMessages);
        self::assertStringContainsString('Fallout 4', $capturedMessages[0]['content']);
        self::assertStringContainsString('sentient talking object', $capturedMessages[0]['content']);
        self::assertStringContainsString('Ham Radio (Fallout4.esm:0x00033445)', $capturedMessages[1]['content']);
        self::assertStringContainsString('A pre-war tabletop radio tuned to old jazz.', $capturedMessages[1]['content']);
        self::assertStringContainsString('A cranky pre-war radio that insists it still commands a squad.', $capturedMessages[1]['content']);

        // Verify player-authored fields were preserved, blank fields were filled, lock kept, and object_profile marked done.
        $row = NpcDao::current($db)->row($npcId);
        self::assertNotNull($row);
        self::assertSame(1, (int) $row['lock_profile']);
        self::assertSame('A cranky pre-war radio that insists it still commands a squad.', $row['core']);
        self::assertSame('A pre-war tabletop radio tuned to old jazz.', $row['npc_static_bio']);
        self::assertSame('Gruff, fiercely loyal to its listener, and stubbornly proud of its vacuum tubes.', $row['personality']);
        self::assertSame('Morale broadcaster and wasteland lookout', $row['occupation']);
        self::assertSame('Speaks in clipped wartime radio cadence with crackles of dry humor.', $row['speechstyle']);
        self::assertSame('A dented olive-drab steel radio chassis with a glowing amber dial and frayed cord.', $row['appearance']);
        self::assertSame('Keep its owner alive and tuned in to every rumor across the Commonwealth.', $row['goals']);

        $meta = json_decode((string) $row['metadata'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(NpcDao::OBJECT_PROFILE_DONE, $meta[NpcDao::OBJECT_PROFILE]);

        // Idempotency: a second generate() call refuses with HAS_BIOGRAPHY without calling the model again.
        self::assertSame(BiographyGenerator::HAS_BIOGRAPHY, $generator->generate($npcId));
        self::assertSame(1, $calls);
    }

    public function testAutofillWorkerRetiresObjectOnTerminalRefusal(): void
    {
        $db = \Synth\Bootstrap::db();
        $playthrough = 'pt-retire-' . bin2hex(random_bytes(4));
        $npcId = $this->registerItemNpc(
            $db,
            $playthrough,
            '0x0002C4D5',
            '0x00044556',
            'Already Complete Lamp',
            'Warm glowing lamp.',
            ['base_name' => 'Table Lamp']
        );

        // Fill all 7 object fields manually while metadata.object_profile is still 'pending'.
        $db->execQuery(
            "UPDATE public.core_npc
                SET core = 'Core', personality = 'Kind', occupation = 'Light source',
                    speechstyle = 'Soft', appearance = 'Brass', goals = 'Shine brightly'
              WHERE id = $1",
            [$npcId]
        );

        \Synth\Bootstrap::set('BIOGRAPHY_AUTOFILL_ENABLED', false);
        $calls = 0;
        $generator = new BiographyGenerator(
            completion: static function () use (&$calls): string {
                $calls++;

                return '{}';
            },
            connectorId: 99
        );
        $worker = (new BiographyAutofillWorker())->withGenerator($generator);
        self::assertCount(1, NpcBiographyGeneration::findPendingObjects(10));

        $worker->run(new WorkerLimits(maxUnits: 2, maxSeconds: 30));
        self::assertSame(0, $calls);
        self::assertSame([], NpcBiographyGeneration::findPendingObjects(10));

        $row = NpcDao::current($db)->row($npcId);
        $meta = json_decode((string) $row['metadata'], true, flags: JSON_THROW_ON_ERROR);
        self::assertArrayNotHasKey(NpcDao::OBJECT_PROFILE, $meta);
    }

    public function testEntityEditorListsFiltersAndExposesItemNpcMetadata(): void
    {
        $db = \Synth\Bootstrap::db();
        $playthrough = 'pt-edit-' . bin2hex(random_bytes(4));
        $publicId = $this->registerItemNpc($db, $playthrough, '0x0003A101', '0x00051101', 'Public Toaster', 'Cheerful chrome toaster.');
        $privateId = $this->registerItemNpc($db, $playthrough, '0x0003A102', '0x00051102', 'Secret Holotape', 'Whispering tape.', ['private' => true]);

        $conn = $this->editorConnection();
        try {
            $editor = new EntityEditor($conn);
            $ordinary = $editor->create('npc', ['npc_name' => 'Ordinary Caravan Guard']);
            $ordinaryId = (int) $ordinary['id'];

            self::assertFalse($editor->read('npc', [(string) $ordinaryId])['is_item_npc']);
            self::assertFalse($editor->read('npc', [(string) $ordinaryId])['private_object']);

            $pubRead = $editor->read('npc', [(string) $publicId]);
            self::assertTrue($pubRead['is_item_npc']);
            self::assertFalse($pubRead['private_object']);

            $privRead = $editor->read('npc', [(string) $privateId]);
            self::assertTrue($privRead['is_item_npc']);
            self::assertTrue($privRead['private_object']);

            $filtered = $editor->list('npc', ['npc_object' => '1', 'limit' => '100']);
            $ids = array_column($filtered['items'], 'id');
            self::assertContains($publicId, $ids);
            self::assertContains($privateId, $ids);
            self::assertNotContains($ordinaryId, $ids);

            foreach ($filtered['items'] as $item) {
                self::assertTrue($item['is_item_npc']);
                if ((int) $item['id'] === $privateId) {
                    self::assertTrue($item['private_object']);
                }
            }

            $this->expectException(EditError::class);
            $editor->list('npc', ['npc_object' => '2']);
        } finally {
            $conn->close();
        }
    }

    public function testPrivateNarratorLibraryRetiresNewTalkingObjectCreationAndImport(): void
    {
        // Creating a new scope='object' talking object is refused.
        try {
            PrivateNarratorLibrary::save(null, [
                'name' => 'Retired Radio',
                'scope' => 'object',
                'object_hint' => 'Ham radio',
                'personality' => 'Static voice',
                'background' => '',
                'style' => '',
                'voice' => '',
                'profile_id' => null,
            ]);
            self::fail('Expected InvalidArgumentException when creating a legacy talking object.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('Item NPCs', $e->getMessage());
        }

        // Importing a scope='object' talking object is also refused.
        try {
            PrivateNarratorLibrary::import([
                'format' => PrivateNarratorLibrary::IMPORT_FORMAT,
                'version' => 1,
                'narrators' => [[
                    'name' => 'Imported Terminal',
                    'scope' => 'object',
                    'object_hint' => 'Wall terminal',
                    'personality' => 'Dry logs',
                    'background' => '',
                    'style' => '',
                    'voice' => '',
                    'profile' => null,
                ]],
            ]);
            self::fail('Expected InvalidArgumentException when importing a legacy talking object.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('Item NPCs', $e->getMessage());
        }

        // Normal private narrators still save cleanly.
        [$narratorId, $revId] = PrivateNarratorLibrary::save(null, [
            'name' => 'Commonwealth Chronicler',
            'scope' => 'narrator',
            'personality' => 'Observant and dry.',
            'background' => 'Watched the wasteland from afar.',
            'style' => 'Concise.',
            'voice' => '',
            'profile_id' => null,
        ]);
        self::assertStringStartsWith('nd-', $narratorId);
        self::assertGreaterThan(0, $revId);

        // Pre-existing legacy scope='object' records remain readable and retirable for clean migration.
        $db = \Synth\Bootstrap::db();
        $legacyId = 'nd-' . bin2hex(random_bytes(16));
        NarratorDefinitionDao::current($db)->insertDefinition($legacyId, 'object', 'Old intercom');
        $legacyRev = NarratorDefinitionRevisionDao::current($db)->insertRevision(
            $legacyId,
            null,
            'Legacy Intercom',
            'Crackling voice',
            '',
            '',
            '',
            null,
            null,
            null
        );
        $read = PrivateNarratorLibrary::read();
        $found = array_values(array_filter(
            $read['narrators'],
            static fn (array $row): bool => $row['definition_id'] === $legacyId
        ));
        self::assertCount(1, $found);
        self::assertSame('object', $found[0]['scope']);

        PrivateNarratorLibrary::retire($legacyId, $legacyRev);
        $after = PrivateNarratorLibrary::read();
        $stillLive = array_values(array_filter(
            $after['narrators'],
            static fn (array $row): bool => $row['definition_id'] === $legacyId
        ));
        self::assertCount(0, $stillLive);
    }

    public function testObjectProfileCliHelpAndDryRun(): void
    {
        $db = \Synth\Bootstrap::db();
        $playthrough = 'pt-cli-' . bin2hex(random_bytes(4));
        $itemId = $this->registerItemNpc(
            $db,
            $playthrough,
            '0x0004B201',
            '0x00062201',
            'CLI Nuka Bottle',
            'Empty glowing bottle.',
            ['base_name' => 'Nuka-Cola Quantum']
        );

        $conn = $this->editorConnection();
        try {
            $ordinaryId = (int) (new EntityEditor($conn))->create('npc', ['npc_name' => 'CLI Ordinary Settler'])['id'];
        } finally {
            $conn->close();
        }

        $script = dirname(__DIR__, 2) . '/bin/object-profile.php';
        $env = \synthTestDatabaseEnvironment();

        // 1. --help exits 0 with usage.
        [$codeHelp, $outHelp, $errHelp] = $this->runCli([PHP_BINARY, $script, '--help'], $env);
        self::assertSame(0, $codeHelp, $errHelp);
        self::assertStringContainsString('Usage: php bin/object-profile.php', $outHelp);

        // 2. --dry-run on an Item NPC exits 0 with JSON summary and makes no DB write.
        [$codeDry, $outDry, $errDry] = $this->runCli([PHP_BINARY, $script, '--dry-run', (string) $itemId, 'Glowing Quantum Bottle'], $env);
        self::assertSame(0, $codeDry, $errDry);
        $decoded = json_decode(trim($outDry), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($itemId, $decoded['npc_id']);
        self::assertSame('CLI Nuka Bottle', $decoded['name']);
        self::assertFalse($decoded['object_complete']);
        self::assertSame('Glowing Quantum Bottle', $decoded['base_label']);
        self::assertContains('personality', $decoded['missing_fields']);
        self::assertContains('appearance', $decoded['missing_fields']);
        self::assertContains('goals', $decoded['missing_fields']);
        self::assertNotContains('npc_static_bio', $decoded['missing_fields']);

        // Confirm DB remained pending after dry-run.
        $after = NpcDao::current($db)->row($itemId);
        $meta = json_decode((string) $after['metadata'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(NpcDao::OBJECT_PROFILE_PENDING, $meta[NpcDao::OBJECT_PROFILE]);

        // 3. --dry-run on an ordinary non-Item NPC exits 1.
        [$codeNonItem, , $errNonItem] = $this->runCli([PHP_BINARY, $script, '--dry-run', (string) $ordinaryId], $env);
        self::assertSame(1, $codeNonItem);
        self::assertStringContainsString('No Item NPC', $errNonItem);
    }

    /**
     * @param list<string> $command
     * @param array<string, string> $env
     * @return array{0: int, 1: string, 2: string}
     */
    private function runCli(array $command, array $env): array
    {
        $proc = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 2), $env);
        self::assertIsResource($proc);
        $stdout = stream_get_contents($pipes[1]) ?: '';
        $stderr = stream_get_contents($pipes[2]) ?: '';
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);

        return [$code, $stdout, $stderr];
    }
}
