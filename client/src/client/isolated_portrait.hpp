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
    static constexpr std::uint32_t default_timeout_ms = 25000;
    static constexpr std::size_t default_max_polls_per_frame = 12;
    static constexpr auto default_poll_budget = std::chrono::milliseconds{3};

    enum class Result : std::uint32_t { pending, ready, cancelled, failed, invalid };

#if !defined(SYNTH_WITH_F4SE) && !defined(SYNTH_WITH_F4SEVR)
public:
#else
private:
#endif
    struct Request {
        std::uint32_t size{sizeof(Request)}, base{}, reference{}, subject{0}; // portrait
        Id generation{};
        std::uint32_t priority{1}, timeout_ms{default_timeout_ms}; // manual
    };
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
#if !defined(SYNTH_WITH_F4SE) && !defined(SYNTH_WITH_F4SEVR)
    static void set_query_override(Query query) noexcept { query_override_() = query; }
#endif

public:
    enum class State { pending, ready, failed, stale };

    struct PollOutcome final {
        State state{State::stale};
        const char* detail{"none"};
    };

    [[nodiscard]] static PollOutcome classify_poll(bool has_ticket, Id request_gen, Id current_gen,
                                                   bool timed_out, Result raw, bool is_current,
                                                   bool post_poll_gen_changed = false) noexcept {
        if (!has_ticket) return {State::stale, "no_ticket"};
        if (current_gen != request_gen) return {State::stale, "gen_changed"};
        if (timed_out) {
            return {is_current ? State::failed : State::stale,
                    is_current ? "client_timeout" : "client_timeout_not_current"};
        }
        if (raw == Result::pending) return {State::pending, "pending"};
        if (raw == Result::ready) return {State::ready, "ready"};
        if (raw == Result::cancelled) {
            if (post_poll_gen_changed) return {State::stale, "api_cancelled_gen"};
            return {State::stale, is_current ? "api_cancelled_other" : "api_cancelled_not_current"};
        }
        if (raw == Result::failed) {
            return is_current ? PollOutcome{State::failed, "api_failed"}
                              : PollOutcome{State::stale, "api_failed_not_current"};
        }
        return {State::stale, "api_invalid"};
    }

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
#if !defined(SYNTH_WITH_F4SE) && !defined(SYNTH_WITH_F4SEVR)
        if (query_override_() != nullptr) return true;
