<?php

/**
 * The Prompts Manager's prompt texts (managers/PromptManager/PromptTexts); included by routes.php.
 *
 * - GET prompts               {"items": [{prompt_key, description, default_prompt, custom_prompt, updated_at}], "total"}
 * - PATCH prompts/{prompt_key} {"custom_prompt": "…"} stores the custom wording of an existing prompt; null or blank text
 *                              clears it, so the default is used again. Answers {"item": {prompt_key, default_prompt,
 *                              custom_prompt}}; 404 unknown_prompt, 422 invalid_value.
 *
 * Gates: reads take the dashboard's management guard (allowed host, same-origin), as the edit API's reads; the write takes
 * the edit API's write gate (LocalAccess, the management guard with origin evidence, and "X-Synth-Request: edit-api").
 * Neither takes query options. Answers are never cached; a failure logs only the exception class.
 */
declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 3) . '/lib/RequestBody.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';

use Synth\Managers\PromptManager\PromptTexts;

if (!isset($route, $method)) {
    http_response_code(404);
    return;
}

(static function (string $route, string $method): void {
    if (!headers_sent()) {
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
    }
    $promptKey = null;
    if ($route !== 'prompts') {
        $promptKey = rawurldecode(substr($route, strlen('prompts/')));
        if (preg_match('/\A[A-Za-z0-9_.-]{1,128}\z/', $promptKey) !== 1) {
            synthApiRefuse(404, 'Unknown prompt.', 'unknown_prompt');
            return;
        }
    }
    $write = $promptKey !== null;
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

    $customPrompt = null;
    if ($write) {
        \Synth\Lib\RequestBody::limit(262144);
        $raw = \Synth\Lib\RequestBody::read();
        try {
            $body = is_string($raw) && str_starts_with(ltrim($raw), '{') ? json_decode($raw, true, 4, JSON_THROW_ON_ERROR) : null;
        } catch (\JsonException) {
            $body = null;
        }
        if (!is_array($body) || array_keys($body) !== ['custom_prompt']
            || !(is_string($body['custom_prompt']) || $body['custom_prompt'] === null)) {
            synthApiRefuse(400, 'The request body must be a JSON object holding only "custom_prompt" (text or null).', 'bad_body');
            return;
        }
        $customPrompt = $body['custom_prompt'];
    }

    try {
        synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), ['run_db_updates' => false]);
        \Synth\Core\DbManager\Database::boot(\Synth\Bootstrap::db());
        $texts = new PromptTexts();
        if (!$write) {
            $items = $texts->list();
            synthApiSend(200, ['ok' => true, 'items' => $items, 'total' => count($items)]);
            return;
        }
        try {
            $saved = $texts->setCustom($promptKey, $customPrompt);
        } catch (\InvalidArgumentException $rejected) {
            // PromptTexts writes these messages for the client: they name the rule, never the text.
            synthApiRefuse(422, $rejected->getMessage(), 'invalid_value');
            return;
        }
    } catch (\Throwable $error) {
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'prompts', 'prompt texts failed: ' . get_class($error));
        synthApiRefuse(503, 'The prompts could not be ' . ($write ? 'saved' : 'read') . ' right now.', 'unavailable');
        return;
    }
    if ($saved === null) {
        synthApiRefuse(404, 'Unknown prompt.', 'unknown_prompt');
        return;
    }
    synthApiSend(200, ['ok' => true, 'item' => ['prompt_key' => $promptKey] + $saved]);
})($route, $method);
