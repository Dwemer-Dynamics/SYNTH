<?php

/**
 * One typed question for TypedChoice: pick one of a closed list of options.
 *
 * It names what the choice is for, tells the model what to decide, gives the data to decide on and the options, and
 * says which option is used when the model gives no usable answer. A question that cannot be asked (no options, an
 * unknown fallback, a limit out of range, a context that cannot be sent as JSON) is a mistake in the calling code and
 * is refused here, before any model call.
 *
 * The API follows chevo's ChoiceQuestion. SYNTH adds per-question knobs so existing SYNTH callers keep their
 * exact behaviour (see README.md, "SYNTH knobs"): the floor mode, a lower minimum time limit, the Jev wire names of the
 * question and of "none", and a closed chat answer format for callers that already have their own prompt.
 */
declare(strict_types=1);

namespace Synth\Managers\DecisionManager;

use Closure;
use InvalidArgumentException;
use JsonException;
use Synth\Drivers\Llm\Response\TypedChoiceParser;

final class ChoiceQuestion
{
    /** The ID of "none of these options", in the result and as a fallback, when the question allows it. */
    public const NONE = TypedChoiceParser::NONE;

    /** SYNTH's "no policy" fallback: nothing is chosen and the caller keeps its ordinary path (ordinary LLM actions). */
    public const NO_POLICY = self::NONE;

    public const MAX_OPTIONS = TypedChoiceParser::MAX_OPTIONS;

    /** The most options a question may list when it opts in with $maxOptions; ordinary questions keep MAX_OPTIONS. */
    public const EXTENDED_MAX_OPTIONS = TypedChoiceParser::EXTENDED_MAX_OPTIONS;

    /** The limits a question may set for itself. Null uses the service's built-in limit. */
    public const MIN_TIMEOUT_MS = 200;
    public const MAX_TIMEOUT_MS = 10000;

    /** The lowest minimum a question may opt in to: SYNTH's Jev action budget is clamped to 50..750 ms. */
    public const LEGACY_MIN_TIMEOUT_MS = 50;

    /** The top option's probability must reach the floor, and no other option may share the top place (chevo). */
    public const FLOOR_PROBABILITY = 'probability';
    /** The Jev answer's own confidence in its choice must reach the floor (SYNTH's JEV_ACTION_MIN_CONFIDENCE). */
    public const FLOOR_JEV_CONFIDENCE = 'jev_confidence';
    /** A closed pick with no weights: the chosen option is taken as answered. Only for a closed chat answer. */
    public const FLOOR_NONE = 'none';

    private const FLOOR_MODES = [self::FLOOR_PROBABILITY, self::FLOOR_JEV_CONFIDENCE, self::FLOOR_NONE];

    private const MAX_INSTRUCTION_LENGTH = 2000;
    private const MAX_DESCRIPTION_LENGTH = 300;
    private const WIRE_KEY_PATTERN = '/^[A-Za-z][A-Za-z0-9_]{0,31}$/D';

    /** @var list<array{id: string, description: string}> The options in the order the caller gave them. */
    public readonly array $options;

    /** The context as the JSON text the model receives; an empty context is an empty object. */
    public readonly string $contextJson;

