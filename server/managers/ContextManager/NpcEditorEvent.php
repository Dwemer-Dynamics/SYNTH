<?php

declare(strict_types=1);

namespace Synth\Managers\ContextManager;

use Closure;
use InvalidArgumentException;

/** The authenticated caller supplies the selected save and stored bindings, owner first. */
final class NpcEditorEvent
{
    /** The system entity supplies one atomic write on its session connection. */
    public function __construct(private readonly Closure $write)
    {
    }

    /** @param list<array{npc_id:int,actor_identity_id:int,runtime_actor_id?:string}> $recipients */
    public function create(array $scope, array $recipients, string $text): array
    {
        if (str_contains($text, "\0") || preg_match('//u', $text) !== 1) {
            throw new InvalidArgumentException('Invalid event text.');
        }
        $body = preg_replace('/^\s+|\s+$/uD', '', $text);
        if ($body === null || preg_match('/\A.{1,4000}\z/us', $body) !== 1) {
            throw new InvalidArgumentException('Invalid event length.');
        }
        $bindings = self::validate($scope, $recipients);
        $result = ($this->write)($scope, $bindings, $body, null);
        return $result + ['recipients' => array_keys($bindings), 'recipient_count' => count($bindings)];
    }

    public function remove(array $scope, array $owner, mixed $eventId): array
    {
        if (!is_int($eventId) || $eventId < 1) {
            throw new InvalidArgumentException('Invalid event id.');
        }
        return ($this->write)($scope, self::validate($scope, [$owner]), null, $eventId);
    }

    /** Reject aliases before acquiring locks. Preserve owner order independently of database order. */
    private static function validate(array $scope, array $recipients): array
    {
        foreach (['session_id', 'playthrough_id'] as $key) {
            if (!is_string($scope[$key] ?? null) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/D', $scope[$key])) {
                throw new InvalidArgumentException('Invalid save.');
            }
        }
        foreach (['generation', 'snapshot_sequence'] as $key) {
            if (!is_int($scope[$key] ?? null) || $scope[$key] < 1) {
                throw new InvalidArgumentException('Invalid snapshot.');
            }
        }
        if (!in_array($scope['runtime_variant'] ?? null, ['flat', 'vr'], true)
            || !array_is_list($recipients) || !$recipients || count($recipients) > 12) {
            throw new InvalidArgumentException('Invalid event selection.');
        }
        $bindings = $seen = [];
        foreach ($recipients as $row) {
            $npc = $row['npc_id'] ?? null;
            $actor = $row['actor_identity_id'] ?? null;
            $runtime = $row['runtime_actor_id'] ?? null;
            if (!is_int($npc) || $npc < 1 || !is_int($actor) || $actor < 1 || isset($seen[$npc]) || isset($bindings[$actor])
                || ($runtime !== null && (!is_string($runtime) || !preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D', $runtime)))) {
                throw new InvalidArgumentException('Invalid recipient.');
            }
            $seen[$npc] = true;
            $bindings[$actor] = ['npc_id' => $npc, 'runtime_actor_id' => $runtime];
        }
        return $bindings;
    }
}
