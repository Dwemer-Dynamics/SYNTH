<?php

namespace Synth\Core\DbManager\Connectors;

class TTSConnector
{
    private $table = "core_tts_connector";

    private static $driverMap = [
        'none' => '',
        'pockettts' => 'POCKETTTS',
        'chatterbox' => 'CHATTERBOX',
        'xtts-fastapi' => 'XTTSFASTAPI',
        'omnivoice' => 'OMNIVOICE',
        'inworld' => 'INWORLD',
        'cartesia' => 'CARTESIA',
        'piper-tts' => 'PIPERTTS',
        'xvasynth' => 'XVASYNTH',
        'melotts' => 'MELOTTS',
        'mimic3' => 'MIMIC3',
        'azure' => 'AZURE',
        '11labs' => 'ELEVEN_LABS',
        'openai' => 'openai',
        'kokoro' => 'KOKORO',
        'koboldcpp' => 'koboldcpp',
        'zonos_gradio' => 'ZONOS_GRADIO',
        'deepgram' => 'deepgram',
    ];

    private static $displayNameMap = [
        'none' => 'Disabled',
        'pockettts' => 'PocketTTS',
        'chatterbox' => 'Chatterbox',
        'xtts-fastapi' => 'XTTS',
        'omnivoice' => 'OmniVoice',
        'inworld' => 'Inworld',
        'cartesia' => 'Cartesia',
        'piper-tts' => 'Piper TTS',
        'xvasynth' => 'xVASynth',
        'melotts' => 'MeloTTS',
        'mimic3' => 'Mimic3',
        'azure' => 'Azure',
        '11labs' => 'ElevenLabs',
        'openai' => 'OpenAI',
        'kokoro' => 'Kokoro',
        'koboldcpp' => 'KoboldCPP',
        'zonos_gradio' => 'Zonos',
        'deepgram' => 'Deepgram',
    ];

    private static $voiceFieldMap = [
        'pockettts' => 'voiceid',
        'chatterbox' => 'voiceid',
        'xtts-fastapi' => 'voiceid',
        'omnivoice' => 'voiceid',
        'inworld' => 'voiceid',
        'cartesia' => 'voiceid',
        'piper-tts' => 'voiceid',
        'xvasynth' => 'model',
        'melotts' => 'voiceid',
        'mimic3' => 'voice',
        'azure' => 'voice',
        '11labs' => 'voice_id',
        'openai' => 'voice',
        'kokoro' => 'voiceid',
        'koboldcpp' => 'voice',
        'zonos_gradio' => 'voiceid',
        'deepgram' => 'model',
    ];

    private static $apiBadgeLabelMap = [
        'ELEVEN_LABS' => 'ElevenLabs',
        'CARTESIA' => 'Cartesia',
        'INWORLD' => 'Inworld',
        'AZURE' => 'Azure',
        'openai' => 'OpenAI',
        'deepgram' => 'Deepgram',
    ];

    private static $localUrlDefaultMap = [
        'pockettts' => 'http://127.0.0.1:8086',
        'chatterbox' => 'http://127.0.0.1:8023',
        'xtts-fastapi' => 'http://127.0.0.1:8020',
        'omnivoice' => 'http://127.0.0.1:8021',
        'piper-tts' => 'http://127.0.0.1:5000',
        'kokoro' => 'http://127.0.0.1:8880',
        'melotts' => 'http://127.0.0.1:8084',
        'mimic3' => 'http://127.0.0.1:59125',
        'koboldcpp' => 'http://127.0.0.1:5001/api/extra/tts',
        'xvasynth' => 'http://127.0.0.1:8008',
        'zonos_gradio' => 'http://127.0.0.1:7860',
        'openai' => 'https://api.openai.com/v1/audio/speech',
    ];

    private static $sharedMetadataDefaultMap = [];

    // Unmodified legacy fallback defaults seeded by early baselines; never treated as active defaults.
    private const SEEDED_LEGACY_FALLBACKS = [
        'fallback_male' => 'maleadult02',
        'fallback_female' => 'femaleadult02',
    ];

