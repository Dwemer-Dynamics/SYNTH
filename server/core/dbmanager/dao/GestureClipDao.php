<?php

// Reads and writes core_gesture_clip, the imported gestures.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Synth\Core\DbManager\Editor\EditError;

final class GestureClipDao
{
    use UsesEntityManager;

    public const MAX_CLIPS = 128;
    /** Per category, without its stock gesture. */
    public const MAX_PER_CATEGORY = 15;

    /** @return list<array{id:string,name:string,category:string,mod:string,animation:string,gender:string,enabled:bool}> */
    public function all(): array
    {
        return array_map(static fn (array $row): array => ['enabled' => (int) $row['enabled'] === 1] + $row,
            $this->connection()->fetchAllAssociative('SELECT id, name, category, mod, animation, gender, enabled::int AS enabled
                FROM public.core_gesture_clip ORDER BY mod, id LIMIT ' . self::MAX_CLIPS));
    }

    /**
     * Replaces one mod's clips in one transaction, serialized with other imports. IDs that stay keep the user's
     * current switch; IDs of that mod absent from the file are removed. Limits are checked on the final table so an
     * oversized pack rolls back whole.
     */
    public function import(array $rows): void
    {
        $first = reset($rows);
        if ($first === false) {
            return;
        }
        $db = $this->connection();
        $mod = $first['mod'];
        $ids = array_values(array_column($rows, 'id'));
        $this->inTransaction(static function () use ($db, $rows, $mod, $ids): void {
            $db->executeStatement('LOCK TABLE public.core_gesture_clip IN SHARE ROW EXCLUSIVE MODE');
            if ($ids === []) {
                $db->executeStatement(
                    'DELETE FROM public.core_gesture_clip WHERE mod = ?',
                    [$mod],
                    [ParameterType::STRING]
                );
            } else {
                $db->executeStatement(
                    'DELETE FROM public.core_gesture_clip WHERE mod = ? AND id NOT IN (?)',
                    [$mod, $ids],
                    [ParameterType::STRING, ArrayParameterType::STRING]
                );
            }
            foreach ($rows as $row) {
                $written = $db->executeStatement(
                    'INSERT INTO public.core_gesture_clip (id, name, category, mod, animation, gender, enabled) VALUES (?, ?, ?, ?, ?, ?, ?)
                     ON CONFLICT (id) DO UPDATE SET name = EXCLUDED.name, category = EXCLUDED.category,
                         animation = EXCLUDED.animation, gender = EXCLUDED.gender WHERE core_gesture_clip.mod = EXCLUDED.mod',
                    [$row['id'], $row['name'], $row['category'], $row['mod'], $row['animation'], $row['gender'], $row['enabled']],
                    [6 => ParameterType::BOOLEAN]
                );
                if ($written === 0) {
                    throw EditError::conflict('An animation ID already belongs to another mod.');
                }
            }
            $counts = $db->fetchFirstColumn('SELECT count(*) FROM public.core_gesture_clip GROUP BY category');
            if ($counts !== [] && (array_sum($counts) > self::MAX_CLIPS || max($counts) > self::MAX_PER_CATEGORY)) {
                throw EditError::conflict('Limit of 128 custom clips or 16 variants per category exceeded.');
            }
        });
    }

    public function removePack(string $mod): int
    {
        return (int) $this->connection()->executeStatement('DELETE FROM public.core_gesture_clip WHERE mod = ?', [$mod]);
    }

    public function setEnabled(string $id, bool $enabled): bool
    {
        return $this->connection()->executeStatement('UPDATE public.core_gesture_clip SET enabled = ? WHERE id = ?',
            [$enabled, $id], [ParameterType::BOOLEAN, ParameterType::STRING]) > 0;
    }
}
