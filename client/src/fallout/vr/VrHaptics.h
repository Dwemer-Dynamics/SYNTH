// Short controller pulses for player talk input, open mic mute, prompts and handovers.
#pragma once

#include "core/config.hpp"

namespace synth::adapters {

// Game thread only. Uses the game's loaded OpenVR runtime; never starts one.
class VrHaptics final {
public:
    enum class Cue { start, send, cancel, error, mute, unmute, question, release };

    // A newer cue replaces any remaining pulses.
    static void play(Cue argCue, const config::VrHapticsConfig& argConfig);
    // Plays the next pulse of the current pattern once per frame.
    static void poll(const config::VrHapticsConfig& argConfig);
    // A load, disconnect or retired session drops the current pattern.
    static void clear() noexcept;
};

}  // namespace synth::adapters
