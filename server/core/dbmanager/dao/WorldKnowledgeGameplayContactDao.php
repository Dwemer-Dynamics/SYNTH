<?php

// Reads and writes distinct gameplay contact days (public.core_worldknowledge_gameplay_contact).

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Synth\Core\Entities\Base\AbstractWorldknowledgeGameplayContact;

final class WorldKnowledgeGameplayContactDao
{
    use UsesEntityManager;

    public function find(string $playthroughId, int $aCharacterId, int $bCharacterId, string $kind, int|string $gameDay): ?AbstractWorldknowledgeGameplayContact
    {
        return $this->fresh()->find(AbstractWorldknowledgeGameplayContact::class, [
            'playthroughId' => $playthroughId,
            'aCharacterId' => min($aCharacterId, $bCharacterId),
            'bCharacterId' => max($aCharacterId, $bCharacterId),
            'kind' => $kind,
            'gameDay' => $gameDay,
        ]);
    }

    /** @return list<AbstractWorldknowledgeGameplayContact> */
    public function findAll(int $limit = 1000): array
    {
        return array_values(
            $this->fresh()->getRepository(AbstractWorldknowledgeGameplayContact::class)->findBy([], ['playthroughId' => 'ASC', 'gameDay' => 'ASC'], max(1, $limit))
        );
    }

    /** Records that two characters had a contact of this kind on this game day; returns true when newly inserted. */
    public function addContact(string $playthroughId, int $a, int $b, string $kind, int $gameDay, int $eventId): bool
    {
        return $this->connection()->executeStatement(
            'INSERT INTO public.core_worldknowledge_gameplay_contact (playthrough_id, a_character_id, b_character_id, kind, game_day, source_event_id) '
            . 'VALUES (:playthrough, :a, :b, :kind, :day, :event) ON CONFLICT DO NOTHING',
            [
                'playthrough' => $playthroughId,
                'a' => min($a, $b),
                'b' => max($a, $b),
                'kind' => $kind,
                'day' => $gameDay,
                'event' => $eventId,
            ]
        ) === 1;
    }

    /** Counts distinct game days on which two characters had a contact of this kind. */
    public function contactDays(string $playthroughId, int $a, int $b, string $kind): int
    {
        return (int) $this->connection()->fetchOne(
            'SELECT COUNT(*) FROM public.core_worldknowledge_gameplay_contact '
            . 'WHERE playthrough_id = :playthrough AND a_character_id = :a AND b_character_id = :b AND kind = :kind',
            [
                'playthrough' => $playthroughId,
                'a' => min($a, $b),
                'b' => max($a, $b),
                'kind' => $kind,
            ]
        );
    }
}
