<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'management_request_guard.php';

/**
 * Checks whether an IPv4 or IPv6 literal is a public global unicast address (rejects loopback,
 * RFC1918 private, link-local / cloud metadata 169.254.0.0/16, CGNAT 100.64.0.0/10, ULA, and IPv4-mapped private IPv6).
 */
function synthCheckUrlIsPublicIp(string $ip): bool
{
    $trimmed = trim($ip, "[] \t\r\n");
    if ($trimmed === '' || filter_var($trimmed, FILTER_VALIDATE_IP) === false) {
        return false;
    }

    $packed = @inet_pton($trimmed);
    if ($packed === false) {
        return false;
    }

    // Unwrap IPv4-mapped IPv6 addresses (::ffff:a.b.c.d) so private IPv4 targets cannot hide behind IPv6 syntax.
    if (strlen($packed) === 16 && substr($packed, 0, 12) === "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff") {
        $mappedIpv4 = @inet_ntop(substr($packed, 12, 4));
        return is_string($mappedIpv4) && synthCheckUrlIsPublicIp($mappedIpv4);
    }

    if (filter_var($trimmed, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
        return false;
    }

    // Explicitly block CGNAT / shared address space (100.64.0.0/10) and multicast/benchmarking ranges.
    if (strlen($packed) === 4) {
        $b0 = ord($packed[0]);
        $b1 = ord($packed[1]);
        if ($b0 === 100 && ($b1 & 0xC0) === 64) {
            return false;
        }
        if ($b0 === 198 && ($b1 === 18 || $b1 === 19)) {
            return false;
        }
        if ($b0 >= 224) {
            return false;
        }
    } else {
        // Block IPv6 multicast (ff00::/8).
        $b0 = ord($packed[0]);
        if ($b0 === 0xFF) {
            return false;
        }
    }

    return true;
}

/**
 * Resolves all A and AAAA IP addresses for a hostname.
 *
 * @return list<string>
 */
function synthCheckUrlResolveHost(string $host): array
{
    $ips = [];
    $records = @dns_get_record($host, DNS_A | DNS_AAAA);
    if (is_array($records)) {
        foreach ($records as $record) {
            if (is_string($record['ip'] ?? null)) {
                $ips[] = $record['ip'];
            } elseif (is_string($record['ipv6'] ?? null)) {
                $ips[] = $record['ipv6'];
            }
        }
    }
    if ($ips === []) {
        $v4 = @gethostbynamel($host);
        if (is_array($v4)) {
            foreach ($v4 as $ip) {
                if (is_string($ip)) {
                    $ips[] = $ip;
                }
            }
        }
    }
    return array_values(array_unique($ips));
}

/**
 * Validates that a URL is an http(s) URL pointing strictly to a public host (no credentials, no private/loopback/metadata IPs).
 *
 * @param callable(string): list<string>|null $dnsResolver
 * @return array{ok: true, url: string}|array{ok: false, status: int, info: string}
 */
function synthCheckUrlValidateTarget(mixed $rawUrl, ?callable $dnsResolver = null): array
{
    if (!is_string($rawUrl)) {
        return ['ok' => false, 'status' => 2, 'info' => 'Error parsing url'];
    }
    $url = trim($rawUrl);
    if ($url === '' || strlen($url) > 2048 || preg_match('/[\x00-\x20\x7F]/', $url) === 1) {
        return ['ok' => false, 'status' => 2, 'info' => 'Error parsing url'];
    }

    $parts = parse_url($url);
    if (!is_array($parts)) {
        return ['ok' => false, 'status' => 2, 'info' => 'Error parsing url'];
    }
    $scheme = strtolower((string)($parts['scheme'] ?? ''));
    if ($scheme !== 'http' && $scheme !== 'https') {
        return ['ok' => false, 'status' => 2, 'info' => 'Only http and https URLs are allowed'];
    }
    if (isset($parts['user']) || isset($parts['pass'])) {
        return ['ok' => false, 'status' => 2, 'info' => 'URLs with embedded credentials are not allowed'];
    }
    if (isset($parts['port']) && (!is_int($parts['port']) || $parts['port'] < 1 || $parts['port'] > 65535)) {
        return ['ok' => false, 'status' => 2, 'info' => 'Invalid URL port'];
    }

    $host = strtolower(rtrim(trim((string)($parts['host'] ?? '')), '.'));
    if ($host === '') {
        return ['ok' => false, 'status' => 2, 'info' => 'Error parsing url'];
    }

    $unbracketed = trim($host, '[]');
    if (
        $unbracketed === 'localhost'
        || str_ends_with($unbracketed, '.localhost')
        || str_ends_with($unbracketed, '.local')
        || str_ends_with($unbracketed, '.internal')
    ) {
        return ['ok' => false, 'status' => 2, 'info' => 'URL host is not allowed'];
    }

    if (filter_var($unbracketed, FILTER_VALIDATE_IP) !== false) {
        if (!synthCheckUrlIsPublicIp($unbracketed)) {
            return ['ok' => false, 'status' => 2, 'info' => 'URL host is not allowed'];
        }
        return ['ok' => true, 'url' => $url];
    }

    if (preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)+$/D', $host) !== 1) {
        return ['ok' => false, 'status' => 2, 'info' => 'Error parsing url'];
    }

    $ips = $dnsResolver !== null ? $dnsResolver($host) : synthCheckUrlResolveHost($host);
    if (!is_array($ips) || $ips === []) {
        return ['ok' => false, 'status' => 1, 'info' => 'Unable to resolve URL host'];
    }
    foreach ($ips as $ip) {
        if (!is_string($ip) || !synthCheckUrlIsPublicIp($ip)) {
            return ['ok' => false, 'status' => 2, 'info' => 'URL host is not allowed'];
        }
    }

    return ['ok' => true, 'url' => $url];
}

