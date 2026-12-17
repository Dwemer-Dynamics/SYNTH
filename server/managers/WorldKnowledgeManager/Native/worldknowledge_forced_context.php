<?php

require_once(__DIR__.DIRECTORY_SEPARATOR.'worldknowledge_topic.php');
require_once(__DIR__.DIRECTORY_SEPARATOR.'worldknowledge_runtime.php');

if (!function_exists('synthWorldKnowledgeNormalizeLookupLabel')) {
    function synthWorldKnowledgeNormalizeLookupLabel($value): string
    {
        $value = preg_replace('/([a-z0-9])([A-Z])/u', '$1 $2', trim((string)$value));
        $value = strtolower(str_replace('_', ' ', (string)$value));
        $value = preg_replace('/[^a-z0-9]+/u', ' ', $value);
        return trim((string)preg_replace('/\s+/u', ' ', $value));
    }
}

if (!function_exists('synthWorldKnowledgeUniqueSignals')) {
    function synthWorldKnowledgeUniqueSignals(array $signals): array
    {
        $result = [];
        foreach ($signals as $signal) {
            $normalized = synthWorldKnowledgeNormalizeLookupLabel($signal);
            if ($normalized !== '' && !isset($result[$normalized])) {
                $result[$normalized] = $normalized;
            }
        }
        return array_values($result);
    }
}

if (!function_exists('synthWorldKnowledgeLocationNameSignals')) {
    function synthWorldKnowledgeLocationNameSignals($location): array
    {
        $normalized = synthWorldKnowledgeNormalizeLookupLabel($location);
        if ($normalized === '') {
            return [];
        }

        $signals = [$normalized];
        $genericSuffixes = [
            'general store', 'trading post', 'medical clinic', 'police station',
            'ranger station', 'train station', 'power station', 'air force base',
            'hotel and casino', 'hotel', 'casino', 'saloon', 'store', 'shop',
            'market', 'office', 'house', 'home', 'farm', 'camp', 'vault',
            'bunker', 'cave', 'mine', 'factory', 'schoolhouse', 'station',
        ];
        foreach ($genericSuffixes as $suffix) {
            if ($normalized === $suffix || !str_ends_with($normalized, ' ' . $suffix)) {
                continue;
            }
            $base = trim(substr($normalized, 0, -strlen($suffix)));
            if ($base !== '') {
                $signals[] = $base;
            }
            break;
        }

        return synthWorldKnowledgeUniqueSignals($signals);
    }
}

if (!function_exists('synthWorldKnowledgeBuildLocationSignalGroups')) {
    function synthWorldKnowledgeBuildLocationSignalGroups($location, $worldspace, array $rows): array
    {
        $locationSignals = synthWorldKnowledgeLocationNameSignals($location);
        $worldspaceSignals = [$worldspace];

        foreach ($rows as $row) {
            $locationSignals = array_merge(
                $locationSignals,
                synthWorldKnowledgeLocationNameSignals($row['name'] ?? '')
            );
            $worldspaceSignals[] = $row['worldspace'] ?? '';
        }

        return [
            'location' => synthWorldKnowledgeUniqueSignals($locationSignals),
            'worldspace' => synthWorldKnowledgeUniqueSignals($worldspaceSignals),
        ];
    }
}

