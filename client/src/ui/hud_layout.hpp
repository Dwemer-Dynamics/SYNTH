#pragma once

#include "core/config.hpp"

#include <algorithm>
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

// Corner order is top left, top right, bottom left, bottom right.
// Pass actual content visibility so empty history never reserves space.
[[nodiscard]] inline HudLayout hud_layout(float x, float y, float width, float height,
                                          config::HudCorners corners, bool context, bool status, float font) {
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

enum class HudPanel { context, status };
enum class HudSave { saved, invalid, stale, write_failed, unconfirmed };

// Serialize comparison and single-key persistence with all other local settings edits.
// Never publish a speculative pair. A post-write read failure requires a fresh load.
template<class Store, class Live, class Write>
[[nodiscard]] HudSave save_hud_corner(const Store& store, config::HudCorners expected, HudPanel panel,
                                      std::string_view value, Live valid, Write write) {
    if ((panel != HudPanel::context && panel != HudPanel::status) ||
        value.size() != 1 || value.front() < '0' || value.front() > '3') return HudSave::invalid;
    const auto lock = store.lock();
    if (!valid()) return HudSave::stale;
    try {
        if (store.load().hud_corners != expected || !valid()) return HudSave::stale;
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
