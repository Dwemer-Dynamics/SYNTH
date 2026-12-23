<?php

declare(strict_types=1);

namespace Synth\Managers\DialogueManager;

use Synth\Core\CharacterKey;
use Synth\Managers\Conversation\ConversationManager;

// Internal projection of the DAO's locked rows. No wire entry point or action authority.
final class DirectorSceneSnapshot
{
    public static function fromLocked(array $owner, array $proof, array $rows, int $maxAgeSeconds): ?array
    {
        $event = json_decode($proof['canonical_event'], true);
        $caps = json_decode($proof['capabilities'], true);
        if (!is_array($event) || !is_array($caps) || !DirectorCast::valid($event, $caps)) return null;
        return self::submission($owner, $proof, $rows, $maxAgeSeconds);
    }

    // Only the journal reducer may use this projection for the separately bound operation.
    public static function submission(array $owner, array $proof, array $rows, int $maxAgeSeconds): ?array
    {
        $event = json_decode($proof['canonical_event'], true);
        $capture = json_decode($proof['context_event'], true);
        if (!self::validCapture($capture, $owner, $proof)) return null;
        $context = $capture['payload'];
        $caps = json_decode($proof['capabilities'], true);
        $ids = json_decode($proof['audience_identity_ids'], true);
        $payload = $event['payload'] ?? null;
        $control = $payload['control'] ?? null;
        $cast = $payload['director_cast'] ?? null;
        if ($maxAgeSeconds < 1 || !is_numeric($proof['age'] ?? null) || $proof['age'] < 0 || $proof['age'] >= $maxAgeSeconds
            || ($event['schema'] ?? null) !== 'synth.event.v2' || ($event['protocol_version'] ?? null) !== 2
            || ($event['game'] ?? null) !== 'fo4' || ($event['type'] ?? null) !== $proof['event_type']
            || ($event['client_version'] ?? null) !== $proof['client_version']
            || ($event['runtime_version'] ?? null) !== $proof['runtime_version']
            || !hash_equals($owner['request_sha256'], hash('sha256', \synth_protocol_canonical_json($event)))
            || ($control['mode'] ?? null) !== 'DIRECTOR' || !is_int($control['model_slot'] ?? null)
            || $control['model_slot'] < 1 || $control['model_slot'] > 4
            || array_diff(array_keys($control), ['mode','model_slot','model_mode'])
            || !is_array($cast) || !array_is_list($cast) || count($cast) < 2 || count($cast) > 6
            || count($rows) !== count($cast)) return null;

        foreach (['session_id','request_id','turn_id','runtime_variant','generation','context_sequence'] as $field) {
            if (($event[$field] ?? null) !== $owner[$field]) return null;
        }
        if (!is_array($caps) || !DirectorCast::submission($event, $caps)
            || array_diff($event['capabilities'], $caps)) return null;
        // Only a direct, previously validated input can carry an explicit selection.
        $input = match ($event['type']) {
            'input_text' => is_string($payload['text'] ?? null) && trim($payload['text']) !== '' && strlen($payload['text']) <= 4096 ? 'text' : null,
            'input_audio' => self::validMedia($payload['media'] ?? null) ? 'media' : null,
            default => null,
        };
        if (!$input || array_diff(array_keys($payload), [$input,'control','director_cast','conversation_id'])
            || (array_key_exists('conversation_id', $payload)
                && (!in_array(ConversationManager::CAPABILITY, $caps, true) || ConversationManager::idOf($event) === null))
            || ($context['playthrough_id'] ?? null) !== $owner['playthrough_id']
            || ($context['snapshot_sequence'] ?? null) !== $owner['context_sequence']
            || !is_array($ids) || !array_is_list($ids) || !is_array($context['audience'] ?? null)
            || !array_is_list($context['audience']) || count($ids) !== count($context['audience']) || count($ids) > 16
            || !is_array($context['actor_states'] ?? null) || !array_is_list($context['actor_states'])
            || count($context['actor_states']) > 16 || !in_array($context['audience_observation'] ?? null, ['complete','partial'], true)
            || !is_array($context['player'] ?? null) || ($context['player']['playthrough_id'] ?? null) !== $owner['playthrough_id']
            || !is_string($context['player']['form_id'] ?? null) || strtolower($context['player']['form_id']) !== '0x00000014') return null;

        $player = CharacterKey::of($context['player']);
        if (!$player || isset($context['target']) !== ($proof['target_identity_id'] !== null)) return null;
        $present = $states = $selected = $seen = $forms = [];
        $actors = $context['audience'];
        if (isset($context['target'])) {
            $actors[] = $context['target'];
            $ids[] = (int) $proof['target_identity_id'];
        }
        foreach ($actors as $i => $actor) {
            if (!is_array($actor) || ($key = \synth_rechat_actor_key($actor)) === null
                || !is_int($ids[$i]) || $ids[$i] < 1) return null;
            $entry = [$actor, $ids[$i]];
            if (isset($present[$key]) && ($i < count($context['audience']) || $present[$key] !== $entry)) return null;
            $present[$key] = $entry;
        }
        foreach ($context['actor_states'] as $state) {
            if (!is_array($state['actor'] ?? null) || ($key = \synth_rechat_actor_key($state['actor'])) === null
                || isset($states[$key])) return null;
            $states[$key] = $state;
        }
        foreach ($cast as $i => $identity) {
            if (!is_array($identity) || count($identity) !== 3 || ($key = \synth_rechat_actor_key($identity)) === null
                || $identity['playthrough_id'] !== $owner['playthrough_id'] || !isset($present[$key], $states[$key])) return null;
            [$actor, $id] = $present[$key];
            $row = $rows[$i];
            $state = $states[$key];
            $npc = json_decode($row['npc'], true);
            $character = CharacterKey::of($actor);
            if (!$character || isset($actor['kind']) || $character === $player || isset($seen[$character])) return null;
            $form = CharacterKey::runtimeFormId($actor['form_id']);
            if (in_array($form, ['0x00000000','0x00000014'], true) || isset($forms[$form])
                || (int) $row['ordinal'] !== $i + 1
                || (int) $row['actor_identity_id'] !== $id || $id === (int) $proof['player_identity_id']
                || !is_array($npc) || !is_string($actor['display_name'] ?? null) || trim($actor['display_name']) === ''
                || !in_array($state['life_state'] ?? null, ['alive','restrained'], true)
                || !in_array($state['posture'] ?? null, ['normal','want_to_sit','waiting_for_sit','sitting','want_to_stand','want_to_wake'], true)
                || !is_string($state['race'] ?? null) || trim($state['race']) === ''
                || !\synth_rechat_candidate_available(['identity'=>$actor, 'state'=>$state, 'npc'=>$npc])) return null;
            $seen[$character] = $forms[$form] = true;
            $selected[] = ['actor'=>$actor, 'eligible'=>true, 'offers'=>[]];
        }

        $context = array_intersect_key($context, array_flip(['player','target','audience','actor_states','audience_observation']));
        return ['owner'=>$owner, 'context'=>$context, 'selected'=>$selected, 'active'=>true, 'negotiated'=>true];
    }

