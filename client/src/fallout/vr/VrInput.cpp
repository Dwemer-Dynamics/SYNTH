// Poll [VRInput] controller buttons through the game's OpenVR runtime. Never load, initialize or shut it down.
#include "fallout/vr/VrInput.h"

#include <Windows.h>
#include <spdlog/spdlog.h>

#include <algorithm>
#include <array>
#include <bit>
#include <cctype>
#include <chrono>
#include <mutex>
#include <utility>
#include <vector>

namespace synth::adapters {

namespace {
// Windows x64 prefix of Valve openvr_capi.h, VR_IVRSystem_FnTable for IVRSystem_019, in SDK order, as in
// VrDashboard.cpp. Never call an untyped member or a different interface version. See THIRD_PARTY_NOTICES.md.
using Index = std::uint32_t;
using Unused = void (*)();
struct State {
    std::uint32_t packet;
    std::uint64_t pressed, touched;
    float axes[5][2];
};
static_assert(sizeof(State) == 64 && sizeof(void*) == 8);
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
    Unused GetControllerStateWithPose;
    Unused TriggerHapticPulse;
    Unused GetButtonIdNameFromEnum;
    Unused GetControllerAxisTypeNameFromEnum;
    bool (*IsInputAvailable)();
    bool (*IsSteamVRDrawingControllers)();
    bool (*ShouldApplicationPause)();
};

// ETrackedDeviceProperty, ETrackedControllerRole, ETrackedDeviceClass and EVRButtonId values.
constexpr int MODEL_NUMBER = 1001, CONTAINS_PROXIMITY_SENSOR = 1025, SUPPORTED_BUTTONS = 3001, CONTROLLER_TYPE = 7000;
constexpr int LEFT_ROLE = 1, RIGHT_ROLE = 2, CONTROLLER_CLASS = 2;
constexpr Index HEADSET = 0;
constexpr std::uint64_t GRIP = std::uint64_t{1} << 2, PROXIMITY = std::uint64_t{1} << 31;
// [VRInput] button 1-5: A, B (ApplicationMenu on Vive and WMR), Grip, Trigger (Axis1), Stick (Axis0 click).
constexpr std::array<std::uint64_t, 6> BUTTON_MASKS{
    0, std::uint64_t{1} << 7, std::uint64_t{1} << 1, GRIP, std::uint64_t{1} << 33, std::uint64_t{1} << 32};
constexpr std::array<const char*, VrInput::action_count> ACTION_NAMES{
    "PushToTalk", "Cancel", "Halt", "ContinueSpeaking", "Confirm", "Decline"};

struct Runtime {
    const System019* system{};
    std::uint32_t token{};
};

// Borrow only the game's initialized runtime. Re-resolve on each sample across runtime changes.
Runtime runtime() noexcept {
    const auto module = GetModuleHandleW(L"openvr_api.dll");
    if (!module) return {};
    using Interface = const System019* (__cdecl*)(const char*, int*);
    using Token = std::uint32_t (__cdecl*)();
    const auto query = std::bit_cast<Interface>(GetProcAddress(module, "VR_GetGenericInterface"));
    const auto token = std::bit_cast<Token>(GetProcAddress(module, "VR_GetInitToken"));
    if (!query || !token) return {};
    const auto generation = token();
    int error = -1;
    const auto* system = generation ? query("FnTable:IVRSystem_019", &error) : nullptr;
    if (!system || error || !system->IsInputAvailable || !system->IsSteamVRDrawingControllers ||
        !system->ShouldApplicationPause || !system->GetTrackedDeviceIndexForControllerRole ||
        !system->GetControllerRoleForTrackedDeviceIndex || !system->GetTrackedDeviceClass ||
        !system->IsTrackedDeviceConnected || !system->GetBoolTrackedDeviceProperty ||
        !system->GetUint64TrackedDeviceProperty || !system->GetStringTrackedDeviceProperty ||
        !system->GetControllerState) return {};
    return {system, generation};
}

std::string text_property(const System019& system, Index device, int property) {
    std::array<char, 128> value{};
    int error = -1;
    const auto length = system.GetStringTrackedDeviceProperty(device, property, value.data(),
        static_cast<std::uint32_t>(value.size()), &error);
    return error || !length || length > value.size() ? std::string{} : std::string{value.data()};
}

// Controller family, only for log and README button names.
enum class Family : unsigned char { unknown, index, touch, vive, wmr };

Family family_of(const System019& system, Index device) {
    auto type = text_property(system, device, CONTROLLER_TYPE);
    if (type.empty()) type = text_property(system, device, MODEL_NUMBER);
    for (auto& character : type) character = static_cast<char>(std::tolower(static_cast<unsigned char>(character)));
    if (type.contains("knuckles") || type.contains("index")) return Family::index;
    if (type.contains("oculus") || type.contains("touch") || type.contains("miramar")) return Family::touch;
    if (type.contains("holographic") || type.contains("windowsmr") || type.contains("mixed reality")) return Family::wmr;
    if (type.contains("vive")) return Family::vive;
    return Family::unknown;
}

const char* family_name(Family family) {
    constexpr std::array NAMES{"unknown", "Index", "Touch", "Vive", "WMR"};
    return NAMES[static_cast<std::size_t>(family)];
}

const char* button_name(Family family, std::uint32_t button) {
    constexpr std::array<std::array<const char*, 6>, 5> NAMES{{
        {"", "A", "B or Menu", "Grip", "Trigger", "Stick or trackpad click"},
        {"", "A", "B", "Grip", "Trigger", "Thumbstick or trackpad click"},
        {"", "A or X", "B or Y", "Grip", "Trigger", "Thumbstick click"},
        {"", "none", "Menu", "Grip", "Trigger", "Trackpad click"},
        {"", "none", "Menu", "Grip", "Trigger", "Touchpad click"},
    }};
    return NAMES[static_cast<std::size_t>(family)][button < 6 ? button : 0];
}

std::string binding_text(std::uint32_t code) {
    constexpr std::array BUTTONS{"", "A", "B", "Grip", "Trigger", "Stick"};
    const auto button = code & 0xFFU;
    return std::string{code & config::VrInputConfig::chord_bit ? "Grip+" : ""} +
        ((code >> 8 & 0xFFU) == 1 ? "Left" : "Right") + BUTTONS[button < 6 ? button : 0];
}

struct TalkChannel {
    std::mutex mutex;
    VrTalkStatus status;
    std::vector<std::function<void(const VrTalkStatus&)>> listeners;
};

TalkChannel& talk_channel() {
    static TalkChannel channel;
    return channel;
}
}  // namespace

