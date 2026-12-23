#pragma once

#include "fallout/detail/runtime_base.hpp"

#include <atomic>
#include <functional>
#include <optional>
#include <utility>
#include <vector>

namespace synth::adapters {

class VrFalloutRuntime final : public detail::RuntimeBase {
public:
    VrFalloutRuntime(detail::CapturePump capture_pump,
                     detail::PresentationPump presentation_pump,
                     detail::ActionPump action_pump)
        : RuntimeBase{vr_descriptor, std::move(capture_pump), std::move(presentation_pump),
                      std::move(action_pump)} {}

    void set_orders_pump(std::function<bool()> ready) {
        assert_game_thread();
        orders_ = std::move(ready);
    }
    [[nodiscard]] bool orders_ready() const noexcept override {
        try { return is_game_thread() && orders_ && orders_(); } catch (...) { return false; }
    }
    using NpcTravelPump = std::function<std::optional<NpcTravel::Start>(const NpcTravel::Request&)>;
    void set_npc_travel_pump(NpcTravelPump travel) {
        assert_game_thread();
        npc_travel_ = std::move(travel);
    }
    [[nodiscard]] std::optional<NpcTravel::Start> start_npc_travel(const NpcTravel::Request& request) override {
        assert_game_thread();
        return npc_travel_ ? npc_travel_(request) : std::nullopt;
    }

    // VR location catalog reader (fallout/vr/VrLocationCatalog). Without it the export stays unavailable.
    using CatalogListPump = std::function<std::vector<core::PluginForm>()>;
    using CatalogReadPump = std::function<std::optional<core::CatalogLocation>(const core::PluginForm&)>;
    void set_location_catalog_pumps(CatalogListPump list, CatalogReadPump read) {
        assert_game_thread();
        catalog_list_ = std::move(list);
        catalog_read_ = std::move(read);
        catalog_available_.store(catalog_list_ && catalog_read_, std::memory_order_release);
    }
    [[nodiscard]] bool location_catalog_available() const noexcept override {
        return catalog_available_.load(std::memory_order_acquire);
    }
    [[nodiscard]] std::vector<core::PluginForm> list_catalog_locations() override {
        assert_game_thread();
        return catalog_list_ ? catalog_list_() : std::vector<core::PluginForm>{};
    }
    [[nodiscard]] std::optional<core::CatalogLocation> read_catalog_location(const core::PluginForm& form) override {
        assert_game_thread();
        return catalog_read_ ? catalog_read_(form) : std::nullopt;
    }

    // VR NPC perception reader (fallout/vr/VrPerceptionScan). Without it no scan is answered.
    using PerceptionPump = std::function<std::optional<NpcPerception::Scan>(std::uint32_t)>;
    void set_perception_pump(PerceptionPump scan) {
        assert_game_thread();
        perception_ = std::move(scan);
    }
    [[nodiscard]] std::optional<NpcPerception::Scan> scan_perception(std::uint32_t form_id) override {
        assert_game_thread();
        return perception_ ? perception_(form_id) : std::nullopt;
    }

private:
    std::function<bool()> orders_;
    NpcTravelPump npc_travel_;
    CatalogListPump catalog_list_;
    CatalogReadPump catalog_read_;
    PerceptionPump perception_;
    std::atomic_bool catalog_available_{};
};

}  // namespace synth::adapters
