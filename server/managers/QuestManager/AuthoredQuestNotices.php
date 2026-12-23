<?php

/**
 * HUD notices for authored AI quests (chevo shows its AI quests in game; Fallout gets a HUD message instead of placed
 * assets or a Pip-Boy entry). Every context_accepted status of a flat v2 game carries at most MAX_NOTICES recent quest
 * events of the active playthrough as authored_quest_notices, newest first, each {id, text}:
 * - started: an activation in the last two game hours before the context's game time (an activation's game time is that
 *   of the newest context of this session and generation received by then; an activation before this load has none);
 * - updated: a step other than the last one reached in that window, with the new current objective;
 * - completed: the last step reached in that window.
 * A step completed from the dashboard is recorded without a game time; like an activation, it takes the game time of the
 * newest context of this session and generation received by then.
 *
 * Steps come from reachedSteps, so a step recorded after the loaded game time never shows and loading an older or a much
 * later save replays nothing. The game shows each id once and treats the first status after a load as a baseline
 * (client/src/client/context_publication.hpp). A notice is a hint only; a read failure sends nothing.
 *
 * The full v2 capability manifest has no room for its own entry, so the notices ride the flat context.quest_events
 * capability. QUEST_AUTHORED_NOTICES (default on) turns them off. No model call, no game command.
 */
declare(strict_types=1);

namespace Synth\Managers\QuestManager;

use DateTimeImmutable;
use Synth\Core\Entities\System\AiQuest;
use Throwable;

final class AuthoredQuestNotices
{
    public const SETTING = 'QUEST_AUTHORED_NOTICES';
    public const CAPABILITY = 'context.quest_events';
    public const MAX_NOTICES = 4;
    /** Two game hours in game_time_ticks (a game day is NpcScheduleDao::GAMETS_PER_DAY, 10000000). */
    public const WINDOW_TICKS = 833333;
    private const MAX_ID_BYTES = 128;
    private const MAX_TEXT_BYTES = 120;

    /**
     * The authored_quest_notices value of a context_accepted status, or null when the event gets none.
     *
     * @return list<array{id: string, text: string}>|null
     */
    public static function forStatus(?object $db, array $event): ?array
    {
        $playthrough = $event['payload']['playthrough_id'] ?? null;
        $now = $event['payload']['world']['game_time_ticks'] ?? null;
        if (($event['type'] ?? '') !== 'context' || ($event['protocol_version'] ?? 1) !== 2 || ($event['runtime_variant'] ?? '') !== 'flat'
            || !in_array(self::CAPABILITY, is_array($event['capabilities'] ?? null) ? $event['capabilities'] : [], true)
            || !is_string($playthrough) || $playthrough === '' || !is_int($now) || $now <= 0 || !self::enabled() || !AuthoredQuests::running()) {
            return null;
        }
        try {
            $quests = AuthoredQuests::live($db, $playthrough, null, $now);
            if ($quests === []) {
                return null;
            }
            // Steps reached by the window start (rows without a game time included) are old news.
            $before = AiQuest::reachedSteps($db, array_map(static fn (array $quest): array => [
                'quest_id' => $quest['quest_id'], 'revision' => $quest['revision']], $quests), max(1, $now - self::WINDOW_TICKS));
            $session = is_string($event['session_id'] ?? null) && is_int($event['generation'] ?? null);
            $activations = $session ? AiQuest::activationGamets($db, $playthrough, $event['session_id'], $event['generation']) : [];
            // A dashboard-completed step has no game time of its own; it is new when reached in the window by the same clock.
            $authorSteps = $session ? AiQuest::authorStepGamets($db, $playthrough, $event['session_id'], $event['generation']) : [];
            $events = [];
            foreach ($quests as $quest) {
                $definition = $quest['definition'];
                $title = self::clean((string) ($definition['title'] ?? ''));
                $steps = is_array($definition['steps'] ?? null) ? $definition['steps'] : [];
                $activated = new DateTimeImmutable($quest['activated_at']);
                $prefix = $quest['quest_id'] . ':' . $quest['revision'] . ':' . $activated->format('Uu') . ':';
                $activatedAt = $activations[$quest['quest_id']] ?? null;
                if ($activatedAt !== null && $activatedAt <= $now && $activatedAt > $now - self::WINDOW_TICKS) {
                    $events[] = [$activated->format('U.u'), $prefix . 'start', 'AI quest started: ' . $title];
                }
                foreach ($quest['reached'] as $index => $reachedAt) {
                    $authorAt = $authorSteps[$quest['quest_id']][$index] ?? null;
                    $authorNew = $authorAt !== null && $authorAt <= $now && $authorAt > $now - self::WINDOW_TICKS;
                    if (isset($before[$quest['quest_id']][$index]) && !$authorNew) {
                        continue;
                    }
                    $at = (new DateTimeImmutable($reachedAt))->format('U.u');
                    if ($index === count($steps) - 1 && $quest['current'] === count($steps)) {
                        $events[] = [$at, $prefix . 'done', 'AI quest completed: ' . $title];
                        continue;
                    }
                    $next = $steps[$quest['current']] ?? null;
                    // The step after this one is the objective now shown; a later step reached in the window shows its own.
                    if ($quest['current'] !== $index + 1 || !is_array($next)) {
                        continue;
                    }
                    $events[] = [$at, $prefix . 'step' . $index, 'AI quest updated: ' . $title . ': ' . self::clean((string) ($next['objective'] ?? ''))];
                }
            }
            usort($events, static fn (array $a, array $b): int => [$b[0], $b[1]] <=> [$a[0], $a[1]]);
            $notices = [];
            foreach (array_slice($events, 0, self::MAX_NOTICES) as [, $id, $text]) {
                if (strlen($id) <= self::MAX_ID_BYTES) {
                    $notices[] = ['id' => $id, 'text' => rtrim(mb_strcut($text, 0, self::MAX_TEXT_BYTES, 'UTF-8'))];
                }
            }

            return $notices === [] ? null : $notices;
        } catch (Throwable $exception) {
            \Synth\Lib\Logger::log(\Synth\Lib\Logger::WARN, 'AuthoredQuestNotices', 'Authored quest notices were not read (' . $exception::class . ').');
            return null;
        }
    }

    /** Whether QUEST_AUTHORED_NOTICES is on (default on; on when settings are unreadable). */
    public static function enabled(): bool
    {
        try {
            return \Synth\Managers\ConfigManager\ConfigManager::shared()->effective(self::SETTING) !== false;
        } catch (Throwable) {
            return true;
        }
    }

    /** Authored text as one HUD line: control characters removed, whitespace folded. */
    private static function clean(string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', preg_replace('/\p{Cc}/u', ' ', $text) ?? '') ?? '');
    }
}
