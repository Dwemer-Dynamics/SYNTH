<?php

/**
 * Standing consent for automatic NPC diaries after a wait or a sleep.
 *
 * The player grants it per NPC and scope from the NPC editor, after reviewing where
 * the diary text would go: the connector (label, driver, host, model) and a
 * fingerprint of the exact destination. A grant is bound to that fingerprint; the
 * migration's triggers spend it when the NPC's name or profile, the profile's diary
 * connector or the connector itself changes, and only a fresh grant revives it.
 *
 * Diary admission (synth_diary_prepare_npc) and the diary job (synth_diary_run_job)
 * ask holds() before they freeze an input or call a provider. Without a grant the
 * outcome is no_consent: no row is written and no provider is called. Manual diaries
 * need no grant. The Player and the Narrator are not covered (their own switches
 * already gate them).
 */
declare(strict_types=1);

namespace Synth\Managers\Diary;

use Synth\Core\Entities\System\WaitDiaryConsent;

final class DiaryConsent
{
    /** @param object $db The runtime database handle; grant and revoke run in its withManagementTransaction(). */
    public function __construct(private readonly object $db)
    {
    }

    /**
     * Whether an automatic diary of this reason may be written for this NPC through this connector. Manual diaries always may.
     * Runs inside the caller's transaction.
     */
    public static function holds(int $npcId, string $reason, ?int $connectorId): bool
    {
        $scope = DiaryConsentScope::forReason($reason);
        if ($scope === null) {
            return true;
        }

        return $npcId > 0 && $connectorId !== null && $connectorId > 0 && WaitDiaryConsent::holds($npcId, $scope->value, $connectorId);
    }

    /**
     * What a grant would bind now, and whether one is stored and still valid.
     *
     * @return array{npc_id: int, npc_name: string, scope: string, granted: bool, granted_via: ?string,
     *     connector: ?array{id: int, label: ?string, driver: ?string, host: ?string, model: ?string}, consent_fingerprint: ?string}
     */
    public function status(int $npcId, DiaryConsentScope $scope): array
    {
        $author = $this->author($npcId);
        $connectorId = self::connectorFor($author);
        $destination = $connectorId === null ? null : WaitDiaryConsent::destination($npcId, $connectorId);
        $grant = WaitDiaryConsent::grantFor($npcId, $scope->value);

        return [
            'npc_id' => $npcId,
            'npc_name' => (string) $author['npc_name'],
            'scope' => $scope->value,
            'granted' => $connectorId !== null && WaitDiaryConsent::holds($npcId, $scope->value, $connectorId),
            'granted_via' => $grant['granted_via'] ?? null,
            'connector' => $destination === null ? null : [
                'id' => (int) $destination['connector_id'],
                'label' => $destination['label'],
                'driver' => $destination['driver'],
                'host' => self::host($destination['url']),
                'model' => $destination['model'],
            ],
            'consent_fingerprint' => $destination['digest'] ?? null,
        ];
    }

    /**
     * Records a grant for the destination the player reviewed. $consent must be exactly true.
     *
     * @return array<string, mixed> The status after the grant.
     */
    public function grant(int $npcId, DiaryConsentScope $scope, mixed $fingerprint, mixed $consent): array
    {
        if ($consent !== true || !is_string($fingerprint) || preg_match('/^[0-9a-f]{64}$/D', $fingerprint) !== 1) {
            throw new DiaryConsentRefused(DiaryConsentRefused::INVALID, 'A grant needs consent: true and the reviewed consent_fingerprint.');
        }
        $this->db->withManagementTransaction(function () use ($npcId, $scope, $fingerprint): void {
            $connectorId = self::connectorFor($this->author($npcId));
            if ($connectorId === null) {
                throw new DiaryConsentRefused(DiaryConsentRefused::NO_CONNECTOR, 'This NPC has no diary connector.');
            }
            if (!WaitDiaryConsent::grant($npcId, $scope->value, $connectorId, $fingerprint)) {
                throw new DiaryConsentRefused(DiaryConsentRefused::CHANGED, 'The diary destination changed since it was shown. Review it again.');
            }
        });

        return $this->status($npcId, $scope);
    }

    /**
     * Removes a grant. Revoking one that is not there changes nothing.
     *
     * @return array<string, mixed> The status after the revoke.
     */
    public function revoke(int $npcId, DiaryConsentScope $scope): array
    {
        $this->author($npcId);
        $this->db->withManagementTransaction(static fn (): bool => WaitDiaryConsent::revoke($npcId, $scope->value));

        return $this->status($npcId, $scope);
    }

    /** @return array<string, mixed> */
    private function author(int $npcId): array
    {
        $author = $npcId > 0 ? WaitDiaryConsent::author($npcId) : null;
        if ($author === null) {
            throw new DiaryConsentRefused(DiaryConsentRefused::NOT_FOUND, 'Unknown NPC.');
        }

        return $author;
    }

    /**
     * The connector an automatic diary of this NPC would use: the forced Player2 connector when that policy applies, else the
     * profile's diary connector, as synth_diary_prepare_npc picks it.
     *
     * @param array<string, mixed> $author
     */
    private static function connectorFor(array $author): ?int
    {
        require_once dirname(__DIR__, 2) . '/drivers/llm/Native/llm_randomizer.php';
        $id = (int) \LLMRandomizer::getConnectorIdForField(['diary_connector_id' => $author['diary_connector_id']], 'diary_connector_id');

        return $id > 0 ? $id : null;
    }

    private static function host(mixed $url): ?string
    {
        $host = is_string($url) ? parse_url($url, PHP_URL_HOST) : null;

        return is_string($host) && $host !== '' ? $host : null;
    }
}
