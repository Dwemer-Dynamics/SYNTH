<?php

// Scores the current reader's visible summaries and diaries for a native dialogue turn.
declare(strict_types=1);

namespace Synth\Managers\MemoryManager;

use Synth\Bootstrap;
use Synth\Managers\ListenerManager\TurnAdmission;
use Synth\Managers\MemoryManager\MiniMe\MiniMeClient;

final class MemoryRecall
{
    private const HYBRID_THRESHOLD = 0.45;
    private const POST_HYBRID_THRESHOLD = 0.65;
    private const TEXT_THRESHOLD = 0.55;
    private const BEST_MATCH_FLOOR = 0.30;
    private const BEST_MATCH_MARGIN = 0.08;
    private const GAMETS_PER_DAY = 10_000_000;
    private const AGE_TIERS = [1, 2, 3, 5, 8, 13, 21, 34, 55, 89];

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
        if (empty(Bootstrap::claimedRequest()) || (Bootstrap::requestEvent()['json']['protocol_version'] ?? null) !== 2
            || !filter_var(Bootstrap::config('FEATURES')['MEMORY_EMBEDDING']['ENABLED'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            return [];
        }
        synth_protocol_assert_request_active();
        $automatic = is_array($input);
        if ($automatic && self::gameTime() <= 0) {
            return [];
        }
        // Even explicit search callers cannot supply the text of a native trigger.
        $origin = Bootstrap::requestEvent()['json'];
        if ($automatic || ($origin['type'] ?? '') === 'trigger') {
            $input = self::turnLine($automatic ? $input : [], $origin);
        }
        $line = synthNormalizeMemorySearchInput($input);
        if ($line === '' || ($reply !== null && trim($reply) === '')) {
            return [];
        }

        $text = $reply === null ? $line : $line . "\n" . $reply;
        if (str_contains($text, "\0") || strlen($text) > 65536 || !mb_check_encoding($text, 'UTF-8')) {
            return [];
        }
        $embedding = null;
        $eventType = Bootstrap::requestEvent()['json']['type'] ?? '';
        // Voice transcripts stay on the text path, including after the reply.
        if ($useVector && TurnAdmission::typedInput($origin ?? []) && Bootstrap::db()->isTransactionIdle()) {
            // Explicit searches and the independent post-reply search always run.
            $classify = $automatic && $reply === null && $actor !== ''
                && $eventType === 'input_text';
            try {
                $intent = (new MiniMeClient())->analyze($text, $classify, \synth_protocol_assert_request_active(...));
            } catch (\SYNTHProtocolCancelled $error) {
                throw $error;
            } catch (\Throwable $error) {
                $intent = null;
            }
            synth_protocol_assert_request_active();
            if (($intent['trigger'] ?? null) === false && !str_contains($line, '?') && preg_match('/[.!]$/', $line)) {
                return [];
            }
            $embedding = $intent['embedding'] ?? null;
        }
        // The reader and player occur throughout their own history. Keep their names out of the text rank.
        $names = $actor . ' ' . (string) Bootstrap::config('PLAYER_NAME');
        $terms = array_diff(
            synthNormalizeTsQueryTerms(mb_strtolower($text, 'UTF-8')),
            synthNormalizeTsQueryTerms(mb_strtolower($names, 'UTF-8')),
            ['remember', 'remembers', 'remembered', 'remind', 'recall', 'memory', 'memories', 'forget', 'forgot']
        );
        $rows = synth_memory_recall(Bootstrap::db(), $actor, $terms, $timeFloor, $embedding);

        synth_protocol_assert_request_active();
        return self::select($rows, self::gameTime(), $reply !== null, $limit);
    }

    /**
     * Up to $limit passing matches, best first. Both pools are ordered by score. Only a hybrid leader can qualify below its cutoff,
     * and only before the reply when neither pool contains a passing match.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private static function select(array $rows, int $now, bool $afterReply, int $limit): array
    {
        $passing = [];
        $leader = null;
        $leaderScore = 0.0;
        $runnerUp = 0.0;
        $floor = self::BEST_MATCH_FLOOR;
        $hybridThreshold = $afterReply ? self::POST_HYBRID_THRESHOLD : self::HYBRID_THRESHOLD;
        foreach ($rows as $row) {
            $score = (float) $row['recall_score'];
            $hybrid = $row['distance'] !== null;
            $age = intdiv(max(0, $now - (int) $row['gamets_truncated']), self::GAMETS_PER_DAY);
            $rise = 0.01 * count(array_filter(self::AGE_TIERS, static fn (int $days): bool => $age >= $days));
            $threshold = ($hybrid ? $hybridThreshold : self::TEXT_THRESHOLD) + $rise;
            if ($score >= $threshold) {
                $passing[] = $row;
            } elseif (!$afterReply && $hybrid) {
                if ($score > $leaderScore) {
                    $runnerUp = $leaderScore;
                    $leaderScore = $score;
                    $leader = $row;
                    $floor = self::BEST_MATCH_FLOOR + $rise;
                } else {
                    $runnerUp = max($runnerUp, $score);
                }
            }
        }
        if ($passing !== []) {
            usort($passing, static fn (array $a, array $b): int => [(float) $b['recall_score'], $b['gamets_truncated']]
                <=> [(float) $a['recall_score'], $a['gamets_truncated']]);

            return array_slice($passing, 0, max(1, $limit));
        }
        if ($leader !== null && $leaderScore >= $floor && round($leaderScore - $runnerUp, 14) >= self::BEST_MATCH_MARGIN) {
            return [$leader];
        }

        return [];
    }
}
