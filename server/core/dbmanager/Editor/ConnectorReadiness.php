<?php

/**
 * Connector setup and readiness for the edit API (P09b), in the shape of chevo's ConnectorReadiness.
 *
 * setup() describes what one connector kind (llm, tts, stt, itt) needs: its drivers, which of them need an API key, the
 * provider fields of each driver (from conf/conf_schema.json, without key fields) and the existing API keys as presence
 * flags. inspect() answers whether one saved connector is `configured`, `incomplete` or `disabled`.
 *
 * Both answer from stored data only: the connector row, the static driver tables and the key stores (the SYNTH-only
 * core_api_badge table and the shared dwemer key table, both local databases). Nothing here constructs a driver, opens a
 * request or resolves a secret into a response; `provider_tested` is always false. Messages are fixed text, never stored
 * values or exception text.
 *
 * A selected key is authoritative, including when it is missing or empty. Otherwise use the oldest matching shared key
 * for the LLM service or speech/vision provider. The origin check follows ApiBadgeDao::secretForEndpoint.
 */
declare(strict_types=1);

namespace Synth\Core\DbManager\Editor;

use Closure;
use Doctrine\DBAL\Connection;
use Synth\Core\Contracts\ApiKeyRef;
use Synth\Core\DbManager\Connectors\LLMConnector;
use Synth\Core\DbManager\Connectors\STTConnector;
use Synth\Core\DbManager\Dao\ApiBadgeDao;
use Synth\Core\Entities\System\ApiBadge;
use Synth\Core\SharedApiKeyStore;

require_once dirname(__DIR__) . '/SharedApiKeyStore.php';

final class ConnectorReadiness
{
    public const TYPES = ['llm', 'tts', 'stt', 'itt'];

    public const CONFIGURED = 'configured';
    public const INCOMPLETE = 'incomplete';
    public const DISABLED = 'disabled';

    /** Key requirement of a driver: always, never, or only for an endpoint that is not a local model server. */
    public const KEY_REQUIRED = 'required';
    public const KEY_OPTIONAL = 'optional';
    public const KEY_UNLESS_LOCAL = 'unless_local';

    /** Every message readiness can give. Nothing else is ever returned. */
    public const MESSAGES = [
        'disabled' => 'Disabled.',
        'configured' => 'Configuration complete; provider not tested.',
        'no_driver' => 'Choose a driver.',
        'unknown_driver' => 'The saved driver is not supported.',
        'no_model' => 'Choose a model.',
        'no_url' => 'Enter the endpoint URL.',
        'bad_url' => 'Use a full HTTP or HTTPS endpoint without embedded credentials or a fragment.',
        'key_missing' => 'The selected API key is missing, or the global key store is unavailable. Choose another key.',
        'key_empty' => 'The selected API key has no key saved. Save one or choose another key.',
        'key_origin' => 'The selected global key belongs to another endpoint origin. Choose a key for this endpoint.',
        'key_needed' => 'This provider needs an API key. Choose one, or save a global key for the provider.',
    ];

    /** Remote LLM drivers whose provider always needs a key (ui/api/profile_connector_tests.php keeps the same rule). */
    private const LLM_REMOTE_DRIVERS = ['google_openaijson', 'groqjson', 'openaijson', 'openrouterjson'];

    /** A provider named in an LLM's provider or URL that needs a key. */
    private const LLM_KEYED_PROVIDERS = ['anthropic', 'google', 'groq', 'openai', 'openrouter', 'mistral'];

    /** Shared-key providers whose keys are not pinned to one origin (ApiBadgeDao::secretForEndpoint). */
    private const UNPINNED_PROVIDERS = ['azure', 'replicate', 'deepl'];

    /**
     * Provider label of the global key a TTS, STT or ITT driver falls back to when it names none, by provider key.
     * The legacy connector classes keep these maps private; ConnectorReadinessTest checks they still agree.
     */
    public const DEFAULT_KEY_LABELS = [
        'tts' => ['ELEVEN_LABS' => 'ElevenLabs', 'CARTESIA' => 'Cartesia', 'INWORLD' => 'Inworld', 'AZURE' => 'Azure',
            'openai' => 'OpenAI', 'deepgram' => 'Deepgram'],
        'stt' => ['WHISPER' => 'OpenAI', 'AZURE' => 'Azure', 'DEEPGRAM' => 'Deepgram', 'GEMINI' => 'Google', 'INWORLD' => 'Inworld'],
        'itt' => ['openrouter' => 'OpenRouter', 'openai' => 'OpenAI', 'google_openai' => 'Google'],
    ];

