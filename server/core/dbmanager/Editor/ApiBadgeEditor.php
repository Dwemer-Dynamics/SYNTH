<?php

/**
 * Serves the `api-badge` entity of the edit API: API keys in both stores, through ApiBadgeDao only.
 *
 * Global keys live in the shared dwemer `api_keys` store (one key for every Dwemer mod); SYNTH-only keys live in
 * public.core_api_badge. ApiBadgeDao owns both and keeps their rules: the key itself is write-only (never returned,
 * only "configured" and, for a global key, a masked preview), a blank key preserves the saved one, Clear is explicit and SYNTH-only, a global key cannot be
 * emptied, a key a connector uses cannot be deleted, and an unreachable shared store answers 503 with nothing written.
 *
 * A record is keyed by store then key_id (/edit/api-badge/local/3, /edit/api-badge/shared/<uuid>). Its "id" is the
 * reference string connectors and pages use ("local:3"); a raw colon cannot be a path segment, so it is not the key.
 */
declare(strict_types=1);

namespace Synth\Core\DbManager\Editor;

use Synth\Core\Contracts\ApiKeyRef;
use Synth\Core\DbManager\Dao\ApiBadgeDao;
use Synth\Core\Entities\System\ApiBadge;

final class ApiBadgeEditor
{
    /** Body columns a create accepts. */
    private const CREATE_FIELDS = ['store', 'label', 'api_key', 'provider', 'origin'];

    /** Body columns an update accepts. */
    private const UPDATE_FIELDS = ['label', 'api_key', 'clear', 'expected_revision'];

    private const MAX_LABEL = 200;
    private const MAX_KEY = 4096;

    /**
     * Keeps the DAO every operation goes through.
     */
    public function __construct(private readonly ApiBadgeDao $dao)
    {
    }

    /**
     * Describes the entity in the shape EntityEditor::describe() uses.
     *
     * @return array<string, mixed>
     */
    public static function describe(): array
    {
        $special = EntityCatalog::special(EntityCatalog::API_BADGE);
        $field = static fn (string $name, string $type, bool $create, bool $update, bool $writeOnly = false, bool $nullable = false): array => [
            'name' => $name, 'type' => $type, 'db_type' => $type, 'nullable' => $nullable,
            'key' => in_array($name, ['store', 'key_id'], true), 'generated' => in_array($name, ['id', 'key_id'], true), 'writable_on_create' => $create, 'writable_on_update' => $update,
            'write_only' => $writeOnly, 'server_set' => !$create && !$update,
        ];

        return [
            'name' => EntityCatalog::API_BADGE,
            'label' => $special['label'],
            'description' => $special['description'],
            'operations' => ['list', 'read', 'create', 'update', 'delete'],
            'key' => ['store', 'key_id'],
            'fields' => [
                $field('id', 'string', false, false),
                $field('store', 'string', true, false),
                $field('key_id', 'string', false, false),
                $field('label', 'string', true, true),
                $field('provider', 'string', true, false),
                $field('origin', 'string', true, false),
                $field('revision', 'integer', false, false),
                $field('configured', 'boolean', false, false),
                $field('preview', 'string', false, false),
                $field('api_key', 'string', true, true, true),
            ],
            'stores' => [ApiKeyRef::SHARED, ApiKeyRef::LOCAL],
            'update_options' => [
                'clear' => 'true empties a SYNTH-only key; a global key cannot be emptied.',
                'expected_revision' => 'refuses a change to a global key that changed elsewhere (409).',
            ],
        ];
    }

