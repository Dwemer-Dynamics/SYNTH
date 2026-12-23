<?php

/**
 * Runs one script a little further. The program is checked data (ScriptValidator); this class walks it and calls a fixed list
 * of things. Nothing in it evaluates code, opens a file, runs a command or reaches the network.
 *
 * All progress is in the run's row: its threads (where each list of steps is), variables and checkpoints. A pass takes at most
 * PASS_STEPS steps and PASS_MS, and a run ends after MAX_STEPS steps or MAX_SECONDS, whatever it does.
 *
 * What happens in the game or in a save is stored before it is sent. A pass that finds it sent without an answer moves on and
 * says so in the log; it is never sent twice.
 */
declare(strict_types=1);

namespace Synth\Managers\AutomationManager;

use InvalidArgumentException;
use Synth\Core\Entities\System\AutomationFeed;
use Synth\Core\Entities\System\AutomationRun;
use Synth\Core\Entities\System\NpcRecentHistory;
use Synth\Managers\ContextManager\NpcEditorEvent;
use Synth\Managers\GameRpc\GameRpcException;
use Throwable;

final class ScriptInterpreter
{
    public const MAX_STEPS = 5000;
    public const PASS_STEPS = 64;
    public const PASS_MS = 2500;
    public const MAX_SECONDS = 7200;
    public const CHECKPOINTS = 20;
    public const LOG_LINES = 30;
    /** Uses of one kind in a run. */
    public const LIMITS = ['model' => 4, 'memory' => 8, 'event' => 8, 'state' => 20, 'narration' => 20];
    public const MODEL_PER_PASS = 2;
    /** Characters and values one variable may hold, so a list put into itself in a loop cannot grow without end. */
    public const VARIABLE_SIZE = 4000;
    private const LOG_TEXT = 300;
    private const MAX_REMEMBER = 2000;
    private const ANSWER_SECONDS = ['decide' => 20, 'ask' => 60, 'narrate' => 120];

    /** @var array<string, mixed> the run row being advanced */
    private array $run = [];
    private ScriptSteps $steps;
    private int $models = 0;

    public function __construct(private readonly AutomationGame $game)
    {
    }

    /** @return array{vars: array<string, mixed>, threads: list<array<string, mixed>>, checkpoints: list<array<string, mixed>>} */
    public static function initialState(): array
    {
        $vars = ['$log' => [], '$threads' => 1, '$held' => [], '$used' => []];

        return ['vars' => $vars, 'threads' => [self::thread('t0', null, [])], 'checkpoints' => [['index' => 0, 'gamets' => 0, 'vars' => $vars]]];
    }

    /** Advances a run, or lets its NPCs go when it has ended: running, ended, busy, gone, changed or game_unconfirmed. */
    public function advance(string $id): string
    {
        if (!AutomationRun::tryLock($id)) {
            return 'busy';
        }
        try {
            $run = AutomationRun::find($id);
            if ($run === null) {
                return 'gone';
            }
            $this->run = $run;
            $this->steps = new ScriptSteps($this->game, $id);
            $this->models = 0;
            if ($run['status'] !== 'active') {
                $this->tidyUp();

                return 'ended';
            }
            $this->enterLoad();
            $lost = false;
            try {
                if ($this->run['status'] === 'active') {
                    $this->pass();
                }
            } catch (GameRpcException) {
                $lost = true;
            }
            $ended = $this->run['status'] !== 'active';
            $this->run['releasing'] = $ended;
            $this->persist();
            if ($ended) {
                Scripts::announce($this->run);
                $this->tidyUp();

                return 'ended';
            }

            return $lost ? 'game_unconfirmed' : 'running';
        } catch (RunChanged) {
            return 'changed';
        } finally {
            AutomationRun::unlock($id);
        }
    }

    /** Ties a new run to the loaded save, and takes a run back to its last checkpoint after another load. */
    private function enterLoad(): void
    {
        $now = $this->game->gamets();
        $load = $this->game->session.':'.$this->game->generation;
        if ($this->run['session_id'] === null) {
            $this->run['created_gamets'] = $now;
            $this->run['checkpoints'][0]['gamets'] = $now;
        } elseif ($this->run['session_id'] !== $this->game->session || ($this->run['vars']['$load'] ?? $load) !== $load) {
            $this->rewind($now);
        }
        $this->run['session_id'] = $this->game->session;
        $this->run['vars']['$load'] = $load;
    }

