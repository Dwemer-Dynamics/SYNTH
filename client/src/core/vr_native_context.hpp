#pragma once

#include <atomic>

// Native Fallout 4 VR context sources whose address IDs the VR adapter found in the loaded VR Address Library
// (fallout/vr/VrContextSources.h). The adapter sets them on the game thread before the first session starts, and
// capability composition reads them. The flat client never sets them.
namespace synth::core::vr_native_context {

inline std::atomic_bool book_text{};      // The book-open sink is installed and the form text reader is mapped.
inline std::atomic_bool message_box{};    // The game's message box is mapped.
inline std::atomic_bool detail_events{};  // The VR detail world-event sinks and perk reader are mapped and installed.
inline std::atomic_bool frik_present{};   // FRIK API v2 is enabled and resolved.
inline std::atomic_bool bring_npc{};      // VrNpcAction travel bindings and mappings are ready for action.bring_npc.

}  // namespace synth::core::vr_native_context
