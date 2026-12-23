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
 * ask approvedDispatch() before they freeze an input or call a provider. Without a grant the
 * outcome is no_consent: no row is written and no provider is called. Manual diaries
 * need no grant. The Player and the Narrator are not covered (their own switches
 * already gate them).
 */
declare(strict_types=1);

namespace Synth\Managers\Diary;

use Synth\Core\DbManager\Connectors\DiaryDispatch;
use Synth\Managers\ConfigManager\ConfigManager;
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
        return $reason === 'manual' || self::approvedDispatch($npcId, $reason, $connectorId) !== null;
    }

    // The caller has verified and locked the author. Do not run cooldown or pending-job admission again.
    public static function enabledForJob(array $npc, string $reason): bool
    {
        if (isset($npc['profile_id'])) {
            WaitDiaryConsent::lockProfile((int) $npc['profile_id']);
        }
        return self::enabled(WaitDiaryConsent::author((int) $npc['id']), $reason);
    }

    // Resolve current NPC overrides and inherited settings without admitting another job.
    private static function enabled(?array $author, string $reason): bool
    {
        require_once dirname(__DIR__) . '/MemoryManager/Native/synth_diary_config.php';
        return $author !== null && \synth_diary_resolve_automation('npc', $reason, $author, $author, [])['enabled'];
    }

    // Re-select locally under lock after the idle transport check, including for restored checkpoints.
    public static function requirePublication(array $npc, string $reason, ?DiaryDispatch $dispatch, mixed $fingerprint): void
    {
        $scope = DiaryConsentScope::forReason($reason);
        $id = (int) $npc['id'];
        if ($scope !== null && $dispatch?->matchesGrant($fingerprint) && self::enabledForJob($npc, $reason)) {
            $config = ConfigManager::shared();
            $config->getManyForShare('general', ['CORE_CONNECTOR_DIARY']);
            $config->getManyForShare('conf', ['PLAYER2_FORCE_ALL_LLM', 'PLAYER2_FORCE_CONNECTOR_ID']);
            [$current] = self::connectorFor(WaitDiaryConsent::author($id));
            if ($current === (int) $dispatch->connector()['id'] && $dispatch->lockForPublication($id, $scope->value)) {
                return;
            }
        }
        throw new DiaryConsentRefused(DiaryConsentRefused::CHANGED, 'Diary approval changed.');
    }

    /** Check the selected destination now and again at the driver's send boundary. Automatic NPCs only. */
    public static function approvedDispatch(int $npcId, string $reason, ?int $connectorId, bool $job = false): ?DiaryDispatch
    {
        $scope = DiaryConsentScope::forReason($reason);
        if ($scope === null || $npcId < 1 || $connectorId === null || $connectorId < 1) {
            return null;
        }
        // A queued job must still target the selected connector, even after a global setting change.
        $author = WaitDiaryConsent::author($npcId);
        if ($author === null) {
            return null;
        }
        [$current, $source] = self::connectorFor($author);
        if ($current !== $connectorId) {
            return null;
        }
        return WaitDiaryConsent::approvedDispatch($npcId, $scope->value, $connectorId, $source === 'global',
            static function () use ($npcId, $reason, $connectorId, $job): ?DiaryDispatch {
                $live = self::approvedDispatch($npcId, $reason, $connectorId, $job);
                return $job && !self::enabled(WaitDiaryConsent::author($npcId), $reason) ? null : $live;
            });
    }

    /**
     * What a grant would bind now, and whether one is stored and still valid.
     *
     * @return array{npc_id: int, npc_name: string, scope: string, granted: bool, granted_via: ?string,
     *     connector: ?array<string,mixed>, consent_fingerprint: ?string}
     */
    public function status(int $npcId, DiaryConsentScope $scope): array
    {
        $author = $this->author($npcId);
        [$connectorId, $source] = self::connectorFor($author);
        $grant = WaitDiaryConsent::grantFor($npcId, $scope->value);
        $destination = $connectorId === null ? null : WaitDiaryConsent::destination($npcId, $connectorId, $source === 'global',
            (int) ($grant['connector_id'] ?? 0) === $connectorId ? $grant['destination_digest'] : null);

        return [
            'npc_id' => $npcId,
            'npc_name' => (string) $author['npc_name'],
            'scope' => $scope->value,
            'granted' => $destination['granted'] ?? false,
            'granted_via' => $grant['granted_via'] ?? null,
            'connector' => $destination === null ? null : [
                'id' => (int) $destination['connector_id'],
                'source' => $source,
                'label' => $destination['label'],
                'driver' => $destination['driver'],
                'host' => self::host($destination['url']),
                'origin' => $destination['url'],
                'account' => $destination['account'],
                'provider' => $destination['provider'],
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
            [$connectorId, $source] = self::connectorFor($this->author($npcId));
            if ($connectorId === null) {
                throw new DiaryConsentRefused(DiaryConsentRefused::NO_CONNECTOR, 'This NPC has no diary connector.');
            }
            if (!WaitDiaryConsent::grant($npcId, $scope->value, $connectorId, $fingerprint, $source === 'global')) {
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

    /** @return array{0: ?int, 1: string} A broken choice has no grantable destination. */
    private static function connectorFor(array $author): array
    {
        try {
            [$id, $source] = DiaryConnector::npc(isset($author['profile_id']) ? $author : []);
        } catch (\LogicException) {
            return [null, 'none'];
        }

        return [$id > 0 ? $id : null, $source];
    }

    private static function host(mixed $url): ?string
    {
        $host = is_string($url) ? parse_url($url, PHP_URL_HOST) : null;

        return is_string($host) && $host !== '' ? $host : null;
    }
}