    /**
     * Lists keys, global first, in pages of limit/offset.
     *
     * @param array<string, mixed> $query
     * @return array{items: list<array<string, mixed>>, total: int, limit: int, offset: int, store: array<string, mixed>}
     */
    public function list(array $query): array
    {
        foreach (array_keys($query) as $parameter) {
            if (!in_array($parameter, ['limit', 'offset'], true)) {
                throw EditError::invalid('API key lists accept only limit and offset.', 'unknown_parameter');
            }
        }
        $limit = self::number($query['limit'] ?? null, EntityEditor::DEFAULT_LIMIT, 'limit');
        $offset = self::number($query['offset'] ?? null, 0, 'offset');
        if ($limit < 1 || $limit > EntityEditor::MAX_LIMIT) {
            throw EditError::invalid('limit must be from 1 to ' . EntityEditor::MAX_LIMIT . '.');
        }
        $all = array_map(self::item(...), $this->dao->listAll(requireComplete: true));

        return [
            'items' => array_slice($all, $offset, $limit),
            'total' => count($all),
            'limit' => $limit,
            'offset' => $offset,
            'store' => $this->dao->storeStatus(),
        ];
    }

    /**
     * Reads one key by store and key_id.
     *
     * @return array<string, mixed>
     */
    public function read(string $store, string $keyId): array
    {
        $badge = $this->dao->find(self::ref($store, $keyId));
        if ($badge === null) {
            throw EditError::notFound('No API key has this reference.', 'record_not_found');
        }

        return self::item($badge);
    }

    /**
     * Creates a key: {"store": "shared"|"local", "label", "api_key", "provider"?, "origin"?}.
     *
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    public function create(array $values): array
    {
        self::onlyFields($values, self::CREATE_FIELDS);
        $store = $values['store'] ?? null;
        if (!in_array($store, [ApiKeyRef::SHARED, ApiKeyRef::LOCAL], true)) {
            throw EditError::invalid('store must be "shared" or "local".', 'invalid_value');
        }
        $label = self::text($values['label'] ?? null, 'label', self::MAX_LABEL, false);
        $secret = self::text($values['api_key'] ?? '', 'api_key', self::MAX_KEY, true);
        $options = [];
        foreach (['provider', 'origin'] as $option) {
            if (array_key_exists($option, $values)) {
                $options[$option] = self::text($values[$option], $option, 300, false);
            }
        }
        $ref = $this->dao->create($store, (string) $label, (string) $secret, $options);
        if ($ref === null) {
            throw self::refusal($this->dao->lastError());
        }

        return $this->read($ref->store(), $ref->id());
    }

    /**
     * Changes a key's label and/or key. A blank or missing api_key keeps the saved key; {"clear": true} empties a
     * SYNTH-only key.
     *
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    public function update(string $store, string $keyId, array $values): array
    {
        self::onlyFields($values, self::UPDATE_FIELDS);
        $ref = self::ref($store, $keyId);
        $label = array_key_exists('label', $values) ? self::text($values['label'], 'label', self::MAX_LABEL, false) : null;
        $secret = self::text($values['api_key'] ?? '', 'api_key', self::MAX_KEY, true);
        $secret = $secret === '' ? null : $secret;
        $clear = $values['clear'] ?? false;
        if (!is_bool($clear)) {
            throw EditError::invalid('clear takes true or false.', 'invalid_value');
        }
        if ($clear) {
            if ($ref->isShared()) {
                throw EditError::invalid('A global key cannot be emptied; delete it instead.', 'invalid_value');
            }
            if ($secret !== null) {
                throw EditError::invalid('Send either api_key or clear, not both.', 'invalid_value');
            }
            $secret = '';
        }
        $expected = $values['expected_revision'] ?? null;
        if ($expected !== null && (!is_int($expected) || $expected < 0)) {
            throw EditError::invalid('expected_revision takes a whole number.', 'invalid_value');
        }
        if ($label === null && $secret === null) {
            throw EditError::invalid('Send a label, an api_key or clear.', 'empty_change');
        }
        if ($this->dao->find($ref) === null) {
            throw EditError::notFound('No API key has this reference.', 'record_not_found');
        }
        if (!$this->dao->update($ref, $label, $secret, $expected)) {
            throw self::refusal($this->dao->lastError());
        }

        return $this->read($store, $keyId);
    }

    /**
     * Deletes a key. A global key keeps a tombstone in the shared store; a SYNTH-only key's row is removed.
     *
     * @param array<string, mixed> $query expected_revision may refuse a global key that changed elsewhere.
     */
    public function delete(string $store, string $keyId, array $query): void
    {
        foreach (array_keys($query) as $parameter) {
            if ($parameter !== 'expected_revision') {
                throw EditError::invalid('A delete accepts only expected_revision.', 'unknown_parameter');
            }
        }
        $expected = isset($query['expected_revision']) ? self::number($query['expected_revision'], 0, 'expected_revision') : null;
        $outcome = $this->dao->delete(self::ref($store, $keyId), $expected);
        if ($outcome !== 'deleted') {
            throw self::refusal($outcome);
        }
    }

