<?php

/**
 * TTS Studio's pronunciation rules (core_tts_pronunciation, through managers/TtsStudio/Native/tts_pronunciation.php);
 * included by routes.php.
 *
 * - GET    tts/pronunciations       {"available", "items": [rule], "tags": [world knowledge tag]}. A rule is {id,
 *                                   source_text, spoken_text, npc_names, races, tags, is_builtin, enabled}. Without the
 *                                   table, available is false and the built-in rules are listed read-only.
 * - POST   tts/pronunciations       {source_text, spoken_text, npc_names?, races?, tags?, enabled?} adds a custom rule.
 * - PATCH  tts/pronunciations/{id}  the same fields replace a custom rule; {"enabled": bool} alone turns any rule,
 *                                   built-in ones included, on or off.
 * - DELETE tts/pronunciations/{id}  removes a custom rule. Built-in rules are never changed or removed, only switched.
 * Writes answer {"ok": true} and the page reads the list again. Errors: 400 bad_body, 404 unknown_rule, 422
 * invalid_value, 503 unavailable.
 *
 * Gates: reads take the dashboard's management guard (allowed host, same-origin), as the edit API's reads; writes take
 * the edit API's write gate (LocalAccess, the management guard with origin evidence, and "X-Synth-Request: edit-api").
 * No query options. Nothing here calls a TTS provider: the page's Play buttons use the Audition route.
 */
declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 3) . '/lib/RequestBody.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';

if (!isset($route, $method)) {
    http_response_code(404);
    return;
}

