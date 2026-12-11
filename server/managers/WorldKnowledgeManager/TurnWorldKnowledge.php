<?php

declare(strict_types=1);

namespace Synth\Managers\WorldKnowledgeManager;

use Synth\Managers\DialogueManager\TurnContext;

// World Knowledge for a legacy dialogue turn, formerly the gate in main_synth_pipeline.php and
// processor/worldknowledge.php: when WORLDKNOWLEDGE_INFINIUM is on, the grounded catalogue articles for the player's
// input (or the last chat line of a rechat), with the stored current topic, the previous exchange and the extractor
// fallback, then the forced location and actor context, rendered into WORLDKNOWLEDGE_HINT and audited. Moved unchanged
// (R14a); it creates no plain globals.
final class TurnWorldKnowledge
{
    public static function run(TurnContext $turn): void
    {
        // WORLDKNOWLEDGE STUFF - Only run if WorldKnowledge is enabled in profile
        $minimeEnabled = isMinimeT5Enabled();
        $worldknowledgeCustomEnabled = self::settingEnabled(\Synth\Bootstrap::config("WORLDKNOWLEDGE_CUSTOM") ?? false);
        $worldknowledgeInfiniumEnabled = self::settingEnabled(\Synth\Bootstrap::config("WORLDKNOWLEDGE_INFINIUM") ?? false);
        $locationWorldKnowledgeEnabled = self::settingEnabled(\Synth\Bootstrap::config("LOCATION_WORLDKNOWLEDGE") ?? true);

        // Debug: Log the actual values being checked BEFORE the conditional
        error_log("[WORLDKNOWLEDGE CHECK] MINIME_T5(auto)=" . ($minimeEnabled ? 'Y' : 'N')
            . " | WORLDKNOWLEDGE_CUSTOM=" . var_export(\Synth\Bootstrap::config("WORLDKNOWLEDGE_CUSTOM") ?? null, true)
            . " (enabled=" . ($worldknowledgeCustomEnabled ? 'Y' : 'N') . ")"
            . " | WORLDKNOWLEDGE_INFINIUM=" . var_export(\Synth\Bootstrap::config("WORLDKNOWLEDGE_INFINIUM") ?? null, true)
            . " (enabled=" . ($worldknowledgeInfiniumEnabled ? 'Y' : 'N') . ")");

        if ($worldknowledgeInfiniumEnabled) {
            \Logger::phaseStart("worldknowledge_processor", [
                "npc" => \Synth\Bootstrap::config("SYNTH_NAME") ?? "",
            ]);
            self::retrieve($turn);
            \Logger::phaseEnd("worldknowledge_processor", [
                "npc" => \Synth\Bootstrap::config("SYNTH_NAME") ?? "",
                "hint_chars" => strlen((string)(\Synth\Bootstrap::config("WORLDKNOWLEDGE_HINT") ?? "")),
            ], "info");
        }
    }

    // A World Knowledge setting as a boolean; the string "false" a form stores is off (formerly
    // isWorldKnowledgeSettingEnabled()).
    public static function settingEnabled($value): bool
    {
        if ($value === null) return false;
        if ($value === false || $value === 'false' || $value === '0' || $value === 0) return false;
        if ($value === true || $value === 'true' || $value === '1' || $value === 1) return true;
        return (bool)$value;
    }

    // A forced context setting is on unless it is null, false, 0, "0", "false", "off" or "no" (formerly
    // isWorldKnowledgeEnabled()).
    public static function enabled(mixed $value): bool
    {
        return !in_array($value, [null, false, 0, '0', 'false', 'off', 'no'], true);
    }

