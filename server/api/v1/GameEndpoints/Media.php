<?php

declare(strict_types=1);

namespace Synth\Api\V1\GameEndpoints;

use Synth\Managers\MessageHandler\MediaObjects;

// GET, HEAD and PUT /media.php/media/<sha256>: the plugin uploads captured images and fetches published speech and
// images by their opaque id. Moved from the root script unchanged; the storage work is MessageHandler\MediaObjects.
final class Media
{
    public static function serve(string $root): void
    {
        require_once $root . DIRECTORY_SEPARATOR . 'drivers/tts/Native/media_store.php';

        try {
            $method = strtoupper(strval($_SERVER['REQUEST_METHOD'] ?? 'GET'));
            if ($method === 'POST' && ($_SERVER['PATH_INFO'] ?? '') === '/filler/v1') {
                header('Cache-Control: no-store');
                header('X-Content-Type-Options: nosniff');
                http_response_code(204);
                if (($_SERVER['CONTENT_TYPE'] ?? '') !== 'application/octet-stream'
                    || ($_SERVER['CONTENT_LENGTH'] ?? '') !== '64') return;
                $key = file_get_contents('php://input', false, null, 0, 65);
                if (!is_string($key) || !preg_match('/^[a-f0-9]{64}$/D', $key)) return;
                // Legacy bootstrap can exit with plaintext. Discard it even on shutdown.
                if (!ob_start(static fn(string $output): string => '')) return;
                try {
                    require_once $root.'/lib/runtime_bootstrap.php';
                    require_once $root.'/managers/MessageHandler/Native/synth_protocol_state.php';
                    synthRuntimeBootstrap($root, ['run_db_updates' => false]);
                    $packet = \Synth\Managers\CharacterManager\FillerMedia::take($key);
                } catch (\Throwable) {
                    return;
                } finally {
                    ob_end_clean();
                }
                if ($packet === null) return;
                http_response_code(200);
                header('Content-Type: application/octet-stream');
                header('Content-Length: '.strlen($packet));
                echo $packet;
                return;
            }
            if (!in_array($method, ['GET', 'HEAD', 'PUT'], true)) {
                header('Allow: GET, HEAD, PUT');
                throw new \SynthMediaException(405, 'method_not_allowed', 'Media supports GET, HEAD and PUT only.');
            }

            $id = synth_media_validate_id(ltrim(rawurldecode(strval($_SERVER['PATH_INFO'] ?? '')), '/'));
            require_once $root . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'runtime_bootstrap.php';
            synthRuntimeBootstrap($root, ['run_db_updates' => false]);
            $db = \Synth\Bootstrap::db() ?? null;

            if ($method === 'PUT') {
                $contentType = strtolower(trim(explode(';', strval($_SERVER['CONTENT_TYPE'] ?? ''), 2)[0]));
                if (!in_array($contentType, SYNTH_MEDIA_CONTENT_TYPES, true)) {
                    throw new \SynthMediaException(415, 'unsupported_media_type', 'Unsupported native media content type.');
                }
                $declared = strval($_SERVER['CONTENT_LENGTH'] ?? '');
                if ($declared !== '' && (!ctype_digit($declared) || intval($declared) > SYNTH_MEDIA_MAX_BYTES)) {
                    throw new \SynthMediaException(413, 'payload_too_large', 'Media exceeds the configured limit.');
                }
                $bytes = file_get_contents('php://input', false, null, 0, SYNTH_MEDIA_MAX_BYTES + 1);
                if (!is_string($bytes) || $bytes === '') {
                    throw new \SynthMediaException(400, 'empty_media', 'Media body is empty.');
                }
                if (strlen($bytes) > SYNTH_MEDIA_MAX_BYTES) {
                    throw new \SynthMediaException(413, 'payload_too_large', 'Media exceeds the configured limit.');
                }
                if ($declared !== '' && intval($declared) !== strlen($bytes)) {
                    throw new \SynthMediaException(400, 'content_length_mismatch', 'Media body length does not match Content-Length.');
                }
                if (!hash_equals(substr($id, 6), hash('sha256', $bytes))) {
                    throw new \SynthMediaException(409, 'media_hash_mismatch', 'Media bytes do not match the opaque media ID.');
                }

                [$published, $replayed] = MediaObjects::publish($root, $db, $id, $bytes, $contentType, $_SERVER);
                http_response_code($replayed ? 200 : 201);
                header('Content-Type: application/json; charset=utf-8');
                header('Cache-Control: no-store');
                header('X-Content-Type-Options: nosniff');
                echo json_encode([
                    'schema' => 'synth.media.v1',
                    'media_id' => $published['media_id'],
                    'content_type' => $published['content_type'],
                    'sha256' => $published['sha256'],
                    'size' => $published['size'],
                ], JSON_UNESCAPED_SLASHES) . PHP_EOL;
                exit;
            }

            $media = MediaObjects::ready($root, $db, $id);
            header('Content-Type: ' . $media['content_type']);
            header('Content-Length: ' . $media['size']);
            header('Cache-Control: public, max-age=31536000, immutable');
            header('ETag: "' . $media['sha256'] . '"');
            header('X-Content-Type-Options: nosniff');
            if ($method === 'GET') {
                readfile($media['path']);
            }
        } catch (\SynthMediaException $e) {
            self::error($e->httpStatus, $e->errorCode, $e->getMessage());
        } catch (\Throwable $e) {
            self::error(500, 'media_internal_error', 'Media request failed.');
        }
    }

    private static function error(int $status, string $code, string $message): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        echo json_encode([
            'error' => ['code' => $code, 'message' => $message, 'retryable' => false],
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . PHP_EOL;
        exit;
    }
}
