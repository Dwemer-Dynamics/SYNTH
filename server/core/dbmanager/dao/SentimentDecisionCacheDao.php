<?php

/**
 * Owns tmp_sentiment_decision_cache, the SHA-256 keyed decision reply cache for sentiment evaluations.
 *
 * A hit increments the hit count and returns the checked answers without calling the provider or logging a row
 * in core_llm_request_log. Keys are strictly lowercase 64-character SHA-256 hex digests of the request body.
 */
declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use InvalidArgumentException;

final class SentimentDecisionCacheDao
{
    use UsesEntityManager;

    private const KEY_PATTERN = '/\A[0-9a-f]{64}\z/';

    /**
     * Returns the cached reply for $key and increments its hit count, or null on a miss.
     *
     * @return array<string, mixed>|null
     */
    public function find(string $key): ?array
    {
        self::checkKey($key);
        $response = $this->connection()->fetchOne(
            'UPDATE public.tmp_sentiment_decision_cache SET hits = hits + 1, last_hit_at = now() WHERE cache_key = ? RETURNING response',
            [$key]
        );
        if ($response === false) {
            return null;
        }
        $decoded = json_decode((string) $response, true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Stores a checked reply under its key; an existing row for the same key is preserved.
     *
     * @param array<string, mixed> $response
     */
    public function store(string $key, string $model, array $response): void
    {
        self::checkKey($key);
        $this->connection()->executeStatement(
            'INSERT INTO public.tmp_sentiment_decision_cache (cache_key, model, response) VALUES (?, ?, CAST(? AS jsonb)) '
            . 'ON CONFLICT (cache_key) DO NOTHING',
            [
                $key,
                $model,
                json_encode((object) $response, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ]
        );
    }

    /**
     * Returns how many replies are cached and how many cache hits they served.
     *
     * @return array{entries: int, hits: int}
     */
    public function stats(): array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT COUNT(*) AS entries, COALESCE(SUM(hits), 0) AS hits FROM public.tmp_sentiment_decision_cache'
        );

        return ['entries' => (int) ($row['entries'] ?? 0), 'hits' => (int) ($row['hits'] ?? 0)];
    }

    /**
     * Refuses a key that is not a lowercase SHA-256 hex digest.
     */
    private static function checkKey(string $key): void
    {
        if (preg_match(self::KEY_PATTERN, $key) !== 1) {
            throw new InvalidArgumentException('A sentiment cache key must be a lowercase SHA-256 hex digest.');
        }
    }
}
