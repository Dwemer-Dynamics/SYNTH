#pragma once

// The game's own message box: a body, up to four buttons, and a callback with the pressed button's index on the
// game thread. It needs no Menu Framework. VR uses it only behind [VRContext] SaveRollback, once fallout/vr/VrContextSources.h
// found its IDs in the loaded VR Address Library; it has not been seen in a headset.

#include <F4SE/F4SE.h>
#include <RE/Fallout.h>

#include <cstdint>
#include <functional>
#include <string>
#include <utility>
#include <vector>

namespace synth::adapters::commonlib {

// Owned by the game once queued: its reference count frees it after the box closes.
class MessageBoxCallback final : public RE::IMessageBoxCallback {
public:
    explicit MessageBoxCallback(std::function<void(std::uint8_t)> on_button) : on_button_{std::move(on_button)} {}
    void operator()(std::uint8_t button) override {
        try { if (on_button_) on_button_(button); } catch (...) {}
    }

private:
    std::function<void(std::uint8_t)> on_button_;
};

// Game thread. Queues the box; false when the game has no message menu manager or the buttons are not 1 to 4.
[[nodiscard]] inline bool show_message_box(const std::string& header, const std::string& body, const std::vector<std::string>& buttons,
                                           std::function<void(std::uint8_t)> on_button) {
    auto* manager = RE::MessageMenuManager::GetSingleton();
    if (manager == nullptr || buttons.empty() || buttons.size() > 4) return false;
    const auto label = [&](std::size_t index) { return index < buttons.size() ? buttons[index].c_str() : nullptr; };
    manager->Create(header.c_str(), body.c_str(), new MessageBoxCallback{std::move(on_button)}, RE::WARNING_TYPES::kDefault,
                    label(0), label(1), label(2), label(3));
    return true;
}

}  // namespace synth::adapters::commonlib
