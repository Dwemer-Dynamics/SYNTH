<?php

declare(strict_types=1);

// TTS Studio's provider voice cloning, ported from the classic studio page (ui/xtts_clone.php, P43b).
//
// Two kinds of provider:
// - voice servers (XTTS, Chatterbox, PocketTTS, OmniVoice): a local sample is uploaded with POST <endpoint>/upload_sample,
//   listed with /speakers_list (OmniVoice: /speakers_list_extended per language library) and removed with
//   DELETE /voices/<id>. PocketTTS on audio.cpp reads data/voices directly, so it needs no upload and has no delete.
// - cloud clones (Cartesia, Inworld): shared sample resolution and the drivers' rebuild / delete functions and caches.
//
// Every method works for one saved TTS connector the page picked; its settings become the driver globals. Only
// state() and the local sample list are free: every other method calls the provider, so the routes run them only on
// an explicit click. Connector rows are read through the legacy TTSConnector class until the connector entity has a
// system class, as in VoicePreviewManager.

namespace Synth\Managers\TtsStudio;

use CURLFile;
use Synth\Core\DbManager\Connectors\TTSConnector;

final class VoiceCloning
{
    /** The Studio's cloning tabs: tab key => driver, label and kind. */
    public const PROVIDERS = [
        'xtts' => ['driver' => 'xtts-fastapi', 'label' => 'XTTS', 'cloud' => false],
        'chatterbox' => ['driver' => 'chatterbox', 'label' => 'Chatterbox', 'cloud' => false],
        'pockettts' => ['driver' => 'pockettts', 'label' => 'PocketTTS', 'cloud' => false],
        'omnivoice' => ['driver' => 'omnivoice', 'label' => 'OmniVoice', 'cloud' => false],
        'cartesia' => ['driver' => 'cartesia', 'label' => 'Cartesia', 'cloud' => true],
        'inworld' => ['driver' => 'inworld', 'label' => 'Inworld', 'cloud' => true],
    ];

    /** @var array<string, array<string,mixed>> Probe results of this request, per endpoint. */
    private array $detected = [];

    public function __construct(private readonly string $enginePath)
    {
        require_once $enginePath . 'managers' . DIRECTORY_SEPARATOR . 'TtsStudio' . DIRECTORY_SEPARATOR . 'Native'
            . DIRECTORY_SEPARATOR . 'tts_studio_provider_detection.php';
    }

    /** OmniVoice language library ids are lowercase letters and "-". */
    public static function cleanLanguage(mixed $language): string
    {
        return is_string($language) ? substr((string) preg_replace('/[^a-z\-]/', '', strtolower(trim($language))), 0, 16) : '';
    }

    /**
     * The saved connector this tab works with: $connectorId when it uses the provider's driver, else the first one by
     * label. Null when the provider has no saved connector.
     *
     * @return array<string,mixed>|null
     */
    public function connector(string $provider, ?int $connectorId): ?array
    {
        $connectors = new TTSConnector();
        $driver = self::PROVIDERS[$provider]['driver'];
        $rows = array_values(array_filter($connectors->readAll() ?: [],
            static fn ($row): bool => is_array($row) && $connectors->normalizeDriverValue($row['driver'] ?? '') === $driver));
        usort($rows, static fn (array $a, array $b): int => [strtolower((string) ($a['label'] ?? '')), (int) $a['id']]
            <=> [strtolower((string) ($b['label'] ?? '')), (int) $b['id']]);
        foreach ($rows as $row) {
            if ($connectorId === null || (int) $row['id'] === $connectorId) {
                return $connectors->getById((int) $row['id']) ?: null;
            }
        }
        return null;
    }

    /** @return list<string> The voice ids of the samples in data/voices, sorted. */
    public function localVoices(): array
    {
        $voices = [];
        foreach (glob($this->voiceDir() . '*.wav') ?: [] as $file) {
            $voice = pathinfo($file, PATHINFO_FILENAME);
            if (VoiceSampleStore::isValidId($voice) && !is_link($file)) {
                $voices[] = $voice;
            }
        }
        natcasesort($voices);
        return array_values($voices);
    }