if (!function_exists('synthWorldKnowledgeCurrentNpcSignals')) {
    /** Collect grounded race/species and faction labels from the active NPC profile.
     *  A native caller passes its admitted NPC row; faction names then come only from the explicit $db. */
    function synthWorldKnowledgeCurrentNpcSignals($db, ?array $npc = null, bool $forPrompt = false): array
    {
        $explicit = $npc !== null;
        $npc = $npc ?? (\Synth\Bootstrap::config('SYNTH_CORE_CURRENT_NPC_DATA') ?? []);
        if (!is_array($npc)) {
            return ['race' => [], 'faction' => []];
        }

        $race = trim((string)($npc['race'] ?? ''));
        $raceSignals = [$race];
        $normalizedRace = synthWorldKnowledgeNormalizeLookupLabel($race);
        foreach ([' race', ' species'] as $suffix) {
            if ($normalizedRace !== '' && str_ends_with($normalizedRace, $suffix)) {
                $raceSignals[] = trim(substr($normalizedRace, 0, -strlen($suffix)));
            }
        }

        $extended = json_decode((string)($npc['extended_data'] ?? '{}'), true);
        $factions = is_array($extended) && is_array($extended['factions'] ?? null)
            ? $extended['factions']
            : [];
        // Forced articles are visible prompt text. Keep raw access tags separate and never
        // re-resolve a stored membership through the current occupant of its runtime slot.
        if ($forPrompt) {
            $labels = $factions ? \Synth\Managers\FactionManager\FactionCatalog::prompt($extended, true) : [];
            return [
                'race' => synthWorldKnowledgeUniqueSignals($raceSignals),
                'faction' => synthWorldKnowledgeUniqueSignals($labels),
            ];
        }
        $factionSignals = [];
        $formIds = [];
        foreach ($factions as $faction) {
            if (!is_array($faction) || (isset($faction['rank']) && intval($faction['rank']) < 0)) {
                continue;
            }
            foreach (['name', 'faction_name', 'label'] as $nameKey) {
                if (trim((string)($faction[$nameKey] ?? '')) !== '') {
                    $factionSignals[] = (string)$faction[$nameKey];
                }
            }
            $formId = trim((string)($faction['formid'] ?? ''));
            if ($formId !== '') {
                $formIds[] = $formId;
                if (!$explicit && function_exists('lookupDescriptionByFormID')) {
                    $record = lookupDescriptionByFormID($formId);
                    if (is_array($record) && trim((string)($record['name'] ?? '')) !== '') {
                        $factionSignals[] = (string)$record['name'];
                    }
                }
            }
        }

        if ($db && method_exists($db, 'fetchAll') && method_exists($db, 'escape') && $formIds !== []) {
            $upperFormIds = array_map(
                static fn(string $formId): string => strtoupper($formId),
                array_values(array_unique($formIds))
            );
            try {
                foreach (\Synth\Core\DbManager\Dao\FactionDao::current($db)->namesByFormIds($upperFormIds) as $name) {
                    $factionSignals[] = $name;
                }
            } catch (Throwable) {
                // Older installs can reach this code before the factions table migration runs.
            }
        }

        return [
            'race' => synthWorldKnowledgeUniqueSignals($raceSignals),
            'faction' => synthWorldKnowledgeUniqueSignals($factionSignals),
        ];
    }
}

if (!function_exists('synthWorldKnowledgeCollectLocationSignalGroups')) {
    /** Location and worldspace signals. A native caller passes its bound snapshot's world object and never
     *  falls back to the latest stored world context or last known location. */
    function synthWorldKnowledgeCollectLocationSignalGroups($db, ?array $world = null): array
    {
        if ($world !== null) {
            // Same unknown-value rule as synthWorldContextLocationFromPayload, which native requests do not load.
            $known = static fn($value): string => is_string($value) && !in_array(strtolower(trim($value)),
                ['', 'unknown', 'unknown location', 'none', 'null'], true) ? trim($value) : '';
            $worldspace = $known($world['worldspace'] ?? null);
            $location = $known($world['location'] ?? null);
            if ($location === '') $location = $worldspace;
        } else {
            $payload = function_exists('synthLatestWorldContextPayload')
                ? synthLatestWorldContextPayload()
                : null;
            $location = function_exists('synthWorldContextLocationFromPayload')
                ? synthWorldContextLocationFromPayload($payload)
                : '';
            if ($location === '' && function_exists('DataLastKnownLocationHuman')) {
                $location = trim((string)DataLastKnownLocationHuman(false, false));
            }
            $worldspace = function_exists('synthWorldContextWorldspaceFromPayload')
                ? synthWorldContextWorldspaceFromPayload($payload)
                : '';
        }

        $rows = [];
        if ($location !== '' && $db && method_exists($db, 'fetchAll')) {
            $locationKey = synthWorldKnowledgeNormalizeLookupLabel($location);
            $hasWorldspace = false;
            if (function_exists('locationsTableColumns')) {
                $columns = locationsTableColumns();
                $hasWorldspace = !empty($columns['worldspace']);
            }
            $rows = \Synth\Core\DbManager\Dao\LocationLegacyDao::current($db)->byNormalizedName($locationKey, $hasWorldspace);
        }

        return synthWorldKnowledgeBuildLocationSignalGroups(
            $location,
            $worldspace,
            is_array($rows) ? $rows : []
        );
    }
}

