<?php
declare(strict_types=1);

namespace Synth\Managers\LocationManager;

use Synth\Core\DbManager\Dao\LocationCatalogStateDao;
use Synth\Core\DbManager\Dao\LocationDao;
use Synth\Core\DbManager\Dao\LocationStateDao;
use Synth\Core\DbManager\Dao\PluginsDao;
use Synth\Core\DbManager\Dao\WorldspaceDao;
use Synth\Core\Entities\System\Location;
use Synth\Managers\Notification\NotifyPublisher;

// LocationStore: writes one shape-valid `location_catalog` request (batch or first-entry upsert) into the catalog
// (docs/LOCATION-CATALOG.md, section 4) and answers whether the game should export again.
//
// Trust: the event is untrusted game data. Identity is plugin-local and must name a plugin the session's own init manifest
// loaded (core_plugins); anything else is refused (`unknown_plugin`) or, for a marker, skipped. A light (ESL) plugin owns
// only 12 local bits. Names, keywords and editor IDs are stored as data and only ever reach a prompt as quoted values.
// State (cleared, discovered) is written only for the playthrough the session is bound to, never the one the payload names.
//
// Idempotency: every record is a keyed upsert with a hash of its normalized content, so a replayed batch changes nothing
// (`unchanged`); parents, regions and positions are recomputed over the whole catalog after a batch that changed a record,
// so arrival order never matters. One request is one database transaction, database-only.

final class LocationStore
{
    // The in-session sync hint is sent at most this often, whatever the number of sessions or first entries.
    public const SYNC_HINT_SECONDS = 600;
    public const HINT_TOPIC = 'location_catalog.sync_requested';

    public function __construct(private readonly object $db) {}

    /**
     * Stores the request and returns the acknowledgement counts. Null when the request's session is not the active generation
     * of an initialized session (nothing is written).
     *
     * @return array{received: int, valid: int, markers: int, refused: list<array{index: int, reason: string}>, inserted: int, updated: int, unchanged: int, skipped_markers: int, final: bool}|null
     */
    public function store(array $event): ?array
    {
        $sessionId = (string) ($event['session_id'] ?? '');
        $payload = $event['payload'];
        $review = LocationCatalog::review($payload);
        $refused = [];
        foreach ($review['refused'] as $refusal) $refused[$refusal['index']] = $refusal['reason'];

        $summary = ['inserted' => 0, 'updated' => 0, 'unchanged' => 0, 'skipped_markers' => 0, 'markers' => 0];
        $final = $payload['mode'] === 'batch' && $payload['final'] === true;

        $this->begin();
        try {
            $session = Location::lockCatalogSession($this->db, $sessionId);
            if ($session === null || $session['state'] !== 'active' || (int) $session['active_generation'] !== (int) ($event['generation'] ?? -1)) {
                $this->rollback();

                return null;
            }
            $playthrough = $session['playthrough_id'];
            $statePlaythrough = $playthrough !== null && $playthrough === $payload['playthrough_id'] ? $playthrough : null;

            Location::lockCatalogWriter($this->db);
            $plugins = $this->loadedPlugins();
            $accepted = [];
            foreach ($payload['locations'] as $index => $location) {
                if (isset($refused[$index])) continue;
                $reason = $this->refIssue($location['ref'], $plugins);
                if ($reason !== null) { $refused[$index] = $reason; continue; }
                $accepted[$index] = $location;
            }
            foreach ($accepted as $location) {
                $outcome = $this->storeOne($location, $plugins, $statePlaythrough, $summary);
                $summary[$outcome]++;
            }
            if ($summary['inserted'] + $summary['updated'] > 0) $this->recompute();
            if ($final) {
                LocationCatalogStateDao::current($this->db)->recordFullExport((string) $payload['export_id'],
                    self::fingerprint(array_keys($plugins)), LocationDao::current($this->db)->countGame());
            }
            $this->commit();
        } catch (\Throwable $error) {
            $this->rollback();
            throw $error;
        }
        ksort($refused);
        $list = [];
        foreach ($refused as $index => $reason) $list[] = ['index' => $index, 'reason' => $reason];

        return ['received' => $review['received'], 'valid' => $review['received'] - count($list), 'markers' => $summary['markers'],
            'refused' => $list, 'inserted' => $summary['inserted'], 'updated' => $summary['updated'], 'unchanged' => $summary['unchanged'],
            'skipped_markers' => $summary['skipped_markers'], 'final' => $final];
    }

    /**
     * Whether the game should export its locations again, judged against the plugin names of the init that asks.
     *   empty               no game location is stored
     *   never_exported      some are (first-entry upserts) but no export reached its final batch
     *   load_order_changed  the plugins differ from those of the last complete export
     * Without plugin names the load order is unknown, so only the first two can be said.
     *
     * @param list<string> $pluginNames
     * @return array{needs_sync: bool, reason: ?string}
     */
    public function syncStatus(array $pluginNames): array
    {
        $count = LocationDao::current($this->db)->countGame();
        $state = LocationCatalogStateDao::current($this->db)->row();
        $reason = null;
        if ($count === 0) {
            $reason = 'empty';
        } elseif ($state === null || $state['last_full_export_at'] === null) {
            $reason = 'never_exported';
        } elseif ($pluginNames !== [] && $state['load_order_fingerprint'] !== null
            && !hash_equals($state['load_order_fingerprint'], self::fingerprint($pluginNames))) {
            $reason = 'load_order_changed';
        }

        return ['needs_sync' => $reason !== null, 'reason' => $reason];
    }

