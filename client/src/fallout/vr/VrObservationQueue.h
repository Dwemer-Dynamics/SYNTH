#pragma once

#include "core/world_event.hpp"
#include <array>
#include <mutex>
#include <utility>

namespace synth::core {

// The optional quest reports only a BOOK id or a rest edge. No VM object crosses into the pump.
class VrObservationQueue final {
public:
    struct Sample {
        int signal{};
        std::uint32_t book{};
        SnapshotClock::time_point at{};
    };

    void enable(bool argReading, bool argRest);

    // A negative ticket lets the script skip the magazine scan when only rest was granted.
    int epoch();

    void observe(int argOwner, int argSignal, std::uint32_t argBook);

    std::optional<Sample> take(bool argReading, bool argRest, SnapshotClock::time_point argNow);

private:
    std::mutex mutex_;
    static constexpr std::size_t kPerFeed = 16;
    std::array<Sample, 2 * kPerFeed> queue_{};
    std::size_t head_{}, count_{};
    int pending_{};
    // Saved VM stacks can retain an old ticket across process restarts.
    int epoch_{static_cast<int>(SnapshotClock::now().time_since_epoch().count() & INT32_MAX)};
    bool reading_{}, rest_{};
};

} // namespace synth::core