if (!function_exists('synthWorldKnowledgeTopicAliases')) {
    function synthWorldKnowledgeTopicAliases($topic, $aliases = ''): array
    {
        return synthWorldKnowledgeUniqueSignals(array_merge(
            synthWorldKnowledgeTopicParts($topic),
            synthWorldKnowledgeSplitAliases($aliases)
        ));
    }
}

if (!function_exists('synthWorldKnowledgeFindRowsForSignals')) {
    function synthWorldKnowledgeFindRowsForSignals($db, array $signals): array
    {
        $signals = synthWorldKnowledgeUniqueSignals($signals);
        if (!$db || empty($signals) || !method_exists($db, 'fetchAll')) {
            return [];
        }

        try {
            $rows = \Synth\Core\DbManager\Dao\WorldknowledgeArticleDao::current($db)->effectiveRowsForSignals($signals);
        } catch (Throwable) {
            $rows = \Synth\Core\DbManager\Dao\WorldknowledgeArticleDao::current($db)->articleRowsForSignals($signals);
        }

        $rows = is_array($rows) ? $rows : [];
        $priorities = array_flip($signals);
        usort($rows, static function ($left, $right) use ($priorities) {
            $leftPriority = PHP_INT_MAX;
            foreach (synthWorldKnowledgeTopicAliases($left['topic'] ?? '', $left['aliases'] ?? '') as $alias) {
                $leftPriority = min($leftPriority, $priorities[$alias] ?? PHP_INT_MAX);
            }
            $rightPriority = PHP_INT_MAX;
            foreach (synthWorldKnowledgeTopicAliases($right['topic'] ?? '', $right['aliases'] ?? '') as $alias) {
                $rightPriority = min($rightPriority, $priorities[$alias] ?? PHP_INT_MAX);
            }
            return $leftPriority <=> $rightPriority;
        });

        return $rows;
    }
}

if (!function_exists('synthWorldKnowledgeClassAllows')) {
    function synthWorldKnowledgeClassAllows($classes, array $knowledgeTags): bool
    {
        $decision = synthWorldKnowledgeClassDecision((string)$classes, $knowledgeTags);
        return $decision['allowed'];
    }
}

if (!function_exists('synthWorldKnowledgeResolveKnowledgePayload')) {
    function synthWorldKnowledgeResolveKnowledgePayload(array $row, array $knowledgeTags): ?array
    {
        $decision = synthWorldKnowledgeAccessDecision($row, $knowledgeTags);
        return $decision['level'] === 'denied'
            ? null
            : ['level' => $decision['level'], 'description' => $decision['description']];
    }
}

if (!function_exists('synthWorldKnowledgeTopicWasInjected')) {
    function synthWorldKnowledgeTopicWasInjected($topic): bool
    {
        foreach (synthWorldKnowledgeTopicAliases($topic) as $alias) {
            if (!empty(\Synth\Bootstrap::config('WORLDKNOWLEDGE_INJECTED_TOPICS')[$alias])) {
                return true;
            }
        }
        return false;
    }
}

if (!function_exists('synthWorldKnowledgeMarkTopicInjected')) {
    function synthWorldKnowledgeMarkTopicInjected($topic): void
    {
        foreach (synthWorldKnowledgeTopicAliases($topic) as $alias) {
            \Synth\Bootstrap::setAt('WORLDKNOWLEDGE_INJECTED_TOPICS', $alias, true);
        }
    }
}

