<?php

// Reads public.core_music_connector. Writes belong to the edit API, which enforces the fixed-preset contract.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Synth\Core\Entities\Base\AbstractMusicConnector;

/** Finds rows of core_music_connector. */
final class MusicConnectorDao
{
    use UsesEntityManager;

    /** One row by id, or null. */
    public function find(int $id): ?AbstractMusicConnector
    {
        return $this->fresh()->find(AbstractMusicConnector::class, $id);
    }

    /** Every preset row, ordered by id. @return list<AbstractMusicConnector> */
    public function findAll(): array
    {
        return array_values($this->fresh()->getRepository(AbstractMusicConnector::class)->findBy([], ['id' => 'ASC']));
    }

    /** One row by driver key, or null. */
    public function findByDriver(string $driver): ?AbstractMusicConnector
    {
        return $this->fresh()->getRepository(AbstractMusicConnector::class)->findOneBy(['driver' => $driver]);
    }

    /** True when a preset row with $id exists. */
    public function exists(int $id): bool
    {
        return $id > 0 && $this->connection()->fetchOne('SELECT 1 FROM public.core_music_connector WHERE id = ?', [$id]) !== false;
    }

    /** Number of saved music presets. */
    public function dashboardCount(): int
    {
        return (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM public.core_music_connector');
    }
}