    /** After a load the game no longer holds any order, so a run starts over from the newest step the loaded save had reached. */
    private function rewind(int $now): void
    {
        array_map(self::dropJob(...), $this->run['threads']);
        if ($now < $this->run['created_gamets']) {
            $this->run['status'] = 'rewound';
            $this->run['reason'] = 'loaded_before_script';
            $this->run['threads'] = array_map(static fn (array $thread): array => ['release' => null] + $thread, $this->run['threads']);
            $this->run['vars']['$held'] = [];

            return;
        }
        $kept = array_values(array_filter($this->run['checkpoints'], static fn (array $point): bool => $point['gamets'] <= $now));
        // The first kept checkpoint can be older than the load only when the twenty newest are all later; the oldest then stands in.
        $point = $kept === [] ? $this->run['checkpoints'][0] : $kept[count($kept) - 1];
        $this->run['checkpoints'] = $kept === [] ? [$point] : $kept;
        $this->run['vars'] = ['$log' => $this->run['vars']['$log'], '$threads' => 1, '$held' => []] + $point['vars'] + ['$used' => []];
        $this->run['threads'] = [self::thread('t0', null, [], $point['index'])];
        $this->log('program', 'rewound to step '.($point['index'] + 1).' after a load');
    }

    /** Gives every running thread its turn until each one waits, or the pass is used up. */
    private function pass(): void
    {
        $started = microtime(true);
        $budget = self::PASS_STEPS;
        if (time() - (int) strtotime((string) $this->run['created_at']) > self::MAX_SECONDS) {
            $this->fail('wall_clock_limit');

            return;
        }
        do {
            $moved = false;
            foreach (array_column($this->run['threads'], 'id') as $id) {
                while ($this->run['status'] === 'active' && $budget > 0 && (microtime(true) - $started) * 1000 < self::PASS_MS) {
                    $index = $this->threadIndex($id);
                    if ($index === null || $this->run['threads'][$index]['state'] !== 'running' || !$this->stepThread($index, $budget)) {
                        break;
                    }
                    $moved = true;
                    if ($this->run['executed'] > self::MAX_STEPS) {
                        $this->fail('instruction_limit');
                    }
                }
            }
        } while ($moved && $this->run['status'] === 'active' && $budget > 0 && (microtime(true) - $started) * 1000 < self::PASS_MS);
        if ($this->run['status'] === 'active' && $this->run['threads'][0]['state'] === 'done') {
            $this->run['status'] = 'completed';
        }
    }

    /** One move of one thread; false when it has to wait. */
    private function stepThread(int $index, int &$budget): bool
    {
        $thread = &$this->run['threads'][$index];
        if ($thread['op'] !== null) {
            return $this->settle($index);
        }
        if ($thread['join'] !== null) {
            return $this->checkJoin($index);
        }
        if ($thread['frames'] === []) {
            $thread['state'] = 'done';

            return false;
        }
        $frame = &$thread['frames'][count($thread['frames']) - 1];
        if (($frame['loop']['check'] ?? false) === true) {
            $budget--;

            return $this->loopCheck($index);
        }
        $list = self::listAt($this->run['program'], $frame['list']);
        if ($frame['i'] >= count($list)) {
            if ($frame['loop'] !== null) {
                $frame['loop']['count']++;
                $frame['loop']['check'] = true;
                $frame['i'] = 0;
            } else {
                $this->popFrame($index);
            }

            return true;
        }
        $budget--;
        $this->run['executed']++;
        if (!$this->execute($index, $list[$frame['i']])) {
            // A step that did start keeps its number, which is part of what the game knows its order by.
            if ($this->run['threads'][$index]['op'] === null) {
                $this->run['executed']--;
            }

            return false;
        }

        return true;
    }

