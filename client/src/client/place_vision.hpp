// Background place looks (vision.place_background.v1, flat, [PipVision] BackgroundPlaces): the periodic world snapshots
// say where the player is. A location the player arrives at becomes due once the player has settled there, ARRIVAL_SETTLE
// after the arrival and CELL_SETTLE after the last cell change, and only if this session has not tried it yet. The
// session then takes one HUD-free place_describe picture; the server describes it only while the place has no look.
// Plain data only: nothing here touches the game. Game thread only.

#pragma once

#include "core/snapshot.hpp"

#include <chrono>
#include <cstddef>
#include <string>
#include <unordered_set>

namespace synth::client {

class PlaceVision final {
public:
    using Clock = core::SnapshotClock;
    static constexpr auto ARRIVAL_SETTLE = std::chrono::seconds{4};
    static constexpr auto CELL_SETTLE = std::chrono::seconds{10};
    // At most this many locations are remembered as tried in one session; a longer session simply stops trying.
    static constexpr std::size_t MAX_TRIED = 512;

    // Notes the snapshot's location and cell. An unnamed location is never due.
    void observe(const core::RuntimeSnapshot& snapshot, Clock::time_point now) {
        const auto& world = snapshot.world();
        const auto location = world ? world->worldspace + "|" + world->location : std::string{};
        const auto cell = world ? world->cell : std::string{};
        if (!world || world->location.empty()) {
            location_.clear();
            cell_ = cell;
            return;
        }
        if (location != location_) {
            location_ = location;
            arrived_ = now;
        }
        if (cell != cell_) {
            cell_ = cell;
            cell_changed_ = now;
        }
    }

    // True when the current location has settled and was not tried; the caller then calls mark_tried().
    [[nodiscard]] bool due(Clock::time_point now) const {
        return !location_.empty() && tried_.size() < MAX_TRIED && !tried_.contains(location_) &&
               now - arrived_ >= ARRIVAL_SETTLE && now - cell_changed_ >= CELL_SETTLE;
    }

    // The current location is tried for the rest of this session, whatever the capture's outcome.
    void mark_tried() {
        if (!location_.empty()) tried_.insert(location_);
    }

private:
    std::string location_;
    std::string cell_;
    Clock::time_point arrived_{};
    Clock::time_point cell_changed_{};
    std::unordered_set<std::string> tried_;
};

}  // namespace synth::client
