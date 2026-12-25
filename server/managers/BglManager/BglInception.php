<?php

/**
 * Player-planted thoughts ("Plant a thought..." / Inception) for Background Life NPCs.
 *
 * Persisted in core_config_setting (scope = 'bgl_inception') so zero database schema migrations are required.
 * Planting a new thought marks any previously pending thought for the same NPC as 'cancelled', saves the new
 * thought as 'pending', and queues a Run now request so the next Background Life pass runs the NPC with it.
 */
declare(strict_types=1);

namespace Synth\Managers\BglManager;

use Synth\Core\DbManager\Database;
use Synth\Core\Entities\System\BglEnrollment;
use Synth\Core\Entities\System\BglLife;

final class BglInception
{
    public const MAX_LENGTH = 500;
    private const SCOPE = 'bgl_inception';
    private const MAX_HISTORY = 25;

    /**
     * Plants a thought for an enrolled NPC and queues an immediate Run now.
     *
     * @return array{thought: string, request_id: int, created: bool}|string Error code on refusal.
     */
    public static function plant(string $playthroughId, string $npcFormId, string $thought): array|string
    {
        $clean = trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/u', ' ', $thought));
        if ($clean === '' || mb_strlen($clean, 'UTF-8') > self::MAX_LENGTH) {
            return 'bad_thought';
        }
        $run = BglInnerLife::requestRun($playthroughId, $npcFormId);
        if (is_string($run)) {
            return $run;
        }

        $load = BglLife::load(null, null, $playthroughId);
        $gamets = $load['gamets'] ?? (BglEnrollment::newestGamets(null, null, $playthroughId) ?? 0);
        $records = self::readRecords($playthroughId, $npcFormId);
        foreach ($records as &$record) {
            if (($record['status'] ?? '') === 'pending') {
                $record['status'] = 'cancelled';
            }
        }
        unset($record);
        $records[] = [
            'thought' => $clean,
            'status' => 'pending',
            'gamets' => (int) $gamets,
            'created_at' => gmdate(DATE_ATOM),
        ];
        if (count($records) > self::MAX_HISTORY) {
            $records = array_slice($records, -self::MAX_HISTORY);
        }
        self::writeRecords($playthroughId, $npcFormId, $records);

        return ['thought' => $clean, 'request_id' => $run['request_id'], 'created' => $run['created']];
    }

    /** Returns the currently pending thought text for one NPC, or null. */
    public static function pending(string $playthroughId, string $npcFormId): ?string
    {
        $records = self::readRecords($playthroughId, $npcFormId);
        for ($i = count($records) - 1; $i >= 0; $i--) {
            if (($records[$i]['status'] ?? '') === 'pending' && is_string($records[$i]['thought'] ?? null)) {
                return $records[$i]['thought'];
            }
        }

        return null;
    }

    /** Returns all pending thoughts for a playthrough, keyed by NPC form_id. @return array<string, string> */
    public static function pendingByPlaythrough(string $playthroughId): array
    {
        $pending = [];
        foreach (self::allForPlaythrough($playthroughId) as $formId => $records) {
            for ($i = count($records) - 1; $i >= 0; $i--) {
                if (($records[$i]['status'] ?? '') === 'pending' && is_string($records[$i]['thought'] ?? null)) {
                    $pending[$formId] = $records[$i]['thought'];
                    break;
                }
            }
        }

        return $pending;
    }

    /** Marks the NPC's pending thought as followed ('done') once a run consumes it. */
    public static function markFollowed(string $playthroughId, string $npcFormId): void
    {
        $records = self::readRecords($playthroughId, $npcFormId);
        $changed = false;
        foreach ($records as &$record) {
            if (($record['status'] ?? '') === 'pending') {
                $record['status'] = 'done';
                $changed = true;
            }
        }
        unset($record);
        if ($changed) {
            self::writeRecords($playthroughId, $npcFormId, $records);
        }
    }

