<?php

/**
 * Asks a decision connector which shortlisted World Knowledge topic a player's line is about.
 *
 * Built-in whole-word matching always runs first. When an eligible player dialogue line names no
 * topic, asks an explicit lore question, and shares a content word with at least one catalog
 * topic, a closed shortlist (at most 12 options) is sent via ChoiceQuestion to a configured
 * decision connector (refusing chat connectors). The line is the only game text sent, no
 * payloads or provider errors are logged, and any refusal, failure or unoffered ID keeps the
 * native topic order.
 */
declare(strict_types=1);

namespace Synth\Managers\WorldKnowledgeManager;

use Closure;
use Synth\Core\DbManager\Connectors\LLMConnector;
use Synth\Core\Doctrine\EntityManagerFactory;
use Synth\Drivers\Llm\Drivers\JevDecisionsDriver;
use Synth\Lib\Logger;
use Synth\Managers\DecisionManager\ChoiceQuestion;
use Synth\Managers\DecisionManager\ChoiceResult;
use Synth\Managers\DecisionManager\DecisionRoute;
use Synth\Managers\DecisionManager\TypedChoice;
use Throwable;

require_once dirname(__DIR__, 2) . '/core/dbmanager/EntityManagerFactory.php';
require_once dirname(__DIR__, 2) . '/core/dbmanager/SharedApiKeyStore.php';

final class WorldKnowledgeTopicRouter
{
    // A longer line is never routed rather than cut.
    public const MAX_LINE_BYTES = 1024;
    // A longer answer cannot be a canonical topic or alias.
    private const MAX_TOPIC_BYTES = 256;
    // Dialogue turns use DEFAULT_TIMEOUT_MS; direct callers are clamped to MIN..MAX.
    public const MIN_TIMEOUT_MS = 250;
    public const MAX_TIMEOUT_MS = 3000;
    public const DEFAULT_TIMEOUT_MS = 2500;

    // Structured routing outcomes.
    public const OUTCOME_SKIPPED = 'skipped';
    public const OUTCOME_SHORTLIST_EMPTY = 'shortlist_empty';
    public const OUTCOME_DISABLED = 'disabled';
    public const OUTCOME_MATCHED = 'matched';
    public const OUTCOME_NONE = 'none';
    public const OUTCOME_FAILED = 'failed';

    /** Request types eligible for optional topic routing (player dialogue only). */
    private const ELIGIBLE_REQUEST_TYPES = [
        'conversation',
        'talk',
        'dialogue',
        'input_text',
        'input_audio',
        'inputtext',
        'inputtext_s',
        'ginputtext',
        'ginputtext_s',
    ];

    /** Flags on a turn context that always fail routing closed. */
    private const FAIL_CLOSED_FLAGS = [
        'is_private_reading',
        'private_reading',
        'reading',
        'is_companion_order',
        'companion_order',
        'is_sale',
        'sale',
        'barter',
        'trade',
        'is_book',
        'book',
        'is_rechat',
        'rechat',
        'speaker_is_npc',
        'unresolved_listener',
    ];

    private readonly int $timeoutMs;

    /**
     * @param Closure(ChoiceQuestion): ChoiceResult $choose
     */
    public function __construct(private readonly Closure $choose, int $timeoutMs = self::DEFAULT_TIMEOUT_MS)
    {
        $this->timeoutMs = max(self::MIN_TIMEOUT_MS, min(self::MAX_TIMEOUT_MS, $timeoutMs));
    }

