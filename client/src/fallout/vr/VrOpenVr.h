// Borrow the game's loaded OpenVR runtime for controller haptics and the wrist display.
#pragma once

#include <Windows.h>

#include <bit>
#include <cstddef>
#include <cstdint>

namespace synth::adapters::openvr {

// Windows x64 prefix of Valve openvr_capi.h, VR_IVRSystem_FnTable for IVRSystem_019, shared by every
// SYNTHVR OpenVR reader. Only the entries they call are typed. Preserve named entries in SDK order. Never call an untyped member or a different interface version. See THIRD_PARTY_NOTICES.md
// for the Valve license.
using Index = std::uint32_t;
using Unused = void (*)();
struct Pose {
    float transform[3][4], velocity[3], angularVelocity[3];
    int tracking;
    bool valid, connected;
};
struct State {
    std::uint32_t packet;
    std::uint64_t pressed, touched;
    float axes[5][2];
};
static_assert(sizeof(Pose) == 80 && sizeof(State) == 64 && sizeof(void*) == 8);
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
    void (*GetDeviceToAbsoluteTrackingPose)(int, float, Pose*, std::uint32_t);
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
    bool (*GetBoolTrackedDeviceProperty)(Index, int, int*);
    Unused GetFloatTrackedDeviceProperty;
    Unused GetInt32TrackedDeviceProperty;
    std::uint64_t (*GetUint64TrackedDeviceProperty)(Index, int, int*);
    Unused GetMatrix34TrackedDeviceProperty;
    Unused GetArrayTrackedDeviceProperty;
    std::uint32_t (*GetStringTrackedDeviceProperty)(Index, int, char*, std::uint32_t, int*);
    Unused GetPropErrorNameFromEnum;
    Unused PollNextEvent;
    Unused PollNextEventWithPose;
    Unused GetEventTypeNameFromEnum;
    Unused GetHiddenAreaMesh;
    bool (*GetControllerState)(Index, State*, std::uint32_t);
    bool (*GetControllerStateWithPose)(int, Index, State*, std::uint32_t, Pose*);
    void (*TriggerHapticPulse)(Index, std::uint32_t, unsigned short);
    Unused GetButtonIdNameFromEnum;
    Unused GetControllerAxisTypeNameFromEnum;
    bool (*IsInputAvailable)();
    bool (*IsSteamVRDrawingControllers)();
    bool (*ShouldApplicationPause)();
};
static_assert(offsetof(System019, GetDeviceToAbsoluteTrackingPose) == 11 * sizeof(void*) &&
              offsetof(System019, GetTrackedDeviceIndexForControllerRole) == 18 * sizeof(void*));

