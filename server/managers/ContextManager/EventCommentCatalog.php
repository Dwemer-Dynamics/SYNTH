<?php

/**
 * The game events a nearby NPC may comment on, in one table.
 *
 * Every event comment reads its row here: the label settings show, how it ranks
 * against other events, who may say it, its cooldown and the fact the line is
 * about. Adding an event is one new row plus, when the client does not report it
 * yet, the paired protocol event; no other server code changes.
 *
 * The keys of RPG_COMMENTS (levelup, sleep, location_changed) are aliases of the
 * events they name, so stored profile lists keep working.
 *
 * A {slot} in a fact is filled by fact(); a slot without a value takes the row's
 * fallback wording, so a fact never shows a brace. Facts state only what the
 * game recorded: never a victory, a kill or a cause it did not report.
 *
 * EventCommentChance resolves the active prompt separately from this catalog.
 */
declare(strict_types=1);

namespace Synth\Managers\ContextManager;

use InvalidArgumentException;
use Synth\Managers\PromptManager\PromptDefaults;

final class EventCommentCatalog
{
    // Who may say the line: followers only, or any registered NPC near the Sole Survivor.
    public const AUDIENCE_PARTY = 'party';
    public const AUDIENCE_NEARBY = 'nearby';

    public const COMBAT_END = 'combat_end';
    public const LEVEL_UP = 'level_up';
    public const QUEST_UPDATED = 'quest_updated';
    public const PARTY_CHANGED = 'party_changed';
    public const OVERHEARD = 'overheard_conversation';
    public const PLAYER_CONSUMED = 'player_consumed';

