<?php

/**
 * Tells whether the answering NPC is drunk, read from the drinks SYNTH had it take, and writes its <drunk> prompt section.
 *
 * A drink is one Consume action of that NPC whose result succeeded (the game consumes one item per action), read
 * through its funccall history row over the loaded save's saved history scopes, so a rollback takes the state back with
 * the history. An NPC gets drunk when NPC_DRUNK_DRINKS alcoholic drinks fall within NPC_DRUNK_WINDOW_HOURS game hours,
 * and stays drunk for NPC_DRUNK_DURATION_HOURS game hours after its last drink; a drink taken while drunk keeps it drunk
 * longer. A death or a return from the dead (context.actor_events) after that drink sobers it. Nothing is stored and no
 * model is called. Any failure counts as sober.
 *
 * SYNTH's item descriptions carry no tags, so a drink is alcohol when its name holds a whole word such as beer, whiskey
 * or Gwinnett (English names only).
 *
 * The prompt, voice and optional flat idle use one request-local result.
 */
declare(strict_types=1);

namespace Synth\Managers\CharacterManager;

use Synth\Core\DbManager\Dao\ActionIntentDao;
use Synth\Core\DbManager\Dao\ActorEventBatchDao;
use Synth\Core\DbManager\Dao\NpcScheduleDao;
use Synth\Lib\Logger;
use Synth\Managers\PromptManager\PromptDefaults;
use Throwable;

final class DrunkState
{
    public const GAMETS_PER_HOUR = NpcScheduleDao::GAMETS_PER_DAY / 24;
    public const STUMBLE_CAPABILITY = 'npc.drunk_stumble.v1';

    /** Only the resolved answering NPC may carry its existing expiry. Never start a new timer at playback. */
    public static function stumbleUntil(array $event, array $line, array $speaker): ?int
    {
        $laneOk = ($event['runtime_variant'] ?? '') === 'flat'
            || (($event['runtime_variant'] ?? '') === 'vr' && ($event['runtime_version'] ?? '') === '1.2.72');
        if (($event['protocol_version'] ?? null) !== 2 || !$laneOk
            || !in_array(self::STUMBLE_CAPABILITY, $event['capabilities'] ?? [], true)
            || ($line['speech_role'] ?? '') !== 'npc' || isset($speaker['kind'])
            || !isset($speaker['form_id'], $speaker['display_name'])) {
            return null;
        }

        try {
            $name = trim(strval(\Synth\Bootstrap::config('SYNTH_NAME') ?? ''));
            if ($name === '' || strcasecmp($name, trim($speaker['display_name'])) !== 0
                || \Synth\Managers\ConfigManager\ConfigManager::shared()->effective('NPC_DRUNK_STUMBLE') !== true) {
                return null;
            }
            $hours = self::currentHoursLeft();
            $now = intval(\Synth\Bootstrap::gameRequest()[2] ?? 0);
            if ($now <= 0 || $hours === null || !is_finite($hours) || $hours <= 0 || $hours > 24) {
                return null;
            }

            $until = $now + (int) round($hours * self::GAMETS_PER_HOUR);
            return $until > $now && $until <= 9007199254740991 ? $until : null;
        } catch (Throwable $exception) {
            Logger::log(Logger::WARN, 'DrunkState', 'Skipped optional stumble (' . $exception::class . ').');
            return null;
        }
    }

    // The newest drinks read; an NPC that drank more within a day is drunk either way.
    private const MAX_EVENTS = 40;
    // Game hours of drinks read before the window: a longer bout kept topped up still counts from its start.
    private const LOOKBACK_HOURS = 24;
    // Whole words that mark a Fallout drink as alcohol.
    private const NAME_PATTERN = '/\b(beer|whiskey|vodka|wine|bourbon|scotch|rum|moonshine|brandy|gin|ale|lager|nukashine|gwinnett|ballistic bock)\b/iu';
    // The settings and their defaults and ranges (game hours for the last two).
    private const SETTINGS = [
        'drinks' => ['NPC_DRUNK_DRINKS', 3, 1, 20],
        'window' => ['NPC_DRUNK_WINDOW_HOURS', 2, 1, 24],
        'duration' => ['NPC_DRUNK_DURATION_HOURS', 4, 1, 24],
    ];

    /**
     * The <drunk> section for the current v2 request's answering NPC; '' for the narrator, another speaker, a sober NPC,
     * with the setting off or on any failure.
     */
    public static function forCurrentRequest(): string
    {
        return self::currentHoursLeft() === null ? '' : "\n\n<drunk>\n" . self::describe() . "\n</drunk>";
    }

