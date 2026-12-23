// Flat Fallout 4 reader for AutomationState. Game thread only. It uses only engine calls the flat lane already relies on:
// the calendar clock, the combat flag, the parent cell and location, and the detection test of FlatPerceptionScan. VR does
// not include this file and never offers the RPC method.

#pragma once

#include "features/automation/AutomationState.h"

#include <optional>
#include <span>

namespace synth {

    class FlatAutomationState {
    public:
        // Game thread. Nothing while no playthrough is ready to capture.
        [[nodiscard]] static std::optional<AutomationState::Read> read(std::span<const AutomationState::Target> argTargets);
    };

}
