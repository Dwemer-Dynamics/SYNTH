<?php

// Reads core_memory and runs the diary-page, memory-maintenance and memory-admin statements on it, one row or one filter at a time. No
// method here begins a transaction; lockEditable() takes row locks inside the caller's.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Synth\Core\Entities\Base\AbstractMemory;
use Doctrine\DBAL\Exception as DbalException;

/** Finds rows of core_memory. */
class MemoryDao
{
    use UsesEntityManager;

    /** One row by its primary key, or null. */
    public function find(int $rowid): ?AbstractMemory
    {
        return $this->fresh()->find(AbstractMemory::class, $rowid);
    }

    /** How many legacy summary memories there are. */
    public function countSummaries(): int
    {
        return (int) $this->connection()->fetchOne("SELECT count(*) AS n FROM public.core_memory WHERE source_type='summary'");
    }

    /** The newest legacy diary entry (topic, content) written for one companion name, or null. @return array<string, mixed>|null */
    public function latestDiaryEntry(string $companion): ?array
    {
        $row = $this->connection()->fetchAssociative(
            "SELECT topic, summary AS content
                 FROM public.core_memory
                 WHERE source_type = 'diary' AND status = 'active' AND lower(trim(companions)) = lower(?)
                 ORDER BY gamets DESC, localts DESC, rowid DESC
                 LIMIT 1",
            [$companion]
        );

        return $row === false ? null : $row;
    }

    // Legacy (pre-native) memory reads. The scope and companion conditions are SQL fragments built by data_memory.php from values quoted
    // with quoteLiteral(); every other value is bound.

    /** $value as a quoted SQL literal for a fragment built by the caller. */
    public function quoteLiteral(string $value): string
    {
        return $this->connection()->quote($value);
    }

    /** True when a non-empty summary exists for this scope. */
    public function hasScopedSummary(string $scope): bool
    {
        return $this->connection()->fetchOne(
            "SELECT 1 FROM core_memory WHERE source_type='summary' AND scope=? AND NULLIF(BTRIM(COALESCE(summary, '')), '') IS NOT NULL LIMIT 1",
            [$scope]
        ) !== false;
    }

    /** The memory scope filter for this NPC's own scope. */
    public function scopeConditionSql(string $scope): string
    {
        return "scope=" . $this->quoteLiteral($scope);
    }

    /** The memory scope filter for the global scope; needs no connection. */
    public static function globalScopeConditionSql(): string
    {
        return "(scope IS NULL OR scope='global')";
    }

    /** The companions filter: rows naming $name in the pipe-separated $column (an already fixed column reference). */
    public function companionConditionSql(string $name, string $column): string
    {
        return "($column LIKE " . $this->quoteLiteral('%|' . $name . '|%') . " OR $column=" . $this->quoteLiteral($name) . ")";
    }

    /** The narrator-only companions filter: every non-diary row, and diaries naming $narratorName. */
    public function narratorCompanionConditionSql(string $narratorName, string $column, string $classifierColumn): string
    {
        return "(COALESCE($classifierColumn, '') NOT IN ('diary','auto_diary','backgroundlife_diary')"
            . " OR $column LIKE " . $this->quoteLiteral('%|' . $narratorName . '|%') . " OR $column=" . $this->quoteLiteral($narratorName) . ")";
    }

    /** The newest dialogue summary before $floor for one scope and companion condition (summary, gamets_truncated), or null. @return array<string, mixed>|null */
    public function newestDialogueSummaryBefore(string $scopeSql, string $companionSql, int $floor): ?array
    {
        $row = $this->connection()->fetchAssociative(
            "SELECT summary, gamets_truncated FROM public.core_memory"
            . " WHERE source_type='summary' AND classifier='dialogue' AND status='active'"
            . " AND NULLIF(BTRIM(COALESCE(summary, '')), '') IS NOT NULL"
            . " AND gamets_truncated < " . $floor
            . " AND {$scopeSql} AND {$companionSql}"
            . " ORDER BY gamets_truncated DESC, rowid DESC LIMIT 1"
        );

        return $row === false ? null : $row;
    }

    /** Summaries matching a tsquery (any and all terms), best rank first. @return list<array<string, mixed>> */
    public function summariesByKeywords(string $scopeSql, string $companionSql, string $anyTerms, string $allTerms): array
    {
        return $this->connection()->fetchAllAssociative(
            "SELECT summary,gamets_truncated,
        ts_rank(native_vec, to_tsquery(:any)) AS rank_any,
        ts_rank(native_vec, to_tsquery(:all)) AS rank_all
        FROM core_memory A
        where source_type='summary' AND status='active' AND native_vec @@to_tsquery(:any)
        and not (native_vec @@to_tsquery('#Reminiscence'))
        and {$scopeSql}
        and {$companionSql}

        ORDER BY rank_all DESC, rank_any DESC",
            ['any' => $anyTerms, 'all' => $allTerms]
        );
    }

