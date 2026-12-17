<?php

// The prompt template helpers of the legacy dialogue turn, formerly defined by prompts/dialogue_prompt.php and
// prompts/prompts.php (shouldTriggerRPGComment). PromptManager\TurnPrompts loads this file when it builds the prompt
// table, so the function_exists() checks elsewhere see them at the same point of the turn as before (R14a).

if (!function_exists('synthLoadManagedPromptTemplate')) {
    function synthLoadManagedPromptTemplate($promptKey, $fallbackPrompt, array $replacements = [], $logContext = "PROMPT")
    {
        $db = \Synth\Bootstrap::db();

        $promptText = null;
        try {
            if (isset($db) && is_object($db)) {
                $promptData = \Synth\Core\DbManager\Dao\PromptDao::current($db)->texts((string)$promptKey);
                if ($promptData) {
                    $promptText = (!empty($promptData['custom_prompt'])) ? $promptData['custom_prompt'] : $promptData['default_prompt'];
                }
            }
        } catch (Throwable $e) {
            if (class_exists('Logger')) {
                Logger::warn("[$logContext] Failed to load prompt from database, using hardcoded fallback: " . $e->getMessage());
            } else {
                \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'dialogue_prompt', "[$logContext] Failed to load prompt from database, using hardcoded fallback: " . $e->getMessage());
            }
        }

        if (!$promptText) {
            $promptText = $fallbackPrompt;
        }

        return strtr($promptText, $replacements);
    }
}

if (!function_exists('synthNormalizePromptActorName')) {
    function synthNormalizePromptActorName(string $name): string
    {
        return strtolower(trim($name));
    }
}

if (!function_exists('synthExtractDirectedListenerNamesFromText')) {
    function synthExtractDirectedListenerNamesFromText(string $text): array
    {
        if ($text === '') {
            return [];
        }

        if (!preg_match('/\((talking|whispering|shouting|speaking privately)\s+to\s+([^)]+)\)/i', $text, $matches)) {
            return [];
        }

        $raw = trim((string)($matches[2] ?? ''));
        if ($raw === '') {
            return [];
        }

        $parts = preg_split('/\s*(?:,| and )\s*/i', $raw);
        $names = [];
        foreach ($parts as $part) {
            $part = trim((string)$part);
            if ($part !== '') {
                $names[] = $part;
            }
        }

        return array_values(array_unique($names));
    }
}

if (!function_exists('synthIsStrictDirectedPlayerResponseContext')) {
    function synthIsStrictDirectedPlayerResponseContext(): bool
    {
        if (empty(\Synth\Bootstrap::config('ENFORCE_STRICT_RECHAT_RESPONSE'))) {
            return false;
        }

        if (!\Synth\Bootstrap::has('gameRequest') || !is_array(\Synth\Bootstrap::gameRequest())) {
            return false;
        }

        $eventType = strtolower(trim((string)(\Synth\Bootstrap::gameRequest()[0] ?? '')));
        if (!in_array($eventType, ['inputtext', 'inputtext_s'], true)) {
            return false;
        }

        return true;
    }
}

if (!function_exists('synthGetRechatPreviousSpeakerName')) {
    function synthGetRechatPreviousSpeakerName(): string
    {
        if (synthIsStrictDirectedPlayerResponseContext()) {
            return trim((string)(\Synth\Bootstrap::config("PLAYER_NAME") ?? "Player"));
        }

        $speaker = trim((string)(\Synth\Bootstrap::config("RECHAT_PREVIOUS_SPEAKER") ?? ""));
        if ($speaker === "") {
            try {
                $db = \Synth\Bootstrap::db();
                if (isset($db)) {
                    $speaker = trim((string)(\Synth\Core\DbManager\Dao\SpeechDao::current($db)->latestSpeaker() ?? ""));
                }
            } catch (\Throwable $e) {
                $speaker = "";
            }
        }
        if ($speaker === "") {
            $speaker = trim((string)(\Synth\Bootstrap::config("PLAYER_NAME") ?? ""));
        }

        return $speaker;
    }
}

if (!function_exists('synthIsStrictRechatResponseEnabled')) {
    function synthIsStrictRechatResponseEnabled(): bool
    {
        return !empty(\Synth\Bootstrap::config('ENFORCE_STRICT_RECHAT_RESPONSE'));
    }
}

if (!function_exists('synthIsStrictRechatPromptContext')) {
    function synthIsStrictRechatPromptContext(): bool
    {
        if (!synthIsStrictRechatResponseEnabled()) {
            return false;
        }

        if (!\Synth\Bootstrap::has('gameRequest') || !is_array(\Synth\Bootstrap::gameRequest())) {
            return false;
        }

        return in_array((\Synth\Bootstrap::gameRequest()[0] ?? ""), ["rechat", "continue"], true);
    }
}

if (!function_exists('synthIsStrictResponsePromptContext')) {
    function synthIsStrictResponsePromptContext(): bool
    {
        return synthIsStrictRechatPromptContext() || synthIsStrictDirectedPlayerResponseContext();
    }
}

