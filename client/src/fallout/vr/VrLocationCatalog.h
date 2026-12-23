#pragma once

// Fallout 4 VR location catalog export (world.location_catalog) plus 3s baseline diffing for
// location_discovered (context.world_events.discovery.v1) and location_cleared behind [VRContext] LocationCatalog.
//
// Keeps Fallout 4 VR non-ESL compatible: resolves full plugin compile indices only (never 0xFE light-plugin
// indices). Every VR Address Library v1.14.0 ID is verified via REL::Offset2ID at F4SE_PLUGIN_LOAD.

#include "core/location_catalog.hpp"
#include "core/world_event.hpp"

#include <RE/Fallout.h>

#include <atomic>
#include <chrono>
#include <cstdint>
#include <deque>
#include <map>
#include <optional>
#include <set>
#include <vector>

namespace synth::adapters {

class VrLocationCatalog final {
    using Clock = core::SnapshotClock;

public:
    // Called once at F4SE_PLUGIN_LOAD. Verifies every VR Address Library ID used by catalog reads and diffing.
    static void check_mappings();

    [[nodiscard]] static bool mapped() noexcept { return mapped_.load(std::memory_order_acquire); }

    // Game thread: list every named, non-ESL plugin-local BGSLocation in load order.
    [[nodiscard]] static std::vector<core::PluginForm> list();

    // Game thread: read one BGSLocation record for location_catalog export.
    [[nodiscard]] static std::optional<core::CatalogLocation> read(const core::PluginForm& form);

    // Game thread: read ExtraMapMarker::mapMarkerData->flags bit 1 ("can travel to").
    [[nodiscard]] static std::optional<bool> marker_discovered(RE::TESObjectREFR* reference);

    // Reset discovery and cleared baselines on load, session retirement or opt-out.
    void reset() noexcept;

    // Game pump: 10s post-load settle + 3s baseline diffing for location_discovered and location_cleared.
    void poll_events(Clock::time_point now, std::vector<core::WorldEvent>& out,
                     bool discovery_granted, bool cleared_granted);

private:
    struct Marker final {
        std::uint32_t location{};
        bool known{};
    };

    static constexpr auto settle = std::chrono::seconds{10};
    static constexpr auto interval = std::chrono::seconds{3};

    void take_baseline();
    void read_diff(Clock::time_point now, bool discovery_granted, bool cleared_granted);
    static std::optional<bool> marker_state(std::uint32_t reference);

    static inline std::atomic_bool mapped_{};

    std::map<std::uint32_t, Marker> markers_;
    std::set<std::uint32_t> cleared_;
    std::deque<core::WorldEvent> pending_;
    bool settled_{};
    bool have_baseline_{};
    Clock::time_point next_read_{};
};

}  // namespace synth::adapters
