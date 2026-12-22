// Initialize SYNTH, the Utilities card that sends everything the server needs from this load order, one step after
// another: the location catalog, then the missing game voice samples (POST /api/v1/tts/voice-types marks the manifest
// final). SYNTH has no faction export and builds no map tiles, so CHIM 4's other two steps have no counterpart here.
// A step that cannot start, or ends at once, is passed over. Stop stops the step that is running and ends the run.
//
// Game thread only: PluginSession pumps it once per frame and owns both exports it drives; a load or reconnect builds a
// new session, so a run never outlives the exports it started.
#pragma once

#include "features/utilities/UtilitiesReadback.h"

#include <array>
#include <chrono>
#include <cstddef>
#include <functional>

namespace synth::utilities {

class InitializeSynth final {
public:
    using Clock = std::chrono::steady_clock;
    using Step = InitializeReadback::Step;

    // One export the run drives: start it, read whether it is still queued or running, and stop it.
    struct Port final {
        std::function<void()> start;
        std::function<bool()> busy;
        std::function<void()> stop;
    };

    // Starts a run unless one is running.
    bool start(Clock::time_point now) {
        if (running_) return false;
        running_ = true;
        stopping_ = false;
        next_ = 0;
        current_ = Step::none;
        outcome_ = InitializeReadback::Outcome::none;
        started_ = now;
        seconds_ = 0;
        return true;
    }

    // Stops the step that is running; its end then ends the run.
    bool stop(Port& locations, Port& voices) {
        if (!running_ || stopping_) return false;
        stopping_ = true;
        if (current_ == Step::locations) locations.stop();
        else if (current_ == Step::voices) voices.stop();
        return true;
    }

    void pump(Port& locations, Port& voices, Clock::time_point now) {
        if (!running_) return;
        if (current_ != Step::none) {
            if (port(current_, locations, voices).busy()) return;
            current_ = Step::none;
        }
        while (!stopping_ && next_ < order.size()) {
            const auto step = order[next_++];
            auto& ports = port(step, locations, voices);
            ports.start();
            if (ports.busy()) {
                current_ = step;
                return;
            }
        }
        running_ = false;
        outcome_ = stopping_ ? InitializeReadback::Outcome::stopped : InitializeReadback::Outcome::done;
        stopping_ = false;
        seconds_ = static_cast<std::uint64_t>(std::chrono::duration_cast<std::chrono::seconds>(now - started_).count());
    }

    [[nodiscard]] InitializeReadback readback(bool available) const {
        return {available, running_, stopping_, current_, running_ ? static_cast<std::uint64_t>(next_) : order.size(),
                order.size(), outcome_, seconds_};
    }

private:
    static constexpr std::array order{Step::locations, Step::voices};

    static Port& port(Step step, Port& locations, Port& voices) { return step == Step::locations ? locations : voices; }

    bool running_{}, stopping_{};
    std::size_t next_{};
    Step current_{Step::none};
    InitializeReadback::Outcome outcome_{InitializeReadback::Outcome::none};
    Clock::time_point started_{};
    std::uint64_t seconds_{};
};

} // namespace synth::utilities
