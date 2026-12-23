<?php

/**
 * MiniMe v2 memory classification and 384-dimensional embeddings for dialogue and background jobs.
 * Dialogue checks request ownership throughout the parallel calls. Worker jobs only request embeddings.
 */
declare(strict_types=1);

namespace Synth\Managers\MemoryManager\MiniMe;

final class MiniMeClient
{
    public const DIMENSIONS = 384;

    /** @var \Closure(string, string): (string|false) Posts JSON to a URL and returns the body; replaced by tests. */
    private readonly \Closure $post;

    /**
     * @param array<string, mixed>|null $settings FEATURES.MEMORY_EMBEDDING; read from the runtime when null.
     * @param \Closure(string, string): (string|false)|null $post Replaces the HTTP call; used by tests.
     */
    public function __construct(private readonly ?array $settings = null, ?\Closure $post = null)
    {
        $this->post = $post ?? self::httpPost(...);
    }

    /**
     * Tells whether embeddings are switched on and the service URL is usable.
     */
    public function enabled(): bool
    {
        return $this->url() !== null;
    }

    /**
     * Returns the embedding of a text, or null when the service is off, the text is unusable or the answer is invalid.
     *
     * @return list<float|int>|null
     */
    public function embed(string $text): ?array
    {
        $url = $this->url();
        $text = trim($text);
        if ($url === null || $text === '' || strlen($text) > 65536 || !mb_check_encoding($text, 'UTF-8')) {
            return null;
        }
        $body = ($this->post)($url . '/embed', json_encode(['text' => $text], JSON_THROW_ON_ERROR));
        return self::vector($body);
    }

    /**
     * Query independent endpoints within one dialogue budget. Only the local setup probe has no owner.
     * @return array{trigger: ?bool, embedding: ?array, http_code: int}
     */
    public function analyze(string $text, bool $classify, \Closure $assertActive, int $timeoutMs = 400): array
    {
        $answers = ['trigger' => null, 'embedding' => null, 'http_code' => 0];
        $url = $this->url();
        $text = trim($text);
        if ($url === null || $text === '' || strlen($text) > 65536 || !mb_check_encoding($text, 'UTF-8')) {
            return $answers;
        }

        $assertActive();
        $multi = curl_multi_init();
        $handles = [];
        $bodies = [];
        try {
            $json = json_encode(['text' => $text], JSON_THROW_ON_ERROR);
            $paths = $classify ? ['memory-trigger', 'embed'] : ['embed'];
            foreach ($paths as $path) {
                $handle = curl_init($url . '/' . $path);
                $bodies[$path] = '';
                curl_setopt_array($handle, [
                    CURLOPT_POST => true,
                    CURLOPT_POSTFIELDS => $json,
                    CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
                    CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                    CURLOPT_FOLLOWLOCATION => false,
                    CURLOPT_TIMEOUT_MS => $timeoutMs,
                    CURLOPT_NOSIGNAL => true,
                    CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$bodies, $path): int {
                        if (strlen($bodies[$path]) + strlen($chunk) > 1024 * 1024) {
                            return 0;
                        }
                        $bodies[$path] .= $chunk;
                        return strlen($chunk);
                    },
                ]);
                $handles[$path] = $handle;
                curl_multi_add_handle($multi, $handle);
            }

            // Consume only completed responses. A partial timeout must never suppress a search.
            do {
                $assertActive();
                $status = curl_multi_exec($multi, $running);
                while ($info = curl_multi_info_read($multi)) {
                    $code = curl_getinfo($info['handle'], CURLINFO_RESPONSE_CODE);
                    if ($info['handle'] === $handles['embed']) {
                        $answers['http_code'] = (int) $code;
                    }
                    if ($info['result'] !== CURLE_OK || $code !== 200) {
                        continue;
                    }
                    if ($info['handle'] === $handles['embed']) {
                        $answers['embedding'] = self::vector($bodies['embed']);
                    } else {
                        $payload = json_decode($bodies['memory-trigger'], true, 16);
                        $answers['trigger'] = match ($payload['label'] ?? null) {
                            'TRIGGER' => true,
                            'NO_TRIGGER' => false,
                            default => null,
                        };
                    }
                }
                if ($running && $status === CURLM_OK && curl_multi_select($multi, 0.05) === -1) {
                    usleep(1000);
                }
            } while ($running && $status === CURLM_OK);
            $assertActive();
            return $answers;
        } finally {
            foreach ($handles as $handle) {
                curl_multi_remove_handle($multi, $handle);
            }
            curl_multi_close($multi);
        }
    }

    /** Older servers omit metadata and sometimes encode the vector itself as JSON. */
    private static function vector(string|false $body): ?array
    {
        if (!is_string($body) || $body === '') {
            return null;
        }
        try {
            $payload = json_decode($body, false, 16, JSON_THROW_ON_ERROR);
            if (!$payload instanceof \stdClass
                || (property_exists($payload, 'model') && $payload->model !== 'minime-384')
                || (property_exists($payload, 'dimensions') && $payload->dimensions !== self::DIMENSIONS)) {
                return null;
            }
            $vector = $payload->embedding ?? null;
            if (is_string($vector)) {
                $vector = json_decode($vector, false, 4, JSON_THROW_ON_ERROR);
            }
        } catch (\JsonException) {
            return null;
        }

        return self::valid($vector) ? $vector : null;
    }

    /**
     * Returns the service base URL, or null when embeddings are off or the URL is not http(s).
     */
    private function url(): ?string
    {
        $settings = $this->settings ?? ((\Synth\Bootstrap::config('FEATURES') ?? [])['MEMORY_EMBEDDING'] ?? []);
        if (!is_array($settings) || !filter_var($settings['USE_TEXT2VEC'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            return null;
        }
        $url = $settings['TXTAI_URL'] ?? null;
        if (!is_string($url) || !filter_var(trim($url), FILTER_VALIDATE_URL)
            || strpbrk($url, '?#') !== false || parse_url($url, PHP_URL_USER) !== null) {
            return null;
        }
        $url = rtrim(trim($url), '/');

        return in_array(strtolower(strval(parse_url($url, PHP_URL_SCHEME))), ['http', 'https'], true) ? $url : null;
    }

    /**
     * Accepts exactly 384 finite numbers that fit a PostgreSQL real.
     */
    private static function valid(mixed $vector): bool
    {
        if (!is_array($vector) || !array_is_list($vector) || count($vector) !== self::DIMENSIONS) {
            return false;
        }
        foreach ($vector as $value) {
            if ((!is_int($value) && !is_float($value)) || !is_finite((float) $value) || abs($value) > 3.402823466e38) {
                return false;
            }
        }

        return true;
    }

    /**
     * Posts a JSON body with a 10-second timeout through the provider fetch helper; false on any failure.
     */
    private static function httpPost(string $url, string $json): string|false
    {
        require_once dirname(__DIR__, 3) . '/drivers/llm/Native/provider_stream.php';
        $context = stream_context_create(['http' => [
            'method' => 'POST',
            'header' => 'Content-Type: application/json',
            'content' => $json,
            'timeout' => 10,
            'follow_location' => 0,
        ]]);
        $headers = [];

        $body = @synth_provider_fetch($url, $context, $headers, 1024 * 1024);
        return (int) (explode(' ', $headers[0] ?? '')[1] ?? 0) === 200 ? $body : false;
    }
}