(static function (string $route, string $method): void {
    if (!headers_sent()) {
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
    }
    $id = null;
    if ($route !== 'tts/pronunciations') {
        $idText = substr($route, strlen('tts/pronunciations/'));
        if (preg_match('/\A[1-9][0-9]{0,9}\z/', $idText) !== 1) {
            synthApiRefuse(404, 'Unknown pronunciation rule.', 'unknown_rule');
            return;
        }
        $id = (int) $idText;
    }
    $write = $method !== 'GET' && $method !== 'HEAD';
    if (PHP_SAPI !== 'cli' && ($write
        ? (!\Synth\Lib\LocalAccess::allows($_SERVER, synthManagementConfiguredHosts())
            || synthManagementRequestRefusal($_SERVER, 'browser', true) !== null
            || ($_SERVER['HTTP_X_SYNTH_REQUEST'] ?? '') !== 'edit-api')
        : synthManagementRequestRefusal($_SERVER, 'browser') !== null)) {
        synthApiRefuse(403, 'Request not allowed', 'forbidden');
        return;
    }
    if ($_GET !== []) {
        synthApiRefuse(400, 'This route takes no query options.', 'unknown_parameter');
        return;
    }

    // The fields a rule takes, with their byte limits; the dictionary trims and normalises them again.
    $limits = ['source_text' => 120, 'spoken_text' => 240, 'npc_names' => 512, 'races' => 512, 'tags' => 512];
    $body = [];
    if ($method === 'POST' || $method === 'PATCH') {
        \Synth\Lib\RequestBody::limit(8192);
        $raw = \Synth\Lib\RequestBody::read();
        try {
            $body = is_string($raw) && str_starts_with(ltrim($raw), '{') ? json_decode($raw, true, 4, JSON_THROW_ON_ERROR) : null;
        } catch (\JsonException) {
            $body = null;
        }
        $toggle = $method === 'PATCH' && is_array($body) && array_keys($body) === ['enabled'];
        if (!is_array($body) || $body === [] || array_is_list($body)
            || array_diff(array_keys($body), [...array_keys($limits), 'enabled'])
            || (array_key_exists('enabled', $body) && !is_bool($body['enabled']))
            || (!$toggle && array_filter(array_intersect_key($body, $limits), static fn ($value): bool => !is_string($value)) !== [])) {
            synthApiRefuse(400, 'Send a JSON object with source_text, spoken_text and optional npc_names, races, tags (text) and enabled (true or false).', 'bad_body');
            return;
        }
        if (!$toggle) {
            foreach ($limits as $field => $limit) {
                if (strlen(trim((string) ($body[$field] ?? ''))) > $limit || preg_match('/[\x00-\x1f\x7f]/', (string) ($body[$field] ?? '')) === 1) {
                    synthApiRefuse(422, str_replace('_', ' ', ucfirst($field)) . ' must be one line of at most ' . $limit . ' characters.', 'invalid_value');
                    return;
                }
            }
            if (trim((string) ($body['source_text'] ?? '')) === '' || trim((string) ($body['spoken_text'] ?? '')) === '') {
                synthApiRefuse(422, 'Both the written word and how to say it are needed.', 'invalid_value');
                return;
            }
        }
    }

    try {
        synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), ['run_db_updates' => false]);
        require_once dirname(__DIR__, 3) . '/managers/TtsStudio/Native/tts_pronunciation.php';
        $dictionary = new \SynthTtsPronunciationDictionary();
        if (!$write) {
            $items = array_map(static fn (array $row): array => [
                'id' => (int) ($row['id'] ?? 0),
                'source_text' => (string) ($row['source_text'] ?? ''),
                'spoken_text' => (string) ($row['spoken_text'] ?? ''),
                'npc_names' => (string) ($row['npc_names'] ?? ''),
                'races' => (string) ($row['races'] ?? ''),
                'tags' => (string) ($row['oghma_tags'] ?? ''),
                'is_builtin' => synthTtsPronunciationBoolean($row['is_builtin'] ?? false),
                'enabled' => synthTtsPronunciationBoolean($row['enabled'] ?? true),
            ], $dictionary->getRows());
            synthApiSend(200, ['ok' => true, 'available' => $dictionary->isAvailable(), 'items' => $items,
                'tags' => $dictionary->getAvailableTags()]);
            return;
        }
        if (!$dictionary->isAvailable()) {
            synthApiRefuse(503, 'The pronunciation table is missing. Run the database update first.', 'unavailable');
            return;
        }
        $existing = null;
        if ($id !== null) {
            foreach ($dictionary->getRows() as $row) {
                if ((int) ($row['id'] ?? 0) === $id) {
                    $existing = $row;
                    break;
                }
            }
            if ($existing === null) {
                synthApiRefuse(404, 'Unknown pronunciation rule.', 'unknown_rule');
                return;
            }
        }
        $builtin = $existing !== null && synthTtsPronunciationBoolean($existing['is_builtin'] ?? false);
        if ($method === 'DELETE') {
            $done = !$builtin && $dictionary->deleteCustom((int) $id);
        } elseif ($method === 'PATCH' && array_keys($body) === ['enabled']) {
            $done = $dictionary->setEnabled((int) $id, $body['enabled']);
        } else {
            $done = !$builtin && $dictionary->saveCustom($id, (string) $body['source_text'], (string) $body['spoken_text'],
                (string) ($body['npc_names'] ?? ''), (string) ($body['races'] ?? ''), (string) ($body['tags'] ?? ''),
                $body['enabled'] ?? true);
        }
        if ($builtin && !$done) {
            synthApiRefuse(422, 'A built-in rule can only be turned on or off. Add your own rule to change it.', 'invalid_value');
            return;
        }
        if (!$done) {
            synthApiRefuse(503, 'The pronunciation rule could not be saved right now.', 'unavailable');
            return;
        }
    } catch (\Throwable $error) {
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'tts pronunciations', 'pronunciation rules failed: ' . get_class($error));
        synthApiRefuse(503, 'The pronunciation rules could not be ' . ($write ? 'saved' : 'read') . ' right now.', 'unavailable');
        return;
    }
    synthApiSend(200, ['ok' => true]);
})($route, $method);
