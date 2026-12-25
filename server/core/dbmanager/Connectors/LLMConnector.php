<?php

namespace Synth\Core\DbManager\Connectors;

use Synth\Core\Contracts\ApiKeyRef;
use Synth\Core\DbManager\Editor\ConnectorReadiness;

class LLMConnector
{

    private $table = "core_llm_connector";
    private static $quickstartTransportDefaults = null;

    private function normalizeConnectorUrlValue($value)
    {
        if (!is_string($value)) {
            return $value;
        }

        $trimmed = trim($value);
        return $trimmed === "" ? null : $trimmed;
    }

    private function normalizeConnectorRecord(array $data, bool $forWrite = false): array
    {
        if (array_key_exists("url", $data)) {
            $normalizedUrl = $this->normalizeConnectorUrlValue($data["url"]);
            if (!$forWrite && $normalizedUrl === null) {
                $normalizedUrl = "";
            }
            $data["url"] = $normalizedUrl;
        }

        if (self::usesAccountProjection($data['driver'] ?? '') && self::invalidKeyBinding($data)) throw new \DomainException('provider_key_invalid');

        // Rows read from the database show the key as one reference; data headed for it becomes the two typed columns.
        return $forWrite ? ApiKeyRef::columnsFromData($data) : ApiKeyRef::decorateRow($data);
    }

    private function normalizeConnectorRecords(array $rows): array
    {
        foreach ($rows as $index => $row) {
            if (is_array($row)) {
                $rows[$index] = $this->normalizeConnectorRecord($row);
            }
        }

        return $rows;
    }

    private function getApiKeyForBadge($apiBadgeId, ?array $connector = null): string
    {
        $row = is_array($connector) ? $connector : [];
        if ($apiBadgeId !== null) {
            $row['api_key_id'] = $apiBadgeId;
        }
        return ApiBadge::keyForConnector($row, self::defaultKeyLabel($row), strval($row['url'] ?? ''));
    }

    // The app-managed driver keeps its original game key and discovery path.
    public static function usesAccountProjection(string $driver): bool
    {
        return $driver !== 'player2json';
    }

    private const DEFAULT_MODELS = [
        'openaijson' => 'google/gemini-2.5-flash',
        'openrouterjson' => 'z-ai/glm-4.7',
        'google_openaijson' => 'google/gemini-2.5-flash',
        'groqjson' => 'llama-3.3-70b-versatile',
    ];

    private const GENERATION_TUNING = [
        'temperature', 'max_tokens', 'presence_penalty', 'frequency_penalty', 'repetition_penalty',
        'top_p', 'top_k', 'min_p', 'top_a', 'stop', 'reasoning_model', 'disable_model_reasoning',
        'remove_chain_of_thought', 'ENFORCE_JSON', 'PREFILL_JSON', 'json_schema', 'MAX_TOKENS_MEMORY',
        'rep_pen', 'newline_as_stopseq', 'use_default_badwordsids', 'eos_token', 'template', 'grammar',
    ];

    private const ROUTING_AND_EXTRAS = [
        'extra_parameters_enabled', 'extra_parameters', 'fallback_models', 'providers_sort',
        'providers_to_ignore', 'provider_quantizations', 'provider_max_price_input', 'provider_max_price_output',
    ];

    // Only the connector row controls routing, transport options and extra request fields.
    private const TUNING = [
        ...self::GENERATION_TUNING,
        ...self::ROUTING_AND_EXTRAS,
        'quickstart_managed', 'quickstart_server_type', 'quickstart_scope', 'quickstart_timeout',
        'disable_streaming', 'lmstudio_compat', 'remove_action_prompt', 'block_none',
    ];

    // Profiles and NPCs can tune generation, but cannot replace a driver, its transport or the selected row.
    public static function allowsProfileOverride(array $path): bool
    {
        if ($path[0] !== 'CONNECTOR') {
            return !in_array($path[0], [
                'CURRENT_CONNECTOR', 'SYNTH_CORE_CURRENT_CONNECTOR_DATA', 'currentConnectorData',
                'SYNTH_CORE_CURRENT_PROFILE_DATA', 'SYNTH_REQUEST_EVENT', 'SYNTH_CHAT_ROTATION',
                'SYNTH_PROTOCOL_REQUEST_CLAIMED', 'overrideParameters', 'mockConnectorSend', 'GLOBALS',
            ], true);
        }

        if (isset($path[1]) && !self::usesAccountProjection($path[1])) return true;

        return count($path) === 3 && \Synth\Drivers\Llm\LlmWrapper::hasLegacyConnector($path[1])
            && in_array($path[2], self::GENERATION_TUNING, true);
    }

