// Own the nonmodal VR HUD picker and its mutually exclusive input sources.
#include "fallout/vr/VrDashboard.h"

#include <Windows.h>

#include <array>
#include <bit>
#include <utility>

namespace synth::adapters {

namespace {
// Windows x64 prefix of Valve openvr_capi.h, VR_IVRSystem_FnTable for IVRSystem_019.
// Preserve named entries in SDK order. Never call an untyped member or a different
// interface version. See THIRD_PARTY_NOTICES.md for the Valve license.
using Index = std::uint32_t;
using Unused = void (*)();
struct State {
    std::uint32_t packet;
    std::uint64_t pressed, touched;
    float axes[5][2];
};
struct Pose {
    float transform[3][4], velocity[3], angularVelocity[3];
    int tracking;
    bool valid, connected;
};
static_assert(sizeof(State) == 64 && sizeof(Pose) == 80 && sizeof(void*) == 8);
struct System019 {
    Unused GetRecommendedRenderTargetSize;
    Unused GetProjectionMatrix;
    Unused GetProjectionRaw;
    Unused ComputeDistortion;
    Unused GetEyeToHeadTransform;
    Unused GetTimeSinceLastVsync;
    Unused GetD3D9AdapterIndex;
    Unused GetDXGIOutputInfo;
    Unused GetOutputDevice;
    Unused IsDisplayOnDesktop;
    Unused SetDisplayVisibility;
    Unused GetDeviceToAbsoluteTrackingPose;
    Unused ResetSeatedZeroPose;
    Unused GetSeatedZeroPoseToStandingAbsoluteTrackingPose;
    Unused GetRawZeroPoseToStandingAbsoluteTrackingPose;
    Unused GetSortedTrackedDeviceIndicesOfClass;
    Unused GetTrackedDeviceActivityLevel;
    Unused ApplyTransform;
    Index (*GetTrackedDeviceIndexForControllerRole)(int);
    int (*GetControllerRoleForTrackedDeviceIndex)(Index);
    int (*GetTrackedDeviceClass)(Index);
    bool (*IsTrackedDeviceConnected)(Index);
    Unused GetBoolTrackedDeviceProperty;
    Unused GetFloatTrackedDeviceProperty;
    Unused GetInt32TrackedDeviceProperty;
    std::uint64_t (*GetUint64TrackedDeviceProperty)(Index, int, int*);
    Unused GetMatrix34TrackedDeviceProperty;
    Unused GetArrayTrackedDeviceProperty;
    Unused GetStringTrackedDeviceProperty;
    Unused GetPropErrorNameFromEnum;
    Unused PollNextEvent;
    Unused PollNextEventWithPose;
    Unused GetEventTypeNameFromEnum;
    Unused GetHiddenAreaMesh;
    Unused GetControllerState;
    bool (*GetControllerStateWithPose)(int, Index, State*, std::uint32_t, Pose*);
    Unused TriggerHapticPulse;
    Unused GetButtonIdNameFromEnum;
    Unused GetControllerAxisTypeNameFromEnum;
    bool (*IsInputAvailable)();
    bool (*IsSteamVRDrawingControllers)();
    bool (*ShouldApplicationPause)();
};

// Borrow only the game's initialized runtime. Never load, initialize, shut down
// or drain events from OpenVR. Re-resolve on each sample across runtime changes.
VrDashboard::Controller readController(std::uint32_t argButton) noexcept {
    if (!argButton || argButton > 4) return {};
    const auto module = GetModuleHandleW(L"openvr_api.dll");
    if (!module) return {};
    using Interface = const System019* (__cdecl*)(const char*, int*);
    using Token = std::uint32_t (__cdecl*)();
    const auto query = std::bit_cast<Interface>(GetProcAddress(module, "VR_GetGenericInterface"));
    const auto token = std::bit_cast<Token>(GetProcAddress(module, "VR_GetInitToken"));
    if (!query || !token) return {};
    const auto generation = token();
    if (!generation) return {};
    int error = -1;
    const auto* system = query("FnTable:IVRSystem_019", &error);
    if (!system || error || !system->IsInputAvailable || !system->IsSteamVRDrawingControllers ||
        !system->ShouldApplicationPause) return {};
    if (!system->IsInputAvailable() || system->IsSteamVRDrawingControllers() ||
        system->ShouldApplicationPause()) return {0, 0, false, true};
    if (!system->GetTrackedDeviceIndexForControllerRole || !system->GetControllerRoleForTrackedDeviceIndex ||
        !system->GetTrackedDeviceClass || !system->IsTrackedDeviceConnected ||
        !system->GetUint64TrackedDeviceProperty || !system->GetControllerStateWithPose) return {};

    // OpenVR logical roles and button IDs, never hardware-specific scan codes.
    const int role = argButton % 2 ? 1 : 2;  // Left or right.
    const auto device = system->GetTrackedDeviceIndexForControllerRole(role);
    if (!device || device >= 64 || !system->IsTrackedDeviceConnected(device) ||
        system->GetTrackedDeviceClass(device) != 2 || system->GetControllerRoleForTrackedDeviceIndex(device) != role)
        return {};
    const auto mask = std::uint64_t{1} << (argButton <= 2 ? 7 : 2);  // A or Grip.
    constexpr int SUPPORTED_BUTTONS = 3001;
    const auto supported = system->GetUint64TrackedDeviceProperty(device, SUPPORTED_BUTTONS, &error);
    if (error || !(supported & mask)) return {};
    State state{};
    Pose pose{};
    constexpr int STANDING = 1;
    constexpr int RUNNING_OK = 200;
    if (!system->GetControllerStateWithPose(STANDING, device, &state, sizeof(state), &pose) ||
        !pose.valid || !pose.connected || pose.tracking != RUNNING_OK || token() != generation) return {};
    if (state.pressed & ~mask) return {};  // Ignore chords without blocking keyboard fallback.
    return {generation, device, (state.pressed & mask) != 0};
}
}  // namespace

// Only one device owns a pending tap, hold or selection. Neither a lost sample
// nor a newly assigned hand may provide the release edge of an old gesture.
VrDashboard::Result VrDashboard::sample(std::uint32_t argKeyboard, bool argKeyDown,
                                        std::uint32_t argButton, Clock::time_point argNow) noexcept {
    const auto pad = readController(argButton);
    // Tracking changes invalidate motion gestures without stealing an unrelated keyboard tap.
    if ((motionOwner_ || pad.down) && (pad.token != previous_.token || pad.device != previous_.device)) reset();
    previous_ = pad;
    const bool busy = gesture_.pending() || browsing_;
    if (pad.blocked || (pad.down && argKeyDown) ||
        (busy && (motionOwner_ ? argKeyDown : pad.down))) {
        reset();
        return {};
    }
    if (!busy) motionOwner_ = pad.down;
    // Low bytes identify the physical and translated keyboard binding.
    // A button alone is a valid binding even with keyboard input disabled.
    return poll(argKeyboard | (argButton << 24), argKeyDown || pad.down, argNow);
}

// Discard both the pending gesture and the selection on interruption.
void VrDashboard::reset() noexcept {
    motionOwner_ = false;
    gesture_.reset();
    armed_ = false;
    wasDown_ = false;
    browsing_ = false;
    index_ = 0;
}

// A skipped game update cannot count as uninterrupted input.
void VrDashboard::finishFrame() noexcept {
    if (!std::exchange(sampled_, false)) reset();
}

// Require a neutral sample after any interruption, including a held key across a load.
VrDashboard::Result VrDashboard::poll(std::uint32_t argBinding, bool argDown, Clock::time_point argNow) noexcept {
    struct Route { std::optional<Page> page; std::string_view label; Local local{Local::none}; };
    static constexpr std::array ROUTES{
        Route{Page::settings, "Settings"}, Route{Page::models, "Models"},
        Route{Page::profiles, "Profiles"}, Route{Page::npcs, "NPCs"},
        Route{Page::narrators, "Narrators"}, Route{Page::prompts, "Prompts"},
        Route{Page::life, "Background Life"}, Route{Page::life_history, "Life history"},
        Route{Page::plugins, "Plugins"}, Route{Page::home, "Home"},
        Route{{}, "Chat status", Local::chat}, Route{{}, "Refresh server status", Local::refresh}};

    sampled_ = true;
    if (!argBinding || argBinding != binding_ || argNow < last_ || argNow - last_ >= std::chrono::seconds{1} ||
        (browsing_ && argNow >= expires_)) {
        reset();
        binding_ = argBinding;
    }
    last_ = argNow;
    if (!armed_) {
        armed_ = argBinding && !argDown;
        return {};
    }

    // PressGesture checks holds only while down. Check the release timestamp before
    // consuming the up edge so a hold crossing the threshold between frames wins.
    const bool released = wasDown_ && !argDown;
    wasDown_ = argDown;
    auto event = gesture_.update(argDown || released, argNow);
    if (released) {
        const auto releaseEvent = gesture_.update(false, argNow);
        if (event == input::PressGestureEvent::none) event = releaseEvent;
    }
    if (event == input::PressGestureEvent::none) return {};
    if (event == input::PressGestureEvent::double_tap) {
        reset();
        armed_ = true;  // The second release already provided a neutral sample.
        return {};
    }
    if (!browsing_ && event == input::PressGestureEvent::tap) {
        if (motionOwner_) return {{}, {}, Local::chat};
        return {Page::home, {}};
    }
    if (browsing_ && event == input::PressGestureEvent::hold) {
        const auto route = ROUTES[index_];
        reset();
        armed_ = !argDown;
        return {route.page, {}, route.local};
    }
    if (browsing_) index_ = (index_ + 1) % ROUTES.size();
    else if (motionOwner_) index_ = ROUTES.size() - 2;  // HUD first in the headset.
    browsing_ = true;
    expires_ = argNow + std::chrono::seconds{10};
    return {{}, ROUTES[index_].label, ROUTES[index_].local};
}

}  // namespace synth::adapters
