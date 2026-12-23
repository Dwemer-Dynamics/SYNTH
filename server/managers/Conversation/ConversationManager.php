<?php

namespace Synth\Managers\Conversation;

// ConversationManager: conversation continuity and the uniform line lifecycle (capability dialogue.conversation).
// A conversation_id is a client-created UUID. The server never creates or changes it: it is stored with the admitted
// request (inside the canonical event bytes, so no schema column), echoed on the response_start of every response,
// used to prefer same-conversation history, and used to scope an explicit player cancel. See README.md.
final class ConversationManager
{
    // The negotiated capability name.
    public const CAPABILITY = 'dialogue.conversation';
    // Conversation timing settings sent with the init acknowledgement (conversation_tuning).
    public const TUNING_CAPABILITY = 'dialogue.conversation_tuning.v1';
    // Allowed cancel reasons (server-side allowlist).
    public const CANCEL_REASONS = ['player_cancel', 'dialogue_closed', 'conversation_reset', 'superseded'];
    // Allowed cancel scopes.
    public const CANCEL_SCOPES = ['request', 'conversation'];
    // Events that may carry a conversation_id: player input and every trigger (rechat, ambient, NPC-NPC, reactions).
    public const CARRIERS = ['input_text', 'input_audio', 'trigger'];

    public static function isValidId($value): bool
    {
        return is_string($value) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D', $value) === 1;
    }

    // Payload keys the carrier types accept beyond their existing optional keys (v2 only).
    public static function payloadKeys(string $type, int $version): array
    {
        if ($version !== 2) return [];
        return in_array($type, self::CARRIERS, true) ? ['conversation_id'] : [];
    }

    // Shape of the extended cancel payload. The legacy {cancel_request_id} form is untouched.
    public static function validateCancel(array $payload): void
    {
        $extended = array_key_exists('scope', $payload) || array_key_exists('reason', $payload)
            || array_key_exists('conversation_id', $payload);
        if (!$extended) {
            if (!synth_protocol_valid_id($payload['cancel_request_id'] ?? null))
                synth_protocol_fail('invalid_payload', 422, [['field' => 'payload.cancel_request_id', 'issue' => 'invalid']]);
            return;
        }
        $scope = $payload['scope'] ?? null;
        if (!in_array($scope, self::CANCEL_SCOPES, true))
            synth_protocol_fail('invalid_payload', 422, [['field' => 'payload.scope', 'issue' => 'invalid']]);
        if (!in_array($payload['reason'] ?? null, self::CANCEL_REASONS, true))
            synth_protocol_fail('invalid_payload', 422, [['field' => 'payload.reason', 'issue' => 'invalid']]);
        if ($scope === 'conversation') {
            if (!self::isValidId($payload['conversation_id'] ?? null) || array_key_exists('cancel_request_id', $payload))
                synth_protocol_fail('invalid_payload', 422, [['field' => 'payload.conversation_id', 'issue' => 'invalid']]);
        } elseif (!synth_protocol_valid_id($payload['cancel_request_id'] ?? null) || array_key_exists('conversation_id', $payload)) {
            synth_protocol_fail('invalid_payload', 422, [['field' => 'payload.cancel_request_id', 'issue' => 'invalid']]);
        }
    }

    // Capability rules that need the negotiated set. Called once per validated event.
    public static function validateEvent(array $event, array $capabilities): void
    {
        $granted = isset($capabilities[self::CAPABILITY]);
        if ($granted && (($event['protocol_version'] ?? 1) !== 2 || !isset($capabilities['dialogue.turn_ownership'])))
            synth_protocol_fail('invalid_payload', 422, [['field' => 'capabilities', 'issue' => 'conversation_capability_requires_turn_ownership']]);
        $payload = is_array($event['payload'] ?? null) ? $event['payload'] : [];
        $type = $event['type'] ?? '';
        $uses = (in_array($type, self::CARRIERS, true) && array_key_exists('conversation_id', $payload))
            || ($type === 'cancel' && (array_key_exists('scope', $payload) || array_key_exists('reason', $payload)))
            || ($type === 'speech_receipt' && ($payload['outcome'] ?? '') === 'skipped');
        if ($uses && !$granted)
            synth_protocol_fail('invalid_payload', 422, [['field' => 'capabilities', 'issue' => 'conversation_capability_required']]);
        if (in_array($type, self::CARRIERS, true) && array_key_exists('conversation_id', $payload)
            && !self::isValidId($payload['conversation_id']))
            synth_protocol_fail('invalid_payload', 422, [['field' => 'payload.conversation_id', 'issue' => 'invalid']]);
    }

    // The id a request carries, only when its own event negotiated the capability.
    public static function idOf(?array $event): ?string
    {
        if (!is_array($event) || ($event['protocol_version'] ?? 1) !== 2
            || !in_array(self::CAPABILITY, $event['capabilities'] ?? [], true)
            || !in_array($event['type'] ?? '', self::CARRIERS, true)) return null;
        $id = $event['payload']['conversation_id'] ?? null;
        return self::isValidId($id) ? $id : null;
    }

