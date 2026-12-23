#pragma once

#include "fallout/adapter_descriptor.hpp"
#include "fallout/fallout_runtime.hpp"

#include <functional>
#include <array>
#include <limits>
#include <chrono>
#include <memory>
#include <mutex>
#include <optional>
#include <stdexcept>
#include <string_view>
#include <thread>
#include <utility>
#include <vector>

namespace synth::adapters::detail {

struct CapturedRuntimeValues final {
    core::WorldPose player_pose;
    std::optional<core::WorldPose> hmd_pose;
    std::optional<core::WorldPose> left_controller_pose;
    std::optional<core::WorldPose> right_controller_pose;
    core::ActorSnapshot player;
    std::vector<core::ActorSnapshot> actors;
    std::uint64_t game_time_ticks{};
    std::optional<core::WorldState> world;
    std::vector<core::LoadedPlugin> loaded_plugins;
    std::vector<core::QuestSnapshot> active_quests;
    std::vector<core::NearbyItemSnapshot> nearby_items;
    std::vector<core::PointOfInterestSnapshot> points_of_interest;
    std::string active_quests_observation;
    std::string nearby_items_observation;
    std::string points_of_interest_observation;
    std::string actors_observation;
    std::optional<core::ActorSnapshot> picked_actor{};
    bool picked_observed{};
};

using CapturePump =
    std::function<CapturedRuntimeValues(core::SnapshotClock::time_point,
                                        runtime::RuntimeCapturePurpose)>;
using PresentationPump = std::function<void(std::string_view)>;
using ActorDetailPump = std::function<std::optional<core::ActorSnapshot>(const core::ActorSnapshot&)>;
using RequestedActorPump = std::function<std::optional<core::ActorSnapshot>(std::uint32_t, const std::string&)>;
using ConversationActorPump =
    std::function<runtime::RuntimeConversationActorStatus(const runtime::RuntimeConversationActorRequest&)>;
using ActionPump =
    std::function<runtime::RuntimeActionResult(const runtime::RuntimeActionRequest&)>;
using PerformerRolePump = std::function<std::optional<std::string>(std::uint32_t)>;
using PerformanceContinuePump = std::function<bool(std::uint32_t)>;
using ObjectDisplayNamePump = std::function<bool(std::uint32_t, std::string_view, std::string*)>;

class RuntimeBase : public runtime::IFalloutRuntime {
public:
    // A serialized, non-yielding game-pump scope may share copied scene values.
    // Neither engine references nor per-request actor enrichment enter this cache.
    class CaptureBatch final {
    public:
        explicit CaptureBatch(RuntimeBase& runtime) : runtime_{runtime} {
            runtime_.assert_game_thread();
            if (runtime_.capture_batch_active_) throw std::logic_error{"capture batches cannot nest"};
            runtime_.cached_snapshot_.reset();
            runtime_.capture_batch_active_ = true;
        }
        CaptureBatch(const CaptureBatch&) = delete;
        CaptureBatch& operator=(const CaptureBatch&) = delete;
        ~CaptureBatch() {
            runtime_.cached_snapshot_.reset();
            runtime_.capture_batch_active_ = false;
        }
    private:
        RuntimeBase& runtime_;
    };

    [[nodiscard]] CaptureBatch capture_batch() { return CaptureBatch{*this}; }

    RuntimeBase(const AdapterDescriptor& descriptor,
                CapturePump capture_pump,
                PresentationPump presentation_pump,
                ActionPump action_pump)
        : descriptor_{descriptor},
          game_thread_{std::this_thread::get_id()},
          capture_pump_{std::move(capture_pump)},
          presentation_pump_{std::move(presentation_pump)},
          action_pump_{std::move(action_pump)} {
        if (!capture_pump_ || !presentation_pump_ || !action_pump_) {
            throw std::invalid_argument{"adapter pumps must be configured"};
        }
    }

