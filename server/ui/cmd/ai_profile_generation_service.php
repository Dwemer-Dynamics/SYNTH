<?php

if (!defined("MAXIMUM_SENTENCE_SIZE")) {
    define("MAXIMUM_SENTENCE_SIZE", 125);
}
if (!defined("MINIMUM_SENTENCE_SIZE")) {
    define("MINIMUM_SENTENCE_SIZE", 15);
}

$aiProfileEnginePath = __DIR__ . DIRECTORY_SEPARATOR . ".." . DIRECTORY_SEPARATOR . ".." . DIRECTORY_SEPARATOR;
require_once $aiProfileEnginePath . "drivers/llm/Native/model_dynmodel.php";
require_once $aiProfileEnginePath . "lib" . DIRECTORY_SEPARATOR . "chat_helper_functions.php";
require_once $aiProfileEnginePath . "lib" . DIRECTORY_SEPARATOR . "data_functions.php";
require_once $aiProfileEnginePath . "lib/legacy_logger.php";
require_once $aiProfileEnginePath . "managers/ContextManager/Native/utils_game_timestamp.php";
require_once $aiProfileEnginePath . "workers/Profiles/Native/dynamic_update_util.php";
require_once $aiProfileEnginePath . "drivers/llm/Native/lazy_xml.php";
require_once __DIR__ . DIRECTORY_SEPARATOR . "ai_profile_generation_helper.php";

function aiProfileTargetFields(): array
{
    return [
        'core'           => 'Core Identity',
        'npc_static_bio' => 'Backstory',
        'personality'    => 'Personality Traits',
        'occupation'     => 'Occupation & Role',
        'skills'         => 'Skills & Abilities',
        'speechstyle'    => 'Speech Style',
        'goals'          => 'Goals & Aspirations',
    ];
}

function aiProfileHasMeaningfulAutofillData(array $currentNpcData): bool
{
    foreach (array_keys(aiProfileTargetFields()) as $field) {
        if (trim((string)($currentNpcData[$field] ?? '')) !== '') {
            return true;
        }
    }

    return false;
}

function aiProfileMarkPendingAutofill(array $currentNpcData, \Synth\Core\DbManager\Characters\NpcMaster $npcMaster, int $trigger): array
{
    $extended = $npcMaster->getExtendedData($currentNpcData);
    $extended['auto_profile_pending'] = true;
    $extended['auto_profile_source'] = 'import_blank_profile';
    $extended['auto_profile_trigger'] = max(10, min(100, $trigger));
    $extended['auto_profile_generated'] = false;
    $extended['auto_profile_generated_by'] = null;
    $extended['auto_profile_generated_at_gamets'] = null;
    unset($extended['auto_profile_job_id'], $extended['auto_profile_last_error'], $extended['auto_profile_last_attempt_ts']);

    return $npcMaster->setExtendedData($currentNpcData, $extended);
}

function aiProfileClearPendingAutofill(array $currentNpcData, \Synth\Core\DbManager\Characters\NpcMaster $npcMaster): array
{
    $extended = $npcMaster->getExtendedData($currentNpcData);
    $extended['auto_profile_pending'] = false;
    unset($extended['auto_profile_job_id'], $extended['auto_profile_last_error'], $extended['auto_profile_last_attempt_ts']);
    return $npcMaster->setExtendedData($currentNpcData, $extended);
}

function aiProfileShouldAttemptAutofill(array $currentNpcData, \Synth\Core\DbManager\Characters\NpcMaster $npcMaster): bool
{
    if (($currentNpcData['npc_name'] ?? '') === 'The Narrator') {
        return false;
    }

    if (!empty($currentNpcData['lock_profile'])) {
        return false;
    }

    $extended = $npcMaster->getExtendedData($currentNpcData);
    if (empty($extended['auto_profile_pending'])) {
        return false;
    }

    if (aiProfileHasMeaningfulAutofillData($currentNpcData)) {
        $currentNpcData = aiProfileClearPendingAutofill($currentNpcData, $npcMaster);
        $npcMaster->updateByArray($currentNpcData);
        return false;
    }

    $lastAttemptTs = intval($extended['auto_profile_last_attempt_ts'] ?? 0);
    if ($lastAttemptTs > 0 && (time() - $lastAttemptTs) < 300) {
        return false;
    }

    return true;
}

