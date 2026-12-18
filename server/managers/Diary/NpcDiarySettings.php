<?php

// Explain the two saved NPC switches independently of eligibility and destination approval.

declare(strict_types=1);

namespace Synth\Managers\Diary;

use Synth\Core\Entities\System\Npc;

final class NpcDiarySettings {
    /** Keep profile matching strict and preserve PHP truthiness for legacy NPC choices. */
    public static function switches(array $extended, array $metadata): array {
        $settings = [];
        foreach (['auto_diary_enabled', 'auto_diary_wait_enabled'] as $key) {
            $inherited = in_array($metadata[strtoupper($key)] ?? null, ['1', 1, true], true);
            // Null and exactly the empty string inherit. Even whitespace is an explicit choice.
            $inherit = !isset($extended[$key]) || $extended[$key] === '';
            $enabled = !empty($extended[$key]);
            $settings[$key] = [
                'override' => $inherit ? 'inherit' : ($enabled ? 'on' : 'off'),
                'inherited' => $inherited,
                'effective' => $inherit ? $inherited : $enabled,
            ];
        }

        return $settings;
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
}
