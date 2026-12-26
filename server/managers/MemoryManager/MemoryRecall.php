<?php

// Scores the current reader's visible summaries and diaries for a native dialogue turn.
declare(strict_types=1);

namespace Synth\Managers\MemoryManager;

use Synth\Bootstrap;
use Synth\Managers\ListenerManager\TurnAdmission;
use Synth\Managers\MemoryManager\MiniMe\MiniMeClient;
use Synth\Managers\MemoryManager\MiniMe\MiniMePrefetch;

final class MemoryRecall
{
    private const HYBRID_THRESHOLD = 0.45;
    private const POST_HYBRID_THRESHOLD = 0.65;
    private const TEXT_THRESHOLD = 0.55;
    private const BEST_MATCH_FLOOR = 0.30;
    private const BEST_MATCH_MARGIN = 0.08;
    private const GAMETS_PER_DAY = 10_000_000;
    private const AGE_TIERS = [1, 2, 3, 5, 8, 13, 21, 34, 55, 89];
    private const AUDIT_TOP_CANDIDATES = 10;

    /** @var list<array<string, mixed>> Request-scoped audit records for every memory search of a dialogue turn. */
    private static array $audits = [];

    /** @var array{request_id: string, text: string, classify: bool, pending: MiniMePrefetch}|null */
    private static ?array $pendingPrefetch = null;

    /** Returns the most recent memory search audit record, or null if none occurred yet. */
    public static function lastAudit(): ?array
    {
        return self::$audits === [] ? null : self::$audits[array_key_last(self::$audits)];
    }

    /**
     * Returns all memory search audit records captured since the last resetAudits() call.
     *
     * @return list<array<string, mixed>>
     */
    public static function audits(): array
    {
        return self::$audits;
    }

    /** Clears captured request-scoped memory search audit records and any unused MiniMe prefetch. */
    public static function resetAudits(): void
    {
        self::$audits = [];
        self::clearPrefetch();
    }

    /** Aborts and clears any in-flight MiniMe prefetch handle bundle. */
    public static function clearPrefetch(): void
    {
        if (self::$pendingPrefetch !== null) {
            $pending = self::$pendingPrefetch['pending'];
            self::$pendingPrefetch = null;
            MiniMeClient::abortAnalyze($pending);
        }
    }

    /** Returns whether an unconsumed MiniMe prefetch is currently registered (test helper). */
    public static function hasPendingPrefetch(): bool
    {
        return self::$pendingPrefetch !== null && !self::$pendingPrefetch['pending']->isClosed();
    }

    /** Installs a prefetch bundle directly (used by unit tests verifying mismatch/early-return cleanup). */
    public static function registerPrefetchForTest(string $requestId, string $text, bool $classify, MiniMePrefetch $pending): void
    {
        self::clearPrefetch();
        self::$pendingPrefetch = [
            'request_id' => $requestId,
            'text' => $text,
            'classify' => $classify,
            'pending' => $pending,
        ];
    }

