<?php

declare(strict_types=1);

namespace Synth\Managers\WorldKnowledgeManager;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use InvalidArgumentException;
use Synth\Core\DbManager\Dao\WorldknowledgeArticleDao;
use Synth\Core\DbManager\Editor\EditError;

require_once __DIR__ . '/Native/worldknowledge_topic.php';

/**
 * The writes of the World Knowledge library page (ui/templates/worldknowledge.twig): the rules the legacy page
 * (ui/worldknowledge_upload.php) applies to a typed article, behind /api/v1/edit/worldknowledge-library.
 *
 * Stock (factory) articles never change. Saving over one writes a custom article with the same canonical topic, which
 * replaces it while it is active. Removing a custom article only marks it inactive, so it can be recovered; the
 * effective view (synth.worldknowledge_effective) and retrieval skip it, and the stock article it replaced shows again.
 * Topic, aliases and access rules are normalised as the legacy page does, aliases another article owns are dropped
 * (and reported), and the search vector is refreshed after every write.
 */
final class WorldKnowledgeLibrary
{
    /** The fields a save accepts besides `origin`. */
    public const FIELDS = ['topic', 'aliases', 'topic_desc', 'knowledge_class', 'topic_desc_basic', 'knowledge_class_basic', 'tags', 'category'];

    private const MAX_TOPIC = 128;
    private const MAX_TEXT = 65536;

    public function __construct(private readonly WorldknowledgeArticleDao $articles)
    {
    }

    /**
     * Saves one article. Without `origin` it creates a custom article; with `origin` (the entry_id the page edited) it
     * rewrites that active custom article, or writes a custom article that replaces that active stock article.
     *
     * @param array<string, mixed> $body
     * @return array{entry_id: int, mode: 'created'|'replaced'|'updated', rejected_aliases: list<array{alias: string, reason: string}>}
     * @throws EditError
     */
    public function save(array $body): array
    {
        $unknown = array_diff(array_keys($body), [...self::FIELDS, 'origin']);
        if ($unknown !== []) {
            throw EditError::invalid('Send only origin, ' . implode(', ', self::FIELDS) . '.', 'unknown_field');
        }
        $text = [];
        foreach (self::FIELDS as $field) {
            $value = $body[$field] ?? '';
            if (!is_string($value) || strlen($value) > self::MAX_TEXT) {
                throw EditError::invalid($field . ' must be text of at most 64 KiB.', 'invalid_field');
            }
            $text[$field] = $value;
        }
        $origin = null;
        if (array_key_exists('origin', $body) && $body['origin'] !== null) {
            $origin = $this->articleOf($body['origin']);
            if (!$this->truthy($origin['is_active'])) {
                throw EditError::conflict('This article was removed meanwhile. Reload the list.', 'stale_article');
            }
        }

        $topic = \synthWorldKnowledgeNormalizeCanonicalTopic($text['topic']);
        if ($origin !== null && $origin['source_kind'] === 'factory') {
            // Replacing a stock article keeps its topic, so the custom article takes its place.
            $topic = (string) $origin['topic'];
        }
        if ($topic === '' || strlen($topic) > self::MAX_TOPIC) {
            throw EditError::invalid('A topic of 1 to 128 letters, digits or underscores is required.', 'invalid_topic');
        }
        if (trim($text['topic_desc']) === '' && trim($text['topic_desc_basic']) === '') {
            throw EditError::invalid('Write at least one description (basic or advanced).', 'missing_description');
        }
        $canonical = $origin !== null && $origin['source_kind'] === 'factory'
            ? (string) $origin['canonical_topic']
            : \synthWorldKnowledgeCanonicalTopic($topic);
        $standalone = !($origin !== null && $origin['source_kind'] === 'factory')
            && !$this->hasFactoryArticle($canonical);
        $advanced = $this->validateAccessTags(
            $text['knowledge_class'],
            'knowledge_class',
            WorldKnowledgeValues::LEVEL_ADVANCED,
            $standalone
        );
        $basic = $this->validateAccessTags(
            $text['knowledge_class_basic'],
            'knowledge_class_basic',
            WorldKnowledgeValues::LEVEL_BASIC,
            $standalone
        );
        $aliases = \synthWorldKnowledgeFilterAliases($topic, $text['aliases'], $this->articles->effectiveAliasRows());
        $fields = [
            'topic' => $topic,
            'aliases' => $aliases['aliases'],
            'topic_desc' => $text['topic_desc'],
            'knowledge_class' => $advanced,
            'topic_desc_basic' => $text['topic_desc_basic'],
            'knowledge_class_basic' => $basic,
            'tags' => trim($text['tags']),
            'category' => trim($text['category']),
            'canonical_topic' => $canonical,
        ];

        try {
            if ($origin !== null && $origin['source_kind'] === 'custom') {
                if ($canonical !== (string) $origin['canonical_topic'] && ($this->articles->effectiveOrigin($canonical)['source_kind'] ?? '') === 'custom') {
                    throw EditError::conflict('Another of your articles already has this topic.', 'topic_taken');
                }
                if ($this->articles->updateActiveCustom((int) $origin['entry_id'], $fields) !== 1) {
                    throw EditError::conflict('This article was removed meanwhile. Reload the list.', 'stale_article');
                }
                $entryId = (int) $origin['entry_id'];
                $mode = 'updated';
            } else {
                $effective = $this->articles->effectiveOrigin($canonical);
                if ($origin === null && $effective !== null) {
                    throw EditError::conflict('An article with this topic already exists. Edit it instead.', 'topic_taken');
                }
                if ($origin !== null && ($effective['source_kind'] ?? '') !== 'factory') {
                    throw EditError::conflict('This stock article is already replaced by one of yours. Reload the list.', 'stale_article');
                }
                $entryId = $this->articles->insertCustom($fields);
                $mode = $origin === null ? 'created' : 'replaced';
            }
        } catch (UniqueConstraintViolationException) {
            throw EditError::conflict('Another of your articles already has this topic.', 'topic_taken');
        }
        $this->articles->refreshCustomVector($canonical);

        return ['entry_id' => $entryId, 'mode' => $mode, 'rejected_aliases' => $aliases['rejected']];
    }

