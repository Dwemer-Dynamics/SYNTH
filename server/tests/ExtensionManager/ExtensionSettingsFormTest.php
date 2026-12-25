<?php

declare(strict_types=1);

namespace Synth\Tests\ExtensionManager;

use PHPUnit\Framework\TestCase;
use Synth\Managers\ExtensionManager\ExtensionContext;
use Synth\Managers\ExtensionManager\ExtensionInterface;
use Synth\Managers\ExtensionManager\ExtensionManager;
use Synth\Managers\ExtensionManager\ExtensionRegistrar;
use Synth\Managers\ExtensionManager\ExtensionSettings;
use Synth\Managers\ExtensionManager\ExtensionStore;
use Synth\Managers\ExtensionManager\Hooks;
use Synth\Managers\ExtensionManager\ManifestValidator;
use Synth\Managers\ExtensionManager\SettingsInvalidException;
use Synth\Managers\Notification\NotifyHint;

final class ExtensionSettingsFormTest extends TestCase
{
    private string $tmpDir = '';

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/synth_ext_settings_' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir . '/extensions', 0775, true);
        mkdir($this->tmpDir . '/conf', 0775, true);
    }

    protected function tearDown(): void
    {
        if ($this->tmpDir !== '' && is_dir($this->tmpDir)) {
            $this->removeTree($this->tmpDir);
        }
    }

    private function removeTree(string $path): void
    {
        $items = scandir($path);
        if (!is_array($items)) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $full = $path . DIRECTORY_SEPARATOR . $item;
            if (is_dir($full) && !is_link($full)) {
                $this->removeTree($full);
            } else {
                @unlink($full);
            }
        }
        @rmdir($path);
    }

    /** @return array<string, array<string, mixed>> */
    private function allTwelveDeclarations(): array
    {
        return [
            'greeting' => [
                'type' => 'string',
                'default' => 'Hello',
                'label' => 'Greeting Text',
                'description' => 'Short opening line.',
                'max_length' => 20,
            ],
            'prompt_block' => [
                'type' => 'text',
                'default' => '',
                'label' => 'Prompt Block',
                'group' => 'Advanced',
                'ingame' => false,
                'max_length' => 200,
            ],
            'cooldown_hours' => [
                'type' => 'integer',
                'default' => 6,
                'label' => 'Cooldown Hours',
                'min' => 1,
                'max' => 48,
                'step' => 2,
                'renamed_from' => ['old_cooldown'],
            ],
            'weight' => [
                'type' => 'number',
                'default' => 0.5,
                'label' => 'Reply Weight',
                'min' => 0.0,
                'max' => 2.5,
                'step' => 0.25,
            ],
            'enabled_feature' => [
                'type' => 'boolean',
                'default' => true,
                'label' => 'Enable Feature',
            ],
            'mode' => [
                'type' => 'enum',
                'default' => 'balanced',
                'label' => 'Mode',
                'options' => ['quiet', 'balanced', 'loud'],
                'option_labels' => ['quiet' => 'Quiet Mode', 'loud' => 'Loud Mode'],
                'visible_if' => ['setting' => 'enabled_feature', 'equals' => true],
            ],
            'llm' => ['type' => 'llm_connector', 'default' => 0, 'label' => 'LLM Connector', 'group' => 'Connectors'],
            'decision' => ['type' => 'decision_connector', 'default' => 0, 'label' => 'Decision Connector', 'group' => 'Connectors'],
            'tts' => ['type' => 'tts_connector', 'default' => 0, 'label' => 'TTS Connector', 'group' => 'Connectors'],
            'stt' => ['type' => 'stt_connector', 'default' => 0, 'label' => 'STT Connector', 'group' => 'Connectors'],
            'vision' => ['type' => 'vision_connector', 'default' => 0, 'label' => 'Vision Connector', 'group' => 'Connectors'],
            'api_token' => [
                'type' => 'secret',
                'default' => '',
                'label' => 'API Token',
                'group' => 'Credentials',
                'max_length' => 64,
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function baseManifest(string $id, array $extra = []): array
    {
        return array_merge([
            'id' => $id,
            'name' => 'Demo Extension',
            'version' => '1.0.0',
            'api' => '^1.4',
            'entry' => 'Synth\\Extensions\\Demo\\DemoExtension',
            'autoload' => ['psr-4' => ['Synth\\Extensions\\Demo\\' => 'src/']],
        ], $extra);
    }

    public function testAllTwelveTypesValidateFitAndFormLayout(): void
    {
        $declarations = $this->allTwelveDeclarations();
        $manifest = $this->baseManifest('demo', ['settings' => $declarations]);
        self::assertSame([], ManifestValidator::validate($manifest, 'demo'));

        // All 5 connector kinds reported in order.
        self::assertSame(['llm', 'decision', 'tts', 'stt', 'vision'], ExtensionSettings::connectorKinds($declarations));

        // Validation accepts valid values across all 12 types.
        $patch = [
            'greeting' => 'Hi there',
            'prompt_block' => 'Long note',
            'cooldown_hours' => 12,
            'weight' => 1.75,
            'enabled_feature' => false,
            'mode' => 'loud',
            'llm' => 4,
            'decision' => 0,
            'tts' => 2,
            'stt' => 1,
            'vision' => 3,
            'api_token' => 'super-secret-value',
        ];
        self::assertSame([], ExtensionSettings::validate($declarations, $patch));

        [$saved, $changed] = ExtensionSettings::apply($declarations, [], $patch);
        self::assertSame(
            ['greeting', 'prompt_block', 'cooldown_hours', 'weight', 'enabled_feature', 'mode', 'llm', 'tts', 'stt', 'vision', 'api_token'],
            $changed
        );

        // Web form includes Advanced (ingame: false) and masks secret.
        $webSections = ExtensionSettings::form($declarations, $saved, false);
        self::assertSame(['General', 'Advanced', 'Connectors', 'Credentials'], array_column($webSections, 'title'));
        $credSection = $webSections[3];
        self::assertSame('api_token', $credSection['settings'][0]['key']);
        self::assertNull($credSection['settings'][0]['value']);
        self::assertTrue($credSection['settings'][0]['is_set']);
        self::assertSame(64, $credSection['settings'][0]['max_length']);

        // Game form omits Advanced completely because its only setting has ingame: false.
        $gameSections = ExtensionSettings::form($declarations, $saved, true);
        self::assertSame(['General', 'Connectors', 'Credentials'], array_column($gameSections, 'title'));

        // Enum option_labels resolve declared labels and fall back to option value.
        $generalByKey = array_column($webSections[0]['settings'], null, 'key');
        self::assertSame(
            [
                ['value' => 'quiet', 'label' => 'Quiet Mode'],
                ['value' => 'balanced', 'label' => 'balanced'],
                ['value' => 'loud', 'label' => 'Loud Mode'],
            ],
            $generalByKey['mode']['options']
        );
        self::assertSame(['setting' => 'enabled_feature', 'equals' => true], $generalByKey['mode']['visible_if']);
        self::assertSame(1, $generalByKey['cooldown_hours']['min']);
        self::assertSame(48, $generalByKey['cooldown_hours']['max']);
        self::assertSame(2, $generalByKey['cooldown_hours']['step']);
        self::assertSame(20, $generalByKey['greeting']['max_length']);
        self::assertSame('llm', $webSections[2]['settings'][0]['connector_kind']);

        // Null resets to default and clears secret.
        [$afterReset, $resetChanged] = ExtensionSettings::apply($declarations, $saved, [
            'greeting' => null,
            'api_token' => null,
        ]);
        self::assertSame(['greeting', 'api_token'], $resetChanged);
        $afterWeb = ExtensionSettings::form($declarations, $afterReset, false);
        self::assertSame('Hello', $afterWeb[0]['settings'][0]['value']);
        self::assertNull($afterWeb[3]['settings'][0]['value']);
        self::assertFalse($afterWeb[3]['settings'][0]['is_set']);
    }

    public function testValidationReportsPerFieldProblemsForAllConstraints(): void
    {
        $declarations = $this->allTwelveDeclarations();
        $errors = ExtensionSettings::validate($declarations, [
            'greeting' => str_repeat('a', 21),
            'cooldown_hours' => 99,
            'weight' => -0.1,
            'enabled_feature' => 'yes',
            'mode' => 'invalid_choice',
            'llm' => -1,
            'api_token' => 12345,
            'no_such_key' => true,
        ]);

        self::assertSame('Must be at most 20 characters.', $errors['greeting']);
        self::assertSame('Must be a whole number from 1 to 48.', $errors['cooldown_hours']);
        self::assertSame('Must be a number from 0 to 2.5.', $errors['weight']);
        self::assertSame('Must be true or false.', $errors['enabled_feature']);
        self::assertSame('Must be one of: quiet, balanced, loud.', $errors['mode']);
        self::assertSame('Must be a connector ID, or 0 for the global default.', $errors['llm']);
        self::assertSame('Must be text.', $errors['api_token']);
        self::assertSame('This plugin has no setting with this name.', $errors['no_such_key']);
    }

    public function testRenamedFromMigrationAndContextResolution(): void
    {
        $declarations = $this->allTwelveDeclarations();
        $saved = ['old_cooldown' => 24, 'stale_key' => 'drop-me'];

        // Effective value reads renamed_from before migration runs.
        $effective = ExtensionSettings::effective($declarations, $saved);
        self::assertSame(24, $effective['cooldown_hours']);

        // ExtensionContext::setting() resolves via ExtensionSettings::effective().
        $context = new ExtensionContext('demo', $declarations, $saved, new ExtensionStore($this->tmpDir . '/store.json'));
        self::assertSame(24, $context->setting('cooldown_hours'));
        self::assertNull($context->setting('undeclared'));

        // migrate() moves renamed_from once and drops undeclared keys.
        [$migrated, $moves] = ExtensionSettings::migrate($declarations, $saved);
        self::assertSame(['cooldown_hours' => 24], $migrated);
        self::assertSame([['old_cooldown', 'cooldown_hours']], $moves);

        // If new key already has a value, old key is dropped without overwriting.
        [$migrated2, $moves2] = ExtensionSettings::migrate($declarations, ['cooldown_hours' => 10, 'old_cooldown' => 24]);
        self::assertSame(['cooldown_hours' => 10], $migrated2);
        self::assertSame([], $moves2);
    }

    public function testManifestValidatorRejectsInvalidVisibleIfRenamedFromAndPaths(): void
    {
        // Chained visible_if, self visible_if, ingame inconsistency, invalid target type.
        $badVisible = $this->baseManifest('demo', [
            'settings' => [
                'flag' => ['type' => 'boolean', 'default' => true, 'ingame' => false],
                'mid' => ['type' => 'enum', 'default' => 'a', 'options' => ['a', 'b'], 'ingame' => false, 'visible_if' => ['setting' => 'flag', 'equals' => true]],
                'chained' => ['type' => 'string', 'default' => '', 'ingame' => false, 'visible_if' => ['setting' => 'mid', 'equals' => 'a']],
                'ingame_bad' => ['type' => 'string', 'default' => '', 'ingame' => true, 'visible_if' => ['setting' => 'flag', 'equals' => true]],
                'self_ref' => ['type' => 'boolean', 'default' => false, 'visible_if' => ['setting' => 'self_ref', 'equals' => true]],
                'num' => ['type' => 'integer', 'default' => 1],
                'bad_target' => ['type' => 'string', 'default' => '', 'visible_if' => ['setting' => 'num', 'equals' => 1]],
            ],
        ]);
        $errors = ManifestValidator::validate($badVisible, 'demo');
        self::assertNotEmpty($errors);
        $joined = implode("\n", $errors);
        self::assertStringContainsString('chained', $joined);
        self::assertStringContainsString('ingame_bad', $joined);
        self::assertStringContainsString('self_ref', $joined);
        self::assertStringContainsString('bad_target', $joined);

        // renamed_from collisions and referencing declared name.
        $badRename = $this->baseManifest('demo', [
            'settings' => [
                'a' => ['type' => 'string', 'default' => '', 'renamed_from' => ['shared_old']],
                'b' => ['type' => 'string', 'default' => '', 'renamed_from' => ['shared_old']],
                'c' => ['type' => 'string', 'default' => '', 'renamed_from' => ['a']],
            ],
        ]);
        $renameErrors = ManifestValidator::validate($badRename, 'demo');
        self::assertCount(2, $renameErrors);

        // Secret with non-empty default refused.
        $badSecret = $this->baseManifest('demo', [
            'settings' => ['tok' => ['type' => 'secret', 'default' => 'leaked']],
        ]);
        self::assertNotEmpty(ManifestValidator::validate($badSecret, 'demo'));

        // ingame_page path traversal & realpath confinement.
        $extDir = $this->tmpDir . '/extensions/demo';
        mkdir($extDir . '/ingame', 0775, true);
        file_put_contents($extDir . '/ingame/index.html', '<html></html>');
        file_put_contents($extDir . '/outside.html', '<html></html>');

        self::assertSame([], ManifestValidator::validate($this->baseManifest('demo', ['ingame_page' => 'ingame/index.html']), 'demo', $extDir));
        self::assertNotEmpty(ManifestValidator::validate($this->baseManifest('demo', ['ingame_page' => 'ingame/../outside.html']), 'demo', $extDir));
        self::assertNotEmpty(ManifestValidator::validate($this->baseManifest('demo', ['ingame_page' => 'ingame/missing.html']), 'demo', $extDir));
        self::assertNotEmpty(ManifestValidator::validate($this->baseManifest('demo', ['ingame_page' => 'outside.html']), 'demo', $extDir));

        // Backwards compatibility with ^1.0..^1.3 manifests.
        foreach (['^1.0', '^1.1', '^1.2', '^1.3', '^1.4'] as $api) {
            self::assertSame([], ManifestValidator::validate($this->baseManifest('demo', ['api' => $api]), 'demo'));
        }
        self::assertNotEmpty(ManifestValidator::validate($this->baseManifest('demo', ['api' => '^1.5']), 'demo'));
    }

    public function testLabelWarningsDetectsLowercaseWordsAndTalkAwarenessIsClean(): void
    {
        $warnings = ExtensionSettings::labelWarnings([
            'ok' => ['type' => 'boolean', 'default' => true, 'label' => 'Say When First Talk', 'group' => 'General'],
            'bad' => [
                'type' => 'enum',
                'default' => 'a',
                'options' => ['a'],
                'label' => 'Say when first talk',
                'group' => 'my group',
                'option_labels' => ['a' => 'first option'],
            ],
        ]);
        self::assertCount(3, $warnings);
        self::assertStringContainsString('Say When First Talk', $warnings[0]);
        self::assertStringContainsString('My Group', $warnings[1]);
        self::assertStringContainsString('First Option', $warnings[2]);

        $talkJson = (string) file_get_contents(dirname(__DIR__, 2) . '/extensions/talk-awareness/extension.json');
        $talkManifest = json_decode($talkJson, true, 32, JSON_THROW_ON_ERROR);
        self::assertSame([], ManifestValidator::validate($talkManifest, 'talk-awareness'));
        self::assertSame([], ExtensionSettings::labelWarnings($talkManifest['settings']));
    }

    public function testSaveSettingsAtomicOwnerOnlyHookSecretStrippingSyncAndWakeHint(): void
    {
        // Create two extensions: alpha (owner with secret + non-secret) and beta (observer who must NOT receive alpha's hook).
        $alphaDir = $this->tmpDir . '/extensions/alpha-ext';
        $betaDir = $this->tmpDir . '/extensions/beta-ext';
        mkdir($alphaDir . '/src', 0775, true);
        mkdir($betaDir . '/src', 0775, true);

        $alphaLog = $this->tmpDir . '/alpha_events.json';
        $betaLog = $this->tmpDir . '/beta_events.json';

        $alphaClass = 'AlphaExt' . bin2hex(random_bytes(4));
        $betaClass = 'BetaExt' . bin2hex(random_bytes(4));

        file_put_contents($alphaDir . '/extension.json', json_encode([
            'id' => 'alpha-ext',
            'name' => 'Alpha Extension',
            'version' => '1.0.0',
            'api' => '^1.4',
            'entry' => "Synth\\Extensions\\{$alphaClass}\\Plugin",
            'autoload' => ['psr-4' => ["Synth\\Extensions\\{$alphaClass}\\" => 'src/']],
            'hooks' => [Hooks::PLUGIN_SETTINGS_CHANGED],
            'settings' => [
                'retries' => ['type' => 'integer', 'default' => 2, 'min' => 1, 'max' => 5, 'label' => 'Retries'],
                'api_secret' => ['type' => 'secret', 'default' => '', 'label' => 'API Secret'],
            ],
        ], JSON_PRETTY_PRINT));
        file_put_contents($alphaDir . '/src/Plugin.php', <<<PHP
<?php
declare(strict_types=1);
namespace Synth\Extensions\\{$alphaClass};
use Synth\Managers\ExtensionManager\ExtensionInterface;
use Synth\Managers\ExtensionManager\ExtensionRegistrar;
use Synth\Managers\ExtensionManager\Hooks;
final class Plugin implements ExtensionInterface {
    public function register(ExtensionRegistrar \$registrar): void {
        \$ctx = \$registrar->context();
        \$registrar->on(Hooks::PLUGIN_SETTINGS_CHANGED, static function (array \$payload) use (\$ctx): void {
            \$payload['live_retries'] = \$ctx->setting('retries');
            \$payload['live_secret_set'] = \$ctx->setting('api_secret') !== '';
            file_put_contents('{$alphaLog}', json_encode(\$payload));
        });
    }
}
PHP);

        file_put_contents($betaDir . '/extension.json', json_encode([
            'id' => 'beta-ext',
            'name' => 'Beta Extension',
            'version' => '1.0.0',
            'api' => '^1.4',
            'entry' => "Synth\\Extensions\\{$betaClass}\\Plugin",
            'autoload' => ['psr-4' => ["Synth\\Extensions\\{$betaClass}\\" => 'src/']],
            'hooks' => [Hooks::PLUGIN_SETTINGS_CHANGED],
            'settings' => ['note' => ['type' => 'string', 'default' => 'hi']],
        ], JSON_PRETTY_PRINT));
        file_put_contents($betaDir . '/src/Plugin.php', <<<PHP
<?php
declare(strict_types=1);
namespace Synth\Extensions\\{$betaClass};
use Synth\Managers\ExtensionManager\ExtensionInterface;
use Synth\Managers\ExtensionManager\ExtensionRegistrar;
use Synth\Managers\ExtensionManager\Hooks;
final class Plugin implements ExtensionInterface {
    public function register(ExtensionRegistrar \$registrar): void {
        \$registrar->on(Hooks::PLUGIN_SETTINGS_CHANGED, static function (array \$payload): void {
            file_put_contents('{$betaLog}', json_encode(\$payload));
        });
    }
}
PHP);

        $wakes = [];
        $manager = new ExtensionManager($this->tmpDir, wakePublisher: static function (string $topic) use (&$wakes): bool {
            $wakes[] = $topic;
            return true;
        });
        $manager->enable('alpha-ext');
        $manager->enable('beta-ext');
        self::assertSame(['extensions.settings_changed', 'extensions.settings_changed'], $wakes);
        $wakes = [];

        // Atomic failure: valid retries + invalid secret type -> throws SettingsInvalidException and saves NOTHING.
        try {
            $manager->saveSettings('alpha-ext', ['retries' => 4, 'api_secret' => 999]);
            self::fail('Expected SettingsInvalidException');
        } catch (SettingsInvalidException $ex) {
            self::assertSame(['api_secret' => 'Must be text.'], $ex->fields);
        }
        self::assertSame(2, $manager->settingsForm('alpha-ext')['sections'][0]['settings'][0]['value']);
        self::assertSame([], $wakes);
        self::assertFileDoesNotExist($alphaLog);

        // Valid save updates both retries and secret, emits owner-only hook with secret stripped from old/new, and wakes.
        $changed = $manager->saveSettings('alpha-ext', ['retries' => 5, 'api_secret' => 'top-secret-token']);
        self::assertSame(['retries', 'api_secret'], $changed);
        self::assertSame(['extensions.settings_changed'], $wakes);
        self::assertFileExists($alphaLog);
        self::assertFileDoesNotExist($betaLog);

        $event = json_decode((string) file_get_contents($alphaLog), true, 32, JSON_THROW_ON_ERROR);
        self::assertSame(['retries', 'api_secret'], $event['changed']);
        self::assertSame(['retries' => 2], $event['old']);
        self::assertSame(['retries' => 5], $event['new']);
        self::assertArrayNotHasKey('api_secret', $event['old']);
        self::assertArrayNotHasKey('api_secret', $event['new']);
        self::assertSame(5, $event['live_retries']);
        self::assertTrue($event['live_secret_set']);

        // syncSnapshot() omits secret keys completely while including non-secret effective settings.
        $snapshot = $manager->syncSnapshot();
        self::assertSame(['retries' => 5], $snapshot['settings']['alpha-ext']);
        self::assertArrayNotHasKey('api_secret', $snapshot['settings']['alpha-ext']);
        self::assertTrue($snapshot['status']['alpha-ext']['enabled']);
        self::assertSame('enabled', $snapshot['status']['alpha-ext']['state']);

        // Disabled extension does NOT receive plugin.settings.changed on save.
        @unlink($alphaLog);
        $manager->disable('alpha-ext');
        $changedWhileDisabled = $manager->saveSettings('alpha-ext', ['retries' => 3]);
        self::assertSame(['retries'], $changedWhileDisabled);
        self::assertFileDoesNotExist($alphaLog);

        // NotifyHint includes extensions.settings_changed.
        self::assertContains('extensions.settings_changed', NotifyHint::TOPICS);
        self::assertSame(
            '{"schema":"synth.notify.hint.v1","type":"wake","topic":"extensions.settings_changed"}',
            NotifyHint::wake('extensions.settings_changed')
        );
    }

    public function testManifestValidatorRejectsSymlinkedSubdirectories(): void
    {
        if (!function_exists('symlink')) {
            self::markTestSkipped('symlink() unavailable');
        }
        $outside = $this->tmpDir . '/outside';
        $extDir = $this->tmpDir . '/extensions/sym-ext';
        mkdir($outside, 0777, true);
        mkdir($extDir, 0777, true);
        file_put_contents($outside . '/index.html', '<html>secret</html>');
        file_put_contents($outside . '/icon.png', "\x89PNG\r\n\x1a\n");
        file_put_contents($outside . '/index.php', '<?php echo 1;');

        if (!@symlink($outside, $extDir . '/ingame')
            || !@symlink($outside, $extDir . '/assets')
            || !@symlink($outside, $extDir . '/web')) {
            self::markTestSkipped('Filesystem does not allow directory symlinks');
        }

        $manifest = [
            'id' => 'sym-ext',
            'name' => 'Symlink Escape Extension',
            'version' => '1.0.0',
            'api' => '^1.4',
            'entry' => 'Synth\\Extensions\\SymExt\\Plugin',
            'autoload' => ['psr-4' => ['Synth\\Extensions\\SymExt\\' => 'src/']],
            'ingame_page' => 'ingame/index.html',
            'image' => 'assets/icon.png',
            'page' => ['title' => 'Escape', 'url' => 'web/index.php'],
        ];
        $errors = ManifestValidator::validate($manifest, 'sym-ext', $extDir);
        $joined = implode("\n", $errors);
        self::assertStringContainsString('"ingame_page"', $joined);
        self::assertStringContainsString('"image"', $joined);
        self::assertStringContainsString('"page"', $joined);
    }
}
