<?php

/**
 * Writes <nearby_public_profiles> for the answering NPC's prompt: the public summary and public appearance an author gave
 * the other saved NPCs standing nearby, so the NPC knows what everyone knows about them (chevo's
 * ContextManager/NearbyPublicProfiles).
 *
 * Only an author opts an NPC in, by filling core_npc.public_summary or public_appearance in the NPC editor; nothing else
 * writes them and no private field (biography, appearance, personality, memories) is read here. Only the answering NPC's
 * ordinary answer to the player gets the section: never the narrator, a spectated NPC turn or a Background Life run (which
 * never builds this prompt). Only the first SCAN_MAX actor_states rows are read and at most MAX_ACTORS actors are
 * resolved. A row counts only when it is not the player, the answering NPC, a disabled or runtime (0xFF) actor, and its
 * exact form ID, plugin and playthrough resolve to exactly one saved NPC that no other row resolves to; never by name.
 * A text longer than its column is left out, never cut, and the whole section keeps to MAX_TOTAL_CHARS of encoded JSON.
 * No model call; nothing is stored. Any failure writes nothing and the turn goes on without the section.
 */
declare(strict_types=1);

namespace Synth\Managers\ContextManager;

use Synth\Core\DbManager\Dao\NpcDao;
use Throwable;

final class NearbyPublicProfiles
{
    // The column lengths of core_npc; a longer text is left out, never shortened.
    public const SUMMARY_MAX_CHARS = 240;
    public const APPEARANCE_MAX_CHARS = 480;
    // actor_states rows read, and actors resolved, however long the list is.
    private const SCAN_MAX = 16;
    private const MAX_ACTORS = 8;
    // Characters of encoded JSON rows for the whole section; an actor that no longer fits is left out.
    private const MAX_TOTAL_CHARS = 2400;
    private const JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;
    // Player-initiated turns: the answering NPC replies directly to the player.
    private const PLAYER_TURNS = ['inputtext', 'inputtext_s', 'input_audio'];

    /**
     * @param array<string, mixed> $targetIdentity the answering NPC's captured identity
     * @param array<string, mixed> $playerIdentity
     * @param list<array<string, mixed>> $actorStates this turn's captured actor states
     */
    public static function forCurrentRequest(array $targetIdentity, array $playerIdentity, array $actorStates): string
    {
        try {
            if (Spectator::npcTurn() || !in_array(\Synth\Bootstrap::gameRequest()[0] ?? '', self::PLAYER_TURNS, true)
                || !function_exists('synth_protocol_current_speech_role') || synth_protocol_current_speech_role() !== 'npc'
                || synth_protocol_response_is_narrator()) {
                return '';
            }

            return self::section($targetIdentity, $playerIdentity, $actorStates, NpcDao::current()->publicProfilesByActor(...));
        } catch (Throwable $exception) {
            \Synth\Lib\Logger::log(\Synth\Lib\Logger::WARN, 'NearbyPublicProfiles',
                'Nearby public profiles were not read (' . $exception::class . ').');

            return '';
        }
    }

    /**
     * The section for these actor states, or '' when no nearby NPC has public text. Kept apart from the request gates so
     * the identity rules can be checked with any lookup.
     *
     * @param callable(string, string, string): list<array<string, mixed>> $lookup up to two saved NPC rows of an exact actor
     */
    public static function section(array $targetIdentity, array $playerIdentity, array $actorStates, callable $lookup): string
    {
        $playthrough = $targetIdentity['playthrough_id'] ?? null;
        if (!is_string($playthrough) || $playthrough === '') {
            return '';
        }
        $skip = [self::key($targetIdentity) => true, self::key($playerIdentity) => true];
        // Each row's saved NPC, and how many rows reached it: two rows that are one NPC are both left out.
        $found = [];
        $counts = [];
        $resolved = 0;
        foreach (array_slice($actorStates, 0, self::SCAN_MAX) as $state) {
            $actor = is_array($state) && is_array($state['actor'] ?? null) ? $state['actor'] : null;
            $formId = strtoupper(trim(strval($actor['form_id'] ?? '')));
            $plugin = trim(strval($actor['origin_plugin'] ?? ''));
            $key = $actor === null ? '' : self::key($actor);
            if ($key === '' || isset($skip[$key]) || ($state['disabled'] ?? null) !== false || ($actor['playthrough_id'] ?? null) !== $playthrough
                || preg_match('/^0X[0-9A-F]{8}$/', $formId) !== 1 || $formId === '0X00000014' || str_starts_with($formId, '0XFF') || $plugin === '') {
                continue;
            }
            $skip[$key] = true;
            if (++$resolved > self::MAX_ACTORS) {
                break;
            }
            $rows = $lookup(strval($actor['form_id']), $plugin, $playthrough);
            if (count($rows) !== 1) {
                continue;
            }
            $npcId = intval($rows[0]['id'] ?? 0);
            $counts[$npcId] = ($counts[$npcId] ?? 0) + 1;
            $found[] = ['npc' => $npcId, 'row' => $rows[0], 'name' => trim(strval($actor['display_name'] ?? ''))];
        }

        $profiles = [];
        $total = 0;
        foreach ($found as $entry) {
            if ($counts[$entry['npc']] !== 1) {
                continue;
            }
            $summary = self::oneLine($entry['row']['public_summary'] ?? null, self::SUMMARY_MAX_CHARS);
            $appearance = self::oneLine($entry['row']['public_appearance'] ?? null, self::APPEARANCE_MAX_CHARS);
            if ($summary === '' && $appearance === '') {
                continue;
            }
            $name = self::oneLine($entry['name'], 128) ?: self::oneLine($entry['row']['npc_name'] ?? null, 128);
            $profile = array_filter(['name' => $name, 'summary' => $summary, 'appearance' => $appearance], static fn (string $text): bool => $text !== '');
            $length = mb_strlen(strval(json_encode($profile, self::JSON_FLAGS)));
            if ($total + $length > self::MAX_TOTAL_CHARS) {
                continue;
            }
            $total += $length;
            $profiles[] = $profile;
        }
        if ($profiles === []) {
            return '';
        }

        return "\n\n<nearby_public_profiles>\n" . json_encode($profiles, self::JSON_FLAGS) . "\n</nearby_public_profiles>\n"
            . 'What is commonly known about people nearby; do not treat it as private knowledge.';
    }

    /** The exact identity key (form ID, plugin, playthrough) of a captured actor, or '' without a form ID. */
    private static function key(array $identity): string
    {
        $formId = strtoupper(trim(strval($identity['form_id'] ?? '')));

        return $formId === '' ? '' : $formId . '|' . strtolower(trim(strval($identity['origin_plugin'] ?? ''))) . '|'
            . strval($identity['playthrough_id'] ?? '');
    }

    /**
     * The text trimmed on one line, or '' when blank, not valid UTF-8 or longer than $maxChars. Format characters are
     * removed and every run of white space or control characters is one space.
     */
    private static function oneLine(mixed $text, int $maxChars): string
    {
        if (!is_string($text) || !mb_check_encoding($text, 'UTF-8') || mb_strlen($text) > $maxChars) {
            return '';
        }
        $line = preg_replace(['/\p{Cf}+/u', '/[\s\p{Z}\p{Cc}]+/u'], ['', ' '], $text);

        return is_string($line) ? trim($line) : '';
    }
}
