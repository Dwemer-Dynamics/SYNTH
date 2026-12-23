<?php

declare(strict_types=1);

namespace Synth\Managers\PromptManager;

use InvalidArgumentException;
use Synth\Bootstrap;
use Synth\Managers\ActionsManager\CombatDecideFirst;
use Synth\Managers\DecisionManager\ChoiceQuestion;
use Synth\Managers\QuestManager\AuthoredQuestProgression;
use Synth\Core\Entities\System\Prompt;

/** One stored setting per request, even when several prompts contribute to it. */
final class PromptControls
{
    // Label, original output budget (null follows the connector), editable frame, related wording keys.
    // Keep quoted inputs, evidence, mandatory instructions and response schemas in the callers.
    private const REQUESTS = [
        'player_auto_chat_suggestions' => ['Auto Chat suggestions', 128,
            'You are roleplaying as {player} in the Commonwealth. You are speaking to {target}. Offer two distinct, natural responses to the conversation.', []],
        'player_auto_chat' => ['Auto Chat rewrite', null,
            'You are roleplaying as {player} in Fallout 4. You are currently speaking to {target}.',
            ['player_auto_chat', 'player_auto_chat_continue']],
        'player_respeech' => ['Player re-speech', 4000, 'You are roleplaying as {player}.',
            ['player_respeech_rewrite_prompt', 'player_respeech_output_prompt', 'player_respeech_output_strip_prompt',
                'player_respeech_rewrite_strip_prompt']],
        'private_narrator' => ['Private narrator replies and automatic lines', null, 'Reply in your own voice',
            ['narrator_smart_wait', 'private_narrator_welcome', 'private_narrator_random', 'private_narrator_bored',
                'private_narrator_quest', 'private_narrator_quest_unnamed', 'private_narrator_readable']],
        'npc_hypnosis' => ['NPC hypnosis', 2500, 'Write in English, in the third person.', []],
        'character_draft' => ['Character draft', 2048,
            'You are a writing assistant. Examine this character sheet and any dialogue or events provided from the fictional universe of Fallout.', []],
        'biography_first_draft' => ['First biography', 2500, 'Write in English, in the third person.', ['biography_first_draft']],
        'item_auto_description' => ['Automatic item descriptions', 200, 'Write in English.', ['item_auto_description']],
        'bgl_life' => ['Background Life thoughts, diaries and letters', 1500,
            'Write in English, in the first person, as {name}.',
            ['bgl_thought_style', 'bgl_diary_style', 'bgl_letter_style', 'bgl_letter_reply_style']],
        'bgl_conversation' => ['Background Life conversations', 1200, 'Write in English.', []],
        'memory_summary' => ['Conversation and event summaries', null, "This is a playthrough in Fallout 4.\n{{wording}}",
            ['memory_subsystem_summary', 'memory_record', 'summary_prompt']],
        'individual_memory' => ['Individual memory', null, '{{wording}}',
            ['memory_subsystem_summary_individual', 'memory_individual_request']],
        'middleterm' => ['Middle-term narrative', 2048, '{{wording}}',
            ['middleterm_narrative_summarizer', 'middleterm_narrative_request']],
        'npc_diary' => ['Manual NPC diary', null, '{{wording}}', []],
        'player_diary' => ['Player diary', null, '{{wording}}', []],
        'narrator_diary' => ['Narrator diary', null, '{{wording}}', []],
        'dynamic_personality' => ['Dynamic personality', null,
            'Focus mostly on information about {name} and mostly ignore details about other characters mentioned in the dialogue.', ['dynamic_prompt_personality']],
        'dynamic_profile' => ['Other dynamic profile fields', null,
            'Focus mostly on information about {name} and mostly ignore details about other characters mentioned in the dialogue.',
            ['dynamic_prompt_occupation', 'dynamic_prompt_skills', 'dynamic_prompt_speechstyle', 'dynamic_prompt_goals']],
        'vision' => ['Vision descriptions', null, '{{wording}}', ['vision_place_background', 'vision_npc_appearance']],
        'rumor_scan' => ['Rumor scan', 800, 'Write each rumor as one short sentence of gossip', []],
        'rumor_judge' => ['Rumor judge', 300, 'For each one decide whether ordinary people would pass it on to others:', []],
    ];

