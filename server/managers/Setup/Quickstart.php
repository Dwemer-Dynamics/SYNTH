<?php

/**
 * Quickstart (R13d; formerly ui/quickstart.php and ui/local_llm_quickstart.php): the first-run choices on the Slim page
 * /ui/quickstart. state() reads what the page shows; save() stores Save and Continue's choices in the classic order:
 * the OpenRouter and Deepgram keys (write-only: a blank field keeps the saved key), Player2 for every LLM, then the TTS and
 * STT services. The connector rules are the classic page's, moved unchanged apart from the profile update, which now runs
 * through ProfileDao with bound values. The local model setup stays in drivers/llm/Native/local_llm_setup.php.
 *
 * Needs the runtime bootstrap (general settings, TTS and STT connectors) and a ready database.
 */
declare(strict_types=1);

namespace Synth\Managers\Setup;

use InvalidArgumentException;
use Synth\Core\Entities\System\ApiBadge;
use Synth\Core\Entities\System\Profile;

final class Quickstart
{
    public const MINIME_URL = 'http://127.0.0.1:8082/';
    /** lower-case label => the label a new key gets (the API Keys page's presets). */
    public const KEYS = ['openrouter' => 'OpenRouter', 'deepgram' => 'Deepgram'];
    private const TTS_CHOICES = ['omnivoice', 'pockettts', 'chatterbox', 'xtts-fastapi', 'inworld'];
    private const TTS_RECOMMENDED = ['omnivoice', 'pockettts', 'chatterbox'];
    private const STT_CHOICES = ['parakeet', 'deepgram'];
    private const NAMES = ['omnivoice' => 'OmniVoice', 'pockettts' => 'PocketTTS', 'chatterbox' => 'Chatterbox', 'xtts-fastapi' => 'XTTS',
        'parakeet' => 'Parakeet', 'deepgram' => 'Deepgram', 'localwhisper' => 'Local Whisper', 'whisper' => 'Whisper', 'gemini' => 'Gemini',
        'azure' => 'Azure', 'inworld' => 'Inworld', 'cartesia' => 'Cartesia', 'none' => 'Disabled'];
    private const GENERAL_CONNECTORS = ['CORE_CONNECTOR_SUMMARY' => 'Summaries', 'CORE_CONNECTOR_MEDIUMTERM' => 'Middle Term Memory',
        'CORE_CONNECTOR_SCENECLASSIFIER' => 'Scene Classifier', 'CORE_CONNECTOR_PROFILES' => 'Dynamic Profile',
        'CORE_CONNECTOR_DIRECTOR' => 'Director Mode', 'RELLLM_CONNECTOR' => 'Relationship Management',
        'CORE_CONNECTOR_WORLDKNOWLEDGE_CUSTOM' => 'Custom WorldKnowledge LLM'];

    public function __construct(private readonly string $root)
    {
        foreach (['drivers/llm/Native/model_dynmodel.php', 'lib/settings.php', 'drivers/llm/Native/llm_randomizer.php',
            'managers/TtsStudio/Native/quickstart_service_choices.php', 'lib/core/local_llm_setup.php'] as $file) {
            require_once $root . '/' . $file;
        }
    }

    /**
     * What the page shows: whether each key is saved (never the key), the TTS and STT choices, Player2, the other
     * connectors and the local model setup (without its key).
     * @return array<string, mixed>
     */
    public function state(): array
    {
        $stt = new \Synth\Core\DbManager\Connectors\STTConnector();
        $tts = new \Synth\Core\DbManager\Connectors\TTSConnector();
        $sttId = synthGetGeneralSettingInt('GLOBAL_STT_CONNECTOR_ID', 0);
        $sttRow = $sttId > 0 ? $stt->getById($sttId) : null;
        $sttDriver = $stt->normalizeDriverValue(is_array($sttRow) ? ($sttRow['driver'] ?? '') : (\Synth\Bootstrap::config('STTFUNCTION') ?? ''));
        $ttsRow = synthResolvePreferredTtsConnectorRow();
        $ttsDriver = self::ttsDriver($tts, $ttsRow['driver'] ?? (\Synth\Bootstrap::config('TTSFUNCTION') ?? ''));
        $ttsValues = synth_quickstart_service_choices(self::TTS_CHOICES, $ttsDriver, $tts->getDriverOptions());
        $sttValues = synth_quickstart_service_choices(self::STT_CHOICES, $sttDriver, $stt->getDriverOptions());
        $general = [];
        foreach (self::GENERAL_CONNECTORS as $setting => $name) {
            $id = synthGetGeneralSettingInt($setting, 0);
            $label = $id > 0 ? trim((string) (\Synth\Core\Entities\System\LlmConnector::labelById($id) ?? '')) : '';
            if ($label !== '') {
                $general[] = ['name' => $name, 'label' => $label];
            }
        }
        $local = synthLocalLlmCurrentSetup();
        unset($local['api_key']);

        return [
            'keys' => array_map(static fn (string $label): bool => ApiBadge::presetConfigured(strtolower($label)), self::KEYS),
            'key_store_message' => ApiBadge::storeUnavailableMessage(),
            'tts' => ['value' => in_array($ttsDriver, $ttsValues, true) ? $ttsDriver : '', 'choices' => self::choices($ttsValues, self::TTS_RECOMMENDED)],
            'stt' => ['value' => in_array($sttDriver, $sttValues, true) ? $sttDriver : 'parakeet', 'choices' => self::choices($sttValues, self::STT_CHOICES)],
            'player2_force_all_llm' => (bool) \LLMRandomizer::isPlayer2ForceEnabled(),
            'general_connectors' => $general,
            'local_llm' => ['setup' => $local, 'catalog' => synthLocalLlmServerCatalog()],
        ];
    }

