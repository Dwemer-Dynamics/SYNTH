<?php

declare(strict_types=1);

namespace Synth\Managers\MemoryManager;

use InvalidArgumentException;
use UnexpectedValueException;

/** One reader's visible dialogue. Keep the conversation boundaries with the evidence across retries and rebuilds. */
final class ConversationWindow
{
    public const QUIET_TICKS = 208333; // 30 game minutes
    private const TARGET_CONVERSATIONS = 12;
    private const TOKENS_PER_CONVERSATION = 80; // Estimate for a short record, tags and JSON framing.
    private const MAX_EVENTS = 150;
    private const SPOKEN = ['inputtext', 'inputtext_s', 'chat'];

    // Account for the metadata override that setOldGlobals applies later, without loading keys during capture.
    public static function tokenBudget(array $settings): int
    {
        $metadata = json_decode($settings['metadata'] ?? '{}', true);
        $driver = $settings['driver'] ?? '';

        return \Synth\Managers\PromptManager\PromptControls::tokens('memory_summary', (int) ($metadata['MAX_TOKENS_MEMORY'] ?? \Synth\Bootstrap::config('CONNECTOR')[$driver]['MAX_TOKENS_MEMORY']
            ?? $settings['max_tokens'] ?? 1024));
    }

    public static function capacity(int $tokens): int
    {
        return min(self::TARGET_CONVERSATIONS, max(1, intdiv($tokens, self::TOKENS_PER_CONVERSATION)));
    }

