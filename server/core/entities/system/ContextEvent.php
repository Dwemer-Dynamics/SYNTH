<?php

// One row of core_context_event as pages and managers see it, copied out of the mapped row so changing it never touches the database.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\ContextEventDao;
use Synth\Core\Entities\Base\AbstractContextEvent;

/** One row of core_context_event. */
final class ContextEvent extends AbstractContextEvent
{
    use CopiesMappedEntity;

    /** Copies a loaded row into an untracked system object. */
    public static function fromMapped(AbstractContextEvent $mapped): self
    {
        return self::copyOf($mapped);
    }

    /** The newest game timestamp the event log holds (the game clock as the server last saw it), or null. */
    public static function latestGamets(): ?int
    {
        return ContextEventDao::current()->maxGamets();
    }

    /**
     * Home's playthrough figures: the event count, the newest event's local time, the newest dialogue lines and the
     * latest reported world state (location, worldspace, interior, weather, game_time). Read-only.
     *
     * @return array{events: int, latest_localts: ?int, dialogue: list<array<string, mixed>>, world: array<string, mixed>}
     */
    public static function homeSummary(int $dialogueLimit): array
    {
        $dao = ContextEventDao::current();
        $latest = $dao->dashboardRecent(null, 1)[0] ?? null;
        $dialogue = array_map(static fn (array $row): array => [
            'type' => (string) $row['type'],
            'text' => (string) ($row['data'] ?? ''),
            'people' => (string) ($row['people'] ?? ''),
            'location' => (string) ($row['location'] ?? ''),
            'localts' => $row['localts'] === null ? null : (int) $row['localts'],
        ], $dao->dashboardRecent(['chat', 'inputtext', 'backgroundchat'], $dialogueLimit));
        $party = $dao->dashboardLatestWorldContext()[0]['party'] ?? null;
        $party = is_string($party) ? json_decode($party, true) : null;
        $world = [];
        if (is_array($party)) {
            foreach (['location', 'worldspace', 'weather'] as $name) {
                if (is_string($party[$name] ?? null) && trim($party[$name]) !== '') {
                    $world[$name] = trim($party[$name]);
                }
            }
            if (array_key_exists('is_interior', $party)) {
                $world['interior'] = !empty($party['is_interior']);
            }
            if (is_array($party['game_time'] ?? null)) {
                $world['game_time'] = array_filter(array_intersect_key($party['game_time'], array_flip(['year', 'month', 'day', 'hour'])), 'is_numeric');
            }
        }

        return [
            'events' => $dao->dashboardCount(),
            'latest_localts' => isset($latest['localts']) ? (int) $latest['localts'] : null,
            'dialogue' => $dialogue,
            'world' => $world,
        ];
    }

    /**
     * Home's word cloud (R13e; formerly ui/home.php): the most used words of the newest $scan dialogue lines, most used
     * first. Context tags, braces and words of two letters or fewer are left out, and so are common filler words.
     *
     * @return list<array{text: string, count: int}>
     */
    public static function dialogueWords(int $scan = 500, int $top = 100): array
    {
        static $stopWords = ['the', 'and', 'you', 'that', 'for', 'with', 'this', 'have', 'but', 'not', 'are', 'your', 'just', 'from',
            'they', 'was', 'what', 'all', 'can', 'out', 'about', 'there', 'will', 'would', 'could', 'should', 'when',
            'where', 'which', 'their', 'them', 'then', 'than', 'into', 'onto', 'over', 'under', 'back', 'been', 'were',
            'his', 'her', 'she', 'him', 'our', 'who', 'why', 'how', 'did', 'does', 'dont', 'cant', 'wont', 'ive',
            'its', 'thats', 'youre', 'lets', 'okay', 'yeah', 'yes', 'hey', 'hello', 'hmm',
            'context', 'location', 'background', 'chat', 'talking', 'player', 'npc', 'said', 'says'];
        $counts = [];
        foreach (ContextEventDao::current()->dashboardRecent(['chat', 'inputtext', 'backgroundchat'], $scan) as $row) {
            $text = html_entity_decode((string) ($row['data'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $text = (string) preg_replace(['/\{.*?\}/', '/\(Context location:.*?\)/i', '/\([^)]*talking to[^)]*\)/i', '/[^a-zA-Z\'\s]/'], ' ', $text);
            foreach (preg_split('/\s+/', strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
                $word = trim($word, "'");
                if (strlen($word) > 2 && !in_array($word, $stopWords, true)) {
                    $counts[$word] = ($counts[$word] ?? 0) + 1;
                }
            }
        }
        arsort($counts);
        $counts = array_slice($counts, 0, $top, true);

        return array_map(static fn (string $word, int $count): array => ['text' => $word, 'count' => $count], array_keys($counts), $counts);
    }

    /** Every event type with its count. @return list<array{type: string, total: int}> */
    public static function typeCounts(): array
    {
        return ContextEventDao::current()->typeCounts();
    }

    /** The game days holding adventure-log events, oldest first. @return list<array{day: int, events: int}> */
    public static function adventureGameDays(): array
    {
        return ContextEventDao::current()->adventureGameDays();
    }

    /** One game day's adventure-log events, oldest first. @return list<array<string, mixed>> */
    public static function adventureEventsOfGameDay(int $day, int $limit): array
    {
        return ContextEventDao::current()->adventureEventsOfGameDay($day, $limit);
    }

    /** The newest note, terminal, magazine and holotape reads (reading_event rows), newest first. @return list<array<string, mixed>> */
    public static function readingEvents(int $limit): array
    {
        return array_map(static fn (array $row): array => [
            'text' => (string) ($row['data'] ?? ''),
            'location' => (string) ($row['location'] ?? ''),
            'localts' => $row['localts'] === null ? null : (int) $row['localts'],
        ], ContextEventDao::current()->dashboardRecent(['reading_event'], $limit));
    }

    /** Deletes every event (the Event Log's Delete all events) and returns how many went. */
    public static function deleteAll(): int
    {
        return ContextEventDao::current()->deleteAll();
    }
}
