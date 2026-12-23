<?php

/**
 * Dynamic World Knowledge administration: browse, author, override, toggle, delete/revert,
 * import and export dynamic rules (built on K6's 196 Fallout 4 rules in
 * fallout_quest_stage_rules.json plus DB rows in core_worldknowledge_update_rule), manage
 * manual playthrough facts in core_worldknowledge_update, and transactionally reapply rules
 * against reached playthrough milestones (preserving manual facts and FK rewind cascade).
 */
declare(strict_types=1);

namespace Synth\Managers\WorldKnowledgeManager;

use InvalidArgumentException;
use OutOfBoundsException;
use Synth\Core\DbManager\Dao\WorldknowledgeArticleDao;
use Synth\Core\DbManager\Dao\WorldKnowledgeCustomDao;
use Synth\Core\DbManager\Dao\WorldKnowledgeUpdateDao;
use Synth\Core\DbManager\Dao\WorldKnowledgeUpdateRuleDao;
use Synth\Core\DbManager\Database;
use Synth\Core\Entities\System\WorldKnowledgeSubject;
use Throwable;

require_once __DIR__ . '/Native/worldknowledge_topic.php';

final class DynamicWorldKnowledgeAdmin
{
    public const EXPORT_FORMAT = WorldKnowledgeUpdateRules::FORMAT;
    public const MAX_IMPORT_RULES = 500;
    private const MAX_LIST = 200;

    public const SOURCE_STOCK = 'stock';
    public const SOURCE_PLUGIN = 'plugin';
    public const SOURCE_CUSTOM = 'custom';
    public const SOURCE_MANUAL = 'manual';
    public const SOURCES = [self::SOURCE_STOCK, self::SOURCE_PLUGIN, self::SOURCE_CUSTOM, self::SOURCE_MANUAL];

    /**
     * Form picklists for the Dynamic Rules editor: existing catalog/custom topics, known quests+stages,
     * subject-bound actors, and faction/settlement control targets.
     *
     * @return array{topics: list<string>, quests: list<array<string, mixed>>, actors: list<array<string, mixed>>, owners: list<string>}
     */
    public static function choices(?object $db = null): array
    {
        $topics = self::existingTopics($db);
        $rules = WorldKnowledgeUpdateRules::current($db);

        $quests = [];
        $actors = [];
        foreach ($rules->listing() as $ruleId => $entry) {
            $trigger = is_array($entry['raw']['trigger'] ?? null) ? $entry['raw']['trigger'] : [];
            $plugin = (string) ($trigger['plugin'] ?? '');
            $formId = (string) ($trigger['form_id'] ?? '');
            $editorId = (string) ($trigger['editor_id'] ?? '');
            if ($plugin === '' || $formId === '') {
                continue;
            }
            $key = strtolower($plugin) . ':' . $formId;
            $kind = (string) ($trigger['kind'] ?? '');
            $plain = ($trigger['requires'] ?? []) === []
                && ($trigger['require_not_failed'] ?? false) !== true
                && ($trigger['on_failed'] ?? false) !== true
                && !isset($trigger['log_entry'])
                && ($trigger['alias_match'] ?? []) === [];
            $active = ($entry['status'] ?? '') === WorldKnowledgeUpdateRuleDao::STATUS_ACTIVE;

            if ($kind === WorldKnowledgeUpdateRules::KIND_QUEST_STAGE) {
                $quests[$key] ??= [
                    'plugin' => $plugin,
                    'form_id' => $formId,
                    'editor_id' => $editorId,
                    'stages' => [],
                    'rules' => [],
                ];
                if (is_int($trigger['stage'] ?? null)) {
                    $quests[$key]['stages'][$trigger['stage']] = $trigger['stage'];
                    if ($plain && $active) {
                        $quests[$key]['rules'][(string) $trigger['stage']] ??= (string) $ruleId;
                    }
                }
            } elseif ($kind === WorldKnowledgeUpdateRules::KIND_ACTOR_DEATH) {
                $actors[$key] ??= [
                    'plugin' => $plugin,
                    'form_id' => $formId,
                    'editor_id' => $editorId,
                    'topic' => null,
                    'rule' => null,
                ];
                if ($active) {
                    $actors[$key]['rule'] ??= (string) $ruleId;
                }
            }
        }

        foreach (WorldKnowledgeUpdateRules::allSubjects($db) as $binding) {
            $key = strtolower($binding['plugin']) . ':' . $binding['formid'];
            $actors[$key] ??= [
                'plugin' => $binding['plugin'],
                'form_id' => $binding['formid'],
                'editor_id' => $binding['topic'],
                'topic' => $binding['topic'],
                'rule' => null,
            ];
            $actors[$key]['topic'] = $binding['topic'];
        }

        foreach ($quests as &$quest) {
            $quest['stages'] = array_values($quest['stages']);
            sort($quest['stages']);
            $quest['rules'] = (object) $quest['rules'];
        }
        unset($quest);

        $questList = array_values($quests);
        usort($questList, static fn (array $a, array $b): int => strcasecmp($a['editor_id'], $b['editor_id']));

        $actorList = array_values($actors);
        usort($actorList, static fn (array $a, array $b): int => strcasecmp((string) ($a['topic'] ?? $a['editor_id']), (string) ($b['topic'] ?? $b['editor_id'])));

        return [
            'topics' => $topics,
            'quests' => $questList,
            'actors' => $actorList,
            'owners' => WorldKnowledgeUpdateRules::CONTROL_OWNERS,
        ];
    }