    [[nodiscard]] core::Game game() const noexcept final { return descriptor_.game; }
    [[nodiscard]] core::RuntimeVariant variant() const noexcept final { return descriptor_.variant; }
    [[nodiscard]] core::RuntimeGeneration generation() const noexcept final {
        return generation_.current();
    }
    [[nodiscard]] bool is_game_thread() const noexcept final {
        std::scoped_lock lock{game_thread_mutex_};
        return std::this_thread::get_id() == game_thread_;
    }
    void assert_game_thread() const final {
        if (!is_game_thread()) {
            throw std::logic_error{"adapter operation must execute on the game thread"};
        }
    }
    [[nodiscard]] std::span<const core::RuntimeCapability> capabilities() const noexcept final {
        return descriptor_.capabilities;
    }

    // F4SE's permanent game-task lane is serialized but may migrate between
    // Bethesda worker threads. Rebind only at the start of that trusted lane so
    // arbitrary background workers remain unable to touch Fallout state.
    void rebind_game_thread() noexcept {
        std::scoped_lock lock{game_thread_mutex_};
        game_thread_ = std::this_thread::get_id();
    }

    [[nodiscard]] std::shared_ptr<const core::RuntimeSnapshot> capture_snapshot(
        core::SnapshotClock::time_point now,
        runtime::RuntimeCapturePurpose purpose = runtime::RuntimeCapturePurpose::dialogue) final {
        assert_game_thread();
        const auto isolated = purpose == runtime::RuntimeCapturePurpose::actor_events ||
                              purpose == runtime::RuntimeCapturePurpose::player_inventory;
        // VR quest, reading and world-event captures are ordinary uncached VR captures; only the
        // isolated player inventory read is flat-only.
        if (purpose == runtime::RuntimeCapturePurpose::player_inventory && variant() != core::RuntimeVariant::flat)
            throw std::invalid_argument{"isolated player inventory capture requires flat runtime"};
        if (capture_batch_active_ && cached_snapshot_ &&
            capture_epoch_current() &&
            cached_snapshot_->generation() == generation() && cached_snapshot_->frame() == frame_ &&
            purpose != runtime::RuntimeCapturePurpose::bootstrap && !isolated &&
            (purpose == cached_purpose_ ||
             (cached_purpose_ == runtime::RuntimeCapturePurpose::dialogue &&
              purpose == runtime::RuntimeCapturePurpose::background))) {
            // Keep the original capture time, including VR pose expiry. A later
            // consumer in this pump must not make these same values look newer.
            return cached_snapshot_;
        }
        cached_snapshot_.reset();
        const auto capture_generation = generation();
        const auto native_epoch = capture_epoch_reader_ ? capture_epoch_reader_() : 0;
        auto captured = capture_pump_(now, purpose);
        if (generation() != capture_generation)
            throw std::runtime_error{"capture crossed a runtime generation boundary"};
        if (capture_epoch_reader_ && capture_epoch_reader_() != native_epoch)
            throw std::runtime_error{"capture crossed a native observation boundary"};
        capture_epoch_ = native_epoch;
        const auto frame = ++frame_;
        std::optional<core::TimedPose> hmd_pose;
        std::optional<core::TimedPose> left_controller_pose;
        std::optional<core::TimedPose> right_controller_pose;
        if (captured.hmd_pose) {
            hmd_pose.emplace(std::move(*captured.hmd_pose), now,
                             std::chrono::milliseconds{50}, frame);
        }
        if (captured.left_controller_pose) {
            left_controller_pose.emplace(std::move(*captured.left_controller_pose), now,
                                         std::chrono::milliseconds{50}, frame);
        }
        if (captured.right_controller_pose) {
            right_controller_pose.emplace(std::move(*captured.right_controller_pose), now,
                                          std::chrono::milliseconds{50}, frame);
        }
        auto snapshot = std::make_shared<const core::RuntimeSnapshot>(
            game(), variant(), capture_generation, frame, now, std::move(captured.player_pose),
            std::move(hmd_pose), std::move(left_controller_pose),
            std::move(right_controller_pose), std::move(captured.player),
            std::move(captured.actors), captured.game_time_ticks, std::move(captured.world),
            std::move(captured.loaded_plugins), std::move(captured.active_quests),
            std::move(captured.nearby_items), std::move(captured.points_of_interest),
            std::move(captured.active_quests_observation), std::move(captured.nearby_items_observation),
            std::move(captured.points_of_interest_observation), std::move(captured.actors_observation));
        if (captured.picked_observed)
            snapshot = std::make_shared<const core::RuntimeSnapshot>(snapshot->with_picked_actor(captured.picked_actor));
        if (capture_batch_active_ && purpose != runtime::RuntimeCapturePurpose::bootstrap && !isolated) {
            cached_purpose_ = purpose;
            cached_snapshot_ = snapshot;
        }
        return snapshot;
    }

