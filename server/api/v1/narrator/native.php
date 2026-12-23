<?php

// POST /api/v1/narrator/native is the chat Scene drawer's narrator editor (managers/Narrator/NativeNarratorEditor): a read
// of the private narrator library, or a save through the Narration page's library. No browser, proxy or remote dashboard
// session; a save also takes the edit API marker, as the flat profile editor does.
declare(strict_types=1);

use Synth\Lib\LocalAccess;
use Synth\Lib\RequestBody;
use Synth\Managers\Narrator\NativeNarratorEditor;

ini_set('display_errors', '0');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
if (!LocalAccess::allowsNativePanel($_SERVER)) {
    synthApiRefuse(403, 'Direct local game request required', 'invalid_origin');
    return;
}

try {
    $body = RequestBody::read();
    if (!is_string($body) || $_GET !== []) {
        throw new \InvalidArgumentException();
    }
    $input = NativeNarratorEditor::parse($body);
    if ($input['type'] === 'narrator.library.save.v1') {
        require_once dirname(__DIR__, 3) . '/lib/SameOriginRequest.php';
        if (($_SERVER['HTTP_X_SYNTH_REQUEST'] ?? '') !== 'edit-api' || !LocalAccess::allows($_SERVER)
            || \Synth\Lib\SameOriginRequest::refusal($_SERVER, true) !== null) {
            synthApiRefuse(403, 'Direct management request required', 'invalid_origin');
            return;
        }
    }
    $root = dirname(__DIR__, 3);
    require_once $root . '/lib/runtime_bootstrap.php';
    synthRuntimeBootstrap($root, ['run_db_updates' => false, 'rotate_logs' => false, 'load_stt_connector' => false,
        'throw_db_connection_errors' => true]);
    synthApiSend(200, NativeNarratorEditor::exchange($input));
} catch (\InvalidArgumentException | \JsonException) {
    synthApiRefuse(400, 'Invalid narrator request');
} catch (\DomainException) {
    synthApiRefuse(409, 'Narrators unavailable for this load');
} catch (\Throwable) {
    synthApiRefuse(503, 'Narrators unavailable');
}
