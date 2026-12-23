<?php

namespace Synth\Managers\PromptManager;

use Synth\Core\PlacedCharacter;

require_once dirname(__DIR__, 2).'/core/entities/dialogue.php';
require_once dirname(__DIR__, 2).'/managers/CharacterManager/Native/synth_biography.php';

// Pure prompt assembly from the NPC profile, bounded context and the player's text.
final class PromptManager
{
    // Authored expertise is part of the background; skills are only the actor's captured SPECIAL values.
    private const PROFILE_FIELDS = ['prompt_head' => 'Prompt head', 'core' => 'Short description', 'npc_static_bio' => 'Background',
        'appearance' => 'Appearance', 'personality' => 'Personality', 'occupation' => 'Occupation', 'speechstyle' => 'Speech style',
        'goals' => 'Goals'];

    // $knowledge is the turn's already rendered and bounded World Knowledge block, framed as in ordinary dialogue.
    // $questKnowledge is the already rendered, 8 KiB-bounded <quest_knowledge> block for this NPC.
    // $latestDiary is the actor's own escaped, bounded diary text; it is framed as subjective reflection.
    // $noteKnowledge is the already rendered, 12 KiB-bounded <shared_notes> block of notes handed to this NPC, followed by
    // the 1 KiB-bounded <recent_reads> titles the player read with this NPC nearby.
    public function messages(PlacedCharacter $character, array $situation, array $history, string $text, string $skills = '',
        string $knowledge = '', string $questKnowledge = '', string $latestDiary = '', string $noteKnowledge = '',
        string $sceneNotes = ''): array
    {
        $system = "You are {$character->displayName()} in Fallout 4. Reply in character with the character's utterance only, no narration, actions or markup. Respect nonverbal speech restrictions.";
        foreach (self::PROFILE_FIELDS as $field => $label) {
            $value = trim(strval($character->npc[$field] ?? ''));
            if ($field === 'npc_static_bio') $value = \synth_biography_background($value, strval($character->npc['skills'] ?? ''));
            if ($value !== '') $system .= "\n".$label.": ".mb_substr($value, 0, 4000);
        }
        // Keep saved context in the reusable prefix, before live stats and lore selected for this turn.
        if ($questKnowledge !== '') $system .= "\n".$questKnowledge;
        if ($latestDiary !== '') $system .= "\n<latest_diary_entry>\nYour own latest diary entry: a private, subjective reflection"
            ." written earlier, not a record of witnessed events.\n".$latestDiary."\n</latest_diary_entry>";
        if ($noteKnowledge !== '') $system .= "\n".$noteKnowledge;
        if ($skills !== '') $system .= "\n".$skills;
        if ($knowledge !== '') $system .= "\n<fallout_context>\n<knowledge>\n".$knowledge."\n</knowledge>\n</fallout_context>";
        $system .= $sceneNotes;
        $situation = json_encode($situation, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $formattedHistory = array_map(self::normalizeHistoryEntry(...), $history);
        return [['role' => 'system', 'content' => $system."\nSituation: ".$situation], ...$formattedHistory,
            ['role' => 'user', 'content' => $text]];
    }

    /**
     * Formats an earlier assistant line in line-by-line JSON history: always includes action and action_item
     * (empty strings by default, or the saved reply_action when the turn actually sent an action that was not
     * later cleared by a refusal/failure receipt).
     *
     * @param array<string, mixed> $payload
     * @param array{action?: string, action_item?: string}|null $replyAction
     */
    public static function formatAssistantHistoryLine(array $payload, ?array $replyAction = null): string
    {
        $action = '';
        $actionItem = '';
        if (is_array($replyAction) && is_string($replyAction['action'] ?? null) && trim($replyAction['action']) !== '') {
            $action = trim($replyAction['action']);
            $actionItem = is_string($replyAction['action_item'] ?? null) ? trim($replyAction['action_item']) : '';
        }

        $ordered = [];
        foreach (['character', 'listener', 'emotion', 'emotion_intensity', 'gesture', 'lang'] as $field) {
            if (array_key_exists($field, $payload)) {
                $ordered[$field] = $payload[$field];
            }
        }
        $ordered['action'] = $action;
        $ordered['action_item'] = $actionItem;
        if (array_key_exists('message', $payload)) {
            $ordered['message'] = $payload['message'];
        }
        foreach ($payload as $key => $value) {
            if (!array_key_exists($key, $ordered) && $key !== 'reply_action') {
                $ordered[$key] = $value;
            }
        }

        return json_encode($ordered, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /**
     * Ensures line-by-line assistant JSON history messages carry action/action_item fields
     * (and reflects context_metadata.reply_action when attached to the entry).
     *
     * @param array<string, mixed> $entry
     * @return array{role: string, content: string}
     */
    private static function normalizeHistoryEntry(array $entry): array
    {
        $role = (string) ($entry['role'] ?? 'user');
        $content = (string) ($entry['content'] ?? '');
        if ($role !== 'assistant' || $content === '' || !str_starts_with(ltrim($content), '{')) {
            return ['role' => $role, 'content' => $content];
        }
        $decoded = json_decode($content, true);
        if (!is_array($decoded) || !array_key_exists('message', $decoded)) {
            return ['role' => $role, 'content' => $content];
        }
        $replyAction = null;
        if (is_array($entry['reply_action'] ?? null)) {
            $replyAction = $entry['reply_action'];
        } elseif (is_array($entry['context_metadata']['reply_action'] ?? null)) {
            $replyAction = $entry['context_metadata']['reply_action'];
        } elseif (is_string($decoded['action'] ?? null) && trim($decoded['action']) !== '') {
            $replyAction = [
                'action' => $decoded['action'],
                'action_item' => is_string($decoded['action_item'] ?? null) ? $decoded['action_item'] : '',
            ];
        }

        return [
            'role' => $role,
            'content' => self::formatAssistantHistoryLine($decoded, $replyAction),
        ];
    }
}
