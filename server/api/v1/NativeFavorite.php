<?php

// Direct native Common read or single membership change.
declare(strict_types=1);

namespace Synth\Api\V1;

use Synth\Lib\LocalAccess;
use Synth\Lib\RequestBody;
use Synth\Lib\SameOriginRequest;
use Synth\Managers\ConfigManager\NativeGlobals;

final class NativeFavorite {
    /** Guard the native caller before loading any runtime services. */
    public static function dispatch(): void {
        ini_set('display_errors', '0');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        $root = dirname(__DIR__, 2);
        require_once $root . '/lib/SameOriginRequest.php';
        if (!LocalAccess::allowsNativePanel($_SERVER) || ($_SERVER['HTTP_X_SYNTH_REQUEST'] ?? '') !== 'edit-api'
            || !LocalAccess::allows($_SERVER) || SameOriginRequest::refusal($_SERVER, true) !== null) {
            synthApiRefuse(403, 'Direct management request required', 'invalid_origin');
            return;
        }

        try {
            $body = RequestBody::read();
            if (!is_string($body) || $_GET !== [] || ($_SERVER['QUERY_STRING'] ?? '') !== '') {
                throw new \InvalidArgumentException();
            }
            require_once $root . '/lib/runtime_bootstrap.php';
            synthRuntimeBootstrap($root, ['run_db_updates' => false, 'rotate_logs' => false, 'load_stt_connector' => false,
                'throw_db_connection_errors' => true]);
            synthApiSend(200, NativeGlobals::favorite($body, $_SERVER));
        } catch (\InvalidArgumentException | \JsonException) {
            synthApiRefuse(400, 'Invalid settings request');
        } catch (\LengthException) {
            synthApiRefuse(422, 'Common is full');
        } catch (\DomainException) {
            synthApiRefuse(409, 'Global settings unavailable for this load');
        } catch (\Throwable) {
            synthApiRefuse(503, 'Global settings unavailable');
        }
    }
}