VrInput::Frame VrInput::sample(const config::VrInputConfig& bindings, bool read_proximity, Clock::time_point now) {
    using namespace std::chrono_literals;
    constexpr auto PTT = static_cast<std::size_t>(VrAction::push_to_talk);
    Frame frame;
    const std::array<std::uint32_t, action_count> wanted{bindings.push_to_talk, bindings.cancel, bindings.halt,
        bindings.continue_speaking, bindings.confirm, bindings.decline};
    // Nothing to read: skip the runtime lookup entirely.
    if (!read_proximity && std::ranges::all_of(wanted, [](auto code) { return code == 0; })) {
        frame.talk_lost = down_[PTT];
        reset();
        bound_ = wanted;
        removed_ = false;
        worn_samples_ = 0;
        last_ = now;
        return frame;
    }
    // A skipped game update cannot count as an unbroken hold. Neither can a rebind or a runtime change.
    const bool stalled = last_ != Clock::time_point{} && (now < last_ || now - last_ >= 1s);
    last_ = now;
    const auto [system, token] = runtime();
    const bool usable = system && system->IsInputAvailable() && !system->IsSteamVRDrawingControllers() &&
        !system->ShouldApplicationPause();
    std::array<Index, 2> devices{};
    std::array<std::uint64_t, 2> pressed{};
    std::array<Family, 2> families{};
    if (usable) {
        for (std::size_t hand = 0; hand < 2; ++hand) {
            const int role = hand ? RIGHT_ROLE : LEFT_ROLE;
            const auto device = system->GetTrackedDeviceIndexForControllerRole(role);
            State state{};
            if (!device || device >= 64 || !system->IsTrackedDeviceConnected(device) ||
                system->GetTrackedDeviceClass(device) != CONTROLLER_CLASS ||
                system->GetControllerRoleForTrackedDeviceIndex(device) != role ||
                !system->GetControllerState(device, &state, sizeof(state))) continue;
            devices[hand] = device;
            pressed[hand] = state.pressed;
        }
    }
    const bool changed = wanted != bound_ || token != token_ || (usable && devices != devices_);
    if (stalled || changed || !usable) {
        frame.talk_lost = down_[PTT];
        down_ = {};
        armed_ = {};
    }
    if (changed && usable) {
        for (std::size_t hand = 0; hand < 2; ++hand) {
            if (devices[hand]) families[hand] = family_of(*system, devices[hand]);
        }
        spdlog::info("SYNTHVR input: left controller {}, right controller {}",
            devices[0] ? family_name(families[0]) : "absent", devices[1] ? family_name(families[1]) : "absent");
        for (std::size_t i = 0; i < action_count; ++i) {
            if (!wanted[i]) continue;
            const auto hand = (wanted[i] >> 8 & 0xFFU) == 1 ? 0U : 1U;
            int error = -1;
            const auto supported = devices[hand] ? system->GetUint64TrackedDeviceProperty(devices[hand], SUPPORTED_BUTTONS, &error) : 0;
            const auto mask = BUTTON_MASKS[(wanted[i] & 0xFFU) < 6 ? wanted[i] & 0xFFU : 0] | (wanted[i] & config::VrInputConfig::chord_bit ? GRIP : 0);
            spdlog::info("SYNTHVR input: {} = {} ({}){}", ACTION_NAMES[i], binding_text(wanted[i]),
                button_name(families[hand], wanted[i] & 0xFFU),
                !devices[hand] ? ", controller absent" : error || (supported & mask) != mask ? ", not reported by this controller" : "");
        }
    }
    bound_ = wanted;
    token_ = token;
    if (usable) devices_ = devices;

    // A plain binding yields to a Grip+ binding on the same hand while that grip is held.
    std::array<bool, 2> chorded{};
    for (const auto code : wanted) {
        if (code & config::VrInputConfig::chord_bit) chorded[(code >> 8 & 0xFFU) == 1 ? 0 : 1] = true;
    }
    for (std::size_t i = 0; i < action_count; ++i) {
        const auto code = wanted[i];
        // A duplicate binding is ignored; the first action named for the button keeps it.
        if (!code || !usable || std::find(wanted.begin(), wanted.begin() + static_cast<std::ptrdiff_t>(i), code) !=
            wanted.begin() + static_cast<std::ptrdiff_t>(i)) continue;
        const auto hand = (code >> 8 & 0xFFU) == 1 ? 0U : 1U;
        const auto button = BUTTON_MASKS[(code & 0xFFU) < 6 ? code & 0xFFU : 0];
        const bool grip = (pressed[hand] & GRIP) != 0;
        const bool chord = (code & config::VrInputConfig::chord_bit) != 0;
        bool held = button && (pressed[hand] & button) && (chord ? grip : !(grip && chorded[hand] && button != GRIP));
        if (!armed_[i]) {
            armed_[i] = !held;
            held = false;
        }
        frame.pressed[i] = held && !down_[i];
        frame.held[i] = down_[i] = held;
    }

    // Only a proximity reading can resume capture. Motion alone cannot prove the headset is worn.
    if (!read_proximity || !system) {
        removed_ = false;
        worn_samples_ = 0;
    } else if (now >= next_proximity_) {
        next_proximity_ = now + 100ms;
        int error = -1;
        State state{};
        if (!system->GetBoolTrackedDeviceProperty(HEADSET, CONTAINS_PROXIMITY_SENSOR, &error) || error ||
            !system->GetControllerState(HEADSET, &state, sizeof(state))) {
            worn_samples_ = 0;
        } else if (!(state.pressed & PROXIMITY)) {
            removed_ = true;
            worn_samples_ = 0;
        } else if (removed_ && ++worn_samples_ >= 3) {
            removed_ = false;
        }
    }
    frame.headset_removed = removed_;
    return frame;
}

