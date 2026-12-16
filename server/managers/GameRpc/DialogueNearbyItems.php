<?php

// DialogueNearbyItems: a live `world.nearby_items` read for one dialogue request. It is bound to the request's deadline, never
// blocks a reply and returns null on any failure (no channel, no game, a client without the method, a timeout, an error), so the
// prompt simply goes on without it. The stored context the client pushes over HTTP stays the main source; this read only fills
// the gap when no stored nearby-items context exists.

declare(strict_types=1);

namespace Synth\Managers\GameRpc;

use Closure;

/** One bounded nearby-items read for a dialogue request. */
final class DialogueNearbyItems
{
    /** At most this long per call, and never past the request's game-read budget. */
    public const MAX_TIMEOUT_MS = 800;
    /** How long after the request started a dialogue may still spend on game reads. */
    public const REQUEST_BUDGET_SECONDS = 2.0;
    public const LIMIT = 12;

    /** @param Closure(string, float): GameRpcClient $clientFor */
    public function __construct(private readonly Closure $clientFor, private readonly bool $live = false)
    {
    }

    public static function live(): self
    {
        return new self(GameRpc::forSession(...), true);
    }

    /**
     * The nearby items in the stored-context payload shape (`items` rows with reference_id, base_form_id, display_name, ...),
     * or null.
     *
     * @return array{items: list<array<string, mixed>>, nearby_items_observation: string, truncated: bool, source: string}|null
     */
    public function fetch(string $sessionId, float $deadline, ?float $now = null): ?array
    {
        $now ??= microtime(true);
        $remainingMs = (int) floor(($deadline - $now) * 1000);
        if (!is_finite($deadline) || $sessionId === '' || $remainingMs < GameRpcMethods::MIN_TIMEOUT_MS) {
            return null;
        }
        $owner = $this->live ? DialogueReadOwner::capture($sessionId) : null;
        if ($this->live && !$owner?->active()) {
            return null;
        }
        try {
            $client = ($this->clientFor)($sessionId, $deadline);
            $methods = new AdvertisedMethods($client, min(self::MAX_TIMEOUT_MS, $remainingMs));
            if (!$methods->supports(GameRpcMethods::NEARBY_ITEMS)) {
                return null;
            }
        } catch (\Throwable) {
            return null;
        }
        if ($owner !== null && !$owner->active()) {
            return null;
        }
        try {
            $remainingMs = (int) floor(($deadline - microtime(true)) * 1000);
            if ($remainingMs < GameRpcMethods::MIN_TIMEOUT_MS) {
                return null;
            }
            $result = $client->call(GameRpcMethods::NEARBY_ITEMS, ['limit' => self::LIMIT], min(self::MAX_TIMEOUT_MS, $remainingMs));
        } catch (\Throwable) {
            return null;
        }
        if (($owner !== null && !$owner->active()) || microtime(true) >= $deadline
            || !in_array($result['nearby_items_observation'] ?? null, ['complete', 'partial', 'cached', 'unavailable'], true)
            || !is_bool($result['truncated'] ?? null)
            || !is_array($result['items'] ?? null) || !array_is_list($result['items'])) {
            return null;
        }
        $items = [];
        foreach (array_slice($result['items'], 0, self::LIMIT) as $item) {
            if (is_array($item) && is_string($item['reference_id'] ?? null) && is_string($item['display_name'] ?? null)) {
                $items[] = $item;
            }
        }

        return [
            'items' => $items,
            'nearby_items_observation' => $result['nearby_items_observation'],
            'truncated' => $result['truncated'] || count($result['items']) > self::LIMIT,
            'source' => 'game_rpc',
        ];
    }

    /** The game-read deadline of the current HTTP request: its start plus REQUEST_BUDGET_SECONDS. */
    public static function requestDeadline(): float
    {
        $started = $_SERVER['REQUEST_TIME_FLOAT'] ?? \Synth\Bootstrap::config('SYNTH_TURN_START_TIME');

        return (is_float($started) ? $started : microtime(true)) + self::REQUEST_BUDGET_SECONDS;
    }
}
