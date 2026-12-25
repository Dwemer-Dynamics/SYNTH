<?php

/**
 * The Adventure journal of the Roleplay page: the playthrough's story events (the legacy Adventure Log's event types), one
 * chapter per game day, dated in the Fallout calendar (the fallout_start_date setting plus the game time). Read-only.
 */
declare(strict_types=1);

namespace Synth\Managers\ContextManager;

use DateTimeImmutable;
use DateTimeZone;
use Synth\Core\Entities\System\ContextEvent;
use Synth\Lib\CsvSafety;

final class AdventureJournal
{
    /** A chapter lists at most this many events. */
    public const CHAPTER_LIMIT = 2000;

    /** Game seconds per gamets unit (a game day is 10,000,000 units). */
    private const SECONDS_PER_UNIT = 0.00864;

    private readonly DateTimeImmutable $start;

    public function __construct(?string $falloutStartDate = null)
    {
        $value = trim((string) ($falloutStartDate ?? GameStartDate::value()));
        $utc = new DateTimeZone('UTC');
        $start = preg_match('/\A\d{1,4}-\d{1,2}-\d{1,2}(?:\s+\d{1,2}:\d{1,2}(?::\d{1,2})?)?\z/', $value) === 1
            ? DateTimeImmutable::createFromFormat('!Y-n-j G:i:s', self::withSeconds($value), $utc) : false;
        $this->start = $start ?: new DateTimeImmutable('2287-10-23 00:00:00', $utc);
    }

    /**
     * Every game day with story events, oldest first: day number, Fallout date (YYYY-MM-DD) and event count.
     *
     * @return list<array{day: int, date: string, events: int}>
     */
    public function days(): array
    {
        return array_map(fn (array $row): array => ['day' => $row['day'], 'date' => $this->dateOf($row['day']), 'events' => $row['events']],
            ContextEvent::adventureGameDays());
    }

    /**
     * One day's chapter: its date and story events, oldest first, each with its Fallout time of day (HH:MM).
     *
     * @return array{day: int, date: string, events: list<array<string, mixed>>, truncated: bool}
     */
    public function chapter(int $day): array
    {
        $rows = ContextEvent::adventureEventsOfGameDay($day, self::CHAPTER_LIMIT + 1);
        $truncated = count($rows) > self::CHAPTER_LIMIT;
        $events = array_map(fn (array $row): array => [
            'rowid' => (int) $row['rowid'],
            'type' => (string) $row['type'],
            'text' => (string) ($row['data'] ?? ''),
            'people' => (string) ($row['people'] ?? ''),
            'location' => (string) ($row['location'] ?? ''),
            'time' => $this->start->modify('+' . (int) floor((float) $row['gamets'] * self::SECONDS_PER_UNIT) . ' seconds')->format('H:i'),
        ], array_slice($rows, 0, self::CHAPTER_LIMIT));

        return ['day' => $day, 'date' => $this->dateOf($day), 'events' => $events, 'truncated' => $truncated];
    }

    /**
     * Writes the journal as CSV to $out, one row per story event, oldest first: one day ($day) or every day (R13c;
     * formerly adventurelog.php?export=). A day longer than CHAPTER_LIMIT events is cut there, as on the page.
     *
     * @param resource $out
     */
    public function exportCsv($out, ?int $day = null): void
    {
        fputcsv($out, ['day', 'fallout_date', 'fallout_time', 'type', 'text', 'nearby_people', 'location'], ',', '"', '');
        foreach ($day === null ? array_column($this->days(), 'day') : [$day] as $number) {
            $chapter = $this->chapter($number);
            foreach ($chapter['events'] as $event) {
                fputcsv($out, array_map(
                    static fn (int|string $value): string => CsvSafety::guard((string) $value),
                    [$chapter['day'], $chapter['date'], $event['time'], $event['type'], $event['text'], $event['people'], $event['location']]
                ), ',', '"', '');
            }
        }
    }

    /** A game time as its Fallout date and time (YYYY-MM-DD HH:MM), or null when the game sent none. */
    public function dateTimeOf(int|string|null $gamets): ?string
    {
        return (float) $gamets > 0
            ? $this->start->modify('+' . (int) floor((float) $gamets * self::SECONDS_PER_UNIT) . ' seconds')->format('Y-m-d H:i') : null;
    }

    private function dateOf(int $day): string
    {
        return $this->start->modify('+' . $day . ' days')->format('Y-m-d');
    }

    private static function withSeconds(string $value): string
    {
        $parts = preg_split('/\s+/', $value);
        $time = explode(':', $parts[1] ?? '0:00');

        return $parts[0] . ' ' . (int) $time[0] . ':' . str_pad((string) (int) ($time[1] ?? 0), 2, '0', STR_PAD_LEFT) . ':'
            . str_pad((string) (int) ($time[2] ?? 0), 2, '0', STR_PAD_LEFT);
    }
}