    /** Connector field names that hold or name a secret; never described in setup. */
    private const SECRET_FIELD = '/api_?key|secret|token|password|credential/i';

    /**
     * @param Closure(string, int): ?array<string, mixed> $row     the stored connector row of a type and id, or null
     * @param Closure(ApiKeyRef): ?ApiBadge               $key     the key a reference names, or null (missing, revoked, no store)
     * @param Closure(string): ?ApiBadge                  $default the global key of a provider label, or null
     * @param Closure(): list<ApiBadge>                   $keys    every key of both stores
     */
    public function __construct(
        private readonly Closure $row,
        private readonly Closure $key,
        private readonly Closure $default,
        private readonly Closure $keys,
    ) {
    }

    // Use the dashboard request's own session for both connector and key checks.
    public static function current(): self
    {
        $session = \Synth\Bootstrap::db();
        \Synth\Core\DbManager\Database::boot($session);
        return self::createDefault(\Synth\Core\DbManager\Database::getEntityManager()->getConnection(), new ApiBadgeDao($session));
    }

    /** Reads connectors through $connection and keys through ApiBadgeDao (both key stores). */
    public static function createDefault(Connection $connection, ApiBadgeDao $keys): self
    {
        return new self(
            static function (string $type, int $id) use ($connection): ?array {
                $model = $type === 'llm' ? 'model, provider, service, ' : '';
                $row = $connection->fetchAssociative(
                    "SELECT id, label, driver, url, {$model}metadata, api_key_id, local_api_key_id FROM core_{$type}_connector WHERE id = ?",
                    [$id]
                );
                return $row === false ? null : $row;
            },
            static fn (ApiKeyRef $ref): ?ApiBadge => $keys->find($ref),
            static fn (string $label): ?ApiBadge => $keys->defaultForProvider($label),
            static fn (): array => $keys->listAll(),
        );
    }

    /** The connector type of an EntityCatalog connector name ("llm-connector" => "llm"), or null. */
    public static function typeOf(string $entity): ?string
    {
        $type = substr($entity, 0, -strlen('-connector'));
        return str_ends_with($entity, '-connector') && in_array($type, self::TYPES, true) ? $type : null;
    }

    /**
     * Describes what a connector of $type needs: drivers with their key requirement and provider fields, and the existing
     * keys as presence flags (never a key or a fragment of one).
     *
     * @return array<string, mixed>
     */
    public function setup(string $type): array
    {
        self::assertType($type);
        $drivers = [];
        foreach (self::driverNames($type) as $driver) {
            $drivers[] = self::describeDriver($type, $driver);
        }

        return [
            'type' => $type,
            'drivers' => $drivers,
            'badges' => array_map(static fn (ApiBadge $badge): array => $badge->toArray() + ['key_id' => $badge->ref()->id()], ($this->keys)()),
            'key_binding' => [
                'columns' => ['api_key_id', 'local_api_key_id'],
                'note' => 'A connector names at most one key: a global key (api_key_id) or a SYNTH-only key (local_api_key_id). '
                    . ($type === 'llm' ? 'Without a selection, the saved LLM service determines the oldest matching global key, if any.'
                        : 'A connector that names none uses the global key of its provider, when one is saved.'),
            ],
            'provider_tested' => false,
        ];
    }

    /**
     * The readiness of the saved connector $id of $type, from stored data only.
     *
     * @return array<string, mixed>
     */
    public function inspect(string $type, int $id): array
    {
        self::assertType($type);
        $row = ($this->row)($type, $id);
        if ($row === null) {
            throw EditError::notFound('No record has this key.', 'record_not_found');
        }

        return $this->evaluate($type, $row);
    }

