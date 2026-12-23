<?php

declare(strict_types=1);

namespace Synth\Drivers\Itt;

use Synth\Bootstrap;

/** Bind one vision request to the settings read by legacy provider adapters. */
final class IttRequestScope
{
    // A failed description must not change the prompt or budget for the next capture.
    public static function run(string $driver, ?callable $formatPrompt, ?int $maxTokens, callable $request): mixed
    {
        $original = Bootstrap::config('ITT')[$driver];
        $config = $original;
        unset($config['request_tokens']);
        if ($formatPrompt !== null) {
            $config['AI_VISION_PROMPT'] = $formatPrompt((string) ($original['AI_VISION_PROMPT'] ?? ''));
        }
        if ($maxTokens !== null) {
            $config[$driver === 'llamacpp' ? 'request_tokens' : 'max_tokens'] = $maxTokens;
        }
        try {
            Bootstrap::setAt('ITT', $driver, $config);
            return $request();
        } finally {
            Bootstrap::setAt('ITT', $driver, $original);
        }
    }
}
