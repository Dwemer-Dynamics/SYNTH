// Draw the wrist panel through the game's OpenVR overlay interface. Never start a runtime or claim input.
#include "fallout/vr/VrWrist.h"

#include "fallout/commonlib_capture.hpp"
#include "fallout/vr/VrFrik.h"
#include "fallout/vr/VrOpenVr.h"
#include "fallout/vr/WristFace.h"

#include <algorithm>
#include <chrono>
#include <cmath>
#include <optional>
#include <utility>

namespace synth::adapters {

namespace {
using Clock = std::chrono::steady_clock;
using Mode = config::VrWristConfig::Mode;
using Hand = config::VrWristConfig::Hand;

openvr::Handle panel{};
openvr::Index panelToken{};
ULONG_PTR drawing{};
float opacity{};
Clock::time_point nextFrame{}, nextText{};
WristFace lastFace;
bool menusReady{}, menuOpen{};

// Only a player line opens a reply window. A playing line or the timeout closes it.
struct Turn {
    std::string listener;
    bool voice{};
    Clock::time_point expires{};
};
std::optional<Turn> turn;
std::string lastListener;

// Controller local +Y is the outward normal. Require both gaze and wrist rotation.
bool glancing(const float (&argHead)[3][4], const float (&argHand)[3][4]) {
    float distance = 0, gaze = 0, facing = 0;
    for (int i = 0; i < 3; ++i) {
        const auto d = argHead[i][3] - argHand[i][3];
        distance += d * d;
        gaze += d * argHead[i][2];
        facing += d * argHand[i][1];
    }
    const float length = std::sqrt(distance);
    return length > 0.12F && length < 0.95F && gaze > 0.87F * length && facing > 0.45F * length;
}

// The game's own Pip-Boy, the optional body mod's wrist Pip-Boy and loading screens cover the wrist.
// Keep the last menu answer under lock contention.
bool gameMenuOpen() {
    if (vrFrik.wristPipboyOpen()) return true;
    if (!menusReady) return false;
    auto* ui = RE::UI::GetSingleton();
    if (!ui) return true;
    const RE::BSFixedString pipboy{RE::PipboyMenu::MENU_NAME};
    const RE::BSFixedString loading{RE::LoadingMenu::MENU_NAME};
    const commonlib::TryReadLock lock{RE::UI::GetMenuMapRWLock()};
    if (!lock.owns_lock()) return menuOpen;
    const auto open = [&](const RE::BSFixedString& argName) {
        const auto it = ui->menuMap.find(argName);
        const auto* menu = it != ui->menuMap.end() ? it->second.menu.get() : nullptr;
        return menu && menu->OnStack();
    };
    menuOpen = open(pipboy) || open(loading);
    return menuOpen;
}

// Never operate on a handle from an earlier OpenVR runtime.
void hidePanel() noexcept {
    if (panel) {
        if (const auto* overlay = openvr::borrow<openvr::Overlay018>("FnTable:IVROverlay_018", panelToken)) {
            overlay->HideOverlay(panel);
            overlay->DestroyOverlay(panel);
        }
        panel = 0;
    }
    if (drawing) {
        Gdiplus::GdiplusShutdown(drawing);
        drawing = 0;
    }
    lastFace = {};
    nextText = {};
    opacity = 0;
}

WristFace snapshot(const VrWrist::Talk& argTalk) {
    WristFace face;
    face.online = argTalk.online;
    face.level = static_cast<int>(std::min<std::uint32_t>(24, argTalk.peak / 600));
    if (!argTalk.online) {
        face.state = "Unavailable";
    } else if (argTalk.recording) {
        face.state = "Recording";
        if (!argTalk.listener.empty()) lastListener = argTalk.listener;
    } else if (!argTalk.speaker.empty()) {
        face.state = "Speaking";
        face.caption = L"N O W   P L A Y I N G";
        face.listener = argTalk.speaker;
        turn.reset();
        return face;
    } else if (turn) {
        // The server transcribes and answers a voice line in one request, so voice turns stay Transcribing.
        face.state = turn->voice ? "Transcribing" : "Waiting";
        face.caption = L"R E P L Y   F R O M";
        face.listener = turn->listener.empty() ? "NPC" : turn->listener;
        return face;
    } else if (argTalk.replies) {
        face.state = "Thinking";
    } else if (argTalk.paused) {
        face.state = "Paused";
    } else {
        face.state = !argTalk.open_mic ? "Open mic off" : argTalk.muted ? "Muted" : "Listening";
    }
    face.listener = lastListener.empty() ? "No listener" : lastListener;
    return face;
}
}  // namespace

void VrWrist::check_support() {
    const REL::Offset2ID mappings{};
    // Menu map, read lock and string lookup/release in the VR SDK.
    const auto mapped = [&](std::uint64_t id) {
        return std::ranges::any_of(mappings, [id](const auto& row) { return row.id == id && row.offset; });
    };
    menusReady = mapped(578487) && mapped(1372435) && mapped(507142) && mapped(1204430);
}

void VrWrist::sent(std::string argListener, bool argVoice) {
    if (!argListener.empty()) lastListener = argListener;
    turn = Turn{std::move(argListener), argVoice, Clock::now() + std::chrono::seconds{45}};
}

void VrWrist::cancel() noexcept {
    turn.reset();
}

void VrWrist::hide() noexcept {
    hidePanel();
    menuOpen = false;
}

void VrWrist::poll(const config::VrWristConfig& argConfig, bool argLeftHanded, bool argHidden, TalkSource argTalk) {
    const auto now = Clock::now();
    if (now < nextFrame) return;
    nextFrame = now + std::chrono::milliseconds{30};
    if (turn && now >= turn->expires) turn.reset();
    DWORD process{};
    const auto window = GetForegroundWindow();
    if (argConfig.mode == Mode::off || argHidden || !window || !GetWindowThreadProcessId(window, &process) ||
        process != GetCurrentProcessId() || gameMenuOpen()) {
        hidePanel();
        return;
    }
    const auto failed = [&] {
        hidePanel();
        nextFrame = now + std::chrono::seconds{5};
    };
    const auto token = openvr::token();
    if (panel && token != panelToken) panel = 0;  // The old runtime already released it.
    const auto* system = openvr::borrow<openvr::System019>("FnTable:IVRSystem_019", token);
    const auto* overlay = openvr::borrow<openvr::Overlay018>("FnTable:IVROverlay_018", token);
    if (!system || !overlay || !system->GetDeviceToAbsoluteTrackingPose || !system->ShouldApplicationPause ||
        !overlay->CreateOverlay || !overlay->DestroyOverlay || !overlay->SetOverlayAlpha ||
        !overlay->SetOverlayWidthInMeters || !overlay->SetOverlayTransformTrackedDeviceRelative ||
        !overlay->ShowOverlay || !overlay->HideOverlay || !overlay->SetOverlayRaw) {
        failed();
        return;
    }
    // The VR system dashboard or an overlay has focus.
    if (system->ShouldApplicationPause()) {
        hidePanel();
        return;
    }
    const bool right = argConfig.hand == Hand::right || (argConfig.hand == Hand::non_dominant && argLeftHanded);
    const auto device = openvr::controller(*system, right ? openvr::RIGHT_HAND : openvr::LEFT_HAND);
    openvr::Pose poses[openvr::MAX_DEVICES]{};
    system->GetDeviceToAbsoluteTrackingPose(openvr::STANDING, 0.0F, poses, openvr::MAX_DEVICES);
    const auto& head = poses[openvr::HEADSET];
    if (device == openvr::INVALID_DEVICE || !poses[device].connected || !poses[device].valid || !head.valid) {
        hidePanel();
        return;
    }
    const bool visible = argConfig.mode == Mode::always || glancing(head.transform, poses[device].transform);
    opacity = std::clamp(opacity + (visible ? 0.2F : -0.2F), 0.0F, 1.0F);
    if (!opacity) {
        hidePanel();
        return;
    }
    if (!panel) {
        Gdiplus::GdiplusStartupInput init;
        char key[] = "synth.vr.wrist";
        char name[] = "SYNTH Wrist";
        openvr::Handle created{};
        if ((!drawing && Gdiplus::GdiplusStartup(&drawing, &init, nullptr) != Gdiplus::Ok) ||
            overlay->CreateOverlay(key, name, &created) || !created) {
            failed();
            return;
        }
        panel = created;
        panelToken = token;
        if (overlay->SetOverlayWidthInMeters(panel, 0.145F)) {
            failed();
            return;
        }
    }
    if (now >= nextText) {
        nextText = now + std::chrono::milliseconds{250};
        auto face = snapshot(argTalk());
        if (face != lastFace) {
            auto pixels = face.draw();
            if (pixels.empty() || overlay->SetOverlayRaw(panel, pixels.data(), WristFace::WIDTH, WristFace::HEIGHT, 4)) {
                failed();
                return;
            }
            lastFace = std::move(face);
        }
    }
    // Offset towards the forearm and away from controller-mounted meters.
    openvr::Matrix transform{{{1, 0, 0, 0}, {0, 0, 1, 0.062F}, {0, -1, 0, 0.13F}}};
    if (overlay->SetOverlayTransformTrackedDeviceRelative(panel, device, &transform) ||
        overlay->SetOverlayAlpha(panel, opacity) || overlay->ShowOverlay(panel)) {
        failed();
    }
}

}  // namespace synth::adapters
