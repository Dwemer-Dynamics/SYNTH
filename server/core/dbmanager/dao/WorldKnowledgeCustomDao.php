<?php

// Reads and writes authored World Knowledge additions (public.core_worldknowledge_custom).
// Plain parameterized SQL through DBAL is used for writes so storing an addition never flushes other entity changes.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use InvalidArgumentException;
use Synth\Core\Entities\Base\AbstractWorldknowledgeCustom;

final class WorldKnowledgeCustomDao
{
    use UsesEntityManager;

    private const TIME_FORMAT = 'Y-m-d H:i:s.uP';

    private const AUTHORED_COLUMNS = [
        'basic_text', 'basic_tags', 'advanced_text', 'advanced_tags',
    ];

    private const TOPICS_PER_QUERY = 500;

    public function find(string $topic): ?AbstractWorldknowledgeCustom
    {
        return $this->fresh()->find(AbstractWorldknowledgeCustom::class, $topic);
    }

    /** @return list<AbstractWorldknowledgeCustom> */
    public function findAll(int $limit = 5000): array
    {
        return array_values(
            $this->fresh()->getRepository(AbstractWorldknowledgeCustom::class)->findBy([], ['topic' => 'ASC'], max(1, $limit))
        );
    }

    /** @return list<array<string, mixed>> */
    public function all(): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            'SELECT topic, kind, source, basic_text, basic_tags, advanced_text, advanced_tags, '
            . 'aliases, tags, category, provenance, plugin_id, created_at, updated_at '
            . 'FROM public.core_worldknowledge_custom ORDER BY topic'
        );

        return array_map(static function (array $row): array {
            $row['provenance'] = json_decode((string) $row['provenance'], true, 64, JSON_THROW_ON_ERROR);

            return $row;
        }, $rows);
    }

    /** Preflights complete web transfers before fetching text, refusing unsupported provenance without conversion. */
    public function checkTransfer(int $maxRows, int $maxBytes): void
    {
        $connection = $this->connection();
        $fields = ['topic', 'kind', 'source', 'basic_text', 'basic_tags', 'advanced_text', 'advanced_tags', 'provenance'];
        $sizes = array_map(static fn (string $field): string => "COALESCE(octet_length(CAST({$field} AS text)), 0)", $fields);
        $size = $connection->fetchAssociative(
            'SELECT COUNT(*) AS rows, COALESCE(SUM(' . implode(' + ', $sizes) . '), 0) AS bytes FROM public.core_worldknowledge_custom'
        );
        if ((int) ($size['rows'] ?? 0) > $maxRows || (int) ($size['bytes'] ?? 0) > $maxBytes) {
            throw new InvalidArgumentException('Complete authored World Knowledge transfer exceeds 5000 rows or 16 MiB; no partial result is available.');
        }
        foreach ($connection->iterateAssociative('SELECT provenance FROM public.core_worldknowledge_custom') as $row) {
            $raw = (string) $row['provenance'];
            $value = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
            if (!is_array($value) || ($value !== [] && array_is_list($value))
                || $value !== json_decode($raw, true, 64, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING)) {
                throw new InvalidArgumentException('Saved World Knowledge provenance is not representable by the native format; no transfer or removal was performed.');
            }
        }
    }

    public function count(): int
    {
        return (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM public.core_worldknowledge_custom');
    }

    /** @return array<string, int> */
    public function countByKind(): array
    {
        $counts = [];
        foreach ($this->connection()->fetchAllAssociative('SELECT kind, COUNT(*) AS n FROM public.core_worldknowledge_custom GROUP BY kind') as $row) {
            $counts[(string) $row['kind']] = (int) $row['n'];
        }

        return $counts;
    }

    /**
     * Returns those of the given topics that are stored as custom-only topics.
     *
     * @param list<string> $topics
     * @return list<string>
     */
    public function customOnlyTopicsIn(array $topics): array
    {
        $found = [];
        foreach (array_chunk($topics, self::TOPICS_PER_QUERY) as $chunk) {
            $found = [
                ...$found,
                ...$this->connection()->fetchFirstColumn(
                    "SELECT topic FROM public.core_worldknowledge_custom WHERE kind = 'custom_only' AND topic IN (:topics) ORDER BY topic",
                    ['topics' => $chunk],
                    ['topics' => ArrayParameterType::STRING]
                ),
            ];
        }

        return array_map('strval', $found);
    }

    /**
     * Stores a new row with every column given.
     *
     * @param array{topic: string, kind: string, source: string, basic_text: ?string, basic_tags: ?string,
     *     advanced_text: ?string, advanced_tags: ?string, aliases?: ?string, tags?: ?string, category?: ?string,
     *     provenance: array<string, mixed>, plugin_id?: ?string} $row
     */
    public function insert(array $row, DateTimeImmutable $createdAt, DateTimeImmutable $updatedAt): void
    {
        $this->connection()->executeStatement(
            'INSERT INTO public.core_worldknowledge_custom (topic, kind, source, basic_text, basic_tags, advanced_text, advanced_tags, '
            . 'aliases, tags, category, provenance, plugin_id, created_at, updated_at) '
            . 'VALUES (:topic, :kind, :source, :basic_text, :basic_tags, :advanced_text, :advanced_tags, '
            . ':aliases, :tags, :category, CAST(:provenance AS jsonb), :plugin, :created, :updated)',
            [
                'topic' => $row['topic'],
                'kind' => $row['kind'],
                'source' => $row['source'],
                'basic_text' => $row['basic_text'],
                'basic_tags' => $row['basic_tags'],
                'advanced_text' => $row['advanced_text'],
                'advanced_tags' => $row['advanced_tags'],
                'aliases' => $row['aliases'] ?? null,
                'tags' => $row['tags'] ?? null,
                'category' => $row['category'] ?? null,
                'provenance' => json_encode((object) $row['provenance'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'plugin' => $row['plugin_id'] ?? null,
                'created' => $createdAt->format(self::TIME_FORMAT),
                'updated' => $updatedAt->format(self::TIME_FORMAT),
            ]
        );
    }

    /**
     * Changes only the given authored columns of a row; null clears a column.
     *
     * @param array<string, string|null> $values
     */
    public function updateAuthored(string $topic, array $values, DateTimeImmutable $now): void
    {
        $allowed = array_flip([...self::AUTHORED_COLUMNS, 'aliases', 'tags', 'category']);
        $values = array_intersect_key($values, $allowed);
        if ($values === []) {
            return;
        }
        $assignments = array_map(static fn (string $column): string => "{$column} = :{$column}", array_keys($values));
        $assignments[] = 'updated_at = :now';

        $this->connection()->executeStatement(
            'UPDATE public.core_worldknowledge_custom SET ' . implode(', ', $assignments) . ' WHERE topic = :topic',
            $values + ['topic' => $topic, 'now' => $now->format(self::TIME_FORMAT)]
        );
    }

    public function delete(string $topic): bool
    {
        return $this->connection()->executeStatement(
            'DELETE FROM public.core_worldknowledge_custom WHERE topic = :topic',
            ['topic' => $topic]
        ) > 0;
    }

    public function deleteAll(): int
    {
        return (int) $this->connection()->executeStatement('DELETE FROM public.core_worldknowledge_custom');
    }
}
