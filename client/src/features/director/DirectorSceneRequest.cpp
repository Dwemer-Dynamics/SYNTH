// Validate and encode a Director selection, then check both replies against its owner.
#include "features/director/DirectorSceneRequest.h"
#include "media_fetch/media_fetch.hpp"

#include <set>
#include <span>

#ifdef _WIN32
extern "C" long __stdcall BCryptGenRandom(void*, unsigned char*, unsigned long, unsigned long);
#else
extern "C" long BCryptGenRandom(void*, unsigned char*, unsigned long, unsigned long);
#endif

namespace synth::client::director {

namespace {
// Only the typed event builder supplies keys. Preserve the order of every array.
json::Value ordered(const json::Value& argValue) {
    if (argValue.is_object()) {
        auto fields = argValue.as_object();
        std::ranges::sort(fields, {}, &json::Value::Object::value_type::first);
        for (auto& [key, child] : fields) child = ordered(child);
        return fields;
    }
    if (argValue.is_array()) {
        auto entries = argValue.as_array();
        for (auto& child : entries) child = ordered(child);
        return entries;
    }
    if (std::holds_alternative<double>(argValue.storage())) throw std::invalid_argument{"floating point event"};
    return argValue;
}

// Validate the cast and negotiation before hashing the canonical server event.
std::string eventBytes(const Selection& argSelection) {
    using namespace protocol_native;
    const auto& ctx = argSelection.context;
    if (ctx.protocol_version != 2 || !ctx.generation || ctx.generation > core::RuntimeGeneration::maximum_wire_value ||
        !runtime::social_id(ctx.session_id) || !runtime::social_id(ctx.request_id) || !runtime::social_id(ctx.turn_id) ||
        (ctx.runtime_variant != "flat" && ctx.runtime_variant != "vr") ||
        ctx.client_version.empty() || ctx.client_version.size() > 64 || ctx.runtime_version.empty() ||
        ctx.runtime_version.size() > 64 || ctx.capabilities.size() > 128 ||
        argSelection.cast.size() < 2 || argSelection.cast.size() > 6)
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
    for (const auto& actor : argSelection.cast) {
        auto form = actor.formId;
        auto plugin = actor.originPlugin;
        if (form.size() != 10 || !form.starts_with("0x") || form.find_first_not_of("0123456789abcdefABCDEF", 2) != form.npos ||
            plugin.size() <= 4 || plugin.size() > 255 || plugin.find_first_of("/\\|") != plugin.npos ||
            std::ranges::any_of(plugin, [](unsigned char argChar) { return argChar < 32; }) ||
            !runtime::social_id(actor.playthroughId) || actor.playthroughId != argSelection.cast.front().playthroughId)
            throw std::invalid_argument{"invalid Director identity"};
        // Match CharacterKey for comparison only. Never rewrite the supplied wire spelling.
        for (char& c : form) if (c >= 'A' && c <= 'F') c += 'a' - 'A';
        for (char& c : plugin) if (c >= 'A' && c <= 'Z') c += 'a' - 'A';
        plugin.erase(0, plugin.find_first_not_of(' '));
        if ((!plugin.ends_with(".esm") && !plugin.ends_with(".esp") && !plugin.ends_with(".esl")) ||
            form.starts_with("0xff") || form == "0x00000000" || form == "0x00000014" ||
            !forms.insert(form).second || !characters.insert(plugin + "|" + form.substr(form.starts_with("0xfe") ? 7 : 4)).second)
            throw std::invalid_argument{"ineligible or duplicate Director identity"};
        cast.emplace_back(object({{"form_id", actor.formId}, {"origin_plugin", actor.originPlugin},
                                  {"playthrough_id", actor.playthroughId}}));
    }
    auto payload = object({{"director_cast", std::move(cast)}});
    ControlSelection control{};
    control.mode = "DIRECTOR";
    control.model_slot = argSelection.modelSlot;
    control.model_mode = argSelection.modelMode;
    append_control_selection(payload, ctx, control);
    append_conversation_id(payload, ctx);
    const auto* text = std::get_if<std::string>(&argSelection.input);
    if (text) {
        if (text->size() > 4096 || text->find_first_not_of(" \t\n\r\v\0", 0, 6) == text->npos)
            throw std::invalid_argument{"invalid Director text"};
        payload.emplace_back("text", *text);
    } else {
        const auto& m = std::get<Media>(argSelection.input);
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
std::string digest(std::string_view argEvent) {
    const auto bytes = std::as_bytes(std::span{argEvent.data(), argEvent.size()});
    return media_fetch::sha256_hex({bytes.begin(), bytes.end()});
}
} // namespace

// Copy acknowledged state only if the original worker still owns this exact selection.
// Keep the tokens empty on rejection so a later change cannot revive the request.
DirectorSceneRequest::DirectorSceneRequest(Live& argLive, Fence argExpected,
                                           std::optional<std::string> argAudio, Clock::time_point argDeadline)
    : owner(argLive), capturedFence(std::move(argExpected)), audio(std::move(argAudio)), deadline(argDeadline) {
    std::scoped_lock lock{argLive.mutex};
    if (!argLive.ready || !argLive.receiptsAcknowledged || !capturedFence.selectionSerial ||
        capturedFence != argLive.fence || capturedFence.selectionSerial <= argLive.consumed) return;
    capturedTurn = argLive.turn;
    capturedGrant = argLive.grant;
    capturedSelection = argLive.selection;
}

// Validate copied input off-lock, then claim the serial once under the ownership lock.
// Recheck ownership around each exchange and before returning the admission.
std::optional<Admission> DirectorSceneRequest::run(const core::GenerationClock& argGenerations,
                                                   const Begin& argBegin) const noexcept {
    if (started.test_and_set() || !argBegin) return {};
    try {
        const auto& ctx = capturedSelection.context;
        const auto& f = capturedFence;
        const auto current = [&] {
            return owner.ready && owner.receiptsAcknowledged && !capturedGrant.same_owner(capturedTurn) &&
                f == owner.fence && owner.turn.same_owner(capturedTurn) &&
                owner.grant.same_owner(capturedGrant) && capturedTurn.child_of(owner.session) && capturedGrant.child_of(owner.session) &&
                capturedTurn.is_current(argGenerations) && !capturedGrant.is_cancelled() &&
                ctx.generation == capturedTurn.generation().value() && owner.sessionId == ctx.session_id &&
                owner.variant == ctx.runtime_variant && owner.capabilities == ctx.capabilities;
        };
        {
            std::scoped_lock lock{owner.mutex};
            if (!current() || !f.connection || !f.grantSerial || f.selectionSerial <= owner.consumed ||
                !(f.applied & 1U) || f.applied > 999'999'999'999'999'999ULL ||
                !media_fetch::is_sha256(f.binding) || Clock::now() >= deadline) return {};
        }
        const auto epoch = protocol_native::spectator_epoch(f.epoch);
        const auto event = eventBytes(capturedSelection);
        const auto hash = digest(event);
        auto body = R"({"epoch":")" + epoch + R"(","event":)" + event + R"(,"request_sha256":")" + hash +
            R"(","revision":")" + std::to_string(f.applied) + R"(","schema":"synth.director.scene.submit.v1"})";
        const auto* media = std::get_if<protocol_native::Media>(&capturedSelection.input);
        if (body.size() > 1'048'576 || audio.has_value() != (media != nullptr)) return {};
        if (media) {
            if (audio->empty() || audio->size() > 16U * 1024U * 1024U ||
                audio->size() != media->size || digest(*audio) != media->sha256) return {};
            body.push_back('\n');
            body.append(*audio);
        }

