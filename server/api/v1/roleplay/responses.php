<?php

/**
 * The Roleplay page's AI Responses routes (managers/DialogueManager/ReplyReview); included by routes.php.
 *
 * - GET    roleplay/responses?limit=&offset=&q=&rated=1|0   one page of recorded replies (core_log), newest first, each with
 *                                                           the start of its reply, its prompt length and its rating.
 * - GET    roleplay/responses/summary                       counts per score, ratings by reply URL, and the connector
 *                                                           Explain would use (null when none can).
 * - GET    roleplay/responses/{rowid}                       one whole reply with its prompt and rating.
 * - POST   roleplay/responses/{rowid}/explain {"question"?} one Explain answer from the Summaries connector.
 * - POST   roleplay/responses/delete-all {"confirm", "csrf_token"} deletes every reply and rating (R13d); the typed words
 *                                                           DELETE ALL REPLIES, checked here again. Not undoable.
 * - PUT    edit/reply-ratings/{rowid} {"score": 1-5, "note"?} sets a rating; DELETE removes it.
 *
 * Gates: every route needs the dashboard's management guard and is never cached. Ratings also need a direct loopback
 * peer and "X-Synth-Request: edit-api" (the edit API's write guards); Delete all also the dashboard session token. Explain, the only provider call, needs a local client
 * and "X-Synth-Request: explain", runs one at a time, and only when the player presses it. Unknown query names answer 400.
 */
declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 3) . '/lib/RequestBody.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';

use Synth\Managers\DialogueManager\ReplyReview;

if (!isset($route, $method)) {
    http_response_code(404);
    return;
}

