// Navigate existing desktop dashboard destinations through the VR HUD.
#pragma once

#include "client/plugin_session.hpp"
#include "fallout/press_gesture.hpp"

#include <array>
#include <chrono>
#include <cstdint>
#include <optional>
#include <string_view>
#include <utility>

namespace synth::adapters {

class VrDashboard final {
    using Page = client::PluginSession::DashboardPage;
    using Clock = input::PressGesture::Clock;
    struct Route { Page page; std::string_view label; };
    static constexpr std::array routes{
        Route{Page::settings, "Settings"}, Route{Page::models, "Models"},
        Route{Page::profiles, "Profiles"}, Route{Page::npcs, "NPCs"},
        Route{Page::narrators, "Narrators"}, Route{Page::prompts, "Prompts"},
        Route{Page::life, "Background Life"}, Route{Page::life_history, "Life history"},
        Route{Page::plugins, "Plugins"}, Route{Page::home, "Home"}};

public:
    struct Result {
        std::optional<Page> open;
        std::string_view label;
    };

    void reset() noexcept {
        gesture_.reset();
        armed_ = false;
        browsing_ = false;
        index_ = 0;
    }

    // A skipped game update cannot count as uninterrupted input.
    void finish_frame() noexcept {
        if (!std::exchange(sampled_, false)) reset();
    }

    // Require a neutral sample after any interruption, including a held key across a load.
    [[nodiscard]] Result poll(std::uint32_t binding, bool down, Clock::time_point now) noexcept {
        sampled_ = true;
        if (!binding || binding != binding_ || now < last_ || now - last_ >= std::chrono::seconds{1} ||
            (browsing_ && now >= expires_)) {
            reset();
            binding_ = binding;
        }
        last_ = now;
        if (!armed_) {
            armed_ = binding && !down;
            return {};
        }
        const auto event = gesture_.update(down, now);
        if (event == input::PressGestureEvent::none) return {};
        if (event == input::PressGestureEvent::double_tap) {
            reset();
            return {};
        }
        if (!browsing_ && event == input::PressGestureEvent::tap) {
            return {Page::home, {}};
        }
        if (browsing_ && event == input::PressGestureEvent::hold) {
            const auto page = routes[index_].page;
            reset();
            return {page, {}};
        }
        if (browsing_) index_ = (index_ + 1) % routes.size();
        browsing_ = true;
        expires_ = now + std::chrono::seconds{10};
        return {{}, routes[index_].label};
    }

private:
    input::PressGesture gesture_;
    Clock::time_point last_{};
    Clock::time_point expires_{};
    std::uint32_t binding_{};
    std::size_t index_{};
    bool sampled_{};
    bool armed_{};
    bool browsing_{};
};

}  // namespace synth::adapters
