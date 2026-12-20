#pragma once

#include "fallout/detail/runtime_base.hpp"

#include <functional>
#include <utility>

namespace synth::adapters {

class VrFalloutRuntime final : public detail::RuntimeBase {
public:
    VrFalloutRuntime(detail::CapturePump capture_pump,
                     detail::PresentationPump presentation_pump,
                     detail::ActionPump action_pump)
        : RuntimeBase{vr_descriptor, std::move(capture_pump), std::move(presentation_pump),
                      std::move(action_pump)} {}

    void set_orders_pump(std::function<bool()> ready) {
        assert_game_thread();
        orders_ = std::move(ready);
    }
    [[nodiscard]] bool orders_ready() const noexcept override {
        try { return is_game_thread() && orders_ && orders_(); } catch (...) { return false; }
    }
private:
    std::function<bool()> orders_;
};

}  // namespace synth::adapters
