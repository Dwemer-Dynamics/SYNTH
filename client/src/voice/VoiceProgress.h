// Typed voice worker readback for flat Utilities.
#pragma once

#include <cstdint>

namespace synth::voice {

// A single worker job, never a transcript, file name or service response.
struct Progress final {
    enum class Phase { unavailable, idle, queued, discovering, running, cancelling, cancelled,
                       complete, empty, failed, timeout };
    Phase phase{Phase::unavailable};
    bool bulk{}, bulkPending{};
    std::uint64_t ready{}, failed{}, total{};
    bool operator==(const Progress&) const = default;
};

} // namespace synth::voice