    /** The events, most important first. rank orders events held at the same time (lower wins); cooldown is seconds per playthrough. */
    public const EVENTS = [
        self::COMBAT_END => [
            'label' => 'A fight near the Sole Survivor ends', 'rank' => 1, 'cooldown' => 60, 'audience' => self::AUDIENCE_NEARBY,
            'fact' => 'Combat ended near {player}. The cause and outcome are unknown.',
        ],
        self::LEVEL_UP => [
            'label' => 'Sole Survivor levels up', 'rank' => 2, 'cooldown' => 300, 'audience' => self::AUDIENCE_NEARBY,
            'fact' => '{player} reached level {level} (previous observed level {previous}).',
        ],
        'woke_up' => [
            'label' => 'Sole Survivor wakes up', 'rank' => 3, 'cooldown' => 3600, 'audience' => self::AUDIENCE_PARTY,
            'fact' => '{player} has just woken up after sleeping {hours}.',
        ],
        'location_entered' => [
            'label' => 'Party enters a named place', 'rank' => 4, 'cooldown' => 900, 'audience' => self::AUDIENCE_PARTY,
            'fact' => 'You and {player} have just entered {name}.',
        ],
        // Said through a player_reaction trigger; the bound fact also names who left (synthBindPlayerReaction).
        self::PARTY_CHANGED => [
            'label' => 'Party changes', 'rank' => 5, 'cooldown' => 600, 'audience' => self::AUDIENCE_PARTY,
            'fact' => "{names} just joined {player}'s party.",
        ],
        'lockpick' => [
            'label' => 'Sole Survivor picks a lock', 'rank' => 6, 'cooldown' => 1800, 'audience' => self::AUDIENCE_PARTY,
            'fact' => 'You have just watched {player} pick the lock of {target}.',
        ],
        // The world_events rows below are said through a world_reaction trigger (WorldEventComment).
        'downed' => [
            'label' => 'Sole Survivor or a companion goes down', 'rank' => 7, 'cooldown' => 300, 'audience' => self::AUDIENCE_PARTY,
            'fact' => '{actor} just went down, badly hurt, and is back on their feet now.',
        ],
        'fast_travel' => [
            'label' => 'Party arrives somewhere by fast travel', 'rank' => 8, 'cooldown' => 600, 'audience' => self::AUDIENCE_PARTY,
            'fact' => 'You and {player} have just arrived at {destination} after travelling {hours}.',
        ],
        'container_exchange' => [
            'label' => 'Sole Survivor swaps gear with a companion', 'rank' => 9, 'cooldown' => 600, 'audience' => self::AUDIENCE_PARTY,
            'fact' => '{player} has just swapped gear with {partner}: {exchange}.',
        ],
        'item_picked_up' => [
            'label' => 'Sole Survivor picks something up', 'rank' => 10, 'cooldown' => 900, 'audience' => self::AUDIENCE_PARTY,
            'fact' => 'You have just watched {player} pick up {item}.',
        ],
        'furniture_used' => [
            'label' => 'Someone in the party uses a workbench, chair or other furniture', 'rank' => 11, 'cooldown' => 900,
            'audience' => self::AUDIENCE_PARTY,
            'fact' => '{actor} has just started using the {object}.',
        ],
        // Said through a quest_updated trigger; the line itself is bound by the quest reaction (QuestManager).
        self::QUEST_UPDATED => [
            'label' => 'A quest the Sole Survivor told you about moves on', 'rank' => 12, 'cooldown' => 300, 'audience' => self::AUDIENCE_NEARBY,
            'fact' => '{player} has made progress on a quest you were told about.',
        ],
        // Said through an overheard_reaction trigger; OverheardComment appends the two heard lines.
        self::OVERHEARD => [
            'label' => 'A companion overhears two NPCs talking', 'rank' => 13, 'cooldown' => 300, 'audience' => self::AUDIENCE_PARTY,
            'fact' => 'You have just overheard {first} and {second} talking nearby:',
        ],
        // Small deeds (context.world_events.detail.v1), said through a world_reaction trigger like the rows above. Their
        // keys are in no default RPG_COMMENTS list, so they stay silent until ticked. 'lockpick' above is a separate,
        // older key that no client reports.
        'location_cleared' => [
            'label' => 'Party clears a location', 'rank' => 14, 'cooldown' => 900, 'audience' => self::AUDIENCE_PARTY,
            'fact' => 'You and {player} have just cleared {location}.',
        ],
        'terminal_hacked' => [
            'label' => 'Sole Survivor hacks a terminal', 'rank' => 15, 'cooldown' => 1800, 'audience' => self::AUDIENCE_PARTY,
            'fact' => 'You have just watched {player} hack {terminal}.',
        ],
        'lock_picked' => [
            'label' => 'Sole Survivor picks a lock (detail event)', 'rank' => 16, 'cooldown' => 1800, 'audience' => self::AUDIENCE_PARTY,
            'fact' => 'You have just watched {player} pick the lock of {target}.',
        ],
        'items_crafted' => [
            'label' => 'Sole Survivor crafts at a workbench', 'rank' => 17, 'cooldown' => 900, 'audience' => self::AUDIENCE_PARTY,
            'fact' => 'You have just watched {player} craft {crafted} at {station}.',
        ],
        // Settlement work and gathering (context.world_events.detail.v2): also in no default RPG_COMMENTS list.
        'settlement_built' => [
            'label' => 'Sole Survivor builds in a settlement', 'rank' => 18, 'cooldown' => 1800, 'audience' => self::AUDIENCE_PARTY,
            'fact' => 'You have just watched {player} build at {settlement}.',
        ],
        'items_harvested' => [
            'label' => 'Sole Survivor harvests plants', 'rank' => 19, 'cooldown' => 1800, 'audience' => self::AUDIENCE_PARTY,
            'fact' => 'You have just watched {player} gather {gathered}.',
        ],
        // The player getting addicted (context.world_events.detail.v3): also in no default RPG_COMMENTS list.
        'player_addicted' => [
            'label' => 'Sole Survivor gets addicted', 'rank' => 20, 'cooldown' => 3600, 'audience' => self::AUDIENCE_PARTY,
            'fact' => 'You have just noticed that {player} is now addicted to {addiction}.',
        ],
        // Activator use (context.world_events.activation.v1): also in no default RPG_COMMENTS list.
        'object_activated' => [
            'label' => 'Sole Survivor uses a switch, button or lever', 'rank' => 21, 'cooldown' => 1800, 'audience' => self::AUDIENCE_PARTY,
            'fact' => 'You have just watched {player} use {used}.',
        ],
        // A perk the player took (context.world_events.perk.v1): also in no default RPG_COMMENTS list.
        'player_perk_gained' => [
            'label' => 'Sole Survivor takes a perk', 'rank' => 22, 'cooldown' => 1800, 'audience' => self::AUDIENCE_PARTY,
            'fact' => 'You have just noticed that {player} took {perk}. {perk_effect}',
        ],
        // A survival illness the player came down with (context.world_events.illness.v1): also in no default RPG_COMMENTS list.
        'player_illness' => [
            'label' => 'Sole Survivor falls ill', 'rank' => 23, 'cooldown' => 3600, 'audience' => self::AUDIENCE_PARTY,
            'fact' => 'You have just noticed that {player} has come down with {illness}.',
        ],
        // A perk magazine the player read (context.world_events.magazine.v1): also in no default RPG_COMMENTS list.
        'player_magazine_read' => [
            'label' => 'Sole Survivor reads a perk magazine', 'rank' => 24, 'cooldown' => 1800, 'audience' => self::AUDIENCE_PARTY,
            'fact' => 'You have just watched {player} read {magazine}.',
        ],
        // A speech challenge result (context.world_events.speech.v1): also in no default RPG_COMMENTS list.
        'player_speech_challenge' => [
            'label' => 'Sole Survivor persuades someone, or fails to', 'rank' => 25, 'cooldown' => 1800, 'audience' => self::AUDIENCE_PARTY,
            'fact' => 'You have just watched {player} {speech}.',
        ],
        // A radstorm starting (context.world_events.radstorm.v1): also in no default RPG_COMMENTS list. Its end gets no remark.
        'weather_radstorm_started' => [
            'label' => 'A radstorm rolls in', 'rank' => 26, 'cooldown' => 1800, 'audience' => self::AUDIENCE_PARTY,
            'fact' => 'A radstorm has just rolled in over you and {player}: green lightning, and radiation for anyone caught outside.',
        ],
        // High-interest chem, RadAway/Rad-X, Stimpak, Addictol or strong alcohol use (mundane water/food filtered out).
        self::PLAYER_CONSUMED => [
            'label' => 'Sole Survivor uses a chem, RadAway, Stimpak or strong alcohol', 'rank' => 27, 'cooldown' => 600,
            'audience' => self::AUDIENCE_PARTY,
            'fact' => 'You have just watched {player} use {consumed}.',
        ],
    ];