    /** Starts one step. False only when it could not start in this pass. @param array<string, mixed> $node */
    private function execute(int $index, array $node): bool
    {
        $thread = &$this->run['threads'][$index];
        $here = [...self::top($thread)['list'], self::top($thread)['i']];
        switch ($node['type']) {
            case 'set':
                $old = $this->run['vars'][$node['var']] ?? 0;
                $new = $node['add'] === null ? $this->resolve($node['value']) : (is_int($old) || is_float($old) ? $old : 0) + $node['add'];
                if (self::roomLeft($new, self::VARIABLE_SIZE) < 0) {
                    $this->nodeFailed($index, $node, 'value_too_large');

                    return true;
                }
                $this->run['vars'][$node['var']] = $new;
                break;
            case 'log':
                $this->log($node['path'], $this->fill($node['text']));
                break;
            case 'if':
                $branch = $this->met($node['cond']) ? 'then' : 'else';
                if ($node[$branch] !== []) {
                    $thread['frames'][] = self::frame([...$here, $branch]);

                    return true;
                }
                break;
            case 'repeat':
                $thread['frames'][] = self::frame([...$here, 'body'], ['count' => 0, 'check' => true]);

                return true;
            case 'parallel':
                $children = [];
                foreach (array_keys($node['branches']) as $branch) {
                    $children[] = $child = 't'.$this->run['vars']['$threads']++;
                    $this->run['threads'][] = self::thread($child, $thread['id'], [...$here, 'branches', $branch]);
                }
                $thread['join'] = ['children' => $children, 'mode' => $node['join']];

                return true;
            case 'sleep':
                $thread['op'] = ['kind' => 'sleep', 'until' => microtime(true) + $node['seconds']];

                return true;
            case 'wait_until':
                $thread['op'] = ['kind' => 'watch', 'node' => $node, 'until' => microtime(true) + $node['timeout_s'], 'next' => 0];

                return true;
            case 'decide':
            case 'ask':
                return $this->startAsk($index, $node);
            case 'narrate':
                return $this->startNarration($index, $node);
            case 'remember':
            case 'event':
            case 'state':
                return $this->leaveSomething($index, $node);
            case 'stand':
                $npc = $this->performer($node['actor']);
                if ($npc === null) {
                    $this->nodeFailed($index, $node, "no_actor: {$node['actor']['var']} holds no NPC");

                    return true;
                }
                $held = $this->run['vars']['$held'];
                $this->run['vars']['$held'] = array_values(array_filter($held, static fn (array $one): bool => $one['npc'] !== $npc));
                foreach ($held as $one) {
                    if ($one['npc'] === $npc) {
                        $this->letGo($one);
                    }
                }
                if (!in_array(['npc' => $npc, 'kind' => 'sit'], $held, false)) {
                    // A Follow the script asked for earlier is not held, so it is let go here.
                    $this->letGo(['npc' => $npc, 'kind' => 'sit']);
                }
                break;
            default:
                return $this->startStep($index, $node);
        }
        $this->nextNode($index);

        return true;
    }

    /** Starts what an NPC does, once the people and text in it are known. @param array<string, mixed> $node */
    private function startStep(int $index, array $node): bool
    {
        $step = $node['step'];
        $npc = $node['actor'] === null ? null : $this->performer($node['actor']);
        $node['on_fail'] = $step['on_fail'] === 'abort' ? 'abort' : 'skip';
        if ($node['actor'] !== null && $npc === null) {
            $this->nodeFailed($index, $node, "no_actor: {$node['actor']['var']} holds no NPC");

            return true;
        }
        if (isset($step['target'])) {
            $target = $this->resolve($step['target']);
            if (!self::isNpc($target) || $target['npc'] === $npc) {
                $this->nodeFailed($index, $node, 'no_target: the target is not another person');

                return true;
            }
            $step['target'] = $target;
        }
        foreach (['text', 'item'] as $field) {
            if (isset($step[$field])) {
                $step[$field] = mb_substr(trim($this->fill($step[$field])), 0, ScriptValidator::MAX_SAY);
                if ($step[$field] === '') {
                    $this->nodeFailed($index, $node, "empty_{$field}");

                    return true;
                }
            }
        }
        if ($step['type'] === 'say' && $step['mode'] === 'improvise' && !$this->takeUse('model')) {
            $this->nodeFailed($index, $node, 'model_limit');

            return true;
        }
        $this->run['threads'][$index]['op'] = ['kind' => 'step', 'node' => $node, 'step' => $step, 'npc' => $npc];

        return $this->pollStep($index);
    }

    private function settle(int $index): bool
    {
        $thread = &$this->run['threads'][$index];
        $op = $thread['op'];
        switch ($op['kind']) {
            case 'sleep':
                if (microtime(true) < $op['until']) {
                    return false;
                }
                break;
            case 'watch':
                $now = microtime(true);
                if ($now < $op['next']) {
                    return false;
                }
                if (!$this->met($op['node']['cond'])) {
                    $thread['op']['next'] = $now + $op['node']['poll_ms'] / 1000;
                    if ($now < $op['until']) {
                        return false;
                    }
                    $thread['op'] = null;
                    $this->nodeFailed($index, $op['node'], 'timeout');

                    return true;
                }
                break;
            case 'ask':
                return $this->pollAsk($index);
            case 'narrate':
                return $this->pollNarration($index);
            case 'leave':
                // The pass that sent it never came back, so it may already be in the save.
                $this->log($op['node']['path'], "the {$op['node']['type']} was not confirmed; not sent again");
                break;
            default:
                return $this->pollStep($index);
        }
        $thread['op'] = null;
        $this->nextNode($index);

        return true;
    }

