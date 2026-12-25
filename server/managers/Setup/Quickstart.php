<?php

/**
 * Quickstart setup backend: reads credential status (metadata only, never secrets),
 * probes local speech services, lists/tests models, plans prompt-size + local-performance
 * changes, and atomically applies all connector, profile, speech and setting choices.
 */
declare(strict_types=1);

namespace Synth\Managers\Setup;

use DomainException;
use InvalidArgumentException;
use RuntimeException;
use Synth\Bootstrap;
use Synth\Core\Contracts\ApiKeyRef;
use Synth\Core\DbManager\Connectors\ApiBadge as BadgeStore;
use Synth\Core\DbManager\Connectors\ITTConnector;
use Synth\Core\DbManager\Connectors\LLMConnector;
use Synth\Core\DbManager\Connectors\STTConnector;
use Synth\Core\DbManager\Connectors\TTSConnector;
use Synth\Core\DbManager\Dao\ApiBadgeDao;
use Synth\Core\DbManager\Dao\ConfigSettingDao;
use Synth\Core\DbManager\Dao\ProfileDao;
use Synth\Core\DbManager\Dao\WebSettingsDao;
use Synth\Core\DbManager\Database;
use Synth\Core\Entities\System\ApiBadge;
use Synth\Core\Entities\System\Npc;
use Synth\Core\Entities\System\Profile;
use Synth\Core\SharedApiKeyStore;
use Synth\Drivers\Llm\Drivers\JevDecisionsDriver;
use Synth\Managers\ConfigManager\ConfigManager;
use Synth\Managers\ConfigManager\WebSettings;
use Synth\Managers\MemoryManager\MiniMe\MiniMeClient;

final class Quickstart
{
    public const MINIME_URL = 'http://127.0.0.1:8092/';
    /** Form field prefix => the label a new key gets (the API Keys page's presets). */
    public const KEYS = ['openrouter' => 'OpenRouter', 'nanogpt' => 'Nano-GPT', 'deepgram' => 'Deepgram'];
    private const TTS_CHOICES = ['omnivoice', 'pockettts', 'chatterbox', 'xtts-fastapi', 'inworld'];
    private const TTS_RECOMMENDED = ['omnivoice', 'pockettts', 'chatterbox'];
    private const STT_CHOICES = ['parakeet', 'deepgram'];
    private const NAMES = ['omnivoice' => 'OmniVoice', 'pockettts' => 'PocketTTS', 'chatterbox' => 'Chatterbox', 'xtts-fastapi' => 'XTTS',
        'parakeet' => 'Parakeet', 'deepgram' => 'Deepgram', 'localwhisper' => 'Local Whisper', 'whisper' => 'Whisper', 'gemini' => 'Gemini',
        'azure' => 'Azure', 'inworld' => 'Inworld', 'cartesia' => 'Cartesia', 'none' => 'Disabled'];
    private const GENERAL_CONNECTORS = ['CORE_CONNECTOR_SMALL' => 'Small Tasks Model', 'CORE_CONNECTOR_DECISION' => 'Decision Model',
        'SENTIMENTS_CONNECTOR_ID' => 'Sentiments Model',
        'CORE_CONNECTOR_SUMMARY' => 'Event Summaries Model', 'CORE_CONNECTOR_MEDIUMTERM' => 'Recollections Model',
        'CORE_CONNECTOR_SCENECLASSIFIER' => 'Scene Mood Model', 'CORE_CONNECTOR_PROFILES' => 'Biography Model',
        'CORE_CONNECTOR_DIRECTOR' => 'Director Model',
        'CORE_CONNECTOR_WORLDKNOWLEDGE_CUSTOM' => 'Lore Lookup Model'];
    /** Global feature switches paused by local-model Quickstart unless Single Model Mode is on. */
    public const LOCAL_PAUSE_SETTINGS = ['SENTIMENTS_ENABLED' => 'Sentiments'];
    // "Use OpenRouter" fills these Global slots when they are empty (legacy save() path).
    private const OPENROUTER_SLOTS = [
        'small' => ['setting' => 'CORE_CONNECTOR_SMALL', 'name' => 'Small Tasks Model',
            'label' => 'Quickstart OpenRouter Small'],
        'two_step' => ['setting' => 'CORE_CONNECTOR_TWO_STEP', 'name' => 'Actions Backup',
            'label' => 'Quickstart OpenRouter Two-Step'],
        'vision' => ['setting' => 'GLOBAL_ITT_CONNECTOR_ID', 'name' => 'PipVision',
            'label' => 'Quickstart OpenRouter Vision'],
    ];
    // OpenRouter model ids drift; update them here (managers/Setup/README.md lists them).
    public const OPENROUTER_TWO_STEP_MODEL = 'google/gemini-2.5-flash-lite';
    public const OPENROUTER_VISION_MODEL = 'google/gemini-2.5-flash';
    private const OPENROUTER_CHAT_URL = 'https://openrouter.ai/api/v1/chat/completions';
    public const PROMPT_SIZES = ['recommended', 'reduced', 'simple'];
    public const PROMPT_SIZE_SETTING = 'QUICKSTART_PROMPT_SIZE';
    public const PENDING_SCOPE = 'internal';
    public const PENDING_KEY = 'quickstart.pending';

    /** Fixed provider endpoints (never supplied by the browser). */
    private const SERVICES = [
        'openrouter' => [
            'base' => 'https://openrouter.ai/api/v1',
            'driver' => 'openrouterjson',
            'service' => 'openrouter',
            'provider' => 'openrouter',
            'label' => 'OpenRouter',
        ],
        'ploofy' => [
            'base' => 'https://ploofy.ai/llm/v1',
            'driver' => 'openaijson',
            'service' => 'ploofy',
            'provider' => 'ploofy',
            'label' => 'Ploofy',
        ],
        'nanogpt' => [
            'base' => 'https://nano-gpt.com/api/v1',
            'alt_base' => 'https://api.nano-gpt.com/api/v1',
            'driver' => 'openaijson',
            'service' => 'nanogpt',
            'provider' => 'nano_gpt',
            'label' => 'Nano-GPT',
        ],
        'local' => [
            'base' => 'http://127.0.0.1:1234/v1',
            'driver' => 'openaijson',
            'service' => 'custom',
            'provider' => 'local',
            'label' => 'DwemerDistro LLM',
        ],
    ];

    /** Recommended multi-slot presets per cloud provider. */
    public const PRESETS = [
        'openrouter' => [
            'standard' => 'deepseek/deepseek-v4.1-flash',
            'powerful' => 'minimax/minimax-m3',
            'small' => 'google/gemma-4-31b-it',
            'large' => 'xiaomi/mimo-v2.6-pro',
            'vision' => 'google/gemma-4-31b-it',
            'visionLabel' => 'Gemma 4 31B',
            'decisions' => 'typesafe/jev-latest',
        ],
        'ploofy' => [
            'standard' => 'swift',
            'powerful' => 'sage',
            'director' => 'powerful',
            'small' => 'swift',
            'large' => 'novelist',
        ],
        'nanogpt' => [
            'standard' => 'deepseek/deepseek-v4.1-flash',
            'powerful' => 'minimax/minimax-m3',
            'small' => 'google/gemma-4-31b-it',
            'large' => 'xiaomi/mimo-v2.6-pro',
            'vision' => 'google/gemma-4-31b-it',
            'visionLabel' => 'Gemma 4 31B',
        ],
    ];

    /** Reply length of new Standard and Powerful connectors per prompt size. */
    private const MAX_TOKENS = ['recommended' => 500, 'reduced' => 400, 'simple' => 300];

    /** Context windows a local model may report, in thousands of tokens. Under 8K cannot hold the prompt. */
    private const CONTEXT_SIZES = ['under8k' => 0, '8k' => 8, '16k' => 16, '32k' => 32, '64k' => 64];

    // Global value per prompt size. Recommended is each key's default.
    private const PROMPT_PRESETS = [
        'CONTEXT_HISTORY' => ['recommended' => 50, 'reduced' => 20, 'simple' => 10],
        'COMPACT_NPC_CONTEXT_HISTORY' => ['recommended' => true, 'reduced' => true, 'simple' => true],
        'SHORT_TERM_MEMORY_IN_COMPACT_CHAT' => ['recommended' => true, 'reduced' => true, 'simple' => false],
        'WORLDKNOWLEDGE_AMOUNT' => ['recommended' => '1', 'reduced' => '1', 'simple' => '1'],
        'WORLDKNOWLEDGE_RESULT_LIMIT' => ['recommended' => 3, 'reduced' => 2, 'simple' => 1],
        // Small events NPCs do not remember, in conf_schema order. Reduced drops the noisiest kinds; Simple keeps only crimes,
        // fast travel, downed, mod events, lock picks, terminal hacks and cleared locations.
        'WORLD_EVENTS_IGNORED' => ['recommended' => [], 'reduced' => ['furniture_used', 'items_harvested', 'player_perk_gained',
            'player_magazine_read'],
            'simple' => ['furniture_used', 'item_picked_up', 'container_exchange', 'items_crafted', 'settlement_built', 'items_harvested',
                'player_perk_gained', 'player_illness', 'player_magazine_read', 'player_speech_challenge']],
        'PLAYER_CONSUME_HISTORY' => ['recommended' => true, 'reduced' => false, 'simple' => false],
    ];

    /** Local performance bundle applied when setting up a local model. */
    private const LOCAL_BUNDLE = [
        'BGL_ENABLED' => false,
        'BGL_AUTO_ENROLL' => false,
        'BGL_LIFE_ENABLED' => false,
        'SENTIMENTS_ENABLED' => false,
        'WORLDKNOWLEDGE_RUMOR_SCANNER' => false,
        'MIDDLE_TERM_MEMORY_MIN_MEMORIES' => 20,
        'RPG_COMMENTS_MAX_PER_10_MINUTES' => 2,
    ];

    /** Local bundle keys skipped when Single Model Mode is on (the model queue handles contention). */
    private const LOCAL_SINGLE_MODEL_KEEP = [
        'BGL_ENABLED', 'BGL_AUTO_ENROLL', 'BGL_LIFE_ENABLED',
        'SENTIMENTS_ENABLED', 'WORLDKNOWLEDGE_RUMOR_SCANNER',
    ];

    /** Groups a user keeps or replaces together in the conflict review. */
    private const GROUPS = [
        'lore' => ['World Knowledge', ['WORLDKNOWLEDGE_AMOUNT', 'WORLDKNOWLEDGE_RESULT_LIMIT']],
        'history' => ['Recent events', ['CONTEXT_HISTORY']],
        'compact' => ['Short-Term Memory (Compact)', ['COMPACT_NPC_CONTEXT_HISTORY', 'SHORT_TERM_MEMORY_IN_COMPACT_CHAT']],
        'events' => ['Small gameplay events', ['WORLD_EVENTS_IGNORED', 'PLAYER_CONSUME_HISTORY']],
        'sections' => ['Scene details', ['PROMPT_CONTEXT_OPTIONS']],
        'bgl' => ['Background Life', ['BGL_ENABLED', 'BGL_AUTO_ENROLL', 'BGL_LIFE_ENABLED']],
        'sentiments' => ['Sentiments', ['SENTIMENTS_ENABLED']],
        'rumors' => ['Rumors', ['WORLDKNOWLEDGE_RUMOR_SCANNER']],
        'recollections' => ['Recollections wait for more memories', ['MIDDLE_TERM_MEMORY_MIN_MEMORIES']],
        'chatter' => ['Fewer unprompted NPC remarks', ['RPG_COMMENTS_MAX_PER_10_MINUTES']],
    ];

