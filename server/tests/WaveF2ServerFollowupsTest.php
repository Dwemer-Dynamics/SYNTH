<?php

declare(strict_types=1);

namespace Synth\Tests;

use PHPUnit\Framework\TestCase;
use Synth\Bootstrap;
use Synth\Core\AdmittedTurn;
use Synth\Core\DbManager\Connectors\TTSConnector;
use Synth\Core\PlacedCharacter;
use Synth\Core\TurnRequest;
use Synth\Drivers\Llm\Drivers\OpenRouterJsonDriver;
use Synth\Drivers\Tts\NpcVoiceFallback;
use Synth\Drivers\Tts\TtsProviderRegistry;
use Synth\Lib\Logger;
use Synth\Lib\RequestBody;
use Synth\Managers\CharacterManager\FillerMedia;
use Synth\Managers\PromptManager\PromptManager;

final class WaveF2ServerFollowupsTest extends TestCase
{
    private string $tempRoot = '';

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        $serverRoot = dirname(__DIR__);
        require_once $serverRoot . '/lib/legacy_logger.php';
        require_once $serverRoot . '/core/entities/dialogue.php';
        require_once $serverRoot . '/drivers/llm/Drivers/OpenRouterJsonDriver.php';
        TtsProviderRegistry::load('pockettts');
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->tempRoot = rtrim(sys_get_temp_dir(), '/\\') . '/synth-f2-followups-' . bin2hex(random_bytes(6));
        mkdir($this->tempRoot, 0755, true);
        PromptManager::clearCommandPromptRenderState();
    }

    protected function tearDown(): void
    {
        PromptManager::clearCommandPromptRenderState();
        Logger::unsetCustomLog();
        if ($this->tempRoot !== '' && is_dir($this->tempRoot)) {
            $this->removeDirectory($this->tempRoot);
        }
        parent::tearDown();
    }

    public function testTtsSchemaEntryDetectorRequiresTypeAndDescriptionKeyAndPreservesValidAssociativeMetadata(): void
    {
        $connector = new TTSConnector();

        // Schema entries have both isset($value['type']) and array_key_exists('description', $value).
        self::assertTrue($connector->isSchemaMetadataEntry(['type' => 'select', 'values' => ['en'], 'description' => 'Language']));
        self::assertTrue($connector->isSchemaMetadataEntry(['type' => 'url', 'description' => '']));
        self::assertTrue($connector->isSchemaMetadataEntry(['type' => 'string', 'description' => null]));

        // Valid non-schema associative metadata must NOT be classified as schema descriptors.
        self::assertFalse($connector->isSchemaMetadataEntry(['type' => 'base64', 'data' => 'UklGRg==']));
        self::assertFalse($connector->isSchemaMetadataEntry(['values' => ['en', 'fr']]));
        self::assertFalse($connector->isSchemaMetadataEntry(['description' => 'Local studio note']));
        self::assertFalse($connector->isSchemaMetadataEntry(['voice_map' => ['piper' => 'piper_custom']]));
        self::assertFalse($connector->isSchemaMetadataEntry('plain-scalar'));

        $validRow = [
            'driver' => 'pockettts',
            'url' => 'http://127.0.0.1:8086',
            'metadata' => json_encode([
                'language' => 'en',
                'custom_typed_object' => ['type' => 'inline_ref', 'data' => 'keep'],
                'custom_values_object' => ['values' => ['a', 'b']],
                'custom_description_only' => ['description' => 'Keep descriptive metadata'],
            ], JSON_THROW_ON_ERROR),
        ];
        self::assertFalse($connector->isSchemaSeedRow($validRow));

        $mixedMetadata = [
            'endpoint' => ['type' => 'url', 'description' => 'Unfilled schema descriptor'],
            'nullable_desc' => ['type' => 'string', 'description' => null],
            'language' => 'fr',
            'custom_typed_object' => ['type' => 'inline_ref', 'data' => 'keep'],
            'custom_values_object' => ['values' => ['a', 'b']],
            'custom_description_only' => ['description' => 'Keep descriptive metadata'],
            'fallback_male' => 'maleadult02',
            'fallback_female' => 'femaleadult02',
        ];
        self::assertTrue($connector->isSchemaSeedRow(['metadata' => $mixedMetadata]));

        $repaired = $connector->repairSchemaSeedMetadata('pockettts', $mixedMetadata);
        self::assertArrayNotHasKey('endpoint', $repaired);
        self::assertArrayNotHasKey('nullable_desc', $repaired);
        self::assertArrayNotHasKey('fallback_male', $repaired);
        self::assertArrayNotHasKey('fallback_female', $repaired);
        self::assertSame('fr', $repaired['language']);
        self::assertSame(['type' => 'inline_ref', 'data' => 'keep'], $repaired['custom_typed_object']);
        self::assertSame(['values' => ['a', 'b']], $repaired['custom_values_object']);
        self::assertSame(['description' => 'Keep descriptive metadata'], $repaired['custom_description_only']);

        // runtimeSettings strips only schema descriptors and preserves non-schema entries.
        $prevDb = Bootstrap::config('db');
        try {
            Bootstrap::set('db', $this->makeFakeDb());
            $runtime = $connector->runtimeSettings([
                'id' => 77,
                'driver' => 'pockettts',
                'url' => 'http://127.0.0.1:8086',
                'metadata' => json_encode($mixedMetadata, JSON_THROW_ON_ERROR),
            ]);
        } finally {
            if ($prevDb === null) {
                Bootstrap::forget('db');
            } else {
                Bootstrap::set('db', $prevDb);
            }
        }
        self::assertSame('fr', $runtime['TTS']['POCKETTTS']['language'] ?? null);
        self::assertSame(['type' => 'inline_ref', 'data' => 'keep'], $runtime['TTS']['POCKETTTS']['custom_typed_object'] ?? null);
        self::assertSame(['values' => ['a', 'b']], $runtime['TTS']['POCKETTTS']['custom_values_object'] ?? null);
        self::assertSame(['description' => 'Keep descriptive metadata'], $runtime['TTS']['POCKETTTS']['custom_description_only'] ?? null);
    }

    public function testSeededFallbackVoicesMatchAutomaticSelectionAndNeverFailOnLocalAudioCpp(): void
    {
        $connector = new TTSConnector();

        // Direct NpcVoiceFallback::requestedVoice contract checks.
        $speaksOnlyGhoul = static fn (string $v): bool => $v === 'ghoulmale01';
        $defaults = static fn (?string $g): string => match ($g) {
            'male' => 'marius',
            'female' => 'alba',
            default => '',
        };
        self::assertSame(['explicit_id', null], NpcVoiceFallback::requestedVoice($speaksOnlyGhoul, $defaults, [
            'voice_id' => 'explicit_id',
            'fallback_voice_id' => 'ghoulmale01',
            'default_gender' => 'male',
        ]));
        self::assertSame(['ghoulmale01', 'ghoulmale01'], NpcVoiceFallback::requestedVoice($speaksOnlyGhoul, $defaults, [
            'voice_id' => '',
            'fallback_voice_id' => 'ghoulmale01',
            'default_gender' => 'male',
        ]));
        self::assertSame(['marius', null], NpcVoiceFallback::requestedVoice($speaksOnlyGhoul, $defaults, [
            'voice_id' => '',
            'fallback_voice_id' => 'missing_voice',
            'default_gender' => 'male',
        ]));
        self::assertSame(['alba', null], NpcVoiceFallback::requestedVoice($speaksOnlyGhoul, $defaults, [
            'voice_id' => '',
            'fallback_voice_id' => null,
            'default_gender' => 'female',
        ]));

        // Seeded legacy fallback_male / fallback_female are ignored; only explicit default_*_voice_id strings are read.
        $legacyAudioCpp = [
            'id' => 1,
            'driver' => 'pockettts',
            'url' => 'http://127.0.0.1:8086',
            'metadata' => json_encode([
                'language' => 'en',
                'model' => 'pocket-tts',
                'fallback_male' => 'maleadult02',
                'fallback_female' => 'femaleadult02',
                'default_male_voice_id' => '   ',
                'default_female_voice_id' => 42,
            ], JSON_THROW_ON_ERROR),
        ];
        self::assertSame('', $connector->genderDefaultVoiceId($legacyAudioCpp, 'male'));
        self::assertSame('', $connector->genderDefaultVoiceId($legacyAudioCpp, 'female'));
        self::assertSame('', $connector->getFallbackVoiceForGender($legacyAudioCpp, 'male'));
        self::assertSame('', $connector->getFallbackVoiceForGender($legacyAudioCpp, 'female'));
        self::assertTrue($connector->hasSeededLegacyFallbacks($legacyAudioCpp));

        $maleResolved = $connector->resolveNpcVoiceForConnector(
            ['npc_name' => 'Settler', 'voiceid' => '', 'gender' => 'Male', 'race' => 'Human'],
            $legacyAudioCpp,
            $this->tempRoot
        );
        self::assertSame('', $maleResolved['resolved_voice']);
        self::assertSame('', $maleResolved['fallback_voice']);
        self::assertFalse($maleResolved['used_fallback']);

        // Passing '' to PocketTTS audio.cpp resolves cleanly to the built-in default voice ("alba").
        $prevTts = Bootstrap::config('TTS');
        try {
            Bootstrap::set('TTS', ['POCKETTTS' => ['endpoint' => 'http://127.0.0.1:8086', 'language' => 'en', 'model' => 'pocket-tts']]);
            $req = pockettts_build_request('http://127.0.0.1:8086', 'Welcome to Sanctuary.', $maleResolved['resolved_voice'], 'en', 'audio_cpp');
            self::assertSame('http://127.0.0.1:8086/v1/audio/speech', $req['url']);
            self::assertSame('alba', $req['data']['voice'] ?? null);
        } finally {
            if ($prevTts === null) {
                Bootstrap::forget('TTS');
            } else {
                Bootstrap::set('TTS', $prevTts);
            }
        }

        // Explicit default_male_voice_id / default_female_voice_id work cleanly alongside ignored legacy keys.
        $explicitDefaultAudioCpp = [
            'id' => 2,
            'driver' => 'pockettts',
            'url' => 'http://127.0.0.1:8086',
            'metadata' => json_encode([
                'fallback_male' => 'maleadult02',
                'fallback_female' => 'femaleadult02',
                'default_male_voice_id' => 'marius',
                'default_female_voice_id' => 'alba',
                'fallback_ghoul_male' => 'ghoultestvoice',
            ], JSON_THROW_ON_ERROR),
        ];
        // Without a local WAV for ghoultestvoice, local audio.cpp does not speak it -> falls back to default_male_voice_id.
        $ghoulMissing = $connector->resolveNpcVoiceForConnector(
            ['npc_name' => 'Hancock', 'voiceid' => '', 'gender' => 'male', 'race' => 'GhoulRace'],
            $explicitDefaultAudioCpp,
            $this->tempRoot
        );
        self::assertSame('marius', $ghoulMissing['resolved_voice']);
        self::assertTrue($ghoulMissing['used_fallback']);

        // Once a valid 16-bit PCM WAV exists locally, local audio.cpp speaks the race candidate and selects it.
        mkdir($this->tempRoot . '/data/voices', 0750, true);
        file_put_contents($this->tempRoot . '/data/voices/ghoultestvoice.wav', $this->makePcm16WavBytes());
        $ghoulPresent = $connector->resolveNpcVoiceForConnector(
            ['npc_name' => 'Hancock', 'voiceid' => '', 'gender' => 'male', 'race' => 'GhoulRace'],
            $explicitDefaultAudioCpp,
            $this->tempRoot
        );
        self::assertSame('ghoultestvoice', $ghoulPresent['resolved_voice']);
        self::assertTrue($ghoulPresent['used_fallback']);

        $femaleExplicit = $connector->resolveNpcVoiceForConnector(
            ['npc_name' => 'Piper', 'voiceid' => '', 'gender' => 'female', 'race' => 'Human'],
            $explicitDefaultAudioCpp,
            $this->tempRoot
        );
        self::assertSame('alba', $femaleExplicit['resolved_voice']);
        self::assertTrue($femaleExplicit['used_fallback']);
    }

    public function testFillerMediaSurfacesIoFailuresViaWarningLog(): void
    {
        $logFile = $this->tempRoot . '/filler-io.log';
        Logger::setCustomLog($logFile);

        $publishMethod = new \ReflectionMethod(FillerMedia::class, 'publishTicket');
        $writeMethod = new \ReflectionMethod(FillerMedia::class, 'writeLockedTicket');

        // 1. fopen failure on an unwritable / nonexistent parent directory.
        $unwritablePath = $this->tempRoot . '/no-such-dir/ticket.json';
        self::assertFalse($publishMethod->invoke(null, $unwritablePath, '{"expires":1}'));

        // 2. fopen failure on existing file collision ('xb').
        $existingPath = $this->tempRoot . '/existing-ticket.json';
        file_put_contents($existingPath, 'occupied');
        self::assertFalse($publishMethod->invoke(null, $existingPath, '{"expires":1}'));

        // 3. flock failure when another handle already holds LOCK_EX.
        $lockTarget = $this->tempRoot . '/locked-ticket.json';
        $holder = fopen($lockTarget, 'c+b');
        $contender = fopen($lockTarget, 'r+b');
        self::assertIsResource($holder);
        self::assertIsResource($contender);
        try {
            self::assertTrue(flock($holder, LOCK_EX | LOCK_NB));
            self::assertFalse($writeMethod->invoke(null, $contender, '{"expires":1}'));
        } finally {
            flock($holder, LOCK_UN);
            fclose($contender);
            fclose($holder);
        }

        // 4. fwrite failure on a read-only handle.
        $roTarget = $this->tempRoot . '/readonly-ticket.json';
        file_put_contents($roTarget, '');
        $roHandle = fopen($roTarget, 'rb');
        self::assertIsResource($roHandle);
        try {
            self::assertFalse($writeMethod->invoke(null, $roHandle, '{"expires":1}'));
        } finally {
            fclose($roHandle);
        }

        self::assertFileExists($logFile);
        $logContents = (string) file_get_contents($logFile);
        self::assertStringContainsString('[FillerMedia]', $logContents);
        self::assertStringContainsString('Filler offer fopen failed:', $logContents);
        self::assertStringContainsString('Filler offer flock failed:', $logContents);
        self::assertStringContainsString('Filler offer fwrite failed:', $logContents);
    }

    public function testExplicitCommandPromptRenderStatePreservesActiveTextOnRepeatedAndUpdatedPrompts(): void
    {
        $character = new PlacedCharacter(
            'pt-f2:Fallout4.esm:0x00002F1F',
            ['display_name' => 'Piper', 'form_id' => '0x00002F1F', 'origin_plugin' => 'Fallout4.esm', 'playthrough_id' => 'pt-f2'],
            101,
            ['id' => 10, 'npc_name' => 'Piper', 'personality' => 'Sharp reporter.'],
            ['id' => 1],
            ['id' => 1, 'driver' => 'openrouterjson']
        );

        $pm = new PromptManager();

        // 1. PromptManager renders <general_instructions> and records explicit render state.
        $cmd1 = 'Use Talk and stay in character.';
        $messages1 = $pm->messages($character, ['location' => 'Diamond City'], [], 'Hello Piper.', '', '', '', '', '', '', $cmd1);
        self::assertStringContainsString("<general_instructions>\n{$cmd1}\n</general_instructions>", $messages1[0]['content']);
        $state1 = $pm->lastCommandPromptState();
        self::assertTrue($state1['rendered']);
        self::assertSame($cmd1, $state1['text']);
        self::assertSame(hash('sha256', $cmd1), $state1['hash']);

        // Identical active COMMAND_PROMPT already rendered in $messages1 -> nothing pending (no duplicate append).
        self::assertSame('', PromptManager::pendingCommandPrompt($cmd1, $messages1));

        // 2. Repeated prompt with UPDATED COMMAND_PROMPT even though $messages1 already has <general_instructions> heading.
        $cmd2 = 'Combat alert: prioritize defensive orders.';
        self::assertSame($cmd2, PromptManager::pendingCommandPrompt($cmd2, $messages1));

        // 3. Fresh messages that do NOT contain $cmd1 even while global render state still holds $cmd1 -> must NOT skip!
        $freshMessages = [['role' => 'system', 'content' => 'Base system prompt without command instructions.']];
        self::assertSame($cmd1, PromptManager::pendingCommandPrompt($cmd1, $freshMessages));

        // 4. Subsequent messages() call with blank commandPrompt clears render state.
        $messagesEmpty = $pm->messages($character, ['location' => 'Diamond City'], [], 'Second turn.');
        self::assertStringNotContainsString('<general_instructions>', $messagesEmpty[0]['content']);
        self::assertFalse($pm->lastCommandPromptState()['rendered']);
        self::assertSame($cmd1, PromptManager::pendingCommandPrompt($cmd1, $messagesEmpty));

        // 5. OpenRouterJsonDriver::open() honors explicit render state end-to-end: skips exact duplicate, appends updated text.
        $capturedBodies = [];
        $this->withMockOpenRouterEnv(
            static function (string $url, $context) use (&$capturedBodies) {
                $opts = stream_context_get_options($context);
                $capturedBodies[] = json_decode((string) ($opts['http']['content'] ?? '{}'), true);
                $stream = fopen('php://memory', 'r+');
                fwrite($stream, "data: {\"id\":\"gen-cmd\",\"choices\":[{\"index\":0,\"delta\":{\"content\":\"{\\\"character\\\":\\\"Piper\\\",\\\"message\\\":\\\"Copy that.\\\"}\"},\"finish_reason\":\"stop\"}]}\n\ndata: [DONE]\n\n");
                rewind($stream);
                return $stream;
            },
            function () use ($pm, $character, $cmd1, $cmd2, &$capturedBodies): void {
                $driver = new OpenRouterJsonDriver();

                // Already rendered exact COMMAND_PROMPT -> must NOT be duplicated onto messages[0].
                $rendered = $pm->messages($character, ['location' => 'Diamond City'], [], 'First.', '', '', '', '', '', '', $cmd1);
                Bootstrap::set('FUNCTIONS_ARE_ENABLED', true);
                Bootstrap::set('COMMAND_PROMPT', $cmd1);
                $driver->open($rendered, []);
                $driver->close('cmd_rendered_same');

                // Updated COMMAND_PROMPT on repeated messages containing old <general_instructions> -> MUST append new text.
                Bootstrap::set('COMMAND_PROMPT', $cmd2);
                $driver->open($rendered, []);
                $driver->close('cmd_updated_text');

                self::assertCount(2, $capturedBodies);
                $firstSystem = (string) ($capturedBodies[0]['messages'][0]['content'] ?? '');
                $secondSystem = (string) ($capturedBodies[1]['messages'][0]['content'] ?? '');
                self::assertSame(1, substr_count($firstSystem, $cmd1), 'Already-rendered COMMAND_PROMPT must not be duplicated.');
                self::assertStringContainsString($cmd2, $secondSystem, 'Updated COMMAND_PROMPT must never be dropped by a heading check.');
            },
            $this->makeFakeDb()
        );
    }

    public function testOpenRouterPreservesReportedUsageOnFailedAndErrorReplies(): void
    {
        $recordedAudit = [];
        $fakeDb = new class($recordedAudit) {
            public function __construct(public array &$rows) {}
            public function escape(string $value): string { return addslashes($value); }
            public function fetchOne(string $query = ''): array { return []; }
            public function fetchAll(string $query = ''): array { return []; }
            public function insert(string $table, array $row): bool
            {
                $this->rows[] = [$table, $row];
                return true;
            }
        };

        // Case 1: Stream emits an error event that also carries provider usage -> non-Ok row keeps usage.
        $this->withMockOpenRouterEnv(
            static function () {
                $stream = fopen('php://memory', 'r+');
                fwrite($stream, implode("\n", [
                    'data: {"error":{"code":502,"message":"Upstream failure"},"usage":{"prompt_tokens":31,"completion_tokens":0,"total_tokens":31}}',
                    '',
                ]));
                rewind($stream);
                return $stream;
            },
            function () use (&$recordedAudit): void {
                $driver = new OpenRouterJsonDriver();
                $driver->open([
                    ['role' => 'system', 'content' => 'System prompt.'],
                    ['role' => 'user', 'content' => 'Hi.'],
                ], []);
                $driver->process();
                $driver->close('stream_error_with_usage');

                self::assertNotEmpty($recordedAudit);
                [$table, $row] = end($recordedAudit);
                self::assertSame('core_audit_request', $table);
                self::assertSame('ERROR|INVALID JSON RESPONSE', $row['result'] ?? null);
                self::assertSame(
                    json_encode(['prompt_tokens' => 31, 'completion_tokens' => 0, 'total_tokens' => 31]),
                    $row['usage'] ?? null
                );
            },
            $fakeDb
        );

        // Case 2: fast_request receives an API error payload carrying usage -> ERROR|API_ERROR row keeps usage.
        $recordedAudit = [];
        $this->withMockOpenRouterEnv(
            static function () {
                return json_encode([
                    'error' => ['message' => 'Rate limited upstream'],
                    'usage' => ['prompt_tokens' => 12, 'completion_tokens' => 0, 'total_tokens' => 12],
                ], JSON_THROW_ON_ERROR);
            },
            function () use (&$recordedAudit): void {
                $driver = new OpenRouterJsonDriver();
                $reply = $driver->fast_request([
                    ['role' => 'user', 'content' => 'Fast test.'],
                ], [], 'fast_error_usage');
                self::assertSame('', $reply);
                self::assertNotEmpty($recordedAudit);
                [$table, $row] = end($recordedAudit);
                self::assertSame('core_audit_request', $table);
                self::assertSame('ERROR|API_ERROR|Rate limited upstream', $row['result'] ?? null);
                self::assertSame(
                    json_encode(['prompt_tokens' => 12, 'completion_tokens' => 0, 'total_tokens' => 12]),
                    $row['usage'] ?? null
                );
            },
            $fakeDb
        );

        // Case 3: Empty stream with NO usage does not invent an empty usage field.
        $recordedAudit = [];
        $this->withMockOpenRouterEnv(
            static function () {
                $stream = fopen('php://memory', 'r+');
                fwrite($stream, "data: [DONE]\n\n");
                rewind($stream);
                return $stream;
            },
            function () use (&$recordedAudit): void {
                $driver = new OpenRouterJsonDriver();
                $driver->open([
                    ['role' => 'system', 'content' => 'System prompt.'],
                    ['role' => 'user', 'content' => 'Hi.'],
                ], []);
                while ($driver->primary_handler && !feof($driver->primary_handler)) {
                    $driver->process();
                }
                $driver->close('empty_no_usage');

                self::assertNotEmpty($recordedAudit);
                [$table, $row] = end($recordedAudit);
                self::assertSame('ERROR|INVALID JSON RESPONSE', $row['result'] ?? null);
                self::assertArrayNotHasKey('usage', $row);
            },
            $fakeDb
        );
    }

    private function withMockOpenRouterEnv(callable $mockSend, callable $run, ?object $fakeDb = null): void
    {
        $keys = [
            'db', 'CONNECTOR', 'FUNCTIONS_ARE_ENABLED', 'COMMAND_PROMPT', 'responseTemplate',
            'PLAYER_NAME', 'SYNTH_NAME', 'HTTP_TIMEOUT', 'mockConnectorSend', 'mockConnectorResponseMetaData',
        ];
        $saved = [];
        foreach ($keys as $key) {
            if (Bootstrap::exists($key)) {
                $saved[$key] = Bootstrap::config($key);
            }
        }
        try {
            if ($fakeDb !== null) {
                Bootstrap::set('db', $fakeDb);
            }
            Bootstrap::set('PLAYER_NAME', 'Sole Survivor');
            Bootstrap::set('SYNTH_NAME', 'Piper');
            Bootstrap::set('HTTP_TIMEOUT', 15);
            Bootstrap::set('FUNCTIONS_ARE_ENABLED', false);
            Bootstrap::set('COMMAND_PROMPT', '');
            Bootstrap::set('responseTemplate', ['character' => '', 'message' => '']);
            Bootstrap::set('CONNECTOR', [
                'openrouterjson' => [
                    'model' => 'openai/gpt-4o-mini',
                    'url' => 'https://openrouter.ai/api/v1/chat/completions',
                    'API_KEY' => 'test-key',
                    'max_tokens' => 64,
                    'temperature' => 1.0,
                    'presence_penalty' => 0.0,
                    'frequency_penalty' => 0.0,
                    'repetition_penalty' => 1.0,
                    'top_p' => 1.0,
                    'min_p' => 0.0,
                    'top_a' => 0.0,
                    'top_k' => 0,
                    'ENFORCE_JSON' => false,
                ],
            ]);
            Bootstrap::set('mockConnectorSend', $mockSend);
            Bootstrap::set('mockConnectorResponseMetaData', static fn (): array => [
                'wrapper_data' => ['HTTP/1.1 200 OK'],
            ]);

            $run();
        } finally {
            foreach ($keys as $key) {
                Bootstrap::forget($key);
                if (array_key_exists($key, $saved)) {
                    Bootstrap::set($key, $saved[$key]);
                }
            }
        }
    }

    private function makeFakeDb(?array &$recordedRows = null): object
    {
        $rows = [];
        if ($recordedRows !== null) {
            return new class($recordedRows) {
                public function __construct(public array &$rows) {}
                public function escape(string $value): string { return addslashes($value); }
                public function fetchOne(string $query = ''): array { return []; }
                public function fetchAll(string $query = ''): array { return []; }
                public function insert(string $table, array $row): bool
                {
                    $this->rows[] = [$table, $row];
                    return true;
                }
            };
        }

        return new class($rows) {
            public function __construct(public array &$rows) {}
            public function escape(string $value): string { return addslashes($value); }
            public function fetchOne(string $query = ''): array { return []; }
            public function fetchAll(string $query = ''): array { return []; }
            public function insert(string $table, array $row): bool
            {
                $this->rows[] = [$table, $row];
                return true;
            }
        };
    }

    private function makePcm16WavBytes(int $frequency = 440): string
    {
        $rate = 22050;
        $samples = 441;
        $pcm = '';
        for ($i = 0; $i < $samples; $i++) {
            $pcm .= pack('v', (int) round(sin(2 * M_PI * $frequency * $i / $rate) * 12000) & 0xFFFF);
        }
        $dataLen = strlen($pcm);

        return pack(
            'a4Va4a4VvvVVvva4V',
            'RIFF',
            36 + $dataLen,
            'WAVE',
            'fmt ',
            16,
            1,
            1,
            $rate,
            $rate * 2,
            2,
            16,
            'data',
            $dataLen
        ) . $pcm;
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = @scandir($dir);
        if (!is_array($items)) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_dir($path) && !is_link($path)) {
                $this->removeDirectory($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
