<?php

declare(strict_types=1);

namespace Synth\Tests\PromptManager;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Synth\Bootstrap;
use Synth\Drivers\Llm\Drivers\GoogleOpenAiJsonDriver;
use Synth\Drivers\Llm\Drivers\OpenRouterJsonDriver;
use Synth\Managers\ContextManager\NpcPerception;
use Synth\Managers\DialogueManager\DialogueManager;
use Synth\Managers\DialogueManager\ReplySentences;
use Synth\Managers\DialogueManager\TurnCallBuilder;
use Synth\Managers\DialogueManager\TurnContext;
use Synth\Managers\PromptManager\TurnPromptBuilder;
use Synth\Managers\PromptManager\TurnSystemPrompt;

require_once dirname(__DIR__, 2) . '/lib/legacy_logger.php';
require_once dirname(__DIR__, 2) . '/managers/ActionsManager/Native/synth_combat_target.php';
require_once dirname(__DIR__, 2) . '/managers/PromptManager/Native/synth_equipment_prompt.php';
require_once dirname(__DIR__, 2) . '/managers/PromptManager/Native/prompt_composition.php';
require_once dirname(__DIR__, 2) . '/managers/PromptManager/Native/chat_text.php';
require_once dirname(__DIR__, 2) . '/managers/MessageHandler/Native/synth_protocol_state.php';
require_once dirname(__DIR__, 2) . '/drivers/llm/Drivers/GoogleOpenAiJsonDriver.php';
require_once dirname(__DIR__, 2) . '/drivers/llm/Drivers/OpenRouterJsonDriver.php';

/**
 * Verifies SYNTH P6-PROMPT-PERF (CHIM 4 Dialogue Server Pre-LLM, Equipment Bloat,
 * 2-System-Message Prompt Caching, Memoization & Chunker/Schema Ordering Parity).
 */
final class PromptPerfParityTest extends TestCase
{
    protected function tearDown(): void
    {
        synth_protocol_reset_context_cache();
        Bootstrap::forget('SYNTH_NAME');
        Bootstrap::forget('PLAYER_NAME');
        Bootstrap::forget('EMOTEMOODS');
        Bootstrap::forget('FUNC_LIST');
        Bootstrap::forget('FEATURES');
        Bootstrap::forget('use_emotions_expression');
        Bootstrap::forget('LANG_LLM_XTTS');
        Bootstrap::forget('LLM_LANG');
        Bootstrap::forget('responseTemplate');
        Bootstrap::forget('structuredOutputTemplate');
        Bootstrap::forget('SYNTH_REQUEST_EVENT');
        Bootstrap::forget('SYNTH_NO_EXAMPLES');
        Bootstrap::forget('CONNECTOR');
        Bootstrap::forget('CURRENT_CONNECTOR');
        Bootstrap::forget('SYNTH_CORE_CURRENT_CONNECTOR_DATA');
        Bootstrap::forget('SYNTH_EVENT_COMMENT_SPEAKER');
        Bootstrap::forget('DEBUG_DATA');
        parent::tearDown();
    }

    // -------------------------------------------------------------------------
    // 1. Compact Equipment Prompt, Caps, Target Names-Only/Dedup & Single Copy
    // -------------------------------------------------------------------------

