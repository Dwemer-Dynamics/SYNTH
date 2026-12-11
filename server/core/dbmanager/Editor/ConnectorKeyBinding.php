<?php

/**
 * Sets which API key a saved connector names (P36): PUT /edit/{kind}-connector/{id}/key, the one writer of the
 * api_key_id and local_api_key_id columns that EntityCatalog keeps server-set.
 *
 * A connector names a global key (api_key_id), a SYNTH-only key (local_api_key_id) or none (TTS, STT and ITT then use
 * the global key of their provider). The write runs while ApiBadgeDao holds the named key (a share lock on a global
 * key), as the legacy connector pages do through ApiBadge::lockedWrite, so a concurrent delete cannot strand the
 * reference. Only the reference is stored or returned; no secret is read.
 */
declare(strict_types=1);

namespace Synth\Core\DbManager\Editor;

use Doctrine\DBAL\Connection;
use Synth\Core\Contracts\ApiKeyRef;
use Synth\Core\DbManager\Dao\ApiBadgeDao;

final class ConnectorKeyBinding
{
    public function __construct(private readonly Connection $connection, private readonly ApiBadgeDao $keys)
    {
    }

    /**
     * Names $key ("shared:<uuid>", "local:<id>" or null for none) as the key of connector $id of $type. Returns the stored
     * reference, or null when the connector now names none.
     */
    public function bind(string $type, int $id, mixed $key): ?string
    {
        if (!in_array($type, ConnectorReadiness::TYPES, true)) {
            throw EditError::notFound('Unknown connector type.', 'unknown_entity');
        }
        $ref = null;
        if ($key !== null) {
            $ref = ApiKeyRef::parse($key) ?? throw EditError::invalid('key takes "shared:<uuid>", "local:<id>" or null.', 'invalid_value');
        }
        // $type is one of TYPES, so the table name is fixed text.
        $table = 'core_' . $type . '_connector';
        if ($this->connection->fetchOne("SELECT 1 FROM {$table} WHERE id = ?", [$id]) === false) {
            throw EditError::notFound('No record has this key.', 'record_not_found');
        }
        $columns = ApiKeyRef::toColumns($ref);
        $write = fn (): int => (int) $this->connection->executeStatement(
            "UPDATE {$table} SET api_key_id = ?, local_api_key_id = ? WHERE id = ?",
            [$columns['api_key_id'], $columns['local_api_key_id'], $id]
        );
        if ($ref === null) {
            $write();
            return null;
        }

        $outcome = $this->keys->bindUnderLock($ref, $write)['outcome'];
        return match ($outcome) {
            'locked' => $ref->toString(),
            'missing', 'revoked' => throw EditError::notFound('No API key has this reference.', 'key_missing'),
            default => throw EditError::unavailable('The global key store cannot be reached; nothing was changed.'),
        };
    }
}