if (!function_exists('synthLoadManagedRechatCuePrompts')) {
    function synthLoadManagedRechatCuePrompts(): array
    {
        $previousSpeaker = synthGetRechatPreviousSpeakerName();
        if (\Synth\Managers\ContextManager\Spectator::npcTurn() && !\Synth\Managers\ContextManager\Spectator::npcNames([$previousSpeaker])) {
            return ['Continue the scene in character. Address only a present NPC or speak to yourself.'];
        }
        $replacements = [
            "{SYNTH_NAME}" => synthGetPromptCharacterName(),
            "{NARRATOR_NAME}" => synthGetNarratorRoleplayName(),
            "{TEMPLATE_DIALOG}" => \Synth\Bootstrap::config("TEMPLATE_DIALOG"),
            "{PREVIOUS_SPEAKER}" => $previousSpeaker,
        ];

        $strictFallback = "Dialogue turn for {SYNTH_NAME}. The previous speaker was {PREVIOUS_SPEAKER}. You must respond directly to {PREVIOUS_SPEAKER}.";
        $relaxedFallbacks = [
            "Dialogue turn for {SYNTH_NAME}. Respond naturally to whoever just spoke. Address the previous speaker directly. {TEMPLATE_DIALOG}",
            "Dialogue turn for {SYNTH_NAME}. Continue the conversation naturally. Address whoever you're actually responding to. {TEMPLATE_DIALOG}",
            "Dialogue turn for {SYNTH_NAME}. Focus on one actor - respond to whoever just spoke. {TEMPLATE_DIALOG}",
        ];

        if (synthIsStrictResponsePromptContext()) {
            $strictPrompts = [];
            for ($i = 1; $i <= 3; $i++) {
                $strictPrompts[] = synthLoadManagedPromptTemplate(
                    "rechat_response_prompt_strict_{$i}",
                    $strictFallback,
                    $replacements,
                    "RECHAT_RESPONSE_PROMPT_STRICT"
                );
            }
            return $strictPrompts;
        }

        $relaxedPrompts = [];
        foreach ($relaxedFallbacks as $index => $fallbackPrompt) {
            $relaxedPrompts[] = synthLoadManagedPromptTemplate(
                "rechat_response_prompt_relaxed_" . ($index + 1),
                $fallbackPrompt,
                $replacements,
                "RECHAT_RESPONSE_PROMPT_RELAXED"
            );
        }

        return $relaxedPrompts;
    }
}

if (!function_exists('synthLoadManagedRechatListenerPrompt')) {
    function synthLoadManagedRechatListenerPrompt(): string
    {
        if (\Synth\Managers\ContextManager\Spectator::npcTurn() && !\Synth\Managers\ContextManager\Spectator::npcNames([synthGetRechatPreviousSpeakerName()])) {
            return 'Name a present NPC or leave blank when speaking to yourself.';
        }
        $replacements = [
            "{SYNTH_NAME}" => synthGetPromptCharacterName(),
            "{NARRATOR_NAME}" => synthGetNarratorRoleplayName(),
            "{PREVIOUS_SPEAKER}" => synthGetRechatPreviousSpeakerName(),
        ];

        if (synthIsStrictResponsePromptContext()) {
            return synthLoadManagedPromptTemplate(
                'rechat_listener_prompt_strict',
                "specify who {SYNTH_NAME} is talking to. The listener must be exactly {PREVIOUS_SPEAKER}. Address the person who just spoke.",
                $replacements,
                "RECHAT_LISTENER_PROMPT_STRICT"
            );
        }

        return synthLoadManagedPromptTemplate(
            'rechat_listener_prompt_relaxed',
            "specify who {SYNTH_NAME} is talking to. Address whoever just spoke - can be any person in the conversation.",
            $replacements,
            "RECHAT_LISTENER_PROMPT_RELAXED"
        );
    }
}

if (!function_exists('synthLoadManagedContinueCuePrompts')) {
    function synthLoadManagedContinueCuePrompts(string $mode = 'continue'): array
    {
        if (synthIsStrictResponsePromptContext()) {
            return synthLoadManagedRechatCuePrompts();
        }

        $fallback = "Dialogue turn for {SYNTH_NAME}. Continue the ongoing discussion. Build on what was just said. {TEMPLATE_DIALOG}";

        return [
            strtr($fallback, [
                "{SYNTH_NAME}" => synthGetPromptCharacterName(),
                "{NARRATOR_NAME}" => synthGetNarratorRoleplayName(),
                "{TEMPLATE_DIALOG}" => \Synth\Bootstrap::config("TEMPLATE_DIALOG"),
            ]),
        ];
    }
}

// Helper function to check if RPG comment should trigger based on type and probability
if (!function_exists('shouldTriggerRPGComment')) {
function shouldTriggerRPGComment($eventType) {
    // Check if this event type is enabled
    if (empty(\Synth\Bootstrap::config('RPG_COMMENTS')) || !in_array($eventType, \Synth\Bootstrap::config("RPG_COMMENTS"))) {
        return false;
    }

    // Get the trigger chance percentage (default 50%)
    $chance = 20;
    if (\Synth\Bootstrap::has('RPG_COMMENTS_CHANCE')) {
        $chance = intval(\Synth\Bootstrap::config("RPG_COMMENTS_CHANCE"));
    }

    // Clamp chance to 0-100
    $chance = max(0, min(100, $chance));

    // If chance is 100, always trigger
    if ($chance >= 100) {
        return true;
    }

    // If chance is 0, never trigger
    if ($chance <= 0) {
        return false;
    }

    // Roll the dice: random number 1-100, trigger if <= chance
    return (rand(1, 100) <= $chance);
}
}