    public function testEquipmentPromptCapsItemsAndCharsAndKeepsTargetNamesOnlyAndDeduped(): void
    {
        $player = [
            'form_id' => '0x00000014',
            'origin_plugin' => 'Fallout4.esm',
            'playthrough_id' => 'save-p6',
            'display_name' => 'Nate',
        ];
        $target = [
            'form_id' => '0x00002F1F',
            'origin_plugin' => 'Fallout4.esm',
            'playthrough_id' => 'save-p6',
            'display_name' => 'Piper',
        ];

        // 12 equipped player items (1 weapon + 11 worn) -> capped at 8, weapon first.
        $playerInventory = [
            [
                'form_id' => '0x000DF42E',
                'origin_plugin' => 'Fallout4.esm',
                'display_name' => 'Wasteland Whisper',
                'form_type' => 43,
                'equipped' => true,
                'mod_form_ids' => ['0x001483F8', '0x00148420'], // suppressed, recon scope
            ],
        ];
        for ($i = 1; $i <= 11; $i++) {
            $playerInventory[] = [
                'form_id' => sprintf('0x0001%04X', $i),
                'origin_plugin' => 'Fallout4.esm',
                'display_name' => $i === 1 ? 'Vault 111 Jumpsuit' : "Wasteland Gear Piece {$i}",
                'form_type' => 29,
                'equipped' => true,
            ];
        }

        $targetInventory = [
            [
                'form_id' => '0x00004822',
                'origin_plugin' => 'Fallout4.esm',
                'display_name' => '10mm Pistol',
                'form_type' => 43,
                'equipped' => true,
            ],
            [
                'form_id' => '0x0009F252',
                'origin_plugin' => 'Fallout4.esm',
                'display_name' => 'Red Leather Trench Coat',
                'form_type' => 29,
                'equipped' => true,
            ],
        ];

        $states = [
            ['actor' => $player, 'inventory' => $playerInventory, 'inventory_observation' => 'complete', 'weapon_drawn' => true],
            ['actor' => $target, 'inventory' => $targetInventory, 'inventory_observation' => 'complete', 'weapon_drawn' => false],
        ];

        $lookupCalls = [];
        $longDescription = str_repeat('Heavy pre-war ballistic plating with reinforced stitching and weathered canvas trim. ', 6);
        $descLookup = static function (string $formId, string $plugin) use (&$lookupCalls, $longDescription): string {
            $lookupCalls[] = $formId . '|' . $plugin;
            return $longDescription;
        };

        $prompt = synth_protocol_equipment_prompt($states, $player, $target, $descLookup);

        // Must be compact lines, NOT verbose XML with form_id/plugin attributes or 700-char boilerplate.
        self::assertStringContainsString('<current_observed_equipment>', $prompt);
        self::assertStringNotContainsString('form_id=', $prompt);
        self::assertStringNotContainsString('plugin=', $prompt);
        self::assertStringNotContainsString('<worn_item', $prompt);
        self::assertStringNotContainsString('<actor role=', $prompt);
        self::assertStringNotContainsString('CheckInventory searches your own inventory', $prompt);

        // Capped at 8 player items (lookup never called for target OR items 9..12!).
        self::assertCount(8, $lookupCalls);
        self::assertStringContainsString('Wasteland Whisper [suppressed, recon scope]', $prompt);
        self::assertStringContainsString('Vault 111 Jumpsuit', $prompt);
        self::assertStringContainsString('Attire: Wearing blue-and-gold Vault 111 jumpsuit.', $prompt);
        self::assertStringNotContainsString('Wasteland Gear Piece 8', $prompt);
        self::assertStringNotContainsString('Wasteland Gear Piece 11', $prompt);

        // Target is names-only (zero descriptions attached to target items).
        self::assertStringContainsString('- Piper (speaker, weapon stowed): 10mm Pistol; Red Leather Trench Coat', $prompt);
        self::assertStringNotContainsString('10mm Pistol (', $prompt);

        // Each actor line stays within the 1,600-char CHIM 4 cap, and each description within 160 chars.
        self::assertMatchesRegularExpression('/\([^)]{1,160}…\)/u', $prompt);
        foreach (explode("\n", $prompt) as $line) {
            if (str_starts_with($line, '- Nate')) {
                self::assertLessThanOrEqual(SYNTH_EQUIPMENT_MAX_CHARS_PER_ACTOR, mb_strlen($line, 'UTF-8'));
            }
        }

        // Omitting target items already listed as equipped in <inventory>:
        $inventoryWithPistol = "<inventory>\n- 10mm Pistol (equipped)\n</inventory>";
        $dedupedOne = synth_protocol_equipment_prompt($states, $player, $target, null, null, $inventoryWithPistol);
        self::assertStringContainsString('- Piper (speaker, weapon stowed): Red Leather Trench Coat', $dedupedOne);
        self::assertStringNotContainsString('10mm Pistol', $dedupedOne);

        // When ALL target equipped items are already shown as equipped in <inventory>, target line is omitted entirely.
        $inventoryWithAll = "<inventory>\n- `00004822:10mm Pistol` (1) [equipped]\n- Red Leather Trench Coat (equipped)\n</inventory>";
        $dedupedAll = synth_protocol_equipment_prompt($states, $player, $target, null, null, $inventoryWithAll);
        self::assertStringNotContainsString('- Piper', $dedupedAll);
        self::assertStringContainsString('- Nate', $dedupedAll);
    }

