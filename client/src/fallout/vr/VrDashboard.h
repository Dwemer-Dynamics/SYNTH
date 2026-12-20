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
    enum class Local { none, chat, refresh };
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
                                Clock::time_point argNow) noexcept;
    void reset() noexcept;
    void finishFrame() noexcept;
    [[nodiscard]] Result poll(std::uint32_t argBinding, bool argDown, Clock::time_point argNow) noexcept;

private:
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
