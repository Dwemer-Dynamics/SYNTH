<?php

/**
 * The Narrator page's settings (R13b): the narrator's stored settings (core_config_setting, scope "narrator") as the
 * classic narrator_management.php read and wrote them, with the same defaults, ranges and checks.
 *
 * read() gives every field with its stored value or default. save() takes any subset of the fields, checks all of them
 * before anything is written, then stores each, and mirrors the switches the dialogue pipeline reads from the general
 * scope (NARRATOR_TALKS and the rest in GENERAL_MIRROR), as the classic page did. The roleplay name may not be the
 * player's name or an NPC's.
 */
declare(strict_types=1);

namespace Synth\Managers\Narrator;

use Synth\Core\Entities\System\Npc;
use Synth\Managers\ConfigManager\ConfigManager;

final class NarratorSettings
{
    private const SCOPE = 'narrator';
    private const MAX_TEXT = 20000;
    public const DYNAMIC_FIELDS = ['personality', 'speechstyle', 'goals'];
    public const INLINE_MODES = ['disabled', 'narrator', 'npc', 'text_only'];

    /** field => [type, default, min, max]; type bool, int, text, mode, name, fields or profile. */
    public const FIELDS = [
        'enabled' => ['bool', true],
        'welcome_enabled' => ['bool', false],
        'welcome_cooldown' => ['int', 10, 1, 1440],
        'random_enabled' => ['bool', false],
        'random_chance' => ['int', 15, 1, 100],
        'random_cooldown' => ['int', 2, 0, 10],
        'bored_enabled' => ['bool', false],
        'bored_chance' => ['int', 25, 1, 100],
        'quest_comment_enabled' => ['bool', false],
        'quest_comment_chance' => ['int', 10, 1, 100],
        'quest_comment_cooldown' => ['int', 3, 1, 60],
        'readable_enabled' => ['bool', false],
        'readable_cooldown' => ['int', 5, 1, 60],
        'smart_wait_enabled' => ['bool', false],
        'hide_from_context' => ['bool', false],
        'inline_narration_mode' => ['mode', 'disabled'],
        'preserve_asterisks_in_context' => ['bool', false],
        'remove_asterisks_from_player_input' => ['bool', true],
        'remove_asterisks_from_npc_output' => ['bool', true],
        'remove_player_autochat_asterisks' => ['bool', true],
        'read_player_actions_as_typed' => ['bool', false],
        'diary_enabled' => ['bool', false],
        'auto_diary_enabled' => ['bool', false],
        'only_diary_access' => ['bool', false],
        'dynamic_profile' => ['bool', false],
        'dynamic_profile_fields' => ['fields', []],
        'profile_id' => ['profile', 1],
        'roleplay_name' => ['name', 'The Narrator'],
        'voiceid' => ['text', 'TheNarrator'],
        'core' => ['text', ''],
        'background' => ['text', ''],
        'personality' => ['text', ''],
        'speechstyle' => ['text', ''],
        'goals' => ['text', ''],
        'worldknowledge' => ['text', 'knowall'],
        'prompt_head' => ['text', ''],
    ];

    /** Narrator field => the general setting the dialogue pipeline reads. */
    private const GENERAL_MIRROR = [
        'enabled' => 'NARRATOR_TALKS',
        'welcome_enabled' => 'NARRATOR_WELCOME',
        'hide_from_context' => 'HIDE_NARRATOR_DIALOGUE',
        'random_enabled' => 'RANDOM_NARATION',
        'random_chance' => 'RANDOM_NARATION_CHANCE',
        'random_cooldown' => 'RANDOM_NARRATION_COOLDOWN',
        'inline_narration_mode' => 'INLINE_NARRATION_MODE',
        'remove_asterisks_from_player_input' => 'REMOVE_ASTERISKS_FROM_PLAYER_INPUT',
        'remove_asterisks_from_npc_output' => 'REMOVE_ASTERISKS_FROM_NPC_OUTPUT',
        'remove_player_autochat_asterisks' => 'REMOVE_PLAYER_AUTOCHAT_ASTERISKS',
        'read_player_actions_as_typed' => 'READ_PLAYER_ACTIONS_AS_TYPED',
        'preserve_asterisks_in_context' => 'PRESERVE_ASTERISKS_IN_CONTEXT',
    ];

    /** Every field with its stored value, or its default when none is stored or the stored value is unusable. @return array<string, mixed> */
    public static function read(): array
    {
        $stored = ConfigManager::shared()->getMany(self::SCOPE, array_keys(self::FIELDS));
        $values = [];
        foreach (self::FIELDS as $field => $spec) {
            $raw = $stored[$field] ?? null;
            try {
                $values[$field] = $raw === null ? $spec[1] : self::check($field, self::decode($spec[0], $raw));
            } catch (\InvalidArgumentException) {
                $values[$field] = $spec[1];
            }
        }

        return $values;
    }

