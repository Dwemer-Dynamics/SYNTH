// Open mic barge-in decisions. See BargeInGate.h.

#include "features/speech/BargeInGate.h"

#include <algorithm>

namespace synth {

    BargeInGate::Decision BargeInGate::sample(Clock::time_point argNow, bool argLoud, bool argNpcSpeaking) noexcept {
        // Without a time to wait for, speech starts the turn at once as it always has.
        const auto needed = argNpcSpeaking ? std::max(confirm, shortest) : shortest;
        if (needed.count() <= 0) {
            candidate = false;
            return {argLoud, false};
        }
        if (argLoud) {
            if (!candidate) {
                candidate = true;
                firstLoud = argNow;
            }
            lastLoud = argNow;
            // Confirmed once the speech has lasted the confirm time; the NPC is then interrupted.
            if (argNow - firstLoud >= needed) {
                candidate = false;
                return {true, false};
            }
            return {false, argNpcSpeaking};
        }
        // A short sound that stops is dropped and the NPC comes back to full volume.
        if (candidate && argNow - lastLoud > CANDIDATE_GAP) candidate = false;
        return {false, candidate && argNpcSpeaking};
    }

}
