// Open mic lines per minute. See OpenMicRules.h.

#include "features/speech/OpenMicRules.h"

#include <algorithm>

namespace synth {

    OpenMicLimit::Answer OpenMicLimit::take(Clock::time_point argNow, std::uint32_t argPerMinute) noexcept {
        const auto recent = std::ranges::count_if(starts, [&](Clock::time_point argStart) {
            return argStart != Clock::time_point{} && argNow - argStart < std::chrono::minutes{1};
        });
        if (argPerMinute != 0 && static_cast<std::uint32_t>(recent) >= argPerMinute) {
            if (told) return Answer::REFUSED;
            told = true;
            return Answer::REFUSED_FIRST;
        }
        told = false;
        starts[next] = argNow;
        next = (next + 1) % MOST;
        return Answer::ALLOWED;
    }

}
