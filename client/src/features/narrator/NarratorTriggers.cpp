// Pacing of automatic private narrator cues. See NarratorTriggers.h.

#include "features/narrator/NarratorTriggers.h"

#include <algorithm>

namespace synth {

    NarratorTriggers::NarratorTriggers(std::chrono::seconds argQuiet, Clock::time_point argNow) noexcept
        : quiet{std::max(argQuiet, std::chrono::seconds{5})}, welcomeUntil{argNow + WELCOME_WINDOW}, quietSince{argNow} {
        // A new session is a load or a new game; only its first quiet moment may welcome the player.
    }

    void NarratorTriggers::noteRead(std::string_view argTitle, std::string_view argText, Clock::time_point argNow) {
        // Only the newest note is kept; a blank one has nothing to comment on.
        auto text = bounded(argText, TEXT_BYTES);
        if (text.find_first_not_of(" \t\r\n") == std::string::npos) return;
        auto title = bounded(argTitle, TITLE_BYTES);
        if (title.find_first_not_of(" \t\r\n") == std::string::npos) title.clear();
        readable = Cue{"readable", std::move(title), std::move(text)};
        readableUntil = argNow + READABLE_WINDOW;
    }

    std::optional<NarratorTriggers::Cue> NarratorTriggers::next(Clock::time_point argNow, const std::vector<std::string>& argEnabled,
                                                                std::optional<std::uint64_t> argQuestSequence) {
        // Event cues go first in a fixed order; a kind the server switched off is dropped, not delayed.
        const auto on = [&argEnabled](std::string_view argKind) { return std::ranges::find(argEnabled, argKind) != argEnabled.end(); };
        if (welcomePending) {
            welcomePending = false;
            if (argNow <= welcomeUntil && on("welcome")) return Cue{"welcome", {}, {}};
        }
        if (readable) {
            auto cue = std::move(*readable);
            readable.reset();
            if (argNow <= readableUntil && on("readable")) return cue;
        }
        // One cue per journal change: the acknowledged sequence it follows names the change.
        if (argQuestSequence && argQuestSequence != questSeen) {
            questSeen = argQuestSequence;
            if (on("quest")) return Cue{"quest", {}, {}};
        }
        // Bored and random lines alternate when both are on, once per full quiet interval.
        if (argNow - quietSince < quiet) return std::nullopt;
        quietSince = argNow;
        const auto bored = on("bored"), random = on("random");
        if (!bored && !random) return std::nullopt;
        const auto pick = bored && (!random || boredNext);
        boredNext = !pick;
        return Cue{pick ? "bored" : "random", {}, {}};
    }

    std::string NarratorTriggers::bounded(std::string_view argText, std::size_t argLimit) {
        // Back off continuation bytes so the cut lands on a character boundary.
        if (argText.size() <= argLimit) return std::string{argText};
        auto end = argLimit;
        while (end > 0 && (static_cast<unsigned char>(argText[end]) & 0xC0) == 0x80) --end;
        return std::string{argText.substr(0, end)};
    }

}
