<?php

/**
 * The Locations page's reads of the location catalog (managers/LocationManager/LocationBrowser); included by routes.php.
 * GET or HEAD only; nothing here writes, because the catalog changes only through the game's export.
 *
 * - GET locations/catalog?q=&worldspace=&region=&tag=&state=&playthrough=&limit=&offset=
 *       one page of game locations by name, with the filter choices and the sync state:
 *       {"playthrough_id", "total", "items", "worldspaces", "regions", "tags", "playthroughs", "sync", "limit", "offset"}.
 *       state is cleared, not_cleared, discovered or undiscovered, judged for playthrough (default: the one whose state
 *       changed last). limit is 1..200 (default 50).
 * - GET locations/catalog/{location_id}?playthrough=
 *       {"playthrough_id", "item"} for one location: names of its parent, region and map worldspace, keywords, tags,
 *       markers, children and the playthrough's state. 404 unknown_location.
 *
 * Gates: the dashboard's management guard (allowed host, same-origin), as the edit API's reads. Answers are never cached.
 * Unknown or repeated query names and out-of-range values answer 400. A database failure answers 503 and logs only the
 * exception class.
 */
declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';

use Synth\Managers\LocationManager\LocationBrowser;
use Synth\Managers\LocationManager\LocationTags;

if (!isset($route, $method)) {
    http_response_code(404);
    return;
}

(static function (string $route): void {
    if (!headers_sent()) {
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
    }
    if (PHP_SAPI !== 'cli' && synthManagementRequestRefusal($_SERVER, 'browser') !== null) {
        synthApiRefuse(403, 'Request not allowed', 'forbidden');
        return;
    }
    $locationId = null;
    if ($route !== 'locations/catalog') {
        $text = substr($route, strlen('locations/catalog/'));
        if (preg_match('/\A[1-9][0-9]{0,17}\z/', $text) !== 1) {
            synthApiRefuse(404, 'Unknown location.', 'unknown_location');
            return;
        }
        $locationId = (int) $text;
    }
    $allowed = $locationId === null ? ['q', 'worldspace', 'region', 'tag', 'state', 'playthrough', 'limit', 'offset'] : ['playthrough'];
    foreach ($_GET as $name => $value) {
        if (!in_array($name, $allowed, true) || !is_string($value)) {
            synthApiRefuse(400, 'Unknown or repeated query option: ' . (is_string($name) ? $name : '?'), 'unknown_parameter');
            return;
        }
    }
    // A whole number in [min, max], the default when absent or empty; null when given but invalid.
    $integer = static function (string $name, ?int $default, int $min, int $max): int|null|false {
        $text = $_GET[$name] ?? '';
        if ($text === '') {
            return $default;
        }
        $value = filter_var($text, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]);

        return $value === false ? false : $value;
    };
    $limit = $integer('limit', 50, 1, 200);
    $offset = $integer('offset', 0, 0, 1000000);
    $worldspace = $integer('worldspace', null, 1, 2147483647);
    $region = $integer('region', null, 1, PHP_INT_MAX);
    $q = trim((string) ($_GET['q'] ?? ''));
    $tag = (string) ($_GET['tag'] ?? '');
    $state = (string) ($_GET['state'] ?? '');
    $playthrough = (string) ($_GET['playthrough'] ?? '');
    if ($limit === false || $offset === false || $worldspace === false || $region === false
        || mb_strlen($q) > 80 || preg_match('/[\p{Cc}\p{Cf}]/u', $q) === 1
        || ($tag !== '' && !in_array($tag, LocationTags::TAGS, true))
        || !in_array($state, ['', 'cleared', 'not_cleared', 'discovered', 'undiscovered'], true)
        || ($playthrough !== '' && preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,127}\z/', $playthrough) !== 1)) {
        synthApiRefuse(400, 'A query option is out of range.', 'invalid');
        return;
    }

    try {
        synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), ['run_db_updates' => false]);
        \Synth\Core\DbManager\Database::boot(\Synth\Bootstrap::db());
        $browser = new LocationBrowser(\Synth\Bootstrap::db());
        $answer = $locationId === null
            ? $browser->page(array_filter(['q' => $q, 'worldspace' => $worldspace, 'region' => $region, 'tag' => $tag,
                'state' => $state, 'playthrough' => $playthrough], static fn(mixed $value): bool => $value !== null && $value !== ''),
                (int) $limit, (int) $offset)
            : $browser->place($locationId, $playthrough === '' ? null : $playthrough);
    } catch (\Throwable $error) {
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'locations', 'catalog read failed: ' . get_class($error));
        synthApiRefuse(503, 'The location catalog could not be read right now.', 'unavailable');
        return;
    }
    if ($answer === null) {
        synthApiRefuse(404, 'Unknown location.', 'unknown_location');
        return;
    }
    synthApiSend(200, ['ok' => true] + $answer);
})((string) $route);
