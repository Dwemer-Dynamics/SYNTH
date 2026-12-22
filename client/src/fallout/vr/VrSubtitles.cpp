// Mark where the speaker stands relative to the headset, read once as the caption is posted.
#include "fallout/vr/VrSubtitles.h"

#include "fallout/fallout_runtime.hpp"

#include <cmath>

namespace synth::adapters {

namespace {
// Horizontal headset basis only, so looking up or down does not flip the marker.
std::string marker(std::uint32_t argSpeaker) {
    auto* player = RE::PlayerCharacter::GetSingleton();
    auto* camera = RE::PlayerCamera::GetSingleton();
    auto* actor = argSpeaker ? RE::TESForm::GetFormByID<RE::Actor>(argSpeaker) : nullptr;
    if (!player || !camera || !camera->cameraRoot || !actor || actor == player) return {};
    const auto& world = camera->cameraRoot->world;
    const auto view = world.rotate * RE::NiPoint3{0.0F, 1.0F, 0.0F};
    const auto offset = actor->GetPosition() - world.translate;
    const float length = std::sqrt(view.x * view.x + view.y * view.y);
    if (!std::isfinite(length) || length < 0.1F) return {};
    const float forward = (offset.x * view.x + offset.y * view.y) / length;
    const float right = (offset.x * view.y - offset.y * view.x) / length;
    if (!std::isfinite(forward) || !std::isfinite(right)) return {};
    if (forward < -std::abs(right)) return "[Behind] ";
    if (std::abs(right) > forward) return right < 0 ? "< " : "> ";
    return {};
}

// Cut at a UTF-8 character boundary.
std::string capped(const std::string& argText, std::uint32_t argLimit) {
    if (!argLimit || argText.size() <= argLimit) return argText;
    auto end = static_cast<std::size_t>(argLimit);
    while (end && (static_cast<unsigned char>(argText[end]) & 0xC0U) == 0x80U) --end;
    return argText.substr(0, end) + "...";
}
}  // namespace

std::string vr_subtitle(const config::VrSubtitlesConfig& argConfig, const presentation::DialogueCaption& argCaption) {
    const auto text = capped(argCaption.text, argConfig.max_characters);
    if (!argConfig.directional) return argCaption.speaker + ": " + text;
    auto label = argConfig.arrows && argCaption.facing ? marker(argCaption.facing->speaker.form_id) : std::string{};
    if (argConfig.names && !argCaption.speaker.empty()) label += argCaption.speaker + ": ";
    return label + text;
}

}  // namespace synth::adapters
