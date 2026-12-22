// Opt-in head nod/shake replies and wave greetings read from the game's OpenVR poses.
#pragma once

#include "core/config.hpp"
#include "core/snapshot.hpp"

#include <cstdint>
#include <string_view>

namespace synth::adapters {

// Game thread only. Never starts, shuts down or drains a second OpenVR runtime.
class VrGestures final {
public:
    using Clock = core::SnapshotClock;
    enum class Signal : std::uint8_t { none, nod, shake, wave };

    // An NPC line spoken to the player opens a 20 s head reply window for that speaker.
    void heard(std::uint32_t argSpeaker, Clock::time_point argNow) noexcept;
    // A blocked frame (menu, combat, weapon drawn, speech or capture) discards any partial motion.
    [[nodiscard]] Signal sample(const config::VrGesturesConfig& argConfig, bool argBlocked, bool argHandsBusy,
                                Clock::time_point argNow) noexcept;
    // The NPC the headset is looking at, or 0. A nod or shake answers only the NPC that just spoke.
    [[nodiscard]] std::uint32_t recipient(const core::RuntimeSnapshot& argScene, Signal argSignal,
                                          Clock::time_point argNow) const;
    void sent(Signal argSignal, Clock::time_point argNow) noexcept;
    void reset() noexcept;
    [[nodiscard]] static std::string_view line(Signal argSignal) noexcept;

    // Headset-local sample: angles in degrees, distances in metres.
    struct Pose {
        float pitch{}, yaw{}, x{}, y{}, z{};
        float handX{};
        int hand{};
    };

private:
    // Two deliberate excursions and two returns make one gesture.
    class Motion final {
    public:
        [[nodiscard]] Signal sample(const Pose& argPose, double argNow, bool argAllowHead) noexcept;

    private:
        void restart(const Pose& argPose, double argNow) noexcept;
        Pose origin_{};
        bool started_{};
        double start_{}, last_{}, edge_{};
        int steps_{};
        int sign_{1};
        Signal signal_{Signal::none};
    };

    Motion motion_;
    std::uint32_t speaker_{};
    std::uint32_t token_{};
    Clock::time_point replyUntil_{}, cooldown_{};
};

}  // namespace synth::adapters
