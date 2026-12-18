<?php

declare(strict_types=1);

namespace Synth\Drivers\Llm\Logging;

use Synth\Core\DbManager\Dao\LlmRequestLogDao;
use Synth\Core\Entities\Base\AbstractLlmRequestLog;
use Synth\Drivers\Llm\LlmWrapper;
use Synth\Drivers\Llm\OpenAiCompatibleDriver;

/**
 * Sends a logged request again through the same driver.
 *
 * It rebuilds the driver input from the stored request (messages and parameters), loads the connector as it is stored now
 * (the original one, or another by id), and calls the same driver through LlmWrapper, so the replay is logged as a new row
 * whose replay_of_id points at the original. The result says whether the provider body of the replay equals the original.
 * A request that was cut for size, or has no recorded provider body, is refused: a replay of a partial prompt would not
 * be a replay. A replay cannot be replayed (compare from its original), and one original has at most MAX_REPLAYS replays.
 * The stateful drivers write an assistant tool call in the prompt to the event log while sending, so such a request is
 * refused on that path: a replay must leave no trace but its own log row.
 */
final class LlmRequestReplayer
{
    public const MAX_REPLAYS = 12;
    private const STREAM_DEADLINE_SECONDS = 300;

    /**
     * @param \Synth\Core\DbManager\Connectors\LLMConnector $connectors the stored connector rows
     */
    public function __construct(private readonly LlmRequestLogDao $dao, private readonly object $connectors)
    {
    }

    /**
     * What replaying would send, without sending it.
     *
     * @return array<string, mixed>
     */
    public function plan(int $id, ?int $connectorId = null): array
    {
        $entry = $this->entry($id);
        $connector = $this->connectorRow($entry, $connectorId);

        return [
            'log_id' => $id,
            'call' => $entry->getRequest()['call'] ?? $entry->getCallKind(),
            'original_driver' => $entry->getDriver(),
            'original_model' => $entry->getModel(),
            'connector_id' => (int) ($connector['id'] ?? 0),
            'connector_driver' => (string) ($connector['driver'] ?? ''),
            'connector_model' => (string) ($connector['model'] ?? ''),
            'messages' => count($entry->getRequest()['messages'] ?? []),
        ];
    }

    /**
     * Sends the request again and returns the outcome.
     *
     * @return array{replay_log_id: ?int, replay_of: int, status: string, reply: string, body_matches: ?bool, error: ?string}
     */
    public function replay(int $id, ?int $connectorId = null): array
    {
        $entry = $this->entry($id);
        $connector = $this->connectorRow($entry, $connectorId);
        $request = $entry->getRequest();
        $messages = $request['messages'];
        $parameters = is_array($request['parameters'] ?? null) ? $request['parameters'] : [];
        $driver = (string) $connector['driver'];
        $typed = ($request['call'] ?? '') === 'stream' && $driver === 'openaijson';
        if (!$typed && array_filter($messages, static fn ($message): bool => is_array($message) && isset($message['tool_calls'])) !== []) {
            throw new \DomainException('This request carries an action call, which this connector would write to the event log; it cannot be replayed.');
        }
        if ($this->dao->replayCount($id) >= self::MAX_REPLAYS) {
            throw new \DomainException('This request already has ' . self::MAX_REPLAYS . ' replays.');
        }

        LlmRequestScope::replayOf($id);
        LlmRequestScope::setLastLogId(null);
        $reply = '';
        $error = null;
        try {
            if ($typed) {
                $this->replayTyped($connector, $messages, $reply);
            } else {
                $reply = $this->replayLegacy($connector, $driver, $entry->getCallKind(), $messages, $parameters, $request['call_name'] ?? null);
            }
        } catch (\Throwable $failure) {
            $error = $failure::class;
        } finally {
            LlmRequestScope::replayOf(null);
        }
        $newId = LlmRequestScope::lastLogId();
        $new = $newId === null ? null : $this->dao->find($newId);
        $matches = $new !== null && $entry->getRequestBody() !== null && $new->getRequestBody() !== null
            ? $new->getRequestBody() === $entry->getRequestBody() : null;

        return [
            'replay_log_id' => $newId,
            'replay_of' => $id,
            'status' => $new?->getStatus() ?? ($error === null ? 'unlogged' : AbstractLlmRequestLog::STATUS_FAILED),
            'reply' => $reply,
            'body_matches' => $matches,
            'error' => $error,
        ];
    }

    private function entry(int $id): AbstractLlmRequestLog
    {
        $entry = $this->dao->find($id);
        if ($entry === null) {
            throw new \InvalidArgumentException("No logged LLM request {$id}.");
        }
        if ($entry->isRequestTruncated() || !is_array($entry->getRequest()['messages'] ?? null)) {
            throw new \DomainException("Logged request {$id} was cut for size and cannot be replayed faithfully.");
        }
        if ($entry->getRequestBody() === null) {
            throw new \DomainException("Logged request {$id} has no recorded provider body and cannot be replayed faithfully.");
        }
        if ($entry->getReplayOfId() !== null) {
            throw new \DomainException("Logged request {$id} is itself a replay; replay its original instead.");
        }

        return $entry;
    }

    /** @return array<string, mixed> the stored connector row to send through */
    private function connectorRow(AbstractLlmRequestLog $entry, ?int $override): array
    {
        $connectorId = $override ?? $entry->getConnectorId();
        if ($connectorId === null) {
            throw new \DomainException('The logged request names no connector; pass one with --connector.');
        }
        $row = $this->connectors->getById($connectorId);
        if (!is_array($row) || ($row['driver'] ?? '') === '') {
            throw new \InvalidArgumentException("Connector {$connectorId} does not exist.");
        }

        return $row;
    }

    private function replayTyped(array $connector, array $messages, string &$reply): void
    {
        $wrapper = new LlmWrapper([new OpenAiCompatibleDriver(
            static function (): void {
            },
            fn(array $row): array => $this->connectors->dialogueProviderConfig($row)
        )]);
        $wrapper->stream($connector, $messages, static function ($text) use (&$reply): void {
            $reply .= (string) $text;
        });
    }

    private function replayLegacy(array $connector, string $driver, string $kind, array $messages, array $parameters, mixed $callName): string
    {
        $this->connectors->setOldGlobals($connector);
        $handler = LlmWrapper::legacyConnector($driver, $connector);
        if ($kind === AbstractLlmRequestLog::KIND_FAST) {
            return (string) $handler->fast_request($messages, $parameters, is_string($callName) ? $callName : '');
        }
        $handler->open($messages, $parameters);
        $deadline = time() + self::STREAM_DEADLINE_SECONDS;
        while (!$handler->isDone() && time() < $deadline) {
            if ($handler->process() == -1) {
                break;
            }
        }

        return (string) $handler->close('replay');
    }
}
