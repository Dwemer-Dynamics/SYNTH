<?php

namespace Synth\Managers\Narrator;


// Private narrator protocol rules shared by the request boundary and the context claim: the capability gate, the
// trust-boundary shape of the three narrator events (protocol/v2/schemas/narrator.schema.json) and the lane-state
// capture. A context publication records the lane's applied private narrator state by opaque ID only; a lane's
// first publication restores it from the exact loaded_context anchor that publication names, never from the newest
// global state. The SCTX co-save and its anchor stay unchanged. lib/synth_private_narrator.php keeps the legacy
// function names as thin hooks over this class.
final class PrivateNarratorProtocol
{
    public const CAPABILITY = 'narrator.private.v1';
    // Automatic narrator lines (welcome, random, bored, quest, readable) and retiring a narrator from the save's roster.
    public const TRIGGER_CAPABILITY = 'narrator.triggers.v1';
    // The roster grant also carries `/narrator talk <name>`, which has no capability of its own (the v2 manifest is full):
    // a typed, push-to-talk or scene turn marked addressed goes privately to an unselected roster narrator, with its own
    // profile, voice and chain, while the selection stays (docs/PRIVATE-NARRATOR.md).
    public const ROSTER_CAPABILITY = 'narrator.roster.v1';
    // Narration page updates the player accepts or declines in game (accept_offer / decline_offer).
    public const OFFERS_CAPABILITY = 'narrator.offers.v1';
    // The conversation grant also carries the chorus (`/narrator chorus`), which has no capability of its own (the v2 manifest
    // is full): a typed or push-to-talk turn marked group goes to the selected narrator and the conversation's included
    // narrators, and the server picks the member who answers (docs/PRIVATE-NARRATOR.md). It also carries Automatic comments:
    // a trigger turn marked speaker_choice may be spoken by another chorus member the decision model picks.
    public const CONVERSATION_CAPABILITY = 'narrator.conversation.v1';
    // `/narrator read`: the selected narrator reads the readable just opened aloud, passage by passage (action read). It has
    // no capability of its own (the v2 manifest is full); a client that can store a readable lists one of these (flat only).
    public const READING_SOURCES = ['context.reading_events', 'note.share.v1'];
    public const READING_OPS = ['start', 'next', 'stop'];
    // Smart Wait (flat): trigger kind smart_wait carries the player's description of a finished wait and its hours.
    public const SMART_WAIT_CAPABILITY = 'narrator.smart_wait.v1';
    // Automations: trigger kind automation carries the id of the script line that narrator.cue asked for, and no text.
    public const TRIGGER_KINDS = ['welcome', 'random', 'bored', 'quest', 'readable', 'smart_wait', 'automation'];
    // The longest Smart Wait description in UTF-8 bytes, and the longest wait the game's Wait menu offers.
    public const SMART_WAIT_TEXT_BYTES = 500;
    public const SMART_WAIT_MAX_HOURS = 24;

    public static function supported(array $event): bool
    {
        return ($event['protocol_version'] ?? 1) === 2
            && count(array_diff([self::CAPABILITY, 'context.saved_anchor', 'dialogue.turn_ownership'],
                $event['capabilities'] ?? [])) === 0;
    }

