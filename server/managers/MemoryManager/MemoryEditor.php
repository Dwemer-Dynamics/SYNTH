<?php

/**
 * Forgets, restores, edits and undoes memories, writing one core_memory_edit_audit row per change.
 *
 * Two stores:
 * - legacy: core_memory rows (summaries and diary copies) shown on the Memories page.
 *   Forget, restore and text edits (summary, tags, companions).
 * - native: core_memory_summary rows. Forget and restore only. A forgotten summary
 *   stays in its batch chain, so later summaries remain valid, but recall and new
 *   middle-term digests leave it out.
 *
 * Forgetting is soft: the row stays, so the worker that made it never writes it
 * again. Every change compares and raises the row's revision, so a stale page or a
 * second admin cannot overwrite a newer change. Each call is one management
 * transaction; a refusal (MemoryEditRefused) writes nothing.
 */
declare(strict_types=1);

namespace Synth\Managers\MemoryManager;

use Synth\Core\Entities\System\Memory;
use Synth\Core\Entities\System\MemoryEditAudit;
use Synth\Core\Entities\System\MemorySummary;

final class MemoryEditor
{
    public const STORES = ['legacy', 'native'];
    public const MAX_TARGETS = 200;
    /** The words Delete all memory summaries must be sent with. */
    public const DELETE_SUMMARIES_PHRASE = 'DELETE ALL MEMORY SUMMARIES';
    private const LEGACY_FIELDS = ['summary' => 20000, 'tags' => 2000, 'companions' => 2000];

    /**
     * @param object $db The runtime database handle (\Synth\Bootstrap::db()); every call runs in its withManagementTransaction().
     * @param string $channel 'web', 'cli' or 'mcp' (the MCP adapter), recorded with each change.
     */
    public function __construct(private readonly object $db, private readonly string $channel = 'web', private readonly ?string $remoteAddr = null)
    {
        if (!in_array($channel, ['web', 'cli', 'mcp'], true)) {
            throw new \InvalidArgumentException('Unknown edit channel.');
        }
    }

    /**
     * Marks memories forgotten. Rows already forgotten are left alone.
     *
     * @param list<mixed> $ids
     * @return array{audit_id: ?int, changed: int}
     */
    public function forget(string $store, array $ids): array
    {
        return $this->setStatus($store, $ids, 'forgotten', 'forget');
    }

    /**
     * Makes forgotten memories active again. Rows already active are left alone.
     *
     * @param list<mixed> $ids
     * @return array{audit_id: ?int, changed: int}
     */
    public function restore(string $store, array $ids): array
    {
        return $this->setStatus($store, $ids, 'active', 'restore');
    }