    /**
     * The readiness of one stored connector row. Public for tests; routes use inspect().
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public function evaluate(string $type, array $row): array
    {
        self::assertType($type);
        $driver = strtolower(trim((string) ($row['driver'] ?? '')));
        $metadata = self::metadata($row['metadata'] ?? null);
        $projected = $type === 'llm' && LLMConnector::usesAccountProjection($driver);
        $url = trim((string) ($row['url'] ?? ''));
        $model = $type === 'llm' ? trim((string) ($row['model'] ?? '')) : trim(is_string($metadata['model'] ?? null) ? $metadata['model'] : '');
        $result = [
            'id' => isset($row['id']) ? (int) $row['id'] : null,
            'type' => $type,
            'label' => is_string($row['label'] ?? null) ? $row['label'] : null,
            'driver' => $driver === '' ? null : $driver,
            'model' => $model === '' ? null : $model,
            'key' => ['requirement' => null, 'source' => null, 'badge' => null],
            'readiness' => self::status(self::INCOMPLETE, 'no_driver'),
        ];

        if (in_array($type, ['tts', 'stt'], true) && in_array($driver, ['', 'none'], true)) {
            $result['readiness'] = self::status(self::DISABLED, 'disabled');
            return $result;
        }
        if ($driver === '') {
            return $result;
        }
        if ($type === 'tts') {
            $driver = (new \Synth\Core\DbManager\Connectors\TTSConnector())->normalizeDriverValue($driver);
        }
        if (!in_array($driver, self::driverNames($type), true) || ($type === 'llm' && $driver !== $row['driver'])) {
            $result['readiness'] = self::status(self::INCOMPLETE, 'unknown_driver');
            return $result;
        }

        // ITT drivers post to an endpoint and (except llama.cpp) name a model; a blank one takes the schema default.
        if ($type === 'itt') {
            $schema = (new \Synth\Core\DbManager\Connectors\ITTConnector())->getProviderFieldSchema($driver);
            $url = $url !== '' ? $url : trim((string) ($schema['url']['default'] ?? $schema['URL']['default'] ?? ''));
            if ($model === '' && $driver !== 'llamacpp') {
                $model = trim((string) ($schema['model']['default'] ?? ''));
                $result['model'] = $model === '' ? null : $model;
            }
            if ($url === '') {
                $result['readiness'] = self::status(self::INCOMPLETE, 'no_url');
                return $result;
            }
        }
        if (($type === 'llm' || ($type === 'itt' && $driver !== 'llamacpp')) && $model === '') {
            $result['readiness'] = self::status(self::INCOMPLETE, 'no_model');
            return $result;
        }
        if ($projected && $url === '') {
            $result['readiness'] = self::status(self::INCOMPLETE, 'no_url');
            return $result;
        }
        $deepgram = $type === 'stt' && $driver === 'deepgram';
        if ($deepgram) {
            $url = STTConnector::deepgramEndpoint($row);
            if ($url === null) {
                $result['readiness'] = self::status(self::INCOMPLETE, 'bad_url');
                return $result;
            }
        }
        $validUrl = $projected ? LLMConnector::validEndpoint($url) : ($url === '' || self::urlAcceptable($url));
        if (!$validUrl) {
            $result['readiness'] = self::status(self::INCOMPLETE, 'bad_url');
            return $result;
        }

        $required = self::keyRequired($type, $driver, $row + ['url' => $url]);
        $result['key']['requirement'] = $required ? self::KEY_REQUIRED : self::KEY_OPTIONAL;
        if ($projected && LLMConnector::invalidKeyBinding($row)) {
            $result['key']['source'] = 'selected';
            $result['readiness'] = self::status(self::INCOMPLETE, 'key_missing');
            return $result;
        }
        $label = $type !== 'llm' ? self::defaultKeyLabel($type, $driver) : ($projected ? LLMConnector::defaultKeyLabel($row) : '');
        $ref = $type === 'llm' && !$projected ? ApiKeyRef::fromRow($row) : ApiKeyRef::fromAny($row);
        $badge = null;
        if ($ref !== null) {
            $badge = ($this->key)($ref);
            $result['key']['source'] = 'selected';
            $result['key']['badge'] = $badge === null
                ? ['id' => $ref->toString(), 'store' => $ref->isShared() ? ApiKeyRef::SHARED : ApiKeyRef::LOCAL, 'label' => null, 'configured' => false]
                : self::badgeSummary($badge);
        } elseif ($deepgram && (isset($row['api_key_id']) || isset($row['local_api_key_id']))) {
            $result['key']['source'] = 'selected';
            $result['readiness'] = self::status(self::INCOMPLETE, 'key_missing');
            return $result;
        } elseif ($label !== '') {
            $badge = ($this->default)($label);
            // A keyless local endpoint can still be ready when the service default cannot be sent there.
            if ($badge !== null && ($required || $type !== 'llm' || ($badge->hasKey() && self::originAllows($badge, $url, $label)))) {
                $result['key']['source'] = 'provider_default';
                $result['key']['badge'] = self::badgeSummary($badge);
            }
        }

        if ($required || ($projected && $ref !== null)) {
            $problem = match (true) {
                $ref !== null && $badge === null => 'key_missing',
                $badge === null => 'key_needed',
                !$badge->hasKey() => $ref !== null ? 'key_empty' : 'key_needed',
                $deepgram && $badge->ref()->isShared() && $badge->provider() !== 'deepgram' => 'key_origin',
                !self::originAllows($badge, $url, $label) => 'key_origin',
                default => null,
            };
            if ($problem !== null) {
                $result['readiness'] = self::status(self::INCOMPLETE, $problem);
                return $result;
            }
        }

        $result['readiness'] = self::status(self::CONFIGURED, 'configured');
        return $result;
    }

    /**
     * Whether a connector row of $type and $driver needs an API key to work.
     *
     * @param array<string, mixed> $row
     */
    public static function keyRequired(string $type, string $driver, array $row): bool
    {
        if ($type !== 'llm') {
            return match ($type) {
                'tts' => (new \Synth\Core\DbManager\Connectors\TTSConnector())->driverUsesApiBadge($driver),
                'stt' => (new \Synth\Core\DbManager\Connectors\STTConnector())->driverUsesApiBadge($driver),
                'itt' => (new \Synth\Core\DbManager\Connectors\ITTConnector())->driverUsesApiBadge($driver),
            };
        }
        $url = strtolower(trim((string) ($row['url'] ?? '')));
        if ($driver === 'openaijson' && self::localLlmEndpoint($url)) {
            return false;
        }
        if (in_array($driver, self::LLM_REMOTE_DRIVERS, true)) {
            return true;
        }
        $provider = strtolower(trim((string) ($row['provider'] ?? '')));
        foreach (self::LLM_KEYED_PROVIDERS as $needle) {
            if (str_contains($provider, $needle) || str_contains($url, $needle)) {
                return true;
            }
        }
        return false;
    }