    // PROMPT_CONTEXT_OPTIONS toggles each size switches off. Recommended switches them all on; other toggles never change.
    private const PROMPT_SECTIONS_OFF = [
        'recommended' => [],
        'reduced' => ['enabled_sections' => ['group_descriptions', 'points_of_interest'],
            'enabled_character_subsections' => ['skills', 'rpg_skills', 'quest_topics'],
            'enabled_appearance_subsections' => ['target_equipment', 'inventory'],
            'enabled_nearby_actor_subsections' => ['equipment_descriptions', 'custom_state']],
        'simple' => ['enabled_sections' => ['knowledge', 'group_descriptions', 'points_of_interest', 'nearby_items'],
            'enabled_character_subsections' => ['skills', 'rpg_skills', 'quest_topics', 'storyline_starring'],
            'enabled_appearance_subsections' => ['target_equipment', 'inventory', 'equipment'],
            'enabled_general_subsections' => ['active_quests'],
            'enabled_nearby_actor_subsections' => ['equipment_descriptions', 'custom_state', 'appearance', 'equipment', 'basic_summary']],
    ];

    private const PROMPT_LABELS = [
        'CONTEXT_HISTORY' => 'Context history',
        'COMPACT_NPC_CONTEXT_HISTORY' => 'Compact NPC history',
        'SHORT_TERM_MEMORY_IN_COMPACT_CHAT' => 'Memory summary in compact history',
        'WORLDKNOWLEDGE_AMOUNT' => 'World Knowledge topics',
        'WORLDKNOWLEDGE_RESULT_LIMIT' => 'World Knowledge articles',
        'PROMPT_CONTEXT_OPTIONS' => 'Prompt sections',
        'WORLD_EVENTS_IGNORED' => 'Small events NPCs do not remember',
        'PLAYER_CONSUME_HISTORY' => 'Companions notice chems and food',
        'BGL_ENABLED' => 'Background Life',
        'BGL_AUTO_ENROLL' => 'Background Life: Automatic Roster',
        'BGL_LIFE_ENABLED' => 'Background Life: Inner Life',
        'SENTIMENTS_ENABLED' => 'Sentiments',
        'WORLDKNOWLEDGE_RUMOR_SCANNER' => 'Rumor scanner',
        'MIDDLE_TERM_MEMORY_MIN_MEMORIES' => 'Memories before a Recollection',
        'RPG_COMMENTS_MAX_PER_10_MINUTES' => 'Unprompted lines per 10 minutes',
    ];

    /** Fixed loopback base for LM Studio model/context discovery. Overridable only in unit tests. */
    private static string $localBase = 'http://127.0.0.1:1234';

    /** Optional HTTP client seam for unit tests: fn(string $url, string $secret, ?array $payload, int $timeout): array{status:int, body:string}. */
    private static $httpClient = null;

    public function __construct(private readonly string $root)
    {
        foreach (['drivers/llm/Native/model_dynmodel.php', 'lib/settings.php', 'drivers/llm/Native/llm_randomizer.php',
            'managers/TtsStudio/Native/quickstart_service_choices.php', 'lib/core/local_llm_setup.php'] as $file) {
            require_once $root . '/' . $file;
        }
    }

    /** Test seam: replace the local LM Studio loopback base URL (pass null to restore default). */
    public static function setLocalBaseForTests(?string $base): void
    {
        self::$localBase = $base ?? 'http://127.0.0.1:1234';
    }

    /** Test seam: inject a mock HTTP client for speech health probes, model lists and dialogue tests. */
    public static function setHttpClientForTests(?callable $client): void
    {
        self::$httpClient = $client;
    }

    /**
     * Whether first-run Quickstart is marked pending (stored as scope='internal', config_key='quickstart.pending').
     * Fail-soft: returns false if the database is unavailable so pre-DB installs never error.
     */
    public static function isPending(?object $db = null): bool
    {
        try {
            $dao = $db !== null
                ? ConfigSettingDao::using(\Synth\Core\Doctrine\EntityManagerFactory::forSharedSession($db))
                : ConfigSettingDao::shared();
            $raw = $dao->value(self::PENDING_SCOPE, self::PENDING_KEY);
            return strtolower(trim((string) ($raw ?? ''))) === 'true';
        } catch (\Throwable) {
            return false;
        }
    }

    /** Records whether first-run Quickstart is pending without touching any schema migration or managed general setting. */
    public static function setPending(bool $pending, ?object $db = null): void
    {
        $dao = $db !== null
            ? ConfigSettingDao::using(\Synth\Core\Doctrine\EntityManagerFactory::forSharedSession($db))
            : ConfigSettingDao::shared();
        $dao->upsert(self::PENDING_SCOPE, self::PENDING_KEY, $pending ? 'true' : 'false', 'First-run Quickstart pending flag.');
    }

    /**
     * Unified 3-step Quickstart action dispatcher (CHIM 4 parity).
     * Actions: skip, speech, status, plan, models, test, apply.
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     * @throws InvalidArgumentException (400)
     * @throws DomainException (409/422/428/503)
     */
    public function run(array $body): array
    {
        $action = is_string($body['action'] ?? null) ? $body['action'] : '';
        if ($action === 'skip') {
            self::setPending(false);
            return ['ok' => true];
        }
        if ($action === 'speech') {
            return ['ok' => true] + $this->probeSpeechServices();
        }
        $provider = $body['provider'] ?? '';
        if (!is_string($provider) || !isset(self::SERVICES[$provider])) {
            throw new InvalidArgumentException('Choose a provider.');
        }
        $router = $provider === 'openrouter';
        $local = $provider === 'local';
        $spec = self::SERVICES[$provider];
        $driver = $spec['driver'];

        $secret = $body['secret'] ?? '';
        if (!is_string($secret) || ($secret !== '' && ($local || preg_match('/\A[\x21-\x7E]{1,4096}\z/', $secret) !== 1))) {
            throw new InvalidArgumentException('Check the API key for spaces or line breaks.');
        }
        if (array_key_exists('single_model', $body) && !is_bool($body['single_model'])) {
            throw new InvalidArgumentException('Choose whether to use Single Model Mode.');
        }
        if ($action === 'plan') {
            $single = array_key_exists('single_model', $body)
                ? (bool) $body['single_model']
                : synthGetGeneralSettingBool('SINGLE_MODEL_MODE', false);
            return ['ok' => true] + self::unifiedPlan(self::promptSize($body['size'] ?? 'recommended'), $local, $single)[0];
        }

        $label = 'Quickstart ' . $provider;
        [$base, $source, $keyRef] = $local
            ? [self::$localBase . '/v1', 'local', null]
            : $this->resolveProviderKeySource($provider, $spec, $label, true);
        $url = $base . '/chat/completions';

        // Other providers can optionally borrow OpenRouter for slots they leave empty.
        $routerSpec = self::SERVICES['openrouter'];
        $routerUrl = $routerSpec['base'] . '/chat/completions';
        [$routerBase, $routerSource, $routerKeyRef] = ($router || !in_array($action, ['status', 'apply'], true))
            ? [$routerSpec['base'], null, null]
            : $this->resolveProviderKeySource('openrouter', $routerSpec, 'Quickstart openrouter', false);
        $routerSecret = $body['routerSecret'] ?? '';
        if (!is_string($routerSecret) || ($routerSecret !== '' && ($router || preg_match('/\A[\x21-\x7E]{1,4096}\z/', $routerSecret) !== 1))) {
            throw new InvalidArgumentException('Check the OpenRouter key for spaces or line breaks.');
        }
        if ($action === 'status') {
            return ['ok' => true, 'source' => $source, 'router' => $routerSource];
        }

        if (($body['source'] ?? $source) !== $source || ($source !== 'missing' && $secret !== '')
            || ($body['routerSource'] ?? $routerSource) !== $routerSource || ($routerSource !== 'missing' && $routerSecret !== '')) {
            throw new DomainException('The available key changed. Reload Quickstart before continuing.', 409);
        }
        if ($source === 'missing' && $secret === '') {
            throw new InvalidArgumentException('Add a key in DwemerDistro or enter one here.');
        }

        $resolveSecret = function () use ($local, $secret, $keyRef, $url, $spec): string {
            if ($local) {
                return '';
            }
            if ($secret !== '') {
                return $secret;
            }
            if ($keyRef === null) {
                return '';
            }
            $ref = ApiKeyRef::parse($keyRef);
            if ($ref === null) {
                return '';
            }
            return (new ApiBadgeDao(Bootstrap::db()))->secretForEndpoint($ref, $url, $spec['label']);
        };

        $rawModel = is_string($body['model'] ?? null) ? trim($body['model']) : '';
        $preset = ($router || $rawModel === '') ? (self::PRESETS[$provider] ?? []) : [];
        $model = $preset['standard'] ?? $rawModel;
        $endpoint = $local ? self::$localBase . '/v1' : $base;

        if ($action === 'models') {
            $reply = self::requestJson($endpoint . '/models', $resolveSecret());
            $models = [];
            foreach ($reply['data'] ?? [] as $row) {
                if (is_array($row) && is_string($row['id'] ?? null)
                    && preg_match('/\A[^\x00-\x20\x7f]{1,200}\z/', $row['id']) === 1) {
                    $models[] = $row['id'];
                }
            }
            $models = array_slice(array_values(array_unique($models)), 0, 1500);
            return ['ok' => true, 'models' => $models] + ($local ? ['loaded' => self::loadedContexts()] : []);
        }

        if (!is_string($model) || preg_match('/\A[^\x00-\x20\x7f]{1,200}\z/', $model) !== 1) {
            throw new InvalidArgumentException('Enter a model ID without spaces.');
        }
        if (self::isDecisionOnlyModel($model)) {
            throw new InvalidArgumentException('Choose a chat model. Decision models cannot generate dialogue.');
        }

        if ($action === 'test') {
            $apiKey = $resolveSecret();
            $sample = [
                'model' => $model,
                'max_tokens' => 120,
                'stream' => false,
                'messages' => [[
                    'role' => 'user',
                    'content' => 'Greet a traveler. Return only a JSON object with one short string field called "message".',
                ]],
            ];
            $reply = self::requestJson($endpoint . '/chat/completions', $apiKey, $sample);
            $content = trim((string) ($reply['choices'][0]['message']['content'] ?? ''));
            if (preg_match('/\A```(?:json)?\s*(.*?)\s*```\z/is', $content, $matches) === 1) {
                $content = $matches[1];
            }
            $answer = json_decode($content, true);
            if (!is_array($answer) || !is_string($answer['message'] ?? null) || trim($answer['message']) === '') {
                throw new InvalidArgumentException('The model answered without the requested JSON dialogue. Try another model.');
            }
            if (!$local) {
                return ['ok' => true];
            }
            // LM Studio documents json_schema rather than json_object. Probe with SYNTH's dialogue schema.
            $schema = self::dialogueProbeSchema();
            $strictPayload = $sample;
            $strictPayload['max_tokens'] = 300;
            $strictPayload['response_format'] = ['type' => 'json_schema', 'json_schema' => $schema];
            try {
                $strictReply = self::requestJson($endpoint . '/chat/completions', '', $strictPayload);
                $strictRaw = trim((string) ($strictReply['choices'][0]['message']['content'] ?? ''));
                $strict = json_decode($strictRaw, true);
            } catch (\Throwable) {
                $strict = null;
            }
            $required = $schema['schema']['required'];
            $passed = is_array($strict)
                && array_diff($required, array_keys($strict)) === []
                && is_string($strict['message'] ?? null)
                && trim($strict['message']) !== '';
            return ['ok' => true, 'strict_json' => $passed];
        }

        if ($action !== 'apply') {
            throw new InvalidArgumentException('Unknown setup step.');
        }

        return $this->applyUnified(
            $body,
            $provider,
            $spec,
            $label,
            $router,
            $local,
            $secret,
            $source,
            $keyRef,
            $driver,
            $url,
            $model,
            $preset,
            $routerSource,
            $routerKeyRef,
            $routerSecret,
            $routerUrl
        );
    }

