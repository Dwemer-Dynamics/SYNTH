#include "fallout/adapter_descriptor.hpp"
#include "fallout/adapter_lifecycle.hpp"

#if defined(SYNTH_WITH_F4SE) && defined(SYNTH_WITH_F4SEVR)
#error "flat and VR ABI macros are mutually exclusive"
#endif

#if defined(SYNTH_WITH_F4SEVR)
#include "fallout/vr/vr_fallout_runtime.hpp"
#include "fallout/vr/VrJournal.h"
#include "fallout/vr/VrApproval.h"
#include "fallout/vr/VrDashboard.h"
#include "fallout/vr/VrInput.h"
#include "fallout/vr/VrFrik.h"
#include "fallout/vr/VrGestures.h"
#include "fallout/vr/VrExchange.h"
#include "fallout/vr/vr_resurrections.hpp"
#include "fallout/vr/VrWorldEvents.h"
#include "fallout/vr/VrDetailEvents.h"
#include "fallout/vr/VrPerceptionScan.h"
#include "fallout/vr/VrLocationCatalog.h"
#include "fallout/vr/VrDrunkStumble.h"
#include "fallout/vr/VrObjectNpcHooks.h"
#include "fallout/vr/VrContextSources.h"
#include "fallout/vr/VrHaptics.h"
#include "fallout/vr/VrSubtitles.h"
#include "fallout/vr/VrWrist.h"
#include "fallout/vr/VrStatus.h"
#include "fallout/commonlib_actions.hpp"
#include "fallout/commonlib_capture.hpp"
#include "fallout/musician_performance.hpp"
#include "fallout/commonlib_item_text.hpp"
#include "fallout/commonlib_message_box.hpp"
#include "fallout/commonlib_runtime_actors.hpp"
#include "fallout/commonlib_settlements.hpp"
#include "fallout/commonlib_merchant_stock.hpp"
#include "fallout/commonlib_power_armor_detail.hpp"
#include "fallout/commonlib_player_stats.hpp"
#include "fallout/commonlib_external_requests.hpp"
#include "fallout/commonlib_papyrus_api.hpp"
#include "fallout/commonlib_save_context.hpp"
#include "fallout/game_thread_dispatcher.hpp"
#include "client/plugin_session.hpp"
#include "client/actor_locks.hpp"
#include "client/mouth_busy.hpp"
#include "client/connection_notice.hpp"
#include "client/plugin_session_host.hpp"
#include "features/plugins/PluginSync.h"
#include "fallout/press_gesture.hpp"
#include "presentation/commonlib_face_animation.hpp"
#include "fallout/commonlib_speech_facing.hpp"
#include "ui/settings_store.hpp"

#include <F4SE/F4SE.h>
#include <spdlog/spdlog.h>

#include <memory>
#include <optional>
#include <algorithm>
#include <array>
#include <atomic>
#include <chrono>
#include <filesystem>
#include <string>

