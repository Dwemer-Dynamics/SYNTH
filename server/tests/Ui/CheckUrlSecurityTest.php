<?php

declare(strict_types=1);

namespace Synth\Tests\Ui;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

if (!defined('SYNTH_CHECK_URL_NO_DISPATCH')) {
    define('SYNTH_CHECK_URL_NO_DISPATCH', true);
}
require_once dirname(__DIR__, 2) . '/ui/tools/check_url.php';

/**
 * P1-4 regression: check_url.php blocks SSRF targets (loopback, private, metadata, CGNAT,
 * IPv4-mapped IPv6, non-HTTP(S) schemes, DNS rebinding), disables redirect following,
 * and never leaks PHP warnings or arbitrary upstream response headers.
 */
final class CheckUrlSecurityTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function blockedUrls(): iterable
    {
        yield 'loopback ipv4' => ['http://127.0.0.1:8087/health.php'];
        yield 'localhost' => ['http://localhost/'];
        yield 'subdomain localhost' => ['http://api.localhost/'];
        yield 'aws metadata' => ['http://169.254.169.254/latest/meta-data/'];
        yield 'gcp metadata internal' => ['http://metadata.google.internal/computeMetadata/v1/'];
        yield 'rfc1918 10/8' => ['http://10.0.0.1/'];
        yield 'rfc1918 172.16/12' => ['http://172.16.0.1/'];
        yield 'rfc1918 192.168/16' => ['http://192.168.1.1/'];
        yield 'cgnat 100.64/10' => ['http://100.64.0.1/'];
        yield 'ipv6 loopback' => ['http://[::1]/'];
        yield 'ipv4-mapped loopback' => ['http://[::ffff:127.0.0.1]/'];
        yield 'ipv4-mapped metadata' => ['http://[::ffff:169.254.169.254]/'];
        yield 'ipv6 6to4 loopback' => ['http://[2002:7f00:0001::1]/'];
        yield 'ipv4 documentation range' => ['http://192.0.2.1/'];
        yield 'ipv6 documentation range' => ['http://[2001:db8::1]/'];
        yield 'trailing dot fqdn' => ['https://example.com./'];
        yield 'multi trailing dot fqdn' => ['https://example.com.../'];
        yield 'file scheme' => ['file:///etc/passwd'];
        yield 'gopher scheme' => ['gopher://93.184.216.34:70/'];
        yield 'ftp scheme' => ['ftp://example.com/resource'];
        yield 'embedded credentials' => ['https://user:pass@example.com/'];
    }

    #[DataProvider('blockedUrls')]
    public function testBlockedTargetsAreRefusedWithoutProbing(string $url): void
    {
        $probed = false;
        $result = \synthCheckUrlHandleRequest(
            [
                'REQUEST_METHOD' => 'POST',
                'HTTP_HOST' => '127.0.0.1:8087',
                'HTTP_ORIGIN' => 'http://127.0.0.1:8087',
                'HTTP_SEC_FETCH_SITE' => 'same-origin',
            ],
            json_encode(['url' => $url], JSON_THROW_ON_ERROR),
            static fn (string $host): array => ['93.184.216.34'],
            static function () use (&$probed): array {
                $probed = true;
                return ['HTTP/1.1 200 OK'];
            }
        );

        self::assertFalse($probed, "Blocked URL {$url} must never be probed.");
        self::assertSame(200, $result['http_status']);
        self::assertSame(2, $result['body']['status']);
    }

    public function testDnsRebindingToPrivateIpIsBlocked(): void
    {
        $probed = false;
        $result = \synthCheckUrlHandleRequest(
            [
                'REQUEST_METHOD' => 'POST',
                'HTTP_HOST' => '127.0.0.1:8087',
                'HTTP_ORIGIN' => 'http://127.0.0.1:8087',
                'HTTP_SEC_FETCH_SITE' => 'same-origin',
            ],
            json_encode(['url' => 'https://rebind.example/test'], JSON_THROW_ON_ERROR),
            static fn (string $host): array => ['93.184.216.34', '169.254.169.254'],
            static function () use (&$probed): array {
                $probed = true;
                return ['HTTP/1.1 200 OK'];
            }
        );

        self::assertFalse($probed);
        self::assertSame(2, $result['body']['status']);
    }

    public function testMethodCrossOriginAndMalformedJsonEnforcement(): void
    {
        $getResult = \synthCheckUrlHandleRequest(['REQUEST_METHOD' => 'GET', 'HTTP_HOST' => '127.0.0.1:8087'], '');
        self::assertSame(405, $getResult['http_status']);

        $crossOrigin = \synthCheckUrlHandleRequest(
            [
                'REQUEST_METHOD' => 'POST',
                'HTTP_HOST' => '127.0.0.1:8087',
                'HTTP_ORIGIN' => 'https://evil.example',
                'HTTP_SEC_FETCH_SITE' => 'cross-site',
            ],
            '{"url":"https://example.com"}'
        );
        self::assertSame(403, $crossOrigin['http_status']);

        $badJson = \synthCheckUrlHandleRequest(
            [
                'REQUEST_METHOD' => 'POST',
                'HTTP_HOST' => '127.0.0.1:8087',
                'HTTP_ORIGIN' => 'http://127.0.0.1:8087',
                'HTTP_SEC_FETCH_SITE' => 'same-origin',
            ],
            'not-json'
        );
        self::assertSame(400, $badJson['http_status']);
    }

    public function testPublicProbeDisablesRedirectsAndNeverLeaksHeadersOrWarnings(): void
    {
        $capturedOptions = null;
        $ok = \synthCheckUrlHandleRequest(
            [
                'REQUEST_METHOD' => 'POST',
                'HTTP_HOST' => '127.0.0.1:8087',
                'HTTP_ORIGIN' => 'http://127.0.0.1:8087',
                'HTTP_SEC_FETCH_SITE' => 'same-origin',
            ],
            json_encode(['url' => 'https://example.com/status'], JSON_THROW_ON_ERROR),
            static fn (string $host): array => ['93.184.216.34'],
            static function (string $url, array $options) use (&$capturedOptions): array {
                $capturedOptions = $options;
                return [
                    'HTTP/1.1 200 OK',
                    'Set-Cookie: session=topsecret',
                    'X-Internal-Secret: leaked',
                ];
            }
        );

        self::assertIsArray($capturedOptions);
        self::assertSame(['example.com:443:93.184.216.34'], $capturedOptions[CURLOPT_RESOLVE]);
        self::assertSame('', $capturedOptions[CURLOPT_PROXY]);
        self::assertFalse($capturedOptions[CURLOPT_FOLLOWLOCATION]);
        self::assertSame(0, $capturedOptions[CURLOPT_MAXREDIRS]);
        self::assertTrue($capturedOptions[CURLOPT_NOBODY]);
        self::assertTrue($capturedOptions[CURLOPT_SSL_VERIFYPEER]);
        self::assertSame(2, $capturedOptions[CURLOPT_SSL_VERIFYHOST]);
        self::assertSame(0, $ok['body']['status']);
        self::assertSame('HTTP/1.1 200 OK', $ok['body']['info']);
        self::assertStringNotContainsString('topsecret', $ok['body']['info']);
        self::assertStringNotContainsString('X-Internal-Secret', $ok['body']['info']);

        $redirect = \synthCheckUrlFormatProbeResult([
            'HTTP/1.1 302 Found',
            'Location: http://169.254.169.254/latest/meta-data/',
        ]);
        self::assertSame(1, $redirect['status']);
        self::assertStringContainsString('redirects are not followed', $redirect['info']);
        self::assertStringNotContainsString('169.254.169.254', $redirect['info']);

        $failed = \synthCheckUrlFormatProbeResult(false);
        self::assertSame(1, $failed['status']);
        self::assertSame('Unable to reach URL', $failed['info']);

        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/ui/tools/check_url.php');
        self::assertStringNotContainsString('error_reporting(E_ALL)', $source);
        self::assertStringNotContainsString('get_headers(', $source);
        self::assertStringNotContainsString('print_r(', $source);
    }
}
