// POST /api/v1/player/menu-voice: synth.player_voice.menu_line.v1 (protocol/v2/schemas/player-menu-voice.schema.json) and
// its JSON answer synth.player_voice.menu_line.result.v1 (player-menu-voice-result.schema.json). A voiced line answers
// 200 with an audio/wav body instead of JSON.
#pragma once

#include "protocol/json.hpp"

#include <algorithm>
#include <array>
#include <cstddef>
#include <cstdint>
#include <cstdio>
#include <memory>
#include <stdexcept>
#include <string>
#include <string_view>
#include <vector>

namespace synth::protocol_native {

// A probe asks only whether the feature is on; a line names the player's chosen INFO and its words.
struct PlayerMenuVoiceRequest final {
    bool probe{true};
    std::uint32_t info_form_id{};
    std::string text;
    bool goodbye{};
};

struct PlayerMenuVoiceAnswer final {
    std::string outcome; // enabled, disabled, skipped, failed, or voiced for a WAV answer.
    bool skip_goodbye{};
    std::shared_ptr<const std::vector<std::byte>> audio;
};

inline constexpr std::size_t player_menu_voice_text_limit = 1000;

inline std::string encode_player_menu_voice(std::string_view session_id, std::uint64_t generation,
                                            const PlayerMenuVoiceRequest& request) {
    if (session_id.empty() || session_id.size() > 128 || generation == 0 || generation > 9'007'199'254'740'991ULL ||
        (!request.probe && (request.info_form_id == 0 || request.text.empty() ||
                            request.text.size() > player_menu_voice_text_limit || !json::detail::valid_utf8(request.text) ||
                            std::ranges::any_of(request.text, [](unsigned char c) { return c < 0x20 || c == 0x7F; }))))
        throw std::invalid_argument{"invalid player menu voice request"};
    json::Value::Object root{{"schema", "synth.player_voice.menu_line.v1"}, {"session_id", std::string{session_id}},
        {"generation", generation}, {"kind", request.probe ? "probe" : "line"}};
    if (!request.probe) {
        std::array<char, 9> form{};
        std::snprintf(form.data(), form.size(), "%08X", request.info_form_id);
        root.emplace_back("info_form_id", std::string{form.data(), 8});
        root.emplace_back("text", request.text);
        root.emplace_back("goodbye", request.goodbye);
    }
    return json::write(json::Value{std::move(root)});
}

// The JSON answer; throws on anything but a closed synth.player_voice.menu_line.result.v1 document.
inline PlayerMenuVoiceAnswer decode_player_menu_voice_result(std::string_view wire) {
    static constexpr std::array<std::string_view, 4> outcomes{"enabled", "disabled", "skipped", "failed"};
    const auto root = json::parse(wire);
    if (!root.is_object() || root.as_object().size() < 2 || root.as_object().size() > 3)
        throw std::invalid_argument{"invalid player menu voice result"};
    const auto* schema = root.find("schema");
    const auto* outcome = root.find("outcome");
    const auto* skip = root.find("skip_goodbye");
    if (!schema || !outcome || !schema->is_string() || schema->as_string() != "synth.player_voice.menu_line.result.v1" ||
        !outcome->is_string() || std::ranges::find(outcomes, std::string_view{outcome->as_string()}) == outcomes.end() ||
        (skip && !skip->is_bool()) || root.as_object().size() != (skip ? 3U : 2U))
        throw std::invalid_argument{"invalid player menu voice result"};
    return {outcome->as_string(), skip && skip->as_bool(), nullptr};
}

}  // namespace synth::protocol_native
