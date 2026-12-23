<?php

// Reads and writes World Knowledge subject bindings (public.core_worldknowledge_subject) and joins reader tags.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Synth\Core\Entities\Base\AbstractWorldknowledgeSubject;

final class WorldKnowledgeSubjectDao
{
    use UsesEntityManager;

    private const TIME_FORMAT = 'Y-m-d H:i:s.uP';
    public const ORIGIN_PACKAGE = 'package';

    public function find(string $plugin, string $formid): ?AbstractWorldknowledgeSubject
    {
        return $this->fresh()->find(AbstractWorldknowledgeSubject::class, ['plugin' => strtolower($plugin), 'formid' => strtoupper($formid)]);
    }

    /** @return list<AbstractWorldknowledgeSubject> */
    public function findAll(int $limit = 5000): array
    {
        return array_values(
            $this->fresh()->getRepository(AbstractWorldknowledgeSubject::class)->findBy([], ['plugin' => 'ASC', 'formid' => 'ASC'], max(1, $limit))
        );
    }

    /** @return array<string, string> "plugin|formid" => topic */
    public function topicsByKey(): array
    {
        $topics = [];
        foreach ($this->connection()->fetchAllAssociative('SELECT plugin, formid, topic FROM public.core_worldknowledge_subject') as $row) {
            $topics[self::key((string) $row['plugin'], (string) $row['formid'])] = (string) $row['topic'];
        }

        return $topics;
    }

