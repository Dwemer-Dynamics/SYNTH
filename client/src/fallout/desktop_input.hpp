#pragma once

#include "client/plugin_session.hpp"
#include "fallout/press_gesture.hpp"
#include "ui/menu_framework_ui.hpp"

#include <array>
#include <chrono>
#include <cstdint>
#include <memory>
#include <utility>

namespace synth::input {

// One game-thread poll for flat desktop bindings.
class DesktopInput final {
    using Clock = core::SnapshotClock;
    using Session = client::PluginSession;
    static constexpr auto stall_timeout = std::chrono::seconds{1};

public:
    void reset() noexcept {
        last_poll_ = {};
        processed_ = false;
        pressed_.fill(false);
        pip_vision_.reset();
        pip_held_ = false;
    }

    // Title screen only. Prime edges as usual without entering the gameplay voice path.
    bool title_control(const config::HotkeysConfig& keys) noexcept {
        if (!poll(keys)) {
            reset();
            return false;
        }
        return pressed(keys.synth_control);
    }

    // Recheck after a scene capture or clipboard read, either of which can outlast the input frame.
    [[nodiscard]] bool current() const noexcept {
        return last_poll_ != Clock::time_point{} && Clock::now() - last_poll_ < stall_timeout &&
               available();
    }

    [[nodiscard]] bool pressed(std::uint32_t code) noexcept {
        return code < pressed_.size() && std::exchange(pressed_[code], false) && current();
    }

    [[nodiscard]] PressGestureEvent pip_vision(std::uint32_t code, bool blocked, bool gestures_enabled = true) noexcept {
        if (blocked || !code || code >= down_.size() || !current()) {
            pip_vision_.reset();
            pip_held_ = false;
            return PressGestureEvent::none;
        }
        if (!gestures_enabled) {
            pip_vision_.reset();
            pip_held_ = false;
            return pressed(code) ? PressGestureEvent::hold : PressGestureEvent::none;
        }
        // A held level is meaningful only after an admitted press, including after a menu or rebind.
        pip_held_ = pressed(code) || (pip_held_ && down_[code]);
        return pip_vision_.update(pip_held_, last_poll_);
    }

    // Detects a fresh press of SYNTHControl or TalkToNPC while flat_menu is open so hotkeys toggle-close
    // the active Prisma menu (matching CHIM 4 toggleFromKey). When text_input_active is true (Chat/Settings),
    // only non-text keys (F1-F15, Insert, Home, etc.) toggle-close so typing letters never dismisses Chat.
    [[nodiscard]] bool poll_menu_toggle(const config::HotkeysConfig& keys, bool text_input_active) noexcept {
        if (!available()) {
            reset_menu_toggle();
            return false;
        }
        const auto check = [&](std::uint32_t code, bool& was_down) -> bool {
            if (code == 0 || code >= 256) {
                was_down = false;
                return false;
            }
            const auto scan = (code & 0x80U) != 0 ? 0xE000U | (code & 0x7FU) : code;
            const auto vk = MapVirtualKeyW(scan, MAPVK_VSC_TO_VK_EX);
            const bool now_down = vk != 0 && (GetAsyncKeyState(static_cast<int>(vk)) & 0x8000) != 0;
            const bool edge = now_down && !was_down;
            was_down = now_down;
            if (!edge) return false;
            return !text_input_active || config::is_non_text_dik_key(code);
        };
        if (!menu_toggle_primed_) {
            menu_toggle_primed_ = true;
            // Prime as down so holding the key that opened the menu never closes it on the next frame.
            menu_toggle_control_down_ = true;
            menu_toggle_chat_down_ = true;
            return false;
        }
        const bool control_hit = check(keys.synth_control, menu_toggle_control_down_);
        const bool chat_hit = check(keys.talk_to_npc, menu_toggle_chat_down_);
        return control_hit || chat_hit;
    }

    void reset_menu_toggle() noexcept {
        menu_toggle_primed_ = false;
        menu_toggle_control_down_ = true;
        menu_toggle_chat_down_ = true;
    }

    [[nodiscard]] bool pip_vision_pending() const noexcept { return pip_vision_.pending(); }

    // Call even on a skipped or failed game update. A missed input pass must never look like a release.
    void finish_frame(Session* session) noexcept {
        const auto processed = std::exchange(processed_, false);
        if (last_poll_ == Clock::time_point{} || (processed && current())) return;
        reset();
        if (session) session->cancel_voice_capture();
    }