    private static function tuning(array $row): array
    {
        $raw = $row['metadata'] ?? null;
        $metadata = is_string($raw) ? json_decode($raw, true) : $raw;
        $settings = array_intersect_key(is_array($metadata) ? $metadata : [], array_flip(self::TUNING));
        // Drivers copy extra parameters into the request body after setting the model and routing.
        if (is_array($settings['extra_parameters'] ?? null)) {
            foreach ($settings['extra_parameters'] as $key => $_) {
                if (in_array(strtolower((string) $key), [
                    'model', 'models', 'fallback_models', 'route', 'provider', 'service', 'driver', 'url', 'endpoint', 'headers',
                    'authorization', 'api_key', 'api_key_id', 'local_api_key_id',
                ], true)) {
                    unset($settings['extra_parameters'][$key]);
                }
            }
        }
        return $settings;
    }

    // Only the saved service selects a provider default.
    public static function defaultKeyLabel(array $row): string
    {
        $service = strtolower(trim(strval($row['service'] ?? '')));
        return ['openrouter' => 'OpenRouter', 'openai' => 'OpenAI', 'google' => 'Google', 'groq' => 'Groq', 'nanogpt' => 'Nano-GPT', 'ploofy' => 'Ploofy'][$service] ?? '';
    }

    // Reject ambiguous or malformed selections before decoration can turn them into an unbound row.
    public static function invalidKeyBinding(array $row): bool
    {
        $local = $row['local_api_key_id'] ?? null;
        if ($local !== null) {
            return isset($row['api_key_id']) || (!is_int($local) && !is_string($local))
                || ApiKeyRef::parse('local:' . $local) === null;
        }
        return isset($row['api_key_id']) && ApiKeyRef::fromAny($row) === null;
    }

    public static function endpoint(array $row): string
    {
        return trim((string) ($row['url'] ?? ''));
    }

    public static function validEndpoint(string $url): bool
    {
        if (preg_match('/[\x00-\x20\x7f\\\\]/', $url) || !filter_var($url, FILTER_VALIDATE_URL)) return false;
        $parts = parse_url($url);
        return is_array($parts) && in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            && !empty($parts['host']) && ($parts['port'] ?? 1) > 0
            && !isset($parts['user']) && !isset($parts['pass']) && !isset($parts['fragment']);
    }

    // Never let an empty endpoint invoke the store's implicit provider origin.
    private static function dispatchKey(array $row, string $url, ?array &$account = null): string
    {
        $account = null;
        if (!self::validEndpoint($url)) throw new \DomainException('provider_unsupported');
        $selected = isset($row['api_key_id']);
        $key = ApiBadge::keyForConnector($row, self::defaultKeyLabel($row), $url, account: $account);
        $required = $selected || ConnectorReadiness::keyRequired('llm', (string) ($row['driver'] ?? ''), ['url' => $url] + $row);
        if (($required && trim($key) === '') || preg_match('/[\x00-\x1f\x7f]/', $key)) {
            throw new \DomainException('provider_key_unavailable');
        }
        return $key;
    }

