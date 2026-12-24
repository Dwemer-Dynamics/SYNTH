<?php

/**
 * Writes <background_life> for the responding NPC's prompt: what it thought, wrote in its diary and wrote to the player on
 * its own lately (BglInnerLife), whether the courier brought that letter and the player read it, and the player's newest
 * letter to it (BglLetters), whom it met lately and what they talked about (BglEncounters, BglConversation), and what it
 * did on its own with its caps put by and, for a merchant, that it may offer the player a deal (BglDrive, BglEconomy), so it
 * can bring that up when the player meets it again. Only entries of the request's
 * loaded save ancestry are read, so an earlier save hides later ones. Only a placed NPC that is the request's captured
 * target gets it, never the narrator, and only while Background Life is on. Any failure writes nothing and the turn goes
 * on without the section.
 */
declare(strict_types=1);

namespace Synth\Managers\BglManager;

use Synth\Core\Entities\System\BglActivity;
use Synth\Core\Entities\System\BglEncounter;
use Synth\Core\Entities\System\BglLife;
use Synth\Lib\Logger;
use Synth\Managers\ContextManager\AdventureJournal;
use Synth\Managers\ContextManager\HistorySources;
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
    private const MAX_LETTER = 600;
    private const MAX_TALK = 300;
    private const MET_SHOWN = 3;
    /** The player's letters looked through for the newest one that left. */
    private const SENT_READ = 5;
    private const ACTIVITY_SHOWN = 3;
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

            $db = \Synth\Bootstrap::db() ?? null;
            $entries = BglLife::entries($db, $owner['playthrough'], $owner['form_id'], $load, ['thought', 'diary', 'letter'], 12);
            // Events NPCs Learn About and BGL history switches can leave thoughts, diary, talks, trips or trades out of the prompt; stored rows stay.
            if (HistorySources::hides(HistorySources::BACKGROUND_THOUGHT)) {
                $entries = array_values(array_filter($entries, static fn (array $entry): bool => $entry['kind'] !== 'thought'));
            }
            if (HistorySources::hides(HistorySources::BACKGROUND_DIARY)) {
                $entries = array_values(array_filter($entries, static fn (array $entry): bool => $entry['kind'] !== 'diary'));
            }
            $letters = array_column(array_filter($entries, static fn (array $entry): bool => $entry['kind'] === 'letter'), 'id');

            $met = BglEncounter::forNpc($db, $owner['playthrough'], $owner['form_id'], $load,
                $owner['gamets'] - self::RECENT_DAYS * BglInnerLife::GAMETS_PER_DAY, self::MET_SHOWN);

            if (HistorySources::hides(HistorySources::BACKGROUND_TALK)) {
                $met = array_map(static fn (array $encounter): array => ['summary' => null] + $encounter, $met);
            }

            // Drive mode and the caps economy (BglDrive, BglEconomy): what it did lately, its purse and its shop.
            $since = $owner['gamets'] - self::RECENT_DAYS * BglInnerLife::GAMETS_PER_DAY;
            $done = BglActivity::recent($db, $owner['playthrough'], $owner['form_id'], $load, $since, self::ACTIVITY_SHOWN);
            if (HistorySources::hides(HistorySources::BACKGROUND_TRAVEL)) {
                $done = array_values(array_filter($done, static fn (array $row): bool => ($row['action'] ?? '') !== 'travel'));
            }
            if (HistorySources::hides(HistorySources::BACKGROUND_TRADE)) {
                $done = array_values(array_filter($done, static fn (array $row): bool => !in_array($row['action'] ?? '', ['buy', 'sell'], true)));
            }
            $rule = BglDrive::ruleOf(BglDrive::rules($db, $owner['playthrough']), $owner['form_id']);
            $trading = BglEconomy::enabled() && ($rule['drive'] !== 'none' || $rule['merchant'] !== 'none');
            $caps = $trading
                ? BglEconomy::purse($owner['playthrough'], $owner['form_id'], $rule, $load + ['gamets' => $owner['gamets']])['caps'] : null;

            return self::section($entries, BglLife::deliveryStates($db, $owner['playthrough'], $load, $letters),
                array_values(array_filter(BglLife::playerLetters($db, $owner['playthrough'], $owner['form_id'], $load, self::SENT_READ),
                    static fn (array $sent): bool => $sent['postage'] === 'sent')), $met, $owner['gamets'], $playerName,
                $done, $caps, $trading && $rule['merchant'] !== 'none' ? $rule['merchant'] : null,
                $rule['drive'] === 'none' || !BglDrive::enabled() ? ''
                    : BglDrive::home($db, $owner['playthrough'], $owner['form_id'], $owner['plugin']));
        } catch (Throwable $exception) {
            Logger::log(Logger::WARN, 'BglLifePrompt', 'The Background Life section was left out (' . $exception::class . ').');

            return '';
        }
    }

    /**
     * @param list<array{id: int, kind: string, title: ?string, body: string, location_name: string, gamets: int}> $entries newest first
     * @param array<int, string> $delivery the courier state of the NPC's letters (BglLife::deliveryStates)
     * @param list<array{body: string, gamets: int, arrives_gamets: int, read: bool}> $sent the player's letters to the NPC, newest first
     * @param list<array{with: string, with_form_id: ?string, place_name: string, gamets: int, summary: ?string}> $met newest first
     * @param list<array<string, mixed>> $done its activity (BglActivity::recent), newest first
     * @param int|null $caps its off-screen purse while the economy runs for it
     * @param string|null $shop the kind of shop it keeps while the economy runs
     * @param string $home where a driven NPC calls home; '' when it has none
     */
    private static function section(array $entries, array $delivery, array $sent, array $met, int $now, string $playerName,
        array $done = [], ?int $caps = null, ?string $shop = null, string $home = ''): string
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
                $letter = ['"' . self::escape((string) $entry['title']) . '" (' . $when($entry) . ')', $delivery[$entry['id']] ?? null];
            }
        }
        $received = $sent !== [] && $recent($sent[0], self::LETTER_DAYS) ? $sent[0] : null;
        if ($thoughts === [] && $diary === null && $letter === null && $received === null && $met === [] && $done === []
            && $caps === null) {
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
            $body .= "\nYou wrote {$player} a letter, {$letter[0]}. " . match ($letter[1]) {
                'read' => 'A courier brought it to them and they have read it.',
                'delivered' => 'A courier brought it to them; they may not have read it yet.',
                default => 'It has not reached them; do not assume they read it.',
            };
        }
        foreach ($met as $encounter) {
            $where = ($journal->dateTimeOf($encounter['gamets']) ?? 'recently')
                . ($encounter['place_name'] === '' ? '' : ', at ' . self::escape($encounter['place_name']));
            $body .= "\n" . ($encounter['with_form_id'] === null
                ? "You ran into {$player} ({$where})."
                : 'You met ' . self::escape($encounter['with']) . " ({$where})"
                    . ($encounter['summary'] === null ? '.' : '; you talked: ' . self::escape(mb_substr($encounter['summary'], 0,
                        self::MAX_TALK, 'UTF-8'))));
        }
        // Reserve the purse, trade rules and player letter before admitting optional history.
        $tail = $home === '' ? '' : "\nYou call " . self::escape($home) . ' home.';
        if ($caps !== null) {
            $tail .= "\nCaps you have put by on your own: about {$caps}.";
        }
        if ($shop !== null) {
            $tail .= "\nYou keep a {$shop} shop. If {$player} wants to trade, you may offer them a deal on something you really carry "
                . "(Barter); {$player} decides, and nothing changes hands without their yes.";
        }
        if ($received !== null) {
            $tail .= "\n" . ($received['read']
                ? "{$player} wrote you a letter (" . ($journal->dateTimeOf($received['gamets']) ?? 'recently') . '), which you have read: "'
                    . self::escape(mb_substr($received['body'], 0, self::MAX_LETTER, 'UTF-8')) . '"'
                : "{$player} has sent you a letter that you have not read yet; you do not know what it says.");
        }

        $heading = "\nWhat you did on your own lately, newest first:";
        foreach ($done as $row) {
            if ($row['status'] === 'done' && in_array($row['action'], ['buy', 'sell'], true)) {
                $text = BglEconomy::recordedDeal($row);
                if ($text === '') {
                    continue;
                }
            } else {
                $text = BglDrive::describe($row);
            }
            // Keep totals and their quantities together at the prompt boundary.
            $line = $heading . "\n- (" . ($journal->dateTimeOf($row['gamets']) ?? 'recently') . ') ' . self::escape($text);
            if (strlen($body . $line . $tail) > self::MAX_BYTES) {
                break;
            }
            $body .= $line;
            $heading = '';
        }
        $body .= $tail;

        // Never displace letters or split a price. These category rates apply only to off-screen NPC purchases.
        if ($caps !== null && isset(BglEconomy::MERCHANTS[$shop])) {
            $rates = array_map(static fn (string $kind): string => BglEconomy::GOODS_NAMES[$kind] . ' '
                . BglEconomy::buyPrice($kind), BglEconomy::MERCHANTS[$shop]);
            $line = "\nYour current selling rates to other NPCs only (caps per unit). These imply no stock or player quote. "
                . implode(', ', $rates) . '.';
            if (strlen($body . $line) <= self::MAX_BYTES) {
                $body .= $line;
            }
        }

        return "\n\n<background_life>\n" . mb_strcut($body, 0, self::MAX_BYTES, 'UTF-8') . "\n</background_life>";
    }

    private static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }
}
