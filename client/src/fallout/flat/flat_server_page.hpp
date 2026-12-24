#pragma once

#include "core/generation.hpp"

#include <string>

// The in-game server page (SYNTH/browser.html): one of the configured server's own dashboard pages in a frame,
// with a title strip, Close and a close confirmation, as CHIM 4's server browser. The remote page gets no native
// listener. Flat only; VR and hosts without PrismaUI keep the system browser.
namespace synth::adapters::flat_server_page {

#if defined(SYNTH_PRISMA_F4) && !defined(SYNTH_WITH_F4SEVR)
// Game thread. Queues a natively built dashboard URL for the given game. False when PrismaUI is unavailable or the
// URL is not one the frame may show; the caller then uses the system browser.
bool request(std::string url, core::RuntimeGeneration generation);
// Game thread, every frame. Opens a queued page once no other view holds focus, and closes the page on a game
// change, a game menu, lost focus or the page's confirmed Close. Returns a notice for the player, or nullptr.
const char* pump(core::RuntimeGeneration generation, bool blocked);
bool active() noexcept;
// Discards the page and any drafts in it; server saves already submitted are not rolled back.
void close() noexcept;
#else
inline bool request(std::string, core::RuntimeGeneration) { return false; }
inline const char* pump(core::RuntimeGeneration, bool) { return nullptr; }
inline bool active() noexcept { return false; }
inline void close() noexcept {}
#endif
}
