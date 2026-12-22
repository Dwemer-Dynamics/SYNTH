// Pulse the game's tracked controllers without starting or stopping a VR session.
#include "fallout/vr/VrHaptics.h"

#include "fallout/vr/VrOpenVr.h"

#include <array>
#include <chrono>

namespace synth::adapters {

namespace {
using Clock = std::chrono::steady_clock;
using Hand = config::VrHapticsConfig::Hand;
struct Pattern {
    std::array<unsigned short, 3> pulses{};
    openvr::Index token{};
    Clock::time_point next{};
};
Pattern pattern;
Clock::time_point retryError{};
}  // namespace

void VrHaptics::play(Cue argCue, const config::VrHapticsConfig& argConfig) {
    if (!argConfig.enabled || !argConfig.strength) return;
    const auto now = Clock::now();
    // A burst of failures pulses once.
    if (argCue == Cue::error && now < retryError) return;
    pattern = {{}, openvr::token(), now};
    switch (argCue) {
        case Cue::start: pattern.pulses = {1300}; break;
        case Cue::send: pattern.pulses = {1000, 1000}; break;
        case Cue::cancel: pattern.pulses = {2600}; break;
        case Cue::error:
            pattern.pulses = {1600, 1600, 1600};
            retryError = now + std::chrono::seconds{2};
            break;
        case Cue::mute: pattern.pulses = {3100, 900}; break;
        case Cue::unmute: pattern.pulses = {900, 3100}; break;
        case Cue::question: pattern.pulses = {3500, 3500}; break;
        case Cue::release: pattern.pulses = {2200}; break;
    }
}

void VrHaptics::clear() noexcept {
    pattern = {};
    retryError = {};
}

// Discard stale feedback instead of playing several pulses after a stall or runtime restart.
void VrHaptics::poll(const config::VrHapticsConfig& argConfig) {
    const auto now = Clock::now();
    if (!pattern.pulses[0] || now < pattern.next) return;
    if (!argConfig.enabled || now > pattern.next + std::chrono::milliseconds{400}) {
        pattern = {};
        return;
    }
    const auto* system = openvr::borrow<openvr::System019>("FnTable:IVRSystem_019", pattern.token);
    if (!system || !system->TriggerHapticPulse) {
        pattern = {};
        return;
    }
    const auto duration = static_cast<unsigned short>(pattern.pulses[0] * argConfig.strength / 100);
    const bool right = argConfig.hand == Hand::right || argConfig.hand == Hand::both ||
                       (argConfig.hand == Hand::dominant && !argConfig.left_handed);
    const bool left = argConfig.hand == Hand::left || argConfig.hand == Hand::both ||
                      (argConfig.hand == Hand::dominant && argConfig.left_handed);
    for (const auto role : {left ? openvr::LEFT_HAND : 0, right ? openvr::RIGHT_HAND : 0}) {
        if (!role) continue;
        if (const auto device = openvr::controller(*system, role); device != openvr::INVALID_DEVICE)
            system->TriggerHapticPulse(device, 0, duration);
    }
    pattern.pulses = {pattern.pulses[1], pattern.pulses[2], 0};
    pattern.next = now + std::chrono::milliseconds{105};
}

}  // namespace synth::adapters
