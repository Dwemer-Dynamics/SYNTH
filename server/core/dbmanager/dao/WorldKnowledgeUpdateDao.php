<?php

// Reads and writes playthrough-scoped dynamic World Knowledge appends (public.core_worldknowledge_update).

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use LogicException;
use Synth\Core\Entities\Base\AbstractWorldknowledgeUpdate;
use Synth\Managers\WorldKnowledgeManager\WorldKnowledgeValues;

final class WorldKnowledgeUpdateDao
{
    use UsesEntityManager;

    public const STATUS_ACTIVE = 'active';
    public const STATUS_SUPPRESSED = 'suppressed';
    public const STATUS_PENDING = 'pending';
    public const KIND_LEARNED = 'learned';

    private const MAX_PER_TOPIC = 20;
    private const MAX_KNOWS_PER_TOPIC = 512;
    private const MAX_LIST = 200;

    public function find(int|string $updateId): ?AbstractWorldknowledgeUpdate
    {
        return $this->fresh()->find(AbstractWorldknowledgeUpdate::class, $updateId);
    }

    /** @return list<AbstractWorldknowledgeUpdate> */
    public function findAll(int $limit = 1000): array
    {
        return array_values(
            $this->fresh()->getRepository(AbstractWorldknowledgeUpdate::class)->findBy([], ['updateId' => 'ASC'], max(1, $limit))
        );
    }

    /**
     * Returns active dynamic appends for the given playthrough and topics, oldest first per topic.
     *
     * @param list<string> $topics
     * @return array<string, list<array{basic_text: ?string, basic_tags: ?string, advanced_text: ?string, advanced_tags: ?string, gamets: int, dated: bool, audience: ?list<string>}>>
     */
    public function activeFor(
        string $playthroughId,
        array $topics,
        bool $quest = true,
        bool $gameplay = false,
        int $nowGamets = 0,
        bool $legendaryLore = true
    ): array {
        if ($playthroughId === '' || $topics === [] || (!$quest && !$gameplay)) {
            return [];
        }
        $liveSql = '(u.expires_gamets IS NULL OR u.expires_gamets > :now OR EXISTS ('
            . "SELECT 1 FROM public.core_worldknowledge_update r WHERE r.parent_update_id = u.update_id "
            . "AND r.gameplay_kind = 'renew' AND r.status = 'active' AND r.expires_gamets > :now AND r.gamets <= :now))";
        $rows = $this->connection()->fetchAllAssociative(
            'SELECT topic, basic_text, basic_tags, advanced_text, advanced_tags, gamets, dated, audience FROM ('
            . 'SELECT u.topic, u.basic_text, u.basic_tags, u.advanced_text, u.advanced_tags, u.gamets, u.gametm, u.update_id, '
            . "(u.milestone_id IS NULL OR m.source = 'event') AS dated, "
            . "CASE WHEN u.gameplay_kind = 'fact' THEN concat_ws(',', u.audience_tags, (SELECT string_agg(s.audience_tags, ',') "
            . "FROM public.core_worldknowledge_update s WHERE s.parent_update_id = u.update_id AND s.gameplay_kind IN ('spread', 'renew') AND s.status = 'active')) END AS audience, "
            . "COALESCE(u.gameplay_kind = 'knows', false) AS knows, "
            . "row_number() OVER (PARTITION BY u.topic, COALESCE(u.gameplay_kind = 'knows', false) "
            . 'ORDER BY u.gamets DESC, u.gametm DESC, u.update_id DESC) AS newest '
            . 'FROM public.core_worldknowledge_update u '
            . 'LEFT JOIN public.core_quest_milestone m ON m.id = u.milestone_id '
            . "WHERE u.playthrough_id = :playthrough AND u.status = 'active' AND u.topic IN (:topics) "
            . "AND ((u.gameplay_kind IS NULL AND :quest AND u.source IN ('rule', 'manual', 'model')) OR (u.gameplay_kind IS NOT NULL AND :gameplay)) "
            . "AND u.gameplay_kind IS DISTINCT FROM 'spread' AND u.gameplay_kind IS DISTINCT FROM 'renew' "
            . 'AND (' . $liveSql . ($legendaryLore ? " OR (u.gameplay_kind = 'fact' AND u.provenance ->> 'severity' = 'legendary')" : '') . ')) d '
            . 'WHERE d.newest <= CASE WHEN d.knows THEN ' . self::MAX_KNOWS_PER_TOPIC . ' ELSE ' . self::MAX_PER_TOPIC . ' END '
            . 'ORDER BY topic, gamets, gametm, update_id',
            ['playthrough' => $playthroughId, 'topics' => $topics, 'quest' => $quest, 'gameplay' => $gameplay, 'now' => $nowGamets],
            ['topics' => ArrayParameterType::STRING, 'quest' => ParameterType::BOOLEAN, 'gameplay' => ParameterType::BOOLEAN]
        );
        $byTopic = [];
        foreach ($rows as $row) {
            $byTopic[(string) $row['topic']][] = [
                'basic_text' => $row['basic_text'] === null ? null : (string) $row['basic_text'],
                'basic_tags' => $row['basic_tags'] === null ? null : (string) $row['basic_tags'],
                'advanced_text' => $row['advanced_text'] === null ? null : (string) $row['advanced_text'],
                'advanced_tags' => $row['advanced_tags'] === null ? null : (string) $row['advanced_tags'],
                'gamets' => (int) $row['gamets'],
                'dated' => (bool) $row['dated'],
                'audience' => $row['audience'] === null ? null : WorldKnowledgeValues::parseTags((string) $row['audience']),
            ];
        }

        return $byTopic;
    }

