<?php

declare(strict_types=1);

namespace Synth\Managers\ExtensionManager;

foreach (['Hooks', 'HookResults', 'PromptSections', 'ExtensionInterface', 'DeferredEventSink', 'ExtensionStoreInterface', 'ExtensionStore',
    'DatabaseExtensionStore', 'MigrationChecker', 'ExtensionDatabase', 'ExtensionMigrator', 'ExtensionAutomations', 'ExtensionContext', 'ExtensionRegistrar',
    'ExtensionRoute', 'GuardedWorker', 'SettingsInvalidException', 'ExtensionSettings', 'ManifestValidator', 'ExtensionState', 'FileEventQueue'] as $__file) require_once __DIR__.'/'.$__file.'.php';
unset($__file);
require_once dirname(__DIR__, 2).'/workers/WorkerInterface.php';
require_once dirname(__DIR__, 2).'/workers/WorkerLimits.php';
require_once dirname(__DIR__, 2).'/workers/WorkerReport.php';

// Discovers extensions/<id>/extension.json, validates and enables them, and runs their hooks with error isolation.
// Nothing here may break a dialogue turn: the static entry points used by legacy call sites never throw, and with
// no extension enabled they return the input after one is_file() check.
final class ExtensionManager
{
    public const MAX_SECTION_LINES = 20;
    public const MAX_SECTION_CHARS = 500;
    public const MAX_SECTIONS = 16;
    // Consecutive failures after which an enabled extension is switched off; a timely success resets the count.
    public const FAILURE_LIMIT = 5;
    public const ID_PATTERN = '/^[a-z][a-z0-9]*(-[a-z0-9]+)*$/D';

    private const SLOW_HANDLER_NS = 50_000_000;
    private const SYNC_BUDGET_NS = 500_000_000;

    private static ?self $shared = null;

    private bool $booted = false;
    /** @var array<string, array<string, list<callable>>> extension id => hook => handlers */
    private array $handlers = [];
    /** @var array<string, list<array{method: string, pattern: string, handler: callable}>> extension id => routes */
    private array $routes = [];
    /** @var array<string, array<string, \Synth\Workers\WorkerInterface>> extension id => worker name => worker */
    private array $workers = [];
    /** @var array<string, string> extension id => reason, for extensions enabled but not loaded */
    private array $failed = [];
    private ExtensionState $state;
    /** @var callable */
    private $logger;
    /** @var (callable(string): bool)|null */
    private $wakePublisher;

    public function __construct(private string $root, ?string $stateFile = null, private ?DeferredEventSink $sink = null,
        ?callable $logger = null, ?callable $wakePublisher = null)
    {
        $this->root = rtrim($root, '/\\');
        $this->state = new ExtensionState($stateFile ?? $this->root.'/conf/extensions.json');
        $this->logger = $logger ?? static function (string $message): void {
            require_once dirname(__DIR__, 2).'/lib/autoload.php';
            \Synth\Lib\Logger::log(\Synth\Lib\Logger::WARN, 'ExtensionManager', $message);
        };
        $this->wakePublisher = $wakePublisher;
    }

    // ---- Entry points for the frozen legacy call sites. Never throw; no-op without enabled extensions. ----

    public static function instance(): self
    {
        return self::$shared ??= self::forRoot(dirname(__DIR__, 2));
    }

    // A manager for a server root. Events are deferred to the ExtensionEvents worker only when conf/extensions.json
    // sets "deferred_events": true, because nothing delivers them unless that worker is running.
    public static function forRoot(string $root, ?callable $logger = null): self
    {
        $root = rtrim($root, '/\\');
        $state = new ExtensionState($root.'/conf/extensions.json');
        $sink = $state->exists() && $state->read()['deferred_events'] ? new FileEventQueue($root.'/data/extensions/events') : null;
        return new self($root, null, $sink, $logger);
    }

    public static function useInstance(?self $manager): void
    {
        self::$shared = $manager;
    }

    // Runs the section and prompt filters over a built message list; logs and returns it unchanged on any failure.
    // $context: character_key, npc_name, player_name, world (the turn's bounded situation values).
    public static function dialoguePrompt(array $messages, array $context, array $reserved = []): array
    {
        try {
            return self::instance()->applyPrompt($messages, $context, $reserved);
        } catch (\Throwable $error) {
            self::logStaticFailure('dialoguePrompt', $error);
            return $messages;
        }
    }

    // Collects validated extension prompt sections for a turn; logs and returns [] on any failure.
    /**
     * @param array<string, mixed> $context
     * @param list<string> $reserved
     * @return array<string, mixed>
     */
    public static function dialogueContextSections(array $context, array $reserved = []): array
    {
        try {
            return self::instance()->collectPromptSections($context, $reserved);
        } catch (\Throwable $error) {
            self::logStaticFailure('dialogueContextSections', $error);
            return [];
        }
    }

    // Runs dialogue.prompt.messages over an assembled message list; logs and returns it unchanged on any failure.
    /**
     * @param list<array<string, mixed>> $messages
     * @param array<string, mixed> $context
     * @return list<array<string, mixed>>
     */
    public static function dialoguePromptMessages(array $messages, array $context): array
    {
        try {
            return self::instance()->filterPromptMessages($messages, $context);
        } catch (\Throwable $error) {
            self::logStaticFailure('dialoguePromptMessages', $error);
            return $messages;
        }
    }

    public static function publish(string $hook, array $payload): void
    {
        try { self::instance()->emit($hook, $payload); }
        catch (\Throwable) {}
    }

