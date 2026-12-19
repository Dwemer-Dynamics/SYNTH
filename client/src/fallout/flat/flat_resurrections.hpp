#pragma once

#include <RE/A/Actor.h>
#include <RE/T/TESForm.h>
#include "core/runtime_actors.hpp"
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

    // A committed death of this load. The client cannot see the server's registry, so a runtime actor SYNTH never named
    // (a leveled raider or creature) counts as unregistered: when full, the oldest of those gives way first, and only
    // then the oldest of the rest. The player is never watched.
    void remember(std::uint32_t actor, Clock::time_point now) {
        if (actor == 0 || actor == 0x14 || actor == UINT32_MAX) return;
        const bool named = !core::runtime_form_id(actor) || core::runtime_actor_store().known(actor);
        Entry* slot = nullptr;
        for (auto& entry : watched_) if (entry.actor == actor) { slot = &entry; break; }
        if (!slot) for (auto& entry : watched_) if (entry.actor == 0) { slot = &entry; break; }
        if (!slot) {
            for (auto& entry : watched_)
                if (!slot || entry.named < slot->named || (entry.named == slot->named && entry.since < slot->since)) slot = &entry;
            if (slot->named && !named) return;
        }
        *slot = {actor, 0, named, now};
    }

    // Every 2 s: a watched actor that is loaded, enabled and alive on 2 polls in a row is passed to report once and
    // forgotten. report returns false when it could not queue the event, and the actor is then checked again next poll.
    // An actor whose reference is gone or deleted cannot come back as the same reference, so its slot is freed.
    template <class Report>
    void poll(Clock::time_point now, Report&& report) {
        if (now < next_poll_) return;
        next_poll_ = now + poll_interval;
        for (auto& entry : watched_) {
            if (entry.actor == 0) continue;
            auto* actor = RE::TESForm::GetFormByID<RE::Actor>(entry.actor);
            if (!actor || actor->IsDeleted()) { entry = {}; continue; }
            const bool alive = !actor->IsDisabled() && actor->Get3D() && !actor->IsDead(false);
            entry.alive_polls = alive ? static_cast<std::uint8_t>(entry.alive_polls + (entry.alive_polls < confirm_polls)) : 0;
            if (entry.alive_polls >= confirm_polls && report(entry.actor)) entry = {};
        }
    }

private:
    struct Entry final {
        std::uint32_t actor{};
        std::uint8_t alive_polls{};
        bool named{}; // not a runtime actor SYNTH never named
        Clock::time_point since{};
    };
    std::array<Entry, capacity> watched_{};
    Clock::time_point next_poll_{};
};

} // namespace synth::adapters
