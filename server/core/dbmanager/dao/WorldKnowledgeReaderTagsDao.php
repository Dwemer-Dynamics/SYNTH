<?php

// Reads and writes package-supplied reader tags (public.core_worldknowledge_reader_tags).

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use DateTimeImmutable;
use Synth\Core\Entities\Base\AbstractWorldknowledgeReaderTags;

final class WorldKnowledgeReaderTagsDao
{
    use UsesEntityManager;

    private const TIME_FORMAT = 'Y-m-d H:i:s.uP';

    public function find(string $topic): ?AbstractWorldknowledgeReaderTags
    {
        return $this->fresh()->find(AbstractWorldknowledgeReaderTags::class, $topic);
    }

    /** @return list<AbstractWorldknowledgeReaderTags> */
    public function findAll(int $limit = 5000): array
    {
        return array_values(
            $this->fresh()->getRepository(AbstractWorldknowledgeReaderTags::class)->findBy([], ['topic' => 'ASC'], max(1, $limit))
        );
    }

    /** @return array<string, string> topic => comma-separated tags */
    public function readerTagsByTopic(): array
    {
        $tags = [];
        foreach ($this->connection()->fetchAllAssociative('SELECT topic, tags FROM public.core_worldknowledge_reader_tags') as $row) {
            $tags[(string) $row['topic']] = (string) $row['tags'];
        }

        return $tags;
    }

    /**
     * Writes package reader tags idempotently.
     *
     * @param array<string, string> $readerTags topic => canonical comma-separated tags
     * @param array<string, string> $stored topic => currently stored tags
     * @return array{inserted: int, updated: int, unchanged: int}
     */
    public function saveReaderTags(array $readerTags, array $stored, string $catalogVersion, DateTimeImmutable $now): array
    {
        $connection = $this->connection();
        $counts = ['inserted' => 0, 'updated' => 0, 'unchanged' => 0];
        foreach ($readerTags as $topic => $tags) {
            $current = $stored[$topic] ?? null;
            if ($current === $tags) {
                $counts['unchanged']++;
                continue;
            }
            $parameters = [
                'topic' => $topic,
                'tags' => $tags,
                'version' => $catalogVersion,
                'now' => $now->format(self::TIME_FORMAT),
            ];
            $connection->executeStatement(
                $current === null
                    ? 'INSERT INTO public.core_worldknowledge_reader_tags (topic, tags, catalog_version, created_at, updated_at) '
                        . 'VALUES (:topic, :tags, :version, :now, :now)'
                    : 'UPDATE public.core_worldknowledge_reader_tags SET tags = :tags, catalog_version = :version, updated_at = :now '
                        . 'WHERE topic = :topic',
                $parameters
            );
            $counts[$current === null ? 'inserted' : 'updated']++;
        }

        return $counts;
    }

    public function count(): int
    {
        return (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM public.core_worldknowledge_reader_tags');
    }
}