    // Called only for a newly committed context. A projection failure must never turn admission into a retry.
    public static function committedContext(object $db, array $event, string $session, bool $started): void {
        $payload = $event['payload'];
        $playthrough = (string) $payload['playthrough_id'];
        if ($started) {
            self::publish(Hooks::PLAYTHROUGH_STARTED, ['playthrough_id' => $playthrough,
                'gamets' => (int) ($payload['world']['game_time_ticks'] ?? 0)]);
        }
        if (($event['protocol_version'] ?? 1) !== 2 || !self::wants(Hooks::GAME_EVENT_RECORDED)) return;

        try {
            $rows = \Synth\Core\Entities\System\RuntimeContext::recordedObservations($db, $session, $event);
            foreach ($rows as $row) {
                self::publish(Hooks::GAME_EVENT_RECORDED, [
                    'event_id' => (int) $row['event_id'], 'playthrough_id' => $playthrough,
                    'event_type' => $row['event_type'], 'gamets' => (int) $row['gamets'],
                    'characters_present' => array_values(array_filter(explode('|', (string) $row['people']), 'strlen')),
                    'payload' => ['data' => $row['data'], 'location' => $row['location']],
                ]);
            }
        } catch (\Throwable) {
            error_log('[SYNTH] Unable to read recorded extension events');
        }
    }

    // Runs a 1.1 filter hook over a payload with that hook's result rule (HookResults); never throws, and returns the
    // payload unchanged when nothing is enabled, nothing listens, or a result is refused.
    public static function filterHook(string $hook, array $payload): array
    {
        try {
            $manager = self::instance();
            if (!$manager->hasHandlers($hook)) return $payload;
            return $manager->filter($hook, $payload, HookResults::ruleFor($hook));
        } catch (\Throwable) { return $payload; }
    }

    // True when an enabled extension listens to the hook (one is_file() check when none is enabled).
    public static function wants(string $hook): bool
    {
        try {
            return self::instance()->hasHandlers($hook);
        } catch (\Throwable $error) {
            self::logStaticFailure('wants:' . $hook, $error);
            return false;
        }
    }

    // ---- Hook points ----

    // Collects validated extension prompt sections without mutating any prompt messages.
    /**
     * @param array<string, mixed> $context
     * @param list<string> $reserved
     * @return array<string, mixed>
     */
    public function collectPromptSections(array $context, array $reserved = []): array
    {
        if (!$this->hasHandlers(Hooks::DIALOGUE_CONTEXT_SECTIONS)) {
            return [];
        }
        $filtered = $this->filter(
            Hooks::DIALOGUE_CONTEXT_SECTIONS,
            $context + ['sections' => []],
            static fn (array &$result, array $prior): bool => self::acceptSections($result, $prior, $reserved)
        );
        return is_array($filtered['sections'] ?? null) ? $filtered['sections'] : [];
    }

    // Runs dialogue.prompt.messages over an assembled message list; an invalid result is logged and discarded.
    /**
     * @param list<array<string, mixed>> $messages
     * @param array<string, mixed> $context
     * @return list<array<string, mixed>>
     */
    public function filterPromptMessages(array $messages, array $context): array
    {
        if ($messages === [] || !$this->hasHandlers(Hooks::DIALOGUE_PROMPT_MESSAGES)) {
            return $messages;
        }
        $filtered = $this->filter(
            Hooks::DIALOGUE_PROMPT_MESSAGES,
            ['messages' => $messages] + $context,
            self::validMessages(...)
        );
        return is_array($filtered['messages'] ?? null) ? $filtered['messages'] : $messages;
    }

    // Short turns have no core section map. Add their background before filtering the finished messages.
    public function applyPrompt(array $messages, array $context, array $reserved = []): array
    {
        if (!$this->hasHandlers(Hooks::DIALOGUE_CONTEXT_SECTIONS) && !$this->hasHandlers(Hooks::DIALOGUE_PROMPT_MESSAGES)) {
            return $messages;
        }
        $sections = $this->collectPromptSections($context, $reserved);
        if ($sections !== [] && $messages !== []) {
            $messages = PromptSections::injectIntoMessages($messages, $sections, $reserved);
        }
        return $this->filterPromptMessages($messages, $context);
    }

    // Runs one filter through every enabled extension in id order. A handler that throws, returns a non-array or
    // returns something $accept rejects is skipped and the value continues unchanged.
    public function filter(string $hook, array $payload, ?callable $accept = null): array
    {
        foreach ($this->handlersFor($hook) as $id => $handlers) {
            foreach ($handlers as $handler) {
                if (!isset($this->handlers[$id])) break;
                try {
                    $started = hrtime(true);
                    $result = $handler($payload);
                    $elapsed = hrtime(true) - $started;
                    if (!is_array($result) || ($accept !== null && !$accept($result, $payload))) {
                        $this->fail($id, $hook, 'invalid_filter_result');
                        continue;
                    }
                    $payload = $result;
                    $this->finishHandler($id, $hook, $elapsed);
                } catch (\Throwable $error) {
                    $reason = $error::class . ($error->getMessage() !== '' ? ': ' . $error->getMessage() : '');
                    $this->fail($id, $hook, $reason);
                }
            }
        }
        return $payload;
    }

    // Fires an event: deferred when a sink is installed, inline otherwise. Handler failures are logged and dropped.
    public function emit(string $hook, array $payload): void
    {
        if (!in_array($hook, Hooks::EVENTS, true)) return;
        foreach ($this->handlersFor($hook) as $id => $_) {
            if (!isset($this->handlers[$id])) continue;
            // Workers can keep this registry across several commits and a dashboard disable.
            if (in_array($hook, Hooks::COMMITTED_CHANGES, true) && !in_array($id, $this->state->read()['enabled'], true)) {
                continue;
            }
            if ($this->sink === null || !in_array($hook, Hooks::DEFERRABLE, true)) {
                $this->runEvent($id, $hook, $payload, true);
                continue;
            }
            try { $this->sink->defer($id, $hook, $payload); }
            catch (\Throwable $error) { $this->fail($id, $hook, 'defer_failed: '.$error->getMessage()); }
        }
    }

