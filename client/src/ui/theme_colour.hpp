#pragma once

// The in-game Theme Colour: one hue for the SYNTH Prisma views, the flat prompts and the status HUD.
// The game thread resolves it on settings reload and when a SYNTH page opens. Renderers read it lock free.
// A theme pack's override.css still wins inside the Prisma views (see docs/design/prisma-themes.md).

#include <algorithm>
#include <array>
#include <atomic>
#include <charconv>
#include <cstring>
#include <cstdint>
#include <filesystem>
#include <fstream>
#include <optional>
#include <string>
#include <string_view>

#ifndef NOMINMAX
#define NOMINMAX
#endif
#include <windows.h>
#include <shlobj.h>

namespace synth::ui::theme {

struct Rgb final {
    std::uint8_t r{}, g{}, b{};
    bool operator==(const Rgb&) const = default;
};

// Index order matches settings_catalog.hpp's theme_colours; index 4 matches the game HUD colour.
inline constexpr Rgb pip_boy_green{26, 255, 128};
inline constexpr std::array<Rgb, 4> presets{{pip_boy_green, {255, 182, 66}, {64, 196, 255}, {240, 240, 240}}};
inline constexpr std::uint32_t match_hud = 4;

inline std::atomic<std::uint32_t> chosen{0};
inline std::atomic<std::uint32_t> packed{0x1aff80};

// Fallout 4 stores the HUD colour as [Interface] iHUDColorR, iHUDColorG and iHUDColorB (0-255).
[[nodiscard]] inline std::optional<Rgb> read_hud_colour(const std::filesystem::path& prefs) {
    std::ifstream input{prefs};
    if (!input) return std::nullopt;
    std::optional<std::uint8_t> channels[3];
    bool interface_section = false;
    for (std::string line; std::getline(input, line);) {
        const auto trim = [](std::string_view text) {
            const auto first = text.find_first_not_of(" \t\r");
            if (first == text.npos) return std::string_view{};
            return text.substr(first, text.find_last_not_of(" \t\r") - first + 1);
        };
        const auto text = trim(line);
        if (text.starts_with('[')) {
            interface_section = _stricmp(std::string{text}.c_str(), "[Interface]") == 0;
            continue;
        }
        const auto equals = text.find('=');
        if (!interface_section || equals == text.npos) continue;
        const auto key = std::string{trim(text.substr(0, equals))};
        const auto value = trim(text.substr(equals + 1));
        int index = _stricmp(key.c_str(), "iHUDColorR") == 0 ? 0 : _stricmp(key.c_str(), "iHUDColorG") == 0 ? 1
            : _stricmp(key.c_str(), "iHUDColorB") == 0 ? 2 : -1;
        unsigned number{};
        const auto [end, error] = std::from_chars(value.data(), value.data() + value.size(), number);
        if (index >= 0 && error == std::errc{} && end == value.data() + value.size() && number <= 255)
            channels[index] = static_cast<std::uint8_t>(number);
    }
    if (!channels[0] || !channels[1] || !channels[2]) return std::nullopt;
    return Rgb{*channels[0], *channels[1], *channels[2]};
}

[[nodiscard]] inline std::filesystem::path prefs_path() {
    wchar_t documents[MAX_PATH]{};
    if (FAILED(SHGetFolderPathW(nullptr, CSIDL_PERSONAL, nullptr, SHGFP_TYPE_CURRENT, documents))) return {};
#if defined(SYNTH_WITH_F4SEVR)
    return std::filesystem::path{documents} / "My Games/Fallout4VR/Fallout4Prefs.ini";
#else
    return std::filesystem::path{documents} / "My Games/Fallout4/Fallout4Prefs.ini";
#endif
}

// Game thread: resolve the chosen preset. Match Game HUD Colour rereads Fallout4Prefs.ini and falls back to
// Pip-Boy Green when the file or a key is missing.
inline void refresh() {
    const auto choice = chosen.load();
    auto colour = choice < presets.size() ? presets[choice] : pip_boy_green;
    if (choice == match_hud) {
        if (const auto path = prefs_path(); !path.empty()) colour = read_hud_colour(path).value_or(pip_boy_green);
    }
    packed.store(std::uint32_t{colour.r} << 16 | std::uint32_t{colour.g} << 8 | colour.b);
}

inline void set(std::uint32_t choice) {
    chosen.store(choice <= match_hud ? choice : 0);
    refresh();
}

[[nodiscard]] inline Rgb hue() noexcept {
    const auto value = packed.load(std::memory_order_relaxed);
    return {static_cast<std::uint8_t>(value >> 16), static_cast<std::uint8_t>(value >> 8), static_cast<std::uint8_t>(value)};
}

// The "r,g,b" text theme.js's synthTheme setter takes.
[[nodiscard]] inline std::string css() {
    const auto colour = hue();
    return std::to_string(colour.r) + "," + std::to_string(colour.g) + "," + std::to_string(colour.b);
}

// A colour of the hue at `alpha`, as 0-1 floats.
[[nodiscard]] inline std::array<float, 4> colour(float alpha) noexcept {
    const auto value = hue();
    return {value.r / 255.0f, value.g / 255.0f, value.b / 255.0f, alpha};
}

// A green-tinted near-black of the default look, recomputed for any other hue at the same brightness
// (the same rule as theme.js).
[[nodiscard]] inline std::array<float, 4> shade(float r, float g, float b, float alpha) noexcept {
    const auto value = hue();
    if (value == pip_boy_green) return {r, g, b, alpha};
    const float top = (std::max)({r, g, b});
    const float peak = (std::max)({1.0f, float(value.r), float(value.g), float(value.b)});
    return {value.r * top / peak, value.g * top / peak, value.b * top / peak, alpha};
}

}  // namespace synth::ui::theme