    // The extra grant a trigger turn or a roster retire needs; null when the event needs none or negotiated it.
    public static function grantMissing(array $event): ?string
    {
        $type = $event['type'] ?? '';
        $payload = is_array($event['payload'] ?? null) ? $event['payload'] : [];
        $needed = match (true) {
            $type === 'narrator_turn' && array_key_exists('addressed', $payload) => self::ROSTER_CAPABILITY,
            $type === 'narrator_turn' && array_key_exists('group', $payload) => self::CONVERSATION_CAPABILITY,
            $type === 'narrator_turn' && ($payload['kind'] ?? null) === 'guest' => self::CONVERSATION_CAPABILITY,
            $type === 'narrator_turn' && ($payload['kind'] ?? null) === 'trigger'
                && !in_array(self::TRIGGER_CAPABILITY, $event['capabilities'] ?? [], true) => self::TRIGGER_CAPABILITY,
            $type === 'narrator_turn' && array_key_exists('speaker_choice', $payload)
                && !in_array(self::CONVERSATION_CAPABILITY, $event['capabilities'] ?? [], true) => self::CONVERSATION_CAPABILITY,
            $type === 'narrator_turn' && ($payload['kind'] ?? null) === 'trigger' && is_array($payload['trigger'] ?? null)
                && ($payload['trigger']['kind'] ?? null) === 'smart_wait' => self::SMART_WAIT_CAPABILITY,
            $type === 'narrator_command' && ($payload['action'] ?? null) === 'retire' => self::ROSTER_CAPABILITY,
            $type === 'narrator_command' && in_array($payload['action'] ?? null, ['accept_offer', 'decline_offer'], true) => self::OFFERS_CAPABILITY,
            $type === 'narrator_command' && ($payload['action'] ?? null) === 'read'
                && array_intersect(self::READING_SOURCES, $event['capabilities'] ?? []) === [] => self::READING_SOURCES[0],
            default => null,
        };
        return $needed === null || in_array($needed, $event['capabilities'] ?? [], true) ? null : $needed;
    }

    public static function validDefinitionId($value): bool
    {
        return is_string($value) && preg_match('/^nd-[0-9a-f]{32}$/D', $value) === 1;
    }

    public static function validRecordId($value, int $minimum = 1): bool
    {
        return is_int($value) && $value >= $minimum && $value <= 9007199254740991;
    }