function aiProfileGetAutofillTrigger(array $currentNpcData, \Synth\Core\DbManager\Characters\NpcMaster $npcMaster): int
{
    $extended = $npcMaster->getExtendedData($currentNpcData);
    $trigger = intval($extended['auto_profile_trigger'] ?? (\Synth\Bootstrap::config('AUTOFILL_CUSTOM_PROFILES_TRIGGER') ?? 20));
    return max(10, min(100, $trigger));
}

function aiProfileLoadPromptTemplate($db): string
{
    $profilePrompt = null;
    try {
        $promptData = \Synth\Core\DbManager\Dao\PromptDao::current($db)->texts('character_profile_generation');
        if ($promptData) {
            $profilePrompt = !empty($promptData['custom_prompt']) ? $promptData['custom_prompt'] : $promptData['default_prompt'];
        }
    } catch (Exception $e) {
        Logger::warn("Failed to load profile generation prompt from database, using hardcoded fallback: " . $e->getMessage());
    }

    if ($profilePrompt) {
        return $profilePrompt;
    }

    return
        "The main character in this logbook is {SYNTH_NAME}.{CHARACTER_SEED}\n" .
        "Read the context history (context_history) and the recent memories (middle_term_memory).\n" .
        "Based on all this information, generate a concise character sheet for {SYNTH_NAME}.\n\n" .
        "Return XML with ONLY these fields:\n" .
        "<core> Text. Core identity, name/race/gender, and most remarkable role.\n" .
        "<npc_static_bio> Text. Backstory, history, and important background facts.\n" .
        "<personality> Text. Personality traits, behavior, outlook, and important emotional patterns.\n" .
        "<occupation> Text. Current occupation, role, and duties.\n" .
        "<skills> Text. Skills, training, talents, combat abilities, and practical expertise.\n" .
        "<speechstyle> Text. How the character speaks and communicates.\n" .
        "<goals> Text. Long-term goals, motivations, and aspirations.\n";
}

function aiProfileBuildPromptInstructions(string $npcName, array $currentNpcData, $db, string $userCustomPrompt = ''): string
{
    $npcGender = trim((string)($currentNpcData['gender'] ?? ''));
    $npcRace = trim((string)($currentNpcData['race'] ?? ''));
    $characterSeed = '';
    if ($npcGender !== '' && $npcRace !== '') {
        $characterSeed = " This character is {$npcRace} {$npcGender}.";
    } elseif ($npcGender !== '') {
        $characterSeed = " This character is {$npcGender}.";
    } elseif ($npcRace !== '') {
        $characterSeed = " This character is {$npcRace}.";
    }

    $profilePromptProcessed = str_replace(
        ['{SYNTH_NAME}', '{CHARACTER_SEED}'],
        [$npcName, $characterSeed],
        aiProfileLoadPromptTemplate($db)
    );

    $requiredTags = implode(', ', array_map(function ($field) {
        return "<{$field}>";
    }, array_keys(aiProfileTargetFields())));

    $profilePromptProcessed .= "\n\nReturn ONLY these XML tags and no others: {$requiredTags}.";

    if ($userCustomPrompt !== '') {
        $profilePromptProcessed .= "\n\nADDITIONAL INSTRUCTIONS FROM USER:\n{$userCustomPrompt}";
    }

    return $profilePromptProcessed;
}

