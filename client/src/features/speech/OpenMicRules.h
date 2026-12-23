// Open mic rules in force now: SYNTH.ini, the in-game menu and SYNTH_custom.ini decide them unless Settings >
// Conversations on the web sets one. Plain data only; the caller samples the microphone and starts turns.
// The per-minute limit is ported from CHIM_4's open mic.

#pragma once

#include <array>
#include <chrono>
#include <cstddef>
#include <cstdint>

namespace synth {

    // The defaults behave as SYNTH does without the web settings.
    struct OpenMicRules {
        bool                      enabled = false;
        bool                      ignoreWhileNpcSpeaks = false;
        bool                      pauseInCombat = false;
        double                    endDelaySeconds = 1.0;
        std::chrono::milliseconds shortestSpeech{0};
        std::uint32_t             sensitivity = 1000;
        std::uint32_t             perMinute = 0;
    };

    // Counts the open mic lines started in the last minute. Game thread only.
    class OpenMicLimit {
    public:
        using Clock = std::chrono::steady_clock;

        enum class Answer { ALLOWED, REFUSED_FIRST, REFUSED };

        static constexpr std::size_t MOST = 60;

        // Asks to start one line now; zero is no limit. REFUSED_FIRST is the refusal worth telling the player about.
        [[nodiscard]] Answer take(Clock::time_point argNow, std::uint32_t argPerMinute) noexcept;

    private:
        std::array<Clock::time_point, MOST> starts{};
        std::size_t                         next = 0;
        bool                                told = false;
    };

}
