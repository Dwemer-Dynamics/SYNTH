<?php

namespace Synth;

use Synth\Core\DbManager\Dao\CharacterDao;
use Synth\Core\NarratorOutput;
use Synth\Core\DbManager\Dao\PrivateNarratorDao;
use Synth\Core\DbManager\Dao\SaveDao;
use Synth\Core\DbManager\Dao\GeneralSettingsDao;
use Synth\Core\TurnOutput;
use Synth\Core\DbManager\Dao\UtteranceDao;
use Synth\Drivers\Llm\LlmWrapper;
use Synth\Drivers\Llm\OpenAiCompatibleDriver;
use Synth\Drivers\Tts\NarratorSpeechDriver;
use Synth\Drivers\Tts\ProfileSpeechDriver;
use Synth\Drivers\Tts\TtsWrapper;
use Synth\Managers\CharacterManager\CharacterManager;
use Synth\Managers\ConfigManager\RuntimeConfig;
use Synth\Managers\ContextManager\ContextManager;
use Synth\Managers\DialogueManager\DialogueManager;
use Synth\Managers\DialogueManager\SongLibrary;
use Synth\Managers\Narrator\PrivateNarratorManager;
use Synth\Managers\PromptManager\PromptManager;
use Synth\Managers\ReceiptManager\ReceiptManager;
use Synth\Managers\SaveState\SaveState;
use Synth\Managers\SessionManager\SessionManager;
use Synth\Managers\SpeechManager\SpeechManager;
use Synth\Managers\WorldKnowledgeManager\WorldKnowledgeManager;

require_once __DIR__.'/lib/autoload.php';
// Loaded directly so the accessors work in a checkout without vendor/ (health.php reports that case).
require_once __DIR__.'/managers/ConfigManager/RuntimeConfig.php';

// The one composition root: server configuration, the shared PostgreSQL connection and the dialogue services.
// boot() (native dialogue API) keeps configuration in this object; runtime() (legacy pages, CLI and workers, via
// lib/runtime_bootstrap.php) loads it into the ConfigManager projection (RuntimeConfig) that the accessors below read.
// Neither writes runtime globals.
final class Bootstrap
{
    private static ?self $current = null;
    private static bool $loaded = false;

    private function __construct(public readonly string $root, public readonly array $config, public readonly \sql $db) {}

    // Legacy files the dialogue services still need and the autoloader cannot find; loaded on first use so the
    // legacy runtime session (lib/runtime_bootstrap.php) can start through this class without pulling them in.
    private static function load(): void
    {
        if (self::$loaded) return;
        self::$loaded = true;
        require_once __DIR__.'/lib/postgresql.class.php';
        require_once __DIR__.'/lib/settings.php';
        require_once __DIR__.'/core/dbmanager/dao/CharacterDao.php';
        require_once __DIR__.'/core/dbmanager/dao/GeneralSettingsDao.php';
    }

    /** The instance the legacy runtime session started (Bootstrap::runtime), or null before it ran. */
    public static function current(): ?self
    {
        return self::$current;
    }

    public static function boot(string $root): self
    {
        self::load();
        $config = self::readConfiguration($root);
        if (($config['DBDRIVER'] ?? '') !== 'postgresql') throw new \RuntimeException('PostgreSQL is not configured');
        return new self($root, $config, new \sql($config));
    }

    /**
     * The shared database handle (legacy `$GLOBALS['db']`), or null when none is installed. A legacy global `$db` (the
     * pipeline's, or one a test assigns) is the live value while it exists, as for every name (RuntimeConfig).
     */
    public static function db(): ?object
    {
        $db = RuntimeConfig::get('db');
        return is_object($db) ? $db : null;
    }

    /** The engine root with a trailing separator (legacy ENGINE_PATH), or null when the runtime session did not set it. */
    public static function enginePath(): ?string
    {
        $path = RuntimeConfig::get('ENGINE_PATH');
        return is_string($path) && $path !== '' ? $path : null;
    }

    /** One configuration or runtime value of the projection (RuntimeConfig), or $default when missing or null. */
    public static function config(string $name, mixed $default = null): mixed
    {
        return RuntimeConfig::get($name, $default);
    }

