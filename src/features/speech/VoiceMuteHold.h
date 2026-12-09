// Keeps an NPC's vanilla voice silent for a short time after its SYNTH line ends, and silences the NPC the
// line was addressed to, so neither barks between the lines of one exchange. Ported from CHIM_4's
// VanillaVoiceMute restore delay and listener mute; the actual stop is the audited flat dialogue-sound
// stop in FlatSpeechExclusion. Plain data only: this keeps the list of held actors and their deadlines.

#pragma once

#include "runtime/fallout_runtime.hpp"

#include <chrono>
#include <span>
#include <vector>

namespace synth {

    class VoiceMuteHold {
    public:
        using Clock = std::chrono::steady_clock;

        // Most actors held at once; more are not held, so the per-frame work stays bounded.
        static constexpr std::size_t MAX_HELD = 8;

        struct Held {
            runtime::RuntimeActorIdentity actor;
            Clock::time_point             until;
        };

        // argRestore: how long a voice stays silent after the line; zero keeps today's behaviour (no hold).
        // argListener: also silence the NPC the line is addressed to.
        void configure(std::chrono::seconds argRestore, bool argListener) noexcept;

        // The configured settings, read by the adapter when a line starts and ends.
        [[nodiscard]] bool holdsListener() const noexcept { return listener; }
        [[nodiscard]] std::chrono::seconds restoreDelay() const noexcept { return restore; }

        // Keeps argActor silent until argUntil. The player (form 0x14) is never held. Extends an existing
        // hold; never shortens it.
        void hold(const runtime::RuntimeActorIdentity& argActor, Clock::time_point argUntil);

        // Drops holds that have run out and returns the rest, for the adapter to silence this frame.
        [[nodiscard]] std::span<const Held> active(Clock::time_point argNow);

        // Forgets every hold without touching any actor (load, new game, Halt).
        void clear() noexcept { held.clear(); }

    private:
        std::chrono::seconds restore{0};
        bool                 listener = false;
        std::vector<Held>    held;
    };

}