    // A buffered intent alone cannot establish that its parent played in this turn.
    public static function validateActionParent($db, string $owner, array $event, string $sessionId, int $generation): void {
        $issuer = json_decode($owner, true, flags: JSON_THROW_ON_ERROR);
        if (!synth_protocol_owns_rechat($issuer) || !in_array('speech.rechat_actions.v1', $issuer['capabilities'], true)) {
            return;
        }
        require_once __DIR__.'/Rechat/synth_rechat_routes.php';
        $proof = synth_rechat_completed_parent_evidence($db->getCatalogueSqlConnection(), $issuer);
        if (!$proof || $issuer['turn_id'] !== $event['turn_id'] || $issuer['runtime_variant'] !== $event['runtime_variant']
            || (($proof['line']['payload']['receipt_required'] ?? false) === true
                && !\Synth\Core\Entities\System\DialogueUtterance::wasHeard(
                    $sessionId, $proof['request']['request_id'], $proof['line']['line_id'],
                    $generation, $event['context_sequence'], $event['turn_id']))) {
            throw new \DomainException('rechat_action_parent_unavailable');
        }
    }

    // Keep the init grant and later enrolled replies on the same timing contract.
    public static function supportsRechatTiming(array $event): bool {
        return ($event['protocol_version'] ?? 1) === 2 && in_array($event['runtime_variant'] ?? '', ['flat', 'vr'], true)
            && !array_diff(['dialogue.turn_ownership', 'dialogue.rechat.ownership', 'dialogue.rechat.scene',
                'dialogue.delivery_receipts', 'speech.rechat_timing.v1'], $event['capabilities'] ?? []);
    }

    // Settings > Conversations timing for the client (dialogue.conversation_tuning.v1): the bored-conversation delay and
    // the nearby talk volume, read once per init. An unreadable setting falls back to its CHIM default.
    public static function tuningGrant(array $event): ?array
    {
        if (($event['type'] ?? '') !== 'init' || ($event['protocol_version'] ?? 1) !== 2
            || !in_array($event['runtime_variant'] ?? '', ['flat', 'vr'], true)
            || !in_array(self::TUNING_CAPABILITY, $event['capabilities'] ?? [], true)) return null;
        try {
            $values = \Synth\Managers\ConfigManager\ConfigManager::shared()
                ->effectiveMany(['CONVERSATIONS_DELAY_SECONDS', 'CONVERSATIONS_NEARBY_VOLUME']);
        } catch (\Throwable) {
            $values = [];
        }
        $delay = $values['CONVERSATIONS_DELAY_SECONDS'] ?? null;
        $volume = $values['CONVERSATIONS_NEARBY_VOLUME'] ?? null;
        return [
            'delay_seconds' => is_int($delay) && $delay >= 0 && $delay <= 900 ? $delay : 180,
            'volume_percent' => is_int($volume) && $volume >= 1 && $volume <= 60 ? $volume : 40,
        ];
    }

    // The Rechat timing a qualifying reply may offer: an angry line cuts in (NPCs Interrupt), any other talks over the
    // end of the line before it (NPCs Talk Over). A switched-off timing is not offered, so the reply waits.
    public static function rechatTimingFor(string $mood): ?string
    {
        static $allowed = null;
        if ($allowed === null) {
            try {
                $allowed = \Synth\Managers\ConfigManager\ConfigManager::shared()
                    ->effectiveMany(['CONVERSATIONS_INTERRUPT', 'CONVERSATIONS_TALK_OVER']);
            } catch (\Throwable) {
                $allowed = [];
            }
        }
        $timing = $mood === 'angry' ? 'interrupt' : 'overlap';
        $key = $timing === 'interrupt' ? 'CONVERSATIONS_INTERRUPT' : 'CONVERSATIONS_TALK_OVER';
        return ($allowed[$key] ?? true) === false ? null : $timing;
    }

    // The init acknowledgement: granted to the init that asked for the capability with its prerequisite.
    public static function initGranted(array $event): bool
    {
        return ($event['type'] ?? '') === 'init' && ($event['protocol_version'] ?? 1) === 2
            && in_array($event['runtime_variant'] ?? '', ['flat', 'vr'], true)
            && count(array_diff(['dialogue.turn_ownership', self::CAPABILITY], $event['capabilities'] ?? [])) === 0;
    }

    // Explicit player cancel of a whole conversation, run inside the cancel event's claim transaction. Every in-flight
    // or completed-undelivered request of the conversation in this session generation is cancelled exactly as a
    // single-request cancel: completed player input stays as historical learning, everything else is revoked. A
    // running provider or speech stream then fails its next liveness check, so nothing is delivered late. The reason
    // is recorded in the stored cancel event itself. Returns the cancelled request ids. $session is the caller's quoted
    // literal of the event's session id; the DAO binds the raw id, so it is no longer read.
    public static function cancel($db, array $event, string $session, int $generation): array
    {
        return \Synth\Core\DbManager\Dao\RequestExecutionDao::current($db)->cancelConversation($event['session_id'], $generation,
            $event['request_id'], $event['payload']['conversation_id'], self::CAPABILITY);
    }

    // A fixed, bounded preference for dialogue rows of the request's own conversation: SQL for a boolean over the
    // native_history columns type and history_event_id, or null when the request carries no conversation. Only
    // dialogue rows (chat, inputtext, backgroundchat) are ranked: every other row (info, quest, memory, location, item)
    // counts as preferred, so a long conversation can displace older dialogue from another conversation but never
    // recent context rows. It only chooses which rows fill the existing row limit; prompt order stays chronological.
    public static function rankSql($db, ?array $event): ?string
    {
        $id = self::idOf($event);
        if ($id === null) return null;
        if (function_exists('synth_protocol_event_targets_private_object') && synth_protocol_event_targets_private_object($db, $event)) {
            return null;
        }
        return \Synth\Core\DbManager\Dao\HistoryEventDao::current($db)->conversationRankSql($event['session_id'], $id);
    }
}