    /**
     * Takes one active custom article out of use; it stays stored and can be recovered.
     *
     * @throws EditError
     */
    public function remove(mixed $entryId): void
    {
        $article = $this->articleOf($entryId);
        if ($article['source_kind'] !== 'custom') {
            throw EditError::invalid('Stock articles cannot be removed.', 'stock_article');
        }
        if ($this->articles->setCustomActive((int) $article['entry_id'], false) !== 1) {
            throw EditError::conflict('This article is already removed.', 'stale_article');
        }
    }

    /**
     * Puts one removed custom article back into use. Refused while another of your articles has its topic.
     *
     * @throws EditError
     */
    public function recover(mixed $entryId): void
    {
        $article = $this->articleOf($entryId);
        if ($article['source_kind'] !== 'custom') {
            throw EditError::invalid('Stock articles cannot be recovered.', 'stock_article');
        }
        // The unique index allows one active article of yours per topic; the check gives the refusal its own text.
        if ($this->truthy($article['is_active']) === false
            && ($this->articles->effectiveOrigin((string) $article['canonical_topic'])['source_kind'] ?? '') === 'custom') {
            throw EditError::conflict('Another of your articles now has this topic. Remove it first.', 'topic_taken');
        }
        try {
            $changed = $this->articles->setCustomActive((int) $article['entry_id'], true);
        } catch (UniqueConstraintViolationException) {
            throw EditError::conflict('Another of your articles now has this topic. Remove it first.', 'topic_taken');
        }
        if ($changed !== 1) {
            throw EditError::conflict('This article is already in use.', 'stale_article');
        }
        $this->articles->refreshCustomVector((string) $article['canonical_topic']);
    }

    /**
     * The ownership row of an entry_id given by the client.
     *
     * @return array<string, mixed>
     * @throws EditError
     */
    private function articleOf(mixed $entryId): array
    {
        $text = is_int($entryId) ? (string) $entryId : $entryId;
        if (!is_string($text) || preg_match('/\A[1-9][0-9]{0,17}\z/', $text) !== 1) {
            throw EditError::invalid('An article is named by its entry_id.', 'invalid_key');
        }

        return $this->articles->ownership((int) $text) ?? throw EditError::notFound('No article has this entry_id.', 'record_not_found');
    }

    /**
     * Validates and canonicalizes one level's access tags. Cross-tier tag overlap is allowed;
     * stock-article advanced edits refuse "common".
     *
     * @throws EditError
     */
    private function validateAccessTags(string $raw, string $field, string $level, bool $standalone): string
    {
        if (trim($raw) === '') {
            return '';
        }
        if (str_contains($raw, '&') || str_contains($raw, '|')) {
            throw EditError::invalid("{$field} cannot contain compound '&' or '|' expressions.", 'invalid_tags');
        }
        $tokens = [];
        foreach (preg_split('/\s*[,;]\s*/u', trim($raw)) ?: [] as $token) {
            $token = trim($token);
            if ($token === '') {
                continue;
            }
            if (preg_match('/^!?(?:person|region|community|place|faction|role|domain|race):[a-z0-9][a-z0-9_\s]*$/i', $token) === 1) {
                $normalized = \synthWorldKnowledgeNormalizeAccessTag($token);
                $tokens[] = $normalized !== '' ? $normalized : $token;
                continue;
            }
            $plain = preg_replace('/\s+/', '_', strtolower($token)) ?? '';
            if (preg_match('/^!?[a-z0-9][a-z0-9_]*$/', $plain) === 1) {
                $normalized = \synthWorldKnowledgeNormalizeAccessTag($plain);
                $tokens[] = $normalized !== '' ? $normalized : $plain;
                continue;
            }
            $tokens[] = $token;
        }
        try {
            $validated = WorldKnowledgeValues::validateTags(implode(', ', $tokens), $field, $level, $standalone);
        } catch (InvalidArgumentException $error) {
            throw EditError::invalid($error->getMessage(), 'invalid_tags');
        }

        return \synthWorldKnowledgeNormalizeAccessRule($validated ?? '');
    }

    /** Checks whether a stock (factory) article exists for this canonical topic so re-edits never become standalone. */
    private function hasFactoryArticle(string $canonical): bool
    {
        try {
            if ($this->articles->existsFactoryTopic($canonical)) {
                return true;
            }
        } catch (\Throwable) {
            // Lightweight test doubles without an EntityManager fall back to effectiveOrigin().
        }

        return ($this->articles->effectiveOrigin($canonical)['source_kind'] ?? '') === 'factory';
    }

    /** PostgreSQL booleans arrive as bool or as 't'/'f', depending on the driver. */
    private function truthy(mixed $value): bool
    {
        return $value === true || $value === 't' || $value === 1 || $value === '1' || $value === 'true';
    }
}