namespace {

using synth::adapters::LifecycleAction;
using synth::adapters::commonlib::VrApproval;
using synth::adapters::commonlib::VrInventory;
using synth::adapters::VrAction;
using synth::adapters::VrInput;
using TalkState = synth::adapters::VrTalkState;
using synth::adapters::VrHaptics;
using synth::adapters::VrWrist;

synth::adapters::VrResurrections returns;
synth::adapters::commonlib::VrExchange exchange_receipt;
synth::core::ReadingRecents vr_readings;
synth::adapters::AdapterLifecycle lifecycle;
synth::adapters::DeferredLifecycleActions deferred_lifecycle;
std::unique_ptr<synth::adapters::VrFalloutRuntime> runtime;
std::unique_ptr<synth::runtime::GameThreadDispatcher> dispatcher;
std::unique_ptr<synth::client::PluginSession> session;
std::unique_ptr<synth::client::PluginSessionHost> session_host;
// Server up/down notices; independent of the session so an outage is reported while no session exists.
synth::client::ConnectionWatch connection_watch{[](const synth::config::ServerConfig& server) {
    return std::make_unique<synth::client::WinHttpTransport>(server.base_url, server.connect_timeout_ms);
}};
std::optional<synth::config::ServerConfig> watched_server;
synth::adapters::VrWorldEvents world_events;
// [VRContext] DetailEvents: lock, terminal hack, crafting, settlement building, perks, illness, addiction and pickups.
synth::adapters::VrDetailEvents detail_events;
// [VRContext] LocationCatalog: location catalog export plus discovery/cleared 3s baseline diffing.
synth::adapters::VrLocationCatalog location_catalog;
// [VRContext] ReadingText: books, magazines, terminals and holotapes read from verified VR forms/menus.
synth::adapters::VrBookReads book_reads;
// Talking Objects / Item NPCs (npc.object.v1): rename, drop-tracking, object-change cancel and name restoration.
synth::adapters::VrObjectNpcHooks object_npc_hooks;
std::uint64_t pending_session_request{};
// Set by F4SEVR's kPostSaveGame; the pump sends the one best-effort session.save_created signal.
std::atomic_bool save_created_pending{};
bool runtime_disabled{};
std::array<bool, 256> hotkey_down{};
bool voice_capture_down{};
bool player_was_in_combat{};
bool control_status_confirmed{};
std::uint64_t control_failure_revision{};
std::uint64_t control_audience_revision{};
auto next_context_publish = synth::core::SnapshotClock::time_point{};
auto next_profile_refresh = synth::core::SnapshotClock::time_point{};
auto profile_timer_paused_at = synth::core::SnapshotClock::time_point{};
auto runtime_ready_after = synth::core::SnapshotClock::time_point::max();
synth::config::FileRevision settings_revision{};
bool settings_revision_initialized{};
synth::config::FileRevision mcm_revision{};  // Data/MCM/Settings/SYNTH.ini, written by the MCM VR pages.
// The VR status rows: versions from F4SEVR at load, the last configuration or server settings failure.
std::string vr_runtime_versions;
std::string last_vr_error;
synth::input::PressGesture pip_vision_gesture;
synth::adapters::VrDashboard dashboard;
VrInput vr_input;
bool open_mic_headset_off{};
// The wrist panel's listener for the current recording, and the last frame's exchange prompt state.
std::string wrist_listener;
bool exchange_prompting{};
synth::adapters::VrGestures vr_gestures;
synth::presentation::CommonlibFaceAnimation face_animation;
synth::presentation::SpeechFacingOnce speech_facing;

void pump_runtime() noexcept;
void apply_lifecycle(LifecycleAction action);

// CommonLibF4VR exposes one-shot tasks, so each completed pump schedules the next frame.
void queue_runtime_pump() {
    if (const auto* tasks = F4SE::GetTaskInterface(); tasks != nullptr) {
        tasks->AddTask(pump_runtime);
    }
}

[[nodiscard]] synth::adapters::Version version_of(const REL::Version& version) noexcept {
    return {version.major(), version.minor(), version.patch(), version.build()};
}

[[nodiscard]] bool environment_supported(const F4SE::QueryInterface* query) noexcept {
    return query != nullptr && !query->IsEditor() &&
           synth::adapters::supports_exact_environment(
               synth::adapters::vr_descriptor,
               synth::core::RuntimeVariant::vr,
               version_of(query->RuntimeVersion()),
               version_of(query->F4SEVersion()));
}

[[nodiscard]] synth::adapters::detail::CapturedRuntimeValues capture_values(
    synth::core::SnapshotClock::time_point now,
    synth::runtime::RuntimeCapturePurpose purpose) {
    return synth::adapters::commonlib::capture_vr(now, purpose);
}

void present_notification(std::string_view message) {
    const std::string owned{message};
    RE::SendHUDMessage::ShowHUDMessage(owned.c_str(), nullptr, false, false);
}

// Publishes the take's listener for other VR displays and names it in the HUD ([VRInput] ShowTarget).
void announce_listener(const std::string& name, synth::adapters::VrHand hand, bool show) {
    VrInput::publish(TalkState::recording, hand, name);
    if (show && !name.empty()) present_notification("SYNTH: " + name);
}

[[nodiscard]] synth::runtime::RuntimeActionResult execute_runtime_action(
    const synth::runtime::RuntimeActionRequest& request) {
    return synth::adapters::commonlib::execute_action(request);
}

// SYNTH persists DirectInput scan codes. DIK marks extended keys with bit 0x80
// while Windows spells the same keys with an 0xE0 scan-code prefix, so restore
// that prefix before asking the keyboard layout for a virtual key.
[[nodiscard]] UINT dik_to_virtual_key(std::uint32_t scan_code) {
    if (scan_code == 0 || scan_code > 0xFF) return 0;
    const UINT windows_scan_code =
        (scan_code & 0x80U) != 0 ? 0xE000U | (scan_code & 0x7FU) : scan_code;
    return MapVirtualKeyW(windows_scan_code, MAPVK_VSC_TO_VK_EX);
}

[[nodiscard]] bool hotkey_pressed(std::uint32_t scan_code) {
    if (scan_code == 0 || scan_code >= hotkey_down.size()) return false;
    const auto virtual_key = dik_to_virtual_key(scan_code);
    if (virtual_key == 0) return false;
    const auto down = (GetAsyncKeyState(static_cast<int>(virtual_key)) & 0x8000) != 0;
    const auto pressed = down && !hotkey_down[scan_code];
    hotkey_down[scan_code] = down;
    return pressed;
}

[[nodiscard]] bool hotkey_held(std::uint32_t scan_code) {
    if (scan_code == 0 || scan_code >= hotkey_down.size()) return false;
    const auto virtual_key = dik_to_virtual_key(scan_code);
    return virtual_key != 0 && (GetAsyncKeyState(static_cast<int>(virtual_key)) & 0x8000) != 0;
}

// Polled before any gate, so a press made while a menu, combat or unconfirmed settings block dialogue
// is consumed there and never becomes a request once the block lifts.
[[nodiscard]] bool write_diary_requested(std::uint32_t scan_code, bool menu_mode, bool dialogue_blocked) {
    return hotkey_pressed(scan_code) && !menu_mode && !dialogue_blocked;
}

// Edges are not polled while no session runs, so an adopted session (including one created by a
// rebind) samples the current key state first: a key held across that gap needs a fresh press.
void prime_write_diary_edge() {
    (void)hotkey_pressed(session->configuration().hotkeys.write_diary);
}

// No retained target: the shared request resolves the right-controller ray, then HMD gaze, and never
// falls back to the nearest NPC. Returns false when the session or generation changed during capture.
[[nodiscard]] bool request_pointed_diary(synth::core::SnapshotClock::time_point now) {
    const auto* owner = session.get();
    const auto generation = runtime->generation();
    auto snapshot = runtime->capture_snapshot(now, synth::runtime::RuntimeCapturePurpose::dialogue);
    if (session.get() != owner || runtime->generation() != generation) return false;
    if (!snapshot) {
        present_notification("SYNTHVR diary: the scene could not be captured");
    } else if (session->request_npc_diary(std::move(snapshot))) {
        present_notification("SYNTHVR diary requested for the pointed NPC");
    }
    return true;
}

// "false", not "0": the configuration parser only accepts the boolean spelling
// it emits, so re-arming with a numeric literal would break the next reload.
void rearm_initialize_control() {
    if (!synth::ui::write_setting("Tools", "InitializeSYNTH", "false")) {
        present_notification("SYNTHVR could not reset the initialization control");
        return;
    }
    settings_revision = synth::config::inspect_file_revision(synth::ui::settings_override_path());
    settings_revision_initialized = true;
}

// Same re-arm as the initialization control, for the settings-page microphone calibration button.
void rearm_calibrate_control() {
    if (!synth::ui::write_setting("OpenMic", "Calibrate", "false")) {
        present_notification("SYNTHVR could not reset the microphone calibration control");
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
        spdlog::warn("SYNTHVR microphone calibration: could not save sensitivity {}", *sensitivity);
        present_notification("SYNTHVR could not save the calibrated microphone sensitivity");
    }
}

// Drain a bounded diagnostic batch without creating any in-game notifications.
void log_conversation_trace() noexcept {
    if (!session) return;
    try {
        for (unsigned i = 0; i < 8; ++i) {
            const auto record = session->take_conversation_trace();
            if (!record) break;
            spdlog::info("SYNTH conversation: ms={} gen={} context={} request={} line={} event={} dropped={}",
                record->milliseconds,record->generation,record->context_sequence,record->request_id,record->line_id,
                synth::diagnostics::stage_name(record->stage),session->dropped_conversation_traces());
        }
    } catch (...) {}
}

// Retire voice/network workers on the shared coordinator, never during a VR frame or save load.
void invalidate_sessions(bool discard_speech = false) noexcept {
    VrInventory::resetSession();
    synth::adapters::commonlib::FlatOrderAction::retire();
    synth::adapters::commonlib::PowerArmorOrder::clear();
    synth::adapters::commonlib::SettlementScan::clear();
    synth::adapters::commonlib::MerchantStockScan::clear();
    synth::adapters::commonlib::PowerArmorDetailScan::clear();
    synth::adapters::commonlib::PlayerStatsScan::clear();
    synth::adapters::commonlib::VrNpcAction::retire();
    synth::adapters::commonlib::FlatAttackAction::retire();
    synth::adapters::commonlib::VrCombatAwareness::enable(false);
    dashboard.reset();
    vr_input.reset();
    open_mic_headset_off = false;
    VrInput::publish(TalkState::idle);
    vr_gestures.reset();
    exchange_receipt.reset();
    returns.reset();
    world_events.reset();
    detail_events.reset();
    object_npc_hooks.reset();
    location_catalog.reset();
    book_reads.reset();
    synth::adapters::commonlib::reset_vr_capture_cache();
    synth::adapters::vrJournal.enable(false);
    synth::adapters::vrObservations.enable(false, false);
    vr_readings.clear();
    VrHaptics::clear();
    VrWrist::cancel();
    wrist_listener.clear();
    exchange_prompting = false;
    synth::integration::external_requests.set_available(false);
    pending_session_request = 0;
    runtime_disabled = false;
    control_status_confirmed = false;
    control_failure_revision = 0;
    control_audience_revision = 0;
    if (session_host) session_host->invalidate();
    if (dispatcher) dispatcher->discard_pending();
    if (session) {
        if (runtime && !session->stop_local_speech(*runtime, discard_speech))
            spdlog::warn("SYNTHVR speech: local ownership cleanup failed during retirement");
        session->request_stop();
        log_conversation_trace();
        session_host->retire(std::move(session));
    }
    synth::PluginSync::get().clear_cache();
}

// `lifetime` is read immediately before the bootstrap capture: a snapshot from an earlier lifetime of the
// same restored UUID cannot bind a writer.
void initialize_session(const std::shared_ptr<const synth::core::RuntimeSnapshot>& snapshot, std::uint64_t lifetime) {
    if (!snapshot || !session_host || pending_session_request || runtime_disabled) return;
    const bool observer = synth::adapters::vrObserverBound.load() &&
        std::ranges::any_of(snapshot->loaded_plugins(), [](const auto& plugin) {
            return !plugin.light && plugin.name == "SYNTHVRObservations.esp";
        });
    // Before the session lists its capabilities: resolve FRIK, Bring NPC travel readiness, book text and detail events.
    try {
        synth::adapters::vrFrik.configure(synth::client::PluginSession::load_configuration().vr_frik.enabled);
    } catch (const std::exception&) {}
    synth::core::vr_native_context::frik_present.store(synth::adapters::vrFrik.present(), std::memory_order_release);
    synth::core::vr_native_context::bring_npc.store(synth::adapters::commonlib::VrNpcAction::travel_ready(),
                                                    std::memory_order_release);
    (void)book_reads.install();
    (void)detail_events.install();
    (void)object_npc_hooks.install();
    pending_session_request = session_host->request_initialize(snapshot, *dispatcher, lifetime,
        observer, observer && synth::adapters::vrJournalBound.load(), true, false, observer,
        runtime && runtime->location_catalog_available(), world_events.install(), false,
        runtime && runtime->orders_ready(),
        synth::adapters::commonlib::vr_equipment_ready, exchange_receipt.ready() && VrInventory::ready(),
        synth::adapters::commonlib::FlatOrderAction::wait_ready(),
        synth::adapters::commonlib::VrNpcAction::ready(),
        synth::adapters::commonlib::VrCombatAwareness::mapped());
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
        present_notification("SYNTHVR configuration: " + result->error);
        last_vr_error = "configuration: " + result->error;
        runtime_ready_after = now + std::chrono::seconds{2};
    }
    session = std::move(result->session);
    if (!session) return;
    session->set_actor_enricher([](const auto& snapshot, std::uint32_t form_id) {
        // Granted context.settlements.v1: the owned settlements and their ratings, rescanned at most every 20 seconds.
        if (session && session->settlements_ready())
            synth::adapters::commonlib::SettlementScan::refresh(synth::core::SnapshotClock::now());
        auto enriched = runtime ? runtime->enrich_actor_snapshot(snapshot, form_id) : synth::client::PluginSession::Snapshot{};
        // Granted context.merchant_stock.v1: live vendor-chest caps and stock for the targeted/nearby merchant.
        if (enriched && session && session->merchant_stock_ready())
            synth::adapters::commonlib::MerchantStockScan::refresh(form_id, *enriched, synth::core::SnapshotClock::now());
        // Granted context.power_armor_detail.v1: detailed player Power Armor telemetry while wearing Power Armor.
        if (enriched && session && session->power_armor_detail_ready())
            synth::adapters::commonlib::PowerArmorDetailScan::refresh(*enriched, synth::core::SnapshotClock::now());
        return enriched;
    });
    // A new session forgets the previous playthrough's settlements, merchant stock, Power Armor detail, and stats.
    synth::adapters::commonlib::SettlementScan::clear();
    synth::adapters::commonlib::MerchantStockScan::clear();
    synth::adapters::commonlib::PowerArmorDetailScan::clear();
    synth::adapters::commonlib::PlayerStatsScan::clear();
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
    session->set_object_npc_created_hook(
        [](std::uint32_t ref_form_id, const std::string& name, std::string* previous_name_out) {
            (void)synth::adapters::VrObjectNpcHooks::apply_creation_name_and_glow(
                ref_form_id, name, previous_name_out);
        });
    session->set_performer_role_probe([](std::uint32_t form_id) {
        return runtime ? runtime->probe_performer_role(form_id) : std::nullopt;
    });
    next_profile_refresh = now + std::chrono::minutes{session->configuration().behavior.dynamic_profile_minutes};
    next_context_publish = now + std::chrono::seconds{2};
    profile_timer_paused_at = {};
    if (session->configuration().tools.initialize_requested) {
        rearm_initialize_control();
        present_notification("SYNTHVR initialization requested");
    }
    if (session->configuration().audio.calibrate_requested) {
        rearm_calibrate_control();
        session->request_microphone_calibration(now);
    }
    if (session->configuration().behavior.companion_combat_comments)
        spdlog::info("SYNTHVR companion combat comments opted in; they run once the server grants VR player events");
    (void)session->request_control();
    prime_write_diary_edge();
}

