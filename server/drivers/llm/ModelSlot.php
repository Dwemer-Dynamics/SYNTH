<?php

// Schedule the actual provider destination across PHP requests and CLI workers.
declare(strict_types=1);

namespace Synth\Drivers\Llm;

use Synth\Bootstrap;
use Synth\Core\Entities\System\ConfigSetting;
use Synth\Core\Entities\System\LlmConnector;

final class ModelSlot {
    public const COMBAT = 1;
    public const PLAYER = 2;
    public const CONVERSATION = 3;
    public const QUEUED = 4;
    public const AMBIENT = 5;
    public const WORKER = 6;
    // Background writers that use the Large tasks model until they have their own.
    private const LARGE = [
        'CORE_CONNECTOR_SUMMARY',
        'CORE_CONNECTOR_MEDIUMTERM',
        'CORE_CONNECTOR_PROFILES',
        'RELLLM_CONNECTOR',
        'BGL_LIFE_CONNECTOR',
    ];

    // Background tasks where explicit 0 means Off (no fallback), while null/'' inherits the Large tasks model.
    private const EXPLICIT_OFF = [
        'RELLLM_CONNECTOR',
        'BGL_LIFE_CONNECTOR',
        'CORE_CONNECTOR_MEDIUMTERM',
    ];

    // The one slot every dialogue reply shares while CONVERSATIONS_REPLIES_AT_ONCE is 1.
    private const REPLY = 'synth.reply';

    private static array $held = [];
    private static array $scope = [];
    private bool $released = false;
    private bool $reserved = false;
    private int $ownerId = 0;
    private int $nextCheck = 0;

    // Session locks are reentrant. A nested request must never acquire the same slot.
    private function __construct(private string $key, private int $priority, private ?object $db) {
        self::$held[$key] = \WeakReference::create($this);
    }

    // Keep the first possible send sticky across stream reads, connector fallbacks and profile fields.
    public static function markTransportStarted(): void {
        foreach (['SYNTH_DIARY_JOB_LEASE', 'SYNTH_PROFILE_JOB_LEASE', 'SYNTH_MEMORY_JOB_LEASE',
            'SYNTH_MIDDLETERM_JOB_LEASE', 'SYNTH_RELATIONSHIP_JOB_LEASE', 'SYNTH_INTERACTION_JOB_LEASE'] as $key) {
            if ((Bootstrap::config($key)['transport_started'] ?? null) === false) {
                Bootstrap::setAt($key, 'transport_started', true);
            }
        }
    }

    // Missing or replaced lease evidence cannot authorize a refund.
    public static function canDeferAttempt(string $key, int $id, string $token): bool {
        $lease = Bootstrap::config($key);
        return ($lease['id'] ?? null) === $id && ($lease['token'] ?? null) === $token
            && ($lease['transport_started'] ?? null) === false;
    }

    // A supervisor may outlive the dashboard request that changed this switch.
    public static function enabled(): bool {
        $db = self::session();
        $value = $db instanceof \sql ? ConfigSetting::image('SINGLE_MODEL_MODE', false, $db)['config_value'] ?? null : null;
        return filter_var($value ?? Bootstrap::config('SINGLE_MODEL_MODE', false), FILTER_VALIDATE_BOOLEAN);
    }