    /**
     * Save and Continue. $body: openrouter_api_key, deepgram_api_key (blank keeps), player2_force_all_llm (bool), tts, stt.
     * @throws InvalidArgumentException when a key or service is not acceptable; nothing after that step is saved
     * @throws \RuntimeException when a connector could not be saved
     */
    public function save(array $body): void
    {
        $keys = [];
        foreach (self::KEYS as $slug => $label) {
            $key = $body[$slug . '_api_key'] ?? '';
            $key = is_string($key) ? trim($key) : null;
            if ($key === null || strlen($key) > 4096 || preg_match('//u', $key) !== 1 || preg_match('/[\x00-\x1F\x7F]/', $key) === 1) {
                throw new InvalidArgumentException($label . ' API key must be one line of text without control characters.');
            }
            if ($key !== '') {
                $keys[$slug] = $key;
            }
        }
        $stt = new \Synth\Core\DbManager\Connectors\STTConnector();
        $sttDriver = $stt->normalizeDriverValue(is_string($body['stt'] ?? null) ? $body['stt'] : 'none');
        $sttDriver = $sttDriver === '' ? 'none' : $sttDriver;
        if (!in_array($sttDriver, array_map([$stt, 'normalizeDriverValue'], $stt->getDriverOptions()), true)) {
            throw new InvalidArgumentException('The selected STT service is not supported.');
        }
        $tts = new \Synth\Core\DbManager\Connectors\TTSConnector();
        $ttsDriver = self::ttsDriver($tts, is_string($body['tts'] ?? null) ? $body['tts'] : 'none');
        if (!in_array($ttsDriver, $tts->getDriverOptions(), true)) {
            throw new InvalidArgumentException('The selected TTS service is not supported.');
        }

        foreach ($keys as $slug => $key) {
            if (!ApiBadge::savePreset($slug, self::KEYS[$slug], $key)) {
                $message = ApiBadge::storeUnavailableMessage();
                throw new \RuntimeException($message !== '' ? $message : 'Could not save the ' . self::KEYS[$slug] . ' API key.');
            }
        }
        if (is_bool($body['player2_force_all_llm'] ?? null)) {
            \LLMRandomizer::setPlayer2ForceEnabled($body['player2_force_all_llm']);
        }
        $ttsId = $this->applyTts($tts, $ttsDriver);
        $sttId = $this->sttFor($stt, $this->activeStt($stt), $sttDriver);
        if ($sttId > 0) {
            synthSetGeneralSetting('GLOBAL_STT_CONNECTOR_ID', $sttId, synthGetSchemaDescription('GLOBAL_STT_CONNECTOR_ID'));
        }
        if ($ttsId <= 0 || $sttId <= 0) {
            throw new \RuntimeException('Could not save the selected TTS and STT connectors.');
        }
    }

