<?php

/**
 * Live Fallout 4 Pip-Boy career Misc Stats awareness, rendered as <player_career_stats> in NPC and narrator prompts
 * (context.player_stats.v1).
 *
 * The game samples real Fallout 4 Pip-Boy Data -> Stats counters on the game thread (Flat via PipboyDataManager
 * logData.statMap on a 30s TTL; VR gated off until MiscStatManager/PipboyDataManager ABI is verified) and sends them
 * as context.player_stats once init grants player_stats: true (protocol/v2/README.md). Stored nowhere in the database:
 * read strictly from the current turn's context snapshot, and summarizes up to 8 salient non-zero achievements so
 * companions and the Narrator know the Sole Survivor's wasteland track record without dumping zeros.
 */
declare(strict_types=1);

namespace Synth\Managers\ContextManager;

use DomainException;

final class PlayerCareerStats
{
    public const CAPABILITY = 'context.player_stats.v1';
    public const MAX_COUNTER_VALUE = 100000000;
    public const MAX_PROMPT_HIGHLIGHTS = 8;

    public const ALLOWED_COUNTERS = [
        'locations_discovered',
        'quests_completed',
        'days_passed',
        'people_killed',
        'creatures_killed',
        'synths_killed',
        'robots_killed',
        'legendary_enemies_killed',
        'locks_picked',
        'computers_hacked',
        'speech_successes',
        'pockets_picked',
        'murders',
        'items_stolen',
        'workshops_unlocked',
        'objects_built',
        'weapon_mods_crafted',
        'chems_taken',
        'stimpaks_taken',
        'radaway_taken',
        'magazines_found',
        'bobbleheads_collected',
        'caps_found',
    ];

    /** True for a v2 flat or VR init or context that listed the capability. */
    public static function isOffered(array $event): bool
    {
        return ($event['protocol_version'] ?? 1) === 2
            && in_array($event['runtime_variant'] ?? '', ['flat', 'vr'], true)
            && in_array(self::CAPABILITY, $event['capabilities'] ?? [], true);
    }

    /** A context may carry player_stats only when the capability is offered. */
    public static function isAllowedOn(array $event): bool
    {
        return self::isOffered($event)
            && is_array($event['payload']['player_stats'] ?? null);
    }

    /**
     * Checks the closed context.player_stats shape (context.schema.json) and returns it unchanged.
     *
     * @throws DomainException invalid_player_stats
     */
    public static function validate(mixed $value): array
    {
        $fail = static fn() => throw new DomainException('invalid_player_stats');
        if (!is_array($value) || array_is_list($value)
            || array_diff(array_keys($value), ['observation', 'counters']) !== []
            || count($value) !== 2) {
            $fail();
        }

        $observation = $value['observation'];
        if (!in_array($observation, ['complete', 'partial'], true)) $fail();

        $counters = $value['counters'];
        if (!is_array($counters)) $fail();
        if ($counters !== [] && array_is_list($counters)) $fail();
        if ($observation === 'complete' && $counters === []) $fail();

        $allowed = array_fill_keys(self::ALLOWED_COUNTERS, true);
        foreach ($counters as $key => $count) {
            if (!is_string($key) || !isset($allowed[$key])) $fail();
            if (!is_int($count) || $count < 0 || $count > self::MAX_COUNTER_VALUE) $fail();
        }

        return $value;
    }

