<?php

// Reads core_context_event. Writes stay with the statements that own them, so this DAO holds no lock; the only update it owns
// is an event's context_metadata (deferred references, docs/RUNTIME-ACTORS.md section 4.2).

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Synth\Core\Entities\Base\AbstractContextEvent;
use Doctrine\DBAL\Exception as DbalException;

/** Finds rows of core_context_event. */
class ContextEventDao
{
    /** The legacy (no native session) in-flight chat rows' delivery states that a speech row counts as live. */
    private const LIVE_CHAT = "synth_session_id IS NULL AND COALESCE(delivery_state, 'emitted') <> 'aborted'";
    use UsesEntityManager;
    use TextRows;

    /** One row by its primary key, or null. */
    public function find(int|string $rowid): ?AbstractContextEvent
    {
        return $this->fresh()->find(AbstractContextEvent::class, $rowid);
    }

    /** The newest $limit event texts of the given types, newest first. @param list<string> $types @return list<array<string, mixed>> */
    public function recentDataByType(array $types, int $limit): array
    {
        if ($types === []) return [];
        $marks = implode(',', array_fill(0, count($types), '?'));

        return $this->connection()->fetchAllAssociative(
            "SELECT data from core_context_event where type in ({$marks}) order by gamets desc limit {$limit} offset 0",
            array_values($types)
        );
    }

    /**
     * The in-game hours spanned by the newest $limit visible chat events that mention an actor, as a row with hour_threshold (NULL when
     * there are none). $visibleChatSql is the fixed delivery-state condition built by synthBuildChatDeliveryStateSql().
     *
     * @return array<string, mixed>|null
     */
    public function chatSpanForActor(string $actor, string $visibleChatSql, int $limit): ?array
    {
        $row = $this->connection()->fetchAssociative(
            "SELECT
            (MAX(gamets) - MIN(gamets)) * 0.0000024 AS hour_threshold
        FROM (
            SELECT gamets
            FROM core_context_event
            WHERE type='chat'
            AND {$visibleChatSql}
            and people LIKE '%'||?||'%'
            ORDER BY gamets DESC
            LIMIT {$limit}
        ) AS recent_events",
            [$actor]
        );

        return $row === false ? null : $row;
    }

    /** Rows ordered by primary key, at most $limit. @return list<AbstractContextEvent> */
    public function findAll(int $limit = 1000): array
    {
        return array_values($this->fresh()->getRepository(AbstractContextEvent::class)->findBy([], ['rowid' => 'ASC'], max(1, $limit)));
    }

    private const ADVENTURE_TYPES = "type IN ('im_alive', 'chat', 'infoaction', 'rpg_lvlup', 'rechat', 'quest', 'itemfound', 'inputtext', 'goodnight', 'goodmorning', 'death', 'combatendmighty', 'combatend', 'lockpicked')";