    // These cues share a dialogue budget or use a closed choice. Never offer a separate token override.
    public const CONTINUE_DIRECTION = 'Keep talking. Carry on from your last line with your next thought, without repeating what you already said.';
    private const FOLLOW_UP_RULE = ' Do not ask follow-up questions.';
    private const SURROUNDINGS_RULE = ' ' . PromptDefaults::OWNED_RULES['surroundings_reply'];
    private const INSTRUCTIONS = [
        'continue_speaking' => ['Continue Speaking', self::CONTINUE_DIRECTION, ''],
        'continue_dialogue' => ['Non-strict continuation', 'Dialogue turn for {name}. Continue the ongoing discussion. Build on what was just said.', ''],
        'interrupted_reply' => ['Reply after a cut-off line (blank adds no direction)', '', ''],
        'inventory_reply' => ['Check Inventory with default Action Editor wording',
            'Reply with one short in-character line about the inventory result below.', self::FOLLOW_UP_RULE],
        'surroundings_reply' => ['Inspect Surroundings with default Action Editor wording',
            'Reply with one short in-character observation about the surroundings using the tool result below.', self::SURROUNDINGS_RULE],
        'combat_decision' => ['Combat decision', CombatDecideFirst::FRAME, CombatDecideFirst::RULES],
        'quest_progression' => ['Authored quest progression', AuthoredQuestProgression::FRAME, AuthoredQuestProgression::RULES],
    ];

    // Reserve room for the mandatory rules before a question reaches its constructor.
    private static function instructionLimit(string $id): int
    {
        return in_array($id, ['combat_decision', 'quest_progression'], true)
            ? ChoiceQuestion::MAX_INSTRUCTION_LENGTH - mb_strlen(self::INSTRUCTIONS[$id][2])
            : 1024;
    }

    // Expand names only once. The mandatory suffix never comes from storage.
    public static function instruction(string $id, array $values = []): string
    {
        [, $frame, $rules] = self::INSTRUCTIONS[$id];
        return strtr(self::custom($id . '__fixed') ?? $frame, $values) . $rules;
    }

    // Preserve explicit overrides, disabled replies and nonstandard base metadata.
    public static function applyFollowUp(string $code, array &$config, array $custom): void
    {
        if (empty($config['enabled']) || empty($config['prompt']) || array_key_exists('followup_prompt', $custom)) {
            return;
        }
        $prompt = $config['prompt'];
        $id = match ($code) {
            'CheckInventory' => 'inventory_reply',
            'InspectSurroundings' => 'surroundings_reply',
            default => null,
        };
        if ($id === null || !in_array($prompt, [self::INSTRUCTIONS[$id][1] . self::FOLLOW_UP_RULE, self::INSTRUCTIONS[$id][1] . self::INSTRUCTIONS[$id][2]], true)) {
            return;
        }
        $config['prompt'] = self::instruction($id);
    }

    // Match narrower transport limits so saved values are never silently clamped.
    private static function range(string $request): array
    {
        return match ($request) {
            'vision' => [64, 4096],
            'private_narrator', 'player_auto_chat', 'player_auto_chat_suggestions' => [16, 2048],
            default => [1, 32000],
        };
    }

    // Existing installations gain missing controls on editor discovery. Never overwrite stored wording.
    public static function entries(): array
    {
        $entries = [];
        foreach (self::REQUESTS as $id => [$label, $tokens, $frame]) {
            [$min, $max] = self::range($id);
            $entries[$id . '__tokens'] = [(string) ($tokens ?? 'Connector default'),
                "$label · Output tokens ({$min}–{$max}). Clear to restore the original request budget."];
            if ($frame !== null) {
                $entries[$id . '__fixed'] = [$frame, "$label · Fixed instructions. Keep each placeholder exactly once."];
            }
        }
        foreach (self::INSTRUCTIONS as $id => [$label, $frame]) {
            $limit = self::instructionLimit($id);
            $entries[$id . '__fixed'] = [$frame, "$label · Fixed instructions, up to $limit characters. Keep each placeholder exactly once."];
        }
        return $entries;
    }

