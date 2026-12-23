<?php

// Application-facing operations for supplied World Knowledge articles (public.core_worldknowledge_article)
// combined additively with authored overlays (public.core_worldknowledge_custom).

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use InvalidArgumentException;
use Synth\Core\DbManager\Dao\WorldknowledgeArticleDao;
use Synth\Core\DbManager\Dao\WorldKnowledgeUpdateDao;
use Synth\Core\Entities\Base\AbstractWorldknowledgeArticle;
use Synth\Managers\WorldKnowledgeManager\WorldKnowledgeRules;

/** One row of core_worldknowledge_article and combined retrieval/library reads. */
final class WorldknowledgeArticle extends AbstractWorldknowledgeArticle
{
    use CopiesMappedEntity;

    public const PLAYER_PLACEHOLDER = '{{player}}';

    /** Copies a loaded row into an untracked system object. */
    public static function fromMapped(AbstractWorldknowledgeArticle $mapped): self
    {
        return self::copyOf($mapped);
    }

    /** Returns one active factory article by canonical topic, or null. */
    public static function findByTopic(string $topic, ?object $db = null): ?self
    {
        $article = WorldknowledgeArticleDao::current($db)->findByCanonicalTopic($topic);

        return $article === null ? null : self::copyOf($article);
    }

    /**
     * Lightweight search index (topic, aliases, retrieval_phrases) across active factory articles and custom_only rows.
     *
     * @return list<array{topic: string, aliases: string, retrieval_phrases: string}>
     */
    public static function searchIndex(?object $db = null): array
    {
        return WorldknowledgeArticleDao::current($db)->searchIndex();
    }

    /**
     * Returns supplied factory rows and authored overlays of the given topics in one consistent read,
     * optionally joined with playthrough dynamic appends from core_worldknowledge_update.
     *
     * @param list<string> $topics
     * @return array<string, array{factory: ?array<string, string>, custom: ?array<string, mixed>, dynamic?: list<array<string, mixed>>}>
     */
    public static function combinedFor(
        array $topics,
        ?string $playthroughId = null,
        bool $dynamic = false,
        int $nowGamets = 0,
        bool $gameplay = false,
        bool $legendaryLore = true,
        ?object $db = null
    ): array {
        $combined = WorldknowledgeArticleDao::current($db)->findCombined($topics);
        if ((!$dynamic && !$gameplay) || $combined === [] || $playthroughId === null || $playthroughId === '') {
            return $combined;
        }
        $appendsByTopic = WorldKnowledgeUpdateDao::current($db)->activeFor(
            $playthroughId,
            array_keys($combined),
            $dynamic,
            $gameplay,
            $nowGamets,
            $legendaryLore
        );
        foreach ($appendsByTopic as $topic => $appends) {
            if (isset($combined[$topic])) {
                $combined[$topic]['dynamic'] = $appends;
            }
        }

        return $combined;
    }

    /** Number of active supplied articles. */
    public static function countFactory(?object $db = null): int
    {
        return WorldknowledgeArticleDao::current($db)->countFactory();
    }

    /**
     * Pages the World Knowledge library list (stock + custom + manual entries).
     *
     * @param array<string, mixed> $query
     * @return array{items: list<array<string, mixed>>, total: int, limit: int, offset: int}
     */
    public static function library(array $query, ?object $db = null): array
    {
        if (array_diff(array_keys($query), ['q', 'category', 'source', 'order', 'limit', 'offset']) !== []) {
            throw new InvalidArgumentException('Use only q, category, source, order, limit and offset.');
        }
        $text = static function (string $key, int $max) use ($query): string {
            $value = $query[$key] ?? '';
            if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value) > $max || str_contains($value, "\0")) {
                throw new InvalidArgumentException("{$key} must be UTF-8 text of at most {$max} characters.");
            }

            return trim($value);
        };
        $source = $text('source', 16);
        $order = $text('order', 4) ?: 'asc';
        if (!in_array($source, ['', 'stock', 'custom', 'manual'], true) || !in_array($order, ['asc', 'desc'], true)) {
            throw new InvalidArgumentException('source must be empty, stock, custom or manual, and order asc or desc.');
        }
        $limit = filter_var($query['limit'] ?? '50', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 200]]);
        $offset = filter_var($query['offset'] ?? '0', FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 1000000]]);
        if ($limit === false || $offset === false) {
            throw new InvalidArgumentException('limit must be 1 to 200 and offset 0 to 1000000.');
        }
        $options = [
            'q' => $text('q', 256),
            'category' => $text('category', 256),
            'source' => $source,
            'order' => $order,
            'limit' => $limit,
            'offset' => $offset,
        ];

        return WorldknowledgeArticleDao::current($db)->library($options) + ['limit' => $limit, 'offset' => $offset];
    }

    /**
     * Previews tag access using runtime rules, without location ranking or prompt truncation.
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public static function accessPreview(array $body, ?object $db = null): array
    {
        if (array_diff(array_keys($body), ['knowledge_tags', 'q', 'category', 'limit', 'offset']) !== []) {
            throw new InvalidArgumentException('Unknown World Knowledge preview properties.');
        }
        $tags = $body['knowledge_tags'] ?? null;
        $q = array_key_exists('q', $body) ? $body['q'] : '';
        $category = array_key_exists('category', $body) ? $body['category'] : '';
        foreach (['knowledge_tags' => $tags, 'q' => $q, 'category' => $category] as $key => $value) {
            if ($key === 'knowledge_tags' && $value === null) {
                continue;
            }
            if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || str_contains($value, "\0")
                || mb_strlen($value) > ($key === 'knowledge_tags' ? 20000 : 128)) {
                throw new InvalidArgumentException('World Knowledge preview tags and filters must be bounded UTF-8 text.');
            }
        }
        $limit = array_key_exists('limit', $body) ? $body['limit'] : 25;
        $offset = array_key_exists('offset', $body) ? $body['offset'] : 0;
        if (!is_int($limit) || $limit < 1 || $limit > 50 || !is_int($offset) || $offset < 0 || $offset > 1000000) {
            throw new InvalidArgumentException('World Knowledge preview needs integer limit 1-50 and offset 0-1000000.');
        }
        $npcTags = WorldKnowledgeRules::npcTags($tags);
        $items = [];
        $total = 0;
        $categories = [];
        WorldknowledgeArticleDao::current($db)->scanCombined(
            static function (array $row, array $combined) use ($npcTags, $q, $category, $limit, $offset, &$items, &$total, &$categories): void {
                if (($row['category'] ?? '') !== '') {
                    $categories[(string) $row['category']] = true;
                }
                if ($category !== '' && ($row['category'] ?? '') !== $category) {
                    return;
                }
                $selected = WorldKnowledgeRules::selectArticle((string) $row['topic'], $combined, $npcTags);
                if ($selected === null || ($q !== '' && mb_stripos($selected['topic'] . "\n" . $selected['content'], $q) === false)) {
                    return;
                }
                if ($total >= $offset && count($items) < $limit) {
                    $items[] = $selected + ['category' => $row['category'], 'catalog_version' => $row['catalog_version']];
                }
                $total++;
            }
        );
        $categories = array_map('strval', array_keys($categories));
        sort($categories, SORT_STRING);

        return [
            'mode' => 'tag_access_preview',
            'retrieval_applied' => false,
            'effective_tags' => $npcTags,
            'items' => $items,
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset,
            'categories' => $categories,
        ];
    }
}
