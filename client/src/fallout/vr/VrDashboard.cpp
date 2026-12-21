// Own the nonmodal VR HUD picker and its mutually exclusive input sources.
#include "fallout/vr/VrDashboard.h"

#include "ui/settings_catalog.hpp"

#include <Windows.h>

#include <algorithm>
#include <string>
#include <span>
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

// Windows x64 openvr_capi.h IVROverlay_018 prefix through SetOverlayRaw.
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
    Unused SetOverlayAlpha;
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

// Never operate on an old overlay handle after OpenVR restarts.
const Overlay018* overlayApi(Index argGeneration) noexcept {
    const auto module = GetModuleHandleW(L"openvr_api.dll");
    if (!module || !argGeneration) return nullptr;
    using Query = const Overlay018* (__cdecl*)(const char*, int*);
    using Token = Index (__cdecl*)();
    const auto query = std::bit_cast<Query>(GetProcAddress(module, "VR_GetGenericInterface"));
    const auto token = std::bit_cast<Token>(GetProcAddress(module, "VR_GetInitToken"));
    if (!query || !token || token() != argGeneration) return nullptr;
    int error = -1;
    const auto* api = query("FnTable:IVROverlay_018", &error);
    if (error || !api || token() != argGeneration || !api->CreateOverlay || !api->DestroyOverlay ||
        !api->SetOverlayWidthInMeters || !api->SetOverlayTransformTrackedDeviceRelative ||
        !api->SetOverlayRaw || !api->ShowOverlay || !api->HideOverlay || !api->IsOverlayVisible) return nullptr;
    return api;
}

constexpr std::array SETTINGS{"audience", "mode", "model_slot"};
constexpr std::array AUDIENCES{"normal", "everyone"};
constexpr auto MODES = [] {
    std::array<const char*, ui::chat_modes.size()> values{};
    for (std::size_t i = 0; i < values.size(); ++i) values[i] = ui::chat_modes[i].value;
    return values;
}();
constexpr std::array SLOTS{"1", "2", "3", "4"};

static_assert(SLOTS.size() == ui::llm_models.size());

std::span<const char* const> options(std::size_t argRow) noexcept {
    if (!argRow) return AUDIENCES;
    if (argRow == 1) return MODES;
    return SLOTS;
}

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
    if (!system->GetDeviceToAbsoluteTrackingPose || !system->GetTrackedDeviceIndexForControllerRole ||
        !system->GetControllerRoleForTrackedDeviceIndex || !system->GetTrackedDeviceClass ||
        !system->IsTrackedDeviceConnected || !system->GetUint64TrackedDeviceProperty ||
        !system->GetControllerStateWithPose) return {};

    // Require live headset tracking alongside the selected controller.
    constexpr Index HEADSET = 0;
    constexpr int HEADSET_CLASS = 1;
    constexpr int STANDING = 1;
    constexpr int RUNNING_OK = 200;
    Pose headset{};
    if (!system->IsTrackedDeviceConnected(HEADSET) || system->GetTrackedDeviceClass(HEADSET) != HEADSET_CLASS)
        return {};
    system->GetDeviceToAbsoluteTrackingPose(STANDING, 0.0F, &headset, 1);
    if (!headset.valid || !headset.connected || headset.tracking != RUNNING_OK || token() != generation)
        return {};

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
    if (!system->GetControllerStateWithPose(STANDING, device, &state, sizeof(state), &pose) ||
        !pose.valid || !pose.connected || pose.tracking != RUNNING_OK || token() != generation) return {};
    if (state.pressed & ~mask) return {};  // Ignore chords without blocking keyboard fallback.
    return {generation, device, (state.pressed & mask) != 0};
}
}  // namespace