    // Fires an inline event only for one owning enabled extension (never deferred, never delivered to other extensions).
    public function notifyFor(string $id, string $hook, array $payload): void
    {
        if (!in_array($hook, Hooks::EVENTS, true) || in_array($hook, Hooks::DEFERRABLE, true)) {
            throw new \InvalidArgumentException("not_an_inline_event:{$hook}");
        }
        if (!in_array($id, $this->state->read()['enabled'], true)) {
            return;
        }
        $this->runEvent($id, $hook, $payload, true);
    }

    // Queued delivery by the ExtensionEvents worker has no synchronous time budget. Returns
    // false when the extension has no enabled handler for the hook (disabled or removed since the event was queued).
    public function deliver(string $extensionId, string $hook, array $payload): bool
    {
        // The worker caches handlers across deliveries. Honor a disable between queued events.
        if (!in_array($extensionId, $this->state->read()['enabled'], true)) {
            return false;
        }
        return $this->runEvent($extensionId, $hook, $payload, false);
    }

    // The same event can run inline or from the queue. Nested calls choose their own delivery mode.
    private function runEvent(string $extensionId, string $hook, array $payload, bool $inline): bool
    {
        $handlers = $this->handlersFor($hook)[$extensionId] ?? [];
        foreach ($handlers as $handler) {
            if (!isset($this->handlers[$extensionId])) break; // switched off by an earlier failure of this event
            try {
                $started = hrtime(true);
                $handler($payload);
                $this->finishHandler($extensionId, $hook, hrtime(true) - $started, $inline);
            } catch (\Throwable $error) { $this->fail($extensionId, $hook, $error->getMessage()); }
        }
        return $handlers !== [];
    }

    // A valid result stands even if the handler took too long. Only a timely return resets failures.
    private function finishHandler(string $id, string $hook, int|float $elapsed, bool $inline = true): void
    {
        if (!isset($this->handlers[$id])) return; // A nested hook may have disabled this extension.
        if ($inline && $elapsed > self::SYNC_BUDGET_NS) {
            $this->fail($id, $hook, sprintf(
                'took %.6f ms (500 ms limit). Move blocking work to a deferred event or worker.',
                $elapsed / 1e6
            ));
            return;
        }
        // Slow delivery is diagnostic only. A failed logger must never count against the extension.
        if ($elapsed > self::SLOW_HANDLER_NS) {
            try {
                ($this->logger)(sprintf('[extensions] %s took %.1f ms at %s', $id, $elapsed / 1e6, $hook));
            } catch (\Throwable) {}
        }
        $this->succeeded($id);
    }

    // ---- Discovery and state (used by bin/extensions.php) ----

    /** @return array<string, array{manifest: ?array, errors: list<string>, enabled: bool}> */
    public function discover(bool $includeUninstalled = false): array {
        $found = [];
        $state = $this->state->read();
        $enabled = $state['enabled'];
        foreach (glob($this->root.'/extensions/*/extension.json') ?: [] as $file) {
            $id = basename(dirname($file));
            if (!$includeUninstalled && ($state['uninstalled'][$id] ?? false) === true) continue;
            $manifest = json_decode(strval(file_get_contents($file)), true);
            $errors = json_last_error() === JSON_ERROR_NONE ? ManifestValidator::validate($manifest, $id, dirname($file))
                : ['extension.json is not valid JSON: '.json_last_error_msg()];
            if ($errors === []) $errors = [...$this->migrationProblems($id, $manifest), ...$this->contentOf($id, $manifest)['problems']];
            $found[$id] = ['manifest' => $errors === [] ? $manifest : null, 'errors' => $errors, 'enabled' => in_array($id, $enabled, true)];
        }
        ksort($found);
        return $found;
    }

    /** @return list<string> ids the management surfaces may act on: installed folders plus ids still listed as enabled */
    public function knownIds(): array
    {
        $ids = array_merge(array_keys($this->discover()), $this->state->read()['enabled']);
        $ids = array_filter(array_map('strval', $ids), static fn(string $id): bool => preg_match(self::ID_PATTERN, $id) === 1);
        return array_values(array_unique($ids));
    }

    /**
     * One row per installed extension for the API and UI. It carries a status code, never an error message.
     *
     * @return list<array{id: string, name: string, version: string, description: string, enabled: bool, status: string, failures: int}>
     */
    public function summary(): array
    {
        $state = $this->state->read();
        $failed = $this->failures();
        $rows = [];
        foreach ($this->discover() as $id => $info) {
            $manifest = $info['manifest'] ?? [];
            $status = match (true) {
                $info['errors'] !== [] => 'invalid',
                isset($failed[$id]) => 'load_failed',
                $info['enabled'] => 'enabled',
                isset($state['auto_disabled'][$id]) => 'auto_disabled',
                default => 'disabled',
            };
            $rows[] = ['id' => (string) $id, 'name' => strval($manifest['name'] ?? $id), 'version' => strval($manifest['version'] ?? ''),
                'description' => strval($manifest['description'] ?? ''), 'enabled' => $info['enabled'], 'status' => $status,
                'failures' => $state['failures'][$id] ?? 0];
        }
        return $rows;
    }

    /**
     * Rich summary per installed extension, ordered by id, for the in-game Plugins window and Server Plugins UI.
     *
     * @return list<array<string, mixed>>
     */
    public function summaries(): array
    {
        $state = $this->state->read();
        $failed = $this->failures();
        $rows = [];
        foreach ($this->discover() as $id => $info) {
            $rows[] = $this->summaryOf((string) $id, $info, $state, $failed);
        }

        return $rows;
    }