    // A context publishes a snapshot under its own request and turn, with a zero wire binding.
    private static function validCapture(?array $capture, array $owner, array $proof): bool
    {
        if (!$capture || count($capture) !== 14 || ($capture['schema'] ?? null) !== 'synth.event.v2'
            || ($capture['protocol_version'] ?? null) !== 2 || ($capture['type'] ?? null) !== 'context'
            || ($capture['game'] ?? null) !== 'fo4' || ($capture['context_sequence'] ?? null) !== 0
            || ($capture['request_id'] ?? null) !== $proof['context_request_id'] || !\synth_protocol_valid_id($capture['request_id'])
            || ($capture['turn_id'] ?? null) !== $proof['context_turn_id'] || !\synth_protocol_valid_id($capture['turn_id'])
            || ($capture['client_version'] ?? null) !== $proof['client_version']
            || ($capture['runtime_version'] ?? null) !== $proof['runtime_version']
            || !is_array($capture['payload'] ?? null) || !is_array($capture['capabilities'] ?? null)
            || !array_is_list($capture['capabilities']) || count($capture['capabilities']) > 256) return false;

        foreach (['session_id','generation','runtime_variant'] as $field) {
            if (($capture[$field] ?? null) !== $owner[$field]) return false;
        }
        $seen = [];
        foreach ($capture['capabilities'] as $capability) {
            if (!is_string($capability) || !preg_match('/^[a-z][a-z0-9_.-]{0,63}$/D', $capability)
                || isset($seen[$capability])) return false;
            $seen[$capability] = true;
        }
        try {
            return hash_equals($proof['context_sha256'], hash('sha256', \synth_protocol_canonical_json($capture)));
        } catch (\JsonException) {
            return false;
        }
    }

    // Ingress rejects by sending a response. A replay must instead retire the scene silently.
    private static function validMedia(mixed $media): bool
    {
        return is_array($media) && count($media) === 5 && ($media['schema'] ?? null) === 'synth.media.v1'
            && is_string($media['sha256'] ?? null) && preg_match('/^[a-f0-9]{64}$/D', $media['sha256'])
            && ($media['media_id'] ?? null) === 'media/'.$media['sha256']
            && in_array($media['content_type'] ?? null, ['audio/wav','audio/ogg'], true)
            && is_int($media['size'] ?? null) && $media['size'] > 0 && $media['size'] <= 16777216;
    }
}