    /**
     * The game hours the current v2 request's answering NPC stays drunk, or null for the narrator, a sober NPC, with the
     * setting off or on any failure. Read once per request: the prompt and the speech plan share it.
     */
    public static function currentHoursLeft(): ?float
    {
        $event = \Synth\Bootstrap::requestEvent()['json'] ?? null;
        $requestId = is_array($event) ? strval($event['request_id'] ?? '') : '';
        $name = trim(strval(\Synth\Bootstrap::config('SYNTH_NAME') ?? ''));
        $key = $requestId . "\n" . $name;
        $memo = \Synth\Bootstrap::config('SYNTH_DRUNK_HOURS_LEFT');
        if ($requestId !== '' && is_array($memo) && ($memo['key'] ?? null) === $key) {
            return $memo['hours'];
        }
        $hours = null;
        try {
            $gamets = intval(\Synth\Bootstrap::gameRequest()[2] ?? 0);
            $db = \Synth\Bootstrap::db() ?? null;
            $settings = (function_exists('synth_protocol_response_is_narrator') && synth_protocol_response_is_narrator())
                || !is_array($event) || ($event['protocol_version'] ?? 1) !== 2 || $name === '' || $gamets <= 0
                || !is_object($db) || !function_exists('synth_protocol_history_cte') ? null : self::settings();
            // The CTE's reader is this NPC only when it is the scene's answering NPC; otherwise it reads nothing.
            if ($settings !== null) {
                $hours = self::hoursLeft($db, synth_protocol_history_cte($db, $event, $name), $gamets, $settings);
            }
        } catch (Throwable $exception) {
            Logger::log(Logger::WARN, 'DrunkState', 'Whether the NPC is drunk was not read; it counts as sober (' . $exception::class . ').');
        }
        if ($requestId !== '') {
            \Synth\Bootstrap::set('SYNTH_DRUNK_HOURS_LEFT', ['key' => $key, 'hours' => $hours]);
        }

        return $hours;
    }

    /**
     * The game hours the reader of $historyCte stays drunk after $gamets, or null when it is sober.
     *
     * @param array{drinks: int, window: int, duration: int} $settings Drinks needed, window and duration in game hours.
     */
    public static function hoursLeft(?object $db, string $historyCte, int $gamets, array $settings): ?float
    {
        $window = (int) round($settings['window'] * self::GAMETS_PER_HOUR);
        $duration = (int) round($settings['duration'] * self::GAMETS_PER_HOUR);
        $since = $gamets - (int) round(self::LOOKBACK_HOURS * self::GAMETS_PER_HOUR) - $window;
        $drinks = array_values(array_filter(
            ActionIntentDao::current($db)->succeededConsumes($historyCte, $since, $gamets, self::MAX_EVENTS),
            static fn (array $drink): bool => preg_match(self::NAME_PATTERN, $drink['item']) === 1
        ));
        $drinks = array_reverse($drinks);

        // Oldest first: a drink that fills the window starts a bout, and every drink during a bout extends it.
        $until = null;
        $last = null;
        foreach ($drinks as $index => $drink) {
            $inWindow = count(array_filter(
                array_slice($drinks, 0, $index + 1),
                static fn (array $earlier): bool => $earlier['gamets'] >= $drink['gamets'] - $window
            ));
            if ($inWindow >= $settings['drinks'] || ($until !== null && $drink['gamets'] <= $until)) {
                $until = $drink['gamets'] + $duration;
                $last = $drink;
            }
        }
        if ($until === null || $last === null || $gamets > $until
            || ActorEventBatchDao::current($db)->lifeChangedBetween($historyCte, $last['gamets'], $gamets)) {
            return null;
        }

        return ($until - $gamets) / self::GAMETS_PER_HOUR;
    }

    /** What a drunk NPC is told about itself, unless the Prompts Manager wording npc_drunk replaces it. */
    public const DEFAULT_DESCRIPTION = 'You have had too much to drink and you are drunk. Talk and act like it: loose, too loud or too friendly, '
        . 'quick to overshare, losing your thread, your guard down. Slur a word now and then, but keep your words readable. '
        . 'It wears off in a few hours.';

    /** What a drunk NPC is told about itself: the npc_drunk wording, editable in the Prompts Manager. */
    public static function describe(): string
    {
        return PromptDefaults::effective('npc_drunk');
    }

    /**
     * The effective global settings, clamped to their ranges; null when NPC_DRUNK_ENABLED is off.
     *
     * @return array{drinks: int, window: int, duration: int}|null
     */
    private static function settings(): ?array
    {
        $config = \Synth\Managers\ConfigManager\ConfigManager::shared();
        if ($config->effective('NPC_DRUNK_ENABLED') === false) {
            return null;
        }
        $values = [];
        foreach (self::SETTINGS as $name => [$key, $default, $min, $max]) {
            $value = $config->effective($key);
            $values[$name] = max($min, min($max, is_numeric($value) ? (int) $value : $default));
        }

        return $values;
    }
}
