<?php

// BglEncounters: Background Life NPCs meeting each other and the player in the world (CHIM 4 parity: chevo's encounters and
// the people a staying NPC finds near it, for Fallout 4). After each position read, two roster NPCs whose newest samples put
// them in one place are a meeting, and a roster NPC that comes near the player is one with the player. Each is stored once
// per pair and ENCOUNTER_GAP_HOURS game hours in core_bgl_encounter, and a meeting of two NPCs teaches both that they met
// (gameplay World Knowledge). No model call; BglConversation may then write what the two said. Rules: README.md.

declare(strict_types=1);

namespace Synth\Managers\BglManager;

use Synth\Core\Entities\System\BglEncounter;
use Synth\Core\Entities\System\BglLife;
use Synth\Managers\WorldKnowledgeManager\GameplayLearning;
use Synth\Managers\NpcTaskManager\NpcTaskActions;

/** Finds and stores the meetings the newest position samples show. */
final class BglEncounters
{
    // Two NPCs outdoors in one worldspace meet within this many game units of each other (2D); indoors, in one cell.
    public const RADIUS = 1500.0;
    // Game hours before the same two (or an NPC and the player) can meet again.
    public const ENCOUNTER_GAP_HOURS = 12;

    /** Whether meetings are recorded: BGL_ENCOUNTERS (off by default) with Background Life on. */
    public static function enabled(): bool
    {
        return BglRoster::enabled() && BglRoster::setting('BGL_ENCOUNTERS') === true;
    }

    /**
     * Stores the meetings the playthrough's newest samples show and returns how many. Only samples read in the last two
     * tracking intervals count, so two NPCs read hours apart never meet. Two NPCs that are both near the player are the
     * player's own scene and are left out; an NPC near the player meets the player when its sample before was not near.
     */
    public static function detect(string $sessionId, string $playthroughId): int
    {
        $load = BglLife::load(null, $sessionId, $playthroughId);
        if ($load === null || $load['gamets'] <= 0) {
            return 0;
        }
        $newest = [];
        $before = [];
        foreach (BglEncounter::recentSamples(null, $playthroughId, 2 * BglRoster::trackSeconds()) as $row) {
            if ((int) $row['rank'] === 1) {
                $newest[(string) $row['npc_form_id']] = $row;
            } else {
                $before[(string) $row['npc_form_id']] = $row;
            }
        }
        $present = array_values(array_filter($newest, static fn (array $row): bool => self::flag($row['fresh']) && !self::flag($row['dead'])));
        $gap = (int) round(self::ENCOUNTER_GAP_HOURS * NpcTaskActions::GAMETS_PER_HOUR);
        $talk = BglConversation::enabled();
        $dayStart = intdiv($load['gamets'], BglInnerLife::GAMETS_PER_DAY) * BglInnerLife::GAMETS_PER_DAY;
        $player = trim($load['player']) !== '' ? mb_substr(trim($load['player']), 0, 128, 'UTF-8') : 'the Sole Survivor';
        $stored = 0;
        foreach ($present as $index => $npc) {
            $formId = (string) $npc['npc_form_id'];
            $previous = $before[$formId] ?? null;
            if (self::flag($npc['loaded']) && ($previous === null || !self::flag($previous['loaded']))
                && BglEncounter::record(null, $playthroughId, $load, $formId, (string) $npc['npc_name'], null, $player, self::place($npc),
                    $gap, false, $dayStart, 0) !== null) {
                $stored++;
            }
            foreach (array_slice($present, $index + 1) as $other) {
                if ((self::flag($npc['loaded']) && self::flag($other['loaded'])) || !self::together($npc, $other)) {
                    continue;
                }
                $met = BglEncounter::record(null, $playthroughId, $load, $formId, (string) $npc['npc_name'], (string) $other['npc_form_id'],
                    (string) $other['npc_name'], self::place($npc), $gap, $talk, $dayStart, BglConversation::perDay());
                if ($met !== null) {
                    $stored++;
                    GameplayLearning::metInBackground(null, $playthroughId, $load['gamets'], (string) $npc['npc_name'],
                        (string) $other['npc_name']);
                }
            }
        }

        return $stored;
    }

    /** Whether two samples put their NPCs in one place: the same interior cell, or near each other in one worldspace. */
    private static function together(array $left, array $right): bool
    {
        $interior = self::flag($left['interior']);
        if ($interior !== self::flag($right['interior'])) {
            return false;
        }
        if ($interior) {
            return $left['cell_form_id'] !== null && $left['cell_form_id'] === $right['cell_form_id'];
        }

        return $left['worldspace_form_id'] !== null && $left['worldspace_form_id'] === $right['worldspace_form_id']
            && hypot((float) $left['x'] - (float) $right['x'], (float) $left['y'] - (float) $right['y']) <= self::RADIUS;
    }

    /** The place a sample names: its location, else its cell, else its worldspace. */
    private static function place(array $row): string
    {
        foreach (['location_name', 'cell_name', 'worldspace_name'] as $column) {
            $name = trim((string) ($row[$column] ?? ''));
            if ($name !== '') {
                return $name;
            }
        }

        return '';
    }

    /** A boolean column as either PostgreSQL driver returns it. */
    private static function flag(mixed $value): bool
    {
        return $value === true || $value === 't' || $value === 1 || $value === '1';
    }
}
