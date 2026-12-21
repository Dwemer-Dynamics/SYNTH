<?php

// Share the saved actor's automatic access tags and per-NPC exclusions with the editor.
declare(strict_types=1);

namespace Synth\Managers\WorldKnowledgeManager;

use Synth\Core\Entities\System\NpcBiographyTemplate;
use Synth\Managers\FactionManager\FactionCatalog;

require_once __DIR__.'/Native/worldknowledge_forced_context.php';

final class NpcKnowledgeTags
{
    // Use the registered template key, including mapped Fallout actors with localized display names.
    // Older profiles may carry only a codename. Never guess a template from a display name.
    public static function inherited(?object $db, array $npc, string $name, bool $ambient = false): array
    {
        $metadata = $npc['metadata'] ?? [];
        if (is_string($metadata)) {
            $metadata = json_decode($metadata, true);
        }
        $keys = [$npc['npc_codename'] ?? null, ((array) $metadata)['bio_template'] ?? null];
        $keys = array_filter($keys, static fn ($key): bool => is_string($key) && trim($key) !== '');
        // Use the same reader key as rumors. Article-only names can exceed the rumor limit.
        $reader = GameplayKnowledge::tag($name);
        $tags = [$reader !== '' ? $reader : $name];
        foreach (array_unique($keys) as $key) {
            if (trim($key) !== '' && $db !== null) {
                array_push($tags, ...explode(',', NpcBiographyTemplate::knowledgeTags($db, trim($key))));
            }
        }
        if (is_array($npc['extended_data'] ?? null) || is_object($npc['extended_data'] ?? null)) {
            $npc['extended_data'] = json_encode($npc['extended_data']);
        }
        $signals = \synthWorldKnowledgeCurrentNpcSignals($db, $ambient ? null : $npc);
        array_push($tags, ...$signals['race'], ...$signals['faction'], ...PersonSubjects::readerTags($npc));
        // Most shipped faction records have no usable game name, so their curated knowledge tag stands in.
        $extended = json_decode((string) ($npc['extended_data'] ?? ''), true);
        array_push($tags, ...FactionCatalog::knowledgeTags(is_array($extended) ? $extended : []));

        return self::effective('', $tags);
    }

    // Project the saved actor only. Never borrow the current player's location for an editor read.
    public static function editorRow(array $row): array
    {
        // The entity editor preserves JSON objects. Convert a local copy for the runtime identity check.
        $actor = $row;
        if (is_object($actor['extended_data'] ?? null)) {
            $actor['extended_data'] = (array) $actor['extended_data'];
        }
        $row['worldknowledge_prewar'] = \synthWorldKnowledgeCurrentNpcIsPrewar($actor);
        $row['worldknowledge_inherited'] = $row['worldknowledge_prewar'] ? ['prewar']
            : self::inherited(\Synth\Bootstrap::db(), $actor, (string) ($row['npc_name'] ?? ''));

        return $row;
    }

    // A name added for rumor delivery must respect the same NPC exclusions as article access.
    public static function exclusions(string $stored): array
    {
        $removed = [];
        foreach (explode(',', $stored) as $raw) {
            $tag = \synthWorldKnowledgeNormalizeAccessTag($raw);
            if (str_starts_with($tag, '!')) {
                $removed[] = \synthWorldKnowledgeNormalizeAccessTag(substr($tag, 1));
            }
        }

        return $removed;
    }

    // Only stored NPC negatives are directives. Apply them after all positive sources have joined.
    public static function effective(string $stored, array $automatic = []): array
    {
        $tags = [];
        $removed = [
            WorldKnowledgeValues::TAG_COMMON,
            WorldKnowledgeRules::TAG_ESOTERIC,
            'blocked',
            '',
            ...self::exclusions($stored),
        ];
        foreach ([...explode(',', $stored), ...$automatic] as $value) {
            $tag = \synthWorldKnowledgeNormalizeAccessTag($value);
            if (!str_starts_with($tag, '!')) {
                // A namespace can resolve to a plain alias such as person:Brotherhood.
                $tags[] = \synthWorldKnowledgeNormalizeAccessTag($tag);
            }
        }

        return array_values(array_diff(array_unique($tags), $removed));
    }
}
