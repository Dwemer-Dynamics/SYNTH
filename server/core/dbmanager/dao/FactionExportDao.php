<?php

// Append validated aliases while the current load is locked.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

class FactionExportDao {
    use UsesEntityManager;
    use UsesFactionLoad;

    // Match protocol claim lock order. Read the manifest after both locks and keep them through insertion.
    public function storeExport(string $session, int $generation, string $lane, string $hash, \Closure $validate): int {
        return $this->inTransaction(function () use ($session, $generation, $lane, $hash, $validate): int {
            $db = $this->connection();
            $db->executeStatement("SET LOCAL lock_timeout = '2s'");
            $db->fetchOne('SELECT pg_advisory_xact_lock(hashtext(?))', [$session]);
            $this->lockFactionLoad(false);
            $manifest = $db->fetchOne(self::CURRENT_INIT . <<<'SQL'

                  AND i.session_id=? AND i.generation=? AND s.runtime_variant=? AND i.event_sha256=?
                FOR SHARE OF s,e
                SQL, [$session, $generation, $lane, $hash]);
            if (!is_string($manifest)) {
                throw new \DomainException('stale_faction_capture');
            }
            $rows = $validate(json_decode($manifest, true, 512, JSON_THROW_ON_ERROR));
            return $db->executeStatement(<<<'SQL'
                INSERT INTO public.core_faction_export (init_sha256,plugin,local_formid,game_name,editor_id)
                SELECT ?,plugin,local_formid,game_name,editor_id FROM jsonb_to_recordset(CAST(? AS jsonb))
                    AS r(plugin text,local_formid text,game_name text,editor_id text)
                ON CONFLICT (init_sha256,plugin,local_formid,game_name,editor_id) DO NOTHING
                SQL, [$hash, json_encode($rows, JSON_THROW_ON_ERROR)]);
        });
    }
}