// A new session starts from the STANDARD/slot-1 default, not the server's persisted selection. Only a
// completed status reply confirms it: a failed or busy request also advances the revision but leaves
// that default in place, so dialogue stays closed until the SYNTH Control hotkey retries.
void track_control_status() {
    const auto controls = session->control_state();
    if (controls.revision == 0) {
        (void)session->request_control();
    } else if (!controls.pending && !control_status_confirmed) {
        if (controls.status == "Server settings confirmed") {
            control_status_confirmed = true;
        } else if (controls.revision != control_failure_revision) {
            control_failure_revision = controls.revision;
            last_vr_error = "server settings: " + controls.status;
            present_notification("SYNTHVR server settings: " + controls.status +
                                 "; press SYNTH Control to retry");
        }
    }
    // VR can select the audience in the headset or dashboard; each completed SYNTH Control refresh after confirmation reports
    // what the server acknowledged for future speech, without changing the exact status text the gate reads.
    if (!controls.pending && control_status_confirmed && controls.revision != control_audience_revision) {
        control_audience_revision = controls.revision;
        const std::string audience = controls.everyone
            ? "Everyone (eligible NPCs within Standard/Shout hearing range)" : "Normal";
        present_notification(controls.status == "Server settings confirmed" ? "SYNTHVR: " + controls.selection.mode +
            " / slot " + std::to_string(controls.selection.model_slot) + " / " + audience
            : "SYNTHVR server settings: " + controls.status + "; audience: " + audience);
    }
}

// Recreates only SYNTHVR's in-memory session when the authoritative settings
// override changes. Fallout 4 VR has no F4SE Menu Framework, so a hand-edited
// SYNTH_custom.ini, the MCM VR pages or external tooling is the VR editing surface.
void reload_settings_if_changed(synth::core::SnapshotClock::time_point now) {
    if (!session_host) return;
    const auto observed = session_host->take_settings_revision();
    if (!observed) return;
    const auto revision = *observed;
    const auto mcm = session_host->take_mcm_revision().value_or(mcm_revision);
    if (!settings_revision_initialized) {
        settings_revision = revision;
        mcm_revision = mcm;
        settings_revision_initialized = true;
        return;
    }
    if (revision == settings_revision && mcm == mcm_revision) return;
    settings_revision = revision;
    mcm_revision = mcm;
    // The notice follows the edited INI even while no session can start (the server may be what is down).
    try { watched_server = synth::client::PluginSession::load_configuration().server; } catch (const std::exception&) {}
    invalidate_sessions();
    (void)runtime->invalidate();
    if (runtime) face_animation.reset(*runtime);
    voice_capture_down = false;
    pip_vision_gesture.reset();
    const auto lifetime = synth::adapters::commonlib::save_context_store.lifetime();
    if (!synth::adapters::commonlib::FlatOrderAction::awaiting_reset(now))
        initialize_session(runtime->capture_snapshot(
            now, synth::runtime::RuntimeCapturePurpose::bootstrap), lifetime);
    present_notification("SYNTHVR settings reloaded");
}

// A reading and a rest outcome each own a fresh scene. Capture may retire this session.
bool pump_vr_observations(synth::core::SnapshotClock::time_point now, bool menu) {
    auto& queue = synth::adapters::vrObservations;
    // Rest edges feed the VR world event and, separately, automatic sleep and wait diaries.
    const bool diaries = session->automatic_diary_ready();
    queue.enable(session->reading_events_ready(), session->vr_rest_ready() || diaries);
    auto& journal = synth::adapters::vrJournal;
    journal.enable(!menu && !session->runtime_paused() && session->quest_events_ready());
    // Book text is read while BookMenu is open, so it is sampled on every pump, menus included, like flat readings.
    if (auto book = book_reads.poll(now); book && session->vr_reading_text_ready() && session->reading_event_capture_ready() &&
        vr_readings.fresh(book->kind, book->form_id, book->title, now)) {
        const auto* owner = session.get();
        const auto generation = runtime->generation();
        auto scene = runtime->capture_snapshot(now, synth::runtime::RuntimeCapturePurpose::actor_events);
        if (session.get() != owner || runtime->generation() != generation) return false;
        if (scene && scene->generation() == generation &&
            scene->player().playthrough_id() == synth::adapters::commonlib::playthrough_id()) {
            book->serial = session->next_reading_serial();
            const auto kind = book->kind;
            const auto form = book->form_id;
            const auto title = book->title;
            const bool accepted = session->observe_reading(scene, std::move(*book));
            // Only an accepted reading suppresses a re-read; a dropped one stays readable.
            if (accepted) vr_readings.remember(kind, form, title, now);
            spdlog::info("SYNTHVR reading: {} observation admitted {}", synth::core::reading_kind_name(kind), accepted);
        }
    }
    if (menu || session->runtime_paused()) return true;
    if (session->quest_event_capture_ready()) {
        if (auto event = journal.take(now)) {
            const auto* owner = session.get();
            const auto generation = runtime->generation();
            auto scene = runtime->capture_snapshot(now, synth::runtime::RuntimeCapturePurpose::actor_events);
            if (session.get() != owner || runtime->generation() != generation) return false;
            if (scene && scene->generation() == generation &&
                scene->player().playthrough_id() == synth::adapters::commonlib::playthrough_id())
                (void)session->observe_quest_events(scene, std::span{&*event, 1});
        }
    }
    session->pump_quest_events();
    const auto sample = queue.take(session->reading_event_capture_ready(), session->world_event_capture_ready() || diaries, now);
    if (sample) {
        const auto* owner = session.get();
        const auto generation = runtime->generation();
        auto scene = runtime->capture_snapshot(now, synth::runtime::RuntimeCapturePurpose::actor_events);
        if (session.get() != owner || runtime->generation() != generation) return false;
        if (!scene || scene->generation() != generation ||
            scene->player().playthrough_id() != synth::adapters::commonlib::playthrough_id()) return true;
        if (sample->book) {
            auto event = synth::adapters::vrMagazine(*sample);
            if (event && vr_readings.fresh(event->kind, event->form_id, event->title, now)) {
                event->serial = session->next_reading_serial();
                if (session->observe_reading(scene, *event))
                    vr_readings.remember(event->kind, event->form_id, event->title, now);
            }
        } else {
            for (const auto& outcome : synth::core::vr_rest_outcomes) {
                if (sample->signal != outcome.signal) continue;
                synth::core::WorldEvent event;
                event.serial = session->next_world_event_serial();
                event.kind = synth::core::WorldEventKind::mod_event;
                event.source = "synthvr";
                event.name = outcome.name;
                event.text = outcome.text;
                event.observed_at = sample->at;
                if (session->vr_rest_ready()) (void)session->observe_world_events(scene, {event});
                // A finished or interrupted rest queues one diary, as a flat rest start does.
                if (diaries) {
                    synth::core::RestEventBatch rested;
                    rested.events[0] = outcome.signal == 2 || outcome.signal == -1
                        ? synth::core::RestStart::sleep : synth::core::RestStart::wait;
                    rested.size = 1;
                    const auto queued = session->queue_automatic_diaries(scene, rested);
                    spdlog::info("SYNTHVR rest observation: {} automatic diaries queued", queued);
                }
                break;
            }
        }
    }
    session->pump_reading_events();
    session->pump_world_events();
    return true;
}

// The NPC a recording or typed line goes to, by name from the captured scene.
[[nodiscard]] std::string scene_actor_name(const synth::client::PluginSession::Snapshot& snapshot, std::uint32_t form_id) {
    if (!snapshot || !form_id) return {};
    const auto& actors = snapshot->actors();
    const auto actor = std::ranges::find_if(actors, [form_id](const auto& entry) { return entry.form_id() == form_id; });
    return actor == actors.end() ? std::string{} : actor->name();
}

// The wrist panel's one talk-state source. A VR input accessor can replace these session reads.
[[nodiscard]] VrWrist::Talk wrist_talk() {
    VrWrist::Talk talk;
    if (!session) return talk;
    const auto status = session->chat_status();
    const auto& configuration = session->configuration();
    talk.online = status.connected;
    talk.recording = session->player_voice_recording();
    talk.open_mic = session->open_mic_enabled();
    talk.muted = configuration.audio.open_mic_muted;
    talk.paused = session->runtime_paused() || !control_status_confirmed;
    talk.peak = session->microphone_peak();
    talk.replies = status.pending;
    talk.speaker = status.speaker;
    talk.listener = wrist_listener;
    return talk;
}

// Pulses and the wrist panel run every frame, including frames the pump leaves early.
void pump_vr_feedback() noexcept {
    try {
        if (!session) {
            VrHaptics::clear();
            VrWrist::cancel();
            VrWrist::hide();
            return;
        }
        // Losing the server drops pending pulses and the reply wait; the panel then shows Disconnected.
        static bool connected{};
        if (std::exchange(connected, session->connection_ready()) && !connected) {
            VrHaptics::clear();
            VrWrist::cancel();
        }
        const auto& configuration = session->configuration();
        VrHaptics::poll(configuration.vr_haptics);
        const bool hidden = configuration.vr_wrist.mode == synth::config::VrWristConfig::Mode::off ||
            lifecycle.state() != synth::adapters::LifecycleState::ready || session->halting() ||
            !synth::adapters::commonlib::world_ready_for_capture() || synth::adapters::commonlib::menu_mode_active();
        VrWrist::poll(configuration.vr_wrist, configuration.vr_haptics.left_handed, hidden, wrist_talk);
    } catch (...) {
        VrWrist::hide();
    }
}

// Game thread: resolve player-dropped items against registered Object NPCs and update their moved 0xFF reference.
void process_object_npc_drops(const std::vector<synth::adapters::VrObjectNpcHooks::DroppedItem>& dropped,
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
            if (auto resolved = synth::adapters::VrObjectNpcHooks::resolve_dropped_item(
                    drop.reference_form_id, drop.base_form_id, expected_name)) {
                candidates.push_back(std::move(*resolved));
            }
        }
        if (!candidates.empty() &&
            session->on_object_npc_dropped(drop.base_form_id, scene->loaded_plugins(), candidates, scene.get())) {
            spdlog::info("SYNTHVR object_npc_moved base={:08X} from_event={}", drop.base_form_id, drop.reference_form_id != 0);
        }
    }
}