// Only one device owns a pending tap, hold or selection. Neither a lost sample
// nor a newly assigned hand may provide the release edge of an old gesture.
VrDashboard::Result VrDashboard::sample(std::uint32_t argKeyboard, bool argKeyDown,
                                        std::uint32_t argButton, Clock::time_point argNow, client::PluginSession* argSession) {
    const auto pad = readController(argButton);
    // Tracking changes invalidate motion gestures without stealing an unrelated keyboard tap.
    const bool trackingChanged = pad.token != previous_.token || pad.device != previous_.device;
    const bool dropMotion = trackingChanged && (motionOwner_ || overlay_);
    if (dropMotion || (trackingChanged && pad.down)) reset();
    if (retiredOverlay_) {
        if (pad.token && pad.token != retiredToken_) retiredOverlay_ = 0;
        else retireOverlay();
    }
    previous_ = pad;
    const bool busy = gesture_.pending() || browsing_;
    if (dropMotion || pad.blocked || (!argKeyboard && !pad.token) || (pad.down && argKeyDown) ||
        (busy && (motionOwner_ ? argKeyDown : pad.down))) {
        reset();
        return {};
    }
    if (!busy) motionOwner_ = pad.down;
    // Low bytes identify the physical and translated keyboard binding.
    // A button alone is a valid binding even with keyboard input disabled.
    const auto result = poll(argKeyboard | (argButton << 24), argKeyDown || pad.down, argNow);
    if (!overlay_ && (result.local != Local::panel || !result.label.empty())) return result;
    if (!retiredOverlay_ && argSession && motionOwner_ && pad.token) return updatePanel(*argSession, result.local);
    reset();
    return {{}, {}, Local::unavailable};
}

// Discard both the pending gesture and the selection on interruption.
void VrDashboard::reset() noexcept {
    if (overlay_) {
        retiredOverlay_ = std::exchange(overlay_, 0);
        retiredToken_ = previous_.token;
    }
    retireOverlay();
    discard();
    tapBeforeHold_ = false;
    stage_ = Stage::browse;
    row_ = draft_ = 0;
    motionOwner_ = false;
    gesture_.reset();
    armed_ = false;
    wasDown_ = false;
    browsing_ = false;
    index_ = 0;
}

void VrDashboard::retireOverlay() noexcept {
    // A temporary interface failure must not orphan a visible panel.
    if (retiredOverlay_) {
        if (const auto* api = overlayApi(retiredToken_)) {
            api->HideOverlay(retiredOverlay_);
            constexpr int UNKNOWN_OVERLAY = 10, INVALID_HANDLE = 11;  // EVROverlayError
            const auto result = api->DestroyOverlay(retiredOverlay_);
            if (!result || result == UNKNOWN_OVERLAY || result == INVALID_HANDLE) retiredOverlay_ = 0;
        }
    }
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
        (browsing_ && !overlay_ && argNow >= expires_)) {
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
    // A second press can swallow a pending Back tap. Never interpret it as Apply.
    if (overlay_ && argDown && !wasDown_) tapBeforeHold_ = gesture_.pending();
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
    if (overlay_) return {{}, {}, (tapBeforeHold_ || event == input::PressGestureEvent::tap)
        ? Local::next : Local::select};
    if (!browsing_ && event == input::PressGestureEvent::tap) {
        if (motionOwner_) return {{}, {}, Local::chat};
        return {Page::home, {}};
    }
    if (browsing_ && event == input::PressGestureEvent::hold) {
        if (index_ == ROUTES.size()) return {{}, {}, Local::panel};
        const auto route = ROUTES[index_];
        reset();
        armed_ = !argDown;
        return {route.page, {}, route.local};
    }
    if (browsing_) index_ = (index_ + 1) % (ROUTES.size() + (motionOwner_ ? 1U : 0U));
    else if (motionOwner_) index_ = ROUTES.size() - 2;  // HUD first in the headset.
    browsing_ = true;
    expires_ = argNow + std::chrono::seconds{10};
    if (index_ == ROUTES.size()) return {{}, "Headset controls", Local::panel};
    return {{}, ROUTES[index_].label, ROUTES[index_].local};
}

