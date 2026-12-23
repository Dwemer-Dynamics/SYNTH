<?php

/**
 * Background Life trips in the game (CHIM 4 parity: bgl.auto_drive, "Let CHIM move added NPCs", for Fallout 4). With
 * BGL_AUTO_DRIVE on (off by default), a done trip of a driven NPC that automatic enrolment added, and that gave the player
 * BGL_AUTO_DRIVE_MIN_LINES replies, also moves its body: one `bgl.travel` call to the map marker of a place the player has
 * discovered. The game refuses it for an essential or protected NPC, an animal, a companion, one a quest, scene, wait or
 * another SYNTH feature holds, and while the NPC or the place is loaded, so nobody sees it. Flat only.
 *
 * The call is made once, for the exact load the run was stored for. A refusal, an unanswered call or a reload is never
 * retried: the trip then stays the NPC's own story (BglDrive). The NPC's own game routine may take it back.
 */
declare(strict_types=1);

namespace Synth\Managers\BglManager;

use Synth\Core\Entities\System\BglEnrollment;
use Synth\Core\Entities\System\Location;
use Synth\Managers\GameRpc\AdvertisedMethods;
use Synth\Managers\GameRpc\GameCallFailedException;
use Synth\Managers\GameRpc\GameRpc;
use Synth\Managers\GameRpc\GameRpcClient;
use Synth\Managers\GameRpc\GameRpcException;
use Synth\Managers\GameRpc\GameRpcMethods;
use Synth\Managers\GameRpc\GameStateGuard;
use Synth\Managers\GameRpc\RpcLoopback;
use Synth\Managers\ReferenceResolver\ReferenceResolver;

final class BglTravel
{
    public const TIMEOUT_MS = 6000;

    /** Whether SYNTH may move NPCs (BGL_AUTO_DRIVE, off by default). */
    public static function enabled(): bool
    {
        return BglDrive::enabled() && BglRoster::setting('BGL_AUTO_DRIVE') === true;
    }

    /** Replies an NPC gives the player before SYNTH may move it; never fewer than the ones that add it. */
    public static function minLines(): int
    {
        return max(BglRoster::minLines(), BglRoster::bounded('BGL_AUTO_DRIVE_MIN_LINES', 15, 3, 200));
    }

    /** The form ids of the NPCs SYNTH may move; empty while the setting is off. @return list<string> */
    public static function movable(?object $db, string $playthroughId): array
    {
        return self::enabled() ? BglEnrollment::movable($db, $playthroughId, self::minLines()) : [];
    }

    /**
     * Moves the NPC of a stored run to the place its trip went to, when it may.
     *
     * @param array{session_id: string, generation: int} $load
     * @param array<string, mixed> $npc a row of BglLife::due()
     * @param array<string, mixed> $activity the stored activity (BglDrive::settle)
     * @param (\Closure(string): GameRpcClient)|null $clientFor the channel, when it is not the bound game's
     * @return string|null `done`, `blocked`, `unknown` (no answer), or null when nothing was sent
     */
    public static function follow(string $playthroughId, array $load, array $npc, array $activity, ?\Closure $clientFor = null): ?string
    {
        if ($activity['action'] !== 'travel' || $activity['status'] !== 'done'
            || !in_array((string) $npc['npc_form_id'], self::movable(null, $playthroughId), true)) {
            return null;
        }
        $session = $load['session_id'];
        if ($clientFor === null && (!RpcLoopback::isOnlyBoundSession($session, microtime(true) + 1.0) || GameStateGuard::live()->shouldWait())) {
            return null;
        }
        $place = self::place($playthroughId, (string) $activity['place_name']);
        $client = $place === null ? null : ($clientFor ?? GameRpc::forSession(...))($session);
        $params = $place === null ? null : GameRpcMethods::cleanParams(GameRpcMethods::BGL_TRAVEL, ['playthrough_id' => $playthroughId,
            'session_id' => $session, 'request_id' => 'bgl-travel-' . bin2hex(random_bytes(8)), 'errand_generation' => $load['generation'],
            'form_id' => (string) $npc['npc_form_id'], 'origin_plugin' => (string) $npc['npc_plugin']] + $place);
        if ($params === null || !(new AdvertisedMethods($client))->supports(GameRpcMethods::BGL_TRAVEL)) {
            return null;
        }
        $outcome = 'unknown';
        try {
            $reply = $client->call(GameRpcMethods::BGL_TRAVEL, $params, self::TIMEOUT_MS);
            $echo = array_diff_key($reply, ['outcome' => true]);
            ksort($echo);
            ksort($params);
            if ($echo === $params && in_array($reply['outcome'] ?? null, ['done', 'blocked'], true)) {
                $outcome = $reply['outcome'];
            }
        } catch (GameCallFailedException $failed) {
            $outcome = $failed->errorCode === 'failed' ? 'unknown' : 'blocked';
        } catch (GameRpcException) {
            // No answer: the move may still happen and is not asked again.
        }
        \Logger::info("[bgl-life] move of {$npc['npc_name']} to {$activity['place_name']}: {$outcome}.");

        return $outcome;
    }

    /**
     * The discovered game location of this name under the playthrough's load order; null when there is none.
     *
     * @return array{location_form_id: string, location_origin_plugin: string}|null
     */
    private static function place(string $playthroughId, string $name): ?array
    {
        $manifest = $name === '' ? null : ReferenceResolver::over(\Synth\Bootstrap::db())->currentManifest($playthroughId);
        $place = $manifest === null ? null : Location::discoveredByName(null, $playthroughId, $name, array_column($manifest->toList(), 'name'));
        $formId = $place === null ? null : $manifest->encode($place['plugin'], dechex($place['baseid']));

        return $formId === null ? null : ['location_form_id' => '0x' . $formId, 'location_origin_plugin' => $place['plugin']];
    }
}
