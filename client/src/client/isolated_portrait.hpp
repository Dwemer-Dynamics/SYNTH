#pragma once

#include "media_capture/window_capture.hpp"

#if defined(SYNTH_WITH_F4SE) && !defined(SYNTH_WITH_F4SEVR)
#include <RE/Fallout.h>
#endif

#include <bit>
#include <chrono>
#include <cmath>
#include <cstdint>
#include <utility>

namespace synth::client {

// Game-thread consumer of the optional v3 plugin ABI. Never load a DLL or retain game objects.
class IsolatedPortrait final {
    using Id = std::uint64_t;
    using Clock = std::chrono::steady_clock;

public:
    static constexpr std::uint32_t default_timeout_ms = 20000;
    static constexpr std::size_t default_max_polls_per_frame = 12;
    static constexpr auto default_poll_budget = std::chrono::milliseconds{3};

private:
    struct Request {
        std::uint32_t size{sizeof(Request)}, base{}, reference{}, subject{0}; // portrait
        Id generation{};
        std::uint32_t priority{1}, timeout_ms{default_timeout_ms}; // manual
    };
    enum class Result : std::uint32_t { pending, ready, cancelled, failed, invalid };
    struct Interface {
        std::uint32_t size, version;
        Id (*acquire)() noexcept;
        void (*release)(Id) noexcept;
        Id (*generation)() noexcept;
        Id (*submit)(Id, const Request*, Id*) noexcept;
        Result (*poll)(Id, Id, std::uint8_t*, std::uint32_t) noexcept;
        void (*cancel)(Id, Id) noexcept;
        bool (*current)(const Request*, Id) noexcept;
    };
    static_assert(sizeof(Request) == 32 && sizeof(Interface) == 64);
    using Query = const Interface* (*)(std::uint32_t) noexcept;

public:
    enum class State { pending, ready, failed, stale };

    static constexpr std::uint32_t player_ref_form_id = 0x00000014U;
    static constexpr float min_player_bound_radius = 16.0F;
    static constexpr float max_player_bound_radius = 256.0F;

    // Plain snapshot of player 3D readiness checked before invoking Afterglow on ref 0x14.
    // Note: Afterglow v1.0.0.0 is an offline NIF/BA2 mesh renderer that reads
    // Meshes/Actors/Character/FaceGenData/FaceGeom/<plugin>/<baseFormID:08X>.nif plus worn armor NIFs
    // (requiring 0 < bytes <= 4 MiB; otherwise it logs "Missing or oversized actor model").
    // Live 3D readiness is still required because Afterglow_InspectAppearance inspects actor->Get3D(false)
    // and attached biped armor nodes before queuing the render worker.
    struct PlayerModelState final {
        bool alive{};
        bool disabled{};
        bool deleted{};
        bool in_combat{};
        bool in_power_armor{};
        bool in_first_person{};
        bool third_person_3d_loaded{};
        bool active_3d_matches_third_person{};
        float bound_radius{};
    };

    struct PlayerReadiness final {
        bool ready{};
        PlayerModelState state{};
        const char* camera_state{"unknown"};
        const char* reason{"ok"};
    };

    [[nodiscard]] static const char* player_unready_reason(const PlayerModelState& state) noexcept {
        if (!state.alive) return "dead";
        if (state.disabled) return "disabled";
        if (state.deleted) return "deleted";
        if (state.in_combat) return "in_combat";
        if (state.in_power_armor) return "in_power_armor";
        if (state.in_first_person) return "in_first_person";
        if (!state.third_person_3d_loaded) return "third_person_3d_missing";
        if (!state.active_3d_matches_third_person) return "active_3d_mismatch";
        if (!std::isfinite(state.bound_radius) ||
            state.bound_radius < min_player_bound_radius ||
            state.bound_radius > max_player_bound_radius) {
            return "invalid_bound_radius";
        }
        return "ok";
    }

