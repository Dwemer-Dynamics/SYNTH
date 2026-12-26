#include "fallout/adapter_descriptor.hpp"
#include "fallout/adapter_lifecycle.hpp"

#if defined(SYNTH_WITH_F4SE) && defined(SYNTH_WITH_F4SEVR)
#error "flat and VR ABI macros are mutually exclusive"
#endif

#if defined(SYNTH_WITH_F4SE)
#include "fallout/flat/flat_fallout_runtime.hpp"
#include "fallout/flat/ExchangeTarget.h"
#include "fallout/flat/FlatInteractInspection.h"
#include "fallout/flat/flat_menu.hpp"
#include "fallout/flat/flat_confirmation_view.hpp"
#include "fallout/flat/flat_plugins_view.hpp"
#include "fallout/flat/flat_server_page.hpp"
#include "ui/server_page_url.hpp"
#include "fallout/flat/flat_dialogue_subtitles.hpp"
#include "fallout/flat/flat_rest_events.hpp"
#include "fallout/flat/flat_radio_probe.hpp"
#include "radio/probe_host.hpp"
#include "fallout/flat/flat_quest_events.hpp" // Compile the guarded observer; activation waits for owned event transport.
#include "fallout/flat/flat_actor_events.hpp"
#include "fallout/flat/flat_resurrections.hpp"
#include "fallout/flat/flat_inventory_changes.hpp"
#include "fallout/flat/flat_pickup_package.hpp" // Compile preparation only; pickup installation/dispatch remains disabled.
#include "fallout/flat/flat_pickup_inspection.hpp" // Read-only preparation; not a pickup capability.
#include "fallout/flat/flat_actor_event_capture.hpp"
#include "fallout/flat/flat_vanilla_dialogue.hpp"
#include "fallout/flat/flat_quest_choices.hpp"
#include "fallout/flat/flat_reading_events.hpp"
#include "fallout/flat/flat_world_events.hpp"
#include "fallout/flat/flat_object_npc_hooks.hpp"
#include "fallout/flat/flat_detail_events.hpp"
#include "fallout/flat/flat_activation_events.hpp"
#include "fallout/flat/flat_perk_events.hpp"
#include "fallout/flat/flat_magazine_events.hpp"
#include "fallout/flat/flat_speech_challenge_events.hpp"
#include "fallout/flat/flat_location_catalog.hpp"
#include "fallout/flat/flat_discovery_events.hpp"
#include "fallout/flat/flat_radstorm_events.hpp"
#include "fallout/commonlib_actions.hpp"
#include "fallout/commonlib_capture.hpp"
#include "fallout/musician_performance.hpp"
#include "fallout/commonlib_item_text.hpp"
#include "fallout/commonlib_runtime_actors.hpp"
#include "fallout/commonlib_settlements.hpp"
#include "fallout/commonlib_merchant_stock.hpp"
#include "fallout/commonlib_power_armor_detail.hpp"
#include "fallout/commonlib_player_stats.hpp"
#include "fallout/commonlib_external_requests.hpp"
#include "fallout/flat/FlatCourierFee.h"
#include "features/bgl/BglCourierFees.h"
#include "features/bgl/BglLetterInbox.h"
#include "features/plugins/ModEvents.h"
#include "features/plugins/PluginSync.h"
#include "fallout/commonlib_papyrus_api.hpp"
#include "fallout/commonlib_save_context.hpp"
#include "fallout/commonlib_message_box.hpp"
#include "fallout/flat/flat_social_visit.hpp"
#include "fallout/game_thread_dispatcher.hpp"
#include "client/connection_notice.hpp"
#include "client/isolated_portrait.hpp"
#include <future>
#include "client/plugin_session_host.hpp"
#include "core/player_inventory_refresh.hpp"
#include "fallout/desktop_input.hpp"
#include "presentation/commonlib_face_animation.hpp"
#include "fallout/flat/flat_speech_animation.hpp"
#include "fallout/flat/flat_speech_exclusion.hpp"
#include "fallout/commonlib_speech_facing.hpp"
#include "fallout/flat/flat_gesture.hpp"
#include "fallout/flat/flat_drunk_stumble.hpp"
#include "fallout/flat/flat_menu_pause.hpp"
#include "fallout/flat/flat_capture_presentation.hpp"
#include "fallout/flat/FlatLoadDoors.h"
#include "fallout/flat/flat_readable_notes.hpp"
#include "fallout/native_fault_recorder.hpp"
#include "fallout/flat/FlatLookAt.h"
#include "fallout/flat/FlatActorPositions.h"
#include "fallout/flat/FlatAutomationState.h"
#include "fallout/flat/FlatBglEncounters.h"
#include "fallout/flat/FlatBglNavGraph.h"
#include "features/bgl/BglNavGraph.h"
#include "fallout/flat/FlatCharacterSpawn.h"
#include "fallout/flat/FlatNpcTravel.h"
#include "fallout/flat/FlatPerceptionScan.h"
#include "ui/menu_framework_ui.hpp"
#include "ui/settings_store.hpp"

#include <F4SE/F4SE.h>

#include <atomic>
#include <bit>
#include <chrono>
#include <array>
#include <cstdint>
#include <cstring>
#include <filesystem>
#include <memory>
#include <string>

namespace {

using synth::adapters::LifecycleAction;

synth::adapters::AdapterLifecycle lifecycle;
synth::adapters::DeferredLifecycleActions deferred_lifecycle;
std::unique_ptr<synth::adapters::FlatFalloutRuntime> runtime;
std::unique_ptr<synth::runtime::GameThreadDispatcher> dispatcher;
std::unique_ptr<synth::client::PluginSession> session;
std::unique_ptr<synth::client::PluginSessionHost> session_host;
// Server up/down notices; independent of the session so an outage is reported while no session exists.
synth::client::ConnectionWatch connection_watch{[](const synth::config::ServerConfig& server) {
    return std::make_unique<synth::client::WinHttpTransport>(server.base_url, server.connect_timeout_ms);
}};
// Connection warning: a server that cannot be reached when play starts (or is still down after a load) is
// reported in the game's message box once the player is free. A loss or return mid-play stays a HUD notice. Game thread.
std::string connection_warning;
std::unique_ptr<synth::client::ActorEventSceneBinder> actor_event_binder;
std::uint64_t actor_event_epoch{};
// Dead NPCs of the current load watched for a return to life (context.actor_events.resurrected.v1).
synth::adapters::FlatResurrections resurrections;
std::uint64_t resurrections_generation{};
std::uint64_t actor_event_binding_losses{};
// Game-pump-owned residency for the first-observed vanilla dialogue sampler; re-armed per session and generation.
synth::core::DialogueResidencyTracker vanilla_dialogue_tracker;
const void* vanilla_dialogue_session{};
// The session's writer epoch authorizes access to the active save, including after reconnect.
std::uint64_t session_save_epoch{};
std::uint64_t vanilla_dialogue_generation{}, vanilla_dialogue_epoch{}, vanilla_dialogue_losses{};
// Game-pump-owned: what the player read recently (repeat reads are not new news) and what could not be kept.
synth::core::ReadingRecents reading_recents;
std::uint64_t reading_losses{};
synth::core::PlayerInventoryRefresh player_inventory_refresh;
std::uint64_t inventory_change_revision{};
std::uint64_t pending_session_request{};
// Copied note reads admitted before a session of their generation could take them; bodies are never logged natively.
synth::client::PendingNoteReads pending_note_reads;
bool runtime_disabled{};
namespace flat_menu = synth::adapters::flat_menu;
namespace flat_confirmation_view = synth::adapters::flat_confirmation_view;
namespace flat_plugins_view = synth::adapters::flat_plugins_view;
namespace flat_server_page = synth::adapters::flat_server_page;
synth::input::DesktopInput desktop_input;
#if defined(SYNTH_PRISMA_F4)
synth::input::DesktopInput title_input;
#endif
// Set by the F4SE message callback when a save finished writing; the game-thread pump sends the signal.
std::atomic_bool save_created_pending{};
bool player_was_in_combat{};
auto next_context_publish = synth::core::SnapshotClock::time_point{};
auto next_profile_refresh = synth::core::SnapshotClock::time_point{};
auto profile_timer_paused_at = synth::core::SnapshotClock::time_point{};
auto runtime_ready_after = synth::core::SnapshotClock::time_point::max();
synth::config::FileRevision settings_revision{};
bool settings_revision_initialized{};
synth::ui::ConfigSnapshot local_configuration;
bool configuration_reconnect_pending{};
std::optional<synth::integration::PromptTarget> control_target;
std::optional<synth::client::PluginSession::NpcEditorTarget> control_editor_target;
std::optional<synth::ui::ControlRequest> deferred_control_action;
std::uint64_t control_wait_serial{};
struct PendingControlWait final {
    synth::core::CancellationSource owner;
    synth::runtime::RuntimeActionRequest request;
    synth::integration::PromptTarget target;
    synth::core::SnapshotClock::time_point next_poll{};
    PendingControlWait(const synth::core::CancellationSource& cancellation,
        synth::runtime::RuntimeActionRequest action,synth::integration::PromptTarget retained,
        synth::core::SnapshotClock::time_point next)
        :owner{cancellation},request{std::move(action)},target{std::move(retained)},next_poll{next} {}
};
std::optional<PendingControlWait> pending_control_wait;
void cancel_control_wait() {
    if(pending_control_wait)pending_control_wait->owner.cancel();
    pending_control_wait.reset();
}
std::uint64_t control_status_revision{};
std::string control_locations_status;
bool trace_first_background_cycle{};
// A PipVision capture waiting for either an isolated render or the camera to settle. Any other session,
// generation, a menu, a lifecycle change or the deadline restores the screen and drops it.
using IsolatedPortrait = synth::client::IsolatedPortrait;
IsolatedPortrait isolated_portrait;
struct PendingPipVision final {
    std::string mode;
    std::optional<synth::adapters::flat_menu::Target> retained;  // the menu wheel's New portrait recipient
    const void* owner{};
    std::uint64_t generation{};
    std::uint32_t frames{};
    synth::core::SnapshotClock::time_point deadline{};
    bool automatic{};
    bool isolated{};
    bool camera_retry{};
    bool crosshair_portrait{};
    std::uint8_t isolated_retries{};
    synth::core::SnapshotClock::time_point retry_after{};
    std::future<std::shared_ptr<const synth::media_capture::CapturedImage>> encoded;
};
std::optional<PendingPipVision> pip_vision_pending;
// The flat menu's Activate, New portrait, Continue Speaking or Stop, run once on the first menu-free pump after it closed.
std::optional<synth::adapters::flat_menu::MenuRequest> menu_request;
synth::core::SnapshotClock::time_point wheel_portrait_after{};
synth::core::SnapshotClock::time_point wheel_portrait_deadline{};
std::uint64_t wheel_portrait_gen{};
struct PendingExchange final {
    synth::adapters::flat_menu::MenuRequest request;
    synth::core::RuntimeGeneration generation{};
    synth::core::SnapshotClock::time_point deadline{};
};
std::optional<PendingExchange> pending_exchange;
struct SynthControlHold final {
    bool active{};
    std::uint32_t key_code{};
    std::uint32_t aimed_actor{};
    synth::core::RuntimeGeneration generation{};
    synth::core::SnapshotClock::time_point pressed_at{};
};
SynthControlHold synth_control_hold;
struct OpenMicMuteHold final {
    bool active{};
    std::uint32_t key_code{};
    synth::core::RuntimeGeneration generation{};
    synth::core::SnapshotClock::time_point pressed_at{};
};
OpenMicMuteHold open_mic_mute_hold;
bool is_dik_key_down(std::uint32_t code) noexcept {
    if (!code || code >= 256) return false;
    const auto scan = (code & 0x80U) != 0 ? 0xE000U | (code & 0x7FU) : code;
    const auto vk = MapVirtualKeyW(scan, MAPVK_VSC_TO_VK_EX);
    return vk != 0 && (GetAsyncKeyState(static_cast<int>(vk)) & 0x8000) != 0;
}
std::optional<std::uint64_t> menu_picker_refusal;  // the control revision a flat chat picker change was refused at
synth::adapters::FlatCapturePresentation pip_vision_presentation;
void drop_pip_vision_capture() noexcept {
    isolated_portrait.reset();
    pip_vision_presentation.end();
    pip_vision_pending.reset();
}
synth::presentation::CommonlibFaceAnimation face_animation;
synth::presentation::SpeechFacingOnce speech_facing;
synth::adapters::FlatDialogueSubtitles dialogue_subtitles;
synth::radio::ProbeHost radio_probe;

void pump_runtime() noexcept;
void shutdown_runtime() noexcept;

// Hook the only 1.11.240 call to Main::Update. This executes in Fallout's
// ordinary engine-update phase without relying on migrating F4SE task queues
// or re-entrant Windows message dispatch.
class EngineMainUpdatePump final {
public:
    [[nodiscard]] static bool install() noexcept {
        if (installed_) return true;
        const auto executable = REX::FModule::GetExecutingModule();
        if (executable.GetFileVersion().pack() != supported_runtime_.pack()) {
            REX::WARN("SYNTH runtime: engine-update pump requires Fallout 4 1.11.240");
            return false;
        }

        const auto call_site = executable.GetBaseAddress() + main_update_call_site_rva_;
        const auto main_update = REL::ID(main_update_id_).address();
        const auto* bytes = reinterpret_cast<const std::uint8_t*>(call_site);
        if (bytes[0] != 0xE8) {
            REX::WARN("SYNTH runtime: engine-update hook site is not a CALL (0x{:02x})",
                      bytes[0]);
            return false;
        }

        std::int32_t displacement{};
        std::memcpy(&displacement, bytes + 1, sizeof(displacement));
        const auto existing_target =
            call_site + 5 + static_cast<std::int64_t>(displacement);
        if (existing_target != main_update) {
            REX::WARN(
                "SYNTH runtime: engine-update hook target 0x{:x} != Main::Update 0x{:x}",
                existing_target, main_update);
            return false;
        }

        original_update_ = reinterpret_cast<MainUpdateFn>(
            REL::GetTrampoline().write_call<5>(call_site, thunk));
        installed_ = original_update_ != nullptr;
        if (!installed_) {
            REX::WARN("SYNTH runtime: failed to install engine-update pump");
            return false;
        }
        REX::INFO(
            "SYNTH runtime: engine-update pump installed at RVA 0x{:x}; Main::Update 0x{:x}",
            main_update_call_site_rva_, main_update);
        return true;
    }

    static void request_stop() noexcept { stopping_.store(true, std::memory_order_release); }

private:
    using MainUpdateFn = void (*)(void*);

    static void thunk(void* argument) noexcept {
        // Let Fallout finish its own update first. Deep reads before Main::Update
        // returned successfully but left the loaded-save frame hung inside the
        // original update on 1.11.240.
        synth::adapters::NativeFaultRecorder::phase("engine Main::Update");
        original_update_(argument);

        const auto current_thread_id = GetCurrentThreadId();
        const auto* engine = RE::Main::GetSingleton();
        if (!stopping_.load(std::memory_order_acquire) && engine != nullptr &&
            engine->threadID != 0 && current_thread_id == engine->threadID) {
            if (engine->quitGame) {
                if (!callback_active_) {
                    callback_active_ = true;
                    shutdown_runtime();
                    callback_active_ = false;
                }
                synth::adapters::NativeFaultRecorder::phase("engine shutdown");
                return;
            }
            if (!first_entry_logged_) {
                REX::INFO("SYNTH runtime: entered Fallout engine-update pump on thread {}",
                          current_thread_id);
                first_entry_logged_ = true;
            }
            if (!callback_active_) {
                callback_active_ = true;
                pump_runtime();
                const auto* after_engine = RE::Main::GetSingleton();
                if (!stopping_.load(std::memory_order_acquire) && after_engine != nullptr &&
                    after_engine->quitGame) {
                    shutdown_runtime();
                }
                callback_active_ = false;
            }
            synth::adapters::NativeFaultRecorder::phase(
                stopping_.load(std::memory_order_acquire) ? "engine shutdown" : "engine");
        } else if (!stopping_.load(std::memory_order_acquire) && !wrong_thread_reported_) {
            const auto expected_thread_id = engine == nullptr ? 0 : engine->threadID;
            REX::WARN("SYNTH runtime: rejected engine-update pump thread {}; expected {}",
                      current_thread_id, expected_thread_id);
            wrong_thread_reported_ = true;
            synth::adapters::NativeFaultRecorder::phase("engine");
        } else {
            synth::adapters::NativeFaultRecorder::phase(
                stopping_.load(std::memory_order_acquire) ? "engine shutdown" : "engine");
        }
    }

