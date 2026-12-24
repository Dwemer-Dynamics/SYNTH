<?php

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use DomainException;

/**
 * Persistence for confirmed narrator diary target, per-narrator opt-in settings, and written narrator diary entries.
 */
final class NarratorDiaryDao
{
    use UsesEntityManager;

    public const PAGE_SIZE = 10;
    public const MAX_SOURCES = 30;

    /**
     * Stages or confirms the active playthrough's narrator state target for diary writing.
     */
    public function target(string $playthroughId, string $sessionId, int $stateId, bool $confirmed): void
    {
        $this->connection()->executeStatement(
            'INSERT INTO public.core_narrator_diary_target (playthrough_id, session_id, state_id, confirmed, updated_at)
             VALUES (?, ?, ?, ?, now())
             ON CONFLICT (playthrough_id) DO UPDATE SET
                 session_id = EXCLUDED.session_id,
                 state_id = EXCLUDED.state_id,
                 confirmed = EXCLUDED.confirmed,
                 updated_at = now()',
            [$playthroughId, $sessionId, $stateId, $confirmed ? 1 : 0]
        );
    }

    /**
     * Confirms a previously staged target only if the exact playthrough, session, and state still match.
     */
    public function confirm(string $playthroughId, string $sessionId, int $stateId): void
    {
        $updated = $this->connection()->executeStatement(
            'UPDATE public.core_narrator_diary_target
             SET confirmed = true, updated_at = now()
             WHERE playthrough_id = ? AND session_id = ? AND state_id = ?',
            [$playthroughId, $sessionId, $stateId]
        );
        if ($updated !== 1) {
            throw new DomainException('stale_author');
        }
    }

    /**
     * Returns the confirmed selected narrator for the active session, or null when unconfirmed, retired, or unselected.
     *
     * @return array{
     *     state_id: int,
     *     definition_id: string,
     *     revision_id: int,
     *     name: string,
     *     personality: string,
     *     background: string,
     *     style: string,
     *     voice: string,
     *     profile_id: ?int,
     *     enabled: bool,
     *     revision: int
     * }|null
     */
    public function selected(string $playthroughId, string $sessionId): ?array
    {
        $row = $this->connection()->fetchAssociative(
            <<<'SQL'
            SELECT t.state_id,
                   r.definition_id,
                   r.revision_id,
                   r.name,
                   r.personality,
                   r.background,
                   r.style,
                   r.voice,
                   r.profile_id,
                   COALESCE(s.enabled, false) AS enabled,
                   COALESCE(s.revision, 0) AS revision
            FROM public.core_narrator_diary_target t
            JOIN public.core_narrator_state st
              ON st.state_id = t.state_id
             AND st.playthrough_id = t.playthrough_id
             AND st.selected_definition_id IS NOT NULL
            JOIN public.core_narrator_definition d
              ON d.definition_id = st.selected_definition_id
             AND d.retired_at IS NULL
             AND d.scope = 'narrator'
            JOIN public.core_narrator_definition_revision r
              ON r.definition_id = d.definition_id
             AND r.revision_id = (st.applied_revisions ->> st.selected_definition_id)::bigint
            LEFT JOIN public.core_narrator_diary_setting s
              ON s.playthrough_id = t.playthrough_id
             AND s.definition_id = d.definition_id
            WHERE t.playthrough_id = ?
              AND t.session_id = ?
              AND t.confirmed = true
            SQL,
            [$playthroughId, $sessionId]
        );
        if ($row === false) {
            return null;
        }

        return [
            'state_id' => (int) $row['state_id'],
            'definition_id' => (string) $row['definition_id'],
            'revision_id' => (int) $row['revision_id'],
            'name' => (string) $row['name'],
            'personality' => (string) $row['personality'],
            'background' => (string) $row['background'],
            'style' => (string) $row['style'],
            'voice' => (string) $row['voice'],
            'profile_id' => $row['profile_id'] === null ? null : (int) $row['profile_id'],
            'enabled' => in_array($row['enabled'], [true, 't', 1, '1'], true),
            'revision' => (int) $row['revision'],
        ];
    }

