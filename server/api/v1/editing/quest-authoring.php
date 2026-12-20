<?php

declare(strict_types=1);

/**
 * Serves the AI Quest Manager page (managers/QuestManager/AuthoredQuests), chevo's /api/v1/editing/quest-authoring in
 * SYNTH's edit API shape. The playthrough id is percent-encoded in the path; "current" asks for the loaded (else newest)
 * playthrough with actors.
 *
 * - GET  edit/quests/{pt}                     the playthroughs, the loaded one, and the chosen one's NPCs, quests (newest
 *        revision, active revision, steps reached) and the two switches.
 * - POST edit/quests/{pt}/save                saves a revision. Body {definition, quest_id?, expected_revision?}: a new
 *        quest without quest_id; a stale expected_revision answers 409 stale_revision.
 * - POST edit/quests/{pt}/generate            a model draft (QuestDraftGenerator). Body {idea, character_ids}: 1-8 NPC
 *        ids of the playthrough. Answers {definition}; nothing is stored. 409 creation_disabled or no_connector before
 *        any model call, 409 generation_in_progress while another draft is written, 409 stale_playthrough or
 *        generation_settings_changed when the playthrough's NPCs or the draft settings changed during the call, 422
 *        invalid_generated_definition when the answer is not a usable quest, 502 generation_unavailable.
 * - POST edit/quests/{pt}/dialogue            {} reads live pairs. {offer, intent, confirm: "SUGGEST"} asks for advice.
 * - POST edit/quests/{pt}/prepare-stop-all    verifies the live game and {activation_fingerprint} from the view.
 *        Returns stop_all_token for that load and set of activations.
 * - POST edit/quests/{pt}/stop-all            verifies the game again and checks the same activation_fingerprint,
 *        confirm: "STOP ALL" and stop_all_token. Returns stopped_count. Both steps refuse unverified loads with 409.
 * - POST edit/quests/{pt}/{quest_id}/{op}     op: activate {revision}, stop, restart (forgets the steps reached),
 *        complete (marks the current step done) or delete. Other ops take an empty object.
 *
 * Gates (the P09a edit API conventions): every request passes the dashboard's management guard (allowed host,
 * same-origin); POST also needs LocalAccess::allows(), the header "X-Synth-Request: edit-api" and an application/json
 * object body of at most 64 KiB, checked before the body is read. Answers are never cached and carry fixed texts; a
 * failure logs only its exception class.
 */

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 3) . '/lib/RequestBody.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';

use Synth\Core\DbManager\Editor\EditError;
use Synth\Core\Entities\System\AiQuest;
use Synth\Managers\QuestManager\AuthoredQuests;
use Synth\Managers\QuestManager\QuestDefinition;
use Synth\Managers\QuestManager\QuestDraftGenerator;

if (!isset($route, $method)) {
    // Run on its own (not through api/index.php): there is nothing here.
    http_response_code(404);
    return;
}