    static inline constexpr REL::Version supported_runtime_{1, 11, 240, 0};
    static inline constexpr std::uint64_t main_update_id_{2228917};
    static inline constexpr std::uintptr_t main_update_call_site_rva_{0x00C315BB};
    static inline MainUpdateFn original_update_{};
    static inline std::atomic_bool stopping_{};
    static inline bool installed_{};
    static inline bool first_entry_logged_{};
    static inline bool wrong_thread_reported_{};
    static inline bool callback_active_{};
};

void apply_lifecycle(LifecycleAction action);
void defer_lifecycle(LifecycleAction action) noexcept;

[[nodiscard]] synth::adapters::Version version_of(const REL::Version& version) noexcept {
    return {version.major(), version.minor(), version.patch(), version.build()};
}

[[nodiscard]] bool environment_supported(const F4SE::QueryInterface* query) noexcept {
    return query != nullptr && !query->IsEditor() &&
           synth::adapters::supports_exact_environment(
               synth::adapters::flat_descriptor,
               synth::core::RuntimeVariant::flat,
               version_of(query->RuntimeVersion()),
               version_of(query->F4SEVersion()));
}

[[nodiscard]] synth::adapters::detail::CapturedRuntimeValues capture_values(
    synth::core::SnapshotClock::time_point now,
    synth::runtime::RuntimeCapturePurpose purpose) {
    return synth::adapters::commonlib::capture_flat(now, purpose);
}

void present_notification(std::string_view message) {
    const std::string owned{message};
    REX::INFO("SYNTH notification: {}", owned);
    RE::SendHUDMessage::ShowHUDMessage(owned.c_str(), nullptr, false, false);
}

[[nodiscard]] synth::runtime::RuntimeActionResult execute_runtime_action(
    const synth::runtime::RuntimeActionRequest& request) {
    if(request.name!=synth::runtime::RuntimeActionName::wait_here&&request.name!=synth::runtime::RuntimeActionName::release_wait) {
        const bool actor_releasing=synth::adapters::commonlib::FlatWaitPackage::suspend_conversational_for_action(request.actor.form_id);
        const bool recipient_releasing=request.recipient &&
            synth::adapters::commonlib::FlatWaitPackage::suspend_conversational_for_action(request.recipient->form_id);
        if(actor_releasing||recipient_releasing)
            return {synth::runtime::RuntimeActionStatus::unavailable,"Previous conversational hold is releasing",{},{},true};
        if(synth::adapters::commonlib::FlatWaitPackage::action_actor_busy(request.actor.form_id,&request) ||
           (request.recipient&&synth::adapters::commonlib::FlatWaitPackage::action_actor_busy(request.recipient->form_id)))
            return {synth::runtime::RuntimeActionStatus::unavailable,"actor's wait transition is still settling or releasing"};
    }
    return synth::adapters::commonlib::execute_action(request);
}

// F4SE plugin load and rendering can use different threads on Fallout 4
// 1.11.240. Construct the runtime only inside Main::Update so its affinity
// guard records the engine main thread that owns Fallout state.
void bind_runtime_to_game_thread() {
    if (runtime != nullptr) return;
    runtime = std::make_unique<synth::adapters::FlatFalloutRuntime>(
        capture_values, present_notification, execute_runtime_action);
    runtime->set_actor_detail_pump(synth::adapters::commonlib::selected_actor_details);
    runtime->set_player_inventory_pump(synth::adapters::commonlib::selected_player_inventory);
    runtime->set_capture_epoch_reader([] { return synth::adapters::FlatPickedReference::stamp(); });
    runtime->set_requested_actor_pump(synth::adapters::commonlib::requested_actor_snapshot);
    runtime->set_conversation_actor_pump(synth::adapters::commonlib::conversation_actor_presence);
    runtime->set_facing_pump(synth::adapters::commonlib::face_speech_listener);
    runtime->set_conversation_hold_pump(synth::adapters::commonlib::FlatConversationApproach::update,
        synth::adapters::commonlib::FlatConversationApproach::actions_ready);
    // A87-1: the ended NPC's head turn is released now, not after the HeadTrackingReleaseSeconds linger.
    runtime->set_conversation_end_pump([](const synth::runtime::RuntimeActorIdentity& who) {
        synth::HeadTracking::get().releaseNow({who.form_id, who.origin_plugin, who.playthrough_id},
                                              synth::HeadTracking::Clock::now());
        return synth::adapters::commonlib::FlatConversationApproach::resume_after_conversation(who);
    });
    runtime->set_social_visit_pump(synth::adapters::commonlib::FlatSocialVisit::apply);
    runtime->set_orders_pump(synth::adapters::commonlib::FlatOrderAction::ready);
    synth::adapters::commonlib::conversation_hold_observer=synth::adapters::commonlib::FlatWaitPackage::conversation_held;
    synth::adapters::commonlib::explicit_wait_observer=synth::adapters::commonlib::FlatWaitPackage::explicit_wait_observation;
    runtime->set_speech_pump(synth::adapters::FlatSpeechAnimation::update);
    runtime->set_rechat_owner_pump(synth::adapters::FlatRechatExclusion::update);
    runtime->set_speech_owner_pump(synth::adapters::FlatSpeechExclusion::update);
    runtime->set_speech_mix_pumps(synth::adapters::commonlib::speech_gain, synth::adapters::commonlib::duck_music);
    runtime->set_musician_performance_pumps(
        [](std::uint32_t form_id) { return synth::fallout::music::probe_performer_role_wire(form_id); },
        [](std::uint32_t form_id) { return synth::fallout::music::can_continue_performance(form_id); });
    runtime->set_speech_spatial_pump([](const auto& owner) {
        return synth::adapters::commonlib::speech_spatial_snapshot(owner, session && session->configuration().audio.muffle);
    });
    runtime->set_object_display_name_pump(
        [](std::uint32_t ref_form_id, std::string_view wanted_name, std::string* previous_name) {
            return synth::adapters::flat_object_npc_hooks::apply_or_restore_display_name(
                ref_form_id, wanted_name, previous_name);
        });
    runtime->set_room_observer([](std::uint32_t host, const synth::core::CancellationToken& token) {
        if (synth::adapters::FlatWorldEvents::available()) synth::adapters::FlatRoomRental::observe(host, token);
    });
    runtime->set_radio_probe_pumps(synth::adapters::commonlib::FlatRadioProbe::capture,
                                  synth::adapters::commonlib::FlatRadioProbe::execute);
    runtime->set_location_catalog_pumps(synth::adapters::commonlib::FlatLocationCatalog::list,
                                        synth::adapters::commonlib::FlatLocationCatalog::read);
    runtime->set_item_text_pump(synth::adapters::commonlib::read_item_text);
    runtime->set_perception_pump([](std::uint32_t form_id) -> std::optional<synth::NpcPerception::Scan> {
        if (local_configuration && !local_configuration->extended.perception_enabled) return std::nullopt;
        auto scan = synth::FlatPerceptionScan::scan(form_id);
        if (scan && session) session->note_npc_scanned(form_id);
        return scan;
    });
    runtime->set_positions_pump(synth::FlatActorPositions::read);
    runtime->set_automation_state_pump(synth::FlatAutomationState::read);
    runtime->set_bgl_encounter_pump([](std::string_view method, const synth::json::Value& params) {
        auto outcome = synth::FlatBglEncounters::handle(method, params);
        return synth::runtime::IFalloutRuntime::BglEncounterOutcome{
            outcome.ok, std::move(outcome.result), std::move(outcome.error)};
    });
    // NPC editor (npc.travel, npc.say): a line goes to the same exact-speech queue as SYNTHNative.SpeakExact, only for the
    // named live NPC of this playthrough.
    runtime->set_npc_editor_pumps(synth::FlatNpcTravel::start, [](const synth::NpcTravel::Request& request, std::string_view text) {
        auto* actor = synth::FlatNpcTravel::speaker(request);
        return actor && synth::integration::submit_papyrus_request(synth::integration::external_requests, SYNTH_EXTERNAL_SPEAK_EXACT,
                            std::bit_cast<std::int32_t>(actor->GetFormID()), text) == SYNTH_EXTERNAL_ACCEPTED;
    });
    runtime->set_gesture_check_pump(synth::adapters::commonlib::FlatGesture::check);
    // Create Character places at the start marker, equips, waits for travel, then applies disposition.
    runtime->set_character_spawn_pumps(synth::FlatCharacterSpawn::start, synth::FlatCharacterSpawn::finish,
                                       synth::FlatCharacterSpawn::applyDisposition);
#if defined(SYNTH_WITH_F4SE) && !defined(SYNTH_WITH_F4SEVR) && defined(SYNTH_FLAT_POSITION_FIXTURE) && SYNTH_FLAT_POSITION_FIXTURE == 1
    runtime->set_position_snapshot_pump(synth::FlatActorPositions::snapshot);
#endif
    dispatcher = std::make_unique<synth::runtime::GameThreadDispatcher>(*runtime, 256);
    REX::INFO("SYNTH runtime: bound adapter to Fallout main thread");
}

// "false", not "0": the configuration parser only accepts the boolean spelling
// it emits, so re-arming with a numeric literal would break the next reload.
void rearm_initialize_control() {
    if (!synth::ui::write_setting("Tools", "InitializeSYNTH", "false")) {
        present_notification("SYNTH could not reset the initialization control");
        return;
    }
    settings_revision = synth::config::inspect_file_revision(synth::ui::settings_override_path());
    settings_revision_initialized = true;
}

// Same re-arm as the initialization control, for the settings-page microphone calibration button.
void rearm_calibrate_control() {
    if (!synth::ui::write_setting("OpenMic", "Calibrate", "false")) {
        present_notification("SYNTH could not reset the microphone calibration control");
        return;
    }
    settings_revision = synth::config::inspect_file_revision(synth::ui::settings_override_path());
    settings_revision_initialized = true;
}

// Saves a finished microphone calibration as [OpenMic] Sensitivity; the settings reload applies it.
void save_calibrated_sensitivity() {
    const auto sensitivity = session ? session->take_calibrated_sensitivity() : std::nullopt;
    if (!sensitivity) return;
    if (!synth::ui::write_setting("OpenMic", "Sensitivity", std::to_string(*sensitivity))) {
        REX::WARN("SYNTH microphone calibration: could not save sensitivity {}", *sensitivity);
        present_notification("SYNTH could not save the calibrated microphone sensitivity");
    }
}

// Hands the settings pages an immutable copy of the authoritative configuration.
// The render thread never touches the live session.
void publish_ui_configuration() {
    if (!local_configuration && session)
        local_configuration = std::make_shared<const synth::config::Config>(session->configuration());
    if (local_configuration) {
        flat_menu::set_scale(local_configuration->menu_scale);
        synth::ui::theme::set(local_configuration->theme_colour);
        synth::ui::init_info_hud_enabled(local_configuration->show_info_hud);
    }
    synth::ui::MenuFramework::publish(local_configuration);
}

// Drain a bounded diagnostic batch; never send trace events to the in-game notification UI.
void log_conversation_trace() noexcept {
    if (!session) return;
    try {
        for (unsigned i = 0; i < 8; ++i) {
            const auto record = session->take_conversation_trace();
            if (!record) break;
            REX::INFO("SYNTH conversation: ms={} gen={} context={} request={} line={} event={} dropped={}",
                record->milliseconds,record->generation,record->context_sequence,record->request_id,record->line_id,
                synth::diagnostics::stage_name(record->stage),session->dropped_conversation_traces());
        }
    } catch (...) {}
}

// Session teardown cancels WinHTTP and joins task workers, so hand ownership to
// the coordinator instead of performing that work inside the main-thread pump.
void retire_session(bool discard_speech = false) noexcept {
#if defined(SYNTH_WITH_F4SE) && !defined(SYNTH_WITH_F4SEVR) && defined(SYNTH_FLAT_POSITION_FIXTURE) && SYNTH_FLAT_POSITION_FIXTURE == 1
    if (session) session->publish_snapshot_reader(false);
#endif
    desktop_input.reset();
    flat_menu::close();
    flat_menu::recent::close();
    flat_menu::info_hud::close();
    flat_confirmation_view::close();
    flat_plugins_view::close();
    flat_server_page::close();
    cancel_control_wait();
    drop_pip_vision_capture();
    synth::ui::Chatbox::set_voice_session_available(false);
    synth::ui::Chatbox::close();
    synth::ui::ControlMenu::invalidate();
    control_target.reset();
    control_editor_target.reset();
    deferred_control_action.reset();
    control_status_revision = 0;
    control_locations_status.clear();
    synth::adapters::FlatMenuPause::sync(false);
    synth::adapters::FlatInventoryChanges::invalidate();
    inventory_change_revision = 0;
    player_inventory_refresh = {};
    vanilla_dialogue_tracker.invalidate();vanilla_dialogue_session=nullptr;
    synth::adapters::FlatActorEvents::invalidate();
    actor_event_binder.reset();actor_event_epoch=0;
    resurrections.reset();resurrections_generation=0;
    synth::adapters::FlatQuestEvents::invalidate();
    synth::adapters::FlatPickedReference::invalidate();
    synth::integration::external_requests.set_available(false);
    synth::adapters::FlatRestEvents::invalidate();
    synth::adapters::commonlib::FlatConversationApproach::update({},false);
    synth::adapters::commonlib::FlatSocialVisit::cancel_all();
    synth::adapters::commonlib::FlatNpcAction::cancel_route();
    synth::adapters::commonlib::FlatWaitPackage::cancel_all();
    if (!session) {
        synth::PluginSync::get().clear_cache();
        return;
    }
    // A replacement of this generation must not share a note older than any read this session saw or inherited.
    pending_note_reads.retire(session->unconfirmed_note_read());
    if (runtime && !session->stop_local_speech(*runtime, discard_speech))
        REX::WARN("SYNTH speech: local ownership cleanup failed during retirement");
    synth::FlatActorPositions::observeBarter(0);
    synth::FlatBglEncounters::reset();
    synth::core::quest_choices.cancel();
    session_save_epoch = 0;
    session->request_stop();
    synth::PluginSync::get().clear_cache();
    log_conversation_trace();
    if (session_host) {
        session_host->retire(std::move(session));
    } else {
        session.reset();
    }
}

// Keep servicing missed clears after Halt, even when no dialogue session is running.
void pump_head_tracking(synth::HeadTracking::Clock::time_point now,
                        const std::optional<synth::HeadTracking::Exchange>& exchange) {
    auto& tracking = synth::HeadTracking::get();
    for (const auto& command : tracking.update(now, exchange)) {
        const auto result = synth::FlatLookAt::apply(command);
        tracking.dispatched(command, result, now);
        if (result != synth::HeadTracking::Result::ACCEPTED &&
            command.kind == synth::HeadTracking::Command::Kind::LOOK_AT)
            REX::INFO("SYNTH head tracking: look-at not queued for {:08X}", command.actor.formId);
    }
}

void invalidate_sessions(bool discard_speech = false) noexcept {
    flat_menu::close();
    flat_menu::info_hud::close();
    flat_confirmation_view::close();
    flat_plugins_view::close();
    flat_server_page::close();
    auto& tracking = synth::HeadTracking::get();
    if (discard_speech) tracking.forgetAll();
    else {
        // A settings reconnect retires the generation while its actors are still live.
        tracking.configure(false, std::chrono::seconds{0});
        pump_head_tracking(synth::HeadTracking::Clock::now(), std::nullopt);
    }
    cancel_control_wait();
    synth::ui::Chatbox::set_voice_session_available(false);
    synth::adapters::commonlib::FlatWaitPackage::retire();
    synth::adapters::FlatRoomRental::retire();
    synth::adapters::commonlib::FlatAttackAction::retire();
    synth::adapters::commonlib::FlatNpcAction::retire();
    synth::adapters::commonlib::FlatOrderAction::retire();
    synth::adapters::commonlib::PowerArmorOrder::clear();
    synth::adapters::commonlib::SettlementScan::clear();
    synth::adapters::commonlib::MerchantStockScan::clear();
    synth::adapters::commonlib::PowerArmorDetailScan::clear();
    synth::adapters::commonlib::PlayerStatsScan::clear();
    synth::adapters::commonlib::clear_pending_travel_to();
    synth::adapters::commonlib::FlatGiftMenu::retire();
    synth::adapters::commonlib::FlatConversationApproach::retire();
    synth::adapters::commonlib::FlatSocialVisit::retire();
    synth::FlatBglEncounters::reset();
    synth::ui::Chatbox::close();
    synth::ui::ControlMenu::invalidate();
    // In-game chat panel (P48): nothing of the retired session stays on the panel or the status HUD.
    synth::ChatPanel::get().bind(0);
    synth::ChatPanel::get().publishStatus({});
    (void)synth::ui::Chatbox::take_voice_action();
    control_target.reset();
    control_editor_target.reset();
    deferred_control_action.reset();
    control_status_revision = 0;
    control_locations_status.clear();
    synth::adapters::FlatQuestEvents::invalidate();
    synth::adapters::FlatPickedReference::invalidate();
    synth::integration::external_requests.set_available(false);
    synth::adapters::FlatRestEvents::invalidate();
    pending_session_request = 0;
    runtime_disabled = false;
    synth::adapters::commonlib::reset_flat_capture_cache();
    if (session_host) session_host->invalidate();
    // Clear at the load boundary, never from an old session's asynchronous
    // destructor after the replacement has started queuing new work.
    if (dispatcher) dispatcher->discard_pending();
    retire_session(discard_speech);
}

// `lifetime` is read immediately before the bootstrap capture: a snapshot from an earlier lifetime of the
// same restored UUID cannot bind a writer.
void queue_session_initialization(
    const std::shared_ptr<const synth::core::RuntimeSnapshot>& snapshot, std::uint64_t lifetime) {
    if (!snapshot || pending_session_request != 0 || runtime_disabled || !session_host ||
        !dispatcher) {
        return;
    }
    pending_session_request = session_host->request_initialize(snapshot, *dispatcher, lifetime,
        synth::adapters::FlatRestEvents::available(), synth::adapters::FlatQuestEvents::available(),
        synth::adapters::FlatActorEvents::available(), synth::adapters::FlatVanillaDialogue::supported(),
        synth::adapters::FlatReadingEvents::available(), runtime && runtime->location_catalog_available(),
        synth::adapters::FlatWorldEvents::available(), synth::adapters::FlatReadableNotes::available(),
        runtime && runtime->orders_ready());
    if (pending_session_request != 0) {
        REX::INFO("SYNTH runtime: session initialization queued off the game thread");
    }
}

void adopt_session_result(synth::core::SnapshotClock::time_point now) {
    if (!session_host) return;
    auto result = session_host->take_result();
    if (!result) return;
    if (result->request_id != pending_session_request ||
        lifecycle.state() != synth::adapters::LifecycleState::ready) {
        session_host->retire(std::move(result->session));
        return;
    }
    pending_session_request = 0;
    runtime_disabled = result->runtime_disabled;
    if (!result->error.empty()) {
        present_notification("SYNTH configuration: " + result->error);
        REX::WARN("SYNTH runtime: asynchronous session initialization failed: {}",
                  result->error);
        runtime_ready_after = now + std::chrono::seconds{2};
        return;
    }
    if (!result->session) {
        if (runtime_disabled) {
            REX::INFO("SYNTH runtime: disabled by configuration");
        }
        return;
    }

    session_save_epoch = result->save_epoch;
    session = std::move(result->session);
    synth::ui::Chatbox::set_voice_session_available(true);
    // B-7.3: provide loaded BGSVoiceType editor IDs so voice sample export reports accurate unavailable counts.
    if (auto* data = RE::TESDataHandler::GetSingleton()) {
        std::vector<std::string> known_voices;
        const auto& forms = data->GetFormArray<RE::BGSVoiceType>();
        known_voices.reserve(forms.size());
        for (const auto* voice : forms) {
            if (voice && !voice->formEditorID.empty()) {
                known_voices.emplace_back(voice->formEditorID.c_str());
            }
        }
        session->set_known_voice_types(std::move(known_voices));
    }
    if (local_configuration) {
        synth::ui::init_recent_context_enabled(local_configuration->hud_corners.recent);
        auto effective = session->configuration();
        effective.menu_scale = local_configuration->menu_scale;
        effective.theme_colour = local_configuration->theme_colour;
        effective.show_info_hud = local_configuration->show_info_hud;
        effective.hud_corners = local_configuration->hud_corners;
        effective.hotkeys = local_configuration->hotkeys;
        effective.extended.perception_enabled = local_configuration->extended.perception_enabled;
        effective.extended.pip_vision_gestures = local_configuration->extended.pip_vision_gestures;
        effective.server.connection_notice = local_configuration->server.connection_notice;
        configuration_reconnect_pending = effective != *local_configuration;
    } else {
        synth::ui::init_recent_context_enabled(session->configuration().hud_corners.recent);
    }
    player_inventory_refresh.reset(runtime->generation().value(), now);
    session->set_actor_enricher([](const auto& snapshot, std::uint32_t form_id) {
        auto enriched = runtime ? runtime->enrich_actor_snapshot(snapshot, form_id) : synth::client::PluginSession::Snapshot{};
        synth::adapters::commonlib::FlatLoadDoors::publish_for_actor(form_id);
        // Granted context.settlements.v1: the owned settlements and their ratings, rescanned at most every 20 seconds.
        if (session && session->settlements_ready())
            synth::adapters::commonlib::SettlementScan::refresh(synth::core::SnapshotClock::now());
        // Granted context.merchant_stock.v1: live vendor-chest caps and stock for the targeted/nearby merchant.
        if (enriched && session && session->merchant_stock_ready())
            synth::adapters::commonlib::MerchantStockScan::refresh(form_id, *enriched, synth::core::SnapshotClock::now());
        // Granted context.power_armor_detail.v1: detailed player Power Armor telemetry while wearing Power Armor.
        if (enriched && session && session->power_armor_detail_ready())
            synth::adapters::commonlib::PowerArmorDetailScan::refresh(*enriched, synth::core::SnapshotClock::now());
        // Granted context.player_stats.v1: real Fallout 4 career Pip-Boy misc stats (30s TTL).
        if (enriched && session && session->player_stats_ready())
            synth::adapters::commonlib::PlayerStatsScan::refresh(*enriched, synth::core::SnapshotClock::now());
        // Granted context.nearby_equipment.v1: the same capture also carries nearby NPCs' equipped gear.
        if (enriched && session && session->nearby_equipment_ready())
            enriched = std::make_shared<const synth::core::RuntimeSnapshot>(
                synth::adapters::commonlib::with_nearby_equipment(*enriched, form_id));
        return enriched;
    });
    session->set_ways_out_provider([](const synth::core::RuntimeSnapshot&, const std::optional<synth::protocol_native::Identity>& target) {
        if (!target || target->form_id.size() != 10 || !target->form_id.starts_with("0x"))
            return std::vector<synth::protocol_native::WayOut>{};
        std::uint32_t form_id{};
        const auto parsed = std::from_chars(target->form_id.data() + 2, target->form_id.data() + 10, form_id, 16);
        if (parsed.ec != std::errc{} || parsed.ptr != target->form_id.data() + 10)
            return std::vector<synth::protocol_native::WayOut>{};
        return synth::adapters::commonlib::FlatLoadDoors::cached_ways_out(form_id);
    });
    session->set_settlements_provider([](const synth::core::RuntimeSnapshot& snapshot) {
        return synth::adapters::commonlib::SettlementScan::settlements(snapshot);
    });
    session->set_merchant_stock_provider([](const synth::core::RuntimeSnapshot& snapshot,
                                            const std::optional<synth::protocol_native::Identity>& target,
                                            const std::vector<synth::protocol_native::Identity>& audience) {
        return synth::adapters::commonlib::MerchantStockScan::merchant_stock(snapshot, target, audience);
    });
    session->set_power_armor_detail_provider([](const synth::core::RuntimeSnapshot& snapshot) {
        return synth::adapters::commonlib::PowerArmorDetailScan::power_armor_detail(snapshot);
    });
    session->set_player_stats_provider([](const synth::core::RuntimeSnapshot& snapshot) {
        return synth::adapters::commonlib::PlayerStatsScan::player_stats(snapshot);
    });
    session->set_object_npc_created_hook(
        [](std::uint32_t ref_form_id, const std::string& name, std::string* previous_name_out) {
            (void)synth::adapters::flat_object_npc_hooks::apply_creation_name_and_glow(
                ref_form_id, name, previous_name_out);
        });
    session->set_performer_role_probe([](std::uint32_t form_id) {
        return runtime ? runtime->probe_performer_role(form_id) : std::nullopt;
    });
    next_profile_refresh = now +
        std::chrono::minutes{session->configuration().behavior.dynamic_profile_minutes};
    next_context_publish = now + std::chrono::seconds{2};
    profile_timer_paused_at = {};
    trace_first_background_cycle = true;
    if (session->configuration().tools.initialize_requested) {
        rearm_initialize_control();
        present_notification("SYNTH initialization requested");
    }
    if (session->configuration().audio.calibrate_requested) {
        rearm_calibrate_control();
        session->request_microphone_calibration(now);
    }
    publish_ui_configuration();
    (void)session->request_control();
    REX::INFO("SYNTH runtime: adopted initialized session from coordinator");
}

// Recreates only SYNTH's in-memory session when the authoritative settings
// override changes, whether that came from the in-game pages, a hand edit, or
// external tooling.
void reload_settings_if_changed(synth::core::SnapshotClock::time_point now, bool allow_reconnect = true) {
    if (!session_host) return;
    if (auto loaded = session_host->take_settings()) {
        if (!loaded->configuration) {
            REX::WARN("SYNTH configuration reload rejected: {}", loaded->error);
            return;
        }
        const std::string previous_url = local_configuration ? local_configuration->server.base_url
            : (session ? session->configuration().server.base_url : std::string{});
        const bool had_local = local_configuration != nullptr;
        const bool previous_recent = local_configuration ? local_configuration->hud_corners.recent : false;
        local_configuration = std::move(loaded->configuration);
        if (local_configuration) {
            if (!had_local) synth::ui::init_recent_context_enabled(local_configuration->hud_corners.recent);
            else if (local_configuration->hud_corners.recent != previous_recent)
                synth::ui::set_recent_context_enabled(local_configuration->hud_corners.recent);
        }
        if (local_configuration && local_configuration->server.base_url != previous_url) {
            synth::PluginSync::get().clear_cache();
        }
        if (!session && runtime_disabled && local_configuration->runtime.enabled) runtime_disabled = false;
        if (session) {
            session->cancel_voice_capture();
            auto session_settings = session->configuration();
            // Hotkeys are game-thread-owned; active workers retain their immutable session config.
            session_settings.menu_scale = local_configuration->menu_scale;
            session_settings.theme_colour = local_configuration->theme_colour;
            session_settings.show_info_hud = local_configuration->show_info_hud;
            session_settings.hud_corners = local_configuration->hud_corners;
            session_settings.hotkeys = local_configuration->hotkeys;
            session_settings.extended.perception_enabled = local_configuration->extended.perception_enabled;
            session_settings.extended.pip_vision_gestures = local_configuration->extended.pip_vision_gestures;
            session_settings.behavior.auto_portraits = local_configuration->behavior.auto_portraits;
            session->set_auto_portraits(session_settings.behavior.auto_portraits);
            session_settings.server.connection_notice = local_configuration->server.connection_notice;
            configuration_reconnect_pending = session_settings != *local_configuration;
        }
        publish_ui_configuration();
        // Treat every held key as already pressed until physically released after a rebind.
        desktop_input.reset();
        open_mic_mute_hold = {};
#if defined(SYNTH_PRISMA_F4)
        title_input.reset();
#endif
        drop_pip_vision_capture();
    }
    if (!allow_reconnect || !configuration_reconnect_pending || !session || flat_menu::active() ||
        synth::ui::MenuFramework::input_captured() || synth::adapters::commonlib::menu_mode_active() || !session->external_ready()) return;
    configuration_reconnect_pending = false;
    face_animation.reset(*runtime, false); // Settings reconnect keeps the same world: release live mouth ownership first.
    invalidate_sessions();
    (void)runtime->invalidate();
    publish_ui_configuration();
    if (runtime) face_animation.reset(*runtime);
    const auto lifetime = synth::adapters::commonlib::save_context_store.lifetime();
    queue_session_initialization(runtime->capture_snapshot(
        now, synth::runtime::RuntimeCapturePurpose::bootstrap), lifetime);
    present_notification("SYNTH settings reload queued");
}

// One-time phase markers across the initial 30-second gameplay startup window.
// Session readiness can arrive after the first frame; record each distinct phase
// once without producing a per-frame log stream.
enum class PumpTrace : unsigned char {
    idle,     // never armed
    armed,    // arm requested; the next pump starts tracing
    tracing,  // recording each distinct startup phase once
    done,     // startup observation window elapsed; log markers stay off
};
PumpTrace pump_trace{PumpTrace::idle};
int pump_trace_phases{};
std::array<const char*, 24> traced_pump_phases{};
auto pump_trace_deadline = synth::core::SnapshotClock::time_point{};

void trace_pump_phase(const char* phase) noexcept {
    synth::adapters::NativeFaultRecorder::phase(phase);
    if (pump_trace != PumpTrace::tracing) return;
    for (int i = 0; i < pump_trace_phases; ++i)
        if (std::string_view{traced_pump_phases[i]} == phase) return;
    if (pump_trace_phases == static_cast<int>(traced_pump_phases.size())) return;
    traced_pump_phases[pump_trace_phases] = phase;
    ++pump_trace_phases;
    REX::INFO("SYNTH runtime: startup first reached {}", phase);
}

// Stop log markers at the deadline; fault phase tracking remains active without logging.
void finish_pump_trace() noexcept {
    if (pump_trace != PumpTrace::tracing || pump_trace_phases == 0) return;
    if (synth::core::SnapshotClock::now() < pump_trace_deadline) return;
    REX::INFO("SYNTH runtime: startup observation complete after {} distinct phases; "
              "phase markers disabled",
              pump_trace_phases);
    pump_trace = PumpTrace::done;
}

// Flat P49 speech exchange, once per frame: the vanilla voice hold and exchange-long head tracking, both
// driven by the copied facing pair of the line playing now, or by the A86-4 player-attention slot between Send and
// the reply. Nothing here waits or reaches a worker.
void pump_speech_exchange(const std::shared_ptr<const synth::runtime::RuntimeFacingRequest>& facing,
                          const synth::config::Config& configuration, bool paused,
                          synth::core::SnapshotClock::time_point now) {
    synth::adapters::FlatSpeechExclusion::configure_hold(configuration.audio.vanilla_voice_restore_seconds,
                                                         configuration.audio.mute_listener_voice);
    synth::adapters::FlatSpeechExclusion::pump_holds(now);
    // B-4.1: Silence vanilla FO4 barks on NPCs held while waiting for an LLM/TTS reply.
    if (session && !paused) {
        for (const auto& held : session->pre_reply_voice_holds(now)) {
            (void)synth::adapters::FlatSpeechExclusion::silence_actor(held.actor);
        }
    }
    synth::adapters::FlatRechatExclusion::configure_hold(configuration.audio.vanilla_voice_restore_seconds,
                                                         configuration.audio.mute_listener_voice);
    synth::adapters::FlatRechatExclusion::pump_holds(now);
    auto& tracking = synth::HeadTracking::get();
    tracking.configure(configuration.audio.head_tracking,
                       std::chrono::seconds{configuration.audio.head_tracking_release_seconds});
    if (session) {
        session->set_post_speech_release(std::chrono::seconds{configuration.audio.head_tracking_release_seconds});
    }
    std::optional<synth::HeadTracking::Exchange> exchange;
    if (facing && !paused && !facing->cancellation.is_cancelled() && facing->generation == runtime->generation().value()) {
        exchange = synth::HeadTracking::Exchange{
            {facing->speaker.form_id, facing->speaker.origin_plugin, facing->speaker.playthrough_id},
            {facing->listener.form_id, facing->listener.origin_plugin, facing->listener.playthrough_id},
            facing->request_id, facing->turn_id, facing->utterance_id};
    }
    // A86-4: while no line plays, the NPC a player line was sent to looks at the player (the player is never turned).
    // Its own first reply line ends the slot here, and its facing pair keeps the same look.
    if (session) {
        const auto attending = session->attention(exchange ? &facing->cancellation : nullptr,
                                                  runtime->generation().value(), now);
        if (attending && !exchange && !paused) {
            exchange = synth::HeadTracking::Exchange{
                {attending->npc.form_id, attending->npc.origin_plugin, attending->npc.playthrough_id},
                {attending->player.form_id, attending->player.origin_plugin, attending->player.playthrough_id},
                {}, {}, {}};
        }
    }
    pump_head_tracking(now, exchange);
}

// Re-read after native capture or Send, which can leave a different draft pending.
bool chat_composing() noexcept {
    return flat_menu::active() || synth::ui::Chatbox::is_open() || synth::ui::Chatbox::has_submission();
}

// Game thread: resolve player-dropped items against registered Object NPCs and update their moved 0xFF reference.
void process_object_npc_drops(const std::vector<synth::adapters::FlatWorldEvents::DroppedItem>& dropped,
                              synth::core::SnapshotClock::time_point now) {
    if (dropped.empty() || !session || !runtime || !session->object_npcs_ready() || !session->has_object_npcs()) return;
    const auto* owner_session = session.get();
    const auto generation = runtime->generation();
    auto scene = runtime->capture_snapshot(now, synth::runtime::RuntimeCapturePurpose::actor_events);
    if (session.get() != owner_session || runtime->generation() != generation || !scene || scene->generation() != generation)
        return;
    for (const auto& drop : dropped) {
        const auto names = session->object_npc_names_for_base(drop.base_form_id, scene->loaded_plugins());
        if (names.empty()) continue;
        std::vector<synth::client::ObjectNpcs::DroppedItemCandidate> candidates;
        for (const auto& expected_name : names) {
            if (auto resolved = synth::adapters::flat_object_npc_hooks::resolve_dropped_item(
                    drop.reference_form_id, drop.base_form_id, expected_name)) {
                candidates.push_back(std::move(*resolved));
            }
        }
        if (!candidates.empty() &&
            session->on_object_npc_dropped(drop.base_form_id, scene->loaded_plugins(), candidates, scene.get())) {
            REX::INFO("SYNTH object_npc_moved base={:08X} from_event={}", drop.base_form_id, drop.reference_form_id != 0);
        }
    }
}

void pump_runtime_impl(bool& dub_checked) {
    if (pump_trace == PumpTrace::armed) {
        REX::INFO("SYNTH runtime: first post-session engine-update pump entered");
        pump_trace = PumpTrace::tracing;
        pump_trace_deadline = synth::core::SnapshotClock::now() + std::chrono::seconds{30};
    }
    synth::adapters::NativeFaultRecorder::phase("apply deferred lifecycle");
    bind_runtime_to_game_thread();
    apply_lifecycle(deferred_lifecycle.take());
    synth::adapters::commonlib::FlatInteractInspection::reconcile();
    if (!session || lifecycle.state() != synth::adapters::LifecycleState::ready) runtime->restore_music_safely();
    if (pip_vision_pending) {
        const char* cancel_reason = nullptr;
        if (lifecycle.state() != synth::adapters::LifecycleState::ready) cancel_reason = "lifecycle_not_ready";
        else if (!runtime || session.get() != pip_vision_pending->owner) cancel_reason = "session_changed";
        else if (runtime->generation().value() != pip_vision_pending->generation) cancel_reason = "generation_changed";
        else if (synth::adapters::commonlib::menu_mode_active()) cancel_reason = "menu_mode_active";
        else if (pip_vision_pending->retained && pip_vision_pending->retained->session.is_cancelled()) cancel_reason = "retained_session_cancelled";
        else if (synth::core::SnapshotClock::now() >= pip_vision_pending->deadline) cancel_reason = "deadline_expired";
        if (cancel_reason) {
            if (pip_vision_pending->isolated) {
                REX::WARN("SYNTH PipVision: cancelled pending isolated portrait (mode={} reason={} detail={} polls={} elapsed_ms={} req_gen={} cur_gen={})",
                    pip_vision_pending->mode, cancel_reason, isolated_portrait.last_poll_detail(),
                    isolated_portrait.poll_count(), isolated_portrait.last_elapsed_ms(),
                    isolated_portrait.last_request_generation(), isolated_portrait.last_observed_generation());
            }
            drop_pip_vision_capture();
        } else if (pip_vision_pending->frames != 0) {
            --pip_vision_pending->frames;
        }
    }
    const bool pause_for_prisma = (flat_menu::active() && !flat_menu::startup_active() && !flat_menu::interact_resuming()) ||
        flat_plugins_view::active() || flat_server_page::active() || flat_confirmation_view::pauses_game();
    synth::adapters::FlatMenuPause::sync(lifecycle.state() == synth::adapters::LifecycleState::ready &&
        (pause_for_prisma || synth::ui::Chatbox::is_open() || synth::ui::ControlMenu::is_open()));
    // Local options are readable even before a world/session is ready. No engine capture here.
    reload_settings_if_changed(synth::core::SnapshotClock::now(), false);
#if defined(SYNTH_PRISMA_F4)
    // Before a save, only the title menu owns this binding. Never capture a world or start a session here.
    flat_menu::collect_startup_probe();
    const auto at_title_screen = [] {
        using namespace std::literals;
        auto* ui = RE::UI::GetSingleton();
        return ui && ui->GetMenuOpen("MainMenu"sv) && !ui->GetMenuOpen("LoadingMenu"sv) &&
            !ui->GetMenuOpen("Console"sv) && !ui->GetMenuOpen("MessageBoxMenu"sv);
    };
    if (lifecycle.state() == synth::adapters::LifecycleState::loaded && local_configuration &&
        local_configuration->runtime.enabled && local_configuration->hotkeys.synth_control &&
        !synth::ui::MenuFramework::input_captured() && at_title_screen()) {
        if (flat_menu::startup_active()) {
            title_input.reset();
            flat_menu::pump_startup(runtime->generation(), local_configuration->server);
        } else if (title_input.title_control(local_configuration->hotkeys)) {
            (void)flat_menu::open_startup(runtime->generation());
        }
    } else {
        title_input.reset();
        if (flat_menu::startup_active()) flat_menu::close();
    }
    // The passive Recent Context viewer shows only during play: no game menu, chat, confirmation, SYNTH page or server page has the screen.
    const bool hud_clear = lifecycle.state() == synth::adapters::LifecycleState::ready && session && local_configuration &&
        !flat_menu::active() && !flat_plugins_view::active() && !flat_server_page::active() && !flat_confirmation_view::active() &&
        !synth::ui::MenuFramework::input_captured() &&
        !synth::ui::Chatbox::is_open() && !synth::ui::ControlMenu::is_open() &&
        !synth::adapters::commonlib::menu_mode_active() && synth::adapters::commonlib::world_ready_for_capture();
    if (local_configuration) synth::ui::init_recent_context_enabled(local_configuration->hud_corners.recent);
    flat_menu::recent::pump(hud_clear && synth::ui::is_recent_context_enabled(),
        runtime->generation().value(), local_configuration ? local_configuration->hud_corners.context : 4);
    // The passive Info HUD (SYNTH/status_hud.html): 500 ms local diffed poll (zero HTTP calls), masked immediately on any menu/modal.
    {
        static auto next_info_poll = synth::core::SnapshotClock::time_point{};
        static bool info_was_shown = false;
        const bool show_info = hud_clear && synth::ui::is_info_hud_enabled();
        if (!show_info) {
            info_was_shown = false;
            next_info_poll = {};
            const auto dock_gen = (lifecycle.state() == synth::adapters::LifecycleState::ready && runtime)
                ? runtime->generation().value() : 0ULL;
            flat_menu::info_hud::pump(false, dock_gen, {});
        } else {
            const auto info_now = synth::core::SnapshotClock::now();
            if (!info_was_shown || info_now >= next_info_poll) {
                next_info_poll = info_now + std::chrono::milliseconds{500};
                info_was_shown = true;
                flat_menu::info_hud::State info_state{};
                info_state.speaking = session->playback_frame().has_value();
                info_state.corner = local_configuration->hud_corners.status;
                info_state.stacked = synth::ui::prisma_recent_shown.load(std::memory_order_relaxed) &&
                    local_configuration->hud_corners.status == local_configuration->hud_corners.context;
                if (const auto raw_handle = synth::adapters::FlatPickedReference::read(); raw_handle && *raw_handle != 0) {
                    RE::ObjectRefHandle handle;
                    static_assert(sizeof(handle) == sizeof(std::uint32_t));
                    std::memcpy(static_cast<void*>(&handle), &*raw_handle, sizeof(handle));
                    if (auto reference = handle.get(); reference && reference->As<RE::Actor>() &&
                        reference->GetFormID() != 0x14 && !reference->IsDeleted() && !reference->IsDisabled()) {
                        const char* display = reference->GetDisplayFullName();
                        if (display && *display) {
                            info_state.target_name = std::string{display};
                            std::string playthrough;
                            try { playthrough = synth::adapters::commonlib::playthrough_id(); } catch (...) {}
                            info_state.target_registration = session->actor_registration_state(
                                reference->GetFormID(), synth::adapters::commonlib::origin_plugin(*reference), playthrough);
                        }
                    }
                }
                const auto info_controls = session->control_state();
                if (info_controls.chat_modes) {
                    if (info_controls.selection.model_mode == "rotate") {
                        info_state.mode = "Rotate";
                    } else if (!info_controls.selection.model_mode.empty()) {
                        for (const auto& item : info_controls.chat_modes->items) {
                            if (item.key == info_controls.selection.model_mode && !item.name.empty()) {
                                info_state.mode = item.name;
                                break;
                            }
                        }
                    }
                } else {
                    const auto& slot_names = synth::ui::llm_models;
                    const auto idx = std::clamp<std::uint64_t>(info_controls.selection.model_slot, 1, slot_names.size()) - 1;
                    info_state.mode = slot_names[idx].label;
                }
                if (info_state.target_registration == "active") {
                    for (const auto& opt : synth::ui::chat_modes) {
                        if (opt.value == info_controls.selection.mode && opt.label && *opt.label) {
                            info_state.profile = opt.label;
                            break;
                        }
                    }
                }
                if (!info_state.speaking) {
                    if (const auto chat_st = session->chat_status(); chat_st.pending > 0) {
                        info_state.waiting_for = !chat_st.speaker.empty()
                            ? chat_st.speaker
                            : (info_state.target_name ? *info_state.target_name : std::string{"NPC"});
                    }
                }
                flat_menu::info_hud::pump(true, runtime->generation().value(), info_state);
            }
        }
    }
#endif
#if defined(SYNTH_WITH_F4SE) && !defined(SYNTH_WITH_F4SEVR) && defined(SYNTH_FLAT_POSITION_FIXTURE) && SYNTH_FLAT_POSITION_FIXTURE == 1
    if (session && lifecycle.state() != synth::adapters::LifecycleState::ready) session->publish_snapshot_reader(false);
#endif
    if (lifecycle.state() != synth::adapters::LifecycleState::ready) {
        dialogue_subtitles.present({});
        synth::integration::external_requests.set_available(false);
        return;
    }
    const auto now = synth::core::SnapshotClock::now();
    const auto world_ready = synth::adapters::commonlib::world_ready_for_capture();
    // Note capture is a safety path, not startup work: while the world is ready the verified game-thread pump registers
    // the menu sink, drops stale candidates and admits a read every frame, also during the startup dwell and while
    // BookMenu holds off session startup. An admitted read is a copied value kept until a session of its generation takes
    // it below; dwell and unready-world frames keep it, and a generation change discards it at drain.
    if (world_ready) {
        if (auto note_read = synth::adapters::FlatReadableNotes::pump(runtime->generation().value())) {
            // A book or magazine opened from the Pip-Boy also becomes a reading event; the note path is unchanged.
            synth::adapters::FlatReadingEvents::offer_inventory_read(note_read->book_form_id, note_read->body, now);
            pending_note_reads.push(std::move(*note_read));
        }
    } else {
        synth::adapters::FlatReadableNotes::invalidate();
    }
#if defined(SYNTH_WITH_F4SE) && !defined(SYNTH_WITH_F4SEVR) && defined(SYNTH_FLAT_POSITION_FIXTURE) && SYNTH_FLAT_POSITION_FIXTURE == 1
    // The ordinary pause flags update after dispatcher drain. Check this frame before any read.
    if (session) session->publish_snapshot_reader(now >= runtime_ready_after && world_ready &&
        !synth::adapters::commonlib::menu_mode_active() && !synth::ui::Chatbox::is_open() &&
        !synth::ui::ControlMenu::is_open());
#endif
    if (now < runtime_ready_after || !world_ready) {
        if (session) session->invalidate_schedule_handoffs();
        runtime->restore_music_safely();
        flat_menu::close();
        flat_menu::info_hud::hide();
        flat_confirmation_view::close();
        flat_plugins_view::close();
        flat_server_page::close();
        dialogue_subtitles.present({});
        synth::adapters::FlatInventoryChanges::invalidate();
        synth::adapters::FlatActorEvents::invalidate();actor_event_binder.reset();actor_event_epoch=0;
        if (session) session->observe_player_events(std::nullopt);
        synth::integration::external_requests.set_available(false);
        return;
    }
    trace_pump_phase("dispatcher drain");
    (void)dispatcher->drain();
    // Optional, explicitly armed station diagnostics are independent of server/dialogue readiness.
    radio_probe.tick(*runtime, now);
    if (const auto report = radio_probe.take_report(); !report.empty())
        REX::INFO("SYNTH radio probe: {}", report);
    trace_pump_phase("menu and combat query");
    const auto menu_mode = synth::adapters::commonlib::menu_mode_active();
    const auto external_menu_mode = synth::adapters::commonlib::external_menu_mode_active();
    // The in-game server page, Plugins window, and shared Confirmation dialog close with the game they were opened in and when an external game menu opens.
    if (const auto notice = flat_server_page::pump(runtime->generation(), external_menu_mode || !session)) present_notification(notice);
    flat_confirmation_view::pump(runtime->generation(), external_menu_mode || !session || flat_menu::active() ||
        flat_plugins_view::active() || flat_server_page::active() || synth::ui::MenuFramework::input_captured());
    if (const auto plugins_result = flat_plugins_view::pump(runtime->generation(), external_menu_mode || !session);
        plugins_result.notice || plugins_result.sync_refresh_needed || !plugins_result.open_web_page_url.empty()) {
        if (plugins_result.notice) present_notification(plugins_result.notice);
        if (plugins_result.sync_refresh_needed && session) session->request_plugin_sync_refresh();
        if (!plugins_result.open_web_page_url.empty() &&
            !flat_server_page::request(plugins_result.open_web_page_url, runtime->generation())) {
            ShellExecuteA(nullptr, "open", plugins_result.open_web_page_url.c_str(), nullptr, nullptr, SW_SHOWNORMAL);
        }
    }
    if(menu_mode)synth::adapters::commonlib::FlatWaitPackage::note_menu_pause(now);
    else synth::adapters::FlatRestEvents::note_menu_free(); // Smart Wait: read the calendar as the Wait menu closes.
    if (!session || menu_mode) dialogue_subtitles.present({});
    if (menu_mode) synth::adapters::FlatPickedReference::invalidate();
    else synth::adapters::FlatPickedReference::arm();
    const auto player_in_combat = synth::adapters::commonlib::player_in_combat();
    if (!session) pump_head_tracking(now, std::nullopt);
    // kPostLoadGame can arrive while Fallout still owns a loading/menu transition.
    // Player, cell and camera pointers are already valid then, but deep capture and
    // network-session startup must wait until ordinary gameplay has remained active.
    // Re-arm the existing dwell deadline on every menu frame so one transient
    // menu-free update cannot start SYNTH in the middle of a load.
    if (!session && menu_mode) {
        runtime_ready_after = now + std::chrono::seconds{2};
        return;
    }
    // Local alias recovery and release must not depend on a connected backend or another conversation.
    // The world/menu dwell checks above already excluded unstable load frames.
    if (!session || !session->connection_ready() || session->halting()) {
        synth::adapters::commonlib::FlatConversationApproach::update({},false);
        synth::adapters::commonlib::FlatSocialVisit::cancel_all();
        synth::adapters::commonlib::FlatNpcAction::cancel_route();
        synth::adapters::commonlib::FlatWaitPackage::cancel_all();
    }
    synth::adapters::commonlib::FlatWaitPackage::tick(now);
    if (const auto* active_cfg = local_configuration ? local_configuration.get() : (session ? &session->configuration() : nullptr)) {
        const auto& ext = active_cfg->extended;
        synth::adapters::commonlib::FlatOrderAction::configure_seat(
            ext.seat_search_radius, ext.seat_max_height_delta, ext.seat_duration_game_hours,
            ext.seat_allow_owned);
    }
    synth::adapters::commonlib::FlatOrderAction::tick(now);
    synth::adapters::commonlib::FlatConversationApproach::tick(now);
    synth::adapters::commonlib::FlatSocialVisit::tick(now);
    synth::adapters::commonlib::FlatNpcAction::tick_schedule(now, runtime->generation());
    trace_pump_phase("settings revision check");
    reload_settings_if_changed(now);
    trace_pump_phase("session adoption");
    adopt_session_result(now);
    const auto present_connection = [](std::string_view message) {
        using Notice = synth::client::ConnectionNotice;
        if (message == Notice::unreachable || message == Notice::still_down) {
            REX::INFO("SYNTH notification: {}", message);
            connection_warning = message;
            return;
        }
        if (message == Notice::restored) connection_warning.clear();
        present_notification(message);
    };
    const auto* watched = local_configuration ? &local_configuration->server : session ? &session->configuration().server : nullptr;
    if (watched) connection_watch.pump(*watched, now, present_connection);
    // Set when the warning box is queued, so no other SYNTH message box opens in the same frame.
    bool connection_box_shown = false;
    if (!connection_warning.empty() && watched && !menu_mode && !player_in_combat && !synth::ui::MenuFramework::input_captured()) {
        const auto notice = std::exchange(connection_warning, {});
        const auto headline = notice == synth::client::ConnectionNotice::unreachable ? "Can't reach the SYNTH server."
                                                                                     : "The SYNTH server is still not reachable.";
        const auto body = std::string{headline} + "\nServer Address (BaseUrl): " + watched->base_url +
            "\n\nStart the SYNTH server and check BaseUrl (Server Address) in SYNTH Settings, or in F4SE/Plugins/SYNTH_custom.ini / SYNTH.ini (in MO2 it may be in the Overwrite folder).";
        // Only OK: prefer PrismaUI confirmation view when available, falling back to native MessageBoxMenu
        // both when opening fails immediately and if the view fails before becoming visible.
        connection_box_shown = flat_confirmation_view::available() &&
            flat_confirmation_view::open_warning(flat_confirmation_view::Kind::connection, body, runtime->generation(), {},
                [body, notice] {
                    if (!synth::adapters::commonlib::show_message_box(
                            "SYNTH Connection Warning", body, {"OK"}, [](std::uint8_t) {})) {
                        present_notification(notice);
                    }
                });
        if (!connection_box_shown) {
            connection_box_shown = synth::adapters::commonlib::show_message_box(
                "SYNTH Connection Warning", body, {"OK"}, [](std::uint8_t) {});
        }
        if (!connection_box_shown) present_notification(notice);
    }
    if (session && session->initialization_failed()) {
        session->drain_notifications(present_notification);
        invalidate_sessions();
        (void)runtime->invalidate();
        publish_ui_configuration();
        runtime_ready_after = now + std::chrono::seconds{5};
        present_notification("SYNTH connection failed; retrying in 5 seconds");
        return;
    }
    const bool stop_requested = session && synth::ui::Chatbox::take_stop_request();
    if (session) {
        const auto& configuration = session->configuration();
        synth::adapters::commonlib::flat_hearing_walls = {configuration.activation.walls_block_hearing,
            configuration.activation.interior_hearing_distance, configuration.activation.exterior_hearing_distance};
        const auto runtime_paused = synth::ui::Chatbox::is_open() || synth::ui::ControlMenu::is_open() ||
            (configuration.behavior.pause_dialogue_in_menus && menu_mode);
        if (stop_requested) {
            ++synth::adapters::commonlib::FlatInteractInspection::exchangeEpoch;
            cancel_control_wait();
            synth::adapters::commonlib::FlatWaitPackage::cancel_all();
            session->stop_dialogue();
        }
        if (synth::adapters::commonlib::FlatGiftMenu::take_exchange_failure(runtime->generation()))
            present_notification("SYNTH exchange unavailable.");
        session->set_composing(chat_composing());
        session->set_runtime_paused(runtime_paused);
        // Queued even while BookMenu pauses dialogue or the server is still connecting; delivery waits for the grant
        // and a fresh scene after the pause ends.
        pending_note_reads.drain(runtime->generation().value(),
            [&](synth::adapters::FlatReadableNotes::Read read) { return session->observe_note_read(std::move(read)); },
            [&](std::uint64_t generation) { return session->inherit_unconfirmed_note_read(generation); });
        synth::FlatActorPositions::observeBarter(runtime->generation().value());
        session->observe_game_frame(menu_mode);
        if (runtime_paused && profile_timer_paused_at.time_since_epoch().count() == 0) {
            profile_timer_paused_at = now;
        } else if (!runtime_paused && profile_timer_paused_at.time_since_epoch().count() != 0) {
            next_profile_refresh += now - profile_timer_paused_at;
            profile_timer_paused_at = {};
        }
        if (player_in_combat && !player_was_in_combat &&
            session->cancels_dialogue_on_combat()) {
            session->interrupt_dialogue_for_combat();
            desktop_input.reset();
            drop_pip_vision_capture();
        }
        player_was_in_combat = player_in_combat;
        session->observe_player_combat(player_in_combat);
        trace_pump_phase("session pump");
        if (const auto caption = session->presentation_capture_candidate(now)) {
            const auto* owner = session.get();
            const auto generation = runtime->generation();
            const auto& actors = caption->admission->actors;
            auto snapshot = actors.empty() ? runtime->capture_snapshot(now)
                : runtime->capture_actor_snapshot(now,actors.front().form_id);
            if (session.get() != owner || runtime->generation() != generation) return;
            session->submit_presentation_capture(caption,snapshot);
        }
        if (const auto admission = session->filler_capture_candidate()) {
            const auto* owner = session.get();
            const auto generation = runtime->generation();
            std::shared_ptr<const synth::core::RuntimeSnapshot> live;
            if (!menu_mode && !player_in_combat && session->filler_quiet()) {
                try {
                    live = runtime->capture_actor_snapshot(now, admission->scene.actors.front().form_id);
                } catch (...) { /* Missing native evidence retires only the optional voice. */ }
            }
            if (session.get() != owner || runtime->generation() != generation) return;
            session->submit_filler_capture(admission, chat_composing() ? nullptr : live);
        }
        session->pump(runtime->generation().value(), *runtime);
        // identity.runtime_actors: name asked-for 0xFF actors and check a load's names here, then let the session send them.
        synth::adapters::commonlib::pump_runtime_actors();
        try {
            if (auto playthrough = synth::adapters::commonlib::playthrough_id(); !playthrough.empty()) {
                session->pump_object_npcs(playthrough);
                session->pump_runtime_actors(std::move(playthrough));
            }
            session->pump_plugin_sync([](const synth::PluginSync::SettingsChangedNotification& note) {
                synth::adapters::commonlib::dispatch_plugin_settings_changed(note);
            });
        } catch (...) {}
        // The location catalog export: starts on the Control menu, the init verdict or the server's hint; one batch per answer.
        if (runtime->location_catalog_available()) {
            // playthrough_id() throws until the save identity resolves; until then there is no playthrough to export for.
            std::string playthrough;
            try { playthrough = synth::adapters::commonlib::playthrough_id(); } catch (const std::exception&) {}
            session->pump_location_catalog(*runtime, playthrough);
        }
        // Initialize SYNTH from Utilities: starts each export in turn once the one before it has ended.
        session->pump_initialize();
        if (const auto locations = session->location_export_status(); locations != control_locations_status) {
            control_locations_status = locations;
            synth::ui::ControlMenu::publish_locations(locations, session->location_export_running());
        }
        if (save_created_pending.exchange(false, std::memory_order_acq_rel)) {
            auto playthrough = synth::adapters::commonlib::playthrough_id();
            if (!playthrough.empty()) session->notify_save_created(std::move(playthrough));
        }
        // session.save_rollback: after loading an older save, ask Keep or Delete about the later history once the player is
        // out of combat and every menu (SYNTH's own windows included). Tries PrismaUI first, falling back to the game's message box.
        bool rollback_asked = false;
        try {
            if (auto playthrough = synth::adapters::commonlib::playthrough_id(); !playthrough.empty()) {
                const auto gen = runtime->generation().value();
                const auto player_dead_or_bleeding = []() noexcept {
                    const auto* player = RE::PlayerCharacter::GetSingleton();
                    return !player || player->IsDead(false) || player->lifeState != 0;
                }();
                const auto player_busy = player_in_combat || player_dead_or_bleeding;
                if (player_busy && synth::RollbackPrompt::get().withdraw_busy(gen)) {
                    flat_confirmation_view::close_rollback();
                }
                const auto foreground = []() noexcept {
                    DWORD process{};
                    return GetWindowThreadProcessId(GetForegroundWindow(), &process) && process == GetCurrentProcessId();
                };
                const auto clear = !connection_box_shown && !menu_mode && !player_busy &&
                    !synth::ui::MenuFramework::input_captured() &&
                    !flat_menu::active() && !flat_plugins_view::active() &&
                    !flat_server_page::active() && !flat_confirmation_view::active() && foreground();
                session->pump_save_rollback(std::move(playthrough), gen, clear,
                    [&rollback_asked, runtime_gen = runtime->generation()](const synth::RollbackPrompt::Offer& offer) {
                        rollback_asked = true;
                        const auto kind = offer.confirming
                            ? flat_confirmation_view::Kind::rollback_delete
                            : flat_confirmation_view::Kind::rollback;
                        const bool shown_in_view = flat_confirmation_view::open_rollback(
                            kind, synth::RollbackPrompt::title(offer), synth::RollbackPrompt::message(offer), runtime_gen,
                            [offer](flat_confirmation_view::RollbackAnswer ans) {
                                if (ans == flat_confirmation_view::RollbackAnswer::interrupted) {
                                    synth::RollbackPrompt::get().interrupted(offer);
                                } else if (ans == flat_confirmation_view::RollbackAnswer::keep) {
                                    synth::RollbackPrompt::get().answered(offer, synth::RollbackPrompt::BUTTON_KEEP);
                                } else if (ans == flat_confirmation_view::RollbackAnswer::discard) {
                                    synth::RollbackPrompt::get().answered(offer, synth::RollbackPrompt::BUTTON_DELETE);
                                } else {
                                    synth::RollbackPrompt::get().answered(offer, synth::RollbackPrompt::BUTTON_LATER);
                                }
                            });
                        if (shown_in_view) {
                            synth::RollbackPrompt::get().mark_shown(synth::RollbackPrompt::Stage::IN_VIEW);
                            REX::INFO("SYNTH save rollback: {} events after the loaded save asked via PrismaUI", offer.events);
                            return;
                        }
                        const auto shown = synth::adapters::commonlib::show_message_box(synth::RollbackPrompt::title(offer), synth::RollbackPrompt::message(offer),
                            synth::RollbackPrompt::buttons(offer), [offer](std::uint8_t button) { synth::RollbackPrompt::get().answered(offer, button); });
                        if (shown) {
                            synth::RollbackPrompt::get().mark_shown(synth::RollbackPrompt::Stage::IN_BOX);
                        } else {
                            synth::RollbackPrompt::get().mark_failed();
                        }
                        REX::INFO("SYNTH save rollback: {} events after the loaded save {}", offer.events, shown ? "asked" : "not asked (no message box)");
                    });
            }
        } catch (...) {}
        // Background Life courier (bgl.letter.deliver): a letter the server handed over is announced in the game's message box
        // once the player has been out of combat and every menu for a few seconds; Read opens it page by page. Never in the
        // same frame as the rollback question.
        bool letter_shown = false;
        try {
            std::string playthrough;
            try { playthrough = synth::adapters::commonlib::playthrough_id(); } catch (const std::exception&) {}
            auto& letters = synth::BglLetterInbox::get();
            const auto generation = playthrough.empty() ? 0 : runtime->generation().value();
            letters.bind(playthrough, generation);
            const auto clear = !rollback_asked && !connection_box_shown && !menu_mode && !player_in_combat &&
                               !synth::ui::MenuFramework::input_captured();
            if (const auto box = letters.poll(generation, clear, synth::BglLetterInbox::Clock::now())) {
                letter_shown = true;
                const auto shown = synth::adapters::commonlib::show_message_box(box->header, box->body, box->buttons,
                    [box = *box](std::uint8_t button) { synth::BglLetterInbox::get().answered(box, button); });
                // Without a message box the letter waits for a later offer (or the page ends).
                if (!shown) letters.answered(*box, 0xFF);
                REX::INFO("SYNTH Background Life letter {}: {} {}", box->letterId, box->courier ? "courier" : "page",
                          shown ? "shown" : "not shown (no message box)");
            }
        } catch (...) {}
        // The courier's fee (bgl.letter.collect): asked in the same way, never in the frame of another box. The caps are taken on
        // the first clear frame after Pay.
        try {
            std::string playthrough;
            try { playthrough = synth::adapters::commonlib::playthrough_id(); } catch (const std::exception&) {}
            auto& fees = synth::BglCourierFees::get();
            const auto generation = playthrough.empty() ? 0 : runtime->generation().value();
            fees.bind(playthrough, generation);
            const auto clear = !rollback_asked && !letter_shown && !connection_box_shown && !menu_mode && !player_in_combat &&
                               !synth::ui::MenuFramework::input_captured();
            if (const auto due = fees.beginCharge(generation, clear)) {
                const auto [state, taken] = synth::FlatCourierFee::charge(due->caps);
                fees.finish(*due, state, taken);
                // `agreed` is tried again on the next clear frame, so it is not logged.
                if (state != synth::BglCourierFees::State::agreed)
                    REX::INFO("SYNTH courier fee of letter {}: {} of {} caps taken{}", due->letterId, taken, due->caps,
                              state == synth::BglCourierFees::State::unknown ? ", not verified" : "");
            } else if (const auto box = fees.poll(generation, clear, synth::BglCourierFees::Clock::now(), &synth::FlatCourierFee::carried)) {
                const auto shown = synth::adapters::commonlib::show_message_box(box->header, box->body, box->buttons,
                    [box = *box](std::uint8_t button) { synth::BglCourierFees::get().answered(box, button); });
                if (!shown) fees.answered(*box, synth::BglCourierFees::NOT_SHOWN);
                REX::INFO("SYNTH courier fee of letter {}: {}", box->letterId, shown ? "asked" : "not asked (no message box)");
            }
        } catch (...) {}
        if (const auto clock = synth::adapters::commonlib::FlatNpcAction::game_clock(); clock && !synth::adapters::commonlib::menu_mode_active()) {
            synth::client::ScheduleEvidence evidence;
            const auto stays = session->pump_npc_schedules(*runtime, {clock->first, clock->second}, evidence);
            if (evidence.estimates_due) REX::INFO("SYNTH schedules: {} simulated trips due, arrival unconfirmed", evidence.estimates_due);
            if (evidence.simulated_stay_minutes) REX::INFO("SYNTH schedules: {} simulated minutes on site, unconfirmed", evidence.simulated_stay_minutes);
            if (evidence.walk_handoffs) REX::INFO("SYNTH schedules: {} projected stops still need a loaded walk", evidence.walk_handoffs);
            if (evidence.holds_finished) REX::INFO("SYNTH schedules: {} verified holds lasted to work end", evidence.holds_finished);
            if (evidence.holds_verified) REX::INFO("SYNTH schedules: {} work holds physically verified", evidence.holds_verified);
            if (stays) REX::INFO("SYNTH schedules: {} work stays completed by position samples on day {} minute {}", stays, clock->first, clock->second);
        } else {
            session->invalidate_schedule_handoffs();
        }
        // In-game chat panel (P48): the status HUD line, then the chatbox's History, Delete, scene note and Continue orders.
        synth::ChatPanel::get().publishStatus(session->chat_status());
        session->pump_chat_panel(synth::adapters::commonlib::playthrough_id(), runtime->generation().value(),
                                 [&] { return runtime->capture_snapshot(now); });
        if (session->social_task_capture_due(now)) {
            const auto* owner=session.get();
            const auto generation=runtime->generation();
            auto social_snapshot=runtime->capture_snapshot(now);
            if (session.get()!=owner || runtime->generation()!=generation) return;
            session->pump_social_tasks(std::move(social_snapshot),*runtime);
        }
        log_conversation_trace();
        if (const auto target=session->rechat_capture_target()) {
            const auto* owner=session.get();
            const auto generation=runtime->generation();
            auto snapshot=runtime->capture_actor_snapshot(now,target->form_id);
            if (!snapshot) snapshot=runtime->capture_snapshot(now);
            if (session.get()!=owner || runtime->generation()!=generation) return;
            session->submit_rechat_capture(std::move(snapshot),*target);
        }
        // A voice line that opened with another nearby NPC's name: recheck that NPC and re-send the transcript as text.
        if (const auto form=session->take_speech_retarget_form()) {
            const auto* owner=session.get();
            const auto generation=runtime->generation();
            auto snapshot=runtime->capture_actor_snapshot(now,*form);
            if (!snapshot) snapshot=runtime->capture_snapshot(now);
            if (session.get()!=owner || runtime->generation()!=generation) return;
            (void)session->submit_speech_retarget(std::move(snapshot));
        }
        if (const auto probe=session->autochat_departure_probe(now)) {
            const auto* owner=session.get();
            const auto generation=runtime->generation();
            const auto observed=runtime->observe_conversation_actor(now,probe->actor);
            if (session.get()!=owner || runtime->generation()!=generation) return;
            session->submit_autochat_departure(*probe,observed);
        }
        if (!menu_mode && !runtime_paused) {
            if (const auto observer=session->enemy_awareness_capture_target(now,player_in_combat)) {
                const auto* owner=session.get();const auto generation=runtime->generation();
                const auto epoch=synth::adapters::FlatPickedReference::stamp();
                const auto captured=synth::adapters::commonlib::background_enemy_awareness(*observer);
                if (session.get()!=owner || runtime->generation()!=generation ||
                    synth::adapters::FlatPickedReference::stamp()!=epoch ||
                    lifecycle.state()!=synth::adapters::LifecycleState::ready) return;
                session->observe_enemy_awareness(*observer,captured,generation.value(),now);
            }
        }
        trace_pump_phase("face animation");
        if (auto* ui = RE::UI::GetSingleton(); ui && ui->GetMenuOpen(RE::BSFixedString{"DialogueMenu"})) {
            (void)session->clear_return_greetings_for_dialogue();
        }
        const auto playback_frame = session->playback_frame();
        const auto caption = session->subtitle_frame(
            runtime->generation().value(), playback_frame, runtime_paused || menu_mode, now);
        const bool caption_accepted = dialogue_subtitles.present(configuration.behavior.show_subtitles ? caption : nullptr);
        if (caption && configuration.behavior.show_subtitles && caption->recent_npc_pending &&
            !caption->cancellation.is_cancelled() && !caption->scene_rejected()) {
            caption->recent_npc_pending = false;
            synth::ChatPanel::get().addRecent(caption->generation, false, caption->speaker, caption->text,
                                               session->recent_context_token(caption->spectator_revision));
        }
        const auto facing_request = playback_frame ? playback_frame->facing : caption ? caption->facing : nullptr;
        if (const auto result = speech_facing.pump(facing_request, *runtime)) {
            const auto& facing = *facing_request;
            REX::INFO("SYNTH facing: request={} utterance={} speaker={:08X} listener={:08X}: {}",
                facing.request_id, facing.utterance_id, facing.speaker.form_id, facing.listener.form_id, result->detail);
        }
        const auto accent = synth::adapters::commonlib::FlatGesture::pump(caption, runtime->generation().value(),
            configuration.audio.speech_gestures, menu_mode || runtime_paused,
            configuration.audio.gesture_expressions, caption_accepted);
        synth::adapters::commonlib::FlatDrunkStumble::pump(caption, runtime->generation().value(),
            configuration.audio.drunk_stumbles, menu_mode || runtime_paused, playback_frame.has_value());
        face_animation.pump(playback_frame,
                            configuration.audio.lip_animation_resolution,
                            configuration.audio.lip_animation_intensity,
                            now, *runtime, playback_frame || caption_accepted ? accent : nullptr,
                            configuration.audio.expression_hold_seconds, caption);
        pump_speech_exchange(facing_request, configuration, menu_mode || runtime_paused, now);
        session->drain_notifications(present_notification);
        if (session->halt_complete()) {
            synth::HeadTracking::get().configure(false, std::chrono::seconds{0});
            pump_head_tracking(now, std::nullopt);
            retire_session();
            publish_ui_configuration();
            if (runtime) face_animation.reset(*runtime);
            return;
        }
        if (session->halting()) {
            synth::core::quest_choices.cancel();
            flat_menu::close();
            synth::adapters::FlatInventoryChanges::invalidate();
            synth::adapters::FlatActorEvents::invalidate();actor_event_binder.reset();actor_event_epoch=0;
            synth::adapters::FlatQuestEvents::invalidate();
            synth::integration::external_requests.set_available(false);
            return;
        }
        // Rest starts feed automatic diaries and a held Smart Wait description.
        if ((session->automatic_diary_ready() || session->smart_wait_held()) && synth::adapters::FlatRestEvents::available()) {
            synth::adapters::FlatRestEvents::arm();
        } else {
            synth::adapters::FlatRestEvents::invalidate();
        }
        if (session->quest_events_ready()) synth::adapters::FlatQuestEvents::arm();
        else synth::adapters::FlatQuestEvents::invalidate();
        if (!menu_mode) {
            static std::uint64_t last_dropped_total{};
            const auto dropped_total = synth::adapters::FlatRestEvents::dropped_total();
            if (dropped_total != last_dropped_total) {
                last_dropped_total = dropped_total;
                REX::WARN("SYNTH rest observation: process-wide buffer/contended callback drops {}; these are not rest events", dropped_total);
            }
        }
        switch (synth::ui::Chatbox::take_voice_action()) {
        case synth::ui::VoiceAction::import_all: session->import_voice_samples(); break;
        case synth::ui::VoiceAction::cancel: session->cancel_voice_samples(); break;
        default: break;
        }
        synth::ui::Chatbox::publish_voice_status(session->voice_sample_status());
    }
    try {
        if (!session) {
            if (pending_session_request != 0 || runtime_disabled) return;
            REX::INFO("SYNTH runtime: beginning stable menu-free bootstrap capture");
            const auto lifetime = synth::adapters::commonlib::save_context_store.lifetime();
            auto snapshot = runtime->capture_snapshot(
                now, synth::runtime::RuntimeCapturePurpose::bootstrap);
            REX::INFO("SYNTH runtime: bootstrap capture complete");
            queue_session_initialization(snapshot, lifetime);
            // Trace the next pump after the handoff that previously froze. The
            // coordinator now owns configuration I/O, worker startup and HTTP.
            if (pump_trace == PumpTrace::idle) pump_trace = PumpTrace::armed;
            player_was_in_combat = player_in_combat;
            return;
        }
        synth::adapters::FlatInventoryChanges::arm();
        if (const auto revision = synth::adapters::FlatInventoryChanges::revision();
            revision && *revision != inventory_change_revision) {
            inventory_change_revision = *revision;
            player_inventory_refresh.mark_dirty(runtime->generation().value(), now);
        }
        const auto capture_batch = runtime->capture_batch();
        trace_pump_phase("actor event activation");
        if (!session->actor_events_ready() || !synth::adapters::FlatActorEvents::available()) {
            synth::adapters::FlatActorEvents::invalidate();actor_event_binder.reset();actor_event_epoch=0;
        } else {
            if (!synth::adapters::FlatActorEvents::is_current(actor_event_epoch)) actor_event_binder.reset();
            if (!actor_event_binder) {
                const auto* owner_session=session.get();const auto generation=runtime->generation();
                const auto before_arm=synth::adapters::FlatActorEvents::stamp();
                auto arm_scene=runtime->capture_snapshot(synth::core::SnapshotClock::now(),synth::runtime::RuntimeCapturePurpose::actor_events);
                if (session.get()!=owner_session || runtime->generation()!=generation || !arm_scene ||
                    lifecycle.state()!=synth::adapters::LifecycleState::ready ||
                    synth::adapters::FlatActorEvents::stamp()!=before_arm || !synth::adapters::commonlib::world_ready_for_capture()) return;
                synth::adapters::FlatActorEvents::arm();actor_event_epoch=synth::adapters::FlatActorEvents::stamp();
                if (synth::adapters::FlatActorEvents::is_current(actor_event_epoch)) {
                    actor_event_binder=std::make_unique<synth::client::ActorEventSceneBinder>(
                        session->actor_event_session_id(),actor_event_epoch,std::move(arm_scene));
                    REX::INFO("SYNTH actor observation: armed owned epoch {}, generation {}",actor_event_epoch,generation.value());
                }
            }
            // Pip-Boy equipment changes remain observable; menu pause only defers delivery, not shallow source capture.
            if (actor_event_binder && session->actor_event_capture_ready()) {
                // A new save load forgets the previous load's dead; only a granted session watches them.
                if (resurrections_generation!=runtime->generation().value()) {
                    resurrections.reset();resurrections_generation=runtime->generation().value();
                }
                if (session->actor_resurrections_ready())
                    resurrections.poll(std::chrono::steady_clock::now(),[](std::uint32_t actor) {
                        return synth::adapters::FlatActorEvents::post_resurrected(actor);
                    });
                auto events=synth::adapters::FlatActorEvents::take();
                // Survival mode gives an illness by equipping its ALCH on the player; that is not the player using an aid
                // item, so it never reaches the equipment or player_consume history.
                {
                    std::size_t kept=0;
                    for (std::size_t i=0;i<events.size;++i) {
                        const auto& event=events.events[i];
                        if (event.actor==0x14 && (event.kind==synth::core::ActorEventKind::equipped ||
                            event.kind==synth::core::ActorEventKind::unequipped) &&
                            synth::adapters::FlatDetailEvents::illness_item(event.base_object)) continue;
                        events.events[kept++]=event;
                    }
                    events.size=kept;
                }
                if (events.size) {
                    const auto* owner_session=session.get();const auto generation=runtime->generation();
                    const auto capture_started=synth::core::SnapshotClock::now();
                    auto scene=runtime->capture_snapshot(capture_started,synth::runtime::RuntimeCapturePurpose::actor_events);
                    const auto records=std::span<const synth::core::ActorEvent>{events.events.data(),events.size};
                    scene=synth::adapters::commonlib::actor_event_scene(*runtime,std::move(scene),records);
                    const auto metadata=synth::adapters::commonlib::actor_event_metadata(*runtime,scene,records);
                    if (session.get()!=owner_session || runtime->generation()!=generation ||
                        !synth::adapters::FlatActorEvents::is_current(events.owner) || !actor_event_binder) return;
                    for (const auto& event : records) {
                        if (event.kind == synth::core::ActorEventKind::death && session->actor_resurrections_ready())
                            resurrections.remember(event.actor, event.observed_at);
                        if (event.actor == 0x14 && (event.kind == synth::core::ActorEventKind::equipped ||
                            event.kind == synth::core::ActorEventKind::unequipped))
                            player_inventory_refresh.mark_dirty(generation.value(), now);
                    }
                    const auto bound=actor_event_binder->bind(session->actor_event_session_id(),events.owner,scene,records,metadata,
                        synth::core::SnapshotClock::now());
                    const auto accepted=bound && session->observe_actor_events(bound);
                    actor_event_binding_losses+=bound?bound->rejected:events.size;
                    REX::DEBUG("SYNTH actor observation: {} scalars, {} bound, {} rejected, admitted {}, {} ms, generation {}",
                        events.size,bound?bound->events.size():0,bound?bound->rejected:events.size,accepted,
                        std::chrono::duration_cast<std::chrono::milliseconds>(synth::core::SnapshotClock::now()-capture_started).count(),generation.value());
                }
            }
        }
        session->pump_actor_events();
        {
            static std::array<std::uint64_t,4> previous{};
            static auto next_health=synth::core::SnapshotClock::time_point{};
            const std::array current{synth::adapters::FlatActorEvents::dropped_total(),
                synth::adapters::FlatActorEvents::unresolved_total(),actor_event_binding_losses,session->dropped_actor_events()};
            if (current!=previous && now>=next_health) {
                previous=current;next_health=now+std::chrono::seconds{5};
                REX::WARN("SYNTH actor observation losses: native {}, unresolved {}, binding {}, delivery {}",current[0],current[1],current[2],current[3]);
            }
        }
        trace_pump_phase("vanilla dialogue");
        using Vanilla = synth::adapters::FlatVanillaDialogue;
        const bool observe = session->observed_dialogue_ready();
        const bool dub = session->dubs_enabled();
        const bool choices = synth::core::quest_choices.wanted(now);
        // Voice My Dialogue Choices: off (the server's answer) reads and mutes nothing.
        const bool menu_voice = !stop_requested && !session->runtime_paused() &&
            session->player_menu_voice_wanted(runtime->generation().value(), Vanilla::player_dialogue_open());
        // Voice Silent Game Lines: off (the server's answer) looks up no files and holds no presses.
        const bool silent_lines = !stop_requested && !session->runtime_paused() &&
            session->silent_lines_wanted(runtime->generation().value());
        const auto dialogue_sample = observe || dub || choices || menu_voice || silent_lines ?
            Vanilla::sample(dub, silent_lines) : Vanilla::Sample{};
        if (menu_voice) {
            const bool known = dialogue_sample.status != Vanilla::Status::unavailable;
            if (session->observe_player_menu_voice(runtime->generation().value(),
                    known ? std::optional<unsigned>{dialogue_sample.player_info} : std::nullopt, dialogue_sample.player_text,
                    dialogue_sample.player_goodbye, dialogue_sample.status == Vanilla::Status::present))
                (void)synth::adapters::FlatSpeechExclusion::silence_player();
        }
        if (choices) {
            if (stop_requested || session->runtime_paused() || !observe ||
                !synth::adapters::commonlib::save_context_store.vanilla_dialogue(session_save_epoch).value_or(false))
                synth::core::quest_choices.cancel();
            else synth::adapters::FlatQuestChoices::sample(now, runtime->generation().value(), dialogue_sample);
        }
        if (dub) {
            session->observe_dub(runtime->generation().value(),
                dialogue_sample.status == Vanilla::Status::present ? &dialogue_sample.line : nullptr,
                dialogue_sample.status == Vanilla::Status::absent || dialogue_sample.status == Vanilla::Status::excluded,
                dialogue_sample.dub_voice, !stop_requested && !session->runtime_paused() && !menu_mode);
            dub_checked = true;
        }
        synth::adapters::FlatSilentLines::hold_choice(silent_lines && session->observe_silent_line(runtime->generation().value(),
            {dialogue_sample.status == Vanilla::Status::present ? &dialogue_sample.line : nullptr, dialogue_sample.silent,
             Vanilla::player_dialogue_open(), dialogue_sample.player_info}), synth::adapters::FlatSilentLines::Clock::now());
        if (!observe) {
            vanilla_dialogue_tracker.invalidate();vanilla_dialogue_session=nullptr;
        } else {
            const auto* owner_session=session.get();const auto generation=runtime->generation();
            if (vanilla_dialogue_session!=owner_session || vanilla_dialogue_generation!=generation.value()) {
                vanilla_dialogue_session=owner_session;vanilla_dialogue_generation=generation.value();
                vanilla_dialogue_tracker.arm(++vanilla_dialogue_epoch);
            }
            // At most one read lease per pump; the witness scan and scene capture run only on a new eligible line.
            const auto& sample = dialogue_sample;
            const auto owner=vanilla_dialogue_tracker.owner();
            using Status=synth::adapters::FlatVanillaDialogue::Status;
            if (sample.status==Status::absent) vanilla_dialogue_tracker.absent(owner);
            else if (sample.status==Status::excluded) vanilla_dialogue_tracker.excluded(owner);
            const bool fresh_line=sample.status==Status::present && vanilla_dialogue_tracker.present(owner,sample.line) &&
                sample.eligible;
            // A speech challenge result rides on the NPC's reply line; [RpgEvents] DetailEvents and the speech_events grant.
            if (fresh_line && session->speech_events_ready() && session->configuration().behavior.detail_events)
                synth::adapters::FlatSpeechChallengeEvents::note(sample.line,now);
            if (fresh_line && synth::adapters::commonlib::save_context_store.vanilla_dialogue(session_save_epoch).value_or(false)) {
                const auto serial=session->next_observed_dialogue_serial();
                bool accepted=false;
                if (session->observed_dialogue_capture_ready()) {
                    auto granted=synth::adapters::FlatVanillaDialogue::witnesses(sample.line);
                    auto scene=granted ? runtime->capture_snapshot(now,synth::runtime::RuntimeCapturePurpose::actor_events) : nullptr;
                    // Capture can re-enter lifecycle callbacks; a superseded owner keeps nothing.
                    if (session.get()!=owner_session || runtime->generation()!=generation) return;
                    // Witnesses keep the cell copied at collection; a different capture scene or epoch grants nothing.
                    if (scene && vanilla_dialogue_tracker.owner()==owner && scene->generation()==generation &&
                        scene->world() && scene->world()->scene && *scene->world()->scene==granted->scene &&
                        scene->world()->interior==granted->interior &&
                        scene->player().playthrough_id()==granted->line.speaker.playthrough_id) {
                        try {
                            auto capture=std::make_shared<synth::client::DialogueObservationDelivery::Capture>();
                            if (session->dialogue_topic_ready()) capture->topic_kind.emplace(sample.topic_kind);
                            capture->observation={serial,granted->line,{granted->scene,granted->interior,
                                scene->frame(),scene->game_time_ticks(),granted->witnesses}};
                            capture->scene=std::make_shared<const synth::core::RuntimeSnapshot>(
                                scene->with_event_actors(std::move(granted->actors)));
                            accepted=session->observe_dialogue(std::move(capture));
                        } catch (const std::invalid_argument&) {}
                    }
                }
                if (!accepted) ++vanilla_dialogue_losses;
                else
                    synth::ChatPanel::get().addRecent(generation.value(), true, sample.line.speaker.display_name, sample.line.text);
                REX::INFO("SYNTH vanilla dialogue: first observation {} speaker {:08X} info {:08X} admitted {} losses {}",
                    serial,sample.line.speaker.form_id,sample.line.topic_info_form_id,accepted,vanilla_dialogue_losses);
            }
            // Lines heard while the player is in a conversation of their own are never overheard.
            if (synth::adapters::FlatVanillaDialogue::player_dialogue_open()) session->reset_overheard();
        }
        session->pump_observed_dialogue();
        if (!session->reading_events_ready()) {
            synth::adapters::FlatReadingEvents::reset();reading_recents.clear();
        } else {
            // Reading happens inside menus that pause the world, so it is sampled on every pump like first-observed dialogue.
            if (session->reading_event_capture_ready()) {
                if (auto reading=synth::adapters::FlatReadingEvents::poll(now)) {
                    const auto owner_session=session.get();const auto generation=runtime->generation();
                    auto scene=runtime->capture_snapshot(now,synth::runtime::RuntimeCapturePurpose::actor_events);
                    // Capture can re-enter lifecycle callbacks; a superseded owner keeps nothing.
                    if (session.get()!=owner_session || runtime->generation()!=generation) return;
                    const bool fresh=scene && scene->generation()==generation &&
                        scene->player().playthrough_id()==synth::adapters::commonlib::playthrough_id() &&
                        reading_recents.fresh(reading->kind,reading->form_id,reading->title,now);
                    if (fresh) {
                        reading->serial=session->next_reading_serial();
                        const auto kind=reading->kind;const auto form=reading->form_id;const auto title=reading->title;
                        const bool accepted=session->observe_reading(scene,std::move(*reading));
                        // Only an accepted reading suppresses a re-read; a dropped one stays readable.
                        if (accepted) reading_recents.remember(kind,form,title,now);
                        else ++reading_losses;
                        REX::INFO("SYNTH reading: {} observation admitted {} losses {}",synth::core::reading_kind_name(kind),accepted,reading_losses);
                    }
                }
            }
            session->pump_reading_events();
        }
        if (!session->world_events_ready()) {
            const auto object_events = synth::adapters::FlatWorldEvents::take_object_container_events();
            synth::adapters::FlatWorldEvents::reset();
            synth::adapters::FlatDetailEvents::reset();
            synth::adapters::FlatActivationEvents::reset();
            synth::adapters::FlatPerkEvents::reset();
            synth::adapters::FlatMagazineEvents::reset();
            synth::adapters::FlatSpeechChallengeEvents::reset();
            synth::adapters::FlatDiscoveryEvents::reset();
            synth::adapters::FlatRadstormEvents::reset();
            synth::ModEvents::get().open(0);
            for (const auto& change : object_events.container_changes)
                (void)session->on_object_npc_changed(change.reference_form_id, change.base_form_id);
            if (!object_events.dropped_items.empty()) process_object_npc_drops(object_events.dropped_items, now);
        } else {
            const bool crimes=session->configuration().behavior.crime_events;
            if (crimes) synth::adapters::FlatWorldEvents::install_crimes();
            // Observers only copy form IDs; names, teammates and witnesses are read here on the game thread.
            auto polled=synth::adapters::FlatWorldEvents::poll(now,crimes,
                std::max(session->configuration().behavior.pickup_min_value,session->pickup_min_caps()));
            for (const auto& change : polled.container_changes)
                (void)session->on_object_npc_changed(change.reference_form_id, change.base_form_id);
            if (!polled.dropped_items.empty()) process_object_npc_drops(polled.dropped_items, now);
            // Small deeds only after the server's detail_events grant (settlement work and gathering after detail_events_v2,
            // addiction after detail_events_v3, survival illness after illness_events): an older server refuses the whole
            // list over them.
            const bool detail=session->detail_events_ready(), detail_v2=session->detail_events_v2_ready(),
                detail_v3=session->detail_events_v3_ready(), illness=session->illness_events_ready();
            if ((detail || detail_v2 || detail_v3 || illness) && session->configuration().behavior.detail_events)
                synth::adapters::FlatDetailEvents::poll(now,polled.events,detail,detail_v2,detail_v3,illness);
            else synth::adapters::FlatDetailEvents::reset();
            // Switches, buttons and levers only after the server's activation_events grant; [RpgEvents] DetailEvents covers them.
            if (session->activation_events_ready() && session->configuration().behavior.detail_events)
                synth::adapters::FlatActivationEvents::poll(now,polled.events);
            else synth::adapters::FlatActivationEvents::reset();
            // Perks taken only after the server's perk_events grant; [RpgEvents] DetailEvents covers them.
            if (session->perk_events_ready() && session->configuration().behavior.detail_events)
                synth::adapters::FlatPerkEvents::poll(now,polled.events);
            else synth::adapters::FlatPerkEvents::reset();
            // Perk magazines read only after the server's magazine_events grant; [RpgEvents] DetailEvents covers them. After
            // the pickup observer, so a magazine's pickup can become its read.
            if (session->magazine_events_ready() && session->configuration().behavior.detail_events)
                synth::adapters::FlatMagazineEvents::poll(now,polled.events);
            else synth::adapters::FlatMagazineEvents::reset();
            // Speech challenge results only after the server's speech_events grant; [RpgEvents] DetailEvents covers them.
            if (session->speech_events_ready() && session->configuration().behavior.detail_events)
                synth::adapters::FlatSpeechChallengeEvents::poll(now,polled.events);
            else synth::adapters::FlatSpeechChallengeEvents::reset();
            // Discovered places only after the server's discovery_events grant; [RpgEvents] DetailEvents covers them.
            if (session->discovery_events_ready() && session->configuration().behavior.detail_events)
                synth::adapters::FlatDiscoveryEvents::poll(now,polled.events);
            else synth::adapters::FlatDiscoveryEvents::reset();
            // Radstorm start and end only after the server's radstorm_events grant.
            if (session->radstorm_events_ready()) synth::adapters::FlatRadstormEvents::poll(now,polled.events);
            else synth::adapters::FlatRadstormEvents::reset();
            // Other mods' context events ride in the same batch, after the game's own, within the batch limit.
            auto& mod_events=synth::ModEvents::get();
            mod_events.open(runtime->generation().value());
            if (session->world_event_capture_ready() && polled.events.size()<synth::core::world_event_capacity)
                for (auto& event:mod_events.take(synth::core::world_event_capacity-polled.events.size(),now))
                    polled.events.push_back(std::move(event));
            if (!polled.events.empty() && session->world_event_capture_ready()) {
                const auto owner_session=session.get();const auto generation=runtime->generation();
                auto scene=runtime->capture_snapshot(now,synth::runtime::RuntimeCapturePurpose::actor_events);
                // Capture can re-enter lifecycle callbacks; a superseded owner keeps nothing.
                if (session.get()!=owner_session || runtime->generation()!=generation) return;
                if (scene && scene->generation()==generation &&
                    scene->player().playthrough_id()==synth::adapters::commonlib::playthrough_id()) {
                    for (auto& event:polled.events) event.serial=session->next_world_event_serial();
                    const auto count=polled.events.size();
                    const bool accepted=session->observe_world_events(scene,std::move(polled.events));
                    REX::INFO("SYNTH world events: {} observed, admitted {}, dropped {}",count,accepted,session->dropped_world_events());
                }
            }
            session->pump_world_events();
        }
        if (!menu_mode && session->player_event_sample_due(now)) {
            trace_pump_phase("player event sample");
            const auto* owner_session = session.get();
            const auto owner_generation = runtime->generation();
            const auto previous = session->player_event_health();
            const auto sample = synth::adapters::commonlib::player_event_sample(*runtime, now);
            if (session.get() == owner_session && runtime->generation() == owner_generation) {
                session->observe_player_events(sample);
                const auto current = session->player_event_health();
                if (current != previous)
                        REX::INFO("SYNTH player observation: {} retained transitions, {} dropped; acknowledged recent events may react",
                        current[0], current[1]);
            }
        }
        if (!menu_mode && session->quest_event_capture_ready()) {
            trace_pump_phase("quest event capture");
            const auto events = synth::adapters::FlatQuestEvents::take();
            if (events.size != 0) {
                const auto* owner_session = session.get();
                const auto owner_generation = runtime->generation();
                auto snapshot = runtime->capture_snapshot(now);
                // Capture can re-enter lifecycle callbacks: validate both the native epoch and session afterward.
                if (session.get() == owner_session && runtime->generation() == owner_generation &&
                    snapshot && snapshot->generation() == owner_generation &&
                    synth::adapters::FlatQuestEvents::is_current(events.owner)) {
                    const auto accepted = session->observe_quest_events(std::move(snapshot),
                        std::span<const synth::core::QuestEvent>{events.events.data(), events.size});
                    REX::DEBUG("SYNTH quest observation: {} scalars, capture admitted {}, generation {}",
                        events.size, accepted, owner_generation.value());
                }
            }
        }
        session->pump_quest_events();
        trace_pump_phase("control state");
        const auto controls = session->control_state();
        if (controls.revision == 0) (void)session->request_control();
        const auto& model_names = synth::ui::llm_models;
        const std::string model{model_names[std::clamp<std::uint64_t>(
            controls.selection.model_slot, 1, model_names.size()) - 1].value};
        const std::string audience{controls.everyone ? "everyone" : "normal"};
        if (controls.revision != control_status_revision && !controls.pending) {
            synth::ui::ControlMenu::publish_status(controls.selection.mode, model, controls.status, audience);
            std::vector<synth::ui::detail::ControlMenuBridge::ModelModeOption> named;
            if (controls.chat_modes) {
                for (const auto& item : controls.chat_modes->items) named.push_back({item.key, item.name});
                named.push_back({"rotate", "Rotate"});
            }
            synth::ui::ControlMenu::publish_model_modes(controls.selection.model_mode, std::move(named));
            control_status_revision = controls.revision;
        }
        if (synth::ui::ControlMenu::is_open()) {
            if (const auto current = session->poll_diary()) synth::ui::ControlMenu::check_diary(*current);
        }
        if (const auto request = synth::ui::ControlMenu::take_request()) {
            if (request->generation != runtime->generation().value()) {
                synth::ui::ControlMenu::invalidate();
            } else if (request->action == synth::ui::ControlAction::read_diary) {
                const auto publish = [ticket = request->diary.ticket](std::optional<synth::DiaryPage> page, bool) {
                    synth::ui::ControlMenu::publish_diary(ticket, std::move(page));
                };
                if (!session->read_diary(request->diary, request->opening, publish)) publish(std::nullopt, false);
            } else if (request->action == synth::ui::ControlAction::audience) {
                // Refuse an old server or an incompatible mode visibly; nothing falls back to Normal silently. The
                // session records an old server's refused Everyone so new input stays refused until Normal is chosen.
                const auto refusal = session->audience_refusal(request->value);
                if (!session->request_control("audience", request->value))
                    synth::ui::ControlMenu::publish_status(controls.selection.mode, model,
                        refusal.value_or("Server settings are busy or unavailable; try again"), audience);
            } else if (request->action == synth::ui::ControlAction::chat_mode || request->action == synth::ui::ControlAction::model_slot) {
                const bool mode_change = request->action == synth::ui::ControlAction::chat_mode;
                std::string value = request->value;
                if (!mode_change) {
                    const auto found = std::ranges::find(model_names, value, &synth::ui::ControlOption::value);
                    value = found == std::end(model_names) ? "" : std::to_string(found - std::begin(model_names) + 1);
                }
                if (value.empty() || !session->request_control(mode_change ? "mode" : "model_slot", value))
                    synth::ui::ControlMenu::publish_status(controls.selection.mode, model, "Server settings are busy or unavailable; try again");
            } else if (request->action == synth::ui::ControlAction::model_mode) {
                if (!controls.chat_modes || !session->request_control("model_mode", request->value))
                    synth::ui::ControlMenu::publish_status(controls.selection.mode, model, "Server settings are busy or unavailable; try again");
            } else if (request->action == synth::ui::ControlAction::send_locations) {
                synth::ui::ControlMenu::publish_status(controls.selection.mode, model, session->request_location_export(*runtime), audience);
            } else if (request->action == synth::ui::ControlAction::open_dashboard) {
                if (flat_server_page::request(
                        session->dashboard_url(synth::client::PluginSession::DashboardPage::home),
                        runtime->generation())) {
                    synth::ui::ControlMenu::invalidate();
                    control_status_revision = 0;
                    control_locations_status.clear();
                } else {
                    const bool accepted = session->open_control_panel();
                    synth::ui::ControlMenu::publish_status(controls.selection.mode, model,
                        accepted ? "Windows accepted the dashboard request" : "Could not open the server dashboard. Try again.");
                }
            } else if (request->action == synth::ui::ControlAction::configure_npc) {
                // playthrough_id() throws until the save identity resolves; an empty id fails the editor check.
                std::string playthrough;
                try { playthrough = synth::adapters::commonlib::playthrough_id(); } catch (const std::exception&) {}
                if (control_editor_target) {
                    const auto url = session->npc_editor_url(*control_editor_target, playthrough);
                    if (!url.empty() && flat_server_page::request(url, runtime->generation())) {
                        synth::ui::ControlMenu::invalidate();
                        control_status_revision = 0;
                        control_locations_status.clear();
                    } else {
                        session->open_npc_editor(*control_editor_target, playthrough);
                    }
                } else {
                    present_notification("SYNTH NPC selection expired. Reopen SYNTH Control.");
                }
            } else if (!deferred_control_action&&!pending_control_wait) {
                deferred_control_action = request;
                synth::ui::ControlMenu::publish_status(controls.selection.mode, model,
                    request->action == synth::ui::ControlAction::wait_here || request->action == synth::ui::ControlAction::release_wait
                    ? "NPC wait action queued" : "Close the control menu to apply this action");
            } else {
                synth::ui::ControlMenu::publish_status(controls.selection.mode, model, "An action is already queued; close this menu first");
            }
        }
        if (deferred_control_action && !menu_mode && !synth::ui::ControlMenu::is_open()) {
            const auto request = std::exchange(deferred_control_action, std::nullopt);
            const auto* owner = session.get();
            const auto generation = runtime->generation();
            const auto target = control_target;
            const auto waiting = request->action == synth::ui::ControlAction::wait_here ||
                request->action == synth::ui::ControlAction::release_wait;
            const auto following = request->action == synth::ui::ControlAction::follow_player;
            const auto targeted = waiting || following ||
                request->action == synth::ui::ControlAction::profile_target ||
                request->action == synth::ui::ControlAction::diary_target;
            auto snapshot = targeted && target ? runtime->capture_actor_snapshot(now, target->form_id) : runtime->capture_snapshot(now);
            if (session.get() != owner || runtime->generation() != generation || request->generation != generation.value()) return;
            const synth::core::ActorSnapshot* actor{};
            if (target && snapshot && !target->session.is_cancelled() && target->session.generation() == generation &&
                (!synth::core::runtime_form_id(target->form_id) || target->runtime_id.empty() ||
                 target->runtime_id == synth::core::runtime_actor_store().id_for(target->form_id))) {
                for (const auto& candidate : snapshot->actors()) {
                    if (candidate.form_id() == target->form_id && candidate.base_form_id() == target->base_form_id &&
                        candidate.origin_plugin() == target->origin_plugin && candidate.base_origin_plugin() == target->base_origin_plugin &&
                        candidate.playthrough_id() == target->playthrough_id && candidate.alive() && !candidate.disabled() &&
                        (waiting || (synth::targeting::dialogue_actor_available(candidate) &&
                        !candidate.in_combat() && !candidate.hostile_to_player()))) { actor = &candidate; break; }
                }
            }
            if (targeted && !actor) present_notification("SYNTH control target is no longer available; no action performed");
            else if (waiting) {
                synth::core::CancellationSource wait_owner{target->session};
                synth::runtime::RuntimeActionRequest action{request->action == synth::ui::ControlAction::release_wait
                    ? synth::runtime::RuntimeActionName::release_wait : synth::runtime::RuntimeActionName::wait_here,
                    {target->form_id, target->origin_plugin, target->playthrough_id}, {}, wait_owner.token(),
                    now + std::chrono::seconds{30}, "control-wait:"+std::to_string(generation.value())+":"+
                        std::to_string(++control_wait_serial),{},1,session->wait_action_lifetime()};
                pending_control_wait.emplace(wait_owner,std::move(action),*target,now);
            } else if (following) {
                if (!session->configuration().behavior.companion_orders || !runtime->orders_ready()) {
                    present_notification("SYNTH: Follow Me requires [Actions] CompanionOrders=true");
                } else {
                    synth::core::CancellationSource order_owner{target->session};
                    synth::runtime::RuntimeActionRequest action{synth::runtime::RuntimeActionName::follow_player,
                        {target->form_id, target->origin_plugin, target->playthrough_id}, {}, order_owner.token(),
                        now + std::chrono::seconds{30}, "control-order:"+std::to_string(generation.value())+":"+
                            std::to_string(++control_wait_serial)};
                    pending_control_wait.emplace(order_owner,std::move(action),*target,now);
                }
            } else if (request->action == synth::ui::ControlAction::diary_target) {
                const auto accepted = session->request_npc_diary(snapshot, &*target);
                present_notification(accepted ? "SYNTH diary requested for " + actor->name()
                    : "SYNTH diary request is busy or unavailable");
            } else {
                const auto scope = request->action == synth::ui::ControlAction::profile_target ? "target" :
                    request->action == synth::ui::ControlAction::profile_narrator ? "narrator" : "nearby";
                const auto accepted = session->refresh_dynamic_profiles(snapshot, scope, actor ? actor->form_id() : 0);
                present_notification(accepted ? "SYNTH profile refresh queued" : "SYNTH profile refresh unavailable");
            }
        }
        if(pending_control_wait&&!menu_mode&&now>=pending_control_wait->next_poll) {
            pending_control_wait->next_poll=now+std::chrono::milliseconds{100};
            const auto* owner=session.get();const auto generation=runtime->generation();
            const auto actor_snapshot=runtime->capture_actor_snapshot(now,pending_control_wait->request.actor.form_id);
            if(session.get()!=owner||runtime->generation()!=generation)return;
            const auto is_follow=pending_control_wait->request.name==synth::runtime::RuntimeActionName::follow_player;
            const auto valid=actor_snapshot&&actor_snapshot->generation()==generation&&
                !pending_control_wait->request.cancellation.is_cancelled()&&
                pending_control_wait->request.cancellation.generation()==generation&&
                (!is_follow||(session->configuration().behavior.companion_orders&&runtime->orders_ready()))&&
                (!synth::core::runtime_form_id(pending_control_wait->target.form_id)||
                 pending_control_wait->target.runtime_id.empty()||
                 pending_control_wait->target.runtime_id==synth::core::runtime_actor_store().id_for(pending_control_wait->target.form_id))&&
                std::ranges::any_of(actor_snapshot->actors(),[&](const auto& actor) {
                    return pending_control_wait->target.matches(actor)&&actor.alive()&&!actor.disabled();
                });
            if(!valid) {
                cancel_control_wait();
                present_notification(is_follow
                    ? "SYNTH follow cancelled: the selected actor or runtime changed"
                    : "SYNTH wait cancelled: the selected actor or runtime changed");
            } else {
                const auto result=runtime->execute_action(pending_control_wait->request);
                if(!result.pending) {
                    present_notification("SYNTH: "+result.detail);cancel_control_wait();
                } else if(now>=pending_control_wait->request.deadline) {
                    cancel_control_wait();
                    present_notification(is_follow
                        ? "SYNTH follow postcondition was not verified before its deadline"
                        : "SYNTH wait postcondition was not verified before its deadline");
                }
            }
        }
        if (!menu_mode) {
            static std::array<std::uint64_t, 3> previous{};
            static auto next_health = synth::core::SnapshotClock::time_point{};
            const std::array current{synth::adapters::FlatQuestEvents::dropped_total(),
                session->dropped_quest_events(), session->unobserved_quest_events()};
            if (current != previous && now >= next_health) {
                previous = current;
                next_health = now + std::chrono::seconds{5};
                REX::INFO("SYNTH quest observation: native pressure drops {}, session delivery drops {}, unobserved filtered {}",
                    current[0], current[1], current[2]);
            }
        }
        const auto& configuration = session->configuration();
        const auto& hotkeys = local_configuration ? local_configuration->hotkeys : configuration.hotkeys;
        const auto regular_dialogue_blocked = session->runtime_paused() ||
            (player_in_combat && !configuration.behavior.enable_combat_dialogue);
        const auto external_runtime_paused = synth::ui::Chatbox::is_open() || synth::ui::ControlMenu::is_open() ||
            (configuration.behavior.pause_dialogue_in_menus && external_menu_mode);
        const auto external_dialogue_blocked = external_runtime_paused ||
            (player_in_combat && !configuration.behavior.enable_combat_dialogue);
        const auto menu_owner = session.get();
        const auto menu_generation = runtime->generation();
        const bool was_open = flat_menu::active();
        const bool everyone_audience = controls.everyone || controls.pending_audience == "everyone";
        // Only the dedicated picker may process input during its own pause. Preserve all unrelated blockers.
        const bool interacting = flat_menu::pumpInteract(*session, *runtime,
            player_in_combat || synth::ui::MenuFramework::input_captured() || synth::ui::Chatbox::is_open() ||
            synth::ui::ControlMenu::is_open() || everyone_audience ||
            !session->connection_ready() || (!external_menu_mode && external_dialogue_blocked));
        auto fallback = interacting ? std::optional<flat_menu::Fallback>{} : flat_menu::pump(*session, menu_generation,
            external_menu_mode || external_dialogue_blocked || synth::ui::MenuFramework::input_captured() ||
            synth::ui::Chatbox::is_open() || synth::ui::ControlMenu::is_open() ||
            flat_confirmation_view::active() || !session->connection_ready(),
            // Form zero is the menu opened with no NPC: it needs only the scene and save.
            [](std::uint32_t form) {
                return form ? runtime->capture_actor_snapshot(synth::core::SnapshotClock::now(), form)
                    : runtime->capture_snapshot(synth::core::SnapshotClock::now());
            },
            [](flat_menu::Snapshot scene, const flat_menu::Target& recipient, std::string text, bool suggested) {
                const auto current = session->control_state();
                if (current.pending) return false;
                const bool untargeted = current.selection.mode == "NARRATOR" ||
                    current.selection.mode == "INJECTION_LOG";
                if (suggested && (current.selection.mode != "AUTOCHAT" || current.everyone || untargeted)) return false;
                const bool was_paused = session->runtime_paused();
                const bool unpause_for_send = was_paused && !synth::adapters::commonlib::external_menu_mode_active();
                if (unpause_for_send) session->set_runtime_paused(false);
                bool accepted = false;
                if (!recipient.manual_chat && recipient.form_id != 0) {
                    accepted = session->submit_prompt(std::move(scene), recipient, std::move(text));
                } else if (untargeted || recipient.form_id == 0) {
                    if (!recipient.conversation_mode.empty()) {
                        auto draft = recipient;
                        draft.conversation_model_slot = current.selection.model_slot;
                        accepted = session->submit_text(std::move(scene), std::move(text), &draft, nullptr, suggested);
                    } else {
                        accepted = session->submit_text(std::move(scene), std::move(text), nullptr, nullptr, suggested);
                    }
                } else {
                    // Typed admission retains the opening controls, honoring a one-shot mode override when set.
                    auto draft = recipient;
                    if (draft.conversation_mode.empty()) draft.conversation_mode = current.selection.mode;
                    draft.conversation_model_slot = current.selection.model_slot;
                    accepted = session->submit_text(std::move(scene), std::move(text), &draft, nullptr, suggested);
                }
                if (!accepted && unpause_for_send) session->set_runtime_paused(true);
                return accepted;
            },
            [](std::uint32_t argForm) {
                return argForm ? runtime->capture_background_actor_snapshot(synth::core::SnapshotClock::now(), argForm)
                    : runtime->capture_snapshot(synth::core::SnapshotClock::now(), synth::runtime::RuntimeCapturePurpose::background);
            },
            menu_mode || regular_dialogue_blocked);
        if (session.get() != menu_owner || runtime->generation() != menu_generation) return;
        if (was_open && !flat_menu::active())
            session->set_composing(synth::ui::Chatbox::has_submission() || synth::ui::Chatbox::is_open());
        if (fallback && !synth::ui::Chatbox::request_open(std::move(fallback->target), std::move(fallback->nearby)))
            present_notification("SYNTH chat unavailable. Check F4SE Menu Framework.");
        if (pending_exchange) {
            using Inspection = synth::adapters::commonlib::FlatInteractInspection;
            const auto& req = pending_exchange->request;
            const auto& target = req.target;
            const bool valid_pending = pending_exchange->generation == menu_generation &&
                now < pending_exchange->deadline && !target.session.is_cancelled() &&
                target.session.generation() == menu_generation && !external_menu_mode &&
                !synth::ui::MenuFramework::input_captured() && !synth::ui::Chatbox::is_open() &&
                !synth::ui::ControlMenu::is_open() && session->connection_ready() &&
                req.save == Inspection::exchangeEpoch.load() &&
                req.lifetime && req.lifetime == Inspection::exchangeLifetime(target.playthrough_id);
            if (!valid_pending) {
                pending_exchange.reset();
            } else if (!menu_mode && !regular_dialogue_blocked && !flat_menu::captures_input()) {
                const auto queued = std::exchange(pending_exchange, std::nullopt);
                const auto fresh = runtime->capture_actor_snapshot(synth::core::SnapshotClock::now(), queued->request.target.form_id);
                if (fresh && session.get() == menu_owner && runtime->generation() == menu_generation &&
                    runtime->current_native_capture(*fresh) && fresh->frame() > queued->request.frame &&
                    fresh->captured_at() > queued->request.captured) {
                    const auto receipt = session->menu_receipt(queued->request.target.session);
                    if (receipt == queued->request.publication &&
                        flat_menu::exchangeTarget(receipt, queued->request.target, *fresh)) {
                        synth::runtime::RuntimeActionRequest action{synth::runtime::RuntimeActionName::open_inventory,
                            {queued->request.target.form_id, queued->request.target.origin_plugin, queued->request.target.playthrough_id},
                            {}, queued->request.target.session, fresh->captured_at() + std::chrono::seconds{2},
                            "wheel-exchange:" + std::to_string(queued->request.opening),
                            synth::runtime::RuntimeActorIdentity{0x14, "Fallout4.esm", queued->request.target.playthrough_id}};
                        action.exchange_epoch = queued->request.save;
                        const auto result = runtime->execute_action(action);
                        if (!result.pending) present_notification("SYNTH exchange unavailable.");
                    }
                }
            }
        }
        if (auto request = flat_menu::take_request()) {
            using Kind = flat_menu::MenuRequest::Kind;
            if (request->kind == Kind::exchange) {
                // Defer world-action exchange until SYNTHPause has closed (!menu_mode), with a 1-second timeout.
                const auto& target = request->target;
                using Inspection = synth::adapters::commonlib::FlatInteractInspection;
                if (was_open && !flat_menu::captures_input() && !target.session.is_cancelled() &&
                    target.session.generation() == menu_generation && !external_menu_mode && !external_dialogue_blocked &&
                    !synth::ui::MenuFramework::input_captured() && !synth::ui::Chatbox::is_open() &&
                    !synth::ui::ControlMenu::is_open() && session->connection_ready() &&
                    request->save == Inspection::exchangeEpoch.load() &&
                    request->lifetime && request->lifetime == Inspection::exchangeLifetime(target.playthrough_id)) {
                    pending_exchange = PendingExchange{std::move(*request), menu_generation, now + std::chrono::seconds{1}};
                }
                return;
            }
            const bool lifeDashboard = request->kind == Kind::server_life || request->kind == Kind::server_life_history;
            if (lifeDashboard || request->kind == Kind::server_home || request->kind == Kind::server_player ||
                request->kind == Kind::server_player_diary || request->kind == Kind::server_narrators ||
                request->kind == Kind::server_narrator_diary || request->kind == Kind::plugins) {
                // Consume once after close; use external_menu_mode so SYNTHPause closing never drops UI-to-UI handoffs.
                const auto& opening = request->target.session;
                if (was_open && !flat_menu::captures_input() && !opening.is_cancelled() &&
                    opening.generation() == menu_generation && !external_menu_mode && !external_dialogue_blocked &&
                    !synth::ui::MenuFramework::input_captured() && !synth::ui::Chatbox::is_open() &&
                    !synth::ui::ControlMenu::is_open() && session->connection_ready()) {
                    using Page = synth::client::PluginSession::DashboardPage;
                    if (lifeDashboard && !session->background_life_allowed()) return;
                    if (request->kind == Kind::plugins) {
                        if (!flat_plugins_view::open(session->server_base_url(), session->server_connect_timeout_ms(), menu_generation))
                            session->open_control_panel(Page::plugins);
                        return;
                    }
                    if (request->kind == Kind::server_player || request->kind == Kind::server_player_diary) {
                        std::string playthrough;
                        try { playthrough = synth::adapters::commonlib::playthrough_id(); } catch (const std::exception&) {}
                        std::string root = session->server_base_url();
                        while (!root.empty() && root.back() == '/') root.pop_back();
                        std::string url = root + "/ui/configuration?tab=player&ingame=1";
                        if (request->kind == Kind::server_player_diary) url += "&diary=1";
                        if (!playthrough.empty() && playthrough != "unknown") {
                            const std::string with_playthrough = url + "&playthrough=" + playthrough;
                            if (synth::ui::is_frameable_server_page_url(with_playthrough)) {
                                url = with_playthrough;
                            }
                        }
                        if (!flat_server_page::request(url, menu_generation)) {
                            if (synth::ui::is_frameable_server_page_url(url)) {
                                ShellExecuteA(nullptr, "open", url.c_str(), nullptr, nullptr, SW_SHOWNORMAL);
                            } else {
                                session->open_control_panel(Page::player);
                            }
                        }
                        return;
                    }
                    const auto page = request->kind == Kind::server_life ? Page::life :
                        request->kind == Kind::server_life_history ? Page::life_history :
                        request->kind == Kind::server_narrators ? Page::narrators :
                        request->kind == Kind::server_narrator_diary ? Page::narrator_diary : Page::home;
                    // Open dashboard pages (including Server Home) in the in-game server page when PrismaUI is active,
                    // falling back to the desktop web browser when PrismaUI is absent, disabled, or refuses the request.
                    if (!flat_server_page::request(session->dashboard_url(page), menu_generation))
                        session->open_control_panel(page);
                }
                return;
            }
            // The focus menu closes asynchronously. Wait for SYNTHPause to finish closing and
            // Afterglow's generation to settle before starting a manual isolated portrait.
            if (request->kind == flat_menu::MenuRequest::Kind::portrait) {
                wheel_portrait_after = now + std::chrono::milliseconds{250};
                wheel_portrait_deadline = now + std::chrono::seconds{3};
                wheel_portrait_gen = IsolatedPortrait::current_generation();
            }
            menu_request = std::move(request);
        }
        // The flat chat's Speech, Mode, Audience and Model pickers mirror SYNTH Control: the same acknowledged state and requests.
        if (flat_menu::active()) {
            synth::client::MenuBridgeCodec::Controls pickers{controls.selection.mode, {}, controls.status, {}, {}, controls.pending};
            pickers.audience = audience;
            for (const auto& option : synth::ui::chat_modes)
                pickers.modes.push_back({option.value, option.label, option.group});
            if (controls.chat_modes) {
                for (const auto& item : controls.chat_modes->items) pickers.models.push_back({item.key, item.name, {}});
                pickers.models.push_back({"rotate", "Rotate", {}});
                pickers.model = controls.selection.model_mode;
            } else {
                for (const auto& option : model_names) pickers.models.push_back({option.value, option.label, {}});
                pickers.model = model;
            }
            const auto change = flat_menu::take_control();
            if (session->observed_dialogue_ready()) {
                std::optional<bool> requested;
                if (change && change->setting == "vanillaDialogue" && !controls.pending)
                    requested = change->value == "on";
                pickers.vanilla_dialogue =
                    synth::adapters::commonlib::save_context_store.vanilla_dialogue(session_save_epoch, requested);
            }
            const bool mood_change = change && (change->setting == "mood" || change->setting == "customMood");
            if (const auto opening = flat_menu::chat_session()) {
                if (mood_change && !controls.pending) {
                    const bool custom = change->setting == "customMood";
                    if (!session->select_player_mood(*opening, custom ? "custom" : change->value,
                                                     custom ? std::string_view(change->value) : std::string_view{}))
                        pickers.status = "Mood unchanged";
                }
                if (const auto mood = session->player_mood(*opening)) {
                    pickers.mood = mood->key().empty() ? "neutral" : mood->key();
                    pickers.custom_mood = mood->custom();
                }
            }
            if (change && !mood_change && change->setting != "vanillaDialogue") {
                bool sent;
                if (change->setting == "mode") {
                    sent = session->request_control("mode", change->value);
                } else if (change->setting == "audience") {
                    sent = session->request_control("audience", change->value);
                } else if (controls.chat_modes) {
                    sent = session->request_control("model_mode", change->value);
                } else {
                    const auto found = std::ranges::find(model_names, change->value, &synth::ui::ControlOption::value);
                    sent = found != std::end(model_names) &&
                           session->request_control("model_slot", std::to_string(found - std::begin(model_names) + 1));
                }
                if (!sent) menu_picker_refusal = controls.revision;
                pickers.pending = sent || controls.pending;
            }
            // The chat's Hypnosis mode sends `/hypnosis` lines through the ordinary send; it needs to know whether
            // Hypnosis is offered and whether Undo is.
            const auto hypnosis = session->hypnosis_state();
            pickers.hypnosis = synth::client::MenuBridgeCodec::Controls::Hypnosis{
                hypnosis.offered, hypnosis.undo, hypnosis.busy, hypnosis.reason, hypnosis.undo_name};
            // A refusal stays visible until the control state moves on.
            if (menu_picker_refusal == controls.revision) pickers.status = "Server settings are busy or unavailable; try again";
            flat_menu::publish_controls(std::move(pickers));
        }
        const bool menu_input = was_open || flat_menu::captures_input() || flat_confirmation_view::active();
        const auto* external_owner = session.get();
        const auto external_generation = runtime->generation();
        if (const auto external=synth::adapters::commonlib::pump_external_requests(
                *runtime,*session,!menu_mode && !menu_input && !regular_dialogue_blocked,
                [&](synth::integration::PromptTarget target) {
                    if (flat_menu::available() && session->connection_ready() &&
                        !synth::ui::ControlMenu::is_open() && !synth::ui::Chatbox::is_open()) {
                        if (auto ext_scene = runtime->capture_actor_snapshot(now, target.form_id);
                            ext_scene && flat_menu::open(*ext_scene, target, {}, false, true)) {
                            desktop_input.reset();
                            session->cancel_voice_capture();
                            drop_pip_vision_capture();
                            return true;
                        }
                    }
                    return synth::ui::Chatbox::request_open(std::move(target));
                })) {
            REX::INFO("SYNTH external API: kind {}, actor {:08X}, admitted {}",external->kind,external->form_id,external->admitted);
        }
        if (session.get() != external_owner || runtime->generation() != external_generation) return;
        const bool diaries = session->automatic_diary_ready(), smart_wait = session->smart_wait_held();
        if (!menu_mode && !regular_dialogue_blocked && (diaries || smart_wait)) {
            const auto starts = synth::adapters::FlatRestEvents::take();
            if (starts.size != 0) {
                // Capture at this safe pump, never inside the engine callback or from a previous cached frame.
                const auto* owner = session.get();
                const auto generation = runtime->generation();
                auto snapshot = runtime->capture_snapshot(now);
                if (session.get() != owner || runtime->generation() != generation) return;
                if (smart_wait) {
                    // The wait counts only when the calendar, read at the first menu-free pump after it (before any
                    // combat hold), reached the end the player chose (a two-minute tolerance); a sleep among these
                    // starts drops the description.
                    const auto window = synth::adapters::FlatRestEvents::take_wait_window();
                    const auto hours = window ? window->closed_hours : std::nullopt;
                    const bool slept = std::ranges::any_of(starts.events.begin(), starts.events.begin() + starts.size,
                        [](synth::core::RestStart start) { return start == synth::core::RestStart::sleep; });
                    const bool finished = window && hours && *hours + 2.0 / 60.0 >= window->end_hours;
                    session->smart_wait_rested(snapshot, slept,
                        finished ? std::optional{window->end_hours - window->start_hours} : std::nullopt);
                    REX::INFO("SYNTH Smart Wait: rest observed (window {}, finished {}, sleep {})",
                        window.has_value(), finished, slept);
                } else {
                    (void)synth::adapters::FlatRestEvents::take_wait_window(); // A later Smart Wait never reads this wait.
                }
                const auto queued = diaries ? session->queue_automatic_diaries(std::move(snapshot), starts) : 0;
                REX::INFO("SYNTH rest observation: {} starts, {} automatic diaries queued from safe-pump capture, generation {}",
                    starts.size, queued, runtime->generation().value());
            }
        }
        trace_pump_phase("chatbox drain");
        // Native menu hide is queued: leave Send pending until the engine has removed its pause.
        if (auto submission = menu_mode ? std::nullopt : synth::ui::Chatbox::take_submission()) {
            REX::INFO("SYNTH runtime: received chatbox message; checking dialogue gate");
            if (regular_dialogue_blocked) {
                present_notification("SYNTH text dialogue is unavailable while dialogue is paused");
            } else {
                REX::INFO("SYNTH runtime: beginning text dialogue capture");
                const auto* owner = session.get();
                const auto generation = runtime->generation();
                if (submission->target) {
                    const auto& target=*submission->target;
                    const auto valid=!target.session.is_cancelled() && target.session.generation()==runtime->generation();
                    // Everyone chooses its anchor from the scene at Send, not from the draft's actor; refusals are
                    // explained by the session.
                    const auto everyone = target.manual_chat && (controls.everyone || controls.pending_audience == "everyone");
                    synth::client::PluginSession::Snapshot snapshot;
                    if (valid && everyone) snapshot = runtime->capture_snapshot(now);
                    else if (valid) snapshot = runtime->capture_actor_snapshot(now,target.form_id);
                    if (session.get() != owner || runtime->generation() != generation) return;
                    if (!valid || !(target.manual_chat
                        ? session->submit_text(snapshot, std::move(submission->text), &target, chat_composing)
                        : session->submit_prompt(snapshot, target, std::move(submission->text)))) {
                        if (!valid || !everyone || !snapshot)
                            present_notification("SYNTH targeted prompt is no longer valid; no message was sent");
                    }
                } else {
                    auto snapshot = runtime->capture_snapshot(now);
                    if (session.get() != owner || runtime->generation() != generation) return;
                    (void)session->submit_text(std::move(snapshot), std::move(submission->text), nullptr, chat_composing);
                }
                REX::INFO("SYNTH runtime: text dialogue submission returned");
            }
            session->set_composing(chat_composing());
        }
        // The NPC editor's Update now (wake hint) refreshes at once and leaves the timed refresh where it was.
        const auto profile_requested = !session->runtime_paused() && session->take_profile_refresh_request();
        if (!session->runtime_paused() && (profile_requested || now >= next_profile_refresh)) {
            const auto* owner = session.get();
            const auto generation = runtime->generation();
            auto snapshot = runtime->capture_snapshot(now);
            if (session.get() != owner || runtime->generation() != generation) return;
            (void)session->refresh_dynamic_profiles(std::move(snapshot), profile_requested ? "requested" : "automatic");
            if (!profile_requested) next_profile_refresh = now +
                std::chrono::minutes{configuration.behavior.dynamic_profile_minutes};
        }
        if (!regular_dialogue_blocked && session->diary_checkpoint_needed()) {
            const auto* owner = session.get();
            const auto generation = runtime->generation();
            auto snapshot = runtime->capture_snapshot(now);
            if (session.get() != owner || runtime->generation() != generation) return;
            (void)session->checkpoint_diary(std::move(snapshot));
        }
        // Each queued note read or share publishes its own fresh scene; a share captures its exact recipient.
        if (!menu_mode && session->note_delivery_due()) {
            const auto* owner = session.get();
            const auto generation = runtime->generation();
            const auto actor = session->note_capture_actor();
            auto snapshot = actor ? runtime->capture_actor_snapshot(now, actor) : runtime->capture_snapshot(now);
            if (session.get() != owner || runtime->generation() != generation) return;
            (void)session->deliver_note(std::move(snapshot));
        }
        trace_pump_phase("hotkey polling");
        // Each hotkey closes only the view it owns, without being blocked by desktop_input's captured reset.
        if (flat_menu::active() && flat_menu::is_focused() && !flat_menu::startup_active()) {
            using ActiveView = flat_menu::ActiveView;
            std::uint32_t toggle_key = 0;
            switch (flat_menu::active_view()) {
                case ActiveView::menu: toggle_key = hotkeys.synth_control; break;
                case ActiveView::chat: toggle_key = hotkeys.talk_to_npc; break;
                case ActiveView::utilities: toggle_key = hotkeys.utilities; break;
                case ActiveView::item_npc: toggle_key = hotkeys.item_npc; break;
                default: break;
            }
            if (toggle_key != 0 && desktop_input.poll_view_toggle(toggle_key)) {
                flat_menu::close();
                desktop_input.reset();
                desktop_input.reset_menu_toggle();
                return;
            }
        } else {
            desktop_input.reset_menu_toggle();
        }
        const bool captured = menu_mode || menu_input || stop_requested || synth::ui::Chatbox::is_open() ||
                              synth::ui::ControlMenu::is_open();
        if (!desktop_input.pump(*runtime, session, now, hotkeys, captured, regular_dialogue_blocked)) return;
        if (pip_vision_pending && (regular_dialogue_blocked || !desktop_input.current())) drop_pip_vision_capture();
        save_calibrated_sensitivity();
        const auto hotkey_pressed = [](auto code) { return desktop_input.pressed(code); };
        using MenuKind = flat_menu::MenuRequest::Kind;
        std::optional<flat_menu::MenuRequest> menu_action;
        if (menu_request && menu_request->kind == MenuKind::portrait) {
            if (now > wheel_portrait_deadline || (!menu_input && external_dialogue_blocked)) {
                menu_request.reset();
            } else {
                const auto cur_gen = IsolatedPortrait::current_generation();
                if (menu_mode || flat_menu::active() || cur_gen != wheel_portrait_gen) {
                    wheel_portrait_gen = cur_gen;
                    wheel_portrait_after = now + std::chrono::milliseconds{250};
                }
            }
        }
        if (menu_request && !menu_input && (menu_request->kind != MenuKind::portrait || now >= wheel_portrait_after)) {
            const bool immediate_kind = menu_request->kind == MenuKind::halt ||
                menu_request->kind == MenuKind::continue_speaking;
            // Wait for our own SYNTHPause to finish closing (!menu_mode) before dispatching world actions,
            // while cancelling cleanly if an external menu/dialogue took over.
            if (menu_request->target.session.is_cancelled() ||
                menu_request->target.session.generation() != runtime->generation() ||
                (external_dialogue_blocked && !immediate_kind)) {
                menu_request.reset();
            } else if (immediate_kind || (!menu_mode && !regular_dialogue_blocked)) {
                menu_action = std::exchange(menu_request, std::nullopt);
            }
        }
        const auto menu_kind = [&](MenuKind kind) { return menu_action && menu_action->kind == kind; };
        // Wheel and chat actions reuse SYNTH Control's deferred target path with the flat menu's recipient.
        if (menu_kind(MenuKind::wait_here) || menu_kind(MenuKind::release_wait) ||
            menu_kind(MenuKind::write_diary) || menu_kind(MenuKind::update_npc) ||
            menu_kind(MenuKind::follow_player)) {
            if (menu_kind(MenuKind::follow_player) &&
                (!configuration.behavior.companion_orders || !runtime->orders_ready())) {
                present_notification("SYNTH: Follow Me requires [Actions] CompanionOrders=true");
            } else if (deferred_control_action || pending_control_wait) {
                present_notification(menu_kind(MenuKind::wait_here) || menu_kind(MenuKind::release_wait)
                    ? "SYNTH: an NPC wait action is already queued"
                    : "SYNTH: another NPC action is already queued");
            } else {
                const auto action = menu_kind(MenuKind::wait_here) ? synth::ui::ControlAction::wait_here
                    : menu_kind(MenuKind::release_wait) ? synth::ui::ControlAction::release_wait
                    : menu_kind(MenuKind::write_diary) ? synth::ui::ControlAction::diary_target
                    : menu_kind(MenuKind::update_npc) ? synth::ui::ControlAction::profile_target
                    : synth::ui::ControlAction::follow_player;
                control_target = menu_action->target;
                deferred_control_action = synth::ui::ControlRequest{runtime->generation().value(),
                    action, menu_action->target.display_name};
            }
        }
        if (session && (hotkey_pressed(hotkeys.hard_halt) || menu_kind(MenuKind::halt))) {
            cancel_control_wait();
            synth::adapters::commonlib::FlatWaitPackage::cancel_all();
            session->hard_halt();
            desktop_input.reset();
            drop_pip_vision_capture();
            return;
        }
        if (hotkey_pressed(hotkeys.cancel_conversation)) {
            session->cancel_conversation();
            desktop_input.reset();
            return;
        }
        if (open_mic_mute_hold.active) {
            const bool invalid = menu_mode || open_mic_mute_hold.generation != runtime->generation() ||
                !desktop_input.current() || open_mic_mute_hold.key_code != hotkeys.open_mic_mute;
            if (invalid) {
                open_mic_mute_hold = {};
            } else {
                const bool still_down = is_dik_key_down(open_mic_mute_hold.key_code);
                if (!still_down) {
                    const auto held = now - open_mic_mute_hold.pressed_at;
                    open_mic_mute_hold = {};
                    if (held >= std::chrono::milliseconds{1500}) {
                        session->request_microphone_calibration(now);
                    } else {
                        session->toggle_open_mic_mute();
                    }
                }
            }
        }
        if (hotkey_pressed(hotkeys.open_mic_mute)) {
            if (hotkeys.open_mic_mute != 0) {
                open_mic_mute_hold = OpenMicMuteHold{true, hotkeys.open_mic_mute, runtime->generation(), now};
            } else {
                session->toggle_open_mic_mute();
            }
        }
        const auto hand_input_to_menu = [] {
            desktop_input.reset();
            session->cancel_voice_capture();
            drop_pip_vision_capture();
        };
        if (hotkey_pressed(hotkeys.talk_to_npc) && !regular_dialogue_blocked) {
            const auto* owner = session.get();
            const auto generation = runtime->generation();
            const auto snapshot = runtime->capture_snapshot(now);
            if (session.get() != owner || runtime->generation() != generation || !desktop_input.current()) return;
            const auto target = session->prepare_chat_target(snapshot);
            const auto untargeted = controls.selection.mode == "NARRATOR" || controls.selection.mode == "INJECTION_LOG";
            auto nearby = target && !untargeted ? session->prepare_chat_targets(snapshot) : std::vector<flat_menu::Target>{};
            const bool target_deactivated = target && snapshot && session->actor_deactivated(*snapshot, *target);
            const bool prisma_can_open = flat_menu::available() && !menu_mode && session->connection_ready() &&
                !synth::ui::ControlMenu::is_open() && !synth::ui::Chatbox::is_open() && !flat_confirmation_view::active();
            if (!target && !untargeted) {
                // Chat hotkey always opens the Chatbox directly (Narrator / Item NPC / Everyone chat).
                const auto menu_session = session->menu_session();
                if (prisma_can_open && snapshot && menu_session &&
                    flat_menu::open_untargeted(*snapshot, *menu_session, true)) {
                    hand_input_to_menu();
                } else {
                    present_notification("SYNTH: no eligible NPC within conversation range");
                }
            } else if (untargeted && prisma_can_open && snapshot && session->menu_session() &&
                       flat_menu::open_untargeted(*snapshot, *session->menu_session(), true)) {
                hand_input_to_menu();
            } else if (!untargeted && target_deactivated) {
                present_notification("SYNTH: " + target->display_name + " is deactivated. Activate them first.");
            } else if (!untargeted && prisma_can_open &&
                       flat_menu::open(*snapshot, *target, nearby,
                                       configuration.behavior.companion_orders && runtime->orders_ready(), true)) {
                hand_input_to_menu();
            } else if (!(untargeted ? synth::ui::Chatbox::request_open() :
                synth::ui::Chatbox::request_open(*target, std::move(nearby)))) {
                if (synth::ui::MenuFramework::available()) {
                    present_notification("SYNTH chat is busy or still loading; no message was sent");
                } else {
                    auto text = synth::client::PluginSession::clipboard_text([] { return desktop_input.current(); });
                    if (session.get() != owner || runtime->generation() != generation || !desktop_input.current()) return;
                    if (text) {
                        (void)session->submit_text(snapshot, std::move(*text), target ? &*target : nullptr);
                    } else {
                        present_notification(
                            "SYNTH: install F4SE Menu Framework or copy 1-4096 characters first");
                    }
                }
            } else {
                hand_input_to_menu();
            }
        }
        // Poll the edge even while blocked, so a held menu key never becomes a later request.
        if (hotkey_pressed(hotkeys.write_diary) && !menu_mode && !regular_dialogue_blocked &&
            !synth::ui::MenuFramework::input_captured()) {
            const auto* owner = session.get();
            const auto generation = runtime->generation();
            const auto snapshot = runtime->capture_snapshot(now, synth::runtime::RuntimeCapturePurpose::dialogue);
            if (session.get() != owner || runtime->generation() != generation || !desktop_input.current()) return;
            const auto target = session->prepare_control_target(snapshot);
            if (!snapshot || !snapshot->picked_actor_form_id() || !target ||
                target->form_id != *snapshot->picked_actor_form_id()) {
                present_notification("SYNTH: point at an eligible NPC to request a diary");
            } else {
                const auto accepted = session->request_npc_diary(snapshot, &*target);
                present_notification(accepted ? "SYNTH diary requested for " + target->display_name
                    : "SYNTH diary request is busy or unavailable");
            }
        }
        // Tap-vs-Hold for the SYNTH menu key: a short tap (<300ms) while aiming at an NPC opens the NPC Wheel
        // (including unmanaged and dead NPCs); holding >=300ms opens the Master Menu directly.
        const auto open_synth_control = [&](bool open_master, std::uint32_t hinted_actor) {
            const auto* owner = session.get();
            const auto generation = runtime->generation();
            const auto snapshot = runtime->capture_snapshot(now);
            if (session.get() != owner || runtime->generation() != generation || !desktop_input.current()) return;
            if (flat_menu::available()) {
                if (flat_menu::captures_input() || synth::ui::ControlMenu::is_open() || synth::ui::Chatbox::is_open()) return;
                if (!session->connection_ready()) {
                    present_notification("SYNTH menu is waiting for the server connection");
                } else if (regular_dialogue_blocked) {
                    present_notification("SYNTH menu is unavailable right now");
                } else {
                    const auto untargeted = controls.selection.mode == "NARRATOR" || controls.selection.mode == "INJECTION_LOG";
                    auto target = !untargeted && !everyone_audience ? session->prepare_chat_target(snapshot) : std::nullopt;
                    // Allow unmanaged and dead crosshair NPCs into the NPC Wheel so players can Activate or inspect them.
                    if (!target && snapshot && !untargeted && !everyone_audience) {
                        const auto aimed_id = hinted_actor ? hinted_actor : snapshot->picked_actor_form_id().value_or(0);
                        if (aimed_id != 0 && aimed_id != 0x14) {
                            if (const auto menu_session = session->menu_session()) {
                                const auto it = std::ranges::find(snapshot->actors(), aimed_id, &synth::core::ActorSnapshot::form_id);
                                if (it != snapshot->actors().end() && !it->disabled() && !it->name().empty()) {
                                    target = flat_menu::Target{*menu_session, it->form_id(), it->base_form_id(),
                                        it->origin_plugin(), it->base_origin_plugin(), it->playthrough_id(),
                                        it->name(), true, controls.selection.mode, controls.selection.model_slot};
                                }
                            }
                        }
                    }
                    bool opened = false;
                    if (snapshot && target) {
                        auto nearby = session->prepare_chat_targets(snapshot);
                        opened = flat_menu::open(*snapshot, *target, nearby,
                                                 configuration.behavior.companion_orders && runtime->orders_ready(),
                                                 false, open_master);
                    }
                    if (!opened) {
                        if (const auto menu_session = session->menu_session(); snapshot && menu_session)
                            opened = flat_menu::open_untargeted(*snapshot, *menu_session);
                    }
                    if (opened) hand_input_to_menu();
                    else present_notification("SYNTH menu is unavailable right now");
                }
            } else {
                control_target = session->prepare_control_target(snapshot);
                auto editor = session->prepare_editor_target(snapshot);
                if (synth::ui::ControlMenu::request_open(generation.value(),
                        control_target ? control_target->display_name : "", controls.selection.mode, model, audience,
                        session->diary_opening(), editor ? editor->actor.display_name : "")) {
                    control_editor_target = std::move(editor);
                    hand_input_to_menu();
                    (void)session->request_control();
                } else present_notification("SYNTH control menu unavailable; check PrismaUI or F4SE Menu Framework");
            }
        };
        if (synth_control_hold.active) {
            const bool invalid = menu_mode || synth_control_hold.generation != runtime->generation() ||
                !flat_menu::available() || flat_menu::captures_input() || !desktop_input.current() ||
                synth_control_hold.key_code != hotkeys.synth_control;
            if (invalid) {
                synth_control_hold = {};
            } else {
                const bool still_down = is_dik_key_down(synth_control_hold.key_code);
                const auto held = now - synth_control_hold.pressed_at;
                if (!still_down || held >= std::chrono::milliseconds{300}) {
                    const auto hinted = synth_control_hold.aimed_actor;
                    const bool open_master = held >= std::chrono::milliseconds{300};
                    synth_control_hold = {};
                    open_synth_control(open_master, hinted);
                }
            }
        }
        if (hotkey_pressed(hotkeys.synth_control) && !menu_mode) {
            if (flat_menu::available() && !flat_menu::captures_input() &&
                !synth::ui::ControlMenu::is_open() && !synth::ui::Chatbox::is_open()) {
                std::uint32_t aimed_actor = 0;
                if (const auto raw_handle = synth::adapters::FlatPickedReference::read(); raw_handle && *raw_handle != 0) {
                    RE::ObjectRefHandle handle;
                    std::memcpy(static_cast<void*>(&handle), &*raw_handle, sizeof(handle));
                    if (auto ref = handle.get(); ref && ref->As<RE::Actor>() &&
                        ref->GetFormID() != 0x14 && !ref->IsDeleted() && !ref->IsDisabled()) {
                        aimed_actor = ref->GetFormID();
                    }
                }
                if (aimed_actor != 0) {
                    synth_control_hold = SynthControlHold{true, hotkeys.synth_control, aimed_actor, runtime->generation(), now};
                } else {
                    open_synth_control(true, 0);
                }
            } else {
                open_synth_control(false, 0);
            }
        }
        // In-game chat panel (P48): ask the pointed NPC, or the flat menu's recipient, to keep talking; hide or show the status HUD.
        const auto menu_continue = menu_kind(MenuKind::continue_speaking);
        if (session && (hotkey_pressed(hotkeys.continue_speaking) || menu_continue) && !regular_dialogue_blocked) {
            const auto* owner = session.get();
            const auto generation = runtime->generation();
            auto snapshot = runtime->capture_snapshot(now);
            if (session.get() != owner || runtime->generation() != generation || !desktop_input.current()) return;
            if (const auto refusal = session->continue_speaking(std::move(snapshot), menu_continue ? menu_action->target.form_id : 0);
                !refusal.empty()) present_notification("SYNTH: " + refusal);
        }
        if (hotkey_pressed(hotkeys.chat_status)) {
            if (flat_menu::available()) (void)synth::ui::toggle_info_hud_enabled();
            else synth::ui::MenuFramework::toggle_status_hud();
        }
        if (hotkey_pressed(hotkeys.recent_context)) {
            (void)synth::ui::toggle_recent_context_enabled();
        }
        if (hotkey_pressed(hotkeys.utilities) && !menu_mode && !regular_dialogue_blocked &&
            !synth::ui::MenuFramework::input_captured()) {
            const auto* owner = session.get();
            const auto generation = runtime->generation();
            const auto snapshot = runtime->capture_snapshot(now);
            if (session.get() != owner || runtime->generation() != generation || !desktop_input.current()) return;
            const auto menu_session = session->menu_session();
            if (flat_menu::available() && snapshot && menu_session && session->connection_ready() &&
                !synth::ui::ControlMenu::is_open() && !synth::ui::Chatbox::is_open() &&
                !flat_confirmation_view::active() &&
                flat_menu::open_utilities(*snapshot, *menu_session)) {
                hand_input_to_menu();
            } else {
                present_notification("SYNTH Utilities panel is unavailable right now");
            }
        }
        if (hotkey_pressed(hotkeys.configure_npc) && !menu_mode && !regular_dialogue_blocked &&
            !synth::ui::MenuFramework::input_captured()) {
            const auto* owner = session.get();
            const auto generation = runtime->generation();
            const auto snapshot = runtime->capture_snapshot(now);
            if (session.get() != owner || runtime->generation() != generation || !desktop_input.current()) return;
            const auto editor_target = session->prepare_editor_target(snapshot);
            if (!editor_target || !snapshot) {
                present_notification("SYNTH: look at an NPC, or speak to one, to edit it.");
            } else {
                std::optional<flat_menu::Target> target;
                if (const auto menu_session = session->menu_session()) {
                    const auto it = std::ranges::find(snapshot->actors(), editor_target->form,
                                                      &synth::core::ActorSnapshot::form_id);
                    if (it != snapshot->actors().end() && !it->disabled() && !it->name().empty()) {
                        target = flat_menu::Target{*menu_session, it->form_id(), it->base_form_id(),
                            it->origin_plugin(), it->base_origin_plugin(), it->playthrough_id(),
                            it->name(), true, controls.selection.mode, controls.selection.model_slot};
                    }
                }
                if (!target) {
                    present_notification("SYNTH: that NPC cannot be edited right now.");
                } else {
                    auto nearby = session->prepare_chat_targets(snapshot);
                    if (flat_menu::available() && session->connection_ready() &&
                        !synth::ui::ControlMenu::is_open() && !synth::ui::Chatbox::is_open() &&
                        !flat_confirmation_view::active() &&
                        flat_menu::open_configure_npc(*session, *snapshot, *target, nearby)) {
                        hand_input_to_menu();
                    } else {
                        present_notification("SYNTH: that NPC cannot be edited right now.");
                    }
                }
            }
        }
        if (hotkey_pressed(hotkeys.release_orders) && !menu_mode && !regular_dialogue_blocked &&
            !synth::ui::MenuFramework::input_captured()) {
            RE::Actor* actor = nullptr;
            if (const auto raw_handle = synth::adapters::FlatPickedReference::read(); raw_handle && *raw_handle != 0) {
                RE::ObjectRefHandle handle;
                std::memcpy(static_cast<void*>(&handle), &*raw_handle, sizeof(handle));
                if (auto ref = handle.get(); ref && !ref->IsDeleted() && !ref->IsDisabled()) {
                    auto* candidate = ref->As<RE::Actor>();
                    if (candidate && candidate->GetFormID() != 0x14) actor = candidate;
                }
            }
            if (!actor) {
                present_notification("SYNTH: look at an NPC to reset it.");
            } else {
                const auto actor_id = actor->GetFormID();
                const bool order_released = synth::adapters::commonlib::FlatOrderAction::release_for_actor(actor_id);
                const bool wait_released = synth::adapters::commonlib::FlatWaitPackage::release_for_actor(actor_id);
                const char* raw_name = actor->GetDisplayFullName();
                const std::string name = (raw_name && *raw_name) ? raw_name : "NPC";
                if (order_released || wait_released) {
                    present_notification("SYNTH: " + name + " is back to its own behaviour.");
                } else {
                    present_notification("SYNTH: " + name + " had no SYNTH packages.");
                }
            }
        }
        if (hotkey_pressed(hotkeys.item_npc) && !menu_mode && !regular_dialogue_blocked &&
            !synth::ui::MenuFramework::input_captured()) {
            if (!session->object_npcs_ready()) {
                present_notification("SYNTH Item NPCs are not available on this server");
            } else {
                const auto* owner = session.get();
                const auto generation = runtime->generation();
                const auto snapshot = runtime->capture_snapshot(now, synth::runtime::RuntimeCapturePurpose::dialogue);
                if (session.get() != owner || runtime->generation() != generation || !desktop_input.current()) return;
                const auto menu_session = session->menu_session();
                if (snapshot && menu_session && session->connection_ready() &&
                    !synth::ui::ControlMenu::is_open() && !synth::ui::Chatbox::is_open() &&
                    flat_menu::open_item_npc(*snapshot, *menu_session)) {
                    hand_input_to_menu();
                } else {
                    present_notification("SYNTH Item NPC panel is unavailable right now");
                }
            }
        }
        // The wheel's New portrait and the chat's Soulgaze buttons take the same PipVision pictures as the hotkey.
        const char* menu_vision = menu_kind(MenuKind::portrait) ? "npc_portrait" :
                                  menu_kind(MenuKind::vision_store) ? "store_only" :
                                  menu_kind(MenuKind::vision_describe) ? "describe" : nullptr;
        const bool pip_gestures = local_configuration ? local_configuration->extended.pip_vision_gestures
                                                      : configuration.extended.pip_vision_gestures;
        const auto pip_vision = desktop_input.pip_vision(hotkeys.pip_vision, regular_dialogue_blocked, pip_gestures);
        // Manual gestures win even on the last frame of automatic preparation.
        const bool manual_vision = menu_vision || desktop_input.pip_vision_pending() ||
                                   pip_vision != synth::input::PressGestureEvent::none;
        const bool background_view = !regular_dialogue_blocked && !menu_mode && !player_in_combat && !captured &&
                                     !chat_composing() && desktop_input.current();
        if (manual_vision) {
            session->cancel_auto_portrait("manual_vision");
        }
        if (manual_vision || !background_view) {
            if (pip_vision_pending && (pip_vision_pending->automatic || pip_vision_pending->mode == "npc_describe" ||
                                       pip_vision_pending->mode == "npc_view"))
                drop_pip_vision_capture();
        }
        bool automatic_portrait = false;
        std::optional<std::string> pip_vision_mode;
        std::optional<flat_menu::Target> pip_vision_retained;
        std::shared_ptr<const synth::media_capture::CapturedImage> portrait_image;
        bool camera_retry = false;
        bool crosshair_portrait = false;
        if (menu_vision && pip_vision_pending) present_notification("SYNTH PipVision capture is still processing");
        if (pip_vision_pending && pip_vision_pending->frames == 0) {
            if (pip_vision_pending->isolated) {
                auto& pending = *pip_vision_pending;
                const bool is_player = pending.mode == "player_portrait";
                const bool retained_ok = is_player || (pending.retained && !pending.retained->session.is_cancelled());
                auto state = IsolatedPortrait::State::stale;
                if (pending.retry_after != synth::core::SnapshotClock::time_point{}) {
                    if (!session->isolated_portrait_ready() || !retained_ok) {
                        state = IsolatedPortrait::State::stale;
                    } else if (now < pending.retry_after) {
                        state = IsolatedPortrait::State::pending;
                    } else {
                        pending.retry_after = {};
                        if (!is_player && IsolatedPortrait::installed() &&
                            isolated_portrait.begin(pending.retained->form_id, pending.retained->base_form_id, 1)) {
                            REX::INFO("SYNTH PipVision: Afterglow retry {}/2 started (ref={:08X} base={:08X} gen={})",
                                pending.isolated_retries, pending.retained->form_id, pending.retained->base_form_id,
                                isolated_portrait.last_request_generation());
                            pending.deadline = now + std::chrono::seconds{30};
                            state = IsolatedPortrait::State::pending;
                        } else {
                            REX::WARN("SYNTH PipVision: Afterglow retry {}/2 begin() rejected (detail={}); falling back to camera",
                                pending.isolated_retries, isolated_portrait.last_poll_detail());
                            state = IsolatedPortrait::State::failed;
                        }
                    }
                } else if (session->isolated_portrait_ready() && retained_ok) {
                    // The future comes from a packaged task. Dropping it never joins the encoder.
                    if (pending.encoded.valid()) {
                        state = IsolatedPortrait::State::pending;
                        if (pending.encoded.wait_for(std::chrono::seconds{0}) == std::future_status::ready) {
                            try {
                                portrait_image = pending.encoded.get();
                                state = portrait_image ? IsolatedPortrait::State::ready : IsolatedPortrait::State::stale;
                            } catch (const std::future_error&) {
                                // A discarded task breaks the promise. Never retry a cancelled turn.
                                state = IsolatedPortrait::State::stale;
                            } catch (const std::runtime_error&) {
                                state = IsolatedPortrait::State::failed;
                            }
                        }
                    } else {
                        synth::media_capture::CapturedPixels pixels;
                        state = isolated_portrait.poll_batch(pixels);
                        if (state == IsolatedPortrait::State::ready) {
                            REX::INFO("SYNTH PipVision: Afterglow render ready (mode={} polls={} elapsed_ms={}), encoding...",
                                pending.mode, isolated_portrait.poll_count(), isolated_portrait.last_elapsed_ms());
                            pending.deadline = now + std::chrono::seconds{2};
                            const auto encode_turn = is_player ? session->background_turn() : pending.retained->session;
                            pending.encoded = session->encode_isolated_portrait(
                                std::move(pixels), encode_turn, pending.deadline);
                            state = pending.encoded.valid() ? IsolatedPortrait::State::pending : IsolatedPortrait::State::failed;
                        }
                    }
                }
                if (pending.retry_after == synth::core::SnapshotClock::time_point{} &&
                    state == IsolatedPortrait::State::failed && isolated_portrait.active() && !isolated_portrait.current()) {
                    state = IsolatedPortrait::State::stale;
                }
                const auto begin_camera_fallback = [&] {
                    REX::WARN("SYNTH PipVision: isolated portrait switching to camera fallback on original target (ref={:08X} detail={} polls={} elapsed_ms={})",
                        pending.retained ? pending.retained->form_id : 0U, isolated_portrait.last_poll_detail(),
                        isolated_portrait.poll_count(), isolated_portrait.last_elapsed_ms());
                    isolated_portrait.reset();
                    pending.encoded = {};
                    pending.retry_after = {};
                    pending.isolated = false;
                    pending.camera_retry = true;
                    const auto& behavior = session->configuration().behavior;
                    if (pip_vision_presentation.begin(behavior.pip_vision_hide_hud, behavior.pip_vision_portrait_fov)) {
                        pending.frames = 2;
                        pending.deadline = now + std::chrono::seconds{2};
                    }
                };
                if (is_player && (state == IsolatedPortrait::State::stale || state == IsolatedPortrait::State::failed)) {
                    const char* reason = state == IsolatedPortrait::State::failed ? "afterglow_failed" : "stale";
                    REX::WARN("SYNTH PipVision: discarded player isolated portrait (state={} detail={} polls={} elapsed_ms={} req_gen={} cur_gen={})",
                        reason, isolated_portrait.last_poll_detail(), isolated_portrait.poll_count(),
                        isolated_portrait.last_elapsed_ms(), isolated_portrait.last_request_generation(),
                        isolated_portrait.last_observed_generation());
                    session->on_player_portrait_result(false, isolated_portrait.last_poll_detail(), now);
                    drop_pip_vision_capture();
                } else if (state == IsolatedPortrait::State::stale) {
                    REX::WARN("SYNTH PipVision: manual isolated portrait stale (ref={:08X} detail={} polls={} elapsed_ms={} req_gen={} cur_gen={} retry={}/2)",
                        pending.retained ? pending.retained->form_id : 0U, isolated_portrait.last_poll_detail(),
                        isolated_portrait.poll_count(), isolated_portrait.last_elapsed_ms(),
                        isolated_portrait.last_request_generation(), isolated_portrait.last_observed_generation(),
                        pending.isolated_retries);
                    if (!pending.automatic && retained_ok && pending.isolated_retries < 2 &&
                        session->isolated_portrait_ready() && IsolatedPortrait::installed()) {
                        isolated_portrait.reset();
                        pending.encoded = {};
                        ++pending.isolated_retries;
                        pending.retry_after = now + std::chrono::milliseconds{300};
                        pending.deadline = now + std::chrono::seconds{30};
                        REX::INFO("SYNTH PipVision: scheduling Afterglow retry {}/2 in 300ms", pending.isolated_retries);
                    } else if (!pending.automatic && retained_ok) {
                        begin_camera_fallback();
                    } else {
                        drop_pip_vision_capture();
                    }
                } else if (state == IsolatedPortrait::State::ready) {
                    pending.isolated = false;
                } else if (state == IsolatedPortrait::State::failed) {
                    begin_camera_fallback();
                }
            }
            if (pip_vision_pending && !pip_vision_pending->isolated && pip_vision_pending->frames == 0) {
                auto& pending = *pip_vision_pending;
                automatic_portrait = pending.automatic;
                camera_retry = pending.camera_retry;
                crosshair_portrait = pending.crosshair_portrait;
                pip_vision_mode = std::move(pending.mode);
                pip_vision_retained = std::move(pending.retained);
                pip_vision_pending.reset();
            }
        } else if (!pip_vision_pending && !regular_dialogue_blocked &&
                   (menu_vision || pip_vision != synth::input::PressGestureEvent::none)) {
            if (menu_kind(MenuKind::portrait)) pip_vision_retained = menu_action->target;
            const std::string mode = menu_vision ? menu_vision
                                     : pip_vision == synth::input::PressGestureEvent::double_tap
                                         ? "npc_portrait"
                                         : pip_vision == synth::input::PressGestureEvent::hold
                                               ? "describe"
                                               : "store_only";
            const auto& behavior = session->configuration().behavior;
            // Try an isolated manual portrait before changing the player's HUD or field of view.
            if (mode == "npc_portrait") {
                const auto* owner = session.get();
                const auto generation = runtime->generation();
                auto snapshot = runtime->capture_snapshot(now);
                if (session.get() != owner || runtime->generation() != generation || !desktop_input.current()) return;
                if (auto target = session->prepare_manual_portrait(snapshot, pip_vision_retained ? &*pip_vision_retained : nullptr)) {
                    if (session->isolated_portrait_ready() && IsolatedPortrait::installed() &&
                        isolated_portrait.begin(target->form_id, target->base_form_id)) {
                        REX::INFO("SYNTH PipVision: isolated portrait accepted via {} (ref={:08X} base={:08X} gen={})",
                            pip_vision_retained ? "wheel" : "crosshair", target->form_id, target->base_form_id,
                            isolated_portrait.last_request_generation());
                        pip_vision_pending = PendingPipVision{mode, std::move(target), owner, generation.value(),
                            0, now + std::chrono::seconds{30}, false, true, false, !pip_vision_retained};
                    } else {
                        if (session->isolated_portrait_ready() && IsolatedPortrait::installed()) {
                            REX::WARN("SYNTH PipVision: Afterglow begin() rejected manual portrait (ref={:08X} base={:08X} detail={}); using camera fallback",
                                target->form_id, target->base_form_id, isolated_portrait.last_poll_detail());
                        }
                        // Admission can fail before a ticket exists. Keep the same recipient through camera settling.
                        camera_retry = true;
                        crosshair_portrait = !pip_vision_retained;
                        pip_vision_retained = std::move(target);
                    }
                } else {
                    present_notification("SYNTH PipVision: target an NPC first");
                    return;
                }
            }
            if (!pip_vision_pending) {
                if (pip_vision_presentation.begin(behavior.pip_vision_hide_hud,
                        mode == "npc_portrait" ? behavior.pip_vision_portrait_fov : 0)) {
                    pip_vision_pending = PendingPipVision{mode, std::move(pip_vision_retained), session.get(),
                        runtime->generation().value(), 2, now + std::chrono::seconds{2}, false, false,
                        camera_retry, crosshair_portrait};
                } else {
                    pip_vision_mode = mode;
                }
            }
        } else if (!pip_vision_pending && !manual_vision && !regular_dialogue_blocked && !menu_mode && !player_in_combat && !captured &&
                   !chat_composing() && session->place_capture_due(now)) {
            // A background place look always hides the HUD first, then takes the picture two frames later.
            if (pip_vision_presentation.begin(true, 0)) {
                pip_vision_pending = PendingPipVision{"place_describe", std::nullopt, session.get(),
                    runtime->generation().value(), 2, now + std::chrono::seconds{2}};
            } else {
                pip_vision_mode = "place_describe";
            }
        } else if (!pip_vision_pending && background_view && !manual_vision &&
                   session->npc_capture_due(now, synth::FlatPerceptionScan::playerSees)) {
            // A background NPC look hides the HUD the same way. Without that it is skipped: the HUD would cover the NPC.
            if (pip_vision_presentation.begin(true, 0))
                pip_vision_pending = PendingPipVision{"npc_describe", std::nullopt, session.get(),
                    runtime->generation().value(), 2, now + std::chrono::seconds{2}};
        } else if (!pip_vision_pending && background_view && !manual_vision &&
                   session->npc_view_due(now, synth::FlatPerceptionScan::sharesView)) {
            // A picture of what an NPC sees, under the same rule.
            if (pip_vision_presentation.begin(true, 0))
                pip_vision_pending = PendingPipVision{"npc_view", std::nullopt, session.get(),
                    runtime->generation().value(), 2, now + std::chrono::seconds{2}};
        }
        if (!pip_vision_mode && !pip_vision_pending && background_view && !manual_vision &&
            session->isolated_portrait_ready() && IsolatedPortrait::installed()) {
            std::string active_playthrough;
            try { active_playthrough = synth::adapters::commonlib::playthrough_id(); } catch (const std::exception&) {}
            if (!active_playthrough.empty() && session->player_portrait_due(now, active_playthrough)) {
                if (auto* player = RE::PlayerCharacter::GetSingleton()) {
                    const auto* base = player->GetNPC();
                    const auto player_ref = player->GetFormID();
                    const auto player_base = base ? base->GetFormID() : 0x00000007U;
                    const auto readiness = IsolatedPortrait::inspect_player();
                    if (player_ref != 0 && player_base != 0 && isolated_portrait.begin(player_ref, player_base)) {
                        REX::INFO("SYNTH PipVision: automatic isolated player portrait queued via Afterglow "
                                  "(ref={:08X} base={:08X} camera={} radius={:.1f} gen={})",
                            player_ref, player_base, readiness.camera_state, readiness.state.bound_radius,
                            isolated_portrait.last_request_generation());
                        pip_vision_pending = PendingPipVision{"player_portrait", std::nullopt, session.get(),
                            runtime->generation().value(), 0, now + std::chrono::seconds{30}, false, true};
                    } else {
                        REX::WARN("SYNTH PipVision: Afterglow begin() rejected player portrait "
                                  "(ref={:08X} base={:08X} camera={} radius={:.1f} reason={} detail={})",
                            player_ref, player_base, readiness.camera_state, readiness.state.bound_radius,
                            readiness.reason, isolated_portrait.last_poll_detail());
                        session->on_player_portrait_result(false, "afterglow_begin_rejected", now);
                    }
                }
            }
        }
        if (!pip_vision_mode && !pip_vision_pending && background_view && !manual_vision && session->portrait_due(now)) {
            // Only the guarded flat presentation adapter can hide the HUD for an automatic photo.
            if (const auto window = synth::adapters::FlatCapturePresentation::game_window();
                window && window == GetForegroundWindow() &&
                pip_vision_presentation.begin(true, session->configuration().behavior.pip_vision_portrait_fov)) {
                pip_vision_pending = PendingPipVision{"npc_portrait", std::nullopt, session.get(),
                    runtime->generation().value(), 2, now + std::chrono::seconds{2}, true};
            } else {
                session->cancel_auto_portrait("presentation_failed");
            }
        }
        if (pip_vision_mode) {
            // Restore the HUD and FOV even if snapshot collection or window capture throws.
            struct RestorePresentation {
                ~RestorePresentation() {
                    isolated_portrait.reset();
                    pip_vision_presentation.end();
                }
            } restore;
            const auto* owner = session.get();
            const auto generation = runtime->generation();
            auto snapshot = runtime->capture_snapshot(now);
            if (session.get() != owner || runtime->generation() != generation || !desktop_input.current()) {
                drop_pip_vision_capture();
                return;
            }
            // The pixels are frozen inside submit, so the screen is restored right after it.
            if (automatic_portrait) {
                session->capture_auto_portrait(std::move(snapshot), synth::adapters::FlatCapturePresentation::game_window);
            } else if (*pip_vision_mode == "player_portrait") {
                if (portrait_image) {
                    synth::client::VisualCapture::IsolatedFrame frame;
                    frame.image = std::move(portrait_image);
                    frame.current = [&] {
                        if (isolated_portrait.current()) return true;
                        REX::INFO("SYNTH PipVision: discarded stale encoded player portrait");
                        return false;
                    };
                    const bool ok = session->submit_player_portrait(std::move(snapshot), std::move(frame));
                    session->on_player_portrait_result(ok, ok ? "submitted" : "submit_rejected", now);
                } else {
                    session->on_player_portrait_result(false, "encoded_empty", now);
                }
            } else if (*pip_vision_mode == "npc_describe") {
                session->capture_npc_look(std::move(snapshot));
            } else if (*pip_vision_mode == "npc_view") {
                session->capture_npc_view(std::move(snapshot), synth::FlatPerceptionScan::sharesView);
            } else {
                // A delayed camera retry must still point at the original recipient.
                if (camera_retry && (!snapshot || !pip_vision_retained ||
                    snapshot->picked_actor_form_id() != pip_vision_retained->form_id)) {
                    REX::WARN("SYNTH PipVision: camera fallback aborted; player no longer pointing at target {:08X}",
                        pip_vision_retained ? pip_vision_retained->form_id : 0U);
                    if (*pip_vision_mode == "npc_portrait") {
                        present_notification("SYNTH PipVision: portrait capture failed; look at the NPC and try again");
                    }
                    return;
                }
                synth::client::VisualCapture::IsolatedFrame frame;
                if (portrait_image) {
                    frame.image = std::move(portrait_image);
                    frame.current = [&] {
                        if (isolated_portrait.current() && !pip_vision_retained->session.is_cancelled()) return true;
                        REX::INFO("SYNTH PipVision: discarded stale encoded portrait");
                        return false;
                    };
                }
                // The chat's PipVision dot no longer claims stored or missing for this place this session.
                if (*pip_vision_mode == "store_only" && snapshot) session->note_place_capture(*snapshot);
                (void)session->submit_visual_capture(std::move(snapshot), *pip_vision_mode,
                    pip_vision_retained ? &*pip_vision_retained : nullptr, std::move(frame), crosshair_portrait);
            }
        }
        if (!menu_mode && player_inventory_refresh.due(runtime->generation().value(), now,
                session->acknowledged_inventory_frame()) && session->context_observation_ready()) {
            const auto* owner_session = session.get();
            const auto generation = runtime->generation();
            const auto native_epoch = synth::adapters::FlatPickedReference::stamp();
            const auto revision = player_inventory_refresh.attempt(now);
            auto snapshot = runtime->capture_snapshot(synth::core::SnapshotClock::now(),
                synth::runtime::RuntimeCapturePurpose::player_inventory);
            if (session.get() != owner_session || runtime->generation() != generation ||
                synth::adapters::FlatPickedReference::stamp() != native_epoch ||
                lifecycle.state() != synth::adapters::LifecycleState::ready) return;
            const auto accepted = session->observe_world_context(snapshot, true);
            if (accepted) player_inventory_refresh.submitted(revision, snapshot->frame());
            REX::DEBUG("SYNTH player inventory: {} rows, {}, admitted {}, frame {}, generation {}",
                snapshot->player().inventory().size(), snapshot->player().inventory_observation(),
                accepted, snapshot->frame(), generation.value());
        }
        const auto wheel_activate = menu_kind(MenuKind::activate);
        const auto wheel_deactivate = menu_kind(MenuKind::deactivate);
        const auto hotkey_manual = session && !regular_dialogue_blocked &&
                                   hotkey_pressed(hotkeys.manual_activate);
        const auto manual = session && !regular_dialogue_blocked &&
                            (hotkey_manual || wheel_activate || wheel_deactivate);
        const auto manual_action = wheel_deactivate ? synth::client::ActivationTriggers::ManualAction::disable
                                 : wheel_activate ? synth::client::ActivationTriggers::ManualAction::enable
                                                  : synth::client::ActivationTriggers::ManualAction::toggle;
        const auto periodic = session && !session->runtime_paused() && now >= next_context_publish;
        const auto automatic = periodic && !regular_dialogue_blocked &&
                               configuration.activation.enabled;
        trace_pump_phase("context publish");
        if (manual || periodic) {
            const auto trace_background = periodic && !manual && trace_first_background_cycle;
            if (trace_background) {
                REX::INFO("SYNTH runtime: first background cycle beginning shallow capture");
            }
            const auto* owner = session.get();
            const auto generation = runtime->generation();
            auto snapshot = runtime->capture_snapshot(
                now, manual ? synth::runtime::RuntimeCapturePurpose::dialogue
                            : synth::runtime::RuntimeCapturePurpose::background);
            if (session.get() != owner || runtime->generation() != generation) return;
            if (manual && !desktop_input.current()) return;
            if (trace_background) {
                REX::INFO("SYNTH runtime: first background shallow capture returned");
            }
            // First entry into a named location: its catalog record is queued before this snapshot's context.
            session->note_location_entry(*runtime, snapshot);
            if (periodic && !manual) {
                session->refresh_object_npc_names(*runtime, snapshot);
                session->note_item_descriptions(*runtime, snapshot);
            }
            session->observe_place(snapshot, now);
            if (periodic && !manual) session->observe_npc_vision(snapshot, now);
            if (periodic && !manual && background_view && !manual_vision && !pip_vision_pending && !pip_vision_mode)
                session->observe_portraits(snapshot, now);
            session->observe_companion_encounter(snapshot);
            if (periodic && !manual) session->observe_party(snapshot);
            const auto player_history = periodic && !manual && session->publish_player_event(snapshot);
            const auto combat_bark = periodic && !manual && !player_history &&
                                     session->maybe_trigger_combat_bark(snapshot, now);
            if (trace_background) {
                REX::INFO("SYNTH runtime: first background combat gate complete");
            }
            const auto companion_comment = periodic && session->maybe_trigger_companion_comment(snapshot, now,
                regular_dialogue_blocked || manual || player_history || combat_bark);
            // A companion reading aloud goes on before any unprompted line (server ReadingManager).
            const auto reading = periodic && !regular_dialogue_blocked && !manual && !player_history && !combat_bark &&
                                 !companion_comment && session->maybe_continue_reading(snapshot, now);
            const auto player_reaction = periodic && !regular_dialogue_blocked && !manual && !player_history && !combat_bark &&
                                         !companion_comment && !reading && session->maybe_trigger_player_reaction(snapshot, now);
            const auto quest_reaction = periodic && !regular_dialogue_blocked && !manual && !player_history && !combat_bark && !companion_comment &&
                                        !reading && !player_reaction && session->maybe_trigger_quest_reaction(snapshot, now);
            const auto world_reaction = periodic && !regular_dialogue_blocked && !manual && !player_history && !combat_bark && !companion_comment &&
                                        !reading && !player_reaction && !quest_reaction && session->maybe_trigger_world_reaction(snapshot, now);
            const auto overheard_reaction = periodic && !regular_dialogue_blocked && !manual && !player_history && !combat_bark &&
                                            !companion_comment && !reading && !player_reaction && !quest_reaction && !world_reaction &&
                                            session->maybe_trigger_overheard_reaction(snapshot, now);
            const auto bored = periodic && !regular_dialogue_blocked && !manual && !player_history && !combat_bark && !companion_comment &&
                               !reading && !player_reaction && !quest_reaction && !world_reaction && !overheard_reaction &&
                               session->maybe_trigger_bored(snapshot, now);
            const auto narrator = periodic && !regular_dialogue_blocked && !manual && !player_history && !combat_bark && !companion_comment &&
                                  !reading && !player_reaction && !quest_reaction && !world_reaction && !overheard_reaction && !bored &&
                                  session->maybe_trigger_narrator(snapshot, now);
            if (periodic && !manual) {
                (void)session->poll_return_greetings(snapshot, now,
                    regular_dialogue_blocked || player_history || combat_bark || companion_comment || reading ||
                    player_reaction || quest_reaction || world_reaction || overheard_reaction || bored || narrator);
            }
            if (trace_background) {
                REX::INFO("SYNTH runtime: first background boredom gate complete");
            }
            if (manual || (automatic && !player_history && !combat_bark && !companion_comment && !reading && !bored && !quest_reaction &&
                           !player_reaction && !world_reaction && !overheard_reaction && !narrator)) {
                (void)session->activate_target(snapshot, manual,
                    (wheel_activate || wheel_deactivate) ? &menu_action->target : nullptr, manual_action);
            }
            if (periodic && !manual && !player_history)
                (void)session->observe_world_context(std::move(snapshot));
            next_context_publish = now + std::chrono::seconds{2};
            if (trace_background) {
                trace_first_background_cycle = false;
                REX::INFO("SYNTH runtime: first background cycle complete");
            }
        }
    } catch (const std::exception& error) {
        present_notification(std::string{"SYNTH runtime: "} + error.what());
        synth::integration::external_requests.set_available(false);
        next_context_publish = now + std::chrono::seconds{2};
    }
}

// Prevents exceptions from escaping the engine-owned Main::Update callback.
void pump_runtime() noexcept {
    bool dub_checked{};
    try {
        pump_runtime_impl(dub_checked);
    } catch (const std::exception& error) {
        drop_pip_vision_capture();
        if (runtime) runtime->restore_music_safely();
        REX::WARN("SYNTH runtime callback failed: {}", error.what());
        synth::integration::external_requests.set_available(false);
    } catch (...) {
        drop_pip_vision_capture();
        if (runtime) runtime->restore_music_safely();
        REX::WARN("SYNTH runtime callback failed with an unknown exception");
        synth::integration::external_requests.set_available(false);
    }
    // Dwell, loading and exceptional exits cannot leave a borrowed response playing.
    if (!dub_checked && session && session->dubs_enabled()) session->observe_dub(0, nullptr, false, {}, false);
    desktop_input.finish_frame(session.get());
    if (pip_vision_pending && !desktop_input.current()) drop_pip_vision_capture();
    // After the catch: a pump that threw still returned, so the frame is not the
    // hang the markers are looking for.
    finish_pump_trace();
}

// Run orderly teardown on the final game-thread tick before Fallout exits the
// main loop into Main::Shutdown (and before CRT/DLL_PROCESS_DETACH static dtors).
void shutdown_runtime() noexcept {
    EngineMainUpdatePump::request_stop();
    const auto started = std::chrono::steady_clock::now();
    try {
        synth::adapters::NativeFaultRecorder::phase("shutdown");
        REX::INFO("SYNTH runtime: game quit detected; stopping runtime before engine shutdown");
        defer_lifecycle(lifecycle.handle(synth::adapters::LifecycleEvent::shutdown));
        (void)deferred_lifecycle.take();
        apply_lifecycle(LifecycleAction::stop);
        const auto elapsed_ms = std::chrono::duration_cast<std::chrono::milliseconds>(
            std::chrono::steady_clock::now() - started).count();
        REX::INFO("SYNTH runtime: orderly shutdown complete in {} ms", elapsed_ms);
    } catch (const std::exception& error) {
        REX::WARN("SYNTH runtime shutdown failed: {}", error.what());
    } catch (...) {
        REX::WARN("SYNTH runtime shutdown failed with an unknown exception");
    }
    synth::adapters::NativeFaultRecorder::phase("engine shutdown");
}

void apply_lifecycle(LifecycleAction action) {
    if (action == LifecycleAction::invalidate || action == LifecycleAction::invalidate_and_ready || action == LifecycleAction::stop)
        radio_probe.invalidate();
    if (action == LifecycleAction::invalidate || action == LifecycleAction::invalidate_and_ready || action == LifecycleAction::stop)
        synth::adapters::FlatMenuPause::sync(false);
    if (action == LifecycleAction::invalidate || action == LifecycleAction::invalidate_and_ready || action == LifecycleAction::stop)
        synth::adapters::FlatRestEvents::invalidate();
    if (action == LifecycleAction::stop) {
        EngineMainUpdatePump::request_stop();
        synth::adapters::NativeFaultRecorder::phase("shutdown: probes");
        if (dispatcher != nullptr) {
            dispatcher->stop_accepting(true);
        }
        if (session_host != nullptr) {
            session_host->prepare_process_exit();
        }
        connection_watch.stop();
#if defined(SYNTH_PRISMA_F4)
        flat_menu::stop_startup_probe();
#endif
        synth::adapters::commonlib::FlatInteractInspection::shutdown();
        synth::adapters::NativeFaultRecorder::phase("shutdown: invalidate");
        drop_pip_vision_capture();
        invalidate_sessions(true);
        synth::ModEvents::get().open(0);
        synth::client::MouthBusy::get().open(0);
        synth::client::ActorLocks::get().open(0);
        synth::adapters::commonlib::clear_pending_travel_to();
        synth::adapters::FlatReadingEvents::reset();
        reading_recents.clear();
        synth::adapters::FlatWorldEvents::reset();
        synth::adapters::commonlib::FlatLoadDoors::clear_cache();
        synth::adapters::commonlib::SettlementScan::clear();
        synth::adapters::commonlib::MerchantStockScan::clear();
        synth::adapters::commonlib::PowerArmorDetailScan::clear();
        synth::adapters::commonlib::PlayerStatsScan::clear();
        synth::adapters::FlatDetailEvents::reset();
        synth::adapters::FlatActivationEvents::reset();
        synth::adapters::FlatPerkEvents::reset();
        synth::adapters::FlatMagazineEvents::reset();
        synth::adapters::FlatSpeechChallengeEvents::reset();
        synth::adapters::FlatDiscoveryEvents::reset();
        synth::adapters::FlatReadableNotes::invalidate();
        synth::NpcTravel::get().reset();
        synth::CharacterPlacement::get().reset();
        synth::adapters::NativeFaultRecorder::phase("shutdown: runtime");
        try {
            synth::ui::MenuFramework::publish({});
            if (runtime) {
                dialogue_subtitles.present({});
                runtime->restore_music_safely();
                face_animation.reset(*runtime);
                (void)runtime->invalidate();
            }
        } catch (...) {
            REX::WARN("SYNTH runtime: optional presentation cleanup threw during shutdown");
        }
        profile_timer_paused_at = {};
        runtime_ready_after = synth::core::SnapshotClock::time_point::max();
        // Join coordinator and session workers before Main::Shutdown / DLL_PROCESS_DETACH.
        synth::adapters::NativeFaultRecorder::phase("shutdown: host join");
        synth::features::bgl::BglNavGraph::instance().stop();
        session_host.reset();
        dispatcher.reset();
        runtime.reset();
        return;
    }
    if (runtime == nullptr) {
        return;
    }
    switch (action) {
    case LifecycleAction::ready:
        runtime_ready_after = synth::core::SnapshotClock::now() + std::chrono::seconds{2};
        connection_watch.game_loaded(synth::core::SnapshotClock::now());
        break;
    case LifecycleAction::invalidate:
        invalidate_sessions(true);
        publish_ui_configuration();
        if (runtime) face_animation.reset(*runtime);
        profile_timer_paused_at = {};
        runtime_ready_after = synth::core::SnapshotClock::time_point::max();
        (void)runtime->invalidate();
        break;
    case LifecycleAction::invalidate_and_ready:
        invalidate_sessions(true);
        publish_ui_configuration();
        if (runtime) face_animation.reset(*runtime);
        profile_timer_paused_at = {};
        runtime_ready_after = synth::core::SnapshotClock::now() + std::chrono::seconds{2};
        connection_watch.game_loaded(synth::core::SnapshotClock::now());
        (void)runtime->invalidate();
        break;
    case LifecycleAction::stop:
    case LifecycleAction::none:
    case LifecycleAction::rejected:
        break;
    }
}

// One line per NewGame/PostLoadGame resolution. The UUID itself is not logged.
void report_identity(const synth::core::ResolvedIdentity& identity) noexcept {
    using synth::core::IdentityResolution;
    try {
        switch (identity.resolution) {
        case IdentityResolution::restored:
            REX::INFO("SYNTH playthrough identity restored from the loaded save");
            break;
        case IdentityResolution::new_game:
            REX::INFO("SYNTH playthrough identity created for a new game");
            break;
        case IdentityResolution::separated:
            REX::WARN("SYNTH playthrough identity: {}; this world starts a separate history and does not continue "
                      "earlier server memory", synth::core::to_string(identity.cause));
            break;
        case IdentityResolution::random_failed:
            REX::WARN("SYNTH playthrough identity unavailable: system random generation failed; SYNTH stays "
                      "inactive in this world");
            break;
        case IdentityResolution::load_failed:
            REX::INFO("SYNTH playthrough identity: the load failed; no identity is active");
            break;
        case IdentityResolution::stale:
            break;
        }
    } catch (...) {}
}

// Callback-time lifecycle work: clear event sources now, then hand teardown to the game-thread pump.
void defer_lifecycle(LifecycleAction action) noexcept {
    if (action == LifecycleAction::invalidate || action == LifecycleAction::invalidate_and_ready || action == LifecycleAction::stop) {
        synth::adapters::FlatInventoryChanges::invalidate();
        synth::adapters::FlatActorEvents::invalidate();
        synth::adapters::FlatPickedReference::invalidate();
        synth::adapters::FlatRestEvents::invalidate();
        synth::adapters::FlatQuestEvents::invalidate();
        synth::adapters::FlatReadableNotes::invalidate();
    }
    if (action==LifecycleAction::invalidate || action==LifecycleAction::invalidate_and_ready || action==LifecycleAction::stop) {
        synth::integration::external_requests.set_available(false);
        synth::radio::probe_mailbox.invalidate();
    }
    deferred_lifecycle.push(action);
}

// Revert outside a load already revoked the identity, which closes capture and dispatch at once; the
// session teardown follows the existing deferred lifecycle path.
void on_identity_revoked() noexcept {
    defer_lifecycle(lifecycle.handle(synth::adapters::LifecycleEvent::return_to_main_menu));
}

void on_save_write_failed() noexcept {
    try {
        REX::WARN("SYNTH playthrough identity: the co-save record could not be written; loading this save "
                  "later starts a separate history");
    } catch (...) {}
}

// Logs the connected recording devices once at load, so [OpenMic] MicrophoneDevice can be set by hand
// (VR has no in-game picker). The IDs name audio hardware, not the player.
void log_microphone_devices() noexcept {
    try {
        for (const auto& device : synth::input::NativeMicrophone::devices())
            REX::INFO("SYNTH microphone device: name=\"{}\" id={}{}", device.name, device.id,
                device.is_default ? " (Windows default)" : "");
    } catch (...) {}
}

void on_f4se_message(F4SE::MessagingInterface::Message* message) noexcept {
    if (message == nullptr || lifecycle.state() == synth::adapters::LifecycleState::stopped) {
        return;
    }
    LifecycleAction action{LifecycleAction::none};
    switch (message->type) {
    case F4SE::MessagingInterface::kPostLoad:
        (void)synth::adapters::FlatPickedReference::install();
        (void)synth::adapters::FlatReadableNotes::install();
        (void)synth::adapters::FlatRestEvents::install();
        (void)synth::adapters::FlatQuestEvents::install();
        (void)synth::adapters::FlatActorEvents::install();
        (void)synth::adapters::FlatInventoryChanges::install();
        (void)synth::adapters::FlatReadingEvents::install();
        (void)synth::adapters::FlatWorldEvents::install();
        synth::adapters::FlatDetailEvents::install();
        synth::adapters::FlatActivationEvents::install();
        // F4SE maps every plugin before dispatching this, so the optional
        // F4SE Menu Framework module resolves regardless of plugins.txt order.
        // Registration is a no-op when the framework is not installed.
        synth::ui::MenuFramework::register_surface();
        flat_confirmation_view::init();
        log_microphone_devices();
        return;
    case F4SE::MessagingInterface::kPreLoadGame:
        drop_pip_vision_capture();
        synth::HeadTracking::get().forgetAll();
        synth::NpcTravel::get().reset();
        synth::CharacterPlacement::get().reset();
        synth::PluginSync::get().clear_cache();
        synth::core::object_npc_store().clear();
        synth::adapters::commonlib::save_context_store.begin_load(
            synth::core::extract_save_filename(message->data, message->dataLen));
        // A load moves time and the player; the fast-travel sample must not compare across it.
        synth::adapters::FlatWorldEvents::reset();
        synth::adapters::FlatDetailEvents::reset();
        synth::adapters::FlatActivationEvents::reset();
        synth::adapters::FlatPerkEvents::reset();
        synth::adapters::FlatMagazineEvents::reset();
        synth::adapters::FlatSpeechChallengeEvents::reset();
        synth::adapters::FlatDiscoveryEvents::reset();
        action = lifecycle.handle(synth::adapters::LifecycleEvent::pre_load_game);
        break;
    case F4SE::MessagingInterface::kPostLoadGame: {
        // The load result is the pointer value itself: exactly 1 with dataLen exactly 1. It is never
        // dereferenced, and any other value is a failed load.
        const auto loaded = message->dataLen == 1 && reinterpret_cast<std::uintptr_t>(message->data) == 1;
        synth::core::ResolvedIdentity identity{synth::core::IdentityResolution::stale};
        try {
            identity = synth::adapters::commonlib::save_context_store.finish_load(
                loaded, synth::adapters::commonlib::system_random_identity);
        } catch (...) {}
        report_identity(identity);
        // Only a resolved current identity reopens the world; a failed, stale or repeated PostLoadGame
        // leaves PreLoadGame's teardown in place and capture closed.
        if (!synth::core::identity_resolved(identity)) return;
        action = lifecycle.handle(synth::adapters::LifecycleEvent::post_load_game);
        break;
    }
    case F4SE::MessagingInterface::kPostSaveGame:
        // F4SE reports the finished write of a save; the pump sends the one best-effort signal.
        ++synth::adapters::commonlib::FlatInteractInspection::exchangeEpoch;
        save_created_pending.store(true, std::memory_order_release);
        return;
    case F4SE::MessagingInterface::kNewGame: {
        drop_pip_vision_capture();
        synth::PluginSync::get().clear_cache();
        synth::core::object_npc_store().clear();
        synth::adapters::FlatWorldEvents::reset();
        synth::adapters::FlatDetailEvents::reset();
        synth::adapters::FlatActivationEvents::reset();
        synth::adapters::FlatPerkEvents::reset();
        synth::adapters::FlatMagazineEvents::reset();
        synth::adapters::FlatSpeechChallengeEvents::reset();
        synth::adapters::FlatDiscoveryEvents::reset();
        synth::HeadTracking::get().forgetAll();
        synth::NpcTravel::get().reset();
        synth::CharacterPlacement::get().reset();
        synth::core::ResolvedIdentity identity{synth::core::IdentityResolution::stale};
        try {
            identity = synth::adapters::commonlib::save_context_store.start_new_game(
                synth::adapters::commonlib::system_random_identity);
        } catch (...) {
            // No identity was produced: fail closed and tear the old world down, as for random_failed.
            identity = {synth::core::IdentityResolution::random_failed};
        }
        report_identity(identity);
        // A stale outcome was superseded by a later world change that owns its own lifecycle, so it has none.
        // Without an identity the old world is still torn down, but nothing becomes ready.
        const auto outcome = synth::core::new_game_lifecycle(identity);
        if (outcome == synth::core::NewGameLifecycle::none) return;
        action = lifecycle.handle(outcome == synth::core::NewGameLifecycle::ready
                                      ? synth::adapters::LifecycleEvent::new_game
                                      : synth::adapters::LifecycleEvent::return_to_main_menu);
        break;
    }
    case F4SE::MessagingInterface::kGameDataReady:
        synth::adapters::commonlib::start_bgl_nav_graph();
        action = lifecycle.handle(synth::adapters::LifecycleEvent::game_data_ready);
        break;
    default:
        return;
    }
    defer_lifecycle(action);
}

}  // namespace