    /**
     * Lists effective dynamic rules (stock K6 + plugin + authored/overridden) with filtering & pagination.
     *
     * @return array<string, mixed>
     */
    public static function listRules(
        ?string $query = null,
        ?string $source = null,
        ?string $state = null,
        int $limit = 50,
        int $offset = 0,
        ?string $playthroughId = null,
        ?object $db = null
    ): array {
        $limit = max(1, min(self::MAX_LIST, $limit));
        $offset = max(0, $offset);

        $rules = WorldKnowledgeUpdateRules::current($db);
        $resolvedPlaythrough = $playthroughId ?? WorldKnowledgeWorldState::activePlaythroughId($db);
        $held = [];
        $failed = [];
        if ($resolvedPlaythrough !== null && $resolvedPlaythrough !== '') {
            [$held, $failed] = WorldKnowledgeWorldState::heldMilestones($resolvedPlaythrough, $db);
        }

        $q = $query !== null ? mb_strtolower(trim($query), 'UTF-8') : '';
        $counts = [
            'total' => 0,
            'stock' => 0,
            'plugin' => 0,
            'custom' => 0,
            'manual' => 0,
            'active' => 0,
            'disabled' => 0,
            'reached' => 0,
        ];

        $allItems = [];
        foreach ($rules->listing() as $ruleId => $entry) {
            $rule = $entry['raw'];
            $displaySource = self::displaySource($entry);
            $trigger = $rule['trigger'];
            $triggerKey = WorldKnowledgeUpdateRules::triggerKey($trigger);
            $reached = WorldKnowledgeUpdateRules::conditionsMet($trigger, $triggerKey, $held, $failed);
            $reachedGamets = $reached ? ($held[$triggerKey] ?? null) : null;

            $item = [
                'rule_id' => (string) $ruleId,
                'source' => $displaySource,
                'internal_source' => $entry['source'],
                'status' => $entry['status'],
                'origin' => $entry['origin'],
                'overridden' => (bool) $entry['overridden'],
                'plugin' => $entry['plugin'],
                'reached' => $reached,
                'reached_gamets' => $reachedGamets,
                'rule' => $rule,
            ];

            $counts['total']++;
            $counts[$displaySource]++;
            if ($entry['status'] === WorldKnowledgeUpdateRuleDao::STATUS_ACTIVE) {
                $counts['active']++;
            } else {
                $counts['disabled']++;
            }
            if ($reached) {
                $counts['reached']++;
            }

            if ($source !== null && $source !== '' && $displaySource !== $source) {
                continue;
            }
            if ($state !== null && $state !== '' && !self::matchesState($item, $state)) {
                continue;
            }
            if ($q !== '' && !self::matchesQuery($item, $q)) {
                continue;
            }

            $allItems[] = $item;
        }

        $totalMatched = count($allItems);
        $paged = array_slice($allItems, $offset, $limit);

        return [
            'playthrough_id' => $resolvedPlaythrough,
            'rules_version' => $rules->version,
            'rules_sha256' => $rules->sha256,
            'counts' => $counts,
            'total' => $totalMatched,
            'limit' => $limit,
            'offset' => $offset,
            'items' => $paged,
        ];
    }

    /**
     * Fetches a single effective rule with stock/authored metadata, or null if unknown.
     *
     * @return array<string, mixed>|null
     */
    public static function getRule(string $ruleId, ?object $db = null): ?array
    {
        $rules = WorldKnowledgeUpdateRules::current($db);
        $listing = $rules->listing();
        if (!isset($listing[$ruleId])) {
            return null;
        }
        $entry = $listing[$ruleId];

        return [
            'rule_id' => $ruleId,
            'source' => self::displaySource($entry),
            'internal_source' => $entry['source'],
            'status' => $entry['status'],
            'origin' => $entry['origin'],
            'overridden' => (bool) $entry['overridden'],
            'plugin' => $entry['plugin'],
            'rule' => $entry['raw'],
            'bundled_rule' => $rules->bundledRule($ruleId),
        ];
    }

    /**
     * Validates and saves an authored rule (new or overriding a stock/plugin rule), then reapplies.
     *
     * @return array{rule_id: string, source: string, status: string, overridden: bool, appends_added: int}
     */
    public static function saveRule(mixed $raw, ?string $playthroughId = null, ?object $db = null): array
    {
        $rules = WorldKnowledgeUpdateRules::current($db);
        $checked = self::checkAgainst($raw, $rules, $db);
        $ruleId = (string) $checked['id'];

        WorldKnowledgeUpdateRuleDao::current($db)->saveAll(
            [$checked],
            [$ruleId => WorldKnowledgeUpdateRuleDao::STATUS_ACTIVE],
            WorldKnowledgeUpdateRuleDao::ORIGIN_MANUAL
        );

        $reapplied = self::reapply($playthroughId, $db);
        $overridden = $rules->bundledRule($ruleId) !== null || $rules->pluginRule($ruleId) !== null;

        return [
            'rule_id' => $ruleId,
            'source' => self::SOURCE_MANUAL,
            'status' => WorldKnowledgeUpdateRuleDao::STATUS_ACTIVE,
            'overridden' => $overridden,
            'appends_added' => $reapplied['added'],
        ];
    }

    /**
     * Enables or disables any stock, plugin, or authored rule without mutating shipped JSON, then reapplies.
     *
     * @return array{rule_id: string, status: string, appends_added: int, appends_removed: int}
     */
    public static function toggleRule(string $ruleId, bool $active, ?string $playthroughId = null, ?object $db = null): array
    {
        $rules = WorldKnowledgeUpdateRules::current($db);
        $listing = $rules->listing();
        if (!isset($listing[$ruleId])) {
            throw new OutOfBoundsException("Unknown rule {$ruleId}.");
        }
        $bundled = $rules->bundledRule($ruleId) ?? ($rules->pluginRule($ruleId)['rule'] ?? null);
        $status = $active ? WorldKnowledgeUpdateRuleDao::STATUS_ACTIVE : WorldKnowledgeUpdateRuleDao::STATUS_DISABLED;

        if ($active) {
            $trigger = $listing[$ruleId]['raw']['trigger'];
            $other = $rules->sameTrigger($trigger, $ruleId);
            if ($other !== null) {
                throw new InvalidArgumentException("This trigger is already used by the active rule {$other}; turn it off first.");
            }
        }

        WorldKnowledgeUpdateRuleDao::current($db)->setStatus($ruleId, $status, $bundled);
        $reapplied = self::reapply($playthroughId, $db);

        return [
            'rule_id' => $ruleId,
            'status' => $status,
            'appends_added' => $reapplied['added'],
            'appends_removed' => $reapplied['removed'],
        ];
    }

    /** Compatibility alias. */
    public static function setRuleStatus(string $ruleId, bool $active, ?string $playthroughId = null, ?object $db = null): array
    {
        return self::toggleRule($ruleId, $active, $playthroughId, $db);
    }

    /**
     * Deletes an authored rule or reverts a stock/plugin override back to its shipped definition, then reapplies.
     *
     * @return array{rule_id: string, reverted: bool, deleted: bool, appends_added: int, appends_removed: int}
     */
    public static function deleteRule(string $ruleId, ?string $playthroughId = null, ?object $db = null): array
    {
        $rules = WorldKnowledgeUpdateRules::current($db);
        $dao = WorldKnowledgeUpdateRuleDao::current($db);
        if (!$dao->delete($ruleId)) {
            throw new OutOfBoundsException("No authored rule or override exists for {$ruleId}.");
        }
        $hasStock = $rules->bundledRule($ruleId) !== null || $rules->pluginRule($ruleId) !== null;
        $reapplied = self::reapply($playthroughId, $db);

        return [
            'rule_id' => $ruleId,
            'reverted' => $hasStock,
            'deleted' => !$hasStock,
            'appends_added' => $reapplied['added'],
            'appends_removed' => $reapplied['removed'],
        ];
    }

    /** Compatibility alias. */
    public static function revertRule(string $ruleId, ?string $playthroughId = null, ?object $db = null): array
    {
        return self::deleteRule($ruleId, $playthroughId, $db);
    }

    /**
     * Exports every authored / overridden rule in core_worldknowledge_update_rule as a native JSON document.
     *
     * @return array<string, mixed>
     */
    public static function exportRules(?object $db = null): array
    {
        $stored = WorldKnowledgeUpdateRuleDao::current($db)->all();
        $rows = [];
        foreach ($stored as $ruleId => $row) {
            $rows[] = [
                'rule_id' => $ruleId,
                'status' => $row['status'],
                'origin' => $row['origin'],
                'rule' => $row['rule'],
            ];
        }

        return [
            'format' => self::EXPORT_FORMAT,
            'format_version' => WorldKnowledgeUpdateRules::FORMAT_VERSION,
            'exported_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'count' => count($rows),
            'rules' => $rows,
        ];
    }

