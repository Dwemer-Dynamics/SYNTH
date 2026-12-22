// Typed readback for the flat Utilities cards beside the voice import (voice/VoiceProgress.h): Initialize SYNTH, Send
// Locations and Stop AI Quests. Plain counts and closed phases only; no server text, file name or id crosses the bridge.
#pragma once

#include <cstdint>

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

} // namespace synth::utilities
