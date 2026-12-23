<?php

/**
 * Decides whether a request may reach the MCP endpoint at all, before its body is read.
 *
 * The endpoint is off unless the local administrator switched it on, and it answers only a client on this machine: a
 * loopback peer with no forwarding header, naming this machine in the Host header. Unlike the edit API, a web-server
 * login does not widen that, so nothing a client sends or a proxy adds can open it to another machine.
 */
declare(strict_types=1);

namespace Synth\Managers\McpAdapter;

use Synth\Lib\LocalAccess;
use Synth\Lib\SameOriginRequest;

final class McpAccess
{
    // One JSON-RPC message is small; a larger body is refused before it is parsed.
    public const MAX_BODY_BYTES = 65536;

    /**
     * Returns why the request is refused, or null when it may go on.
     *
     * A switched-off endpoint answers like a route that does not exist. Then come the caller's address and host, the
     * page it was sent from, the method and the body type, in that order, so an outsider learns nothing more.
     *
     * @param array<string, mixed> $server The request's $_SERVER values.
     * @param list<string> $allowedHosts Operator host names (SYNTH_ALLOWED_HOSTS), already parsed.
     * @return array{status: int, error: string, allow?: string}|null
     */
    public static function refusal(array $server, bool $enabled, array $allowedHosts = []): ?array
    {
        if (!$enabled) {
            return ['status' => 404, 'error' => 'Route not found'];
        }
        if (!LocalAccess::isDirectLoopbackClient($server) || !LocalAccess::hostAllowed($server, $allowedHosts)) {
            return ['status' => 403, 'error' => 'forbidden'];
        }
        // The dashboard's cross-site defence, judged as a write: a browser must prove the same origin, and a browser
        // User-Agent with no origin evidence is refused. An agent that is not a browser sends neither and passes.
        if (SameOriginRequest::refusal($server, true) !== null) {
            return ['status' => 403, 'error' => 'invalid_origin'];
        }
        if (($server['REQUEST_METHOD'] ?? null) !== 'POST') {
            // No event stream and no sessions are offered, so GET and DELETE have nothing to do.
            return ['status' => 405, 'error' => 'Method not allowed. Use POST.', 'allow' => 'POST'];
        }
        // A cross-site form cannot send application/json without a preflight, which this server never grants.
        $contentType = strtolower(trim(explode(';', (string) ($server['CONTENT_TYPE'] ?? ''))[0]));
        if ($contentType !== 'application/json') {
            return ['status' => 415, 'error' => 'The request body must be application/json.'];
        }

        return null;
    }
}
