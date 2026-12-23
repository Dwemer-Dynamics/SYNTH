<?php

declare(strict_types=1);

namespace Synth\Managers\CharacterManager;

use Synth\Bootstrap;
use Synth\Core\DbManager\Dao\ProfileHistoryDao;
use Synth\Core\Entities\System\NpcProfileRefreshRequest;

/**
 * Whether enough happened to a character for a dynamic profile update, and how much of its history one update reads
 * (CHIM 4's DynamicBiographyWorker thresholds). Every limit is off at 0. The NPC editor's "Update now" skips the event and
 * time limits.
 */
final class DynamicProfileGate
{
    private const TICKS_PER_GAME_HOUR = 10_000_000 / 24;

    /**
     * Checked once synth_profile_capture_input() has frozen the character's last visible revision. $scope is the claimed
     * event's history CTE for this character.
     */
    public static function allows(object $db, string $name, string $scope): bool
    {
        $scheduled = self::setting('DYNAMIC_PROFILE_MIN_EVENTS', 1000);
        $fewest = self::setting('DYNAMIC_PROFILE_SKIP_BELOW_EVENTS', 1000);
        $hours = self::setting('DYNAMIC_PROFILE_INTERVAL_HOURS', 8760);
        if (($scheduled === 0 && $fewest === 0 && $hours === 0) || self::requested($name)) {
            return true;
        }
        $prior = Bootstrap::config('SYNTH_NATIVE_PROFILE_INPUTS')[$name]['prior_revision'] ?? null;
        $since = (new ProfileHistoryDao($db))->sinceRevision($scope, $prior === null ? null : (int) $prior,
            max($scheduled, $fewest));
        // A new recollection means enough happened to try sooner, but never with fewer events than the lowest count.
        if ($since['events'] < $fewest || ($since['events'] < $scheduled && !$since['recollected'])) {
            return false;
        }
        // The first update has nothing to wait for.
        if ($hours === 0 || $since['revised_at'] === null) {
            return true;
        }
        $now = (int) (\synth_protocol_current_context($db, Bootstrap::requestEvent()['json'])['payload']['world']['game_time_ticks'] ?? 0);

        return $now - $since['revised_at'] >= $hours * self::TICKS_PER_GAME_HOUR;
    }

    /**
     * The newest history rows (newest first) whose text fits DYNAMIC_PROFILE_MAX_TOKENS, counted as CONTEXT_HISTORY_MAX_TOKENS
     * counts them; the newest one always stays.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    public static function fit(array $rows): array
    {
        $limit = self::setting('DYNAMIC_PROFILE_MAX_TOKENS', 32000);
        if ($limit === 0) {
            return $rows;
        }
        $used = 0;
        foreach ($rows as $index => $row) {
            $used += (int) ceil(strlen((string) ($row['data'] ?? '')) / 4) + 8;
            if ($index > 0 && $used > $limit) {
                return array_slice($rows, 0, $index);
            }
        }

        return $rows;
    }

    // Whether this refresh answers the character's own "Update now" (ProfileRefresh::admit marked it).
    private static function requested(string $name): bool
    {
        $npcId = Bootstrap::config('SYNTH_NATIVE_PROFILE_BINDINGS')[$name]['npc_id'] ?? null;

        return $npcId !== null
            && NpcProfileRefreshRequest::sentWith((int) $npcId, (string) (Bootstrap::requestEvent()['json']['request_id'] ?? ''));
    }

    private static function setting(string $key, int $max): int
    {
        return max(0, min($max, (int) (Bootstrap::config($key) ?? 0)));
    }
}