    /**
     * Describes one extension briefly: identity, status, picture, settings availability, web/in-game pages and problem.
     *
     * @param ?array{manifest: ?array, errors: list<string>, enabled: bool} $info
     * @param ?array<string, mixed> $state
     * @param ?array<string, string> $failed
     * @return array<string, mixed>
     */
    public function summaryOf(string $id, ?array $info = null, ?array $state = null, ?array $failed = null): array
    {
        $state ??= $this->state->read();
        $failed ??= $this->failures();
        if ($info === null) {
            $found = $this->discover();
            if (!isset($found[$id])) {
                throw new \InvalidArgumentException("Unknown extension: {$id}");
            }
            $info = $found[$id];
        }
        $manifest = is_array($info['manifest'] ?? null) ? $info['manifest'] : [];
        $status = match (true) {
            ($info['errors'] ?? []) !== [] => 'invalid',
            isset($failed[$id]) => 'load_failed',
            (bool) ($info['enabled'] ?? false) => 'enabled',
            isset($state['auto_disabled'][$id]) => 'auto_disabled',
            default => 'disabled',
        };
        $allSettings = is_array($manifest['settings'] ?? null) ? $manifest['settings'] : [];
        $inGameSettings = array_filter(
            $allSettings,
            static fn (array $setting): bool => ($setting['ingame'] ?? true) !== false
        );
        $page = is_array($manifest['page'] ?? null) ? $manifest['page'] : null;
        $pagePath = null;
        if ($page !== null) {
            $rawUrl = strval($page['url'] ?? 'web/');
            $sub = str_starts_with($rawUrl, 'web/') ? substr($rawUrl, 4) : ltrim($rawUrl, '/');
            $pagePath = "plugin/{$id}/web/{$sub}";
        }
        $problem = match ($status) {
            'invalid' => mb_substr(implode('; ', $info['errors']), 0, 300) ?: 'invalid',
            'load_failed' => mb_substr((string) ($failed[$id] ?? ''), 0, 300) ?: 'load_failed',
            'auto_disabled' => mb_substr((string) ($state['auto_disabled'][$id]['reason'] ?? ''), 0, 300) ?: 'auto_disabled',
            default => null,
        };

        return [
            'id' => $id,
            'name' => strval($manifest['name'] ?? $id),
            'version' => strval($manifest['version'] ?? ''),
            'description' => strval($manifest['description'] ?? ''),
            'state' => $status,
            'status' => $status,
            'enabled' => (bool) ($info['enabled'] ?? false),
            'failures' => $state['failures'][$id] ?? 0,
            'image' => is_string($manifest['image'] ?? null) ? 'api/v1/extensions/' . rawurlencode($id) . '/image' : null,
            'has_settings' => $inGameSettings !== [],
            'has_web_settings' => $allSettings !== [],
            'has_web_page' => $page !== null,
            'page' => $page === null ? null : [
                'title' => strval($page['title'] ?? ($manifest['name'] ?? $id)),
                'icon' => strval($page['icon'] ?? ''),
                'frame' => strval($page['frame'] ?? 'shell'),
                'path' => $pagePath,
            ],
            'has_ingame_page' => is_string($manifest['ingame_page'] ?? null),
            'ingame_page' => is_string($manifest['ingame_page'] ?? null) ? $manifest['ingame_page'] : null,
            'problem' => $problem,
        ];
    }

    /**
     * Snapshot for game PluginSync: summaries, status map, and non-secret effective settings per extension.
     *
     * @return array{
     *     plugins: list<array<string, mixed>>,
     *     status: array<string, array{enabled: bool, state: string, version: string}>,
     *     settings: array<string, array<string, mixed>>
     * }
     */
    public function syncSnapshot(): array
    {
        $state = $this->state->read();
        $failed = $this->failures();
        $plugins = [];
        $status = [];
        $settings = [];
        foreach ($this->discover() as $id => $info) {
            $id = (string) $id;
            $row = $this->summaryOf($id, $info, $state, $failed);
            $plugins[] = $row;
            $status[$id] = [
                'enabled' => $row['enabled'],
                'state' => $row['state'],
                'version' => $row['version'],
            ];
            $manifest = is_array($info['manifest'] ?? null) ? $info['manifest'] : null;
            $declarations = is_array($manifest['settings'] ?? null) ? $manifest['settings'] : [];
            $saved = is_array($state['settings'][$id] ?? null) ? $state['settings'][$id] : [];
            $settings[$id] = $manifest === null ? [] : ExtensionSettings::publicValues($declarations, $saved);
        }

        return [
            'plugins' => $plugins,
            'status' => $status,
            'settings' => $settings,
        ];
    }

    /**
     * Returns one extension's settings form (plugin summary + sections), for web or game.
     *
     * @return array{plugin: array<string, mixed>, sections: list<array{title: string, settings: list<array<string, mixed>>}>}
     */
    public function settingsForm(string $id, bool $forGame = false): array
    {
        if (preg_match(self::ID_PATTERN, $id) !== 1) {
            throw new \InvalidArgumentException("Unknown extension: {$id}");
        }
        $found = $this->discover();
        if (!isset($found[$id])) {
            throw new \InvalidArgumentException("Unknown extension: {$id}");
        }
        $info = $found[$id];
        if ($info['errors'] !== [] || !is_array($info['manifest'])) {
            throw new \InvalidArgumentException("Extension '{$id}' has an invalid manifest: " . implode('; ', $info['errors']));
        }
        $state = $this->state->read();
        $failed = $this->failures();
        $declarations = is_array($info['manifest']['settings'] ?? null) ? $info['manifest']['settings'] : [];
        $saved = is_array($state['settings'][$id] ?? null) ? $state['settings'][$id] : [];

        return [
            'plugin' => $this->summaryOf($id, $info, $state, $failed),
            'sections' => ExtensionSettings::form($declarations, $saved, $forGame),
        ];
    }

