#pragma once

// SYNTH's Allow/Cancel box for a player-confirmed action (action.player_confirm), and its Give Caps/Cancel form for an NPC's
// request for caps (take_caps_from_player), drawn by the F4SE Menu Framework.
//
// The same pattern as the confirmed-sale box (ui/trade_prompt.hpp). The box is only a view of
// `actions::confirm::prompt()`: the worker that owns the action opens it and waits; this window copies
// what is open, draws the server's summary, and submits one answer against the token it drew. Cancel has
// the keyboard focus when the box appears, Escape and closing the window cancel: only a deliberate press
// of Allow runs anything.
//
// Created from `menu_framework_ui.hpp`'s single lifecycle listener on `kBeforeRender`, like the sale box.
// Without the framework nothing here exists and the prompt stays uninstalled, so the capability is never
// advertised.

#include "actions/player_confirm.hpp"

#if defined(SYNTH_WITH_F4SE) && defined(__has_include)
#  if __has_include("F4SEMenuFramework.h")
#    define SYNTH_HAS_MENU_FRAMEWORK 1
#  endif
#endif
#ifndef SYNTH_HAS_MENU_FRAMEWORK
#  define SYNTH_HAS_MENU_FRAMEWORK 0
#endif

#if SYNTH_HAS_MENU_FRAMEWORK
#include <F4SE/F4SE.h>

#if defined(_MSC_VER)
#  pragma warning(push)
#  pragma warning(disable : 4099)
#  pragma warning(disable : 5054)
#  pragma warning(disable : 4996)
#endif
#ifndef SYNTH_MENU_FRAMEWORK_API_INCLUDED
#define SYNTH_MENU_FRAMEWORK_API_INCLUDED
#include "F4SEMenuFramework.h"
#endif
#if defined(_MSC_VER)
#  pragma warning(pop)
#endif

#include "ui/hud_layout.hpp"
#include "ui/prompt_layout.hpp"
#include <atomic>
#include <string>
#endif

namespace synth::ui::detail {
#if SYNTH_HAS_MENU_FRAMEWORK

// Published by the render thread; read only by it.
inline std::atomic<F4SEMenuFramework::Model::WindowInterface*> confirm_window{nullptr};
inline bool confirm_window_requested = false;   // render thread only
inline std::uint64_t confirm_drawn_token = 0;   // render thread only

// Render thread. Draws the box that is open right now and answers it at most once.
inline void __stdcall render_confirm_prompt() {
    auto* window = confirm_window.load(std::memory_order_acquire);
    if (window == nullptr || !window->IsOpen.load()) return;
    if (prisma_confirmation_owned.load(std::memory_order_acquire)) { window->IsOpen.store(false); return; }
    const auto view = actions::confirm::prompt().view();
    if (!view) { window->IsOpen.store(false); return; }

    const auto* viewport = ImGuiMCP::GetMainViewport();
    if (!viewport || viewport->WorkSize.x <= 0.0f || viewport->WorkSize.y <= 0.0f) return;
    const auto scale = std::clamp(viewport->WorkSize.y / 1080.0f, 1.0f, 1.5f);

    std::optional<bool> yes;
    bool keep_open = true;
    push_prompt_theme();
    // CHIM 4 wording: the title asks, and the button names the answer. The window ID stays one across kinds.
    const bool payment = view->kind == actions::confirm::Prompt::Kind::payment;
    if (begin_prompt_window(payment ? "Give Caps###SYNTH.Confirm" : "Allow Action?###SYNTH.Confirm", &keep_open, *viewport, scale)) {
        static unsigned message_slot = 0;  // render thread only
        const bool opening = view->token != confirm_drawn_token;
        const auto footer = draw_prompt_body(view->body.c_str(), opening, message_slot,
                                             viewport->WorkSize.y, scale);
        // A press begun on a previous offer must not activate this offer on release.
        ImGuiMCP::PushID(std::to_string(view->token).c_str());
        // A new box starts on Cancel, so Enter or a gamepad press cannot confirm by accident.
        if (opening) { ImGuiMCP::SetKeyboardFocusHere(); confirm_drawn_token = view->token; }
        if (ImGuiMCP::Button("Cancel##SYNTH.Confirm.Cancel", footer.button)) yes = false;
        if (!footer.stacked) ImGuiMCP::SameLine(0.0f, 10.0f * scale);
        if (ImGuiMCP::Button(payment ? "Give Caps##SYNTH.Confirm.Yes" : "Allow##SYNTH.Confirm.Yes", footer.button) &&
            !yes.has_value()) yes = true;
        ImGuiMCP::PopID();
        if (ImGuiMCP::IsWindowFocused(ImGuiMCP::ImGuiFocusedFlags_RootAndChildWindows) &&
            ImGuiMCP::IsKeyPressed(ImGuiMCP::ImGuiKey_Escape, false)) yes = false;
    }
    ImGuiMCP::End();
    pop_prompt_theme();
    // Closing the window is a Cancel, never an Allow.
    if (!keep_open && !yes) yes = false;
    if (yes) {
        (void)actions::confirm::prompt().answer(view->token, *yes);
        window->IsOpen.store(false);
    }
}

// Render lifecycle, every frame (called from the one framework listener). Creates the window once and
// shows it exactly while a box is open.
inline void confirm_prompt_tick() {
    if (!confirm_window_requested) {
        confirm_window_requested = true;
        auto* window = F4SEMenuFramework::AddWindow(render_confirm_prompt, true);
        confirm_window.store(window, std::memory_order_release);
        if (window != nullptr) {
            REX::INFO("SYNTH UI: player confirmation registered on the framework render lifecycle");
        } else {
            // No presenter: confirm actions are answered confirm_unavailable without a box.
            actions::confirm::prompt().set_installed(false);
            REX::WARN("SYNTH UI: framework rejected the player confirmation window");
        }
    }
    if (auto* window = confirm_window.load(std::memory_order_acquire))
        window->IsOpen.store(actions::confirm::prompt().view().has_value());
}

#endif  // SYNTH_HAS_MENU_FRAMEWORK
}  // namespace synth::ui::detail
