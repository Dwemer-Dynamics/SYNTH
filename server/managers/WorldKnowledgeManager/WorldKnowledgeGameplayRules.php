<?php

/**
 * Pure event-to-fact and learning extraction rules for Gameplay World Knowledge (Fallout 4 adapted,
 * Phase 2B Gameplay World Knowledge rules).
 *
 * Nothing here reads or writes the database; GameplayWorldKnowledgeBatch applies these rules
 * transactionally to the playthrough's game record. Preserves SYNTH's Fallout 4 domain templates:
 * resurrected, location_cleared, downed, and weapon-bearing death sentences alongside standard
 * death, crime, follower, fight, letter, place-discovered, and group-deaths templates.
 */
declare(strict_types=1);

namespace Synth\Managers\WorldKnowledgeManager;

final class WorldKnowledgeGameplayRules
{
    public const PLAYER = '{{player}}';

    /** Fallout 4 region & settlement tags mapped by normalized location/region name. */
    public const REGION_TAGS = [
        'commonwealth' => 'commonwealth',
        'the commonwealth' => 'commonwealth',
        'sanctuary' => 'sanctuary',
        'sanctuary hills' => 'sanctuary',
        'concord' => 'concord',
        'lexington' => 'lexington',
        'cambridge' => 'cambridge',
        'diamond city' => 'diamond_city',
        'diamond city market' => 'diamond_city',
        'goodneighbor' => 'goodneighbor',
        'bunker hill' => 'bunker_hill',
        'boston' => 'boston',
        'downtown boston' => 'boston',
        'the castle' => 'castle',
        'fort independence' => 'castle',
        'quincy' => 'quincy',
        'glowing sea' => 'glowing_sea',
        'the glowing sea' => 'glowing_sea',
        'vault 81' => 'vault_81',
        'covenant' => 'covenant',
        'salem' => 'salem',
        'far harbor' => 'far_harbor',
        'the island' => 'far_harbor',
        'acadia' => 'acadia',
        'the nucleus' => 'nucleus',
        'nucleus' => 'nucleus',
        'nuka-world' => 'nuka_world',
        'nuka world' => 'nuka_world',
        'nuka-town usa' => 'nuka_world',
    ];

    /** Neighbouring region/settlement tags for Fallout 4 rumor propagation. */
    public const NEIGHBOURS = [
        'sanctuary' => ['concord', 'commonwealth'],
        'concord' => ['sanctuary', 'lexington', 'commonwealth'],
        'lexington' => ['concord', 'cambridge', 'covenant', 'commonwealth'],
        'cambridge' => ['lexington', 'boston', 'bunker_hill', 'diamond_city', 'commonwealth'],
        'diamond_city' => ['cambridge', 'boston', 'goodneighbor', 'vault_81', 'commonwealth'],
        'goodneighbor' => ['boston', 'diamond_city', 'bunker_hill', 'commonwealth'],
        'bunker_hill' => ['cambridge', 'boston', 'goodneighbor', 'covenant', 'commonwealth'],
        'boston' => ['cambridge', 'diamond_city', 'goodneighbor', 'bunker_hill', 'castle', 'commonwealth'],
        'castle' => ['boston', 'quincy', 'commonwealth'],
        'quincy' => ['castle', 'glowing_sea', 'commonwealth'],
        'glowing_sea' => ['quincy', 'vault_81', 'commonwealth'],
        'vault_81' => ['diamond_city', 'glowing_sea', 'commonwealth'],
        'covenant' => ['lexington', 'bunker_hill', 'salem', 'commonwealth'],
        'salem' => ['covenant', 'commonwealth'],
        'commonwealth' => ['diamond_city', 'goodneighbor', 'bunker_hill', 'sanctuary', 'castle'],
        'far_harbor' => ['acadia', 'nucleus'],
        'acadia' => ['far_harbor', 'nucleus'],
        'nucleus' => ['far_harbor', 'acadia'],
        'nuka_world' => [],
    ];

    /** Major Fallout 4 faction tags for faction-level rumor reach. */
    public const FACTION_TAGS = [
        'minutemen',
        'brotherhood',
        'brotherhood_of_steel',
        'railroad',
        'institute',
        'gunners',
        'raiders',
        'children_of_atom',
        'atom_cats',
        'triggermen',
        'vault_tec',
        'disciples',
        'operators',
        'pack',
        'acadia',
        'far_harbor',
    ];

    public const CRIMES = ['murder', 'assault', 'theft', 'pickpocket'];