    /**
     * Validates atomically, applies partial patch & null resets via ExtensionState::editSettings(), emits the
     * owner-only plugin.settings.changed hook (without secret values) when enabled and changed, and publishes a
     * best-effort extensions.settings_changed wake hint.
     *
     * @param array<array-key, mixed> $patch
     * @return list<string> Changed setting names in manifest order.
     * @throws \InvalidArgumentException When the extension is unknown or its manifest is invalid.
     * @throws SettingsInvalidException When any setting key or value is invalid (nothing is saved).
     */
    public function saveSettings(string $id, array $patch): array
    {
        if (preg_match(self::ID_PATTERN, $id) !== 1) {
            throw new \InvalidArgumentException("Unknown extension: {$id}");
        }
        $found = $this->discover();
        if (!isset($found[$id])) {
            throw new \InvalidArgumentException("Unknown extension: {$id}");
        }
        $info = $found[$id];
        if ($info['errors'] !== [] || !is_array($info['manifest'])) {
            throw new \InvalidArgumentException("Extension '{$id}' has an invalid manifest: " . implode('; ', $info['errors']));
        }
        $declarations = is_array($info['manifest']['settings'] ?? null) ? $info['manifest']['settings'] : [];

        $savedResult = $this->state->editSettings(static function (\stdClass $state) use ($id, $declarations, $patch): array {
            if (($state->uninstalled->$id ?? false) === true) {
                throw new \InvalidArgumentException("Unknown extension: {$id}");
            }
            $fields = ExtensionSettings::validate($declarations, $patch);
            if ($fields !== []) {
                throw new SettingsInvalidException($fields);
            }
            $current = [];
            if (isset($state->settings) && $state->settings instanceof \stdClass && property_exists($state->settings, $id)) {
                $raw = $state->settings->$id;
                if ($raw instanceof \stdClass) {
                    $current = (array) $raw;
                } elseif (is_array($raw)) {
                    $current = $raw;
                }
            }
            $before = ExtensionSettings::effective($declarations, $current);
            [$next, $changed] = ExtensionSettings::apply($declarations, $current, $patch);
            if ($next === []) {
                if (isset($state->settings) && $state->settings instanceof \stdClass) {
                    unset($state->settings->$id);
                }
            } else {
                if (!isset($state->settings) || !$state->settings instanceof \stdClass) {
                    $state->settings = new \stdClass();
                }
                $state->settings->$id = (object) $next;
            }
            $after = ExtensionSettings::effective($declarations, $next);
            $secrets = array_flip(ExtensionSettings::secretKeys($declarations));
            $shown = array_diff_key(array_flip($changed), $secrets);
            $enabled = is_array($state->enabled ?? null) && in_array($id, $state->enabled, true);

            return [
                'changed' => $changed,
                'enabled' => $enabled,
                'old' => array_intersect_key($before, $shown),
                'new' => array_intersect_key($after, $shown),
            ];
        });

        $this->booted = false;
        if ($savedResult['changed'] !== [] && $savedResult['enabled']) {
            try {
                $this->notifyFor($id, Hooks::PLUGIN_SETTINGS_CHANGED, [
                    'changed' => $savedResult['changed'],
                    'old' => $savedResult['old'],
                    'new' => $savedResult['new'],
                ]);
            } catch (\Throwable $error) {
                try {
                    ($this->logger)("[extensions] plugin.settings.changed not delivered to {$id}: " . $error->getMessage());
                } catch (\Throwable) {
                }
            }
        }
        if ($savedResult['changed'] !== []) {
            $this->publishWakeHint();
        }

        return $savedResult['changed'];
    }

    /**
     * Migrates renamed_from keys and drops undeclared saved keys for one extension (or every discovered valid extension).
     *
     * Writes conf/extensions.json only when a saved value actually changed.
     *
     * @return array<string, list<array{0: string, 1: string}>> Extension id => list of [old, new] moves made.
     */
    public function migrateSettings(?string $id = null): array
    {
        $found = $this->discover();
        $targets = $id !== null ? (isset($found[$id]) ? [$id => $found[$id]] : []) : $found;
        $allMoves = [];
        foreach ($targets as $extId => $info) {
            if ($info['errors'] !== [] || !is_array($info['manifest'])) {
                continue;
            }
            $declarations = is_array($info['manifest']['settings'] ?? null) ? $info['manifest']['settings'] : [];
            $saved = $this->state->read()['settings'][$extId] ?? [];
            if ($saved === []) {
                continue;
            }
            [$migrated, $moves] = ExtensionSettings::migrate($declarations, $saved);
            if ($migrated === $saved) {
                continue;
            }
            $this->state->editSettings(static function (\stdClass $state) use ($extId, $declarations): array {
                $current = [];
                if (isset($state->settings) && $state->settings instanceof \stdClass && property_exists($state->settings, $extId)) {
                    $raw = $state->settings->$extId;
                    $current = $raw instanceof \stdClass ? (array) $raw : (is_array($raw) ? $raw : []);
                }
                [$next] = ExtensionSettings::migrate($declarations, $current);
                if ($next === []) {
                    if (isset($state->settings) && $state->settings instanceof \stdClass) {
                        unset($state->settings->$extId);
                    }
                } else {
                    if (!isset($state->settings) || !$state->settings instanceof \stdClass) {
                        $state->settings = new \stdClass();
                    }
                    $state->settings->$extId = (object) $next;
                }
                return [];
            });
            foreach ($moves as [$old, $new]) {
                try { ($this->logger)("[extensions] {$extId}: setting {$old} renamed to {$new}."); } catch (\Throwable) {}
            }
            $dropped = array_diff(array_keys($saved), array_keys($migrated), array_column($moves, 0));
            if ($dropped !== []) {
                try { ($this->logger)("[extensions] {$extId}: removed undeclared saved settings: " . implode(', ', $dropped)); } catch (\Throwable) {}
            }
            $allMoves[(string) $extId] = $moves;
        }

        return $allMoves;
    }