// Windows x64 openvr_capi.h IVROverlay_018 prefix through SetOverlayRaw, with SetOverlayAlpha typed.
using Handle = std::uint64_t;
struct Matrix { float m[3][4]; };
struct Overlay018 {
    Unused FindOverlay;
    int (*CreateOverlay)(char*, char*, Handle*);
    int (*DestroyOverlay)(Handle);
    Unused SetHighQualityOverlay;
    Unused GetHighQualityOverlay;
    Unused GetOverlayKey;
    Unused GetOverlayName;
    Unused SetOverlayName;
    Unused GetOverlayImageData;
    Unused GetOverlayErrorNameFromEnum;
    Unused SetOverlayRenderingPid;
    Unused GetOverlayRenderingPid;
    Unused SetOverlayFlag;
    Unused GetOverlayFlag;
    Unused SetOverlayColor;
    Unused GetOverlayColor;
    int (*SetOverlayAlpha)(Handle, float);
    Unused GetOverlayAlpha;
    Unused SetOverlayTexelAspect;
    Unused GetOverlayTexelAspect;
    Unused SetOverlaySortOrder;
    Unused GetOverlaySortOrder;
    int (*SetOverlayWidthInMeters)(Handle, float);
    Unused GetOverlayWidthInMeters;
    Unused SetOverlayAutoCurveDistanceRangeInMeters;
    Unused GetOverlayAutoCurveDistanceRangeInMeters;
    Unused SetOverlayTextureColorSpace;
    Unused GetOverlayTextureColorSpace;
    Unused SetOverlayTextureBounds;
    Unused GetOverlayTextureBounds;
    Unused GetOverlayRenderModel;
    Unused SetOverlayRenderModel;
    Unused GetOverlayTransformType;
    Unused SetOverlayTransformAbsolute;
    Unused GetOverlayTransformAbsolute;
    int (*SetOverlayTransformTrackedDeviceRelative)(Handle, Index, Matrix*);
    Unused GetOverlayTransformTrackedDeviceRelative;
    Unused SetOverlayTransformTrackedDeviceComponent;
    Unused GetOverlayTransformTrackedDeviceComponent;
    Unused GetOverlayTransformOverlayRelative;
    Unused SetOverlayTransformOverlayRelative;
    int (*ShowOverlay)(Handle);
    int (*HideOverlay)(Handle);
    bool (*IsOverlayVisible)(Handle);
    Unused GetTransformForOverlayCoordinates;
    Unused PollNextOverlayEvent;
    Unused GetOverlayInputMethod;
    Unused SetOverlayInputMethod;
    Unused GetOverlayMouseScale;
    Unused SetOverlayMouseScale;
    Unused ComputeOverlayIntersection;
    Unused IsHoverTargetOverlay;
    Unused GetGamepadFocusOverlay;
    Unused SetGamepadFocusOverlay;
    Unused SetOverlayNeighbor;
    Unused MoveGamepadFocusToNeighbor;
    Unused SetOverlayDualAnalogTransform;
    Unused GetOverlayDualAnalogTransform;
    Unused SetOverlayTexture;
    Unused ClearOverlayTexture;
    int (*SetOverlayRaw)(Handle, void*, Index, Index, Index);
};

constexpr int LEFT_HAND = 1, RIGHT_HAND = 2, STANDING = 1;
constexpr Index HEADSET = 0, INVALID_DEVICE = 0xFFFFFFFFU, MAX_DEVICES = 64;

// The runtime's current init token, or 0 while OpenVR is not running. A changed token
// invalidates every handle created under the old one.
[[nodiscard]] inline Index token() noexcept {
    const auto module = GetModuleHandleW(L"openvr_api.dll");
    if (!module) return 0;
    using Token = Index (__cdecl*)();
    const auto read = std::bit_cast<Token>(GetProcAddress(module, "VR_GetInitToken"));
    return read ? read() : 0;
}

// Never load, initialize, shut down or drain events from OpenVR. Re-resolve on each use.
template <class Table>
[[nodiscard]] const Table* borrow(const char* argName, Index argToken) noexcept {
    const auto module = GetModuleHandleW(L"openvr_api.dll");
    if (!module || !argToken) return nullptr;
    using Query = const Table* (__cdecl*)(const char*, int*);
    const auto query = std::bit_cast<Query>(GetProcAddress(module, "VR_GetGenericInterface"));
    int error = -1;
    const auto* api = query ? query(argName, &error) : nullptr;
    return !error && api && token() == argToken ? api : nullptr;
}

// A connected controller device for the OpenVR logical role, or INVALID_DEVICE.
[[nodiscard]] inline Index controller(const System019& argSystem, int argRole) noexcept {
    if (!argSystem.GetTrackedDeviceIndexForControllerRole || !argSystem.IsTrackedDeviceConnected) return INVALID_DEVICE;
    const auto device = argSystem.GetTrackedDeviceIndexForControllerRole(argRole);
    return device && device < MAX_DEVICES && argSystem.IsTrackedDeviceConnected(device) ? device : INVALID_DEVICE;
}

}  // namespace synth::adapters::openvr
