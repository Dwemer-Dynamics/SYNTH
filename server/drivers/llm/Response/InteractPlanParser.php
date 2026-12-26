<?php

/**
 * Reads the JSON object the Interact planner model must return: a list of steps and one failure line.
 *
 * Each step's fields are checked by InteractPlanner against the effect registry after this parser
 * accepts the two top-level fields. Nothing in the reply reaches the game before that check.
 */
declare(strict_types=1);

namespace Synth\Drivers\Llm\Response;

final class InteractPlanParser
{
    /** Largest reply text read from the planner model. */
    public const MAX_REPLY_BYTES = 16384;

    /**
     * Keeps the schema built for this request's eligible effects.
     *
     * @param array<string, mixed> $schema
     */
    public function __construct(private readonly array $schema)
    {
    }

    /**
     * Returns the schema name sent to providers that accept a JSON schema.
     */
    public function getSchemaName(): string
    {
        return 'interact_plan';
    }

    /**
     * Returns the request-specific schema.
     *
     * @return array<string, mixed>
     */
    public function getJsonSchema(): array
    {
        return $this->schema;
    }

    /**
     * Parses raw model text into the top-level plan object, keeping unknown fields so the planner
     * check can drop invalid ones cleanly. Returns null when the reply is missing steps or failure_narration.
     *
     * @return array<string, mixed>|null
     */
    public function parse(string $text): ?array
    {
        if ($text === '' || strlen($text) > self::MAX_REPLY_BYTES) {
            return null;
        }
        $trimmed = trim($text);
        if (preg_match('/^```(?:json)?\s*(.*?)\s*```$/Ds', $trimmed, $match) === 1) {
            $trimmed = $match[1];
        }
        $decoded = json_decode($trimmed, true, 16);
        if (!is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
            return null;
        }
        if (!is_array($decoded['steps'] ?? null) || !array_is_list($decoded['steps'])) {
            return null;
        }
        if (!is_string($decoded['failure_narration'] ?? null)) {
            return null;
        }

        return $decoded;
    }
}