    [[nodiscard]] static bool player_model_ready(const PlayerModelState& state) noexcept {
        return state.alive && !state.disabled && !state.deleted && !state.in_combat &&
               !state.in_power_armor && !state.in_first_person &&
               state.third_person_3d_loaded && state.active_3d_matches_third_person &&
               std::isfinite(state.bound_radius) &&
               state.bound_radius >= min_player_bound_radius &&
               state.bound_radius <= max_player_bound_radius;
    }

    // Game-thread inspection: reports exact live player model state, camera state, and refusal reason.
    [[nodiscard]] static PlayerReadiness inspect_player() noexcept {
#if defined(SYNTH_WITH_F4SE) && !defined(SYNTH_WITH_F4SEVR)
        auto* player = RE::PlayerCharacter::GetSingleton();
        auto* camera = RE::PlayerCamera::GetSingleton();
        if (!player) return {false, {}, "none", "player_missing"};
        if (!camera || !camera->currentState) return {false, {}, "none", "camera_missing"};
        const char* camera_name = "other";
        if (camera->pipboyMode) {
            camera_name = "pipboy";
        } else if (camera->currentState == camera->cameraStates[RE::CameraStates::kFirstPerson]) {
            camera_name = "first_person";
        } else if (camera->currentState == camera->cameraStates[RE::CameraStates::kIronSights]) {
            camera_name = "iron_sights";
        } else if (camera->currentState == camera->cameraStates[RE::CameraStates::k3rdPerson]) {
            camera_name = "third_person";
        } else if (camera->currentState == camera->cameraStates[RE::CameraStates::kFree]) {
            camera_name = "free";
        } else if (camera->currentState == camera->cameraStates[RE::CameraStates::kVATS]) {
            camera_name = "vats";
        } else if (camera->currentState == camera->cameraStates[RE::CameraStates::kAutoVanity]) {
            camera_name = "auto_vanity";
        } else if (camera->currentState == camera->cameraStates[RE::CameraStates::kFurniture]) {
            camera_name = "furniture";
        } else if (camera->currentState == camera->cameraStates[RE::CameraStates::kBleedout]) {
            camera_name = "bleedout";
        } else if (camera->currentState == camera->cameraStates[RE::CameraStates::kTween]) {
            camera_name = "tween";
        }
        const bool in_first_person =
            camera->pipboyMode ||
            camera->currentState == camera->cameraStates[RE::CameraStates::kFirstPerson] ||
            camera->currentState == camera->cameraStates[RE::CameraStates::kIronSights];
        auto* third_person = player->Get3D(false);
        auto* active_3d = player->Get3D();
        const bool third_ok = third_person != nullptr && third_person != player->firstPerson3D.get();
        const bool active_matches = active_3d != nullptr && active_3d == third_person;
        const float radius = third_person ? third_person->worldBound.fRadius : 0.0F;
        const PlayerModelState state{
            .alive = !player->IsDead(false),
            .disabled = player->IsDisabled(),
            .deleted = player->IsDeleted(),
            .in_combat = player->IsInCombat(),
            .in_power_armor = RE::PowerArmor::ActorInPowerArmor(*player),
            .in_first_person = in_first_person,
            .third_person_3d_loaded = third_ok,
            .active_3d_matches_third_person = active_matches,
            .bound_radius = radius,
        };
        const bool ok = player_model_ready(state);
        return {ok, state, camera_name, player_unready_reason(state)};
#else
        return {true, {}, "headless", "ok"};
#endif
    }

    // Game-thread check: true only when the player has a valid, non-culled 3rd-person model outside
    // 1st-person camera and Power Armor.
    [[nodiscard]] static bool player_ready() noexcept {
        return inspect_player().ready;
    }

    IsolatedPortrait() = default;
    IsolatedPortrait(const IsolatedPortrait&) = delete;
    IsolatedPortrait& operator=(const IsolatedPortrait&) = delete;

    // Skip the extra selection snapshot entirely on installations without a provider.
    [[nodiscard]] static bool installed() noexcept {
        return GetModuleHandleW(L"Afterglow.dll") != nullptr;
    }

