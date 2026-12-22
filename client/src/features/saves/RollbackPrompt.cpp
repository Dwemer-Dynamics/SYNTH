// Keep/Delete question of history recorded after a loaded save. See RollbackPrompt.h.

#include "features/saves/RollbackPrompt.h"

#include <format>
#include <utility>

namespace synth {

    RollbackPrompt& RollbackPrompt::get() {
        static RollbackPrompt instance;
        return instance;
    }

    void RollbackPrompt::offer(Offer argOffer, Clock::time_point argNow) {
        std::scoped_lock lock{mutex};
        pending = argOffer;
        offeredAt = argNow;
        clearSince.reset();
    }

    std::optional<RollbackPrompt::Offer> RollbackPrompt::poll(std::uint64_t argGeneration, bool argClear, Clock::time_point argNow) {
        std::scoped_lock lock{mutex};
        if (!pending) {
            return std::nullopt;
        }
        if (pending->generation != argGeneration || argNow - offeredAt >= GIVE_UP_AFTER) {
            pending.reset();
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
        const auto shown = *pending;
        pending.reset();
        return shown;
    }

    void RollbackPrompt::answered(const Offer& argOffer, std::uint8_t argButton) {
        std::scoped_lock lock{mutex};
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
        const auto events = argOffer.events == 1 ? std::string("1 conversation event") : std::format("{} conversation events", argOffer.events);
        return std::format("You loaded an earlier save.\n{} came after this save.\nKeep them as another timeline, or delete them?", events);
    }

    std::vector<std::string> RollbackPrompt::buttons(const Offer& argOffer) {
        if (argOffer.confirming) {
            // CHIM 4 asks Cancel or Delete. A third harmless button keeps Delete in the middle, so neither the default
            // button nor a cancel that picks the first or last button can delete anything.
            return {"Cancel", "Delete", "Decide Later"};
        }
        return {"Decide Later", "Delete History", "Keep History"};
    }

}
