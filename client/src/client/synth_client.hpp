#pragma once

#include "features/diary/DiaryPage.h"
#include "features/settings/KnownNpcDirectory.h"

#include "client/conversation_continuity.hpp"
#include "net/http.hpp"
#if !defined(SYNTH_WITH_F4SEVR)
#include "features/settings/StarSession.h"
#endif
#include "features/speech/FillerTurn.h"
#include "features/chat/ChatPanel.h"
#include "core/cancellation.hpp"
#include "protocol/v1_codec.hpp"
#include "protocol/recent_history.hpp"
#include "protocol/item_describe_codec.hpp"
#include "protocol/player_menu_voice_codec.hpp"
#include "protocol/silent_line_codec.hpp"
#include "net/notify_wake.hpp"
#include "features/plugins/PluginActions.h"

#include <algorithm>
#include <array>
#include <atomic>
#include <cctype>
#include <chrono>
#include <cstdint>
#include <cstring>
#include <charconv>
#include <functional>
#include <memory>
#include <mutex>
#include <optional>
#include <stdexcept>
#include <string>
#include <string_view>
#include <thread>
#include <utility>
#include <unordered_set>
#include <vector>

namespace synth::client {

using ReplyObserver = std::function<core::CancellationToken(const protocol_native::Line&)>;

struct SessionOptions final {
    std::string runtime_session_id;
    std::string runtime_variant;
    std::string client_version;
    std::string runtime_version;
    std::string locale{"en-US"};
    std::vector<std::string> capabilities;
    std::uint32_t request_timeout_ms{120'000};
    std::size_t maximum_response_bytes{4U * 1024U * 1024U};
    std::uint64_t protocol_version{1};
    // Called with the acknowledged wake-up port after an init, and with 0 when the session no longer has one.
    std::function<void(std::uint16_t)> notify_wake_changed;
    // Called after an init with the game RPC token the server granted, or an empty string when it granted none.
    std::function<void(const std::string&)> rpc_game_changed;
    // Publish the init grant or revoke it on failed init, reconnect and retirement.
    std::function<void(std::uint64_t, std::optional<protocol_native::SpectatorGrant>)> spectator_changed;
    // Called after an init with the capability limit the server advertised (256) or 128 when it did not, so the next session
    // lists no more than this server accepts. Not called for a short list that never reached the server.
    std::function<void(std::size_t)> capabilities_max_changed;
    // agents.deactivate.v1: called after an accepted context carries the playthrough's deactivated actor identities.
    std::function<void(std::uint64_t, const std::string&, std::vector<protocol_native::Identity>)> deactivated_actors_synced;
    std::function<ReplyObserver(const core::CancellationToken&)> begin_reply;
    std::function<void(std::shared_ptr<FillerTurn>)> submit_filler{};
    // Called outside locks when batched outbox acknowledgements are ready to flush on a background worker.
    std::function<void()> acknowledgements_due{};
};

// Immutable acknowledgement owned by a turn, never inferred from the latest client state.
struct ContextBinding final {
    std::uint64_t generation{};
    std::uint64_t sequence{};
    core::CancellationToken cancellation;
    std::string turn_id;
    std::string context_request_id;
    // Streaming admission requires an owner-scoped rollback of pending speech.
    std::function<void()> invalidate_response;
    // The turn owner `cancellation` descends from: the same token, unless Spectator gave the reply its own child (SpectatorSync).
    core::CancellationToken owner;
};

struct InterruptedTurn final {
    std::string context_request_id;
    std::uint64_t generation{};
    core::CancellationToken cancellation;
};

enum class RequestStatus : unsigned char {
    complete,
    cancelled,
    transport_failure,
    http_failure,
    server_failure,
    malformed_response,
    stale_response,
};

// The detail of the only outcome that certainly never reached the transport.
inline constexpr std::string_view request_cancelled_before_send{"request cancelled before send"};

struct RequestOutcome final {
    RequestStatus status{RequestStatus::transport_failure};
    std::string request_id;
    std::string turn_id;
    std::string detail;
    std::vector<protocol_native::Line> lines;
    ContextBinding context_binding;
    bool save_checkpoint_acknowledged{};
    unsigned http_status{};
};

// Only SynthClient creates receipts. Polling retains the exact wire owner, never a caller's current selection.
class DiaryAdmission final {
public:
    [[nodiscard]] const RequestOutcome& outcome() const noexcept { return outcome_; }

private:
    friend class SynthClient;
    DiaryAdmission(RequestOutcome outcome, std::string body, std::string session, bool partial_supported)
        : outcome_{std::move(outcome)}, body_{std::move(body)}, session_{std::move(session)}, partial_supported_{partial_supported} {}
    RequestOutcome outcome_;
    std::string body_;
    std::string session_;
    bool partial_supported_{};
};

struct TtsStatusOutcome final {
    RequestStatus status{RequestStatus::transport_failure};
    std::string detail;
    std::optional<protocol_native::TtsStatus> value;
};

// One GET /api/v1/messages/<id>. `http_status` is the server's answer: 200 delivered the result (once), 409 pending or already
// delivered, 404 cancelled, expired or unknown; the body names which. `value` is set whenever the body decoded.
struct MessageOutcome final {
    RequestStatus status{RequestStatus::transport_failure};
    std::string detail;
    unsigned http_status{};
    std::optional<protocol_native::MessageResult> value;
};

struct VisualOutcome final {
    RequestStatus status{RequestStatus::transport_failure};
    std::string request_id;
    std::string turn_id;
    std::string capture_id;
    std::string detail;
    // What an accepted capture was answered with when it was not described, such as view_limit.
    std::string code{};
    // Committed portrait media returned by the server for npc_portrait/player_portrait captures.
    std::optional<protocol_native::Media> portrait_media{};
};

namespace director { class DirectorSceneRequest; }

class SynthClient final {
    friend class director::DirectorSceneRequest;
    struct MenuGrant { core::CancellationToken token; bool portraits; bool knownProfiles{}; bool suggestions{}; bool knownCards{}; };
public:
    // Identities and sequence come from the same encoded publication, including negotiated runtime IDs.
    struct ContextActor {
        std::string form_id, origin_plugin, base_form_id, base_origin_plugin, runtime_actor_id;
    };
    struct AcknowledgedContext {
        std::string session_id, playthrough_id, context_request_id;
        core::RuntimeGeneration generation;
        std::uint64_t sequence;
        std::optional<core::SceneIdentity> scene;
        std::vector<ContextActor> actors;
        std::optional<std::pair<std::string, std::string>> target{};
        // Separate from flat profile access. Only exact context ACKs expose these participants.
        std::string turn_id;
        core::CancellationToken turn_owner;
        std::vector<ContextActor> director_actors;
    };
    using ContextReceipt = std::shared_ptr<const AcknowledgedContext>;

    using LineCallback = std::function<void(const protocol_native::Line&)>;

    SynthClient(IHttpTransport& transport, SessionOptions options)
        : transport_{transport}, options_{std::move(options)} {
        if (!valid_wire_id(options_.runtime_session_id) ||
            !valid_variant(options_.runtime_variant) || options_.client_version.empty()
            || options_.runtime_version.empty() || options_.request_timeout_ms == 0
            || options_.maximum_response_bytes == 0
            || (options_.protocol_version != 1 && options_.protocol_version != 2)) {
            throw std::invalid_argument{"invalid SYNTH session options"};
        }
    }

    [[nodiscard]] const std::string& runtime_session_id() const noexcept { return options_.runtime_session_id; }
    [[nodiscard]] const std::string& client_version() const noexcept { return options_.client_version; }
    [[nodiscard]] const std::string& runtime_variant() const noexcept { return options_.runtime_variant; }
    [[nodiscard]] const std::string& runtime_version() const noexcept { return options_.runtime_version; }
    // The parent-bound wire contract fails closed if the server cannot honor owned continuation.
    [[nodiscard]] bool uses_rechat_parent_contract() const noexcept {
        return options_.protocol_version == 2 &&
            std::ranges::find(options_.capabilities, "dialogue.rechat.ownership") != options_.capabilities.end();
    }
    [[nodiscard]] bool uses_rechat_scene_contract() const noexcept {
        return uses_rechat_parent_contract() &&
            std::ranges::find(options_.capabilities, "dialogue.rechat.scene") != options_.capabilities.end();
    }
    [[nodiscard]] bool suggestions_ready() const noexcept {
        const auto grant = paired_menu_grant_.load(std::memory_order_acquire);
        return grant && grant->suggestions && !halted_.load(std::memory_order_acquire) &&
            (!grant->token.generation().valid() || !grant->token.is_cancelled());
    }
    [[nodiscard]] bool manual_group_ready() const noexcept {
        return rechat_scene_ready() && manual_group_.load(std::memory_order_acquire);
    }

    // Apply the same restriction to a late reply or action result belonging to the original turn.
    [[nodiscard]] bool rechat_blocked(std::string_view id) {
        std::scoped_lock lock{route_mutex_};
        return !id.empty() && blocked_turn_ == id;
    }

    // Freeze the revision while the caller still holds the membership lock.
    [[nodiscard]] std::uint64_t group_revision() {
        std::scoped_lock lock{route_mutex_};
        return group_revision_;
    }

    // A membership edit retires the old roster without changing a separate ambient turn.
    void retire_group_turn() {
        std::scoped_lock lock{route_mutex_};
        ++group_revision_;
        if (!group_turn_.empty()) blocked_turn_ = std::exchange(group_turn_, {});
    }

    [[nodiscard]] bool rechat_scene_ready() const noexcept {
        return rechat_scene_negotiated_.load(std::memory_order_acquire) && !halted_.load(std::memory_order_acquire);
    }
    // Native typed turns and their delivery receipts require this init's exact acknowledgement.
    [[nodiscard]] bool uses_native_turn_contract() const noexcept {
        return options_.protocol_version == 2 &&
            std::ranges::find(options_.capabilities, "dialogue.native_turn") != options_.capabilities.end() &&
            std::ranges::find(options_.capabilities, "dialogue.turn_ownership") != options_.capabilities.end();
    }
    // VR orders ride an acknowledged owned turn and must survive manifest truncation individually.
    [[nodiscard]] bool vr_order_ready(std::string_view capability) const noexcept {
        const auto listed=[&](std::string_view name) {
            return std::ranges::find(options_.capabilities,name)!=options_.capabilities.end();
        };
        return options_.runtime_variant=="vr" && options_.runtime_version=="1.2.72" && native_turn_ready() &&
            listed("action.order_verified") && listed(capability);
    }
    // Older servers acknowledge ordinary orders but cannot consume VR Wait evidence.
    [[nodiscard]] bool vr_wait_ready() const noexcept {
        return vr_wait_negotiated_.load(std::memory_order_acquire) && vr_order_ready("action.vr_wait_verified.v1") &&
            vr_order_ready("context.vr_wait_state.v1") && vr_order_ready("action.wait_here") && vr_order_ready("action.release_wait");
    }
    [[nodiscard]] bool native_turn_ready() const noexcept {
        return native_turn_negotiated_.load(std::memory_order_acquire) && !halted_.load(std::memory_order_acquire);
    }
    // Compare the ordered init manifest without taking state_mutex_ from a Spectator callback.
    [[nodiscard]] bool matches_capabilities(const std::vector<std::string>& capabilities) const noexcept {
        return options_.capabilities == capabilities;
    }

    // Ordinary NPC delivery receipts are a separate grant of this init; they never select the /talk route.
    [[nodiscard]] bool uses_delivery_receipts_contract() const noexcept {
        return options_.protocol_version == 2 &&
            std::ranges::find(options_.capabilities, "dialogue.delivery_receipts") != options_.capabilities.end() &&
            std::ranges::find(options_.capabilities, "dialogue.turn_ownership") != options_.capabilities.end();
    }
    // The server's Next Conversation Delay and Nearby Talk Volume from this session's accepted init, or none.
    [[nodiscard]] std::optional<protocol_native::ConversationTuning> conversation_tuning() const noexcept {
        const auto packed = conversation_tuning_.load(std::memory_order_acquire);
        if (packed == 0) return std::nullopt;
        return protocol_native::ConversationTuning{(packed >> 8) & 0x3FFU, packed & 0xFFU};
    }
    // The server's spoken line timing from this session's accepted init (dialogue.speech_timing.v1), or none.
    [[nodiscard]] std::optional<protocol_native::SpeechTiming> speech_timing() const noexcept {
        return protocol_native::SpeechTiming::unpack(speech_timing_.load(std::memory_order_acquire));
    }
    // Voice Silent Game Lines from this session's accepted init (dialogue.silent_lines.v1), or none while it is off.
    [[nodiscard]] std::optional<protocol_native::SilentLines> silent_lines() const noexcept {
        return protocol_native::SilentLines::unpack(silent_lines_.load(std::memory_order_acquire));
    }
    // The server's open mic rows from this session's accepted init (audio.open_mic_settings.v1), or none.
    [[nodiscard]] std::optional<protocol_native::OpenMicSettings> open_mic_settings() const noexcept {
        return protocol_native::OpenMicSettings::unpack(open_mic_settings_.load(std::memory_order_acquire));
    }
    [[nodiscard]] bool timed_rechat_ready() const noexcept {
        return timed_rechat_.load() && rechat_scene_ready() && delivery_receipts_ready();
    }
    [[nodiscard]] bool delivery_receipts_ready() const noexcept {
        return delivery_receipts_negotiated_.load(std::memory_order_acquire) && !halted_.load(std::memory_order_acquire);
    }
    // Conversation continuity and the uniform line lifecycle are a separate grant of this init. Without the
    // acknowledgement no request carries a conversation_id, no cancel is scoped and skipped is never sent.
    [[nodiscard]] bool uses_conversation_contract() const noexcept {
        return options_.protocol_version == 2 &&
            std::ranges::find(options_.capabilities, "dialogue.conversation") != options_.capabilities.end() &&
            std::ranges::find(options_.capabilities, "dialogue.turn_ownership") != options_.capabilities.end();
    }
    [[nodiscard]] bool conversation_ready() const noexcept {
        return conversation_negotiated_.load(std::memory_order_acquire) && !halted_.load(std::memory_order_acquire);
    }
    // Game thread, at the key press: retires the live conversation and returns the id the cancel must name; nullopt when
    // the server did not acknowledge the capability or no conversation is live. The id is captured here, not later.
    [[nodiscard]] std::optional<std::string> end_conversation_for_cancel() {
        if (!conversation_ready()) return std::nullopt;
        return conversation_.end(ConversationEnd::player_cancel);
    }
    // The player's conversation for this runtime. Game-thread observers (cell change) and the network lane share it.
    [[nodiscard]] ConversationContinuity& conversation() noexcept { return conversation_; }
    [[nodiscard]] bool actor_stats_ready() const noexcept {
        return actor_stats_negotiated_.load(std::memory_order_acquire) && !halted_.load(std::memory_order_acquire);
    }
    // Condition facts (radiation, addictions, effects, limbs) need this init's exact acknowledgement.
    [[nodiscard]] bool actor_condition_ready() const noexcept {
        return actor_condition_negotiated_.load(std::memory_order_acquire) && !halted_.load(std::memory_order_acquire);
    }
    // The player's Survival needs inside the condition need the condition grant plus survival_needs.
    [[nodiscard]] bool survival_needs_ready() const noexcept {
        return survival_needs_negotiated_.load(std::memory_order_acquire) && actor_condition_ready();
    }
    // Private narrator commands, turns and receipts require this init's exact acknowledgement.
    [[nodiscard]] bool uses_private_narrator_contract() const noexcept {
        const auto has = [this](std::string_view value) {
            return std::ranges::find(options_.capabilities, value) != options_.capabilities.end();
        };
        return options_.protocol_version == 2 && has("narrator.private.v1") && has("context.saved_anchor") &&
            has("dialogue.turn_ownership");
    }
    [[nodiscard]] bool private_narrator_ready() const noexcept {
        return private_narrator_negotiated_.load(std::memory_order_acquire) && !halted_.load(std::memory_order_acquire);
    }
    // Talking objects (narrator.object.v1) are an additional grant on top of the private narrator.
    [[nodiscard]] bool uses_private_narrator_object_contract() const noexcept {
        return uses_private_narrator_contract() &&
            std::ranges::find(options_.capabilities, "narrator.object.v1") != options_.capabilities.end();
    }
    [[nodiscard]] bool private_narrator_object_ready() const noexcept {
        return private_narrator_object_negotiated_.load(std::memory_order_acquire) && private_narrator_ready();
    }
    // `/narrator talk <name>` rides on the private narrator and narrator.roster.v1 with no manifest entry of its own (the
    // v2 manifest is full), on flat and VR alike.
    [[nodiscard]] bool private_narrator_address_ready() const noexcept {
        return private_narrator_ready() &&
            std::ranges::find(options_.capabilities, "narrator.roster.v1") != options_.capabilities.end();
    }
    // `/narrator chorus` rides on the private narrator and narrator.conversation.v1 with no manifest entry of its own (the v2
    // manifest is full); the server refuses a chorus line while the conversation has no included narrator.
    [[nodiscard]] bool private_narrator_chorus_ready() const noexcept {
        return private_narrator_ready() &&
            std::ranges::find(options_.capabilities, "narrator.conversation.v1") != options_.capabilities.end();
    }
    // `/narrator read` rides on the private narrator with no manifest entry of its own (the v2 manifest is full). It is
    // offered only where the server can have stored a readable: flat reading capture or note sharing. VR has neither.
    [[nodiscard]] bool private_narrator_reading_ready() const noexcept {
        return private_narrator_ready() && protocol_native::narrator_reading_source(options_.capabilities);
    }
    // Everyone is offered and encoded only after this init carried a structured control_audience acknowledgement.
    [[nodiscard]] bool uses_everyone_contract() const noexcept {
        const auto has = [this](std::string_view value) {
            return std::ranges::find(options_.capabilities, value) != options_.capabilities.end();
        };
        return options_.protocol_version == 2 && has("dialogue.everyone") && has("control.menu");
    }
    [[nodiscard]] bool player_mood_ready() const noexcept {
        return player_mood_negotiated_.load(std::memory_order_acquire) && !halted_.load(std::memory_order_acquire);
    }
    [[nodiscard]] bool everyone_ready() const noexcept {
        return everyone_negotiated_.load(std::memory_order_acquire) && !halted_.load(std::memory_order_acquire);
    }
    // A described Interact action rides on the flat wheel's grants (encode_input_text checks the same list).
    [[nodiscard]] bool player_action_ready() const noexcept {
        const auto has = [this](std::string_view value) {
            return std::ranges::find(options_.capabilities, value) != options_.capabilities.end();
        };
        return options_.protocol_version == 2 && options_.runtime_variant == "flat" && has("menu.profile_scene.v1") &&
            has("action.inventory_observation") && !halted_.load(std::memory_order_acquire);
    }
    // Readable notes are flat only and need the read and share capabilities, saved anchors and the plugin manifest.
    [[nodiscard]] bool uses_readable_notes_contract() const noexcept {
        const auto has = [this](std::string_view value) {
            return std::ranges::find(options_.capabilities, value) != options_.capabilities.end();
        };
        return options_.protocol_version == 2 && options_.runtime_variant == "flat" && has("note.read.v1") &&
            has("note.share.v1") && has("context.saved_anchor") && has("context.loaded_plugins");
    }
    [[nodiscard]] bool readable_notes_ready() const noexcept {
        return readable_notes_negotiated_.load(std::memory_order_acquire) && !halted_.load(std::memory_order_acquire);
    }
    // In-game Hypnosis (npc.hypnosis.v1): flat or VR 1.2.72 v2, granted by an init acknowledgement carrying npc_hypnosis.
    [[nodiscard]] bool uses_npc_hypnosis_contract() const noexcept {
        return options_.protocol_version == 2 &&
            (options_.runtime_variant == "flat" ||
             (options_.runtime_variant == "vr" && options_.runtime_version == "1.2.72")) &&
            std::ranges::find(options_.capabilities, "npc.hypnosis.v1") != options_.capabilities.end();
    }
    [[nodiscard]] bool npc_hypnosis_ready() const noexcept {
        return npc_hypnosis_negotiated_.load(std::memory_order_acquire) && !halted_.load(std::memory_order_acquire);
    }
    // Object NPCs (npc.object.v1): flat or VR v2, granted by an init acknowledgement that carried object_npcs.
    [[nodiscard]] bool uses_object_npc_contract() const noexcept {
        return options_.protocol_version == 2 &&
            (options_.runtime_variant == "flat" || options_.runtime_variant == "vr") &&
            std::ranges::find(options_.capabilities, "npc.object.v1") != options_.capabilities.end();
    }
    [[nodiscard]] bool speech_gestures_ready() const noexcept {
        return speech_gestures_negotiated_.load(std::memory_order_acquire) && !halted_.load(std::memory_order_acquire);
    }

    [[nodiscard]] bool object_npcs_ready() const noexcept {
        return object_npcs_negotiated_.load(std::memory_order_acquire) && !halted_.load(std::memory_order_acquire);
    }
    // `/place` (rides rpc.game): granted by an init acknowledgement that carried place_names.
    [[nodiscard]] bool place_names_ready() const noexcept {
        return place_names_negotiated_.load(std::memory_order_acquire) && !halted_.load(std::memory_order_acquire);
    }
    // The Utilities Custom Location card (place_name actions, rides rpc.game): granted with place_names by place_editor.
    [[nodiscard]] bool place_editor_ready() const noexcept {
        return place_names_ready() && place_editor_negotiated_.load(std::memory_order_acquire);
    }
    // Voice name addressing (speech.name_targeting.v1): flat v2 only, granted by an init that carried name_targeting.
    [[nodiscard]] bool name_targeting_ready() const noexcept {
        return name_targeting_negotiated_.load(std::memory_order_acquire) && !halted_.load(std::memory_order_acquire);
    }
    // Nearby equipment (context.nearby_equipment.v1): flat v2 only, granted by an init that carried nearby_equipment.
    [[nodiscard]] bool nearby_equipment_ready() const noexcept {
        return nearby_equipment_negotiated_.load(std::memory_order_acquire) && !halted_.load(std::memory_order_acquire);
    }
    // Fitted mod effects (context.item_effects.v1): flat v2 only, granted by an init that carried item_effects.
    [[nodiscard]] bool item_effects_ready() const noexcept {
        return item_effects_negotiated_.load(std::memory_order_acquire) && !halted_.load(std::memory_order_acquire);
    }
    // The player's settlements (context.settlements.v1): flat and VR v2, granted by an init that carried settlements.
    [[nodiscard]] bool settlements_ready() const noexcept {
        return settlements_negotiated_.load(std::memory_order_acquire) && !halted_.load(std::memory_order_acquire);
    }
    // Live merchant vendor-chest stock & caps (context.merchant_stock.v1): flat and VR v2 with the merchant_stock grant.
    [[nodiscard]] bool merchant_stock_ready() const noexcept {
        return merchant_stock_negotiated_.load(std::memory_order_acquire) && !halted_.load(std::memory_order_acquire);
    }
    // Detailed player Power Armor telemetry (context.power_armor_detail.v1): flat and VR v2 with power_armor_detail grant.
    [[nodiscard]] bool power_armor_detail_ready() const noexcept {
        return power_armor_detail_negotiated_.load(std::memory_order_acquire) && !halted_.load(std::memory_order_acquire);
    }
    // Real Fallout 4 career Pip-Boy misc stats (context.player_stats.v1): flat v2 with the player_stats grant.
    [[nodiscard]] bool player_stats_ready() const noexcept {
        return player_stats_negotiated_.load(std::memory_order_acquire) && !halted_.load(std::memory_order_acquire);
    }
    [[nodiscard]] bool isolated_portrait_ready() const noexcept {
        return isolated_render_negotiated_.load(std::memory_order_acquire) && !halted_.load(std::memory_order_acquire);
    }
    // Background place looks (vision.place_background.v1): flat v2 only, granted by an init that carried place_vision.
    [[nodiscard]] bool place_vision_ready() const noexcept {
        return place_vision_negotiated_.load(std::memory_order_acquire) && !halted_.load(std::memory_order_acquire);
    }
    // Game thread: the latest init's place_vision_known keys once, or nothing when no list arrived since the last call.
    [[nodiscard]] std::optional<std::vector<std::string>> take_place_vision_known() {
        if (!place_vision_known_pending_.exchange(false, std::memory_order_acq_rel)) return std::nullopt;
        std::scoped_lock state_lock{state_mutex_};
        return std::exchange(place_vision_known_, std::nullopt);
    }
    // Background NPC looks (vision.npc_background.v1): the same rules, granted by an init that carried npc_vision.
    [[nodiscard]] bool npc_vision_ready() const noexcept {
        return npc_vision_negotiated_.load(std::memory_order_acquire) && !halted_.load(std::memory_order_acquire);
    }
    [[nodiscard]] std::optional<std::vector<std::string>> take_npc_vision_known() {
        if (!npc_vision_known_pending_.exchange(false, std::memory_order_acq_rel)) return std::nullopt;
        std::scoped_lock state_lock{state_mutex_};
        return std::exchange(npc_vision_known_, std::nullopt);
    }
    // NPC view pictures (vision.npc_view.v1): the same rules, granted by an init that carried npc_view.
    [[nodiscard]] bool npc_view_ready() const noexcept {
        return npc_view_negotiated_.load(std::memory_order_acquire) && !halted_.load(std::memory_order_acquire);
    }
    [[nodiscard]] bool social_tasks_ready() const noexcept {
        return social_tasks_negotiated_.load(std::memory_order_acquire) && !halted_.load(std::memory_order_acquire);
    }
    [[nodiscard]] bool uses_ambient_npc_contract() const noexcept {
        const auto has = [&](std::string_view capability) {
            return std::ranges::find(options_.capabilities, capability) != options_.capabilities.end();
        };
        return uses_rechat_scene_contract() && has("dialogue.ambient_npc") &&
            has("dialogue.turn_ownership") && has("dialogue.listener_identity");
    }
    [[nodiscard]] bool ambient_npc_ready() const noexcept {
        return ambient_npc_negotiated_.load(std::memory_order_acquire) && rechat_scene_ready();
    }
    [[nodiscard]] bool vr_journal_ready() const noexcept {
        return quest_events_ready() && vr_journal_negotiated_.load(std::memory_order_acquire);
    }
    [[nodiscard]] bool quest_events_ready() const noexcept {
        return quest_events_negotiated_.load(std::memory_order_acquire) && !halted_.load(std::memory_order_acquire);
    }
    [[nodiscard]] bool player_events_ready() const noexcept {
        return player_events_negotiated_.load(std::memory_order_acquire) && !halted_.load(std::memory_order_acquire);
    }
    [[nodiscard]] bool actor_events_ready() const noexcept {
        return actor_events_negotiated_.load(std::memory_order_acquire) && !halted_.load(std::memory_order_acquire);
    }
    // Observed deaths require their own grant in addition to the return watcher.
    [[nodiscard]] bool observed_deaths_ready() const noexcept {
        return observed_deaths_negotiated_.load(std::memory_order_acquire) && actor_resurrections_ready();
    }
    [[nodiscard]] bool actor_resurrections_ready() const noexcept {
        return actor_resurrections_negotiated_.load(std::memory_order_acquire) && actor_events_ready();
    }
    [[nodiscard]] bool extended_inventory_ready() const noexcept {
        return extended_inventory_negotiated_.load(std::memory_order_acquire) && !halted_.load(std::memory_order_acquire);
    }
    [[nodiscard]] bool combat_targets_ready() const noexcept {
        return combat_targets_negotiated_.load(std::memory_order_acquire) && !halted_.load(std::memory_order_acquire);
    }
    [[nodiscard]] bool combat_contacts_ready() const noexcept {
        return combat_contacts_negotiated_.load(std::memory_order_acquire) && combat_targets_ready();
    }
    [[nodiscard]] bool enemy_awareness_ready() const noexcept {
        return enemy_awareness_negotiated_.load(std::memory_order_acquire) && combat_targets_ready();
    }
    // The optional wake-up channel: signalled by its thread, waited on by speech polling. Never required.
    [[nodiscard]] transport::WakeSignal& wake_signal() noexcept { return wake_signal_; }
    [[nodiscard]] std::uint16_t notify_wake_port() const noexcept { return notify_wake_port_.load(std::memory_order_acquire); }

