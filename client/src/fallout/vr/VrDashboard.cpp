// Interpret the VR keyboard shortcut without changing other gesture consumers.
#include "fallout/vr/VrDashboard.h"

#include <array>
#include <utility>

namespace synth::adapters {

// Discard both the pending gesture and the selection on interruption.
void VrDashboard::reset() noexcept {
    gesture_.reset();
    armed_ = false;
    wasDown_ = false;
    browsing_ = false;
    index_ = 0;
}

// A skipped game update cannot count as uninterrupted input.
void VrDashboard::finishFrame() noexcept {
    if (!std::exchange(sampled_, false)) reset();
}

// Require a neutral sample after any interruption, including a held key across a load.
VrDashboard::Result VrDashboard::poll(std::uint32_t argBinding, bool argDown, Clock::time_point argNow) noexcept {
    struct Route { Page page; std::string_view label; };
    static constexpr std::array ROUTES{
        Route{Page::settings, "Settings"}, Route{Page::models, "Models"},
        Route{Page::profiles, "Profiles"}, Route{Page::npcs, "NPCs"},
        Route{Page::narrators, "Narrators"}, Route{Page::prompts, "Prompts"},
        Route{Page::life, "Background Life"}, Route{Page::life_history, "Life history"},
        Route{Page::plugins, "Plugins"}, Route{Page::home, "Home"}};

    sampled_ = true;
    if (!argBinding || argBinding != binding_ || argNow < last_ || argNow - last_ >= std::chrono::seconds{1} ||
        (browsing_ && argNow >= expires_)) {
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
    if (!browsing_ && event == input::PressGestureEvent::tap) {
        return {Page::home, {}};
    }
    if (browsing_ && event == input::PressGestureEvent::hold) {
        const auto page = ROUTES[index_].page;
        reset();
        armed_ = !argDown;
        return {page, {}};
    }
    if (browsing_) index_ = (index_ + 1) % ROUTES.size();
    browsing_ = true;
    expires_ = argNow + std::chrono::seconds{10};
    return {{}, ROUTES[index_].label};
}

}  // namespace synth::adapters