    /** Ordered rumor spread steps: witnesses -> region -> faction -> neighbours -> commonwealth. */
    public const STEP_WITNESS = 'witnesses';
    public const STEP_REGION = 'region';
    public const STEP_FACTION = 'faction';
    public const STEP_NEIGHBOUR = 'neighbours';
    public const STEP_COMMON = 'commonwealth';

    /** Generic trailing words indicating a creature or unnamed NPC type rather than a personal name. */
    private const GENERIC_WORDS = [
        'guard', 'raider', 'scavver', 'scavenger', 'gunner', 'settler', 'resident', 'citizen', 'farmer', 'trader',
        'merchant', 'caravan', 'mercenary', 'trapper', 'zealot', 'initiate', 'knight', 'paladin', 'scribe', 'lancer',
        'minuteman', 'agent', 'heavy', 'courser', 'synth', 'trooper', 'patrol', 'sentry', 'turret', 'protectron',
        'eyebot', 'assaultron', 'mr', 'handy', 'gutsy', 'robobrain', 'ghoul', 'feral', 'mutant', 'behemoth',
        'hound', 'dog', 'mongrel', 'molerat', 'radroach', 'bloatfly', 'bloodbug', 'stingwing', 'radscorpion',
        'mirelurk', 'queen', 'hunter', 'king', 'deathclaw', 'yao', 'guai', 'radstag', 'brahmin', 'angler',
        'gulper', 'crawler', 'wolf', 'cricket', 'ant', 'worm', 'gatorclaw', 'stalker', 'psycho', 'survivalist',
        'veteran', 'boss', 'leader', 'operator', 'disciple', 'pack', 'triggerman', 'forged', 'rust', 'devil',
    ];

    /** Returns the integer game day for a gamets tick value. */
    public static function gameDay(int $gamets): int
    {
        return $gamets > 0 ? intdiv($gamets, GameplayKnowledge::GAMETS_PER_DAY) : 0;
    }

    /**
     * Resolves a Fallout 4 region or settlement tag from a location/region name, or null when unrecognized.
     */
    public static function regionTag(?string $name): ?string
    {
        if ($name === null) {
            return null;
        }
        $normalized = mb_strtolower(trim(preg_replace('/\s+/u', ' ', $name) ?? ''), 'UTF-8');
        if ($normalized === '') {
            return null;
        }
        if (isset(self::REGION_TAGS[$normalized])) {
            return self::REGION_TAGS[$normalized];
        }
        $underscored = str_replace([' ', '-'], '_', $normalized);
        if (isset(self::NEIGHBOURS[$underscored])) {
            return $underscored;
        }
        foreach (self::REGION_TAGS as $label => $tag) {
            if (str_contains($normalized, $label)) {
                return $tag;
            }
        }

        return null;
    }

    /**
     * Returns neighbouring region tags for a Fallout 4 region/settlement tag.
     *
     * @return list<string>
     */
    public static function neighbours(string $regionTag): array
    {
        return self::NEIGHBOURS[strtolower(trim($regionTag))] ?? [];
    }

    /**
     * Returns the configured delay in game days for a spread step, or null if that step is disabled (0).
     *
     * @param array<string, int> $rumorDays
     */
    public static function stepDays(string $step, array $rumorDays): ?int
    {
        $key = match ($step) {
            self::STEP_REGION, RumorSeverity::STEP_REGION => 'region_days',
            self::STEP_FACTION, RumorSeverity::STEP_FACTION => 'faction_days',
            self::STEP_NEIGHBOUR, RumorSeverity::STEP_NEIGHBOUR, 'neighbour' => 'neighbour_days',
            self::STEP_COMMON, RumorSeverity::STEP_COMMON, 'common' => 'common_days',
            default => null,
        };
        if ($key === null) {
            return null;
        }
        $days = (int) ($rumorDays[$key] ?? 0);

        return $days > 0 ? $days : null;
    }

    /** Whether a tag is safe for Gameplay World Knowledge to write (no denials, never common). */
    public static function validTag(string $tag): bool
    {
        return preg_match('/^[a-z0-9_]{1,128}$/', $tag) === 1 && $tag !== 'common';
    }

    /** Tells whether an actor name is a generic enemy/settler type rather than a named individual. */
    public static function isGenericName(string $name): bool
    {
        $clean = mb_strtolower(trim(preg_replace('/[^a-z0-9\s\'-]+/iu', ' ', $name) ?? ''), 'UTF-8');
        if ($clean === '') {
            return true;
        }
        $words = preg_split('/\s+/u', $clean) ?: [];
        $last = end($words);

        return is_string($last) && in_array($last, self::GENERIC_WORDS, true);
    }

