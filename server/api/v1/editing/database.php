<?php

/**
 * Serves /api/v1/edit/database: the Control Panel's Database page (managers/DatabaseBackups). Included by routes.php.
 *
 * - GET  edit/database                       readiness, the database and schema, live game sessions and the backups.
 * - GET  edit/database/size                  database size, the largest tables and the tables with dead rows (statistics only).
 * - POST edit/database/backups               {csrf_token, label, include_request_logs} makes a verified backup: 201 {"backup"}.
 * - POST edit/database/backups/{id}/delete   {csrf_token, confirm: id} deletes one backup; 409 protected while it is protected.
 * - POST edit/database/backups/{id}/protect  {csrf_token, protected: bool} protects it from pruning and deletion, or lifts that.
 * - POST edit/database/uploads               the raw .dump archive (application/octet-stream, at most 2 GiB) with
 *                                            X-CSRF-Token and an optional X-Backup-Label: 201 {"backup"} of kind uploaded.
 * - POST edit/database/backups/{id}/download-token  {csrf_token} -> {"token"}: single use, 5 minutes, this browser session.
 * - GET  edit/database/download/{token}      streams the backup's pg_dump archive (<id>.dump).
 * - POST edit/database/backups/{id}/restore-preview  {csrf_token} -> what a restore would do, and a preview_token when it can run.
 * - POST edit/database/restore               {csrf_token, preview_token, confirm: "RESTORE"} restores in place after a safety backup.
 * - POST edit/database/maintenance/vacuum    {csrf_token} runs VACUUM (ANALYZE).
 * - POST edit/database/reset/preview         {csrf_token, include_logs} -> rows a reset would delete, and a preview_token.
 * - POST edit/database/reset                 {csrf_token, preview_token, confirm: "RESET"} clears the game data after a safety backup.
 *
 * Preview tokens are single use, last 15 minutes and live in this browser session; restore and reset take only the token,
 * so they act on exactly what was previewed. Restore and reset answer 409 game_session_active while a game is live.
 *
 * Gates, before the runtime boots: every route needs this machine (LocalAccess with the configured hosts) and the
 * dashboard's host and same-origin checks. Each POST is the edit API's write gate ("X-Synth-Request: edit-api") plus the
 * dashboard session token. The download is a navigation, so it takes the single-use token instead of the header and is
 * refused unless Sec-Fetch-Site is absent or same-origin. Answers are never cached; failures carry fixed messages.
 */
declare(strict_types=1);

use Synth\Managers\DatabaseBackups\BackupBusy;
use Synth\Managers\DatabaseBackups\BackupManifest;
use Synth\Managers\DatabaseBackups\BackupStore;
use Synth\Managers\DatabaseBackups\DatabaseBackups;
use Synth\Managers\DatabaseBackups\DatabaseRefused;

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 3) . '/lib/RequestBody.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';
require_once dirname(__DIR__, 3) . '/lib/db_connection_settings.php';

if (!isset($route, $method)) {
    http_response_code(404);
    return;
}

