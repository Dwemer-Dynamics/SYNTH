<?php

// Read dashboard overrides independently of replaceable game records.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Synth\Core\Entities\Base\AbstractFactionOverride;

class FactionOverrideDao {
    use UsesEntityManager;

    // Look up both parts of the key so plugins can reuse local IDs.
    public function find(string $plugin, string $localFormid): ?AbstractFactionOverride {
        return $this->fresh()->find(AbstractFactionOverride::class, ['plugin' => $plugin, 'localFormid' => $localFormid]);
    }

    /**
     * Keep bounded reads in stable plugin and local ID order.
     * @return list<AbstractFactionOverride>
     */
    public function findAll(int $limit = 1000): array {
        return array_values($this->fresh()->getRepository(AbstractFactionOverride::class)->findBy(
            [], ['plugin' => 'ASC', 'localFormid' => 'ASC'], max(1, $limit)
        ));
    }
}