    // RPG_COMMENTS keys and the event each names.
    public const ALIASES = [
        'levelup' => self::LEVEL_UP,
        'sleep' => 'woke_up',
        'location_changed' => 'location_entered',
        'player_consume' => self::PLAYER_CONSUMED,
    ];

    // The wording a slot takes when no value was given.
    private const FALLBACKS = [
        'player' => 'the Sole Survivor',
        'level' => 'a new level',
        'previous' => 'unknown',
        'hours' => 'a while',
        'name' => 'a new place',
        'destination' => 'their destination',
        'target' => 'something locked',
        'actor' => 'Someone in the party',
        'partner' => 'a companion',
        'exchange' => 'a few items changed hands',
        'item' => 'something',
        'object' => 'furniture nearby',
        'names' => 'Someone',
        'first' => 'someone',
        'second' => 'someone else',
        'location' => 'this place',
        'terminal' => 'a terminal',
        'crafted' => 'something',
        'station' => 'a workbench',
        'settlement' => 'the settlement',
        'gathered' => 'some plants',
        'addiction' => 'a chem',
        'used' => 'a switch',
        'perk' => 'a new perk',
        'illness' => 'an illness',
        'magazine' => 'a magazine',
        'speech' => 'try to talk someone round',
        'consumed' => 'a chem or aid item',
    ];

    /** The event an old name now stands for, or the value unchanged. */
    public static function canonical(mixed $event): mixed
    {
        return is_string($event) && isset(self::ALIASES[$event]) ? self::ALIASES[$event] : $event;
    }

    /** Whether the server comments on this event at all. */
    public static function has(mixed $event): bool
    {
        return is_string($event) && array_key_exists($event, self::EVENTS);
    }

    /** @return array{label: string, rank: int, cooldown: int, audience: string, fact: string} */
    public static function row(string $event): array
    {
        if (!self::has($event)) {
            throw new InvalidArgumentException("'{$event}' is not a game event that can get a comment.");
        }

        return self::EVENTS[$event];
    }

    /** The longest event cooldown, in seconds. */
    public static function longestCooldown(): int
    {
        return max(array_column(self::EVENTS, 'cooldown'));
    }

    /**
     * The fact the line is about, with its slots filled from $values. Values are untrusted text: control characters
     * become spaces, braces are dropped and each is cut to 80 characters.
     *
     * @param array<string, string|int> $values
     */
    public static function fact(string $event, array $values = []): string
    {
        // rtrim: a fact may end in an optional slot, such as a perk's description.
        return rtrim(self::slotted(self::row($event)['fact'], $values));
    }

    /**
     * $template with its slots filled and cleaned as fact() fills a catalog fact.
     *
     * @param array<string, string|int> $values
     */
    public static function slotted(string $template, array $values): string
    {
        $clean = [];
        foreach ($values as $slot => $value) {
            $text = trim((string) preg_replace('/[\x00-\x1F\x7F{}|]+/u', ' ', (string) $value));
            if ($text !== '') {
                $clean[$slot] = mb_substr($text, 0, 80);
            }
        }

        return (string) preg_replace_callback('/\{([a-z_]+)\}/', static fn (array $match): string
            => $clean[$match[1]] ?? self::FALLBACKS[$match[1]] ?? '', $template);
    }

    /**
     * Builds the full-dialogue-prompt comment cue for a world or overheard event comment.
     * The editable prompt wording wraps the event fact while keeping spoken-only and no-action rules fixed.
     */
    public static function commentDirective(string $promptKey, string $factText, string $template = ''): string
    {
        $wording = PromptDefaults::withComment(PromptDefaults::effective($promptKey), $factText);
        $suffix = ' Output spoken dialogue only. No actions.';
        return trim($wording . $suffix . ($template !== '' ? ' ' . $template : ''));
    }
}