    /**
     * Death fact template, preserving SYNTH's Fallout 4 weapon suffix when present.
     */
    public static function deathText(string $victim, ?string $killer = null, ?string $place = null, ?string $weapon = null): string
    {
        $victim = trim($victim);
        $killer = $killer !== null ? trim($killer) : '';
        $place = $place !== null ? trim($place) : '';
        $weapon = $weapon !== null ? trim($weapon) : '';

        if ($killer !== '') {
            $sentence = self::sentence("{$killer} killed {$victim}");
            if ($weapon !== '') {
                $sentence .= " with {$weapon}";
            }
            if ($place !== '') {
                $sentence .= " at {$place}";
            }

            return $sentence . '.';
        }

        return $place !== ''
            ? self::sentence("{$victim} died at {$place}.")
            : self::sentence("{$victim} has died.");
    }

    /** Off-screen death milestone text. */
    public static function milestoneDeathText(string $victim): string
    {
        return self::sentence(trim($victim) . ' has died.');
    }

    /** Fallout 4 resurrected / seen-alive-again fact template. */
    public static function resurrectedText(string $actor, ?string $place = null): string
    {
        $actor = trim($actor);
        $place = $place !== null ? trim($place) : '';

        return $place !== ''
            ? self::sentence("{$actor} was seen alive again at {$place}.")
            : self::sentence("{$actor} was seen alive again.");
    }

    /** Fallout 4 downed-in-combat fact template. */
    public static function downedText(string $actor, ?string $attacker = null, ?string $place = null): string
    {
        $actor = trim($actor);
        $attacker = $attacker !== null ? trim($attacker) : '';
        $place = $place !== null ? trim($place) : '';

        $base = $attacker !== '' ? "{$attacker} downed {$actor}" : "{$actor} was downed in combat";
        if ($place !== '') {
            $base .= " at {$place}";
        }

        return self::sentence($base . '.');
    }

    /** Fallout 4 location-cleared fact template. */
    public static function locationClearedText(string $place, string $actor = self::PLAYER): string
    {
        return self::sentence(trim($actor) . ' cleared ' . trim($place) . '.');
    }

    /** Witnessed crime fact template. */
    public static function crimeText(string $crime, ?string $victim = null, ?string $place = null, string $actor = self::PLAYER): string
    {
        $crime = strtolower(trim($crime));
        $victim = $victim !== null ? trim($victim) : '';
        $place = $place !== null ? trim($place) : '';

        $verb = match ($crime) {
            'murder' => $victim !== '' ? "murdered {$victim}" : 'committed murder',
            'assault' => $victim !== '' ? "assaulted {$victim}" : 'assaulted someone',
            'theft' => $victim !== '' ? "stole from {$victim}" : 'was caught stealing',
            'pickpocket' => $victim !== '' ? "pickpocketed {$victim}" : 'was caught pickpocketing',
            default => "committed {$crime}",
        };
        $base = trim($actor) . ' ' . $verb;
        if ($place !== '') {
            $base .= " at {$place}";
        }

        return self::sentence($base . '.');
    }

    /** Follower joined party template. */
    public static function followerJoinedText(string $npc, string $player = self::PLAYER): string
    {
        return self::sentence(trim($npc) . ' is traveling with ' . trim($player) . '.');
    }

    /** Follower left party template. */
    public static function followerLeftText(string $npc, string $player = self::PLAYER): string
    {
        return self::sentence(trim($npc) . ' parted ways with ' . trim($player) . '.');
    }

    /** Background Life fight/encounter fact template. */
    public static function fightText(string $actorA, string $actorB, ?string $place = null, ?string $winner = null): string
    {
        $actorA = trim($actorA);
        $actorB = trim($actorB);
        $place = $place !== null ? trim($place) : '';
        $winner = $winner !== null ? trim($winner) : '';

        if ($winner !== '' && ($winner === $actorA || $winner === $actorB)) {
            $loser = $winner === $actorA ? $actorB : $actorA;
            $base = "{$winner} bested {$loser} in a fight";
        } else {
            $base = "{$actorA} and {$actorB} got into a fight";
        }
        if ($place !== '') {
            $base .= " at {$place}";
        }

        return self::sentence($base . '.');
    }

    /** Background Life delivered letter fact template. */
    public static function letterText(string $author, string $recipient, ?string $place = null): string
    {
        $base = trim($author) . ' sent a letter to ' . trim($recipient);
        if ($place !== null && trim($place) !== '') {
            $base .= ' from ' . trim($place);
        }

        return self::sentence($base . '.');
    }

    /** Place discovered fact template. */
    public static function placeFoundText(string $place, string $player = self::PLAYER): string
    {
        return self::sentence(trim($player) . ' discovered ' . trim($place) . '.');
    }