    /**
     * Whether the MiniMe service answers at its default local address (one GET, 4 s at most). No other address is probed.
     * @return array{ok: bool, http_code: int, latency_ms: int, url: string}
     */
    public static function probeMiniMe(): array
    {
        $start = microtime(true);
        $curl = curl_init(self::MINIME_URL);
        curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 4, CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTP, CURLOPT_HTTPHEADER => ['Accept: application/json, */*;q=0.8']]);
        curl_exec($curl);
        $code = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);

        return ['ok' => $code >= 200 && $code < 500, 'http_code' => $code, 'latency_ms' => (int) round((microtime(true) - $start) * 1000), 'url' => self::MINIME_URL];
    }

    /** @return list<array{value: string, label: string, recommended: bool}> */
    private static function choices(array $values, array $recommended): array
    {
        $choices = [];
        foreach ($values as $value) {
            $choices[] = ['value' => $value, 'label' => self::NAMES[$value] ?? $value, 'recommended' => in_array($value, $recommended, true)];
        }
        usort($choices, static fn (array $a, array $b): int => (int) $b['recommended'] <=> (int) $a['recommended']);

        return $choices;
    }

    private static function ttsDriver(\Synth\Core\DbManager\Connectors\TTSConnector $connector, mixed $driver): string
    {
        $driver = $connector->normalizeDriverValue($driver);

        return $driver === '' ? 'none' : $driver;
    }

    // The active STT connector id; on a fresh install it takes the legacy selection, the first row or a new default row.
    private function activeStt(\Synth\Core\DbManager\Connectors\STTConnector $connector): int
    {
        $activeId = synthGetGeneralSettingInt('GLOBAL_STT_CONNECTOR_ID', 0);
        if ($activeId > 0 && $connector->getById($activeId)) {
            return $activeId;
        }
        $migrated = $connector->ensureLegacySelectionFromGlobals();
        $rows = $connector->readAll();
        $activeId = $migrated && !empty($migrated['id']) ? (int) $migrated['id'] : (int) ($rows[0]['id'] ?? 0);
        if ($activeId <= 0) {
            $options = array_map([$connector, 'normalizeDriverValue'], $connector->getDriverOptions());
            $driver = in_array('parakeet', $options, true) ? 'parakeet'
                : (array_values(array_filter($options, static fn (string $value): bool => $value !== '' && $value !== 'none'))[0] ?? 'none');
            $activeId = (int) $connector->create(['driver' => $driver,
                'label' => $driver === 'none' ? 'Disabled STT' : 'Global ' . $connector->getDisplayName($driver),
                'metadata' => '[]', 'api_key_id' => $connector->getDefaultApiBadgeIdForDriver($driver), 'url' => $connector->getDefaultUrlForDriver($driver)]);
        }
        if ($activeId > 0) {
            synthSetGeneralSetting('GLOBAL_STT_CONNECTOR_ID', $activeId, synthGetSchemaDescription('GLOBAL_STT_CONNECTOR_ID'));
        }

        return $activeId;
    }

    // The STT connector for a driver without changing any row: the active one when it uses that driver, else the lowest-id
    // row with it, else a new default row (0 on failure).
    private function sttFor(\Synth\Core\DbManager\Connectors\STTConnector $connector, int $activeId, string $driver): int
    {
        $active = $activeId > 0 ? $connector->getById($activeId) : null;
        if (is_array($active) && $connector->normalizeDriverValue($active['driver'] ?? '') === $driver) {
            return $activeId;
        }
        $match = 0;
        foreach ((array) $connector->readAll() as $row) {
            $id = (int) ($row['id'] ?? 0);
            if ($id > 0 && $connector->normalizeDriverValue($row['driver'] ?? '') === $driver && ($match === 0 || $id < $match)) {
                $match = $id;
            }
        }
        if ($match > 0) {
            return $match;
        }

        return (int) $connector->create(['driver' => $driver,
            'label' => $connector->uniqueLabel($driver === 'none' ? 'Disabled STT' : 'Global ' . $connector->getDisplayName($driver), 0),
            'metadata' => '[]',
            'api_key_id' => $connector->driverUsesApiBadge($driver) ? $connector->getDefaultApiBadgeIdForDriver($driver) : null,
            'url' => $connector->driverSupportsEditableUrl($driver) ? $connector->getDefaultUrlForDriver($driver) : null]);
    }

    // Makes the driver's TTS connector the preferred one: the default profiles, profiles without one and those on the old
    // preferred connector move to it, and the player's voice follows when it used the old one or none.
    private function applyTts(\Synth\Core\DbManager\Connectors\TTSConnector $connector, string $driver): int
    {
        $previousId = (int) (synthResolvePreferredTtsConnectorRow()['id'] ?? 0);
        $row = synthResolvePreferredTtsConnectorRow($driver);
        if (!$row) {
            $createdId = $connector->create(['driver' => $driver,
                'label' => $driver === 'none' ? 'Disabled TTS' : 'Default ' . $connector->getDisplayName($driver),
                'metadata' => json_encode($connector->applyForcedMetadataDefaults($driver, []), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'api_key_id' => $connector->driverUsesApiBadge($driver) ? $connector->getDefaultApiBadgeIdForDriver($driver) : null,
                'url' => $connector->driverSupportsEditableUrl($driver) ? $connector->getDefaultUrlForDriver($driver) : null,
                'voice_field' => $driver === 'none' ? null : $connector->getVoiceFieldForDriver($driver)]);
            $row = $createdId > 0 ? $connector->getById($createdId) : null;
        }
        $selectedId = (int) ($row['id'] ?? 0);
        if ($selectedId <= 0) {
            return 0;
        }
        Profile::applyQuickstartTts($previousId, $selectedId);
        try {
            $player = new \Synth\Core\DbManager\Settings\Player();
            $current = (int) ($player->get('tts_connector_id') ?? 0);
            if ($current <= 0 || $current === $previousId || $current === $selectedId) {
                $player->set('tts_connector_id', (string) $selectedId);
            }
        } catch (\Throwable) {
            // The player row may not exist before the first game session.
        }

        return $selectedId;
    }
}
