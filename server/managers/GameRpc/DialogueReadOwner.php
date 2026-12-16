<?php

declare(strict_types=1);

namespace Synth\Managers\GameRpc;

use Synth\Bootstrap;

/** Pin side reads to the admitted event (including turn and scene sequence) and its resolved responder. */
final class DialogueReadOwner
{
    private function __construct(private readonly array $event, private readonly mixed $target)
    {
    }

    public static function capture(string $sessionId): ?self
    {
        $event = Bootstrap::requestEvent()['json'] ?? null;
        if (!Bootstrap::claimedRequest() || ($event['protocol_version'] ?? null) !== 2
            || ($event['session_id'] ?? null) !== $sessionId || $sessionId === ''
            || !is_string($event['request_id'] ?? null) || $event['request_id'] === ''
            || !is_int($event['generation'] ?? null) || $event['generation'] < 1
            || !is_int($event['context_sequence'] ?? null) || $event['context_sequence'] < 1) {
            return null;
        }

        return new self($event, Bootstrap::config('SYNTH_INPUT_TARGET_IDENTITY'));
    }

    /** Keep cancellation outside transport error handling. Never substitute a later event or actor. */
    public function active(): bool
    {
        if (!Bootstrap::claimedRequest() || (Bootstrap::requestEvent()['json'] ?? null) !== $this->event
            || Bootstrap::config('SYNTH_INPUT_TARGET_IDENTITY') !== $this->target) {
            return false;
        }
        \synth_protocol_assert_request_active();

        return true;
    }
}
