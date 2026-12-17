<?php

namespace Synth\Api\V2;

// The game's main.php entry, behind the permanent root shim. The body is decoded and validated once; a native route
// (WireRouter::route) is dispatched here and the request ends. Every other event, the CLI and in-process tests return
// to the shim, which runs the legacy runtime (api/v2/pipeline.php) at global scope; PipelineRouter then sends the
// event to its family.
final class MainEntry
{
    // Returns true when the shim must run the legacy pipeline; $event is the validated wire event (null for the CLI and
    // in-process tests, which decode their own).
    public static function serve(string $root, ?array &$event, ?\Synth\Managers\DialogueManager\SpectatorAdmission &$admission): bool
    {
        require_once $root.DIRECTORY_SEPARATOR.'lib/legacy_logger.php';
        \Logger::bootstrapRequestId('main');
        \Logger::rotateKnownLogs($root);
        if (PHP_SAPI !== 'cli' && !getenv('PHPUNIT_TEST')) {
            require_once $root.DIRECTORY_SEPARATOR.'managers/ListenerManager/Native/request.php';
            $event = synth_decode_wire_event();
            $apiPath = $root.DIRECTORY_SEPARATOR.'api'.DIRECTORY_SEPARATOR.'v2'.DIRECTORY_SEPARATOR;
            require_once $apiPath.'routes.php';
            $route = synth_api_v2_route($event);
            // Both /api/v1/user/input and main.php arrive here before claims, transcription or native dispatch.
            $admission = \Synth\Managers\DialogueManager\SpectatorAdmission::check($root, $event);
            if ($admission->denied) {
                synth_reject_json_request(409, 'spectator', ['code' => 'spectator', 'retryable' => false]);
            }
            if ($route !== null) {
                require_once $apiPath.'dispatch.php';
                \Logger::setRequestId((string)$event['request_id']);
                synth_api_v2_dispatch($root, $event, $route);
                exit;
            }
        }
        // Legacy game traffic (and the CLI) is the self-healing path that keeps automatic memories running even when
        // the user never opens the SYNTH home page. Explicit native dialogue never loads or probes the manager helper.
        require_once $root.DIRECTORY_SEPARATOR.'workers/Supervisor/Native/background_processor.php';
        synthEnsureBackgroundProcessorRunning(true);
        return true;
    }

    // The request-level failure answer for everything serve() and the pipeline throw.
    public static function recover(\Throwable $e): void
    {
        if (function_exists('synth_discard_deferred_tts')) {
            synth_discard_deferred_tts();
        }
        if ($e instanceof \SYNTHProtocolCancelled) {
            // A closed response cannot be reopened by deferred work that lost its owner.
            synth_emit_cancelled_json_response();
            return;
        }
        if ($e instanceof \SYNTHTestRequestTerminated) {
            if (!getenv('PHPUNIT_TEST')) throw $e;
            return;
        }
        \Logger::error('[request] backend_request_failed');
        if (function_exists('synth_emit_failed_json_response')
            && is_array(\Synth\Bootstrap::requestEvent()['json'] ?? null)) {
            synth_emit_failed_json_response();
        } else {
            if (!headers_sent()) {
                http_response_code(500);
                header('Content-Type: application/json; charset=utf-8');
                header('Cache-Control: no-store');
            }
            echo json_encode(['schema'=>'synth.error.response.v1', 'code'=>'backend_request_failed',
                'retryable'=>false], JSON_THROW_ON_ERROR);
        }
    }
}
