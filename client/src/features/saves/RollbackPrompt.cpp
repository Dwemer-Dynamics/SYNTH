// Keep/Delete question of history recorded after a loaded save. See RollbackPrompt.h.

#include "features/saves/RollbackPrompt.h"

#include <cmath>
#include <format>
#include <utility>

namespace synth {
    namespace {
        // Show the game time rewound, including partial days.
        std::string daysText(double argDays) {
            if (!std::isfinite(argDays) || argDays < 0.95) {
                return "less than an in-game day";
            }
            const double rounded = std::round(argDays * 10.0) / 10.0;
            if (rounded == std::floor(rounded)) {
                const auto whole = static_cast<long long>(rounded);
                return whole == 1 ? std::string("1 in-game day") : std::format("{} in-game days", whole);
            }
            return std::format("{:.1f} in-game days", rounded);
        }

        // "1 event", "41 events", "1 memory", "3 memories".
        std::string countText(std::uint64_t argCount, const char* argOne, const char* argMany) {
            return std::format("{} {}", argCount, argCount == 1 ? argOne : argMany);
        }
    }

    RollbackPrompt& RollbackPrompt::get() {
        static RollbackPrompt instance;
        return instance;
    }

    void RollbackPrompt::offer(Offer argOffer, Clock::time_point argNow) {
        std::scoped_lock lock{mutex};
        argOffer.confirming = false;
        pending = argOffer;
        active.reset();
        stage_ = Stage::WAITING;
        openings_ = 0;
        offeredAt = argNow;
        clearSince.reset();
    }

    RollbackPrompt::Stage RollbackPrompt::stage() const {
        std::scoped_lock lock{mutex};
        return stage_;
    }

    int RollbackPrompt::openings_count() const {
        std::scoped_lock lock{mutex};
        return openings_;
    }

    std::optional<RollbackPrompt::Offer> RollbackPrompt::poll(std::uint64_t argGeneration, bool argClear, Clock::time_point argNow) {
        std::scoped_lock lock{mutex};
        if (stage_ != Stage::WAITING) {
            if (!active || active->generation != argGeneration || argNow - offeredAt >= GIVE_UP_AFTER) {
                active.reset();
                pending.reset();
                stage_ = Stage::WAITING;
                openings_ = 0;
                clearSince.reset();
            }
            return std::nullopt;
        }
        if (!pending) {
            return std::nullopt;
        }
        if (pending->generation != argGeneration || argNow - offeredAt >= GIVE_UP_AFTER) {
            pending.reset();
            openings_ = 0;
            clearSince.reset();
            return std::nullopt;
        }
        if (!argClear) {
            clearSince.reset();
            return std::nullopt;
        }
        if (!clearSince) {
            clearSince = argNow;
            return std::nullopt;
        }
        if (!pending->confirming && argNow - *clearSince < SETTLE_TIME) {
            return std::nullopt;
        }
        if (!pending->confirming) {
            ++openings_;
        }
        const auto shown = *pending;
        pending.reset();
        active = shown;
        stage_ = Stage::IN_BOX;
        return shown;
    }

    void RollbackPrompt::mark_shown(Stage argStage) {
        std::scoped_lock lock{mutex};
        if (active && (argStage == Stage::IN_VIEW || argStage == Stage::IN_BOX)) {
            stage_ = argStage;
        }
    }

    void RollbackPrompt::mark_failed() {
        std::scoped_lock lock{mutex};
        active.reset();
        stage_ = Stage::WAITING;
        clearSince.reset();
    }

    bool RollbackPrompt::withdraw_busy(std::uint64_t argGeneration) {
        std::scoped_lock lock{mutex};
        if (stage_ != Stage::IN_VIEW || !active || active->generation != argGeneration) {
            return false;
        }
        auto restored = *active;
        // An interrupted confirmation must never reopen directly on the destructive step.
        restored.confirming = false;
        pending = restored;
        active.reset();
        stage_ = Stage::WAITING;
        if (openings_ > 0) {
            --openings_;
        }
        clearSince.reset();
        return true;
    }

    void RollbackPrompt::interrupted(const Offer& argOffer) {
        std::scoped_lock lock{mutex};
        if (stage_ != Stage::IN_VIEW || !active || active->generation != argOffer.generation || active->through != argOffer.through) {
            return;
        }
        active.reset();
        stage_ = Stage::WAITING;
        clearSince.reset();
        if (openings_ >= MAX_OPENINGS) {
            pending.reset();
            return;
        }
        auto restored = argOffer;
        // An interrupted confirmation must never reopen directly on the destructive step.
        restored.confirming = false;
        pending = restored;
    }

    void RollbackPrompt::answered(const Offer& argOffer, std::uint8_t argButton) {
        std::scoped_lock lock{mutex};
        if (active && (active->generation != argOffer.generation || active->through != argOffer.through)) {
            return;
        }
        active.reset();
        stage_ = Stage::WAITING;
        clearSince.reset();
        if (argOffer.confirming) {
            if (argButton == BUTTON_DELETE) {
                answer = Answer{argOffer, Decision::discard};
            }
            return;
        }
        if (argButton == BUTTON_KEEP) {
            answer = Answer{argOffer, Decision::keep};
        } else if (argButton == BUTTON_DELETE && !pending) {
            // Ask again before deleting. A newer offer that arrived meanwhile wins and this one is not answered.
            pending = argOffer;
            pending->confirming = true;
            offeredAt = Clock::now();
            clearSince.reset();
        }
    }

    std::optional<RollbackPrompt::Answer> RollbackPrompt::take_answer(std::uint64_t argGeneration) {
        std::scoped_lock lock{mutex};
        auto taken = std::exchange(answer, std::nullopt);
        if (taken && taken->offer.generation != argGeneration) {
            return std::nullopt;
        }
        return taken;
    }

    std::string RollbackPrompt::title(const Offer& argOffer) {
        return argOffer.confirming ? "Delete History?" : "Timeline Warning";
    }

    std::string RollbackPrompt::message(const Offer& argOffer) {
        if (argOffer.confirming) {
            return "This cannot be undone.\nYour game save is not affected.";
        }
        return std::format("You went back {}.\n{} \xC2\xB7 {} came after this save.\n"
            "Keep or delete them? NPCs follow your save either way.",
            daysText(argOffer.days),
            countText(argOffer.events, "event", "events"),
            countText(argOffer.memories, "memory", "memories"));
    }

    std::vector<std::string> RollbackPrompt::buttons(const Offer& argOffer) {
        if (argOffer.confirming) {
            // A third harmless button keeps Delete in the middle, so neither the default button nor a cancel
            // that picks the first or last button can delete anything in the native message box fallback.
            return {"Cancel", "Delete", "Decide Later"};
        }
        return {"Decide Later", "Delete History", "Keep History"};
    }

}