    public function testTurnCallBuilderDoesNotDuplicateEquipmentObserverMessage(): void
    {
        Bootstrap::set('CURRENT_CONNECTOR', 'openrouterjson');
        Bootstrap::set('SYNTH_NAME', 'Piper');
        Bootstrap::set('PLAYER_NAME', 'Nate');
        Bootstrap::set('SYNTH_REQUEST_EVENT', [
            'json' => [
                'protocol_version' => 2,
                'type' => 'input_text',
                'payload' => ['text' => 'What am I holding?'],
            ],
        ]);

        $gameRequest = ['inputtext', 1000, 5000000, 'Nate: What am I holding?'];
        $inventoryPromptText = '';
        $turn = new TurnContext(new \stdClass(), $gameRequest, Bootstrap::requestEvent()['json'], null, false, $inventoryPromptText, microtime(true));

        $systemPrompt = new TurnSystemPrompt();
        $systemPrompt->head = [['role' => 'system', 'content' => '# Roleplay Instructions\nStay in character.\n\n# Character\nPiper Wright.']];
        $systemPrompt->compactHistoryMessage = ['role' => 'user', 'content' => "# Conversation History\n\n- Nate: Hi Piper."];
        $systemPrompt->volatileSystemPrompt = "# World\n- Time: 10:00 AM\n\n# Current Observed Equipment\n- Nate (player, weapon held): 10mm Pistol";
        $systemPrompt->promptCompositionSections = [];
        $systemPrompt->turnActorStates = [];
        $systemPrompt->equipmentActorStates = [];
        $systemPrompt->equipmentPrompt = "\n\n<current_observed_equipment>\n- Nate (player, weapon held): 10mm Pistol\n</current_observed_equipment>";
        $systemPrompt->playerIdentity = ['display_name' => 'Nate'];
        $systemPrompt->targetIdentity = ['display_name' => 'Piper'];

        $request = 'Reply as Piper.';
        $messages = TurnCallBuilder::build($turn, $systemPrompt, [], [], $request, 'user');

        // Verify exact 2-system-message layout:
        // messages[0] = stable prefix, messages[1] = history, messages[2] = volatile system, then prompt + player input.
        self::assertSame('system', $messages[0]['role']);
        self::assertStringNotContainsString('Current Observed Equipment', $messages[0]['content']);
        self::assertStringNotContainsString('10:00 AM', $messages[0]['content']);

        self::assertSame('user', $messages[1]['role']);
        self::assertStringContainsString('Conversation History', $messages[1]['content']);

        self::assertSame('system', $messages[2]['role']);
        self::assertStringContainsString('Current Observed Equipment', $messages[2]['content']);
        self::assertStringContainsString('10:00 AM', $messages[2]['content']);

        // Current observed equipment MUST appear exactly ONCE across all messages (no duplicate observer message!).
        $equipmentCount = 0;
        $systemCount = 0;
        foreach ($messages as $msg) {
            if (($msg['role'] ?? '') === 'system') {
                $systemCount++;
            }
            if (str_contains((string) ($msg['content'] ?? ''), 'Current Observed Equipment')
                || str_contains((string) ($msg['content'] ?? ''), 'current_observed_equipment')) {
                $equipmentCount++;
            }
        }
        self::assertSame(2, $systemCount, 'Expected exactly 2 system messages (stable prefix + post-history volatile)');
        self::assertSame(1, $equipmentCount, 'Equipment observation must appear exactly once, never duplicated');
        self::assertSame('Nate: What am I holding?', end($messages)['content']);
    }

    // -------------------------------------------------------------------------
    // 2. Stable Prefix Across Turns, Zero Shuffle Jitter & OpenRouter Guard
    // -------------------------------------------------------------------------

