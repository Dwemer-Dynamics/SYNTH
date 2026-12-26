#pragma once
#include "core/cancellation.hpp"
#include "core/runtime_actors.hpp"
#include "core/save_context.hpp"
#include "core/snapshot.hpp"
#include "core/combat_contacts.hpp"
#include "core/enemy_awareness.hpp"
#include "core/quest_event_mailbox.hpp"
#include "core/player_event_sampler.hpp"
#include "core/event_witness.hpp"
#include "core/location_catalog.hpp"
#include "core/reading_event.hpp"
#include "core/world_event.hpp"
#include "core/power_armor_detail.hpp"
#include "core/player_stats.hpp"
#include "client/actor_event_binding.hpp"
#include "fallout/social_task_codec.hpp"

#include "protocol/json.hpp"
#include "net/game_rpc.hpp"

#include <algorithm>
#include <array>
#include <span>
#include <cctype>
#include <charconv>
#include <chrono>
#include <cstdint>
#include <cstdio>
#include <optional>
#include <stdexcept>
#include <string>
#include <string_view>
#include <variant>
#include <vector>

namespace synth::protocol_native {

// runtime_actor_id: the SYNTH id of an 0xFF actor (identity.runtime_actors); sent only on context target and audience.
struct Identity { std::string form_id, origin_plugin, playthrough_id, display_name, runtime_actor_id; };
struct InventoryItem {
    std::string form_id, origin_plugin, display_name;
    std::uint64_t count{}, form_type{};
    std::int64_t value{};
    double weight{};
    bool equipped{};
    // context.item_effects.v1: fitted mod FormIDs of an equipped weapon or armor; empty means unknown.
    std::vector<std::string> mod_form_ids;
};
struct FactionMembership {
    std::string form_id, origin_plugin, display_name, editor_id;
    std::int64_t rank{};
};
struct PackageState {
    bool available{};
    std::string form_id, origin_plugin, display_name, editor_id;
};
struct CombatTargetState {
    std::string observation{"unavailable"};
    std::optional<Identity> actor;
    std::string race;
};
struct CombatContactState {
    Identity actor, target;
    std::string race;
    double distance{};
    bool hostile{}, in_combat{};
    std::string line_of_sight;
};
struct VisibleEnemyState {
    Identity actor;
    std::string race;
    double distance{};
    bool hostile{},in_combat{};
    std::string line_of_sight;
};
struct RecentEnemyState { Identity actor;std::string race,observation;std::uint64_t age_ms{}; };
struct EnemyAwarenessState { std::vector<VisibleEnemyState> current;std::vector<RecentEnemyState> recent; };
struct ActorState {
    Identity actor;
    std::string base_form_id, base_origin_plugin;
    double x{}, y{}, z{}, distance{};
    bool alive{}, disabled{}, in_combat{}, hostile_to_player{}, sneaking{};
    std::uint64_t level{};
    std::string race, sex, voice_type;
    bool teammate{};
    double health_percent{}, action_points_percent{};
    std::vector<InventoryItem> inventory;
    std::string line_of_sight{"unknown"};
    std::vector<FactionMembership> factions;
    std::string faction_observation{"unavailable"};
    std::string life_state{"unknown"}, posture{"unknown"};
    bool weapon_drawn{};
    double movement_speed{};
    bool sprinting{}, talking_to_player{}, in_power_armor{};
    PackageState current_package;
    std::string inventory_observation{"unavailable"};
    std::string faction_completeness;
    bool health_percent_available{}, action_points_percent_available{};
    std::optional<CombatTargetState> combat_target;
    std::optional<std::vector<CombatContactState>> combat_contacts;
    std::optional<EnemyAwarenessState> enemy_awareness;
    std::optional<bool> conversation_held;
    std::optional<bool> wait_held;
    std::optional<core::ActorStats> actor_stats;
    std::optional<core::ActorCondition> actor_condition;
};
struct WorldState {
    std::string location, cell, worldspace, weather;
    bool interior{};
    std::uint64_t game_time_ticks{};
    std::optional<core::SceneIdentity> scene;
    std::optional<core::LocationIdentity> location_ref;
    std::optional<core::LocationAncestry> location_ancestry;
    bool radstorm{};  // Sent as world.radstorm only on flat with context.world_events.radstorm.v1 listed.
    // Sent as the top-level context.player_standing (context.player_standing.v1), not inside world.
    std::vector<core::FactionStanding> player_standing{};
};
// One action another plugin registered through the public mod API, as the init's plugin_actions lists it.
struct PluginActionDeclaration {
    std::string id, description;
    std::optional<std::string> argument;
};
struct LoadedPlugin {
    std::string plugin_name, form_id_prefix;
    bool is_light{};
    std::uint16_t compile_index{}, small_file_compile_index{}, partial_index{};
};
struct QuestState {
    std::string form_id, origin_plugin, display_name, editor_id;
    std::uint64_t current_stage{}, active_objectives{};
    std::vector<std::string> objectives;
    std::string objectives_observation{"partial"};
    std::optional<bool> tracked;
    std::optional<core::VrQuestJournal> vr_journal{};
};
struct NativeQuestTransition {
    core::QuestEvent event;
    std::string origin_plugin;
    std::uint64_t visibility_sequence{};
    bool operator==(const NativeQuestTransition&) const = default;
};
struct NativeQuestBatch {
    std::string batch_id;
    std::vector<NativeQuestTransition> events;
    bool operator==(const NativeQuestBatch&) const = default;
};
struct NativePlayerEvent {
    core::PlayerEventTransition transition;
    std::uint64_t age_ms{};
};
struct NativeActorBatch {
    std::uint64_t serial{}, age_ms{};
    std::shared_ptr<const client::BoundActorEventScene> capture;
};
// One first-observed vanilla line with its immutable witness grant; age is first observation to encoding.
struct NativeDialogueObservation {
    core::DialogueObservation observation;
    std::uint64_t age_ms{};
    std::optional<std::string> topic_kind{};
};
// One thing the player just read; age is observation to encoding, so a retry keeps the original capture.
struct NativeReadingEvent {
    core::ReadingEvent event;
    std::uint64_t age_ms{};
};
// One world event; age is observation to encoding, so a retry keeps the original capture.
struct NativeWorldEvent {
    core::WorldEvent event;
    std::uint64_t age_ms{};
};
struct NearbyItemState {
    std::string reference_id, base_form_id, cell_form_id;
    std::optional<std::string> reference_origin_plugin;
    std::string base_origin_plugin, cell_origin_plugin, display_name;
    double x{}, y{}, z{}, distance{}, weight{};
    std::uint64_t count{}, form_type{};
    std::int64_t value{};
    bool stealing{}, looking_at{}, held{};
};
struct PointOfInterestState {
    std::string reference_id, base_form_id, cell_form_id;
    std::optional<std::string> reference_origin_plugin;
    std::string base_origin_plugin, cell_origin_plugin, display_name, kind;
    double x{}, y{}, z{}, distance{};
    bool locked{}, looking_at{};
};
struct Narrator { std::string id, display_name; };
using Speaker = std::variant<Identity, Narrator>;
struct Media { std::string media_id, content_type, sha256; std::uint64_t size{}; };
struct Speech {
    std::string utterance_id, cache_key, status;
    std::uint64_t deadline_ms{};
    std::optional<Media> media;
    std::uint64_t message_id{}; // The queued message to fetch the result by; 0 when the server did not queue it.
};
struct TtsStatus {
    std::string cache_key, status, error_code;
    std::optional<Media> media;
};
// GET /api/v1/messages/<id> (protocol/v2/schemas/message-result.schema.json). Only the HTTP 200 result carries the owner and
// the payload; every other answer (pending, delivered again, cancelled, expired, unknown, unavailable) is a bare state.
struct MessageResult {
    std::uint64_t message_id{};
    std::string status, message_type, session_id, request_id;
    std::uint64_t generation{};
    std::optional<TtsStatus> payload;
};
struct VisualResponse {
    std::string request_id, turn_id, capture_id, status, detail;
    std::uint64_t generation{};
    bool ok{};
    std::string code{};
    std::optional<Media> portrait_media{};
};
// The six actions the player confirms first (protocol/v2/README.md, "Player-confirmed actions and action receipts").
inline constexpr std::array<std::string_view, 6> player_confirm_actions{
    "director_command", "spawn_caps", "spawn_item", "teleport_actor", "kill_target", "bring_npc"};
[[nodiscard]] inline bool is_player_confirm_action(std::string_view name) noexcept {
    return std::ranges::find(player_confirm_actions, name) != player_confirm_actions.end();
}
struct ActionConfirmation { std::string mode, summary; };
// Code points, as JSON Schema's maxLength counts them; continuation bytes are not counted.
[[nodiscard]] inline std::size_t utf8_length(std::string_view text) noexcept {
    return static_cast<std::size_t>(std::ranges::count_if(text, [](unsigned char ch) { return (ch & 0xC0) != 0x80; }));
}
[[nodiscard]] inline bool is_player_form_id(std::string_view form_id) noexcept {
    return form_id == "0x00000014" || form_id == "0X00000014";
}
struct Action {
    std::string action_id, idempotency_key, name, capability;
    Identity actor;
    std::optional<Identity> target;
    json::Value arguments;
    std::uint64_t deadline_ms{};
    // Companion orders only: the line_id of the reply dialogue line this order rides on.
    std::string reply_line_id;
    // Player-confirmed actions only (action.player_confirm): the box text the server wrote. Never run on receipt.
    std::optional<ActionConfirmation> confirmation;
    // Group companion orders only: this order is one member's order riding the addressed speaker's reply line.
    bool group{};
};
// conversation_id is the request's own id echoed by the server (dialogue.conversation); empty when none.
struct Start { std::string server_version; std::string conversation_id; bool music_performance{}; };
// One IDLE (its plugin and local FormID) named by its cue: a reviewed Fallout4.esm one, or an imported one.
struct DialogueGesture { std::string cue; std::string plugin; std::uint32_t idle_form_id{}; };
// Optional server-resolved facial expression carried on a v2 dialogue line.
struct DialogueExpression {
    std::string name;
    std::string emotion;
    float intensity{0.66F};
    float strength{0.9F};
    bool clear_on_end{};
};
struct Dialogue {
    Speaker speaker;
    std::string text;
    std::optional<Media> media;
    std::optional<Speech> speech;
    std::optional<Identity> listener;
    bool native_turn{}; // Explicit server marker: this line is a receipt-owned native-turn utterance.
    // Explicit server marker: this ordinary NPC line was enrolled for a delivery receipt (dialogue.delivery_receipts).
    bool receipt_required{};
    // Spectator (dialogue.spectator.v1): an NPC line addressed to the player carries the policy revision its request was
    // admitted under; the client withdraws the whole reply once a newer revision is applied.
    std::optional<std::uint64_t> spectator_revision;
    // speech.gesture.v1 (flat): the speaker's gesture idle as this line starts; absent when none or malformed.
    std::optional<DialogueGesture> gesture;
    std::uint64_t drunk_until_ticks{};
    enum class Timing { wait, overlap, interrupt, prepare };
    Timing timing{Timing::wait};
    bool music_song_intro{};
    bool music_song{};
    // Optional silent-player subtitle reading-time gate: hold NPC reply only when speak_player_lines is true.
    std::optional<bool> speak_player_lines;
    // Optional server-resolved facial expression for this dialogue line.
    std::optional<DialogueExpression> expression;
    // Optional fixed action failure feedback shown when this dialogue line finishes ("unclear", "unavailable", "item_missing").
    std::string action_feedback;
    std::string action_feedback_item;
};
// dialogue.spectator.v1: the policy snapshot and this runtime's private binding, granted only by a v2 init acknowledgement.
struct SpectatorGrant { std::string epoch; std::uint64_t revision{}; bool enabled{}; std::string binding; };
// Acknowledged session audience (dialogue.everyone): carried by the negotiated init acknowledgement and control_state.
struct ControlAudience { bool everyone{}; std::uint64_t reset_epoch{}; };
// Named NPC chat modes (control.chat_modes, beside control.menu): carried only by control_state. An empty selected key
// keeps the legacy model slot; "rotate" picks among opted-in modes per reply.
inline bool valid_chat_mode_key(std::string_view key) noexcept {
    return !key.empty() && key.size() <= 32 && key[0] >= 'a' && key[0] <= 'z' &&
        std::ranges::all_of(key, [](char c) { return (c >= 'a' && c <= 'z') || (c >= '0' && c <= '9') || c == '_'; });
}
struct ChatModeOption { std::string key, name, icon, color; };
struct ChatModes { std::string selected; std::vector<ChatModeOption> items; };
// Stop AI Quests (control.ai_quests): every control_state says the server can stop them; the answer to an
// ai_quests/stop_all control also carries how many it stopped.
struct AiQuestsControl { std::optional<std::uint64_t> stopped; };
// The Custom Location card's answer (place_name with an action, status place_result; place-name.schema.json#/$defs/state):
// the place whose radius holds the player's spot afterwards, and how many places the playthrough holds of how many.
struct PlaceHere { std::uint64_t place_id{}; std::string name; std::vector<std::string> tags; std::string description; double radius{}; };
struct PlaceState { std::string outcome; std::optional<PlaceHere> here; std::uint64_t count{}, limit{}; };
// The server's verdict on the stored location catalog (location_sync, beside a granted location_catalog): whether the
// game should export again and why. A reason is present exactly when an export is needed.
enum class LocationSyncReason : unsigned char { none, empty, never_exported, load_order_changed };
struct LocationSync { bool needs_sync{}; LocationSyncReason reason{LocationSyncReason::none}; };
// Settings > Conversations timing (dialogue.conversation_tuning.v1), carried only by an accepted init.
struct ConversationTuning { std::uint32_t delay_seconds{}; std::uint32_t volume_percent{}; };
// Settings > Conversations spoken line timing (dialogue.speech_timing.v1), carried only by an accepted init.
// cancel_on_combat is present only when the web setting replaces the game's own [Behavior] CancelDialogueOnCombat.
struct SpeechTiming {
    std::uint32_t gap_ms{}, variation_percent{}, overlap_chance{}, overlap_ms{}, voices{};
    std::optional<bool> cancel_on_combat;
    // One word for an atomic, never zero for a real value.
    [[nodiscard]] std::uint64_t pack() const noexcept {
        return std::uint64_t{1} << 63U | std::uint64_t{gap_ms} << 32U | std::uint64_t{overlap_ms} << 20U |
            std::uint64_t{overlap_chance} << 12U | std::uint64_t{variation_percent} << 4U | std::uint64_t{voices} << 2U |
            (cancel_on_combat ? (*cancel_on_combat ? 2U : 1U) : 0U);
    }
    [[nodiscard]] static std::optional<SpeechTiming> unpack(std::uint64_t packed) noexcept {
        if (packed == 0) return std::nullopt;
        const auto part = [packed](unsigned shift, std::uint32_t mask) { return static_cast<std::uint32_t>(packed >> shift) & mask; };
        SpeechTiming result{part(32, 0xFFFU), part(4, 0xFFU), part(12, 0xFFU), part(20, 0xFFFU), part(2, 0x3U), std::nullopt};
        if (part(0, 0x3U) != 0) result.cancel_on_combat = part(0, 0x3U) == 2;
        return result;
    }
};

// Settings > NPC Voice silent game lines (dialogue.silent_lines.v1), carried only by an accepted init while they are on.
struct SilentLines {
    bool scenes{}, hold_choice{};
    std::uint32_t wait_ms{};
    // One word for an atomic, never zero for a real value.
    [[nodiscard]] std::uint32_t pack() const noexcept {
        return 1U << 31U | wait_ms << 2U | (hold_choice ? 2U : 0U) | (scenes ? 1U : 0U);
    }
    [[nodiscard]] static std::optional<SilentLines> unpack(std::uint32_t packed) noexcept {
        if (packed == 0) return std::nullopt;
        return SilentLines{(packed & 1U) != 0, (packed & 2U) != 0, packed >> 2U & 0x1FFFU};
    }
};

// Settings > Conversations open mic rows (audio.open_mic_settings.v1), carried only by an accepted init. No `enabled`, and
// zero for end_delay_ms or sensitivity, keep the game's own [OpenMic] setting.
struct OpenMicSettings {
    std::optional<bool> enabled;
    bool ignore_while_npc_speaks{}, pause_in_combat{};
    std::uint32_t end_delay_ms{}, min_speech_ms{}, sensitivity{}, per_minute{};
    // One word for an atomic, never zero for a real value.
    [[nodiscard]] std::uint64_t pack() const noexcept {
        return std::uint64_t{1} << 63U | std::uint64_t{sensitivity} << 40U | std::uint64_t{end_delay_ms} << 28U |
            std::uint64_t{min_speech_ms} << 16U | std::uint64_t{per_minute} << 8U | (pause_in_combat ? 8U : 0U) |
            (ignore_while_npc_speaks ? 4U : 0U) | (enabled ? (*enabled ? 2U : 1U) : 0U);
    }
    [[nodiscard]] static std::optional<OpenMicSettings> unpack(std::uint64_t packed) noexcept {
        if (packed == 0) return std::nullopt;
        const auto part = [packed](unsigned shift, std::uint32_t mask) { return static_cast<std::uint32_t>(packed >> shift) & mask; };
        OpenMicSettings result{std::nullopt, part(2, 1U) != 0, part(3, 1U) != 0, part(28, 0xFFFU), part(16, 0xFFFU),
            part(40, 0x3FFFU), part(8, 0x3FU)};
        if (part(0, 0x3U) != 0) result.enabled = part(0, 0x3U) == 2;
        return result;
    }
};
// One daily routine entry (npc.schedules, beside a context_accepted): sleep or work between two minutes of the game day,
// at a remembered place's BGSLocation (required for work). A meet entry is one meeting with the player at a place, only
// on game day once_day. The client applies it (client/npc_schedule.hpp).
struct NpcScheduleWire { std::string schedule_id; std::uint64_t revision{}; Identity actor; bool sleep{};
    std::uint16_t start_minute{}, end_minute{}; std::string location_form_id, location_origin_plugin; bool meet{};
    std::optional<std::uint32_t> once_day; };
// The NPC of a meeting entry reached its place on that day (context.schema.json schedule_arrival; flat npc.schedules).
struct ScheduleArrival { std::string schedule_id; std::uint64_t revision{}; std::uint32_t day{}; };
// A recent authored AI quest event for the flat HUD (status.schema.json authored_quest_notices, beside context.quest_events):
// the game shows each new id once; the server builds the text.
struct AuthoredQuestNotice { std::string id, text; };
// speech.name_targeting.v1: the spoken line opened with another offered candidate's name; nothing else ran.
struct SpeechRetarget { Identity target; std::string transcript; };
struct Status { std::string code, detail; bool rechat_scene{}, combat_targets{}, ambient_npc{}, combat_contacts{}, enemy_awareness{}, social_tasks{}, native_turn{}, actor_stats{}, companion_combat_comments{}, location_ancestry{}, private_narrator{}, observed_dialogue{};
    std::optional<ControlAudience> control_audience; std::optional<ChatModes> chat_modes; std::optional<AiQuestsControl> ai_quests; bool delivery_receipts{}, narrator_object{}, actor_condition{}, survival_needs{}, trade_confirmation{}, reading_events{}; bool conversation{}; bool location_catalog{}; std::optional<LocationSync> location_sync; std::uint16_t notify_wake_port{}; std::string rpc_game_token; std::optional<SpectatorGrant> spectator; bool runtime_actors{}; bool player_confirm{}; bool world_events{}; bool detail_events{}; bool detail_events_v2{}; bool detail_events_v3{}; bool activation_events{}; bool vr_quest_stage{}, vr_journal{}, vr_journal_v2{}, vr_wait{}; bool perk_events{}; bool player_standing{}; bool action_before_reply{}; bool illness_events{}; bool magazine_events{}; bool speech_events{}; bool discovery_events{}; bool radstorm_events{}; std::optional<std::uint32_t> pickup_min_caps; bool event_comments{}; bool party_reactions{}; bool overheard_reactions{}; bool readable_notes{}; bool npc_hypnosis{}; bool object_npcs{}; bool place_names{}; bool place_editor{}; bool speech_gesture{}; bool message_outbox{}; bool plugin_actions{};
    std::optional<std::vector<NpcScheduleWire>> npc_schedules;
    std::optional<std::vector<AuthoredQuestNotice>> authored_quest_notices;
    std::optional<PlaceState> place_state;
    bool paired_menu_routes{}; bool menu_portraits{}; bool dialogue_topic{}; bool player_mood{}; bool filler_media{}; bool menu_known_profiles{}; bool menu_known_cards{};
    // speech.name_targeting.v1 (flat): the init grant, and the terminal `speech_retarget` answer to a voice turn.
    bool name_targeting{}, text_origin{}, chat_suggestions{}; std::optional<SpeechRetarget> speech_retarget;
    bool actor_resurrections{};
    bool observed_deaths{};
    bool vr_player_events{};
    // context.vr_reading_text.v1 (VR 1.2.72): book, magazine, terminal and holotape text, with the reading grant.
    bool vr_reading_text{};
    // context.world_events.vr_detail.v1 (VR 1.2.72): lock, terminal hack, craft, settlement built, perk, illness, addiction, pickup and cleared events.
    bool vr_detail_events{};
    // dialogue.quest_reactions (VR 1.2.72): quest_updated reactions backed by vr_journal.v2 stage transitions.
    bool vr_quest_reactions{};
    bool rechat_timing{};
    std::optional<ConversationTuning> conversation_tuning;
    std::optional<SpeechTiming> speech_timing;
    std::optional<OpenMicSettings> open_mic;
    std::optional<SilentLines> silent_lines;
    // protocol.capabilities_max.v1: an accepted init's server takes up to this many capabilities (256), or 0 when unsaid.
    std::uint16_t capabilities_max{};
    // context.nearby_equipment.v1 (flat): the init grant for equipped-only samples of nearby NPCs.
    bool nearby_equipment{};
    // context.item_effects.v1 (flat): the init grant for fitted mod FormIDs on equipped gear.
    bool item_effects{};
    // context.settlements.v1 (flat and VR): the init grant for the player's settlements in later contexts.
    bool settlements{};
    // context.merchant_stock.v1 (flat and VR): the init grant for live merchant vendor-chest stock and caps.
    bool merchant_stock{};
    // context.power_armor_detail.v1 (flat and VR): the init grant for detailed player Power Armor telemetry.
    bool power_armor_detail{};
    // context.player_stats.v1 (flat; VR gated): the init grant for real Fallout 4 career Pip-Boy misc stats.
    bool player_stats{};
    // vision.place_background.v1 (flat): the init grant for place_describe captures of a new location.
    bool place_vision{};
    bool isolated_render{};
    // Beside place_vision: the lowercase worldspace|location keys of places that already have a look; none when unsaid.
    std::optional<std::vector<std::string>> place_vision_known;
    // vision.npc_background.v1 (flat): the init grant for npc_describe captures, and beside it the lowercase
    // playthrough|plugin|form id keys of NPCs that already have a look; none when unsaid.
    bool npc_vision{};
    std::optional<std::vector<std::string>> npc_vision_known;
    // vision.npc_view.v1 (flat): the init grant for npc_view captures.
    bool npc_view{};
    bool manual_group{}; bool worn_gear{};
    // agents.deactivate.v1 (flat and VR): init grant and context_accepted playthrough sync.
    bool agents_deactivate{};
    std::optional<std::vector<Identity>> deactivated_actors;
    bool music_performance{};
    std::optional<bool> speak_player_lines;
    std::optional<bool> physical_diaries; };
struct SocialTaskOffer { runtime::SocialTaskDescriptor task; };
struct End { std::string status; };
// Private narrator (narrator.private.v1): a named definition revision, never an actor identity.
struct NarratorRef { std::string definition_id; std::uint64_t revision_id{}; std::string display_name; };
struct NarratorReply { NarratorRef narrator; std::uint64_t parent_state_id{}; std::string text; Speech speech; };
struct NarratorTranscriptEntry { bool narrator{}; std::string display_name, text; };
// Talking-object identity (narrator.object.v1): exactly the wire form, normalised by the sender. A null plugin names a
// runtime-created reference; core/talking_object.hpp builds it from the snapshot.
struct NarratorObjectRef {
    std::optional<std::string> ref_plugin;
    std::string ref_id, base_plugin, base_id;
    [[nodiscard]] bool operator==(const NarratorObjectRef&) const = default;
};
struct NarratorObjectBinding { std::string definition_id; NarratorObjectRef object; };
// A Narration page update waiting for the player's answer (narrator.offers.v1): a revision or selection change.
struct NarratorOffer { std::uint64_t offer_id{}; NarratorRef narrator; bool switch_selection{}; };
// The answer to `/narrator read`: the readable's title and the passage read or reached, of all.
struct NarratorReading { std::string title, status; std::uint64_t passage{}, passages{}; };
struct NarratorDynamicProfile {
    std::string personality;
    std::string style;
    std::string goals;
    [[nodiscard]] bool empty() const noexcept { return personality.empty() && style.empty() && goals.empty(); }
    bool operator==(const NarratorDynamicProfile&) const = default;
};
struct NarratorState {
    std::uint64_t state_id{};
    std::optional<NarratorRef> selected;
    std::vector<NarratorRef> definitions;
    std::vector<NarratorTranscriptEntry> transcript;
    std::vector<NarratorRef> available;
    std::string next_cursor;
    std::vector<NarratorRef> object_definitions;
    std::vector<NarratorObjectBinding> objects;
    // Automatic line kinds the server's settings switch on (narrator.triggers.v1); known only when the server sent them.
    std::vector<std::string> triggers;
    bool triggers_known{};
    std::optional<NarratorOffer> offer;
    std::string guest_id;
    std::optional<NarratorReading> reading;
    std::optional<NarratorDynamicProfile> dynamic_profile;
    // The unselected roster narrator an addressed turn or transcript answered for (`/narrator talk`).
    std::string addressed_id;
    // Only in a chorus turn's state (`/narrator chorus`, on narrator.conversation.v1): the members, lead voice first, the
    // member who answers and why ("named", "decided" or "lead").
    std::vector<std::string> chorus;
    std::string routed_id, via;
};
using Payload = std::variant<Start, Dialogue, Action, Status, End, SocialTaskOffer, NarratorReply, NarratorState>;
struct Line {
    std::string line_id, request_id, turn_id, runtime_variant;
    std::uint64_t generation{};
    Payload payload;
    std::uint64_t protocol_version{1};
    std::uint64_t context_sequence{};
    // Local delivery only. Copies buffered for rechat retain the same response lifetime.
    core::CancellationToken reply_token{};
    // action.before_reply.v1: an action line marked "delivery": "before_reply", which may start while its reply streams.
    bool before_reply{};
    std::optional<std::chrono::steady_clock::time_point> action_received{}; // Local only, before stream deferral.
};

inline const json::Value& required(const json::Value& object, std::string_view key) {
    const auto* value = object.find(key);
    if (!value) throw std::invalid_argument{"missing protocol field: " + std::string{key}};
    return *value;
}
inline void closed_object(const json::Value& value,
                          std::initializer_list<std::string_view> allowed) {
    if (!value.is_object()) throw std::invalid_argument{"protocol value is not an object"};
    for (const auto& [key, ignored] : value.as_object()) {
        (void)ignored;
        if (std::ranges::find(allowed, std::string_view{key}) == allowed.end())
            throw std::invalid_argument{"unknown protocol field: " + key};
    }
}
// A conversation_id is a lowercase UUID the client created: 8-4-4-4-12 lowercase hex, version 1-8, variant 8-b.
[[nodiscard]] inline bool valid_conversation_id(std::string_view value) noexcept {
    if (value.size() != 36) return false;
    for (std::size_t i = 0; i < value.size(); ++i) {
        const char c = value[i];
        if (i == 8 || i == 13 || i == 18 || i == 23) { if (c != '-') return false; continue; }
        if (!((c >= '0' && c <= '9') || (c >= 'a' && c <= 'f'))) return false;
        if (i == 14 && (c < '1' || c > '8')) return false;
        if (i == 19 && c != '8' && c != '9' && c != 'a' && c != 'b') return false;
    }
    return true;
}
inline std::string text(const json::Value& object, std::string_view key) {
    const auto& value = required(object, key);
    if (!value.is_string()) throw std::invalid_argument{"protocol field is not text"};
    return value.as_string();
}
inline bool boolean(const json::Value& object, std::string_view key) {
    const auto& value = required(object, key);
    if (!value.is_bool()) throw std::invalid_argument{"protocol field is not a boolean"};
    return value.as_bool();
}
inline std::uint64_t integer(const json::Value& object, std::string_view key) {
    const auto& value = required(object, key);
    if (const auto* item = std::get_if<std::uint64_t>(&value.storage())) return *item;
    if (const auto* item = std::get_if<std::int64_t>(&value.storage()); item && *item >= 0) return static_cast<std::uint64_t>(*item);
    throw std::invalid_argument{"protocol field is not an unsigned integer"};
}
inline Identity identity(const json::Value& value) {
    closed_object(value, {"form_id", "origin_plugin", "playthrough_id", "display_name"});
    Identity out{text(value, "form_id"), text(value, "origin_plugin"), text(value, "playthrough_id"),
                 value.find("display_name") ? text(value, "display_name") : ""};
    if (out.form_id.size() != 10 || !out.form_id.starts_with("0x") || out.origin_plugin.find_first_of("/\\") != std::string::npos || out.playthrough_id.empty())
        throw std::invalid_argument{"invalid protocol identity"};
    return out;
}
inline Media media(const json::Value& value) {
    closed_object(value, {"schema", "media_id", "content_type", "sha256", "size"});
    if (text(value, "schema") != "synth.media.v1")
        throw std::invalid_argument{"invalid media schema"};
    Media out{text(value,"media_id"), text(value,"content_type"), text(value,"sha256"), integer(value,"size")};
    if (out.media_id != "media/" + out.sha256 || out.sha256.size()!=64 || out.size==0 ||
        out.size > 16U * 1024U * 1024U) throw std::invalid_argument{"invalid media reference"};
    return out;
}
inline Speech speech(const json::Value& value) {
    closed_object(value, {"schema", "utterance_id", "cache_key", "status", "deadline_ms", "media", "message_id"});
    if (text(value, "schema") != "synth.speech.v1")
        throw std::invalid_argument{"invalid speech schema"};
    Speech out{text(value, "utterance_id"), text(value, "cache_key"), text(value, "status"),
               integer(value, "deadline_ms"), std::nullopt};
    if (out.utterance_id.empty() || out.utterance_id.size() > 128 || out.cache_key.size() != 32 ||
        (out.status != "pending" && out.status != "ready" && out.status != "failed") ||
        out.deadline_ms == 0 || out.deadline_ms > 120000)
        throw std::invalid_argument{"invalid speech job"};
    if (const auto* value_media = value.find("media")) out.media = media(*value_media);
    if (out.status == "ready" && !out.media)
        throw std::invalid_argument{"ready speech job has no media"};
    if (value.find("message_id")) {
        out.message_id = integer(value, "message_id");
        if (out.message_id == 0 || out.message_id > 9'007'199'254'740'991ULL)
            throw std::invalid_argument{"invalid speech message id"};
    }
    return out;
}
inline TtsStatus decode_tts_status_value(const json::Value& root);
inline TtsStatus decode_tts_status(std::string_view wire) {
    return decode_tts_status_value(json::parse(wire));
}
inline MessageResult decode_message_result(std::string_view wire) {
    const auto root = json::parse(wire);
    closed_object(root, {"schema", "message_id", "status", "message_type", "session_id", "request_id", "generation",
                         "completed_at", "delivered_at", "payload"});
    if (text(root, "schema") != "synth.message.v1") throw std::invalid_argument{"invalid message schema"};
    MessageResult result;
    result.message_id = integer(root, "message_id");
    result.status = text(root, "status");
    if (result.message_id == 0 || result.message_id > 9'007'199'254'740'991ULL ||
        (result.status != "delivered" && result.status != "pending" && result.status != "cancelled" &&
         result.status != "expired" && result.status != "unknown" && result.status != "unavailable"))
        throw std::invalid_argument{"invalid message result"};
    if (!root.find("payload")) {
        // A bare state: pending, cancelled, expired, unknown, unavailable, or "delivered" for a fetch that came too late.
        if (root.find("delivered_at") || root.find("message_type") || root.find("session_id"))
            throw std::invalid_argument{"message state carries an owner without a payload"};
        return result;
    }
    if (result.status != "delivered") throw std::invalid_argument{"undelivered message carries a payload"};
    result.message_type = text(root, "message_type");
    result.session_id = text(root, "session_id");
    result.request_id = text(root, "request_id");
    result.generation = integer(root, "generation");
    if (result.message_type != "speech" || result.session_id.empty() || result.session_id.size() > 128 ||
        result.request_id.empty() || result.request_id.size() > 256 || result.generation == 0)
        throw std::invalid_argument{"invalid delivered message owner"};
    result.payload = decode_tts_status_value(required(root, "payload"));
    return result;
}
// GET /api/v1/messages/?session_id=&request_id= (protocol/v2/schemas/message-replay.schema.json, capability message.outbox): the
// queued lines of one reply the client has not acknowledged, oldest first, each kept as its compact response-line JSON so it
// goes through decode_line like a streamed line, and the request's state.
struct ReplayedLine {
    std::uint64_t message_id{};
    std::string message_type, wire;
};
struct MessageReplay {
    std::string session_id, request_id, request_state;
    std::vector<ReplayedLine> messages;
};
inline MessageReplay decode_message_replay(std::string_view wire) {
    const auto root = json::parse(wire);
    closed_object(root, {"schema", "session_id", "request_id", "request_state", "messages"});
    if (text(root, "schema") != "synth.message.replay.v1") throw std::invalid_argument{"invalid message replay schema"};
    MessageReplay replay{text(root, "session_id"), text(root, "request_id"), text(root, "request_state"), {}};
    const auto& state = replay.request_state;
    if (replay.session_id.empty() || replay.session_id.size() > 128 || replay.request_id.empty() || replay.request_id.size() > 256 ||
        (state != "claimed" && state != "streaming" && state != "complete" && state != "failed" && state != "cancelled" &&
         state != "unknown"))
        throw std::invalid_argument{"invalid message replay owner"};
    const auto& messages = required(root, "messages");
    if (!messages.is_array() || messages.as_array().size() > 64) throw std::invalid_argument{"invalid message replay list"};
    std::uint64_t previous{};
    for (const auto& item : messages.as_array()) {
        closed_object(item, {"message_id", "message_type", "payload"});
        ReplayedLine line{integer(item, "message_id"), text(item, "message_type"), json::write(required(item, "payload"))};
        // Ids grow in the order the lines were stored, which is the order they were sent.
        if (line.message_id <= previous || line.message_id > 9'007'199'254'740'991ULL || line.message_type.empty() ||
            line.message_type.size() > 64 || !std::ranges::all_of(line.message_type, [](char c) { return (c >= 'a' && c <= 'z') || c == '_'; }) ||
            !required(item, "payload").is_object())
            throw std::invalid_argument{"invalid replayed message"};
        previous = line.message_id;
        replay.messages.push_back(std::move(line));
    }
    return replay;
}
// Spectator revisions are canonical decimal strings (spectator-sync.schema.json $defs/revision).
inline std::uint64_t spectator_revision(const json::Value& value) {
    const auto& digits = value.as_string();
    std::uint64_t revision{};
    const auto [end, error] = std::from_chars(digits.data(), digits.data() + digits.size(), revision);
    if (digits.empty() || digits.size() > 18 || error != std::errc{} || end != digits.data() + digits.size() ||
        (digits.size() > 1 && digits.front() == '0'))
        throw std::invalid_argument{"invalid spectator revision"};
    return revision;
}
inline std::string spectator_epoch(const json::Value& value) {
    const auto& epoch = value.as_string();
    if (epoch.size() != 36) throw std::invalid_argument{"invalid spectator epoch"};
    for (std::size_t index = 0; index < epoch.size(); ++index) {
        const bool dash = index == 8 || index == 13 || index == 18 || index == 23;
        if (dash ? epoch[index] != '-' : !((epoch[index] >= '0' && epoch[index] <= '9') || (epoch[index] >= 'a' && epoch[index] <= 'f')))
            throw std::invalid_argument{"invalid spectator epoch"};
    }
    return epoch;
}
// POST /api/v1/spectator/sync (protocol/v2/schemas/spectator-sync.schema.json): a policy read that also acknowledges the
// revision this runtime has applied. The binding goes in the X-SYNTH-Binding header, never here.
inline std::string encode_spectator_sync(std::string_view session_id, std::uint64_t generation, std::string_view epoch,
                                         std::uint64_t applied_revision) {
    if (session_id.empty() || session_id.size() > 128 || generation == 0 || generation > 9'007'199'254'740'991ULL ||
        epoch.size() != 36 || applied_revision > 999'999'999'999'999'999ULL)
        throw std::invalid_argument{"invalid spectator sync"};
    return json::write(json::Value{json::Value::Object{{"schema", "synth.spectator.sync.v1"}, {"session_id", std::string{session_id}},
        {"generation", generation}, {"epoch", std::string{epoch}}, {"applied_revision", std::to_string(applied_revision)}}});
}
// The answer of POST /api/v1/spectator/sync (protocol/v2/schemas/spectator-state.schema.json).
struct SpectatorState { std::string epoch; std::uint64_t revision{}; bool enabled{}; std::optional<std::uint64_t> applied_revision; };
inline SpectatorState decode_spectator_state(std::string_view wire) {
    const auto root = json::parse(wire);
    closed_object(root, {"schema", "epoch", "revision", "enabled", "applied_revision"});
    if (text(root, "schema") != "synth.spectator.state.v1") throw std::invalid_argument{"invalid spectator state schema"};
    SpectatorState state{spectator_epoch(required(root, "epoch")), spectator_revision(required(root, "revision")),
                         required(root, "enabled").as_bool(), std::nullopt};
    const auto& applied = required(root, "applied_revision");
    if (!applied.is_null()) state.applied_revision = spectator_revision(applied);
    if (state.enabled != (state.revision % 2 == 1) || (state.applied_revision && *state.applied_revision > state.revision))
        throw std::invalid_argument{"invalid spectator state"};
    return state;
}
// POST /api/v1/messages/ack (protocol/v2/schemas/message-ack.schema.json): the reply lines of the listed requests and the
// listed message ids are acknowledged and never returned again.
inline std::string encode_message_ack(std::string_view session_id, const std::vector<std::string>& request_ids,
                                      const std::vector<std::uint64_t>& message_ids) {
    if (session_id.empty() || session_id.size() > 128 || (request_ids.empty() && message_ids.empty()) ||
        request_ids.size() > 64 || message_ids.size() > 64)
        throw std::invalid_argument{"invalid message acknowledgement"};
    json::Value::Object ack{{"schema", "synth.message.ack.v1"}, {"session_id", std::string{session_id}}};
    if (!request_ids.empty()) {
        json::Value::Array ids;
        for (const auto& id : request_ids) {
            if (id.empty() || id.size() > 256 || std::ranges::count(request_ids, id) != 1)
                throw std::invalid_argument{"invalid acknowledged request id"};
            ids.emplace_back(id);
        }
        ack.emplace_back("request_ids", std::move(ids));
    }
    if (!message_ids.empty()) {
        json::Value::Array ids;
        for (const auto id : message_ids) {
            if (id == 0 || id > 9'007'199'254'740'991ULL || std::ranges::count(message_ids, id) != 1)
                throw std::invalid_argument{"invalid acknowledged message id"};
            ids.emplace_back(id);
        }
        ack.emplace_back("message_ids", std::move(ids));
    }
    return json::write(json::Value{std::move(ack)});
}
// What a delivered queue message means for the line that waits for it. A result is kept only when it belongs to this session
// and generation and to this line's cache key: the server returns a completed message once, so a result of a retired session
// or generation (a stale result that completed after a save load or a restart) is dropped, never played.
enum class QueuedSpeechVerdict : unsigned char { ready, failed, stale };
inline QueuedSpeechVerdict judge_queued_speech(const MessageResult& result, std::string_view session_id,
                                               std::uint64_t generation, std::string_view cache_key) noexcept {
    if (result.status != "delivered" || !result.payload || result.session_id != session_id ||
        result.generation != generation || result.payload->cache_key != cache_key)
        return QueuedSpeechVerdict::stale;
    if (result.payload->status == "failed" && !result.payload->media) return QueuedSpeechVerdict::failed;
    if (result.payload->status != "ready" || !result.payload->media) return QueuedSpeechVerdict::stale;
    return QueuedSpeechVerdict::ready;
}
inline TtsStatus decode_tts_status_value(const json::Value& root) {
    if (!root.is_object()) throw std::invalid_argument{"TTS status is not an object"};
    for (const auto& [key, ignored] : root.as_object()) {
        (void)ignored;
        if (key != "schema" && key != "cache_key" && key != "status" &&
            key != "updated_at" && key != "error_code" && key != "media")
            throw std::invalid_argument{"unknown TTS status field"};
    }
    if (text(root, "schema") != "synth.tts_status.v1")
        throw std::invalid_argument{"invalid TTS status schema"};
    TtsStatus result{text(root, "cache_key"), text(root, "status"), {}, std::nullopt};
    if (result.cache_key.size() != 32 ||
        (result.status != "pending" && result.status != "ready" &&
         result.status != "failed" && result.status != "unknown"))
        throw std::invalid_argument{"invalid TTS status"};
    if (const auto* code = root.find("error_code")) {
        if (!code->is_string() || code->as_string().size() > 64)
            throw std::invalid_argument{"invalid TTS error code"};
        result.error_code = code->as_string();
    }
    if (const auto* value_media = root.find("media")) result.media = media(*value_media);
    if (result.status == "ready" && !result.media)
        throw std::invalid_argument{"ready TTS status has no media"};
    return result;
}
inline Speaker speaker(const json::Value& value) {
    if (value.find("form_id")) return identity(value);
    closed_object(value, {"kind", "id", "display_name"});
    if (text(value, "kind") != "narrator" || text(value, "id") != "narrator")
        throw std::invalid_argument{"invalid protocol speaker"};
    return Narrator{text(value, "id"), text(value, "display_name")};
}
inline bool narrator_definition_id(std::string_view value) noexcept {
    return value.size() == 35 && value.starts_with("nd-") &&
        std::ranges::all_of(value.substr(3), [](char ch) { return (ch >= '0' && ch <= '9') || (ch >= 'a' && ch <= 'f'); });
}
inline std::uint64_t narrator_record_id(const json::Value& object, std::string_view key, std::uint64_t minimum = 1) {
    const auto value = integer(object, key);
    if (value < minimum || value > 9'007'199'254'740'991ULL) throw std::invalid_argument{"invalid narrator record id"};
    return value;
}
inline std::string bounded_text(const json::Value& object, std::string_view key, std::size_t limit) {
    auto value = text(object, key);
    if (value.empty() || value.size() > limit * 4) throw std::invalid_argument{"narrator text is out of bounds"};
    return value;
}
inline NarratorRef narrator_ref(const json::Value& value) {
    closed_object(value, {"definition_id", "revision_id", "display_name"});
    NarratorRef out{text(value, "definition_id"), narrator_record_id(value, "revision_id"), bounded_text(value, "display_name", 64)};
    if (!narrator_definition_id(out.definition_id)) throw std::invalid_argument{"invalid narrator definition"};
    return out;
}
inline bool narrator_plugin_name(std::string_view value) noexcept {
    return !value.empty() && value.size() <= 255 && value.find_first_of("/\\") == std::string_view::npos &&
        value.size() > 4 && [&] {
            const auto lower = [](char ch) { return static_cast<char>(ch >= 'A' && ch <= 'Z' ? ch + ('a' - 'A') : ch); };
            const std::string suffix{lower(value[value.size() - 3]), lower(value[value.size() - 2]), lower(value[value.size() - 1])};
            return value[value.size() - 4] == '.' && (suffix == "esm" || suffix == "esp" || suffix == "esl");
        }();
}
// 0x followed by eight upper-case hexadecimal digits.
inline bool narrator_wire_id(std::string_view value) noexcept {
    return value.size() == 10 && value.starts_with("0x") && std::ranges::all_of(value.substr(2), [](char ch) {
        return (ch >= '0' && ch <= '9') || (ch >= 'A' && ch <= 'F'); });
}
inline bool narrator_object_valid(const NarratorObjectRef& value) noexcept {
    const auto local = [](std::string_view id) { return narrator_wire_id(id) && id.substr(2, 2) == "00" && id != "0x00000000"; };
    const auto reference = value.ref_plugin ? narrator_plugin_name(*value.ref_plugin) && local(value.ref_id)
        : narrator_wire_id(value.ref_id) && value.ref_id.substr(2, 2) == "FF" && value.ref_id != "0xFF000000";
    return reference && narrator_plugin_name(value.base_plugin) && local(value.base_id);
}
inline json::Value narrator_object_value(const NarratorObjectRef& value) {
    return json::Value{json::Value::Object{{"ref_plugin", value.ref_plugin ? json::Value{*value.ref_plugin} : json::Value{nullptr}},
        {"ref_id", value.ref_id}, {"base_plugin", value.base_plugin}, {"base_id", value.base_id}}};
}
inline NarratorObjectRef narrator_object(const json::Value& value) {
    closed_object(value, {"ref_plugin", "ref_id", "base_plugin", "base_id"});
    const auto& plugin = required(value, "ref_plugin");
    NarratorObjectRef out{plugin.is_null() ? std::nullopt : std::optional<std::string>{text(value, "ref_plugin")},
        text(value, "ref_id"), text(value, "base_plugin"), text(value, "base_id")};
    if (!narrator_object_valid(out)) throw std::invalid_argument{"invalid narrator object"};
    return out;
}
// The automatic narrator line kinds of narrator.triggers.v1, and smart_wait of narrator.smart_wait.v1.
inline bool narrator_trigger_kind(std::string_view value) noexcept {
    return value == "welcome" || value == "random" || value == "bored" || value == "quest" || value == "readable" ||
        value == "smart_wait";
}
inline NarratorState narrator_state(const json::Value& value) {
    closed_object(value, {"state_id", "selected", "definitions", "transcript", "available", "next_cursor", "object_definitions", "objects", "triggers", "offer", "guest_id", "reading", "dynamic_profile", "addressed_id", "chorus", "routed_id", "via"});
    NarratorState out{narrator_record_id(value, "state_id", 0), std::nullopt, {}, {}, {}, {}};
    if (const auto* selected = value.find("selected")) out.selected = narrator_ref(*selected);
    const auto& definitions = required(value, "definitions");
    const auto& transcript = required(value, "transcript");
    if (!definitions.is_array() || definitions.as_array().size() > 16 || !transcript.is_array() || transcript.as_array().size() > 24 ||
        (out.state_id == 0 && out.selected))
        throw std::invalid_argument{"invalid narrator state"};
    for (const auto& definition : definitions.as_array()) out.definitions.push_back(narrator_ref(definition));
    if (const auto* available = value.find("available")) {
        if (!available->is_array() || available->as_array().size() > 16) throw std::invalid_argument{"invalid narrator library"};
        for (const auto& definition : available->as_array()) out.available.push_back(narrator_ref(definition));
    } else out.available = out.definitions;
    if (const auto* library = value.find("object_definitions")) {
        if (!library->is_array() || library->as_array().size() > 16) throw std::invalid_argument{"invalid narrator object library"};
        for (const auto& definition : library->as_array()) out.object_definitions.push_back(narrator_ref(definition));
    }
    if (const auto* bound = value.find("objects")) {
        if (!bound->is_array() || bound->as_array().size() > 16) throw std::invalid_argument{"invalid narrator objects"};
        for (const auto& binding : bound->as_array()) {
            closed_object(binding, {"definition_id", "object"});
            NarratorObjectBinding entry{text(binding, "definition_id"), narrator_object(required(binding, "object"))};
            if (!narrator_definition_id(entry.definition_id)) throw std::invalid_argument{"invalid narrator object definition"};
            out.objects.push_back(std::move(entry));
        }
    }
    if (const auto* triggers = value.find("triggers")) {
        if (!triggers->is_array() || triggers->as_array().size() > 6) throw std::invalid_argument{"invalid narrator triggers"};
        for (const auto& entry : triggers->as_array()) {
            auto kind = entry.is_string() ? entry.as_string() : std::string{};
            if (!narrator_trigger_kind(kind) || std::ranges::find(out.triggers, kind) != out.triggers.end())
                throw std::invalid_argument{"invalid narrator trigger"};
            out.triggers.push_back(std::move(kind));
        }
        out.triggers_known = true;
    }
    if (value.find("guest_id")) {
        out.guest_id = text(value, "guest_id");
        // The selected narrator is invited only as the lead voice of a chorus chain.
        if (!out.selected ||
            std::ranges::none_of(out.definitions, [&](const auto& ref) { return ref.definition_id == out.guest_id; }))
            throw std::invalid_argument{"invalid narrator guest"};
    }
    if (value.find("addressed_id")) {
        out.addressed_id = text(value, "addressed_id");
        if ((out.selected && out.addressed_id == out.selected->definition_id) ||
            std::ranges::none_of(out.definitions, [&](const auto& ref) { return ref.definition_id == out.addressed_id; }))
            throw std::invalid_argument{"invalid addressed narrator"};
    }
    if (const auto* chorus = value.find("chorus"); chorus || value.find("routed_id") || value.find("via")) {
        if (!chorus || !chorus->is_array() || chorus->as_array().size() < 2 || chorus->as_array().size() > 16 || !out.selected)
            throw std::invalid_argument{"invalid narrator chorus"};
        for (const auto& member : chorus->as_array()) {
            auto id = member.is_string() ? member.as_string() : std::string{};
            if (std::ranges::find(out.chorus, id) != out.chorus.end() ||
                std::ranges::none_of(out.definitions, [&](const auto& ref) { return ref.definition_id == id; }))
                throw std::invalid_argument{"invalid narrator chorus"};
            out.chorus.push_back(std::move(id));
        }
        out.routed_id = text(value, "routed_id");
        out.via = text(value, "via");
        if (out.chorus.front() != out.selected->definition_id || std::ranges::find(out.chorus, out.routed_id) == out.chorus.end() ||
            (out.via != "named" && out.via != "decided" && out.via != "lead") || (out.via == "lead" && out.routed_id != out.chorus.front()))
            throw std::invalid_argument{"invalid narrator chorus"};
    }
    if (const auto* offer = value.find("offer")) {
        closed_object(*offer, {"offer_id", "definition_id", "revision_id", "display_name", "switch_selection"});
        const auto id = narrator_record_id(*offer, "offer_id");
        // The rest of an offer is a narrator reference; its id is checked on its own.
        out.offer = NarratorOffer{id, NarratorRef{text(*offer, "definition_id"), narrator_record_id(*offer, "revision_id"),
                                                  bounded_text(*offer, "display_name", 64)}};
        if (offer->find("switch_selection")) {
            out.offer->switch_selection = boolean(*offer, "switch_selection");
            if (!out.state_id || !out.offer->switch_selection ||
                (out.selected && out.selected->definition_id == out.offer->narrator.definition_id) || std::ranges::none_of(out.definitions, [&](const auto& ref) {
                    return ref.definition_id == out.offer->narrator.definition_id && ref.revision_id == out.offer->narrator.revision_id;
                })) throw std::invalid_argument{"invalid narrator switch"};
        }
        if (!narrator_definition_id(out.offer->narrator.definition_id)) throw std::invalid_argument{"invalid narrator offer"};
    }
    if (const auto* reading = value.find("reading")) {
        closed_object(*reading, {"title", "status", "passage", "passages"});
        out.reading = NarratorReading{bounded_text(*reading, "title", 120), text(*reading, "status"),
                                      narrator_record_id(*reading, "passage"), narrator_record_id(*reading, "passages")};
        if ((out.reading->status != "reading" && out.reading->status != "finished" && out.reading->status != "stopped") ||
            out.reading->passage > out.reading->passages) throw std::invalid_argument{"invalid narrator reading"};
    }
    if (const auto* dynamic = value.find("dynamic_profile")) {
        closed_object(*dynamic, {"personality", "style", "goals"});
        NarratorDynamicProfile profile;
        if (dynamic->find("personality")) profile.personality = bounded_text(*dynamic, "personality", 4000);
        if (dynamic->find("style")) profile.style = bounded_text(*dynamic, "style", 2000);
        if (dynamic->find("goals")) profile.goals = bounded_text(*dynamic, "goals", 1000);
        if (!profile.empty()) out.dynamic_profile = std::move(profile);
    }
    if (value.find("next_cursor")) {
        out.next_cursor = text(value, "next_cursor");
        if (out.next_cursor.size() != 64 || !std::ranges::all_of(out.next_cursor, [](char ch) {
            return (ch >= '0' && ch <= '9') || (ch >= 'a' && ch <= 'f'); })) throw std::invalid_argument{"invalid narrator cursor"};
    }
    for (const auto& entry : transcript.as_array()) {
        closed_object(entry, {"role", "display_name", "text"});
        const auto role = text(entry, "role");
        if (role != "player" && role != "narrator") throw std::invalid_argument{"invalid narrator transcript role"};
        out.transcript.push_back({role == "narrator", bounded_text(entry, "display_name", 64), bounded_text(entry, "text", 4096)});
    }
    return out;
}
// A plugin file name an imported gesture may come from (response-line.schema.json $defs/gesture).
[[nodiscard]] inline bool gesture_plugin(std::string_view plugin) noexcept {
    const auto alnum = [](unsigned char ch) { return (ch >= '0' && ch <= '9') || (ch >= 'A' && ch <= 'Z') || (ch >= 'a' && ch <= 'z'); };
    return plugin.size() >= 5 && plugin.size() <= 123 && alnum(static_cast<unsigned char>(plugin.front())) &&
           std::ranges::all_of(plugin, [&](unsigned char ch) { return alnum(ch) || ch == ' ' || ch == '.' || ch == '_' || ch == '-'; }) &&
           (plugin.ends_with(".esm") || plugin.ends_with(".esp") || plugin.ends_with(".esl"));
}
// speech.gesture.v1: a malformed gesture is refused on its own; the line that carries it is still delivered.
[[nodiscard]] inline std::optional<DialogueGesture> dialogue_gesture(const json::Value& value) noexcept {
    try {
        closed_object(value, {"cue", "plugin", "form_id"});
        auto cue = text(value, "cue");
        auto plugin = text(value, "plugin");
        const auto form = text(value, "form_id");
        const auto upper_hex = [](unsigned char ch) { return (ch >= '0' && ch <= '9') || (ch >= 'A' && ch <= 'F'); };
        if (cue.empty() || cue.size() > 48 || cue.front() < 'a' || cue.front() > 'z' ||
            !std::ranges::all_of(cue, [](unsigned char ch) { return (ch >= 'a' && ch <= 'z') || (ch >= '0' && ch <= '9') || ch == '_'; }) ||
            !gesture_plugin(plugin) || form.size() != 8 || !form.starts_with("0x") ||
            !std::ranges::all_of(std::string_view{form}.substr(2), upper_hex))
            return std::nullopt;
        std::uint32_t idle{};
        std::from_chars(form.data() + 2, form.data() + form.size(), idle, 16);
        if (idle == 0) return std::nullopt;
        return DialogueGesture{std::move(cue), std::move(plugin), idle};
    } catch (...) {
        return std::nullopt;
    }
}
[[nodiscard]] inline DialogueExpression dialogue_expression(const json::Value& value) {
    closed_object(value, {"name", "emotion", "intensity", "strength", "clear_on_end"});
    DialogueExpression out;
    out.emotion = text(value, "emotion");
    constexpr std::array<std::string_view, 8> emotions{"happy", "sad", "angry", "fearful", "surprised", "puzzled", "disgusted", "neutral"};
    if (std::ranges::find(emotions, out.emotion) == emotions.end())
        throw std::invalid_argument{"invalid dialogue expression emotion"};
    const auto unit = [&](std::string_view key) {
        const auto& field = required(value, key);
        if (!field.is_number()) throw std::invalid_argument{"invalid dialogue expression number"};
        const double number = field.as_double();
        if (!std::isfinite(number) || number < 0.0 || number > 1.0)
            throw std::invalid_argument{"dialogue expression number out of range"};
        return static_cast<float>(number);
    };
    out.strength = unit("strength");
    out.clear_on_end = boolean(value, "clear_on_end");
    if (value.find("intensity")) out.intensity = unit("intensity");
    if (value.find("name")) {
        out.name = text(value, "name");
        const auto is_ascii_alpha = [](char ch) noexcept {
            return (ch >= 'a' && ch <= 'z') || (ch >= 'A' && ch <= 'Z');
        };
        const auto is_ascii_ident = [&](char ch) noexcept {
            return is_ascii_alpha(ch) || (ch >= '0' && ch <= '9') || ch == '_';
        };
        if (out.name.empty() || out.name.size() > 64 || !is_ascii_alpha(out.name.front()) ||
            !std::ranges::all_of(out.name, is_ascii_ident))
            throw std::invalid_argument{"invalid dialogue expression name"};
    }
    return out;
}
inline Line decode_line(std::string_view wire) {
    auto root = json::parse(wire);
    const auto version = integer(root, "protocol_version");
    if (version == 2) {
        closed_object(root, {"schema", "protocol_version", "type", "line_id", "request_id", "turn_id",
                             "generation", "game", "runtime_variant", "payload", "context_sequence", "delivery"});
    } else {
        closed_object(root, {"schema", "protocol_version", "type", "line_id", "request_id", "turn_id",
                             "generation", "game", "runtime_variant", "payload"});
    }
    if ((version != 1 && version != 2) || text(root,"schema") != "synth.response.line.v" + std::to_string(version) || text(root,"game")!="fo4")
        throw std::invalid_argument{"unsupported response line"};
    Line line{text(root,"line_id"), text(root,"request_id"), text(root,"turn_id"), text(root,"runtime_variant"), integer(root,"generation"), Start{}};
    line.protocol_version = version;
    line.context_sequence = version == 2 ? integer(root, "context_sequence") : 0;
    if (line.context_sequence > 9'007'199'254'740'991ULL)
        throw std::invalid_argument{"response context sequence is out of bounds"};
    if (line.runtime_variant != "flat" && line.runtime_variant != "vr")
        throw std::invalid_argument{"invalid response runtime lane"};
    const auto type=text(root,"type"); const auto& payload=required(root,"payload");
    if (root.find("delivery")) {
        if (type != "action" || text(root, "delivery") != "before_reply" || line.context_sequence == 0)
            throw std::invalid_argument{"invalid response line delivery"};
        line.before_reply = true;
    }
    if(type=="response_start") {
        if (version == 2) closed_object(payload, {"server_version", "conversation_id", "music_performance"});
        else closed_object(payload, {"server_version"});
        std::string echoed = payload.find("conversation_id") ? text(payload,"conversation_id") : std::string{};
        if (payload.find("conversation_id") && !valid_conversation_id(echoed)) throw std::invalid_argument{"invalid conversation echo"};
        bool music_perf{};
        if (payload.find("music_performance")) {
            if (!boolean(payload, "music_performance")) throw std::invalid_argument{"invalid music_performance marker"};
            music_perf = true;
        }
        line.payload=Start{text(payload,"server_version"), std::move(echoed), music_perf};
    }
    else if(type=="dialogue") {
        if (version == 2) closed_object(payload, {"speaker", "text", "media", "speech", "listener", "native_turn", "receipt_required",
                                                  "player_directed", "spectator_revision", "gesture", "drunk_until_ticks", "rechat_timing",
                                                  "music_song_intro", "music_song", "speak_player_lines", "expression",
                                                  "action_feedback", "action_feedback_item"});
        else closed_object(payload, {"speaker", "text", "media", "speech"});
        Dialogue d{speaker(required(payload,"speaker")), text(payload,"text"), std::nullopt,
                   std::nullopt};
        if(auto* m=payload.find("media")) d.media=media(*m);
        if(auto* s=payload.find("speech")) d.speech=speech(*s);
        if(const auto* value=payload.find("gesture")) d.gesture=dialogue_gesture(*value);
        if(const auto* value=payload.find("expression")) d.expression=dialogue_expression(*value);
        if(payload.find("action_feedback")) {
            d.action_feedback = text(payload, "action_feedback");
            if (d.action_feedback != "unclear" && d.action_feedback != "unavailable" && d.action_feedback != "item_missing")
                throw std::invalid_argument{"invalid action_feedback code"};
        }
        if(payload.find("action_feedback_item")) {
            if (d.action_feedback != "item_missing")
                throw std::invalid_argument{"action_feedback_item requires item_missing"};
            d.action_feedback_item = text(payload, "action_feedback_item");
            if (d.action_feedback_item.empty() || d.action_feedback_item.size() > 40)
                throw std::invalid_argument{"invalid action_feedback_item length"};
        }
        // An invalid optional expiry clears the idle without losing the spoken line.
        if ((line.runtime_variant == "flat" || line.runtime_variant == "vr") && payload.find("drunk_until_ticks")) {
            try {
                const auto until = integer(payload, "drunk_until_ticks");
                if (until <= 9'007'199'254'740'991ULL) d.drunk_until_ticks = until;
            } catch (const std::invalid_argument&) {
                d.drunk_until_ticks = 0;
            }
        }
        if(const auto* marker=payload.find("native_turn")) {
            if(!marker->as_bool() || !std::holds_alternative<Identity>(d.speaker))
                throw std::invalid_argument{"native_turn marker requires an identified speaker"};
            d.native_turn=true;
        }
        if(const auto* marker=payload.find("receipt_required")) {
            if(!marker->as_bool() || d.native_turn || line.context_sequence==0 || !std::holds_alternative<Identity>(d.speaker))
                throw std::invalid_argument{"receipt_required marker requires a bound ordinary NPC line"};
            d.receipt_required=true;
        }
        if (const auto* marker = payload.find("music_song_intro")) {
            if (!marker->as_bool() || line.context_sequence == 0 || !std::holds_alternative<Identity>(d.speaker))
                throw std::invalid_argument{"music_song_intro requires a bound NPC dialogue line with boolean true"};
            d.music_song_intro = true;
        }
        if (const auto* marker = payload.find("music_song")) {
            if (!marker->as_bool() || line.context_sequence == 0 || !std::holds_alternative<Identity>(d.speaker) ||
                !d.speech || d.music_song_intro)
                throw std::invalid_argument{"music_song requires a bound NPC dialogue line with speech and no music_song_intro"};
            d.music_song = true;
        }
        if (const auto* marker = payload.find("speak_player_lines")) {
            d.speak_player_lines = marker->as_bool();
        }
        if (payload.find("rechat_timing")) {
            const auto timing = text(payload, "rechat_timing");
            if (!d.receipt_required || !d.speech || d.speech->status == "failed" ||
                (timing != "overlap" && timing != "interrupt" && timing != "prepare"))
                throw std::invalid_argument{"invalid Rechat timing"};
            d.timing = timing == "prepare" ? Dialogue::Timing::prepare :
                       timing == "interrupt" ? Dialogue::Timing::interrupt : Dialogue::Timing::overlap;
        }
        if (payload.find("player_directed") || payload.find("spectator_revision")) {
            const auto* marker=payload.find("player_directed");
            const auto* revision=payload.find("spectator_revision");
            if(!marker || !revision || !marker->as_bool() || line.context_sequence==0 || !std::holds_alternative<Identity>(d.speaker))
                throw std::invalid_argument{"player_directed marker requires its revision and an identified NPC speaker"};
            d.spectator_revision=spectator_revision(*revision);
        }
        if (const auto* listener=payload.find("listener")) {
            d.listener=identity(*listener);
            const auto* actor=std::get_if<Identity>(&d.speaker);
            std::uint32_t form{};
            const auto& id=d.listener->form_id;
            const auto [end,error]=std::from_chars(id.data()+2,id.data()+id.size(),form,16);
            const auto equal_folded=[](std::string_view left,std::string_view right) {
                const auto lower=[](unsigned char ch) { return ch>='A' && ch<='Z' ? ch+('a'-'A') : ch; };
                return std::ranges::equal(left,right,[&](auto a,auto b) { return lower(a)==lower(b); });
            };
            const auto& plugin=d.listener->origin_plugin;
            const auto& save=d.listener->playthrough_id;
            const auto alphanumeric=[](unsigned char ch) {
                return (ch>='a' && ch<='z') || (ch>='A' && ch<='Z') || (ch>='0' && ch<='9');
            };
            const bool valid_plugin=plugin.size()>4 && plugin.size()<=255 &&
                (equal_folded(std::string_view{plugin}.substr(plugin.size()-4),".esm") ||
                 equal_folded(std::string_view{plugin}.substr(plugin.size()-4),".esp") ||
                 equal_folded(std::string_view{plugin}.substr(plugin.size()-4),".esl")) &&
                std::ranges::none_of(plugin,[](unsigned char ch) { return ch<0x20 || ch==0x7f; });
            if (!actor || line.context_sequence==0 || error!=std::errc{} || end!=id.data()+id.size() || form==0
                || !valid_plugin || save.size()>128 || !alphanumeric(save.front())
                || !std::ranges::all_of(save,[&](unsigned char ch) { return alphanumeric(ch) || ch=='.' || ch=='_' || ch==':' || ch=='-'; })
                || d.listener->display_name.size()>255 || (listener->find("display_name") && d.listener->display_name.empty())
                || d.listener->playthrough_id!=actor->playthrough_id
                || (equal_folded(id,actor->form_id) && equal_folded(d.listener->origin_plugin,actor->origin_plugin)))
                throw std::invalid_argument{"invalid canonical dialogue listener"};
        }
        line.payload=std::move(d);
    }
    else if(type=="action") {
        closed_object(payload, {"action"});
        const auto& a=required(payload,"action");
        closed_object(a, {"schema", "action_id", "idempotency_key", "name", "capability", "actor",
                          "target", "arguments", "deadline_ms", "reply_line_id", "confirmation", "group"});
        if (text(a, "schema") != "synth.action.v1")
            throw std::invalid_argument{"invalid action schema"};
        std::optional<Identity> target;
        if (const auto* value=a.find("target")) target=identity(*value);
        const auto& arguments=required(a,"arguments");
        if (!arguments.is_object()) throw std::invalid_argument{"action arguments are not an object"};
        closed_object(arguments, {"target_name", "item", "amount", "location", "message", "instruction", "speed",
                                  "item_form_id", "item_origin_plugin", "count", "price", "plugin_action", "argument", "location_form_id", "location_origin_plugin",
                                  "pace", "worn", "recipe", "revision", "steps", "door", "door_ref", "destination", "anywhere"});
        Action decoded{text(a,"action_id"),text(a,"idempotency_key"),text(a,"name"),
                       text(a,"capability"),identity(required(a,"actor")),std::move(target),
                       arguments,integer(a,"deadline_ms"),a.find("reply_line_id")?text(a,"reply_line_id"):std::string{}};
        // A player-confirmed action (action.player_confirm) is only ever the captured player's, flat or VR, bound, with its
        // box text and the 60 s confirm deadline; the confirmation block on any other action is malformed.
        const auto* confirmation = a.find("confirmation");
        if (is_player_confirm_action(decoded.name)) {
            if (!confirmation || (line.runtime_variant != "flat" && line.runtime_variant != "vr") || line.context_sequence == 0 || line.protocol_version != 2 ||
                decoded.capability != "action." + decoded.name || decoded.deadline_ms != 60000 ||
                !is_player_form_id(decoded.actor.form_id) || !decoded.reply_line_id.empty())
                throw std::invalid_argument{"invalid player-confirmed action"};
            closed_object(*confirmation, {"mode", "summary"});
            ActionConfirmation box{text(*confirmation, "mode"), text(*confirmation, "summary")};
            if (box.mode != "player_confirm" || box.summary.empty() || utf8_length(box.summary) > 200)
                throw std::invalid_argument{"invalid player confirmation"};
            closed_object(arguments, {"amount", "item", "item_form_id", "location", "location_form_id", "instruction", "message", "target_name"});
            if (arguments.as_object().size() > 8) throw std::invalid_argument{"too many confirm action arguments"};
            decoded.confirmation = std::move(box);
        } else if (confirmation) {
            throw std::invalid_argument{"confirmation on an action that is not player-confirmed"};
        }
        // A group marker is only ever true, on a bound v2 Follow, Stop Following, Take a Seat or End Order action.
        if (a.find("group")) {
            if (!boolean(a, "group") || line.protocol_version != 2 || decoded.reply_line_id.empty() ||
                (decoded.name != "follow_player" && decoded.name != "stop_following" &&
                 decoded.name != "take_a_seat" && decoded.name != "end_order"))
                throw std::invalid_argument{"invalid group order marker"};
            decoded.group = true;
        }
        // Go Through carries door (and optional door_ref); Travel To carries destination (and optional location ref/anywhere).
        if (decoded.name == "go_through") {
            closed_object(arguments, {"door", "door_ref"});
            const auto door = text(arguments, "door");
            if (line.runtime_variant != "flat" || door.empty() || door.size() > 128 || decoded.target ||
                decoded.capability != "action.go_through")
                throw std::invalid_argument{"invalid go_through action"};
            if (const auto* ref = arguments.find("door_ref")) {
                closed_object(*ref, {"form_id", "origin_plugin"});
                const auto fid = text(*ref, "form_id");
                const auto plug = text(*ref, "origin_plugin");
                if (fid.size() != 10 || !fid.starts_with("0x") || fid == "0x00000000" || plug.empty() || plug.size() > 255)
                    throw std::invalid_argument{"invalid go_through door_ref"};
            }
        } else if (arguments.find("door") || arguments.find("door_ref")) {
            throw std::invalid_argument{"go_through arguments on another action"};
        }
        if (decoded.name == "travel_to") {
            closed_object(arguments, {"destination", "location_form_id", "location_origin_plugin", "anywhere"});
            const auto dest = text(arguments, "destination");
            if (line.runtime_variant != "flat" || dest.empty() || dest.size() > 128 || decoded.target ||
                decoded.capability != "action.travel_to")
                throw std::invalid_argument{"invalid travel_to action"};
            if (const auto* any = arguments.find("anywhere")) (void)any->as_bool();
        } else if (arguments.find("destination") || arguments.find("anywhere")) {
            throw std::invalid_argument{"travel_to arguments on another action"};
        }
        // Send To Settlement: flat only, one owned settlement's location and no target (prepare_npc_action checks the ref).
        if (decoded.name == "send_to_settlement" && (line.runtime_variant != "flat" || line.protocol_version != 2 ||
                !line.context_sequence || decoded.target || decoded.capability != "action.send_to_settlement"))
            throw std::invalid_argument{"invalid send_to_settlement action"};
        if (decoded.name == "end_order") {
            if (!arguments.as_object().empty() || decoded.target || decoded.capability != "action.end_order")
                throw std::invalid_argument{"invalid end_order action"};
        }
        // Enter and Exit Power Armor are bound v2 orders with no target and no arguments; the game picks the frame.
        if (decoded.name == "enter_power_armor" || decoded.name == "exit_power_armor") {
            if (line.protocol_version != 2 || (line.runtime_variant != "flat" && line.runtime_variant != "vr") ||
                !arguments.as_object().empty() || decoded.target || decoded.capability != "action." + decoded.name ||
                decoded.reply_line_id.empty())
                throw std::invalid_argument{"invalid power armor order"};
        }
        if (const auto* worn = arguments.find("worn")) {
            if (line.protocol_version != 2 || (line.runtime_variant != "flat" && line.runtime_variant != "vr") ||
                !line.context_sequence || decoded.name != "unequip_item" || decoded.capability != "action.unequip_item" ||
                decoded.target || arguments.as_object().size() != 1 || !worn->is_array() ||
                worn->as_array().size() < 2 || worn->as_array().size() > 10)
                throw std::invalid_argument{"invalid worn gear selection"};
        }
        // Interact Recipe alone carries a recipe; prepare_npc_action checks its closed steps.
        if (decoded.name != "interact_recipe" && (arguments.find("recipe") || arguments.find("revision") || arguments.find("steps")))
            throw std::invalid_argument{"recipe arguments on another action"};
        // Set Pace alone carries a pace; the order adapter checks the closed word.
        if (arguments.find("pace") && decoded.name != "set_pace") throw std::invalid_argument{"pace argument on another action"};
        // A plugin action (action.plugin) names only the registered id and its one text argument; no other action may.
        const bool plugin = decoded.name == "plugin_action";
        if (plugin != (arguments.find("plugin_action") != nullptr) || (!plugin && arguments.find("argument")))
            throw std::invalid_argument{"plugin action arguments on another action"};
        if (plugin) {
            closed_object(arguments, {"plugin_action", "argument"});
            if (line.protocol_version != 2 || decoded.capability != "action.plugin" || decoded.target ||
                decoded.deadline_ms != 30000 || !decoded.reply_line_id.empty() || !arguments.find("plugin_action")->is_string() ||
                (arguments.find("argument") && !arguments.find("argument")->is_string()))
                throw std::invalid_argument{"invalid plugin action"};
        }
        line.payload=std::move(decoded);
    }
    else if(type=="social_task") {
        if (line.protocol_version!=2 || line.runtime_variant!="flat") throw std::invalid_argument{"social tasks require v2 flat responses"};
        closed_object(payload,{"task"});
        line.payload=SocialTaskOffer{runtime::decode_social_task(required(payload,"task"))};
    }
    else if(type=="narrator_reply" || type=="narrator_state") {
        if (line.protocol_version != 2 || line.context_sequence == 0)
            throw std::invalid_argument{"private narrator lines require a bound v2 response"};
        if (type == "narrator_state") line.payload = narrator_state(payload);
        else {
            closed_object(payload, {"narrator", "parent_state_id", "text", "speech"});
            NarratorReply reply{narrator_ref(required(payload, "narrator")), narrator_record_id(payload, "parent_state_id"),
                bounded_text(payload, "text", 1000), speech(required(payload, "speech"))};
            if (line.line_id != line.request_id + ":narrator" || reply.speech.utterance_id != line.line_id)
                throw std::invalid_argument{"narrator reply is not owned by its request"};
            line.payload = std::move(reply);
        }
    }
    else if(type=="status") {
        if (line.protocol_version == 2) closed_object(payload, {"code", "detail", "rechat_scene", "combat_targets", "ambient_npc", "combat_contacts", "enemy_awareness", "social_tasks", "native_turn", "actor_stats", "actor_condition", "survival_needs", "companion_combat_comments", "location_ancestry", "private_narrator", "observed_dialogue", "dialogue_topic", "trade_confirmation", "reading_events", "control_audience", "player_mood", "chat_modes", "ai_quests", "delivery_receipts", "conversation", "narrator_object", "location_catalog", "location_sync", "notify_wake", "rpc_game", "runtime_actors", "player_confirm", "world_events", "detail_events", "detail_events_v2", "detail_events_v3", "vr_quest_stage", "vr_journal", "vr_journal_v2", "vr_wait", "activation_events", "perk_events", "player_standing", "merchant_stock", "power_armor_detail", "player_stats", "action_before_reply", "illness_events", "magazine_events", "speech_events", "discovery_events", "radstorm_events", "pickup_min_caps", "event_comments", "party_reactions", "overheard_reactions", "readable_notes", "npc_hypnosis", "object_npcs", "place_names", "place_editor", "place_state", "speech_gesture", "message_outbox", "paired_menu_routes", "menu_portraits", "menu_known_profiles", "menu_known_cards", "plugin_actions", "npc_schedules", "authored_quest_notices", "spectator", "filler_media", "name_targeting", "text_origin", "chat_suggestions", "nearby_equipment", "item_effects", "settlements", "retarget", "actor_resurrections", "capabilities_max", "place_vision", "place_vision_known", "npc_vision", "npc_vision_known", "npc_view", "isolated_render", "manual_group", "worn_gear", "observed_deaths", "vr_player_events", "vr_reading_text", "vr_detail_events", "vr_quest_reactions", "rechat_timing_enabled", "agents_deactivate", "deactivated_actors", "conversation_tuning", "speech_timing", "open_mic", "silent_lines", "music_performance", "speak_player_lines", "physical_diaries"});
        else closed_object(payload, {"code", "detail"});
        line.payload=Status{text(payload,"code"), payload.find("detail")?text(payload,"detail"):"",
            payload.find("rechat_scene") ? boolean(payload, "rechat_scene") : false,
            payload.find("combat_targets") ? boolean(payload, "combat_targets") : false,
            payload.find("ambient_npc") ? boolean(payload, "ambient_npc") : false,
            payload.find("combat_contacts") ? boolean(payload, "combat_contacts") : false,
            payload.find("enemy_awareness") ? boolean(payload, "enemy_awareness") : false,
            payload.find("social_tasks") ? boolean(payload, "social_tasks") : false,
            payload.find("native_turn") ? boolean(payload, "native_turn") : false,
            payload.find("actor_stats") ? boolean(payload, "actor_stats") : false,
            payload.find("companion_combat_comments") ? boolean(payload, "companion_combat_comments") : false,
            payload.find("location_ancestry") ? boolean(payload, "location_ancestry") : false,
            payload.find("private_narrator") ? boolean(payload, "private_narrator") : false,
            payload.find("observed_dialogue") ? boolean(payload, "observed_dialogue") : false};
        if (payload.find("filler_media")) {
            auto& status = std::get<Status>(line.payload);
            if (!status.native_turn || !status.code.starts_with("init_") || !status.code.ends_with("_accepted") ||
                !boolean(payload, "filler_media")) throw std::invalid_argument{"invalid filler acknowledgement"};
            status.filler_media = true;
        }
        if (payload.find("music_performance")) {
            auto& status = std::get<Status>(line.payload);
            if (!status.code.starts_with("init_") || !status.code.ends_with("_accepted") ||
                !boolean(payload, "music_performance"))
                throw std::invalid_argument{"invalid music_performance acknowledgement"};
            status.music_performance = true;
        }
        if (payload.find("speak_player_lines")) {
            std::get<Status>(line.payload).speak_player_lines = boolean(payload, "speak_player_lines");
        }
        if (payload.find("physical_diaries")) {
            std::get<Status>(line.payload).physical_diaries = boolean(payload, "physical_diaries");
        }
        if (payload.find("player_mood")) {
            auto& status = std::get<Status>(line.payload);
            constexpr std::string_view accepted[]{
                "init_accepted", "init_gift_menu_inventory_accepted", "init_player_item_inventory_accepted",
                "init_player_caps_inventory_accepted", "init_caps_inventory_accepted", "init_transfer_inventory_accepted",
                "init_consume_inventory_accepted", "init_action_inventory_accepted", "init_vr_exchange_inventory_accepted", "init_inventory_512_accepted",
                "init_actor_events_accepted", "init_player_reactions_accepted", "init_player_events_accepted",
                "init_quest_reactions_accepted", "init_quest_events_tracking_accepted", "init_quest_events_accepted",
                "init_quest_tracking_accepted"};
            if (std::ranges::find(accepted, status.code) == std::end(accepted) || !boolean(payload, "player_mood"))
                throw std::invalid_argument{"invalid player mood acknowledgement"};
            status.player_mood = true;
        }
        if (const auto* audience = payload.find("control_audience")) {
            closed_object(*audience, {"intent", "reset_epoch"});
            const auto intent = text(*audience, "intent");
            const auto epoch = integer(*audience, "reset_epoch");
            if ((intent != "normal" && intent != "everyone") || epoch > 9'007'199'254'740'991ULL)
                throw std::invalid_argument{"invalid control audience"};
            std::get<Status>(line.payload).control_audience = ControlAudience{intent == "everyone", epoch};
        }
        if (const auto* quests = payload.find("ai_quests")) {
            closed_object(*quests, {"stop_all", "stopped"});
            AiQuestsControl parsed;
            if (quests->find("stopped")) {
                parsed.stopped = integer(*quests, "stopped");
                if (*parsed.stopped > 10000) throw std::invalid_argument{"invalid ai_quests"};
            }
            if (std::get<Status>(line.payload).code != "control_state" || !boolean(*quests, "stop_all"))
                throw std::invalid_argument{"invalid ai_quests"};
            std::get<Status>(line.payload).ai_quests = parsed;
        }
        if (const auto* place = payload.find("place_state")) {
            static constexpr std::string_view outcomes[]{"found", "none", "created", "updated", "removed"};
            static constexpr std::string_view types[]{"home", "camp", "settlement", "city", "bar", "shop", "farm", "landmark"};
            closed_object(*place, {"outcome", "here", "count", "limit"});
            PlaceState parsed{text(*place, "outcome"), std::nullopt, integer(*place, "count"), integer(*place, "limit")};
            if (std::get<Status>(line.payload).code != "place_result" || std::ranges::find(outcomes, parsed.outcome) == std::end(outcomes) ||
                parsed.count > 64 || parsed.limit < 1 || parsed.limit > 64)
                throw std::invalid_argument{"invalid place state"};
            if (const auto& here = required(*place, "here"); !here.is_null()) {
                closed_object(here, {"place_id", "name", "tags", "description", "radius"});
                PlaceHere found{integer(here, "place_id"), text(here, "name"), {}, {}, 0.0};
                const auto& tags = required(here, "tags");
                const auto& description = required(here, "description");
                const auto& radius = required(here, "radius");
                if (!found.place_id || found.place_id > 9'007'199'254'740'991ULL || found.name.empty() || found.name.size() > 320 ||
                    !tags.is_array() || tags.as_array().size() > 8 || (!description.is_null() && !description.is_string()) ||
                    !radius.is_number() || radius.as_double() < 256.0 || radius.as_double() > 20000.0)
                    throw std::invalid_argument{"invalid place state"};
                for (const auto& tag : tags.as_array()) {
                    if (!tag.is_string() || std::ranges::find(types, tag.as_string()) == std::end(types) ||
                        std::ranges::contains(found.tags, tag.as_string())) throw std::invalid_argument{"invalid place state"};
                    found.tags.push_back(tag.as_string());
                }
                if (description.is_string()) found.description = description.as_string();
                if (found.description.size() > 4000) throw std::invalid_argument{"invalid place state"};
                found.radius = radius.as_double();
                parsed.here = std::move(found);
            }
            std::get<Status>(line.payload).place_state = std::move(parsed);
        }
        if (const auto* modes = payload.find("chat_modes")) {
            closed_object(*modes, {"selected", "items"});
            ChatModes parsed{text(*modes, "selected"), {}};
            const auto& items = required(*modes, "items");
            if (std::get<Status>(line.payload).code != "control_state" || !items.is_array() || items.as_array().empty() ||
                items.as_array().size() > 8 || (!parsed.selected.empty() && !valid_chat_mode_key(parsed.selected)))
                throw std::invalid_argument{"invalid chat modes"};
            bool standard{};
            for (const auto& item : items.as_array()) {
                closed_object(item, {"key", "name", "icon", "color"});
                ChatModeOption option{text(item, "key"), text(item, "name"), text(item, "icon"), text(item, "color")};
                constexpr std::string_view icons[]{"chat", "bolt", "shield", "star", "heart", "brain", "moon", "sun"};
                const bool color = option.color.empty() || (option.color.size() == 7 && option.color[0] == '#' &&
                    std::ranges::all_of(option.color.substr(1), [](unsigned char c) { return std::isxdigit(c) != 0; }));
                if (!valid_chat_mode_key(option.key) || option.key == "rotate" || option.name.empty() || option.name.size() > 160 ||
                    option.name.find("##") != std::string::npos ||
                    std::ranges::any_of(option.name, [](unsigned char c) { return c < 0x20 || c == 0x7f; }) ||
                    std::ranges::find(icons, option.icon) == std::end(icons) || !color)
                    throw std::invalid_argument{"invalid chat mode"};
                standard = standard || option.key == "standard";
                parsed.items.push_back(std::move(option));
            }
            if (!standard) throw std::invalid_argument{"chat modes without Standard"};
            std::get<Status>(line.payload).chat_modes = std::move(parsed);
        }
        if (payload.find("rechat_timing_enabled"))
            std::get<Status>(line.payload).rechat_timing = boolean(payload, "rechat_timing_enabled");
        if (payload.find("delivery_receipts"))
            std::get<Status>(line.payload).delivery_receipts = boolean(payload, "delivery_receipts");
        if (payload.find("conversation"))
            std::get<Status>(line.payload).conversation = boolean(payload, "conversation");
        if (payload.find("narrator_object"))
            std::get<Status>(line.payload).narrator_object = boolean(payload, "narrator_object");
        if (payload.find("actor_condition"))
            std::get<Status>(line.payload).actor_condition = boolean(payload, "actor_condition");
        if (payload.find("survival_needs"))
            std::get<Status>(line.payload).survival_needs = boolean(payload, "survival_needs");
        if (payload.find("trade_confirmation"))
            std::get<Status>(line.payload).trade_confirmation = boolean(payload, "trade_confirmation");
        if (payload.find("reading_events"))
            std::get<Status>(line.payload).reading_events = boolean(payload, "reading_events");
        if (payload.find("location_catalog"))
            std::get<Status>(line.payload).location_catalog = boolean(payload, "location_catalog");
        if (payload.find("runtime_actors"))
            std::get<Status>(line.payload).runtime_actors = boolean(payload, "runtime_actors");
        if (payload.find("player_confirm"))
            std::get<Status>(line.payload).player_confirm = boolean(payload, "player_confirm");
        if (payload.find("world_events"))
            std::get<Status>(line.payload).world_events = boolean(payload, "world_events");
        if (payload.find("detail_events"))
            std::get<Status>(line.payload).detail_events = boolean(payload, "detail_events");
        if (payload.find("detail_events_v2"))
            std::get<Status>(line.payload).detail_events_v2 = boolean(payload, "detail_events_v2");
        if (payload.find("detail_events_v3"))
            std::get<Status>(line.payload).detail_events_v3 = boolean(payload, "detail_events_v3");
        if (payload.find("vr_wait"))
            std::get<Status>(line.payload).vr_wait = boolean(payload, "vr_wait");
        if (payload.find("vr_journal_v2"))
            std::get<Status>(line.payload).vr_journal_v2 = boolean(payload, "vr_journal_v2");
        if (payload.find("vr_journal"))
            std::get<Status>(line.payload).vr_journal = boolean(payload, "vr_journal");
        if (payload.find("vr_quest_stage"))
            std::get<Status>(line.payload).vr_quest_stage = boolean(payload, "vr_quest_stage");
        if (payload.find("activation_events"))
            std::get<Status>(line.payload).activation_events = boolean(payload, "activation_events");
        if (payload.find("perk_events"))
            std::get<Status>(line.payload).perk_events = boolean(payload, "perk_events");
        if (payload.find("player_standing"))
            std::get<Status>(line.payload).player_standing = boolean(payload, "player_standing");
        if (payload.find("merchant_stock"))
            std::get<Status>(line.payload).merchant_stock = boolean(payload, "merchant_stock");
        if (payload.find("power_armor_detail"))
            std::get<Status>(line.payload).power_armor_detail = boolean(payload, "power_armor_detail");
        if (payload.find("player_stats"))
            std::get<Status>(line.payload).player_stats = boolean(payload, "player_stats");
        if (payload.find("illness_events"))
            std::get<Status>(line.payload).illness_events = boolean(payload, "illness_events");
        if (payload.find("magazine_events"))
            std::get<Status>(line.payload).magazine_events = boolean(payload, "magazine_events");
        if (payload.find("speech_events"))
            std::get<Status>(line.payload).speech_events = boolean(payload, "speech_events");
        if (payload.find("discovery_events"))
            std::get<Status>(line.payload).discovery_events = boolean(payload, "discovery_events");
        if (payload.find("radstorm_events"))
            std::get<Status>(line.payload).radstorm_events = boolean(payload, "radstorm_events");
        if (payload.find("pickup_min_caps")) {
            // status.schema.json pickup_min_caps: an accepted init only, a whole number in range.
            const auto& code = std::get<Status>(line.payload).code;
            const auto minimum = integer(payload, "pickup_min_caps");
            if (!code.starts_with("init_") || !code.ends_with("_accepted") || minimum > 100000)
                throw std::invalid_argument{"invalid pickup_min_caps"};
            std::get<Status>(line.payload).pickup_min_caps = static_cast<std::uint32_t>(minimum);
        }
        if (payload.find("event_comments"))
            std::get<Status>(line.payload).event_comments = boolean(payload, "event_comments");
        if (payload.find("party_reactions"))
            std::get<Status>(line.payload).party_reactions = boolean(payload, "party_reactions");
        if (payload.find("overheard_reactions"))
            std::get<Status>(line.payload).overheard_reactions = boolean(payload, "overheard_reactions");
        if (payload.find("readable_notes"))
            std::get<Status>(line.payload).readable_notes = boolean(payload, "readable_notes");
        if (payload.find("npc_hypnosis"))
            std::get<Status>(line.payload).npc_hypnosis = boolean(payload, "npc_hypnosis");
        if (payload.find("object_npcs"))
            std::get<Status>(line.payload).object_npcs = boolean(payload, "object_npcs");
        if (payload.find("place_names"))
            std::get<Status>(line.payload).place_names = boolean(payload, "place_names");
        if (payload.find("place_editor"))
            std::get<Status>(line.payload).place_editor = boolean(payload, "place_editor");
        if (payload.find("speech_gesture"))
            std::get<Status>(line.payload).speech_gesture = boolean(payload, "speech_gesture");
        if (payload.find("chat_suggestions"))
            std::get<Status>(line.payload).chat_suggestions = boolean(payload, "chat_suggestions");
        if (payload.find("text_origin"))
            std::get<Status>(line.payload).text_origin = boolean(payload, "text_origin");
        if (payload.find("name_targeting"))
            std::get<Status>(line.payload).name_targeting = boolean(payload, "name_targeting");
        // context.actor_events.resurrected.v1: the server records a dead NPC seen alive again.
        if (payload.find("actor_resurrections"))
            std::get<Status>(line.payload).actor_resurrections = boolean(payload, "actor_resurrections");
        if (payload.find("observed_deaths"))
            std::get<Status>(line.payload).observed_deaths = boolean(payload, "observed_deaths");
        if (payload.find("vr_player_events"))
            std::get<Status>(line.payload).vr_player_events = boolean(payload, "vr_player_events");
        if (payload.find("vr_reading_text"))
            std::get<Status>(line.payload).vr_reading_text = boolean(payload, "vr_reading_text");
        if (payload.find("vr_detail_events"))
            std::get<Status>(line.payload).vr_detail_events = boolean(payload, "vr_detail_events");
        if (payload.find("vr_quest_reactions"))
            std::get<Status>(line.payload).vr_quest_reactions = boolean(payload, "vr_quest_reactions");
        if (payload.find("worn_gear"))
            std::get<Status>(line.payload).worn_gear = boolean(payload, "worn_gear");
        if (payload.find("nearby_equipment"))
            std::get<Status>(line.payload).nearby_equipment = boolean(payload, "nearby_equipment");
        if (payload.find("item_effects")) {
            const auto& code = std::get<Status>(line.payload).code;
            if (!boolean(payload, "item_effects") || !code.starts_with("init_") || !code.ends_with("_accepted"))
                throw std::invalid_argument{"invalid item_effects"};
            std::get<Status>(line.payload).item_effects = true;
        }
        if (payload.find("settlements")) {
            const auto& code = std::get<Status>(line.payload).code;
            if (!boolean(payload, "settlements") || !code.starts_with("init_") || !code.ends_with("_accepted"))
                throw std::invalid_argument{"invalid settlements"};
            std::get<Status>(line.payload).settlements = true;
        }
        if (payload.find("manual_group"))
            std::get<Status>(line.payload).manual_group = boolean(payload, "manual_group");
        if (payload.find("isolated_render")) {
            auto& status = std::get<Status>(line.payload);
            if (line.protocol_version != 2 || !status.code.starts_with("init_") || !status.code.ends_with("_accepted") ||
                !boolean(payload, "isolated_render"))
                throw std::invalid_argument{"invalid isolated_render grant"};
            status.isolated_render = true;
        }
        if (payload.find("place_vision"))
            std::get<Status>(line.payload).place_vision = boolean(payload, "place_vision");
        if (const auto* known = payload.find("place_vision_known")) {
            // status.schema.json place_vision_known: only beside place_vision, at most 512 keys of 2-300 bytes with a '|'.
            if (!std::get<Status>(line.payload).place_vision || !known->is_array() || known->as_array().size() > 512)
                throw std::invalid_argument{"invalid place_vision_known"};
            std::vector<std::string> keys;
            for (const auto& item : known->as_array()) {
                if (!item.is_string() || item.as_string().size() < 2 || item.as_string().size() > 300 ||
                    item.as_string().find('|') == std::string::npos)
                    throw std::invalid_argument{"invalid place_vision_known entry"};
                keys.push_back(item.as_string());
            }
            std::get<Status>(line.payload).place_vision_known = std::move(keys);
        }
        if (payload.find("npc_vision"))
            std::get<Status>(line.payload).npc_vision = boolean(payload, "npc_vision");
        if (const auto* known = payload.find("npc_vision_known")) {
            // status.schema.json npc_vision_known: only beside npc_vision, with the bounds of place_vision_known.
            if (!std::get<Status>(line.payload).npc_vision || !known->is_array() || known->as_array().size() > 512)
                throw std::invalid_argument{"invalid npc_vision_known"};
            std::vector<std::string> keys;
            for (const auto& item : known->as_array()) {
                if (!item.is_string() || item.as_string().size() < 2 || item.as_string().size() > 300 ||
                    item.as_string().find('|') == std::string::npos)
                    throw std::invalid_argument{"invalid npc_vision_known entry"};
                keys.push_back(item.as_string());
            }
            std::get<Status>(line.payload).npc_vision_known = std::move(keys);
        }
        if (payload.find("npc_view"))
            std::get<Status>(line.payload).npc_view = boolean(payload, "npc_view");
        if (const auto* retarget = payload.find("retarget"); retarget || std::get<Status>(line.payload).code == "speech_retarget") {
            if (!retarget || std::get<Status>(line.payload).code != "speech_retarget" || line.runtime_variant != "flat")
                throw std::invalid_argument{"invalid speech retarget"};
            closed_object(*retarget, {"target", "transcript"});
            SpeechRetarget parsed{identity(required(*retarget, "target")), text(*retarget, "transcript")};
            if (parsed.target.display_name.empty() || parsed.transcript.empty() || parsed.transcript.size() > 4096)
                throw std::invalid_argument{"invalid speech retarget"};
            std::get<Status>(line.payload).speech_retarget = std::move(parsed);
        }
        if (payload.find("capabilities_max")) {
            const auto& code = std::get<Status>(line.payload).code;
            if (integer(payload, "capabilities_max") != 256 || !code.starts_with("init_") || !code.ends_with("_accepted"))
                throw std::invalid_argument{"invalid capabilities_max"};
            std::get<Status>(line.payload).capabilities_max = 256;
        }
        if (const auto* tuning = payload.find("conversation_tuning")) {
            // status.schema.json conversation_tuning: an accepted init only, both whole numbers in range.
            const auto& code = std::get<Status>(line.payload).code;
            if (!code.starts_with("init_") || !code.ends_with("_accepted")) throw std::invalid_argument{"invalid conversation_tuning"};
            closed_object(*tuning, {"delay_seconds", "volume_percent"});
            const auto delay = integer(*tuning, "delay_seconds");
            const auto volume = integer(*tuning, "volume_percent");
            if (delay > 900 || volume < 1 || volume > 60) throw std::invalid_argument{"invalid conversation_tuning"};
            std::get<Status>(line.payload).conversation_tuning =
                ConversationTuning{static_cast<std::uint32_t>(delay), static_cast<std::uint32_t>(volume)};
        }
        if (const auto* timing = payload.find("speech_timing")) {
            // status.schema.json speech_timing: an accepted init only, every number in range.
            const auto& code = std::get<Status>(line.payload).code;
            if (!code.starts_with("init_") || !code.ends_with("_accepted")) throw std::invalid_argument{"invalid speech_timing"};
            closed_object(*timing, {"gap_ms", "variation_percent", "overlap_chance", "overlap_ms", "voices", "cancel_on_combat"});
            const auto ranged = [timing](const char* key, std::uint32_t lowest, std::uint32_t highest) {
                const auto value = integer(*timing, key);
                if (value < lowest || value > highest) throw std::invalid_argument{"invalid speech_timing"};
                return static_cast<std::uint32_t>(value);
            };
            SpeechTiming result{ranged("gap_ms", 0, 3000), ranged("variation_percent", 0, 50), ranged("overlap_chance", 0, 100),
                ranged("overlap_ms", 0, 400), ranged("voices", 1, 2), std::nullopt};
            if (timing->find("cancel_on_combat")) result.cancel_on_combat = boolean(*timing, "cancel_on_combat");
            std::get<Status>(line.payload).speech_timing = result;
        }
        if (const auto* mic = payload.find("open_mic")) {
            // status.schema.json open_mic: an accepted init only; a number that is left out keeps the game's own setting.
            const auto& code = std::get<Status>(line.payload).code;
            if (!code.starts_with("init_") || !code.ends_with("_accepted")) throw std::invalid_argument{"invalid open_mic"};
            closed_object(*mic, {"enabled", "ignore_while_npc_speaks", "pause_in_combat", "end_delay_ms", "min_speech_ms", "sensitivity", "per_minute"});
            const auto ranged = [mic](const char* key, std::uint32_t lowest, std::uint32_t highest) {
                const auto value = integer(*mic, key);
                if (value < lowest || value > highest) throw std::invalid_argument{"invalid open_mic"};
                return static_cast<std::uint32_t>(value);
            };
            OpenMicSettings result{std::nullopt, boolean(*mic, "ignore_while_npc_speaks"), boolean(*mic, "pause_in_combat"),
                mic->find("end_delay_ms") ? ranged("end_delay_ms", 300, 3000) : 0U, ranged("min_speech_ms", 0, 2000),
                mic->find("sensitivity") ? ranged("sensitivity", 100, 10000) : 0U, ranged("per_minute", 0, 60)};
            if (mic->find("enabled")) result.enabled = boolean(*mic, "enabled");
            std::get<Status>(line.payload).open_mic = result;
        }
        if (const auto* lines = payload.find("silent_lines")) {
            // status.schema.json silent_lines: an accepted init only.
            const auto& code = std::get<Status>(line.payload).code;
            closed_object(*lines, {"scenes", "wait_ms", "hold_choice"});
            const auto wait = integer(*lines, "wait_ms");
            if (!code.starts_with("init_") || !code.ends_with("_accepted") || wait < 0 || wait > 5000)
                throw std::invalid_argument{"invalid silent_lines"};
            std::get<Status>(line.payload).silent_lines = SilentLines{boolean(*lines, "scenes"), boolean(*lines, "hold_choice"),
                static_cast<std::uint32_t>(wait)};
        }
        if (payload.find("agents_deactivate")) {
            const auto& code = std::get<Status>(line.payload).code;
            if (!boolean(payload, "agents_deactivate") || !code.starts_with("init_") || !code.ends_with("_accepted"))
                throw std::invalid_argument{"invalid agents_deactivate"};
            std::get<Status>(line.payload).agents_deactivate = true;
        }
        if (const auto* deactivated = payload.find("deactivated_actors")) {
            if (std::get<Status>(line.payload).code != "context_accepted" ||
                !deactivated->is_array() || deactivated->as_array().size() > 256)
                throw std::invalid_argument{"invalid deactivated_actors"};
            std::vector<Identity> entries;
            entries.reserve(deactivated->as_array().size());
            std::vector<std::string> seen;
            seen.reserve(deactivated->as_array().size());
            for (const auto& item : deactivated->as_array()) {
                auto parsed = identity(item);
                std::string key = parsed.form_id + "|" + parsed.origin_plugin + "|" + parsed.playthrough_id;
                std::ranges::transform(key, key.begin(), [](unsigned char c) { return static_cast<char>(std::tolower(c)); });
                if (std::ranges::find(seen, key) != seen.end())
                    throw std::invalid_argument{"duplicate deactivated_actors entry"};
                seen.push_back(std::move(key));
                entries.push_back(std::move(parsed));
            }
            std::get<Status>(line.payload).deactivated_actors = std::move(entries);
        }
        if (payload.find("plugin_actions"))
            std::get<Status>(line.payload).plugin_actions = boolean(payload, "plugin_actions");
        if (payload.find("action_before_reply"))
            std::get<Status>(line.payload).action_before_reply = boolean(payload, "action_before_reply");
        if (payload.find("menu_portraits"))
            std::get<Status>(line.payload).menu_portraits = boolean(payload, "menu_portraits");
        if (payload.find("menu_known_profiles"))
            std::get<Status>(line.payload).menu_known_profiles = boolean(payload, "menu_known_profiles");
        if (payload.find("menu_known_cards"))
            std::get<Status>(line.payload).menu_known_cards = boolean(payload, "menu_known_cards");
        if (payload.find("dialogue_topic"))
            std::get<Status>(line.payload).dialogue_topic = boolean(payload, "dialogue_topic");
        if (payload.find("paired_menu_routes"))
            std::get<Status>(line.payload).paired_menu_routes = boolean(payload, "paired_menu_routes");
        if (payload.find("message_outbox"))
            std::get<Status>(line.payload).message_outbox = boolean(payload, "message_outbox");
        if (const auto* sync = payload.find("location_sync")) {
            closed_object(*sync, {"needs_sync", "reason"});
            const auto needs = boolean(*sync, "needs_sync");
            const auto& reason = required(*sync, "reason");
            LocationSync parsed{needs, LocationSyncReason::none};
            if (reason.is_null()) {
                if (needs) throw std::invalid_argument{"location_sync needs a reason"};
            } else {
                const auto& name = reason.as_string();
                if (name == "empty") parsed.reason = LocationSyncReason::empty;
                else if (name == "never_exported") parsed.reason = LocationSyncReason::never_exported;
                else if (name == "load_order_changed") parsed.reason = LocationSyncReason::load_order_changed;
                else throw std::invalid_argument{"invalid location_sync reason"};
                if (!needs) throw std::invalid_argument{"location_sync reason without a needed sync"};
            }
            // Only beside the catalog grant: a verdict about a catalog the server does not store is malformed.
            if (!std::get<Status>(line.payload).location_catalog) throw std::invalid_argument{"location_sync without location_catalog"};
            std::get<Status>(line.payload).location_sync = parsed;
        }
        if (const auto* wake = payload.find("notify_wake")) {
            closed_object(*wake, {"port"});
            const auto port = integer(*wake, "port");
            if (port < 1024 || port > 65535) throw std::invalid_argument{"invalid notify_wake port"};
            std::get<Status>(line.payload).notify_wake_port = static_cast<std::uint16_t>(port);
        }
        if (const auto* rpc = payload.find("rpc_game")) {
            closed_object(*rpc, {"token"});
            const auto& token = required(*rpc, "token").as_string();
            if (!transport::valid_rpc_token(token)) throw std::invalid_argument{"invalid rpc_game token"};
            std::get<Status>(line.payload).rpc_game_token = token;
        }
        if (const auto* spectator = payload.find("spectator")) {
            closed_object(*spectator, {"epoch", "revision", "enabled", "binding"});
            SpectatorGrant grant{spectator_epoch(required(*spectator, "epoch")), spectator_revision(required(*spectator, "revision")),
                                 required(*spectator, "enabled").as_bool(), required(*spectator, "binding").as_string()};
            if (!std::get<Status>(line.payload).code.starts_with("init_") || grant.enabled != (grant.revision % 2 == 1) ||
                !transport::valid_rpc_token(grant.binding))
                throw std::invalid_argument{"invalid spectator grant"};
            std::get<Status>(line.payload).spectator = std::move(grant);
        }
        if (const auto* routines = payload.find("npc_schedules")) {
            // Only a flat context acknowledgement carries the list (status.schema.json $defs/npc_schedule).
            if (line.runtime_variant != "flat" || std::get<Status>(line.payload).code != "context_accepted" ||
                !routines->is_array() || routines->as_array().size() > 32)
                throw std::invalid_argument{"invalid npc_schedules"};
            std::vector<NpcScheduleWire> entries;
            for (const auto& item : routines->as_array()) {
                closed_object(item, {"schedule_id", "revision", "actor", "activity", "start_minute", "end_minute",
                    "location_form_id", "location_origin_plugin", "once_day"});
                NpcScheduleWire entry{text(item, "schedule_id"), integer(item, "revision"), identity(required(item, "actor"))};
                const auto activity = text(item, "activity");
                const auto start = integer(item, "start_minute");
                const auto end = integer(item, "end_minute");
                const auto* form = item.find("location_form_id");
                const auto* plugin = item.find("location_origin_plugin");
                const auto* day = item.find("once_day");
                if (!entry.schedule_id.starts_with("npc-schedule-") || entry.schedule_id.size() > 32 || entry.revision < 1 ||
                    (activity != "sleep" && activity != "work" && activity != "meet") || start > 1439 || end > 1439 || start == end ||
                    (form == nullptr) != (plugin == nullptr) || (activity != "sleep" && form == nullptr) ||
                    (activity == "meet") != (day != nullptr))
                    throw std::invalid_argument{"invalid npc_schedules entry"};
                if (day) {
                    const auto value = integer(item, "once_day");
                    if (value > 100000) throw std::invalid_argument{"invalid npc_schedules entry"};
                    entry.once_day = static_cast<std::uint32_t>(value);
                }
                entry.sleep = activity == "sleep";
                entry.meet = activity == "meet";
                entry.start_minute = static_cast<std::uint16_t>(start);
                entry.end_minute = static_cast<std::uint16_t>(end);
                if (form) {
                    entry.location_form_id = text(item, "location_form_id");
                    entry.location_origin_plugin = text(item, "location_origin_plugin");
                }
                entries.push_back(std::move(entry));
            }
            std::get<Status>(line.payload).npc_schedules = std::move(entries);
        }
        if (const auto* notices = payload.find("authored_quest_notices")) {
            // Only a flat context acknowledgement carries them (status.schema.json $defs/authored_quest_notice).
            if (line.runtime_variant != "flat" || std::get<Status>(line.payload).code != "context_accepted" ||
                !notices->is_array() || notices->as_array().empty() || notices->as_array().size() > 4)
                throw std::invalid_argument{"invalid authored_quest_notices"};
            std::vector<AuthoredQuestNotice> entries;
            for (const auto& item : notices->as_array()) {
                closed_object(item, {"id", "text"});
                AuthoredQuestNotice entry{text(item, "id"), text(item, "text")};
                if (entry.id.empty() || entry.id.size() > 128 || entry.text.size() > 120 || !entry.text.starts_with("AI quest ") ||
                    std::ranges::any_of(entry.text, [](unsigned char c) { return c < 0x20 || c == 0x7f; }))
                    throw std::invalid_argument{"invalid authored_quest_notices entry"};
                entries.push_back(std::move(entry));
            }
            std::get<Status>(line.payload).authored_quest_notices = std::move(entries);
        }
    }
    else if(type=="response_end") {
        closed_object(payload, {"status"});
        const auto status = text(payload,"status");
        if (status != "complete" && status != "cancelled" && status != "error")
            throw std::invalid_argument{"invalid response terminal status"};
        line.payload=End{status};
    }
    else throw std::invalid_argument{"unknown response line type"};
    return line;
}

inline VisualResponse decode_visual_response(std::string_view wire) {
    const auto root = json::parse(wire);
    closed_object(root, {"schema", "request_id", "turn_id", "generation", "capture_id", "ok",
                         "status", "record_id", "description", "provider", "model", "portrait_media",
                         "actor", "code", "error", "retryable", "replayed"});
    if (text(root, "schema") != "synth.visual_context.response.v1")
        throw std::invalid_argument{"invalid visual response schema"};
    const auto& ok_value = required(root, "ok");
    if (!ok_value.is_bool()) throw std::invalid_argument{"visual response ok is not boolean"};
    VisualResponse result{text(root, "request_id"), text(root, "turn_id"), text(root, "capture_id"),
                          text(root, "status"), {}, integer(root, "generation"), ok_value.as_bool()};
    if ((result.ok && result.status != "success") || (!result.ok && result.status != "error"))
        throw std::invalid_argument{"visual response status does not match ok"};
    if (const auto* record_id = root.find("record_id")) {
        if (integer(root, "record_id") == 0)
            throw std::invalid_argument{"visual record ID is invalid"};
        (void)record_id;
    }
    for (const auto key : {"provider", "model", "code"}) {
        if (root.find(key)) (void)text(root, key);
    }
    if (root.find("code")) result.code = text(root, "code");
    for (const auto key : {"retryable", "replayed"}) {
        if (const auto* value = root.find(key); value && !value->is_bool())
            throw std::invalid_argument{"visual response flag is not boolean"};
    }
    if (const auto* error = root.find("error")) {
        if (!error->is_string()) throw std::invalid_argument{"visual error is not text"};
        result.detail = error->as_string();
    } else if (const auto* description = root.find("description")) {
        if (!description->is_string()) throw std::invalid_argument{"visual description is not text"};
        result.detail = description->as_string();
    }
    if (const auto* portrait = root.find("portrait_media")) result.portrait_media = media(*portrait);
    if (const auto* actor = root.find("actor")) (void)identity(*actor);
    return result;
}

struct ActionInventoryObservation {
    Identity actor;
    std::vector<InventoryItem> items;
    std::string observation{"unavailable"};
};
struct ActionTransferObservation {
    ActionInventoryObservation donor, recipient;
};
// Terminal outcome of one action as the game reports it (action-receipt.schema.json): closed outcome and reason codes.
struct ActionReceipt {
    std::string outcome, reason;
    [[nodiscard]] bool operator==(const ActionReceipt&) const = default;
};
// True when `reason` is allowed beside `outcome`; an empty reason is "no reason".
[[nodiscard]] inline bool valid_action_receipt(const ActionReceipt& receipt) noexcept {
    const auto among = [&](std::initializer_list<std::string_view> reasons) {
        return receipt.reason.empty() || std::ranges::find(reasons, std::string_view{receipt.reason}) != reasons.end();
    };
    if (receipt.outcome == "applied") return among({"command_run"});
    if (receipt.outcome == "cancelled")
        return among({"player_cancel", "new_line", "push_to_talk", "interrupted", "expired", "replaced"});
    if (receipt.outcome == "refused")
        return among({"binding_mismatch", "superseded", "command_refused", "confirm_unavailable", "cooldown"});
    if (receipt.outcome == "expired") return among({"expired"});
    if (receipt.outcome == "failed" || receipt.outcome == "unknown") return receipt.reason.empty();
    return false;
}
struct ActionResultEvent {
    std::string session_id, request_id, turn_id, runtime_variant, client_version, runtime_version;
    std::uint64_t generation{};
    std::vector<std::string> capabilities;
    std::string action_id, idempotency_key, status, detail;
    std::uint64_t protocol_version{1};
    std::uint64_t context_sequence{};
    std::optional<ActionInventoryObservation> inventory;
    std::optional<ActionTransferObservation> transfer;
    // Optional on synth.action.result.v2 and synth.action.transfer-result.v2; required on a confirm result.
    std::optional<ActionReceipt> receipt;
    // synth.action.confirm-result.v2: the answer to a player-confirmed action (action.player_confirm).
    bool confirm{};
};
inline json::Value::Object object(std::initializer_list<std::pair<std::string,json::Value>> items){ return {items}; }
inline json::Value identity_value(const Identity& value) {
    auto result = object({{"form_id", value.form_id}, {"origin_plugin", value.origin_plugin},
                          {"playthrough_id", value.playthrough_id}});
    if (!value.display_name.empty()) result.emplace_back("display_name", value.display_name);
    return json::Value{std::move(result)};
}
// A context target or audience member (actor-ref.schema.json): typed as a runtime actor only when the session listed
// identity.runtime_actors and the 0xFF actor has a SYNTH id; every other reference keeps the untyped v1 identity.
inline json::Value context_identity_value(const Identity& value, bool typed) {
    auto result = identity_value(value);
    if (!typed || value.runtime_actor_id.empty() || !value.form_id.starts_with("0xFF")) return result;
    if (!core::parse_runtime_actor_id(value.runtime_actor_id)) throw std::invalid_argument{"invalid runtime actor id"};
    auto object_value = result.as_object();
    object_value.emplace_back("reference_kind", "runtime_actor");
    object_value.emplace_back("runtime_actor_id", value.runtime_actor_id);
    return json::Value{std::move(object_value)};
}
inline json::Value media_value(const Media& value) {
    return json::Value{object({{"schema", "synth.media.v1"}, {"media_id", value.media_id},
                               {"content_type", value.content_type}, {"sha256", value.sha256},
                               {"size", value.size}})};
}
// Keep observation quality and truncation truthful within the action-result text budget.
inline std::pair<std::string, std::string> inventory_action_result(
    const Identity& actor, json::Value::Array items, std::string_view observation) {
    if (observation != "complete" && observation != "partial") {
        return {"unavailable", "inventory was not observed in the captured frame; contents are unknown"};
    }
    bool truncated = observation == "partial";
    if (items.size() > 32) { items.resize(32); truncated = true; }
    for (;;) {
        auto detail = json::write(json::Value{object({
            {"schema", "synth.action.check_inventory.result.v1"},
            {"actor", identity_value(actor)}, {"items", items},
            {"inventory_observation", truncated ? "partial" : "complete"},
            {"truncated", truncated},
        })});
        if (detail.size() <= 1024) return {"succeeded", std::move(detail)};
        if (items.empty()) return {"unavailable", "inventory result identity exceeds response limit"};
        items.pop_back();
        truncated = true;
    }
}
// Negotiated context.actor_condition. An unobserved read carries only its observation; the lists are bounded.
inline json::Value actor_condition_value(const core::ActorCondition& value) {
    if (!value.valid()) throw std::invalid_argument{"invalid actor condition"};
    if (!value.observed) return json::Value{object({{"observation","unavailable"}})};
    const auto entries=[](const std::vector<core::ActorConditionEntry>& source,bool with_kind) {
        json::Value::Array out;
        for (const auto& entry:source) {
            char form[11];
            std::snprintf(form,sizeof(form),"0x%08X",entry.form_id);
            auto fields=object({{"form_id",std::string{form}},{"origin_plugin",entry.origin_plugin},{"name",entry.name}});
            if (with_kind) fields.emplace_back("kind",entry.chem ? "chem" : "effect");
            out.push_back(json::Value{std::move(fields)});
        }
        return out;
    };
    constexpr std::array limbs{"head","torso","left_arm","right_arm","left_leg","right_leg"};
    json::Value::Array crippled;
    for (const auto limb:value.crippled_limbs) crippled.push_back(json::Value{std::string{limbs[static_cast<std::size_t>(limb)]}});
    auto fields=object({{"observation","observed"},
        {"radiation_percent",value.radiation_percent ? json::Value{*value.radiation_percent} : json::Value{}},
        {"addictions",json::Value{entries(value.addictions,false)}},
        {"effects",json::Value{entries(value.effects,true)}},
        {"crippled_limbs",json::Value{std::move(crippled)}},
        {"truncated",value.truncated}});
    // The player's Survival needs (context.actor_condition.survival.v1): inactive carries only `active`.
    if (value.survival) {
        const auto tier=[](const std::optional<std::uint8_t>& stage) {
            return stage ? json::Value{static_cast<int>(*stage)} : json::Value{};
        };
        auto survival=value.survival->active
            ? object({{"active",true},{"hunger",tier(value.survival->hunger)},{"thirst",tier(value.survival->thirst)},
                {"sleep",tier(value.survival->sleep)}})
            : object({{"active",false}});
        fields.emplace_back("survival",json::Value{std::move(survival)});
    }
    return json::Value{std::move(fields)};
}
inline json::Value combat_target_value(const CombatTargetState& value, const ActorState& owner) {
    const auto parse_form = [](const std::string& form) {
        std::uint32_t id{};
        if (form.size() != 10 || !form.starts_with("0x")) throw std::invalid_argument{"invalid combat actor form"};
        const auto parsed = std::from_chars(form.data() + 2, form.data() + form.size(), id, 16);
        if (parsed.ec != std::errc{} || parsed.ptr != form.data() + form.size() || id == 0)
            throw std::invalid_argument{"invalid combat actor form"};
        return id;
    };
    core::CombatTargetSnapshot checked{value.observation, std::nullopt};
    if (value.actor) checked.actor = core::CombatantIdentity{parse_form(value.actor->form_id), value.actor->origin_plugin,
        value.actor->playthrough_id, value.actor->display_name, value.race};
    if ((!value.actor && !value.race.empty()) || !checked.valid_for(parse_form(owner.actor.form_id),
        owner.actor.origin_plugin, owner.actor.playthrough_id, owner.alive, owner.disabled, owner.in_combat))
        throw std::invalid_argument{"invalid combat target observation"};
    return json::Value{object({{"observation", value.observation},
        {"actor", value.actor ? identity_value(*value.actor) : json::Value{}}, {"race", value.race}})};
}
inline json::Value actor_state_value(const ActorState& value) {
    json::Value::Array inventory;
    inventory.reserve(value.inventory.size());
    for (const auto& item : value.inventory) {
        auto row = object({
            {"form_id", item.form_id}, {"origin_plugin", item.origin_plugin},
            {"display_name", item.display_name}, {"count", item.count},
            {"value", item.value}, {"weight", item.weight},
            {"form_type", item.form_type}, {"equipped", item.equipped},
        });
        if (!item.mod_form_ids.empty()) {
            json::Value::Array mods;
            mods.reserve(item.mod_form_ids.size());
            for (const auto& mod : item.mod_form_ids) mods.emplace_back(mod);
            row.emplace_back("mod_form_ids", json::Value{std::move(mods)});
        }
        inventory.emplace_back(json::Value{std::move(row)});
    }
    json::Value::Array factions;
    factions.reserve(value.factions.size());
    for (const auto& faction : value.factions) {
        factions.emplace_back(json::Value{object({
            {"form_id", faction.form_id}, {"origin_plugin", faction.origin_plugin},
            {"display_name", faction.display_name}, {"editor_id", faction.editor_id},
            {"rank", faction.rank},
        })});
    }
    auto result = object({
        {"actor", identity_value(value.actor)},
        {"base_form_id", value.base_form_id}, {"base_origin_plugin", value.base_origin_plugin},
        {"position", json::Value{object({{"x", value.x}, {"y", value.y}, {"z", value.z}})}},
        {"distance", value.distance}, {"alive", value.alive}, {"disabled", value.disabled},
        {"in_combat", value.in_combat}, {"hostile_to_player", value.hostile_to_player},
        {"sneaking", value.sneaking}, {"level", value.level},
        {"race", value.race}, {"sex", value.sex}, {"voice_type", value.voice_type},
        {"teammate", value.teammate}, {"health_percent", value.health_percent},
        {"action_points_percent", value.action_points_percent},
        {"health_percent_available", value.health_percent_available},
        {"action_points_percent_available", value.action_points_percent_available},
        {"inventory", std::move(inventory)},
        {"inventory_observation", value.inventory_observation},
        {"line_of_sight", value.line_of_sight},
        {"factions", std::move(factions)},
        {"faction_observation", value.faction_observation},
        {"faction_completeness", value.faction_completeness.empty()
            ? (value.faction_observation == "unavailable" ? "unavailable" : "partial")
            : value.faction_completeness},
        {"life_state", value.life_state}, {"posture", value.posture},
        {"weapon_drawn", value.weapon_drawn}, {"movement_speed", value.movement_speed},
        {"sprinting", value.sprinting}, {"talking_to_player", value.talking_to_player},
        {"in_power_armor", value.in_power_armor},
        {"current_package", json::Value{object({
            {"available", value.current_package.available},
            {"form_id", value.current_package.form_id},
            {"origin_plugin", value.current_package.origin_plugin},
            {"display_name", value.current_package.display_name},
            {"editor_id", value.current_package.editor_id},
        })}},
    });
    if (value.actor_stats) {
        if (std::ranges::none_of(*value.actor_stats,[](const auto& pair){return pair.has_value();})) {
            result.emplace_back("actor_stats",object({{"observation","unavailable"}}));
        } else {
        constexpr std::array names{"strength","perception","endurance","charisma","intelligence","agility","luck"};
        json::Value::Object special;
        for (std::size_t index=0;index<names.size();++index) {
            const auto& pair=(*value.actor_stats)[index];
            if (pair && !pair->valid()) throw std::invalid_argument{"invalid actor stats"};
            special.emplace_back(names[index],pair ? json::Value{object({{"base",pair->base},{"current",pair->current}})} : json::Value{});
        }
        result.emplace_back("actor_stats",object({{"observation","base_current"},{"special",std::move(special)}}));
        }
    }
    if (value.actor_condition) result.emplace_back("actor_condition", actor_condition_value(*value.actor_condition));
    if (value.combat_target) result.emplace_back("combat_target", combat_target_value(*value.combat_target, value));
    if (value.combat_contacts) {
        if (!value.alive || value.disabled || value.actor.form_id=="0x00000014")
            throw std::invalid_argument{"visual combat contacts require a live NPC observer"};
        const auto numeric_form=[](const std::string& form) {
            std::uint32_t id{};
            if (form.size()!=10 || !form.starts_with("0x")) throw std::invalid_argument{"invalid combat contact form"};
            const auto parsed=std::from_chars(form.data()+2,form.data()+form.size(),id,16);
            if (parsed.ec!=std::errc{} || parsed.ptr!=form.data()+form.size() || !id)
                throw std::invalid_argument{"invalid combat contact form"};
            return id;
        };
        std::vector<core::CombatContactSnapshot> checked;
        json::Value::Array contacts;
        for (const auto& contact:*value.combat_contacts) {
            checked.push_back({{numeric_form(contact.actor.form_id),contact.actor.origin_plugin,contact.actor.playthrough_id,
                contact.actor.display_name,contact.race},
                {numeric_form(contact.target.form_id),contact.target.origin_plugin,contact.target.playthrough_id,contact.target.display_name,{}},
                contact.distance,contact.hostile,contact.in_combat,contact.line_of_sight=="visible"});
            contacts.emplace_back(object({{"actor",identity_value(contact.actor)},{"target",identity_value(contact.target)},
                {"race",contact.race},{"distance",contact.distance},{"hostile",contact.hostile},
                {"in_combat",contact.in_combat},{"line_of_sight",contact.line_of_sight}}));
        }
        if (numeric_form(value.actor.form_id)==0x14 || !core::valid_combat_contacts(checked,numeric_form(value.actor.form_id),value.actor.origin_plugin,
            value.actor.playthrough_id,value.alive,value.disabled)) throw std::invalid_argument{"invalid visual combat contacts"};
        result.emplace_back("combat_contacts",std::move(contacts));
    }
    if (value.conversation_held) {
        if (*value.conversation_held && (value.life_state!="restrained" || !value.alive || value.disabled || value.actor.form_id=="0x00000014"))
            throw std::invalid_argument{"conversation hold requires its live restrained NPC"};
        result.emplace_back("conversation_held",*value.conversation_held);
    }
    if (value.wait_held) {
        if (*value.wait_held && ((value.life_state!="alive"&&value.life_state!="restrained") || !value.alive || value.disabled || value.actor.form_id=="0x00000014"))
            throw std::invalid_argument{"explicit wait requires its live owned NPC"};
        result.emplace_back("wait_held",*value.wait_held);
    }
    if (value.enemy_awareness) {
        const auto numeric_form=[](const std::string& form) {
            std::uint32_t id{};
            if (form.size()!=10 || !form.starts_with("0x")) throw std::invalid_argument{"invalid enemy awareness form"};
            const auto parsed=std::from_chars(form.data()+2,form.data()+form.size(),id,16);
            if (parsed.ec!=std::errc{} || parsed.ptr!=form.data()+form.size() || !id) throw std::invalid_argument{"invalid enemy awareness form"};
            return id;
        };
        const auto copied=[&](const Identity& actor,const std::string& race) {
            return core::CombatantIdentity{numeric_form(actor.form_id),actor.origin_plugin,actor.playthrough_id,actor.display_name,race};
        };
        core::EnemyAwarenessSnapshot checked;checked.available=true;
        json::Value::Array current,recent;
        for (const auto& item:value.enemy_awareness->current) {
            checked.current.push_back({copied(item.actor,item.race),item.distance,item.hostile,item.in_combat,item.line_of_sight=="visible"});
            current.emplace_back(object({{"actor",identity_value(item.actor)},{"race",item.race},{"distance",item.distance},
                {"hostile",item.hostile},{"in_combat",item.in_combat},{"line_of_sight",item.line_of_sight}}));
        }
        for (const auto& item:value.enemy_awareness->recent) {
            checked.recent.push_back({copied(item.actor,item.race),item.observation,item.age_ms});
            recent.emplace_back(object({{"actor",identity_value(item.actor)},{"race",item.race},{"observation",item.observation},{"age_ms",item.age_ms}}));
        }
        if (!core::valid_enemy_awareness(checked,numeric_form(value.actor.form_id),value.actor.playthrough_id,value.alive,value.disabled))
            throw std::invalid_argument{"invalid enemy awareness"};
        result.emplace_back("enemy_awareness",object({{"current",std::move(current)},{"recent",std::move(recent)}}));
    }
    return json::Value{std::move(result)};
}
inline json::Value world_state_value(const WorldState& value, bool include_scene = false, bool include_location = false,
                                     bool include_ancestry = false, bool include_radstorm = false) {
    auto result = object({
        {"location", value.location}, {"cell", value.cell},
        {"worldspace", value.worldspace}, {"weather", value.weather},
        {"interior", value.interior}, {"game_time_ticks", value.game_time_ticks},
    });
    if (include_scene && value.scene) {
        const auto& scene = *value.scene;
        if (!scene.valid(value.interior)) throw std::invalid_argument{"invalid physical scene identity"};
        const auto reference = [](std::uint32_t id, const std::string& plugin) {
            char form[11]{};
            std::snprintf(form, sizeof(form), "0x%08X", id);
            return json::Value{object({{"form_id", std::string{form}}, {"origin_plugin", plugin}})};
        };
        result.emplace_back("scene", json::Value{object({
            {"cell", reference(scene.cell_form_id, scene.cell_origin_plugin)},
            {"worldspace", value.interior ? json::Value{nullptr}
                : reference(scene.worldspace_form_id, scene.worldspace_origin_plugin)}})});
    }
    if (include_location && value.location_ref) {
        if (!value.location_ref->valid()) throw std::invalid_argument{"invalid canonical location identity"};
        char form[11]{};
        std::snprintf(form, sizeof(form), "0x%08X", value.location_ref->form_id);
        result.emplace_back("location_ref", json::Value{object({{"form_id", std::string{form}},
            {"origin_plugin", value.location_ref->origin_plugin}})});
        // Plugin-local ancestry is sent only beside the runtime identity of its first entry.
        if (include_ancestry && value.location_ancestry) {
            const auto& ancestry = *value.location_ancestry;
            if (!ancestry.valid_for(*value.location_ref)) throw std::invalid_argument{"invalid location ancestry"};
            json::Value::Array chain;
            for (const auto& entry : ancestry.chain) {
                char local[9]{};
                std::snprintf(local, sizeof(local), "0x%06X", entry.local_form_id);
                chain.emplace_back(object({{"origin_plugin", entry.origin_plugin},
                    {"local_form_id", std::string{local}}, {"display_name", entry.display_name}}));
            }
            const char* end = "root";
            if (ancestry.end == core::LocationAncestryEnd::unresolved) end = "unresolved";
            if (ancestry.end == core::LocationAncestryEnd::cycle) end = "cycle";
            if (ancestry.end == core::LocationAncestryEnd::depth_limit) end = "depth_limit";
            result.emplace_back("location_ancestry", json::Value{object({{"end", std::string{end}},
                {"chain", std::move(chain)}})});
        }
    }
    // Present only while a radstorm is under way outdoors; an older server's closed world object never sees it.
    if (include_radstorm && value.radstorm && !value.interior) result.emplace_back("radstorm", json::Value{true});
    return json::Value{std::move(result)};
}
inline json::Value quest_state_value(const QuestState& value, bool include_tracking = false) {
    json::Value::Array objectives;
    for (const auto& objective : value.objectives) objectives.emplace_back(objective);
    auto result = object({
        {"form_id", value.form_id}, {"origin_plugin", value.origin_plugin},
        {"display_name", value.display_name}, {"editor_id", value.editor_id},
        {"current_stage", value.current_stage},
        {"active_objectives", value.active_objectives},
        {"objectives", std::move(objectives)},
        {"objectives_observation", value.objectives_observation},
    });
    if (value.vr_journal) {
        json::Value::Array rows;
        for (const auto& [index, state] : value.vr_journal->rows)
            rows.emplace_back(object({{"index", static_cast<std::uint64_t>(index)}, {"state", state}}));
        result.emplace_back("vr_journal", object({{"active", value.vr_journal->active}, {"rows", std::move(rows)}}));
    }
    if (include_tracking && value.tracked) result.emplace_back("tracked", *value.tracked);
    return json::Value{std::move(result)};
}
// A fresh partial list can be useful, but cached or unobserved quests cannot satisfy a fresh read.
inline std::pair<std::string, std::string> quest_action_result(
    json::Value::Array quests, std::string_view observation) {
    if (observation != "complete" && observation != "partial")
        return {"unavailable", "active quests were not freshly observed; current quest state is unknown"};
    bool truncated = observation == "partial";
    if (quests.size() > 16) { quests.resize(16); truncated = true; }
    for (;;) {
        auto detail = json::write(json::Value{object({
            {"schema", "synth.action.read_quests.result.v1"}, {"quests", quests},
            {"active_quests_observation", truncated ? "partial" : "complete"}, {"truncated", truncated},
        })});
        if (detail.size() <= 1024) return {"succeeded", std::move(detail)};
        quests.pop_back();
        truncated = true;
    }
}
// Serialization limits can reduce completeness, never upgrade freshness or unavailable evidence.
inline std::string retained_collection_observation(std::string_view quality, std::size_t observed, std::size_t retained) {
    return quality == "complete" && retained < observed ? "partial" : std::string{quality};
}
inline json::Value nearby_item_value(const NearbyItemState& value) {
    return json::Value{object({
        {"reference_id", value.reference_id}, {"base_form_id", value.base_form_id},
        {"cell_form_id", value.cell_form_id},
        {"reference_origin_plugin", value.reference_origin_plugin
                                            ? json::Value{*value.reference_origin_plugin}
                                            : json::Value{""}},
        {"base_origin_plugin", value.base_origin_plugin},
        {"cell_origin_plugin", value.cell_origin_plugin},
        {"display_name", value.display_name},
        {"position", json::Value{object({{"x", value.x}, {"y", value.y}, {"z", value.z}})}},
        {"distance", value.distance}, {"count", value.count}, {"value", value.value},
        {"weight", value.weight}, {"form_type", value.form_type},
        {"stealing", value.stealing}, {"looking_at", value.looking_at}, {"held", value.held},
    })};
}
inline json::Value point_of_interest_value(const PointOfInterestState& value) {
    return json::Value{object({
        {"reference_id", value.reference_id}, {"base_form_id", value.base_form_id},
        {"cell_form_id", value.cell_form_id},
        {"reference_origin_plugin", value.reference_origin_plugin
                                            ? json::Value{*value.reference_origin_plugin}
                                            : json::Value{""}},
        {"base_origin_plugin", value.base_origin_plugin},
        {"cell_origin_plugin", value.cell_origin_plugin},
        {"display_name", value.display_name}, {"kind", value.kind},
        {"position", json::Value{object({{"x", value.x}, {"y", value.y}, {"z", value.z}})}},
        {"distance", value.distance}, {"locked", value.locked},
        {"looking_at", value.looking_at},
    })};
}
inline json::Value loaded_plugin_value(const LoadedPlugin& value) {
    return json::Value{object({
        {"plugin_name", value.plugin_name}, {"is_light", value.is_light},
        {"compile_index", static_cast<std::uint64_t>(value.compile_index)},
        {"small_file_compile_index", static_cast<std::uint64_t>(value.small_file_compile_index)},
        {"partial_index", static_cast<std::uint64_t>(value.partial_index)},
        {"formid_prefix", value.form_id_prefix},
    })};
}
struct EventContext {
    std::string session_id, request_id, turn_id, runtime_variant, client_version, runtime_version;
    std::uint64_t generation{};
    std::vector<std::string> capabilities;
    std::uint64_t protocol_version{1};
    std::uint64_t context_sequence{};
    // The conversation this request belongs to (dialogue.conversation); empty sends none. Set only for a negotiated session.
    std::string conversation_id;
};
inline std::string encode_event(const EventContext& context, std::string type, json::Value payload) {
    if (context.protocol_version != 1 && context.protocol_version != 2)
        throw std::invalid_argument{"unsupported event protocol version"};
    if (context.protocol_version == 2) {
        const bool bound = type == "input_text" || type == "input_audio" || type == "activate"
            || type == "trigger" || type == "profile_refresh" || type == "diary_request" || type == "action_result"
            || type == "social_task_request" || type == "social_task_progress" || type == "speech_receipt"
            || type == "narrator_command" || type == "narrator_turn" || type == "narrator_receipt"
            || type == "note_read" || type == "note_share" || type == "npc_hypnosis";
        if (context.context_sequence > 9'007'199'254'740'991ULL
            || (bound ? context.context_sequence == 0 : context.context_sequence != 0))
            throw std::invalid_argument{"event context binding is invalid"};
    }
    json::Value::Array caps; for(const auto& capability:context.capabilities) caps.emplace_back(capability);
    auto fields=object({{"schema","synth.event.v" + std::to_string(context.protocol_version)},{"protocol_version",context.protocol_version},{"type",std::move(type)},
        {"session_id",context.session_id},{"request_id",context.request_id},{"turn_id",context.turn_id},{"generation",context.generation},
        {"game","fo4"},{"runtime_variant",context.runtime_variant},{"client_version",context.client_version},
        {"runtime_version",context.runtime_version},{"capabilities",std::move(caps)},{"payload",std::move(payload)}});
    if (context.protocol_version == 2) fields.emplace_back("context_sequence", context.context_sequence);
    return json::write(json::Value{std::move(fields)})+"\n";
}
inline std::string encode_social_task_progress(const EventContext& context,const runtime::SocialTaskCommand& command) {
    if (context.protocol_version!=2 || context.runtime_variant!="flat" ||
        std::ranges::find(context.capabilities,"social.tasks.v1")==context.capabilities.end() ||
        !runtime::social_task_valid(command.task) || !runtime::social_id(command.execution_id))
        throw std::invalid_argument{"invalid social progress owner"};
    std::string phase;
    switch (command.kind) {
        case runtime::SocialTaskCommandKind::claim: phase="started";break;
        case runtime::SocialTaskCommandKind::arrived: phase="arrived";break;
        case runtime::SocialTaskCommandKind::spoken: phase="spoken";break;
        case runtime::SocialTaskCommandKind::failed: phase="failed";break;
        case runtime::SocialTaskCommandKind::cancelled: phase="cancelled";break;
        default: throw std::invalid_argument{"navigation is not a social progress event"};
    }
    auto payload=object({{"task_id",command.task.task_id},{"expected_revision",command.task.revision},
        {"execution_id",command.execution_id},{"phase",phase}});
    if (command.kind==runtime::SocialTaskCommandKind::spoken) {
        if (!runtime::social_id(command.proof_request_id) || !runtime::social_id(command.proof_line_id))
            throw std::invalid_argument{"social delivery has no presentation proof"};
        payload.emplace_back("proof",json::Value{object({{"request_id",command.proof_request_id},{"line_id",command.proof_line_id}})});
    }
    return encode_event(context,"social_task_progress",json::Value{std::move(payload)});
}
// Native-turn characters are placed references: exact 0x + 8 hex digits, never a dynamic FF reference.
inline bool placed_reference_form(std::string_view form) noexcept {
    const auto hex = [](char value) {
        return (value >= '0' && value <= '9') || (value >= 'A' && value <= 'F') || (value >= 'a' && value <= 'f');
    };
    const auto upper_f = [](char value) { return value == 'F' || value == 'f'; };
    return form.size() == 10 && form.starts_with("0x") && std::ranges::all_of(form.substr(2), hex) &&
        !(upper_f(form[2]) && upper_f(form[3]));
}
// Terminal delivery outcome of one native-turn line. Text and speaker are read from the server record.
enum class SpeechReceiptOutcome { audio_completed, text_presented, interrupted, failed, skipped };
struct SpeechReceipt {
    std::string dialogue_request_id, line_id;
    Identity character;
    SpeechReceiptOutcome outcome{SpeechReceiptOutcome::failed};
};
inline std::string encode_speech_receipt(const EventContext& context, const SpeechReceipt& receipt) {
    const auto has = [&](std::string_view capability) {
        return std::ranges::find(context.capabilities, capability) != context.capabilities.end();
    };
    const auto prefix = receipt.dialogue_request_id + ":dialogue:";
    const auto ordinal = receipt.line_id.size() > prefix.size() && receipt.line_id.starts_with(prefix)
        ? std::string_view{receipt.line_id}.substr(prefix.size()) : std::string_view{};
    // Either receipt contract owns a line receipt: /talk (native_turn) or ordinary NPC delivery receipts.
    if (context.protocol_version != 2 || (!has("dialogue.native_turn") && !has("dialogue.delivery_receipts")) ||
        !has("dialogue.turn_ownership") ||
        !runtime::social_id(receipt.dialogue_request_id) || receipt.line_id.size() > 160 || ordinal.empty() || ordinal.size() > 6 ||
        ordinal.front() == '0' || !std::ranges::all_of(ordinal, [](char value) { return value >= '0' && value <= '9'; }) ||
        !placed_reference_form(receipt.character.form_id) || receipt.character.origin_plugin.empty() ||
        !runtime::social_id(receipt.character.playthrough_id))
        throw std::invalid_argument{"speech receipt does not own its native-turn line"};
    // skipped needs dialogue.conversation; an older server sees the released interrupted outcome instead.
    const char* outcome = receipt.outcome == SpeechReceiptOutcome::audio_completed ? "audio_completed" :
        receipt.outcome == SpeechReceiptOutcome::text_presented ? "text_presented" :
        receipt.outcome == SpeechReceiptOutcome::interrupted ? "interrupted" :
        receipt.outcome == SpeechReceiptOutcome::skipped ? (has("dialogue.conversation") ? "skipped" : "interrupted") : "failed";
    return encode_event(context, "speech_receipt", json::Value{object({
        {"dialogue_request_id", receipt.dialogue_request_id}, {"line_id", receipt.line_id},
        {"character", identity_value(receipt.character)}, {"outcome", outcome}})});
}
// Location catalog export (protocol/v2/schemas/location-catalog.schema.json). Unbound to any context: it describes
// the game, so the event carries context_sequence 0. A batch is the export; an upsert is one first-entry location.
enum class LocationCatalogMode { batch, upsert };
struct LocationCatalogRequest {
    LocationCatalogMode mode{LocationCatalogMode::batch};
    std::string playthrough_id;
    // Batch only.
    std::string export_id;
    std::uint64_t sequence{};
    bool final{};
    std::vector<core::CatalogLocation> locations;
};
inline json::Value catalog_form_value(const core::PluginForm& form) {
    char local[16];
    std::snprintf(local, sizeof local, "0x%06X", static_cast<unsigned>(form.local_form_id));
    return json::Value{object({{"origin_plugin", form.origin_plugin}, {"local_form_id", std::string{local}}})};
}
inline json::Value catalog_point_value(const core::CatalogPoint& point) {
    return json::Value{object({{"x", point.x}, {"y", point.y}, {"z", point.z}})};
}
inline json::Value catalog_worldspace_value(const core::CatalogWorldspace& worldspace) {
    auto result = object({{"ref", catalog_form_value(worldspace.ref)}});
    if (!worldspace.editor_id.empty()) result.emplace_back("editor_id", worldspace.editor_id);
    if (!worldspace.name.empty()) result.emplace_back("name", worldspace.name);
    if (worldspace.parent) result.emplace_back("parent_ref", catalog_form_value(*worldspace.parent));
    result.emplace_back("uses_parent_map", worldspace.uses_parent_map);
    return json::Value{std::move(result)};
}
inline json::Value catalog_location_value(const core::CatalogLocation& location) {
    json::Value::Array keywords;
    for (const auto& keyword : location.keywords) keywords.emplace_back(keyword);
    json::Value::Array markers;
    for (const auto& marker : location.markers) {
        auto value = object({{"type", core::catalog_marker_name(marker.type)}, {"ref", catalog_form_value(marker.ref)}});
        if (marker.cell) value.emplace_back("cell_ref", catalog_form_value(*marker.cell));
        value.emplace_back("interior", marker.interior);
        if (marker.worldspace) value.emplace_back("worldspace", catalog_worldspace_value(*marker.worldspace));
        value.emplace_back("position", catalog_point_value(marker.position));
        value.emplace_back("disabled", marker.disabled);
        markers.emplace_back(json::Value{std::move(value)});
    }
    auto result = object({{"ref", catalog_form_value(location.ref)}, {"name", location.name}});
    if (!location.editor_id.empty()) result.emplace_back("editor_id", location.editor_id);
    if (location.parent) result.emplace_back("parent_ref", catalog_form_value(*location.parent));
    result.emplace_back("keywords", std::move(keywords));
    if (location.cleared) result.emplace_back("cleared", *location.cleared);
    if (location.discovered) result.emplace_back("discovered", *location.discovered);
    result.emplace_back("markers", std::move(markers));
    return json::Value{std::move(result)};
}
// A record that breaks a bound throws; the export drops such a record before it reaches here.
inline std::string encode_location_catalog(const EventContext& context, const LocationCatalogRequest& request) {
    const bool batch = request.mode == LocationCatalogMode::batch;
    if (context.protocol_version != 2 || context.context_sequence != 0 ||
        std::ranges::find(context.capabilities, "world.location_catalog") == context.capabilities.end())
        throw std::invalid_argument{"location catalog requires the negotiated v2 capability"};
    if (!runtime::social_id(request.playthrough_id) || request.locations.empty() ||
        request.locations.size() > (batch ? core::maximum_catalog_batch : std::size_t{1}) ||
        (batch ? (!runtime::social_id(request.export_id) || request.sequence > 9'007'199'254'740'991ULL)
               : (!request.export_id.empty() || request.sequence != 0 || request.final)))
        throw std::invalid_argument{"location catalog request is not bounded"};
    json::Value::Array locations;
    for (const auto& location : request.locations) {
        if (!location.valid()) throw std::invalid_argument{"location catalog record is invalid"};
        locations.emplace_back(catalog_location_value(location));
    }
    auto payload = object({{"mode", batch ? "batch" : "upsert"}, {"playthrough_id", request.playthrough_id}});
    if (batch) {
        payload.emplace_back("export_id", request.export_id);
        payload.emplace_back("sequence", request.sequence);
        payload.emplace_back("final", request.final);
    }
    payload.emplace_back("locations", std::move(locations));
    return encode_event(context, "location_catalog", json::Value{std::move(payload)});
}
// The game finished writing a save of this playthrough (protocol/v2/schemas/save-created.schema.json): unbound, no content.
inline std::string encode_save_created(const EventContext& context, std::string_view playthrough_id) {
    if (context.protocol_version != 2 || context.context_sequence != 0 ||
        std::ranges::find(context.capabilities, "session.save_created") == context.capabilities.end())
        throw std::invalid_argument{"save created requires the negotiated v2 capability"};
    if (!runtime::social_id(std::string{playthrough_id})) throw std::invalid_argument{"save created playthrough is not bounded"};
    return encode_event(context, "save_created", json::Value{object({{"playthrough_id", std::string{playthrough_id}}})});
}
// Save rollback (protocol/v2/schemas/save-rollback.schema.json): unbound. `check` asks whether history was recorded after the
// loaded save; `keep` and `delete` answer the offer whose newest history event is `through`.
inline std::string encode_save_rollback(const EventContext& context, std::string_view playthrough_id, std::string_view decision,
                                        std::uint64_t through = 0) {
    const auto has = [&](std::string_view value) { return std::ranges::find(context.capabilities, value) != context.capabilities.end(); };
    if (context.protocol_version != 2 || context.context_sequence != 0 || !has("session.save_rollback") || !has("context.saved_anchor"))
        throw std::invalid_argument{"save rollback requires the negotiated v2 capability"};
    if (!runtime::social_id(std::string{playthrough_id})) throw std::invalid_argument{"save rollback playthrough is not bounded"};
    const auto check = decision == "check";
    if ((!check && decision != "keep" && decision != "delete") || check != (through == 0) || through > 9007199254740991ULL)
        throw std::invalid_argument{"save rollback decision is not valid"};
    auto payload = object({{"playthrough_id", std::string{playthrough_id}}, {"decision", std::string{decision}}});
    if (!check) payload.emplace_back("through", json::Value{through});
    return encode_event(context, "save_rollback", json::Value{std::move(payload)});
}
// The JSON detail of status save_rollback_offered; nullopt for any other status or a bad detail.
struct SaveRollbackOffer { std::uint64_t events{}, through{}; double days{0.0}; std::uint64_t memories{0}; };
[[nodiscard]] inline std::optional<SaveRollbackOffer> save_rollback_offer(const Status& status) {
    if (status.code != "save_rollback_offered" || status.detail.empty() || status.detail.size() > 256) return std::nullopt;
    try {
        const auto value = json::parse(status.detail);
        if (!value.is_object()) return std::nullopt;
        const auto non_negative_u64 = [&](const char* key) -> std::optional<std::uint64_t> {
            const auto* found = value.find(key);
            if (!found) return std::nullopt;
            if (const auto* unsigned_value = std::get_if<std::uint64_t>(&found->storage())) return *unsigned_value;
            if (const auto* signed_value = std::get_if<std::int64_t>(&found->storage()); signed_value && *signed_value >= 0)
                return static_cast<std::uint64_t>(*signed_value);
            return std::nullopt;
        };
        const auto events = non_negative_u64("events");
        const auto through = non_negative_u64("through");
        if (!events || *events == 0 || !through || *through == 0 || *through > 9007199254740991ULL) return std::nullopt;
        double days = 0.0;
        if (const auto* found = value.find("days")) {
            if (!found->is_number()) return std::nullopt;
            days = found->as_double();
            if (!std::isfinite(days) || days < 0.0) return std::nullopt;
        }
        std::uint64_t memories = 0;
        if (value.find("memories") != nullptr) {
            const auto parsed_memories = non_negative_u64("memories");
            if (!parsed_memories || *parsed_memories > 9007199254740991ULL) return std::nullopt;
            memories = *parsed_memories;
        }
        return SaveRollbackOffer{*events, *through, days, memories};
    } catch (const std::exception&) {
        return std::nullopt;
    }
}
// Runtime actors (protocol/v2/schemas/runtime-actor-*.schema.json): unbound v2 events of a session that negotiated
// identity.runtime_actors together with dialogue.turn_ownership.
inline void require_runtime_actor_context(const EventContext& context, std::string_view playthrough_id) {
    if (context.protocol_version != 2 || context.context_sequence != 0 ||
        std::ranges::find(context.capabilities, "identity.runtime_actors") == context.capabilities.end() ||
        std::ranges::find(context.capabilities, "dialogue.turn_ownership") == context.capabilities.end())
        throw std::invalid_argument{"runtime actors require the negotiated v2 capability"};
    if (!runtime::social_id(std::string{playthrough_id})) throw std::invalid_argument{"runtime actor playthrough is not bounded"};
}
inline json::Value plugin_ref_value(const core::PluginLocal& value) {
    if (!core::valid_plugin_local(value)) throw std::invalid_argument{"invalid runtime actor plugin reference"};
    return json::Value{object({{"plugin", value.plugin}, {"local_id", core::local_id_text(value.local_id)}})};
}
inline json::Value runtime_actor_value(const core::RuntimeActorRegistration& registration) {
    const auto& details = registration.details;
    if (!core::valid_uuid_v4(registration.id) || !core::runtime_form_id(details.form_id) || details.name.empty() ||
        details.name.size() > 255 || (details.sex != "male" && details.sex != "female" && details.sex != "unknown"))
        throw std::invalid_argument{"invalid runtime actor registration"};
    static constexpr std::array kinds{"leveled_spawn", "workshop_settler", "quest_alias", "script_placed", "summoned_or_cloned", "unknown"};
    if (std::ranges::find(kinds, details.spawn_kind) == kinds.end()) throw std::invalid_argument{"invalid runtime actor spawn kind"};
    auto actor = object({{"runtime_actor_id", core::uuid_text(registration.id)}, {"form_id", core::runtime_form_text(details.form_id)},
                         {"name", details.name}, {"sex", details.sex}});
    if (details.race) actor.emplace_back("race", plugin_ref_value(*details.race));
    if (details.base) actor.emplace_back("base", plugin_ref_value(*details.base));
    if (details.template_root) actor.emplace_back("template", plugin_ref_value(*details.template_root));
    if (details.fingerprint) {
        static constexpr char digits[] = "0123456789abcdef";
        std::string hex;
        for (const auto byte : *details.fingerprint) { hex.push_back(digits[byte >> 4]); hex.push_back(digits[byte & 0x0F]); }
        actor.emplace_back("fingerprint", std::move(hex));
    }
    if (registration.claim_hint && core::runtime_form_id(*registration.claim_hint))
        actor.emplace_back("claim_hint", json::Value{object({{"last_form_id", core::runtime_form_text(*registration.claim_hint)}})});
    auto spawn = object({{"kind", details.spawn_kind}});
    if (details.cell) spawn.emplace_back("cell", plugin_ref_value(*details.cell));
    if (details.worldspace) spawn.emplace_back("worldspace", plugin_ref_value(*details.worldspace));
    if (details.location) spawn.emplace_back("location", plugin_ref_value(*details.location));
    actor.emplace_back("spawn", json::Value{std::move(spawn)});
    actor.emplace_back("gamets", std::min<std::uint64_t>(details.gamets, 9'007'199'254'740'991ULL));
    return json::Value{std::move(actor)};
}
inline std::string encode_runtime_actor_register(const EventContext& context, std::string_view playthrough_id,
                                                 std::span<const core::RuntimeActorRegistration> registrations) {
    require_runtime_actor_context(context, playthrough_id);
    if (registrations.empty() || registrations.size() > core::maximum_runtime_actor_batch)
        throw std::invalid_argument{"runtime actor batch is not bounded"};
    auto payload = object({{"playthrough_id", std::string{playthrough_id}}});
    if (registrations.size() == 1) payload.emplace_back("actor", runtime_actor_value(registrations.front()));
    else {
        json::Value::Array actors;
        for (const auto& registration : registrations) actors.emplace_back(runtime_actor_value(registration));
        payload.emplace_back("actors", std::move(actors));
    }
    return encode_event(context, "runtime_actor_register", json::Value{std::move(payload)});
}
inline std::string encode_runtime_actor_retire(const EventContext& context, std::string_view playthrough_id,
                                               const core::RuntimeActorRetirement& retirement) {
    require_runtime_actor_context(context, playthrough_id);
    if (!core::valid_uuid_v4(retirement.id) || (retirement.reason != "deleted" && retirement.reason != "id_reused"))
        throw std::invalid_argument{"invalid runtime actor retirement"};
    return encode_event(context, "runtime_actor_retire", json::Value{object({{"playthrough_id", std::string{playthrough_id}},
        {"runtime_actor_id", core::uuid_text(retirement.id)}, {"reason", retirement.reason}})});
}
inline std::string encode_runtime_actor_sync(const EventContext& context, std::string_view playthrough_id,
                                             std::span<const std::pair<core::PlaythroughUuid, std::uint32_t>> actors) {
    require_runtime_actor_context(context, playthrough_id);
    if (actors.size() > core::maximum_runtime_actors) throw std::invalid_argument{"runtime actor sync is not bounded"};
    json::Value::Array entries;
    for (const auto& [id, form_id] : actors) {
        if (!core::valid_uuid_v4(id) || !core::runtime_form_id(form_id)) throw std::invalid_argument{"invalid runtime actor sync entry"};
        entries.emplace_back(object({{"runtime_actor_id", core::uuid_text(id)}, {"form_id", core::runtime_form_text(form_id)}}));
    }
    return encode_event(context, "runtime_actor_sync", json::Value{object({{"playthrough_id", std::string{playthrough_id}},
        {"actors", std::move(entries)}})});
}
// One runtime_actor_result status detail (runtime-actor-result.schema.json); nullopt for any other status or a bad detail.
struct RuntimeActorResult { std::string operation, runtime_actor_id, status, reason, actor_ref; };
[[nodiscard]] inline std::optional<RuntimeActorResult> runtime_actor_result(const Status& status) {
    if (status.code != "runtime_actor_result" || status.detail.empty() || status.detail.size() > 1024) return std::nullopt;
    try {
        const auto value = json::parse(status.detail);
        if (!value.is_object()) return std::nullopt;
        RuntimeActorResult result{text(value, "operation"), "", text(value, "status"), "", ""};
        if (const auto* id = value.find("runtime_actor_id"); id && id->is_string()) result.runtime_actor_id = id->as_string();
        if (const auto* reason = value.find("reason"); reason && reason->is_string()) result.reason = reason->as_string();
        if (const auto* ref = value.find("actor_ref"); ref && ref->is_string()) result.actor_ref = ref->as_string();
        return result;
    } catch (const std::exception&) {
        return std::nullopt;
    }
}
// Private narrator requests (protocol/v2/schemas/narrator.schema.json). All three are bound to an acknowledged
// context and require the negotiated capability set; a receipt names its exact reply and checkpoint.
enum class NarratorAction { state, select, cancel, transcript, bind_object, retire, accept_offer, decline_offer, read, update_profile };
enum class NarratorTurnKind { typed, voice, scene, trigger, guest };
// One automatic cue (narrator.triggers.v1). Only a readable carries its note's text, and optionally a title. A
// smart_wait (narrator.smart_wait.v1) carries the player's one-line description and the finished wait's game hours. An
// automation carries only the id that narrator.cue named.
struct NarratorTrigger {
    std::string kind;
    std::string title, text;
    double hours{};
    std::string cue_id;
};
// The id of a script's narrator line: a lowercase UUID.
[[nodiscard]] inline bool narrator_cue_id(std::string_view id) noexcept {
    if (id.size() != 36) return false;
    for (std::size_t i = 0; i < id.size(); ++i) {
        const auto dash = i == 8 || i == 13 || i == 18 || i == 23;
        if (dash ? id[i] != '-' : !((id[i] >= '0' && id[i] <= '9') || (id[i] >= 'a' && id[i] <= 'f'))) return false;
    }
    return true;
}
struct NarratorTurn {
    NarratorTurnKind kind{NarratorTurnKind::typed};
    std::string definition_id;
    std::uint64_t state_id{};
    std::string text;
    std::optional<Media> media;
    // Talking object: definition_id above is the object's, and its exact identity is repeated. Never a scene turn.
    std::optional<NarratorObjectRef> object;
    std::string object_name;
    std::optional<NarratorTrigger> trigger;
    // `/narrator talk` (on narrator.roster.v1): definition_id is an unselected roster narrator spoken to privately. Typed, voice or scene only.
    bool addressed{};
    // `/narrator chorus` (on narrator.conversation.v1): a typed or voice line to the whole chorus; definition_id is the selected
    // narrator (the lead voice) and the server picks the member who answers.
    bool group{};
    // Automatic comments (on narrator.conversation.v1): an automatic cue the server may let another chorus member speak.
    // definition_id is still the selected narrator; the turn's state names the speaker in routed_id.
    bool speaker_choice{};
};
enum class NarratorReceiptOutcome { audio_completed, interrupted, failed };
struct NarratorReceipt {
    std::string narrator_request_id;
    NarratorRef narrator;
    std::uint64_t parent_state_id{};
    NarratorReceiptOutcome outcome{NarratorReceiptOutcome::failed};
};
inline void require_private_narrator(const EventContext& context) {
    const auto has = [&](std::string_view value) { return std::ranges::find(context.capabilities, value) != context.capabilities.end(); };
    if (context.protocol_version != 2 || context.context_sequence == 0 || !has("narrator.private.v1") ||
        !has("context.saved_anchor") || !has("dialogue.turn_ownership"))
        throw std::invalid_argument{"private narrator requires a bound, negotiated v2 context"};
}
inline void require_private_narrator_object(const EventContext& context) {
    require_private_narrator(context);
    if (std::ranges::find(context.capabilities, "narrator.object.v1") == context.capabilities.end())
        throw std::invalid_argument{"talking objects require the negotiated narrator.object.v1 capability"};
}
// `/narrator read` has no capability of its own: it needs a manifest that can store a readable (flat reading capture or
// note sharing). The server sends `reading` only in answer to a read command.
inline bool narrator_reading_source(const std::vector<std::string>& capabilities) {
    return std::ranges::find(capabilities, "context.reading_events") != capabilities.end() ||
        std::ranges::find(capabilities, "note.share.v1") != capabilities.end();
}
inline std::string encode_narrator_command(const EventContext& context, NarratorAction action, std::string definition_id = {}, std::string cursor = {},
                                           std::optional<NarratorObjectRef> bound_object = std::nullopt, std::uint64_t offer_id = 0,
                                           std::string_view read_op = {}) {
    require_private_narrator(context);
    // `/narrator read` names start, next or stop, and nothing else does.
    const auto reads = action == NarratorAction::read;
    if (reads && !narrator_reading_source(context.capabilities))
        throw std::invalid_argument{"reading aloud requires context.reading_events or note.share.v1"};
    if (reads != !read_op.empty() || (reads && read_op != "start" && read_op != "next" && read_op != "stop"))
        throw std::invalid_argument{"invalid narrator read"};
    const auto binds = action == NarratorAction::bind_object, retires = action == NarratorAction::retire;
    if (binds) require_private_narrator_object(context);
    // A transcript with a definition_id pages an addressed roster narrator's own chain.
    const auto pages = action == NarratorAction::transcript && !definition_id.empty();
    if (pages && std::ranges::find(context.capabilities, "narrator.roster.v1") == context.capabilities.end())
        throw std::invalid_argument{"a narrator's own transcript requires the negotiated narrator.roster.v1 capability"};
    if (retires && std::ranges::find(context.capabilities, "narrator.roster.v1") == context.capabilities.end())
        throw std::invalid_argument{"retiring a narrator requires the negotiated narrator.roster.v1 capability"};
    const auto answers = action == NarratorAction::accept_offer || action == NarratorAction::decline_offer;
    if (answers && std::ranges::find(context.capabilities, "narrator.offers.v1") == context.capabilities.end())
        throw std::invalid_argument{"answering a narrator update requires the negotiated narrator.offers.v1 capability"};
    if (answers != (offer_id != 0) || offer_id > 9'007'199'254'740'991ULL) throw std::invalid_argument{"invalid narrator update answer"};
    if (((action == NarratorAction::select) || binds || retires || pages) != narrator_definition_id(definition_id) ||
        binds != bound_object.has_value() || (binds && !narrator_object_valid(*bound_object)))
        throw std::invalid_argument{"invalid narrator command"};
    auto payload = object({{"action", action == NarratorAction::state ? "state" : action == NarratorAction::select ? "select" :
        action == NarratorAction::transcript ? "transcript" : binds ? "bind_object" : retires ? "retire" :
        action == NarratorAction::accept_offer ? "accept_offer" : action == NarratorAction::decline_offer ? "decline_offer" :
        action == NarratorAction::update_profile ? "update_profile" :
        reads ? "read" : "cancel"}});
    if (reads) payload.emplace_back("op", json::Value{std::string{read_op}});
    if (answers) payload.emplace_back("offer_id", json::Value{offer_id});
    if (!cursor.empty()) {
        if (action != NarratorAction::transcript || cursor.size() != 64 || !std::ranges::all_of(cursor, [](char ch) {
            return (ch >= '0' && ch <= '9') || (ch >= 'a' && ch <= 'f'); })) throw std::invalid_argument{"invalid narrator cursor"};
        payload.emplace_back("cursor", json::Value{std::move(cursor)});
    }
    if (action == NarratorAction::select || binds || retires || pages) payload.emplace_back("definition_id", json::Value{std::move(definition_id)});
    if (binds) payload.emplace_back("object", narrator_object_value(*bound_object));
    return encode_event(context, "narrator_command", json::Value{std::move(payload)});
}
inline std::string encode_narrator_turn(const EventContext& context, const NarratorTurn& turn) {
    require_private_narrator(context);
    const auto typed = turn.kind == NarratorTurnKind::typed, voice = turn.kind == NarratorTurnKind::voice;
    const auto cue = turn.kind == NarratorTurnKind::trigger;
    const auto guest = turn.kind == NarratorTurnKind::guest;
    if (guest && (turn.object || !turn.object_name.empty() || !turn.state_id || !turn.text.empty() ||
        std::ranges::find(context.capabilities, "narrator.conversation.v1") == context.capabilities.end()))
        throw std::invalid_argument{"invalid narrator guest turn"};
    if (!narrator_definition_id(turn.definition_id) || turn.state_id > 9'007'199'254'740'991ULL ||
        typed != (!turn.text.empty() && turn.text.size() <= 4096) || voice != turn.media.has_value() ||
        cue != turn.trigger.has_value() || (cue && turn.object))
        throw std::invalid_argument{"invalid narrator turn"};
    auto payload = object({{"kind", typed ? "typed" : voice ? "voice" : cue ? "trigger" : guest ? "guest" : "scene"}, {"definition_id", turn.definition_id},
        {"state_id", turn.state_id}});
    if (typed) payload.emplace_back("text", json::Value{turn.text});
    if (voice) payload.emplace_back("media", media_value(*turn.media));
    if (turn.addressed) {
        if (std::ranges::find(context.capabilities, "narrator.roster.v1") == context.capabilities.end())
            throw std::invalid_argument{"talking to another narrator requires the negotiated narrator.roster.v1 capability"};
        if (cue || guest || turn.object) throw std::invalid_argument{"invalid addressed narrator turn"};
        payload.emplace_back("addressed", json::Value{true});
    }
    if (turn.group) {
        if (std::ranges::find(context.capabilities, "narrator.conversation.v1") == context.capabilities.end())
            throw std::invalid_argument{"talking to the narrator chorus requires the negotiated narrator.conversation.v1 capability"};
        if (!(typed || voice) || turn.addressed || turn.object) throw std::invalid_argument{"invalid narrator chorus turn"};
        payload.emplace_back("group", json::Value{true});
    }
    if (cue) {
        if (std::ranges::find(context.capabilities, "narrator.triggers.v1") == context.capabilities.end())
            throw std::invalid_argument{"narrator triggers require the negotiated narrator.triggers.v1 capability"};
        const auto& trigger = *turn.trigger;
        const auto readable = trigger.kind == "readable";
        const auto smart_wait = trigger.kind == "smart_wait";
        const auto automation = trigger.kind == "automation";
        // Byte limits keep the schema's character limits; the sender cuts on a character boundary.
        if ((!automation && !narrator_trigger_kind(trigger.kind)) || (automation ? !narrator_cue_id(trigger.cue_id) : !trigger.cue_id.empty()) ||
            (readable || smart_wait) == trigger.text.empty() ||
            (!readable && !trigger.title.empty()) || trigger.title.size() > 128 || trigger.text.size() > 2000 ||
            smart_wait != (trigger.hours != 0.0) ||
            (smart_wait && (trigger.text.size() > 500 || !(trigger.hours > 0.0 && trigger.hours <= 24.0) ||
                std::ranges::any_of(trigger.text, [](char ch) { return static_cast<unsigned char>(ch) < 0x20 || ch == 0x7F; }))))
            throw std::invalid_argument{"invalid narrator trigger"};
        if (smart_wait && std::ranges::find(context.capabilities, "narrator.smart_wait.v1") == context.capabilities.end())
            throw std::invalid_argument{"Smart Wait requires the negotiated narrator.smart_wait.v1 capability"};
        auto fields = object({{"kind", trigger.kind}});
        if (!trigger.title.empty()) fields.emplace_back("title", json::Value{trigger.title});
        if (readable || smart_wait) fields.emplace_back("text", json::Value{trigger.text});
        if (smart_wait) fields.emplace_back("hours", json::Value{trigger.hours});
        if (automation) fields.emplace_back("cue_id", json::Value{trigger.cue_id});
        payload.emplace_back("trigger", json::Value{std::move(fields)});
    }
    if (turn.speaker_choice) {
        if (std::ranges::find(context.capabilities, "narrator.conversation.v1") == context.capabilities.end())
            throw std::invalid_argument{"letting the chorus pick an automatic speaker requires the negotiated narrator.conversation.v1 capability"};
        if (!cue || turn.addressed || turn.group || turn.object) throw std::invalid_argument{"invalid narrator speaker choice"};
        payload.emplace_back("speaker_choice", json::Value{true});
    }
    if (turn.object) {
        require_private_narrator_object(context);
        if (turn.kind == NarratorTurnKind::scene || !narrator_object_valid(*turn.object) || turn.object_name.size() > 256)
            throw std::invalid_argument{"invalid narrator object turn"};
        payload.emplace_back("object", narrator_object_value(*turn.object));
        // The copied name is prompt context only; one over 64 bytes is dropped rather than cut inside a character.
        // A blank or whitespace-only name is omitted, because the server refuses it.
        const auto named = turn.object_name.find_first_not_of(" \t\r\n") != std::string::npos;
        if (named && turn.object_name.size() <= 64) payload.emplace_back("object_name", json::Value{turn.object_name});
    } else if (!turn.object_name.empty()) throw std::invalid_argument{"invalid narrator object turn"};
    return encode_event(context, "narrator_turn", json::Value{std::move(payload)});
}
inline std::string encode_narrator_receipt(const EventContext& context, const NarratorReceipt& receipt) {
    require_private_narrator(context);
    if (!runtime::social_id(receipt.narrator_request_id) || receipt.narrator_request_id.size() > 128 ||
        !narrator_definition_id(receipt.narrator.definition_id) || receipt.narrator.revision_id == 0 || receipt.parent_state_id == 0)
        throw std::invalid_argument{"narrator receipt does not own its reply"};
    const char* outcome = receipt.outcome == NarratorReceiptOutcome::audio_completed ? "audio_completed" :
        receipt.outcome == NarratorReceiptOutcome::interrupted ? "interrupted" : "failed";
    return encode_event(context, "narrator_receipt", json::Value{object({
        {"narrator_request_id", receipt.narrator_request_id}, {"line_id", receipt.narrator_request_id + ":narrator"},
        {"definition_id", receipt.narrator.definition_id}, {"revision_id", receipt.narrator.revision_id},
        {"parent_state_id", receipt.parent_state_id}, {"outcome", outcome}})});
}
// Readable paper notes (protocol/v2/schemas/note.schema.json): flat only, bound to an acknowledged context of a session
// that negotiated note.read.v1 with saved anchors and the loaded plugin manifest the server derives the note key from.
struct NoteRead {
    std::uint32_t book_form_id{};
    std::string body;
};
inline void require_readable_notes(const EventContext& context, bool share) {
    const auto has = [&](std::string_view value) { return std::ranges::find(context.capabilities, value) != context.capabilities.end(); };
    if (context.protocol_version != 2 || context.runtime_variant != "flat" || context.context_sequence == 0 ||
        !has("note.read.v1") || !has("context.saved_anchor") || !has("context.loaded_plugins") || (share && !has("note.share.v1")))
        throw std::invalid_argument{"readable notes require a bound, negotiated flat v2 context"};
}
// A runtime BOOK form: never dynamic (0xFF), and a nonzero local ID in its full or light (0xFE, 12-bit) plugin space.
inline bool note_book_form(std::uint32_t form) noexcept {
    const auto high = form >> 24;
    return high != 0xFF && (form & (high == 0xFE ? 0xFFFU : 0xFFFFFFU)) != 0;
}
inline std::string encode_note_read(const EventContext& context, const NoteRead& read) {
    require_readable_notes(context, false);
    if (!note_book_form(read.book_form_id) || read.body.empty() || read.body.size() > 16 * 1024 ||
        read.body.find('\0') != std::string::npos || !json::detail::valid_utf8(read.body) ||
        read.body.find_first_not_of(" \t\n\r\v") == std::string::npos)
        throw std::invalid_argument{"invalid readable note"};
    char form[11]{};
    std::snprintf(form, sizeof(form), "0x%08X", read.book_form_id);
    return encode_event(context, "note_read", json::Value{object({
        {"book", json::Value{object({{"form_id", std::string{form}}})}}, {"body", read.body}})});
}
// Only addressed modes share with the snapshot's one target; broadcast and narrator modes need their own policy.
inline std::string encode_note_share(const EventContext& context, std::string_view mode) {
    require_readable_notes(context, true);
    if (mode != "STANDARD" && mode != "WHISPER" && mode != "CLOSE") throw std::invalid_argument{"invalid note share mode"};
    return encode_event(context, "note_share", json::Value{object({{"mode", std::string{mode}}})});
}
// In-game Hypnosis (protocol/v2/schemas/npc-hypnosis.schema.json): flat only, bound to an acknowledged context of a
// session that listed npc.hypnosis.v1. Apply carries the player's instruction; undo carries the token the apply returned.
struct NpcHypnosisUndo { std::uint64_t revision_id{}, expected_revision{}; };
inline std::string encode_npc_hypnosis(const EventContext& context, const Identity& actor, std::string_view instruction,
                                       const std::optional<NpcHypnosisUndo>& undo) {
    const bool lane_ok = context.runtime_variant == "flat" ||
        (context.runtime_variant == "vr" && context.runtime_version == "1.2.72");
    if (context.protocol_version != 2 || !lane_ok || context.context_sequence == 0 ||
        std::ranges::find(context.capabilities, "npc.hypnosis.v1") == context.capabilities.end())
        throw std::invalid_argument{"npc hypnosis requires a bound, negotiated v2 context"};
    auto payload = object({{"action", std::string{undo ? "undo" : "apply"}}, {"actor", identity_value(actor)}});
    if (undo) {
        constexpr std::uint64_t wire_max = 9'007'199'254'740'991ULL;
        if (undo->revision_id == 0 || undo->revision_id > wire_max || undo->expected_revision != undo->revision_id)
            throw std::invalid_argument{"invalid npc hypnosis undo token"};
        payload.emplace_back("undo", json::Value{object({{"revision_id", undo->revision_id}, {"expected_revision", undo->expected_revision}})});
    } else {
        payload.emplace_back("instruction", std::string{instruction});
    }
    return encode_event(context, "npc_hypnosis", json::Value{std::move(payload)});
}
// The JSON detail of status npc_hypnosis_applied or npc_hypnosis_undone: whether the profile changed, and the token that
// undoes an applied change (none when nothing changed). nullopt for any other status or a bad detail.
struct NpcHypnosisResult { bool changed{}; std::optional<NpcHypnosisUndo> undo; };
[[nodiscard]] inline std::optional<NpcHypnosisResult> npc_hypnosis_result(const Status& status) {
    if ((status.code != "npc_hypnosis_applied" && status.code != "npc_hypnosis_undone") || status.detail.empty()) return std::nullopt;
    try {
        const auto value = json::parse(status.detail);
        const auto* changed = value.is_object() ? value.find("changed") : nullptr;
        if (!changed || !changed->is_bool()) return std::nullopt;
        NpcHypnosisResult result{changed->as_bool(), std::nullopt};
        const auto* undo = value.find("undo");
        if (undo && undo->is_object()) {
            const auto number = [&](const char* key) -> std::uint64_t {
                const auto* found = undo->find(key);
                if (!found) return 0;
                if (const auto* unsigned_value = std::get_if<std::uint64_t>(&found->storage())) return *unsigned_value;
                if (const auto* signed_value = std::get_if<std::int64_t>(&found->storage()); signed_value && *signed_value > 0)
                    return static_cast<std::uint64_t>(*signed_value);
                return 0;
            };
            NpcHypnosisUndo token{number("revision_id"), number("expected_revision")};
            if (token.revision_id == 0 || token.expected_revision != token.revision_id) return std::nullopt;
            result.undo = token;
        }
        return result;
    } catch (const std::exception&) {
        return std::nullopt;
    }
}
// Object NPCs (protocol/v2/schemas/npc-add.schema.json): flat or vr and unbound (context_sequence 0), on a session that listed
// npc.object.v1. Register names one exact placed item by its identity (display_name is the locked name) and talking-object
// binding; list asks for the playthrough's object NPCs, one status line each.
inline void require_object_npc_context(const EventContext& context, std::string_view playthrough_id) {
    if (context.protocol_version != 2 || (context.runtime_variant != "flat" && context.runtime_variant != "vr") ||
        context.context_sequence != 0 ||
        std::ranges::find(context.capabilities, "npc.object.v1") == context.capabilities.end() || playthrough_id.empty() ||
        playthrough_id.size() > 128)
        throw std::invalid_argument{"object npcs require a negotiated, unbound flat or vr v2 context"};
}
inline bool valid_object_npc_voice_id(std::string_view value) noexcept {
    if (value.empty() || value.size() > 128 || value.find("..") != std::string_view::npos) return false;
    return std::ranges::all_of(value, [](unsigned char ch) {
        return (ch >= 'a' && ch <= 'z') || (ch >= 'A' && ch <= 'Z') || (ch >= '0' && ch <= '9') ||
            ch == '_' || ch == '.' || ch == '-';
    });
}
inline std::string encode_npc_add_register(const EventContext& context, std::string_view playthrough_id, const Identity& actor,
                                           const NarratorObjectRef& binding, std::string_view bio, bool is_private = false,
                                           std::string_view voice_id = {}) {
    require_object_npc_context(context, playthrough_id);
    if (!binding.ref_plugin || !narrator_object_valid(binding) || actor.playthrough_id != playthrough_id ||
        actor.display_name.empty() || actor.display_name.size() > 255 || bio.size() > 4000 ||
        (!voice_id.empty() && !valid_object_npc_voice_id(voice_id)))
        throw std::invalid_argument{"invalid object npc registration"};
    auto payload = object({{"kind", "object"}, {"action", "register"}, {"playthrough_id", std::string{playthrough_id}},
        {"actor", identity_value(actor)}, {"binding", narrator_object_value(binding)}});
    if (!bio.empty()) payload.emplace_back("bio", std::string{bio});
    if (is_private) payload.emplace_back("private", json::Value{true});
    if (!voice_id.empty()) payload.emplace_back("voice_id", std::string{voice_id});
    return encode_event(context, "npc_add", json::Value{std::move(payload)});
}
inline std::string encode_npc_add_list(const EventContext& context, std::string_view playthrough_id) {
    require_object_npc_context(context, playthrough_id);
    return encode_event(context, "npc_add", json::Value{object({{"kind", "object"}, {"action", "list"},
        {"playthrough_id", std::string{playthrough_id}}})});
}
// `/place` (place-name.schema.json, rides rpc.game): name the spot the player stands on. The answer is one status,
// place_named with the stored name or place_refused with the reason.
inline std::string encode_place_name(const EventContext& context, std::string_view name, std::string_view description) {
    if (context.protocol_version != 2 || context.context_sequence != 0 ||
        std::ranges::find(context.capabilities, "rpc.game") == context.capabilities.end())
        throw std::invalid_argument{"place names require a negotiated, unbound v2 context"};
    if (name.empty() || name.size() > 320 || description.size() > 4000) throw std::invalid_argument{"invalid place name"};
    auto payload = object({{"name", std::string{name}}});
    if (!description.empty()) payload.emplace_back("description", std::string{description});
    return encode_event(context, "place_name", json::Value{std::move(payload)});
}
// The Utilities Custom Location card (place-name.schema.json with an action, rides rpc.game, granted by place_editor):
// look up, name, change or remove the place at the player's spot. The answer is status place_result with place_state,
// or place_refused with the reason. The caller passes the action's fields already checked (features/utilities/CustomLocation.h).
inline std::string encode_place_action(const EventContext& context, json::Value::Object payload) {
    if (context.protocol_version != 2 || context.context_sequence != 0 ||
        std::ranges::find(context.capabilities, "rpc.game") == context.capabilities.end())
        throw std::invalid_argument{"place actions require a negotiated, unbound v2 context"};
    if (payload.empty() || payload.front().first != "action") throw std::invalid_argument{"invalid place action"};
    return encode_event(context, "place_name", json::Value{std::move(payload)});
}
// The JSON detail of status object_npc_registered or one object_npc_listed line: the item's binding, the NPC's locked
// name, whether it is private (heard by the player only), and whether it can talk while carried (default true).
// nullopt for any other status or a bad detail.
struct ObjectNpcEntry { NarratorObjectRef binding; std::string name; bool is_private{}; bool talk_while_carried{true}; };
[[nodiscard]] inline std::optional<ObjectNpcEntry> object_npc_entry(const Status& status) {
    if ((status.code != "object_npc_registered" && status.code != "object_npc_listed") || status.detail.empty()) return std::nullopt;
    try {
        const auto value = json::parse(status.detail);
        const auto* binding = value.is_object() ? value.find("binding") : nullptr;
        const auto* name = value.is_object() ? value.find("name") : nullptr;
        if (!binding || !name || !name->is_string() || name->as_string().empty()) return std::nullopt;
        bool is_private{};
        if (const auto* priv = value.find("private")) {
            if (!priv->is_bool()) return std::nullopt;
            is_private = priv->as_bool();
        }
        bool talk_while_carried{true};
        if (const auto* carried = value.find("talk_while_carried")) {
            if (!carried->is_bool()) return std::nullopt;
            talk_while_carried = carried->as_bool();
        }
        ObjectNpcEntry entry{narrator_object(*binding), name->as_string(), is_private, talk_while_carried};
        if (!entry.binding.ref_plugin) return std::nullopt;
        return entry;
    } catch (const std::exception&) {
        return std::nullopt;
    }
}
inline std::string encode_init(const EventContext& context, std::string locale, bool hmd_pose_fresh=false,
                               const std::vector<LoadedPlugin>& loaded_plugins = {},
                               const std::vector<PluginActionDeclaration>& plugin_actions = {}) {
    auto payload=object({{"locale",std::move(locale)}});
    if(context.runtime_variant=="vr") payload.emplace_back("hmd_pose_fresh",hmd_pose_fresh);
    if(!loaded_plugins.empty()) {
        json::Value::Array plugins;
        for(const auto& plugin:loaded_plugins) plugins.emplace_back(loaded_plugin_value(plugin));
        payload.emplace_back("plugins",std::move(plugins));
    }
    // Registered plugin actions travel only on a v2 init that lists action.plugin; the registry checked their text.
    if(!plugin_actions.empty()) {
        if(context.protocol_version!=2 || plugin_actions.size()>16 ||
           std::ranges::find(context.capabilities,"action.plugin")==context.capabilities.end())
            throw std::invalid_argument{"invalid or unnegotiated plugin actions"};
        json::Value::Array declarations;
        for(const auto& declaration:plugin_actions) {
            auto fields=object({{"id",declaration.id},{"description",declaration.description}});
            if(declaration.argument) fields.emplace_back("argument",*declaration.argument);
            declarations.emplace_back(json::Value{std::move(fields)});
        }
        payload.emplace_back("plugin_actions",std::move(declarations));
    }
    return encode_event(context,"init",json::Value{std::move(payload)});
}
// Normal is the existing automatic/directed behavior and adds no wire fields. Everyone is admitted only from an
// acknowledged selection; everyone_unconfirmed records a pending or lost acknowledgement so admission can refuse it
// visibly, and it is never encoded.
enum class AudienceIntent : unsigned char { normal, everyone, everyone_unconfirmed };

inline bool player_mood_mode(std::string_view mode) {
    return mode == "STANDARD" || mode == "WHISPER" || mode == "CLOSE" || mode == "SHOUT";
}

// A value copy travels with each admitted turn. Empty key means neutral, even on old peers.
class PlayerMood final {
public:
    [[nodiscard]] const std::string& key() const noexcept { return key_; }
    [[nodiscard]] const std::string& custom() const noexcept { return custom_; }

    [[nodiscard]] bool select(std::string_view key, std::string_view draft = {}) {
        constexpr std::string_view listed[]{"neutral", "happy", "sad", "angry", "fearful", "surprised",
            "disgusted", "calm", "amused", "proud", "grateful", "hopeful", "worried", "ashamed",
            "affectionate", "curious"};
        if (key == "custom") {
            if (draft.size() > 1280 || !json::detail::valid_utf8(draft) || utf8_length(draft) > 320) return false;
            const auto first = draft.find_first_not_of(' ');
            if (first == draft.npos) return false;
            draft = draft.substr(first, draft.find_last_not_of(' ') - first + 1);
            if (utf8_length(draft) > 80) return false;
            // Check Cc, Zl, Zp and Unicode whitespace after UTF-8 validation, without locale rules.
            bool visible = false;
            for (std::size_t i = 0; i < draft.size();) {
                const auto lead = static_cast<unsigned char>(draft[i++]);
                unsigned cp = lead < 128 ? lead : lead & (lead < 224 ? 31U : lead < 240 ? 15U : 7U);
                while (i < draft.size() && (static_cast<unsigned char>(draft[i]) & 0xc0U) == 0x80U)
                    cp = (cp << 6) | (static_cast<unsigned char>(draft[i++]) & 63U);
                if (cp < 32 || (cp >= 127 && cp <= 159) || cp == 0x2028 || cp == 0x2029) return false;
                if (cp != 32 && cp != 0xa0 && cp != 0x1680 && !(cp >= 0x2000 && cp <= 0x200a) &&
                    cp != 0x202f && cp != 0x205f && cp != 0x3000 && cp != 0xfeff) visible = true;
            }
            if (!visible) return false;
        } else if (!draft.empty() || std::ranges::find(listed, key) == std::end(listed)) return false;
        PlayerMood next;
        if (key != "neutral") next.key_ = key;
        next.custom_ = draft;
        *this = std::move(next);
        return true;
    }

private:
    std::string key_, custom_;
};

struct ControlSelection final {
    std::string mode;
    std::uint64_t model_slot{1};
    AudienceIntent audience{AudienceIntent::normal};
    std::uint64_t audience_reset_epoch{};
    std::string model_mode{}; // Named chat mode key or "rotate" (control.chat_modes); empty keeps the model slot.
    PlayerMood mood{};
    // Frozen only for player input. Direct routing omits the group roster while still permitting open Rechat.
    bool direct{};
    std::vector<Identity> rechat_roster;
    std::optional<std::uint64_t> group_revision; // Local admission only, never sent to the server.
    bool private_object{}; // Local admission only: private object NPC turns omit conversation_id and group rosters.
    std::optional<std::string> performer_role{}; // music.performance.v1: live game-thread role ("musician" | "other").
    bool group_roster_selected{}; // True when an explicit manual group roster is active (distinct from followers-only).
};

inline void append_performer_role(json::Value::Object& payload, const EventContext& context,
                                  const std::optional<std::string>& performer_role) {
    if (!performer_role) return;
    if (context.protocol_version != 2 || context.context_sequence == 0 ||
        std::ranges::find(context.capabilities, "music.performance.v1") == context.capabilities.end() ||
        (*performer_role != "musician" && *performer_role != "other")) {
        throw std::invalid_argument{"invalid or unnegotiated performer_role"};
    }
    payload.emplace_back("performer_role", json::Value{*performer_role});
}

// Restrict subsequent speakers independently of the published hearing audience.
inline void append_rechat_roster(json::Value::Object& payload, const EventContext& context, const ControlSelection& selection) {
    if (selection.rechat_roster.empty()) return;
    if (selection.direct || selection.private_object || selection.audience != AudienceIntent::normal || selection.mode == "WHISPER" ||
        selection.rechat_roster.size() > 6 || context.protocol_version != 2 || context.runtime_variant != "flat" ||
        !context.context_sequence || std::ranges::find(context.capabilities, "dialogue.manual_group.v1") == context.capabilities.end())
        throw std::invalid_argument{"invalid conversation group"};
    json::Value::Array roster;
    for (const auto& member : selection.rechat_roster) roster.push_back(identity_value(member));
    payload.emplace_back("rechat_roster", std::move(roster));
}

inline bool valid_control_mode(std::string_view mode) {
    constexpr std::string_view modes[]{"STANDARD", "WHISPER", "CLOSE", "SHOUT", "AUTOCHAT", "NARRATOR", "DIRECTOR", "INJECTION_LOG", "INJECTION_CHAT", "CHEATMODE"};
    return std::ranges::find(modes, mode) != std::end(modes);
}

// Everyone addresses ordinary hearing range only; Whisper/Close privacy and untargeted modes never combine with it.
inline bool everyone_audience_mode(std::string_view mode) { return mode == "STANDARD" || mode == "SHOUT"; }

// Optional negotiated settings are copied at turn admission, never read from a later menu selection.
// Player-input and trigger payloads carry the conversation only when the init negotiated dialogue.conversation.
inline void append_conversation_id(json::Value::Object& payload, const EventContext& context) {
    if (context.conversation_id.empty()) return;
    if (context.protocol_version != 2 || !valid_conversation_id(context.conversation_id) ||
        std::ranges::find(context.capabilities, "dialogue.conversation") == context.capabilities.end() ||
        std::ranges::find(context.capabilities, "dialogue.turn_ownership") == context.capabilities.end())
        throw std::invalid_argument{"conversation id requires the negotiated conversation capability"};
    payload.emplace_back("conversation_id", context.conversation_id);
}
inline void append_control_selection(json::Value::Object& payload, const EventContext& context, const ControlSelection& selection) {
    if (selection.mode.empty() && selection.mood.key().empty() && selection.audience == AudienceIntent::normal && selection.audience_reset_epoch == 0) return;
    if (context.protocol_version != 2 || !valid_control_mode(selection.mode) || selection.model_slot < 1 || selection.model_slot > 4 ||
        std::ranges::find(context.capabilities, "control.menu") == context.capabilities.end())
        throw std::invalid_argument{"invalid or unnegotiated control selection"};
    auto control = object({{"mode", selection.mode}, {"model_slot", selection.model_slot}});
    if (!selection.model_mode.empty()) {
        if (!valid_chat_mode_key(selection.model_mode) || selection.mode == "NARRATOR" ||
            std::ranges::find(context.capabilities, "control.chat_modes") == context.capabilities.end())
            throw std::invalid_argument{"invalid or unnegotiated chat mode"};
        control.emplace_back("model_mode", selection.model_mode);
    }
    if (!selection.mood.key().empty()) {
        if (!player_mood_mode(selection.mode) ||
            std::ranges::find(context.capabilities, "control.player_mood") == context.capabilities.end())
            throw std::invalid_argument{"invalid or unnegotiated player mood"};
        if (selection.mood.key() == "custom") control.emplace_back("player_mood_custom", selection.mood.custom());
        else control.emplace_back("player_mood", selection.mood.key());
    }
    payload.emplace_back("control", json::Value{std::move(control)});
    if (selection.audience == AudienceIntent::normal && selection.audience_reset_epoch == 0) return;
    if (selection.audience != AudienceIntent::everyone || !everyone_audience_mode(selection.mode) || context.context_sequence == 0 ||
        selection.audience_reset_epoch > 9'007'199'254'740'991ULL ||
        std::ranges::find(context.capabilities, "dialogue.everyone") == context.capabilities.end())
        throw std::invalid_argument{"invalid or unnegotiated Everyone audience"};
    // Top-level beside the closed control object, which never gains an audience field.
    payload.emplace_back("audience_intent", json::Value{std::string{"everyone"}});
    payload.emplace_back("audience_reset_epoch", selection.audience_reset_epoch);
}

inline std::string encode_control(const EventContext& context, std::string setting, std::string value) {
    const auto has = [&](std::string_view capability) {
        return std::ranges::find(context.capabilities, capability) != context.capabilities.end();
    };
    const auto valid = (setting == "status" && value.empty()) || (setting == "mode" && valid_control_mode(value)) ||
        (setting == "model_slot" && (value == "1" || value == "2" || value == "3" || value == "4")) ||
        (setting == "audience" && (value == "normal" || value == "everyone") && has("dialogue.everyone")) ||
        (setting == "model_mode" && valid_chat_mode_key(value) && has("control.chat_modes")) ||
        (setting == "ai_quests" && value == "stop_all" && has("control.ai_quests"));
    if (!valid || context.protocol_version != 2 || context.context_sequence != 0 || !has("control.menu"))
        throw std::invalid_argument{"invalid or unnegotiated control request"};
    return encode_event(context, "control", json::Value{object({{"setting", std::move(setting)}, {"value", std::move(value)}})});
}

// Per-turn intent is separate from session capability: only an explicit conversation turn (/talk) may
// select the native route; unmarked text keeps existing action-capable routing.
enum class TextIntent { unmarked, conversation, speech_retarget, suggestion };
// A described Interact action (flat wheel): the text is something the player does, not says. The optional item is
// the chosen inventory row's display name and amount. It rides on the wheel's existing grants (the v2 manifest is full).
struct PlayerAction final {
    std::string item;
    std::uint32_t count{};
};
inline std::string encode_input_text(const EventContext& context, std::string text_value, const ControlSelection& selection = {},
                                     TextIntent intent = TextIntent::unmarked, bool text_origin = false,
                                     const PlayerAction* action = nullptr,
                                     std::optional<std::string> performer_role = std::nullopt) {
    auto payload = object({{"text",std::move(text_value)}});
    if (action) {
        const auto has = [&](std::string_view value) { return std::ranges::find(context.capabilities, value) != context.capabilities.end(); };
        if (context.protocol_version != 2 || context.runtime_variant != "flat" || !context.context_sequence ||
            !has("menu.profile_scene.v1") || !has("action.inventory_observation") || intent != TextIntent::unmarked ||
            !player_mood_mode(selection.mode) || selection.audience != AudienceIntent::normal ||
            action->item.size() > 255 || action->item.contains('\0') || (action->item.empty() != (action->count == 0)) ||
            action->count > 1000000)
            throw std::invalid_argument{"invalid described action"};
        json::Value::Object described;
        if (!action->item.empty()) {
            described.emplace_back("item", action->item);
            described.emplace_back("count", std::uint64_t{action->count});
        }
        payload.emplace_back("player_action", json::Value{std::move(described)});
    }
    if (intent == TextIntent::suggestion) {
        const bool headset = context.runtime_variant == "vr" && context.runtime_version == "1.2.72";
        if (context.protocol_version != 2 || (!headset && context.runtime_variant != "flat") || !context.context_sequence ||
            (headset && !std::ranges::contains(context.capabilities, "control.menu")) ||
            selection.mode != "AUTOCHAT" || selection.audience != AudienceIntent::normal ||
            std::ranges::find(context.capabilities, headset ? "dialogue.vr_suggestions.v1" : "dialogue.suggestions.v1") == context.capabilities.end())
            throw std::invalid_argument{"invalid Auto Chat suggestion"};
        payload.emplace_back("selected_reply", json::Value{true});
    }
    if (text_origin) {
        if (context.protocol_version != 2 || context.runtime_variant != "flat" ||
            std::ranges::find(context.capabilities, "speech.text_origin.v1") == context.capabilities.end() ||
            std::ranges::find(context.capabilities, "speech.name_targeting.v1") == context.capabilities.end())
            throw std::invalid_argument{"invalid text origin grant"};
        payload.emplace_back("text_origin", json::Value{std::string{intent == TextIntent::speech_retarget ? "voice" : "typed"}});
    }
    append_control_selection(payload, context, selection);
    append_rechat_roster(payload, context, selection);
    if (!selection.private_object) append_conversation_id(payload, context);
    if (intent == TextIntent::conversation) {
        // Auto Chat rewrites the player's line server-side; it never borrows the native /talk route.
        if (selection.mode == "AUTOCHAT") throw std::invalid_argument{"conversation intent cannot use Auto Chat"};
        const auto has = [&](std::string_view value) { return std::ranges::find(context.capabilities, value) != context.capabilities.end(); };
        if (context.protocol_version != 2 || context.context_sequence == 0 || !has("dialogue.native_turn") || !has("dialogue.turn_ownership"))
            throw std::invalid_argument{"conversation intent requires a bound native-turn context"};
        payload.emplace_back("intent", json::Value{std::string{"conversation"}});
    }
    append_performer_role(payload, context, performer_role ? performer_role : selection.performer_role);
    return encode_event(context,"input_text",json::Value{std::move(payload)});
}
// name_candidates (speech.name_targeting.v1, flat): two to eight named nearby listeners, sent only when the target came
// from the nearest-NPC fallback, so the server may answer a line that opens with another one's name.
inline std::string encode_input_audio(const EventContext& context, const Media& value, const ControlSelection& selection = {},
                                      const std::vector<Identity>& name_candidates = {},
                                      std::optional<std::string> performer_role = std::nullopt) {
    auto encoded_media = media_value(value);
    auto payload = object({{"media",std::move(encoded_media)}});
    append_control_selection(payload, context, selection);
    append_rechat_roster(payload, context, selection);
    if (!selection.private_object) append_conversation_id(payload, context);
    if (!name_candidates.empty()) {
        if (context.protocol_version != 2 || context.context_sequence == 0 || context.runtime_variant != "flat" ||
            name_candidates.size() < 2 || name_candidates.size() > 8 ||
            std::ranges::find(context.capabilities, "speech.name_targeting.v1") == context.capabilities.end() ||
            std::ranges::any_of(name_candidates, [](const Identity& candidate) { return candidate.display_name.empty(); }))
            throw std::invalid_argument{"invalid or unnegotiated name candidates"};
        json::Value::Array candidates;
        for (const auto& candidate : name_candidates) candidates.push_back(identity_value(candidate));
        payload.emplace_back("name_candidates", json::Value{std::move(candidates)});
    }
    append_performer_role(payload, context, performer_role ? performer_role : selection.performer_role);
    return encode_event(context,"input_audio",json::Value{std::move(payload)});
}

inline std::string encode_visual_capture(
    const EventContext& context,
    std::string capture_id,
    std::string interaction_mode,
    std::string perspective,
    const Media& media,
    const std::optional<WorldState>& world,
    const std::optional<Identity>& subject,
    const std::vector<Identity>& nearby_actors,
    std::string action_id = {}, bool only_if_missing = false) {
    if (perspective == "isolated" && (context.protocol_version != 2 || context.runtime_variant != "flat" ||
        (interaction_mode != "npc_portrait" && interaction_mode != "player_portrait") ||
        !subject || !nearby_actors.empty() ||
        media.content_type != "image/jpeg" || media.size == 0 || media.size > 2U * 1024U * 1024U))
        throw std::invalid_argument{"isolated capture requires a flat v2 NPC or player portrait in JPEG format"};
    if (only_if_missing && (context.protocol_version != 2 || context.runtime_variant != "flat" ||
                            interaction_mode != "npc_portrait" || !subject))
        throw std::invalid_argument{"automatic portraits require a flat v2 subject"};
    if (context.protocol_version == 2 && context.context_sequence == 0)
        throw std::invalid_argument{"visual capture requires an acknowledged snapshot"};
    // Use PipVision (action_describe) alone names the action it answers; v2 only.
    if ((interaction_mode == "action_describe") != !action_id.empty() || (!action_id.empty() && context.protocol_version != 2))
        throw std::invalid_argument{"action_id belongs to a v2 action_describe capture only"};
    json::Value::Array nearby;
    nearby.reserve(nearby_actors.size());
    for (const auto& actor : nearby_actors) nearby.emplace_back(identity_value(actor));
    auto world_value = json::Value{object({
        {"location", world ? world->location : ""},
        {"worldspace", world ? world->worldspace : ""},
        {"cell_form_id", ""},
        {"worldspace_form_id", ""},
        {"weather", world ? world->weather : ""},
        {"interior", world ? world->interior : false},
        {"game_time_ticks", world ? world->game_time_ticks : std::uint64_t{0}},
    })};
    auto root = object({
        {"schema", context.protocol_version == 2 ? "synth.visual_context.capture.v2" : "synth.visual_context.capture.v1"},
        {"protocol_version", context.protocol_version},
        {"session_id", context.session_id},
        {"request_id", context.request_id},
        {"turn_id", context.turn_id},
        {"generation", context.generation},
        {"game", "fo4"},
        {"runtime_variant", context.runtime_variant},
        {"capture_id", std::move(capture_id)},
        {"interaction_mode", std::move(interaction_mode)},
        {"perspective", std::move(perspective)},
        {"media", media_value(media)},
        {"world", std::move(world_value)},
        {"nearby_actors", json::Value{std::move(nearby)}},
        {"visual_type", interaction_mode == "player_portrait" ? "player" : (subject ? "actor" : "scene")},
        {"visual_key", ""},
    });
    if (subject) root.emplace_back("subject", identity_value(*subject));
    if (context.protocol_version == 2) root.emplace_back("context_sequence", context.context_sequence);
    if (only_if_missing) root.emplace_back("only_if_missing", true);
    if (!action_id.empty()) root.emplace_back("action_id", std::move(action_id));
    return json::write(json::Value{std::move(root)}) + "\n";
}
// Bounded, exact native scalars; journal visibility is checked against the owned server context.
inline json::Value quest_events_value(const NativeQuestBatch& batch, std::uint64_t sequence) {
    const auto alnum = [](char c) { return (c >= 'a' && c <= 'z') || (c >= 'A' && c <= 'Z') || (c >= '0' && c <= '9'); };
    if (batch.batch_id.empty() || batch.batch_id.size() > 128 || !alnum(batch.batch_id.front()) ||
        !std::ranges::all_of(batch.batch_id, [&](char c) { return alnum(c) || c == '.' || c == '_' || c == ':' || c == '-'; }) ||
        batch.events.empty() || batch.events.size() > core::QuestEventMailbox::capacity ||
        sequence == 0 || sequence > 9'007'199'254'740'991ULL)
        throw std::invalid_argument{"invalid native quest batch"};
    json::Value::Array events;
    events.reserve(batch.events.size());
    for (const auto& value : batch.events) {
        const auto& plugin = value.origin_plugin;
        if (!value.event.valid() || value.visibility_sequence >= sequence || plugin.size() <= 4 || plugin.size() > 255 ||
            plugin.find_first_of("/\\") != std::string::npos || plugin.find('\0') != std::string::npos ||
            (!plugin.ends_with(".esm") && !plugin.ends_with(".esp") && !plugin.ends_with(".esl")))
            throw std::invalid_argument{"invalid native quest transition"};
        char form_id[11]{};
        std::snprintf(form_id, sizeof(form_id), "0x%08X", value.event.form_id);
        const auto kind = value.event.kind == core::QuestEventKind::stage ? "stage" :
            value.event.kind == core::QuestEventKind::started ? "started" : "stopped";
        events.emplace_back(object({{"kind", kind}, {"form_id", form_id}, {"origin_plugin", plugin},
            {"visibility_sequence", value.visibility_sequence}, {"stage", std::uint64_t{value.event.stage}},
            {"item", std::uint64_t{value.event.item}}, {"failed", value.event.failed}}));
    }
    return json::Value{object({{"batch_id", batch.batch_id}, {"events", std::move(events)}})};
}

// Exact sampled evidence; current context supplies identity, not a fabricated historical scene.
// VR 1.2.72 player events (context.vr_player_events.v1): the same native samples as flat, granted to the headset separately.
inline bool vr_player_events_context(const EventContext& context) {
    return context.protocol_version == 2 && context.runtime_variant == "vr" && context.runtime_version == "1.2.72" &&
        std::ranges::find(context.capabilities, "context.vr_player_events.v1") != context.capabilities.end();
}

inline json::Value player_event_value(const NativePlayerEvent& event, const EventContext& context, const Identity& player) {
    const auto& value = event.transition;
    const auto& before = value.before;
    const auto& after = value.after;
    char form_id[11]{};
    std::snprintf(form_id, sizeof(form_id), "0x%08X", after.form_id);
    const auto interval = std::chrono::duration_cast<std::chrono::milliseconds>(after.observed_at - before.observed_at).count();
    const auto limit = core::RuntimeGeneration::maximum_wire_value;
    const bool vr = vr_player_events_context(context);
    if (context.protocol_version != 2 || (context.runtime_variant != "flat" && !vr) ||
        std::ranges::find(context.capabilities, "context.player_events") == context.capabilities.end() ||
        value.serial == 0 || value.serial > limit || event.age_ms > limit || interval < 1 ||
        static_cast<std::uint64_t>(interval) > limit || before.generation != after.generation ||
        after.generation.value() != context.generation || before.variant != after.variant ||
        after.variant != (vr ? core::RuntimeVariant::vr : core::RuntimeVariant::flat) ||
        before.form_id != after.form_id || before.origin_plugin != after.origin_plugin || before.playthrough_id != after.playthrough_id ||
        player.form_id != form_id || player.origin_plugin != after.origin_plugin || player.playthrough_id != after.playthrough_id ||
        before.level < 1 || after.level < before.level || before.game_time_ticks == 0 ||
        after.game_time_ticks < before.game_time_ticks || after.game_time_ticks > limit ||
        (value.kind == core::PlayerEventKind::level_up ? after.level <= before.level :
         value.kind == core::PlayerEventKind::combat_end ? (!before.in_combat || after.in_combat) :
         value.joined.empty() && value.left.empty()) ||
        (value.kind != core::PlayerEventKind::party_changed && (!value.joined.empty() || !value.left.empty())))
        throw std::invalid_argument{"invalid owned player transition"};
    const auto state = [](const core::PlayerEventSample& sample) {
        return json::Value{object({{"game_time_ticks", sample.game_time_ticks},
            {"level", static_cast<std::uint64_t>(sample.level)}, {"in_combat", sample.in_combat}})};
    };
    auto result = object({{"event_id", "player:" + std::to_string(value.serial)},
        {"kind", value.kind == core::PlayerEventKind::level_up ? "level_up" :
                 value.kind == core::PlayerEventKind::combat_end ? "combat_end" : "party_changed"},
        {"before", state(before)}, {"after", state(after)},
        {"interval_ms", static_cast<std::uint64_t>(interval)}, {"age_ms", event.age_ms}});
    // Party members are copied scene observations of the same playthrough, never the player.
    for (const auto& [field, members] : {std::pair{"joined", &value.joined}, std::pair{"left", &value.left}}) {
        if (members->empty()) continue;
        if (members->size() > core::PlayerEventSampler::party_capacity) throw std::invalid_argument{"invalid party evidence"};
        json::Value::Array list;
        for (const auto& member : *members) {
            char member_id[11]{};
            std::snprintf(member_id, sizeof(member_id), "0x%08X", member.form_id);
            if (member.form_id == 0 || member.form_id == after.form_id || member.origin_plugin.empty() ||
                member.origin_plugin.size() > 260 || member.playthrough_id != after.playthrough_id ||
                member.display_name.empty() || member.display_name.size() > 255 ||
                std::ranges::count(value.joined, member.form_id, &core::PartyMember::form_id) +
                std::ranges::count(value.left, member.form_id, &core::PartyMember::form_id) != 1)
                throw std::invalid_argument{"invalid party evidence"};
            list.emplace_back(object({{"form_id", std::string{member_id}}, {"origin_plugin", member.origin_plugin},
                {"playthrough_id", member.playthrough_id}, {"display_name", member.display_name}}));
        }
        result.emplace_back(field, std::move(list));
    }
    // Participant evidence is copied encounter observation, only under the negotiated companion contract.
    if (!value.participants.empty() &&
        std::ranges::find(context.capabilities, "dialogue.companion_combat_comments") != context.capabilities.end()) {
        if (value.kind != core::PlayerEventKind::combat_end || value.participants.size() > core::PlayerEventSampler::participant_capacity)
            throw std::invalid_argument{"invalid combat participant evidence"};
        json::Value::Array participants;
        for (const auto& participant : value.participants) {
            char participant_id[11]{};
            std::snprintf(participant_id, sizeof(participant_id), "0x%08X", participant.form_id);
            if (participant.form_id == 0 || participant.form_id == after.form_id || participant.origin_plugin.empty() ||
                participant.origin_plugin.size() > 260 || participant.playthrough_id != after.playthrough_id ||
                participant.game_time_ticks == 0 || participant.game_time_ticks > after.game_time_ticks ||
                participant.observed_at > after.observed_at ||
                std::ranges::count(value.participants, participant.form_id, &core::CombatParticipant::form_id) != 1)
                throw std::invalid_argument{"invalid combat participant evidence"};
            participants.emplace_back(object({{"form_id", std::string{participant_id}}, {"origin_plugin", participant.origin_plugin},
                {"playthrough_id", participant.playthrough_id}, {"observed_game_time_ticks", participant.game_time_ticks},
                {"in_combat", true}, {"teammate", true}}));
        }
        result.emplace_back("participants", std::move(participants));
    }
    return json::Value{std::move(result)};
}

// Encode immutable bound evidence; delivery age may advance, but original capture delays and identities cannot.
inline json::Value actor_events_value(const NativeActorBatch& batch,const EventContext& context,const Identity& player) {
    const auto limit=core::RuntimeGeneration::maximum_wire_value;
    if (!batch.capture || !batch.capture->scene || batch.serial==0 || batch.serial>limit || batch.age_ms>limit ||
        batch.capture->events.empty() || batch.capture->events.size()>core::ActorEventMailbox::capacity ||
        context.protocol_version!=2 || context.session_id!=batch.capture->session_id ||
        context.generation!=batch.capture->scene->generation().value() ||
        (batch.capture->scene->variant()==core::RuntimeVariant::vr
            ? context.runtime_variant!="vr" || context.runtime_version!="1.2.72"
            : context.runtime_variant!="flat") ||
        std::ranges::find(context.capabilities,"context.actor_events")==context.capabilities.end())
        throw std::invalid_argument{"invalid owned actor batch"};
    const auto form=[](std::uint32_t id) { char value[11]{};std::snprintf(value,sizeof(value),"0x%08X",id);return std::string{value}; };
    const auto identity=[&](const context::ActorIdentity& actor) {
        return json::Value{object({{"form_id",form(actor.form().form_id())},{"origin_plugin",actor.form().plugin()},
            {"playthrough_id",actor.playthrough().value()}})};
    };
    const auto& owner=batch.capture->scene->player();
    if (player.form_id!=form(owner.form_id()) || player.origin_plugin!=owner.origin_plugin() || player.playthrough_id!=owner.playthrough_id())
        throw std::invalid_argument{"actor batch player mismatch"};
    json::Value::Array events;
    for (const auto& bound:batch.capture->events) {
        const auto& event=bound.evidence;
        const auto delay=std::chrono::duration_cast<std::chrono::milliseconds>(batch.capture->scene->captured_at()-event.observed_at).count();
        const bool death=event.kind==core::ActorEventKind::death;
        const bool resurrected=event.kind==core::ActorEventKind::resurrected;
        if (context.runtime_variant=="vr" && (event.actor==owner.form_id() || (event.actor>>24)==0xFF ||
            (!resurrected && (!death || bound.item || bound.other || event.other_actor || event.base_object ||
                std::ranges::find(context.capabilities,"context.actor_events.observed_death.v1")==context.capabilities.end() ||
                std::ranges::find(context.capabilities,"context.actor_events.resurrected.v1")==context.capabilities.end()))))
            throw std::invalid_argument{"unsupported VR actor event"};
        const bool self_equipment=!death && !resurrected && event.actor==owner.form_id();
        if (!event.valid() || event.observed_at==core::SnapshotClock::time_point{} ||
            event.observed_at>batch.capture->scene->captured_at() || delay<0 || delay>2000 ||
            bound.subject.form().form_id()!=event.actor || bound.subject.playthrough().value()!=owner.playthrough_id() ||
            (bound.player_knowledge!=client::ActorEventKnowledge::unavailable && bound.player_knowledge!=client::ActorEventKnowledge::player_equipment) ||
            (bound.player_knowledge==client::ActorEventKnowledge::player_equipment)!=self_equipment ||
            (bound.other && (bound.other->form().form_id()!=event.other_actor || bound.other->playthrough().value()!=owner.playthrough_id())) ||
            (resurrected ? bound.item.has_value() || bound.other.has_value() ||
                std::ranges::find(context.capabilities,"context.actor_events.resurrected.v1")==context.capabilities.end()
            : death ? bound.item && (!bound.item->valid() || bound.item->form_id!=event.base_object ||
                bound.item->form_type!=client::ActorEventItem::weapon_form_type)
                : (!bound.item || !bound.item->valid() || bound.item->form_id!=event.base_object)))
            throw std::invalid_argument{"invalid bound actor event"};
        json::Value item{nullptr};
        if (bound.item) item=json::Value{object({{"form_id",form(bound.item->form_id)},
            {"origin_plugin",bound.item->origin_plugin},{"display_name",bound.item->name},{"form_type",std::uint64_t{bound.item->form_type}}})};
        events.emplace_back(object({{"kind",death?"death":resurrected?"resurrected":event.kind==core::ActorEventKind::equipped?"equipped":"unequipped"},
            {"actor",identity(bound.subject)},{"other_form_id",event.other_actor?json::Value{form(event.other_actor)}:json::Value{nullptr}},
            {"other_actor",bound.other?identity(*bound.other):json::Value{nullptr}},{"item",std::move(item)},
            {"original_reference",event.original_reference?json::Value{form(event.original_reference)}:json::Value{nullptr}},
            {"unique_id",std::uint64_t{event.unique_id}},{"capture_delay_ms",static_cast<std::uint64_t>(delay)},
            {"player_knowledge",self_equipment?"player_equipment":"unavailable"}}));
    }
    return json::Value{object({{"batch_id","actor:"+std::to_string(batch.serial)},{"age_ms",batch.age_ms},{"events",std::move(events)}})};
}

// Speaker, INFO and text are copied source evidence; witnesses are granted once at first observation
// under the named policy. Neither field is a voice-start, line-of-sight or hearing claim.
inline json::Value observed_dialogue_value(const NativeDialogueObservation& value, const EventContext& context,
                                           const Identity& player) {
    const auto& observed = value.observation;
    if (!observed.valid() || value.age_ms > core::RuntimeGeneration::maximum_wire_value ||
        context.protocol_version != 2 || context.runtime_variant != "flat" ||
        observed.line.speaker.playthrough_id != player.playthrough_id ||
        std::ranges::find(context.capabilities, "context.observed_dialogue") == context.capabilities.end())
        throw std::invalid_argument{"invalid or unnegotiated observed dialogue"};
    const auto form = [](std::uint32_t id) { char text[11]{}; std::snprintf(text, sizeof(text), "0x%08X", id); return std::string{text}; };
    const auto reference = [&](std::uint32_t id, const std::string& plugin) {
        return json::Value{object({{"form_id", form(id)}, {"origin_plugin", plugin}})};
    };
    const auto actor = [&](const core::WitnessIdentity& identity) {
        return identity_value(Identity{form(identity.form_id), identity.origin_plugin, identity.playthrough_id, identity.display_name});
    };
    const auto& evidence = observed.witnesses;
    json::Value::Array witnesses;
    for (const auto& witness : evidence.actors) witnesses.emplace_back(actor(witness));
    auto result = object({
        {"observation_id", "dialogue:" + std::to_string(observed.serial)},
        {"source", "flat_subtitle_selection"},
        {"speaker", actor(observed.line.speaker)},
        {"topic_info", reference(observed.line.topic_info_form_id, observed.line.topic_info_plugin)},
        {"text", observed.line.text},
        {"witnesses", json::Value{object({
            {"basis", std::string{core::EventWitnessSet::basis}},
            {"policy", std::string{core::EventWitnessSet::policy}},
            {"frame", evidence.frame}, {"game_time_ticks", evidence.game_time_ticks}, {"age_ms", value.age_ms},
            {"scene", json::Value{object({
                {"cell", reference(evidence.scene.cell_form_id, evidence.scene.cell_origin_plugin)},
                {"worldspace", evidence.interior ? json::Value{nullptr}
                    : reference(evidence.scene.worldspace_form_id, evidence.scene.worldspace_origin_plugin)}})}},
            {"actors", std::move(witnesses)}})}}});
    if (value.topic_kind) {
        const auto& kind = *value.topic_kind;
        if (std::ranges::find(context.capabilities, "context.dialogue_topic") == context.capabilities.end() ||
            (kind != "combat" && kind != "detection" && kind != "hello" && kind != "scene" && kind != "misc"))
            throw std::invalid_argument{"invalid or unnegotiated dialogue topic"};
        result.emplace_back("topic_kind", kind);
    }
    return json::Value{std::move(result)};
}
// Copied game text for one reading. Title and text are re-bounded on encode so no caller can widen the contract.
inline json::Value reading_event_value(const NativeReadingEvent& value, const EventContext& context, const Identity& player) {
    const auto& reading = value.event;
    // VR 1.2.72: book, magazine, terminal or holotape under context.vr_reading_text.v1, otherwise a title-only magazine.
    const bool vr_text = std::ranges::find(context.capabilities, "context.vr_reading_text.v1") != context.capabilities.end() &&
        (reading.kind == core::ReadingKind::book || reading.kind == core::ReadingKind::magazine ||
         reading.kind == core::ReadingKind::terminal || reading.kind == core::ReadingKind::holotape);
    if (!reading.valid() || value.age_ms > core::RuntimeGeneration::maximum_wire_value ||
        context.protocol_version != 2 || (context.runtime_variant != "flat" && (context.runtime_variant != "vr" || context.runtime_version != "1.2.72" ||
            (!vr_text && (reading.kind != core::ReadingKind::magazine || !reading.text.empty() || std::ranges::find(context.capabilities,
                "context.vr_observations.v1") == context.capabilities.end())))) || player.playthrough_id.empty() ||
        (context.runtime_variant == "flat" && std::ranges::find(context.capabilities, "context.reading_events") == context.capabilities.end()))
        throw std::invalid_argument{"invalid or unnegotiated reading event"};
    char form[11]{};
    std::snprintf(form, sizeof(form), "0x%08X", reading.form_id);
    auto fields = object({
        {"event_id", "reading:" + std::to_string(reading.serial)},
        {"kind", std::string{core::reading_kind_name(reading.kind)}},
        {"title", reading.title},
        {"source", json::Value{object({{"form_id", std::string{form}}, {"origin_plugin", reading.origin_plugin}})}}});
    if (!reading.text.empty()) fields.emplace_back("text", reading.text);
    fields.emplace_back("text_truncated", reading.text_truncated);
    fields.emplace_back("age_ms", value.age_ms);
    return json::Value{std::move(fields)};
}
// The closed context.world_events list. Every event is re-checked on encode so no caller can widen the contract.
inline json::Value world_events_value(const std::vector<NativeWorldEvent>& values, const EventContext& context, const Identity& player) {
    const auto offered = [&](std::string_view cap) {
        return std::ranges::find(context.capabilities, cap) != context.capabilities.end();
    };
    const bool rest = offered("context.vr_observations.v1") && values.size() == 1 &&
        core::vr_rest_event(values.front().event);
    const bool pair = offered("context.world_events") && offered("context.world_events.vr.v1") &&
        offered("context.world_events.activation.v1") && player.form_id == "0x00000014" && player.origin_plugin == "Fallout4.esm";
    const bool vr_detail = pair && offered("context.world_events.vr_detail.v1");
    if (values.empty() || values.size() > core::world_event_capacity || context.protocol_version != 2 ||
        player.playthrough_id.empty() || (context.runtime_variant == "flat" ? !offered("context.world_events") :
            context.runtime_variant != "vr" || context.runtime_version != "1.2.72" || (!rest && !pair)))
        throw std::invalid_argument{"invalid or unnegotiated world events"};
    const bool detail = std::ranges::find(context.capabilities, "context.world_events.detail.v1") != context.capabilities.end();
    const bool detail_v2 = std::ranges::find(context.capabilities, "context.world_events.detail.v2") != context.capabilities.end();
    const bool detail_v3 = std::ranges::find(context.capabilities, "context.world_events.detail.v3") != context.capabilities.end();
    const bool activation = std::ranges::find(context.capabilities, "context.world_events.activation.v1") != context.capabilities.end();
    const bool perk = std::ranges::find(context.capabilities, "context.world_events.perk.v1") != context.capabilities.end();
    const bool illness = std::ranges::find(context.capabilities, "context.world_events.illness.v1") != context.capabilities.end();
    const bool magazine = std::ranges::find(context.capabilities, "context.world_events.magazine.v1") != context.capabilities.end();
    const bool speech = std::ranges::find(context.capabilities, "context.world_events.speech.v1") != context.capabilities.end();
    const bool discovery = std::ranges::find(context.capabilities, "context.world_events.discovery.v1") != context.capabilities.end();
    const bool radstorm = std::ranges::find(context.capabilities, "context.world_events.radstorm.v1") != context.capabilities.end();
    const auto form = [](const core::WorldForm& value) {
        char id[11]{};
        std::snprintf(id, sizeof(id), "0x%08X", value.form_id);
        return object({{"form_id", std::string{id}}, {"origin_plugin", value.origin_plugin}, {"display_name", value.display_name}});
    };
    const auto stacks = [&](const std::vector<core::WorldStack>& list) {
        json::Value::Array result;
        for (const auto& stack : list) {
            auto fields = form(stack.item);
            fields.emplace_back("count", std::uint64_t{stack.count});
            result.emplace_back(json::Value{std::move(fields)});
        }
        return result;
    };
    json::Value::Array events;
    std::vector<std::uint64_t> serials;
    for (const auto& value : values) {
        const auto& event = value.event;
        const bool is_vr_detail = context.runtime_variant == "vr" && vr_detail && core::world_event_vr_detail_kind(event.kind);
        const bool is_vr_discovery = context.runtime_variant == "vr" && pair && discovery &&
            (event.kind == core::WorldEventKind::location_discovered || event.kind == core::WorldEventKind::location_cleared);
        const bool vr_valid = (is_vr_detail || is_vr_discovery)
            ? ((!event.object || (event.object->form_id >> 24) != 0xff) &&
               (event.kind != core::WorldEventKind::item_picked_up || !event.actor))
            : (core::vr_world_event(event) && (!event.actor || event.actor->display_name == player.display_name) &&
                std::ranges::count_if(values, [&](const auto& other) {
                    return !core::world_event_vr_detail_kind(other.event.kind) &&
                        other.event.kind != core::WorldEventKind::location_discovered &&
                        other.event.object && other.event.object->form_id == event.object->form_id;
                }) == 1);
        if (!event.valid() || (context.runtime_variant == "vr" && !rest && !vr_valid) ||
            value.age_ms > core::RuntimeGeneration::maximum_wire_value ||
            std::ranges::find(serials, event.serial) != serials.end() ||
            (core::world_event_detail_kind(event.kind) && !detail && !is_vr_detail && !is_vr_discovery) ||
            (core::world_event_detail_v2_kind(event.kind) && !detail_v2 && !is_vr_detail) ||
            (core::world_event_detail_v3_kind(event.kind) && !detail_v3 && !is_vr_detail) || (core::world_event_activation_kind(event.kind) && !activation) ||
            (core::world_event_perk_kind(event.kind) && !perk && !is_vr_detail) || (core::world_event_illness_kind(event.kind) && !illness && !is_vr_detail) ||
            (core::world_event_magazine_kind(event.kind) && !magazine) || (core::world_event_speech_kind(event.kind) && !speech) ||
            (core::world_event_discovery_kind(event.kind) && !discovery) ||
            (core::world_event_radstorm_kind(event.kind) && (!radstorm || context.runtime_variant != "flat")))
            throw std::invalid_argument{"invalid world event"};
        serials.push_back(event.serial);
        auto fields = object({{"event_id", "world:" + std::to_string(event.serial)},
            {"kind", std::string{core::world_event_kind_name(event.kind)}}});
        if (event.actor) fields.emplace_back("actor", json::Value{form(*event.actor)});
        if (event.object) fields.emplace_back("object", json::Value{form(*event.object)});
        if (event.kind == core::WorldEventKind::item_picked_up) fields.emplace_back("count", std::uint64_t{event.count});
        if (event.kind == core::WorldEventKind::player_perk_gained) fields.emplace_back("rank", std::uint64_t{event.rank});
        if (event.outcome) fields.emplace_back("outcome", std::string{core::world_speech_outcome_name(*event.outcome)});
        if (event.kind == core::WorldEventKind::container_exchange ||
            event.kind == core::WorldEventKind::items_transferred) {
            fields.emplace_back("given", stacks(event.given));
            fields.emplace_back("taken", stacks(event.taken));
            fields.emplace_back("truncated", event.truncated);
            if (event.trade.has_value()) fields.emplace_back("trade", *event.trade);
        }
        if (core::world_event_items_kind(event.kind)) {
            fields.emplace_back("items", stacks(event.items));
            fields.emplace_back("truncated", event.truncated);
        }
        if (event.crime) {
            fields.emplace_back("crime", std::string{core::world_crime_name(*event.crime)});
            json::Value::Array witnesses;
            for (const auto& witness : event.witnesses) witnesses.emplace_back(json::Value{form(witness)});
            fields.emplace_back("witnesses", std::move(witnesses));
        }
        if (event.kind == core::WorldEventKind::fast_travel) {
            fields.emplace_back("game_hours", event.game_hours);
            if (!event.destination.empty()) fields.emplace_back("destination", event.destination);
        }
        if (event.kind == core::WorldEventKind::mod_event) {
            if (!json::detail::valid_utf8(event.text)) throw std::invalid_argument{"invalid world event"};
            fields.emplace_back("source", event.source);
            fields.emplace_back("name", event.name);
            fields.emplace_back("text", event.text);
        }
        fields.emplace_back("age_ms", value.age_ms);
        events.emplace_back(json::Value{std::move(fields)});
    }
    return json::Value{std::move(events)};
}
// Optional nearby load-door exit (context.schema.json $defs/way_out) for the go_through action.
struct WayOut {
    std::string name;
    std::optional<std::pair<std::string, std::string>> door_ref; // {form_id, origin_plugin}
    std::optional<std::string> destination_cell;
    std::optional<std::string> destination_worldspace;
};

// context.settlements.v1 (context.schema.json settlements): one settlement by its name and BGSLocation.
struct SettlementRef {
    std::string name, form_id, origin_plugin;
};
// The workshop ratings of the settlement the player is in, as the workshop menu shows them.
struct SettlementRatings {
    SettlementRef settlement;
    std::uint32_t population{}, happiness{}, food{}, water{}, defense{}, beds{};
};
// The settlements the player owns and, inside one of them, its ratings.
struct Settlements {
    std::vector<SettlementRef> owned;
    std::optional<SettlementRatings> current;
};

// context.merchant_stock.v1 (context.schema.json merchant_stock): one sellable base item in a merchant's chest.
struct MerchantStockItem {
    std::string form_id, origin_plugin, display_name;
    std::uint16_t form_type{};
    std::uint32_t count{}, value{};
};
// Live vendor-chest caps and bounded stock for a merchant present in this turn's scene.
struct MerchantStock {
    Identity actor;
    std::uint32_t caps{};
    std::string observation{"complete"};
    std::vector<MerchantStockItem> items;
};
// context.power_armor_detail.v1: detailed player Power Armor telemetry while wearing Power Armor.
struct PowerArmorDetail {
    std::string observation{"complete"};
    std::optional<std::string> suit_model;
    std::optional<std::string> paint;
    std::optional<std::uint8_t> fusion_core_percent;
    std::optional<std::uint16_t> fusion_cores_carried;
    std::uint8_t equipped_pieces{};
    std::vector<std::string> broken_pieces;
    std::vector<std::string> damaged_pieces;
};
// context.player_stats.v1: real Fallout 4 Pip-Boy career Misc Stat counters.
struct PlayerStats {
    std::string observation{"partial"};
    std::vector<std::pair<std::string, std::uint32_t>> counters;
};

[[nodiscard]] inline json::Value::Object settlement_ref_value(const SettlementRef& place) {
    if (place.name.empty() || place.name.size() > 128 || place.form_id.size() != 10 || !place.form_id.starts_with("0x") ||
        place.form_id == "0x00000000" || place.origin_plugin.size() < 5 || place.origin_plugin.size() > 255 ||
        place.origin_plugin.find_first_of("/\\") != std::string::npos)
        throw std::invalid_argument{"invalid settlement reference"};
    return object({{"name", place.name}, {"location_ref", json::Value{object({
        {"form_id", place.form_id}, {"origin_plugin", place.origin_plugin}})}}});
}

inline std::string encode_context(const EventContext& context, std::string playthrough_id,
                                  std::uint64_t sequence, const Identity& player,
                                  const std::optional<Identity>& target,
                                  const std::vector<Identity>& audience,
                                  const std::vector<ActorState>& actor_states = {},
                                  const std::optional<WorldState>& world = std::nullopt,
                                  const std::vector<QuestState>& active_quests = {},
                                  const std::vector<NearbyItemState>& nearby_items = {},
                                  const std::vector<PointOfInterestState>& points_of_interest = {},
                                  const std::optional<core::SavedContext>& loaded_context = std::nullopt,
                                  std::string active_quests_observation = {},
                                  std::string nearby_items_observation = {},
                                  std::string points_of_interest_observation = {},
                                  std::string audience_observation = {},
                                  const std::optional<NativeQuestBatch>& quest_events = std::nullopt,
                                  const std::optional<NativePlayerEvent>& player_event = std::nullopt,
                                  const std::optional<NativeActorBatch>& actor_events = std::nullopt,
                                  const std::optional<NativeDialogueObservation>& observed_dialogue = std::nullopt,
                                  const std::optional<NativeReadingEvent>& reading_event = std::nullopt,
                                  const std::vector<NativeWorldEvent>& world_events = {},
                                  const std::optional<ScheduleArrival>& schedule_arrival = std::nullopt,
                                  const std::vector<WayOut>& ways_out = {},
                                  std::optional<bool> group_roster_selected = std::nullopt,
                                  const std::optional<Settlements>& settlements = std::nullopt,
                                  const std::optional<MerchantStock>& merchant_stock = std::nullopt,
                                  const std::vector<core::FactionStanding>& standalone_player_standing = {},
                                  const std::optional<PowerArmorDetail>& power_armor_detail = std::nullopt,
                                  const std::optional<PlayerStats>& player_stats = std::nullopt) {
    if (schedule_arrival &&(context.protocol_version != 2 || context.runtime_variant != "flat" ||
        std::ranges::find(context.capabilities, "npc.schedules") == context.capabilities.end() ||
        !schedule_arrival->schedule_id.starts_with("npc-schedule-") || schedule_arrival->schedule_id.size() > 29 ||
        schedule_arrival->revision < 1 || schedule_arrival->day > 100000))
        throw std::invalid_argument{"invalid or unnegotiated schedule arrival"};
    if (quest_events) {
        const bool vr = context.runtime_variant == "vr" && context.runtime_version == "1.2.72";
        const auto capability = vr ? "context.vr_quest_stage.v1" : "context.quest_events";
        if (context.protocol_version != 2 || (!vr && context.runtime_variant != "flat") ||
            std::ranges::find(context.capabilities, capability) == context.capabilities.end())
            throw std::invalid_argument{"native quest batches require negotiated v2 capability"};
        if (vr && (quest_events->events.size() != 1 || quest_events->events.front().visibility_sequence ||
            quest_events->events.front().event.kind != core::QuestEventKind::stage))
            throw std::invalid_argument{"VR requires one currently witnessed stage"};
        if (vr) {
            const auto& record = quest_events->events.front();
            char id[11]{};
            std::snprintf(id, sizeof(id), "0x%08X", record.event.form_id);
            const auto witness = std::ranges::find(active_quests, id, &QuestState::form_id);
            if (player.form_id != "0x00000014" || player.origin_plugin != "Fallout4.esm" ||
                player.playthrough_id != playthrough_id || record.event.form_id >> 24 == 0xff ||
                std::ranges::count(active_quests, id, &QuestState::form_id) != 1 ||
                active_quests_observation != "partial" || witness == active_quests.end() ||
                witness->origin_plugin != record.origin_plugin || witness->current_stage != record.event.stage ||
                witness->objectives_observation != "partial" || (!witness->active_objectives || (!witness->vr_journal && witness->active_objectives != 1)) ||
                !witness->objectives.empty() || witness->tracked.has_value())
                throw std::invalid_argument{"VR quest visibility unproven"};
        }
    }
    if (!audience_observation.empty() && audience_observation != "complete" && audience_observation != "partial" &&
        (audience_observation != "unavailable" || !audience.empty()))
        throw std::invalid_argument{"invalid audience observation"};
    if (loaded_context && (context.protocol_version != 2 || !core::valid_saved_context(*loaded_context)
        || loaded_context->playthrough_id != playthrough_id
        || std::ranges::find(context.capabilities, "context.saved_anchor") == context.capabilities.end()))
        throw std::invalid_argument{"invalid or unnegotiated loaded context"};
    const bool typed = std::ranges::find(context.capabilities, "identity.runtime_actors") != context.capabilities.end();
    json::Value::Array actors; for(const auto& actor:audience) actors.emplace_back(context_identity_value(actor, typed));
    const bool journal_player = player.form_id == "0x00000014" && player.origin_plugin == "Fallout4.esm" &&
        player.playthrough_id == playthrough_id;
    const std::string context_playthrough_id = playthrough_id;
    auto payload=object({{"playthrough_id",std::move(playthrough_id)},{"snapshot_sequence",sequence},
        {"player",identity_value(player)},{"audience",std::move(actors)}});
    if(target) payload.emplace_back("target",context_identity_value(*target, typed));
    if (quest_events) payload.emplace_back("quest_events", quest_events_value(*quest_events, sequence));
    if (actor_events) payload.emplace_back("actor_events",actor_events_value(*actor_events,context,player));
    if (player_event) payload.emplace_back("player_event", player_event_value(*player_event, context, player));
    if (observed_dialogue) payload.emplace_back("observed_dialogue", observed_dialogue_value(*observed_dialogue, context, player));
    if (reading_event) payload.emplace_back("reading_event", reading_event_value(*reading_event, context, player));
    if (!world_events.empty()) payload.emplace_back("world_events", world_events_value(world_events, context, player));
    if (schedule_arrival) payload.emplace_back("schedule_arrival", json::Value{object({
        {"schedule_id", schedule_arrival->schedule_id}, {"revision", schedule_arrival->revision},
        {"day", static_cast<std::uint64_t>(schedule_arrival->day)}})});
    if (loaded_context) payload.emplace_back("loaded_context", json::Value{object({
        {"playthrough_id", loaded_context->playthrough_id}, {"session_id", loaded_context->session_id},
        {"generation", loaded_context->generation}, {"context_sequence", loaded_context->context_sequence}})});
    if (!ways_out.empty()) {
        if (context.protocol_version != 2 || context.runtime_variant != "flat" || ways_out.size() > 12)
            throw std::invalid_argument{"invalid ways_out list"};
        json::Value::Array exits;
        for (const auto& exit : ways_out) {
            if (exit.name.empty() || exit.name.size() > 128)
                throw std::invalid_argument{"invalid way_out name"};
            auto entry = object({{"name", exit.name}});
            if (exit.door_ref) {
                const auto& [fid, plug] = *exit.door_ref;
                if (fid.size() != 10 || !fid.starts_with("0x") || fid == "0x00000000" || plug.empty() || plug.size() > 255)
                    throw std::invalid_argument{"invalid way_out door_ref"};
                entry.emplace_back("door_ref", json::Value{object({{"form_id", fid}, {"origin_plugin", plug}})});
            }
            if (exit.destination_cell) {
                if (exit.destination_cell->empty() || exit.destination_cell->size() > 128)
                    throw std::invalid_argument{"invalid way_out destination_cell"};
                entry.emplace_back("destination_cell", *exit.destination_cell);
            }
            if (exit.destination_worldspace) {
                if (exit.destination_worldspace->empty() || exit.destination_worldspace->size() > 128)
                    throw std::invalid_argument{"invalid way_out destination_worldspace"};
                entry.emplace_back("destination_worldspace", *exit.destination_worldspace);
            }
            exits.emplace_back(json::Value{std::move(entry)});
        }
        payload.emplace_back("ways_out", std::move(exits));
    }
    if (group_roster_selected.has_value()) {
        if (context.protocol_version != 2) throw std::invalid_argument{"group_roster_selected requires v2"};
        payload.emplace_back("group_roster_selected", *group_roster_selected);
    }
    const auto* standing_rows = !standalone_player_standing.empty() ? &standalone_player_standing
        : (world && !world->player_standing.empty() ? &world->player_standing : nullptr);
    if (standing_rows) {
        const auto& rows = *standing_rows;
        const bool flat = context.runtime_variant == "flat";
        if (context.protocol_version != 2 || (!flat && context.runtime_variant != "vr") || rows.size() > 4 ||
            std::ranges::find(context.capabilities, "context.player_standing.v1") == context.capabilities.end())
            throw std::invalid_argument{"invalid or unnegotiated player standing"};
        json::Value::Array factions;
        bool complete = rows.size() == 4;
        for (const auto& row : rows) {
            const auto name = core::standing_faction_name(row.faction);
            if (name.empty() || std::ranges::count(rows, row.faction, &core::FactionStanding::faction) != 1 ||
                (row.member && !flat) || (row.rank && (row.faction != core::StandingFaction::brotherhood_of_steel || *row.rank > 15)))
                throw std::invalid_argument{"invalid player standing"};
            auto fields = object({{"faction", std::string{name}}});
            if (row.member) fields.emplace_back("member", *row.member);
            else complete = false;
            if (row.rank) fields.emplace_back("rank", std::uint64_t{*row.rank});
            fields.emplace_back("hostile", row.hostile);
            factions.emplace_back(json::Value{std::move(fields)});
        }
        payload.emplace_back("player_standing", json::Value{object({
            {"observation", std::string{complete ? "complete" : "partial"}}, {"factions", std::move(factions)}})});
    }
    if (merchant_stock) {
        const bool flat = context.runtime_variant == "flat";
        if (context.protocol_version != 2 || (!flat && context.runtime_variant != "vr") ||
            std::ranges::find(context.capabilities, "context.merchant_stock.v1") == context.capabilities.end())
            throw std::invalid_argument{"merchant_stock requires the negotiated context.merchant_stock.v1 capability"};
        const auto ascii_same = [](std::string_view a, std::string_view b) {
            return a.size() == b.size() && std::ranges::equal(a, b, [](unsigned char x, unsigned char y) {
                return (x >= 'A' && x <= 'Z' ? x + 32 : x) == (y >= 'A' && y <= 'Z' ? y + 32 : y);
            });
        };
        const auto valid_hex_id = [](const std::string& id) {
            if (id.size() != 10 || !id.starts_with("0x") || id == "0x00000000") return false;
            return std::ranges::all_of(id.begin() + 2, id.end(), [](unsigned char ch) {
                return (ch >= '0' && ch <= '9') || (ch >= 'A' && ch <= 'F') || (ch >= 'a' && ch <= 'f');
            });
        };
        const auto valid_plugin_name = [&](const std::string& plugin) {
            if (plugin.size() < 5 || plugin.size() > 255 || plugin.find_first_of("/\\") != std::string::npos) return false;
            const auto suffix = std::string_view{plugin}.substr(plugin.size() - 4);
            return ascii_same(suffix, ".esm") || ascii_same(suffix, ".esp") || ascii_same(suffix, ".esl");
        };
        const auto& ms = *merchant_stock;
        if (!valid_hex_id(ms.actor.form_id) || !valid_plugin_name(ms.actor.origin_plugin) ||
            ms.actor.playthrough_id != context_playthrough_id || ms.actor.display_name.empty() ||
            ms.actor.display_name.size() > 255 || ms.caps > 10'000'000U ||
            (ms.observation != "complete" && ms.observation != "partial") || ms.items.size() > 24)
            throw std::invalid_argument{"invalid merchant_stock"};
        const auto actor_matches = [&](const Identity& id) {
            return ascii_same(id.form_id, ms.actor.form_id) &&
                   ascii_same(id.origin_plugin, ms.actor.origin_plugin) &&
                   id.playthrough_id == ms.actor.playthrough_id;
        };
        const bool present = std::ranges::any_of(audience, actor_matches) ||
            std::ranges::any_of(actor_states, [&](const ActorState& s) { return actor_matches(s.actor); });
        if (!present) throw std::invalid_argument{"merchant_stock actor is not present in scene"};
        json::Value::Array stock_items;
        stock_items.reserve(ms.items.size());
        for (std::size_t i = 0; i < ms.items.size(); ++i) {
            const auto& item = ms.items[i];
            if (!valid_hex_id(item.form_id) || !valid_plugin_name(item.origin_plugin) ||
                (ascii_same(item.form_id, "0x0000000F") && ascii_same(item.origin_plugin, "Fallout4.esm")) ||
                item.display_name.empty() || item.display_name.size() > 128 ||
                item.form_type < 1 || item.form_type > 255 ||
                item.count < 1 || item.count > 99'999U || item.value > 1'000'000U)
                throw std::invalid_argument{"invalid merchant_stock item"};
            for (std::size_t prev = 0; prev < i; ++prev) {
                if (ascii_same(ms.items[prev].form_id, item.form_id) &&
                    ascii_same(ms.items[prev].origin_plugin, item.origin_plugin))
                    throw std::invalid_argument{"duplicate merchant_stock item"};
            }
            stock_items.emplace_back(json::Value{object({
                {"form_id", item.form_id},
                {"origin_plugin", item.origin_plugin},
                {"display_name", item.display_name},
                {"form_type", std::uint64_t{item.form_type}},
                {"count", std::uint64_t{item.count}},
                {"value", std::uint64_t{item.value}}})});
        }
        payload.emplace_back("merchant_stock", json::Value{object({
            {"actor", identity_value(ms.actor)},
            {"caps", std::uint64_t{ms.caps}},
            {"observation", ms.observation},
            {"items", std::move(stock_items)}})});
    }
    if (power_armor_detail) {
        if (context.protocol_version != 2 ||
            std::ranges::find(context.capabilities, "context.power_armor_detail.v1") == context.capabilities.end())
            throw std::invalid_argument{"power_armor_detail requires the negotiated context.power_armor_detail.v1 capability"};
        const auto& pa = *power_armor_detail;
        if ((pa.observation != "complete" && pa.observation != "partial") ||
            (pa.suit_model && (pa.suit_model->empty() || pa.suit_model->size() > 64)) ||
            (pa.paint && (pa.paint->empty() || pa.paint->size() > 64)) ||
            (pa.fusion_core_percent && *pa.fusion_core_percent > 100U) ||
            (pa.fusion_cores_carried && *pa.fusion_cores_carried > 9999U) ||
            pa.equipped_pieces > 6U || pa.broken_pieces.size() > 6U || pa.damaged_pieces.size() > 6U ||
            pa.equipped_pieces + pa.broken_pieces.size() > 6U ||
            pa.damaged_pieces.size() > pa.equipped_pieces)
            throw std::invalid_argument{"invalid power_armor_detail"};
        json::Value::Array broken_json;
        broken_json.reserve(pa.broken_pieces.size());
        for (std::size_t i = 0; i < pa.broken_pieces.size(); ++i) {
            if (!core::is_valid_power_armor_slot(pa.broken_pieces[i]))
                throw std::invalid_argument{"invalid power_armor_detail broken slot"};
            for (std::size_t prev = 0; prev < i; ++prev)
                if (pa.broken_pieces[prev] == pa.broken_pieces[i])
                    throw std::invalid_argument{"duplicate power_armor_detail broken slot"};
            broken_json.emplace_back(pa.broken_pieces[i]);
        }
        json::Value::Array damaged_json;
        damaged_json.reserve(pa.damaged_pieces.size());
        for (std::size_t i = 0; i < pa.damaged_pieces.size(); ++i) {
            if (!core::is_valid_power_armor_slot(pa.damaged_pieces[i]))
                throw std::invalid_argument{"invalid power_armor_detail damaged slot"};
            for (std::size_t prev = 0; prev < i; ++prev)
                if (pa.damaged_pieces[prev] == pa.damaged_pieces[i])
                    throw std::invalid_argument{"duplicate power_armor_detail damaged slot"};
            if (std::ranges::find(pa.broken_pieces, pa.damaged_pieces[i]) != pa.broken_pieces.end())
                throw std::invalid_argument{"overlapping power_armor_detail broken and damaged slot"};
            damaged_json.emplace_back(pa.damaged_pieces[i]);
        }
        auto pa_obj = object({{"observation", pa.observation}});
        if (pa.suit_model) pa_obj.emplace_back("suit_model", *pa.suit_model);
        if (pa.paint) pa_obj.emplace_back("paint", *pa.paint);
        if (pa.fusion_core_percent) pa_obj.emplace_back("fusion_core_percent", std::uint64_t{*pa.fusion_core_percent});
        if (pa.fusion_cores_carried) pa_obj.emplace_back("fusion_cores_carried", std::uint64_t{*pa.fusion_cores_carried});
        pa_obj.emplace_back("equipped_pieces", std::uint64_t{pa.equipped_pieces});
        pa_obj.emplace_back("broken_pieces", json::Value{std::move(broken_json)});
        pa_obj.emplace_back("damaged_pieces", json::Value{std::move(damaged_json)});
        payload.emplace_back("power_armor_detail", json::Value{std::move(pa_obj)});
    }
    if (player_stats) {
        if (context.protocol_version != 2 ||
            std::ranges::find(context.capabilities, "context.player_stats.v1") == context.capabilities.end())
            throw std::invalid_argument{"player_stats requires the negotiated context.player_stats.v1 capability"};
        const auto& ps = *player_stats;
        if ((ps.observation != "complete" && ps.observation != "partial") ||
            ps.counters.size() > core::PlayerStatsLimits::max_counters ||
            (ps.observation == "complete" && ps.counters.empty()))
            throw std::invalid_argument{"invalid player_stats"};
        json::Value::Object counters_obj;
        counters_obj.reserve(ps.counters.size());
        for (std::size_t i = 0; i < ps.counters.size(); ++i) {
            const auto& [key, val] = ps.counters[i];
            if (!core::is_valid_player_stat_key(key) || val > core::PlayerStatsLimits::max_counter_value)
                throw std::invalid_argument{"invalid player_stats counter"};
            for (std::size_t prev = 0; prev < i; ++prev)
                if (ps.counters[prev].first == key)
                    throw std::invalid_argument{"duplicate player_stats counter"};
            counters_obj.emplace_back(key, std::uint64_t{val});
        }
        payload.emplace_back("player_stats", json::Value{object({
            {"observation", ps.observation},
            {"counters", json::Value{std::move(counters_obj)}}})});
    }
    if (settlements) {
        if (context.protocol_version != 2 || settlements->owned.size() > 64 ||
            std::ranges::find(context.capabilities, "context.settlements.v1") == context.capabilities.end())
            throw std::invalid_argument{"settlements require the negotiated context.settlements.v1 capability"};
        json::Value::Array owned;
        for (const auto& place : settlements->owned) owned.emplace_back(json::Value{settlement_ref_value(place)});
        auto block = object({{"owned", std::move(owned)}});
        if (const auto& here = settlements->current) {
            if (here->population > 1000 || here->happiness > 100 || here->food > 10000 || here->water > 10000 ||
                here->defense > 10000 || here->beds > 1000)
                throw std::invalid_argument{"invalid settlement ratings"};
            auto current = settlement_ref_value(here->settlement);
            for (const auto& [key, value] : {std::pair{"population", here->population}, {"happiness", here->happiness},
                     {"food", here->food}, {"water", here->water}, {"defense", here->defense}, {"beds", here->beds}})
                current.emplace_back(key, static_cast<std::uint64_t>(value));
            block.emplace_back("current", json::Value{std::move(current)});
        }
        payload.emplace_back("settlements", json::Value{std::move(block)});
    }
    if(!actor_states.empty()) {
        if (actor_states.size() > 16) throw std::invalid_argument{"too many context actor states"};
        json::Value::Array states;
        // VR 1.2.72 takes the same 512-row extension as flat.
        const std::size_t inventory_limit = context.protocol_version == 2 && (context.runtime_variant == "flat" ||
            (context.runtime_variant == "vr" && context.runtime_version == "1.2.72")) &&
            std::ranges::find(context.capabilities, "context.inventory_512") != context.capabilities.end() ? 512 : 32;
        for(const auto& state:actor_states) {
            if (state.wait_held && (context.protocol_version!=2 || (context.runtime_variant!="flat" &&
                (context.runtime_variant!="vr" || context.runtime_version!="1.2.72" ||
                 !std::ranges::all_of(std::array{"dialogue.turn_ownership","dialogue.native_turn","action.order_verified",
                     "action.vr_wait_verified.v1","action.wait_here","action.release_wait"},[&](std::string_view capability) {
                         return std::ranges::find(context.capabilities,capability)!=context.capabilities.end();
                     }))) ||
                std::ranges::find(context.capabilities,context.runtime_variant=="vr" ? "context.vr_wait_state.v1" : "context.wait_state")==context.capabilities.end()))
                throw std::invalid_argument{"explicit wait state capability was not negotiated"};
            if (state.inventory.size() > inventory_limit)
                throw std::invalid_argument{"inventory exceeds context capability limit"};
            if (std::ranges::any_of(state.inventory, [](const auto& item) { return !item.mod_form_ids.empty(); }) &&
                (context.protocol_version != 2 || context.runtime_variant != "flat" ||
                 std::ranges::find(context.capabilities, "context.item_effects.v1") == context.capabilities.end() ||
                 std::ranges::any_of(state.inventory, [](const auto& item) {
                     return !item.mod_form_ids.empty() && (!item.equipped || (item.form_type != 29 && item.form_type != 43) ||
                         item.mod_form_ids.size() > 32);
                 })))
                throw std::invalid_argument{"fitted mod FormIDs require the negotiated item effects capability"};
            if (state.combat_target && (context.protocol_version != 2 ||
                std::ranges::find(context.capabilities, "context.combat_targets") == context.capabilities.end()))
                throw std::invalid_argument{"combat target capability was not negotiated"};
            if (state.actor_condition && (context.protocol_version!=2 ||
                std::ranges::find(context.capabilities,"context.actor_condition")==context.capabilities.end()))
                throw std::invalid_argument{"actor condition requires negotiated v2 capability"};
            if (state.actor_condition && state.actor_condition->survival &&
                std::ranges::find(context.capabilities,"context.actor_condition.survival.v1")==context.capabilities.end())
                throw std::invalid_argument{"survival needs require negotiated v2 capability"};
            if (state.actor_stats && (context.protocol_version!=2 ||
                std::ranges::find(context.capabilities,"context.actor_stats")==context.capabilities.end()))
                throw std::invalid_argument{"actor stats require negotiated v2 capability"};
            // VR 1.2.72 lists its own token with the flat ones ([VRContext] CombatAwareness).
            const bool combat_lane=context.runtime_variant=="flat" || (context.runtime_variant=="vr" &&
                context.runtime_version=="1.2.72" &&
                std::ranges::find(context.capabilities,"context.vr_combat_awareness.v1")!=context.capabilities.end());
            if (state.combat_contacts && (context.protocol_version!=2 || !combat_lane ||
                std::ranges::find(context.capabilities,"context.combat_contacts")==context.capabilities.end() ||
                std::ranges::find(context.capabilities,"context.combat_targets")==context.capabilities.end() ||
                std::ranges::find(context.capabilities,"dialogue.turn_ownership")==context.capabilities.end()))
                throw std::invalid_argument{"combat contacts capability was not negotiated"};
            if (state.enemy_awareness && (context.protocol_version!=2 || !combat_lane ||
                std::ranges::find(context.capabilities,"context.enemy_awareness")==context.capabilities.end() ||
                std::ranges::find(context.capabilities,"context.combat_targets")==context.capabilities.end() ||
                std::ranges::find(context.capabilities,"dialogue.turn_ownership")==context.capabilities.end()))
                throw std::invalid_argument{"enemy awareness capability was not negotiated"};
            if (state.combat_contacts) for (const auto& contact:*state.combat_contacts) {
                const auto& expected=contact.target.form_id==state.actor.form_id ? state.actor : player;
                if (contact.target.form_id!=expected.form_id || contact.target.origin_plugin!=expected.origin_plugin ||
                    contact.target.playthrough_id!=expected.playthrough_id)
                    throw std::invalid_argument{"combat contact target is outside this frame"};
            }
            states.emplace_back(actor_state_value(state));
        }
        payload.emplace_back("actor_states",std::move(states));
    }
    if(world) payload.emplace_back("world",world_state_value(*world, context.protocol_version == 2 &&
        std::ranges::find(context.capabilities, "dialogue.rechat.scene") != context.capabilities.end(),
        context.protocol_version == 2 && (context.runtime_variant == "flat" ||
            (context.runtime_variant == "vr" && context.runtime_version == "1.2.72")) &&
        std::ranges::find(context.capabilities, "context.location_identity") != context.capabilities.end(),
        std::ranges::find(context.capabilities, "context.location_ancestry") != context.capabilities.end(),
        context.protocol_version == 2 && context.runtime_variant == "flat" &&
        std::ranges::find(context.capabilities, "context.world_events.radstorm.v1") != context.capabilities.end()));
    json::Value::Array quests;
    const bool tracking = context.protocol_version == 2 && context.runtime_variant == "flat" &&
        std::ranges::find(context.capabilities, "context.quest_tracking") != context.capabilities.end();
    for (const auto& quest : active_quests) {
        if (quest.vr_journal) {
            const auto& rows = quest.vr_journal->rows;
            if (context.protocol_version != 2 || context.runtime_variant != "vr" || context.runtime_version != "1.2.72" ||
                std::ranges::find(context.capabilities, "context.vr_journal.v1") == context.capabilities.end() ||
                std::ranges::find(context.capabilities, "context.vr_quest_stage.v1") == context.capabilities.end() ||
                !journal_player || active_quests_observation != "partial" || quest.objectives_observation != "partial" ||
                !quest.objectives.empty() || quest.tracked || rows.empty() || rows.size() > 8 ||
                (rows.size() > 4 && std::ranges::find(context.capabilities, "context.vr_journal.v2") == context.capabilities.end()) ||
                quest.form_id.starts_with("0xFF") || quest.form_id.starts_with("0xff"))
                throw std::invalid_argument{"VR journal requires a partial player observation"};
            std::uint64_t displayed{};
            for (const auto& [index, state] : rows) {
                if (std::ranges::count(rows, index, &std::pair<std::uint16_t, std::string>::first) != 1 ||
                    (state != "displayed" && state != "completed" && state != "failed"))
                    throw std::invalid_argument{"invalid VR objective"};
                if (state == "displayed") ++displayed;
            }
            if (displayed != quest.active_objectives) throw std::invalid_argument{"VR objective count mismatch"};
        }
        quests.emplace_back(quest_state_value(quest, tracking));
    }
    payload.emplace_back("active_quests",std::move(quests));
    if (!active_quests_observation.empty()) payload.emplace_back("active_quests_observation",std::move(active_quests_observation));
    if (!nearby_items_observation.empty()) payload.emplace_back("nearby_items_observation",std::move(nearby_items_observation));
    if (!points_of_interest_observation.empty()) payload.emplace_back("points_of_interest_observation",std::move(points_of_interest_observation));
    if (!audience_observation.empty()) payload.emplace_back("audience_observation",std::move(audience_observation));
    json::Value::Array items;
    for(const auto& item:nearby_items) items.emplace_back(nearby_item_value(item));
    payload.emplace_back("nearby_items",std::move(items));
    json::Value::Array pois;
    for(const auto& poi:points_of_interest) pois.emplace_back(point_of_interest_value(poi));
    payload.emplace_back("points_of_interest",std::move(pois));
    return encode_event(context,"context",json::Value{std::move(payload)});
}
inline std::string encode_activate(const EventContext& context, const Identity& actor,
                                   std::string source) {
    if (source == "manual_off") {
        if (context.protocol_version != 2 || context.context_sequence < 1 ||
            std::ranges::find(context.capabilities, "agents.deactivate.v1") == context.capabilities.end())
            throw std::invalid_argument{"manual_off requires v2 bound context with agents.deactivate.v1"};
    } else if (source != "manual" && source != "automatic") {
        throw std::invalid_argument{"invalid activation source"};
    }
    return encode_event(context,"activate",json::Value{object({
        {"actor",identity_value(actor)}, {"source",std::move(source)}})});
}
// Exact emitted response provenance travels with a queued continuation, never a mutable speaker name.
struct RechatParent final {
    std::string request_id;
    std::string line_id;
    std::optional<std::uint64_t> scene_context_sequence;
};

inline std::string encode_trigger(const EventContext& context, std::string kind,
                                  const Identity& actor,
                                  std::optional<std::uint64_t> game_time_ticks = std::nullopt,
                                  std::optional<std::string> instruction = std::nullopt,
                                  std::optional<std::string> text = std::nullopt,
                                  std::optional<std::string> capture_id = std::nullopt,
                                  std::optional<std::uint64_t> previous_context_sequence = std::nullopt,
                                  std::optional<std::uint64_t> player_event_serial = std::nullopt,
                                  std::optional<RechatParent> rechat_parent = std::nullopt,
                                  const std::vector<Identity>& candidates = {},
                                  std::optional<std::string> performer_role = std::nullopt) {
    const bool owned_rechat = context.protocol_version == 2 &&
        std::ranges::find(context.capabilities, "dialogue.rechat.ownership") != context.capabilities.end();
    const bool scene_rechat = std::ranges::find(context.capabilities, "dialogue.rechat.scene") != context.capabilities.end();
    if (scene_rechat && !owned_rechat)
        throw std::invalid_argument{"fresh rechat scene requires parent ownership"};
    if ((rechat_parent && rechat_parent->scene_context_sequence) || (scene_rechat && kind == "rechat")) {
        if (!scene_rechat || !rechat_parent || !rechat_parent->scene_context_sequence ||
            *rechat_parent->scene_context_sequence <= context.context_sequence ||
            *rechat_parent->scene_context_sequence > core::RuntimeGeneration::maximum_wire_value)
            throw std::invalid_argument{"fresh rechat scene must advance the immutable parent context"};
    }
    if (rechat_parent || (owned_rechat && kind == "rechat")) {
        const auto valid_parent_id = [](const std::string& id) {
            const auto alnum = [](unsigned char c) {
                return (c >= 'A' && c <= 'Z') || (c >= 'a' && c <= 'z') || (c >= '0' && c <= '9');
            };
            return !id.empty() && id.size() <= 128 && alnum(id.front()) &&
                std::ranges::all_of(id, [&](unsigned char c) { return alnum(c) || c == '.' || c == '_' || c == ':' || c == '-'; });
        };
        if (!owned_rechat || kind != "rechat" || !rechat_parent || context.context_sequence == 0 ||
            std::ranges::find(context.capabilities, "dialogue.turn_ownership") == context.capabilities.end() ||
            !valid_parent_id(rechat_parent->request_id) || !valid_parent_id(rechat_parent->line_id) ||
            rechat_parent->request_id == context.request_id)
            throw std::invalid_argument{"rechat requires an exact native parent response"};
    }
    if (kind == "player_reaction" || kind == "companion_combat_comment") {
        if (context.protocol_version != 2 || (context.runtime_variant != "flat" && !vr_player_events_context(context)) ||
            instruction || text || capture_id || game_time_ticks ||
            !player_event_serial || *player_event_serial == 0 || *player_event_serial > core::RuntimeGeneration::maximum_wire_value ||
            std::ranges::find(context.capabilities, "context.player_events") == context.capabilities.end() ||
            std::ranges::find(context.capabilities, "dialogue.player_reactions") == context.capabilities.end() ||
            (kind == "companion_combat_comment" &&
             std::ranges::find(context.capabilities, "dialogue.companion_combat_comments") == context.capabilities.end()))
            throw std::invalid_argument{"player reaction requires owned flat event evidence"};
    } else if (kind == "world_reaction") {
        // player_event_serial carries the world event's serial here. VR offers its world events under context.world_events.vr.v1.
        const bool vr_world = context.runtime_variant == "vr" && context.runtime_version == "1.2.72" &&
            std::ranges::find(context.capabilities, "context.world_events.vr.v1") != context.capabilities.end();
        if (context.protocol_version != 2 || (context.runtime_variant != "flat" && !vr_world) ||
            instruction || text || capture_id || game_time_ticks ||
            !player_event_serial || *player_event_serial == 0 || *player_event_serial > core::RuntimeGeneration::maximum_wire_value ||
            candidates.empty() || std::ranges::find(context.capabilities, "context.world_events") == context.capabilities.end())
            throw std::invalid_argument{"world reaction requires an owned flat world event"};
    } else if (kind == "overheard_reaction") {
        // player_event_serial carries the later overheard line's observation serial here.
        if (context.protocol_version != 2 || context.runtime_variant != "flat" || instruction || text || capture_id || game_time_ticks ||
            !player_event_serial || *player_event_serial == 0 || *player_event_serial > core::RuntimeGeneration::maximum_wire_value ||
            candidates.empty() || std::ranges::find(context.capabilities, "dialogue.overheard_reactions") == context.capabilities.end())
            throw std::invalid_argument{"overheard reaction requires an owned flat dialogue observation"};
    } else if (player_event_serial) throw std::invalid_argument{"unexpected player event identity"};
    // Offered speakers (dialogue.event_comments): the actor among 1 to 8 distinct NPCs of its playthrough.
    if (!candidates.empty()) {
        const auto same = [](const Identity& left, const Identity& right) {
            return left.form_id == right.form_id && left.origin_plugin == right.origin_plugin && left.playthrough_id == right.playthrough_id;
        };
        if ((kind != "player_reaction" && kind != "world_reaction" && kind != "overheard_reaction" && kind != "quest_updated") ||
            candidates.size() > 8 ||
            std::ranges::find(context.capabilities, "dialogue.event_comments") == context.capabilities.end() ||
            std::ranges::none_of(candidates, [&](const Identity& candidate) { return same(candidate, actor); }))
            throw std::invalid_argument{"event comment candidates must include the actor"};
        for (std::size_t index = 0; index < candidates.size(); ++index) {
            if (candidates[index].playthrough_id != actor.playthrough_id || !candidates[index].runtime_actor_id.empty() ||
                std::any_of(candidates.begin(), candidates.begin() + static_cast<std::ptrdiff_t>(index),
                    [&](const Identity& earlier) { return same(earlier, candidates[index]); }))
                throw std::invalid_argument{"event comment candidates must be distinct actors of one playthrough"};
        }
    }
    if (kind == "quest_updated") {
        const auto has = [&](std::string_view cap) {
            return std::ranges::find(context.capabilities, cap) != context.capabilities.end();
        };
        const bool flat_quest = context.runtime_variant == "flat" && has("context.quest_tracking");
        const bool vr_quest = context.runtime_variant == "vr" && context.runtime_version == "1.2.72" &&
            has("context.vr_quest_stage.v1") && has("context.vr_journal.v2");
        if (context.protocol_version != 2 || (!flat_quest && !vr_quest) || instruction || text || capture_id ||
            !previous_context_sequence || *previous_context_sequence == 0 || *previous_context_sequence >= context.context_sequence ||
            !has("dialogue.quest_reactions"))
            throw std::invalid_argument{"quest reaction requires two owned quest observations"};
    } else if (previous_context_sequence) throw std::invalid_argument{"unexpected previous quest observation"};
    if (capture_id && (context.protocol_version != 2 || kind != "external_reaction" || capture_id->empty()))
        throw std::invalid_argument{"capture binding requires a native visual reaction"};
    if (performer_role && kind != "bored" && kind != "rechat")
        throw std::invalid_argument{"performer_role is valid only on bored and rechat triggers"};
    const auto event_prefix = kind == "world_reaction" ? "world:" : kind == "overheard_reaction" ? "dialogue:" : "player:";
    auto payload = object({{"kind",std::move(kind)}, {"actor",identity_value(actor)}});
    if (game_time_ticks) payload.emplace_back("game_time_ticks", *game_time_ticks);
    if (instruction) payload.emplace_back("instruction", std::move(*instruction));
    if (text) payload.emplace_back("text", std::move(*text));
    if (capture_id) payload.emplace_back("capture_id", std::move(*capture_id));
    if (previous_context_sequence) payload.emplace_back("previous_context_sequence", *previous_context_sequence);
    if (player_event_serial)
        payload.emplace_back("event_id", event_prefix + std::to_string(*player_event_serial));
    if (!candidates.empty()) {
        json::Value::Array offered;
        offered.reserve(candidates.size());
        for (const auto& candidate : candidates) offered.emplace_back(identity_value(candidate));
        payload.emplace_back("candidates", std::move(offered));
    }
    if (rechat_parent) {
        payload.emplace_back("reply_to_request_id", std::move(rechat_parent->request_id));
        payload.emplace_back("reply_to_line_id", std::move(rechat_parent->line_id));
        if (rechat_parent->scene_context_sequence)
            payload.emplace_back("scene_context_sequence", *rechat_parent->scene_context_sequence);
    }
    append_conversation_id(payload, context);
    append_performer_role(payload, context, performer_role);
    return encode_event(context,"trigger",json::Value{std::move(payload)});
}

// `requested` (v2 only) answers the NPC editor's "Update now"; the server keeps just the actors it asked for.
inline std::string encode_profile_refresh(const EventContext& context,
                                          const std::vector<Identity>& actors,
                                          bool include_narrator, bool requested = false) {
    if (requested && context.protocol_version != 2) throw std::invalid_argument{"requested profile refresh requires protocol v2"};
    json::Value::Array actor_values;
    actor_values.reserve(actors.size());
    for (const auto& actor : actors) actor_values.emplace_back(identity_value(actor));
    auto payload = object({{"actors", std::move(actor_values)}, {"include_narrator", include_narrator}});
    if (requested) payload.emplace_back("requested", true);
    return encode_event(context, "profile_refresh", json::Value{std::move(payload)});
}
enum class DiaryRole { npc, narrator, player };
enum class DiaryReason { manual, sleep, wait };
struct DiaryRequest final {
    std::vector<Identity> actors;
    bool include_player{};
    bool include_narrator{};
    DiaryReason reason{DiaryReason::manual};
};

// One bounded selection owns the entire admission, including roles disabled by server policy.
inline std::string encode_diary_request(const EventContext& context, const DiaryRequest& request) {
    if (context.protocol_version != 2) throw std::invalid_argument{"native diary requires protocol v2"};
    if (request.actors.size() > 16 || (request.actors.empty() && !request.include_player && !request.include_narrator))
        throw std::invalid_argument{"diary requires a bounded nonempty role selection"};
    const char* reason{};
    switch (request.reason) {
    case DiaryReason::manual: reason = "manual"; break;
    case DiaryReason::sleep: reason = "sleep"; break;
    case DiaryReason::wait: reason = "wait"; break;
    default: throw std::invalid_argument{"unsupported diary reason"};
    }
    const auto same_ascii = [](std::string_view left, std::string_view right) {
        return std::ranges::equal(left, right, [](unsigned char a, unsigned char b) {
            const auto fold = [](unsigned char c) { return c >= 'A' && c <= 'Z' ? c + ('a' - 'A') : c; };
            return fold(a) == fold(b);
        });
    };
    json::Value::Array actors;
    actors.reserve(request.actors.size());
    for (std::size_t i = 0; i < request.actors.size(); ++i) {
        const auto& actor = request.actors[i];
        auto value = identity_value(actor);
        (void)identity(value);
        if (actor.origin_plugin.empty() || actor.origin_plugin.size() > 255 || actor.display_name.size() > 255 ||
            !std::ranges::all_of(std::string_view{actor.form_id}.substr(2), [](unsigned char c) {
                return (c >= '0' && c <= '9') || (c >= 'a' && c <= 'f') || (c >= 'A' && c <= 'F');
            })) throw std::invalid_argument{"invalid diary actor identity"};
        if (actor.playthrough_id != request.actors.front().playthrough_id)
            throw std::invalid_argument{"diary actors belong to different playthroughs"};
        for (std::size_t j = 0; j < i; ++j) {
            const auto& previous = request.actors[j];
            if (same_ascii(actor.form_id, previous.form_id) && same_ascii(actor.origin_plugin, previous.origin_plugin))
                throw std::invalid_argument{"duplicate diary actor identity"};
        }
        actors.emplace_back(std::move(value));
    }
    return encode_event(context, "diary_request", json::Value{object({
        {"actors", std::move(actors)}, {"include_player", request.include_player},
        {"include_narrator", request.include_narrator}, {"reason", reason}
    })});
}

inline std::string encode_diary_request(const EventContext& context, const Identity& actor, DiaryRole role = DiaryRole::npc) {
    if (role != DiaryRole::npc && role != DiaryRole::narrator && role != DiaryRole::player)
        throw std::invalid_argument{"unsupported diary role"};
    return encode_diary_request(context, DiaryRequest{
        role == DiaryRole::npc ? std::vector<Identity>{actor} : std::vector<Identity>{},
        role == DiaryRole::player, role == DiaryRole::narrator});
}
// The conversation a carrier event (player input or trigger) put on the wire, or empty. A response to it must echo
// exactly this id on its start line.
[[nodiscard]] inline std::string carrier_conversation_id(std::string_view wire_event) {
    try {
        const auto event = json::parse(wire_event);
        const auto* type = event.find("type");
        const auto* payload = event.find("payload");
        if (!type || !payload || (type->as_string() != "input_text" && type->as_string() != "input_audio" && type->as_string() != "trigger"))
            return {};
        const auto* id = payload->find("conversation_id");
        return id ? id->as_string() : std::string{};
    } catch (...) { return {}; }
}
// Why the player cancelled; the server records it and keeps the allowlist.
enum class ConversationCancelReason { player_cancel, dialogue_closed, conversation_reset, superseded };
[[nodiscard]] inline std::string_view conversation_cancel_reason(ConversationCancelReason reason) noexcept {
    switch (reason) {
        case ConversationCancelReason::dialogue_closed: return "dialogue_closed";
        case ConversationCancelReason::conversation_reset: return "conversation_reset";
        case ConversationCancelReason::superseded: return "superseded";
        default: return "player_cancel";
    }
}
// Explicit cancel of everything in flight for one conversation (scope "conversation").
inline std::string encode_conversation_cancel(const EventContext& context, const std::string& conversation_id, ConversationCancelReason reason) {
    if (context.protocol_version != 2 || !valid_conversation_id(conversation_id) ||
        std::ranges::find(context.capabilities, "dialogue.conversation") == context.capabilities.end() ||
        std::ranges::find(context.capabilities, "dialogue.turn_ownership") == context.capabilities.end())
        throw std::invalid_argument{"conversation cancel requires the negotiated conversation capability"};
    return encode_event(context, "cancel", json::Value{object({{"scope", "conversation"},
        {"reason", std::string{conversation_cancel_reason(reason)}}, {"conversation_id", conversation_id}})});
}
inline std::string encode_cancel(const EventContext& context, std::string cancel_request_id) {
    return encode_event(context,"cancel",json::Value{object({{"cancel_request_id",std::move(cancel_request_id)}})});
}
inline std::string encode_halt(const EventContext& context) {
    return encode_event(context,"halt",json::Value{json::Value::Object{}});
}
// Shared validation/serialization keeps byte-bounded local observations identical to the wire.
inline json::Value action_inventory_value(const ActionInventoryObservation& observed, bool extended) {
    if (observed.items.size() > 512 || (observed.items.size() > 32 && !extended) ||
        (observed.observation != "complete" && observed.observation != "partial" && observed.observation != "unavailable") ||
        (observed.observation == "unavailable" && !observed.items.empty()))
        throw std::invalid_argument{"invalid post-action inventory capability, size or quality"};
    const auto valid_identity = [](const Identity& value) {
        const auto alnum = [](char c) { return (c >= 'A' && c <= 'Z') || (c >= 'a' && c <= 'z') || (c >= '0' && c <= '9'); };
        return value.form_id.size() == 10 && value.form_id.starts_with("0x") &&
            std::ranges::all_of(std::string_view{value.form_id}.substr(2), [](char c) {
                return (c >= '0' && c <= '9') || (c >= 'a' && c <= 'f') || (c >= 'A' && c <= 'F');
            }) && value.origin_plugin.size() > 4 && value.origin_plugin.size() <= 255 &&
            value.origin_plugin.find_first_of("/\\") == std::string::npos &&
            (value.origin_plugin.ends_with(".esm") || value.origin_plugin.ends_with(".esp") || value.origin_plugin.ends_with(".esl")) &&
            !value.playthrough_id.empty() && value.playthrough_id.size() <= 128 && alnum(value.playthrough_id.front()) &&
            std::ranges::all_of(value.playthrough_id, [&](char c) { return alnum(c) || c == '.' || c == '_' || c == ':' || c == '-'; }) &&
            value.display_name.size() <= 255;
    };
    if (!valid_identity(observed.actor)) throw std::invalid_argument{"invalid post-action inventory actor"};
    auto actor = identity_value(observed.actor);
    (void)identity(actor);
    json::Value::Array items;
    for (const auto& item : observed.items) {
        if (item.count == 0 || item.count > 2147483647 || item.value < 0 || item.value > 2147483647 ||
            item.form_type > 65535 || !std::isfinite(item.weight) || item.weight < 0 || item.weight > 100000 ||
            item.display_name.find_first_not_of(" \t\r\n\v\f") == std::string::npos || item.display_name.size() > 255 ||
            !valid_identity({item.form_id, item.origin_plugin, observed.actor.playthrough_id, item.display_name}))
            throw std::invalid_argument{"invalid post-action inventory row"};
        (void)identity(identity_value({item.form_id, item.origin_plugin, observed.actor.playthrough_id, item.display_name}));
        items.emplace_back(object({{"form_id",item.form_id},{"origin_plugin",item.origin_plugin},
            {"display_name",item.display_name},{"count",item.count},{"form_type",item.form_type},
            {"value",item.value},{"weight",item.weight},{"equipped",item.equipped}}));
    }
    return json::Value{object({{"actor",std::move(actor)},{"items",std::move(items)},{"observation",observed.observation}})};
}

inline json::Value action_receipt_value(const ActionReceipt& receipt) {
    if (!valid_action_receipt(receipt)) throw std::invalid_argument{"invalid action receipt"};
    auto value = object({{"outcome", receipt.outcome}});
    if (!receipt.reason.empty()) value.emplace_back("reason", receipt.reason);
    return json::Value{std::move(value)};
}
inline std::string encode_action_result(const ActionResultEvent& e) {
    if (e.inventory && e.transfer) throw std::invalid_argument{"conflicting inventory receipt types"};
    const auto supports = [&](std::string_view capability) { return std::ranges::find(e.capabilities, capability) != e.capabilities.end(); };
    if (e.confirm) {
        // A confirm result carries no inventories and always carries its receipt; only Yes-and-run is a success.
        if (e.inventory || e.transfer || !e.receipt || e.protocol_version != 2 || e.context_sequence == 0 ||
            (e.runtime_variant != "flat" && (e.runtime_variant != "vr" || e.runtime_version != "1.2.72")) ||
            !supports("action.player_confirm") || !supports("dialogue.turn_ownership"))
            throw std::invalid_argument{"invalid player confirm result"};
        const bool applied = e.receipt->outcome == "applied";
        if ((e.status == "succeeded") != applied || (applied && e.receipt->reason != "command_run"))
            throw std::invalid_argument{"confirm result status contradicts its receipt"};
        auto result = object({{"schema", "synth.action.confirm-result.v2"}, {"action_id", e.action_id},
                              {"idempotency_key", e.idempotency_key}, {"status", e.status}, {"detail", e.detail},
                              {"receipt", action_receipt_value(*e.receipt)}});
        return encode_event(EventContext{e.session_id,e.request_id,e.turn_id,e.runtime_variant,e.client_version,e.runtime_version,e.generation,
                                         e.capabilities,e.protocol_version,e.context_sequence},
                            "action_result", json::Value{object({{"result", json::Value{std::move(result)}}})});
    }
    // A v1 result never carries a receipt; the v2 results may.
    if (e.receipt && !e.inventory && !e.transfer) throw std::invalid_argument{"a v1 action result carries no receipt"};
    const bool paired = (e.runtime_variant == "flat" && supports("action.transfer_inventory")) ||
        (e.runtime_variant == "vr" && e.runtime_version == "1.2.72" && supports("action.vr_exchange.v1"));
    if (e.transfer && (!paired || !supports("action.give_item_to")))
        throw std::invalid_argument{"unnegotiated transfer receipt"};
    auto result=object({{"schema",e.transfer ? "synth.action.transfer-result.v2" : e.inventory ? "synth.action.result.v2" : "synth.action.result.v1"},{"action_id",e.action_id},{"idempotency_key",e.idempotency_key},{"status",e.status},{"detail",e.detail}});
    if ((e.inventory || e.transfer) && (e.protocol_version != 2 || e.context_sequence == 0 ||
        !supports("action.inventory_observation") || !supports("dialogue.turn_ownership")))
        throw std::invalid_argument{"invalid post-action inventory capability"};
    const bool extended = (e.runtime_variant == "flat" || (e.runtime_variant == "vr" && e.runtime_version == "1.2.72")) &&
        supports("context.inventory_512");
    if (e.inventory) result.emplace_back("inventory", action_inventory_value(*e.inventory, extended));
    if (e.transfer) {
        auto donor = action_inventory_value(e.transfer->donor, extended);
        auto recipient = action_inventory_value(e.transfer->recipient, extended);
        const auto& a = e.transfer->donor.actor;
        const auto& b = e.transfer->recipient.actor;
        // A loaded FormID identifies one reference even if an untrusted plugin label differs.
        if (a.playthrough_id != b.playthrough_id || std::ranges::equal(a.form_id, b.form_id, [](char x, char y) {
                const auto lower = [](char c) { return c >= 'A' && c <= 'F' ? c + ('a' - 'A') : c; };
                return lower(x) == lower(y);
            })) throw std::invalid_argument{"transfer requires distinct actors in one playthrough"};
        result.emplace_back("inventory", std::move(donor));
        result.emplace_back("recipient_inventory", std::move(recipient));
    }
    if (e.receipt) result.emplace_back("receipt", action_receipt_value(*e.receipt));
    auto payload=json::Value{object({{"result",json::Value{std::move(result)}}})};
    auto encoded = encode_event(EventContext{e.session_id,e.request_id,e.turn_id,e.runtime_variant,e.client_version,e.runtime_version,e.generation,e.capabilities,e.protocol_version,e.context_sequence},"action_result",std::move(payload));
    // Match ingress's byte budget; never silently truncate observations after snapshot preparation.
    if (encoded.size() > 1024 * 1024) throw std::invalid_argument{"action receipt exceeds ingress byte limit"};
    return encoded;
}

} // namespace synth::protocol_native