    [[nodiscard]] bool pump(runtime::IFalloutRuntime& game, const std::unique_ptr<Session>& session,
                            Clock::time_point now, const config::HotkeysConfig& keys, bool captured, bool blocked) {
        if (captured || !poll(keys)) {
            reset();
            session->cancel_voice_capture();
            return true;
        }
        // Stop edges win over a simultaneous release, even if the binding is shared.
        const auto edge = [&](auto code) { return code < pressed_.size() && pressed_[code]; };
        if (blocked || edge(keys.hard_halt) || edge(keys.cancel_conversation) ||
            (edge(keys.open_mic_mute) && !session->configuration().audio.open_mic_muted)) {
            session->cancel_voice_capture();
        } else if (!pump_voice(game, session, now, keys.toggle_voice)) {
            return false;
        }
        processed_ = true;
        return true;
    }

private:
    [[nodiscard]] static bool available() noexcept {
        DWORD process{};
        const auto window = GetForegroundWindow();
        return window && GetWindowThreadProcessId(window, &process) && process == GetCurrentProcessId() &&
               !ui::MenuFramework::input_captured();
    }

    // Sample all bound keys before the action-specific gates. The first sample after a gap only primes edges.
    [[nodiscard]] bool poll(const config::HotkeysConfig& keys) noexcept {
        const auto now = Clock::now();
        if (!available() ||
            (last_poll_ != Clock::time_point{} && now - last_poll_ >= stall_timeout)) return false;
        if (last_poll_ == Clock::time_point{}) down_.fill(true);
        last_poll_ = now;
        pressed_.fill(false);
        for (const auto code : {keys.toggle_voice, keys.open_mic_mute, keys.talk_to_npc, keys.write_diary,
                                keys.synth_control, keys.cancel_conversation, keys.continue_speaking,
                                keys.chat_status, keys.item_npc, keys.hard_halt, keys.pip_vision, keys.manual_activate,
                                keys.recent_context, keys.interact, keys.configure_npc, keys.release_orders,
                                keys.utilities}) {
            if (code == 0 || code >= down_.size()) continue;
            // Restore DirectInput's extended-key bit as the Windows 0xE0 scan-code prefix.
            const auto scan = (code & 0x80U) != 0 ? 0xE000U | (code & 0x7FU) : code;
            const auto key = MapVirtualKeyW(scan, MAPVK_VSC_TO_VK_EX);
            const auto down = key != 0 && (GetAsyncKeyState(static_cast<int>(key)) & 0x8000) != 0;
            if (down && !down_[code]) pressed_[code] = true;
            down_[code] = down;
        }
        return current();
    }

    // Capture only speech boundaries. A capture may retire the session, so check the live owner on return.
    [[nodiscard]] bool pump_voice(runtime::IFalloutRuntime& game, const std::unique_ptr<Session>& session,
                                  Clock::time_point now, std::uint32_t talk_key) {
        const auto still_current = [this] { return current(); };
        const auto& settings = session->configuration().input;
        const auto ptt_enabled = settings.push_to_talk_enabled && talk_key != 0 && talk_key < down_.size();
        using Owner = Session::CaptureOwner;
        const auto capture_owner = session->capture_owner();
        if (capture_owner == Owner::none && !ptt_enabled && !session->open_mic_enabled()) return true;

        const auto capture = [&](bool retain_actor) -> Session::Snapshot {
            const auto* owner = session.get();
            const auto generation = game.generation();
            const auto actor = retain_actor ? session->voice_target_form_id() : 0;
            auto snapshot = actor ? game.capture_actor_snapshot(now, actor)
                                  : game.capture_snapshot(now, runtime::RuntimeCapturePurpose::dialogue);
            if (session.get() != owner || game.generation() != generation) return {};
            if (!snapshot || !current()) return {};
            return snapshot;
        };

        if (capture_owner == Owner::push_to_talk) {
            if (!ptt_enabled) {
                session->cancel_voice_capture();
                return true;
            }
            if (!down_[talk_key]) {
                auto snapshot = capture(true);
                if (!snapshot) return false;
                (void)session->end_voice_capture(std::move(snapshot), still_current);
            } else if (!current()) {
                return false;
            }
            return true;
        }
        if (capture_owner == Owner::none && ptt_enabled && pressed(talk_key)) {
            auto snapshot = capture(false);
            if (!snapshot) return false;
            if (session->begin_voice_capture(snapshot)) return true;
        }
        // A failed or blocked push-to-talk press never suspends or finishes an open-mic take.
        if (session->open_mic_wanted() && current()) {
            const auto event = session->pump_open_microphone(now);
            using MicrophoneEvent = Session::MicrophoneEvent;
            if (event != MicrophoneEvent::none) {
                auto snapshot = capture(event == MicrophoneEvent::speech_finished);
                if (!snapshot) return false;
                if (event == MicrophoneEvent::speech_started) session->bind_voice_target(snapshot);
                else (void)session->end_voice_capture(std::move(snapshot), still_current);
            }
        }
        return true;
    }

    Clock::time_point last_poll_{};
    bool processed_{};
    std::array<bool, 256> down_{};
    std::array<bool, 256> pressed_{};
    PressGesture pip_vision_;
    bool pip_held_{};
    bool menu_toggle_primed_{};
    bool menu_toggle_control_down_{true};
    bool menu_toggle_chat_down_{true};
};

}  // namespace synth::input