    private function pollStep(int $index): bool
    {
        $thread = &$this->run['threads'][$index];
        $step = &$thread['op']['step'];
        $now = $this->game->gamets();
        if ($step['state'] === 'pending') {
            if (($step['not_before_gamets'] ?? 0) > $now) {
                return false;
            }
            ScriptSteps::start($step, 'script:'.substr((string) $this->run['id'], 0, 8).":{$thread['id']}:{$this->run['executed']}", $now);
        }
        [$outcome, $reason] = $this->steps->run($step, $thread['op']['npc'], $thread['release'], $this->persist(...));
        $step['reason'] = $reason;
        if ($outcome === 'running') {
            return false;
        }
        if ($thread['release'] !== null) {
            $held = $thread['release'];
            $thread['release'] = null;
            if ($outcome === 'done' && $step['type'] === 'sit') {
                $this->run['vars']['$held'][] = $held;
            } else {
                $this->letGo($held);
            }
        }
        $node = $thread['op']['node'];
        if ($outcome === 'failed' && $step['on_fail'] === 'retry' && $step['attempt'] <= $step['retries']) {
            $this->log($node['path'], "attempt {$step['attempt']} failed: {$reason}; trying again");
            $step['state'] = 'pending';
            $step['not_before_gamets'] = $now + ScriptSteps::gametsOf(ScriptSteps::RETRY_MINUTES);

            return true;
        }
        unset($step);
        $thread['op'] = null;
        if ($outcome === 'done') {
            $this->nextNode($index);
        } else {
            $this->nodeFailed($index, $node, (string) $reason);
        }

        return true;
    }

    /** Asks a small model something through the model worker. @param array<string, mixed> $node */
    private function startAsk(int $index, array $node): bool
    {
        if ($this->models >= self::MODEL_PER_PASS) {
            return false;
        }
        $this->models++;
        if (!$this->takeUse('model')) {
            $this->askSettled($index, $node, null, 'model_limit');

            return true;
        }
        $request = $node['type'] === 'ask'
            ? ['prompt' => mb_substr($this->fill($node['prompt']), 0, ScriptValidator::MAX_TEXT), 'max_words' => $node['max_words']]
            : ['question' => mb_substr($this->fill($node['question']), 0, ScriptValidator::MAX_TEXT), 'options' => $node['options'], 'about' => $node['about']['npc'] ?? null];
        $job = ScriptModels::uuid();
        $this->run['threads'][$index]['op'] = ['kind' => 'ask', 'job' => $job, 'node' => $node, 'started' => microtime(true)];
        // The job has its own id, so a pass that stops between these two only times out.
        $this->persist();
        AutomationRun::addJob($job, (string) $this->run['playthrough_id'], (string) $this->run['id'], $node['type'], $request);
        Scripts::wake(true);

        return true;
    }

    private function pollAsk(int $index): bool
    {
        $op = $this->run['threads'][$index]['op'];
        $job = AutomationRun::job($op['job']);
        $settled = in_array($job['status'] ?? null, ['done', 'failed'], true);
        if (!$settled && microtime(true) - $op['started'] < self::ANSWER_SECONDS[$op['node']['type']]) {
            return false;
        }
        AutomationRun::deleteJob($op['job']);
        $this->run['threads'][$index]['op'] = null;
        $this->askSettled($index, $op['node'], $settled ? $job['answer'] : null, $settled ? $job['error'] : 'model_timeout');

        return true;
    }