// The compositor retains this texture between changes. No window, focus grab or event polling.
bool VrDashboard::display(const Controls& argState) {
    const auto* api = overlayApi(previous_.token);
    if (!api) return false;
    const bool opening = !overlay_;
    if (opening) {
        char key[] = "synth.vr.controls";
        char name[] = "SYNTH Controls";
        Handle created{};
        if (api->CreateOverlay(key, name, &created) || !created) return false;
        overlay_ = created;
        Matrix pose{{{1, 0, 0, 0}, {0, 1, 0, -0.10F}, {0, 0, 1, -1.1F}}};
        if (api->SetOverlayWidthInMeters(overlay_, 0.82F) ||
            api->SetOverlayTransformTrackedDeviceRelative(overlay_, 0, &pose)) return false;
    }
    const std::array<std::string, 6> rows{
        std::string{"Audience    "} + (argState.audience_unconfirmed ? "unconfirmed" :
                                        argState.everyone ? "everyone" : "normal"),
        "Chat mode   " + argState.selection.mode,
        "Model slot  " + std::to_string(argState.selection.model_slot) +
                (argState.selection.model_mode.empty() ? "" : " / " + argState.selection.model_mode),
        "Refresh server settings", "Auto Chat replies", "Halt AI actions"};
    std::string text = "SYNTH   /   Server controls\n\n";
    for (std::size_t i = 0; i < rows.size(); ++i)
        text += (i == row_ ? "> " : "  ") + rows[i] + "\n";
    text += "\n";
    if (stage_ == Stage::browse) {
        text += argState.status + "\nTap next  /  Hold select";
    } else {
        text += std::string{stage_ == Stage::edit ? "Draft   " : "Apply   "} + options(row_)[draft_];
        if (row_ == 2) {
            text += std::string{" / "} + ui::llm_models[draft_].label;
            text += "\nApplying a slot clears any named model mode.";
        }
        text += stage_ == Stage::edit ? "\nTap change  /  Hold review" : "\nTap back  /  Hold apply";
    }
    if (phase_ == Phase::halt) {
        text = "Halt AI actions and stop dialogue?\nHold again within 4 seconds / Tap back";
    } else if (recipient_) {
        text = "Auto Chat   /   " + recipient_->display_name + "\n\n";
        if (phase_ == Phase::publishing) text += "Checking recipient...";
        else if (phase_ == Phase::loading) text += "Requesting replies...";
        else if (phase_ == Phase::offer) text += "Hold to suggest two replies\nOne player model call. May cost money.\nTap back";
        else if (phase_ == Phase::choose && draft_ == 2)
            text += "Refresh replies\nOne player model call. May cost money.\nHold to request / Tap next";
        else if (phase_ == Phase::choose && draft_ == 3)
            text += "Replace with clipboard text\nHold to preview / Tap next";
        else {
            const bool edit = !pasted_.empty();
            text += phase_ == Phase::review ? (edit ? "Hold to rewrite with Auto Chat (may cost money)" :
                "Hold to speak these words") : "Reply " + std::to_string(draft_ + 1) + " of 2   /   Hold to review";
            text += phase_ == Phase::review ? "\nTap back\n\n" : "\nTap next\n\n";
            text += edit ? pasted_ : read_->replies.at(draft_);
        }
    }
    text += "\nDouble tap closes and discards drafts";

    constexpr int WIDTH = 920, HEIGHT = 540;
    BITMAPINFO info{};
    info.bmiHeader.biSize = sizeof(BITMAPINFOHEADER);
    info.bmiHeader.biWidth = WIDTH;
    info.bmiHeader.biHeight = -HEIGHT;
    info.bmiHeader.biPlanes = 1;
    info.bmiHeader.biBitCount = 32;
    const auto dc = CreateCompatibleDC(nullptr);
    if (!dc) return false;
    void* pixels{};
    const auto bitmap = CreateDIBSection(dc, &info, DIB_RGB_COLORS, &pixels, nullptr, 0);
    const auto font = CreateFontW(recipient_ ? -23 : -32, 0, 0, 0, FW_MEDIUM, FALSE, FALSE, FALSE, DEFAULT_CHARSET,
                                  OUT_DEFAULT_PRECIS, CLIP_DEFAULT_PRECIS, ANTIALIASED_QUALITY,
                                  FIXED_PITCH, L"Consolas");
    bool uploaded = false;
    if (bitmap && pixels && font && SelectObject(dc, bitmap) && SelectObject(dc, font)) {
        RECT area{26, 18, WIDTH - 26, HEIGHT - 10};
        SetBkMode(dc, TRANSPARENT);
        SetTextColor(dc, RGB(255, 255, 255));
        // Never offer confirmation for a truncated or incorrectly decoded draft.
        const int length = MultiByteToWideChar(CP_UTF8, MB_ERR_INVALID_CHARS, text.data(), static_cast<int>(text.size()), nullptr, 0);
        std::wstring wide(length, L'\0');
        RECT bounds = area;
        const auto flags = DT_LEFT | DT_NOPREFIX | DT_WORDBREAK | DT_EDITCONTROL;
        if (length && MultiByteToWideChar(CP_UTF8, MB_ERR_INVALID_CHARS, text.data(), static_cast<int>(text.size()),
                wide.data(), length) && DrawTextW(dc, wide.data(), length, &bounds, flags | DT_CALCRECT) &&
            bounds.bottom <= area.bottom && bounds.right <= area.right && PatBlt(dc, 0, 0, WIDTH, HEIGHT, BLACKNESS) &&
            DrawTextW(dc, wide.data(), length, &area, flags) && GdiFlush()) {
            // Grayscale RGB is identical in either byte order. Supply opaque alpha.
            auto* data = static_cast<std::uint32_t*>(pixels);
            for (int i = 0; i < WIDTH * HEIGHT; ++i) data[i] |= 0xff000000U;
            uploaded = !api->SetOverlayRaw(overlay_, pixels, WIDTH, HEIGHT, 4);
        }
    }
    DeleteDC(dc);
    if (font) DeleteObject(font);
    if (bitmap) DeleteObject(bitmap);
    return uploaded && (!opening || !api->ShowOverlay(overlay_));
}

