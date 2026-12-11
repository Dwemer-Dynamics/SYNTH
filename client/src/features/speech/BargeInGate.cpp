// Open mic barge-in decisions. See BargeInGate.h.

#include "features/speech/BargeInGate.h"

namespace synth {

    BargeInGate::Decision BargeInGate::sample(Clock::time_point argNow, bool argLoud, bool argNpcSpeaking) noexcept {
        // Without an NPC line, or without a confirm time, speech starts the turn at once as it always has.
        if (!argNpcSpeaking || confirm.count() <= 0) {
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
            if (argNow - firstLoud >= confirm) {
                candidate = false;
                return {true, false};
            }
            return {false, true};
        }
        // A short sound that stops is dropped and the NPC comes back to full volume.
        if (candidate && argNow - lastLoud > CANDIDATE_GAP) candidate = false;
        return {false, candidate};
    }

}