    /**
     * Creates the question and checks every part of it.
     *
     * @param string $purpose What the choice is for, in lowercase dotted words such as "action.jev"; logged as "decision.<purpose>".
     * @param string $instruction What the model must decide, in one or two sentences.
     * @param array<string, mixed> $context The data to decide on; sent as JSON and treated as untrusted text.
     * @param list<array{id: string, description: string}> $options One to $maxOptions options: a unique ID and a one-line description.
     * @param string $fallback The option ID used when the model gives no usable answer; NONE (NO_POLICY) when $allowNone is set.
     * @param bool $allowNone Whether "none of these" is a possible answer. SYNTH's Jev "abstain" maps to it.
     * @param int|null $timeoutMs Whole-call time limit for this question; null uses the service's built-in limit.
     * @param float|null $confidenceFloor Lowest accepted value for $floorMode; null uses the service's floor.
     * @param (Closure(): bool)|null $cancelWhen True abandons the call.
     * @param array<string, mixed> $meta Labels for the request log, such as "request_id". Never the player's words.
     * @param int $maxOptions The most options this question may list: MAX_OPTIONS unless the caller opts in to more.
     * @param string $floorMode FLOOR_PROBABILITY (chevo), FLOOR_JEV_CONFIDENCE (SYNTH Jev) or FLOOR_NONE (closed chat pick).
     * @param int $minTimeoutMs The lowest $timeoutMs this question accepts: MIN_TIMEOUT_MS, or down to LEGACY_MIN_TIMEOUT_MS.
     * @param string $questionId The Jev question key on the wire; "q1" unless a caller keeps an existing wire format.
     * @param string $noneKey The Jev criteria key of "none of these"; SYNTH's action classifier calls it "abstain".
     * @param string|null $noneDescription What "none" means in the standard chat prompt or Jev criteria. Null keeps the generic text.
     * @param list<array{role: string, content: string}>|null $chatMessages The caller's own chat prompt for the chat lane.
     * @param (Closure(string): ?string)|null $readChatAnswer Reads the reply to $chatMessages into an option ID, NONE, or null when unusable.
     * @throws InvalidArgumentException When the question cannot be asked.
     */
    public function __construct(
        public readonly string $purpose,
        public readonly string $instruction,
        public readonly array $context,
        array $options,
        public readonly string $fallback,
        public readonly bool $allowNone = false,
        public readonly ?int $timeoutMs = null,
        public readonly ?float $confidenceFloor = null,
        public readonly ?Closure $cancelWhen = null,
        public readonly array $meta = [],
        public readonly int $maxOptions = self::MAX_OPTIONS,
        public readonly string $floorMode = self::FLOOR_PROBABILITY,
        public readonly int $minTimeoutMs = self::MIN_TIMEOUT_MS,
        public readonly string $questionId = 'q1',
        public readonly string $noneKey = self::NONE,
        public readonly ?string $noneDescription = null,
        public readonly ?array $chatMessages = null,
        public readonly ?Closure $readChatAnswer = null,
    ) {
        if (preg_match('/^[a-z0-9_]+(\.[a-z0-9_]+)*$/D', $purpose) !== 1) {
            throw new InvalidArgumentException('A choice needs a purpose in lowercase dotted words, such as "action.jev".');
        }
        if (trim($instruction) === '' || mb_strlen($instruction) > self::MAX_INSTRUCTION_LENGTH) {
            throw new InvalidArgumentException('A choice needs an instruction of at most ' . self::MAX_INSTRUCTION_LENGTH . ' characters.');
        }
        if ($maxOptions < self::MAX_OPTIONS || $maxOptions > self::EXTENDED_MAX_OPTIONS) {
            throw new InvalidArgumentException('A choice may allow ' . self::MAX_OPTIONS . ' to ' . self::EXTENDED_MAX_OPTIONS . ' options.');
        }
        if (!in_array($floorMode, self::FLOOR_MODES, true)) {
            throw new InvalidArgumentException("The floor mode \"{$floorMode}\" is not known.");
        }
        if ($minTimeoutMs < self::LEGACY_MIN_TIMEOUT_MS || $minTimeoutMs > self::MIN_TIMEOUT_MS) {
            throw new InvalidArgumentException('A choice minimum time limit must be from ' . self::LEGACY_MIN_TIMEOUT_MS . ' to ' . self::MIN_TIMEOUT_MS . ' ms.');
        }
        if (preg_match(self::WIRE_KEY_PATTERN, $questionId) !== 1 || preg_match(self::WIRE_KEY_PATTERN, $noneKey) !== 1) {
            throw new InvalidArgumentException('A choice question ID and "none" key must be short identifiers.');
        }
        if ($noneDescription !== null && (trim($noneDescription) === '' || str_contains($noneDescription, "\n")
            || mb_strlen($noneDescription) > self::MAX_DESCRIPTION_LENGTH)) {
            throw new InvalidArgumentException('The "none" description of a choice must be one line of at most ' . self::MAX_DESCRIPTION_LENGTH . ' characters.');
        }
        if (($chatMessages === null) !== ($readChatAnswer === null)) {
            throw new InvalidArgumentException('A choice with its own chat prompt also needs its own answer reader, and the other way round.');
        }
        if ($chatMessages !== null) {
            self::checkMessages($chatMessages);
        }
        if ($floorMode === self::FLOOR_NONE && $chatMessages === null) {
            throw new InvalidArgumentException('Only a choice with its own chat prompt may skip the confidence floor.');
        }
        $this->contextJson = self::encodedContext($context);
        $this->options = self::checkedOptions($options, $maxOptions, $noneKey);
        if (!in_array($fallback, $this->ids(), true)) {
            throw new InvalidArgumentException("The fallback \"{$fallback}\" is not one of the options of the choice.");
        }
        if ($timeoutMs !== null && ($timeoutMs < $minTimeoutMs || $timeoutMs > self::MAX_TIMEOUT_MS)) {
            throw new InvalidArgumentException("A choice time limit must be from {$minTimeoutMs} to " . self::MAX_TIMEOUT_MS . ' ms.');
        }
        if ($confidenceFloor !== null && (!is_finite($confidenceFloor) || $confidenceFloor < 0.0 || $confidenceFloor > 1.0)) {
            throw new InvalidArgumentException('A choice confidence floor must be from 0 to 1.');
        }
    }