    /** Compatibility alias. */
    public static function export(?object $db = null): array
    {
        return self::exportRules($db);
    }

    /**
     * Previews or commits an uploaded dynamic rules JSON document (all-or-nothing validation).
     * Preserves origin='manual' rules unless $replaceManual is true.
     *
     * @return array<string, mixed>
     */
    public static function importRules(
        mixed $document,
        bool $preview = true,
        bool $replaceManual = false,
        ?string $playthroughId = null,
        ?object $db = null
    ): array {
        $entries = self::parseImportEntries($document);
        $existingStored = WorldKnowledgeUpdateRuleDao::current($db)->all();
        $stock = WorldKnowledgeUpdateRules::load();
        $existingTopics = array_fill_keys(self::existingTopics($db), true);

        $seenIds = [];
        $validatedRules = [];
        $statuses = [];
        $summary = [
            'total' => count($entries),
            'new' => 0,
            'override_stock' => 0,
            'update_existing' => 0,
            'skipped_manual' => 0,
            'disabled' => 0,
        ];
        $toWrite = [];
        $toStatuses = [];
        $plan = [];

        foreach ($entries as $entry) {
            $checked = WorldKnowledgeUpdateRules::check($entry['rule']);
            $id = (string) $checked['id'];
            if (isset($seenIds[$id])) {
                throw new InvalidArgumentException("Duplicate rule id {$id} in import document.");
            }
            $seenIds[$id] = true;

            foreach ($checked['appends'] as $append) {
                if (!isset($existingTopics[$append['topic']])) {
                    throw new InvalidArgumentException("The topic {$append['topic']} has no article. Dynamic facts only extend existing articles.");
                }
            }

            $status = $entry['status'];
            $validatedRules[$id] = $checked;
            $statuses[$id] = $status;

            $prior = $existingStored[$id] ?? null;
            if ($prior !== null && $prior['origin'] === WorldKnowledgeUpdateRuleDao::ORIGIN_MANUAL && !$replaceManual) {
                $summary['skipped_manual']++;
                $plan[] = ['rule_id' => $id, 'action' => 'skip_manual', 'status' => $prior['status']];
                continue;
            }

            if ($status === WorldKnowledgeUpdateRuleDao::STATUS_DISABLED) {
                $summary['disabled']++;
            }
            if ($prior !== null) {
                $summary['update_existing']++;
                $action = 'update';
            } elseif ($stock->bundledRule($id) !== null) {
                $summary['override_stock']++;
                $action = 'override_stock';
            } else {
                $summary['new']++;
                $action = 'add';
            }

            $toWrite[] = $checked;
            $toStatuses[$id] = $status;
            $plan[] = ['rule_id' => $id, 'action' => $action, 'status' => $status];
        }

        // Validate no plain-trigger collision across the resulting effective ruleset.
        $simulatedAuthored = $existingStored;
        foreach ($toWrite as $rule) {
            $id = (string) $rule['id'];
            $simulatedAuthored[$id] = [
                'rule' => $rule,
                'status' => $toStatuses[$id],
                'origin' => WorldKnowledgeUpdateRuleDao::ORIGIN_IMPORT,
            ];
        }
        $simulated = WorldKnowledgeUpdateRules::effective($simulatedAuthored);
        foreach ($toWrite as $rule) {
            $id = (string) $rule['id'];
            if ($toStatuses[$id] !== WorldKnowledgeUpdateRuleDao::STATUS_ACTIVE) {
                continue;
            }
            $other = $simulated->sameTrigger($rule['trigger'], $id);
            if ($other !== null) {
                throw new InvalidArgumentException("Rule {$id} collides with active rule {$other} on the same trigger.");
            }
        }

        $appendsAdded = 0;
        $appendsRemoved = 0;
        if (!$preview && $toWrite !== []) {
            WorldKnowledgeUpdateRuleDao::current($db)->saveAll($toWrite, $toStatuses, WorldKnowledgeUpdateRuleDao::ORIGIN_IMPORT);
            $reapplied = self::reapply($playthroughId, $db);
            $appendsAdded = $reapplied['added'];
            $appendsRemoved = $reapplied['removed'];
        }

        return [
            'preview' => $preview,
            'imported' => !$preview ? count($toWrite) : 0,
            'would_import' => count($toWrite),
            'summary' => $summary,
            'plan' => $plan,
            'appends_added' => $appendsAdded,
            'appends_removed' => $appendsRemoved,
        ];
    }

    /** Compatibility alias. */
    public static function import(
        mixed $document,
        bool $preview = true,
        bool $replaceManual = false,
        ?string $playthroughId = null,
        ?object $db = null
    ): array {
        return self::importRules($document, $preview, $replaceManual, $playthroughId, $db);
    }

