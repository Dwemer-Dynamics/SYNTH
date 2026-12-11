<?php

/**
 * Defines the strict JSON a chat model returns when it weighs a closed list of options (chevo's format).
 *
 * The reply is one flat object with one whole number from 0 to 100 per option, under the short keys "o1", "o2", ... in
 * the order the options were listed, plus "none" when none of them may be right. A higher number means the model finds
 * that option more likely. Short keys keep the model from copying or inventing option IDs.
 */
declare(strict_types=1);

namespace Synth\Drivers\Llm\Response;

use InvalidArgumentException;

final class TypedChoiceParser
{
    /** The key of "none of these options". */
    public const NONE = 'none';

    /** The most options one choice may list. */
    public const MAX_OPTIONS = 12;

    /**
     * The most options a choice may list when its caller opts in. chevo allows 32; SynthServer allows 40 because the
     * negotiated Fallout 4 catalogue holds 36 action codes (plus Talk for Jev) and two-step shows up to 40.
     */
    public const EXTENDED_MAX_OPTIONS = 40;

    public const MIN_WEIGHT = 0;
    public const MAX_WEIGHT = 100;

    /** The longest reply text that is read. */
    private const MAX_REPLY_BYTES = 4096;

    /**
     * Expects one weight per option, and one for "none" when $allowNone is set.
     */
    public function __construct(private readonly int $optionCount, private readonly bool $allowNone = false, int $maxOptions = self::MAX_OPTIONS)
    {
        if ($maxOptions < self::MAX_OPTIONS || $maxOptions > self::EXTENDED_MAX_OPTIONS) {
            throw new InvalidArgumentException('A typed choice may allow ' . self::MAX_OPTIONS . ' to ' . self::EXTENDED_MAX_OPTIONS . ' options.');
        }
        if ($optionCount < 1 || $optionCount > $maxOptions) {
            throw new InvalidArgumentException('A typed choice needs 1 to ' . $maxOptions . ' options.');
        }
    }

    /**
     * Returns the keys of the reply in order: "o1" for the first option, and "none" last when it is allowed.
     *
     * @return list<string>
     */
    public function keys(): array
    {
        $keys = [];
        for ($number = 1; $number <= $this->optionCount; $number++) {
            $keys[] = 'o' . $number;
        }
        if ($this->allowNone) {
            $keys[] = self::NONE;
        }

        return $keys;
    }

    /**
     * Returns the provider JSON schema in strict mode: every weight is required and no other field is allowed.
     *
     * @return array<string, mixed>
     */
    public function getJsonSchema(): array
    {
        $properties = [];
        foreach ($this->keys() as $key) {
            $properties[$key] = ['type' => 'integer', 'minimum' => self::MIN_WEIGHT, 'maximum' => self::MAX_WEIGHT];
        }

        return ['name' => 'typed_choice', 'strict' => true, 'schema' => [
            'type' => 'object',
            'properties' => $properties,
            'required' => $this->keys(),
            'additionalProperties' => false,
        ]];
    }

    /**
     * Reads a reply into the weight of every key, or null when it is not exactly one usable set of weights.
     *
     * One optional Markdown code fence is tolerated; nothing else is guessed.
     *
     * @return array<string, int>|null
     */
    public function parse(string $text): ?array
    {
        if (strlen($text) > self::MAX_REPLY_BYTES) {
            return null;
        }
        $text = trim($text);
        if (preg_match('/^```(?:json)?\s*(.*?)\s*```$/Ds', $text, $match) === 1) {
            $text = $match[1];
        }
        $answer = json_decode($text, true, 4);
        if (!is_array($answer) || ($answer !== [] && array_is_list($answer))) {
            return null;
        }

        return $this->findProblem($answer) === null ? $answer : null;
    }

    /**
     * Returns what is wrong with a decoded answer, or null when it is usable: every key once, no other key, whole
     * numbers in range, and not all zero.
     *
     * @param array<mixed> $answer
     */
    public function findProblem(array $answer): ?string
    {
        $keys = $this->keys();
        foreach (array_keys($answer) as $key) {
            if (!in_array($key, $keys, true)) {
                return 'unknown key';
            }
        }
        $total = 0;
        foreach ($keys as $key) {
            $weight = $answer[$key] ?? null;
            if (!is_int($weight)) {
                return "missing or non-integer weight for {$key}";
            }
            if ($weight < self::MIN_WEIGHT || $weight > self::MAX_WEIGHT) {
                return "weight out of range for {$key}";
            }
            $total += $weight;
        }

        return $total === 0 ? 'all weights are zero' : null;
    }
}