    /**
     * What the tab shows without calling the provider: the endpoint (voice servers), the OmniVoice language, and for a
     * cloud provider whether it is configured and which voices have a cached clone.
     *
     * @return array<string,mixed>
     */
    public function state(string $provider, array $connector, string $language): array
    {
        if (!self::PROVIDERS[$provider]['cloud']) {
            return ['endpoint' => $this->endpoint($connector), 'language' => $provider === 'omnivoice' ? $this->omniLanguage($connector, $language) : ''];
        }
        $config = $this->cloudConfig($provider, $connector);
        $missing = array_keys(array_filter([
            'API key' => trim((string) ($config['api_key'] ?? '')) === '',
            'workspace' => $provider === 'inworld' && trim((string) ($config['workspace'] ?? '')) === '',
        ]));
        $clones = [];
        $map = $provider === 'cartesia' ? getCartesiaCachedVoicesMap($config) : getInworldCachedVoicesMap($config);
        foreach ($map as $voice => $voiceId) {
            $metadata = $provider === 'cartesia' ? getCartesiaVoiceMetadata($voice, $config) : getInworldVoiceMetadata($voice, $config);
            $clones[(string) $voice] = ['voice_id' => (string) $voiceId,
                'managed' => ($metadata['managed'] ?? false) === true && trim((string) ($metadata['voice_id'] ?? '')) === (string) $voiceId];
        }
        return ['delete_available' => method_exists(\Synth\Core\Entities\System\WorkerJob::class, 'voiceDeletionBlocker'),
            'configured' => $missing === [], 'missing' => $missing, 'clones' => $clones];
    }

    /**
     * Checks the provider (calls it): a voice server's detected engine, PocketTTS's mode and OmniVoice's language
     * libraries; for Inworld, the voice names cloned in the workspace.
     *
     * @return array<string,mixed>
     */
    public function check(string $provider, array $connector): array
    {
        if ($provider === 'cartesia') {
            return ['detail' => 'Cartesia shows cached clone IDs. Sync checks the account for a missing binding.'];
        }
        if ($provider === 'inworld') {
            // The workspace's cloned voices, matched to the local samples the way the driver looks a voice up.
            $config = $this->cloudConfig($provider, $connector);
            $voices = listExistingInworldWorkspaceVoices($config);
            if ($voices === null) {
                return ['connected' => false, 'detail' => getInworldLastError()];
            }
            $index = indexInworldWorkspaceVoices($voices);
            $cached = getInworldCachedVoicesMap($config);
            $found = [];
            foreach ($this->localVoices() as $voice) {
                // Sample-based labels and rebuilt voices can differ from the local alias.
                $id = $index['id'][$cached[$voice] ?? ''] ?? matchInworldVoiceId($voice, $index);
                if ($id === false) {
                    return ['connected' => false, 'detail' => $voice . ' - ' . getInworldLastError()];
                }
                if ($id !== '') $found[] = $voice;
            }
            return ['remote' => $found, 'detail' => count($found) . ' local voice(s) have a clone in the Inworld workspace.'];
        }

        $endpoint = $this->endpoint($connector);
        $driver = self::PROVIDERS[$provider]['driver'];
        $result = ['reachable' => false, 'connected' => false, 'mode' => '', 'libraries' => []];
        if ($endpoint === '') {
            return $result + ['detail' => 'This connector has no endpoint.'];
        }
        if ($provider === 'pockettts') {
            $runtime = $this->pocketRuntime($endpoint, $connector);
            $mode = ($runtime['mode'] ?? '') === 'audio_cpp' ? 'audio.cpp' : 'standard API';
            return ['reachable' => !empty($runtime['reachable']), 'connected' => !empty($runtime['reachable']), 'mode' => $mode, 'libraries' => [],
                'detail' => $endpoint . ': PocketTTS ' . $mode . (empty($runtime['reachable']) ? ', ' . ($runtime['reason'] ?? 'no response') : '')];
        }
        $detected = $this->detectProvider($endpoint);
        $result['reachable'] = $detected['reachable'];
        $result['connected'] = $detected['reachable'] && $detected['provider'] === $driver;
        $result['detail'] = $endpoint . ': ' . ($detected['provider'] !== '' ? 'engine detected: ' . $detected['provider'] : $detected['reason']);
        if ($provider === 'omnivoice' && $detected['reachable']) {
            foreach ($this->omniLibraries($endpoint) as $library) {
                $id = self::cleanLanguage($library['id'] ?? '');
                if ($id !== '') {
                    $label = trim((string) ($library['name'] ?? ($library['display_name'] ?? '')));
                    $result['libraries'][] = ['id' => $id, 'label' => $label !== '' ? $label : strtoupper($id),
                        'voice_count' => (int) ($library['voice_count'] ?? 0), 'active' => !empty($library['active'])];
                }
            }
        }
        return $result;
    }

