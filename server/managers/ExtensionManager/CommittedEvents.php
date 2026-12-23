<?php

// Project committed changes onto identifiers only. Never queue source rows or model content.
declare(strict_types=1);

namespace Synth\Managers\ExtensionManager;

final class CommittedEvents {
    /** Only announce a newly inserted receipt for a public, scoped action. */
    public static function action(object $db, string $playthrough, string $id, string $code, string $outcome, bool $public, string $actor = ''): void {
        try {
            if (!$public || $playthrough === '' || $id === '' || !$db->isTransactionIdle()) {
                return;
            }
            ExtensionManager::publish(Hooks::CORE_ACTION_COMPLETED, [
                'playthrough_id' => $playthrough, 'action_id' => $id, 'action' => $code, 'outcome' => $outcome,
            ]);
            $npc = $actor === '' ? null : \Synth\Core\Entities\System\AutomationFeed::npcsNamed($playthrough, $actor, 1)[0] ?? null;
            \Synth\Managers\AutomationManager\Scripts::happened($playthrough, 'event', ['type' => 'npc.action',
                'fields' => ['action' => $code, 'outcome' => $outcome], 'actors' => $npc === null || strcasecmp($npc['name'], $actor) !== 0 ? []
                    : [['npc' => $npc['id'], 'name' => $npc['name'], 'role' => 'actor']]]);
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
        $db->afterNativeCommit(static function () use ($hook, $payload, $kind, $playthrough, $id): void {
            ExtensionManager::publish($hook, $payload);
            \Synth\Managers\AutomationManager\Scripts::happened($playthrough,
                in_array($kind, ['summary', 'narrative'], true) ? 'memory' : $kind, ['kind' => $kind, 'id' => $id]);
        });
    }
}
