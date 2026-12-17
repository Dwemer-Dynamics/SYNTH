#pragma once

#include "protocol/v1_codec.hpp"

#include <random>

namespace synth::protocol_native::recent_history {
// Do not reuse discovery across requests. An older route may expose unknown bodies to extensions.
inline std::string nonce() {
    std::random_device random;
    std::uniform_int_distribution<unsigned> digit{0, 15};
    std::string value(32, '0');
    for (auto& c : value) c = "0123456789abcdef"[digit(random)];
    return value;
}

inline bool supported(std::string_view body, std::string_view challenge) {
    const auto reply = json::parse(body, {.maximum_bytes = 256, .maximum_depth = 2, .maximum_object_members = 5});
    return reply.as_object().size() == 5 && boolean(reply, "ok") && boolean(reply, "supported") &&
        text(reply, "type") == "history.recent.probe" && integer(reply, "version") == 1 &&
        text(reply, "nonce") == challenge;
}

struct Result {
    std::uint64_t lines{};
    std::string ticket;
};

// Only the placed target of the acknowledged publication can own a selection.
template<class Receipt>
inline json::Value::Object owner(const Receipt& scene, const std::string& request, std::uint64_t count, bool confirm) {
    constexpr auto limit = 9007199254740991ULL;
    const auto id = [](std::string_view value) {
        constexpr std::string_view chars = "abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789";
        return !value.empty() && value.size() <= 128 && chars.find(value.front()) != chars.npos &&
            value.find_first_not_of("abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789._:-") == value.npos;
    };
    if (!scene.target || !id(scene.session_id) || !id(scene.playthrough_id) || !id(scene.context_request_id) ||
        !id(request) || !scene.generation.valid() || scene.generation.value() > limit || !scene.sequence ||
        scene.sequence > limit || (count != 5 && count != 10 && count != 20 && count != 50 && count != 100))
        throw std::invalid_argument{"invalid recent history owner"};
    const auto& [form, plugin] = *scene.target;
    if (form.size() != 10 || !form.starts_with("0x") || form == "0x00000000" || is_player_form_id(form) ||
        form.find_first_not_of("0123456789abcdefABCDEF", 2) != form.npos ||
        ((form[2] == 'F' || form[2] == 'f') && (form[3] == 'F' || form[3] == 'f')) ||
        plugin.size() <= 4 || plugin.size() > 255 || plugin.find_first_of("/\\") != plugin.npos ||
        std::ranges::any_of(plugin, [](unsigned char c) { return c < 32; }))
        throw std::invalid_argument{"invalid recent history target"};
    auto suffix = plugin.substr(plugin.size() - 4);
    for (auto& c : suffix) if (c >= 'A' && c <= 'Z') c += 'a' - 'A';
    if (suffix != ".esp" && suffix != ".esm" && suffix != ".esl")
        throw std::invalid_argument{"invalid recent history plugin"};
    return object({{"type", confirm ? "history.recent.confirm" : "history.recent.offer"},
        {"playthrough_id", scene.playthrough_id}, {"session_id", scene.session_id},
        {"generation", scene.generation.value()}, {"context_request_id", scene.context_request_id},
        {"context_sequence", scene.sequence}, {"form_id", form}, {"origin_plugin", plugin},
        {"request_id", request}, {"count", count}});
}

// Compare every echoed field including its JSON type. The parser rejects duplicate keys.
inline Result decode(std::string_view body, const json::Value::Object& expected, std::uint64_t found) {
    const auto reply = json::parse(body, {.maximum_bytes = 2048, .maximum_depth = 2, .maximum_object_members = 14});
    if (!boolean(reply, "ok") || reply.as_object().size() != expected.size() + (found ? 3 : 4) ||
        text(reply, "status") != (found ? "deleted" : "offered"))
        throw std::invalid_argument{"invalid recent history reply"};
    for (const auto& [key, value] : expected)
        if (required(reply, key) != value) throw std::invalid_argument{"recent history owner mismatch"};
    if (found) {
        if (integer(reply, "deleted") != found) throw std::invalid_argument{"unexpected deletion count"};
        return {found, {}};
    }
    Result result{integer(reply, "found"), text(reply, "offer")};
    if (!result.lines || result.lines > integer(reply, "count") || result.ticket.size() != 64 ||
        result.ticket.find_first_not_of("0123456789abcdef") != std::string::npos)
        throw std::invalid_argument{"invalid recent history offer"};
    return result;
}
}  // namespace synth::protocol_native::recent_history