    private static $metadataDefaultMap = [
        'xtts-fastapi' => [
            'language' => 'en',
            'voicelogic' => 'voicetype',
            'PARALINGUISTIC_TAGS_ENABLED' => false,
            'PARALINGUISTIC_TAGS_PROMPT' => '',
            'PARALINGUISTIC_TAGS_LIST' => '[clear throat],[sigh],[shush],[cough],[groan],[sniff],[gasp],[chuckle],[laugh]',
        ],
        'chatterbox' => [
            'language' => 'en',
            'voicelogic' => 'voicetype',
            'PARALINGUISTIC_TAGS_ENABLED' => false,
            'PARALINGUISTIC_TAGS_PROMPT' => '',
            'PARALINGUISTIC_TAGS_LIST' => '[clear throat],[sigh],[shush],[cough],[groan],[sniff],[gasp],[chuckle],[laugh]',
        ],
        'omnivoice' => [
            'language' => '',
            'voicelogic' => 'voicetype',
        ],
        'pockettts' => [
            'language' => 'en',
            'model' => 'pocket-tts',
            'voicelogic' => 'voicetype',
        ],
        'inworld' => [
            'language' => 'en-US',
            'model_id' => 'inworld-tts-1',
            'temperature' => 1.0,
            'speed' => 1.0,
            'fallback_voice_id' => '',
        ],
        '11labs' => [
            'optimize_streaming_latency' => '0',
            'model_id' => 'eleven_monolingual_v1',
            'stability' => 0.75,
            'similarity_boost' => 0.75,
            'style' => 0.0,
            'speed' => 1.0,
            'use_speaker_boost' => true,
            'apply_text_normalization' => 'auto',
            'apply_language_text_normalization' => false,
            'v3_audio_tags' => '',
        ],
        'melotts' => [
            'language' => 'EN',
            'speed' => 1.0,
        ],
        'mimic3' => [
            'rate' => 1.0,
            'volume' => 60,
        ],
        'azure' => [
            'fixedMood' => '',
            'region' => 'westeurope',
            'volume' => 20,
            'rate' => 1.25,
            'countour' => '(11%, +15%) (60%, -23%) (80%, -34%)',
            'validMoods' => ['whispering', 'default', 'dazed'],
        ],
        'openai' => [
            'model_id' => 'tts-1',
            'instructions' => '',
        ],
        'xvasynth' => [
            'base_lang' => 'en',
            'modelType' => 'xVAPitch',
            'version' => '3.0',
            'game' => 'fallout4',
            'pace' => 1.0,
            'waveglowPath' => 'resources/app/models/waveglow_256channels_universal_v4.pt',
            'vocoder' => 'n/a',
            'distroname' => 'DwemerAI4Skyrim3',
        ],
        'zonos_gradio' => [
            'language' => 'en-us',
            'model' => 'Zyphra/Zonos-v0.1-hybrid',
            'dynamic_tones' => true,
            'pitch_std' => 45,
            'speaking_rate' => 14.6,
            'cfg_scale' => 4.5,
            'cached_voice_path' => '',
        ],
        'deepgram' => [
            'bitrate' => 24000,
        ],
    ];

    public function create($data)
    {
        $fields = [
            "driver", "label", "metadata", "api_key_id", "local_api_key_id", "url", "voice_field",
        ];

        $driver = $data['driver'] ?? '';
        if (array_key_exists('metadata', $data)) {
            $data['metadata'] = $this->canonicalJson(
                $this->applyForcedMetadataDefaults(
                    $driver,
                    $this->stripVoiceMetadataForDriver($driver, $this->decodeMetadata($data['metadata']))
                )
            );
        }
        $data['api_key_id'] = $this->normalizeApiBadgeIdForDriver($driver, $data['api_key_id'] ?? null);
        $data['url'] = $this->normalizeUrlForDriver(
            $driver,
            $data['url'] ?? null,
            $this->decodeMetadata($data['metadata'] ?? '{}')
        );

        foreach ($data as $k => $v) {
            if (($v === "" || $v === null) && $v !== "0" && $v !== false && $v !== 0) {
                $data[$k] = null;
            }
        }

        $data = \Synth\Core\Contracts\ApiKeyRef::columnsFromData($data);
        $filtered = array_intersect_key($data, array_flip($fields));
        $query = (new \Synth\Core\DbManager\Dao\TtsConnectorRowsDao(\Synth\Bootstrap::db()))->insertQuery($this->table, $filtered);
        $row = ApiBadge::lockedWrite($filtered['api_key_id'] ?? null, fn() => (new \Synth\Core\DbManager\Dao\TtsConnectorRowsDao(\Synth\Bootstrap::db()))->insertedRow($query), null);
        return isset($row['id']) ? intval($row['id']) : 0;
    }

    public function readAll()
    {
        return array_map(static fn($row) => is_array($row) ? \Synth\Core\Contracts\ApiKeyRef::decorateRow($row) : $row, (new \Synth\Core\DbManager\Dao\TtsConnectorRowsDao(\Synth\Bootstrap::db()))->allRows($this->table));
    }

    public function readOne($id)
    {
        $id = intval($id);
        $row = (new \Synth\Core\DbManager\Dao\TtsConnectorRowsDao(\Synth\Bootstrap::db()))->oneRow($this->table, $id);
        return is_array($row) ? \Synth\Core\Contracts\ApiKeyRef::decorateRow($row) : $row;
    }

    public function getById($id)
    {
        return $this->sanitizeStoredRowVoiceMetadata($this->readOne($id));
    }

    public function update($id, $data)
    {
        $id = intval($id);
        $fields = [
            "driver", "label", "metadata", "api_key_id", "local_api_key_id", "url", "voice_field",
        ];
        $existing = $this->readOne($id);
        $driver = $data['driver'] ?? ($existing['driver'] ?? '');

        if (array_key_exists('metadata', $data)) {
            $data['metadata'] = $this->canonicalJson(
                $this->applyForcedMetadataDefaults(
                    $driver,
                    $this->stripVoiceMetadataForDriver($driver, $this->decodeMetadata($data['metadata']))
                )
            );
        }
        $data['api_key_id'] = $this->normalizeApiBadgeIdForDriver(
            $driver,
            array_key_exists('api_key_id', $data) ? $data['api_key_id'] : ($existing['api_key_id'] ?? null)
        );
        $data['url'] = $this->normalizeUrlForDriver(
            $driver,
            array_key_exists('url', $data) ? $data['url'] : ($existing['url'] ?? null),
            $this->decodeMetadata($data['metadata'] ?? ($existing['metadata'] ?? '{}'))
        );

        foreach ($data as $k => $v) {
            if (($v === "" || $v === null) && $v !== "0" && $v !== false && $v !== 0) {
                $data[$k] = null;
            }
        }

        $data = \Synth\Core\Contracts\ApiKeyRef::columnsFromData($data);
        $filtered = array_intersect_key($data, array_flip($fields));
        $written = ApiBadge::lockedWrite($filtered['api_key_id'] ?? null, fn() => (new \Synth\Core\DbManager\Dao\TtsConnectorRowsDao(\Synth\Bootstrap::db()))->updateRow($this->table, $filtered, $id), 'refused');
        return ($written === false || $written === 'refused') ? 0 : $id;
    }

