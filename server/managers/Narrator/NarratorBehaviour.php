<?php

/**
 * One private narrator's own behaviour, stored with each revision (core_narrator_definition_revision.behaviour). A field
 * that is absent follows the shared Narrators page setting, so a narrator with none behaves as before this existed.
 *
 * The lead voice's switches, chances and cooldowns decide whether an automatic line happens. The narrator who speaks it
 * uses its own prompt texts. The knowledge and history switches are off unless the narrator turns them on.
 */
declare(strict_types=1);

namespace Synth\Managers\Narrator;

final class NarratorBehaviour
{
    /** field => [type, max] for text (characters) or [type, min, max] for int. Fields of NarratorSettings keep its ranges. */
    public const FIELDS = [
        'welcome_enabled' => ['bool'],
        'welcome_cooldown' => ['int', 1, 1440],
        'random_enabled' => ['bool'],
        'random_chance' => ['int', 1, 100],
        'random_cooldown' => ['int', 0, 10],
        'bored_enabled' => ['bool'],
        'bored_chance' => ['int', 1, 100],
        'quest_comment_enabled' => ['bool'],
        'quest_comment_chance' => ['int', 1, 100],
        'quest_comment_cooldown' => ['int', 1, 60],
        'readable_enabled' => ['bool'],
        'readable_cooldown' => ['int', 1, 60],
        'smart_wait_enabled' => ['bool'],
        'reading_comments_enabled' => ['bool'],
        'reading_lines' => ['int', 1, 8],
        'read_all_history' => ['bool'],
        'knowledge_enabled' => ['bool'],
        'knowledge_tags' => ['text', 500],
        'prompt_head' => ['text', 2000],
        'goals' => ['text', 1000],
        'welcome_prompt' => ['text', 600],
        'random_prompt' => ['text', 600],
        'bored_prompt' => ['text', 600],
        'quest_comment_prompt' => ['text', 600],
        'readable_prompt' => ['text', 600],
    ];
    /** The own prompt text of each automatic line; Smart Wait has none, because its rules are fixed. */
    private const CUE_PROMPTS = ['welcome' => 'welcome_prompt', 'random' => 'random_prompt', 'bored' => 'bored_prompt',
        'quest' => 'quest_comment_prompt', 'readable' => 'readable_prompt'];

    /**
     * The fields the author set, checked. Null and blank text mean "not set" and are left out.
     * @return array<string, bool|int|string>
     * @throws \InvalidArgumentException when a field is unknown or invalid
     */
    public static function validated(mixed $input): array
    {
        if (!is_array($input) || ($input !== [] && array_is_list($input)) || array_diff_key($input, self::FIELDS) !== []) {
            throw new \InvalidArgumentException('Behaviour must be an object with known settings.');
        }
        $behaviour = [];
        foreach (array_intersect_key(self::FIELDS, $input) as $field => $rule) {
            $value = $input[$field];
            if ($value === null) {
                continue;
            }
            $label = ucfirst(str_replace('_', ' ', $field));
            if ($rule[0] === 'bool' && !is_bool($value)) {
                throw new \InvalidArgumentException($label . ' must be on or off.');
            }
            if ($rule[0] === 'int' && (!is_int($value) || $value < $rule[1] || $value > $rule[2])) {
                throw new \InvalidArgumentException($label . ' must be a whole number from ' . $rule[1] . ' to ' . $rule[2] . '.');
            }
            if ($rule[0] === 'text') {
                $value = is_string($value) ? trim(str_replace("\r\n", "\n", $value)) : null;
                if ($value === null || preg_match('//u', $value) !== 1 || str_contains($value, "\0") || mb_strlen($value) > $rule[1]) {
                    throw new \InvalidArgumentException($label . ' must be text of at most ' . $rule[1] . ' characters.');
                }
                if ($value === '') {
                    continue;
                }
            }
            $behaviour[$field] = $value;
        }

        return $behaviour;
    }

    /** The stored form of validated fields. @param array<string, bool|int|string> $behaviour */
    public static function encode(array $behaviour): string
    {
        return json_encode((object) $behaviour, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /** A revision row's own fields. An unreadable or invalid value counts as not set. @return array<string, bool|int|string> */
    public static function of(array $revision): array
    {
        $stored = json_decode((string) ($revision['behaviour'] ?? '{}'), true, 3);
        try {
            return self::validated(is_array($stored) ? array_intersect_key($stored, self::FIELDS) : []);
        } catch (\InvalidArgumentException) {
            return [];
        }
    }

    /** The shared settings with this narrator's own values on top. @return array<string, mixed> */
    public static function over(array $settings, array $revision): array
    {
        return array_replace($settings, self::of($revision));
    }

    /** The cue with the speaking narrator's own prompt leading the request; the request's own rules still follow. */
    public static function lead(array $cue, string $kind, array $revision): array
    {
        $own = self::of($revision)[self::CUE_PROMPTS[$kind] ?? ''] ?? '';
        if ($own !== '') {
            $cue['request'] = $own . "\n" . $cue['request'];
        }

        return $cue;
    }

    /**
     * Returns a copy of $revision with its behaviour JSON overlaid with $goals, leaving authored rows untouched.
     *
     * @param array<string, mixed> $revision
     * @return array<string, mixed>
     */
    public static function withGoals(array $revision, string $goals): array
    {
        $clean = trim(str_replace("\r\n", "\n", $goals));
        if ($clean === '' || mb_strlen($clean, 'UTF-8') > self::FIELDS['goals'][1] || str_contains($clean, "\0")) {
            return $revision;
        }
        $own = self::of($revision);
        $own['goals'] = $clean;
        $revision['behaviour'] = self::encode($own);

        return $revision;
    }
}
