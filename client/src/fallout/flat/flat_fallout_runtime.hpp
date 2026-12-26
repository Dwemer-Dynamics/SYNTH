#pragma once

#include "fallout/detail/runtime_base.hpp"

#include <atomic>
#include <functional>
#include <optional>
#include <utility>
#include <vector>

namespace synth::adapters {

class FlatFalloutRuntime final : public detail::RuntimeBase {
public:
    using RoomObserver = std::function<void(std::uint32_t, const core::CancellationToken&)>;
    void set_room_observer(RoomObserver observer) {
        assert_game_thread();
        room_observer_ = std::move(observer);
    }
    void observe_room(std::uint32_t host, const core::CancellationToken& token) override {
        assert_game_thread();
        if (room_observer_ && token.generation() == generation() && !token.is_cancelled()) room_observer_(host, token);
    }

    using RadioCapturePump = std::function<radio::ProbeObservation(core::RuntimeGeneration)>;
    using RadioActionPump = std::function<radio::ProbeResult(const radio::ProbeRequest&)>;
    FlatFalloutRuntime(detail::CapturePump capture_pump,
                       detail::PresentationPump presentation_pump,
                       detail::ActionPump action_pump)
        : RuntimeBase{flat_descriptor, std::move(capture_pump), std::move(presentation_pump),
                      std::move(action_pump)} {}