void VrDashboard::discard() noexcept {
    if (child_) child_->cancel();
    child_.reset();
    receipt_.reset();
    read_.reset();
    recipient_.reset();
    pasted_.clear();
    phase_ = Phase::idle;
    draft_ = 0;
}

// A fresh ray or gaze must still name the placed actor acknowledged for this exact scene.
VrDashboard::Result VrDashboard::captured(client::PluginSession& session, client::PluginSession::Snapshot scene,
                                           std::string paste) {
    const auto refuse = [&] {
        reset();
        return Result{{}, {}, Local::busy};
    };
    const auto pad = readController(binding_ >> 24);
    if (!pad.token || pad.blocked || pad.token != previous_.token || pad.device != previous_.device) return refuse();
    const auto api = overlayApi(previous_.token);
    const auto controls = session.control_state();
    if (!overlay_ || !api || !api->IsOverlayVisible(overlay_) || !scene || scene->variant() != core::RuntimeVariant::vr ||
        controls.revision != revision_ || controls.audience_unconfirmed || !session.suggestions_allowed() ||
        controls.status != "Server settings confirmed") return refuse();
    const auto pointed = session.prepare_chat_target(scene, false);
    if (!pointed || pointed->nearest_fallback || session.actor_deactivated(*scene, *pointed) ||
        !pointed->runtime_id.empty() || core::runtime_form_id(pointed->form_id) ||
        !pointed->form_id || !pointed->base_form_id || pointed->form_id == 0x14 || pointed->session.is_cancelled() ||
        pointed->session.generation() != scene->generation() || pointed->display_name.empty() ||
        pointed->display_name == "Unknown" || pointed->display_name == "unknown" ||
        pointed->display_name.find_first_of("\r\n\t") != std::string::npos) return refuse();
    const auto& target = recipient_ ? *recipient_ : *pointed;
    const auto& actors = scene->actors();
    const auto& player = scene->player();
    if (target.form_id != pointed->form_id || target.display_name != pointed->display_name ||
        !target.session.same_owner(pointed->session) || player.form_id() != 0x14 || player.origin_plugin() != "Fallout4.esm" ||
        player.playthrough_id() != target.playthrough_id || !player.alive() || player.disabled() || player.in_combat() ||
        std::ranges::count(actors, target.form_id, &core::ActorSnapshot::form_id) != 1) return refuse();
    const auto& actor = *std::ranges::find(actors, target.form_id, &core::ActorSnapshot::form_id);
    const auto from = player.position(), to = actor.position();
    if (!target.matches(actor) || !actor.alive() || actor.disabled() || actor.hostile_to_player() || actor.in_combat() ||
        !(std::hypot(from.x - to.x, from.y - to.y, from.z - to.z) <= 512.0)) return refuse();

    const auto latest = session.suggestion_receipt(target.session);
    if (phase_ == Phase::opening) {
        if (!session.context_observation_ready() || !session.publish_context(scene)) return refuse();
        receipt_ = latest;
        recipient_ = pointed;
        ++opening_;
        phase_ = Phase::publishing;
        deadline_ = last_ + std::chrono::seconds{10};
    } else {
        using Panels = client::MenuPanels<Receipt>;
        if (last_ >= deadline_ || !recipient_ || !latest || latest != receipt_ || !Panels::matches(latest, *scene) ||
            !latest->target || latest->target->first != core::runtime_form_text(target.form_id) ||
            latest->target->second != target.origin_plugin ||
            !Panels::placed(latest, {target.form_id, target.base_form_id, target.origin_plugin, target.base_origin_plugin, {}}))
            return refuse();
        if (phase_ == Phase::settled) {
            if (read_ && read_->replies.size() != 2) return refuse();
            phase_ = read_ ? Phase::choose : Phase::offer;
            draft_ = 0;
            deadline_ = last_ + std::chrono::seconds{45};
            // A hold begun while waiting cannot consent to newly visible wording or cost.
            gesture_.reset();
            armed_ = wasDown_ = tapBeforeHold_ = false;
        } else if (phase_ == Phase::request) {
            auto prior = read_ ? read_->replies : std::vector<std::string>{};
            if (child_) child_->cancel();
            child_.emplace(target.session);
            read_ = std::make_shared<client::PluginSession::SuggestionRead>();
            if (!session.queue_suggestions(receipt_, child_->token(), opening_, ++request_, std::move(prior), read_))
                return refuse();
            phase_ = Phase::loading;
            deadline_ = last_ + std::chrono::seconds{10};
        } else if (phase_ == Phase::paste) {
            if (paste.empty() || paste.size() > 512 || paste.front() == '/' || paste.front() == ' ' ||
                paste.back() == ' ' || std::ranges::any_of(paste, [](unsigned char c) { return c < 32 || c == 127; }))
                return refuse();
            pasted_ = std::move(paste);
            phase_ = Phase::review;
        } else if (phase_ == Phase::send) {
            const bool selected = pasted_.empty();
            auto line = selected ? read_->replies.at(draft_) : pasted_;
            auto retained = target;
            reset();
            return {{}, {}, session.submit_text(std::move(scene), std::move(line), &retained, nullptr, selected)
                ? Local::submitted : Local::busy};
        } else if (phase_ != Phase::review) return refuse();
    }
    if (!display(controls)) return refuse();
    dirty_ = false;
    return {};
}

