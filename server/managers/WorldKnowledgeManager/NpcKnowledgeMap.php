<?php

declare(strict_types=1);

namespace Synth\Managers\WorldKnowledgeManager;

use Synth\Core\Entities\System\AiQuest;
use Synth\Core\Entities\System\Npc;
use Synth\Core\Entities\System\WorldknowledgeArticle;

require_once __DIR__.'/Native/worldknowledge_runtime.php';

final class NpcKnowledgeMap
{
    // Bind every continuation to the saved reader and runtime generation.
    // Repeat both reads before returning even an empty page.
    public static function read(int $id, ?string $cursor = null): ?array
    {
        $session = AiQuest::loadedSession();
        $save = trim((string) ($session['playthrough_id'] ?? ''));
        if ($save === '' || $save !== $session['playthrough_id']) {
            return null;
        }
        $reader = Npc::knowledgeReader($id, $save);
        if (!$reader || (int) $reader['actor_identity_id'] < 1) {
            return null;
        }
        $scope = hash('sha256', json_encode([$id, $session, $reader], JSON_THROW_ON_ERROR));
        $after = 0;
        if ($cursor !== null) {
            $after = (int) explode('.', $cursor)[0];
            if ($after < 0 || !hash_equals($after . '.' . $scope, $cursor)) {
                return null;
            }
        }
        $page = self::page($reader, WorldknowledgeArticle::mapCandidates($after));
        if ($reader !== Npc::knowledgeReader($id, $save) || $session !== AiQuest::loadedSession()) {
            return null;
        }
        return [
            'npc_id' => $id,
            'scope' => 'factory_basic_subset',
            'cursor' => $after . '.' . $scope,
            'next_cursor' => $page['next'] === null ? null : $page['next'] . '.' . $scope,
            'items' => $page['items'],
        ];
    }

    // Other turn signals can force prewar-only access. Require proof in both cases unless already prewar.
    // Advance past rejected candidates too. A continuation promises only more candidates.
    private static function page(array $reader, array $rows): array
    {
        $tags = array_map('synthWorldKnowledgeNormalizeAccessTag', explode(',', (string) $reader['worldknowledge_tags']));
        $prewar = in_array('prewar', $tags, true) || synthWorldKnowledgeCurrentNpcIsPrewar([
            'actor_identity_id' => $reader['actor_identity_id'],
            'extended_data' => ['baseid' => $reader['baseid'], 'base_origin_plugin' => $reader['plugin']],
        ]);
        $tags = $prewar ? ['prewar'] : array_values(array_intersect($tags, ['commonwealth', 'far_harbor', 'nuka_world']));
        $items = [];
        $last = null;
        foreach ($rows as $index => $row) {
            if ($index === 256 || count($items) === 64) {
                return ['items' => $items, 'next' => $last];
            }
            $last = $row['entry_id'];
            $rule = $row['knowledge_class_basic'];
            $topic = trim($row['topic']);
            $decision = synthWorldKnowledgeClassDecision($rule, $tags, true);
            if ($topic === '' || preg_match('/[[:cntrl:]]/', $topic)
                || str_contains($rule, '!') || !synthWorldKnowledgeClassDecision($rule, ['prewar'], true)['allowed']
                || !$decision['allowed']
                || synthWorldKnowledgeQuestAccessGates($row, []) !== null) {
                continue;
            }
            $items[] = [
                'topic' => $topic,
                'category' => $row['category'],
                'access' => 'basic',
                'cause' => $prewar ? 'prewar' : $decision['matched'][0],
            ];
        }
        return ['items' => $items, 'next' => null];
    }
}