    /**
     * The voices a voice server holds (calls it). OmniVoice reports each voice's readiness and whether it can be removed.
     *
     * @return list<array{voice:string,ready:bool,status:string,can_delete:bool}>
     */
    public function speakers(string $provider, array $connector, string $language): array
    {
        $endpoint = $this->endpoint($connector);
        if ($endpoint === '' || self::PROVIDERS[$provider]['cloud']) {
            return [];
        }
        if ($provider === 'pockettts' && $this->isAudioCpp($endpoint, $connector)) {
            return array_map(static fn (string $voice): array => ['voice' => $voice, 'ready' => true, 'status' => 'local', 'can_delete' => false], $this->localVoices());
        }
        if ($provider === 'omnivoice') {
            $language = $this->omniLanguage($connector, $language);
            $probe = $this->probeJson($endpoint . '/speakers_list_extended?language=' . rawurlencode($language));
            $items = $this->probeOk($probe) && is_array($probe['decoded']) ? ($probe['decoded']['speakers'] ?? $probe['decoded']) : [];
            $voices = [];
            foreach (is_array($items) ? $items : [] as $item) {
                $voice = is_array($item) ? trim((string) ($item['voice_id'] ?? ($item['name'] ?? ($item['speaker'] ?? '')))) : '';
                if ($voice === '') {
                    continue;
                }
                $status = strtolower(trim((string) ($item['status'] ?? '')));
                $ready = !empty($item['runtime_ready']) || in_array($status, ['ready', 'runtime_ready', 'ok'], true);
                $error = trim((string) ($item['transcription_error'] ?? ''));
                $voices[] = ['voice' => $voice, 'ready' => $ready, 'status' => ($status !== '' ? $status : 'local') . (!$ready && $error !== '' ? ': ' . $error : ''),
                    'can_delete' => !empty($item['can_delete']) || !empty($item['custom_voice'])];
            }
            return $voices;
        }
        $probe = $this->probeJson($endpoint . '/speakers_list', 5);
        $names = $this->probeOk($probe) ? $this->flattenSpeakers($probe['decoded']) : [];
        $canDelete = $provider !== 'pockettts' || !$this->isAudioCpp($endpoint, $connector);
        return array_map(static fn (string $voice): array => ['voice' => $voice, 'ready' => true, 'status' => 'ready', 'can_delete' => $canDelete], $names);
    }

