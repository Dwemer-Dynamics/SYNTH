<?php

/**
 * HUD notices for plans the NPCs changed themselves (NPC_ROUTINES_NOTICES, off by default). They ride the
 * authored_quest_notices list of a flat v2 context_accepted status, whose client shows each id once and treats the first
 * status after a load as a baseline (QuestManager\AuthoredQuestNotices). Routines the player set, decided meetings and
 * cleared routines give none. No model call, no game command; a read failure sends nothing.
 */
declare(strict_types=1);

namespace Synth\Managers\NpcTaskManager;

use Synth\Core\Entities\System\NpcSchedule;
use Synth\Lib\Logger;
use Synth\Managers\QuestManager\AuthoredQuestNotices;
use Throwable;

final class PlanNotices
{
    public const SETTING = 'NPC_ROUTINES_NOTICES';
    /** The client shows at most two new notices per status. */
    private const MAX_NOTICES = 2;
    /** Real minutes a change stays news. */
    private const WINDOW_MINUTES = 10;
    private const MAX_TEXT_BYTES = 120;

    /**
     * The status notices with the newest plan changes in front, at most AuthoredQuestNotices::MAX_NOTICES in all.
     *
     * @param list<array{id: string, text: string}>|null $notices The quest notices of the same status.
     * @return list<array{id: string, text: string}>|null
     */
    public static function prepend(?object $db, array $event, ?array $notices): ?array
    {
        $playthrough = $event['payload']['playthrough_id'] ?? null;
        if (($event['type'] ?? '') !== 'context' || !NpcSchedules::supported($event) || !is_string($playthrough) || $playthrough === ''
            || !in_array(AuthoredQuestNotices::CAPABILITY, $event['capabilities'], true)) {
            return $notices;
        }
        try {
            if (\Synth\Managers\ConfigManager\ConfigManager::shared()->effective(self::SETTING) !== true) {
                return $notices;
            }
            $plans = [];
            foreach (NpcSchedule::recentOwnChanges($db, $playthrough, self::WINDOW_MINUTES, self::MAX_NOTICES) as $row) {
                $text = $row['npc_name'] . match ($row['activity']) {
                    'sleep' => ' now sleeps ',
                    'work' => ' now works ',
                    default => ' will meet you ',
                } . NpcSchedules::window($row['start_minute'], $row['end_minute'])
                    . ($row['place'] === null ? '' : ' at ' . $row['place']['name']);
                $text = trim(preg_replace('/[\p{Cc}\s]+/u', ' ', $text) ?? '');
                $plans[] = ['id' => 'plan:' . $row['id'] . ':' . $row['revision'],
                    'text' => rtrim(mb_strcut($text, 0, self::MAX_TEXT_BYTES, 'UTF-8'))];
            }

            return $plans === [] ? $notices : array_slice([...$plans, ...($notices ?? [])], 0, AuthoredQuestNotices::MAX_NOTICES);
        } catch (Throwable $exception) {
            Logger::log(Logger::WARN, 'PlanNotices', 'Plan changes were not read (' . $exception::class . ').');

            return $notices;
        }
    }
}
