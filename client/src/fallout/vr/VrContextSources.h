#pragma once

// Native Fallout 4 VR context sources behind [VRContext] (VR lane VR10b + A107-VR2). Every address ID they use is
// checked in the loaded VR Address Library at plugin load, and core::vr_native_context only reports what passed.
// None of it has run in a headset, so every switch defaults off.
//
// - Reading text (book, magazine, terminal & holotape): TESActivateEvent source (166230),
//   TESDescription::GetDescription (523613), UI singleton & menu map lock (548587, 578487), form map & lock (422985,
//   691815, 1573164), player (303410), plugin getter (1376557), string pool (1204430, 1390486, 507142, 345043),
//   memory manager (343176, 652767, 1582181), TESFullName sparse map (226372) and terminal/UI helper (1372435).
// - Message box: MessageMenuManager singleton (959572) and Create (89563), both in v1.13.1 and v1.14.0.

#include "core/reading_event.hpp"
#include "fallout/holotape_reading.hpp"
#include <RE/Fallout.h>
#include <optional>
#include <string>
#include <thread>

namespace synth::adapters {

// Plugin load, once. Publishes the message box result; reading text is published by VrBookReads::install().
void checkVrContextSources();

// Books/magazines opened in the world plus opened TerminalMenu text entries, terminal screens, terminal-launched
// holotapes and holotapes the player starts (the player's current holotape changing), read from verified CommonLibF4VR
// forms/menus. Pip-Boy book reads and paper notes stay excluded.
class VrBookReads final : public RE::BSTEventSink<RE::TESActivateEvent> {
    using Clock = core::SnapshotClock;

public:
    // Game thread, before the first session. Registers only when every reading text ID was mapped at load.
    bool install();

    // A new save or session retirement: forget half-observed book and terminal state.
    void reset();

    // Game pump, every frame and inside menus. At most one reading per call; serial left for the session.
    std::optional<core::ReadingEvent> poll(Clock::time_point argNow);

private:
    RE::BSEventNotifyControl ProcessEvent(const RE::TESActivateEvent& argEvent,
                                          RE::BSTEventSource<RE::TESActivateEvent>*) override;

    std::optional<core::ReadingEvent> poll_terminal(RE::UI& ui, Clock::time_point argNow);
    static std::string text_of(const RE::BGSLocalizedString& value);
    static std::string terminal_screen_text(const RE::BGSTerminal& terminal);
    static std::optional<core::ReadingEvent> make_reading(core::ReadingKind kind, const RE::TESForm& form,
                                                          std::string_view title, std::string_view raw_text,
                                                          Clock::time_point argNow);

    std::thread::id thread_;
    bool installed_{}, open_{}, terminal_open_{};
    int terminal_mode_{-1};
    std::string terminal_key_;
    std::uint32_t candidate_{};
    Clock::time_point candidateAt_{};
    holotape_reading::PlayWatch holotapes_;
};

}  // namespace synth::adapters