    [[nodiscard]] bool reading_events_ready() const noexcept {
        return reading_events_negotiated_.load(std::memory_order_acquire) && !halted_.load(std::memory_order_acquire);
    }
    // VR book and magazine text (context.vr_reading_text.v1): the reading grant plus the server's vr_reading_text.
    [[nodiscard]] bool vr_reading_text_ready() const noexcept {
        return vr_reading_text_negotiated_.load(std::memory_order_acquire) && reading_events_ready();
    }
    [[nodiscard]] bool world_events_ready() const noexcept {
        return world_events_negotiated_.load(std::memory_order_acquire) && !halted_.load(std::memory_order_acquire);
    }
    [[nodiscard]] bool vr_rest_ready() const noexcept {
        return world_events_ready() && options_.runtime_variant == "vr" &&
            std::ranges::find(options_.capabilities, "context.vr_observations.v1") != options_.capabilities.end();
    }
    // Small deeds (lock picked, terminal hacked, items crafted, location cleared): world events plus the detail_events grant.
    [[nodiscard]] bool detail_events_ready() const noexcept {
        return detail_events_negotiated_.load(std::memory_order_acquire) && world_events_ready();
    }
    // VR detail world events (lock picked, terminal hacked, items crafted, settlement built, perk gained).
    [[nodiscard]] bool vr_detail_events_ready() const noexcept {
        return vr_detail_events_negotiated_.load(std::memory_order_acquire) && world_events_ready();
    }
    // Settlement work and gathering (settlement_built, items_harvested): world events plus the detail_events_v2 grant.
    [[nodiscard]] bool detail_events_v2_ready() const noexcept {
        return detail_events_v2_negotiated_.load(std::memory_order_acquire) && world_events_ready();
    }
    // The player getting addicted (player_addicted): world events plus the detail_events_v3 grant.
    [[nodiscard]] bool detail_events_v3_ready() const noexcept {
        return detail_events_v3_negotiated_.load(std::memory_order_acquire) && world_events_ready();
    }
    // Activator use (object_activated): world events plus the activation_events grant.
    [[nodiscard]] bool activation_events_ready() const noexcept {
        return activation_events_negotiated_.load(std::memory_order_acquire) && world_events_ready();
    }
    // Perks taken (player_perk_gained): world events plus the perk_events grant.
    [[nodiscard]] bool perk_events_ready() const noexcept {
        return perk_events_negotiated_.load(std::memory_order_acquire) && world_events_ready();
    }
    // The player's live faction standing (context.player_standing.v1): flat or VR 1.2.72 with the player_standing grant.
    [[nodiscard]] bool player_standing_ready() const noexcept {
        return player_standing_negotiated_.load(std::memory_order_acquire);
    }
    // Survival illnesses (player_illness): world events plus the illness_events grant.
    [[nodiscard]] bool illness_events_ready() const noexcept {
        return illness_events_negotiated_.load(std::memory_order_acquire) && world_events_ready();
    }
    // action.before_reply.v1: v2, listed in init and granted as action_before_reply. An action line marked
    // "delivery": "before_reply" then reaches the line callback as soon as it arrives.
    [[nodiscard]] bool action_before_reply_ready() const noexcept {
        return action_before_reply_negotiated_.load(std::memory_order_acquire) && !halted_.load(std::memory_order_acquire);
    }
    // While the response of `request_id` that delivered an early action is still open, park `on_close` and return true:
    // it runs (on that response's worker, nothing held) once the response closes. False when it already closed.
    [[nodiscard]] bool defer_until_early_response_closed(const std::string& request_id, std::function<void()> on_close) {
        std::scoped_lock lock{early_action_mutex_};
        const auto open = std::ranges::find(early_action_requests_, request_id, &EarlyActionResponse::request_id);
        if (open == early_action_requests_.end()) return false;
        open->on_close.push_back(std::move(on_close));
        return true;
    }
    // Perk magazines read (player_magazine_read): world events plus the magazine_events grant.
    [[nodiscard]] bool magazine_events_ready() const noexcept {
        return magazine_events_negotiated_.load(std::memory_order_acquire) && world_events_ready();
    }
    // Speech challenge results (player_speech_challenge): world events plus the speech_events grant.
    [[nodiscard]] bool speech_events_ready() const noexcept {
        return speech_events_negotiated_.load(std::memory_order_acquire) && world_events_ready();
    }
    // Discovered places (location_discovered): world events plus the discovery_events grant.
    [[nodiscard]] bool discovery_events_ready() const noexcept {
        return discovery_events_negotiated_.load(std::memory_order_acquire) && world_events_ready();
    }
    // Radstorm start and end (weather_radstorm_*) and world.radstorm: world events plus the radstorm_events grant.
    [[nodiscard]] bool radstorm_events_ready() const noexcept {
        return radstorm_events_negotiated_.load(std::memory_order_acquire) && world_events_ready();
    }
    // The server's Record Pickups Worth At Least from this session's accepted init; 0 (every pickup) without one.
    [[nodiscard]] std::uint32_t pickup_min_caps() const noexcept { return pickup_min_caps_.load(std::memory_order_acquire); }
    // agents.deactivate.v1: flat and VR v2 sessions granted manual deactivation and playthrough sync.
    [[nodiscard]] bool agents_deactivate_ready() const noexcept {
        return agents_deactivate_negotiated_.load(std::memory_order_acquire) && !halted_.load(std::memory_order_acquire);
    }
    // music.performance.v1: additive flat and VR capability; server may optionally mirror music_performance: true.
    static constexpr std::uint32_t music_song_wait_timeout_ms = 180'000U;
    static constexpr std::uint32_t llm_reply_timeout_ms = 120'000U;
    [[nodiscard]] bool uses_music_performance_contract() const noexcept {
        return options_.protocol_version == 2 && !halted_.load(std::memory_order_acquire) &&
            std::ranges::find(options_.capabilities, "music.performance.v1") != options_.capabilities.end();
    }
    [[nodiscard]] bool music_performance_acknowledged() const noexcept {
        return music_performance_negotiated_.load(std::memory_order_acquire) && uses_music_performance_contract();
    }
    [[nodiscard]] static std::uint32_t effective_turn_timeout_ms(std::uint32_t configured_timeout_ms,
                                                                 bool pending_music_performance) noexcept {
        return pending_music_performance ? std::max(configured_timeout_ms, music_song_wait_timeout_ms)
                                         : configured_timeout_ms;
    }
    // Non-streamed plugin/LLM calls permit waiting the full 120 s for slow model replies.
    [[nodiscard]] static std::uint32_t effective_llm_reply_timeout_ms(std::uint32_t configured_timeout_ms) noexcept {
        return std::max(configured_timeout_ms, llm_reply_timeout_ms);
    }
    [[nodiscard]] bool speak_player_lines() const noexcept {
        return speak_player_lines_.load(std::memory_order_acquire) && !halted_.load(std::memory_order_acquire);
    }
    [[nodiscard]] bool physical_diaries_ready() const noexcept {
        return physical_diaries_.load(std::memory_order_acquire) && options_.runtime_variant == "flat" &&
            !halted_.load(std::memory_order_acquire);
    }
    // Actions other plugins registered: v2, listed in init and granted by the server.
    [[nodiscard]] bool plugin_actions_ready() const noexcept {
        return plugin_actions_negotiated_.load(std::memory_order_acquire) && !halted_.load(std::memory_order_acquire);
    }
    // Server-picked event comment speakers: the client offers candidates and plays the line of whichever one the server named.
    [[nodiscard]] bool event_comments_ready() const noexcept {
        return event_comments_negotiated_.load(std::memory_order_acquire) && !halted_.load(std::memory_order_acquire);
    }
    // Overheard-conversation remarks: granted only while the server's chance for them is above 0.
    [[nodiscard]] bool overheard_reactions_ready() const noexcept {
        return overheard_reactions_negotiated_.load(std::memory_order_acquire) && event_comments_ready() && dialogue_topic_ready();
    }
    // Confirmed NPC sales: granted only by an init whose acknowledgement carries trade_confirmation, over the
    // player-payment contract it extends (on VR, the VR exchange). Older servers never acknowledge it.
    [[nodiscard]] bool uses_trade_contract() const noexcept {
        const bool vr_exchange = options_.runtime_variant == "vr" && options_.runtime_version == "1.2.72" &&
            std::ranges::find(options_.capabilities, "action.vr_exchange.v1") != options_.capabilities.end();
        return (uses_player_caps_contract() || vr_exchange) &&
            std::ranges::find(options_.capabilities, "action.barter") != options_.capabilities.end() &&
            std::ranges::find(options_.capabilities, "action.trade_confirmation") != options_.capabilities.end();
    }
    [[nodiscard]] bool trade_ready() const noexcept {
        return trade_negotiated_.load(std::memory_order_acquire) && player_caps_ready();
    }
    // Player-confirmed actions (action.player_confirm): a flat or VR 1.2.72 session with turn ownership that listed the
    // capability. Granted only by an init acknowledgement carrying player_confirm; older servers never grant it.
    [[nodiscard]] bool uses_player_confirm_contract() const noexcept {
        const auto listed = [&](std::string_view capability) {
            return std::ranges::find(options_.capabilities, capability) != options_.capabilities.end();
        };
        return (options_.runtime_variant == "flat" || (options_.runtime_variant == "vr" && options_.runtime_version == "1.2.72")) &&
            options_.protocol_version == 2 && listed("action.player_confirm") &&
            listed("dialogue.turn_ownership");
    }
    [[nodiscard]] bool player_confirm_ready() const noexcept {
        return player_confirm_negotiated_.load(std::memory_order_acquire) && !halted_.load(std::memory_order_acquire);
    }
    [[nodiscard]] bool dialogue_topic_ready() const noexcept {
        return observed_dialogue_ready() && dialogue_topic_negotiated_.load(std::memory_order_acquire);
    }
    [[nodiscard]] bool observed_dialogue_ready() const noexcept {
        return observed_dialogue_negotiated_.load(std::memory_order_acquire) && !halted_.load(std::memory_order_acquire);
    }
    [[nodiscard]] bool location_ancestry_ready() const noexcept {
        return location_ancestry_negotiated_.load(std::memory_order_acquire) && !halted_.load(std::memory_order_acquire);
    }
    // identity.runtime_actors: granted by an init acknowledgement that carried runtime_actors (flat or VR).
    [[nodiscard]] bool runtime_actors_ready() const noexcept {
        return runtime_actors_negotiated_.load(std::memory_order_acquire) && !halted_.load(std::memory_order_acquire);
    }
    // Granted by an init acknowledgement that carried location_catalog, for a session that listed the capability.
    [[nodiscard]] bool location_catalog_ready() const noexcept {
        return location_catalog_negotiated_.load(std::memory_order_acquire) && !halted_.load(std::memory_order_acquire);
    }

    // Game thread: the reason the last init gave for exporting the catalog again, taken once; none when it needs nothing.
    [[nodiscard]] protocol_native::LocationSyncReason take_location_sync_request() noexcept {
        return static_cast<protocol_native::LocationSyncReason>(location_sync_request_.exchange(0, std::memory_order_acq_rel));
    }
    [[nodiscard]] bool action_inventory_ready() const noexcept {
        return action_inventory_negotiated_.load(std::memory_order_acquire) && !halted_.load(std::memory_order_acquire);
    }
    // Wire selection only; actual forwarding and equipment execution also require the completed init ACK.
    [[nodiscard]] bool uses_action_inventory_contract() const noexcept {
        return options_.protocol_version==2 &&
            std::ranges::find(options_.capabilities,"action.inventory_observation")!=options_.capabilities.end() &&
            std::ranges::find(options_.capabilities,"dialogue.turn_ownership")!=options_.capabilities.end();
    }
    [[nodiscard]] bool worn_gear_ready() const noexcept {
        return worn_gear_negotiated_.load(std::memory_order_acquire) && action_inventory_ready();
    }
    // Opted-in equipment must not mutate the game when its resulting inventory cannot be acknowledged.
    // Legacy sessions retain their existing execution path; cancellation still governs every dispatch.
    [[nodiscard]] bool equipment_actions_ready() const noexcept {
        return (options_.runtime_variant == "flat" && !uses_action_inventory_contract()) || action_inventory_ready();
    }
    // Consumption has no legacy fallback: an equipment-only ACK cannot authorize its mutation or receipt.
    [[nodiscard]] bool uses_consumption_contract() const noexcept {
        return options_.runtime_variant == "flat" && uses_action_inventory_contract() &&
            std::ranges::find(options_.capabilities, "action.consume") != options_.capabilities.end() &&
            std::ranges::find(options_.capabilities, "action.consume_inventory") != options_.capabilities.end();
    }
    [[nodiscard]] bool consumption_ready() const noexcept {
        return consumption_negotiated_.load(std::memory_order_acquire) && action_inventory_ready();
    }
    // Paired transfers require their own acknowledgement; single-actor receipt readiness is insufficient.
    [[nodiscard]] bool uses_transfer_contract() const noexcept {
        return options_.runtime_variant == "flat" && uses_action_inventory_contract() &&
            std::ranges::find(options_.capabilities, "action.give_item_to") != options_.capabilities.end() &&
            std::ranges::find(options_.capabilities, "action.transfer_inventory") != options_.capabilities.end();
    }
    [[nodiscard]] bool vr_exchange_ready() const noexcept {
        return options_.runtime_variant == "vr" && transfer_ready();
    }
    [[nodiscard]] bool transfer_ready() const noexcept {
        return transfer_negotiated_.load(std::memory_order_acquire) && action_inventory_ready();
    }
    // Caps extend the paired contract, but an older server's transfer ACK never grants currency mutation.
    [[nodiscard]] bool uses_caps_contract() const noexcept {
        return uses_transfer_contract() &&
            std::ranges::find(options_.capabilities, "action.give_caps_to") != options_.capabilities.end() &&
            std::ranges::find(options_.capabilities, "action.caps_inventory") != options_.capabilities.end();
    }
    [[nodiscard]] bool caps_ready() const noexcept {
        return caps_negotiated_.load(std::memory_order_acquire) && transfer_ready();
    }
    // Player debits require a separate opt-in and ACK; NPC-giving-caps readiness grants no payment authority.
    [[nodiscard]] bool uses_player_caps_contract() const noexcept {
        return uses_caps_contract() &&
            std::ranges::find(options_.capabilities, "action.take_caps_from_player") != options_.capabilities.end() &&
            std::ranges::find(options_.capabilities, "action.player_caps_inventory") != options_.capabilities.end();
    }
    [[nodiscard]] bool player_caps_ready() const noexcept {
        return player_caps_negotiated_.load(std::memory_order_acquire) && caps_ready();
    }
    // Ordinary player items have a separate acknowledgement from currency and NPC inventory.
    [[nodiscard]] bool uses_player_item_contract() const noexcept {
        return uses_transfer_contract() &&
            std::ranges::find(options_.capabilities, "action.take_item_from_player") != options_.capabilities.end() &&
            std::ranges::find(options_.capabilities, "action.player_item_inventory") != options_.capabilities.end();
    }
    [[nodiscard]] bool player_item_ready() const noexcept {
        return player_item_negotiated_.load(std::memory_order_acquire) && transfer_ready();
    }
    [[nodiscard]] bool uses_gift_menu_contract() const noexcept {
        return uses_transfer_contract() &&
            std::ranges::find(options_.capabilities,"action.open_inventory")!=options_.capabilities.end() &&
            std::ranges::find(options_.capabilities,"action.gift_menu_inventory")!=options_.capabilities.end();
    }
    [[nodiscard]] bool gift_menu_ready() const noexcept {
        return gift_menu_negotiated_.load(std::memory_order_acquire) && transfer_ready();
    }
    [[nodiscard]] bool player_reactions_ready() const noexcept {
        return player_reactions_negotiated_.load(std::memory_order_acquire) && !halted_.load(std::memory_order_acquire);
    }
    // Party join/leave remarks: the server grants them only while its party chance is above 0.
    [[nodiscard]] bool party_reactions_ready() const noexcept {
        return party_reactions_negotiated_.load(std::memory_order_acquire) && player_reactions_ready() && event_comments_ready();
    }
    [[nodiscard]] bool companion_comments_ready() const noexcept {
        return companion_comments_negotiated_.load(std::memory_order_acquire) && player_reactions_ready();
    }
    [[nodiscard]] bool quest_tracking_ready() const noexcept {
        return quest_tracking_negotiated_.load(std::memory_order_acquire) && !halted_.load(std::memory_order_acquire);
    }
    [[nodiscard]] bool quest_reactions_ready() const noexcept {
        return quest_reactions_negotiated_.load(std::memory_order_acquire) && !halted_.load(std::memory_order_acquire);
    }

    // Worker-only ownership of a context publication and the dialogue turn that consumes it.
    // Background non-turn HTTP calls (receipts, settings control, profile refresh, media upload,
    // visual capture, outbox acks) run concurrently without taking this lock.
    [[nodiscard]] std::unique_lock<std::recursive_mutex> begin_context_turn() {
        return std::unique_lock<std::recursive_mutex>{dialogue_turn_mutex_};
    }

    // The client owns one immutable session ID. Retain its init token so replacement revokes the grant immediately.
    [[nodiscard]] bool paired_menu_routes_ready(bool portrait = false) const noexcept {
        const auto grant = paired_menu_grant_.load(std::memory_order_acquire);
        return options_.runtime_variant == "flat" && grant && !halted_.load(std::memory_order_acquire) &&
            (!portrait || grant->portraits) && (!grant->token.generation().valid() || !grant->token.is_cancelled());
    }

