<?php

declare(strict_types=1);

namespace Synth\Managers\WorldKnowledgeManager;

use Closure;
use Synth\Core\DbManager\Dao\WorldKnowledgeHistoryDao;
use Synth\Managers\DialogueManager\TurnContext;

/**
 * World Knowledge for a legacy dialogue turn: uses the lightweight search index, deterministic
 * whole-word matching (no single-word suppression or 1-topic cap), optional closed-shortlist
 * decision-connector topic routing on eligible unmatched lore questions, opt-in exact forced
 * location/race, current-location candidate, targeted full-row fetch, and bounded
 * <world_knowledge> prompt rendering via WorldKnowledgeRules::boundArticles().
 */
final class TurnWorldKnowledge
{
    /** @var (Closure(int, int): WorldKnowledgeTopicRouter)|null Optional factory override for tests. */
    private static ?Closure $routerFor = null;

    /**
     * Installs or clears a test router factory override.
     *
     * @param (Closure(int, int): WorldKnowledgeTopicRouter)|null $routerFor
     */
    public static function setRouterFactory(?Closure $routerFor): void
    {
        self::$routerFor = $routerFor;
    }

    public static function run(TurnContext $turn): void
    {
        $minimeEnabled = function_exists('isMinimeT5Enabled') ? isMinimeT5Enabled() : false;
        $worldknowledgeCustomEnabled = self::settingEnabled(\Synth\Bootstrap::config('WORLDKNOWLEDGE_CUSTOM') ?? false);
        $worldknowledgeInfiniumEnabled = self::settingEnabled(\Synth\Bootstrap::config('WORLDKNOWLEDGE_INFINIUM') ?? false);

        error_log('[WORLDKNOWLEDGE CHECK] MINIME_T5(auto)=' . ($minimeEnabled ? 'Y' : 'N')
            . ' | WORLDKNOWLEDGE_CUSTOM=' . var_export(\Synth\Bootstrap::config('WORLDKNOWLEDGE_CUSTOM') ?? null, true)
            . ' (enabled=' . ($worldknowledgeCustomEnabled ? 'Y' : 'N') . ')'
            . ' | WORLDKNOWLEDGE_INFINIUM=' . var_export(\Synth\Bootstrap::config('WORLDKNOWLEDGE_INFINIUM') ?? null, true)
            . ' (enabled=' . ($worldknowledgeInfiniumEnabled ? 'Y' : 'N') . ')');

        if ($worldknowledgeInfiniumEnabled) {
            if (class_exists('Logger')) {
                \Logger::phaseStart('worldknowledge_processor', [
                    'npc' => \Synth\Bootstrap::config('SYNTH_NAME') ?? '',
                ]);
            }
            self::retrieve($turn);
            if (class_exists('Logger')) {
                \Logger::phaseEnd('worldknowledge_processor', [
                    'npc' => \Synth\Bootstrap::config('SYNTH_NAME') ?? '',
                    'hint_chars' => strlen((string) (\Synth\Bootstrap::config('WORLDKNOWLEDGE_HINT') ?? '')),
                ], 'info');
            }
        }
    }

    /** A World Knowledge setting as a boolean; the string "false" a form stores is off. */
    public static function settingEnabled($value): bool
    {
        if ($value === null) {
            return false;
        }
        if ($value === false || $value === 'false' || $value === '0' || $value === 0) {
            return false;
        }
        if ($value === true || $value === 'true' || $value === '1' || $value === 1) {
            return true;
        }

        return (bool) $value;
    }

    /** A forced context setting is on unless it is null, false, 0, "0", "false", "off" or "no". */
    public static function enabled(mixed $value): bool
    {
        return !in_array($value, [null, false, 0, '0', 'false', 'off', 'no'], true);
    }

