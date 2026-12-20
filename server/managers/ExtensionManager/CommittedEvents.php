<?php

// Project committed changes onto identifiers only. Never queue source rows or model content.
declare(strict_types=1);

namespace Synth\Managers\ExtensionManager;

final class CommittedEvents {
    /** Only announce a newly inserted receipt for a public, scoped action. */
    public static function action(object $db, string $playthrough, string $id, string $code, string $outcome, bool $public): void {
        try {
            if (!$public || $playthrough === '' || $id === '' || !$db->isTransactionIdle()) {
                return;
            }
            ExtensionManager::publish(Hooks::CORE_ACTION_COMPLETED, [
                'playthrough_id' => $playthrough, 'action_id' => $id, 'action' => $code, 'outcome' => $outcome,
            ]);
        } catch (\Throwable) {
            // Losing an observation cannot prevent the original action from finishing.
        }
    }

    /** Both dashboard edit paths use the same locked row and profile history transaction. */
    public static function editNpc(int $id, \Closure $write): mixed {
        $result = \Synth\Core\Entities\System\NpcProfileRevision::recordedEdit($id, $write, $change);
        if ($change !== null) {
            ExtensionManager::publish(Hooks::NPC_SAVED, $change);
        }
        return $result;
    }

    /** The native lock can surround several writes, including a worker's final lease check. */
    public static function stored(object $db, string $kind, string $playthrough, int $id): void {
        if ($playthrough === '' || $id < 1 || !method_exists($db, 'afterNativeCommit')) {
            return;
        }
        $hook = match ($kind) {
            'summary', 'narrative' => Hooks::MEMORY_RECORDED,
            'diary' => Hooks::DIARY_PUBLISHED,
            'relationship' => Hooks::RELATIONSHIP_SETTLED,
        };
        $payload = ['playthrough_id' => $playthrough, 'id' => $id];
        if ($hook === Hooks::MEMORY_RECORDED) {
            $payload['kind'] = $kind;
        }
        $db->afterNativeCommit(static fn () => ExtensionManager::publish($hook, $payload));
    }
}