    // Some callers project the row after constructing the driver. Check the live settings at each send.
    public static function assertLegacyTransport(string $driver, ?array $row, array $parameters = []): void
    {
        if (!self::usesAccountProjection($driver)) return;
        $settings = \Synth\Bootstrap::config('CONNECTOR')[$driver] ?? [];
        $url = $settings['url'] ?? '';
        // Drivers may merge call parameters last. Only the connector can select a model or fallback route.
        if (array_key_exists('model', $parameters)) {
            $model = $parameters['model'];
            if (!is_string($model) || trim($model) === '' || $model !== ($settings['model'] ?? null)
                || $driver === 'koboldcppjson') {
                throw new \DomainException('provider_unsupported');
            }
        }
        foreach (['models', 'fallback_models', 'route', 'provider'] as $key) {
            if (array_key_exists($key, $parameters)) throw new \DomainException('provider_unsupported');
        }
        if ($row === null) {
            // Legacy config-only callers have no stored binding to resolve.
            if (($settings['API_KEY'] ?? '') !== '') {
                if (!is_string($url) || !self::validEndpoint($url)) throw new \DomainException('provider_unsupported');
            }
            return;
        }

        // Two rows can share the same endpoint, model and account but route requests differently.
        $expected = self::tuning($row);
        foreach (self::ROUTING_AND_EXTRAS as $field) {
            if (array_key_exists($field, $settings) !== array_key_exists($field, $expected)
                || ($settings[$field] ?? null) !== ($expected[$field] ?? null)) {
                throw new \DomainException('provider_unsupported');
            }
        }
        $extras = \synthGetEnabledConnectorExtraParameters($settings);
        if (array_intersect_key($extras, array_flip(['model', 'models', 'fallback_models', 'route', 'provider']))
            || ($row['driver'] ?? null) !== $driver || $url !== self::endpoint($row)
            || (isset(self::DEFAULT_MODELS[$driver]) && ($settings['model'] ?? null) !== ($row['model'] ?? self::DEFAULT_MODELS[$driver]))
            || ($driver === 'openrouterjson' && ($settings['PROVIDER'] ?? '') !== ($row['provider'] ?? ''))) {
            throw new \DomainException('provider_unsupported');
        }
        if (self::invalidKeyBinding($row)) throw new \DomainException('provider_key_invalid');
        $row = ApiKeyRef::decorateRow($row);
        $key = self::dispatchKey($row, $url);
        if (($settings['API_KEY'] ?? null) !== $key) throw new \DomainException('provider_key_unavailable');
    }

    public function create($data)
    {
        $fields = [
            "label",
            "metadata",
            "url",
            "model",
            "provider",
            "driver",
            "service",
            "reasoning_model",
            "max_tokens",
            "enforce_json",
            "prefill_json",
            "api_key_id",
            "local_api_key_id",
            "json_schema",
            "temperature",
            "presence_penalty",
            "frequency_penalty",
            "repetition_penalty",
            "top_p",
            "top_k",
            "min_p",
            "top_a"
        ];

        $data = $this->normalizeConnectorRecord($data, true);

        foreach ($data as $k => $v) {
            if (($v === "" || $v === null) && $v !== "0" && $v !== false && $v !== 0) {
                $data[$k] = null;
            }
        }

        $filtered = array_intersect_key($data, array_flip($fields));
        return ApiBadge::lockedWrite($filtered['api_key_id'] ?? null, fn() => (new \Synth\Core\DbManager\Dao\LlmConnectorRowsDao(\Synth\Bootstrap::db()))->insertReturningId($this->table, $filtered), 0);
    }

    public function readAll()
    {
        return $this->normalizeConnectorRecords((new \Synth\Core\DbManager\Dao\LlmConnectorRowsDao(\Synth\Bootstrap::db()))->allRows($this->table));
    }

    // Url and model only (never a key or metadata) of every connector that names both: one query for the health check.
    public function endpointRows()
    {
        return (new \Synth\Core\DbManager\Dao\LlmConnectorRowsDao(\Synth\Bootstrap::db()))->endpointRows($this->table);
    }

    public function readOne($id)
    {
        $id = intval($id);
        $data = (new \Synth\Core\DbManager\Dao\LlmConnectorRowsDao(\Synth\Bootstrap::db()))->oneRow($this->table, $id);

        if (!is_array($data)) {
            return $data;
        }

        return $this->normalizeConnectorRecord($data);
    }

    public function getById($id)
    {
        return $this->readOne($id);
    }

    public function update($id, $data)
    {
        $fields = [
            "label",
            "metadata",
            "url",
            "model",
            "provider",
            "driver",
            "service",
            "reasoning_model",
            "max_tokens",
            "enforce_json",
            "prefill_json",
            "api_key_id",
            "local_api_key_id",
            "json_schema",
            "temperature",
            "presence_penalty",
            "frequency_penalty",
            "repetition_penalty",
            "top_p",
            "top_k",
            "min_p",
            "top_a"
        ];

        $data = $this->normalizeConnectorRecord($data, true);

        foreach ($data as $k => $v) {
            if (($v === "" || $v === null) && $v !== "0" && $v !== false && $v !== 0) {
                $data[$k] = null;
            }
        }

        $id = intval($id);
        $filtered = array_intersect_key($data, array_flip($fields));
        return ApiBadge::lockedWrite($filtered['api_key_id'] ?? null, fn() => (new \Synth\Core\DbManager\Dao\LlmConnectorRowsDao(\Synth\Bootstrap::db()))->updateRow($this->table, $filtered, $id), false);
    }

