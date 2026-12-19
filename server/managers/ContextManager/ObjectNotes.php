<?php

/**
 * Short notes on what a seen object is for, so an NPC knows what a workbench or station does and not only its name
 * (chevo's VisionManager/ObjectNotes, Fallout 4 fixtures).
 *
 * A loose item takes its stored description (ItemDescriptionDao, authored text first), matched on its game name.
 * Furniture, terminals, activators and containers take a built-in note matched on whole words of their game name; the
 * longest fragment wins. People, creatures and doors get no note. Notes are at most MAX_CHARS long, and any failure gives
 * no note.
 */
declare(strict_types=1);

namespace Synth\Managers\ContextManager;

use Synth\Core\DbManager\Dao\ItemDescriptionDao;
use Throwable;

final class ObjectNotes
{
    public const MAX_CHARS = 100;

    private const TERMINAL = 'a computer; may hold logs or control locks and turrets';

    /** Name fragment (lower case, whole words) => what the object is for. Sorted longest first before matching. */
    private const FIXTURES = [
        'weapons workbench' => 'used to build and modify weapons',
        'weapon workbench' => 'used to build and modify weapons',
        'armor workbench' => 'used to build and modify armor and clothing',
        'chemistry station' => 'used to make chems, medicine, explosives and mines',
        'cooking station' => 'used to cook food and purify water',
        'power armor station' => 'used to repair and modify power armor',
        'scavenging station' => 'a settler works here to gather junk for the settlement',
        'workshop' => 'the settlement workbench; used to build and manage the settlement',
        'workbench' => 'used to craft or modify gear',
        'sleeping bag' => 'for sleeping',
        'mattress' => 'for sleeping',
        'bed' => 'for sleeping',
        'chair' => 'a seat',
        'bench' => 'a seat',
        'stool' => 'a seat',
        'terminal' => self::TERMINAL,
        'water pump' => 'pumps clean water for a settlement',
        'generator' => 'makes power for nearby lights and machines',
        'recruitment radio beacon' => 'broadcasts to draw new settlers to the settlement',
        'jukebox' => 'plays music',
        'nuka-cola machine' => 'a vending machine for Nuka-Cola',
        'vending machine' => 'a machine that sells or holds snacks and drinks',
        'safe' => 'a locked box for valuables',
        'footlocker' => 'a trunk for storing belongings',
        'ammo box' => 'a box that may hold ammunition',
        'toolbox' => 'a box that may hold tools and junk',
        'steamer trunk' => 'a trunk for storing belongings',
        'desk' => 'a work desk; its drawers may hold papers or supplies',
        'filing cabinet' => 'holds papers and records',
        'refrigerator' => 'used to keep food; may still hold some',
        'mannequin' => 'displays a set of clothing or armor',
        'weapon rack' => 'holds weapons on display',
    ];

    private const FIXTURE_KINDS = ['furniture', 'terminal', 'activator', 'container'];

    /**
     * The note for one cleaned in_sight tag, or null when there is none.
     *
     * @param array<string, mixed> $tag A tag as NpcPerception::clean() returns it.
     */
    public static function noteFor(array $tag, ?object $db = null): ?string
    {
        try {
            $kind = $tag['kind'] ?? null;
            $name = $tag['display_name'] ?? null;
            if (!is_string($name) || $name === '') {
                return null;
            }
            if ($kind === 'item') {
                $text = ItemDescriptionDao::current($db)->combinedDescriptionByName($name);

                return is_string($text) ? self::short($text) : null;
            }
            if (!in_array($kind, self::FIXTURE_KINDS, true)) {
                return null;
            }
            $fixtures = self::FIXTURES;
            uksort($fixtures, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
            $lower = mb_strtolower($name, 'UTF-8');
            foreach ($fixtures as $fragment => $note) {
                if (preg_match('/(?<![\p{L}\p{N}])' . preg_quote($fragment, '/') . '(?![\p{L}\p{N}])/u', $lower) === 1) {
                    return $note;
                }
            }

            return $kind === 'terminal' ? self::TERMINAL : null;
        } catch (Throwable) {
            return null;
        }
    }

    /** Stored text as one plain line of at most MAX_CHARS characters, or null when nothing is left. */
    private static function short(string $text): ?string
    {
        if (preg_match('//u', $text) !== 1) {
            return null;
        }
        $text = trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[\p{C}<>\[\]{}`]+/u', ' ', $text)));
        if ($text === '') {
            return null;
        }
        if (mb_strlen($text, 'UTF-8') <= self::MAX_CHARS) {
            return $text;
        }

        return rtrim(mb_substr($text, 0, self::MAX_CHARS - 1, 'UTF-8')) . '…';
    }
}
