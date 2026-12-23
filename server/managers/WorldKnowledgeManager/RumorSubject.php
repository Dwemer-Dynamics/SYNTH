<?php

/**
 * Who a rumor is about, for its score and its spread: the lore tags of the subject's World Knowledge article and of its own
 * NPC row (core_npc.worldknowledge_tags) say whether it is a famous figure and which factions hear of it.
 */
declare(strict_types=1);

namespace Synth\Managers\WorldKnowledgeManager;

use Synth\Core\Entities\System\Npc;
use Synth\Core\Entities\System\WorldknowledgeArticle;

require_once __DIR__ . '/Native/worldknowledge_topic.php';

final class RumorSubject
{
    /**
     * A figure everyone knows of (basic lore open to all) or one a faction knows by name is famous. The factions are
     * every faction its article or its own row names. $topic is a character tag or article topic.
     *
     * @return array{famous: bool, factions: list<string>}
     */
    public static function of(?object $db, string $topic, string $npcTags = ''): array
    {
        $article = $topic === '' ? [] : (WorldknowledgeArticle::combinedFor([$topic], db: $db)[$topic] ?? []);
        $text = $article['custom'] ?? $article['factory'] ?? [];
        $basic = self::tags(strval($text['basic_tags'] ?? '') . ',' . $npcTags);
        $all = array_merge($basic, self::tags(strval($text['advanced_tags'] ?? '')));

        return [
            'famous' => in_array('common', $basic, true) || self::factions($basic) !== [],
            'factions' => self::factions($all),
        ];
    }

    /**
     * The subject of a fact about a registered NPC: of() with the NPC row's own lore tags.
     *
     * @return array{famous: bool, factions: list<string>}
     */
    public static function npc(?object $db, string $playthrough, string $tag, string $name): array
    {
        return self::of($db, $tag, Npc::knowledgeTags($db, $playthrough, $name));
    }

    /** @return list<string> the granting access tags of a comma-separated list; `!tag` denials are left out. */
    private static function tags(string $list): array
    {
        return array_values(array_filter(array_map(\synthWorldKnowledgeNormalizeAccessTag(...), explode(',', $list)),
            static fn (string $tag): bool => $tag !== '' && $tag[0] !== '!'));
    }

    /**
     * The factions among access tags. Far Harbor is a region as well, which the region steps already reach.
     *
     * @param list<string> $tags
     * @return list<string>
     */
    private static function factions(array $tags): array
    {
        return array_values(array_unique(array_diff(array_intersect($tags, WorldKnowledgeGameplayRules::FACTION_TAGS),
            RumorSeverity::ALL_REGIONS)));
    }
}