    /** Builds a reference from store and key_id, or refuses it as a bad key. */
    private static function ref(string $store, string $keyId): ApiKeyRef
    {
        $ref = null;
        if ($store === ApiKeyRef::SHARED || $store === ApiKeyRef::LOCAL) {
            $ref = ApiKeyRef::parse($store . ':' . $keyId);
        }

        return $ref ?? throw EditError::invalid('An API key is named /shared/<uuid> or /local/<id>.', 'invalid_key');
    }

    /**
     * Returns the page form of a key with its key_id and masked preview; never the secret.
     *
     * @return array<string, mixed>
     */
    private static function item(ApiBadge $badge): array
    {
        return $badge->toArray() + ['key_id' => $badge->ref()->id(), 'preview' => $badge->preview()];
    }

    /**
     * Refuses any body column outside the allowlist.
     *
     * @param array<string, mixed> $values
     * @param list<string> $allowed
     */
    private static function onlyFields(array $values, array $allowed): void
    {
        if ($values !== [] && array_is_list($values)) {
            throw EditError::invalid('The request body must be a JSON object.', 'bad_body');
        }
        foreach (array_keys($values) as $field) {
            if (!in_array($field, $allowed, true)) {
                throw EditError::invalid('Unknown column. Allowed: ' . implode(', ', $allowed) . '.', 'unknown_column');
            }
        }
    }

    /** Checks a text value: a string without control characters, within its length. */
    private static function text(mixed $value, string $name, int $max, bool $allowEmpty): string
    {
        if (!is_string($value) || strlen($value) > $max || preg_match('/[\x00-\x1F\x7F]/', $value) === 1
            || (!$allowEmpty && trim($value) === '')) {
            throw EditError::invalid("{$name} must be a text of at most {$max} bytes without control characters.", 'invalid_value');
        }

        return $value;
    }

    /** Reads a non-negative whole number or returns the default. */
    private static function number(mixed $value, int $default, string $name): int
    {
        if ($value === null || $value === '') {
            return $default;
        }
        if ((!is_string($value) && !is_int($value)) || preg_match('/\A[0-9]{1,9}\z/', (string) $value) !== 1) {
            throw EditError::invalid("{$name} must be a whole number.");
        }

        return (int) $value;
    }

    /** Maps an ApiBadgeDao refusal code to an answer; the DAO never passes database text. */
    private static function refusal(string $code): EditError
    {
        return match ($code) {
            'missing', 'revoked' => EditError::notFound('No API key has this reference.', 'record_not_found'),
            'in_use' => EditError::conflict('A connector uses this key; change the connector first.', 'in_use'),
            'conflict' => EditError::conflict('The key changed elsewhere; reload and try again.', 'conflict'),
            'duplicate_label' => EditError::conflict('A SYNTH-only key already has this label.', 'duplicate'),
            'unavailable' => EditError::unavailable('The global key store cannot be reached; nothing was changed.'),
            'invalid_origin' => EditError::invalid('A custom global key needs a valid https origin.', 'invalid_value'),
            default => EditError::invalid('The key was refused.', 'refused'),
        };
    }
}