    /** Has the private narrator speak, and waits until the line was heard. @param array<string, mixed> $node */
    private function startNarration(int $index, array $node): bool
    {
        $improvise = $node['mode'] === 'improvise';
        if ($improvise) {
            if ($this->models >= self::MODEL_PER_PASS) {
                return false;
            }
            $this->models++;
        }
        $text = mb_substr(trim($this->fill($node['text'])), 0, $improvise ? ScriptValidator::MAX_TEXT : ScriptValidator::MAX_NARRATION);
        $failure = $text === '' ? 'empty_text' : ($this->takeUse($improvise ? 'model' : 'narration') ? null : ($improvise ? 'model_limit' : 'narration_limit'));
        if ($failure !== null) {
            $this->nodeFailed($index, $node, $failure);

            return true;
        }
        $job = ScriptModels::uuid();
        $this->run['threads'][$index]['op'] = ['kind' => 'narrate', 'job' => $job, 'node' => $node, 'started' => microtime(true)];
        // Stored before the game is asked. When its answer is lost the line is waited for, never asked for twice.
        $this->persist();
        AutomationRun::addJob($job, (string) $this->run['playthrough_id'], (string) $this->run['id'], 'narrate', ['mode' => $node['mode'], 'text' => $text]);
        if (!$this->game->cue($job)) {
            AutomationRun::deleteJob($job);
            $this->run['threads'][$index]['op'] = null;
            $this->nodeFailed($index, $node, 'narrate_not_delivered');
        }

        return true;
    }

    private function pollNarration(int $index): bool
    {
        $op = $this->run['threads'][$index]['op'];
        $job = AutomationRun::job($op['job']);
        $settled = in_array($job['status'] ?? null, ['done', 'failed'], true);
        if (!$settled && microtime(true) - $op['started'] < self::ANSWER_SECONDS['narrate']) {
            return false;
        }
        AutomationRun::deleteJob($op['job']);
        $this->run['threads'][$index]['op'] = null;
        if ($settled && $job['error'] === null) {
            $this->nextNode($index);
        } else {
            $this->nodeFailed($index, $op['node'], $settled ? $job['error'] : 'turn_timeout');
        }

        return true;
    }

    /** decide always ends with one of its options, the first when no model answered; ask without an answer fails. @param array<string, mixed> $node */
    private function askSettled(int $index, array $node, ?string $answer, ?string $error): void
    {
        if ($node['type'] === 'decide') {
            $chosen = in_array($answer, $node['options'], true) ? $answer : $node['options'][0];
            $this->log($node['path'], "decided {$chosen}".($error === null ? '' : " ({$error}: the first option)"));
            $this->run['vars'][$node['into']] = $chosen;
        } elseif (trim((string) $answer) === '') {
            $this->nodeFailed($index, $node, $error ?? 'model_failed');

            return;
        } else {
            $this->run['vars'][$node['into']] = mb_substr(trim((string) $answer), 0, ScriptValidator::MAX_TEXT);
        }
        $this->nextNode($index);
    }

    /** remember, event and state: what a script leaves in the save. Each is stored as sent first, and sent once. @param array<string, mixed> $node */
    private function leaveSomething(int $index, array $node): bool
    {
        $kind = $node['type'] === 'remember' ? 'memory' : $node['type'];
        if (!$this->takeUse($kind)) {
            $this->nodeFailed($index, $node, "{$kind}_limit");

            return true;
        }
        $this->run['threads'][$index]['op'] = ['kind' => 'leave', 'node' => $node];
        $this->persist();
        $reason = null;
        try {
            $reason = match ($node['type']) {
                'remember' => $this->remember($node),
                'event' => $this->recordEvent($node),
                default => $this->setState($node),
            };
        } catch (InvalidArgumentException $error) {
            $reason = 'refused: '.mb_substr($error->getMessage(), 0, self::LOG_TEXT);
        } catch (Throwable $error) {
            \Logger::info('[automations] '.$node['type'].' failed: '.$error->getMessage());
            $reason = "{$node['type']}_failed";
        }
        $this->run['threads'][$index]['op'] = null;
        if ($reason === null) {
            $this->nextNode($index);
        } else {
            $this->nodeFailed($index, $node, $reason);
        }

        return true;
    }

    /** A private note the NPC remembers, on the same path as a note written on the NPC's page. @param array<string, mixed> $node */
    private function remember(array $node): ?string
    {
        $load = $this->game->context();
        $binding = AutomationFeed::noteBinding($this->game->playthrough, $node['npc']['npc']);
        if ($load === null || $binding === null) {
            return $load === null ? 'no_context' : 'unknown_npc';
        }
        $scope = ['session_id' => $this->game->session, 'playthrough_id' => $this->game->playthrough, 'generation' => (int) $load['generation'],
            'snapshot_sequence' => (int) $load['sequence'], 'runtime_variant' => 'flat'];
        (new NpcEditorEvent(static fn (array $scope, array $bindings, ?string $body, ?int $id): array => NpcRecentHistory::writeNote($scope, $bindings, $body, $id)))
            ->create($scope, [array_filter($binding, static fn (mixed $value): bool => $value !== null)],
                mb_substr(trim($this->fill($node['text'])), 0, self::MAX_REMEMBER));

        return null;
    }