    // Trust-boundary shape of the three private narrator events (protocol/v2/schemas/narrator.schema.json).
    public static function validatePayload(string $type, array $payload): array
    {
        $invalid = static fn(string $issue) => synth_protocol_fail('invalid_payload', 422, [['field' => 'payload', 'issue' => $issue]]);
        if ($type === 'narrator_command') {
            $action = $payload['action'] ?? null;
            $needsDefinition = $action === 'select' || $action === 'bind_object' || $action === 'retire';
            $answersOffer = $action === 'accept_offer' || $action === 'decline_offer';
            synth_protocol_expect_exact_keys($payload, $answersOffer ? ['action', 'offer_id'] : ($action === 'read' ? ['action', 'op']
                : ($needsDefinition ? ['action', 'definition_id', ...($action === 'bind_object' ? ['object'] : [])] : ['action'])),
                $action === 'transcript' ? ['cursor', 'definition_id'] : [], 'payload');
            if ($answersOffer && !self::validRecordId($payload['offer_id'])) $invalid('narrator_command_invalid');
            if ($action === 'read' && !in_array($payload['op'], self::READING_OPS, true)) $invalid('narrator_command_invalid');
            if (!in_array($action, ['state', 'select', 'cancel', 'transcript', 'bind_object', 'retire', 'accept_offer', 'decline_offer', 'read', 'update_profile'], true)
                || (($needsDefinition || array_key_exists('definition_id', $payload)) && !self::validDefinitionId($payload['definition_id']))) $invalid('narrator_command_invalid');
            if ($action === 'bind_object') $payload['object'] = NarratorObjectIdentity::validate($payload['object']);
            if (array_key_exists('cursor', $payload) && (!is_string($payload['cursor']) || preg_match('/^[0-9a-f]{64}$/D', $payload['cursor']) !== 1))
                $invalid('narrator_cursor_invalid');
        } elseif ($type === 'narrator_turn') {
            $kind = $payload['kind'] ?? null;
            $extra = ['typed' => ['text'], 'voice' => ['media'], 'scene' => [], 'guest' => [], 'trigger' => ['trigger']][$kind] ?? null;
            if ($extra === null) $invalid('narrator_turn_invalid');
            synth_protocol_expect_exact_keys($payload, ['kind', 'definition_id', 'state_id', ...$extra],
                match ($kind) { 'trigger' => ['speaker_choice'], 'guest' => [], default => ['object', 'object_name', 'addressed', 'group'] }, 'payload');
            if ($kind === 'guest' && !self::validRecordId($payload['state_id'])) $invalid('narrator_turn_invalid');
            if ($kind === 'trigger') $payload['trigger'] = self::validateTrigger($payload['trigger']);
            if (array_key_exists('object', $payload)) {
                // Object turns are typed or push-to-talk only; scene commentary belongs to the selected narrator.
                if ($kind === 'scene') $invalid('narrator_object_invalid');
                $payload['object'] = NarratorObjectIdentity::validate($payload['object']);
            }
            // An addressed turn names an unselected roster narrator; it is exactly true and never an object turn.
            if (array_key_exists('addressed', $payload) && ($payload['addressed'] !== true || array_key_exists('object', $payload)))
                $invalid('narrator_address_invalid');
            // A line to the whole chorus is exactly true, typed or push-to-talk, and never addressed or an object turn.
            if (array_key_exists('group', $payload) && ($payload['group'] !== true || !in_array($kind, ['typed', 'voice'], true)
                || array_key_exists('object', $payload) || array_key_exists('addressed', $payload))) $invalid('narrator_chorus_invalid');
            // Automatic comments: only exactly true, on a trigger turn (whose other keys are already closed).
            if (array_key_exists('speaker_choice', $payload) && $payload['speaker_choice'] !== true) $invalid('narrator_turn_invalid');
            if (array_key_exists('object_name', $payload) && (!array_key_exists('object', $payload) || !is_string($payload['object_name'])
                || trim($payload['object_name']) === '' || mb_strlen($payload['object_name']) > 64 || str_contains($payload['object_name'], "\0")
                || preg_match('//u', $payload['object_name']) !== 1)) $invalid('narrator_object_invalid');
            if (!self::validDefinitionId($payload['definition_id'])
                || !self::validRecordId($payload['state_id'], 0)
                || ($kind === 'typed' && (!is_string($payload['text']) || trim($payload['text']) === ''
                    || strlen($payload['text']) > 4096 || str_contains($payload['text'], "\0")
                    || preg_match('//u', $payload['text']) !== 1))) $invalid('narrator_turn_invalid');
            if ($kind === 'voice') $payload['media'] = synth_protocol_validate_media($payload['media'], 'payload.media');
        } else {
            synth_protocol_expect_exact_keys($payload, ['narrator_request_id', 'line_id', 'definition_id', 'revision_id',
                'parent_state_id', 'outcome'], [], 'payload');
            if (!synth_protocol_valid_id($payload['narrator_request_id']) || !is_string($payload['line_id'])
                || $payload['line_id'] !== $payload['narrator_request_id'].':narrator'
                || !self::validDefinitionId($payload['definition_id'])
                || !self::validRecordId($payload['revision_id'])
                || !self::validRecordId($payload['parent_state_id'])
                || !in_array($payload['outcome'], ['audio_completed', 'interrupted', 'failed'], true)) $invalid('narrator_receipt_invalid');
        }
        return $payload;
    }

