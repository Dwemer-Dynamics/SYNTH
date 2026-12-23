<?php

// One row of core_prompt as pages and managers see it, copied out of the mapped row so changing it never touches the database,
// plus the Prompts Manager's reads and custom-text writes (see PromptDao).

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\PromptDao;
use Synth\Core\Entities\Base\AbstractPrompt;

/** One row of core_prompt. */
final class Prompt extends AbstractPrompt
{
    use CopiesMappedEntity;

    /** Copies a loaded row into an untracked system object. */
    public static function fromMapped(AbstractPrompt $mapped): self
    {
        return self::copyOf($mapped);
    }

    /** Search metadata only, in editor order. @return list<array{prompt_key: string, description: ?string}> */
    public static function catalog(): array
    {
        return PromptDao::current()->catalog();
    }

    /**
     * Every prompt, ordered by key, with its default and custom text.
     *
     * @return list<array{prompt_key: string, default_prompt: ?string, custom_prompt: ?string, description: ?string, updated_at: ?string}>
     */
    public static function listTexts(): array
    {
        return array_map(static fn (array $row): array => [
            'prompt_key' => (string) $row['prompt_key'],
            'default_prompt' => $row['default_prompt'] === null ? null : (string) $row['default_prompt'],
            'custom_prompt' => $row['custom_prompt'] === null ? null : (string) $row['custom_prompt'],
            'description' => $row['description'] === null ? null : (string) $row['description'],
            'updated_at' => $row['updated_at'] === null ? null : (string) $row['updated_at'],
        ], PromptDao::current()->listAll());
    }

    /** The default and custom text of one prompt, or null when it has no row. @return array{custom_prompt: ?string, default_prompt: ?string}|null */
    public static function findTexts(string $promptKey): ?array
    {
        return PromptDao::current()->texts($promptKey);
    }

    /** Sets the custom text of an existing prompt; null clears it, so the default is used. True when the statement ran. */
    public static function storeCustom(string $promptKey, ?string $customPrompt): bool
    {
        return PromptDao::current()->setCustom($promptKey, $customPrompt);
    }
}
