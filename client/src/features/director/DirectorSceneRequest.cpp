// Validate and encode a Director selection, then check both replies against its owner.
#include "features/director/DirectorSceneRequest.h"
#include "client/spectator_sync.hpp"
#include "media_fetch/media_fetch.hpp"

#include <cstdio>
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
        ctx.runtime_version.size() > 64 || ctx.capabilities.size() > 256 ||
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

DirectorSceneRequest::DirectorSceneRequest(SpectatorSync& argOwner, SynthClient::ContextReceipt argReceipt,
                                           Selection argSelection, std::optional<std::string> argAudio,
                                           Clock::time_point argDeadline)
    : owner(argOwner), receipt(std::move(argReceipt)), capturedTurn(receipt->turn_owner),
      capturedSelection(std::move(argSelection)), audio(std::move(argAudio)), deadline(argDeadline) {}

void DirectorSceneRequest::cancel() {
    std::scoped_lock lock{owner.mutex_};
    if (owner.director_selection_ == capturedFence.selectionSerial) ++owner.director_selection_;
}

// Only PluginSession can replace a selection. Bind the exact ACK, never the latest available
// context or an ID supplied by a worker. Lock client state before Spectator, as init does.
std::unique_ptr<DirectorSceneRequest> DirectorSceneRequest::replace(
    SpectatorSync& argOwner, core::CancellationToken argTurn, SynthClient::ContextReceipt argReceipt,
    const Targets& argSelected, const Targets& argEligible, const protocol_native::ControlSelection& argControls,
    std::variant<std::string, protocol_native::Media> argInput, std::optional<std::string> argAudio,
    Clock::time_point argDeadline) {
    auto& client = argOwner.client_;
    std::unique_lock state{client.state_mutex_, std::try_to_lock};
    std::scoped_lock receiptLock{client.context_receipt_mutex_};
    std::scoped_lock lock{argOwner.mutex_};
    if (!argReceipt || argReceipt != client.published_context_ || argReceipt->sequence != client.context_sequence_ ||
        client.halted_.load() ||
        !argTurn.same_owner(argReceipt->turn_owner) || !argTurn.child_of(argOwner.session_) ||
        argTurn.is_cancelled() || argTurn.generation() != argReceipt->generation) return {};

    // A real change spends the previous selection even if the replacement loses its cast.
    const auto serial = ++argOwner.director_selection_;
    if (!state || !client.initialized_ || argReceipt->generation.value() != client.generation_) return {};
    auto grant = argOwner.acknowledged_locked();
    if (!grant || argTurn.same_owner(grant->grant) || argSelected.size() < 2 || argSelected.size() > 6 ||
        argControls.mode != "DIRECTOR" || argControls.audience != protocol_native::AudienceIntent::normal ||
        !argControls.mood.key().empty() || !client.delivery_receipts_ready()) return {};
    argDeadline = (std::min)(argDeadline, argOwner.next_sync_);
    if (Clock::now() >= argDeadline) return {};

    std::vector<Actor> cast;
    for (const auto& target : argSelected) {
        if (!target.session.same_owner(argOwner.session_) || !target.form_id || !target.base_form_id ||
            target.base_origin_plugin.empty() || target.playthrough_id != argReceipt->playthrough_id ||
            target.conversation_mode != argControls.mode || target.conversation_model_slot != argControls.model_slot ||
            std::ranges::count_if(argEligible, [&](const auto& argFresh) {
                return argFresh.session.same_owner(target.session) && argFresh.form_id == target.form_id &&
                    argFresh.base_form_id == target.base_form_id && argFresh.origin_plugin == target.origin_plugin &&
                    argFresh.base_origin_plugin == target.base_origin_plugin && argFresh.playthrough_id == target.playthrough_id &&
                    argFresh.conversation_mode == target.conversation_mode &&
                    argFresh.conversation_model_slot == target.conversation_model_slot;
            }) != 1) return {};
        char form[11]{}, base[11]{};
        std::snprintf(form, sizeof(form), "0x%08X", target.form_id);
        std::snprintf(base, sizeof(base), "0x%08X", target.base_form_id);
        if (std::ranges::count_if(argReceipt->director_actors, [&](const auto& argActor) {
                return argActor.form_id == form && argActor.origin_plugin == target.origin_plugin &&
                    argActor.base_form_id == base && argActor.base_origin_plugin == target.base_origin_plugin;
            }) != 1 || std::ranges::any_of(cast, [&](const Actor& argActor) { return argActor.formId == form; }))
            return {};
        cast.push_back({form, target.origin_plugin, target.playthrough_id});
    }

    auto context = client.context(client.next_id("director"), argReceipt->turn_id,
                                  {client.generation_, argReceipt->sequence, argTurn});
    Selection selection{std::move(context), std::move(cast), std::move(argInput),
                        argControls.model_slot, argControls.model_mode};
    std::unique_ptr<DirectorSceneRequest> request{new DirectorSceneRequest(
        argOwner, std::move(argReceipt), std::move(selection), std::move(argAudio), argDeadline)};
    request->capturedFence = {grant->connection, grant->grant_serial, grant->applied, serial,
                              std::move(grant->epoch), std::move(grant->binding)};
    request->capturedGrant = grant->grant;
    if (!request->current()) return {};
    return request;
}