(static function (string $route, string $method): void {
    if (!headers_sent()) {
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
    }
    $parts = explode('/', substr($route, strlen('edit/database')));
    $path = implode('/', array_slice($parts, 1));
    $id = '';
    $token = '';
    if (preg_match('#\Abackups/([^/]+)/(delete|protect|download-token|restore-preview)\z#D', $path, $match) === 1 && BackupStore::isId($match[1])) {
        [$id, $kind] = [$match[1], $match[2]];
    } elseif (preg_match('#\Adownload/([0-9a-f]{64})\z#D', $path, $match) === 1) {
        [$token, $kind] = [$match[1], 'download'];
    } else {
        $kind = match ($path) {
            '' => 'overview', 'size' => 'size', 'backups' => 'create', 'uploads' => 'upload', 'restore' => 'restore',
            'maintenance/vacuum' => 'vacuum', 'reset/preview' => 'reset-preview', 'reset' => 'reset', default => null,
        };
    }
    if ($kind === null) {
        synthApiRefuse(404, 'Unknown database route.', 'unknown_route');
        return;
    }
    $allowed = in_array($kind, ['overview', 'size', 'download'], true) ? ['GET', 'HEAD'] : ['POST'];
    if (!in_array($method, $allowed, true)) {
        header('Allow: ' . implode(', ', $allowed));
        synthApiRefuse(405, 'Method not allowed');
        return;
    }
    $write = $method === 'POST';
    if (PHP_SAPI !== 'cli' && (!\Synth\Lib\LocalAccess::allows($_SERVER, synthManagementConfiguredHosts())
        || synthManagementRequestRefusal($_SERVER, 'browser', $write) !== null
        || ($write && ($_SERVER['HTTP_X_SYNTH_REQUEST'] ?? '') !== 'edit-api')
        || ($kind === 'download' && !in_array($_SERVER['HTTP_SEC_FETCH_SITE'] ?? 'same-origin', ['same-origin', 'none'], true)))) {
        synthApiRefuse(403, 'Request not allowed', 'forbidden');
        return;
    }
    if ($_GET !== []) {
        synthApiRefuse(400, 'This route takes no query options.', 'unknown_parameter');
        return;
    }

    // An upload streams the archive to a temporary file; the token and label travel in headers.
    $upload = null;
    if ($kind === 'upload') {
        if (!synthManagementCsrfValid($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null)) {
            synthApiRefuse(403, 'The page expired. Reload it and try again.', 'csrf');
            return;
        }
        $length = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
        if ($length <= 0 || $length > 2147483648) {
            synthApiRefuse($length <= 0 ? 411 : 413, $length <= 0 ? 'Choose a backup file first.' : 'The file is larger than 2 GiB.', 'bad_body');
            return;
        }
        $upload = tempnam(sys_get_temp_dir(), 'synth-upload-');
        $in = fopen('php://input', 'rb');
        $out = $upload === false ? false : fopen($upload, 'wb');
        $copied = $in !== false && $out !== false ? stream_copy_to_stream($in, $out, $length + 1) : false;
        if (is_resource($in)) {
            fclose($in);
        }
        if (is_resource($out)) {
            fclose($out);
        }
        if ($copied !== $length) {
            if (is_string($upload)) {
                @unlink($upload);
            }
            synthApiRefuse(400, 'The upload did not arrive complete. Try again.', 'bad_body');
            return;
        }
        register_shutdown_function(static fn () => @unlink($upload));
    }

    // The JSON body: csrf_token plus exactly the fields this route takes.
    $body = [];
    if ($write && $kind !== 'upload') {
        \Synth\Lib\RequestBody::limit(2048);
        $raw = \Synth\Lib\RequestBody::read();
        try {
            $body = is_string($raw) ? json_decode($raw, true, 4, JSON_THROW_ON_ERROR) : null;
        } catch (\JsonException) {
            $body = null;
        }
        $fields = match ($kind) {
            'create' => ['label', 'include_request_logs'], 'delete' => ['confirm'], 'protect' => ['protected'], 'restore', 'reset' => ['preview_token', 'confirm'],
            'reset-preview' => ['include_logs'], default => [],
        };
        if (!is_array($body) || array_is_list($body) && $body !== []
            || array_diff(array_keys($body), ['csrf_token', ...$fields]) !== [] || array_diff($fields, array_keys($body)) !== []) {
            synthApiRefuse(400, 'Send a JSON object with csrf_token' . ($fields === [] ? '' : ' and ' . implode(', ', $fields)) . '.', 'bad_body');
            return;
        }
        if (!synthManagementCsrfValid($body['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null))) {
            synthApiRefuse(403, 'The page expired. Reload it and try again.', 'csrf');
            return;
        }
        $typed = ['delete' => $id, 'restore' => 'RESTORE', 'reset' => 'RESET'];
        if (isset($typed[$kind]) && ($body['confirm'] ?? null) !== $typed[$kind]) {
            synthApiRefuse(422, 'Type ' . $typed[$kind] . ' exactly to confirm.', 'confirm_mismatch');
            return;
        }
        foreach (['include_request_logs', 'include_logs', 'protected'] as $flag) {
            if (array_key_exists($flag, $body) && !is_bool($body[$flag])) {
                synthApiRefuse(422, $flag . ' must be true or false.', 'invalid_value');
                return;
            }
        }
    } elseif ($kind === 'download' && session_status() === PHP_SESSION_NONE) {
        session_start();
    }

    // Single-use tokens in this browser session: [purpose, target, expiry]. Taking one removes it either way.
    $issue = static function (string $purpose, mixed $target, int $seconds): string {
        $tokens = array_filter(is_array($_SESSION['synth_database_tokens'] ?? null) ? $_SESSION['synth_database_tokens'] : [],
            static fn ($entry): bool => is_array($entry) && ($entry[2] ?? 0) > time());
        $token = bin2hex(random_bytes(32));
        $tokens[$token] = [$purpose, $target, time() + $seconds];
        $_SESSION['synth_database_tokens'] = array_slice($tokens, -20, null, true);

        return $token;
    };
    $take = static function (string $purpose, mixed $token): mixed {
        $entry = is_string($token) ? ($_SESSION['synth_database_tokens'][$token] ?? null) : null;
        if (is_string($token)) {
            unset($_SESSION['synth_database_tokens'][$token]);
        }

        return is_array($entry) && $entry[0] === $purpose && $entry[2] > time() ? $entry[1] : null;
    };
    $target = null;
    if ($kind === 'download' || $kind === 'restore' || $kind === 'reset') {
        $target = $take($kind === 'download' ? 'download' : $kind, $kind === 'download' ? $token : $body['preview_token']);
        if ($target === null) {
            session_write_close();
            synthApiRefuse($kind === 'download' ? 404 : 409, $kind === 'download' ? 'That download link expired. Press Download again.'
                : 'The preview expired. Review it again before confirming.', $kind === 'download' ? 'not_found' : 'preview_expired');
            return;
        }
    }

    try {
        $engine = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR;
        synthRuntimeBootstrapIfNeeded($engine, ['run_db_updates' => false]);
        \Synth\Core\DbManager\Database::boot(\Synth\Bootstrap::db());
        $settings = synthDbConnectionSettings('synth');
        $backups = new DatabaseBackups(['host' => (string) $settings['host'], 'port' => (string) $settings['port'],
            'dbname' => (string) $settings['dbname'], 'username' => (string) $settings['username'],
            'password' => (string) $settings['password']], BackupStore::fromSettings(), $engine);

        if ($kind === 'download-token' || $kind === 'restore-preview' || $kind === 'reset-preview') {
            $answer = match ($kind) {
                // dumpFile() refuses a backup that is gone or damaged before a token is issued.
                'download-token' => ['filename' => $backups->dumpFile($id) !== '' ? $id . '.dump' : ''],
                'restore-preview' => $backups->restorePreview($id),
                'reset-preview' => $backups->resetPreview($body['include_logs']) + ['include_logs' => $body['include_logs']],
            };
            if ($kind === 'download-token') {
                $answer['token'] = $issue('download', $id, 300);
            } elseif ($kind === 'restore-preview' && $answer['restorable']) {
                $answer['preview_token'] = $issue('restore', $id, 900);
            } elseif ($kind === 'reset-preview') {
                $answer['preview_token'] = $issue('reset', $body['include_logs'], 900);
            }
            session_write_close();
            synthApiSend(200, ['ok' => true] + $answer);
            return;
        }
        session_write_close();

        if ($kind === 'download') {
            $file = $backups->dumpFile((string) $target);
            set_time_limit(0);
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            header('Content-Type: application/octet-stream');
            header('Content-Disposition: attachment; filename="' . $target . '.dump"');
            header('Content-Length: ' . (string) filesize($file));
            readfile($file);
            return;
        }
        if (in_array($kind, ['create', 'upload', 'restore', 'reset', 'vacuum'], true)) {
            set_time_limit(1900);
            ignore_user_abort(true);
        }
        $log = static fn (string $text) => \Synth\Lib\Logger::log(\Synth\Lib\Logger::INFO, 'database', $text);
        switch ($kind) {
            case 'overview':
                synthApiSend(200, ['ok' => true] + $backups->overview());
                return;
            case 'size':
                synthApiSend(200, ['ok' => true, 'report' => $backups->sizeReport()]);
                return;
            case 'create':
                $backup = $backups->create(BackupManifest::label($body['label']), $body['include_request_logs']);
                $log('Backup made: ' . $backup['id']);
                synthApiSend(201, ['ok' => true, 'backup' => $backup]);
                return;
            case 'upload':
                $label = rawurldecode((string) ($_SERVER['HTTP_X_BACKUP_LABEL'] ?? ''));
                $backup = $backups->upload((string) $upload, BackupManifest::label($label !== '' ? $label : 'Uploaded'));
                $log('Backup uploaded: ' . $backup['id']);
                synthApiSend(201, ['ok' => true, 'backup' => $backup]);
                return;
            case 'delete':
                $backups->delete($id);
                $log('Backup deleted: ' . $id);
                synthApiSend(200, ['ok' => true, 'id' => $id, 'deleted' => true]);
                return;
            case 'protect':
                $backups->protect($id, $body['protected']);
                $log('Backup ' . ($body['protected'] ? 'protected: ' : 'unprotected: ') . $id);
                synthApiSend(200, ['ok' => true, 'id' => $id, 'protected' => $body['protected']]);
                return;
            case 'restore':
                $result = $backups->restore((string) $target);
                $log('Backup restored: ' . $target . ' (safety backup ' . $result['safety_backup_id'] . ')');
                synthApiSend(200, ['ok' => true, 'restored' => $target] + $result);
                return;
            case 'vacuum':
                synthApiSend(200, ['ok' => true, 'result' => $backups->vacuumAnalyze()]);
                return;
            case 'reset':
                $result = $backups->reset((bool) $target);
                $log('Game data reset: ' . $result['total'] . ' rows deleted (safety backup ' . $result['safety_backup_id'] . ')');
                synthApiSend(200, ['ok' => true] + $result);
                return;
        }
    } catch (DatabaseRefused $refused) {
        synthApiSend($refused->status, ['schema' => 'synth.error.response.v1', 'ok' => false, 'error' => $refused->getMessage(),
            'code' => $refused->reason] + $refused->extra);
    } catch (BackupBusy) {
        synthApiRefuse(409, 'Another backup or restore is running. Try again when it finishes.', 'busy');
    } catch (\InvalidArgumentException $invalid) {
        synthApiRefuse(422, $invalid->getMessage(), 'invalid_value');
    } catch (\Throwable $error) {
        // The message of a failed step names the step and PostgreSQL's reason, never the password; it is logged, and a
        // restore failure says the database is unchanged.
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'database', $kind . ' failed: ' . get_class($error) . ': ' . $error->getMessage());
        synthApiRefuse(500, match (true) {
            $kind !== 'restore' => 'The ' . $kind . ' request failed. See Server Logs.',
            str_starts_with($error->getMessage(), 'The restore was rolled back')
                => 'The restore failed and was rolled back; the database is unchanged. See Server Logs.',
            default => 'The restore did not run; the database is unchanged. See Server Logs.',
        }, 'failed');
    }
})($route, $method);