    /** Writer for one runtime value (legacy `$GLOBALS[$name] = $value`); the one place writers go through. */
    public static function set(string $name, mixed $value): void
    {
        RuntimeConfig::set($name, $value);
    }

    /** `$name[] = $value`. */
    public static function append(string $name, mixed $value): void
    {
        $ref = &RuntimeConfig::slot($name);
        $ref[] = $value;
    }

    /** `$name[$key] = $value` (one array level). */
    public static function setAt(string $name, mixed $key, mixed $value): void
    {
        $ref = &RuntimeConfig::slot($name);
        $ref[$key] = $value;
    }

    /** `$name[$k1][$k2]... = $value` for any depth. */
    public static function setPath(string $name, array $path, mixed $value): void
    {
        $ref = &RuntimeConfig::slot($name);
        foreach ($path as $key) {
            $ref = &$ref[$key];
        }
        $ref = $value;
    }

    /** `$name[$k1]...[] = $value`. */
    public static function appendPath(string $name, array $path, mixed $value): void
    {
        $ref = &RuntimeConfig::slot($name);
        foreach ($path as $key) {
            $ref = &$ref[$key];
        }
        $ref[] = $value;
    }

    /** `unset($name[$k1]...[$kn])`; a missing branch is a no-op, as for the legacy unset. */
    public static function unsetPath(string $name, array $path): void
    {
        if (!RuntimeConfig::exists($name)) {
            return;
        }
        $last = array_pop($path);
        $ref = &RuntimeConfig::slot($name);
        foreach ($path as $key) {
            if (!is_array($ref) || !array_key_exists($key, $ref)) {
                return;
            }
            $ref = &$ref[$key];
        }
        if (is_array($ref)) {
            unset($ref[$last]);
        }
    }

    /**
     * A reference to the runtime value (and to `$path` inside it): the replacement for `global $x;` (`$x = &ref('x')`),
     * `&$GLOBALS['x']` and by-reference arguments such as `shuffle($GLOBALS['x'])`.
     */
    public static function &ref(string $name, array $path = []): mixed
    {
        $ref = &RuntimeConfig::slot($name);
        foreach ($path as $key) {
            $ref = &$ref[$key];
        }
        return $ref;
    }

    /** The runtime value becomes a reference to the caller's variable (legacy `$GLOBALS[$name] = &$source`). */
    public static function bind(string $name, mixed &$source): void
    {
        RuntimeConfig::bind($name, $source);
    }

    /** `$name[$k1]... ??= $default` as an expression: sets the default when missing or null, returns the value. */
    public static function coalescePath(string $name, array $path, mixed $default): mixed
    {
        $ref = &RuntimeConfig::slot($name);
        foreach ($path as $key) {
            $ref = &$ref[$key];
        }
        return $ref ??= $default;
    }

    /** The name exists, even with a null value (legacy `array_key_exists($name, $GLOBALS)`). */
    public static function exists(string $name): bool
    {
        return RuntimeConfig::exists($name);
    }

    /** The value exists and is not null (legacy `isset($GLOBALS[$name])`). */
    public static function has(string $name): bool
    {
        return RuntimeConfig::get($name) !== null;
    }

    /** `unset($GLOBALS[$name])`. */
    public static function forget(string $name): void
    {
        RuntimeConfig::forget($name);
    }

    /**
     * Every runtime value by name, for legacy functions that take the whole settings map (formerly `$GLOBALS`).
     *
     * @return array<string, mixed>
     */
    public static function snapshot(): array
    {
        return RuntimeConfig::snapshot();
    }

    /** The legacy ENGINE_ROOT (set by service entries), or null. */
    public static function engineRoot(): ?string
    {
        $root = RuntimeConfig::get('ENGINE_ROOT');
        return is_string($root) && $root !== '' ? $root : null;
    }

    /** The validated request event of this request (legacy SYNTH_REQUEST_EVENT), or null outside a request. */
    public static function requestEvent(): mixed
    {
        return RuntimeConfig::get('SYNTH_REQUEST_EVENT');
    }

    /** The claimed protocol request this process owns (legacy SYNTH_PROTOCOL_REQUEST_CLAIMED), or null. */
    public static function claimedRequest(): mixed
    {
        return RuntimeConfig::get('SYNTH_PROTOCOL_REQUEST_CLAIMED');
    }