bool DirectorSceneRequest::current() const {
    const auto& f = capturedFence;
    const auto& ctx = capturedSelection.context;
    const auto& client = owner.client_;
    return !client.halted_.load() && receipt == client.published_context_ &&
        receipt->sequence == client.context_sequence_ &&
        f.selectionSerial == owner.director_selection_ &&
        owner.acknowledged_ && owner.grant_ && owner.poll_ && owner.poll_->token().same_owner(capturedGrant) &&
        owner.connection_ == f.connection && owner.grant_serial_ == f.grantSerial && owner.applied_ == f.applied &&
        owner.grant_->epoch == f.epoch && owner.grant_->binding == f.binding &&
        capturedTurn.child_of(owner.session_) && capturedGrant.child_of(owner.session_) &&
        !capturedGrant.same_owner(capturedTurn) && !capturedTurn.is_cancelled() && !capturedGrant.is_cancelled() &&
        ctx.generation == owner.generation_ && ctx.generation == capturedTurn.generation().value() &&
        client.delivery_receipts_ready() && client.runtime_session_id() == ctx.session_id &&
        client.runtime_variant() == ctx.runtime_variant && client.client_version() == ctx.client_version &&
        client.runtime_version() == ctx.runtime_version && client.matches_capabilities(ctx.capabilities);
}

// One noncopyable request owns each serial. Recheck after encoding and transport cleanup.
std::optional<Admission> DirectorSceneRequest::run(const Begin& argBegin) const noexcept {
    if (started.test_and_set() || !argBegin) return {};
    try {
        const auto& ctx = capturedSelection.context;
        const auto& f = capturedFence;
        {
            std::scoped_lock lock{owner.client_.context_receipt_mutex_, owner.mutex_};
            if (!current() || !f.selectionSerial || !f.connection || !f.grantSerial ||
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
            std::scoped_lock lock{owner.client_.context_receipt_mutex_, owner.mutex_};
            if (!current() || Clock::now() >= deadline) return {};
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
                return current() && Clock::now() < limit;
            };
            std::unique_lock receiptLock{owner.client_.context_receipt_mutex_};
            std::unique_lock lock{owner.mutex_};
            if (!valid()) return {};
            auto finish = argBegin(std::move(argPost));
            lock.unlock();
            receiptLock.unlock();
            const Reply reply = finish([&] {
                std::scoped_lock guard{owner.client_.context_receipt_mutex_, owner.mutex_};
                return !valid();
            });
            // Transport cleanup may take the ownership mutex or invalidate the selection.
            finish = nullptr;
            receiptLock.lock();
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
        std::scoped_lock lock{owner.client_.context_receipt_mutex_, owner.mutex_};
        if (!current() || Clock::now() >= fresh) return {};
        return Admission{scene, *reply == prefix + "true}"};
    } catch (...) {
        return {};
    }
}

} // namespace synth::client::director
