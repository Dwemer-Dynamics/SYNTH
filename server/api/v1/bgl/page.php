<?php

// POST /api/v1/bgl/page is a native menu read. No browser, proxy or remote dashboard session.
declare(strict_types=1);

use Synth\Lib\LocalAccess;
use Synth\Lib\RequestBody;
use Synth\Managers\BglManager\BglPage;

ini_set('display_errors', '0');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
if (!LocalAccess::allowsNativePanel($_SERVER)) {
    synthApiRefuse(403, 'Direct local game request required', 'invalid_origin');
    return;
}

try {
    $body = RequestBody::read();
    if (!is_string($body) || strlen($body) > 1024 || !str_starts_with(ltrim($body), '{')) {
        throw new \InvalidArgumentException();
    }
    $input = json_decode($body, true, 4, JSON_THROW_ON_ERROR);
    // A flat request has exactly one member per decoded key.
    if (preg_match_all('/"(?:[^"\\\\]|\\\\.)*+"\s*:/', $body) !== count($input)) {
        throw new \InvalidArgumentException();
    }
    if (($input['type'] ?? null) !== 'bgl.page.v1') {
        throw new \InvalidArgumentException();
    }
    $root = dirname(__DIR__, 3);
    require_once $root . '/lib/runtime_bootstrap.php';
    synthRuntimeBootstrap($root, ['run_db_updates' => false, 'rotate_logs' => false, 'load_stt_connector' => false,
        'throw_db_connection_errors' => true]);
    $enrollment = ($_SERVER['HTTP_X_SYNTH_BGL_ROSTER'] ?? '') === 'enrollment-v1';
    $observations = $enrollment && ($_SERVER['HTTP_X_SYNTH_BGL_OBSERVATION'] ?? '') === 'snapshot-v1';
    $columns = $observations && ($_SERVER['HTTP_X_SYNTH_BGL_COLUMNS'] ?? '') === 'roster-v2';
    synthApiSend(200, BglPage::read($input, $enrollment, $observations, $columns));
} catch (\InvalidArgumentException | \JsonException) {
    synthApiRefuse(400, 'Invalid Background Life request');
} catch (\DomainException) {
    synthApiRefuse(409, 'Background Life page unavailable for this load');
} catch (\Throwable) {
    synthApiRefuse(503, 'Background Life unavailable');
}