(static function (string $route, string $method): void {
    if (!headers_sent()) {
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
    }
    preg_match('#^(?:roleplay/responses(?:/(summary|[^/]+)(/explain)?)?|edit/reply-ratings/([^/]+))$#D', $route, $match);
    $rating = isset($match[3]) && $match[3] !== '';
    $explain = ($match[2] ?? '') !== '';
    $deleteAll = !$explain && ($match[1] ?? '') === 'delete-all';
    $idText = $rating ? $match[3] : (!in_array($match[1] ?? '', ['summary', 'delete-all'], true) ? ($match[1] ?? '') : '');
    $allowed = $rating ? ['PUT', 'DELETE'] : ($explain || $deleteAll ? ['POST'] : ['GET', 'HEAD']);
    if (!in_array($method, $allowed, true)) {
        header('Allow: ' . implode(', ', $allowed));
        synthApiRefuse(405, 'Method not allowed');
        return;
    }
    $isWrite = $rating || $explain || $deleteAll;
    if (PHP_SAPI !== 'cli') {
        $refused = synthManagementRequestRefusal($_SERVER, 'browser', $isWrite) !== null
            || (($rating || $deleteAll) && (!\Synth\Lib\LocalAccess::isDirectLoopbackClient($_SERVER) || ($_SERVER['HTTP_X_SYNTH_REQUEST'] ?? '') !== 'edit-api'))
            || ($explain && (!\Synth\Lib\LocalAccess::allows($_SERVER, synthManagementConfiguredHosts()) || ($_SERVER['HTTP_X_SYNTH_REQUEST'] ?? '') !== 'explain'));
        if ($refused) {
            synthApiRefuse(403, 'Request not allowed', 'forbidden');
            return;
        }
    }
    $rowid = 0;
    if ($idText !== '') {
        if (preg_match('/\A[1-9][0-9]{0,17}\z/', $idText) !== 1) {
            synthApiRefuse(404, 'No such reply', 'not_found');
            return;
        }
        $rowid = (int) $idText;
    }
    $listing = !$isWrite && $idText === '' && ($match[1] ?? '') === '';
    foreach ($_GET as $name => $value) {
        if (!$listing || !in_array($name, ['limit', 'offset', 'q', 'rated'], true) || !is_string($value)) {
            synthApiRefuse(400, 'Unknown or repeated query option: ' . (is_string($name) ? $name : '?'), 'unknown_parameter');
            return;
        }
    }
    $limit = filter_var($_GET['limit'] ?? '50', FILTER_VALIDATE_INT, ['options' => ['min_range' => 10, 'max_range' => 200]]);
    $offset = filter_var($_GET['offset'] ?? '0', FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 100000000]]);
    $ratedText = $_GET['rated'] ?? '';
    $rated = match ($ratedText) {
        '' => null,
        '1' => true,
        '0' => false,
        default => 'invalid',
    };
    if ($limit === false || $offset === false || $rated === 'invalid') {
        synthApiRefuse(400, 'A query option is out of range.', 'invalid');
        return;
    }

    $body = [];
    if ($method === 'PUT' || $method === 'POST') {
        \Synth\Lib\RequestBody::limit(8192);
        $raw = \Synth\Lib\RequestBody::read();
        $body = is_string($raw) && $raw !== '' ? json_decode($raw, true, 4) : ($method === 'POST' ? [] : null);
        if (!is_array($body) || ($body !== [] && array_is_list($body))) {
            synthApiRefuse(400, 'Send a JSON object', 'invalid');
            return;
        }
        if ($deleteAll && !synthManagementCsrfValid($body['csrf_token'] ?? null)) {
            synthApiRefuse(403, 'The page expired. Reload it and try again.', 'csrf');
            return;
        }
    }

    $lock = null;
    try {
        synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), ['run_db_updates' => false]);
        \Synth\Core\DbManager\Database::boot(\Synth\Bootstrap::db());
        $review = new ReplyReview();
        if ($deleteAll) {
            synthApiSend(200, ['ok' => true] + $review->deleteAll($body['confirm'] ?? null));
            return;
        }
        if ($rating) {
            $done = $method === 'PUT' ? $review->rate($rowid, $body['score'] ?? null, $body['note'] ?? null) : $review->clear($rowid);
            if (!$done) {
                synthApiRefuse(404, $method === 'PUT' ? 'No such reply' : 'This reply has no rating', 'not_found');
                return;
            }
            synthApiSend(200, ['ok' => true, 'item' => $review->reply($rowid)]);
            return;
        }
        if ($explain) {
            $lock = @fopen(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'synth-reply-explain.lock', 'c');
            if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
                synthApiRefuse(409, 'Explain is already answering. Try again in a moment.', 'busy');
                return;
            }
            $answer = $review->explain($rowid, $body['question'] ?? null);
            if ($answer === null) {
                synthApiRefuse(404, 'No such reply', 'not_found');
                return;
            }
            synthApiSend(200, ['ok' => true] + $answer);
            return;
        }
        if (($match[1] ?? '') === 'summary') {
            synthApiSend(200, ['ok' => true] + $review->summary());
            return;
        }
        if ($rowid > 0) {
            $item = $review->reply($rowid);
            if ($item === null) {
                synthApiRefuse(404, 'No such reply', 'not_found');
                return;
            }
            synthApiSend(200, ['ok' => true, 'item' => $item]);
            return;
        }
        synthApiSend(200, ['ok' => true, 'limit' => $limit, 'offset' => $offset]
            + $review->page($limit, $offset, trim((string) ($_GET['q'] ?? '')), $rated));
    } catch (InvalidArgumentException $error) {
        synthApiRefuse(400, $error->getMessage(), 'invalid');
    } catch (\Throwable $error) {
        if ($explain && $error->getCode() === 409) {
            synthApiRefuse(409, 'Explain needs a Summaries connector. Choose one under Settings > AI & Voice.', 'no_connector');
            return;
        }
        // Provider messages can quote prompts, so only the class is logged.
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'roleplay', 'responses ' . ($explain ? 'explain' : 'read') . ' failed: ' . get_class($error));
        $explain ? synthApiRefuse(502, 'Explain could not reach the model. Check the Summaries connector and try again.', 'explain_unavailable')
            : synthApiRefuse(503, 'The data could not be read right now.', 'unavailable');
    } finally {
        if (is_resource($lock)) {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
})((string) $route, (string) $method);