void pump_runtime_impl() {
    queue_runtime_pump();
    if (runtime == nullptr || dispatcher == nullptr) {
        return;
    }
    apply_lifecycle(deferred_lifecycle.take());
    if (!session || lifecycle.state() != synth::adapters::LifecycleState::ready) runtime->restore_music_safely();
    if (lifecycle.state() != synth::adapters::LifecycleState::ready) {
        world_events.reset();
        detail_events.reset();
        object_npc_hooks.reset();
        location_catalog.reset();
        synth::adapters::vrJournal.enable(false);
        synth::adapters::vrObservations.enable(false, false);
        synth::integration::external_requests.set_available(false);
        return;
    }
    const auto now = synth::core::SnapshotClock::now();
    if (now < runtime_ready_after || !synth::adapters::commonlib::world_ready_for_capture()) {
        exchange_receipt.reset();
        returns.reset();
        if (session) session->observe_player_events(std::nullopt);
        world_events.arm(false, false);
        detail_events.reset();
        object_npc_hooks.reset();
        location_catalog.reset();
        synth::adapters::vrJournal.enable(false);
        synth::adapters::vrObservations.enable(false, false);
        runtime->restore_music_safely();
        synth::integration::external_requests.set_available(false);
        return;
    }
    (void)dispatcher->drain();
    const auto menu_mode = synth::adapters::commonlib::menu_mode_active();
    const auto player_in_combat = synth::adapters::commonlib::player_in_combat();
    if (!session && menu_mode) {
        runtime_ready_after = now + std::chrono::seconds{2};
        return;
    }
    synth::adapters::commonlib::FlatOrderAction::tick(now);
    reload_settings_if_changed(now);
    adopt_session_result(now);
    if (session) watched_server = session->configuration().server;
    if (watched_server) connection_watch.pump(*watched_server, now, present_notification);
    if (session && session->initialization_failed()) {
        session->drain_notifications(present_notification);
        invalidate_sessions();
        (void)runtime->invalidate();
        runtime_ready_after = now + std::chrono::seconds{5};
        return;
    }
    if (session) {
        const auto& configuration = session->configuration();
        const auto runtime_paused = configuration.behavior.pause_dialogue_in_menus && menu_mode;
        session->set_runtime_paused(runtime_paused);
        synth::adapters::vrFrik.configure(configuration.vr_frik.enabled);
        synth::core::vr_native_context::frik_present.store(synth::adapters::vrFrik.present(), std::memory_order_release);
        synth::adapters::commonlib::VrCombatAwareness::enable(configuration.vr_context.combat_awareness);
        session->observe_game_frame(menu_mode);
        track_control_status();
        if (runtime_paused && profile_timer_paused_at.time_since_epoch().count() == 0) {
            profile_timer_paused_at = now;
        } else if (!runtime_paused && profile_timer_paused_at.time_since_epoch().count() != 0) {
            next_profile_refresh += now - profile_timer_paused_at;
            profile_timer_paused_at = {};
        }
        if (player_in_combat && !player_was_in_combat &&
            session->cancels_dialogue_on_combat()) {
            session->interrupt_dialogue_for_combat();
            voice_capture_down = false;
        }
        player_was_in_combat = player_in_combat;
        session->observe_player_combat(player_in_combat);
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
            session->submit_filler_capture(admission, live);
        }
        session->pump(runtime->generation().value(), *runtime);
        if (menu_mode || session->runtime_paused() || !session->actor_resurrections_ready()) returns.reset();
        else session->pump_actor_events();
        const bool observe = !menu_mode && !session->runtime_paused() && session->activation_events_ready();
        if (world_events.arm(observe && session->world_event_capture_ready(), configuration.behavior.detail_events)) {
            const auto* owner = session.get();
            const auto generation = runtime->generation();
            auto events = world_events.take(now);
            if (session.get() != owner || runtime->generation() != generation) return;
            if (!events.empty()) {
                auto scene = runtime->capture_snapshot(now, synth::runtime::RuntimeCapturePurpose::actor_events);
                if (session.get() != owner || runtime->generation() != generation) return;
                if (scene && scene->generation() == generation && scene->player().form_id() == 0x14 &&
                    scene->player().playthrough_id() == synth::adapters::commonlib::playthrough_id() &&
                    session->activation_events_ready() && !session->runtime_paused()) {
                    const auto& player = scene->player();
                    for (auto& event : events) {
                        event.serial = session->next_world_event_serial();
                        if (event.kind == synth::core::WorldEventKind::furniture_used)
                            event.actor = synth::core::WorldForm{player.form_id(), player.origin_plugin(),
                                synth::core::bound_reading_title(player.name())};
                    }
                    if (session->observe_world_events(scene, events)) world_events.admitted(events);
                }
            }
        }
        // [VRContext] DetailEvents (context.world_events.vr_detail.v1): poll even across crafting/workshop/level-up
        // menus so open->close transitions are observed; flush and publish only once granted and opted in.
        if (session->vr_detail_events_ready() && configuration.vr_context.detail_events) {
            std::vector<synth::core::WorldEvent> detail_batch;
            detail_events.poll(now, detail_batch,
                std::max(configuration.behavior.pickup_min_value, session->pickup_min_caps()));
            if (!detail_batch.empty() && session->world_event_capture_ready()) {
                const auto* owner = session.get();
                const auto generation = runtime->generation();
                auto scene = runtime->capture_snapshot(now, synth::runtime::RuntimeCapturePurpose::actor_events);
                if (session.get() != owner || runtime->generation() != generation) return;
                if (scene && scene->generation() == generation && scene->player().form_id() == 0x14 &&
                    scene->player().playthrough_id() == synth::adapters::commonlib::playthrough_id() &&
                    session->vr_detail_events_ready()) {
                    for (auto& event : detail_batch) event.serial = session->next_world_event_serial();
                    (void)session->observe_world_events(scene, std::move(detail_batch));
                }
            }
        } else {
            detail_events.reset();
        }
        // [VRContext] LocationCatalog: export BGSLocation catalog and diff location_discovered / location_cleared.
        if (configuration.vr_context.location_catalog && runtime->location_catalog_available()) {
            try {
                if (auto playthrough = synth::adapters::commonlib::playthrough_id(); !playthrough.empty())
                    session->pump_location_catalog(*runtime, playthrough);
            } catch (...) {}
            const bool discovery_ok = session->discovery_events_ready();
            const bool cleared_ok = discovery_ok || session->vr_detail_events_ready();
            if (discovery_ok || cleared_ok) {
                std::vector<synth::core::WorldEvent> loc_batch;
                location_catalog.poll_events(now, loc_batch, discovery_ok, cleared_ok);
                if (!loc_batch.empty() && session->world_event_capture_ready()) {
                    const auto* owner = session.get();
                    const auto generation = runtime->generation();
                    auto scene = runtime->capture_snapshot(now, synth::runtime::RuntimeCapturePurpose::actor_events);
                    if (session.get() != owner || runtime->generation() != generation) return;
                    if (scene && scene->generation() == generation && scene->player().form_id() == 0x14 &&
                        scene->player().playthrough_id() == synth::adapters::commonlib::playthrough_id()) {
                        for (auto& event : loc_batch) event.serial = session->next_world_event_serial();
                        (void)session->observe_world_events(scene, std::move(loc_batch));
                    }
                }
            } else {
                location_catalog.reset();
            }
        } else {
            location_catalog.reset();
        }
        // identity.runtime_actors and npc.object.v1: name asked-for 0xFF actors, process container/drop events, and pump Object NPC sync.
        synth::adapters::commonlib::pump_runtime_actors();
        {
            const auto object_events = object_npc_hooks.take_events();
            for (const auto& change : object_events.container_changes)
                (void)session->on_object_npc_changed(change.reference_form_id, change.base_form_id);
            if (!object_events.dropped_items.empty()) process_object_npc_drops(object_events.dropped_items, now);
        }
        try {
            if (auto playthrough = synth::adapters::commonlib::playthrough_id(); !playthrough.empty()) {
                session->pump_object_npcs(playthrough);
                session->pump_runtime_actors(std::move(playthrough));
            }
            session->pump_plugin_sync([](const synth::PluginSync::SettingsChangedNotification& note) {
                synth::adapters::commonlib::dispatch_plugin_settings_changed(note);
            });
        } catch (...) {}
        log_conversation_trace();
        if (const auto target=session->rechat_capture_target()) {
            const auto* owner=session.get();
            const auto generation=runtime->generation();
            auto snapshot=runtime->capture_actor_snapshot(now,target->form_id);
            if (session.get()!=owner || runtime->generation()!=generation) return;
            session->submit_rechat_capture(std::move(snapshot),*target);
        }
        if (const auto probe=session->autochat_departure_probe(now)) {
            const auto* owner=session.get();
            const auto generation=runtime->generation();
            const auto observed=runtime->observe_conversation_actor(now,probe->actor);
            if (session.get()!=owner || runtime->generation()!=generation) return;
            session->submit_autochat_departure(*probe,observed);
        }
        const auto playback_frame = session->playback_frame();
        // [VRGestures]: an NPC line spoken to the player opens that NPC's head reply window.
        if (playback_frame && playback_frame->facing && playback_frame->facing->listener.form_id == 0x14 &&
            playback_frame->facing->speaker.form_id != 0x14)
            vr_gestures.heard(playback_frame->facing->speaker.form_id, now);
        // The shared frame keeps FIFO, pause and scene admission; each validated caption is posted once.
        const auto caption = session->subtitle_frame(runtime->generation().value(), playback_frame,
                                                     runtime_paused || menu_mode, now);
        synth::adapters::VrDrunkStumble::pump(caption, runtime->generation().value(),
            configuration.vr_context.drunk_stumble && synth::adapters::VrDrunkStumble::mapped(),
            menu_mode || runtime_paused, playback_frame.has_value());
        if (configuration.behavior.show_subtitles) {
            (void)synth::presentation::present_caption_once(caption, runtime->generation().value(),
                                                            [&configuration](const auto& line) {
                present_notification(synth::adapters::vr_subtitle(configuration.vr_subtitles, line));
            });
        }
        if (const auto result = speech_facing.pump(playback_frame ? playback_frame->facing : nullptr, *runtime)) {
            const auto& facing = *playback_frame->facing;
            spdlog::info("SYNTHVR facing: request={} utterance={} speaker={:08X} listener={:08X}: {}",
                facing.request_id, facing.utterance_id, facing.speaker.form_id, facing.listener.form_id, result->detail);
        }
        face_animation.pump(playback_frame,
                            configuration.audio.lip_animation_resolution,
                            configuration.audio.lip_animation_intensity,
                            now, *runtime, {}, configuration.audio.expression_hold_seconds, caption);
        session->drain_notifications(present_notification);
        if (session->halt_complete()) {
            invalidate_sessions();
            if (runtime) face_animation.reset(*runtime);
            voice_capture_down = false;
            pip_vision_gesture.reset();
            return;
        }
        if (session->halting()) {
            exchange_receipt.reset();
            world_events.reset();
            detail_events.reset();
            object_npc_hooks.reset();
            location_catalog.reset();
            synth::adapters::vrJournal.enable(false);
            synth::adapters::vrObservations.enable(false, false);
            synth::integration::external_requests.set_available(false);
            return;
        }
    }
    try {
        if (!session) {
            if (pending_session_request || runtime_disabled ||
                synth::adapters::commonlib::FlatOrderAction::awaiting_reset(now)) return;
            spdlog::info("SYNTHVR runtime: beginning first stable world capture");
            const auto lifetime = synth::adapters::commonlib::save_context_store.lifetime();
            auto snapshot = runtime->capture_snapshot(
                now, synth::runtime::RuntimeCapturePurpose::bootstrap);
            spdlog::info("SYNTHVR runtime: first stable world capture complete");
            initialize_session(snapshot, lifetime);
            spdlog::info("SYNTHVR runtime: session initialization complete");
            player_was_in_combat = player_in_combat;
            next_context_publish = now + std::chrono::seconds{2};
            return;
        }
        const auto capture_batch = runtime->capture_batch();
        if (auto* ui = RE::UI::GetSingleton(); ui && ui->GetMenuOpen(RE::BSFixedString{"DialogueMenu"})) {
            (void)session->clear_return_greetings_for_dialogue();
        }
        if (!pump_vr_observations(now, menu_mode)) return;
        // Player level and combat scalars (context.vr_player_events.v1), the same runtime-neutral sample as flat.
        if (!menu_mode && session->player_event_sample_due(now)) {
            const auto* owner_session = session.get();
            const auto owner_generation = runtime->generation();
            const auto sample = synth::adapters::commonlib::player_event_sample(*runtime, now);
            if (session.get() == owner_session && runtime->generation() == owner_generation)
                session->observe_player_events(sample);
        }
        // A follower's own visible hostiles between turns, as on flat; only after the server's enemy awareness grant.
        if (!menu_mode && !session->runtime_paused()) {
            if (const auto observer = session->enemy_awareness_capture_target(now, player_in_combat)) {
                const auto* owner = session.get();
                const auto generation = runtime->generation();
                const auto captured = synth::adapters::commonlib::background_enemy_awareness(*observer);
                if (session.get() == owner && runtime->generation() == generation)
                    session->observe_enemy_awareness(*observer, captured, generation.value(), now);
            }
        }
        if (save_created_pending.exchange(false, std::memory_order_acq_rel)) {
            auto playthrough = synth::adapters::commonlib::playthrough_id();
            if (!playthrough.empty()) session->notify_save_created(std::move(playthrough));
        }
        // session.save_rollback ([VRContext] SaveRollback, listed only with the mapped message box): after loading an older
        // save, ask Keep or Delete about the later history once the player is out of combat, every menu and any VR approval.
        if (session->configuration().vr_context.save_rollback && synth::core::vr_native_context::message_box.load()) {
            try {
                if (auto playthrough = synth::adapters::commonlib::playthrough_id(); !playthrough.empty()) {
                    session->pump_save_rollback(std::move(playthrough), runtime->generation().value(),
                        !menu_mode && !player_in_combat && !VrApproval::pending(),
                        [](const synth::RollbackPrompt::Offer& offer) {
                            const auto shown = synth::adapters::commonlib::show_message_box(synth::RollbackPrompt::title(offer), synth::RollbackPrompt::message(offer),
                                synth::RollbackPrompt::buttons(offer), [offer](std::uint8_t button) { synth::RollbackPrompt::get().answered(offer, button); });
                            spdlog::info("SYNTHVR save rollback: {} events after the loaded save {}", offer.events,
                                shown ? "asked" : "not asked (no message box)");
                        });
                }
            } catch (...) {}
        }
        const auto& configuration = session->configuration();
        const auto regular_dialogue_blocked = session->runtime_paused() || !control_status_confirmed ||
            (player_in_combat && !configuration.behavior.enable_combat_dialogue);
        const auto diary_requested = write_diary_requested(
            configuration.hotkeys.write_diary, menu_mode, regular_dialogue_blocked);
        const auto* external_owner = session.get();
        const auto external_generation = runtime->generation();
        if (const auto external=synth::adapters::commonlib::pump_external_requests(
                *runtime,*session,!menu_mode && !regular_dialogue_blocked)) {
            spdlog::info("SYNTH external API: kind {}, actor {:08X}, admitted {}",external->kind,external->form_id,external->admitted);
        }
        if (session.get() != external_owner || runtime->generation() != external_generation) return;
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
        // Capture only speech boundaries, retaining the admitted actor even after looking away.
        const auto capture_voice_scene = [&](bool retain_actor) -> synth::client::PluginSession::Snapshot {
            const auto* owner = session.get();
            const auto generation = runtime->generation();
            const auto actor = retain_actor ? session->voice_target_form_id() : 0;
            auto snapshot = actor ? runtime->capture_actor_snapshot(now, actor)
                                  : runtime->capture_snapshot(now, synth::runtime::RuntimeCapturePurpose::dialogue);
            if (session.get() != owner || runtime->generation() != generation) return {};
            if (!snapshot) {
                session->cancel_voice_capture();
                voice_capture_down = false;
            }
            return snapshot;
        };
        // [VRInput] controller bindings work alongside the keyboard hotkeys; suppressed while FRIK's wrist Pip-Boy is open.
        const bool frik_pipboy_open = synth::adapters::vrFrik.wristPipboyOpen();
        const bool read_proximity = session->open_mic_enabled() &&
                                    configuration.vr_input.pause_open_mic_when_headset_off;
        const auto pad = vr_input.sample(configuration.vr_input, read_proximity, now, frik_pipboy_open);
        if (VrInput::talk_status().state == TalkState::recording &&
            session->capture_owner() == synth::client::PluginSession::CaptureOwner::none)
            VrInput::publish(TalkState::cancelled);
        // A stalled or interrupted controller hold never sends a partial take.
        if (pad.talk_lost && voice_capture_down && !hotkey_held(configuration.hotkeys.toggle_voice)) {
            session->cancel_voice_capture();
            voice_capture_down = false;
            VrInput::publish(TalkState::cancelled);
            VrHaptics::play(VrHaptics::Cue::cancel, configuration.vr_haptics);
        }
        const auto voice_held = configuration.input.push_to_talk_enabled &&
                                !regular_dialogue_blocked &&
                                (hotkey_held(configuration.hotkeys.toggle_voice) || pad.down(VrAction::push_to_talk));
        if (voice_held && !voice_capture_down) {
            auto snapshot = capture_voice_scene(false);
            if (!snapshot) return;
            if (session->begin_voice_capture(snapshot)) {
                wrist_listener = scene_actor_name(snapshot, session->voice_target_form_id());
                VrHaptics::play(VrHaptics::Cue::start, configuration.vr_haptics);
                announce_listener(wrist_listener, vr_input.talk_hand(), configuration.vr_input.show_target);
            }
        } else if (!voice_held && voice_capture_down) {
            auto snapshot = capture_voice_scene(true);
            if (!snapshot) return;
            const bool sent = session->end_voice_capture(std::move(snapshot));
            VrHaptics::play(sent ? VrHaptics::Cue::send : VrHaptics::Cue::error, configuration.vr_haptics);
            if (sent) VrWrist::sent(wrist_listener, true);
            VrInput::publish(sent ? TalkState::sent : TalkState::cancelled);
        }
        voice_capture_down = voice_held;
        // Taking the headset off discards open mic speech and pauses listening until the sensor reads it worn.
        const bool headset_off = read_proximity && pad.headset_removed;
        if (headset_off != open_mic_headset_off && !voice_capture_down) {
            open_mic_headset_off = headset_off;
            if (headset_off) session->cancel_voice_capture();
            VrInput::publish(headset_off ? TalkState::paused : TalkState::idle);
            present_notification(headset_off ? "SYNTHVR: headset off, open mic paused" : "SYNTHVR: open mic resumed");
        }
        if (!regular_dialogue_blocked && !voice_capture_down && !open_mic_headset_off &&
            session->open_mic_wanted()) {
            const auto event = session->pump_open_microphone(now);
            using MicrophoneEvent = synth::client::PluginSession::MicrophoneEvent;
            if (event != MicrophoneEvent::none) {
                auto snapshot = capture_voice_scene(event == MicrophoneEvent::speech_finished);
                if (!snapshot) return;
                if (event == MicrophoneEvent::speech_started) {
                    session->bind_voice_target(snapshot);
                    wrist_listener = scene_actor_name(snapshot, session->voice_target_form_id());
                    announce_listener(wrist_listener, synth::adapters::VrHand::none, configuration.vr_input.show_target);
                } else {
                    const bool sent = session->end_voice_capture(std::move(snapshot));
                    if (sent) VrWrist::sent(wrist_listener, true);
                    VrInput::publish(sent ? TalkState::sent : TalkState::cancelled);
                }
            }
        } else {
            session->set_open_mic_duck(false);
        }
        save_calibrated_sensitivity();
        if (hotkey_pressed(configuration.hotkeys.open_mic_mute)) {
            session->toggle_open_mic_mute();
            VrHaptics::play(session->configuration().audio.open_mic_muted ? VrHaptics::Cue::mute : VrHaptics::Cue::unmute,
                            configuration.vr_haptics);
        }
        if (!regular_dialogue_blocked && hotkey_pressed(configuration.hotkeys.talk_to_npc)) {
            auto text = synth::client::PluginSession::clipboard_text();
            if (text) {
                const auto* owner = session.get();
                const auto generation = runtime->generation();
                auto snapshot = runtime->capture_snapshot(now);
                if (session.get() != owner || runtime->generation() != generation) return;
                auto listener = snapshot ? scene_actor_name(snapshot, snapshot->picked_actor_form_id().value_or(0)) : std::string{};
                const bool sent = session->submit_text(std::move(snapshot), std::move(*text));
                VrHaptics::play(sent ? VrHaptics::Cue::send : VrHaptics::Cue::error, configuration.vr_haptics);
                if (sent) VrWrist::sent(std::move(listener), false);
            } else {
                present_notification("SYNTHVR: copy 1-4096 characters to the clipboard first");
            }
        }
        // [VRGestures] (experimental, off): a finished nod, shake or wave is one silent line to the NPC in view.
        if (configuration.vr_gestures.head_nod_shake || configuration.vr_gestures.wave) {
            using Frik = synth::adapters::VrFrik;
            const auto& frik = synth::adapters::vrFrik;
            const auto* body = RE::PlayerCharacter::GetSingleton();
            // With FRIK a hand holding anything cannot wave; without it, a drawn weapon blocks every gesture.
            const bool hands_busy = frik.present() && (frik.grip(Frik::Hand::left) == Frik::Grip::holding ||
                                                       frik.grip(Frik::Hand::right) == Frik::Grip::holding);
            const bool blocked = regular_dialogue_blocked || menu_mode || player_in_combat || voice_capture_down ||
                session->playback_frame().has_value() || !body || body->GetWeaponMagicDrawn() || frik.wristPipboyOpen();
            if (const auto gesture = vr_gestures.sample(configuration.vr_gestures, blocked, hands_busy, now);
                gesture != synth::adapters::VrGestures::Signal::none) {
                const auto* owner = session.get();
                const auto generation = runtime->generation();
                auto scene = runtime->capture_snapshot(now);
                if (session.get() != owner || runtime->generation() != generation) return;
                const auto actor = scene ? vr_gestures.recipient(*scene, gesture, now) : 0;
                const auto target = actor ? session->prepare_external_prompt(scene, actor) : std::nullopt;
                auto live = target ? runtime->capture_actor_snapshot(now, actor) : nullptr;
                if (session.get() != owner || runtime->generation() != generation) return;
                if (target && session->submit_prompt(std::move(live), *target,
                                                     std::string{synth::adapters::VrGestures::line(gesture)}))
                    vr_gestures.sent(gesture, now);
            }
        }
        // Keyboard and opt-in motion controls share the same interruption gates.
        const auto& keys = configuration.hotkeys;
        const std::array otherBindings{keys.talk_to_npc, keys.toggle_voice, keys.manual_activate,
            keys.hard_halt, keys.pip_vision, keys.open_mic_mute, keys.write_diary, keys.cancel_conversation,
            keys.continue_speaking, keys.chat_status};
        // Different scan codes can poll the same Windows key, including both Enter keys.
        const auto dashboardKey = dik_to_virtual_key(keys.synth_control);
        DWORD process{};
        const auto window = GetForegroundWindow();
        const bool keyboard = dashboardKey && !std::ranges::contains(otherBindings, dashboardKey, dik_to_virtual_key);
        const auto button = configuration.input.vr_dashboard_button;
        const bool cancel = hotkey_pressed(configuration.hotkeys.cancel_conversation) || pad.edge(VrAction::cancel);
        const bool halt = hotkey_pressed(configuration.hotkeys.hard_halt) || pad.edge(VrAction::halt);
        const bool interrupted = cancel || halt || hotkey_held(keys.cancel_conversation) || hotkey_held(keys.hard_halt) ||
                                 pad.down(VrAction::cancel) || pad.down(VrAction::halt);
        // [VRInput] Confirm and Decline answer the inventory review without a dashboard binding.
        DWORD vr_process{};
        const bool vr_review = (configuration.vr_input.confirm || configuration.vr_input.decline) && !interrupted &&
                               !menu_mode && !frik_pipboy_open && window &&
                               GetWindowThreadProcessId(window, &vr_process) &&
                               vr_process == GetCurrentProcessId();
        if (interrupted) {
            VrInventory::cancel();
            dashboard.reset();
            exchange_receipt.reset();
        }
        if (frik_pipboy_open) dashboard.reset();
        // Every VR approval (exchange, confirmed action, sale) gets the question cue when it opens.
        const bool asking = VrApproval::pending();
        if (asking && !exchange_prompting) VrHaptics::play(VrHaptics::Cue::question, configuration.vr_haptics);
        exchange_prompting = asking;
        const auto haltSession = [&] {
            world_events.reset();
            detail_events.reset();
            location_catalog.reset();
            synth::adapters::vrJournal.enable(false);
            synth::adapters::vrObservations.enable(false, false);
            synth::adapters::commonlib::FlatOrderAction::retire();
            session->hard_halt();
            voice_capture_down = false;
            pip_vision_gesture.reset();
            VrWrist::cancel();
            VrHaptics::play(VrHaptics::Cue::cancel, configuration.vr_haptics);
        };
        if (session && halt) {
            haltSession();
            return;
        }
        if (!interrupted && (keyboard || button) && !menu_mode && !frik_pipboy_open &&
            window && GetWindowThreadProcessId(window, &process) &&
            process == GetCurrentProcessId()) {
            const bool dashboardDown = keyboard && (GetAsyncKeyState(static_cast<int>(dashboardKey)) & 0x8000) != 0;
            const auto sample = synth::core::SnapshotClock::now();
            const auto binding = keyboard ? keys.synth_control | (dashboardKey << 8) : 0U;
            auto choice = dashboard.sample(binding, dashboardDown, button, sample,
                                           VrApproval::pending() ? nullptr : session.get(), frik_pipboy_open);
            using Local = synth::adapters::VrDashboard::Local;
            if (choice.local == Local::capture) {
                const auto* owner = session.get();
                const auto generation = runtime->generation();
                const auto current = [&] {
                    return session.get() == owner && runtime->generation() == generation &&
                        GetForegroundWindow() == window && !VrApproval::pending();
                };
                if (regular_dialogue_blocked || !current()) {
                    dashboard.reset();
                    return;
                }
                auto paste = dashboard.wantsPaste() ? synth::client::PluginSession::clipboard_text(current).value_or("") : std::string{};
                if (!current()) { dashboard.reset(); return; }
                auto scene = runtime->capture_snapshot(now);
                if (!current()) { dashboard.reset(); return; }
                choice = dashboard.captured(*session, std::move(scene), std::move(paste));
            }
            if (VrApproval::pending()) {
                bool reset{};
                const auto notice = VrApproval::prompt(!choice.label.empty() || pad.edge(VrAction::confirm),
                    (choice.label.empty() && (dashboard.pendingTap() || choice.open.has_value() || choice.local != Local::none)) ||
                    pad.edge(VrAction::decline), reset);
                if (reset) dashboard.reset();
                if (!notice.empty()) present_notification(notice);
            } else if (choice.local == Local::halt) {
                VrInventory::cancel();
                exchange_receipt.reset();
                haltSession();
                return;
            } else if (choice.local == Local::submitted) {
                return;
            } else if (choice.open) {
                (void)session->request_control();
                session->open_control_panel(*choice.open);
            } else if (!choice.label.empty()) {
                const auto prefix = choice.local == Local::none ? "Web: " : "HUD: ";
                const auto hint = " | Tap next, hold open, double tap close";
                present_notification(prefix + std::string{choice.label} + hint);
            } else if (choice.local == Local::unavailable) {
                present_notification("SYNTHVR: headset panel unavailable. Use HUD or Web controls.");
            } else if (choice.local == Local::busy) {
                present_notification("SYNTHVR: settings busy or unsupported. Check mode and server.");
            } else if (choice.local == Local::chat) {
                present_notification(synth::ChatPanel::statusLine(session->chat_status()));
            } else if (choice.local == Local::vr_status) {
                const synth::adapters::VrStatus status{vr_runtime_versions, vr_input.controllers(),
                    session->chat_status().connected, control_status_confirmed, last_vr_error};
                for (const auto& line : synth::adapters::vr_status_lines(configuration, status)) present_notification(line);
            } else if (choice.local == Local::refresh) {
                present_notification(session->request_control() ? "SYNTHVR: checking server settings"
                                                                : "SYNTHVR: status unavailable or busy");
            }
        } else if (VrApproval::pending() && vr_review) {
            // Same two steps as the dashboard: the first Confirm reviews, the second approves.
            bool reset{};
            const bool confirm = pad.edge(VrAction::confirm), decline = pad.edge(VrAction::decline);
            const auto notice = VrApproval::prompt(confirm, decline, reset);
            if (!notice.empty())
                present_notification(confirm || decline ? notice : notice + " | Or press Confirm twice, Decline to cancel");
        } else if (VrApproval::pending()) {
            VrApproval::restartReview();
            dashboard.reset();
        }
        if (session && cancel) session->cancel_conversation();
        if (cancel) {
            VrWrist::cancel();
            VrHaptics::play(VrHaptics::Cue::cancel, configuration.vr_haptics);
        }
        // In-game chat panel (P48). VR has no chat window: Continue Speaking asks the NPC under the controller ray or gaze,
        // and the Status HUD key shows the status line once as a HUD message.
        if (session && !regular_dialogue_blocked && (hotkey_pressed(configuration.hotkeys.continue_speaking) || pad.edge(VrAction::continue_speaking))) {
            const auto* owner = session.get();
            const auto generation = runtime->generation();
            auto snapshot = runtime->capture_snapshot(now);
            if (session.get() != owner || runtime->generation() != generation) return;
            if (const auto refusal = session->continue_speaking(std::move(snapshot)); !refusal.empty()) present_notification("SYNTHVR: " + refusal);
        }
        if (session && hotkey_pressed(configuration.hotkeys.chat_status))
            present_notification(synth::ChatPanel::statusLine(session->chat_status()));
        if (session && !interrupted && control_status_confirmed && !player_in_combat) {
            const auto* owner = session.get();
            const auto generation = runtime->generation();
            const auto notice = exchange_receipt.observe(generation.value(), menu_mode, now);
            if (session.get() != owner || generation != runtime->generation()) {
                exchange_receipt.reset();
                return;
            }
            VrInventory::frame(menu_mode, exchange_receipt.openActor(), !notice.empty());
            if (!notice.empty()) present_notification(notice);
            if (!notice.empty()) VrHaptics::play(VrHaptics::Cue::release, configuration.vr_haptics);
        }
        if (diary_requested && !request_pointed_diary(now)) return;
        const auto pip_vision = pip_vision_gesture.update(
            hotkey_held(configuration.hotkeys.pip_vision), now);
        if (!regular_dialogue_blocked && pip_vision != synth::input::PressGestureEvent::none) {
            const auto mode = pip_vision == synth::input::PressGestureEvent::double_tap
                                  ? "npc_portrait"
                                  : pip_vision == synth::input::PressGestureEvent::hold
                                        ? "describe"
                                        : "store_only";
            const auto* owner = session.get();
            const auto generation = runtime->generation();
            auto snapshot = runtime->capture_snapshot(now);
            if (session.get() != owner || runtime->generation() != generation) return;
            (void)session->submit_visual_capture(std::move(snapshot), mode);
        }
        const auto manual = session && !regular_dialogue_blocked &&
                            hotkey_pressed(configuration.hotkeys.manual_activate);
        const auto periodic = session && !session->runtime_paused() && now >= next_context_publish;
        const auto automatic = periodic && !regular_dialogue_blocked &&
                               configuration.activation.enabled;
        if (manual || periodic) {
            const auto* owner = session.get();
            const auto generation = runtime->generation();
            auto snapshot = runtime->capture_snapshot(
                now, manual ? synth::runtime::RuntimeCapturePurpose::dialogue
                            : synth::runtime::RuntimeCapturePurpose::background);
            if (session.get() != owner || runtime->generation() != generation) return;
            if (periodic && !manual && !menu_mode) {
                session->refresh_object_npc_names(*runtime, snapshot);
                session->note_item_descriptions(*runtime, snapshot);
            }
            if (periodic && !menu_mode && session->actor_resurrections_ready()) {
                returns.observe(snapshot, session->actor_event_session_id(), [](auto bound) {
                    return session->observe_actor_events(std::move(bound));
                }, session->observed_deaths_ready());
            }
            // Player events and the remarks on them follow the flat order; each is a no-op without its VR grant.
            session->observe_companion_encounter(snapshot);
            if (periodic && !manual) session->observe_party(snapshot);
            const auto player_history = periodic && !manual && session->publish_player_event(snapshot);
            const auto combat_bark = periodic && !manual && !player_history && control_status_confirmed &&
                                     session->maybe_trigger_combat_bark(snapshot, now);
            const auto companion_comment = periodic && session->maybe_trigger_companion_comment(
                snapshot, now, regular_dialogue_blocked || manual || player_history || combat_bark);
            const auto player_reaction = periodic && !regular_dialogue_blocked && !manual && !player_history && !combat_bark &&
                                         !companion_comment && session->maybe_trigger_player_reaction(snapshot, now);
            const auto quest_reaction = periodic && !regular_dialogue_blocked && !manual && !player_history && !combat_bark &&
                                        !companion_comment && !player_reaction && configuration.vr_context.quest_reactions &&
                                        session->maybe_trigger_quest_reaction(snapshot, now);
            const auto world_reaction = periodic && !regular_dialogue_blocked && !manual && !player_history && !combat_bark &&
                                        !companion_comment && !player_reaction && !quest_reaction && session->maybe_trigger_world_reaction(snapshot, now);
            const auto reacted = player_history || companion_comment || player_reaction || quest_reaction || world_reaction;
            const auto bored = periodic && !regular_dialogue_blocked && !manual && !combat_bark && !reacted &&
                               session->maybe_trigger_bored(snapshot, now);
            const auto narrator = periodic && !regular_dialogue_blocked && !manual && !combat_bark && !reacted && !bored &&
                                  session->maybe_trigger_narrator(snapshot, now);
            if (periodic && !manual) {
                (void)session->poll_return_greetings(snapshot, now,
                    regular_dialogue_blocked || combat_bark || reacted || bored || narrator);
            }
            if (manual || (automatic && !combat_bark && !reacted && !bored && !narrator)) {
                (void)session->activate_target(snapshot, manual, nullptr,
                    synth::client::ActivationTriggers::ManualAction::toggle);
            }
            if (periodic && !manual && !player_history) (void)session->observe_world_context(std::move(snapshot));
            next_context_publish = now + std::chrono::seconds{2};
        }
    } catch (const std::exception& error) {
        dashboard.reset();
        exchange_receipt.reset();
        returns.reset();
        world_events.reset();
        detail_events.reset();
        object_npc_hooks.reset();
        location_catalog.reset();
        synth::adapters::vrJournal.enable(false);
        synth::adapters::vrObservations.enable(false, false);
        present_notification(std::string{"SYNTHVR runtime: "} + error.what());
        synth::integration::external_requests.set_available(false);
        next_context_publish = now + std::chrono::seconds{2};
    }
}

