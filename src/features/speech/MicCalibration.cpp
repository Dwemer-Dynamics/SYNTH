// Open mic calibration arithmetic. See MicCalibration.h.

#include "features/speech/MicCalibration.h"

#include <algorithm>
#include <cmath>
#include <functional>

namespace synth {

    void MicCalibration::start(Clock::time_point argNow) {
        // Each calibration starts from nothing, so an earlier failed run cannot leak into this one.
        currentPhase = Phase::QUIET;
        partStart = argNow;
        quietPeaks.clear();
        speakPeaks.clear();
        room = 0;
        voice = 0;
        result.reset();
    }

    void MicCalibration::cancel() noexcept {
        // A cancelled run keeps no result; the old sensitivity stays in force.
        if (active()) currentPhase = Phase::IDLE;
        result.reset();
    }

    MicCalibration::Step MicCalibration::feed(Clock::time_point argNow, std::uint32_t argPeak) {
        // Peaks are kept only after the settle time of each part, and each part ends by time, not by
        // sample count, because the caller samples once per game frame.
        if (!active()) return Step::NONE;
        const auto elapsed = argNow - partStart;
        if (currentPhase == Phase::QUIET) {
            if (elapsed >= QUIET_TIME) {
                currentPhase = Phase::SPEAK;
                partStart = argNow;
                return Step::SPEAK_NOW;
            }
            if (elapsed >= SETTLE_TIME) quietPeaks.push_back(argPeak);
            return Step::NONE;
        }
        if (elapsed >= SPEAK_TIME) return finish();
        if (elapsed >= SETTLE_TIME) speakPeaks.push_back(argPeak);
        return Step::NONE;
    }

    MicCalibration::Step MicCalibration::finish() {
        // The room is the median quiet peak, so one knock does not raise it. The voice is the mean of the
        // loudest 40% of speaking peaks, so pauses between words do not lower it.
        if (quietPeaks.empty() || speakPeaks.empty()) {
            currentPhase = Phase::FAILED;
            return Step::FAILED;
        }
        std::ranges::sort(quietPeaks);
        room = std::max<double>(1.0, quietPeaks[quietPeaks.size() / 2]);
        std::ranges::sort(speakPeaks, std::greater<>{});
        const auto loudest = std::max<std::size_t>(1, speakPeaks.size() * 2 / 5);
        double sum = 0;
        for (std::size_t i = 0; i < loudest; ++i) sum += speakPeaks[i];
        voice = sum / static_cast<double>(loudest);
        if (voice < room * MIN_VOICE_TO_ROOM) {
            currentPhase = Phase::FAILED;
            return Step::FAILED;
        }
        const auto middle = std::sqrt(room * voice);
        const auto stepped = std::round(middle / 100.0) * 100.0;
        result = static_cast<std::uint32_t>(std::clamp(stepped, static_cast<double>(MIN_SENSITIVITY),
            static_cast<double>(MAX_SENSITIVITY)));
        currentPhase = Phase::DONE;
        return Step::FINISHED;
    }

}