    /**
     * Applies all Quickstart choices in one atomic database transaction.
     *
     * @param array<string, mixed> $body
     * @param array<string, string> $spec
     * @param array<string, string> $preset
     * @return array<string, mixed>
     */
    private function applyUnified(
        array $body,
        string $provider,
        array $spec,
        string $label,
        bool $router,
        bool $local,
        string $secret,
        string $source,
        ?string $keyRef,
        string $driver,
        string $url,
        string $model,
        array $preset,
        ?string $routerSource,
        ?string $routerKeyRef,
        string $routerSecret,
        string $routerUrl
    ): array {
        $size = self::promptSize($body['size'] ?? 'recommended');
        if ($local) {
            $window = self::CONTEXT_SIZES[(string) ($body['context'] ?? '')] ?? null;
            if ($window === null) {
                throw new InvalidArgumentException('Choose the context window your model is loaded with.');
            }
            if ($window < 8) {
                throw new InvalidArgumentException('Reload the model with at least 8K context in LM Studio.');
            }
            if (($window === 8 && $size !== 'simple') || ($window === 16 && $size === 'recommended')) {
                throw new InvalidArgumentException('This prompt size does not fit your model\'s context window. Choose a smaller one.');
            }
        }

        $keep = $body['keep'] ?? [];
        if (!is_array($keep) || !array_is_list($keep) || array_filter($keep, 'is_string') !== $keep
            || array_diff($keep, array_keys(self::GROUPS)) !== []) {
            throw new InvalidArgumentException('Choose Keep or Use preset for each setting group.');
        }

        $strictJson = $local && ($body['strict_json'] ?? false) === true ? 1 : 0;
        $routerUse = !$router && ($body['routerUse'] ?? false) === true;
        if ($routerUse && $routerSource === 'missing' && $routerSecret === '') {
            throw new InvalidArgumentException('Enter an OpenRouter key or clear "Use OpenRouter As Backup".');
        }
        $singleModel = array_key_exists('single_model', $body)
            ? (bool) $body['single_model']
            : synthGetGeneralSettingBool('SINGLE_MODEL_MODE', false);
        $speechEnabled = ($body['speech'] ?? false) === true;

        // Probe PocketTTS loopback port before entering the DB transaction (never do HTTP while holding DB locks).
        $speechProbe = $speechEnabled ? $this->probeSpeechServices() : ['tts' => false, 'stt' => false, 'tts_url' => 'http://127.0.0.1:8086'];

        $db = Bootstrap::db();
        $runInTx = static function (callable $work): array {
            $connection = Database::getEntityManager()->getConnection();
            $driver = $connection->getDriver();
            if ($driver instanceof \Synth\Core\Doctrine\SharedSessionDriver) {
                $session = $driver->session();
                if (method_exists($session, 'withManagementTransaction')) {
                    return $session->withManagementTransaction(static fn (): array => $work());
                }
                $control = new \Synth\Core\DbManager\Dao\SessionControlDao($session);
                if (!$control->queryBegin()) {
                    throw new RuntimeException('Could not begin Quickstart transaction.');
                }
                try {
                    $result = $work();
                    if (!$control->queryCommit()) {
                        throw new RuntimeException('Could not commit Quickstart transaction.');
                    }
                    return $result;
                } catch (\Throwable $error) {
                    $control->queryRollback();
                    throw $error;
                }
            }
            return $connection->transactional(static fn (): array => $work());
        };

        return $runInTx(function () use (
            $db, $body, $provider, $spec, $label, $router, $local, $secret, $source, $keyRef,
            $driver, $url, $model, $preset, $size, $keep, $strictJson, $singleModel,
            $routerUse, $routerSource, $routerKeyRef, $routerSecret, $routerUrl, $speechEnabled, $speechProbe
        ): array {
            $connection = Database::getEntityManager()->getConnection();
            $profileDao = ProfileDao::current($db);
            $profiles = $profileDao->lockDefaultIds();
            if ($profiles === []) {
                throw new DomainException('No default NPC or narrator profile exists. Configure a default profile first.', 409);
            }

            // 1. Validate revision & apply Single Model Mode + prompt size + local performance settings atomically.
            $applied = self::applyUnifiedSettings($size, $local, $keep, $body['revision'] ?? null, $singleModel);

            // 2. Create local badge(s) only when source === 'missing'. Global connectors store null (provider default).
            $createLocalBadge = static function (string $baseLabel, string $apiKey) use ($db, $connection): string {
                $existing = $connection->fetchFirstColumn(
                    'SELECT label FROM core_api_badge WHERE label = ? OR label LIKE ?',
                    [$baseLabel, $baseLabel . ' %']
                );
                $taken = array_fill_keys(array_map('strval', $existing), true);
                $name = $baseLabel;
                for ($suffix = 2; isset($taken[$name]); ++$suffix) {
                    $name = $baseLabel . ' ' . $suffix;
                }
                $ref = (new ApiBadgeDao($db))->create(ApiKeyRef::LOCAL, $name, $apiKey);
                if ($ref === null) {
                    throw new RuntimeException('Could not save the local API key.');
                }
                return $ref->toString();
            };

            $connectorKeyRef = null;
            if (!$local) {
                if ($secret !== '') {
                    $connectorKeyRef = $createLocalBadge($label, $secret);
                } elseif ($source === 'saved') {
                    $connectorKeyRef = $keyRef;
                }
                // For $source === 'distro', leave $connectorKeyRef = null so SYNTH uses the provider's global default.
            }

            // 3. Create / reuse LLM connectors.
            $tokens = self::MAX_TOKENS[$size];
            $savedUrl = $local ? 'http://127.0.0.1:1234/v1/chat/completions' : $url;
            $standardId = $this->upsertLlmConnector(
                $savedUrl,
                $driver,
                $spec['provider'],
                $spec['service'],
                $model,
                $connectorKeyRef,
                $tokens,
                $strictJson,
                $local
            );
            $powerfulModel = $preset['powerful'] ?? $model;
            $powerfulId = $powerfulModel !== $model
                ? $this->upsertLlmConnector($savedUrl, $driver, $spec['provider'], $spec['service'], $powerfulModel, $connectorKeyRef, $tokens, 0, $local)
                : $standardId;
            $smallModel = $preset['small'] ?? $model;
            $smallId = $smallModel !== $model
                ? $this->upsertLlmConnector($savedUrl, $driver, $spec['provider'], $spec['service'], $smallModel, $connectorKeyRef, 500, 0, $local)
                : $standardId;
            $largeModel = $preset['large'] ?? $model;
            $largeId = $largeModel !== $model
                ? $this->upsertLlmConnector($savedUrl, $driver, $spec['provider'], $spec['service'], $largeModel, $connectorKeyRef, 500, 0, $local)
                : $standardId;

            // 4. Route default NPC & Narrator profile slots.
            $profileDao->routeConnectors($profiles, ['llm_primary_id', 'llm_quaternary_id', 'llm_formatter_id'], $standardId);
            $profileDao->routeConnectors($profiles, ['llm_secondary_id'], $smallId);
            $profileDao->routeConnectors($profiles, ['llm_tertiary_id'], $powerfulId);
            $profileDao->routeConnectors($profiles, ['diary_connector_id'], $largeId);

            // 5. Route global background LLM slots.
            $directorId = ($preset['director'] ?? 'standard') === 'powerful' ? $powerfulId : $standardId;
            self::setGeneralSettingStrict('CORE_CONNECTOR_DIRECTOR', (string) $directorId);
            self::setGeneralSettingStrict('CORE_CONNECTOR_SMALL', (string) $smallId);
            self::setGeneralSettingStrict('CORE_CONNECTOR_LARGE', (string) $largeId);
            self::setGeneralSettingStrict('CORE_CONNECTOR_SUMMARY', (string) $largeId);
            self::setGeneralSettingStrict('CORE_CONNECTOR_MEDIUMTERM', (string) $largeId);
            self::setGeneralSettingStrict('CORE_CONNECTOR_PROFILES', (string) $largeId);
            self::setGeneralSettingStrict('CORE_CONNECTOR_SCENECLASSIFIER', (string) $smallId);
            self::setGeneralSettingStrict('CORE_CONNECTOR_PLAYER', (string) $smallId);
            self::setGeneralSettingStrict('CORE_CONNECTOR_TWO_STEP', (string) $smallId);

            // 6. Decisions, reply backup and PipVision (borrowing OpenRouter for empty slots if opted in).
            $hasDedicatedDecisions = $router && isset($preset['decisions']);
            $hasVision = isset($preset['vision']);
            $hasOwnBackup = $smallModel !== $model;
            $gaps = array_values(array_keys(array_filter([
                'decisions' => !$hasDedicatedDecisions,
                'vision' => !$hasVision,
                'backup' => !$hasOwnBackup,
            ])));
            $borrow = $gaps !== [] && $routerUse;
            $routerConnectorKeyRef = null;
            if ($borrow) {
                if ($routerSecret !== '') {
                    $routerConnectorKeyRef = $createLocalBadge('Quickstart openrouter', $routerSecret);
                } elseif ($routerSource === 'saved') {
                    $routerConnectorKeyRef = $routerKeyRef;
                }
            }

            $openrouterPreset = self::PRESETS['openrouter'];
            // Reply backup connector.
            if ($hasOwnBackup) {
                self::setGeneralSettingStrict('CORE_CONNECTOR_CHAT_BACKUP', (string) $smallId);
            } elseif ($borrow) {
                $backupId = $this->upsertLlmConnector(
                    $routerUrl,
                    'openrouterjson',
                    'openrouter',
                    'openrouter',
                    $openrouterPreset['small'],
                    $routerConnectorKeyRef,
                    500,
                    0,
                    false
                );
                self::setGeneralSettingStrict('CORE_CONNECTOR_CHAT_BACKUP', (string) $backupId);
            } else {
                self::setGeneralSettingStrict('CORE_CONNECTOR_CHAT_BACKUP', '0');
            }

            // Dedicated Decision connector (Jev on OpenRouter).
            if ($hasDedicatedDecisions) {
                $decisionId = $this->upsertLlmConnector(
                    $routerUrl,
                    'openrouterjson',
                    'openrouter',
                    'openrouter',
                    $openrouterPreset['decisions'],
                    $connectorKeyRef,
                    256,
                    0,
                    false
                );
                self::setGeneralSettingStrict('CORE_CONNECTOR_DECISION', (string) $decisionId);
            } elseif ($borrow) {
                $decisionId = $this->upsertLlmConnector(
                    $routerUrl,
                    'openrouterjson',
                    'openrouter',
                    'openrouter',
                    $openrouterPreset['decisions'],
                    $routerConnectorKeyRef,
                    256,
                    0,
                    false
                );
                self::setGeneralSettingStrict('CORE_CONNECTOR_DECISION', (string) $decisionId);
            } else {
                self::setGeneralSettingStrict('CORE_CONNECTOR_DECISION', '0');
            }
            self::setGeneralSettingStrict('DECISIONS_ENABLED', 'true');

            // PipVision (core_itt_connector).
            [$visionPreset, $visionUrl, $visionKeyRef] = ($hasVision || !$borrow)
                ? [$preset, $savedUrl, $connectorKeyRef]
                : [$openrouterPreset, $routerUrl, $routerConnectorKeyRef];
            if (isset($visionPreset['vision'])) {
                $visionDriver = $visionUrl === $routerUrl ? 'openrouter' : 'openai';
                if ($visionDriver === 'openai' && $visionKeyRef === null && $hasVision && $source === 'distro' && $keyRef !== null) {
                    $visionKeyRef = $keyRef;
                }
                $visionId = $this->upsertIttConnector(
                    $visionDriver,
                    $visionUrl,
                    (string) $visionPreset['vision'],
                    (string) ($visionPreset['visionLabel'] ?? $visionPreset['vision']),
                    $visionKeyRef
                );
                self::setGeneralSettingStrict('GLOBAL_ITT_CONNECTOR_ID', (string) $visionId);
            } else {
                self::setGeneralSettingStrict('GLOBAL_ITT_CONNECTOR_ID', '0');
            }

            // 7. Recommended Speech Services (PocketTTS + Parakeet).
            if ($speechEnabled) {
                $tts = new TTSConnector();
                $ttsUrl = is_string($speechProbe['tts_url'] ?? null) ? $speechProbe['tts_url'] : 'http://127.0.0.1:8086';
                if ($this->applyRecommendedTts($tts, $ttsUrl) <= 0) {
                    throw new DomainException('Could not configure PocketTTS. Check TTS Connectors or uncheck Recommended Speech Services.', 409);
                }
                $stt = new STTConnector();
                $sttRow = $this->existingStt($stt, 'parakeet');
                $sttId = (int) ($sttRow['id'] ?? 0) ?: $this->createStt($stt, 'parakeet');
                if ($sttId <= 0) {
                    throw new DomainException('Could not configure Parakeet. Check STT Connectors or uncheck Recommended Speech Services.', 409);
                }
                self::setGeneralSettingStrict('GLOBAL_STT_CONNECTOR_ID', (string) $sttId);
            }

            // 8. Clear first-run pending flag.
            self::setPending(false, $db);

            return [
                'ok' => true,
                'model' => $model,
                'decisions' => true,
                'dedicated_decisions' => $hasDedicatedDecisions || $borrow,
                'openrouter' => $borrow ? $gaps : [],
                'off' => $borrow ? [] : array_values(array_diff($gaps, ['decisions'])),
                'speech' => $speechEnabled,
                'models' => [
                    'standard' => $model,
                    'powerful' => $powerfulModel,
                    'small' => $smallModel,
                    'large' => $largeModel,
                ],
            ] + $applied;
        });
    }

