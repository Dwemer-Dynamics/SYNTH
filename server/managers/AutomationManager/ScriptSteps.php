<?php

/**
 * Runs the steps of a script that need an NPC or the game clock: travel, stay, wait, say, approach, give, follow_player,
 * sit, go_home and go_to_bed.
 *
 * Every order goes through the closed npc.order list. Its request id is stored before the game is asked, so an answer that
 * was lost is asked for again and the game never acts twice. What an NPC keeps doing after a step (a Wait, a seat) is put
 * in $release, so the script can let the NPC go. A walk the game already started is not called back.
 */
declare(strict_types=1);

namespace Synth\Managers\AutomationManager;

use Closure;
use InvalidArgumentException;
use Synth\Core\Entities\System\AutomationFeed;
use Synth\Core\Entities\System\AutomationRun;
use Synth\Core\Entities\System\NpcSchedule;
use Synth\Managers\ContextManager\NpcTravel;
use Synth\Managers\GameRpc\GameRpcException;
use Synth\Managers\LocationManager\LocationVicinity;
use Synth\Managers\ReferenceResolver\ReferenceResolver;

final class ScriptSteps
{
    public const GAMETS_PER_DAY = NpcSchedule::GAMETS_PER_DAY;
    // Game minutes a failed step waits before it is tried again.
    public const RETRY_MINUTES = 10;
    // The game's Wait lasts 90 seconds and a walk can be interrupted, so both orders are given again this often.
    private const RENEW_SECONDS = 60;
    // How long a Follow must hold before the step counts as done.
    private const FOLLOW_SECONDS = 12;
    private const WORDS_PER_SECOND = 2.5;
    // The longest a line may take to be written and handed over.
    private const LINE_LIMIT_SECONDS = 120;
    private const LINE_WORDS = 40;
    private const PLACE_NAME = 60;
    // Refusals that pass by themselves: the order is given again under a new id.
    private const PASSING = '/still pending|menu is open|in time|expired before/';
    // Refusals for an NPC the game does not have near the player.
    private const AWAY = '/not near the player|absent from the captured|not loaded/';

    public function __construct(private readonly AutomationGame $game, private readonly string $run)
    {
    }

    public static function gametsOf(int $minutes): int
    {
        return intdiv($minutes * self::GAMETS_PER_DAY, 1440);
    }

    /** Starts a pending step over: a new attempt with its own token and end time. @param array<string, mixed> $step */
    public static function start(array &$step, string $prefix, int $now): void
    {
        $step = array_diff_key($step, array_flip(['order', 'serial', 'until_gamets', 'since', 'speak_until', 'line_until', 'line_job',
            'line', 'saying', 'phase', 'not_before_gamets', 'args']));
        $step['state'] = 'active';
        $step['attempt']++;
        $step['started_gamets'] = $now;
        $step['deadline_gamets'] = $step['timeout_minutes'] === null ? null : $now + self::gametsOf($step['timeout_minutes']);
        $step['token'] = "{$prefix}:{$step['attempt']}";
        $step['phase'] = $step['type'] === 'stay' ? 'travel' : $step['type'];
    }

    /**
     * Moves one started step on and answers [outcome, reason]: running, done or failed.
     *
     * @param array<string, mixed> $step
     * @param array{npc: int, kind: string}|null $release what the NPC keeps doing for this step
     * @param Closure(): void $persist saves the run before something happens in the game; throws when the run changed
     * @return array{0: string, 1: ?string}
     */
    public function run(array &$step, ?int $npc, ?array &$release, Closure $persist): array
    {
        $now = $this->game->gamets();
        $late = $step['deadline_gamets'] !== null && $now >= $step['deadline_gamets'];
        try {
            $result = match ($step['type']) {
                'wait' => $this->wait($step, $now),
                'say' => $this->say($step, (int) $npc, $persist),
                'travel', 'stay' => $this->travel($step, (int) $npc, $release, $persist, $now),
                'follow_player' => $this->follow($step, (int) $npc, $persist),
                default => $this->single($step, (int) $npc, $release, $persist),
            };
        } catch (GameRpcException $error) {
            if (!$late) {
                throw $error;
            }
            $result = ['running', null];
        }
        if ($result[0] !== 'running' || !$late) {
            return $result;
        }
        if ($step['type'] === 'give') {
            // The gift may have changed hands without an answer, so it is never made again.
            $step['retries'] = 0;
        }

        return ['failed', 'timeout'];
    }