    /** The decoded game request of the legacy pipeline (legacy gameRequest), or null. */
    public static function gameRequest(): mixed
    {
        return RuntimeConfig::get('gameRequest');
    }

    // conf.sample.php, then optional config/config.inc.php (ConfigFile), then optional legacy conf.php in one
    // isolated scope, without writing runtime globals. Only upper-case configuration names are kept, and anything the
    // files print is discarded so it cannot corrupt a JSON answer.
    public static function readConfiguration(string $root): array
    {
        $root = rtrim($root, '/' . DIRECTORY_SEPARATOR);
        require_once __DIR__ . '/managers/ConfigManager/ConfigFile.php';
        $fileVars = \Synth\Managers\ConfigManager\ConfigFile::legacyVariables($root);
        $sample = $root . '/conf/conf.sample.php';
        $legacy = $root . '/conf/conf.php';
        ob_start();
        try {
            $config = (static function (string $__sample, array $__fileVars, string $__legacy): array {
                if (is_file($__sample)) require $__sample;
                foreach ($__fileVars as $__k => $__v) {
                    $$__k = $__v;
                }
                if (is_file($__legacy)) require $__legacy;
                unset($__sample, $__fileVars, $__legacy, $__k, $__v);
                return get_defined_vars();
            })($sample, $fileVars, $legacy);
        } finally {
            ob_end_clean();
        }
        return array_filter($config, static fn($name) => is_string($name) && preg_match('/^[A-Z0-9_]+$/', $name) === 1,
            ARRAY_FILTER_USE_KEY);
    }

