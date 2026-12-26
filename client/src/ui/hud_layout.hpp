#pragma once

#include "core/config.hpp"

#include <algorithm>
#include <atomic>
#include <cmath>
#include <optional>
#include <string_view>

namespace synth::ui {

struct HudBox {
    float x, y, width, height;
};

struct HudLayout {
    std::optional<HudBox> context;
    std::optional<HudBox> status;
};

// Game thread writes, render thread reads: the flat Prisma Recent Context viewer is on screen, so the
// native passive caption stays hidden and the status card stacks inward from the viewer instead.
inline std::atomic_bool prisma_recent_shown{false};

// Game thread writes, render thread reads: flat PrismaUI owns the Info HUD and Confirmation dialog,
// keeping the legacy ImGui status HUD and trade/confirm windows suppressed while PrismaUI is active.
inline std::atomic_bool prisma_info_hud_owned{false};
inline std::atomic_bool prisma_info_hud_shown{false};
inline std::atomic_bool prisma_confirmation_owned{false};

// Session-live Info HUD toggle (initialized from [Menu] ShowInfoHud, toggled by [Hotkeys] ChatStatus
// and the Master Menu Info HUD tile). Works independently of F4SE Menu Framework.
inline std::atomic_bool info_hud_enabled{false};
inline std::atomic_bool info_hud_initialized{false};

inline void init_info_hud_enabled(bool startup_default) noexcept {
    bool expected = false;
    if (info_hud_initialized.compare_exchange_strong(expected, true, std::memory_order_acq_rel)) {
        info_hud_enabled.store(startup_default, std::memory_order_release);
    }
}

[[nodiscard]] inline bool toggle_info_hud_enabled() noexcept {
    info_hud_initialized.store(true, std::memory_order_release);
    const bool next = !info_hud_enabled.load(std::memory_order_acquire);
    info_hud_enabled.store(next, std::memory_order_release);
    return next;
}

[[nodiscard]] inline bool is_info_hud_enabled() noexcept {
    return info_hud_enabled.load(std::memory_order_acquire);
}

// Session-live Recent Context toggle (initialized from [Menu] RecentContext, toggled by [Hotkeys] RecentContext
// and kept in sync when [Menu] RecentContext changes in Settings). Works independently of F4SE Menu Framework.
inline std::atomic_bool recent_context_enabled{false};
inline std::atomic_bool recent_context_initialized{false};

inline void init_recent_context_enabled(bool startup_default) noexcept {
    bool expected = false;
    if (recent_context_initialized.compare_exchange_strong(expected, true, std::memory_order_acq_rel)) {
        recent_context_enabled.store(startup_default, std::memory_order_release);
    }
}

inline void set_recent_context_enabled(bool enabled) noexcept {
    recent_context_initialized.store(true, std::memory_order_release);
    recent_context_enabled.store(enabled, std::memory_order_release);
}

[[nodiscard]] inline bool toggle_recent_context_enabled() noexcept {
    recent_context_initialized.store(true, std::memory_order_release);
    const bool next = !recent_context_enabled.load(std::memory_order_acquire);
    recent_context_enabled.store(next, std::memory_order_release);
    return next;
}

[[nodiscard]] inline bool is_recent_context_enabled() noexcept {
    return recent_context_enabled.load(std::memory_order_acquire);
}

// Corner order is top left, top right, bottom left, bottom right.
// Pass actual content visibility so empty history never reserves space.
// overlay: the Prisma viewer holds the context corner (CHIM 4 geometry: 10vh from the top or 19vh from
// the bottom, at most 300px or 32vh tall); context must then be false.
[[nodiscard]] inline HudLayout hud_layout(float x, float y, float width, float height,
                                          config::HudCorners corners, bool context, bool status, float font,
                                          bool overlay = false) {
    HudLayout result;
    if (!(width > 0 && height > 0 && std::isfinite(x + width) && std::isfinite(y + height))) return result;
    if (corners.context > 3 || corners.status > 3) return result;

    const auto place = [&](unsigned corner, float side, float inset, float w, float h) {
        return HudBox{x + (corner % 2 ? width - side - w : side),
                      y + (corner >= 2 ? height - inset - h : inset), w, h};
    };
    const float w = std::min(width * 0.42f, 560.0f);
    const float h = std::min(height * 0.24f, 200.0f);
    if (context && w >= 32 && h >= 32 && w + 16 <= width && h + 16 <= height)
        result.context = place(corners.context, 16, 16, w, h);

    if (!status || !(font > 0)) return result;
    const float card_width = std::clamp(font * 16, 208.0f, 280.0f);
    const float card_height = std::ceil(5 * font + 48);
    float inset = height * 0.10f;
    if (result.context && corners.context == corners.status)
        inset += std::min(300.0f, height * 0.32f) + 14;
    else if (overlay && corners.context == corners.status)
        inset = height * (corners.status >= 2 ? 0.19f : 0.10f) + std::min(300.0f, height * 0.32f) + 14;
    if (card_width + 20 > width || inset + card_height > height) return result;
    const auto card = place(corners.status, 20, inset, card_width, card_height);
    if (result.context) {
        const auto& box = *result.context;
        if (card.x < box.x + w && box.x < card.x + card_width &&
            card.y < box.y + h && box.y < card.y + card_height) return result;
    }
    result.status = card;
    return result;
}

enum class HudPanel { context, status, recent };
enum class HudSave { saved, invalid, stale, write_failed, unconfirmed };

// Serialize comparison and single-key persistence with all other local settings edits.
// Never publish a speculative pair. A post-write read failure requires a fresh load.
template<class Store, class Live, class Write>
[[nodiscard]] HudSave save_hud_corner(const Store& store, config::HudCorners expected, HudPanel panel,
                                      std::string_view value, Live valid, Write write) {
    const bool recent = panel == HudPanel::recent;
    if ((panel != HudPanel::context && panel != HudPanel::status && !recent) ||
        value.size() != 1 || value.front() < '0' || value.front() > (recent ? '1' : '3')) return HudSave::invalid;
    const auto lock = store.lock();
    if (!valid()) return HudSave::stale;
    try {
        if (store.load().hud_corners != expected || !valid()) return HudSave::stale;
        // The Recent Context switch shares the pair's stale check and is stored as a boolean.
        if (recent) {
            const bool on = value.front() == '1';
            if (expected.recent == on) return HudSave::saved;
            expected.recent = on;
            if (!write("RecentContext", on ? "true" : "false")) return HudSave::write_failed;
            return store.load().hud_corners == expected ? HudSave::saved : HudSave::unconfirmed;
        }
        const bool context = panel == HudPanel::context;
        auto& target = context ? expected.context : expected.status;
        const auto corner = static_cast<unsigned>(value.front() - '0');
        if (target == corner) return HudSave::saved;
        target = corner;
        if (!write(context ? "ContextCorner" : "InfoHudCorner", value)) return HudSave::write_failed;
        return store.load().hud_corners == expected ? HudSave::saved : HudSave::unconfirmed;
    } catch (const std::exception&) {
        return HudSave::unconfirmed;
    }
}

}  // namespace synth::ui
