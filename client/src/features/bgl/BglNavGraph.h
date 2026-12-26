// Background Life navmesh graph builder, disk cache, HTTP uploader, and worker service.
// Reads Fallout 4 plugin files (NAVI/NAVM/REFR) off the game thread via NavmeshLinks, builds the deterministic
// navmesh graph on the canonical frame contract ({plugin, local, interior}), caches it in the F4SE log directory,
// checks its signature with POST /api/v1/bgl/nav-graph (X-Synth-Request: bgl-nav-graph), and uploads when missing.
#pragma once

#include "features/bgl/NavmeshLinks.h"
#include "net/http.hpp"

#include <atomic>
#include <condition_variable>
#include <cstddef>
#include <cstdint>
#include <filesystem>
#include <functional>
#include <mutex>
#include <optional>
#include <string>
#include <string_view>
#include <thread>
#include <vector>

namespace synth::features::bgl {

struct NavmeshNode final {
    std::uint64_t id{};     // pack_form_key(plugin_index, local_id)
    std::uint64_t frame{};  // pack_form_key(frame_plugin_index, frame_local_id)
    bool interior{};
    float x{};
    float y{};
    float z{};
    std::vector<std::uint64_t> links;
    std::vector<std::uint64_t> doors;
};

struct NavmeshGraphData final {
    std::vector<std::string> plugins;
    std::vector<NavmeshNode> nodes;
    std::size_t door_links{};
};

struct BuiltNavGraph final {
    std::string signature;  // 16 lowercase hex digits (FNV-1a 64-bit)
    std::string body;       // JSON body for POST /api/v1/bgl/nav-graph
    std::size_t node_count{};
    std::size_t frame_count{};
    std::size_t edge_count{};
    std::size_t door_edge_count{};
    std::size_t dangling_links{};
    std::size_t components{};
    std::size_t largest_component{};
    std::size_t commonwealth_nodes{};
    std::size_t commonwealth_largest{};
};

struct NavGraphCheckResult final {
    bool ok{};
    bool known{};
    int http_status{};
    std::string error;
};

struct NavGraphUploadResult final {
    bool ok{};
    bool known{};
    bool uploaded{};
    int http_status{};
    std::size_t nodes{};
    std::size_t edges{};
    std::string error;
};

class BglNavGraph final {
public:
    static constexpr std::string_view kUploadPath = "/api/v1/bgl/nav-graph";
    static constexpr std::string_view kRequestMarker = "bgl-nav-graph";
    static constexpr std::string_view kCacheFileName = "synth_navmesh_links.bin";
    static constexpr std::uint32_t kCacheVersion = 2U;
    static constexpr std::size_t kMaxNodes = 100000U;
    static constexpr std::size_t kMaxEdges = 400000U;
    static constexpr std::size_t kMaxFrames = 20000U;
    static constexpr std::size_t kMaxPlugins = 4096U;
    static constexpr std::size_t kMaxBodyBytes = 8388608U;
    static constexpr std::uint32_t kCommonwealthLocalId = 0x0000003CU;

    using LogCallback = std::function<void(std::string_view)>;

    static BglNavGraph& instance();

    // Pure helpers (unit-tested directly without game runtime).
    [[nodiscard]] static std::uint64_t fnv1a_64(std::string_view text,
                                                std::uint64_t seed = 0xcbf29ce484222325ULL) noexcept;
    [[nodiscard]] static std::string format_hex64(std::uint64_t value);
    [[nodiscard]] static std::string compute_cache_key(const std::vector<std::string>& plugin_names,
                                                       const std::vector<std::filesystem::path>& plugin_paths);
    [[nodiscard]] static std::optional<NavmeshGraphData> read_cache(const std::filesystem::path& file,
                                                                    std::uint64_t key_hash);
    [[nodiscard]] static bool write_cache(const std::filesystem::path& file,
                                          std::uint64_t key_hash,
                                          const NavmeshGraphData& data,
                                          std::string* error_out = nullptr);
    [[nodiscard]] static NavmeshGraphData assemble(const NavmeshLinks::Result& parsed);
    [[nodiscard]] static std::optional<BuiltNavGraph> build(const NavmeshGraphData& data);

    [[nodiscard]] static NavGraphCheckResult check_remote(client::IHttpTransport& transport,
                                                          std::string_view signature,
                                                          const client::Cancelled& cancelled = {});
    [[nodiscard]] static NavGraphUploadResult upload_remote(client::IHttpTransport& transport,
                                                            const BuiltNavGraph& graph,
                                                            const client::Cancelled& cancelled = {});
    [[nodiscard]] static NavGraphUploadResult sync_remote(client::IHttpTransport& transport,
                                                          const BuiltNavGraph& graph,
                                                          const client::Cancelled& cancelled = {});

    // Starts the off-thread navmesh reader and graph builder once per process (game thread safe, non-blocking).
    void start(std::vector<std::string> plugin_names,
               std::filesystem::path data_dir,
               std::optional<std::filesystem::path> cache_file = std::nullopt,
               LogCallback logger = {});

    // Any thread: notifies the worker that a compatible server handshake completed.
    void on_server_ready(std::string server_base_url, std::uint32_t connect_timeout_ms = 3000U);

    // Signals the worker to stop and joins it cleanly before DLL unload.
    void stop();

private:
    BglNavGraph() = default;
    ~BglNavGraph();

    struct StartInput final {
        std::vector<std::string> plugin_names;
        std::vector<std::filesystem::path> plugin_paths;
        std::optional<std::filesystem::path> cache_file;
        LogCallback logger;
    };

    void worker_main(StartInput input);
    void log_line(const LogCallback& logger, std::string_view message) const;

    std::mutex mutex_;
    std::condition_variable wake_;
    bool started_{false};
    bool stopping_{false};
    std::atomic_bool stop_requested_{false};
    std::uint64_t server_ready_epoch_{0};
    std::string server_base_url_;
    std::uint32_t server_connect_timeout_ms_{3000U};
    std::thread worker_;
};

}  // namespace synth::features::bgl