    public static function capture(array $rows, int $minimumEvents, int $intervalTicks, int $settledCutoff, int $tokens = 1024): ?array
    {
        if ($minimumEvents < 1 || $minimumEvents > self::MAX_EVENTS || $intervalTicks < 1) {
            throw new InvalidArgumentException('Invalid native memory batch limits');
        }

        $capacity = self::capacity($tokens);
        // Only a visible, already qualified window can admit its exact uncaptured tail below the minimum.
        if ((int) ($rows[0]['continuation'] ?? 0) === 1) {
            $minimumEvents = 1;
        }
        $eligible = 0;
        $nextId = null;
        $events = [];
        $text = '';
        $starts = [];
        $scene = $bucket = $lastSpoken = null;
        $participants = [];
        foreach ($rows as $row) {
            $ticks = (int) $row['gamets'];
            $type = (string) $row['type'];
            $location = trim(preg_replace('/\s+/u', ' ', (string) ($row['source_location'] ?? '')));
            // Use the same locale-aware key that qualified this group in the query.
            $sceneKey = $row['scene_location'] ?? strtolower($location);
            if ($scene !== null && ($sceneKey === '' || $sceneKey !== $scene)) {
                break;
            }
            $scene = $sceneKey;
            $spoken = in_array($type, self::SPOKEN, true);
            $actors = array_filter([(int) ($row['speaker_id'] ?? 0), (int) ($row['listener_id'] ?? 0)]);
            $continues = $lastSpoken !== null && $ticks - $lastSpoken < self::QUIET_TICKS
                && $type !== 'conversation_start'
                && (!$spoken || !$actors || !$participants || array_intersect($actors, $participants));

            // Keep the original bucket until the conversation ends. Short segments can share the next
            // segment in this location, but never let the one-hour settlement cutoff bisect speech.
            $current = (int) round($ticks / $intervalTicks);
            if ($current !== $bucket && !$continues) {
                if ($eligible >= $minimumEvents) {
                    break;
                }
                $bucket = $current;
            }
            if ($ticks >= $settledCutoff) {
                if ($continues) {
                    return null;
                }
                break;
            }
            $line = trim((string) $row['data']);
            if ($line === '') {
                break;
            }
            ++$eligible;
            if (!$continues) {
                $participants = [];
                $lastSpoken = null;
            }
            if ($spoken) {
                $participants = array_unique([...$participants, ...$actors]);
                $lastSpoken = $ticks;
            } elseif ($type === 'conversation_end') {
                $lastSpoken = null;
                $participants = [];
            }

            // After the first cut, read only far enough to qualify the bucket. Never skip a row to fit a later one.
            $startsConversation = $spoken && !$continues;
            $separator = $events ? "\n\n" : '';
            if ($nextId !== null || count($events) === self::MAX_EVENTS
                || ($startsConversation && count($starts) === $capacity)
                || strlen($text) + strlen($separator) + strlen($line) > 65536) {
                $nextId ??= (int) $row['history_event_id'];
                if ($eligible >= $minimumEvents) {
                    break;
                }
                continue;
            }
            if ($startsConversation) {
                $starts[] = count($events);
            }
            $events[] = [
                'history_event_id' => (int) $row['history_event_id'], 'type' => $type,
                'gamets' => $ticks, 'location' => $location, 'data' => $line,
            ];
            $text .= $separator . $line;
        }
        if (!$events || $eligible < $minimumEvents) {
            return null;
        }
        $payload = ['schema' => 'synth.memory.input.v1', 'events' => $events];
        if ($nextId !== null) {
            $payload['continue_at'] = $nextId;
        }
        if (count($starts) > 1) {
            $payload['conversation_starts'] = $starts;
        }

        return [
            'input_payload' => $payload, 'packed_message' => $text,
            'source_hash' => hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)),
            'first_gamets' => $events[0]['gamets'], 'last_gamets' => $events[array_key_last($events)]['gamets'],
        ];
    }

    /** Existing single-summary inputs, including already checkpointed jobs, have no numbered conversations. */
    public static function starts(array $input): array
    {
        if (!array_key_exists('conversation_starts', $input)) {
            return [];
        }
        $starts = $input['conversation_starts'];
        if (!is_array($starts) || !array_is_list($starts) || count($starts) < 2 || count($starts) > self::MAX_EVENTS) {
            throw new InvalidArgumentException('Invalid memory conversation count');
        }
        $last = -1;
        foreach ($starts as $position) {
            if (!is_int($position) || $position <= $last
                || !in_array($input['events'][$position]['type'] ?? null, self::SPOKEN, true)) {
                throw new InvalidArgumentException('Invalid memory conversation boundary');
            }
            $last = $position;
        }

        return $starts;
    }

    /** Keep event text inside JSON so it cannot add a marker of its own. */
    public static function history(array $events, array $starts): string
    {
        $lines = [];
        $number = 0;
        foreach ($events as $position => $event) {
            if (($starts[$number] ?? null) === $position) {
                ++$number;
                $lines[] = "--- Conversation {$number} ---";
            }
            $lines[] = json_encode($event, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        }

        return implode("\n", $lines);
    }

    /** Require exactly one bounded text per frozen number before accepting or replaying a checkpoint. */
    public static function summaries(string $answer, int $count): array
    {
        if ($count === 0) {
            return [$answer];
        }
        // Some summary connectors wrap an otherwise valid response in a Markdown code block.
        if (preg_match('/\A```(?:json)?\s*(\{.*\})\s*```\z/is', $answer, $match)) {
            $answer = $match[1];
        }
        $response = json_decode($answer, false, 8, JSON_THROW_ON_ERROR);
        $memories = $response->memories ?? null;
        if (!is_array($memories) || count($memories) !== $count) {
            throw new UnexpectedValueException('Incomplete memory response');
        }
        $summaries = [];
        foreach ($memories as $memory) {
            $number = $memory->conversation ?? null;
            if (!is_int($number) || $number < 1 || $number > $count || isset($summaries[$number])
                || !is_string($memory->summary ?? null) || trim($memory->summary) === '' || str_contains($memory->summary, "\0")) {
                throw new UnexpectedValueException('Invalid memory response');
            }
            $text = trim($memory->summary);
            if (strlen($text) > 65536 || substr_count(strtolower($text), '#tags:') !== 1
                || !preg_match('/\A.+\R#Tags:\h*#[\p{L}\p{N}_][^\r\n]*\z/su', $text)) {
                throw new UnexpectedValueException('Missing or invalid memory tags');
            }
            $summaries[$number] = $text;
        }
        ksort($summaries);

        return array_values($summaries);
    }
}
