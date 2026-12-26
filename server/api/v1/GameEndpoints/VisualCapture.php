<?php

declare(strict_types=1);

namespace Synth\Api\V1\GameEndpoints;

use Synth\Managers\VisualContext\CaptureProcessor;
use Synth\Managers\VisualContext\GalleryStorage;
use Synth\Managers\VisualContext\PortraitAppearance;

// POST /itt.php (and /api/v1/vision/describe): one visual capture, answered with synth.visual_context.response.v1.
// Moved from the root script unchanged; the capture work is VisualContext\CaptureProcessor, and every failure is
// recorded on the claimed capture and answered here.
final class VisualCapture
{
    public static function serve(string $root): void
    {
        error_reporting(E_ALL);
        ini_set('display_errors', '0');

        $enginePath = $root . DIRECTORY_SEPARATOR;
        require_once $enginePath . 'managers/ListenerManager/Native/request.php';
        require_once $enginePath . 'drivers/tts/Native/media_store.php';
        require_once $enginePath . 'managers/VisualContext/Native/visual_context_request.php';

        // The root script ran at global scope, where the capture request was the runtime's `request` value.
        $request = [];
        \Synth\Bootstrap::bind('request', $request);
        $recordId = 0;
        try {
            $request = synth_visual_validate_request(synth_decode_json_body());
            $isDescribe = in_array($request['interaction_mode'], ['describe', 'action_describe', 'place_describe', 'npc_describe', 'npc_view'], true);

            require_once $enginePath . 'lib' . DIRECTORY_SEPARATOR . 'runtime_bootstrap.php';
            synthRuntimeBootstrap($enginePath, [
                'load_general_settings' => true,
                'load_stt_connector' => false,
                'load_itt_connector' => $isDescribe,
                'run_db_updates' => false,
            ]);
            require_once $enginePath . 'lib/legacy_logger.php';
            require_once $enginePath . 'managers/VisualContext/Native/visual_context.php';
            require_once $enginePath . 'managers/MessageHandler/Native/synth_protocol_state.php';
            if ($isDescribe) {
                require_once $enginePath . 'drivers/itt/Native/itt_service.php';
            }
            \Logger::bootstrapRequestId('itt-' . $request['request_id']);

            $db = \Synth\Bootstrap::db() ?? null;
            if (!$db) {
                throw new \SynthVisualRequestException(503, 'database_unavailable', 'Visual context database is unavailable.', true);
            }
            synth_visual_validate_runtime($db, $request);

            [$status, $ok, $extra] = (new CaptureProcessor($enginePath, $db))->process($request, $recordId);
            self::respond($status, $ok, $request, $extra);
            if ($recordId > 0 && $ok) {
                PortraitAppearance::afterAnswer($root, $db, $request, $extra);
                if (($extra['code'] ?? '') !== 'portrait_kept') {
                    (new GalleryStorage($root))->settle($recordId, $request['media']['media_id']);
                }
            }
        } catch (\SynthVisualRequestException $e) {
            $extra = ['code' => $e->errorCode, 'error' => $e->getMessage(), 'retryable' => $e->retryable];
            if ($recordId > 0 && function_exists('synthVisualContextComplete')) {
                synthVisualContextComplete($recordId, [
                    'response_payload' => ['http_status' => $e->httpStatus, 'ok' => false, 'extra' => $extra],
                ]);
            }
            if (class_exists('Logger')) {
                \Logger::error('[ITT] ' . $e->errorCode . ': ' . $e->getMessage());
            }
            self::respond($e->httpStatus, false, $request, $extra);
        } catch (\SynthMediaException $e) {
            $extra = ['code' => $e->errorCode, 'error' => $e->getMessage(), 'retryable' => false];
            if ($recordId > 0 && function_exists('synthVisualContextComplete')) {
                synthVisualContextComplete($recordId, [
                    'response_payload' => ['http_status' => $e->httpStatus, 'ok' => false, 'extra' => $extra],
                ]);
            }
            if (class_exists('Logger')) {
                \Logger::error('[ITT] ' . $e->errorCode . ': ' . $e->getMessage());
            }
            self::respond($e->httpStatus, false, $request, $extra);
        } catch (\Throwable $e) {
            $extra = ['code' => 'itt_failed', 'error' => 'PipVision processing failed.', 'retryable' => true];
            if ($recordId > 0 && function_exists('synthVisualContextComplete')) {
                synthVisualContextComplete($recordId, [
                    'response_payload' => ['http_status' => 502, 'ok' => false, 'extra' => $extra],
                ]);
            }
            if (class_exists('Logger')) {
                \Logger::error('[ITT] ' . $e->getMessage());
            }
            self::respond(502, false, $request, $extra);
        }
    }

    private static function respond(int $statusCode, bool $ok, array $request, array $extra = []): void
    {
        if (PHP_SAPI !== 'cli' && !headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
            header('X-Content-Type-Options: nosniff');
        }
        http_response_code($statusCode);
        echo json_encode(array_merge([
            'schema' => 'synth.visual_context.response.v1',
            'request_id' => strval($request['request_id'] ?? ''),
            'turn_id' => strval($request['turn_id'] ?? ''),
            'generation' => intval($request['generation'] ?? 0),
            'capture_id' => strval($request['capture_id'] ?? ''),
            'ok' => $ok,
            'status' => $ok ? 'success' : 'error',
        ], $extra), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . PHP_EOL;
    }
}
