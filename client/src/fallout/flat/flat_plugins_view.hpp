#pragma once

#include "core/generation.hpp"

#include <cstdint>
#include <string>

// Flat-only in-game Plugins window (SYNTH/plugins.html): lists installed server extensions, switches them on/off,
// triggers Scan, edits their dynamic settings forms from GET/PATCH /api/v1/extensions/{id}/settings?for=game, and
// opens a plugin's own web page through flat_server_page. Strictly excluded from SYNTHVR.dll and non-PrismaUI builds.
namespace synth::adapters::flat_plugins_view {

struct PumpResult final {
    const char* notice{nullptr};
    bool sync_refresh_needed{false};
    std::string open_web_page_url;
};

#if defined(SYNTH_PRISMA_F4) && !defined(SYNTH_WITH_F4SEVR)
// Game thread. Queues opening the native Plugins window for the current game generation.
// Returns false when PrismaUI is unavailable or the server address is invalid; the caller falls back to the desktop browser.
bool open(std::string base_url, std::uint32_t connect_timeout_ms, core::RuntimeGeneration generation);
// Game thread, every frame. Advances loading, drains JS commands and async HTTP completions, and closes on game change,
// game menu, lost focus, or window close.
PumpResult pump(core::RuntimeGeneration generation, bool blocked);
bool active() noexcept;
// Retires the opening, cancels in-flight plugin requests, releases focus, and destroys the view.
void close() noexcept;
#else
inline bool open(std::string, std::uint32_t, core::RuntimeGeneration) { return false; }
inline PumpResult pump(core::RuntimeGeneration, bool) { return {}; }
inline bool active() noexcept { return false; }
inline void close() noexcept {}
#endif

}  // namespace synth::adapters::flat_plugins_view