    void set_requested_actor_pump(RequestedActorPump pump) {
        assert_game_thread();
        requested_actor_pump_ = std::move(pump);
    }

    // Direct lookup and shallow capture happen in the same guarded frame as the rest of this scene.
    [[nodiscard]] std::shared_ptr<const core::RuntimeSnapshot> capture_actor_snapshot(
        core::SnapshotClock::time_point now, std::uint32_t actor_form_id) final {
        return capture_requested_actor(now, actor_form_id, runtime::RuntimeCapturePurpose::dialogue);
    }

    // Idle Settings checks still need actor discovery and the direct lookup, without dialogue enrichment.
    [[nodiscard]] std::shared_ptr<const core::RuntimeSnapshot> capture_background_actor_snapshot(
        core::SnapshotClock::time_point argNow, std::uint32_t argActorFormId) {
        return capture_requested_actor(argNow, argActorFormId, runtime::RuntimeCapturePurpose::background);
    }

private:
    // Both paths reject the same generation, epoch, frame and requested actor changes.
    [[nodiscard]] std::shared_ptr<const core::RuntimeSnapshot> capture_requested_actor(
        core::SnapshotClock::time_point argNow, std::uint32_t argActorFormId, runtime::RuntimeCapturePurpose argPurpose) {
        assert_game_thread();
        if (!requested_actor_pump_ || argActorFormId == 0 || argActorFormId == 0x14) return {};
        const auto expected_generation = generation();
        const auto snapshot = capture_snapshot(argNow, argPurpose);
        if (generation() != expected_generation || !capture_epoch_current()) return {};
        auto observed = requested_actor_pump_(argActorFormId, snapshot->player().playthrough_id());
        if (!observed || observed->form_id() != argActorFormId || generation() != expected_generation || !capture_epoch_current() ||
            snapshot->frame() != frame_) return {};
        return std::make_shared<const core::RuntimeSnapshot>(snapshot->with_requested_actor(*observed));
    }

public:
    void set_conversation_actor_pump(ConversationActorPump pump) {
        assert_game_thread();
        conversation_actor_pump_ = std::move(pump);
    }

    // The pump's status counts only inside the same generation, native epoch and capture frame it was asked in.
    [[nodiscard]] runtime::RuntimeConversationActorObservation observe_conversation_actor(
        core::SnapshotClock::time_point now, const runtime::RuntimeConversationActorRequest& request) final {
        assert_game_thread();
        const auto expected_generation = generation();
        const runtime::RuntimeConversationActorObservation unavailable{
            runtime::RuntimeConversationActorStatus::unavailable, expected_generation};
        if (!conversation_actor_pump_ || request.generation != expected_generation || request.form_id == 0 ||
            request.form_id == 0x14 || request.playthrough_id.empty()) return unavailable;
        std::shared_ptr<const core::RuntimeSnapshot> snapshot;
        try { snapshot = capture_snapshot(now); }
        catch (const std::runtime_error&) { return unavailable; } // A crossed generation/epoch boundary is a race.
        if (!snapshot || generation() != expected_generation || !capture_epoch_current() ||
            snapshot->player().playthrough_id() != request.playthrough_id) return unavailable;
        const auto status = conversation_actor_pump_(request);
        if (generation() != expected_generation || !capture_epoch_current() || snapshot->frame() != frame_) return unavailable;
        return {status, expected_generation, snapshot->frame(), snapshot->captured_at()};
    }