    public function delete($id)
    {
        $id = intval($id);
        return (new \Synth\Core\DbManager\Dao\TtsConnectorRowsDao(\Synth\Bootstrap::db()))->deleteRow($this->table, $id);
    }

    public function truncate($restart = false, $cascade = false)
    {
        return (new \Synth\Core\DbManager\Dao\TtsConnectorRowsDao(\Synth\Bootstrap::db()))->truncate($this->table, $restart, $cascade);
    }

    public function getLastError()
    {
        return (new \Synth\Core\DbManager\Dao\TtsConnectorRowsDao(\Synth\Bootstrap::db()))->lastError();
    }

    public function getDriver($id)
    {
        $record = $this->readOne($id);
        if (!$record || !isset($record["driver"])) {
            return null;
        }
        $driver = $record["driver"];
        return new $driver();
    }

    public function clone($id)
    {
        $original = $this->readOne($id);
        if (!$original) {
            return 0;
        }

        unset($original['id']);
        $original['label'] = $this->uniqueLabel(trim(strval($original['label'] ?? '')) . ' (Copy)', 0);
        return $this->create($original);
    }

    public function getAllFk($fieldName)
    {
        if ($fieldName !== 'api_key_id') {
            return [];
        }
        return (new \Synth\Core\DbManager\Dao\ApiKeyRowsDao(\Synth\Bootstrap::db()))->labels('lower_label');
    }

    public function getDriverOptions(): array
    {
        $schema = $this->loadRawSchema();
        $values = $schema['TTSFUNCTION']['values'] ?? [];
        if (!is_array($values) || empty($values)) {
            $values = array_keys(self::$driverMap);
        }
        return array_values(array_unique($values));
    }

    public function normalizeDriverValue($driver): string
    {
        return $this->normalizeDriver($driver);
    }

    public function getProviderKeyFromDriver($driver): string
    {
        $driver = $this->normalizeDriver($driver);
        return self::$driverMap[$driver] ?? '';
    }

    public function getDisplayName($driver): string
    {
        $driver = $this->normalizeDriver($driver);
        if (isset(self::$displayNameMap[$driver])) {
            return self::$displayNameMap[$driver];
        }
        return $driver !== '' ? $driver : 'Connector';
    }

    public function getVoiceFieldForDriver($driver): string
    {
        $driver = $this->normalizeDriver($driver);
        return self::$voiceFieldMap[$driver] ?? 'voiceid';
    }

    public function isDriverVoiceMetadataField($driver, $fieldName): bool
    {
        $voiceField = strtolower(trim($this->getVoiceFieldForDriver($driver)));
        $fieldName = strtolower(trim(strval($fieldName)));
        return $voiceField !== '' && $fieldName !== '' && $fieldName === $voiceField;
    }

    public function stripVoiceMetadataForDriver($driver, array $metadata): array
    {
        if (empty($metadata)) {
            return $metadata;
        }

        foreach (array_keys($metadata) as $fieldName) {
            if ($this->isDriverVoiceMetadataField($driver, $fieldName)) {
                unset($metadata[$fieldName]);
            }
        }

        return $metadata;
    }

    /**
     * Returns true when a connector metadata value is an unfilled form-schema descriptor
     * such as {"type": "select", "values": [...], "description": "..."}.
     */
    public function isSchemaMetadataEntry(mixed $value): bool
    {
        return is_array($value) && isset($value['type']) && array_key_exists('description', $value);
    }

