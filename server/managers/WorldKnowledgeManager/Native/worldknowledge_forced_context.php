<?php

require_once __DIR__ . DIRECTORY_SEPARATOR . 'worldknowledge_topic.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'worldknowledge_runtime.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'WorldKnowledgeTopicRouter.php';

if (!function_exists('synthWorldKnowledgeNormalizeLookupLabel')) {
    function synthWorldKnowledgeNormalizeLookupLabel($value): string
    {
        $value = preg_replace('/([a-z0-9])([A-Z])/u', '$1 $2', trim((string) $value));
        $value = strtolower(str_replace('_', ' ', (string) $value));
        $value = preg_replace('/[^a-z0-9]+/u', ' ', $value);

        return trim((string) preg_replace('/\s+/u', ' ', $value));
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
    /**
     * Exact normalized location label only (no generic suffix stripping).
     *
     * @return list<string>
     */
    function synthWorldKnowledgeLocationNameSignals($location): array
    {
        $normalized = synthWorldKnowledgeNormalizeLookupLabel($location);
        if ($normalized === '') {
            return [];
        }

        return [$normalized];
    }
}

if (!function_exists('synthWorldKnowledgeWorldspaceNames')) {
    /**
     * Catalog spelling candidates for a Fallout 4 worldspace or region name (exact match and
     * leading "The " / Fallout DLC editor-ID spelling only; no generic suffix stripping).
     *
     * @return list<string>
     */
    function synthWorldKnowledgeWorldspaceNames(?string $worldspace): array
    {
        $trimmed = trim((string) $worldspace);
        if ($trimmed === '' || in_array(strtolower($trimmed), ['unknown', 'unknown location', 'none', 'null'], true)) {
            return [];
        }
        $lower = strtolower($trimmed);
        $names = [$trimmed];
        $mapped = [
            'commonwealth' => ['Commonwealth'],
            'the commonwealth' => ['The Commonwealth', 'Commonwealth'],
            'dlc03farharbor' => ['Far Harbor'],
            'farharbor' => ['Far Harbor'],
            'the island' => ['The Island', 'Far Harbor'],
            'dlc04nukaworld' => ['Nuka-World'],
            'nukaworld' => ['Nuka-World'],
        ];
        if (isset($mapped[$lower])) {
            foreach ($mapped[$lower] as $alias) {
                if (!in_array($alias, $names, true)) {
                    $names[] = $alias;
                }
            }
        } elseif (str_starts_with($lower, 'the ') && strlen($trimmed) > 4) {
            $withoutThe = trim(substr($trimmed, 4));
            if ($withoutThe !== '' && !in_array($withoutThe, $names, true)) {
                $names[] = $withoutThe;
            }
        }

        return $names;
    }
}

if (!function_exists('synthWorldKnowledgeForcedRaceNames')) {
    /**
     * Exact catalog topic/alias candidates for a Fallout 4 NPC's own race editor ID.
     *
     * @return list<string>
     */
    function synthWorldKnowledgeForcedRaceNames(?string $race): array
    {
        $raw = trim((string) $race);
        if ($raw === '') {
            return [];
        }
        $key = strtolower(preg_replace('/[^a-z0-9]+/i', '', $raw) ?? '');
        $map = [
            'humanrace' => ['human'],
            'ghoulrace' => ['ghoul', 'feral ghoul'],
            'feralghoulrace' => ['feral ghoul'],
            'feralghoulglowingrace' => ['glowing one', 'feral ghoul'],
            'supermutantrace' => ['super mutant'],
            'supermutantbehemothrace' => ['super mutant'],
            'synthgen1race' => ['synths', 'synth'],
            'synthgen2race' => ['synths', 'synth'],
            'synthrace' => ['synths', 'synth'],
            'handyrace' => ['mister handy'],
            'mrhandyrace' => ['mister handy'],
            'misterhandyrace' => ['mister handy'],
            'gutsyrace' => ['mister gutsy'],
            'mrgutsyrace' => ['mister gutsy'],
            'mistergutsyrace' => ['mister gutsy'],
            'protectronrace' => ['protectron'],
            'assaultronrace' => ['assaultron'],
            'sentrybotrace' => ['sentry bot'],
            'eyebotrace' => ['eyebot'],
            'dogmeatrace' => ['dog'],
            'dograce' => ['dog'],
            'raiderdograce' => ['dog'],
            'fevhoundrace' => ['mutant hound'],
            'mutanthoundrace' => ['mutant hound'],
            'deathclawrace' => ['deathclaw'],
            'brahminrace' => ['brahmin'],
        ];

        return $map[$key] ?? [];
    }
}

if (!function_exists('synthWorldKnowledgeExactTopicFromNames')) {
    /**
     * Resolves the first candidate name that matches exactly one catalog topic (no partial match).
     *
     * @param list<array{topic: string, aliases?: string, retrieval_phrases?: string}> $index
     * @param list<?string> $names
     */
    function synthWorldKnowledgeExactTopicFromNames(array $index, array $names): ?string
    {
        foreach ($names as $name) {
            if (!is_string($name)) {
                continue;
            }
            $trimmed = trim($name);
            if ($trimmed === '') {
                continue;
            }
            $resolved = \Synth\Managers\WorldKnowledgeManager\WorldKnowledgeTopicRouter::resolve($index, $trimmed);
            if ($resolved !== null) {
                return $resolved;
            }
        }

        return null;
    }
}

if (!function_exists('synthWorldKnowledgeForcedTopics')) {
    /**
     * Computes opt-in forced location/worldspace and speaking-NPC race candidates via exact
     * catalog matching only (never strips generic suffixes and never forces nearby actors or factions).
     *
     * @param list<array{topic: string, aliases?: string, retrieval_phrases?: string}> $index
     * @param array{
     *     force_location?: bool,
     *     force_race?: bool,
     *     location_name?: ?string,
     *     worldspace_name?: ?string,
     *     npc_race?: ?string
     * } $options
     * @return list<array{topic: string, source: string}>
     */
    function synthWorldKnowledgeForcedTopics(array $index, array $options): array
    {
        $forced = [];
        $seen = [];
        $push = static function (?string $topic, string $source) use (&$forced, &$seen): void {
            if ($topic !== null && $topic !== '' && !isset($seen[$topic])) {
                $seen[$topic] = true;
                $forced[] = ['topic' => $topic, 'source' => $source];
            }
        };

        if (!empty($options['force_location'])) {
            $location = trim((string) ($options['location_name'] ?? ''));
            if ($location !== '' && !in_array(strtolower($location), ['unknown', 'unknown location', 'none', 'null'], true)) {
                $push(synthWorldKnowledgeExactTopicFromNames($index, [$location]), 'location');
            }
            $worldspaceNames = synthWorldKnowledgeWorldspaceNames($options['worldspace_name'] ?? null);
            if ($worldspaceNames !== []) {
                $push(synthWorldKnowledgeExactTopicFromNames($index, $worldspaceNames), 'worldspace');
            }
        }

        if (!empty($options['force_race'])) {
            $raceNames = synthWorldKnowledgeForcedRaceNames($options['npc_race'] ?? null);
            if ($raceNames !== []) {
                $push(synthWorldKnowledgeExactTopicFromNames($index, $raceNames), 'race');
            }
        }

        return $forced;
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

        $race = trim((string) ($npc['race'] ?? ''));
        $raceSignals = [$race];
        $normalizedRace = synthWorldKnowledgeNormalizeLookupLabel($race);
        foreach ([' race', ' species'] as $suffix) {
            if ($normalizedRace !== '' && str_ends_with($normalizedRace, $suffix)) {
                $raceSignals[] = trim(substr($normalizedRace, 0, -strlen($suffix)));
            }
        }

        $extended = json_decode((string) ($npc['extended_data'] ?? '{}'), true);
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
                if (trim((string) ($faction[$nameKey] ?? '')) !== '') {
                    $factionSignals[] = (string) $faction[$nameKey];
                }
            }
            $formId = trim((string) ($faction['formid'] ?? ''));
            if ($formId !== '') {
                $formIds[] = $formId;
                if (!$explicit && function_exists('lookupDescriptionByFormID')) {
                    $record = lookupDescriptionByFormID($formId);
                    if (is_array($record) && trim((string) ($record['name'] ?? '')) !== '') {
                        $factionSignals[] = (string) $record['name'];
                    }
                }
            }
        }

        if ($db && method_exists($db, 'fetchAll') && method_exists($db, 'escape') && $formIds !== []) {
            $upperFormIds = array_map(
                static fn (string $formId): string => strtoupper($formId),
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
            $known = static fn ($value): string => is_string($value) && !in_array(strtolower(trim($value)),
                ['', 'unknown', 'unknown location', 'none', 'null'], true) ? trim($value) : '';
            $worldspace = $known($world['worldspace'] ?? null);
            $location = $known($world['location'] ?? null);
            if ($location === '') {
                $location = $worldspace;
            }
        } else {
            $payload = function_exists('synthLatestWorldContextPayload')
                ? synthLatestWorldContextPayload()
                : null;
            $location = function_exists('synthWorldContextLocationFromPayload')
                ? synthWorldContextLocationFromPayload($payload)
                : '';
            if ($location === '' && function_exists('DataLastKnownLocationHuman')) {
                $location = trim((string) DataLastKnownLocationHuman(false, false));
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
        $decision = synthWorldKnowledgeClassDecision((string) $classes, $knowledgeTags);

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
            $rendered = synthWorldKnowledgeRenderArticleXml($row, $decision, $source);
            if ($rendered === '') {
                synthWorldKnowledgeMarkTopicInjected($row['topic'] ?? '');
                continue;
            }
            \Synth\Bootstrap::set('WORLDKNOWLEDGE_HINT', \Synth\Bootstrap::config('WORLDKNOWLEDGE_HINT') . ((\Synth\Bootstrap::config('WORLDKNOWLEDGE_HINT') === '' ? '' : "\n")
                . $rendered));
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
    /**
     * Exact-match opt-in forced race context for legacy callers (no faction forcing, no nearby actors).
     */
    function synthWorldKnowledgeInjectForcedActorContext($db): int
    {
        if (intval(\Synth\Bootstrap::config('WORLDKNOWLEDGE_FORCED_REMAINING') ?? PHP_INT_MAX) <= 0) {
            return 0;
        }
        $forceRace = \Synth\Bootstrap::exists('WORLDKNOWLEDGE_FORCE_RACE')
            ? \Synth\Managers\WorldKnowledgeManager\TurnWorldKnowledge::enabled(\Synth\Bootstrap::config('WORLDKNOWLEDGE_FORCE_RACE'))
            : \Synth\Managers\WorldKnowledgeManager\TurnWorldKnowledge::enabled(\Synth\Bootstrap::config('RACE_WORLDKNOWLEDGE') ?? false);
        if (!$forceRace) {
            return 0;
        }
        $npc = \Synth\Bootstrap::config('SYNTH_CORE_CURRENT_NPC_DATA');
        $race = is_array($npc) ? strval($npc['race'] ?? '') : '';
        $raceNames = synthWorldKnowledgeForcedRaceNames($race);
        if ($raceNames === []) {
            return 0;
        }
        $index = synthWorldKnowledgeFetchSearchIndex($db);
        $topic = synthWorldKnowledgeExactTopicFromNames($index, $raceNames);
        if ($topic === null) {
            return 0;
        }
        $rows = synthWorldKnowledgeFetchArticlesByTopics($db, [$topic]);
        if (!isset($rows[$topic])) {
            return 0;
        }

        return synthWorldKnowledgeAppendForcedRows([$rows[$topic]], synthWorldKnowledgeKnowledgeTags(), 'race', 1);
    }
}

if (!function_exists('synthWorldKnowledgeInjectForcedLocationContext')) {
    /**
     * Exact-match opt-in forced location and worldspace context for legacy callers (no generic suffix stripping).
     */
    function synthWorldKnowledgeInjectForcedLocationContext($db): int
    {
        if (intval(\Synth\Bootstrap::config('WORLDKNOWLEDGE_FORCED_REMAINING') ?? PHP_INT_MAX) <= 0) {
            return 0;
        }
        $forceLocation = \Synth\Bootstrap::exists('WORLDKNOWLEDGE_FORCE_LOCATION')
            ? \Synth\Managers\WorldKnowledgeManager\TurnWorldKnowledge::enabled(\Synth\Bootstrap::config('WORLDKNOWLEDGE_FORCE_LOCATION'))
            : \Synth\Managers\WorldKnowledgeManager\TurnWorldKnowledge::enabled(\Synth\Bootstrap::config('LOCATION_WORLDKNOWLEDGE') ?? false);
        if (!$forceLocation) {
            return 0;
        }

        $payload = function_exists('synthLatestWorldContextPayload') ? synthLatestWorldContextPayload() : null;
        $location = function_exists('synthWorldContextLocationFromPayload') ? synthWorldContextLocationFromPayload($payload) : '';
        if ($location === '' && function_exists('DataLastKnownLocationHuman')) {
            $location = trim((string) DataLastKnownLocationHuman(false, false));
        }
        $worldspace = function_exists('synthWorldContextWorldspaceFromPayload') ? synthWorldContextWorldspaceFromPayload($payload) : '';

        $index = synthWorldKnowledgeFetchSearchIndex($db);
        $forced = synthWorldKnowledgeForcedTopics($index, [
            'force_location' => true,
            'force_race' => false,
            'location_name' => $location,
            'worldspace_name' => $worldspace,
        ]);
        if ($forced === []) {
            return 0;
        }
        $rows = synthWorldKnowledgeFetchArticlesByTopics($db, array_column($forced, 'topic'));
        $knowledgeTags = synthWorldKnowledgeKnowledgeTags();
        $added = 0;
        foreach ($forced as $item) {
            if (intval(\Synth\Bootstrap::config('WORLDKNOWLEDGE_FORCED_REMAINING') ?? PHP_INT_MAX) <= 0) {
                break;
            }
            if (isset($rows[$item['topic']])) {
                $added += synthWorldKnowledgeAppendForcedRows([$rows[$item['topic']]], $knowledgeTags, $item['source'], 1);
            }
        }

        return $added;
    }
}