    void set_actor_detail_pump(ActorDetailPump pump) {
        assert_game_thread();
        actor_detail_pump_ = std::move(pump);
    }

    void set_player_inventory_pump(ActorDetailPump pump) {
        assert_game_thread();
        player_inventory_pump_ = std::move(pump);
    }

    // The flat host supplies its immediate native observation stamp, including invalidation before generation advances.
    void set_capture_epoch_reader(std::function<std::uint64_t()> reader) {
        assert_game_thread();
        if (frame_ != 0) throw std::logic_error{"capture epoch reader must be configured before capture"};
        capture_epoch_reader_ = std::move(reader);
    }

    // A native follow-up read must still belong to the enriched capture, even before its first lookup.
    [[nodiscard]] bool current_native_capture(const core::RuntimeSnapshot& snapshot) const {
        assert_game_thread();
        return capture_epoch_reader_ && snapshot.game() == game() && snapshot.variant() == variant() &&
               snapshot.generation() == generation() && snapshot.frame() == frame_ && capture_epoch_current();
    }

    // Enrichment belongs to the current capture frame; it never resolves an old worker-owned snapshot anew.
    [[nodiscard]] std::shared_ptr<const core::RuntimeSnapshot> enrich_actor_snapshot(
        const std::shared_ptr<const core::RuntimeSnapshot>& snapshot, std::uint32_t actor_form_id) final {
        assert_game_thread();
        if (!snapshot || snapshot->game() != game() || snapshot->variant() != variant() ||
            snapshot->generation() != generation() || snapshot->frame() != frame_ || !capture_epoch_current() || !actor_detail_pump_)
            return {};
        const auto found = std::ranges::find_if(snapshot->actors(), [&](const auto& actor) {
            return actor.form_id() == actor_form_id && actor.playthrough_id() == snapshot->player().playthrough_id();
        });
        if (found == snapshot->actors().end()) return {};
        auto observed = actor_detail_pump_(*found);
        if (!observed || snapshot->generation() != generation() || snapshot->frame() != frame_ || !capture_epoch_current()) return {};
        auto enriched = snapshot->with_actor_details(actor_form_id, *observed);
        if (player_inventory_pump_ && snapshot->player().inventory_observation() == "unavailable") {
            auto player = player_inventory_pump_(snapshot->player());
            if (!player || snapshot->generation() != generation() || snapshot->frame() != frame_ || !capture_epoch_current()) return {};
            enriched = enriched.with_player_inventory(*player);
        }
        return std::make_shared<const core::RuntimeSnapshot>(std::move(enriched));
    }

    void present_notification(std::string_view message) final {
        assert_game_thread();
        presentation_pump_(message);
    }

    // Reserve one actor or a transfer pair for a game-thread operation, including cleanup across frames.
    // FormID conflicts are conservative: changing plugin/playthrough text cannot bypass a live reservation.
    [[nodiscard]] std::optional<std::uint64_t> reserve_action_actors(
        std::span<const std::uint32_t> actors, core::RuntimeGeneration owner_generation) {
        assert_game_thread();
        if (owner_generation != generation() || actors.empty() || actors.size() > 2 ||
            actors[0] == 0 || (actors.size() == 2 && (actors[1] == 0 || actors[0] == actors[1])) ||
            next_action_reservation_ == std::numeric_limits<std::uint64_t>::max()) return std::nullopt;
        ActionReservation* available{};
        for (auto& entry : action_reservations_) {
            if (entry.id == 0) { if (!available) available = &entry; continue; }
            for (const auto actor : actors)
                if (actor == entry.actors[0] || actor == entry.actors[1]) return std::nullopt;
        }
        if (!available) return std::nullopt;
        *available = {++next_action_reservation_, owner_generation, {actors[0], actors.size() == 2 ? actors[1] : 0}};
        return available->id;
    }

