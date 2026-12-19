<?php

declare(strict_types=1);

namespace Synth\Managers\PromptManager;

use InvalidArgumentException;
use Synth\Core\Entities\System\Prompt;

/**
 * The Prompts Manager's prompt texts (core_prompt): every prompt with its default and custom wording, and the one write,
 * the custom wording of an existing prompt. An empty or null custom text clears it, so the prompt uses its default again,
 * as the classic Prompts Manager does. Defaults and descriptions are seeded by the server and never written here.
 */
final class PromptTexts
{
    /** The longest custom text accepted, in characters. */
    public const MAX_CHARACTERS = 65536;

    /** Search metadata only, in editor order. @return list<array{prompt_key: string, description: ?string}> */
    public function catalog(): array
    {
        self::seedDefaults();
        return Prompt::catalog();
    }

    /** @return list<array{prompt_key: string, default_prompt: ?string, custom_prompt: ?string, description: ?string, updated_at: ?string, control?: array}> */
    public function list(): array
    {
        self::seedDefaults();
        return PromptControls::describe(Prompt::listTexts());
    }

    // Adds the code-owned entries (PromptDefaults) before first use; a failure only leaves them out of this list.
    private static function seedDefaults(): void
    {
        try {
            PromptDefaults::seedMissing();
        } catch (\Throwable) {
        }
    }

    /**
     * Stores (or, for null or blank text, clears) the custom text of an existing prompt and returns its texts afterwards.
     *
     * @throws InvalidArgumentException with a message safe to show, when the text is not acceptable.
     * @return array{custom_prompt: ?string, default_prompt: ?string}|null null when no prompt has this key
     */
    public function setCustom(string $promptKey, ?string $customPrompt): ?array
    {
        if (Prompt::findTexts($promptKey) === null) {
            return null;
        }
        if ($customPrompt !== null) {
            if (preg_match('//u', $customPrompt) !== 1 || str_contains($customPrompt, "\0")) {
                throw new InvalidArgumentException('The custom prompt must be UTF-8 text without NUL characters.');
            }
            if (mb_strlen($customPrompt) > self::MAX_CHARACTERS) {
                throw new InvalidArgumentException('The custom prompt is longer than ' . self::MAX_CHARACTERS . ' characters.');
            }
            if (trim($customPrompt) === '') {
                $customPrompt = null;
            }
        }
        PromptControls::validate($promptKey, $customPrompt);
        if (!Prompt::storeCustom($promptKey, $customPrompt)) {
            throw new \RuntimeException('The custom prompt was not stored.');
        }

        return Prompt::findTexts($promptKey);
    }
}
