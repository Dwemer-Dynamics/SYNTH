#pragma once

#include "core/generation.hpp"

// Flat-only shared PrismaUI Confirmation Dialog (SYNTH/confirmation.html): presents trade purchases
// (Buy / Cancel), caps payments (Give Caps / Cancel), and player-confirmed actions / Hypnosis (Allow / Cancel)
// directly via PrismaUI without requiring F4SE Menu Framework. Strictly excluded from SYNTHVR.dll and non-PrismaUI builds.
namespace synth::adapters::flat_confirmation_view {

#if defined(SYNTH_PRISMA_F4) && !defined(SYNTH_WITH_F4SEVR)
// Game thread. Probes PrismaUI availability and marks trade/action confirmation prompts installed when available.
void init() noexcept;
// Game thread, every frame. Pumps pending trade and action/payment prompts into SYNTH/confirmation.html.
void pump(core::RuntimeGeneration generation, bool blocked) noexcept;
bool available() noexcept;
bool active() noexcept;
// Retires any open confirmation dialog (cancelling its prompt) and destroys the view.
void close() noexcept;
#else
inline void init() noexcept {}
inline void pump(core::RuntimeGeneration, bool) noexcept {}
inline bool available() noexcept { return false; }
inline bool active() noexcept { return false; }
inline void close() noexcept {}
#endif

}  // namespace synth::adapters::flat_confirmation_view
