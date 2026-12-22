// VR HUD subtitle text: optional speaker marker from the headset view and a length cap.
#pragma once

#include "core/config.hpp"
#include "presentation/dialogue_presentation.hpp"

#include <string>

namespace synth::adapters {

// Game thread only. Without [VRSubtitles] Directional the line keeps the "Speaker: text" form.
[[nodiscard]] std::string vr_subtitle(const config::VrSubtitlesConfig& argConfig,
                                      const presentation::DialogueCaption& argCaption);

}  // namespace synth::adapters
