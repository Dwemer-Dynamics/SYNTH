<?php

declare(strict_types=1);

namespace Synth\Managers\DialogueManager;

// Private wire decoder only. Decode before opening the claim transaction. No probe grants authority.
final readonly class DirectorSubmission
{
    private function __construct(
        public array $event,
        public string $digest,
        public string $epoch,
        public string $revision,
    ) {}

    public static function decode(string $raw): ?self
    {
        if (strlen($raw) > SYNTH_PROTOCOL_MAX_JSON_BYTES) return null;
        try {
            $body = json_decode($raw, true, SYNTH_PROTOCOL_MAX_JSON_DEPTH, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        // Exact canonical bytes also reject duplicate keys and objects masquerading as lists.
        if (!is_array($body) || array_keys($body) !== ['epoch','event','request_sha256','revision','schema']
            || $body['schema'] !== 'synth.director.scene.submit.v1'
            || !is_string($body['epoch']) || !preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D', $body['epoch'])
            || !is_string($body['revision']) || !preg_match('/^(?:[1-9][0-9]{0,16})?[13579]$/D', $body['revision'])
            || !is_array($body['event']) || !is_string($body['request_sha256'])
            || \synth_protocol_canonical_json($body) !== $raw
            || !hash_equals(hash('sha256', \synth_protocol_canonical_json($body['event'])), $body['request_sha256'])
            || !is_array($body['event']['capabilities'] ?? null)
            || in_array(DirectorCast::REQUIRED[0], $body['event']['capabilities'], true)
            || !DirectorCast::submission($body['event'], $body['event']['capabilities'] ?? [])) return null;

        // Only the private submission carries a cast. Validate the remaining event under the unchanged public grammar.
        $carrier = $body['event'];
        unset($carrier['payload']['director_cast']);
        if (\synth_protocol_validate_event($carrier) !== $carrier) return null;

        return new self($body['event'], $body['request_sha256'], $body['epoch'], $body['revision']);
    }
}
