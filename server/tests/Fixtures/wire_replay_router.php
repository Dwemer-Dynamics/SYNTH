<?php declare(strict_types=1);
// Disposable cli-server fixture for WireFixtureReplayTest: the real root game endpoints over the test database only.
// /itt.php is the visual capture endpoint, /media.php/<id> the media endpoint, and every other path is main.php.
if (PHP_SAPI!=='cli-server' || getenv('PHPUNIT_TEST') || preg_match('/^testdb(_[a-z0-9_]{1,24})?$/',strval(getenv('SYNTH_DB_NAME')))!==1) {
    http_response_code(503);exit;
}
$root=dirname(__DIR__,2);
// rand(), mt_rand(), shuffle() and array_rand() gate prompts (the bored-event chance among them). Seeding the engine
// from the request bytes makes each replayed request take the same branch on every run, whatever ran before it.
mt_srand(crc32(strval(file_get_contents('php://input'))));
$path=strval(parse_url($_SERVER['REQUEST_URI']??'',PHP_URL_PATH));
if ($path==='/itt.php') {
    require $root.'/itt.php';
    exit;
}
// The cli-server sets no PATH_INFO for a router script.
if (str_starts_with($path,'/media.php/')) {
    $_SERVER['PATH_INFO']=substr($path,strlen('/media.php'));
    require $root.'/media.php';
    exit;
}
require $root.'/main.php';