    /**
     * The legacy runtime session (the one composition root behind lib/runtime_bootstrap.php): configuration into the
     * projection (RuntimeConfig, no globals), the shared database handle, then the requested settings loads.
     * $options as documented on synthRuntimeBootstrap().
     */
    public static function runtime(string $enginePath, array $options = []): void
    {
        $enginePath = rtrim($enginePath, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;
        RuntimeConfig::set('ENGINE_PATH', $enginePath);
        \Logger::bootstrapRequestId('rt');
        // rotate_logs (default true, false for web GET/HEAD): viewing a page never renames logs; an explicit option wins.
        if ($options['rotate_logs'] ?? !synthRuntimeIsReadOnlyWebRequest()) {
            \Logger::rotateKnownLogs($enginePath);
        }

        $config = self::readConfiguration($enginePath);
        synthRuntimeImportConfigVariables($config);
        $driver = RuntimeConfig::get('DBDRIVER');
        if (empty($driver)) {
            throw new \RuntimeException('DBDRIVER is not configured during runtime bootstrap.');
        }

        require_once $enginePath.'lib'.DIRECTORY_SEPARATOR."{$driver}.class.php";
        $db = RuntimeConfig::get('db');
        $needsDbConnection = !($db instanceof \sql);
        if (!$needsDbConnection) {
            try {
                $needsDbConnection = !$db->query('SELECT 1');
            } catch (\Throwable $e) {
                $needsDbConnection = true;
            }
        }
        if ($needsDbConnection && !empty($options['throw_db_connection_errors'])) {
            // Opt-in for setup entries: connect with only the SYNTH_DB_* values so an unreachable PostgreSQL throws
            // instead of the legacy constructor's plaintext exit.
            if ($driver !== 'postgresql') {
                throw new \RuntimeException('PostgreSQL is not configured.');
            }
            $settings = array_filter(RuntimeConfig::snapshot(),
                static fn($name): bool => is_string($name) && str_starts_with($name, 'SYNTH_DB_'), ARRAY_FILTER_USE_KEY);
            RuntimeConfig::set('db', new \sql($settings));
        } elseif ($needsDbConnection) {
            RuntimeConfig::set('db', new \sql());
        }
        $db = RuntimeConfig::get('db');
        if ($db instanceof \sql) {
            self::$current = new self($enginePath, $config, $db);
        }

        synthRuntimeApplyBootstrapOptions($enginePath, $options);
    }

    /** @param \Closure $legacy scoped legacy adapter call (see \Synth\Api\V2\Dispatcher::legacyScope) */
    public function dialogue(TurnOutput $output, \SYNTHClaimedRequest $owner, \Closure $legacy): DialogueManager
    {
        self::load();
        $saves = new SaveState(new SaveDao($this->db));
        // Shared connector normalization and API badge lookup; credentials stay inside the driver call.
        $connectors = new \Synth\Core\DbManager\Connectors\LLMConnector();
        $llm = new LlmWrapper([new OpenAiCompatibleDriver($output->assertActive(...),
            static fn(array $row): array => $legacy(fn() => $connectors->dialogueProviderConfig($row)))]);
        return new DialogueManager(new SessionManager($saves), new CharacterManager(new CharacterDao($this->db), $this->db, $llm),
            new ContextManager($saves, $this->db, $owner), new PromptManager(), $llm,
            new SpeechManager(new TtsWrapper(new ProfileSpeechDriver($this->db, $this->root, $this->speechConfig(), $owner, $legacy))),
            new UtteranceDao($this->db, $owner, UtteranceDao::DELIVERY_RECEIPTS), $output, new SongLibrary($this->db),
            new WorldKnowledgeManager($this->db, $this->config, new GeneralSettingsDao($this->db)), $legacy);
    }

    /** Speech receipts: only the claimed snapshot binding and the owned receipt write; no turn services. */
    public function sessions(): SessionManager
    {
        self::load();
        return new SessionManager(new SaveState(new SaveDao($this->db)));
    }

    public function receipts(\SYNTHClaimedRequest $owner): ReceiptManager
    {
        self::load();
        return new ReceiptManager(new SessionManager(new SaveState(new SaveDao($this->db))),
            new UtteranceDao($this->db, $owner, UtteranceDao::DELIVERY_RECEIPTS));
    }

    /** Private narrator requests: the same claimed owner, LLM driver family and legacy adapter scope. */
    public function privateNarrator(NarratorOutput $output, \SYNTHClaimedRequest $owner, \Closure $legacy): PrivateNarratorManager
    {
        self::load();
        $connectors = new \Synth\Core\DbManager\Connectors\LLMConnector();
        $event = $owner->event;
        return new PrivateNarratorManager(new PrivateNarratorDao($this->db, $owner),
            new LlmWrapper([new OpenAiCompatibleDriver($output->assertActive(...),
                static fn(array $row): array => $legacy(fn() => $connectors->dialogueProviderConfig($row)))]),
            new TtsWrapper(new NarratorSpeechDriver($this->db, $this->root, $this->speechConfig(), $legacy)),
            $output, fn(array $media): string => $legacy(fn() => $this->transcribe($media)),
            fn(): array => synth_protocol_original_context($this->db, $event) ?? [], $legacy);
    }

    // The configured STT connector reads its legacy settings; they are installed for this one call and restored.
    private function transcribe(array $media): string
    {
        require_once __DIR__.'/drivers/stt/Native/synth_stt_pipeline.php';
        $keys = ['STTFUNCTION', 'STT'];
        $previous = array_intersect_key(RuntimeConfig::snapshot(), array_flip($keys));
        try {
            foreach ($keys as $key) {
                RuntimeConfig::forget($key);
                if (array_key_exists($key, $this->config)) RuntimeConfig::set($key, $this->config[$key]);
            }
            synthLoadActiveSttConnectorIntoGlobals();
            return synth_protocol_transcribe_media($media);
        } finally {
            foreach ($keys as $key) {
                RuntimeConfig::forget($key);
                if (array_key_exists($key, $previous)) RuntimeConfig::set($key, $previous[$key]);
            }
        }
    }

    // Server-wide speech language and filter inputs only. A stored general setting overrides configuration, as
    // in the legacy runtime; a turn's audio filters always start empty.
    private function speechConfig(): array
    {
        $config = ['TTS_FFMPEG_FILTERS' => []];
        $language = (new GeneralSettingsDao($this->db))->value('LANG_LLM_XTTS');
        if ($language !== null) {
            $config['LANG_LLM_XTTS'] = synthSettingsNormalizeScalar($language, synthGetSchemaDefinition('LANG_LLM_XTTS'));
        } elseif (array_key_exists('LANG_LLM_XTTS', $this->config)) {
            $config['LANG_LLM_XTTS'] = $this->config['LANG_LLM_XTTS'];
        }
        return $config;
    }
}