    /** Lets an NPC go from what a script holds it in. @param array{npc: int, kind: string} $held */
    public function release(array $held): void
    {
        $id = 'script:'.substr($this->run, 0, 8).':let-go:'.bin2hex(random_bytes(6));
        for ($try = 0; $try < 2; $try++) {
            if ($this->game->order($held['npc'], $held['kind'] === 'wait' ? 'release_wait' : 'stop_following', [], $id)['state'] !== 'pending') {
                return;
            }
        }
    }

    /** @param array<string, mixed> $step @return array{0: string, 1: ?string} */
    private function wait(array &$step, int $now): array
    {
        $step['until_gamets'] ??= $step['started_gamets'] + self::gametsOf($step['minutes']);

        return $now >= $step['until_gamets'] ? ['done', null] : ['running', 'waiting'];
    }

    /**
     * travel: the walk is ordered until the game shows the NPC at the place. stay: then a Wait held for its minutes.
     *
     * @param array<string, mixed> $step
     * @param array{npc: int, kind: string}|null $release
     * @return array{0: string, 1: ?string}
     */
    private function travel(array &$step, int $npc, ?array &$release, Closure $persist, int $now): array
    {
        if ($step['phase'] === 'travel') {
            if (!isset($step['args'])) {
                $args = $this->destination($step['place']['location_id']);
                if ($args === null) {
                    return ['failed', "{$step['place']['name']} has not been discovered yet"];
                }
                $step['args'] = $args;
            }
            $arrived = $this->isAt($npc, $step['args']);
            if (!$arrived) {
                $order = $this->order($step, $npc, 'go_to_place', $step['args'], $persist, self::RENEW_SECONDS);
                if ($order['state'] === 'refused') {
                    return $order['away'] ? ['running', 'the NPC is away from the player'] : ['failed', $order['detail']];
                }
                $arrived = $order['at_place'];
            }
            if (!$arrived) {
                return ['running', 'travelling'];
            }
            if ($step['type'] === 'travel') {
                return ['done', null];
            }
            $step['phase'] = 'stay';
            $step['order'] = null;
            $step['until_gamets'] = $now + self::gametsOf($step['minutes']);
            $step['deadline_gamets'] = $step['until_gamets'] + self::gametsOf(self::RETRY_MINUTES);
            $release = ['npc' => $npc, 'kind' => 'wait'];
        }
        if ($now >= $step['until_gamets']) {
            return ['done', null];
        }
        $order = $this->order($step, $npc, 'wait_here', [], $persist, self::RENEW_SECONDS);

        return $order['state'] === 'refused' && !$order['away'] ? ['failed', $order['detail']] : ['running', 'staying'];
    }

    /** The Follow is the player's own: it stays when the script ends. @param array<string, mixed> $step @return array{0: string, 1: ?string} */
    private function follow(array &$step, int $npc, Closure $persist): array
    {
        $order = $this->order($step, $npc, 'follow_player', [], $persist);
        if ($order['state'] !== 'done') {
            return $order['state'] === 'refused' ? ['failed', $order['detail']] : ['running', 'starting to follow'];
        }
        $step['since'] ??= microtime(true);

        return microtime(true) - $step['since'] >= self::FOLLOW_SECONDS ? ['done', null] : ['running', 'following'];
    }

