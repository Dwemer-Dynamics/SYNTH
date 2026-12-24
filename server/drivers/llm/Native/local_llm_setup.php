<?php

require_once dirname(__DIR__, 3).'/lib' . '/settings.php';

function synthLocalLlmServerCatalog(): array
{
    return [
        'lm_studio' => ['label' => 'LM Studio', 'port' => 1234],
        'ollama' => ['label' => 'Ollama', 'port' => 11434],
        'llama_cpp' => ['label' => 'llama.cpp', 'port' => 8080],
        'koboldcpp' => ['label' => 'KoboldCPP', 'port' => 5001],
        'other' => ['label' => 'Other OpenAI-compatible server', 'port' => null],
    ];
}

function synthLocalLlmBoolish($value): bool
{
    return in_array(strtolower(trim(strval($value))), ['1', 'true', 'on', 'yes'], true);
}

// Literal private addresses avoid DNS rebinding; exclude link-local metadata services.
function synthLocalLlmValidateUrl(string $rawUrl): string
{
    $url = trim($rawUrl);
    $parts = @parse_url($url);
    if ($url === '' || strlen($url) > 2048 || preg_match('/[\x00-\x20\x7f\\\\]/', $url)
        || !is_array($parts)) {
        throw new InvalidArgumentException('Enter a valid local server URL.');
    }
    $scheme = strtolower(strval($parts['scheme'] ?? ''));
    $host = strtolower(trim(strval($parts['host'] ?? ''), '[]'));
    if (!in_array($scheme, ['http', 'https'], true) || $host === ''
        || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
        || (isset($parts['port']) && intval($parts['port']) < 1)) {
        throw new InvalidArgumentException('Use an HTTP or HTTPS endpoint without credentials, query, or fragment.');
    }
    if ($host === 'localhost') {
        $host = '127.0.0.1';
    }
    $packed = @inet_pton($host);
    $allowed = false;
    if ($packed !== false && strlen($packed) === 4) {
        $octets = array_values(unpack('C4', $packed));
        $allowed = $octets[0] === 127 || $octets[0] === 10
            || ($octets[0] === 172 && $octets[1] >= 16 && $octets[1] <= 31)
            || ($octets[0] === 192 && $octets[1] === 168);
    } elseif ($packed !== false && strlen($packed) === 16) {
        $allowed = $packed === str_repeat("\0", 15) . "\1" || (ord($packed[0]) & 0xfe) === 0xfc;
    }
    if (!$allowed) {
        throw new InvalidArgumentException('Use localhost or a private LAN IP for a local model server.');
    }
    $path = strval($parts['path'] ?? '');
    if (!preg_match('~/chat/completions$~', $path)) {
        throw new InvalidArgumentException('Enter the full chat endpoint, normally /v1/chat/completions.');
    }
    $host = strlen($packed ?: '') === 16 ? '[' . $host . ']' : $host;
    return $scheme . '://' . $host . (isset($parts['port']) ? ':' . intval($parts['port']) : '') . $path;
}

function synthLocalLlmNormalizeSetup(array $raw): array
{
    $serverType = strval($raw['server_type'] ?? 'lm_studio');
    $scope = strval($raw['scope'] ?? 'conversations');
    $catalog = synthLocalLlmServerCatalog();
    if (!isset($catalog[$serverType]) || !in_array($scope, ['conversations', 'all'], true)) {
        throw new InvalidArgumentException('Choose a supported server and routing option.');
    }
    $model = trim(strval($raw['model'] ?? ''));
    if ($model === '' || strlen($model) > 255 || preg_match('/[\x00-\x1f\x7f]/', $model)) {
        throw new InvalidArgumentException('Enter the model name loaded by your server (up to 255 bytes).');
    }
    $key = trim(strval($raw['api_key'] ?? ''));
    if (strlen($key) > 8192 || preg_match('/[\x00-\x1f\x7f]/', $key)) {
        throw new InvalidArgumentException('The API key is too long or contains unsupported characters.');
    }
    $timeout = filter_var($raw['timeout'] ?? 30, FILTER_VALIDATE_INT);
    if ($timeout === false || $timeout < 5 || $timeout > 120) {
        throw new InvalidArgumentException('Use a timeout from 5 to 120 seconds.');
    }
    return [
        'server_type' => $serverType, 'server_label' => $catalog[$serverType]['label'],
        'url' => synthLocalLlmValidateUrl(strval($raw['url'] ?? '')), 'model' => $model,
        'api_key' => $key, 'clear_api_key' => synthLocalLlmBoolish($raw['clear_api_key'] ?? false),
        'disable_streaming' => synthLocalLlmBoolish($raw['disable_streaming'] ?? false),
        'timeout' => $timeout, 'scope' => $scope,
    ];
}

