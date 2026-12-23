<?php

namespace Synth\Core\DbManager\Connectors;

use Synth\Core\Contracts\ApiKeyRef;
use Synth\Core\DbManager\Dao\ApiBadgeDao;
use Synth\Core\SharedApiKeyStore;
use Synth\Drivers\Stt\Drivers\DeepgramDriver;

require_once dirname(__DIR__) . '/SharedApiKeyStore.php';

class STTConnector
{
    private $table = "core_stt_connector";

    private static $driverMap = [
        'none' => '',
        'whisper' => 'WHISPER',
        'localwhisper' => 'LOCALWHISPER',
        'azure' => 'AZURE',
        'deepgram' => 'DEEPGRAM',
        'gemini' => 'GEMINI',
        'parakeet' => 'PARAKEET',
        'inworld' => 'INWORLD',
    ];

    private static $displayNameMap = [
        'none' => 'Disabled',
        'whisper' => 'Whisper',
        'localwhisper' => 'Local Whisper',
        'azure' => 'Azure',
        'deepgram' => 'Deepgram',
        'gemini' => 'Gemini',
        'parakeet' => 'Parakeet',
        'inworld' => 'Inworld',
    ];

    private static $apiBadgeLabelMap = [
        'WHISPER' => 'OpenAI',
        'AZURE' => 'Azure',
        'DEEPGRAM' => 'Deepgram',
        'GEMINI' => 'Google',
        'INWORLD' => 'Inworld',
    ];

    private static $localUrlDefaultMap = [
        'localwhisper' => 'http://127.0.0.1:9876/api/v0/transcribe',
    ];

    public function create($data)
    {
        $fields = ["driver", "label", "metadata", "api_key_id", "local_api_key_id", "url"];
        $driver = $data['driver'] ?? '';
        if (array_key_exists('metadata', $data)) {
            $metadata = $this->decodeMetadata($data['metadata']);
            $data['api_key_id'] = $this->resolveApiBadgeIdForMetadata($driver, $metadata, $data['api_key_id'] ?? null);
            $data['metadata'] = $this->canonicalJson($metadata);
        }
        $data['url'] = $this->normalizeUrlForDriver($driver, $data['url'] ?? null, $this->decodeMetadata($data['metadata'] ?? '{}'));

        foreach ($data as $k => $v) {
            if (($v === "" || $v === null) && $v !== "0" && $v !== false && $v !== 0) {
                $data[$k] = null;
            }
        }

        $data = \Synth\Core\Contracts\ApiKeyRef::columnsFromData($data);
        $filtered = array_intersect_key($data, array_flip($fields));
        $query = (new \Synth\Core\DbManager\Dao\SttConnectorRowsDao(\Synth\Bootstrap::db()))->insertQuery($this->table, $filtered);
        $row = ApiBadge::lockedWrite($filtered['api_key_id'] ?? null, fn() => (new \Synth\Core\DbManager\Dao\SttConnectorRowsDao(\Synth\Bootstrap::db()))->insertedRow($query), null);
        return isset($row['id']) ? intval($row['id']) : 0;
    }

    public function readAll()
    {
        return array_map(static fn($row) => is_array($row) ? \Synth\Core\Contracts\ApiKeyRef::decorateRow($row) : $row, (new \Synth\Core\DbManager\Dao\SttConnectorRowsDao(\Synth\Bootstrap::db()))->allRows($this->table));
    }

    public function readOne($id)
    {
        $id = intval($id);
        $row = (new \Synth\Core\DbManager\Dao\SttConnectorRowsDao(\Synth\Bootstrap::db()))->oneRow($this->table, $id);
        return is_array($row) ? \Synth\Core\Contracts\ApiKeyRef::decorateRow($row) : $row;
    }

    public function getById($id)
    {
        return $this->readOne($id);
    }

    public function update($id, $data)
    {
        $id = intval($id);
        $existing = $this->readOne($id);
        $driver = $data['driver'] ?? ($existing['driver'] ?? '');

        if (array_key_exists('metadata', $data)) {
            $metadata = $this->decodeMetadata($data['metadata']);
            $data['api_key_id'] = $this->resolveApiBadgeIdForMetadata($driver, $metadata, $data['api_key_id'] ?? ($existing['api_key_id'] ?? null));
            $data['metadata'] = $this->canonicalJson($metadata);
        }

        if (!array_key_exists('url', $data)) {
            $data['url'] = $existing['url'] ?? null;
        }
        $data['url'] = $this->normalizeUrlForDriver($driver, $data['url'], $this->decodeMetadata($data['metadata'] ?? ($existing['metadata'] ?? '{}')));

        foreach ($data as $k => $v) {
            if (($v === "" || $v === null) && $v !== "0" && $v !== false && $v !== 0) {
                $data[$k] = null;
            }
        }

        $data = \Synth\Core\Contracts\ApiKeyRef::columnsFromData($data);
        $filtered = array_intersect_key($data, array_flip(["driver", "label", "metadata", "api_key_id", "local_api_key_id", "url"]));
        $written = ApiBadge::lockedWrite($filtered['api_key_id'] ?? null, fn() => (new \Synth\Core\DbManager\Dao\SttConnectorRowsDao(\Synth\Bootstrap::db()))->updateRow($this->table, $filtered, $id), 'refused');
        return $written === 'refused' ? 0 : $id;
    }

