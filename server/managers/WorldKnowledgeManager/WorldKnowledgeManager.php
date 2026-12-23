<?php

declare(strict_types=1);

namespace Synth\Managers\WorldKnowledgeManager;

use Closure;
use Synth\Core\DbManager\Dao\GeneralSettingsDao;
use Synth\Core\PlacedCharacter;
use Synth\Core\TurnRequest;

require_once dirname(__DIR__, 2) . '/core/entities/dialogue.php';
require_once dirname(__DIR__, 2) . '/core/dbmanager/dao/GeneralSettingsDao.php';
require_once dirname(__DIR__, 2) . '/lib/settings.php';
require_once dirname(__DIR__, 2) . '/managers/WorldKnowledgeManager/WorldKnowledgeValues.php';
require_once dirname(__DIR__, 2) . '/managers/WorldKnowledgeManager/WorldKnowledgeRules.php';
require_once dirname(__DIR__, 2) . '/managers/WorldKnowledgeManager/WorldKnowledgeTopicRouter.php';
require_once dirname(__DIR__, 2) . '/managers/WorldKnowledgeManager/Native/worldknowledge_retrieval.php';
require_once dirname(__DIR__, 2) . '/managers/WorldKnowledgeManager/Native/worldknowledge_runtime.php';
require_once dirname(__DIR__, 2) . '/managers/WorldKnowledgeManager/Native/worldknowledge_forced_context.php';
require_once dirname(__DIR__, 2) . '/managers/WorldKnowledgeManager/Native/worldknowledge_vocabulary.php';

/**
 * World Knowledge for one native conversation turn: lightweight catalog search index,
 * deterministic whole-word matching, optional closed-shortlist decision-connector routing on
 * eligible unmatched lore questions, opt-in exact forced location/race, current-location
 * candidate, targeted full-row fetch, access/tier evaluation (preserving PersonSubjects,
 * QuestStageUpdates, GameplayKnowledge, Fallout prewar and quest gates), and bounded
 * <world_knowledge> prompt rendering via WorldKnowledgeRules::boundArticles().
 */
final class WorldKnowledgeManager
{
    // Runtime names this feature reads, layered Global -> Profile -> NPC.
    private const SETTINGS = [
        'WORLDKNOWLEDGE_INFINIUM',
        'WORLDKNOWLEDGE_EXTRACTOR_FALLBACK',
        'WORLDKNOWLEDGE_CUSTOM',
        'WORLDKNOWLEDGE_AMOUNT',
        'WORLDKNOWLEDGE_RESULT_LIMIT',
        'WORLDKNOWLEDGE_FORCE_LOCATION',
        'WORLDKNOWLEDGE_FORCE_RACE',
        'RACE_WORLDKNOWLEDGE',
        'FACTION_WORLDKNOWLEDGE',
        'LOCATION_WORLDKNOWLEDGE',
        'WORLDKNOWLEDGE_EXTRACTOR_TIMEOUT_MS',
        'CORE_CONNECTOR_WORLDKNOWLEDGE_CUSTOM',
        'CORE_CONNECTOR_DECISION',
        'DECISIONS_ENABLED',
        'WORLDKNOWLEDGE',
        'SYNTH_NAME',
    ];

    /**
     * @param (Closure(int, int): WorldKnowledgeTopicRouter)|null $routerFor Optional factory override for tests.
     */
    public function __construct(
        private $db,
        private array $config,
        private GeneralSettingsDao $settings,
        private ?Closure $routerFor = null
    ) {
    }