// Prevents exceptions from escaping the F4SE-owned one-shot task callback.
void pump_runtime() noexcept {
    try {
        pump_runtime_impl();
    } catch (const std::exception& error) {
        if (runtime) runtime->restore_music_safely();
        dashboard.reset();
        exchange_receipt.reset();
        returns.reset();
        world_events.reset();
        detail_events.reset();
        location_catalog.reset();
        synth::adapters::vrJournal.enable(false);
        synth::adapters::vrObservations.enable(false, false);
        spdlog::warn("SYNTHVR runtime pump failed: {}", error.what());
        synth::integration::external_requests.set_available(false);
    } catch (...) {
        if (runtime) runtime->restore_music_safely();
        dashboard.reset();
        exchange_receipt.reset();
        returns.reset();
        world_events.reset();
        detail_events.reset();
        location_catalog.reset();
        synth::adapters::vrJournal.enable(false);
        synth::adapters::vrObservations.enable(false, false);
        spdlog::warn("SYNTHVR runtime pump failed with an unknown exception");
        synth::integration::external_requests.set_available(false);
    }
    dashboard.finishFrame();
    exchange_receipt.finishFrame();
    VrInventory::finishFrame();
    pump_vr_feedback();
}

void apply_lifecycle(LifecycleAction action) {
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
        synth::client::MouthBusy::get().open(0);
        synth::client::ActorLocks::get().open(0);
        if (runtime) face_animation.reset(*runtime);
        pip_vision_gesture.reset();
        profile_timer_paused_at = {};
        runtime_ready_after = synth::core::SnapshotClock::time_point::max();
        (void)runtime->invalidate();
        break;
    case LifecycleAction::invalidate_and_ready:
        invalidate_sessions(true);
        synth::client::MouthBusy::get().open(0);
        synth::client::ActorLocks::get().open(0);
        if (runtime) face_animation.reset(*runtime);
        pip_vision_gesture.reset();
        profile_timer_paused_at = {};
        runtime_ready_after = synth::core::SnapshotClock::now() + std::chrono::seconds{2};
        connection_watch.game_loaded(synth::core::SnapshotClock::now());
        (void)runtime->invalidate();
        break;
    case LifecycleAction::stop:
        connection_watch.stop();
        if (dispatcher != nullptr) {
            dispatcher->stop_accepting(true);
        }
        invalidate_sessions(true);
        synth::client::MouthBusy::get().open(0);
        synth::client::ActorLocks::get().open(0);
        if (runtime) face_animation.reset(*runtime);
        pip_vision_gesture.reset();
        profile_timer_paused_at = {};
        runtime_ready_after = synth::core::SnapshotClock::time_point::max();
        (void)runtime->invalidate();
        break;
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
            spdlog::info("SYNTHVR playthrough identity restored from the loaded save");
            break;
        case IdentityResolution::new_game:
            spdlog::info("SYNTHVR playthrough identity created for a new game");
            break;
        case IdentityResolution::separated:
            spdlog::warn("SYNTHVR playthrough identity: {}; this world starts a separate history and does not continue "
                         "earlier server memory", synth::core::to_string(identity.cause));
            break;
        case IdentityResolution::random_failed:
            spdlog::warn("SYNTHVR playthrough identity unavailable: system random generation failed; SYNTH stays "
                         "inactive in this world");
            break;
        case IdentityResolution::load_failed:
            spdlog::info("SYNTHVR playthrough identity: the load failed; no identity is active");
            break;
        case IdentityResolution::stale:
            break;
        }
    } catch (...) {}
}