    /**
     * Sends one local sample to the provider (calls it): an upload to a voice server, or a cloud clone created (or
     * found) by the driver. $rebuild clones a cloud voice again from the sample and switches to the new ID.
     *
     * @return array{ok:bool,message:string,rate_limited?:bool,voice_id?:string}
     */
    public function sync(string $provider, array $connector, string $voice, string $language, bool $rebuild = false): array
    {
        $path = $this->samplePath($voice);
        if ($path === null) {
            return ['ok' => false, 'message' => 'There is no stored sample for ' . $voice . '.'];
        }
        if (self::PROVIDERS[$provider]['cloud']) {
            $config = $this->cloudConfig($provider, $connector);
            if (trim((string) ($config['api_key'] ?? '')) === '' || ($provider === 'inworld' && trim((string) ($config['workspace'] ?? '')) === '')) {
                return ['ok' => false, 'message' => 'Set this connector\'s API key' . ($provider === 'inworld' ? ' and workspace' : '') . ' first.'];
            }
            error_clear_last();
            $voiceId = $rebuild
                ? ($provider === 'cartesia' ? rebuildCartesiaVoice($voice) : rebuildInworldVoice($voice))
                : CloudVoiceClone::sync($provider, $voice, $config, $path);
            if (is_string($voiceId) && $voiceId !== '') {
                return ['ok' => true, 'message' => ($rebuild ? 'Cloned ' : 'Ready: ') . $voice . ' (' . $voiceId . ').'
                    . ($rebuild ? ' Any previous remote voice was kept because queued speech may still use it.' : ''), 'voice_id' => $voiceId];
            }
            $error = $provider === 'cartesia' ? getCartesiaLastError() : getInworldLastError();
            $last = (string) (error_get_last()['message'] ?? '');
            $limited = (bool) preg_match('/\b429\b|Too Many Requests/i', $error . ' ' . $last);
            return ['ok' => false, 'rate_limited' => $limited, 'message' => $limited ? 'The provider\'s rate limit was reached. Wait a few minutes, then continue.'
                : ($error !== '' ? $error : 'The clone could not be created. Check the connector\'s API key.')];
        }

        $endpoint = $this->endpoint($connector);
        if ($endpoint === '') {
            return ['ok' => false, 'message' => 'This connector has no endpoint.'];
        }
        if ($provider === 'pockettts' && $this->isAudioCpp($endpoint, $connector)) {
            return ['ok' => true, 'message' => 'PocketTTS on audio.cpp reads ' . $voice . ' from data/voices directly.'];
        }
        $fields = ['wavFile' => new CURLFile($path, 'audio/wav', $voice . '.wav'), 'force' => 'true'];
        if ($provider === 'omnivoice') {
            $fields += ['language' => $this->omniLanguage($connector, $language), 'speaker_name' => $voice, 'display_name' => $voice];
        }
        $curl = curl_init($endpoint . '/upload_sample');
        curl_setopt_array($curl, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $fields, CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['accept: application/json'], CURLOPT_TIMEOUT => 60, CURLOPT_CONNECTTIMEOUT => 5]);
        $response = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $curlError = curl_error($curl);
        curl_close($curl);
        if ($response === false) {
            return ['ok' => false, 'message' => 'The provider could not be reached: ' . $curlError];
        }
        $response = (string) $response;
        if ($provider !== 'omnivoice') {
            $exists = $status === 400 && stripos($response, 'already exists') !== false;
            return $status === 200 || $exists
                ? ['ok' => true, 'message' => $exists ? $voice . ' is already on the server.' : 'Uploaded ' . $voice . '.']
                : ['ok' => false, 'message' => 'Upload failed (HTTP ' . $status . '): ' . $this->shortText($response)];
        }
        $decoded = json_decode($response, true);
        $importStatus = is_array($decoded) ? strtolower(trim((string) ($decoded['import_status'] ?? ($decoded['status'] ?? '')))) : '';
        if ($status >= 200 && $status < 300 && in_array($importStatus, ['runtime_ready', 'ready', 'ok'], true)) {
            return ['ok' => true, 'message' => 'Imported ' . $voice . ' into OmniVoice.'];
        }
        if ($importStatus === 'needs_reference_text') {
            $error = is_array($decoded) ? trim((string) ($decoded['transcription_error'] ?? '')) : '';
            return ['ok' => false, 'message' => 'Uploaded, but OmniVoice\'s speech-to-text could not make the reference text' . ($error !== '' ? ': ' . $error : '.')];
        }
        return ['ok' => false, 'message' => 'Import failed (HTTP ' . $status . '): ' . $this->shortText($response)];
    }

    /**
     * Removes the provider's copy of a voice (calls it); the local sample stays. A voice server deletes /voices/<id>; a
     * cloud provider requires a confirmed, idle managed ID.
     *
     * @return array{ok:bool,message:string}
     */
    public function delete(string $provider, array $connector, string $voice, string $language, string $expectedId = ''): array
    {
        if (self::PROVIDERS[$provider]['cloud']) {
            $this->cloudConfig($provider, $connector);
            $done = $provider === 'cartesia' ? deleteManagedCartesiaVoice($voice, $expectedId) : deleteManagedInworldVoice($voice, $expectedId);
            $error = $provider === 'cartesia' ? getCartesiaLastError() : getInworldLastError();
            return $done ? ['ok' => true, 'message' => 'Deleted the ' . self::PROVIDERS[$provider]['label'] . ' clone of ' . $voice . '.']
                : ['ok' => false, 'message' => $error !== '' ? $error : 'The clone could not be deleted.'];
        }
        $endpoint = $this->endpoint($connector);
        if ($endpoint === '') {
            return ['ok' => false, 'message' => 'This connector has no endpoint.'];
        }
        if ($provider === 'pockettts' && $this->isAudioCpp($endpoint, $connector)) {
            return ['ok' => false, 'message' => 'PocketTTS on audio.cpp reads data/voices directly; replace the sample instead.'];
        }
        $url = $endpoint . '/voices/' . rawurlencode($voice)
            . ($provider === 'omnivoice' ? '?language=' . rawurlencode($this->omniLanguage($connector, $language)) : '');
        $curl = curl_init($url);
        curl_setopt_array($curl, [CURLOPT_CUSTOMREQUEST => 'DELETE', CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['accept: application/json'], CURLOPT_TIMEOUT => 20, CURLOPT_CONNECTTIMEOUT => 5]);
        $response = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $curlError = curl_error($curl);
        curl_close($curl);
        if ($response === false) {
            return ['ok' => false, 'message' => 'The provider could not be reached: ' . $curlError];
        }
        $decoded = json_decode((string) $response, true);
        $detail = is_array($decoded) ? ($decoded['detail'] ?? ($decoded['message'] ?? ($decoded['error'] ?? ''))) : trim((string) $response);
        if (is_array($detail)) {
            $detail = implode(': ', array_filter(array_map(static fn ($key): string => trim((string) ($detail[$key] ?? '')), ['error', 'reason', 'hint'])));
        }
        $detail = $this->shortText((string) $detail);
        if ($status >= 200 && $status < 300) {
            return ['ok' => true, 'message' => 'Removed ' . $voice . ' from ' . self::PROVIDERS[$provider]['label'] . '. The local sample is kept.'];
        }
        if ($status === 404 && $detail === '') {
            $detail = 'The voice was not found, or this server version cannot delete voices.';
        }
        return ['ok' => false, 'message' => $detail !== '' ? $detail : 'The provider answered HTTP ' . $status . '.'];
    }

    /**
     * Forgets the cached clone ID of one cloud voice ($voice) or of every voice (null). Nothing is deleted at the
     * provider; the next use finds or clones the voice again.
     */
    public function forget(string $provider, array $connector, ?string $voice): string
    {
        $config = $this->cloudConfig($provider, $connector);
        return CloudVoiceClone::forget($provider, static function () use ($provider, $voice, $config): string {
            if ($voice === null) {
                // The selected connector must never clear another account's aliases.
                $prefix = $provider === 'cartesia' ? getCartesiaVoiceCachePrefix($config) : getInworldVoiceCachePrefix($config);
                $metadata = $provider === 'cartesia' ? getCartesiaVoiceMetadataKey('', $config) : getInworldVoiceMetadataKey('', $config);
                if (!\Synth\Managers\ConfigManager\ConfigManager::shared()->deleteByPrefixes('conf', [$prefix, $metadata])) {
                    throw new \RuntimeException('The connector voice cache could not be cleared.');
                }
                return 'Cleared the ' . self::PROVIDERS[$provider]['label'] . ' voice cache.';
            }
            if ($provider === 'cartesia') {
                deleteCachedCartesiaVoiceId($voice, $config);
                deleteCartesiaVoiceMetadata($voice, $config);
            } else {
                deleteCachedInworldVoiceId($voice, $config);
                deleteInworldVoiceMetadata($voice, $config);
            }
            return 'Forgot the cached ' . self::PROVIDERS[$provider]['label'] . ' clone ID of ' . $voice . '.';
        });
    }

    private function voiceDir(): string
    {
        return $this->enginePath . 'data' . DIRECTORY_SEPARATOR . 'voices' . DIRECTORY_SEPARATOR;
    }

    private function samplePath(string $voice): ?string
    {
        $path = $this->voiceDir() . $voice . '.wav';
        return VoiceSampleStore::isValidId($voice) && is_file($path) && !is_link($path) ? $path : null;
    }

    private function endpoint(array $connector): string
    {
        $connectors = new TTSConnector();
        $url = trim((string) $connectors->resolveConnectorUrl($connector));
        if ($url === '') {
            $url = trim((string) $connectors->getDefaultUrlForDriver($connectors->normalizeDriverValue($connector['driver'] ?? '')));
        }
        return rtrim($url, '/');
    }

    /** @return array<string,mixed> The connector's metadata, as the classic studio read it. */
    private function metadata(array $connector): array
    {
        $connectors = new TTSConnector();
        $driver = $connectors->normalizeDriverValue($connector['driver'] ?? '');
        return $connectors->applyForcedMetadataDefaults($driver,
            $connectors->stripVoiceMetadataForDriver($driver, $connectors->decodeMetadata($connector['metadata'] ?? '{}')));
    }

    /** The OmniVoice library to work in: the page's choice, else the connector's language, else English. */
    private function omniLanguage(array $connector, string $language): string
    {
        $language = self::cleanLanguage($language);
        return $language !== '' ? $language : (self::cleanLanguage($this->metadata($connector)['language'] ?? '') ?: 'en');
    }

    /**
     * Makes $connector the driver's current connector (its settings become the TTS globals) and loads the cloud driver,
     * then answers the driver's active configuration.
     *
     * @return array<string,mixed>
     */
    private function cloudConfig(string $provider, array $connector): array
    {
        \Synth\Drivers\Tts\TtsProviderRegistry::load($provider);
        (new TTSConnector())->setOldGlobals($connector);
        return $provider === 'cartesia' ? getCartesiaActiveConfig() : getInworldActiveConfig();
    }

    /** @return list<array<string,mixed>> */
    private function omniLibraries(string $endpoint): array
    {
        $probe = $this->probeJson($endpoint . '/voice_libraries');
        return $this->probeOk($probe) && is_array($probe['decoded']) ? array_values(array_filter($probe['decoded'], 'is_array')) : [];
    }

    private function isAudioCpp(string $endpoint, array $connector): bool
    {
        return ($this->pocketRuntime($endpoint, $connector)['mode'] ?? '') === 'audio_cpp';
    }

    /** @return array<string,mixed> PocketTTS's runtime: reachable, mode (audio_cpp or standard) and reason. */
    private function pocketRuntime(string $endpoint, array $connector): array
    {
        $key = 'pocket:' . $endpoint;
        if (!isset($this->detected[$key])) {
            $base = str_ends_with($endpoint, '/v1/audio/speech') ? substr($endpoint, 0, -strlen('/v1/audio/speech')) : $endpoint;
            $health = $this->probeJson($base . '/health');
            $models = synthTtsStudioProbeSucceeded($health) ? $this->probeJson($base . '/v1/models')
                : ['response' => false, 'decoded' => null, 'http_code' => 0, 'curl_error' => ''];
            $this->detected[$key] = synthTtsStudioClassifyPocketTtsRuntime($endpoint, $this->metadata($connector), $health, $models,
                $this->probeJson($endpoint . '/speakers_list'));
        }
        return $this->detected[$key];
    }

    /**
     * Which engine answers at $endpoint: its /provider_info, an OpenAPI fingerprint, or the XTTS-style routes.
     *
     * @return array{reachable:bool,provider:string,reason:string}
     */
    private function detectProvider(string $endpoint): array
    {
        $info = $this->probeJson($endpoint . '/provider_info');
        $identity = is_array($info['decoded']) ? synthTtsStudioNormalizeProviderIdentity((string) ($info['decoded']['provider'] ?? '')) : '';
        if ($this->probeOk($info) && $identity !== '') {
            return ['reachable' => true, 'provider' => $identity, 'reason' => ''];
        }
        $openApi = $this->probeJson($endpoint . '/openapi.json');
        $identity = is_array($openApi['decoded']) ? synthTtsStudioProviderFromOpenApi($openApi['decoded']) : '';
        if ($this->probeOk($openApi) && $identity !== '') {
            return ['reachable' => true, 'provider' => $identity, 'reason' => ''];
        }
        $speakers = $this->probeJson($endpoint . '/speakers_list');
        if (!$this->probeOk($speakers) || !is_array($speakers['decoded'])) {
            return ['reachable' => false, 'provider' => '', 'reason' => $speakers['curl_error'] !== '' ? $speakers['curl_error']
                : 'HTTP ' . ($speakers['http_code'] > 0 ? $speakers['http_code'] : 'no response')];
        }
        $extended = $this->probeJson($endpoint . '/speakers_list_extended');
        if ($this->probeOk($extended) && is_array($extended['decoded']) && is_array($extended['decoded']['speakers'] ?? null)
            && isset($extended['decoded']['count'])) {
            return ['reachable' => true, 'provider' => 'chatterbox', 'reason' => ''];
        }
        $languages = $this->probeJson($endpoint . '/languages');
        if ($this->probeOk($languages) && is_array($languages['decoded']['languages'] ?? null)) {
            return ['reachable' => true, 'provider' => 'xtts-fastapi', 'reason' => ''];
        }
        return ['reachable' => true, 'provider' => 'pockettts', 'reason' => ''];
    }

    /**
     * One GET of a JSON route with short timeouts.
     *
     * @return array{response:string|false,decoded:mixed,http_code:int,curl_error:string}
     */
    private function probeJson(string $url, int $timeout = 4): array
    {
        $curl = curl_init($url);
        curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_HTTPHEADER => ['accept: application/json']]);
        $response = curl_exec($curl);
        $result = ['response' => is_string($response) ? $response : false, 'decoded' => null,
            'http_code' => (int) curl_getinfo($curl, CURLINFO_HTTP_CODE), 'curl_error' => curl_error($curl)];
        curl_close($curl);
        if (is_string($response)) {
            $decoded = json_decode($response, true);
            $result['decoded'] = json_last_error() === JSON_ERROR_NONE ? $decoded : null;
        }
        return $result;
    }

    private function probeOk(array $probe): bool
    {
        return $probe['response'] !== false && $probe['http_code'] >= 200 && $probe['http_code'] < 300;
    }

    /**
     * A /speakers_list answer as voice names: a flat list, or a per-language {"en": {"speakers": [...]}} map.
     *
     * @return list<string>
     */
    private function flattenSpeakers(mixed $list): array
    {
        if (!is_array($list)) {
            return [];
        }
        $names = $list;
        if (!array_is_list($list)) {
            $names = [];
            foreach ($list as $language) {
                foreach (is_array($language) && is_array($language['speakers'] ?? null) ? $language['speakers'] : [] as $name) {
                    $names[] = $name;
                }
            }
        }
        return array_values(array_unique(array_filter(array_map(static fn ($name): string => is_string($name) ? trim($name) : '', $names))));
    }

    private function shortText(string $text): string
    {
        $text = trim((string) preg_replace('/\s+/', ' ', strip_tags($text)));
        return mb_strlen($text, 'UTF-8') > 300 ? mb_substr($text, 0, 300, 'UTF-8') . '…' : $text;
    }
}