    private static function retrieve(TurnContext $turn): void
    {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'WorldKnowledgeValues.php';
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'WorldKnowledgeRules.php';
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'WorldKnowledgeTopicRouter.php';
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'Native/worldknowledge_retrieval.php';
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'Native/worldknowledge_runtime.php';
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'Native/worldknowledge_forced_context.php';
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'Native/worldknowledge_vocabulary.php';
        require_once dirname(__DIR__, 2) . '/managers/MessageHandler/Native/eventlog_helper.php';

        $gameRequest = $turn->gameRequest;
        \Synth\Bootstrap::set('WORLDKNOWLEDGE_HINT', '');
        \Synth\Bootstrap::set('WORLDKNOWLEDGE_INJECTED_TOPICS', []);
        \Synth\Bootstrap::set('WORLDKNOWLEDGE_FORCED_SIGNALS', []);
        $worldKnowledgeStarted = hrtime(true);

        $db = \Synth\Bootstrap::db() ?? null;
        $requestType = strval($gameRequest[0] ?? '');
        $effectiveSettings = synthWorldKnowledgeEffectiveSettings();
        $settings = $effectiveSettings['values'];
        $enabled = boolval($settings['enabled']);
        $eligible = \SynthWorldKnowledgeRetriever::isEligibleRequest($requestType);

        $event = \Synth\Bootstrap::requestEvent()['json'] ?? [];
        if ($requestType === 'rechat' && ($event['protocol_version'] ?? 1) === 2) {
            $lastChat = self::nativeDialogueRows($db, $event, true, 1)[0] ?? null;
            $inputText = trim(strval($lastChat['data'] ?? ''));
        } elseif ($requestType === 'rechat' && $db && method_exists($db, 'fetchOne')) {
            $inputText = trim(strval(\Synth\Core\DbManager\Dao\ContextEventDao::current($db)->latestChatData() ?? ''));
        } else {
            $inputText = trim(strval($gameRequest[3] ?? ''));
        }
        $inputText = self::sanitizeInputText($inputText);
        $utterance = \SynthWorldKnowledgeRetriever::stripSpeakerLabel($inputText);

        $trace = [
            'algorithm_version' => \SynthWorldKnowledgeRetriever::VERSION,
            'status' => !$enabled ? 'disabled' : (!$eligible ? 'ineligible' : 'no_match'),
            'request_type' => $requestType,
            'npc_name' => strval(\Synth\Bootstrap::config('SYNTH_NAME') ?? ''),
            'input_text' => $inputText,
            'normalized_input' => \SynthWorldKnowledgeRetriever::normalize($utterance),
            'current_topic' => '',
            'catalog_id' => '',
            'catalog_version' => '',
            'catalog_checksum' => '',
            'grounded_matches' => [],
            'rejected_candidates' => [],
            'tag_decisions' => [],
            'context_tags' => [],
            'fallback' => ['eligible' => false, 'attempted' => false, 'outcome' => WorldKnowledgeTopicRouter::OUTCOME_SKIPPED],
            'context_fallback' => ['eligible' => false, 'attempted' => false, 'used' => false],
            'forced_signals' => [],
            'access_decisions' => [],
            'selected_articles' => [],
            'settings' => $effectiveSettings,
            'prompt_hash' => '',
            'retrieval_elapsed_ms' => 0.0,
            'elapsed_ms' => 0.0,
        ];

        if (!$db || !$enabled || !$eligible) {
            if ($db) {
                $trace['elapsed_ms'] = round((hrtime(true) - $worldKnowledgeStarted) / 1_000_000, 3);
                synthWorldKnowledgeRecordAudit($db, $trace);
            }

            return;
        }

        // Lightweight search index only (no article bodies loaded across the full catalog).
        $index = synthWorldKnowledgeFetchSearchIndex($db);
        if ($index === []) {
            $trace['status'] = 'unavailable';
            $trace['elapsed_ms'] = round((hrtime(true) - $worldKnowledgeStarted) / 1_000_000, 3);
            synthWorldKnowledgeRecordAudit($db, $trace);

            return;
        }

        $hasVocabulary = false;
        foreach ($index as $entry) {
            if ($entry['canonical_topic'] === 'wasteland_vocabulary') {
                $hasVocabulary = true;
            }
            if ($trace['catalog_version'] === '' && $entry['source_kind'] === 'factory' && $entry['catalog_version'] !== '') {
                $trace['catalog_id'] = $entry['catalog_id'];
                $trace['catalog_version'] = $entry['catalog_version'];
                if (method_exists($db, 'fetchOne')) {
                    $trace['catalog_checksum'] = strval(
                        \Synth\Core\DbManager\Dao\WorldknowledgeCatalogDao::current($db)
                            ->checksum($trace['catalog_id'], $trace['catalog_version']) ?? ''
                    );
                }
            }
        }

        $resultLimit = intval($settings['result_limit']);
        [$locationName, $worldspaceName] = self::currentLocationNames();

        $retrievalStarted = hrtime(true);
        $groups = WorldKnowledgeRules::topicGroups($index, $locationName, $utterance);
        $lineTopics = $groups['line'];
        $locationTopics = $groups['location'];

        // Preserve Dialectic's current-topic signal when resolved exactly through the catalog.
        $currentTopic = '';
        if (method_exists($db, 'fetchOne')) {
            try {
                $currentTopic = trim(strval(\Synth\Managers\ConfigManager\ConfigManager::shared()->get('conf', 'current_worldknowledge_topic') ?? ''));
            } catch (\Throwable) {
                $currentTopic = '';
            }
        }
        $trace['current_topic'] = $currentTopic;
        if ($currentTopic !== '' && $lineTopics === []) {
            $suggestions = array_values(array_filter(array_map('trim', preg_split('/[,;|]+/', $currentTopic) ?: [])));
            foreach ($suggestions as $suggestion) {
                $resolvedCurrent = WorldKnowledgeTopicRouter::resolve($index, $suggestion);
                if ($resolvedCurrent !== null && !in_array($resolvedCurrent, $lineTopics, true)) {
                    $lineTopics[] = $resolvedCurrent;
                }
            }
        }

        // Short referential follow-up carry-over only when line names no topic and is not an explicit lore query.
        $trace['context_fallback']['eligible'] = $lineTopics === []
            && !WorldKnowledgeRules::asksForLore($utterance)
            && \SynthWorldKnowledgeRetriever::shouldUsePreviousExchange($utterance);
        if ($trace['context_fallback']['eligible']) {
            $previousExchange = self::previousExchangeText($db, $utterance);
            if ($previousExchange !== '') {
                $trace['context_fallback']['attempted'] = true;
                $previousLine = WorldKnowledgeRules::topicGroups($index, null, $previousExchange)['line'];
                if ($previousLine !== []) {
                    $lineTopics = array_slice($previousLine, 0, 1);
                    $trace['context_fallback']['used'] = true;
                }
            }
        }

        // Optional closed-shortlist decision-connector topic routing on eligible unmatched lore lines.
        $turnContext = self::routingTurnContext($requestType, $event);
        $routeEligible = WorldKnowledgeTopicRouter::isEligibleTurn($turnContext);
        $asksForLore = WorldKnowledgeRules::asksForLore($utterance);
        $trace['fallback']['eligible'] = $lineTopics === [] && $routeEligible && $asksForLore;
        $routedTopic = null;
        if ($trace['fallback']['eligible']) {
            $decisionsEnabled = self::enabled(\Synth\Bootstrap::config('DECISIONS_ENABLED') ?? true);
            $connectorId = WorldKnowledgeTopicRouter::resolveDecisionConnectorId(
                \Synth\Bootstrap::config('CORE_CONNECTOR_WORLDKNOWLEDGE_CUSTOM'),
                \Synth\Bootstrap::config('CORE_CONNECTOR_DECISION'),
                $db,
                $decisionsEnabled
            );
            if ($connectorId === null) {
                $trace['fallback']['outcome'] = WorldKnowledgeTopicRouter::OUTCOME_DISABLED;
                $trace['fallback']['reason'] = $decisionsEnabled ? 'no_connector' : 'disabled';
            } else {
                $trace['fallback']['attempted'] = true;
                $router = (self::$routerFor ?? WorldKnowledgeTopicRouter::forConnector(...))(
                    $connectorId,
                    WorldKnowledgeTopicRouter::DEFAULT_TIMEOUT_MS
                );
                $route = $router->routeWithOutcome($index, $utterance, $lineTopics, true, $turnContext);
                $trace['fallback']['outcome'] = $route['outcome'];
                $trace['fallback']['reason'] = $route['reason'];
                $trace['fallback']['shortlist_count'] = $route['shortlist_count'];
                if ($route['topic'] !== null) {
                    $routedTopic = $route['topic'];
                    $lineTopics = [$routedTopic];
                }
            }
        }

        // Opt-in forced location/worldspace and speaking-NPC race via exact catalog match only.
        $forceLocation = self::optInForcedSetting('WORLDKNOWLEDGE_FORCE_LOCATION', 'LOCATION_WORLDKNOWLEDGE');
        $forceRace = self::optInForcedSetting('WORLDKNOWLEDGE_FORCE_RACE', 'RACE_WORLDKNOWLEDGE');
        $currentNpc = \Synth\Bootstrap::config('SYNTH_CORE_CURRENT_NPC_DATA');
        $npcRace = is_array($currentNpc) ? strval($currentNpc['race'] ?? '') : '';
        $forcedEntries = synthWorldKnowledgeForcedTopics($index, [
            'force_location' => $forceLocation,
            'force_race' => $forceRace,
            'location_name' => $locationName,
            'worldspace_name' => $worldspaceName,
            'npc_race' => $npcRace,
        ]);
        $forcedByTopic = [];
        foreach ($forcedEntries as $entry) {
            $forcedByTopic[$entry['topic']] = $entry['source'];
        }
        $forcedTopics = array_keys($forcedByTopic);

        $topics = WorldKnowledgeRules::orderTopics($lineTopics, $forcedTopics, $locationTopics);
        $trace['retrieval_elapsed_ms'] = round((hrtime(true) - $retrievalStarted) / 1_000_000, 3);

        $lineSet = array_flip($lineTopics);
        foreach ($topics as $rank => $topic) {
            $origin = match (true) {
                $routedTopic !== null && $topic === $routedTopic => 'routed',
                isset($lineSet[$topic]) => $trace['context_fallback']['used'] ? 'previous_exchange' : 'named',
                isset($forcedByTopic[$topic]) => 'forced_' . $forcedByTopic[$topic],
                default => 'location',
            };
            $trace['grounded_matches'][] = ['topic' => $topic, 'source' => $origin, 'rank' => $rank];
        }

        // Targeted full-row fetch ONLY for matched/forced/location candidates (+ wasteland_vocabulary if present).
        $fetchTopics = $topics;
        if ($hasVocabulary && !in_array('wasteland_vocabulary', $fetchTopics, true)) {
            $fetchTopics[] = 'wasteland_vocabulary';
        }
        $rowsByTopic = $fetchTopics === [] ? [] : synthWorldKnowledgeFetchArticlesByTopics($db, $fetchTopics);

        $knowledgeTags = synthWorldKnowledgeKnowledgeTags();
        $trace['context_tags'] = $knowledgeTags;

        $entries = [];
        foreach ($topics as $topic) {
            $row = $rowsByTopic[$topic] ?? null;
            if (!is_array($row) || synthWorldKnowledgeTopicWasInjected(strval($row['topic'] ?? $topic))) {
                continue;
            }
            $origin = isset($forcedByTopic[$topic]) ? $forcedByTopic[$topic] : 'conversation';
            $decision = synthWorldKnowledgeAccessDecision($row, $knowledgeTags);
            $decision['source'] = $origin;
            $trace['access_decisions'][] = $decision;
            synthWorldKnowledgeMarkTopicInjected(strval($row['topic'] ?? $topic));
            if (isset($forcedByTopic[$topic])) {
                $signal = [
                    'source' => $forcedByTopic[$topic],
                    'topic' => strval($decision['topic'] ?? $topic),
                    'level' => $decision['level'],
                    'reason' => $decision['reason'],
                ];
                \Synth\Bootstrap::append('WORLDKNOWLEDGE_FORCED_SIGNALS', $signal);
            }
            if ($decision['level'] !== 'denied') {
                $entries[] = ['row' => $row, 'decision' => $decision, 'source' => $origin];
                $trace['selected_articles'][] = [
                    'topic' => strval($decision['topic'] ?? $topic),
                    'level' => $decision['level'],
                    'source_kind' => $row['source_kind'] ?? '',
                    'catalog_id' => $row['catalog_id'] ?? null,
                    'catalog_version' => $row['catalog_version'] ?? null,
                ];
            }
        }

        $trace['vocabulary_context'] = ['included' => false];
        if ($hasVocabulary && isset($rowsByTopic['wasteland_vocabulary']) && !synthWorldKnowledgeTopicWasInjected('wasteland_vocabulary')) {
            $vocabularyContext = synthWorldKnowledgeVocabularyContext([$rowsByTopic['wasteland_vocabulary']], $knowledgeTags);
            if ($vocabularyContext !== null) {
                $vocabularyRow = $vocabularyContext['row'];
                $vocabularyDecision = $vocabularyContext['decision'];
                synthWorldKnowledgeMarkTopicInjected(strval($vocabularyRow['topic'] ?? 'wasteland_vocabulary'));
                $trace['vocabulary_context'] = [
                    'included' => true,
                    'topic' => 'wasteland_vocabulary',
                    'level' => 'basic',
                    'source_kind' => $vocabularyRow['source_kind'] ?? '',
                ];
                $trace['access_decisions'][] = $vocabularyDecision;
                $trace['selected_articles'][] = [
                    'topic' => 'wasteland_vocabulary',
                    'level' => 'basic',
                    'source_kind' => $vocabularyRow['source_kind'] ?? '',
                    'catalog_id' => $vocabularyRow['catalog_id'] ?? null,
                    'catalog_version' => $vocabularyRow['catalog_version'] ?? null,
                ];
                $entries[] = ['row' => $vocabularyRow, 'decision' => $vocabularyDecision, 'source' => 'vocabulary'];
            }
        }

        $trace['forced_signals'] = array_values(\Synth\Bootstrap::config('WORLDKNOWLEDGE_FORCED_SIGNALS') ?? []);

        $boundDecisions = [];
        $status = $routedTopic !== null ? 'routed' : 'grounded';
        $block = synthWorldKnowledgeRenderXml($entries, $resultLimit, $status, $boundDecisions);

        if ($block !== '') {
            $trace['status'] = $status;
            \Synth\Bootstrap::set('WORLDKNOWLEDGE_HINT', $block);
            $trace['prompt_hash'] = hash('sha256', $block);
        } elseif ($trace['fallback']['attempted']) {
            $trace['status'] = $trace['fallback']['outcome'] === WorldKnowledgeTopicRouter::OUTCOME_FAILED
                ? 'fallback_failed'
                : 'fallback_unresolved';
        } else {
            $trace['status'] = 'no_match';
        }

        $trace['elapsed_ms'] = round((hrtime(true) - $worldKnowledgeStarted) / 1_000_000, 3);
        synthWorldKnowledgeRecordAudit($db, $trace);
    }

