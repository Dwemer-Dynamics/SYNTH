#pragma once

#include <RE/A/Actor.h>
#include <RE/T/TESForm.h>
#include <array>
#include <chrono>
#include <cstdint>

namespace synth::adapters {

// Dead NPCs of this load, by form ID, watched for a return to life (console resurrect, a script or a mod keep the same
// reference). Flat game pump only; never used under VR. Essential NPCs are downed, never dead, so they are never watched.
class FlatResurrections final {
public:
    using Clock = std::chrono::steady_clock;
    static constexpr std::size_t capacity = 32;
    static constexpr auto poll_interval = std::chrono::seconds{2};
    static constexpr std::uint8_t confirm_polls = 2;

    void reset() noexcept { watched_ = {}; next_poll_ = {}; }

    // A committed death of this load; the oldest entry gives way when full. The player is never watched.
    void remember(std::uint32_t actor, Clock::time_point now) noexcept {
        if (actor == 0 || actor == 0x14 || actor == UINT32_MAX) return;
        Entry* slot = nullptr;
        for (auto& entry : watched_) if (entry.actor == actor) { slot = &entry; break; }
        if (!slot) for (auto& entry : watched_) if (entry.actor == 0) { slot = &entry; break; }
        if (!slot) {
            slot = &watched_[0];
            for (auto& entry : watched_) if (entry.since < slot->since) slot = &entry;
        }
        *slot = {actor, 0, now};
    }

    // Every 2 s: a watched actor that is loaded, enabled and alive on 2 polls in a row is passed to report once and
    // forgotten. report returns false when it could not queue the event, and the actor is then checked again next poll.
    template <class Report>
    void poll(Clock::time_point now, Report&& report) {
        if (now < next_poll_) return;
        next_poll_ = now + poll_interval;
        for (auto& entry : watched_) {
            if (entry.actor == 0) continue;
            auto* actor = RE::TESForm::GetFormByID<RE::Actor>(entry.actor);
            const bool alive = actor && !actor->IsDeleted() && !actor->IsDisabled() && actor->Get3D() && !actor->IsDead(false);
            entry.alive_polls = alive ? static_cast<std::uint8_t>(entry.alive_polls + (entry.alive_polls < confirm_polls)) : 0;
            if (entry.alive_polls >= confirm_polls && report(entry.actor)) entry = {};
        }
    }

private:
    struct Entry final {
        std::uint32_t actor{};
        std::uint8_t alive_polls{};
        Clock::time_point since{};
    };
    std::array<Entry, capacity> watched_{};
    Clock::time_point next_poll_{};
};

} // namespace synth::adapters
