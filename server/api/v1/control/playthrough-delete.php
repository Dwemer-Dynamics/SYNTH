<?php

/**
 * POST /api/v1/control/playthrough-delete: deletes the AI data of one inactive runtime playthrough (Control Panel >
 * Playthroughs). Body {csrf_token, id, confirm, expected_counts_digest} where confirm matches the save's friendly name,
 * character name, short ID, full ID, or legacy "DELETE <first 8 characters of id>", and expected_counts_digest is the
 * digest GET control/playthrough-impact?id=<id> returned.
 *
 * Order: gates, then a check without a lock (active, gone or changed counts are refused before any backup), then a
 * verified safety backup (pre-delete; nothing is deleted when it fails), then the delete, which checks again under its
 * lock (core/dbmanager/dao/PlaythroughDeleteDao.php says what goes and what stays). Answers 200
 * {deleted_rows_by_table, total, backup_label}; 409 active, stale, not_found, blocked, backup_failed, backup_busy or busy;
 * 403 for another origin, host or a stale page token; 422 for a wrong confirmation.
 */
declare(strict_types=1);

use Synth\Core\DbManager\Database;
use Synth\Core\Entities\System\PlaythroughProfile;
use Synth\Lib\LocalAccess;
use Synth\Managers\DatabaseBackups\BackupBusy;
use Synth\Managers\DatabaseBackups\BackupStore;
use Synth\Managers\DatabaseBackups\DatabaseBackups;

if (!isset($route, $method) || $route !== 'control/playthrough-delete' || $method !== 'POST') {
    http_response_code(404);
    return;
}

require_once dirname(__DIR__, 3) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 3) . '/lib/RequestBody.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';
require_once dirname(__DIR__, 3) . '/lib/db_connection_settings.php';