    /**
     * Resolves a cloud provider's 3-state key source: 'distro', 'saved', or 'missing'.
     * Metadata-only (never exposes secrets). In strict mode, refuses when multiple DwemerDistro keys match.
     *
     * @param array<string, string> $spec
     * @return array{0: string, 1: string, 2: ?string} [baseUrl, source, keyRefString]
     */
    private function resolveProviderKeySource(string $provider, array $spec, string $label, bool $strict): array
    {
        $db = Bootstrap::db();
        $dao = new ApiBadgeDao($db);
        $bases = [$spec['base']];
        if (isset($spec['alt_base'])) {
            $bases[] = $spec['alt_base'];
        }

        // 1. Check DwemerDistro global store (by provider + exact origin).
        if (ApiBadgeDao::unavailableReason() === null) {
            foreach ($bases as $candidateBase) {
                $origin = SharedApiKeyStore::originOfUrl($candidateBase);
                if ($origin === null) {
                    continue;
                }
                $matches = array_values(array_filter(
                    $dao->globalKeysForOrigin($spec['provider'], $origin),
                    static fn (\Synth\Core\Entities\System\ApiBadge $badge): bool => $badge->hasKey()
                ));
                if (count($matches) === 1) {
                    return [$candidateBase, 'distro', $matches[0]->ref()->toString()];
                }
                if (count($matches) > 1) {
                    // Prefer an exact label match if unique; otherwise refuse ambiguity on strict lookup.
                    $exact = array_values(array_filter(
                        $matches,
                        static fn (\Synth\Core\Entities\System\ApiBadge $badge): bool => strtolower($badge->label()) === strtolower($spec['label'])
                    ));
                    if (count($exact) === 1) {
                        return [$candidateBase, 'distro', $exact[0]->ref()->toString()];
                    }
                    if ($strict) {
                        throw new DomainException('Choose a single active key for this provider in DwemerDistro.', 409);
                    }
                    return [$candidateBase, 'distro', $matches[0]->ref()->toString()];
                }
            }
        }

        // 2. Check SYNTH-only local keys (core_api_badge): linked to a matching connector, or Quickstart-owned label.
        $connection = Database::getEntityManager()->getConnection();
        $urls = array_map(static fn (string $b): string => $b . '/chat/completions', $bases);
        $linked = $connection->fetchAllAssociative(
            "SELECT DISTINCT b.id, b.label, c.url
             FROM core_api_badge b
             JOIN core_llm_connector c ON c.local_api_key_id = b.id
             WHERE c.driver = ? AND c.url = ANY(CAST(? AS text[])) AND btrim(b.api_key) <> ''
             ORDER BY b.id ASC",
            [$spec['driver'], '{' . implode(',', $urls) . '}']
        );
        if ($linked !== []) {
            $chosen = null;
            foreach ($linked as $row) {
                if ((string) $row['label'] === $label) {
                    $chosen = $row;
                    break;
                }
            }
            if ($chosen === null) {
                $numbered = array_values(array_filter(
                    $linked,
                    static fn (array $row): bool => preg_match('/\A' . preg_quote($label, '/') . ' [0-9]+\z/', (string) $row['label']) === 1
                ));
                if (count($numbered) === 1) {
                    $chosen = $numbered[0];
                } elseif (count($linked) === 1) {
                    $chosen = $linked[0];
                }
            }
            if ($chosen !== null) {
                $chosenBase = preg_replace('~/chat/completions\z~', '', (string) $chosen['url']) ?: $spec['base'];
                return [$chosenBase, 'saved', ApiKeyRef::local((int) $chosen['id'])->toString()];
            }
        }

        // Also match an unlinked Quickstart-created local badge (or unique local badge named after the provider).
        $localBadges = $connection->fetchAllAssociative(
            "SELECT id, label FROM core_api_badge
             WHERE btrim(api_key) <> '' AND (label = ? OR label LIKE ? OR lower(label) = ?)
             ORDER BY id ASC",
            [$label, $label . ' %', strtolower($spec['label'])]
        );
        if (count($localBadges) === 1) {
            return [$spec['base'], 'saved', ApiKeyRef::local((int) $localBadges[0]['id'])->toString()];
        }
        foreach ($localBadges as $row) {
            if ((string) $row['label'] === $label) {
                return [$spec['base'], 'saved', ApiKeyRef::local((int) $row['id'])->toString()];
            }
        }

        return [$spec['base'], 'missing', null];
    }

    /**
     * Probes local PocketTTS and Parakeet /health endpoints (loopback only, 2s timeout).
     *
     * @return array{tts: bool, stt: bool, tts_url: string}
     */
    private function probeSpeechServices(): array
    {
        $ttsCandidates = [];
        try {
            $ttsRow = synthResolvePreferredTtsConnectorRow('pockettts');
            $configuredUrl = is_array($ttsRow) ? trim((string) ($ttsRow['url'] ?? '')) : '';
            if ($configuredUrl !== '' && self::isLoopbackHttpUrl($configuredUrl)) {
                $ttsCandidates[] = rtrim($configuredUrl, '/');
            }
        } catch (\Throwable) {
            // Fall through to fixed loopback defaults.
        }
        foreach (['http://127.0.0.1:8086', 'http://127.0.0.1:8024'] as $defaultTts) {
            if (!in_array($defaultTts, $ttsCandidates, true)) {
                $ttsCandidates[] = $defaultTts;
            }
        }

        $ttsOnline = false;
        $ttsUrl = $ttsCandidates[0] ?? 'http://127.0.0.1:8086';
        foreach ($ttsCandidates as $candidate) {
            if (self::probeLoopbackHealth($candidate . '/health')) {
                $ttsOnline = true;
                $ttsUrl = $candidate;
                break;
            }
        }

        $sttCandidates = [];
        try {
            $sttRow = $this->existingStt(new STTConnector(), 'parakeet');
            $configuredStt = is_array($sttRow) ? trim((string) ($sttRow['url'] ?? '')) : '';
            if ($configuredStt !== '' && self::isLoopbackHttpUrl($configuredStt)) {
                $parts = parse_url($configuredStt);
                if (is_array($parts) && isset($parts['scheme'], $parts['host'])) {
                    $sttOrigin = strtolower($parts['scheme']) . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
                    $sttCandidates[] = $sttOrigin;
                }
            }
        } catch (\Throwable) {
            // Fall through to fixed default.
        }
        if (!in_array('http://127.0.0.1:8022', $sttCandidates, true)) {
            $sttCandidates[] = 'http://127.0.0.1:8022';
        }

        $sttOnline = false;
        foreach ($sttCandidates as $candidate) {
            if (self::probeLoopbackHealth($candidate . '/health')) {
                $sttOnline = true;
                break;
            }
        }

        return ['tts' => $ttsOnline, 'stt' => $sttOnline, 'tts_url' => $ttsUrl];
    }

