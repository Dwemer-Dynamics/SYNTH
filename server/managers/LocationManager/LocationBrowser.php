<?php
declare(strict_types=1);

namespace Synth\Managers\LocationManager;

use Synth\Core\DbManager\Dao\LocationCatalogStateDao;
use Synth\Core\DbManager\Dao\LocationDao;

// LocationBrowser: the reads of the Locations page (/ui/configuration?tab=locations, api/v1/locations/catalog). Read only: the
// catalog changes only through the game's export (LocationStore), so nothing here writes.
//
// Cleared and discovered are save-dependent and stored per playthrough. The page names the playthrough to judge them for; without
// one it uses the playthrough whose state changed last, so a fresh page shows the game being played.

final class LocationBrowser
{
    public function __construct(private readonly object $db) {}

    /**
     * One page of locations with the filter choices and the catalog's sync state.
     *
     * @param array{q?: string, worldspace?: int, region?: int, tag?: string, state?: string, playthrough?: ?string} $filters
     * @return array<string, mixed>
     */
    public function page(array $filters, int $limit, int $offset): array
    {
        $dao = LocationDao::current($this->db);
        $choices = $dao->browseChoices();
        $filters['playthrough'] = $this->playthrough($filters['playthrough'] ?? null, $choices['playthroughs']);

        return ['playthrough_id' => $filters['playthrough'], 'limit' => $limit, 'offset' => $offset]
            + $dao->browse($filters, $limit, $offset) + $choices + ['sync' => $this->sync()];
    }

    /**
     * One location for the record view, or null when the catalog does not hold it.
     *
     * @return array<string, mixed>|null
     */
    public function place(int $locationId, ?string $playthroughId): ?array
    {
        $dao = LocationDao::current($this->db);
        $playthroughId = $this->playthrough($playthroughId, $dao->browseChoices()['playthroughs']);
        $item = $dao->place($locationId, $playthroughId);

        return $item === null ? null : ['playthrough_id' => $playthroughId, 'item' => $item];
    }

    /**
     * The catalog's sync state: game location count, the last complete export, the last time the server asked the game to export,
     * and the verdict the next init would get against the plugins of the latest init manifest.
     *
     * @return array<string, mixed>
     */
    public function sync(): array
    {
        $state = LocationCatalogStateDao::current($this->db)->row();

        return ['game_locations' => LocationDao::current($this->db)->countGame(),
            'last_full_export_at' => $state['last_full_export_at'] ?? null,
            'exported_locations' => $state === null || $state['last_full_export_at'] === null ? null : $state['game_locations'],
            'sync_requested_at' => $state['sync_requested_at'] ?? null]
            + (new LocationStore($this->db))->syncStatusNow();
    }

    /**
     * The asked playthrough, or the one whose state changed last; null when no playthrough recorded any state.
     *
     * @param list<array{playthrough_id: string}> $known
     */
    private function playthrough(?string $asked, array $known): ?string
    {
        if ($asked !== null && $asked !== '') {
            return $asked;
        }

        return $known[0]['playthrough_id'] ?? null;
    }
}