void VrInput::reset() noexcept {
    down_ = {};
    armed_ = {};
}

VrHand VrInput::talk_hand() const noexcept {
    const auto code = bound_[static_cast<std::size_t>(VrAction::push_to_talk)];
    if (!down_[static_cast<std::size_t>(VrAction::push_to_talk)] || !code) return VrHand::none;
    return (code >> 8 & 0xFFU) == 1 ? VrHand::left : VrHand::right;
}

const VrTalkStatus& VrInput::talk_status() noexcept {
    return talk_channel().status;
}

void VrInput::publish(VrTalkState state, VrHand hand, std::string_view listener) {
    auto& channel = talk_channel();
    std::vector<std::function<void(const VrTalkStatus&)>> listeners;
    VrTalkStatus status;
    {
        std::scoped_lock lock{channel.mutex};
        // Sent and cancelled describe the take that just ended, so they keep its hand and listener.
        const bool ended = state == VrTalkState::sent || state == VrTalkState::cancelled;
        if (ended && channel.status.state != VrTalkState::recording) return;
        if (ended) {
            hand = channel.status.hand;
            listener = channel.status.listener;
        }
        if (channel.status.state == state && channel.status.hand == hand && channel.status.listener == listener) return;
        channel.status = {state, hand, std::string{listener}, channel.status.revision + 1};
        status = channel.status;
        listeners = channel.listeners;
    }
    for (const auto& notify : listeners) notify(status);
}

void VrInput::subscribe(std::function<void(const VrTalkStatus&)> listener) {
    auto& channel = talk_channel();
    std::scoped_lock lock{channel.mutex};
    channel.listeners.push_back(std::move(listener));
}

}  // namespace synth::adapters
