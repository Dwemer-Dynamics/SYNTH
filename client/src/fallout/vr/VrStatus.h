// The VR Status rows of CHIM 4's MCM page, shown as HUD lines from the dashboard's "VR status" entry.
#pragma once

#include "core/config.hpp"

#include <string>
#include <vector>

namespace synth::adapters {

// What only the entry point knows. The rest is read here on the game thread.
struct VrStatus {
    std::string versions;     // "Fallout 4 VR 1.2.72.0, F4SEVR 0.6.21.0" from the F4SEVR load interface.
    std::string controllers;  // VrInput::controllers().
    bool server_online{};
    bool settings_confirmed{};
    std::string last_error;
};

// Game thread only. Also plays one haptic test pulse and ends with a subtitle preview in the current style.
[[nodiscard]] std::vector<std::string> vr_status_lines(const config::Config& argConfig, const VrStatus& argStatus);

}  // namespace synth::adapters