    /**
     * Returns a lazy router for one saved decision connector.
     *
     * Nothing is read until an eligible unmatched lore line produces a shortlist.
     * A missing connector, a chat connector, or Decisions switched off fails closed
     * with zero provider calls and zero payload logging.
     */
    public static function forConnector(int $connectorId, int $timeoutMs = self::DEFAULT_TIMEOUT_MS): self
    {
        return new self(static function (ChoiceQuestion $question) use ($connectorId): ChoiceResult {
            $enabled = DecisionRoute::enabled();
            if (!$enabled) {
                return (new TypedChoice(enabled: false, recorder: null, connectorId: $connectorId))->choose($question);
            }
            $connector = JevDecisionsDriver::connector($connectorId);
            if ($connector === null) {
                return (new TypedChoice(enabled: true, recorder: null, connectorId: $connectorId))->choose($question);
            }
            $decide = static fn (ChoiceQuestion $choice, int $limitMs): array => JevDecisionsDriver::post(
                JevDecisionsDriver::requestBody($choice, $connector['model']),
                $connector['key'],
                $limitMs
            );

            return (new TypedChoice(
                enabled: true,
                decide: $decide,
                recorder: null,
                model: $connector['model'],
                connectorId: $connectorId
            ))->choose($question);
        }, $timeoutMs);
    }

    /**
     * True only when a saved connector row is a supported decision connector (never a chat connector).
     *
     * @param array<string, mixed> $row
     */
    public static function isDecisionConnectorRow(array $row): bool
    {
        return JevDecisionsDriver::supportsSavedRow($row);
    }

    /**
     * Resolves the usable decision connector ID for topic routing, or null when none may be asked.
     *
     * When a role-specific connector ID is explicitly configured, it must be a decision connector:
     * a saved chat connector is refused and never substituted. When the role setting is unset,
     * the global dedicated decision connector is inherited if it is a valid decision connector.
     */
    public static function resolveDecisionConnectorId(
        mixed $configuredRoleId,
        mixed $globalDecisionId = null,
        ?object $db = null,
        bool $decisionsEnabled = true
    ): ?int {
        if (!$decisionsEnabled) {
            return null;
        }
        $roleId = self::positiveInt($configuredRoleId);
        if ($roleId !== null) {
            $row = self::fetchConnectorRow($roleId, $db);

            return is_array($row) && self::isDecisionConnectorRow($row) ? $roleId : null;
        }
        $decisionId = self::positiveInt($globalDecisionId);
        if ($decisionId === null) {
            return null;
        }
        $row = self::fetchConnectorRow($decisionId, $db);

        return is_array($row) && self::isDecisionConnectorRow($row) ? $decisionId : null;
    }