    /** @return list<string> */
    public function activeTopics(string $playthroughId): array
    {
        return array_map('strval', $this->connection()->fetchFirstColumn(
            "SELECT DISTINCT topic FROM public.core_worldknowledge_update WHERE playthrough_id = :playthrough AND status = 'active' ORDER BY topic",
            ['playthrough' => $playthroughId]
        ));
    }

    public function setStatus(string $playthroughId, int $updateId, string $status): bool
    {
        if (!in_array($status, [self::STATUS_ACTIVE, self::STATUS_SUPPRESSED], true)) {
            throw new LogicException('Only active and suppressed can be set.');
        }

        return $this->connection()->executeStatement(
            "UPDATE public.core_worldknowledge_update SET status = :status "
            . "WHERE update_id = :id AND playthrough_id = :playthrough "
            . "AND (status IN ('active', 'suppressed') OR (status = 'pending' AND :status = 'suppressed'))",
            ['status' => $status, 'id' => $updateId, 'playthrough' => $playthroughId]
        ) === 1;
    }

    /**
     * Inserts one manual dynamic append for a playthrough and returns its update_id.
     *
     * @param array{topic: string, basic_text?: ?string, basic_tags?: ?string, advanced_text?: ?string, advanced_tags?: ?string, gamets?: int} $append
     */
    public function addManual(string $playthroughId, array $append): int
    {
        return (int) $this->connection()->fetchOne(
            'INSERT INTO public.core_worldknowledge_update '
            . "(playthrough_id, gamets, gametm, topic, basic_text, basic_tags, advanced_text, advanced_tags, source) "
            . "VALUES (:playthrough, :gamets, 0, :topic, :basicText, :basicTags, :advancedText, :advancedTags, 'manual') RETURNING update_id",
            [
                'playthrough' => $playthroughId,
                'gamets' => max(0, (int) ($append['gamets'] ?? 0)),
                'topic' => $append['topic'],
                'basicText' => $append['basic_text'] ?? null,
                'basicTags' => $append['basic_tags'] ?? null,
                'advancedText' => $append['advanced_text'] ?? null,
                'advancedTags' => $append['advanced_tags'] ?? null,
            ]
        );
    }

    /** @return list<array<string, mixed>> */
    public function listByPlaythrough(string $playthroughId, ?string $topic = null, ?string $status = null, int $limit = 50, int $offset = 0): array
    {
        $limit = max(1, min(self::MAX_LIST, $limit));
        $where = ['playthrough_id = :playthrough'];
        $params = ['playthrough' => $playthroughId];
        if ($topic !== null && $topic !== '') {
            $where[] = 'topic = :topic';
            $params['topic'] = $topic;
        }
        if ($status !== null && $status !== '') {
            $where[] = 'status = :status';
            $params['status'] = $status;
        }

        return $this->connection()->fetchAllAssociative(
            'SELECT update_id, playthrough_id, milestone_id, gamets, gametm, topic, basic_text, basic_tags, '
            . 'advanced_text, advanced_tags, source, rule_id, append_index, status, provenance, gameplay_kind, '
            . 'audience_tags, parent_update_id, source_event_id, expires_gamets, created_at '
            . 'FROM public.core_worldknowledge_update WHERE ' . implode(' AND ', $where)
            . ' ORDER BY gamets DESC, update_id DESC LIMIT ' . $limit . ' OFFSET ' . max(0, $offset),
            $params
        );
    }
}
