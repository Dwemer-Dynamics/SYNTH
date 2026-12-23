<?php

// POST /api/v1/diary/page is a native menu read: an entry, a book page, the diarists or a diarist portrait. No browser, proxy or remote dashboard session.
declare(strict_types=1);

use Synth\Lib\LocalAccess;
use Synth\Lib\RequestBody;
use Synth\Managers\Diary\DiaryPage;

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
    if (!in_array($input['type'] ?? null, ['diary.page', 'diary.book', 'diary.diarists', 'diary.portrait', 'diary.physical'], true)) {
        throw new \InvalidArgumentException();
    }
    $root = dirname(__DIR__, 3);
    require_once $root . '/lib/runtime_bootstrap.php';
    synthRuntimeBootstrap($root, ['run_db_updates' => false, 'rotate_logs' => false, 'load_stt_connector' => false,
        'throw_db_connection_errors' => true]);
    $db = \Synth\Bootstrap::db();
    synthApiSend(200, DiaryPage::read($db, $input));
} catch (\InvalidArgumentException | \JsonException) {
    synthApiRefuse(400, 'Invalid diary request');
} catch (\DomainException) {
    synthApiRefuse(409, 'Diary page unavailable for this load');
} catch (\Throwable) {
    synthApiRefuse(503, 'Diary unavailable');
}