#endif
        return GetModuleHandleW(L"Afterglow.dll") != nullptr;
    }

    // Current Afterglow world/menu generation, or 0 when unavailable. Used to verify that
    // asynchronous menu close events (e.g. SYNTHPause) have settled before starting a render.
    [[nodiscard]] static Id current_generation() noexcept {
        const auto* api = resolve_api();
        if (!api || !api->generation) return 0;
        return api->generation();
    }

    [[nodiscard]] bool active() const noexcept { return ticket_ != 0; }
    [[nodiscard]] std::uint32_t active_reference() const noexcept { return ticket_ ? request_.reference : 0U; }
    [[nodiscard]] const char* last_poll_detail() const noexcept { return last_poll_detail_; }
    [[nodiscard]] std::uint64_t poll_count() const noexcept { return poll_count_; }
    [[nodiscard]] std::int64_t last_elapsed_ms() const noexcept { return last_elapsed_ms_; }
    [[nodiscard]] Id last_request_generation() const noexcept { return last_request_generation_; }
    [[nodiscard]] Id last_observed_generation() const noexcept { return last_observed_generation_; }

    bool begin(std::uint32_t reference, std::uint32_t base, std::uint32_t priority = 1) {
        if (api_) {
            return false;
        }
        poll_count_ = 0;
        last_elapsed_ms_ = 0;
        last_request_generation_ = 0;
        last_observed_generation_ = 0;
        started_at_ = Clock::now();
        if (!reference || !base) {
            last_poll_detail_ = "invalid_ids";
            return false;
        }
        if (reference == player_ref_form_id && !player_ready()) {
            last_poll_detail_ = "player_not_ready";
            return false;
        }
        const auto* api = resolve_api();
        if (!api) {
            last_poll_detail_ = installed() ? "abi_unavailable" : "dll_not_loaded";
            return false;
        }
        if (!api->acquire || !api->release || !api->generation || !api->submit || !api->poll ||
            !api->cancel || !api->current) {
            last_poll_detail_ = "abi_unavailable";
            return false;
        }
        const auto gen = api->generation();
        last_request_generation_ = gen;
        last_observed_generation_ = gen;
        request_ = Request{sizeof(Request), base, reference, 0, gen, priority, default_timeout_ms};
        if (!request_.generation) {
            last_poll_detail_ = "generation_zero";
            return false;
        }
        pixels_.bytes.resize(512 * 768 * 4);
        pixels_.width = 512;
        pixels_.height = 768;
        pixels_.straight_rgba = true;
        api_ = api;
        deadline_ = started_at_ + std::chrono::milliseconds{request_.timeout_ms};
        owner_ = api_->acquire();
        if (!owner_) {
            last_poll_detail_ = "acquire_failed";
            reset();
            return false;
        }
        ticket_ = api_->submit(owner_, &request_, &revision_);
        if (ticket_ && revision_) {
            last_poll_detail_ = "pending";
            return true;
        }
        last_observed_generation_ = api_->generation();
        last_poll_detail_ = "submit_rejected";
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
        const auto now = Clock::now();
        last_elapsed_ms_ = started_at_ == Clock::time_point{}
            ? 0 : std::chrono::duration_cast<std::chrono::milliseconds>(now - started_at_).count();
        if (!ticket_ || !api_) {
            last_poll_detail_ = "no_ticket";
            return State::stale;
        }
        ++poll_count_;
        const auto cur_gen = api_->generation();
        last_observed_generation_ = cur_gen;
        if (cur_gen != request_.generation) {
            last_poll_detail_ = "gen_changed";
            return State::stale;
        }
        if (now >= deadline_) {
            const auto outcome = classify_poll(true, request_.generation, cur_gen, true, Result::pending, current());
            last_poll_detail_ = outcome.detail;
            return outcome.state;
        }
        const auto result = api_->poll(owner_, ticket_, reinterpret_cast<std::uint8_t*>(pixels_.bytes.data()),
                                       static_cast<std::uint32_t>(pixels_.bytes.size()));
        if (result == Result::pending) {
            last_poll_detail_ = "pending";
            return State::pending;
        }
        if (result == Result::ready) {
            ticket_ = 0;
            last_poll_detail_ = "ready";
            out = std::move(pixels_);
            return State::ready;
        }
        const auto post_gen = api_->generation();
        last_observed_generation_ = post_gen;
        const bool is_cur = (result == Result::cancelled || result == Result::failed) ? current() : false;
        const auto outcome = classify_poll(true, request_.generation, cur_gen, false, result, is_cur,
                                           post_gen != request_.generation);
        last_poll_detail_ = outcome.detail;
        return outcome.state;
    }

    [[nodiscard]] bool current() const {
        return api_ && revision_ && api_->current(&request_, revision_);
    }

    // Called by the main pump on completion and teardown, never from a worker or DLL detach.
    // Preserves last_poll_detail_/poll_count_/last_elapsed_ms_ for post-reset diagnostic logging.
    void reset() noexcept {
        if (ticket_) api_->cancel(owner_, ticket_);
        if (owner_) api_->release(owner_);
        api_ = nullptr;
        owner_ = ticket_ = revision_ = 0;
        pixels_ = {};
    }

private:
#if !defined(SYNTH_WITH_F4SE) && !defined(SYNTH_WITH_F4SEVR)
    static Query& query_override_() noexcept {
        static Query fn = nullptr;
        return fn;
    }
#endif

    [[nodiscard]] static const Interface* resolve_api() noexcept {
#if !defined(SYNTH_WITH_F4SE) && !defined(SYNTH_WITH_F4SEVR)
        if (const auto override_fn = query_override_()) {
            const auto* api = override_fn(3);
            if (!api || api->size < sizeof(Interface) || api->version != 3) return nullptr;
            return api;
        }
#endif
        const auto module = GetModuleHandleW(L"Afterglow.dll");
        if (!module) return nullptr;
        const auto query = std::bit_cast<Query>(GetProcAddress(module, "Afterglow_QueryV3"));
        const auto* api = query ? query(3) : nullptr;
        if (!api || api->size < sizeof(Interface) || api->version != 3) return nullptr;
        return api;
    }

    const Interface* api_{};
    Request request_{};
    Id owner_{}, ticket_{}, revision_{};
    Clock::time_point started_at_{};
    Clock::time_point deadline_{};
    const char* last_poll_detail_{"none"};
    std::uint64_t poll_count_{};
    std::int64_t last_elapsed_ms_{};
    Id last_request_generation_{};
    Id last_observed_generation_{};
    media_capture::CapturedPixels pixels_;
};

}  // namespace synth::client
