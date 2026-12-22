// Fallout 4 VR in-game settings through MCM VR. Data/MCM/Config/SYNTH/config.json draws the pages; MCM saves the
// player's changes in Data/MCM/Settings/SYNTH.ini with typed key names (bShowTarget, iStrength, 0 or 1 for booleans).
// SYNTHVR reads that file as one layer: above SYNTH.ini, below SYNTH_custom.ini.
#pragma once

#include "core/config.hpp"

#include <array>
#include <charconv>
#include <filesystem>
#include <span>
#include <string>
#include <string_view>

namespace synth::config::mcm {

// Relative to the game folder, like SYNTH_custom.ini.
inline constexpr std::string_view settings_path = "Data/MCM/Settings/SYNTH.ini";

// The dropdown order in config.json. A changed order needs a matching change there.
inline constexpr std::array<std::string_view, 19> buttons{
    "None", "LeftA", "LeftB", "LeftGrip", "LeftTrigger", "LeftStick",
    "RightA", "RightB", "RightGrip", "RightTrigger", "RightStick",
    "Grip+LeftA", "Grip+LeftB", "Grip+LeftTrigger", "Grip+LeftStick",
    "Grip+RightA", "Grip+RightB", "Grip+RightTrigger", "Grip+RightStick"};
inline constexpr std::array<std::string_view, 4> voice_targets{"Automatic", "Headset", "Right", "Left"};
inline constexpr std::array<std::string_view, 3> wrist_modes{"Off", "Glance", "Always"};
inline constexpr std::array<std::string_view, 3> wrist_hands{"NonDominant", "Left", "Right"};
inline constexpr std::array<std::string_view, 4> haptic_hands{"Dominant", "Left", "Right", "Both"};

// One MCM control: an empty choice list passes the integer through and the SYNTH parser checks its range.
struct Entry {
    std::string_view section, mcm_key, key;
    char kind;  // 'b' boolean, 'i' integer or choice index.
    std::span<const std::string_view> choices{};
};

inline constexpr Entry entries[]{
    {"VRInput", "iPushToTalk", "PushToTalk", 'i', buttons},
    {"VRInput", "iCancel", "Cancel", 'i', buttons},
    {"VRInput", "iHalt", "Halt", 'i', buttons},
    {"VRInput", "iContinueSpeaking", "ContinueSpeaking", 'i', buttons},
    {"VRInput", "iConfirm", "Confirm", 'i', buttons},
    {"VRInput", "iDecline", "Decline", 'i', buttons},
    {"VRInput", "iVoiceTarget", "VoiceTarget", 'i', voice_targets},
    {"VRInput", "bShowTarget", "ShowTarget", 'b'},
    {"VRInput", "bPauseOpenMicWhenHeadsetOff", "PauseOpenMicWhenHeadsetOff", 'b'},
    {"Input", "iVRDashboardButton", "VRDashboardButton", 'i'},
    {"Input", "bPushToTalkEnabled", "PushToTalkEnabled", 'b'},
    {"Input", "bOpenMicrophone", "OpenMicrophone", 'b'},
    {"VRWrist", "iMode", "Mode", 'i', wrist_modes},
    {"VRWrist", "iHand", "Hand", 'i', wrist_hands},
    {"VRHaptics", "bEnabled", "Enabled", 'b'},
    {"VRHaptics", "iStrength", "Strength", 'i'},
    {"VRHaptics", "iHand", "Hand", 'i', haptic_hands},
    {"VRHaptics", "bLeftHanded", "LeftHanded", 'b'},
    {"VRSubtitles", "bDirectional", "Directional", 'b'},
    {"VRSubtitles", "bNames", "Names", 'b'},
    {"VRSubtitles", "bArrows", "Arrows", 'b'},
    {"VRSubtitles", "iMaxCharacters", "MaxCharacters", 'i'},
    {"VRGestures", "bHeadNodShake", "HeadNodShake", 'b'},
    {"VRGestures", "bWave", "Wave", 'b'},
    {"VRFrik", "bEnabled", "Enabled", 'b'},
};

// Rewrites the MCM file as SYNTH INI text. Keys this build does not know are skipped, so a newer or older MCM
// file never blocks the session; a known key with a value MCM cannot write is a configuration error.
[[nodiscard]] inline std::string translate(std::string_view argText, std::string_view argSource) {
    std::string result, section, open;
    std::size_t line_number = 0;
    while (!argText.empty()) {
        ++line_number;
        const auto newline = argText.find('\n');
        const auto cleaned = detail::trim(argText.substr(0, newline));
        argText = newline == std::string_view::npos ? std::string_view{} : argText.substr(newline + 1);
        if (cleaned.empty() || cleaned.front() == ';' || cleaned.front() == '#') continue;
        if (cleaned.front() == '[' && cleaned.back() == ']') {
            section = detail::trim(std::string_view{cleaned}.substr(1, cleaned.size() - 2));
            continue;
        }
        const auto equals = cleaned.find('=');
        if (equals == std::string::npos) continue;
        const auto key = detail::trim(std::string_view{cleaned}.substr(0, equals));
        const auto value = detail::trim(std::string_view{cleaned}.substr(equals + 1));
        const Entry* entry = nullptr;
        for (const auto& candidate : entries) {
            if (candidate.section == section && candidate.mcm_key == key) entry = &candidate;
        }
        if (!entry) continue;
        int number{};
        const auto [end, error] = std::from_chars(value.data(), value.data() + value.size(), number);
        const bool whole = error == std::errc{} && end == value.data() + value.size() && number >= 0;
        const bool valid = entry->kind == 'b' ? whole && number <= 1
            : whole && (entry->choices.empty() || static_cast<std::size_t>(number) < entry->choices.size());
        if (!valid) {
            throw ConfigError{"invalid MCM value at " + std::string{argSource} + ":" + std::to_string(line_number)};
        }
        if (open != section) {
            result += "[" + section + "]\n";
            open = section;
        }
        result += std::string{entry->key} + "=";
        if (entry->kind == 'b') result += number ? "true" : "false";
        else if (entry->choices.empty()) result += std::to_string(number);
        else result += entry->choices[static_cast<std::size_t>(number)];
        result += "\n";
    }
    return result;
}

// SYNTH.ini, then the MCM VR page's saved changes, then SYNTH_custom.ini, so a hand edit still wins.
[[nodiscard]] inline Config load(const std::filesystem::path& argDefaults, const std::filesystem::path& argMcm,
                                 const std::filesystem::path& argCustom) {
    Config result;
    detail::merge_text(result, detail::read_file(argDefaults), argDefaults.string());
    if (std::filesystem::exists(argMcm)) {
        detail::merge_text(result, translate(detail::read_file(argMcm), argMcm.string()), argMcm.string());
    }
    if (std::filesystem::exists(argCustom)) {
        detail::merge_text(result, detail::read_file(argCustom), argCustom.string());
    }
    detail::validate(result);
    return result;
}

}  // namespace synth::config::mcm