    // A stale completion cannot release a new timeline's actor. Cancellation alone does not release cleanup ownership.
    [[nodiscard]] bool release_action_actors(std::uint64_t id, core::RuntimeGeneration owner_generation) {
        assert_game_thread();
        if (id == 0 || owner_generation != generation()) return false;
        for (auto& entry : action_reservations_) {
            if (entry.id == id && entry.generation == owner_generation) { entry = {}; return true; }
        }
        return false;
    }

    [[nodiscard]] runtime::RuntimeActionResult execute_action(
        const runtime::RuntimeActionRequest& request) final {
        assert_game_thread();
        const auto owner_generation = generation();
        if(request.cancellation.generation().valid() &&
            (request.cancellation.generation()!=owner_generation || request.cancellation.is_cancelled()))
            return {runtime::RuntimeActionStatus::unavailable,"action runtime generation or owner is no longer current"};
        if((request.name==runtime::RuntimeActionName::wait_here||request.name==runtime::RuntimeActionName::release_wait) &&
            !request.cancellation.generation().valid())
            return {runtime::RuntimeActionStatus::rejected,"wait action has no runtime generation owner"};
        const std::array actors{request.actor.form_id, request.recipient ? request.recipient->form_id : 0U};
        const auto reservation = reserve_action_actors(std::span{actors}.first(request.recipient ? 2 : 1), owner_generation);
        if (!reservation) return {runtime::RuntimeActionStatus::rejected, "action actors are invalid or reserved by another operation"};
        // An action can mutate the scene, even when it subsequently fails.
        cached_snapshot_.reset();
        try {
            auto result = action_pump_(request);
            cached_snapshot_.reset();
            (void)release_action_actors(*reservation, owner_generation);
            return result;
        } catch (...) {
            cached_snapshot_.reset();
            (void)release_action_actors(*reservation, owner_generation);
            throw;
        }
    }

    void set_social_visit_pump(std::function<runtime::RuntimeSocialVisitResult(const runtime::RuntimeSocialVisitRequest&)> pump) {
        assert_game_thread();social_visit_pump_=std::move(pump);
    }
    [[nodiscard]] runtime::RuntimeSocialVisitResult social_visit(const runtime::RuntimeSocialVisitRequest& request) final {
        assert_game_thread();
        if (!request.valid_ids() || request.cancellation.generation()!=generation() || !social_visit_pump_)
            return {runtime::RuntimeSocialVisitStatus::unavailable,request.task_id,request.execution_id,"runtime_owner_unavailable",0};
        return social_visit_pump_(request);
    }

    void set_conversation_hold_pump(std::function<void(std::span<const runtime::RuntimeConversationHold>,bool)> pump,
                                    std::function<bool()> ready) {
        assert_game_thread(); conversation_hold_pump_=std::move(pump); conversation_action_ready_pump_=std::move(ready);
    }
    [[nodiscard]] bool conversation_actions_ready() final {
        assert_game_thread(); return !conversation_action_ready_pump_ || conversation_action_ready_pump_();
    }
    void set_conversation_end_pump(std::function<std::string(const runtime::RuntimeActorIdentity&)> pump) {
        assert_game_thread(); conversation_end_pump_=std::move(pump);
    }
    [[nodiscard]] std::string resume_after_conversation(const runtime::RuntimeActorIdentity& actor) final {
        assert_game_thread();
        return conversation_end_pump_ ? conversation_end_pump_(actor) : std::string{"conversation_ended"};
    }
    void update_conversation_holds(std::span<const runtime::RuntimeConversationHold> holds, bool discard=false) final {
        assert_game_thread();
        if (!conversation_hold_pump_) return;
        if (discard) { conversation_hold_pump_({},true); return; }
        std::vector<runtime::RuntimeConversationHold> current;
        for (const auto& hold:holds) if (current.size()<16 && !hold.cancellation.is_cancelled() &&
            hold.cancellation.generation()==generation() && hold.actor.form_id!=0 && hold.actor.form_id!=0x14 &&
            !hold.actor.origin_plugin.empty() && !hold.actor.playthrough_id.empty()) current.push_back(hold);
        conversation_hold_pump_(current,false); cached_snapshot_.reset();
    }

