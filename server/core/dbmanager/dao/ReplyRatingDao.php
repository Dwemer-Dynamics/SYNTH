<?php

// Reads recorded AI replies (core_log) with their ratings, and writes core_reply_rating (managers/DialogueManager/ReplyReview).

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Synth\Core\Entities\Base\AbstractReplyRating;

/** Finds replies with their ratings and writes ratings. */
final class ReplyRatingDao
{
    use UsesEntityManager;

    /** AI Responses' Delete all replies (R13d): every recorded reply; their ratings go with them (ON DELETE CASCADE). */
    public function deleteAllReplies(): int
    {
        return (int) $this->connection()->executeStatement('DELETE FROM public.core_log');
    }

    /** One rating by its reply's rowid, or null. */
    public function find(int|string $logRowid): ?AbstractReplyRating
    {
        return $this->fresh()->find(AbstractReplyRating::class, $logRowid);
    }

    /**
     * One page of replies, newest first, each with the first $preview characters of its reply, its prompt's length and
     * its rating. $search matches the reply, prompt or URL; $rated is null (all), true or false.
     *
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public function page(int $limit, int $offset, string $search, ?bool $rated, int $preview): array
    {
        $where = [];
        $params = [];
        if ($search !== '') {
            $where[] = '(l.response ILIKE ? OR l.prompt ILIKE ? OR l.url ILIKE ?)';
            $like = '%' . addcslashes($search, '%_\\') . '%';
            array_push($params, $like, $like, $like);
        }
        if ($rated !== null) {
            $where[] = $rated ? 'r.log_rowid IS NOT NULL' : 'r.log_rowid IS NULL';
        }
        $from = 'FROM public.core_log l LEFT JOIN public.core_reply_rating r ON r.log_rowid = l.rowid'
            . ($where === [] ? '' : ' WHERE ' . implode(' AND ', $where));
        $total = (int) $this->connection()->fetchOne('SELECT count(*) ' . $from, $params);
        $items = $this->connection()->fetchAllAssociative(
            'SELECT l.rowid, l.localts, l.url, left(l.response, ' . max(1, $preview) . ') AS response, length(l.response) AS response_chars,
                    length(l.prompt) AS prompt_chars, r.score, r.note ' . $from
            . ' ORDER BY l.localts DESC, l.rowid DESC LIMIT ' . max(1, $limit) . ' OFFSET ' . max(0, $offset),
            $params
        );

        return ['items' => array_map(self::typed(...), $items), 'total' => $total];
    }

    /**
     * Up to $limit whole replies older than $beforeRowid (all when null), newest first, each with its prompt and rating:
     * one batch of the AI Responses CSV export. @return list<array<string, mixed>>
     */
    public function exportBatch(?int $beforeRowid, int $limit): array
    {
        return array_map(self::typed(...), $this->connection()->fetchAllAssociative(
            'SELECT l.rowid, l.localts, l.url, l.prompt, l.response, r.score, r.note
             FROM public.core_log l LEFT JOIN public.core_reply_rating r ON r.log_rowid = l.rowid'
            . ($beforeRowid === null ? '' : ' WHERE l.rowid < ?') . ' ORDER BY l.rowid DESC LIMIT ' . max(1, $limit),
            $beforeRowid === null ? [] : [$beforeRowid]
        ));
    }

    /** One reply with its whole prompt and reply, and its rating, or null. @return array<string, mixed>|null */
    public function reply(int $rowid): ?array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT l.rowid, l.localts, l.url, l.prompt, l.response, r.score, r.note, r.updated_at AS rated_at
             FROM public.core_log l LEFT JOIN public.core_reply_rating r ON r.log_rowid = l.rowid WHERE l.rowid = ?',
            [$rowid]
        );

        return $row === false ? null : self::typed($row);
    }

    /** Sets a reply's rating. False when the reply does not exist. */
    public function rate(int $rowid, int $score, string $note): bool
    {
        return $this->connection()->executeStatement(
            'INSERT INTO public.core_reply_rating (log_rowid, score, note, updated_at)
             SELECT rowid, ?, ?, clock_timestamp() FROM public.core_log WHERE rowid = ?
             ON CONFLICT (log_rowid) DO UPDATE SET score = EXCLUDED.score, note = EXCLUDED.note, updated_at = EXCLUDED.updated_at',
            [$score, $note, $rowid]
        ) > 0;
    }

    /** Removes a reply's rating. False when it had none. */
    public function clear(int $rowid): bool
    {
        return $this->connection()->executeStatement('DELETE FROM public.core_reply_rating WHERE log_rowid = ?', [$rowid]) > 0;
    }

    /**
     * The rating summary: how many replies have each score, and per reply URL (the service that wrote them) the replies,
     * the rated ones and their average score, most replies first.
     *
     * @return array{scores: array<int, int>, by_url: list<array{url: string, replies: int, rated: int, average: ?float}>}
     */
    public function summary(): array
    {
        $scores = array_fill(1, 5, 0);
        foreach ($this->connection()->fetchAllAssociative('SELECT score, count(*) AS total FROM public.core_reply_rating GROUP BY score') as $row) {
            $scores[(int) $row['score']] = (int) $row['total'];
        }
        $byUrl = array_map(static fn (array $row): array => [
            'url' => (string) ($row['url'] ?? ''),
            'replies' => (int) $row['replies'],
            'rated' => (int) $row['rated'],
            'average' => $row['average'] === null ? null : round((float) $row['average'], 2),
        ], $this->connection()->fetchAllAssociative(
            'SELECT l.url, count(*) AS replies, count(r.score) AS rated, avg(r.score) AS average
             FROM public.core_log l LEFT JOIN public.core_reply_rating r ON r.log_rowid = l.rowid
             GROUP BY l.url ORDER BY count(*) DESC LIMIT 20'
        ));

        return ['scores' => $scores, 'by_url' => $byUrl];
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private static function typed(array $row): array
    {
        foreach (['rowid', 'localts', 'response_chars', 'prompt_chars', 'score'] as $column) {
            if (array_key_exists($column, $row) && $row[$column] !== null) {
                $row[$column] = (int) $row[$column];
            }
        }

        return $row;
    }
}
