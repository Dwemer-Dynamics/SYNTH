<?php

declare(strict_types=1);

namespace Synth\Managers\WorldKnowledgeManager;

use Synth\Core\Entities\System\AiQuest;
use Synth\Core\Entities\System\Npc;
use Synth\Core\Entities\System\WorldknowledgeArticle;

require_once __DIR__.'/Native/worldknowledge_runtime.php';

final class NpcKnowledgeMap
{
    public static function read(int $id): ?array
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
        $items = self::items($reader, WorldknowledgeArticle::mapCandidates());
        if ($reader !== Npc::knowledgeReader($id, $save) || $session !== AiQuest::loadedSession()) {
            return null;
        }
        return ['npc_id' => $id, 'scope' => 'factory_basic_subset', 'items' => $items];
    }

    // Other turn signals can force prewar-only access. Require proof in both cases unless already prewar.
    public static function items(array $reader, array $rows): array
    {
        $tags = array_map('synthWorldKnowledgeNormalizeAccessTag', explode(',', (string) $reader['worldknowledge_tags']));
        $prewar = in_array('prewar', $tags, true) || synthWorldKnowledgeCurrentNpcIsPrewar([
            'actor_identity_id' => $reader['actor_identity_id'],
            'extended_data' => ['baseid' => $reader['baseid'], 'base_origin_plugin' => $reader['plugin']],
        ]);
        $tags = $prewar ? ['prewar'] : array_values(array_intersect($tags, ['commonwealth', 'far_harbor', 'nuka_world']));
        $items = [];
        foreach (array_slice($rows, 0, 256) as $row) {
            $rule = $row['knowledge_class_basic'];
            $topic = trim($row['topic']);
            if ($topic === '' || preg_match('/[[:cntrl:]]/', $topic)
                || str_contains($rule, '!') || !synthWorldKnowledgeClassDecision($rule, ['prewar'], true)['allowed']
                || !synthWorldKnowledgeClassDecision($rule, $tags, true)['allowed']
                || synthWorldKnowledgeQuestAccessGates($row, []) !== null) {
                continue;
            }
            $items[] = ['topic' => $topic, 'category' => $row['category'], 'access' => 'basic'];
            if (count($items) === 64) {
                break;
            }
        }
        return $items;
    }
}