    /**
     * Changes the text fields of one legacy memory while its revision is still $expectedRevision.
     *
     * @param array<string, mixed> $fields Any of summary, tags and companions.
     * @return array{audit_id: int, revision: int}
     */
    public function edit(int $rowid, int $expectedRevision, array $fields): array
    {
        if ($rowid < 1 || $expectedRevision < 0 || $fields === [] || array_diff_key($fields, self::LEGACY_FIELDS) !== []) {
            throw new MemoryEditRefused(MemoryEditRefused::INVALID, 'Only summary, tags and companions can be edited.');
        }
        foreach ($fields as $name => $value) {
            if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value, 'UTF-8') > self::LEGACY_FIELDS[$name]) {
                throw new MemoryEditRefused(MemoryEditRefused::INVALID, "The {$name} field is not valid text.");
            }
        }
        if (isset($fields['summary']) && trim($fields['summary']) === '') {
            throw new MemoryEditRefused(MemoryEditRefused::INVALID, 'A memory cannot be emptied; forget it instead.');
        }

        return $this->transaction(function () use ($rowid, $expectedRevision, $fields): array {
            $rows = Memory::lockEditable([$rowid]);
            if ($rows === []) {
                throw new MemoryEditRefused(MemoryEditRefused::NOT_FOUND, 'The memory no longer exists.');
            }
            $row = $rows[0];
            if ((int) $row['revision'] !== $expectedRevision) {
                throw new MemoryEditRefused(MemoryEditRefused::CONFLICT, 'The memory changed since it was loaded. Reload and try again.');
            }
            $next = array_merge(self::legacyState($row), $fields);
            $this->writeLegacy($rowid, (int) $row['revision'], $next);
            $after = $next + ['revision' => (int) $row['revision'] + 1];
            $auditId = MemoryEditAudit::record($this->channel, $this->remoteAddr, 'edit', 'legacy', [$rowid],
                self::json([$rowid => self::legacyState($row) + ['revision' => (int) $row['revision']]]), self::json([$rowid => $after]));

            return ['audit_id' => $auditId, 'revision' => $after['revision']];
        });
    }

    /**
     * Reverts one recorded edit, forget or restore, while every row it touched still holds exactly what that change wrote.
     *
     * @return array{audit_id: int, changed: int}
     */
    public function undo(int $auditId): array
    {
        if ($auditId < 1) {
            throw new MemoryEditRefused(MemoryEditRefused::INVALID, 'Unknown change.');
        }

        return $this->transaction(function () use ($auditId): array {
            $entry = MemoryEditAudit::lockEntry($auditId);
            if ($entry === null) {
                throw new MemoryEditRefused(MemoryEditRefused::NOT_FOUND, 'Unknown change.');
            }
            if (!in_array($entry['action'], ['edit', 'forget', 'restore'], true) || !in_array($entry['store'], self::STORES, true)) {
                throw new MemoryEditRefused(MemoryEditRefused::UNSUPPORTED, 'This change cannot be undone.');
            }
            if ($entry['undone_by'] !== null) {
                throw new MemoryEditRefused(MemoryEditRefused::ALREADY_UNDONE, 'This change was already undone.');
            }
            $ids = array_map('intval', $entry['target_ids']);
            $rows = $entry['store'] === 'legacy' ? Memory::lockEditable($ids) : MemorySummary::lockEditable($ids);
            $byId = [];
            foreach ($rows as $row) {
                $byId[(int) ($row['rowid'] ?? $row['id'])] = $row;
            }
            $before = [];
            $after = [];
            foreach ($ids as $id) {
                $was = $entry['after_state'][(string) $id] ?? null;
                $restore = $entry['before_state'][(string) $id] ?? null;
                $row = $byId[$id] ?? null;
                if (!is_array($was) || !is_array($restore)) {
                    throw new MemoryEditRefused(MemoryEditRefused::UNSUPPORTED, 'This change cannot be undone.');
                }
                if ($row === null || (int) $row['revision'] !== (int) $was['revision']) {
                    throw new MemoryEditRefused(MemoryEditRefused::CONFLICT, 'A memory changed again after this change. Undo the later change first.');
                }
                $revision = (int) $row['revision'];
                if ($entry['store'] === 'legacy') {
                    $next = array_merge(self::legacyState($row), array_intersect_key($restore, self::legacyState($row)));
                    $this->writeLegacy($id, $revision, $next);
                    $before[$id] = self::legacyState($row) + ['revision' => $revision];
                    $after[$id] = $next + ['revision' => $revision + 1];
                } else {
                    $status = self::status($restore['status'] ?? null);
                    if (!MemorySummary::writeStatus($id, $revision, $status)) {
                        throw new MemoryEditRefused(MemoryEditRefused::CONFLICT, 'A memory changed during the undo. Try again.');
                    }
                    $before[$id] = ['status' => $row['status'], 'revision' => $revision];
                    $after[$id] = ['status' => $status, 'revision' => $revision + 1];
                }
            }
            $undoId = MemoryEditAudit::record($this->channel, $this->remoteAddr, 'undo', $entry['store'], $ids, self::json($before), self::json($after), $auditId);
            if (!MemoryEditAudit::markUndone($auditId, $undoId)) {
                throw new MemoryEditRefused(MemoryEditRefused::ALREADY_UNDONE, 'This change was already undone.');
            }

            return ['audit_id' => $undoId, 'changed' => count($ids)];
        });
    }

    /**
     * The newest recorded changes, without remote addresses or memory text.
     *
     * @return list<array<string, mixed>>
     */
    public function history(int $limit = 50, ?int $beforeId = null): array
    {
        return MemoryEditAudit::recent($limit, $beforeId);
    }

    /**
     * @param list<mixed> $ids
     * @return array{audit_id: ?int, changed: int}
     */
    private function setStatus(string $store, array $ids, string $status, string $action): array
    {
        if (!in_array($store, self::STORES, true)) {
            throw new MemoryEditRefused(MemoryEditRefused::INVALID, 'Unknown memory store.');
        }
        $ids = self::ids($ids);

        return $this->transaction(function () use ($store, $ids, $status, $action): array {
            $rows = $store === 'legacy' ? Memory::lockEditable($ids) : MemorySummary::lockEditable($ids);
            if (count($rows) !== count($ids)) {
                throw new MemoryEditRefused(MemoryEditRefused::NOT_FOUND, 'One or more memories no longer exist.');
            }
            $before = [];
            $after = [];
            foreach ($rows as $row) {
                if ($row['status'] === $status) {
                    continue;
                }
                $id = (int) ($row['rowid'] ?? $row['id']);
                $revision = (int) $row['revision'];
                if ($store === 'legacy') {
                    $this->writeLegacy($id, $revision, ['status' => $status] + self::legacyState($row));
                } elseif (!MemorySummary::writeStatus($id, $revision, $status)) {
                    throw new MemoryEditRefused(MemoryEditRefused::CONFLICT, 'A memory changed during the update. Try again.');
                }
                $before[$id] = ['status' => $row['status'], 'revision' => $revision];
                $after[$id] = ['status' => $status, 'revision' => $revision + 1];
            }
            if ($before === []) {
                return ['audit_id' => null, 'changed' => 0];
            }
            $auditId = MemoryEditAudit::record($this->channel, $this->remoteAddr, $action, $store, array_keys($before), self::json($before), self::json($after));

            return ['audit_id' => $auditId, 'changed' => count($before)];
        });
    }

    /** @param array<string, mixed> $state status, summary, tags and companions */
    private function writeLegacy(int $rowid, int $revision, array $state): void
    {
        if (!Memory::writeEditable($rowid, $revision, self::status($state['status'] ?? null), $state['summary'], $state['tags'], $state['companions'])) {
            throw new MemoryEditRefused(MemoryEditRefused::CONFLICT, 'A memory changed during the update. Try again.');
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array{status: string, summary: ?string, tags: ?string, companions: ?string}
     */
    private static function legacyState(array $row): array
    {
        return ['status' => (string) $row['status'], 'summary' => $row['summary'], 'tags' => $row['tags'], 'companions' => $row['companions']];
    }

    private static function status(mixed $status): string
    {
        if ($status !== 'active' && $status !== 'forgotten') {
            throw new MemoryEditRefused(MemoryEditRefused::UNSUPPORTED, 'This change cannot be undone.');
        }

        return $status;
    }

    /**
     * Accepts 1 to 200 distinct positive integer ids (numbers or digit strings), sorted.
     *
     * @param list<mixed> $ids
     * @return list<int>
     */
    private static function ids(array $ids): array
    {
        $out = [];
        foreach ($ids as $id) {
            if (is_string($id) && preg_match('/^[1-9][0-9]{0,17}$/D', $id) === 1) {
                $id = (int) $id;
            }
            if (!is_int($id) || $id < 1) {
                throw new MemoryEditRefused(MemoryEditRefused::INVALID, 'Memory ids must be positive integers.');
            }
            $out[$id] = $id;
        }
        if ($out === [] || count($out) > self::MAX_TARGETS) {
            throw new MemoryEditRefused(MemoryEditRefused::INVALID, 'Choose between 1 and ' . self::MAX_TARGETS . ' memories.');
        }
        ksort($out);

        return array_values($out);
    }

    /** @param array<int, array<string, mixed>> $state */
    private static function json(array $state): string
    {
        return json_encode((object) $state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    /**
     * @template T
     * @param callable(): T $work
     * @return T
     */
    private function transaction(callable $work): mixed
    {
        return $this->db->withManagementTransaction(static fn () => $work());
    }

    /**
     * Deletes every summary memory (source_type summary in core_memory). It is not audited and cannot be undone, so
     * $confirm must be DELETE_SUMMARIES_PHRASE.
     *
     * @return array{deleted: int}
     * @throws MemoryEditRefused When the phrase does not match.
     */
    public function deleteAllSummaries(string $confirm): array
    {
        if ($confirm !== self::DELETE_SUMMARIES_PHRASE) {
            throw new MemoryEditRefused(MemoryEditRefused::INVALID, 'Type ' . self::DELETE_SUMMARIES_PHRASE . ' to delete every memory summary.');
        }
        return ['deleted' => Memory::deleteAllSummaries()];
    }
}