    void set_facing_pump(std::function<runtime::RuntimeActionResult(const runtime::RuntimeFacingRequest&)> pump) {
        assert_game_thread();
        facing_pump_ = std::move(pump);
    }

    // The item text reader (fallout/commonlib_item_text.hpp), shared by flat and VR. Without it nothing is read.
    void set_item_text_pump(std::function<std::optional<core::ItemTextSnapshot>(std::uint32_t)> pump) {
        assert_game_thread();
        item_text_pump_ = std::move(pump);
    }
    [[nodiscard]] std::optional<core::ItemTextSnapshot> read_item_text(std::uint32_t form_id) final {
        assert_game_thread();
        return item_text_pump_ ? item_text_pump_(form_id) : std::nullopt;
    }

    void set_speech_pump(std::function<void(const std::optional<runtime::RuntimeSpeechFrame>&, bool)> pump) {
        assert_game_thread();
        speech_pump_ = std::move(pump);
    }

    void set_speech_owner_pump(std::function<bool(const std::optional<runtime::RuntimeSpeechOwner>&, bool)> pump) {
        assert_game_thread();
        speech_owner_pump_ = std::move(pump);
    }

    void set_rechat_owner_pump(std::function<bool(const std::optional<runtime::RuntimeSpeechOwner>&, bool)> pump) {
        assert_game_thread();
        rechat_owner_pump_ = std::move(pump);
    }

    void set_speech_mix_pumps(float (*gain)(), void (*duck)(bool)) {
        assert_game_thread();
        gain_ = gain;
        duck_ = duck;
    }

    float speech_gain() final {
        assert_game_thread();
        return gain_ ? gain_() : 1.0F;
    }

    void duck_music(bool wanted) final {
        assert_game_thread();
        if (duck_) duck_(wanted);
    }

    void set_musician_performance_pumps(PerformerRolePump role_pump, PerformanceContinuePump continue_pump) {
        assert_game_thread();
        performer_role_pump_ = std::move(role_pump);
        performance_continue_pump_ = std::move(continue_pump);
    }

    [[nodiscard]] std::optional<std::string> probe_performer_role(std::uint32_t form_id) final {
        assert_game_thread();
        if (!performer_role_pump_ || form_id == 0 || form_id == 0x14) return std::nullopt;
        const auto expected = generation();
        auto role = performer_role_pump_(form_id);
        return generation() == expected ? role : std::nullopt;
    }

    [[nodiscard]] bool can_continue_performance(std::uint32_t form_id) final {
        assert_game_thread();
        if (!performance_continue_pump_) return true;
        if (form_id == 0 || form_id == 0x14) return false;
        const auto expected = generation();
        const bool ok = performance_continue_pump_(form_id);
        return ok && generation() == expected;
    }

    void set_speech_spatial_pump(std::function<std::optional<runtime::RuntimeSpeechSpatial>(const runtime::RuntimeSpeechOwner&)> pump) {
        assert_game_thread();
        speech_spatial_pump_ = std::move(pump);
    }

    void set_object_display_name_pump(ObjectDisplayNamePump pump) {
        assert_game_thread();
        object_display_name_pump_ = std::move(pump);
    }

