<?php

/**
 * Asks the MiniMe text-to-vector service for a 384-dimension embedding of one memory text.
 *
 * Used by the memory-embedding worker, outside any request and any SQL
 * transaction. It is off unless FEATURES.MEMORY_EMBEDDING.USE_TEXT2VEC is on
 * and TXTAI_URL is an http(s) URL. A refused, malformed or unreachable answer
 * is null, never an exception carrying the response body.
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
        if (!is_string($body) || $body === '') {
            return null;
        }
        try {
            $payload = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
            $vector = is_array($payload) ? ($payload['embedding'] ?? null) : null;
            if (is_string($vector)) {
                $vector = json_decode($vector, true, 4, JSON_THROW_ON_ERROR);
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
        $url = rtrim(strval($settings['TXTAI_URL'] ?? ''), '/');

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
        ]]);
        $headers = [];

        return @synth_provider_fetch($url, $context, $headers, 1024 * 1024);
    }
}
