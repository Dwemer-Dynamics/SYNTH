<?php

// Reads and writes core_npc_profile_revision: each change of an NPC's authored profile text, with who made it, when, the
// fields it changed and the whole profile before and after. A change is recorded in the same transaction as the edit;
// recordChange() runs inside the caller's, withRecordedEdit() and revert() open their own on the shared session.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Synth\Core\Entities\Base\AbstractNpcProfileRevision;
use Synth\Core\Entities\System\NpcProfileRevision;

/** Profile versions of core_npc rows. */
final class NpcProfileRevisionDao
{
    use UsesEntityManager;

    /** One row by its primary key, or null. */
    public function find(int|string $revisionId): ?AbstractNpcProfileRevision
    {
        return $this->fresh()->find(AbstractNpcProfileRevision::class, $revisionId);
    }

    /** The witness of an NPC's current profile: 0 when nothing is recorded, otherwise its newest revision id. */
    public function witness(int $npcId): int
    {
        return (int) $this->connection()->fetchOne(
            'SELECT COALESCE(MAX(revision_id), 0) FROM public.core_npc_profile_revision WHERE npc_id = ?',
            [$npcId]
        );
    }

    /**
     * The retained changes of one NPC, newest first, at most the retention cap.
     *
     * @return list<array{revision_id: int, source: string, created_at: string, changed_fields: list<string>, before: array<string, ?string>, after: array<string, ?string>}>
     */
    public function listForNpc(int $npcId): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            'SELECT revision_id, source, created_at, changed_fields, before_profile, after_profile FROM public.core_npc_profile_revision '
            . 'WHERE npc_id = ? ORDER BY revision_id DESC LIMIT ' . NpcProfileRevision::RETENTION,
            [$npcId]
        );

        return array_map(static fn (array $row): array => [
            'revision_id' => (int) $row['revision_id'],
            'source' => (string) $row['source'],
            'created_at' => (new \DateTimeImmutable((string) $row['created_at']))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
            'changed_fields' => array_values(array_filter(self::decode($row['changed_fields']), 'is_string')),
            'before' => NpcProfileRevision::profileOf(self::decode($row['before_profile'])),
            'after' => NpcProfileRevision::profileOf(self::decode($row['after_profile'])),
        ], $rows);
    }

    /** The NPC's current allowlisted profile and lock flag, or null when the NPC does not exist. @return array{profile: array<string, ?string>, locked: bool}|null */
    public function currentProfile(int $npcId, bool $lock = false): ?array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT ' . implode(', ', NpcProfileRevision::FIELDS) . ', lock_profile FROM public.core_npc WHERE id = ?' . ($lock ? ' FOR UPDATE' : ''),
            [$npcId]
        );

        return $row === false ? null : ['profile' => NpcProfileRevision::profileOf($row), 'locked' => (int) ($row['lock_profile'] ?? 0) === 1];
    }

    /**
     * Records one change when an allowlisted field differs and drops the oldest rows past the retention cap. Runs inside
     * the caller's transaction, which holds the NPC row. Returns the new revision id, or null when nothing changed.
     *
     * @param array<string, mixed> $before the NPC row (or profile) before the write
     * @param array<string, mixed> $after the NPC row (or profile) after it
     */
    public function recordChange(int $npcId, string $source, array $before, array $after): ?int
    {
        if (!in_array($source, NpcProfileRevision::SOURCES, true)) {
            throw new \InvalidArgumentException('Unknown profile change source.');
        }
        $before = NpcProfileRevision::profileOf($before);
        $after = NpcProfileRevision::profileOf($after);
        $changed = NpcProfileRevision::changedFields($before, $after);
        if ($changed === []) {
            return null;
        }
        $json = static fn (array $value): string => json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $revisionId = (int) $this->connection()->fetchOne(
            'INSERT INTO public.core_npc_profile_revision (npc_id, source, changed_fields, before_profile, after_profile) '
            . 'VALUES (?, ?, CAST(? AS jsonb), CAST(? AS jsonb), CAST(? AS jsonb)) RETURNING revision_id',
            [$npcId, $source, $json($changed), $json($before), $json($after)]
        );
        // Keep the newest ids: the nested select is the oldest id that still fits, and older ids go.
        $this->connection()->executeStatement(
            'DELETE FROM public.core_npc_profile_revision WHERE npc_id = ? AND revision_id < ('
            . 'SELECT MIN(revision_id) FROM (SELECT revision_id FROM public.core_npc_profile_revision WHERE npc_id = ? '
            . 'ORDER BY revision_id DESC LIMIT ' . NpcProfileRevision::RETENTION . ') AS kept)',
            [$npcId, $npcId]
        );

        return $revisionId;
    }

    /**
     * Runs one write of an NPC in a transaction that locks its row first and records what the write changed. A missing
     * NPC runs the write alone, so it answers as it would without history.
     */
    public function withRecordedEdit(int $npcId, string $source, \Closure $write): mixed
    {
        return $this->inTransaction(function () use ($npcId, $source, $write): mixed {
            $before = $this->currentProfile($npcId, true);
            $result = $write();
            $after = $before === null ? null : $this->currentProfile($npcId);
            if ($before !== null && $after !== null) {
                $this->recordChange($npcId, $source, $before['profile'], $after['profile']);
            }

            return $result;
        });
    }

    /**
     * Puts back the profile an NPC had before one recorded change, while $expectedRevision is still the NPC's witness,
     * and records the revert as a change of its own. One transaction does both.
     *
     * @return array{outcome: 'reverted'|'unchanged'|'not_found'|'no_revision'|'locked'|'stale', revision: int}
     */
    public function revert(int $npcId, int $revisionId, int $expectedRevision): array
    {
        return $this->inTransaction(function () use ($npcId, $revisionId, $expectedRevision): array {
            $current = $this->currentProfile($npcId, true);
            if ($current === null) {
                return ['outcome' => 'not_found', 'revision' => 0];
            }
            $witness = $this->witness($npcId);
            if ($current['locked']) {
                return ['outcome' => 'locked', 'revision' => $witness];
            }
            if ($witness !== $expectedRevision) {
                return ['outcome' => 'stale', 'revision' => $witness];
            }
            $stored = $this->connection()->fetchOne(
                'SELECT before_profile FROM public.core_npc_profile_revision WHERE revision_id = ? AND npc_id = ?',
                [$revisionId, $npcId]
            );
            if ($stored === false) {
                return ['outcome' => 'no_revision', 'revision' => $witness];
            }
            $profile = NpcProfileRevision::profileOf(self::decode($stored));
            if (NpcProfileRevision::changedFields($current['profile'], $profile) === []) {
                return ['outcome' => 'unchanged', 'revision' => $witness];
            }
            // Column names come from the fixed allowlist; every value is bound.
            $this->connection()->executeStatement(
                'UPDATE public.core_npc SET ' . implode(', ', array_map(static fn (string $field): string => $field . ' = ?', NpcProfileRevision::FIELDS))
                . ' WHERE id = ?',
                [...array_values($profile), $npcId]
            );
            $this->recordChange($npcId, 'revert', $current['profile'], $profile);

            return ['outcome' => 'reverted', 'revision' => $this->witness($npcId)];
        });
    }

    /** A stored jsonb value as an array. @return array<mixed> */
    private static function decode(mixed $value): array
    {
        $decoded = is_string($value) ? json_decode($value, true) : $value;

        return is_array($decoded) ? $decoded : [];
    }
}