    /**
     * The sync verdict against the plugins of the latest init manifest (core_plugins), for a reader that has no init of its own,
     * such as the Locations page.
     *
     * @return array{needs_sync: bool, reason: ?string}
     */
    public function syncStatusNow(): array
    {
        return $this->syncStatus(array_keys($this->loadedPlugins()));
    }

    /**
     * After a first-entry upsert: when the catalog still needs a sync, wake the connected game once (throttled across sessions)
     * so it exports without polling. Best effort; true when a hint was sent.
     */
    public function requestSyncIfNeeded(): bool
    {
        $status = $this->syncStatusNow();
        if (!$status['needs_sync'] || !LocationCatalogStateDao::current($this->db)->claimSyncRequest(self::SYNC_HINT_SECONDS)) return false;

        return NotifyPublisher::publish(self::HINT_TOPIC);
    }

    /**
     * The fingerprint of a set of loaded plugins: SHA-256 of their sorted, lower-cased, unique names, one per line. Rows are
     * keyed by plugin and local FormID, so only which plugins are loaded matters, not their order.
     *
     * @param list<string> $pluginNames
     */
    public static function fingerprint(array $pluginNames): string
    {
        $names = array_values(array_unique(array_map('strtolower', $pluginNames)));
        sort($names, SORT_STRING);

        return hash('sha256', implode("\n", $names));
    }

    /** @return array<string, bool> lower-cased plugin name => is light, from this session's init manifest */
    private function loadedPlugins(): array
    {
        $plugins = [];
        foreach (PluginsDao::current($this->db)->signatureRows() as $row) {
            $light = $row['is_light'];
            $plugins[strtolower((string) $row['plugin_name'])] = $light === true || $light === 't' || $light === 1 || $light === '1';
        }

        return $plugins;
    }

    /** Why a plugin-local reference cannot be stored, or null. @param array<string, bool> $plugins */
    private function refIssue(array $ref, array $plugins): ?string
    {
        $plugin = strtolower($ref['origin_plugin']);
        if (!array_key_exists($plugin, $plugins)) return 'unknown_plugin';
        if ($plugins[$plugin] && hexdec(substr($ref['local_form_id'], 2)) > 0xFFF) return 'invalid_light_form';

        return null;
    }

    /** @return array{plugin: string, baseid: int} */
    private static function key(array $ref): array
    {
        return ['plugin' => strtolower($ref['origin_plugin']), 'baseid' => (int) hexdec(substr($ref['local_form_id'], 2))];
    }

    /**
     * Stores one record, its worldspaces and markers, and the session playthrough's state, and says what happened to it.
     *
     * @param array<string, bool> $plugins
     * @param array<string, int> $summary
     * @return 'inserted'|'updated'|'unchanged'
     */
    private function storeOne(array $location, array $plugins, ?string $playthrough, array &$summary): string
    {
        $locations = LocationDao::current($this->db);
        $key = self::key($location['ref']);
        $markers = [];
        foreach ($location['markers'] as $marker) {
            if ($this->refIssue($marker['ref'], $plugins) !== null
                || (isset($marker['cell_ref']) && $this->refIssue($marker['cell_ref'], $plugins) !== null)
                || (isset($marker['worldspace']) && $this->refIssue($marker['worldspace']['ref'], $plugins) !== null)) {
                $summary['skipped_markers']++;
                continue;
            }
            $markers[] = $marker;
        }
        $summary['markers'] += count($markers);
        $parent = isset($location['parent_ref']) && $this->refIssue($location['parent_ref'], $plugins) === null ? self::key($location['parent_ref']) : null;
        $keywords = array_values($location['keywords']);
        $hasWorkshop = false;
        foreach ($markers as $marker) if ($marker['type'] === 'workshop') $hasWorkshop = true;
        $sha = self::recordHash($key, $location, $parent, $keywords, $markers);

        $known = $locations->refState($key['plugin'], $key['baseid']);
        $outcome = $known === null ? 'inserted' : 'updated';
        $locationId = $known['location_id'] ?? null;
        if ($known !== null && $known['sha'] === $sha) {
            $outcome = 'unchanged';
        } else {
            $locationId = $locations->upsert(['plugin' => $key['plugin'], 'baseid' => $key['baseid'], 'name' => $location['name'],
                'editor_id' => $location['editor_id'] ?? null, 'parent_plugin' => $parent['plugin'] ?? null, 'parent_baseid' => $parent['baseid'] ?? null,
                'keywords' => $keywords, 'tags' => LocationTags::fromKeywords($keywords, $hasWorkshop), 'last_catalog_sha256' => $sha]);
            $rows = [];
            foreach ($markers as $marker) {
                $ref = self::key($marker['ref']);
                $cell = isset($marker['cell_ref']) ? self::key($marker['cell_ref']) : null;
                $rows[] = ['marker_type' => $marker['type'], 'plugin' => $ref['plugin'], 'baseid' => $ref['baseid'],
                    'cell_plugin' => $cell['plugin'] ?? null, 'cell_baseid' => $cell['baseid'] ?? null, 'interior' => $marker['interior'],
                    'worldspace_id' => isset($marker['worldspace']) ? $this->storeWorldspace($marker['worldspace'], $plugins) : null,
                    'x' => (float) $marker['position']['x'], 'y' => (float) $marker['position']['y'], 'z' => (float) $marker['position']['z'],
                    'disabled' => $marker['disabled']];
            }
            $locations->replaceMarkers($locationId, $rows);
        }
        if ($playthrough !== null && (array_key_exists('cleared', $location) || array_key_exists('discovered', $location))) {
            LocationStateDao::current($this->db)->observe($playthrough, (int) $locationId, $location['cleared'] ?? null, $location['discovered'] ?? null);
        }

        return $outcome;
    }

