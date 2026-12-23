<?php

/**
 * The management guard for the Slim/Twig dashboard (ui/public/index.php).
 *
 * The front controller already requires lib/management_request_guard.php, whose global check runs for scripts under
 * ui/. That check identifies the script from SCRIPT_FILENAME, which behind the development router (router.php) can
 * name the router rather than ui/public/index.php. This middleware therefore applies the same browser rules to every
 * Slim request itself, whichever server handed it over:
 *   - the Host allowlist and same-origin evidence of synthManagementRequestRefusal($server, 'browser');
 *   - for an unsafe method (anything but GET, HEAD and OPTIONS), the session form token of synthManagementCsrfToken(),
 *     sent as the csrf_token form field or the X-CSRF-Token header, so legacy and Slim pages share one session and
 *     one token.
 * The in-game server page's first, cross-site iframe load of a page is let through with a frame-ancestors policy.
 * It runs outside routing, so an unknown path or a wrong method is refused before it can say whether a route exists.
 */
declare(strict_types=1);

namespace Synth\Lib\Ui;

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

require_once dirname(__DIR__) . '/management_request_guard.php';

final class ManagementGuardMiddleware implements MiddlewareInterface
{
    public const EXPIRED = 'The page expired. Reload it and try again.';

    private const SAFE_METHODS = ['GET', 'HEAD', 'OPTIONS'];

    public function __construct(private readonly ResponseFactoryInterface $responses)
    {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $server = $request->getServerParams();
        $method = strtoupper($request->getMethod());
        $server['REQUEST_METHOD'] = $method;

        $refusal = synthManagementRequestRefusal($server, 'browser', false, null, true);
        if ($refusal !== null) {
            return $this->refuse($refusal)->withHeader('Vary', 'Host, Origin, Referer, Sec-Fetch-Site');
        }
        if (!in_array($method, self::SAFE_METHODS, true) && !synthManagementCsrfValid($this->submittedToken($request))) {
            return $this->refuse(self::EXPIRED);
        }
        $response = $handler->handle($request);

        // The in-game server page may frame this page; other web sites may not (see synthManagementInGameFrame).
        return synthManagementInGameFrame($server)
            ? $response->withHeader('Content-Security-Policy', SYNTH_IN_GAME_FRAME_POLICY)
            : $response;
    }

    private function submittedToken(ServerRequestInterface $request): ?string
    {
        $header = $request->getHeaderLine('X-CSRF-Token');
        if ($header !== '') {
            return $header;
        }
        $body = $request->getParsedBody();
        $field = is_array($body) ? ($body['csrf_token'] ?? null) : null;

        return is_string($field) ? $field : null;
    }

    private function refuse(string $message): ResponseInterface
    {
        $response = $this->responses->createResponse(403)
            ->withHeader('Content-Type', 'text/plain; charset=utf-8')
            ->withHeader('Cache-Control', 'no-store');
        $response->getBody()->write($message . "\n");

        return $response;
    }
}
