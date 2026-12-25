// Keeps an NPC's vanilla voice silent for a short time after its SYNTH line ends, and silences the NPC the
// line was addressed to, so neither barks between the lines of one exchange. Ported from CHIM_4's
// VanillaVoiceMute restore delay and listener mute; the actual stop is the audited flat dialogue-sound
// stop in FlatSpeechExclusion. Plain data only: this keeps the list of held actors and their deadlines.

#pragma once

#include "fallout/fallout_runtime.hpp"

#include <algorithm>
#include <chrono>
#include <span>
#include <vector>

namespace synth {

    class VoiceMuteHold {
    public:
        using Clock = std::chrono::steady_clock;

        // Most actors held at once; more are not held, so the per-frame work stays bounded.
        static constexpr std::size_t MAX_HELD = 8;
        // Pre-reply mute hold duration armed immediately when a player line is sent.
        static constexpr std::chrono::seconds REPLY_WAIT{45};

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

        // Immediately arms a pre-reply vanilla voice mute when a player line is sent to argActor, so the
        // addressed NPC does not bark vanilla lines while waiting for the LLM/TTS reply to begin.
        void holdForReply(const runtime::RuntimeActorIdentity& argActor, Clock::time_point argNow = Clock::now()) {
            hold(argActor, argNow + REPLY_WAIT);
        }

        // Releases a single actor's hold early (request refused, end_conversation, or reply handed off).
        void release(const runtime::RuntimeActorIdentity& argActor) noexcept {
            std::erase_if(held, [&argActor](const Held& argHeld) {
                return argHeld.actor.form_id == argActor.form_id &&
                       argHeld.actor.origin_plugin == argActor.origin_plugin &&
                       argHeld.actor.playthrough_id == argActor.playthrough_id;
            });
        }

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
