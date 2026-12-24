<?php

/**
 * Tells which history sources an event belongs to when the event type alone does not say, so "Events NPCs Learn About"
 * (EVENT_TYPE_FILTER) can switch off NPC actions, the player's actions, travel, and waiting on their own. A hidden source
 * only leaves the prompt: its rows stay stored and show again when it is switched back on. Background Life and the NPC
 * editor's notes are not event rows; their own prompt sections ask hides().
 */
declare(strict_types=1);

namespace Synth\Managers\ContextManager;

use Synth\Core\DbManager\Dao\HistoryEventDao;
use Synth\Managers\ConfigManager\ConfigManager;

final class HistorySources
{
    public const NPC_ACTION = 'npc_action';
    public const PLAYER_ACTION = 'player_action';
    public const TRAVEL = 'travel';
    public const WAITING = 'waiting';
    public const BACKGROUND_THOUGHT = 'bgl_thought';
    public const BACKGROUND_TALK = 'bgl_talk';
    public const BACKGROUND_TRAVEL = 'bgl_travel';
    public const BACKGROUND_DIARY = 'bgl_diary';
    public const BACKGROUND_TRADE = 'bgl_trade';
    public const EDITOR_NOTE = 'editor_note';

    private const BGL_SETTING_SWITCHES = [
        self::BACKGROUND_TRAVEL => 'BGL_HISTORY_TRAVEL',
        self::BACKGROUND_DIARY => 'BGL_HISTORY_DIARY',
        self::BACKGROUND_TRADE => 'BGL_HISTORY_TRADE',
    ];
    private const BGL_EVENT_TYPES = [
        'bgl.travel' => self::BACKGROUND_TRAVEL,
        'bgl.diary' => self::BACKGROUND_DIARY,
        'bgl.trade' => self::BACKGROUND_TRADE,
    ];
    private const ROW_SOURCES = [
        self::NPC_ACTION,
        self::PLAYER_ACTION,
        self::TRAVEL,
        self::WAITING,
        self::BACKGROUND_TRAVEL,
        self::BACKGROUND_DIARY,
        self::BACKGROUND_TRADE,
    ];
    private const WAITING_TYPES = ['info_timeforward', 'waitstart', 'waitstop'];
    // World events whose actor did it. Any other world event's actor is who the player acted on.
    private const ACTOR_KINDS = ['furniture_used', 'item_picked_up', 'downed'];
    private const VR_WAITING = '/^(?:sleep|wait)_(?:completed|interrupted)$/D';

    /** Whether the player switched this source off, via its dedicated BGL history switch or EVENT_TYPE_FILTER. */
    public static function hides(string $source): bool
    {
        if (isset(self::BGL_SETTING_SWITCHES[$source])
            && ConfigManager::shared()->effective(self::BGL_SETTING_SWITCHES[$source]) === false) {
            return true;
        }
        $stored = ConfigManager::shared()->effective('EVENT_TYPE_FILTER');

        return in_array($source, self::parse(is_string($stored) ? $stored : ''), true);
    }

    /**
     * The event types and sources in a stored comma list, in lower case.
     *
     * @return list<string>
     */
    public static function parse(string $list): array
    {
        return array_values(array_filter(array_map('trim', explode(',', strtolower($list))), static fn (string $type): bool => $type !== ''));
    }

    /**
     * The rows without the hidden event types and sources, in their order and with their keys.
     *
     * @param array<int, array<string, mixed>> $rows
     * @param list<string> $hidden parse()
     * @return array<int, array<string, mixed>>
     */
    public static function visible(?object $db, array $rows, array $hidden): array
    {
        foreach (self::BGL_SETTING_SWITCHES as $source => $setting) {
            if (!in_array($source, $hidden, true) && ConfigManager::shared()->effective($setting) === false) {
                $hidden[] = $source;
            }
        }
        if ($hidden === []) {
            return $rows;
        }
        $rows = array_filter($rows, static fn (array $row): bool => !in_array(strtolower((string) ($row['type'] ?? '')), $hidden, true));
        $sources = array_intersect(self::ROW_SOURCES, $hidden);
        if ($sources === [] || $rows === []) {
            return $rows;
        }
        $world = $db === null ? [] : NativeHistoryFold::worldInputs($db, array_values($rows));
        $waits = $db === null ? [] : self::smartWaits($db, $rows);

        return array_filter($rows, static function (array $row) use ($world, $waits, $sources): bool {
            $id = (int) ($row['history_event_id'] ?? 0);

            return !in_array(self::sourceOf($row, $world[$id] ?? null, isset($waits[$id])), $sources, true);
        });
    }

    /**
     * The source of one row, or null for a row that is told by its type (speech, quests, books and so on).
     *
     * @param array<string, mixed> $row
     * @param array{player: array<string, mixed>, input: array<string, mixed>}|null $world the row's NativeHistoryFold::worldInputs() entry
     */
    public static function sourceOf(array $row, ?array $world, bool $smartWait = false): ?string
    {
        $type = strtolower((string) ($row['type'] ?? ''));
        $text = (string) ($row['data'] ?? '');
        if (isset(self::BGL_EVENT_TYPES[$type])) {
            return self::BGL_EVENT_TYPES[$type];
        }
        if (in_array($type, self::WAITING_TYPES, true)) {
            return self::WAITING;
        }
        if ($type === 'player_consume') {
            return self::PLAYER_ACTION;
        }
        if ($type === 'infoaction') {
            // A memory the server wrote into the history is a memory, not something anyone did.
            if (($row['subtype'] ?? '') === 'MEMORY' || (str_starts_with($text, '#') && str_contains($text, 'MEMORY'))) {
                return null;
            }

            return $smartWait || str_contains($text, '(Time passes without anyone') ? self::WAITING : self::NPC_ACTION;
        }
        if ($type !== 'world_event' || $world === null) {
            return null;
        }
        $input = $world['input'];
        $kind = (string) ($input['kind'] ?? '');
        if ($kind === 'fast_travel') {
            return self::TRAVEL;
        }
        if ($kind === 'mod_event') {
            // The VR client reports the end of a wait or sleep as its own mod event. Lines from other mods have their own switch.
            return ($input['source'] ?? '') === 'synthvr' && preg_match(self::VR_WAITING, (string) ($input['name'] ?? '')) === 1
                ? self::WAITING : null;
        }
        $actor = is_array($input['actor'] ?? null) ? $input['actor'] : null;
        $byNpc = $actor !== null && in_array($kind, self::ACTOR_KINDS, true)
            && [$actor['form_id'] ?? null, $actor['origin_plugin'] ?? null]
                !== [$world['player']['form_id'] ?? null, $world['player']['origin_plugin'] ?? null];

        return $byNpc ? self::NPC_ACTION : self::PLAYER_ACTION;
    }

    /**
     * The history event ids that hold the narrator's account of a skipped wait. A failed read finds none.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, int>
     */
    private static function smartWaits(object $db, array $rows): array
    {
        $ids = array_column(array_filter($rows, static fn (array $row): bool => ($row['type'] ?? '') === 'infoaction'), 'history_event_id');
        try {
            return array_flip(HistoryEventDao::current($db)->smartWaitIds($ids));
        } catch (\Throwable $error) {
            error_log('[HistorySources] wait rows unreadable (' . $error::class . '); they count as NPC actions');

            return [];
        }
    }
}