    /**
     * approach, give, sit, go_home and go_to_bed: one order that is done when the game confirms it. go_home is done once the
     * NPC sets off, because the game does not report the arrival.
     *
     * @param array<string, mixed> $step
     * @param array{npc: int, kind: string}|null $release
     * @return array{0: string, 1: ?string}
     */
    private function single(array &$step, int $npc, ?array &$release, Closure $persist): array
    {
        [$action, $args] = match ($step['type']) {
            'approach' => $step['target']['npc'] === 0 ? ['come_closer', []] : ['move_to', $this->target($step['target']['npc'])],
            'give' => preg_match('/\A(?:bottle ?)?caps?\z/i', trim($step['item'])) === 1
                ? ['give_caps', $this->target($step['target']['npc']) + ['amount' => $step['count']]]
                : ['give_item', $this->target($step['target']['npc']) + ['item' => $step['item'], 'amount' => $step['count']]],
            'sit' => ['take_a_seat', []],
            'go_home' => ['return_home', []],
            default => ['sleep', []],
        };
        if ($step['type'] === 'sit') {
            $release = ['npc' => $npc, 'kind' => 'sit'];
        }
        $order = $this->order($step, $npc, $action, $args, $persist);
        if ($order['state'] === 'refused') {
            $release = null;
        }

        return match ($order['state']) {
            'done' => ['done', null],
            'refused' => ['failed', $order['detail']],
            default => ['running', 'waiting for the game'],
        };
    }

    /**
     * A fixed line, or one short line the NPC words itself (written by the model worker). Done once its words had time to be
     * spoken. A line whose outcome is unknown is never said twice.
     *
     * @param array<string, mixed> $step
     * @return array{0: string, 1: ?string}
     */
    private function say(array &$step, int $npc, Closure $persist): array
    {
        if (isset($step['speak_until'])) {
            return microtime(true) >= $step['speak_until'] ? ['done', null] : ['running', 'speaking'];
        }
        if ($step['saying'] ?? false) {
            $step['retries'] = 0;

            return ['failed', 'the line was not confirmed'];
        }
        $step['line_until'] ??= microtime(true) + self::LINE_LIMIT_SECONDS;
        $line = $step['mode'] === 'improvise' ? $step['line'] ?? null : $step['text'];
        if ($line === null) {
            if (!isset($step['line_job'])) {
                $step['line_job'] = ScriptModels::uuid();
                $persist();
                AutomationRun::addJob($step['line_job'], $this->game->playthrough, $this->run, 'line',
                    ['npc' => $npc, 'about' => $step['text'], 'max_words' => self::LINE_WORDS]);
                Scripts::wake(true);

                return ['running', 'choosing words'];
            }
            $job = AutomationRun::job($step['line_job']);
            if ($job !== null && in_array($job['status'], ['waiting', 'running'], true) && microtime(true) < $step['line_until']) {
                return ['running', 'choosing words'];
            }
            AutomationRun::deleteJob($step['line_job']);
            if (($job['status'] ?? null) !== 'done' || trim((string) $job['answer']) === '') {
                return ['failed', $job !== null && $job['error'] !== null ? $job['error'] : 'model_timeout'];
            }
            $line = $step['line'] = $job['answer'];
            $step['line_until'] = microtime(true) + self::LINE_LIMIT_SECONDS;
        }
        $line = mb_substr(trim((string) preg_replace('/\s+/u', ' ', $line)), 0, ScriptValidator::MAX_SAY);
        if ($line === '') {
            return ['failed', 'the line is empty'];
        }
        $step['saying'] = true;
        $persist();
        try {
            $state = NpcTravel::createDefault()->say($npc, $line)['state'];
        } catch (InvalidArgumentException) {
            $state = NpcTravel::NO_ACTOR;
        }
        if ($state === 'sent') {
            $step['speak_until'] = microtime(true) + ceil(count(explode(' ', $line)) / self::WORDS_PER_SECOND) + 1;

            return ['running', 'speaking'];
        }
        if ($state === NpcTravel::UNAVAILABLE) {
            $step['retries'] = 0;

            return ['failed', 'the line was not confirmed'];
        }
        $step['saying'] = false;
        if (in_array($state, [NpcTravel::RATE_LIMITED, NpcTravel::PAUSED, NpcTravel::INACTIVE], true) && microtime(true) < $step['line_until']) {
            return ['running', 'waiting to speak'];
        }

        return ['failed', 'the line could not be spoken'];
    }

