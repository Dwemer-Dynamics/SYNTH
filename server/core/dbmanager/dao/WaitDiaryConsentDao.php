<?php

// Reads and writes core_wait_diary_consent (managers/Diary/WaitDiaryConsent). The destination digest is always computed here, in
// SQL, from the live NPC and connector rows, so a grant, a check and the upgrade migration hash the same values the same way. No
// method begins a transaction.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Synth\Core\Entities\Base\AbstractWaitDiaryConsent;

/** Finds and changes rows of core_wait_diary_consent. */
final class WaitDiaryConsentDao
{
    use UsesEntityManager;

    // The destination digest over core_npc n and core_llm_connector c. Must stay identical to Version20261208130000's.
    private const DIGEST_SQL = "encode(sha256(convert_to(jsonb_build_object('npc_id', n.id, 'npc_name', n.npc_name, 'profile_id', n.profile_id,
            'connector_id', c.id, 'label', c.label, 'driver', c.driver, 'url', c.url, 'model', c.model, 'provider', c.provider,
            'service', c.service, 'api_key_id', c.api_key_id, 'local_api_key_id', c.local_api_key_id)::text, 'UTF8')), 'hex')";

    /** One row by its primary key, or null. */
    public function find(int|string $id): ?AbstractWaitDiaryConsent
    {
        return $this->fresh()->find(AbstractWaitDiaryConsent::class, $id);
    }

    /**
     * The NPC's name, profile and profile diary connector (id, npc_name, profile_id, diary_connector_id), or null.
     *
     * @return array<string, mixed>|null
     */
    public function author(int $npcId): ?array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT n.id,n.npc_name,n.profile_id,p.diary_connector_id FROM public.core_npc n
             LEFT JOIN public.core_profiles p ON p.id=n.profile_id WHERE n.id=?',
            [$npcId]
        );

        return $row === false ? null : $row;
    }

    /**
     * What a grant for this NPC and connector would bind: connector id, label, driver, url, model and the digest; null when either
     * row is missing.
     *
     * @return array<string, mixed>|null
     */
    public function destination(int $npcId, int $connectorId): ?array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT c.id AS connector_id,c.label,c.driver,c.url,c.model,' . self::DIGEST_SQL . ' AS digest
             FROM public.core_npc n JOIN public.core_llm_connector c ON c.id=? WHERE n.id=?',
            [$connectorId, $npcId]
        );

        return $row === false ? null : $row;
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
    public function holds(int $npcId, string $scope, int $connectorId): bool
    {
        return $this->connection()->fetchOne(
            'SELECT 1 FROM public.core_wait_diary_consent g JOIN public.core_npc n ON n.id=g.npc_id
             JOIN public.core_llm_connector c ON c.id=g.connector_id
             WHERE g.npc_id=? AND g.scope=? AND g.connector_id=? AND g.destination_digest=' . self::DIGEST_SQL,
            [$npcId, $scope, $connectorId]
        ) !== false;
    }

    /**
     * Records a grant only while the live destination still hashes to $expectedDigest (the one the player reviewed). A grant
     * already stored for the scope is replaced. Returns whether it was written.
     */
    public function grant(int $npcId, string $scope, int $connectorId, string $expectedDigest): bool
    {
        return $this->connection()->executeStatement(
            "INSERT INTO public.core_wait_diary_consent (npc_id,scope,connector_id,destination_digest,granted_via)
             SELECT n.id,CAST(? AS text),c.id," . self::DIGEST_SQL . ",'grant'
             FROM public.core_npc n JOIN public.core_llm_connector c ON c.id=? WHERE n.id=? AND " . self::DIGEST_SQL . "=?
             ON CONFLICT (npc_id,scope) DO UPDATE SET connector_id=EXCLUDED.connector_id,destination_digest=EXCLUDED.destination_digest,
                granted_via='grant',granted_at=clock_timestamp()",
            [$scope, $connectorId, $npcId, $expectedDigest]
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
