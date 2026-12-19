<?php

/**
 * The Profiles page's rules ladder: what each rule catches among the NPCs already stored, the atomic reorder, and
 * "Apply to existing NPCs" with its undo. Nothing changes an NPC until the user presses Apply.
 *
 * Each stored NPC is tested with NpcProfileRuleDao::matching(), the query registration uses, on its stored name, race,
 * gender and base and the factions its last actor_profile report left in metadata (named as registration names them).
 * Mods are not stored, so a rule that requires mods catches no stored NPC here. The winner is chosen as registration
 * chooses it: among enabled matching rules with a profile, the highest priority, then the lowest ID. The Narrator and
 * object-bound rows are left out.
 */
declare(strict_types=1);

namespace Synth\Managers\NpcRegistration;

use Synth\Core\DbManager\Characters\NpcMaster;
use Synth\Core\DbManager\Dao\NpcMasterRowsDao;
use Synth\Core\DbManager\Dao\NpcProfileRuleDao;
use Synth\Core\DbManager\Editor\EditError;

final class NpcProfileRuleLadder
{
    // The most NPCs one Apply lists and changes; the rest wait for the next run.
    public const APPLY_MAX = 500;
    // Past this many stored NPCs a preview would take too long, so it is refused.
    private const MAX_KNOWN = 5000;
    // The most NPCs one rule preview lists.
    private const PREVIEW_MAX = 200;
    private const MAX_RULES = 500;

    /** @var array<int, array<string, mixed>>|null */
    private ?array $rules = null;
    // How many stored NPCs the last evaluate() read.
    private int $known = 0;

    public function __construct()
    {
        // ActorProfileRegistration::ruleFactionNames() uses the bridge helpers these files define.
        require_once dirname(__DIR__) . '/ExtensionManager/Native/game_plugins.php';
        require_once dirname(__DIR__) . '/ListenerManager/Native/game_data_records.php';
    }

    /**
     * Per rule, how many stored NPCs it catches and decides, and how many fall through to the default NPC profile.
     * With $ruleId, also the NPCs that rule catches (as if it were on) and the rules above it that take some of them.
     *
     * @return array<string, mixed>
     */
    public function preview(?int $ruleId): array
    {
        $rules = $this->rules();
        if ($ruleId !== null && !isset($rules[$ruleId])) {
            throw EditError::notFound('No rule has this ID.', 'record_not_found');
        }
        $counts = array_fill_keys(array_keys($rules), ['catches' => 0, 'decides' => 0]);
        $fallthrough = 0;
        $decided = [];
        $others = [];
        $taken = [];
        foreach ($this->evaluate() as $npc) {
            foreach ($npc['matched'] as $id) {
                $counts[$id]['catches']++;
            }
            $winner = $this->winner($npc['matched']);
            if ($winner === null) {
                $fallthrough++;
            } else {
                $counts[$winner]['decides']++;
            }
            if ($ruleId === null || !in_array($ruleId, $npc['matched'], true)) {
                continue;
            }
            $asIfOn = $this->winner($npc['matched'], $ruleId);
            $row = ['id' => $npc['id'], 'name' => $npc['name'], 'profile_id' => $npc['profile_id'], 'winner' => $asIfOn];
            if ($asIfOn === $ruleId) {
                $decided[] = $row;
                continue;
            }
            $others[] = $row;
            if ($asIfOn !== null) {
                $taken[$asIfOn] = ($taken[$asIfOn] ?? 0) + 1;
            }
        }
        $result = [
            'known' => $this->known,
            'rules' => array_map(static fn (int $id, array $count): array => ['id' => $id] + $count, array_keys($counts), array_values($counts)),
            'fallthrough' => $fallthrough,
            'rule' => null,
        ];
        if ($ruleId === null) {
            return $result;
        }
        arsort($taken);
        // NPCs this rule decides come first, then those a rule above takes (or that it cannot take without a profile).
        $result['rule'] = [
            'id' => $ruleId,
            'catches' => count($decided) + count($others),
            'decides' => count($decided),
            'items' => array_slice(array_merge($decided, $others), 0, self::PREVIEW_MAX),
            'limit' => self::PREVIEW_MAX,
            'taken_by' => array_map(static fn (int $id, int $count): array => ['id' => $id, 'count' => $count], array_keys($taken), array_values($taken)),
        ];

        return $result;
    }