    [[nodiscard]] bool active() const noexcept { return ticket_ != 0; }
    [[nodiscard]] std::uint32_t active_reference() const noexcept { return ticket_ ? request_.reference : 0U; }

    bool begin(std::uint32_t reference, std::uint32_t base, std::uint32_t priority = 1) {
        if (api_ || !reference || !base) return false;
        if (reference == player_ref_form_id && !player_ready()) return false;
        const auto module = GetModuleHandleW(L"Afterglow.dll");
        if (!module) return false;
        const auto query = std::bit_cast<Query>(GetProcAddress(module, "Afterglow_QueryV3"));
        const auto* api = query ? query(3) : nullptr;
        if (!api || api->size < sizeof(Interface) || api->version != 3 || !api->acquire ||
            !api->release || !api->generation || !api->submit || !api->poll || !api->cancel ||
            !api->current) return false;
        request_ = Request{sizeof(Request), base, reference, 0, api->generation(), priority, default_timeout_ms};
        if (!request_.generation) return false;
        pixels_.bytes.resize(512 * 768 * 4);
        pixels_.width = 512;
        pixels_.height = 768;
        pixels_.straight_rgba = true;
        api_ = api;
        deadline_ = Clock::now() + std::chrono::milliseconds{request_.timeout_ms};
        owner_ = api_->acquire();
        if (owner_) ticket_ = api_->submit(owner_, &request_, &revision_);
        if (ticket_ && revision_) return true;
        reset();
        return false;
    }

    template <class PollFn, class NowFn = Clock::time_point (*)()>
    static State drain_polls(PollFn&& poll_once,
                             std::size_t max_polls = default_max_polls_per_frame,
                             std::chrono::milliseconds budget = default_poll_budget,
                             NowFn now_fn = &Clock::now) {
        if (max_polls == 0) return State::pending;
        const auto start = now_fn();
        State state = State::pending;
        for (std::size_t i = 0; i < max_polls; ++i) {
            state = poll_once();
            if (state != State::pending) break;
            if (i + 1 < max_polls && now_fn() - start >= budget) break;
        }
        return state;
    }

    // Drain multiple 512 KiB AssetPipe chunks per game frame within a bounded time budget so
    // multi-texture NPC NIF/DDS renders complete quickly without stalling the game thread.
    State poll_batch(media_capture::CapturedPixels& out,
                     std::size_t max_polls = default_max_polls_per_frame,
                     std::chrono::milliseconds budget = default_poll_budget) {
        return drain_polls([&] { return poll(out); }, max_polls, budget);
    }

    void extend_deadline(Clock::duration delta) noexcept {
        if (ticket_ && delta > Clock::duration::zero()) deadline_ += delta;
    }

    State poll(media_capture::CapturedPixels& out) {
        if (!ticket_ || api_->generation() != request_.generation) return State::stale;
        if (Clock::now() >= deadline_) return current() ? State::failed : State::stale;
        const auto result = api_->poll(owner_, ticket_, reinterpret_cast<std::uint8_t*>(pixels_.bytes.data()),
                                       static_cast<std::uint32_t>(pixels_.bytes.size()));
        if (result == Result::pending) return State::pending;
        if (result != Result::ready)
            return result == Result::failed && current() ? State::failed : State::stale;
        ticket_ = 0;
        out = std::move(pixels_);
        return State::ready;
    }

    [[nodiscard]] bool current() const {
        return api_ && revision_ && api_->current(&request_, revision_);
    }

    // Called by the main pump on completion and teardown, never from a worker or DLL detach.
    void reset() noexcept {
        if (ticket_) api_->cancel(owner_, ticket_);
        if (owner_) api_->release(owner_);
        api_ = nullptr;
        owner_ = ticket_ = revision_ = 0;
        pixels_ = {};
    }

private:
    const Interface* api_{};
    Request request_{};
    Id owner_{}, ticket_{}, revision_{};
    Clock::time_point deadline_{};
    media_capture::CapturedPixels pixels_;
};

}  // namespace synth::client
