#pragma once

#include "fallout/commonlib_capture.hpp"
#include <RE/M/Main.h>
#include <RE/P/PlayerCamera.h>

namespace synth::adapters {

// Flat PipVision presentation: hides the menus (the HUD) and narrows the camera's field of view for the few
// frames before a capture, and puts both back right after the pixels are frozen. Game thread only. It writes
// only fields of the pinned CommonLibF4 layouts (UI::menuSystemVisible, PlayerCamera::worldFOV and
// firstPersonFOV) and only on the exact 1.11.240 runtime; any other build leaves the screen as it is. Neither
// effect is checked in game yet, so both settings are off by default.
class FlatCapturePresentation final {
public:
    // Resolve the game window on the pump, independently of whichever process window has focus.
    [[nodiscard]] static HWND game_window() noexcept {
        if (REX::FModule::GetExecutingModule().GetFileVersion().pack() != REL::Version{1, 11, 240, 0}.pack()) return nullptr;
        const auto* engine = RE::Main::GetSingleton();
        return engine ? reinterpret_cast<HWND>(engine->hwnd) : nullptr;
    }

    // Applies the requested changes. True when anything changed, so the capture must wait for new frames.
    bool begin(bool hide_hud, std::uint32_t field_of_view) noexcept {
        end();
        if (REX::FModule::GetExecutingModule().GetFileVersion().pack() != REL::Version{1, 11, 240, 0}.pack()) return false;
        if (hide_hud) {
            if (auto* ui = RE::UI::GetSingleton(); ui && ui->menuSystemVisible) {
                ui->menuSystemVisible = false;
                hud_hidden_ = true;
            }
        }
        if (field_of_view != 0) {
            if (auto* camera = RE::PlayerCamera::GetSingleton()) {
                saved_world_ = camera->worldFOV;
                saved_first_person_ = camera->firstPersonFOV;
                camera->worldFOV = static_cast<float>(field_of_view);
                camera->firstPersonFOV = static_cast<float>(field_of_view);
                fov_changed_ = true;
            }
        }
        return hud_hidden_ || fov_changed_;
    }

    // Restores what begin() changed; safe to call at any time and more than once.
    void end() noexcept {
        if (hud_hidden_) {
            if (auto* ui = RE::UI::GetSingleton()) ui->menuSystemVisible = true;
            hud_hidden_ = false;
        }
        if (fov_changed_) {
            if (auto* camera = RE::PlayerCamera::GetSingleton()) {
                camera->worldFOV = saved_world_;
                camera->firstPersonFOV = saved_first_person_;
            }
            fov_changed_ = false;
        }
    }

private:
    bool hud_hidden_{};
    bool fov_changed_{};
    float saved_world_{};
    float saved_first_person_{};
};

}  // namespace synth::adapters