    /**
     * Puts the rules in the given order, 10 apart from the top, in one transaction. The client sends every rule, top
     * first, with the priority it last saw; a rule added, removed or reprioritised since then refuses the whole reorder.
     *
     * @param array<string, mixed> $body {"rules": [{"id": int, "priority": int}, ...]}
     * @return array{rules: list<array{id: int, priority: int}>}
     */
    public function order(array $body): array
    {
        $given = $body['rules'] ?? null;
        if (array_keys($body) !== ['rules'] || !is_array($given) || !array_is_list($given) || count($given) > self::MAX_RULES) {
            throw EditError::invalid('Send rules: every rule, top first, with the id and priority you last saw.', 'bad_body');
        }
        $seen = [];
        $priorities = [];
        foreach ($given as $index => $rule) {
            if (!is_array($rule) || array_keys($rule) !== ['id', 'priority'] || !is_int($rule['id']) || $rule['id'] < 1
                || !is_int($rule['priority']) || isset($seen[$rule['id']])) {
                throw EditError::invalid('Each rule needs a distinct id and the priority you last saw.', 'bad_body');
            }
            $seen[$rule['id']] = $rule['priority'];
            $priorities[$rule['id']] = (count($given) - $index) * 10;
        }
        if (!NpcProfileRuleDao::current()->reorder($seen, $priorities)) {
            throw EditError::conflict('The rules changed since you opened them. Reload and try again.', 'stale_rules');
        }

        return ['rules' => array_map(static fn (int $id, int $priority): array => ['id' => $id, 'priority' => $priority],
            array_keys($priorities), array_values($priorities))];
    }

    /**
     * Exactly what Apply would change now: NPCs whose rule-chosen profile differs from the stored one. By default only
     * NPCs on no profile or the default NPC profile; $includeAssigned adds those with another profile. Locked NPCs are
     * never changed and are only counted. At most APPLY_MAX rows are offered; total says how many there are.
     *
     * @return array<string, mixed>
     */
    public function applyPreview(bool $includeAssigned): array
    {
        $rules = $this->rules();
        $default = (new NpcMasterRowsDao(\Synth\Bootstrap::db()))->defaultNpcProfileRow();
        $defaultId = is_array($default) && !empty($default['id']) ? (int) $default['id'] : null;
        $items = [];
        $locked = 0;
        $assigned = 0;
        $total = 0;
        foreach ($this->evaluate() as $npc) {
            $winner = $this->winner($npc['matched']);
            if ($winner === null || (int) $rules[$winner]['profile'] === $npc['profile_id']) {
                continue;
            }
            if ($npc['locked']) {
                $locked++;
                continue;
            }
            if ($npc['profile_id'] !== null && $npc['profile_id'] !== $defaultId) {
                $assigned++;
                if (!$includeAssigned) {
                    continue;
                }
            }
            $total++;
            if (count($items) < self::APPLY_MAX) {
                $items[] = ['id' => $npc['id'], 'name' => $npc['name'], 'profile_id' => $npc['profile_id'],
                    'new_profile_id' => (int) $rules[$winner]['profile'], 'rule_id' => $winner];
            }
        }

        return ['include_assigned' => $includeAssigned, 'total' => $total, 'limit' => self::APPLY_MAX, 'items' => $items,
            'assigned' => $assigned, 'locked' => $locked, 'default_profile_id' => $defaultId];
    }