    public function delete($id)
    {
        return (new \Synth\Core\DbManager\Dao\SttConnectorRowsDao(\Synth\Bootstrap::db()))->deleteRow($this->table, $id);
    }

    public function truncate($restart = false, $cascade = false)
    {
        return (new \Synth\Core\DbManager\Dao\SttConnectorRowsDao(\Synth\Bootstrap::db()))->truncate($this->table, $restart, $cascade);
    }

    public function getLastError()
    {
        return (new \Synth\Core\DbManager\Dao\SttConnectorRowsDao(\Synth\Bootstrap::db()))->lastError();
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
        $values = $schema['STTFUNCTION']['values'] ?? [];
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
        return self::$displayNameMap[$driver] ?? ($driver !== '' ? $driver : 'Connector');
    }

    public function getProviderFieldSchema($driver): array
    {
        $providerKey = $this->getProviderKeyFromDriver($driver);
        if ($providerKey === '') {
            return [];
        }

        $schema = $this->loadRawSchema();
        $providerSchema = $schema['STT'][$providerKey] ?? [];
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
        return $providerKey !== '' && isset(self::$apiBadgeLabelMap[$providerKey]);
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
        return self::$localUrlDefaultMap[$driver] ?? '';
    }

    public function decodeMetadata($raw): array
    {
        if (is_array($raw)) {
            return $raw;
        }

        $decoded = json_decode(strval($raw ?? '{}'), true);
        return is_array($decoded) ? $decoded : [];
    }

