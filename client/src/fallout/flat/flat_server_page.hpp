#pragma once

#include "core/generation.hpp"

#include <string>

// The in-game server page (SYNTH/browser.html): one of the configured server's own dashboard pages in a frame,
// with a title strip, Close and a close confirmation, as CHIM 4's server browser. The remote page gets no native
// listener. Flat only; VR and hosts without PrismaUI keep the system browser.
namespace synth::adapters::flat_server_page {

// Fixed dashboard pages that the in-game server browser shell may frame.
enum class BrowserPage : unsigned char {
    home,
    background_life,
    background_life_history,
    player,
    narrators,
    narrator_diary,
    models,
    profiles,
    prompts,
    npcs,
    settings,
    server_plugins,
};

// Builds the fixed Narrator Diary embedded dashboard URL for one active save load.
[[nodiscard]] inline std::string narrator_diary_url(std::string_view base_url,
                                                    std::string_view playthrough_id,
                                                    std::string_view session_id) {
    if (base_url.empty() || playthrough_id.empty() || session_id.empty()) return {};
    std::string url{base_url};
    if (url.back() != '/') url.push_back('/');
    url += "ui/?section=roleplay&tab=diaries#narrator/";
    url += playthrough_id;
    url.push_back('/');
    url += session_id;
    return url;
}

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
