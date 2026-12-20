// Navigate local status views and desktop dashboard destinations through the VR HUD.
#pragma once

#include "client/plugin_session.hpp"
#include "fallout/press_gesture.hpp"

#include <cstddef>
#include <chrono>
#include <cstdint>
#include <optional>
#include <string_view>

namespace synth::adapters {

class VrDashboard final {
    using Page = client::PluginSession::DashboardPage;
    using Clock = input::PressGesture::Clock;

public:
    enum class Local { none, chat, refresh, panel, next, select, unavailable, busy };
    struct Controller {
        std::uint32_t token{};
        std::uint32_t device{};
        bool down{};
        bool blocked{};
    };
    struct Result {
        std::optional<Page> open;
        std::string_view label;
        Local local{Local::none};
    };

    [[nodiscard]] Result sample(std::uint32_t argKeyboard, bool argKeyDown, std::uint32_t argButton,
                                Clock::time_point argNow, client::PluginSession* argSession = nullptr);
    void reset() noexcept;
    // Consent has no double tap. A short release declines before another press can absorb it.
    [[nodiscard]] bool pendingTap() const noexcept { return !wasDown_ && gesture_.pending(); }
    void finishFrame() noexcept;
    [[nodiscard]] Result poll(std::uint32_t argBinding, bool argDown, Clock::time_point argNow) noexcept;

private:
    using Controls = client::PluginSession::ControlState;
    enum class Stage { browse, edit, review };
    Result updatePanel(client::PluginSession& argSession, Local argEvent);
    void retireOverlay() noexcept;
    bool display(const Controls& argState);
    std::uint64_t overlay_{};
    std::uint64_t retiredOverlay_{};
    std::uint32_t retiredToken_{};
    bool tapBeforeHold_{};
    std::uint64_t revision_{};
    std::size_t row_{};
    std::size_t draft_{};
    Stage stage_{};
    bool dirty_{};
    Controller previous_{};
    bool motionOwner_{};
    input::PressGesture gesture_;
    Clock::time_point last_{};
    Clock::time_point expires_{};
    std::uint32_t binding_{};
    std::size_t index_{};
    bool sampled_{};
    bool wasDown_{};
    bool armed_{};
    bool browsing_{};
};

}  // namespace synth::adapters