    // Attach links to the original wording and both settings without duplicating overrides in exports.
    public static function describe(array $items): array
    {
        $links = [];
        foreach (self::REQUESTS as $id => [$label, $tokens, $frame, $keys]) {
            $keys[] = $id . '__tokens';
            if ($frame !== null) {
                $keys[] = $id . '__fixed';
            }
            foreach ($keys as $key) {
                $links[$key] = ['request' => $label, 'related' => $keys, 'range' => self::range($id),
                    'kind' => match ($key) {
                        $id . '__tokens' => 'tokens',
                        $id . '__fixed' => 'fixed',
                        default => 'wording',
                    }];
            }
        }
        foreach (self::INSTRUCTIONS as $id => [$label]) {
            $key = $id . '__fixed';
            $limit = self::instructionLimit($id);
            $links[$key] = ['request' => $label, 'related' => [$key], 'range' => [1, $limit],
                'kind' => 'fixed', 'maxCharacters' => $limit];
        }
        foreach ($items as &$item) {
            $key = $item['prompt_key'];
            if (isset($links[$key])) {
                $item['control'] = $links[$key];
            }
        }
        return $items;
    }

    // Validate only registered keys. Unrelated imported prompt names may also end in these suffixes.
    public static function validate(string $key, ?string $value): void
    {
        if ($value === null) {
            return;
        }
        $id = substr($key, 0, -8);
        if (isset(self::REQUESTS[$id]) && $key === $id . '__tokens') {
            [$min, $max] = self::range($id);
            if (!preg_match('/^[1-9][0-9]{0,4}$/D', $value) || (int) $value < $min || (int) $value > $max) {
                throw new InvalidArgumentException("Enter a whole number from $min to $max without spaces or leading zeros.");
            }
        }
        $id = substr($key, 0, -7);
        $frame = self::REQUESTS[$id][2] ?? self::INSTRUCTIONS[$id][1] ?? null;
        if ($frame !== null && $key === $id . '__fixed') {
            if (isset(self::INSTRUCTIONS[$id]) && mb_strlen($value) > self::instructionLimit($id)) {
                throw new InvalidArgumentException('Use at most ' . self::instructionLimit($id) . ' characters.');
            }
            preg_match_all('/\{\{wording\}\}|\{[a-z]+\}/', $frame, $matches);
            $rest = $value;
            foreach ($matches[0] as $marker) {
                if (substr_count($value, $marker) !== 1) {
                    throw new InvalidArgumentException("Keep $marker exactly once.");
                }
                $rest = str_replace($marker, '', $rest);
            }
            // Leave at least one byte for the required diary wording.
            if (str_ends_with($id, '_diary') && strlen($rest) >= 16384) {
                throw new InvalidArgumentException('Use fewer than 16384 bytes outside the diary wording placeholder.');
            }
            if (strpbrk($rest, '{}') !== false || trim($value) === '') {
                throw new InvalidArgumentException('Use only the placeholders in the default instructions.');
            }
        }
    }

    // Recheck persisted data, including older imports. A missing or malformed override keeps the caller's default.
    private static function custom(string $key): ?string
    {
        try {
            $value = Prompt::findTexts($key)['custom_prompt'] ?? null;
            if (!is_string($value) || str_contains($value, "\0") || !preg_match('//u', $value)
                || mb_strlen($value) > PromptTexts::MAX_CHARACTERS) {
                return null;
            }
            self::validate($key, $value);
            return $value;
        } catch (\Throwable) {
            return null;
        }
    }

    // Substitute once so markers inside existing wording and game names remain literal.
    public static function fixed(string $id, string $wording = '', array $values = [], ?string $defaultFrame = null): string
    {
        $frame = self::REQUESTS[$id][2] ?? throw new InvalidArgumentException('Unknown instruction frame.');
        return strtr(self::custom($id . '__fixed') ?? $defaultFrame ?? $frame, ['{{wording}}' => $wording] + $values);
    }

    // Drivers prefer the forced budget to request options. Keep it local to one worker call.
    public static function withTokenLimit(?int $tokens, callable $request): mixed
    {
        $key = 'FORCE_MAX_TOKENS';
        $present = Bootstrap::exists($key);
        $previous = Bootstrap::config($key);
        try {
            Bootstrap::set($key, $tokens);
            return $request();
        } finally {
            if ($present) {
                Bootstrap::set($key, $previous);
            } else {
                Bootstrap::forget($key);
            }
        }
    }

    // Null means leave the connector's own configuration untouched, including omitted parameters.
    public static function tokens(string $id, ?int $fallback = null): ?int
    {
        if (!isset(self::REQUESTS[$id])) {
            throw new InvalidArgumentException('Unknown request budget.');
        }
        $value = self::custom($id . '__tokens');
        return $value === null ? $fallback ?? self::REQUESTS[$id][1] : (int) $value;
    }
}