if (!function_exists('synthWorldKnowledgeAppendForcedRows')) {
    function synthWorldKnowledgeAppendForcedRows(array $rows, array $knowledgeTags, string $source, int $limit): int
    {
        $added = 0;
        foreach ($rows as $row) {
            $remaining = intval(\Synth\Bootstrap::config('WORLDKNOWLEDGE_FORCED_REMAINING') ?? PHP_INT_MAX);
            if ($added >= $limit || $remaining <= 0 || synthWorldKnowledgeTopicWasInjected($row['topic'] ?? '')) {
                continue;
            }
            $topic = synthWorldKnowledgeCanonicalTopic($row['topic'] ?? '');
            $decision = synthWorldKnowledgeAccessDecision($row, $knowledgeTags);
            \Synth\Bootstrap::append('WORLDKNOWLEDGE_FORCED_SIGNALS', [
                'source' => $source,
                'topic' => $topic,
                'level' => $decision['level'],
                'reason' => $decision['reason'],
            ]);
            if ($decision['level'] === 'denied') {
                synthWorldKnowledgeMarkTopicInjected($row['topic'] ?? '');
                continue;
            }
            \Synth\Bootstrap::set('WORLDKNOWLEDGE_HINT', \Synth\Bootstrap::config('WORLDKNOWLEDGE_HINT') . ((\Synth\Bootstrap::config('WORLDKNOWLEDGE_HINT') === '' ? '' : "\n")
                . synthWorldKnowledgeRenderArticleXml($row, $decision, $source)));
            synthWorldKnowledgeMarkTopicInjected($row['topic'] ?? '');
            $added++;
            if (\Synth\Bootstrap::has('WORLDKNOWLEDGE_FORCED_REMAINING')) {
                \Synth\Bootstrap::set('WORLDKNOWLEDGE_FORCED_REMAINING', max(0, $remaining - 1));
            }
            if (class_exists('Logger')) {
                Logger::info("[WORLDKNOWLEDGE] Forced {$source} article: {$topic}");
            }
        }
        return $added;
    }
}

if (!function_exists('synthWorldKnowledgeInjectForcedActorContext')) {
    function synthWorldKnowledgeInjectForcedActorContext($db): int
    {
        if (intval(\Synth\Bootstrap::config('WORLDKNOWLEDGE_FORCED_REMAINING') ?? PHP_INT_MAX) <= 0) {
            return 0;
        }
        $signals = synthWorldKnowledgeCurrentNpcSignals($db, forPrompt: true);
        $knowledgeTags = synthWorldKnowledgeKnowledgeTags();
        $added = 0;
        $isEnabled = static fn($value): bool => \Synth\Managers\WorldKnowledgeManager\TurnWorldKnowledge::enabled($value);
        if ($isEnabled(\Synth\Bootstrap::config('RACE_WORLDKNOWLEDGE') ?? true)) {
            $added += synthWorldKnowledgeAppendForcedRows(
                synthWorldKnowledgeFindRowsForSignals($db, $signals['race']),
                $knowledgeTags,
                'race',
                1
            );
        }
        if (intval(\Synth\Bootstrap::config('WORLDKNOWLEDGE_FORCED_REMAINING') ?? PHP_INT_MAX) > 0
            && $isEnabled(\Synth\Bootstrap::config('FACTION_WORLDKNOWLEDGE') ?? true)) {
            $added += synthWorldKnowledgeAppendForcedRows(
                synthWorldKnowledgeFindRowsForSignals($db, $signals['faction']),
                $knowledgeTags,
                'faction',
                3
            );
        }
        return $added;
    }
}

if (!function_exists('synthWorldKnowledgeInjectForcedLocationContext')) {
    function synthWorldKnowledgeInjectForcedLocationContext($db): int
    {
        if (intval(\Synth\Bootstrap::config('WORLDKNOWLEDGE_FORCED_REMAINING') ?? PHP_INT_MAX) <= 0) {
            return 0;
        }
        $enabledValue = \Synth\Bootstrap::config('LOCATION_WORLDKNOWLEDGE') ?? true;
        $enabled = \Synth\Managers\WorldKnowledgeManager\TurnWorldKnowledge::enabled($enabledValue);
        if (!$enabled) {
            return 0;
        }

        $knowledgeTags = synthWorldKnowledgeKnowledgeTags();
        $signals = synthWorldKnowledgeCollectLocationSignalGroups($db);
        $added = synthWorldKnowledgeAppendForcedRows(
            synthWorldKnowledgeFindRowsForSignals($db, $signals['location']),
            $knowledgeTags,
            'location',
            1
        );
        if (intval(\Synth\Bootstrap::config('WORLDKNOWLEDGE_FORCED_REMAINING') ?? PHP_INT_MAX) <= 0) {
            return $added;
        }
        $added += synthWorldKnowledgeAppendForcedRows(
            synthWorldKnowledgeFindRowsForSignals($db, $signals['worldspace']),
            $knowledgeTags,
            'worldspace',
            1
        );

        return $added;
    }
}