    /** Returns the validated manifest array for an installed extension, or null when absent/invalid. */
    public function manifestFor(string $id): ?array
    {
        if (preg_match(self::ID_PATTERN, $id) !== 1) {
            return null;
        }
        $found = $this->discover();
        $info = $found[$id] ?? null;

        return is_array($info['manifest'] ?? null) && ($info['errors'] ?? []) === [] ? $info['manifest'] : null;
    }

    /** Best-effort wake hint so the game refreshes extension status/settings; never fails a save or switch. */
    public function publishWakeHint(): void
    {
        try {
            if ($this->wakePublisher !== null) {
                ($this->wakePublisher)('extensions.settings_changed');
                return;
            }
            require_once dirname(__DIR__, 2) . '/lib/autoload.php';
            \Synth\Managers\Notification\NotifyPublisher::publish('extensions.settings_changed');
        } catch (\Throwable) {
        }
    }

    // Only a valid, installed extension can be enabled.
    public function enable(string $id, ?callable $bootDatabase = null): void
    {
        (new ExtensionMigrator($this->root))->withOperation($id, function (callable $apply) use ($id): void {
            $found = $this->discover(true)[$id] ?? throw new \InvalidArgumentException("unknown_extension:{$id}");
            if ($found['errors'] !== []) throw new \InvalidArgumentException('invalid_manifest: '.implode('; ', $found['errors']));
            // A failed publication leaves committed files available for retry.
            try {
                $apply();
            } catch (\Throwable $error) {
                throw new \RuntimeException('migration_failed: '.$error->getMessage());
            }
            $this->state->setEnabled($id, true);
            $this->migrateSettings($id);
            $this->booted = false;
            $this->publishWakeHint();
        }, $bootDatabase);
    }

    // Wait for any earlier enable to publish before disabling it.
    public function disable(string $id, ?callable $bootDatabase = null): void
    {
        (new ExtensionMigrator($this->root))->withOperation($id, function () use ($id): void {
            $this->state->setEnabled($id, false);
            $this->booted = false;
            $this->publishWakeHint();
        }, $bootDatabase);
    }

    // Use the same operation lock as enable. No extension code, migration rollback or filesystem deletion runs here.
    public function uninstall(string $id, bool $deleteSettings = false, ?callable $bootDatabase = null): void {
        (new ExtensionMigrator($this->root))->withOperation($id, function () use ($id, $deleteSettings): void {
            $dir = $this->root.'/extensions/'.$id;
            if (is_link($dir) || is_link($dir.'/extension.json') || !is_file($dir.'/extension.json')) {
                throw new \InvalidArgumentException('unknown_extension');
            }
            $found = $this->discover(true)[$id] ?? throw new \InvalidArgumentException('unknown_extension');
            if ($found['errors'] !== []) throw new \InvalidArgumentException('invalid_manifest');
            $this->state->uninstall($id, $deleteSettings);
            $this->booted = false;
        }, $bootDatabase);
    }

    // Whether an installed extension asks for the automations permission, enabled or not.
    public function mayAutomate(string $id): bool
    {
        return in_array('automations', $this->manifestOf($id)['permissions'] ?? [], true);
    }

    /** What every enabled, valid extension with the automations permission ships, by id. @return array<string, array{scripts: list<array>, triggers: list<array>}> */
    public function automationContent(): array
    {
        $shipped = [];
        foreach ($this->state->exists() ? $this->state->read()['enabled'] : [] as $id) {
            if (!$this->mayAutomate($id)) continue;
            $content = $this->contentOf($id, $this->manifestOf($id));
            if ($content['problems'] === []) $shipped[$id] = $content;
        }
        return $shipped;
    }

    /** @return array<string, string> enabled extensions that failed to load, with the reason */
    public function failures(): array
    {
        $this->boot();
        return $this->failed;
    }

    // ---- Routes and workers (extension-provided) ----

    /**
     * Answers one request for /api/v1/ext/<id>/<path>. The id must be an enabled, loaded extension (the registry in
     * conf/extensions.json), never a name taken from the URL alone. Handler failures count against the extension.
     *
     * @param array<string, string> $query
     * @param array<string, mixed>|null $body
     * @return array{status: int, body: array<string, mixed>, allow?: list<string>}
     */
    public function handleRoute(string $id, string $method, string $path, array $query = [], ?array $body = null): array
    {
        if (preg_match(self::ID_PATTERN, $id) !== 1 || !in_array($id, $this->state->read()['enabled'], true)) {
            return ['status' => 404, 'body' => ['ok' => false, 'error' => 'Route not found']];
        }
        $this->boot();
        $segments = $path === '' ? [] : explode('/', trim($path, '/'));
        $allowed = [];
        foreach ($this->routes[$id] ?? [] as $route) {
            $parameters = self::matchPattern($route['pattern'], $segments);
            if ($parameters === null) continue;
            if ($route['method'] !== strtoupper($method)) { $allowed[] = $route['method']; continue; }
            try {
                $result = ($route['handler'])(new ExtensionRoute(strtoupper($method), implode('/', $segments), $parameters, $query, $body));
                $answer = self::routeAnswer($result);
                if ($answer === null) throw new \UnexpectedValueException('invalid_route_result');
                $this->succeeded($id);
                return $answer;
            } catch (\Throwable $error) {
                $this->fail($id, 'route', $error->getMessage());
                return ['status' => 500, 'body' => ['ok' => false, 'error' => 'Extension route failed']];
            }
        }
        if ($allowed !== []) return ['status' => 405, 'body' => ['ok' => false, 'error' => 'Method not allowed'], 'allow' => array_values(array_unique($allowed))];
        return ['status' => 404, 'body' => ['ok' => false, 'error' => 'Route not found']];
    }

