// POST /api/v1/npc/silent-line: synth.npc_voice.silent_line.v1 (protocol/v2/schemas/npc-silent-line.schema.json) and its
// JSON answer synth.npc_voice.silent_line.result.v1 (npc-silent-line-result.schema.json). A voiced line answers 200 with
// an audio/wav body instead of JSON.
#pragma once

#include "protocol/json.hpp"

#include <algorithm>
#include <array>
#include <cstddef>
#include <cstdint>
#include <cstdio>
#include <stdexcept>
#include <string>
#include <string_view>

namespace synth::protocol_native {

// One game line without a voice file: who says it and the subtitle's words.
struct SilentLineRequest final {
    std::uint32_t form_id{};
    std::string origin_plugin, playthrough_id, text;
};

inline std::string encode_silent_line(std::string_view session_id, std::uint64_t generation, const SilentLineRequest& request) {
    const auto valid = [](std::string_view value, std::size_t limit) {
        return !value.empty() && value.size() <= limit && json::detail::valid_utf8(value) &&
            std::ranges::none_of(value, [](unsigned char c) { return c < 0x20 || c == 0x7F; });
    };
    if (!valid(session_id, 128) || generation == 0 || generation > 9'007'199'254'740'991ULL || request.form_id == 0 ||
        !valid(request.origin_plugin, 255) || !valid(request.playthrough_id, 128) || !valid(request.text, 1000))
        throw std::invalid_argument{"invalid silent line request"};
    std::array<char, 11> form{};
    std::snprintf(form.data(), form.size(), "0x%08X", request.form_id);
    return json::write(json::Value{json::Value::Object{{"schema", "synth.npc_voice.silent_line.v1"},
        {"session_id", std::string{session_id}}, {"generation", generation}, {"form_id", std::string{form.data(), 10}},
        {"origin_plugin", request.origin_plugin}, {"playthrough_id", request.playthrough_id}, {"text", request.text}}});
}

// The JSON answer's outcome; throws on anything but a closed synth.npc_voice.silent_line.result.v1 document.
inline std::string decode_silent_line_result(std::string_view wire) {
    static constexpr std::array<std::string_view, 3> outcomes{"disabled", "skipped", "failed"};
    const auto root = json::parse(wire);
    const bool closed = root.is_object() && root.as_object().size() == 2;
    const auto* schema = closed ? root.find("schema") : nullptr;
    const auto* outcome = closed ? root.find("outcome") : nullptr;
    if (!schema || !outcome || !schema->is_string() || schema->as_string() != "synth.npc_voice.silent_line.result.v1" ||
        !outcome->is_string() || std::ranges::find(outcomes, std::string_view{outcome->as_string()}) == outcomes.end())
        throw std::invalid_argument{"invalid silent line result"};
    return outcome->as_string();
}

}  // namespace synth::protocol_native