    public function delete($id)
    {
        $id = intval($id);
        return (new \Synth\Core\DbManager\Dao\LlmConnectorRowsDao(\Synth\Bootstrap::db()))->deleteRow($this->table, $id);
    }

    public function truncate($restart = false, $cascade = false)
    {
        return (new \Synth\Core\DbManager\Dao\LlmConnectorRowsDao(\Synth\Bootstrap::db()))->truncate($this->table, $restart, $cascade);
    }

    public function getLastError()
    {
        return (new \Synth\Core\DbManager\Dao\LlmConnectorRowsDao(\Synth\Bootstrap::db()))->lastError();
    }

    public function getDriver($id)
    {
        $driver = $this->readOne($id)["driver"];
        return new $driver();
    }

    public function getAllFk($fieldName)
    {
        // The API key list is the only supported foreign key.
        if ($fieldName !== "api_key_id") {
            return []; // Unknown FK
        }

        return (new \Synth\Core\DbManager\Dao\ApiKeyRowsDao(\Synth\Bootstrap::db()))->labels('lower_label');
    }

    public function clone($id)
    {
        $id = intval($id);
        $original = $this->readOne($id);

        if (!$original) {
            return false; // Original record not found
        }

        unset($original['id']); // Remove the ID to create a new record
        $original['label'] = $original['label'] . ' (Copy)'; // Modify label to indicate it's a clone

        return $this->create($original);
    }

    // Explicit OpenAI-compatible config for the native typed turn; never touches \Synth\Bootstrap::config("CONNECTOR").
    public function dialogueProviderConfig(array $row): array
    {
        $row = $this->normalizeConnectorRecord($row);
        $url = trim(strval($row['url'] ?? ''));
        $model = trim(strval($row['model'] ?? ''));
        if ($url === '' || $model === '') throw new \DomainException('provider_unsupported');
        return [
            'url' => $url,
            'model' => $model,
            'api_key' => self::usesAccountProjection($row['driver'] ?? '')
                ? self::dispatchKey($row, $url)
                : $this->getApiKeyForBadge($row['api_key_id'] ?? null, $row),
            'max_tokens' => intval($row['max_tokens'] ?? 1024),
            'temperature' => floatval($row['temperature'] ?? 1.0),
            'top_p' => floatval($row['top_p'] ?? 1.0),
            'presence_penalty' => floatval($row['presence_penalty'] ?? 0.0),
            'frequency_penalty' => floatval($row['frequency_penalty'] ?? 0.0),
        ];
    }

    // Project the exact row in isolation. Never inherit a previous actor's routing metadata, extras or credentials.
    public function diarySettings(array $row, ?array &$account): array
    {
        $driver = $row['driver'];
        $had = \Synth\Bootstrap::exists('CONNECTOR');
        $previous = \Synth\Bootstrap::config('CONNECTOR');
        $defaults = self::$quickstartTransportDefaults;
        try {
            self::$quickstartTransportDefaults = null;
            \Synth\Bootstrap::set('CONNECTOR', []);
            $this->project($row, $account);
            $settings = \Synth\Bootstrap::config('CONNECTOR')[$driver];
            unset($settings['fallback_models']);
            if (trim((string) ($settings['API_KEY'] ?? '')) === '') {
                if (($settings['API_KEY'] ?? '') !== '' || ConnectorReadiness::keyRequired('llm', $driver, $row)) {
                    throw new \DomainException('provider_key_unavailable');
                }
                $account = null;
            }
            return $settings;
        } finally {
            self::$quickstartTransportDefaults = $defaults;
            if ($had) \Synth\Bootstrap::set('CONNECTOR', $previous);
            else \Synth\Bootstrap::forget('CONNECTOR');
        }
    }

    public function setOldGlobals($currentConnectorData)
    {
        $this->project($currentConnectorData);
    }