    /** Group deaths happening rumor template. */
    public static function groupDeathsText(int $count, string $place): string
    {
        return self::sentence("At least {$count} people were killed at " . trim($place) . '.');
    }

    /**
     * Builds a map of unambiguous lowercase names/aliases/phrases -> canonical topic from a search index.
     *
     * @param list<array{topic?: string, canonical_topic?: string, aliases?: string, retrieval_phrases?: string, category?: string}> $index
     * @param array<string, true> $personTopics
     * @param callable(string, string): bool $keep Receives ($topic, $category).
     * @return array<string, string>
     */
    public static function uniqueNames(array $index, array $personTopics, callable $keep, int $minLength = 4): array
    {
        $owners = [];
        $categories = [];
        foreach ($index as $entry) {
            $topic = (string) ($entry['canonical_topic'] ?? $entry['topic'] ?? '');
            if ($topic === '') {
                continue;
            }
            $category = strtolower(trim((string) ($entry['category'] ?? '')));
            $categories[$topic] = $category;

            $names = [str_replace('_', ' ', $topic)];
            foreach (explode(',', (string) ($entry['aliases'] ?? '')) as $alias) {
                $names[] = $alias;
            }
            foreach (explode(',', (string) ($entry['retrieval_phrases'] ?? '')) as $phrase) {
                $names[] = $phrase;
            }
            if (isset($personTopics[$topic])) {
                $names[] = WorldKnowledgeUpdateRules::subjectName($topic);
            }
            foreach ($names as $name) {
                $clean = mb_strtolower(trim(preg_replace('/\s+/u', ' ', $name) ?? ''), 'UTF-8');
                if ($clean !== '') {
                    $owners[$clean][$topic] = true;
                }
            }
        }

        $map = [];
        foreach ($owners as $name => $topics) {
            $topic = (string) array_key_first($topics);
            if (count($topics) === 1 && $keep($topic, $categories[$topic] ?? '') && mb_strlen($name, 'UTF-8') >= $minLength) {
                $map[$name] = $topic;
            }
        }

        return $map;
    }

    /**
     * Extracts whole-word matching topics from text, longest match first, capped at $max.
     *
     * @param array<string, string> $names Lowercase phrase => canonical topic.
     * @return list<string>
     */
    public static function matchNamedTopics(string $text, array $names, int $max): array
    {
        if ($max <= 0 || $names === [] || trim($text) === '') {
            return [];
        }
        $lower = preg_replace("/'s\\b/u", '', mb_strtolower($text, 'UTF-8')) ?? '';
        $words = ' ' . trim(preg_replace('/[^\p{L}\p{N}\'-]+/u', ' ', $lower) ?? '') . ' ';
        $candidates = [];
        foreach (array_keys($names) as $name) {
            $first = explode(' ', (string) $name)[0];
            if ($first !== '' && str_contains($words, ' ' . $first . ' ')) {
                $candidates[] = (string) $name;
            }
        }
        usort($candidates, static fn (string $a, string $b): int => mb_strlen($b, 'UTF-8') <=> mb_strlen($a, 'UTF-8') ?: strcmp($a, $b));

        $found = [];
        foreach ($candidates as $name) {
            if (str_contains($words, ' ' . $name . ' ')) {
                $found[$names[$name]] = true;
                $words = str_replace(' ' . $name . ' ', ' ', $words);
                if (count($found) >= $max) {
                    break;
                }
            }
        }

        return array_keys($found);
    }

    /**
     * Extracts up to $max (default 3) catalog topics mentioned in a book/readable (title first, then body).
     *
     * @param array<string, string> $topicNames
     * @return list<string>
     */
    public static function bookTopics(string $title, string $body, array $topicNames, int $max = 3): array
    {
        $fromTitle = self::matchNamedTopics($title, $topicNames, $max);
        if (count($fromTitle) >= $max) {
            return array_slice($fromTitle, 0, $max);
        }
        $remaining = $max - count($fromTitle);
        $fromBody = self::matchNamedTopics($body, $topicNames, $max + 2);
        $merged = $fromTitle;
        foreach ($fromBody as $topic) {
            if (!in_array($topic, $merged, true)) {
                $merged[] = $topic;
                if (count($merged) >= $max || count($merged) - count($fromTitle) >= $remaining) {
                    break;
                }
            }
        }

        return array_slice($merged, 0, $max);
    }

    private static function sentence(string $text): string
    {
        $trimmed = trim($text);
        if ($trimmed === '' || str_starts_with($trimmed, '{{')) {
            return $trimmed;
        }

        return mb_strtoupper(mb_substr($trimmed, 0, 1, 'UTF-8'), 'UTF-8') . mb_substr($trimmed, 1, null, 'UTF-8');
    }
}
