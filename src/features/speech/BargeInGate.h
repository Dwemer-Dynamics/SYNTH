// Open mic barge-in: decides when speech heard over an NPC line starts the player's turn, and when the
// NPC's voice is lowered (ducked) while that is being decided. Plain data only; the caller samples the
// microphone, starts the turn and sets the playback volume. Ported from CHIM_4's open mic barge-in, where
// a possible interruption only lowers the NPC and a confirmed one stops it.

#pragma once

#include <chrono>
#include <cstdint>

namespace synth {

    class BargeInGate {
    public:
        using Clock = std::chrono::steady_clock;

        // A candidate ends when the microphone has been quiet this long without being confirmed.
        static constexpr auto CANDIDATE_GAP = std::chrono::milliseconds(300);

        // What the caller does after one sample.
        struct Decision {
            // Start the player's turn now (this interrupts the NPC).
            bool startTurn = false;
            // Keep NPC voices lowered.
            bool duck = false;
        };

        // argConfirm is how long speech over an NPC line must last before it interrupts; zero
        // interrupts at the first loud sample, which is SYNTH's behaviour without barge-in settings.
        void configure(std::chrono::milliseconds argConfirm) noexcept { confirm = argConfirm; }

        // One microphone sample. argLoud: the peak reached the open mic sensitivity. argNpcSpeaking: a
        // SYNTH NPC line is playing or queued.
        [[nodiscard]] Decision sample(Clock::time_point argNow, bool argLoud, bool argNpcSpeaking) noexcept;

        // Forgets a candidate, for example when the open mic stops or a turn starts another way.
        void reset() noexcept { candidate = false; }

        // True while speech over an NPC line is waiting to be confirmed.
        [[nodiscard]] bool pending() const noexcept { return candidate; }

    private:
        std::chrono::milliseconds confirm{0};
        bool                      candidate = false;
        Clock::time_point         firstLoud{};
        Clock::time_point         lastLoud{};
    };

}