    /**
     * Kicks off non-blocking MiniMe curl_multi prefetch after TurnMainLock::acquire() and
     * TurnInput::rewritePlayerSpeech() so the 400ms timeout never expires waiting on the lock,
     * while overlapping MiniMe with TurnProfileLoader and TurnHistoryLoader.
     */
    public static function prefetchForTurn(\Synth\Managers\DialogueManager\TurnContext $turn): void
    {
        self::clearPrefetch();
        if (empty(Bootstrap::claimedRequest())) {
            return;
        }
        $event = Bootstrap::requestEvent()['json'] ?? [];
        if (($event['protocol_version'] ?? null) !== 2
            || ($event['type'] ?? '') !== 'input_text'
            || !TurnAdmission::typedInput($event)
            || !filter_var(Bootstrap::config('FEATURES')['MEMORY_EMBEDDING']['ENABLED'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            return;
        }
        synth_protocol_assert_request_active();
        $rawLine = self::turnLine(is_array($turn->gameRequest) ? $turn->gameRequest : []);
        $line = function_exists('synthNormalizeMemorySearchInput')
            ? synthNormalizeMemorySearchInput($rawLine)
            : trim($rawLine);
        if ($line === '' || str_contains($line, "\0") || strlen($line) > 65536 || !mb_check_encoding($line, 'UTF-8')) {
            return;
        }
        $client = new MiniMeClient();
        if (!$client->enabled()) {
            return;
        }
        $pending = $client->startAnalyze($line, true);
        if ($pending === null) {
            return;
        }
        self::$pendingPrefetch = [
            'request_id' => strval($event['request_id'] ?? ''),
            'text' => $line,
            'classify' => true,
            'pending' => $pending,
        ];
    }

    /** The request timestamp may be wall time. Only the bound scene supplies game days. */
    public static function gameTime(): int
    {
        return (int) (Bootstrap::config('SYNTH_TURN_WORLD_STATE')['game_time_ticks'] ?? 0);
    }

    /** Keep action results, trigger instructions and serialized context out of the embedding request. */
    public static function turnLine(array $request, ?array &$origin = null): string
    {
        $event = Bootstrap::requestEvent()['json'] ?? [];
        $origin = $event;
        if (synth_protocol_owns_rechat($event)) {
            require_once dirname(__DIR__) . '/Conversation/Rechat/synth_rechat_history.php';
            try {
                $history = synth_rechat_history(Bootstrap::db(), $event, $origin);
            } catch (\SYNTHProtocolCancelled $error) {
                throw $error;
            } catch (\Throwable $error) {
                return '';
            }
            // Only the verified player root is prepended. A bounded history can omit it.
            $root = $history['messages'][0] ?? null;
            return ($root['role'] ?? null) === 'player' && is_string($root['text'] ?? null)
                ? trim($root['text']) : '';
        }
        if (!in_array($event['type'] ?? '', ['input_text', 'input_audio'], true)) {
            return '';
        }

        $line = trim((string) Bootstrap::config('SYNTH_PLAYER_INPUT_TEXT'));
        // A spoken rewrite replaces the original ** instruction after the input adapter ran.
        if (str_starts_with($line, '**') && Bootstrap::config('PLAYER_RESPEECH')) {
            return synthMemorySearchInputFromRequest($request);
        }

        return $line;
    }

    /**
     * Only a completed player statement can skip the initial search.
     * A failed embedding leaves the same scoped search available on text alone.
     *
     * @param array|string $input Automatic turn request or explicit memory query.
     * @return list<array<string, mixed>> At most $limit memories, each retaining its source and revision.
     */
    public static function search(array|string $input, string $actor, int $timeFloor, bool $useVector, ?string $reply = null, int $limit = 1): array
    {
        $phase = $reply === null ? 'prompt' : 'after_reply';
        $started = hrtime(true);
        $audit = [
            'phase' => $phase,
            'actor' => $actor,
            'search_mode' => 'none',
            'query_terms' => [],
            'minime' => ['attempted' => false, 'trigger' => null, 'embedding' => false, 'duration_ms' => 0.0, 'calls' => []],
            'outcome' => 'disabled',
            'reason' => '',
            'selected_ids' => [],
            'candidates' => [],
            'elapsed_ms' => 0.0,
        ];
        if (empty(Bootstrap::claimedRequest()) || (Bootstrap::requestEvent()['json']['protocol_version'] ?? null) !== 2
            || !filter_var(Bootstrap::config('FEATURES')['MEMORY_EMBEDDING']['ENABLED'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            self::clearPrefetch();
            $audit['reason'] = 'Memory search is disabled or the request is not a claimed v2 dialogue turn.';
            self::recordAudit($audit, $started);
            return [];
        }
        synth_protocol_assert_request_active();
        $automatic = is_array($input);
        if ($automatic && self::gameTime() <= 0) {
            self::clearPrefetch();
            $audit['outcome'] = 'skipped';
            $audit['reason'] = 'Game time is not available for this turn.';
            self::recordAudit($audit, $started);
            return [];
        }
        // Even explicit search callers cannot supply the text of a native trigger.
        $origin = Bootstrap::requestEvent()['json'];
        if ($automatic || ($origin['type'] ?? '') === 'trigger') {
            $input = self::turnLine($automatic ? $input : [], $origin);
        }
        $line = synthNormalizeMemorySearchInput($input);
        if ($line === '' || ($reply !== null && trim($reply) === '')) {
            self::clearPrefetch();
            $audit['outcome'] = 'skipped';
            $audit['reason'] = 'Search query text is empty.';
            self::recordAudit($audit, $started);
            return [];
        }

        $text = $reply === null ? $line : $line . "\n" . $reply;
        if (str_contains($text, "\0") || strlen($text) > 65536 || !mb_check_encoding($text, 'UTF-8')) {
            self::clearPrefetch();
            $audit['outcome'] = 'skipped';
            $audit['reason'] = 'Search text failed UTF-8 or size validation.';
            self::recordAudit($audit, $started);
            return [];
        }
        $embedding = null;
        $eventType = Bootstrap::requestEvent()['json']['type'] ?? '';
        // Voice transcripts stay on the text path, including after the reply.
        if ($useVector && TurnAdmission::typedInput($origin ?? []) && Bootstrap::db()->isTransactionIdle()) {
            // Explicit searches and the independent post-reply search always run.
            $classify = $automatic && $reply === null && $actor !== ''
                && $eventType === 'input_text';
            $client = new MiniMeClient();
            $audit['minime']['attempted'] = true;
            $requestId = strval(Bootstrap::requestEvent()['json']['request_id'] ?? '');
            $prefetched = null;
            if (self::$pendingPrefetch !== null
                && self::$pendingPrefetch['request_id'] === $requestId
                && self::$pendingPrefetch['text'] === $text
                && self::$pendingPrefetch['classify'] === $classify) {
                $prefetched = self::$pendingPrefetch['pending'];
                self::$pendingPrefetch = null;
            } else {
                // Always abort an unconsumed/mismatched prefetch instead of leaving sockets open.
                self::clearPrefetch();
            }
            try {
                $intent = $prefetched !== null
                    ? $client->finishAnalyze($prefetched, \synth_protocol_assert_request_active(...))
                    : $client->analyze($text, $classify, \synth_protocol_assert_request_active(...));
            } catch (\SYNTHProtocolCancelled $error) {
                throw $error;
            } catch (\Throwable $error) {
                $intent = null;
            }
            $audit['minime']['calls'] = $client->lastCalls();
            $audit['minime']['duration_ms'] = $client->totalDurationMs();
            $audit['minime']['trigger'] = $intent['trigger'] ?? null;
            $audit['minime']['embedding'] = is_array($intent['embedding'] ?? null);
            synth_protocol_assert_request_active();
            if (($intent['trigger'] ?? null) === false && !str_contains($line, '?') && preg_match('/[.!]$/', $line)) {
                $audit['outcome'] = 'skipped';
                $audit['reason'] = 'MiniMe memory-trigger classified this completed statement as NO_TRIGGER.';
                self::recordAudit($audit, $started);
                return [];
            }
            $embedding = $intent['embedding'] ?? null;
        } else {
            self::clearPrefetch();
        }
        // The reader and player occur throughout their own history. Keep their names out of the text rank.
        $names = $actor . ' ' . (string) Bootstrap::config('PLAYER_NAME');
        $terms = array_values(array_diff(
            synthNormalizeTsQueryTerms(mb_strtolower($text, 'UTF-8')),
            synthNormalizeTsQueryTerms(mb_strtolower($names, 'UTF-8')),
            ['remember', 'remembers', 'remembered', 'remind', 'recall', 'memory', 'memories', 'forget', 'forgot']
        ));
        $audit['search_mode'] = $embedding !== null ? 'hybrid' : 'full_text';
        $audit['query_terms'] = array_slice($terms, 0, 24);
        try {
            $rows = synth_memory_recall(Bootstrap::db(), $actor, $terms, $timeFloor, $embedding);
        } catch (\SYNTHProtocolCancelled $error) {
            throw $error;
        } catch (\Throwable $error) {
            $audit['outcome'] = 'failed';
            $audit['reason'] = 'Memory query failed (' . $error::class . ').';
            self::recordAudit($audit, $started);
            throw $error;
        }

        synth_protocol_assert_request_active();
        $scored = self::scoreCandidates($rows, self::gameTime(), $reply !== null, $limit);
        $audit['candidates'] = array_slice($scored['candidates'], 0, self::AUDIT_TOP_CANDIDATES);
        $audit['selected_ids'] = array_values(array_map(
            static fn (array $row): int => (int) ($row['id'] ?? $row['rowid'] ?? 0),
            $scored['selected']
        ));
        $audit['outcome'] = $scored['selected'] === [] ? 'none' : 'found';
        $audit['reason'] = $scored['reason'];
        self::recordAudit($audit, $started);

        return $scored['selected'];
    }

    /**
     * Scores recall candidates and marks which rule admitted (`passed_by`) or rejected (`dropped`) each one (#233).
     *
     * @param list<array<string, mixed>> $rows
     * @return array{selected: list<array<string, mixed>>, candidates: list<array<string, mixed>>, reason: string}
     */
    public static function scoreCandidates(array $rows, int $now, bool $afterReply, int $limit): array
    {
        $passing = [];
        $leader = null;
        $leaderIdx = null;
        $leaderScore = 0.0;
        $leaderFloor = self::BEST_MATCH_FLOOR;
        $runnerUp = 0.0;
        $hybridThreshold = $afterReply ? self::POST_HYBRID_THRESHOLD : self::HYBRID_THRESHOLD;
        $evaluated = [];

        foreach ($rows as $idx => $row) {
            $score = (float) ($row['recall_score'] ?? 0.0);
            $hybrid = ($row['distance'] ?? null) !== null;
            $age = intdiv(max(0, $now - (int) ($row['gamets_truncated'] ?? 0)), self::GAMETS_PER_DAY);
            $rise = 0.01 * count(array_filter(self::AGE_TIERS, static fn (int $days): bool => $age >= $days));
            $threshold = round(($hybrid ? $hybridThreshold : self::TEXT_THRESHOLD) + $rise, 4);
            $entry = [
                'id' => (int) ($row['id'] ?? $row['rowid'] ?? 0),
                'score' => round($score, 4),
                'threshold' => $threshold,
                'hybrid' => $hybrid,
                'age_days' => $age,
                'passed_by' => null,
                'dropped' => null,
                'row_index' => $idx,
            ];
            if ($score >= $threshold) {
                $entry['passed_by'] = 'threshold';
                $passing[] = ['row' => $row, 'eval_index' => count($evaluated)];
            } else {
                $entry['dropped'] = 'below_threshold';
                if (!$afterReply && $hybrid) {
                    if ($score > $leaderScore) {
                        $runnerUp = $leaderScore;
                        $leaderScore = $score;
                        $leader = $row;
                        $leaderIdx = count($evaluated);
                        $leaderFloor = self::BEST_MATCH_FLOOR + $rise;
                    } else {
                        $runnerUp = max($runnerUp, $score);
                    }
                }
            }
            $evaluated[] = $entry;
        }

        $selected = [];
        $reason = 'No candidate memory matched the query.';
        if ($passing !== []) {
            usort($passing, static fn (array $a, array $b): int => [(float) $b['row']['recall_score'], $b['row']['gamets_truncated'] ?? 0]
                <=> [(float) $a['row']['recall_score'], $a['row']['gamets_truncated'] ?? 0]);
            $cap = max(1, $limit);
            foreach ($passing as $rank => $item) {
                if ($rank < $cap) {
                    $selected[] = $item['row'];
                } else {
                    $evaluated[$item['eval_index']]['passed_by'] = null;
                    $evaluated[$item['eval_index']]['dropped'] = 'rank_limit';
                }
            }
            $reason = sprintf('%d %s passed the recall score threshold.', count($selected), count($selected) === 1 ? 'memory' : 'memories');
        } elseif ($leader !== null && $leaderIdx !== null) {
            $margin = round($leaderScore - $runnerUp, 14);
            if ($leaderScore >= $leaderFloor && $margin >= self::BEST_MATCH_MARGIN) {
                $evaluated[$leaderIdx]['passed_by'] = 'best_match_leader';
                $evaluated[$leaderIdx]['dropped'] = null;
                $selected = [$leader];
                $reason = sprintf('Top hybrid candidate passed by best-match leader rule (score %.3f >= floor %.3f, margin %.3f).', $leaderScore, $leaderFloor, $margin);
            } elseif ($leaderScore < $leaderFloor) {
                $evaluated[$leaderIdx]['dropped'] = 'below_leader_floor';
                $reason = sprintf('Best hybrid candidate scored %.3f, below the leader floor %.3f.', $leaderScore, $leaderFloor);
            } else {
                $evaluated[$leaderIdx]['dropped'] = 'below_leader_margin';
                $reason = sprintf('Best hybrid candidate margin %.3f was below %.2f.', $margin, self::BEST_MATCH_MARGIN);
            }
        } elseif ($rows !== []) {
            $reason = sprintf('All %d candidate memories scored below threshold.', count($rows));
        }

        usort($evaluated, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);
        $candidates = array_map(static function (array $item): array {
            unset($item['row_index']);
            return $item;
        }, $evaluated);

        return ['selected' => $selected, 'candidates' => $candidates, 'reason' => $reason];
    }

    /**
     * @param array<string, mixed> $audit
     */
    private static function recordAudit(array $audit, int $startedNs): void
    {
        $audit['elapsed_ms'] = round((hrtime(true) - $startedNs) / 1_000_000, 2);
        self::$audits[] = $audit;
        if (count(self::$audits) > 20) {
            array_shift(self::$audits);
        }
        if (class_exists('Logger')) {
            \Logger::info('[MEMORY RECALL AUDIT] ' . json_encode([
                'phase' => $audit['phase'],
                'mode' => $audit['search_mode'],
                'outcome' => $audit['outcome'],
                'reason' => $audit['reason'],
                'selected' => count($audit['selected_ids']),
                'candidates' => count($audit['candidates']),
                'minime_ms' => $audit['minime']['duration_ms'],
                'elapsed_ms' => $audit['elapsed_ms'],
            ], JSON_UNESCAPED_SLASHES));
        }
    }
}
