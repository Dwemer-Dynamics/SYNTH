// The Background Life courier's fees. See BglCourierFees.h.

#include "features/bgl/BglCourierFees.h"

#include <algorithm>
#include <format>
#include <utility>

namespace synth {

    BglCourierFees& BglCourierFees::get() {
        static BglCourierFees instance;
        return instance;
    }

    void BglCourierFees::bind(std::string_view argPlaythrough, std::uint64_t argGeneration) {
        std::scoped_lock lock{mutex};
        if (argGeneration == generation && argPlaythrough == playthrough) {
            return;
        }
        playthrough = argPlaythrough;
        generation = argGeneration;
        fees.clear();
        clearSince.reset();
        showingSince.reset();
    }

    BglCourierFees::Answer BglCourierFees::collect(std::string_view argPlaythrough, std::uint64_t argGeneration, std::uint64_t argId,
                                                   bool argRelease, std::string argTo, std::uint32_t argFee) {
        std::scoped_lock lock{mutex};
        if (generation == 0 || argGeneration != generation || playthrough.empty() || argPlaythrough != playthrough) {
            return {Refusal::not_ready};
        }
        auto* fee = find(argId);
        if (fee == nullptr) {
            if (fees.size() >= MAX_FEES) {
                const auto old = std::ranges::find_if(fees, [](const Fee& known) { return settled(known.state); });
                if (old == fees.end()) {
                    return {Refusal::full};
                }
                fees.erase(old);
            }
            fees.push_back({argId, std::move(argTo), argFee});
            fee = &fees.back();
        }
        // A charge that is running keeps its outcome; the server hears it on its next call.
        if (argRelease && (fee->state == State::waiting || fee->state == State::agreed)) {
            fee->state = State::free;
        }
        return {Refusal::none, fee->state, fee->charged};
    }

    std::optional<BglCourierFees::Box> BglCourierFees::poll(std::uint64_t argGeneration, bool argClear, Clock::time_point argNow,
                                                            const std::function<std::optional<std::uint32_t>()>& argCarried) {
        std::scoped_lock lock{mutex};
        if (generation == 0 || argGeneration != generation) {
            return std::nullopt;
        }
        if (showingSince) {
            if (argNow - *showingSince < ANSWER_TIMEOUT) {
                return std::nullopt;
            }
            showingSince.reset();
        }
        if (!argClear) {
            clearSince.reset();
            return std::nullopt;
        }
        if (!clearSince) {
            clearSince = argNow;
        }
        if (argNow - *clearSince < SETTLE_TIME) {
            return std::nullopt;
        }
        const auto fee = std::ranges::find_if(
            fees, [argNow](const Fee& known) { return known.state == State::waiting && argNow >= known.askAfter; });
        if (fee == fees.end()) {
            return std::nullopt;
        }
        fee->askAfter = argNow + RETRY_DELAY;
        const auto carried = argCarried();
        if (!carried) {
            return std::nullopt;
        }
        if (*carried == 0) {
            fee->state = State::free;
            return std::nullopt;
        }
        fee->agreed = std::min(fee->fee, *carried);
        showingSince = argNow;
        auto to = fee->to;
        std::ranges::replace_if(to, [](char c) { return static_cast<unsigned char>(c) < 0x20; }, ' ');
        const auto body = fee->agreed < fee->fee
            ? std::format("A courier asks {} caps to carry your letter to {}, but will take the {} you have.", fee->fee, to, fee->agreed)
            : std::format("A courier asks {} caps to carry your letter to {}.", fee->fee, to);
        return Box{generation, fee->letterId, "Courier", body, {"Pay", "Don't send"}};
    }

    void BglCourierFees::answered(const Box& argBox, std::uint8_t argButton) {
        std::scoped_lock lock{mutex};
        if (argBox.generation != generation) {
            return;
        }
        showingSince.reset();
        auto* fee = find(argBox.letterId);
        // A letter released while its box was open is on its way already.
        if (fee == nullptr || fee->state != State::waiting) {
            return;
        }
        if (argButton == BUTTON_PAY) fee->state = State::agreed;
        if (argButton == BUTTON_DECLINE) fee->state = State::declined;
    }

    std::optional<BglCourierFees::Charge> BglCourierFees::beginCharge(std::uint64_t argGeneration, bool argClear) {
        std::scoped_lock lock{mutex};
        if (!argClear || generation == 0 || argGeneration != generation) {
            return std::nullopt;
        }
        const auto fee = std::ranges::find(fees, State::agreed, &Fee::state);
        if (fee == fees.end()) {
            return std::nullopt;
        }
        fee->state = State::charging;
        return Charge{generation, fee->letterId, fee->agreed};
    }

    void BglCourierFees::finish(const Charge& argCharge, State argState, std::uint32_t argCharged) {
        std::scoped_lock lock{mutex};
        auto* fee = argCharge.generation == generation ? find(argCharge.letterId) : nullptr;
        if (fee == nullptr || fee->state != State::charging) {
            return;
        }
        fee->state = argState;
        fee->charged = argState == State::paid ? argCharged : 0;
    }

    BglCourierFees::Fee* BglCourierFees::find(std::uint64_t argId) {
        const auto fee = std::ranges::find(fees, argId, &Fee::letterId);
        return fee == fees.end() ? nullptr : &*fee;
    }

    bool BglCourierFees::settled(State argState) {
        return argState != State::waiting && argState != State::agreed && argState != State::charging;
    }

}
