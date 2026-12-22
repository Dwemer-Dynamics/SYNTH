#pragma once

// Native Fallout 4 VR context sources behind [VRContext] (VR lane VR10b). Every address ID they use is checked in the
// loaded VR Address Library at plugin load, and core::vr_native_context only reports what passed. None of it has run in
// a headset, so both switches default off.
//
// - Book text: TESActivateEvent source (166230), TESDescription::GetDescription (523613), the UI singleton and menu map
//   lock (548587, 578487), the form map and its lock (422985, 691815, 1573164), the player (303410), the plugin getter
//   (1376557), the string pool (1204430, 1390486, 507142, 345043) and the memory manager (343176, 652767, 1582181).
//   166230 is in VR Address Library v1.14.0 but not v1.13.1, so an older library leaves book text off.
// - Message box: MessageMenuManager singleton (959572) and Create (89563), both in v1.13.1 and v1.14.0.

#include "core/reading_event.hpp"
#include <RE/Fallout.h>
#include <optional>
#include <thread>

namespace synth::adapters {

// Plugin load, once. Publishes the message box result; book text is published by VrBookReads::install().
void checkVrContextSources();

// A book the player opens in the world, read from its form: the player's activation of a BOOK, then BookMenu opening
// within three seconds. Pip-Boy reads, paper notes and terminals are not covered.
class VrBookReads final : public RE::BSTEventSink<RE::TESActivateEvent> {
    using Clock = core::SnapshotClock;

public:
    // Game thread, before the first session. Registers only when every book text ID was mapped at load.
    bool install();

    // A new save or session retirement: forget a half-observed open.
    void reset();

    // Game pump, every frame and inside menus. At most one reading per BookMenu opening; serial left for the session.
    std::optional<core::ReadingEvent> poll(Clock::time_point argNow);

private:
    RE::BSEventNotifyControl ProcessEvent(const RE::TESActivateEvent& argEvent, RE::BSTEventSource<RE::TESActivateEvent>*) override;

    std::thread::id thread_;
    bool installed_{}, open_{};
    std::uint32_t candidate_{};
    Clock::time_point candidateAt_{};
};

}  // namespace synth::adapters
