<?php

// One row of core_relationship_revision as pages and managers see it, copied out of the mapped row so changing it never touches the database.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\RelationshipRevisionDao;
use Synth\Core\Entities\Base\AbstractRelationshipRevision;

/** One row of core_relationship_revision. */
final class RelationshipRevision extends AbstractRelationshipRevision
{
    use CopiesMappedEntity;

    /** Copies a loaded row into an untracked system object. */
    public static function fromMapped(AbstractRelationshipRevision $mapped): self
    {
        return self::copyOf($mapped);
    }

    /**
     * The Relationship Logs page: revisions newest first, each as before and after state with the reason the evaluator
     * gave (details.note, best, worst). Read-only. $kind is 'dialogue', 'npc' or '' (both).
     *
     * @return array{total: int, last_hour: int, items: list<array<string, mixed>>}
     */
    public static function changeLog(string $kind, int $limit, int $offset): array
    {
        $log = RelationshipRevisionDao::current()->changeLog($kind, $limit, $offset);
        $number = static fn (mixed $value): ?int => $value === null ? null : (int) $value;
        $log['items'] = array_map(static function (array $row) use ($number): array {
            $details = is_string($row['details'] ?? null) ? json_decode($row['details'], true) : null;
            $details = is_array($details) ? $details : [];

            return [
                'id' => (int) $row['history_event_id'],
                'recorded_at' => (string) $row['recorded_at'],
                'playthrough_id' => (string) $row['playthrough_id'],
                'kind' => in_array($row['npc_interaction'], [true, 't', 1, '1'], true) ? 'npc' : 'dialogue',
                'actor' => $row['actor_name'] ?? $row['actor_form_id'],
                'subject' => $row['subject_name'] ?? $row['subject_form_id'],
                'before_affinity' => $number($row['before_affinity']),
                'before_type' => $row['before_type'],
                'after_affinity' => $number($row['after_affinity']),
                'after_type' => $row['after_type'],
                'note' => is_string($details['note'] ?? null) ? $details['note'] : null,
                'best' => is_string($details['best'] ?? null) ? $details['best'] : null,
                'worst' => is_string($details['worst'] ?? null) ? $details['worst'] : null,
            ];
        }, $log['items']);

        return $log;
    }
}
