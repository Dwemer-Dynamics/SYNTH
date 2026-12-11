<?php

// PendingReferences: attaches DeferredReferences to real context events (core_context_event.context_metadata) and resolves
// them later (docs/RUNTIME-ACTORS.md, section 4.2). A context snapshot whose target or audience names a runtime actor the
// server has not registered yet stores that reference as pending; when the actor registers, the events that named it are
// rewritten with the resolved character and the entry is removed. Database only: the caller owns the transaction, and no
// network or model call happens here. An unresolved reference never rejects the request that carried it.

declare(strict_types=1);

namespace Synth\Managers\ReferenceResolver;

use Synth\Core\DbManager\Dao\ContextEventDao;

/** Records and resolves the deferred references of context events. */
final class PendingReferences
{
    public const RESOLVED_KEY = 'resolved_references';
    /** How many events one registration rewrites at most (newest first); older pending entries stay until a later pass. */
    public const MAX_EVENTS_PER_PASS = 256;

    public function __construct(private readonly ContextEventDao $events, private readonly ReferenceResolver $resolver)
    {
    }

    /**
     * The context metadata a new context event starts with: its typed runtime-actor references (target and audience) that do
     * not resolve yet, bounded per event and per playthrough, and the ones that already resolve. Placed references are not
     * deferred: placed actors are still registered through the legacy identity path, which resolves them on its own.
     *
     * @param array<string, mixed> $payload the validated context payload
     * @return array<string, mixed> empty when there is nothing to record
     */
    public function forContext(string $playthroughId, array $payload): array
    {
        $pending = [];
        $resolved = [];
        foreach (self::runtimeReferences($payload) as [$role, $reference]) {
            $result = $this->resolver->resolve($playthroughId, self::lookup($reference), null);
            $entry = ['role' => $role, 'reference_type' => 'runtime_actor', 'rid' => self::rid($reference['form_id']),
                'runtime_actor_id' => strtolower($reference['runtime_actor_id'])];
            if ($result->status === Resolution::RESOLVED && $result->characterId !== null) {
                $resolved[] = $entry + ['character_id' => $result->characterId];
            } elseif ($result->status === Resolution::UNRESOLVED) {
                $pending[] = $entry + ['reason' => (string) $result->reason];
            }
        }
        $metadata = $resolved === [] ? [] : [self::RESOLVED_KEY => array_slice($resolved, 0, DeferredReferences::MAX_PER_EVENT)];
        if ($pending === []) {
            return $metadata;
        }
        if ($this->events->pendingReferenceCount($playthroughId) + count($pending) > DeferredReferences::MAX_PER_PLAYTHROUGH) {
            return $metadata + [DeferredReferences::OVERFLOW_KEY => true];
        }

        return DeferredReferences::add($metadata, $pending);
    }

    /**
     * Resolves the pending references to one runtime actor, now that it is registered. Called inside the registering
     * transaction. Returns how many references were resolved.
     */
    public function resolveRuntimeActor(string $playthroughId, string $runtimeActorId): int
    {
        $id = strtolower($runtimeActorId);
        $count = 0;
        foreach ($this->events->pendingReferencesMatching($playthroughId, ['runtime_actor_id' => $id], self::MAX_EVENTS_PER_PASS) as $rowid => $metadata) {
            $outcome = DeferredReferences::resolve($metadata, function (array $entry) use ($playthroughId, $id): Resolution {
                if (($entry['runtime_actor_id'] ?? null) !== $id) {
                    return Resolution::unresolved((string) ($entry['reason'] ?? 'runtime_actor_unregistered'));
                }
                $result = $this->resolver->resolve($playthroughId, ['reference_kind' => 'runtime_actor', 'runtime_actor_id' => $id,
                    'form_id' => (string) ($entry['rid'] ?? '')], null);

                // A stale (retired or replaced) id stays pending under its new reason; it never resolves to another actor.
                return $result->status === Resolution::REJECTED ? Resolution::unresolved('invalid_identity') : $result;
            });
            $count += $this->store($rowid, $outcome);
        }

        return $count;
    }

