// Encode the ordered Director selection shared by the probe and submission.
#pragma once

#include "media_fetch/media_fetch.hpp"
#include "protocol/v1_codec.hpp"

#include <chrono>
#include <mutex>
#include <set>
#include <span>

namespace synth::client::director {

struct Actor {
    std::string form_id, origin_plugin, playthrough_id;
};

struct Selection {
    protocol_native::EventContext context;
    std::vector<Actor> cast;
    std::variant<std::string, protocol_native::Media> input;
    std::uint64_t model_slot{1};
    std::string model_mode;
};

struct Fence {
    std::uint64_t connection{}, grant_serial{}, applied{}, selection_serial{};
    std::string epoch, binding;
    bool operator==(const Fence&) const = default;
};

namespace detail {
// Only the typed event builder supplies keys. Preserve the order of every array.
inline json::Value ordered(const json::Value& value) {
    if (value.is_object()) {
        auto fields = value.as_object();
        std::ranges::sort(fields, {}, &json::Value::Object::value_type::first);
        for (auto& [key, child] : fields) child = ordered(child);
        return fields;
    }
    if (value.is_array()) {
        auto entries = value.as_array();
        for (auto& child : entries) child = ordered(child);
        return entries;
    }
    if (std::holds_alternative<double>(value.storage())) throw std::invalid_argument{"floating point event"};
    return value;
}

// Validate the cast and negotiation before hashing the canonical server event.
inline std::string event_bytes(const Selection& selection) {
    using namespace protocol_native;
    const auto& ctx = selection.context;
    if (ctx.protocol_version != 2 || !ctx.generation || ctx.generation > core::RuntimeGeneration::maximum_wire_value ||
        !runtime::social_id(ctx.session_id) || !runtime::social_id(ctx.request_id) || !runtime::social_id(ctx.turn_id) ||
        (ctx.runtime_variant != "flat" && ctx.runtime_variant != "vr") ||
        ctx.client_version.empty() || ctx.client_version.size() > 64 || ctx.runtime_version.empty() ||
        ctx.runtime_version.size() > 64 || ctx.capabilities.size() > 128 ||
        selection.cast.size() < 2 || selection.cast.size() > 6)
        throw std::invalid_argument{"invalid Director selection"};

    std::set<std::string_view> caps;
    for (const auto& cap : ctx.capabilities)
        if (cap.empty() || cap.size() > 64 || cap.front() < 'a' || cap.front() > 'z' ||
            cap.find_first_not_of("abcdefghijklmnopqrstuvwxyz0123456789_.-") != cap.npos ||
            cap == "dialogue.director_scene.v1" || !caps.insert(cap).second)
            throw std::invalid_argument{"invalid Director capabilities"};
    for (auto required : {"control.menu", "dialogue.spectator.v1", "dialogue.listener_identity",
                          "dialogue.turn_ownership", "dialogue.delivery_receipts"})
        if (!caps.contains(required)) throw std::invalid_argument{"missing Director prerequisite"};

    json::Value::Array cast;
    std::set<std::string> forms, characters;
    for (const auto& actor : selection.cast) {
        auto form = actor.form_id;
        auto plugin = actor.origin_plugin;
        if (form.size() != 10 || !form.starts_with("0x") || form.find_first_not_of("0123456789abcdefABCDEF", 2) != form.npos ||
            plugin.size() <= 4 || plugin.size() > 255 || plugin.find_first_of("/\\|") != plugin.npos ||
            std::ranges::any_of(plugin, [](unsigned char c) { return c < 32; }) ||
            !runtime::social_id(actor.playthrough_id) || actor.playthrough_id != selection.cast.front().playthrough_id)
            throw std::invalid_argument{"invalid Director identity"};
        // Match CharacterKey for comparison only. Never rewrite the supplied wire spelling.
        for (char& c : form) if (c >= 'A' && c <= 'F') c += 'a' - 'A';
        for (char& c : plugin) if (c >= 'A' && c <= 'Z') c += 'a' - 'A';
        plugin.erase(0, plugin.find_first_not_of(' '));
        if ((!plugin.ends_with(".esm") && !plugin.ends_with(".esp") && !plugin.ends_with(".esl")) ||
            form.starts_with("0xff") || form == "0x00000000" || form == "0x00000014" ||
            !forms.insert(form).second || !characters.insert(plugin + "|" + form.substr(form.starts_with("0xfe") ? 7 : 4)).second)
            throw std::invalid_argument{"ineligible or duplicate Director identity"};
        cast.emplace_back(object({{"form_id", actor.form_id}, {"origin_plugin", actor.origin_plugin},
                                  {"playthrough_id", actor.playthrough_id}}));
    }
    auto payload = object({{"director_cast", std::move(cast)}});
    ControlSelection control{};
    control.mode = "DIRECTOR";
    control.model_slot = selection.model_slot;
    control.model_mode = selection.model_mode;
    append_control_selection(payload, ctx, control);
    append_conversation_id(payload, ctx);
    const auto* text = std::get_if<std::string>(&selection.input);
    if (text) {
        if (text->size() > 4096 || text->find_first_not_of(" \t\n\r\v\0", 0, 6) == text->npos)
            throw std::invalid_argument{"invalid Director text"};
        payload.emplace_back("text", *text);
    } else {
        const auto& m = std::get<Media>(selection.input);
        if (!media_fetch::is_valid({m.media_id, m.content_type, m.sha256, m.size}))
            throw std::invalid_argument{"invalid Director media"};
        payload.emplace_back("media", media_value(m));
    }
    auto wire = json::write(ordered(json::parse(encode_event(ctx, text ? "input_text" : "input_audio", std::move(payload)))));
    // PHP escapes both Unicode line separators even with JSON_UNESCAPED_UNICODE.
    for (std::size_t i = 0; (i = wire.find("\xe2\x80", i)) != wire.npos; ++i) {
        const auto end = wire[i + 2];
        if (end == '\xa8' || end == '\xa9') wire.replace(i, 3, end == '\xa8' ? "\\u2028" : "\\u2029");
    }
    return wire;
}

// Hash the exact bytes used on the wire, including any embedded nulls.
inline std::string digest(std::string_view event) {
    const auto bytes = std::as_bytes(std::span{event.data(), event.size()});
    return media_fetch::sha256_hex({bytes.begin(), bytes.end()});
}
} // namespace detail

} // namespace synth::client::director