    /**
     * Returns true when a connector row still carries unmodified legacy seeded fallback_male/fallback_female
     * defaults (maleadult02 / femaleadult02).
     */
    public function hasSeededLegacyFallbacks($row): bool
    {
        if (!is_array($row)) {
            return false;
        }
        $metadata = $this->decodeMetadata($row['metadata'] ?? '{}');
        foreach (self::SEEDED_LEGACY_FALLBACKS as $key => $legacyVoice) {
            $value = $metadata[$key] ?? null;
            if (is_string($value) && strcasecmp(trim($value), $legacyVoice) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Repairs only schema-shaped entries and unmodified legacy fallback defaults in stored connector
     * metadata while preserving every valid scalar and non-schema associative value, filling defaults only
     * for missing or removed fields.
     */
    public function repairSchemaSeedMetadata($driver, array $metadata): array
    {
        $driver = $this->normalizeDriver($driver);
        foreach ($metadata as $key => $value) {
            if ($this->isSchemaMetadataEntry($value)) {
                unset($metadata[$key]);
            }
        }
        foreach (self::SEEDED_LEGACY_FALLBACKS as $key => $legacyVoice) {
            if (isset($metadata[$key]) && is_string($metadata[$key]) && strcasecmp(trim($metadata[$key]), $legacyVoice) === 0) {
                unset($metadata[$key]);
            }
        }
        $metadata = $this->mergeMissingMetadataDefaults($metadata, self::$sharedMetadataDefaultMap);
        $metadata = $this->mergeMissingMetadataDefaults($metadata, self::$metadataDefaultMap[$driver] ?? []);
        if (in_array($driver, ['xtts-fastapi', 'chatterbox', 'pockettts', 'omnivoice'], true)) {
            $metadata = $this->mergeMissingMetadataDefaults($metadata, ['voicelogic' => 'voicetype']);
        }

        return $metadata;
    }

    public function applyForcedMetadataDefaults($driver, array $metadata): array
    {
        $driver = $this->normalizeDriver($driver);
        // Strip form-schema descriptor entries ({type, ..., description}) while preserving valid metadata values.
        foreach ($metadata as $key => $value) {
            if ($this->isSchemaMetadataEntry($value)) {
                unset($metadata[$key]);
            }
        }
        $metadata = $this->mergeMissingMetadataDefaults($metadata, self::$sharedMetadataDefaultMap);
        $metadata = $this->mergeMissingMetadataDefaults($metadata, self::$metadataDefaultMap[$driver] ?? []);
        if (in_array($driver, ['xtts-fastapi', 'chatterbox', 'pockettts', 'omnivoice'], true)) {
            $metadata['voicelogic'] = 'voicetype';
        }

        return $metadata;
    }

    public function getConnectorMetadataFieldSchema(): array
    {
        return [
            'default_male_voice_id' => [
                'type' => 'string',
                'description' => 'Explicit male default VoiceID when an NPC has no spoken voice sample. Blank uses the provider default.',
            ],
            'default_female_voice_id' => [
                'type' => 'string',
                'description' => 'Explicit female default VoiceID when an NPC has no spoken voice sample. Blank uses the provider default.',
            ],
        ];
    }

    /**
     * Returns the connector's explicit male or female default voice ID, or '' when it has none.
     *
     * Only default_male_voice_id and default_female_voice_id are read, and only when the value is
     * non-blank text. Seeded fallback_male, fallback_female, numbers, and form descriptions are unused.
     */
    public function genderDefaultVoiceId($connectorData, ?string $gender): string
    {
        $normalizedGender = \Synth\Drivers\Tts\NpcVoiceFallback::knownGender($gender);
        $key = match ($normalizedGender) {
            'male' => 'default_male_voice_id',
            'female' => 'default_female_voice_id',
            default => null,
        };
        if ($key === null || !is_array($connectorData)) {
            return '';
        }
        $metadata = $this->decodeMetadata($connectorData['metadata'] ?? '{}');
        $value = $metadata[$key] ?? null;
        if (!is_string($value) || trim($value) === '') {
            return '';
        }

        return trim($value);
    }

    /**
     * Tells whether this connector really speaks a game voice name without contacting the provider.
     *
     * For local audio.cpp PocketTTS connectors, true only when a readable 16-bit PCM WAV sample
     * exists in a local voice directory. Remote or legacy connectors return false.
     */
    public function connectorSpeaksGameVoice($connectorData, string $voiceId, ?string $root = null): bool
    {
        $voiceId = trim($voiceId);
        if ($voiceId === '' || !is_array($connectorData)) {
            return false;
        }
        $driver = $this->normalizeDriver($connectorData['driver'] ?? '');
        if ($driver === '') {
            return false;
        }
        $metadata = array_filter(
            $this->decodeMetadata($connectorData['metadata'] ?? '{}'),
            fn (mixed $value): bool => !$this->isSchemaMetadataEntry($value)
        );
        $name = (string) preg_replace('/\.wav$/i', '', $voiceId);
        if ($name === '' || strpbrk($name, '/\\') !== false || $name[0] === '.' || preg_match('/[\x00-\x1f\x7f]/', $name) === 1) {
            return false;
        }
        $serverRoot = $root !== null && $root !== '' ? rtrim($root, '/\\') : dirname(__DIR__, 3);

        if ($driver === 'pockettts') {
            require_once dirname(__DIR__, 3) . '/drivers/tts/TtsProviderRegistry.php';
            \Synth\Drivers\Tts\TtsProviderRegistry::load('pockettts');
            $endpoint = $this->resolveConnectorUrl($connectorData);
            $apiFormat = is_scalar($metadata['api_format'] ?? null) ? trim(strval($metadata['api_format'])) : '';
            try {
                $isAudioCpp = function_exists('pockettts_is_audio_cpp') && pockettts_is_audio_cpp($endpoint, $apiFormat !== '' ? $apiFormat : null);
            } catch (\InvalidArgumentException) {
                return false;
            }
            $isLocal = $endpoint !== '' && function_exists('pockettts_is_local_endpoint') && pockettts_is_local_endpoint($endpoint);
            if (!$isAudioCpp || !$isLocal) {
                return false;
            }

            $dirs = [$serverRoot . '/data/voices'];
            $configuredDirs = $metadata['voice_directories'] ?? [];
            $extraEntries = is_string($configuredDirs) ? explode(',', $configuredDirs) : (is_array($configuredDirs) ? $configuredDirs : []);
            foreach ($extraEntries as $entry) {
                if (is_string($entry) && trim($entry) !== '') {
                    $dirs[] = rtrim(trim($entry), '/\\');
                }
            }
            $dirs[] = '/home/dwemer/pocket-tts/speakers';
            $dirs[] = '/home/dwemer/audio.cpp/speakers';

            foreach (array_unique($dirs) as $dir) {
                $candidatePath = $dir . '/' . $name . '.wav';
                if (function_exists('pockettts_valid_pcm16_wav') && pockettts_valid_pcm16_wav($candidatePath)) {
                    return true;
                }
            }

            return false;
        }

        if (in_array($driver, ['xtts-fastapi', 'chatterbox', 'omnivoice'], true)) {
            $candidatePath = $serverRoot . '/data/voices/' . $name . '.wav';
            if (is_file($candidatePath) && is_readable($candidatePath) && !is_link($candidatePath)) {
                $info = \Synth\Managers\TtsStudio\VoiceSampleStore::wavInfo($candidatePath);
                return is_array($info) && ($info['format'] ?? 0) === 1 && ($info['bits'] ?? 0) === 16 && ($info['data_bytes'] ?? 0) > 0;
            }

            return false;
        }

        return false;
    }

    public function getFallbackVoiceForGender($connectorData, $gender): string
    {
        $normalizedGender = \Synth\Drivers\Tts\NpcVoiceFallback::knownGender($gender) ?? 'male';

        return $this->genderDefaultVoiceId($connectorData, $normalizedGender);
    }

    private function resolveFallbackVoiceMetadata($value, string $default): string
    {
        // Legacy seed rows stored field schemas instead of resolved values.
        if (is_array($value)) {
            $value = $value['default'] ?? $default;
        }

        return is_scalar($value) ? trim(strval($value)) : $default;
    }

    /**
     * The connector's fallback voice for the NPC's race ('' when none is set or the race has none). Children come first, so
     * a ghoul child gets the child voice. Fallout 4 race names and editor IDs both match.
     */
    private function getFallbackVoiceForRace($connectorData, string $race, string $gender): string
    {
        $race = strtolower(preg_replace('/[^A-Za-z0-9]/', '', $race) ?? '');
        $group = match (true) {
            str_contains($race, 'child') => 'child',
            str_contains($race, 'feral') => '',
            str_contains($race, 'ghoul') => 'ghoul',
            str_contains($race, 'supermutant') => 'supermutant',
            str_contains($race, 'synth') => 'synth',
            preg_match('/handy|nanny|gutsy|protectron|assaultron|sentrybot|eyebot|robot|robobrain/', $race) === 1 => 'robot',
            default => '',
        };
        if ($group === '') {
            return '';
        }
        if (in_array($group, ['child', 'ghoul'], true)) {
            $group .= $this->isFemaleGender($gender) ? '_female' : '_male';
        }
        $metadata = $this->decodeMetadata(is_array($connectorData) ? ($connectorData['metadata'] ?? '{}') : '{}');

        return $this->resolveFallbackVoiceMetadata($metadata['fallback_' . $group] ?? null, '');
    }

    public function resolveNpcVoiceForConnector(array $currentNpcData, $connectorData = null, ?string $root = null): array
    {
        $originalVoice = trim(strval($currentNpcData['voiceid'] ?? ''));
        $gender = strval($currentNpcData['gender'] ?? '');
        $defaultGender = \Synth\Drivers\Tts\NpcVoiceFallback::knownGender($gender) ?? 'male';
        $raceCandidate = $this->getFallbackVoiceForRace($connectorData, strval($currentNpcData['race'] ?? ''), $gender);
        $speaks = fn (string $candidate): bool => $this->connectorSpeaksGameVoice($connectorData, $candidate, $root);
        $genderDefault = fn (?string $g): string => $this->genderDefaultVoiceId($connectorData, $g);

        [$fallbackVoice] = \Synth\Drivers\Tts\NpcVoiceFallback::requestedVoice($speaks, $genderDefault, [
            'voice_id' => '',
            'fallback_voice_id' => $raceCandidate !== '' ? $raceCandidate : null,
            'default_gender' => $defaultGender,
        ]);
        [$resolvedVoice] = \Synth\Drivers\Tts\NpcVoiceFallback::requestedVoice($speaks, $genderDefault, [
            'voice_id' => $originalVoice,
            'fallback_voice_id' => $raceCandidate !== '' ? $raceCandidate : null,
            'default_gender' => $defaultGender,
        ]);

        return [
            'original_voice' => $originalVoice,
            'fallback_voice' => $fallbackVoice,
            'resolved_voice' => $resolvedVoice,
            'used_fallback' => ($originalVoice === '' && $fallbackVoice !== ''),
        ];
    }

    public function driverSupportsLanguageOverride($driver): bool
    {
        $driver = $this->normalizeDriver($driver);
        return in_array($driver, ['pockettts', 'chatterbox', 'xtts-fastapi', 'omnivoice', 'inworld', 'cartesia', 'piper-tts', 'melotts', 'xvasynth', 'zonos_gradio'], true);
    }

    public function getProviderFieldSchema($driver): array
    {
        $providerKey = $this->getProviderKeyFromDriver($driver);
        if ($providerKey === '') {
            return [];
        }

        $schema = $this->loadRawSchema();
        $providerSchema = $schema['TTS'][$providerKey] ?? [];
        return is_array($providerSchema) ? $providerSchema : [];
    }

    public function getProviderTitle($driver): string
    {
        $providerKey = $this->getProviderKeyFromDriver($driver);
        $schema = $this->getProviderFieldSchema($driver);
        if (!empty($schema['_title'])) {
            return strval($schema['_title']);
        }
        if ($providerKey !== '') {
            return $providerKey;
        }
        return $this->getDisplayName($driver);
    }

    public function driverUsesApiBadge($driver): bool
    {
        $providerKey = $this->getProviderKeyFromDriver($driver);
        return $providerKey !== '' && $this->getApiBadgeLabelForProvider($providerKey) !== '';
    }

    // A connector that names no key uses the global key of its provider when it is used; nothing is bound or stored for it, so this
    // is always null (a page shows "default (global)" for it).
    public function getDefaultApiBadgeIdForDriver($driver): ?string
    {
        return null;
    }

    public function driverSupportsEditableUrl($driver): bool
    {
        $driver = $this->normalizeDriver($driver);
        return array_key_exists($driver, self::$localUrlDefaultMap);
    }

    public function getDefaultUrlForDriver($driver): string
    {
        $driver = $this->normalizeDriver($driver);
        if (!$this->driverSupportsEditableUrl($driver)) {
            return '';
        }

        $providerKey = $this->getProviderKeyFromDriver($driver);
        if ($providerKey !== '' && isset(\Synth\Bootstrap::config('TTS')[$providerKey]) && is_array(\Synth\Bootstrap::config("TTS")[$providerKey])) {
            $resolved = $this->resolveUrlFromMetadata(\Synth\Bootstrap::config("TTS")[$providerKey]);
            if ($resolved !== '') {
                return $resolved;
            }
        }

        return self::$localUrlDefaultMap[$driver] ?? '';
    }

    public function resolveConnectorUrl($connectorData): string
    {
        if (!is_array($connectorData)) {
            return '';
        }

        $driver = $connectorData['driver'] ?? '';
        $metadata = array_filter(
            $this->decodeMetadata($connectorData['metadata'] ?? '{}'),
            fn (mixed $value): bool => !$this->isSchemaMetadataEntry($value)
        );

        return trim(strval($this->normalizeUrlForDriver($driver, $connectorData['url'] ?? null, $metadata) ?? ''));
    }

    public function decodeMetadata($raw): array
    {
        if (is_array($raw)) {
            return $raw;
        }
        $decoded = json_decode(strval($raw ?? '{}'), true);
        return is_array($decoded) ? $decoded : [];
    }

    public function isSchemaSeedRow($row): bool
    {
        if (!$row) {
            return false;
        }

        $metadata = $this->decodeMetadata($row['metadata'] ?? '{}');
        foreach ($metadata as $value) {
            if ($this->isSchemaMetadataEntry($value)) {
                return true;
            }
        }

        return false;
    }

    public function uniqueLabel(string $base, int $excludeId = 0): string
    {
        $base = trim($base);
        if ($base === '') {
            $base = 'TTS Connector';
        }

        $rows = $this->readAll();
        $used = [];
        foreach ($rows as $row) {
            $id = intval($row['id'] ?? 0);
            if ($excludeId > 0 && $id === $excludeId) {
                continue;
            }
            $used[strtolower(trim(strval($row['label'] ?? '')))] = true;
        }

        if (!isset($used[strtolower($base)])) {
            return $base;
        }

        for ($i = 2; $i < 5000; $i++) {
            $candidate = $base . ' ' . $i;
            if (!isset($used[strtolower($candidate)])) {
                return $candidate;
            }
        }

        return $base . ' ' . time();
    }

    public function buildMetadataFromPostedForm($driver, array $source, array $existingMetadata = []): array
    {
        $schema = $this->getProviderFieldSchema($driver);
        $metadata = $this->applyForcedMetadataDefaults(
            $driver,
            $this->stripVoiceMetadataForDriver($driver, $existingMetadata)
        );
        foreach ($schema as $fieldName => $definition) {
            if (!is_array($definition) || $fieldName === '_title') {
                continue;
            }

            $postKey = 'meta__' . $fieldName;
            if (!array_key_exists($postKey, $source) && (($definition['type'] ?? '') !== 'boolean')) {
                continue;
            }

            $type = $definition['type'] ?? 'string';
            if ($type === 'boolean') {
                $metadata[$fieldName] = isset($source[$postKey]) && strval($source[$postKey]) === 'true';
            } elseif ($type === 'integer') {
                $raw = trim(strval($source[$postKey] ?? ''));
                $metadata[$fieldName] = ($raw === '') ? 0 : intval($raw);
            } elseif ($type === 'number') {
                $raw = trim(strval($source[$postKey] ?? ''));
                $metadata[$fieldName] = ($raw === '') ? 0 : floatval($raw);
            } elseif ($type === 'selectmultiple') {
                $metadata[$fieldName] = isset($source[$postKey]) && is_array($source[$postKey]) ? array_values($source[$postKey]) : [];
            } else {
                $metadata[$fieldName] = is_array($source[$postKey] ?? null) ? [] : trim(strval($source[$postKey] ?? ''));
            }
        }

        return $this->applyForcedMetadataDefaults(
            $driver,
            $this->stripVoiceMetadataForDriver($driver, $metadata)
        );
    }

    public function ensureConnectorForProfile(array $currentProfileData = [])
    {
        $connectorId = intval($currentProfileData['tts_connector_id'] ?? 0);
        return $connectorId > 0 ? $this->getById($connectorId) : null;
    }

    public function assignConnectorToNullProfiles(int $connectorId): void
    {
        if ($connectorId <= 0) {
            return;
        }
        (new \Synth\Core\DbManager\Dao\TtsConnectorRowsDao(\Synth\Bootstrap::db()))->assignToNullProfiles($connectorId);
    }

    public function setOldGlobals($currentTTSData)
    {
        if (!$currentTTSData) {
            return;
        }

        $settings = $this->runtimeSettings($currentTTSData);
        \Synth\Bootstrap::set('SYNTH_CORE_CURRENT_TTS_CONNECTOR_ID', $settings['SYNTH_CORE_CURRENT_TTS_CONNECTOR_ID']);
        \Synth\Bootstrap::set('TTSFUNCTION', $settings['TTSFUNCTION']);
        \Synth\Bootstrap::set('TTS_FUNCTION', $settings['TTS_FUNCTION']);
        if ($settings['provider_key'] === '') {
            return;
        }
        $providerKey = $settings['provider_key'];

        if (!\Synth\Bootstrap::has('TTS') || !is_array(\Synth\Bootstrap::config("TTS"))) {
            \Synth\Bootstrap::set('TTS', []);
        }
        \Synth\Bootstrap::setAt('TTS', $providerKey, $settings['TTS'][$providerKey]);

        if (!empty(\Synth\Bootstrap::config('TTS')[$providerKey]['language']) && !empty(\Synth\Bootstrap::config('LANG_LLM_XTTS'))) {
            \Synth\Bootstrap::set('LLM_LANG', preg_replace('/[^a-z\-]/i', '', strtolower(trim(strval(\Synth\Bootstrap::config("TTS")[$providerKey]['language'])))));
        }
    }

    // Pure connector mapping shared by the legacy globals path and explicit speech inputs.
    public function runtimeSettings(array $currentTTSData): array
    {
        $settings = ['SYNTH_CORE_CURRENT_TTS_CONNECTOR_ID' => intval($currentTTSData['id'] ?? 0),
            'TTSFUNCTION' => 'none', 'TTS_FUNCTION' => 'none', 'TTS' => [], 'provider_key' => ''];
        $driver = $this->normalizeDriver($currentTTSData["driver"] ?? '');
        if ($driver === '') {
            return $settings;
        }

        $settings['TTSFUNCTION'] = $driver;
        $settings['TTS_FUNCTION'] = $driver;

        $providerKey = $this->getProviderKeyFromDriver($driver);
        if ($providerKey === '') {
            return $settings;
        }
        $settings['provider_key'] = $providerKey;

        $metadata = $this->decodeMetadata($currentTTSData['metadata'] ?? '{}');
        $metadata = $this->applyForcedMetadataDefaults(
            $driver,
            $this->stripVoiceMetadataForDriver($driver, $metadata)
        );

        $resolvedUrl = $this->resolveRuntimeUrlForDriver($driver, $currentTTSData["url"] ?? null, $metadata);
        if ($resolvedUrl !== null && $resolvedUrl !== '') {
            $metadata['endpoint'] = $resolvedUrl;
            $metadata['url'] = $resolvedUrl;
            $metadata['URL'] = $resolvedUrl;
            if ($driver === 'pockettts') {
                require_once dirname(__DIR__, 3) . '/drivers/tts/TtsProviderRegistry.php';
                \Synth\Drivers\Tts\TtsProviderRegistry::load('pockettts');
                $connectorApiFormat = is_scalar($metadata['api_format'] ?? null) ? strval($metadata['api_format']) : '';
                if (function_exists('pockettts_is_audio_cpp') && pockettts_is_audio_cpp($resolvedUrl, $connectorApiFormat)) {
                    if (!is_scalar($metadata['model'] ?? null) || trim(strval($metadata['model'] ?? '')) === '') {
                        $metadata['model'] = 'pocket-tts';
                    }
                }
            }
        }

        $apiKey = trim(ApiBadge::keyForConnector($currentTTSData, $this->getApiBadgeLabelForProvider($providerKey), strval($currentTTSData['url'] ?? '')));
        if ($apiKey !== '') {
            $metadata['API_KEY'] = $apiKey;
        }

        $settings['TTS'][$providerKey] = [];
        foreach ($metadata as $key => $value) {
            if ($value === '' || $value === null) {
                continue;
            }
            $settings['TTS'][$providerKey][$key] = $value;
        }
        return $settings;
    }

    private function normalizeDriver($driver): string
    {
        $driver = strtolower(trim(strval($driver)));
        if ($driver === 'xtts') {
            return 'xtts-fastapi';
        }
        return $driver;
    }

    private function mergeMissingMetadataDefaults(array $metadata, array $defaults): array
    {
        if (empty($defaults)) {
            return $metadata;
        }

        foreach ($defaults as $key => $value) {
            if (!array_key_exists($key, $metadata) || $this->isMetadataValueMissing($metadata[$key])) {
                $metadata[$key] = $value;
            }
        }

        return $metadata;
    }

    private function isMetadataValueMissing($value): bool
    {
        if ($value === null) {
            return true;
        }
        if (is_string($value)) {
            return trim($value) === '';
        }
        if (is_array($value)) {
            return empty($value);
        }
        return false;
    }

    private function isFemaleGender($gender): bool
    {
        $gender = strtolower(trim(strval($gender)));
        return in_array($gender, ['f', 'female', 'woman', 'girl'], true);
    }

    private function loadRawSchema(): array
    {
        static $schema = null;
        if (is_array($schema)) {
            return $schema;
        }

        $schemaPath = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . "conf" . DIRECTORY_SEPARATOR . "conf_schema.json";
        $decoded = @json_decode(@file_get_contents($schemaPath), true);
        $schema = is_array($decoded) ? $decoded : [];
        return $schema;
    }

    private function canonicalize($value)
    {
        if (!is_array($value)) {
            return $value;
        }

        $isAssoc = array_keys($value) !== range(0, count($value) - 1);
        if ($isAssoc) {
            ksort($value);
        }
        foreach ($value as $key => $item) {
            $value[$key] = $this->canonicalize($item);
        }
        return $value;
    }

    private function canonicalJson($value): string
    {
        return json_encode($this->canonicalize($value), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private function resolveUrlFromMetadata(array $metadata): string
    {
        foreach (['endpoint', 'url', 'URL'] as $key) {
            if (!array_key_exists($key, $metadata)) {
                continue;
            }

            $candidate = $this->resolveUrlCandidateValue($metadata[$key]);
            if ($candidate !== '') {
                return $candidate;
            }
        }
        return '';
    }

    private function resolveUrlCandidateValue($value): string
    {
        if (is_scalar($value)) {
            return trim(strval($value));
        }

        if (!is_array($value)) {
            return '';
        }

        foreach (['endpoint', 'url', 'URL', 'value', 'default'] as $key) {
            if (!array_key_exists($key, $value)) {
                continue;
            }

            $candidate = $this->resolveUrlCandidateValue($value[$key]);
            if ($candidate !== '') {
                return $candidate;
            }
        }

        return '';
    }

    private function getApiBadgeLabelForProvider(string $providerKey): string
    {
        return self::$apiBadgeLabelMap[$providerKey] ?? '';
    }

    // A key typed into the connector form: saved as the provider's global key when there is none yet (then dropped from the
    // metadata). The connector stores no reference; it uses the provider's global key by default.
    private function resolveApiBadgeIdForMetadata(string $providerKey, array &$metadata): ?string
    {
        $badgeLabel = $this->getApiBadgeLabelForProvider($providerKey);
        $apiKey = trim(strval($metadata['API_KEY'] ?? ''));
        if ($badgeLabel === '' || $apiKey === '') {
            return null;
        }
        if (!class_exists(\Synth\Core\DbManager\Connectors\ApiBadge::class)) {
            }
        $apiBadge = new ApiBadge();
        if ($apiBadge->getByLabel($badgeLabel) || $apiBadge->create(['label' => $badgeLabel, 'api_key' => $apiKey]) !== '') {
            unset($metadata['API_KEY']);
        }
        return null;
    }

    private function normalizeUrlForDriver($driver, $url, array $metadata = []): ?string
    {
        $driver = $this->normalizeDriver($driver);
        if (!$this->driverSupportsEditableUrl($driver)) {
            return null;
        }

        $candidate = trim(strval($url ?? ''));
        if ($candidate === '') {
            $candidate = $this->resolveUrlFromMetadata($metadata);
        }
        if ($candidate === '') {
            $candidate = $this->getDefaultUrlForDriver($driver);
        }

        return $candidate !== '' ? $candidate : null;
    }

    private function resolveRuntimeUrlForDriver($driver, $url, array $metadata = []): ?string
    {
        return $this->normalizeUrlForDriver($driver, $url, $metadata);
    }

    // The key a connector names, as a reference, or null (use the provider's global key).
    private function normalizeApiBadgeIdForDriver($driver, $apiBadgeId): ?string
    {
        return $this->driverUsesApiBadge($this->normalizeDriver($driver)) ? \Synth\Core\Contracts\ApiKeyRef::normalize($apiBadgeId) : null;
    }

    private function findMatchingConnector(array $payload)
    {
        $rows = $this->readAll();
        foreach ($rows as $row) {
            if ($this->normalizeDriver($row['driver'] ?? '') !== $this->normalizeDriver($payload['driver'] ?? '')) {
                continue;
            }
            if (trim(strval($row['url'] ?? '')) !== trim(strval($payload['url'] ?? ''))) {
                continue;
            }
            if (($rowKeyId = \Synth\Core\Contracts\ApiKeyRef::normalize($row['api_key_id'] ?? null) ?? '') !== (\Synth\Core\Contracts\ApiKeyRef::normalize($payload['api_key_id'] ?? null) ?? '')) {
                continue;
            }
            if (trim(strval($row['voice_field'] ?? '')) !== trim(strval($payload['voice_field'] ?? ''))) {
                continue;
            }

            $rowMetadata = $this->canonicalJson(
                $this->applyForcedMetadataDefaults(
                    $row['driver'] ?? '',
                    $this->stripVoiceMetadataForDriver(
                        $row['driver'] ?? '',
                        $this->decodeMetadata($row['metadata'] ?? '{}')
                    )
                )
            );
            if ($rowMetadata === strval($payload['metadata'] ?? '{}')) {
                return $row;
            }
        }

        return null;
    }

    private function sanitizeStoredRowVoiceMetadata($row)
    {
        if (!$row || !array_key_exists('metadata', $row)) {
            return $row;
        }

        $driver = $row['driver'] ?? '';
        $metadata = $this->decodeMetadata($row['metadata'] ?? '{}');
        $sanitizedMetadata = $this->applyForcedMetadataDefaults(
            $driver,
            $this->stripVoiceMetadataForDriver($driver, $metadata)
        );
        $normalizedApiBadgeId = $this->normalizeApiBadgeIdForDriver($driver, $row['api_key_id'] ?? null);
        $normalizedUrl = $this->normalizeUrlForDriver($driver, $row['url'] ?? null, $sanitizedMetadata);
        $currentUrl = array_key_exists('url', $row) ? $row['url'] : null;
        if ($this->canonicalJson($metadata) === $this->canonicalJson($sanitizedMetadata)
            && (\Synth\Core\Contracts\ApiKeyRef::normalize($row['api_key_id'] ?? null) ?? '') === ($normalizedApiBadgeId ?? '')
            && trim(strval($currentUrl ?? '')) === trim(strval($normalizedUrl ?? ''))) {
            return $row;
        }

        $row['metadata'] = $this->canonicalJson($sanitizedMetadata);
        $row['api_key_id'] = $normalizedApiBadgeId;
        $row['url'] = $normalizedUrl;
        $id = intval($row['id'] ?? 0);
        if ($id > 0) {
            $saved = $this->update($id, [
                'metadata' => $row['metadata'],
                'driver' => $driver,
                'label' => $row['label'] ?? '',
                'api_key_id' => $normalizedApiBadgeId,
                'url' => $normalizedUrl,
                'voice_field' => $row['voice_field'] ?? null,
            ]);
            // Use the persisted JSON key order on the first read so voice cache keys stay stable.
            if ($saved === $id) {
                return $this->readOne($id);
            }
        }

        return $row;
    }
}

?>