    /**
     * The game days holding adventure-log events, oldest first: day (gamets / 10,000,000, the game's day length) and the
     * number of events that day.
     *
     * @return list<array{day: int, events: int}>
     */
    public function adventureGameDays(): array
    {
        return array_map(static fn (array $row): array => ['day' => (int) $row['day'], 'events' => (int) $row['events']],
            $this->connection()->fetchAllAssociative('SELECT floor(gamets / 10000000)::bigint AS day, count(*) AS events
                FROM public.core_context_event WHERE '.self::ADVENTURE_TYPES.' AND gamets > 0 GROUP BY 1 ORDER BY 1'));
    }

    /** The adventure-log events of one game day, oldest first, at most $limit. @return list<array<string, mixed>> */
    public function adventureEventsOfGameDay(int $day, int $limit): array
    {
        return $this->connection()->fetchAllAssociative('SELECT rowid, type, data, people, location, localts, gamets
            FROM public.core_context_event WHERE '.self::ADVENTURE_TYPES.' AND gamets >= ? AND gamets < ?
            ORDER BY gamets ASC, rowid ASC LIMIT '.max(1, $limit), [$day * 10000000, ($day + 1) * 10000000]);
    }

    /** Every event type with its count, by type (the Event Log's type filter). @return list<array{type: string, total: int}> */
    public function typeCounts(): array
    {
        return array_map(static fn (array $row): array => ['type' => (string) $row['type'], 'total' => (int) $row['total']],
            $this->connection()->fetchAllAssociative('SELECT type, COUNT(*) AS total FROM public.core_context_event
                WHERE type IS NOT NULL GROUP BY type ORDER BY type ASC'));
    }

    /** The people column of every event in a game-time window (from exclusive, to inclusive). @return list<array<string, mixed>> */
    public function peopleBetween(int $gametsFrom, int $gametsTo): array
    {
        return $this->connection()->fetchAllAssociative('SELECT people FROM core_context_event WHERE gamets > ? AND gamets <= ?', [$gametsFrom, $gametsTo]);
    }

    /** How many context events there are, or null when the count fails. */
    public function countRows(): ?int
    {
        try {
            return (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM public.core_context_event');
        } catch (\Doctrine\DBAL\Exception $error) {
            return null;
        }
    }

    /** Number of events, all or of one type (home dashboard). */
    public function dashboardCount(?string $type = null): int
    {
        if ($type === null) {
            return (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM core_context_event');
        }

        return (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM core_context_event WHERE type = ?', [$type]);
    }

    /**
     * Newest events by ts, optionally of these types only (home dashboard).
     *
     * @param list<string>|null $types
     * @return list<array<string, mixed>>
     */
    public function dashboardRecent(?array $types, int $limit): array
    {
        $where = '';
        $params = [];
        if ($types !== null) {
            $where = ' WHERE type IN ('.implode(',', array_fill(0, count($types), '?')).')';
            $params = array_values($types);
        }

        return $this->connection()->fetchAllAssociative(
            'SELECT type, data, people, location, gamets, localts, ts FROM core_context_event'.$where.' ORDER BY ts DESC LIMIT '.max(1, $limit),
            $params
        );
    }

    /** Event counts per type, most frequent first, optionally scoped to one playthrough (home dashboard). @return list<array<string, mixed>> */
    public function dashboardTypeCounts(?string $playthroughId = null): array
    {
        if ($playthroughId === null || trim($playthroughId) === '') {
            return $this->connection()->fetchAllAssociative(
                'SELECT type, COUNT(*) AS event_count FROM public.core_context_event WHERE type IS NOT NULL GROUP BY type ORDER BY COUNT(*) DESC, type ASC'
            );
        }

        return $this->connection()->fetchAllAssociative(
            "SELECT e.type, COUNT(*) AS event_count
               FROM public.core_context_event e
               LEFT JOIN public.core_runtime_session rs ON rs.session_id = e.synth_session_id
              WHERE e.type IS NOT NULL
                AND (
                    e.sess = :pt
                    OR rs.playthrough_id = :pt
                    OR e.context_metadata->>'playthrough_id' = :pt
                    OR EXISTS (SELECT 1 FROM public.core_history_event h WHERE h.eventlog_rowid = e.rowid AND h.playthrough_id = :pt)
                )
              GROUP BY e.type
              ORDER BY COUNT(*) DESC, e.type ASC",
            ['pt' => trim($playthroughId)]
        );
    }

    /** The newest world_context event, as a list of at most one row (home dashboard). @return list<array<string, mixed>> */
    public function dashboardLatestWorldContext(): array
    {
        return $this->connection()->fetchAllAssociative("SELECT data, location, party, gamets, localts, ts FROM core_context_event WHERE type='world_context' ORDER BY gamets DESC, ts DESC LIMIT 1");
    }

    /** Highest gamets across all events, or null when there are none. */
    public function maxGamets(): ?int
    {
        $max = $this->connection()->fetchOne('SELECT MAX(gamets) FROM public.core_context_event');

        return $max === false || $max === null ? null : (int) $max;
    }

    /** The newest player input events (typed or spoken), newest first, at most $limit. @return list<array<string, mixed>> */
    public function latestPlayerInputs(int $limit): array
    {
        return $this->connection()->fetchAllAssociative(
            "SELECT data, type, gamets, ts FROM core_context_event WHERE type IN ('inputtext','inputtext_s') ORDER BY gamets DESC, ts DESC LIMIT ".max(1, $limit)
        );
    }

    /** The highest gamets and the newest ts recorded at it, as stored; both null when there are no events. @return array{last_gamets: mixed, ts: mixed} */
    public function latestPosition(): array
    {
        $last = $this->connection()->fetchOne('SELECT max(gamets) FROM core_context_event');
        $ts = $this->connection()->fetchOne('SELECT max(ts) FROM core_context_event WHERE gamets = ?', [$last === false ? null : $last]);

        return ['last_gamets' => $last === false ? null : $last, 'ts' => $ts === false ? null : $ts];
    }

    /** Deletes every event and returns how many went. */
    public function deleteAll(): int
    {
        return (int) $this->connection()->executeStatement('DELETE FROM public.core_context_event');
    }

    /** Deletes the newest $count events (gamets, ts, localts, rowid) whose type is not in $excludedTypes. */
    public function deleteLatestExcluding(array $excludedTypes, int $count): void
    {
        [$in, $params] = $this->typeList($excludedTypes);
        $this->connection()->executeStatement(
            'DELETE FROM public.core_context_event WHERE rowid IN (SELECT rowid FROM public.core_context_event'
            ." WHERE type NOT IN ($in) ORDER BY gamets DESC, ts DESC, localts DESC, rowid DESC LIMIT ?)",
            array_merge($params, [$count])
        );
    }

    /** Which of $rowids still exist. @param list<int> $rowids @return list<int> */
    public function existingRowids(array $rowids): array
    {
        if ($rowids === []) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($rowids), '?'));

        return array_map('intval', $this->connection()->fetchFirstColumn(
            "SELECT rowid FROM public.core_context_event WHERE rowid IN ($marks)",
            array_values($rowids)
        ));
    }

    /** $value as a quoted SQL literal, for a where fragment a caller still builds as text. */
    public function quoteLiteral(string $value): string
    {
        return $this->connection()->quote($value);
    }

    /** The event log visibility filter: none of the excluded types, and only $selectedType when one is given. @param list<string> $excludedTypes */
    public function visibleWhereSql(array $excludedTypes, string $selectedType): string
    {
        $escapedTypes = array_map(function ($type) {
            return $this->quoteLiteral(strval($type));
        }, $excludedTypes);

        $clauses = [
            "type NOT IN (" . implode(',', $escapedTypes) . ")",
        ];

        if ($selectedType !== '') {
            $clauses[] = "type = " . $this->quoteLiteral($selectedType);
        }

        return implode(' AND ', $clauses);
    }

    // Match one NPC token without allowing partial-name matches or far-away audience markers.
    /** The people filter for one NPC name on $peopleColumn (an already checked column reference). */
    public function peopleMatchSql(string $npcName, string $peopleColumn): string
    {
        $quotedNpcName = $this->quoteLiteral($npcName);
        return "EXISTS (
            SELECT 1
            FROM unnest(string_to_array(trim(BOTH '|' FROM COALESCE({$peopleColumn}, '')), '|')) AS synth_person(person_name)
            WHERE lower(regexp_replace(btrim(synth_person.person_name), ' \\((busy|hostile|in combat|restrained)\\)$', '', 'i')) = lower({$quotedNpcName})
        )";
    }

    /** Every visible event type (not excluded) with its count, by type. @param list<string> $excludedTypes @return list<array<string, mixed>> */
    public function visibleTypeCounts(array $excludedTypes): array
    {
        [$in, $params] = $this->typeList($excludedTypes);

        return $this->connection()->fetchAllAssociative(
            "SELECT type, COUNT(*) AS total FROM core_context_event WHERE type NOT IN ($in) GROUP BY type ORDER BY type ASC",
            $params
        );
    }

    /**
     * The rowids of the newest visible events (not excluded; of $selectedType when given) in the event log's display order
     * (localts, rowid, gamets, ts, all descending).
     *
     * @param list<string> $excludedTypes
     * @return list<int>
     */
    public function latestVisibleRowids(array $excludedTypes, ?string $selectedType, int $limit): array
    {
        [$where, $params] = $this->visibleWhere($excludedTypes, $selectedType, null);

        return array_map('intval', $this->connection()->fetchFirstColumn(
            "SELECT rowid FROM core_context_event WHERE $where ORDER BY localts DESC, rowid DESC, gamets DESC, ts DESC LIMIT ".max(1, $limit),
            $params
        ));
    }

    /**
     * True when this event exists and its type is not excluded. A failed statement reads as no
     * row, as the legacy fetchOne did, so the caller reports it unavailable and deletes nothing.
     *
     * @param list<string> $excludedTypes
     */
    public function visibleRowExists(int $rowid, array $excludedTypes): bool
    {
        [$in, $params] = $this->typeList($excludedTypes);

        try {
            return $this->connection()->fetchOne("SELECT rowid FROM core_context_event WHERE rowid = ? AND type NOT IN ($in) LIMIT 1", [$rowid, ...$params]) !== false;
        } catch (DbalException $error) {
            return false;
        }
    }

    /** Deletes the given events. @param list<int> $rowids */
    public function deleteRowids(array $rowids): void
    {
        if ($rowids === []) {
            return;
        }
        $marks = implode(',', array_fill(0, count($rowids), '?'));
        $this->connection()->executeStatement("DELETE FROM public.core_context_event WHERE rowid IN ($marks)", array_values($rowids));
    }

    /** Events whose type is not excluded. @param list<string> $excludedTypes */
    public function countExcluding(array $excludedTypes): int
    {
        [$in, $params] = $this->typeList($excludedTypes);

        return intval($this->connection()->fetchOne("SELECT COUNT(*) FROM public.core_context_event WHERE type NOT IN ($in)", $params));
    }

    /**
     * One page of events whose type is not excluded, newest game time first.
     *
     * @param list<string> $excludedTypes
     * @return list<array<string,mixed>>
     */
    public function pageExcluding(array $excludedTypes, int $limit, int $offset): array
    {
        [$in, $params] = $this->typeList($excludedTypes);

        return $this->connection()->fetchAllAssociative(
            'SELECT type, data, gamets, localts, ts, rowid FROM public.core_context_event a'
            ." WHERE type NOT IN ($in) ORDER BY gamets DESC, ts DESC, localts DESC, rowid DESC LIMIT ? OFFSET ?",
            array_merge($params, [$limit, $offset])
        );
    }

    /** Every event with all columns, newest ts first. @return list<array<string,mixed>> */
    public function allNewestTsFirst(): array
    {
        return $this->connection()->fetchAllAssociative('SELECT a.*, rowid FROM public.core_context_event a ORDER BY ts DESC');
    }

    /**
     * Events for the Events page and its API: types not in $excludedTypes (and equal to $selectedType when given), or only
     * the types in $onlyTypes when that is given, filtered by game time or by row id, in the page order.
     *
     * @param list<string>      $excludedTypes
     * @param list<string>|null $onlyTypes
     * @return list<array<string,mixed>>
     */
    public function visible(array $excludedTypes, ?string $selectedType, ?array $onlyTypes, int $limit, int $offset = 0, int $sinceGamets = 0, int $sinceRowid = 0): array
    {
        [$where, $params] = $this->visibleWhere($excludedTypes, $selectedType, $onlyTypes);
        $paged = false;
        if ($sinceGamets > 0) {
            $where .= ' AND gamets >= ?';
            $params[] = $sinceGamets;
        } elseif ($sinceRowid > 0) {
            $where .= ' AND rowid > ?';
            $params[] = $sinceRowid;
            $limit = 50;
        } else {
            $paged = true;
        }
        $sql = 'SELECT type, data, people, gamets, localts, ts, rowid FROM public.core_context_event a WHERE '.$where
            .' ORDER BY localts DESC, rowid DESC, gamets DESC, ts DESC LIMIT ?';
        $params[] = $limit;
        if ($paged) {
            $sql .= ' OFFSET ?';
            $params[] = $offset;
        }

        return $this->connection()->fetchAllAssociative($sql, $params);
    }

    /** Number of events the same filter as visible() selects. @param list<string> $excludedTypes @param list<string>|null $onlyTypes */
    public function countVisible(array $excludedTypes, ?string $selectedType, ?array $onlyTypes): int
    {
        [$where, $params] = $this->visibleWhere($excludedTypes, $selectedType, $onlyTypes);

        return intval($this->connection()->fetchOne("SELECT COUNT(*) FROM public.core_context_event WHERE $where", $params));
    }

    /**
     * Of the newest $scan events, those whose type is in $types, newest first.
     *
     * @param list<string> $types
     * @return list<array<string,mixed>>
     */
    public function recentOfTypes(array $types, int $scan = 5000): array
    {
        [$in, $params] = $this->typeList($types);

        return $this->connection()->fetchAllAssociative(
            'SELECT rowid, type, data, party FROM (SELECT rowid, type, data, party FROM public.core_context_event ORDER BY rowid DESC LIMIT ?) recent'
            ." WHERE type IN ($in) ORDER BY rowid DESC",
            array_merge([$scan], $params)
        );
    }

    /**
     * Count per type among the newest $scan events, leaving out $excludedTypes; most frequent first.
     *
     * @param list<string> $excludedTypes
     * @return list<array<string,mixed>>
     */
    public function recentTypeCounts(array $excludedTypes, int $scan = 5000): array
    {
        [$in, $params] = $this->typeList($excludedTypes);

        return $this->connection()->fetchAllAssociative(
            'SELECT type, COUNT(*) AS count FROM (SELECT rowid, type FROM public.core_context_event ORDER BY rowid DESC LIMIT ?) recent'
            ." WHERE type NOT IN ($in) GROUP BY type ORDER BY COUNT(*) DESC, LOWER(type) ASC",
            array_merge([$scan], $params)
        );
    }

    /** @return array{0: string, 1: list<string>} placeholders and values; an empty list matches no type name */
    private function typeList(array $types): array
    {
        $types = array_values(array_map('strval', $types));
        if ($types === []) {
            return ['NULL', []];
        }

        return [implode(',', array_fill(0, count($types), '?')), $types];
    }

    /** @return array{0: string, 1: list<string>} */
    private function visibleWhere(array $excludedTypes, ?string $selectedType, ?array $onlyTypes): array
    {
        if ($onlyTypes !== null) {
            [$in, $params] = $this->typeList($onlyTypes);

            return ["type IN ($in)", $params];
        }
        [$in, $params] = $this->typeList($excludedTypes);
        $where = "type NOT IN ($in)";
        if ($selectedType !== null && $selectedType !== '') {
            $where .= ' AND type = ?';
            $params[] = $selectedType;
        }

        return [$where, $params];
    }

    /**
     * The newest context events (by rowid, descending) other than prompts, settings and inputs whose people or data mention
     * this name without regard to case.
     *
     * @return list<array{rowid: string, type: string, data: string|null, gamets: string|null, people: string|null, location: string|null}>
     */
    public function recentMentioning(string $name, int $limit): array
    {
        return self::textRows($this->connection()->fetchAllAssociative(
            "SELECT rowid, type, data, gamets, people, location
             FROM core_context_event
             WHERE type NOT IN ('prechat','setconf','status_msg','user_input','npc_snapshot','playerinfo')
               AND (
                    POSITION(LOWER(:p1) IN LOWER(COALESCE(people, ''))) > 0
                    OR POSITION(LOWER(:p1) IN LOWER(COALESCE(data, ''))) > 0
               )
             ORDER BY rowid DESC
             LIMIT :p2",
            ['p1' => $name, 'p2' => $limit]
        ));
    }

    /**
     * Marks legacy chat rows (no native session) whose delivery state (NULL counts as 'emitted') is one of $states as aborted;
     * only the rows carrying one of $utteranceIds when those are given. False when the statement fails.
     *
     * @param list<string> $states
     * @param list<string>|null $utteranceIds
     */
    public function abortInFlightChat(array $states, ?array $utteranceIds = null): bool
    {
        if ($states === [] || ($utteranceIds !== null && $utteranceIds === [])) {
            return true;
        }
        $sql = "UPDATE public.core_context_event SET delivery_state = 'aborted' WHERE type = 'chat' AND synth_session_id IS NULL AND COALESCE(delivery_state, 'emitted') IN ("
            .implode(', ', array_fill(0, count($states), '?')).')';
        $parameters = array_map('strval', $states);
        if ($utteranceIds !== null) {
            $sql .= ' AND utterance_id IN ('.implode(', ', array_fill(0, count($utteranceIds), '?')).')';
            array_push($parameters, ...array_map('strval', $utteranceIds));
        }
        try {
            $this->connection()->executeStatement($sql, array_values($parameters));
        } catch (DbalException $error) {
            return false;
        }

        return true;
    }

    /** Row ids of the live legacy chat rows of one utterance, newest first. @return list<int> */
    public function liveChatRowIdsForUtterance(string $utteranceId): array
    {
        return array_map('intval', $this->connection()->fetchFirstColumn(
            "SELECT rowid FROM public.core_context_event WHERE type = 'chat' AND utterance_id = ? AND ".self::LIVE_CHAT.' ORDER BY rowid DESC',
            [$utteranceId]
        ));
    }

    /** Live legacy chat rows at one gamets whose text starts with "<speaker>:", newest first (rowid, gamets, data). @return list<array<string, mixed>> */
    public function liveChatRowsBySpeakerAtGamets(int $gamets, string $speaker, int $limit = 40): array
    {
        return $this->connection()->fetchAllAssociative(
            "SELECT rowid, gamets, data FROM public.core_context_event WHERE gamets = ? AND type = 'chat' AND ".self::LIVE_CHAT
            .' AND data ILIKE ? ORDER BY ts DESC, rowid DESC LIMIT '.max(1, $limit),
            [$gamets, $speaker.':%']
        );
    }

    /** Live legacy chat rows received after $sinceLocalts whose text starts with "<speaker>:", newest first (rowid, gamets, data). @return list<array<string, mixed>> */
    public function recentLiveChatRowsBySpeaker(string $speaker, int $sinceLocalts, int $limit = 60): array
    {
        return $this->connection()->fetchAllAssociative(
            "SELECT rowid, gamets, data FROM public.core_context_event WHERE type = 'chat' AND ".self::LIVE_CHAT
            .' AND localts > ? AND data ILIKE ? ORDER BY rowid DESC LIMIT '.max(1, $limit),
            [$sinceLocalts, $speaker.':%']
        );
    }

    /** Sets the delivery state of one live legacy chat row; an aborted row stays aborted. */
    public function setLiveChatDeliveryState(int $rowid, string $state): bool
    {
        try {
            $this->connection()->executeStatement(
                'UPDATE public.core_context_event SET delivery_state = ? WHERE rowid = ? AND '.self::LIVE_CHAT,
                [$state, $rowid]
            );
        } catch (DbalException $error) {
            return false;
        }

        return true;
    }

    /** Sets the delivery state of the live legacy chat rows of one utterance. */
    public function setLiveChatDeliveryStateForUtterance(string $utteranceId, string $state): bool
    {
        try {
            $this->connection()->executeStatement(
                "UPDATE public.core_context_event SET delivery_state = ? WHERE type = 'chat' AND utterance_id = ? AND ".self::LIVE_CHAT,
                [$state, $utteranceId]
            );
        } catch (DbalException $error) {
            return false;
        }

        return true;
    }

    /** Newest live legacy chat row whose text is exactly $text (and, when given, whose people contain $speaker), or null. */
    public function latestLiveChatRowId(string $text, string $speaker = ''): ?int
    {
        $sql = "SELECT rowid FROM public.core_context_event WHERE type = 'chat' AND ".self::LIVE_CHAT.' AND data = ?';
        $parameters = [$text];
        if ($speaker !== '') {
            $sql .= " AND people ILIKE '%' || ? || '%'";
            $parameters[] = $speaker;
        }
        $rowid = $this->connection()->fetchOne($sql.' ORDER BY rowid DESC LIMIT 1', $parameters);

        return $rowid === false ? null : (int) $rowid;
    }

    /** The party column of the newest row of this type by rowid, or null. */
    public function latestPartyByRowid(string $type): ?string
    {
        $party = $this->connection()->fetchOne('SELECT party FROM public.core_context_event WHERE type = ? ORDER BY rowid DESC LIMIT 1', [$type]);

        return $party === false || $party === null ? null : (string) $party;
    }

    /** The party column of the newest row of this type by gamets then rowid, or null. */
    public function latestPartyByGamets(string $type): ?string
    {
        $party = $this->connection()->fetchOne('SELECT party FROM public.core_context_event WHERE type = ? ORDER BY gamets DESC, rowid DESC LIMIT 1', [$type]);

        return $party === false || $party === null ? null : (string) $party;
    }

    /** Gives the SYNTH rows received since $cutoffLocalts that still carry a placeholder gamets (5 or less) the real $gamets. */
    public function adoptRecentSynthGamets(int $gamets, int $cutoffLocalts): bool
    {
        try {
            $this->connection()->executeStatement(
                "UPDATE public.core_context_event SET gamets = ? WHERE sess = 'synth' AND gamets <= 5 AND localts >= ?",
                [$gamets, $cutoffLocalts]
            );
        } catch (DbalException $error) {
            return false;
        }

        return true;
    }

    /** Removes every event row (the wipe command). */
    public function wipe(): bool
    {
        try {
            $this->connection()->executeStatement('DELETE FROM public.core_context_event');
        } catch (DbalException $error) {
            return false;
        }

        return true;
    }

    /** Removes the chat and prechat rows received after $sinceLocalts whose text contains $needle (a literal substring, as the legacy LIKE matched it). */
    public function deleteRecentChatContaining(string $needle, int $sinceLocalts): bool
    {
        try {
            $this->connection()->executeStatement(
                "DELETE FROM public.core_context_event WHERE type IN ('chat', 'prechat') AND data LIKE ? AND localts > ?",
                ['%'.$needle.'%', $sinceLocalts]
            );
        } catch (DbalException $error) {
            return false;
        }

        return true;
    }

    /** Gamets and ts of the newest row (by rowid), or null when there are none. @return array{gamets: mixed, ts: mixed}|null */
    public function newestTimes(): ?array
    {
        $row = $this->connection()->fetchAssociative('SELECT gamets, ts FROM public.core_context_event ORDER BY rowid DESC LIMIT 1');

        return $row === false ? null : $row;
    }

    /** The text of the newest chat row by gamets, or null when there is none. */
    public function latestChatData(): ?string
    {
        $data = $this->connection()->fetchOne("SELECT data FROM public.core_context_event WHERE type = 'chat' ORDER BY gamets DESC LIMIT 1");

        return $data === false || $data === null ? null : (string) $data;
    }

    /** Whether a user_input row newer than $ts exists. */
    public function hasUserInputAfter(int|string $ts): bool
    {
        try {
            return $this->connection()->fetchOne("SELECT rowid FROM public.core_context_event WHERE type = 'user_input' AND ts > ? ORDER BY rowid DESC LIMIT 1", [$ts]) !== false;
        } catch (DbalException $error) {
            return false;
        }
    }

    /** The type of the newest row (by gamets, then ts) among the given types, or null when there is none or the read fails. @param list<string> $types */
    public function latestTypeAmong(array $types): ?string
    {
        if ($types === []) {
            return null;
        }
        try {
            $type = $this->connection()->fetchOne(
                'SELECT type FROM public.core_context_event WHERE type IN ('.implode(', ', array_fill(0, count($types), '?')).') ORDER BY gamets DESC, ts DESC LIMIT 1',
                array_map('strval', array_values($types))
            );
        } catch (DbalException $error) {
            return null;
        }

        return $type === false || $type === null ? null : (string) $type;
    }

    /** How many rechat and player-input rows are newer (by gamets) than the newest narration row; null when the read fails. */
    public function countSinceNarration(): ?int
    {
        try {
            return (int) $this->connection()->fetchOne(
                "SELECT COUNT(*) FROM public.core_context_event WHERE type IN ('rechat', 'inputtext', 'inputtext_s')
                 AND gamets > (SELECT COALESCE(MAX(gamets), 0) FROM public.core_context_event WHERE type = 'narration')"
            );
        } catch (DbalException $error) {
            return null;
        }
    }

    /**
     * The newest event of this type that carries a party payload (by game time, then insert time): party, localts, ts.
     *
     * @return array<string, mixed>|null
     */
    public function latestPartyRow(string $type): ?array
    {
        return $this->firstRow(
            "SELECT party, localts, ts FROM core_context_event WHERE type = :type AND COALESCE(party, '') <> '' ORDER BY gamets DESC, ts DESC LIMIT 1 OFFSET 0",
            ['type' => $type]
        );
    }

    /**
     * The newest events of this type that carry a party payload, by game time: gamets, party, ts.
     *
     * @return list<array<string, mixed>>
     */
    public function latestPartyRows(string $type, int $limit): array
    {
        return $this->rows(
            "SELECT gamets, party, ts FROM core_context_event WHERE type = :type AND COALESCE(party, '') <> '' ORDER BY gamets DESC LIMIT {$limit} OFFSET 0",
            ['type' => $type]
        );
    }

    /**
     * The newest world-context payload row by local time: party and data text.
     *
     * @return array<string, mixed>|null
     */
    public function latestWorldContextRow(): ?array
    {
        return $this->firstRow(
            "SELECT party, data FROM core_context_event WHERE type = 'world_context' AND COALESCE(party, '') <> '' ORDER BY localts DESC, ts DESC, rowid DESC LIMIT 1",
            []
        );
    }

    /**
     * Recent player/NPC input rows that name their audience: rowid, type, data, people, newest first, at most 120.
     *
     * @return list<array<string, mixed>>
     */
    public function recentInputRowsWithPeople(int $cutoff): array
    {
        return $this->rows(
            "SELECT rowid, type, data, people FROM core_context_event
             WHERE localts > :cutoff AND type IN ('chat','prechat','inputtext','inputtext_s','narrator_inputtext')
               AND people IS NOT NULL AND TRIM(people) <> '' ORDER BY rowid DESC LIMIT 120",
            ['cutoff' => $cutoff]
        );
    }

    /**
     * The ten newest info-action, item-found and item-transfer events by game time: gamets, data, ts, type.
     *
     * @return list<array<string, mixed>>
     */
    public function recentItemAndActionEvents(): array
    {
        return $this->rows(
            "SELECT gamets, data, ts, type FROM core_context_event WHERE type IN ('infoaction','itemfound','itemtransfer') ORDER BY gamets DESC LIMIT 10 OFFSET 0",
            []
        );
    }

    /**
     * Input-text events whose audience contains this actor name (a LIKE match, wildcards in the name keep their meaning),
     * newest first: gamets, data, ts.
     *
     * @return list<array<string, mixed>>
     */
    public function inputEventsForActor(string $actor): array
    {
        return $this->rows(
            "SELECT gamets, data, ts FROM core_context_event
             WHERE type IN ('inputtext','inputtext_s','narrator_inputtext') AND people LIKE '%' || :actor || '%'
             ORDER BY gamets DESC, ts DESC",
            ['actor' => $actor]
        );
    }

    /**
     * Rechat and narration events of the last two minutes of local time, newest first, at most 10: type, data, gamets.
     *
     * @return list<array<string, mixed>>
     */
    public function recentRechatRows(int $cutoff): array
    {
        return $this->rows(
            "SELECT type, data, gamets FROM core_context_event a WHERE type IN ('rechat','narration') AND localts > :cutoff
             ORDER BY gamets DESC, ts DESC LIMIT 10 OFFSET 0",
            ['cutoff' => $cutoff]
        );
    }

    /** The data of the newest function-return event that mentions this actor (a LIKE match), or null. */
    public function latestFunctionReturnData(string $actor): ?string
    {
        $row = $this->firstRow(
            "SELECT a.data AS data FROM core_context_event a WHERE data LIKE '%' || :actor || '%' AND type IN ('funcret')
             ORDER BY gamets DESC, ts DESC LIMIT 1 OFFSET 0",
            ['actor' => $actor]
        );

        return $row === null ? null : (string) $row['data'];
    }

    /** Whether a death event says this actor was defeated or killed (a LIKE match on the event text). */
    public function actorHasDied(string $actor): bool
    {
        return $this->firstRow(
            "SELECT 1 AS n, gamets FROM core_context_event WHERE type = 'death'
               AND (data LIKE '%defeated ' || :actor || '%' OR data LIKE '%killed ' || :actor || '%')
             ORDER BY gamets DESC LIMIT 1",
            ['actor' => $actor]
        ) !== null;
    }

    /**
     * The 150 newest events that mention this actor (a LIKE match) and are not bookkeeping types, with the narrator prefix
     * the event kind implies: one column, data.
     *
     * @return list<array<string, mixed>>
     */
    public function eventDataMentioning(string $actor): array
    {
        return $this->rows(
            "SELECT CASE
                 WHEN type LIKE 'info%' OR type LIKE 'death%' OR type LIKE 'funcret%' OR type LIKE 'location%' OR data LIKE '%background chat%' THEN 'The Narrator:'
                 ELSE ''
               END || a.data AS data
             FROM core_context_event a WHERE data LIKE '%' || :actor || '%'
               AND type <> 'combatend' AND type <> 'bored' AND type <> 'init' AND type <> 'lockpicked' AND type <> 'info' AND type <> 'funcret' AND type <> 'quest'
               AND type <> 'user_input' AND data NOT ILIKE '%sSubtitle%' AND data NOT ILIKE '%sSpeakerName%'
               AND type <> 'funccall' AND type <> 'togglemodel' ORDER BY gamets DESC, ts DESC, localts DESC, rowid DESC LIMIT 150 OFFSET 0",
            ['actor' => $actor]
        );
    }

    /** The largest positive game timestamp, as the driver returns it (null when there is none). */
    public function maxGameTimestamp(): ?string
    {
        $row = $this->firstRow('SELECT MAX(gamets) AS m_gts FROM core_context_event WHERE (gamets > 0)', []);

        return $row === null || $row['m_gts'] === null ? null : (string) $row['m_gts'];
    }

    /** The largest insert time among events with a positive game timestamp, as the driver returns it (null when there is none). */
    public function maxTimestamp(): ?string
    {
        $row = $this->firstRow('SELECT MAX(ts) AS m_gts FROM core_context_event WHERE (gamets > 0)', []);

        return $row === null || $row['m_gts'] === null ? null : (string) $row['m_gts'];
    }

    /** The newest game timestamp of any event, as the driver returns it, or null when there are no events. */
    public function newestGameTimestamp(): ?string
    {
        $row = $this->firstRow('SELECT gamets AS gamets FROM core_context_event ORDER BY gamets DESC LIMIT 1', []);

        return $row === null || $row['gamets'] === null ? null : (string) $row['gamets'];
    }

    /**
     * The newest event with a positive game timestamp with its game date in every converted format (needs the convert_gamets
     * SQL functions): gamets and the fallout_* columns and rowid.
     *
     * @return array<string, mixed>|null
     */
    public function latestGameDateRow(): ?array
    {
        return $this->firstRow(
            "SELECT gamets,
                convert_gamets2fallout_date(gamets) AS fallout_date,
                convert_gamets2fallout_long_date(gamets) AS fallout_long_date,
                convert_gamets2fallout_long_date2(gamets) AS fallout_long_date2,
                convert_gamets2days(gamets) AS fallout_days,
                convert_gamets2hours(gamets) AS fallout_hours,
                convert_gamets2gregorian_date(gamets) AS fallout_gregorian_date,
                ((gamets * 0.0000001) - floor(gamets * 0.0000001)) AS fallout_time,
                rowid
             FROM core_context_event WHERE (gamets > 0) ORDER BY gamets DESC, ts DESC LIMIT 1",
            []
        );
    }

    /**
     * @param array<string, mixed> $parameters
     * @return array<string, mixed>|null
     */
    private function firstRow(string $sql, array $parameters): ?array
    {
        $rows = $this->rows($sql, $parameters);

        return $rows === [] ? null : $rows[0];
    }

    /**
     * Reads as the legacy fetchAll did: a failed statement reads as no rows.
     *
     * @param array<string, mixed> $parameters
     * @return list<array<string, mixed>>
     */
    private function rows(string $sql, array $parameters): array
    {
        try {
            return $this->connection()->fetchAllAssociative($sql, $parameters);
        } catch (\Doctrine\DBAL\Exception) {
            return [];
        }
    }

    /**
     * Publishes one observation of an acknowledged context as a context event plus its history row, in one statement, only while the
     * snapshot is the session's active one. True when a history row was written; false when the snapshot is not active or the
     * statement failed.
     */
    public function publishObservation(string $sessionId, int $generation, int $snapshotSequence, string $playthroughId, string $requestId, string $type, string $data, int $gamets, int $now, string $people, string $location, string $partyJson, string $metadataJson = '{}'): bool
    {
        try {
            $row = $this->connection()->fetchAssociative(
                "WITH captured AS (
                    SELECT c.session_id,c.generation,c.snapshot_sequence,c.playthrough_id
                      FROM public.core_runtime_context c JOIN public.core_runtime_session s USING(session_id)
                     WHERE c.session_id = ? AND c.generation = ? AND c.snapshot_sequence = ? AND c.playthrough_id = ?
                       AND s.active_generation=c.generation AND s.state='active'
                ), publication AS (
                    INSERT INTO public.core_context_event(type,data,sess,gamets,localts,ts,people,location,party,delivery_state,
                        synth_session_id,synth_generation,synth_context_sequence,synth_request_id,context_metadata)
                    SELECT ?,?,playthrough_id,?,?,?,?,?,?,'received',
                        session_id,generation,snapshot_sequence,?,CAST(? AS jsonb) FROM captured RETURNING *
                ) INSERT INTO public.core_history_event
                    (session_id,generation,context_sequence,request_id,playthrough_id,eventlog_rowid,event_payload)
                    SELECT synth_session_id,synth_generation,synth_context_sequence,synth_request_id,sess,rowid,to_jsonb(publication)
                      FROM publication RETURNING id",
                [$sessionId, $generation, $snapshotSequence, $playthroughId, $type, $data, $gamets, $now, $now, $people, $location, $partyJson, $requestId, $metadataJson]
            );
        } catch (DbalException $error) {
            return false;
        }

        return $row !== false;
    }

    /** Appends a legacy (protocol v1) snapshot event row keyed by playthrough; false when the statement fails. */
    public function insertLegacySnapshot(string $type, string $data, string $playthroughId, int $gamets, int $now, string $people, string $location, string $partyJson): bool
    {
        return $this->tryStatement(
            "INSERT INTO public.core_context_event (type, data, sess, gamets, localts, ts, people, location, party, delivery_state)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'received')",
            [$type, $data, $playthroughId, $gamets, $now, $now, $people, $location, $partyJson]
        );
    }

    /**
     * The party of the newest world_context event of this playthrough (JSON text or null), or null when there is none or the
     * statement fails (the legacy fetchOne contract: the caller's insert then reports the failure).
     */
    public function latestWorldContextParty(string $playthroughId): ?string
    {
        try {
            $value = $this->connection()->fetchOne(
                "SELECT party FROM public.core_context_event WHERE type='world_context' AND sess = ? ORDER BY rowid DESC LIMIT 1",
                [$playthroughId]
            );
        } catch (DbalException $error) {
            return null;
        }

        return $value === false || $value === null ? null : (string) $value;
    }

    /** The context metadata of one event (an object), or null when the row does not exist. @return array<string, mixed>|null */
    public function contextMetadata(int $rowid): ?array
    {
        $value = $this->connection()->fetchOne('SELECT context_metadata FROM public.core_context_event WHERE rowid = ?', [$rowid]);
        if ($value === false || $value === null) {
            return null;
        }
        $decoded = json_decode((string) $value, true);

        return is_array($decoded) ? $decoded : [];
    }

    /** Replaces one event's context metadata; false when the row does not exist. @param array<string, mixed> $metadata */
    public function setContextMetadata(int $rowid, array $metadata): bool
    {
        $json = $metadata === [] ? '{}' : json_encode($metadata, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        return $this->connection()->executeStatement(
            'UPDATE public.core_context_event SET context_metadata = CAST(? AS jsonb) WHERE rowid = ?',
            [$json, $rowid]
        ) > 0;
    }

    /**
     * Events of a playthrough whose pending references contain this partial entry (for example a runtime_actor_id, or a
     * plugin), newest first and at most $limit, locked FOR UPDATE until the caller's transaction ends. Served by the partial
     * GIN index on unresolved_references; never a full scan.
     *
     * @param array<string, string> $match one pending-entry fragment
     * @return array<int, array<string, mixed>> rowid => context metadata
     */
    public function pendingReferencesMatching(string $playthroughId, array $match, int $limit = 256): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            "SELECT rowid, context_metadata FROM public.core_context_event
              WHERE sess = ? AND (context_metadata -> 'unresolved_references') IS NOT NULL
                AND (context_metadata -> 'unresolved_references') @> CAST(? AS jsonb)
              ORDER BY rowid DESC LIMIT ? FOR UPDATE",
            [$playthroughId, json_encode([$match], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), max(1, min($limit, 4096))]
        );
        $result = [];
        foreach ($rows as $row) {
            $decoded = json_decode((string) $row['context_metadata'], true);
            $result[(int) $row['rowid']] = is_array($decoded) ? $decoded : [];
        }

        return $result;
    }

    /** How many references are pending on the events of a playthrough (the per-playthrough cap). */
    public function pendingReferenceCount(string $playthroughId): int
    {
        return (int) $this->connection()->fetchOne(
            "SELECT COALESCE(SUM(jsonb_array_length(context_metadata -> 'unresolved_references')), 0) FROM public.core_context_event
              WHERE sess = ? AND (context_metadata -> 'unresolved_references') IS NOT NULL
                AND jsonb_typeof(context_metadata -> 'unresolved_references') = 'array'",
            [$playthroughId]
        );
    }

    /**
     * Returns the oldest context event of a playthrough, or null when it has none.
     *
     * @return array{id: int, gamets: int, gametm: int}|null
     */
    public function findEarliestEvent(string $playthroughId): ?array
    {
        $row = $this->connection()->fetchAssociative(
            "SELECT e.rowid AS id,
                    e.gamets::bigint AS gamets,
                    CASE WHEN (e.context_metadata->>'gametm') ~ '^[0-9]+$' THEN (e.context_metadata->>'gametm')::bigint ELSE 0 END AS gametm
               FROM public.core_context_event e
               LEFT JOIN public.core_runtime_session rs ON rs.session_id = e.synth_session_id
              WHERE rs.playthrough_id = :pt
                 OR e.context_metadata->>'playthrough_id' = :pt
                 OR EXISTS (SELECT 1 FROM public.core_history_event h WHERE h.eventlog_rowid = e.rowid AND h.playthrough_id = :pt)
              ORDER BY e.gamets ASC, gametm ASC, e.rowid ASC
              LIMIT 1",
            ['pt' => $playthroughId]
        );

        return $row === false ? null : [
            'id' => (int) $row['id'],
            'gamets' => (int) $row['gamets'],
            'gametm' => (int) $row['gametm'],
        ];
    }
}