    /**
     * Resolves pending placed references to plugins a new manifest added (pending entries that carry a plugin). Called
     * inside the manifest's transaction. Returns how many references were resolved.
     *
     * @param list<string> $added plugin file names
     */
    public function resolveAddedPlugins(string $playthroughId, array $added, PluginManifest $manifest): int
    {
        $count = 0;
        foreach ($added as $plugin) {
            $plugin = strtolower($plugin);
            foreach ($this->events->pendingReferencesMatching($playthroughId, ['plugin' => $plugin], self::MAX_EVENTS_PER_PASS) as $rowid => $metadata) {
                $outcome = DeferredReferences::resolve($metadata, function (array $entry) use ($plugin, $manifest): Resolution {
                    $rid = (string) ($entry['rid'] ?? '');
                    if (($entry['plugin'] ?? null) !== $plugin || ($entry['reference_type'] ?? null) !== 'placed' || strlen($rid) !== 8) {
                        return Resolution::unresolved((string) ($entry['reason'] ?? 'unknown_plugin_prefix'));
                    }
                    $local = str_starts_with($rid, 'fe') ? '000'.substr($rid, 5, 3) : substr($rid, 2, 6);

                    return $this->resolver->resolvePlaced($plugin, $local, $manifest);
                });
                $count += $this->store($rowid, $outcome);
            }
        }

        return $count;
    }

    /**
     * Writes one event's metadata after a resolution pass; returns how many entries resolved.
     *
     * @param array{metadata: array<string, mixed>, resolved: list<array{entry: array<string, mixed>, character_id: int}>} $outcome
     */
    private function store(int $rowid, array $outcome): int
    {
        if ($outcome['resolved'] === []) {
            return 0;
        }
        $metadata = $outcome['metadata'];
        $done = is_array($metadata[self::RESOLVED_KEY] ?? null) ? array_values($metadata[self::RESOLVED_KEY]) : [];
        foreach ($outcome['resolved'] as $item) {
            $entry = array_diff_key($item['entry'], ['reason' => true]);
            $done[] = $entry + ['character_id' => $item['character_id']];
        }
        $metadata[self::RESOLVED_KEY] = array_slice($done, -DeferredReferences::MAX_PER_EVENT);
        $this->events->setContextMetadata($rowid, $metadata);

        return count($outcome['resolved']);
    }

    /**
     * The typed runtime-actor references of a context payload, as [role, reference] pairs (target first, then audience).
     *
     * @return list<array{0: string, 1: array<string, mixed>}>
     */
    private static function runtimeReferences(array $payload): array
    {
        $found = [];
        $candidates = [];
        if (is_array($payload['target'] ?? null)) {
            $candidates[] = ['target', $payload['target']];
        }
        foreach (is_array($payload['audience'] ?? null) ? $payload['audience'] : [] as $member) {
            if (is_array($member)) {
                $candidates[] = ['audience', $member];
            }
        }
        foreach ($candidates as [$role, $reference]) {
            if (($reference['reference_kind'] ?? null) === 'runtime_actor' && is_string($reference['runtime_actor_id'] ?? null)
                && is_string($reference['form_id'] ?? null)) {
                $found[] = [$role, $reference];
            }
        }

        return $found;
    }

    /**
     * The lookup form of a wire reference. origin_plugin is wire filler for runtime actors (the server never uses it to find
     * one: the runtime actor id alone decides), so it is not passed on.
     *
     * @return array<string, mixed>
     */
    private static function lookup(array $reference): array
    {
        return ['reference_kind' => 'runtime_actor', 'runtime_actor_id' => $reference['runtime_actor_id'], 'form_id' => $reference['form_id']];
    }

    private static function rid(string $formId): string
    {
        return strtolower(preg_replace('/^0x/i', '', $formId) ?? '');
    }
}
