<?php
/**
 * MiniMe v2 service functions
 *
 * These functions interface with the MiniMe v2 service configured by
 * FEATURES.MEMORY_EMBEDDING.TXTAI_URL (local port 8092 by default).
 * If the service is not running or not configured, they fail gracefully
 * by returning null instead of blocking on connection timeouts.
 *
 * The service availability is cached per-request to avoid repeated
 * connection attempts when the service is down.
 */

require_once dirname(__DIR__, 3).'/lib' . '/../lib/autoload.php';
function _minimeServiceBaseUrl() {
    $defaultUrl = 'http://127.0.0.1:8092';
    $configuredUrl = \Synth\Bootstrap::config('FEATURES')['MEMORY_EMBEDDING']['TXTAI_URL'] ?? $defaultUrl;
    $configuredUrl = rtrim(trim((string)$configuredUrl), '/');

    if ($configuredUrl === '' || filter_var($configuredUrl, FILTER_VALIDATE_URL) === false) {
        return $defaultUrl;
    }

    $parts = parse_url($configuredUrl);
    $scheme = strtolower((string)($parts['scheme'] ?? ''));
    if (!in_array($scheme, ['http', 'https'], true) || empty($parts['host'])) {
        return $defaultUrl;
    }

    return $configuredUrl;
}

/**
 * Check if the MiniMe service is available (cached per request)
 * Uses a quick socket check instead of waiting for HTTP timeout
 */
function _minimeServiceAvailable() {
    static $available = null;

    if ($available !== null) {
        return $available;
    }

    $parts = parse_url(_minimeServiceBaseUrl());
    $scheme = strtolower((string)($parts['scheme'] ?? 'http'));
    $host = (string)($parts['host'] ?? '127.0.0.1');
    $port = (int)($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
    $socketHost = ($scheme === 'https' ? 'ssl://' : '') . $host;

    // Quick socket check - 100ms timeout
    $socket = @fsockopen($socketHost, $port, $errno, $errstr, 0.1);
    if ($socket) {
        fclose($socket);
        $available = true;
    } else {
        $available = false;
        // Only log once per request
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::INFO, 'MiniMe', "Service not available at {$host}:{$port} - skipping MiniMe calls this request");
    }

    return $available;
}

/**
 * MiniMe auto-mode:
 * - Enabled by default when service is reachable.
 * - Automatically considered off when service is unavailable.
 * - In tests, mock handlers imply enabled.
 */
function isMinimeEnabled() {
    if (\Synth\Bootstrap::has('mockMinimeDetectMemory')) {
        return true;
    }
    return _minimeServiceAvailable();
}

/**
 * Asks MiniMe v2 /memory-trigger whether a line needs a memory search: true, false, or null when unknown.
 */
function minimeDetectMemory($text) {
    if (\Synth\Bootstrap::has('mockMinimeDetectMemory')) {
        return call_user_func(\Synth\Bootstrap::config("mockMinimeDetectMemory"), $text);
    }

    // Skip if service not available
    if (!_minimeServiceAvailable()) {
        return null;
    }

    $cacheKey = md5($text);
    if (array_key_exists($cacheKey, \Synth\Bootstrap::config('MINIME_CACHE') ?? []))
        return \Synth\Bootstrap::config("MINIME_CACHE")[$cacheKey];

    $context = stream_context_create(['http' => [
        'method' => 'POST',
        'header' => 'Content-Type: application/json',
        'content' => json_encode(['text' => (string)$text]),
        'timeout' => 10,
        'follow_location' => 0,
    ]]);
    $result = @file_get_contents(_minimeServiceBaseUrl() . '/memory-trigger', false, $context);
    $label = $result !== false ? (json_decode($result, true)['label'] ?? null) : null;
    $trigger = match ($label) {
        'TRIGGER' => true,
        'NO_TRIGGER' => false,
        default => null,
    };
    \Synth\Bootstrap::setAt('MINIME_CACHE', $cacheKey, $trigger);
    return $trigger;
}

?>