    [[nodiscard]] RequestOutcome initialize(
        std::uint64_t generation, bool hmd_pose_fresh,
        const std::vector<protocol_native::LoadedPlugin>& loaded_plugins = {},
        core::CancellationToken cancellation = {}) {
        std::scoped_lock turn_lock{dialogue_turn_mutex_};
        std::string request_id;
        std::string turn_id;
        std::string body;
        {
            std::scoped_lock state_lock{state_mutex_};
            if (generation == 0 || generation <= generation_) {
                throw std::invalid_argument{"init generation must advance"};
            }
            paired_menu_grant_.store(nullptr, std::memory_order_release);
            if (generation_ && options_.spectator_changed) options_.spectator_changed(generation_, std::nullopt);
            generation_ = generation;
            active_turn_anchor_.reset();
            halt_attempted_ = false;
            {
                std::scoped_lock receipt_lock{context_receipt_mutex_};
                context_sequence_ = 0;
                published_context_.reset();
            }
            context_refresh_attempts_.reset();
            publication_sequence_ = 0;
            rechat_scene_negotiated_.store(false, std::memory_order_release);
            social_tasks_negotiated_.store(false, std::memory_order_release);
            filler_negotiated_.store(false);
            vr_wait_negotiated_.store(false, std::memory_order_release);
            native_turn_negotiated_.store(false, std::memory_order_release);
            timed_rechat_.store(false);
            conversation_tuning_.store(0, std::memory_order_release);
            speech_timing_.store(0, std::memory_order_release);
            open_mic_settings_.store(0, std::memory_order_release);
            silent_lines_.store(0, std::memory_order_release);
            delivery_receipts_negotiated_.store(false, std::memory_order_release);
            conversation_negotiated_.store(false, std::memory_order_release);
            // A new generation is a load or reconnect: the old conversation never carries over.
            (void)conversation_.end(ConversationEnd::reconnect);
            actor_stats_negotiated_.store(false, std::memory_order_release);
            actor_condition_negotiated_.store(false, std::memory_order_release);
            survival_needs_negotiated_.store(false, std::memory_order_release);
            private_narrator_negotiated_.store(false, std::memory_order_release);
            private_narrator_object_negotiated_.store(false, std::memory_order_release);
            player_mood_negotiated_.store(false, std::memory_order_release);
            everyone_negotiated_.store(false, std::memory_order_release);
            readable_notes_negotiated_.store(false, std::memory_order_release);
            npc_hypnosis_negotiated_.store(false, std::memory_order_release);
            speech_gestures_negotiated_.store(false, std::memory_order_release);
            object_npcs_negotiated_.store(false, std::memory_order_release);
            place_names_negotiated_.store(false, std::memory_order_release);
            place_editor_negotiated_.store(false, std::memory_order_release);
            text_origin_negotiated_.store(false, std::memory_order_release);
            name_targeting_negotiated_.store(false, std::memory_order_release);
            nearby_equipment_negotiated_.store(false, std::memory_order_release);
            item_effects_negotiated_.store(false, std::memory_order_release);
            settlements_negotiated_.store(false, std::memory_order_release);
            merchant_stock_negotiated_.store(false, std::memory_order_release);
            power_armor_detail_negotiated_.store(false, std::memory_order_release);
            player_stats_negotiated_.store(false, std::memory_order_release);
            isolated_render_negotiated_.store(false, std::memory_order_release);
            place_vision_negotiated_.store(false, std::memory_order_release);
            npc_vision_negotiated_.store(false, std::memory_order_release);
            npc_view_negotiated_.store(false, std::memory_order_release);
            combat_targets_negotiated_.store(false, std::memory_order_release);
            combat_contacts_negotiated_.store(false, std::memory_order_release);
            enemy_awareness_negotiated_.store(false, std::memory_order_release);
            location_ancestry_negotiated_.store(false, std::memory_order_release);
            location_catalog_negotiated_.store(false, std::memory_order_release);
            runtime_actors_negotiated_.store(false, std::memory_order_release);
            location_sync_request_.store(0, std::memory_order_release);
            dialogue_topic_negotiated_.store(false, std::memory_order_release);
            observed_dialogue_negotiated_.store(false, std::memory_order_release);
            trade_negotiated_.store(false, std::memory_order_release);
            player_confirm_negotiated_.store(false, std::memory_order_release);
            reading_events_negotiated_.store(false, std::memory_order_release);
            vr_reading_text_negotiated_.store(false, std::memory_order_release);
            world_events_negotiated_.store(false, std::memory_order_release);
            vr_detail_events_negotiated_.store(false, std::memory_order_release);
            detail_events_negotiated_.store(false, std::memory_order_release);
            detail_events_v2_negotiated_.store(false, std::memory_order_release);
            detail_events_v3_negotiated_.store(false, std::memory_order_release);
            activation_events_negotiated_.store(false, std::memory_order_release);
            perk_events_negotiated_.store(false, std::memory_order_release);
            player_standing_negotiated_.store(false, std::memory_order_release);
            illness_events_negotiated_.store(false, std::memory_order_release);
            magazine_events_negotiated_.store(false, std::memory_order_release);
            speech_events_negotiated_.store(false, std::memory_order_release);
            discovery_events_negotiated_.store(false, std::memory_order_release);
            radstorm_events_negotiated_.store(false, std::memory_order_release);
            pickup_min_caps_.store(0, std::memory_order_release);
            plugin_actions_negotiated_.store(false, std::memory_order_release);
            action_before_reply_negotiated_.store(false, std::memory_order_release);
            event_comments_negotiated_.store(false, std::memory_order_release);
            overheard_reactions_negotiated_.store(false, std::memory_order_release);
            message_outbox_negotiated_.store(false, std::memory_order_release);
            {
                // Acknowledgements name the old session's requests; the new session has none of them.
                std::scoped_lock ack_lock{ack_mutex_};
                ack_requests_.clear();
                ack_messages_.clear();
            }
            ambient_npc_negotiated_.store(false, std::memory_order_release);
            vr_journal_v2_.store(false, std::memory_order_release);
            vr_journal_negotiated_.store(false, std::memory_order_release);
            quest_events_negotiated_.store(false, std::memory_order_release);
            player_events_negotiated_.store(false, std::memory_order_release);
            actor_events_negotiated_.store(false, std::memory_order_release);
            observed_deaths_negotiated_.store(false, std::memory_order_release);
            actor_resurrections_negotiated_.store(false, std::memory_order_release);
            extended_inventory_negotiated_.store(false, std::memory_order_release);
            action_inventory_negotiated_.store(false, std::memory_order_release);
            worn_gear_negotiated_.store(false, std::memory_order_release);
            consumption_negotiated_.store(false, std::memory_order_release);
            transfer_negotiated_.store(false, std::memory_order_release);
            caps_negotiated_.store(false, std::memory_order_release);
            player_caps_negotiated_.store(false, std::memory_order_release);
            player_item_negotiated_.store(false, std::memory_order_release);
            gift_menu_negotiated_.store(false,std::memory_order_release);
            player_reactions_negotiated_.store(false, std::memory_order_release);
            companion_comments_negotiated_.store(false, std::memory_order_release);
            party_reactions_negotiated_.store(false, std::memory_order_release);
            quest_tracking_negotiated_.store(false, std::memory_order_release);
            quest_reactions_negotiated_.store(false, std::memory_order_release);
            halted_.store(false, std::memory_order_release);
            request_id = next_id("init");
            turn_id = "turn:init:" + std::to_string(generation);
            // The actions registered by now; the session listed action.plugin only when at least one already was.
            std::vector<protocol_native::PluginActionDeclaration> plugin_actions;
            if (std::ranges::find(options_.capabilities, "action.plugin") != options_.capabilities.end())
                for (auto& declaration : PluginActions::get().declarations())
                    plugin_actions.push_back({std::move(declaration.id), std::move(declaration.description), std::move(declaration.argument)});
            body = protocol_native::encode_init(
                context(request_id, turn_id), options_.locale, hmd_pose_fresh, loaded_plugins, plugin_actions);
        }
        // A caller's task cancellation is checked before the send and again before the response is accepted.
        auto outcome = send_event(request_id, turn_id, generation, std::move(body), {}, true, "/main.php",
                                  ContextBinding{.cancellation = cancellation});
        {
            std::scoped_lock state_lock{state_mutex_};
            initialized_ = outcome.status == RequestStatus::complete;
            const auto* status = outcome.lines.size() == 3
                ? std::get_if<protocol_native::Status>(&outcome.lines[1].payload) : nullptr;
            const bool framed_init = initialized_ && options_.protocol_version == 2 && status &&
                std::holds_alternative<protocol_native::Start>(outcome.lines.front().payload) &&
                std::holds_alternative<protocol_native::End>(outcome.lines.back().payload);
            const bool supported_init = framed_init && options_.runtime_variant == "flat";
            const bool vr_runtime = framed_init && options_.runtime_variant == "vr" && options_.runtime_version == "1.2.72";
            const bool vr_exchange = vr_runtime && status->code == "init_vr_exchange_inventory_accepted" &&
                uses_action_inventory_contract() && std::ranges::all_of(
                    std::array{"action.vr_exchange.v1", "action.consume", "action.give_item_to", "action.give_caps_to",
                     "action.take_caps_from_player", "action.take_item_from_player", "action.open_inventory",
                     "action.equip_item", "action.unequip_item"},
                    [&](const auto* token) { return std::ranges::find(options_.capabilities, token) != options_.capabilities.end(); });
            const bool vr_equipment = vr_runtime && (vr_exchange || status->code == "init_action_inventory_accepted") &&
                uses_action_inventory_contract() &&
                std::ranges::find(options_.capabilities, "action.equip_item") != options_.capabilities.end() &&
                std::ranges::find(options_.capabilities, "action.unequip_item") != options_.capabilities.end();
            const bool vr_init = vr_equipment || (vr_runtime && status->code == "init_accepted");
            // VR player events (context.vr_player_events.v1) are a separate grant, never implied by a flat status code.
            const bool vr_player = vr_init && status->vr_player_events &&
                std::ranges::find(options_.capabilities, "context.player_events") != options_.capabilities.end() &&
                std::ranges::find(options_.capabilities, "context.vr_player_events.v1") != options_.capabilities.end();
            actor_stats_negotiated_.store(framed_init && status->code.starts_with("init_") &&
                status->code.ends_with("_accepted") && status->actor_stats &&
                std::ranges::find(options_.capabilities,"context.actor_stats")!=options_.capabilities.end(),std::memory_order_release);
            actor_condition_negotiated_.store(framed_init && status->code.starts_with("init_") &&
                status->code.ends_with("_accepted") && status->actor_condition &&
                std::ranges::find(options_.capabilities,"context.actor_condition")!=options_.capabilities.end(),std::memory_order_release);
            survival_needs_negotiated_.store(actor_condition_negotiated_.load(std::memory_order_acquire) && status->survival_needs &&
                std::ranges::find(options_.capabilities,"context.actor_condition.survival.v1")!=options_.capabilities.end(),
                std::memory_order_release);
            native_turn_negotiated_.store(framed_init && status->code.starts_with("init_") &&
                status->code.ends_with("_accepted") && status->native_turn && uses_native_turn_contract(),
                std::memory_order_release);
            filler_negotiated_.store(native_turn_ready() && status->filler_media &&
                std::ranges::find(options_.capabilities, "dialogue.filler.v1") != options_.capabilities.end());
            delivery_receipts_negotiated_.store(framed_init && status->code.starts_with("init_") &&
                status->code.ends_with("_accepted") && status->delivery_receipts && uses_delivery_receipts_contract(),
                std::memory_order_release);
            timed_rechat_.store((supported_init || vr_runtime) && status->rechat_timing &&
                std::ranges::find(options_.capabilities, "speech.rechat_timing.v1") != options_.capabilities.end());
            conversation_tuning_.store(framed_init && status->conversation_tuning &&
                std::ranges::find(options_.capabilities, "dialogue.conversation_tuning.v1") != options_.capabilities.end()
                ? 0x80000000U | (status->conversation_tuning->delay_seconds << 8) | status->conversation_tuning->volume_percent : 0U,
                std::memory_order_release);
            speech_timing_.store(framed_init && status->speech_timing &&
                std::ranges::find(options_.capabilities, "dialogue.speech_timing.v1") != options_.capabilities.end()
                ? status->speech_timing->pack() : 0U, std::memory_order_release);
            open_mic_settings_.store(framed_init && status->open_mic &&
                std::ranges::find(options_.capabilities, "audio.open_mic_settings.v1") != options_.capabilities.end()
                ? status->open_mic->pack() : 0U, std::memory_order_release);
            silent_lines_.store(framed_init && status->silent_lines &&
                std::ranges::find(options_.capabilities, "dialogue.silent_lines.v1") != options_.capabilities.end()
                ? status->silent_lines->pack() : 0U, std::memory_order_release);
            conversation_negotiated_.store(framed_init && status->code.starts_with("init_") &&
                status->code.ends_with("_accepted") && status->conversation && uses_conversation_contract(),
                std::memory_order_release);
            private_narrator_negotiated_.store(framed_init && status->code.starts_with("init_") &&
                status->code.ends_with("_accepted") && status->private_narrator && uses_private_narrator_contract(),
                std::memory_order_release);
            private_narrator_object_negotiated_.store(framed_init && status->code.starts_with("init_") &&
                status->code.ends_with("_accepted") && status->private_narrator && status->narrator_object &&
                uses_private_narrator_object_contract(), std::memory_order_release);
            player_mood_negotiated_.store(framed_init && status->player_mood && (supported_init || vr_init) &&
                std::ranges::find(options_.capabilities, "control.menu") != options_.capabilities.end() &&
                std::ranges::find(options_.capabilities, "control.player_mood") != options_.capabilities.end(),
                std::memory_order_release);
            everyone_negotiated_.store(framed_init && status->code.starts_with("init_") &&
                status->code.ends_with("_accepted") && status->control_audience && uses_everyone_contract(),
                std::memory_order_release);
            readable_notes_negotiated_.store(supported_init && status->code.starts_with("init_") &&
                status->code.ends_with("_accepted") && status->readable_notes && uses_readable_notes_contract(),
                std::memory_order_release);
            npc_hypnosis_negotiated_.store((supported_init || vr_init) && status->code.starts_with("init_") &&
                status->code.ends_with("_accepted") && status->npc_hypnosis && uses_npc_hypnosis_contract(),
                std::memory_order_release);
            speech_gestures_negotiated_.store(supported_init && status->code.starts_with("init_") &&
                status->code.ends_with("_accepted") && status->speech_gesture &&
                std::ranges::find(options_.capabilities, "speech.gesture.v1") != options_.capabilities.end(),
                std::memory_order_release);
            object_npcs_negotiated_.store((supported_init || vr_init) && status->code.starts_with("init_") &&
                status->code.ends_with("_accepted") && status->object_npcs && uses_object_npc_contract(),
                std::memory_order_release);
            // `/place` reads the position over game RPC, so the server grants it only with rpc.game listed (flat and VR).
            place_names_negotiated_.store(framed_init && status->code.starts_with("init_") &&
                status->code.ends_with("_accepted") && status->place_names &&
                std::ranges::find(options_.capabilities, "rpc.game") != options_.capabilities.end(),
                std::memory_order_release);
            place_editor_negotiated_.store(framed_init && status->code.starts_with("init_") &&
                status->code.ends_with("_accepted") && status->place_names && status->place_editor &&
                std::ranges::find(options_.capabilities, "rpc.game") != options_.capabilities.end(),
                std::memory_order_release);
            agents_deactivate_negotiated_.store(framed_init && options_.protocol_version == 2 &&
                status->code.starts_with("init_") && status->code.ends_with("_accepted") &&
                status->agents_deactivate &&
                std::ranges::find(options_.capabilities, "agents.deactivate.v1") != options_.capabilities.end(),
                std::memory_order_release);
            const bool start_music_perf = !outcome.lines.empty() &&
                std::holds_alternative<protocol_native::Start>(outcome.lines.front().payload) &&
                std::get<protocol_native::Start>(outcome.lines.front().payload).music_performance;
            music_performance_negotiated_.store(framed_init && options_.protocol_version == 2 &&
                status->code.starts_with("init_") && status->code.ends_with("_accepted") &&
                (status->music_performance || start_music_perf) &&
                std::ranges::find(options_.capabilities, "music.performance.v1") != options_.capabilities.end(),
                std::memory_order_release);
            speak_player_lines_.store(framed_init && options_.protocol_version == 2 &&
                status->code.starts_with("init_") && status->code.ends_with("_accepted") &&
                status->speak_player_lines.value_or(false), std::memory_order_release);
            physical_diaries_.store(framed_init && options_.protocol_version == 2 &&
                options_.runtime_variant == "flat" &&
                status->code.starts_with("init_") && status->code.ends_with("_accepted") &&
                status->physical_diaries.value_or(false), std::memory_order_release);
            text_origin_negotiated_.store(supported_init && status->code.starts_with("init_") &&
                status->code.ends_with("_accepted") && status->text_origin &&
                std::ranges::find(options_.capabilities, "speech.text_origin.v1") != options_.capabilities.end(),
                std::memory_order_release);
            name_targeting_negotiated_.store(supported_init && status->code.starts_with("init_") &&
                status->code.ends_with("_accepted") && status->name_targeting &&
                std::ranges::find(options_.capabilities, "speech.name_targeting.v1") != options_.capabilities.end(),
                std::memory_order_release);
            nearby_equipment_negotiated_.store(supported_init && status->code.starts_with("init_") &&
                status->code.ends_with("_accepted") && status->nearby_equipment &&
                std::ranges::find(options_.capabilities, "context.nearby_equipment.v1") != options_.capabilities.end(),
                std::memory_order_release);
            item_effects_negotiated_.store(supported_init && options_.runtime_variant == "flat" && status->code.starts_with("init_") &&
                status->code.ends_with("_accepted") && status->item_effects &&
                std::ranges::find(options_.capabilities, "context.item_effects.v1") != options_.capabilities.end(),
                std::memory_order_release);
            settlements_negotiated_.store((supported_init || vr_runtime) && status->code.starts_with("init_") &&
                status->code.ends_with("_accepted") && status->settlements &&
                std::ranges::find(options_.capabilities, "context.settlements.v1") != options_.capabilities.end(),
                std::memory_order_release);
            merchant_stock_negotiated_.store((supported_init || vr_runtime) && status->code.starts_with("init_") &&
                status->code.ends_with("_accepted") && status->merchant_stock &&
                std::ranges::find(options_.capabilities, "context.merchant_stock.v1") != options_.capabilities.end(),
                std::memory_order_release);
            power_armor_detail_negotiated_.store((supported_init || vr_runtime) && status->code.starts_with("init_") &&
                status->code.ends_with("_accepted") && status->power_armor_detail &&
                std::ranges::find(options_.capabilities, "context.power_armor_detail.v1") != options_.capabilities.end(),
                std::memory_order_release);
            player_stats_negotiated_.store(supported_init && options_.runtime_variant == "flat" && status->code.starts_with("init_") &&
                status->code.ends_with("_accepted") && status->player_stats &&
                std::ranges::find(options_.capabilities, "context.player_stats.v1") != options_.capabilities.end(),
                std::memory_order_release);
            isolated_render_negotiated_.store(supported_init && status->isolated_render &&
                std::ranges::all_of(std::array{"synth.isolated_render.v1", "media.image.upload",
                    "visual_context.capture", "visual_context.portrait"}, [this](std::string_view name) {
                    return std::ranges::find(options_.capabilities, name) != options_.capabilities.end();
                }),
                std::memory_order_release);
            place_vision_negotiated_.store(supported_init && options_.runtime_variant == "flat" && status->code.starts_with("init_") &&
                status->code.ends_with("_accepted") && status->place_vision &&
                std::ranges::find(options_.capabilities, "vision.place_background.v1") != options_.capabilities.end(),
                std::memory_order_release);
            // The places that already have a look; the session seeds its place timers with them.
            place_vision_known_ = place_vision_negotiated_.load(std::memory_order_acquire)
                ? status->place_vision_known : std::nullopt;
            place_vision_known_pending_.store(place_vision_known_.has_value(), std::memory_order_release);
            npc_vision_negotiated_.store(supported_init && options_.runtime_variant == "flat" && status->code.starts_with("init_") &&
                status->code.ends_with("_accepted") && status->npc_vision &&
                std::ranges::find(options_.capabilities, "vision.npc_background.v1") != options_.capabilities.end(),
                std::memory_order_release);
            // The NPCs that already have a look; the session never picks them.
            npc_vision_known_ = npc_vision_negotiated_.load(std::memory_order_acquire)
                ? status->npc_vision_known : std::nullopt;
            npc_vision_known_pending_.store(npc_vision_known_.has_value(), std::memory_order_release);
            npc_view_negotiated_.store(supported_init && options_.runtime_variant == "flat" && status->code.starts_with("init_") &&
                status->code.ends_with("_accepted") && status->npc_view &&
                std::ranges::find(options_.capabilities, "vision.npc_view.v1") != options_.capabilities.end(),
                std::memory_order_release);
            social_tasks_negotiated_.store(supported_init && status->code.starts_with("init_") &&
                status->code.ends_with("_accepted") && status->social_tasks &&
                std::ranges::find(options_.capabilities,"social.tasks.v1")!=options_.capabilities.end() &&
                std::ranges::find(options_.capabilities,"context.saved_anchor")!=options_.capabilities.end() &&
                std::ranges::find(options_.capabilities,"context.location_identity")!=options_.capabilities.end(),std::memory_order_release);
            combat_targets_negotiated_.store(framed_init && status->code.starts_with("init_") &&
                status->code.ends_with("_accepted") && status->combat_targets &&
                std::ranges::find(options_.capabilities, "context.combat_targets") != options_.capabilities.end(),
                std::memory_order_release);
            // VR combat contacts and enemy awareness need the session's own VR token ([VRContext] CombatAwareness).
            const bool vr_combat = vr_runtime &&
                std::ranges::find(options_.capabilities, "context.vr_combat_awareness.v1") != options_.capabilities.end();
            combat_contacts_negotiated_.store((supported_init || vr_combat) && status->code.starts_with("init_") &&
                status->code.ends_with("_accepted") && status->combat_contacts && status->combat_targets &&
                std::ranges::find(options_.capabilities,"context.combat_contacts")!=options_.capabilities.end() &&
                std::ranges::find(options_.capabilities,"context.combat_targets")!=options_.capabilities.end() &&
                std::ranges::find(options_.capabilities,"dialogue.turn_ownership")!=options_.capabilities.end(),std::memory_order_release);
            enemy_awareness_negotiated_.store((supported_init || vr_combat) && status->code.starts_with("init_") &&
                status->code.ends_with("_accepted") && status->enemy_awareness && status->combat_targets &&
                std::ranges::find(options_.capabilities,"context.enemy_awareness")!=options_.capabilities.end() &&
                std::ranges::find(options_.capabilities,"context.combat_targets")!=options_.capabilities.end() &&
                std::ranges::find(options_.capabilities,"dialogue.turn_ownership")!=options_.capabilities.end(),std::memory_order_release);
            // An older server never acknowledges ancestry, so its closed world schema never receives it.
            // Older servers and VR never acknowledge it, so no observed_dialogue key reaches a closed schema.
            dialogue_topic_negotiated_.store(supported_init && status->code == "init_accepted" &&
                status->observed_dialogue && status->dialogue_topic &&
                std::ranges::find(options_.capabilities, "context.dialogue_topic") != options_.capabilities.end(),
                std::memory_order_release);
            observed_dialogue_negotiated_.store(supported_init && options_.runtime_variant == "flat" &&
                status->code.starts_with("init_") && status->code.ends_with("_accepted") && status->observed_dialogue &&
                std::ranges::find(options_.capabilities,"context.observed_dialogue")!=options_.capabilities.end(),
                std::memory_order_release);
            const bool vr_observations = vr_init &&
                std::ranges::find(options_.capabilities, "context.vr_observations.v1") != options_.capabilities.end();
            // VR text readings are their own grant, never implied by the observer's title-only magazines.
            const bool vr_text = vr_init && status->vr_reading_text &&
                std::ranges::find(options_.capabilities, "context.vr_reading_text.v1") != options_.capabilities.end();
            // Reading context is restricted on VR and needs both the capability and the server's explicit grant.
            reading_events_negotiated_.store((supported_init || vr_observations || vr_text) &&
                status->code.starts_with("init_") && status->code.ends_with("_accepted") && status->reading_events &&
                (vr_observations || vr_text || (options_.runtime_variant == "flat" &&
                    std::ranges::find(options_.capabilities,"context.reading_events")!=options_.capabilities.end())),
                std::memory_order_release);
            vr_reading_text_negotiated_.store(vr_text && status->reading_events, std::memory_order_release);
            // World events are restricted on VR and need both the capability and the server's explicit grant.
            const bool vr_world = vr_init && status->activation_events &&
                std::ranges::find(options_.capabilities, "context.world_events.vr.v1") != options_.capabilities.end() &&
                std::ranges::find(options_.capabilities, "context.world_events.activation.v1") != options_.capabilities.end() &&
                std::ranges::find(options_.capabilities, "context.world_events") != options_.capabilities.end();
            world_events_negotiated_.store((supported_init || vr_observations || vr_world) &&
                status->code.starts_with("init_") && status->code.ends_with("_accepted") && status->world_events &&
                (vr_observations || vr_world || (options_.runtime_variant == "flat" &&
                    std::ranges::find(options_.capabilities,"context.world_events")!=options_.capabilities.end())),
                std::memory_order_release);
            // Older servers refuse an unknown kind for the whole list, so the small deeds wait for their own grant.
            detail_events_negotiated_.store(world_events_negotiated_.load(std::memory_order_acquire) && status->detail_events &&
                std::ranges::find(options_.capabilities,"context.world_events.detail.v1")!=options_.capabilities.end(),
                std::memory_order_release);
            vr_detail_events_negotiated_.store(vr_world && world_events_negotiated_.load(std::memory_order_acquire) &&
                status->vr_detail_events &&
                std::ranges::find(options_.capabilities, "context.world_events.vr_detail.v1") != options_.capabilities.end(),
                std::memory_order_release);
            detail_events_v2_negotiated_.store(world_events_negotiated_.load(std::memory_order_acquire) && status->detail_events_v2 &&
                std::ranges::find(options_.capabilities,"context.world_events.detail.v2")!=options_.capabilities.end(),
                std::memory_order_release);
            detail_events_v3_negotiated_.store(world_events_negotiated_.load(std::memory_order_acquire) && status->detail_events_v3 &&
                std::ranges::find(options_.capabilities,"context.world_events.detail.v3")!=options_.capabilities.end(),
                std::memory_order_release);
            activation_events_negotiated_.store(world_events_negotiated_.load(std::memory_order_acquire) && status->activation_events &&
                (supported_init || vr_world) &&
                std::ranges::find(options_.capabilities,"context.world_events.activation.v1")!=options_.capabilities.end(),
                std::memory_order_release);
            perk_events_negotiated_.store(world_events_negotiated_.load(std::memory_order_acquire) && status->perk_events &&
                std::ranges::find(options_.capabilities,"context.world_events.perk.v1")!=options_.capabilities.end(),
                std::memory_order_release);
            player_standing_negotiated_.store((supported_init || vr_runtime) && status->code.starts_with("init_") &&
                status->code.ends_with("_accepted") && status->player_standing &&
                std::ranges::find(options_.capabilities,"context.player_standing.v1")!=options_.capabilities.end(),
                std::memory_order_release);
            illness_events_negotiated_.store(world_events_negotiated_.load(std::memory_order_acquire) && status->illness_events &&
                std::ranges::find(options_.capabilities,"context.world_events.illness.v1")!=options_.capabilities.end(),
                std::memory_order_release);
            magazine_events_negotiated_.store(world_events_negotiated_.load(std::memory_order_acquire) && status->magazine_events &&
                std::ranges::find(options_.capabilities,"context.world_events.magazine.v1")!=options_.capabilities.end(),
                std::memory_order_release);
            speech_events_negotiated_.store(world_events_negotiated_.load(std::memory_order_acquire) && status->speech_events &&
                std::ranges::find(options_.capabilities,"context.world_events.speech.v1")!=options_.capabilities.end(),
                std::memory_order_release);
            discovery_events_negotiated_.store(world_events_negotiated_.load(std::memory_order_acquire) && status->discovery_events &&
                std::ranges::find(options_.capabilities,"context.world_events.discovery.v1")!=options_.capabilities.end(),
                std::memory_order_release);
            radstorm_events_negotiated_.store(world_events_negotiated_.load(std::memory_order_acquire) && status->radstorm_events &&
                std::ranges::find(options_.capabilities,"context.world_events.radstorm.v1")!=options_.capabilities.end(),
                std::memory_order_release);
            pickup_min_caps_.store(world_events_negotiated_.load(std::memory_order_acquire) &&
                std::ranges::find(options_.capabilities,"context.pickup_minimum.v1")!=options_.capabilities.end()
                ? status->pickup_min_caps.value_or(0) : 0U, std::memory_order_release);
            plugin_actions_negotiated_.store((supported_init || vr_init) &&
                status->code.starts_with("init_") && status->code.ends_with("_accepted") && status->plugin_actions &&
                std::ranges::find(options_.capabilities,"action.plugin")!=options_.capabilities.end(),
                std::memory_order_release);
            action_before_reply_negotiated_.store((supported_init || vr_init) &&
                status->code.starts_with("init_") && status->code.ends_with("_accepted") && status->action_before_reply &&
                std::ranges::find(options_.capabilities,"action.before_reply.v1")!=options_.capabilities.end(),
                std::memory_order_release);
            event_comments_negotiated_.store(((supported_init && options_.runtime_variant == "flat") || (vr_init &&
                std::ranges::find(options_.capabilities,"context.world_events.vr.v1")!=options_.capabilities.end())) &&
                status->code.starts_with("init_") && status->code.ends_with("_accepted") && status->event_comments &&
                std::ranges::find(options_.capabilities,"dialogue.event_comments")!=options_.capabilities.end(),
                std::memory_order_release);
            overheard_reactions_negotiated_.store(supported_init && options_.runtime_variant == "flat" &&
                status->code.starts_with("init_") && status->code.ends_with("_accepted") && status->overheard_reactions &&
                std::ranges::find(options_.capabilities,"dialogue.overheard_reactions")!=options_.capabilities.end(),
                std::memory_order_release);
            // Queued replies (message.outbox) are v2 only and need the listing and the server's grant.
            message_outbox_negotiated_.store(supported_init && options_.protocol_version == 2 &&
                status->code.starts_with("init_") && status->code.ends_with("_accepted") && status->message_outbox &&
                std::ranges::find(options_.capabilities,"message.outbox")!=options_.capabilities.end(),
                std::memory_order_release);
            // Game RPC needs the channel and its own listing; a token is kept only when the server granted both.
            if (options_.rpc_game_changed) options_.rpc_game_changed((supported_init || vr_init) && status->code.starts_with("init_") &&
                status->code.ends_with("_accepted") && std::ranges::find(options_.capabilities,"rpc.game")!=options_.capabilities.end() &&
                std::ranges::find(options_.capabilities,"notify.wake")!=options_.capabilities.end() ? status->rpc_game_token : std::string{});
            // Only a server that runs the channel acknowledges it, and only to a client that opted in and listed it.
            set_notify_wake_port((supported_init || vr_init) && status->code.starts_with("init_") && status->code.ends_with("_accepted") &&
                std::ranges::find(options_.capabilities,"notify.wake")!=options_.capabilities.end() ? status->notify_wake_port : 0);
            location_ancestry_negotiated_.store((supported_init || vr_init) && status->code.starts_with("init_") &&
                status->code.ends_with("_accepted") && status->location_ancestry &&
                std::ranges::find(options_.capabilities,"context.location_ancestry")!=options_.capabilities.end() &&
                std::ranges::find(options_.capabilities,"context.location_identity")!=options_.capabilities.end(),std::memory_order_release);
            runtime_actors_negotiated_.store(framed_init && status->code.starts_with("init_") &&
                status->code.ends_with("_accepted") && status->runtime_actors &&
                std::ranges::find(options_.capabilities,"identity.runtime_actors")!=options_.capabilities.end() &&
                std::ranges::find(options_.capabilities,"dialogue.turn_ownership")!=options_.capabilities.end(),std::memory_order_release);
            player_confirm_negotiated_.store((supported_init || vr_runtime) && status->code.starts_with("init_") &&
                status->code.ends_with("_accepted") && status->player_confirm && uses_player_confirm_contract(), std::memory_order_release);
            const bool catalog_granted = (supported_init || vr_init) && status->code.starts_with("init_") &&
                status->code.ends_with("_accepted") && status->location_catalog &&
                std::ranges::find(options_.capabilities,"world.location_catalog")!=options_.capabilities.end();
            location_catalog_negotiated_.store(catalog_granted,std::memory_order_release);
            // The server's verdict on its stored catalog. The session reads it once, on the game thread, and may export;
            // a later init replaces it, and no verdict (or no grant) clears an earlier one.
            location_sync_request_.store(catalog_granted && status->location_sync && status->location_sync->needs_sync
                ? static_cast<std::uint8_t>(status->location_sync->reason) : std::uint8_t{0}, std::memory_order_release);
            rechat_scene_negotiated_.store(framed_init && status->code.starts_with("init_") &&
                status->code.ends_with("_accepted") && status->rechat_scene && uses_rechat_scene_contract(),
                std::memory_order_release);
            manual_group_.store(framed_init && status->manual_group && rechat_scene_ready() &&
                std::ranges::find(options_.capabilities, "dialogue.manual_group.v1") != options_.capabilities.end(),
                std::memory_order_release);
            ambient_npc_negotiated_.store(framed_init && status->code.starts_with("init_") &&
                status->code.ends_with("_accepted") && status->ambient_npc && uses_ambient_npc_contract(),
                std::memory_order_release);
            const bool gift_menu_support=supported_init && status->code=="init_gift_menu_inventory_accepted" && uses_gift_menu_contract();
            gift_menu_negotiated_.store(vr_exchange || gift_menu_support,std::memory_order_release);
            const bool player_item_support = supported_init && (gift_menu_support || status->code == "init_player_item_inventory_accepted") && uses_player_item_contract();
            player_item_negotiated_.store(vr_exchange || player_item_support, std::memory_order_release);
            const bool player_caps_support = supported_init && (player_item_support || status->code == "init_player_caps_inventory_accepted") && uses_player_caps_contract();
            player_caps_negotiated_.store(vr_exchange || player_caps_support, std::memory_order_release);
            trade_negotiated_.store((vr_exchange || player_caps_support) && status->trade_confirmation && uses_trade_contract(), std::memory_order_release);
            const bool caps_support = supported_init && (gift_menu_support || player_item_support || player_caps_support || status->code == "init_caps_inventory_accepted") && uses_caps_contract();
            caps_negotiated_.store(vr_exchange || caps_support, std::memory_order_release);
            const bool transfer_support = supported_init && (gift_menu_support || player_item_support || caps_support || status->code == "init_transfer_inventory_accepted") && uses_transfer_contract();
            transfer_negotiated_.store(vr_exchange || transfer_support, std::memory_order_release);
            const bool consumption_support = supported_init && (transfer_support || status->code == "init_consume_inventory_accepted") &&
                uses_consumption_contract();
            consumption_negotiated_.store(vr_exchange || consumption_support, std::memory_order_release);
            const bool action_inventory_support = supported_init && (transfer_support || consumption_support || status->code == "init_action_inventory_accepted") &&
                uses_action_inventory_contract();
            action_inventory_negotiated_.store(action_inventory_support || vr_equipment, std::memory_order_release);
            const auto worn_capability = vr_equipment ? "action.vr_worn_gear.v1" : "action.worn_gear.v1";
            worn_gear_negotiated_.store((action_inventory_support || vr_equipment) && status->worn_gear &&
                std::ranges::find(options_.capabilities, worn_capability) != options_.capabilities.end() &&
                std::ranges::find(options_.capabilities, "action.unequip_item") != options_.capabilities.end(),
                std::memory_order_release);
            const bool inventory_support = supported_init && (action_inventory_support || status->code == "init_inventory_512_accepted") &&
                std::ranges::find(options_.capabilities, "context.inventory_512") != options_.capabilities.end();
            // VR 1.2.72 takes 512 rows with its own inventory acknowledgement; that implies no flat feature.
            extended_inventory_negotiated_.store(inventory_support || (vr_equipment &&
                std::ranges::find(options_.capabilities, "context.inventory_512") != options_.capabilities.end()),
                std::memory_order_release);
            const bool actor_support = supported_init && (action_inventory_support || inventory_support || status->code == "init_actor_events_accepted") &&
                std::ranges::find(options_.capabilities, "context.actor_events") != options_.capabilities.end();
            // Keep flat inventory and quest status implications isolated from the narrow VR grant.
            const bool vr_returns = vr_init && status->actor_resurrections &&
                std::ranges::find(options_.capabilities, "context.actor_events") != options_.capabilities.end() &&
                std::ranges::find(options_.capabilities, "context.actor_events.resurrected.v1") != options_.capabilities.end();
            observed_deaths_negotiated_.store(vr_returns && status->observed_deaths &&
                std::ranges::find(options_.capabilities, "context.actor_events.observed_death.v1") != options_.capabilities.end(),
                std::memory_order_release);
            actor_events_negotiated_.store(actor_support || vr_returns, std::memory_order_release);
            actor_resurrections_negotiated_.store((actor_support || vr_returns) && status->actor_resurrections &&
                std::ranges::find(options_.capabilities, "context.actor_events.resurrected.v1") != options_.capabilities.end(),
                std::memory_order_release);
            vr_wait_negotiated_.store(vr_init && status->vr_wait && native_turn_ready(), std::memory_order_release);
            const bool vr_quests = vr_init && status->vr_quest_stage &&
                std::ranges::find(options_.capabilities, "context.vr_quest_stage.v1") != options_.capabilities.end();
            vr_journal_v2_.store(vr_quests && status->vr_journal && status->vr_journal_v2 &&
                std::ranges::find(options_.capabilities, "context.vr_journal.v2") != options_.capabilities.end(),
                std::memory_order_release);
            vr_journal_negotiated_.store(vr_quests && status->vr_journal &&
                std::ranges::find(options_.capabilities, "context.vr_journal.v1") != options_.capabilities.end(),
                std::memory_order_release);
            quest_events_negotiated_.store(vr_quests || (supported_init &&
                (action_inventory_support || inventory_support || actor_support || status->code == "init_quest_events_accepted" || status->code == "init_quest_events_tracking_accepted" || status->code == "init_quest_reactions_accepted" || status->code == "init_player_events_accepted" || status->code == "init_player_reactions_accepted") &&
                std::ranges::find(options_.capabilities, "context.quest_events") != options_.capabilities.end()),
                std::memory_order_release);
            quest_tracking_negotiated_.store(supported_init &&
                (action_inventory_support || inventory_support || actor_support || status->code == "init_quest_tracking_accepted" || status->code == "init_quest_events_tracking_accepted" || status->code == "init_quest_reactions_accepted" || status->code == "init_player_events_accepted" || status->code == "init_player_reactions_accepted") &&
                std::ranges::find(options_.capabilities, "context.quest_tracking") != options_.capabilities.end(),
                std::memory_order_release);
            const bool vr_quest_reactions = vr_quests && status->vr_journal && status->vr_journal_v2 &&
                status->vr_quest_reactions &&
                std::ranges::find(options_.capabilities, "context.vr_journal.v2") != options_.capabilities.end() &&
                std::ranges::find(options_.capabilities, "dialogue.quest_reactions") != options_.capabilities.end();
            quest_reactions_negotiated_.store(vr_quest_reactions ||
                (supported_init && (action_inventory_support || inventory_support || actor_support || status->code == "init_quest_reactions_accepted" || status->code == "init_player_events_accepted" || status->code == "init_player_reactions_accepted") &&
                quest_tracking_negotiated_.load(std::memory_order_acquire) &&
                std::ranges::find(options_.capabilities, "dialogue.quest_reactions") != options_.capabilities.end()),
                std::memory_order_release);
            player_events_negotiated_.store(vr_player || (supported_init && (action_inventory_support || inventory_support || actor_support || status->code == "init_player_events_accepted" || status->code == "init_player_reactions_accepted") &&
                std::ranges::find(options_.capabilities, "context.player_events") != options_.capabilities.end()),
                std::memory_order_release);
            player_reactions_negotiated_.store((vr_player || (supported_init && (action_inventory_support || inventory_support || actor_support || status->code == "init_player_reactions_accepted"))) &&
                player_events_negotiated_.load(std::memory_order_acquire) &&
                std::ranges::find(options_.capabilities, "dialogue.player_reactions") != options_.capabilities.end(),
                std::memory_order_release);
            companion_comments_negotiated_.store((supported_init || vr_player) && status->code.starts_with("init_") &&
                status->code.ends_with("_accepted") && status->companion_combat_comments &&
                player_reactions_negotiated_.load(std::memory_order_acquire) &&
                std::ranges::find(options_.capabilities, "dialogue.companion_combat_comments") != options_.capabilities.end(),
                std::memory_order_release);
            party_reactions_negotiated_.store(((supported_init && options_.runtime_variant == "flat") || vr_player) &&
                status->code.starts_with("init_") && status->code.ends_with("_accepted") && status->party_reactions &&
                player_reactions_negotiated_.load(std::memory_order_acquire) && event_comments_negotiated_.load(std::memory_order_acquire) &&
                std::ranges::find(options_.capabilities, "dialogue.party_reactions") != options_.capabilities.end(),
                std::memory_order_release);
            // Grant only after the continuation contract and the init owner are both known.
            if (options_.spectator_changed) {
                const bool bound = framed_init && status->code.starts_with("init_") && status->code.ends_with("_accepted") &&
                    status->spectator && !halted_.load(std::memory_order_acquire) &&
                    (!uses_rechat_scene_contract() || rechat_scene_ready()) &&
                    (!cancellation.generation().valid() ||
                        (cancellation.generation().value() == generation && !cancellation.is_cancelled())) &&
                    std::ranges::find(options_.capabilities, "dialogue.spectator.v1") != options_.capabilities.end();
                options_.spectator_changed(generation, bound ? status->spectator : std::nullopt);
            }
            // protocol.capabilities_max.v1: any framed answer, or a failed init that listed more than 128, decides the limit.
            if (options_.capabilities_max_changed && (framed_init || options_.capabilities.size() > 128))
                options_.capabilities_max_changed(framed_init && status->code.starts_with("init_") &&
                    status->code.ends_with("_accepted") && status->capabilities_max == 256 &&
                    std::ranges::find(options_.capabilities, "protocol.capabilities_max.v1") != options_.capabilities.end() ? 256U : 128U);
            // Publish only after all mandatory init checks, including the continuation contract.
            // A headset grant permits only the direct draft route, never desktop menu access.
            if (vr_init && status->chat_suggestions && generation_ == generation && !halted_.load() &&
                cancellation.generation().value() == generation && !cancellation.is_cancelled() &&
                (!uses_rechat_scene_contract() || rechat_scene_ready()) &&
                std::ranges::contains(options_.capabilities, "control.menu") &&
                std::ranges::contains(options_.capabilities, "dialogue.vr_suggestions.v1"))
                paired_menu_grant_.store(std::make_shared<const MenuGrant>(MenuGrant{cancellation, false, false, true}),
                    std::memory_order_release);
            if (supported_init && status->paired_menu_routes && status->code.starts_with("init_") &&
                status->code.ends_with("_accepted") && (!uses_rechat_scene_contract() || rechat_scene_ready()) &&
                std::ranges::find(options_.capabilities, "menu.profile_scene.v1") != options_.capabilities.end() &&
                generation_ == generation && !halted_.load(std::memory_order_acquire) &&
                (!cancellation.generation().valid() ||
                    (cancellation.generation().value() == generation && !cancellation.is_cancelled())))
                paired_menu_grant_.store(std::make_shared<const MenuGrant>(MenuGrant{cancellation,
                    status->menu_portraits && std::ranges::find(options_.capabilities, "menu.portrait.v1") != options_.capabilities.end(),
                    status->menu_known_profiles && std::ranges::find(options_.capabilities, "menu.known_profiles.v2") != options_.capabilities.end(),
                    status->chat_suggestions && std::ranges::find(options_.capabilities, "dialogue.suggestions.v1") != options_.capabilities.end(),
                    status->menu_known_profiles && status->menu_known_cards &&
                        std::ranges::contains(options_.capabilities, "menu.known_profiles.v2") &&
                        std::ranges::contains(options_.capabilities, "menu.known_cards.v3")}),
                    std::memory_order_release);
        }
        // Capabilities must match init: an unacknowledged scene contract cannot silently downgrade.
        if (outcome.status == RequestStatus::complete && uses_rechat_scene_contract() && !rechat_scene_ready()) {
            std::scoped_lock state_lock{state_mutex_};
            initialized_ = false;
            halted_.store(true, std::memory_order_release);
            outcome.status = RequestStatus::malformed_response;
            outcome.detail = "server did not acknowledge fresh continuation scenes";
        }
        return outcome;
    }