    // One automatic cue: its kind, for a readable the note's own title and text, and for a Smart Wait the player's
    // one-line description and the finished wait's hours. Text is kept as quoted data only.
    private static function validateTrigger(mixed $trigger): array
    {
        $invalid = static fn() => synth_protocol_fail('invalid_payload', 422, [['field' => 'payload.trigger', 'issue' => 'narrator_trigger_invalid']]);
        if (!is_array($trigger) || array_is_list($trigger)) $invalid();
        $kind = $trigger['kind'] ?? null;
        $required = match ($kind) { 'readable' => ['kind', 'text'], 'smart_wait' => ['kind', 'text', 'hours'],
            'automation' => ['kind', 'cue_id'], default => ['kind'] };
        synth_protocol_expect_exact_keys($trigger, $required, $kind === 'readable' ? ['title'] : [], 'payload.trigger');
        if (!in_array($kind, self::TRIGGER_KINDS, true)) $invalid();
        foreach (['title' => 128, 'text' => 2000] as $field => $limit) {
            if (!array_key_exists($field, $trigger)) continue;
            $value = $trigger[$field];
            if (!is_string($value) || trim($value) === '' || mb_strlen($value) > $limit || str_contains($value, "\0")
                || preg_match('//u', $value) !== 1) $invalid();
        }
        if ($kind === 'automation' && (!is_string($trigger['cue_id'])
            || preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', $trigger['cue_id']) !== 1)) $invalid();
        if ($kind === 'smart_wait') {
            // One line without control characters, as the client sends it, and the hours of a wait the game finished.
            $hours = $trigger['hours'];
            if (strlen($trigger['text']) > self::SMART_WAIT_TEXT_BYTES || preg_match('/\p{Cc}/u', $trigger['text']) === 1
                || (!is_int($hours) && !is_float($hours)) || !is_finite((float) $hours) || $hours <= 0
                || $hours > self::SMART_WAIT_MAX_HOURS) $invalid();
        }
        return $trigger;
    }

    // An install whose migration has not run yet keeps publishing contexts and never grants the capability.
    public static function schemaReady($db): bool
    {
        return \Synth\Core\DbManager\Dao\NarratorContextStateDao::current($db)->storageReady();
    }

    // Runs inside synth_protocol_claim_request's transaction under the session advisory lock, after the context
    // snapshot row exists. Private turns, selections and receipts take the same lock, so the captured head covers every
    // private change committed before this publication and none committed after it.
    public static function captureContext($db, array $event, string $sessionId): void
    {
        if (!self::supported($event) || !self::schemaReady($db)) return;
        $payload = $event['payload'];
        $generation = intval($event['generation']);
        $sequence = intval($payload['snapshot_sequence']);
        $playthrough = strval($payload['playthrough_id']);
        try { $head = \Synth\Core\DbManager\Dao\NarratorLaneHeadDao::current($db)->lockHead($sessionId, $generation); }
        catch (\Throwable $failure) { throw new \RuntimeException('Unable to read private narrator lane', 0, $failure); }
        if ($head === null) {
            $state = null;
            $anchor = synth_protocol_loaded_context($db, $event);
            if ($anchor !== null) {
                try { $state = \Synth\Core\DbManager\Dao\NarratorContextStateDao::current($db)->savedStateId(strval($anchor['session_id']), intval($anchor['generation']),
                    intval($anchor['snapshot_sequence']), $playthrough); }
                catch (\Throwable $failure) { throw new \RuntimeException('Unable to read saved private narrator state', 0, $failure); }
                // A save made before this feature (or without it) restores the empty state.
            }
            try { \Synth\Core\DbManager\Dao\NarratorLaneHeadDao::current($db)->open($sessionId, $generation, $playthrough, $state); }
            catch (\Throwable $failure) { throw new \RuntimeException('Unable to open private narrator lane', 0, $failure); }
            // A load or same-world replacement starts a new lane; replies owned by any earlier lane of this playthrough
            // can no longer reach a transcript.
            try { \Synth\Core\DbManager\Dao\NarratorPendingOutputDao::current($db)->cancelSuperseded($playthrough, $sessionId, $generation); }
            catch (\Throwable $failure) { throw new \RuntimeException('Unable to retire superseded private narrator replies', 0, $failure); }
            $head = ['state_id' => $state, 'playthrough_id' => $playthrough];
        } elseif ($head['playthrough_id'] !== $playthrough) {
            throw new \DomainException('context_playthrough_mismatch');
        }
        try { \Synth\Core\DbManager\Dao\NarratorContextStateDao::current($db)->capture($sessionId, $generation, $sequence, $playthrough, $head['state_id']); }
        catch (\Throwable $failure) { throw new \RuntimeException('Unable to capture private narrator state', 0, $failure); }
    }
}
