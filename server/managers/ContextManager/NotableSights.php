<?php

/**
 * What an NPC keeps from its live sight scan (NpcPerception) when NPC_PERCEPTION_REMEMBER is on: a body or an enemy, as a
 * private note only that NPC remembers. The same sight is kept once per game day. The notes are stored and deleted like the
 * NPC editor's (NpcEditorEventDao), follow the loaded save and are shown by EditorNotes.
 */
declare(strict_types=1);

namespace Synth\Managers\ContextManager;

use Synth\Core\DbManager\Dao\ActorIdentityDao;
use Synth\Core\Entities\System\NpcRecentHistory;
use Synth\Lib\Logger;
use Synth\Managers\ConfigManager\ConfigManager;
use Throwable;

final class NotableSights
{
    /** At most this many new ones per scan. */
    private const MAX_NOTES = 5;
    private const TICKS_PER_GAME_DAY = 10_000_000;
    private const BEARINGS = ['ahead' => 'ahead', 'ahead_left' => 'ahead to the left', 'ahead_right' => 'ahead to the right',
        'left' => 'to the left', 'right' => 'to the right'];

    /**
     * Stores the scan's notable sights. A failure is logged and never stops the reply; a cancelled request still ends it.
     *
     * @param array{form_id: string, origin_plugin: string, playthrough_id: string} $identity the NPC that looked
     * @param array{tags: list<array<string, mixed>>, partial: bool} $scan a cleaned scan
     */
    public static function remember(object $db, array $identity, array $scan): void
    {
        try {
            if (ConfigManager::shared()->effective('NPC_PERCEPTION_REMEMBER') !== true) {
                return;
            }
            $name = trim((string) (\Synth\Bootstrap::config('SYNTH_NAME') ?? ''));
            $sights = $name === '' ? [] : self::sights($name, $scan['tags']);
            if ($sights === []) {
                return;
            }
            $db->withNativeRequestLock(static function ($connection, array $event) use ($db, $identity, $sights): void {
                $actorId = ActorIdentityDao::current($db)->idByIdentity($identity['form_id'], $identity['origin_plugin'], $identity['playthrough_id']);
                $now = (int) (\synth_protocol_current_context($db, $event)['payload']['world']['game_time_ticks'] ?? 0);
                if ($actorId === null || $now < 1) {
                    return;
                }
                $load = ['session_id' => $event['session_id'], 'generation' => (int) $event['generation']];
                $known = NpcRecentHistory::sightsForReader($db, \synth_protocol_history_cte($db, $event, '', $actorId), 200, $load,
                    max(0, $now - self::TICKS_PER_GAME_DAY));
                $new = array_filter($sights, static fn (string $body, string $what): bool =>
                    array_filter($known, static fn (string $old): bool => str_starts_with($old, $what)) === [], ARRAY_FILTER_USE_BOTH);
                if ($new !== []) {
                    NpcRecentHistory::recordSights($db, $load + ['playthrough_id' => $identity['playthrough_id'],
                        'runtime_variant' => $event['runtime_variant']], $actorId, array_slice(array_values($new), 0, self::MAX_NOTES));
                }
            }, 2000);
        } catch (\SYNTHProtocolCancelled $cancelled) {
            throw $cancelled;
        } catch (Throwable $exception) {
            Logger::log(Logger::WARN, 'NotableSights', 'A notable sight was not kept (' . $exception::class . ').');
        }
    }

    /**
     * The notable tags as notes, keyed by the part that says what was seen (not where), so a later scan knows the same sight.
     *
     * @param list<array<string, mixed>> $tags
     * @return array<string, string>
     */
    private static function sights(string $npc, array $tags): array
    {
        $sights = [];
        foreach ($tags as $tag) {
            $flags = $tag['flags'];
            $dead = in_array('dead', $flags, true);
            $threats = array_values(array_intersect(['hostile', 'weapon_drawn'], $flags));
            if (!in_array($tag['kind'], ['person', 'creature'], true) || in_array('player', $flags, true)
                || (!$dead && ($threats === [] || in_array('teammate', $flags, true)))) {
                continue;
            }
            $what = $dead ? "{$npc} noticed the body of {$tag['display_name']}, "
                : "{$npc} noticed {$tag['display_name']} (" . str_replace('_', ' ', implode(', ', $threats)) . '), ';
            $sights[$what] ??= $what . self::BEARINGS[$tag['bearing']] . ', about '
                . max(1, (int) round($tag['distance'] / NpcPerception::UNITS_PER_METRE)) . ' m away.';
        }

        return $sights;
    }
}
