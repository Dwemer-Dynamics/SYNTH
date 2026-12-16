<?php

/** Quickstart reads credential status only and saves the choices submitted by the user. */
declare(strict_types=1);

namespace Synth\Managers\Setup;

use InvalidArgumentException;
use Synth\Core\DbManager\Connectors\STTConnector;
use Synth\Core\DbManager\Connectors\ApiBadge as BadgeStore;
use Synth\Core\Entities\System\ApiBadge;
use Synth\Core\Entities\System\Profile;

final class Quickstart
{
    public const MINIME_URL = 'http://127.0.0.1:8082/';
    /** Form field prefix => the label a new key gets (the API Keys page's presets). */
    public const KEYS = ['openrouter' => 'OpenRouter', 'nanogpt' => 'Nano-GPT', 'deepgram' => 'Deepgram'];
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
        $ttsOptions = $tts->getDriverOptions();
        $sttOptions = $stt->getDriverOptions();
        $ttsValues = synth_quickstart_service_choices(array_merge(self::TTS_CHOICES, array_intersect(['none'], $ttsOptions)), $ttsDriver, $ttsOptions);
        $sttValues = synth_quickstart_service_choices(array_merge(self::STT_CHOICES, array_intersect(['none'], $sttOptions)), $sttDriver, $sttOptions);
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
        $store = new BadgeStore();
        // A sealed shared key occupies the preset but cannot supply a secret. Repair it in API Keys.
        $keys = $unavailable = [];
        foreach (self::KEYS as $slug => $label) {
            $row = $store->getByLabel(strtolower($label));
            $keys[$slug] = $row && ($slug === 'deepgram'
                ? STTConnector::deepgramKey([]) !== ''
                : trim(BadgeStore::keyForConnector([], $label)) !== '');
            $unavailable[$slug] = !empty($row) && !$keys[$slug];
        }

        return [
            'keys' => $keys,
            'unavailable_keys' => $unavailable,
            'key_store_message' => ApiBadge::storeUnavailableMessage(),
            'tts' => ['value' => in_array($ttsDriver, $ttsValues, true) ? $ttsDriver : '', 'choices' => self::choices($ttsValues, self::TTS_RECOMMENDED)],
            'stt' => ['value' => in_array($sttDriver, $sttValues, true) ? $sttDriver : '', 'choices' => self::choices($sttValues, self::STT_CHOICES)],
            'player2_force_all_llm' => (bool) \LLMRandomizer::isPlayer2ForceEnabled(),
            'general_connectors' => $general,
            'local_llm' => ['setup' => $local, 'catalog' => synthLocalLlmServerCatalog()],
        ];
    }

    /**
     * Save and Continue. $body: provider keys (blank keeps), routing and speech settings.
     * @throws InvalidArgumentException when a key or service is not acceptable; nothing after that step is saved
     * @throws \RuntimeException when a connector could not be saved
     */
    public function save(array $body): void
    {
        $store = new BadgeStore();
        $keys = [];
        foreach (self::KEYS as $slug => $label) {
            $key = $body[$slug . '_api_key'] ?? '';
            $key = is_string($key) ? trim($key) : null;
            if ($key === null || strlen($key) > 4096 || preg_match('//u', $key) !== 1 || preg_match('/[\x00-\x1F\x7F]/', $key) === 1) {
                throw new InvalidArgumentException($label . ' API key must be one line of text without control characters.');
            }
            if ($key !== '') {
                if ($store->getByLabel(strtolower($label))) {
                    throw new InvalidArgumentException($label . ' already has a shared entry. Manage it in API Keys and reload Quickstart.');
                }
                $keys[$slug] = $key;
            }
        }
        $sttDriver = $ttsDriver = null;
        if (array_key_exists('stt', $body)) {
            $stt = new \Synth\Core\DbManager\Connectors\STTConnector();
            $sttDriver = is_string($body['stt']) ? $stt->normalizeDriverValue($body['stt']) : '';
            if ($sttDriver === '' || !in_array($sttDriver, array_map([$stt, 'normalizeDriverValue'], $stt->getDriverOptions()), true)) {
                throw new InvalidArgumentException('The selected STT service is not supported.');
            }
            // Validate the same binding we will select. An explicit reference never falls back to a shared preset.
            $target = $this->existingStt($stt, $sttDriver);
            if ($sttDriver === 'deepgram') {
                $bound = isset($target['api_key_id']) || isset($target['local_api_key_id']);
                $canAdd = !$bound && isset($keys['deepgram']);
                if (STTConnector::deepgramEndpoint($target) === null || (!$canAdd && STTConnector::deepgramKey($target) === '')) {
                    throw new InvalidArgumentException($bound || !empty($target['url'])
                        ? 'Check the saved Deepgram connector and key in STT before switching.'
                        : 'Add a Deepgram key before switching speech recognition.');
                }
            }
        }
        if (array_key_exists('tts', $body)) {
            $tts = new \Synth\Core\DbManager\Connectors\TTSConnector();
            $ttsDriver = is_string($body['tts']) ? $tts->normalizeDriverValue($body['tts']) : '';
            if ($ttsDriver === '' || !in_array($ttsDriver, $tts->getDriverOptions(), true)) {
                throw new InvalidArgumentException('The selected TTS service is not supported.');
            }
        }

        foreach ($keys as $slug => $key) {
            if ($store->create(['store' => 'shared', 'label' => self::KEYS[$slug], 'api_key' => $key]) === '') {
                $message = ApiBadge::storeUnavailableMessage();
                throw new \RuntimeException($message !== '' ? $message : 'Could not save the ' . self::KEYS[$slug] . ' API key.');
            }
        }
        if (is_bool($body['player2_force_all_llm'] ?? null)) {
            \LLMRandomizer::setPlayer2ForceEnabled($body['player2_force_all_llm']);
        }
        if ($ttsDriver !== null && $this->applyTts($tts, $ttsDriver) <= 0) {
            throw new \RuntimeException('Could not save the selected TTS connector.');
        }
        if ($sttDriver !== null) {
            $sttId = (int) ($target['id'] ?? 0) ?: $this->createStt($stt, $sttDriver);
            if ($sttId <= 0) {
                throw new \RuntimeException('Could not save the selected STT connector.');
            }
            if (!synthSetGeneralSetting('GLOBAL_STT_CONNECTOR_ID', $sttId, synthGetSchemaDescription('GLOBAL_STT_CONNECTOR_ID'))) {
                throw new \RuntimeException('Could not select the STT connector.');
            }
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

    // Prefer the active binding, then the oldest matching connector. Validation must not create a default.
    private function existingStt(\Synth\Core\DbManager\Connectors\STTConnector $connector, string $driver): array
    {
        $activeId = synthGetGeneralSettingInt('GLOBAL_STT_CONNECTOR_ID', 0);
        $match = [];
        foreach ($connector->readAll() as $row) {
            $id = (int) ($row['id'] ?? 0);
            if ($id <= 0 || $connector->normalizeDriverValue($row['driver'] ?? '') !== $driver) {
                continue;
            }
            if ($id === $activeId) {
                return $row;
            }
            if (!$match || $id < $match['id']) {
                $match = $row;
            }
        }

        return $match;
    }

    private function createStt(\Synth\Core\DbManager\Connectors\STTConnector $connector, string $driver): int
    {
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
