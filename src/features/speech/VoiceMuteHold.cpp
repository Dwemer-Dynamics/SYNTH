// Vanilla voice hold bookkeeping. See VoiceMuteHold.h.

#include "features/speech/VoiceMuteHold.h"

#include <algorithm>

namespace synth {

    void VoiceMuteHold::configure(std::chrono::seconds argRestore, bool argListener) noexcept {
        // Settings change only between sessions; existing holds keep their deadlines.
        restore = std::max(argRestore, std::chrono::seconds{0});
        listener = argListener;
    }

    void VoiceMuteHold::hold(const runtime::RuntimeActorIdentity& argActor, Clock::time_point argUntil) {
        // An actor is matched by its full copied identity, never by form ID alone, so a reused run-time ID
        // after a load cannot inherit a hold.
        if (argActor.form_id == 0 || argActor.form_id == 0x14 || argActor.origin_plugin.empty() ||
            argActor.playthrough_id.empty()) return;
        const auto found = std::ranges::find_if(held, [&argActor](const Held& argHeld) {
            return argHeld.actor.form_id == argActor.form_id && argHeld.actor.origin_plugin == argActor.origin_plugin &&
                argHeld.actor.playthrough_id == argActor.playthrough_id;
        });
        if (found != held.end()) {
            found->until = std::max(found->until, argUntil);
            return;
        }
        if (held.size() >= MAX_HELD) return;
        held.push_back({argActor, argUntil});
    }

    std::span<const VoiceMuteHold::Held> VoiceMuteHold::active(Clock::time_point argNow) {
        // Expired holds give the voice back simply by no longer being silenced; nothing is restored.
        std::erase_if(held, [argNow](const Held& argHeld) { return argHeld.until <= argNow; });
        return held;
    }

}