// A draft is scoped to one confirmed revision. Changing rows never sends a request.
VrDashboard::Result VrDashboard::updatePanel(client::PluginSession& argSession, Local argEvent) {
    const auto* api = overlayApi(previous_.token);
    if (!api || (overlay_ && !api->IsOverlayVisible(overlay_))) {
        reset();
        return {{}, {}, Local::unavailable};
    }
    const auto controls = argSession.control_state();
    if (!overlay_ || revision_ != controls.revision) {
        discard();
        stage_ = Stage::browse;
        revision_ = controls.revision;
        gesture_.reset();
        wasDown_ = false;
        armed_ = false;
        dirty_ = true;
    } else if (phase_ != Phase::idle) {
        const bool next = argEvent == Local::next;
        const bool select = argEvent == Local::select;
        if (last_ >= deadline_ || (recipient_ && (recipient_->session.is_cancelled() ||
            !argSession.suggestions_ready() || controls.pending || controls.everyone || controls.audience_unconfirmed ||
            controls.selection.mode != "AUTOCHAT"))) {
            reset();
            return {{}, {}, Local::busy};
        }
        if (phase_ == Phase::halt) {
            if (select) {
                reset();
                return {{}, {}, Local::halt};
            }
            if (next) discard();
        } else if (phase_ == Phase::publishing) {
            const auto latest = argSession.suggestion_receipt(recipient_->session);
            if (latest && latest != receipt_ && argSession.suggestions_allowed()) {
                receipt_ = latest;
                phase_ = Phase::settled;
                return {{}, {}, Local::capture};
            }
        } else if (!argSession.suggestions_allowed() || argSession.suggestion_receipt(recipient_->session) != receipt_) {
            reset();
            return {{}, {}, Local::busy};
        } else if (phase_ == Phase::loading) {
            if (read_->complete.load(std::memory_order_acquire)) {
                phase_ = Phase::settled;
                return {{}, {}, Local::capture};
            }
        } else if (next) {
            if (phase_ == Phase::offer) discard();
            else if (phase_ == Phase::review) {
                pasted_.clear();
                phase_ = Phase::choose;
            } else draft_ = (draft_ + 1) % 4;
        } else if (select) {
            if (phase_ == Phase::review) phase_ = Phase::send;
            else if (phase_ == Phase::offer || draft_ == 2) phase_ = Phase::request;
            else if (draft_ == 3) phase_ = Phase::paste;
            else phase_ = Phase::review;
            return {{}, {}, Local::capture};
        }
        dirty_ = next;
    } else if (argEvent == Local::next) {
        if (stage_ == Stage::browse) row_ = (row_ + 1) % (SETTINGS.size() + 3);
        else if (stage_ == Stage::review) stage_ = Stage::edit;
        else draft_ = (draft_ + 1) % options(row_).size();
        dirty_ = true;
    } else if (argEvent == Local::select) {
        if (row_ == SETTINGS.size() + 2) {
            phase_ = Phase::halt;
            deadline_ = last_ + std::chrono::seconds{4};
        } else if (controls.pending) return {{}, {}, Local::busy};
        else if (row_ == SETTINGS.size() + 1) {
            if (!argSession.suggestions_allowed() || controls.audience_unconfirmed ||
                controls.status != "Server settings confirmed") return {{}, {}, Local::busy};
            phase_ = Phase::opening;
            return {{}, {}, Local::capture};
        } else if (row_ == SETTINGS.size()) {
            if (!argSession.request_control()) return {{}, {}, Local::busy};
        } else if (controls.status != "Server settings confirmed") {
            row_ = SETTINGS.size();
        } else if (stage_ == Stage::browse) {
            const auto values = options(row_);
            const std::string current = !row_ ? (controls.everyone ? "everyone" : "normal") :
                row_ == 1 ? controls.selection.mode : std::to_string(controls.selection.model_slot);
            const auto found = std::ranges::find(values, current);
            draft_ = found == values.end() ? 0 : static_cast<std::size_t>(found - values.begin());
            stage_ = Stage::edit;
        } else if (stage_ == Stage::edit) {
            stage_ = Stage::review;
        } else {
            const auto value = options(row_)[draft_];
            if ((!row_ && argSession.audience_refusal(value)) ||
                !argSession.request_control(SETTINGS[row_], value)) return {{}, {}, Local::busy};
            stage_ = Stage::browse;
        }
        dirty_ = true;
    }
    if (dirty_ && !display(argSession.control_state())) {
        reset();
        return {{}, {}, Local::unavailable};
    }
    dirty_ = false;
    return {};
}

}  // namespace synth::adapters