    /**
     * The 50 closest summaries to an embedding, mixing vector distance with text rank. $anyTerms and $allTerms are tsquery texts
     * ('' means no text rank); $timeThreshold 0 means no time limit.
     *
     * @return list<array<string, mixed>>
     */
    public function hybridSummaryCandidates(string $scopeSql, string $companionSql, string $vectorText, string $anyTerms, string $allTerms, int|float $timeThreshold): array
    {
        $rankAny = $anyTerms !== '' ? 'ts_rank(native_vec, to_tsquery(:any))' : '0::real';
        $rankAll = $allTerms !== '' ? 'ts_rank(native_vec, to_tsquery(:all))' : '0::real';
        $rankCombined = "($rankAny + $rankAll)";
        $params = ['vector' => $vectorText, 'threshold' => $timeThreshold];
        if ($anyTerms !== '') $params['any'] = $anyTerms;
        if ($allTerms !== '') $params['all'] = $allTerms;

        return $this->connection()->fetchAllAssociative(
            "SELECT rowid,gamets_truncated,
                        embedding <-> CAST(:vector AS public.vector) as distance,
                         $rankAny AS rank_any_fts_raw,
                         $rankAll AS rank_all_fts_raw,
                         $rankCombined AS rank_fts,
                         (embedding <-> CAST(:vector AS public.vector)) - $rankCombined AS mixed_distance,
                         summary
                    FROM public.core_memory
                    WHERE source_type='summary' AND status='active' AND embedding IS NOT NULL
                    and {$scopeSql}
                    and {$companionSql}
                    and (gamets_truncated<:threshold or :threshold=0)

                    ORDER BY
                        mixed_distance ASC,
                        distance ASC,
                        gamets_truncated DESC,
                        rowid DESC
                    LIMIT 50 OFFSET 0",
            $params
        );
    }

    /** The summaries of one companion after a game time (content, gamets_truncated), newest first, at most 100. @return list<array<string, mixed>> */
    public function companionSummariesAfter(string $scopeSql, string $companion, int|string $afterGamets): array
    {
        return $this->connection()->fetchAllAssociative(
            "SELECT summary as content,gamets_truncated FROM core_memory where source_type='summary' AND status='active' AND summary is not null and {$scopeSql} and companions like '%|'||?||'|%' and gamets_truncated>? order by gamets_truncated desc LIMIT 100",
            [$companion, $afterGamets]
        );
    }

    /** The newest game time of any summary, or 0. */
    public function maxSummaryGamets(): int
    {
        return (int) $this->connection()->fetchOne("select max(gamets_truncated) as gamets_truncated from core_memory where source_type='summary' AND summary is not null");
    }

    /** How many history events lie strictly between two game times. */
    public function countEventsBetween(int $afterGamets, int $beforeGamets): int
    {
        return (int) $this->connection()->fetchOne('SELECT COUNT(*) AS n FROM memory_v WHERE gamets > ? AND gamets < ?', [$afterGamets, $beforeGamets]);
    }

    /** Stores an embedding (a '[1,2,...]' vector text) on one memory row. */
    public function setEmbeddingVector(int|string $rowid, string $vectorText): void
    {
        $this->connection()->executeStatement('update core_memory set embedding=CAST(? AS public.vector) where rowid=?', [$vectorText, $rowid]);
    }

    /** Clears the embedding of one memory row. */
    public function clearEmbeddingVector(int $rowid): void
    {
        $this->connection()->executeStatement('UPDATE public.core_memory SET embedding = NULL WHERE rowid = ?', [$rowid]);
    }

    /** Deletes every summary memory row and returns how many went. */
    public function deleteAllSummaries(): int
    {
        return (int) $this->connection()->executeStatement("DELETE FROM public.core_memory WHERE source_type='summary'");
    }

    /** Deletes one summary memory row. */
    public function deleteSummaryRow(int $rowid): void
    {
        $this->connection()->executeStatement("DELETE FROM public.core_memory WHERE source_type='summary' AND rowid = ?", [$rowid]);
    }

    /** Rows ordered by primary key, at most $limit. @return list<AbstractMemory> */
    public function findAll(int $limit = 1000): array
    {
        return array_values($this->fresh()->getRepository(AbstractMemory::class)->findBy([], ['rowid' => 'ASC'], max(1, $limit)));
    }

    private const DIARY_COLUMNS = 'rowid, topic, summary AS content, tags, companions AS people, location, localts, gamets';
    private const DIARY_NOT_NOTES = "topic NOT IN ('Sent Letter', 'Journal Note')";