function synthLocalLlmManagedConnector(): ?array
{
    // No database connection (the page rendered without one) means no managed connector, not a warning.
    if (!\Synth\Bootstrap::has('db')) return null;
    $row = (new \Synth\Core\DbManager\Dao\DriverLookupDao(\Synth\Bootstrap::db()))->managedLocalConnector();
    return is_array($row) && intval($row['id'] ?? 0) > 0 ? $row : null;
}

function synthLocalLlmCurrentSetup(): array
{
    $setup = [
        'server_type' => 'lm_studio', 'url' => 'http://127.0.0.1:1234/v1/chat/completions',
        'model' => '', 'timeout' => 30, 'disable_streaming' => false, 'scope' => 'conversations',
        'connector_id' => 0, 'has_api_key' => false, 'host_ip' => '', 'wsl_ip' => '',
    ];
    foreach (['Network/HOST_IP' => 'host_ip', 'Network/WSL_IP' => 'wsl_ip'] as $id => $field) {
        if (!\Synth\Bootstrap::has('db')) break;
        $row = (new \Synth\Core\DbManager\Dao\DriverLookupDao(\Synth\Bootstrap::db()))->confValue($id);
        $setup[$field] = trim(strval($row['value'] ?? ''));
    }
    if ($setup['host_ip'] !== '') {
        try {
            $setup['url'] = synthLocalLlmValidateUrl('http://' . $setup['host_ip'] . ':1234/v1/chat/completions');
        } catch (InvalidArgumentException $e) {
            // Stale network discovery must not create an unsafe suggested endpoint.
        }
    }
    $connector = synthLocalLlmManagedConnector();
    if ($connector !== null) {
        $metadata = json_decode(strval($connector['metadata'] ?? '{}'), true);
        $metadata = is_array($metadata) ? $metadata : [];
        $setup['server_type'] = isset(synthLocalLlmServerCatalog()[$metadata['quickstart_server_type'] ?? ''])
            ? $metadata['quickstart_server_type'] : 'other';
        try {
            $setup['url'] = synthLocalLlmValidateUrl(strval($connector['url'] ?? ''));
        } catch (InvalidArgumentException) {
            // A connector edited elsewhere may contain credentials or a private query string.
            $setup['url'] = '';
        }
        $setup['model'] = strval($connector['model'] ?? '');
        $setup['timeout'] = max(5, min(120, intval($metadata['quickstart_timeout'] ?? 30)));
        $setup['disable_streaming'] = synthLocalLlmBoolish($metadata['disable_streaming'] ?? false);
        $setup['scope'] = ($metadata['quickstart_scope'] ?? '') === 'all' ? 'all' : 'conversations';
        $setup['connector_id'] = intval($connector['id']);
        try {
            [$badgeId] = synthLocalLlmSavedCredential($connector, $setup + ['clear_api_key' => false, 'api_key' => '']);
            $setup['has_api_key'] = $badgeId !== null;
        } catch (InvalidArgumentException) {
            // Keep the saved selection intact but do not report an unusable key as available.
            $setup['has_api_key'] = false;
        }
    }
    return $setup;
}

