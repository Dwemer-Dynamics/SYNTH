<?php

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use DomainException;

/**
 * Persistence for private narrator dynamic profile consent and state-bound generated overrides.
 */
final class NarratorDynamicProfileDao
{
    use UsesEntityManager;

    private const ALLOWED_FIELDS = ['personality', 'style', 'goals'];
    private const EXCLUDED_EVENT_TYPES = [
        'prechat',
        'setconf',
        'funccall',
        'diary_result',
        'infoaction',
        'thought',
        'private_thought',
        'narrator_turn',
        'narrator_reply',
        'narrator_input',
        'narrator_command',
        'narrator_receipt',
        'memory_summary',
        'middleterm_summary',
    ];

    /**
     * Reads one narrator's dynamic profile consent for a playthrough.
     *
     * @return array{enabled: bool, fields: list<string>, revision: int}
     */
    public function setting(string $playthroughId, string $definitionId): array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT enabled, fields, revision FROM public.core_narrator_dynamic_setting WHERE playthrough_id = ? AND definition_id = ?',
            [$playthroughId, $definitionId]
        );
        if ($row === false) {
            return ['enabled' => false, 'fields' => [], 'revision' => 0];
        }

        return $this->decodeSetting($row);
    }

    /**
     * Reads all dynamic profile settings for a playthrough, keyed by definition_id.
     *
     * @return array<string, array{enabled: bool, fields: list<string>, revision: int}>
     */
    public function settingsForPlaythrough(string $playthroughId): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            'SELECT definition_id, enabled, fields, revision FROM public.core_narrator_dynamic_setting WHERE playthrough_id = ? ORDER BY definition_id',
            [$playthroughId]
        );
        $out = [];
        foreach ($rows as $row) {
            $out[(string) $row['definition_id']] = $this->decodeSetting($row);
        }

        return $out;
    }

    /**
     * Saves one narrator's dynamic profile consent for a playthrough, checking expected revision when provided.
     *
     * @param list<string> $fields
     * @return array{enabled: bool, fields: list<string>, revision: int}
     */
    public function saveSetting(
        string $playthroughId,
        string $definitionId,
        bool $enabled,
        array $fields,
        ?int $expectedRevision = null
    ): array {
        $json = json_encode(array_values($fields), JSON_THROW_ON_ERROR);
        $db = $this->connection();

        return $this->runAtomic(function () use ($db, $playthroughId, $definitionId, $enabled, $json, $expectedRevision): array {
            $existing = $db->fetchAssociative(
                'SELECT revision FROM public.core_narrator_dynamic_setting WHERE playthrough_id = ? AND definition_id = ? FOR UPDATE',
                [$playthroughId, $definitionId]
            );
            $currentRevision = $existing === false ? 0 : (int) $existing['revision'];
            if ($expectedRevision !== null && $expectedRevision !== $currentRevision) {
                throw new DomainException('Dynamic profile settings changed. Reload the narrator and try again.');
            }
            if ($existing === false) {
                $db->executeStatement(
                    'INSERT INTO public.core_narrator_dynamic_setting (playthrough_id, definition_id, enabled, fields, revision, updated_at)
                     VALUES (?, ?, ?, CAST(? AS jsonb), 1, now())',
                    [$playthroughId, $definitionId, $enabled ? 1 : 0, $json]
                );
                $revision = 1;
            } else {
                $revision = $currentRevision + 1;
                $db->executeStatement(
                    'UPDATE public.core_narrator_dynamic_setting
                     SET enabled = ?, fields = CAST(? AS jsonb), revision = ?, updated_at = now()
                     WHERE playthrough_id = ? AND definition_id = ?',
                    [$enabled ? 1 : 0, $json, $revision, $playthroughId, $definitionId]
                );
            }

            return [
                'enabled' => $enabled,
                'fields' => array_values(json_decode($json, true, 4, JSON_THROW_ON_ERROR)),
                'revision' => $revision,
            ];
        });
    }

    /**
     * Resolves the newest dynamic profile matching this narrator, authored revision, and state ancestry.
     * Reloading an earlier save walks only that branch's ancestors; editing to a new revision starts fresh.
     *
     * @return array<string, string>|null
     */
    public function latestForState(string $playthroughId, int $stateId, string $definitionId, int $sourceRevisionId): ?array
    {
        if ($stateId < 1 || $sourceRevisionId < 1) {
            return null;
        }
        $row = $this->connection()->fetchAssociative(
            <<<'SQL'
            WITH RECURSIVE ancestry AS (
                SELECT state_id, parent_state_id, 0 AS depth
                FROM public.core_narrator_state
                WHERE state_id = ? AND playthrough_id = ?
                UNION ALL
                SELECT s.state_id, s.parent_state_id, a.depth + 1
                FROM ancestry a
                JOIN public.core_narrator_state s ON s.state_id = a.parent_state_id AND s.playthrough_id = ?
                WHERE a.depth < 2048
            )
            SELECT p.personality, p.style, p.goals
            FROM ancestry a
            JOIN public.core_narrator_dynamic_profile p
              ON p.state_id = a.state_id
             AND p.playthrough_id = ?
             AND p.definition_id = ?
             AND p.source_revision_id = ?
            ORDER BY a.depth ASC, p.id DESC
            LIMIT 1
            SQL,
            [$stateId, $playthroughId, $playthroughId, $playthroughId, $definitionId, $sourceRevisionId]
        );
        if ($row === false) {
            return null;
        }
        $values = [];
        foreach (self::ALLOWED_FIELDS as $field) {
            if (is_string($row[$field] ?? null) && trim($row[$field]) !== '') {
                $values[$field] = $row[$field];
            }
        }

        return $values === [] ? null : $values;
    }

    /**
     * Appends one state-bound dynamic profile row and returns its id.
     *
     * @param array<string, string> $fields
     */
    public function saveProfile(
        string $playthroughId,
        int $stateId,
        string $definitionId,
        int $sourceRevisionId,
        array $fields
    ): int {
        $id = $this->connection()->fetchOne(
            'INSERT INTO public.core_narrator_dynamic_profile
                (playthrough_id, state_id, definition_id, source_revision_id, personality, style, goals, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, now())
             RETURNING id',
            [
                $playthroughId,
                $stateId,
                $definitionId,
                $sourceRevisionId,
                $fields['personality'] ?? null,
                $fields['style'] ?? null,
                $fields['goals'] ?? null,
            ]
        );

        return (int) $id;
    }

    /**
     * Newest recorded game timestamp for a playthrough, or 0 when none exist.
     */
    public function newestGamets(string $playthroughId): int
    {
        $value = $this->connection()->fetchOne(
            'SELECT COALESCE(MAX(gamets), 0) FROM public.core_context_event WHERE sess = ?',
            [$playthroughId]
        );

        return $value === false || $value === null ? 0 : (int) $value;
    }

    /**
     * Recent player-witnessed events up to $maxGamets, returned oldest first.
     *
     * @return list<array{event_id: int, type: string, data: string, gamets: int, localts: int}>
     */
    public function recentWitnessedEvents(string $playthroughId, int $maxGamets, int $limit): array
    {
        $limit = max(1, min(200, $limit));
        $placeholders = implode(', ', array_fill(0, count(self::EXCLUDED_EVENT_TYPES), '?'));
        $params = [$playthroughId, ...self::EXCLUDED_EVENT_TYPES];
        $gametsFilter = '';
        if ($maxGamets > 0) {
            $gametsFilter = ' AND gamets <= CAST(? AS bigint)';
            $params[] = (string) $maxGamets;
        }
        $params[] = $limit;

        $rows = $this->connection()->fetchAllAssociative(
            "SELECT rowid AS event_id, type, data, gamets, localts
             FROM public.core_context_event
             WHERE sess = ?
               AND COALESCE(type, '') <> ''
               AND COALESCE(type, '') NOT IN ({$placeholders})
               AND COALESCE(btrim(data), '') <> ''
               AND COALESCE(delivery_state, 'emitted') <> 'derived'
               {$gametsFilter}
             ORDER BY gamets DESC, localts DESC, rowid DESC
             LIMIT ?",
            $params
        );
        $events = [];
        foreach (array_reverse($rows) as $row) {
            $events[] = [
                'event_id' => (int) $row['event_id'],
                'type' => (string) $row['type'],
                'data' => (string) $row['data'],
                'gamets' => (int) $row['gamets'],
                'localts' => (int) $row['localts'],
            ];
        }

        return $events;
    }

    /**
     * Checks whether the dynamic profile tables are present in the live database.
     */
    public function storageReady(): bool
    {
        return $this->connection()->fetchOne(
            "SELECT CASE WHEN to_regclass('public.core_narrator_dynamic_setting') IS NOT NULL
                          AND to_regclass('public.core_narrator_dynamic_profile') IS NOT NULL
                         THEN 1 ELSE 0 END"
        ) == 1;
    }

    /**
     * @param array<string, mixed> $row
     * @return array{enabled: bool, fields: list<string>, revision: int}
     */
    private function decodeSetting(array $row): array
    {
        $decoded = is_string($row['fields'] ?? null) ? json_decode($row['fields'], true, 4) : $row['fields'];
        $fields = [];
        if (is_array($decoded)) {
            foreach ($decoded as $field) {
                if (is_string($field) && in_array($field, self::ALLOWED_FIELDS, true) && !in_array($field, $fields, true)) {
                    $fields[] = $field;
                }
            }
        }

        return [
            'enabled' => in_array($row['enabled'] ?? false, [true, 't', 1, '1'], true),
            'fields' => $fields,
            'revision' => (int) ($row['revision'] ?? 1),
        ];
    }

    /**
     * Runs $work inside a transaction on production sql, test sql, or direct DBAL connections.
     */
    private function runAtomic(\Closure $work): mixed
    {
        $driver = $this->connection()->getDriver();
        if ($driver instanceof \Synth\Core\Doctrine\SharedSessionDriver) {
            $session = $driver->session();
            if (method_exists($session, 'withManagementTransaction')) {
                return $session->withManagementTransaction(static fn (): mixed => $work());
            }
            $db = $this->connection();
            $db->executeStatement('BEGIN');
            try {
                $result = $work();
                $db->executeStatement('COMMIT');

                return $result;
            } catch (\Throwable $error) {
                try {
                    $db->executeStatement('ROLLBACK');
                } catch (\Throwable) {
                }
                throw $error;
            }
        }

        return $this->connection()->transactional(static fn (): mixed => $work());
    }
}