    /**
     * Resolves an opt-in forced setting for legacy turns (WORLDKNOWLEDGE_FORCE_* wins; legacy
     * LOCATION_WORLDKNOWLEDGE / RACE_WORLDKNOWLEDGE defaults false when unset).
     */
    private static function optInForcedSetting(string $primaryKey, string $legacyKey): bool
    {
        if (\Synth\Bootstrap::exists($primaryKey)) {
            return self::enabled(\Synth\Bootstrap::config($primaryKey));
        }
        if (\Synth\Bootstrap::exists($legacyKey)) {
            return self::enabled(\Synth\Bootstrap::config($legacyKey));
        }

        return false;
    }

    /**
     * Reads the current location and worldspace names for legacy turns.
     *
     * @return array{0: ?string, 1: ?string}
     */
    private static function currentLocationNames(): array
    {
        $known = static fn (mixed $value): ?string => is_string($value)
            && !in_array(strtolower(trim($value)), ['', 'unknown', 'unknown location', 'none', 'null'], true)
            ? trim($value)
            : null;
        $world = \Synth\Bootstrap::config('SYNTH_TURN_WORLD_STATE');
        if (is_array($world)) {
            $worldspace = $known($world['worldspace'] ?? null);
            $location = $known($world['location'] ?? null) ?? $worldspace;
            if ($location !== null || $worldspace !== null) {
                return [$location, $worldspace];
            }
        }
        $payload = function_exists('synthLatestWorldContextPayload') ? synthLatestWorldContextPayload() : null;
        $location = function_exists('synthWorldContextLocationFromPayload') ? $known(synthWorldContextLocationFromPayload($payload)) : null;
        if ($location === null && function_exists('DataLastKnownLocationHuman')) {
            $location = $known(DataLastKnownLocationHuman(false, false));
        }
        $worldspace = function_exists('synthWorldContextWorldspaceFromPayload') ? $known(synthWorldContextWorldspaceFromPayload($payload)) : null;

        return [$location ?? $worldspace, $worldspace];
    }