        {
            std::scoped_lock lock{owner.mutex};
            if (!current() || f.selectionSerial <= owner.consumed || Clock::now() >= deadline) return {};
            owner.consumed = f.selectionSerial;
        }
        unsigned char random[16]{};
        if (BCryptGenRandom(nullptr, random, 16, 2) != 0) return {};
        std::string nonce;
        for (auto byte : random) {
            nonce += "0123456789abcdef"[byte >> 4];
            nonce += "0123456789abcdef"[byte & 15];
        }
        const auto fields = R"(","session_id":")" + ctx.session_id +
            R"(","generation":)" + std::to_string(ctx.generation) + R"(,"runtime_variant":")" + ctx.runtime_variant +
            R"(","epoch":")" + epoch + R"(","revision":")" + std::to_string(f.applied) +
            R"(","request_sha256":")" + hash + R"(","nonce":")" + nonce + '"';
        const auto probe = R"({"schema":"synth.director.scene.probe.v1)" + fields + "}";
        const auto proof = R"({"schema":"synth.director.scene.proof.v1)" + fields + R"(,"supported":true})";
        if (probe.size() > Post::RESPONSE_LIMIT || proof.size() > Post::RESPONSE_LIMIT) return {};
        const auto fresh = (std::min)(deadline, Clock::now() + std::chrono::seconds{4});
        const auto exchange = [&](Post argPost) -> std::optional<std::string> {
            const auto limit = argPost.deadline;
            const auto valid = [&] {
                return current() && owner.consumed == f.selectionSerial && Clock::now() < limit;
            };
            std::unique_lock lock{owner.mutex};
            if (!valid()) return {};
            auto finish = argBegin(std::move(argPost));
            lock.unlock();
            const Reply reply = finish([&] {
                std::scoped_lock guard{owner.mutex};
                return !valid();
            });
            // Transport cleanup may take the ownership mutex or invalidate the selection.
            finish = nullptr;
            lock.lock();
            if (!valid() || reply.status != 200 || reply.body.size() > Post::RESPONSE_LIMIT) return {};
            return reply.body;
        };
        if (exchange({"/api/v1/director/scene/probe", "application/json", f.binding, probe, fresh}) != proof)
            return {};
        const auto scene = digest("director.v1\n" + hash);
        const auto prefix = R"({"schema":"synth.director.scene.admission.v1","scene_id":")" + scene + R"(","replay":)";
        const auto reply = exchange({"/api/v1/director/scene/submit",
            media ? "application/octet-stream" : "application/json", f.binding, std::move(body), fresh});
        if (!reply || (*reply != prefix + "true}" && *reply != prefix + "false}")) return {};
        std::scoped_lock lock{owner.mutex};
        if (!current() || owner.consumed != f.selectionSerial || Clock::now() >= fresh) return {};
        return Admission{scene, *reply == prefix + "true}"};
    } catch (...) {
        return {};
    }
}

} // namespace synth::client::director