F4SE_PLUGIN_VERSION = []() noexcept {
    F4SE::PluginVersionData version{};
    version.PluginVersion({1, 0, 0, 0});
    version.PluginName("SYNTH");
    version.AuthorName("SYNTH contributors");
    version.UsesAddressLibrary(true);
    version.UsesSigScanning(false);
    version.IsLayoutDependent(true);
    version.HasNoStructUse(false);
    version.CompatibleVersions({F4SE::RUNTIME_1_11_240});
    version.MinimumRequiredXSEVersion({0, 7, 9, 0});
    return version;
}();

F4SE_EXPORT bool F4SEPlugin_Query(const F4SE::QueryInterface* query, F4SE::PluginInfo* info) {
    if (info == nullptr) {
        return false;
    }
    info->infoVersion = F4SE::PluginInfo::kVersion;
    info->name = "SYNTH";
    info->version = REL::Version{1, 0, 0, 0}.pack();
    return environment_supported(query);
}

F4SE_PLUGIN_LOAD(const F4SE::LoadInterface* load) {
    if (!environment_supported(load) ||
        !lifecycle.load(synth::adapters::flat_descriptor,
                        synth::core::RuntimeVariant::flat,
                        version_of(load->RuntimeVersion()),
                        version_of(load->F4SEVersion()))) {
        return false;
    }

    F4SE::Init(load, {.trampoline = true, .trampolineSize = 64});
    bool recorder_ready{};
    try {
        recorder_ready = synth::adapters::NativeFaultRecorder::install_game_log();
    } catch (...) {} // Diagnostics must not prevent the plugin from loading.
    if (recorder_ready) {
        REX::INFO("SYNTH native fault recorder armed in the F4SE log directory");
    } else {
        REX::WARN("SYNTH native fault recorder could not open its diagnostic output");
    }
    if (!synth::adapters::commonlib::register_save_context({on_identity_revoked, on_save_write_failed})) {
        synth::adapters::NativeFaultRecorder::uninstall();
        return false;
    }
    if (!synth::adapters::commonlib::register_papyrus_api())
        REX::WARN("SYNTH Papyrus registration unavailable; native dialogue remains enabled");
    const auto* messaging = F4SE::GetMessagingInterface();
    if (messaging == nullptr || messaging->Version() != F4SE::MessagingInterface::kVersion ||
        !messaging->RegisterListener(on_f4se_message)) {
        apply_lifecycle(lifecycle.handle(synth::adapters::LifecycleEvent::shutdown));
        synth::adapters::NativeFaultRecorder::uninstall();
        return false;
    }
    try {
        // Keep long-lived manager/worker infrastructure outside frame
        // callbacks. SYNTH follows that boundary: the host exists before any save
        // can load, and the engine-update pump only exchanges bounded work.
        session_host = std::make_unique<synth::client::PluginSessionHost>(
            synth::core::RuntimeVariant::flat, "1.11.240", [](const synth::client::RequestOutcome& outcome) {
                if (outcome.status == synth::client::RequestStatus::complete)
                    REX::INFO("SYNTH retired server session: {} acknowledged", outcome.request_id);
                else
                    REX::WARN("SYNTH retired locally; server Halt {} not acknowledged (status {})",
                              outcome.request_id, static_cast<int>(outcome.status));
            }, &synth::adapters::commonlib::save_context_store);
    } catch (...) {
        apply_lifecycle(lifecycle.handle(synth::adapters::LifecycleEvent::shutdown));
        synth::adapters::NativeFaultRecorder::uninstall();
        return false;
    }
    if (lifecycle.handle(synth::adapters::LifecycleEvent::plugin_loaded) ==
            LifecycleAction::rejected ||
        !EngineMainUpdatePump::install()) {
        apply_lifecycle(lifecycle.handle(synth::adapters::LifecycleEvent::shutdown));
        synth::adapters::NativeFaultRecorder::uninstall();
        return false;
    }
    return true;
}
#endif