    /**
     * Builds the fail-closed routing eligibility context for a legacy dialogue turn.
     *
     * @param array<string, mixed> $event
     * @return array<string, mixed>
     */
    private static function routingTurnContext(string $requestType, array $event): array
    {
        $npcName = trim(strval(\Synth\Bootstrap::config('SYNTH_NAME') ?? ''));
        $context = [
            'request_type' => $requestType,
            'listener_resolved' => $npcName !== '',
        ];
        if (strtolower(trim($requestType)) === 'rechat') {
            $context['is_rechat'] = true;
        }
        $payload = is_array($event['payload'] ?? null) ? $event['payload'] : [];
        foreach ([
            'eligible',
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
            'speaker_is_player',
            'speaker_type',
            'unresolved_listener',
            'listener_resolved',
        ] as $key) {
            if (array_key_exists($key, $payload)) {
                $context[$key] = $payload[$key];
            } elseif (array_key_exists($key, $event)) {
                $context[$key] = $event[$key];
            }
        }

        return $context;
    }

    /** Saved dialogue for the owned responder, with bounded rows, bytes and query time. */
    private static function nativeDialogueRows($db, array $event, bool $chatOnly = false, int $limit = 6): array
    {
        if (empty(\Synth\Bootstrap::claimedRequest()) || ($event['protocol_version'] ?? null) !== 2
            || !is_object($db) || !method_exists($db, 'withNativeRequestLock')
            || !method_exists($db, 'escapeLiteral') || !method_exists($db, 'fetchOne')
            || !is_int($event['generation'] ?? null) || $event['generation'] < 1
            || !is_int($event['context_sequence'] ?? null) || $event['context_sequence'] < 1
            || !is_string($event['session_id'] ?? null) || !is_string($event['request_id'] ?? null)
            || !is_string($event['turn_id'] ?? null)
            || !in_array($event['runtime_variant'] ?? '', ['flat', 'vr'], true)) {
            return [];
        }
        require_once dirname(__DIR__, 2) . '/managers/MessageHandler/Native/synth_protocol_state.php';
        require_once dirname(__DIR__, 2) . '/managers/ListenerManager/Native/synth_ingress.php';
        $limit = max(1, min(6, $limit));
        try {
            return $db->withNativeRequestLock(static function ($connection, array $owner) use ($db, $event, $chatOnly, $limit): array {
                if ($owner !== $event) {
                    throw new \LogicException('worldknowledge_history_owner_changed');
                }
                $canonical = synth_protocol_canonical_json($event);
                if (!WorldKnowledgeHistoryDao::requestOwnsTurn($connection, $event, $canonical,
                    synth_protocol_owns_dialogue_turn($event))) {
                    return [];
                }
                $scope = synth_protocol_history_cte($db, $event,
                    playerPerspective: synth_protocol_quest_response_is_narrator($db, $event));
                $rows = [];
                foreach (WorldKnowledgeHistoryDao::nativeDialogue($connection, $scope, $chatOnly, $limit, $event['runtime_variant']) as $row) {
                    if (!is_string($row['data'] ?? null) || preg_match('//u', $row['data']) !== 1) {
                        continue;
                    }
                    $rows[] = ['type' => $row['type'], 'data' => mb_strcut($row['data'], 0, 4096, 'UTF-8')];
                }

                return $rows;
            }, 2000);
        } catch (\SYNTHProtocolCancelled $cancelled) {
            throw $cancelled;
        } catch (\Throwable) {
            return [];
        }
    }