    public function testExtractVolatileCharacterBlocksKeepsStaticPrefixIdenticalAcrossTurns(): void
    {
        $turn1Bio = "\n<basic_summary>\nPiper Wright, journalist.\n</basic_summary>\n\n<activity>\n#Activity\nStanding near Publick Occurrences.\n</activity>\n\n<condition>\n#Condition\n  - Health: Near full health\n</condition>\n\n<speech_style>\nSharp and inquisitive.\n</speech_style>";
        $turn2Bio = "\n<basic_summary>\nPiper Wright, journalist.\n</basic_summary>\n\n<activity>\n#Activity\nWalking through Diamond City market.\n</activity>\n\n<condition>\n#Condition\n  - Health: Wounded\n</condition>\n\n<speech_style>\nSharp and inquisitive.\n</speech_style>";

        [$static1, $volatile1] = TurnPromptBuilder::extractVolatileCharacterBlocks($turn1Bio);
        [$static2, $volatile2] = TurnPromptBuilder::extractVolatileCharacterBlocks($turn2Bio);

        self::assertSame($static1, $static2, 'Static character prefix must be byte-identical when activity/condition change');
        self::assertStringNotContainsString('<activity>', $static1);
        self::assertStringNotContainsString('<condition>', $static1);
        self::assertStringContainsString('Standing near Publick Occurrences.', $volatile1);
        self::assertStringContainsString('Walking through Diamond City market.', $volatile2);
        self::assertStringContainsString('Wounded', $volatile2);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testOpenRouterDriverInsertsExamplesOnlyOnceAndIgnoresVolatileSystemForWebSearch(): void
    {
        ini_set('error_log', '/dev/null');
        ob_start();
        try {
            Bootstrap::set('DBDRIVER', 'postgresql');
            Bootstrap::set('db', new class {
                public function insert($table, $data): bool
                {
                    return true;
                }
            });
            Bootstrap::set('SYNTH_NAME', 'Piper');
            Bootstrap::set('PLAYER_NAME', 'Nate');
            Bootstrap::set('SYNTH_NO_EXAMPLES', false);
            Bootstrap::set('FUNCTIONS_ARE_ENABLED', false);
            Bootstrap::set('responseTemplate', ['character' => 'Piper', 'mood' => 'default', 'message' => 'dialogue']);
            Bootstrap::set('CONNECTOR', [
                'openrouterjson' => [
                    'model' => 'openai/gpt-4o-mini',
                    'url' => 'http://127.0.0.1:1/unreachable',
                    'API_KEY' => 'test-key',
                    'ENFORCE_JSON' => false,
                    'temperature' => 0.7,
                    'presence_penalty' => 0.0,
                    'frequency_penalty' => 0.0,
                    'repetition_penalty' => 0.0,
                    'top_p' => 1.0,
                    'min_p' => 0.0,
                    'top_a' => 0.0,
                    'top_k' => 0,
                    'MAX_TOKENS_MEMORY' => 256,
                ],
            ]);

            // Subclass OpenRouterJsonDriver to capture the prepared payload without performing HTTP I/O.
            $driver = new class extends OpenRouterJsonDriver {
                public ?array $capturedData = null;
                public bool $logExistedBeforeSend = false;

                public function send($url, $context)
                {
                    $this->capturedData = Bootstrap::config('DEBUG_DATA')['full'] ?? null;
                    $this->logExistedBeforeSend = $this->_pendingContextLog !== null;
                    $fp = fopen('php://memory', 'r+');
                    fwrite($fp, "data: [DONE]\n\n");
                    rewind($fp);
                    return $fp;
                }

                public function getHttpStatusCode()
                {
                    return 200;
                }

                protected function flushContextSentLog(): void
                {
                    // Avoid writing to repo log/ directory during unit tests.
                    $this->_pendingContextLog = null;
                }
            };

            $messages = [
                ['role' => 'system', 'content' => 'STABLE_PREFIX_ROLEPLAY_AND_BIO'],
                ['role' => 'user', 'content' => 'Nate: Earlier question about Diamond City.'],
                // Volatile post-history system message positioned near the end (inside n_ctxsize-6..n_ctxsize-2).
                ['role' => 'system', 'content' => 'VOLATILE_WORLD_STATE: search online for news in Diamond City'],
                ['role' => 'user', 'content' => 'Nate: What do you think?'],
            ];

            $driver->open($messages, ['MAX_TOKENS' => 256]);
            $driver->close();
        } finally {
            ob_end_clean();
        }

        self::assertTrue($driver->logExistedBeforeSend, 'context_sent_to_llm.log must be deferred until after send(), not written synchronously before HTTP open');
        self::assertIsArray($driver->capturedData);
        $sentMessages = $driver->capturedData['messages'] ?? [];

        // Count how many times the example assistant reply ("What are you looking at?") appears: MUST be 1, right after messages[0]!
        $exampleHits = 0;
        $systemPositions = [];
        foreach ($sentMessages as $idx => $msg) {
            if (($msg['role'] ?? '') === 'system') {
                $systemPositions[] = $idx;
            }
            if (str_contains((string) ($msg['content'] ?? ''), 'What are you looking at?')) {
                $exampleHits++;
            }
        }
        self::assertSame(1, $exampleHits, 'Context examples must only be inserted once after messages[0], never after the 2nd system message');
        self::assertCount(2, $systemPositions, 'Both stable and post-history volatile system messages must be preserved');
        self::assertSame(0, $systemPositions[0]);
        self::assertGreaterThan(2, $systemPositions[1], 'Volatile system message must stay after examples and history');
        self::assertStringNotContainsString(':online', (string) ($driver->capturedData['model'] ?? ''), 'Volatile system message must never trigger :online websearch');
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testGoogleOpenAiJsonDriverPreservesLeadingSystemAndRewritesVolatileSystemWithoutWarnings(): void
    {
        ini_set('error_log', '/dev/null');
        $logPath = dirname(__DIR__, 2) . '/log/context_sent_to_llm.log';
        $hadLog = is_file($logPath);
        $priorLogSize = $hadLog ? (int) filesize($logPath) : 0;

        $unexpectedWarnings = [];
        set_error_handler(static function (int $severity, string $message) use (&$unexpectedWarnings): bool {
            if (str_contains($message, 'Request to google_openaijson connector failed:')) {
                return true;
            }
            $unexpectedWarnings[] = $message;
            return true;
        });

        ob_start();
        try {
            Bootstrap::set('DBDRIVER', 'postgresql');
            Bootstrap::set('db', null);
            Bootstrap::set('SYNTH_NAME', 'Piper');
            Bootstrap::set('PLAYER_NAME', 'Nate');
            Bootstrap::set('SYNTH_PERS', 'Piper Wright, journalist.');
            Bootstrap::set('FUNCTIONS_ARE_ENABLED', false);
            Bootstrap::set('responseTemplate', ['character' => 'Piper', 'mood' => 'default', 'message' => 'dialogue']);
            Bootstrap::set('CONNECTOR', [
                'google_openaijson' => [
                    'model' => 'gemini-2.0-flash',
                    'url' => 'php://memory',
                    'API_KEY' => 'test-key',
                    'max_tokens' => 256,
                    'temperature' => 0.7,
                    'top_p' => 0.95,
                ],
            ]);

            $driver = new GoogleOpenAiJsonDriver();
            $messages = [
                ['role' => 'system', 'content' => 'STABLE_PREFIX_ROLEPLAY_AND_BIO'],
                ['role' => 'user', 'content' => 'Nate: Earlier question about Diamond City.'],
                ['role' => 'system', 'content' => 'VOLATILE_WORLD_STATE'],
                ['role' => 'user', 'content' => 'Nate: What do you think?'],
            ];

            $driver->open($messages, ['MAX_TOKENS' => 256]);
        } finally {
            ob_end_clean();
            restore_error_handler();
            if ($hadLog) {
                $fh = @fopen($logPath, 'c+');
                if (is_resource($fh)) {
                    ftruncate($fh, $priorLogSize);
                    fclose($fh);
                }
            } elseif (is_file($logPath)) {
                @unlink($logPath);
            }
        }

        self::assertSame([], $unexpectedWarnings, 'GoogleOpenAiJsonDriver::open() must not emit PHP warnings such as undefined $pb["system"]');

        $sentData = Bootstrap::config('DEBUG_DATA')['full'] ?? null;
        self::assertIsArray($sentData);
        $sentMessages = $sentData['messages'] ?? [];
        self::assertNotEmpty($sentMessages);

        // Leading messages[0] MUST remain role=system with the stable prefix.
        self::assertSame('system', $sentMessages[0]['role'] ?? null);
        self::assertSame('STABLE_PREFIX_ROLEPLAY_AND_BIO', $sentMessages[0]['content'] ?? null);

        // Only 1 system role message overall; volatile 2nd system message is rewritten to user data.
        $systemCount = 0;
        $foundVolatileUser = false;
        foreach ($sentMessages as $msg) {
            if (($msg['role'] ?? '') === 'system') {
                $systemCount++;
            }
            if (($msg['role'] ?? '') === 'user' && str_contains((string) ($msg['content'] ?? ''), "[Live Scene Context]\nVOLATILE_WORLD_STATE")) {
                $foundVolatileUser = true;
            }
        }
        self::assertSame(1, $systemCount, 'GoogleOpenAiJsonDriver must emit exactly 1 leading system message');
        self::assertTrue($foundVolatileUser, 'Volatile post-history system message must be rewritten to [Live Scene Context] user data');
    }

    public function testZeroShuffleCallsInPromptAndSchemaBuilders(): void
    {
        $worldStateSource = (string) file_get_contents(dirname(__DIR__, 2) . '/managers/ContextManager/Native/data_world_state.php');
        $jsonResponseSource = (string) file_get_contents(dirname(__DIR__, 2) . '/managers/MessageHandler/Native/json_response.php');
        self::assertStringNotContainsString('shuffle(', $worldStateSource);
        self::assertStringNotContainsString('shuffle(', $jsonResponseSource);
    }

    // -------------------------------------------------------------------------
    // 3. Memoization, Invalidation & NpcPerception Budget
    // -------------------------------------------------------------------------

    public function testEquipmentPromptPreservesIconicAttirePastCapAndDedupsTargetBeforeCap(): void
    {
        $player = [
            'form_id' => '0x00000014',
            'origin_plugin' => 'Fallout4.esm',
            'playthrough_id' => 'save-p6',
            'display_name' => 'Nate',
        ];
        $target = [
            'form_id' => '0x00002F1F',
            'origin_plugin' => 'Fallout4.esm',
            'playthrough_id' => 'save-p6',
            'display_name' => 'Piper',
        ];

        // 10 equipped player items where iconic Vault 111 Jumpsuit sits at index 10 (beyond the 8-item cap).
        $playerInventory = [
            ['form_id' => '0x00004822', 'origin_plugin' => 'Fallout4.esm', 'display_name' => '10mm Pistol', 'form_type' => 43, 'equipped' => true],
        ];
        for ($i = 1; $i <= 8; $i++) {
            $playerInventory[] = [
                'form_id' => sprintf('0x0002%04X', $i),
                'origin_plugin' => 'Fallout4.esm',
                'display_name' => "Layered Armor Piece {$i}",
                'form_type' => 29,
                'equipped' => true,
            ];
        }
        $playerInventory[] = [
            'form_id' => '0x0001EE7C',
            'origin_plugin' => 'Fallout4.esm',
            'display_name' => 'Vault 111 Jumpsuit',
            'form_type' => 29,
            'equipped' => true,
        ];

        // 9 equipped target items; items 1 and 2 are already listed as equipped in <inventory>,
        // so deduplication BEFORE capping at 8 must preserve item #9!
        $targetInventory = [];
        for ($i = 1; $i <= 9; $i++) {
            $targetInventory[] = [
                'form_id' => sprintf('0x0003%04X', $i),
                'origin_plugin' => 'Fallout4.esm',
                'display_name' => "Target Gear {$i}",
                'form_type' => 29,
                'equipped' => true,
            ];
        }

        $states = [
            ['actor' => $player, 'inventory' => $playerInventory, 'inventory_observation' => 'complete', 'weapon_drawn' => true],
            ['actor' => $target, 'inventory' => $targetInventory, 'inventory_observation' => 'complete', 'weapon_drawn' => false],
        ];
        $inventoryPrompt = "<inventory>\n- Target Gear 1 (equipped)\n- Target Gear 2 (equipped)\n</inventory>";

        $prompt = synth_protocol_equipment_prompt($states, $player, $target, null, null, $inventoryPrompt);

        // Player keeps the iconic Vault 111 Jumpsuit attire cue even though 9 armor/weapon items preceded it!
        self::assertStringContainsString('Attire: Wearing blue-and-gold Vault 111 jumpsuit.', $prompt);
        // Target omitted items 1 and 2 BEFORE slicing to 8, so Target Gear 9 survived!
        self::assertStringNotContainsString('Target Gear 1', $prompt);
        self::assertStringNotContainsString('Target Gear 2', $prompt);
        self::assertStringContainsString('Target Gear 9', $prompt);
    }

    public function testProtocolContextCacheKeyWeakMapNonCachingAndInvalidation(): void
    {
        self::assertSame(150, NpcPerception::MAX_TIMEOUT_MS);

        $db1 = new \stdClass();
        $db2 = new \stdClass();
        $eventA = [
            'protocol_version' => 2,
            'session_id' => 'sess-1',
            'generation' => 1,
            'context_sequence' => 42,
            'type' => 'input_text',
            'request_id' => 'req-1',
            'turn_id' => 'turn-1',
            'payload' => ['control' => ['mode' => 'STANDARD'], 'text' => 'Hello Piper'],
            'capabilities' => ['dialogue.conversation'],
        ];
        $eventB = $eventA;
        $eventB['context_sequence'] = 43;

        $keyA1 = synth_protocol_context_cache_key($db1, $eventA);
        $keyA2 = synth_protocol_context_cache_key($db1, $eventA);
        $keyB = synth_protocol_context_cache_key($db1, $eventB);

        self::assertNotNull($keyA1);
        self::assertSame($keyA1, $keyA2);
        self::assertNotSame($keyA1, $keyB);

        // Changing SYNTH_EVENT_COMMENT_SPEAKER (including owner) changes the cache key.
        Bootstrap::set('SYNTH_EVENT_COMMENT_SPEAKER', ['request_id' => 'req-1', 'identity' => ['form_id' => '0x00002F1F'], 'owner' => $eventA]);
        $keyWithSpeakerA = synth_protocol_context_cache_key($db1, $eventA);
        Bootstrap::set('SYNTH_EVENT_COMMENT_SPEAKER', ['request_id' => 'req-1', 'identity' => ['form_id' => '0x00002F1F'], 'owner' => $eventB]);
        $keyWithSpeakerB = synth_protocol_context_cache_key($db1, $eventA);
        self::assertNotSame($keyA1, $keyWithSpeakerA);
        self::assertNotSame($keyWithSpeakerA, $keyWithSpeakerB);
        Bootstrap::forget('SYNTH_EVENT_COMMENT_SPEAKER');

        // Rechat and action_result composite contexts must NEVER be cached.
        $rechatEvent = $eventA;
        $rechatEvent['type'] = 'trigger';
        $rechatEvent['payload'] = ['kind' => 'rechat'];
        self::assertNull(synth_protocol_context_cache_key($db1, $rechatEvent));

        $actionResultEvent = $eventA;
        $actionResultEvent['type'] = 'action_result';
        self::assertNull(synth_protocol_context_cache_key($db1, $actionResultEvent));

        // WeakMap isolates distinct DB objects without recyclable spl_object_id keys.
        synth_protocol_reset_context_cache();
        Bootstrap::set('SYNTH_REQUEST_EVENT', ['json' => $eventA]);
        $map = synth_protocol_context_cache_map();
        self::assertInstanceOf(\WeakMap::class, $map);
        $map[$db1] = [
            'current_context' => [],
            'prompt_snapshot' => [$keyA1 => ['world' => ['location' => 'Diamond City']]],
        ];

        self::assertSame(['world' => ['location' => 'Diamond City']], synth_protocol_prompt_snapshot($db1));
        self::assertFalse(isset($map[$db2]), 'WeakMap cache for db1 must never leak to db2');

        // Freeing $db1 drops its WeakMap entry automatically (no spl_object_id reuse bug).
        unset($db1);
        self::assertCount(0, $map);

        synth_protocol_reset_context_cache();
        self::assertCount(0, synth_protocol_context_cache_map());
    }

    public function testMiniMePrefetchRaiiDestructorAndMemoryRecallMismatchCleanup(): void
    {
        // RAII MiniMePrefetch automatically closes its curl_multi handle when destructed.
        $closedCount = 0;
        $multi = curl_multi_init();
        $handle = curl_init('http://127.0.0.1:1/embed');
        curl_multi_add_handle($multi, $handle);
        $prefetch = new \Synth\Managers\MemoryManager\MiniMe\MiniMePrefetch(
            $multi,
            ['embed' => $handle],
            new \ArrayObject(['embed' => '']),
            ['embed' => hrtime(true)],
            ['embed'],
            'Remember Sanctuary Hills?',
            true,
            static function () use (&$closedCount): void {
                $closedCount++;
            }
        );
        self::assertFalse($prefetch->isClosed());
        unset($prefetch);
        self::assertSame(1, $closedCount, 'MiniMePrefetch::__destruct() must abort/close curl handles automatically');

        // MemoryRecall::search() must clear and abort an unconsumed prefetch on early return / mismatch.
        $aborted = 0;
        $m2 = curl_multi_init();
        $p2 = new \Synth\Managers\MemoryManager\MiniMe\MiniMePrefetch(
            $m2,
            [],
            new \ArrayObject([]),
            [],
            [],
            'Different query',
            true,
            static function () use (&$aborted): void {
                $aborted++;
            }
        );
        \Synth\Managers\MemoryManager\MemoryRecall::registerPrefetchForTest('req-1', 'Different query', true, $p2);
        self::assertTrue(\Synth\Managers\MemoryManager\MemoryRecall::hasPendingPrefetch());

        // Trigger early-return (disabled) search -> must abort & clear pending prefetch.
        Bootstrap::forget('SYNTH_CLAIMED_REQUEST');
        \Synth\Managers\MemoryManager\MemoryRecall::search('Unrelated query', 'Piper', 0, false);
        self::assertFalse(\Synth\Managers\MemoryManager\MemoryRecall::hasPendingPrefetch());
        self::assertTrue($p2->isClosed());
        self::assertSame(1, $aborted);
    }

    // -------------------------------------------------------------------------
    // 4. Chunker 15 / 120 / 200 / 30 Parity & JSON Schema Ordering
    // -------------------------------------------------------------------------

    public function testChunkerThresholdsAndClauseCuttingMatchChim4(): void
    {
        self::assertSame(15, ReplySentences::FIRST_LINE_MIN_CHARS);
        self::assertSame(120, ReplySentences::LATER_LINE_MIN_CHARS);
        self::assertSame(200, ReplySentences::MAX_SENTENCE_CHARS);
        self::assertSame(30, ReplySentences::MIN_CUT_CHARS);

        // Line 1 holds a short opener (<15 chars) until the next sentence brings it >= 15 chars.
        $buf = 'Hey! Stay sharp out here. Watch the rooftops.';
        $first = DialogueManager::takeSentences($buf, false, true);
        self::assertSame(['Hey! Stay sharp out here.'], $first);
        self::assertSame('Watch the rooftops.', $buf);

        // Line 1 mid-stream ($final = false, $firstLine = true) cuts an oversized (>200 char) sentence at >= 30 chars.
        $line1Long = 'Well, listen carefully because the raiders up near Corvega have been watching the northern road for days, '
            . 'and if we cut through the ruins by the river after dusk; we can slip right past their lookout towers without firing a shot';
        self::assertGreaterThan(200, mb_strlen($line1Long, 'UTF-8'));
        $line1Buf = $line1Long;
        $line1Cut = DialogueManager::takeSentences($line1Buf, false, true);
        self::assertCount(1, $line1Cut, 'Line 1 must mid-stream clause-cut when exceeding 200 chars');
        self::assertGreaterThanOrEqual(30, mb_strlen($line1Cut[0], 'UTF-8'));
        self::assertLessThanOrEqual(200, mb_strlen($line1Cut[0], 'UTF-8'));
        self::assertNotSame('', trim($line1Buf));

        // Unspaced em-dash (—) and en-dash (–) are valid clause cuts without requiring a following space.
        $emDashSentence = 'Listen closely because the Diamond City guards have been doubling their patrols along the wall—nobody gets through the main gate without a signed pass from Mayor McDonough these days and even traders wait for hours outside.';
        self::assertGreaterThan(200, mb_strlen($emDashSentence, 'UTF-8'));
        $emCut = ReplySentences::clauseCutPosition($emDashSentence);
        self::assertNotNull($emCut);
        self::assertStringEndsWith('—', substr($emDashSentence, 0, $emCut));

        // Later lines accumulate until >= 120 chars (up to 200 chars).
        $laterBuf = 'First short follow-up sentence. Second short follow-up sentence. Third short follow-up sentence that pushes us past one hundred twenty characters cleanly. Final trailing fragment';
        $later = DialogueManager::takeSentences($laterBuf, false, false);
        self::assertCount(1, $later);
        self::assertGreaterThanOrEqual(120, mb_strlen($later[0], 'UTF-8'));
        self::assertLessThanOrEqual(200, mb_strlen($later[0], 'UTF-8'));

        // Oversized (>200 char) sentence cuts at ,;:—– leaving >= 30 chars (never cutting at leading "Well,").
        $longSentence = 'Well, listen carefully because the raiders up near Corvega have been watching the northern road for days, '
            . 'and if we cut through the ruins by the river after dusk; we can slip right past their lookout towers without firing a single shot at all.';
        self::assertGreaterThan(200, mb_strlen($longSentence, 'UTF-8'));
        $cut = ReplySentences::clauseCutPosition($longSentence);
        self::assertNotNull($cut);
        $beforeCut = substr($longSentence, 0, $cut);
        self::assertGreaterThanOrEqual(30, mb_strlen($beforeCut, 'UTF-8'));
        self::assertLessThanOrEqual(200, mb_strlen($beforeCut, 'UTF-8'));
        self::assertNotSame('Well,', trim($beforeCut));

        $streamChunks = split_sentences_stream($longSentence);
        self::assertGreaterThanOrEqual(2, count($streamChunks));
        self::assertLessThanOrEqual(200, mb_strlen($streamChunks[0], 'UTF-8'));
        self::assertGreaterThanOrEqual(30, mb_strlen($streamChunks[0], 'UTF-8'));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testJsonSchemaAndResponseTemplatePlaceMoodAndEmotionsBeforeMessageDeterministically(): void
    {
        ini_set('error_log', '/dev/null');
        Bootstrap::set('DBDRIVER', 'postgresql');
        Bootstrap::set('db', new \stdClass());
        ob_start();
        try {
            require_once dirname(__DIR__, 2) . '/managers/MessageHandler/Native/json_response.php';
        } finally {
            ob_end_clean();
        }
        Bootstrap::set('SYNTH_NAME', 'Piper');
        Bootstrap::set('PLAYER_NAME', 'Nate');
        Bootstrap::set('EMOTEMOODS', 'default,happy,angry,sarcastic,worried');
        Bootstrap::set('FUNC_LIST', ['Inspect', 'Follow', 'Talk']);
        Bootstrap::set('use_emotions_expression', true);

        // Default mode (JSON_DIALOGUE_FORMAT_REORDER = false):
        Bootstrap::set('FEATURES', ['MISC' => ['JSON_DIALOGUE_FORMAT_REORDER' => false]]);
        setResponseTemplate();
        $tpl1 = Bootstrap::config('responseTemplate');
        setResponseTemplate();
        $tpl2 = Bootstrap::config('responseTemplate');
        self::assertSame($tpl1, $tpl2, 'responseTemplate must be deterministic (zero shuffle jitter)');
        $keys = array_keys($tpl1);
        self::assertLessThan(array_search('message', $keys, true), array_search('mood', $keys, true));
        self::assertLessThan(array_search('message', $keys, true), array_search('emotion', $keys, true));
        self::assertLessThan(array_search('message', $keys, true), array_search('emotion_intensity', $keys, true));

        // Reorder mode (JSON_DIALOGUE_FORMAT_REORDER = true): mood/emotion/emotion_intensity STILL precede message!
        Bootstrap::set('FEATURES', ['MISC' => ['JSON_DIALOGUE_FORMAT_REORDER' => true]]);
        setResponseTemplate();
        $reorderedKeys = array_keys(Bootstrap::config('responseTemplate'));
        self::assertLessThan(array_search('message', $reorderedKeys, true), array_search('mood', $reorderedKeys, true));
        self::assertLessThan(array_search('message', $reorderedKeys, true), array_search('emotion', $reorderedKeys, true));
        self::assertLessThan(array_search('message', $reorderedKeys, true), array_search('emotion_intensity', $reorderedKeys, true));

        // Structured output JSON schema: deterministic & mood/emotion/emotion_intensity precede message in properties and required!
        setStructuredOutputTemplate();
        $schema1 = Bootstrap::config('structuredOutputTemplate');
        setStructuredOutputTemplate();
        $schema2 = Bootstrap::config('structuredOutputTemplate');
        self::assertSame($schema1, $schema2, 'structuredOutputTemplate must be deterministic (zero shuffle jitter)');

        $propKeys = array_keys($schema1['json_schema']['schema']['properties']);
        $reqKeys = $schema1['json_schema']['schema']['required'];
        foreach ([$propKeys, $reqKeys] as $keyList) {
            self::assertLessThan(array_search('message', $keyList, true), array_search('mood', $keyList, true));
            self::assertLessThan(array_search('message', $keyList, true), array_search('emotion', $keyList, true));
            self::assertLessThan(array_search('message', $keyList, true), array_search('emotion_intensity', $keyList, true));
        }
        self::assertSame(['neutral', 'happy', 'angry', 'sarcastic', 'worried'], $schema1['json_schema']['schema']['properties']['mood']['enum']);
    }

    public function testBatchItemDescriptionResolverHonorsOverridePriorityWithoutNPlusOneQueries(): void
    {
        $rowsByUpperId = [
            '00004822' => [
                ['plugin' => 'Fallout4.esm', 'baseid' => '00004822', 'name' => '10mm Pistol', 'description' => 'Stock pistol description.', 'origin' => 'stock'],
                ['plugin' => 'Fallout4.esm', 'baseid' => '00004822', 'name' => '10mm Pistol', 'description' => 'Custom manual override description.', 'origin' => 'manual'],
            ],
            '0001EE7C' => [
                ['plugin' => 'Fallout4.esm', 'baseid' => '0001EE7C', 'name' => 'Vault 111 Jumpsuit', 'description' => 'Blue and gold vault jumpsuit.', 'origin' => 'stock'],
            ],
        ];

        $pistol = \Synth\Managers\LibraryManager\ItemDescriptionResolver::readMappedFromBatch('Fallout4.esm', '00004822', '00004822', $rowsByUpperId);
        $suit = \Synth\Managers\LibraryManager\ItemDescriptionResolver::readMappedFromBatch('Fallout4.esm', '0001EE7C', '0001EE7C', $rowsByUpperId);

        self::assertNotNull($pistol);
        self::assertSame('Custom manual override description.', $pistol['description']);
        self::assertSame('manual', $pistol['origin']);

        self::assertNotNull($suit);
        self::assertSame('Blue and gold vault jumpsuit.', $suit['description']);

        // Batch ID collection across multiple items deduplicates candidate IDs cleanly.
        $collected = \Synth\Managers\LibraryManager\ItemInstanceDescriptions::collectCandidateIds([
            [
                'display_name' => 'Wasteland Whisper',
                'form_id' => '0x000DF42E',
                'origin_plugin' => 'Fallout4.esm',
                'mod_form_ids' => ['0x001483F8', '0x00148420'],
            ],
            [
                'display_name' => 'Second Rifle',
                'form_id' => '0x000DF42E',
                'origin_plugin' => 'Fallout4.esm',
                'mod_form_ids' => ['0x001483F8'],
            ],
        ]);
        self::assertContains('001483F8', $collected);
        self::assertContains('XX1483F8', $collected);
        self::assertContains('00148420', $collected);
        self::assertSame(array_values(array_unique($collected)), $collected);
    }
}
