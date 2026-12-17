<?php

/** Store the Studio library. Conditional writes protect shipped text and reject stale edits atomically. */
declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Synth\Core\Entities\Base\AbstractTtsFiller;

final class TtsFillerDao
{
    use UsesEntityManager;

    /** The picker and actions share the same loaded-save ownership check. */
    public function actors(string $save, ?int $id = null): array
    {
        $columns = $id === null ? 'n.id, n.npc_name, a.full_form_id AS form_id' :
            'n.id, n.npc_name, n.voiceid, n.gender, n.race, n.extended_data, n.profile_id, n.actor_identity_id,
             p.tts_connector_id, a.full_form_id AS form_id, a.origin_plugin, a.playthrough_id';
        return $this->connection()->fetchAllAssociative(
            "SELECT $columns FROM public.core_npc n
             JOIN public.core_actor_identity a ON a.id = n.actor_identity_id
             JOIN public.core_profiles p ON p.id = n.profile_id
             WHERE a.game = 'fo4' AND a.playthrough_id = ? AND p.tts_connector_id > 0
               AND (n.scope_playthrough_id IS NULL OR n.scope_playthrough_id = a.playthrough_id)
               AND upper(a.full_form_id) NOT IN ('0X00000000', '0X00000014', '0X00000007')
               AND btrim(n.voiceid) <> '' AND btrim(a.origin_plugin) <> '' AND btrim(n.npc_name) <> ''
               AND lower(btrim(n.npc_name)) NOT IN ('player', 'the narrator')
               AND NOT EXISTS (SELECT 1 FROM public.core_npc other
                               WHERE other.actor_identity_id = a.id AND other.id <> n.id)"
            . ($id === null ? ' ORDER BY lower(n.npc_name), n.id LIMIT 1000' : ' AND n.id = ?'),
            $id === null ? [$save] : [$save, $id]
        );
    }

    /** Playback needs only active lines. Studio also shows disabled entries and their revisions. */
    public function lines(): array {
        return $this->entityManager->createQueryBuilder()
            ->select('f')
            ->from(AbstractTtsFiller::class, 'f')
            ->orderBy('f.id', 'ASC')
            ->getQuery()
            ->getArrayResult();
    }

    /** Always insert a custom entry. The caller cannot choose its origin. */
    public function add(string $line): void {
        $this->connection()->insert('public.core_tts_filler', ['line' => $line]);
    }

    /** Only availability can change for a shipped line, even when a client fabricates the action. */
    public function change(int $id, int $revision, string $action, string|bool|null $value): bool {
        $where = ' WHERE id = ? AND revision = ?';
        $affected = match ($action) {
            'toggle' => $this->connection()->executeStatement(
                'UPDATE public.core_tts_filler SET enabled = ?, revision = revision + 1' . $where,
                [$value ? 'true' : 'false', $id, $revision]
            ),
            'edit' => $this->connection()->executeStatement(
                'UPDATE public.core_tts_filler SET line = ?, revision = revision + 1' . $where . ' AND NOT shipped',
                [$value, $id, $revision]
            ),
            'delete' => $this->connection()->executeStatement(
                'DELETE FROM public.core_tts_filler' . $where . ' AND NOT shipped', [$id, $revision]
            ),
        };
        return $affected === 1;
    }
}
