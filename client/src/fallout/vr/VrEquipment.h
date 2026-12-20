#pragma once

// VR single-stack equipment on the game thread.
#include "fallout/fallout_runtime.hpp"

namespace RE { class Actor; }

namespace synth::adapters::commonlib {
extern bool vr_equipment_ready;
void check_vr_equipment_support();
[[nodiscard]] runtime::RuntimeActionResult apply_vr_equipment(
    RE::Actor& actor, const runtime::RuntimeActionRequest& request);
}  // namespace synth::adapters::commonlib