    /** npc.action and player.action go into the save's history; every kind can start the triggers that wait for it. @param array<string, mixed> $node */
    private function recordEvent(array $node): ?string
    {
        $fields = array_map(fn (mixed $value): mixed => is_string($value) ? mb_substr($this->fill($value), 0, ScriptValidator::MAX_TEXT) : $value, $node['fields']);
        if (!str_starts_with($node['event_type'], 'plugin.')) {
            $load = $this->game->context();
            if ($load === null) {
                return 'no_context';
            }
            $player = (string) $load['player'];
            $names = [];
            foreach ($node['actors'] as $person) {
                $names[$person['role']] ??= $person['npc'] === 0 ? $player : $person['name'];
            }
            $who = $node['event_type'] === 'player.action' ? $player : $names['actor'];
            $people = array_values(array_unique([...array_values($names), $player]));
            if (AutomationFeed::recordEvent($this->game->playthrough, $load, (string) ($fields['text'] ?? "{$who} {$fields['action']}"),
                '|'.implode('|', $people).'|', (string) $load['location']) === null) {
                return 'save_changed';
            }
        }
        Scripts::happened($this->game->playthrough, 'event', ['type' => $node['event_type'], 'fields' => $fields, 'actors' => $node['actors']], (int) $this->run['depth']);

        return null;
    }

    /** @param array<string, mixed> $node */
    private function setState(array $node): ?string
    {
        AutomationFeed::setFact($this->game->playthrough, $node['npc']['npc'], $node['key'],
            mb_substr(trim((string) preg_replace('/\s+/u', ' ', $this->fill($node['value']))), 0, ScriptValidator::MAX_STATE_TEXT),
            $this->game->session, $node['minutes'] === null ? null : $node['minutes'] * 60);

        return null;
    }

    private function loopCheck(int $index): bool
    {
        $frame = &$this->run['threads'][$index]['frames'][count($this->run['threads'][$index]['frames']) - 1];
        $node = self::listAt($this->run['program'], array_slice($frame['list'], 0, -1));
        $over = $node['times'] !== null ? $frame['loop']['count'] >= $node['times'] : $frame['loop']['count'] >= ScriptValidator::MAX_UNTIL;
        if ($node['until'] !== null) {
            if ($over) {
                $this->log($node['path'], 'repeat stopped after '.ScriptValidator::MAX_UNTIL.' rounds (limit)');
            }
            $this->run['executed']++;
            $over = $over || $this->met($node['until']);
        }
        if ($over) {
            $this->popFrame($index);
        } else {
            $frame['loop']['check'] = false;
        }

        return true;
    }

    /** Ends a parallel step once all (or any) of its lists are done, and stops the rest. */
    private function checkJoin(int $index): bool
    {
        $thread = $this->run['threads'][$index];
        $states = [];
        foreach ($this->run['threads'] as $child) {
            if (in_array($child['id'], $thread['join']['children'], true)) {
                $states[$child['id']] = $child['state'];
            }
        }
        $running = array_keys($states, 'running', true);
        if ($running !== [] && ($thread['join']['mode'] === 'all' || !in_array('done', $states, true))) {
            return false;
        }
        foreach ($running as $id) {
            $this->stopThread($id);
        }
        $gone = $thread['join']['children'];
        foreach ($this->run['threads'] as $child) {
            if (in_array($child['parent'], $gone, true)) {
                $gone[] = $child['id'];
            }
        }
        $this->run['threads'] = array_values(array_filter($this->run['threads'], static fn (array $one): bool => !in_array($one['id'], $gone, true)));
        $index = (int) $this->threadIndex($thread['id']);
        $this->run['threads'][$index]['join'] = null;
        $this->nextNode($index);

        return true;
    }

    /** Drops the job a thread waits for, so nothing answers or speaks it any more. @param array<string, mixed> $thread */
    private static function dropJob(array $thread): void
    {
        if (in_array($thread['op']['kind'] ?? null, ['ask', 'narrate'], true)) {
            AutomationRun::deleteJob($thread['op']['job']);
        }
    }

