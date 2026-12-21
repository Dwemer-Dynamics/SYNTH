<?php

// Person articles and the NPCs they describe: the own-article guard and the reader tags of bound NPCs.
declare(strict_types=1);

namespace Synth\Managers\WorldKnowledgeManager;

/**
 * Subject bindings of the factory person articles (CHIM 4's Oghma subjects and reader tags).
 *
 * data/fallout_worldknowledge_subjects.csv, written by tools/build-fallout-npc-articles.py, binds each person article
 * to the NPC base records it is about (plugin and local FormID) and lists the reader tags those NPCs carry (home
 * region, community, affiliation). A person article describes what others know of its subject; the subject already
 * has its profile and biography, so the speaking NPC never reads its own article. An article is its own when a
 * binding names the NPC's captured base record, or when it is a person article whose topic is the NPC's name tag.
 */
final class PersonSubjects
{
    private const FILE = 'fallout_worldknowledge_subjects.csv';

    /** @var array<string, list<array{topic: string, tags: list<string>}>>|null bindings by "plugin|last six FormID digits" */
    private static ?array $bindings = null;

    /**
     * Whether $row is the speaking NPC's own article. $npc is the request's NPC row (native callers); null reads the
     * legacy request globals, as the other access checks do.
     */
    public static function isOwnArticle(array $row, ?array $npc): bool
    {
        $name = $npc === null ? strval(\Synth\Bootstrap::config('SYNTH_NAME') ?? '') : strval($npc['npc_name'] ?? '');
        $npc = $npc ?? (\Synth\Bootstrap::config('SYNTH_CORE_CURRENT_NPC_DATA') ?? null);
        $topic = GameplayKnowledge::tag(strval($row['canonical_topic'] ?? $row['topic'] ?? ''));
        if ($topic === '') {
            return false;
        }
        if (strtolower(trim(strval($row['category'] ?? ''))) === 'person' && GameplayKnowledge::tag($name) === $topic) {
            return true;
        }
        foreach (self::boundTo(is_array($npc) ? $npc : null) as $binding) {
            if ($binding['topic'] === $topic) {
                return true;
            }
        }

        return false;
    }

    /**
     * The reader tags of the person articles bound to the NPC's base record; empty without a binding.
     *
     * @return list<string>
     */
    public static function readerTags(array $npc): array
    {
        $tags = [];
        foreach (self::boundTo($npc) as $binding) {
            array_push($tags, ...$binding['tags']);
        }

        return array_values(array_unique($tags));
    }

    /**
     * Bindings of the NPC's captured base record (extended_data base_origin_plugin and baseid).
     *
     * @return list<array{topic: string, tags: list<string>}>
     */
    private static function boundTo(?array $npc): array
    {
        $captured = $npc['extended_data'] ?? [];
        if (is_string($captured)) {
            $captured = json_decode($captured, true);
        }
        if (!is_array($captured) || !is_string($captured['base_origin_plugin'] ?? null) || !is_string($captured['baseid'] ?? null)
            || preg_match('/^(?:0x)?[0-9a-f]{2}([0-9a-f]{6})$/i', trim($captured['baseid']), $match) !== 1) {
            return [];
        }

        return self::bindings()[strtolower(trim($captured['base_origin_plugin'])).'|'.strtoupper($match[1])] ?? [];
    }

    /** @return array<string, list<array{topic: string, tags: list<string>}>> */
    private static function bindings(): array
    {
        if (self::$bindings !== null) {
            return self::$bindings;
        }
        self::$bindings = [];
        $handle = @fopen(dirname(__DIR__, 2).'/data/'.self::FILE, 'rb');
        if ($handle === false) {
            // No bindings file: only the name-tag rule applies.
            return self::$bindings;
        }
        try {
            if (fgetcsv($handle, 0, ',', '"', '\\') !== ['plugin', 'formid', 'topic', 'reader_tags']) {
                return self::$bindings;
            }
            while (($row = fgetcsv($handle, 0, ',', '"', '\\')) !== false) {
                if (count($row) !== 4 || preg_match('/^[0-9A-F]{2}([0-9A-F]{6})$/', strval($row[1]), $match) !== 1) {
                    continue;
                }
                $topic = GameplayKnowledge::tag(strval($row[2]));
                if ($topic === '') {
                    continue;
                }
                $tags = array_values(array_filter(array_map('synthWorldKnowledgeNormalizeAccessTag', explode(',', strval($row[3])))));
                self::$bindings[strtolower(trim(strval($row[0]))).'|'.$match[1]][] = ['topic' => $topic, 'tags' => $tags];
            }
        } finally {
            fclose($handle);
        }

        return self::$bindings;
    }
}