    /** The driver names a connector of $type may save. */
    public static function driverNames(string $type): array
    {
        return match ($type) {
            'llm' => array_keys(\Synth\Drivers\Llm\LlmWrapper::PROVIDER_DRIVERS),
            'tts' => (new \Synth\Core\DbManager\Connectors\TTSConnector())->getDriverOptions(),
            'stt' => (new \Synth\Core\DbManager\Connectors\STTConnector())->getDriverOptions(),
            'itt' => (new \Synth\Core\DbManager\Connectors\ITTConnector())->getDriverOptions(),
            default => [],
        };
    }

    /** Driver-based default. LLM defaults depend on the saved service, not the driver alone. */
    public static function defaultKeyLabel(string $type, string $driver): string
    {
        $provider = match ($type) {
            'tts' => (new \Synth\Core\DbManager\Connectors\TTSConnector())->getProviderKeyFromDriver($driver),
            'stt' => (new \Synth\Core\DbManager\Connectors\STTConnector())->getProviderKeyFromDriver($driver),
            'itt' => (new \Synth\Core\DbManager\Connectors\ITTConnector())->getProviderKeyFromDriver($driver),
            default => '',
        };
        return self::DEFAULT_KEY_LABELS[$type][$provider] ?? '';
    }

    /**
     * One driver as setup describes it.
     *
     * @return array<string, mixed>
     */
    private static function describeDriver(string $type, string $driver): array
    {
        if ($type === 'llm') {
            $schema = self::rawSchema()['CONNECTOR'][$driver] ?? [];
            $key = match (true) {
                $driver === 'openaijson' => self::KEY_UNLESS_LOCAL,
                in_array($driver, self::LLM_REMOTE_DRIVERS, true) => self::KEY_REQUIRED,
                default => self::KEY_OPTIONAL,
            };
            $editableUrl = true;
        } else {
            $legacy = match ($type) {
                'tts' => new \Synth\Core\DbManager\Connectors\TTSConnector(),
                'stt' => new \Synth\Core\DbManager\Connectors\STTConnector(),
                'itt' => new \Synth\Core\DbManager\Connectors\ITTConnector(),
            };
            $schema = $legacy->getProviderFieldSchema($driver);
            $key = $legacy->driverUsesApiBadge($driver) ? self::KEY_REQUIRED : self::KEY_OPTIONAL;
            $editableUrl = $legacy->driverSupportsEditableUrl($driver);
        }
        $schema = is_array($schema) ? $schema : [];
        $title = trim(strip_tags((string) ($schema['_title'] ?? '')));
        $defaultUrl = $schema['url']['default'] ?? $schema['URL']['default'] ?? null;

        return [
            'name' => $driver,
            'label' => $title !== '' ? $title : $driver,
            'disables' => in_array($type, ['tts', 'stt'], true) && $driver === 'none',
            'api_key' => $key,
            'default_key_provider' => $type === 'llm' ? null : (self::defaultKeyLabel($type, $driver) ?: null),
            'url' => ['editable' => $editableUrl, 'default' => is_string($defaultUrl) && $defaultUrl !== '' ? $defaultUrl : null],
            'fields' => self::describeFields($schema),
        ];
    }

