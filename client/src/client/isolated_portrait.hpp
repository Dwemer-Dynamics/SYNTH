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
    struct Request {
        std::uint32_t size{sizeof(Request)}, base{}, reference{}, subject{0}; // portrait
        Id generation{};
        std::uint32_t priority{1}, timeout_ms{10000}; // manual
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
    // In 1st-person camera, PlayerCharacter::Get3D() resolves to firstPerson3D (arm rig with no head)
    // and the 3rd-person skeleton may be culled or carry degenerate bounds, causing Afterglow to fail
    // with "Missing or oversized actor model". Power Armor frames are similarly oversized/obscured.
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

    [[nodiscard]] static bool player_model_ready(const PlayerModelState& state) noexcept {
        return state.alive && !state.disabled && !state.deleted && !state.in_combat &&
               !state.in_power_armor && !state.in_first_person &&
               state.third_person_3d_loaded && state.active_3d_matches_third_person &&
               std::isfinite(state.bound_radius) &&
               state.bound_radius >= min_player_bound_radius &&
               state.bound_radius <= max_player_bound_radius;
    }

    // Game-thread check: true only when the player has a valid, non-culled 3rd-person model outside
    // 1st-person camera and Power Armor so Afterglow does not fail with "Missing or oversized actor model".
    [[nodiscard]] static bool player_ready() noexcept {
#if defined(SYNTH_WITH_F4SE) && !defined(SYNTH_WITH_F4SEVR)
        auto* player = RE::PlayerCharacter::GetSingleton();
        auto* camera = RE::PlayerCamera::GetSingleton();
        if (!player || !camera || !camera->currentState) return false;
        const bool in_first_person =
            camera->pipboyMode ||
            camera->currentState == camera->cameraStates[RE::CameraStates::kFirstPerson] ||
            camera->currentState == camera->cameraStates[RE::CameraStates::kIronSights];
        auto* third_person = player->Get3D(false);
        auto* active_3d = player->Get3D();
        const bool third_ok = third_person != nullptr && third_person != player->firstPerson3D.get();
        const bool active_matches = active_3d != nullptr && active_3d == third_person;
        const float radius = third_person ? third_person->worldBound.fRadius : 0.0F;
        return player_model_ready(PlayerModelState{
            .alive = !player->IsDead(false),
            .disabled = player->IsDisabled(),
            .deleted = player->IsDeleted(),
            .in_combat = player->IsInCombat(),
            .in_power_armor = RE::PowerArmor::ActorInPowerArmor(*player),
            .in_first_person = in_first_person,
            .third_person_3d_loaded = third_ok,
            .active_3d_matches_third_person = active_matches,
            .bound_radius = radius,
        });
#else
        return true;
#endif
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
        request_ = Request{sizeof(Request), base, reference, 0, api->generation(), priority, 10000};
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