    private function project($currentConnectorData, ?array &$account = null)
    {
        $account = null;
        $currentConnectorData = $this->normalizeConnectorRecord($currentConnectorData);
        $driver = $currentConnectorData['driver'] ?? '';
        if (!is_string($driver) || !\Synth\Drivers\Llm\LlmWrapper::hasLegacyConnector($driver)) {
            throw new \DomainException('provider_unsupported');
        }
        if (self::usesAccountProjection($driver)) {
            $metadata = self::tuning($currentConnectorData);
            $url = self::endpoint($currentConnectorData);
            $apiKey = self::dispatchKey($currentConnectorData, $url, $account);

            // A new row must supply its own routes and extras.
            foreach (self::ROUTING_AND_EXTRAS as $key) {
                \Synth\Bootstrap::unsetPath('CONNECTOR', [$driver, $key]);
            }
        }

        if ($driver === "openaijson") {
            $quickstartManaged = filter_var($metadata['quickstart_managed'] ?? false, FILTER_VALIDATE_BOOLEAN);
            // Restore the prior request defaults after any sequence of managed connectors.
            // The next connector's explicit metadata is applied below and takes precedence.
            if ($quickstartManaged && self::$quickstartTransportDefaults === null) {
                self::$quickstartTransportDefaults = array_intersect_key(
                    \Synth\Bootstrap::config("CONNECTOR")["openaijson"] ?? [],
                    array_flip(['disable_streaming', 'lmstudio_compat'])
                );
            } elseif (!$quickstartManaged && self::$quickstartTransportDefaults !== null) {
                foreach (['disable_streaming', 'lmstudio_compat'] as $key) {
                    \Synth\Bootstrap::unsetPath('CONNECTOR', ["openaijson", $key]);
                    if (array_key_exists($key, self::$quickstartTransportDefaults)) {
                        \Synth\Bootstrap::setPath('CONNECTOR', ["openaijson", $key], self::$quickstartTransportDefaults[$key]);
                    }
                }
                self::$quickstartTransportDefaults = null;
            }
            \Synth\Bootstrap::unsetPath('CONNECTOR', ["openaijson", "quickstart_managed"]); \Synth\Bootstrap::unsetPath('CONNECTOR', ["openaijson", "quickstart_timeout"]);

            \Synth\Bootstrap::setPath('CONNECTOR', ["openaijson", "url"], $url);
            \Synth\Bootstrap::setPath('CONNECTOR', ["openaijson", "model"], $currentConnectorData["model"] ?? self::DEFAULT_MODELS[$driver]);

            \Synth\Bootstrap::setPath('CONNECTOR', ["openaijson", "reasoning_model"], $currentConnectorData["reasoning_model"] ?? false);
            \Synth\Bootstrap::setPath('CONNECTOR', ["openaijson", "max_tokens"], $currentConnectorData["max_tokens"] ?? '1024');
            \Synth\Bootstrap::setPath('CONNECTOR', ["openaijson", "temperature"], $currentConnectorData["temperature"] ?? 1.0);
            \Synth\Bootstrap::setPath('CONNECTOR', ["openaijson", "presence_penalty"], $currentConnectorData["presence_penalty"] ?? 0.0);
            \Synth\Bootstrap::setPath('CONNECTOR', ["openaijson", "frequency_penalty"], $currentConnectorData["frequency_penalty"] ?? 0.0);
            \Synth\Bootstrap::setPath('CONNECTOR', ["openaijson", "repetition_penalty"], $currentConnectorData["repetition_penalty"] ?? 1.0);
            \Synth\Bootstrap::setPath('CONNECTOR', ["openaijson", "top_p"], $currentConnectorData["top_p"] ?? 1.0);
            \Synth\Bootstrap::setPath('CONNECTOR', ["openaijson", "top_k"], $currentConnectorData["top_k"] ?? 0.0);
            \Synth\Bootstrap::setPath('CONNECTOR', ["openaijson", "min_p"], $currentConnectorData["min_p"] ?? 0.0);
            \Synth\Bootstrap::setPath('CONNECTOR', ["openaijson", "top_a"], $currentConnectorData["top_a"] ?? 0.0);
            \Synth\Bootstrap::setPath('CONNECTOR', ["openaijson", "ENFORCE_JSON"], $currentConnectorData["enforce_json"] ?? true);
            \Synth\Bootstrap::setPath('CONNECTOR', ["openaijson", "PREFILL_JSON"], $currentConnectorData["prefill_json"] ?? false);
            \Synth\Bootstrap::setPath('CONNECTOR', ["openaijson", "API_KEY"], $apiKey);
            \Synth\Bootstrap::setPath('CONNECTOR', ["openaijson", "json_schema"], $currentConnectorData["json_schema"] ?? false);
        } else if ($driver === "koboldcppjson") {
            // Keep the selected core record authoritative; otherwise workers silently use the global fallback endpoint.
            $settings = \Synth\Bootstrap::config('CONNECTOR')['koboldcppjson'] ?? [];
            $settings['url'] = $url;
            foreach (['max_tokens','temperature','top_p','top_k','min_p'] as $key) {
                if (isset($currentConnectorData[$key])) $settings[$key] = $currentConnectorData[$key];
            }
            if (isset($currentConnectorData['repetition_penalty'])) $settings['rep_pen'] = $currentConnectorData['repetition_penalty'];
            $settings['API_KEY'] = $apiKey;
            \Synth\Bootstrap::setAt('CONNECTOR', 'koboldcppjson', $settings);

        } else if ($driver === "openrouterjson") {

            \Synth\Bootstrap::setPath('CONNECTOR', ["openrouterjson", "url"], $url);
            \Synth\Bootstrap::setPath('CONNECTOR', ["openrouterjson", "model"], $currentConnectorData["model"] ?? self::DEFAULT_MODELS[$driver]);
            \Synth\Bootstrap::setPath('CONNECTOR', ["openrouterjson", "PROVIDER"], $currentConnectorData["provider"] ?? '');
            \Synth\Bootstrap::setPath('CONNECTOR', ["openrouterjson", "reasoning_model"], $currentConnectorData["reasoning_model"] ?? false);
            \Synth\Bootstrap::setPath('CONNECTOR', ["openrouterjson", "max_tokens"], $currentConnectorData["max_tokens"] ?? '1024');
            \Synth\Bootstrap::setPath('CONNECTOR', ["openrouterjson", "temperature"], $currentConnectorData["temperature"] ?? 1.0);
            \Synth\Bootstrap::setPath('CONNECTOR', ["openrouterjson", "presence_penalty"], $currentConnectorData["presence_penalty"] ?? 0.0);
            \Synth\Bootstrap::setPath('CONNECTOR', ["openrouterjson", "frequency_penalty"], $currentConnectorData["frequency_penalty"] ?? 0.0);
            \Synth\Bootstrap::setPath('CONNECTOR', ["openrouterjson", "repetition_penalty"], $currentConnectorData["repetition_penalty"] ?? 1.0);
            \Synth\Bootstrap::setPath('CONNECTOR', ["openrouterjson", "top_p"], $currentConnectorData["top_p"] ?? 1.0);
            \Synth\Bootstrap::setPath('CONNECTOR', ["openrouterjson", "top_k"], $currentConnectorData["top_k"] ?? 0.0);
            \Synth\Bootstrap::setPath('CONNECTOR', ["openrouterjson", "min_p"], $currentConnectorData["min_p"] ?? 0.0);
            \Synth\Bootstrap::setPath('CONNECTOR', ["openrouterjson", "top_a"], $currentConnectorData["top_a"] ?? 0.0);
            \Synth\Bootstrap::setPath('CONNECTOR', ["openrouterjson", "ENFORCE_JSON"], $currentConnectorData["enforce_json"] ?? true);
            \Synth\Bootstrap::setPath('CONNECTOR', ["openrouterjson", "PREFILL_JSON"], $currentConnectorData["prefill_json"] ?? false);
            \Synth\Bootstrap::setPath('CONNECTOR', ["openrouterjson", "API_KEY"], $apiKey);
            \Synth\Bootstrap::setPath('CONNECTOR', ["openrouterjson", "json_schema"], $currentConnectorData["json_schema"] ?? false);
        } else if ($driver === "google_openaijson") {

            \Synth\Bootstrap::setPath('CONNECTOR', ["google_openaijson", "url"], $url);
            \Synth\Bootstrap::setPath('CONNECTOR', ["google_openaijson", "model"], $currentConnectorData["model"] ?? self::DEFAULT_MODELS[$driver]);
            \Synth\Bootstrap::setPath('CONNECTOR', ["google_openaijson", "PROVIDER"], $currentConnectorData["provider"] ?? '');
            \Synth\Bootstrap::setPath('CONNECTOR', ["google_openaijson", "reasoning_model"], $currentConnectorData["reasoning_model"] ?? false);
            \Synth\Bootstrap::setPath('CONNECTOR', ["google_openaijson", "max_tokens"], $currentConnectorData["max_tokens"] ?? '1024');
            \Synth\Bootstrap::setPath('CONNECTOR', ["google_openaijson", "temperature"], $currentConnectorData["temperature"] ?? 1.0);
            \Synth\Bootstrap::setPath('CONNECTOR', ["google_openaijson", "presence_penalty"], $currentConnectorData["presence_penalty"] ?? 0.0);
            \Synth\Bootstrap::setPath('CONNECTOR', ["google_openaijson", "frequency_penalty"], $currentConnectorData["frequency_penalty"] ?? 0.0);
            \Synth\Bootstrap::setPath('CONNECTOR', ["google_openaijson", "repetition_penalty"], $currentConnectorData["repetition_penalty"] ?? 1.0);
            \Synth\Bootstrap::setPath('CONNECTOR', ["google_openaijson", "top_p"], $currentConnectorData["top_p"] ?? 1.0);
            \Synth\Bootstrap::setPath('CONNECTOR', ["google_openaijson", "top_k"], $currentConnectorData["top_k"] ?? 0.0);
            \Synth\Bootstrap::setPath('CONNECTOR', ["google_openaijson", "min_p"], $currentConnectorData["min_p"] ?? 0.0);
            \Synth\Bootstrap::setPath('CONNECTOR', ["google_openaijson", "top_a"], $currentConnectorData["top_a"] ?? 0.0);
            \Synth\Bootstrap::setPath('CONNECTOR', ["google_openaijson", "ENFORCE_JSON"], $currentConnectorData["enforce_json"] ?? true);
            \Synth\Bootstrap::setPath('CONNECTOR', ["google_openaijson", "PREFILL_JSON"], $currentConnectorData["prefill_json"] ?? false);
            \Synth\Bootstrap::setPath('CONNECTOR', ["google_openaijson", "API_KEY"], $apiKey);
            \Synth\Bootstrap::setPath('CONNECTOR', ["google_openaijson", "json_schema"], $currentConnectorData["json_schema"] ?? false);
        } else if ($driver === "groqjson") {

            \Synth\Bootstrap::setPath('CONNECTOR', ["groqjson", "url"], $url);
            \Synth\Bootstrap::setPath('CONNECTOR', ["groqjson", "model"], $currentConnectorData["model"] ?? self::DEFAULT_MODELS[$driver]);
            \Synth\Bootstrap::setPath('CONNECTOR', ["groqjson", "reasoning_model"], $currentConnectorData["reasoning_model"] ?? false);
            \Synth\Bootstrap::setPath('CONNECTOR', ["groqjson", "max_tokens"], $currentConnectorData["max_tokens"] ?? '1024');
            \Synth\Bootstrap::setPath('CONNECTOR', ["groqjson", "temperature"], $currentConnectorData["temperature"] ?? 1.0);
            \Synth\Bootstrap::setPath('CONNECTOR', ["groqjson", "presence_penalty"], $currentConnectorData["presence_penalty"] ?? 0.0);
            \Synth\Bootstrap::setPath('CONNECTOR', ["groqjson", "frequency_penalty"], $currentConnectorData["frequency_penalty"] ?? 0.0);
            \Synth\Bootstrap::setPath('CONNECTOR', ["groqjson", "repetition_penalty"], $currentConnectorData["repetition_penalty"] ?? 1.0);
            \Synth\Bootstrap::setPath('CONNECTOR', ["groqjson", "top_p"], $currentConnectorData["top_p"] ?? 1.0);
            \Synth\Bootstrap::setPath('CONNECTOR', ["groqjson", "top_k"], $currentConnectorData["top_k"] ?? 0.0);
            \Synth\Bootstrap::setPath('CONNECTOR', ["groqjson", "min_p"], $currentConnectorData["min_p"] ?? 0.0);
            \Synth\Bootstrap::setPath('CONNECTOR', ["groqjson", "top_a"], $currentConnectorData["top_a"] ?? 0.0);
            \Synth\Bootstrap::setPath('CONNECTOR', ["groqjson", "ENFORCE_JSON"], $currentConnectorData["enforce_json"] ?? true);
            \Synth\Bootstrap::setPath('CONNECTOR', ["groqjson", "PREFILL_JSON"], $currentConnectorData["prefill_json"] ?? false);
            \Synth\Bootstrap::setPath('CONNECTOR', ["groqjson", "API_KEY"], $apiKey);
            \Synth\Bootstrap::setPath('CONNECTOR', ["groqjson", "json_schema"], false); // Force disabled for Groq - not supported on most models
        } else if ($currentConnectorData["driver"] == "player2json") {

            $gameKey = "SYNTH";
            if (!empty($currentConnectorData["api_key_id"])) {
                $apiKey = ApiBadge::keyForConnector($currentConnectorData, self::defaultKeyLabel($currentConnectorData),
                    strval($currentConnectorData['url'] ?? ''), account: $account);
                if (!empty($apiKey)) {
                    $gameKey = $apiKey;
                }
            }

            \Synth\Bootstrap::setPath('CONNECTOR', ["player2json", "url"], $currentConnectorData["url"] ?? 'http://127.0.0.1:4315/v1/chat/completions');
            \Synth\Bootstrap::setPath('CONNECTOR', ["player2json", "model"], $currentConnectorData["model"] ?? '');
            \Synth\Bootstrap::setPath('CONNECTOR', ["player2json", "reasoning_model"], $currentConnectorData["reasoning_model"] ?? false);
            \Synth\Bootstrap::setPath('CONNECTOR', ["player2json", "max_tokens"], $currentConnectorData["max_tokens"] ?? '1024');
            \Synth\Bootstrap::setPath('CONNECTOR', ["player2json", "temperature"], $currentConnectorData["temperature"] ?? 1.0);
            \Synth\Bootstrap::setPath('CONNECTOR', ["player2json", "presence_penalty"], $currentConnectorData["presence_penalty"] ?? 0.0);
            \Synth\Bootstrap::setPath('CONNECTOR', ["player2json", "frequency_penalty"], $currentConnectorData["frequency_penalty"] ?? 0.0);
            \Synth\Bootstrap::setPath('CONNECTOR', ["player2json", "repetition_penalty"], $currentConnectorData["repetition_penalty"] ?? 1.0);
            \Synth\Bootstrap::setPath('CONNECTOR', ["player2json", "top_p"], $currentConnectorData["top_p"] ?? 1.0);
            \Synth\Bootstrap::setPath('CONNECTOR', ["player2json", "top_k"], $currentConnectorData["top_k"] ?? 0.0);
            \Synth\Bootstrap::setPath('CONNECTOR', ["player2json", "min_p"], $currentConnectorData["min_p"] ?? 0.0);
            \Synth\Bootstrap::setPath('CONNECTOR', ["player2json", "top_a"], $currentConnectorData["top_a"] ?? 0.0);
            \Synth\Bootstrap::setPath('CONNECTOR', ["player2json", "ENFORCE_JSON"], $currentConnectorData["enforce_json"] ?? true);
            \Synth\Bootstrap::setPath('CONNECTOR', ["player2json", "PREFILL_JSON"], $currentConnectorData["prefill_json"] ?? false);
            \Synth\Bootstrap::setPath('CONNECTOR', ["player2json", "API_KEY"], $gameKey);
            \Synth\Bootstrap::setPath('CONNECTOR', ["player2json", "player2_game_key"], $gameKey);
            \Synth\Bootstrap::setPath('CONNECTOR', ["player2json", "json_schema"], $currentConnectorData["json_schema"] ?? false);

            $metadata = json_decode($currentConnectorData['metadata'] ?? '{}', true);
            if (is_array($metadata)) {
                foreach ($metadata as $key => $value) {
                    \Synth\Bootstrap::setPath('CONNECTOR', ["player2json", $key], $value);
                }
            }
            return;
        }

        foreach ($metadata as $key => $value) {
            \Synth\Bootstrap::setPath('CONNECTOR', [$driver, $key], $value);
        }
    }


    public function getConnector($currentConnectorData)
    {

        if (!isset($currentConnectorData["driver"]) || empty($currentConnectorData["driver"])) {
            throw new \Exception("Invalid connector data: missing or empty 'driver' key");
        }

        require_once(dirname(__DIR__, 3) . '/drivers/llm/LlmWrapper.php');
        $connector = \Synth\Drivers\Llm\LlmWrapper::legacyConnector(strval($currentConnectorData["driver"]), $currentConnectorData);

        \Synth\Bootstrap::set('PATCH_PROMPT_ENFORCE_ACTIONS', false);
        \Synth\Bootstrap::set('COMMAND_PROMPT_ENFORCE_ACTIONS', "");
        error_log("[CORE SYSTEM] Action enforcement prompt hard-disabled for connector ID {$currentConnectorData["id"]} ({$currentConnectorData["driver"]}/{$currentConnectorData["model"]})");
        return $connector;

    }

}

?>