    /**
     * Lists playthrough updates from core_worldknowledge_update with filtering and total count.
     *
     * @return array{playthrough_id: ?string, total: int, limit: int, offset: int, items: list<array<string, mixed>>}
     */
    public static function listUpdates(
        ?string $playthroughId = null,
        ?string $topic = null,
        ?string $status = null,
        ?string $source = null,
        ?string $kind = null,
        ?string $query = null,
        int $limit = 50,
        int $offset = 0,
        ?object $db = null
    ): array {
        $limit = max(1, min(self::MAX_LIST, $limit));
        $offset = max(0, $offset);
        $resolved = $playthroughId ?? WorldKnowledgeWorldState::activePlaythroughId($db);
        if ($resolved === null || $resolved === '') {
            return ['playthrough_id' => null, 'total' => 0, 'limit' => $limit, 'offset' => $offset, 'items' => []];
        }

        $conn = \Synth\Managers\WorldKnowledgeManager\WorldKnowledgeUpdateRules::connection($db);
        $where = ['playthrough_id = :playthrough'];
        $params = ['playthrough' => $resolved];

        if ($topic !== null && trim($topic) !== '') {
            $where[] = 'topic = :topic';
            $params['topic'] = \synthWorldKnowledgeNormalizeCanonicalTopic($topic);
        }
        if ($status !== null && trim($status) !== '') {
            $where[] = 'status = :status';
            $params['status'] = trim($status);
        }
        if ($source !== null && trim($source) !== '') {
            $src = trim($source);
            if ($src === 'quest') {
                $where[] = "source IN ('rule', 'manual', 'model') AND gameplay_kind IS NULL";
            } elseif ($src === 'gameplay') {
                $where[] = "(source = 'gameplay' OR gameplay_kind IS NOT NULL)";
            } else {
                $where[] = 'source = :source';
                $params['source'] = $src;
            }
        }
        if ($kind !== null && trim($kind) !== '') {
            $k = trim($kind);
            if ($k === WorldKnowledgeUpdateDao::KIND_LEARNED) {
                $where[] = "gameplay_kind IN ('knows', 'fact')";
            } else {
                $where[] = 'gameplay_kind = :kind';
                $params['kind'] = $k;
            }
        }
        if ($query !== null && trim($query) !== '') {
            $where[] = "(topic ILIKE :q OR COALESCE(basic_text, '') ILIKE :q OR COALESCE(advanced_text, '') ILIKE :q OR COALESCE(rule_id, '') ILIKE :q)";
            $params['q'] = '%' . trim($query) . '%';
        }

        $whereSql = implode(' AND ', $where);
        $total = (int) $conn->fetchOne(
            "SELECT COUNT(*) FROM public.core_worldknowledge_update WHERE {$whereSql}",
            $params
        );
        $rows = $conn->fetchAllAssociative(
            "SELECT update_id, playthrough_id, milestone_id, gamets, gametm, topic, basic_text, basic_tags,
                    advanced_text, advanced_tags, source, rule_id, append_index, status, provenance,
                    gameplay_kind, audience_tags, parent_update_id, source_event_id, expires_gamets, created_at
             FROM public.core_worldknowledge_update
             WHERE {$whereSql}
             ORDER BY gamets DESC, update_id DESC
             LIMIT {$limit} OFFSET {$offset}",
            $params
        );

        $items = array_map(static function (array $row): array {
            $prov = is_string($row['provenance'] ?? null) ? json_decode($row['provenance'], true) : ($row['provenance'] ?? []);

            return [
                'update_id' => (int) $row['update_id'],
                'playthrough_id' => (string) $row['playthrough_id'],
                'milestone_id' => $row['milestone_id'] === null ? null : (int) $row['milestone_id'],
                'gamets' => (int) $row['gamets'],
                'gametm' => (int) $row['gametm'],
                'topic' => (string) $row['topic'],
                'basic_text' => $row['basic_text'] === null ? null : (string) $row['basic_text'],
                'basic_tags' => $row['basic_tags'] === null ? null : (string) $row['basic_tags'],
                'advanced_text' => $row['advanced_text'] === null ? null : (string) $row['advanced_text'],
                'advanced_tags' => $row['advanced_tags'] === null ? null : (string) $row['advanced_tags'],
                'source' => (string) $row['source'],
                'rule_id' => $row['rule_id'] === null ? null : (string) $row['rule_id'],
                'append_index' => (int) $row['append_index'],
                'status' => (string) $row['status'],
                'provenance' => is_array($prov) ? $prov : [],
                'gameplay_kind' => $row['gameplay_kind'] === null ? null : (string) $row['gameplay_kind'],
                'audience_tags' => $row['audience_tags'] === null ? null : (string) $row['audience_tags'],
                'parent_update_id' => $row['parent_update_id'] === null ? null : (int) $row['parent_update_id'],
                'source_event_id' => $row['source_event_id'] === null ? null : (int) $row['source_event_id'],
                'expires_gamets' => $row['expires_gamets'] === null ? null : (int) $row['expires_gamets'],
                'created_at' => (string) $row['created_at'],
            ];
        }, $rows);

        return [
            'playthrough_id' => $resolved,
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset,
            'items' => $items,
        ];
    }

    /**
     * Lists the quest milestones a playthrough reached (core_quest_milestone), newest first, each with the number of
     * World Knowledge appends it caused. The active playthrough is used when none is named. has_more says whether an
     * older page exists.
     *
     * @return array{playthrough_id: ?string, limit: int, offset: int, has_more: bool, items: list<array<string, mixed>>}
     */
    public static function listMilestones(?string $playthroughId = null, int $limit = 50, int $offset = 0, ?object $db = null): array
    {
        $resolved = $playthroughId ?? WorldKnowledgeWorldState::activePlaythroughId($db);
        if ($resolved === null || $resolved === '') {
            return ['playthrough_id' => null, 'limit' => $limit, 'offset' => $offset, 'has_more' => false, 'items' => []];
        }
        $rows = \Synth\Managers\WorldKnowledgeManager\WorldKnowledgeUpdateRules::connection($db)->fetchAllAssociative(
            'SELECT m.id, m.quest_plugin, m.quest_form_id, m.quest_name, m.kind, m.stage, m.failed, m.source, m.gamets,
                    (SELECT COUNT(*) FROM public.core_worldknowledge_update u WHERE u.milestone_id = m.id) AS appends
             FROM public.core_quest_milestone m
             WHERE m.playthrough_id = :playthrough
             ORDER BY m.gamets DESC, m.id DESC
             LIMIT ' . ($limit + 1) . ' OFFSET ' . $offset,
            ['playthrough' => $resolved]
        );
        $more = count($rows) > $limit;
        $items = array_map(static fn (array $row): array => [
            'milestone_id' => (int) $row['id'],
            'plugin' => (string) $row['quest_plugin'],
            'form_id' => (string) $row['quest_form_id'],
            'quest_name' => $row['quest_name'] === null ? null : (string) $row['quest_name'],
            'kind' => (string) $row['kind'],
            'stage' => $row['stage'] === null ? null : (int) $row['stage'],
            'failed' => (bool) $row['failed'],
            'source' => (string) $row['source'],
            'gamets' => (int) $row['gamets'],
            'appends' => (int) $row['appends'],
        ], array_slice($rows, 0, $limit));

        return ['playthrough_id' => $resolved, 'limit' => $limit, 'offset' => $offset, 'has_more' => $more, 'items' => $items];
    }

    /**
     * Adds one manual playthrough fact onto an existing article topic in core_worldknowledge_update.
     *
     * @return array{update_id: int, playthrough_id: string, topic: string, source: string, status: string}
     */
    public static function addManualFact(mixed $input, ?string $playthroughId = null, ?object $db = null): array
    {
        if (!is_array($input)) {
            throw new InvalidArgumentException('Send a JSON object with topic and text or tags.');
        }
        $allowed = ['topic', 'basic_text', 'basic_tags', 'advanced_text', 'advanced_tags', 'gamets', 'playthrough_id'];
        $extra = array_diff(array_keys($input), $allowed);
        if ($extra !== []) {
            throw new InvalidArgumentException('Unknown manual fact field(s): ' . implode(', ', $extra) . '.');
        }
        $rawTopic = $input['topic'] ?? null;
        if (!is_string($rawTopic) || trim($rawTopic) === '') {
            throw new InvalidArgumentException('topic is required.');
        }
        $topic = WorldKnowledgeValues::validateTopic($rawTopic);
        self::requireTopicsExist([$topic], $db);

        $validated = self::validateManualFields($input);
        $resolved = $playthroughId ?? (is_string($input['playthrough_id'] ?? null) && $input['playthrough_id'] !== ''
            ? $input['playthrough_id'] : WorldKnowledgeWorldState::activePlaythroughId($db));
        if ($resolved === null || $resolved === '') {
            throw new OutOfBoundsException('No playthrough is active. Load a save in the game first.');
        }

        $gamets = isset($input['gamets']) && is_int($input['gamets']) && $input['gamets'] >= 0
            ? $input['gamets']
            : self::latestPlaythroughGamets($resolved, $db);

        $updateId = WorldKnowledgeUpdateDao::current($db)->addManual($resolved, [
            'topic' => $topic,
            'basic_text' => $validated['basic_text'],
            'basic_tags' => $validated['basic_tags'],
            'advanced_text' => $validated['advanced_text'],
            'advanced_tags' => $validated['advanced_tags'],
            'gamets' => $gamets,
        ]);

        return [
            'update_id' => $updateId,
            'playthrough_id' => $resolved,
            'topic' => $topic,
            'source' => 'manual',
            'status' => WorldKnowledgeUpdateDao::STATUS_ACTIVE,
        ];
    }

