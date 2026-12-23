#pragma once

#if !defined(SYNTH_WITH_F4SEVR)

#include "fallout/flat/flat_location_catalog.hpp"
#include "core/world_event.hpp"

#include <RE/Fallout.h>

#include <chrono>
#include <cstdint>
#include <deque>
#include <map>
#include <string_view>
#include <utility>
#include <vector>

namespace synth::adapters {

using namespace std::literals;

// Flat-only observer for location_discovered (context.world_events.discovery.v1): a place on the map the player found.
// No pinned event source reports a discovery, so this diffs the map markers' "can travel to" flag, on the game pump:
//
// - settle after a reset or a loading screen, every named plugin location's map marker is listed: its MapMarkerRefType
//   special references, then its worldLocMarker unless another location already owns that marker.
// - Every interval the markers not discovered yet are read again. A location whose marker turned becomes one event.
// - A marker the game has not loaded is unknown: it only gets a baseline once it can be read, so it never reports late.
// - More than world_event_capacity in one read is a console command or a mod, not the player: it is only remembered.
//
// Never compiled for VR.
class FlatDiscoveryEvents final {
public:
    // Not granted, turned off, a new save or session retirement: forget the baseline and anything waiting.
    static void reset() noexcept {
        markers_.clear();
        pending_.clear();
        settled_ = false;
        have_baseline_ = false;
    }

    // Game pump only, after the server's discovery_events grant. Appends at most the free room of the batch.
    static void poll(core::SnapshotClock::time_point now, std::vector<core::WorldEvent>& out) {
        auto* ui = RE::UI::GetSingleton();
        if (!ui) return;
        // A load moves to another save: wait settle past it, then take a fresh baseline.
        if (!settled_ || ui->GetMenuOpen("LoadingMenu"sv)) {
            markers_.clear();
            pending_.clear();
            settled_ = true;
            have_baseline_ = false;
            next_read_ = now + settle;
        }
        if (now >= next_read_) {
            next_read_ = now + interval;
            if (!have_baseline_) {
                list_markers();
                have_baseline_ = true;
            } else {
                read_markers(now);
            }
        }
        while (!pending_.empty() && out.size() < core::world_event_capacity) {
            out.push_back(std::move(pending_.front()));
            pending_.pop_front();
        }
    }

private:
    static constexpr auto settle = 10s;
    static constexpr auto interval = 3s;
    struct Marker final {
        std::uint32_t location{};
        bool known{};  // Read at least once since the baseline.
    };

    // Lists the markers the player has not discovered, by reference FormID, each with the location it belongs to.
    static void list_markers() {
        auto* handler = RE::TESDataHandler::GetSingleton();
        if (!handler) return;
        std::map<std::uint32_t, std::uint32_t> owners;
        std::vector<std::pair<std::uint32_t, std::uint32_t>> world_markers;
        for (auto* location : handler->GetFormArray<RE::BGSLocation>()) {
            const auto* name = location ? location->GetFullName() : nullptr;
            if (!name || *name == '\0' || location->IsCreated() || location->IsDeleted()) continue;
            for (const auto& special : location->specialRefs)
                if (special.type && std::string_view{special.type->formEditorID.c_str()} == "MapMarkerRefType"sv)
                    owners.emplace(special.refData.refID, location->GetFormID());
            if (const auto world = location->worldLocMarker.get())
                world_markers.emplace_back(world->GetFormID(), location->GetFormID());
        }
        for (const auto& [marker, location] : world_markers) owners.emplace(marker, location);
        for (const auto& [marker, location] : owners) {
            const auto discovered = marker_state(marker);
            if (!discovered.value_or(false)) markers_.emplace(marker, Marker{location, discovered.has_value()});
        }
        REX::INFO("SYNTH discovery events: {} map markers, {} not discovered", owners.size(), markers_.size());
    }

    static void read_markers(core::SnapshotClock::time_point now) {
        std::vector<std::uint32_t> found;
        for (auto entry = markers_.begin(); entry != markers_.end();) {
            const auto discovered = marker_state(entry->first);
            if (!discovered.value_or(false)) {
                entry->second.known = entry->second.known || discovered.has_value();
                ++entry;
                continue;
            }
            if (entry->second.known && !std::ranges::contains(found, entry->second.location)) found.push_back(entry->second.location);
            entry = markers_.erase(entry);
        }
        if (found.size() > core::world_event_capacity) return;
        for (const auto id : found) {
            // A second marker of a place already found is not another discovery.
            const auto* location = RE::TESForm::GetFormByID<RE::BGSLocation>(id);
            if (!location || pending_.size() >= core::world_event_capacity) continue;
            std::erase_if(markers_, [&](const auto& entry) { return entry.second.location == id; });
            core::WorldEvent event;
            event.kind = core::WorldEventKind::location_discovered;
            event.object = core::WorldForm{id, commonlib::origin_plugin(*location), core::bound_reading_title(location->GetFullName())};
            event.observed_at = now;
            event.serial = 1;  // Placeholder so valid() can judge the rest; the session stamps the real serial.
            if (!event.valid()) continue;
            event.serial = 0;
            pending_.push_back(std::move(event));
        }
    }

    [[nodiscard]] static std::optional<bool> marker_state(std::uint32_t reference) {
        return commonlib::FlatLocationCatalog::marker_discovered(RE::TESForm::GetFormByID<RE::TESObjectREFR>(reference));
    }

    static inline std::map<std::uint32_t, Marker> markers_;
    static inline std::deque<core::WorldEvent> pending_;
    static inline bool settled_{};
    static inline bool have_baseline_{};
    static inline core::SnapshotClock::time_point next_read_{};
};

}  // namespace synth::adapters

#endif