(static function (): void {
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    if (synthManagementRequestRefusal($_SERVER, 'browser', true) !== null
        || !LocalAccess::allows($_SERVER, synthManagementConfiguredHosts())
        || ($_SERVER['HTTP_X_SYNTH_REQUEST'] ?? '') !== 'edit-api') {
        synthApiRefuse(403, 'Request not allowed', 'forbidden');
        return;
    }
    if ($_GET !== []) {
        synthApiRefuse(400, 'This route takes no query options.', 'unknown_parameter');
        return;
    }

    \Synth\Lib\RequestBody::limit(2048);
    $raw = \Synth\Lib\RequestBody::read();
    try {
        $body = is_string($raw) ? json_decode($raw, true, 4, JSON_THROW_ON_ERROR) : null;
    } catch (\JsonException) {
        $body = null;
    }
    $fields = ['csrf_token', 'id', 'confirm', 'expected_counts_digest'];
    if (!is_array($body) || array_is_list($body) || array_diff(array_keys($body), $fields) !== [] || array_diff($fields, array_keys($body)) !== []) {
        synthApiRefuse(400, 'Send a JSON object with ' . implode(', ', $fields) . '.', 'bad_body');
        return;
    }
    if (!synthManagementCsrfValid($body['csrf_token'])) {
        synthApiRefuse(403, 'The page expired. Reload it and try again.', 'csrf');
        return;
    }
    session_write_close();
    $id = $body['id'];
    $digest = $body['expected_counts_digest'];
    if (!is_string($id) || preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,127}\z/', $id) !== 1
        || !is_string($digest) || preg_match('/\A[0-9a-f]{64}\z/', $digest) !== 1
        || !is_string($body['confirm']) || trim($body['confirm']) === '') {
        synthApiRefuse(400, 'Invalid playthrough selection.', 'invalid_selection');
        return;
    }
    $confirmText = trim($body['confirm']);
    $legacyWord = 'DELETE ' . substr($id, 0, 8);

    $refusals = [
        'active' => 'This playthrough is in use by a game session. Only inactive playthroughs can be deleted.',
        'not_found' => 'No session matches this playthrough any more. Refresh the list.',
        'stale' => 'The playthrough changed since its counts were read. Check the counts again before deleting.',
        'blocked' => 'Kept data, extension data or another playthrough refers to this playthrough, so nothing was deleted.',
    ];
    $log = static fn (string $text) => \Synth\Lib\Logger::log(\Synth\Lib\Logger::INFO, 'playthroughs', $text);
    try {
        $engine = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR;
        synthRuntimeBootstrapIfNeeded($engine, [
            'throw_db_connection_errors' => true, 'run_db_updates' => false, 'rotate_logs' => false,
            'load_general_settings' => false, 'load_stt_connector' => false,
        ]);
        Database::boot(\Synth\Bootstrap::db());
        $labels = PlaythroughProfile::saveLabels();
        $meta = $labels[$id] ?? null;
        $accepted = [$legacyWord, substr($id, 0, 8), $id];
        if (is_array($meta)) {
            if (is_string($meta['save_name'] ?? null) && trim($meta['save_name']) !== '') {
                $accepted[] = trim($meta['save_name']);
            }
            if (is_string($meta['character_name'] ?? null) && trim($meta['character_name']) !== '') {
                $accepted[] = trim($meta['character_name']);
            }
        }
        $fold = static fn (string $v): string => function_exists('mb_strtolower') ? mb_strtolower($v, 'UTF-8') : strtolower($v);
        $lowerConfirm = $fold($confirmText);
        $matched = false;
        foreach ($accepted as $candidate) {
            if ($candidate !== '' && $fold($candidate) === $lowerConfirm) {
                $matched = true;
                break;
            }
        }
        if (!$matched) {
            synthApiRefuse(422, 'The confirmation did not match the save. Nothing was deleted.', 'confirm_mismatch');
            return;
        }
        $label = is_array($meta) && is_string($meta['label'] ?? null) ? $meta['label'] : substr($id, 0, 8);
        $refusal = PlaythroughProfile::deleteRefusal($id, $digest);
        if ($refusal !== null) {
            synthApiRefuse(409, $refusals[$refusal], $refusal);
            return;
        }

        set_time_limit(1900);
        ignore_user_abort(true);
        $settings = synthDbConnectionSettings('synth');
        $backups = new DatabaseBackups(['host' => (string) $settings['host'], 'port' => (string) $settings['port'],
            'dbname' => (string) $settings['dbname'], 'username' => (string) $settings['username'],
            'password' => (string) $settings['password']], BackupStore::fromSettings(), $engine);
        try {
            $backup = $backups->safetyBackup('pre-delete', 'Before deleting save ' . $label);
        } catch (BackupBusy) {
            synthApiRefuse(409, 'Another backup or restore is running. Nothing was deleted; try again shortly.', 'backup_busy');
            return;
        } catch (\Throwable $error) {
            $log('Playthrough delete refused: safety backup failed (' . $error->getMessage() . ')');
            synthApiRefuse(409, 'The safety backup could not be made, so nothing was deleted. Check the Database page.', 'backup_failed');
            return;
        }

        $result = PlaythroughProfile::deleteInactive($id, $digest);
    } catch (\Throwable $error) {
        $busy = $error instanceof \Doctrine\DBAL\Exception\LockWaitTimeoutException
            || str_contains($error->getMessage(), '55P03') || str_contains($error->getMessage(), 'lock timeout');
        $log('Playthrough delete of ' . $id . ' failed: ' . $error->getMessage());
        synthApiRefuse($busy ? 409 : 503, $busy ? 'The playthrough is busy. Nothing was deleted; try again shortly.'
            : 'The playthrough could not be deleted. Nothing was changed.', $busy ? 'busy' : 'unavailable');
        return;
    }
    if (isset($result['refused'])) {
        $log('Playthrough delete of ' . $id . ' refused under lock: ' . $result['refused'] . (isset($result['table']) ? ' (' . $result['table'] . ')' : '')
            . '; safety backup ' . $backup['id']);
        synthApiRefuse(409, $refusals[$result['refused']], $result['refused']);
        return;
    }
    $log('Playthrough ' . $id . ' deleted: ' . $result['total'] . ' rows; safety backup ' . $backup['id']);
    synthApiSend(200, ['ok' => true, 'id' => $id, 'label' => $label, 'deleted_rows_by_table' => $result['deleted_rows_by_table'],
        'total' => $result['total'], 'backup_label' => $backup['id']]);
})();