    public function uniqueLabel(string $base, int $excludeId = 0): string
    {
        $base = trim($base);
        if ($base === '') {
            $base = 'STT Connector';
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
        $metadata = $existingMetadata;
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
            } elseif ($type === 'integer' || $type === 'int') {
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

        return $metadata;
    }

    public function ensureLegacySelectionFromGlobals(string $label = ''): ?array
    {
        $payload = $this->buildLegacyConnectorPayloadFromGlobals(null, $label);
        if (!$payload) {
            return null;
        }

        $match = $this->findMatchingConnector($payload);
        if ($match) {
            return $match;
        }

        $payload['label'] = $this->uniqueLabel($payload['label'] ?? '', 0);
        $newId = $this->create($payload);
        return $newId > 0 ? $this->getById($newId) : null;
    }

    // A saved URL can confirm the service origin, never change the driver's destination.
    public static function deepgramEndpoint(array $row): ?string
    {
        $url = trim((string) ($row['url'] ?? ''));
        if ($url !== '') {
            $parts = parse_url($url);
            if (!$parts || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])
                || preg_match('/[\x00-\x20\x7f]/', $url)
                || SharedApiKeyStore::originOfUrl($url) !== SharedApiKeyStore::originOfUrl(DeepgramDriver::ENDPOINT)) {
                return null;
            }
        }
        return DeepgramDriver::ENDPOINT;
    }

    // Only an unbound row may take the shared preset. Other providers can have unpinned keys.
    public static function deepgramKey(array $row, ?array &$binding = null): string
    {
        $binding = null;
        $endpoint = self::deepgramEndpoint($row);
        $ref = ApiKeyRef::fromAny($row);
        if ($endpoint === null || ($ref === null && (isset($row['api_key_id']) || isset($row['local_api_key_id'])))) {
            return '';
        }
        $keys = new ApiBadgeDao(\Synth\Bootstrap::db());
        $badge = $ref === null ? $keys->defaultForProvider('Deepgram') : $keys->find($ref);
        if (!$badge || ($badge->ref()->isShared() && $badge->provider() !== 'deepgram')) {
            return '';
        }
        $binding = [
            'id' => (int) ($row['id'] ?? 0),
            'selected' => $ref?->toString(),
            'account' => $badge->ref()->toString(),
            'revision' => $badge->revision(),
        ];
        return trim($keys->secretForEndpoint($badge->ref(), $endpoint, 'Deepgram'));
    }

    public function setOldGlobals($currentConnectorData)
    {
        if (!$currentConnectorData) {
            return;
        }

        \Synth\Bootstrap::set('SYNTH_CORE_CURRENT_STT_CONNECTOR_ID', intval($currentConnectorData['id'] ?? 0));
        $driver = $this->normalizeDriver($currentConnectorData['driver'] ?? '');
        if ($driver === '') {
            \Synth\Bootstrap::set('STTFUNCTION', 'none');
            return;
        }

        $providerKey = $this->getProviderKeyFromDriver($driver);
        \Synth\Bootstrap::set('STTFUNCTION', $driver);
        if (!\Synth\Bootstrap::has('STT') || !is_array(\Synth\Bootstrap::config("STT"))) {
            \Synth\Bootstrap::set('STT', []);
        }
        if ($providerKey !== '') {
            \Synth\Bootstrap::setAt('STT', $providerKey, []);
        }

        $metadata = $this->decodeMetadata($currentConnectorData['metadata'] ?? '{}');
        $resolvedUrl = $this->normalizeUrlForDriver($driver, $currentConnectorData['url'] ?? null, $metadata);
        if ($resolvedUrl !== null && $resolvedUrl !== '') {
            $metadata['url'] = $metadata['url'] ?? $resolvedUrl;
            $metadata['URL'] = $metadata['URL'] ?? $resolvedUrl;
        }

        if ($driver === 'deepgram') {
            unset($metadata['API_KEY'], $metadata['CONNECTOR_BINDING']);
            $metadata['CONNECTOR_SELECTED'] = true;
            $apiKey = self::deepgramKey($currentConnectorData, $binding);
            $metadata['CONNECTOR_BINDING'] = $binding;
        } else {
            $apiKey = trim(ApiBadge::keyForConnector($currentConnectorData, self::$apiBadgeLabelMap[$providerKey] ?? '', strval($currentConnectorData['url'] ?? '')));
        }
        if ($apiKey !== '') {
            $metadata['API_KEY'] = $apiKey;
        }

        if ($providerKey !== '') {
            foreach ($metadata as $key => $value) {
                if ($value === '' || $value === null) {
                    continue;
                }
                \Synth\Bootstrap::setPath('STT', [$providerKey, $key], $value);
            }
        }
    }

    private function normalizeDriver($driver): string
    {
        return strtolower(trim(strval($driver)));
    }

    private function buildLegacyConnectorPayloadFromGlobals($driver = null, string $label = ''): ?array
    {
        $driver = $this->normalizeDriver($driver ?? (\Synth\Bootstrap::config("STTFUNCTION") ?? 'none'));
        if ($driver === '') {
            $driver = 'none';
        }

        $providerKey = $this->getProviderKeyFromDriver($driver);
        $metadata = [];
        if ($providerKey !== '' && isset(\Synth\Bootstrap::config('STT')[$providerKey]) && is_array(\Synth\Bootstrap::config("STT")[$providerKey])) {
            $metadata = \Synth\Bootstrap::config("STT")[$providerKey];
        }

        $metadata = $this->decodeMetadata($metadata);
        $url = $this->normalizeUrlForDriver($driver, null, $metadata);
        $apiBadgeId = $this->resolveApiBadgeIdForMetadata($driver, $metadata, null);

        if ($label === '') {
            $label = ($driver === 'none')
                ? 'Disabled STT'
                : ('Global ' . $this->getDisplayName($driver));
        }

        return [
            'driver' => $driver,
            'label' => trim($label),
            'metadata' => $this->canonicalJson($metadata),
            'api_key_id' => $apiBadgeId,
            'url' => $url,
        ];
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

    private function findMatchingConnector(array $payload): ?array
    {
        foreach ($this->readAll() as $row) {
            if ($this->normalizeDriver($row['driver'] ?? '') !== $this->normalizeDriver($payload['driver'] ?? '')) {
                continue;
            }
            if (trim(strval($row['url'] ?? '')) !== trim(strval($payload['url'] ?? ''))) {
                continue;
            }
            if ((\Synth\Core\Contracts\ApiKeyRef::normalize($row['api_key_id'] ?? null) ?? '') !== (\Synth\Core\Contracts\ApiKeyRef::normalize($payload['api_key_id'] ?? null) ?? '')) {
                continue;
            }

            $rowMetadata = $this->canonicalJson($this->decodeMetadata($row['metadata'] ?? '{}'));
            if ($rowMetadata === strval($payload['metadata'] ?? '{}')) {
                return $row;
            }
        }

        return null;
    }

    // The key a connector names (a reference), or null to use the provider's global key. A key typed into the form is saved as the
    // provider's global key when there is none yet, then dropped from the metadata.
    private function resolveApiBadgeIdForMetadata($driver, array &$metadata, $existingApiBadgeId = null): ?string
    {
        $driver = $this->normalizeDriver($driver);
        if (!$this->driverUsesApiBadge($driver)) {
            return null;
        }
        $explicit = \Synth\Core\Contracts\ApiKeyRef::normalize($existingApiBadgeId);
        if ($explicit !== null) {
            return $explicit;
        }
        $badgeLabel = self::$apiBadgeLabelMap[$this->getProviderKeyFromDriver($driver)] ?? '';
        $apiKey = trim(strval($metadata['API_KEY'] ?? ''));
        if ($badgeLabel !== '' && $apiKey !== '') {
            $apiBadge = new ApiBadge();
            if ($apiBadge->getByLabel($badgeLabel) || $apiBadge->create(['label' => $badgeLabel, 'api_key' => $apiKey]) !== '') {
                unset($metadata['API_KEY']);
            }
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
            foreach (['url', 'URL', 'endpoint'] as $key) {
                if (isset($metadata[$key]) && trim(strval($metadata[$key])) !== '') {
                    $candidate = trim(strval($metadata[$key]));
                    break;
                }
            }
        }
        if ($candidate === '') {
            $candidate = $this->getDefaultUrlForDriver($driver);
        }

        return $candidate !== '' ? $candidate : null;
    }
}

?>
