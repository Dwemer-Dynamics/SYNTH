<?php

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

require_once dirname(__DIR__, 2) . '/lib/ServerBuild.php';

$serverVersionRaw = \Synth\Lib\ServerBuild::version(dirname(__DIR__, 2));

echo json_encode([
    'serverVersion' => $serverVersionRaw,
], JSON_UNESCAPED_SLASHES);
