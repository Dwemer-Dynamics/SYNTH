// Engine-free Fallout 4 plugin binary reader for the Background Life navmesh graph.
// Reads NAVI.NVMI (navigation map entries), NAVM.NVNM (navmesh edge links), and REFR.XTEL (load door portals)
// directly from ESM/ESP/ESL files in load order off the game thread, using self-contained RFC 1950/1951 inflate.
// Every form is keyed by canonical (plugin index in load order, local FormID), independent of runtime load slots.
#pragma once

#include <atomic>
#include <cstddef>
#include <cstdint>
#include <filesystem>
#include <string>
#include <string_view>
#include <unordered_map>
#include <unordered_set>
#include <vector>

namespace synth::features::bgl {

// Packs a canonical (load-order plugin index, 24-bit local FormID) into a 64-bit sortable key.
[[nodiscard]] constexpr std::uint64_t pack_form_key(std::uint32_t plugin_index, std::uint32_t local_id) noexcept {
    return (static_cast<std::uint64_t>(plugin_index) << 32) | (static_cast<std::uint64_t>(local_id) & 0x00FFFFFFULL);
}

[[nodiscard]] constexpr std::uint32_t form_key_plugin(std::uint64_t key) noexcept {
    return static_cast<std::uint32_t>(key >> 32);
}

[[nodiscard]] constexpr std::uint32_t form_key_local(std::uint64_t key) noexcept {
    return static_cast<std::uint32_t>(key & 0x00FFFFFFULL);
}

class NavmeshLinks final {
public:
    static constexpr std::size_t kMaxPlugins = 4096U;
    static constexpr std::size_t kMaxFileBytes = 512U * 1024U * 1024U;
    static constexpr std::size_t kMaxStoredRecordBytes = 16U * 1024U * 1024U;
    static constexpr std::size_t kMaxInflatedRecordBytes = 32U * 1024U * 1024U;
    static constexpr std::size_t kMaxGroupDepth = 16U;
    static constexpr std::size_t kMaxListEntries = 4096U;
    static constexpr std::size_t kMaxNodes = 100000U;

    struct Plugin final {
        std::string name;
        std::filesystem::path path;
    };

    // One navmesh of the navigation map, as its winning NVMI entry gives it.
    struct NavmeshInfo final {
        std::uint64_t frame{};  // packed (plugin_index, local_id) of worldspace (exterior) or cell (interior)
        bool interior{};
        float x{};
        float y{};
        float z{};
        std::vector<std::uint64_t> links;  // NVMI first adjacency list
        std::vector<std::uint64_t> doors;  // NVMI door reference portals
    };

    struct Result final {
        // Canonical lower-case plugin names in load order; indices match pack_form_key().
        std::vector<std::string> plugins;
        // Winning NVMI entry per navmesh key.
        std::unordered_map<std::uint64_t, NavmeshInfo> navigation;
        // Winning NAVM.NVNM edge links per navmesh key.
        std::unordered_map<std::uint64_t, std::vector<std::uint64_t>> links;
        // Deleted NAVM keys (a later non-deleted NAVM removes the key from this set).
        std::unordered_set<std::uint64_t> deleted;
        // Winning REFR.XTEL door reference -> destination door reference.
        std::unordered_map<std::uint64_t, std::uint64_t> teleports;
        std::size_t plugins_read{};
        std::size_t navmesh_records{};
        std::size_t plugins_failed{};
        std::size_t records_failed{};
        bool stopped{};
    };

    // Validates a Fallout 4 plugin filename (1..254 ASCII printable, no path separators, ends in .esm/.esp/.esl).
    [[nodiscard]] static bool is_valid_plugin_name(std::string_view name) noexcept;

    // Lowercases ASCII letters of a plugin name.
    [[nodiscard]] static std::string lower_name(std::string_view name);

    // Reads NAVI, NAVM, and REFR records from the plugins in load order.
    // Blocks for seconds on large masters; call on a worker thread only.
    [[nodiscard]] static Result read(const std::vector<Plugin>& plugins,
                                     const std::atomic_bool* stop_requested = nullptr);
};

}  // namespace synth::features::bgl