    /**
     * Sets the reviewed profiles, one NPC at a time through the NPC save path. Each row names the profile it expects
     * the NPC to still have; a locked NPC or one whose profile changed since the review is skipped. Undo posts the
     * changed rows back with from and to swapped.
     *
     * @param array<string, mixed> $body {"items": [{"id": int, "profile_id": int|null, "expected_profile_id": int|null}]}
     * @return array{changed: list<array{id: int, from: int|null, to: int|null}>, skipped: list<array{id: int, reason: string}>}
     */
    public function apply(array $body): array
    {
        $items = $body['items'] ?? null;
        if (array_keys($body) !== ['items'] || !is_array($items) || !array_is_list($items) || $items === [] || count($items) > self::APPLY_MAX) {
            throw EditError::invalid('Send items: 1 to ' . self::APPLY_MAX . ' reviewed NPCs.', 'bad_body');
        }
        $profileOrNull = static fn (mixed $value): bool => $value === null || (is_int($value) && $value > 0);
        $seen = [];
        foreach ($items as $item) {
            $names = is_array($item) ? array_keys($item) : [];
            sort($names);
            if ($names !== ['expected_profile_id', 'id', 'profile_id'] || !is_int($item['id']) || $item['id'] < 1
                || isset($seen[$item['id']]) || !$profileOrNull($item['profile_id']) || !$profileOrNull($item['expected_profile_id'])) {
                throw EditError::invalid('Each item is {"id", "profile_id", "expected_profile_id"} with a distinct NPC id.', 'bad_body');
            }
            $seen[$item['id']] = true;
        }

        $npcMaster = new NpcMaster();
        $changed = [];
        $skipped = [];
        foreach ($items as $item) {
            try {
                $result = $npcMaster->assignProfileIfUnchanged($item['id'], $item['expected_profile_id'], $item['profile_id']);
            } catch (\Throwable $error) {
                \Logger::error('[PROFILE_RULES] Apply failed for NPC ' . $item['id'] . ': ' . get_class($error));
                $result = ['outcome' => 'failed', 'profile_id' => null];
            }
            if ($result['outcome'] === 'changed') {
                $changed[] = ['id' => $item['id'], 'from' => $item['expected_profile_id'], 'to' => $result['profile_id']];
            } else {
                $skipped[] = ['id' => $item['id'], 'reason' => $result['outcome']];
            }
        }
        if ($changed !== []) {
            \Logger::info('[PROFILE_RULES] Set the profile of ' . count($changed) . ' existing NPC(s) from the rules page');
        }

        return ['changed' => $changed, 'skipped' => $skipped];
    }


    /**
     * The rules keyed by ID, in ladder order.
     *
     * @return array<int, array<string, mixed>>
     */
    private function rules(): array
    {
        if ($this->rules === null) {
            $this->rules = [];
            foreach (NpcProfileRuleDao::current()->ladder() as $rule) {
                $this->rules[(int) $rule['id']] = $rule;
            }
        }

        return $this->rules;
    }

    /**
     * The enabled rule with a profile that registration would pick among $matched (rule IDs), or null for the default
     * profile. $forceOn treats that rule as enabled.
     *
     * @param list<int> $matched
     */
    private function winner(array $matched, ?int $forceOn = null): ?int
    {
        $rules = $this->rules();
        $winner = null;
        foreach ($matched as $id) {
            $rule = $rules[$id];
            if (empty($rule['profile']) || (!$this->enabled($rule) && $id !== $forceOn)) {
                continue;
            }
            if ($winner === null || (int) $rule['priority'] > (int) $rules[$winner]['priority']
                || ((int) $rule['priority'] === (int) $rules[$winner]['priority'] && $id < $winner)) {
                $winner = $id;
            }
        }

        return $winner;
    }

    private function enabled(array $rule): bool
    {
        return $rule['enabled'] === true || $rule['enabled'] === 't' || $rule['enabled'] === 1 || $rule['enabled'] === '1';
    }

    /**
     * Every stored NPC with the rule IDs (enabled or not) whose patterns match it.
     *
     * @return list<array{id: int, name: string, profile_id: int|null, locked: bool, matched: list<int>}>
     */
    private function evaluate(): array
    {
        $rules = $this->rules();
        $dao = NpcProfileRuleDao::current();
        $npcs = $dao->storedNpcInputs(self::MAX_KNOWN + 1);
        if (count($npcs) > self::MAX_KNOWN) {
            throw EditError::conflict('There are too many NPCs to preview. Rules still apply to new NPCs.', 'too_many_npcs');
        }
        $this->known = count($npcs);
        $rows = [];
        foreach ($npcs as $npc) {
            $matched = [];
            if ($rules !== []) {
                $factions = json_decode((string) ($npc['factions'] ?? ''), true);
                $factionNames = ActorProfileRegistration::ruleFactionNames(is_array($factions) ? $factions : []);
                foreach ($dao->matching((string) ($npc['npc_name'] ?? ''), (string) ($npc['race'] ?? ''), (string) ($npc['gender'] ?? ''),
                    (string) ($npc['base'] ?? ''), $factionNames, [], true) as $rule) {
                    if (isset($rules[(int) $rule['id']])) {
                        $matched[] = (int) $rule['id'];
                    }
                }
            }
            $rows[] = [
                'id' => (int) $npc['id'],
                'name' => mb_scrub((string) $npc['npc_name'], 'UTF-8'),
                'profile_id' => $npc['profile_id'] === null ? null : (int) $npc['profile_id'],
                'locked' => !empty($npc['lock_profile']),
                'matched' => $matched,
            ];
        }

        return $rows;
    }
}