    private function stopThread(string $id): void
    {
        foreach ($this->run['threads'] as $index => $thread) {
            if ($thread['parent'] === $id) {
                $this->stopThread($thread['id']);
            }
            if ($thread['id'] !== $id || $thread['state'] !== 'running') {
                continue;
            }
            $held = $thread['release'];
            self::dropJob($thread);
            $this->run['threads'][$index] = ['state' => 'cancelled', 'op' => null, 'release' => null] + $thread;
            if ($held !== null) {
                $this->letGo($held);
            }
        }
    }

    /** Lets every NPC go once an ended run is stored as ended. */
    private function tidyUp(): void
    {
        if (!$this->run['releasing']) {
            return;
        }
        if ($this->run['session_id'] === $this->game->session && ($this->run['vars']['$load'] ?? null) === $this->game->session.':'.$this->game->generation) {
            foreach ($this->run['threads'] as $thread) {
                if ($thread['state'] === 'running') {
                    $this->stopThread($thread['id']);
                }
                if ($thread['release'] !== null && $thread['state'] !== 'running') {
                    $this->letGo($thread['release']);
                }
            }
            foreach ($this->run['vars']['$held'] as $held) {
                $this->letGo($held);
            }
        }
        foreach ($this->run['threads'] as &$thread) {
            $thread['release'] = null;
            $thread['op'] = null;
            $thread['state'] = $thread['state'] === 'running' ? 'cancelled' : $thread['state'];
        }
        unset($thread);
        $this->run['vars']['$held'] = [];
        $this->run['releasing'] = false;
        $this->persist();
    }

    /** A lost answer is not asked again: the game drops a Wait by itself, and the player can always send an NPC away. @param array{npc: int, kind: string} $held */
    private function letGo(array $held): void
    {
        try {
            $this->steps->release($held);
        } catch (GameRpcException) {
            $this->log('program', 'the game did not confirm that an NPC was let go');
        }
    }

    private function fail(string $reason): void
    {
        $this->run['status'] = 'failed';
        $this->run['reason'] = mb_substr($reason, 0, 500);
    }

    /** @param array<string, mixed> $node */
    private function nodeFailed(int $index, array $node, string $reason): void
    {
        if (($node['on_fail'] ?? 'abort') === 'skip') {
            $this->log($node['path'], "skipped: {$reason}");
            $this->nextNode($index);

            return;
        }
        $this->run['threads'][$index]['state'] = 'failed';
        $this->run['threads'][$index]['reason'] = $reason;
        $this->fail("{$node['path']}: {$reason}");
    }

    /** Moves past a step. Between the steps of the main list nothing else is running, so a checkpoint is kept there. */
    private function nextNode(int $index): void
    {
        $thread = &$this->run['threads'][$index];
        $thread['frames'][count($thread['frames']) - 1]['i']++;
        if ($index === 0 && count($thread['frames']) === 1) {
            $this->run['checkpoints'][] = ['index' => $thread['frames'][0]['i'], 'gamets' => $this->game->gamets(),
                'vars' => array_diff_key($this->run['vars'], ['$log' => 1, '$load' => 1])];
            $this->run['checkpoints'] = array_slice($this->run['checkpoints'], -self::CHECKPOINTS);
        }
    }

    private function popFrame(int $index): void
    {
        array_pop($this->run['threads'][$index]['frames']);
        if ($this->run['threads'][$index]['frames'] === []) {
            $this->run['threads'][$index]['state'] = 'done';
        } else {
            $this->nextNode($index);
        }
    }

    private function takeUse(string $kind): bool
    {
        $used = $this->run['vars']['$used'][$kind] ?? 0;
        if ($used >= self::LIMITS[$kind]) {
            return false;
        }
        $this->run['vars']['$used'][$kind] = $used + 1;

        return true;
    }

    /** @param array<string, mixed> $cond */
    private function met(array $cond): bool
    {
        foreach (['all' => false, 'any' => true] as $join => $answer) {
            if (isset($cond[$join])) {
                foreach ($cond[$join] as $item) {
                    if ($this->met($item) === $answer) {
                        return $answer;
                    }
                }

                return !$answer;
            }
        }
        if (isset($cond['not'])) {
            return !$this->met($cond['not']);
        }
        $left = $this->operand($cond['left']);
        if ($cond['op'] === null) {
            return !in_array($left, [null, false, 0, 0.0, '', []], true);
        }
        $right = $this->operand($cond['right']);
        if ($cond['op'] === '==' || $cond['op'] === '!=') {
            return self::same($left, $right) === ($cond['op'] === '==');
        }
        if (!is_numeric($left) || !is_numeric($right)) {
            return false;
        }

        return match ($cond['op']) {
            '<' => $left < $right,
            '<=' => $left <= $right,
            '>' => $left > $right,
            default => $left >= $right,
        };
    }

