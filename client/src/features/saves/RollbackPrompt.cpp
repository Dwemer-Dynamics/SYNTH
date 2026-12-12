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
        if (argNow - *clearSince < SETTLE_TIME) {
            return std::nullopt;
        }
        const auto shown = *pending;
        pending.reset();
        return shown;
    }

    void RollbackPrompt::answered(const Offer& argOffer, std::uint8_t argButton) {
        if (argButton != BUTTON_KEEP && argButton != BUTTON_DELETE) {
            return;
        }
        std::scoped_lock lock{mutex};
        answer = Answer{argOffer, argButton == BUTTON_DELETE ? Decision::discard : Decision::keep};
    }

    std::optional<RollbackPrompt::Answer> RollbackPrompt::take_answer(std::uint64_t argGeneration) {
        std::scoped_lock lock{mutex};
        auto taken = std::exchange(answer, std::nullopt);
        if (taken && taken->offer.generation != argGeneration) {
            return std::nullopt;
        }
        return taken;
    }

    std::string RollbackPrompt::message(const Offer& argOffer) {
        const auto events = argOffer.events == 1 ? std::string("1 conversation event") : std::format("{} conversation events", argOffer.events);
        return std::format("You loaded an earlier save. SYNTH recorded {} after this point. Keep them as another timeline, delete them, or decide later?",
            events);
    }

}
