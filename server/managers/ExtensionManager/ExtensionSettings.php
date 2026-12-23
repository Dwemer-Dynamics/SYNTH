<?php

declare(strict_types=1);

namespace Synth\Managers\ExtensionManager;

// Public settings are opt-in per reviewed declaration. Never enumerate arbitrary state or boot an extension here.
final class ExtensionSettings
{
    private const ID = 'talk-awareness';
    private const KEY = 'mention_first_meeting';
    private const MANIFEST = 'd848a732f5581550356d061c4b7ced41170da0594de66c28b6e75688f9c35ff0';
    private ExtensionState $state;

    // Use the same state file as ordinary extension switches.
    public function __construct(private string $root)
    {
        $this->state = new ExtensionState($root.'/conf/extensions.json');
    }

    // Allow only the reviewed extension and manifest without loading plugin code.
    private function declaration(string $id): array
    {
        if ($id !== self::ID) throw new \OutOfBoundsException();
        $dir = $this->root.'/extensions/'.$id;
        $file = $dir.'/extension.json';
        clearstatcache();
        if (is_link(dirname($dir)) || is_link($dir) || is_link($file) || !is_file($file)
            || is_dir($dir.'/migrations') || is_link($dir.'/src') || is_link($dir.'/src/TalkAwarenessExtension.php')
            || !is_file($dir.'/src/TalkAwarenessExtension.php')) {
            throw new \OutOfBoundsException();
        }
        $json = @file_get_contents($file, false, null, 0, 8193);
        if ($json === false || strlen($json) > 8192 || hash('sha256', str_replace("\r\n", "\n", $json)) !== self::MANIFEST) {
            throw new \OutOfBoundsException();
        }
        $manifest = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        if (ManifestValidator::validate($manifest, $id) !== []) throw new \OutOfBoundsException();
        return $manifest['settings'][self::KEY];
    }

    // Read the editable fields without enabling the extension.
    public function read(string $id): array
    {
        $definition = $this->declaration($id);
        return $this->project($this->state->settingsSnapshot(), $definition);
    }

    // Return the effective value and revision without exposing unrelated state.
    private function project(\stdClass $state, array $definition): array
    {
        // A settings page opened before uninstall must not recreate an override after removal.
        if (($state->uninstalled->{self::ID} ?? false) === true) throw new \OutOfBoundsException();
        $enabled = property_exists($state, 'enabled') ? $state->enabled : [];
        if (!is_array($enabled) || array_filter($enabled, 'is_string') !== $enabled
            || (property_exists($state, 'settings') && !$state->settings instanceof \stdClass)
            || (isset($state->settings) && property_exists($state->settings, self::ID)
                && !$state->settings->{self::ID} instanceof \stdClass)) {
            throw new \RuntimeException('extension_state_invalid');
        }
        foreach (['failures', 'auto_disabled'] as $map) {
            if (property_exists($state, $map) && !$state->$map instanceof \stdClass) throw new \RuntimeException('extension_state_invalid');
        }
        if (property_exists($state, 'deferred_events') && !is_bool($state->deferred_events)) throw new \RuntimeException('extension_state_invalid');
        $values = $state->settings->{self::ID} ?? new \stdClass();
        $overridden = property_exists($values, self::KEY);
        $value = $overridden ? $values->{self::KEY} : $definition['default'];
        if (!ManifestValidator::settingValueValid($definition, $value)) throw new \RuntimeException('extension_state_invalid');
        $row = ['id' => self::ID, 'enabled' => in_array(self::ID, $enabled, true),
            'settings' => [self::KEY => ['type' => $definition['type'], 'label' => $definition['label'],
                'default' => $definition['default'], 'value' => $value, 'overridden' => $overridden]]];
        $row['revision'] = hash('sha256', self::MANIFEST.json_encode($row, JSON_THROW_ON_ERROR));
        return $row;
    }

    // Check the revision under the state lock before changing the reviewed override.
    public function save(string $id, \stdClass $body): array
    {
        if ($id !== self::ID) throw new \OutOfBoundsException();
        if (count((array) $body) !== 3 || !is_string($body->expected_revision ?? null)
            || !preg_match('/^[a-f0-9]{64}$/D', $body->expected_revision)
            || !($body->changes ?? null) instanceof \stdClass || !is_array($body->reset ?? null)) {
            throw new \InvalidArgumentException();
        }
        $changes = (array) $body->changes;
        $reset = $body->reset === [self::KEY] && $changes === [];
        if (!$reset && ($body->reset !== [] || array_keys($changes) !== [self::KEY])) throw new \InvalidArgumentException();

        return $this->state->editSettings(function (\stdClass $state) use ($id, $body, $changes, $reset): array {
            $definition = $this->declaration($id);
            $current = $this->project($state, $definition);
            if (!hash_equals($current['revision'], $body->expected_revision)) throw new \DomainException();
            if ($reset) {
                unset($state->settings->{self::ID}->{self::KEY});
                // The ordinary enable and disable writer serializes an empty settings object as a list.
                if (isset($state->settings->{self::ID}) && !(array) $state->settings->{self::ID}) {
                    unset($state->settings->{self::ID});
                }
            } else {
                if (!ManifestValidator::settingValueValid($definition, $changes[self::KEY])) throw new \InvalidArgumentException();
                $state->settings ??= new \stdClass();
                $state->settings->{self::ID} ??= new \stdClass();
                $state->settings->{self::ID}->{self::KEY} = $changes[self::KEY];
            }
            return $this->project($state, $definition);
        });
    }
}
