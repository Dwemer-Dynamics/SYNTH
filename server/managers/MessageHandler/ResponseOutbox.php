<?php

declare(strict_types=1);

namespace Synth\Managers\MessageHandler;

use Synth\Core\DbManager\Dao\MessageQueueDao;
use Synth\Core\DbManager\Dao\RequestExecutionDao;

/**
 * Puts the replies of dialogue turns through the durable queue for a session that negotiated `message.outbox` (owner's
 * decision: dialogue and narrator turns only; context, status and other replies stay stream-only). When such a request's
 * terminal outcome is stored, each NDJSON line of its replayable body (response start, dialogue lines, actions, status,
 * narrator lines, response end) becomes one completed message, in order, typed by its line type and keyed by its line id. The game still reads the reply as a stream; the queue is how it gets the lines again when the stream
 * broke, and how it acknowledges them. Only the last line is announced (message_available), after the outcome commits.
 */
final class ResponseOutbox
{
    public const CAPABILITY = 'message.outbox';
    /** The v2 events that start a dialogue or narrator turn; only their replies are queued. */
    public const DIALOGUE_TURN_EVENTS = ['input_text', 'input_audio', 'activate', 'trigger', 'action_result', 'narrator_turn'];
    /** Most lines one replay returns; a reply has far fewer. */
    public const REPLAY_LIMIT = 64;

    /** Whether this request's replies are queued: the server queue is on and the v2 session listed the capability. */
    public static function negotiated(array $event): bool
    {
        return MessageHandler::enabled() && ($event['protocol_version'] ?? 1) === 2
            && is_string($event['session_id'] ?? null) && $event['session_id'] !== ''
            && in_array(self::CAPABILITY, (array) ($event['capabilities'] ?? []), true);
    }

    /**
     * Stores the lines of one stored reply body and returns the id of its announced (last) line, or null when nothing was
     * queued. Called once the outcome is committed; any failure throws to the caller.
     */
    public static function record(object $db, array $event, string $body): ?int
    {
        if (!self::negotiated($event) || !in_array($event['type'] ?? null, self::DIALOGUE_TURN_EVENTS, true) || $body === '') {
            return null;
        }
        $lines = [];
        foreach (explode("\n", rtrim($body, "\n")) as $wire) {
            $line = json_decode($wire, true);
            // A reply that is not NDJSON response lines (an HTTP error document) has nothing to queue.
            if (!is_array($line) || !is_string($line['type'] ?? null) || preg_match('/^[a-z_]{1,64}$/D', $line['type']) !== 1
                || !is_string($line['line_id'] ?? null) || $line['line_id'] === '') {
                return null;
            }
            $lines[] = ['type' => $line['type'], 'line_id' => $line['line_id'], 'json' => $wire];
        }
        if ($lines === []) {
            return null;
        }
        $dao = MessageQueueDao::current($db);
        $generation = intval($event['generation'] ?? 0);
        $dao->cancelOlderGenerations(strval($event['session_id']), $generation);
        $last = end($lines)['line_id'];
        $ids = $dao->recordLines(strval($event['session_id']), strval($event['request_id'] ?? ''), $generation, $lines, $last,
            MessageHandler::LIFETIME_SECONDS);

        return $ids[$last] ?? null;
    }

    /**
     * The `synth.message.replay.v1` document of one request: its unacknowledged reply lines, oldest first, marked delivered,
     * and the request's delivery state (`unknown` when this session has no such request).
     *
     * @return array<string,mixed>
     */
    public static function replay(?object $db, string $sessionId, string $requestId): array
    {
        return RequestExecutionDao::current($db)->withReplayLock($sessionId, $requestId,
            static function (string $state, ?int $generation) use ($db, $sessionId, $requestId): array {
                $messages = [];
                if ($generation !== null && ($state === 'complete' || $state === 'failed')) {
                    $messages = (new MessageHandler(MessageQueueDao::current($db)))->replay($sessionId, $requestId, $generation, self::REPLAY_LIMIT);
                }
                return ['schema' => 'synth.message.replay.v1', 'session_id' => $sessionId, 'request_id' => $requestId,
                    'request_state' => in_array($state, ['claimed', 'streaming', 'complete', 'failed', 'cancelled'], true) ? $state : 'unknown',
                    'messages' => $messages];
            });
    }

    /** Announces a recorded reply once its outcome is committed. A failure is recorded and retried by maintenance. */
    public static function announce(object $db, ?int $messageId): void
    {
        if ($messageId === null) {
            return;
        }
        try {
            (new MessageHandler(MessageQueueDao::current($db)))->announce($messageId);
        } catch (\Throwable) {
            // The game reads the reply from its stream; a missed announcement only costs the replay its wake-up.
        }
    }
}
