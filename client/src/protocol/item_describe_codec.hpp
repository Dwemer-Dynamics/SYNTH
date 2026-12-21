// POST /api/v1/items/describe: synth.item.describe.v1 (protocol/v2/schemas/item-describe.schema.json) and its answer
// synth.item.describe.result.v1 (item-describe-result.schema.json).
#pragma once

#include "core/item_text.hpp"
#include "protocol/json.hpp"

#include <algorithm>
#include <array>
#include <cstdint>
#include <cstdio>
#include <stdexcept>
#include <string>
#include <string_view>

namespace synth::protocol_native {

// What the client needs to identify the item; the stats come from the runtime's copy.
struct ItemDescribeRequest final {
    std::string plugin;
    std::uint32_t local_form_id{};
    std::uint32_t runtime_form_id{};
    core::ItemTextSnapshot item;
};

[[nodiscard]] inline std::string item_form_hex(std::uint32_t value) {
    std::array<char, 9> buffer{};
    std::snprintf(buffer.data(), buffer.size(), "%08X", value);
    return std::string{buffer.data(), 8};
}

inline std::string encode_item_describe(std::string_view session_id, std::uint64_t generation, const ItemDescribeRequest& request) {
    static constexpr std::array<std::string_view, 9> types{"weapon", "armor", "aid", "book", "misc", "ammo", "key", "ingredient", "note"};
    const auto& item = request.item;
    const auto name = core::bound_reading_title(item.name);
    const auto light = (request.runtime_form_id >> 24) == 0xFEU;
    const auto local_mask = light ? 0x00000FFFU : 0x00FFFFFFU;
    if (session_id.empty() || session_id.size() > 128 || generation == 0 || generation > 9'007'199'254'740'991ULL ||
        request.plugin.empty() || request.plugin.size() > 255 || name.empty() ||
        std::ranges::find(types, std::string_view{item.form_type}) == types.end() ||
        request.local_form_id == 0 || (request.local_form_id & ~local_mask) != 0 || (request.runtime_form_id >> 24) == 0xFFU ||
        (request.runtime_form_id & local_mask) != request.local_form_id)
        throw std::invalid_argument{"invalid item describe request"};
    json::Value::Object root{{"schema", "synth.item.describe.v1"}, {"session_id", std::string{session_id}}, {"generation", generation},
        {"plugin", request.plugin}, {"local_form_id", item_form_hex(request.local_form_id)},
        {"runtime_form_id", item_form_hex(request.runtime_form_id)}, {"name", name}, {"form_type", item.form_type}};
    if (const auto text = core::bound_item_text(item.game_text); !text.empty()) root.emplace_back("game_text", text);
    if (item.value && *item.value >= 0 && *item.value <= 1'000'000'000) root.emplace_back("value", *item.value);
    if (item.weight) root.emplace_back("weight", *item.weight);
    if (item.damage) root.emplace_back("damage", *item.damage);
    if (item.armor_rating && *item.armor_rating <= 100'000) root.emplace_back("armor_rating", std::uint64_t{*item.armor_rating});
    if (const auto ammo = core::bound_reading_title(item.ammo); !ammo.empty()) root.emplace_back("ammo", ammo);
    json::Value::Array effects;
    for (const auto& effect : item.effects) {
        const auto effect_name = core::bound_reading_title(effect.name);
        if (effect_name.empty() || effects.size() == core::item_effect_limit) continue;
        json::Value::Object entry{{"name", effect_name}};
        if (effect.magnitude) entry.emplace_back("magnitude", *effect.magnitude);
        if (effect.duration && *effect.duration <= 1'000'000) entry.emplace_back("duration", std::uint64_t{*effect.duration});
        effects.emplace_back(std::move(entry));
    }
    if (!effects.empty()) root.emplace_back("effects", std::move(effects));
    return json::write(json::Value{std::move(root)});
}

// The answer's outcome; throws on anything but a closed synth.item.describe.result.v1 document.
inline std::string decode_item_describe_result(std::string_view wire) {
    static constexpr std::array<std::string_view, 8> outcomes{"disabled", "no_connector", "known", "queued", "pending", "described",
                                                              "tried", "full"};
    const auto root = json::parse(wire);
    if (!root.is_object() || root.as_object().size() != 2) throw std::invalid_argument{"invalid item describe result"};
    const auto* schema = root.find("schema");
    const auto* outcome = root.find("outcome");
    if (!schema || !outcome || !schema->is_string() || schema->as_string() != "synth.item.describe.result.v1" ||
        !outcome->is_string() || std::ranges::find(outcomes, std::string_view{outcome->as_string()}) == outcomes.end())
        throw std::invalid_argument{"invalid item describe result"};
    return outcome->as_string();
}

}  // namespace synth::protocol_native
