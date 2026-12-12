<?php

/**
 * Writes <background_life> for the responding NPC's prompt: what it thought, wrote in its diary and wrote to the player on
 * its own lately (BglInnerLife), so it can bring that up when the player meets it again. Only entries of the request's
 * loaded save ancestry are read, so an earlier save hides later ones. Only a placed NPC that is the request's captured
 * target gets it, never the narrator, and only while Background Life is on. Any failure writes nothing and the turn goes
 * on without the section.
 */
declare(strict_types=1);

namespace Synth\Managers\BglManager;

use Synth\Core\Entities\System\BglLife;
use Synth\Lib\Logger;
use Synth\Managers\ContextManager\AdventureJournal;
use Synth\Managers\NpcTaskManager\NpcTaskActions;
use Throwable;

final class BglLifePrompt
{
    // Entries older than this many game days are left out; a letter stays longer, since it may still be travelling.
    private const RECENT_DAYS = 3;
    private const LETTER_DAYS = 7;
    private const THOUGHTS_SHOWN = 3;
    private const MAX_THOUGHT = 400;
    private const MAX_DIARY = 800;
    private const MAX_BYTES = 2400;

    public static function forCurrentRequest(): string
    {
        try {
            if (!BglRoster::enabled() || (function_exists('synth_protocol_response_is_narrator') && synth_protocol_response_is_narrator())) {
                return '';
            }
            $owner = NpcTaskActions::owner(null);
            if ($owner === null || strcasecmp($owner['name'], trim(strval(\Synth\Bootstrap::config('SYNTH_NAME') ?? ''))) !== 0) {
                return '';
            }
            $event = \Synth\Bootstrap::requestEvent()['json'] ?? [];
            $load = ['session_id' => strval($event['session_id'] ?? ''), 'generation' => intval($event['generation'] ?? 0),
                'sequence' => intval($event['context_sequence'] ?? 0)];
            if ($load['session_id'] === '' || $load['generation'] <= 0 || $load['sequence'] <= 0) {
                return '';
            }
            $player = \Synth\Bootstrap::config('SYNTH_PLAYER_IDENTITY');
            $playerName = trim(strval(is_array($player) ? ($player['display_name'] ?? '') : '')) ?: 'the player';

            return self::section(BglLife::entries(\Synth\Bootstrap::db() ?? null, $owner['playthrough'], $owner['form_id'], $load,
                ['thought', 'diary', 'letter'], 12), $owner['gamets'], $playerName);
        } catch (Throwable $exception) {
            Logger::log(Logger::WARN, 'BglLifePrompt', 'The Background Life section was left out (' . $exception::class . ').');

            return '';
        }
    }

    /** @param list<array{kind: string, title: ?string, body: string, location_name: string, gamets: int}> $entries newest first */
    private static function section(array $entries, int $now, string $playerName): string
    {
        $journal = new AdventureJournal();
        $recent = static fn (array $entry, int $days): bool => $now <= 0
            || $now - $entry['gamets'] <= $days * BglInnerLife::GAMETS_PER_DAY;
        $when = static fn (array $entry): string => ($journal->dateTimeOf($entry['gamets']) ?? 'recently')
            . ($entry['location_name'] === '' ? '' : ', at ' . self::escape($entry['location_name']));
        $thoughts = [];
        $diary = null;
        $letter = null;
        foreach ($entries as $entry) {
            if ($entry['kind'] === 'thought' && count($thoughts) < self::THOUGHTS_SHOWN && $recent($entry, self::RECENT_DAYS)) {
                $thoughts[] = '- (' . $when($entry) . ') ' . self::escape(mb_substr($entry['body'], 0, self::MAX_THOUGHT, 'UTF-8'));
            } elseif ($entry['kind'] === 'diary' && $diary === null && $recent($entry, self::RECENT_DAYS)) {
                $diary = '(' . $when($entry) . ') ' . self::escape(mb_substr($entry['body'], 0, self::MAX_DIARY, 'UTF-8'));
            } elseif ($entry['kind'] === 'letter' && $letter === null && $recent($entry, self::LETTER_DAYS)) {
                $letter = '"' . self::escape((string) $entry['title']) . '" (' . $when($entry) . ')';
            }
        }
        if ($thoughts === [] && $diary === null && $letter === null) {
            return '';
        }
        $player = self::escape($playerName);
        $body = "What you thought and did on your own lately, while {$player} was not with you. It is your own memory: "
            . "{$player} does not know it unless you tell them.";
        if ($thoughts !== []) {
            $body .= "\nYour recent thoughts, newest first:\n" . implode("\n", $thoughts);
        }
        if ($diary !== null) {
            $body .= "\nYour latest diary entry {$diary}";
        }
        if ($letter !== null) {
            $body .= "\nYou wrote {$player} a letter, {$letter}. It has not reached them; do not assume they read it.";
        }

        return "\n\n<background_life>\n" . mb_strcut($body, 0, self::MAX_BYTES, 'UTF-8') . "\n</background_life>";
    }

    private static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }
}
