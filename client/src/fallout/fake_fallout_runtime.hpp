#pragma once

#include "fallout_runtime.hpp"

#include <chrono>
#include <cstdint>
#include <mutex>
#include <optional>
#include <stdexcept>
#include <unordered_map>
#include <string>
#include <thread>
#include <utility>
#include <vector>

namespace synth::runtime {

class FakeFalloutRuntime final : public IFalloutRuntime {
public:
    explicit FakeFalloutRuntime(core::RuntimeVariant variant)
        : variant_{variant}, game_thread_{std::this_thread::get_id()} {
        capabilities_.push_back(core::RuntimeCapability::notifications);
        if (variant == core::RuntimeVariant::vr) {
            capabilities_.push_back(core::RuntimeCapability::hmd_pose);
        }
    }

    [[nodiscard]] core::Game game() const noexcept override { return core::Game::fallout4; }
    [[nodiscard]] core::RuntimeVariant variant() const noexcept override { return variant_; }
    [[nodiscard]] core::RuntimeGeneration generation() const noexcept override {
        return generation_clock_.current();
    }

    [[nodiscard]] bool is_game_thread() const noexcept override {
        return std::this_thread::get_id() == game_thread_;
    }

    void assert_game_thread() const override {
        if (!is_game_thread()) {
            throw std::logic_error{"Fallout runtime operation must execute on the game thread"};
        }
    }

    [[nodiscard]] std::span<const core::RuntimeCapability> capabilities() const noexcept override {
        return capabilities_;
    }

    [[nodiscard]] std::shared_ptr<const core::RuntimeSnapshot> capture_snapshot(
        core::SnapshotClock::time_point now,
        RuntimeCapturePurpose = RuntimeCapturePurpose::dialogue) override {
        assert_game_thread();
        std::scoped_lock lock{state_mutex_};
        return std::make_shared<const core::RuntimeSnapshot>(
            game(),
            variant_,
            generation_clock_.current(),
            ++frame_,
            now,
            player_pose_,
            variant_ == core::RuntimeVariant::vr ? hmd_pose_ : std::nullopt,
            std::nullopt,
            std::nullopt,
            player_,
            actors_);
    }

    [[nodiscard]] std::shared_ptr<const core::RuntimeSnapshot> capture_actor_snapshot(
        core::SnapshotClock::time_point, std::uint32_t) override {
        assert_game_thread();
        return {}; // The fake has no independent loaded-actor lookup.
    }

    // Unavailable unless a test names the exact actor and its status; each observation is a new frame.
    [[nodiscard]] RuntimeConversationActorObservation observe_conversation_actor(
        core::SnapshotClock::time_point now, const RuntimeConversationActorRequest& request) override {
        assert_game_thread();
        std::scoped_lock lock{state_mutex_};
        const auto current = generation_clock_.current();
        const auto& actor = conversation_actor_;
        if (!actor || request.generation != current || request.playthrough_id != player_.playthrough_id() ||
            request.form_id != actor->form_id || request.base_form_id != actor->base_form_id ||
            request.origin_plugin != actor->origin_plugin || request.base_origin_plugin != actor->base_origin_plugin)
            return {RuntimeConversationActorStatus::unavailable, current};
        return {conversation_actor_status_, current, ++frame_, now};
    }

    void set_conversation_actor_status(RuntimeConversationActorRequest actor, RuntimeConversationActorStatus status) {
        assert_game_thread();
        std::scoped_lock lock{state_mutex_};
        conversation_actor_ = std::move(actor);
        conversation_actor_status_ = status;
    }

    [[nodiscard]] std::shared_ptr<const core::RuntimeSnapshot> enrich_actor_snapshot(
        const std::shared_ptr<const core::RuntimeSnapshot>&, std::uint32_t) override {
        assert_game_thread();
        return {}; // The fake has no independent live detail source.
    }

    void present_notification(std::string_view message) override {
        assert_game_thread();
        std::scoped_lock lock{state_mutex_};
        notifications_.emplace_back(message);
    }

    [[nodiscard]] RuntimeActionResult execute_action(
        const RuntimeActionRequest&) override {
        assert_game_thread();
        return {RuntimeActionStatus::unsupported_runtime,
                "fake runtime does not execute Fallout actions"};
    }

    [[nodiscard]] core::RuntimeGeneration advance_generation() {
        assert_game_thread();
        std::scoped_lock lock{state_mutex_};
        player_pose_ = origin_pose();
        hmd_pose_.reset();
        actors_.clear();
        conversation_actor_.reset();
        return generation_clock_.advance();
    }

    [[nodiscard]] RuntimeActionResult face_speech_listener(const RuntimeFacingRequest&) override {
        assert_game_thread();
        return {RuntimeActionStatus::unsupported_runtime, "fake runtime does not rotate Fallout actors"};
    }

    void set_player_pose(core::WorldPose pose) {
        assert_game_thread();
        std::scoped_lock lock{state_mutex_};
        player_pose_ = std::move(pose);
    }

    void set_hmd_pose(core::WorldPose pose,
                      core::SnapshotClock::time_point captured_at,
                      core::SnapshotClock::duration maximum_age) {
        assert_game_thread();
        if (variant_ != core::RuntimeVariant::vr) {
            throw std::logic_error{"flat runtime has no HMD pose"};
        }
        std::scoped_lock lock{state_mutex_};
        hmd_pose_.emplace(std::move(pose), captured_at, maximum_age, frame_);
    }

