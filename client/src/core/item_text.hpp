// Automatic item descriptions: the game's own text and stats of one base item, copied on the game thread by the runtime
// adapter (IFalloutRuntime::read_item_text) and sent as synth.item.describe.v1 (protocol/v2/schemas/item-describe.schema.json).
#pragma once

#include "core/reading_event.hpp"

#include <cmath>
#include <cstdint>
#include <optional>
#include <string>
#include <string_view>
#include <vector>

namespace synth::core {

inline constexpr std::size_t item_text_limit = 1000;   // code points of game_text
inline constexpr std::size_t item_effect_limit = 8;

struct ItemTextEffect final {
    std::string name;
    std::optional<double> magnitude;
    std::optional<std::uint32_t> duration;  // seconds
};

// Engine-free copy of a base item. Empty strings and nullopt mean the game had nothing to say.
struct ItemTextSnapshot final {
    std::string form_type;  // weapon, armor, aid, book, misc, ammo, key, ingredient or note
    std::string name;
    std::string game_text;
    std::optional<std::int64_t> value;
    std::optional<double> weight, damage;
    std::optional<std::uint32_t> armor_rating;
    std::string ammo;
    std::vector<ItemTextEffect> effects;
};

// One line of the game's item text: markup and control characters removed, at most item_text_limit code points.
[[nodiscard]] inline std::string bound_item_text(std::string_view raw) {
    bool cut = false;
    return reading_detail::prefix(reading_detail::squeeze(reading_detail::clean(raw, false)), item_text_limit, cut);
}

// A finite, non-negative stat within the wire bound, else nullopt.
[[nodiscard]] inline std::optional<double> bound_item_stat(double value, double maximum) noexcept {
    if (!std::isfinite(value) || value < 0.0 || value > maximum) return std::nullopt;
    return std::round(value * 100.0) / 100.0;
}

}  // namespace synth::core