    /**
     * Stores the given fields after checking every one of them; nothing is written when one is refused.
     *
     * @param array<string, mixed> $changes
     * @return array<string, mixed> read() after the save
     * @throws \InvalidArgumentException With a message for the page when a field is unknown or invalid.
     */
    public static function save(array $changes): array
    {
        if ($changes === []) {
            throw new \InvalidArgumentException('Send at least one setting.');
        }
        $checked = [];
        foreach ($changes as $field => $value) {
            if (!is_string($field) || !isset(self::FIELDS[$field])) {
                throw new \InvalidArgumentException('Unknown narrator setting: ' . (is_string($field) ? $field : '?') . '.');
            }
            $checked[$field] = self::check($field, $value);
        }
        if (isset($checked['roleplay_name'])) {
            $name = $checked['roleplay_name'];
            $playerName = (string) (ConfigManager::shared()->get('player', 'player_name') ?? '');
            if (trim($playerName) !== '' && strcasecmp($name, trim($playerName)) === 0) {
                throw new \InvalidArgumentException('The narrator\'s roleplay name cannot be the player\'s name.');
            }
            if (Npc::nameExists($name)) {
                throw new \InvalidArgumentException('The narrator\'s roleplay name cannot be an NPC\'s name.');
            }
        }

        if (isset($checked['profile_id'])) {
            // Reject an unavailable selection before writing sibling fields or their general mirrors.
            $db = \Synth\Bootstrap::db();
            $write = static function () use ($db, $checked): void {
                $config = ConfigManager::forSession($db);
                if (!$config->set(self::SCOPE, 'profile_id', $checked['profile_id'])) {
                    throw new \InvalidArgumentException('Choose an existing narrator profile.');
                }
                unset($checked['profile_id']);
                self::store($config, $checked);
            };
            if ($db->isTransactionIdle()) {
                $db->withManagementTransaction($write);
            } else {
                $write();
            }
        } else {
            self::store(ConfigManager::shared(), $checked);
        }

        return self::read();
    }

    // Store validated settings and their dialogue mirrors on the writer's session.
    private static function store(ConfigManager $config, array $checked): void
    {
        foreach ($checked as $field => $value) {
            $text = match (self::FIELDS[$field][0]) {
                'bool' => $value ? '1' : '0',
                'fields' => (string) json_encode($value),
                default => (string) $value,
            };
            if (!$config->set(self::SCOPE, $field, $text)) {
                throw new \RuntimeException('A narrator setting could not be stored.');
            }
            if (isset(self::GENERAL_MIRROR[$field]) && !$config->set('general', self::GENERAL_MIRROR[$field], $value)) {
                throw new \RuntimeException('A narration setting could not be stored.');
            }
        }
    }

    /** A stored text in the field's type. */
    private static function decode(string $type, string $raw): mixed
    {
        return match ($type) {
            'bool' => in_array(strtolower(trim($raw)), ['1', 'true', 'yes', 'on', 't'], true),
            'int', 'profile' => is_numeric(trim($raw)) ? (int) trim($raw) : throw new \InvalidArgumentException('Not a number.'),
            'fields' => json_decode($raw, true) ?? [],
            default => $raw,
        };
    }

    /** The field's value as stored, or InvalidArgumentException with a message for the page. */
    private static function check(string $field, mixed $value): mixed
    {
        [$type] = self::FIELDS[$field];
        $label = str_replace('_', ' ', $field);
        switch ($type) {
            case 'bool':
                if (!is_bool($value)) {
                    throw new \InvalidArgumentException($label . ' must be true or false.');
                }
                return $value;
            case 'int':
            case 'profile':
                if (!is_int($value)) {
                    throw new \InvalidArgumentException($label . ' must be a whole number.');
                }
                [, , $min, $max] = self::FIELDS[$field] + [2 => 1, 3 => 2147483647];
                if ($value < $min || $value > $max) {
                    throw new \InvalidArgumentException($label . ' must be from ' . $min . ' to ' . $max . '.');
                }
                return $value;
            case 'mode':
                if (!is_string($value) || !in_array($value, self::INLINE_MODES, true)) {
                    throw new \InvalidArgumentException('Inline narration is one of ' . implode(', ', self::INLINE_MODES) . '.');
                }
                return $value;
            case 'fields':
                if (!is_array($value) || array_diff($value, self::DYNAMIC_FIELDS) !== []) {
                    throw new \InvalidArgumentException('Dynamic profile fields are among ' . implode(', ', self::DYNAMIC_FIELDS) . '.');
                }
                return array_values(array_unique($value));
            case 'name':
                if (!is_string($value)) {
                    throw new \InvalidArgumentException('The roleplay name must be text.');
                }
                return \Synth\Core\DbManager\Settings\Narrator::normalizeRoleplayName($value);
            default:
                if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value) > self::MAX_TEXT) {
                    throw new \InvalidArgumentException($label . ' must be text of at most ' . self::MAX_TEXT . ' characters.');
                }
                return $value;
        }
    }
}