(static function () use ($route, $method): void {
    if (!headers_sent()) {
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
    }
    if (PHP_SAPI !== 'cli' && synthManagementRequestRefusal($_SERVER, 'browser') !== null) {
        synthApiRefuse(403, 'Request not allowed', 'forbidden');
        return;
    }
    $parts = array_map('rawurldecode', explode('/', (string) $route));
    $count = count($parts);
    $pt = $parts[2] ?? '';
    $read = $count === 3;
    $save = $count === 4 && $parts[3] === 'save';
    $dialogue = $count === 4 && $parts[3] === 'dialogue';
    $generate = $count === 4 && $parts[3] === 'generate';
    $stopAll = $count === 4 && in_array($parts[3], ['prepare-stop-all', 'stop-all'], true);
    $operation = $count === 5 && in_array($parts[4], ['activate', 'stop', 'restart', 'complete', 'delete'], true) ? $parts[4] : null;
    if ((!$read && !$save && !$generate && !$dialogue && !$stopAll && $operation === null) || preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,127}\z/', $pt) !== 1) {
        synthApiRefuse(404, 'Route not found', 'not_found');
        return;
    }
    $allowed = $read ? ['GET', 'HEAD'] : ['POST'];
    if (!in_array($method, $allowed, true)) {
        header('Allow: ' . implode(', ', $allowed));
        synthApiRefuse(405, 'Method not allowed', 'method_not_allowed');
        return;
    }
    if ($_GET !== []) {
        synthApiRefuse(400, 'This route accepts no query parameters.', 'unknown_parameter');
        return;
    }
    $body = [];
    if (!$read) {
        if (PHP_SAPI !== 'cli' && (!\Synth\Lib\LocalAccess::allows($_SERVER, synthManagementConfiguredHosts())
            || synthManagementRequestRefusal($_SERVER, 'browser', true) !== null
            || ($_SERVER['HTTP_X_SYNTH_REQUEST'] ?? '') !== 'edit-api')) {
            synthApiRefuse(403, 'Request not allowed', 'forbidden');
            return;
        }
        $limit = $stopAll ? 1024 : ($dialogue ? 4096 : 65536);
        $status = \Synth\Lib\RequestBody::refusalStatus($_SERVER, $limit);
        if ($status !== null) {
            synthApiRefuse($status, $status === 411 ? 'Content-Length is required' : 'The request body is too large',
                $status === 411 ? 'length_required' : 'too_large');
            return;
        }
        if (strtolower(trim(explode(';', (string) ($_SERVER['CONTENT_TYPE'] ?? ''))[0])) !== 'application/json') {
            synthApiRefuse(415, 'The request body must be application/json', 'bad_body');
            return;
        }
        \Synth\Lib\RequestBody::limit($limit);
        $raw = \Synth\Lib\RequestBody::read();
        try {
            $body = is_string($raw) && $raw !== '' ? json_decode($raw, true, 12, JSON_THROW_ON_ERROR) : null;
        } catch (\JsonException) {
            $body = null;
        }
        if (!is_array($body) || ($body !== [] && array_is_list($body)) || !str_starts_with(ltrim((string) $raw), '{')) {
            synthApiRefuse(400, 'The request body must be a JSON object', 'bad_body');
            return;
        }
        if ($dialogue) {
            $structure = preg_replace('/"(?:[^"\\\\]++|\\\\.)*+"/', '', $raw);
            if ($structure === null || substr_count($structure, ':') !== count($body)) {
                synthApiRefuse(400, 'Invalid dialogue fields.', 'bad_body');
                return;
            }
        }
        // Stop bodies contain only hex strings and the literal confirmation. Extra separators mean
        // duplicate or nested fields that decoding to an associative array could otherwise hide.
        if ($stopAll && substr_count($raw, ':') !== count($body)) {
            synthApiRefuse(400, 'Invalid stop confirmation fields.', 'bad_body');
            return;
        }
    }

    // POST generate: one draft at a time (a file latch, like Diagnose and Explain). The playthrough's NPCs and the draft
    // settings are read again after the model call, so a draft never names NPCs or uses settings that changed meanwhile.
    $draft = static function (string $pt, array $body): void {
        $settings = QuestDraftGenerator::settings();
        $lock = null;
        try {
            if ($settings['enabled'] && $settings['connector_id'] !== null) {
                $lock = @fopen(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'synth-quest-draft.lock', 'c');
                if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
                    synthApiRefuse(409, 'Another quest draft is being written. Try again in a moment.', 'generation_in_progress');
                    return;
                }
            }
            $definition = QuestDraftGenerator::generate($pt, $body, $settings);
            $ids = array_column(AiQuest::nonPlayerCharacters($pt), 'id');
            if (!in_array($pt, array_column(AiQuest::playthroughs(), 'playthrough_id'), true)
                || array_diff(QuestDefinition::characterIds($definition), $ids) !== []) {
                synthApiRefuse(409, 'The playthrough or its NPCs changed while the draft was written. Reload and try again.', 'stale_playthrough');
                return;
            }
            if (QuestDraftGenerator::settings() !== $settings) {
                synthApiRefuse(409, 'The quest draft settings changed while the draft was written. Try again.', 'generation_settings_changed');
                return;
            }
            synthApiSend(200, ['ok' => true, 'definition' => $definition]);
        } catch (EditError $refused) {
            synthApiRefuse($refused->getStatus(), $refused->getMessage(), $refused->errorCode());
        } catch (\InvalidArgumentException $invalid) {
            synthApiRefuse(422, 'The model did not write a usable quest (' . $invalid->getMessage() . '). Try again or reword the idea.',
                'invalid_generated_definition');
        } catch (\Throwable $error) {
            // Provider messages can quote the prompt, so only the class is logged.
            \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'edit', 'quest draft failed: ' . get_class($error));
            synthApiRefuse(502, 'The quest draft could not be written. Check the connector and try again. Nothing was stored.', 'generation_unavailable');
        } finally {
            if (is_resource($lock)) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    };

    try {
        synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), ['run_db_updates' => false]);
        \Synth\Core\DbManager\Database::boot(\Synth\Bootstrap::db());
        $playthroughs = AiQuest::playthroughs();
        $known = array_column($playthroughs, 'playthrough_id');
        if ($read) {
            $session = AiQuest::loadedSession();
            $loaded = $session['playthrough_id'] ?? null;
            $chosen = in_array($pt, $known, true) ? $pt : (in_array($loaded, $known, true) ? $loaded : ($known[0] ?? null));
            synthApiSend(200, ['ok' => true, 'playthroughs' => $playthroughs, 'loaded_playthrough_id' => $loaded,
                'playthrough_id' => $chosen] + ($chosen === null ? [] : AuthoredQuests::view($chosen, $session)));
            return;
        }
        if (!in_array($pt, $known, true)) {
            throw EditError::notFound('The playthrough was not found.', 'unknown_playthrough');
        }
        if ($generate) {
            $draft($pt, $body);
            return;
        }
        $answer = match (true) {
            $dialogue => \Synth\Managers\QuestManager\NativeChoices::inspect($pt, $body),
            $stopAll => AuthoredQuests::stopAll($pt, $body, $parts[3] === 'prepare-stop-all'),
            $save => AuthoredQuests::save($pt, $body),
            default => AuthoredQuests::operate($pt, $parts[3], $operation, $body),
        };
        synthApiSend(200, ['ok' => true] + $answer);
    } catch (EditError $refused) {
        synthApiRefuse($refused->getStatus(), $refused->getMessage(), $refused->errorCode());
    } catch (\Throwable $error) {
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'edit', 'quest authoring failed: ' . get_class($error));
        synthApiRefuse(500, 'The quest request could not complete. A change may or may not have been stored.', 'edit_failed');
    }
})();

