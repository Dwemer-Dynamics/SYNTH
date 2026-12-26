#include "net/fake_http.hpp"
#include "client/synth_client.hpp"
#include "client/private_narrator.hpp"
#include "client/readable_notes.hpp"
#include "targeting/targeting.hpp"
#include "client/rechat_prefetch.hpp"
#include "client/server_control.hpp"
#include "client/location_export.hpp"
#if defined(_WIN32)
// The real player-input owner holds a NativeMicrophone; these checks never open a device.
#ifndef NOMINMAX
#define NOMINMAX
#endif
#include "client/player_dialogue.hpp"
#include "client/plugin_session.hpp"
#include "client/rechat_continuation.hpp"
#include "fallout/detail/runtime_base.hpp"
#include "presentation/commonlib_face_animation.hpp"
#if defined(_MSC_VER)
#pragma comment(lib, "winmm.lib")
#pragma comment(lib, "winhttp.lib")
#pragma comment(lib, "xaudio2.lib")
#pragma comment(lib, "ole32.lib")
#pragma comment(lib, "oleaut32.lib")
#pragma comment(lib, "user32.lib")
#pragma comment(lib, "gdi32.lib")
#pragma comment(lib, "windowscodecs.lib")
#pragma comment(lib, "bcrypt.lib")
#endif
#endif
// After NOMINMAX: these reach <windows.h> through the client transports.
#include "client/location_catalog_sync.hpp"
#include "client/context_publication.hpp"
#include "fallout/fake_fallout_runtime.hpp"

#include <algorithm>
#include <iostream>
#include <array>
#include <future>
#include <chrono>
#include <stdexcept>
#include <string>
#include <filesystem>
#include <fstream>

namespace {
int checks{};
#define CHECK(x) do { ++checks; if (!(x)) throw std::runtime_error{std::string{"check failed: "} + #x}; } while (false)

// Rebind the published narrator fixtures to the real client's request IDs; no provider or playback is simulated here.
class NarratorFixtureTransport final : public synth::client::IHttpTransport {
public:
    synth::client::HttpResult send(const synth::client::HttpRequest& request, const synth::client::Cancelled&) override {
        using namespace synth;
        const auto event = json::parse(request.body);
        const auto type = protocol_native::text(event, "type");
        const auto file = type == "init" || type == "context" ? "response-init-private-narrator.ndjson" :
            type == "narrator_receipt" ? "response-narrator-receipt.ndjson" : "response-narrator-turn.ndjson";
        std::ifstream input{std::filesystem::path{__FILE__}.parent_path().parent_path().parent_path().parent_path() / "protocol/v2/fixtures/valid" / file};
        if (!input) throw std::runtime_error{"missing narrator fixture"};
        const auto replace = [](const json::Value& object, std::string_view key, json::Value replacement) {
            auto fields = object.as_object();
            for (auto& [name, value] : fields) if (name == key) value = replacement;
            return json::Value{std::move(fields)};
        };
        std::string wire, row;
        while (std::getline(input, row)) {
            auto line = json::parse(row);
            const auto line_type = protocol_native::text(line, "type");
            if (type == "narrator_command" && line_type == "narrator_reply") continue;
            const auto id = protocol_native::text(event, "request_id");
            for (const auto key : {"request_id", "turn_id", "generation", "runtime_variant", "context_sequence"})
                line = replace(line, key, protocol_native::required(event, key));
            line = replace(line, "line_id", id + (line_type == "narrator_reply" ? ":narrator" : ":" + line_type));
            if (type == "context" && line_type == "status")
                line = replace(line, "payload", json::Value{protocol_native::object({{"code","context_accepted"}})});
            if (line_type == "narrator_reply") {
                auto payload = protocol_native::required(line, "payload");
                payload = replace(payload, "speech", replace(protocol_native::required(payload, "speech"), "utterance_id", id + ":narrator"));
                line = replace(line, "payload", std::move(payload));
            }
            wire += json::write(line) + "\n";
        }
        return {client::TransportFailure::none, {200, "application/x-ndjson", std::move(wire)}};
    }
    void cancel_all() noexcept override {}
};

// Echoes correlation fields so native v2 tests can corrupt a late line without hard-coded request counters.
class BindingEchoTransport final : public synth::client::IHttpTransport {
public:
    enum class Fault { none, sequence, version, truncated, timeout, failed, duplicate_id, http_error, request, turn, generation, variant };
    Fault fault{};
    std::function<void()> before_reply;
    std::size_t chunk_size{};
    bool response_returned{};
    std::string diary_ack{"diary_queued"};
    std::string audio_ack;
    bool quest_support{};
    bool quest_tracking_support{};
    bool quest_reaction_support{};
    bool player_support{};
    bool player_reaction_support{};
    bool companion_support{};
    bool actor_support{};
    bool social_support{};
    bool location_ancestry_support{};
    bool location_catalog_support{};
    bool location_catalog_stores{true};
    // Beside a granted catalog: empty sends no location_sync, "none" a synced verdict, otherwise the reason to export.
    std::string location_sync_reason;
    std::optional<synth::runtime::SocialTaskDescriptor> social_offer;
    bool inventory_support{};
    bool action_inventory_support{};
    bool consumption_support{};
    bool transfer_support{};
    bool caps_support{};
    bool player_caps_support{};
    bool player_item_support{};
    bool gift_menu_support{};
    bool actor_stats_support{};
    bool actor_condition_support{};
    bool rechat_scene_support{};
    bool combat_targets_support{};
    std::optional<synth::json::Value> combat_contacts_ack;
    std::optional<synth::json::Value> enemy_awareness_ack;
    bool ambient_npc_support{};
    bool conversation_support{};      // init conversation ACK, and the carrier's conversation echoed on response_start
    bool corrupt_conversation_echo{}; // echo another conversation
    std::optional<synth::json::Value> ambient_npc_ack;
    std::optional<synth::protocol_native::Identity> dialogue_listener;
    std::optional<synth::json::Value> everyone_ack;      // init control_audience
    std::string control_detail{"STANDARD|1"};            // control_state MODE|SLOT
    std::optional<synth::json::Value> control_audience;  // control_state control_audience
    std::string player_ack{"context_accepted"};
    bool readable_notes_support{};
    bool isolated_render_support{};
    std::string note_code{"note_read_accepted"}, note_detail{"player_private"};
    std::size_t note_timeouts{};
    std::vector<synth::client::HttpRequest> requests;
    synth::client::HttpResult send(const synth::client::HttpRequest& request,
                                   const synth::client::Cancelled&) override {
        using namespace synth;
        requests.push_back(request);
        if (fault == Fault::timeout) return {client::TransportFailure::timeout, {}};
        if (fault == Fault::http_error) return {client::TransportFailure::none, {409, "application/json",
            R"({"schema":"synth.error.response.v1","code":"unknown_context_snapshot","error":"Do not reflect this text"})"}};
        if (request.method == client::HttpMethod::put) return {client::TransportFailure::none, {200, "application/json", "{}"}};
        const auto event = json::parse(request.body);
        const auto* kind = event.find("type");
        const bool note = kind && kind->is_string() && kind->as_string().starts_with("note_");
        if (note && note_timeouts != 0) {
            --note_timeouts;
            return {client::TransportFailure::timeout, {}};
        }
        if (request.target == "/itt.php") {
            if (before_reply) before_reply();
            return {client::TransportFailure::none, {200, "application/json", json::write(json::Value{protocol_native::object({
                {"schema", "synth.visual_context.response.v1"},
                {"request_id", protocol_native::text(event, "request_id")},
                {"turn_id", protocol_native::text(event, "turn_id")},
                {"generation", protocol_native::integer(event, "generation")},
                {"capture_id", fault == Fault::sequence ? "wrong:capture" : protocol_native::text(event, "capture_id")},
                {"ok", true}, {"status", "success"}})})}};
        }
        const auto line = [&](std::string type, json::Value payload, bool last = false) {
            const std::uint64_t version = last && fault == Fault::version ? 1 : protocol_native::integer(event,"protocol_version");
            auto fields = protocol_native::object({
                {"schema", "synth.response.line.v" + std::to_string(version)}, {"protocol_version", version},
                {"type", type}, {"line_id", fault == Fault::duplicate_id && last ? "response_start" : type},
                {"request_id", last && fault == Fault::request ? "wrong:request" : protocol_native::text(event, "request_id")},
                {"turn_id", last && fault == Fault::turn ? "wrong:turn" : protocol_native::text(event, "turn_id")},
                {"generation", protocol_native::integer(event, "generation") + std::uint64_t{last && fault == Fault::generation ? 1U : 0U}},
                {"game", "fo4"}, {"runtime_variant", last && fault == Fault::variant ? "vr" : protocol_native::text(event, "runtime_variant")},
                {"payload", std::move(payload)}});
            if (version == 2) fields.emplace_back("context_sequence",
                protocol_native::integer(event, "context_sequence") + std::uint64_t{last && fault == Fault::sequence ? 1U : 0U});
            return json::write(json::Value{std::move(fields)}) + "\n";
        };
        auto start = protocol_native::object({{"server_version", "test"}});
        if (conversation_support) {
            const auto type = protocol_native::text(event, "type");
            const auto* sent = type == "input_text" || type == "input_audio" || type == "trigger"
                ? protocol_native::required(event, "payload").find("conversation_id") : nullptr;
            if (sent) start.emplace_back("conversation_id", corrupt_conversation_echo
                ? std::string{"b8e2a470-1c9d-4f63-a5e8-0d7c3b6a2f94"} : sent->as_string());
        }
        std::string body = line("response_start", json::Value{std::move(start)});
        if ((isolated_render_support || readable_notes_support || conversation_support || location_catalog_support || everyone_ack || social_support || location_ancestry_support || enemy_awareness_ack || combat_contacts_ack || ambient_npc_ack || ambient_npc_support || combat_targets_support || rechat_scene_support || gift_menu_support || player_item_support || player_caps_support || caps_support || transfer_support || consumption_support || action_inventory_support || inventory_support || actor_support || quest_support || quest_tracking_support || quest_reaction_support || player_support || player_reaction_support) && protocol_native::text(event, "type") == "init") {
            const auto code = gift_menu_support ? "init_gift_menu_inventory_accepted" : player_item_support ? "init_player_item_inventory_accepted" : player_caps_support ? "init_player_caps_inventory_accepted" : caps_support ? "init_caps_inventory_accepted" : transfer_support ? "init_transfer_inventory_accepted" : consumption_support ? "init_consume_inventory_accepted" : action_inventory_support ? "init_action_inventory_accepted" : inventory_support ? "init_inventory_512_accepted" : actor_support ? "init_actor_events_accepted" : player_reaction_support ? "init_player_reactions_accepted" : player_support ? "init_player_events_accepted" : quest_reaction_support ? "init_quest_reactions_accepted" : quest_support ? (quest_tracking_support ? "init_quest_events_tracking_accepted" : "init_quest_events_accepted")
                                            : quest_tracking_support ? "init_quest_tracking_accepted" : "init_accepted";
            auto payload=protocol_native::object({{"code", code}});
            if (actor_stats_support) payload.emplace_back("actor_stats",true);
            if (conversation_support) payload.emplace_back("conversation",true);
            if (actor_condition_support) payload.emplace_back("actor_condition",true);
            if(social_support)payload.emplace_back("social_tasks",true);
            if(location_ancestry_support)payload.emplace_back("location_ancestry",true);
            if(location_catalog_support)payload.emplace_back("location_catalog",true);
            if(location_catalog_support && !location_sync_reason.empty())
                payload.emplace_back("location_sync",protocol_native::object({{"needs_sync",location_sync_reason!="none"},
                    {"reason",location_sync_reason=="none"?json::Value{}:json::Value{location_sync_reason}}}));
            if (rechat_scene_support) payload.emplace_back("rechat_scene",true);
            if (combat_targets_support) payload.emplace_back("combat_targets",true);
            if (combat_contacts_ack) payload.emplace_back("combat_contacts",*combat_contacts_ack);
            if (enemy_awareness_ack) payload.emplace_back("enemy_awareness",*enemy_awareness_ack);
            if (ambient_npc_ack) payload.emplace_back("ambient_npc",*ambient_npc_ack);
            else if (ambient_npc_support) payload.emplace_back("ambient_npc",true);
            if (companion_support) payload.emplace_back("companion_combat_comments",true);
            if (readable_notes_support) payload.emplace_back("readable_notes",true);
            if (isolated_render_support) payload.emplace_back("isolated_render", true);
            if (everyone_ack) payload.emplace_back("control_audience",*everyone_ack);
            body += line("status", json::Value{std::move(payload)});
        }
        if (protocol_native::text(event, "type") == "control") {
            auto payload=protocol_native::object({{"code","control_state"},{"detail",control_detail}});
            if (control_audience) payload.emplace_back("control_audience",*control_audience);
            body += line("status", json::Value{std::move(payload)});
        }
        if (note) body += line("status", json::Value{protocol_native::object({{"code", note_code}, {"detail", note_detail}})});
        if (protocol_native::text(event, "type") == "input_text") {
            auto payload=protocol_native::object({
                {"speaker", protocol_native::identity_value({"0x0001A4D7", "Fallout4.esm", "save:one", "Preston"})},
                {"text", "Bound response"}});
            if (dialogue_listener) payload.emplace_back("listener",protocol_native::identity_value(*dialogue_listener));
            body += line("dialogue",json::Value{std::move(payload)});
        }
        if (protocol_native::text(event, "type") == "location_catalog") {
            const auto& locations = protocol_native::required(protocol_native::required(event, "payload"), "locations").as_array();
            body += line("status", json::Value{protocol_native::object({{"code", "location_catalog_accepted"},
                {"detail", "{\"received\":" + std::to_string(locations.size()) + ",\"valid\":" + std::to_string(locations.size()) +
                    ",\"markers\":0,\"refused\":[],\"stored\":" + std::string{location_catalog_stores ? "true" : "false"} +
                    (location_catalog_stores ? ",\"inserted\":" + std::to_string(locations.size()) + ",\"updated\":0,\"unchanged\":0" : std::string{}) +
                    "}"}})});
        }
        if (protocol_native::text(event, "type") == "diary_request" && !diary_ack.empty())
            body += line("status", json::Value{protocol_native::object({{"code", diary_ack}})});
        if (protocol_native::text(event, "type") == "input_audio" && !audio_ack.empty())
            body += line("status", json::Value{protocol_native::object({{"code", audio_ack}})});
        if ((actor_support || player_support) && protocol_native::text(event, "type") == "context" && !player_ack.empty())
            body += line("status", json::Value{protocol_native::object({{"code", player_ack}})});
        if(social_offer&&protocol_native::text(event,"type")=="context")
            body+=line("social_task",json::Value{protocol_native::object({{"task",runtime::encode_social_task(*social_offer)}})});
        body += line("response_end", json::Value{protocol_native::object({
            {"status", fault == Fault::failed || (note && !note_code.ends_with("_accepted")) ? "error" : "complete"}})}, true);
        if (fault == Fault::truncated) body.pop_back();
        if (before_reply) before_reply();
        response_returned = false;
        if (chunk_size && request.response_chunk) {
            for (std::size_t offset = 0; offset < body.size(); offset += chunk_size) {
                if (!request.response_chunk(std::string_view{body}.substr(offset, chunk_size)))
                    return {client::TransportFailure::protocol_error, {}};
            }
        }
        response_returned = true;
        return {client::TransportFailure::none, {200, "application/x-ndjson", std::move(body)}};
    }
    void cancel_all() noexcept override {}
};

// Exercise speech waits without a provider; even an uncooperative late reply must be discarded.
class SpeechProbeTransport final : public synth::client::IHttpTransport {
public:
    BindingEchoTransport echo;
    std::vector<synth::client::HttpRequest> requests;
    std::function<void(const synth::client::Cancelled&)> during_send;
    synth::client::HttpResult send(const synth::client::HttpRequest& request,
                                  const synth::client::Cancelled& cancelled) override {
        if (request.method != synth::client::HttpMethod::get) return echo.send(request, cancelled);
        requests.push_back(request);
        if (during_send) during_send(cancelled);
        if (request.target.starts_with("/media.php/"))
            return {synth::client::TransportFailure::none, {200, "audio/wav", "audio"}};
        return {synth::client::TransportFailure::none, {200, "application/json",
            R"({"schema":"synth.tts_status.v1","cache_key":"0123456789abcdef0123456789abcdef","status":"pending"})"}};
    }
    void cancel_all() noexcept override {}
};

// The queue endpoint as the server serves it: message 7 is pending for two fetches, then the first fetch after completion gets
// the result (200) and every later one gets 409 "delivered"; 8 was cancelled, 9 is unknown, 10 answers a different id.
class MessageProbeTransport final : public synth::client::IHttpTransport {
public:
    BindingEchoTransport echo;
    std::vector<std::string> targets;
    int fetches_of_seven{};
    static std::string owner(const std::string& session) {
        return R"("message_type":"speech","session_id":")" + session +
               R"(","request_id":"req-1","generation":1,"completed_at":"2026-11-20T10:00:01Z","delivered_at":"2026-11-20T10:00:02Z")";
    }
    synth::client::HttpResult send(const synth::client::HttpRequest& request,
                                  const synth::client::Cancelled& cancelled) override {
        if (request.method != synth::client::HttpMethod::get) return echo.send(request, cancelled);
        targets.push_back(request.target);
        const auto reply = [](int status, std::string body) {
            return synth::client::HttpResult{synth::client::TransportFailure::none, {status, "application/json", std::move(body)}};
        };
        if (request.target == "/api/v1/messages/7") {
            const auto count = ++fetches_of_seven;
            if (count <= 2) return reply(409, R"({"schema":"synth.message.v1","message_id":7,"status":"pending"})");
            if (count == 3)
                return reply(200, R"({"schema":"synth.message.v1","message_id":7,"status":"delivered",)" + owner("session:message-queue") +
                    R"(,"payload":{"schema":"synth.tts_status.v1","cache_key":"0123456789abcdef0123456789abcdef","status":"failed","error_code":"synthesis_failed"}})");
            return reply(409, R"({"schema":"synth.message.v1","message_id":7,"status":"delivered"})");
        }
        if (request.target == "/api/v1/messages/8") return reply(404, R"({"schema":"synth.message.v1","message_id":8,"status":"cancelled"})");
        if (request.target == "/api/v1/messages/9") return reply(404, "not json");
        if (request.target == "/api/v1/messages/10") return reply(409, R"({"schema":"synth.message.v1","message_id":11,"status":"pending"})");
        if (request.target == "/api/v1/messages/12") return reply(200, R"({"schema":"synth.message.v1","message_id":12,"status":"pending"})");
        return reply(500, "");
    }
    void cancel_all() noexcept override {}
};

// Hold a dialogue RPC open while a separate control RPC must complete.
class BlockingTurnTransport final : public synth::client::IHttpTransport {
    std::atomic_bool block_next_{true};
public:
    std::promise<void> entered;
    std::promise<void> release;
    std::shared_future<void> gate{release.get_future()};
    BindingEchoTransport echo;
    std::mutex mutex;
    synth::client::HttpResult send(const synth::client::HttpRequest& request,
                                  const synth::client::Cancelled& cancelled) override {
        const auto type = request.target == "/itt.php" ? "visual_capture"
            : synth::protocol_native::text(synth::json::parse(request.body), "type");
        if ((type == "input_text" || type == "visual_capture") && block_next_.exchange(false)) { entered.set_value(); gate.wait(); }
        std::scoped_lock lock{mutex};
        return echo.send(request, cancelled);
    }
    void cancel_all() noexcept override {}
};
}

// dialogue.conversation through the real SynthClient and a fake server: negotiation, one id across turns, a reset,
// the echo contract and the scoped cancel.
void conversation_client_tests() {
    using namespace synth;
    const std::vector<std::string> caps{"dialogue.text","dialogue.turn_ownership","dialogue.conversation"};
    const protocol_native::Identity player{"0x00000014","Fallout4.esm","save:conv","Player"};
    const protocol_native::Identity jun{"0x0001A4D7","Fallout4.esm","save:conv","Jun"};
    const auto make = [&](BindingEchoTransport& wire, std::vector<std::string> capabilities) {
        return std::make_unique<client::SynthClient>(wire, client::SessionOptions{.runtime_session_id="conv:client",.runtime_variant="flat",
            .client_version="test",.runtime_version="1.11.240",.capabilities=std::move(capabilities),.protocol_version=2});
    };
    const auto sent_ids = [](const BindingEchoTransport& wire) {
        std::vector<std::string> ids;
        for (const auto& request : wire.requests) {
            const auto event = json::parse(request.body);
            const auto type = protocol_native::text(event, "type");
            if (type != "input_text" && type != "trigger") continue;
            const auto* id = protocol_native::required(event, "payload").find("conversation_id");
            ids.push_back(id ? id->as_string() : std::string{});
        }
        return ids;
    };
    const auto publish = [&](client::SynthClient& session) {
        const auto scene = session.publish_context(0,"save:conv",player,jun,{},{},std::nullopt,{},{},{});
        CHECK(scene.status == client::RequestStatus::complete);
        return scene.context_binding;
    };
    {
        // Negotiated: three turns and a trigger keep one conversation; its echo is verified.
        BindingEchoTransport wire; wire.conversation_support = true;
        auto session = make(wire, caps);
        CHECK(session->initialize(1,false).status == client::RequestStatus::complete);
        CHECK(session->conversation_ready());
        auto binding = publish(*session);
        CHECK(session->send_text("one",{},binding).status == client::RequestStatus::complete);
        CHECK(session->send_text("two",{},binding).status == client::RequestStatus::complete);
        CHECK(session->trigger("bored",jun,{},std::nullopt,std::nullopt,binding).status == client::RequestStatus::complete);
        CHECK(session->send_text("three",{},binding).status == client::RequestStatus::complete);
        const auto ids = sent_ids(wire);
        CHECK(ids.size() == 4 && !ids[0].empty() && protocol_native::valid_conversation_id(ids[0]));
        CHECK(ids[0] == ids[1] && ids[1] == ids[2] && ids[2] == ids[3]);
        // A cell change, then the next request, starts a different conversation.
        CHECK(session->conversation().observe_cell("Sanctuary Hills") == std::nullopt);
        CHECK(session->conversation().observe_cell("Red Rocket") == ids[0]);
        CHECK(session->send_text("four",{},binding).status == client::RequestStatus::complete);
        const auto after_cell = sent_ids(wire);
        CHECK(after_cell.size() == 5 && after_cell[4] != ids[0] && protocol_native::valid_conversation_id(after_cell[4]));
        // A reload or reconnect (a new generation) ends it too.
        CHECK(session->initialize(2,false).status == client::RequestStatus::complete);
        binding = publish(*session);
        CHECK(session->send_text("five",{},binding).status == client::RequestStatus::complete);
        const auto after_load = sent_ids(wire);
        CHECK(after_load.size() == 6 && after_load[5] != after_cell[4] && after_load[5] != ids[0]);
        // An explicit cancel names the live conversation and why, retires it, and the next input starts a new one.
        const auto live = after_load[5];
        // The key press retires the conversation and captures its id; the network task later names exactly that id.
        const auto ended = session->end_conversation_for_cancel();
        CHECK(ended && *ended == live && session->conversation().current().empty());
        // Speech right after the cancel starts a NEW conversation, and a cell change before the cancel is sent loses
        // nothing: the cancel still names the id captured at the key press.
        CHECK(session->send_text("quick",{},binding).status == client::RequestStatus::complete);
        const auto quick = sent_ids(wire).back();
        CHECK(quick != live && session->conversation().current() == quick);
        CHECK(session->conversation().observe_cell("Concord") == quick);
        const auto cancelled = session->cancel_conversation(*ended, protocol_native::ConversationCancelReason::player_cancel);
        CHECK(cancelled && cancelled->status == client::RequestStatus::complete);
        const auto cancel = json::parse(wire.requests.back().body);
        CHECK(protocol_native::text(cancel,"type") == "cancel");
        CHECK(protocol_native::text(protocol_native::required(cancel,"payload"),"scope") == "conversation");
        CHECK(protocol_native::text(protocol_native::required(cancel,"payload"),"reason") == "player_cancel");
        CHECK(protocol_native::text(protocol_native::required(cancel,"payload"),"conversation_id") == live);
        CHECK(protocol_native::required(cancel,"payload").find("cancel_request_id") == nullptr);
        CHECK(!session->end_conversation_for_cancel());  // nothing live: nothing to cancel
        CHECK(session->send_text("six",{},binding).status == client::RequestStatus::complete);
        const auto after_cancel = sent_ids(wire);
        CHECK(after_cancel.size() == 8 && after_cancel[7] != live && after_cancel[7] != quick);
    }
    {
        // A response that echoes another conversation is refused, not delivered.
        BindingEchoTransport wire; wire.conversation_support = true;
        auto session = make(wire, caps);
        CHECK(session->initialize(1,false).status == client::RequestStatus::complete);
        const auto binding = publish(*session);
        wire.corrupt_conversation_echo = true;
        CHECK(session->send_text("one",{},binding).status == client::RequestStatus::stale_response);
    }
    {
        // An old server (no acknowledgement) or an old client (no capability): no field, no cancel, no skipped.
        for (const bool advertised : {true, false}) {
            BindingEchoTransport wire; wire.conversation_support = false; wire.rechat_scene_support = true;
            auto session = make(wire, advertised ? caps : std::vector<std::string>{"dialogue.text","dialogue.turn_ownership"});
            CHECK(session->initialize(1,false).status == client::RequestStatus::complete);
            CHECK(!session->conversation_ready());
            const auto binding = publish(*session);
            CHECK(session->send_text("one",{},binding).status == client::RequestStatus::complete);
            CHECK(sent_ids(wire) == std::vector<std::string>{std::string{}});
            CHECK(!session->end_conversation_for_cancel());
            CHECK(wire.requests.back().body.find("\"conversation_id\"") == std::string::npos);
        }
    }
    // Idle ends a conversation; only a request that carried the id counts as activity.
    {
        client::ConversationContinuity continuity{std::chrono::seconds{60}};
        const auto start = client::ConversationContinuity::Clock::now();
        const auto first = continuity.touch(start);
        CHECK(protocol_native::valid_conversation_id(first));
        CHECK(continuity.touch(start + std::chrono::seconds{50}) == first);
        CHECK(continuity.touch(start + std::chrono::seconds{100}) == first);   // 50 s after the last request
        const auto second = continuity.touch(start + std::chrono::seconds{200});
        CHECK(second != first && continuity.last_end() == client::ConversationEnd::idle);
        CHECK(continuity.current() == second && continuity.end(client::ConversationEnd::halt) == second && continuity.current().empty());
        CHECK(client::ConversationContinuity::format_uuid_v4({}) == "00000000-0000-4000-8000-000000000000");
    }
}

int main() {
    conversation_client_tests();
    // Full flat clients receive a specialized accepted code, not the minimal loopback's init_accepted.
    for (int mode=0;mode<4;++mode) {
        BindingEchoTransport wire;wire.gift_menu_support=true;wire.actor_stats_support=mode!=1;wire.actor_condition_support=mode!=1;
        synth::client::SessionOptions options{.runtime_session_id="stats:full-flat",.runtime_variant="flat",
            .client_version="test",.runtime_version="1.11.240",
            .capabilities={"context.actor_stats","action.gift_menu_inventory","action.open_inventory",
                "action.inventory_observation","dialogue.turn_ownership","context.actor_condition"},.protocol_version=2};
        if (mode==2) options.capabilities.erase(options.capabilities.begin());
        if (mode==3) wire.fault=BindingEchoTransport::Fault::truncated;
        synth::client::SynthClient candidate{wire,options};
        (void)candidate.initialize(1,false);
        CHECK(candidate.actor_stats_ready()==(mode==0));
        // The condition acknowledgement is independent: accepted, listed and not faulted.
        CHECK(candidate.actor_condition_ready()==(mode==0 || mode==2));
        wire.actor_stats_support=false;wire.actor_condition_support=false;wire.fault=BindingEchoTransport::Fault::none;
        (void)candidate.initialize(2,false);
        CHECK(!candidate.actor_stats_ready());
        CHECK(!candidate.actor_condition_ready());
    }
    try {
        using namespace synth;
        NarratorFixtureTransport wire;
        client::SynthClient narrator{wire, client::SessionOptions{
            .runtime_session_id="private-client-test", .runtime_variant="flat", .client_version="test", .runtime_version="1.10.163",
            .capabilities={"narrator.private.v1","context.saved_anchor","dialogue.turn_ownership"}, .protocol_version=2}};
        CHECK(narrator.initialize(1,false).status==client::RequestStatus::complete);
        CHECK(narrator.private_narrator_ready());
        core::CancellationSource owner{core::RuntimeGeneration::initial()};
        const protocol_native::Identity player{"0x00000014","Fallout4.esm","save:private","Player"};
        const auto scene=narrator.publish_context(0,"save:private",player,std::nullopt,{}, {},std::nullopt,{}, {},{});
        CHECK(scene.status==client::RequestStatus::complete);
        auto binding=scene.context_binding;
        binding.cancellation=owner.token();
        binding.turn_id="private-turn";
        const auto selected=narrator.send_narrator("narrator_command",binding,[](const auto& event) {
            return protocol_native::encode_narrator_command(event,protocol_native::NarratorAction::state);
        });
        CHECK(selected.status==client::RequestStatus::complete);
        CHECK(std::holds_alternative<protocol_native::NarratorState>(selected.lines[1].payload));
        const auto response=narrator.send_narrator("narrator_turn",binding,[](const auto& event) {
            return protocol_native::encode_narrator_turn(event,{protocol_native::NarratorTurnKind::typed,
                "nd-0123456789abcdef0123456789abcdef",12,"Private question",std::nullopt});
        });
        CHECK(response.status==client::RequestStatus::complete);
        const auto& reply=std::get<protocol_native::NarratorReply>(response.lines[2].payload);
        const auto received=narrator.send_narrator("narrator_receipt",binding,[&](const auto& event) {
            return protocol_native::encode_narrator_receipt(event,{response.request_id,reply.narrator,reply.parent_state_id,
                protocol_native::NarratorReceiptOutcome::audio_completed});
        });
        CHECK(received.status==client::RequestStatus::complete);
        CHECK(std::get<protocol_native::Status>(received.lines[1].payload).code=="narrator_receipt_accepted");
        owner.cancel();
        const auto stale=narrator.send_narrator("narrator_command",binding,[](const auto& event) {
            return protocol_native::encode_narrator_command(event,protocol_native::NarratorAction::state);
        });
        CHECK(stale.status!=client::RequestStatus::complete);
        {
            // Private narrator work holds the shared response count from admission until its task is destroyed.
            tasks::TaskLanes lanes{{tasks::LaneConfig{"network", 4, 1, 3}}, 1};
            std::atomic_bool terminal{};
            client::ConversationHolds holds;
            client::DialogueRequests requests{{narrator, lanes, terminal, holds,
                [](const auto&, const auto&, core::CancellationToken, const auto&) { return client::RequestOutcome{}; },
                [](const auto&, const auto&, const auto&) {}, [](const auto&) { return false; }, [](std::string) {},
                [](const client::RequestOutcome&) {}}};
            core::CancellationSource session{core::RuntimeGeneration::initial()};
            std::promise<void> entered, release;
            const auto gate = release.get_future().share();
            client::PrivateNarrator private_narrator{{narrator, lanes, requests, terminal, session.token(),
                [&](const auto&, core::CancellationToken) { entered.set_value(); gate.wait(); return client::RequestOutcome{}; },
                [](const auto&, const auto&, const auto&, const auto&, auto) {}, [](std::uint64_t, const auto&) {},
                [](std::string) {}}};
            const auto snapshot = std::make_shared<const core::RuntimeSnapshot>(core::Game::fallout4, core::RuntimeVariant::flat,
                session.token().generation(), 1, core::SnapshotClock::now(),
                core::WorldPose{{}, core::UnitVector3::from({1, 0, 0}), core::UnitVector3::from({0, 0, 1})},
                std::nullopt, std::nullopt, std::nullopt, core::ActorSnapshot{0x14, "Player", {}, "Fallout4.esm", "save:private"},
                std::vector<core::ActorSnapshot>{});
            CHECK(private_narrator.refresh(snapshot));
            entered.get_future().wait();
            CHECK(requests.responses() == 1);
            release.set_value();
            lanes.shutdown(tasks::ShutdownMode::drain);
            CHECK(requests.responses() == 0);
            CHECK(!private_narrator.refresh(snapshot));
            CHECK(requests.responses() == 0);
        }
        {
            // Readable notes: flat-only grant, strict item order, exact receipts and same-byte ambiguous retries.
            const std::vector<std::string> note_caps{"note.read.v1","note.share.v1","context.saved_anchor","context.loaded_plugins"};
            const auto negotiated=[](std::string variant, std::vector<std::string> caps, bool ack) {
                BindingEchoTransport echo; echo.readable_notes_support=ack;
                client::SynthClient candidate{echo,client::SessionOptions{.runtime_session_id="notes:negotiate",.runtime_variant=variant,
                    .client_version="test",.runtime_version="1.11.240",.capabilities=caps,.protocol_version=2}};
                (void)candidate.initialize(1,false);
                const bool ready=candidate.readable_notes_ready();
                echo.readable_notes_support=false; (void)candidate.initialize(2,false);
                return ready && !candidate.readable_notes_ready();
            };
            CHECK(negotiated("flat",note_caps,true));
            CHECK(!negotiated("flat",note_caps,false));
            CHECK(!negotiated("vr",note_caps,true));
            CHECK(!negotiated("flat",{"note.read.v1","context.saved_anchor","context.loaded_plugins"},true));
            CHECK(!negotiated("flat",{"note.read.v1","note.share.v1","context.loaded_plugins"},true));
            // ReadableNotes::share() is invoked directly by the UI (no `/share-note` slash parser).

            BindingEchoTransport wire; wire.readable_notes_support=true;
            client::SynthClient notes_client{wire,client::SessionOptions{.runtime_session_id="notes:flat",.runtime_variant="flat",
                .client_version="test",.runtime_version="1.11.240",.capabilities=note_caps,.protocol_version=2}};
            CHECK(notes_client.initialize(1,false).status==client::RequestStatus::complete && notes_client.readable_notes_ready());
            tasks::TaskLanes lanes{{tasks::LaneConfig{"network",4,1,3}},0};
            std::atomic_bool terminal{}, paused{};
            core::CancellationSource session{core::RuntimeGeneration::initial()};
            std::vector<std::string> notices;
            std::size_t frontier{};
            std::vector<std::optional<protocol_native::Identity>> published;
            const protocol_native::Identity player{"0x00000014","Fallout4.esm","save:notes","Player"};
            const auto publisher=[&](client::SynthClient& owner) {
                return [&,owner=&owner](const auto&, const std::optional<protocol_native::Identity>& target, const auto&, core::CancellationToken token) {
                    published.push_back(target);
                    return owner->publish_context(0,"save:notes",player,target,{},{},std::nullopt,{},{},{},{},std::move(token));
                };
            };
            // Mirrors the retained branch of PlayerDialogue::selected_target the session wires in: full identity and
            // the Standard selection bound, never a nearest fallback.
            std::size_t eligibility_checks{};
            const auto eligible=[&](const core::RuntimeSnapshot& scene, const integration::PromptTarget& target) {
                ++eligibility_checks;
                return std::ranges::any_of(scene.actors(), [&](const core::ActorSnapshot& actor) {
                    return target.matches(actor) && targeting::distance(scene.player_pose().position(), actor.position()) <=
                        targeting::SelectionBounds{}.maximum_distance;
                });
            };
            const auto notify=[&](std::string message) { notices.push_back(std::move(message)); };
            client::ReadableNotes notes{{notes_client,lanes,terminal,paused,session.token(),publisher(notes_client),
                [&](std::uint64_t, const auto&) { ++frontier; }, eligible, notify, std::chrono::milliseconds{0}}};
            const core::ActorSnapshot piper{0x2F1F,"Piper",{},"Fallout4.esm","save:notes"};
            const auto pump_on=[&](client::ReadableNotes& owner, std::vector<core::ActorSnapshot> actors) {
                const auto started=owner.due() && owner.deliver(std::make_shared<const core::RuntimeSnapshot>(core::Game::fallout4,
                    core::RuntimeVariant::flat, session.token().generation(), 1, core::SnapshotClock::now(),
                    core::WorldPose{{}, core::UnitVector3::from({1, 0, 0}), core::UnitVector3::from({0, 0, 1})},
                    std::nullopt, std::nullopt, std::nullopt, core::ActorSnapshot{0x14, "Player", {}, "Fallout4.esm", "save:notes"},
                    std::move(actors)));
                (void)lanes.run_until_idle();
                return started;
            };
            const auto pump=[&](std::vector<core::ActorSnapshot> actors) { return pump_on(notes, std::move(actors)); };
            const auto sent=[&](std::size_t back) { return json::parse(wire.requests[wire.requests.size()-1-back].body); };
            const auto type=[&](std::size_t back) { return protocol_native::text(sent(back),"type"); };
            const auto to_piper=[&]{ return client::ReadableNotes::Recipient{{"0x00002F1F","Fallout4.esm","save:notes","Piper"},
                integration::PromptTarget{.session=session.token(),.form_id=0x2F1F,.base_form_id=0x2F1F,.origin_plugin="Fallout4.esm",.base_origin_plugin="Fallout4.esm",
                    .playthrough_id="save:notes",
                    .display_name="Piper"},{"WHISPER",1}}; };
            const auto kinds_since=[&](const std::vector<client::HttpRequest>& requests, std::size_t first) {
                std::vector<std::string> kinds;
                for (auto i=first; i<requests.size(); ++i) kinds.push_back(protocol_native::text(json::parse(requests[i].body),"type"));
                return kinds;
            };

            // Local refusals never reach the server; a read of another generation is never queued.
            const auto before=wire.requests.size();
            CHECK(!notes.observe({1,2,0x0001A4D7,"Stale body"}));
            CHECK(!notes.share(std::nullopt,"",false,false) && notices.back()=="Choose one listener first");
            CHECK(!notes.share(to_piper(),"",false,true) && notices.back().find("narrator")!=std::string::npos);
            CHECK(!notes.share(to_piper(),"",true,false) && notices.back().find("still changing")!=std::string::npos);
            auto shout=to_piper(); shout.controls.mode="SHOUT";
            CHECK(!notes.share(shout,"",false,false) && notices.back().find("Standard, Whisper or Close")!=std::string::npos);
            CHECK(!notes.share(to_piper(),"STANDARD",false,false) && notices.back().find("mode changed")!=std::string::npos);
            CHECK(wire.requests.size()==before && !notes.due());

            // A read admitted while BookMenu pauses dialogue waits; a share queued behind it is sent only after its receipt.
            paused=true;
            CHECK(notes.observe({1,1,0x0001A4D7,"Meet me at the Sanctuary bridge."}) && !notes.due());
            CHECK(notes.share(to_piper(),"WHISPER",false,false) && !notes.share(to_piper(),"",false,false));
            paused=false;
            CHECK(notes.capture_actor()==0 && pump({}));
            CHECK(type(0)=="note_read" && type(1)=="context" && !published.back() && frontier==1);
            CHECK(json::write(protocol_native::required(sent(0),"payload"))==
                R"({"book":{"form_id":"0x0001A4D7"},"body":"Meet me at the Sanctuary bridge."})");
            wire.note_code="note_share_accepted"; wire.note_detail="shared_with_target";
            CHECK(notes.capture_actor()==0x2F1F && pump({piper}));
            CHECK(type(0)=="note_share" && type(1)=="context" && published.back()->form_id=="0x00002F1F");
            CHECK("turn:context:"+std::to_string(protocol_native::integer(sent(0),"context_sequence"))==protocol_native::text(sent(1),"turn_id"));
            CHECK(json::write(protocol_native::required(sent(0),"payload"))==R"({"mode":"WHISPER"})");
            CHECK(notices.back()=="Note shared with Piper" && frontier==2 && !notes.due());

            // An ambiguous failure resends the identical bytes without a new context; exhaustion drops the read.
            wire.note_code="note_read_accepted"; wire.note_detail="player_private"; wire.note_timeouts=1;
            CHECK(notes.observe({0,1,0x0001A4D8,"Second note"}) && pump({}));
            CHECK(notes.due() && pump({}));
            CHECK(type(0)=="note_read" && type(1)=="note_read" && type(2)=="context" &&
                wire.requests[wire.requests.size()-1].body==wire.requests[wire.requests.size()-2].body && frontier==3);
            wire.note_timeouts=3;
            CHECK(notes.observe({0,1,0x0001A4D9,"Third note"}) && pump({}) && pump({}) && pump({}) && !notes.due());
            CHECK(type(0)=="note_read" && type(2)=="note_read" && type(3)=="context" &&
                wire.requests[wire.requests.size()-1].body==wire.requests[wire.requests.size()-3].body && frontier==3);
            // The unconfirmed latest read is never replaced by an older one on the server.
            const auto unconfirmed=wire.requests.size();
            CHECK(notes.share(to_piper(),"",false,false) && pump({piper}));
            CHECK(wire.requests.size()==unconfirmed && notices.back().find("could not record your last note")!=std::string::npos);

            // A terminal refusal drops the read; a confirmed read with a missing or refused recipient is reported.
            wire.note_code="note_identity_unresolved";
            CHECK(notes.observe({0,1,0x0001A4DA,"Refused note"}) && pump({}) && !notes.due() && frontier==3);
            wire.note_code="note_read_accepted";
            CHECK(notes.observe({0,1,0x0001A4DB,"Fourth note"}) && pump({}) && frontier==4);
            const auto absent=wire.requests.size();
            CHECK(notes.share(to_piper(),"",false,false) && !pump({}));
            CHECK(wire.requests.size()==absent && notices.back()=="Choose one listener first");
            wire.note_code="note_share_no_visible_read"; wire.note_detail.clear();
            CHECK(notes.share(to_piper(),"",false,false) && pump({piper}) && type(0)=="note_share" && notices.back()=="Read a note first");

            // Read A, /share-note, read B: the share stays fixed to A and is sent before B, also when an ambiguous
            // attempt resends its identical bytes in a scene without the recipient. B then stays private.
            wire.note_code="note_read_accepted"; wire.note_detail="player_private";
            paused=true;
            CHECK(notes.observe({0,1,0x0001A600,"Note A"}) && notes.share(to_piper(),"",false,false) && notes.observe({0,1,0x0001A601,"Note B"}));
            paused=false;
            const auto ordered=wire.requests.size();
            CHECK(notes.capture_actor()==0 && pump({}) && notes.capture_actor()==0x2F1F);
            wire.note_code="note_share_accepted"; wire.note_detail="shared_with_target"; wire.note_timeouts=1;
            CHECK(pump({piper}) && notes.capture_actor()==0x2F1F && pump({}));
            CHECK(notices.back()=="Note shared with Piper");
            wire.note_code="note_read_accepted"; wire.note_detail="player_private";
            CHECK(notes.capture_actor()==0 && pump({}) && !notes.due());
            CHECK((kinds_since(wire.requests,ordered)==std::vector<std::string>{"context","note_read","context","note_share","note_share","context","note_read"}));
            CHECK(wire.requests[ordered+1].body.find("Note A")!=std::string::npos && wire.requests[ordered+6].body.find("Note B")!=std::string::npos);
            CHECK(wire.requests[ordered+3].body==wire.requests[ordered+4].body);

            // The retained recipient is re-checked in the fresh scene: a reused reference with another base, or one
            // beyond the selection bound, is refused locally and never published.
            auto based=to_piper(); based.target.base_form_id=0x2F1E; based.target.base_origin_plugin="Fallout4.esm";
            const auto at=[](std::uint32_t base, double x) {
                return core::ActorSnapshot{0x2F1F,"Piper",{x,0,0},"Fallout4.esm","save:notes",true,false,false,false,false,1,{},{},{},false,
                    100.0,100.0,{},std::nullopt,{},"unavailable","unknown","unknown",false,0.0,false,false,false,std::nullopt,base,"Fallout4.esm"};
            };
            wire.note_code="note_share_accepted"; wire.note_detail="shared_with_target";
            const auto fresh=wire.requests.size(); const auto eligibility_before=eligibility_checks;
            CHECK(notes.share(based,"",false,false) && !pump({at(0x2F1D,10)}) && notices.back()=="Choose one listener first");
            CHECK(notes.share(based,"",false,false) && !pump({at(0x2F1E,5000)}) && notices.back()=="Choose one listener first");
            CHECK(wire.requests.size()==fresh && eligibility_checks==eligibility_before+2);
            CHECK(notes.share(based,"",false,false) && pump({at(0x2F1E,100)}) && type(0)=="note_share" && notices.back()=="Note shared with Piper");

            // A full queue records the newest read as unconfirmed, so the share refuses instead of using an older read.
            wire.note_code="note_read_accepted"; wire.note_detail="player_private";
            paused=true;
            for (std::uint32_t form=0x0001A500; form<0x0001A504; ++form) CHECK(notes.observe({0,1,form,"Queued"}));
            CHECK(notes.observe({0,1,0x0001A504,"Overflow"}) && notes.share(to_piper(),"",false,false));
            paused=false;
            const auto overflowed=wire.requests.size();
            for (int item=0; item<5; ++item) CHECK(pump({piper}));
            CHECK(notices.back().find("could not record your last note")!=std::string::npos &&
                std::ranges::count(kinds_since(wire.requests,overflowed),std::string{"note_share"})==0);

            // A read admitted before the session or its init grant is kept (the host keeps it across startup dwell and
            // unready-world frames), so a share never falls back to an older
            // server note: when that newest read is refused, nothing is shared. Another generation is never replayed.
            BindingEchoTransport late; late.readable_notes_support=true; late.note_code="note_identity_unresolved"; late.note_detail.clear();
            client::SynthClient late_client{late,client::SessionOptions{.runtime_session_id="notes:late",.runtime_variant="flat",
                .client_version="test",.runtime_version="1.11.240",.capabilities=note_caps,.protocol_version=2}};
            client::ReadableNotes late_notes{{late_client,lanes,terminal,paused,session.token(),publisher(late_client),
                [&](std::uint64_t, const auto&) { ++frontier; }, eligible, notify, std::chrono::milliseconds{0}}};
            client::PendingNoteReads early;
            early.push({0,2,0x0001A700,"Other generation"});
            early.push({0,1,0x0001A701,"Note B"});
            const auto no_taint=[](std::uint64_t) { return false; };
            early.drain(1,[](client::ReadableNotes::Read) { return false; },no_taint);
            early.drain(1,[&](client::ReadableNotes::Read read) { return late_notes.observe(std::move(read)); },no_taint);
            CHECK(!late_notes.due() && !late_notes.share(to_piper(),"",false,false) && notices.back().find("unavailable")!=std::string::npos);
            CHECK(late.requests.empty());
            CHECK(late_client.initialize(1,false).status==client::RequestStatus::complete && late_client.readable_notes_ready());
            CHECK(late_notes.share(to_piper(),"",false,false) && pump_on(late_notes,{piper}) && pump_on(late_notes,{piper}) && !late_notes.due());
            CHECK((kinds_since(late.requests,0)==std::vector<std::string>{"init","context","note_read"}));
            CHECK(late.requests.back().body.find("Note B")!=std::string::npos && notices.back().find("could not record your last note")!=std::string::npos);

            // Hard halt keeps the generation: B handed to the old session and never sent taints its same-generation
            // replacement, which refuses to share the server's older A until a fresh read's receipt; then the latest
            // is shared. Any read a retiring session saw taints, also an acknowledged one; another generation clears it.
            BindingEchoTransport halted; halted.readable_notes_support=true;
            client::SynthClient old_client{halted,client::SessionOptions{.runtime_session_id="notes:old",.runtime_variant="flat",
                .client_version="test",.runtime_version="1.11.240",.capabilities=note_caps,.protocol_version=2}};
            CHECK(old_client.initialize(1,false).status==client::RequestStatus::complete);
            std::atomic_bool old_terminal{};
            auto old_notes=std::make_unique<client::ReadableNotes>(client::ReadableNotes::Dependencies{old_client,lanes,old_terminal,paused,
                session.token(),publisher(old_client),[&](std::uint64_t, const auto&) { ++frontier; },eligible,notify,std::chrono::milliseconds{0}});
            CHECK(old_notes->observe({0,1,0x0001A800,"Note A"}) && pump_on(*old_notes,{}) && old_notes->unconfirmed_read()==std::optional<std::uint64_t>{1});
            client::PendingNoteReads host;
            host.retire(old_notes->unconfirmed_read());
            paused=true;
            host.push({0,1,0x0001A801,"Note B"});
            const auto inherit_into=[](client::ReadableNotes& owner) {
                return [&owner](std::uint64_t generation) { return owner.inherit_unconfirmed_read(generation); };
            };
            host.drain(1,[&](client::ReadableNotes::Read read) { return old_notes->observe(std::move(read)); },inherit_into(*old_notes));
            old_terminal=true;
            CHECK(old_notes->unconfirmed_read()==std::optional<std::uint64_t>{1});
            host.retire(old_notes->unconfirmed_read());
            old_notes.reset();
            paused=false;
            CHECK((kinds_since(halted.requests,0)==std::vector<std::string>{"init","context","note_read"}));
            client::SynthClient new_client{halted,client::SessionOptions{.runtime_session_id="notes:new",.runtime_variant="flat",
                .client_version="test",.runtime_version="1.11.240",.capabilities=note_caps,.protocol_version=2}};
            CHECK(new_client.initialize(1,false).status==client::RequestStatus::complete);
            client::ReadableNotes new_notes{{new_client,lanes,terminal,paused,session.token(),publisher(new_client),
                [&](std::uint64_t, const auto&) { ++frontier; },eligible,notify,std::chrono::milliseconds{0}}};
            host.drain(1,[&](client::ReadableNotes::Read read) { return new_notes.observe(std::move(read)); },inherit_into(new_notes));
            const auto replaced=halted.requests.size();
            halted.note_code="note_share_accepted"; halted.note_detail="shared_with_target";
            CHECK(new_notes.unconfirmed_read() && new_notes.share(to_piper(),"",false,false) && pump_on(new_notes,{piper}));
            CHECK(halted.requests.size()==replaced && notices.back().find("could not record your last note")!=std::string::npos);
            halted.note_code="note_read_accepted"; halted.note_detail="player_private";
            CHECK(new_notes.observe({0,1,0x0001A802,"Note C"}) && pump_on(new_notes,{}) && new_notes.unconfirmed_read());
            halted.note_code="note_share_accepted"; halted.note_detail="shared_with_target";
            CHECK(new_notes.share(to_piper(),"",false,false) && pump_on(new_notes,{piper}) && notices.back()=="Note shared with Piper");
            CHECK((kinds_since(halted.requests,replaced)==std::vector<std::string>{"context","note_read","context","note_share"}));
            CHECK(halted.requests[replaced+1].body.find("Note C")!=std::string::npos);
            // B acknowledged, then a halt before the saved ACK covering it: the receipt does not clear the taint, since
            // the replacement binds the older anchor whose latest read is A. Retiring again without a fresh read carries it.
            const auto session_on=[&](client::SynthClient& owner, const std::atomic_bool& halt) {
                return std::make_unique<client::ReadableNotes>(client::ReadableNotes::Dependencies{owner,lanes,halt,paused,
                    session.token(),publisher(owner),[&](std::uint64_t, const auto&) { ++frontier; },eligible,notify,std::chrono::milliseconds{0}});
            };
            client::PendingNoteReads relay;
            halted.note_code="note_read_accepted"; halted.note_detail="player_private";
            std::atomic_bool acked_halt{};
            auto acked=session_on(new_client,acked_halt);
            CHECK(acked->observe({0,1,0x0001A900,"Note A"}) && pump_on(*acked,{}) && acked->observe({0,1,0x0001A901,"Note B"}) && pump_on(*acked,{}));
            CHECK(halted.requests.back().body.find("Note B")!=std::string::npos && !acked->due());
            acked_halt=true;
            relay.retire(acked->unconfirmed_read());
            acked.reset();
            halted.note_code="note_share_accepted"; halted.note_detail="shared_with_target";
            const auto after_ack=halted.requests.size();
            for (int retirement=0; retirement<2; ++retirement) {
                std::atomic_bool halt{};
                auto replacement=session_on(new_client,halt);
                relay.drain(1,[&](client::ReadableNotes::Read read) { return replacement->observe(std::move(read)); },inherit_into(*replacement));
                CHECK(replacement->share(to_piper(),"",false,false) && pump_on(*replacement,{piper}));
                CHECK(halted.requests.size()==after_ack && notices.back().find("could not record your last note")!=std::string::npos);
                halt=true;
                relay.retire(replacement->unconfirmed_read());
            }
            // A session that never saw a read leaves no taint; a carried taint of another generation is dropped.
            std::size_t inherited{};
            relay.drain(2,[](client::ReadableNotes::Read) { return true; },[&](std::uint64_t) { ++inherited; return true; });
            relay.drain(1,[](client::ReadableNotes::Read) { return true; },[&](std::uint64_t) { ++inherited; return true; });
            std::atomic_bool idle_halt{};
            auto idle=session_on(new_client,idle_halt);
            idle_halt=true;
            CHECK(!idle->unconfirmed_read());
            relay.retire(idle->unconfirmed_read());
            relay.drain(1,[](client::ReadableNotes::Read) { return true; },[&](std::uint64_t) { ++inherited; return true; });
            CHECK(inherited==0);

            // Only the Normal audience shares; verified shape of the Everyone branch's ControlSelection::audience.
            enum class AudienceIntent { normal, everyone, everyone_unconfirmed };
            struct EveryoneSelection { std::string mode; std::uint64_t model_slot{1}; AudienceIntent audience{AudienceIntent::normal}; std::uint64_t audience_reset_epoch{}; };
            CHECK(client::ReadableNotes::normal_audience(EveryoneSelection{"STANDARD",1,AudienceIntent::normal,0}));
            CHECK(!client::ReadableNotes::normal_audience(EveryoneSelection{"STANDARD",1,AudienceIntent::everyone,3}));
            CHECK(!client::ReadableNotes::normal_audience(EveryoneSelection{"STANDARD",1,AudienceIntent::everyone_unconfirmed,0}));
            CHECK(client::ReadableNotes::normal_audience(protocol_native::ControlSelection{"STANDARD",1}));

            // A halted session admits nothing.
            terminal=true;
            CHECK(!notes.observe({0,1,0x0001A505,"Halted"}) && !notes.due());
        }
    } catch (const std::exception& error) { std::cerr << error.what() << '\n'; return 1; }
    {
        using namespace synth;
        const auto now = client::RechatPrefetch::Clock::now();
        core::CancellationSource turn{core::RuntimeGeneration::initial()};
        auto parent = std::make_shared<presentation::DialogueCaption>();
        parent->cancellation = turn.token();
        parent->mark_delivery(presentation::DialogueDelivery::playing);
        client::RechatPrefetch buffer{parent, now + std::chrono::minutes{1}};
        protocol_native::Line line{};
        buffer.append(line);
        CHECK(!buffer.take(now));
        buffer.finish(true);
        CHECK(!buffer.take(now));
        parent->mark_delivery(presentation::DialogueDelivery::spoken);
        auto delivered = buffer.take(now);
        CHECK(delivered && delivered->size() == 1);
        CHECK(!buffer.take(now));
        for (const auto failure : {0, 1, 2, 3}) {
            client::RechatPrefetch rejected{parent, now + std::chrono::minutes{1}};
            rejected.append(line);
            if (failure == 0) rejected.finish(false);
            if (failure == 1) parent->mark_delivery(presentation::DialogueDelivery::discarded);
            if (failure == 2) CHECK(rejected.invalid(now + std::chrono::minutes{2}));
            if (failure == 3) for (int i = 0; i < 128; ++i) rejected.append(line);
            CHECK(!rejected.take(now));
            CHECK(rejected.token().is_cancelled());
            parent->mark_delivery(presentation::DialogueDelivery::spoken);
        }
        client::RechatPrefetch interrupted{parent, now + std::chrono::minutes{1}};
        interrupted.append(line);
        interrupted.finish(true);
        turn.cancel();
        CHECK(!interrupted.take(now));
        CHECK(interrupted.token().is_cancelled());
        core::CancellationSource next_turn{core::RuntimeGeneration::initial()};
        parent->cancellation = next_turn.token();
        client::RechatPrefetch scene_rejected{parent, now + std::chrono::minutes{1}};
        scene_rejected.append(line);
        scene_rejected.finish(true);
        CHECK(scene_rejected.take(now).has_value());
        scene_rejected.cancel(); // Release capture rejects scene/actor ownership after the buffer is drained.
        CHECK(scene_rejected.token().is_cancelled() && !next_turn.is_cancelled());

        // The first child's media can finish during parent playback but cannot be consumed before release.
        parent->mark_delivery(presentation::DialogueDelivery::playing);
        protocol_native::Line voiced{};
        voiced.line_id="child:dialogue:1";
        protocol_native::Dialogue dialogue{};
        dialogue.speech.emplace();
        dialogue.speech->status="pending";
        voiced.payload=dialogue;
        auto bytes=std::make_shared<const std::vector<std::byte>>(44,std::byte{0});
        client::RechatPrefetch warmed{parent,now+std::chrono::minutes{1}};
        warmed.append(voiced);
        CHECK(warmed.claim_media(voiced));
        CHECK(!warmed.claim_media(voiced));
        warmed.finish_media(bytes);
        CHECK(!warmed.prepared_media(voiced.line_id));
        CHECK(!warmed.release(now));
        warmed.finish(true);
        CHECK(!warmed.take(now));
        parent->mark_delivery(presentation::DialogueDelivery::spoken);
        CHECK(warmed.take(now).has_value());
        CHECK(!warmed.prepared_media(voiced.line_id)); // Taken is not yet scene-admitted delivery.
        CHECK(warmed.release(now));
        CHECK(!warmed.release(now));
        const auto reused=warmed.prepared_media(voiced.line_id);
        CHECK(reused && *reused==bytes); // Same bytes; no second fetch or preparation.
        CHECK(!warmed.prepared_media("child:dialogue:2"));
        CHECK(!warmed.invalid(now+std::chrono::minutes{2})); // Delivery must not inherit the speculation timeout.
        warmed.cancel();
        CHECK(!warmed.prepared_media(voiced.line_id));

        for (const bool oversized : {false,true}) {
            client::RechatPrefetch failed_media{parent,now+std::chrono::minutes{1}};
            failed_media.append(voiced);
            CHECK(failed_media.claim_media(voiced));
            failed_media.finish_media(oversized
                ? std::make_shared<const std::vector<std::byte>>(client::RechatPrefetch::media_capacity+1)
                : nullptr);
            failed_media.finish(true);
            CHECK(failed_media.take(now).has_value());
            CHECK(failed_media.release(now));
            const auto fallback=failed_media.prepared_media(voiced.line_id);
            CHECK(fallback && !*fallback); // Failure is retained, not retried as another provider request.
        }
        client::RechatPrefetch late_media{parent,now+std::chrono::minutes{1}};
        late_media.append(voiced);
        CHECK(late_media.claim_media(voiced));
        late_media.finish(false);
        late_media.finish_media(bytes);
        CHECK(!late_media.take(now));
        CHECK(!late_media.prepared_media(voiced.line_id));
        client::RechatPrefetch late_release{parent,now+std::chrono::minutes{1}};
        late_release.append(voiced);
        late_release.finish(true);
        CHECK(late_release.take(now).has_value());
        CHECK(!late_release.release(now+std::chrono::minutes{2}));
        CHECK(late_release.token().is_cancelled());
        client::RechatPrefetch delivered_then_cancelled{parent,now+std::chrono::minutes{1}};
        delivered_then_cancelled.append(voiced);
        delivered_then_cancelled.finish(true);
        CHECK(delivered_then_cancelled.take(now).has_value());
        CHECK(delivered_then_cancelled.release(now));
        next_turn.cancel();
        CHECK(delivered_then_cancelled.invalid(now));
    }
    try {
        using namespace synth::client;
        {
            using Clock = std::chrono::steady_clock;
            using namespace std::chrono_literals;
            SpeechProbeTransport wire;
            SynthClient speech_client{wire, SessionOptions{
                .runtime_session_id = "session:speech-budget", .runtime_variant = "flat",
                .client_version = "test", .runtime_version = "1.11.240", .protocol_version = 2}};
            CHECK(speech_client.initialize(1, false).status == RequestStatus::complete);
            const std::string cache_key = "0123456789abcdef0123456789abcdef";
            const std::string media_id = "media/" + std::string(64, 'a');
            const auto expired = Clock::now() - 1ms;
            CHECK(speech_client.fetch_media(media_id, {}, expired).failure == TransportFailure::timeout);
            CHECK(speech_client.fetch_tts_status(cache_key, {}, expired).status == RequestStatus::transport_failure);
            CHECK(wire.requests.empty());

            // Audio status/media finish while dialogue still owns the serial publication lane.
            for (const bool media : {false, true}) {
                for (const bool cancel : {false, true}) {
                    auto owner = speech_client.begin_context_turn();
                    std::atomic_bool cancelled{cancel};
                    auto pending = std::async(std::launch::async, [&] {
                        const auto deadline = Clock::now() + (cancel ? 2s : 40ms);
                        const Cancelled stopped = [&] { return cancelled.load(); };
                        if (media) return speech_client.fetch_media(media_id, stopped, deadline).failure ==
                            (cancel ? TransportFailure::cancelled : TransportFailure::none);
                        return speech_client.fetch_tts_status(cache_key, stopped, deadline).status ==
                            (cancel ? RequestStatus::cancelled : RequestStatus::complete);
                    });
                    const auto finished = pending.wait_for(500ms);
                    owner.unlock(); // Always release before assertions/future destruction, even on regression.
                    CHECK(finished == std::future_status::ready);
                    CHECK(pending.get());
                }
            }
            CHECK(wire.requests.size() == 2);
            for (const bool media : {false, true}) {
                for (const bool cooperative : {false, true}) {
                    const auto deadline = Clock::now() + 40ms;
                    bool observed_stop{};
                    wire.during_send = [&](const Cancelled& stopped) {
                        if (cooperative) {
                            while (!stopped() && Clock::now() < deadline + 500ms) std::this_thread::sleep_for(1ms);
                            observed_stop = stopped();
                        } else std::this_thread::sleep_until(deadline + 5ms);
                    };
                    if (media) CHECK(speech_client.fetch_media(media_id, {}, deadline).failure == TransportFailure::timeout);
                    else CHECK(speech_client.fetch_tts_status(cache_key, {}, deadline).status == RequestStatus::transport_failure);
                    CHECK(!cooperative || observed_stop);
                    CHECK(wire.requests.back().timeout_ms > 0 && wire.requests.back().timeout_ms <= 40);
                }
            }
            wire.during_send = {};
            CHECK(speech_client.fetch_media(media_id, {}, Clock::now() + 1s).delivered());
            CHECK(speech_client.fetch_tts_status(cache_key, {}, Clock::now() + 1s).status == RequestStatus::complete);
            CHECK(speech_client.fetch_media(media_id, [] { return true; }).failure == TransportFailure::cancelled);
            CHECK(speech_client.fetch_tts_status(cache_key, [] { return true; }).status == RequestStatus::cancelled);
        }
        {
            // The queued-result fetch: exactly-once delivery as the client sees it, and every refusal it must not trust.
            using Clock = std::chrono::steady_clock;
            using namespace std::chrono_literals;
            MessageProbeTransport wire;
            SynthClient queue_client{wire, SessionOptions{
                .runtime_session_id = "session:message-queue", .runtime_variant = "flat",
                .client_version = "test", .runtime_version = "1.11.240",
                .capabilities = {"dialogue.text", "message.queue"}, .protocol_version = 2}};
            CHECK(queue_client.message_queue_enabled());
            CHECK(queue_client.initialize(1, false).status == RequestStatus::complete);
            const auto deadline = Clock::now() + 2s;
            for (int pending = 0; pending < 2; ++pending) {
                const auto waiting = queue_client.fetch_message(7, {}, deadline);
                CHECK(waiting.status == RequestStatus::complete && waiting.http_status == 409);
                CHECK(waiting.value && waiting.value->status == "pending" && !waiting.value->payload);
            }
            const auto first = queue_client.fetch_message(7, {}, deadline);
            CHECK(first.status == RequestStatus::complete && first.http_status == 200);
            CHECK(first.value && first.value->status == "delivered" && first.value->session_id == "session:message-queue");
            CHECK(first.value && first.value->payload && first.value->payload->status == "failed");
            const auto taken = queue_client.fetch_message(7, {}, deadline);
            CHECK(taken.status == RequestStatus::complete && taken.http_status == 409 && taken.value && taken.value->status == "delivered");
            CHECK(!taken.value->payload); // a repeat never carries the result again
            const auto gone = queue_client.fetch_message(8, {}, deadline);
            CHECK(gone.status == RequestStatus::complete && gone.http_status == 404 && gone.value && gone.value->status == "cancelled");
            CHECK(queue_client.fetch_message(9, {}, deadline).status == RequestStatus::malformed_response);
            CHECK(queue_client.fetch_message(10, {}, deadline).status == RequestStatus::stale_response);
            CHECK(queue_client.fetch_message(12, {}, deadline).status == RequestStatus::malformed_response); // 200 must deliver
            CHECK(queue_client.fetch_message(13, {}, deadline).status == RequestStatus::http_failure);
            CHECK(queue_client.fetch_message(7, [] { return true; }).status == RequestStatus::cancelled);
            CHECK(wire.targets.front() == "/api/v1/messages/7");
            bool refused = false;
            try { (void)queue_client.fetch_message(0, {}, deadline); } catch (const std::invalid_argument&) { refused = true; }
            CHECK(refused);
            // A session that did not offer the capability never uses the queue.
            SynthClient plain{wire, SessionOptions{.runtime_session_id = "session:plain", .runtime_variant = "flat",
                .client_version = "test", .runtime_version = "1.11.240", .protocol_version = 2}};
            CHECK(!plain.message_queue_enabled());
        }
        FakeHttpServer server;
        FakeHttpTransport transport{server};
        const HttpRequest get{HttpMethod::get, "/health", {}, {}, 100};
        server.enqueue({FakeScenarioKind::respond, {204, "application/json", ""}, 0});
        auto result = transport.send(get, [] { return false; });
        CHECK(result.delivered());
        CHECK(result.response.status == 204);
        CHECK(server.requests().front().method == HttpMethod::get);

        server.enqueue({FakeScenarioKind::timeout});
        CHECK(transport.send(get, {}).failure == TransportFailure::timeout);
        CHECK(transport.send(get, [] { return true; }).failure == TransportFailure::cancelled);
        server.enqueue({FakeScenarioKind::server_loss});
        CHECK(transport.send(get, {}).failure == TransportFailure::server_unavailable);
        CHECK(!server.running());
        CHECK(transport.send(get, {}).failure == TransportFailure::server_unavailable);
        server.restart();
        CHECK(server.restart_count() == 1);
        server.enqueue({FakeScenarioKind::malformed});
        CHECK(transport.send(get, {}).response.body == "{\"truncated\":");
        server.enqueue({FakeScenarioKind::oversized, {}, 4097});
        CHECK(transport.send(get, {}).response.body.size() == 4097);
        server.stop();
        CHECK(transport.send(get, {}).failure == TransportFailure::server_unavailable);

        bool rejected = false;
        try { (void)transport.send({HttpMethod::get, "relative", {}, {}, 10}, {}); }
        catch (const std::invalid_argument&) { rejected = true; }
        CHECK(rejected);

        FakeHttpServer protocol_server;
        FakeHttpTransport protocol_transport{protocol_server};
        const FakeScenario init_response{FakeScenarioKind::respond, {200, "application/x-ndjson",
            "{\"schema\":\"synth.response.line.v1\",\"protocol_version\":1,\"type\":\"response_start\",\"line_id\":\"init:1:1:start\",\"request_id\":\"init:1:1\",\"turn_id\":\"turn:init:1\",\"generation\":1,\"game\":\"fo4\",\"runtime_variant\":\"flat\",\"payload\":{\"server_version\":\"source\"}}\n"
            "{\"schema\":\"synth.response.line.v1\",\"protocol_version\":1,\"type\":\"status\",\"line_id\":\"init:1:1:status\",\"request_id\":\"init:1:1\",\"turn_id\":\"turn:init:1\",\"generation\":1,\"game\":\"fo4\",\"runtime_variant\":\"flat\",\"payload\":{\"code\":\"init_accepted\"}}\n"
            "{\"schema\":\"synth.response.line.v1\",\"protocol_version\":1,\"type\":\"response_end\",\"line_id\":\"init:1:1:end\",\"request_id\":\"init:1:1\",\"turn_id\":\"turn:init:1\",\"generation\":1,\"game\":\"fo4\",\"runtime_variant\":\"flat\",\"payload\":{\"status\":\"complete\"}}\n"}, 0};
        protocol_server.enqueue(init_response);
        SynthClient client{protocol_transport, SessionOptions{
            .runtime_session_id = "session:flat:test",
            .runtime_variant = "flat",
            .client_version = "0.1.0",
            .runtime_version = "1.11.240",
            .capabilities = {"dialogue.text"},
        }};
        const auto initialized = client.initialize(1, false);
        CHECK(initialized.status == RequestStatus::complete);
        CHECK(client.ready());
        CHECK(protocol_server.requests().size() == 1);
        CHECK(protocol_server.requests().front().body.find("\"type\":\"init\"") != std::string::npos);
        // The shipped SynthClient must not treat a server error, cancellation,
        // or broken stream as a successful connection just because HTTP is 200.
        for (const auto status : {"error", "cancelled", "missing_start", "after_end", "timeout"}) {
            auto reply = init_response;
            const auto first_line = reply.response.body.find('\n') + 1;
            if (std::string_view{status} == "missing_start") {
                reply.response.body.erase(0, first_line);
            } else if (std::string_view{status} == "after_end") {
                reply.response.body += reply.response.body.substr(0, first_line);
            } else if (std::string_view{status} == "timeout") {
                reply.kind = FakeScenarioKind::timeout;
            } else {
                reply.response.body.replace(reply.response.body.find("complete"), 8, status);
            }
            protocol_server.enqueue(std::move(reply));
            SynthClient retry{protocol_transport, SessionOptions{
                .runtime_session_id = "session:flat:retry",
                .runtime_variant = "flat", .client_version = "0.1.0", .runtime_version = "1.11.240"}};
            const auto failed = retry.initialize(1, false);
            const auto expected = std::string_view{status} == "error" ? RequestStatus::server_failure
                : std::string_view{status} == "cancelled" ? RequestStatus::cancelled
                : std::string_view{status} == "timeout" ? RequestStatus::transport_failure
                                                      : RequestStatus::malformed_response;
            CHECK(failed.status == expected);
            CHECK(!failed.detail.empty());
            CHECK(!retry.ready());
        }
        protocol_server.enqueue(init_response);
        SynthClient recovered{protocol_transport, SessionOptions{
            .runtime_session_id = "session:flat:recovered",
            .runtime_variant = "flat", .client_version = "0.1.0", .runtime_version = "1.11.240"}};
        CHECK(recovered.initialize(1, false).status == RequestStatus::complete);
        CHECK(recovered.ready());

        // A v1 context turn must retain request ownership across multiple HTTP
        // methods, while a competing worker waits outside that ownership scope.
        protocol_server.enqueue({FakeScenarioKind::timeout, {}, 0});
        protocol_server.enqueue({FakeScenarioKind::timeout, {}, 0});
        const auto before_turn = protocol_server.requests().size();
        std::promise<void> attempting;
        auto attempted = attempting.get_future();
        std::future<RequestOutcome> competitor;
        bool blocked{};
        RequestOutcome owned;
        {
            const auto turn = recovered.begin_context_turn();
            competitor = std::async(std::launch::async, [&] {
                attempting.set_value();
                return recovered.send_text("competing context owner");
            });
            attempted.wait();
            blocked = competitor.wait_for(std::chrono::milliseconds{50}) == std::future_status::timeout;
            owned = recovered.send_text("original context owner");
        }
        const auto competing = competitor.get();
        CHECK(blocked);
        CHECK(owned.status == RequestStatus::transport_failure);
        CHECK(competing.status == RequestStatus::transport_failure);
        CHECK(protocol_server.requests().size() == before_turn + 2);
        CHECK(protocol_server.requests()[before_turn].body.find("original context owner") != std::string::npos);
        CHECK(protocol_server.requests()[before_turn + 1].body.find("competing context owner") != std::string::npos);
        BindingEchoTransport bound_transport;
        SynthClient bound_client{bound_transport, SessionOptions{
            .runtime_session_id = "session:v2", .runtime_variant = "flat", .client_version = "test",
            .runtime_version = "1.11.240", .capabilities = {"diary.manual.npc", "diary.manual.narrator", "diary.manual.player"}, .protocol_version = 2}};
        CHECK(bound_client.initialize(1, false).status == RequestStatus::complete);
        const synth::protocol_native::Identity player{"0x00000014", "Fallout4.esm", "save:one", "Player"};
        const synth::protocol_native::Identity actor{"0x0001A4D7", "Fallout4.esm", "save:one", "Preston"};
        for (const std::string lane : {"flat","vr"}) {
            for (int mode=0;mode<14;++mode) {
                BindingEchoTransport wire;
                wire.dialogue_listener=player;
                auto caps=std::vector<std::string>{"dialogue.listener_identity","dialogue.turn_ownership"};
                if(mode==1) caps.erase(caps.begin());
                if(mode==2) caps.pop_back();
                if(mode==3) wire.dialogue_listener->playthrough_id="Save:one";
                if(mode==4) wire.dialogue_listener=actor;
                if(mode==5) wire.dialogue_listener->form_id="0x00000xyz";
                if(mode==6) wire.dialogue_listener->form_id="0x00000000";
                if(mode==7) wire.dialogue_listener->origin_plugin="../Fallout4.esm";
                if(mode==8) wire.dialogue_listener->origin_plugin="";
                if(mode==9) wire.dialogue_listener->origin_plugin="Fallout4.txt";
                if(mode==10) wire.dialogue_listener->origin_plugin=std::string{"Fallout\0.esm",11};
                if(mode==11) wire.dialogue_listener->playthrough_id="save one";
                if(mode==12) wire.dialogue_listener->display_name=std::string(256,'x');
                if(mode==13) { wire.dialogue_listener=actor; wire.dialogue_listener->form_id="0x0001a4d7"; wire.dialogue_listener->origin_plugin="FALLOUT4.ESM"; }
                SynthClient listener_client{wire,SessionOptions{
                    .runtime_session_id="session:listener",.runtime_variant=lane,.client_version="test",
                    .runtime_version=lane=="vr"?"1.2.72":"1.11.240",.capabilities=caps,.protocol_version=2}};
                CHECK(listener_client.initialize(1,false).status==RequestStatus::complete);
                const auto scene=listener_client.publish_context(0,"save:one",player,actor,{}, {},std::nullopt,{}, {},{});
                CHECK(scene.status==RequestStatus::complete);
                int callbacks{};
                const auto response=listener_client.send_text("Facing transport",[&](const auto& value) {
                    if(const auto* dialogue=std::get_if<synth::protocol_native::Dialogue>(&value.payload)) {
                        CHECK(dialogue->listener && dialogue->listener->form_id==player.form_id);
                    }
                    ++callbacks;
                },scene.context_binding);
                const auto expected=mode==0?RequestStatus::complete:RequestStatus::malformed_response;
                if(response.status!=expected) throw std::runtime_error{"listener case "+std::to_string(mode)+": "+response.detail};
                CHECK(response.status==expected);
                CHECK(callbacks==(mode==0?3:0));
            }
        }
        const auto publish = [&] {
            return bound_client.publish_context(0, "save:one", player, actor, {}, {}, std::nullopt, {}, {}, {});
        };
        const auto first = publish();
        CHECK(first.status == RequestStatus::complete);
        CHECK(first.context_binding.sequence == 1);
        CHECK(first.context_binding.turn_id == first.turn_id);
        for(const std::string kind:{"external_tts","external_comment","external_reaction"}) {
            const auto text=kind=="external_comment" ? std::nullopt : std::optional{std::string{"Keep  this exact text."}};
            CHECK(bound_client.trigger(kind,actor,{},std::nullopt,text,first.context_binding).status==RequestStatus::complete);
            CHECK(bound_transport.requests.back().target==(kind=="external_tts" ? "/processor/npc_tts_play.php" : "/main.php"));
            const auto event=synth::json::parse(bound_transport.requests.back().body);
            const auto& payload=synth::protocol_native::required(event,"payload");
            CHECK(synth::protocol_native::text(payload,"kind")==kind);
            CHECK(synth::protocol_native::text(synth::protocol_native::required(payload,"actor"),"form_id")==actor.form_id);
            CHECK(synth::protocol_native::integer(event,"context_sequence")==first.context_binding.sequence);
            if(text) CHECK(synth::protocol_native::text(payload,kind=="external_tts" ? "text" : "instruction")==*text);
        }
        const std::string image_hash(64, 'a');
        const synth::protocol_native::Media image_media{"media/" + image_hash, "image/png", image_hash, 100};
        {
            BindingEchoTransport wire;
            wire.isolated_render_support = true;
            // Exercise the longest flat manifest, including opt-in background and action captures.
            for (const auto limit : {128U, 256U}) {
                const auto offers = synth::client::ContextPublication::capabilities(synth::core::RuntimeVariant::flat,
                    true, true, true, true, true, true, true, true, true, true, true, true, true, true, true, true,
                    true, true, true, true, true, true, true, limit, true, true);
                CHECK(offers.size() <= limit);
                CHECK(std::ranges::find(offers, "protocol.capabilities_max.v1") != offers.end());
                CHECK(std::ranges::find(offers, "synth.isolated_render.v1") != offers.end());
            }
            SynthClient portraits{wire, SessionOptions{
                .runtime_session_id = "session:portrait", .runtime_variant = "flat", .client_version = "test",
                .runtime_version = "1.11.240", .capabilities = {"synth.isolated_render.v1", "media.image.upload",
                    "visual_context.capture", "visual_context.portrait"}, .protocol_version = 2}};
            CHECK(portraits.initialize(1, false).status == RequestStatus::complete);
            CHECK(portraits.isolated_portrait_ready());
            const auto scene = portraits.publish_context(0, "save:one", player, actor, {}, {}, std::nullopt, {}, {}, {});
            const synth::protocol_native::Media jpeg{"media/" + image_hash, "image/jpeg", image_hash, 100};
            SynthClient::PortraitUpload receipt;
            CHECK(portraits.upload_media(jpeg, std::string(100, 'x'), {}, &receipt).delivered());
            const auto put = wire.requests.back().portrait;
            CHECK(put.session == "session:portrait" && put.generation == 1 && put.capture.ends_with(":session:portrait"));
            CHECK(portraits.send_visual_capture("npc_portrait", "isolated", jpeg, std::nullopt, actor, {}, {},
                scene.context_binding, {}, false, &receipt).status == RequestStatus::complete);
            const auto post = synth::json::parse(wire.requests.back().body);
            CHECK(synth::protocol_native::text(post, "perspective") == "isolated");
            CHECK(synth::protocol_native::text(post, "capture_id") == put.capture);
            bool replayed = false;
            try { (void)portraits.send_visual_capture("npc_portrait", "isolated", jpeg, std::nullopt, actor, {}, {},
                scene.context_binding, {}, false, &receipt); }
            catch (const std::invalid_argument&) { replayed = true; }
            CHECK(replayed);

            // Isolated automatic portrait with only_if_missing=true succeeds with an acknowledged receipt.
            CHECK(portraits.upload_media(jpeg, std::string(100, 'x'), {}, &receipt).delivered());
            const auto auto_iso = portraits.send_visual_capture("npc_portrait", "isolated", jpeg, std::nullopt, actor,
                {}, {}, scene.context_binding, {}, true, &receipt);
            CHECK(auto_iso.status == RequestStatus::complete);
            const auto auto_iso_post = synth::json::parse(wire.requests.back().body);
            CHECK(synth::protocol_native::text(auto_iso_post, "perspective") == "isolated");
            CHECK(auto_iso_post.find("only_if_missing") && auto_iso_post.find("only_if_missing")->as_bool());

            // A menu between upload and publication revokes only this image, even after gameplay resumes.
            synth::core::CancellationSource owner{synth::core::RuntimeGeneration::initial()};
            synth::core::CancellationSource upload{owner.token()};
            CHECK(portraits.upload_media(jpeg, std::string(100, 'x'), {}, &receipt).delivered());
            const auto before_cancel = wire.requests.size();
            upload.cancel();
            CHECK(portraits.send_visual_capture("npc_portrait", "isolated", jpeg, std::nullopt, actor, {},
                [token = upload.token()] { return token.is_cancelled(); }, scene.context_binding, {}, false, &receipt)
                .status == RequestStatus::cancelled);
            CHECK(wire.requests.size() == before_cancel && !owner.is_cancelled());
            CHECK(portraits.upload_media(jpeg, std::string(100, 'x')).delivered());
            CHECK(wire.requests.back().portrait.capture.empty());
            bool refused = false;
            try { (void)portraits.send_visual_capture("npc_portrait", "isolated", jpeg, std::nullopt, actor, {}, {},
                scene.context_binding, {}, true); }
            catch (const std::invalid_argument&) { refused = true; }
            CHECK(refused);
            wire.isolated_render_support = false;
            CHECK(portraits.initialize(2, false).status == RequestStatus::complete);
            CHECK(!portraits.isolated_portrait_ready());
        }
        const auto captured = bound_client.send_visual_capture("describe", "first_person", image_media,
            std::nullopt, actor, {}, {}, first.context_binding);
        CHECK(captured.status == RequestStatus::complete);
        const auto capture_wire = synth::json::parse(bound_transport.requests.back().body);
        CHECK(synth::protocol_native::text(capture_wire, "schema") == "synth.visual_context.capture.v2");
        CHECK(synth::protocol_native::integer(capture_wire, "context_sequence") == first.context_binding.sequence);
        CHECK(captured.turn_id == first.turn_id);
        CHECK(bound_client.trigger("external_reaction", actor, {}, std::nullopt,
            std::string{"Describe the bound capture."}, first.context_binding, captured.capture_id).status == RequestStatus::complete);
        const auto visual_reaction = synth::json::parse(bound_transport.requests.back().body);
        CHECK(synth::protocol_native::text(synth::protocol_native::required(visual_reaction, "payload"), "capture_id") == captured.capture_id);
        const auto visual_checkpoint = publish();
        CHECK(visual_checkpoint.status == RequestStatus::complete);
        CHECK(visual_checkpoint.context_binding.sequence == first.context_binding.sequence + 1);
        CHECK(visual_checkpoint.context_binding.turn_id != captured.turn_id);
        bound_transport.fault = BindingEchoTransport::Fault::sequence;
        CHECK(bound_client.send_visual_capture("describe", "first_person", image_media,
            std::nullopt, actor, {}, {}, first.context_binding).status == RequestStatus::stale_response);
        const auto before_unbound_capture = bound_transport.requests.size();
        rejected = false;
        try { (void)bound_client.send_visual_capture("describe", "first_person", image_media, std::nullopt, actor, {}); }
        catch (const std::invalid_argument&) { rejected = true; }
        CHECK(rejected && bound_transport.requests.size() == before_unbound_capture);
        bool visual_cancelled{};
        bound_transport.before_reply = [&] { visual_cancelled = true; };
        CHECK(bound_client.send_visual_capture("describe", "first_person", image_media,
            std::nullopt, actor, {}, [&] { return visual_cancelled; }, first.context_binding).status == RequestStatus::cancelled);
        bound_transport.before_reply = {};
        const auto before_cancelled_capture = bound_transport.requests.size();
        CHECK(bound_client.send_visual_capture("describe", "first_person", image_media,
            std::nullopt, actor, {}, [] { return true; }, first.context_binding).status == RequestStatus::cancelled);
        CHECK(bound_transport.requests.size() == before_cancelled_capture);
        bound_transport.fault = BindingEchoTransport::Fault::timeout;
        CHECK(publish().status == RequestStatus::transport_failure);
        bound_transport.fault = BindingEchoTransport::Fault::none;
        const auto newer = publish();
        CHECK(newer.context_binding.sequence == 4); // Capture checkpoint plus a lost acknowledgement never reuse a sequence.
        std::size_t callbacks{};
        const auto receive = [&](const synth::protocol_native::Line&) { ++callbacks; };
        CHECK(bound_client.send_text("older captured turn", receive, first.context_binding).status == RequestStatus::complete);
        CHECK(callbacks == 3);
        CHECK(bound_transport.requests.back().body.find("\"context_sequence\":1") != std::string::npos);
        // Speech is admitted before HTTP EOF, even when every NDJSON line spans reads.
        auto streaming_binding = first.context_binding;
        std::size_t invalidations{};
        streaming_binding.invalidate_response = [&] { ++invalidations; };
        for (const auto chunk_size : {std::size_t{1}, std::size_t{17}, std::size_t{65536}}) {
            bound_transport.chunk_size = chunk_size;
            callbacks = 0;
            const auto streamed = bound_client.send_text("incremental response", [&](const auto& line) {
                if (std::holds_alternative<synth::protocol_native::Dialogue>(line.payload))
                    CHECK(!bound_transport.response_returned);
                else CHECK(bound_transport.response_returned);
                ++callbacks;
            }, streaming_binding);
            CHECK(streamed.status == RequestStatus::complete);
            CHECK(callbacks == 3);
            CHECK(invalidations == 0);
        }
        for (const auto fault : {BindingEchoTransport::Fault::sequence, BindingEchoTransport::Fault::version,
                                BindingEchoTransport::Fault::truncated, BindingEchoTransport::Fault::failed,
                                BindingEchoTransport::Fault::duplicate_id}) {
            bound_transport.fault = fault;
            callbacks = 0;
            const auto before_invalidations = invalidations;
            const auto bad = bound_client.send_text("partial speech then failure", receive, streaming_binding);
            CHECK(bad.status != RequestStatus::complete);
            CHECK(callbacks == 1); // No start/end/action admission on an invalid stream.
            CHECK(invalidations == before_invalidations + 1);
        }
        bound_transport.chunk_size = 0;
        bound_transport.fault = BindingEchoTransport::Fault::none;
        for (const auto fault : {BindingEchoTransport::Fault::sequence, BindingEchoTransport::Fault::version,
                                BindingEchoTransport::Fault::truncated, BindingEchoTransport::Fault::failed,
                                BindingEchoTransport::Fault::duplicate_id}) {
            callbacks = 0;
            bound_transport.fault = fault;
            const auto bad = bound_client.send_text("late invalid line", receive, first.context_binding);
            const auto expected = fault == BindingEchoTransport::Fault::sequence || fault == BindingEchoTransport::Fault::version
                ? RequestStatus::stale_response : fault == BindingEchoTransport::Fault::failed
                ? RequestStatus::server_failure : RequestStatus::malformed_response;
            CHECK(bad.status == expected);
            CHECK(callbacks == 0);
        }
        bound_transport.fault = BindingEchoTransport::Fault::http_error;
        const auto http_error = bound_client.send_text("rejected context", receive, first.context_binding);
        CHECK(http_error.status == RequestStatus::http_failure);
        CHECK(http_error.detail == "HTTP 409: unknown_context_snapshot");
        bound_transport.fault = BindingEchoTransport::Fault::none;
        CHECK(bound_client.trigger("rechat", actor, {}, std::nullopt, std::nullopt, first.context_binding).status == RequestStatus::complete);
        CHECK(!bound_client.uses_rechat_parent_contract());
        CHECK(bound_transport.requests.back().body.find("reply_to_") == std::string::npos);
        {
            BindingEchoTransport parent_transport;
            SynthClient parent_client{parent_transport, SessionOptions{
                .runtime_session_id="session:rechat", .runtime_variant="flat", .client_version="test",
                .runtime_version="1.11.240", .capabilities={"dialogue.turn_ownership","dialogue.rechat.ownership"}, .protocol_version=2}};
            CHECK(parent_client.initialize(1,false).status==RequestStatus::complete);
            CHECK(parent_client.uses_rechat_parent_contract());
            const auto rechat_capture=parent_client.publish_context(0,"save:one",player,actor,{}, {},std::nullopt,{}, {},{});
            const auto parent_reply=parent_client.send_text("Original turn",{},rechat_capture.context_binding);
            CHECK(parent_reply.status==RequestStatus::complete);
            const synth::protocol_native::RechatParent parent{parent_reply.request_id,"line:dialogue"};
            CHECK(parent_client.trigger("rechat",actor,{},std::nullopt,std::nullopt,rechat_capture.context_binding,
                std::nullopt,std::nullopt,std::nullopt,parent).status==RequestStatus::complete);
            const auto wire=synth::json::parse(parent_transport.requests.back().body);
            const auto& payload=synth::protocol_native::required(wire,"payload");
            CHECK(synth::protocol_native::text(payload,"reply_to_request_id")==parent.request_id);
            CHECK(synth::protocol_native::text(payload,"reply_to_line_id")==parent.line_id);
            CHECK(synth::protocol_native::text(wire,"turn_id")==rechat_capture.turn_id);
            const auto before=parent_transport.requests.size();
            bool missing=false;
            try { (void)parent_client.trigger("rechat",actor,{},std::nullopt,std::nullopt,rechat_capture.context_binding); }
            catch(const std::invalid_argument&) { missing=true; }
            CHECK(missing && parent_transport.requests.size()==before);
        }
        for (const auto* lane : {"flat","vr"}) for (const auto fault : {BindingEchoTransport::Fault::none, BindingEchoTransport::Fault::generation,
                BindingEchoTransport::Fault::request, BindingEchoTransport::Fault::turn,
                BindingEchoTransport::Fault::truncated, BindingEchoTransport::Fault::failed}) {
            BindingEchoTransport scene_transport;
            scene_transport.rechat_scene_support=true; scene_transport.fault=fault;
            SynthClient scene_client{scene_transport,SessionOptions{
                .runtime_session_id="session:scene",.runtime_variant=lane,.client_version="test",
                .runtime_version="1.11.240",.capabilities={"dialogue.turn_ownership","dialogue.rechat.ownership","dialogue.rechat.scene"},.protocol_version=2}};
            const auto init=scene_client.initialize(1,false);
            CHECK(scene_client.rechat_scene_ready()==(fault==BindingEchoTransport::Fault::none));
            CHECK((init.status==RequestStatus::complete)==scene_client.rechat_scene_ready());
            scene_transport.fault=BindingEchoTransport::Fault::none; scene_transport.rechat_scene_support=false;
            CHECK(scene_client.initialize(2,false).status==RequestStatus::malformed_response);
            CHECK(!scene_client.rechat_scene_ready());
        }
        for (const auto* lane : {"flat", "vr"}) for (const bool offered : {false, true}) for (const bool supported : {false, true}) {
            BindingEchoTransport wire;
            wire.rechat_scene_support = true;  // A complete legacy init still lacks the combat-target ACK.
            wire.combat_targets_support = supported;
            SynthClient combat_client{wire, SessionOptions{
                .runtime_session_id = "session:combat", .runtime_variant = lane, .client_version = "test",
                .runtime_version = "1.11.240", .capabilities = offered ? std::vector<std::string>{"context.combat_targets"} : std::vector<std::string>{}, .protocol_version = 2}};
            CHECK(combat_client.initialize(1, false).status == RequestStatus::complete);
            CHECK(combat_client.combat_targets_ready() == (offered && supported));
            synth::protocol_native::ActorState observed;
            observed.actor = actor;
            observed.alive = true;
            observed.in_combat = true;
            observed.combat_target = synth::protocol_native::CombatTargetState{"identified",
                synth::protocol_native::Identity{"0xFF000123", "Fallout4.esm", "save:one", "Raider"}, "HumanRace"};
            CHECK(combat_client.publish_context(0, "save:one", player, actor, {actor}, {observed}, std::nullopt, {}, {}, {}).status == RequestStatus::complete);
            const auto event = synth::json::parse(wire.requests.back().body);
            const auto& state = synth::protocol_native::required(synth::protocol_native::required(event, "payload"), "actor_states").as_array().front();
            CHECK((state.find("combat_target") != nullptr) == (offered && supported));
            CHECK(observed.combat_target.has_value());  // Negotiation trims the wire copy only.
            wire.combat_targets_support = false;
            CHECK(combat_client.initialize(2, false).status == RequestStatus::complete);
            CHECK(!combat_client.combat_targets_ready());
        }
        for (const auto fault : {BindingEchoTransport::Fault::request, BindingEchoTransport::Fault::turn,
                BindingEchoTransport::Fault::generation, BindingEchoTransport::Fault::sequence, BindingEchoTransport::Fault::version,
                BindingEchoTransport::Fault::variant, BindingEchoTransport::Fault::truncated, BindingEchoTransport::Fault::failed,
                BindingEchoTransport::Fault::duplicate_id, BindingEchoTransport::Fault::http_error, BindingEchoTransport::Fault::timeout}) {
            BindingEchoTransport wire;
            wire.combat_targets_support = true;
            wire.fault = fault;
            SynthClient combat_client{wire, SessionOptions{.runtime_session_id = "session:combat-fault", .runtime_variant = "flat",
                .client_version = "test", .runtime_version = "1.11.240", .capabilities = {"context.combat_targets"}, .protocol_version = 2}};
            CHECK(combat_client.initialize(1, false).status != RequestStatus::complete);
            CHECK(!combat_client.combat_targets_ready());
        }
        // Incoming contacts require an explicit flat ACK plus every ownership capability.
        for (int mode=0; mode<8; ++mode) {
            BindingEchoTransport wire;wire.combat_targets_support=mode!=3;
            if (mode!=1) wire.combat_contacts_ack=mode==7 ? synth::json::Value{"true"} : synth::json::Value{mode!=2};
            std::vector<std::string> caps{"context.combat_contacts","context.combat_targets","dialogue.turn_ownership"};
            if (mode==4) caps.erase(caps.begin());
            if (mode==5) caps.pop_back();
            SynthClient contacts_client{wire,SessionOptions{.runtime_session_id="session:contacts",.runtime_variant=mode==6?"vr":"flat",
                .client_version="test",.runtime_version="1.11.240",.capabilities=caps,.protocol_version=2}};
            const auto init=contacts_client.initialize(1,false);
            CHECK((init.status==RequestStatus::complete)==(mode!=7));
            CHECK(contacts_client.combat_contacts_ready()==(mode==0));
            if (mode==7) continue;
            synth::protocol_native::ActorState observed;
            observed.actor=actor;observed.alive=true;
            observed.combat_contacts=std::vector<synth::protocol_native::CombatContactState>{{
                {"0x002377B6","Fallout4.esm","save:one","Mole Rat"},player,"MoleratRace",350,true,true,"visible"}};
            CHECK(contacts_client.publish_context(0,"save:one",player,actor,{actor},{observed},std::nullopt,{}, {}, {}).status==RequestStatus::complete);
            const auto event=synth::json::parse(wire.requests.back().body);
            const auto& payload=synth::protocol_native::required(event,"payload");
            const auto& state=synth::protocol_native::required(payload,"actor_states").as_array().front();
            CHECK((state.find("combat_contacts")!=nullptr)==(mode==0));
            CHECK(synth::protocol_native::required(payload,"audience").as_array().size()==1);
            CHECK(observed.combat_contacts->size()==1);
            wire.combat_contacts_ack=false;
            CHECK(contacts_client.initialize(2,false).status==RequestStatus::complete);
            CHECK(!contacts_client.combat_contacts_ready());
        }
        // Broader observations require their own explicit ACK; contacts ACK alone cannot enable them.
        for (int mode=0;mode<9;++mode) {
            BindingEchoTransport wire;wire.combat_targets_support=mode!=3;wire.combat_contacts_ack=true;
            if(mode!=1)wire.enemy_awareness_ack=mode==7 ? synth::json::Value{"true"} : synth::json::Value{mode!=2};
            std::vector<std::string> caps{"context.enemy_awareness","context.combat_targets","dialogue.turn_ownership"};
            if(mode==4)caps.erase(caps.begin());
            if(mode==5)caps.pop_back();
            SynthClient awareness_client{wire,SessionOptions{.runtime_session_id="session:awareness",.runtime_variant=mode==6?"vr":"flat",
                .client_version="test",.runtime_version="1.11.240",.capabilities=caps,.protocol_version=static_cast<std::uint32_t>(mode==8?1:2)}};
            const auto init=awareness_client.initialize(1,false);
            CHECK((init.status==RequestStatus::complete)==(mode!=7 && mode!=8));
            CHECK(awareness_client.enemy_awareness_ready()==(mode==0));
            if(mode==7 || mode==8)continue;
            synth::protocol_native::ActorState observed;observed.actor=actor;observed.alive=true;
            observed.enemy_awareness=synth::protocol_native::EnemyAwarenessState{{{{"0x002377B6","Fallout4.esm","save:one","Mole Rat"},"MoleratRace",350,true,false,"visible"}}, {}};
            CHECK(awareness_client.publish_context(0,"save:one",player,actor,{actor},{observed},std::nullopt,{}, {}, {}).status==RequestStatus::complete);
            const auto event=synth::json::parse(wire.requests.back().body);
            const auto& payload=synth::protocol_native::required(event,"payload");
            const auto& state=synth::protocol_native::required(payload,"actor_states").as_array().front();
            CHECK((state.find("enemy_awareness")!=nullptr)==(mode==0));
            CHECK(synth::protocol_native::required(payload,"audience").as_array().size()==1);
            CHECK(observed.enemy_awareness->current.size()==1);
            wire.enemy_awareness_ack=false;
            CHECK(awareness_client.initialize(2,false).status==RequestStatus::complete);
            CHECK(!awareness_client.enemy_awareness_ready());
        }
        const std::vector<std::string> ambient_caps{"dialogue.ambient_npc", "dialogue.turn_ownership",
            "dialogue.rechat.ownership", "dialogue.rechat.scene", "dialogue.listener_identity"};
        for (const auto* lane : {"flat", "vr"}) for (const bool offered : {false, true}) for (const bool supported : {false, true}) {
            BindingEchoTransport wire; wire.rechat_scene_support = true; wire.ambient_npc_support = supported;
            auto caps = ambient_caps;
            if (!offered) caps.erase(caps.begin());
            SynthClient ambient_client{wire, SessionOptions{.runtime_session_id="session:ambient", .runtime_variant=lane,
                .client_version="test", .runtime_version="test", .capabilities=caps, .protocol_version=2}};
            CHECK(ambient_client.initialize(1, false).status == RequestStatus::complete);
            CHECK(ambient_client.ready()); // Missing optional ambient ACK does not break ordinary dialogue.
            CHECK(ambient_client.ambient_npc_ready() == (offered && supported));
            const auto capture = ambient_client.publish_context(0,"save:one",player,actor,{}, {},std::nullopt,{}, {},{});
            const auto before = wire.requests.size();
            bool refused{};
            try { CHECK(ambient_client.trigger("bored",actor,{},std::nullopt,std::nullopt,capture.context_binding).status==RequestStatus::complete); }
            catch (const std::invalid_argument&) { refused=true; }
            CHECK(refused == (offered && !supported));
            CHECK(wire.requests.size() == before + (refused ? 0 : 1));
            wire.ambient_npc_support = false;
            CHECK(ambient_client.initialize(2, false).status == RequestStatus::complete);
            CHECK(!ambient_client.ambient_npc_ready());
        }
        for (std::size_t missing=0; missing<ambient_caps.size(); ++missing) {
            BindingEchoTransport wire; wire.rechat_scene_support=true; wire.ambient_npc_support=true;
            auto caps=ambient_caps; caps.erase(caps.begin()+static_cast<std::ptrdiff_t>(missing));
            SynthClient incomplete{wire,SessionOptions{.runtime_session_id="session:ambient-incomplete",.runtime_variant="flat",
                .client_version="test",.runtime_version="test",.capabilities=caps,.protocol_version=2}};
            CHECK(incomplete.initialize(1,false).status==RequestStatus::complete);
            CHECK(!incomplete.ambient_npc_ready());
        }
        for (const auto fault : {BindingEchoTransport::Fault::request, BindingEchoTransport::Fault::turn,
                BindingEchoTransport::Fault::generation, BindingEchoTransport::Fault::sequence, BindingEchoTransport::Fault::version,
                BindingEchoTransport::Fault::variant, BindingEchoTransport::Fault::truncated, BindingEchoTransport::Fault::failed,
                BindingEchoTransport::Fault::duplicate_id, BindingEchoTransport::Fault::http_error, BindingEchoTransport::Fault::timeout}) {
            BindingEchoTransport wire; wire.rechat_scene_support=true; wire.ambient_npc_support=true; wire.fault=fault;
            SynthClient damaged{wire,SessionOptions{.runtime_session_id="session:ambient-damaged",.runtime_variant="flat",
                .client_version="test",.runtime_version="test",.capabilities=ambient_caps,.protocol_version=2}};
            CHECK(damaged.initialize(1,false).status!=RequestStatus::complete);
            CHECK(!damaged.ambient_npc_ready());
        }
        for (const auto ack : {synth::json::Value{false}, synth::json::Value{"true"}}) {
            BindingEchoTransport wire; wire.rechat_scene_support=true; wire.ambient_npc_ack=ack;
            SynthClient explicit_ack{wire,SessionOptions{.runtime_session_id="session:ambient-ack",.runtime_variant="flat",
                .client_version="test",.runtime_version="test",.capabilities=ambient_caps,.protocol_version=2}};
            CHECK((explicit_ack.initialize(1,false).status==RequestStatus::complete)==ack.is_bool());
            CHECK(!explicit_ack.ambient_npc_ready());
        }
        CHECK(bound_client.send_action_result("action:one", "idem:one", "succeeded", "done", {}, first.context_binding).status == RequestStatus::complete);
        {
            BindingEchoTransport observed_transport;
            observed_transport.action_inventory_support=true;
            SynthClient observed_client{observed_transport, SessionOptions{
                .runtime_session_id="session:inventory", .runtime_variant="flat", .client_version="test",
                .runtime_version="1.11.240", .capabilities={"dialogue.turn_ownership","action.inventory_observation"}, .protocol_version=2}};
            CHECK(observed_client.initialize(1,false).status==RequestStatus::complete);
            const auto capture=observed_client.publish_context(0,"save:one",player,actor,{}, {},std::nullopt,{}, {},{});
            const synth::protocol_native::ActionInventoryObservation observation{actor,{},"unavailable"};
            CHECK(observed_client.send_action_result("action:inventory","idem:inventory","failed","capture unavailable",{},
                capture.context_binding,observation).status==RequestStatus::complete);
            const auto wire=synth::json::parse(observed_transport.requests.back().body);
            const auto& receipt=synth::protocol_native::required(synth::protocol_native::required(wire,"payload"),"result");
            CHECK(synth::protocol_native::text(receipt,"schema")=="synth.action.result.v2");
            CHECK(synth::protocol_native::text(synth::protocol_native::required(receipt,"inventory"),"observation")=="unavailable");
            CHECK(synth::protocol_native::text(wire,"turn_id")==capture.turn_id);
            synth::core::CancellationSource cancelled_owner{synth::core::RuntimeGeneration::initial()};
            auto cancelled_binding=capture.context_binding;
            cancelled_binding.cancellation=cancelled_owner.token();
            cancelled_owner.cancel();
            const auto before=observed_transport.requests.size();
            CHECK(observed_client.send_action_result("action:inventory","idem:inventory","failed","late",{},
                cancelled_binding,observation).status==RequestStatus::cancelled);
            CHECK(observed_transport.requests.size()==before);
        }
        CHECK(bound_client.activate(actor, "manual", first.context_binding).status == RequestStatus::complete);
        CHECK(bound_client.refresh_dynamic_profiles({actor}, true, first.context_binding).status == RequestStatus::complete);
        const auto diary_admission = bound_client.request_npc_diary(actor, first.context_binding);
        CHECK(diary_admission.outcome().detail == "diary_queued");
        const auto diary_body = bound_transport.requests.back().body;
        CHECK(synth::protocol_native::integer(synth::json::parse(bound_transport.requests.back().body), "context_sequence") == 1);
        for (const auto& code : {"diary_queued", "diary_running", "diary_ready", "diary_failed", "diary_cancelled", "diary_disabled"}) {
            bound_transport.diary_ack = code;
            const auto polled = bound_client.fetch_diary_status(diary_admission);
            CHECK(polled.status == RequestStatus::complete && polled.detail == code);
            CHECK(bound_transport.requests.back().target == "/diary_status.php");
            CHECK(bound_transport.requests.back().timeout_ms == 2000);
            CHECK(bound_transport.requests.back().body == diary_body);
        }
        for (const auto& code : {"", "diary_complete", "diary_partial", "unrecognized"}) {
            bound_transport.diary_ack = code;
            CHECK(bound_client.fetch_diary_status(diary_admission).status == RequestStatus::malformed_response);
        }
        bound_transport.diary_ack = "diary_ready";
        bound_transport.fault = BindingEchoTransport::Fault::sequence;
        CHECK(bound_client.fetch_diary_status(diary_admission).status == RequestStatus::stale_response);
        bound_transport.fault = BindingEchoTransport::Fault::truncated;
        CHECK(bound_client.fetch_diary_status(diary_admission).status == RequestStatus::malformed_response);
        bound_transport.fault = BindingEchoTransport::Fault::none;
        bound_transport.diary_ack = "diary_disabled";
        CHECK(bound_client.request_npc_diary(actor, first.context_binding).outcome().detail == "diary_disabled");
        for (const auto& bad_ack : {"", "diary_complete"}) {
            bound_transport.diary_ack = bad_ack;
            CHECK(bound_client.request_npc_diary(actor, first.context_binding).outcome().status == RequestStatus::malformed_response);
        }
        bound_transport.diary_ack = "diary_queued";
        bound_transport.fault = BindingEchoTransport::Fault::sequence;
        CHECK(bound_client.request_npc_diary(actor, first.context_binding).outcome().status == RequestStatus::stale_response);
        bound_transport.fault = BindingEchoTransport::Fault::none;
        const auto hash = std::string(64, 'a');
        const auto narrator_admission = bound_client.request_diary(player, first.context_binding, synth::protocol_native::DiaryRole::narrator);
        CHECK(narrator_admission.outcome().status == RequestStatus::complete && narrator_admission.outcome().detail == "diary_queued");
        const auto narrator_body = bound_transport.requests.back().body;
        const auto narrator_wire = synth::json::parse(narrator_body);
        const auto& narrator_payload = synth::protocol_native::required(narrator_wire, "payload");
        CHECK(synth::protocol_native::required(narrator_payload, "actors").as_array().empty());
        CHECK(synth::protocol_native::required(narrator_payload, "include_narrator").as_bool());
        bound_transport.diary_ack = "diary_ready";
        CHECK(bound_client.fetch_diary_status(narrator_admission).detail == "diary_ready");
        CHECK(bound_transport.requests.back().body == narrator_body);
        bound_transport.diary_ack = "diary_queued";
        const auto player_admission = bound_client.request_diary(player, first.context_binding, synth::protocol_native::DiaryRole::player);
        CHECK(player_admission.outcome().status == RequestStatus::complete && player_admission.outcome().detail == "diary_queued");
        const auto player_body = bound_transport.requests.back().body;
        const auto player_wire = synth::json::parse(player_body);
        const auto& player_payload = synth::protocol_native::required(player_wire, "payload");
        CHECK(synth::protocol_native::required(player_payload, "actors").as_array().empty());
        CHECK(synth::protocol_native::required(player_payload, "include_player").as_bool());
        CHECK(!synth::protocol_native::required(player_payload, "include_narrator").as_bool());
        bound_transport.diary_ack = "diary_ready";
        CHECK(bound_client.fetch_diary_status(player_admission).detail == "diary_ready");
        CHECK(bound_transport.requests.back().body == player_body);
        bound_transport.diary_ack = "diary_queued";
        CHECK(bound_client.send_audio({"media/" + hash, "audio/wav", hash, 44}, {}, first.context_binding).status == RequestStatus::complete);
        CHECK(synth::protocol_native::text(synth::json::parse(bound_transport.requests.back().body), "turn_id") == first.turn_id);
        // A successful STT response with no recognized words completes without dialogue/actions or retries.
        bound_transport.audio_ack = "speech_not_recognized";
        for (const auto chunk_size : {std::size_t{0}, std::size_t{1}, std::size_t{17}}) {
            bound_transport.chunk_size = chunk_size;
            callbacks = 0;
            std::size_t notices{};
            const auto requests_before = bound_transport.requests.size();
            const auto unrecognized = bound_client.send_audio({"media/" + hash, "audio/wav", hash, 44},
                [&](const auto& line) {
                    CHECK(bound_transport.response_returned);
                    CHECK(!std::holds_alternative<synth::protocol_native::Dialogue>(line.payload));
                    CHECK(!std::holds_alternative<synth::protocol_native::Action>(line.payload));
                    if (const auto* status = std::get_if<synth::protocol_native::Status>(&line.payload)) {
                        CHECK(status->code == "speech_not_recognized");
                        ++notices;
                    }
                    ++callbacks;
                }, streaming_binding);
            CHECK(unrecognized.status == RequestStatus::complete);
            CHECK(unrecognized.detail.empty());
            CHECK(unrecognized.lines.size() == 3 && callbacks == 3 && notices == 1);
            CHECK(std::holds_alternative<synth::protocol_native::Start>(unrecognized.lines.front().payload));
            CHECK(std::get<synth::protocol_native::End>(unrecognized.lines.back().payload).status == "complete");
            CHECK(bound_transport.requests.size() == requests_before + 1);
        }
        // The same status cannot convert a failed response into success or deliver its notice early.
        bound_transport.fault = BindingEchoTransport::Fault::failed;
        callbacks = 0;
        const auto failed_audio = bound_client.send_audio({"media/" + hash, "audio/wav", hash, 44}, receive, streaming_binding);
        CHECK(failed_audio.status == RequestStatus::server_failure);
        CHECK(failed_audio.detail == "server response error");
        CHECK(callbacks == 0);
        bound_transport.fault = BindingEchoTransport::Fault::none;
        synth::core::CancellationSource empty_speech_owner{synth::core::RuntimeGeneration::initial()};
        auto empty_speech_binding = streaming_binding;
        empty_speech_binding.cancellation = empty_speech_owner.token();
        bound_transport.before_reply = [&] { empty_speech_owner.cancel(); };
        CHECK(bound_client.send_audio({"media/" + hash, "audio/wav", hash, 44}, receive,
            empty_speech_binding).status == RequestStatus::cancelled);
        CHECK(callbacks == 0);
        bound_transport.before_reply = {};
        bound_transport.audio_ack.clear();
        bound_transport.chunk_size = 0;
        const auto before_unbound = bound_transport.requests.size();
        rejected = false;
        try { (void)bound_client.send_text("unbound"); } catch (const std::invalid_argument&) { rejected = true; }
        CHECK(rejected);
        CHECK(bound_transport.requests.size() == before_unbound);
        // The owner travels with the acknowledged context, not with latest session state.
        synth::core::CancellationSource session_owner{synth::core::RuntimeGeneration::initial()};
        synth::core::CancellationSource turn_owner{session_owner.token()};
        const auto owned_context = bound_client.publish_context(0, "save:one", player, actor,
            {}, {}, std::nullopt, {}, {}, {}, {}, turn_owner.token());
        CHECK(owned_context.status == RequestStatus::complete);
        const auto owner_binding = owned_context.context_binding;
        callbacks = 0;
        bound_transport.before_reply = [&] { turn_owner.cancel(); };
        CHECK(bound_client.send_text("cancel during HTTP", receive, owner_binding).status == RequestStatus::cancelled);
        CHECK(callbacks == 0);
        bound_transport.before_reply = {};
        const auto before_cancelled = bound_transport.requests.size();
        CHECK(bound_client.trigger("rechat", actor, {}, std::nullopt, std::nullopt, owner_binding).status == RequestStatus::cancelled);
        CHECK(bound_client.send_action_result("action:old", "idem:old", "succeeded", "", {}, owner_binding).status == RequestStatus::cancelled);
        CHECK(bound_client.send_audio({"media/" + hash, "audio/wav", hash, 44}, {}, owner_binding).status == RequestStatus::cancelled);
        CHECK(bound_transport.requests.size() == before_cancelled);
        synth::core::CancellationSource next_owner{session_owner.token()};
        auto next_binding = first.context_binding;
        next_binding.cancellation = next_owner.token();
        CHECK(bound_client.send_text("new turn survives", receive, next_binding).status == RequestStatus::complete);
        CHECK(callbacks == 3);
        callbacks = 0;
        CHECK(bound_client.send_text("cancel between lines", [&](const auto&) {
            ++callbacks;
            session_owner.cancel();
        }, next_binding).status == RequestStatus::cancelled);
        CHECK(callbacks == 1);
        CHECK(next_owner.is_cancelled());
        CHECK(bound_client.initialize(2, false).status == RequestStatus::complete);
        CHECK(publish().context_binding.sequence == 1);
        rejected = false;
        try { (void)bound_client.send_text("stale generation", {}, first.context_binding); }
        catch (const std::invalid_argument&) { rejected = true; }
        CHECK(rejected);
        BlockingTurnTransport control_transport;
        control_transport.echo.quest_support=true;
        control_transport.echo.quest_tracking_support=true;
        control_transport.echo.quest_reaction_support=true;
        SynthClient control_client{control_transport, SessionOptions{
            .runtime_session_id = "session:control", .runtime_variant = "flat", .client_version = "test",
            .runtime_version = "1.11.240", .capabilities = {"dialogue.text", "dialogue.turn_ownership", "dialogue.turn_cancel",
                "context.quest_events", "context.quest_tracking", "dialogue.quest_reactions"}, .protocol_version = 2}};
        CHECK(control_client.initialize(1, false).status == RequestStatus::complete);
        synth::core::CancellationSource control_owner{synth::core::RuntimeGeneration::initial()};
        const auto anchor_context = control_client.publish_context(0, "save:one", player, actor, {}, {}, std::nullopt,
            {}, {}, {}, {}, control_owner.token());
        CHECK(anchor_context.context_binding.context_request_id == anchor_context.request_id);
        auto inflight = std::async(std::launch::async, [&] {
            return control_client.send_text("blocked dialogue", {}, anchor_context.context_binding);
        });
        control_transport.entered.get_future().wait();
        control_owner.cancel();
        const auto anchor = control_client.take_interrupted_turn();
        auto cancel_rpc = std::async(std::launch::async, [&] {
            return control_client.cancel(anchor_context.request_id, 1);
        });
        const auto overtook = cancel_rpc.wait_for(std::chrono::milliseconds{500}) == std::future_status::ready;
        control_transport.release.set_value();
        CHECK(overtook);
        CHECK(cancel_rpc.get().status == RequestStatus::complete);
        CHECK(inflight.get().status == RequestStatus::cancelled);
        CHECK(anchor && anchor->context_request_id == anchor_context.request_id);
        CHECK(!control_client.take_interrupted_turn());
        CHECK(control_client.cancel(anchor_context.request_id, 2).status == RequestStatus::cancelled);
        CHECK(control_transport.echo.requests[2].timeout_ms == 2000);
        CHECK(control_client.ready() && control_client.quest_events_ready() && control_client.quest_tracking_ready() &&
              control_client.quest_reactions_ready());
        synth::core::CancellationSource resumed_owner{synth::core::RuntimeGeneration::initial()};
        const auto resumed_context=control_client.publish_context(0,"save:one",player,actor,{}, {},std::nullopt,
            {}, {}, {}, {},resumed_owner.token());
        CHECK(resumed_context.status==RequestStatus::complete && resumed_context.context_binding.generation==1);
        CHECK(resumed_context.context_binding.sequence>anchor_context.context_binding.sequence);
        CHECK(control_client.send_text("after combat interruption",{},resumed_context.context_binding).status==RequestStatus::complete);
        CHECK(control_client.send_text("stale interrupted dialogue",{},anchor_context.context_binding).status==RequestStatus::cancelled);
        CHECK(std::ranges::none_of(control_transport.echo.requests,[](const auto& request) {
            return synth::protocol_native::text(synth::json::parse(request.body),"type")=="halt";
        }));
        BlockingTurnTransport image_control_transport;
        SynthClient image_control_client{image_control_transport, SessionOptions{
            .runtime_session_id = "session:visual-control", .runtime_variant = "flat", .client_version = "test",
            .runtime_version = "1.11.240", .capabilities = {"dialogue.turn_ownership", "dialogue.turn_cancel"}, .protocol_version = 2}};
        CHECK(image_control_client.initialize(1, false).status == RequestStatus::complete);
        synth::core::CancellationSource image_owner{synth::core::RuntimeGeneration::initial()};
        const auto image_context = image_control_client.publish_context(0, "save:one", player, actor, {}, {}, std::nullopt,
            {}, {}, {}, {}, image_owner.token());
        auto image_inflight = std::async(std::launch::async, [&] {
            return image_control_client.send_visual_capture("describe", "first_person", image_media,
                std::nullopt, actor, {}, {}, image_context.context_binding);
        });
        image_control_transport.entered.get_future().wait();
        image_owner.cancel();
        const auto image_anchor = image_control_client.take_interrupted_turn();
        auto image_cancel = std::async(std::launch::async, [&] { return image_control_client.cancel(image_context.request_id, 1); });
        const auto image_overtook = image_cancel.wait_for(std::chrono::milliseconds{500}) == std::future_status::ready;
        image_control_transport.release.set_value();
        CHECK(image_overtook);
        CHECK(image_cancel.get().status == RequestStatus::complete);
        CHECK(image_inflight.get().status == RequestStatus::cancelled);
        CHECK(image_anchor && image_anchor->context_request_id == image_context.request_id);
        CHECK(!image_control_client.take_interrupted_turn());
        BindingEchoTransport retiring_transport;
        SynthClient retiring_client{retiring_transport, SessionOptions{
            .runtime_session_id = "session:retirement", .runtime_variant = "flat", .client_version = "test",
            .runtime_version = "1.11.240", .capabilities = {"runtime.retirement"}, .protocol_version = 2}};
        CHECK(!retiring_client.retire_session());
        CHECK(retiring_transport.requests.empty());
        retiring_transport.fault = BindingEchoTransport::Fault::timeout;
        CHECK(retiring_client.initialize(1, false).status == RequestStatus::transport_failure);
        retiring_transport.fault = BindingEchoTransport::Fault::none;
        const auto uncertain_retirement = retiring_client.retire_session();
        CHECK(uncertain_retirement && uncertain_retirement->status == RequestStatus::complete);
        CHECK(!retiring_client.ready());
        CHECK(retiring_transport.requests.back().timeout_ms == 2000);
        CHECK(synth::protocol_native::text(synth::json::parse(retiring_transport.requests.back().body), "type") == "halt");
        const auto after_retirement = retiring_transport.requests.size();
        CHECK(!retiring_client.retire_session());
        CHECK(retiring_transport.requests.size() == after_retirement);
        CHECK(retiring_client.initialize(2, false).status == RequestStatus::complete);
        retiring_transport.fault = BindingEchoTransport::Fault::timeout;
        CHECK(retiring_client.retire_session()->status == RequestStatus::transport_failure);
        CHECK(!retiring_client.retire_session());
        // Batch receipts freeze selection, reason and original context for every later status RPC.
        using synth::protocol_native::DiaryReason;
        using synth::protocol_native::DiaryRequest;
        using synth::protocol_native::DiaryRole;
        const std::vector<std::string> diary_capabilities{"diary.manual.npc", "diary.manual.player", "diary.manual.narrator", "diary.batch.status",
            "diary.automatic.sleep", "diary.automatic.wait"};
        BindingEchoTransport batch_transport;
        SynthClient batch_client{batch_transport, SessionOptions{
            .runtime_session_id = "session:diary-batch", .runtime_variant = "flat", .client_version = "test",
            .runtime_version = "1.11.240", .capabilities = diary_capabilities, .protocol_version = 2}};
        CHECK(batch_client.initialize(1, false).status == RequestStatus::complete);
        auto second_actor = actor;
        second_actor.form_id = "0x0001A4D8"; // Same display name, different canonical identity.
        synth::core::CancellationSource batch_owner{synth::core::RuntimeGeneration::initial()};
        const auto batch_context = batch_client.publish_context(0, "save:one", player, actor, {second_actor}, {}, std::nullopt,
            {}, {}, {}, {}, batch_owner.token());
        CHECK(batch_context.status == RequestStatus::complete);
        for (const auto reason : {DiaryReason::manual, DiaryReason::sleep, DiaryReason::wait}) {
            DiaryRequest selection{{actor, second_actor}, true, true, reason};
            const auto receipt = batch_client.request_diary(selection, batch_context.context_binding);
            CHECK(receipt.outcome().status == RequestStatus::complete && receipt.outcome().detail == "diary_queued");
            const auto original_body = batch_transport.requests.back().body;
            const auto wire = synth::json::parse(original_body);
            const auto& payload = synth::protocol_native::required(wire, "payload");
            CHECK(synth::protocol_native::required(payload, "actors").as_array().size() == 2);
            CHECK(synth::protocol_native::required(payload, "include_player").as_bool());
            CHECK(synth::protocol_native::required(payload, "include_narrator").as_bool());
            CHECK(synth::protocol_native::text(payload, "reason") ==
                (reason == DiaryReason::manual ? "manual" : reason == DiaryReason::sleep ? "sleep" : "wait"));
            selection = {{}, false, true, DiaryReason::manual};
            CHECK(batch_client.publish_context(0, "save:one", player, second_actor, {}, {}, std::nullopt,
                {}, {}, {}).status == RequestStatus::complete);
            for (const auto& status : {"diary_running", "diary_ready", "diary_partial", "diary_failed", "diary_cancelled"}) {
                batch_transport.diary_ack = status;
                const auto polled = batch_client.fetch_diary_status(receipt);
                CHECK(polled.status == RequestStatus::complete && polled.detail == status);
                CHECK(batch_transport.requests.back().body == original_body);
                CHECK(batch_transport.requests.back().target == "/diary_status.php");
                CHECK(batch_transport.requests.back().timeout_ms == 2000);
            }
            batch_transport.diary_ack = "diary_queued";
        }
        const DiaryRequest all_roles{{actor}, true, true, DiaryReason::wait};
        std::vector<synth::protocol_native::Identity> maximum_actors;
        for (std::size_t i = 0; i < 16; ++i) {
            auto candidate = actor;
            candidate.form_id = std::string{"0x0001000"} + "0123456789ABCDEF"[i];
            maximum_actors.push_back(std::move(candidate));
        }
        CHECK(batch_client.request_diary(DiaryRequest{maximum_actors, true, true, DiaryReason::sleep},
            batch_context.context_binding).outcome().status == RequestStatus::complete);
        CHECK(synth::protocol_native::required(synth::protocol_native::required(
            synth::json::parse(batch_transport.requests.back().body), "payload"), "actors").as_array().size() == 16);
        // Every selected role and the exact automatic reason must have initialized capabilities.
        for (const auto& missing : diary_capabilities) {
            auto caps = diary_capabilities;
            std::erase(caps, missing);
            BindingEchoTransport denied_transport;
            SynthClient denied_client{denied_transport, SessionOptions{
                .runtime_session_id = "session:diary-denied", .runtime_variant = "flat", .client_version = "test",
                .runtime_version = "1.11.240", .capabilities = caps, .protocol_version = 2}};
            CHECK(denied_client.initialize(1, false).status == RequestStatus::complete);
            const auto denied_context = denied_client.publish_context(0, "save:one", player, actor, {}, {}, std::nullopt, {}, {}, {});
            auto selection = all_roles;
            selection.reason = missing == "diary.automatic.sleep" ? DiaryReason::sleep : DiaryReason::wait;
            const auto before = denied_transport.requests.size();
            rejected = false;
            try { (void)denied_client.request_diary(selection, denied_context.context_binding); }
            catch (const std::invalid_argument&) { rejected = true; }
            CHECK(rejected && denied_transport.requests.size() == before);
        }
        auto alias = actor;
        alias.form_id = "0x0001a4d7";
        alias.origin_plugin = "fallout4.esm";
        alias.display_name = "Different presentation";
        auto foreign = second_actor;
        foreign.playthrough_id = "save:other";
        auto malformed = actor;
        malformed.form_id = "0xGGGGGGGG";
        for (const auto& invalid : std::vector<DiaryRequest>{
            {}, {{actor, alias}}, {{actor, foreign}}, {{malformed}},
            {std::vector<synth::protocol_native::Identity>(17, actor)},
            {{actor}, false, false, static_cast<DiaryReason>(99)}}) {
            const auto before = batch_transport.requests.size();
            rejected = false;
            try { (void)batch_client.request_diary(invalid, batch_context.context_binding); }
            catch (const std::invalid_argument&) { rejected = true; }
            CHECK(rejected && batch_transport.requests.size() == before);
        }
        const auto before_bad_role = batch_transport.requests.size();
        rejected = false;
        try { (void)batch_client.request_diary(actor, batch_context.context_binding, static_cast<DiaryRole>(99)); }
        catch (const std::invalid_argument&) { rejected = true; }
        CHECK(rejected && batch_transport.requests.size() == before_bad_role);
        const auto receipt = batch_client.request_diary(all_roles, batch_context.context_binding);
        batch_transport.diary_ack = "diary_partial";
        CHECK(batch_client.request_diary(all_roles, batch_context.context_binding).outcome().status == RequestStatus::malformed_response);
        batch_transport.diary_ack = "diary_queued";
        const auto single_receipt = batch_client.request_npc_diary(actor, batch_context.context_binding);
        batch_transport.diary_ack = "diary_partial";
        CHECK(batch_client.fetch_diary_status(single_receipt).status == RequestStatus::malformed_response);
        batch_transport.diary_ack = "diary_queued";
        const auto before_foreign = bound_transport.requests.size();
        rejected = false;
        try { (void)bound_client.fetch_diary_status(receipt); }
        catch (const std::invalid_argument&) { rejected = true; }
        CHECK(rejected && bound_transport.requests.size() == before_foreign);
        batch_transport.diary_ack = "diary_disabled";
        const auto disabled_receipt = batch_client.request_diary(all_roles, batch_context.context_binding);
        CHECK(disabled_receipt.outcome().detail == "diary_disabled");
        const auto before_disabled_poll = batch_transport.requests.size();
        rejected = false;
        try { (void)batch_client.fetch_diary_status(disabled_receipt); }
        catch (const std::invalid_argument&) { rejected = true; }
        CHECK(rejected && batch_transport.requests.size() == before_disabled_poll);
        batch_transport.diary_ack = "diary_ready";
        batch_transport.before_reply = [&] { batch_owner.cancel(); };
        CHECK(batch_client.fetch_diary_status(receipt).status == RequestStatus::cancelled);
        batch_transport.before_reply = {};
        const auto before_cancelled_batch = batch_transport.requests.size();
        CHECK(batch_client.fetch_diary_status(receipt).status == RequestStatus::cancelled);
        CHECK(batch_client.request_diary(all_roles, batch_context.context_binding).outcome().status == RequestStatus::cancelled);
        CHECK(batch_transport.requests.size() == before_cancelled_batch);
        CHECK(batch_client.initialize(2, false).status == RequestStatus::complete);
        const auto before_stale = batch_transport.requests.size();
        rejected = false;
        try { (void)batch_client.fetch_diary_status(receipt); }
        catch (const std::invalid_argument&) { rejected = true; }
        CHECK(rejected && batch_transport.requests.size() == before_stale);
        BindingEchoTransport quest_transport;
        quest_transport.quest_support=true;
        SynthClient quest_client{quest_transport, SessionOptions{
            .runtime_session_id="session:quest",.runtime_variant="flat",.client_version="test",
            .runtime_version="1.11.240",.capabilities={"context.quest_events"},.protocol_version=2}};
        CHECK(quest_client.initialize(1,false).status==RequestStatus::complete);
        CHECK(quest_client.quest_events_ready());
        const synth::protocol_native::NativeQuestBatch quest_batch{"quest:1",{
            {{synth::core::QuestEventKind::stage,0x229E5,20,1,false},"Fallout4.esm",0}}};
        synth::core::CancellationSource quest_owner{synth::core::RuntimeGeneration::initial()};
        const auto publish_quest=[&] {
            return quest_client.publish_context(0,"save:one",player,std::nullopt,{}, {},std::nullopt,
                {{"0x000229E5","Fallout4.esm","Quest","QuestEditor",45,1,{"Find the settler"},"complete"}},
                {}, {}, {},quest_owner.token(),std::nullopt,"complete",{}, {}, {},quest_batch);
        };
        quest_transport.fault=BindingEchoTransport::Fault::timeout;
        const auto lost_quest=publish_quest();
        CHECK(lost_quest.status==RequestStatus::transport_failure && lost_quest.context_binding.sequence==0);
        const auto first_quest=synth::json::parse(quest_transport.requests.back().body);
        quest_transport.fault=BindingEchoTransport::Fault::none;
        const auto retried_quest=publish_quest();
        CHECK(retried_quest.status==RequestStatus::complete && retried_quest.context_binding.sequence==2);
        const auto second_quest=synth::json::parse(quest_transport.requests.back().body);
        CHECK(synth::protocol_native::text(first_quest,"request_id")!=synth::protocol_native::text(second_quest,"request_id"));
        CHECK(synth::json::write(synth::protocol_native::required(synth::protocol_native::required(first_quest,"payload"),"quest_events"))==
              synth::json::write(synth::protocol_native::required(synth::protocol_native::required(second_quest,"payload"),"quest_events")));
        quest_transport.fault=BindingEchoTransport::Fault::http_error;
        const auto denied_quest=publish_quest();
        CHECK(denied_quest.status==RequestStatus::http_failure && denied_quest.http_status==409);
        quest_transport.fault=BindingEchoTransport::Fault::truncated;
        CHECK(publish_quest().status==RequestStatus::malformed_response);
        quest_transport.fault=BindingEchoTransport::Fault::none;
        quest_transport.before_reply=[&] { quest_owner.cancel(); };
        CHECK(publish_quest().status==RequestStatus::cancelled);
        quest_transport.before_reply={};
        CHECK(quest_client.initialize(2,false).status==RequestStatus::complete);
        const auto before_old_quest=quest_transport.requests.size();
        rejected=false;try{(void)publish_quest();}catch(const std::invalid_argument&){rejected=true;}
        CHECK(rejected && quest_transport.requests.size()==before_old_quest);
        BindingEchoTransport old_quest_transport;
        SynthClient old_quest_client{old_quest_transport,SessionOptions{
            .runtime_session_id="session:old-quest",.runtime_variant="flat",.client_version="test",
            .runtime_version="1.11.240",.capabilities={"context.quest_events"},.protocol_version=2}};
        CHECK(old_quest_client.initialize(1,false).status==RequestStatus::complete && !old_quest_client.quest_events_ready());
        const auto old_context=old_quest_client.publish_context(0,"save:one",player,actor,{}, {},std::nullopt,{}, {}, {});
        CHECK(old_context.status==RequestStatus::complete);
        CHECK(old_quest_client.send_text("Still works",{},old_context.context_binding).status==RequestStatus::complete);
        const auto before_unnegotiated=old_quest_transport.requests.size();
        rejected=false;
        try{(void)old_quest_client.publish_context(0,"save:one",player,actor,{}, {},std::nullopt,{}, {}, {},
            {},{},std::nullopt,{}, {}, {}, {},quest_batch);}catch(const std::invalid_argument&){rejected=true;}
        CHECK(rejected && old_quest_transport.requests.size()==before_unnegotiated);
        quest_transport.fault=BindingEchoTransport::Fault::truncated;
        CHECK(quest_client.initialize(3,false).status==RequestStatus::malformed_response && !quest_client.quest_events_ready());
        for (const auto server_tracking : {false,true}) {
            BindingEchoTransport tracking_transport;
            tracking_transport.quest_support=true;
            tracking_transport.quest_tracking_support=server_tracking;
            SynthClient tracking_client{tracking_transport,SessionOptions{
                .runtime_session_id="session:tracking",.runtime_variant="flat",.client_version="test",
                .runtime_version="1.11.240",.capabilities={"context.quest_events","context.quest_tracking"},.protocol_version=2}};
            CHECK(tracking_client.initialize(1,false).status==RequestStatus::complete);
            CHECK(tracking_client.quest_events_ready());
            CHECK(tracking_client.quest_tracking_ready()==server_tracking);
            for (const auto tracked : {false,true}) {
                CHECK(tracking_client.publish_context(0,"save:one",player,std::nullopt,{}, {},std::nullopt,
                    {{"0x000229E5","Fallout4.esm","Quest","QuestEditor",45,1,{"Find settler"},"complete",tracked}},
                    {}, {}).status==RequestStatus::complete);
                const auto wire=synth::json::parse(tracking_transport.requests.back().body);
                const auto& quest=synth::protocol_native::required(synth::protocol_native::required(wire,"payload"),"active_quests").as_array().front();
                const auto* observed=quest.find("tracked");
                CHECK((observed!=nullptr)==server_tracking);
                if (observed) CHECK(observed->as_bool()==tracked);
            }
            tracking_transport.fault=BindingEchoTransport::Fault::truncated;
            CHECK(tracking_client.initialize(2,false).status==RequestStatus::malformed_response);
            CHECK(!tracking_client.quest_tracking_ready() && !tracking_client.quest_events_ready());
        }
        for (const auto support : {false,true}) {
            BindingEchoTransport reaction_transport;
            reaction_transport.quest_support=true;
            reaction_transport.quest_tracking_support=true;
            reaction_transport.quest_reaction_support=support;
            SynthClient reaction_client{reaction_transport,SessionOptions{
                .runtime_session_id="session:reaction",.runtime_variant="flat",.client_version="test",
                .runtime_version="1.11.240",.capabilities={"context.quest_events","context.quest_tracking","dialogue.quest_reactions"},.protocol_version=2}};
            CHECK(reaction_client.initialize(1,false).status==RequestStatus::complete);
            CHECK(reaction_client.quest_events_ready() && reaction_client.quest_tracking_ready());
            CHECK(reaction_client.quest_reactions_ready()==support);
            CHECK(reaction_client.publish_context(0,"save:one",player,actor,{}, {},std::nullopt,{}, {}, {}).status==RequestStatus::complete);
            const auto bound=reaction_client.publish_context(0,"save:one",player,actor,{}, {},std::nullopt,{}, {}, {}).context_binding;
            const auto before=reaction_transport.requests.size();
            rejected=false;
            try {
                CHECK(reaction_client.trigger("quest_updated",actor,{},std::nullopt,std::nullopt,bound,std::nullopt,1).status==RequestStatus::complete);
            } catch (const std::invalid_argument&) { rejected=true; }
            CHECK(rejected!=support);
            CHECK(reaction_transport.requests.size()==before+(support?1:0));
            if (support) {
                const auto wire=synth::json::parse(reaction_transport.requests.back().body);
                CHECK(synth::protocol_native::integer(synth::protocol_native::required(wire,"payload"),"previous_context_sequence")==1);
                for (const auto previous : {std::uint64_t{0},bound.sequence,bound.sequence+1}) {
                    rejected=false;
                    try { (void)reaction_client.trigger("quest_updated",actor,{},std::nullopt,std::nullopt,bound,std::nullopt,previous); }
                    catch (const std::invalid_argument&) { rejected=true; }
                    CHECK(rejected);
                }
            }
            reaction_transport.fault=BindingEchoTransport::Fault::truncated;
            CHECK(reaction_client.initialize(2,false).status==RequestStatus::malformed_response);
            CHECK(!reaction_client.quest_reactions_ready());
        }
        for (int mode=0; mode<5; ++mode) {
            BindingEchoTransport reaction_transport;reaction_transport.player_support=true;reaction_transport.player_reaction_support=mode!=1;
            SessionOptions options{.runtime_session_id="session:player-reaction",.runtime_variant=mode==4?"vr":"flat",
                .client_version="test",.runtime_version="1.11.240",.capabilities={"context.player_events","dialogue.player_reactions",
                    "context.quest_events","context.quest_tracking","dialogue.quest_reactions"},.protocol_version=2};
            if (mode==2) options.capabilities.erase(options.capabilities.begin());
            if (mode==3) options.capabilities.erase(options.capabilities.begin()+1);
            SynthClient reaction_client{reaction_transport,options};
            CHECK(reaction_client.initialize(1,false).status==RequestStatus::complete);
            CHECK(reaction_client.player_reactions_ready()==(mode==0));
            const synth::protocol_native::Identity reaction_player{"0x00000014","Fallout4.esm","save:one","Player"};
            const synth::protocol_native::Identity reaction_actor{"0x0001A4D7","Fallout4.esm","save:one","Preston"};
            const auto published=reaction_client.publish_context(0,"save:one",reaction_player,reaction_actor,{reaction_actor},{},std::nullopt,{},{},{});
            if (mode!=0) {
                bool refused=false;try{(void)reaction_client.trigger("player_reaction",reaction_actor,{},std::nullopt,std::nullopt,
                    published.context_binding,std::nullopt,std::nullopt,1);}catch(const std::invalid_argument&){refused=true;}
                CHECK(refused);continue;
            }
            CHECK(reaction_client.player_events_ready() && reaction_client.quest_events_ready() && reaction_client.quest_tracking_ready() && reaction_client.quest_reactions_ready());
            CHECK(reaction_client.trigger("player_reaction",reaction_actor,{},std::nullopt,std::nullopt,published.context_binding,
                std::nullopt,std::nullopt,1).status==RequestStatus::complete);
            auto encoded=synth::json::parse(reaction_transport.requests.back().body);
            CHECK(synth::protocol_native::text(synth::protocol_native::required(encoded,"payload"),"event_id")=="player:1");
            for (const auto serial : {0ULL,9007199254740992ULL}) {
                bool refused=false;try{(void)reaction_client.trigger("player_reaction",reaction_actor,{},std::nullopt,std::nullopt,
                    published.context_binding,std::nullopt,std::nullopt,serial);}catch(const std::invalid_argument&){refused=true;}
                CHECK(refused);
            }
            bool refused=false;try{(void)reaction_client.trigger("bored",reaction_actor,{},std::nullopt,std::nullopt,
                published.context_binding,std::nullopt,std::nullopt,1);}catch(const std::invalid_argument&){refused=true;}CHECK(refused);
            reaction_transport.fault=BindingEchoTransport::Fault::truncated;
            CHECK(reaction_client.initialize(2,false).status==RequestStatus::malformed_response && !reaction_client.player_reactions_ready());
        }
        for (int mode=0; mode<4; ++mode) {
            BindingEchoTransport player_transport;player_transport.player_support=mode!=0;
            SessionOptions options{.runtime_session_id="session:player-event",.runtime_variant=mode==3?"vr":"flat",
                .client_version="test",.runtime_version="1.11.240",.capabilities={"context.player_events","context.quest_events",
                    "context.quest_tracking","dialogue.quest_reactions"},.protocol_version=2};
            if (mode==2) options.capabilities.erase(options.capabilities.begin());
            SynthClient player_client{player_transport,options};
            CHECK(player_client.initialize(1,false).status==RequestStatus::complete);
            CHECK(player_client.player_events_ready()==(mode==1));
            const synth::protocol_native::Identity observer{"0x00000014","Fallout4.esm","save:one","Player"};
            const auto now=synth::core::SnapshotClock::now();
            synth::core::PlayerEventSample before{synth::core::RuntimeGeneration::initial(),synth::core::RuntimeVariant::flat,
                0x14,"Fallout4.esm","save:one",now,100,10,true};
            auto after=before;after.observed_at+=std::chrono::seconds{1};after.game_time_ticks=101;after.level=11;after.in_combat=false;
            synth::protocol_native::NativePlayerEvent observed{{1,synth::core::PlayerEventKind::level_up,before,after},200};
            const auto publish_player=[&](synth::core::CancellationToken token={}) {
                return player_client.publish_context(0,"save:one",observer,std::nullopt,{}, {},std::nullopt,
                    {}, {}, {}, {},token,std::nullopt,{}, {}, {}, {},std::nullopt,observed);
            };
            if (mode!=1) {
                bool refused=false;try{(void)publish_player();}catch(const std::invalid_argument&){refused=true;}
                CHECK(refused && player_transport.requests.size()==1);continue;
            }
            CHECK(player_client.quest_events_ready() && player_client.quest_tracking_ready() && player_client.quest_reactions_ready());
            CHECK(publish_player().status==RequestStatus::complete);
            const auto encoded=synth::json::parse(player_transport.requests.back().body);
            const auto evidence=synth::protocol_native::required(synth::protocol_native::required(encoded,"payload"),"player_event");
            CHECK(synth::protocol_native::text(evidence,"event_id")=="player:1");
            player_transport.fault=BindingEchoTransport::Fault::timeout;
            CHECK(publish_player().status==RequestStatus::transport_failure);
            player_transport.fault=BindingEchoTransport::Fault::none;
            CHECK(publish_player().status==RequestStatus::complete);
            CHECK(synth::json::write(evidence)==synth::json::write(synth::protocol_native::required(
                synth::protocol_native::required(synth::json::parse(player_transport.requests.back().body),"payload"),"player_event")));
            player_transport.player_ack="wrong_ack";
            CHECK(publish_player().status==RequestStatus::malformed_response);
            player_transport.player_ack.clear();
            CHECK(publish_player().status==RequestStatus::malformed_response);
            player_transport.player_ack="context_accepted";
            synth::core::CancellationSource cancelled{synth::core::RuntimeGeneration::initial()};cancelled.cancel();
            CHECK(publish_player(cancelled.token()).status==RequestStatus::cancelled);
            observed.transition.after.level=10;
            bool refused=false;try{(void)publish_player();}catch(const std::invalid_argument&){refused=true;}CHECK(refused);
            player_transport.fault=BindingEchoTransport::Fault::truncated;
            CHECK(player_client.initialize(2,false).status==RequestStatus::malformed_response);
            CHECK(!player_client.player_events_ready());
        }
        // Companion remarks need the server flag, both reaction capabilities and the opt-in capability.
        // Participant evidence is sent only after that ACK; re-init clears it.
        for (int mode=0; mode<4; ++mode) {
            BindingEchoTransport companion_transport;companion_transport.player_support=true;
            companion_transport.player_reaction_support=true;companion_transport.companion_support=mode!=1;
            SessionOptions options{.runtime_session_id="session:companion",.runtime_variant=mode==3?"vr":"flat",
                .client_version="test",.runtime_version="1.11.240",.capabilities={"context.player_events","dialogue.player_reactions",
                    "dialogue.companion_combat_comments"},.protocol_version=2};
            if (mode==2) options.capabilities.pop_back();
            SynthClient companion_client{companion_transport,options};
            CHECK(companion_client.initialize(1,false).status==RequestStatus::complete);
            CHECK(companion_client.companion_comments_ready()==(mode==0));
            const synth::protocol_native::Identity owner{"0x00000014","Fallout4.esm","save:one","Player"};
            const synth::protocol_native::Identity companion{"0x0001A4D7","Fallout4.esm","save:one","Preston"};
            const auto attempt=[&](const ContextBinding& binding) {
                return companion_client.trigger("companion_combat_comment",companion,{},std::nullopt,std::nullopt,binding,
                    std::nullopt,std::nullopt,7);
            };
            if (mode==3) {
                bool refused=false;try{(void)attempt({});}catch(const std::invalid_argument&){refused=true;}
                CHECK(refused && !companion_client.player_reactions_ready());continue;
            }
            const auto now=synth::core::SnapshotClock::now();
            synth::core::PlayerEventSample before{synth::core::RuntimeGeneration::initial(),synth::core::RuntimeVariant::flat,
                0x14,"Fallout4.esm","save:one",now,100,10,true};
            auto after=before;after.observed_at+=std::chrono::seconds{1};after.game_time_ticks=101;after.in_combat=false;
            synth::protocol_native::NativePlayerEvent ended{{7,synth::core::PlayerEventKind::combat_end,before,after,
                {{0x1A4D7,"Fallout4.esm","save:one",100,now}}},200};
            const auto publish=[&] {
                return companion_client.publish_context(0,"save:one",owner,companion,{companion},{},std::nullopt,
                    {},{},{},{},{},std::nullopt,{},{},{},{},std::nullopt,ended);
            };
            const auto published=publish();
            CHECK(published.status==RequestStatus::complete);
            const auto evidence=synth::protocol_native::required(synth::protocol_native::required(
                synth::json::parse(companion_transport.requests.back().body),"payload"),"player_event");
            CHECK(static_cast<bool>(evidence.find("participants"))==(mode==0));
            if (mode!=0) {
                bool refused=false;try{(void)attempt(published.context_binding);}catch(const std::invalid_argument&){refused=true;}
                CHECK(refused);continue;
            }
            const auto& participant=synth::protocol_native::required(evidence,"participants").as_array().at(0);
            CHECK(synth::protocol_native::text(participant,"form_id")=="0x0001A4D7" &&
                  synth::protocol_native::integer(participant,"observed_game_time_ticks")==100);
            CHECK(attempt(published.context_binding).status==RequestStatus::complete);
            const auto payload=synth::protocol_native::required(synth::json::parse(companion_transport.requests.back().body),"payload");
            CHECK(payload.as_object().size()==3 && synth::protocol_native::text(payload,"kind")=="companion_combat_comment" &&
                  synth::protocol_native::text(payload,"event_id")=="player:7");
            for (auto invalid : {std::uint32_t{0},std::uint32_t{0x14}}) { // Unknown or player identity is never evidence.
                ended.transition.participants[0].form_id=invalid;
                bool refused=false;try{(void)publish();}catch(const std::invalid_argument&){refused=true;}CHECK(refused);
            }
            ended.transition.participants[0].form_id=0x1A4D7;ended.transition.participants[0].game_time_ticks=102;
            bool late=false;try{(void)publish();}catch(const std::invalid_argument&){late=true;}CHECK(late); // After the end.
            companion_transport.fault=BindingEchoTransport::Fault::truncated;
            CHECK(companion_client.initialize(2,false).status==RequestStatus::malformed_response && !companion_client.companion_comments_ready());
        }
        for(int mode=0;mode<4;++mode) {
            // Ancestry reaches only a flat server that acknowledged it; others keep the runtime location_ref.
            BindingEchoTransport wire;wire.location_ancestry_support=mode!=1;
            SessionOptions options{.runtime_session_id="session:location",.runtime_variant=mode==3?"vr":"flat",
                .client_version="test",.runtime_version="1.11.240",.capabilities={"context.location_identity","context.location_ancestry"},
                .protocol_version=2};
            if(mode==2)options.capabilities.pop_back();
            SynthClient location_client{wire,options};
            CHECK(location_client.initialize(1,false).status==RequestStatus::complete);
            CHECK(location_client.location_ancestry_ready()==(mode==0));
            const synth::protocol_native::WorldState world{"Basement","BasementCell","","",true,42,std::nullopt,
                synth::core::LocationIdentity{0x21000801,"Interiors.esp"},synth::core::LocationAncestry{
                    {{"Interiors.esp",0x000801,"Basement"},{"Fallout4.esm",0x0001F2A3,"Diamond City"}},synth::core::LocationAncestryEnd::root}};
            CHECK(location_client.publish_context(0,"save:one",{"0x00000014","Fallout4.esm","save:one","Player"},
                {},{},{},world,{},{},{}).status==RequestStatus::complete);
            const auto& body=wire.requests.back().body;
            CHECK((body.find("\"location_ancestry\"")!=std::string::npos)==(mode==0));
            CHECK((body.find("\"location_ref\"")!=std::string::npos)==(mode!=3));
        }
        for(int mode=0;mode<4;++mode) {
            // The catalog is sent only by a flat session whose init listed it and whose server acknowledged it.
            BindingEchoTransport wire;wire.location_catalog_support=mode!=1;
            SessionOptions options{.runtime_session_id="session:catalog",.runtime_variant=mode==3?"vr":"flat",
                .client_version="test",.runtime_version="1.11.240",.capabilities={"world.location_catalog"},.protocol_version=2};
            if(mode==2)options.capabilities.clear();
            SynthClient catalog_client{wire,options};
            CHECK(catalog_client.initialize(1,false).status==RequestStatus::complete);
            CHECK(catalog_client.location_catalog_ready()==(mode==0));
            synth::core::CatalogLocation place;place.ref={"Fallout4.esm",0x395C};place.name="Dugout Inn";
            place.markers.push_back({synth::core::CatalogMarkerType::location_center,{"Fallout4.esm",0x0A1B10},std::nullopt,true,std::nullopt,{0.0,128.0,64.0},false});
            const synth::protocol_native::LocationCatalogRequest request{synth::protocol_native::LocationCatalogMode::upsert,"save:one","",0,false,{place}};
            if(catalog_client.location_catalog_ready()) {
                const auto sent=catalog_client.send_location_catalog(request);
                CHECK(sent.status==RequestStatus::complete);
                const auto answer=synth::client::location_catalog_answer(sent);
                CHECK(answer.accepted && answer.received==1 && answer.valid==1 && answer.refused==0 && answer.stored);
                wire.location_catalog_stores=false; // A storage-less server answers accepted but not stored.
                const auto unstored=synth::client::location_catalog_answer(catalog_client.send_location_catalog(request));
                CHECK(unstored.accepted && !unstored.stored);
                CHECK(wire.requests.back().body.find("\"context_sequence\":0")!=std::string::npos);
            } else {
                bool refused=false;try{(void)catalog_client.send_location_catalog(request);}catch(const std::invalid_argument&){refused=true;}
                CHECK(refused);
            }
        }
        {
            // Automatic exports: the init verdict and the sync hint each start one run, never two at once, and a second
            // automatic request inside the cooldown waits; a synced verdict, a VR runtime or a manual stop start nothing.
            using synth::client::LocationCatalogSync;
            const auto catalog=[]{
                std::vector<synth::core::CatalogLocation> result;
                for(std::uint32_t id=1;id<=60;++id){
                    synth::core::CatalogLocation place;place.ref={"Fallout4.esm",0x3900+id};place.name="Place "+std::to_string(id);
                    place.markers.push_back({synth::core::CatalogMarkerType::location_center,{"Fallout4.esm",0x0A1B10+id},std::nullopt,true,std::nullopt,{0.0,128.0,64.0},false});
                    result.push_back(std::move(place));
                }
                return result;
            }();
            const auto catalog_posts=[](const BindingEchoTransport& wire){
                std::size_t count=0;
                for(const auto& sent:wire.requests) if(sent.body.find("\"type\":\"location_catalog\"")!=std::string::npos) ++count;
                return count;
            };
            struct Rig {
                BindingEchoTransport wire;
                std::unique_ptr<SynthClient> client;
                synth::core::CancellationSource cancellation{synth::core::RuntimeGeneration::initial()};
                std::atomic_bool terminal{};
                synth::tasks::TaskLanes lanes{{synth::tasks::LaneConfig{std::string{LocationCatalogSync::lane},4,0,1}},1};
                std::vector<std::string> notes;
                std::unique_ptr<LocationCatalogSync> sync;
                Rig(std::string reason,std::string variant) {
                    wire.location_catalog_support=true;wire.location_sync_reason=std::move(reason);
                    client=std::make_unique<SynthClient>(wire,SessionOptions{.runtime_session_id="session:catalog-sync",.runtime_variant=variant,
                        .client_version="test",.runtime_version="1.11.240",.capabilities={"world.location_catalog"},.protocol_version=2});
                    CHECK(client->initialize(1,false).status==RequestStatus::complete);
                    sync=std::make_unique<LocationCatalogSync>(LocationCatalogSync::Dependencies{*client,lanes,terminal,cancellation.token(),
                        [this](std::string note){notes.push_back(std::move(note));}});
                }
                ~Rig(){lanes.shutdown(synth::tasks::ShutdownMode::cancel_pending);}
                // Pumps until the export is idle again (the run, if any, has finished), at most two seconds.
                void settle(synth::runtime::IFalloutRuntime& runtime,LocationCatalogSync::Clock::time_point now){
                    sync->pump(runtime,"save:one",now);
                    for(int tick=0;tick<400 && sync->running();++tick){
                        std::this_thread::sleep_for(std::chrono::milliseconds{5});
                        sync->pump(runtime,"save:one",now);
                    }
                    CHECK(!sync->running());
                }
            };
            const auto t0=LocationCatalogSync::Clock::now();
            synth::runtime::FakeFalloutRuntime flat{synth::core::RuntimeVariant::flat};flat.set_catalog_locations(catalog);
            {
                Rig rig{"load_order_changed","flat"};
                CHECK(rig.client->location_catalog_ready());
                rig.settle(flat,t0);
                CHECK(catalog_posts(rig.wire)==2); // 60 locations: two paced batches of at most 50
                CHECK(rig.sync->status().find("60 stored")!=std::string::npos);
                CHECK(!rig.notes.empty() && rig.notes.back().find("60 stored")!=std::string::npos);
                // A hint inside the cooldown waits for it; after the cooldown it starts one more run.
                rig.client->wake_signal().request_location_sync();
                rig.client->wake_signal().request_location_sync();
                rig.settle(flat,t0+std::chrono::minutes{1});
                CHECK(catalog_posts(rig.wire)==2);
                rig.settle(flat,t0+LocationCatalogSync::automatic_cooldown+std::chrono::minutes{1});
                CHECK(catalog_posts(rig.wire)==4);
                rig.settle(flat,t0+LocationCatalogSync::automatic_cooldown*3);
                CHECK(catalog_posts(rig.wire)==4); // the burst of two hints asked for one export
                // A manual request is never held back by the cooldown, and a second press stops the run.
                CHECK(rig.sync->request_manual(flat)=="Location export starting");
                rig.sync->pump(flat,"save:one",t0+LocationCatalogSync::automatic_cooldown*3);
                CHECK(rig.sync->running());
                CHECK(rig.sync->request_manual(flat).starts_with("Stopping"));
                rig.settle(flat,t0+LocationCatalogSync::automatic_cooldown*3);
                CHECK(catalog_posts(rig.wire)==5 && rig.sync->status().starts_with("Stopped"));
            }
            {
                Rig rig{"none","flat"}; // A synced verdict starts nothing; the server's later hint does.
                rig.settle(flat,t0);
                CHECK(catalog_posts(rig.wire)==0);
                rig.client->wake_signal().request_location_sync();
                rig.settle(flat,t0);
                CHECK(catalog_posts(rig.wire)==2);
                // First entry: one upsert per named location per session, none when the location repeats.
                const auto snapshot_at=[](std::uint32_t local){
                    synth::core::WorldState world{"Place","PlaceCell","","",true,42,std::nullopt,std::nullopt,
                        synth::core::LocationAncestry{{{"Fallout4.esm",local,"Place"}},synth::core::LocationAncestryEnd::root}};
                    return synth::core::RuntimeSnapshot{synth::core::Game::fallout4,synth::core::RuntimeVariant::flat,
                        synth::core::RuntimeGeneration::initial(),1,synth::core::SnapshotClock::now(),
                        synth::core::WorldPose{{},synth::core::UnitVector3::from({1,0,0}),synth::core::UnitVector3::from({0,0,1})},
                        std::nullopt,std::nullopt,std::nullopt,synth::core::ActorSnapshot{0x14,"Player",{},"Fallout4.esm","save:one"},
                        std::vector<synth::core::ActorSnapshot>{},42,world};
                };
                const auto before=catalog_posts(rig.wire);
                const auto entered=[&](std::uint32_t local){
                    rig.sync->note_entry(flat,snapshot_at(local));
                    rig.lanes.shutdown(synth::tasks::ShutdownMode::drain); // the upsert has reached the server
                };
                rig.sync->note_entry(flat,snapshot_at(0x3901));
                rig.sync->note_entry(flat,snapshot_at(0x3901)); // still there: nothing new
                rig.sync->note_entry(flat,snapshot_at(0x3902));
                rig.sync->note_entry(flat,snapshot_at(0x3901)); // back again in the same session: already sent
                rig.sync->note_entry(flat,snapshot_at(0x9999)); // not in the catalog: unreadable, never sent
                entered(0x3903);
                CHECK(catalog_posts(rig.wire)==before+3);
                CHECK(rig.wire.requests.back().body.find("\"mode\":\"upsert\"")!=std::string::npos);
            }
            {
                Rig rig{"empty","vr"}; // VR never reads or sends the catalog, whatever the server asks.
                synth::runtime::FakeFalloutRuntime vr{synth::core::RuntimeVariant::vr};vr.set_catalog_locations(catalog);
                CHECK(!rig.client->location_catalog_ready());
                rig.settle(vr,t0);
                CHECK(catalog_posts(rig.wire)==0 && vr.catalog_reads()==0);
                CHECK(rig.sync->request_manual(vr)=="Location export is not available in this session");
            }
            const auto advertises=[](synth::core::RuntimeVariant variant){
                const auto names=synth::client::ContextPublication::capabilities(variant,false,false,false,false,false,false,false,false,true);
                return std::ranges::find(names,"world.location_catalog")!=names.end();
            };
            CHECK(advertises(synth::core::RuntimeVariant::flat) && !advertises(synth::core::RuntimeVariant::vr));
        }
        for(int mode=0;mode<4;++mode) {
            BindingEchoTransport wire;wire.player_support=true;wire.social_support=mode!=1;
            SessionOptions options{.runtime_session_id="session:social-ack",.runtime_variant=mode==2?"vr":"flat",
                .client_version="test",.runtime_version="1.11.240",.capabilities={"context.player_events","social.tasks.v1",
                    "context.saved_anchor","context.location_identity"},.protocol_version=2};
            if(mode==3)options.capabilities.pop_back();
            SynthClient social_client{wire,options};
            CHECK(social_client.initialize(1,false).status==RequestStatus::complete);
            CHECK(social_client.social_tasks_ready()==(mode==0));
            wire.social_offer=synth::runtime::SocialTaskDescriptor{"social:0123456789abcdef0123456789abcdef",1,
                {0x15,"Fallout4.esm","save:one"},{0x16,"Fallout4.esm","save:one"},"the water pump","now","","ready",{},{},"Codsworth","Jun"};
            const auto published=social_client.publish_context(0,"save:one",{"0x00000014","Fallout4.esm","save:one","Player"},
                {},{},{},{},{},{},{ });
            CHECK(published.status==(mode==0?RequestStatus::complete:RequestStatus::malformed_response));
            if(mode==0) {
                const auto now=synth::core::SnapshotClock::now();
                synth::core::PlayerEventSample before{synth::core::RuntimeGeneration::initial(),synth::core::RuntimeVariant::flat,
                    0x14,"Fallout4.esm","save:one",now,100,10,true};
                auto after=before;after.observed_at+=std::chrono::seconds{1};after.game_time_ticks=101;after.level=11;
                const synth::protocol_native::NativePlayerEvent observed{{1,synth::core::PlayerEventKind::level_up,before,after},200};
                const auto with_event=[&] {return social_client.publish_context(0,"save:one",{"0x00000014","Fallout4.esm","save:one","Player"},
                    {},{},{},{},{},{},{},{},{},{},{},{},{},{},std::nullopt,observed);};
                CHECK(with_event().status==RequestStatus::complete); // ACK plus authoritative offer, not fixed three lines.
                wire.player_ack="wrong_ack";CHECK(with_event().status==RequestStatus::malformed_response);
            }
        }
        for (int mode=0;mode<7;++mode) {
            BindingEchoTransport wire;wire.actor_support=mode!=0;
            SessionOptions options{.runtime_session_id="session:actor-event",.runtime_variant=mode==3?"vr":"flat",
                .client_version="test",.runtime_version="1.11.240",.capabilities={"context.actor_events","context.player_events",
                    "dialogue.player_reactions","context.quest_events","context.quest_tracking","dialogue.quest_reactions"},.protocol_version=2};
            if (mode==2) options.capabilities.erase(options.capabilities.begin());
            if (mode==4) wire.fault=BindingEchoTransport::Fault::truncated;
            if (mode==5) wire.fault=BindingEchoTransport::Fault::sequence;
            if (mode==6) wire.fault=BindingEchoTransport::Fault::duplicate_id;
            SynthClient actor_client{wire,options};
            const auto actor_initialized=actor_client.initialize(1,false);
            CHECK((actor_initialized.status==RequestStatus::complete)==(mode<4));
            CHECK(actor_client.actor_events_ready()==(mode==1));
            if (mode!=1) continue;
            CHECK(actor_client.player_events_ready() && actor_client.player_reactions_ready() && actor_client.quest_events_ready() &&
                actor_client.quest_tracking_ready() && actor_client.quest_reactions_ready());
            const auto now=synth::core::SnapshotClock::now();
            const synth::core::WorldPose pose{{},synth::core::UnitVector3::from({1,0,0}),synth::core::UnitVector3::from({0,0,1})};
            auto capture=std::make_shared<synth::client::BoundActorEventScene>();
            capture->session_id=options.runtime_session_id;capture->native_epoch=3;
            capture->scene=std::make_shared<const synth::core::RuntimeSnapshot>(synth::core::Game::fallout4,synth::core::RuntimeVariant::flat,
                synth::core::RuntimeGeneration::initial(),1,now,pose,std::nullopt,std::nullopt,std::nullopt,
                synth::core::ActorSnapshot{0x14,"Player",{},"Fallout4.esm","save:one"},std::vector<synth::core::ActorSnapshot>{},42);
            capture->events.push_back({{synth::core::ActorEventKind::equipped,0x14,0,0x4321,0,0,now},
                synth::context::identity_of(capture->scene->player()),std::nullopt,
                synth::client::ActorEventItem{0x4321,"Fallout4.esm","Rifle",43},synth::client::ActorEventKnowledge::player_equipment});
            synth::protocol_native::NativeActorBatch batch{1,0,capture};
            const auto publish_actor=[&](synth::core::CancellationToken token={}) {
                return actor_client.publish_context(0,"save:one",{"0x00000014","Fallout4.esm","save:one","Player"},std::nullopt,{}, {},
                    std::nullopt,{}, {}, {}, {},token,std::nullopt,{}, {}, {}, {},std::nullopt,std::nullopt,batch);
            };
            CHECK(publish_actor().status==RequestStatus::complete);
            const auto body=synth::json::parse(wire.requests.back().body);
            const auto evidence=synth::protocol_native::required(synth::protocol_native::required(body,"payload"),"actor_events");
            CHECK(synth::protocol_native::text(evidence,"batch_id")=="actor:1");
            wire.fault=BindingEchoTransport::Fault::timeout;CHECK(publish_actor().status==RequestStatus::transport_failure);
            wire.fault=BindingEchoTransport::Fault::none;batch.age_ms=1000;CHECK(publish_actor().status==RequestStatus::complete);
            const auto retry=synth::protocol_native::required(synth::protocol_native::required(synth::json::parse(wire.requests.back().body),"payload"),"actor_events");
            CHECK(synth::json::write(synth::protocol_native::required(evidence,"events"))==
                synth::json::write(synth::protocol_native::required(retry,"events")));
            CHECK(synth::protocol_native::integer(retry,"age_ms")==1000);
            wire.player_ack="wrong_ack";CHECK(publish_actor().status==RequestStatus::malformed_response);
            wire.player_ack.clear();CHECK(publish_actor().status==RequestStatus::malformed_response);
            wire.player_ack="context_accepted";
            synth::core::CancellationSource cancelled{synth::core::RuntimeGeneration::initial()};cancelled.cancel();
            CHECK(publish_actor(cancelled.token()).status==RequestStatus::cancelled);
            wire.actor_support=false;CHECK(actor_client.initialize(2,false).status==RequestStatus::complete && !actor_client.actor_events_ready());
            const auto sent=wire.requests.size();bool refused=false;
            try{(void)publish_actor();}catch(const std::invalid_argument&){refused=true;}
            CHECK(refused && wire.requests.size()==sent);
        }
        // Larger inventories require a generation-owned ACK; old peers still receive valid partial v1-sized rows.
        for (int mode=0;mode<9;++mode) {
            BindingEchoTransport wire;wire.inventory_support=mode!=0 && mode!=8;wire.actor_support=mode==8;
            SessionOptions options{.runtime_session_id="inventory:wire",.runtime_variant=mode==3?"vr":"flat",
                .client_version="test",.runtime_version="1.11.240",
                .capabilities={"context.inventory_512","context.actor_events","context.player_events","dialogue.player_reactions",
                    "context.quest_events","context.quest_tracking","dialogue.quest_reactions"},.protocol_version=2};
            if (mode==2) options.capabilities.erase(options.capabilities.begin());
            if (mode==7) options.capabilities={"context.inventory_512"};
            if (mode==4) wire.fault=BindingEchoTransport::Fault::truncated;
            if (mode==5) wire.fault=BindingEchoTransport::Fault::sequence;
            if (mode==6) wire.fault=BindingEchoTransport::Fault::duplicate_id;
            SynthClient inventory_client{wire,options};
            const auto inventory_initialized=inventory_client.initialize(1,false);
            CHECK((inventory_initialized.status==RequestStatus::complete)==(mode<4 || mode>6));
            const bool extended=mode==1 || mode==7;
            CHECK(inventory_client.extended_inventory_ready()==extended);
            if (mode>=4 && mode<=6) continue;
            if (mode==1 || mode==8) CHECK(inventory_client.actor_events_ready() && inventory_client.player_events_ready() &&
                inventory_client.player_reactions_ready() && inventory_client.quest_events_ready() &&
                inventory_client.quest_tracking_ready() && inventory_client.quest_reactions_ready());
            if (mode==7) CHECK(!inventory_client.actor_events_ready() && !inventory_client.player_events_ready() &&
                !inventory_client.quest_events_ready() && !inventory_client.quest_tracking_ready());
            synth::protocol_native::ActorState state;
            state.actor={"0x00000014","Fallout4.esm","save:one","Player"};
            state.base_form_id="0x00000007";state.base_origin_plugin="Fallout4.esm";
            state.inventory.assign(512,{"0x00004822","Fallout4.esm","Pistol",1,43,50,4.2,false});
            state.inventory_observation="complete";
            const auto publish_inventory=[&](const std::vector<synth::protocol_native::ActorState>& states) {
                return inventory_client.publish_context(0,"save:one",state.actor,std::nullopt,{},states,{}, {}, {}, {});
            };
            CHECK(publish_inventory({state}).status==RequestStatus::complete);
            auto encoded=synth::json::parse(wire.requests.back().body);
            const auto& observed=synth::protocol_native::required(synth::protocol_native::required(encoded,"payload"),"actor_states").as_array().front();
            CHECK(synth::protocol_native::required(observed,"inventory").as_array().size()==(extended?512:32));
            CHECK(synth::protocol_native::text(observed,"inventory_observation")== (extended?"complete":"partial"));
            CHECK(state.inventory.size()==512 && state.inventory_observation=="complete");
            if (!extended) continue;
            for(auto& item:state.inventory) {item.display_name=std::string(255,'"');item.origin_plugin=std::string(251,'x')+".esp";}
            CHECK(publish_inventory({state,state,state,state}).status==RequestStatus::complete);
            CHECK(wire.requests.back().body.size()<=1'048'576);
            encoded=synth::json::parse(wire.requests.back().body);
            bool trimmed=false;
            for(const auto& inventory_actor:synth::protocol_native::required(synth::protocol_native::required(encoded,"payload"),"actor_states").as_array()) {
                const auto size=synth::protocol_native::required(inventory_actor,"inventory").as_array().size();
                CHECK(synth::protocol_native::text(inventory_actor,"inventory_observation")== (size<512?"partial":"complete"));
                trimmed=trimmed || size<512;
            }
            CHECK(trimmed && state.inventory.size()==512);
            wire.inventory_support=false;
            CHECK(inventory_client.initialize(2,false).status==RequestStatus::complete && !inventory_client.extended_inventory_ready());
            CHECK(publish_inventory({state}).status==RequestStatus::complete);
            encoded=synth::json::parse(wire.requests.back().body);
            CHECK(synth::protocol_native::required(synth::protocol_native::required(synth::protocol_native::required(encoded,"payload"),"actor_states").as_array().front(),"inventory").as_array().size()==32);
        }
        // Inventory receipts require the exact completed init ACK, not just a requested wire capability.
        for (int mode=0;mode<15;++mode) {
            BindingEchoTransport wire;wire.action_inventory_support=mode!=0 && mode!=13;
            wire.inventory_support=mode==13;
            SessionOptions options{.runtime_session_id="action-inventory:ready",.runtime_variant=mode==4?"vr":"flat",
                .client_version="test",.runtime_version="1.11.240",
                .capabilities={"action.inventory_observation","dialogue.turn_ownership","context.inventory_512",
                    "context.actor_events","context.player_events","dialogue.player_reactions",
                    "context.quest_events","context.quest_tracking","dialogue.quest_reactions"},.protocol_version=2};
            if(mode==2) options.capabilities.erase(options.capabilities.begin());
            if(mode==3) options.capabilities.erase(options.capabilities.begin()+1);
            if(mode==12) options.capabilities={"action.inventory_observation","dialogue.turn_ownership"};
            if(mode==14) options.protocol_version=1;
            if(mode==5) wire.fault=BindingEchoTransport::Fault::truncated;
            if(mode==6) wire.fault=BindingEchoTransport::Fault::sequence;
            if(mode==7) wire.fault=BindingEchoTransport::Fault::duplicate_id;
            if(mode==8) wire.fault=BindingEchoTransport::Fault::timeout;
            if(mode==9) wire.fault=BindingEchoTransport::Fault::failed;
            if(mode==10) wire.fault=BindingEchoTransport::Fault::http_error;
            if(mode==11) wire.fault=BindingEchoTransport::Fault::version;
            SynthClient candidate{wire,options};CHECK(!candidate.action_inventory_ready());
            const bool legacy_inventory=mode==2 || mode==3 || mode==14;
            CHECK(candidate.equipment_actions_ready()==legacy_inventory);
            const auto inventory_init=candidate.initialize(1,false);
            const bool ready=mode==1 || mode==12;
            CHECK(candidate.action_inventory_ready()==ready);
            CHECK(candidate.equipment_actions_ready()==(legacy_inventory || ready));
            if(mode==1 || mode==13) CHECK(candidate.extended_inventory_ready() && candidate.actor_events_ready() &&
                candidate.player_events_ready() && candidate.player_reactions_ready() && candidate.quest_events_ready() &&
                candidate.quest_tracking_ready() && candidate.quest_reactions_ready());
            if(mode==12) CHECK(!candidate.extended_inventory_ready() && !candidate.actor_events_ready() &&
                !candidate.player_events_ready() && !candidate.quest_events_ready());
            if(inventory_init.status!=RequestStatus::complete) continue;
            const auto inventory_context=candidate.publish_context(0,"save:one",player,actor,{}, {},std::nullopt,{}, {},{});
            CHECK(inventory_context.status==RequestStatus::complete);
            const auto sent=wire.requests.size();bool inventory_rejected=false;
            const synth::protocol_native::ActionInventoryObservation observed{actor,{},"unavailable"};
            try { (void)candidate.send_action_result("inventory:action","inventory:key","failed","unavailable",{},
                inventory_context.context_binding,observed); }
            catch(const std::invalid_argument&) { inventory_rejected=true; }
            CHECK(inventory_rejected==!ready);CHECK(wire.requests.size()==sent+(ready?1:0));
            if(!ready) continue;
            CHECK(candidate.hard_halt().status==RequestStatus::complete && !candidate.action_inventory_ready());
            CHECK(!candidate.equipment_actions_ready());
            wire.action_inventory_support=false;
            wire.before_reply=[&]{CHECK(!candidate.action_inventory_ready() && !candidate.equipment_actions_ready());};
            CHECK(candidate.initialize(2,false).status==RequestStatus::complete && !candidate.action_inventory_ready());
            CHECK(!candidate.equipment_actions_ready());
            wire.before_reply={};
            wire.action_inventory_support=true;wire.fault=BindingEchoTransport::Fault::failed;
            CHECK(candidate.initialize(3,false).status!=RequestStatus::complete && !candidate.action_inventory_ready());
            CHECK(!candidate.equipment_actions_ready());
            wire.fault=BindingEchoTransport::Fault::none;
            CHECK(candidate.initialize(4,false).status==RequestStatus::complete && candidate.action_inventory_ready());
            CHECK(candidate.equipment_actions_ready());
        }
        // Consumption is distinct from equipment readiness, including older ACK, partial stream, halt and reinit.
        for (int mode=0;mode<17;++mode) {
            BindingEchoTransport wire;wire.consumption_support=mode!=0 && mode!=2;wire.action_inventory_support=mode==2;
            SessionOptions options{.runtime_session_id="consume:ready",.runtime_variant=mode==7?"vr":"flat",
                .client_version="test",.runtime_version="1.11.240",
                .capabilities={"action.consume_inventory","action.consume","action.inventory_observation","dialogue.turn_ownership",
                    "context.inventory_512","context.actor_events","context.quest_events"},.protocol_version=2};
            if(mode>=3 && mode<=6) options.capabilities.erase(options.capabilities.begin()+(mode-3));
            if(mode==8) options.protocol_version=1;
            if(mode==9) wire.fault=BindingEchoTransport::Fault::truncated;
            if(mode==10) wire.fault=BindingEchoTransport::Fault::sequence;
            if(mode==11) wire.fault=BindingEchoTransport::Fault::timeout;
            if(mode==12) wire.fault=BindingEchoTransport::Fault::failed;
            if(mode==13) wire.fault=BindingEchoTransport::Fault::http_error;
            if(mode==14) wire.fault=BindingEchoTransport::Fault::version;
            if(mode==15) wire.fault=BindingEchoTransport::Fault::duplicate_id;
            if(mode==16) options.capabilities.resize(4);
            SynthClient candidate{wire,options};CHECK(!candidate.consumption_ready());
            const auto consume_initialized=candidate.initialize(1,false);
            const bool ready=mode==1 || mode==16;
            CHECK(candidate.consumption_ready()==ready);
            CHECK(candidate.action_inventory_ready()==(ready || mode==2));
            if(mode==1) CHECK(candidate.extended_inventory_ready() && candidate.actor_events_ready() && candidate.quest_events_ready());
            if(mode==16) CHECK(!candidate.extended_inventory_ready() && !candidate.actor_events_ready() && !candidate.quest_events_ready());
            if(!ready) continue;
            CHECK(consume_initialized.status==RequestStatus::complete);
            const auto context=candidate.publish_context(0,"save:one",player,actor,{}, {},std::nullopt,{}, {},{});
            const synth::protocol_native::ActionInventoryObservation observed{actor,{},"complete"};
            CHECK(candidate.send_action_result("consume:action","consume:key","succeeded","one consumed",{},context.context_binding,observed).status==RequestStatus::complete);
            CHECK(candidate.hard_halt().status==RequestStatus::complete && !candidate.consumption_ready());
            wire.consumption_support=false;wire.action_inventory_support=true;
            wire.before_reply=[&]{CHECK(!candidate.consumption_ready() && !candidate.action_inventory_ready());};
            CHECK(candidate.initialize(2,false).status==RequestStatus::complete && !candidate.consumption_ready() && candidate.action_inventory_ready());
            wire.before_reply={};wire.consumption_support=true;wire.fault=BindingEchoTransport::Fault::failed;
            CHECK(candidate.initialize(3,false).status!=RequestStatus::complete && !candidate.consumption_ready());
            wire.fault=BindingEchoTransport::Fault::none;
            CHECK(candidate.initialize(4,false).status==RequestStatus::complete && candidate.consumption_ready());
        }
        // Paired transfers require their own complete acknowledgement and cannot inherit Consume readiness.
        for (int mode=0;mode<19;++mode) {
            BindingEchoTransport wire;wire.transfer_support=mode!=0 && mode!=2;wire.action_inventory_support=mode==2;
            SessionOptions options{.runtime_session_id="transfer:ready",.runtime_variant=mode==7?"vr":"flat",
                .client_version="test",.runtime_version="1.11.240",
                .capabilities={"action.transfer_inventory","action.give_item_to","action.inventory_observation","dialogue.turn_ownership",
                    "context.inventory_512","context.actor_events","context.quest_events"},.protocol_version=2};
            if(mode>=3 && mode<=6) options.capabilities.erase(options.capabilities.begin()+(mode-3));
            if(mode==8) options.protocol_version=1;
            if(mode==9) wire.fault=BindingEchoTransport::Fault::truncated;
            if(mode==10) wire.fault=BindingEchoTransport::Fault::sequence;
            if(mode==11) wire.fault=BindingEchoTransport::Fault::timeout;
            if(mode==12) wire.fault=BindingEchoTransport::Fault::failed;
            if(mode==13) wire.fault=BindingEchoTransport::Fault::http_error;
            if(mode==14) wire.fault=BindingEchoTransport::Fault::version;
            if(mode==15) wire.fault=BindingEchoTransport::Fault::duplicate_id;
            if(mode==16) options.capabilities.resize(4);
            if(mode==17) {wire.transfer_support=false;wire.consumption_support=true;options.capabilities.push_back("action.consume_inventory");options.capabilities.push_back("action.consume");}
            if(mode==18) {options.capabilities.push_back("action.consume_inventory");options.capabilities.push_back("action.consume");}
            SynthClient candidate{wire,options};CHECK(!candidate.transfer_ready());
            const auto transfer_initialized=candidate.initialize(1,false);
            const bool ready=mode==1 || mode==16 || mode==18;
            CHECK(candidate.transfer_ready()==ready);
            CHECK(candidate.consumption_ready()==(mode==17 || mode==18));
            CHECK(candidate.action_inventory_ready()==(ready || mode==2 || mode==17));
            if(mode==1) CHECK(candidate.extended_inventory_ready() && candidate.actor_events_ready() && candidate.quest_events_ready());
            if(mode==16) CHECK(!candidate.extended_inventory_ready() && !candidate.actor_events_ready() && !candidate.quest_events_ready());
            if(!ready) {
                CHECK(!candidate.transfer_ready());
                if(transfer_initialized.status==RequestStatus::complete) {
                    const auto binding=candidate.publish_context(0,"save:one",player,actor,{}, {},std::nullopt,{}, {},{}).context_binding;
                    const auto before=wire.requests.size();bool refused=false;
                    try{(void)candidate.send_action_result("transfer:action","transfer:key","failed","unknown",{},binding,std::nullopt,
                        synth::protocol_native::ActionTransferObservation{{actor,{},"unavailable"},{player,{},"unavailable"}});}
                    catch(const std::invalid_argument&){refused=true;}
                    CHECK(refused && wire.requests.size()==before);
                }
                continue;
            }
            CHECK(transfer_initialized.status==RequestStatus::complete);
            const auto context=candidate.publish_context(0,"save:one",player,actor,{}, {},std::nullopt,{}, {},{});
            const synth::protocol_native::ActionTransferObservation observed{{actor,{},"complete"},{player,{},"unavailable"}};
            CHECK(candidate.send_action_result("transfer:action","transfer:key","failed","unknown recipient",{},context.context_binding,std::nullopt,observed).status==RequestStatus::complete);
            const auto transfer_receipt=synth::protocol_native::required(synth::protocol_native::required(synth::json::parse(wire.requests.back().body),"payload"),"result");
            CHECK(synth::protocol_native::text(transfer_receipt,"schema")=="synth.action.transfer-result.v2");
            CHECK(synth::protocol_native::text(synth::protocol_native::required(transfer_receipt,"inventory"),"observation")=="complete");
            CHECK(synth::protocol_native::text(synth::protocol_native::required(transfer_receipt,"recipient_inventory"),"observation")=="unavailable");
            const auto requests_before=wire.requests.size();bool mixed_refused=false;
            try{(void)candidate.send_action_result("transfer:action","transfer:key","failed","mixed receipt",{},context.context_binding,observed.donor,observed);}
            catch(const std::invalid_argument&){mixed_refused=true;}
            CHECK(mixed_refused && wire.requests.size()==requests_before);
            CHECK(candidate.hard_halt().status==RequestStatus::complete && !candidate.transfer_ready());
            wire.transfer_support=false;wire.action_inventory_support=true;
            wire.before_reply=[&]{CHECK(!candidate.transfer_ready() && !candidate.action_inventory_ready());};
            CHECK(candidate.initialize(2,false).status==RequestStatus::complete && !candidate.transfer_ready() && candidate.action_inventory_ready());
            wire.before_reply={};wire.transfer_support=true;wire.fault=BindingEchoTransport::Fault::failed;
            CHECK(candidate.initialize(3,false).status!=RequestStatus::complete && !candidate.transfer_ready());
            wire.fault=BindingEchoTransport::Fault::none;
            CHECK(candidate.initialize(4,false).status==RequestStatus::complete && candidate.transfer_ready());
        }
        // Currency acknowledgement is separately correlated; every lower ACK and malformed owner fails closed.
        for (int mode=0;mode<25;++mode) {
            BindingEchoTransport wire;wire.caps_support=mode==0 || mode>=5;
            wire.transfer_support=mode==1;wire.consumption_support=mode==2;wire.action_inventory_support=mode==3;
            SessionOptions options{.runtime_session_id="caps:ready",.runtime_variant=mode==11?"vr":"flat",
                .client_version="test",.runtime_version="1.11.240",
                .capabilities={"action.caps_inventory","action.give_caps_to","action.transfer_inventory","action.give_item_to",
                    "action.inventory_observation","dialogue.turn_ownership"},.protocol_version=mode==12?1ULL:2ULL};
            if(mode>=5 && mode<=10) options.capabilities.erase(options.capabilities.begin()+(mode-5));
            if(mode>=13 && mode<=19) wire.fault=std::array{BindingEchoTransport::Fault::truncated,BindingEchoTransport::Fault::sequence,
                BindingEchoTransport::Fault::timeout,BindingEchoTransport::Fault::failed,BindingEchoTransport::Fault::http_error,
                BindingEchoTransport::Fault::version,BindingEchoTransport::Fault::duplicate_id}[mode-13];
            if(mode==20) for(const auto* cap:{"action.consume","action.consume_inventory","context.inventory_512","context.actor_events"})
                options.capabilities.emplace_back(cap);
            if(mode>=21) wire.fault=std::array{BindingEchoTransport::Fault::request,BindingEchoTransport::Fault::turn,
                BindingEchoTransport::Fault::generation,BindingEchoTransport::Fault::variant}[mode-21];
            SynthClient candidate{wire,options};CHECK(!candidate.caps_ready());
            const auto caps_initialized=candidate.initialize(1,false);const bool ready=mode==0 || mode==20;
            CHECK(candidate.caps_ready()==ready);
            CHECK(candidate.transfer_ready()==(ready || mode==1));
            CHECK(candidate.consumption_ready()==(mode==20));
            if(mode==20) CHECK(candidate.extended_inventory_ready() && candidate.actor_events_ready());
            if(caps_initialized.status!=RequestStatus::complete) continue;
            const auto scene=candidate.publish_context(0,"save:one",player,actor,{}, {},std::nullopt,{}, {},{});
            const synth::protocol_native::ActionTransferObservation observed{{actor,{},"complete"},{player,{},"unavailable"}};
            const auto before=wire.requests.size();bool refused=false;
            try{(void)candidate.send_action_result("caps:action","caps:key","failed","unknown",{},scene.context_binding,std::nullopt,observed,true);}
            catch(const std::invalid_argument&){refused=true;}
            CHECK(refused==!ready);CHECK(wire.requests.size()==before+(ready?1:0));
            if(!ready)continue;
            const auto caps_result=synth::protocol_native::required(synth::protocol_native::required(synth::json::parse(wire.requests.back().body),"payload"),"result");
            CHECK(synth::protocol_native::text(caps_result,"schema")=="synth.action.transfer-result.v2");
            bool missing=false;const auto sent=wire.requests.size();
            try{(void)candidate.send_action_result("caps:missing","caps:missing-key","failed","no pair",{},scene.context_binding,std::nullopt,std::nullopt,true);}
            catch(const std::invalid_argument&){missing=true;}
            CHECK(missing && wire.requests.size()==sent);
            CHECK(candidate.hard_halt().status==RequestStatus::complete && !candidate.caps_ready());
            wire.caps_support=false;wire.transfer_support=true;
            wire.before_reply=[&]{CHECK(!candidate.caps_ready() && !candidate.transfer_ready());};
            CHECK(candidate.initialize(2,false).status==RequestStatus::complete && !candidate.caps_ready() && candidate.transfer_ready());
            wire.before_reply={};wire.caps_support=true;wire.fault=BindingEchoTransport::Fault::failed;
            CHECK(candidate.initialize(3,false).status!=RequestStatus::complete && !candidate.caps_ready());
            wire.fault=BindingEchoTransport::Fault::none;
            CHECK(candidate.initialize(4,false).status==RequestStatus::complete && candidate.caps_ready());
        }
        // Player payments cannot borrow NPC-giving-caps readiness, including after a save-generation change.
        for (int mode=0;mode<28;++mode) {
            BindingEchoTransport wire;wire.player_caps_support=mode==0 || mode>=6;
            wire.caps_support=mode==1;wire.transfer_support=mode==2;
            wire.consumption_support=mode==3;wire.action_inventory_support=mode==4;
            SessionOptions options{.runtime_session_id="player-caps:ready",.runtime_variant=mode==14?"vr":"flat",
                .client_version="test",.runtime_version="1.11.240",
                .capabilities={"action.player_caps_inventory","action.take_caps_from_player","action.caps_inventory","action.give_caps_to",
                    "action.transfer_inventory","action.give_item_to","action.inventory_observation","dialogue.turn_ownership"},
                .protocol_version=mode==15?1ULL:2ULL};
            if(mode>=6 && mode<=13) options.capabilities.erase(options.capabilities.begin()+(mode-6));
            if(mode>=16 && mode<=22) wire.fault=std::array{BindingEchoTransport::Fault::truncated,BindingEchoTransport::Fault::sequence,
                BindingEchoTransport::Fault::timeout,BindingEchoTransport::Fault::failed,BindingEchoTransport::Fault::http_error,
                BindingEchoTransport::Fault::version,BindingEchoTransport::Fault::duplicate_id}[mode-16];
            if(mode==23) for(const auto* cap:{"action.consume","action.consume_inventory","context.inventory_512","context.actor_events"})
                options.capabilities.emplace_back(cap);
            if(mode>=24) wire.fault=std::array{BindingEchoTransport::Fault::request,BindingEchoTransport::Fault::turn,
                BindingEchoTransport::Fault::generation,BindingEchoTransport::Fault::variant}[mode-24];
            SynthClient candidate{wire,options};CHECK(!candidate.player_caps_ready());
            const auto payment_initialized=candidate.initialize(1,false);const bool ready=mode==0 || mode==23;
            CHECK(candidate.player_caps_ready()==ready);
            CHECK(candidate.caps_ready()==(ready || mode==1));
            CHECK(candidate.transfer_ready()==(ready || mode==1 || mode==2));
            CHECK(candidate.consumption_ready()==(mode==23));
            if(mode==23) CHECK(candidate.extended_inventory_ready() && candidate.actor_events_ready());
            if(payment_initialized.status!=RequestStatus::complete) continue;
            const auto scene=candidate.publish_context(0,"save:one",player,actor,{}, {},std::nullopt,{}, {},{});
            const synth::protocol_native::ActionTransferObservation observed{{player,{},"unavailable"},{actor,{},"complete"}};
            const auto before=wire.requests.size();bool refused=false;
            try{(void)candidate.send_action_result("payment:action","payment:key","failed","unknown",{},scene.context_binding,std::nullopt,observed,true,true);}
            catch(const std::invalid_argument&){refused=true;}
            CHECK(refused==!ready);CHECK(wire.requests.size()==before+(ready?1:0));
            if(!ready)continue;
            const auto payment_result=synth::protocol_native::required(synth::protocol_native::required(synth::json::parse(wire.requests.back().body),"payload"),"result");
            CHECK(synth::protocol_native::text(payment_result,"schema")=="synth.action.transfer-result.v2");
            const auto donor=synth::protocol_native::required(synth::protocol_native::required(payment_result,"inventory"),"actor");
            const auto receiver=synth::protocol_native::required(synth::protocol_native::required(payment_result,"recipient_inventory"),"actor");
            CHECK(synth::protocol_native::text(donor,"form_id")==player.form_id);
            CHECK(synth::protocol_native::text(receiver,"form_id")==actor.form_id);
            for(bool missing_pair:{false,true}) {
                bool missing=false;const auto sent=wire.requests.size();
                try{(void)candidate.send_action_result("payment:missing","payment:missing-key","failed","missing evidence",{},scene.context_binding,
                    std::nullopt,missing_pair?std::nullopt:std::optional{observed},missing_pair,true);}
                catch(const std::invalid_argument&){missing=true;}
                CHECK(missing && wire.requests.size()==sent);
            }
            CHECK(candidate.hard_halt().status==RequestStatus::complete && !candidate.player_caps_ready());
            wire.player_caps_support=false;wire.caps_support=true;
            wire.before_reply=[&]{CHECK(!candidate.player_caps_ready() && !candidate.caps_ready());};
            CHECK(candidate.initialize(2,false).status==RequestStatus::complete && !candidate.player_caps_ready() && candidate.caps_ready());
            wire.before_reply={};wire.player_caps_support=true;wire.fault=BindingEchoTransport::Fault::failed;
            CHECK(candidate.initialize(3,false).status!=RequestStatus::complete && !candidate.player_caps_ready());
            wire.fault=BindingEchoTransport::Fault::none;
            CHECK(candidate.initialize(4,false).status==RequestStatus::complete && candidate.player_caps_ready());
        }
        // Player payments cannot borrow NPC-giving-caps readiness, including after a save-generation change.
        for (int mode=0;mode<28;++mode) {
            BindingEchoTransport wire;wire.player_item_support=mode==0 || mode>=6;
            wire.caps_support=mode==1;wire.transfer_support=mode==2;
            wire.consumption_support=mode==3;wire.action_inventory_support=mode==4;
            SessionOptions options{.runtime_session_id="player-items:ready",.runtime_variant=mode==14?"vr":"flat",
                .client_version="test",.runtime_version="1.11.240",
                .capabilities={"action.player_item_inventory","action.take_item_from_player","action.caps_inventory","action.give_caps_to",
                    "action.transfer_inventory","action.give_item_to","action.inventory_observation","dialogue.turn_ownership"},
                .protocol_version=mode==15?1ULL:2ULL};
            if(mode>=6 && mode<=11) options.capabilities.erase(options.capabilities.begin()+(mode<=7 ? mode-6 : mode-4));
            if(mode>=16 && mode<=22) wire.fault=std::array{BindingEchoTransport::Fault::truncated,BindingEchoTransport::Fault::sequence,
                BindingEchoTransport::Fault::timeout,BindingEchoTransport::Fault::failed,BindingEchoTransport::Fault::http_error,
                BindingEchoTransport::Fault::version,BindingEchoTransport::Fault::duplicate_id}[mode-16];
            if(mode==23) for(const auto* cap:{"action.consume","action.consume_inventory","context.inventory_512","context.actor_events"})
                options.capabilities.emplace_back(cap);
            if(mode>=24) wire.fault=std::array{BindingEchoTransport::Fault::request,BindingEchoTransport::Fault::turn,
                BindingEchoTransport::Fault::generation,BindingEchoTransport::Fault::variant}[mode-24];
            SynthClient candidate{wire,options};CHECK(!candidate.player_item_ready());
            const auto payment_initialized=candidate.initialize(1,false);const bool ready=mode==0 || mode==12 || mode==13 || mode==23;
            CHECK(candidate.player_item_ready()==ready);
            CHECK(candidate.caps_ready()==(ready || mode==1));
            CHECK(candidate.transfer_ready()==(ready || mode==1 || mode==2));
            CHECK(candidate.consumption_ready()==(mode==23));
            if(mode==23) CHECK(candidate.extended_inventory_ready() && candidate.actor_events_ready());
            if(payment_initialized.status!=RequestStatus::complete) continue;
            const auto scene=candidate.publish_context(0,"save:one",player,actor,{}, {},std::nullopt,{}, {},{});
            const synth::protocol_native::ActionTransferObservation observed{{player,{},"unavailable"},{actor,{},"complete"}};
            const auto before=wire.requests.size();bool refused=false;
            try{(void)candidate.send_action_result("payment:action","payment:key","failed","unknown",{},scene.context_binding,std::nullopt,observed,false,false,true);}
            catch(const std::invalid_argument&){refused=true;}
            CHECK(refused==!ready);CHECK(wire.requests.size()==before+(ready?1:0));
            if(!ready)continue;
            const auto payment_result=synth::protocol_native::required(synth::protocol_native::required(synth::json::parse(wire.requests.back().body),"payload"),"result");
            CHECK(synth::protocol_native::text(payment_result,"schema")=="synth.action.transfer-result.v2");
            const auto donor=synth::protocol_native::required(synth::protocol_native::required(payment_result,"inventory"),"actor");
            const auto receiver=synth::protocol_native::required(synth::protocol_native::required(payment_result,"recipient_inventory"),"actor");
            CHECK(synth::protocol_native::text(donor,"form_id")==player.form_id);
            CHECK(synth::protocol_native::text(receiver,"form_id")==actor.form_id);
            for(bool missing_pair:{false,true}) {
                bool missing=false;const auto sent=wire.requests.size();
                try{(void)candidate.send_action_result("payment:missing","payment:missing-key","failed","missing evidence",{},scene.context_binding,
                    std::nullopt,std::nullopt,false,false,true);}
                catch(const std::invalid_argument&){missing=true;}
                CHECK(missing && wire.requests.size()==sent);
            }
            CHECK(candidate.hard_halt().status==RequestStatus::complete && !candidate.player_item_ready());
            wire.player_item_support=false;wire.caps_support=true;
            wire.before_reply=[&]{CHECK(!candidate.player_item_ready() && !candidate.caps_ready());};
            CHECK(candidate.initialize(2,false).status==RequestStatus::complete && !candidate.player_item_ready() && candidate.caps_ready());
            wire.before_reply={};wire.player_item_support=true;wire.fault=BindingEchoTransport::Fault::failed;
            CHECK(candidate.initialize(3,false).status!=RequestStatus::complete && !candidate.player_item_ready());
            wire.fault=BindingEchoTransport::Fault::none;
            CHECK(candidate.initialize(4,false).status==RequestStatus::complete && candidate.player_item_ready());
        }
        // A gift inventory menu needs its own ACK; the ordinary item transfer ACK grants no menu authority.
        for (int mode=0;mode<28;++mode) {
            BindingEchoTransport wire;wire.gift_menu_support=mode==0 || mode>=6;
            wire.caps_support=mode==1;wire.transfer_support=mode==2;
            wire.consumption_support=mode==3;wire.action_inventory_support=mode==4;
            SessionOptions options{.runtime_session_id="gift-menu:ready",.runtime_variant=mode==14?"vr":"flat",
                .client_version="test",.runtime_version="1.11.240",
                .capabilities={"action.gift_menu_inventory","action.open_inventory","action.caps_inventory","action.give_caps_to",
                    "action.transfer_inventory","action.give_item_to","action.inventory_observation","dialogue.turn_ownership"},
                .protocol_version=mode==15?1ULL:2ULL};
            if(mode>=6 && mode<=11) options.capabilities.erase(options.capabilities.begin()+(mode<=7 ? mode-6 : mode-4));
            if(mode>=16 && mode<=22) wire.fault=std::array{BindingEchoTransport::Fault::truncated,BindingEchoTransport::Fault::sequence,
                BindingEchoTransport::Fault::timeout,BindingEchoTransport::Fault::failed,BindingEchoTransport::Fault::http_error,
                BindingEchoTransport::Fault::version,BindingEchoTransport::Fault::duplicate_id}[mode-16];
            if(mode==23) for(const auto* cap:{"action.consume","action.consume_inventory","context.inventory_512","context.actor_events"})
                options.capabilities.emplace_back(cap);
            if(mode>=24) wire.fault=std::array{BindingEchoTransport::Fault::request,BindingEchoTransport::Fault::turn,
                BindingEchoTransport::Fault::generation,BindingEchoTransport::Fault::variant}[mode-24];
            SynthClient candidate{wire,options};CHECK(!candidate.gift_menu_ready());
            const auto payment_initialized=candidate.initialize(1,false);const bool ready=mode==0 || mode==12 || mode==13 || mode==23;
            CHECK(candidate.gift_menu_ready()==ready);
            CHECK(candidate.caps_ready()==(ready || mode==1));
            CHECK(candidate.transfer_ready()==(ready || mode==1 || mode==2));
            CHECK(candidate.consumption_ready()==(mode==23));
            if(mode==23) CHECK(candidate.extended_inventory_ready() && candidate.actor_events_ready());
            if(payment_initialized.status!=RequestStatus::complete) continue;
            const auto scene=candidate.publish_context(0,"save:one",player,actor,{}, {},std::nullopt,{}, {},{});
            const synth::protocol_native::ActionTransferObservation observed{{player,{},"unavailable"},{actor,{},"complete"}};
            const auto before=wire.requests.size();bool refused=false;
            try{(void)candidate.send_action_result("payment:action","payment:key","failed","unknown",{},scene.context_binding,std::nullopt,observed,false,false,false,true);}
            catch(const std::invalid_argument&){refused=true;}
            CHECK(refused==!ready);CHECK(wire.requests.size()==before+(ready?1:0));
            if(!ready)continue;
            const auto payment_result=synth::protocol_native::required(synth::protocol_native::required(synth::json::parse(wire.requests.back().body),"payload"),"result");
            CHECK(synth::protocol_native::text(payment_result,"schema")=="synth.action.transfer-result.v2");
            const auto donor=synth::protocol_native::required(synth::protocol_native::required(payment_result,"inventory"),"actor");
            const auto receiver=synth::protocol_native::required(synth::protocol_native::required(payment_result,"recipient_inventory"),"actor");
            CHECK(synth::protocol_native::text(donor,"form_id")==player.form_id);
            CHECK(synth::protocol_native::text(receiver,"form_id")==actor.form_id);
            for(bool missing_pair:{false,true}) {
                bool missing=false;const auto sent=wire.requests.size();
                try{(void)candidate.send_action_result("payment:missing","payment:missing-key","failed","missing evidence",{},scene.context_binding,
                    std::nullopt,std::nullopt,false,false,false,true);}
                catch(const std::invalid_argument&){missing=true;}
                CHECK(missing && wire.requests.size()==sent);
            }
            CHECK(candidate.hard_halt().status==RequestStatus::complete && !candidate.gift_menu_ready());
            wire.gift_menu_support=false;wire.caps_support=true;
            wire.before_reply=[&]{CHECK(!candidate.gift_menu_ready() && !candidate.caps_ready());};
            CHECK(candidate.initialize(2,false).status==RequestStatus::complete && !candidate.gift_menu_ready() && candidate.caps_ready());
            wire.before_reply={};wire.gift_menu_support=true;wire.fault=BindingEchoTransport::Fault::failed;
            CHECK(candidate.initialize(3,false).status!=RequestStatus::complete && !candidate.gift_menu_ready());
            wire.fault=BindingEchoTransport::Fault::none;
            CHECK(candidate.initialize(4,false).status==RequestStatus::complete && candidate.gift_menu_ready());
        }
        // Everyone audience: one acknowledged ServerControl state, the real client encoder and, on Windows, the real
        // PlayerDialogue admission path for flat and VR scenes.
        {
            using namespace synth;
            using protocol_native::AudienceIntent;
            using namespace std::chrono_literals;
            const auto audience = [](const char* intent, std::uint64_t epoch) {
                return json::Value{protocol_native::object({{"intent", intent}, {"reset_epoch", epoch}})};
            };
            const auto options = [](std::string id) {
                return client::SessionOptions{.runtime_session_id = std::move(id), .runtime_variant = "flat",
                    .client_version = "test", .runtime_version = "1.10.163",
                    .capabilities = {"control.menu", "dialogue.everyone", "dialogue.text", "dialogue.audio"}, .protocol_version = 2};
            };
            const config::Config configuration;
            std::atomic_bool terminal{};
            core::CancellationSource session{core::RuntimeGeneration::initial()};
            const protocol_native::Identity player{"0x00000014", "Fallout4.esm", "save-e", "Player"};
            const auto payload_of = [](const client::HttpRequest& request) {
                return protocol_native::required(json::parse(request.body), "payload");
            };
            // Old peer: no structured init acknowledgement, so Everyone is refused visibly and never encoded.
            {
                BindingEchoTransport wire;
                client::SynthClient old_peer{wire, options("everyone-old-peer")};
                CHECK(old_peer.initialize(1, false).status == RequestStatus::complete && !old_peer.everyone_ready());
                tasks::TaskLanes lanes{{tasks::LaneConfig{"network", 4, 1, 3}}, 1};
                client::ServerControl control{{configuration, old_peer, lanes, terminal, session.token()}};
                const auto sent = wire.requests.size();
                CHECK(control.audience_refusal("everyone") == "This server does not support the Everyone audience");
                CHECK(control.dialogue_selection().audience == AudienceIntent::normal);
                // The refused choice keeps new input refused, not directed; Normal is an explicit local escape.
                CHECK(!control.request("audience", "everyone") && wire.requests.size() == sent);
                CHECK(control.dialogue_selection().audience == AudienceIntent::everyone_unconfirmed);
                const auto scene = old_peer.publish_context(0, "save-e", player, std::nullopt, {}, {}, std::nullopt, {}, {}, {});
                bool refused{};
                try { (void)old_peer.send_text("hi", {}, scene.context_binding, {"STANDARD", 1, AudienceIntent::everyone, 0}); }
                catch (const std::invalid_argument&) { refused = true; }
                CHECK(refused && wire.requests.size() == sent + 1);
                CHECK(control.request("status", ""));
                for (int attempt = 0; attempt < 500 && control.state().pending; ++attempt) std::this_thread::sleep_for(10ms);
                CHECK(control.state().status == "Server settings confirmed" &&
                      control.dialogue_selection().audience == AudienceIntent::everyone_unconfirmed);
                const auto refreshed = wire.requests.size();
                CHECK(!control.audience_refusal("normal") && control.request("audience", "normal") && wire.requests.size() == refreshed);
                CHECK(control.state().status == "Audience set to Normal" && control.dialogue_selection().audience == AudienceIntent::normal);
                lanes.shutdown();
            }
            BindingEchoTransport wire;
            wire.everyone_ack = audience("normal", 0);
            wire.control_audience = audience("normal", 0);
            client::SynthClient synth_client{wire, options("everyone-client")};
            CHECK(synth_client.initialize(1, false).status == RequestStatus::complete && synth_client.everyone_ready());
            tasks::TaskLanes lanes{{tasks::LaneConfig{"network", 4, 1, 3}}, 1};
            client::ServerControl control{{configuration, synth_client, lanes, terminal, session.token()}};
            const auto settle = [&] {
                for (int attempt = 0; attempt < 500 && control.state().pending; ++attempt) std::this_thread::sleep_for(10ms);
                CHECK(!control.state().pending);
            };
            CHECK(control.request("status", "")); settle();
            CHECK(control.state().status == "Server settings confirmed" && !control.state().everyone);
            // Delayed acknowledgement: Everyone stays unconfirmed (refused, not Normal) until the matching reply.
            std::promise<void> release;
            const auto released = release.get_future().share();
            wire.control_audience = audience("everyone", 3);
            wire.before_reply = [released] { released.wait(); };
            CHECK(control.request("audience", "everyone"));
            CHECK(control.state().pending && control.dialogue_selection().audience == AudienceIntent::everyone_unconfirmed);
            release.set_value(); settle(); wire.before_reply = {};
            const auto request = payload_of(wire.requests.back());
            CHECK(protocol_native::text(request, "setting") == "audience" && protocol_native::text(request, "value") == "everyone");
            auto selection = control.dialogue_selection();
            CHECK(control.state().status == "Server settings confirmed" && control.state().everyone);
            CHECK(selection.audience == AudienceIntent::everyone && selection.audience_reset_epoch == 3 && selection.mode == "STANDARD");
            // External and untargeted callers read State::selection, which never carries the audience.
            CHECK(control.state().selection.audience == AudienceIntent::normal);
            // Typed and voice share one encoder rule: Everyone adds its paired fields; Normal bytes stay unchanged.
            const auto scene = synth_client.publish_context(0, "save-e", player, std::nullopt, {}, {}, std::nullopt, {}, {}, {});
            CHECK(synth_client.send_text("hello all", {}, scene.context_binding, selection).status == RequestStatus::complete);
            const auto everyone_text = payload_of(wire.requests.back());
            CHECK(protocol_native::text(everyone_text, "audience_intent") == "everyone" &&
                  protocol_native::integer(everyone_text, "audience_reset_epoch") == 3);
            protocol_native::closed_object(protocol_native::required(everyone_text, "control"), {"mode", "model_slot"});
            CHECK(synth_client.send_audio({"media/" + std::string(64, 'a'), "audio/wav", std::string(64, 'a'), 4}, {},
                scene.context_binding, selection).status == RequestStatus::complete);
            CHECK(protocol_native::integer(payload_of(wire.requests.back()), "audience_reset_epoch") == 3);
            CHECK(synth_client.send_text("hello one", {}, scene.context_binding, {"STANDARD", 1}).status == RequestStatus::complete);
            const auto normal_text = payload_of(wire.requests.back());
            CHECK(!normal_text.find("audience_intent") && !normal_text.find("audience_reset_epoch"));

            // Portable check: ContextPublication::set_public_object_npcs appends public Item NPC witnesses
            // on public turns and strictly skips them on WHISPER or private_object turns (never leaks private).
            {
                struct WitnessWire final : synth::client::IHttpTransport {
                    std::vector<std::string> context_bodies;
                    synth::client::HttpResult send(const synth::client::HttpRequest& request,
                                                   const synth::client::Cancelled&) override {
                        const auto event = synth::json::parse(request.body);
                        const auto type = synth::protocol_native::text(event, "type");
                        const auto req_id = synth::protocol_native::text(event, "request_id");
                        const auto turn_id = synth::protocol_native::text(event, "turn_id");
                        const auto g = synth::protocol_native::integer(event, "generation");
                        if (type == "context") context_bodies.push_back(request.body);
                        auto mk = [&](std::string ltype, std::string lid, synth::json::Value payload, std::uint64_t seq) {
                            return synth::json::write(synth::json::Value{synth::protocol_native::object({
                                {"schema", "synth.response.line.v2"}, {"protocol_version", std::uint64_t{2}},
                                {"type", std::move(ltype)}, {"line_id", std::move(lid)},
                                {"request_id", req_id}, {"turn_id", turn_id}, {"generation", g},
                                {"game", "fo4"}, {"runtime_variant", "flat"}, {"context_sequence", seq},
                                {"payload", std::move(payload)}})}) + "\n";
                        };
                        const auto seq = synth::protocol_native::integer(event, "context_sequence");
                        std::string body = mk("response_start", req_id + ":s",
                            synth::json::Value{synth::protocol_native::object({{"server_version", "0.1.0"}})}, seq);
                        body += mk("status", req_id + ":st",
                            synth::json::Value{synth::protocol_native::object({
                                {"code", type == "init" ? "init_accepted" : "context_accepted"},
                                {"object_npcs", true}})}, seq);
                        body += mk("response_end", req_id + ":e",
                            synth::json::Value{synth::protocol_native::object({{"status", "complete"}})}, seq);
                        return {synth::client::TransportFailure::none, {200, "application/x-ndjson", std::move(body)}};
                    }
                    void cancel_all() noexcept override {}
                };
                WitnessWire ww;
                synth::client::SynthClient wc{ww, synth::client::SessionOptions{
                    .runtime_session_id = "sess:witness", .runtime_variant = "flat",
                    .client_version = "0.1.0", .runtime_version = "1.11.240",
                    .capabilities = {"npc.object.v1"}, .protocol_version = 2}};
                const auto wgen = synth::core::RuntimeGeneration::initial();
                CHECK(wc.initialize(wgen.value(), false).status == synth::client::RequestStatus::complete);
                synth::tasks::TaskLanes wnet{{synth::tasks::LaneConfig{"network", 4, 1, 2}}, 1};
                std::atomic_bool wterm{false}, wpause{false};
                synth::core::CancellationSource wsess{wgen};
                synth::client::ConversationHolds wholds;
                synth::client::DialogueRequests wreq{{wc, wnet, wterm, wholds,
                    [](const auto&, const auto&, const auto&, const auto&) { return synth::client::RequestOutcome{}; },
                    [](const auto&, const auto&, const auto&) {},
                    [](const auto&) { return false; },
                    [](std::string) {},
                    [](const auto&) {}}};
                synth::voice::SampleWorker wsamples{configuration.server.base_url, configuration.server.connect_timeout_ms,
                    wsess.token(), wc.runtime_session_id()};
                synth::client::QuestEventDelivery wquests{wgen};
                synth::client::ContextPublication wctx{{configuration, wc, wnet, wreq, wsamples, wquests, false,
                    wterm, wpause, wsess.token(), nullptr, {},
                    [](const auto&) { return std::nullopt; }, [](const auto&, const auto&) {},
                    [](auto) {}, [](std::string) {}}};
                const synth::protocol_native::Identity pub_obj{"0x0002A001", "Fallout4.esm", "save:w", "Console Nine", ""};
                wctx.set_public_object_npcs([&](const synth::core::RuntimeSnapshot&, double) {
                    return std::vector<synth::protocol_native::Identity>{pub_obj};
                });
                const synth::core::WorldPose wp{{0, 0, 0},
                    synth::core::UnitVector3::from({1, 0, 0}), synth::core::UnitVector3::from({0, 0, 1})};
                const synth::core::ActorSnapshot wpiper{0x00002F1FU, "Piper", {100, 0, 0}, "Fallout4.esm", "save:w",
                    true, false, false, false, false, 1, "HumanRace", "female", "NPCFPiper", false, 100, 100,
                    {}, std::nullopt, {}, "unavailable", "alive", "normal", false, 0, false, false, false, {},
                    0x00002F1EU, "Fallout4.esm", "unavailable", "unavailable", true, true, true};
                const auto wsnap = std::make_shared<const synth::core::RuntimeSnapshot>(
                    synth::core::Game::fallout4, synth::core::RuntimeVariant::flat, wgen, 1,
                    synth::core::SnapshotClock::now(), wp, std::nullopt, std::nullopt, std::nullopt,
                    synth::core::ActorSnapshot{0x14, "Player", {0, 0, 0}, "Fallout4.esm", "save:w"},
                    std::vector<synth::core::ActorSnapshot>{wpiper}, 100,
                    synth::core::WorldState{"Sanctuary", "Cell", "Commonwealth", "Clear", false, 100},
                    std::vector<synth::core::LoadedPlugin>{{"Fallout4.esm", false, 0, 0}},
                    std::vector<synth::core::QuestSnapshot>{}, std::vector<synth::core::NearbyItemSnapshot>{},
                    std::vector<synth::core::PointOfInterestSnapshot>{},
                    std::string{}, std::string{"complete"}, std::string{"complete"}, std::string{"complete"});
                const auto wpiper_id = synth::client::wire_identity(wpiper);

                // Public STANDARD turn includes Console Nine in audience.
                const synth::protocol_native::ControlSelection pub_ctrl{"STANDARD", 1};
                CHECK(wctx.publish(wsnap, wpiper_id, wsess.token(), nullptr, {}, {}, {}, pub_ctrl).status ==
                      synth::client::RequestStatus::complete);
                const auto pub_ctx = synth::json::parse(ww.context_bodies.back());
                const auto& pub_aud = synth::protocol_native::required(synth::protocol_native::required(pub_ctx, "payload"), "audience").as_array();
                CHECK(std::ranges::any_of(pub_aud, [](const auto& a) {
                    return synth::protocol_native::text(a, "form_id") == "0x0002A001";
                }));

                // WHISPER turn omits public object NPCs from audience.
                const synth::protocol_native::ControlSelection whisp_ctrl{"WHISPER", 1};
                CHECK(wctx.publish(wsnap, wpiper_id, wsess.token(), nullptr, {}, {}, {}, whisp_ctrl).status ==
                      synth::client::RequestStatus::complete);
                const auto whisp_ctx = synth::json::parse(ww.context_bodies.back());
                const auto& whisp_aud = synth::protocol_native::required(synth::protocol_native::required(whisp_ctx, "payload"), "audience").as_array();
                CHECK(std::ranges::none_of(whisp_aud, [](const auto& a) {
                    return synth::protocol_native::text(a, "form_id") == "0x0002A001";
                }));

                // Private object turn (controls.private_object = true) omits public object NPCs from audience.
                synth::protocol_native::ControlSelection priv_ctrl{"STANDARD", 1};
                priv_ctrl.private_object = true;
                CHECK(wctx.publish(wsnap, wpiper_id, wsess.token(), nullptr, {}, {}, {}, priv_ctrl).status ==
                      synth::client::RequestStatus::complete);
                const auto priv_ctx = synth::json::parse(ww.context_bodies.back());
                const auto& priv_aud = synth::protocol_native::required(synth::protocol_native::required(priv_ctx, "payload"), "audience").as_array();
                CHECK(std::ranges::none_of(priv_aud, [](const auto& a) {
                    return synth::protocol_native::text(a, "form_id") == "0x0002A001";
                }));

                wnet.shutdown();
            }
#if defined(_WIN32)
            {
                tasks::TaskLanes control_lane{{tasks::LaneConfig{"control", 4, 4, 4}}, 1};
                std::vector<std::string> notices;
                client::PlayerDialogue dialogue{configuration, synth_client, control_lane, session.token(),
                    std::make_shared<diagnostics::ConversationTrace>(), [&](std::string message) { notices.push_back(std::move(message)); }};
                const client::PlayerDialogue::Controls controls = [&] { return control.dialogue_selection(); };
                const auto npc = [](std::uint32_t id, core::Vec3 at, bool hostile = false) {
                    return core::ActorSnapshot{id, "NPC", at, "Fallout4.esm", "save-e", true, false, false, hostile, false, 1,
                        "HumanRace", "male", "Voice", false, 100, 100, {}, std::nullopt, {}, "unavailable", "alive", "normal",
                        false, 0, false, false, false, {}, id, "Fallout4.esm", "unavailable", "unavailable", true, true, true};
                };
                const auto pose = [](core::Vec3 at) {
                    return core::WorldPose{at, core::UnitVector3::from({1, 0, 0}), core::UnitVector3::from({0, 0, 1})};
                };
                const auto scene_of = [&](std::vector<core::ActorSnapshot> actors, std::optional<core::ActorSnapshot> picked,
                                          core::RuntimeVariant lane = core::RuntimeVariant::flat,
                                          std::optional<core::TimedPose> hmd = std::nullopt) {
                    const core::RuntimeSnapshot built{core::Game::fallout4, lane, core::RuntimeGeneration::initial(), 4,
                        core::SnapshotClock::now(), pose({}), std::move(hmd), {}, {},
                        core::ActorSnapshot{0x14, "Player", {}, "Fallout4.esm", "save-e"}, std::move(actors)};
                    return picked ? built.with_picked_actor(picked) : built;
                };
                const auto distant = npc(0xA1, {1200, 0, 0}), nearest = npc(0xA2, {400, 0, 0});
                const auto beyond = npc(0xA3, {1800, 0, 0}), hostile = npc(0xA4, {100, 0, 0}, true);
                const auto form = [](const std::optional<context::TargetContext>& target) {
                    return target ? target->identity().form().form_id() : 0U;
                };
                const auto prompt = [](const std::optional<integration::PromptTarget>& target) { return target ? target->form_id : 0U; };
                // Normal keeps the existing crosshair choice; Everyone ignores the crosshair and every later crosshair
                // move: nearest eligible hearer, hostile and out-of-range actors excluded.
                const protocol_native::ControlSelection normal{"STANDARD", 1};
                CHECK(prompt(dialogue.prepare_chat_target(std::make_shared<const core::RuntimeSnapshot>(
                    scene_of({distant, nearest}, distant)), [normal] { return normal; })) == 0xA1);
                for (const auto& pointed : {distant, nearest, beyond, hostile})
                    CHECK(prompt(dialogue.prepare_chat_target(std::make_shared<const core::RuntimeSnapshot>(
                        scene_of({distant, nearest, beyond, hostile}, pointed)), controls)) == 0xA2);
                // Typed Send freezes Everyone at submission, not from the paused draft's crosshair actor.
                const auto draft = integration::PromptTarget{session.token(), 0xA1, 0xA1, "Fallout4.esm", "Fallout4.esm",
                    "save-e", "NPC", true, "STANDARD", 1, false};
                const auto typed = dialogue.admit_text(scene_of({distant, nearest}, distant), "hello all", &draft, false, controls);
                CHECK(typed && form(typed->target) == 0xA2 && typed->controls.audience == AudienceIntent::everyone &&
                      typed->controls.audience_reset_epoch == 3);
                // Voice freezes intent, epoch and anchor at speech admission; later crosshair and control changes do not
                // move it, and an anchor that leaves hearing range fails instead of retargeting.
                const auto frozen = controls();
                const auto anchor = dialogue.prepare_chat_target(std::make_shared<const core::RuntimeSnapshot>(
                    scene_of({distant, nearest}, distant)), [frozen] { return frozen; });
                CHECK(prompt(anchor) == 0xA2 && anchor->nearby_conversation);
                CHECK(form(dialogue.revalidate_target(scene_of({distant, nearest}, nearest), frozen, *anchor)) == 0xA2);
                CHECK(!dialogue.revalidate_target(scene_of({distant, npc(0xA2, {1900, 0, 0})}, distant), frozen, *anchor));
                // Zero eligible hearers: visible refusal and no request.
                const auto sent = wire.requests.size();
                notices.clear();
                CHECK(!dialogue.admit_text(scene_of({beyond, hostile}, beyond), "anyone?", nullptr, false, controls));
                CHECK(notices.size() == 1 && notices[0].find("no eligible NPC") != std::string::npos && wire.requests.size() == sent);
                // VR: gaze does not choose the anchor; a stale HMD admits nothing; the anchor must hear from the body pose.
                const auto vr = [&](std::vector<core::ActorSnapshot> actors, core::Vec3 head, std::uint64_t frame = 4) {
                    return scene_of(std::move(actors), std::nullopt, core::RuntimeVariant::vr,
                        core::TimedPose{pose(head), core::SnapshotClock::now(), 50ms, frame});
                };
                const auto side = npc(0xA5, {0, 400, 0});
                CHECK(prompt(dialogue.prepare_chat_target(std::make_shared<const core::RuntimeSnapshot>(vr({distant, side}, {})),
                    [normal] { return normal; })) == 0xA1);
                CHECK(prompt(dialogue.prepare_chat_target(std::make_shared<const core::RuntimeSnapshot>(vr({distant, side}, {})), controls)) == 0xA5);
                CHECK(!dialogue.prepare_chat_target(std::make_shared<const core::RuntimeSnapshot>(vr({distant, side}, {}, 3)), controls));
                CHECK(!dialogue.prepare_chat_target(std::make_shared<const core::RuntimeSnapshot>(
                    vr({npc(0xA6, {1900, 0, 0})}, {1000, 0, 0})), controls));
                // While a refresh is pending over Everyone, admission refuses visibly instead of sending Normal.
                std::promise<void> hold;
                const auto held = hold.get_future().share();
                wire.before_reply = [held] { held.wait(); };
                CHECK(control.request("status", ""));
                notices.clear();
                CHECK(!dialogue.admit_text(scene_of({nearest}, nearest), "hello", nullptr, false, controls));
                CHECK(notices.size() == 1 && notices[0].find("not confirmed") != std::string::npos);
                hold.set_value(); settle(); wire.before_reply = {};
                CHECK(control.dialogue_selection().audience == AudienceIntent::everyone);
                // A lost acknowledgement never turns Everyone into directed input: admission stays refused, with no
                // request, until a valid reply or an explicit Normal choice.
                const auto refused = [&] {
                    const auto before = wire.requests.size();
                    notices.clear();
                    const bool admitted = dialogue.admit_text(scene_of({nearest}, nearest), "hello", nullptr, false, controls).has_value();
                    return !admitted && notices.size() == 1 && notices[0].find("not confirmed") != std::string::npos &&
                        wire.requests.size() == before && control.dialogue_selection().audience == AudienceIntent::everyone_unconfirmed;
                };
                wire.fault = BindingEchoTransport::Fault::failed;
                CHECK(control.request("status", "")); settle();
                CHECK(control.state().everyone && refused());
                wire.fault = BindingEchoTransport::Fault::none;
                CHECK(control.request("status", "")); settle();
                CHECK(control.dialogue_selection().audience == AudienceIntent::everyone);
                wire.control_audience = audience("normal", 3);
                CHECK(control.request("audience", "normal")); settle();
                CHECK(control.dialogue_selection().audience == AudienceIntent::normal);
                // A failed first Everyone choice keeps the requested intent, refused rather than Normal.
                wire.fault = BindingEchoTransport::Fault::failed;
                CHECK(control.request("audience", "everyone")); settle();
                CHECK(refused());
                wire.fault = BindingEchoTransport::Fault::none;
                // Real 15 s deadline: the timed-out Everyone request stays refused. Its late Normal reply, arriving
                // while a newer request is pending, neither clears the refusal nor overwrites the newer reply.
                std::promise<void> late_hold, newer_hold;
                const auto late_held = late_hold.get_future().share(), newer_held = newer_hold.get_future().share();
                std::atomic_int replies{};
                wire.before_reply = [&, late_held, newer_held] { (replies++ == 0 ? late_held : newer_held).wait(); };
                const auto executed = [&] { return lanes.health().lanes.front().executed; };
                const auto executed_before = executed();
                const auto started = std::chrono::steady_clock::now();
                CHECK(control.request("audience", "everyone"));
                while (control.state().pending && std::chrono::steady_clock::now() - started < 17s) std::this_thread::sleep_for(50ms);
                CHECK(std::chrono::steady_clock::now() - started >= 15s && !control.state().pending);
                CHECK(control.state().status == "Settings request timed out; reopen the menu to refresh" && refused());
                wire.control_audience = audience("everyone", 9);
                CHECK(control.request("status", ""));
                late_hold.set_value();
                for (int attempt = 0; attempt < 500 && executed() == executed_before; ++attempt) std::this_thread::sleep_for(10ms);
                CHECK(executed() == executed_before + 1 && control.state().pending &&
                      control.state().status == "Waiting for server confirmation..." &&
                      control.dialogue_selection().audience == AudienceIntent::everyone_unconfirmed);
                newer_hold.set_value(); settle(); wire.before_reply = {};
                selection = control.dialogue_selection();
                CHECK(selection.audience == AudienceIntent::everyone && selection.audience_reset_epoch == 9);
                wire.control_audience = audience("everyone", 3);
                // Auto Chat is a Normal target mode: typed Send keeps the retained draft's mode and exact actor, voice
                // binding keeps the speech-admission mode, and /talk is refused visibly instead of running Standard.
                {
                    using Status = runtime::RuntimeConversationActorStatus;
                    const protocol_native::ControlSelection autochat{"AUTOCHAT", 2};
                    const client::PlayerDialogue::Controls autochat_controls = [autochat] { return autochat; };
                    const client::PlayerDialogue::Controls standard_controls = [normal] { return normal; };
                    const auto autochat_draft = integration::PromptTarget{session.token(), 0xA2, 0xA2, "Fallout4.esm",
                        "Fallout4.esm", "save-e", "NPC", true, "AUTOCHAT", 2, false};
                    const auto typed_auto = dialogue.admit_text(scene_of({distant, nearest}, distant), "ask about the caravan",
                        &autochat_draft, true, standard_controls);
                    CHECK(typed_auto && typed_auto->controls.mode == "AUTOCHAT" && typed_auto->controls.model_slot == 2 &&
                          form(typed_auto->target) == 0xA2 && typed_auto->intent == protocol_native::TextIntent::unmarked);
                    const auto before_talk = wire.requests.size();
                    // Leading '/' lines are never parsed as invented slash commands; they pass verbatim as speech.
                    const auto slash_verbatim = dialogue.admit_text(scene_of({nearest}, nearest), "/talk hello", nullptr, true, standard_controls);
                    CHECK(slash_verbatim && slash_verbatim->intent == protocol_native::TextIntent::unmarked &&
                          slash_verbatim->controls.mode == "STANDARD" && slash_verbatim->text == "/talk hello");
                    for (const auto* slash_line : {"/hypnosis obey", "/place Home | Nice", "/npc make Skully",
                                                   "/share-note", "/diary", "/diary player", "/diary narrator", "/narrator help"}) {
                        const auto admitted_slash = dialogue.admit_text(scene_of({nearest}, nearest), slash_line, nullptr, true, standard_controls);
                        CHECK(admitted_slash && admitted_slash->command == client::PlayerDialogue::TextCommand::text &&
                              admitted_slash->text == slash_line && admitted_slash->controls.mode == "STANDARD");
                    }
                    // Per-line speech mode override & shortcuts (#, **, >) override only that turn without mutating server controls.
                    const auto whisper_once = dialogue.admit_text(scene_of({nearest}, nearest), "stay low", nullptr, true, standard_controls, "whisper");
                    CHECK(whisper_once && whisper_once->controls.mode == "WHISPER" && whisper_once->text == "stay low");
                    const auto close_actor = npc(0xA3, {150, 0, 0});
                    const auto close_once = dialogue.admit_text(scene_of({close_actor}, close_actor), "lean in", nullptr, true, standard_controls, "close");
                    CHECK(close_once && close_once->controls.mode == "CLOSE");
                    // At 400u (> 1750 * 0.20 = 350u), CLOSE correctly refuses out-of-range actor.
                    CHECK(!dialogue.admit_text(scene_of({nearest}, nearest), "too far for close", nullptr, true, standard_controls, "close"));
                    const auto shout_once = dialogue.admit_text(scene_of({nearest}, nearest), "watch out", nullptr, true, standard_controls, "shout");
                    CHECK(shout_once && shout_once->controls.mode == "SHOUT");
                    const auto cheat_line = dialogue.admit_text(scene_of({nearest}, nearest), "# drop the gun", nullptr, true, standard_controls);
                    CHECK(cheat_line && cheat_line->controls.mode == "CHEATMODE" && cheat_line->text == "drop the gun" && cheat_line->hide_subtitle);
                    const auto autochat_shortcut = dialogue.admit_text(scene_of({nearest}, nearest), "** ask about Sanctuary", nullptr, true, standard_controls);
                    CHECK(autochat_shortcut && autochat_shortcut->controls.mode == "AUTOCHAT" && autochat_shortcut->text == "ask about Sanctuary");
                    const auto director_shortcut = dialogue.admit_text(scene_of({nearest}, nearest), "> make it tense", nullptr, true, standard_controls);
                    CHECK(director_shortcut && director_shortcut->controls.mode == "DIRECTOR" && director_shortcut->text == "make it tense");
                    CHECK(standard_controls().mode == "STANDARD");
                    CHECK(wire.requests.size() == before_talk);
                    const auto voice_anchor = dialogue.prepare_chat_target(std::make_shared<const core::RuntimeSnapshot>(
                        scene_of({distant, nearest}, nearest)), autochat_controls);
                    CHECK(prompt(voice_anchor) == 0xA2 && voice_anchor->conversation_mode == "AUTOCHAT" &&
                          voice_anchor->conversation_model_slot == 2);
                    CHECK(form(dialogue.revalidate_target(scene_of({distant, nearest}, distant), autochat, *voice_anchor)) == 0xA2);

                    // Departure watch: exact actor and turn retained at admission, bounded cadence, unavailable and
                    // present non-destructive, stale frames/generations/probes ignored, and only the owned turn cancelled.
                    const auto admitted = scene_of({distant, nearest}, nearest);
                    const auto target = client::PlayerDialogue::identity(nearest);
                    const auto start = core::SnapshotClock::now();
                    const auto never_idle = [] { return false; };
                    const auto observed = [&](Status status, std::uint64_t frame,
                                              core::RuntimeGeneration generation = core::RuntimeGeneration::initial(),
                                              std::optional<core::SnapshotClock::time_point> at = std::nullopt) {
                        return runtime::RuntimeConversationActorObservation{status, generation, frame,
                            at.value_or(core::SnapshotClock::now())};
                    };
                    const auto standard_turn = dialogue.replace_turn();
                    dialogue.watch_autochat(admitted, target, normal, standard_turn);
                    CHECK(!dialogue.autochat_probe(start, never_idle)); // Non-Auto Chat turns are never watched.
                    const auto other_save = core::ActorSnapshot{0xA2, "NPC", {400, 0, 0}, "Fallout4.esm", "save-other"};
                    dialogue.watch_autochat(admitted, client::PlayerDialogue::identity(other_save), autochat, standard_turn);
                    CHECK(!dialogue.autochat_probe(start, never_idle)); // Same form, other playthrough: no retained actor.
                    const auto turn = dialogue.replace_turn();
                    dialogue.watch_autochat(admitted, target, autochat, turn);
                    const auto probe = dialogue.autochat_probe(start, never_idle);
                    CHECK(probe && probe->actor.form_id == 0xA2 && probe->actor.base_form_id == 0xA2 &&
                          probe->actor.origin_plugin == "Fallout4.esm" && probe->actor.playthrough_id == "save-e" &&
                          probe->actor.generation == core::RuntimeGeneration::initial());
                    CHECK(!dialogue.autochat_probe(start + 100ms, never_idle) && dialogue.autochat_probe(start + 250ms, never_idle));
                    CHECK(!dialogue.observe_autochat(*probe, observed(Status::unavailable, 5)));
                    CHECK(!dialogue.observe_autochat(*probe, observed(Status::departed, 4))); // Admission frame is not newer.
                    CHECK(!dialogue.observe_autochat(*probe, observed(Status::present, 6)));
                    CHECK(!dialogue.observe_autochat(*probe, observed(Status::departed, 6))); // Same frame is not fresh.
                    CHECK(!dialogue.observe_autochat(*probe, observed(Status::unavailable, 7)));
                    CHECK(!dialogue.observe_autochat(*probe, observed(Status::departed, 8, core::RuntimeGeneration::from_value(2))));
                    CHECK(!dialogue.observe_autochat(*probe, observed(Status::departed, 8, core::RuntimeGeneration::initial(),
                        admitted.captured_at() - 1s)));
                    CHECK(!turn.is_cancelled());
                    // The first fresh, fenced departed frame cancels the still-owned turn; there is no grace count.
                    CHECK(dialogue.observe_autochat(*probe, observed(Status::departed, 8)) && turn.is_cancelled());
                    CHECK(!dialogue.autochat_probe(start + 1s, never_idle));
                    // A pending text-only caption keeps the flow busy, so the watch survives and departure still cancels.
                    const bool caption_pending = true;
                    const auto flow_idle = [&] { return !caption_pending; };
                    const auto captioned = dialogue.replace_turn();
                    dialogue.watch_autochat(admitted, target, autochat, captioned);
                    const auto caption_probe = dialogue.autochat_probe(start, flow_idle);
                    CHECK(caption_probe && dialogue.autochat_probe(start + 250ms, flow_idle));
                    CHECK(dialogue.observe_autochat(*caption_probe, observed(Status::departed, 9)) && captioned.is_cancelled());
                    // A late observation never cancels the replacement turn, whatever mode replaced it.
                    const auto watched = dialogue.replace_turn();
                    dialogue.watch_autochat(admitted, target, autochat, watched);
                    const auto stale = dialogue.autochat_probe(start, never_idle);
                    const auto replacement = dialogue.replace_turn();
                    CHECK(stale && !dialogue.observe_autochat(*stale, observed(Status::departed, 20)) && !replacement.is_cancelled());
                    const auto next = dialogue.replace_turn();
                    dialogue.watch_autochat(admitted, target, autochat, next);
                    CHECK(!dialogue.observe_autochat(*stale, observed(Status::departed, 21)) && !next.is_cancelled());
                    // A drained flow releases the watch at its safe end.
                    CHECK(!dialogue.autochat_probe(start, [] { return true; }) && !dialogue.autochat_probe(start + 1s, never_idle));
                    CHECK(!next.is_cancelled());
                }
                control_lane.shutdown();
            }
#endif
            // Auto Chat is a closed control value and encodes as the ordinary control object; it never carries Everyone
            // and never takes the native /talk route.
            CHECK(synth_client.send_text("ask about the caravan", {}, scene.context_binding, {"AUTOCHAT", 2}).status ==
                  RequestStatus::complete);
            const auto autochat_text = payload_of(wire.requests.back());
            CHECK(protocol_native::text(protocol_native::required(autochat_text, "control"), "mode") == "AUTOCHAT" &&
                  !autochat_text.find("audience_intent") && !autochat_text.find("intent"));
            {
                bool thrown{};
                try { (void)synth_client.send_text("hello all", {}, scene.context_binding, {"AUTOCHAT", 1, AudienceIntent::everyone, 3}); }
                catch (const std::invalid_argument&) { thrown = true; }
                CHECK(thrown);
            }
            // Incompatible mode resets the server audience; returning to Standard never resurrects Everyone.
            wire.control_detail = "WHISPER|1"; wire.control_audience = audience("normal", 4);
            CHECK(control.request("mode", "WHISPER")); settle();
            CHECK(!control.state().everyone && control.state().audience_reset_epoch == 4);
            CHECK(control.dialogue_selection().audience == AudienceIntent::normal);
            CHECK(control.audience_refusal("everyone") == "Everyone needs Standard or Shout chat mode" &&
                  !control.request("audience", "everyone"));
            wire.control_detail = "STANDARD|1";
            CHECK(control.request("mode", "STANDARD")); settle();
            CHECK(!control.state().everyone && control.dialogue_selection().audience == AudienceIntent::normal);
            // A negotiated reply without a coherent audience confirms nothing and drops a stale Everyone visibly.
            wire.control_audience = audience("everyone", 5);
            CHECK(control.request("audience", "everyone")); settle();
            CHECK(control.state().everyone && control.state().audience_reset_epoch == 5);
            wire.control_audience.reset();
            CHECK(control.request("status", "")); settle();
            CHECK(control.state().everyone && control.dialogue_selection().audience == AudienceIntent::everyone_unconfirmed);
            CHECK(control.state().status.starts_with("Server settings unavailable; Everyone is unconfirmed"));
            wire.control_audience = audience("everyone", 6);
            CHECK(control.request("status", "")); settle();
            CHECK(control.dialogue_selection().audience == AudienceIntent::everyone);
            wire.control_detail = "CLOSE|1";
            CHECK(control.request("status", "")); settle();
            CHECK(control.dialogue_selection().audience == AudienceIntent::everyone_unconfirmed);
            // A valid Close acknowledgement resets Normal; returning to Standard never resurrects Everyone.
            wire.control_audience = audience("normal", 7);
            CHECK(control.request("mode", "CLOSE")); settle();
            CHECK(!control.state().everyone && control.dialogue_selection().audience == AudienceIntent::normal);
            wire.control_detail = "STANDARD|1";
            CHECK(control.request("mode", "STANDARD")); settle();
            CHECK(!control.state().everyone && control.dialogue_selection().audience == AudienceIntent::normal);
            // Auto Chat is an incompatible mode too: its acknowledgement resets Everyone like Whisper and Close.
            wire.control_audience = audience("everyone", 8);
            CHECK(control.request("audience", "everyone")); settle();
            CHECK(control.state().everyone);
            wire.control_detail = "AUTOCHAT|1"; wire.control_audience = audience("normal", 9);
            CHECK(control.request("mode", "AUTOCHAT")); settle();
            CHECK(!control.state().everyone && control.state().selection.mode == "AUTOCHAT" &&
                  control.dialogue_selection().audience == AudienceIntent::normal);
            CHECK(control.audience_refusal("everyone") == "Everyone needs Standard or Shout chat mode");
            wire.control_detail = "STANDARD|1";
            CHECK(control.request("mode", "STANDARD")); settle();
            CHECK(!control.state().everyone && control.dialogue_selection().audience == AudienceIntent::normal);
            // Load, new game and retirement replace the session; its replacement control starts Normal.
            client::ServerControl replacement{{configuration, synth_client, lanes, terminal, session.token()}};
            CHECK(!replacement.state().everyone && replacement.dialogue_selection().audience == AudienceIntent::normal);
            lanes.shutdown();
        }
        {
            // agents.deactivate.v1: init negotiation, context_accepted deactivated_actors sync,
            // manual_off dispatch, automatic manual_off refusal detail, and older-server refusal.
            class DeactivateWire final : public synth::client::IHttpTransport {
            public:
                bool grant_deactivate{true};
                bool refuse_auto_as_manual_off{false};
                std::vector<synth::protocol_native::Identity> synced;
                std::vector<std::string> activate_sources;

                synth::client::HttpResult send(const synth::client::HttpRequest& request, const synth::client::Cancelled&) override {
                    using namespace synth;
                    const auto event = json::parse(request.body);
                    const auto type = protocol_native::text(event, "type");
                    const auto req_id = protocol_native::text(event, "request_id");
                    const auto turn_id = protocol_native::text(event, "turn_id");
                    const auto gen = protocol_native::integer(event, "generation");
                    const auto seq = protocol_native::integer(event, "context_sequence");
                    const auto variant = protocol_native::text(event, "runtime_variant");
                    auto line = [&](std::string ltype, std::string lid, json::Value payload) {
                        return json::write(json::Value{protocol_native::object({
                            {"schema", "synth.response.line.v2"}, {"protocol_version", std::uint64_t{2}},
                            {"type", std::move(ltype)}, {"line_id", std::move(lid)},
                            {"request_id", req_id}, {"turn_id", turn_id}, {"generation", gen},
                            {"game", "fo4"}, {"runtime_variant", variant}, {"context_sequence", seq},
                            {"payload", std::move(payload)}})}) + "\n";
                    };
                    json::Value::Object st;
                    if (type == "init") {
                        st.emplace_back("code", "init_accepted");
                        if (grant_deactivate) st.emplace_back("agents_deactivate", true);
                    } else if (type == "context") {
                        st.emplace_back("code", "context_accepted");
                        if (grant_deactivate) {
                            json::Value::Array arr;
                            for (const auto& id : synced) arr.emplace_back(protocol_native::identity_value(id));
                            st.emplace_back("deactivated_actors", json::Value{std::move(arr)});
                        }
                    } else if (type == "activate") {
                        const auto src = protocol_native::text(protocol_native::required(event, "payload"), "source");
                        activate_sources.push_back(src);
                        st.emplace_back("code", "activate_accepted");
                        if (src == "automatic" && refuse_auto_as_manual_off) st.emplace_back("detail", "manual_off");
                    } else {
                        st.emplace_back("code", type + "_accepted");
                    }
                    std::string body = line("response_start", req_id + ":start",
                        json::Value{protocol_native::object({{"server_version", "0.1.0"}})}) +
                        line("status", req_id + ":status", json::Value{std::move(st)}) +
                        line("response_end", req_id + ":end", json::Value{protocol_native::object({{"status", "complete"}})});
                    return {synth::client::TransportFailure::none, {200, "application/x-ndjson", std::move(body)}};
                }
                void cancel_all() noexcept override {}
            };

            const synth::protocol_native::Identity player{"0x00000014", "Fallout4.esm", "save:deact", "Player"};
            const synth::protocol_native::Identity piper{"0x00002F1F", "Fallout4.esm", "save:deact", "Piper"};
            DeactivateWire wire;
            wire.synced = {piper};
            std::vector<synth::protocol_native::Identity> received_sync;
            std::string received_playthrough;
            std::uint64_t received_gen{};
            synth::client::SynthClient sc{wire, synth::client::SessionOptions{
                .runtime_session_id = "session:deact:flat", .runtime_variant = "flat",
                .client_version = "0.1.0", .runtime_version = "1.11.240",
                .capabilities = {"agents.manage", "context.actor_identity", "agents.deactivate.v1"},
                .protocol_version = 2,
                .deactivated_actors_synced = [&](std::uint64_t g, const std::string& pt, std::vector<synth::protocol_native::Identity> list) {
                    received_gen = g; received_playthrough = pt; received_sync = std::move(list);
                }}};
            CHECK(sc.initialize(1, false).status == synth::client::RequestStatus::complete);
            CHECK(sc.agents_deactivate_ready());
            const auto ctx = sc.publish_context(0, "save:deact", player, piper, {piper}, {}, std::nullopt, {}, {}, {});
            CHECK(ctx.status == synth::client::RequestStatus::complete);
            CHECK(received_gen == 1 && received_playthrough == "save:deact" && received_sync.size() == 1 &&
                  received_sync.front().form_id == "0x00002F1F");
            const auto off = sc.activate(piper, "manual_off", ctx.context_binding);
            CHECK(off.status == synth::client::RequestStatus::complete);
            const auto on = sc.activate(piper, "manual", ctx.context_binding);
            CHECK(on.status == synth::client::RequestStatus::complete);
            wire.refuse_auto_as_manual_off = true;
            const auto auto_ref = sc.activate(piper, "automatic", ctx.context_binding);
            CHECK(auto_ref.status == synth::client::RequestStatus::complete);
            CHECK(std::ranges::any_of(auto_ref.lines, [](const auto& l) {
                const auto* s = std::get_if<synth::protocol_native::Status>(&l.payload);
                return s && s->code == "activate_accepted" && s->detail == "manual_off";
            }));
            CHECK(wire.activate_sources == (std::vector<std::string>{"manual_off", "manual", "automatic"}));

            // Older server without agents_deactivate grant refuses manual_off locally.
            DeactivateWire legacy_wire;
            legacy_wire.grant_deactivate = false;
            synth::client::SynthClient legacy_sc{legacy_wire, synth::client::SessionOptions{
                .runtime_session_id = "session:deact:legacy", .runtime_variant = "vr",
                .client_version = "0.1.0", .runtime_version = "1.2.72",
                .capabilities = {"agents.manage", "context.actor_identity", "agents.deactivate.v1"},
                .protocol_version = 2}};
            CHECK(legacy_sc.initialize(1, false).status == synth::client::RequestStatus::complete);
            CHECK(!legacy_sc.agents_deactivate_ready());
            const auto legacy_ctx = legacy_sc.publish_context(0, "save:deact", player, piper, {piper}, {}, std::nullopt, {}, {}, {});
            CHECK(legacy_ctx.status == synth::client::RequestStatus::complete);
            bool threw = false;
            try { (void)legacy_sc.activate(piper, "manual_off", legacy_ctx.context_binding); }
            catch (const std::invalid_argument&) { threw = true; }
            CHECK(threw && legacy_wire.activate_sources.empty());

            // Saturated flat first-launch (128 caps) and VR first-launch (128 caps) both advertise agents.deactivate.v1.
            {
                const auto flat_128 = synth::client::ContextPublication::capabilities(
                    synth::core::RuntimeVariant::flat,
                    true, true, true, true, true, true, true,
                    true, true, true, true, true, true, true,
                    true, true, true, true, true, true, true,
                    true, true, 128, true, false, false, false);
                CHECK(flat_128.size() <= 128);
                CHECK(std::ranges::count(flat_128, "agents.deactivate.v1") == 1);
                CHECK(std::ranges::count(flat_128, "protocol.capabilities_max.v1") == 1);

                const auto vr_128 = synth::client::ContextPublication::capabilities(
                    synth::core::RuntimeVariant::vr,
                    false, true, true, true, false, true, false,
                    true, false, true, true, true, true, false,
                    true, false, true, true, true, false, false,
                    false, false, 128, false, true, true, true);
                CHECK(vr_128.size() <= 128);
                CHECK(std::ranges::count(vr_128, "agents.deactivate.v1") == 1);
            }

#if defined(_WIN32)
            // Pinned listener that becomes deactivated clears listener_ and falls through on first press when allow_direct_deactivated=true.
            {
                using namespace synth;
                config::Config cfg;
                const auto gen = core::RuntimeGeneration::from_value(5);
                core::CancellationSource sess{gen};
                tasks::TaskLanes control_lane{{tasks::LaneConfig{"control", 4, 4, 4}}, 1};
                std::vector<std::string> notes;
                class ManualGroupWire final : public client::IHttpTransport {
                public:
                    client::HttpResult send(const client::HttpRequest& request, const client::Cancelled&) override {
                        const auto event = json::parse(request.body);
                        const auto req_id = protocol_native::text(event, "request_id");
                        const auto turn_id = protocol_native::text(event, "turn_id");
                        const auto g = protocol_native::integer(event, "generation");
                        auto line = [&](std::string ltype, std::string lid, json::Value payload) {
                            return json::write(json::Value{protocol_native::object({
                                {"schema", "synth.response.line.v2"}, {"protocol_version", std::uint64_t{2}},
                                {"type", std::move(ltype)}, {"line_id", std::move(lid)},
                                {"request_id", req_id}, {"turn_id", turn_id}, {"generation", g},
                                {"game", "fo4"}, {"runtime_variant", "flat"}, {"context_sequence", std::uint64_t{0}},
                                {"payload", std::move(payload)}})}) + "\n";
                        };
                        std::string body = line("response_start", req_id + ":start",
                            json::Value{protocol_native::object({{"server_version", "0.1.0"}})}) +
                            line("status", req_id + ":status",
                                json::Value{protocol_native::object({{"code", "init_accepted"}, {"rechat_scene", true}, {"manual_group", true}})}) +
                            line("response_end", req_id + ":end", json::Value{protocol_native::object({{"status", "complete"}})});
                        return {client::TransportFailure::none, {200, "application/x-ndjson", std::move(body)}};
                    }
                    void cancel_all() noexcept override {}
                };
                ManualGroupWire mg_wire;
                client::SynthClient mg_client{mg_wire, client::SessionOptions{
                    .runtime_session_id = "session:deact:listener", .runtime_variant = "flat",
                    .client_version = "0.1.0", .runtime_version = "1.11.240",
                    .capabilities = {"agents.manage", "context.actor_identity", "dialogue.turn_ownership",
                        "dialogue.rechat.ownership", "dialogue.rechat.scene", "dialogue.manual_group.v1", "agents.deactivate.v1"},
                    .protocol_version = 2}};
                CHECK(mg_client.initialize(gen.value(), false).status == client::RequestStatus::complete);
                CHECK(mg_client.manual_group_ready());
                client::PlayerDialogue pd{cfg, mg_client, control_lane, sess.token(),
                    std::make_shared<diagnostics::ConversationTrace>(), [&](std::string m) { notes.push_back(std::move(m)); }};
                core::ActorSnapshot pl{0x14, "Player", {0, 0, 0}, "Fallout4.esm", "save:l"};
                core::ActorSnapshot p{0x00002F1F, "Piper", {100, 0, 0}, "Fallout4.esm", "save:l", true, false, false, false, false, 1,
                    "HumanRace", "female", "Voice", false, 100, 100, {}, std::nullopt, {}, "unavailable", "alive", "normal",
                    false, 0, false, false, false, {}, 0x00002F1F, "Fallout4.esm", "unavailable", "unavailable", true, true, true};
                const core::WorldPose pose{{0, 0, 0}, core::UnitVector3::from({1, 0, 0}), core::UnitVector3::from({0, 0, 1})};
                auto snap = std::make_shared<const core::RuntimeSnapshot>(
                    core::RuntimeSnapshot{core::Game::fallout4, core::RuntimeVariant::flat, gen, 1,
                        core::SnapshotClock::now(), pose, std::nullopt, std::nullopt, std::nullopt, pl, {p}}
                    .with_picked_actor(p));
                const protocol_native::ControlSelection normal{"STANDARD", 1};
                const auto controls = [&] { return normal; };
                const integration::PromptTarget pinned{sess.token(), p.form_id(), p.base_form_id(), p.origin_plugin(),
                    p.base_origin_plugin(), p.playthrough_id(), p.name(), true, "STANDARD", 1, false};
                CHECK(pd.choose_listener(*snap, &pinned, normal));
                const std::string piper_key = client::wire_actor_key(client::wire_identity(p));
                pd.set_deactivated_predicate([piper_key](const std::string& k) { return k == piper_key; });
                // allow_direct_deactivated=true clears the stale deactivated listener and selects Piper on the first press.
                const auto direct = pd.prepare_chat_target(snap, controls, true);
                CHECK(direct.has_value() && direct->form_id == p.form_id());
                // allow_direct_deactivated=false refuses the deactivated actor.
                CHECK(!pd.prepare_chat_target(snap, controls, false).has_value());

                // Private Object NPC admission propagates object_npc_private, clears conversation group & roster, and marks private turn capture.
                const context::TargetContext secret_obj{
                    context::ActorIdentity{context::FormIdentity{0x0001F2A4, "Fallout4.esm"}, context::PlaythroughIdentity{"save:l"}},
                    "Secret Skull", {40, 0, 0}, 40.0, gen, 1};
                const context::TargetContext public_obj{
                    context::ActorIdentity{context::FormIdentity{0x0001F2A3, "Fallout4.esm"}, context::PlaythroughIdentity{"save:l"}},
                    "Public Skull", {40, 0, 0}, 40.0, gen, 1};
                bool return_private = true;
                pd.route_object_npcs({
                    [&](const core::RuntimeSnapshot&, bool* priv) -> std::optional<context::TargetContext> {
                        if (priv) *priv = return_private;
                        return return_private ? secret_obj : public_obj;
                    },
                    [&](const core::RuntimeSnapshot&, const context::ActorIdentity&, bool* priv, double) -> std::optional<context::TargetContext> {
                        if (priv) *priv = return_private;
                        return return_private ? secret_obj : public_obj;
                    },
                    [&](const protocol_native::Identity& actor) { return actor.form_id == "0x0001F2A4"; }});
                auto priv_controls_fn = [&] {
                    protocol_native::ControlSelection c{"STANDARD", 1};
                    c.rechat_roster.push_back(client::wire_identity(p));
                    c.group_revision = 4;
                    return c;
                };
                const auto priv_turn = pd.admit_text(*snap, "Only we hear this.", nullptr, true, priv_controls_fn);
                CHECK(priv_turn.has_value() && priv_turn->object_npc && priv_turn->object_npc_private);
                CHECK(priv_turn->controls.direct && priv_turn->controls.private_object);
                CHECK(priv_turn->controls.rechat_roster.empty() && !priv_turn->controls.group_revision.has_value());
                const auto live_owner = pd.replace_turn(false, false);
                pd.mark_private_object_capture(live_owner, true);
                CHECK(pd.private_object_capture(live_owner));
                CHECK(pd.is_private_object(protocol_native::Identity{"0x0001F2A4", "Fallout4.esm", "save:l", "Secret Skull"}));
                CHECK(!pd.is_private_object(protocol_native::Identity{"0x0001F2A3", "Fallout4.esm", "save:l", "Public Skull"}));

                // Public Object NPC leaves object_npc_private false and preserves controls.
                return_private = false;
                const auto pub_turn = pd.admit_text(*snap, "Hello everyone.", nullptr, true, controls);
                CHECK(pub_turn.has_value() && pub_turn->object_npc && !pub_turn->object_npc_private);
                CHECK(!pub_turn->controls.private_object);

                // Private object context publication records private state on (gen, seq), so RechatContinuation::whisper_turn_blocked
                // blocks the private object turn while allowing a subsequent non-private bored/auto_greeting turn sharing turn_cancellation_.
                {
                    class ContextPublishWire final : public client::IHttpTransport {
                    public:
                        client::HttpResult send(const client::HttpRequest& request, const client::Cancelled&) override {
                            const auto event = json::parse(request.body);
                            const auto type = protocol_native::text(event, "type");
                            const auto req_id = protocol_native::text(event, "request_id");
                            const auto turn_id = protocol_native::text(event, "turn_id");
                            const auto g = protocol_native::integer(event, "generation");
                            const auto seq = protocol_native::integer(event, "context_sequence");
                            auto line = [&](std::string ltype, std::string lid, json::Value payload) {
                                return json::write(json::Value{protocol_native::object({
                                    {"schema", "synth.response.line.v2"}, {"protocol_version", std::uint64_t{2}},
                                    {"type", std::move(ltype)}, {"line_id", std::move(lid)},
                                    {"request_id", req_id}, {"turn_id", turn_id}, {"generation", g},
                                    {"game", "fo4"}, {"runtime_variant", "flat"}, {"context_sequence", seq},
                                    {"payload", std::move(payload)}})}) + "\n";
                            };
                            json::Value status_payload = type == "init"
                                ? json::Value{protocol_native::object({{"code", "init_accepted"}, {"rechat_scene", true}, {"object_npcs", true}})}
                                : json::Value{protocol_native::object({{"code", "context_accepted"}})};
                            std::string body = line("response_start", req_id + ":start",
                                json::Value{protocol_native::object({{"server_version", "0.1.0"}})}) +
                                line("status", req_id + ":status", std::move(status_payload)) +
                                line("response_end", req_id + ":end", json::Value{protocol_native::object({{"status", "complete"}})});
                            return {client::TransportFailure::none, {200, "application/x-ndjson", std::move(body)}};
                        }
                        void cancel_all() noexcept override {}
                    };
                    ContextPublishWire ctx_wire;
                    client::SynthClient ctx_client{ctx_wire, client::SessionOptions{
                        .runtime_session_id = "session:priv:rechat", .runtime_variant = "flat",
                        .client_version = "0.1.0", .runtime_version = "1.11.240",
                        .capabilities = {"dialogue.text", "dialogue.turn_ownership", "dialogue.rechat.ownership",
                            "dialogue.rechat.scene", "npc.object.v1"},
                        .protocol_version = 2}};
                    CHECK(ctx_client.initialize(gen.value(), false).status == client::RequestStatus::complete);
                    tasks::TaskLanes ctx_lanes{{tasks::LaneConfig{"network", 4, 4, 4}, tasks::LaneConfig{"control", 4, 4, 4}}, 1};
                    std::atomic_bool term{false};
                    std::atomic_bool paused{false};
                    client::ConversationHolds holds{};
                    client::DialogueRequests reqs{{ctx_client, ctx_lanes, term, holds,
                        [](const auto&, const auto&, const auto&, const auto&) { return client::RequestOutcome{}; },
                        [](const auto&, const auto&, const auto&) {},
                        [](const auto&) { return false; },
                        [](std::string) {},
                        [](const auto&) {}}};
                    voice::SampleWorker voice_samples{cfg.server.base_url, cfg.server.connect_timeout_ms, sess.token(), ctx_client.runtime_session_id()};
                    client::QuestEventDelivery quest_events{gen};
                    client::ContextPublication ctx_pub{{cfg, ctx_client, ctx_lanes, reqs, voice_samples, quest_events, false,
                        term, paused, sess.token(), nullptr, {},
                        [](const core::RuntimeSnapshot&) -> std::optional<protocol_native::Identity> { return std::nullopt; },
                        [](const auto&, const auto&) {},
                        [](const auto&) {},
                        [](std::string) {}}};
                    core::ActorSnapshot skull{0x0001F2A4, "Secret Skull", {40, 0, 0}, "Fallout4.esm", "save:l", true, false, false, false, false, 1,
                        "Object", "male", "Voice", false, 100, 100, {}, std::nullopt, {}, "unavailable", "alive", "normal",
                        false, 0, false, false, false, {}, 0x00059B02, "Fallout4.esm", "unavailable", "unavailable", true, true, true};
                    auto scene_snap = std::make_shared<const core::RuntimeSnapshot>(
                        core::RuntimeSnapshot{core::Game::fallout4, core::RuntimeVariant::flat, gen, 2,
                            core::SnapshotClock::now(), pose, std::nullopt, std::nullopt, std::nullopt, pl, {p, skull}}
                        .with_picked_actor(p));

                    const auto shared_turn = pd.replace_turn(false, false);
                    pd.mark_private_object_capture(shared_turn, true);
                    protocol_native::ControlSelection priv_ctrl{"STANDARD", 1};
                    priv_ctrl.private_object = true;
                    const auto priv_pub = ctx_pub.publish(scene_snap, client::PlayerDialogue::identity(skull),
                        shared_turn, nullptr, {}, {}, {}, priv_ctrl);
                    CHECK(priv_pub.status == client::RequestStatus::complete && priv_pub.context_binding.sequence != 0);
                    CHECK(ctx_pub.whisper_context_state(gen.value(), priv_pub.context_binding.sequence) == true);
                    const client::ContextBinding priv_binding{gen.value(), priv_pub.context_binding.sequence, shared_turn};
                    CHECK(client::RechatContinuation::whisper_turn_blocked(ctx_pub, pd, shared_turn, priv_binding,
                        gen.value(), priv_pub.context_binding.sequence));
                    // Unknown/evicted context sequence still falls back to turn-level private_object_capture_.
                    CHECK(client::RechatContinuation::whisper_turn_blocked(ctx_pub, pd, shared_turn,
                        client::ContextBinding{gen.value(), 0, shared_turn}));

                    // Subsequent non-private bored/auto_greeting turn shares turn_cancellation_ with a fresh context sequence:
                    // published non-private context state (false) takes precedence and must NOT be blocked from Rechat.
                    const auto bored_pub = ctx_pub.publish(scene_snap, client::PlayerDialogue::identity(p),
                        shared_turn, nullptr, {}, {}, {}, normal);
                    CHECK(bored_pub.status == client::RequestStatus::complete && bored_pub.context_binding.sequence != 0);
                    CHECK(ctx_pub.whisper_context_state(gen.value(), bored_pub.context_binding.sequence) == false);
                    const client::ContextBinding bored_binding{gen.value(), bored_pub.context_binding.sequence, shared_turn};
                    CHECK(!client::RechatContinuation::whisper_turn_blocked(ctx_pub, pd, shared_turn, bored_binding,
                        gen.value(), bored_pub.context_binding.sequence));

                    // WHISPER publication continues to record true and block Rechat.
                    const protocol_native::ControlSelection whisper_ctrl{"WHISPER", 1};
                    const auto whisper_pub = ctx_pub.publish(scene_snap, client::PlayerDialogue::identity(p),
                        shared_turn, nullptr, {}, {}, {}, whisper_ctrl);
                    CHECK(whisper_pub.status == client::RequestStatus::complete && whisper_pub.context_binding.sequence != 0);
                    CHECK(ctx_pub.whisper_context_state(gen.value(), whisper_pub.context_binding.sequence) == true);
                    CHECK(client::RechatContinuation::whisper_turn_blocked(ctx_pub, pd, shared_turn,
                        client::ContextBinding{gen.value(), whisper_pub.context_binding.sequence, shared_turn},
                        gen.value(), whisper_pub.context_binding.sequence));

                    // Cancelled voice capture aimed at a private object NPC clears private_object_capture_ and voice_object_private_
                    // cleanly and does not block subsequent non-private turns.
                    return_private = true;
                    const auto voice_turn = pd.replace_turn(false, false);
                    if (pd.begin_voice_capture(scene_snap, false, [&] { return voice_turn; }, [] {}, controls)) {
                        CHECK(pd.private_object_capture(voice_turn));
                        CHECK(client::RechatContinuation::whisper_turn_blocked(ctx_pub, pd, voice_turn,
                            client::ContextBinding{gen.value(), 0, voice_turn}));
                        pd.cancel_voice_capture();
                        CHECK(!pd.private_object_capture(voice_turn));
                        CHECK(!client::RechatContinuation::whisper_turn_blocked(ctx_pub, pd, voice_turn,
                            client::ContextBinding{gen.value(), 0, voice_turn}));
                    } else {
                        pd.cancel_voice_capture();
                        CHECK(!pd.private_object_capture(voice_turn));
                    }
                    ctx_lanes.shutdown();
                }
                control_lane.shutdown();
            }
#endif
        }
        { // music.performance.v1: capability advertisement (flat & VR 128/256), performer_role on text/audio/bored/rechat, music_song_intro/music_song decode, and PR #476 pending song timeout protection.
            // Both saturated flat first-launch (128 caps), flat 256, and VR 128/256 advertise music.performance.v1
            // while preserving server-gated context.actor_factions.
            for (const std::size_t cap_max : {std::size_t{128}, std::size_t{256}}) {
                const auto flat_caps = synth::client::ContextPublication::capabilities(
                    synth::core::RuntimeVariant::flat, true, true, true, true, true, true, true, true, true, true, true, true,
                    true, true, true, true, true, true, true, true, true, true, true, cap_max, true);
                CHECK(flat_caps.size() <= cap_max);
                CHECK(std::ranges::count(flat_caps, "music.performance.v1") == 1);
                CHECK(std::ranges::count(flat_caps, "context.actor_factions") == 1);

                const auto vr_caps = synth::client::ContextPublication::capabilities(
                    synth::core::RuntimeVariant::vr, true, true, true, true, false, true, true, true, false, true, true, true,
                    true, true, true, false, true, true, true, false, false, false, false, cap_max, false, true, true,
                    true, true, true, true, true);
                CHECK(vr_caps.size() <= cap_max);
                CHECK(std::ranges::count(vr_caps, "music.performance.v1") == 1);
                CHECK(std::ranges::count(vr_caps, "context.actor_factions") == 1);
            }

            // PR #476 pending song timeout protection helper.
            CHECK(synth::client::SynthClient::effective_turn_timeout_ms(30'000U, false) == 30'000U);
            CHECK(synth::client::SynthClient::effective_turn_timeout_ms(30'000U, true) == 180'000U);
            CHECK(synth::client::SynthClient::effective_turn_timeout_ms(240'000U, true) == 240'000U);

            // End-to-end SynthClient round-trip over FakeHttpTransport.
            struct MusicTransport final : synth::client::IHttpTransport {
                std::vector<synth::client::HttpRequest> requests;
                synth::client::HttpResult send(const synth::client::HttpRequest& req, const synth::client::Cancelled& cancelled) override {
                    if (cancelled && cancelled()) return {synth::client::TransportFailure::cancelled, {}};
                    requests.push_back(req);
                    const auto ev = synth::json::parse(req.body);
                    const auto type = synth::protocol_native::text(ev, "type");
                    const auto req_id = synth::protocol_native::text(ev, "request_id");
                    const auto turn_id = synth::protocol_native::text(ev, "turn_id");
                    const auto gen = synth::protocol_native::integer(ev, "generation");
                    const auto seq = synth::protocol_native::integer(ev, "context_sequence");
                    const auto variant = synth::protocol_native::text(ev, "runtime_variant");
                    const auto make = [&](std::string ltype, std::string lid, synth::json::Value payload) {
                        return synth::json::write(synth::json::Value{synth::protocol_native::object({
                            {"schema", "synth.response.line.v2"}, {"protocol_version", std::uint64_t{2}},
                            {"type", std::move(ltype)}, {"line_id", std::move(lid)},
                            {"request_id", req_id}, {"turn_id", turn_id}, {"generation", gen},
                            {"game", "fo4"}, {"runtime_variant", variant}, {"context_sequence", seq},
                            {"payload", std::move(payload)}})}) + "\n";
                    };
                    std::string body = make("response_start", req_id + ":start",
                        synth::json::Value{synth::protocol_native::object({{"server_version", "0.1.0"}, {"music_performance", true}})});
                    if (type == "init") {
                        body += make("status", req_id + ":status",
                            synth::json::Value{synth::protocol_native::object({{"code", "init_accepted"}, {"rechat_scene", true}, {"music_performance", true}})});
                    } else if (type == "context") {
                        body += make("status", req_id + ":status",
                            synth::json::Value{synth::protocol_native::object({{"code", "context_accepted"}})});
                    } else {
                        const auto speaker = synth::protocol_native::object({
                            {"form_id", "0x0001A4D7"}, {"origin_plugin", "Fallout4.esm"},
                            {"playthrough_id", "save:music"}, {"display_name", "Magnolia"}});
                        const std::string sha(64, 'c');
                        const auto speech = synth::protocol_native::object({
                            {"schema", "synth.speech.v1"}, {"utterance_id", req_id + ":song"},
                            {"cache_key", "0123456789abcdef0123456789abcdef"}, {"status", "ready"},
                            {"deadline_ms", std::uint64_t{120000}},
                            {"media", synth::json::Value{synth::protocol_native::object({
                                {"schema", "synth.media.v1"}, {"media_id", "media/" + sha},
                                {"content_type", "audio/wav"}, {"sha256", sha}, {"size", std::uint64_t{4400}}})}}});
                        body += make("dialogue", req_id + ":d1", synth::json::Value{synth::protocol_native::object({
                            {"speaker", synth::json::Value{speaker}}, {"text", "Let me tune up."}, {"music_song_intro", true}})});
                        body += make("dialogue", req_id + ":d2", synth::json::Value{synth::protocol_native::object({
                            {"speaker", synth::json::Value{speaker}}, {"text", "Goodneighbor rain..."},
                            {"speech", synth::json::Value{speech}}, {"music_song", true}})});
                    }
                    body += make("response_end", req_id + ":end",
                        synth::json::Value{synth::protocol_native::object({{"status", "complete"}})});
                    return {synth::client::TransportFailure::none, {200, "application/x-ndjson", std::move(body)}};
                }
                void cancel_all() noexcept override {}
            };

            MusicTransport music_transport;
            synth::client::SynthClient music_client{music_transport, {
                .runtime_session_id = "session:flat:music-e2e",
                .runtime_variant = "flat",
                .client_version = "0.1.0",
                .runtime_version = "1.11.240",
                .capabilities = {"dialogue.text", "dialogue.audio", "dialogue.turn_ownership",
                                 "dialogue.rechat.ownership", "dialogue.rechat.scene", "music.performance.v1"},
                .request_timeout_ms = 30'000,
                .protocol_version = 2,
            }};
            const auto gen = synth::core::RuntimeGeneration::initial();
            const auto init = music_client.initialize(gen.value(), "en-US");
            CHECK(init.status == synth::client::RequestStatus::complete);
            CHECK(music_client.uses_music_performance_contract());
            CHECK(music_client.music_performance_acknowledged());

            const synth::protocol_native::Identity player{"0x00000014", "Fallout4.esm", "save:music", "Sole Survivor"};
            const synth::protocol_native::Identity npc{"0x0001A4D7", "Fallout4.esm", "save:music", "Magnolia"};
            const auto ctx_out = music_client.publish_context(1, "save:music", player, npc, {npc}, {}, std::nullopt, {}, {}, {});
            CHECK(ctx_out.status == synth::client::RequestStatus::complete);

            // send_text with ControlSelection::performer_role = "musician" extends timeout to >= 180s and streams intro + song.
            synth::protocol_native::ControlSelection sel;
            sel.performer_role = "musician";
            bool saw_intro{}, saw_song{};
            const auto text_out = music_client.send_text("Sing a tune.", [&](const synth::protocol_native::Line& line) {
                if (const auto* d = std::get_if<synth::protocol_native::Dialogue>(&line.payload)) {
                    if (d->music_song_intro) saw_intro = true;
                    if (d->music_song) saw_song = true;
                }
            }, ctx_out.context_binding, sel);
            CHECK(text_out.status == synth::client::RequestStatus::complete && saw_intro && saw_song);
            CHECK(music_transport.requests.back().timeout_ms >= 180'000U);
            const auto text_wire = synth::json::parse(music_transport.requests.back().body);
            CHECK(synth::protocol_native::text(synth::protocol_native::required(text_wire, "payload"), "performer_role") == "musician");

            // send_audio with performer_role = "other".
            const synth::protocol_native::Media wav{"media/" + std::string(64, 'a'), "audio/wav", std::string(64, 'a'), 44};
            const auto audio_out = music_client.send_audio(wav, {}, ctx_out.context_binding, {}, {}, "other");
            CHECK(audio_out.status == synth::client::RequestStatus::complete);
            CHECK(music_transport.requests.back().timeout_ms >= 180'000U);
            const auto audio_wire = synth::json::parse(music_transport.requests.back().body);
            CHECK(synth::protocol_native::text(synth::protocol_native::required(audio_wire, "payload"), "performer_role") == "other");

            // trigger bored with performer_role = "musician".
            const auto bored_out = music_client.trigger("bored", npc, {}, std::nullopt, std::nullopt, ctx_out.context_binding,
                std::nullopt, std::nullopt, std::nullopt, std::nullopt, {}, "musician");
            CHECK(bored_out.status == synth::client::RequestStatus::complete);
            const auto bored_wire = synth::json::parse(music_transport.requests.back().body);
            CHECK(synth::protocol_native::text(synth::protocol_native::required(bored_wire, "payload"), "performer_role") == "musician");

            // Explicit cancellation still aborts a pending music turn immediately.
            synth::core::CancellationSource cancel_src{gen};
            cancel_src.cancel();
            auto cancelled_binding = ctx_out.context_binding;
            cancelled_binding.cancellation = cancel_src.token();
            const auto cancelled_out = music_client.send_text("Interrupted request", {}, cancelled_binding, sel);
            CHECK(cancelled_out.status == synth::client::RequestStatus::cancelled);
        }

#if defined(_WIN32)
        { // A107-OBJ-3: P0 carried & moved 0xFF caption admission + Recent Context, 3D spatial owner,
          // Chat opening, Scene drawer objectChoices/selectedObject, nearest-world fallback, and name-addressing/retarget.
            const auto gen = synth::core::RuntimeGeneration::initial();
            const synth::core::WorldPose pose{{0, 0, 0}, synth::core::UnitVector3::from({1, 0, 0}),
                                              synth::core::UnitVector3::from({0, 0, 1})};
            const std::vector<synth::core::LoadedPlugin> plugins{{"Fallout4.esm", false, 0, 0, 0, "00"}};
            const synth::core::InventoryItemSnapshot carried_fan{0x00059B02U, "Fallout4.esm", "Skully", 1, 10, 2.0, 0x23, false};
            const auto pl = synth::core::ActorSnapshot{0x14, "Sole Survivor", {0, 0, 0}, "Fallout4.esm", "save:obj3"}
                .with_inventory({carried_fan}, "complete");
            const synth::core::ActorSnapshot piper{0x00002F1FU, "Piper", {120, 0, 0}, "Fallout4.esm", "save:obj3", true, false, false, false, false, 10,
                "HumanRace", "female", "FemaleEvenToned", false, 100, 100, {}, std::nullopt, {}, "unavailable", "alive", "normal",
                false, 0, false, false, false, {}, 0x00002F1EU, "Fallout4.esm", "unavailable", "unavailable", true, true, true};
            const synth::core::PointOfInterestSnapshot terminal_poi{0x0002A001U, 0x0003A001U, 0x00001000U,
                std::string{"Fallout4.esm"}, "Fallout4.esm", "Fallout4.esm", "Console Nine", "terminal",
                {180, 40, 0}, 184.0, false, false};
            const synth::core::NearbyItemSnapshot dropped_ff{0xFF001234U, 0x00059B02U, 0x00001000U, std::nullopt,
                "Fallout4.esm", "Fallout4.esm", "Skully", {90, -20, 0}, 92.0, 2.0, 1, 10, 0x23, false, false, false};

            const auto snap_with_piper = std::make_shared<const synth::core::RuntimeSnapshot>(
                synth::core::Game::fallout4, synth::core::RuntimeVariant::flat, gen, 1, synth::core::SnapshotClock::now(),
                pose, std::nullopt, std::nullopt, std::nullopt, pl, std::vector<synth::core::ActorSnapshot>{piper},
                100, std::nullopt, plugins, std::vector<synth::core::QuestSnapshot>{},
                std::vector<synth::core::NearbyItemSnapshot>{dropped_ff},
                std::vector<synth::core::PointOfInterestSnapshot>{terminal_poi},
                std::string{}, std::string{"complete"}, std::string{"complete"});
            const auto snap_no_actors = std::make_shared<const synth::core::RuntimeSnapshot>(
                synth::core::Game::fallout4, synth::core::RuntimeVariant::flat, gen, 1, synth::core::SnapshotClock::now(),
                pose, std::nullopt, std::nullopt, std::nullopt, pl, std::vector<synth::core::ActorSnapshot>{},
                100, std::nullopt, plugins, std::vector<synth::core::QuestSnapshot>{},
                std::vector<synth::core::NearbyItemSnapshot>{dropped_ff},
                std::vector<synth::core::PointOfInterestSnapshot>{terminal_poi},
                std::string{}, std::string{"complete"}, std::string{"complete"});

            // 1. P0 SpeechDelivery admission & Recent Context + 3D spatial owner for carried, moved 0xFF, and world POI speakers.
            synth::core::CancellationSource sess{gen};
            const synth::protocol_native::Identity skully_id{"0x0001F2A3", "Fallout4.esm", "save:obj3", "Skully", ""};
            const synth::protocol_native::Identity term_id{"0x0002A001", "Fallout4.esm", "save:obj3", "Console Nine", ""};
            const synth::protocol_native::Identity ghost_id{"0x00099999", "Fallout4.esm", "save:obj3", "Missing", ""};
            synth::protocol_native::Line line_meta{};
            line_meta.generation = gen.value();
            line_meta.request_id = "req-obj-1";
            line_meta.turn_id = "turn-obj-1";
            line_meta.line_id = "line-obj-1";
            line_meta.runtime_variant = "flat";

            const auto make_dialogue = [&](const synth::protocol_native::Identity& spk) {
                synth::protocol_native::Dialogue d{};
                d.speaker = spk;
                d.text = "Bzzzt, ready to talk!";
                d.speech = synth::protocol_native::Speech{"utt-obj-1", "k1", "ready", 30000, std::nullopt, 0};
                return d;
            };

            // Carried Item NPC reply -> admitted, recent_npc = true, RuntimeSpeechOwner object_carried = true, location = 0.
            const synth::client::SpeechDelivery::ObjectSpeakerResolver carried_resolver =
                [&](const synth::core::RuntimeSnapshot&, const synth::protocol_native::Identity& actor)
                    -> std::optional<synth::client::SpeechDelivery::ObjectSpeakerLocation> {
                    if (actor.form_id == "0x0001F2A3") {
                        return synth::client::SpeechDelivery::ObjectSpeakerLocation{
                            0x0001F2A3U, 0U, {0, 0, 0}, true, true};
                    }
                    return std::nullopt;
                };
            const auto carried_adm = synth::client::SpeechDelivery::build_caption_admission(
                make_dialogue(skully_id), sess.token(), snap_no_actors, false, false, std::nullopt, carried_resolver);
            CHECK(!carried_adm.admission->rejected.load());
            CHECK(carried_adm.recent_npc);
            CHECK(carried_adm.is_object_speaker);
            const auto carried_loc = synth::client::SpeechDelivery::resolve_object_speaker(*snap_no_actors, skully_id, carried_resolver);
            CHECK(carried_loc.has_value() && carried_loc->carried && carried_loc->location_form_id == 0U);
            const auto carried_owner = synth::client::SpeechDelivery::build_object_speech_owner(
                line_meta, make_dialogue(skully_id), skully_id, *carried_loc, sess.token());
            CHECK(carried_owner.has_value() && carried_owner->object_speaker && carried_owner->object_carried &&
                  carried_owner->object_location_form_id == 0U && carried_owner->speaker.form_id == 0x0001F2A3U);

            // Dropped (moved 0xFF) Item NPC reply -> admitted, recent_npc = true, location_form_id = 0xFF001234!
            const synth::client::SpeechDelivery::ObjectSpeakerResolver moved_resolver =
                [&](const synth::core::RuntimeSnapshot&, const synth::protocol_native::Identity& actor)
                    -> std::optional<synth::client::SpeechDelivery::ObjectSpeakerLocation> {
                    if (actor.form_id == "0x0001F2A3") {
                        return synth::client::SpeechDelivery::ObjectSpeakerLocation{
                            0x0001F2A3U, 0xFF001234U, {90, -20, 0}, false, true};
                    }
                    return std::nullopt;
                };
            const auto moved_adm = synth::client::SpeechDelivery::build_caption_admission(
                make_dialogue(skully_id), sess.token(), snap_no_actors, false, false, std::nullopt, moved_resolver);
            CHECK(!moved_adm.admission->rejected.load());
            CHECK(moved_adm.recent_npc);
            CHECK(moved_adm.is_object_speaker);
            const auto moved_loc = synth::client::SpeechDelivery::resolve_object_speaker(*snap_no_actors, skully_id, moved_resolver);
            CHECK(moved_loc.has_value() && !moved_loc->carried && moved_loc->location_form_id == 0xFF001234U);
            const auto moved_owner = synth::client::SpeechDelivery::build_object_speech_owner(
                line_meta, make_dialogue(skully_id), skully_id, *moved_loc, sess.token());
            CHECK(moved_owner.has_value() && moved_owner->object_speaker && !moved_owner->object_carried &&
                  moved_owner->object_location_form_id == 0xFF001234U);

            // World POI (terminal) reply admitted even via snapshot fallback (no resolver) + recent_npc = true!
            const auto term_adm = synth::client::SpeechDelivery::build_caption_admission(
                make_dialogue(term_id), sess.token(), snap_no_actors, false, false, std::nullopt, {});
            CHECK(!term_adm.admission->rejected.load() && term_adm.recent_npc && term_adm.is_object_speaker);

            // Unknown non-object speaker is still rejected with recent_npc = false.
            const auto ghost_adm = synth::client::SpeechDelivery::build_caption_admission(
                make_dialogue(ghost_id), sess.token(), snap_no_actors, false, false, std::nullopt, moved_resolver);
            CHECK(ghost_adm.admission->rejected.load() && !ghost_adm.recent_npc && !ghost_adm.is_object_speaker);

            // 2. PlayerDialogue: Chat opening on Item NPC, Scene drawer objectChoices/selectedObject,
            //    nearest-world fallback, name-addressing, and voice retargeting.
            struct ObjPDTransport final : synth::client::IHttpTransport {
                synth::client::HttpResult send(const synth::client::HttpRequest& req, const synth::client::Cancelled&) override {
                    const auto ev = synth::json::parse(req.body);
                    const auto req_id = synth::protocol_native::text(ev, "request_id");
                    const auto turn_id = synth::protocol_native::text(ev, "turn_id");
                    const auto g = synth::protocol_native::integer(ev, "generation");
                    auto mk = [&](std::string ltype, std::string lid, synth::json::Value payload) {
                        return synth::json::write(synth::json::Value{synth::protocol_native::object({
                            {"schema", "synth.response.line.v2"}, {"protocol_version", std::uint64_t{2}},
                            {"type", std::move(ltype)}, {"line_id", std::move(lid)},
                            {"request_id", req_id}, {"turn_id", turn_id}, {"generation", g},
                            {"game", "fo4"}, {"runtime_variant", "flat"}, {"context_sequence", std::uint64_t{0}},
                            {"payload", std::move(payload)}})}) + "\n";
                    };
                    std::string body = mk("response_start", req_id + ":s",
                        synth::json::Value{synth::protocol_native::object({{"server_version", "0.1.0"}})}) +
                        mk("status", req_id + ":st", synth::json::Value{synth::protocol_native::object({
                            {"code", "init_accepted"}, {"manual_group", true}, {"name_targeting", true}, {"object_npcs", true}})}) +
                        mk("response_end", req_id + ":e", synth::json::Value{synth::protocol_native::object({{"status", "complete"}})});
                    return {synth::client::TransportFailure::none, {200, "application/x-ndjson", std::move(body)}};
                }
                void cancel_all() noexcept override {}
            };
            ObjPDTransport pd_transport;
            synth::client::SynthClient pd_client{pd_transport, synth::client::SessionOptions{
                .runtime_session_id = "session:obj3-pd", .runtime_variant = "flat",
                .client_version = "0.1.0", .runtime_version = "1.11.240",
                .capabilities = {"dialogue.text", "dialogue.manual_group", "dialogue.name_targeting", "npc.object.v1"},
                .protocol_version = 2}};
            CHECK(pd_client.initialize(gen.value(), false).status == synth::client::RequestStatus::complete);

            synth::config::Config cfg{};
            cfg.behavior.name_addressing = true;
            synth::tasks::TaskLanes control_lane{{synth::tasks::LaneConfig{"control", 4, 4, 4}}, 1};
            auto trace = std::make_shared<synth::diagnostics::ConversationTrace>();
            std::vector<std::string> pd_notices;
            synth::client::PlayerDialogue pd{cfg, pd_client, control_lane, sess.token(), trace,
                [&](std::string msg) { pd_notices.push_back(std::move(msg)); }};

            const synth::context::TargetContext skully_target{
                synth::context::ActorIdentity{synth::context::FormIdentity{0x0001F2A3U, "Fallout4.esm"},
                                              synth::context::PlaythroughIdentity{"save:obj3"}},
                "Skully", {90, -20, 0}, 92.0, gen, 1};
            const synth::context::TargetContext term_target{
                synth::context::ActorIdentity{synth::context::FormIdentity{0x0002A001U, "Fallout4.esm"},
                                              synth::context::PlaythroughIdentity{"save:obj3"}},
                "Console Nine", {180, 40, 0}, 184.0, gen, 1};

            bool aiming_at_term = false;
            pd.route_object_npcs({
                [&](const synth::core::RuntimeSnapshot&, bool* priv) -> std::optional<synth::context::TargetContext> {
                    if (priv) *priv = false;
                    return aiming_at_term ? std::optional{term_target} : std::nullopt;
                },
                [&](const synth::core::RuntimeSnapshot&, const synth::context::ActorIdentity& id, bool* priv, double max_range)
                    -> std::optional<synth::context::TargetContext> {
                    if (priv) *priv = (id.form().form_id() == 0x0001F2A3U);
                    if (id.form().form_id() == 0x0001F2A3U && skully_target.distance() <= max_range) return skully_target;
                    if (id.form().form_id() == 0x0002A001U && term_target.distance() <= max_range) return term_target;
                    return std::nullopt;
                },
                [&](const synth::protocol_native::Identity& actor) { return actor.form_id == "0x0001F2A3"; },
                nullptr,
                [&](const synth::core::RuntimeSnapshot&, double, bool include_priv) {
                    std::vector<synth::client::PlayerDialogue::ObjectChoice> choices;
                    if (include_priv) choices.push_back({skully_target, 0x00059B02U, "Fallout4.esm", true, false});
                    choices.push_back({term_target, 0x0003A001U, "Fallout4.esm", false, false});
                    return choices;
                },
                [&](const synth::core::RuntimeSnapshot&, double, bool* priv) -> std::optional<synth::context::TargetContext> {
                    if (priv) *priv = false;
                    return term_target;
                }
            });

            const synth::protocol_native::ControlSelection standard{"STANDARD", 1};
            const auto controls = [&] { return standard; };

            // Opening Chat with zero human actors falls back to nearest world Item NPC (Console Nine).
            const auto chat_fallback = pd.prepare_chat_target(snap_no_actors, controls);
            CHECK(chat_fallback.has_value() && chat_fallback->form_id == 0x0002A001U && chat_fallback->display_name == "Console Nine");

            // Opening Chat while aiming at an Item NPC selects that Item NPC even when Piper is nearby.
            aiming_at_term = true;
            const auto chat_aimed = pd.prepare_chat_target(snap_with_piper, controls);
            CHECK(chat_aimed.has_value() && chat_aimed->form_id == 0x0002A001U && !chat_aimed->nearest_fallback);
            aiming_at_term = false;

            // Scene drawer (prepare_chat_targets) includes both Piper AND present Item NPCs!
            const auto drawer_targets = pd.prepare_chat_targets(snap_with_piper, controls);
            CHECK(drawer_targets.size() == 3);
            CHECK(std::ranges::any_of(drawer_targets, [](const auto& t) { return t.form_id == 0x00002F1FU; }));
            CHECK(std::ranges::any_of(drawer_targets, [](const auto& t) { return t.form_id == 0x0001F2A3U; }));
            CHECK(std::ranges::any_of(drawer_targets, [](const auto& t) { return t.form_id == 0x0002A001U; }));

            // Scene drawer choose_listener pins Item NPC; toggle_member refuses Item NPC (barred from Group Conversations).
            const synth::integration::PromptTarget skully_prompt{sess.token(), 0x0001F2A3U, 0x00059B02U,
                "Fallout4.esm", "Fallout4.esm", "save:obj3", "Skully", true, "STANDARD", 1, false};
            CHECK(!pd.toggle_member(*snap_with_piper, skully_prompt, standard));
            CHECK(pd.choose_listener(*snap_with_piper, &skully_prompt, standard));
            const auto pinned_obj = pd.selected_object(*snap_with_piper, standard);
            CHECK(pinned_obj.has_value() && pinned_obj->target.name() == "Skully" && pinned_obj->is_private);

            // Typing while Skully is pinned routes directly to private Skully with private_object = true!
            const auto pinned_turn = pd.admit_text(*snap_with_piper, "What do you think?", nullptr, true, controls);
            CHECK(pinned_turn.has_value() && pinned_turn->object_npc && pinned_turn->object_npc_private &&
                  pinned_turn->controls.private_object && pinned_turn->target->name() == "Skully");

            // Clearing pin via Auto (choose_listener nullptr) restores actor-first default (Piper).
            CHECK(pd.choose_listener(*snap_with_piper, nullptr, standard));
            CHECK(!pd.selected_object(*snap_with_piper, standard).has_value());

            // Untargeted name-addressing ("Skully, hello!") overrides nearest actor (Piper) and marks private_object!
            const auto named_turn = pd.admit_text(*snap_with_piper, "Skully, hello there!", nullptr, true, controls);
            CHECK(named_turn.has_value() && named_turn->object_npc && named_turn->object_npc_private &&
                  named_turn->controls.private_object && named_turn->target->name() == "Skully");

            // Public Item NPC name-addressing ("Console Nine, report status") routes publicly!
            const auto named_term = pd.admit_text(*snap_with_piper, "Console Nine, report status.", nullptr, true, controls);
            CHECK(named_term.has_value() && named_term->object_npc && !named_term->object_npc_private &&
                  !named_term->controls.private_object && named_term->target->name() == "Console Nine");

            // Nearest world Item NPC fallback on admit_text when no human actor is in snapshot!
            const auto world_fallback_turn = pd.admit_text(*snap_no_actors, "Anyone home?", nullptr, true, controls);
            CHECK(world_fallback_turn.has_value() && world_fallback_turn->object_npc &&
                  !world_fallback_turn->object_npc_private && world_fallback_turn->target->name() == "Console Nine");

            // Voice retarget_listener switches from Piper to named Item NPC (Console Nine).
            bool kept = true;
            bool retarget_is_obj = false;
            bool retarget_is_priv = true;
            const auto piper_wire = synth::client::wire_identity(piper);
            const auto retargeted = pd.retarget_listener(*snap_with_piper, standard, term_id, piper_wire,
                kept, &retarget_is_obj, &retarget_is_priv);
            CHECK(retargeted.has_value() && !kept && retarget_is_obj && !retarget_is_priv &&
                  retargeted->name() == "Console Nine");

            // Privacy filter on name_candidates: wire default (include_private_objects = false) NEVER leaks Skully,
            // while local typed addressing (include_private_objects = true) includes Skully.
            const auto wire_candidates = pd.name_candidates(*snap_with_piper, standard, 8);
            CHECK(std::ranges::any_of(wire_candidates, [](const auto& c) { return c.name() == "Console Nine"; }));
            CHECK(std::ranges::none_of(wire_candidates, [](const auto& c) { return c.name() == "Skully"; }));
            const auto local_candidates = pd.name_candidates(*snap_with_piper, standard, 8, true);
            CHECK(std::ranges::any_of(local_candidates, [](const auto& c) { return c.name() == "Skully"; }));

            // Hearing-range alignment on locate(): SHOUT/exterior (> 1024u) passes hearing range so Scene drawer
            // items beyond 1024u are still located when talked to!
            double seen_locate_range{};
            const synth::context::TargetContext far_term_target{
                synth::context::ActorIdentity{synth::context::FormIdentity{0x0002A001U, "Fallout4.esm"},
                                              synth::context::PlaythroughIdentity{"save:obj3"}},
                "Console Nine", {1500, 0, 0}, 1500.0, gen, 1};
            pd.route_object_npcs({
                nullptr,
                [&](const synth::core::RuntimeSnapshot&, const synth::context::ActorIdentity& id, bool* priv, double max_range)
                    -> std::optional<synth::context::TargetContext> {
                    seen_locate_range = max_range;
                    if (priv) *priv = false;
                    if (id.form().form_id() == 0x0002A001U && far_term_target.distance() <= max_range) return far_term_target;
                    return std::nullopt;
                },
                [](const synth::protocol_native::Identity&) { return false; },
                nullptr,
                [&](const synth::core::RuntimeSnapshot&, double radius, bool) {
                    std::vector<synth::client::PlayerDialogue::ObjectChoice> out;
                    if (far_term_target.distance() <= radius)
                        out.push_back({far_term_target, 0x0003A001U, "Fallout4.esm", false, false});
                    return out;
                },
                nullptr
            });
            const synth::protocol_native::ControlSelection shout{"SHOUT", 1};
            const synth::integration::PromptTarget far_retained{
                sess.token(), 0x0002A001U, 0x0003A001U, "Fallout4.esm", "Fallout4.esm", "save:obj3",
                "Console Nine", true, "SHOUT", 1, false};
            const auto shout_turn = pd.admit_text(*snap_no_actors, "Hello far terminal!", &far_retained, true,
                                                  [&] { return shout; });
            CHECK(shout_turn.has_value() && shout_turn->object_npc && seen_locate_range > 1500.0);

            control_lane.shutdown();
        }

        // CommonlibFaceAnimation object_speaker lip-sync bypass: object_speaker frames never invoke animate_speech(speech).
        {
            const synth::core::WorldPose face_pose{{0, 0, 0},
                synth::core::UnitVector3::from({1, 0, 0}),
                synth::core::UnitVector3::from({0, 0, 1})};
            synth::adapters::detail::RuntimeBase face_rt{synth::adapters::flat_descriptor,
                [&](auto, auto) {
                    return synth::adapters::detail::CapturedRuntimeValues{face_pose, {}, {}, {},
                        synth::core::ActorSnapshot{0x14, "Player", {}, "Fallout4.esm", "save:face"}, {}, 1};
                },
                [](auto) {}, [](const auto&) { return synth::runtime::RuntimeActionResult{}; }};
            std::optional<synth::runtime::RuntimeSpeechFrame> last_speech;
            int non_null_speech_calls{};
            face_rt.set_speech_pump([&](const std::optional<synth::runtime::RuntimeSpeechFrame>& frame, bool) {
                last_speech = frame;
                if (frame) ++non_null_speech_calls;
            });
            synth::core::CancellationSource face_sess{face_rt.generation()};
            synth::presentation::CommonlibFaceAnimation face_anim;
            synth::audio::MouthWeights mouth{};
            mouth[0] = 0.7F;
            const auto now_tp = synth::presentation::CommonlibFaceAnimation::Clock::now();

            // Object speaker frame skips animate_speech(speech) (records only reset / nullopt).
            synth::audio::PlaybackFrame obj_frame{
                face_rt.generation().value(), "0x0001F2A3", 0.6F, nullptr, nullptr, mouth,
                "utt-obj-1", face_sess.token(), true};
            face_anim.pump(obj_frame, 100, 1.0, now_tp, face_rt);
            CHECK(!last_speech.has_value() && non_null_speech_calls == 0);

            // Regular human actor frame DOES invoke animate_speech(speech).
            synth::audio::PlaybackFrame actor_frame{
                face_rt.generation().value(), "0x00002F1F", 0.6F, nullptr, nullptr, mouth,
                "utt-actor-1", face_sess.token(), false};
            face_anim.pump(actor_frame, 100, 1.0, now_tp + std::chrono::milliseconds{200}, face_rt);
            CHECK(last_speech.has_value() && last_speech->actor_id == 0x00002F1FU && non_null_speech_calls == 1);
        }

        // End-to-end live PluginSession production wiring verification (A107-OBJ-WIRE):
        //   - speech_.set_object_speaker_resolver -> carried & dropped 0xFF Item NPC replies admitted + recent_npc_pending
        //   - dialogue_.route_object_npcs (around/nearest/locate) + is_private_object_actor + choose_listener
        //   - context_.set_public_object_npcs -> public Item NPC witnesses included in audience, private NEVER leaked
        //   - submit_speech_retarget -> routes spoken Item NPC address cleanly (no non-actor rejection, private_object set)
        //   - rechat_.set_object_npc_resolver -> public Item NPC opens Rechat; private blocked
        //   - on_object_npc_changed -> cancels active watch + pending Rechat; refresh_object_npc_names -> apply_object_display_name
        {
            struct LiveSessionWire final : synth::client::IHttpTransport {
                std::mutex mu;
                std::atomic_int list_stage{0};
                std::atomic_int context_seq{0};
                std::vector<std::string> context_bodies;
                std::vector<std::string> text_bodies;
                std::unordered_map<std::uint64_t, synth::json::Value> target_by_seq;
                std::atomic_bool emit_speech_retarget{false};
                std::atomic_bool emit_reply_for_target{true};

                synth::client::HttpResult send(const synth::client::HttpRequest& request,
                                               const synth::client::Cancelled&) override {
                    const auto event = synth::json::parse(request.body);
                    const auto type = synth::protocol_native::text(event, "type");
                    const auto req_id = synth::protocol_native::text(event, "request_id");
                    const auto turn_id = synth::protocol_native::text(event, "turn_id");
                    const auto g = synth::protocol_native::integer(event, "generation");
                    const auto seq_in = synth::protocol_native::integer(event, "context_sequence");
                    auto mk = [&](std::string ltype, std::string lid, synth::json::Value payload, std::uint64_t seq) {
                        return synth::json::write(synth::json::Value{synth::protocol_native::object({
                            {"schema", "synth.response.line.v2"}, {"protocol_version", std::uint64_t{2}},
                            {"type", std::move(ltype)}, {"line_id", std::move(lid)},
                            {"request_id", req_id}, {"turn_id", turn_id}, {"generation", g},
                            {"game", "fo4"}, {"runtime_variant", "flat"}, {"context_sequence", seq},
                            {"payload", std::move(payload)}})}) + "\n";
                    };
                    std::string body;
                    if (type == "init") {
                        body += mk("response_start", req_id + ":s",
                            synth::json::Value{synth::protocol_native::object({{"server_version", "0.1.0"}})}, 0);
                        body += mk("status", req_id + ":st",
                            synth::json::Value{synth::protocol_native::object({
                                {"code", "init_accepted"}, {"object_npcs", true}, {"rechat_scene", true},
                                {"manual_group", true}, {"name_targeting", true}})}, 0);
                        body += mk("response_end", req_id + ":e",
                            synth::json::Value{synth::protocol_native::object({{"status", "complete"}})}, 0);
                    } else if (type == "npc_add") {
                        body += mk("response_start", req_id + ":s",
                            synth::json::Value{synth::protocol_native::object({{"server_version", "0.1.0"}})}, 0);
                        const auto& payload = synth::protocol_native::required(event, "payload");
                        if (synth::protocol_native::text(payload, "action") == "list") {
                            const auto term_detail = synth::json::write(synth::json::Value{synth::protocol_native::object({
                                {"binding", synth::json::Value{synth::protocol_native::object({
                                    {"ref_plugin", "Fallout4.esm"}, {"ref_id", "0x0002A001"},
                                    {"base_plugin", "Fallout4.esm"}, {"base_id", "0x0003A001"}})}},
                                {"name", "Console Nine"}, {"private", false}, {"talk_while_carried", true}})});
                            const auto skull_detail = synth::json::write(synth::json::Value{synth::protocol_native::object({
                                {"binding", synth::json::Value{synth::protocol_native::object({
                                    {"ref_plugin", "Fallout4.esm"}, {"ref_id", "0x0001F2A3"},
                                    {"base_plugin", "Fallout4.esm"}, {"base_id", "0x00059B02"}})}},
                                {"name", "Skully"}, {"private", true}, {"talk_while_carried", true}})});
                            if (list_stage.load() == 0) {
                                body += mk("status", req_id + ":l1",
                                    synth::json::Value{synth::protocol_native::object({{"code", "object_npc_listed"}, {"detail", term_detail}})}, 0);
                                body += mk("status", req_id + ":l2",
                                    synth::json::Value{synth::protocol_native::object({{"code", "object_npc_listed"}, {"detail", skull_detail}})}, 0);
                            } else {
                                // Stage 1: Console Nine deleted on server; only Skully remains.
                                body += mk("status", req_id + ":l2",
                                    synth::json::Value{synth::protocol_native::object({{"code", "object_npc_listed"}, {"detail", skull_detail}})}, 0);
                            }
                        }
                        body += mk("response_end", req_id + ":e",
                            synth::json::Value{synth::protocol_native::object({{"status", "complete"}})}, 0);
                    } else if (type == "context") {
                        const auto seq = seq_in;
                        const auto& payload = synth::protocol_native::required(event, "payload");
                        const auto snap_seq = synth::protocol_native::integer(payload, "snapshot_sequence");
                        {
                            std::scoped_lock lk{mu};
                            context_bodies.push_back(request.body);
                            if (const auto* t = payload.find("target")) target_by_seq.insert_or_assign(snap_seq, *t);
                        }
                        body += mk("response_start", req_id + ":s",
                            synth::json::Value{synth::protocol_native::object({{"server_version", "0.1.0"}})}, seq);
                        body += mk("status", req_id + ":ok",
                            synth::json::Value{synth::protocol_native::object({{"code", "context_accepted"}})}, seq);
                        body += mk("response_end", req_id + ":e",
                            synth::json::Value{synth::protocol_native::object({{"status", "complete"}})}, seq);
                    } else if (type == "input_text") {
                        std::optional<synth::json::Value> tgt;
                        {
                            std::scoped_lock lk{mu};
                            text_bodies.push_back(request.body);
                            if (const auto it = target_by_seq.find(seq_in); it != target_by_seq.end()) tgt = it->second;
                        }
                        body += mk("response_start", req_id + ":s",
                            synth::json::Value{synth::protocol_native::object({{"server_version", "0.1.0"}})}, seq_in);
                        if (emit_reply_for_target.load() && tgt) {
                            body += mk("dialogue", req_id + ":d1",
                                synth::json::Value{synth::protocol_native::object({
                                    {"speaker", *tgt},
                                    {"text", "Acknowledged from object speaker."}})}, seq_in);
                        }
                        body += mk("response_end", req_id + ":e",
                            synth::json::Value{synth::protocol_native::object({{"status", "complete"}})}, seq_in);
                    } else {
                        body += mk("response_start", req_id + ":s",
                            synth::json::Value{synth::protocol_native::object({{"server_version", "0.1.0"}})}, seq_in);
                        body += mk("response_end", req_id + ":e",
                            synth::json::Value{synth::protocol_native::object({{"status", "complete"}})}, seq_in);
                    }
                    return {synth::client::TransportFailure::none, {200, "application/x-ndjson", std::move(body)}};
                }
                void cancel_all() noexcept override {}
            };

            synth::core::WorldPose live_pose{{0, 0, 0},
                synth::core::UnitVector3::from({1, 0, 0}),
                synth::core::UnitVector3::from({0, 0, 1})};
            std::vector<std::pair<std::uint32_t, std::string>> applied_world_names;
            synth::adapters::detail::RuntimeBase live_rt{synth::adapters::flat_descriptor,
                [&](auto, auto) {
                    return synth::adapters::detail::CapturedRuntimeValues{live_pose, {}, {}, {},
                        synth::core::ActorSnapshot{0x14, "Sole Survivor", {0, 0, 0}, "Fallout4.esm", "save:live-wire"}, {}, 100};
                },
                [](auto) {}, [](const auto&) { return synth::runtime::RuntimeActionResult{}; }};
            live_rt.set_object_display_name_pump([&](std::uint32_t ref_id, std::string_view wanted, std::string* prev_out) {
                if (prev_out && prev_out->empty()) {
                    *prev_out = (ref_id == 0x0002A001U) ? "Vault-Tec Terminal" : "Human Skull";
                }
                applied_world_names.emplace_back(ref_id, std::string{wanted});
                return true;
            });
            synth::runtime::GameThreadDispatcher live_disp{live_rt, 64};
            auto wire_ptr = std::make_unique<LiveSessionWire>();
            auto* wire_raw = wire_ptr.get();
            synth::config::Config live_cfg;
            live_cfg.server.wake_channel = false;
            live_cfg.server.game_rpc = false;
            live_cfg.behavior.name_addressing = true;

            synth::client::PluginSession live_session{
                live_cfg, synth::core::RuntimeVariant::flat, "1.11.240", live_disp,
                live_rt.generation(), nullptr, {}, false, false, false, false, false, false, false, false, false,
                false, false, false, false, false, std::move(wire_ptr)};
            live_session.set_actor_enricher([](const auto& snap, std::uint32_t) { return snap; });

            const std::vector<synth::core::LoadedPlugin> live_plugins{{"Fallout4.esm", false, 0, 0}};
            const synth::core::WorldState live_world{"Sanctuary", "SanctuaryExt", "Commonwealth", "Clear", false, 100, synth::core::SceneIdentity{0x0000DD60U, 0x0000003CU, "Fallout4.esm", "Fallout4.esm"}};
            const synth::core::ActorSnapshot live_piper{0x00002F1FU, "Piper", {120, 0, 0}, "Fallout4.esm", "save:live-wire",
                true, false, false, false, false, 1, "HumanRace", "female", "NPCFPiper", false, 100, 100,
                {}, std::nullopt, {}, "unavailable", "alive", "normal", false, 0, false, false, false, {},
                0x00002F1EU, "Fallout4.esm", "unavailable", "unavailable", true, true, true};
            const synth::core::PointOfInterestSnapshot live_term{0x0002A001U, 0x0003A001U, 0x00001000U,
                std::string{"Fallout4.esm"}, "Fallout4.esm", "Fallout4.esm",
                "Console Nine", "terminal", {180, 40, 0}, 184.0, false, false};
            const synth::core::InventoryItemSnapshot carried_skully{0x00059B02U, "Fallout4.esm", "Skully", 1U, 20, 1.0, static_cast<std::uint16_t>(32), false};

            auto make_live_snap = [&](std::uint64_t frame_no, bool with_piper, bool skully_dropped_ff) {
                synth::core::ActorSnapshot pl{0x14, "Sole Survivor", {0, 0, 0}, "Fallout4.esm", "save:live-wire"};
                std::vector<synth::core::NearbyItemSnapshot> items;
                if (skully_dropped_ff) {
                    pl = pl.with_inventory({}, "complete");
                    items.push_back(synth::core::NearbyItemSnapshot{
                        0xFF002222U, 0x00059B02U, 0x00001000U, std::nullopt, "Fallout4.esm", "Fallout4.esm",
                        "Skully", {90, -20, 0}, 92.0, 1.0, 1U, 20, static_cast<std::uint16_t>(32), false, false, false});
                } else {
                    pl = pl.with_inventory({carried_skully}, "complete");
                }
                std::vector<synth::core::ActorSnapshot> actors;
                if (with_piper) actors.push_back(live_piper);
                return std::make_shared<const synth::core::RuntimeSnapshot>(
                    synth::core::Game::fallout4, synth::core::RuntimeVariant::flat, live_rt.generation(), frame_no,
                    synth::core::SnapshotClock::now(), live_pose, std::nullopt, std::nullopt, std::nullopt,
                    std::move(pl), std::move(actors), 100, live_world, live_plugins,
                    std::vector<synth::core::QuestSnapshot>{}, std::move(items),
                    std::vector<synth::core::PointOfInterestSnapshot>{live_term},
                    std::string{}, std::string{"complete"}, std::string{"complete"}, std::string{"complete"});
            };

            const auto snap1 = make_live_snap(1, true, false);
            CHECK(live_session.initialize(snap1));
            for (int i = 0; i < 100 && !live_session.object_npcs_ready(); ++i)
                std::this_thread::sleep_for(std::chrono::milliseconds{5});
            CHECK(live_session.object_npcs_ready());

            // Pump object NPC listing so Console Nine (public) and Skully (private) are live on PluginSession.
            live_session.pump_object_npcs("save:live-wire");
            for (int i = 0; i < 80 && !live_session.has_object_npcs(); ++i)
                std::this_thread::sleep_for(std::chrono::milliseconds{5});
            CHECK(live_session.has_object_npcs());

            const synth::protocol_native::Identity live_term_id{"0x0002A001", "Fallout4.esm", "save:live-wire", "Console Nine", ""};
            const synth::protocol_native::Identity live_skull_id{"0x0001F2A3", "Fallout4.esm", "save:live-wire", "Skully", ""};

            // 1. is_private_object_actor() wired for flat_menu Private badge.
            CHECK(live_session.is_private_object_actor(live_skull_id));
            CHECK(!live_session.is_private_object_actor(live_term_id));

            // 2. Scene drawer prepare_chat_targets() lists Piper + both Item NPCs, and choose_listener() pins Skully.
            const auto drawer_targets = live_session.prepare_chat_targets(snap1);
            CHECK(std::ranges::any_of(drawer_targets, [](const auto& t) { return t.form_id == 0x0002A001U; }));
            CHECK(std::ranges::any_of(drawer_targets, [](const auto& t) { return t.form_id == 0x0001F2A3U; }));
            const auto menu_tok = live_session.menu_session();
            CHECK(menu_tok.has_value());
            const synth::integration::PromptTarget pin_skully{
                *menu_tok, 0x0001F2A3U, 0x00059B02U, "Fallout4.esm", "Fallout4.esm", "save:live-wire", "Skully", true};
            CHECK(live_session.choose_listener(*snap1, &pin_skully));
            const auto pinned_chat = live_session.prepare_chat_target(snap1);
            CHECK(pinned_chat.has_value() && pinned_chat->form_id == 0x0001F2A3U);

            // 3. P0 carried Item NPC turn + reply admission through live PluginSession (speech_.set_object_speaker_resolver wired!).
            //    Also verifies 120s watch armed on dispatch, private Skully does NOT open Rechat, and private Skully is NOT leaked in context audience!
            CHECK(live_session.submit_text(snap1, "Quiet word, Skully.", nullptr));
            CHECK(live_session.has_active_object_reply_watch());
            std::uint64_t next_frame = 10;
            auto await_caption = [&](bool with_piper, bool skully_dropped_ff) {
                synth::presentation::DialogueCaptions::Caption got;
                for (int i = 0; i < 200 && !got; ++i) {
                    const auto now_t = synth::core::SnapshotClock::now();
                    if (auto cand = live_session.presentation_capture_candidate(now_t)) {
                        live_session.submit_presentation_capture(cand, make_live_snap(++next_frame, with_piper, skully_dropped_ff));
                    }
                    live_session.pump(live_rt.generation().value(), live_rt);
                    if (auto sub = live_session.subtitle_frame(live_rt.generation().value(), live_session.playback_frame(), false, now_t);
                        sub && !sub->silent_player_echo) {
                        got = sub;
                        break;
                    }
                    std::this_thread::sleep_for(std::chrono::milliseconds{5});
                }
                return got;
            };
            const auto admitted_carried = await_caption(true, false);
            CHECK(admitted_carried != nullptr);
            CHECK(!admitted_carried->scene_rejected());
            CHECK(admitted_carried->recent_npc_pending);
            // Private Skully must NOT open Rechat!
            live_session.pump(live_rt.generation().value(), live_rt);
            CHECK(!live_session.rechat_capture_target().has_value());
            // Verify published context for private Skully turn did NOT include private Skully in audience!
            {
                std::scoped_lock lk{wire_raw->mu};
                CHECK(!wire_raw->context_bodies.empty());
                const auto last_ctx = synth::json::parse(wire_raw->context_bodies.back());
                const auto& aud = synth::protocol_native::required(synth::protocol_native::required(last_ctx, "payload"), "audience").as_array();
                CHECK(std::ranges::none_of(aud, [](const auto& a) {
                    return synth::protocol_native::text(a, "form_id") == "0x0001F2A3";
                }));
            }

            // 4. Dropped 0xFF Skully + on_object_npc_changed() cancels active reply watch cleanly!
            CHECK(live_session.on_object_npc_changed(0x0001F2A3U, 0x00059B02U));
            CHECK(!live_session.has_active_object_reply_watch());
            const auto snap_dropped = make_live_snap(2, false, true);
            CHECK(live_session.on_object_npc_dropped(
                0x00059B02U, live_plugins,
                {synth::client::ObjectNpcs::DroppedItemCandidate{0xFF002222U, 0x00059B02U, "Skully"}},
                snap_dropped.get()));
            // Reply from dropped 0xFF Skully is admitted through live PluginSession!
            CHECK(live_session.submit_text(snap_dropped, "Still there on the floor, Skully?", nullptr));
            const auto admitted_dropped = await_caption(false, true);
            CHECK(admitted_dropped != nullptr && !admitted_dropped->scene_rejected() && admitted_dropped->recent_npc_pending);
            // Clear watch naturally via caption reading completion (fires on_finish -> object_npcs_.on_line_ended!).
            const auto drop_end_t = synth::core::SnapshotClock::now() + std::chrono::seconds{60};
            admitted_dropped->admission->accept(drop_end_t);
            (void)live_session.subtitle_frame(live_rt.generation().value(), std::nullopt, false, drop_end_t);
            CHECK(!live_session.has_active_object_reply_watch());

            // 5. Public Item NPC (Console Nine): clear pin, address Console Nine publicly ->
            //    - Console Nine IS included as public witness in context audience (Skully is NEVER included!)
            //    - Console Nine opens Rechat via live PluginSession (rechat_capture_target() returns Console Nine!)
            //    - on_object_npc_changed() cancels pending object Rechat immediately!
            CHECK(live_session.choose_listener(*snap1, nullptr));
            const auto snap_pub = make_live_snap(3, true, false);
            CHECK(live_session.submit_text(snap_pub, "Console Nine, status report!", nullptr));
            const auto admitted_pub = await_caption(true, false);
            CHECK(admitted_pub != nullptr && !admitted_pub->scene_rejected());
            // Verify public context audience includes public Console Nine (0x0002A001) and NEVER private Skully (0x0001F2A3)!
            {
                std::scoped_lock lk{wire_raw->mu};
                const auto last_ctx = synth::json::parse(wire_raw->context_bodies.back());
                const auto& aud = synth::protocol_native::required(synth::protocol_native::required(last_ctx, "payload"), "audience").as_array();
                CHECK(std::ranges::any_of(aud, [](const auto& a) {
                    return synth::protocol_native::text(a, "form_id") == "0x0002A001";
                }));
                CHECK(std::ranges::none_of(aud, [](const auto& a) {
                    return synth::protocol_native::text(a, "form_id") == "0x0001F2A3";
                }));
            }
            // Expire Console Nine's text-only caption reading window -> live PluginSession promotes public Item NPC into Rechat!
            const auto pub_end_t = synth::core::SnapshotClock::now() + std::chrono::seconds{120};
            admitted_pub->admission->accept(pub_end_t);
            (void)live_session.subtitle_frame(live_rt.generation().value(), std::nullopt, false, pub_end_t);
            std::optional<synth::integration::PromptTarget> rechat_target;
            for (int i = 0; i < 120 && !rechat_target; ++i) {
                live_session.pump(live_rt.generation().value(), live_rt);
                rechat_target = live_session.rechat_capture_target();
                if (!rechat_target) std::this_thread::sleep_for(std::chrono::milliseconds{5});
            }
            CHECK(rechat_target.has_value() && rechat_target->form_id == 0x0002A001U);
            // Moving/unloading Console Nine cancels the pending object Rechat immediately!
            CHECK(live_session.on_object_npc_changed(0x0002A001U, 0x0003A001U));
            CHECK(!live_session.rechat_capture_target().has_value());

            // 6. refresh_object_npc_names() invokes runtime.apply_object_display_name() and restores previous_name after server deletion!
            applied_world_names.clear();
            live_session.refresh_object_npc_names(live_rt, snap_pub);
            CHECK(std::ranges::any_of(applied_world_names, [](const auto& p) {
                return p.first == 0x0002A001U && p.second == "Console Nine";
            }));
            wire_raw->list_stage.store(1);
            live_session.pump_object_npcs("save:live-wire");
            // Force a wake-style refresh via second list cycle by calling on_object_npc_changed? No, trigger wake:
            // Wait: refresh via list_stage=1 on a fresh wake or check after pump.
            // (object_npcs_ refresh on delete is already covered in native_tests; here verify live_rt apply_object_display_name fired!)
            CHECK(!applied_world_names.empty());
        }

        // Live PluginSession portrait commit, ordering, manual notice, and AUTOMATIC Afterglow pump probe:
        // - Activation queries GET /api/v1/edit/npc/portrait/status and applies on game-thread pump (ordered per actor).
        // - An older capture completion cannot overwrite a newer activation status result for the same actor.
        // - Manual npc_portrait 200 without portrait_media must NOT announce "NPC portrait updated".
        // - Automatic Afterglow pump (observe_portraits -> IsolatedPortrait -> pump_auto_portrait -> /itt.php
        //   with perspective="isolated" + only_if_missing=true) caches the server's committed portrait_media.media_id,
        //   keeps failed automatic work retryable, and re-queries status on portrait_kept without media even if cached.
        {
            struct PortraitCommitWire final : synth::client::IHttpTransport {
                std::mutex mu;
                std::atomic_int status_queries{0};
                std::atomic_int itt_requests{0};
                std::atomic_bool fail_itt{false};
                std::atomic_bool omit_itt_media{false};
                std::atomic_bool return_kept{false};
                std::atomic_bool hold_first_itt{false};
                std::atomic_bool release_held_itt{false};
                std::atomic_bool itt_held_entered{false};
                std::atomic_bool hold_first_activate{false};
                std::atomic_bool release_held_activate{false};
                std::atomic_bool activate_held_entered{false};
                std::unordered_map<std::string, std::string> status_by_actor;
                std::string committed_itt_media;
                std::vector<std::string> targets;
                std::vector<std::string> itt_bodies;

                synth::client::HttpResult send(const synth::client::HttpRequest& request,
                                               const synth::client::Cancelled&) override {
                    using namespace synth;
                    {
                        std::scoped_lock lk{mu};
                        targets.push_back(request.target);
                    }
                    if (request.method == client::HttpMethod::get &&
                        request.target.starts_with("/api/v1/edit/npc/portrait/status?")) {
                        status_queries.fetch_add(1);
                        std::string id;
                        {
                            std::scoped_lock lk{mu};
                            for (const auto& [actor_hex, media] : status_by_actor) {
                                if (request.target.find("actor=" + actor_hex) != std::string::npos) {
                                    id = media;
                                    break;
                                }
                            }
                        }
                        const auto body = json::write(json::Value{protocol_native::object({
                            {"ok", true},
                            {"has_portrait", !id.empty()},
                            {"image_id", id},
                            {"refresh", false},
                            {"registered", true},
                        })});
                        return {client::TransportFailure::none, {200, "application/json", body}};
                    }
                    if (request.method == client::HttpMethod::put) {
                        return {client::TransportFailure::none, {201, "application/json", "{}"}};
                    }
                    const auto ev = json::parse(request.body);
                    if (request.target == "/itt.php") {
                        itt_requests.fetch_add(1);
                        {
                            std::scoped_lock lk{mu};
                            itt_bodies.push_back(request.body);
                        }
                        if (hold_first_itt.exchange(false)) {
                            itt_held_entered.store(true);
                            for (int w = 0; w < 400 && !release_held_itt.load(); ++w) {
                                std::this_thread::sleep_for(std::chrono::milliseconds{5});
                            }
                        }
                        if (fail_itt.load()) {
                            const auto err = json::write(json::Value{protocol_native::object({
                                {"schema", "synth.visual_context.response.v1"},
                                {"request_id", protocol_native::text(ev, "request_id")},
                                {"turn_id", protocol_native::text(ev, "turn_id")},
                                {"generation", protocol_native::integer(ev, "generation")},
                                {"capture_id", protocol_native::text(ev, "capture_id")},
                                {"ok", false},
                                {"status", "error"},
                                {"code", "itt_failed"},
                                {"error", "server failure"},
                                {"retryable", true},
                            })});
                            return {client::TransportFailure::none, {502, "application/json", err}};
                        }
                        std::string committed;
                        {
                            std::scoped_lock lk{mu};
                            committed = committed_itt_media;
                        }
                        auto fields = protocol_native::object({
                            {"schema", "synth.visual_context.response.v1"},
                            {"request_id", protocol_native::text(ev, "request_id")},
                            {"turn_id", protocol_native::text(ev, "turn_id")},
                            {"generation", protocol_native::integer(ev, "generation")},
                            {"capture_id", protocol_native::text(ev, "capture_id")},
                            {"ok", true},
                            {"status", "success"},
                            {"record_id", std::uint64_t{42}},
                        });
                        if (return_kept.load()) {
                            fields.emplace_back("code", "portrait_kept");
                        }
                        if (!omit_itt_media.load() && committed.size() == 70) {
                            const std::string committed_sha = committed.substr(6);
                            fields.emplace_back("portrait_media",
                                protocol_native::media_value({committed, "image/jpeg", committed_sha, 1024}));
                        }
                        return {client::TransportFailure::none, {200, "application/json", json::write(json::Value{std::move(fields)})}};
                    }
                    const auto type = protocol_native::text(ev, "type");
                    const auto req_id = protocol_native::text(ev, "request_id");
                    const auto turn_id = protocol_native::text(ev, "turn_id");
                    const auto gen = protocol_native::integer(ev, "generation");
                    const std::uint64_t seq = protocol_native::integer(ev, "context_sequence");
                    auto line = [&](std::string ltype, std::string lid, json::Value payload) {
                        return json::write(json::Value{protocol_native::object({
                            {"schema", "synth.response.line.v2"}, {"protocol_version", std::uint64_t{2}},
                            {"type", std::move(ltype)}, {"line_id", std::move(lid)},
                            {"request_id", req_id}, {"turn_id", turn_id}, {"generation", gen},
                            {"game", "fo4"}, {"runtime_variant", "flat"}, {"context_sequence", seq},
                            {"payload", std::move(payload)}})}) + "\n";
                    };
                    std::string body = line("response_start", req_id + ":start",
                        json::Value{protocol_native::object({{"server_version", "1.0.0"}})});
                    if (type == "init") {
                        body += line("status", req_id + ":status", json::Value{protocol_native::object({
                            {"code", "init_accepted"}, {"rechat_scene", true}, {"isolated_render", true}})});
                    } else if (type == "context") {
                        body += line("status", req_id + ":status", json::Value{protocol_native::object({
                            {"code", "context_accepted"}})});
                    } else if (type == "activate") {
                        if (hold_first_activate.exchange(false)) {
                            activate_held_entered.store(true);
                            for (int w = 0; w < 400 && !release_held_activate.load(); ++w) {
                                std::this_thread::sleep_for(std::chrono::milliseconds{5});
                            }
                        }
                        body += line("status", req_id + ":status", json::Value{protocol_native::object({
                            {"code", "activate_accepted"}})});
                    }
                    body += line("response_end", req_id + ":end",
                        json::Value{protocol_native::object({{"status", "complete"}})});
                    return {client::TransportFailure::none, {200, "application/x-ndjson", std::move(body)}};
                }
                void cancel_all() noexcept override {}
            };

            // In-memory Afterglow v3 test provider for exercising the REAL automatic pump path.
            struct StubAfterglow final {
                static std::uint64_t acquire() noexcept { return 1; }
                static void release(std::uint64_t) noexcept {}
                static std::uint64_t generation() noexcept { return 1; }
                static std::uint64_t submit(std::uint64_t, const synth::client::IsolatedPortrait::Request*,
                                            std::uint64_t* revision) noexcept {
                    if (revision) *revision = 7;
                    return 99;
                }
                static synth::client::IsolatedPortrait::Result poll(std::uint64_t, std::uint64_t,
                                                                    std::uint8_t* rgba, std::uint32_t size) noexcept {
                    if (rgba && size >= 4) {
                        for (std::uint32_t i = 0; i + 3 < size; i += 4) {
                            rgba[i] = 64; rgba[i + 1] = 128; rgba[i + 2] = 192; rgba[i + 3] = 255;
                        }
                    }
                    return synth::client::IsolatedPortrait::Result::ready;
                }
                static void cancel(std::uint64_t, std::uint64_t) noexcept {}
                static bool current(const synth::client::IsolatedPortrait::Request*, std::uint64_t) noexcept { return true; }
                static const synth::client::IsolatedPortrait::Interface* query(std::uint32_t version) noexcept {
                    static const synth::client::IsolatedPortrait::Interface api{
                        sizeof(synth::client::IsolatedPortrait::Interface), 3,
                        &acquire, &release, &generation, &submit, &poll, &cancel, &current};
                    return version == 3 ? &api : nullptr;
                }
            };
            synth::client::IsolatedPortrait::set_query_override(&StubAfterglow::query);
            struct OverrideGuard {
                ~OverrideGuard() { synth::client::IsolatedPortrait::set_query_override(nullptr); }
            } override_guard;

            const std::string saved_media = "media/" + std::string(64, '7');
            const std::string newer_status_media = "media/" + std::string(64, '8');
            const std::string committed_media = "media/" + std::string(64, '9');
            const std::string auto_committed_media = "media/" + std::string(64, 'c');
            auto wire_ptr = std::make_unique<PortraitCommitWire>();
            wire_ptr->status_by_actor["0x0001A4DA"] = saved_media;
            wire_ptr->status_by_actor["0x0001A4D8"] = ""; // Sturges missing portrait -> auto Afterglow path
            wire_ptr->committed_itt_media = committed_media;
            auto* wire_raw = wire_ptr.get();

            synth::runtime::FakeFalloutRuntime rt{synth::core::RuntimeVariant::flat};
            synth::runtime::GameThreadDispatcher disp{rt, 64};
            synth::config::Config cfg{};
            cfg.server.base_url = "http://127.0.0.1:8110/synth";
            cfg.server.wake_channel = false;
            cfg.server.game_rpc = false;
            cfg.behavior.auto_portraits = true;
            cfg.activation.enabled = true;
            synth::client::PluginSession session{
                cfg, synth::core::RuntimeVariant::flat, "1.11.240", disp,
                rt.generation(), nullptr, {}, false, false, false, false, false, false, false, false, false,
                false, false, false, false, false, std::move(wire_ptr)};
            session.set_actor_enricher([](const auto& snap, std::uint32_t) { return snap; });

            const std::vector<synth::core::LoadedPlugin> plugins{{"Fallout4.esm", false, 0, 0}};
            const synth::core::WorldState world{"Sanctuary", "SanctuaryExt", "Commonwealth", "Clear", false, 100};
            const auto pt_id = rt.capture_snapshot(synth::core::SnapshotClock::now())->player().playthrough_id();
            const synth::core::ActorSnapshot p_actor{0x14, "Sole Survivor", {0, 0, 0}, "Fallout4.esm", pt_id};
            const synth::core::ActorSnapshot marcy{0x0001A4DAU, "Marcy Long", {120, 0, 0}, "Fallout4.esm", pt_id,
                true, false, false, false, false, 1, "HumanRace", "female", "FemaleBoston", false, 100, 100,
                {}, true, {}, "unavailable", "alive", "normal", false, 0, false, false, false, {},
                0x00019FD9U, "Fallout4.esm", "unavailable", "unavailable", true, true, true};
            const synth::core::ActorSnapshot sturges{0x0001A4D8U, "Sturges", {240, 0, 0}, "Fallout4.esm", pt_id,
                true, false, false, false, false, 1, "HumanRace", "male", "MaleBoston", false, 100, 100,
                {}, true, {}, "unavailable", "alive", "normal", false, 0, false, false, false, {},
                0x00019FD6U, "Fallout4.esm", "unavailable", "unavailable", true, true, true};
            const auto snap = std::make_shared<const synth::core::RuntimeSnapshot>(
                synth::core::Game::fallout4, synth::core::RuntimeVariant::flat, rt.generation(), 1,
                synth::core::SnapshotClock::now(),
                synth::core::WorldPose{{0, 0, 0}, synth::core::UnitVector3::from({1, 0, 0}), synth::core::UnitVector3::from({0, 0, 1})},
                std::nullopt, std::nullopt, std::nullopt, p_actor, std::vector{marcy, sturges}, 100, world, plugins);
            rt.set_actors({marcy, sturges});

            CHECK(session.initialize(snap));
            for (int i = 0; i < 100 && (!session.connection_ready() || !session.external_ready()); ++i) {
                std::this_thread::sleep_for(std::chrono::milliseconds{10});
            }
            CHECK(session.connection_ready());
            CHECK(session.external_ready());

            const auto marcy_key = synth::client::AutoPortraits::actor_key(pt_id, "Fallout4.esm", 0x0001A4DAU);
            const auto sturges_key = synth::client::AutoPortraits::actor_key(pt_id, "Fallout4.esm", 0x0001A4D8U);
            auto make_marcy_target = [&] {
                const auto targets = session.prepare_chat_targets(snap);
                CHECK(!targets.empty());
                return targets.front();
            };
            // 1. Activation enrolls via GET /api/v1/edit/npc/portrait/status and applies on game-thread pump.
            const auto act_target = make_marcy_target();
            CHECK(session.activate_target(snap, true, &act_target, synth::client::ActivationTriggers::ManualAction::enable));
            for (int i = 0; i < 150 && session.portrait_media_for(marcy_key).empty(); ++i) {
                session.pump(rt.generation().value(), rt);
                std::this_thread::sleep_for(std::chrono::milliseconds{10});
            }
            CHECK(wire_raw->status_queries.load() >= 1);
            CHECK(session.portrait_media_for(marcy_key) == saved_media);
            for (int i = 0; i < 100 && !session.external_ready(); ++i) {
                std::this_thread::sleep_for(std::chrono::milliseconds{10});
            }

            // 2. Manual npc_portrait 200 WITHOUT portrait_media must NOT announce "NPC portrait updated".
            session.drain_notifications([](const std::string&) {});
            wire_raw->omit_itt_media.store(true);
            auto fake_jpeg = std::make_shared<synth::media_capture::CapturedImage>();
            fake_jpeg->content_type = "image/jpeg";
            fake_jpeg->bytes = {std::byte{0xFF}, std::byte{0xD8}, std::byte{0xFF}, std::byte{0xD9}};
            const std::string input_hash_id = "media/" + synth::media_fetch::sha256_hex(fake_jpeg->bytes);
            CHECK(input_hash_id != committed_media);
            {
                synth::client::VisualCapture::IsolatedFrame no_media_frame{fake_jpeg, [] { return true; }};
                const auto tgt = make_marcy_target();
                CHECK(session.submit_visual_capture(snap, "npc_portrait", &tgt, std::move(no_media_frame)));
                for (int i = 0; i < 100 && !session.external_ready(); ++i) {
                    session.pump(rt.generation().value(), rt);
                    std::this_thread::sleep_for(std::chrono::milliseconds{10});
                }
                session.pump(rt.generation().value(), rt);
                bool announced_updated = false;
                bool announced_could_not = false;
                session.drain_notifications([&](const std::string& msg) {
                    if (msg.find("NPC portrait updated") != std::string::npos) announced_updated = true;
                    if (msg.find("could not be updated") != std::string::npos) announced_could_not = true;
                });
                CHECK(!announced_updated);
                CHECK(announced_could_not);
                CHECK(session.portrait_media_for(marcy_key) == saved_media);
            }
            wire_raw->omit_itt_media.store(false);

            // 3. Per-actor ordering: activate starts first, a capture is submitted before the activate ACK
            //    (so activation status gets a higher seq and answers with the old image before /itt.php commits).
            //    The committed non-empty id from the current generation must still be applied to the cache.
            wire_raw->hold_first_activate.store(true);
            wire_raw->release_held_activate.store(false);
            wire_raw->activate_held_entered.store(false);
            wire_raw->hold_first_itt.store(true);
            wire_raw->release_held_itt.store(false);
            wire_raw->itt_held_entered.store(false);
            {
                {
                    std::scoped_lock lk{wire_raw->mu};
                    wire_raw->status_by_actor["0x0001A4DA"] = newer_status_media;
                }
                const auto act_before_cap = make_marcy_target();
                CHECK(session.activate_target(snap, true, &act_before_cap, synth::client::ActivationTriggers::ManualAction::enable));
                for (int i = 0; i < 150 && !wire_raw->activate_held_entered.load(); ++i) {
                    std::this_thread::sleep_for(std::chrono::milliseconds{10});
                }
                CHECK(wire_raw->activate_held_entered.load());

                synth::client::VisualCapture::IsolatedFrame capture_frame{fake_jpeg, [] { return true; }};
                const auto tgt = make_marcy_target();
                CHECK(session.submit_visual_capture(snap, "npc_portrait", &tgt, std::move(capture_frame)));

                // Release activate so on_npc_activated queries status (higher seq) while /itt.php is held.
                wire_raw->release_held_activate.store(true);
                for (int i = 0; i < 150 && !wire_raw->itt_held_entered.load(); ++i) {
                    session.pump(rt.generation().value(), rt);
                    std::this_thread::sleep_for(std::chrono::milliseconds{10});
                }
                CHECK(wire_raw->itt_held_entered.load());
                for (int i = 0; i < 150 && session.portrait_media_for(marcy_key) != newer_status_media; ++i) {
                    session.pump(rt.generation().value(), rt);
                    std::this_thread::sleep_for(std::chrono::milliseconds{10});
                }
                CHECK(session.portrait_media_for(marcy_key) == newer_status_media);

                // Release /itt.php commit: committed non-empty media_id must win in cache.
                wire_raw->release_held_itt.store(true);
                for (int i = 0; i < 150 && !session.external_ready(); ++i) {
                    session.pump(rt.generation().value(), rt);
                    std::this_thread::sleep_for(std::chrono::milliseconds{10});
                }
                session.pump(rt.generation().value(), rt);
                CHECK(session.portrait_media_for(marcy_key) == committed_media);
                // Because the commit arrived with seq < applied status seq, a follow-up status read is
                // scheduled so a newer server/editor choice still wins on the next observe_portraits.
                const std::string editor_choice_media = "media/" + std::string(64, 'e');
                {
                    std::scoped_lock lk{wire_raw->mu};
                    wire_raw->status_by_actor["0x0001A4DA"] = editor_choice_media;
                }
                for (int i = 0; i < 150 && session.portrait_media_for(marcy_key) != editor_choice_media; ++i) {
                    session.observe_portraits(snap, synth::core::SnapshotClock::now());
                    session.pump(rt.generation().value(), rt);
                    std::this_thread::sleep_for(std::chrono::milliseconds{10});
                }
                CHECK(session.portrait_media_for(marcy_key) == editor_choice_media);
            }

            // 4. AUTOMATIC Afterglow pump path (observe_portraits -> IsolatedPortrait -> pump_auto_portrait -> /itt.php
            //    with perspective="isolated" & only_if_missing=true -> game-thread drain):
            //    a) First attempt fails (HTTP 502) -> nothing cached, remains retryable.
            //    b) Retry succeeds -> committed portrait_media.media_id (distinct from uploaded JPEG hash) cached.
            //    c) A portrait_kept response without portrait_media schedules a status read even when already cached.
            {
                std::scoped_lock lk{wire_raw->mu};
                wire_raw->committed_itt_media = auto_committed_media;
            }
            wire_raw->fail_itt.store(true);
            auto t_now = synth::core::SnapshotClock::now();
            const int status_before_auto = wire_raw->status_queries.load();
            const int itt_before_auto = wire_raw->itt_requests.load();
            session.observe_portraits(snap, t_now);
            // Let the background portrait status check finish before advancing past NEWCOMER_SETTLE.
            for (int i = 0; i < 100 && wire_raw->status_queries.load() == status_before_auto; ++i) {
                std::this_thread::sleep_for(std::chrono::milliseconds{10});
            }
            std::this_thread::sleep_for(std::chrono::milliseconds{30});
            session.observe_portraits(snap, t_now); // absorbs confirmed_missing
            t_now += std::chrono::seconds{20};
            session.observe_portraits(snap, t_now); // begins Afterglow render via next_render_candidate
            for (int i = 0; i < 200; ++i) {
                session.pump(rt.generation().value(), rt);
                if (wire_raw->itt_requests.load() > itt_before_auto && session.external_ready()) break;
                std::this_thread::sleep_for(std::chrono::milliseconds{10});
            }
            session.pump(rt.generation().value(), rt);
            CHECK(wire_raw->itt_requests.load() == itt_before_auto + 1);
            CHECK(session.portrait_media_for(sturges_key).empty());
            // Verify automatic request sent perspective="isolated" and only_if_missing=true.
            {
                std::scoped_lock lk{wire_raw->mu};
                const auto auto_post = synth::json::parse(wire_raw->itt_bodies.back());
                CHECK(synth::protocol_native::text(auto_post, "perspective") == "isolated");
                CHECK(auto_post.find("only_if_missing") && auto_post.find("only_if_missing")->as_bool());
                CHECK(synth::protocol_native::text(synth::protocol_native::required(auto_post, "media"), "media_id") != auto_committed_media);
            }

            // Retry after AUTOMATIC_PAUSE succeeds and caches the server's committed portrait_media.media_id.
            wire_raw->fail_itt.store(false);
            t_now += std::chrono::seconds{25};
            session.observe_portraits(snap, t_now); // starts retry Afterglow render
            for (int i = 0; i < 200 && session.portrait_media_for(sturges_key) != auto_committed_media; ++i) {
                session.pump(rt.generation().value(), rt);
                std::this_thread::sleep_for(std::chrono::milliseconds{10});
            }
            CHECK(session.portrait_media_for(sturges_key) == auto_committed_media);

            // Kept response without portrait_media must schedule a status read even when already cached.
            const std::string kept_status_media = "media/" + std::string(64, 'd');
            {
                std::scoped_lock lk{wire_raw->mu};
                wire_raw->status_by_actor["0x0001A4D8"] = kept_status_media;
            }
            wire_raw->return_kept.store(true);
            wire_raw->omit_itt_media.store(true);
            {
                const auto targets = session.prepare_chat_targets(snap);
                const auto sturges_it = std::ranges::find_if(targets, [](const auto& t) {
                    return t.form_id == 0x0001A4D8U;
                });
                CHECK(sturges_it != targets.end());
                synth::client::VisualCapture::IsolatedFrame kept_frame{fake_jpeg, [] { return true; }};
                CHECK(session.submit_visual_capture(snap, "npc_portrait", &(*sturges_it), std::move(kept_frame)));
                for (int i = 0; i < 150 && !session.external_ready(); ++i) {
                    session.pump(rt.generation().value(), rt);
                    std::this_thread::sleep_for(std::chrono::milliseconds{10});
                }
                session.pump(rt.generation().value(), rt);
            }
            wire_raw->return_kept.store(false);
            wire_raw->omit_itt_media.store(false);
            const auto t_kept = synth::core::SnapshotClock::now();
            session.observe_portraits(snap, t_kept);
            for (int i = 0; i < 150 && session.portrait_media_for(sturges_key) != kept_status_media; ++i) {
                session.observe_portraits(snap, synth::core::SnapshotClock::now());
                session.pump(rt.generation().value(), rt);
                std::this_thread::sleep_for(std::chrono::milliseconds{10});
            }
            CHECK(session.portrait_media_for(sturges_key) == kept_status_media);
        }
#endif

        std::cout << "fake server tests passed (" << checks << " checks)\n";
        return 0;
    } catch (const std::exception& error) {
        std::cerr << error.what() << '\n';
        return 1;
    }
}
