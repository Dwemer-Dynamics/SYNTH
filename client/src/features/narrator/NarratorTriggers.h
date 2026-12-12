// When the selected private narrator is offered an automatic line (narrator.triggers.v1): a welcome once after a
// load, a quest comment when the journal changes and no NPC reacted, a comment on a note just read, and a bored or
// random line after a quiet spell. The server's settings decide whether a cue is spoken (switch, chance, cooldown);
// this only paces the offers so a quiet game sends at most one cue per interval. Plain data only: it never touches
// the engine, the network or the narrator itself, and one object lives for one runtime session.

#pragma once

#include <chrono>
#include <cstdint>
#include <optional>
#include <string>
#include <string_view>
#include <vector>

namespace synth {

    class NarratorTriggers {
    public:
        using Clock = std::chrono::steady_clock;

        // How long after the session starts a welcome may still be offered.
        static constexpr std::chrono::seconds WELCOME_WINDOW{120};
        // How long a note read waits for a quiet moment before it is dropped.
        static constexpr std::chrono::seconds READABLE_WINDOW{60};
        // Byte limits of the wire's readable title and text; a cut never splits a UTF-8 character.
        static constexpr std::size_t TITLE_BYTES = 128;
        static constexpr std::size_t TEXT_BYTES = 2000;

        struct Cue {
            std::string kind;
            std::string title, text;
        };

        // argQuiet: how long the game must stay quiet before a bored or random cue; argNow starts the welcome window.
        NarratorTriggers(std::chrono::seconds argQuiet, Clock::time_point argNow) noexcept;

        // A note the player just read: kept until the next quiet moment or until it expires.
        void noteRead(std::string_view argTitle, std::string_view argText, Clock::time_point argNow);

        // The game is busy (speech, a request, the player talking): a bored or random cue waits a full interval again.
        void busy(Clock::time_point argNow) noexcept { quietSince = argNow; }

        // The one cue to offer now in a quiet moment, if any. argEnabled: the kinds the server switched on.
        // argQuestSequence: the acknowledged context a still-unreacted journal change follows, when there is one.
        [[nodiscard]] std::optional<Cue> next(Clock::time_point argNow, const std::vector<std::string>& argEnabled,
                                              std::optional<std::uint64_t> argQuestSequence);

    private:
        // Copies at most argLimit bytes of argText without splitting a UTF-8 character.
        [[nodiscard]] static std::string bounded(std::string_view argText, std::size_t argLimit);

        std::chrono::seconds quiet;
        Clock::time_point welcomeUntil;
        bool welcomePending = true;
        Clock::time_point quietSince;
        std::optional<Cue> readable;
        Clock::time_point readableUntil{};
        std::optional<std::uint64_t> questSeen;
        bool boredNext = true;
    };

}