// Callback-time lifecycle work: clear event sources now, then hand teardown to the game-thread pump.
void defer_lifecycle(LifecycleAction action) noexcept {
    if (action==LifecycleAction::invalidate || action==LifecycleAction::invalidate_and_ready || action==LifecycleAction::stop) {
        VrInventory::disarm();
        synth::integration::external_requests.set_available(false);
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
        spdlog::warn("SYNTHVR playthrough identity: the co-save record could not be written; loading this save "
                  "later starts a separate history");
    } catch (...) {}
}

// Logs the connected recording devices once at load, so [OpenMic] MicrophoneDevice can be set by hand
// (VR has no in-game picker). The IDs name audio hardware, not the player.
void log_microphone_devices() noexcept {
    try {
        for (const auto& device : synth::input::NativeMicrophone::devices())
            spdlog::info("SYNTHVR microphone device: name=\"{}\" id={}{}", device.name, device.id,
                device.is_default ? " (Windows default)" : "");
    } catch (...) {}
}

void on_f4se_message(F4SE::MessagingInterface::Message* message) noexcept {
    if (message == nullptr) {
        return;
    }
    LifecycleAction action{LifecycleAction::none};
    switch (message->type) {
    case F4SE::MessagingInterface::kPreLoadGame:
        synth::PluginSync::get().clear_cache();
        synth::core::object_npc_store().clear();
        synth::adapters::commonlib::save_context_store.begin_load(
            synth::core::extract_save_filename(message->data, message->dataLen));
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
    case F4SE::MessagingInterface::kNewGame: {
        synth::PluginSync::get().clear_cache();
        synth::core::object_npc_store().clear();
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
    case F4SE::MessagingInterface::kPostSaveGame:
        // F4SEVR reports the finished write of a save; the pump sends the one best-effort signal.
        save_created_pending.store(true, std::memory_order_release);
        return;
    case F4SE::MessagingInterface::kGameDataReady:
        action = lifecycle.handle(synth::adapters::LifecycleEvent::game_data_ready);
        break;
    default:
        return;
    }
    defer_lifecycle(action);
}

}  // namespace

