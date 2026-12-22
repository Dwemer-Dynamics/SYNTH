#pragma once

#include <atomic>

// Native Fallout 4 VR context sources whose address IDs the VR adapter found in the loaded VR Address Library
// (fallout/vr/VrContextSources.h). The adapter sets them on the game thread before the first session starts, and
// capability composition reads them. The flat client never sets them.
namespace synth::core::vr_native_context {

inline std::atomic_bool book_text{};    // The book-open sink is installed and the form text reader is mapped.
inline std::atomic_bool message_box{};  // The game's message box is mapped.

}  // namespace synth::core::vr_native_context
