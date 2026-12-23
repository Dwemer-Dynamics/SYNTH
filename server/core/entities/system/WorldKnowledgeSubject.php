<?php

// Application-facing reads of World Knowledge subject bindings (public.core_worldknowledge_subject)
// and package-supplied reader tags (public.core_worldknowledge_reader_tags).

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\WorldKnowledgeSubjectDao;

final class WorldKnowledgeSubject
{
    /**
     * Returns the topics bound to the base records of the NPC's actors, sorted.
     *
     * @return list<string>
     */
    public static function topicsAbout(int $characterId, ?object $db = null): array
    {
        return WorldKnowledgeSubjectDao::current($db)->topicsForCharacter($characterId);
    }

    /**
     * Returns the topics of the NPC's own articles and the reader tags they grant, both sorted.
     *
     * @return array{topics: list<string>, tags: list<string>}
     */
    public static function about(int $characterId, ?object $db = null): array
    {
        $about = WorldKnowledgeSubjectDao::current($db)->aboutCharacter($characterId);
        $tags = array_merge($about['tags'], array_map(self::personTag(...), $about['topics']));
        $tags = array_values(array_unique(array_filter($tags, static fn (string $tag): bool => $tag !== '')));
        sort($tags, SORT_STRING);

        return ['topics' => $about['topics'], 'tags' => $tags];
    }

    /** Returns the canonical person tag derived from a topic key. */
    public static function personTag(string $topic): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', '_', mb_strtolower($topic, 'UTF-8')), '_');
    }

    /**
     * Returns subject bindings whose plugins are present in core_plugins (loaded Fallout plugins).
     *
     * @return list<array{plugin: string, formid: string, topic: string}>
     */
    public static function loadedBindings(?object $db = null): array
    {
        return WorldKnowledgeSubjectDao::current($db)->loadedBindings();
    }
}