    /**
     * Provider fields of a schema section, without key fields. Only static schema text reaches the answer.
     *
     * @param array<string, mixed> $schema
     * @return list<array<string, mixed>>
     */
    private static function describeFields(array $schema): array
    {
        $fields = [];
        foreach ($schema as $name => $definition) {
            if (!is_string($name) || str_starts_with($name, '_') || !is_array($definition)
                || ($definition['type'] ?? '') === 'apikey' || preg_match(self::SECRET_FIELD, $name) === 1) {
                continue;
            }
            $field = [
                'name' => $name,
                'type' => is_string($definition['type'] ?? null) ? $definition['type'] : 'string',
                'description' => trim(html_entity_decode(strip_tags(str_replace('<br>', ' ', (string) ($definition['description'] ?? ''))))),
            ];
            if (array_key_exists('default', $definition) && (is_scalar($definition['default']) || $definition['default'] === null)) {
                $field['default'] = $definition['default'];
            }
            if (is_array($definition['values'] ?? null) && array_is_list($definition['values'])) {
                $field['values'] = array_values(array_filter($definition['values'], 'is_scalar'));
            }
            $fields[] = $field;
        }
        return $fields;
    }

    /** conf/conf_schema.json, read once. */
    private static function rawSchema(): array
    {
        static $schema = null;
        if (!is_array($schema)) {
            $decoded = json_decode((string) @file_get_contents(dirname(__DIR__, 3) . '/conf/conf_schema.json'), true);
            $schema = is_array($decoded) ? $decoded : [];
        }
        return $schema;
    }

    /** A badge as readiness shows it: identity and presence only. */
    private static function badgeSummary(ApiBadge $badge): array
    {
        return ['id' => $badge->ref()->toString(), 'store' => $badge->store(), 'label' => $badge->label(), 'configured' => $badge->hasKey()];
    }

    /**
     * Whether runtime would send $badge to $url (ApiBadgeDao::secretForEndpoint's rule, without reading the secret): a
     * SYNTH-only key always; a global key only at its own origin ($url '' = the provider's own API), unless its provider's
     * endpoint varies.
     */
    private static function originAllows(ApiBadge $badge, string $url, string $providerLabel): bool
    {
        if ($badge->store() !== ApiKeyRef::SHARED || in_array($badge->provider(), self::UNPINNED_PROVIDERS, true)) {
            return true;
        }
        $target = $url === ''
            ? (SharedApiKeyStore::ORIGINS[SharedApiKeyStore::providerForLabel($providerLabel) ?? $badge->provider()] ?? null)
            : SharedApiKeyStore::originOfUrl($url);
        return $target !== null && $target === $badge->origin();
    }

    /** A full http(s) URL with a host and without credentials or a fragment. Parsing only; nothing is resolved. */
    private static function urlAcceptable(string $url): bool
    {
        $parts = parse_url($url);
        return is_array($parts) && in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) && !empty($parts['host'])
            && !isset($parts['user']) && !isset($parts['pass']) && !isset($parts['fragment']) && preg_match('/[\x00-\x20\x7f]/', $url) !== 1;
    }

    /** A local model server's chat endpoint (loopback or private LAN literal address), which needs no key. */
    private static function localLlmEndpoint(string $url): bool
    {
        require_once dirname(__DIR__, 3) . '/drivers/llm/Native/local_llm_setup.php';
        try {
            synthLocalLlmValidateUrl($url);
            return true;
        } catch (\InvalidArgumentException) {
            return false;
        }
    }

    /** @return array<string, mixed> */
    private static function metadata(mixed $raw): array
    {
        if (is_array($raw)) {
            return $raw;
        }
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($decoded) ? $decoded : [];
    }

    /** @return array{status: string, message: string, reason: string, provider_tested: false} */
    private static function status(string $status, string $reason): array
    {
        return ['status' => $status, 'message' => self::MESSAGES[$reason], 'reason' => $reason, 'provider_tested' => false];
    }

    private static function assertType(string $type): void
    {
        if (!in_array($type, self::TYPES, true)) {
            throw EditError::notFound('Unknown connector type.', 'unknown_entity');
        }
    }
}