    /** Compatibility alias. */
    public static function addManual(mixed $input, ?string $playthroughId = null, ?object $db = null): array
    {
        return self::addManualFact($input, $playthroughId, $db);
    }

    /**
     * Edits an existing manual playthrough fact (`source = 'manual'`). Refuses non-manual rows.
     *
     * @return array<string, mixed>
     */
    public static function editManualFact(int $updateId, mixed $input, ?string $playthroughId = null, ?object $db = null): array
    {
        if (!is_array($input)) {
            throw new InvalidArgumentException('Send a JSON object with fields to update.');
        }
        $allowed = ['basic_text', 'basic_tags', 'advanced_text', 'advanced_tags', 'status', 'playthrough_id'];
        $extra = array_diff(array_keys($input), $allowed);
        if ($extra !== []) {
            throw new InvalidArgumentException('Unknown manual fact edit field(s): ' . implode(', ', $extra) . '.');
        }

        $conn = \Synth\Managers\WorldKnowledgeManager\WorldKnowledgeUpdateRules::connection($db);
        $existing = $conn->fetchAssociative(
            'SELECT update_id, playthrough_id, topic, basic_text, basic_tags, advanced_text, advanced_tags, source, status
             FROM public.core_worldknowledge_update WHERE update_id = :id',
            ['id' => $updateId]
        );
        if ($existing === false) {
            throw new OutOfBoundsException("Update {$updateId} not found.");
        }
        $resolved = $playthroughId ?? (is_string($input['playthrough_id'] ?? null) && $input['playthrough_id'] !== ''
            ? $input['playthrough_id'] : (string) $existing['playthrough_id']);
        if ((string) $existing['playthrough_id'] !== $resolved) {
            throw new OutOfBoundsException("Update {$updateId} does not belong to playthrough {$resolved}.");
        }
        if ((string) $existing['source'] !== 'manual') {
            throw new InvalidArgumentException('Only manual playthrough facts can be edited directly.');
        }

        $merged = [
            'basic_text' => array_key_exists('basic_text', $input) ? $input['basic_text'] : $existing['basic_text'],
            'basic_tags' => array_key_exists('basic_tags', $input) ? $input['basic_tags'] : $existing['basic_tags'],
            'advanced_text' => array_key_exists('advanced_text', $input) ? $input['advanced_text'] : $existing['advanced_text'],
            'advanced_tags' => array_key_exists('advanced_tags', $input) ? $input['advanced_tags'] : $existing['advanced_tags'],
        ];
        $validated = self::validateManualFields($merged);

        $status = (string) $existing['status'];
        if (array_key_exists('status', $input)) {
            if (!is_string($input['status']) || !in_array($input['status'], [WorldKnowledgeUpdateDao::STATUS_ACTIVE, WorldKnowledgeUpdateDao::STATUS_SUPPRESSED], true)) {
                throw new InvalidArgumentException('status must be active or suppressed.');
            }
            $status = $input['status'];
        }

        $conn->executeStatement(
            'UPDATE public.core_worldknowledge_update
             SET basic_text = :bt, basic_tags = :btags, advanced_text = :at, advanced_tags = :atags, status = :status
             WHERE update_id = :id AND playthrough_id = :playthrough',
            [
                'bt' => $validated['basic_text'],
                'btags' => $validated['basic_tags'],
                'at' => $validated['advanced_text'],
                'atags' => $validated['advanced_tags'],
                'status' => $status,
                'id' => $updateId,
                'playthrough' => $resolved,
            ]
        );

        return [
            'update_id' => $updateId,
            'playthrough_id' => $resolved,
            'topic' => (string) $existing['topic'],
            'basic_text' => $validated['basic_text'],
            'basic_tags' => $validated['basic_tags'],
            'advanced_text' => $validated['advanced_text'],
            'advanced_tags' => $validated['advanced_tags'],
            'status' => $status,
        ];
    }

    /**
     * Deletes a manual playthrough fact (`source = 'manual'`). Non-manual updates must be suppressed instead.
     *
     * @return array{update_id: int, deleted: bool}
     */
    public static function deleteUpdate(int $updateId, ?string $playthroughId = null, ?object $db = null): array
    {
        $conn = \Synth\Managers\WorldKnowledgeManager\WorldKnowledgeUpdateRules::connection($db);
        $existing = $conn->fetchAssociative(
            'SELECT update_id, playthrough_id, source FROM public.core_worldknowledge_update WHERE update_id = :id',
            ['id' => $updateId]
        );
        if ($existing === false) {
            throw new OutOfBoundsException("Update {$updateId} not found.");
        }
        if ($playthroughId !== null && $playthroughId !== '' && (string) $existing['playthrough_id'] !== $playthroughId) {
            throw new OutOfBoundsException("Update {$updateId} does not belong to playthrough {$playthroughId}.");
        }
        if ((string) $existing['source'] !== 'manual') {
            throw new InvalidArgumentException('Only manual playthrough facts can be deleted; suppress rule or gameplay updates instead.');
        }

        $deleted = $conn->executeStatement(
            'DELETE FROM public.core_worldknowledge_update WHERE update_id = :id AND source = \'manual\'',
            ['id' => $updateId]
        ) > 0;

        return ['update_id' => $updateId, 'deleted' => $deleted];
    }

    /**
     * Suppresses or restores any update row in core_worldknowledge_update.
     *
     * @return array{update_id: int, status: string, changed: bool}
     */
    public static function setUpdateStatus(int $updateId, bool $active, ?string $playthroughId = null, ?object $db = null): array
    {
        $conn = \Synth\Managers\WorldKnowledgeManager\WorldKnowledgeUpdateRules::connection($db);
        $resolved = $playthroughId;
        if ($resolved === null || $resolved === '') {
            $owner = $conn->fetchOne(
                'SELECT playthrough_id FROM public.core_worldknowledge_update WHERE update_id = :id',
                ['id' => $updateId]
            );
            $resolved = is_string($owner) ? $owner : '';
        }
        if ($resolved === '') {
            throw new OutOfBoundsException("Update {$updateId} not found.");
        }
        $status = $active ? WorldKnowledgeUpdateDao::STATUS_ACTIVE : WorldKnowledgeUpdateDao::STATUS_SUPPRESSED;
        $changed = WorldKnowledgeUpdateDao::current($db)->setStatus($resolved, $updateId, $status);

        return ['update_id' => $updateId, 'status' => $status, 'changed' => $changed];
    }

