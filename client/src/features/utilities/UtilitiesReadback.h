// Typed readback for the flat Utilities cards beside the voice import (voice/VoiceProgress.h): Initialize SYNTH, Send
// Locations, Stop AI Quests and Custom Location. Plain counts and closed phases only; no server text, file name or id crosses
// the bridge, except the Custom Location's own place (its id, and the name, types and description the player gave it).
#pragma once

#include <cstdint>
#include <string>
#include <vector>

namespace synth::utilities {

// The location catalog export (client/location_catalog_sync.hpp).
struct LocationReadback final {
    enum class Phase { unavailable, idle, queued, sending, stopping, finished, incomplete, stopped, not_storing, empty };
    Phase phase{Phase::unavailable};
    std::uint64_t total{}, sent{}, stored{}, refused{};
    bool operator==(const LocationReadback&) const = default;
};

// Initialize SYNTH (features/utilities/InitializeSynth.h): the step running, out of how many, and how a run ended.
struct InitializeReadback final {
    enum class Step { none, locations, voices };
    enum class Outcome { none, done, stopped };
    bool available{}, running{}, stopping{};
    Step current{Step::none};
    std::uint64_t step{}, steps{};
    Outcome outcome{Outcome::none};
    std::uint64_t seconds{};
    bool operator==(const InitializeReadback&) const = default;
};

// Stop AI Quests: a stop on its way and the server's last answer.
struct QuestStopReadback final {
    enum class Phase { unavailable, idle, busy, stopped, failed };
    Phase phase{Phase::unavailable};
    std::uint64_t stopped{};
    bool operator==(const QuestStopReadback&) const = default;
};

// Custom Location (features/utilities/CustomLocation.h): the place whose radius holds the player's spot, as the last answer
// said, and that answer. busy: a request is on its way and the card's buttons wait. A refusal keeps the place shown.
struct PlaceReadback final {
    enum class Phase { unavailable, idle, found, none, created, updated, removed, refused, failed };
    // Why the last request did nothing: the server's place_refused reasons, and changed when the card asked about a place
    // other than the one shown.
    enum class Refusal { none, interior, no_position, no_game, name_taken, limit, not_found, unavailable, bad_body, changed };
    Phase phase{Phase::unavailable};
    Refusal refusal{Refusal::none};
    // Counts the answers and refusals, so the same answer twice still reaches the card and settles its press.
    std::uint64_t answer{};
    bool busy{}, has_place{};
    std::uint64_t place_id{};
    std::string name, description;
    std::vector<std::string> tags;
    std::uint64_t radius{}, count{}, limit{};
    bool operator==(const PlaceReadback&) const = default;
};

} // namespace synth::utilities