    /**
     * One order of the step: given once, asked again under the same id until the game settles it, and given again under a new
     * id when it was refused for a passing reason or, with $renew, that many seconds after it was given.
     *
     * @param array<string, mixed> $step
     * @param array<string, mixed> $args
     * @return array{state: string, detail: string, at_place: bool, away: bool}
     */
    private function order(array &$step, int $npc, string $action, array $args, Closure $persist, ?int $renew = null): array
    {
        $order = $step['order'] ?? null;
        $age = $order === null ? 0.0 : microtime(true) - $order['issued'];
        if ($order === null || $order['action'] !== $action || ($order['settled'] !== null && ($order['again'] || ($renew !== null && $age >= $renew)))) {
            $step['serial'] = ($step['serial'] ?? 0) + 1;
            $order = $step['order'] = ['id' => "{$step['token']}:{$step['serial']}", 'action' => $action, 'issued' => microtime(true),
                'settled' => null, 'again' => false];
            $persist();
        }
        if ($order['settled'] === null) {
            $reply = $this->game->order($npc, $action, $args, $order['id']);
            $refused = $reply['state'] === 'refused';
            $away = $refused && preg_match(self::AWAY, $reply['detail']) === 1;
            if ($reply['state'] !== 'pending') {
                $order['settled'] = ['state' => $reply['state'], 'detail' => $reply['detail'] === '' ? 'the game refused the order' : $reply['detail'],
                    'at_place' => $reply['at_place'], 'away' => $away];
                $order['again'] = $refused && preg_match(self::PASSING, $reply['detail']) === 1;
                $step['order'] = $order;
            }
        }
        if ($order['settled'] === null || $order['again']) {
            return ['state' => 'pending', 'detail' => '', 'at_place' => false, 'away' => false];
        }

        return $order['settled'];
    }

    /** @return array<string, string> */
    private function target(int $npc): array
    {
        if ($npc === 0) {
            return ['target_form_id' => '0x00000014', 'target_origin_plugin' => 'Fallout4.esm'];
        }
        $actor = $this->game->actor($npc);

        return $actor === null ? [] : ['target_form_id' => $actor['form_id'], 'target_origin_plugin' => $actor['origin_plugin']];
    }

    /** The go_to_place arguments of a place the player has discovered, or null. @return array<string, string>|null */
    private function destination(int $location): ?array
    {
        $manifest = ReferenceResolver::current()->currentManifest($this->game->playthrough);
        $place = $manifest === null ? null : AutomationFeed::place($this->game->playthrough, $location, array_column($manifest->toList(), 'name'));
        $form = $place === null ? null : $manifest->encode($place['plugin'], dechex($place['baseid']));

        return $form === null ? null : ['location' => mb_substr($place['name'], 0, self::PLACE_NAME), 'location_form_id' => '0x'.$form,
            'location_origin_plugin' => $place['plugin']];
    }

    /** Whether the NPC's own location is the place, which the game still knows when the NPC is far from the player. @param array<string, string> $args */
    private function isAt(int $npc, array $args): bool
    {
        $here = $this->game->npc($npc)['location'] ?? null;

        return $here !== null && LocationVicinity::localRef($here) === LocationVicinity::localRef(['form_id' => $args['location_form_id'],
            'origin_plugin' => $args['location_origin_plugin']]);
    }
}