    /** People named in diary entries with their entry counts, most entries first. @return list<array<string, mixed>> */
    public function diaryPeopleCounts(): array
    {
        return $this->connection()->fetchAllAssociative("
            WITH split_people AS (
                SELECT d.rowid, trim(unnest(string_to_array(trim(d.companions, '|'), '|'))) AS person
                FROM public.core_memory d
                WHERE d.source_type = 'diary' AND d.companions IS NOT NULL AND d.companions != ''
                  AND d.topic NOT IN ('Sent Letter', 'Journal Note')
            )
            SELECT person, COUNT(DISTINCT rowid) AS entry_count
            FROM split_people WHERE person != ''
            GROUP BY person ORDER BY entry_count DESC, person ASC");
    }

    /** Diary entries whose companions contain $person, newest first. @return list<array<string, mixed>> */
    public function diaryEntriesForPerson(string $person): array
    {
        return $this->connection()->fetchAllAssociative('SELECT '.self::DIARY_COLUMNS." FROM public.core_memory
            WHERE source_type = 'diary' AND companions LIKE ? AND ".self::DIARY_NOT_NOTES.' ORDER BY localts DESC', ['%'.$person.'%']);
    }

    /** Diary entries written between two local timestamps (inclusive), oldest first. @return list<array<string, mixed>> */
    public function diaryEntriesBetween(int $start, int $end): array
    {
        return $this->connection()->fetchAllAssociative('SELECT '.self::DIARY_COLUMNS." FROM public.core_memory
            WHERE source_type = 'diary' AND localts >= ? AND localts <= ? AND ".self::DIARY_NOT_NOTES.' ORDER BY localts ASC', [$start, $end]);
    }

    /** Diary entries with a game time, in game-time order. @return list<array<string, mixed>> */
    public function diaryEntriesWithGameTime(): array
    {
        return $this->connection()->fetchAllAssociative('SELECT '.self::DIARY_COLUMNS." FROM public.core_memory
            WHERE source_type = 'diary' AND gamets > 0 AND ".self::DIARY_NOT_NOTES.' ORDER BY gamets ASC');
    }

    /** Every diary entry, oldest first. @return list<array<string, mixed>> */
    public function diaryEntriesAll(): array
    {
        return $this->connection()->fetchAllAssociative('SELECT '.self::DIARY_COLUMNS." FROM public.core_memory
            WHERE source_type = 'diary' AND ".self::DIARY_NOT_NOTES.' ORDER BY localts ASC');
    }

    /**
     * The entries the diary page lists for one selected day: every entry with a game time in Fallout mode (the page filters
     * by game date), else the entries inside the local timestamp window.
     *
     * @return list<array<string, mixed>>
     */
    public function diaryEntriesForDay(bool $falloutTime, int $start, int $end): array
    {
        $where = $falloutTime ? 'gamets > 0' : 'localts >= ? AND localts <= ?';

        return $this->connection()->fetchAllAssociative('SELECT '.self::DIARY_COLUMNS." FROM public.core_memory
            WHERE source_type = 'diary' AND (".$where.') AND '.self::DIARY_NOT_NOTES.' ORDER BY localts ASC',
            $falloutTime ? [] : [$start, $end]);
    }

    /** Diary entries with a game time, for the calendar highlights. @return list<array<string, mixed>> */
    public function diaryCalendarEntries(bool $falloutTime): array
    {
        $sort = $falloutTime ? 'gamets' : 'localts';

        return $this->connection()->fetchAllAssociative("SELECT DISTINCT rowid, gamets, localts, topic, summary AS content, tags,
                companions AS people, location, to_char(to_timestamp(CAST(localts AS bigint)), 'YYYY-MM-DD') AS date, {$sort} AS sort_field
            FROM public.core_memory
            WHERE source_type = 'diary' AND gamets > 0 AND ".self::DIARY_NOT_NOTES.' ORDER BY sort_field ASC');
    }

    /** The diary book of one person: their entries, unordered. @return list<array<string, mixed>> */
    public function diaryBookEntries(string $person): array
    {
        return $this->connection()->fetchAllAssociative("SELECT rowid, summary AS content, companions AS people, location, localts, gamets
            FROM public.core_memory WHERE source_type = 'diary' AND companions LIKE ?", ['%'.$person.'%']);
    }

    /** Deletes one diary entry. */
    public function deleteDiaryEntry(int $rowid): void
    {
        $this->connection()->executeStatement("DELETE FROM public.core_memory WHERE source_type = 'diary' AND rowid = ?", [$rowid]);
    }

    /** Deletes every diary entry and returns how many went. */
    public function deleteAllDiaryEntries(): int
    {
        return (int) $this->connection()->executeStatement("DELETE FROM public.core_memory WHERE source_type = 'diary'");
    }

    /** Rewrites the topic and text of one diary entry. */
    public function updateDiaryEntry(int $rowid, string $topic, string $content): void
    {
        $this->connection()->executeStatement("UPDATE public.core_memory SET topic = ?, summary = ? WHERE source_type = 'diary' AND rowid = ?",
            [$topic, $content, $rowid]);
    }

    /** Inserts one manual player diary entry into core_memory (source_type = 'diary') and returns its rowid. */
    public function insertManualDiaryEntry(string $author, string $topic, string $content, string $location, int $gamets, int $localts): int
    {
        $rowid = $this->connection()->fetchOne(
            "INSERT INTO public.core_memory (source_type, topic, summary, companions, location, gamets, localts, tags, classifier)
             VALUES ('diary', ?, ?, ?, ?, ?, ?, 'player_diary', 'diary') RETURNING rowid",
            [$topic, $content, $author, $location, $gamets, $localts]
        );

        return $rowid === false ? 0 : (int) $rowid;
    }

    private const SYNC_FILTER = " source_type='summary' AND summary IS NOT NULL";
    private const SYNC_MISSING = ' AND (embedding IS NULL OR native_vec IS NULL)';

    /** How many summaries a resync would touch: all of them, or those missing a vector. */
    public function summarySyncCount(bool $forceAll): int
    {
        return (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM core_memory WHERE'.self::SYNC_FILTER.($forceAll ? '' : self::SYNC_MISSING));
    }

    /** The summaries a resync would touch. @return list<array<string, mixed>> */
    public function summarySyncRows(bool $forceAll): array
    {
        return $this->connection()->fetchAllAssociative('SELECT summary AS content, uid, classifier, rowid, companions FROM core_memory WHERE'
            .self::SYNC_FILTER.($forceAll ? '' : self::SYNC_MISSING));
    }

    /** Saves the extracted tags, defaults a missing scope to global and rebuilds the full-text vector of one memory. */
    public function saveTagsAndVector(int $rowid, string $tags): void
    {
        $connection = $this->connection();
        $connection->executeStatement('UPDATE core_memory SET tags = ? WHERE rowid = ?', [$tags, $rowid]);
        $connection->executeStatement("UPDATE core_memory SET scope='global' WHERE rowid = ? AND scope IS NULL", [$rowid]);
        $this->refreshSearchVector($rowid);
    }

    /** Rebuilds the full-text vector (tags weigh A, summary B) of one memory. */
    public function refreshSearchVector(int $rowid): void
    {
        $this->connection()->executeStatement("UPDATE core_memory SET native_vec = setweight(to_tsvector(coalesce(tags, '')), 'A') || setweight(to_tsvector(coalesce(summary, '')), 'B') WHERE rowid = ?", [$rowid]);
    }

    /** Sets blank companions (only separators and spaces) to NULL. */
    public function clearBlankCompanions(): void
    {
        $this->connection()->executeStatement("UPDATE core_memory SET companions=NULL WHERE btrim(COALESCE(companions, ''), '|, ') = ''");
    }

    /** Clears the companions of every dialogue memory. */
    public function clearDialogueCompanions(): void
    {
        $this->connection()->executeStatement("UPDATE core_memory SET companions=NULL WHERE classifier='dialogue'");
    }

    /** Non-diary summaries with no companions, oldest first (whole rows). @return list<array<string, mixed>> */
    public function summariesMissingCompanions(): array
    {
        return $this->connection()->fetchAllAssociative("SELECT * FROM core_memory WHERE source_type='summary' AND (companions IS NULL OR companions = '') and classifier<>'diary' ORDER BY gamets_truncated ASC");
    }

    /** Sets the companions of one memory. */
    public function setCompanions(int $rowid, string $companions): void
    {
        $this->connection()->executeStatement('UPDATE core_memory SET companions = ? WHERE rowid = ?', [$companions, $rowid]);
    }

    /** The distinct speakers and listeners of memory_v within a game-time window, joined with '|' (null when none). */
    public function participantsInWindow(int $gametsFrom, int $gametsTo): ?string
    {
        $value = $this->connection()->fetchOne("SELECT STRING_AGG(DISTINCT person, '|') AS people FROM synth.memory_v
            CROSS JOIN LATERAL unnest(array[speaker, listener]) AS participant(person) WHERE gamets > ? AND gamets <= ?", [$gametsFrom, $gametsTo]);

        return $value === false || $value === null ? null : (string) $value;
    }

    /** The newest game time of the summaries scoped to one NPC (0 when there are none). */
    public function lastScopedGamets(string $scope): int
    {
        return (int) $this->connection()->fetchOne("SELECT COALESCE(MAX(gamets_truncated), 0) FROM core_memory WHERE source_type='summary' AND scope = ?", [$scope]);
    }

    /**
     * Global summaries newer than $afterGamets in whose game-time window ($window either side) the NPC took part in an event
     * or a dialogue, oldest first, at most 500.
     *
     * @return list<array<string, mixed>>
     */
    public function pendingIndividualSummaries(string $npcName, int $afterGamets, int $window): array
    {
        return $this->connection()->fetchAllAssociative("
            SELECT ms.rowid, ms.uid, ms.gamets_truncated, ms.summary, ms.packed_message
            FROM core_memory ms
            WHERE source_type='summary' AND ms.summary IS NOT NULL
              AND (ms.scope IS NULL OR ms.scope='global')
              AND ms.gamets_truncated > ?
              AND (
                    EXISTS (
                        SELECT 1 FROM core_context_event ev
                        WHERE ev.gamets > ms.gamets_truncated - ? AND ev.gamets <= ms.gamets_truncated + ?
                          AND (
                                (CASE WHEN COALESCE(ev.party, '[]') = '[]' THEN COALESCE(ev.people, '') ELSE COALESCE(ev.people, ev.party) END) ILIKE ?
                                OR
                                (CASE WHEN COALESCE(ev.party, '[]') = '[]' THEN COALESCE(ev.people, '') ELSE COALESCE(ev.people, ev.party) END) ILIKE ?
                              )
                    )
                    OR EXISTS (
                        SELECT 1 FROM memory_v mv
                        WHERE mv.gamets > ms.gamets_truncated - ? AND mv.gamets <= ms.gamets_truncated + ?
                          AND (LOWER(COALESCE(mv.speaker, '')) = LOWER(?) OR LOWER(COALESCE(mv.listener, '')) = LOWER(?))
                    )
                  )
            ORDER BY ms.gamets_truncated ASC, ms.rowid ASC
            LIMIT 500", [$afterGamets, $window, $window, '%|'.$npcName.'|%', '%'.$npcName.'%', $window, $window, $npcName, $npcName]);
    }

    /** The text of the newest summary scoped to one NPC, or null. */
    public function latestScopedSummary(string $scope): ?string
    {
        $value = $this->connection()->fetchOne("SELECT summary FROM core_memory WHERE source_type='summary' AND scope = ? AND summary IS NOT NULL ORDER BY gamets_truncated DESC, rowid DESC LIMIT 1", [$scope]);

        return $value === false || $value === null ? null : (string) $value;
    }

    /** Adds one individual (NPC-scoped) summary. */
    public function insertIndividualSummary(int $gametsTruncated, int $n, string $packedMessage, string $summary, int $uid, string $npcName, string $tags): void
    {
        $this->connection()->insert('core_memory', [
            'gamets_truncated' => $gametsTruncated, 'n' => $n, 'packed_message' => $packedMessage, 'summary' => $summary,
            'classifier' => 'individual', 'uid' => $uid, 'companions' => '|'.$npcName.'|', 'scope' => $npcName, 'tags' => $tags,
        ]);
    }

    /** How many summaries a compaction has to write: newer than $maxRow, or with no summary yet. */
    public function compactionCount(int $maxRow): int
    {
        return (int) $this->connection()->fetchOne("SELECT COUNT(*) FROM core_memory WHERE source_type='summary' AND (gamets_truncated > ? OR summary IS NULL)", [$maxRow]);
    }

    /** The summaries a compaction has to write, oldest first. @return list<array<string, mixed>> */
    public function compactionRows(int $maxRow): array
    {
        return $this->connection()->fetchAllAssociative("SELECT gamets_truncated, packed_message, uid, classifier, rowid, companions FROM core_memory WHERE source_type='summary' AND (gamets_truncated > ? OR summary IS NULL) ORDER BY gamets_truncated ASC", [$maxRow]);
    }

    /** The summary row just before a game time, or null. @return array<string, mixed>|null */
    public function previousSummaryBefore(int $gametsTruncated): ?array
    {
        $row = $this->connection()->fetchAssociative("SELECT gamets_truncated, packed_message, uid, classifier, rowid, companions, summary FROM core_memory WHERE source_type='summary' AND gamets_truncated < ? ORDER BY gamets_truncated DESC LIMIT 1", [$gametsTruncated]);

        return $row === false ? null : $row;
    }

    /** Stores a compacted summary with its tags (a missing scope becomes global) and rebuilds its full-text vector. */
    public function saveCompactedSummary(int $rowid, string $summary, string $tags): void
    {
        $this->connection()->executeStatement("UPDATE core_memory SET summary = ?, tags = ?, scope = COALESCE(scope,'global') WHERE rowid = ?", [$summary, $tags, $rowid]);
        $this->refreshSearchVector($rowid);
    }

    /** Deletes every summary memory. */
    public function deleteSummaries(): void
    {
        $this->connection()->executeStatement("DELETE FROM core_memory WHERE source_type='summary'");
    }

    /** Number of memory rows of one source type, such as diary or summary (home dashboard). */
    public function dashboardCountBySource(string $sourceType): int
    {
        return (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM core_memory WHERE source_type = ?', [$sourceType]);
    }

    /** The newest diary memory, as a list of at most one row (home dashboard). @return list<array<string, mixed>> */
    public function dashboardLatestDiary(): array
    {
        return $this->connection()->fetchAllAssociative("SELECT rowid, topic, summary AS content, companions AS people, location, localts, gamets FROM core_memory WHERE source_type='diary' ORDER BY gamets DESC, rowid DESC LIMIT 1");
    }

    /**
     * The newest sent letters and journal notes written for this actor after a game time (content, gamets, topic), at most $limit.
     *
     * @return list<array<string, mixed>>
     */
    public function recentLettersAndNotes(string $actor, int $afterGamets, int $limit): array
    {
        return $this->connection()->fetchAllAssociative(
            "SELECT summary AS content, gamets, topic FROM public.core_memory WHERE source_type='diary' AND companions = ? AND gamets > ? AND (topic='Sent Letter' OR topic='Journal Note') ORDER BY gamets DESC, ts DESC LIMIT ".max(1, $limit),
            [$actor, $afterGamets]
        );
    }

    /** Deletes one memory row. */
    public function deleteRow(int $rowid): void
    {
        $this->connection()->executeStatement('DELETE FROM public.core_memory WHERE rowid = ?', [$rowid]);
    }

    /** Saves the three fields the memory editors change. */
    public function updateEditable(int $rowid, string $summary, string $tags, string $companions): void
    {
        $this->connection()->executeStatement(
            'UPDATE public.core_memory SET summary = ?, tags = ?, companions = ? WHERE rowid = ?',
            [$summary, $tags, $companions, $rowid]
        );
    }

    /** Topic and content of every diary entry, newest first. @return list<array<string,mixed>> */
    public function diaryExport(): array
    {
        return $this->connection()->fetchAllAssociative(
            "SELECT topic, summary AS content FROM public.core_memory WHERE source_type = 'diary' ORDER BY rowid DESC"
        );
    }

    /** The newest diary entries, by game time. @return list<array<string,mixed>> */
    public function recentDiary(int $limit): array
    {
        return $this->connection()->fetchAllAssociative(
            'SELECT a.topic, a.summary AS content, a.tags, a.companions AS people, a.location, a.localts, a.gamets, a.ts, a.sess, a.rowid'
            ." FROM public.core_memory a WHERE a.source_type = 'diary' ORDER BY gamets DESC, rowid DESC LIMIT ?",
            [$limit]
        );
    }

    /** One diary entry (rowid, content, people), or null. @return array<string,mixed>|null */
    public function diaryEntry(int $rowid): ?array
    {
        $row = $this->connection()->fetchAssociative(
            "SELECT rowid, summary AS content, companions AS people FROM public.core_memory WHERE source_type = 'diary' AND rowid = ? LIMIT 1",
            [$rowid]
        );

        return is_array($row) ? $row : null;
    }

    /** The newest summaries with their uid, for the dashboard table. @return list<array<string,mixed>> */
    public function recentSummariesWithUid(int $limit): array
    {
        return $this->connection()->fetchAllAssociative(
            'SELECT gamets_truncated, n, summary, companions, tags, classifier, uid, rowid, packed_message, native_vec'
            ." FROM public.core_memory WHERE source_type = 'summary' ORDER BY gamets_truncated DESC, rowid DESC LIMIT ?",
            [$limit]
        );
    }

    /** The newest summaries with their scope, for the Events and Memories page. @return list<array<string,mixed>> */
    public function recentSummariesWithScope(int $limit): array
    {
        return $this->connection()->fetchAllAssociative(
            'SELECT gamets_truncated, n, summary, companions, tags, classifier, scope, rowid, packed_message, native_vec, status, revision'
            ." FROM public.core_memory WHERE source_type = 'summary' ORDER BY gamets_truncated DESC, rowid DESC LIMIT ?",
            [$limit]
        );
    }

    /**
     * Inserts one diary memory row (column => value, every column a plain scalar); returns false when the statement fails.
     *
     * @param array<string, scalar|null> $row
     */
    public function insertDiaryEntry(array $row): bool
    {
        $columns = array_keys($row);
        foreach ($columns as $column) {
            if (!preg_match('/^[a-z_][a-z0-9_]*$/', (string) $column)) {
                throw new \InvalidArgumentException('Invalid core_memory column.');
            }
        }
        try {
            $this->connection()->executeStatement(
                'INSERT INTO public.core_memory ('.implode(', ', $columns).') VALUES ('.implode(', ', array_fill(0, count($columns), '?')).')',
                array_values($row)
            );
        } catch (\Throwable $error) {
            return false;
        }

        return true;
    }

    /** Uids of the summary memories whose truncated gamets is after $gametsTruncated. @return list<string> */
    public function summaryUidsAfter(int $gametsTruncated): array
    {
        return array_map('strval', $this->connection()->fetchFirstColumn(
            "SELECT uid FROM public.core_memory WHERE source_type = 'summary' AND gamets_truncated > ?",
            [$gametsTruncated]
        ));
    }

    /** Removes every memory (the wipe command). */
    public function deleteAll(): bool
    {
        try {
            $this->connection()->executeStatement('DELETE FROM public.core_memory');
        } catch (DbalException $error) {
            return false;
        }

        return true;
    }

    /** Packs diary and auto-diary log lines that have no summary row yet into global diary summaries. False when the statement failed. */
    public function packMissingDiaries(): bool
    {
        return $this->run("insert into core_memory (gamets_truncated,n,packed_message,summary,classifier,uid,companions,scope)
        select gamets,1,message,message,'diary',uid,
            case
                when nullif(trim(speaker), '') is null then ''
                else '|' || trim(both '|' from trim(speaker)) || '|'
            end,
            'global'
        from core_memory_log
        where event in ('diary','auto_diary')
        and uid not in (select uid from core_memory where source_type='summary' AND classifier in  ('diary','auto_diary'))");
    }

    /** Packs diary log lines newer than this game time into global diary summaries. False when the statement failed. */
    public function packDiariesAfter(int $maxRow): bool
    {
        return $this->run("insert into core_memory (gamets_truncated,n,packed_message,summary,classifier,uid,companions,scope)
                                    select gamets,1,message,message,'diary',uid,
                                        case
                                            when nullif(trim(speaker), '') is null then ''
                                            else '|' || trim(both '|' from trim(speaker)) || '|'
                                        end,
                                        'global'
                                    from core_memory_log
                                    where event='diary'
                                    and gamets>$maxRow
                                ");
    }

    /**
     * Packs the dialogue rows newer than $maxRow and older than $minRowTs into scene summaries: queues are cut at location changes and
     * time buckets of $pfi game-time units, and a queue needs $minEventsPerSummary rows. False when the statement failed.
     */
    public function packDialogueSummaries(int $maxRow, int $minRowTs, int $pfi, int $minEventsPerSummary): bool
    {
        $query="insert into core_memory (gamets_truncated,n,packed_message,summary,classifier,uid,scope,companions)
                                with source_rows as (
                                    select
                                        uid,
                                        gamets,
                                        coalesce(ts, 0) as ts,
                                        message,
                                        speaker,
                                        listener,
                                        round(gamets::numeric/$pfi, 0) as time_bucket,
                                        trim(regexp_replace(coalesce(
                                            substring(message from '(?i)\\(context\\s+(?:new\\s+)?location:\\s*([^,\\)]+)'),
                                            substring(message from '(?i)\\(at\\s+([^\\)]+)\\)'),
                                            ''
                                        ), '\\s+', ' ', 'g')) as location_key
                                    from memory_v
                                    where message not ilike 'Dear Diary%'
                                      and gamets>$maxRow
                                ),
                                location_grouped_rows as (
                                    select
                                        *,
                                        count(location_key) filter (where location_key <> '') over (
                                            order by gamets asc, ts asc, uid asc
                                            rows between unbounded preceding and current row
                                        ) as location_group
                                    from source_rows
                                ),
                                normalized_rows as (
                                    select
                                        uid,
                                        gamets,
                                        ts,
                                        message,
                                        speaker,
                                        listener,
                                        time_bucket,
                                        case
                                            when location_group=0 then null
                                            else lower(max(nullif(location_key, '')) over (partition by location_group))
                                        end as location_key
                                    from location_grouped_rows
                                ),
                                queue_boundaries as (
                                    select
                                        uid,
                                        gamets,
                                        ts,
                                        message,
                                        speaker,
                                        listener,
                                        time_bucket,
                                        location_key,
                                        lag(location_key) over (order by gamets asc, ts asc, uid asc) as prev_location_key,
                                        lag(time_bucket) over (order by gamets asc, ts asc, uid asc) as prev_time_bucket
                                    from normalized_rows
                                ),
                                queued_rows as (
                                    select
                                        uid,
                                        gamets,
                                        ts,
                                        message,
                                        speaker,
                                        listener,
                                        case
                                            when prev_time_bucket is null then 1
                                            when location_key is null then 1
                                            when prev_location_key is null then 1
                                            when location_key<>prev_location_key then 1
                                            when time_bucket<>prev_time_bucket then 1
                                            else 0
                                        end as is_new_queue
                                    from queue_boundaries
                                ),
                                grouped_rows as (
                                    select
                                        uid,
                                        gamets,
                                        ts,
                                        message,
                                        speaker,
                                        listener,
                                        sum(is_new_queue) over (
                                            order by gamets asc, ts asc, uid asc
                                            rows between unbounded preceding and current row
                                        ) as queue_id
                                    from queued_rows
                                ),
                                grouped_summaries as (
                                    select
                                        queue_id,
                                        max(gamets) as gamets_truncated,
                                        count(*) as n,
                                        STRING_AGG(message, chr(13) || chr(10) || chr(13) || chr(10) order by gamets asc, ts asc, uid asc) AS packed_message,
                                        NULL as summary,
                                        'dialogue' as classifier,
                                        max(uid) as uid,
                                        'global' as scope
                                    from grouped_rows
                                    group by queue_id
                                    having count(*)>=$minEventsPerSummary
                                ),
                                queue_participants as (
                                    select queue_id, '|' || string_agg(name, '|' order by name) || '|' as companions
                                    from (
                                        select distinct
                                            queue_id,
                                            trim(regexp_replace(person, '\\s*\\([^)]*\\)\\s*$', '', 'g')) as name
                                        from grouped_rows
                                        cross join lateral unnest(array[speaker, listener]) as participant(person)
                                        where lower(trim(person)) not in ('', '-', '--', 'unknown', 'the narrator')
                                    ) participant_names
                                    where name <> ''
                                    group by queue_id
                                )
                                select * from (
                                    select
                                        summaries.gamets_truncated,
                                        summaries.n,
                                        summaries.packed_message,
                                        summaries.summary,
                                        summaries.classifier,
                                        summaries.uid,
                                        summaries.scope,
                                        participants.companions
                                    from grouped_summaries summaries
                                    left join queue_participants participants on participants.queue_id=summaries.queue_id
                                    order by summaries.gamets_truncated asc
                                ) as T
                                where gamets_truncated>$maxRow and gamets_truncated<$minRowTs";

        return $this->run($query);
    }

    /** Runs one packing statement; its failure is reported, never thrown, as the legacy query() did. */
    private function run(string $sql): bool
    {
        try {
            $this->connection()->executeStatement($sql);
        } catch (\Doctrine\DBAL\Exception) {
            return false;
        }

        return true;
    }

    /**
     * The game timestamp of the newest summary row, as a one-row list (empty when there is no summary): gamets_truncated.
     *
     * @return list<array<string, mixed>>
     */
    public function lastSummaryGameTimestamp(): array
    {
        try {
            return $this->connection()->fetchAllAssociative("SELECT gamets_truncated FROM core_memory WHERE source_type = 'summary' ORDER BY gamets_truncated DESC LIMIT 1");
        } catch (\Doctrine\DBAL\Exception) {
            return [];
        }
    }

    // Memory administration (managers/MemoryManager/MemoryEditor). They run inside the editor's management transaction.

    /**
     * Locks the given rows for an edit and returns their editable state (rowid, source_type, status, revision, summary, tags,
     * companions), in rowid order. Rows that do not exist are absent.
     *
     * @param list<int> $rowids
     * @return list<array<string, mixed>>
     */
    public function lockEditable(array $rowids): array
    {
        return $this->connection()->fetchAllAssociative(
            'SELECT rowid,source_type,status,revision,summary,tags,companions FROM public.core_memory
             WHERE rowid = ANY(CAST(? AS bigint[])) ORDER BY rowid FOR UPDATE',
            ['{' . implode(',', array_map('intval', $rowids)) . '}']
        );
    }

    /**
     * Writes one row's editable state and raises its revision, only while the revision is still $expectedRevision. A changed text
     * clears the embedding; the caller then calls refreshSearchVector(). Returns whether it was written.
     */
    public function writeEditable(int $rowid, int $expectedRevision, string $status, ?string $summary, ?string $tags, ?string $companions): bool
    {
        return $this->connection()->executeStatement(
            'UPDATE public.core_memory SET status=?,summary=?,tags=?,companions=?,revision=revision+1,
                embedding=CASE WHEN summary IS DISTINCT FROM CAST(? AS text) THEN NULL ELSE embedding END
             WHERE rowid=? AND revision=?',
            [$status, $summary, $tags, $companions, $summary, $rowid, $expectedRevision]
        ) === 1;
    }
}