// Test and Apply must agree on whether the saved key can still be used at this endpoint.
function synthLocalLlmSavedCredential(?array $existing, array $setup): array
{
    if ($setup['clear_api_key'] || (!isset($existing['api_key_id']) && !isset($existing['local_api_key_id']))) {
        return [null, ''];
    }
    try {
        $sameEndpoint = synthLocalLlmValidateUrl(strval($existing['url'] ?? '')) === $setup['url'];
    } catch (InvalidArgumentException $e) {
        $sameEndpoint = false;
    }
    if ($sameEndpoint && !\Synth\Core\DbManager\Connectors\LLMConnector::invalidKeyBinding($existing)) {
        $ref = \Synth\Core\Contracts\ApiKeyRef::fromAny($existing);
        $store = new \Synth\Core\DbManager\Dao\ApiBadgeDao(\Synth\Bootstrap::db());
        $key = $store->secretForEndpoint($ref, $setup['url'], requireOrigin: true);
        if (trim($key) !== '' && !preg_match('/[\x00-\x1f\x7f]/', $key)) {
            return [$ref->toString(), $key];
        }
    }
    if ($setup['api_key'] !== '') return [null, ''];
    throw new InvalidArgumentException('Check the saved key and endpoint, enter a key or choose Clear saved key.');
}