function aiProfileParseResponseFields(string $buffer): array
{
    // Scan whole tags so examples in comments, quoted attributes or other fields
    // cannot become edits. Keep complete siblings even after a malformed field.
    $targets = aiProfileTargetFields();
    $elements = [];
    $stack = [];
    $allowBlank = true;
    $offset = 0;
    $wrappers = ['character_sheet', 'profile', 'response', 'root', 'biography'];
    $invalidChars = '/[^\x09\x0A\x0D\x20-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u';
    $attribute = <<<'REGEX'
[ \t\r\n]+([a-zA-Z_][\w.-]*)[ \t\r\n]*=[ \t\r\n]*(?:"[^"<]*"|'[^'<]*')
REGEX;
    $token = <<<'REGEX'
~\G(?: <!--.*?--> | <!\[CDATA\[.*?\]\]> | <\?.*?\?> | <(?![!?])(?:[^>"']++|"[^"]*"|'[^']*')*> )~sx
REGEX;
    while (($start = strpos($buffer, '<', $offset)) !== false) {
        $text = substr($buffer, $offset, $start - $offset);
        $parent = count($stack) - 1;
        if ($parent >= 0 && trim($text) !== '') {
            $stack[$parent]['wrapper'] = false;
        }
        if (!preg_match($token, $buffer, $match, 0, $start)) {
            // Unterminated markup or a declaration makes the remaining context ambiguous.
            break;
        }
        $tag = $match[0];
        $offset = $start + strlen($tag);
        if (preg_match('~^</([a-zA-Z_:\x80-\xff][\w.\x80-\xff:-]*)[ \t\r\n]*>$~D', $tag, $close)) {
            $node = array_pop($stack);
            if (!$node || $node['name'] !== strtolower($close[1])) {
                // After an unmatched close, later empty tags may still be inside an example.
                $allowBlank = false;
                continue;
            }
            if ($node['wrapper']) {
                array_push($elements, ...$node['children']);
                continue;
            }
            // Any intervening token makes this a non-text field.
            if (!$node['valid'] || $node['offset'] + strlen($text) !== $start) {
                continue;
            }
            $name = $node['name'];
        } elseif (preg_match('~^<([a-zA-Z_:\x80-\xff][\w.\x80-\xff:-]*)~', $tag, $open)) {
            $name = strtolower($open[1]);
            $valid = preg_match("~^<[\w.:-]+(?:$attribute)*[ \t\r\n]*/?>$~D", $tag);
            if ($valid && preg_match_all("~$attribute~", $tag, $attrs)) {
                $valid = count(array_unique($attrs[1])) === count($attrs[1])
                    && preg_match($invalidChars, $tag) === 0
                    && !preg_match('/&(?!amp;|lt;|gt;|apos;|quot;|#[0-9]+;|#x[\da-fA-F]+;)/', $tag);
                if ($valid && preg_match_all('/&#[^;]+;/', $tag, $references)) {
                    foreach ($references[0] as $reference) {
                        if (html_entity_decode($reference, ENT_XML1 | ENT_QUOTES, 'UTF-8') === $reference) {
                            $valid = false;
                            break;
                        }
                    }
                }
            }
            if (!str_ends_with($tag, '/>')) {
                $stack[] = [
                    'name' => $name, 'valid' => $valid, 'offset' => $offset,
                    'wrapper' => !$stack && $valid && in_array($name, $wrappers, true),
                    'children' => [],
                ];
                continue;
            }
            if (!$valid) {
                continue;
            }
            $text = '';
        } else {
            continue;
        }

        if (isset($targets[$name]) && preg_match($invalidChars, $text) === 0) {
            $value = trim(html_entity_decode($text, ENT_QUOTES | ENT_XML1, 'UTF-8'));
            if ($value === '' && (!$allowBlank || trim($text) !== '')) {
                continue;
            }
            $element = [$name, $value];
            if (!$stack) {
                $elements[] = $element;
            } elseif (count($stack) === 1 && $stack[0]['wrapper']) {
                $stack[0]['children'][] = $element;
            }
        }
    }

    $parsed = [];
    $parsedFieldCount = 0;
    // Keep the first nonempty occurrence and apply changes in the established field order.
    $values = [];
    foreach ($elements as [$name, $value]) {
        if (($values[$name] ?? '') === '') {
            $values[$name] = $value;
        }
    }
    foreach (array_keys($targets) as $field) {
        if (!isset($values[$field])) {
            continue;
        }
        $fieldContent = trim(strip_tags($values[$field]));
        if ($fieldContent === '' && $values[$field] !== '') {
            continue;
        }

        $parsed[$field] = $fieldContent;
        if ($fieldContent !== '') {
            $parsedFieldCount++;
        }
    }

    return [$parsed, $parsedFieldCount];
}

function aiProfileStampGenerationFailure(array $currentNpcData, \Synth\Core\DbManager\Characters\NpcMaster $npcMaster, string $error): void
{
    $npcMaster->stampAutofillAttempt($currentNpcData, $error);
}

function aiProfileStampAutofillQueued(array $currentNpcData, \Synth\Core\DbManager\Characters\NpcMaster $npcMaster): void
{
    $npcMaster->stampAutofillAttempt($currentNpcData, 'queued_async');
}

function aiProfileGenerate(array $options): array
{
    $startTime = microtime(true);
    $db = $options['db'];
    $name = trim((string)($options['name'] ?? ''));
    $source = trim((string)($options['source'] ?? 'manual'));
    $eventLimit = isset($options['event_limit']) ? intval($options['event_limit']) : 100;
    $eventLimit = max(10, min(200, $eventLimit));
    $userCustomPrompt = trim((string)($options['user_prompt'] ?? ''));
    $selectedEvents = $options['selected_events'] ?? [];
    $selectedEventsProvided = (bool)($options['selected_events_provided'] ?? false);
    if (!is_array($selectedEvents)) {
        $selectedEvents = [];
    }

    if ($name === '') {
        return [
            'done' => false,
            'error' => 'Missing NPC name.',
            'error_type' => 'missing_name',
        ];
    }

    $npcMaster = new \Synth\Core\DbManager\Characters\NpcMaster();
    $currentNpcData = $source === 'auto' && isset($options['autofill_job_id'])
        ? $npcMaster->queuedAutofillProfile($name, (int) ($options['npc_id'] ?? 0), $options['autofill_job_id'])
        : $npcMaster->getByName($name);
    if (!$currentNpcData) {
        return [
            'done' => false,
            'error' => 'NPC not found.',
            'error_type' => 'npc_missing',
        ];
    }

    if ($selectedEventsProvided) {
        $selectedEvents = aiProfileNormalizeSelectedEvents($selectedEvents);
    } elseif (empty($selectedEvents)) {
        $previewBundle = aiProfileBuildPreviewEvents($name, $currentNpcData, $db, $eventLimit);
        $selectedEvents = $previewBundle['events'];
        if ($source === 'auto' && count($selectedEvents) < $eventLimit) {
            return [
                'done' => false,
                'error' => 'Not enough context events for automatic profile generation.',
                'error_type' => 'insufficient_events',
                'events' => count($selectedEvents),
                'required_events' => $eventLimit,
            ];
        }
    } else {
        $selectedEvents = aiProfileNormalizeSelectedEvents($selectedEvents);
    }

    $connector = new \Synth\Core\DbManager\Connectors\LLMConnector();
    if (isset($options['connector_id']) && trim((string)$options['connector_id']) !== '') {
        $connectorId = intval($options['connector_id']);
    } else {
        $connectorId = intval(\Synth\Bootstrap::config('CORE_CONNECTOR_PROFILES') ?? 0);
    }
    $currentConnectorData = $connector->getById($connectorId);
    if (!$currentConnectorData) {
        return [
            'done' => false,
            'error' => 'Failed to initialize LLM connector. Check your connector configuration.',
            'error_type' => 'connector_init',
        ];
    }

    $profile = new \Synth\Core\DbManager\Characters\CoreProfile();
    $currentProfileData = $profile->getById($currentNpcData['profile_id']);
    $connector->setOldGlobals($currentConnectorData);
    $npcMaster->setOldGlobalsFromCurrentNpcData($currentNpcData);

    \Synth\Bootstrap::set('SYNTH_NAME', $name);
    \Synth\Bootstrap::set('SCRIPTLINE_EXPRESSION', "");
    \Synth\Bootstrap::set('SCRIPTLINE_LISTENER', "");
    \Synth\Bootstrap::set('SCRIPTLINE_ANIMATION', "");

    $latestPosition = \Synth\Core\DbManager\Dao\ContextEventDao::current($db)->latestPosition();
    $last_gamets = $latestPosition["last_gamets"] + 1;
    $gameRequest = ["inputtext", "0", $last_gamets, $name];
    $last_ts = $latestPosition["ts"] ?? time();
    \Synth\Bootstrap::set('gameRequest', $gameRequest);

    $dynamicBiography = buildDynamicBiography(\Synth\Bootstrap::snapshot());
    $extendedData = $npcMaster->getExtendedData($currentNpcData);
    if (isset($extendedData['middle_term_memory']) && is_array($extendedData['middle_term_memory']) && !empty($extendedData['middle_term_memory'])) {
        $middle_term_memory = end($extendedData['middle_term_memory']);
        $dynamicBiography .= "\n\n<middle_term_memory>\nPast events\n{$middle_term_memory}\n</middle_term_memory>";
    }

    $history = aiProfileBuildHistoryFromSelectedEvents($selectedEvents, $name);
    $instructions = aiProfileBuildPromptInstructions($name, $currentNpcData, $db, $userCustomPrompt);

    $prompt = [];
    $head = [[
        'role' => 'system',
        'content' => "You are a writing assistant. Examine this character sheet and any dialogue or events provided from the fictional universe of Fallout."
    ]];

    $prompt[] = ['role' => 'user', 'content' => "<character_sheet>\n{$name}:\n{$dynamicBiography}\n</character_sheet>"];
    $prompt[] = ['role' => 'user', 'content' => "<context_history>\nContext History\n{$history}\n</context_history>"];
    $prompt[] = ['role' => 'user', 'content' => $instructions];
    $contextData = array_merge($head, $prompt);

    Logger::debug(__LINE__ . " " . (microtime(true) - $startTime));

    $connectionHandler = $connector->getConnector($currentConnectorData);
    if (!$connectionHandler) {
        return [
            'done' => false,
            'error' => 'Failed to initialize LLM connector. Check your connector configuration.',
            'error_type' => 'connector_init',
        ];
    }

    $buffer = $connectionHandler->fast_request($contextData, ["MAX_TOKENS" => 2048, "temperature" => 0.9], "profile_generation");
    Logger::debug(__LINE__ . " " . (microtime(true) - $startTime));

    if (empty($buffer)) {
        $errorMessage = 'LLM did not return a response.';

        if ($source === 'auto') {
            aiProfileStampGenerationFailure($currentNpcData, $npcMaster, $errorMessage);
        }

        return [
            'done' => false,
            'error' => $errorMessage,
            'error_type' => 'no_response',
            'audit_detail' => '',
        ];
    }

    [$parsedFields, $parsedFieldCount] = aiProfileParseResponseFields((string)$buffer);
    if ($parsedFieldCount === 0) {
        $errorMessage = 'The LLM response did not contain the expected profile fields.';
        if ($source === 'auto') {
            aiProfileStampGenerationFailure($currentNpcData, $npcMaster, $errorMessage);
        }

        return [
            'done' => false,
            'error' => $errorMessage,
            'error_type' => 'parse_error',
            'raw_length' => strlen((string)$buffer),
        ];
    }

    $attempt = $source === 'auto' && isset($options['autofill_job_id'])
        ? ['id' => (int) $currentNpcData['id'], 'job' => $options['autofill_job_id']] : null;
    if (!saveDynamicProfileUpdates($name, $parsedFields, $db, false, $source, $attempt)) {
        return [
            'done' => false,
            'error' => 'The generated profile could not be saved.',
            'error_type' => 'save_failed',
        ];
    }

    Logger::info("AI Profile Generation: Successfully generated profile for NPC '{$name}' with {$parsedFieldCount} fields");

    return [
        'done' => true,
        'fields_updated' => $parsedFieldCount,
        'npc_name' => $name,
        'events_used' => count($selectedEvents),
        'source' => $source,
        'last_ts' => $last_ts,
        'profile_fields' => array_keys(array_filter($parsedFields, function ($value) {
            return trim((string)$value) !== '';
        })),
    ];
}