    [[nodiscard]] bool apply_object_display_name(std::uint32_t ref_form_id, std::string_view display_name,
                                                 std::string* previous_name = nullptr) final {
        assert_game_thread();
        if (!object_display_name_pump_ || ref_form_id == 0 || display_name.empty()) return false;
        return object_display_name_pump_(ref_form_id, display_name, previous_name);
    }

    [[nodiscard]] std::optional<runtime::RuntimeSpeechSpatial> capture_speech_spatial(const runtime::RuntimeSpeechOwner& owner) final {
        assert_game_thread();
        const auto captured_generation = generation();
        if (!speech_spatial_pump_ || owner.generation != captured_generation.value() ||
            owner.cancellation.generation() != captured_generation || owner.cancellation.is_cancelled() ||
            owner.speaker.form_id == 0 || owner.speaker.form_id == 0x14 || owner.speaker.origin_plugin.empty() ||
            owner.speaker.playthrough_id.empty() || owner.request_id.empty() || owner.turn_id.empty() || owner.utterance_id.empty())
            return std::nullopt;
        auto result = speech_spatial_pump_(owner);
        return generation() == captured_generation && !owner.cancellation.is_cancelled() &&
            (!result || result->speaker_position.finite()) ? result : std::nullopt;
    }

    [[nodiscard]] bool set_speech_owner(const std::optional<runtime::RuntimeSpeechOwner>& owner,
                                        bool discard = false) final {
        assert_game_thread();
        return update_voice_owner(speech_owner_pump_, owner, discard);
    }

    [[nodiscard]] bool set_rechat_owner(const std::optional<runtime::RuntimeSpeechOwner>& owner, bool discard) final {
        assert_game_thread();
        return update_voice_owner(rechat_owner_pump_, owner, discard);
    }

    // Both slots have the same generation and exact speaker admission requirements.
    [[nodiscard]] bool update_voice_owner(const auto& pump,
        const std::optional<runtime::RuntimeSpeechOwner>& owner, bool discard) {
        if (discard) return !pump || pump(std::nullopt, true);
        if (owner && (owner->generation != generation().value() ||
            owner->cancellation.generation() != generation() || owner->cancellation.is_cancelled() ||
            owner->speaker.form_id == 0 || owner->speaker.origin_plugin.empty() ||
            owner->speaker.playthrough_id.empty() || owner->request_id.empty() ||
            owner->turn_id.empty() || owner->utterance_id.empty())) return false;
        return pump ? pump(owner, false) : !owner;
    }

    void animate_speech(const std::optional<runtime::RuntimeSpeechFrame>& frame, bool discard = false) final {
        assert_game_thread();
        if (!speech_pump_) return;
        if (discard) {
            speech_pump_(std::nullopt, true);
            return;
        }
        if (frame && (frame->generation != generation().value() ||
            frame->cancellation.generation() != generation() || frame->cancellation.is_cancelled() ||
            frame->actor_id == 0 || frame->utterance_id.empty())) {
            // A late stale frame must not clear another current utterance's ownership.
            return;
        }
        speech_pump_(frame, false);
    }

    [[nodiscard]] runtime::RuntimeActionResult face_speech_listener(
        const runtime::RuntimeFacingRequest& request) final {
        assert_game_thread();
        if (request.generation != generation().value() || request.cancellation.generation() != generation() ||
            request.cancellation.is_cancelled() || request.context_sequence == 0 ||
            request.request_id.empty() || request.turn_id.empty() || request.utterance_id.empty())
            return {runtime::RuntimeActionStatus::unavailable, "speech facing owner is no longer current"};
        if (!facing_pump_) return {runtime::RuntimeActionStatus::unsupported_runtime, "speech facing adapter unavailable"};
        const auto owner_generation = generation();
        const std::array actors{request.speaker.form_id}; // Only the speaker is rotated; the listener is read-only.
        const auto reservation = reserve_action_actors(actors, owner_generation);
        if (!reservation) return {runtime::RuntimeActionStatus::rejected, "speech facing actor is reserved by another operation"};
        cached_snapshot_.reset();
        try {
            auto result = facing_pump_(request);
            cached_snapshot_.reset();
            (void)release_action_actors(*reservation, owner_generation);
            return result;
        } catch (...) {
            cached_snapshot_.reset();
            (void)release_action_actors(*reservation, owner_generation);
            throw;
        }
    }

