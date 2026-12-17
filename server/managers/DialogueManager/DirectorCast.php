<?php

declare(strict_types=1);

namespace Synth\Managers\DialogueManager;

use Synth\Core\CharacterKey;
use Synth\Managers\CharacterManager\ChatModes;
use Synth\Managers\Conversation\ConversationManager;

require_once dirname(__DIR__, 2).'/core/entities/dialogue.php';

// Structural check only. The locked scene snapshot owns presence, eligibility and policy.
final class DirectorCast
{
    public const REQUIRED = ['dialogue.director_scene.v1', 'dialogue.spectator.v1', 'dialogue.listener_identity',
        'dialogue.turn_ownership', 'dialogue.delivery_receipts', 'control.menu'];

    // Run after envelope and carrier checks, before ordinary control validation. Replay also supplies the stored session manifest.
    public static function valid(array $event, array $session): bool
    {
        return in_array(self::REQUIRED[0], $session, true)
            && is_array($event['capabilities'] ?? null) && in_array(self::REQUIRED[0], $event['capabilities'], true)
            && self::submission($event, $session);
    }

    // Structural validation only for the dedicated operation. Ordinary events still require the extra grant.
    public static function submission(array $event, array $session): bool
    {
        $payload = $event['payload'] ?? null;
        $control = $payload['control'] ?? null;
        $cast = $payload['director_cast'] ?? null;
        $carrier = match ($event['type'] ?? null) {
            'input_text' => 'text',
            'input_audio' => 'media',
            default => null,
        };
        if (!$carrier || ($event['protocol_version'] ?? null) !== 2
            || !is_int($event['context_sequence'] ?? null) || $event['context_sequence'] < 1
            || !is_array($payload) || !isset($payload[$carrier])
            || array_diff(array_keys($payload), [$carrier, 'control', 'director_cast', 'conversation_id'])
            || !is_array($control) || ($control['mode'] ?? null) !== 'DIRECTOR'
            || !is_array($cast) || !array_is_list($cast) || count($cast) < 2 || count($cast) > 6) return false;

        $required = array_slice(self::REQUIRED, 1);
        if (array_key_exists('conversation_id', $payload)) {
            if (!ConversationManager::isValidId($payload['conversation_id'])) return false;
            $required[] = ConversationManager::CAPABILITY;
        }
        if (array_key_exists('model_mode', $control)) {
            if (!ChatModes::validKey($control['model_mode'])) return false;
            $required[] = 'control.chat_modes';
        }
        foreach ([$event['capabilities'] ?? null, $session] as $caps) {
            if (!is_array($caps) || !array_is_list($caps) || count($caps) > 128
                || count(array_filter($caps, 'is_string')) !== count($caps)
                || count(array_unique($caps)) !== count($caps) || array_diff($required, $caps)) return false;
        }

        $forms = $characters = [];
        foreach ($cast as $actor) {
            if (!is_array($actor) || count($actor) !== 3
                || !is_string($actor['form_id'] ?? null) || !preg_match('/^0x[0-9a-fA-F]{8}$/D', $actor['form_id'])
                || !is_string($actor['origin_plugin'] ?? null) || strlen($actor['origin_plugin']) > 255
                || !preg_match('#^[^/\\\\|\x00-\x1f]+\.(esm|esp|esl)$#Di', $actor['origin_plugin'])
                || !\synth_protocol_valid_id($actor['playthrough_id'] ?? null)
                || $actor['playthrough_id'] !== $cast[0]['playthrough_id']) return false;
            $key = CharacterKey::of($actor);
            $form = CharacterKey::runtimeFormId($actor['form_id']);
            if (!$key || in_array($form, ['0x00000000','0x00000014'], true)
                || isset($forms[$form]) || isset($characters[$key])) return false;
            $forms[$form] = $characters[$key] = true;
        }
        return true;
    }
}