    // The former processor/worldknowledge.php.
    private static function retrieve(TurnContext $turn): void
    {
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
        $inputText = '';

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

        $trace = [
            'algorithm_version' => \SynthWorldKnowledgeRetriever::VERSION,
            'status' => !$enabled ? 'disabled' : (!$eligible ? 'ineligible' : 'no_match'),
            'request_type' => $requestType,
            'npc_name' => strval(\Synth\Bootstrap::config('SYNTH_NAME') ?? ''),
            'input_text' => $inputText,
            'normalized_input' => \SynthWorldKnowledgeRetriever::normalize($inputText),
            'current_topic' => '',
            'catalog_id' => '',
            'catalog_version' => '',
            'catalog_checksum' => '',
            'grounded_matches' => [],
            'rejected_candidates' => [],
            'tag_decisions' => [],
            'context_tags' => [],
            'fallback' => ['eligible' => false, 'attempted' => false, 'suggestions' => [], 'resolved_topics' => []],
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

        $catalog = synthWorldKnowledgeFetchEffectiveCatalog($db);
        if ($catalog === []) {
            $trace['status'] = 'unavailable';
            $trace['elapsed_ms'] = round((hrtime(true) - $worldKnowledgeStarted) / 1_000_000, 3);
            synthWorldKnowledgeRecordAudit($db, $trace);
            return;
        }

        foreach ($catalog as $row) {
            if (strval($row['source_kind'] ?? '') === 'factory' && strval($row['catalog_version'] ?? '') !== '') {
                $trace['catalog_id'] = strval($row['catalog_id'] ?? '');
                $trace['catalog_version'] = strval($row['catalog_version']);
                if (method_exists($db, 'fetchOne')) {
                    $trace['catalog_checksum'] = strval(\Synth\Core\DbManager\Dao\WorldknowledgeCatalogDao::current($db)->checksum($trace['catalog_id'], $trace['catalog_version']) ?? '');
                }
                break;
            }
        }

        $topicCount = intval($settings['topic_count']);
        $resultLimit = intval($settings['result_limit']);
        $retriever = new \SynthWorldKnowledgeRetriever($catalog);
        $retrievalStarted = hrtime(true);
        $retrieval = $retriever->extract($inputText, [], $topicCount);

        // Preserve Dialectic's current-topic signal, but resolve it through the installed
        // catalog so stale extractor output can never inject ungrounded prompt text.
        $currentTopic = '';
        if (method_exists($db, 'fetchOne')) {
            try {
                $currentTopic = trim(strval(\Synth\Managers\ConfigManager\ConfigManager::shared()->get('conf', 'current_worldknowledge_topic') ?? ''));
            } catch (\Throwable) {
                $currentTopic = '';
            }
        }
        $trace['current_topic'] = $currentTopic;
        if ($currentTopic !== '' && count($retrieval['topics']) < $topicCount) {
            $currentTopicSuggestions = array_values(array_filter(array_map(
                'trim',
                preg_split('/[,;|]+/', $currentTopic) ?: []
            )));
            $currentTopicTopics = $retriever->resolveSuggestions(
                $currentTopicSuggestions,
                [],
                $topicCount - count($retrieval['topics'])
            );
            foreach ($currentTopicTopics as $currentTopicName) {
                if (in_array($currentTopicName, $retrieval['topics'], true)) {
                    continue;
                }
                $retrieval['topics'][] = $currentTopicName;
                $retrieval['matches'][] = [
                    'topic' => $currentTopicName,
                    'source' => 'current_worldknowledge_topic',
                    'context_source' => 'current_worldknowledge_topic',
                    'score' => 0.9,
                    'context_score' => 0.9,
                    'mention_count' => 1,
                ];
            }
        }
        $previousExchange = '';
        $trace['context_fallback']['eligible'] = $retrieval['topics'] === []
            && \SynthWorldKnowledgeRetriever::shouldUsePreviousExchange($inputText);
        if ($trace['context_fallback']['eligible']) {
            $previousExchange = self::previousExchangeText($db, $inputText);
            if ($previousExchange !== '') {
                $trace['context_fallback']['attempted'] = true;
                $previousRetrieval = $retriever->extract($previousExchange, [], 1);
                if ($previousRetrieval['topics'] !== []) {
                    foreach ($previousRetrieval['matches'] as &$match) $match['context_source'] = 'previous_exchange';
                    unset($match);
                    $retrieval = $previousRetrieval;
                    $trace['context_fallback']['used'] = true;
                }
            }
        }
        $topics = $retrieval['topics'];
        $trace['grounded_matches'] = $retrieval['matches'];
        $trace['rejected_candidates'] = $retrieval['rejected'];
        $trace['tag_decisions'] = $retrieval['tag_decisions'];
        $trace['fallback']['eligible'] = boolval($retrieval['fallback_eligible']);
        $trace['retrieval_elapsed_ms'] = round((hrtime(true) - $retrievalStarted) / 1_000_000, 3);

        $fallbackEnabled = boolval($settings['extractor_fallback_enabled']);
        $fallbackConfigured = strval($settings['connector_id']) !== '';
        if ($topics === [] && $retrieval['fallback_eligible'] && $fallbackEnabled && $fallbackConfigured) {
            $trace['fallback']['attempted'] = true;
            $fallbackStarted = hrtime(true);
            try {
                require_once __DIR__ . DIRECTORY_SEPARATOR . 'Native/worldknowledge_llm_service.php';
                $language = trim(strval(\Synth\Bootstrap::config('CORE_LANG') ?? 'en')) ?: 'en';
                $fallbackText = $trace['context_fallback']['attempted'] && $previousExchange !== ''
                    ? "Previous exchange:\n{$previousExchange}\nCurrent follow-up:\n{$inputText}"
                    : $inputText;
                $response = LLMTopic($fallbackText, $language);
                $payload = is_string($response) ? json_decode($response, true) : null;
                $generated = trim(strval(is_array($payload) ? ($payload['generated_tags'] ?? '') : ''));
                $suggestions = array_values(array_filter(array_map('trim', preg_split('/[,;|]+/', $generated) ?: [])));
                $topics = $retriever->resolveSuggestions($suggestions, [], $topicCount);
                $trace['fallback']['suggestions'] = $suggestions;
                $trace['fallback']['resolved_topics'] = $topics;
            } catch (\Throwable $exception) {
                $trace['fallback']['error'] = $exception->getMessage();
            } finally {
                $trace['fallback']['elapsed_ms'] = round((hrtime(true) - $fallbackStarted) / 1_000_000, 3);
            }
        }
        $topics = array_slice($topics, 0, $resultLimit);

        $rowsByTopic = [];
        foreach ($catalog as $row) {
            $canonical = trim(strval($row['canonical_topic'] ?? synthWorldKnowledgeCanonicalTopic(strval($row['topic'] ?? ''))));
            if ($canonical !== '') {
                $rowsByTopic[$canonical] = $row;
            }
        }

        $knowledgeTags = synthWorldKnowledgeKnowledgeTags();
        $trace['context_tags'] = $knowledgeTags;
        $vocabularyContext=synthWorldKnowledgeVocabularyContext($catalog,$knowledgeTags);
        $trace['vocabulary_context']=['included'=>false];
        if ($vocabularyContext!==null) {
            $vocabularyRow=$vocabularyContext['row'];
            $vocabularyDecision=$vocabularyContext['decision'];
            \Synth\Bootstrap::set('WORLDKNOWLEDGE_HINT', \Synth\Bootstrap::config('WORLDKNOWLEDGE_HINT') . (synthWorldKnowledgeRenderArticleXml($vocabularyRow,$vocabularyDecision,'vocabulary')));
            synthWorldKnowledgeMarkTopicInjected(strval($vocabularyRow['topic'] ?? 'wasteland_vocabulary'));
            $trace['vocabulary_context']=['included'=>true,'topic'=>'wasteland_vocabulary','level'=>'basic',
                'source_kind'=>$vocabularyRow['source_kind'] ?? ''];
            $trace['access_decisions'][]=$vocabularyDecision;
            $trace['selected_articles'][]=['topic'=>'wasteland_vocabulary','level'=>'basic',
                'source_kind'=>$vocabularyRow['source_kind'] ?? '',
                'catalog_id'=>$vocabularyRow['catalog_id'] ?? null,
                'catalog_version'=>$vocabularyRow['catalog_version'] ?? null];
        }
        $selectedCount = 0;
        $promptEntryCount = 0;
        $deniedCount = 0;
        foreach ($topics as $topic) {
            $row = $rowsByTopic[$topic] ?? null;
            if (!is_array($row) || synthWorldKnowledgeTopicWasInjected(strval($row['topic'] ?? $topic))) {
                continue;
            }
            $decision = synthWorldKnowledgeAccessDecision($row, $knowledgeTags);
            $decision['source'] = 'conversation';
            $trace['access_decisions'][] = $decision;
            synthWorldKnowledgeMarkTopicInjected(strval($row['topic'] ?? $topic));
            if ($decision['level'] === 'denied') {
                $deniedCount++;
                \Synth\Bootstrap::set('WORLDKNOWLEDGE_HINT', \Synth\Bootstrap::config('WORLDKNOWLEDGE_HINT') . ((\Synth\Bootstrap::config('WORLDKNOWLEDGE_HINT') === '' ? '' : "\n")
                    . synthWorldKnowledgeRenderArticleXml($row, $decision, 'conversation')));
                $promptEntryCount++;
            } else {
                \Synth\Bootstrap::set('WORLDKNOWLEDGE_HINT', \Synth\Bootstrap::config('WORLDKNOWLEDGE_HINT') . ((\Synth\Bootstrap::config('WORLDKNOWLEDGE_HINT') === '' ? '' : "\n")
                    . synthWorldKnowledgeRenderArticleXml($row, $decision, 'conversation')));
                $selectedCount++;
                $promptEntryCount++;
            }
            $trace['selected_articles'][] = [
                'topic' => $topic,
                'level' => $decision['level'],
                'source_kind' => $row['source_kind'] ?? '',
                'catalog_id' => $row['catalog_id'] ?? null,
                'catalog_version' => $row['catalog_version'] ?? null,
            ];
        }

        \Synth\Bootstrap::set('WORLDKNOWLEDGE_FORCED_REMAINING', max(0, $resultLimit - $promptEntryCount));
        $forcedCount = synthWorldKnowledgeInjectForcedLocationContext($db)
            + synthWorldKnowledgeInjectForcedActorContext($db);
        \Synth\Bootstrap::forget('WORLDKNOWLEDGE_FORCED_REMAINING');
        $trace['forced_signals'] = array_values(\Synth\Bootstrap::config('WORLDKNOWLEDGE_FORCED_SIGNALS') ?? []);
        $forcedDeniedCount = count(array_filter(
            $trace['forced_signals'],
            static fn(array $signal): bool => strval($signal['level'] ?? '') === 'denied'
        ));

        if ($trace['fallback']['attempted'] && $topics !== []) {
            $trace['status'] = 'fallback_succeeded';
        } elseif ($promptEntryCount > 0 || $forcedCount > 0 || $forcedDeniedCount > 0 || $vocabularyContext!==null) {
            $trace['status'] = 'grounded';
        } elseif ($trace['fallback']['attempted']) {
            $trace['status'] = isset($trace['fallback']['error']) ? 'fallback_failed' : 'fallback_unresolved';
        } elseif ($trace['fallback']['eligible'] && !$fallbackEnabled) {
            $trace['status'] = 'fallback_disabled';
        } elseif ($trace['fallback']['eligible'] && !$fallbackConfigured) {
            $trace['status'] = 'fallback_unconfigured';
        } else {
            $trace['status'] = 'no_match';
        }

        $trace['elapsed_ms'] = round((hrtime(true) - $worldKnowledgeStarted) / 1_000_000, 3);
        $articleXml = trim(strval(\Synth\Bootstrap::config('WORLDKNOWLEDGE_HINT') ?? ''));
        if ($articleXml !== '') {
            $status = htmlspecialchars(strval($trace['status']), ENT_QUOTES | ENT_XML1, 'UTF-8');
            \Synth\Bootstrap::set('WORLDKNOWLEDGE_HINT', '<oghma contract="oghma-parity-v1" status="' . $status . '">' . "\n"
                . $articleXml . "\n</oghma>");
            $trace['prompt_hash'] = hash('sha256', \Synth\Bootstrap::config('WORLDKNOWLEDGE_HINT'));
        }
        synthWorldKnowledgeRecordAudit($db, $trace);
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
            || !in_array($event['runtime_variant'] ?? '', ['flat', 'vr'], true)) return [];
        require_once dirname(__DIR__, 2) . '/managers/MessageHandler/Native/synth_protocol_state.php';
        require_once dirname(__DIR__, 2) . '/managers/ListenerManager/Native/synth_ingress.php';
        $limit = max(1, min(6, $limit));
        try {
            return $db->withNativeRequestLock(static function ($connection, array $owner) use ($db, $event, $chatOnly, $limit): array {
                if ($owner !== $event) throw new \LogicException('worldknowledge_history_owner_changed');
                $canonical = synth_protocol_canonical_json($event);
                $result = @pg_query_params($connection, "SELECT 1
                    FROM public.core_request_execution e JOIN public.core_protocol_event p USING(session_id,request_id)
                    JOIN public.core_runtime_session r ON r.session_id=e.session_id
                    JOIN public.core_runtime_context c ON c.session_id=e.session_id AND c.generation=e.generation
                        AND c.snapshot_sequence=$4
                    WHERE e.session_id=$1 AND e.request_id=$2 AND e.generation=$3 AND e.turn_id=$5
                        AND e.state IN ('claimed','streaming','complete') AND p.canonical_event=$6::jsonb
                        AND p.event_sha256=$7 AND e.request_sha256=p.event_sha256
                        AND p.generation=e.generation AND p.turn_id=e.turn_id AND p.event_type=e.event_type
                        AND r.active_generation=e.generation AND r.state='active' AND r.playthrough_id=c.playthrough_id
                        AND r.runtime_variant=$8
                        AND ($9::boolean=false OR (r.active_turn_id=e.turn_id AND r.active_turn_sequence=c.snapshot_sequence))",
                    [$event['session_id'], $event['request_id'], $event['generation'], $event['context_sequence'],
                        $event['turn_id'], $canonical, hash('sha256', $canonical), $event['runtime_variant'],
                        synth_protocol_owns_dialogue_turn($event) ? 't' : 'f']);
                if (!$result) throw new \RuntimeException('worldknowledge_history_owner_read_failed');
                if (!pg_fetch_assoc($result)) return [];
                // The CTE derives action/rechat responders from their persisted selection, never a display name.
                $scope = synth_protocol_history_cte($db, $event,
                    playerPerspective: synth_protocol_quest_response_is_narrator($db, $event));
                $types = $chatOnly ? "('chat')" : "('inputtext','inputtext_s','chat','rechat')";
                $result = @pg_query_params($connection, $scope . "SELECT n.type,n.data FROM native_history n
                    JOIN public.core_history_event h ON h.id=n.history_event_id
                    JOIN public.core_protocol_event p ON p.session_id=h.session_id AND p.request_id=h.request_id
                        AND p.generation=h.generation
                    WHERE n.type IN {$types} AND octet_length(n.data) BETWEEN 1 AND 16384
                        AND p.canonical_event->>'runtime_variant'=$1
                    ORDER BY n.history_event_id DESC LIMIT {$limit}", [$event['runtime_variant']]);
                if (!$result) throw new \RuntimeException('worldknowledge_history_read_failed');
                $rows = [];
                while ($row = pg_fetch_assoc($result)) {
                    if (!is_string($row['data'] ?? null) || preg_match('//u', $row['data']) !== 1) continue;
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
            || !function_exists('synthBuildNpcEventLogPeopleWhereClause'))) return '';
        try {
            if ($native) {
                $rows = self::nativeDialogueRows($db, $event);
            } else {
                $peopleWhere = synthBuildNpcEventLogPeopleWhereClause($db, $npcName);
                $rows = $db->fetchAll("SELECT type, data FROM core_context_event WHERE type IN ('inputtext','chat','rechat')"
                    . " AND {$peopleWhere} ORDER BY rowid DESC LIMIT 6");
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
            if ($key === '' || $key === $currentKey || isset($seen[$key])) continue;
            $seen[$key] = true;
            $parts[] = $text;
            if (count($parts) >= 2) break;
        }
        return mb_strcut(implode("\n", array_reverse($parts)), 0, 4096, 'UTF-8');
    }
}