    [[nodiscard]] core::RuntimeGeneration invalidate() {
        assert_game_thread();
        restore_music_safely();
        if (conversation_hold_pump_) conversation_hold_pump_({},true);
        if (rechat_owner_pump_) (void)rechat_owner_pump_(std::nullopt, true);
        if (speech_owner_pump_) (void)speech_owner_pump_(std::nullopt, true);
        if (speech_pump_) speech_pump_(std::nullopt, true);
        cached_snapshot_.reset();
        frame_ = 0;
        const auto next = generation_.advance();
        action_reservations_.fill({}); // Copied control state only; never native package cleanup.
        return next;
    }

protected:
    [[nodiscard]] static core::WorldPose origin_pose() {
        return {
            core::Vec3{},
            core::UnitVector3::from({0.0, 1.0, 0.0}),
            core::UnitVector3::from({0.0, 0.0, 1.0}),
        };
    }

private:
    struct ActionReservation {
        std::uint64_t id{};
        core::RuntimeGeneration generation;
        std::array<std::uint32_t, 2> actors{};
    };
    std::array<ActionReservation, 64> action_reservations_{};
    std::uint64_t next_action_reservation_{};
    [[nodiscard]] bool capture_epoch_current() const {
        return !capture_epoch_reader_ || capture_epoch_reader_() == capture_epoch_;
    }

    const AdapterDescriptor& descriptor_;
    mutable std::mutex game_thread_mutex_;
    std::thread::id game_thread_;
    CapturePump capture_pump_;
    PresentationPump presentation_pump_;
    ActionPump action_pump_;
    std::function<runtime::RuntimeSocialVisitResult(const runtime::RuntimeSocialVisitRequest&)> social_visit_pump_;
    std::function<void(std::span<const runtime::RuntimeConversationHold>,bool)> conversation_hold_pump_;
    std::function<bool()> conversation_action_ready_pump_;
    std::function<std::string(const runtime::RuntimeActorIdentity&)> conversation_end_pump_;
    std::function<runtime::RuntimeActionResult(const runtime::RuntimeFacingRequest&)> facing_pump_;
    std::function<std::optional<core::ItemTextSnapshot>(std::uint32_t)> item_text_pump_;
    std::function<void(const std::optional<runtime::RuntimeSpeechFrame>&, bool)> speech_pump_;
    std::function<bool(const std::optional<runtime::RuntimeSpeechOwner>&, bool)> speech_owner_pump_, rechat_owner_pump_;
    float (*gain_)(){};
    void (*duck_)(bool){};
    PerformerRolePump performer_role_pump_;
    PerformanceContinuePump performance_continue_pump_;
    std::function<std::optional<runtime::RuntimeSpeechSpatial>(const runtime::RuntimeSpeechOwner&)> speech_spatial_pump_;
    ObjectDisplayNamePump object_display_name_pump_;
    ActorDetailPump actor_detail_pump_;
    ActorDetailPump player_inventory_pump_;
    std::function<std::uint64_t()> capture_epoch_reader_;
    std::uint64_t capture_epoch_{};
    RequestedActorPump requested_actor_pump_;
    ConversationActorPump conversation_actor_pump_;
    core::GenerationClock generation_;
    std::uint64_t frame_{};
    bool capture_batch_active_{};
    runtime::RuntimeCapturePurpose cached_purpose_{runtime::RuntimeCapturePurpose::bootstrap};
    std::shared_ptr<const core::RuntimeSnapshot> cached_snapshot_;
};

}  // namespace synth::adapters::detail