/**
 * Extracts only a sanitized HTTP status line from probe headers, refusing 3xx redirects without following them.
 *
 * @param mixed $headers
 * @return array{status: int, info: string}
 */
function synthCheckUrlFormatProbeResult(mixed $headers): array
{
    if (!is_array($headers) || !isset($headers[0]) || !is_string($headers[0])) {
        return ['status' => 1, 'info' => 'Unable to reach URL'];
    }

    $firstLine = trim($headers[0]);
    if (preg_match('/^(HTTP\/\d(?:\.\d)?)\s+(\d{3})(?:\s+([ -~]{0,64}))?$/', $firstLine, $matches) !== 1) {
        return ['status' => 1, 'info' => 'Invalid upstream response'];
    }

    $code = (int)$matches[2];
    $reason = isset($matches[3]) && $matches[3] !== '' ? ' ' . trim($matches[3]) : '';
    $statusLine = $matches[1] . ' ' . $code . $reason;

    if ($code >= 300 && $code < 400) {
        return ['status' => 1, 'info' => $statusLine . ' (redirects are not followed)'];
    }
    if ($code >= 400) {
        return ['status' => 1, 'info' => $statusLine];
    }

    return ['status' => 0, 'info' => $statusLine];
}

/**
 * Handles a check_url request with strict method, JSON, SSRF, and non-redirecting probe enforcement.
 *
 * @param array<string, mixed> $server
 * @param callable(string): list<string>|null $dnsResolver
 * @param callable(string, array<string, mixed>): mixed|null $headerFetcher
 * @return array{http_status: int, body: array{status: int, info: string}}
 */
function synthCheckUrlHandleRequest(
    array $server,
    string $rawBody,
    ?callable $dnsResolver = null,
    ?callable $headerFetcher = null
): array {
    $method = strtoupper((string)($server['REQUEST_METHOD'] ?? ''));
    if ($method !== 'POST') {
        return ['http_status' => 405, 'body' => ['status' => 2, 'info' => 'POST is required']];
    }

    $refusal = synthManagementRequestRefusal($server, 'browser', true);
    if ($refusal !== null) {
        return ['http_status' => 403, 'body' => ['status' => 2, 'info' => $refusal]];
    }

    if (strlen($rawBody) > 4096) {
        return ['http_status' => 413, 'body' => ['status' => 2, 'info' => 'Request is too large']];
    }

    $data = json_decode($rawBody, true, 4);
    if (!is_array($data) || array_is_list($data) || !array_key_exists('url', $data)) {
        return ['http_status' => 400, 'body' => ['status' => 2, 'info' => 'Invalid JSON request']];
    }

    $validated = synthCheckUrlValidateTarget($data['url'], $dnsResolver);
    if (!$validated['ok']) {
        return ['http_status' => 200, 'body' => ['status' => $validated['status'], 'info' => $validated['info']]];
    }

    $options = [
        'http' => [
            'method' => 'HEAD',
            'timeout' => 10,
            'follow_location' => 0,
            'max_redirects' => 0,
            'ignore_errors' => true,
        ],
        'ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
        ],
    ];

    if ($headerFetcher !== null) {
        $headers = $headerFetcher($validated['url'], $options);
    } else {
        $context = stream_context_create($options);
        $headers = @get_headers($validated['url'], false, $context);
    }

    return ['http_status' => 200, 'body' => synthCheckUrlFormatProbeResult($headers)];
}

if (!defined('SYNTH_CHECK_URL_NO_DISPATCH')) {
    $rawBody = (string)file_get_contents('php://input', false, null, 0, 4097);
    $result = synthCheckUrlHandleRequest($_SERVER, $rawBody);
    http_response_code($result['http_status']);
    if ($result['http_status'] === 405) {
        header('Allow: POST');
    }
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($result['body'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}