    /**
     * Toggles diary opt-in for one confirmed narrator under optimistic revision checking.
     */
    public function enable(string $playthroughId, string $sessionId, string $definitionId, int $expectedRevision, bool $enabled): int
    {
        $db = $this->connection();

        return $this->runAtomic(function () use ($db, $playthroughId, $sessionId, $definitionId, $expectedRevision, $enabled): int {
            $selected = $this->selected($playthroughId, $sessionId);
            if ($selected === null || $selected['definition_id'] !== $definitionId || $selected['revision'] !== $expectedRevision) {
                throw new DomainException('stale_author');
            }
            if ($selected['enabled'] === $enabled && $selected['revision'] > 0) {
                return $selected['revision'];
            }
            if ($selected['revision'] === 0) {
                $db->executeStatement(
                    'INSERT INTO public.core_narrator_diary_setting (playthrough_id, definition_id, enabled, revision)
                     VALUES (?, ?, ?, 1)',
                    [$playthroughId, $definitionId, $enabled ? 1 : 0]
                );

                return 1;
            }
            $nextRevision = $selected['revision'] + 1;
            $updated = $db->executeStatement(
                'UPDATE public.core_narrator_diary_setting
                 SET enabled = ?, revision = ?
                 WHERE playthrough_id = ? AND definition_id = ? AND revision = ?',
                [$enabled ? 1 : 0, $nextRevision, $playthroughId, $definitionId, $expectedRevision]
            );
            if ($updated !== 1) {
                throw new DomainException('stale_author');
            }

            return $nextRevision;
        });
    }