    /** @return list<string> "<id>:<name>" of every worker the enabled, valid extensions declare (read from manifests; nothing is loaded) */
    public function workerNames(): array
    {
        $names = [];
        foreach ($this->state->read()['enabled'] as $id) {
            if (preg_match(self::ID_PATTERN, $id) !== 1) continue;
            $file = $this->root.'/extensions/'.$id.'/extension.json';
            $manifest = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
            if (!is_array($manifest) || ManifestValidator::validate($manifest, $id, dirname($file)) !== []) continue;
            foreach ($manifest['provides']['workers'] ?? [] as $worker) $names[] = $id.':'.$worker;
        }
        sort($names);
        return $names;
    }

    /** The guarded worker for "<id>:<name>"; loads that extension only when called. */
    public function createWorker(string $full): \Synth\Workers\WorkerInterface
    {
        if (preg_match('/^([a-z][a-z0-9]*(?:-[a-z0-9]+)*):([a-z][a-z0-9]*(?:-[a-z0-9]+)*)$/D', $full, $m) !== 1 || !in_array($full, $this->workerNames(), true)) {
            throw new \InvalidArgumentException('unknown_extension_worker');
        }
        $this->boot();
        $worker = $this->workers[$m[1]][$m[2]] ?? throw new \InvalidArgumentException('unknown_extension_worker');
        return new GuardedWorker($m[1], $worker, fn(string $class) => $this->fail($m[1], 'worker', $class), fn() => $this->succeeded($m[1]));
    }

    // ---- Internals ----

    // An installed extension's manifest; empty when it is missing or invalid.
    private function manifestOf(string $id): array
    {
        $file = $this->root.'/extensions/'.$id.'/extension.json';
        $manifest = preg_match(self::ID_PATTERN, $id) === 1 && is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        return ManifestValidator::validate($manifest, $id, dirname($file)) === [] ? $manifest : [];
    }

    /** What the files named under the manifest's `content` hold. @return array{scripts: list<array>, triggers: list<array>, problems: list<string>} */
    private function contentOf(string $id, array $manifest): array
    {
        if (($manifest['content'] ?? []) === []) return ['scripts' => [], 'triggers' => [], 'problems' => []];
        require_once dirname(__DIR__, 2).'/lib/autoload.php';
        return \Synth\Managers\AutomationManager\PluginAutomations::read($this->root.'/extensions/'.$id, $manifest);
    }

    /** @return list<string> */
    private function migrationProblems(string $id, array $manifest): array
    {
        $migrator = new ExtensionMigrator($this->root);
        if (!$migrator->hasMigrations($id)) return [];
        $problems = $migrator->fileProblems($id);
        if (!in_array('storage.tables', $manifest['permissions'] ?? [], true)) $problems[] = 'migrations need the storage.tables permission';
        return $problems;
    }

    /** @return array<string, string>|null the {name} values when the segments match the pattern */
    private static function matchPattern(string $pattern, array $segments): ?array
    {
        $parts = explode('/', $pattern);
        if (count($parts) !== count($segments)) return null;
        $values = [];
        foreach ($parts as $i => $part) {
            if (preg_match('/^\{([a-z][a-z0-9_]*)\}$/D', $part, $m) === 1) {
                if (preg_match('/^[A-Za-z0-9_.-]{1,100}$/D', $segments[$i]) !== 1) return null;
                $values[$m[1]] = $segments[$i];
            } elseif ($part !== $segments[$i]) return null;
        }
        return $values;
    }

    /** @return array{status: int, body: array}|null */
    private static function routeAnswer(mixed $result): ?array
    {
        if (!is_array($result)) return null;
        if (array_key_exists('body', $result) && is_array($result['body']) && array_diff(array_keys($result), ['status', 'body']) === []) {
            $status = $result['status'] ?? 200;
            $body = $result['body'];
        } else { $status = 200; $body = $result; }
        $json = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if (!is_int($status) || $status < 200 || $status > 599 || !is_string($json) || strlen($json) > HookResults::MAX_BODY_BYTES) return null;
        return ['status' => $status, 'body' => $body];
    }

    private function hasHandlers(string $hook): bool
    {
        return $this->handlersFor($hook) !== [];
    }

    /** @return array<string, list<callable>> */
    private function handlersFor(string $hook): array
    {
        $this->boot();
        $out = [];
        foreach ($this->handlers as $id => $byHook) if (!empty($byHook[$hook])) $out[$id] = $byHook[$hook];
        return $out;
    }

    private function boot(): void
    {
        if ($this->booted) return;
        $this->booted = true;
        $this->handlers = [];
        $this->routes = [];
        $this->workers = [];
        $this->failed = [];
        if (!$this->state->exists()) return;
        $state = $this->state->read();
        $ids = $state['enabled'];
        sort($ids);
        foreach ($ids as $id) {
            try {
                $loaded = $this->load($id, $state['settings'][$id] ?? []);
                $this->handlers[$id] = $loaded['handlers'];
                $this->routes[$id] = $loaded['routes'];
                $this->workers[$id] = $loaded['workers'];
            }
            catch (\Throwable $error) {
                $this->failed[$id] = $error->getMessage();
                $this->fail($id, 'load', $error->getMessage());
            }
        }
    }