// Connector, credential association, and routing must become visible together.
function synthLocalLlmApplySetup(array $raw): array
{
    $setup = synthLocalLlmNormalizeSetup($raw);
    $db = \Synth\Bootstrap::db();
    $session = new \Synth\Core\DbManager\Dao\SessionControlDao($db);
    if (!$session->queryBegin()) {
        throw new RuntimeException('Could not begin local model setup.');
    }
    try {
        // Serialize this wizard only, including concurrent requests from separate sessions.
        if (!\Synth\Core\DbManager\Dao\LlmConnectorDao::current($db)->lockLocalSetup()) {
            throw new RuntimeException('Could not lock local model setup.');
        }
        $player2 = ['value' => \Synth\Managers\ConfigManager\ConfigManager::shared()->get('conf', 'PLAYER2_FORCE_ALL_LLM')];
        if (synthLocalLlmBoolish($player2['value'] ?? false)) {
            throw new InvalidArgumentException('Turn off Use Player 2 for LLMs and save Quickstart before applying local routing.');
        }
        $profileDao = \Synth\Core\DbManager\Dao\ProfileDao::current($db);
        $profiles = $profileDao->lockDefaultIds();
        if (!$profiles) {
            throw new InvalidArgumentException('No default NPC or narrator profile exists. Configure a default profile first.');
        }
        $existing = synthLocalLlmManagedConnector();
        [$badgeId, $savedKey] = synthLocalLlmSavedCredential($existing, $setup);
        if ($setup['api_key'] !== '' && !$setup['clear_api_key']
            && !hash_equals($savedKey, $setup['api_key'])) {
            // Never overwrite a badge that another connector may share.
            // A local server's key is a SYNTH-only key: it never leaves this mod and needs no provider or origin.
            $badgeId = (new \Synth\Core\DbManager\Connectors\ApiBadge())->create([
                'store' => 'local', 'label' => 'Quickstart Local LLM ' . bin2hex(random_bytes(4)), 'api_key' => $setup['api_key'],
            ]);
            if ($badgeId === '') {
                throw new RuntimeException('Could not create the local model credential.');
            }
        }
        $metadata = json_decode(strval($existing['metadata'] ?? '{}'), true);
        $metadata = is_array($metadata) ? $metadata : [];
        $metadata = array_merge($metadata, [
            'quickstart_managed' => true, 'quickstart_server_type' => $setup['server_type'],
            'quickstart_scope' => $setup['scope'], 'quickstart_timeout' => $setup['timeout'],
            'disable_streaming' => $setup['disable_streaming'],
            'lmstudio_compat' => $setup['server_type'] === 'lm_studio',
        ]);
        $payload = [
            'label' => 'Local LLM - ' . $setup['server_label'],
            'metadata' => json_encode($metadata, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'url' => $setup['url'], 'model' => $setup['model'], 'provider' => 'local', 'service' => 'custom',
            'driver' => 'openaijson', 'api_key_id' => $badgeId,
        ];
        $connectors = new \Synth\Core\DbManager\Connectors\LLMConnector();
        $id = intval($existing['id'] ?? 0);
        if ($id > 0) {
            if (!$connectors->update($id, $payload)) {
                throw new RuntimeException('Could not update the local model connector.');
            }
        } else {
            $id = intval($connectors->create($payload + [
                'reasoning_model' => 0, 'max_tokens' => 512, 'enforce_json' => 1,
                'prefill_json' => 0, 'json_schema' => 0, 'temperature' => 0.7,
            ]));
            if ($id <= 0) {
                throw new RuntimeException('Could not create the local model connector.');
            }
        }
        $fields = ['llm_primary_id', 'llm_secondary_id', 'llm_tertiary_id', 'llm_quaternary_id'];
        if ($setup['scope'] === 'all') {
            $fields[] = 'diary_connector_id';
            $fields[] = 'llm_formatter_id';
        }
        if (!$profileDao->routeConnectors($profiles, $fields, $id)) {
            throw new RuntimeException('Could not route default profile connectors.');
        }
        if ($setup['scope'] === 'all') {
            // Only the background preset may fill Small. Keep explicit assignments.
            if (synthGetGeneralSettingInt('CORE_CONNECTOR_SMALL', 0) === 0
                && \Synth\Drivers\Llm\PlayerRewriteDriver::supportsDecisionChat($payload + ($existing ?: []))
                && !synthSetGeneralSetting('CORE_CONNECTOR_SMALL', $id)) {
                throw new RuntimeException('Could not select the local Small Tasks Model.');
            }
            foreach (['CORE_CONNECTOR_PLAYER', 'CORE_CONNECTOR_SUMMARY', 'CORE_CONNECTOR_MEDIUMTERM',
                'CORE_CONNECTOR_SCENECLASSIFIER', 'CORE_CONNECTOR_PROFILES', 'CORE_CONNECTOR_DIRECTOR',
                'RELLLM_CONNECTOR', 'CORE_CONNECTOR_WORLDKNOWLEDGE_CUSTOM'] as $field) {
                if (!synthSetGeneralSetting($field, $id)) {
                    throw new RuntimeException('Could not route background task connectors.');
                }
            }
        }
        $singleModel = array_key_exists('single_model', $raw)
            ? synthLocalLlmBoolish($raw['single_model'])
            : synthGetGeneralSettingBool('SINGLE_MODEL_MODE', false);
        $paused = [];
        if (!$singleModel) {
            // Pause background Sentiment Relationships on local setups unless Single Model Mode handles contention.
            foreach (\Synth\Managers\Setup\Quickstart::LOCAL_PAUSE_SETTINGS as $key => $label) {
                if (!synthSetGeneralSetting($key, 'false', synthGetSchemaDescription($key))) {
                    throw new RuntimeException('Could not pause ' . $label . ' for local model setup.');
                }
                $paused[$key] = $label;
            }
        }
        if (!$session->queryCommit()) {
            throw new RuntimeException('Could not commit local model setup.');
        }
        $message = $paused !== []
            ? 'Local model setup saved. Paused ' . implode(', ', array_values($paused)) . '. Custom profile assignments and speech settings are unchanged.'
            : 'Local model setup saved. Custom profile assignments and speech settings are unchanged.';
        return ['ok' => true, 'message' => $message, 'paused' => $paused,
            'connector_id' => $id, 'url' => $setup['url'], 'has_api_key' => $badgeId !== null && ($savedKey !== '' || $setup['api_key'] !== '')];
    } catch (Throwable $e) {
        $session->queryRollback();
        throw $e;
    }
}

// One bounded draft request; no database writes or transaction around HTTP.
function synthLocalLlmTestDraft(array $raw): array
{
    $setup = synthLocalLlmNormalizeSetup($raw);
    if ($setup['clear_api_key']) {
        $setup['api_key'] = '';
    } elseif ($setup['api_key'] === '') {
        [, $setup['api_key']] = synthLocalLlmSavedCredential(synthLocalLlmManagedConnector(), $setup);
    }
    if (!function_exists('curl_init')) {
        throw new InvalidArgumentException('The PHP cURL extension is required to test a local model.');
    }
    $headers = ['Content-Type: application/json', 'Accept: application/json'];
    if ($setup['api_key'] !== '') {
        $headers[] = 'Authorization: Bearer ' . $setup['api_key'];
    }
    $started = microtime(true);
    $responseBody = '';
    $responseTooLarge = false;
    $budget = $setup['timeout'] * 1000;
    $ch = curl_init($setup['url']);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode([
            'model' => $setup['model'], 'messages' => [['role' => 'user', 'content' => 'Reply with OK.']],
            'max_tokens' => 16, 'temperature' => 0, 'stream' => false,
        ], JSON_THROW_ON_ERROR),
        CURLOPT_HTTPHEADER => $headers, CURLOPT_RETURNTRANSFER => false,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_FOLLOWLOCATION => false, CURLOPT_MAXREDIRS => 0,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        CURLOPT_PROXY => '',
        CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$responseBody, &$responseTooLarge): int {
            if (strlen($responseBody) + strlen($chunk) > 262144) {
                $responseTooLarge = true;
                return 0;
            }
            $responseBody .= $chunk;
            return strlen($chunk);
        },
    ]);
    $slot = null;
    try {
        $slot = \Synth\Drivers\Llm\ModelSlot::enter($setup['url'], $setup['model'], $budget);
        curl_setopt($ch, CURLOPT_TIMEOUT_MS, $budget);
        if ($slot === null) {
            $response = curl_exec($ch);
        } else {
            // Check for waiting dialogue even while the server sends no response bytes.
            $multi = curl_multi_init();
            try {
                $response = false;
                if (curl_multi_add_handle($multi, $ch) === CURLM_OK) {
                    do {
                        $slot->check();
                        $status = curl_multi_exec($multi, $running);
                        if ($status !== CURLM_OK || !$running) {
                            break;
                        }
                        if (curl_multi_select($multi, 0.05) === -1) {
                            usleep(10000);
                        }
                    } while (true);
                    $done = curl_multi_info_read($multi);
                    $response = $status === CURLM_OK && ($done['result'] ?? null) === CURLE_OK;
                }
            } finally {
                curl_multi_remove_handle($multi, $ch);
                curl_multi_close($multi);
            }
        }
    } catch (\Synth\Drivers\Llm\ModelBusy $busy) {
        return ['ok' => false, 'message' => 'The shared model is busy. Retry the test when gameplay is idle.'];
    } finally {
        $slot?->release();
    }
    $httpCode = intval(curl_getinfo($ch, CURLINFO_HTTP_CODE));
    curl_close($ch);
    $elapsed = intval(round((microtime(true) - $started) * 1000));
    $decoded = json_decode($responseBody, true);
    $content = $decoded['choices'][0]['message']['content'] ?? null;
    if ($responseTooLarge) {
        $message = 'The local model response was too large.';
    } elseif ($response === false) {
        $message = 'Could not reach the local model. Check the URL, server binding, firewall, and timeout.';
    } elseif ($httpCode < 200 || $httpCode >= 300) {
        $message = 'The local model returned HTTP ' . $httpCode . '.';
    } elseif (!is_string($content) || trim($content) === '') {
        $message = 'The local model returned an empty or unsupported chat response.';
    } else {
        return ['ok' => true, 'message' => 'Local model responded successfully. Nothing was saved.', 'elapsed_ms' => $elapsed];
    }
    return ['ok' => false, 'message' => $message, 'elapsed_ms' => $elapsed];
}