    /**
     * Transactionally evaluates reached playthrough milestones (core_quest_milestone + observed subject deaths)
     * through WorldKnowledgeUpdateRules into core_worldknowledge_update (`source = 'rule'`), linking each
     * quest-stage update via `milestone_id` FK (`ON DELETE CASCADE` on save rewind) while preserving all
     * manual (`source = 'manual'`) and gameplay (`source = 'gameplay'`) rows untouched!
     *
     * @return array{playthrough_id: ?string, added: int, updated: int, removed: int, total_rule_updates: int, rules_version: string}
     */
    public static function reapply(?string $playthroughId = null, ?object $db = null): array
    {
        $rules = WorldKnowledgeUpdateRules::current($db);
        $resolved = $playthroughId ?? WorldKnowledgeWorldState::activePlaythroughId($db);
        if ($resolved === null || $resolved === '') {
            return [
                'playthrough_id' => null,
                'added' => 0,
                'updated' => 0,
                'removed' => 0,
                'total_rule_updates' => 0,
                'rules_version' => $rules->version,
            ];
        }

        $conn = \Synth\Managers\WorldKnowledgeManager\WorldKnowledgeUpdateRules::connection($db);
        $run = static function () use ($conn, $resolved, $rules, $db): array {
            $milestoneRows = $conn->fetchAllAssociative(
                "SELECT id, quest_plugin, quest_form_id, quest_name, kind, stage, failed, source, gamets
                 FROM public.core_quest_milestone
                 WHERE playthrough_id = :playthrough
                 ORDER BY gamets ASC, id ASC LIMIT 8192",
                ['playthrough' => $resolved]
            );

            $held = [];
            $failedKeys = [];
            $milestonesByKey = [];
            foreach ($milestoneRows as $row) {
                $gamets = (int) $row['gamets'];
                $kind = (string) $row['kind'];
                $stage = (int) $row['stage'];
                $questName = (string) ($row['quest_name'] ?? '');
                if ($kind === 'stopped' && $stage === 0 && str_starts_with($questName, 'actor_death:')) {
                    $key = WorldKnowledgeUpdateRules::actorDeathKey(
                        (string) $row['quest_plugin'],
                        (string) $row['quest_form_id']
                    );
                    if (!isset($held[$key])) {
                        $held[$key] = $gamets;
                        $milestonesByKey[$key] = [
                            'id' => (int) $row['id'],
                            'gamets' => $gamets,
                            'kind' => 'actor_death',
                        ];
                    }
                    continue;
                }
                $key = WorldKnowledgeUpdateRules::questStageKey(
                    (string) $row['quest_plugin'],
                    (string) $row['quest_form_id'],
                    $stage
                );
                if (!isset($held[$key])) {
                    $held[$key] = $gamets;
                    $milestonesByKey[$key] = [
                        'id' => (int) $row['id'],
                        'gamets' => $gamets,
                        'kind' => $kind,
                    ];
                }
                if ((bool) $row['failed']) {
                    $failedKeys[$key] = true;
                }
            }

            // Include observed subject deaths for actor_death rules, backed by real core_quest_milestone rows
            // so source = 'rule' rows always carry a non-null milestone_id with ON DELETE CASCADE on save rewind.
            $subjectsByTopic = [];
            foreach (WorldKnowledgeUpdateRules::allSubjects($db) as $binding) {
                $subjectsByTopic[$binding['topic']][] = $binding;
            }
            $deathRows = $conn->fetchAllAssociative(
                "SELECT topic, gamets FROM public.core_worldknowledge_update
                 WHERE playthrough_id = :playthrough AND status = 'active'
                   AND provenance ->> 'rule' IN ('death', 'murder')
                   AND COALESCE(provenance ->> 'shadow', 'false') <> 'true'
                   AND COALESCE(provenance ->> 'death_role', 'victim') = 'victim'
                 ORDER BY gamets ASC, update_id ASC LIMIT 2048",
                ['playthrough' => $resolved]
            );
            foreach ($deathRows as $row) {
                $topic = (string) $row['topic'];
                $gamets = (int) $row['gamets'];
                foreach ($subjectsByTopic[$topic] ?? [] as $binding) {
                    $key = WorldKnowledgeUpdateRules::actorDeathKey($binding['plugin'], $binding['formid']);
                    if (!isset($held[$key])) {
                        $milestoneId = self::ensureActorDeathMilestone(
                            $conn,
                            $resolved,
                            $binding['plugin'],
                            $binding['formid'],
                            $topic,
                            $gamets
                        );
                        $held[$key] = $gamets;
                        $milestonesByKey[$key] = ['id' => $milestoneId, 'gamets' => $gamets, 'kind' => 'actor_death'];
                    }
                }
            }

            $allKeys = array_keys($held);
            $matches = $rules->matches($allKeys, $held, $failedKeys);

            // Fetch existing rule-driven updates so we can diff cleanly (add new, update changed, remove obsolete).
            $existingRows = $conn->fetchAllAssociative(
                "SELECT update_id, milestone_id, rule_id, append_index, topic, basic_text, basic_tags, advanced_text, advanced_tags, status
                 FROM public.core_worldknowledge_update
                 WHERE playthrough_id = :playthrough AND source = 'rule'",
                ['playthrough' => $resolved]
            );
            $existingByKey = [];
            foreach ($existingRows as $row) {
                $composite = ($row['milestone_id'] === null ? 'null' : (string) $row['milestone_id'])
                    . '|' . (string) $row['rule_id']
                    . '|' . (int) $row['append_index'];
                $existingByKey[$composite] = $row;
            }

            $desiredKeys = [];
            $added = 0;
            $updated = 0;

            foreach ($matches as $match) {
                $ms = $milestonesByKey[$match['trigger_key']] ?? null;
                if ($ms === null) {
                    continue;
                }
                $milestoneId = $ms['id'];
                if (!is_int($milestoneId) || $milestoneId <= 0) {
                    continue;
                }
                $gamets = $ms['gamets'];
                $ruleId = $match['rule_id'];
                $appendIndex = $match['append_index'];
                $append = $match['append'];

                $composite = ($milestoneId === null ? 'null' : (string) $milestoneId) . '|' . $ruleId . '|' . $appendIndex;
                $desiredKeys[$composite] = true;

                $provenance = json_encode([
                    'rules_version' => $rules->version,
                    'trigger_key' => $match['trigger_key'],
                ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

                if (isset($existingByKey[$composite])) {
                    $prev = $existingByKey[$composite];
                    $changed = (string) $prev['topic'] !== (string) $append['topic']
                        || $prev['basic_text'] !== $append['basic_text']
                        || $prev['basic_tags'] !== $append['basic_tags']
                        || $prev['advanced_text'] !== $append['advanced_text']
                        || $prev['advanced_tags'] !== $append['advanced_tags'];
                    if ($changed) {
                        $conn->executeStatement(
                            'UPDATE public.core_worldknowledge_update
                             SET topic = :topic, basic_text = :bt, basic_tags = :btags,
                                 advanced_text = :at, advanced_tags = :atags, provenance = CAST(:prov AS jsonb)
                             WHERE update_id = :id',
                            [
                                'topic' => $append['topic'],
                                'bt' => $append['basic_text'],
                                'btags' => $append['basic_tags'],
                                'at' => $append['advanced_text'],
                                'atags' => $append['advanced_tags'],
                                'prov' => $provenance,
                                'id' => (int) $prev['update_id'],
                            ]
                        );
                        $updated++;
                    }
                    continue;
                }

                $conn->executeStatement(
                    "INSERT INTO public.core_worldknowledge_update
                        (playthrough_id, milestone_id, gamets, gametm, topic, basic_text, basic_tags,
                         advanced_text, advanced_tags, source, rule_id, append_index, status, provenance)
                     VALUES (:playthrough, :milestoneId, :gamets, 0, :topic, :bt, :btags,
                             :at, :atags, 'rule', :ruleId, :appendIndex, 'active', CAST(:prov AS jsonb))",
                    [
                        'playthrough' => $resolved,
                        'milestoneId' => $milestoneId,
                        'gamets' => $gamets,
                        'topic' => $append['topic'],
                        'bt' => $append['basic_text'],
                        'btags' => $append['basic_tags'],
                        'at' => $append['advanced_text'],
                        'atags' => $append['advanced_tags'],
                        'ruleId' => $ruleId,
                        'appendIndex' => $appendIndex,
                        'prov' => $provenance,
                    ]
                );
                $added++;
            }

            // Delete obsolete rule-generated rows (e.g. rule was disabled or deleted), never manual/gameplay rows.
            $removed = 0;
            foreach ($existingByKey as $composite => $prev) {
                if (!isset($desiredKeys[$composite])) {
                    $removed += $conn->executeStatement(
                        "DELETE FROM public.core_worldknowledge_update WHERE update_id = :id AND source = 'rule'",
                        ['id' => (int) $prev['update_id']]
                    );
                }
            }

            $totalRuleUpdates = (int) $conn->fetchOne(
                "SELECT COUNT(*) FROM public.core_worldknowledge_update WHERE playthrough_id = :playthrough AND source = 'rule'",
                ['playthrough' => $resolved]
            );

            return [
                'playthrough_id' => $resolved,
                'added' => $added,
                'updated' => $updated,
                'removed' => $removed,
                'total_rule_updates' => $totalRuleUpdates,
                'rules_version' => $rules->version,
            ];
        };

        $driver = $conn->getDriver();
        $alreadyInTx = $driver instanceof \Synth\Core\Doctrine\SharedSessionDriver
            ? ($driver->session()->isTransactionIdle() === false)
            : $conn->isTransactionActive();
        if ($alreadyInTx) {
            return $run();
        }
        if ($driver instanceof \Synth\Core\Doctrine\SharedSessionDriver) {
            $session = $driver->session();
            $tx = new \Synth\Core\DbManager\Dao\SessionTransactionDao($session);
            if ($tx->begin() === false) {
                throw new \RuntimeException('Unable to begin World Knowledge reapply transaction.');
            }
            try {
                $result = $run();
                if ($tx->commit() === false) {
                    throw new \RuntimeException('Unable to commit World Knowledge reapply transaction.');
                }

                return $result;
            } catch (Throwable $error) {
                $tx->rollback();
                throw $error;
            }
        }

        return $conn->transactional(static fn () => $run());
    }

    /**
     * @param array<string, mixed> $entry
     */
    private static function displaySource(array $entry): string
    {
        return match ($entry['source']) {
            WorldKnowledgeUpdateRules::SOURCE_BUNDLED => self::SOURCE_STOCK,
            WorldKnowledgeUpdateRules::SOURCE_PLUGIN => self::SOURCE_PLUGIN,
            default => ($entry['origin'] ?? '') === WorldKnowledgeUpdateRuleDao::ORIGIN_IMPORT
                ? self::SOURCE_CUSTOM
                : self::SOURCE_MANUAL,
        };
    }

    /**
     * @param array<string, mixed> $item
     */
    private static function matchesState(array $item, string $state): bool
    {
        return match ($state) {
            'applies', 'active' => $item['status'] === WorldKnowledgeUpdateRuleDao::STATUS_ACTIVE,
            'off', 'disabled' => $item['status'] !== WorldKnowledgeUpdateRuleDao::STATUS_ACTIVE,
            'reached' => (bool) $item['reached'],
            'waiting', 'not_reached' => !$item['reached'] && $item['status'] === WorldKnowledgeUpdateRuleDao::STATUS_ACTIVE,
            default => true,
        };
    }

    /**
     * @param array<string, mixed> $item
     */
    private static function matchesQuery(array $item, string $q): bool
    {
        $rule = $item['rule'];
        $haystack = strtolower((string) $item['rule_id'])
            . ' ' . strtolower((string) ($rule['note'] ?? ''))
            . ' ' . strtolower((string) ($rule['trigger']['editor_id'] ?? ''))
            . ' ' . strtolower((string) ($rule['trigger']['plugin'] ?? ''))
            . ' ' . strtolower((string) ($rule['trigger']['form_id'] ?? ''));
        foreach ($rule['appends'] as $append) {
            $haystack .= ' ' . strtolower((string) ($append['topic'] ?? ''))
                . ' ' . mb_strtolower((string) ($append['basic_text'] ?? ''), 'UTF-8')
                . ' ' . mb_strtolower((string) ($append['advanced_text'] ?? ''), 'UTF-8');
        }

        return str_contains($haystack, $q);
    }

    /**
     * @return array<string, mixed>
     */
    private static function checkAgainst(mixed $raw, WorldKnowledgeUpdateRules $rules, ?object $db): array
    {
        $checked = WorldKnowledgeUpdateRules::check($raw);
        self::requireTopicsExist(array_column($checked['appends'], 'topic'), $db);
        $other = $rules->sameTrigger($checked['trigger'], (string) $checked['id']);
        if ($other !== null) {
            throw new InvalidArgumentException("This trigger is already used by the active rule {$other}; edit or turn off that rule instead.");
        }

        return $checked;
    }

    /**
     * @param list<string> $topics
     */
    private static function requireTopicsExist(array $topics, ?object $db): void
    {
        $known = array_fill_keys(self::existingTopics($db), true);
        foreach ($topics as $topic) {
            if (!isset($known[$topic])) {
                throw new InvalidArgumentException("The topic {$topic} has no article. Dynamic facts only extend existing articles.");
            }
        }
    }

    /** @return list<string> */
    private static function existingTopics(?object $db): array
    {
        $articleDao = WorldknowledgeArticleDao::current($db);
        $customDao = WorldKnowledgeCustomDao::current($db);

        $topics = array_keys($articleDao->checksums());
        foreach ($customDao->findAll() as $custom) {
            $topics[] = (string) $custom->toArray()['topic'];
        }
        $topics = array_values(array_unique(array_filter($topics, static fn (string $t): bool => $t !== '')));
        sort($topics);

        return $topics;
    }

    /**
     * @param array<string, mixed> $input
     * @return array{basic_text: ?string, basic_tags: ?string, advanced_text: ?string, advanced_tags: ?string}
     */
    private static function validateManualFields(array $input): array
    {
        $basicText = self::validateManualText($input['basic_text'] ?? null, 'basic_text');
        $advancedText = self::validateManualText($input['advanced_text'] ?? null, 'advanced_text');
        $basicTags = WorldKnowledgeValues::validateTags($input['basic_tags'] ?? null, 'basic_tags', 'basic', false);
        $advancedTags = WorldKnowledgeValues::validateTags($input['advanced_tags'] ?? null, 'advanced_tags', 'advanced', false);

        if ($basicText === null && $basicTags === null && $advancedText === null && $advancedTags === null) {
            throw new InvalidArgumentException('Give some text or tags to add.');
        }

        return [
            'basic_text' => $basicText,
            'basic_tags' => $basicTags,
            'advanced_text' => $advancedText,
            'advanced_tags' => $advancedTags,
        ];
    }

    private static function validateManualText(mixed $value, string $field): ?string
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return null;
        }
        if (!is_string($value)) {
            throw new InvalidArgumentException("{$field} must be a string.");
        }
        $trimmed = trim($value);
        if (mb_strlen($trimmed, 'UTF-8') > WorldKnowledgeUpdateRules::MAX_APPEND_TEXT || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $trimmed) === 1) {
            throw new InvalidArgumentException("{$field} must be 1.." . WorldKnowledgeUpdateRules::MAX_APPEND_TEXT . ' printable characters.');
        }