    /** Remove transport-only labels while preserving bounded dialogue text. */
    private static function sanitizeInputText(string $input): string
    {
        $input = preg_replace('/\([^)]*Context location[^)]*\)/iu', ' ', $input) ?? $input;
        $input = preg_replace('/\((?:(?:talking|whispering|shouting)|speaking privately)\s+to\s+[^()]+\)/iu', ' ', $input) ?? $input;

        return trim(mb_strcut(preg_replace('/\s+/u', ' ', $input) ?? $input, 0, 16384, 'UTF-8'));
    }

    /** Return at most the immediately preceding two distinct dialogue lines. */
    private static function previousExchangeText($db, string $currentInput): string
    {
        $npcName = trim(strval(\Synth\Bootstrap::config('SYNTH_NAME') ?? ''));
        $event = \Synth\Bootstrap::requestEvent()['json'] ?? [];
        $native = ($event['protocol_version'] ?? 1) === 2;
        if (!$native && (!$db || $npcName === '' || !method_exists($db, 'fetchAll') || !method_exists($db, 'escape')
            || !function_exists('synthBuildNpcEventLogPeopleWhereClause'))) {
            return '';
        }
        try {
            if ($native) {
                $rows = self::nativeDialogueRows($db, $event);
            } else {
                $peopleWhere = synthBuildNpcEventLogPeopleWhereClause($db, $npcName);
                $rows = WorldKnowledgeHistoryDao::legacyDialogue($db, $peopleWhere);
            }
        } catch (\SYNTHProtocolCancelled $cancelled) {
            throw $cancelled;
        } catch (\Throwable) {
            return '';
        }
        $currentKey = \SynthWorldKnowledgeRetriever::normalize($currentInput);
        $seen = [];
        $parts = [];
        foreach ($rows as $row) {
            $text = self::sanitizeInputText(strval($row['data'] ?? ''));
            $key = \SynthWorldKnowledgeRetriever::normalize($text);
            if ($key === '' || $key === $currentKey || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $parts[] = $text;
            if (count($parts) >= 2) {
                break;
            }
        }

        return mb_strcut(implode("\n", array_reverse($parts)), 0, 4096, 'UTF-8');
    }
}
