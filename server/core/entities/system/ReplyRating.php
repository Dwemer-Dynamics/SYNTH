<?php

// One reply rating as pages and managers see it, copied out of the mapped row so changing it never touches the database.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\ReplyRatingDao;
use Synth\Core\Entities\Base\AbstractReplyRating;

/** One row of core_reply_rating: the player's score and note for one recorded AI reply. */
final class ReplyRating extends AbstractReplyRating
{
    use CopiesMappedEntity;

    /** Copies a loaded row into an untracked system object. */
    public static function fromMapped(AbstractReplyRating $mapped): self
    {
        return self::copyOf($mapped);
    }

    /** One page of replies with their ratings, newest first. @return array{items: list<array<string, mixed>>, total: int} */
    public static function page(int $limit, int $offset, string $search, ?bool $rated, int $preview): array
    {
        return ReplyRatingDao::current()->page($limit, $offset, $search, $rated, $preview);
    }

    /** One whole reply with its prompt and rating, or null. @return array<string, mixed>|null */
    public static function reply(int $rowid): ?array
    {
        return ReplyRatingDao::current()->reply($rowid);
    }

    /** One batch of whole replies older than $beforeRowid, newest first (the CSV export). @return list<array<string, mixed>> */
    public static function exportBatch(?int $beforeRowid, int $limit): array
    {
        return ReplyRatingDao::current()->exportBatch($beforeRowid, $limit);
    }

    /** Sets a reply's rating; false when the reply does not exist. */
    public static function rate(int $rowid, int $score, string $note): bool
    {
        return ReplyRatingDao::current()->rate($rowid, $score, $note);
    }

    /** Removes a reply's rating; false when it had none. */
    public static function clear(int $rowid): bool
    {
        return ReplyRatingDao::current()->clear($rowid);
    }

    /** Deletes every recorded reply and with them every rating; the number of replies deleted. */
    public static function deleteAllReplies(): int
    {
        return ReplyRatingDao::current()->deleteAllReplies();
    }

    /** Counts per score and per reply URL. @return array{scores: array<int, int>, by_url: list<array<string, mixed>>} */
    public static function summary(): array
    {
        return ReplyRatingDao::current()->summary();
    }
}
