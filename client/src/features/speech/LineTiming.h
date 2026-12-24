// Spoken line timing from Settings > Conversations: the gap between line starts, how much that gap and an
// overlap vary, and whether a reply may start over the end of the line before it. Plain data only; the
// caller owns the voices and tells this when a line becomes audible. Ported from CHIM_4's line start gap.
// Game thread only.

#pragma once

#include <array>
#include <atomic>
#include <chrono>
#include <cstddef>
#include <cstdint>
#include <random>
#include <string_view>

namespace synth {

    class LineTiming {
    public:
        using Clock = std::chrono::steady_clock;

        // The defaults play lines exactly as SYNTH does without the settings: no gap, and every offered
        // reply may start in the last 400 ms.
        struct Settings {
            std::uint32_t gapMs = 0;
            std::uint32_t variationPercent = 0;
            std::uint32_t overlapChance = 100;
            std::uint32_t overlapMs = 400;
            std::uint32_t voices = 2;

            bool operator==(const Settings&) const = default;
        };

        // Short display timer (2 s) for a silent player echo when speak_player_lines is off.
        static constexpr std::chrono::milliseconds SILENT_ECHO_SHORT{2000};

        // Estimated reading duration for a silent subtitle line (clamped to 2 s .. 30 s).
        [[nodiscard]] static std::chrono::milliseconds readingTime(std::string_view argText) noexcept;

        // Applies the current settings. A change ends a gap already running.
        void configure(const Settings& argSettings) noexcept;

        // Reports the line on one voice (0 main, 1 reply) by its playback token, zero while none is audible.
        // A new token is a line that just started, so the next gap begins.
        void heard(std::size_t argVoice, std::uint64_t argToken, Clock::time_point argNow) noexcept;

        // Holds NPC reply start until argUntil so a silent player subtitle stays up for its reading time
        // when speak_player_lines is enabled. Thread-safe: deliver() may call from a network worker while
        // pump() reads on the game thread.
        void holdPlayerEcho(Clock::time_point argUntil) noexcept;
        void clearPlayerEcho() noexcept { playerEchoUntilNs.store(0, std::memory_order_release); }
        [[nodiscard]] bool playerEchoActive(Clock::time_point argNow) const noexcept {
            const auto until = playerEchoUntilNs.load(std::memory_order_acquire);
            if (until <= 0) return false;
            const auto nowNs = std::chrono::duration_cast<std::chrono::nanoseconds>(argNow.time_since_epoch()).count();
            return nowNs < until;
        }

        // True once both the inter-line gap and any active silent-player echo reading hold have passed.
        [[nodiscard]] bool ready(Clock::time_point argNow) const noexcept {
            return argNow >= nextStart && !playerEchoActive(argNow);
        }

        // How long before the line argToken ends its reply may start, zero when it must wait for the end.
        // The chance and the length are drawn once per line, not once per frame.
        [[nodiscard]] std::uint32_t overlap(std::uint64_t argToken) noexcept;

        // Whether a second voice may play at all.
        [[nodiscard]] bool secondVoice() const noexcept { return settings.voices > 1; }

    private:
        // argValue changed at random by up to the variation; upwards only when argBoth.
        [[nodiscard]] std::uint32_t vary(std::uint32_t argValue, bool argBoth) noexcept;

        Settings                     settings;
        Clock::time_point            nextStart{};
        std::atomic<std::int64_t>    playerEchoUntilNs{0};
        std::array<std::uint64_t, 2> heardTokens{};
        std::uint64_t                overlapToken = 0;
        std::uint32_t                overlapDrawn = 0;
        std::minstd_rand             random{static_cast<std::minstd_rand::result_type>(Clock::now().time_since_epoch().count())};
    };

}
