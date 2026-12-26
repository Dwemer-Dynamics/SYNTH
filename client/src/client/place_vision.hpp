// Background place looks (vision.place_background.v1, flat, [PipVision] BackgroundPlaces): the periodic world snapshots
// say where the player is. A location the player arrives at becomes due once the player has settled there, ARRIVAL_SETTLE
// after the arrival and CELL_SETTLE after the last cell change, and only if this session has not tried it yet and the
// init did not list it as a place that already has a look (place_vision_known). The session then takes one HUD-free
// place_describe picture; the server describes it only while the place has no look.
// Plain data only: nothing here touches the game. Game thread only.

#pragma once

#include "core/snapshot.hpp"

#include <algorithm>
#include <chrono>
#include <cstddef>
#include <optional>
#include <string>
#include <string_view>
#include <unordered_set>
#include <vector>

namespace synth::client {

class PlaceVision final {
public:
    using Clock = core::SnapshotClock;
    static constexpr auto ARRIVAL_SETTLE = std::chrono::seconds{4};
    static constexpr auto CELL_SETTLE = std::chrono::seconds{10};
    // At most this many locations are remembered as tried in one session; a longer session simply stops trying.
    static constexpr std::size_t MAX_TRIED = 512;

    // Diagnostic reason why a place capture is or is not due at `now` (pure STL, engine-free).
    enum class Status : unsigned char {
        due,
        unnamed,
        limit_reached,
        tried,
        known,
        settling_arrival,
        settling_cell,
    };

    [[nodiscard]] static constexpr std::string_view status_name(Status value) noexcept {
        switch (value) {
        case Status::due: return "due";
        case Status::unnamed: return "unnamed";
        case Status::limit_reached: return "limit_reached";
        case Status::tried: return "tried";
        case Status::known: return "known";
        case Status::settling_arrival: return "settling_arrival";
        case Status::settling_cell: return "settling_cell";
        }
        return "unknown";
    }

    // Notes the snapshot's location and cell. An unnamed location is never due.
    void observe(const core::RuntimeSnapshot& snapshot, Clock::time_point now) {
        const auto& world = snapshot.world();
        const auto location = place_key(snapshot);
        const auto cell = world ? world->cell : std::string{};
        if (location.empty()) {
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

    // The init's places that already have a look; they are never due. Replaces the previous init's list.
    void seed(const std::vector<std::string>& keys) {
        known_.clear();
        for (const auto& known : keys) known_.insert(lowercase(known));
        seeded_ = true;
    }

    // The chat's PipVision dot: true when the init listed this snapshot's place as having a look, false when it did not.
    // Empty without a list, for an unnamed place, or once this session tried a capture there (its result is not known here).
    [[nodiscard]] std::optional<bool> stored(const core::RuntimeSnapshot& snapshot) const {
        const auto location = place_key(snapshot);
        if (!seeded_ || location.empty()) return std::nullopt;
        if (tried_.contains(location) || captured_.contains(location)) return std::nullopt;
        return known_.contains(location);
    }

    // A manual Capture Snapshot at this snapshot's place; the dot then shows unknown there for this session.
    void note_capture(const core::RuntimeSnapshot& snapshot) {
        const auto location = place_key(snapshot);
        if (!location.empty() && captured_.size() < MAX_TRIED) captured_.insert(location);
    }

    // Exact diagnostic state for the current location at `now`.
    [[nodiscard]] Status status(Clock::time_point now) const noexcept {
        if (location_.empty()) return Status::unnamed;
        if (tried_.size() >= MAX_TRIED) return Status::limit_reached;
        if (tried_.contains(location_)) return Status::tried;
        if (known_.contains(location_)) return Status::known;
        if (now - arrived_ < ARRIVAL_SETTLE) return Status::settling_arrival;
        if (now - cell_changed_ < CELL_SETTLE) return Status::settling_cell;
        return Status::due;
    }

    // Current normalized place key ("worldspace|location"), or empty when unnamed.
    [[nodiscard]] const std::string& current_key() const noexcept { return location_; }

    // True when the current location has settled, was not tried and has no look yet; the caller then calls mark_tried().
    [[nodiscard]] bool due(Clock::time_point now) const {
        return status(now) == Status::due;
    }

    // The current location is tried for the rest of this session, whatever the capture's outcome.
    void mark_tried() {
        if (!location_.empty()) tried_.insert(location_);
    }

private:
    // Matches server VisionLooks::isUnknownPlaceToken() / WorldManager::isUnknown().
    [[nodiscard]] static bool is_unknown_token(std::string_view token) noexcept {
        return token.empty() || token == "unknown" || token == "unknown location" || token == "none" || token == "null";
    }

    // The server's place key for a snapshot (worldspace|location), empty for an unnamed location.
    static std::string place_key(const core::RuntimeSnapshot& snapshot) {
        const auto& world = snapshot.world();
        const auto named = world ? key(world->location) : std::string{};
        if (is_unknown_token(named)) return {};
        auto worldspace = key(world->worldspace);
        if (is_unknown_token(worldspace)) worldspace.clear();
        return worldspace + "|" + named;
    }

    // ASCII lowercase, matching the server's place key for the names Fallout 4 uses.
    static std::string lowercase(std::string text) {
        std::ranges::transform(text, text.begin(), [](unsigned char c) { return static_cast<char>(c >= 'A' && c <= 'Z' ? c + 32 : c); });
        return text;
    }

    // One half of the server's place key (VisionLooks::placeKey): trimmed and lowercased.
    static std::string key(const std::string& name) {
        constexpr std::string_view SPACE = " \t\r\n";
        const auto first = name.find_first_not_of(SPACE);
        if (first == std::string::npos) return {};
        return lowercase(name.substr(first, name.find_last_not_of(SPACE) - first + 1));
    }

    std::string location_;
    std::string cell_;
    Clock::time_point arrived_{};
    Clock::time_point cell_changed_{};
    std::unordered_set<std::string> tried_;
    std::unordered_set<std::string> known_;
    std::unordered_set<std::string> captured_;
    bool seeded_{};
};

}  // namespace synth::client
