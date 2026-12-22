// Experimental VR gestures, ported from CHIM 4's VR motion detector. Completed motions become one silent line.
#include "fallout/vr/VrGestures.h"

#include "targeting/targeting.hpp"

#include <Windows.h>

#include <algorithm>
#include <array>
#include <bit>
#include <cmath>
#include <cstddef>

namespace synth::adapters {

namespace {
using Unused = void (*)();
struct Tracked {
    float transform[3][4], velocity[3], angularVelocity[3];
    int tracking;
    bool valid, connected;
};
static_assert(sizeof(Tracked) == 80 && sizeof(void*) == 8);
// Windows x64 openvr_capi.h VR_IVRSystem_FnTable prefix for IVRSystem_019 through
// GetTrackedDeviceIndexForControllerRole. VrDashboard.cpp names every entry; see THIRD_PARTY_NOTICES.md.
struct System019 {
    Unused before[11];
    void (*GetDeviceToAbsoluteTrackingPose)(int, float, Tracked*, std::uint32_t);
    Unused between[6];
    std::uint32_t (*GetTrackedDeviceIndexForControllerRole)(int);
};
static_assert(offsetof(System019, GetDeviceToAbsoluteTrackingPose) == 11 * sizeof(void*) &&
              offsetof(System019, GetTrackedDeviceIndexForControllerRole) == 18 * sizeof(void*));

constexpr int STANDING = 1;
constexpr int RUNNING_OK = 200;
constexpr int LEFT_HAND = 1;
constexpr int RIGHT_HAND = 2;
constexpr std::uint32_t DEVICES = 64;
constexpr float DEGREES = 57.29578F;
constexpr double GREETING_RANGE = 350.0;  // Game units, as CHIM 4.

// Borrow only the game's initialized runtime, as VrDashboard does. Re-resolve on each sample.
const System019* systemApi(std::uint32_t& argToken) noexcept {
    argToken = 0;
    const auto module = GetModuleHandleW(L"openvr_api.dll");
    if (!module) return nullptr;
    using Query = const System019* (__cdecl*)(const char*, int*);
    using Token = std::uint32_t (__cdecl*)();
    const auto query = std::bit_cast<Query>(GetProcAddress(module, "VR_GetGenericInterface"));
    const auto token = std::bit_cast<Token>(GetProcAddress(module, "VR_GetInitToken"));
    if (!query || !token || !(argToken = token())) return nullptr;
    int error = -1;
    const auto* api = query("FnTable:IVRSystem_019", &error);
    if (error || !api || !api->GetDeviceToAbsoluteTrackingPose || !api->GetTrackedDeviceIndexForControllerRole) return nullptr;
    return api;
}

// A wave needs one raised, tracked controller in front of the headset. Lateral travel is in headset space.
void readHand(VrGestures::Pose& argSample, const System019& argSystem, const std::array<Tracked, DEVICES>& argPoses,
              const float (&argHead)[3][4], int argRole) noexcept {
    const auto index = argSystem.GetTrackedDeviceIndexForControllerRole(argRole);
    if (index >= DEVICES || !argPoses[index].valid || !argPoses[index].connected) return;
    const auto& hand = argPoses[index].transform;
    const float x = hand[0][3] - argHead[0][3];
    const float y = hand[1][3] - argHead[1][3];
    const float z = hand[2][3] - argHead[2][3];
    if (y < -0.10F || y > 0.45F || -(x * argHead[0][2] + z * argHead[2][2]) < 0.15F) return;
    argSample.hand = argSample.hand ? -1 : static_cast<int>(index) + 1;
    argSample.handX = x * argHead[0][0] + z * argHead[2][0];
}
}  // namespace

void VrGestures::Motion::restart(const Pose& argPose, double argNow) noexcept {
    origin_ = argPose;
    started_ = true;
    start_ = last_ = argNow;
    steps_ = 0;
    signal_ = Signal::none;
}

VrGestures::Signal VrGestures::Motion::sample(const Pose& argPose, double argNow, bool argAllowHead) noexcept {
    if (!std::isfinite(argPose.pitch + argPose.yaw + argPose.x + argPose.y + argPose.z + argPose.handX)) {
        *this = {};
        return Signal::none;
    }
    if (!started_ || argNow <= last_ || argNow - last_ > 0.15 || argPose.hand != origin_.hand ||
        (steps_ && argNow - start_ > 2.4) ||
        std::hypot(argPose.x - origin_.x, argPose.y - origin_.y, argPose.z - origin_.z) > 0.14F) {
        restart(argPose, argNow);
        return Signal::none;
    }
    last_ = argNow;
    const float pitch = argPose.pitch - origin_.pitch;
    const float yaw = std::remainder(argPose.yaw - origin_.yaw, 360.0F);
    const float lateral = argPose.handX - origin_.handX;
    const bool wave = argPose.hand != 0;
    if (!steps_ && argNow - start_ < 0.18) {
        if (std::abs(pitch) > 4 || std::abs(yaw) > 4 || (wave && std::abs(lateral) > 0.04F)) restart(argPose, argNow);
        return Signal::none;
    }
    if (signal_ == Signal::none) {
        if (wave && std::abs(lateral) >= 0.16F) signal_ = Signal::wave;
        else if (!wave && argAllowHead && pitch <= -13) signal_ = Signal::nod;
        else if (!wave && argAllowHead && std::abs(yaw) >= 16) signal_ = Signal::shake;
        else return Signal::none;
        start_ = argNow;
        sign_ = (wave ? lateral : signal_ == Signal::nod ? pitch : yaw) < 0 ? -1 : 1;
    }
    const bool nod = signal_ == Signal::nod;
    const float displacement = sign_ * (wave ? lateral : nod ? pitch : yaw);
    const float threshold = wave ? 0.16F : nod ? 13.0F : 16.0F;
    if ((!wave && !argAllowHead) || (signal_ != Signal::shake && std::abs(yaw) > 9) || (!nod && std::abs(pitch) > 9) ||
        std::abs(displacement) > threshold * 2.7F) {
        restart(argPose, argNow);
        return Signal::none;
    }
    const bool returning = steps_ % 2 != 0;
    if (returning ? displacement > threshold * 0.25F : displacement < threshold) return Signal::none;
    if (steps_ && (argNow - edge_ < 0.10 || argNow - edge_ > 0.65)) {
        restart(argPose, argNow);
        return Signal::none;
    }
    edge_ = argNow;
    if (++steps_ < 4) return Signal::none;
    const auto result = signal_;
    restart(argPose, argNow);
    return result;
}

void VrGestures::heard(std::uint32_t argSpeaker, Clock::time_point argNow) noexcept {
    if (speaker_ != argSpeaker) motion_ = {};
    speaker_ = argSpeaker;
    replyUntil_ = argNow + std::chrono::seconds{20};
}

VrGestures::Signal VrGestures::sample(const config::VrGesturesConfig& argConfig, bool argBlocked, bool argHandsBusy,
                                      Clock::time_point argNow) noexcept {
    const bool head = argConfig.head_nod_shake && speaker_ && argNow < replyUntil_;
    if (argBlocked || argNow < cooldown_ || (!head && !argConfig.wave)) {
        motion_ = {};
        return Signal::none;
    }
    std::uint32_t token{};
    const auto* system = systemApi(token);
    if (token != token_) {
        token_ = token;
        motion_ = {};
    }
    if (!system) return Signal::none;
    std::array<Tracked, DEVICES> poses{};
    system->GetDeviceToAbsoluteTrackingPose(STANDING, 0.0F, poses.data(), DEVICES);
    const auto& hmd = poses[0];
    if (!hmd.valid || !hmd.connected || hmd.tracking != RUNNING_OK) {
        motion_ = {};
        return Signal::none;
    }
    const auto& headset = hmd.transform;
    Pose sample{std::asin(std::clamp(-headset[1][2], -1.0F, 1.0F)) * DEGREES,
                std::atan2(-headset[0][2], headset[2][2]) * DEGREES, headset[0][3], headset[1][3], headset[2][3]};
    if (argConfig.wave) {
        readHand(sample, *system, poses, headset, LEFT_HAND);
        readHand(sample, *system, poses, headset, RIGHT_HAND);
    }
    // Two raised controllers are ambiguous; a busy hand never waves.
    if (sample.hand && (sample.hand < 0 || argHandsBusy)) {
        motion_ = {};
        return Signal::none;
    }
    return motion_.sample(sample, std::chrono::duration<double>(argNow.time_since_epoch()).count(), head);
}

std::uint32_t VrGestures::recipient(const core::RuntimeSnapshot& argScene, Signal argSignal, Clock::time_point argNow) const {
    if (argSignal == Signal::none) return 0;
    const context::PlaythroughIdentity playthrough{argScene.player().playthrough_id()};
    const auto gaze = targeting::select_vr_hmd_gaze(argScene, playthrough, argNow, targeting::SelectionBounds{GREETING_RANGE},
                                                    targeting::dialogue_actor_available);
    if (!gaze.target) return 0;
    const auto actor = gaze.target->identity().form().form_id();
    return argSignal == Signal::wave || actor == speaker_ ? actor : 0;
}

void VrGestures::sent(Signal argSignal, Clock::time_point argNow) noexcept {
    cooldown_ = argNow + std::chrono::seconds{argSignal == Signal::wave ? 30 : 5};
    speaker_ = 0;
    motion_ = {};
}

void VrGestures::reset() noexcept {
    motion_ = {};
    speaker_ = 0;
    replyUntil_ = cooldown_ = {};
}

std::string_view VrGestures::line(Signal argSignal) noexcept {
    switch (argSignal) {
    case Signal::nod: return "The player silently nods in acknowledgement.";
    case Signal::shake: return "The player silently shakes their head in disagreement.";
    case Signal::wave: return "The player silently waves to you in greeting.";
    case Signal::none: break;
    }
    return {};
}

}  // namespace synth::adapters