F4SE_EXPORT constinit auto F4SEPlugin_Version = []() noexcept {
    F4SE::PluginVersionData version{};
    version.PluginVersion({1, 0, 0, 0});
    version.PluginName("SYNTHVR");
    version.AuthorName("SYNTH contributors");
    version.UsesAddressLibrary(true);
    version.UsesSigScanning(false);
    version.IsLayoutDependent(true);
    version.HasNoStructUse(false);
    version.CompatibleVersions({F4SE::RUNTIME_VR_1_2_72});
    version.MinimumRequiredXSEVersion({0, 6, 21, 0});
    return version;
}();

F4SE_EXPORT bool F4SEPlugin_Query(const F4SE::QueryInterface* query, F4SE::PluginInfo* info) {
    if (info == nullptr) {
        return false;
    }
    info->infoVersion = F4SE::PluginInfo::kVersion;
    info->name = "SYNTHVR";
    info->version = REL::Version{1, 0, 0, 0}.pack();
    return environment_supported(query);
}

F4SE_PLUGIN_LOAD(const F4SE::LoadInterface* load) {
    if (!environment_supported(load) ||
        !lifecycle.load(synth::adapters::vr_descriptor,
                        synth::core::RuntimeVariant::vr,
                        version_of(load->RuntimeVersion()),
                        version_of(load->F4SEVersion()))) {
        return false;
    }

    F4SE::Init(load);
    vr_runtime_versions = "Fallout 4 VR " + load->RuntimeVersion().string() + ", F4SEVR " + load->F4SEVersion().string();
    if (!synth::adapters::commonlib::register_save_context({on_identity_revoked, on_save_write_failed})) return false;
    if (!synth::adapters::commonlib::register_papyrus_api())
        spdlog::warn("SYNTH Papyrus registration unavailable; native dialogue remains enabled");
    runtime = std::make_unique<synth::adapters::VrFalloutRuntime>(
        capture_values, present_notification, execute_runtime_action);
    runtime->set_actor_detail_pump(synth::adapters::commonlib::selected_actor_details);
    synth::adapters::commonlib::check_vr_capture_support();
    synth::adapters::commonlib::check_vr_equipment_support();
    synth::adapters::commonlib::FlatOrderAction::check_mappings();
    synth::adapters::commonlib::VrNpcAction::check_mappings();
    synth::adapters::commonlib::VrCombatAwareness::check_mappings();
    synth::adapters::VrDetailEvents::check_mappings();
    synth::adapters::VrPerceptionScan::check_mappings();
    synth::adapters::VrLocationCatalog::check_mappings();
    synth::adapters::VrDrunkStumble::check_mappings();
    synth::adapters::VrObjectNpcHooks::check_mappings();
    if (synth::adapters::VrObjectNpcHooks::mapped()) {
        runtime->set_object_display_name_pump(
            [](std::uint32_t ref_form_id, std::string_view wanted_name, std::string* previous_name) {
                return synth::adapters::VrObjectNpcHooks::apply_or_restore_display_name(
                    ref_form_id, wanted_name, previous_name);
            });
    }
    synth::adapters::commonlib::explicit_wait_observer=synth::adapters::commonlib::FlatOrderAction::wait_observation;
    runtime->set_orders_pump(synth::adapters::commonlib::FlatOrderAction::verified);
    runtime->set_npc_travel_pump(synth::adapters::commonlib::VrNpcAction::start_travel);
    if (synth::adapters::VrLocationCatalog::mapped()) {
        runtime->set_location_catalog_pumps(synth::adapters::VrLocationCatalog::list,
                                            synth::adapters::VrLocationCatalog::read);
    }
    if (synth::adapters::VrPerceptionScan::mapped()) {
        runtime->set_perception_pump([](std::uint32_t form_id) -> std::optional<synth::NpcPerception::Scan> {
            if (!session || !session->configuration().vr_context.perception_scan) return std::nullopt;
            return synth::adapters::VrPerceptionScan::scan(form_id);
        });
    }
    runtime->set_item_text_pump(synth::adapters::commonlib::read_item_text);
    exchange_receipt.check_support();
    synth::adapters::commonlib::VrConfirm::checkSupport();
    // [VRContext] book text and message box: every address ID is checked in the loaded VR Address Library.
    synth::adapters::checkVrContextSources();
    // Player-confirmed actions and confirmed sales ask in the VR approval flow (fallout/vr/VrApproval.h).
    synth::actions::confirm::prompt().set_installed(true);
    synth::trade::prompt().set_installed(true);
    synth::adapters::VrWrist::check_support();
    if (synth::adapters::commonlib::vr_speech_categories)
        runtime->set_speech_mix_pumps(synth::adapters::commonlib::speech_gain, synth::adapters::commonlib::duck_music);
    runtime->set_musician_performance_pumps(
        [](std::uint32_t form_id) { return synth::fallout::music::probe_performer_role_wire(form_id); },
        [](std::uint32_t form_id) { return synth::fallout::music::can_continue_performance(form_id); });
    // Register separate stateful copies for the primary and overlapping speakers.
    const auto voice_owner = [handle = RE::ActorHandle{}](const auto& owner, bool discard) mutable {
        return synth::adapters::commonlib::maintain_vr_voice(handle, owner, discard);
    };
    runtime->set_speech_owner_pump(voice_owner);
    runtime->set_rechat_owner_pump(voice_owner);
    runtime->set_speech_spatial_pump([](const auto& owner) {
        return synth::adapters::commonlib::speech_spatial_snapshot(owner, session && session->configuration().audio.muffle);
    });
    runtime->set_requested_actor_pump(synth::adapters::commonlib::requested_actor_snapshot);
    runtime->set_conversation_actor_pump(synth::adapters::commonlib::conversation_actor_presence);
    runtime->set_facing_pump(synth::adapters::commonlib::face_speech_listener);
    // Ordinary capture and enrichment belong to one world lifetime; PreLoadGame, NewGame and Revert change it
    // at once, before any lifecycle teardown reaches the pump.
    runtime->set_capture_epoch_reader([] { return synth::adapters::commonlib::save_context_store.lifetime(); });
    spdlog::warn("SYNTH lipsync unavailable: VR facial ABI has not been independently verified; audio remains enabled");
    dispatcher = std::make_unique<synth::runtime::GameThreadDispatcher>(*runtime, 256);

    const auto* messaging = F4SE::GetMessagingInterface();
    const auto* tasks = F4SE::GetTaskInterface();
    if (messaging == nullptr || messaging->Version() != F4SE::MessagingInterface::kVersion ||
        tasks == nullptr || tasks->Version() < F4SE::TaskInterface::kVersion ||
        !messaging->RegisterListener(on_f4se_message)) {
        apply_lifecycle(lifecycle.handle(synth::adapters::LifecycleEvent::shutdown));
        return false;
    }
    log_microphone_devices();
    try {
        session_host = std::make_unique<synth::client::PluginSessionHost>(
            synth::core::RuntimeVariant::vr, "1.2.72", [](const synth::client::RequestOutcome& outcome) {
                if (outcome.status == synth::client::RequestStatus::complete)
                    spdlog::info("SYNTHVR retired server session: {} acknowledged", outcome.request_id);
                else
                    spdlog::warn("SYNTHVR retired locally; server Halt {} not acknowledged (status {})",
                                 outcome.request_id, static_cast<int>(outcome.status));
            }, &synth::adapters::commonlib::save_context_store);
    } catch (...) {
        apply_lifecycle(lifecycle.handle(synth::adapters::LifecycleEvent::shutdown));
        return false;
    }
    tasks->AddTask(pump_runtime);
    return lifecycle.handle(synth::adapters::LifecycleEvent::plugin_loaded) !=
           LifecycleAction::rejected;
}
#endif