    /**
     * Returns whether a turn context is eligible for optional topic routing.
     *
     * Fails closed on private readings, companion orders, sales/barter, books, Rechat,
     * NPC speakers, unresolved listeners, and non-player dialogue request types.
     *
     * @param array<string, mixed> $turnContext
     */
    public static function isEligibleTurn(array $turnContext): bool
    {
        if (array_key_exists('eligible', $turnContext) && $turnContext['eligible'] !== true) {
            return false;
        }
        foreach (self::FAIL_CLOSED_FLAGS as $flag) {
            if (!empty($turnContext[$flag])) {
                return false;
            }
        }
        if (array_key_exists('listener_resolved', $turnContext) && $turnContext['listener_resolved'] !== true) {
            return false;
        }
        if (array_key_exists('speaker_is_player', $turnContext) && $turnContext['speaker_is_player'] !== true) {
            return false;
        }
        if (array_key_exists('speaker_type', $turnContext)) {
            $speakerType = strtolower(trim(strval($turnContext['speaker_type'] ?? '')));
            if ($speakerType !== 'player') {
                return false;
            }
        }
        if (array_key_exists('request_type', $turnContext)) {
            $requestType = strtolower(trim(strval($turnContext['request_type'] ?? '')));
            if (!in_array($requestType, self::ELIGIBLE_REQUEST_TYPES, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Orders candidate topics as WorldKnowledgeRules::rankTopics() does, placing the routed topic
     * first when an eligible unmatched lore question resolves to one shortlisted topic.
     *
     * @param list<array{topic: string, aliases?: string, retrieval_phrases?: string}> $index
     * @param list<string> $alwaysTopics
     * @return list<string>
     */
    public function rankTopics(array $index, ?string $locationName, ?string $playerText, array $alwaysTopics = []): array
    {
        $native = WorldKnowledgeRules::rankTopics($index, $locationName, $playerText, $alwaysTopics);
        $routed = $this->routedTopic($index, $playerText);

        return $routed === null ? $native : WorldKnowledgeRules::orderTopics([$routed], $native);
    }

    /**
     * Returns the routed shortlisted topic for an eligible unmatched lore line, or null otherwise.
     *
     * @param list<array{topic: string, aliases?: string, retrieval_phrases?: string}> $index
     * @param array<string, mixed> $turnContext
     */
    public function routedTopic(array $index, ?string $playerText, bool $eligible = true, array $turnContext = []): ?string
    {
        if ($playerText === null) {
            return null;
        }

        return $this->routeWithOutcome($index, $playerText, [], $eligible, $turnContext)['topic'];
    }

    /**
     * Routes one line and returns the resolved canonical topic or null.
     *
     * @param list<array{topic: string, aliases?: string, retrieval_phrases?: string}> $index
     * @param array<string, mixed> $turnContext
     */
    public function route(array $index, string $line, bool $eligible = true, array $turnContext = []): ?string
    {
        return $this->routeWithOutcome($index, $line, [], $eligible, $turnContext)['topic'];
    }

    /**
     * Routes one line and returns a structured outcome without exposing payloads or provider bodies.
     *
     * @param list<array{topic: string, aliases?: string, retrieval_phrases?: string}> $index
     * @param list<string> $lineTopics Topics already named in the line by built-in matching.
     * @param array<string, mixed> $turnContext
     * @return array{topic: ?string, outcome: string, reason: ?string, shortlist_count: int}
     */
    public function routeWithOutcome(
        array $index,
        ?string $playerText,
        array $lineTopics = [],
        bool $eligible = true,
        array $turnContext = []
    ): array {
        if (!$eligible || !self::isEligibleTurn($turnContext)) {
            return self::outcome(null, self::OUTCOME_SKIPPED, 'ineligible', 0);
        }
        if ($lineTopics !== []) {
            return self::outcome(null, self::OUTCOME_SKIPPED, 'named_topic', 0);
        }
        if ($playerText === null) {
            return self::outcome(null, self::OUTCOME_SKIPPED, 'empty_line', 0);
        }
        $line = trim($playerText);
        if ($line === '' || !mb_check_encoding($line, 'UTF-8') || preg_match('/[\p{L}\p{N}]/u', $line) !== 1) {
            return self::outcome(null, self::OUTCOME_SKIPPED, 'invalid_line', 0);
        }
        if (strlen($line) > self::MAX_LINE_BYTES) {
            return self::outcome(null, self::OUTCOME_SKIPPED, 'line_too_long', 0);
        }
        if (WorldKnowledgeRules::topicGroups($index, null, $line)['line'] !== []) {
            return self::outcome(null, self::OUTCOME_SKIPPED, 'named_topic', 0);
        }
        if (!WorldKnowledgeRules::asksForLore($line)) {
            return self::outcome(null, self::OUTCOME_SKIPPED, 'not_lore_query', 0);
        }

        $options = array_values(array_filter(
            WorldKnowledgeRules::decisionShortlist($index, $line),
            static fn (array $option): bool => $option['id'] !== ChoiceQuestion::NONE
        ));
        if ($options === []) {
            return self::outcome(null, self::OUTCOME_SHORTLIST_EMPTY, 'shortlist_empty', 0);
        }
        $offered = array_column($options, 'id');
        $shortlistCount = count($options);

        try {
            $result = ($this->choose)(new ChoiceQuestion(
                purpose: 'worldknowledge.topic',
                instruction: 'Choose the one listed lore topic the line is about. Choose none unless one option is clearly that topic.',
                context: ['line' => $line],
                options: $options,
                fallback: ChoiceQuestion::NONE,
                allowNone: true,
                timeoutMs: $this->timeoutMs,
                meta: ['purpose' => 'worldknowledge_topic_route', 'omit_payload_logs' => true],
            ));
        } catch (\SYNTHProtocolCancelled $cancelled) {
            throw $cancelled;
        } catch (Throwable) {
            Logger::log(Logger::INFO, 'WorldKnowledgeTopicRouter', 'Routing failed. Using the native topics.');

            return self::outcome(null, self::OUTCOME_FAILED, 'exception', $shortlistCount);
        }

        if (!$result instanceof ChoiceResult) {
            return self::outcome(null, self::OUTCOME_FAILED, 'invalid_result', $shortlistCount);
        }
        if (!$result->isFromModel()) {
            $outcome = match ($result->reason) {
                ChoiceResult::REASON_DISABLED, ChoiceResult::REASON_NO_CONNECTOR => self::OUTCOME_DISABLED,
                ChoiceResult::REASON_LOW_CONFIDENCE => self::OUTCOME_NONE,
                default => self::OUTCOME_FAILED,
            };

            return self::outcome(null, $outcome, $result->reason ?? 'fallback', $shortlistCount);
        }
        if ($result->chosen === ChoiceQuestion::NONE) {
            return self::outcome(null, self::OUTCOME_NONE, 'none', $shortlistCount);
        }
        if (!in_array($result->chosen, $offered, true)) {
            return self::outcome(null, self::OUTCOME_FAILED, 'outside_shortlist', $shortlistCount);
        }

        $resolved = self::resolve($index, $result->chosen);
        if ($resolved === null) {
            return self::outcome(null, self::OUTCOME_FAILED, 'unresolved', $shortlistCount);
        }

        return self::outcome($resolved, self::OUTCOME_MATCHED, null, $shortlistCount);
    }

    /**
     * Resolves a name to an exact canonical topic ID, else the sole topic with that exact normalized name.
     *
     * Ambiguous names and partial matches are refused.
     *
     * @param list<array{topic: string, aliases?: string, retrieval_phrases?: string}> $index
     */
    public static function resolve(array $index, string $name): ?string
    {
        if ($name === '' || strlen($name) > self::MAX_TOPIC_BYTES || !mb_check_encoding($name, 'UTF-8')
            || preg_match('/[\p{C}\p{Zl}\p{Zp}]/u', $name) !== 0) {
            return null;
        }
        foreach ($index as $entry) {
            if ($entry['topic'] === $name && WorldKnowledgeValues::canonicalTopic($name) === $name) {
                return $name;
            }
        }
        $topics = WorldKnowledgeRules::topicsNamed($index, $name);

        return count($topics) === 1 ? $topics[0] : null;
    }

    /** @return array{topic: ?string, outcome: string, reason: ?string, shortlist_count: int} */
    private static function outcome(?string $topic, string $outcome, ?string $reason, int $shortlistCount): array
    {
        return [
            'topic' => $topic,
            'outcome' => $outcome,
            'reason' => $reason,
            'shortlist_count' => $shortlistCount,
        ];
    }

    private static function positiveInt(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 && $value <= 2147483647 ? $value : null;
        }
        if (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed === '' || preg_match('/^[1-9][0-9]{0,9}$/', $trimmed) !== 1) {
                return null;
            }
            $parsed = (int) $trimmed;

            return $parsed > 0 && $parsed <= 2147483647 ? $parsed : null;
        }

        return null;
    }

    /** @return array<string, mixed>|null */
    private static function fetchConnectorRow(int $connectorId, ?object $db): ?array
    {
        if ($db !== null) {
            try {
                if ($db instanceof \sql) {
                    $row = EntityManagerFactory::forSharedSession($db)
                        ->getConnection()
                        ->fetchAssociative('SELECT * FROM public.core_llm_connector WHERE id = ? LIMIT 1', [$connectorId]);

                    return is_array($row) ? $row : null;
                }
                if (method_exists($db, 'fetchOne')) {
                    $row = $db->fetchOne('SELECT * FROM public.core_llm_connector WHERE id = ' . $connectorId . ' LIMIT 1');

                    return is_array($row) ? $row : null;
                }
            } catch (\SYNTHProtocolCancelled $cancelled) {
                throw $cancelled;
            } catch (Throwable) {
                return null;
            }
        }
        try {
            $row = (new LLMConnector())->getById($connectorId);

            return is_array($row) ? $row : null;
        } catch (\SYNTHProtocolCancelled $cancelled) {
            throw $cancelled;
        } catch (Throwable) {
            return null;
        }
    }
}
