<?php

declare(strict_types=1);

namespace Synth\Core\DbManager\Connectors;

use Closure;
use Synth\Bootstrap;
use Synth\Core\Contracts\ApiKeyRef;
use Synth\Drivers\Llm\LlmWrapper;

/** One automatic diary destination. Only its grant fingerprint may accompany a queued job. */
final class DiaryDispatch
{
    private function __construct(
        private readonly array $row,
        private readonly array $settings,
        private readonly ?array $account,
        public readonly string $fingerprint,
        public readonly ?string $grantFingerprint = null,
        private readonly ?Closure $recheck = null,
        private readonly ?Closure $lockGrant = null,
    ) {
    }

    // Derive the account and the actual request settings together, even for an implicit provider default.
    public static function freeze(array $row, string $original, string $configuration): ?self
    {
        $driver = $row['driver'] ?? '';
        $model = trim((string) ($row['model'] ?? ''));
        if (!LlmWrapper::hasLegacyConnector($driver) || $model === '' || LLMConnector::invalidKeyBinding($row)) {
            return null;
        }
        $row = ApiKeyRef::decorateRow($row);
        $row['url'] = LLMConnector::endpoint($row);
        $row['model'] = $model;
        $account = null;
        try {
            $settings = (new LLMConnector())->diarySettings($row, $account);
        } catch (\DomainException) {
            return null;
        }

        // A missing limit must not inherit one from the previous actor. Bind the projected defaults as well as the row.
        $row['max_tokens'] ??= $settings['max_tokens'] ?? 2048;
        $reviewed = $settings;
        unset($reviewed['API_KEY'], $reviewed['player2_game_key']);
        $fingerprint = hash('sha256', json_encode(['diary-v2', $original, $configuration, $account, $reviewed, $row['max_tokens']],
            JSON_THROW_ON_ERROR));

        return new self($row, $settings, $account, $fingerprint);
    }

    // Keep the review digest stable. A replacement row or an in-place renewal must invalidate queued input.
    public function withGrant(string $revision, ?Closure $recheck, ?Closure $lockGrant = null): self
    {
        $grantFingerprint = hash('sha256', 'diary-grant-v1:' . $this->fingerprint . ':' . $revision);
        return new self($this->row, $this->settings, $this->account, $this->fingerprint, $grantFingerprint, $recheck, $lockGrant);
    }

    // Revalidate only local rows under the owner transaction. Key resolution stays outside.
    public function lockForPublication(int $npcId, string $scope): bool
    {
        return $this->lockGrant !== null && ($this->lockGrant)($npcId, $scope);
    }

    public function matchesGrant(mixed $fingerprint): bool
    {
        return $this->grantFingerprint !== null && $this->grantFingerprint === $fingerprint;
    }

    /** Only the values the prompt builders need. Keep metadata and the credential projection private. */
    public function connector(): array
    {
        return array_intersect_key($this->row, array_flip(['id', 'driver', 'model', 'max_tokens']));
    }

    /** Safe for review. No key values, path, query string or connector metadata. */
    public function preview(?string $grantDigest = null): array
    {
        $row = $this->row;
        $url = parse_url($row['url']);
        $account = $row['driver'] === 'player2json' ? 'Built-in game ID' : 'No API key';
        if ($this->account !== null) {
            $account = (isset($row['api_key_id']) ? 'Selected key ' : 'Provider default ') . $this->account['ref'];
        }
        return [
            'connector_id' => (int) $row['id'], 'label' => $row['label'], 'driver' => $row['driver'],
            'url' => $url['scheme'] . '://' . $url['host'] . (isset($url['port']) ? ':' . $url['port'] : ''),
            'model' => $row['model'], 'provider' => $row['provider'], 'account' => $account, 'digest' => $this->fingerprint,
            'granted' => $grantDigest === $this->fingerprint,
        ];
    }

    public function send(array $messages, int $maxTokens): ?string
    {
        if ($this->recheck === null || $maxTokens < 1 || $maxTokens !== (int) $this->row['max_tokens']
            || !Bootstrap::db()?->isTransactionIdle()) {
            return null;
        }
        $driver = $this->row['driver'];
        $keys = ['CONNECTOR', 'CURRENT_CONNECTOR', 'SYNTH_CORE_CURRENT_CONNECTOR_DATA', 'FORCE_MAX_TOKENS'];
        $previous = [];
        foreach ($keys as $key) {
            if (Bootstrap::exists($key)) $previous[$key] = Bootstrap::config($key);
        }
        try {
            Bootstrap::set('CONNECTOR', [$driver => $this->settings]);
            Bootstrap::set('CURRENT_CONNECTOR', $driver);
            Bootstrap::set('SYNTH_CORE_CURRENT_CONNECTOR_DATA', $this->row);
            Bootstrap::set('FORCE_MAX_TOKENS', $maxTokens);
            $handler = LlmWrapper::legacyConnector($driver, $this->row, diary: $this);
            $reply = $handler->fast_request($messages, ['MAX_TOKENS' => $maxTokens], 'diary');
            return is_string($reply) ? $reply : null;
        } finally {
            foreach ($keys as $key) {
                if (array_key_exists($key, $previous)) Bootstrap::set($key, $previous[$key]);
                else Bootstrap::forget($key);
            }
        }
    }

    // The live read is a veto only. The driver receives the original projection, never the reloaded one.
    public function stillApproved(): bool
    {
        $live = $this->recheck === null ? null : ($this->recheck)();
        return $live instanceof self && $this->matchesGrant($live->grantFingerprint)
            && $live->fingerprint === $this->fingerprint && $live->settings === $this->settings
            && Bootstrap::db()?->isTransactionIdle();
    }

    public function current(string $driver, ?array $row): bool
    {
        return $this->stillApproved() && $row === $this->row && $driver === $row['driver']
            && Bootstrap::config('CURRENT_CONNECTOR') === $driver
            && Bootstrap::config('FORCE_MAX_TOKENS') === (int) $row['max_tokens']
            && Bootstrap::config('SYNTH_CORE_CURRENT_CONNECTOR_DATA') === $row
            && (Bootstrap::config('CONNECTOR')[$driver] ?? null) === $this->settings;
    }

    public function __debugInfo(): array
    {
        return ['fingerprint' => $this->fingerprint];
    }

    public function __serialize(): array
    {
        throw new \LogicException('A diary transport cannot be persisted.');
    }
}
