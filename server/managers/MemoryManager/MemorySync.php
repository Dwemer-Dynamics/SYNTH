<?php

/**
 * Memory admin actions that hand work to the memory workers instead of doing it in the request.
 *
 * - status(): what the memory chain still has to do (diaries not yet copied to the
 *   legacy store, rows without an embedding).
 * - syncNow(): wakes the memory chain (memory-context, memory-sources,
 *   memory-embedding, middleterm) so it runs on the supervisor's next tick.
 * - rebuildLegacyDigest(): removes a legacy NPC's middle-term digest and wakes
 *   middleterm, whose legacy pass writes it again from the active summaries.
 * - planNativeDigest() and rebuildNativeDigest(): review and approve the existing
 *   middle-term regeneration plan of one saved narrative. Approval only records the
 *   intent; the middleterm worker rebuilds it after the next saved snapshot.
 *
 * No LLM or provider call happens here. Every rebuild writes one audit row.
 */
declare(strict_types=1);

namespace Synth\Managers\MemoryManager;

use Synth\Core\Entities\System\DiaryResult;
use Synth\Core\Entities\System\MemoryEditAudit;
use Synth\Core\Entities\System\MemorySummary;
use Synth\Core\Entities\System\Npc;
use Synth\Workers\Supervisor\WorkerWake;

final class MemorySync
{
    public const CHAIN = ['memory-context', 'memory-sources', 'memory-embedding', 'middleterm'];

    private readonly WorkerWake $wake;

    /**
     * @param object $db The runtime database handle (\Synth\Bootstrap::db()).
     * @param string $channel 'web' or 'cli', recorded with each rebuild.
     */
    public function __construct(private readonly object $db, private readonly string $channel = 'web', private readonly ?string $remoteAddr = null, ?WorkerWake $wake = null)
    {
        if (!in_array($channel, ['web', 'cli'], true)) {
            throw new \InvalidArgumentException('Unknown edit channel.');
        }
        $this->wake = $wake ?? new WorkerWake();
    }

    /**
     * Counts what the memory chain still has to do. Reads only.
     *
     * @return array{uncopied_diaries: int, missing_embeddings: int}
     */
    public function status(): array
    {
        return [
            'uncopied_diaries' => DiaryResult::countUncopiedToMemory(),
            'missing_embeddings' => MemorySummary::countMissingEmbeddings() + DiaryResult::countMissingEmbeddings(),
        ];
    }

    /**
     * Wakes every worker of the memory chain; returns the ones signalled.
     *
     * @return list<string>
     */
    public function syncNow(): array
    {
        return array_values(array_filter(self::CHAIN, fn (string $worker): bool => $this->wake->signal($worker)));
    }

    /**
     * Removes one legacy NPC's middle-term digest and wakes middleterm to write it again from the active summaries.
     *
     * @return array{audit_id: ?int, rebuilt: bool}
     */
    public function rebuildLegacyDigest(string $npcName): array
    {
        $npcName = trim($npcName);
        if ($npcName === '' || !mb_check_encoding($npcName, 'UTF-8') || mb_strlen($npcName, 'UTF-8') > 128) {
            throw new MemoryEditRefused(MemoryEditRefused::INVALID, 'Choose an NPC.');
        }
        $result = $this->db->withManagementTransaction(function () use ($npcName): array {
            $taken = Npc::takeLegacyMiddletermDigest($npcName);
            if ($taken === null) {
                throw new MemoryEditRefused(MemoryEditRefused::NOT_FOUND, 'No legacy NPC has this name.');
            }
            if ($taken['digest'] === null) {
                return ['audit_id' => null, 'rebuilt' => true];
            }
            $id = (int) $taken['id'];
            $digest = json_decode($taken['digest'], true, 64, JSON_THROW_ON_ERROR);
            $auditId = MemoryEditAudit::record($this->channel, $this->remoteAddr, 'digest.rebuild', 'digest', [$id],
                self::json([$id => ['kind' => 'legacy', 'npc_name' => $npcName, 'middle_term_memory' => $digest]]),
                self::json([$id => ['kind' => 'legacy', 'npc_name' => $npcName, 'middle_term_memory' => null]]));

            return ['audit_id' => $auditId, 'rebuilt' => true];
        });
        $this->wake->signal('middleterm');

        return $result;
    }

    /**
     * Reviews the regeneration plan of one saved narrative; writes nothing.
     *
     * @param array<string, mixed> $scope session_id, generation, context_sequence, actor_identity_id and narrative_id.
     * @return array<string, mixed> The plan: status, target, and plan_sha256 when ready.
     */
    public function planNativeDigest(array $scope): array
    {
        self::loadNative();
        try {
            return \synth_middleterm_regeneration_preview($this->db, $scope);
        } catch (\InvalidArgumentException) {
            throw new MemoryEditRefused(MemoryEditRefused::INVALID, 'The saved narrative scope is not valid.');
        } catch (\OutOfBoundsException) {
            throw new MemoryEditRefused(MemoryEditRefused::NOT_FOUND, 'The saved narrative is not available in this scope.');
        }
    }

    /**
     * Approves a reviewed regeneration plan and wakes middleterm. The approval is recorded once per token; the rebuild itself waits
     * for the next saved snapshot.
     *
     * @param array<string, mixed> $input The scope plus expected_revision, expected_plan_sha256 and approval_token.
     * @return array{audit_id: ?int, approval_id: mixed, availability: string}
     */
    public function rebuildNativeDigest(array $input): array
    {
        self::loadNative();
        try {
            $approval = \synth_middleterm_approve_regeneration($this->db, $input);
        } catch (\InvalidArgumentException) {
            throw new MemoryEditRefused(MemoryEditRefused::INVALID, 'The approval is not valid.');
        } catch (\OutOfBoundsException) {
            throw new MemoryEditRefused(MemoryEditRefused::NOT_FOUND, 'The saved narrative is not available in this scope.');
        } catch (\LogicException) {
            throw new MemoryEditRefused(MemoryEditRefused::CONFLICT, 'The plan changed or narrative rebuilding is off for this NPC. Review it again.');
        }
        $auditId = null;
        if (!$approval['replayed']) {
            $narrativeId = (int) $input['narrative_id'];
            $auditId = $this->db->withManagementTransaction(fn (): int => MemoryEditAudit::record($this->channel, $this->remoteAddr,
                'digest.rebuild', 'digest', [$narrativeId],
                self::json([$narrativeId => ['kind' => 'native', 'actor_identity_id' => (string) $input['actor_identity_id'],
                    'control_revision' => (string) $input['expected_revision'], 'plan_sha256' => (string) $input['expected_plan_sha256']]]),
                self::json([$narrativeId => ['kind' => 'native', 'approval_id' => (string) $approval['approval_id'],
                    'availability' => (string) $approval['availability']]])));
        }
        $this->wake->signal('middleterm');

        return ['audit_id' => $auditId, 'approval_id' => $approval['approval_id'], 'availability' => (string) $approval['availability']];
    }

    private static function loadNative(): void
    {
        require_once __DIR__ . '/Native/synth_middleterm_approval.php';
    }

    /** @param array<int, array<string, mixed>> $state */
    private static function json(array $state): string
    {
        return json_encode((object) $state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }
}
