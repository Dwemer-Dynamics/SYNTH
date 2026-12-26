// Engine-free Background Life terrain tile cache, batch uploader, and background worker service.
// Extracts Fallout 4 terrain LOD tiles from BA2 archives / loose files off the game thread,
// caches JPEGs under Data\PrismaUI_F4\views\SYNTH\cache\terrain\<map-id>\<L>.<X>.<Y>.<sig16>.jpg,
// writes a local index.json for in-game life_map.js, and uploads batches of 8 tiles to
// POST /api/v1/bgl/map-tiles.
#pragma once

#include "features/bgl/Fo4Ba2Reader.h"
#include "features/bgl/TerrainTileBuilder.h"
#include "net/http.hpp"

#include <atomic>
#include <cstddef>
#include <cstdint>
#include <filesystem>
#include <mutex>
#include <optional>
#include <span>
#include <string>
#include <string_view>
#include <thread>
#include <unordered_set>
#include <utility>
#include <vector>

namespace synth::features::bgl {

inline constexpr std::size_t kMapTileUploadBatch = 8U;
inline constexpr std::size_t kMapTileIndexFlushStride = 64U;
inline constexpr std::size_t kMapTileMaxBytes = 262144U;
inline constexpr std::size_t kMapTileUploadMaxBodyBytes = 3145728U;

struct MapIdentity final {
    std::string map_id;
    std::string editor_id;
    std::string plugin;
    std::string baseid;
    int default_grid_x{};
    int default_grid_y{};
};

struct CachedTileInfo final {
    int level{};
    int x{};
    int y{};
    std::string sig;
    std::string filename;
    std::filesystem::path path;
};

struct UploadTilePayload final {
    int level{};
    int x{};
    int y{};
    std::string sig;
    std::vector<std::uint8_t> jpeg;
};

struct UploadBatchResult final {
    bool ok{};
    int http_status{};
    std::size_t stored{};
    std::size_t unchanged{};
    std::size_t refused{};
    bool unknown_map{};
    std::string error;
};

struct ExtractSummary final {
    std::string editor_id;
    std::string map_id;
    std::optional<WorldLodSettings> lod;
    std::size_t total_found{};
    std::size_t built{};
    std::size_t cached{};
    std::size_t failed{};
    std::uint64_t bytes_written{};
    std::vector<CachedTileInfo> tiles;
};

struct MapTileBuildProgress final {
    bool running{};
    bool completed_once{};
    std::string current_map;
    std::size_t total{};
    std::size_t done{};
    std::size_t ready{};
    std::size_t cached{};
    std::size_t missing{};
    std::size_t uploaded{};
    std::size_t refused{};
    std::string message;
};

// Maps a Fallout 4 worldspace editor ID (e.g. Commonwealth, DLC03FarHarbor, NukaWorld) or map id to canonical metadata.
[[nodiscard]] MapIdentity resolve_map_identity(std::string_view id_or_editor_id);

// Returns the default Fallout 4 .LOD grid origin (x0, y0) for a map id or editor id.
[[nodiscard]] std::pair<int, int> default_grid_origin(std::string_view map_id);

// Parses a cached tile file name "<level>.<x>.<y>.<sig16>.jpg".
[[nodiscard]] bool parse_cached_tile_filename(std::string_view filename, int& level, int& x, int& y, std::string& sig);

// Builds the JSON payload for POST /api/v1/bgl/map-tiles (at most kMapTileUploadBatch tiles).
[[nodiscard]] std::string build_map_tiles_upload_json(const MapIdentity& identity,
                                                      std::span<const UploadTilePayload> tiles);

// Sends one batch (<= 8 tiles) to POST /api/v1/bgl/map-tiles via the given HTTP transport.
[[nodiscard]] UploadBatchResult upload_map_tiles_batch(client::IHttpTransport& transport,
                                                       const MapIdentity& identity,
                                                       std::span<const UploadTilePayload> tiles,
                                                       const client::Cancelled& cancelled = {});

// Lists valid cached tile JPEGs under a map's cache folder, sorted coarse-to-fine (32 -> 16 -> 8 -> 4).
[[nodiscard]] std::vector<CachedTileInfo> scan_cached_tiles_dir(const std::filesystem::path& terrain_map_dir,
                                                                std::size_t max_tiles = 4000U);

// Writes terrain_map_dir/index.json atomically for in-game PrismaUI life_map.js discovery.
[[nodiscard]] bool write_cached_tiles_index(const std::filesystem::path& terrain_map_dir,
                                            std::span<const CachedTileInfo> tiles);

// Synchronously extracts terrain LOD tiles for one worldspace into out_dir (for tests, CLI verification, and worker).
[[nodiscard]] ExtractSummary extract_world_tiles_to_dir(const DataArchiveIndex& index,
                                                        std::string_view editor_id,
                                                        const std::filesystem::path& out_dir,
                                                        std::span<const int> levels,
                                                        std::size_t max_tiles = 0U);

// Cached process-wide reader for LODSettings\<editor_id>.LOD (scans Data\ once, thread-safe).
[[nodiscard]] std::optional<WorldLodSettings> read_world_lod_cached(std::string_view editor_id,
                                                                    const std::filesystem::path& data_dir = {});

// Resolves default Fallout 4 Data\ directory and PrismaUI terrain cache root.
[[nodiscard]] std::filesystem::path default_data_directory();
[[nodiscard]] std::filesystem::path default_terrain_cache_root(const std::filesystem::path& data_dir);

// Shared background service managing off-thread extraction, local PrismaUI caching, and server upload.
class BglMapTileService final {
public:
    static BglMapTileService& instance();

    // Starts a background build & upload pass once per process (levels 32, 16, 8 first, then 4).
    void start_auto_background();

    // Starts an explicit background build & upload pass (for "Build Map Tiles" or a specific map).
    void start_build(std::string map_id = {}, bool include_level4 = true, std::string server_base_url = {});

    // Signals any running background build to stop promptly.
    void stop();

    // Thread-safe progress snapshot for UI status display.
    [[nodiscard]] MapTileBuildProgress progress() const;

    // Lists cached tiles for one map id from the local PrismaUI cache folder.
    [[nodiscard]] std::vector<CachedTileInfo> list_cached_tiles(std::string_view map_id,
                                                                std::size_t max_tiles = 4000U) const;

    // Returns the configured server tile endpoint base URL for a map (e.g. http://127.0.0.1:8110/synth/api/v1/bgl/map-tile/commonwealth/),
    // or empty if no allowed server URL is configured.
    [[nodiscard]] std::string server_tile_base(std::string_view map_id) const;

private:
    BglMapTileService() = default;
    ~BglMapTileService();

    void worker_main(std::string map_id, bool include_level4, std::string server_base_url);
    void update_progress(const MapTileBuildProgress& next);
    [[nodiscard]] std::string resolve_server_base_url(const std::filesystem::path& data_dir,
                                                        const std::string& explicit_url) const;

    mutable std::mutex mutex_;
    MapTileBuildProgress progress_;
    std::atomic_bool stop_requested_{false};
    std::atomic_bool auto_started_{false};
    std::unordered_set<std::string> uploaded_keys_;
    std::thread worker_;
};

}  // namespace synth::features::bgl