    /**
     * Returns the bounded <world_knowledge> block (plus <gameplay_knowledge> when applicable)
     * for this turn, or '' when disabled, unavailable, or no article applies.
     *
     * @param list<array<string, mixed>> $history Already-read native conversation history.
     * @param array<string, mixed>|null $quest Locked quest reader view for participant access.
     */
    public function context(TurnRequest $request, PlacedCharacter $character, array $history, ?array $quest = null): string
    {
        $started = hrtime(true);
        $npc = $character->npc;
        $profile = $character->profile;
        $input = $request->text();
        $trace = [
            'request_id' => strval($request->event['request_id'] ?? ($request->context['request_id'] ?? '')),
            'routing_outcome' => 'not_attempted',
            'topics' => [],
            'algorithm_version' => \SynthWorldKnowledgeRetriever::VERSION,
            'status' => 'disabled',
            'request_type' => strval($request->event['type'] ?? 'conversation'),
            'npc_name' => strval($npc['npc_name'] ?? ''),
            'input_text' => $input,
            'normalized_input' => \SynthWorldKnowledgeRetriever::normalize($input),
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
            'settings' => [],
            'prompt_hash' => '',
            'retrieval_elapsed_ms' => 0.0,
            'elapsed_ms' => 0.0,
        ];

        try {
            $resolved = $this->inputs($npc, $profile);
            $inputs = $resolved['inputs'];
            $forceLocation = $resolved['force_location'];
            $forceRace = $resolved['force_race'];
            $trace['settings'] = $effective = \synthWorldKnowledgeEffectiveSettings($inputs, $npc, $profile);
            $values = $effective['values'];
            if (!$values['enabled']) {
                return $this->finish($trace, '', $started);
            }

            $payload = is_array($request->context['payload'] ?? null) ? $request->context['payload'] : [];
            $playthrough = strval($payload['playthrough_id'] ?? '');
            $gamets = intval($payload['world']['game_time_ticks'] ?? 0);
            $gameplay = GameplayKnowledge::enabled();
            if ($gameplay) {
                GameplayKnowledge::bind($this->db, $playthrough, $gamets);
            }
            QuestStageUpdates::bind($this->db, $playthrough, $gamets, $request->playerName());

            // Lightweight search index only (no article bodies loaded across the full catalog).
            $index = \synthWorldKnowledgeFetchSearchIndex($this->db);
            if ($index === []) {
                $trace['status'] = 'unavailable';

                return $this->finish($trace, '', $started);
            }
            $hasVocabulary = false;
            foreach ($index as $entry) {
                if ($entry['canonical_topic'] === 'wasteland_vocabulary') {
                    $hasVocabulary = true;
                }
                if ($trace['catalog_version'] === '' && $entry['source_kind'] === 'factory' && $entry['catalog_version'] !== '') {
                    $trace['catalog_id'] = $entry['catalog_id'];
                    $trace['catalog_version'] = $entry['catalog_version'];
                    $trace['catalog_checksum'] = strval(
                        \Synth\Core\DbManager\Dao\WorldknowledgeCatalogDao::current($this->db)
                            ->checksum($trace['catalog_id'], $trace['catalog_version'])
                    );
                }
            }

            $world = is_array($payload['world'] ?? null) ? $payload['world'] : [];
            [$locationName, $worldspaceName] = self::worldLocationNames($world);

            $retrievalStarted = hrtime(true);
            $groups = WorldKnowledgeRules::topicGroups($index, $locationName, $input);
            $lineTopics = $groups['line'];
            $locationTopics = $groups['location'];

            // Short referential follow-up carry-over only when line names no topic and is not an explicit lore query.
            $trace['context_fallback']['eligible'] = $lineTopics === []
                && !WorldKnowledgeRules::asksForLore($input)
                && \SynthWorldKnowledgeRetriever::shouldUsePreviousExchange($input);
            if ($trace['context_fallback']['eligible']) {
                $previous = self::previousExchange($history, $input);
                if ($previous !== '') {
                    $trace['context_fallback']['attempted'] = true;
                    $previousLine = WorldKnowledgeRules::topicGroups($index, null, $previous)['line'];
                    if ($previousLine !== []) {
                        $lineTopics = array_slice($previousLine, 0, 1);
                        $trace['context_fallback']['used'] = true;
                    }
                }
            }

            // Optional closed-shortlist topic routing on eligible unmatched explicit lore questions.
            $turnContext = self::routingTurnContext($request, $character);
            $routeEligible = WorldKnowledgeTopicRouter::isEligibleTurn($turnContext);
            $asksForLore = WorldKnowledgeRules::asksForLore($input);
            $trace['fallback']['eligible'] = $lineTopics === [] && $routeEligible && $asksForLore;
            $routedTopic = null;
            if ($trace['fallback']['eligible']) {
                $decisionsEnabled = self::toBool($inputs['DECISIONS_ENABLED'] ?? true, true);
                $connectorId = WorldKnowledgeTopicRouter::resolveDecisionConnectorId(
                    $inputs['CORE_CONNECTOR_WORLDKNOWLEDGE_CUSTOM'] ?? null,
                    $inputs['CORE_CONNECTOR_DECISION'] ?? null,
                    $this->db,
                    $decisionsEnabled
                );
                if ($connectorId === null) {
                    $trace['fallback']['outcome'] = WorldKnowledgeTopicRouter::OUTCOME_DISABLED;
                    $trace['fallback']['reason'] = $decisionsEnabled ? 'no_connector' : 'disabled';
                } else {
                    $trace['fallback']['attempted'] = true;
                    $router = ($this->routerFor ?? WorldKnowledgeTopicRouter::forConnector(...))(
                        $connectorId,
                        WorldKnowledgeTopicRouter::DEFAULT_TIMEOUT_MS
                    );
                    $route = $router->routeWithOutcome($index, $input, $lineTopics, true, $turnContext);
                    $trace['fallback']['outcome'] = $route['outcome'];
                    $trace['fallback']['reason'] = $route['reason'];
                    $trace['fallback']['shortlist_count'] = $route['shortlist_count'];
                    if ($route['topic'] !== null) {
                        $routedTopic = $route['topic'];
                        $lineTopics = [$routedTopic];
                    }
                }
            }

            // Opt-in forced location/worldspace and speaking-NPC race via exact catalog matching only.
            $forcedEntries = \synthWorldKnowledgeForcedTopics($index, [
                'force_location' => $forceLocation,
                'force_race' => $forceRace,
                'location_name' => $locationName,
                'worldspace_name' => $worldspaceName,
                'npc_race' => strval($npc['race'] ?? ''),
            ]);
            $forcedByTopic = [];
            foreach ($forcedEntries as $entry) {
                $forcedByTopic[$entry['topic']] = $entry['source'];
            }
            $forcedTopics = array_keys($forcedByTopic);

            // Priority order: line/routed topics -> opt-in forced topics -> current-location candidate.
            $topics = WorldKnowledgeRules::orderTopics($lineTopics, $forcedTopics, $locationTopics);
            $trace['retrieval_elapsed_ms'] = round((hrtime(true) - $retrievalStarted) / 1_000_000, 3);

            $lineSet = array_flip($lineTopics);
            $matchOrigins = [];
            foreach ($topics as $rank => $topic) {
                $origin = match (true) {
                    $routedTopic !== null && $topic === $routedTopic => 'routed',
                    isset($lineSet[$topic]) => $trace['context_fallback']['used'] ? 'previous_exchange' : 'named',
                    isset($forcedByTopic[$topic]) => 'forced_' . $forcedByTopic[$topic],
                    default => 'location',
                };
                $matchOrigins[\synthWorldKnowledgeNormalizeCanonicalTopic(strval($topic))] = $origin;
                $trace['grounded_matches'][] = ['topic' => $topic, 'source' => $origin, 'rank' => $rank];
            }
            $trace['routing_outcome'] = \synthWorldKnowledgeResolveRoutingOutcome($trace);

            // Targeted full-row fetch ONLY for matched/forced/location candidates (+ wasteland_vocabulary if present).
            $fetchTopics = $topics;
            if ($hasVocabulary && !in_array('wasteland_vocabulary', $fetchTopics, true)) {
                $fetchTopics[] = 'wasteland_vocabulary';
            }
            $rowsByTopic = $fetchTopics === [] ? [] : \synthWorldKnowledgeFetchArticlesByTopics($this->db, $fetchTopics);

            $access = [
                'npc' => $npc,
                'quest_view' => $quest !== null
                    ? \synthQuestAccessViewFromKnowledge($quest)
                    : \synthQuestAccessReaderView($this->db, $request->event),
            ];
            $tags = \synthWorldKnowledgeKnowledgeTags([
                'db' => $this->db,
                'npc' => $npc,
                'tags' => strval($inputs['WORLDKNOWLEDGE'] ?? ''),
                'name' => strval($inputs['SYNTH_NAME'] ?? ''),
                'world' => $world,
            ]);
            $trace['context_tags'] = $tags;

            $entries = [];
            $injected = [];
            foreach ($topics as $topic) {
                $row = $rowsByTopic[$topic] ?? null;
                $key = \synthWorldKnowledgeNormalizeCanonicalTopic(strval($topic));
                if (!is_array($row) || isset($injected[$key])) {
                    continue;
                }
                $injected[$key] = true;
                $origin = isset($forcedByTopic[$topic]) ? $forcedByTopic[$topic] : 'conversation';
                $decision = \synthWorldKnowledgeAccessDecision($row, $tags, $access);
                $decision['source'] = $origin;
                $trace['access_decisions'][] = $decision;
                if (isset($forcedByTopic[$topic])) {
                    $trace['forced_signals'][] = [
                        'source' => $forcedByTopic[$topic],
                        'topic' => strval($decision['topic'] ?? $topic),
                        'level' => $decision['level'],
                        'reason' => $decision['reason'],
                    ];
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

            if ($hasVocabulary && isset($rowsByTopic['wasteland_vocabulary']) && !isset($injected['wasteland_vocabulary'])) {
                $vocabulary = \synthWorldKnowledgeVocabularyContext([$rowsByTopic['wasteland_vocabulary']], $tags, $access);
                if ($vocabulary !== null) {
                    $trace['access_decisions'][] = $vocabulary['decision'];
                    $trace['selected_articles'][] = [
                        'topic' => 'wasteland_vocabulary',
                        'level' => $vocabulary['decision']['level'],
                        'source_kind' => $vocabulary['row']['source_kind'] ?? '',
                        'catalog_id' => $vocabulary['row']['catalog_id'] ?? null,
                        'catalog_version' => $vocabulary['row']['catalog_version'] ?? null,
                    ];
                    $entries[] = ['row' => $vocabulary['row'], 'decision' => $vocabulary['decision'], 'source' => 'vocabulary'];
                }
            }

            $boundDecisions = [];
            $block = \synthWorldKnowledgeRenderXml(
                $entries,
                intval($values['result_limit']),
                'grounded',
                $boundDecisions
            );
            $trace['status'] = $block === '' ? 'no_match' : 'grounded';
            $trace['topics'] = [];
            foreach ($trace['access_decisions'] as $decision) {
                if (!is_array($decision)) {
                    continue;
                }
                $topicName = trim(strval($decision['topic'] ?? ''));
                if ($topicName === '') {
                    continue;
                }
                $canonicalKey = \synthWorldKnowledgeNormalizeCanonicalTopic($topicName);
                $accessLevel = trim(strval($decision['level'] ?? 'denied'));
                $boundDecision = $boundDecisions[$topicName] ?? ($boundDecisions[$canonicalKey] ?? null);
                $why = $matchOrigins[$canonicalKey]
                    ?? ($canonicalKey === 'wasteland_vocabulary' ? 'vocabulary' : trim(strval($decision['source'] ?? 'named')));
                $trace['topics'][] = [
                    'topic' => $topicName,
                    'why' => $why,
                    'decision' => $boundDecision !== null
                        ? strval($boundDecision)
                        : trim(strval($decision['reason'] ?? $accessLevel)),
                    'access' => $accessLevel,
                ];
                if (count($trace['topics']) >= 200) {
                    break;
                }
            }

            $present = [];
            foreach ((array) ($payload['audience'] ?? []) as $member) {
                $present[] = strval($member['display_name'] ?? '');
            }
            $learned = $gameplay ? GameplayKnowledge::section(
                $this->db,
                $playthrough,
                $gamets,
                $character->displayName(),
                $tags,
                $request->playerName(),
                $input,
                $present,
                (string) ($inputs['WORLDKNOWLEDGE'] ?? '')
            ) : '';

            if ($block === '') {
                return $this->finish($trace, '', $started) . $learned;
            }
            $trace['prompt_hash'] = hash('sha256', $block);

            return $this->finish($trace, $block, $started) . $learned;
        } catch (\SYNTHProtocolCancelled $cancelled) {
            throw $cancelled;
        } catch (\Throwable) {
            // Lore is optional context: an unreadable catalog or setting yields no articles, never a failed turn.
            $trace['status'] = 'unavailable';

            return $this->finish($trace, '', $started);
        } finally {
            GameplayKnowledge::bind(null, '', 0);
            QuestStageUpdates::bind(null, '', 0, '');
        }
    }

    /**
     * Configuration then stored general settings (Global), then profile metadata, then NPC tags,
     * name, metadata and extended_data overrides. Opt-in forced location/race flags layer in the
     * exact same Global -> Profile -> NPC order and default false unless explicitly configured.
     *
     * @param array<string, mixed> $npc
     * @param array<string, mixed> $profile
     * @return array{inputs: array<string, mixed>, force_location: bool, force_race: bool}
     */
    private function inputs(array $npc, array $profile): array
    {
        $inputs = array_intersect_key($this->config, array_flip(self::SETTINGS));
        $forceLocation = array_key_exists('WORLDKNOWLEDGE_FORCE_LOCATION', $inputs)
            ? self::toBool($inputs['WORLDKNOWLEDGE_FORCE_LOCATION'], false)
            : false;
        $forceRace = array_key_exists('WORLDKNOWLEDGE_FORCE_RACE', $inputs)
            ? self::toBool($inputs['WORLDKNOWLEDGE_FORCE_RACE'], false)
            : false;

        $stored = $this->settings->values(self::SETTINGS);
        foreach ($stored as $id => $raw) {
            $inputs[$id] = \synthSettingsNormalizeScalar($raw, \synthGetSchemaDefinition($id));
        }
        if (array_key_exists('LOCATION_WORLDKNOWLEDGE', $stored)) {
            $forceLocation = self::toBool($inputs['LOCATION_WORLDKNOWLEDGE'], false);
        }
        if (array_key_exists('WORLDKNOWLEDGE_FORCE_LOCATION', $stored)) {
            $forceLocation = self::toBool($inputs['WORLDKNOWLEDGE_FORCE_LOCATION'], false);
        }
        if (array_key_exists('RACE_WORLDKNOWLEDGE', $stored)) {
            $forceRace = self::toBool($inputs['RACE_WORLDKNOWLEDGE'], false);
        }
        if (array_key_exists('WORLDKNOWLEDGE_FORCE_RACE', $stored)) {
            $forceRace = self::toBool($inputs['WORLDKNOWLEDGE_FORCE_RACE'], false);
        }

        $applyLayer = static function (array $layer, bool $includeFalse) use (&$inputs, &$forceLocation, &$forceRace): void {
            foreach ($layer as $key => $value) {
                $ok = $includeFalse
                    ? (!empty($value) || is_numeric($value) || is_bool($value))
                    : ($value !== null && $value !== '');
                if (!$ok) {
                    continue;
                }
                $keyName = trim(strval($key));
                self::apply($inputs, $keyName, $value);
                if ($keyName === 'LOCATION_WORLDKNOWLEDGE' || $keyName === 'WORLDKNOWLEDGE_FORCE_LOCATION') {
                    $forceLocation = self::toBool($inputs[$keyName], false);
                } elseif ($keyName === 'RACE_WORLDKNOWLEDGE' || $keyName === 'WORLDKNOWLEDGE_FORCE_RACE') {
                    $forceRace = self::toBool($inputs[$keyName], false);
                }
            }
        };

        $applyLayer(self::decodeSettings($profile['metadata'] ?? null), false);
        $inputs['WORLDKNOWLEDGE'] = strval($npc['worldknowledge_tags'] ?? '');
        if (isset($npc['npc_name'])) {
            $inputs['SYNTH_NAME'] = strval($npc['npc_name']);
        }
        foreach (['metadata', 'extended_data'] as $field) {
            $applyLayer(self::decodeSettings($npc[$field] ?? null), true);
        }

        return ['inputs' => $inputs, 'force_location' => $forceLocation, 'force_race' => $forceRace];
    }

    private static function apply(array &$inputs, string $key, mixed $value): void
    {
        $key = trim($key);
        if (!in_array($key, self::SETTINGS, true)) {
            return;
        }
        $definition = \synthGetSchemaDefinition($key);
        if ($definition !== []) {
            $value = \synthSettingsNormalizeScalar(\synthSettingsStringifyValue($value), $definition);
        } elseif ($value === 'true') {
            $value = true;
        } elseif ($value === 'false') {
            $value = false;
        }
        $inputs[$key] = $value;
    }

    /** @return array<string, mixed> */
    private static function decodeSettings(mixed $value): array
    {
        if (is_string($value)) {
            $value = json_decode($value, true);
        }
        if (!is_array($value)) {
            return [];
        }
        if (isset($value['settings']) && is_array($value['settings'])) {
            return array_merge($value, $value['settings']);
        }

        return $value;
    }

    private static function toBool(mixed $value, bool $default): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if ($value === null || $value === '') {
            return $default;
        }

        return !in_array(strtolower(trim(strval($value))), ['0', 'false', 'no', 'off'], true);
    }

    /**
     * Extracts sanitized current location and worldspace names from the bound turn snapshot.
     *
     * @param array<string, mixed> $world
     * @return array{0: ?string, 1: ?string}
     */
    private static function worldLocationNames(array $world): array
    {
        $known = static fn (mixed $value): ?string => is_string($value)
            && !in_array(strtolower(trim($value)), ['', 'unknown', 'unknown location', 'none', 'null'], true)
            ? trim($value)
            : null;
        $worldspace = $known($world['worldspace'] ?? null);
        $location = $known($world['location'] ?? null) ?? $worldspace;

        return [$location, $worldspace];
    }

    /**
     * Builds the fail-closed routing eligibility context from the native TurnRequest.
     *
     * @return array<string, mixed>
     */
    private static function routingTurnContext(TurnRequest $request, PlacedCharacter $character): array
    {
        $event = $request->event;
        $eventPayload = is_array($event['payload'] ?? null) ? $event['payload'] : [];
        $context = [
            'request_type' => strval($event['type'] ?? 'conversation'),
            'listener_resolved' => trim($character->displayName()) !== '',
        ];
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
            if (array_key_exists($key, $eventPayload)) {
                $context[$key] = $eventPayload[$key];
            } elseif (array_key_exists($key, $event)) {
                $context[$key] = $event[$key];
            }
        }

        return $context;
    }

    // At most the two most recent distinct earlier lines, oldest first, without talking-to labels.
    private static function previousExchange(array $history, string $input): string
    {
        $current = \SynthWorldKnowledgeRetriever::normalize($input);
        $seen = [];
        $parts = [];
        foreach (array_reverse($history) as $message) {
            $text = preg_replace(
                '/\((?:(?:talking|whispering|shouting)|speaking privately)\s+to\s+[^()]+\)/iu',
                ' ',
                strval($message['content'] ?? '')
            ) ?? '';
            $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
            $key = \SynthWorldKnowledgeRetriever::normalize($text);
            if ($key === '' || $key === $current || isset($seen[$key])) {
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

    private function finish(array $trace, string $block, int $started): string
    {
        $trace['elapsed_ms'] = round((hrtime(true) - $started) / 1_000_000, 3);
        \synthWorldKnowledgeRecordAudit($this->db, $trace);

        return $block;
    }
}
