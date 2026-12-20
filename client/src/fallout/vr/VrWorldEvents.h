#pragma once

#include <RE/Fallout.h>
#include "core/world_event.hpp"

#include <algorithm>
#include <array>
#include <utility>
#include <chrono>
#include <map>
#include <thread>
#include <vector>

namespace synth::adapters {

// Process-lifetime sinks. Only callbacks on the installing game thread may touch the armed session.
class VrWorldEvents final : public RE::BSTEventSink<RE::TESActivateEvent>, public RE::BSTEventSink<RE::TESFurnitureEvent> {
    using Clock = core::SnapshotClock;
    using Kind = core::WorldEventKind;
    struct Observation {
        std::uint32_t base;
        Kind kind;
        Clock::time_point time;
    };

public:
    // Called on the first ready game pump before offering the paired v2 capabilities.
    bool install();

    void reset();

    // A menu or busy queue discards pending observations but does not erase admitted cooldowns.
    bool arm(bool argEnabled, bool argDetails);

    std::vector<core::WorldEvent> take(Clock::time_point argNow);

    void admitted(const std::vector<core::WorldEvent>& argEvents);

private:
    static RE::ENUM_FORM_ID type(Kind argKind);

    void record(const RE::TESObjectREFR* argActor, const RE::TESObjectREFR* argTarget, Kind argKind);

    RE::BSEventNotifyControl ProcessEvent(const RE::TESActivateEvent& argEvent, RE::BSTEventSource<RE::TESActivateEvent>*) override;

    RE::BSEventNotifyControl ProcessEvent(const RE::TESFurnitureEvent& argEvent, RE::BSTEventSource<RE::TESFurnitureEvent>*) override;

    std::thread::id thread_;
    bool checked_{}, installed_{}, armed_{}, details_{};
    std::array<Observation, core::world_event_capacity> pending_{};
    std::size_t count_{};
    std::map<std::uint32_t, Clock::time_point> recent_;
};

}  // namespace synth::adapters