    // Preserve explicit assignments and Off sentinels. Never write an inherited connector.
    public static function role(string $name, ?array $saved = null): int {
        $value = $saved === null ? Bootstrap::config($name) : ($saved[$name] ?? null);
        if (in_array($name, self::EXPLICIT_OFF, true) && ($value === 0 || $value === '0')) {
            return 0;
        }
        if (!in_array($value, [null, '', 0, '0'], true)) {
            return (int) $value;
        }
        // Auto Chat keeps the model it shared with rewrites until it has its own.
        if ($name === 'CORE_CONNECTOR_AUTO_CHAT') {
            return self::role('CORE_CONNECTOR_PLAYER', $saved);
        }
        // Rewrites and Auto Chat are small tasks. They never borrow the Standard model.
        if ($name === 'CORE_CONNECTOR_PLAYER') {
            return (int) ($saved === null ? Bootstrap::config('CORE_CONNECTOR_SMALL') : ($saved['CORE_CONNECTOR_SMALL'] ?? 0));
        }
        if (in_array($name, self::LARGE, true)) {
            $large = (int) ($saved === null ? Bootstrap::config('CORE_CONNECTOR_LARGE') : ($saved['CORE_CONNECTOR_LARGE'] ?? 0));
            if ($large > 0) {
                return $large;
            }
        }
        // A saved test can outlive the request's boot-time configuration while queued.
        $enabled = $saved === null ? self::enabled() : filter_var($saved['SINGLE_MODEL_MODE'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if (!$enabled) {
            return 0;
        }
        $decision = $saved === null ? Bootstrap::config('CORE_CONNECTOR_DECISION') : ($saved['CORE_CONNECTOR_DECISION'] ?? 0);
        $standard = LlmConnector::standardDestination();
        $model = strtolower(ltrim(trim($standard['model'] ?? ''), '~'));
        if ($model === '' || str_starts_with($model, 'typesafe/jev-')
            || !in_array($standard['driver'] ?? '', ['openaijson', 'openrouterjson', 'google_openaijson', 'groqjson', 'koboldcppjson'], true)
            || (int) $standard['connector_id'] === (int) $decision) {
            return 0;
        }
        return (int) $standard['connector_id'];
    }

    // Scope priority to the issuing fiber, including during nested callbacks.
    public static function during(int $priority, callable $work, ?object $db = null, ?callable $beforeDispatch = null): mixed {
        $id = self::owner();
        self::$scope[$id][] = [$priority, $db ?? self::session(), $beforeDispatch];
        try {
            return $work();
        } finally {
            array_pop(self::$scope[$id]);
            if (!self::$scope[$id]) {
                unset(self::$scope[$id]);
            }
        }
    }

    // Native dialogue owns an explicit session and never installs a global request claim.
    private static function session(): ?object {
        $scope = self::$scope[self::owner()] ?? [];
        return end($scope)[1] ?? Bootstrap::db();
    }

    // The main stack has no fiber object.
    private static function owner(): int {
        $fiber = \Fiber::getCurrent();
        return $fiber ? spl_object_id($fiber) : 0;
    }

    // Credentials, sampling settings and connector labels do not create inference capacity.
    private static function key(string $url, string $model): string {
        $parts = parse_url(trim($url)) ?: [];
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = strtolower($parts['host'] ?? '');
        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);
        $path = rtrim($parts['path'] ?? '', '/');
        return 'synth.model:' . hash('sha256', "$scheme://$host:$port$path\n" . trim($model));
    }

    // One loaded local model serves both its stream and chat paths.
    private static function destinationKey(array $row): string {
        return self::key($row['url'] ?? '', ($row['driver'] ?? '') === 'koboldcppjson' ? '@koboldcpp' : ($row['model'] ?? ''));
    }

    // Skip optional prompt work only when it shares the selected reply model.
    public static function same(array $first, array $second): bool {
        return !empty($first['url']) && self::enabled() && self::destinationKey($first) === self::destinationKey($second);
    }

    // Reserve before claiming a durable attempt. Only this stack's matching transport may consume it.
    public static function reserve(int $id): ?self {
        if ($id <= 0 || !self::enabled()) {
            return null;
        }
        $row = LlmConnector::destination($id);
        if (empty($row['url']) || (empty($row['model']) && $row['driver'] !== 'koboldcppjson')) {
            return null;
        }
        $slot = self::acquire(self::destinationKey($row), self::WORKER, 0, null, null);
        $slot->reserved = true;
        $slot->ownerId = self::owner();
        return $slot;
    }

    // Legacy background completions normally use file_get_contents. They need a cancellable pump while scheduled.
    public static function needsPump(string $url, array $http): bool {
        return preg_match('~^https?://~i', $url) && isset($http['content']) && self::enabled()
            && self::model($http) !== null;
    }

    // Do not schedule speech, embeddings or other JSON requests on this shared transport.
    private static function model(array $http): ?string {
        if (!empty($http['synth_kobold_base'])) {
            return '@koboldcpp';
        }
        $body = $http['content'] ?? null;
        $data = is_string($body) ? json_decode($body, true) : null;
        return isset($data['messages']) && is_string($data['model'] ?? null) ? $data['model'] : null;
    }

    // Use the wire model after driver-specific overrides.
    public static function fromHttp(string $url, array $http, int &$timeout, callable $active, ?int $id): ?self {
        $model = self::model($http);
        if ($model === null) {
            return null;
        }
        $url = $http['synth_kobold_base'] ?? $url;
        $row = Bootstrap::config('SYNTH_CORE_CURRENT_CONNECTOR_DATA');
        if (!$id && ($row['url'] ?? null) === $url && ($row['model'] ?? null) === $model) {
            $id = (int) ($row['id'] ?? 0);
        }
        return self::enter($url, $model, $timeout, $active, $id) ?? self::reply($timeout, $active);
    }

    /**
     * With CONVERSATIONS_REPLIES_AT_ONCE at 1, one dialogue reply at a time over every model: your turn waits for the reply
     * under way and nearby talk gives up. Workers and tool requests never count. Single Model Mode schedules by itself.
     */
    private static function reply(int &$milliseconds, callable $active): ?self {
        $priority = self::priority();
        if (self::enabled() || $priority === self::QUEUED || $priority === self::WORKER || isset(self::$held[self::REPLY])
            || (int) (Bootstrap::config('CONVERSATIONS_REPLIES_AT_ONCE') ?? 2) !== 1) {
            return null;
        }
        $start = hrtime(true);
        $slot = self::acquire(self::REPLY, $priority, $start + $milliseconds * 1000000, $active, null);
        $milliseconds = max(1, $milliseconds - (int) ceil((hrtime(true) - $start) / 1000000));

        return $slot;
    }

    // The issuing scope's priority, else the one the current request's purpose has.
    private static function priority(): int {
        $scope = self::$scope[self::owner()] ?? [];
        if (!$scope && (Bootstrap::config('SYNTH_PROFILE_JOB_LEASE') || Bootstrap::config('SYNTH_MEMORY_JOB_LEASE'))) {
            return self::WORKER;
        }
        return end($scope)[0] ?? match (Bootstrap::gameRequest()[0] ?? '') {
            'rechat', 'director', 'instruction' => self::CONVERSATION,
            'greeting', 'npc_greeting', 'auto_greeting', 'bored', 'combat_bark', 'combatbark',
            'background', 'narration', 'random_narration' => self::AMBIENT,
            'diary', 'diary_player', 'relationship_eval', 'summary', 'middleterm' => self::WORKER,
            'inputtext', 'inputtext_s', 'narrator_inputtext', 'inputaudio', 'inputaudio_s' => self::PLAYER,
            default => Bootstrap::claimedRequest() ? self::PLAYER : self::QUEUED,
        };
    }

    // Classify the request after routing. A named image and a chat request use the same key.
    public static function enter(string $url, mixed $model, int &$milliseconds, ?callable $active = null, ?int $id = null): ?self {
        if (!is_string($model) || trim($model) === '') {
            return null;
        }
        $start = hrtime(true);
        $key = self::key($url, $model);
        $held = (self::$held[$key] ?? null)?->get();
        if ($held?->reserved && $held->ownerId === self::owner()) {
            if ($active !== null) {
                $active();
            }
            $held->reserved = false;
            return $held;
        }
        if (!self::enabled()) {
            return null;
        }
        $scope = self::$scope[self::owner()] ?? [];
        $slot = self::acquire($key, self::priority(), $start + $milliseconds * 1000000, $active, $id);
        // Recheck caller-owned consent while holding the destination, before any transport starts.
        $beforeDispatch = end($scope)[2] ?? null;
        if ($beforeDispatch !== null) {
            try {
                $beforeDispatch();
            } catch (\Throwable $error) {
                $slot->release();
                throw $error;
            }
        }
        $milliseconds -= (int) ceil((hrtime(true) - $start) / 1000000);
        if ($milliseconds <= 0) {
            $slot->release();
            throw new ModelBusy('timeout');
        }
        return $slot;
    }

    // Never wait on another call on this session. Remove waiter markers even on cancellation.
    private static function acquire(string $key, int $priority, int $deadline, ?callable $active, ?int $id): self {
        if (isset(self::$held[$key])) {
            throw new ModelBusy('model_busy');
        }
        $db = self::session();
        $waiting = false;
        try {
            do {
                if ($active !== null) {
                    $active();
                }
                if (LlmConnector::modelLock($key, 0, true, $db)) {
                    $slot = new self($key, $priority, $db);
                    try {
                        if (!LlmConnector::modelWaiting($key, $priority, $db)) {
                            if ($waiting && $id > 0) {
                                $row = LlmConnector::destination($id, $db);
                                if (!$row || self::destinationKey($row) !== $key) {
                                    throw new ModelBusy('model_changed');
                                }
                            }
                            return $slot;
                        }
                    } catch (\Throwable $error) {
                        $slot->release();
                        throw $error;
                    }
                    $slot->release();
                }
                if ($priority >= self::AMBIENT) {
                    throw new ModelBusy('model_busy');
                }
                if (!$waiting) {
                    $waiting = LlmConnector::modelLock($key, $priority, true, $db);
                }
                usleep(max(0, min(40000, intdiv($deadline - hrtime(true), 1000))));
            } while (hrtime(true) < $deadline);
            throw new ModelBusy('timeout');
        } finally {
            if ($waiting) {
                LlmConnector::modelLock($key, $priority, false, $db);
            }
        }
    }

    // Only combat and player turns interrupt a claimed diary or relationship job.
    public function check(): void {
        if ($this->priority < self::QUEUED || hrtime(true) < $this->nextCheck) {
            return;
        }
        $this->nextCheck = hrtime(true) + 150000000;
        $priority = Bootstrap::config('SYNTH_DIARY_JOB_LEASE') || Bootstrap::config('SYNTH_INTERACTION_JOB_LEASE')
            || Bootstrap::config('SYNTH_RELATIONSHIP_JOB_LEASE')
            ? self::CONVERSATION : $this->priority;
        if (LlmConnector::modelWaiting($this->key, $priority, $this->db)) {
            throw new ModelBusy('model_busy');
        }
    }

    // Closing a stream and discarding a reservation may both reach this method.
    public function release(): void {
        if (!$this->released) {
            $this->released = true;
            unset(self::$held[$this->key]);
            LlmConnector::modelLock($this->key, 0, false, $this->db);
        }
    }

    // Release unused reservations on any early return.
    public function __destruct() {
        $this->release();
    }
}
