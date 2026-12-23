// One fixed operation per request. Never forward an arbitrary server field or a session id to the view.
#pragma once

#include "protocol/json.hpp"
#include <array>
#include <atomic>
#include <memory>
#include <string_view>

namespace synth::client {

// The draft code shared with NativeGlobals.php: eight switch digits, then ":" and one token per setting
// below (0 or 1, a whole number in range, or the option index). Order, keys and ranges are fixed.
struct GlobalSetting {
    std::string_view key;
    std::uint64_t minimum, maximum;
    std::array<std::string_view, 12> options{}; // Choices only.
    bool flag{};
};
inline constexpr std::array<std::string_view, 8> globalSwitches{"BGL_ENABLED", "BGL_AUTO_ENROLL",
    "BGL_ENCOUNTERS", "BGL_LIFE_ENABLED", "BGL_LIFE_LETTERS", "BGL_CONVERSATIONS", "BGL_DRIVE", "BGL_ECONOMY"};
inline constexpr std::array<GlobalSetting, 34> globalSettings{{
    {"RECHAT_MODE", 0, 3, {"tight", "conversational", "group", "random"}},
    {"ENFORCE_STRICT_RECHAT_RESPONSE", 0, 1, {}, true}, {"COMPACT_NPC_CONTEXT_HISTORY", 0, 1, {}, true},
    {"SHORT_TERM_MEMORY_IN_COMPACT_CHAT", 0, 1, {}, true}, {"PROMPT_HEAD_MARKDOWN_ENABLED", 0, 1, {}, true},
    {"RPG_COMMENTS_PARTY_CHANCE", 0, 100},
    {"GROUND_ITEMS_DESCRIPTIONS_ONLY", 0, 1, {}, true}, {"INVENTORY_ITEMS_DESCRIPTIONS_ONLY", 0, 1, {}, true},
    {"ITEM_AUTO_DESCRIPTIONS_ENABLED", 0, 1, {}, true}, {"ITEM_AUTO_DESCRIPTIONS_PER_HOUR", 1, 120},
    {"HIDE_AMBIENT_COMBAT", 0, 1, {}, true}, {"POWER_AWARENESS_ENABLED", 0, 1, {}, true},
    {"CONDITION_CONTEXT_ENABLED", 0, 1, {}, true}, {"NPC_PERCEPTION_ENABLED", 0, 1, {}, true},
    {"PROMPT_TIMESTAMP", 0, 1, {}, true},
    {"NPC_DRUNK_ENABLED", 0, 1, {}, true}, {"NPC_DRUNK_DRINKS", 1, 20},
    {"NPC_DRUNK_WINDOW_HOURS", 1, 24}, {"NPC_DRUNK_DURATION_HOURS", 1, 24},
    {"NPC_DRUNK_VOICE", 0, 1, {}, true}, {"NPC_DRUNK_STUMBLE", 0, 1, {}, true},
    {"SHORTER_NEARBY_ITEM_LIST", 0, 1, {}, true},
    {"REPLY_LANGUAGE", 0, 11, {"auto", "en", "de", "es", "fr", "ja", "it", "pt", "pl", "ru", "zh", "ko"}},
    {"RECHAT_P", 0, 100}, {"RECHAT_H", 0, 10},
    {"CONVERSATIONS_BACKGROUND", 0, 1, {}, true}, {"RPG_COMMENTS_MAX_PER_10_MINUTES", 0, 60},
    {"RPG_COMMENTS_COMPANION_CHANCE", 0, 100}, {"BORED_EVENT", 0, 100},
    {"SPEECH_OPEN_MIC", 0, 2, {"game", "on", "off"}},
    {"SPEECH_OPEN_MIC_NPC_POLICY", 0, 1, {"interrupt", "ignore"}},
    {"SPEECH_OPEN_MIC_COMBAT_PAUSE", 0, 1, {}, true},
    {"VISION_BACKGROUND_PLACES", 0, 1, {}, true}, {"VISION_BACKGROUND_NPCS", 0, 1, {}, true},
}};

struct NativeGlobals {
    std::uint64_t opening, generation, request;
    std::atomic<std::shared_ptr<const std::string>> result{};

    std::string expected{}, switches{};
    std::string edit{}; // Published to the flat pump by the result store. Never sent to the DOM.

    // Match an exact view command against the last acknowledged read or save.
    [[nodiscard]] bool accept(std::string_view argCommand, const NativeGlobals* argPrevious);
    // Only the view ids cross the DOM boundary. The host supplies all session data.
    [[nodiscard]] json::Value::Object owner() const;
    // No error text, even on malformed responses.
    [[nodiscard]] std::string unavailable() const;
    // Decode a bounded answer and compare every echoed owner field before publishing any switch.
    [[nodiscard]] std::string decode(std::string_view argBody, const json::Value::Object& argExpected);

    // A complete draft code with every token in range.
    [[nodiscard]] static bool validCode(std::string_view argCode);
    // Valid uppercase setting key matching FavoriteSettings storage syntax.
    [[nodiscard]] static bool validFavoriteKey(std::string_view argKey);
    // The draft code of a reply's values. Throws on a missing, extra, mistyped or out-of-range value.
    [[nodiscard]] static std::string encode(const json::Value& argValues);
    // The values the view shows for a valid draft code.
    [[nodiscard]] static json::Value::Object project(std::string_view argCode);
};

}  // namespace synth::client