    /**
     * Returns every ID an answer may have, in order: the options, then NONE when it is allowed.
     *
     * @return list<string>
     */
    public function ids(): array
    {
        $ids = array_column($this->options, 'id');
        if ($this->allowNone) {
            $ids[] = self::NONE;
        }

        return $ids;
    }

    /**
     * Turns the context into the JSON text sent to the model, so a context that cannot be sent fails here.
     *
     * @param array<string, mixed> $context
     */
    private static function encodedContext(array $context): string
    {
        try {
            return json_encode(
                $context === [] ? new \stdClass() : $context,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
            );
        } catch (JsonException $error) {
            throw new InvalidArgumentException('The context of a choice cannot be sent as JSON: ' . $error->getMessage(), 0, $error);
        }
    }

    /**
     * Checks the caller's own chat prompt: a non-empty list of role and text pairs.
     *
     * @param array<mixed> $messages
     */
    private static function checkMessages(array $messages): void
    {
        if ($messages === [] || !array_is_list($messages)) {
            throw new InvalidArgumentException('A choice chat prompt needs at least one message.');
        }
        foreach ($messages as $message) {
            if (!is_array($message) || !in_array($message['role'] ?? null, ['system', 'user', 'assistant'], true)
                || !is_string($message['content'] ?? null)) {
                throw new InvalidArgumentException('Every message of a choice chat prompt needs a role and a text.');
            }
        }
    }

    /**
     * Checks the option list and returns it with trimmed texts.
     *
     * @param array<mixed> $options
     * @return list<array{id: string, description: string}>
     */
    private static function checkedOptions(array $options, int $maxOptions, string $noneKey): array
    {
        if ($options === [] || count($options) > $maxOptions) {
            throw new InvalidArgumentException('A choice needs 1 to ' . $maxOptions . ' options.');
        }
        $checked = [];
        foreach ($options as $option) {
            $id = is_array($option) && is_string($option['id'] ?? null) ? trim($option['id']) : '';
            $description = is_array($option) && is_string($option['description'] ?? null) ? trim($option['description']) : '';
            if ($id === '' || $description === '') {
                throw new InvalidArgumentException('Every option of a choice needs an "id" and a "description".');
            }
            // IDs are written into the log line, so a line break or other control character could forge one.
            if (preg_match('/\p{Cc}/u', $id) !== 0) {
                throw new InvalidArgumentException('An option ID of a choice must be valid text without control characters.');
            }
            // The reserved IDs would make "none of these" and a real option look the same in the result or on the wire.
            if ($id === self::NONE || $id === $noneKey || isset($checked[$id])) {
                throw new InvalidArgumentException("The option ID \"{$id}\" is reserved or used twice.");
            }
            if (mb_strlen($description) > self::MAX_DESCRIPTION_LENGTH || str_contains($description, "\n")) {
                throw new InvalidArgumentException("The description of option \"{$id}\" must be one line of at most " . self::MAX_DESCRIPTION_LENGTH . ' characters.');
            }
            $checked[$id] = ['id' => $id, 'description' => $description];
        }

        return array_values($checked);
    }
}