    private function load(string $id, array $values): array
    {
        if (preg_match(self::ID_PATTERN, $id) !== 1) throw new \InvalidArgumentException('invalid_id');
        $dir = $this->root.'/extensions/'.$id;
        $json = is_file($dir.'/extension.json') ? file_get_contents($dir.'/extension.json') : false;
        if ($json === false) throw new \RuntimeException('extension_missing');
        $manifest = json_decode($json, true);
        $errors = ManifestValidator::validate($manifest, $id, $dir);
        if ($errors !== []) throw new \InvalidArgumentException('invalid_manifest: '.implode('; ', $errors));
        $declarations = is_array($manifest['settings'] ?? null) ? $manifest['settings'] : [];
        if ($values !== []) {
            [$migrated] = ExtensionSettings::migrate($declarations, $values);
            if ($migrated !== $values) {
                $this->migrateSettings($id);
                $values = $migrated;
            }
        }
        foreach ($manifest['autoload']['psr-4'] as $prefix => $folder) self::autoload($prefix, $dir.'/'.trim($folder, '/'));
        $entry = $manifest['entry'];
        if (!class_exists($entry) || !is_subclass_of($entry, ExtensionInterface::class)) throw new \RuntimeException('entry_class_invalid');
        $legacyFile = $this->root.'/data/extensions/'.$id.'.json';
        // The store connects on first use: the database store when a session exists, else the old file store.
        // Only the real server root uses the shared database; a manager over another root (tests, tools) keeps its files.
        $realRoot = realpath($this->root) === realpath(dirname(__DIR__, 2));
        $store = static function () use ($id, $legacyFile, $realRoot): ExtensionStoreInterface {
            try {
                if (!$realRoot) return new ExtensionStore($legacyFile);
                return new DatabaseExtensionStore($id, \Synth\Core\DbManager\Dao\ExtensionDataDao::current(), $legacyFile);
            }
            catch (\Throwable) { return new ExtensionStore($legacyFile); }
        };
        $context = new ExtensionContext($id, $manifest['settings'] ?? [], $values, $store, $manifest['permissions'] ?? []);
        $registrar = new ExtensionRegistrar($context, $manifest['hooks'] ?? [], $manifest['provides'] ?? []);
        (new $entry())->register($registrar);
        return ['handlers' => $registrar->handlers(), 'routes' => $registrar->routes(), 'workers' => $registrar->workers()];
    }

    private static function autoload(string $prefix, string $folder): void
    {
        spl_autoload_register(static function (string $class) use ($prefix, $folder): void {
            if (!str_starts_with($class, $prefix)) return;
            $file = $folder.'/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
            if (is_file($file)) require_once $file;
        });
    }

    private function fail(string $id, string $hook, string $reason): void
    {
        // A nested dispatch can retire the registration before its caller throws. Load runs before registration.
        if ($hook !== 'load' && !isset($this->handlers[$id])) return;
        try { ($this->logger)("[extensions] {$id} failed at {$hook}: ".mb_substr($reason, 0, 300)); }
        catch (\Throwable) {}
        try {
            $count = $this->state->recordFailure($id, "{$hook}: {$reason}", self::FAILURE_LIMIT);
            if ($count === 0 || $count >= self::FAILURE_LIMIT) {
                unset($this->handlers[$id], $this->routes[$id], $this->workers[$id]);
                if ($count === 0) return; // Another manager already disabled it.
                ($this->logger)("[extensions] {$id} disabled after ".self::FAILURE_LIMIT.' failures');
            }
        } catch (\Throwable) {}
    }

    // A clean run resets the extension's failure count; the file is only rewritten when a count was recorded.
    private function succeeded(string $id): void
    {
        try { $this->state->clearFailures($id); }
        catch (\Throwable) {}
    }

    private static function logStaticFailure(string $where, \Throwable $error): void
    {
        $detail = '[extensions] ' . $where . ' failed (' . $error::class . '): ' . mb_substr($error->getMessage(), 0, 300);
        try {
            require_once dirname(__DIR__, 2).'/lib/autoload.php';
            \Synth\Lib\Logger::log(\Synth\Lib\Logger::WARN, 'ExtensionManager', $detail);
        } catch (\Throwable) {
            error_log($detail);
        }
    }

    // An invalid contribution rejects this handler. Well-formed names reserved by the renderer
    // are omitted individually. A replacement is a new contribution at the end of the list.
    private static function acceptSections(array &$result, array $prior, array $reserved): bool
    {
        $sections = $result['sections'] ?? null;
        if (!is_array($sections) || count($sections) > self::MAX_SECTIONS) return false;
        $unchanged = $added = [];
        foreach ($sections as $name => $raw) {
            if (!is_string($name) || preg_match(PromptSections::TAG_PATTERN, $name) !== 1
                || PromptSections::isValidAnchor($name)) return false;
            $entry = PromptSections::normalizeEntry($raw);
            if ($entry === null || count($entry['lines']) > self::MAX_SECTION_LINES) return false;
            foreach ($entry['lines'] as $line) {
                if (mb_strlen($line) > self::MAX_SECTION_CHARS) return false;
            }
            if ($entry['lines'] === [] || PromptSections::isReservedTag($name, $reserved)) continue;
            if (($prior['sections'][$name] ?? null) === $raw) {
                $unchanged[$name] = $raw;
            } else {
                $added[$name] = $raw;
            }
        }
        $result['sections'] = $unchanged + $added;
        return true;
    }

    // Only the host can create function calls and their bound results. Preserve each adjacent
    // pair verbatim, including the receipt status, while allowing edits to surrounding chat.
    private static function validMessages(array $result, array $prior): bool
    {
        $messages = $result['messages'] ?? null;
        if (!is_array($messages) || $messages === [] || !array_is_list($messages)) return false;
        $pairs = [];
        foreach ($prior['messages'] as $i => $message) {
            if (isset($message['tool_calls'])) {
                $pairs[] = [$message, $prior['messages'][$i + 1] ?? null];
            }
        }
        $next = 0;
        for ($i = 0; $i < count($messages); ++$i) {
            $message = $messages[$i];
            if (!is_array($message)) return false;
            if (array_key_exists('tool_calls', $message)) {
                $tool = $messages[++$i] ?? null;
                if (($pairs[$next++] ?? null) !== [$message, $tool] || ($tool['role'] ?? null) !== 'tool') return false;
                continue;
            }
            if (!in_array($message['role'] ?? null, ['system', 'user', 'assistant'], true)
                || !is_string($message['content'] ?? null) || !mb_check_encoding($message['content'], 'UTF-8')) return false;
            // Preserve host history annotations, but never admit extra provider fields from a filter.
            if (count($message) > 2 && !in_array($message, $prior['messages'], true)) return false;
        }
        return $next === count($pairs);
    }
}
