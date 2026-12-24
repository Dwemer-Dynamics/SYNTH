// Spoken line timing. See LineTiming.h.

#include "features/speech/LineTiming.h"

#include <algorithm>

namespace synth {

    std::chrono::milliseconds LineTiming::readingTime(std::string_view argText) noexcept {
        return std::chrono::milliseconds{std::clamp<std::size_t>(1500 + argText.size() * 55, 2000, 30000)};
    }

    void LineTiming::configure(const Settings& argSettings) noexcept {
        if (settings == argSettings) return;
        settings = argSettings;
        nextStart = {};
        overlapToken = 0;
        overlapDrawn = 0;
    }

    void LineTiming::heard(std::size_t argVoice, std::uint64_t argToken, Clock::time_point argNow) noexcept {
        if (argToken == 0 || argToken == heardTokens[argVoice]) return;
        heardTokens[argVoice] = argToken;
        nextStart = settings.gapMs == 0 ? Clock::time_point{} : argNow + std::chrono::milliseconds(vary(settings.gapMs, true));
    }

    void LineTiming::holdPlayerEcho(Clock::time_point argUntil) noexcept {
        const auto target = std::chrono::duration_cast<std::chrono::nanoseconds>(argUntil.time_since_epoch()).count();
        if (target <= 0) return;
        auto current = playerEchoUntilNs.load(std::memory_order_acquire);
        while (target > current && !playerEchoUntilNs.compare_exchange_weak(
            current, target, std::memory_order_acq_rel, std::memory_order_acquire)) {}
    }

    std::uint32_t LineTiming::overlap(std::uint64_t argToken) noexcept {
        if (argToken != overlapToken) {
            overlapToken = argToken;
            const bool allowed = std::uniform_int_distribution<std::uint32_t>(0, 99)(random) < settings.overlapChance;
            overlapDrawn = allowed ? vary(settings.overlapMs, false) : 0;
        }
        return overlapDrawn;
    }

    std::uint32_t LineTiming::vary(std::uint32_t argValue, bool argBoth) noexcept {
        const auto spread = argValue * settings.variationPercent / 100;
        if (spread == 0) return argValue;
        return std::uniform_int_distribution<std::uint32_t>(argValue - spread, argBoth ? argValue + spread : argValue)(random);
    }

}
