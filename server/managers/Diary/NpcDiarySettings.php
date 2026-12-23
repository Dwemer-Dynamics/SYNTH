<?php

// Explain the two saved NPC switches independently of eligibility and destination approval.

declare(strict_types=1);

namespace Synth\Managers\Diary;

use Synth\Core\DbManager\Editor\EditError;
use Synth\Core\DbManager\Editor\EntityEditor;
use Synth\Core\Entities\System\Npc;
use Synth\Managers\ConfigManager\ConfigManager;

final class NpcDiarySettings {
    /** A profile without the key follows the global setting. Keep profile matching strict and preserve PHP truthiness for legacy NPC choices. */
    public static function switches(array $extended, array $metadata): array {
        $settings = [];
        foreach (['auto_diary_enabled', 'auto_diary_wait_enabled'] as $key) {
            $upper = strtoupper($key);
            $inherited = in_array($metadata[$upper] ?? self::globalDefault($upper), ['1', 1, true], true);
            // Null and exactly the empty string inherit. Even whitespace is an explicit choice.
            $inherit = !isset($extended[$key]) || $extended[$key] === '';
            $enabled = !empty($extended[$key]);
            $settings[$key] = [
                'override' => $inherit ? 'inherit' : ($enabled ? 'on' : 'off'),
                'inherited' => $inherited,
                'effective' => $inherit ? $inherited : $enabled,
            ];
        }
        // No own choice per NPC: its permission row already decides that.
        $nearby = in_array($metadata['AUTO_DIARY_NEARBY_ENABLED'] ?? self::globalDefault('AUTO_DIARY_NEARBY_ENABLED'), ['1', 1, true], true);
        $settings['auto_diary_nearby_enabled'] = ['override' => 'inherit', 'inherited' => $nearby, 'effective' => $nearby];

        return $settings;
    }

    /** Fall back to the declared setting default when no DB session is booted (offline unit tests). */
    private static function globalDefault(string $key): mixed {
        try {
            return ConfigManager::shared()->effective($key);
        } catch (\RuntimeException) {
            return ConfigManager::declaredDefinitions()[$key]['default'] ?? false;
        }
    }

    /** Keep decoded inputs internal to the settings route. Only diary_overrides is public diary data. */
    public static function saved(int $id): ?array {
        $npc = Npc::savedSettings($id);
        if ($npc === null) {
            return null;
        }
        $profileId = $npc['profile_id'] === null ? null : (int) $npc['profile_id'];
        $available = $profileId === null || ($profileId > 0 && $npc['profile_revision'] !== null);

        // Keep unrelated settings readable when there is no reliable diary edit basis.
        foreach (['extended_data', 'profile_metadata'] as $field) {
            $json = $npc[$field] ?? '{}';
            $value = json_decode($json, true);
            if (!is_array($value) || (!str_starts_with($json, '{') && $json !== '[]')) {
                $available = false;
            }
            $npc[$field] = is_array($value) ? $value : [];
        }
        if (!$available) {
            $npc['diary_overrides'] = null;
            return $npc;
        }
        $npc['diary_overrides'] = [
            'npc_id' => $id,
            'lock_profile' => (bool) $npc['lock_profile'],
            'revision' => $npc['revision'],
            'profile_id' => $profileId,
            'profile_revision' => $npc['profile_revision'],
            ...self::switches($npc['extended_data'], $npc['profile_metadata']),
        ];

        return $npc;
    }

    /** Accept only a complete pair of witnesses and explicit changes to the two saved switches. */
    public static function edit(int $id, array $values): array {
        $fields = ['expected_revision', 'expected_profile_id', 'expected_profile_revision', 'diary_overrides'];
        $revision = static fn (mixed $value): bool => is_string($value) && preg_match('/^[a-f0-9]{64}$/D', $value) === 1;
        $profile = $values['expected_profile_id'] ?? null;
        $choices = $values['diary_overrides'] ?? null;
        if (count($values) !== count($fields) || array_diff($fields, array_keys($values))
            || !$revision($values['expected_revision'])
            || ($profile === null ? $values['expected_profile_revision'] !== null
                : !is_int($profile) || $profile < 1 || $profile > 2147483647 || !$revision($values['expected_profile_revision']))
            || !is_array($choices) || !$choices || array_diff(array_keys($choices), EntityEditor::DIARY_KEYS)
            || array_filter($choices, static fn ($choice) => !in_array($choice, ['inherit', 'on', 'off'], true))) {
            throw EditError::invalid('Send only diary choices and the saved NPC and profile witnesses.', 'invalid_diary_edit');
        }

        return \Synth\Managers\ExtensionManager\CommittedEvents::editNpc($id, static function () use ($id, $values): array {
            Npc::lockDiarySettings($id, $values);
            $before = self::saved($id)['diary_overrides'] ?? null;
            if ($before === null) {
                throw EditError::conflict('Invalid stored diary settings.', 'invalid_diary_settings');
            }
            if (!Npc::writeDiaryOverrides($id, $values)) {
                return ['changed' => false, 'diary_overrides' => $before];
            }

            $after = self::saved($id)['diary_overrides'] ?? null;
            if ($after === null || $after['revision'] === $before['revision'] || $after['lock_profile']
                || $after['profile_id'] !== $before['profile_id'] || $after['profile_revision'] !== $before['profile_revision']) {
                throw EditError::conflict('The diary edit could not be verified.', 'diary_edit_failed');
            }

            return ['changed' => true, 'diary_overrides' => $after];
        });
    }
}