    /**
     * Distinct narrators with written entries in this playthrough (retired narrators remain readable).
     *
     * @return list<array{definition_id: string, name: string}>
     */
    public function authors(string $playthroughId): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            'SELECT DISTINCT ON (definition_id) definition_id, author_name AS name
             FROM public.core_narrator_diary
             WHERE playthrough_id = ?
             ORDER BY definition_id, id DESC',
            [$playthroughId]
        );
        $out = [];
        foreach ($rows as $row) {
            $out[] = ['definition_id' => (string) $row['definition_id'], 'name' => (string) $row['name']];
        }

        return $out;
    }

    /**
     * Reads one page of diary entries for a narrator in a playthrough, newest first.
     *
     * @return list<array{author_kind: string, definition_id: string, entry_id: string, author_name: string, gamets: int, text: string, written_at: string}>
     */
    public function entries(string $playthroughId, string $definitionId, int $offset, int $limit = self::PAGE_SIZE + 1): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            "SELECT 'narrator' AS author_kind, definition_id, id::text AS entry_id, author_name, gamets, body AS text, written_at
             FROM public.core_narrator_diary
             WHERE playthrough_id = ? AND definition_id = ?
             ORDER BY id DESC
             LIMIT ? OFFSET ?",
            [$playthroughId, $definitionId, max(1, $limit), max(0, $offset)]
        );
        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'author_kind' => 'narrator',
                'definition_id' => (string) $row['definition_id'],
                'entry_id' => (string) $row['entry_id'],
                'author_name' => (string) $row['author_name'],
                'gamets' => (int) $row['gamets'],
                'text' => (string) $row['text'],
                'written_at' => (string) $row['written_at'],
            ];
        }

        return $out;
    }

    /**
     * Reads one published narrator diary entry for audio playback, including its authored revision metadata.
     *
     * @return array{entry_id: string, definition_id: string, revision_id: int, author_name: string, body: string, voice: string, profile_id: ?int}|null
     */
    public function audioEntry(string $playthroughId, string $definitionId, int $entryId): ?array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT d.id::text AS entry_id, d.definition_id, d.revision_id, d.author_name, d.body,
                    r.voice, r.profile_id
             FROM public.core_narrator_diary d
             LEFT JOIN public.core_narrator_definition_revision r ON r.revision_id = d.revision_id
             WHERE d.playthrough_id = ? AND d.definition_id = ? AND d.id = ?',
            [$playthroughId, $definitionId, $entryId]
        );
        if ($row === false || trim((string) ($row['body'] ?? '')) === '') {
            return null;
        }

        return [
            'entry_id' => (string) $row['entry_id'],
            'definition_id' => (string) $row['definition_id'],
            'revision_id' => (int) $row['revision_id'],
            'author_name' => (string) $row['author_name'],
            'body' => (string) $row['body'],
            'voice' => (string) ($row['voice'] ?? ''),
            'profile_id' => $row['profile_id'] === null ? null : (int) $row['profile_id'],
        ];
    }

    /**
     * Collects up to 30 recent player-witnessed events (public player dialogue, quest objectives, completed waits/sleeps),
     * returned chronologically (oldest first).
     *
     * @return list<array{event_id: int, gamets: int, localts: int, text: string}>
     */
    public function sources(string $playthroughId, string $playerName, int $limit = self::MAX_SOURCES): array
    {
        $limit = max(1, min(60, $limit));
        $rows = $this->connection()->fetchAllAssociative(
            <<<'SQL'
            SELECT rowid AS event_id, type, data, party, gamets, localts
            FROM public.core_context_event
            WHERE sess = ?
              AND COALESCE(delivery_state, 'emitted') <> 'derived'
              AND COALESCE(btrim(data), '') <> ''
              AND (
                  type IN ('inputtext', 'inputtext_s', 'ginputtext', 'ginputtext_s', 'chat', 'quest', 'quest_update', 'quest_objective', 'time_skip', 'wait', 'sleep')
                  OR (type = 'world_event' AND party IS NOT NULL AND party <> '')
              )
            ORDER BY gamets DESC, localts DESC, rowid DESC
            LIMIT 120
            SQL,
            [$playthroughId]
        );

        $lines = [];
        foreach ($rows as $row) {
            $type = strtolower(trim((string) ($row['type'] ?? '')));
            $data = trim((string) ($row['data'] ?? ''));
            if ($data === '') {
                continue;
            }
            $party = null;
            if (is_string($row['party'] ?? null) && str_starts_with(ltrim($row['party']), '{')) {
                $decoded = json_decode($row['party'], true, 6);
                if (is_array($decoded)) {
                    $party = $decoded;
                }
            }
            if (($party['visibility'] ?? 'public') !== 'public' || ($party['source'] ?? null) === 'smart_wait') {
                continue;
            }
            // Exclude whispers and private narrator lines from public witnessed sources.
            if (preg_match('/^\s*The Narrator\s*:/i', $data) === 1 || stripos($data, '(whispering') !== false) {
                continue;
            }

            $text = null;
            if (in_array($type, ['inputtext', 'inputtext_s', 'ginputtext', 'ginputtext_s', 'chat'], true)) {
                $text = mb_substr($data, 0, 500, 'UTF-8');
            } elseif (in_array($type, ['quest', 'quest_update', 'quest_objective'], true)) {
                $text = mb_substr($data, 0, 500, 'UTF-8');
            } elseif (in_array($type, ['time_skip', 'wait', 'sleep'], true)) {
                $hours = isset($party['hours']) && is_numeric($party['hours']) ? (float) $party['hours'] : null;
                $cause = strtolower((string) ($party['cause'] ?? ($type === 'sleep' ? 'sleep' : 'wait')));
                $interrupted = filter_var($party['interrupted'] ?? false, FILTER_VALIDATE_BOOLEAN);
                if ($interrupted) {
                    continue;
                }
                if ($hours !== null && $hours > 0 && $hours <= 24 * 31) {
                    $verb = $cause === 'sleep' ? 'slept' : 'waited';
                    $hoursText = rtrim(rtrim(number_format($hours, 1, '.', ''), '0'), '.');
                    $text = "{$playerName} {$verb} for {$hoursText} hours.";
                } else {
                    $text = mb_substr($data, 0, 500, 'UTF-8');
                }
            } elseif ($type === 'world_event' && is_array($party)) {
                $inputEvent = is_array($party['input_event'] ?? null) ? $party['input_event'] : [];
                $kind = strtolower((string) ($inputEvent['kind'] ?? ''));
                $name = strtolower((string) ($inputEvent['name'] ?? ''));
                if ($kind === 'quest_objective' || $kind === 'quest_update') {
                    $text = mb_substr($data, 0, 500, 'UTF-8');
                } elseif ($kind === 'mod_event' && in_array($name, ['wait_completed', 'sleep_completed'], true)) {
                    $text = mb_substr($data, 0, 500, 'UTF-8');
                }
            }

            if ($text === null || trim($text) === '') {
                continue;
            }
            $lines[] = [
                'event_id' => (int) $row['event_id'],
                'gamets' => (int) $row['gamets'],
                'localts' => (int) $row['localts'],
                'text' => $text,
            ];
            if (count($lines) >= $limit) {
                break;
            }
        }

        usort($lines, static fn (array $a, array $b): int => [$a['gamets'], $a['localts'], $a['event_id']] <=> [$b['gamets'], $b['localts'], $b['event_id']]);

        return array_slice($lines, -$limit);
    }

    /**
     * Takes a per-playthrough advisory lock without holding an open DB transaction during provider calls.
     *
     * @template T
     * @param callable(): T $write
     * @return T
     */
    public function exclusive(string $playthroughId, callable $write): mixed
    {
        $key = 'synth-narrator-diary:' . $playthroughId;
        $locked = $this->connection()->fetchOne('SELECT pg_try_advisory_lock(hashtext(?))', [$key]);
        if (!in_array($locked, [true, 't', 1, '1'], true)) {
            throw new DomainException('busy');
        }
        try {
            return $write();
        } finally {
            $this->connection()->fetchOne('SELECT pg_advisory_unlock(hashtext(?))', [$key]);
        }
    }

    /**
     * Checks whether this narrator already wrote an entry anchored at $lastEventId in this playthrough.
     */
    public function existing(string $playthroughId, string $definitionId, int $lastEventId): bool
    {
        return $this->connection()->fetchOne(
            'SELECT 1 FROM public.core_narrator_diary WHERE playthrough_id = ? AND definition_id = ? AND last_event_id = ?',
            [$playthroughId, $definitionId, $lastEventId]
        ) !== false;
    }

    /**
     * Inserts a published narrator diary entry with 64-bit safe gamets binding and returns its new id.
     */
    public function publish(
        string $playthroughId,
        string $definitionId,
        int $revisionId,
        string $authorName,
        int $lastEventId,
        int $gamets,
        string $body
    ): int {
        $id = $this->connection()->fetchOne(
            'INSERT INTO public.core_narrator_diary
                (playthrough_id, definition_id, revision_id, author_name, last_event_id, gamets, written_at, body)
             VALUES (?, ?, ?, ?, ?, CAST(? AS bigint), clock_timestamp(), ?)
             RETURNING id',
            [$playthroughId, $definitionId, $revisionId, $authorName, $lastEventId, (string) $gamets, $body]
        );

        return (int) $id;
    }

    /**
     * Discards narrator diary entries written after a rewound save point (by gamets or save-point timestamp).
     */
    public function discardAfterSave(string $playthroughId, int $gamets): int
    {
        return (int) $this->connection()->executeStatement(
            'DELETE FROM public.core_narrator_diary
             WHERE playthrough_id = :playthrough
               AND (
                   gamets > CAST(:gamets AS bigint)
                   OR written_at > (
                       SELECT MAX(created_at)
                       FROM public.core_save_point
                       WHERE playthrough_id = :playthrough AND gamets = CAST(:gamets AS bigint)
                   )
               )',
            ['playthrough' => $playthroughId, 'gamets' => (string) $gamets]
        );
    }

    /**
     * Resolves the active loaded runtime session, or null when no live session is active.
     *
     * @return array{playthrough_id: string, session_id: string, active_generation: int}|null
     */
    public function activeSession(): ?array
    {
        $row = $this->connection()->fetchAssociative(
            "SELECT playthrough_id, session_id, active_generation
             FROM public.core_runtime_session
             WHERE state = 'active'
               AND playthrough_id <> 'unknown'
               AND playthrough_id NOT LIKE 'unbound:%'
             ORDER BY updated_at DESC
             LIMIT 1"
        );
        if ($row === false) {
            return null;
        }

        return [
            'playthrough_id' => (string) $row['playthrough_id'],
            'session_id' => (string) $row['session_id'],
            'active_generation' => (int) $row['active_generation'],
        ];
    }

    /**
     * Verifies that the exact (playthrough_id, session_id) pair is currently the active loaded game.
     */
    public function sessionActive(string $playthroughId, string $sessionId): bool
    {
        return $this->connection()->fetchOne(
            "SELECT 1 FROM public.core_runtime_session
             WHERE playthrough_id = ? AND session_id = ? AND state = 'active'",
            [$playthroughId, $sessionId]
        ) !== false;
    }

    /**
     * Checks whether the narrator diary tables exist in the live database.
     */
    public function storageReady(): bool
    {
        return $this->connection()->fetchOne(
            "SELECT CASE WHEN to_regclass('public.core_narrator_diary_target') IS NOT NULL
                          AND to_regclass('public.core_narrator_diary_setting') IS NOT NULL
                          AND to_regclass('public.core_narrator_diary') IS NOT NULL
                         THEN 1 ELSE 0 END"
        ) == 1;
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