        return $trimmed;
    }

    /**
     * @return list<array{rule: array<string, mixed>, status: string}>
     */
    private static function parseImportEntries(mixed $document): array
    {
        if (is_array($document) && array_is_list($document)) {
            $list = array_map(static fn (mixed $rule): array => ['rule' => $rule, 'status' => WorldKnowledgeUpdateRuleDao::STATUS_ACTIVE], $document);
        } elseif (is_array($document) && ($document['format'] ?? null) === self::EXPORT_FORMAT && is_array($document['rules'] ?? null) && array_is_list($document['rules'])) {
            $list = array_map(static fn (mixed $entry): array => is_array($entry) && isset($entry['rule'])
                ? ['rule' => $entry['rule'], 'status' => (string) ($entry['status'] ?? WorldKnowledgeUpdateRuleDao::STATUS_ACTIVE)]
                : ['rule' => $entry, 'status' => WorldKnowledgeUpdateRuleDao::STATUS_ACTIVE], $document['rules']);
        } elseif (is_array($document) && is_array($document['rules'] ?? null) && array_is_list($document['rules'])) {
            $list = array_map(static fn (mixed $rule): array => ['rule' => $rule, 'status' => WorldKnowledgeUpdateRuleDao::STATUS_ACTIVE], $document['rules']);
        } else {
            throw new InvalidArgumentException('Upload an exported rules file, a rules.json, or a JSON list of rules.');
        }

        if ($list === [] || count($list) > self::MAX_IMPORT_RULES) {
            throw new InvalidArgumentException('An import document holds 1 to ' . self::MAX_IMPORT_RULES . ' rules.');
        }
        foreach ($list as $entry) {
            if (!is_array($entry['rule']) || !in_array($entry['status'], [WorldKnowledgeUpdateRuleDao::STATUS_ACTIVE, WorldKnowledgeUpdateRuleDao::STATUS_DISABLED], true)) {
                throw new InvalidArgumentException('Every rule must be an object with status active or disabled.');
            }
        }

        return $list;
    }

    /**
     * Upserts a real public.core_quest_milestone row (kind = 'stopped', stage = 0, quest_name = 'actor_death:<topic>')
     * for an observed subject actor death so rule-generated updates always satisfy core_worldknowledge_update_rule
     * (non-null milestone_id) and cascade cleanly on save rewind.
     */
    public static function ensureActorDeathMilestone(
        \Doctrine\DBAL\Connection $conn,
        string $playthroughId,
        string $plugin,
        string $formId,
        string $topic,
        int $gamets,
        ?string $sessionId = null
    ): int {
        $normPlugin = mb_substr(mb_strtolower(trim($plugin), 'UTF-8'), 0, 255, 'UTF-8');
        $normForm = WorldKnowledgeUpdateRules::normalizeFormId($formId);
        $questName = mb_substr('actor_death:' . trim($topic), 0, 256, 'UTF-8');
        $sid = $sessionId !== null && trim($sessionId) !== '' ? trim($sessionId) : '';
        if ($sid === '') {
            $activeSid = $conn->fetchOne(
                "SELECT session_id FROM public.core_runtime_session WHERE playthrough_id = :p AND state = 'active' ORDER BY updated_at DESC LIMIT 1",
                ['p' => $playthroughId]
            );
            $sid = is_string($activeSid) && $activeSid !== '' ? $activeSid : 'actor_death';
        }

        $conn->executeStatement(
            "INSERT INTO public.core_quest_milestone
                (playthrough_id, session_id, quest_plugin, quest_form_id, quest_name, kind, stage, failed, source, gamets)
             VALUES (:playthrough, :sessionId, :plugin, :formId, :questName, 'stopped', 0, false, 'event', :gamets)
             ON CONFLICT (playthrough_id, lower(quest_plugin), upper(quest_form_id), kind, stage) DO NOTHING",
            [
                'playthrough' => $playthroughId,
                'sessionId' => $sid,
                'plugin' => $normPlugin,
                'formId' => $normForm,
                'questName' => $questName,
                'gamets' => max(0, $gamets),
            ]
        );

        return (int) $conn->fetchOne(
            "SELECT id FROM public.core_quest_milestone
             WHERE playthrough_id = :playthrough
               AND lower(quest_plugin) = lower(:plugin)
               AND upper(quest_form_id) = upper(:formId)
               AND kind = 'stopped' AND stage = 0",
            [
                'playthrough' => $playthroughId,
                'plugin' => $normPlugin,
                'formId' => $normForm,
            ]
        );
    }

    private static function latestPlaythroughGamets(string $playthroughId, ?object $db): int
    {
        try {
            $conn = \Synth\Managers\WorldKnowledgeManager\WorldKnowledgeUpdateRules::connection($db);
            $ts = $conn->fetchOne(
                'SELECT GREATEST(
                    COALESCE((SELECT MAX(gamets) FROM public.core_quest_milestone WHERE playthrough_id = :p), 0),
                    COALESCE((SELECT MAX(gamets) FROM public.core_worldknowledge_update WHERE playthrough_id = :p), 0)
                 )',
                ['p' => $playthroughId]
            );

            return max(0, (int) $ts);
        } catch (Throwable) {
            return 0;
        }
    }
}
