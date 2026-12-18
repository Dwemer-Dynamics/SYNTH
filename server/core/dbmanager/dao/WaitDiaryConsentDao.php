<?php

// Read the author, settings and connector as one snapshot. The effective key can live in another database.
// Only a fingerprint goes into core_wait_diary_consent. No method begins a transaction.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Closure;
use Synth\Core\DbManager\Connectors\DiaryDispatch;
use Synth\Core\Entities\Base\AbstractWaitDiaryConsent;

/** Finds and changes rows of core_wait_diary_consent. */
final class WaitDiaryConsentDao
{
    use UsesEntityManager;

    // The destination digest over core_npc n and core_llm_connector c. Must stay identical to Version20261208130000's.
    private const DIGEST_SQL = "encode(sha256(convert_to(jsonb_build_object('npc_id', n.id, 'npc_name', n.npc_name, 'profile_id', n.profile_id,
            'connector_id', c.id, 'label', c.label, 'driver', c.driver, 'url', c.url, 'model', c.model, 'provider', c.provider,
            'service', c.service, 'api_key_id', c.api_key_id, 'local_api_key_id', c.local_api_key_id)::text, 'UTF8')), 'hex')";

    // Include all saved connector parameters, including JSON routing settings. Recheck this at the write/send boundary.
    private const CONFIG_SQL = "encode(sha256(convert_to(to_jsonb(c)::text, 'UTF8')), 'hex')";

    // A global grant also binds the setting revision. Switching away and back requires fresh consent.
    private static function digestSql(bool $global): string
    {
        if (!$global) {
            return self::DIGEST_SQL;
        }

        return "(SELECT encode(sha256(convert_to(" . self::DIGEST_SQL . " || ':' || s.updated_at::text, 'UTF8')), 'hex')
            FROM public.core_config_setting s WHERE s.scope='general' AND s.config_key='CORE_CONNECTOR_DIARY'
            AND s.config_value=c.id::text)";
    }

    // The caller holds the NPC row. A profile edit must serialize with claim and publication.
    public function lockProfile(int $profileId): void
    {
        $this->connection()->fetchOne('SELECT id FROM public.core_profiles WHERE id=? FOR SHARE', [$profileId]);
    }

    /** One row by its primary key, or null. */
    public function find(int|string $id): ?AbstractWaitDiaryConsent
    {
        return $this->fresh()->find(AbstractWaitDiaryConsent::class, $id);
    }

    /**
     * The NPC's name, diary overrides, assigned profile settings and connector, or null.
     *
     * @return array<string, mixed>|null
     */
    public function author(int $npcId): ?array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT n.id,n.npc_name,n.profile_id,n.extended_data,p.metadata,p.diary_connector_id FROM public.core_npc n
             LEFT JOIN public.core_profiles p ON p.id=n.profile_id WHERE n.id=?',
            [$npcId]
        );

        return $row === false ? null : $row;
    }

    /** @return array{DiaryDispatch, string, string}|null The transport and the two SQL digests of its source rows. */
    private function snapshot(int $npcId, int $connectorId, bool $global, ?string $scope = null): ?array
    {
        // Do not open a key store for every nearby NPC that has no standing grant.
        $grant = $scope === null ? '' : ' AND EXISTS (SELECT 1 FROM public.core_wait_diary_consent g
            WHERE g.npc_id=n.id AND g.connector_id=c.id AND g.scope=?)';
        $row = $this->connection()->fetchAssociative(
            'SELECT c.*,' . self::digestSql($global) . ' AS original,' . self::CONFIG_SQL . ' AS configuration
             FROM public.core_npc n JOIN public.core_llm_connector c ON c.id=? WHERE n.id=?' . $grant,
            $scope === null ? [$connectorId, $npcId] : [$connectorId, $npcId, $scope]
        );
        if ($row === false || $row['original'] === null) {
            return null;
        }
        $original = $row['original'];
        $configuration = $row['configuration'];
        unset($row['original'], $row['configuration']);
        $dispatch = DiaryDispatch::freeze($row, $original, $configuration);

        return $dispatch === null ? null : [$dispatch, $original, $configuration];
    }

    /** @return array<string, mixed>|null Only the nonsecret review fields and fingerprint. */
    public function destination(int $npcId, int $connectorId, bool $global = false, ?string $grantDigest = null): ?array
    {
        $snapshot = $this->snapshot($npcId, $connectorId, $global);
        return $snapshot === null ? null : $snapshot[0]->preview($grantDigest);
    }

    /** The stored grant of one NPC and scope (connector_id, destination_digest, granted_via, granted_at), or null. @return array<string, mixed>|null */
    public function grantFor(int $npcId, string $scope): ?array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT connector_id,destination_digest,granted_via,granted_at FROM public.core_wait_diary_consent WHERE npc_id=? AND scope=?',
            [$npcId, $scope]
        );

        return $row === false ? null : $row;
    }

    /** Whether a grant of this NPC and scope exists for this connector and still matches the live destination. */
    public function holds(int $npcId, string $scope, int $connectorId, bool $global = false): bool
    {
        return $this->approvedDispatch($npcId, $scope, $connectorId, $global) !== null;
    }

    /** Recheck the grant after key resolution. Without the manager's live policy callback this cannot send. */
    public function approvedDispatch(int $npcId, string $scope, int $connectorId, bool $global, ?Closure $recheck = null): ?DiaryDispatch
    {
        $snapshot = $this->snapshot($npcId, $connectorId, $global, $scope);
        if ($snapshot === null) {
            return null;
        }
        [$dispatch, $original, $configuration] = $snapshot;
        // Read the exact revision with the matching grant. Epoch text preserves microseconds across session time zones.
        $sql = "SELECT g.id::text || ':' || EXTRACT(EPOCH FROM g.granted_at)::text
             FROM public.core_wait_diary_consent g JOIN public.core_npc n ON n.id=g.npc_id
             JOIN public.core_llm_connector c ON c.id=g.connector_id
             WHERE g.npc_id=? AND g.scope=? AND g.connector_id=? AND g.destination_digest=?
             AND " . self::digestSql($global) . '=? AND ' . self::CONFIG_SQL . '=?';
        $params = [$npcId, $scope, $connectorId, $dispatch->fingerprint, $original, $configuration];
        $revision = $this->connection()->fetchOne($sql, $params);
        if (!is_string($revision)) {
            return null;
        }

        // The owner already holds the NPC and profile. Fence revocation, renewal and connector edits through commit.
        return $dispatch->withGrant($revision, $recheck,
            fn (int $id, string $kind): bool => $id === $npcId && $kind === $scope
                && $this->connection()->fetchOne($sql . ' FOR SHARE OF c, g', $params) === $revision);
    }

    /**
     * Records a grant only while the live destination still hashes to $expectedDigest (the one the player reviewed). A grant
     * already stored for the scope is replaced. Returns whether it was written.
     */
    public function grant(int $npcId, string $scope, int $connectorId, string $expectedDigest, bool $global = false): bool
    {
        $snapshot = $this->snapshot($npcId, $connectorId, $global);
        if ($snapshot === null || $snapshot[0]->fingerprint !== $expectedDigest) {
            return false;
        }
        return $this->connection()->executeStatement(
            "INSERT INTO public.core_wait_diary_consent (npc_id,scope,connector_id,destination_digest,granted_via)
             SELECT n.id,CAST(? AS text),c.id,CAST(? AS text),'grant'
             FROM public.core_npc n JOIN public.core_llm_connector c ON c.id=? WHERE n.id=? AND " . self::digestSql($global) . "=? AND " . self::CONFIG_SQL . "=?
             ON CONFLICT (npc_id,scope) DO UPDATE SET connector_id=EXCLUDED.connector_id,destination_digest=EXCLUDED.destination_digest,
                granted_via='grant',granted_at=clock_timestamp()",
            [$scope, $expectedDigest, $connectorId, $npcId, $snapshot[1], $snapshot[2]]
        ) === 1;
    }

    /** Removes the grant of one NPC and scope; returns whether one existed. */
    public function revoke(int $npcId, string $scope): bool
    {
        return $this->connection()->executeStatement(
            'DELETE FROM public.core_wait_diary_consent WHERE npc_id=? AND scope=?',
            [$npcId, $scope]
        ) === 1;
    }
}