    void set_radio_probe_pumps(RadioCapturePump capture, RadioActionPump action) {
        assert_game_thread();
        radio_capture_ = std::move(capture);
        radio_action_ = std::move(action);
    }
    [[nodiscard]] radio::ProbeObservation capture_radio_probe() override {
        assert_game_thread();
        return radio_capture_ ? radio_capture_(generation()) : radio::ProbeObservation{generation()};
    }
    [[nodiscard]] radio::ProbeResult execute_radio_probe(const radio::ProbeRequest& request) override {
        assert_game_thread();
        if (!request.valid() || request.generation != generation()) return {false, "stale_generation"};
        return radio_action_ ? radio_action_(request) : radio::ProbeResult{};
    }
    // The flat location catalog reader (fallout/flat/flat_location_catalog.hpp). Without it the export stays unavailable.
    using CatalogListPump = std::function<std::vector<core::PluginForm>()>;
    using CatalogReadPump = std::function<std::optional<core::CatalogLocation>(const core::PluginForm&)>;
    void set_location_catalog_pumps(CatalogListPump list, CatalogReadPump read) {
        assert_game_thread();
        catalog_list_ = std::move(list);
        catalog_read_ = std::move(read);
        catalog_available_.store(catalog_list_ && catalog_read_, std::memory_order_release);
    }
    [[nodiscard]] bool location_catalog_available() const noexcept override {
        return catalog_available_.load(std::memory_order_acquire);
    }
    [[nodiscard]] std::vector<core::PluginForm> list_catalog_locations() override {
        assert_game_thread();
        return catalog_list_ ? catalog_list_() : std::vector<core::PluginForm>{};
    }
    [[nodiscard]] std::optional<core::CatalogLocation> read_catalog_location(const core::PluginForm& form) override {
        assert_game_thread();
        return catalog_read_ ? catalog_read_(form) : std::nullopt;
    }
    // The flat perception reader (fallout/flat/FlatPerceptionScan). Without it no scan is answered.
    using PerceptionPump = std::function<std::optional<NpcPerception::Scan>(std::uint32_t)>;
    void set_perception_pump(PerceptionPump scan) {
        assert_game_thread();
        perception_ = std::move(scan);
    }
    [[nodiscard]] std::optional<NpcPerception::Scan> scan_perception(std::uint32_t form_id) override {
        assert_game_thread();
        return perception_ ? perception_(form_id) : std::nullopt;
    }
    // The flat Background Life position reader (fallout/flat/FlatActorPositions). Without it no read is answered.
    using PositionsPump = std::function<std::optional<BglPositions::Read>(std::span<const BglPositions::Target>)>;
    void set_positions_pump(PositionsPump read) {
        assert_game_thread();
        positions_ = std::move(read);
    }
    [[nodiscard]] std::optional<BglPositions::Read> read_actor_positions(std::span<const BglPositions::Target> targets) override {
        assert_game_thread();
        return positions_ ? positions_(targets) : std::nullopt;
    }
    void set_position_snapshot_pump(PositionsPump read) {
        assert_game_thread();
        position_snapshot_ = std::move(read);
    }
    [[nodiscard]] std::optional<BglPositions::Read> read_position_snapshot(std::span<const BglPositions::Target> targets) override {
        assert_game_thread();
        return position_snapshot_ ? position_snapshot_(targets) : std::nullopt;
    }
    // The flat NPC editor moves and lines (fallout/flat/FlatNpcTravel). Without them neither is answered.
    using TravelPump = std::function<std::optional<NpcTravel::Start>(const NpcTravel::Request&)>;
    using SayPump = std::function<bool(const NpcTravel::Request&, std::string_view)>;
    void set_npc_editor_pumps(TravelPump travel, SayPump say) {
        assert_game_thread();
        travel_ = std::move(travel);
        say_ = std::move(say);
    }
    [[nodiscard]] std::optional<NpcTravel::Start> start_npc_travel(const NpcTravel::Request& request) override {
        assert_game_thread();
        return travel_ ? travel_(request) : std::nullopt;
    }
    [[nodiscard]] bool npc_say(const NpcTravel::Request& request, std::string_view text) override {
        assert_game_thread();
        return say_ && say_(request, text);
    }
    // The imported gesture check (fallout/flat/flat_gesture.hpp). Without it no check is answered.
    using GestureCheckPump = std::function<std::vector<std::string_view>(std::string_view, std::span<const std::uint32_t>)>;
    void set_gesture_check_pump(GestureCheckPump check) {
        assert_game_thread();
        gesture_check_ = std::move(check);
    }
    [[nodiscard]] std::optional<std::vector<std::string_view>> check_gestures(std::string_view plugin,
                                                                              std::span<const std::uint32_t> local_ids) override {
        assert_game_thread();
        return gesture_check_ ? std::optional{gesture_check_(plugin, local_ids)} : std::nullopt;
    }
    // The automations' state read (fallout/flat/FlatAutomationState). Without it no read is answered.
    using AutomationStatePump = std::function<std::optional<AutomationState::Read>(std::span<const AutomationState::Target>)>;
    void set_automation_state_pump(AutomationStatePump read) {
        assert_game_thread();
        automation_state_ = std::move(read);
    }
    [[nodiscard]] std::optional<AutomationState::Read> read_automation_state(std::span<const AutomationState::Target> targets) override {
        assert_game_thread();
        return automation_state_ ? automation_state_(targets) : std::nullopt;
    }
#if !defined(SYNTH_WITH_F4SEVR)
    // Flat-only Background Life combat encounters and plain-stack loot (fallout/flat/FlatBglEncounters).
    using BglEncounterPump = std::function<runtime::IFalloutRuntime::BglEncounterOutcome(std::string_view, const json::Value&)>;
    void set_bgl_encounter_pump(BglEncounterPump pump) {
        assert_game_thread();
        bgl_encounter_ = std::move(pump);
    }
    [[nodiscard]] std::optional<runtime::IFalloutRuntime::BglEncounterOutcome> run_bgl_encounter(
        std::string_view method, const json::Value& params) override {
        assert_game_thread();
        return bgl_encounter_ ? std::optional{bgl_encounter_(method, params)} : std::nullopt;
    }
#endif
    // Create Character placement (fallout/flat/FlatCharacterSpawn). Without the pumps nothing is placed.
    using CreationStartPump = std::function<CharacterPlacement::Start(const CharacterPlacement::Request&)>;
    using CreationFinishPump = std::function<std::optional<CharacterPlacement::Receipt>(const CharacterPlacement::Request&,
                                                                                        std::uint32_t, bool)>;
    using CreationDispositionPump = std::function<std::optional<std::string>(std::uint32_t, CharacterPlacement::Disposition)>;
    void set_character_spawn_pumps(CreationStartPump start, CreationFinishPump finish, CreationDispositionPump disposition = {}) {
        assert_game_thread();
        creation_start_ = std::move(start);
        creation_finish_ = std::move(finish);
        creation_disposition_ = std::move(disposition);
    }
    [[nodiscard]] CharacterPlacement::Start start_character_spawn(const CharacterPlacement::Request& request) override {
        assert_game_thread();
        return creation_start_ ? creation_start_(request) : CharacterPlacement::Start{0, {}, "failed"};
    }
    [[nodiscard]] std::optional<CharacterPlacement::Receipt> finish_character_spawn(const CharacterPlacement::Request& request,
                                                                                   std::uint32_t actor, bool repeated) override {
        assert_game_thread();
        return creation_finish_ ? creation_finish_(request, actor, repeated) : std::nullopt;
    }
    [[nodiscard]] std::optional<std::string> apply_character_disposition(std::uint32_t actor,
                                                                         CharacterPlacement::Disposition disposition) override {
        assert_game_thread();
        return creation_disposition_ ? creation_disposition_(actor, disposition) : std::nullopt;
    }
    // Companion orders (fallout/flat/flat_order_action.hpp). Game thread: true only while the pump reports SYNTH.esp's
    // order records and the SYNTHWait natives; the session adds the [Actions] CompanionOrders setting.
    void set_orders_pump(std::function<bool()> ready) {
        assert_game_thread();
        orders_ = std::move(ready);
    }
    [[nodiscard]] bool orders_ready() const noexcept override {
        try { return is_game_thread() && orders_ && orders_(); } catch (...) { return false; }
    }
private:
    RoomObserver room_observer_;
    std::function<bool()> orders_;
    TravelPump travel_;
    SayPump say_;
    GestureCheckPump gesture_check_;
    AutomationStatePump automation_state_;
#if !defined(SYNTH_WITH_F4SEVR)
    BglEncounterPump bgl_encounter_;
#endif
    CreationStartPump creation_start_;
    CreationFinishPump creation_finish_;
    CreationDispositionPump creation_disposition_;
    PositionsPump position_snapshot_;
    RadioCapturePump radio_capture_;
    RadioActionPump radio_action_;
    CatalogListPump catalog_list_;
    CatalogReadPump catalog_read_;
    PerceptionPump perception_;
    PositionsPump positions_;
    std::atomic_bool catalog_available_{};

};

}  // namespace synth::adapters