    private static function isLoopbackHttpUrl(string $url): bool
    {
        $parts = @parse_url($url);
        if (!is_array($parts)) {
            return false;
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));
        return $scheme === 'http' && in_array($host, ['127.0.0.1', 'localhost', '::1'], true)
            && !isset($parts['user'], $parts['pass']);
    }

    private static function probeLoopbackHealth(string $url): bool
    {
        try {
            $resp = self::httpRequest($url, '', null, 2);
            if ($resp['status'] !== 200) {
                return false;
            }
            $decoded = json_decode($resp['body'], true);
            if (!is_array($decoded)) {
                return true;
            }
            if (array_key_exists('status', $decoded)) {
                return in_array(strtolower((string) $decoded['status']), ['ok', 'healthy', 'ready'], true);
            }
            return ($decoded['ok'] ?? true) !== false;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Reads the context window & reasoning capability of each model loaded in LM Studio, keyed by model ID.
     *
     * @return array<string, array{context: int, max: ?int, reasoning: bool}>
     */
    private static function loadedContexts(): array
    {
        foreach (['/api/v1/models', '/api/v0/models'] as $path) {
            try {
                $reply = self::requestJson(self::$localBase . $path, '');
            } catch (\Throwable) {
                continue;
            }
            $loaded = [];
            foreach (array_slice($reply['models'] ?? $reply['data'] ?? [], 0, 200) as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $reasoning = $row['capabilities']['reasoning'] ?? false;
                $info = [
                    'max' => is_int($row['max_context_length'] ?? null) ? $row['max_context_length'] : null,
                    'reasoning' => $reasoning === true || (is_array($reasoning) && ($reasoning['default'] ?? 'on') !== 'off'),
                ];
                $instances = $row['loaded_instances'] ?? (($row['state'] ?? '') === 'loaded'
                    ? [['id' => $row['id'] ?? null, 'config' => ['context_length' => $row['loaded_context_length'] ?? null]]] : []);
                foreach (is_array($instances) ? $instances : [] as $instance) {
                    if (!is_array($instance)) {
                        continue;
                    }
                    $context = $instance['config']['context_length'] ?? null;
                    foreach ([$row['key'] ?? null, $instance['id'] ?? null] as $id) {
                        if (is_int($context) && is_string($id) && preg_match('/\A[^\x00-\x20\x7f]{1,200}\z/', $id) === 1) {
                            $loaded[$id] = ['context' => $context] + $info;
                        }
                    }
                }
            }
            return $loaded;
        }
        return [];
    }

    /** Decision-only models cannot produce chat dialogue. */
    private static function isDecisionOnlyModel(string $model): bool
    {
        return preg_match('/\A(?:typesafe\/jev-[a-z0-9.-]+|~typesafe\/jev-latest)\z/i', $model) === 1;
    }

    /** Dialogue schema sent to local servers to probe strict json_schema support. */
    private static function dialogueProbeSchema(): array
    {
        return [
            'name' => 'dialogue_response',
            'strict' => true,
            'schema' => [
                'type' => 'object',
                'properties' => [
                    'message' => ['type' => 'string'],
                    'mood' => ['type' => 'string'],
                ],
                'required' => ['message', 'mood'],
                'additionalProperties' => false,
            ],
        ];
    }

    /**
     * Bounded HTTP JSON request. Never follows redirects or echoes raw provider/transport errors.
     *
     * @param array<string, mixed>|null $payload
     * @return array<string, mixed>
     */
    private static function requestJson(string $url, string $secret, ?array $payload = null, int $timeout = 25): array
    {
        $resp = self::httpRequest($url, $secret, $payload, $timeout);
        if ($resp['status'] !== 200) {
            throw new InvalidArgumentException('No usable response. Check the service, key and model ID.');
        }
        $decoded = json_decode($resp['body'], true);
        if (!is_array($decoded)) {
            throw new InvalidArgumentException('No usable response. Check the service, key and model ID.');
        }
        return $decoded;
    }

    /**
     * Low-level bounded HTTP helper (or test seam).
     *
     * @param array<string, mixed>|null $payload
     * @return array{status: int, body: string}
     */
    private static function httpRequest(string $url, string $secret, ?array $payload, int $timeout): array
    {
        if (self::$httpClient !== null) {
            $result = (self::$httpClient)($url, $secret, $payload, $timeout);
            return [
                'status' => (int) ($result['status'] ?? 0),
                'body' => (string) ($result['body'] ?? ''),
            ];
        }
        $handle = curl_init($url);
        if ($handle === false) {
            throw new InvalidArgumentException('No usable response. Check the service, key and model ID.');
        }
        $data = '';
        $headers = ['Content-Type: application/json'];
        if ($secret !== '') {
            $headers[] = 'Authorization: Bearer ' . $secret;
        }
        curl_setopt_array($handle, [
            CURLOPT_CONNECTTIMEOUT => min(4, $timeout),
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_WRITEFUNCTION => static function ($ch, string $bytes) use (&$data): int {
                if (strlen($data) + strlen($bytes) > 4194304) {
                    return 0;
                }
                $data .= $bytes;
                return strlen($bytes);
            },
        ]);
        if ($payload !== null) {
            curl_setopt($handle, CURLOPT_POST, true);
            curl_setopt($handle, CURLOPT_POSTFIELDS, json_encode($payload, JSON_THROW_ON_ERROR));
        }
        $ok = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
        curl_close($handle);
        if ($ok === false) {
            throw new InvalidArgumentException('No usable response. Check the service, key and model ID.');
        }
        return ['status' => $status, 'body' => $data];
    }

    /**
     * Reuses a matching LLM connector (same url, driver, model and key binding) or creates a clean one.
     */
    private function upsertLlmConnector(
        string $url,
        string $driver,
        string $provider,
        string $service,
        string $model,
        ?string $keyRef,
        int $maxTokens,
        int $jsonSchema,
        bool $local
    ): int {
        $llm = new LLMConnector();
        foreach ($llm->readAll() as $row) {
            if (!is_array($row)) {
                continue;
            }
            $rowKey = $row['api_key_id'] ?? null;
            $rowKeyNorm = is_string($rowKey) && $rowKey !== '' ? $rowKey : null;
            if ((string) ($row['url'] ?? '') === $url
                && (string) ($row['driver'] ?? '') === $driver
                && (string) ($row['model'] ?? '') === $model
                && $rowKeyNorm === $keyRef) {
                if ($local) {
                    $meta = json_decode((string) ($row['metadata'] ?? '{}'), true);
                    $meta = is_array($meta) ? $meta : [];
                    $meta['lmstudio_compat'] = true;
                    $meta['quickstart_managed'] = true;
                    $llm->update((int) $row['id'], [
                        'json_schema' => $jsonSchema,
                        'metadata' => json_encode($meta, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                    ]);
                }
                return (int) $row['id'];
            }
        }
        $metadata = ['disable_streaming' => false];
        if ($local) {
            $metadata['lmstudio_compat'] = true;
            $metadata['quickstart_managed'] = true;
            $metadata['quickstart_server_type'] = 'lm_studio';
            $metadata['quickstart_scope'] = 'all';
            $metadata['quickstart_timeout'] = 45;
        }
        $created = (int) $llm->create([
            'label' => $model,
            'driver' => $driver,
            'url' => $url,
            'model' => $model,
            'provider' => $provider,
            'service' => $service,
            'api_key_id' => $keyRef,
            'max_tokens' => $maxTokens,
            'enforce_json' => $local ? 1 : 0,
            'json_schema' => $jsonSchema,
            'prefill_json' => 0,
            'reasoning_model' => 0,
            'temperature' => 0.7,
            'metadata' => json_encode($metadata, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ]);
        if ($created <= 0) {
            throw new RuntimeException('Could not save the LLM connector for ' . $model . '.');
        }
        return $created;
    }

    /** Reuses a matching ITT (PipVision) connector or creates one. */
    private function upsertIttConnector(string $driver, string $url, string $model, string $label, ?string $keyRef): int
    {
        $itt = new ITTConnector();
        foreach ($itt->readAll() as $row) {
            if (!is_array($row)) {
                continue;
            }
            $rowKey = $row['api_key_id'] ?? null;
            $rowKeyNorm = is_string($rowKey) && $rowKey !== '' ? $rowKey : null;
            $meta = $itt->decodeMetadata($row['metadata'] ?? []);
            if ((string) ($row['driver'] ?? '') === $driver
                && (string) ($row['url'] ?? '') === $url
                && (string) ($meta['model'] ?? '') === $model
                && $rowKeyNorm === $keyRef) {
                return (int) $row['id'];
            }
        }
        $created = $itt->create([
            'label' => $label,
            'driver' => $driver,
            'url' => $url,
            'api_key_id' => $keyRef,
            'metadata' => ['model' => $model],
        ]);
        if ($created <= 0) {
            throw new RuntimeException('Could not save the PipVision connector.');
        }
        return $created;
    }

    /** Configures PocketTTS on the detected loopback URL (default :8086) and routes default profiles & player voice. */
    private function applyRecommendedTts(TTSConnector $connector, string $preferredUrl): int
    {
        $previousId = (int) (synthResolvePreferredTtsConnectorRow()['id'] ?? 0);
        $row = synthResolvePreferredTtsConnectorRow('pockettts');
        if (!$row) {
            $createdId = $connector->create([
                'driver' => 'pockettts',
                'label' => 'Default PocketTTS',
                'metadata' => json_encode($connector->applyForcedMetadataDefaults('pockettts', []), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'api_key_id' => null,
                'url' => $preferredUrl,
                'voice_field' => $connector->getVoiceFieldForDriver('pockettts'),
            ]);
            $row = $createdId > 0 ? $connector->getById($createdId) : null;
        }
        $selectedId = (int) ($row['id'] ?? 0);
        if ($selectedId <= 0) {
            return 0;
        }
        Profile::applyQuickstartTts($previousId, $selectedId);
        try {
            $player = new \Synth\Core\DbManager\Settings\Player();
            $current = (int) ($player->get('tts_connector_id') ?? 0);
            if ($current <= 0 || $current === $previousId || $current === $selectedId) {
                $player->set('tts_connector_id', (string) $selectedId);
            }
        } catch (\Throwable) {
            // The player row may not exist before the first game session.
        }
        return $selectedId;
    }

    private static function setGeneralSettingStrict(string $key, string $value): void
    {
        if (!synthSetGeneralSetting($key, $value, synthGetSchemaDescription($key))) {
            throw new RuntimeException('Could not save ' . $key . '.');
        }
    }

    /**
     * Unified plan covering Prompt Size and (for local) Local Performance Bundle, grouped by GROUPS.
     *
     * @return array{0: array<string, mixed>, 1: array<string, array<string, mixed>>, 2: string, 3: array<string, mixed>}
     */
    private static function unifiedPlan(string $size, bool $local, bool $single): array
    {
        $allKeys = array_values(array_unique([
            ...array_keys(self::PROMPT_PRESETS),
            'PROMPT_CONTEXT_OPTIONS',
            ...array_keys(self::LOCAL_BUNDLE),
            self::PROMPT_SIZE_SETTING,
            'SINGLE_MODEL_MODE',
        ]));
        $items = [];
        foreach ($allKeys as $key) {
            $items[$key] = WebSettings::item($key);
        }

        // Compute target values for the active selection.
        $targets = [];
        foreach (self::PROMPT_PRESETS as $key => $values) {
            $targets[$key] = $values[$size];
        }
        $targets['PROMPT_CONTEXT_OPTIONS'] = self::sectionsOff(self::PROMPT_SECTIONS_OFF[$size], true);
        if ($local) {
            foreach (self::LOCAL_BUNDLE as $key => $value) {
                if ($single && in_array($key, self::LOCAL_SINGLE_MODEL_KEEP, true)) {
                    continue;
                }
                $targets[$key] = $value;
            }
        }

        $rawOptions = $items['PROMPT_CONTEXT_OPTIONS']['source'] === 'global'
            ? (string) $items['PROMPT_CONTEXT_OPTIONS']['value']
            : '';
        $currentOff = self::sectionsOff(\synthNormalizePromptContextOptions($rawOptions));

        $effectiveText = static function (string $key) use ($items, $currentOff): string {
            if ($key === 'PROMPT_CONTEXT_OPTIONS') {
                return $currentOff;
            }
            $default = self::PROMPT_PRESETS[$key]['recommended'] ?? ($items[$key]['default'] ?? null);
            $val = $items[$key]['source'] === 'global' ? $items[$key]['value'] : $default;
            return \synthSettingsStringifyValue($val);
        };

        $isPresetValue = static function (string $key, string $val) use ($items): bool {
            if ($key === 'PROMPT_CONTEXT_OPTIONS') {
                foreach (self::PROMPT_SIZES as $name) {
                    if ($val === self::sectionsOff(self::PROMPT_SECTIONS_OFF[$name], true)) {
                        return true;
                    }
                }
                return false;
            }
            if (isset(self::PROMPT_PRESETS[$key])) {
                foreach (self::PROMPT_SIZES as $name) {
                    if ($val === \synthSettingsStringifyValue(self::PROMPT_PRESETS[$key][$name])) {
                        return true;
                    }
                }
                return false;
            }
            $default = \synthSettingsStringifyValue($items[$key]['default'] ?? null);
            $localTarget = array_key_exists($key, self::LOCAL_BUNDLE)
                ? \synthSettingsStringifyValue(self::LOCAL_BUNDLE[$key])
                : null;
            return $val === $default || ($localTarget !== null && $val === $localTarget);
        };

        $displayValue = static function (string $key, string $val): mixed {
            if ($key === 'PROMPT_CONTEXT_OPTIONS') {
                return $val === '' ? 'all on' : count(explode(',', $val)) . ' hidden';
            }
            if ($val === 'true') {
                return true;
            }
            if ($val === 'false') {
                return false;
            }
            if (is_numeric($val) && !str_contains($val, '.')) {
                return (int) $val;
            }
            return $val;
        };

        // Determine current matching prompt size across the prompt preset keys.
        $matches = array_fill_keys(self::PROMPT_SIZES, true);
        foreach ([...array_keys(self::PROMPT_PRESETS), 'PROMPT_CONTEXT_OPTIONS'] as $key) {
            $cur = $effectiveText($key);
            foreach (self::PROMPT_SIZES as $name) {
                $want = $key === 'PROMPT_CONTEXT_OPTIONS'
                    ? self::sectionsOff(self::PROMPT_SECTIONS_OFF[$name], true)
                    : \synthSettingsStringifyValue(self::PROMPT_PRESETS[$key][$name]);
                if ($cur !== $want) {
                    $matches[$name] = false;
                }
            }
        }
        $currentSize = array_search(true, $matches, true) ?: 'custom';

        // Build grouped conflicts (user-customized Global values that differ from default, target, and any preset).
        $conflicts = [];
        foreach (self::GROUPS as $group => [$groupLabel, $keys]) {
            $changes = [];
            foreach (array_intersect($keys, array_keys($targets)) as $key) {
                $cur = $effectiveText($key);
                $want = $key === 'PROMPT_CONTEXT_OPTIONS'
                    ? (string) $targets[$key]
                    : \synthSettingsStringifyValue($targets[$key]);
                if ($items[$key]['source'] === 'global' && $cur !== $want && !$isPresetValue($key, $cur)) {
                    $changes[] = [
                        'key' => $key,
                        'label' => self::PROMPT_LABELS[$key] ?? $key,
                        'yours' => $displayValue($key, $cur),
                        'preset' => $displayValue($key, $want),
                    ];
                }
            }
            if ($changes !== []) {
                $conflicts[] = ['group' => $group, 'label' => $groupLabel, 'changes' => $changes];
            }
        }

        $targetKeys = array_keys($targets);
        $plan = [
            'size' => $size,
            'current' => $currentSize,
            'recorded' => $items[self::PROMPT_SIZE_SETTING]['source'] === 'global'
                ? $items[self::PROMPT_SIZE_SETTING]['value']
                : null,
            'conflicts' => $conflicts,
            'overrides' => [
                'profiles' => Profile::countSettingOverrides($targetKeys),
                'npcs' => Npc::countSettingOverrides($targetKeys),
            ],
            'revision' => hash('sha256', serialize(array_map(static fn (array $item): string => $item['revision'], $items))),
        ];

        return [$plan, $items, $rawOptions, $targets];
    }

    /**
     * Writes SINGLE_MODEL_MODE, prompt size preset and (when local) local performance settings inside an open transaction.
     *
     * @param list<string> $keep
     * @return array{size: string, single_model: bool, prompt_size: string, kept: list<string>, paused: list<string>}
     */
    private static function applyUnifiedSettings(string $size, bool $local, array $keep, mixed $revision, bool $single): array
    {
        [$plan, $items, $rawOptions, $targets] = self::unifiedPlan($size, $local, $single);
        if (!is_string($revision) || !hash_equals($plan['revision'], $revision)) {
            throw new DomainException('Settings changed since Quickstart opened. Check the choices and save again.', 409);
        }

        // Lock and verify every target row against the revision read above (without starting a nested transaction).
        $ownedGroups = array_column($plan['conflicts'], 'group');
        $valuesToWrite = [];
        $kept = [];
        $paused = [];
        $customPrompt = false;

        if (($items['SINGLE_MODEL_MODE']['value'] ?? false) !== $single
            || ($items['SINGLE_MODEL_MODE']['source'] !== 'global' && $single)) {
            $valuesToWrite['SINGLE_MODEL_MODE'] = $single;
        }

        $managedIds = \synthGetManagedGeneralSettingIds();
        foreach (self::GROUPS as $group => [$groupLabel, $keys]) {
            $groupKeys = array_values(array_intersect($keys, array_keys($targets)));
            if ($groupKeys === []) {
                continue;
            }
            if (in_array($group, $keep, true) && in_array($group, $ownedGroups, true)) {
                $kept[] = $groupLabel;
                $customPrompt = $customPrompt || array_intersect($groupKeys, array_keys(self::LOCAL_BUNDLE)) === [];
                continue;
            }
            $isLocalGroup = array_intersect($groupKeys, array_keys(self::LOCAL_BUNDLE)) !== [];
            foreach ($groupKeys as $key) {
                if ($key === 'PROMPT_CONTEXT_OPTIONS') {
                    $curOff = self::sectionsOff(\synthNormalizePromptContextOptions($rawOptions));
                    if ($curOff !== $targets[$key]) {
                        $valuesToWrite[$key] = self::promptOptionsFor($rawOptions, $size);
                    }
                    continue;
                }
                $targetVal = $targets[$key];
                $defaultVal = self::PROMPT_PRESETS[$key]['recommended'] ?? ($items[$key]['default'] ?? null);
                $curVal = $items[$key]['source'] === 'global' ? $items[$key]['value'] : $defaultVal;
                if (\synthSettingsStringifyValue($curVal) === \synthSettingsStringifyValue($targetVal)) {
                    continue;
                }
                if (\synthSettingsStringifyValue($targetVal) === \synthSettingsStringifyValue($defaultVal)
                    && !in_array($key, $managedIds, true)) {
                    $valuesToWrite[$key] = ['clear' => true];
                } else {
                    $valuesToWrite[$key] = $targetVal;
                }
            }
            if ($isLocalGroup) {
                $paused[] = $groupLabel;
            }
        }

        $record = $customPrompt ? 'custom' : $size;
        if ($items[self::PROMPT_SIZE_SETTING]['source'] !== 'global'
            || $items[self::PROMPT_SIZE_SETTING]['value'] !== $record) {
            $valuesToWrite[self::PROMPT_SIZE_SETTING] = $record;
        }

        if ($valuesToWrite !== []) {
            $lockKeys = array_keys($valuesToWrite);
            sort($lockKeys, SORT_STRING);
            $missing = [];
            foreach ($lockKeys as $key) {
                $locked = WebSettings::item($key, true);
                if (!hash_equals($items[$key]['revision'], $locked['revision'])) {
                    throw new DomainException('Settings changed since Quickstart opened. Check the choices and save again.', 409);
                }
                if ($locked['missing']) {
                    $missing[] = $key;
                }
            }
            WebSettingsDao::current()->reserve($missing);
            $config = ConfigManager::shared();
            foreach ($valuesToWrite as $key => $value) {
                if ($value === ['clear' => true]) {
                    if (!$config->delete('general', $key)) {
                        throw new RuntimeException('Could not clear ' . $key . '.');
                    }
                } else {
                    try {
                        $config->setEditable($key, $value);
                    } catch (InvalidArgumentException $error) {
                        throw new DomainException($error->getMessage(), 422, $error);
                    }
                }
            }
        }

        return [
            'size' => $size,
            'single_model' => $single,
            'prompt_size' => $record,
            'kept' => $kept,
            'paused' => $paused,
        ];
    }

    /**
     * What the legacy page read returns: whether each key is saved (never the key), the TTS and STT choices, Player2,
     * the other connectors and the local model setup (without its key).
     * @return array<string, mixed>
     */
    public function state(): array
    {
        $stt = new STTConnector();
        $tts = new TTSConnector();
        $sttId = synthGetGeneralSettingInt('GLOBAL_STT_CONNECTOR_ID', 0);
        $sttRow = $sttId > 0 ? $stt->getById($sttId) : null;
        $sttDriver = $stt->normalizeDriverValue(is_array($sttRow) ? ($sttRow['driver'] ?? '') : (Bootstrap::config('STTFUNCTION') ?? ''));
        $ttsRow = synthResolvePreferredTtsConnectorRow();
        $ttsDriver = self::ttsDriver($tts, $ttsRow['driver'] ?? (Bootstrap::config('TTSFUNCTION') ?? ''));
        $ttsOptions = $tts->getDriverOptions();
        $sttOptions = $stt->getDriverOptions();
        $ttsValues = synth_quickstart_service_choices(array_merge(self::TTS_CHOICES, array_intersect(['none'], $ttsOptions)), $ttsDriver, $ttsOptions);
        $sttValues = synth_quickstart_service_choices(array_merge(self::STT_CHOICES, array_intersect(['none'], $sttOptions)), $sttDriver, $sttOptions);
        $general = [];
        foreach (self::GENERAL_CONNECTORS as $setting => $name) {
            $id = synthGetGeneralSettingInt($setting, 0);
            $label = $id > 0 ? trim((string) (\Synth\Core\Entities\System\LlmConnector::labelById($id) ?? '')) : '';
            if ($label !== '') {
                $general[] = ['name' => $name, 'label' => $label];
            }
        }
        $local = synthLocalLlmCurrentSetup();
        unset($local['api_key']);
        $store = new BadgeStore();
        // A sealed shared key occupies the preset but cannot supply a secret. Repair it in API Keys.
        $keys = $unavailable = [];
        foreach (self::KEYS as $slug => $label) {
            $row = $store->getByLabel(strtolower($label));
            $keys[$slug] = $row && ($slug === 'deepgram'
                ? STTConnector::deepgramKey([]) !== ''
                : trim(BadgeStore::keyForConnector([], $label)) !== '');
            $unavailable[$slug] = !empty($row) && !$keys[$slug];
        }

        return [
            'keys' => $keys,
            'unavailable_keys' => $unavailable,
            'key_store_message' => ApiBadge::storeUnavailableMessage(),
            'tts' => ['value' => in_array($ttsDriver, $ttsValues, true) ? $ttsDriver : '', 'choices' => self::choices($ttsValues, self::TTS_RECOMMENDED)],
            'stt' => ['value' => in_array($sttDriver, $sttValues, true) ? $sttDriver : '', 'choices' => self::choices($sttValues, self::STT_CHOICES)],
            'player2_force_all_llm' => (bool) \LLMRandomizer::isPlayer2ForceEnabled(),
            'single_model' => synthGetGeneralSettingBool('SINGLE_MODEL_MODE', false),
            'general_connectors' => $general,
            'openrouter_slots' => $this->openRouterPlan(),
            'local_llm' => ['setup' => $local, 'catalog' => synthLocalLlmServerCatalog()],
        ];
    }

    /**
     * Legacy Save and Continue path.
     * @return array{openrouter?: array<string, string>}
     * @throws InvalidArgumentException
     * @throws RuntimeException
     */
    public function save(array $body): array
    {
        $store = new BadgeStore();
        $keys = [];
        foreach (self::KEYS as $slug => $label) {
            $key = $body[$slug . '_api_key'] ?? '';
            $key = is_string($key) ? trim($key) : null;
            if ($key === null || strlen($key) > 4096 || preg_match('//u', $key) !== 1 || preg_match('/[\x00-\x1F\x7F]/', $key) === 1) {
                throw new InvalidArgumentException($label . ' API key must be one line of text without control characters.');
            }
            if ($key !== '') {
                if ($store->getByLabel(strtolower($label))) {
                    throw new InvalidArgumentException($label . ' already has a shared entry. Manage it in API Keys and reload Quickstart.');
                }
                $keys[$slug] = $key;
            }
        }
        $sttDriver = $ttsDriver = null;
        if (array_key_exists('stt', $body)) {
            $stt = new STTConnector();
            $sttDriver = is_string($body['stt']) ? $stt->normalizeDriverValue($body['stt']) : '';
            if ($sttDriver === '' || !in_array($sttDriver, array_map([$stt, 'normalizeDriverValue'], $stt->getDriverOptions()), true)) {
                throw new InvalidArgumentException('The selected STT service is not supported.');
            }
            $target = $this->existingStt($stt, $sttDriver);
            if ($sttDriver === 'deepgram') {
                $bound = isset($target['api_key_id']) || isset($target['local_api_key_id']);
                $canAdd = !$bound && isset($keys['deepgram']);
                if (STTConnector::deepgramEndpoint($target) === null || (!$canAdd && STTConnector::deepgramKey($target) === '')) {
                    throw new InvalidArgumentException($bound || !empty($target['url'])
                        ? 'Check the saved Deepgram connector and key in STT before switching.'
                        : 'Add a Deepgram key before switching speech recognition.');
                }
            }
        }
        if (array_key_exists('single_model', $body) && !is_bool($body['single_model'])) {
            throw new InvalidArgumentException('Single Model Mode must be on or off.');
        }
        $useRouter = $body['use_openrouter'] ?? false;
        if (!is_bool($useRouter)) {
            throw new InvalidArgumentException('Use OpenRouter must be on or off.');
        }
        $routerRef = $routerPlan = null;
        if ($useRouter) {
            $saved = isset($keys['openrouter']) ? [] : $store->getByLabel('openrouter');
            $routerRef = $saved && trim(BadgeStore::keyForConnector([], self::KEYS['openrouter'])) !== ''
                ? BadgeStore::normalizeId($saved['id'] ?? null) : null;
            if (!isset($keys['openrouter']) && $routerRef === null) {
                throw new InvalidArgumentException('Add an OpenRouter key before using OpenRouter for empty slots.');
            }
            $routerPlan = $this->openRouterPlan();
        }
        if (array_key_exists('tts', $body)) {
            $tts = new TTSConnector();
            $ttsDriver = is_string($body['tts']) ? $tts->normalizeDriverValue($body['tts']) : '';
            if ($ttsDriver === '' || !in_array($ttsDriver, $tts->getDriverOptions(), true)) {
                throw new InvalidArgumentException('The selected TTS service is not supported.');
            }
        }

        foreach ($keys as $slug => $key) {
            $created = $store->create(['store' => 'shared', 'label' => self::KEYS[$slug], 'api_key' => $key]);
            if ($created === '') {
                $message = ApiBadge::storeUnavailableMessage();
                throw new RuntimeException($message !== '' ? $message : 'Could not save the ' . self::KEYS[$slug] . ' API key.');
            }
            if ($slug === 'openrouter') {
                $routerRef = BadgeStore::normalizeId($created);
            }
        }
        if (isset($body['single_model']) && !synthSetGeneralSetting('SINGLE_MODEL_MODE',
            $body['single_model'] ? 'true' : 'false', synthGetSchemaDescription('SINGLE_MODEL_MODE'))) {
            throw new RuntimeException('Could not save Single Model Mode.');
        }
        if (is_bool($body['player2_force_all_llm'] ?? null)) {
            \LLMRandomizer::setPlayer2ForceEnabled($body['player2_force_all_llm']);
        }
        if ($ttsDriver !== null && $this->applyTts($tts, $ttsDriver) <= 0) {
            throw new RuntimeException('Could not save the selected TTS connector.');
        }
        if ($sttDriver !== null) {
            $sttId = (int) ($target['id'] ?? 0) ?: $this->createStt($stt, $sttDriver);
            if ($sttId <= 0) {
                throw new RuntimeException('Could not save the selected STT connector.');
            }
            if (!synthSetGeneralSetting('GLOBAL_STT_CONNECTOR_ID', $sttId, synthGetSchemaDescription('GLOBAL_STT_CONNECTOR_ID'))) {
                throw new RuntimeException('Could not select the STT connector.');
            }
        }
        if ($routerPlan === null) {
            return [];
        }
        if ($routerRef === null) {
            throw new RuntimeException('Could not read the saved OpenRouter key.');
        }
        $outcome = [];
        foreach ($routerPlan as $item) {
            $outcome[$item['slot']] = $item['state'] === 'empty' ? 'filled' : $item['state'];
            if ($item['state'] !== 'empty') {
                continue;
            }
            $spec = self::OPENROUTER_SLOTS[$item['slot']];
            $id = $this->openRouterConnector($item['slot'], $routerRef);
            if ($id <= 0) {
                throw new RuntimeException('Could not save the OpenRouter ' . $spec['name'] . ' connector.');
            }
            if (!synthSetGeneralSetting($spec['setting'], $id, synthGetSchemaDescription($spec['setting']))) {
                throw new RuntimeException('Could not select the OpenRouter ' . $spec['name'] . ' connector.');
            }
        }

        return ['openrouter' => $outcome];
    }

    /** @return list<array{slot: string, name: string, state: string, label: string}> */
    private function openRouterPlan(): array
    {
        $itt = new ITTConnector();
        $plan = [];
        foreach (self::OPENROUTER_SLOTS as $slot => $spec) {
            $id = synthGetGeneralSettingInt($spec['setting'], 0);
            $label = '';
            if ($id > 0) {
                $row = $slot === 'vision' ? $itt->getById($id) : (new LLMConnector())->getById($id);
                $label = trim((string) (is_array($row) ? ($row['label'] ?? '') : '')) ?: '#' . $id;
            }
            $state = match (true) {
                $id > 0 => 'kept',
                $slot === 'vision' && !in_array('openrouter', $itt->getDriverOptions(), true) => 'off',
                default => 'empty',
            };
            $plan[] = ['slot' => $slot, 'name' => $spec['name'], 'state' => $state, 'label' => $label];
        }

        return $plan;
    }

    private function openRouterConnector(string $slot, string $ref): int
    {
        $label = self::OPENROUTER_SLOTS[$slot]['label'];
        if ($slot === 'vision') {
            $itt = new ITTConnector();
            $ids = [];
            foreach ($itt->readAll() as $row) {
                if (($row['label'] ?? '') === $label && ($row['driver'] ?? '') === 'openrouter' && ($row['api_key_id'] ?? null) === $ref
                    && ($itt->decodeMetadata($row['metadata'] ?? [])['model'] ?? '') === self::OPENROUTER_VISION_MODEL) {
                    $ids[] = (int) $row['id'];
                }
            }

            return $ids !== [] ? min($ids) : $itt->create(['driver' => 'openrouter', 'label' => $label, 'url' => self::OPENROUTER_CHAT_URL,
                'api_key_id' => $ref, 'metadata' => ['model' => self::OPENROUTER_VISION_MODEL]]);
        }
        $model = self::OPENROUTER_TWO_STEP_MODEL;
        $url = self::OPENROUTER_CHAT_URL;
        $llm = new LLMConnector();
        $ids = [];
        foreach ($llm->readAll() as $row) {
            if (is_array($row) && ($row['label'] ?? '') === $label && ($row['driver'] ?? '') === 'openrouterjson'
                && ($row['model'] ?? '') === $model && ($row['url'] ?? '') === $url
                && \Synth\Managers\DecisionManager\DecisionRoute::supportsChat($row) && ($row['api_key_id'] ?? null) === $ref) {
                $ids[] = (int) $row['id'];
            }
        }

        return $ids !== [] ? min($ids) : (int) $llm->create(['driver' => 'openrouterjson', 'label' => $label, 'metadata' => '{}',
            'url' => $url, 'model' => $model, 'provider' => 'openrouter', 'service' => 'openrouter', 'max_tokens' => 750, 'api_key_id' => $ref]);
    }

    /**
     * What applying a prompt size would do. Writes nothing.
     * @return array<string, mixed>
     */
    public function plan(mixed $size): array
    {
        return self::promptPlan(self::promptSize($size))[0];
    }

    /**
     * Applies a prompt size as Global values through WebSettings::patchMany, all in one transaction.
     * @return array{size: string, prompt_size: string, kept: list<string>, changed: list<string>}
     */
    public function applyPromptSize(mixed $size, mixed $revision, mixed $keep): array
    {
        $size = self::promptSize($size);
        $managed = [...array_keys(self::PROMPT_PRESETS), 'PROMPT_CONTEXT_OPTIONS'];
        if (!is_array($keep) || !array_is_list($keep) || array_filter($keep, 'is_string') !== $keep || array_diff($keep, $managed) !== []) {
            throw new InvalidArgumentException('Choose Keep my value or Use preset for each conflict.');
        }
        [$plan, $items, $raw] = self::promptPlan($size);
        if (!is_string($revision) || !hash_equals($plan['revision'], $revision)) {
            throw new DomainException('Settings changed since Quickstart opened. Check the choices and apply again.', 409);
        }
        $own = array_column($plan['conflicts'], 'key');
        $values = $expected = $kept = [];
        foreach ($plan['changes'] as $key) {
            if (in_array($key, $own, true) && in_array($key, $keep, true)) {
                $kept[] = $key;
                continue;
            }
            if ($key === 'PROMPT_CONTEXT_OPTIONS') {
                $value = self::promptOptionsFor($raw, $size);
            } else {
                $target = self::PROMPT_PRESETS[$key][$size];
                $value = $target === self::PROMPT_PRESETS[$key]['recommended'] && !in_array($key, \synthGetManagedGeneralSettingIds(), true)
                    ? ['clear' => true] : $target;
            }
            $values[$key] = $value;
            $expected[$key] = $items[$key]['revision'];
        }
        $record = $kept !== [] ? 'custom' : $size;
        if ($items[self::PROMPT_SIZE_SETTING]['source'] !== 'global' || $items[self::PROMPT_SIZE_SETTING]['value'] !== $record) {
            $values[self::PROMPT_SIZE_SETTING] = $record;
            $expected[self::PROMPT_SIZE_SETTING] = $items[self::PROMPT_SIZE_SETTING]['revision'];
        }
        WebSettings::patchMany($values, $expected, true);

        return ['size' => $size, 'prompt_size' => $record, 'kept' => $kept,
            'changed' => array_values(array_diff(array_keys($values), [self::PROMPT_SIZE_SETTING]))];
    }

    private static function promptSize(mixed $size): string
    {
        if (!is_string($size) || !in_array($size, self::PROMPT_SIZES, true)) {
            throw new InvalidArgumentException('Choose Recommended, Reduced or Simple.');
        }
        return $size;
    }

    /** @return array{0: array<string, mixed>, 1: array<string, array>, 2: string} */
    private static function promptPlan(string $size): array
    {
        $items = $state = [];
        foreach ([...array_keys(self::PROMPT_PRESETS), 'PROMPT_CONTEXT_OPTIONS', self::PROMPT_SIZE_SETTING] as $key) {
            $items[$key] = WebSettings::item($key);
        }
        foreach (self::PROMPT_PRESETS as $key => $values) {
            $state[$key] = \synthSettingsStringifyValue($items[$key]['source'] === 'global' ? $items[$key]['value'] : $values['recommended']);
        }
        $raw = $items['PROMPT_CONTEXT_OPTIONS']['source'] === 'global' ? (string) $items['PROMPT_CONTEXT_OPTIONS']['value'] : '';
        $state['PROMPT_CONTEXT_OPTIONS'] = self::sectionsOff(\synthNormalizePromptContextOptions($raw));

        $target = static fn (string $key, string $name): string => $key === 'PROMPT_CONTEXT_OPTIONS'
            ? self::sectionsOff(self::PROMPT_SECTIONS_OFF[$name], true) : \synthSettingsStringifyValue(self::PROMPT_PRESETS[$key][$name]);
        $show = static fn (string $key, string $value): string => $key !== 'PROMPT_CONTEXT_OPTIONS' ? $value
            : ($value === '' ? 'all on' : count(explode(',', $value)) . ' off: ' . str_replace(['enabled_sections.', 'enabled_general_subsections.',
                'enabled_character_subsections.', 'enabled_appearance_subsections.', 'enabled_nearby_actor_subsections.', '_', ','],
                ['', '', 'character ', 'appearance ', 'nearby actor ', ' ', ', '], $value));
        $conflicts = $changes = [];
        $matches = array_fill_keys(self::PROMPT_SIZES, true);
        foreach ($state as $key => $value) {
            $own = true;
            foreach (self::PROMPT_SIZES as $name) {
                $same = $value === $target($key, $name);
                $own = $own && !$same;
                $matches[$name] = $matches[$name] && $same;
            }
            if ($own) {
                $conflicts[] = ['key' => $key, 'label' => self::PROMPT_LABELS[$key], 'yours' => $show($key, $value),
                    'preset' => $show($key, $target($key, $size))];
            }
            if ($value !== $target($key, $size)) {
                $changes[] = $key;
            }
        }
        $keys = array_keys($state);
        $plan = [
            'size' => $size,
            'current' => array_search(true, $matches, true) ?: 'custom',
            'recorded' => $items[self::PROMPT_SIZE_SETTING]['source'] === 'global' ? $items[self::PROMPT_SIZE_SETTING]['value'] : null,
            'conflicts' => $conflicts,
            'changes' => $changes,
            'overrides' => ['profiles' => Profile::countSettingOverrides($keys), 'npcs' => Npc::countSettingOverrides($keys)],
            'revision' => hash('sha256', serialize(array_map(static fn (array $item): string => $item['revision'], $items))),
        ];

        return [$plan, $items, $raw];
    }

    private static function sectionsOff(array $options, bool $listed = false): string
    {
        $names = [];
        foreach (self::PROMPT_SECTIONS_OFF['simple'] as $bucket => $ids) {
            foreach ($ids as $id) {
                if (in_array($id, $options[$bucket] ?? [], true) === $listed) {
                    $names[] = $bucket . '.' . $id;
                }
            }
        }
        sort($names, SORT_STRING);

        return implode(',', $names);
    }

    private static function promptOptionsFor(string $raw, string $size): string
    {
        $stored = $raw !== '' ? json_decode($raw, true) : null;
        $stored = is_array($stored) ? $stored : [];
        $effective = \synthNormalizePromptContextOptions($raw);
        foreach (self::PROMPT_SECTIONS_OFF['simple'] as $bucket => $ids) {
            $list = array_key_exists($bucket, $stored) && is_array($stored[$bucket]) ? $stored[$bucket] : ($effective[$bucket] ?? []);
            $off = self::PROMPT_SECTIONS_OFF[$size][$bucket] ?? [];
            $list = array_values(array_filter($list, static fn (mixed $id): bool => !in_array($id, $off, true)));
            $order = array_flip(\synthGetDefaultPromptContextOptions()[$bucket] ?? []);
            foreach (array_diff($ids, $off) as $id) {
                if (in_array($id, $list, true)) {
                    continue;
                }
                $at = count($list);
                foreach ($list as $index => $other) {
                    if (is_string($other) && isset($order[$other]) && $order[$other] > $order[$id]) {
                        $at = $index;
                        break;
                    }
                }
                array_splice($list, $at, 0, [$id]);
            }
            $stored[$bucket] = $list;
        }

        return \synthSettingsStringifyValue($stored);
    }

    /** @return array{compatible: bool, http_code: int, latency_ms: int, url: string} */
    public static function probeMiniMe(): array
    {
        $start = microtime(true);
        $client = new MiniMeClient(['USE_TEXT2VEC' => true, 'TXTAI_URL' => self::MINIME_URL]);
        $result = $client->analyze('Do you remember the market?', true, static function (): void {
        }, 4000);

        return [
            'http_code' => $result['http_code'],
            'compatible' => $result['trigger'] !== null && $result['embedding'] !== null,
            'latency_ms' => (int) round((microtime(true) - $start) * 1000),
            'url' => self::MINIME_URL,
        ];
    }

    /** @return list<array{value: string, label: string, recommended: bool}> */
    private static function choices(array $values, array $recommended): array
    {
        $choices = [];
        foreach ($values as $value) {
            $choices[] = ['value' => $value, 'label' => self::NAMES[$value] ?? $value, 'recommended' => in_array($value, $recommended, true)];
        }
        usort($choices, static fn (array $a, array $b): int => (int) $b['recommended'] <=> (int) $a['recommended']);

        return $choices;
    }

    private static function ttsDriver(TTSConnector $connector, mixed $driver): string
    {
        $driver = $connector->normalizeDriverValue($driver);

        return $driver === '' ? 'none' : $driver;
    }

    private function existingStt(STTConnector $connector, string $driver): array
    {
        $activeId = synthGetGeneralSettingInt('GLOBAL_STT_CONNECTOR_ID', 0);
        $match = [];
        foreach ($connector->readAll() as $row) {
            $id = (int) ($row['id'] ?? 0);
            if ($id <= 0 || $connector->normalizeDriverValue($row['driver'] ?? '') !== $driver) {
                continue;
            }
            if ($id === $activeId) {
                return $row;
            }
            if (!$match || $id < $match['id']) {
                $match = $row;
            }
        }

        return $match;
    }

    private function createStt(STTConnector $connector, string $driver): int
    {
        return (int) $connector->create(['driver' => $driver,
            'label' => $connector->uniqueLabel($driver === 'none' ? 'Disabled STT' : 'Global ' . $connector->getDisplayName($driver), 0),
            'metadata' => '[]',
            'api_key_id' => $connector->driverUsesApiBadge($driver) ? $connector->getDefaultApiBadgeIdForDriver($driver) : null,
            'url' => $connector->driverSupportsEditableUrl($driver) ? $connector->getDefaultUrlForDriver($driver) : null]);
    }

    private function applyTts(TTSConnector $connector, string $driver): int
    {
        $previousId = (int) (synthResolvePreferredTtsConnectorRow()['id'] ?? 0);
        $row = synthResolvePreferredTtsConnectorRow($driver);
        if (!$row) {
            $createdId = $connector->create(['driver' => $driver,
                'label' => $driver === 'none' ? 'Disabled TTS' : 'Default ' . $connector->getDisplayName($driver),
                'metadata' => json_encode($connector->applyForcedMetadataDefaults($driver, []), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'api_key_id' => $connector->driverUsesApiBadge($driver) ? $connector->getDefaultApiBadgeIdForDriver($driver) : null,
                'url' => $connector->driverSupportsEditableUrl($driver) ? $connector->getDefaultUrlForDriver($driver) : null,
                'voice_field' => $driver === 'none' ? null : $connector->getVoiceFieldForDriver($driver)]);
            $row = $createdId > 0 ? $connector->getById($createdId) : null;
        }
        $selectedId = (int) ($row['id'] ?? 0);
        if ($selectedId <= 0) {
            return 0;
        }
        Profile::applyQuickstartTts($previousId, $selectedId);
        try {
            $player = new \Synth\Core\DbManager\Settings\Player();
            $current = (int) ($player->get('tts_connector_id') ?? 0);
            if ($current <= 0 || $current === $previousId || $current === $selectedId) {
                $player->set('tts_connector_id', (string) $selectedId);
            }
        } catch (\Throwable) {
            // The player row may not exist before the first game session.
        }

        return $selectedId;
    }
}