    /**
     * Renders a compact, milestone-aware <player_career_stats> section (at most 8 salient non-zero cues),
     * or '' when absent, invalid, or no noteworthy non-zero counters are present.
     */
    public static function promptSection(?array $payload, string $playerName): string
    {
        if (!is_array($payload) || !isset($payload['player_stats'])) return '';
        try {
            $stats = self::validate($payload['player_stats']);
        } catch (DomainException) {
            return '';
        }

        $counters = $stats['counters'];
        if ($counters === []) return '';

        // Ordered by narrative salience; min thresholds prevent trivial noise (e.g. 1 chem or 1 cap).
        $specs = [
            ['key' => 'locations_discovered', 'min' => 1, 'singular' => 'location discovered', 'plural' => 'locations discovered'],
            ['key' => 'quests_completed', 'min' => 1, 'singular' => 'quest completed', 'plural' => 'quests completed'],
            ['key' => 'workshops_unlocked', 'min' => 1, 'singular' => 'settlement unlocked', 'plural' => 'settlements unlocked'],
            ['key' => 'legendary_enemies_killed', 'min' => 1, 'singular' => 'legendary enemy felled', 'plural' => 'legendary enemies felled'],
            ['key' => 'locks_picked', 'min' => 1, 'singular' => 'lock picked', 'plural' => 'locks picked'],
            ['key' => 'computers_hacked', 'min' => 1, 'singular' => 'computer hacked', 'plural' => 'computers hacked'],
            ['key' => 'speech_successes', 'min' => 1, 'singular' => 'speech challenge passed', 'plural' => 'speech challenges passed'],
            ['key' => 'murders', 'min' => 1, 'singular' => 'murder committed', 'plural' => 'murders committed'],
            ['key' => 'chems_taken', 'min' => 5, 'singular' => 'chem taken', 'plural' => 'chems taken'],
            ['key' => 'synths_killed', 'min' => 1, 'singular' => 'synth destroyed', 'plural' => 'synths destroyed'],
            ['key' => 'robots_killed', 'min' => 1, 'singular' => 'robot destroyed', 'plural' => 'robots destroyed'],
            ['key' => 'people_killed', 'min' => 1, 'singular' => 'person killed', 'plural' => 'people killed'],
            ['key' => 'creatures_killed', 'min' => 1, 'singular' => 'creature slain', 'plural' => 'creatures slain'],
            ['key' => 'weapon_mods_crafted', 'min' => 1, 'singular' => 'weapon mod crafted', 'plural' => 'weapon mods crafted'],
            ['key' => 'objects_built', 'min' => 10, 'singular' => 'settlement object built', 'plural' => 'settlement objects built'],
            ['key' => 'bobbleheads_collected', 'min' => 1, 'singular' => 'bobblehead collected', 'plural' => 'bobbleheads collected'],
            ['key' => 'magazines_found', 'min' => 1, 'singular' => 'magazine found', 'plural' => 'magazines found'],
            ['key' => 'pockets_picked', 'min' => 1, 'singular' => 'pocket picked', 'plural' => 'pockets picked'],
            ['key' => 'items_stolen', 'min' => 5, 'singular' => 'item stolen', 'plural' => 'items stolen'],
            ['key' => 'days_passed', 'min' => 1, 'singular' => 'day in the wasteland', 'plural' => 'days in the wasteland'],
            ['key' => 'stimpaks_taken', 'min' => 10, 'singular' => 'stimpak used', 'plural' => 'stimpaks used'],
            ['key' => 'radaway_taken', 'min' => 5, 'singular' => 'RadAway dose taken', 'plural' => 'RadAway doses taken'],
            ['key' => 'caps_found', 'min' => 100, 'singular' => 'cap found', 'plural' => 'caps found'],
        ];

        $highlights = [];
        foreach ($specs as $spec) {
            $val = $counters[$spec['key']] ?? 0;
            if (!is_int($val) || $val < $spec['min']) continue;
            $label = $val === 1 ? $spec['singular'] : $spec['plural'];
            $highlights[] = "{$val} {$label}";
            if (count($highlights) >= self::MAX_PROMPT_HIGHLIGHTS) break;
        }

        if ($highlights === []) return '';

        $escape = static fn(string $text): string => htmlspecialchars(
            preg_replace('/[\x00-\x1F\x7F]+/', ' ', $text) ?? $text,
            ENT_QUOTES | ENT_XML1 | ENT_SUBSTITUTE,
            'UTF-8'
        );
        $who = $escape(trim($playerName) !== '' ? trim($playerName) : 'The player');

        return "\n\n<player_career_stats>\n{$who}'s wasteland track record (live Fallout 4 Pip-Boy stats): "
            . implode(', ', $highlights)
            . ".\n</player_career_stats>";
    }
}