    /** Stores a marker's worldspace (and a bare row for its parent) and returns its id. @param array<string, bool> $plugins */
    private function storeWorldspace(array $worldspace, array $plugins): int
    {
        $dao = WorldspaceDao::current($this->db);
        $parentId = null;
        if (isset($worldspace['parent_ref']) && $this->refIssue($worldspace['parent_ref'], $plugins) === null) {
            $parentId = $dao->upsert(self::key($worldspace['parent_ref']));
        }
        $key = self::key($worldspace['ref']);
        $id = $dao->upsert($key + ['editor_id' => $worldspace['editor_id'] ?? null, 'name' => $worldspace['name'] ?? null,
            'parent_worldspace_id' => $parentId]);
        // A worldspace that shows its parent's map uses the parent's coordinates; any other one is its own map.
        $dao->setMap($id, $worldspace['uses_parent_map'] && $parentId !== null && $parentId !== $id ? $parentId : $id);

        return $id;
    }

    /** Recomputes map worldspaces, parents, regions and positions over the whole catalog; returns how many locations changed. */
    private function recompute(): int
    {
        $worldspaces = WorldspaceDao::current($this->db);
        $links = $worldspaces->linkRows();
        $maps = LocationPositionResolver::mapWorldspaces($links);
        foreach ($links as $link) {
            $id = $link['worldspace_id'];
            // Keep a pending edge until the chain resolves. Self would erase the sharing flag on unchanged replay.
            $map = $maps[$id] ?? $link['parent_worldspace_id'];
            if ($map !== null && $map !== $link['map_worldspace_id']) $worldspaces->setMap($id, $map);
        }
        $locations = LocationDao::current($this->db);
        $changes = LocationPositionResolver::compute($locations->computeRows(), $locations->markersByLocation(), $maps);
        foreach ($changes as $id => $computed) {
            $locations->updateComputed($id, $computed['parent_location_id'], $computed['region_location_id'], $computed['map_worldspace_id'],
                $computed['map_x'], $computed['map_y'], $computed['position_source']);
        }

        return count($changes);
    }

    /** SHA-256 of the normalized record (identity, text, parent, keywords, markers); save-dependent state is not part of it. */
    private static function recordHash(array $key, array $location, ?array $parent, array $keywords, array $markers): string
    {
        $normalized = [];
        foreach ($markers as $marker) {
            $world = null;
            if (isset($marker['worldspace'])) {
                $world = [self::key($marker['worldspace']['ref']), $marker['worldspace']['editor_id'] ?? null, $marker['worldspace']['name'] ?? null,
                    isset($marker['worldspace']['parent_ref']) ? self::key($marker['worldspace']['parent_ref']) : null, $marker['worldspace']['uses_parent_map']];
            }
            $normalized[] = [$marker['type'], self::key($marker['ref']), isset($marker['cell_ref']) ? self::key($marker['cell_ref']) : null,
                $marker['interior'], $world, [(float) $marker['position']['x'], (float) $marker['position']['y'], (float) $marker['position']['z']], $marker['disabled']];
        }
        usort($normalized, static fn(array $a, array $b): int => strcmp(json_encode($a), json_encode($b)));

        return hash('sha256', json_encode([$key, $location['name'], $location['editor_id'] ?? null, $parent, $keywords, $normalized],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR));
    }

    private function begin(): void
    {
        if (!$this->db->isTransactionIdle() || (new \Synth\Core\DbManager\Dao\SessionTransactionDao($this->db))->begin() === false)
            throw new \RuntimeException('location_catalog_transaction_unavailable');
    }

    // PostgreSQL can answer COMMIT with ROLLBACK on an aborted transaction.
    private function commit(): void
    {
        if (!(new \Synth\Core\DbManager\Dao\SessionTransactionDao($this->db))->commitAttested()) throw new \RuntimeException('location_catalog_commit_failed');
    }

    private function rollback(): void
    {
        (new \Synth\Core\DbManager\Dao\SessionTransactionDao($this->db))->rollback();
    }
}