    /** @param array<string, mixed> $operand */
    private function operand(array $operand): mixed
    {
        if (!isset($operand['read'])) {
            return $this->resolve($operand);
        }
        $npc = $operand['npc'] === null ? null : $this->resolve($operand['npc']);

        return $this->game->fact($operand['read'], self::isNpc($npc) ? $npc['npc'] : null);
    }

    /** NPCs are the same by id, text whatever its case, and numbers by value. */
    private static function same(mixed $left, mixed $right): bool
    {
        if (self::isNpc($left) || self::isNpc($right)) {
            return self::isNpc($left) && self::isNpc($right) && $left['npc'] === $right['npc'];
        }
        if (is_string($left) && is_string($right)) {
            return mb_strtolower($left) === mb_strtolower($right);
        }

        return is_numeric($left) && is_numeric($right) ? (float) $left === (float) $right : $left === $right;
    }

    /** The NPC id a step is for, or null when its variable holds none. @param array<string, mixed> $actor */
    private function performer(array $actor): ?int
    {
        $npc = $this->resolve($actor);

        return self::isNpc($npc) && $npc['npc'] > 0 ? $npc['npc'] : null;
    }

    /** What is left of $room after a value; it stops counting once that is used up. */
    private static function roomLeft(mixed $value, int $room): int
    {
        if (!is_array($value)) {
            return $room - 1 - (is_string($value) ? strlen($value) : 0);
        }
        $room--;
        foreach ($value as $item) {
            if ($room < 0) {
                break;
            }
            $room = self::roomLeft($item, $room);
        }

        return $room;
    }

    private static function isNpc(mixed $value): bool
    {
        return is_array($value) && is_int($value['npc'] ?? null);
    }

    /** @param array<string, mixed> $value */
    private function resolve(array $value): mixed
    {
        return match (true) {
            array_key_exists('lit', $value) => $value['lit'],
            isset($value['npc']) => ['npc' => $value['npc'], 'name' => $value['name']],
            isset($value['var']) => $this->run['vars'][$value['var']] ?? null,
            isset($value['list']) => array_map($this->resolve(...), $value['list']),
            default => null,
        };
    }

    /** Puts variables into text: {{name}}. */
    private function fill(string $text): string
    {
        return (string) preg_replace_callback('/\{\{\s*([a-z_][a-z0-9_]*)\s*\}\}/i', function (array $match): string {
            $value = $this->run['vars'][strtolower($match[1])] ?? null;

            return match (true) {
                is_bool($value) => $value ? 'true' : 'false',
                is_scalar($value) => (string) $value,
                self::isNpc($value) => (string) $value['name'],
                default => '',
            };
        }, $text);
    }

    private function log(string $path, string $text): void
    {
        $this->run['vars']['$log'][] = mb_substr("{$path}: {$text}", 0, self::LOG_TEXT);
        $this->run['vars']['$log'] = array_slice($this->run['vars']['$log'], -self::LOG_LINES);
    }

    private function persist(): void
    {
        $this->run['revision'] = AutomationRun::save($this->run) ?? throw new RunChanged('The run was changed meanwhile.');
    }

    private function threadIndex(string $id): ?int
    {
        $index = array_search($id, array_column($this->run['threads'], 'id'), true);

        return $index === false ? null : $index;
    }

    /** @param list<int|string> $list @return array<string, mixed> */
    private static function thread(string $id, ?string $parent, array $list, int $at = 0): array
    {
        return ['id' => $id, 'parent' => $parent, 'state' => 'running', 'frames' => [['i' => $at] + self::frame($list)], 'op' => null, 'join' => null,
            'release' => null, 'reason' => null];
    }

    /** @param list<int|string> $list @param array{count: int, check: bool}|null $loop @return array<string, mixed> */
    private static function frame(array $list, ?array $loop = null): array
    {
        return ['list' => $list, 'i' => 0, 'loop' => $loop];
    }

    /** @param array<string, mixed> $thread @return array<string, mixed> */
    private static function top(array $thread): array
    {
        return $thread['frames'][count($thread['frames']) - 1];
    }

    /** The list of steps, or the step, a path of indexes and block names leads to. @param array<mixed> $program @param list<int|string> $path @return array<mixed> */
    private static function listAt(array $program, array $path): array
    {
        foreach ($path as $key) {
            $program = $program[$key];
        }

        return $program;
    }
}