    void clear_hmd_pose() {
        assert_game_thread();
        std::scoped_lock lock{state_mutex_};
        hmd_pose_.reset();
    }

    void set_actors(std::vector<core::ActorSnapshot> actors) {
        assert_game_thread();
        std::scoped_lock lock{state_mutex_};
        actors_ = std::move(actors);
    }

    [[nodiscard]] std::vector<std::string> notifications() const {
        std::scoped_lock lock{state_mutex_};
        return notifications_;
    }

    // Scripted location catalog: flat only, like the real adapters. An empty list keeps the export unavailable.
    void set_catalog_locations(std::vector<core::CatalogLocation> locations) {
        std::scoped_lock lock{state_mutex_};
        catalog_ = std::move(locations);
    }
    [[nodiscard]] bool location_catalog_available() const noexcept override {
        std::scoped_lock lock{state_mutex_};
        return variant_ == core::RuntimeVariant::flat && !catalog_.empty();
    }
    [[nodiscard]] std::vector<core::PluginForm> list_catalog_locations() override {
        assert_game_thread();
        std::scoped_lock lock{state_mutex_};
        std::vector<core::PluginForm> forms;
        if (variant_ != core::RuntimeVariant::flat) return forms;
        for (const auto& location : catalog_) forms.push_back(location.ref);
        return forms;
    }
    [[nodiscard]] std::optional<core::CatalogLocation> read_catalog_location(const core::PluginForm& form) override {
        assert_game_thread();
        std::scoped_lock lock{state_mutex_};
        ++catalog_reads_;
        if (variant_ != core::RuntimeVariant::flat) return std::nullopt;
        for (const auto& location : catalog_) if (location.ref.same_form(form)) return location;
        return std::nullopt;
    }
    [[nodiscard]] std::size_t catalog_reads() const {
        std::scoped_lock lock{state_mutex_};
        return catalog_reads_;
    }

    void set_speech_owner_admitted(bool allow) {
        assert_game_thread();
        std::scoped_lock lock{state_mutex_};
        speech_owner_admitted_ = allow;
    }
    [[nodiscard]] bool set_speech_owner(const std::optional<RuntimeSpeechOwner>& owner, bool = false) override {
        assert_game_thread();
        std::scoped_lock lock{state_mutex_};
        return !owner || speech_owner_admitted_;
    }

    void duck_music(bool wanted) override {
        assert_game_thread();
        std::scoped_lock lock{state_mutex_};
        music_ducked_ = wanted;
        music_duck_events_.push_back(wanted);
    }
    [[nodiscard]] bool music_ducked() const {
        std::scoped_lock lock{state_mutex_};
        return music_ducked_;
    }
    [[nodiscard]] std::vector<bool> music_duck_events() const {
        std::scoped_lock lock{state_mutex_};
        return music_duck_events_;
    }

    void set_performer_role(std::uint32_t form_id, std::optional<std::string> role) {
        assert_game_thread();
        std::scoped_lock lock{state_mutex_};
        if (role) performer_roles_[form_id] = std::move(*role);
        else performer_roles_.erase(form_id);
    }
    [[nodiscard]] std::optional<std::string> probe_performer_role(std::uint32_t form_id) override {
        assert_game_thread();
        std::scoped_lock lock{state_mutex_};
        if (const auto it = performer_roles_.find(form_id); it != performer_roles_.end()) return it->second;
        return std::nullopt;
    }
    void set_can_continue_performance(std::uint32_t form_id, bool allowed) {
        assert_game_thread();
        std::scoped_lock lock{state_mutex_};
        performance_continue_[form_id] = allowed;
    }
    [[nodiscard]] bool can_continue_performance(std::uint32_t form_id) override {
        assert_game_thread();
        std::scoped_lock lock{state_mutex_};
        if (const auto it = performance_continue_.find(form_id); it != performance_continue_.end()) return it->second;
        return true;
    }

private:
    static core::WorldPose origin_pose() {
        return core::WorldPose{
            core::Vec3{},
            core::UnitVector3::from({0.0, 1.0, 0.0}),
            core::UnitVector3::from({0.0, 0.0, 1.0}),
        };
    }

    core::RuntimeVariant variant_;
    std::thread::id game_thread_;
    core::GenerationClock generation_clock_;
    std::vector<core::RuntimeCapability> capabilities_;

    mutable std::mutex state_mutex_;
    std::uint64_t frame_{};
    core::WorldPose player_pose_{origin_pose()};
    std::optional<core::TimedPose> hmd_pose_;
    core::ActorSnapshot player_{0x14, "Sole Survivor", {}, "Fallout4.esm", "fake-playthrough"};
    std::vector<core::ActorSnapshot> actors_;
    std::optional<RuntimeConversationActorRequest> conversation_actor_;
    RuntimeConversationActorStatus conversation_actor_status_{RuntimeConversationActorStatus::unavailable};
    std::vector<std::string> notifications_;
    std::vector<core::CatalogLocation> catalog_;
    std::size_t catalog_reads_{};
    bool speech_owner_admitted_{};
    bool music_ducked_{};
    std::vector<bool> music_duck_events_;
    std::unordered_map<std::uint32_t, std::string> performer_roles_;
    std::unordered_map<std::uint32_t, bool> performance_continue_;
};

}  // namespace synth::runtime
