<?php

// Reads and writes core_location_catalog_state: the one row that records the last complete location export (its id, the
// catalog size then and the fingerprint of the plugins loaded) and when the server last asked the game to export again. Plain
// statements on the shared session, so they run inside the caller's transaction (docs/LOCATION-CATALOG.md).

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use InvalidArgumentException;
use Synth\Core\Entities\Base\AbstractLocationCatalogState;
use Synth\Core\Entities\System\LocationCatalogState;

/** Finds and records the catalog sync state. */
final class LocationCatalogStateDao
{
    use UsesEntityManager;

    /** True when the catalog state table is installed (checked first, so the read never fails inside a transaction). */
    public function installed(): bool
    {
        $ready = $this->connection()->fetchOne("SELECT to_regclass('public.core_location_catalog_state') IS NOT NULL AS ready");

        return in_array($ready, [true, 't', 1, '1'], true);
    }

    /** The state row, or null before any complete export or sync request. */
    public function find(): ?LocationCatalogState
    {
        $mapped = $this->fresh()->find(AbstractLocationCatalogState::class, 1);

        return $mapped === null ? null : LocationCatalogState::fromMapped($mapped);
    }

    /**
     * The state as plain values, or null when there is no row.
     *
     * @return array{export_id: ?string, load_order_fingerprint: ?string, game_locations: int, last_full_export_at: ?string, sync_requested_at: ?string}|null
     */
    public function row(): ?array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT export_id, load_order_fingerprint, game_locations, last_full_export_at, sync_requested_at FROM public.core_location_catalog_state WHERE id = 1'
        );
        if ($row === false) {
            return null;
        }

        return ['export_id' => $row['export_id'] === null ? null : (string) $row['export_id'],
            'load_order_fingerprint' => $row['load_order_fingerprint'] === null ? null : trim((string) $row['load_order_fingerprint']),
            'game_locations' => (int) $row['game_locations'],
            'last_full_export_at' => $row['last_full_export_at'] === null ? null : (string) $row['last_full_export_at'],
            'sync_requested_at' => $row['sync_requested_at'] === null ? null : (string) $row['sync_requested_at']];
    }

    /** Records a complete export: its id, the plugin fingerprint of the session that sent it and the catalog size now. */
    public function recordFullExport(string $exportId, string $fingerprint, int $gameLocations): void
    {
        if (preg_match('/^[0-9a-f]{64}$/D', $fingerprint) !== 1 || $gameLocations < 0 || $exportId === '' || strlen($exportId) > 128) {
            throw new InvalidArgumentException('A complete export needs an export id, a SHA-256 fingerprint and a count.');
        }
        $this->connection()->executeStatement(
            'INSERT INTO public.core_location_catalog_state (id, export_id, load_order_fingerprint, game_locations, last_full_export_at)
             VALUES (1, :export, :fingerprint, :count, now())
             ON CONFLICT (id) DO UPDATE SET export_id = EXCLUDED.export_id, load_order_fingerprint = EXCLUDED.load_order_fingerprint,
               game_locations = EXCLUDED.game_locations, last_full_export_at = EXCLUDED.last_full_export_at, updated_at = now()',
            ['export' => $exportId, 'fingerprint' => $fingerprint, 'count' => $gameLocations]
        );
    }

    /**
     * Claims the right to ask the game for a re-export: true when no request was made in the last $seconds, and the claim is
     * stored, so concurrent callers get one true between them.
     */
    public function claimSyncRequest(int $seconds): bool
    {
        $seconds = max(1, $seconds);

        return $this->connection()->fetchOne(
            "INSERT INTO public.core_location_catalog_state AS s (id, sync_requested_at) VALUES (1, now())
             ON CONFLICT (id) DO UPDATE SET sync_requested_at = now(), updated_at = now()
              WHERE s.sync_requested_at IS NULL OR s.sync_requested_at < now() - make_interval(secs => :seconds)
             RETURNING 1",
            ['seconds' => $seconds]
        ) !== false;
    }
}