    /**
     * Returns all stored bindings joined with reader tags, keyed by "plugin|last6formid".
     *
     * @return array<string, list<array{plugin: string, formid: string, topic: string, tags: string}>>
     */
    public function allWithReaderTags(): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            'SELECT s.plugin, s.formid, s.topic, COALESCE(r.tags, \'\') AS tags '
            . 'FROM public.core_worldknowledge_subject s '
            . 'LEFT JOIN public.core_worldknowledge_reader_tags r ON r.topic = s.topic '
            . 'ORDER BY s.plugin, s.formid'
        );
        $grouped = [];
        foreach ($rows as $row) {
            $formid = strtoupper((string) $row['formid']);
            $suffix = strlen($formid) === 8 ? substr($formid, 2) : $formid;
            $key = strtolower((string) $row['plugin']) . '|' . $suffix;
            $grouped[$key][] = [
                'plugin' => strtolower((string) $row['plugin']),
                'formid' => $formid,
                'topic' => (string) $row['topic'],
                'tags' => (string) $row['tags'],
            ];
        }

        return $grouped;
    }

    /**
     * Writes package subject bindings idempotently.
     *
     * @param list<array{plugin: string, formid: string, topic: string}> $subjects
     * @param array<string, string> $storedTopics "plugin|formid" => topic
     * @return array{inserted: int, updated: int, unchanged: int}
     */
    public function saveRows(array $subjects, array $storedTopics, string $catalogVersion, DateTimeImmutable $now): array
    {
        $connection = $this->connection();
        $counts = ['inserted' => 0, 'updated' => 0, 'unchanged' => 0];
        foreach ($subjects as $subject) {
            $plugin = strtolower($subject['plugin']);
            $formid = strtoupper($subject['formid']);
            $topic = $subject['topic'];
            $stored = $storedTopics[self::key($plugin, $formid)] ?? null;
            if ($stored === $topic) {
                $counts['unchanged']++;
                continue;
            }
            $parameters = [
                'plugin' => $plugin,
                'formid' => $formid,
                'topic' => $topic,
                'origin' => self::ORIGIN_PACKAGE,
                'version' => $catalogVersion,
                'now' => $now->format(self::TIME_FORMAT),
            ];
            $connection->executeStatement(
                $stored === null
                    ? 'INSERT INTO public.core_worldknowledge_subject (plugin, formid, topic, origin, catalog_version, created_at, updated_at) '
                        . 'VALUES (:plugin, :formid, :topic, :origin, :version, :now, :now)'
                    : 'UPDATE public.core_worldknowledge_subject SET topic = :topic, origin = :origin, catalog_version = :version, updated_at = :now '
                        . 'WHERE plugin = :plugin AND formid = :formid',
                $parameters
            );
            $counts[$stored === null ? 'inserted' : 'updated']++;
        }

        return $counts;
    }

    /**
     * Returns those of the given topics that are neither an active factory article nor a custom-only topic.
     *
     * @param list<string> $topics
     * @return list<string>
     */
    public function unknownTopics(array $topics): array
    {
        $topics = array_values(array_unique($topics));
        if ($topics === []) {
            return [];
        }
        $known = [];
        foreach (array_chunk($topics, 5000) as $chunk) {
            array_push($known, ...$this->connection()->fetchFirstColumn(
                "SELECT canonical_topic FROM public.core_worldknowledge_article WHERE source_kind = 'factory' AND is_active AND canonical_topic IN (:topics) "
                . "UNION SELECT topic FROM public.core_worldknowledge_custom WHERE kind = 'custom_only' AND topic IN (:topics)",
                ['topics' => $chunk],
                ['topics' => ArrayParameterType::STRING]
            ));
        }
        $unknown = array_values(array_diff($topics, array_map('strval', $known)));
        sort($unknown, SORT_STRING);

        return $unknown;
    }

    /**
     * Returns every binding whose plugin is in the loaded Fallout plugin list (core_plugins).
     *
     * @return list<array{plugin: string, formid: string, topic: string}>
     */
    public function loadedBindings(): array
    {
        return array_map(static fn (array $row): array => [
            'plugin' => (string) $row['plugin_name'],
            'formid' => (string) $row['formid'],
            'topic' => (string) $row['topic'],
        ], $this->connection()->fetchAllAssociative(
            'SELECT p.plugin_name, s.formid, s.topic FROM public.core_worldknowledge_subject s '
            . 'JOIN public.core_plugins p ON lower(p.plugin_name) = s.plugin ORDER BY s.plugin, s.formid'
        ));
    }

    /** @return list<string> */
    public function topicsForCharacter(int $characterId): array
    {
        return array_map('strval', $this->connection()->fetchFirstColumn(
            "SELECT DISTINCT s.topic FROM public.core_npc_actor a "
            . "JOIN public.core_worldknowledge_subject s ON s.plugin = lower(a.base_plugin) "
            . "AND right(s.formid, 6) = right(upper(regexp_replace(COALESCE(a.base_formid, ''), '^0x', '', 'i')), 6) "
            . 'WHERE a.character_id = :characterId ORDER BY s.topic',
            ['characterId' => $characterId]
        ));
    }

    /** @return array{topics: list<string>, tags: list<string>} */
    public function aboutCharacter(int $characterId): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            "SELECT DISTINCT s.topic, r.tags FROM public.core_npc_actor a "
            . "JOIN public.core_worldknowledge_subject s ON s.plugin = lower(a.base_plugin) "
            . "AND right(s.formid, 6) = right(upper(regexp_replace(COALESCE(a.base_formid, ''), '^0x', '', 'i')), 6) "
            . 'LEFT JOIN public.core_worldknowledge_reader_tags r ON r.topic = s.topic '
            . 'WHERE a.character_id = :characterId ORDER BY s.topic',
            ['characterId' => $characterId]
        );
        $tags = [];
        foreach ($rows as $row) {
            foreach (explode(',', (string) ($row['tags'] ?? '')) as $tag) {
                if (trim($tag) !== '') {
                    $tags[trim($tag)] = true;
                }
            }
        }
        $tagList = array_keys($tags);
        sort($tagList, SORT_STRING);

        return [
            'topics' => array_values(array_unique(array_map(static fn (array $row): string => (string) $row['topic'], $rows))),
            'tags' => $tagList,
        ];
    }

    public function count(): int
    {
        return (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM public.core_worldknowledge_subject');
    }

    public static function key(string $plugin, string $formid): string
    {
        return strtolower($plugin) . '|' . strtoupper($formid);
    }
}