    [[nodiscard]] RequestOutcome publish_context(
        std::uint64_t sequence,
        std::string playthrough_id,
        const protocol_native::Identity& player,
        const std::optional<protocol_native::Identity>& target,
        const std::vector<protocol_native::Identity>& audience,
        const std::vector<protocol_native::ActorState>& actor_states,
        const std::optional<protocol_native::WorldState>& world,
        const std::vector<protocol_native::QuestState>& active_quests,
        const std::vector<protocol_native::NearbyItemState>& nearby_items,
        const std::vector<protocol_native::PointOfInterestState>& points_of_interest,
        LineCallback callback = {}, core::CancellationToken cancellation = {},
        const std::optional<core::SavedContext>& loaded_context = std::nullopt,
        std::string active_quests_observation = {},
        std::string nearby_items_observation = {}, std::string points_of_interest_observation = {},
        std::string audience_observation = {},
        const std::optional<protocol_native::NativeQuestBatch>& quest_events = std::nullopt,
        const std::optional<protocol_native::NativePlayerEvent>& player_event = std::nullopt,
        const std::optional<protocol_native::NativeActorBatch>& actor_events = std::nullopt,
        const std::optional<protocol_native::NativeDialogueObservation>& observed_dialogue = std::nullopt,
        const std::optional<protocol_native::NativeReadingEvent>& reading_event = std::nullopt,
        const std::vector<protocol_native::NativeWorldEvent>& world_events = {},
        const std::optional<protocol_native::ScheduleArrival>& schedule_arrival = std::nullopt,
        const std::vector<protocol_native::WayOut>& ways_out = {},
        std::optional<bool> group_roster_selected = std::nullopt,
        const std::optional<protocol_native::Settlements>& settlements = std::nullopt,
        const std::optional<protocol_native::MerchantStock>& merchant_stock = std::nullopt,
        const std::optional<protocol_native::PowerArmorDetail>& power_armor_detail = std::nullopt,
        const std::optional<protocol_native::PlayerStats>& player_stats = std::nullopt) {
        std::scoped_lock turn_lock{dialogue_turn_mutex_};
        std::string request_id;
        std::string turn_id;
        std::string body;
        std::uint64_t generation{};
        protocol_native::EventContext publication_context;
        bool tracking_supported{}, vr_journal_supported{}, extended_journal{};
        bool inventory_supported{};
        bool combat_targets_supported{};
        bool companion_supported{};
        bool combat_contacts_supported{};
        bool enemy_awareness_supported{};
        bool actor_stats_supported{};
        bool actor_condition_supported{};
        bool survival_needs_supported{};
        bool location_ancestry_supported{};
        {
            std::scoped_lock state_lock{state_mutex_};
            require_ready();
            // Zero requests a publication-order ID, independent of captured frame order.
            if (quest_events && !quest_events_ready())
                throw std::invalid_argument{"server did not acknowledge native quest support"};
            if (player_event && !player_events_ready())
                throw std::invalid_argument{"server did not acknowledge native player event support"};
            if (actor_events && options_.runtime_variant == "vr" && actor_events->capture && !observed_deaths_ready() &&
                std::ranges::any_of(actor_events->capture->events, [](const auto& record) {
                    return record.evidence.kind == core::ActorEventKind::death;
                })) throw std::invalid_argument{"server did not acknowledge observed deaths"};
            if (actor_events && !actor_events_ready())
                throw std::invalid_argument{"server did not acknowledge native actor event support"};
            if (observed_dialogue && observed_dialogue->topic_kind && !dialogue_topic_ready())
                throw std::invalid_argument{"server did not acknowledge dialogue topic support"};
            if (observed_dialogue && !observed_dialogue_ready())
                throw std::invalid_argument{"server did not acknowledge observed dialogue support"};
            if (reading_event && !reading_events_ready())
                throw std::invalid_argument{"server did not acknowledge reading event support"};
            if (!world_events.empty() && !world_events_ready())
                throw std::invalid_argument{"server did not acknowledge world event support"};
            if (options_.runtime_variant == "vr" && std::ranges::any_of(world_events, [&](const auto& value) {
                    return core::vr_rest_event(value.event) ? !vr_rest_ready() : !activation_events_ready(); }))
                throw std::invalid_argument{"server did not acknowledge this VR observation"};
            if (!detail_events_ready() && std::ranges::any_of(world_events, [](const auto& value) {
                    return core::world_event_detail_kind(value.event.kind); }))
                throw std::invalid_argument{"server did not acknowledge detail world event support"};
            if (!detail_events_v2_ready() && std::ranges::any_of(world_events, [](const auto& value) {
                    return core::world_event_detail_v2_kind(value.event.kind); }))
                throw std::invalid_argument{"server did not acknowledge settlement and harvest world event support"};
            if (!detail_events_v3_ready() && std::ranges::any_of(world_events, [](const auto& value) {
                    return core::world_event_detail_v3_kind(value.event.kind); }))
                throw std::invalid_argument{"server did not acknowledge addiction world event support"};
            if (!activation_events_ready() && std::ranges::any_of(world_events, [](const auto& value) {
                    return core::world_event_activation_kind(value.event.kind); }))
                throw std::invalid_argument{"server did not acknowledge activator world event support"};
            if (!perk_events_ready() && std::ranges::any_of(world_events, [](const auto& value) {
                    return core::world_event_perk_kind(value.event.kind); }))
                throw std::invalid_argument{"server did not acknowledge perk world event support"};
            if (!illness_events_ready() && std::ranges::any_of(world_events, [](const auto& value) {
                    return core::world_event_illness_kind(value.event.kind); }))
                throw std::invalid_argument{"server did not acknowledge illness world event support"};
            if (!magazine_events_ready() && std::ranges::any_of(world_events, [](const auto& value) {
                    return core::world_event_magazine_kind(value.event.kind); }))
                throw std::invalid_argument{"server did not acknowledge magazine world event support"};
            if (!speech_events_ready() && std::ranges::any_of(world_events, [](const auto& value) {
                    return core::world_event_speech_kind(value.event.kind); }))
                throw std::invalid_argument{"server did not acknowledge speech world event support"};
            if (!discovery_events_ready() && std::ranges::any_of(world_events, [](const auto& value) {
                    return core::world_event_discovery_kind(value.event.kind); }))
                throw std::invalid_argument{"server did not acknowledge discovery world event support"};
            if (!radstorm_events_ready() && std::ranges::any_of(world_events, [](const auto& value) {
                    return core::world_event_radstorm_kind(value.event.kind); }))
                throw std::invalid_argument{"server did not acknowledge radstorm world event support"};
            if (cancellation.generation().valid() && cancellation.generation().value() != generation_)
                throw std::invalid_argument{"context owner belongs to another runtime generation"};
            if (sequence == 0) sequence = publication_sequence_ + 1;
            if (sequence > 9'007'199'254'740'991ULL)
                throw std::invalid_argument{"context sequence is out of bounds"};
            if (sequence <= context_sequence_) throw std::invalid_argument{"context sequence must advance"};
            publication_sequence_ = std::max(publication_sequence_, sequence);
            request_id = next_id("context");
            turn_id = "turn:context:" + std::to_string(sequence);
            generation = generation_;
            publication_context = context(request_id, turn_id);
            tracking_supported = quest_tracking_ready();
            vr_journal_supported = vr_journal_ready();
            extended_journal = vr_journal_v2_.load(std::memory_order_acquire);
            inventory_supported = extended_inventory_ready();
            combat_targets_supported = combat_targets_ready();
            combat_contacts_supported = combat_contacts_ready();
            enemy_awareness_supported = enemy_awareness_ready();
            actor_stats_supported = actor_stats_ready();
            actor_condition_supported = actor_condition_ready();
            survival_needs_supported = survival_needs_ready();
            companion_supported = companion_comments_ready();
            location_ancestry_supported = location_ancestry_ready();
        }
        // Participant evidence goes only to a server that acknowledged the companion contract.
        auto negotiated_player_event = player_event;
        if (negotiated_player_event && !companion_supported) negotiated_player_event->transition.participants.clear();
        // Game-thread readiness/interruption shares state_mutex_: do not hold it for snapshot copies or encoding.
        // request_mutex_ still serializes publication and initialization; send_event rechecks cancellation/retirement.
        auto negotiated_quests = active_quests;
        // Legacy observers report only one positive witness, never a terminal state.
        if (!vr_journal_supported || active_quests_observation != "partial") {
            for (auto& quest : negotiated_quests) {
                if (!quest.vr_journal) continue;
                quest.vr_journal.reset();
                if (quest.active_objectives) quest.active_objectives = 1;
                else quest.objectives_observation = "unavailable";
            }
        } else if (!extended_journal) {
            // Keep a displayed witness for stage delivery even if lower indices are terminal.
            for (auto& quest : negotiated_quests) {
                if (!quest.vr_journal || quest.vr_journal->rows.size() <= 4) continue;
                auto& rows = quest.vr_journal->rows;
                std::stable_partition(rows.begin(), rows.end(), [](const auto& row) { return row.second == "displayed"; });
                rows.resize(4);
                std::ranges::sort(rows);
                quest.active_objectives = std::min<std::uint64_t>(quest.active_objectives, 4);
            }
        }
        if (!tracking_supported) for (auto& quest : negotiated_quests) quest.tracked.reset();
        auto negotiated_world = world;
        if (negotiated_world && !location_ancestry_supported) negotiated_world->location_ancestry.reset();
        if (negotiated_world && !player_standing_ready()) negotiated_world->player_standing.clear();
        auto negotiated_states = actor_states;
        const std::size_t inventory_limit = inventory_supported ? 512 : 32;
        for (auto& state : negotiated_states) {
            if (!combat_targets_supported) state.combat_target.reset();
            if (!combat_contacts_supported) state.combat_contacts.reset();
            if (!enemy_awareness_supported) state.enemy_awareness.reset();
            if (!actor_stats_supported) state.actor_stats.reset();
            if (!actor_condition_supported) state.actor_condition.reset();
            if (!survival_needs_supported && state.actor_condition) state.actor_condition->survival.reset();
            if (state.inventory.size() <= inventory_limit) continue;
            state.inventory.resize(inventory_limit);
            state.inventory_observation = "partial";
        }
        // identity.runtime_actors: an 0xFF talk target or audience member carries its SYNTH id; one without an id yet is
        // asked for, and the game thread names it before a later snapshot (the server keeps the untyped one pending).
        auto typed_target = target;
        auto typed_audience = audience;
        if (runtime_actors_ready()) {
            const auto attach = [](protocol_native::Identity& actor) {
                std::uint32_t form{};
                if (actor.form_id.size() != 10 || !actor.form_id.starts_with("0xFF")) return;
                const auto parsed = std::from_chars(actor.form_id.data() + 2, actor.form_id.data() + 10, form, 16);
                if (parsed.ec != std::errc{} || parsed.ptr != actor.form_id.data() + 10) return;
                actor.runtime_actor_id = core::runtime_actor_store().id_for(form);
                if (actor.runtime_actor_id.empty()) (void)core::runtime_actor_store().want(form);
            };
            if (typed_target) attach(*typed_target);
            for (auto& actor : typed_audience) attach(actor);
        }
        // Run only on the worker: bound the actual encoded request, including escaped names.
        // Never mutate the captured snapshot or describe a trimmed inventory as complete.
        for (;;) {
            try {
                body = protocol_native::encode_context(
                    publication_context, playthrough_id, sequence, player, typed_target,
                    typed_audience, negotiated_states, negotiated_world, negotiated_quests, nearby_items, points_of_interest, loaded_context,
                    active_quests_observation, nearby_items_observation,
                    points_of_interest_observation, audience_observation, quest_events, negotiated_player_event, actor_events,
                    observed_dialogue, reading_event, world_events, schedule_arrival, ways_out, group_roster_selected,
                    settlements_ready() ? settlements : std::nullopt,
                    merchant_stock_ready() ? merchant_stock : std::nullopt,
                    {},
                    power_armor_detail_ready() ? power_armor_detail : std::nullopt,
                    player_stats_ready() ? player_stats : std::nullopt);
                if (body.size() <= 1'048'576) break;
            } catch (const json::ByteLimitError&) {
                // The bounded writer stops before allocating an oversized body. Other errors propagate.
            }
            auto largest = std::ranges::max_element(negotiated_states, {}, [](const auto& state) { return state.inventory.size(); });
            if (largest == negotiated_states.end() || largest->inventory.empty())
                throw std::invalid_argument{"context exceeds server request byte limit"};
            largest->inventory.resize(largest->inventory.size() / 2);
            largest->inventory_observation = "partial";
        }
        // While replacing a context its sequence is ahead of context_sequence_, so neither receipt is usable.
        ContextReceipt pending;
        if (options_.protocol_version == 2) {
            // Only a published target or listener with its own base state can authorize a profile.
            std::vector<ContextActor> actors;
            std::vector<ContextActor> director_actors;
            {
                if (runtime_variant() == "flat") actors.reserve(negotiated_states.size());
                for (auto& state : negotiated_states) {
                    const auto matches = [&](const protocol_native::Identity& id) {
                        return id.form_id == state.actor.form_id && id.origin_plugin == state.actor.origin_plugin &&
                               id.playthrough_id == playthrough_id && state.actor.playthrough_id == playthrough_id;
                    };
                    const auto found = std::ranges::find_if(typed_audience, matches);
                    const auto* id = typed_target && matches(*typed_target) ? &*typed_target :
                                     found != typed_audience.end() ? &*found : nullptr;
                    if (!id || (id->form_id.starts_with("0xFF") &&
                                (!runtime_actors_ready() || id->runtime_actor_id.empty()))) continue;
                    ContextActor actor{id->form_id, id->origin_plugin, std::move(state.base_form_id),
                                       std::move(state.base_origin_plugin), id->runtime_actor_id};
                    if (state.alive && !state.disabled && !state.in_combat && !state.hostile_to_player &&
                        id->runtime_actor_id.empty() && state.actor.runtime_actor_id.empty())
                        director_actors.push_back(actor);
                    if (runtime_variant() == "flat" || suggestions_ready()) actors.push_back(std::move(actor));
                }
            }
            pending = std::make_shared<const AcknowledgedContext>(AcknowledgedContext{
                runtime_session_id(), playthrough_id, request_id, core::RuntimeGeneration::from_value(generation),
                sequence, negotiated_world ? negotiated_world->scene : std::nullopt, std::move(actors),
                typed_target && typed_target->playthrough_id == playthrough_id &&
                    typed_target->runtime_actor_id.empty()
                    ? std::make_optional(std::pair{typed_target->form_id, typed_target->origin_plugin}) : std::nullopt,
                turn_id, cancellation, std::move(director_actors)});
            std::scoped_lock lock{state_mutex_};
            if (!halted_.load() && !(cancellation.generation().valid() && cancellation.is_cancelled())) {
                std::scoped_lock receipt_lock{context_receipt_mutex_};
                published_context_ = pending;
            }
        }
        auto outcome = send_event(request_id, turn_id, generation, std::move(body),
                                  std::move(callback), true, "/main.php", {generation, 0, cancellation});
        if ((player_event || actor_events || observed_dialogue || reading_event || !world_events.empty()) && outcome.status == RequestStatus::complete && !context_accepted(outcome)) {
            outcome.status = RequestStatus::malformed_response;
            outcome.detail = "native event context acknowledgement is missing";
        }
        std::optional<std::vector<protocol_native::Identity>> synced_deactivated;
        {
            std::scoped_lock state_lock{state_mutex_};
            if (generation_ == generation) {
                std::scoped_lock receipt_lock{context_receipt_mutex_};
                if (outcome.status == RequestStatus::complete) {
                    context_sequence_ = sequence;
                    outcome.context_binding = {generation, sequence, cancellation, turn_id, request_id};
                }
                // Settle only our replacement. A cancel may already have revoked it.
                if (pending && published_context_ == pending) {
                    if (context_accepted(outcome) && !halted_.load() &&
                        !(cancellation.generation().valid() && cancellation.is_cancelled())) {
                        context_refresh_attempts_.reset();
                    } else {
                        published_context_.reset();
                        if (!context_refresh_attempts_) context_refresh_attempts_ = 2;
                    }
                }
                if (context_accepted(outcome) && agents_deactivate_ready() && !halted_.load() &&
                    !(cancellation.generation().valid() && cancellation.is_cancelled())) {
                    for (const auto& line : outcome.lines) {
                        if (const auto* status = std::get_if<protocol_native::Status>(&line.payload);
                            status && status->code == "context_accepted" && status->deactivated_actors) {
                            synced_deactivated = *status->deactivated_actors;
                            break;
                        }
                    }
                }
            }
        }
        if (synced_deactivated && options_.deactivated_actors_synced) {
            options_.deactivated_actors_synced(generation, playthrough_id, std::move(*synced_deactivated));
        }
        return outcome;
    }

    // Exact context ACK: a complete response with one context_accepted status, framing lines and, when
    // negotiated, social offers. Ordinary legacy publications may complete without it.
    [[nodiscard]] bool context_accepted(const RequestOutcome& outcome) const {
        if (outcome.status != RequestStatus::complete) return false;
        std::size_t accepted{};
        const bool valid=std::ranges::all_of(outcome.lines,[&](const auto& line) {
            if(const auto* status=std::get_if<protocol_native::Status>(&line.payload)) {
                if(status->code!="context_accepted")return false;
                ++accepted;return true;
            }
            return std::holds_alternative<protocol_native::Start>(line.payload)||std::holds_alternative<protocol_native::End>(line.payload)||
                (social_tasks_ready()&&std::holds_alternative<protocol_native::SocialTaskOffer>(line.payload));
        });
        return valid && accepted==1;
    }

    [[nodiscard]] RequestOutcome send_text(std::string text, LineCallback callback = {},
                                            ContextBinding binding = {}, const protocol_native::ControlSelection& selection = {},
                                            protocol_native::TextIntent intent = protocol_native::TextIntent::unmarked,
                                            const protocol_native::PlayerAction* action = nullptr,
                                            std::optional<std::string> performer_role = std::nullopt) {
        std::scoped_lock turn_lock{dialogue_turn_mutex_};
        std::string request_id;
        std::string turn_id;
        std::string body;
        std::uint64_t generation{};
        std::uint32_t turn_timeout_ms{};
        {
            std::scoped_lock state_lock{state_mutex_};
            require_ready();
            if (text.empty() || text.size() > 4096) throw std::invalid_argument{"dialogue text is out of bounds"};
            if (intent == protocol_native::TextIntent::suggestion && !suggestions_ready())
                throw std::invalid_argument{"the server did not acknowledge Auto Chat suggestions"};
            if (intent == protocol_native::TextIntent::conversation && !native_turn_ready())
                throw std::invalid_argument{"the server did not accept native conversation turns"};
            if (!selection.mood.key().empty() && !player_mood_ready())
                throw std::invalid_argument{"the server did not acknowledge player mood"};
            if (selection.audience != protocol_native::AudienceIntent::normal && !everyone_ready())
                throw std::invalid_argument{"the server did not acknowledge the Everyone audience"};
            request_id = next_id("text");
            turn_id = binding.turn_id.empty() ? next_id("turn") : binding.turn_id;
            generation = generation_;
            bind_player_route(turn_id, selection);
            auto effective_selection = selection;
            auto effective_role = uses_music_performance_contract()
                ? (performer_role ? std::move(performer_role) : selection.performer_role)
                : std::nullopt;
            effective_selection.performer_role.reset();
            turn_timeout_ms = effective_turn_timeout_ms(options_.request_timeout_ms, effective_role.has_value());
            body = protocol_native::encode_input_text(carrier_context(request_id, turn_id, binding), std::move(text),
                                                      effective_selection, intent,
                                                      text_origin_negotiated_.load(std::memory_order_acquire), action,
                                                      std::move(effective_role));
        }
        return send_event(request_id, turn_id, generation, std::move(body), std::move(callback), true, "/main.php", binding, true,
                          turn_timeout_ms);
    }

    // Worker-only, fail-closed delivery receipt, sent once and never retried or recovered. A transport failure leaves
    // the outcome unknown, because the server may already have committed it with its heard row. Callers raise the
    // save checkpoint frontier only for an exact speech_receipt_accepted reply that stored "spoken".
    // Runs concurrently with active dialogue turns (does not take dialogue_turn_mutex_).
    [[nodiscard]] RequestOutcome send_speech_receipt(const protocol_native::SpeechReceipt& receipt, ContextBinding binding) {
        std::string request_id, turn_id, body;
        std::uint64_t generation{};
        {
            std::scoped_lock state_lock{state_mutex_};
            require_ready();
            // Either negotiated receipt contract (/talk or ordinary delivery receipts) may send; the encoder rechecks it.
            if ((!native_turn_ready() && !delivery_receipts_ready()) || binding.generation != generation_ || binding.sequence == 0 ||
                binding.turn_id.empty())
                throw std::invalid_argument{"speech receipt owner is not current"};
            request_id = next_id("receipt");
            turn_id = binding.turn_id;
            generation = generation_;
            body = protocol_native::encode_speech_receipt(context(request_id, turn_id, binding), receipt);
        }
        return send_event(request_id, turn_id, generation, std::move(body), {}, true, "/main.php", binding, false, 5000);
    }

    // Network worker: one location catalog batch or first-entry upsert. Unbound to a context, so it needs only the
    // negotiated capability and a live generation. Never retried here: the export decides what to do with a failed batch.
    [[nodiscard]] RequestOutcome send_location_catalog(const protocol_native::LocationCatalogRequest& request) {
        // Its own lock: a slow export batch must never hold the dialogue request mutex. Ids come from next_id under the
        // short state lock, and the event is unbound, so nothing here orders against dialogue requests.
        std::scoped_lock catalog_lock{location_request_mutex_};
        std::string request_id, turn_id, body;
        std::uint64_t generation{};
        {
            std::scoped_lock state_lock{state_mutex_};
            require_ready();
            if (!location_catalog_ready()) throw std::invalid_argument{"location catalog is not negotiated"};
            request_id = next_id("locations");
            turn_id = next_id("turn");
            generation = generation_;
            body = protocol_native::encode_location_catalog(context(request_id, turn_id), request);
        }
        return send_event(request_id, turn_id, generation, std::move(body), {}, true, "/main.php", {}, false, 15000);
    }

    // Network worker: one runtime_actor_register, _retire or _sync event (identity.runtime_actors). Unbound, its own lock, and
    // never retried here; the caller requeues what a failed send did not deliver. Results are the runtime_actor_result lines.
    [[nodiscard]] std::vector<protocol_native::RuntimeActorResult> send_runtime_actor(
        const std::function<std::string(const protocol_native::EventContext&)>& encode, bool& delivered) {
        std::scoped_lock actor_lock{runtime_actor_mutex_};
        delivered = false;
        std::string request_id, turn_id, body;
        std::uint64_t generation{};
        {
            std::scoped_lock state_lock{state_mutex_};
            require_ready();
            if (!runtime_actors_ready()) throw std::invalid_argument{"runtime actors are not negotiated"};
            request_id = next_id("runtime-actor");
            turn_id = next_id("turn");
            generation = generation_;
            body = encode(context(request_id, turn_id));
        }
        const auto outcome = send_event(request_id, turn_id, generation, std::move(body), {}, true, "/main.php", {}, false, 10000);
        std::vector<protocol_native::RuntimeActorResult> results;
        if (outcome.status != RequestStatus::complete) return results;
        delivered = true;
        for (const auto& line : outcome.lines) {
            const auto* status = std::get_if<protocol_native::Status>(&line.payload);
            if (!status) continue;
            if (auto result = protocol_native::runtime_actor_result(*status)) results.push_back(std::move(*result));
        }
        return results;
    }

    // Network worker: one object NPC event (npc.object.v1), registration or listing. Unbound, its own lock, and never retried
    // here: a lost registration answer leaves the outcome unknown, and registering again is refused as object_npc_exists.
    [[nodiscard]] RequestOutcome send_npc_add(const std::function<std::string(const protocol_native::EventContext&)>& encode) {
        std::scoped_lock npc_lock{object_npc_mutex_};
        std::string request_id, turn_id, body;
        std::uint64_t generation{};
        {
            std::scoped_lock state_lock{state_mutex_};
            require_ready();
            if (!object_npcs_ready()) throw std::invalid_argument{"object npcs are not negotiated"};
            request_id = next_id("npc-add");
            turn_id = next_id("turn");
            generation = generation_;
            body = encode(context(request_id, turn_id));
        }
        return send_event(request_id, turn_id, generation, std::move(body), {}, true, "/main.php", {}, false, 15000);
    }

    // Network worker: one `/place` request. Unbound, its own lock, and never retried here: a lost answer leaves the outcome
    // unknown, and naming the place again is refused as name_taken.
    [[nodiscard]] RequestOutcome send_place_name(std::string_view name, std::string_view description) {
        std::scoped_lock place_lock{place_name_mutex_};
        std::string request_id, turn_id, body;
        std::uint64_t generation{};
        {
            std::scoped_lock state_lock{state_mutex_};
            require_ready();
            if (!place_names_ready()) throw std::invalid_argument{"place names are not negotiated"};
            request_id = next_id("place-name");
            turn_id = next_id("turn");
            generation = generation_;
            body = protocol_native::encode_place_name(context(request_id, turn_id), name, description);
        }
        return send_event(request_id, turn_id, generation, std::move(body), {}, true, "/main.php", {}, false, 15000);
    }

    // Network worker: one Custom Location card request (place_name with an action), on the `/place` lock. Unbound and never
    // retried here: the card shows a lost answer as a failure, and a repeated create is refused as name_taken.
    [[nodiscard]] RequestOutcome send_place_action(json::Value::Object payload) {
        std::scoped_lock place_lock{place_name_mutex_};
        std::string request_id, turn_id, body;
        std::uint64_t generation{};
        {
            std::scoped_lock state_lock{state_mutex_};
            require_ready();
            if (!place_editor_ready()) throw std::invalid_argument{"place actions are not negotiated"};
            request_id = next_id("place-action");
            turn_id = next_id("turn");
            generation = generation_;
            body = protocol_native::encode_place_action(context(request_id, turn_id), std::move(payload));
        }
        return send_event(request_id, turn_id, generation, std::move(body), {}, true, "/main.php", {}, false, 15000);
    }

    // Network worker: tells the server the game finished writing a save of this playthrough. Unbound and never retried: a
    // missed signal costs nothing. Its own lock, so a slow request never holds the dialogue request mutex.
    [[nodiscard]] RequestOutcome send_save_created(std::string_view playthrough_id) {
        std::scoped_lock save_lock{save_created_mutex_};
        std::string request_id, turn_id, body;
        std::uint64_t generation{};
        {
            std::scoped_lock state_lock{state_mutex_};
            require_ready();
            request_id = next_id("save-created");
            turn_id = next_id("turn");
            generation = generation_;
            body = protocol_native::encode_save_created(context(request_id, turn_id), playthrough_id);
        }
        return send_event(request_id, turn_id, generation, std::move(body), {}, true, "/main.php", {}, false, 5000);
    }

    // Network worker: session.save_rollback. `check` asks whether history was recorded after the loaded save and returns the
    // offer, if any; `keep` and `delete` answer the offer named by `through`. Unbound and never retried: an answer that is lost
    // leaves that history hidden from this save, and it is offered again on a later load.
    [[nodiscard]] std::optional<protocol_native::SaveRollbackOffer> send_save_rollback(std::string_view playthrough_id,
                                                                                      std::string_view decision, std::uint64_t through = 0) {
        std::scoped_lock save_lock{save_created_mutex_};
        std::string request_id, turn_id, body;
        std::uint64_t generation{};
        {
            std::scoped_lock state_lock{state_mutex_};
            require_ready();
            request_id = next_id("save-rollback");
            turn_id = next_id("turn");
            generation = generation_;
            body = protocol_native::encode_save_rollback(context(request_id, turn_id), playthrough_id, decision, through);
        }
        const auto outcome = send_event(request_id, turn_id, generation, std::move(body), {}, true, "/main.php", {}, false,
                                        decision == "delete" ? 60000 : 5000);
        if (outcome.status != RequestStatus::complete) return std::nullopt;
        for (const auto& line : outcome.lines) {
            if (const auto* status = std::get_if<protocol_native::Status>(&line.payload)) {
                if (auto offer = protocol_native::save_rollback_offer(*status)) return offer;
            }
        }
        return std::nullopt;
    }

    // Only the observation worker spends an attempt, after queue admission and the stale-frame check.
    [[nodiscard]] bool cancelled_context_refresh_due(std::uint64_t generation, bool claim) {
        std::unique_lock lock{state_mutex_, std::try_to_lock};
        if (!lock.owns_lock() || halted_.load() || generation != generation_ || !context_refresh_attempts_.value_or(0)) return false;
        if (claim) --*context_refresh_attempts_;
        return true;
    }

    // Never wait for the worker on the game thread. No caller callback runs under state_mutex_.
    [[nodiscard]] ContextReceipt latest_context(core::RuntimeGeneration generation) const {
        return poll_context(generation).value_or(ContextReceipt{});
    }

    // A busy worker leaves the observation unknown. A null receipt confirms retirement.
    [[nodiscard]] std::optional<ContextReceipt> poll_context(core::RuntimeGeneration generation) const {
        std::unique_lock lock{state_mutex_, std::try_to_lock};
        if (!lock) return std::nullopt;
        if (!initialized_ || halted_.load() || generation.value() != generation_ ||
            !published_context_ || published_context_->sequence != context_sequence_) return ContextReceipt{};
        return published_context_;
    }

    // Network worker only. The opening owns a fresh child of the session token. Cancel it on
    // close, permission loss or selection change, including a return to the same count.
    class RecentOffer final {
        friend class SynthClient;
        ContextReceipt receipt_;
        core::CancellationToken opening_;
        std::string request_;
        mutable std::string ticket_;
        std::chrono::steady_clock::time_point expires_;
        RecentOffer() = default;
    public:
        RecentOffer(const RecentOffer&) = delete;
        std::uint64_t count{}, found{};
    };
    using RecentPreview = std::shared_ptr<const RecentOffer>;

    [[nodiscard]] RecentPreview offer_recent(ContextReceipt receipt, core::CancellationToken opening,
                                            std::uint64_t count, bool edit_allowed) {
        return recent_request(std::move(receipt), opening, count, edit_allowed, {});
    }

    // Only a new affirmative gesture may pass confirmed=true. False or ambiguous delivery
    // requires discarding the preview and refreshing history. Never resend a confirmation.
    [[nodiscard]] bool confirm_recent(ContextReceipt receipt, core::CancellationToken opening,
                                      RecentPreview preview, bool edit_allowed, bool confirmed) {
        if (!preview) return false;
        const auto count = preview->count;
        return bool(recent_request(std::move(receipt), opening, count, edit_allowed && confirmed, std::move(preview)));
    }

    // The versioned direct read is acknowledged by its matching reply, never by an init field.
    [[nodiscard]] bool globalsAllowed() const {
        return options_.runtime_variant == "flat" && options_.protocol_version == 2 &&
            std::ranges::find(options_.capabilities, "control.menu") != options_.capabilities.end() &&
            paired_menu_routes_ready();
    }

    using KnownGrant = std::shared_ptr<const MenuGrant>;
    using KnownDirectory = KnownNpcDirectory<ContextReceipt, KnownGrant>;

    // Sample across the publication poll. Contention is retryable only for an already bound opening.
    template<class Poll>
    [[nodiscard]] KnownDirectory::Sample knownSample(const ContextReceipt& argOwner,
        core::CancellationToken argSession, std::uint64_t argOpening, bool argFocusedAndBound, Poll argPoll) const {
        const auto grant = paired_menu_grant_.load();
        const auto receipt = argPoll(argSession);
        const bool allowed = argFocusedAndBound && argOpening && argOwner && argOwner->scene &&
            argOwner->scene->valid(!argOwner->scene->worldspace_form_id) && argOwner->session_id == runtime_session_id() &&
            !argOwner->playthrough_id.empty() && argOwner->playthrough_id != "unknown" &&
            !argOwner->playthrough_id.starts_with("unbound:") && argOwner->generation == argSession.generation() &&
            (!receipt || *receipt == argOwner) && grant && argSession.same_owner(grant->token) &&
            !argSession.is_cancelled() && transport_.supports_direct_menu() && globalsAllowed() &&
            grant == paired_menu_grant_.load();
        return {receipt, grant, argSession, argOpening, allowed};
    }

    // Worker only. Never substitute a newer grant, even if it acknowledges the same session.
    [[nodiscard]] std::string readKnown(const KnownDirectory::Job& argJob) {
        using Clock = KnownDirectory::Clock;
        if (!argJob || !argJob->grant || !argJob->receipt || !argJob->token.child_of(argJob->grant->token) ||
            (argJob->request.filteredVersion && !argJob->grant->knownProfiles) ||
            (argJob->request.cards && !argJob->grant->knownCards) ||
            argJob->body.size() > 1024 || argJob->body != KnownNpcCodec::encode(argJob->request)) return {};
        const auto& r = argJob->request;
        const auto& owner = *argJob->receipt;
        if (r.sessionId != owner.session_id || r.playthroughId != owner.playthrough_id ||
            r.generation != owner.generation.value() || r.contextRequestId != owner.context_request_id ||
            r.contextSequence != owner.sequence) return {};
        const Cancelled stopped = [this, argJob] {
            if (argJob->token.is_cancelled() || Clock::now() >= argJob->deadline) return true;
            const auto sample = knownSample(argJob->receipt, argJob->grant->token, argJob->request.opening, true,
                [this](const auto& argToken) { return poll_context(argToken.generation()); });
            return !sample.allowed || sample.grant != argJob->grant || sample.receipt != argJob->receipt;
        };
        if (stopped()) return {};
        const auto left = std::chrono::duration_cast<std::chrono::milliseconds>(argJob->deadline - Clock::now());
        if (left.count() <= 0) return {};
        HttpRequest request{
            .method = HttpMethod::post, .target = "/api/v1/settings/known",
            .content_type = "application/json", .body = argJob->body,
            .timeout_ms = static_cast<std::uint32_t>(std::min<std::int64_t>(8000, left.count())),
            .accept = "application/json",
            .maximum_response_bytes = argJob->request.cards && argJob->request.pick.empty() ? 655360U : 32768U,
        };
        auto result = transport_.send_direct_menu(request, stopped);
        if (stopped() || !result.delivered() || result.response.status != 200 ||
            result.response.body.size() > request.maximum_response_bytes) return {};
        return std::move(result.response.body);
    }

    // Reuse the paired flat profile and enrollment grants without growing the v2 manifest.
    [[nodiscard]] bool background_life_allowed() const {
        return options_.runtime_variant == "flat" && options_.protocol_version == 2 &&
            std::ranges::find(options_.capabilities, "control.menu") != options_.capabilities.end() &&
            std::ranges::find(options_.capabilities, "menu.profile_bgl.v1") != options_.capabilities.end() &&
            std::ranges::find(options_.capabilities, "menu.profile_scene.v1") != options_.capabilities.end();
    }

    [[nodiscard]] DiaryOpening diary_opening(ContextReceipt receipt) const {
        const auto has = [&](std::string_view name) {
            return std::ranges::find(options_.capabilities, name) != options_.capabilities.end();
        };
        if (!receipt || options_.runtime_variant != "flat" || options_.protocol_version != 2 || !has("control.menu")) return {};
        return {std::move(receipt), has("diary.manual.player"), has("diary.manual.narrator"), has("diary.manual.npc")};
    }

    // Bind both menu paths to the context and session captured before queueing.
    [[nodiscard]] std::pair<int, std::string> post_scene_note(std::string_view type, std::string_view playthrough,
                                                             std::uint64_t generation, std::string_view text,
                                                             ContextReceipt expected, core::CancellationToken token) {
        if (!expected || !token.generation().valid() || token.is_cancelled()) return {409, {}};
        ContextReceipt receipt;
        {
            std::scoped_lock lock{state_mutex_};
            if (!initialized_ || halted_.load() || generation != generation_ || !published_context_ ||
                published_context_->sequence != context_sequence_ || published_context_->playthrough_id != playthrough ||
                expected != published_context_) return {409, {}};
            receipt = published_context_;
        }
        auto result = post_chat_panel("dialogue/scene-note",
            ChatPanel::encodeNote(type, playthrough, runtime_session_id(), generation, receipt->context_request_id, text),
            expected, token);
        std::scoped_lock lock{state_mutex_};
        if (!initialized_ || halted_.load() || generation != generation_ || token.is_cancelled() ||
            !paired_menu_routes_ready() || receipt != published_context_ ||
            receipt->sequence != context_sequence_) return {409, {}};
        return result;
    }

    // Network worker: settings/globals, bgl/page, bgl/action, bgl/map, diary/page and the in-game chat panel routes (P48): "context/history", "context/history-delete", "dialogue/scene-note" or "dialogue/profile"
    // under /api/v1/. Returns the HTTP status and body; status 0 when nothing was delivered. Never retried: the player asks again.
    [[nodiscard]] std::pair<int, std::string> post_chat_panel(std::string_view route, std::string body,
        ContextReceipt expected = {}, core::CancellationToken token = {}) {
#if !defined(SYNTH_WITH_F4SEVR)
        return postPanel(route, std::move(body), expected, token, HttpRequest::Common::none, {});
    }

    // Flat Settings worker adapter. Resolve the typed receipt without casting the opaque pointer
    // or substituting a newer publication with identical wire fields.
    [[nodiscard]] StarSession::Exchange flatStarExchange() {
        return [this](const StarSession::Request& request) -> StarSession::Reply {
            const auto& [body, token, bound, kind, end] = request;
            using Kind = StarSession::Kind;
            using Common = HttpRequest::Common;
            if (!bound.paired || !bound.opening || token.is_cancelled() || body.size() > 1024 ||
                end <= NativeStars::Clock::now()) return {409, {}};
            const auto receipt = poll_context(token.generation()).value_or(ContextReceipt{});
            if (!receipt || receipt != bound.publication || receipt->sequence != bound.sequence ||
                receipt->generation.value() != bound.generation || receipt->session_id != bound.session ||
                receipt->playthrough_id != bound.playthrough || receipt->context_request_id != bound.context)
                return {409, {}};
            // The session codecs own the payload. Never infer a route or a preference from page input.
            const bool star = kind == Kind::stars || kind == Kind::change;
            try {
                return postPanel(star ? "settings/star" : "settings/globals", body, receipt, token,
                    star ? Common::star : kind == Kind::read ? Common::negotiate : Common::none, end);
            } catch (const std::exception&) {
                return {0, {}};
            }
        };
    }

private:
    // Both senders share the direct allowlist, cancellation predicate and completion fence.
    [[nodiscard]] std::pair<int, std::string> postPanel(std::string_view route, std::string body,
        ContextReceipt expected, core::CancellationToken token, HttpRequest::Common common, StarSession::Deadline end) {
#endif
        const bool profile = route == "dialogue/profile";
        const bool inspection = route == "settings/profiles";
#if !defined(SYNTH_WITH_F4SEVR)
        const bool globals = inspection || route == "settings/globals" ||
            (common == HttpRequest::Common::star && route == "settings/star");
#else
        const bool globals = inspection || route == "settings/globals";
#endif
        const auto grant = globals ? paired_menu_grant_.load() : nullptr;
        if (globals && (!grant || !globalsAllowed())) return {409, {}};
        const bool suggestions = route == "dialogue/suggestions";
        if (suggestions && !suggestions_ready()) return {409, {}};
        const bool narrator = route == "narrator/native";
        const bool reader = globals || narrator || route == "diary/page" || route == "bgl/page" || route == "bgl/action" || route == "bgl/map" || route == "context/exchange";
        const bool creator = route == "character/creator";  // Create Character (client/menu_creator.hpp)
        if (route == "context/exchange" && !gift_menu_ready()) return {409, {}};
        if ((route == "bgl/page" || route == "bgl/action" || route == "bgl/map") && !background_life_allowed()) return {409, {}};
        {
            std::scoped_lock state_lock{state_mutex_};
            require_ready();
            if ((reader || profile || suggestions || creator || route == "dialogue/scene-note") && !expected) return {409, {}};
            if (expected && (token.generation() != expected->generation || expected->generation.value() != generation_ ||
                expected != published_context_ || expected->sequence != context_sequence_ || token.is_cancelled() || body.size() > (route == "context/exchange" ? 2048U :
                    inspection && npcEditorBody(body) ? 32768U : inspection && profileEditorBody(body) ? 8192U : narrator ? narratorLibraryBodyLimit : reader ? 1024U : profile ? 20480U : creator ? 40960U : 4096U) ||
                (!reader && !profile && !suggestions && !creator && route != "dialogue/scene-note"))) return {409, {}};
        }
        if (!reader && !suggestions && !creator && route != "context/history" && route != "context/history-delete" && route != "dialogue/scene-note" && route != "dialogue/profile")
            throw std::invalid_argument{"unknown chat panel route"};
        try {
            const bool direct = reader || profile || suggestions || creator || route == "dialogue/scene-note";
            if (direct && (!(suggestions ? suggestions_ready() : paired_menu_routes_ready()) || !transport_.supports_direct_menu())) return {0, {}};
            if (expected && !token.generation().valid()) return {409, {}};
            HttpRequest request{
                .method = HttpMethod::post,
                .target = "/api/v1/" + std::string{route},
                .content_type = "application/json",
                .body = std::move(body),
                .timeout_ms = creator ? 10'000U : 8'000U,
                .accept = "application/json",
                .maximum_response_bytes = inspection ? 524288U : route == "settings/globals" ? 12288U :
#if !defined(SYNTH_WITH_F4SEVR)
                    route == "settings/star" ? 8192U :
#endif
                    (globals || route == "context/exchange") ? 2048U : reader ? 512U * 1024U : direct ? (profile ? 131072U : creator ? 262144U : 16384U) : 256U * 1024U,
            };
#if !defined(SYNTH_WITH_F4SEVR)
            request.common = common;
            if (end != StarSession::Deadline{}) {
                if (!grant || !token.child_of(grant->token)) return {409, {}};
                const auto left = std::chrono::duration_cast<std::chrono::milliseconds>(end - NativeStars::Clock::now());
                if (left.count() <= 0) return {409, {}};
                if (left.count() < request.timeout_ms) request.timeout_ms = static_cast<std::uint32_t>(left.count());
            }
#endif
            const Cancelled stopped = [this, expected, token] {
                return halted_.load(std::memory_order_acquire) || (expected && token.is_cancelled());
            };
            auto result = direct ? transport_.send_direct_menu(request, stopped)
                                 : transport_.send(request, stopped);
            if (expected) {
                std::scoped_lock lock{state_mutex_};
                if (expected != published_context_ || expected->sequence != context_sequence_ ||
                    token.is_cancelled() || !(suggestions ? suggestions_ready() : paired_menu_routes_ready()) ||
                    (globals && grant != paired_menu_grant_.load())) return {409, {}};
            }
            if (!result.delivered()) return {0, {}};
            return {result.response.status, std::move(result.response.body)};
        } catch (const std::exception&) {
            return {0, {}};
        }
    }

#if !defined(SYNTH_WITH_F4SEVR)
public:
    // Flat-only binary WAV fetch for on-demand Diary Audio playback (POST /api/v1/diary/audio).
    // Guarded out of SYNTH_WITH_F4SEVR so zero diary-audio route strings leak into SYNTHVR.dll.
    struct DiaryAudioFetch final {
        bool ok{};
        int http_status{};
        std::string error_code;
        std::string content_type;
        bool has_more{};
        std::vector<std::byte> wav_bytes;
    };

    [[nodiscard]] DiaryAudioFetch fetch_diary_audio(std::string body, const Cancelled& stopped = {}) {
        DiaryAudioFetch out;
        if (halted_.load(std::memory_order_acquire) || body.empty() || body.size() > 4096U) return out;
        try {
            HttpRequest request;
            request.method = HttpMethod::post;
            request.target = "/api/v1/diary/audio";
            request.content_type = "application/json";
            request.body = std::move(body);
            request.timeout_ms = 60'000U;
            request.accept = "audio/wav, application/json";
            request.maximum_response_bytes = 8U * 1024U * 1024U;
            request.request_marker = "diary-audio";
            const Cancelled cancel = [this, &stopped] {
                return halted_.load(std::memory_order_acquire) || (stopped && stopped());
            };
            auto result = transport_.send(request, cancel);
            if (!result.delivered()) return out;
            out.http_status = result.response.status;
            out.content_type = std::move(result.response.content_type);
            out.has_more = result.response.synth_more.value_or(false);
            if (result.response.status == 200) {
                out.ok = true;
                out.wav_bytes.resize(result.response.body.size());
                if (!result.response.body.empty()) {
                    std::memcpy(out.wav_bytes.data(), result.response.body.data(), result.response.body.size());
                }
                return out;
            }
            if (!result.response.body.empty() && result.response.body.size() <= 4096U) {
                try {
                    const auto parsed = json::parse(result.response.body, {4096, 4, 512, 8, 16});
                    if (const auto* err = parsed.find("error"); err && err->is_string()) {
                        out.error_code = err->as_string();
                    } else if (const auto* code = parsed.find("code"); code && code->is_string()) {
                        out.error_code = code->as_string();
                    }
                } catch (...) {}
            }
        } catch (const std::exception&) {}
        return out;
    }
#endif
    // Worker-only private narrator request bound to an acknowledged context of this generation. Narrator lines are
    // accepted only on a negotiated session; a transport failure leaves the outcome unknown. Never retried here.
    [[nodiscard]] RequestOutcome send_narrator(std::string_view type, ContextBinding binding,
                                               const std::function<std::string(const protocol_native::EventContext&)>& encode) {
        std::scoped_lock turn_lock{dialogue_turn_mutex_};
        std::string request_id, turn_id, body;
        std::uint64_t generation{};
        const auto turn = type == "narrator_turn";
        {
            std::scoped_lock state_lock{state_mutex_};
            require_ready();
            if (!private_narrator_ready() || (type != "narrator_command" && !turn && type != "narrator_receipt") ||
                binding.generation != generation_ || binding.sequence == 0)
                throw std::invalid_argument{"private narrator owner is not current"};
            request_id = next_id(turn ? "narrator" : type == "narrator_receipt" ? "narrator-receipt" : "narrator-command");
            turn_id = binding.turn_id.empty() ? next_id("narrator-turn") : binding.turn_id;
            generation = generation_;
            body = encode(context(request_id, turn_id, binding));
        }
        return send_event(request_id, turn_id, generation, std::move(body), {}, true, "/main.php", binding, false,
                          turn ? 0 : 5000);
    }

    // Worker-only readable-note event, encoded once under an acknowledged binding of this generation. The bytes are
    // immutable: an ambiguous retry resends exactly this request, which the server replays by request ID if committed.
    struct NoteRequest final {
        std::string request_id, turn_id, body;
        std::uint64_t generation{}, sequence{};
    };
    [[nodiscard]] NoteRequest prepare_note(bool share, const ContextBinding& binding,
                                           const std::function<std::string(const protocol_native::EventContext&)>& encode) {
        std::scoped_lock state_lock{state_mutex_};
        require_ready();
        if (!readable_notes_ready() || binding.generation != generation_ || binding.sequence == 0)
            throw std::invalid_argument{"readable note owner is not current"};
        NoteRequest request{next_id(share ? "note-share" : "note-read"), {}, {}, generation_, binding.sequence};
        request.turn_id = next_id("note-turn");
        request.body = encode(context(request.request_id, request.turn_id, binding));
        return request;
    }
    [[nodiscard]] RequestOutcome send_note(const NoteRequest& request, core::CancellationToken cancellation) {
        std::scoped_lock turn_lock{dialogue_turn_mutex_};
        {
            std::scoped_lock state_lock{state_mutex_};
            require_ready();
            if (!readable_notes_ready() || request.generation != generation_ || request.sequence == 0 ||
                request.sequence > context_sequence_ || request.body.empty())
                throw std::invalid_argument{"readable note owner is not current"};
        }
        return send_event(request.request_id, request.turn_id, request.generation, request.body, {}, true, "/main.php",
                          ContextBinding{request.generation, request.sequence, std::move(cancellation), request.turn_id});
    }

    // Worker-only in-game Hypnosis event bound to an acknowledged context of this generation. The server makes one model
    // call, so the answer may take a while; a transport failure leaves the outcome unknown and is never retried here.
    [[nodiscard]] RequestOutcome send_npc_hypnosis(ContextBinding binding,
                                                   const std::function<std::string(const protocol_native::EventContext&)>& encode) {
        std::scoped_lock turn_lock{dialogue_turn_mutex_};
        std::string request_id, turn_id, body;
        std::uint64_t generation{};
        {
            std::scoped_lock state_lock{state_mutex_};
            require_ready();
            if (!npc_hypnosis_ready() || binding.generation != generation_ || binding.sequence == 0 ||
                binding.sequence > context_sequence_)
                throw std::invalid_argument{"npc hypnosis owner is not current"};
            request_id = next_id("npc-hypnosis");
            turn_id = next_id("npc-hypnosis-turn");
            binding.turn_id = turn_id;
            generation = generation_;
            body = encode(context(request_id, turn_id, binding));
        }
        return send_event(request_id, turn_id, generation, std::move(body), {}, true, "/main.php", std::move(binding), false,
                          120000);
    }

    [[nodiscard]] RequestOutcome activate(const protocol_native::Identity& actor,
                                          std::string source, ContextBinding binding = {}) {
        std::scoped_lock turn_lock{dialogue_turn_mutex_};
        std::string request_id;
        std::string turn_id;
        std::string body;
        std::uint64_t generation{};
        {
            std::scoped_lock state_lock{state_mutex_};
            require_ready();
            if (source == "manual_off") {
                if (!agents_deactivate_ready() || binding.sequence < 1) {
                    throw std::invalid_argument{"manual deactivation is not negotiated"};
                }
            } else if (source != "manual" && source != "automatic") {
                throw std::invalid_argument{"invalid activation source"};
            }
            request_id = next_id("activate");
            turn_id = binding.turn_id.empty() ? next_id("turn") : binding.turn_id;
            generation = generation_;
            body = protocol_native::encode_activate(context(request_id, turn_id, binding), actor,
                                                    std::move(source));
        }
        return send_event(request_id, turn_id, generation, std::move(body), {}, true, "/main.php", binding);
    }

    [[nodiscard]] RequestOutcome trigger(std::string kind,
                                         const protocol_native::Identity& actor,
                                         LineCallback callback = {},
                                         std::optional<std::uint64_t> game_time_ticks = std::nullopt,
                                         std::optional<std::string> external_text = std::nullopt,
                                         ContextBinding binding = {},
                                         std::optional<std::string> capture_id = std::nullopt,
                                         std::optional<std::uint64_t> previous_context_sequence = std::nullopt,
                                         std::optional<std::uint64_t> player_event_serial = std::nullopt,
                                         std::optional<protocol_native::RechatParent> rechat_parent = std::nullopt,
                                         const std::vector<protocol_native::Identity>& candidates = {},
                                         std::optional<std::string> performer_role = std::nullopt) {
        std::scoped_lock turn_lock{dialogue_turn_mutex_};
        std::string request_id;
        std::string turn_id;
        std::string body;
        std::uint64_t generation{};
        std::uint32_t turn_timeout_ms{};
        {
            std::scoped_lock state_lock{state_mutex_};
            require_ready();
            if (kind != "auto_greeting" && kind != "bored" && kind != "combat_bark" &&
                kind != "rechat" && kind != "external_comment" && kind != "external_reaction" &&
                kind != "external_tts" && kind != "quest_updated" && kind != "player_reaction" &&
                kind != "companion_combat_comment" && kind != "world_reaction" && kind != "overheard_reaction" &&
                kind != "reading_continue") {
                throw std::invalid_argument{"invalid dialogue trigger"};
            }
            // Read-aloud continuation is flat only (the server refuses it elsewhere).
            if (kind == "reading_continue" && (options_.runtime_variant != "flat" || options_.protocol_version != 2))
                throw std::invalid_argument{"reading continuation is flat only"};
            if (kind == "companion_combat_comment" && !companion_comments_ready())
                throw std::invalid_argument{"companion combat comments were not negotiated"};
            if (kind == "quest_updated" && !quest_reactions_ready())
                throw std::invalid_argument{"quest reactions were not negotiated"};
            if (kind == "player_reaction" && !player_reactions_ready())
                throw std::invalid_argument{"player reactions were not negotiated"};
            if ((kind == "world_reaction" || !candidates.empty()) && !event_comments_ready())
                throw std::invalid_argument{"event comments were not negotiated"};
            if (kind == "world_reaction" && !world_events_ready())
                throw std::invalid_argument{"world events were not negotiated"};
            if (kind == "overheard_reaction" && !overheard_reactions_ready())
                throw std::invalid_argument{"overheard reactions were not negotiated"};
            if (kind == "bored" && std::ranges::find(options_.capabilities, "dialogue.ambient_npc") != options_.capabilities.end()
                && !ambient_npc_ready()) throw std::invalid_argument{"ambient NPC exchange was not negotiated"};
            if (kind == "auto_greeting" && (!game_time_ticks || *game_time_ticks == 0)) {
                throw std::invalid_argument{"auto greeting requires Fallout game time"};
            }
            if ((kind == "external_reaction" || kind == "external_tts") &&
                (!external_text || external_text->empty() || external_text->size() > 1000)) {
                throw std::invalid_argument{"external trigger requires 1 to 1000 bytes of text"};
            }
            if (kind != "external_reaction" && kind != "external_tts" && external_text) {
                throw std::invalid_argument{"text is not valid for this dialogue trigger"};
            }
            request_id = next_id("trigger");
            turn_id = binding.turn_id.empty() ? next_id("turn") : binding.turn_id;
            generation = generation_;
            // External TTS is voiced by its own endpoint and is not part of a conversation.
            auto effective_role = (uses_music_performance_contract() && (kind == "bored" || kind == "rechat"))
                ? std::move(performer_role) : std::nullopt;
            turn_timeout_ms = effective_turn_timeout_ms(options_.request_timeout_ms, effective_role.has_value());
            body = protocol_native::encode_trigger(kind == "external_tts" ? context(request_id, turn_id, binding)
                                                                           : carrier_context(request_id, turn_id, binding),
                                                   kind, actor, game_time_ticks,
                                                   kind == "external_reaction" ? external_text : std::nullopt,
                                                   kind == "external_tts" ? external_text : std::nullopt, capture_id, previous_context_sequence, player_event_serial, std::move(rechat_parent), candidates, std::move(effective_role));
        }
        const auto target = kind == "external_tts" ? "/processor/npc_tts_play.php" : "/main.php";
        return send_event(request_id, turn_id, generation, std::move(body), std::move(callback), true, target, binding, true, turn_timeout_ms);
    }

    [[nodiscard]] RequestOutcome social_task_progress(const runtime::SocialTaskCommand& command,
                                                      LineCallback callback = {}, ContextBinding binding = {}) {
        std::scoped_lock turn_lock{dialogue_turn_mutex_};
        std::string request_id,turn_id,body;
        std::uint64_t generation{};
        {
            std::scoped_lock state_lock{state_mutex_};
            require_ready();
            if (!social_tasks_ready()) throw std::invalid_argument{"saved social tasks were not negotiated"};
            request_id=next_id("social");
            turn_id=binding.turn_id.empty() ? next_id("turn") : binding.turn_id;
            generation=generation_;
            body=protocol_native::encode_social_task_progress(context(request_id,turn_id,binding),command);
        }
        return send_event(request_id,turn_id,generation,std::move(body),std::move(callback),true,"/main.php",binding,
            command.kind==runtime::SocialTaskCommandKind::arrived);
    }

    // Name candidates are dropped unless this session was granted speech.name_targeting.v1.
    [[nodiscard]] RequestOutcome send_audio(const protocol_native::Media& media,
                                            LineCallback callback = {}, ContextBinding binding = {}, const protocol_native::ControlSelection& selection = {},
                                            const std::vector<protocol_native::Identity>& name_candidates = {},
                                            std::optional<std::string> performer_role = std::nullopt) {
        std::scoped_lock turn_lock{dialogue_turn_mutex_};
        std::string request_id;
        std::string turn_id;
        std::string body;
        std::uint64_t generation{};
        std::uint32_t turn_timeout_ms{};
        {
            std::scoped_lock state_lock{state_mutex_};
            require_ready();
            if (!selection.mood.key().empty() && !player_mood_ready())
                throw std::invalid_argument{"the server did not acknowledge player mood"};
            if (selection.audience != protocol_native::AudienceIntent::normal && !everyone_ready())
                throw std::invalid_argument{"the server did not acknowledge the Everyone audience"};
            request_id = next_id("audio");
            turn_id = binding.turn_id.empty() ? next_id("turn") : binding.turn_id;
            generation = generation_;
            bind_player_route(turn_id, selection);
            auto effective_selection = selection;
            auto effective_role = uses_music_performance_contract()
                ? (performer_role ? std::move(performer_role) : selection.performer_role)
                : std::nullopt;
            effective_selection.performer_role.reset();
            turn_timeout_ms = effective_turn_timeout_ms(options_.request_timeout_ms, effective_role.has_value());
            body = protocol_native::encode_input_audio(carrier_context(request_id, turn_id, binding), media, effective_selection,
                name_targeting_ready() ? name_candidates : std::vector<protocol_native::Identity>{}, std::move(effective_role));
        }
        return send_event(request_id, turn_id, generation, std::move(body), std::move(callback), true, "/main.php", binding, true,
                          turn_timeout_ms);
    }

    // Worker-only, generation-owned settings RPC; it never starts or cancels a dialogue turn.
    [[nodiscard]] RequestOutcome control(std::string setting, std::string value) {
        std::string request_id, turn_id, body;
        std::uint64_t generation{};
        {
            std::scoped_lock state_lock{state_mutex_};
            require_ready();
            if (options_.protocol_version != 2 ||
                std::ranges::find(options_.capabilities, "control.menu") == options_.capabilities.end())
                throw std::invalid_argument{"control menu is not negotiated"};
            request_id = next_id("control");
            turn_id = next_id("settings");
            generation = generation_;
            body = protocol_native::encode_control(context(request_id, turn_id), std::move(setting), std::move(value));
        }
        return send_event(request_id, turn_id, generation, std::move(body), {}, true, "/main.php", {}, false, 5000);
    }

    [[nodiscard]] RequestOutcome refresh_dynamic_profiles(
        const std::vector<protocol_native::Identity>& actors, bool include_narrator, ContextBinding binding = {}, bool requested = false) {
        std::string request_id;
        std::string turn_id;
        std::string body;
        std::uint64_t generation{};
        {
            std::scoped_lock state_lock{state_mutex_};
            require_ready();
            if (actors.size() > 16) throw std::invalid_argument{"too many profile refresh actors"};
            request_id = next_id("profile-refresh");
            turn_id = binding.turn_id.empty() ? next_id("turn") : binding.turn_id;
            generation = generation_;
            body = protocol_native::encode_profile_refresh(
                context(request_id, turn_id, binding), actors, include_narrator, requested);
        }
        return send_event(request_id, turn_id, generation, std::move(body), {}, true, "/main.php", binding);
    }

    // A diary response acknowledges durable admission, never model completion or game dialogue.
    [[nodiscard]] DiaryAdmission request_npc_diary(const protocol_native::Identity& actor, ContextBinding binding) {
        return request_diary(actor, std::move(binding), protocol_native::DiaryRole::npc);
    }

    [[nodiscard]] DiaryAdmission request_diary(const protocol_native::Identity& actor, ContextBinding binding, protocol_native::DiaryRole role) {
        if (role != protocol_native::DiaryRole::npc && role != protocol_native::DiaryRole::narrator && role != protocol_native::DiaryRole::player)
            throw std::invalid_argument{"unsupported diary role"};
        return request_diary(protocol_native::DiaryRequest{
            role == protocol_native::DiaryRole::npc ? std::vector<protocol_native::Identity>{actor} : std::vector<protocol_native::Identity>{},
            role == protocol_native::DiaryRole::player, role == protocol_native::DiaryRole::narrator}, std::move(binding));
    }

    [[nodiscard]] DiaryAdmission request_diary(const protocol_native::DiaryRequest& request, ContextBinding binding) {
        std::scoped_lock turn_lock{dialogue_turn_mutex_};
        std::string request_id, turn_id, body;
        std::uint64_t generation{};
        const auto batch = request.actors.size() + static_cast<std::size_t>(request.include_player) +
            static_cast<std::size_t>(request.include_narrator) > 1;
        {
            std::scoped_lock state_lock{state_mutex_};
            require_ready();
            const auto has = [this](std::string_view capability) {
                return std::ranges::find(options_.capabilities, capability) != options_.capabilities.end();
            };
            if ((batch && !has("diary.batch.status")) ||
                (!request.actors.empty() && !has("diary.manual.npc")) ||
                (request.include_player && !has("diary.manual.player")) ||
                (request.include_narrator && !has("diary.manual.narrator")) ||
                (request.reason == protocol_native::DiaryReason::sleep && !has("diary.automatic.sleep")) ||
                (request.reason == protocol_native::DiaryReason::wait && !has("diary.automatic.wait")))
                throw std::invalid_argument{"diary role or observation capability unavailable"};
            request_id = next_id("diary");
            turn_id = binding.turn_id.empty() ? next_id("turn") : binding.turn_id;
            generation = generation_;
            body = protocol_native::encode_diary_request(context(request_id, turn_id, binding), request);
        }
        auto outcome = send_event(request_id, turn_id, generation, body, {}, true, "/main.php", binding);
        validate_diary_status(outcome, false);
        return DiaryAdmission{std::move(outcome), std::move(body), options_.runtime_session_id, batch};
    }

    // Poll the exact admission owner with a short RPC; this endpoint never starts or replays generation.
    [[nodiscard]] RequestOutcome fetch_diary_status(const DiaryAdmission& receipt) {
        const auto& admission = receipt.outcome_;
        {
            std::scoped_lock state_lock{state_mutex_};
            require_ready();
            if (admission.status != RequestStatus::complete || admission.detail != "diary_queued" ||
                admission.request_id.empty() || admission.turn_id.empty() || receipt.session_ != options_.runtime_session_id)
                throw std::invalid_argument{"a queued diary admission is required"};
            // Validate the old binding against the current generation without rebuilding any event fields.
            (void)context(admission.request_id, admission.turn_id, admission.context_binding);
        }
        auto outcome = send_event(admission.request_id, admission.turn_id, admission.context_binding.generation,
            receipt.body_, {}, true, "/diary_status.php", admission.context_binding, false, 2000);
        validate_diary_status(outcome, true, receipt.partial_supported_);
        return outcome;
    }

    class PortraitUpload final {
        friend class SynthClient;
        HttpRequest::Portrait binding_;
        std::string hash_;
    };

    [[nodiscard]] HttpResult upload_media(const protocol_native::Media& media,
                                          std::string bytes,
                                          const Cancelled& cancelled = {},
                                          PortraitUpload* isolated = nullptr) {
        HttpRequest::Portrait portrait;
        if (isolated) *isolated = {};
        {
            std::scoped_lock state_lock{state_mutex_};
            require_ready();
            if (isolated) {
                if (!isolated_portrait_ready() || media.content_type != "image/jpeg" || bytes.size() > 2U * 1024U * 1024U)
                    throw std::invalid_argument{"isolated portrait upload requires an active grant and a bounded JPEG"};
                // Capture IDs are globally unique in storage, while counters restart with each runtime.
                auto capture = next_id("capture") + ':' + options_.runtime_session_id;
                if (capture.size() > 128) throw std::invalid_argument{"portrait capture id exceeds the wire limit"};
                portrait = {options_.runtime_session_id, std::move(capture), generation_};
            }
        }
        if (media.media_id != "media/" + media.sha256 || media.size != bytes.size()
            || bytes.empty() || bytes.size() > 16U * 1024U * 1024U) {
            throw std::invalid_argument{"media upload does not match its opaque reference"};
        }
        const auto result = transport_.send(HttpRequest{
            .method = HttpMethod::put,
            .target = "/media.php/" + media.media_id,
            .content_type = media.content_type,
            .body = std::move(bytes),
            .timeout_ms = options_.request_timeout_ms,
            .accept = "application/json",
            .maximum_response_bytes = 64U * 1024U,
            .portrait = portrait,
        }, cancelled);
        if (isolated && result.delivered() && result.response.status >= 200 && result.response.status < 300) {
            isolated->binding_ = std::move(portrait);
            isolated->hash_ = media.sha256;
        }
        return result;
    }

    struct NpcPortraitStatus final {
        bool has_portrait{};
        std::string image_id;
        bool refresh{};
        bool registered{};
    };

    [[nodiscard]] static std::string url_encode_query_value(std::string_view value) {
        std::string encoded;
        encoded.reserve(value.size());
        for (const unsigned char ch : value) {
            if ((ch >= 'A' && ch <= 'Z') || (ch >= 'a' && ch <= 'z') || (ch >= '0' && ch <= '9') ||
                ch == '-' || ch == '_' || ch == '.' || ch == ':') {
                encoded.push_back(static_cast<char>(ch));
            } else {
                constexpr char hex[] = "0123456789ABCDEF";
                encoded.push_back('%');
                encoded.push_back(hex[(ch >> 4) & 0xF]);
                encoded.push_back(hex[ch & 0xF]);
            }
        }
        return encoded;
    }

    // Queries /api/v1/player/portrait/status?playthrough=<id> to see whether the server needs an automatic Afterglow player portrait.
    [[nodiscard]] bool query_player_portrait_needed(const std::string& playthrough_id,
                                                    const Cancelled& cancelled = {},
                                                    int* http_status = nullptr) {
        if (http_status) *http_status = 0;
        if (playthrough_id.empty() || !isolated_portrait_ready()) return false;
        const auto result = transport_.send(HttpRequest{
            .method = HttpMethod::get,
            .target = "/api/v1/player/portrait/status?playthrough=" + url_encode_query_value(playthrough_id),
            .timeout_ms = std::min<std::uint32_t>(static_cast<std::uint32_t>(options_.request_timeout_ms), 5000U),
            .accept = "application/json",
            .maximum_response_bytes = 4096U,
        }, cancelled);
        if (!result.delivered()) return false;
        if (http_status) *http_status = result.response.status;
        if (result.response.status != 200) return false;
        try {
            const auto root = json::parse(result.response.body);
            if (!root.is_object()) return false;
            const auto* ok = root.find("ok");
            const auto* needed = root.find("needed");
            if (!ok || !ok->is_bool() || !ok->as_bool() || !needed || !needed->is_bool()) return false;
            return needed->as_bool();
        } catch (const std::exception&) {
            return false;
        }
    }

    // Lightweight, context-sequence-free NPC portrait status check:
    // GET /api/v1/edit/npc/portrait/status?playthrough=<id>&actor=0xXXXXXXXX&plugin=<Fallout4.esm>
    // Never depends on MenuPanels or dialogue context_sequence (never returns HTTP 409).
    [[nodiscard]] std::optional<NpcPortraitStatus> query_npc_portrait_status(
        const std::string& playthrough_id,
        std::uint32_t form_id,
        const std::string& origin_plugin,
        const Cancelled& cancelled = {},
        int* http_status = nullptr) {
        if (http_status) *http_status = 0;
        if (playthrough_id.empty() || form_id == 0 || origin_plugin.empty() || !isolated_portrait_ready()) {
            return std::nullopt;
        }
        char form_hex[16]{};
        std::snprintf(form_hex, sizeof(form_hex), "0x%08X", form_id);
        const std::string target = "/api/v1/edit/npc/portrait/status?playthrough=" +
            url_encode_query_value(playthrough_id) + "&actor=" + form_hex +
            "&plugin=" + url_encode_query_value(origin_plugin);
        const auto result = transport_.send(HttpRequest{
            .method = HttpMethod::get,
            .target = target,
            .timeout_ms = std::min<std::uint32_t>(static_cast<std::uint32_t>(options_.request_timeout_ms), 5000U),
            .accept = "application/json",
            .maximum_response_bytes = 4096U,
        }, cancelled);
        if (!result.delivered()) return std::nullopt;
        if (http_status) *http_status = result.response.status;
        if (result.response.status != 200) return std::nullopt;
        try {
            const auto root = json::parse(result.response.body);
            if (!root.is_object()) return std::nullopt;
            const auto* ok = root.find("ok");
            const auto* has_portrait = root.find("has_portrait");
            const auto* image_id = root.find("image_id");
            const auto* refresh = root.find("refresh");
            if (!ok || !ok->is_bool() || !ok->as_bool() ||
                !has_portrait || !has_portrait->is_bool() ||
                !image_id || !image_id->is_string() ||
                !refresh || !refresh->is_bool()) {
                return std::nullopt;
            }
            const auto* registered = root.find("registered");
            return NpcPortraitStatus{
                .has_portrait = has_portrait->as_bool(),
                .image_id = image_id->as_string(),
                .refresh = refresh->as_bool(),
                .registered = registered && registered->is_bool() ? registered->as_bool() : true,
            };
        } catch (const std::exception&) {
            return std::nullopt;
        }
    }

    [[nodiscard]] VisualOutcome send_visual_capture(
        std::string interaction_mode,
        std::string perspective,
        const protocol_native::Media& media,
        const std::optional<protocol_native::WorldState>& world,
        const std::optional<protocol_native::Identity>& subject,
        const std::vector<protocol_native::Identity>& nearby_actors,
        const Cancelled& cancelled = {}, ContextBinding binding = {}, std::string action_id = {}, bool only_if_missing = false,
        PortraitUpload* isolated = nullptr) {
        VisualOutcome outcome;
        const auto capture_cancelled = [&] {
            return (binding.cancellation.generation().valid() && binding.cancellation.is_cancelled()) || (cancelled && cancelled()) ||
                   halted_.load(std::memory_order_acquire);
        };
        if (capture_cancelled()) { outcome.status = RequestStatus::cancelled; return outcome; }
        std::string body;
        std::uint64_t generation{};
        {
            std::scoped_lock state_lock{state_mutex_};
            require_ready();
            if (interaction_mode != "store_only" && interaction_mode != "describe" &&
                interaction_mode != "npc_portrait" && interaction_mode != "player_portrait" &&
                interaction_mode != "action_describe" &&
                interaction_mode != "place_describe" && interaction_mode != "npc_describe" &&
                interaction_mode != "npc_view") {
                throw std::invalid_argument{"invalid visual interaction mode"};
            }
            // A background place look names no subject and needs the init's place_vision grant (flat v2 only).
            if (interaction_mode == "place_describe" && (subject || !place_vision_negotiated_.load(std::memory_order_acquire))) {
                throw std::invalid_argument{"place_describe requires the place_vision grant and no subject"};
            }
            // A background NPC look names its NPC and needs the init's npc_vision grant (flat v2 only).
            if (interaction_mode == "npc_describe" && (!subject || !npc_vision_negotiated_.load(std::memory_order_acquire))) {
                throw std::invalid_argument{"npc_describe requires the npc_vision grant and a subject"};
            }
            // An NPC view picture names the NPC whose view it shows and needs the init's npc_view grant (flat v2 only).
            if (interaction_mode == "npc_view" && (!subject || !npc_view_negotiated_.load(std::memory_order_acquire))) {
                throw std::invalid_argument{"npc_view requires the npc_view grant and a subject"};
            }
            // Use PipVision names its action on a v2 flat or VR session; no other mode names one.
            if ((interaction_mode == "action_describe") != !action_id.empty() ||
                (!action_id.empty() && (!subject || options_.protocol_version != 2 ||
                    (options_.runtime_variant != "flat" && options_.runtime_variant != "vr")))) {
                throw std::invalid_argument{"action_describe requires a v2 subject and its action id"};
            }
            if ((options_.runtime_variant == "vr" && perspective != "hmd") ||
                (options_.runtime_variant == "flat" && perspective != "first_person" &&
                 perspective != "third_person" && !(perspective == "isolated" && isolated_portrait_ready()))) {
                throw std::invalid_argument{"visual perspective does not match runtime lane"};
            }
            if ((interaction_mode == "npc_portrait" || interaction_mode == "player_portrait") && !subject) {
                throw std::invalid_argument{"portrait capture requires canonical subject identity"};
            }
            outcome.request_id = next_id("visual");
            outcome.turn_id = binding.turn_id.empty() ? next_id("turn") : binding.turn_id;
            if ((perspective == "isolated") != (isolated != nullptr) ||
                (isolated && (isolated->binding_.session != options_.runtime_session_id ||
                    isolated->binding_.generation != generation_ || isolated->binding_.capture.empty() ||
                    isolated->hash_ != media.sha256))) {
                throw std::invalid_argument{"isolated capture requires its own acknowledged upload"};
            }
            outcome.capture_id = isolated ? std::exchange(isolated->binding_.capture, {}) : next_id("capture");
            generation = generation_;
            // Only foreground dialogue-bound visual turns ("describe" / "action_describe") own active_turn_anchor_;
            // background portrait/vision captures run without dialogue_turn_mutex_ and must never clobber a live turn.
            const bool owns_visual_turn = (interaction_mode == "describe" || interaction_mode == "action_describe");
            body = protocol_native::encode_visual_capture(
                context(outcome.request_id, outcome.turn_id, binding), outcome.capture_id,
                std::move(interaction_mode), std::move(perspective), media, world, subject,
                nearby_actors, std::move(action_id), only_if_missing);
            if (owns_visual_turn && !binding.context_request_id.empty() && binding.cancellation.generation().valid()
                && options_.protocol_version == 2 && !capture_cancelled()
                && std::ranges::find(options_.capabilities, "dialogue.turn_cancel") != options_.capabilities.end()) {
                active_turn_anchor_ = InterruptedTurn{binding.context_request_id, generation, binding.cancellation};
            }
        }
        const auto result = transport_.send(HttpRequest{
            .method = HttpMethod::post,
            .target = "/itt.php",
            .content_type = "application/json",
            .body = std::move(body),
            .timeout_ms = options_.request_timeout_ms,
            .accept = "application/json",
            .maximum_response_bytes = 256U * 1024U,
            .cancellation = binding.cancellation,
        }, capture_cancelled);
        if (capture_cancelled()) { outcome.status = RequestStatus::cancelled; return outcome; }
        {
            std::scoped_lock state_lock{state_mutex_};
            if (generation_ != generation) { outcome.status = RequestStatus::stale_response; return outcome; }
        }
        if (!result.delivered()) {
            outcome.status = result.failure == TransportFailure::cancelled
                                 ? RequestStatus::cancelled
                                 : RequestStatus::transport_failure;
            return outcome;
        }
        try {
            const auto response = protocol_native::decode_visual_response(result.response.body);
            if (response.request_id != outcome.request_id || response.turn_id != outcome.turn_id ||
                response.capture_id != outcome.capture_id || response.generation != generation) {
                outcome.status = RequestStatus::stale_response;
                return outcome;
            }
            outcome.detail = response.detail;
            outcome.code = response.code;
            outcome.portrait_media = response.portrait_media;
            if (result.response.status < 200 || result.response.status >= 300 || !response.ok) {
                outcome.status = RequestStatus::http_failure;
                if (outcome.detail.empty()) {
                    outcome.detail = "HTTP " + std::to_string(result.response.status);
                }
                return outcome;
            }
        } catch (const std::exception& error) {
            outcome.status = RequestStatus::malformed_response;
            outcome.detail = error.what();
            return outcome;
        }
        outcome.status = RequestStatus::complete;
        return outcome;
    }

    void pull_filler(FillerTurn& turn) {
        turn.pull([this](HttpRequest request, const Cancelled& stopped, auto deadline) {
            return send_speech_request(std::move(request), stopped, deadline);
        });
    }

    [[nodiscard]] HttpResult fetch_media(std::string_view media_id,
                                         const Cancelled& cancelled = {},
                                         std::chrono::steady_clock::time_point deadline =
                                             std::chrono::steady_clock::time_point::max()) {
        if (!media_id.starts_with("media/") || media_id.size() != 70) {
            throw std::invalid_argument{"invalid media ID"};
        }
        return send_speech_request(HttpRequest{
            .method = HttpMethod::get,
            .target = "/media.php/" + std::string{media_id},
            .content_type = {},
            .body = {},
            .timeout_ms = options_.request_timeout_ms,
            .accept = "audio/wav, audio/ogg",
            .maximum_response_bytes = 16U * 1024U * 1024U,
        }, cancelled, deadline);
    }

    [[nodiscard]] TtsStatusOutcome fetch_tts_status(std::string_view cache_key,
                                                    const Cancelled& cancelled = {},
                                                    std::chrono::steady_clock::time_point deadline =
                                                        std::chrono::steady_clock::time_point::max()) {
        if (cache_key.size() != 32 || !std::ranges::all_of(cache_key, [](char character) {
                return (character >= '0' && character <= '9') ||
                       (character >= 'a' && character <= 'f');
            })) {
            throw std::invalid_argument{"invalid TTS cache key"};
        }
        const auto result = send_speech_request(HttpRequest{
            .method = HttpMethod::get,
            .target = "/tts_status.php?cache_key=" + std::string{cache_key},
            .content_type = {},
            .body = {},
            .timeout_ms = options_.request_timeout_ms,
            .accept = "application/json",
            .maximum_response_bytes = 64U * 1024U,
        }, cancelled, deadline);
        if (!result.delivered()) {
            return {result.failure == TransportFailure::cancelled ? RequestStatus::cancelled
                                                                  : RequestStatus::transport_failure,
                    {}, std::nullopt};
        }
        if (result.response.status < 200 || result.response.status >= 300) {
            return {RequestStatus::http_failure,
                    "HTTP " + std::to_string(result.response.status), std::nullopt};
        }
        try {
            auto value = protocol_native::decode_tts_status(result.response.body);
            if (value.cache_key != cache_key) {
                return {RequestStatus::stale_response, "TTS cache key mismatch", std::nullopt};
            }
            return {RequestStatus::complete, {}, std::move(value)};
        } catch (const std::exception& error) {
            return {RequestStatus::malformed_response, error.what(), std::nullopt};
        }
    }

    // Whether the session offered the queue (capability message.queue): only then does the server name a message id.
    [[nodiscard]] bool message_queue_enabled() const {
        return std::ranges::find(options_.capabilities, "message.queue") != options_.capabilities.end();
    }

    // Whether the server puts this session's replies and speech results through the queue until they are acknowledged.
    [[nodiscard]] bool message_outbox_ready() const noexcept {
        return message_outbox_negotiated_.load(std::memory_order_acquire) && !halted_.load(std::memory_order_acquire);
    }

    // Serialize consumption with generation reset. Without an outbox the server already consumed the result.
    [[nodiscard]] bool take_speech_message(std::uint64_t message_id, const core::CancellationToken& cancellation,
                                           std::chrono::steady_clock::time_point deadline) {
        bool notify_ack{};
        {
            std::scoped_lock state_lock{state_mutex_};
            std::scoped_lock ack_lock{ack_mutex_};
            if (message_id == 0 || generation_ != cancellation.generation().value() || cancellation.is_cancelled() ||
                halted_.load(std::memory_order_acquire) || std::chrono::steady_clock::now() >= deadline) return false;
            if (!message_outbox_ready()) return true;
            if (std::ranges::find(ack_messages_, message_id) != ack_messages_.end()) return false;
            if (ack_messages_.size() < 64) ack_messages_.push_back(message_id);
            notify_ack = acknowledgements_due_locked();
        }
        if (notify_ack && options_.acknowledgements_due) {
            try { options_.acknowledgements_due(); } catch (...) {}
        }
        return true;
    }

    // Sends waiting outbox acknowledgements in one background request, at most every 5 seconds unless 16 are waiting.
    // Best effort: never called synchronously on the dialogue turn critical path.
    [[nodiscard]] bool acknowledgements_due() const {
        std::scoped_lock lock{ack_mutex_};
        return acknowledgements_due_locked();
    }

    void flush_acknowledgements() {
        std::vector<std::string> requests;
        std::vector<std::uint64_t> messages;
        {
            std::scoped_lock lock{ack_mutex_};
            if (!acknowledgements_due_locked()) return;
            ack_flushed_ = std::chrono::steady_clock::now();
            requests.swap(ack_requests_);
            messages.swap(ack_messages_);
        }
        try {
            (void)transport_.send(HttpRequest{
                .method = HttpMethod::post,
                .target = "/api/v1/messages/ack",
                .content_type = "application/json",
                .body = protocol_native::encode_message_ack(options_.runtime_session_id, requests, messages),
                .timeout_ms = 2'000,
                .accept = "application/json",
                .maximum_response_bytes = 4U * 1024U,
            }, [this] { return halted_.load(std::memory_order_acquire); });
        } catch (const std::exception&) {
            // A malformed or failed acknowledgement is dropped; the server expires the messages.
        }
    }

    // Fetches one queued result by id. The server hands a completed message out exactly once, so the caller must keep what
    // a 200 returns; a later fetch of the same id is a 409 "delivered". With message.outbox a 200 repeats until the
    // result is acknowledged (take_speech_message()).
    [[nodiscard]] MessageOutcome fetch_message(std::uint64_t message_id,
                                               const Cancelled& cancelled = {},
                                               std::chrono::steady_clock::time_point deadline =
                                                   std::chrono::steady_clock::time_point::max()) {
        if (message_id == 0 || message_id > 9'007'199'254'740'991ULL) {
            throw std::invalid_argument{"invalid message id"};
        }
        const auto result = send_speech_request(HttpRequest{
            .method = HttpMethod::get,
            .target = "/api/v1/messages/" + std::to_string(message_id),
            .content_type = {},
            .body = {},
            .timeout_ms = options_.request_timeout_ms,
            .accept = "application/json",
            .maximum_response_bytes = 64U * 1024U,
        }, cancelled, deadline);
        if (!result.delivered()) {
            return {result.failure == TransportFailure::cancelled ? RequestStatus::cancelled
                                                                  : RequestStatus::transport_failure,
                    {}, 0, std::nullopt};
        }
        const auto http_status = static_cast<unsigned>(result.response.status);
        const bool answered = http_status == 200 || http_status == 404 || http_status == 409 || http_status == 503;
        if (!answered) {
            return {RequestStatus::http_failure, "HTTP " + std::to_string(http_status), http_status, std::nullopt};
        }
        try {
            auto value = protocol_native::decode_message_result(result.response.body);
            if (value.message_id != message_id) {
                return {RequestStatus::stale_response, "message id mismatch", http_status, std::nullopt};
            }
            // Only a 200 carries a result, and a 200 always does.
            if ((http_status == 200) != value.payload.has_value()) {
                return {RequestStatus::malformed_response, "message payload does not match HTTP status", http_status, std::nullopt};
            }
            return {RequestStatus::complete, {}, http_status, std::move(value)};
        } catch (const std::exception& error) {
            return {RequestStatus::malformed_response, error.what(), http_status, std::nullopt};
        }
    }

    // Admission is state-only: the game thread never waits on a request holding the HTTP mutex.
    [[nodiscard]] std::optional<InterruptedTurn> take_interrupted_turn() {
        std::scoped_lock lock{state_mutex_};
        if (!active_turn_anchor_ || !active_turn_anchor_->cancellation.is_cancelled()) return std::nullopt;
        return std::exchange(active_turn_anchor_, std::nullopt);
    }

    // Control RPCs must be able to overtake the serial dialogue request lane.
    [[nodiscard]] RequestOutcome cancel(std::string cancel_request_id, std::uint64_t expected_generation = 0) {
        std::string request_id;
        std::string turn_id;
        std::string body;
        std::uint64_t generation{};
        {
            std::scoped_lock state_lock{state_mutex_};
            require_ready();
            if (expected_generation != 0 && expected_generation != generation_)
                return {RequestStatus::cancelled, {}, {}, "cancel anchor belongs to a retired generation"};
            request_id = next_id("cancel");
            turn_id = next_id("turn");
            generation = generation_;
            const bool cancels_context = published_context_ &&
                published_context_->context_request_id == cancel_request_id;
            body = protocol_native::encode_cancel(context(request_id, turn_id), std::move(cancel_request_id));
            // The server can revoke a completed context even if the cancel response is lost.
            if (cancels_context) {
                std::scoped_lock receipt_lock{context_receipt_mutex_};
                published_context_.reset();
                if (!context_refresh_attempts_) context_refresh_attempts_ = 2;
            }
        }
        return send_event(request_id, turn_id, generation, std::move(body), {}, true, "/main.php", {}, false, 2000);
    }

    // Explicit player cancel (dialogue.conversation): stops every in-flight request of one conversation on the server,
    // which records the reason. The caller names the conversation it retired itself (end_conversation_for_cancel() on
    // the game thread at the key press); this never reads the live id, so speech right after the cancel starts a new
    // conversation that is not cancelled, and a cell change in between cannot lose the cancel. Like cancel() it
    // overtakes the serial dialogue lane. Nothing is sent when the server did not acknowledge the capability.
    // A receipt for a line of a revoked request is refused by the server (409 receipt_owner_mismatch); receipts are
    // never retried, so that refusal is final.
    [[nodiscard]] std::optional<RequestOutcome> cancel_conversation(
        std::string conversation_id,
        protocol_native::ConversationCancelReason reason = protocol_native::ConversationCancelReason::player_cancel,
        std::uint64_t expected_generation = 0) {
        std::string request_id, turn_id, body;
        std::uint64_t generation{};
        {
            std::scoped_lock state_lock{state_mutex_};
            if (!initialized_ || !conversation_ready()) return std::nullopt;
            if (expected_generation != 0 && expected_generation != generation_)
                return RequestOutcome{RequestStatus::cancelled, {}, {}, "cancel belongs to a retired generation"};
            request_id = next_id("cancel");
            turn_id = next_id("turn");
            generation = generation_;
            body = protocol_native::encode_conversation_cancel(context(request_id, turn_id), conversation_id, reason);
        }
        return send_event(request_id, turn_id, generation, std::move(body), {}, true, "/main.php", {}, false, 2000);
    }

    [[nodiscard]] RequestOutcome send_action_result(std::string action_id,
                                                    std::string idempotency_key,
                                                    std::string status,
                                                    std::string detail,
                                                    LineCallback callback = {}, ContextBinding binding = {},
                                                    std::optional<protocol_native::ActionInventoryObservation> inventory = std::nullopt,
                                                    std::optional<protocol_native::ActionTransferObservation> transfer = std::nullopt,
                                                    bool caps_transfer = false, bool player_caps_transfer = false, bool player_item_transfer = false, bool gift_menu_transfer = false,
                                                    std::optional<protocol_native::ActionReceipt> receipt = std::nullopt) {
        std::scoped_lock turn_lock{dialogue_turn_mutex_};
        std::string request_id;
        std::string turn_id;
        std::string body;
        std::uint64_t generation{};
        {
            std::scoped_lock state_lock{state_mutex_};
            require_ready();
            request_id = next_id("action-result");
            if (inventory && !action_inventory_ready()) throw std::invalid_argument{"action inventory support is not acknowledged"};
            if (transfer && !transfer_ready()) throw std::invalid_argument{"transfer inventory support is not acknowledged"};
            if (caps_transfer && (!transfer || !caps_ready())) throw std::invalid_argument{"caps inventory support is not acknowledged or paired evidence is missing"};
            if (player_caps_transfer && (!caps_transfer || !transfer || !player_caps_ready()))
                throw std::invalid_argument{"player caps support is not acknowledged or paired currency evidence is missing"};
            if (gift_menu_transfer && (!transfer || !gift_menu_ready()))
                throw std::invalid_argument{"gift menu support is not acknowledged or paired evidence is missing"};
            if (player_item_transfer && (!transfer || !player_item_ready()))
                throw std::invalid_argument{"player item support is not acknowledged or paired evidence is missing"};
            turn_id = binding.turn_id.empty() ? next_id("turn") : binding.turn_id;
            generation = generation_;
            const auto bound_context = context(request_id, turn_id, binding);
            // Only the v2 results (an inventory or a paired transfer) carry a receipt; a v1 result never does.
            if (!inventory && !transfer) receipt.reset();
            body = protocol_native::encode_action_result(protocol_native::ActionResultEvent{
                options_.runtime_session_id, request_id, turn_id, options_.runtime_variant, options_.client_version,
                options_.runtime_version, generation, options_.capabilities, std::move(action_id),
                std::move(idempotency_key), std::move(status), std::move(detail),
                bound_context.protocol_version, bound_context.context_sequence, std::move(inventory), std::move(transfer),
                std::move(receipt)});
        }
        return send_event(request_id, turn_id, generation, std::move(body), std::move(callback), true, "/main.php", binding, true);
    }

    // The one answer to a player-confirmed action (synth.action.confirm-result.v2). `owns_turn` is false once the turn
    // the action rode on has ended: the answer is still owed, but it must not anchor or continue a later turn.
    [[nodiscard]] RequestOutcome send_confirm_result(std::string action_id, std::string idempotency_key, std::string status,
                                                     std::string detail, protocol_native::ActionReceipt receipt,
                                                     ContextBinding binding, LineCallback callback, bool owns_turn) {
        std::scoped_lock turn_lock{dialogue_turn_mutex_};
        std::string request_id;
        std::string turn_id;
        std::string body;
        std::uint64_t generation{};
        {
            std::scoped_lock state_lock{state_mutex_};
            require_ready();
            if (!player_confirm_ready()) throw std::invalid_argument{"player confirmation is not acknowledged"};
            request_id = next_id("action-result");
            turn_id = binding.turn_id.empty() ? next_id("turn") : binding.turn_id;
            generation = generation_;
            const auto bound_context = context(request_id, turn_id, binding);
            protocol_native::ActionResultEvent event{
                options_.runtime_session_id, request_id, turn_id, options_.runtime_variant, options_.client_version,
                options_.runtime_version, generation, options_.capabilities, std::move(action_id),
                std::move(idempotency_key), std::move(status), std::move(detail),
                bound_context.protocol_version, bound_context.context_sequence};
            event.receipt = std::move(receipt);
            event.confirm = true;
            body = protocol_native::encode_action_result(event);
        }
        if (!owns_turn) callback = {};
        return send_event(request_id, turn_id, generation, std::move(body), std::move(callback), true, "/main.php", binding, owns_turn);
    }

    [[nodiscard]] RequestOutcome hard_halt() {
        auto outcome = retire_session();
        return outcome ? std::move(*outcome)
                       : RequestOutcome{RequestStatus::cancelled, {}, {}, "session has no unretired initialization"};
    }

    // Persistent process-exit cancellation: aborts any in-flight Halt and prevents a queued one from starting.
    void cancel_for_process_exit() noexcept {
        process_exiting_.store(true, std::memory_order_release);
        transport_.cancel_all();
    }

    // Coordinator-only retirement also covers init sent without an acknowledgement.
    [[nodiscard]] std::optional<RequestOutcome> retire_session() {
        halted_.store(true, std::memory_order_release);
        paired_menu_grant_.store(nullptr, std::memory_order_release);
        transport_.cancel_all();
        if (process_exiting_.load(std::memory_order_acquire)) return std::nullopt;
        std::scoped_lock turn_lock{dialogue_turn_mutex_};
        std::string request_id;
        std::string turn_id;
        std::string body;
        std::uint64_t generation{};
        {
            std::scoped_lock state_lock{state_mutex_};
            if (generation_ == 0 || halt_attempted_) return std::nullopt;
            if (options_.spectator_changed) options_.spectator_changed(generation_, std::nullopt);
            halt_attempted_ = true;
            request_id = next_id("halt");
            turn_id = next_id("turn");
            generation = generation_;
            body = protocol_native::encode_halt(context(request_id, turn_id));
            initialized_ = false;
        }
        auto outcome = send_event(request_id, turn_id, generation, std::move(body), {}, false,
                                  "/main.php", {}, false, 2000);
        return outcome;
    }

    [[nodiscard]] bool ready() const noexcept {
        std::scoped_lock lock{state_mutex_};
        return initialized_ && !halted_.load(std::memory_order_acquire);
    }

    // dialogue.spectator.v1: one policy read that also acknowledges `applied` (POST /api/v1/spectator/sync). nullopt when the
    // request failed or the server refused the binding; the caller retries with backoff and never assumes the policy is off.
    [[nodiscard]] std::optional<protocol_native::SpectatorState> spectator_sync(std::uint64_t generation, const std::string& binding,
        const std::string& epoch, std::uint64_t applied, const Cancelled& cancelled) {
        try {
            const auto result = transport_.send(HttpRequest{
                .method = HttpMethod::post,
                .target = "/api/v1/spectator/sync",
                .content_type = "application/json",
                .body = protocol_native::encode_spectator_sync(options_.runtime_session_id, generation, epoch, applied),
                .timeout_ms = 4'000,
                .accept = "application/json",
                .maximum_response_bytes = 4U * 1024U,
                .binding = binding,
            }, [this, &cancelled] { return halted_.load(std::memory_order_acquire) || (cancelled && cancelled()); });
            if (!result.delivered() || result.response.status != 200) return std::nullopt;
            return protocol_native::decode_spectator_state(result.response.body);
        } catch (const std::exception&) {
            return std::nullopt;
        }
    }

    // Network worker: one automatic item description report (POST /api/v1/items/describe) for the current generation. The
    // server's outcome, or nullopt when the session is not ready, the request failed or the answer was malformed.
    [[nodiscard]] std::optional<std::string> describe_item(const protocol_native::ItemDescribeRequest& request,
                                                           const Cancelled& cancelled) {
        try {
            std::string body;
            {
                std::scoped_lock state_lock{state_mutex_};
                require_ready();
                body = protocol_native::encode_item_describe(options_.runtime_session_id, generation_, request);
            }
            const auto result = transport_.send(HttpRequest{
                .method = HttpMethod::post,
                .target = "/api/v1/items/describe",
                .content_type = "application/json",
                .body = std::move(body),
                .timeout_ms = 4'000,
                .accept = "application/json",
                .maximum_response_bytes = 1024U,
            }, [this, &cancelled] { return halted_.load(std::memory_order_acquire) || (cancelled && cancelled()); });
            if (!result.delivered() || result.response.status != 200) return std::nullopt;
            return protocol_native::decode_item_describe_result(result.response.body);
        } catch (const std::exception&) {
            return std::nullopt;
        }
    }

    // Network worker: one Voice My Dialogue Choices request (POST /api/v1/player/menu-voice) for `generation`. The JSON
    // outcome, or `voiced` with the WAV body; nullopt when the session moved on, the request failed or the answer was
    // malformed.
    [[nodiscard]] std::optional<protocol_native::PlayerMenuVoiceAnswer> player_menu_voice(
        const protocol_native::PlayerMenuVoiceRequest& request, std::uint64_t generation, const Cancelled& cancelled) {
        try {
            std::string body;
            {
                std::scoped_lock state_lock{state_mutex_};
                require_ready();
                if (generation != generation_) return std::nullopt;
                body = protocol_native::encode_player_menu_voice(options_.runtime_session_id, generation_, request);
            }
            const auto result = transport_.send(HttpRequest{
                .method = HttpMethod::post,
                .target = "/api/v1/player/menu-voice",
                .content_type = "application/json",
                .body = std::move(body),
                .timeout_ms = request.probe ? 4'000U : 10'000U,
                .accept = request.probe ? "application/json" : "audio/wav, application/json",
                .maximum_response_bytes = request.probe ? 1024U : 8U * 1024U * 1024U,
            }, [this, &cancelled] { return halted_.load(std::memory_order_acquire) || (cancelled && cancelled()); });
            if (!result.delivered() || result.response.status != 200) return std::nullopt;
            const auto& response = result.response;
            if (!request.probe && response.content_type.starts_with("audio/wav")) {
                if (response.body.size() <= 44 || !response.body.starts_with("RIFF") || response.body.compare(8, 4, "WAVE") != 0)
                    return std::nullopt;
                const auto* first = reinterpret_cast<const std::byte*>(response.body.data());
                return protocol_native::PlayerMenuVoiceAnswer{"voiced", false,
                    std::make_shared<const std::vector<std::byte>>(first, first + response.body.size())};
            }
            return protocol_native::decode_player_menu_voice_result(response.body);
        } catch (const std::exception&) {
            return std::nullopt;
        }
    }

    // Network worker: one Voice Silent Game Lines request (POST /api/v1/npc/silent-line) for `generation`. The WAV body,
    // or null when the server has no voice for the line, the session moved on or the request failed.
    [[nodiscard]] std::shared_ptr<const std::vector<std::byte>> silent_line(
        const protocol_native::SilentLineRequest& request, std::uint64_t generation, const Cancelled& cancelled) {
        try {
            std::string body;
            {
                std::scoped_lock state_lock{state_mutex_};
                require_ready();
                if (generation != generation_) return {};
                body = protocol_native::encode_silent_line(options_.runtime_session_id, generation_, request);
            }
            const auto result = transport_.send(HttpRequest{
                .method = HttpMethod::post,
                .target = "/api/v1/npc/silent-line",
                .content_type = "application/json",
                .body = std::move(body),
                .timeout_ms = 10'000U,
                .accept = "audio/wav, application/json",
                .maximum_response_bytes = 8U * 1024U * 1024U,
            }, [this, &cancelled] { return halted_.load(std::memory_order_acquire) || (cancelled && cancelled()); });
            if (!result.delivered() || result.response.status != 200) return {};
            const auto& response = result.response;
            if (!response.content_type.starts_with("audio/wav")) {
                (void)protocol_native::decode_silent_line_result(response.body);
                return {};
            }
            if (response.body.size() <= 44 || !response.body.starts_with("RIFF") || response.body.compare(8, 4, "WAVE") != 0) return {};
            const auto* first = reinterpret_cast<const std::byte*>(response.body.data());
            return std::make_shared<const std::vector<std::byte>>(first, first + response.body.size());
        } catch (const std::exception&) {
            return {};
        }
    }

private:
    // Immutable speech reads run beside dialogue HTTP and retain one cancellation/deadline budget.
    [[nodiscard]] HttpResult send_speech_request(HttpRequest request, const Cancelled& cancelled,
                                                std::chrono::steady_clock::time_point deadline) {
        using Clock = std::chrono::steady_clock;
        deadline = std::min(deadline, Clock::now() + std::chrono::milliseconds{request.timeout_ms});
        std::uint64_t generation{};
        {
            std::scoped_lock state_lock{state_mutex_};
            require_ready();
            generation = generation_;
        }
        const auto failure = [&] {
            if (cancelled && cancelled()) return TransportFailure::cancelled;
            std::scoped_lock state_lock{state_mutex_};
            if (generation_ != generation || !initialized_ || halted_.load(std::memory_order_acquire))
                return TransportFailure::cancelled;
            return Clock::now() >= deadline ? TransportFailure::timeout : TransportFailure::none;
        };
        const auto remaining = std::chrono::duration_cast<std::chrono::milliseconds>(deadline - Clock::now());
        if (const auto stopped = failure(); stopped != TransportFailure::none) return {stopped, {}};
        if (remaining.count() <= 0) return {TransportFailure::timeout, {}};
        request.timeout_ms = static_cast<std::uint32_t>(remaining.count());
        auto result = transport_.send(request, [&] {
            return failure() != TransportFailure::none;
        });
        if (const auto stopped = failure(); stopped != TransportFailure::none) return {stopped, {}};
        return result;
    }

    [[nodiscard]] protocol_native::EventContext context(const std::string& request_id,
                                                        const std::string& turn_id, ContextBinding binding = {}) const {
        if (binding.cancellation.generation().valid() && binding.cancellation.generation().value() != generation_)
            throw std::invalid_argument{"turn owner belongs to another runtime generation"};
        if (binding.sequence != 0 && (binding.generation != generation_ || binding.sequence > context_sequence_))
            throw std::invalid_argument{"context binding is not acknowledged in this generation"};
        return {options_.runtime_session_id, request_id, turn_id, options_.runtime_variant, options_.client_version,
                options_.runtime_version, generation_, options_.capabilities, options_.protocol_version,
                options_.protocol_version == 2 ? binding.sequence : 0};
    }

    // Player input and triggers belong to the live conversation (started here when there is none). Every other
    // event, and every request of a session that did not negotiate the capability, carries no conversation.
    [[nodiscard]] protocol_native::EventContext carrier_context(const std::string& request_id,
                                                                const std::string& turn_id, ContextBinding binding = {}) {
        auto stamped = context(request_id, turn_id, binding);
        if (conversation_ready()) stamped.conversation_id = conversation_.touch();
        return stamped;
    }

    [[nodiscard]] RequestOutcome send_event(const std::string& request_id,
                                            const std::string& turn_id,
                                            std::uint64_t expected_generation,
                                            std::string body,
                                            LineCallback callback,
                                            bool cancel_when_halted = true,
                                            std::string target = "/main.php", ContextBinding binding = {},
                                            bool owns_turn = false, std::uint32_t timeout_ms = 0) {
        const auto cancelled = [this, cancel_when_halted, cancellation = binding.cancellation] {
            return process_exiting_.load(std::memory_order_acquire) ||
                (cancel_when_halted && halted_.load(std::memory_order_acquire)) ||
                (cancellation.generation().valid() && cancellation.is_cancelled());
        };
        if (cancelled()) return {RequestStatus::cancelled, request_id, turn_id,
                                 "request cancelled before send", {}, binding};
        if (owns_turn && !binding.context_request_id.empty() && binding.cancellation.generation().valid()
            && options_.protocol_version == 2
            && std::ranges::find(options_.capabilities, "dialogue.turn_cancel") != options_.capabilities.end()) {
            std::scoped_lock lock{state_mutex_};
            if (!cancelled()) active_turn_anchor_ = InterruptedTurn{
                binding.context_request_id, expected_generation, binding.cancellation};
        }
        RequestOutcome outcome{
            .status = RequestStatus::transport_failure,
            .request_id = request_id,
            .turn_id = turn_id,
            .detail = {},
            .lines = {},
            .context_binding = binding,
        };
        // One owner spans the stream, outbox recovery and terminal callback pass, including early exits.
        const auto observe = callback && options_.begin_reply ? options_.begin_reply(binding.cancellation) : ReplyObserver{};
        bool started{};
        bool ended{};
        bool received_chunks{};
        bool admitted_speech{};
        bool pending_music_song{};
        std::string pending;
        std::string parse_error;
        std::unordered_set<std::string> line_ids;
        // action.before_reply.v1: action lines already handed to the callback while the stream was open.
        std::unordered_set<std::string> early_actions;
        const bool incremental = owns_turn && callback && binding.invalidate_response;
        // While an early action's response is open its receipt is parked (defer_until_early_response_closed); every exit
        // closes it and resubmits what was parked.
        struct EarlyActionScope final {
            SynthClient& client;
            const std::string& request_id;
            bool open{};
            void mark() {
                if (open) return;
                std::vector<std::function<void()>> evicted;
                {
                    std::scoped_lock lock{client.early_action_mutex_};
                    if (client.early_action_requests_.size() >= 16) {
                        evicted = std::move(client.early_action_requests_.front().on_close);
                        client.early_action_requests_.erase(client.early_action_requests_.begin());
                    }
                    client.early_action_requests_.push_back({request_id, {}});
                }
                open = true;
                run(evicted);
            }
            // Parked receipts only resubmit their own network task; none may escape a destructor.
            static void run(std::vector<std::function<void()>>& callbacks) noexcept {
                for (auto& callback : callbacks) {
                    try { callback(); } catch (...) {}
                }
            }
            ~EarlyActionScope() {
                if (!open) return;
                std::vector<std::function<void()>> closed;
                {
                    std::scoped_lock lock{client.early_action_mutex_};
                    if (const auto it = std::ranges::find(client.early_action_requests_, request_id, &EarlyActionResponse::request_id);
                        it != client.early_action_requests_.end()) {
                        closed = std::move(it->on_close);
                        client.early_action_requests_.erase(it);
                    }
                }
                run(closed);
            }
        } early_action_scope{*this, request_id};
        // A response to a request that carried a conversation echoes it on its start line, and only then.
        const auto expected_conversation = protocol_native::carrier_conversation_id(body);
        // Any unsuccessful exit invalidates only this request owner's pending speech.
        struct AdmissionGuard final {
            const RequestOutcome& outcome;
            bool& admitted;
            const std::function<void()>& invalidate;
            void revoke() noexcept {
                if (!admitted) return;
                admitted = false;
                try { invalidate(); } catch (...) {}
            }
            ~AdmissionGuard() {
                if (outcome.status != RequestStatus::complete) revoke();
            }
        } admission_guard{outcome, admitted_speech, binding.invalidate_response};
        // JSONB can reorder keys. A repeated prefix must still match every value, array position and line ID.
        const auto same_json = [](const auto& self, const json::Value& a, const json::Value& b) -> bool {
            if (a.is_object() && b.is_object()) {
                if (a.as_object().size() != b.as_object().size()) return false;
                for (const auto& [key, value] : a.as_object()) {
                    const auto* other = b.find(key);
                    if (!other || !self(self, value, *other)) return false;
                }
                return true;
            }
            if (a.is_array() && b.is_array()) {
                return std::ranges::equal(a.as_array(), b.as_array(),
                    [&](const auto& x, const auto& y) { return self(self, x, y); });
            }
            return json::write(a) == json::write(b);
        };
        std::vector<std::string> prefix;
        std::size_t replay_index{};
        const auto feed = [&](std::string_view bytes, std::string_view replay_end = {}, std::string_view message_type = {}) {
            try {
                if (cancelled()) return false;
                pending.append(bytes);
                std::size_t offset{};
                for (;;) {
                    const auto newline = pending.find('\n', offset);
                    if (newline == std::string::npos) break;
                    const auto wire = std::string_view{pending}.substr(offset, newline - offset);
                    offset = newline + 1;
                    if (wire.empty()) continue;
                    if (ended) throw std::invalid_argument{"response continues after terminal line"};
                    auto line = protocol_native::decode_line(wire);
                    if (std::holds_alternative<protocol_native::Action>(line.payload))
                        line.action_received = std::chrono::steady_clock::now();
                    if(std::holds_alternative<protocol_native::SocialTaskOffer>(line.payload)&&!social_tasks_ready())
                        throw std::invalid_argument{"unnegotiated saved social task"};
                    if ((std::holds_alternative<protocol_native::NarratorReply>(line.payload) ||
                         std::holds_alternative<protocol_native::NarratorState>(line.payload)) && !private_narrator_ready())
                        throw std::invalid_argument{"unnegotiated private narrator line"};
                    if (const auto* state = std::get_if<protocol_native::NarratorState>(&line.payload)) {
                        if (state->offer && std::ranges::find(options_.capabilities, "narrator.offers.v1") == options_.capabilities.end())
                            throw std::invalid_argument{"unnegotiated narrator offer"};
                        if (state->reading && !protocol_native::narrator_reading_source(options_.capabilities))
                            throw std::invalid_argument{"unnegotiated narrator reading"};
                        if ((!state->guest_id.empty() || !state->chorus.empty() || (state->offer && state->offer->switch_selection)) &&
                            std::ranges::find(options_.capabilities, "narrator.conversation.v1") == options_.capabilities.end())
                            throw std::invalid_argument{"unnegotiated narrator conversation"};
                    }
                    if (const auto* dialogue = std::get_if<protocol_native::Dialogue>(&line.payload)) {
                        if (dialogue->music_song_intro) pending_music_song = true;
                        if (dialogue->music_song) pending_music_song = false;
                    }
                    if (const auto* dialogue = std::get_if<protocol_native::Dialogue>(&line.payload);
                        dialogue && dialogue->listener &&
                        (std::ranges::find(options_.capabilities, "dialogue.listener_identity") == options_.capabilities.end()
                         || std::ranges::find(options_.capabilities, "dialogue.turn_ownership") == options_.capabilities.end()))
                        throw std::invalid_argument{"unnegotiated dialogue listener"};
                    if (const auto* dialogue = std::get_if<protocol_native::Dialogue>(&line.payload);
                        dialogue && dialogue->timing != protocol_native::Dialogue::Timing::wait &&
                        (!timed_rechat_ready() || (dialogue->timing == protocol_native::Dialogue::Timing::prepare &&
                            std::ranges::find(options_.capabilities, "speech.rechat_prepare.v1") == options_.capabilities.end())))
                        throw std::invalid_argument{"unnegotiated Rechat timing"};
                    if (line.before_reply && !action_before_reply_ready())
                        throw std::invalid_argument{"unnegotiated early action"};
                    if (line.request_id != request_id || line.turn_id != turn_id
                        || line.generation != expected_generation || line.runtime_variant != options_.runtime_variant
                        || line.protocol_version != options_.protocol_version
                        || line.context_sequence != (options_.protocol_version == 2 ? binding.sequence : 0)) {
                        outcome.status = RequestStatus::stale_response;
                        throw std::invalid_argument{"response does not match the active request"};
                    }
                    if (!replay_end.empty()) {
                        const auto payload = json::parse(wire);
                        if (protocol_native::text(payload, "type") != message_type)
                            throw std::invalid_argument{"replay message type mismatch"};
                        const auto index = replay_index++;
                        if (index < prefix.size()) {
                            if (!same_json(same_json, json::parse(prefix[index]), payload))
                                throw std::invalid_argument{"conflicting replay prefix"};
                            continue;
                        }
                    }
                    if (!line_ids.insert(line.line_id).second)
                        throw std::invalid_argument{"duplicate response line ID"};
                    if (message_outbox_ready()) prefix.emplace_back(wire);
                    if (const auto* start = std::get_if<protocol_native::Start>(&line.payload)) {
                        if (started) throw std::invalid_argument{"duplicate response start"};
                        if (start->conversation_id != expected_conversation) {
                            outcome.status = RequestStatus::stale_response;
                            throw std::invalid_argument{"response does not echo this request's conversation"};
                        }
                        started = true;
                    } else if (!started) {
                        throw std::invalid_argument{"response has no start line"};
                    }
                    if (const auto* end = std::get_if<protocol_native::End>(&line.payload)) {
                        if (!replay_end.empty() && end->status != replay_end)
                            throw std::invalid_argument{"replay terminal does not match the request state"};
                        ended = true;
                        outcome.status = end->status == "complete" ? RequestStatus::complete
                            : end->status == "cancelled" ? RequestStatus::cancelled : RequestStatus::server_failure;
                        if (end->status != "complete") outcome.detail = "server response " + end->status;
                    }
                    // Observe even lines a feature filters out, before releasing any deferred actions.
                    line.reply_token = observe ? observe(line) : binding.cancellation;
                    outcome.lines.push_back(std::move(line));
                    // Actions and continuation controls remain behind valid terminal completion, except an action the server
                    // marked before_reply (action.before_reply.v1): it goes out now, like dialogue, and only once.
                    const bool early_action = outcome.lines.back().before_reply &&
                        std::holds_alternative<protocol_native::Action>(outcome.lines.back().payload);
                    if (incremental && replay_end != "error" &&
                        (early_action || std::holds_alternative<protocol_native::Dialogue>(outcome.lines.back().payload))) {
                        if (cancelled()) return false;
                        admitted_speech = true;
                        if (early_action) {
                            early_action_scope.mark();
                            early_actions.insert(outcome.lines.back().line_id);
                        }
                        callback(outcome.lines.back());
                    }
                }
                pending.erase(0, offset);
                return true;
            } catch (const std::exception& error) {
                parse_error = error.what();
                if (outcome.status != RequestStatus::stale_response) outcome.status = RequestStatus::malformed_response;
                return false;
            }
        };
        // The stream broke before its terminal line (message.outbox): read the rest of this reply from the durable queue.
        // Lines already taken are skipped by line id; the others go through feed() in the order they were sent, so the
        // callbacks, ordering and receipts are those of a stream that never broke. The wait ends at the terminal line, at
        // the request's deadline, or when the server says the request is unknown or was cancelled; a wake-up hint ends
        // each wait early. Returns true when the terminal line arrived.
        const auto request_timeout = std::chrono::milliseconds{timeout_ms == 0 ? options_.request_timeout_ms : timeout_ms};
        // Only dialogue and narrator turns are queued (the server's ResponseOutbox::DIALOGUE_TURN_EVENTS); every other
        // reply stays stream-only.
        const bool queued_turn = message_outbox_ready() && [&body] {
            try {
                const auto type = protocol_native::text(json::parse(body), "type");
                return type == "input_text" || type == "input_audio" || type == "activate" || type == "trigger" ||
                    type == "action_result" || type == "narrator_turn";
            } catch (const std::exception&) {
                return false;
            }
        }();
        const auto recover = [&]() -> bool {
            if (ended) return true;
            if (!queued_turn || !message_outbox_ready() || options_.protocol_version != 2 || cancelled()) return false;
            pending.clear();
            const auto effective_wait = pending_music_song
                ? std::max(request_timeout, std::chrono::milliseconds{music_song_wait_timeout_ms})
                : request_timeout;
            const auto deadline = std::chrono::steady_clock::now() + effective_wait;
            int stalled_reads{};
            std::string terminal_state;
            std::vector<std::uint64_t> message_ids;
            while (!cancelled() && std::chrono::steady_clock::now() < deadline) {
                const auto wake_epoch = wake_signal_.epoch();
                const auto replay = fetch_replay(request_id, cancelled, deadline);
                if (replay && replay->request_state == "cancelled") {
                    outcome.status = RequestStatus::cancelled;
                    outcome.detail = "server response cancelled";
                    return false;
                }
                if (replay && replay->request_state == "unknown") return false;
                if (replay && (replay->request_state == "complete" || replay->request_state == "failed")) {
                    const std::string_view replay_end = replay->request_state == "complete" ? "complete" : "error";
                    if (!terminal_state.empty() && terminal_state != replay->request_state) {
                        outcome.status = RequestStatus::malformed_response;
                        parse_error = "replay state changed";
                        return false;
                    }
                    // Stop previously admitted speech even if the error ending is still being queued.
                    if (replay->request_state == "failed") admission_guard.revoke();
                    terminal_state = replay->request_state;
                    replay_index = 0;
                    const auto before = line_ids.size();
                    for (const auto& queued : replay->messages) {
                        if (replay_index == message_ids.size()) message_ids.push_back(queued.message_id);
                        else if (message_ids[replay_index] != queued.message_id) {
                            outcome.status = RequestStatus::malformed_response;
                            parse_error = "replay message ID changed";
                            return false;
                        }
                        if (!feed(queued.wire + "\n", replay_end, queued.message_type)) return false;
                    }
                    // Let feed reject any entry after the terminal before releasing actions or acknowledging the reply.
                    if (ended) return true;
                    // The queue may still be filling after commit. Only count reads without new lines.
                    if (line_ids.size() != before) stalled_reads = 0;
                    else if (++stalled_reads > 3) return false;
                }
                (void)wake_signal_.wait_until(std::min(deadline, std::chrono::steady_clock::now()
                    + wake_signal_.message_poll_interval()), wake_epoch);
            }
            return false;
        };
        // Any response, failure or early return retires only this submission's filler.
        struct FillerScope {
            std::shared_ptr<FillerTurn> turn;
            void stop() const noexcept { if (turn) turn->cancel(); }
            ~FillerScope() { stop(); }
        } filler{};
        if (incremental && options_.submit_filler && filler_negotiated_.load() && target == "/main.php") {
            filler.turn = FillerTurn::prepare(body, options_.runtime_session_id, request_id, turn_id,
                                               binding.sequence, binding.cancellation);
            if (filler.turn) {
                try { options_.submit_filler(filler.turn); } catch (...) { filler.stop(); }
            }
        }
        const auto result = transport_.send(HttpRequest{
            .method = HttpMethod::post,
            .target = std::move(target),
            .content_type = "application/json",
            .body = std::move(body),
            .timeout_ms = timeout_ms == 0 ? options_.request_timeout_ms : timeout_ms,
            .accept = "application/x-ndjson",
            .maximum_response_bytes = options_.maximum_response_bytes,
            .response_chunk = incremental ? std::function<bool(std::string_view)>{[&](std::string_view bytes) {
                if (!bytes.empty()) filler.stop();
                received_chunks = true;
                return feed(bytes);
            }} : std::function<bool(std::string_view)>{},
            .cancellation = binding.cancellation,
        }, cancelled);
        filler.stop();
        if (cancelled()) {
            outcome.status = RequestStatus::cancelled;
            outcome.detail = "request cancelled before response delivery";
            return outcome;
        }
        if (!parse_error.empty()) {
            outcome.detail = parse_error;
            return outcome;
        }
        const bool recovered = !result.delivered() && result.failure != TransportFailure::cancelled
            && result.failure != TransportFailure::response_too_large && recover();
        if (!parse_error.empty()) {
            outcome.detail = parse_error;
            return outcome;
        }
        if (!result.delivered() && !recovered) {
            if (outcome.status == RequestStatus::cancelled) return outcome;
            outcome.status = result.failure == TransportFailure::cancelled
                                 ? RequestStatus::cancelled
                                 : RequestStatus::transport_failure;
            switch (result.failure) {
            case TransportFailure::timeout: outcome.detail = "server request timed out"; break;
            case TransportFailure::cancelled: outcome.detail = "request cancelled"; break;
            case TransportFailure::server_unavailable: outcome.detail = "server is unavailable"; break;
            case TransportFailure::response_too_large: outcome.detail = "server response exceeded its limit"; break;
            default: outcome.detail = "HTTP transport failed"; break;
            }
            return outcome;
        }
        if (!recovered) outcome.http_status = result.response.status;
        if (!recovered && (result.response.status < 200 || result.response.status >= 300)) {
            outcome.status = RequestStatus::http_failure;
            outcome.detail = "HTTP " + std::to_string(result.response.status);
            // Report only a bounded machine code, never provider text or the raw response body.
            if (result.response.body.size() <= 64U * 1024U) {
                try {
                    const auto error = json::parse(result.response.body);
                    const auto* code = error.find("code");
                    if (protocol_native::text(error, "schema") == "synth.error.response.v1"
                        && code && code->is_string()) {
                        const auto& value = code->as_string();
                        if (!value.empty() && value.size() <= 64 && value.front() >= 'a' && value.front() <= 'z'
                            && std::ranges::all_of(value, [](char ch) {
                                return (ch >= 'a' && ch <= 'z') || (ch >= '0' && ch <= '9')
                                    || ch == '_' || ch == '.' || ch == '-';
                            })) outcome.detail += ": " + value;
                    }
                } catch (const std::exception&) {
                    // Non-protocol errors retain the HTTP status without reflecting untrusted content.
                }
            }
            return outcome;
        }
        try {
            if (!recovered && !received_chunks && !feed(result.response.body)) {
                outcome.detail = parse_error;
                if (cancelled()) outcome.status = RequestStatus::cancelled;
                return outcome;
            }
            if (!ended && !recover()) {
                if (outcome.status == RequestStatus::cancelled) return outcome;
                if (!parse_error.empty()) {
                    outcome.detail = parse_error;
                    return outcome;
                }
                if (!pending.empty()) throw std::invalid_argument{"truncated NDJSON line"};
                throw std::invalid_argument{"response has no terminal line"};
            }
            if (!pending.empty()) throw std::invalid_argument{"truncated NDJSON line"};
            if (outcome.status == RequestStatus::complete && callback) {
                for (const auto& line : outcome.lines) {
                    if (cancelled()) {
                        outcome.status = RequestStatus::cancelled;
                        outcome.detail = "request cancelled before response delivery";
                        break;
                    }
                    if (!incremental || (!std::holds_alternative<protocol_native::Dialogue>(line.payload) &&
                                         !early_actions.contains(line.line_id))) callback(line);
                }
            }
        } catch (const std::exception& error) {
            outcome.status = RequestStatus::malformed_response;
            outcome.detail = error.what();
            return outcome;
        }
        // The whole reply was taken: queue its acknowledgement for asynchronous background flushing
        // so a blocking 2s POST /api/v1/messages/ack never stalls the dialogue turn critical path.
        if (ended && queued_turn && message_outbox_ready()) {
            bool notify_ack{};
            {
                std::scoped_lock lock{ack_mutex_};
                if (ack_requests_.size() < 64 && std::ranges::find(ack_requests_, request_id) == ack_requests_.end())
                    ack_requests_.push_back(request_id);
                notify_ack = acknowledgements_due_locked();
            }
            if (notify_ack && options_.acknowledgements_due) {
                try { options_.acknowledgements_due(); } catch (...) {}
            }
        }
        return outcome;
    }

    // Reads the unacknowledged queued lines of one of this session's requests; nullopt when the read failed or the ids are
    // not plain URL text.
    [[nodiscard]] std::optional<protocol_native::MessageReplay> fetch_replay(const std::string& request_id,
                                                                            const Cancelled& cancelled,
                                                                            std::chrono::steady_clock::time_point deadline) {
        const auto& session = options_.runtime_session_id;
        const auto url_safe = [](const std::string& value) {
            return !value.empty() && std::ranges::all_of(value, [](char c) {
                return std::isalnum(static_cast<unsigned char>(c)) || c == '-' || c == '_' || c == '.' || c == ':' || c == '~';
            });
        };
        if (!url_safe(session) || !url_safe(request_id)) return std::nullopt;
        HttpResult result;
        try {
            result = send_speech_request(HttpRequest{
                .method = HttpMethod::get,
                .target = "/api/v1/messages/?session_id=" + session + "&request_id=" + request_id,
                .content_type = {},
                .body = {},
                .timeout_ms = options_.request_timeout_ms,
                .accept = "application/json",
                .maximum_response_bytes = options_.maximum_response_bytes,
            }, cancelled, deadline);
        } catch (const std::exception&) {
            return std::nullopt;
        }
        if (!result.delivered() || result.response.status != 200) return std::nullopt;
        try {
            auto replay = protocol_native::decode_message_replay(result.response.body);
            if (replay.session_id != session || replay.request_id != request_id) return std::nullopt;
            return replay;
        } catch (const std::exception&) {
            return std::nullopt;
        }
    }

    [[nodiscard]] bool acknowledgements_due_locked() const noexcept {
        if (ack_requests_.empty() && ack_messages_.empty()) return false;
        return ack_requests_.size() + ack_messages_.size() >= 16 ||
            std::chrono::steady_clock::now() - ack_flushed_ >= std::chrono::seconds{5};
    }

    // Diary control replies are exactly start/status/end, never dialogue, actions or partial streams.
    static void validate_diary_status(RequestOutcome& outcome, bool polling, bool partial_supported = false) {
        if (outcome.status != RequestStatus::complete) return;
        const auto* status = outcome.lines.size() == 3
            ? std::get_if<protocol_native::Status>(&outcome.lines[1].payload) : nullptr;
        if (!status || (status->code != "diary_queued" && status->code != "diary_disabled" &&
            (!polling || (status->code != "diary_running" && status->code != "diary_ready" &&
                          status->code != "diary_failed" && status->code != "diary_cancelled" &&
                          (!partial_supported || status->code != "diary_partial"))))) {
            outcome.status = RequestStatus::malformed_response;
            outcome.detail = "invalid diary control response";
        } else outcome.detail = status->code;
    }

    [[nodiscard]] std::string next_id(std::string_view prefix) {
        return std::string{prefix} + ':' + std::to_string(generation_) + ':' + std::to_string(++id_counter_);
    }

    void require_ready() const {
        if (!initialized_ || halted_.load(std::memory_order_acquire)) throw std::logic_error{"SYNTH session is not initialized"};
    }
    [[nodiscard]] static bool valid_variant(std::string_view value) noexcept {
        return value == "flat" || value == "vr";
    }
    [[nodiscard]] static bool valid_wire_id(std::string_view value) noexcept {
        if (value.empty() || value.size() > 128 || !std::isalnum(static_cast<unsigned char>(value.front()))) {
            return false;
        }
        return std::ranges::all_of(value, [](char character) {
            return std::isalnum(static_cast<unsigned char>(character)) || character == '.' ||
                   character == '_' || character == ':' || character == '-';
        });
    }

    IHttpTransport& transport_;
    SessionOptions options_;
    // Serializes active dialogue turns and context publications only; background HTTP calls run concurrently.
    mutable std::recursive_mutex dialogue_turn_mutex_;
    // Serializes location catalog requests only, apart from the dialogue request mutex.
    mutable std::mutex location_request_mutex_;
    mutable std::mutex state_mutex_;
    std::uint64_t generation_{};
    std::uint64_t context_sequence_{};
    // Writes take state_mutex_ then this lock. Director checks the retained ACK under this
    // lock alone so its nonblocking Begin never runs under the general client state lock.
    mutable std::mutex context_receipt_mutex_;
    ContextReceipt published_context_;
    // Empty is idle. Zero stays exhausted until an exact ACK or a new session.
    std::optional<std::uint8_t> context_refresh_attempts_;
    std::uint64_t publication_sequence_{};
    std::uint64_t id_counter_{};
    bool initialized_{};
    std::atomic_bool vr_journal_v2_{};
    std::atomic_bool vr_journal_negotiated_{};
    std::atomic_bool quest_events_negotiated_{};
    std::atomic_bool player_events_negotiated_{};
    std::atomic_bool actor_events_negotiated_{};
    std::atomic_bool observed_deaths_negotiated_{};
    std::atomic_bool actor_resurrections_negotiated_{};
    std::atomic_bool extended_inventory_negotiated_{};
    std::atomic_bool combat_targets_negotiated_{};
    std::atomic_bool combat_contacts_negotiated_{};
    std::atomic_bool enemy_awareness_negotiated_{};
    std::atomic_bool location_ancestry_negotiated_{};
    std::atomic_bool location_catalog_negotiated_{};
    std::atomic_bool runtime_actors_negotiated_{};
    std::atomic_bool player_confirm_negotiated_{};
    std::mutex runtime_actor_mutex_;
    std::atomic<std::uint8_t> location_sync_request_{};
    std::mutex save_created_mutex_;
    std::atomic_bool observed_dialogue_negotiated_{};
    std::atomic_bool dialogue_topic_negotiated_{};
    std::atomic_bool trade_negotiated_{};
    std::atomic_bool reading_events_negotiated_{};
    std::atomic_bool vr_reading_text_negotiated_{};
    std::atomic_bool world_events_negotiated_{};
    std::atomic_bool vr_detail_events_negotiated_{};
    std::atomic_bool detail_events_negotiated_{};
    std::atomic_bool detail_events_v2_negotiated_{};
    std::atomic_bool detail_events_v3_negotiated_{};
    std::atomic_bool activation_events_negotiated_{};
    std::atomic_bool perk_events_negotiated_{};
    std::atomic_bool player_standing_negotiated_{};
    std::atomic_bool illness_events_negotiated_{};
    std::atomic_bool magazine_events_negotiated_{};
    std::atomic_bool speech_events_negotiated_{};
    std::atomic_bool discovery_events_negotiated_{};
    std::atomic_bool radstorm_events_negotiated_{};
    std::atomic<std::uint32_t> pickup_min_caps_{};
    std::atomic_bool plugin_actions_negotiated_{};
    std::atomic_bool action_before_reply_negotiated_{};
    // Request ids whose response delivered an early action and is still open (bounded; see EarlyActionScope), each with
    // the action receipts parked until it closes.
    struct EarlyActionResponse final {
        std::string request_id;
        std::vector<std::function<void()>> on_close;
    };
    mutable std::mutex early_action_mutex_;
    std::vector<EarlyActionResponse> early_action_requests_;
    std::atomic_bool event_comments_negotiated_{};
    std::atomic_bool overheard_reactions_negotiated_{};
    std::atomic<std::shared_ptr<const MenuGrant>> paired_menu_grant_{};
    // A weak slot binds this exact in-memory preview to one init grant. Dropping the last
    // preview releases its secret. No raw-body entry point is added to post_chat_panel.
    std::atomic_flag recent_busy_{};
    std::weak_ptr<const RecentOffer> recent_offer_;
    std::weak_ptr<const MenuGrant> recent_grant_;

    [[nodiscard]] RecentPreview recent_request(ContextReceipt receipt, core::CancellationToken opening,
                                               std::uint64_t count, bool allowed, RecentPreview prior) {
        if (recent_busy_.test_and_set()) return {};
        struct Release {
            std::atomic_flag& busy;
            ~Release() { busy.clear(); }
        } release{recent_busy_};
        const auto grant = paired_menu_grant_.load();
        if (prior && recent_offer_.lock() != prior) return {};
        std::string ticket;
        if (auto old = recent_offer_.lock()) ticket.swap(old->ticket_);
        recent_offer_.reset();
        using Clock = std::chrono::steady_clock;
        const auto start = Clock::now();
        if (runtime_variant() != "flat" || !allowed || !receipt || !grant || !opening.child_of(grant->token) ||
            std::ranges::find(options_.capabilities, "control.menu") == options_.capabilities.end() ||
            (prior && (recent_grant_.lock() != grant || prior->receipt_ != receipt ||
                       !prior->opening_.same_owner(opening) || start >= prior->expires_))) return {};
        const auto stopped = [&] {
            return halted_.load() || opening.is_cancelled() || paired_menu_grant_.load() != grant ||
                !transport_.supports_direct_menu() || (prior && Clock::now() >= prior->expires_);
        };
        const auto current = [&] {
            return initialized_ && receipt == published_context_ && receipt->sequence == context_sequence_ &&
                receipt->session_id == runtime_session_id() && receipt->generation.value() == generation_ &&
                opening.generation() == receipt->generation && !stopped();
        };
        // The receipt can retire during direct connection setup. Never wait on client state in a transport callback.
        const auto dispatch_stopped = [&] {
            std::unique_lock lock{state_mutex_, std::try_to_lock};
            return !lock.owns_lock() || !current();
        };
        try {
            std::string request;
            {
                std::scoped_lock lock{state_mutex_};
                if (!current()) return {};
                request = next_id("recent");
            }
            const auto expected = protocol_native::recent_history::owner(*receipt, request, count, bool(prior));
            const auto challenge = protocol_native::recent_history::nonce();
            HttpRequest probe{.method = HttpMethod::post, .target = "/api/v1/context/history-recent-delete",
                .content_type = "application/json", .body = json::write(json::Value{protocol_native::object({
                    {"type", "history.recent.probe"}, {"version", std::uint64_t{1}}, {"nonce", challenge}})}),
                .timeout_ms = 3000, .accept = "application/json", .maximum_response_bytes = 256};
            const auto support = transport_.send_direct_menu(probe, dispatch_stopped);
            if (!support.delivered() || support.response.status != 200 || stopped() ||
                !protocol_native::recent_history::supported(support.response.body, challenge)) return {};
            auto fields = expected;
            if (prior) {
                if (request == prior->request_) return {};
                fields.emplace_back("offer_request_id", prior->request_);
                fields.emplace_back("offer", std::move(ticket));
                fields.emplace_back("confirmed", true);
            }
            HttpRequest post{.method = HttpMethod::post, .target = "/api/v1/context/history-recent-delete",
                .content_type = "application/json", .body = json::write(json::Value{std::move(fields)}),
                .timeout_ms = 8000, .accept = "application/json", .maximum_response_bytes = 2048};
            {
                std::scoped_lock lock{state_mutex_};
                if (post.body.size() > 2048 || !current()) return {};
            }
            const auto response = transport_.send_direct_menu(post, dispatch_stopped);
            if (!response.delivered() || response.response.status != 200 || stopped()) return {};
            auto result = protocol_native::recent_history::decode(response.response.body, expected, prior ? prior->found : 0);
            std::scoped_lock lock{state_mutex_};
            if (!current()) return {};
            if (prior) return prior;
            auto preview = std::shared_ptr<RecentOffer>{new RecentOffer};
            preview->receipt_ = receipt;
            preview->opening_ = opening;
            preview->request_ = std::move(request);
            preview->ticket_ = std::move(result.ticket);
            preview->expires_ = start + std::chrono::minutes{2};
            if (Clock::now() >= preview->expires_) return {};
            preview->count = count;
            preview->found = result.lines;
            recent_grant_ = grant;
            recent_offer_ = preview;
            return preview;
        } catch (const std::exception&) {
            return {};
        }
    }
    std::atomic_bool message_outbox_negotiated_{};
    // Acknowledgements waiting for the next flush: whole replies by request id, speech results by message id.
    mutable std::mutex ack_mutex_;
    std::vector<std::string> ack_requests_;
    std::vector<std::uint64_t> ack_messages_;
    std::chrono::steady_clock::time_point ack_flushed_{};
    void set_notify_wake_port(std::uint16_t port) {
        if (notify_wake_port_.exchange(port, std::memory_order_acq_rel) == port && port == 0) return;
        if (options_.notify_wake_changed) options_.notify_wake_changed(port);
    }
    std::atomic<std::uint16_t> notify_wake_port_{};
    transport::WakeSignal wake_signal_;
    std::atomic_bool ambient_npc_negotiated_{};
    std::atomic_bool action_inventory_negotiated_{};
    std::atomic_bool worn_gear_negotiated_{};
    std::atomic_bool consumption_negotiated_{};
    std::atomic_bool transfer_negotiated_{};
    std::atomic_bool caps_negotiated_{};
    std::atomic_bool player_caps_negotiated_{};
    std::atomic_bool player_item_negotiated_{};
    std::atomic_bool gift_menu_negotiated_{};
    std::atomic_bool player_reactions_negotiated_{};
    std::atomic_bool companion_comments_negotiated_{};
    std::atomic_bool party_reactions_negotiated_{};
    std::atomic_bool quest_tracking_negotiated_{};
    std::atomic_bool quest_reactions_negotiated_{};
    std::atomic_bool manual_group_{};
    std::mutex route_mutex_;
    std::string blocked_turn_, group_turn_;
    std::uint64_t group_revision_{};

    // Text and voice freeze their route before the transport can publish any response.
    void bind_player_route(const std::string& turn, const protocol_native::ControlSelection& selection) {
        if (!selection.rechat_roster.empty() && !manual_group_ready())
            throw std::invalid_argument{"conversation group unavailable"};
        std::scoped_lock lock{route_mutex_};
        // Context publication can outlive a membership edit, even before a turn ID exists.
        if (selection.group_revision && *selection.group_revision != group_revision_) {
            blocked_turn_ = turn;
            throw std::invalid_argument{"conversation group changed before dispatch"};
        }
        // An aimed direct line omits the group roster while still opening Rechat to heard NPCs.
        // Only private turns (WHISPER or private object NPC) block Rechat continuation.
        if (selection.mode == "WHISPER" || selection.private_object) blocked_turn_ = turn;
        group_turn_ = selection.group_revision ? turn : std::string{};
    }

    std::atomic_bool rechat_scene_negotiated_{};
    std::atomic_bool social_tasks_negotiated_{};
    std::atomic_bool filler_negotiated_{};
    std::atomic_bool native_turn_negotiated_{}, vr_wait_negotiated_{};
    std::atomic_bool timed_rechat_{};
    std::atomic<std::uint64_t> speech_timing_{}; // 0, or SpeechTiming::pack().
    std::atomic<std::uint64_t> open_mic_settings_{}; // 0, or OpenMicSettings::pack().
    std::atomic<std::uint32_t> silent_lines_{}; // 0, or SilentLines::pack().
    std::atomic<std::uint32_t> conversation_tuning_{}; // 0, or 1 << 31 | delay_seconds << 8 | volume_percent.
    std::atomic_bool delivery_receipts_negotiated_{};
    std::atomic_bool conversation_negotiated_{};
    ConversationContinuity conversation_;
    std::atomic_bool actor_stats_negotiated_{};
    std::atomic_bool actor_condition_negotiated_{};
    std::atomic_bool survival_needs_negotiated_{};
    std::atomic_bool private_narrator_negotiated_{};
    std::atomic_bool private_narrator_object_negotiated_{};
    std::atomic_bool player_mood_negotiated_{};
    std::atomic_bool everyone_negotiated_{};
    std::atomic_bool readable_notes_negotiated_{};
    std::atomic_bool npc_hypnosis_negotiated_{};
    std::atomic_bool speech_gestures_negotiated_{};
    std::atomic_bool object_npcs_negotiated_{};
    std::atomic_bool place_names_negotiated_{};
    std::atomic_bool place_editor_negotiated_{};
    std::mutex object_npc_mutex_;
    std::mutex place_name_mutex_;
    std::atomic_bool name_targeting_negotiated_{};
    std::atomic_bool text_origin_negotiated_{};
    std::atomic_bool nearby_equipment_negotiated_{};
    std::atomic_bool item_effects_negotiated_{};
    std::atomic_bool settlements_negotiated_{};
    std::atomic_bool merchant_stock_negotiated_{};
    std::atomic_bool power_armor_detail_negotiated_{};
    std::atomic_bool player_stats_negotiated_{};
    std::atomic_bool isolated_render_negotiated_{};
    std::atomic_bool place_vision_negotiated_{};
    std::atomic_bool agents_deactivate_negotiated_{};
    std::atomic_bool music_performance_negotiated_{};
    std::atomic_bool speak_player_lines_{};
    std::atomic_bool physical_diaries_{};
    std::optional<std::vector<std::string>> place_vision_known_;  // guarded by state_mutex_
    std::atomic_bool place_vision_known_pending_{};
    std::atomic_bool npc_vision_negotiated_{};
    std::optional<std::vector<std::string>> npc_vision_known_;  // guarded by state_mutex_
    std::atomic_bool npc_vision_known_pending_{};
    std::atomic_bool npc_view_negotiated_{};
    bool halt_attempted_{};
    std::optional<InterruptedTurn> active_turn_anchor_;
    std::atomic_bool halted_{};
    std::atomic_bool process_exiting_{};
};

}  // namespace synth::client