    /**
     * Returns inception history entries for one playthrough (optionally filtered to one NPC) formatted for BglJournal.
     *
     * @param array<string, string> $names form_id => npc_name
     * @return list<array<string, mixed>>
     */
    public static function historyEntries(string $playthroughId, array $names, ?string $onlyNpc = null): array
    {
        $journal = new \Synth\Managers\ContextManager\AdventureJournal();
        $entries = [];
        foreach (self::allForPlaythrough($playthroughId) as $formId => $records) {
            if ($onlyNpc !== null && $formId !== $onlyNpc) {
                continue;
            }
            if (!isset($names[$formId])) {
                continue;
            }
            foreach ($records as $record) {
                $text = is_string($record['thought'] ?? null) ? trim($record['thought']) : '';
                if ($text === '') {
                    continue;
                }
                $gamets = (int) ($record['gamets'] ?? 0);
                $entries[] = [
                    'form_id' => $formId,
                    'name' => $names[$formId],
                    'kind' => 'inception',
                    'status' => in_array($record['status'] ?? '', ['pending', 'done', 'cancelled'], true) ? (string) $record['status'] : 'pending',
                    'text' => $text,
                    'date' => $gamets > 0 ? ($journal->dateTimeOf($gamets) ?? '') : '',
                    'created_at' => is_string($record['created_at'] ?? null) ? $record['created_at'] : gmdate(DATE_ATOM),
                    '_gamets' => $gamets,
                ];
            }
        }

        return $entries;
    }

    private static function key(string $playthroughId, string $npcFormId): string
    {
        return $playthroughId . ':' . strtoupper($npcFormId);
    }

    /** @return list<array<string, mixed>> */
    private static function readRecords(string $playthroughId, string $npcFormId): array
    {
        try {
            $raw = Database::getEntityManager()->getConnection()->fetchOne(
                'SELECT config_value FROM public.core_config_setting WHERE scope = ? AND config_key = ? LIMIT 1',
                [self::SCOPE, self::key($playthroughId, $npcFormId)]
            );
            if (!is_string($raw) || $raw === '') {
                return [];
            }
            $decoded = json_decode($raw, true, 6);

            return is_array($decoded) ? array_values(array_filter($decoded, 'is_array')) : [];
        } catch (\Throwable) {
            return [];
        }
    }

    /** @param list<array<string, mixed>> $records */
    private static function writeRecords(string $playthroughId, string $npcFormId, array $records): void
    {
        $json = json_encode(array_values($records), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        Database::getEntityManager()->getConnection()->executeStatement(
            'INSERT INTO public.core_config_setting (scope, config_key, config_value, description, updated_at)
             VALUES (?, ?, ?, ?, now())
             ON CONFLICT (scope, config_key) DO UPDATE SET config_value = EXCLUDED.config_value, updated_at = now()',
            [self::SCOPE, self::key($playthroughId, $npcFormId), $json, 'Background Life planted thoughts']
        );
    }

    /** @return array<string, list<array<string, mixed>>> */
    private static function allForPlaythrough(string $playthroughId): array
    {
        try {
            $prefix = $playthroughId . ':';
            $rows = Database::getEntityManager()->getConnection()->fetchAllAssociative(
                'SELECT config_key, config_value FROM public.core_config_setting WHERE scope = ? AND config_key LIKE ?',
                [self::SCOPE, addcslashes($prefix, '\\%_') . '%']
            );
        } catch (\Throwable) {
            return [];
        }
        $out = [];
        foreach ($rows as $row) {
            $key = (string) ($row['config_key'] ?? '');
            if (!str_starts_with($key, $prefix)) {
                continue;
            }
            $formId = substr($key, strlen($prefix));
            $decoded = is_string($row['config_value'] ?? null) ? json_decode($row['config_value'], true, 6) : null;
            if (is_array($decoded)) {
                $out[$formId] = array_values(array_filter($decoded, 'is_array'));
            }
        }

        return $out;
    }
}
